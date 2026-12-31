<?php
/**
 * rankmath：作者彙整頁（user meta）的 SEO（1.3.0）
 *
 * 欄位與 Rank Math 1.0.283 原始碼核對（includes/frontend/paper/class-author.php、includes/class-user.php、includes/class-metadata.php）：
 * user meta 與文章 meta 同名（rank_math_ 前綴）——
 * - rank_math_title／rank_math_description：字串（可含 Rank Math 變數）；空＝用 titles.author_archive_title／author_archive_description；
 * - rank_math_focus_keyword：逗號分隔字串；
 * - rank_math_robots：字串清單；空＝titles.author_custom_robots 開著時用 author_robots，否則全站 robots_global；
 * - rank_math_advanced_robots：關聯陣列（max-snippet、max-video-preview、max-image-preview）；空＝author_advanced_robots 或全站；
 * - rank_math_canonical_url：本站網址；空＝作者頁網址；
 * - rank_math_breadcrumb_title：麵包屑名稱；空＝顯示名稱。
 *
 * Rank Math 作者彙整關掉（titles.disable_author_archives）時，作者頁會被轉到首頁（frontend/class-redirection.php）、
 * 使用者編輯畫面也不顯示 SEO 欄位（admin/metabox/class-user-screen.php）；titles.author_add_meta_box 關掉時 Rank Math 自己的 REST
 * 也拒收作者的 SEO 設定（rest/class-rest-helper.php get_user_permissions_check）。這兩種情況：讀照常（回說明），寫一律拒絕並說明。
 *
 * 權限：讀要 edit_user；改另要 rank_math_onpage_general，改 robots、advanced_robots、canonical 再要 rank_math_onpage_advanced，而且一律要核准。
 * 寫入：expected_hash 樂觀鎖、讀回不一致就還原。回傳不含 Email 等個資。user meta 不涉及 HPOS。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Tools\YSCachePurger;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRankMathAuthorTools {

	/** 讀寫的 user meta。 */
	private const META = [
		'title'            => 'rank_math_title',
		'description'      => 'rank_math_description',
		'focus_keywords'   => 'rank_math_focus_keyword',
		'canonical_url'    => 'rank_math_canonical_url',
		'robots'           => 'rank_math_robots',
		'advanced_robots'  => 'rank_math_advanced_robots',
		'breadcrumb_title' => 'rank_math_breadcrumb_title',
	];

	/** 可以寫的欄位。 */
	public const WRITABLE = [ 'title', 'description', 'focus_keywords', 'canonical_url', 'robots', 'advanced_robots', 'breadcrumb_title' ];

	/** 改了一定要核准的欄位。 */
	public const APPROVAL_FIELDS = [ 'robots', 'advanced_robots', 'canonical_url' ];

	/** 值是陣列的欄位（reset＝空陣列）。 */
	private const ARRAY_FIELDS = [ 'robots', 'advanced_robots' ];

	/** Rank Math 使用者編輯畫面的模板預設（admin/metabox/class-user-screen.php get_object_values）。 */
	private const DEFAULT_TITLE = '%name% %sep% %sitename% %page%';

	/** 同上。 */
	private const DEFAULT_DESCRIPTION = '%user_description%';

	/* ───────────── 對象與狀態 ───────────── */

	/**
	 * 取使用者：要存在（多站時要是這個站的成員）。
	 *
	 * @param mixed $input 輸入（user_id）。
	 * @return \WP_User|\WP_Error
	 */
	public static function resolve_user( $input ) {
		$id   = YSPermission::int_arg( $input, 'user_id' );
		$user = $id > 0 ? get_userdata( $id ) : false;
		if ( ! $user instanceof \WP_User || ( is_multisite() && ! is_user_member_of_blog( $id ) ) ) {
			return new \WP_Error( 'ys_mcp_rm_user_not_found', '找不到使用者 #' . $id . '（先用 users-list 找 ID）。' );
		}
		return $user;
	}

	/**
	 * Rank Math 作者彙整的狀態：enabled＝作者彙整沒關（同 Rank Math 的 true === disable_author_archives 才算關）；
	 * metabox＝使用者編輯畫面有 Rank Math SEO 欄位（author_add_meta_box，沒有這個鍵＝關）。
	 *
	 * @return array{enabled: bool, metabox: bool}
	 */
	public static function archive_state(): array {
		return [
			'enabled' => true !== YSRankMathTools::setting( 'disable_author_archives' ),
			'metabox' => (bool) YSRankMathTools::setting( 'author_add_meta_box' ),
		];
	}

	/**
	 * 作者的 SEO 設定現在能不能寫：彙整關掉或 SEO 欄位關掉時回拒絕的理由（社群分享的 user_id 對象共用）。
	 */
	public static function write_blocked(): ?\WP_Error {
		$state = self::archive_state();
		if ( ! $state['enabled'] ) {
			return new \WP_Error( 'ys_mcp_rm_author_archive_disabled', 'Rank Math 的作者彙整關著（Titles & Meta → Authors → Author Archives 停用）：作者頁會被轉到首頁、Rank Math 也不顯示作者的 SEO 欄位，寫了前台用不到，所以不寫。要用請先在 Rank Math 打開作者彙整。' );
		}
		if ( ! $state['metabox'] ) {
			return new \WP_Error( 'ys_mcp_rm_author_metabox_off', 'Rank Math 的作者 SEO 欄位關著（Titles & Meta → Authors → Add SEO Controls）：Rank Math 自己也不收作者的 SEO 設定，所以不寫。要用請先在 Rank Math 打開。' );
		}
		return null;
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * 讀：edit_user。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		$user = self::resolve_user( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		return YSPermission::object_cap( 'edit_user', (int) $user->ID, '讀取這位作者的 SEO 設定' );
	}

	/**
	 * 改：edit_user＋rank_math_onpage_general；有 robots、advanced_robots 或 canonical_url 另要 rank_math_onpage_advanced。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update( $input = null ) {
		$user = self::resolve_user( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$ok = YSPermission::object_cap( 'edit_user', (int) $user->ID, '修改這位作者的 SEO 設定' );
		if ( true !== $ok ) {
			return $ok;
		}
		$ok = YSPermission::cap( 'rank_math_onpage_general', '修改作者彙整頁的 SEO 標題與描述' );
		if ( true !== $ok ) {
			return $ok;
		}
		if ( self::approval_when( $input ) ) {
			return YSPermission::cap( 'rank_math_onpage_advanced', '修改作者彙整頁的索引設定（robots、advanced_robots、canonical）' );
		}
		return true;
	}

	/**
	 * 這一次是不是一定要核准：有改 robots、advanced_robots 或 canonical_url（含 reset 這幾個）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when( $input = null ): bool {
		if ( ! is_array( $input ) ) {
			return false;
		}
		foreach ( self::APPROVAL_FIELDS as $field ) {
			if ( array_key_exists( $field, $input ) || in_array( $field, (array) ( $input['reset'] ?? [] ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/* ───────────── 工具 ───────────── */

	/**
	 * rankmath-author-seo-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$user = self::resolve_user( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$id    = (int) $user->ID;
		$meta  = self::read_meta( $id );
		$tpl   = self::templates();
		$state = self::archive_state();
		$count = (int) count_user_posts( $id, 'post', true );
		$notes = [];
		if ( 0 === $count ) {
			$notes[] = '這位使用者沒有已發布的文章：WordPress 的作者彙整頁會是 404，這裡的設定前台暫時看不到。';
		}
		if ( ! $state['enabled'] ) {
			$note = 'Rank Math 的作者彙整關著：作者頁會被轉到首頁，這些設定前台用不到；讀得到，但不能寫（要用請先在 Rank Math → Titles & Meta → Authors 打開）。';
		} elseif ( ! $state['metabox'] ) {
			$note = 'Rank Math 的作者 SEO 欄位關著（Titles & Meta → Authors → Add SEO Controls）：讀得到，但不能寫。';
		} else {
			$note = '';
		}
		return [
			'user'             => [
				'id'           => $id,
				'display_name' => (string) $user->display_name,
				'nicename'     => (string) $user->user_nicename,
				'link'         => (string) get_author_posts_url( $id, $user->user_nicename ),
				'post_count'   => $count,
			],
			'author_archive'   => [
				'enabled' => $state['enabled'],
				'metabox' => $state['metabox'],
				'note'    => $note,
			],
			'title'            => [
				'value'  => $meta['title'],
				'source' => '' !== $meta['title'] ? 'meta' : 'template',
			],
			'description'      => [
				'value'  => $meta['description'],
				'source' => '' !== $meta['description'] ? 'meta' : 'template',
			],
			'focus_keywords'   => self::keywords( $meta['focus_keywords'] ),
			'canonical_url'    => '' !== $meta['canonical_url'] ? [ 'value' => $meta['canonical_url'], 'source' => 'meta' ] : [ 'value' => '', 'source' => 'default', 'note' => '沒設：用作者頁網址。' ],
			'robots'           => self::robots_info( $meta['robots'] ),
			'advanced_robots'  => self::advanced_info( $meta['advanced_robots'] ),
			'breadcrumb_title' => '' !== $meta['breadcrumb_title'] ? [ 'value' => $meta['breadcrumb_title'], 'source' => 'meta' ] : [ 'value' => '', 'source' => 'default', 'note' => '沒設：麵包屑用顯示名稱。' ],
			'template'         => $tpl,
			'notes'            => $notes,
			'hash'             => self::hash( $meta ),
		];
	}

	/**
	 * rankmath-author-seo-update 的核准前驗證（與執行共用 plan）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * rankmath-author-seo-update 的核准單預覽：每個欄位「前 → 後」。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview( $input = null ): array {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => __( '作者彙整頁 SEO 設定（輸入有誤，執行時會被拒絕）', 'ys-mcp' ),
				'rows'     => [],
				'warnings' => [ $plan->get_error_message() ],
			];
		}
		$user = $plan['user'];
		$rows = [
			[ 'label' => __( '作者', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 使用者 ID 2: 顯示名稱 */ __( '%1$s（%2$s）', 'ys-mcp' ), '#' . $user->ID, $user->display_name ) ],
		];
		foreach ( $plan['changes'] as $field => $value ) {
			$row = [
				'label' => $field,
				'value' => self::show( $plan['meta'][ $field ] ) . ' → ' . self::show( $value ),
			];
			if ( in_array( $field, self::APPROVAL_FIELDS, true ) ) {
				$row['tone'] = 'warning';
			}
			$rows[] = $row;
		}
		return [
			'summary'  => sprintf( /* translators: %s: 作者 */ __( '修改 %s 的作者彙整頁 SEO 設定', 'ys-mcp' ), $user->display_name ),
			'rows'     => $rows,
			'warnings' => $plan['warn'],
		];
	}

	/**
	 * rankmath-author-seo-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$user    = $plan['user'];
		$id      = (int) $user->ID;
		$meta    = $plan['meta'];
		$changes = $plan['changes'];
		foreach ( $changes as $field => $value ) {
			self::write( $id, $field, $value );
		}
		$after = self::read_meta( $id );
		foreach ( $changes as $field => $value ) {
			if ( $after[ $field ] !== $value ) {
				foreach ( array_keys( $changes ) as $back ) {
					self::write( $id, $back, $meta[ $back ] );
				}
				return new \WP_Error( 'ys_mcp_rm_readback_failed', $field . ' 寫入後讀回不一致（可能被其他外掛改寫），已還原。' );
			}
		}
		YSCachePurger::on_site_wide( __( '作者頁 SEO', 'ys-mcp' ) );
		$sitemap = array_intersect( array_keys( $changes ), self::APPROVAL_FIELDS ) ? self::invalidate_sitemap() : false;
		$before  = [];
		$now     = [];
		foreach ( array_keys( $changes ) as $field ) {
			$before[ $field ] = $meta[ $field ];
			$now[ $field ]    = $after[ $field ];
		}
		return [
			'message'         => '已更新作者 #' . $id . '（' . $user->display_name . '）的作者彙整頁 SEO 設定。',
			'before'          => $before,
			'after'           => $now,
			'sitemap_cleared' => $sitemap,
			'hash'            => self::hash( $after ),
			'warnings'        => $plan['warn'],
		];
	}

	/**
	 * 檢查輸入並算出要寫的欄位（驗證、預覽、執行共用；只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{user: \WP_User, meta: array<string, mixed>, changes: array<string, mixed>, warn: string[]}|\WP_Error
	 */
	public static function plan( array $input ) {
		$user = self::resolve_user( $input );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		$blocked = self::write_blocked();
		if ( null !== $blocked ) {
			return $blocked;
		}
		$id   = (int) $user->ID;
		$meta = self::read_meta( $id );
		if ( (string) ( $input['expected_hash'] ?? '' ) !== self::hash( $meta ) ) {
			return new \WP_Error( 'ys_mcp_rm_content_changed', 'content_changed：讀取之後被改過（或 expected_hash 不對）。請重新呼叫 rankmath-author-seo-get 拿新的 hash。' );
		}
		$reset = [];
		foreach ( (array) ( $input['reset'] ?? [] ) as $field ) {
			if ( ! is_string( $field ) || ! in_array( $field, self::WRITABLE, true ) ) {
				return new \WP_Error( 'ys_mcp_rm_bad_reset', 'reset 只能是 ' . implode( '、', self::WRITABLE ) . '。' );
			}
			if ( array_key_exists( $field, $input ) ) {
				return new \WP_Error( 'ys_mcp_rm_bad_reset', $field . ' 不能同時給值又 reset。' );
			}
			$reset[ $field ] = true;
		}
		$changes = [];
		$warn    = [];
		foreach ( array_keys( $reset ) as $field ) {
			$changes[ $field ] = in_array( $field, self::ARRAY_FIELDS, true ) ? [] : '';
		}
		foreach ( [ 'title' => 120, 'description' => 320, 'breadcrumb_title' => 120 ] as $field => $max ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			if ( ! is_string( $input[ $field ] ) ) {
				return new \WP_Error( 'ys_mcp_rm_bad_value', $field . ' 要是字串。' );
			}
			$value = self::plain( $input[ $field ] );
			if ( '' === $value ) {
				return new \WP_Error( 'ys_mcp_rm_empty', $field . ' 是空的；要回到' . ( 'breadcrumb_title' === $field ? '顯示名稱' : '作者彙整模板' ) . '請用 reset: ["' . $field . '"]。' );
			}
			if ( mb_strlen( $value ) > $max ) {
				return new \WP_Error( 'ys_mcp_rm_too_long', $field . ' 超過 ' . $max . ' 字。' );
			}
			$soft = [ 'title' => 60, 'description' => 160 ][ $field ] ?? 0;
			if ( $soft > 0 && mb_strlen( $value ) > $soft ) {
				$warn[] = sprintf( /* translators: 1: 欄位 2: 現在幾字 3: 建議幾字 */ __( 'too_long：%1$s 有 %2$s 字，超過建議的 %3$s 字（中文約一半），搜尋結果可能被截斷。', 'ys-mcp' ), $field, mb_strlen( $value ), $soft );
			}
			$changes[ $field ] = $value;
		}
		if ( array_key_exists( 'focus_keywords', $input ) ) {
			if ( ! is_array( $input['focus_keywords'] ) ) {
				return new \WP_Error( 'ys_mcp_rm_bad_value', 'focus_keywords 要是字串陣列。' );
			}
			$list = [];
			foreach ( $input['focus_keywords'] as $kw ) {
				$kw = self::plain( str_replace( ',', ' ', is_scalar( $kw ) ? (string) $kw : '' ) );
				if ( '' !== $kw && ! in_array( $kw, $list, true ) ) {
					$list[] = mb_substr( $kw, 0, 100 );
				}
			}
			if ( count( $list ) > YSRankMathTools::max_keywords() ) {
				return new \WP_Error( 'ys_mcp_rm_too_many_keywords', YSRankMathTools::keywords_text( count( $list ) ) );
			}
			if ( [] === $list ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'focus_keywords 是空的；要清掉請用 reset: ["focus_keywords"]。' );
			}
			$changes['focus_keywords'] = implode( ',', $list );
		}
		if ( array_key_exists( 'robots', $input ) ) {
			if ( ! is_array( $input['robots'] ) ) {
				return new \WP_Error( 'ys_mcp_rm_robots_invalid', 'robots 要是陣列（例 ["index","follow"]）；要回到作者彙整設定請用 reset: ["robots"]。' );
			}
			$robots = YSRankMathTools::normalize_robots( $input['robots'] );
			if ( is_wp_error( $robots ) ) {
				return $robots;
			}
			if ( [] === $robots ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'robots 是空的；要回到作者彙整設定或全站設定請用 reset: ["robots"]。' );
			}
			if ( in_array( 'noindex', $robots, true ) ) {
				$warn[] = __( 'noindex：這位作者的彙整頁會從搜尋引擎消失，要恢復得等重新收錄。', 'ys-mcp' );
			}
			$changes['robots'] = $robots;
		}
		if ( array_key_exists( 'advanced_robots', $input ) ) {
			$adv = YSRankMathTools::normalize_advanced( $input['advanced_robots'] );
			if ( is_wp_error( $adv ) ) {
				return $adv;
			}
			if ( [] === $adv ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'advanced_robots 是空的；要回到作者彙整設定或全站設定請用 reset: ["advanced_robots"]。' );
			}
			$changes['advanced_robots'] = $adv;
		}
		$link = (string) get_author_posts_url( $id, $user->user_nicename );
		if ( array_key_exists( 'canonical_url', $input ) ) {
			if ( ! is_string( $input['canonical_url'] ) ) {
				return new \WP_Error( 'ys_mcp_rm_canonical_invalid', 'canonical_url 要是字串。' );
			}
			$canonical = YSRankMathTools::validate_canonical( $input['canonical_url'] );
			if ( is_wp_error( $canonical ) ) {
				return $canonical;
			}
			if ( '' === $canonical ) {
				return new \WP_Error( 'ys_mcp_rm_empty', 'canonical_url 是空的；要清掉請用 reset: ["canonical_url"]。' );
			}
			if ( untrailingslashit( $canonical ) !== untrailingslashit( $link ) ) {
				$warn[] = sprintf( /* translators: %s: 網址 */ __( 'canonical 指向別頁：這位作者彙整頁的排名會轉給 %s。', 'ys-mcp' ), $canonical );
			}
			$changes['canonical_url'] = $canonical;
		}
		if ( [] === $changes ) {
			return new \WP_Error( 'ys_mcp_rm_nothing', '沒有要改的欄位（title、description、focus_keywords、breadcrumb_title、robots、advanced_robots、canonical_url 或 reset）。' );
		}
		// 1.4.0 第五次審查 F1：文字欄位也不收會讀資料的短代碼（跟目前存的值比，舊的照收並警告）。
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_fields( $changes, static fn( string $f ) => isset( self::META[ $f ] ) && metadata_exists( 'user', $id, self::META[ $f ] ) ? get_user_meta( $id, self::META[ $f ], true ) : null, 'rank_math' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		$warn = array_merge( $warn, $sc );
		if ( [] !== ( $changes['advanced_robots'] ?? [] ) ) {
			$robots = self::robots_info( $changes['robots'] ?? $meta['robots'] )['value'];
			if ( in_array( 'noindex', $robots, true ) || in_array( 'nosnippet', $robots, true ) ) {
				$warn[] = __( 'advanced_robots：這位作者彙整頁的 robots 有 noindex 或 nosnippet，Rank Math 不會輸出 max-snippet 這類進階設定。', 'ys-mcp' );
			}
		}
		if ( 0 === (int) count_user_posts( $id, 'post', true ) ) {
			$warn[] = __( 'no_posts：這位使用者沒有已發布的文章，作者彙整頁目前是 404，設定要等有文章才看得到。', 'ys-mcp' );
		}
		return [
			'user'    => $user,
			'meta'    => $meta,
			'changes' => $changes,
			'warn'    => $warn,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 讀 user meta（不經快取）。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return array{title: string, description: string, focus_keywords: string, canonical_url: string, robots: string[], advanced_robots: array<string, mixed>, breadcrumb_title: string}
	 */
	private static function read_meta( int $user_id ): array {
		wp_cache_delete( $user_id, 'user_meta' );
		$str    = static function ( string $key ) use ( $user_id ): string {
			$v = get_user_meta( $user_id, $key, true );
			return is_scalar( $v ) ? (string) $v : '';
		};
		$robots = get_user_meta( $user_id, 'rank_math_robots', true );
		$adv    = get_user_meta( $user_id, 'rank_math_advanced_robots', true );
		return [
			'title'            => $str( 'rank_math_title' ),
			'description'      => $str( 'rank_math_description' ),
			'focus_keywords'   => $str( 'rank_math_focus_keyword' ),
			'canonical_url'    => $str( 'rank_math_canonical_url' ),
			'robots'           => is_array( $robots ) ? array_values( array_map( 'strval', $robots ) ) : [],
			'advanced_robots'  => is_array( $adv ) ? $adv : [],
			'breadcrumb_title' => $str( 'rank_math_breadcrumb_title' ),
		];
	}

	/**
	 * 寫一個欄位（空字串或空陣列＝刪除）。
	 *
	 * @param int    $user_id 使用者 ID。
	 * @param string $field   欄位。
	 * @param mixed  $value   值。
	 */
	private static function write( int $user_id, string $field, $value ): void {
		if ( '' === $value || [] === $value ) {
			delete_user_meta( $user_id, self::META[ $field ] );
		} else {
			update_user_meta( $user_id, self::META[ $field ], is_string( $value ) ? wp_slash( $value ) : $value );
		}
	}

	/**
	 * hash（讀到的全部欄位）。
	 *
	 * @param array<string, mixed> $meta meta。
	 */
	private static function hash( array $meta ): string {
		return md5( (string) wp_json_encode( $meta ) );
	}

	/**
	 * 作者彙整模板（沒設定時用 Rank Math 使用者編輯畫面的預設）。
	 *
	 * @return array{title: string, description: string}
	 */
	private static function templates(): array {
		$titles = YSRankMathTools::titles();
		return [
			'title'       => is_string( $titles['author_archive_title'] ?? null ) ? $titles['author_archive_title'] : self::DEFAULT_TITLE,
			'description' => is_string( $titles['author_archive_description'] ?? null ) ? $titles['author_archive_description'] : self::DEFAULT_DESCRIPTION,
		];
	}

	/**
	 * robots 的值與來源（meta → 作者彙整設定 → 全站；同 Paper\Author::robots）。
	 *
	 * @param string[] $robots meta 值。
	 * @return array<string, mixed>
	 */
	private static function robots_info( array $robots ): array {
		if ( [] !== $robots ) {
			return [
				'value'  => $robots,
				'source' => 'meta',
			];
		}
		$titles = YSRankMathTools::titles();
		if ( YSRankMathTools::setting( 'author_custom_robots' ) ) {
			$list = is_array( $titles['author_robots'] ?? null ) ? array_values( array_map( 'strval', $titles['author_robots'] ) ) : [];
			return [
				'value'  => [] !== $list ? $list : [ 'index', 'follow' ],
				'source' => 'template',
			];
		}
		return [
			'value'  => is_array( $titles['robots_global'] ?? null ) ? array_values( $titles['robots_global'] ) : [ 'index', 'follow' ],
			'source' => 'default',
		];
	}

	/**
	 * advanced_robots 的值與來源（meta → 作者彙整設定 → 全站；同 Paper\Author::advanced_robots）。
	 *
	 * @param array<string, mixed> $adv meta 值。
	 * @return array<string, mixed>
	 */
	private static function advanced_info( array $adv ): array {
		if ( [] !== $adv ) {
			return [
				'value'  => $adv,
				'source' => 'meta',
			];
		}
		$titles = YSRankMathTools::titles();
		if ( YSRankMathTools::setting( 'author_custom_robots' ) && is_array( $titles['author_advanced_robots'] ?? null ) && [] !== array_filter( $titles['author_advanced_robots'] ) ) {
			return [
				'value'  => $titles['author_advanced_robots'],
				'source' => 'template',
			];
		}
		return [
			'value'  => [],
			'source' => 'default',
			'note'   => '沒設：用 Rank Math 全站的進階 robots 設定。',
		];
	}

	/**
	 * 清 Rank Math 作者網站地圖快取（sitemap 模組開著才清）。
	 */
	private static function invalidate_sitemap(): bool {
		if ( ! YSRankMathPack::module_active( 'sitemap' ) || ! method_exists( '\RankMath\Sitemap\Cache', 'invalidate_storage' ) ) {
			return false;
		}
		\RankMath\Sitemap\Cache::invalidate_storage( 'author' );
		return true;
	}

	/**
	 * 焦點關鍵字清單。
	 *
	 * @param string $raw 逗號分隔。
	 * @return string[]
	 */
	private static function keywords( string $raw ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ), 'strlen' ) );
	}

	/**
	 * 純文字（同 YSRankMathTools::plain：不用 sanitize_text_field，以免吃掉 %date% 這類變數）。
	 *
	 * @param string $value 值。
	 */
	private static function plain( string $value ): string {
		$value = wp_strip_all_tags( $value, true );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return trim( $value );
	}

	/**
	 * 預覽用的值。
	 *
	 * @param mixed $value 值。
	 */
	private static function show( $value ): string {
		if ( is_array( $value ) ) {
			if ( [] === $value ) {
				return __( '（作者彙整設定／全站）', 'ys-mcp' );
			}
			$parts = [];
			foreach ( $value as $key => $item ) {
				$parts[] = is_int( $key ) ? (string) $item : $key . ': ' . (string) $item;
			}
			return implode( ', ', $parts );
		}
		$value = (string) $value;
		return '' === $value ? __( '（模板）', 'ys-mcp' ) : mb_substr( $value, 0, 200 );
	}
}
