<?php
/**
 * YS MCP 1.4.3 自我測試：核准統一在 MCP 主控台、網站管理員在任何核准頁都能核准、選單預設排在控制台後面。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-143.php --user=<管理員>
 * 涵蓋：
 * 1 選單位置：「連線 AI 助理」2.1、「MCP 主控台」2.2；用 WordPress 的 wp-admin/menu.php 排完後，兩個緊接在控制台後面。
 * 2 分頁：MCP 系統設定沒有「核准佇列」；連線 AI 助理對網站管理員、主控台管理級沒有「我的核准單」，對其他人（含主控台檢視級）有。
 * 3 舊網址轉址：系統設定的核准佇列（帶狀態、頁碼）→ 主控台核准單；網站管理員、主控台管理級的「我的核准單」→ 主控台；
 *   其他人的「我的核准單」不轉；別的分頁不轉；開不了主控台的人開系統設定核准佇列不轉。
 * 4 我的核准單（畫面）：網站管理員看自己限管理員核准的單有「核准」按鈕、沒有「一律由網站管理員核准」；
 *   一般帳號看自己限管理員核准的單只有「拒絕」、有提示，提示寫主控台。
 * 5 我的核准單（admin-ajax）：網站管理員核准自己限管理員核准的單成功；一般帳號被拒、訊息指向主控台。
 * 6 去哪裡核准：YSApprovalRoute::place() 對網站管理員、主控台管理級寫主控台，其他人寫我的核准單；
 *   依輸入算破壞性的提醒只寫「只有網站管理員能核准」，不再寫核准佇列；guides 不再寫「核准佇列」。
 * V 版本與 CHANGELOG。
 * 自建資料一律 ysmcp03-143t- 前綴（帳號、連線、核准單）；console_access 設定先備份原始列、結束還原；結束時讀回沒有殘留。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSApprovalRoute;
use YangSheep\MCP\Admin\YSConnectAjax;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSConsoleAccess;

global $wpdb, $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages, $_wp_menu_nopriv, $_wp_submenu_nopriv,
	$_wp_real_parent_file, $menu_order, $default_menu_order, $self, $parent_file, $submenu_file, $plugin_page, $pagenow, $typenow,
	$taxnow, $_wp_last_object_menu, $_wp_last_utility_menu, $wp_locale, $hook_suffix, $page_hook, $title, $compat, $awaiting_mod,
	$ptype, $ptype_obj, $ptype_file, $ptype_for_id, $ptype_menu_id, $ptype_menu_position, $menu_icon, $edit_tags_file, $tax,
	$count_users, $change_theme, $appearance_cap, $customize_url, $submenu_file_compat, $update_title, $total_update_count;

require_once ABSPATH . 'wp-admin/includes/admin.php';

$t_fail = 0;
$t_pass = 0;
$t_skip = 0;
$t_tag  = 'ysmcp03-143t-';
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
$t_appr_t   = YSTableMaker::table( 'approvals' );
$t_keys     = [ 'console_access', 'access_policy' ];
$t_backup   = [];
foreach ( $t_keys as $k ) {
	$t_backup[ $k ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t_settings} WHERE setting_key = %s", $k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
$t_users    = [];
$t_agents   = [];
$t_menu_bak = [ $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages ];
$t_get_bak  = $_GET;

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
			'display_name' => 'T143 ' . $login,
			'role'         => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試帳號 ' . $login . '：' . $id->get_error_message() );
	}
	$t_users[] = (int) $id;
	return (int) $id;
};
// 開一張限網站管理員核准的單（依輸入算破壞性）。
$t_mkappr = static function ( int $agent_id, int $uid, string $k ) use ( $t_tag ): int {
	return YSApprovalRepository::create(
		[
			'agent_id'        => $agent_id,
			'user_id'         => $uid,
			'ability'         => 'ys-mcp/block-delete',
			'risk'            => 'destructive',
			'input_hash'      => md5( $t_tag . $k ),
			'input_preview'   => wp_json_encode( [ 'post_id' => 1, 'path' => $k ] ),
			'preview_summary' => $t_tag . $k,
			'preview_alert'   => 1,
			'human_preview'   => (string) wp_json_encode( YSApprovalPreview::with_escalation( null, $t_tag . '測試原因' ), JSON_UNESCAPED_UNICODE ),
		],
		1
	);
};
// 呼叫轉址；回傳轉去的網址（沒轉＝空字串）。
$t_redirect = static function ( array $get, int $uid ): string {
	wp_set_current_user( $uid );
	$_GET = $get;
	$to   = '';
	// 最先接（別的外掛的 wp_redirect 篩選之前），記下 YS MCP 要轉去的網址就停。
	$hook = static function ( $location ) use ( &$to ) {
		$to = (string) $location;
		throw new \RuntimeException( 'ysmcp03-redirect' );
	};
	add_filter( 'wp_redirect', $hook, PHP_INT_MIN );
	try {
		YSApprovalRoute::redirect_old_tabs();
	} catch ( \RuntimeException $e ) {
		if ( 'ysmcp03-redirect' !== $e->getMessage() ) {
			throw $e;
		}
	} finally {
		remove_filter( 'wp_redirect', $hook, PHP_INT_MIN );
	}
	return $to;
};
// 模擬「我的核准單」的 admin-ajax。
$t_ajax = static function ( int $uid, int $approval_id, string $decision ): array {
	wp_set_current_user( $uid );
	$doing = static fn() => true;
	$die   = static fn() => static function () {
		throw new \RuntimeException( 'ysmcp03-ajax-die' );
	};
	add_filter( 'wp_doing_ajax', $doing, PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
	$nonce                = wp_create_nonce( YSConnectPage::NONCE_ACTION );
	$_POST['nonce']       = $nonce; // phpcs:ignore WordPress.Security.NonceVerification
	$_REQUEST['nonce']    = $nonce; // phpcs:ignore WordPress.Security.NonceVerification
	$_POST['approval_id'] = (string) $approval_id; // phpcs:ignore WordPress.Security.NonceVerification
	$_POST['decision']    = $decision; // phpcs:ignore WordPress.Security.NonceVerification
	ob_start();
	try {
		YSConnectAjax::approval_decide();
	} catch ( \RuntimeException $e ) {
		if ( 'ysmcp03-ajax-die' !== $e->getMessage() ) {
			ob_end_clean();
			throw $e;
		}
	} finally {
		remove_filter( 'wp_doing_ajax', $doing, PHP_INT_MAX );
		remove_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
		unset( $_POST['nonce'], $_REQUEST['nonce'], $_POST['approval_id'], $_POST['decision'] ); // phpcs:ignore WordPress.Security.NonceVerification
	}
	$out = (string) ob_get_clean();
	$j   = json_decode( $out, true );
	return is_array( $j ) ? $j : [ 'raw' => $out ];
};
// 用某個人的身分畫「我的核准單」（待核准）。
$t_mine_html = static function ( int $uid ): string {
	wp_set_current_user( $uid );
	$_GET = [
		'page'   => YSConnectPage::PAGE_SLUG,
		'tab'    => 'approvals',
		'status' => YSApprovalRepository::STATUS_PENDING,
	];
	$data = [
		'ctx'          => 'connect',
		'self_approve' => true,
		'me'           => $uid,
	] + YSAdminMenu::approvals_data( $uid );
	ob_start();
	YSAdminMenu::include_template( 'admin/approvals.php', $data );
	return (string) ob_get_clean();
};
// 某張單那一列的動作欄。
$t_row_actions = static function ( string $html, int $id ): string {
	return preg_match( '/<td[^>]*>#' . $id . '<\/td>[\s\S]*?<\/tr>/u', $html, $m ) ? $m[0] : '';
};

try {
	$t_editor  = $t_mkuser( $t_tag . 'editor', 'editor' );
	$t_manager = $t_mkuser( $t_tag . 'manager', 'editor' );
	$t_viewer  = $t_mkuser( $t_tag . 'viewer', 'editor' );
	YSConsoleAccess::save(
		[
			YSConsoleAccess::VIEW   => [
				'roles' => [],
				'users' => [ $t_viewer ],
			],
			YSConsoleAccess::MANAGE => [
				'roles' => [],
				'users' => [ $t_manager ],
			],
		]
	);
	YSConsoleAccess::flush();
	// 一般帳號要被存取政策允許，才能用連線 AI 助理（我的核准單、admin-ajax）。
	\YangSheep\MCP\Policy\YSAccessPolicy::add_user_scope( $t_editor, [ 'presets' => [ 'all' ], 'tools' => [] ] );
	\YangSheep\MCP\Policy\YSAccessPolicy::flush();

	/* ───── 1 選單位置 ───── */
	// 1.4.5 起位置改 2.01／2.02（避開別的外掛常用的 2.1），這裡只驗：在控制台（2）和 3 之間、連線 AI 助理在主控台前面（WordPress 用自然排序）。
	$t_ok( '[1] 預設位置：控制台後面，連線 AI 助理在 MCP 主控台前面', strnatcasecmp( '2', (string) YSConnectPage::POSITION ) < 0 && strnatcasecmp( (string) YSConnectPage::POSITION, (string) YSConsolePage::POSITION ) < 0 && strnatcasecmp( (string) YSConsolePage::POSITION, '3' ) < 0, YSConnectPage::POSITION . '／' . YSConsolePage::POSITION );
	if ( function_exists( 'add_menu_classes' ) ) {
		++$t_skip;
		echo "SKIP  [1] wp-admin/menu.php 排序（這個程序已經跑過）\n";
	} else {
		try {
			wp_set_current_user( $t_admin );
			foreach ( [ 'menu', 'submenu', 'admin_page_hooks', '_registered_pages', '_parent_pages', '_wp_menu_nopriv', '_wp_submenu_nopriv' ] as $g ) {
				$GLOBALS[ $g ] = [];
			}
			foreach ( [ '_admin_menu', 'admin_menu', 'custom_menu_order', 'menu_order', 'add_menu_classes' ] as $h ) {
				remove_all_filters( $h );
			}
			add_action( 'admin_menu', [ YSAdminMenu::class, 'register_menu' ], 26 );
			add_action( 'admin_menu', [ YSConnectPage::class, 'register_menu' ], 26 );
			add_action( 'admin_menu', [ YSConsolePage::class, 'register_menu' ], 27 );
			$pagenow = 'index.php';
			$self    = 'index.php';
			$typenow = '';
			$taxnow  = '';
			require ABSPATH . 'wp-admin/menu.php';
			$top = array_values( array_filter( array_map( static fn( $i ) => (string) ( $i[2] ?? '' ), (array) $menu ), static fn( $s ) => '' !== $s ) );
			$at  = array_search( 'index.php', $top, true );
			$t_ok( '[1] WordPress 排完：控制台後面緊接「連線 AI 助理」「MCP 主控台」', false !== $at && YSConnectPage::PAGE_SLUG === ( $top[ $at + 1 ] ?? '' ) && YSConsolePage::PAGE_SLUG === ( $top[ $at + 2 ] ?? '' ), $t_json( array_slice( $top, 0, 6 ) ) );
		} catch ( \Throwable $e ) {
			$t_ok( '[1] wp-admin/menu.php 排序（例外 ' . $e->getMessage() . '）', false );
		}
	}

	/* ───── 2 分頁 ───── */
	$t_ok( '[2] MCP 系統設定沒有「核准佇列」分頁', ! isset( YSAdminMenu::TABS['approvals'] ) && ! isset( YSAdminMenu::tabs()['approvals'] ) );
	$t_ok(
		'[2] 連線 AI 助理：網站管理員、主控台管理級沒有「我的核准單」；一般帳號、主控台檢視級有',
		! isset( YSConnectPage::tabs( $t_admin )['approvals'] ) && ! isset( YSConnectPage::tabs( $t_manager )['approvals'] )
			&& isset( YSConnectPage::tabs( $t_editor )['approvals'] ) && isset( YSConnectPage::tabs( $t_viewer )['approvals'] ),
		$t_json( [ array_keys( YSConnectPage::tabs( $t_admin ) ), array_keys( YSConnectPage::tabs( $t_editor ) ) ] )
	);

	/* ───── 3 轉址 ───── */
	$want = YSConsolePage::url( 'approvals', [ 'status' => 'approved', 'paged' => '2' ] );
	$got  = [
		'settings_admin'  => $t_redirect( [ 'page' => YSAdminMenu::PAGE_SLUG, 'tab' => 'approvals', 'status' => 'approved', 'paged' => '2' ], $t_admin ),
		'mine_admin'      => $t_redirect( [ 'page' => YSConnectPage::PAGE_SLUG, 'tab' => 'approvals' ], $t_admin ),
		'mine_manager'    => $t_redirect( [ 'page' => YSConnectPage::PAGE_SLUG, 'tab' => 'approvals' ], $t_manager ),
		'mine_editor'     => $t_redirect( [ 'page' => YSConnectPage::PAGE_SLUG, 'tab' => 'approvals' ], $t_editor ),
		'mine_viewer'     => $t_redirect( [ 'page' => YSConnectPage::PAGE_SLUG, 'tab' => 'approvals' ], $t_viewer ),
		'settings_audit'  => $t_redirect( [ 'page' => YSAdminMenu::PAGE_SLUG, 'tab' => 'audit' ], $t_admin ),
		'settings_editor' => $t_redirect( [ 'page' => YSAdminMenu::PAGE_SLUG, 'tab' => 'approvals' ], $t_editor ),
	];
	$t_ok(
		'[3] 舊網址：系統設定核准佇列（保留狀態、頁碼）、管理員與主控台管理級的我的核准單 → 主控台核准單；一般帳號與檢視級的我的核准單、別的分頁、開不了主控台的人不轉',
		$want === $got['settings_admin'] && YSConsolePage::url( 'approvals' ) === $got['mine_admin'] && YSConsolePage::url( 'approvals' ) === $got['mine_manager']
			&& '' === $got['mine_editor'] && '' === $got['mine_viewer'] && '' === $got['settings_audit'] && '' === $got['settings_editor'],
		$t_json( [ 'want' => $want, 'got' => $got ] )
	);

	/* ───── 4、5 我的核准單 ───── */
	$ra = YSAgentRepository::create( [ 'name' => $t_tag . 'agent-admin', 'user_id' => $t_admin ], $t_admin );
	$re = YSAgentRepository::create( [ 'name' => $t_tag . 'agent-editor', 'user_id' => $t_editor ], $t_admin );
	if ( is_wp_error( $ra ) || is_wp_error( $re ) ) {
		throw new \RuntimeException( '建立測試連線失敗' );
	}
	$t_agents[] = (int) $ra[0];
	$t_agents[] = (int) $re[0];
	$pa         = $t_mkappr( (int) $ra[0], $t_admin, 'admin' );
	$pe         = $t_mkappr( (int) $re[0], $t_editor, 'editor' );
	$row_a      = (array) YSApprovalRepository::find( $pa );
	$t_ok( '[4] 測試單是限網站管理員核准的單', $pa > 0 && $pe > 0 && \YangSheep\MCP\Policy\YSApprovalRules::admin_only_row( $row_a ) );

	$cell_a = $t_row_actions( $t_mine_html( $t_admin ), $pa );
	$t_ok( '[4] 網站管理員看自己限管理員核准的單：有「核准」按鈕，沒有「一律由網站管理員核准」', '' !== $cell_a && false !== strpos( $cell_a, 'data-decision="approve"' ) && false === strpos( $cell_a, '一律由網站管理員核准' ), mb_substr( $cell_a, -800 ) );
	$html_e = $t_mine_html( $t_editor );
	$cell_e = $t_row_actions( $html_e, $pe );
	$t_ok( '[4] 一般帳號看自己限管理員核准的單：只有「拒絕」與提示', '' !== $cell_e && false === strpos( $cell_e, 'data-decision="approve"' ) && false !== strpos( $cell_e, 'data-decision="reject"' ) && false !== strpos( $cell_e, '一律由網站管理員核准' ), mb_substr( $cell_e, -800 ) );

	$r_e = $t_ajax( $t_editor, $pe, 'approve' );
	$row = (array) YSApprovalRepository::find( $pe );
	$t_ok( '[5] 一般帳號在我的核准單核准限管理員的單：被拒、單還是待核准、訊息指向主控台', empty( $r_e['success'] ) && YSApprovalRepository::STATUS_PENDING === ( $row['status'] ?? '' ) && false !== strpos( (string) ( $r_e['data']['message'] ?? '' ), YSApprovalRoute::CONSOLE_PLACE ) && false === strpos( (string) ( $r_e['data']['message'] ?? '' ), '核准佇列' ), $t_json( $r_e ) );
	$r_a = $t_ajax( $t_admin, $pa, 'approve' );
	$row = (array) YSApprovalRepository::find( $pa );
	$t_ok( '[5] 網站管理員在我的核准單核准自己限管理員的單：成功、單變成已核准、核准者是自己', ! empty( $r_a['success'] ) && YSApprovalRepository::STATUS_APPROVED === ( $row['status'] ?? '' ) && (int) ( $row['decided_by'] ?? 0 ) === $t_admin, $t_json( [ $r_a, $row['status'] ?? null ] ) );

	/* ───── 6 去哪裡核准 ───── */
	$t_ok(
		'[6] 去哪裡核准：網站管理員、主控台管理級＝主控台；一般帳號、主控台檢視級＝我的核准單',
		YSApprovalRoute::CONSOLE_PLACE === YSApprovalRoute::place( $t_admin ) && YSApprovalRoute::CONSOLE_PLACE === YSApprovalRoute::place( $t_manager )
			&& YSApprovalRoute::MINE_PLACE === YSApprovalRoute::place( $t_editor ) && YSApprovalRoute::MINE_PLACE === YSApprovalRoute::place( $t_viewer )
	);
	$warn = (array) ( YSApprovalPreview::with_escalation( null, 'x' )['warnings'] ?? [] );
	$t_ok( '[6] 依輸入算破壞性的提醒：寫「只有網站管理員能核准」，不寫核准佇列、不說我的核准單不能核准', false !== strpos( (string) ( $warn[0] ?? '' ), '這張單只有網站管理員能核准' ) && false === strpos( (string) ( $warn[0] ?? '' ), '核准佇列' ), $t_json( $warn ) );
	$left = [];
	foreach ( (array) glob( YS_MCP_PLUGIN_DIR . 'guides/*.md' ) as $f ) {
		if ( false !== strpos( (string) file_get_contents( $f ), '核准佇列' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$left[] = basename( $f );
		}
	}
	foreach ( [ 'src/Server/YSToolCaller.php', 'src/Admin/YSConnectAjax.php', 'templates/partials/agent-detail.php', 'README.md' ] as $rel ) {
		if ( 1 === preg_match( '/核准佇列」|在核准佇列/u', $t_read( $rel ) ) ) {
			$left[] = $rel;
		}
	}
	$t_ok( '[6] guides、AI 訊息、說明不再叫人去「核准佇列」', [] === $left, $t_json( $left ) );

	/* ───── V ───── */
	$main = $t_read( 'ys-mcp.php' );
	$log  = $t_read( 'CHANGELOG.md' );
	$from = strpos( $log, '## 1.4.3（' );
	$to   = false !== $from ? strpos( $log, "\n## ", $from + 5 ) : false;
	$sec  = false !== $from ? substr( $log, $from, false !== $to ? $to - $from : null ) : '';
	$t_ok( '[V] 版本不早於 1.4.3（外掛標頭、README 跟常數一致）；CHANGELOG 1.4.3 寫到主控台、核准佇列、控制台', defined( 'YS_MCP_VERSION' ) && version_compare( YS_MCP_VERSION, '1.4.3', '>=' ) && 1 === preg_match( '/\*\s*Version:\s*' . preg_quote( YS_MCP_VERSION, '/' ) . '\s*$/m', $main ) && false !== strpos( $t_read( 'README.md' ), '版本：' . YS_MCP_VERSION ) && false !== strpos( $sec, 'MCP 主控台' ) && false !== strpos( $sec, '核准佇列' ) && false !== strpos( $sec, '控制台' ) );
} catch ( \Throwable $e ) {
	$t_ok( '設定測試資料（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	wp_set_current_user( $t_admin );
	$_GET = $t_get_bak;
	[ $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages ] = $t_menu_bak;
	foreach ( $t_agents as $id ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t_appr_t} WHERE agent_id = %d AND preview_summary LIKE %s", $id, $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
		$row = YSAgentRepository::find( $id );
		if ( $row && 0 === strpos( (string) $row['name'], $t_tag ) ) {
			YSAgentRepository::revoke( $id );
			YSAgentRepository::delete( $id );
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $id ) ); // phpcs:ignore WordPress.DB
	}
	foreach ( $t_users as $uid ) {
		$u = get_user_by( 'id', $uid );
		if ( $u && 0 === strpos( (string) $u->user_login, $t_tag ) ) {
			wp_delete_user( $uid );
		}
	}
	foreach ( $t_keys as $k ) {
		if ( $t_backup[ $k ] ) {
			$wpdb->replace( $t_settings, $t_backup[ $k ] ); // phpcs:ignore WordPress.DB
		} else {
			$wpdb->delete( $t_settings, [ 'setting_key' => $k ] ); // phpcs:ignore WordPress.DB
		}
	}
	YSConsoleAccess::flush();
	\YangSheep\MCP\Policy\YSAccessPolicy::flush();
	$left_a = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name LIKE %s', $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$left_p = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_appr_t} WHERE preview_summary LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$left_u = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	echo "清理：本輪代理剩 {$left_a}、核准單剩 {$left_p}、帳號剩 {$left_u}\n";
}

echo "\n小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
