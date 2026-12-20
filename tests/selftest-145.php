<?php
/**
 * YS MCP 1.4.5 自我測試：「連線 AI 助理」「MCP 主控台」的預設位置不跟別的外掛撞號。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-145.php --user=<管理員>
 * 涵蓋：
 * 1 位置常數是 2.01、2.02（字串），自然排序在 2 之後、2.1 之前。
 * 2 完整選單流程（wp-admin/menu.php）：先有別的外掛在 2.1、2.2 登記頂層選單（模擬 YS CACHE 的快取管理先登記），
 *   YS MCP 兩個選單的鍵還是原本的 2.01、2.02（沒有撞號被加亂數）；WordPress 排完後控制台後面依序是
 *   連線 AI 助理、MCP 主控台，接著才是 2.1、2.2 的別的選單。
 * V 版本與 CHANGELOG。
 * 只在這個程序裡登記假的選單，不寫資料。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Admin\YSConsolePage;

// eval-file 在函式範圍執行：wp-admin/menu.php 用到的全域變數要宣告。
global $wpdb, $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages, $_wp_menu_nopriv, $_wp_submenu_nopriv,
	$_wp_real_parent_file, $menu_order, $default_menu_order, $self, $parent_file, $submenu_file, $plugin_page, $pagenow, $typenow,
	$taxnow, $_wp_last_object_menu, $_wp_last_utility_menu, $wp_locale, $hook_suffix, $page_hook, $title, $compat, $awaiting_mod,
	$ptype, $ptype_obj, $ptype_file, $ptype_for_id, $ptype_menu_id, $ptype_menu_position, $menu_icon, $edit_tags_file, $tax,
	$count_users, $change_theme, $appearance_cap, $customize_url, $submenu_file_compat, $update_title, $total_update_count;

require_once ABSPATH . 'wp-admin/includes/admin.php';

$t_fail = 0;
$t_pass = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $detail = '' ) use ( &$t_fail, &$t_pass ) {
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : '  (' . $detail . ')' ) . "\n";
	$ok ? $t_pass++ : $t_fail++;
};
$t_json = static fn( $v ) => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

/* ───── 1 常數 ───── */
$c1 = YSConnectPage::POSITION;
$c2 = YSConsolePage::POSITION;
$t_ok(
	'[1] 位置是字串 2.01、2.02；自然排序在 2 之後、2.1 之前',
	'2.01' === $c1 && '2.02' === $c2 && strnatcasecmp( '2', $c1 ) < 0 && strnatcasecmp( $c1, $c2 ) < 0 && strnatcasecmp( $c2, '2.1' ) < 0,
	$t_json( [ $c1, $c2 ] )
);

/* ───── 2 完整選單流程 ───── */
if ( function_exists( 'add_menu_classes' ) ) {
	++$t_skip;
	echo "SKIP  [2] wp-admin/menu.php 排序（這個程序已經跑過）\n";
} else {
	try {
		$admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
		wp_set_current_user( (int) ( $admins[0] ?? get_current_user_id() ) );
		foreach ( [ 'menu', 'submenu', 'admin_page_hooks', '_registered_pages', '_parent_pages', '_wp_menu_nopriv', '_wp_submenu_nopriv' ] as $g ) {
			$GLOBALS[ $g ] = [];
		}
		foreach ( [ '_admin_menu', 'admin_menu', 'custom_menu_order', 'menu_order', 'add_menu_classes' ] as $h ) {
			remove_all_filters( $h );
		}
		// 別的外掛先登記 2.1、2.2（優先序比 YS MCP 早）。
		add_action(
			'admin_menu',
			static function () {
				add_menu_page( 'ysmcp03-145 快取', 'ysmcp03-145 快取', 'manage_options', 'ysmcp03-145-a', '__return_null', '', 2.1 );
				add_menu_page( 'ysmcp03-145 其他', 'ysmcp03-145 其他', 'manage_options', 'ysmcp03-145-b', '__return_null', '', '2.2' );
			},
			5
		);
		add_action( 'admin_menu', [ YSAdminMenu::class, 'register_menu' ], 26 );
		add_action( 'admin_menu', [ YSConnectPage::class, 'register_menu' ], 26 );
		add_action( 'admin_menu', [ YSConsolePage::class, 'register_menu' ], 27 );
		$pagenow = 'index.php';
		$self    = 'index.php';
		$typenow = '';
		$taxnow  = '';
		require ABSPATH . 'wp-admin/menu.php';
		$keys = [];
		foreach ( (array) $menu as $k => $item ) {
			$keys[ (string) ( $item[2] ?? '' ) ] = (string) $k;
		}
		$t_ok(
			'[2] 別的外掛先佔 2.1、2.2：YS MCP 的鍵還是 2.01、2.02（沒有撞號加亂數）',
			'2.01' === ( $keys[ YSConnectPage::PAGE_SLUG ] ?? '' ) && '2.02' === ( $keys[ YSConsolePage::PAGE_SLUG ] ?? '' ),
			$t_json( array_intersect_key( $keys, array_flip( [ YSConnectPage::PAGE_SLUG, YSConsolePage::PAGE_SLUG, 'ysmcp03-145-a', 'ysmcp03-145-b' ] ) ) )
		);
		$top = array_values( array_filter( array_map( static fn( $i ) => (string) ( $i[2] ?? '' ), (array) $menu ), static fn( $s ) => '' !== $s ) );
		$at  = array_search( 'index.php', $top, true );
		$t_ok(
			'[2] WordPress 排完：控制台 → 連線 AI 助理 → MCP 主控台 → 2.1 → 2.2',
			false !== $at && [ 'index.php', YSConnectPage::PAGE_SLUG, YSConsolePage::PAGE_SLUG, 'ysmcp03-145-a', 'ysmcp03-145-b' ] === array_slice( $top, (int) $at, 5 ),
			$t_json( array_slice( $top, 0, 8 ) )
		);
	} catch ( \Throwable $e ) {
		$t_ok( '[2] wp-admin/menu.php 排序（例外 ' . $e->getMessage() . '）', false );
	}
}

/* ───── V 版本 ───── */
$root = dirname( __DIR__ );
$head = (string) file_get_contents( $root . '/ys-mcp.php' );
$cl   = (string) file_get_contents( $root . '/CHANGELOG.md' );
$rd   = (string) file_get_contents( $root . '/README.md' );
preg_match( '/\*\s*Version:\s*([0-9.]+)/', $head, $m1 );
preg_match( '/- 版本：([0-9.]+)/', $rd, $m2 );
$v  = (string) ( $m1[1] ?? '' );
$s  = strpos( $cl, '## 1.4.5' );
$se = false !== $s ? substr( $cl, $s, (int) strpos( $cl, "\n## ", $s + 5 ) - $s ) : '';
$t_ok(
	'[V] 版本不早於 1.4.5（外掛標頭、README 跟常數一致）；CHANGELOG 1.4.5 寫到撞號與控制台',
	version_compare( $v, '1.4.5', '>=' ) && YS_MCP_VERSION === $v && ( $m2[1] ?? '' ) === $v
		&& false !== strpos( $se, '撞號' ) && false !== strpos( $se, '控制台' ),
	$v
);

echo "\n小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
