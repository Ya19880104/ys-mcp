<?php
/**
 * 匯入工具的 Rank Math 欄位（1.4.0；posts-import 用，商品匯入也可以用）
 *
 * 列裡的 rank_math 物件一律交給 Rank Math 工具包既有的寫入邏輯，不另寫一套：
 * - title、description、focus_keyword、pillar_content、primary_terms → YSRankMathTools::seo_update()
 *  （同 rankmath-post-seo-update：純文字、長度、關鍵字個數、主要分類要已掛在這篇、讀回不一致就還原）；
 * - robots、canonical_url → YSRankMathTools::indexing_update()（同 rankmath-post-indexing-update：值只收已知的、不能互相矛盾、
 *   canonical 只能是本站、首頁不能 noindex）；
 * - facebook_*、twitter_* → YSRankMathSocialTools::update()（同 rankmath-social-update）。
 * 每一段先用對應的 get 拿 hash 再寫（樂觀鎖照舊）。任何一段失敗：用寫之前的快照把這篇的 Rank Math meta 全部還原。
 *
 * 空字串、空陣列、null＝這一欄不改（匯入資料常有空欄位）；要清掉 Rank Math 欄位請用 rankmath-post-seo-update 的 reset。
 * Rank Math 沒啟用時不寫，回警告。
 * 權限（呼叫端檢查）：標題描述類要 rank_math_onpage_general，robots／canonical 要 rank_math_onpage_advanced，社群要 rank_math_onpage_social。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

defined( 'ABSPATH' ) || exit;

final class YSRankMathImport {

	/** 走 seo_update 的欄位。 */
	public const SEO_FIELDS = [ 'title', 'description', 'focus_keyword', 'pillar_content', 'primary_terms' ];

	/** 走 indexing_update 的欄位。 */
	public const INDEXING_FIELDS = [ 'robots', 'canonical_url' ];

	/** 走社群工具的欄位。 */
	public const SOCIAL_FIELDS = [ 'facebook_title', 'facebook_description', 'facebook_image_id', 'twitter_use_facebook', 'twitter_title', 'twitter_description', 'twitter_image_id', 'twitter_card_type' ];

	/** 各段要的能力 => 說明。 */
	private const CAPS = [
		'seo'      => [ 'rank_math_onpage_general', '修改 Rank Math SEO 標題、描述、焦點關鍵字' ],
		'indexing' => [ 'rank_math_onpage_advanced', '修改 Rank Math 索引設定（robots、canonical）' ],
		'social'   => [ 'rank_math_onpage_social', '修改 Rank Math 社群分享設定' ],
	];

	/** 會動到的文章 meta（還原用；主要分類另外依分類法加）。 */
	private const META_KEYS = [
		'rank_math_title',
		'rank_math_description',
		'rank_math_focus_keyword',
		'rank_math_pillar_content',
		'rank_math_robots',
		'rank_math_advanced_robots',
		'rank_math_canonical_url',
		'rank_math_breadcrumb_title',
		'rank_math_facebook_title',
		'rank_math_facebook_description',
		'rank_math_facebook_image',
		'rank_math_facebook_image_id',
		'rank_math_twitter_use_facebook',
		'rank_math_twitter_title',
		'rank_math_twitter_description',
		'rank_math_twitter_image',
		'rank_math_twitter_image_id',
		'rank_math_twitter_card_type',
	];

	/** Rank Math 有沒有啟用。 */
	public static function active(): bool {
		return defined( 'RANK_MATH_VERSION' );
	}

	/**
	 * 列格式的 JSON schema。
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		return [
			'type'                 => 'object',
			'description'          => 'Rank Math SEO（Rank Math 沒啟用時略過並回警告）。空字串或空陣列＝這一欄不改。',
			'properties'           => [
				'title'                => [ 'type' => 'string', 'maxLength' => 1000, 'description' => 'SEO 標題（純文字，≤120 字，可含 %title% %sep% %sitename%）。' ],
				'description'          => [ 'type' => 'string', 'maxLength' => 2000, 'description' => 'SEO 描述（純文字，≤320 字）。' ],
				'focus_keyword'        => [
					'type'        => [ 'string', 'array' ],
					'items'       => [ 'type' => 'string', 'maxLength' => 200 ],
					'maxItems'    => YSRankMathTools::max_keywords(),
					'maxLength'   => max( 1000, 100 * YSRankMathTools::max_keywords() ),
					'description' => '焦點關鍵字：逗號分隔的字串或陣列，最多 ' . YSRankMathTools::max_keywords() . ' 個，第一個是主關鍵字（同 WP All Import 的 rank_math_focus_keyword）。',
				],
				'pillar_content'       => [ 'type' => 'boolean', 'description' => '基石內容。' ],
				'primary_terms'        => [
					'type'                 => 'object',
					'maxProperties'        => 5,
					'additionalProperties' => [ 'type' => [ 'integer', 'string' ] ],
					'description'          => '主要分類 {分類法: 項目 ID 或「父 > 子」路徑}，例 {"category": "新聞 > 國際"}；項目要在這一列的 taxonomies 裡（或已經掛在這篇）。',
				],
				'robots'               => [
					'type'        => 'array',
					'items'       => [ 'type' => 'string', 'enum' => [ 'index', 'noindex', 'follow', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ] ],
					'maxItems'    => 7,
					'description' => 'robots（例 ["noindex","follow"]）。noindex 會讓這篇從搜尋引擎消失。',
				],
				'canonical_url'        => [ 'type' => 'string', 'maxLength' => 2000, 'description' => 'canonical（只能是本站網址）。' ],
				'facebook_title'       => [ 'type' => 'string', 'maxLength' => 1000, 'description' => 'Facebook 標題（≤200 字）。' ],
				'facebook_description' => [ 'type' => 'string', 'maxLength' => 2000, 'description' => 'Facebook 描述（≤500 字）。' ],
				'facebook_image_id'    => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Facebook 圖片的媒體 ID。' ],
				'twitter_use_facebook' => [ 'type' => 'boolean', 'description' => 'X 沿用 Facebook 的值（沒設＝沿用）。' ],
				'twitter_title'        => [ 'type' => 'string', 'maxLength' => 1000, 'description' => 'X 標題（≤200 字）。' ],
				'twitter_description'  => [ 'type' => 'string', 'maxLength' => 2000, 'description' => 'X 描述（≤500 字）。' ],
				'twitter_image_id'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'X 圖片的媒體 ID。' ],
				'twitter_card_type'    => [ 'type' => 'string', 'enum' => YSRankMathSocialTools::CARD_TYPES, 'description' => 'X 卡片類型。' ],
			],
			'additionalProperties' => false,
		];
	}

	/**
	 * 去掉不改的欄位（空字串、空陣列、null）；focus_keyword 轉成清單。
	 *
	 * @param array<string, mixed> $rm 列的 rank_math。
	 * @return array<string, mixed>
	 */
	public static function clean( array $rm ): array {
		$out = [];
		foreach ( $rm as $key => $value ) {
			if ( null === $value || '' === $value || [] === $value ) {
				continue;
			}
			if ( is_string( $value ) ) {
				$value = trim( $value );
				if ( '' === $value ) {
					continue;
				}
			}
			if ( 'focus_keyword' === $key ) {
				$value = self::keywords( $value );
				if ( [] === $value ) {
					continue;
				}
			}
			$out[ (string) $key ] = $value;
		}
		return $out;
	}

	/**
	 * 焦點關鍵字清單（逗號分隔字串或陣列；去重、去空白）。
	 *
	 * @param mixed $value 值。
	 * @return string[]
	 */
	public static function keywords( $value ): array {
		$list = [];
		foreach ( is_array( $value ) ? $value : explode( ',', (string) $value ) as $kw ) {
			$kw = trim( wp_strip_all_tags( is_scalar( $kw ) ? (string) $kw : '' ) );
			if ( '' !== $kw && ! in_array( $kw, $list, true ) ) {
				$list[] = $kw;
			}
		}
		return $list;
	}

	/**
	 * 這些欄位要的能力（能力 => 說明）。
	 *
	 * @param array<string, mixed> $rm clean() 過的欄位。
	 * @return array<string, string>
	 */
	public static function caps( array $rm ): array {
		$out = [];
		foreach ( [ 'seo' => self::SEO_FIELDS, 'indexing' => self::INDEXING_FIELDS, 'social' => self::SOCIAL_FIELDS ] as $part => $fields ) {
			if ( [] !== array_intersect( array_keys( $rm ), $fields ) ) {
				$out[ self::CAPS[ $part ][0] ] = self::CAPS[ $part ][1];
			}
		}
		return $out;
	}

	/**
	 * 寫入前的檢查（不寫）：格式、長度、robots／canonical（用 Rank Math 工具包公開的驗證）、社群圖片、類型前台可見。
	 * 主要分類的項目由呼叫端解析（要跟列的分類一起看），這裡只看分類法。
	 *
	 * @param array<string, mixed> $rm        clean() 過的欄位。
	 * @param string               $post_type 文章類型。
	 * @return array{errors: string[], warnings: string[]}
	 */
	public static function check( array $rm, string $post_type ): array {
		$errors   = [];
		$warnings = [];
		if ( [] === $rm ) {
			return [ 'errors' => [], 'warnings' => [] ];
		}
		if ( ! self::active() ) {
			return [ 'errors' => [], 'warnings' => [ __( 'rank_math_inactive：這個網站沒有啟用 Rank Math，rank_math 欄位不會寫入。', 'ys-mcp' ) ] ];
		}
		if ( ! is_post_type_viewable( $post_type ) ) {
			$errors[] = 'rank_math：' . $post_type . ' 前台不公開，沒有 SEO 設定可改。';
			return [ 'errors' => $errors, 'warnings' => [] ];
		}
		$plain = static fn( $v ): string => trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( is_scalar( $v ) ? (string) $v : '', true ) ) );
		foreach ( [ 'title' => 120, 'description' => 320, 'facebook_title' => 200, 'facebook_description' => 500, 'twitter_title' => 200, 'twitter_description' => 500 ] as $field => $max ) {
			if ( ! array_key_exists( $field, $rm ) ) {
				continue;
			}
			$len = mb_strlen( $plain( $rm[ $field ] ) );
			if ( 0 === $len ) {
				$errors[] = 'rank_math.' . $field . ' 拿掉 HTML 後是空的。';
			} elseif ( $len > $max ) {
				$errors[] = 'rank_math.' . $field . ' 超過 ' . $max . ' 字（' . $len . ' 字）。';
			}
		}
		if ( isset( $rm['focus_keyword'] ) && count( (array) $rm['focus_keyword'] ) > YSRankMathTools::max_keywords() ) {
			$errors[] = 'rank_math.focus_keyword：' . YSRankMathTools::keywords_text( count( (array) $rm['focus_keyword'] ) );
		}
		// 1.4.0 第五次審查 F1：文字欄位也不收會讀資料的短代碼（匯入時先擋，不要等文章建好才在 rankmath 工具被拒）。
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( array_intersect_key( $rm, array_flip( [ 'title', 'description', 'focus_keyword', 'facebook_title', 'facebook_description', 'twitter_title', 'twitter_description' ] ) ), null, 'rank_math' );
		if ( is_wp_error( $sc ) ) {
			$errors[] = $sc->get_error_message();
		}
		if ( isset( $rm['robots'] ) ) {
			$robots = YSRankMathTools::normalize_robots( (array) $rm['robots'] );
			if ( is_wp_error( $robots ) ) {
				$errors[] = 'rank_math.robots：' . $robots->get_error_message();
			} elseif ( in_array( 'noindex', $robots, true ) ) {
				$warnings[] = __( 'noindex：rank_math.robots 有 noindex，這篇會從搜尋引擎消失。', 'ys-mcp' );
			}
		}
		if ( isset( $rm['canonical_url'] ) ) {
			$canonical = YSRankMathTools::validate_canonical( (string) $rm['canonical_url'] );
			if ( is_wp_error( $canonical ) ) {
				$errors[] = 'rank_math.canonical_url：' . $canonical->get_error_message();
			}
		}
		foreach ( [ 'facebook_image_id', 'twitter_image_id' ] as $field ) {
			if ( isset( $rm[ $field ] ) && ( 'attachment' !== get_post_type( (int) $rm[ $field ] ) || ! wp_attachment_is_image( (int) $rm[ $field ] ) ) ) {
				$errors[] = 'rank_math.' . $field . '：媒體 #' . (int) $rm[ $field ] . ' 不存在或不是圖片。';
			}
		}
		if ( isset( $rm['twitter_card_type'] ) && ! in_array( $rm['twitter_card_type'], YSRankMathSocialTools::CARD_TYPES, true ) ) {
			$errors[] = 'rank_math.twitter_card_type 只能是 ' . implode( '、', YSRankMathSocialTools::CARD_TYPES ) . '。';
		}
		if ( isset( $rm['primary_terms'] ) ) {
			foreach ( array_keys( (array) $rm['primary_terms'] ) as $tax ) {
				$object = get_taxonomy( (string) $tax );
				if ( ! $object instanceof \WP_Taxonomy || ! is_object_in_taxonomy( $post_type, (string) $tax ) ) {
					$errors[] = 'rank_math.primary_terms：' . $post_type . ' 沒有分類法「' . mb_substr( (string) $tax, 0, 40 ) . '」。';
				} elseif ( ! $object->hierarchical ) {
					$errors[] = 'rank_math.primary_terms：' . $tax . ' 不是階層式分類法，Rank Math 的主要分類只用在階層式分類法（例 category）。';
				}
			}
		}
		return [ 'errors' => $errors, 'warnings' => $warnings ];
	}

	/**
	 * 目前的值（給預覽與核准單的舊值；列格式的欄位名都對應 meta rank_math_<欄位>）。沒有回 null。
	 *
	 * @param int    $post_id 文章 ID。
	 * @param string $field   列格式的欄位名（title、robots…）。
	 * @return mixed
	 */
	public static function current( int $post_id, string $field ) {
		if ( ! in_array( $field, array_merge( self::SEO_FIELDS, self::INDEXING_FIELDS, self::SOCIAL_FIELDS ), true ) || 'primary_terms' === $field ) {
			return null;
		}
		$key = 'rank_math_' . $field;
		return metadata_exists( 'post', $post_id, $key ) ? get_post_meta( $post_id, $key, true ) : null;
	}

	/**
	 * 目前的主要分類（項目 ID；沒有回 0）。
	 *
	 * @param int    $post_id  文章 ID。
	 * @param string $taxonomy 分類法。
	 */
	public static function current_primary( int $post_id, string $taxonomy ): int {
		return (int) get_post_meta( $post_id, 'rank_math_primary_' . $taxonomy, true );
	}

	/**
	 * 快照：這篇會被動到的 Rank Math meta（含各分類法的主要分類）。還沒有的記 null。
	 *
	 * @param int $post_id 文章 ID。
	 * @return array<string, mixed>
	 */
	public static function snapshot( int $post_id ): array {
		wp_cache_delete( $post_id, 'post_meta' );
		$keys = self::META_KEYS;
		foreach ( get_object_taxonomies( (string) get_post_type( $post_id ) ) as $tax ) {
			$keys[] = 'rank_math_primary_' . $tax;
		}
		$out = [];
		foreach ( $keys as $key ) {
			$out[ $key ] = metadata_exists( 'post', $post_id, $key ) ? get_post_meta( $post_id, $key, true ) : null;
		}
		return $out;
	}

	/**
	 * 用快照還原。
	 *
	 * @param int                  $post_id 文章 ID。
	 * @param array<string, mixed> $snap    snapshot() 的結果。
	 */
	public static function restore( int $post_id, array $snap ): void {
		foreach ( $snap as $key => $value ) {
			if ( null === $value ) {
				delete_post_meta( $post_id, (string) $key );
			} else {
				update_post_meta( $post_id, (string) $key, is_string( $value ) ? wp_slash( $value ) : $value );
			}
		}
		wp_cache_delete( $post_id, 'post_meta' );
	}

	/**
	 * 寫入（照 Rank Math 工具包既有的三支寫入）。任何一段失敗就用快照還原、回錯誤。
	 *
	 * @param int                  $post_id 文章 ID。
	 * @param array<string, mixed> $rm      clean() 過的欄位。
	 * @param array<string, int>   $primary 主要分類（已解析成項目 ID）：分類法 => ID。
	 * @return array{written: string[], warnings: string[]}|\WP_Error
	 */
	public static function apply( int $post_id, array $rm, array $primary = [] ) {
		// 只給 primary_terms 時 $rm 是空的（主要分類另外傳進來），兩者都空才略過。
		if ( ( [] === $rm && [] === $primary ) || ! self::active() ) {
			return [ 'written' => [], 'warnings' => [] ];
		}
		$snap     = self::snapshot( $post_id );
		$written  = [];
		$warnings = [];
		$fail     = static function ( \WP_Error $e, string $part ) use ( $post_id, $snap ): \WP_Error {
			self::restore( $post_id, $snap );
			return new \WP_Error( (string) $e->get_error_code(), 'rank_math（' . $part . '）：' . $e->get_error_message() );
		};

		$seo = [];
		foreach ( [ 'title', 'description', 'pillar_content' ] as $field ) {
			if ( array_key_exists( $field, $rm ) ) {
				$seo[ $field ] = $rm[ $field ];
			}
		}
		if ( isset( $rm['focus_keyword'] ) ) {
			$seo['focus_keywords'] = array_values( (array) $rm['focus_keyword'] );
		}
		if ( [] !== $primary ) {
			$seo['primary_terms'] = $primary;
		}
		$hash = '';
		if ( [] !== $seo ) {
			$got = YSRankMathTools::seo_get( [ 'post_id' => $post_id ] );
			if ( is_wp_error( $got ) ) {
				return $fail( $got, 'seo' );
			}
			$done = YSRankMathTools::seo_update( [ 'post_id' => $post_id, 'expected_hash' => (string) $got['hash'] ] + $seo );
			if ( is_wp_error( $done ) ) {
				return $fail( $done, 'seo' );
			}
			$hash     = (string) ( $done['hash'] ?? '' );
			$warnings = array_merge( $warnings, (array) ( $done['warnings'] ?? [] ) );
			$written  = array_merge( $written, array_keys( array_intersect_key( $rm, array_flip( self::SEO_FIELDS ) ) ), [] !== $primary ? [ 'primary_terms' ] : [] );
		}

		$idx = array_intersect_key( $rm, array_flip( self::INDEXING_FIELDS ) );
		if ( [] !== $idx ) {
			if ( '' === $hash ) {
				$got = YSRankMathTools::seo_get( [ 'post_id' => $post_id ] );
				if ( is_wp_error( $got ) ) {
					return $fail( $got, 'robots／canonical' );
				}
				$hash = (string) $got['hash'];
			}
			$done = YSRankMathTools::indexing_update( [ 'post_id' => $post_id, 'expected_hash' => $hash ] + $idx );
			if ( is_wp_error( $done ) ) {
				return $fail( $done, 'robots／canonical' );
			}
			$warnings = array_merge( $warnings, (array) ( $done['warnings'] ?? [] ) );
			$written  = array_merge( $written, array_keys( $idx ) );
		}

		$social = array_intersect_key( $rm, array_flip( self::SOCIAL_FIELDS ) );
		if ( [] !== $social ) {
			$got = YSRankMathSocialTools::get( [ 'post_id' => $post_id ] );
			if ( is_wp_error( $got ) ) {
				return $fail( $got, '社群' );
			}
			$done = YSRankMathSocialTools::update( [ 'post_id' => $post_id, 'expected_hash' => (string) $got['hash'] ] + $social );
			if ( is_wp_error( $done ) ) {
				return $fail( $done, '社群' );
			}
			$warnings = array_merge( $warnings, (array) ( $done['warnings'] ?? [] ) );
			$written  = array_merge( $written, array_keys( $social ) );
		}
		return [
			'written'  => array_values( array_unique( $written ) ),
			'warnings' => array_values( array_map( 'strval', $warnings ) ),
		];
	}
}
