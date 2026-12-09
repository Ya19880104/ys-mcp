<?php
/**
 * 商品匯入：每列的 rank_math（Rank Math SEO）——驗證、權限、轉成要寫的 meta、寫入與還原。
 *
 * 規則照 YS MCP Rank Math 工具包（rankmath-post-seo-update、rankmath-post-indexing-update、rankmath-social-update）：
 * - title（120 字）、description（320 字）、focus_keywords（最多 5 個，第一個是主關鍵字）、breadcrumb_title（120 字）、pillar_content：
 *   rank_math_onpage_general；純文字（拿掉標籤、換行收成空白），不用 sanitize_text_field（會吃掉 %date% 這類變數）。
 * - primary_category（商品分類 id 或「父 > 子」路徑，要是這個商品的分類之一）：rank_math_onpage_general。
 * - robots（index、noindex、follow、nofollow、noarchive、noimageindex、nosnippet，不能矛盾）、advanced_robots、canonical_url（只能本站）：
 *   rank_math_onpage_advanced。
 * - facebook_title、facebook_description、facebook_image_id、twitter_use_facebook、twitter_title、twitter_description、twitter_image_id、
 *   twitter_card_type：rank_math_onpage_social。
 * 值給 null 或空字串＝清掉（回到 Rank Math 的模板或預設）；robots、advanced_robots 給空陣列也是清掉。
 * Rank Math 沒啟用：整個 rank_math 略過、回警告（不擋這一列）。
 *
 * 檔案匯入的 meta 欄（rank_math_title、rank_math_robots…）由 from_meta() 轉成這裡的鍵；Rank Math 自己算的
 *（rank_math_seo_score、rank_math_og_content_image、rank_math_schema_*、rank_math_rich_snippet…）略過並警告。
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
	public const KEYS = [ 'title', 'description', 'focus_keywords', 'breadcrumb_title', 'pillar_content', 'primary_category', 'robots', 'advanced_robots', 'canonical_url', 'facebook_title', 'facebook_description', 'facebook_image_id', 'twitter_use_facebook', 'twitter_title', 'twitter_description', 'twitter_image_id', 'twitter_card_type' ];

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
	];

	/** 檔案匯入時略過的 Rank Math meta（Rank Math 自己算、或跟著另一欄走）。 */
	public const COMPUTED_META = [ 'rank_math_seo_score', 'rank_math_og_content_image', 'rank_math_rich_snippet', 'rank_math_facebook_image', 'rank_math_twitter_image', 'rank_math_internal_links_processed', 'rank_math_contentai_score', 'rank_math_analytic_object_id', 'rank_math_facebook_enable_image_overlay', 'rank_math_facebook_image_overlay', 'rank_math_twitter_enable_image_overlay', 'rank_math_twitter_image_overlay', 'rank_math_news_sitemap_robots', 'rank_math_lock_modified_date' ];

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
	 * @return array{set: array<string, mixed>, errors: string[], warnings: string[], before: array<string, string>, after: array<string, string>}
	 *         set：meta => 值（null＝刪除）。
	 */
	public static function plan( array $rm, int $product_id, array $category_ids ): array {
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
			$out['warnings'][] = 'Rank Math 沒有啟用，rank_math 略過沒有寫。';
			return $out;
		}
		$caps = [];
		foreach ( $rm as $key => $value ) {
			$key = (string) $key;
			$set = self::one( $key, $value, $category_ids, $out );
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
				$out['errors'][] = 'rank_math：綁定的 WordPress 帳號沒有 ' . $cap . ' 權限（Rank Math → 角色管理員）。';
			}
		}
		if ( [] !== $out['errors'] ) {
			$out['set'] = [];
			return $out;
		}
		foreach ( $out['set'] as $meta => $v ) {
			$old                   = $product_id > 0 ? get_post_meta( $product_id, $meta, true ) : '';
			$out['before'][ $meta ] = self::show( $old );
			$out['after'][ $meta ]  = null === $v ? '（清除）' : self::show( $v );
			if ( $out['before'][ $meta ] === $out['after'][ $meta ] ) {
				unset( $out['before'][ $meta ], $out['after'][ $meta ] );
			}
		}
		$twitter_own = array_intersect_key( $out['set'], array_flip( [ 'rank_math_twitter_title', 'rank_math_twitter_description', 'rank_math_twitter_image_id' ] ) );
		$use_fb      = array_key_exists( 'rank_math_twitter_use_facebook', $out['set'] ) ? (string) $out['set']['rank_math_twitter_use_facebook'] : ( $product_id > 0 ? (string) get_post_meta( $product_id, 'rank_math_twitter_use_facebook', true ) : '' );
		if ( 'off' !== $use_fb && [] !== array_filter( $twitter_own, static fn( $v ): bool => null !== $v && '' !== $v ) ) {
			$out['warnings'][] = 'rank_math：X 目前沿用 Facebook 的值，twitter_title／twitter_description／twitter_image_id 前台不會用；要用請一起給 twitter_use_facebook: false。';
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
	 * @return array<string, mixed>|null meta => 值；錯誤回 null。
	 */
	private static function one( string $key, $value, array $category_ids, array &$out ): ?array {
		$clear = null === $value || '' === $value || ( is_array( $value ) && [] === $value && in_array( $key, [ 'robots', 'advanced_robots', 'focus_keywords' ], true ) );
		if ( isset( self::TEXT[ $key ] ) ) {
			[ $meta, $max ] = self::TEXT[ $key ];
			if ( $clear ) {
				return [ $meta => null ];
			}
			if ( ! is_scalar( $value ) ) {
				$out['errors'][] = "rank_math.{$key} 要是文字。";
				return null;
			}
			$text = self::plain( (string) $value );
			if ( mb_strlen( $text ) > $max ) {
				$out['errors'][] = "rank_math.{$key} 超過 {$max} 字。";
				return null;
			}
			if ( '' === $text ) {
				return [ $meta => null ];
			}
			$soft = [ 'title' => 60, 'description' => 160 ][ $key ] ?? 0;
			if ( $soft > 0 && mb_strlen( $text ) > $soft ) {
				$out['warnings'][] = "rank_math.{$key} 有 " . mb_strlen( $text ) . " 字，超過建議的 {$soft} 字，搜尋結果可能被截斷。";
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
				$out['errors'][] = "rank_math.{$key}：媒體 #{$aid} 不存在或不是圖片。";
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
				if ( count( $list ) > 5 ) {
					$out['errors'][] = 'rank_math.focus_keywords 最多 5 個（第一個是主關鍵字）。';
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
					$out['errors'][] = 'rank_math.primary_category：' . $tid->get_error_message();
					return null;
				}
				if ( ! in_array( $tid, array_map( 'intval', $category_ids ), true ) ) {
					$out['errors'][] = 'rank_math.primary_category：分類 #' . $tid . ' 不是這個商品的分類（主要分類要是商品分類之一）。';
					return null;
				}
				return [ 'rank_math_primary_product_cat' => (string) $tid ];
			case 'robots':
				if ( $clear ) {
					return [ 'rank_math_robots' => null ];
				}
				$robots = YSRankMathTools::normalize_robots( is_array( $value ) ? $value : array_map( 'trim', explode( ',', (string) $value ) ) );
				if ( is_wp_error( $robots ) ) {
					$out['errors'][] = 'rank_math.robots：' . $robots->get_error_message();
					return null;
				}
				if ( in_array( 'noindex', $robots, true ) ) {
					$out['warnings'][] = 'rank_math.robots 有 noindex：這個商品會從搜尋引擎消失。';
				}
				return [ 'rank_math_robots' => $robots ];
			case 'advanced_robots':
				if ( $clear ) {
					return [ 'rank_math_advanced_robots' => null ];
				}
				$adv = YSRankMathTools::normalize_advanced( $value );
				if ( is_wp_error( $adv ) ) {
					$out['errors'][] = 'rank_math.advanced_robots：' . $adv->get_error_message();
					return null;
				}
				return [ 'rank_math_advanced_robots' => [] === $adv ? null : $adv ];
			case 'canonical_url':
				if ( $clear ) {
					return [ 'rank_math_canonical_url' => null ];
				}
				$url = YSRankMathTools::validate_canonical( is_scalar( $value ) ? (string) $value : '' );
				if ( is_wp_error( $url ) ) {
					$out['errors'][] = 'rank_math.canonical_url：' . $url->get_error_message();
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
					$out['errors'][] = 'rank_math.twitter_card_type 只能是 ' . implode( '、', self::CARD_TYPES ) . '。';
					return null;
				}
				return [ 'rank_math_twitter_card_type' => (string) $value ];
		}
		$out['errors'][] = 'rank_math 不認得 ' . mb_substr( $key, 0, 40 ) . '（可用：' . implode( '、', self::KEYS ) . '）。';
		return null;
	}

	/**
	 * 鍵要的 Rank Math 能力。
	 *
	 * @param string $key 鍵。
	 */
	public static function cap_of( string $key ): string {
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
			$warnings[] = 'Rank Math 自己算或不支援匯入的欄位略過：' . implode( '、', array_slice( $skipped, 0, 10 ) ) . ( count( $skipped ) > 10 ? '…' : '' ) . '。';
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
		if ( strlen( $raw ) <= 20000 && preg_match( '/^a:\d+:\{/', $raw ) ) {
			$v = @unserialize( $raw, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- 只收陣列與純量，不建立物件
			if ( is_array( $v ) && self::plain_data( $v ) ) {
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
	 * 陣列裡只有陣列與純量（沒有物件）。
	 *
	 * @param array<mixed> $value 值。
	 * @param int          $depth 深度。
	 */
	private static function plain_data( array $value, int $depth = 0 ): bool {
		if ( $depth > 5 ) {
			return false;
		}
		foreach ( $value as $v ) {
			if ( is_object( $v ) || ( is_array( $v ) && ! self::plain_data( $v, $depth + 1 ) ) ) {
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
