<?php
/**
 * multilingual：逐篇語言隱藏與重導、類型層級規則、slug 讀取（ys-translatepress-addons）
 *
 * - 逐篇規則：post meta _ys_tp_content_lang_mode（all｜exclude｜include；沒有＝跟隨類型）與 _ys_tp_content_lang_list。
 *   程式改這兩個 meta 時 ys-tp 會自動清隱藏清單快取（added/updated/deleted_post_meta → on_meta_change）。
 *   寫法照 ys-tp 自己的 save_meta()：inherit 刪兩個 meta、all 只留 mode、exclude／include 兩個都寫。
 * - 類型規則：設定表 content_pt_{type}、content_pt_hide_{type}_{語言小寫}、content_fb_{type}；經 YSTPAddonsSettingsRepo::set()
 *   寫入後 do_action( 'ys_tp_settings_saved', $keys )（與後台存檔同一條清快取路徑）。
 * - 全站重導設定（content_redirect_*、content_fb_parent、content_fb_global）只讀不寫（規格 §7.4 #9）。
 * - 語言代碼一律完全相符比對，不用 sanitize_key。
 *
 * @package YangSheep\MCP\Tools\Multilingual
 */

namespace YangSheep\MCP\Tools\Multilingual;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSMultilingualVisibility {

	public const META_MODE = '_ys_tp_content_lang_mode';
	public const META_LIST = '_ys_tp_content_lang_list';

	/** 逐篇規則的模式。 */
	public const MODES = [ 'inherit', 'all', 'exclude', 'include' ];

	/** 類型 fallback 的固定值（另有 page:{ID}）。 */
	public const FALLBACKS = [ 'inherit', 'home', 'post_archive', 'cpt_archive' ];

	/* ───────────── 純邏輯（selftest 測） ───────────── */

	/**
	 * 驗證逐篇規則；回傳正規化後的 list 與警告。
	 *
	 * @param string   $mode      模式。
	 * @param string[] $list      語言清單。
	 * @param string[] $published 已發佈語言。
	 * @param string   $default   預設語言。
	 * @return array{list: string[], warnings: string[]}|\WP_Error
	 */
	public static function validate_rule( string $mode, array $list, array $published, string $default ) {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return new \WP_Error( 'invalid_mode', 'mode 只能是 inherit、all、exclude、include。' );
		}
		if ( in_array( $mode, [ 'inherit', 'all' ], true ) ) {
			return [ 'list' => [], 'warnings' => [] ];
		}
		$clean = [];
		foreach ( $list as $code ) {
			$code = is_scalar( $code ) ? (string) $code : '';
			$ok   = YSMultilingualEnv::match_language( $code, $published );
			if ( true !== $ok ) {
				return $ok;
			}
			if ( ! in_array( $code, $clean, true ) ) {
				$clean[] = $code;
			}
		}
		if ( [] === $clean ) {
			return new \WP_Error(
				'invalid_list',
				'include' === $mode
					? 'include 至少要列一個語言（空清單等於所有語言都看不到）。'
					: 'exclude 至少要列一個語言；不隱藏任何語言請用 mode=all 或 inherit。'
			);
		}
		$hidden = 'exclude' === $mode ? $clean : array_values( array_diff( $published, $clean ) );
		if ( [] === array_diff( $published, $hidden ) ) {
			return new \WP_Error( 'invalid_list', '這樣設定會讓這篇在所有語言都看不到。要下架請改用文章狀態。' );
		}
		$warnings = [];
		if ( in_array( $default, $hidden, true ) ) {
			$warnings[] = '這篇在預設語言（' . $default . '）會被隱藏：用預設語言網址進來的訪客會被重導。';
		}
		return [ 'list' => $clean, 'warnings' => $warnings ];
	}

	/**
	 * 兩個語言清單內容相同（不看順序、區分大小寫）。
	 *
	 * @param string[] $a 清單。
	 * @param string[] $b 清單。
	 */
	public static function same_list( array $a, array $b ): bool {
		$a = array_values( array_unique( array_map( 'strval', $a ) ) );
		$b = array_values( array_unique( array_map( 'strval', $b ) ) );
		sort( $a, SORT_STRING );
		sort( $b, SORT_STRING );
		return $a === $b;
	}

	/**
	 * 驗證類型 fallback 值。
	 *
	 * @param string $value inherit、home、post_archive、cpt_archive 或 page:{已發佈頁面 ID}。
	 * @return true|\WP_Error
	 */
	public static function validate_fallback( string $value ) {
		if ( in_array( $value, self::FALLBACKS, true ) ) {
			return true;
		}
		if ( preg_match( '/^page:([1-9][0-9]*)$/', $value, $m ) ) {
			$page = get_post( (int) $m[1] );
			if ( $page instanceof \WP_Post && 'page' === $page->post_type && 'publish' === $page->post_status ) {
				return true;
			}
			return new \WP_Error( 'invalid_fallback', 'fallback 指定的頁面不存在或沒有發佈。' );
		}
		return new \WP_Error( 'invalid_fallback', 'fallback 只能是 inherit、home、post_archive、cpt_archive 或 page:{頁面 ID}。' );
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * slug-get 權限：TP 翻譯權限＋該文章 edit_post 或該分類 edit_term。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read_slug( $input = null ) {
		$check = YSMultilingualStrings::can_translate();
		if ( true !== $check ) {
			return $check;
		}
		$post_id = YSPermission::int_arg( $input, 'post_id' );
		$term_id = YSPermission::int_arg( $input, 'term_id' );
		if ( ( $post_id > 0 ) === ( $term_id > 0 ) ) {
			return new \WP_Error( 'invalid_target', 'post_id 與 term_id 要二選一。' );
		}
		if ( $post_id > 0 ) {
			return YSMultilingualStrings::can_translate_post( $input );
		}
		$term = get_term( $term_id );
		if ( ! $term instanceof \WP_Term ) {
			return new \WP_Error( 'term_not_found', '找不到這個分類項目（#' . $term_id . '）。' );
		}
		return YSPermission::object_cap( 'edit_term', $term_id, '編輯這個分類項目' );
	}

	/**
	 * type-rules-set 權限。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return true|\WP_Error
	 */
	public static function can_manage( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'manage_options', '修改內容類型的語言規則' );
	}

	/* ───────────── 讀取 ───────────── */

	/**
	 * 目前的逐篇規則。
	 *
	 * @param int $post_id 文章 ID。
	 * @return array{mode: string, list: string[]}
	 */
	public static function current_rule( int $post_id ): array {
		$mode = get_post_meta( $post_id, self::META_MODE, true );
		$mode = is_string( $mode ) && in_array( $mode, [ 'all', 'exclude', 'include' ], true ) ? $mode : 'inherit';
		$list = get_post_meta( $post_id, self::META_LIST, true );
		$list = is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : [];
		return [
			'mode' => $mode,
			'list' => 'inherit' === $mode || 'all' === $mode ? [] : $list,
		];
	}

	/**
	 * 套用語言規則的內容類型（ys-tp 的 applied_post_types）。
	 *
	 * @return string[]
	 */
	public static function applied_types(): array {
		$class = YSMultilingualEnv::rules_class();
		return method_exists( $class, 'applied_post_types' ) ? array_map( 'strval', (array) $class::applied_post_types() ) : [];
	}

	/**
	 * ys-tp 可以設語言規則的內容類型（公開、非媒體）。
	 *
	 * @return string[]
	 */
	public static function candidate_types(): array {
		$types = get_post_types( [ 'public' => true ], 'names' );
		unset( $types['attachment'] );
		return array_values( array_map( 'strval', $types ) );
	}

	/**
	 * 類型層級規則（languages-list 與 type-rules-set 用）。
	 *
	 * @param string $post_type 類型。
	 * @return array<string, mixed>
	 */
	public static function type_rule( string $post_type ): array {
		$class    = YSMultilingualEnv::rules_class();
		$hide     = [];
		$fallback = method_exists( $class, 'pt_fallback_default' ) ? (string) $class::pt_fallback_default( $post_type ) : 'inherit';
		foreach ( YSMultilingualEnv::published_languages() as $code ) {
			$hide[ $code ] = (bool) (int) YSMultilingualEnv::ystp_setting( 'content_pt_hide_' . $post_type . '_' . strtolower( $code ), 0 );
		}
		$object = get_post_type_object( $post_type );
		return [
			'post_type'   => $post_type,
			'label'       => $object ? (string) $object->labels->name : $post_type,
			'apply_rules' => in_array( $post_type, self::applied_types(), true ),
			'hide'        => $hide,
			'fallback'    => (string) YSMultilingualEnv::ystp_setting( 'content_fb_' . $post_type, $fallback ),
		];
	}

	/**
	 * 全站重導設定（只讀）。
	 *
	 * @return array<string, mixed>
	 */
	public static function redirect_settings(): array {
		return [
			'enabled'         => (bool) (int) YSMultilingualEnv::ystp_setting( 'content_redirect_enabled', 1 ),
			'status'          => (string) YSMultilingualEnv::ystp_setting( 'content_redirect_status', '302' ),
			'fallback_parent' => (bool) (int) YSMultilingualEnv::ystp_setting( 'content_fb_parent', 1 ),
			'fallback_global' => (string) YSMultilingualEnv::ystp_setting( 'content_fb_global', 'home' ),
		];
	}

	/**
	 * #4 post-visibility-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input ) {
		$post = YSMultilingualEnv::resolve_post( YSPermission::int_arg( $input, 'post_id' ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return self::snapshot( $post );
	}

	/**
	 * 一篇的語言可見度（get 與 set 共用）。
	 *
	 * @param \WP_Post $post 文章。
	 * @return array<string, mixed>
	 */
	private static function snapshot( \WP_Post $post ): array {
		$class   = YSMultilingualEnv::rules_class();
		$rule    = self::current_rule( $post->ID );
		$applied = in_array( $post->post_type, self::applied_types(), true );
		$default = YSMultilingualEnv::default_language();
		$codes   = YSMultilingualEnv::published_languages();
		$names   = YSMultilingualEnv::language_names( $codes );
		$langs   = [];
		foreach ( $codes as $code ) {
			$langs[] = [
				'code'        => $code,
				'name'        => $names[ $code ] ?? $code,
				'is_default'  => $code === $default,
				'hidden'      => (bool) $class::is_hidden( (int) $post->ID, $code ),
				'type_hidden' => (bool) $class::is_type_hidden( (string) $post->post_type, $code ),
				'url'         => YSMultilingualEnv::url_for_language( $code, (string) get_permalink( $post ) ),
			];
		}
		$out = [
			'post'         => YSMultilingualEnv::post_summary( $post ),
			'mode'         => $rule['mode'],
			'list'         => $rule['list'],
			'type_applied' => $applied,
			'languages'    => $langs,
			'redirect'     => self::redirect_settings(),
			'expected'     => [
				'expected_mode' => $rule['mode'],
				'expected_list' => $rule['list'],
			],
		];
		if ( ! $applied ) {
			$out['note'] = '這個內容類型沒有套用語言規則（type_applied=false）：列表仍會依逐篇規則排除，但單頁不會被重導。要整個類型套用，用 multilingual-type-rules-set 的 apply_rules。';
		}
		return $out;
	}

	/* ───────────── 寫入 ───────────── */

	/**
	 * #8 post-visibility-set。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function set( $input ) {
		$post = YSMultilingualEnv::resolve_post( YSPermission::int_arg( $input, 'post_id' ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$mode          = YSMultilingualEnv::str_arg( $input, 'mode' );
		$list          = is_array( $input ) && isset( $input['list'] ) && is_array( $input['list'] ) ? $input['list'] : [];
		$expected_mode = YSMultilingualEnv::str_arg( $input, 'expected_mode' );
		$expected_list = is_array( $input ) && isset( $input['expected_list'] ) && is_array( $input['expected_list'] ) ? array_map( 'strval', $input['expected_list'] ) : [];

		$check = self::validate_rule( $mode, $list, YSMultilingualEnv::published_languages(), YSMultilingualEnv::default_language() );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$lock = self::post_lock( $post->ID );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$before = self::current_rule( $post->ID );
		if ( $before['mode'] !== $expected_mode || ! self::same_list( $before['list'], $expected_list ) ) {
			return new \WP_Error( 'visibility_conflict', '這篇目前的語言規則是 mode=' . $before['mode'] . '、list=[' . implode( ',', $before['list'] ) . ']，和 expected 不同（可能有人剛改過）。請先用 multilingual-post-visibility-get 重讀。' );
		}

		if ( 'inherit' === $mode ) {
			delete_post_meta( $post->ID, self::META_MODE );
			delete_post_meta( $post->ID, self::META_LIST );
		} elseif ( 'all' === $mode ) {
			update_post_meta( $post->ID, self::META_MODE, 'all' );
			delete_post_meta( $post->ID, self::META_LIST );
		} else {
			update_post_meta( $post->ID, self::META_MODE, $mode );
			update_post_meta( $post->ID, self::META_LIST, $check['list'] );
		}
		self::flush_rules_cache();

		$after = self::current_rule( $post->ID );
		if ( $after['mode'] !== $mode || ! self::same_list( $after['list'], $check['list'] ) ) {
			return new \WP_Error( 'write_failed', '寫入後讀回不符，請重讀後再試。' );
		}
		$out             = self::snapshot( $post );
		$out['previous'] = $before;
		$out['warnings'] = $check['warnings'];
		return $out;
	}

	/**
	 * #9 type-rules-set。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function set_type_rules( $input ) {
		$plan = self::plan_type_rules( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$post_type = $plan['post_type'];
		$current   = $plan['current'];
		$writes    = $plan['writes'];
		$warnings  = $plan['warnings'];

		$repo = YSMultilingualEnv::settings_class();
		foreach ( $writes as $key => $value ) {
			if ( ! $repo::set( $key, $value ) ) {
				return new \WP_Error( 'write_failed', '寫入 ys-translatepress-addons 設定失敗（' . $key . '）。' );
			}
		}
		do_action( 'ys_tp_settings_saved', array_keys( $writes ) );
		\YangSheep\MCP\Tools\YSCachePurger::on_site_wide( __( '多語顯示規則', 'ys-mcp' ) ); // 1.4.7：存在 ys-tp 自己的資料表，hook 看不到。
		$repo::flush_cache();
		self::flush_rules_cache();

		$after = self::type_rule( $post_type );
		foreach ( $writes as $key => $value ) {
			if ( (string) YSMultilingualEnv::ystp_setting( $key, '' ) !== $value ) {
				return new \WP_Error( 'write_failed', '寫入後讀回不符（' . $key . '），請重讀後再試。' );
			}
		}
		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", $post_type ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$hidden_now = array_keys( array_filter( $after['hide'] ) );
		if ( $after['apply_rules'] && [] !== $hidden_now ) {
			$warnings[] = '已發佈的 ' . $count . ' 篇「' . $after['label'] . '」在 ' . implode( '、', $hidden_now ) . ' 會被隱藏（有逐篇規則的除外）。';
		}
		return [
			'post_type'       => $post_type,
			'rule'            => $after,
			'previous'        => $current,
			'published_posts' => $count,
			'changed_keys'    => array_keys( $writes ),
			'warnings'        => $warnings,
		];
	}

	/**
	 * type-rules-set 的核准前驗證：內容類型、樂觀鎖（expected）、語言代碼、fallback（執行時會再檢查一次）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_type_rules( $input = null ) {
		$plan = self::plan_type_rules( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * type-rules-set 的檢查與要寫的設定（驗證與執行共用；只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array{post_type: string, current: array<string, mixed>, writes: array<string, string>, warnings: string[]}|\WP_Error
	 */
	private static function plan_type_rules( $input ) {
		$post_type = YSMultilingualEnv::str_arg( $input, 'post_type' );
		if ( ! in_array( $post_type, self::candidate_types(), true ) ) {
			return new \WP_Error( 'invalid_post_type', '這個內容類型不能設語言規則：' . mb_substr( $post_type, 0, 40 ) . '。可用：' . implode( '、', self::candidate_types() ) . '。' );
		}
		$expected = is_array( $input ) && isset( $input['expected'] ) && is_array( $input['expected'] ) ? $input['expected'] : null;
		if ( null === $expected ) {
			return new \WP_Error( 'expected_required', '要帶 expected（目前的設定值），可從 multilingual-languages-list 的 content_types 取得。' );
		}
		$current   = self::type_rule( $post_type );
		$published = YSMultilingualEnv::published_languages();
		$writes    = []; // 設定鍵 => 值
		$warnings  = [];

		if ( is_array( $input ) && array_key_exists( 'apply_rules', $input ) ) {
			if ( ! array_key_exists( 'apply_rules', $expected ) || (bool) $expected['apply_rules'] !== $current['apply_rules'] ) {
				return self::type_conflict( $current );
			}
			$writes[ 'content_pt_' . $post_type ] = ! empty( $input['apply_rules'] ) ? '1' : '0';
		}
		if ( is_array( $input ) && isset( $input['hide'] ) && is_array( $input['hide'] ) && [] !== $input['hide'] ) {
			$expected_hide = isset( $expected['hide'] ) && is_array( $expected['hide'] ) ? $expected['hide'] : [];
			foreach ( $input['hide'] as $code => $hidden ) {
				$code = (string) $code;
				$ok   = YSMultilingualEnv::match_language( $code, $published );
				if ( true !== $ok ) {
					return $ok;
				}
				if ( ! array_key_exists( $code, $expected_hide ) || (bool) $expected_hide[ $code ] !== $current['hide'][ $code ] ) {
					return self::type_conflict( $current );
				}
				$writes[ 'content_pt_hide_' . $post_type . '_' . strtolower( $code ) ] = ! empty( $hidden ) ? '1' : '0';
				if ( ! empty( $hidden ) && $code === YSMultilingualEnv::default_language() ) {
					$warnings[] = '整個「' . $current['label'] . '」在預設語言（' . $code . '）會被隱藏。';
				}
			}
		}
		if ( is_array( $input ) && isset( $input['fallback'] ) && is_string( $input['fallback'] ) ) {
			$ok = self::validate_fallback( $input['fallback'] );
			if ( true !== $ok ) {
				return $ok;
			}
			if ( ! array_key_exists( 'fallback', $expected ) || (string) $expected['fallback'] !== $current['fallback'] ) {
				return self::type_conflict( $current );
			}
			$writes[ 'content_fb_' . $post_type ] = $input['fallback'];
		}
		if ( [] === $writes ) {
			return new \WP_Error( 'nothing_to_change', '沒有要改的設定：apply_rules、hide、fallback 至少帶一個。' );
		}
		return [
			'post_type' => $post_type,
			'current'   => $current,
			'writes'    => $writes,
			'warnings'  => $warnings,
		];
	}

	/**
	 * #5 slug-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function slugs( $input ) {
		$post_id = YSPermission::int_arg( $input, 'post_id' );
		$term_id = YSPermission::int_arg( $input, 'term_id' );
		$prefix  = YSMultilingualEnv::slug_meta_prefix();
		$default = YSMultilingualEnv::default_language();
		$langs   = [];

		if ( $post_id > 0 ) {
			$post = YSMultilingualEnv::resolve_post( $post_id );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$base     = (string) get_permalink( $post );
			$original = (string) $post->post_name;
			$target   = [ 'kind' => 'post', 'id' => (int) $post->ID, 'title' => wp_specialchars_decode( (string) get_the_title( $post ), ENT_QUOTES ) ];
			foreach ( YSMultilingualEnv::published_languages() as $code ) {
				$langs[] = [
					'code'       => $code,
					'is_default' => $code === $default,
					'slug'       => $code === $default ? $original : (string) get_post_meta( $post->ID, $prefix . $code, true ),
					'url'        => YSMultilingualEnv::url_for_language( $code, $base ),
				];
			}
		} else {
			$term = get_term( $term_id );
			if ( ! $term instanceof \WP_Term ) {
				return new \WP_Error( 'term_not_found', '找不到這個分類項目（#' . $term_id . '）。' );
			}
			$link     = get_term_link( $term );
			$base     = is_wp_error( $link ) ? '' : (string) $link;
			$original = (string) $term->slug;
			$target   = [ 'kind' => 'term', 'id' => (int) $term->term_id, 'title' => (string) $term->name, 'taxonomy' => (string) $term->taxonomy ];
			foreach ( YSMultilingualEnv::published_languages() as $code ) {
				$langs[] = [
					'code'       => $code,
					'is_default' => $code === $default,
					'slug'       => $code === $default ? $original : (string) get_term_meta( $term->term_id, $prefix . $code, true ),
					'url'        => '' !== $base ? YSMultilingualEnv::url_for_language( $code, $base ) : '',
				];
			}
		}
		return [
			'target'        => $target,
			'original_slug' => $original,
			'languages'     => $langs,
			'note'          => 'slug 空字串＝這個語言沿用原始 slug。目前不提供改 slug 的工具：請使用者在文章編輯畫面的「翻譯 slug」欄位改。',
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 類型規則衝突。
	 *
	 * @param array<string, mixed> $current 目前規則。
	 */
	private static function type_conflict( array $current ): \WP_Error {
		return new \WP_Error( 'type_rules_conflict', '目前的設定和 expected 不同（可能有人剛改過）。目前：' . wp_json_encode( [ 'apply_rules' => $current['apply_rules'], 'hide' => $current['hide'], 'fallback' => $current['fallback'] ], JSON_UNESCAPED_UNICODE ) . '。要改的每個項目都要在 expected 帶目前值。' );
	}

	/**
	 * 別人正在編輯器裡就拒絕（避免他存檔時用舊的 meta box 值蓋回去）。
	 *
	 * @param int $post_id 文章 ID。
	 * @return true|\WP_Error
	 */
	private static function post_lock( int $post_id ) {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$locker = wp_check_post_lock( $post_id );
		if ( $locker ) {
			$user = get_userdata( (int) $locker );
			return new \WP_Error( 'post_locked', ( $user ? $user->display_name : '其他使用者' ) . ' 正在編輯這篇，請等對方離開編輯畫面再改（不然對方存檔時會把設定蓋回去）。' );
		}
		return true;
	}

	/** 清 ys-tp 的隱藏清單快取（meta 掛鉤會清，這裡再保險一次）。 */
	private static function flush_rules_cache(): void {
		$class = YSMultilingualEnv::rules_class();
		if ( class_exists( $class ) && method_exists( $class, 'flush_cache' ) ) {
			( new $class() )->flush_cache();
		}
	}
}
