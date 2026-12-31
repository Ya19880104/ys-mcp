<?php
/**
 * 商品匯入：每列的 rank_math（Rank Math SEO）——驗證、權限、轉成要寫的 meta、寫入與還原。
 *
 * 規則照 YS MCP Rank Math 工具包（rankmath-post-seo-update、rankmath-post-indexing-update、rankmath-social-update）：
 * - title（120 字）、description（320 字）、focus_keywords（個數上限照站上的 Rank Math：免費版 5、PRO 100，第一個是主關鍵字；
 *   檔案匯入超過時照存並警告，不擋整列）、breadcrumb_title（120 字）、pillar_content：
 *   rank_math_onpage_general；純文字（拿掉標籤、換行收成空白），不用 sanitize_text_field（會吃掉 %date% 這類變數）。
 * - primary_category（商品分類 id 或「父 > 子」路徑，要是這個商品的分類之一）：rank_math_onpage_general。
 * - robots（index、noindex、follow、nofollow、noarchive、noimageindex、nosnippet，不能矛盾）、advanced_robots、canonical_url（只能本站）：
 *   rank_math_onpage_advanced。
 * - facebook_title、facebook_description、facebook_image_id、twitter_use_facebook、twitter_title、twitter_description、twitter_image_id、
 *   twitter_card_type：rank_math_onpage_social。
 * - rich_snippet（Rank Math 的「Schema 類型」舊欄 rank_math_rich_snippet：off、product、article…，照 Helper::choices_rich_snippet_types）、
 *   schema（結構化資料，存成 rank_math_schema_<類型>，例 rank_math_schema_WooCommerceProduct）：rank_math_onpage_snippet（審查 16）。
 *   schema 收 { 類型: schema 物件或 null } 或 schema 物件的陣列；每個 schema 要有 @type（字串或字串陣列）與 metadata（物件），
 *   照 Rank Math 的 REST 存法（Rest\Shared::update_schemas）：Rest\Sanitize 的 rank_math_schema 清理 → @type 只留英數 → wp_kses_post_deep，
 *   meta key 取第一個 @type；同類型既有的 schema 整個換掉（null＝刪掉這個類型），有 metadata.shortcode 的另存捷徑 meta
 *   rank_math_shortcode_schema_<shortcode>＝meta id。schema: null＝刪掉這個商品所有 Rank Math schema。
 * 值給 null 或空字串＝清掉（回到 Rank Math 的模板或預設）；robots、advanced_robots 給空陣列也是清掉。
 * Rank Math 沒啟用：整個 rank_math 略過、回警告（不擋這一列）。
 *
 * 檔案匯入的 meta 欄（rank_math_title、rank_math_robots、rank_math_rich_snippet、rank_math_schema_<類型>…）由 from_meta() 轉成這裡的鍵；
 * Rank Math 自己算的（rank_math_seo_score、rank_math_og_content_image、rank_math_shortcode_schema_*…）略過並警告。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Tools\RankMath\YSRankMathTools;

defined( 'ABSPATH' ) || exit;

final class YSWooImportRankMath {

	/** 文字欄 => [meta, 上限, 能力]。 */
	public const TEXT = [
		'title'                => [ 'rank_math_title', 120, 'rank_math_onpage_general' ],
		'description'          => [ 'rank_math_description', 320, 'rank_math_onpage_general' ],
		'breadcrumb_title'     => [ 'rank_math_breadcrumb_title', 120, 'rank_math_onpage_general' ],
		'facebook_title'       => [ 'rank_math_facebook_title', 200, 'rank_math_onpage_social' ],
		'facebook_description' => [ 'rank_math_facebook_description', 500, 'rank_math_onpage_social' ],
		'twitter_title'        => [ 'rank_math_twitter_title', 200, 'rank_math_onpage_social' ],
		'twitter_description'  => [ 'rank_math_twitter_description', 500, 'rank_math_onpage_social' ],
	];

	/** 圖片欄 => [網址 meta, id meta]。 */
	public const IMAGE = [
		'facebook_image_id' => [ 'rank_math_facebook_image', 'rank_math_facebook_image_id' ],
		'twitter_image_id'  => [ 'rank_math_twitter_image', 'rank_math_twitter_image_id' ],
	];

	/** 收的鍵（input schema 也用）。 */
	public const KEYS = [ 'title', 'description', 'focus_keywords', 'breadcrumb_title', 'pillar_content', 'primary_category', 'robots', 'advanced_robots', 'canonical_url', 'facebook_title', 'facebook_description', 'facebook_image_id', 'twitter_use_facebook', 'twitter_title', 'twitter_description', 'twitter_image_id', 'twitter_card_type', 'rich_snippet', 'schema' ];

	/** schema 在 set 裡的鍵（write() 另外處理）。 */
	public const SCHEMA_SET = '__schemas';

	/** schema 的 meta key 前綴（Rank Math DB::get_schemas 用 LIKE 'rank_math_schema%' 讀）。 */
	public const SCHEMA_PREFIX = 'rank_math_schema_';

	/** schema 捷徑 meta 的前綴。 */
	public const SHORTCUT_PREFIX = 'rank_math_shortcode_schema_';

	/** 一個 schema 編成 JSON 的上限（字元）。 */
	private const MAX_SCHEMA = 20000;

	/** 寫入可能動到的所有 meta（快照用）。 */
	public const META_KEYS = [
		'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword', 'rank_math_breadcrumb_title', 'rank_math_pillar_content',
		'rank_math_primary_product_cat', 'rank_math_robots', 'rank_math_advanced_robots', 'rank_math_canonical_url',
		'rank_math_facebook_title', 'rank_math_facebook_description', 'rank_math_facebook_image', 'rank_math_facebook_image_id',
		'rank_math_twitter_use_facebook', 'rank_math_twitter_title', 'rank_math_twitter_description', 'rank_math_twitter_image', 'rank_math_twitter_image_id', 'rank_math_twitter_card_type',
	];

	/** 檔案匯入的 meta 欄 => rank_math 的鍵。 */
	public const FROM_META = [
		'rank_math_title'                => 'title',
		'rank_math_description'          => 'description',
		'rank_math_focus_keyword'        => 'focus_keywords',
		'rank_math_breadcrumb_title'     => 'breadcrumb_title',
		'rank_math_pillar_content'       => 'pillar_content',
		'rank_math_primary_product_cat'  => 'primary_category',
		'rank_math_robots'               => 'robots',
		'rank_math_advanced_robots'      => 'advanced_robots',
		'rank_math_canonical_url'        => 'canonical_url',
		'rank_math_facebook_title'       => 'facebook_title',
		'rank_math_facebook_description' => 'facebook_description',
		'rank_math_facebook_image_id'    => 'facebook_image_id',
		'rank_math_twitter_use_facebook' => 'twitter_use_facebook',
		'rank_math_twitter_title'        => 'twitter_title',
		'rank_math_twitter_description'  => 'twitter_description',
		'rank_math_twitter_image_id'     => 'twitter_image_id',
		'rank_math_twitter_card_type'    => 'twitter_card_type',
		'rank_math_rich_snippet'         => 'rich_snippet',
	];

	/** 檔案匯入時略過的 Rank Math meta（Rank Math 自己算、或跟著另一欄走）；rank_math_shortcode_schema_* 也略過（meta id 捷徑，寫 schema 時重建）。 */
	public const COMPUTED_META = [ 'rank_math_seo_score', 'rank_math_og_content_image', 'rank_math_facebook_image', 'rank_math_twitter_image', 'rank_math_internal_links_processed', 'rank_math_contentai_score', 'rank_math_analytic_object_id', 'rank_math_facebook_enable_image_overlay', 'rank_math_facebook_image_overlay', 'rank_math_twitter_enable_image_overlay', 'rank_math_twitter_image_overlay', 'rank_math_news_sitemap_robots', 'rank_math_lock_modified_date' ];

	/**
	 * 檔案匯入的 meta 欄是不是 Rank Math 的（由 from_meta() 處理或略過）。
	 *
	 * @param string $meta meta key。
	 */
	public static function is_meta( string $meta ): bool {
		return isset( self::FROM_META[ $meta ] ) || in_array( $meta, self::COMPUTED_META, true )
			|| 0 === strpos( $meta, self::SCHEMA_PREFIX ) || 0 === strpos( $meta, self::SHORTCUT_PREFIX );
	}

	public const CARD_TYPES = [ 'summary', 'summary_large_image' ];

	/** Rank Math 有沒有啟用。 */
	public static function active(): bool {
		return class_exists( '\RankMath\Helper' ) || defined( 'RANK_MATH_VERSION' );
	}

	/**
	 * 驗證並算出要寫的 meta（唯讀）。
	 *
	 * @param array<string, mixed> $rm          rank_math 物件。
	 * @param int                  $product_id  商品（0＝新商品）。
	 * @param int[]                $category_ids 寫入後的商品分類（主要分類要在裡面）。
	 * @param bool                 $file         檔案匯入的列（焦點關鍵字超過上限時照存並警告）。
	 * @return array{set: array<string, mixed>, errors: string[], warnings: string[], before: array<string, string>, after: array<string, string>}
	 *         set：meta => 值（null＝刪除）。
	 */
	public static function plan( array $rm, int $product_id, array $category_ids, bool $file = false ): array {
		$out = [
			'set'      => [],
			'errors'   => [],
			'warnings' => [],
			'before'   => [],
			'after'    => [],
		];
		if ( [] === $rm ) {
			return $out;
		}
		if ( ! self::active() ) {
			$out['warnings'][] = __( 'Rank Math 沒有啟用，rank_math 略過沒有寫。', 'ys-mcp' );
			return $out;
		}
		$caps = [];
		foreach ( $rm as $key => $value ) {
			$key = (string) $key;
			$set = self::one( $key, $value, $category_ids, $out, $file );
			if ( null === $set ) {
				continue;
			}
			$caps[ self::cap_of( $key ) ] = true;
			foreach ( $set as $meta => $v ) {
				$out['set'][ $meta ] = $v;
			}
		}
		foreach ( array_keys( $caps ) as $cap ) {
			if ( ! current_user_can( $cap ) ) {
				$out['errors'][] = sprintf( /* translators: %s: 內容 */ __( 'rank_math：綁定的 WordPress 帳號沒有 %s 權限（Rank Math → 角色管理員）。', 'ys-mcp' ), $cap );
			}
		}
		if ( [] !== $out['errors'] ) {
			$out['set'] = [];
			return $out;
		}
		foreach ( $out['set'] as $meta => $v ) {
			if ( self::SCHEMA_SET === $meta ) {
				self::schema_changes( (array) $v, $product_id, $out );
				continue;
			}
			$old                   = $product_id > 0 ? get_post_meta( $product_id, $meta, true ) : '';
			$out['before'][ $meta ] = self::show( $old );
			$out['after'][ $meta ]  = null === $v ? __( '（清除）', 'ys-mcp' ) : self::show( $v );
			if ( $out['before'][ $meta ] === $out['after'][ $meta ] ) {
				unset( $out['before'][ $meta ], $out['after'][ $meta ] );
			}
		}
		$twitter_own = array_intersect_key( $out['set'], array_flip( [ 'rank_math_twitter_title', 'rank_math_twitter_description', 'rank_math_twitter_image_id' ] ) );
		$use_fb      = array_key_exists( 'rank_math_twitter_use_facebook', $out['set'] ) ? (string) $out['set']['rank_math_twitter_use_facebook'] : ( $product_id > 0 ? (string) get_post_meta( $product_id, 'rank_math_twitter_use_facebook', true ) : '' );
		if ( 'off' !== $use_fb && [] !== array_filter( $twitter_own, static fn( $v ): bool => null !== $v && '' !== $v ) ) {
			$out['warnings'][] = __( 'rank_math：X 目前沿用 Facebook 的值，twitter_title／twitter_description／twitter_image_id 前台不會用；要用請一起給 twitter_use_facebook: false。', 'ys-mcp' );
		}
		return $out;
	}

	/**
	 * 一個鍵。
	 *
	 * @param string               $key          鍵。
	 * @param mixed                $value        值。
	 * @param int[]                $category_ids 商品分類。
	 * @param array<string, mixed> $out          （傳址）錯誤、警告。
	 * @param bool                 $file         檔案匯入的列。
	 * @return array<string, mixed>|null meta => 值；錯誤回 null。
	 */
	private static function one( string $key, $value, array $category_ids, array &$out, bool $file ): ?array {
		$clear = null === $value || '' === $value || ( is_array( $value ) && [] === $value && in_array( $key, [ 'robots', 'advanced_robots', 'focus_keywords' ], true ) );
		if ( isset( self::TEXT[ $key ] ) ) {
			[ $meta, $max ] = self::TEXT[ $key ];
			if ( $clear ) {
				return [ $meta => null ];
			}
			if ( ! is_scalar( $value ) ) {
				$out['errors'][] = sprintf( /* translators: %s: 欄位 */ __( 'rank_math.%s 要是文字。', 'ys-mcp' ), $key );
				return null;
			}
			$text = self::plain( (string) $value );
			if ( mb_strlen( $text ) > $max ) {
				$out['errors'][] = sprintf( /* translators: 1: 欄位 2: 上限 */ __( 'rank_math.%1$s 超過 %2$s 字。', 'ys-mcp' ), $key, $max );
				return null;
			}
			if ( '' === $text ) {
				return [ $meta => null ];
			}
			if ( null !== self::shortcode_error( $text, "rank_math.{$key}", $out ) ) {
				return null;
			}
			$soft = [ 'title' => 60, 'description' => 160 ][ $key ] ?? 0;
			if ( $soft > 0 && mb_strlen( $text ) > $soft ) {
				$out['warnings'][] = sprintf( /* translators: 1: 欄位 2: 內容 3: 內容 */ __( 'rank_math.%1$s 有 %2$s 字，超過建議的 %3$s 字，搜尋結果可能被截斷。', 'ys-mcp' ), $key, mb_strlen( $text ), $soft );
			}
			return [ $meta => $text ];
		}
		if ( isset( self::IMAGE[ $key ] ) ) {
			[ $url_meta, $id_meta ] = self::IMAGE[ $key ];
			if ( $clear || 0 === $value || '0' === $value ) {
				return [
					$url_meta => null,
					$id_meta  => null,
				];
			}
			$aid = is_numeric( $value ) ? (int) $value : 0;
			$url = $aid > 0 && 'attachment' === get_post_type( $aid ) && wp_attachment_is_image( $aid ) ? (string) wp_get_attachment_url( $aid ) : '';
			if ( '' === $url ) {
				$out['errors'][] = sprintf( /* translators: 1: 欄位 2: ID */ __( 'rank_math.%1$s：媒體 #%2$s 不存在或不是圖片。', 'ys-mcp' ), $key, $aid );
				return null;
			}
			return [
				$url_meta => $url,
				$id_meta  => (string) $aid,
			];
		}
		switch ( $key ) {
			case 'focus_keywords':
				if ( $clear ) {
					return [ 'rank_math_focus_keyword' => null ];
				}
				$list = [];
				foreach ( is_array( $value ) ? $value : explode( ',', (string) $value ) as $kw ) {
					$kw = self::plain( str_replace( ',', ' ', is_scalar( $kw ) ? (string) $kw : '' ) );
					if ( '' !== $kw && ! in_array( $kw, $list, true ) ) {
						$list[] = mb_substr( $kw, 0, 100 );
					}
				}
				if ( count( $list ) > YSRankMathTools::max_keywords() ) {
					// 檔案裡是既有的資料（別的匯出檔、別的匯入外掛寫過的）：多幾個關鍵字不擋整列。
					if ( ! $file || count( $list ) > YSRankMathTools::MAX_KEYWORDS ) {
						$out['errors'][] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), 'rank_math.focus_keywords', YSRankMathTools::keywords_text( count( $list ) ) );
						return null;
					}
					$out['warnings'][] = sprintf( /* translators: 1: 數量 2: 內容 */ __( 'rank_math.focus_keywords 有 %1$s 個，超過這個網站的 Rank Math 編輯畫面能放的 %2$s 個；照檔案全部存。', 'ys-mcp' ), count( $list ), YSRankMathTools::max_keywords() );
				}
				if ( null !== self::shortcode_error( $list, 'rank_math.focus_keywords', $out ) ) {
					return null;
				}
				return [ 'rank_math_focus_keyword' => [] === $list ? null : implode( ',', $list ) ];
			case 'pillar_content':
				return [ 'rank_math_pillar_content' => self::truthy( $value ) ? 'on' : null ];
			case 'primary_category':
				if ( $clear || 0 === $value ) {
					return [ 'rank_math_primary_product_cat' => null ];
				}
				$tid = YSWooImportTerms::find( YSWooImportTerms::CAT, is_numeric( $value ) ? (int) $value : $value );
				if ( is_wp_error( $tid ) ) {
					$out['errors'][] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), 'rank_math.primary_category', $tid->get_error_message() );
					return null;
				}
				if ( ! in_array( $tid, array_map( 'intval', $category_ids ), true ) ) {
					$out['errors'][] = sprintf( /* translators: %s: 內容 */ __( 'rank_math.primary_category：分類 #%s 不是這個商品的分類（主要分類要是商品分類之一）。', 'ys-mcp' ), $tid );
					return null;
				}
				return [ 'rank_math_primary_product_cat' => (string) $tid ];
			case 'robots':
				if ( $clear ) {
					return [ 'rank_math_robots' => null ];
				}
				$robots = YSRankMathTools::normalize_robots( is_array( $value ) ? $value : array_map( 'trim', explode( ',', (string) $value ) ) );
				if ( is_wp_error( $robots ) ) {
					$out['errors'][] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), 'rank_math.robots', $robots->get_error_message() );
					return null;
				}
				if ( in_array( 'noindex', $robots, true ) ) {
					$out['warnings'][] = __( 'rank_math.robots 有 noindex：這個商品會從搜尋引擎消失。', 'ys-mcp' );
				}
				return [ 'rank_math_robots' => $robots ];
			case 'advanced_robots':
				if ( $clear ) {
					return [ 'rank_math_advanced_robots' => null ];
				}
				$adv = YSRankMathTools::normalize_advanced( $value );
				if ( is_wp_error( $adv ) ) {
					$out['errors'][] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), 'rank_math.advanced_robots', $adv->get_error_message() );
					return null;
				}
				return [ 'rank_math_advanced_robots' => [] === $adv ? null : $adv ];
			case 'canonical_url':
				if ( $clear ) {
					return [ 'rank_math_canonical_url' => null ];
				}
				$url = YSRankMathTools::validate_canonical( is_scalar( $value ) ? (string) $value : '' );
				if ( is_wp_error( $url ) ) {
					$out['errors'][] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), 'rank_math.canonical_url', $url->get_error_message() );
					return null;
				}
				return [ 'rank_math_canonical_url' => '' === $url ? null : $url ];
			case 'twitter_use_facebook':
				if ( $clear ) {
					return [ 'rank_math_twitter_use_facebook' => null ];
				}
				return [ 'rank_math_twitter_use_facebook' => self::truthy( $value ) ? 'on' : 'off' ];
			case 'twitter_card_type':
				if ( $clear ) {
					return [ 'rank_math_twitter_card_type' => null ];
				}
				if ( ! in_array( $value, self::CARD_TYPES, true ) ) {
					$out['errors'][] = sprintf( /* translators: %s: 清單 */ __( 'rank_math.twitter_card_type 只能是 %s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), self::CARD_TYPES ) );
					return null;
				}
				return [ 'rank_math_twitter_card_type' => (string) $value ];
			case 'rich_snippet':
				if ( $clear ) {
					return [ 'rank_math_rich_snippet' => null ];
				}
				$choices = self::rich_snippet_choices();
				$type    = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
				if ( ! in_array( $type, $choices, true ) ) {
					$out['errors'][] = sprintf( /* translators: %s: 清單 */ __( 'rank_math.rich_snippet 只能是 %s（off＝不輸出）。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $choices ) );
					return null;
				}
				return [ 'rank_math_rich_snippet' => $type ];
			case 'schema':
				return self::plan_schemas( $value, $clear, $out );
		}
		$out['errors'][] = sprintf( /* translators: 1: 內容 2: 清單 */ __( 'rank_math 不認得 %1$s（可用：%2$s）。', 'ys-mcp' ), mb_substr( $key, 0, 40 ), implode( __( '、', 'ys-mcp' ), self::KEYS ) );
		return null;
	}

	/**
	 * rich_snippet 可用的值（Rank Math 的 Helper::choices_rich_snippet_types( true, 'product' ) 的鍵，含 off）。
	 *
	 * @return string[]
	 */
	public static function rich_snippet_choices(): array {
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'choices_rich_snippet_types' ) ) {
			return array_values( array_map( 'strval', array_keys( (array) \RankMath\Helper::choices_rich_snippet_types( true, 'product' ) ) ) );
		}
		return [ 'off', 'article', 'book', 'course', 'event', 'jobposting', 'music', 'product', 'recipe', 'restaurant', 'video', 'person', 'service', 'software' ];
	}

	/**
	 * schema：{ 類型: schema 物件或 null } 或 schema 物件的陣列；null（或空字串）＝刪掉全部。
	 *
	 * @param mixed                $value 值。
	 * @param bool                 $clear 是清除。
	 * @param array<string, mixed> $out   （傳址）錯誤、警告。
	 * @return array<string, mixed>|null [ SCHEMA_SET => { all: bool, types: { 類型: schema|null } } ]；錯誤回 null。
	 */
	private static function plan_schemas( $value, bool $clear, array &$out ): ?array {
		if ( $clear && ! is_array( $value ) ) {
			return [
				self::SCHEMA_SET => [
					'all'   => true,
					'types' => [],
				],
			];
		}
		if ( ! is_array( $value ) || [] === $value ) {
			$out['errors'][] = __( 'rank_math.schema 要是 { 類型: schema 物件 } 或 schema 物件的陣列（null＝刪掉這個商品所有 Rank Math schema）。', 'ys-mcp' );
			return null;
		}
		if ( array_key_exists( '@type', $value ) ) {
			$value = [ $value ]; // 只給一個 schema 物件。
		}
		$types = [];
		if ( self::is_list( $value ) ) {
			foreach ( $value as $i => $s ) {
				$r = self::schema_value( $s, "rank_math.schema[{$i}]", $out );
				if ( null === $r ) {
					return null;
				}
				if ( array_key_exists( $r[0], $types ) ) {
					$out['errors'][] = sprintf( /* translators: %s: 內容 */ __( 'rank_math.schema 有兩個 %s（同類型只能一個）。', 'ys-mcp' ), $r[0] );
					return null;
				}
				$types[ $r[0] ] = $r[1];
			}
		} else {
			foreach ( $value as $t => $s ) {
				$type = (string) preg_replace( '/[^a-zA-Z0-9]/', '', (string) $t );
				if ( '' === $type ) {
					$out['errors'][] = __( 'rank_math.schema 的鍵要是 schema 類型（英數，例 WooCommerceProduct）。', 'ys-mcp' );
					return null;
				}
				if ( null === $s || '' === $s ) {
					$types[ $type ] = null; // 刪掉這個類型。
					continue;
				}
				$r = self::schema_value( $s, "rank_math.schema.{$type}", $out );
				if ( null === $r ) {
					return null;
				}
				if ( $r[0] !== $type ) {
					$out['errors'][] = sprintf( /* translators: 1: 類型 2: 內容 */ __( 'rank_math.schema.%1$s 的 @type 是 %2$s，跟鍵對不上。', 'ys-mcp' ), $type, $r[0] );
					return null;
				}
				$types[ $type ] = $r[1];
			}
		}
		return [
			self::SCHEMA_SET => [
				'all'   => false,
				'types' => $types,
			],
		];
	}

	/**
	 * 一個 schema：驗型別，照 Rank Math 的 REST 存法清理（Rest\Sanitize 的 rank_math_schema → @type 只留英數 → wp_kses_post_deep）。
	 *
	 * @param mixed                $value 值。
	 * @param string               $where 訊息前綴。
	 * @param array<string, mixed> $out   （傳址）錯誤。
	 * @return array{0: string, 1: array<string, mixed>}|null [ 類型（第一個 @type）, 清理後的 schema ]；錯誤回 null。
	 */
	private static function schema_value( $value, string $where, array &$out ): ?array {
		if ( ! is_array( $value ) || [] === $value || self::is_list( $value ) ) {
			$out['errors'][] = sprintf( /* translators: %s: 位置 */ __( '%s 要是 schema 物件（有 @type 與 metadata，Rank Math 匯出的格式）。', 'ys-mcp' ), $where );
			return null;
		}
		if ( ! self::plain_data( $value, 0, 12 ) ) {
			$out['errors'][] = sprintf( /* translators: %s: 位置 */ __( '%s 太深（超過 12 層）或含不支援的值。', 'ys-mcp' ), $where );
			return null;
		}
		$json = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || mb_strlen( $json ) > self::MAX_SCHEMA ) {
			$out['errors'][] = sprintf( /* translators: 1: 位置 2: 上限 */ __( '%1$s 太大（上限 %2$s 字）。', 'ys-mcp' ), $where, self::MAX_SCHEMA );
			return null;
		}
		$raw  = $value['@type'] ?? null;
		$list = is_string( $raw ) ? [ $raw ] : ( is_array( $raw ) && self::is_list( $raw ) ? $raw : [] );
		foreach ( $list as $t ) {
			if ( ! is_string( $t ) || '' === preg_replace( '/[^a-zA-Z0-9]/', '', $t ) ) {
				$list = [];
				break;
			}
		}
		if ( [] === $list ) {
			$out['errors'][] = sprintf( /* translators: %s: 位置 */ __( '%s.@type 要是 schema 類型的字串或字串陣列（例 WooCommerceProduct）。', 'ys-mcp' ), $where );
			return null;
		}
		if ( ! is_array( $value['metadata'] ?? null ) || ( [] !== $value['metadata'] && self::is_list( $value['metadata'] ) ) ) {
			$out['errors'][] = sprintf( /* translators: %s: 位置 */ __( '%s.metadata 要是物件（Rank Math 的 schema 都有 metadata：title、type、isPrimary…）。', 'ys-mcp' ), $where );
			return null;
		}
		$short = $value['metadata']['shortcode'] ?? null;
		if ( null !== $short && ( ! is_string( $short ) || ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $short ) ) ) {
			$out['errors'][] = sprintf( /* translators: %s: 位置 */ __( '%s.metadata.shortcode 只能是英數、底線、連字號（最多 100 字）。', 'ys-mcp' ), $where );
			return null;
		}
		$clean = class_exists( '\RankMath\Rest\Sanitize' ) && method_exists( '\RankMath\Rest\Sanitize', 'get' )
			? \RankMath\Rest\Sanitize::get()->sanitize( 'rank_math_schema', $value )
			: self::sanitize_deep( $value );
		if ( ! is_array( $clean ) ) {
			$out['errors'][] = sprintf( /* translators: %s: 位置 */ __( '%s 清理後不是物件。', 'ys-mcp' ), $where );
			return null;
		}
		if ( is_array( $clean['@type'] ?? null ) ) {
			$clean['@type'] = array_values( array_map( static fn( $t ): string => (string) preg_replace( '/[^a-zA-Z0-9]/', '', (string) $t ), $clean['@type'] ) );
		} else {
			$clean['@type'] = (string) preg_replace( '/[^a-zA-Z0-9]/', '', (string) ( $clean['@type'] ?? '' ) );
		}
		$clean = wp_kses_post_deep( $clean );
		if ( null !== self::shortcode_error( $clean, $where, $out ) ) {
			return null;
		}
		$type  = is_array( $clean['@type'] ) ? (string) ( $clean['@type'][0] ?? '' ) : (string) $clean['@type'];
		if ( '' === $type ) {
			$out['errors'][] = sprintf( /* translators: %s: 位置 */ __( '%s.@type 清理後是空的。', 'ys-mcp' ), $where );
			return null;
		}
		return [ $type, $clean ];
	}

	/**
	 * 1.4.0 第五次審查 F1：文字、關鍵字、結構化資料也不收會讀資料的短代碼（匯入是新值，不跟舊值比）；有就記錯誤回訊息。
	 *
	 * @param mixed                $value 值。
	 * @param string               $where 位置。
	 * @param array<string, mixed> $out   結果（errors）。
	 */
	private static function shortcode_error( $value, string $where, array &$out ): ?string {
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $value, null, $where );
		if ( ! is_wp_error( $sc ) ) {
			return null;
		}
		$out['errors'][] = $sc->get_error_message();
		return $sc->get_error_message();
	}

	/**
	 * Rank Math 不在時的清理（同 Rank Math：鍵與純量值都當純文字）。
	 *
	 * @param array<mixed> $value 值。
	 * @return array<mixed>
	 */
	private static function sanitize_deep( array $value ): array {
		$out = [];
		foreach ( $value as $k => $v ) {
			$out[ is_int( $k ) ? $k : sanitize_text_field( (string) $k ) ] = is_array( $v ) ? self::sanitize_deep( $v ) : sanitize_text_field( is_scalar( $v ) ? (string) $v : '' );
		}
		return $out;
	}

	/**
	 * schema 的前 → 後（核准預覽標出：每個類型一行，另加一則警告）。
	 *
	 * @param array<string, mixed> $plan       { all, types }。
	 * @param int                  $product_id 商品（0＝新商品）。
	 * @param array<string, mixed> $out        （傳址）before、after、warnings。
	 */
	private static function schema_changes( array $plan, int $product_id, array &$out ): void {
		$existing = $product_id > 0 ? self::existing_schemas( $product_id ) : [];
		if ( ! empty( $plan['all'] ) ) {
			foreach ( $existing as $type => $values ) {
				$out['before'][ self::SCHEMA_PREFIX . $type ] = self::show( $values[0] ?? '' );
				$out['after'][ self::SCHEMA_PREFIX . $type ]  = __( '（刪除）', 'ys-mcp' );
			}
			if ( [] !== $existing ) {
				$out['warnings'][] = sprintf( /* translators: %s: 清單 */ __( 'rank_math.schema：會刪掉這個商品所有 Rank Math 結構化資料（%s）。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_keys( $existing ) ) );
			}
			return;
		}
		$set  = [];
		$drop = [];
		foreach ( (array) ( $plan['types'] ?? [] ) as $type => $schema ) {
			$type = (string) $type;
			$out['before'][ self::SCHEMA_PREFIX . $type ] = isset( $existing[ $type ] ) ? self::show( $existing[ $type ][0] ?? '' ) : '';
			$out['after'][ self::SCHEMA_PREFIX . $type ]  = null === $schema ? __( '（刪除）', 'ys-mcp' ) : self::show( $schema );
			if ( null === $schema ) {
				$drop[] = $type;
			} else {
				$set[] = sprintf( isset( $existing[ $type ] ) ? /* translators: %s: 結構化資料的類型 */ __( '%s（換掉現有的）', 'ys-mcp' ) : /* translators: %s: 內容 */ __( '%s（新增）', 'ys-mcp' ), $type );
			}
		}
		$msg = [];
		if ( [] !== $set ) {
			$msg[] = sprintf( /* translators: %s: 清單 */ __( '寫入 %s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $set ) );
		}
		if ( [] !== $drop ) {
			$msg[] = sprintf( /* translators: %s: 清單 */ __( '刪掉 %s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $drop ) );
		}
		if ( [] !== $msg ) {
			$out['warnings'][] = sprintf( /* translators: %s: 清單 */ __( 'rank_math.schema：Rank Math 結構化資料%s。', 'ys-mcp' ), implode( __( '；', 'ys-mcp' ), $msg ) );
		}
	}

	/**
	 * 商品現有的 Rank Math schema（類型 => 值的清單）。
	 *
	 * @param int $product_id 商品。
	 * @return array<string, array<int, mixed>>
	 */
	private static function existing_schemas( int $product_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_id", $product_id, $wpdb->esc_like( self::SCHEMA_PREFIX ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out  = [];
		foreach ( (array) $rows as $r ) {
			$out[ substr( (string) $r['meta_key'], strlen( self::SCHEMA_PREFIX ) ) ][] = maybe_unserialize( (string) $r['meta_value'] );
		}
		return $out;
	}

	/**
	 * 寫 schema（同 Rank Math 的 REST 存法：同類型既有的整個換掉、捷徑 meta 跟著換）。
	 *
	 * @param int                  $product_id 商品。
	 * @param array<string, mixed> $plan       { all, types }。
	 * @return true|\WP_Error
	 */
	private static function write_schemas( int $product_id, array $plan ) {
		global $wpdb;
		$types = (array) ( $plan['types'] ?? [] );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_id", $product_id, $wpdb->esc_like( self::SCHEMA_PREFIX ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $rows as $r ) {
			$type = substr( (string) $r['meta_key'], strlen( self::SCHEMA_PREFIX ) );
			if ( empty( $plan['all'] ) && ! array_key_exists( $type, $types ) ) {
				continue;
			}
			$old = maybe_unserialize( (string) $r['meta_value'] );
			if ( is_array( $old ) && is_string( $old['metadata']['shortcode'] ?? null ) && '' !== $old['metadata']['shortcode'] ) {
				delete_post_meta( $product_id, self::SHORTCUT_PREFIX . $old['metadata']['shortcode'] );
			}
			delete_metadata_by_mid( 'post', (int) $r['meta_id'] );
		}
		foreach ( $types as $type => $schema ) {
			if ( null === $schema ) {
				continue;
			}
			$mid = add_post_meta( $product_id, self::SCHEMA_PREFIX . $type, wp_slash( $schema ) );
			if ( ! $mid ) {
				return new \WP_Error( 'ys_mcp_import_rm_schema', "rank_math.schema：{$type} 寫不進去。" );
			}
			if ( is_string( $schema['metadata']['shortcode'] ?? null ) && '' !== $schema['metadata']['shortcode'] ) {
				update_post_meta( $product_id, self::SHORTCUT_PREFIX . $schema['metadata']['shortcode'], (int) $mid );
			}
		}
		wp_cache_delete( $product_id, 'post_meta' );
		$now = self::existing_schemas( $product_id );
		foreach ( $types as $type => $schema ) {
			$got = $now[ (string) $type ] ?? [];
			if ( null === $schema ? [] !== $got : ( 1 !== count( $got ) || ! self::same( $got[0], $schema ) ) ) {
				return new \WP_Error( 'ys_mcp_import_rm_readback', 'rank_math.schema：' . $type . ' 寫入後讀回不一致（可能被其他外掛改寫）。' );
			}
		}
		if ( ! empty( $plan['all'] ) && [] !== $now ) {
			return new \WP_Error( 'ys_mcp_import_rm_readback', 'rank_math.schema：刪除後還有 ' . implode( '、', array_keys( $now ) ) . '。' );
		}
		return true;
	}

	/**
	 * 陣列是不是清單（0、1、2… 連號）。
	 *
	 * @param array<mixed> $value 值。
	 */
	private static function is_list( array $value ): bool {
		return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * 鍵要的 Rank Math 能力。
	 *
	 * @param string $key 鍵。
	 */
	public static function cap_of( string $key ): string {
		if ( in_array( $key, [ 'rich_snippet', 'schema' ], true ) ) {
			return 'rank_math_onpage_snippet';
		}
		if ( in_array( $key, [ 'robots', 'advanced_robots', 'canonical_url' ], true ) ) {
			return 'rank_math_onpage_advanced';
		}
		if ( 0 === strpos( $key, 'facebook_' ) || 0 === strpos( $key, 'twitter_' ) ) {
			return 'rank_math_onpage_social';
		}
		return 'rank_math_onpage_general';
	}

	/**
	 * 寫入（呼叫端已經拍好整個商品的快照，失敗時整個還原）。
	 *
	 * @param int                  $product_id 商品。
	 * @param array<string, mixed> $set        plan() 的 set。
	 * @return true|\WP_Error
	 */
	public static function write( int $product_id, array $set ) {
		if ( isset( $set[ self::SCHEMA_SET ] ) ) {
			$done = self::write_schemas( $product_id, (array) $set[ self::SCHEMA_SET ] );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			unset( $set[ self::SCHEMA_SET ] );
		}
		foreach ( $set as $meta => $value ) {
			if ( null === $value ) {
				delete_post_meta( $product_id, $meta );
				continue;
			}
			update_post_meta( $product_id, $meta, is_string( $value ) ? wp_slash( $value ) : $value );
		}
		wp_cache_delete( $product_id, 'post_meta' );
		foreach ( $set as $meta => $value ) {
			$now = get_post_meta( $product_id, $meta, true );
			if ( null === $value ? metadata_exists( 'post', $product_id, $meta ) : ! self::same( $now, $value ) ) {
				return new \WP_Error( 'ys_mcp_import_rm_readback', 'rank_math：' . $meta . ' 寫入後讀回不一致（可能被其他外掛改寫）。' );
			}
		}
		return true;
	}

	/**
	 * 檔案匯入：meta 欄轉成 rank_math 物件；Rank Math 自己算的欄位略過。
	 *
	 * @param array<string, string> $meta     meta 鍵 => 原始字串（CSV 儲存格）。
	 * @param string[]              $warnings （傳址）警告。
	 * @return array<string, mixed>
	 */
	public static function from_meta( array $meta, array &$warnings ): array {
		$out     = [];
		$skipped = [];
		foreach ( $meta as $key => $raw ) {
			$key = (string) $key;
			// rank_math_schema_<類型>：一欄一個 schema（PHP 序列化或 JSON）；空的＝刪掉這個類型（empty_cells: clear 時才會進來）。
			if ( 0 === strpos( $key, self::SCHEMA_PREFIX ) ) {
				$type  = substr( $key, strlen( self::SCHEMA_PREFIX ) );
				$value = self::decode_cell( (string) $raw );
				$out['schema'][ $type ] = '' === $value ? null : $value;
				continue;
			}
			if ( isset( self::FROM_META[ $key ] ) ) {
				$target = self::FROM_META[ $key ];
				$value  = self::decode_cell( (string) $raw );
				if ( in_array( $target, [ 'robots' ], true ) && is_string( $value ) ) {
					$value = '' === $value ? [] : array_map( 'trim', explode( ',', $value ) );
				}
				if ( in_array( $target, [ 'pillar_content', 'twitter_use_facebook' ], true ) ) {
					$value = '' === $value ? null : self::truthy( $value );
				}
				if ( 'primary_category' === $target && is_string( $value ) && ctype_digit( $value ) ) {
					$value = (int) $value;
				}
				$out[ $target ] = $value;
				continue;
			}
			$skipped[] = $key;
		}
		if ( [] !== $skipped ) {
			$warnings[] = sprintf( /* translators: 1: 清單 2: 數量 */ __( 'Rank Math 自己算或不支援匯入的欄位略過：%1$s%2$s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_slice( $skipped, 0, 10 ) ), count( $skipped ) > 10 ? '…' : '' );
		}
		return $out;
	}

	/**
	 * CSV 儲存格的值：PHP 序列化的陣列（匯出工具常見）、JSON 陣列或物件、一般字串。
	 * 序列化只收陣列與純量（不建立任何物件），太長的不解。
	 *
	 * @param string $raw 原始字串。
	 * @return mixed
	 */
	public static function decode_cell( string $raw ) {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( strlen( $raw ) <= 40000 && preg_match( '/^a:\d+:\{/', $raw ) ) {
			$v = @unserialize( $raw, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- 只收陣列與純量，不建立物件
			if ( is_array( $v ) && self::plain_data( $v, 0, 12 ) ) {
				return $v;
			}
			return '';
		}
		if ( ( '[' === $raw[0] || '{' === $raw[0] ) && strlen( $raw ) <= 20000 ) {
			$v = json_decode( $raw, true );
			if ( is_array( $v ) ) {
				return $v;
			}
		}
		return $raw;
	}

	/**
	 * 陣列裡只有陣列與純量（沒有物件），而且不超過 $max 層。
	 *
	 * @param array<mixed> $value 值。
	 * @param int          $depth 深度。
	 * @param int          $max   最多幾層。
	 */
	private static function plain_data( array $value, int $depth = 0, int $max = 5 ): bool {
		if ( $depth > $max ) {
			return false;
		}
		foreach ( $value as $v ) {
			if ( is_object( $v ) || ( is_array( $v ) && ! self::plain_data( $v, $depth + 1, $max ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 純文字（拿掉標籤、換行收成空白）。
	 *
	 * @param string $value 值。
	 */
	private static function plain( string $value ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value, true ) ) );
	}

	/**
	 * 是不是「開」。
	 *
	 * @param mixed $value 值。
	 */
	private static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( is_scalar( $value ) ? (string) $value : '' ) ), [ '1', 'yes', 'true', 'on' ], true );
	}

	/**
	 * 顯示用。
	 *
	 * @param mixed $value 值。
	 */
	private static function show( $value ): string {
		if ( is_array( $value ) ) {
			return (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * 讀回比對。
	 *
	 * @param mixed $a 值。
	 * @param mixed $b 值。
	 */
	private static function same( $a, $b ): bool {
		if ( is_array( $a ) || is_array( $b ) ) {
			return maybe_serialize( $a ) === maybe_serialize( $b );
		}
		return (string) $a === (string) $b;
	}
}
