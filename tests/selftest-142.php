<?php
/**
 * YS MCP 1.4.2 自我測試：MCP 主控台移出 YS 工具箱、改成側欄頂層，有待核准的單時選單旁顯示待核准數。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-142.php --user=<管理員>
 * 涵蓋：
 * 1 沒有待核准的單：選單名稱就是「MCP 主控台」，沒有數字。
 * 2 開一張待核准的單：管理員與被指定檢視級的編輯，選單名稱旁都有 WordPress 的數字圓點（awaiting-mod），數字＝全站待核准數，
 *   跟主控台「核准單」分頁的數字相同；沒被指定的編輯沒有選單。單關掉後數字跟著回去。
 * 3 完整選單流程（真的 Hub client 工具箱、YS MCP 三個選單、wp-admin/menu.php、menu-header.php）：
 *   管理員的側欄有頂層「MCP 主控台」、緊接在「連線 AI 助理」後面、帶數字圓點；工具箱底下有「MCP 系統設定」、沒有主控台。
 * V 版本與 CHANGELOG。
 * 自建資料一律 ysmcp03-142t- 前綴（帳號、連線、核准單）；console_access 設定先備份原始列、結束還原；結束時讀回沒有殘留。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSConsoleAccess;

// eval-file 在函式範圍執行：選單相關的全域變數要宣告（第 3 段跑 wp-admin/menu.php）。
global $wpdb, $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages, $_wp_menu_nopriv, $_wp_submenu_nopriv,
	$_wp_real_parent_file, $menu_order, $default_menu_order, $self, $parent_file, $submenu_file, $plugin_page, $pagenow, $typenow,
	$taxnow, $_wp_last_object_menu, $_wp_last_utility_menu, $wp_locale, $hook_suffix, $page_hook, $title, $compat, $awaiting_mod,
	$ptype, $ptype_obj, $ptype_file, $ptype_for_id, $ptype_menu_id, $ptype_menu_position, $menu_icon, $edit_tags_file, $tax,
	$count_users, $change_theme, $appearance_cap, $customize_url, $submenu_file_compat, $update_title, $total_update_count;

require_once ABSPATH . 'wp-admin/includes/admin.php';

$t_fail = 0;
$t_pass = 0;
$t_skip = 0;
$t_tag  = 'ysmcp03-142t-';
$t_ok   = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t_fail, &$t_pass ): void {
	if ( $ok ) {
		++$t_pass;
		echo "PASS  {$label}\n";
	} else {
		++$t_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$t_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$t_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

$t_admin = get_current_user_id();
if ( ! user_can( $t_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$t_settings = YSTableMaker::table( 'settings' );
$t_backup   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t_settings} WHERE setting_key = %s", 'console_access' ), ARRAY_A ); // phpcs:ignore WordPress.DB
$t_users    = [];
$t_agents   = [];
$t_apprs    = [];
$t_menu_bak = [ $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages ];

$t_mkuser = static function ( string $login, string $role ) use ( &$t_users ): int {
	$existing = get_user_by( 'login', $login );
	if ( $existing ) {
		wp_delete_user( (int) $existing->ID );
	}
	$id = wp_insert_user(
		[
			'user_login'   => $login,
			'user_pass'    => wp_generate_password( 32, true, true ),
			'user_email'   => $login . '@example.invalid',
			'display_name' => 'T142 ' . $login,
			'role'         => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試帳號 ' . $login . '：' . $id->get_error_message() );
	}
	$t_users[] = (int) $id;
	return (int) $id;
};
$t_reset_menu = static function (): void {
	$GLOBALS['menu']               = [];
	$GLOBALS['submenu']            = [];
	$GLOBALS['admin_page_hooks']   = [];
	$GLOBALS['_registered_pages']  = [];
	$GLOBALS['_parent_pages']      = [];
	$GLOBALS['_wp_menu_nopriv']    = [];
	$GLOBALS['_wp_submenu_nopriv'] = [];
};
// 用某個人的身分註冊選單（模擬工具箱在），回傳主控台的頂層項目（[ 位置, 選單名稱 ]；沒有＝null）與是否出現在任何子選單。
$t_console_item = static function ( int $uid ) use ( $t_reset_menu ): array {
	wp_set_current_user( $uid );
	$t_reset_menu();
	add_menu_page( '電商工具箱', '電商工具箱', 'manage_options', 'ys-toolbox', '__return_null', 'dashicons-store', 56 );
	add_submenu_page( 'ys-toolbox', 'YS 外掛市集', '外掛市集', 'manage_options', 'ys-toolbox', '__return_null' );
	YSAdminMenu::register_menu();
	YSConsolePage::register_menu();
	$top = null;
	foreach ( (array) $GLOBALS['menu'] as $pos => $item ) {
		if ( YSConsolePage::PAGE_SLUG === ( $item[2] ?? '' ) ) {
			$top = [ (string) $pos, (string) $item[0] ];
		}
	}
	$in_sub = false;
	foreach ( (array) $GLOBALS['submenu'] as $items ) {
		foreach ( (array) $items as $item ) {
			$in_sub = $in_sub || YSConsolePage::PAGE_SLUG === ( $item[2] ?? '' );
		}
	}
	return [ $top, $in_sub ];
};
$t_badge = static fn( int $n ): string => YSConsolePage::TITLE . ' <span class="awaiting-mod count-' . $n . '"><span class="pending-count">' . number_format_i18n( $n ) . '</span></span>';

try {
	$t_viewer = $t_mkuser( $t_tag . 'viewer', 'editor' );
	$t_none   = $t_mkuser( $t_tag . 'none', 'editor' );
	YSConsoleAccess::save(
		[
			YSConsoleAccess::VIEW   => [
				'roles' => [],
				'users' => [ $t_viewer ],
			],
			YSConsoleAccess::MANAGE => [
				'roles' => [],
				'users' => [],
			],
		]
	);
	YSConsoleAccess::flush();

	/* ───── 1 沒有待核准的單 ───── */
	$t_base = YSApprovalRepository::count_pending();
	[ $top, $in_sub ] = $t_console_item( $t_admin );
	$want = 0 === $t_base ? YSConsolePage::TITLE : $t_badge( $t_base );
	$t_ok( '[1] 管理員：主控台在頂層（YSConsolePage::POSITION）、不在任何子選單（工具箱在也一樣）；選單名稱＝' . ( 0 === $t_base ? '「MCP 主控台」沒有數字' : '帶現有待核准數 ' . $t_base ), null !== $top && (string) YSConsolePage::POSITION === $top[0] && $want === $top[1] && ! $in_sub, $t_json( [ $top, $in_sub, $t_base ] ) );

	/* ───── 2 開一張待核准的單 ───── */
	$r = YSAgentRepository::create(
		[
			'name'    => $t_tag . 'agent',
			'user_id' => $t_admin,
		],
		$t_admin
	);
	if ( is_wp_error( $r ) ) {
		throw new \RuntimeException( '建立測試連線：' . $r->get_error_message() );
	}
	$t_agents[] = (int) $r[0];
	$t_appr     = YSApprovalRepository::create(
		[
			'agent_id'        => (int) $r[0],
			'user_id'         => $t_admin,
			'ability'         => 'ys-mcp/block-delete',
			'risk'            => 'destructive',
			'input_hash'      => md5( $t_tag . 'appr' ),
			'input_preview'   => wp_json_encode( [ 'post_id' => 1, 'path' => '0', 'expected_hash' => md5( $t_tag ) ] ),
			'preview_summary' => $t_tag . ' 測試單',
		],
		1
	);
	if ( $t_appr <= 0 ) {
		throw new \RuntimeException( '開測試核准單失敗' );
	}
	$t_apprs[] = $t_appr;
	$n         = YSApprovalRepository::count_pending();
	$t_ok( '[2] 開單後全站待核准數多 1', $t_base + 1 === $n, $t_base . '→' . $n );
	$got = [];
	foreach ( [ 'admin' => $t_admin, 'viewer' => $t_viewer, 'none' => $t_none ] as $k => $uid ) {
		$got[ $k ] = $t_console_item( $uid );
	}
	$t_ok( '[2] 管理員、被指定檢視級的編輯：頂層主控台旁有數字圓點，數字＝全站待核准數 ' . $n . '；沒被指定的編輯沒有選單', [ [ (string) YSConsolePage::POSITION, $t_badge( $n ) ], false ] === $got['admin'] && [ [ (string) YSConsolePage::POSITION, $t_badge( $n ) ], false ] === $got['viewer'] && [ null, false ] === $got['none'], $t_json( $got ) );
	wp_set_current_user( $t_admin );
	$nav = YSConsolePage::tabs_nav( 'overview' );
	$t_ok( '[2] 主控台「核准單」分頁的數字跟選單相同', 1 === preg_match( '/核准單 <span class="ysca-badge ysca-badge--warning">' . preg_quote( (string) $n, '/' ) . '<\/span>/u', $nav ), $nav );

	YSApprovalRepository::reject( $t_appr, $t_admin, $t_tag . '測試結束' );
	[ $top ] = $t_console_item( $t_admin );
	$t_ok( '[2] 單關掉後選單數字回到原本', null !== $top && $want === $top[1], $t_json( $top ) );
	// 第 3 段要有數字：再開一張。
	$t_appr2 = YSApprovalRepository::create(
		[
			'agent_id'        => (int) $r[0],
			'user_id'         => $t_admin,
			'ability'         => 'ys-mcp/block-delete',
			'risk'            => 'destructive',
			'input_hash'      => md5( $t_tag . 'appr2' ),
			'input_preview'   => wp_json_encode( [ 'post_id' => 1, 'path' => '1', 'expected_hash' => md5( $t_tag ) ] ),
			'preview_summary' => $t_tag . ' 測試單 2',
		],
		1
	);
	$t_apprs[] = $t_appr2;

	/* ───── 3 完整選單流程（管理員） ───── */
	$t_hub  = '\\YangSheep\\PluginHubClient\\YSPluginHubClient';
	$t_norm = '\\YangSheep\\PluginHubClient\\Admin\\YSToolboxMenuNormalizer';
	if ( ! class_exists( $t_hub ) || function_exists( 'add_menu_classes' ) ) {
		++$t_skip;
		echo 'SKIP  [3] 完整選單流程（' . ( class_exists( $t_hub ) ? '這個程序已經跑過 wp-admin/menu.php' : '沒有載入 Hub client' ) . "）\n";
	} else {
		try {
			wp_set_current_user( $t_admin );
			$t_reset_menu();
			foreach ( [ '_admin_menu', 'admin_menu', 'custom_menu_order', 'menu_order', 'add_menu_classes' ] as $h ) {
				remove_all_filters( $h );
			}
			add_action( 'admin_menu', [ $t_hub::instance(), 'register_menu' ], 20 );
			if ( class_exists( $t_norm ) ) {
				add_action( 'admin_menu', [ $t_norm, 'normalize' ], PHP_INT_MAX );
			}
			add_action( 'admin_menu', [ YSAdminMenu::class, 'register_menu' ], 26 );
			add_action( 'admin_menu', [ YSConnectPage::class, 'register_menu' ], 26 );
			add_action( 'admin_menu', [ YSConsolePage::class, 'register_menu' ], 27 );
			add_filter(
				'wp_die_handler',
				static fn() => static function ( $message ) {
					throw new \RuntimeException( 'wp_die：' . wp_strip_all_tags( is_wp_error( $message ) ? $message->get_error_message() : (string) $message ) );
				},
				PHP_INT_MAX
			);
			$pagenow     = 'admin.php';
			$plugin_page = YSConsolePage::PAGE_SLUG;
			$_GET        = [ 'page' => YSConsolePage::PAGE_SLUG ];
			$self        = 'admin.php';
			$typenow     = '';
			$taxnow      = '';
			require ABSPATH . 'wp-admin/menu.php';
			$access = user_can_access_admin_page();
			$top    = array_values( array_map( static fn( $i ) => (string) ( $i[2] ?? '' ), (array) $menu ) );
			$subs   = array_values( array_map( static fn( $i ) => (string) $i[2], (array) ( $submenu['ys-toolbox'] ?? [] ) ) );
			$at_con = array_search( YSConnectPage::PAGE_SLUG, $top, true );
			$at_cs  = array_search( YSConsolePage::PAGE_SLUG, $top, true );
			ob_start();
			require ABSPATH . 'wp-admin/menu-header.php'; // 定義並呼叫 _wp_menu_output()，輸出側欄。
			$side = (string) ob_get_clean();
			$n    = YSApprovalRepository::count_pending();
			$li   = preg_match( '/<li[^>]*toplevel_page_' . preg_quote( YSConsolePage::PAGE_SLUG, '/' ) . '[\s\S]*?<\/li>/', $side, $m ) ? $m[0] : '';
			$ok   = $access && false !== $at_cs && false !== $at_con && $at_cs === $at_con + 1 && in_array( 'ys-mcp', $subs, true ) && ! in_array( YSConsolePage::PAGE_SLUG, $subs, true )
				&& 1 === preg_match( '/href=[\'"]admin\.php\?page=' . preg_quote( YSConsolePage::PAGE_SLUG, '/' ) . '[\'"]/', $li )
				&& 1 === preg_match( '/MCP 主控台 <span class="awaiting-mod count-' . $n . '"><span class="pending-count">' . preg_quote( number_format_i18n( $n ), '/' ) . '<\/span><\/span>/u', $li );
			$t_ok( '[3] 完整選單流程（真的 Hub client、wp-admin/menu.php）：側欄頂層「MCP 主控台」緊接在「連線 AI 助理」後面、帶數字圓點 ' . $n . '；工具箱底下有「MCP 系統設定」、沒有主控台', $ok, $t_json( [ 'access' => $access, 'at_connect' => $at_con, 'at_console' => $at_cs, 'subs' => $subs, 'li' => mb_substr( $li, 0, 600 ) ] ) );
		} catch ( \Throwable $e ) {
			$t_ok( '[3] 完整選單流程（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . '）', false );
		}
	}

	/* ───── V 版本與文件 ───── */
	$main   = $t_read( 'ys-mcp.php' );
	$readme = $t_read( 'README.md' );
	$log    = $t_read( 'CHANGELOG.md' );
	$from   = strpos( $log, '## 1.4.2（' );
	$to     = false !== $from ? strpos( $log, "\n## ", $from + 5 ) : false;
	$sec    = false !== $from ? substr( $log, $from, false !== $to ? $to - $from : null ) : '';
	$t_ok( '[V] 版本不早於 1.4.2（外掛標頭、README 跟常數一致）；CHANGELOG 1.4.2 寫到主控台移出工具箱與待核准數', defined( 'YS_MCP_VERSION' ) && version_compare( YS_MCP_VERSION, '1.4.2', '>=' ) && 1 === preg_match( '/\*\s*Version:\s*' . preg_quote( YS_MCP_VERSION, '/' ) . '\s*$/m', $main ) && false !== strpos( $readme, '版本：' . YS_MCP_VERSION ) && false !== strpos( $sec, 'MCP 主控台' ) && false !== strpos( $sec, '待核准數' ) && false !== strpos( $sec, '頂層' ) );
} catch ( \Throwable $e ) {
	$t_ok( '設定測試資料（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	wp_set_current_user( $t_admin );
	[ $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages ] = $t_menu_bak;
	$t_appr_t = YSTableMaker::table( 'approvals' );
	foreach ( $t_apprs as $id ) {
		$row = YSApprovalRepository::find( (int) $id );
		if ( $row && 0 === strpos( (string) $row['preview_summary'], $t_tag ) ) {
			$wpdb->delete( $t_appr_t, [ 'id' => (int) $id ] ); // phpcs:ignore WordPress.DB
		}
	}
	foreach ( $t_agents as $id ) {
		$row = YSAgentRepository::find( $id );
		if ( $row && 0 === strpos( (string) $row['name'], $t_tag ) ) {
			YSAgentRepository::revoke( $id );
			YSAgentRepository::delete( $id );
		}
	}
	if ( $t_agents ) {
		$in = implode( ',', array_map( 'intval', $t_agents ) );
		$wpdb->query( "DELETE FROM {$t_appr_t} WHERE agent_id IN ({$in})" ); // phpcs:ignore WordPress.DB
		$wpdb->query( 'DELETE FROM ' . YSTableMaker::table( 'audit' ) . " WHERE agent_id IN ({$in})" ); // phpcs:ignore WordPress.DB
	}
	foreach ( $t_users as $uid ) {
		$u = get_user_by( 'id', $uid );
		if ( $u && 0 === strpos( (string) $u->user_login, $t_tag ) ) {
			wp_delete_user( $uid );
		}
	}
	if ( $t_backup ) {
		$wpdb->replace( $t_settings, $t_backup ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->delete( $t_settings, [ 'setting_key' => 'console_access' ] ); // phpcs:ignore WordPress.DB
	}
	YSConsoleAccess::flush();
	$left_a = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name LIKE %s', $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$left_p = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_appr_t} WHERE preview_summary LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$left_u = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	echo "清理：本輪代理剩 {$left_a}、核准單剩 {$left_p}、帳號剩 {$left_u}\n";
}

echo "\n小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
