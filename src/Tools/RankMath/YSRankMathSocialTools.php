<?php
/**
 * rankmath：社群分享欄位（Facebook／X 的標題、描述、圖片）（1.2.5）
 *
 * 欄位與 Rank Math 1.0.283 原始碼核對（文章與分類項目的 meta 同名）：
 * - rank_math_facebook_title／rank_math_facebook_description、rank_math_twitter_title／rank_math_twitter_description：
 *   字串，Rank Math 自己用 wp_filter_nohtml_kses（includes/rest/class-sanitize.php）；空＝前台改用 SEO 標題／描述；
 * - rank_math_facebook_image（網址）＋rank_math_facebook_image_id、rank_math_twitter_image＋rank_math_twitter_image_id：
 *   前台用 _image_id 取圖（includes/opengraph/class-image.php），兩個一起寫；空＝用精選圖片或全站預設圖；
 * - rank_math_twitter_use_facebook：'on'／'off'，沒有這筆＝'on'（X 沿用 Facebook 的值；includes/opengraph/class-twitter.php）；
 * - rank_math_twitter_card_type：summary／summary_large_image（只有文章；分類項目、作者 Rank Math 不讀），空＝全站設定。
 * - 1.3.0 加作者（user_id，user meta 同名）：作者頁的 og 標題、描述、圖片讀 user meta（opengraph/class-opengraph.php、class-image.php
 *   set_author_image）；但「X 是否沿用 Facebook」Rank Math 在作者頁讀的是文章 meta（class-twitter.php use_facebook），不看使用者的設定。
 *   作者彙整關掉或作者 SEO 欄位關掉時不寫（同 rankmath-author-seo-update，YSRankMathAuthorTools::write_blocked）。
 *
 * 權限：讀要 edit_post／edit_term／edit_user；改另要 rank_math_onpage_social（Rank Math 社群分頁的能力）。
 * 寫入：expected_hash 樂觀鎖、讀回不一致就還原。不涉及 HPOS（文章、term、user meta）。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRankMathSocialTools {

	/** 文字欄位 => meta、上限。 */
	private const TEXT = [
		'facebook_title'       => [ 'rank_math_facebook_title', 200 ],
		'facebook_description' => [ 'rank_math_facebook_description', 500 ],
		'twitter_title'        => [ 'rank_math_twitter_title', 200 ],
		'twitter_description'  => [ 'rank_math_twitter_description', 500 ],
	];

	/** 圖片欄位 => [網址 meta, ID meta]。 */
	private const IMAGE = [
		'facebook_image_id' => [ 'rank_math_facebook_image', 'rank_math_facebook_image_id' ],
		'twitter_image_id'  => [ 'rank_math_twitter_image', 'rank_math_twitter_image_id' ],
	];

	/** X 卡片類型。 */
	public const CARD_TYPES = [ 'summary', 'summary_large_image' ];

	/** 可以 reset 的欄位。 */
	public const RESETTABLE = [ 'facebook_title', 'facebook_description', 'facebook_image_id', 'twitter_use_facebook', 'twitter_title', 'twitter_description', 'twitter_image_id', 'twitter_card_type' ];

	/* ───────────── 對象 ───────────── */

	/** 對象類型 => 讀取要的 meta capability。 */
	private const READ_CAPS = [
		'post' => 'edit_post',
		'term' => 'edit_term',
		'user' => 'edit_user',
	];

	/**
	 * 對象：給 post_id（文章）、taxonomy＋term_id（分類項目）或 user_id（作者彙整頁，1.3.0），只能擇一。
	 *
	 * @param mixed $input 輸入。
	 * @param bool  $write 寫入（文章狀態要可寫）。
	 * @return array{type: string, id: int, object: \WP_Post|\WP_Term|\WP_User}|\WP_Error
	 */
	private static function target( $input, bool $write ) {
		$input    = is_array( $input ) ? $input : [];
		$has_post = isset( $input['post_id'] );
		$has_term = isset( $input['term_id'] ) || isset( $input['taxonomy'] );
		$has_user = isset( $input['user_id'] );
		if ( 1 !== (int) $has_post + (int) $has_term + (int) $has_user ) {
			return new \WP_Error( 'ys_mcp_rm_social_target', '給 post_id（文章、頁面、商品）、taxonomy＋term_id（分類項目）或 user_id（作者彙整頁），只能擇一。' );
		}
		if ( $has_post ) {
			$post = YSRankMathTools::resolve_post( $input, $write );
			return is_wp_error( $post ) ? $post : [ 'type' => 'post', 'id' => (int) $post->ID, 'object' => $post ];
		}
		if ( $has_user ) {
			$user = YSRankMathAuthorTools::resolve_user( $input );
			return is_wp_error( $user ) ? $user : [ 'type' => 'user', 'id' => (int) $user->ID, 'object' => $user ];
		}
		$term = YSRankMathTermTools::resolve_term( $input );
		return is_wp_error( $term ) ? $term : [ 'type' => 'term', 'id' => (int) $term->term_id, 'object' => $term ];
	}

	/**
	 * 讀：edit_post／edit_term／edit_user。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		$t = self::target( $input, false );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		return YSPermission::object_cap( self::READ_CAPS[ $t['type'] ], $t['id'], '讀取社群分享設定' );
	}

	/**
	 * 改：edit_post／edit_term／edit_user＋rank_math_onpage_social。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update( $input = null ) {
		$ok = self::can_read( $input );
		if ( true !== $ok ) {
			return $ok;
		}
		return YSPermission::cap( 'rank_math_onpage_social', '修改社群分享設定（Facebook、X）' );
	}

	/* ───────────── 工具 ───────────── */

	/**
	 * rankmath-social-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$t = self::target( $input, false );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$meta = self::read_meta( $t );
		$fb   = [
			'title'       => self::field( $meta['facebook_title'], '沒設：用 SEO 標題' ),
			'description' => self::field( $meta['facebook_description'], '沒設：用 SEO 描述' ),
			'image'       => self::image_field( $meta['facebook_image_id'], $meta['facebook_image'], 'post' === $t['type'] ? '沒設：用精選圖片，再沒有就用全站預設分享圖' : '沒設：用全站預設分享圖' ),
		];
		$use  = 'off' !== $meta['twitter_use_facebook'];
		$note = $use ? 'X 沿用 Facebook 的標題、描述與圖片；下面三欄前台不會用。' : 'X 用下面自己的標題、描述與圖片。';
		if ( 'user' === $t['type'] ) {
			$note = '作者頁的 X 是否沿用 Facebook，Rank Math 不看這位使用者的設定（讀的是頁面上文章的設定，通常是沿用），所以 X 的標題、描述、圖片前台多半不會用。';
		}
		$tw = [
			'use_facebook' => [
				'value'  => $use,
				'source' => '' !== $meta['twitter_use_facebook'] ? 'meta' : 'default',
				'note'   => $note,
			],
			'title'        => self::field( $meta['twitter_title'], '沒設：用 SEO 標題' ),
			'description'  => self::field( $meta['twitter_description'], '沒設：用 SEO 描述' ),
			'image'        => self::image_field( $meta['twitter_image_id'], $meta['twitter_image'], '沒設：跟 Facebook 一樣的備援順序' ),
		];
		if ( 'post' === $t['type'] ) {
			$tw['card_type'] = [
				'value'  => '' !== $meta['twitter_card_type'] ? $meta['twitter_card_type'] : self::default_card_type(),
				'source' => '' !== $meta['twitter_card_type'] ? 'meta' : 'default',
			];
		}
		return [
			'target'   => self::describe( $t ),
			'facebook' => $fb,
			'twitter'  => $tw,
			'hash'     => self::hash( $meta ),
		];
	}

	/**
	 * rankmath-social-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$t     = self::target( $input, true );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		if ( 'user' === $t['type'] ) {
			$blocked = YSRankMathAuthorTools::write_blocked();
			if ( null !== $blocked ) {
				return $blocked;
			}
		}
		$before = self::read_meta( $t );
		if ( (string) ( $input['expected_hash'] ?? '' ) !== self::hash( $before ) ) {
			return new \WP_Error( 'ys_mcp_rm_content_changed', 'content_changed：讀取之後被改過（或 expected_hash 不對）。請重新呼叫 rankmath-social-get 拿新的 hash。' );
		}
		$reset = array_values( array_intersect( (array) ( $input['reset'] ?? [] ), self::RESETTABLE ) );
		if ( 'post' !== $t['type'] && ( array_key_exists( 'twitter_card_type', $input ) || in_array( 'twitter_card_type', $reset, true ) ) ) {
			return 'term' === $t['type']
				? new \WP_Error( 'ys_mcp_rm_social_card_term', '分類項目沒有 X 卡片類型（Rank Math 只在文章讀這個欄位）。' )
				: new \WP_Error( 'ys_mcp_rm_social_card_user', '作者沒有 X 卡片類型（Rank Math 只在文章讀這個欄位）。' );
		}
		$set  = []; // meta key => 值（'' ＝刪除）。
		$warn = [];

		foreach ( self::TEXT as $field => [ $key, $max ] ) {
			if ( in_array( $field, $reset, true ) ) {
				$set[ $key ] = '';
				continue;
			}
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			$value = self::plain( is_scalar( $input[ $field ] ) ? (string) $input[ $field ] : '' );
			if ( '' === $value ) {
				return new \WP_Error( 'ys_mcp_rm_empty', $field . ' 是空的；要清掉請用 reset: ["' . $field . '"]。' );
			}
			if ( mb_strlen( $value ) > $max ) {
				return new \WP_Error( 'ys_mcp_rm_too_long', $field . ' 超過 ' . $max . ' 字。' );
			}
			$set[ $key ] = $value;
		}
		foreach ( self::IMAGE as $field => [ $url_key, $id_key ] ) {
			if ( in_array( $field, $reset, true ) ) {
				$set[ $url_key ] = '';
				$set[ $id_key ]  = '';
				continue;
			}
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			$aid = is_numeric( $input[ $field ] ) ? (int) $input[ $field ] : 0;
			if ( $aid <= 0 || 'attachment' !== get_post_type( $aid ) || ! wp_attachment_is_image( $aid ) ) {
				return new \WP_Error( 'ys_mcp_bad_media', $field . '：媒體 #' . $aid . ' 不存在或不是圖片（要清掉請用 reset）。' );
			}
			$url = (string) wp_get_attachment_url( $aid );
			if ( '' === $url ) {
				return new \WP_Error( 'ys_mcp_bad_media', $field . '：媒體 #' . $aid . ' 沒有網址。' );
			}
			$set[ $url_key ] = $url;
			$set[ $id_key ]  = (string) $aid;
			$meta_img        = wp_get_attachment_metadata( $aid );
			if ( is_array( $meta_img ) && ( (int) ( $meta_img['width'] ?? 0 ) < 600 || (int) ( $meta_img['height'] ?? 0 ) < 315 ) ) {
				$warn[] = 'small_image：' . $field . ' 的圖只有 ' . (int) ( $meta_img['width'] ?? 0 ) . '×' . (int) ( $meta_img['height'] ?? 0 ) . '，分享時可能顯示成小圖（建議 1200×630）。';
			}
		}
		if ( in_array( 'twitter_use_facebook', $reset, true ) ) {
			$set['rank_math_twitter_use_facebook'] = '';
		} elseif ( array_key_exists( 'twitter_use_facebook', $input ) ) {
			$set['rank_math_twitter_use_facebook'] = $input['twitter_use_facebook'] ? 'on' : 'off';
		}
		if ( in_array( 'twitter_card_type', $reset, true ) ) {
			$set['rank_math_twitter_card_type'] = '';
		} elseif ( array_key_exists( 'twitter_card_type', $input ) ) {
			$card = (string) $input['twitter_card_type'];
			if ( ! in_array( $card, self::CARD_TYPES, true ) ) {
				return new \WP_Error( 'ys_mcp_rm_social_card', 'twitter_card_type 只能是 ' . implode( '、', self::CARD_TYPES ) . '。' );
			}
			$set['rank_math_twitter_card_type'] = $card;
		}
		if ( [] === $set ) {
			return new \WP_Error( 'ys_mcp_rm_nothing', '沒有要改的欄位（facebook_*、twitter_* 或 reset）。' );
		}
		// 1.4.0 第五次審查 F1：標題、描述也不收會讀資料的短代碼（跟目前存的值比，舊的照收並警告）。
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_fields( $set, static fn( string $k ) => metadata_exists( $t['type'], (int) $t['id'], $k ) ? get_metadata( $t['type'], (int) $t['id'], $k, true ) : null, 'rank_math' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		$warn = array_merge( $warn, $sc );
		$after_use = $set['rank_math_twitter_use_facebook'] ?? $before['twitter_use_facebook'];
		$touch_tw  = array_intersect_key( $set, array_flip( [ 'rank_math_twitter_title', 'rank_math_twitter_description', 'rank_math_twitter_image_id' ] ) );
		if ( 'off' !== $after_use && [] !== array_filter( $touch_tw, 'strlen' ) ) {
			$warn[] = 'twitter_use_facebook：X 目前沿用 Facebook 的值，剛改的 X 標題、描述或圖片前台不會用；要 X 用自己的值請一起送 twitter_use_facebook: false。';
		}
		if ( 'user' === $t['type'] && [] !== array_intersect_key( $set, array_flip( [ 'rank_math_twitter_use_facebook', 'rank_math_twitter_title', 'rank_math_twitter_description', 'rank_math_twitter_image_id' ] ) ) ) {
			$warn[] = 'author_page：作者頁的 X 是否沿用 Facebook，Rank Math 不看這位使用者的設定（讀的是頁面上文章的設定，通常是沿用），X 的欄位前台多半不會用；Facebook 的標題、描述、圖片會用。';
		}

		$type  = $t['type'];
		$id    = $t['id'];
		$write = static function ( string $key, string $value ) use ( $type, $id ): void {
			if ( 'user' === $type ) {
				'' === $value ? delete_user_meta( $id, $key ) : update_user_meta( $id, $key, wp_slash( $value ) );
			} elseif ( '' === $value ) {
				'post' === $type ? delete_post_meta( $id, $key ) : delete_term_meta( $id, $key );
			} else {
				'post' === $type ? update_post_meta( $id, $key, wp_slash( $value ) ) : update_term_meta( $id, $key, wp_slash( $value ) );
			}
		};
		$raw_before = self::raw( $t, array_keys( $set ) );
		foreach ( $set as $key => $value ) {
			$write( $key, $value );
		}
		$raw_after = self::raw( $t, array_keys( $set ) );
		foreach ( $set as $key => $value ) {
			if ( $raw_after[ $key ] !== $value ) {
				foreach ( $raw_before as $k => $v ) {
					$write( $k, $v );
				}
				return new \WP_Error( 'ys_mcp_rm_readback_failed', $key . ' 寫入後讀回不一致（可能被其他外掛改寫），已還原。' );
			}
		}
		if ( 'post' === $type ) {
			YSCachePurger::on_post( $id );
		} elseif ( 'term' === $type ) {
			clean_term_cache( $id, $t['object']->taxonomy );
			YSCachePurger::on_site_wide( __( '分類項目 SEO', 'ys-mcp' ) ); // 1.4.7：分類與使用者的欄位沒有 hook 可記，跟 SEO 標題的兩個工具一樣自己標記。
		} else {
			clean_user_cache( $id );
			YSCachePurger::on_site_wide( __( '作者頁 SEO', 'ys-mcp' ) );
		}
		$after = self::read_meta( $t );
		$label = [
			'post' => ' #' . $id,
			'term' => '分類項目 #' . $id,
			'user' => '作者 #' . $id,
		][ $type ];
		return [
			'message'  => '已更新' . $label . ' 的社群分享設定' . ( [] !== $reset ? '（' . implode( '、', $reset ) . ' 已清除）' : '' ) . '。',
			'hash'     => self::hash( $after ),
			'warnings' => $warn,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 讀全部欄位（不經快取）。
	 *
	 * @param array{type: string, id: int} $t 對象。
	 * @return array<string, string>
	 */
	private static function read_meta( array $t ): array {
		$keys = [
			'facebook_title'       => 'rank_math_facebook_title',
			'facebook_description' => 'rank_math_facebook_description',
			'facebook_image'       => 'rank_math_facebook_image',
			'facebook_image_id'    => 'rank_math_facebook_image_id',
			'twitter_use_facebook' => 'rank_math_twitter_use_facebook',
			'twitter_title'        => 'rank_math_twitter_title',
			'twitter_description'  => 'rank_math_twitter_description',
			'twitter_image'        => 'rank_math_twitter_image',
			'twitter_image_id'     => 'rank_math_twitter_image_id',
			'twitter_card_type'    => 'rank_math_twitter_card_type',
		];
		$raw = self::raw( $t, array_values( $keys ) );
		$out = [];
		foreach ( $keys as $field => $key ) {
			$out[ $field ] = $raw[ $key ];
		}
		return $out;
	}

	/**
	 * 讀原始 meta 字串。
	 *
	 * @param array{type: string, id: int} $t    對象。
	 * @param string[]                     $keys meta key。
	 * @return array<string, string>
	 */
	private static function raw( array $t, array $keys ): array {
		wp_cache_delete( $t['id'], $t['type'] . '_meta' );
		$out = [];
		foreach ( $keys as $key ) {
			if ( 'user' === $t['type'] ) {
				$v = get_user_meta( $t['id'], $key, true );
			} else {
				$v = 'post' === $t['type'] ? get_post_meta( $t['id'], $key, true ) : get_term_meta( $t['id'], $key, true );
			}
			$out[ $key ] = is_scalar( $v ) ? (string) $v : '';
		}
		return $out;
	}

	/**
	 * hash。
	 *
	 * @param array<string, string> $meta 欄位。
	 */
	public static function hash( array $meta ): string {
		return md5( (string) wp_json_encode( $meta ) );
	}

	/**
	 * 文字欄位的值與來源。
	 *
	 * @param string $value    值。
	 * @param string $fallback 沒設時前台用什麼。
	 * @return array<string, string>
	 */
	private static function field( string $value, string $fallback ): array {
		return '' !== $value ? [ 'value' => $value, 'source' => 'meta' ] : [ 'value' => '', 'source' => 'default', 'note' => $fallback ];
	}

	/**
	 * 圖片欄位。
	 *
	 * @param string $id       ID。
	 * @param string $url      存的網址。
	 * @param string $fallback 沒設時前台用什麼。
	 * @return array<string, mixed>
	 */
	private static function image_field( string $id, string $url, string $fallback ): array {
		if ( '' === $id && '' === $url ) {
			return [ 'media_id' => 0, 'url' => '', 'source' => 'default', 'note' => $fallback ];
		}
		$out = [ 'media_id' => (int) $id, 'url' => $url, 'source' => 'meta' ];
		if ( (int) $id > 0 && ! wp_attachment_is_image( (int) $id ) ) {
			$out['note'] = '媒體 #' . (int) $id . ' 已不存在或不是圖片，前台不會輸出這張。';
		}
		return $out;
	}

	/**
	 * 全站預設 X 卡片類型。
	 */
	private static function default_card_type(): string {
		$titles = get_option( 'rank-math-options-titles' );
		$type   = is_array( $titles ) && is_string( $titles['twitter_card_type'] ?? null ) ? $titles['twitter_card_type'] : '';
		return '' !== $type ? $type : 'summary_large_image';
	}

	/**
	 * 對象說明。
	 *
	 * @param array{type: string, id: int, object: \WP_Post|\WP_Term} $t 對象。
	 * @return array<string, mixed>
	 */
	private static function describe( array $t ): array {
		if ( 'user' === $t['type'] ) {
			return [
				'type'         => 'user',
				'id'           => $t['id'],
				'display_name' => (string) $t['object']->display_name,
				'link'         => (string) get_author_posts_url( $t['id'], $t['object']->user_nicename ),
			];
		}
		if ( 'post' === $t['type'] ) {
			return [
				'type'      => 'post',
				'id'        => $t['id'],
				'post_type' => $t['object']->post_type,
				'title'     => get_the_title( $t['object'] ),
				'link'      => (string) get_permalink( $t['object'] ),
			];
		}
		$link = get_term_link( $t['object'] );
		return [
			'type'     => 'term',
			'id'       => $t['id'],
			'taxonomy' => $t['object']->taxonomy,
			'name'     => $t['object']->name,
			'link'     => is_wp_error( $link ) ? '' : (string) $link,
		];
	}

	/**
	 * 純文字（同 YSRankMathTools::plain：不用 sanitize_text_field，避免吃掉 %title% 這類變數）。
	 *
	 * @param string $value 值。
	 */
	private static function plain( string $value ): string {
		$value = wp_strip_all_tags( $value, true );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return trim( $value );
	}
}
