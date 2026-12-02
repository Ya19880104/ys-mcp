<?php
/**
 * YS MCP 自我測試：MCP 主控台（0.4.0-beta.1）
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-console.php
 *
 * 1 存取等級：預設只有管理員（manage_options）；指定角色、指定使用者；檢視與管理兩級（同時列在兩級＝管理）；
 *   動態能力 ys_mcp_console_view／ys_mcp_console_manage；帳號被刪時從設定拿掉。
 * 2 設定：只有 manage_options（nonce ys_mcp_admin）能改；存在 ys_mcp_settings 的 console_access，不新增 wp_options 列；清理規則。
 * 3 頁面與 AJAX 的關卡：沒被指定的人開頁面 403；檢視級呼叫管理動作被擋；nonce 錯誤被擋；目標不存在回錯誤。
 * 4 管理級的規則：停用／啟用／撤銷別人的連線、核准／拒絕；「永遠要核准」只有管理員能核准；權限比自己高的帳號不能動；
 *   管理員停用的連線只有管理員能重新啟用；自己的單照核准規則；刪除、重新產生金鑰、改授權不在主控台。
 * 5 稽核：主控台的操作寫進稽核（user_id＝操作者、說明寫「主控台」與操作者登入名、核准單號）。
 * 6 不外洩：各分頁的 HTML、資料陣列與 CSV 都沒有金鑰、金鑰雜湊、金鑰前綴；檢視者看不到權限比自己高的帳號的參數；遮蔽照舊。
 * 7 CSV：只有畫面欄位、沒有參數內容、UTF-8 BOM、公式字元防護。
 * 8 選單：被指定的人看得到「MCP 主控台」、沒被指定的看不到；系統設定有「主控台存取」分頁。
 *
 * 自己建立、自己清理（finally）：
 * - 使用者 ysmcp03-con- 開頭；名稱 ysmcp03-con- 開頭的代理（連同授權、核准單、OAuth 權杖、這些代理的稽核列）；
 * - 設定表 console_access、access_policy、approval_rules 先備份原始列，結束時逐列還原；
 * - $_POST、$_REQUEST、$_GET 結束時清空；測試用的 filter 結束時拿掉；目前使用者與選單全域變數還原。
 * 金鑰只留在記憶體裡做比對，不印出來。每項印 PASS／FAIL；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminAjax;
use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConsoleAjax;
use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSConsoleAccess;

require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$ys_cs_fail  = 0;
$ys_cs_pass  = 0;
$ys_cs_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$ys_cs_fail, &$ys_cs_pass ): void {
	if ( $ok ) {
		++$ys_cs_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_cs_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? "  ({$extra})" : '' ) . "\n";
	}
};

// 紅燈：主控台還沒實作時，每一區各記一筆 FAIL 後結束（不讓後面呼叫不存在的類別而致命錯誤）。
$ys_cs_classes = [ YSConsoleAccess::class, YSConsolePage::class, YSConsoleAjax::class ];
$ys_cs_missing = array_values( array_filter( $ys_cs_classes, static fn( string $c ): bool => ! class_exists( $c ) ) );
if ( [] !== $ys_cs_missing ) {
	foreach ( [ '[1] 存取等級', '[2] 設定只有管理員能改', '[3] 頁面與 AJAX 關卡', '[4] 管理級規則', '[5] 稽核', '[6] 不外洩', '[7] CSV', '[8] 選單' ] as $ys_cs_label ) {
		$ys_cs_check( $ys_cs_label, false, '缺類別：' . implode( '、', $ys_cs_missing ) );
	}
	echo "\n{$ys_cs_pass} passed, {$ys_cs_fail} failed\n";
	exit( 1 );
}

global $wpdb, $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages;
$ys_cs_settings = YSTableMaker::table( 'settings' );
$ys_cs_audit    = YSTableMaker::table( 'audit' );
$ys_cs_keys     = [ 'console_access', 'access_policy', 'approval_rules' ];
$ys_cs_backup   = [];
foreach ( $ys_cs_keys as $ys_cs_k ) {
	$ys_cs_backup[ $ys_cs_k ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ys_cs_settings} WHERE setting_key = %s", $ys_cs_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
$ys_cs_users     = [];
$ys_cs_agents    = [];
$ys_cs_approvals = [];
$ys_cs_secrets   = []; // 這次拿到的金鑰（只比對、不印）。
$ys_cs_prev      = get_current_user_id();
$ys_cs_menu_bak  = [ $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages ];

$ys_cs_mkuser = static function ( string $login, string $role ) use ( &$ys_cs_users ): int {
	$existing = get_user_by( 'login', $login );
	if ( $existing ) {
		wp_delete_user( (int) $existing->ID );
	}
	$id = wp_insert_user(
		[
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 32, true, true ),
			'user_email' => $login . '@example.invalid',
			'role'       => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		echo 'FAIL  建立測試帳號 ' . $login . '：' . $id->get_error_message() . "\n";
		exit( 1 );
	}
	$ys_cs_users[] = (int) $id;
	return (int) $id;
};
$ys_cs_mkagent = static function ( string $name, int $user_id, int $by ) use ( &$ys_cs_agents, &$ys_cs_secrets ): int {
	$r = YSAgentRepository::create( [ 'name' => $name, 'user_id' => $user_id, 'ip_allowlist' => "203.0.113.7\n198.51.100.0/24" ], $by );
	if ( is_wp_error( $r ) ) {
		echo 'FAIL  建立測試代理 ' . $name . '：' . $r->get_error_message() . "\n";
		exit( 1 );
	}
	$ys_cs_agents[]  = (int) $r[0];
	$ys_cs_secrets[] = (string) $r[1];
	return (int) $r[0];
};
$ys_cs_mkapproval = static function ( int $agent_id, int $user_id, string $ability, string $risk ) use ( &$ys_cs_approvals ): int {
	$id = YSApprovalRepository::create(
		[
			'agent_id'        => $agent_id,
			'user_id'         => $user_id,
			'ability'         => $ability,
			'risk'            => $risk,
			'input_hash'      => hash( 'sha256', $ability . $agent_id . wp_rand() ),
			'input_preview'   => '{"title":"ysmcp03-con-approval-' . $agent_id . '"}',
			'preview_summary' => 'ysmcp03-con 測試核准單',
		],
		24
	);
	$ys_cs_approvals[] = $id;
	return $id;
};
$ys_cs_last = static function ( int $agent_id, string $code ) use ( $ys_cs_audit ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ys_cs_audit} WHERE agent_id = %d AND error_code = %s ORDER BY id DESC LIMIT 1", $agent_id, $code ), ARRAY_A ); // phpcs:ignore WordPress.DB
	return is_array( $row ) ? $row : null;
};
$ys_cs_show = static function ( ?array $row ): string {
	return is_array( $row ) ? (string) $row['error_code'] . ' u' . (int) $row['user_id'] . ' ap' . (int) $row['approval_id'] . ' ' . mb_substr( (string) $row['message'], 0, 160 ) : '沒有紀錄';
};

// 呼叫 admin-ajax handler：攔下 wp_die、收回 JSON。
$ys_cs_die  = static function () {
	return static function () {
		throw new \RuntimeException( 'ys-cs-die' );
	};
};
$ys_cs_ajax = static function ( string $class, string $method, array $post, int $as, string $nonce_action ) use ( $ys_cs_die ): array {
	wp_set_current_user( $as );
	$_POST    = $post + [ 'nonce' => '' === $nonce_action ? 'ysmcp03-bad-nonce' : wp_create_nonce( $nonce_action ) ];
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $ys_cs_die, PHP_INT_MAX );
	ob_start();
	try {
		$class::$method();
	} catch ( \RuntimeException $e ) {
		unset( $e );
	} finally {
		$out = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
		remove_filter( 'wp_die_ajax_handler', $ys_cs_die, PHP_INT_MAX );
		$_POST    = [];
		$_REQUEST = [];
	}
	$json = json_decode( $out, true );
	return is_array( $json ) ? $json : [ 'success' => null ];
};
$ys_cs_con = static function ( string $method, array $post, int $as, bool $good_nonce = true ) use ( $ys_cs_ajax ): array {
	return $ys_cs_ajax( YSConsoleAjax::class, $method, $post, $as, $good_nonce ? YSConsolePage::NONCE_ACTION : '' );
};
$ys_cs_msg = static function ( array $r ): string {
	return (string) ( $r['data']['message'] ?? '' );
};
// 畫一個分頁（攔 wp_die：回 [是否被擋, HTML]）。
$ys_cs_render = static function ( int $as, array $get ) use ( $ys_cs_die ): array {
	wp_set_current_user( $as );
	$_GET     = $get;
	$_REQUEST = $get;
	add_filter( 'wp_die_handler', $ys_cs_die, PHP_INT_MAX );
	$died = false;
	ob_start();
	try {
		YSConsolePage::render();
	} catch ( \RuntimeException $e ) {
		$died = 'ys-cs-die' === $e->getMessage();
	} finally {
		$html = (string) ob_get_clean();
		remove_filter( 'wp_die_handler', $ys_cs_die, PHP_INT_MAX );
		$_GET     = [];
		$_REQUEST = [];
	}
	return [ $died, $html ];
};
// 資料陣列裡有沒有某些鍵（遞迴）。
$ys_cs_has_key = static function ( $data, array $keys ) use ( &$ys_cs_has_key ): bool {
	if ( ! is_array( $data ) ) {
		return false;
	}
	foreach ( $data as $k => $v ) {
		if ( in_array( (string) $k, $keys, true ) || $ys_cs_has_key( $v, $keys ) ) {
			return true;
		}
	}
	return false;
};

try {
	// 先清掉之前中斷留下的同名測試資料。
	foreach ( YSAgentRepository::all() as $ys_cs_row ) {
		if ( 0 === strpos( (string) $ys_cs_row['name'], 'ysmcp03-con-' ) ) {
			$ys_cs_agents[] = (int) $ys_cs_row['id'];
		}
	}
	$wpdb->delete( $ys_cs_settings, [ 'setting_key' => 'console_access' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	YSSettings::flush_cache();
	YSConsoleAccess::flush();
	// 核准規則用預設（只有管理員角色可以核准自己的單），結束時還原。
	YSApprovalRules::save( YSApprovalRules::DEFAULT_RULES );

	$ys_cs_adm     = $ys_cs_mkuser( 'ysmcp03-con-admin', 'administrator' );
	$ys_cs_viewer  = $ys_cs_mkuser( 'ysmcp03-con-viewer', 'editor' );
	$ys_cs_manager = $ys_cs_mkuser( 'ysmcp03-con-manager', 'editor' );
	$ys_cs_none    = $ys_cs_mkuser( 'ysmcp03-con-none', 'editor' );
	$ys_cs_author  = $ys_cs_mkuser( 'ysmcp03-con-author', 'author' );
	$ys_cs_contrib = $ys_cs_mkuser( 'ysmcp03-con-contrib', 'contributor' );

	$ys_cs_a_adm   = $ys_cs_mkagent( 'ysmcp03-con-adm', $ys_cs_adm, $ys_cs_adm );
	$ys_cs_a_auth  = $ys_cs_mkagent( 'ysmcp03-con-auth', $ys_cs_author, $ys_cs_adm );
	$ys_cs_a_auth2 = $ys_cs_mkagent( 'ysmcp03-con-auth2', $ys_cs_author, $ys_cs_adm );
	$ys_cs_a_mgr   = $ys_cs_mkagent( 'ysmcp03-con-mgr', $ys_cs_manager, $ys_cs_adm );

	/* ───── [1] 存取等級 ───── */
	$ys_cs_check( '[1] ys_mcp_settings 的預設值有 console_access（兩級都空）', array_key_exists( 'console_access', YSSettings::DEFAULTS ) && YSConsoleAccess::DEFAULT_CONFIG === YSConsoleAccess::config() );
	$ys_cs_check( '[1] 預設：管理員＝管理級，編輯沒有權限', YSConsoleAccess::MANAGE === YSConsoleAccess::level( $ys_cs_adm ) && '' === YSConsoleAccess::level( $ys_cs_viewer ) && '' === YSConsoleAccess::level( $ys_cs_none ) && '' === YSConsoleAccess::level( 0 ) );
	wp_set_current_user( $ys_cs_adm );
	$ys_cs_a1 = current_user_can( YSConsoleAccess::CAP_VIEW ) && current_user_can( YSConsoleAccess::CAP_MANAGE );
	wp_set_current_user( $ys_cs_none );
	$ys_cs_a2 = ! current_user_can( YSConsoleAccess::CAP_VIEW ) && ! current_user_can( YSConsoleAccess::CAP_MANAGE );
	$ys_cs_check( '[1] 動態能力：管理員兩個都有、沒被指定的編輯都沒有', $ys_cs_a1 && $ys_cs_a2 );

	YSConsoleAccess::save(
		[
			'view'   => [ 'roles' => [ 'contributor' ], 'users' => [ $ys_cs_viewer ] ],
			'manage' => [ 'roles' => [], 'users' => [ $ys_cs_manager ] ],
		]
	);
	$ys_cs_check(
		'[1] 指定使用者（檢視／管理）與指定角色（投稿者＝檢視）',
		YSConsoleAccess::VIEW === YSConsoleAccess::level( $ys_cs_viewer )
			&& YSConsoleAccess::MANAGE === YSConsoleAccess::level( $ys_cs_manager )
			&& YSConsoleAccess::VIEW === YSConsoleAccess::level( $ys_cs_contrib )
			&& '' === YSConsoleAccess::level( $ys_cs_none )
			&& '' === YSConsoleAccess::level( $ys_cs_author ),
		YSConsoleAccess::level( $ys_cs_viewer ) . '/' . YSConsoleAccess::level( $ys_cs_manager ) . '/' . YSConsoleAccess::level( $ys_cs_contrib )
	);
	$ys_cs_check(
		'[1] user_can：檢視級只有 view、管理級兩個都有',
		user_can( $ys_cs_viewer, YSConsoleAccess::CAP_VIEW ) && ! user_can( $ys_cs_viewer, YSConsoleAccess::CAP_MANAGE )
			&& user_can( $ys_cs_manager, YSConsoleAccess::CAP_VIEW ) && user_can( $ys_cs_manager, YSConsoleAccess::CAP_MANAGE )
			&& user_can( $ys_cs_contrib, YSConsoleAccess::CAP_VIEW ) && ! user_can( $ys_cs_none, YSConsoleAccess::CAP_VIEW )
	);
	$ys_cs_norm = YSConsoleAccess::normalize(
		[
			'view'   => [ 'roles' => [ 'editor', 'Bad Role!', 'author' ], 'users' => [ 5, -1, 0, 'x', 7, 5 ] ],
			'manage' => [ 'roles' => [ 'editor' ], 'users' => [ 7 ] ],
			'evil'   => [ 'roles' => [ 'administrator' ] ],
		]
	);
	$ys_cs_check(
		'[1] 清理：壞角色名、非正整數丟掉、去重、兩級都有的只留管理、多的鍵丟掉',
		[ 'view', 'manage' ] === array_keys( $ys_cs_norm ) && [ 'author' ] === $ys_cs_norm['view']['roles'] && [ 5 ] === $ys_cs_norm['view']['users']
			&& [ 'editor' ] === $ys_cs_norm['manage']['roles'] && [ 7 ] === $ys_cs_norm['manage']['users'],
		wp_json_encode( $ys_cs_norm )
	);
	$ys_cs_tmp = $ys_cs_mkuser( 'ysmcp03-con-tmp', 'subscriber' );
	YSConsoleAccess::save(
		[
			'view'   => [ 'roles' => [ 'contributor', 'ysmcp03-no-such-role' ], 'users' => [ $ys_cs_viewer, $ys_cs_tmp, 999999999 ] ],
			'manage' => [ 'roles' => [], 'users' => [ $ys_cs_manager ] ],
		]
	);
	$ys_cs_cfg = YSConsoleAccess::config();
	$ys_cs_check( '[1] 儲存：不存在的角色、不存在的使用者不存', [ 'contributor' ] === $ys_cs_cfg['view']['roles'] && in_array( $ys_cs_tmp, $ys_cs_cfg['view']['users'], true ) && ! in_array( 999999999, $ys_cs_cfg['view']['users'], true ), wp_json_encode( $ys_cs_cfg ) );
	wp_delete_user( $ys_cs_tmp );
	YSConsoleAccess::flush();
	$ys_cs_check( '[1] 帳號被刪時從主控台存取設定拿掉', ! in_array( $ys_cs_tmp, YSConsoleAccess::config()['view']['users'], true ) );
	$ys_cs_src = YSConsoleAccess::sources( $ys_cs_contrib );
	$ys_cs_check( '[1] 來源說明：角色指定寫得出是哪個角色', [] !== $ys_cs_src && false !== strpos( implode( ' ', $ys_cs_src ), '角色' ), implode( '｜', $ys_cs_src ) );

	/* ───── [2] 設定只有管理員能改 ───── */
	$ys_cs_opts_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ); // phpcs:ignore WordPress.DB
	$ys_cs_opt_like    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%console%'" ); // phpcs:ignore WordPress.DB
	$ys_cs_body        = [
		'view_roles'   => [ 'contributor' ],
		'view_users'   => [ (string) $ys_cs_viewer ],
		'manage_roles' => [],
		'manage_users' => [ (string) $ys_cs_manager, (string) $ys_cs_none ],
	];
	$ys_cs_r = $ys_cs_ajax( YSConsoleAjax::class, 'access_save', $ys_cs_body, $ys_cs_manager, YSAdminMenu::NONCE_ACTION );
	$ys_cs_check( '[2] 主控台管理級（非管理員）不能改設定', false === $ys_cs_r['success'] && ! in_array( $ys_cs_none, YSConsoleAccess::config()['manage']['users'], true ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_ajax( YSConsoleAjax::class, 'access_save', $ys_cs_body, $ys_cs_adm, YSConsolePage::NONCE_ACTION );
	$ys_cs_check( '[2] 管理員用主控台的 nonce 不能改設定（要系統設定頁的 nonce）', false === $ys_cs_r['success'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_ajax( YSConsoleAjax::class, 'access_save', $ys_cs_body, $ys_cs_adm, '' );
	$ys_cs_check( '[2] nonce 錯誤擋下', false === $ys_cs_r['success'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_ajax( YSConsoleAjax::class, 'access_save', $ys_cs_body, $ys_cs_adm, YSAdminMenu::NONCE_ACTION );
	YSConsoleAccess::flush();
	$ys_cs_cfg = YSConsoleAccess::config();
	$ys_cs_check( '[2] 管理員存檔成功、讀回一致', true === $ys_cs_r['success'] && [ 'contributor' ] === $ys_cs_cfg['view']['roles'] && [ $ys_cs_viewer ] === $ys_cs_cfg['view']['users'] && in_array( $ys_cs_none, $ys_cs_cfg['manage']['users'], true ), $ys_cs_msg( $ys_cs_r ) . ' ' . wp_json_encode( $ys_cs_cfg ) );
	$ys_cs_check( '[2] 存在 ys_mcp_settings（console_access 列）', YSSettings::has_stored( 'console_access' ) );
	$ys_cs_check(
		'[2] 沒有新增 wp_options 列',
		$ys_cs_opt_like === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%console%'" ) // phpcs:ignore WordPress.DB
			&& $ys_cs_opts_before >= (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ) - 0 // phpcs:ignore WordPress.DB
	);
	// 拿掉 none，回到：檢視＝viewer＋投稿者角色、管理＝manager。
	$ys_cs_body['manage_users'] = [ (string) $ys_cs_manager ];
	$ys_cs_ajax( YSConsoleAjax::class, 'access_save', $ys_cs_body, $ys_cs_adm, YSAdminMenu::NONCE_ACTION );
	YSConsoleAccess::flush();

	/* ───── [3] 頁面與 AJAX 關卡 ───── */
	[ $ys_cs_died, $ys_cs_html ] = $ys_cs_render( $ys_cs_none, [ 'page' => YSConsolePage::PAGE_SLUG ] );
	$ys_cs_check( '[3] 沒被指定的人開主控台被擋（wp_die）', $ys_cs_died && false === strpos( $ys_cs_html, 'ysmcp03-con-adm' ) );
	[ $ys_cs_died, $ys_cs_html ] = $ys_cs_render( $ys_cs_viewer, [ 'page' => YSConsolePage::PAGE_SLUG, 'tab' => 'connections' ] );
	$ys_cs_check( '[3] 檢視級開得了全部連線、看得到別人的連線', ! $ys_cs_died && false !== strpos( $ys_cs_html, 'ysmcp03-con-adm' ) && false !== strpos( $ys_cs_html, 'ysmcp03-con-auth' ) );
	$ys_cs_check( '[3] 檢視級的畫面沒有停用、撤銷按鈕', false === strpos( $ys_cs_html, 'ys_mcp_console_agent_status' ) && false === strpos( $ys_cs_html, 'ys_mcp_console_agent_revoke' ) );
	[ $ys_cs_died, $ys_cs_html ] = $ys_cs_render( $ys_cs_viewer, [ 'page' => YSConsolePage::PAGE_SLUG, 'tab' => 'connections', 'agent' => $ys_cs_a_auth ] );
	$ys_cs_check( '[3] 檢視級開單一連線詳情（唯讀、沒有操作按鈕）', ! $ys_cs_died && false !== strpos( $ys_cs_html, 'ysmcp03-con-auth' ) && false === strpos( $ys_cs_html, 'data-ys-mcp-action' ) );

	$ys_cs_r = $ys_cs_con( 'agent_status', [ 'agent_id' => $ys_cs_a_auth, 'status' => 'disabled' ], $ys_cs_viewer );
	$ys_cs_check( '[3] 檢視級直接呼叫停用 AJAX 被擋、狀態不變', false === $ys_cs_r['success'] && 'active' === YSAgentRepository::find( $ys_cs_a_auth )['status'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'agent_revoke', [ 'agent_id' => $ys_cs_a_auth ], $ys_cs_viewer );
	$ys_cs_check( '[3] 檢視級直接呼叫撤銷 AJAX 被擋', false === $ys_cs_r['success'] && 'active' === YSAgentRepository::find( $ys_cs_a_auth )['status'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'agent_status', [ 'agent_id' => $ys_cs_a_auth, 'status' => 'disabled' ], $ys_cs_none );
	$ys_cs_check( '[3] 沒被指定的人呼叫 AJAX 被擋', false === $ys_cs_r['success'] && 'active' === YSAgentRepository::find( $ys_cs_a_auth )['status'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'agent_status', [ 'agent_id' => $ys_cs_a_auth, 'status' => 'disabled' ], $ys_cs_manager, false );
	$ys_cs_check( '[3] 管理級 nonce 錯誤被擋', false === $ys_cs_r['success'] && 'active' === YSAgentRepository::find( $ys_cs_a_auth )['status'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'agent_status', [ 'agent_id' => 999999999, 'status' => 'disabled' ], $ys_cs_manager );
	$ys_cs_check( '[3] 目標連線不存在回錯誤', false === $ys_cs_r['success'] && false !== strpos( $ys_cs_msg( $ys_cs_r ), '找不到' ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => 999999999, 'decision' => 'reject' ], $ys_cs_manager );
	$ys_cs_check( '[3] 目標核准單不存在回錯誤', false === $ys_cs_r['success'] && false !== strpos( $ys_cs_msg( $ys_cs_r ), '找不到' ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'approval_detail', [ 'approval_id' => 999999999 ], $ys_cs_viewer );
	$ys_cs_check( '[3] 核准單內容：不存在回錯誤', false === $ys_cs_r['success'], $ys_cs_msg( $ys_cs_r ) );

	/* ───── [4] 管理級的規則 ───── */
	$ys_cs_r = $ys_cs_con( 'agent_status', [ 'agent_id' => $ys_cs_a_adm, 'status' => 'disabled' ], $ys_cs_manager );
	$ys_cs_check( '[4] 管理級（編輯）不能停用權限比自己高的帳號（管理員）的連線', false === $ys_cs_r['success'] && 'active' === YSAgentRepository::find( $ys_cs_a_adm )['status'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'agent_status', [ 'agent_id' => $ys_cs_a_auth, 'status' => 'disabled' ], $ys_cs_manager );
	$ys_cs_after = YSAgentRepository::find( $ys_cs_a_auth );
	$ys_cs_check( '[4] 管理級停用別人（作者）的連線', true === $ys_cs_r['success'] && 'disabled' === $ys_cs_after['status'] && $ys_cs_manager === (int) $ys_cs_after['disabled_by'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_row = $ys_cs_last( $ys_cs_a_auth, 'agent_disabled' );
	$ys_cs_mgr_login = 'ysmcp03-con-manager';
	$ys_cs_check( '[5] 停用寫稽核：user_id＝操作者、說明有「主控台」與操作者登入名', is_array( $ys_cs_row ) && $ys_cs_manager === (int) $ys_cs_row['user_id'] && false !== strpos( (string) $ys_cs_row['message'], '主控台' ) && false !== strpos( (string) $ys_cs_row['message'], $ys_cs_mgr_login ) && '' === (string) $ys_cs_row['input_summary'], $ys_cs_show( $ys_cs_row ) );
	$ys_cs_r = $ys_cs_con( 'agent_status', [ 'agent_id' => $ys_cs_a_auth, 'status' => 'active' ], $ys_cs_manager );
	$ys_cs_check( '[4] 管理級重新啟用自己停用的連線', true === $ys_cs_r['success'] && 'active' === YSAgentRepository::find( $ys_cs_a_auth )['status'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_row = $ys_cs_last( $ys_cs_a_auth, 'agent_enabled' );
	$ys_cs_check( '[5] 啟用寫稽核（操作者＝管理級）', is_array( $ys_cs_row ) && $ys_cs_manager === (int) $ys_cs_row['user_id'] && false !== strpos( (string) $ys_cs_row['message'], '主控台' ), $ys_cs_show( $ys_cs_row ) );
	// 管理員在系統設定停用 → 管理級不能重新啟用；管理員經主控台可以。
	$ys_cs_ajax( YSAdminAjax::class, 'agent_status', [ 'agent_id' => $ys_cs_a_auth, 'status' => 'disabled' ], $ys_cs_adm, YSAdminMenu::NONCE_ACTION );
	$ys_cs_r = $ys_cs_con( 'agent_status', [ 'agent_id' => $ys_cs_a_auth, 'status' => 'active' ], $ys_cs_manager );
	$ys_cs_check( '[4] 管理員停用的連線，管理級不能重新啟用', false === $ys_cs_r['success'] && 'disabled' === YSAgentRepository::find( $ys_cs_a_auth )['status'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'agent_status', [ 'agent_id' => $ys_cs_a_auth, 'status' => 'active' ], $ys_cs_adm );
	$ys_cs_check( '[4] 管理員經主控台重新啟用', true === $ys_cs_r['success'] && 'active' === YSAgentRepository::find( $ys_cs_a_auth )['status'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'agent_revoke', [ 'agent_id' => $ys_cs_a_auth2 ], $ys_cs_manager );
	$ys_cs_after = YSAgentRepository::find( $ys_cs_a_auth2 );
	$ys_cs_check( '[4] 管理級撤銷別人（作者）的連線', true === $ys_cs_r['success'] && 'revoked' === $ys_cs_after['status'] && null === $ys_cs_after['key_hash'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_row = $ys_cs_last( $ys_cs_a_auth2, 'agent_revoked' );
	$ys_cs_check( '[5] 撤銷寫稽核（操作者＝管理級）', is_array( $ys_cs_row ) && $ys_cs_manager === (int) $ys_cs_row['user_id'] && false !== strpos( (string) $ys_cs_row['message'], '主控台' ), $ys_cs_show( $ys_cs_row ) );
	$ys_cs_r = $ys_cs_con( 'agent_revoke', [ 'agent_id' => $ys_cs_a_adm ], $ys_cs_manager );
	$ys_cs_check( '[4] 管理級不能撤銷管理員的連線', false === $ys_cs_r['success'] && 'active' === YSAgentRepository::find( $ys_cs_a_adm )['status'], $ys_cs_msg( $ys_cs_r ) );

	// 核准單。
	$ys_cs_p1 = $ys_cs_mkapproval( $ys_cs_a_auth, $ys_cs_author, 'ys-mcp/post-update', 'write' );
	$ys_cs_p2 = $ys_cs_mkapproval( $ys_cs_a_auth, $ys_cs_author, 'ys-mcp/option-update', 'destructive' );
	$ys_cs_p3 = $ys_cs_mkapproval( $ys_cs_a_adm, $ys_cs_adm, 'ys-mcp/post-update', 'write' );
	$ys_cs_p4 = $ys_cs_mkapproval( $ys_cs_a_mgr, $ys_cs_manager, 'ys-mcp/post-update', 'write' );
	$ys_cs_p5 = $ys_cs_mkapproval( $ys_cs_a_auth, $ys_cs_author, 'ys-mcp/post-delete', 'destructive' );
	$ys_cs_st = static fn( int $id ): string => (string) ( YSApprovalRepository::find( $id )['status'] ?? '' );

	// 0.4.0-beta.1 安全審：核准規則優先。作者角色是「只有管理員能核准」（預設）時，主控台管理者不能代替管理員核准。
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p1, 'decision' => 'approve' ], $ys_cs_manager );
	$ys_cs_check( '[4] 綁定帳號（作者）的角色是「只有管理員能核准」：管理級不能核准他的單', false === $ys_cs_r['success'] && 'pending' === $ys_cs_st( $ys_cs_p1 ), $ys_cs_msg( $ys_cs_r ) );
	// 作者角色改成「可以核准自己的單」後，管理級（涵蓋作者）才能核准。測完把規則改回預設，後面的案例照預設。
	YSApprovalRules::save( array_merge( YSApprovalRules::DEFAULT_RULES, [ 'author' => YSApprovalRules::SELF ] ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p1, 'decision' => 'approve' ], $ys_cs_manager );
	YSApprovalRules::save( YSApprovalRules::DEFAULT_RULES );
	$ys_cs_check( '[4] 作者角色可以自己核准時，管理級核准別人（作者）的一般核准單', true === $ys_cs_r['success'] && 'approved' === $ys_cs_st( $ys_cs_p1 ) && $ys_cs_manager === (int) YSApprovalRepository::find( $ys_cs_p1 )['decided_by'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_row = $ys_cs_last( $ys_cs_a_auth, 'agent_approval_approved' );
	$ys_cs_check( '[5] 核准寫稽核（操作者、核准單號）', is_array( $ys_cs_row ) && $ys_cs_manager === (int) $ys_cs_row['user_id'] && $ys_cs_p1 === (int) $ys_cs_row['approval_id'] && false !== strpos( (string) $ys_cs_row['message'], '主控台' ), $ys_cs_show( $ys_cs_row ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p2, 'decision' => 'approve' ], $ys_cs_manager );
	$ys_cs_check( '[4] 「永遠要核准」的工具，管理級不能核准', false === $ys_cs_r['success'] && 'pending' === $ys_cs_st( $ys_cs_p2 ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_check( '[4] 規則層：check_approve 對永遠要核准回錯誤', is_wp_error( YSConsoleAccess::check_approve( $ys_cs_manager, [ 'user_id' => $ys_cs_author, 'ability' => 'ys-mcp/option-update' ] ) ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p2, 'decision' => 'approve' ], $ys_cs_adm );
	$ys_cs_check( '[4] 「永遠要核准」的工具，管理員經主控台可以核准', true === $ys_cs_r['success'] && 'approved' === $ys_cs_st( $ys_cs_p2 ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p3, 'decision' => 'approve' ], $ys_cs_manager );
	$ys_cs_check( '[4] 管理級不能核准權限比自己高的帳號（管理員）的單', false === $ys_cs_r['success'] && 'pending' === $ys_cs_st( $ys_cs_p3 ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p3, 'decision' => 'reject' ], $ys_cs_manager );
	$ys_cs_check( '[4] 管理級也不能拒絕管理員的單', false === $ys_cs_r['success'] && 'pending' === $ys_cs_st( $ys_cs_p3 ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p4, 'decision' => 'approve' ], $ys_cs_manager );
	$ys_cs_check( '[4] 自己的單照核准規則（編輯＝只有管理員能核准）：不能自己核准', false === $ys_cs_r['success'] && 'pending' === $ys_cs_st( $ys_cs_p4 ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p4, 'decision' => 'reject', 'note' => 'ysmcp03 自己拒絕' ], $ys_cs_manager );
	$ys_cs_check( '[4] 自己的單可以拒絕', true === $ys_cs_r['success'] && 'rejected' === $ys_cs_st( $ys_cs_p4 ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p5, 'decision' => 'approve' ], $ys_cs_viewer );
	$ys_cs_check( '[3] 檢視級直接呼叫核准 AJAX 被擋', false === $ys_cs_r['success'] && 'pending' === $ys_cs_st( $ys_cs_p5 ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'approval_decide', [ 'approval_id' => $ys_cs_p5, 'decision' => 'reject', 'note' => 'ysmcp03' ], $ys_cs_manager );
	$ys_cs_check( '[4] 管理級拒絕別人的單', true === $ys_cs_r['success'] && 'rejected' === $ys_cs_st( $ys_cs_p5 ), $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_row = $ys_cs_last( $ys_cs_a_auth, 'agent_approval_rejected' );
	$ys_cs_check( '[5] 拒絕寫稽核（操作者、核准單號）', is_array( $ys_cs_row ) && $ys_cs_manager === (int) $ys_cs_row['user_id'] && $ys_cs_p5 === (int) $ys_cs_row['approval_id'], $ys_cs_show( $ys_cs_row ) );

	$ys_cs_actions = array_keys( YSConsoleAjax::ACTIONS );
	$ys_cs_bad     = array_filter( $ys_cs_actions, static fn( string $a ): bool => (bool) preg_match( '/delete|rotate|grant|route|update|create|oauth/', $a ) );
	$ys_cs_check( '[4] 主控台沒有刪除、重新產生金鑰、改授權的動作', [] === $ys_cs_bad, implode( ',', $ys_cs_bad ) );
	$ys_cs_r = $ys_cs_ajax( YSAdminAjax::class, 'agent_delete', [ 'agent_id' => $ys_cs_a_auth2 ], $ys_cs_manager, YSAdminMenu::NONCE_ACTION );
	$ys_cs_r2 = $ys_cs_ajax( YSAdminAjax::class, 'agent_rotate', [ 'agent_id' => $ys_cs_a_auth ], $ys_cs_manager, YSAdminMenu::NONCE_ACTION );
	$ys_cs_r3 = $ys_cs_ajax( YSAdminAjax::class, 'grants_save', [ 'agent_id' => $ys_cs_a_auth, 'grants' => [ 'ys-mcp/site-overview' => '1' ] ], $ys_cs_manager, YSAdminMenu::NONCE_ACTION );
	$ys_cs_check( '[4] 管理級呼叫系統設定的刪除／重新產生金鑰／改授權都被擋（只有 manage_options）', false === $ys_cs_r['success'] && false === $ys_cs_r2['success'] && false === $ys_cs_r3['success'] && null !== YSAgentRepository::find( $ys_cs_a_auth2 ) && empty( $ys_cs_r2['data']['key'] ) );

	/* ───── [3] 核准單內容 ───── */
	$ys_cs_r = $ys_cs_con( 'approval_detail', [ 'approval_id' => $ys_cs_p3 ], $ys_cs_viewer );
	$ys_cs_check( '[3] 檢視級看不到權限比自己高的帳號的核准單內容', false === $ys_cs_r['success'], $ys_cs_msg( $ys_cs_r ) );
	$ys_cs_r = $ys_cs_con( 'approval_detail', [ 'approval_id' => $ys_cs_p1 ], $ys_cs_viewer );
	$ys_cs_check( '[3] 檢視級看得到作者的核准單內容', true === $ys_cs_r['success'] && false !== strpos( (string) ( $ys_cs_r['data']['html'] ?? '' ), 'ysmcp03-con-approval' ) );
	$ys_cs_r = $ys_cs_con( 'approval_detail', [ 'approval_id' => $ys_cs_p1 ], $ys_cs_none );
	$ys_cs_check( '[3] 沒被指定的人看不到核准單內容', false === $ys_cs_r['success'] );

	/* ───── [6] 不外洩 ───── */
	YSAuditRepository::record( [ 'agent_id' => $ys_cs_a_adm, 'user_id' => $ys_cs_adm, 'ability' => 'ys-mcp/post-update', 'result' => 'success', 'input' => [ 'title' => 'YSMCP03-MARK-ADM', 'password' => 'YSMCP03PW-hidden' ] ] );
	YSAuditRepository::record( [ 'agent_id' => $ys_cs_a_auth, 'user_id' => $ys_cs_author, 'ability' => 'ys-mcp/post-update', 'result' => 'denied', 'error_code' => 'ysmcp03_test', 'input' => [ 'title' => 'YSMCP03-MARK-AUTH' ] ] );
	YSAuditRepository::record( [ 'agent_id' => $ys_cs_a_auth, 'user_id' => $ys_cs_author, 'ability' => '=ysmcp03-formula', 'result' => 'error', 'message' => 'ysmcp03 公式測試', 'input' => [ 'x' => 1 ] ] );

	$ys_cs_secret_rows = [];
	foreach ( $ys_cs_agents as $ys_cs_id ) {
		$ys_cs_a = YSAgentRepository::find( $ys_cs_id );
		if ( $ys_cs_a ) {
			$ys_cs_secret_rows[] = (string) $ys_cs_a['key_prefix'];
			if ( null !== $ys_cs_a['key_hash'] ) {
				$ys_cs_secret_rows[] = (string) $ys_cs_a['key_hash'];
			}
		}
	}
	$ys_cs_needles = array_values( array_filter( array_merge( $ys_cs_secrets, $ys_cs_secret_rows ), static fn( string $s ): bool => strlen( $s ) >= 8 ) );
	$ys_cs_leaks   = [];
	$ys_cs_pages   = [
		[ 'tab' => 'overview' ],
		[ 'tab' => 'connections' ],
		[ 'tab' => 'connections', 'agent' => $ys_cs_a_auth ],
		[ 'tab' => 'connections', 'agent' => $ys_cs_a_adm ],
		[ 'tab' => 'accounts' ],
		[ 'tab' => 'logs' ],
		[ 'tab' => 'approvals', 'status' => 'all' ],
	];
	$ys_cs_html_adm = '';
	$ys_cs_html_vw  = '';
	foreach ( [ $ys_cs_adm, $ys_cs_viewer, $ys_cs_manager ] as $ys_cs_as ) {
		foreach ( $ys_cs_pages as $ys_cs_get ) {
			[ $ys_cs_died, $ys_cs_html ] = $ys_cs_render( $ys_cs_as, [ 'page' => YSConsolePage::PAGE_SLUG ] + $ys_cs_get );
			if ( $ys_cs_died || '' === $ys_cs_html ) {
				$ys_cs_leaks[] = 'u' . $ys_cs_as . ' ' . $ys_cs_get['tab'] . ' 沒畫出來';
			}
			foreach ( $ys_cs_needles as $ys_cs_n ) {
				if ( false !== strpos( $ys_cs_html, $ys_cs_n ) ) {
					$ys_cs_leaks[] = 'u' . $ys_cs_as . ' ' . $ys_cs_get['tab'] . ' 有金鑰／雜湊／前綴';
				}
			}
			if ( false !== strpos( $ys_cs_html, 'YSMCP03PW-hidden' ) ) {
				$ys_cs_leaks[] = 'u' . $ys_cs_as . ' ' . $ys_cs_get['tab'] . ' 有沒遮蔽的密碼';
			}
			if ( $ys_cs_as === $ys_cs_adm ) {
				$ys_cs_html_adm .= $ys_cs_html;
			} elseif ( $ys_cs_as === $ys_cs_viewer ) {
				$ys_cs_html_vw .= $ys_cs_html;
			}
		}
	}
	$ys_cs_check( '[6] 三種身分 × 七個畫面：都畫得出來，沒有金鑰、金鑰雜湊、金鑰前綴、沒遮蔽的密碼', [] === $ys_cs_leaks, implode( '；', array_slice( array_unique( $ys_cs_leaks ), 0, 6 ) ) );
	$ys_cs_check( '[6] 管理員看得到參數（遮蔽後）；檢視級看不到管理員的參數、看得到作者的參數', false !== strpos( $ys_cs_html_adm, 'YSMCP03-MARK-ADM' ) && false === strpos( $ys_cs_html_vw, 'YSMCP03-MARK-ADM' ) && false !== strpos( $ys_cs_html_vw, 'YSMCP03-MARK-AUTH' ) );
	$ys_cs_check( '[6] 畫面有 IP 與綁定帳號（設定頁告知的內容）', false !== strpos( $ys_cs_html_vw, '203.0.113.7' ) && false !== strpos( $ys_cs_html_vw, 'ysmcp03-con-author' ) );
	$ys_cs_data_leak = [];
	foreach ( [ 'overview', 'connections', 'accounts' ] as $ys_cs_tab ) {
		if ( $ys_cs_has_key( YSConsolePage::data_for( $ys_cs_tab, $ys_cs_adm, [] ), [ 'key_hash', 'key_prefix', 'family_id', 'token_hash', 'refresh_hash' ] ) ) {
			$ys_cs_data_leak[] = $ys_cs_tab;
		}
	}
	if ( $ys_cs_has_key( YSConsolePage::data_for( 'connections', $ys_cs_adm, [ 'agent' => $ys_cs_a_auth ] ), [ 'key_hash', 'key_prefix', 'family_id', 'token_hash', 'refresh_hash' ] ) ) {
		$ys_cs_data_leak[] = 'agent';
	}
	$ys_cs_check( '[6] 給模板的資料陣列沒有 key_hash／key_prefix／family_id／權杖雜湊', [] === $ys_cs_data_leak, implode( ',', $ys_cs_data_leak ) );

	/* ───── [7] CSV ───── */
	$ys_cs_csv_adm = YSConsolePage::csv( [ 'agent_id' => $ys_cs_a_auth ], $ys_cs_adm );
	$ys_cs_csv_all = YSConsolePage::csv( [], $ys_cs_adm );
	$ys_cs_lines   = preg_split( '/\r\n/', $ys_cs_csv_adm );
	$ys_cs_check( '[7] CSV：UTF-8 BOM、表頭只有畫面欄位', 0 === strpos( $ys_cs_csv_adm, "\xEF\xBB\xBF" ) && false !== strpos( (string) $ys_cs_lines[0], '時間' ) && false !== strpos( (string) $ys_cs_lines[0], '工具' ) && false === strpos( (string) $ys_cs_lines[0], '參數' ) && false === strpos( (string) $ys_cs_lines[0], 'input' ), (string) $ys_cs_lines[0] );
	$ys_cs_check( '[7] CSV：沒有參數內容、沒有金鑰', false === strpos( $ys_cs_csv_all, 'YSMCP03-MARK' ) && false === strpos( $ys_cs_csv_all, 'YSMCP03PW' ) && [] === array_filter( $ys_cs_needles, static fn( string $n ): bool => false !== strpos( $ys_cs_csv_all, $n ) ) );
	$ys_cs_other = [];
	foreach ( array_slice( $ys_cs_lines, 1 ) as $ys_cs_line ) {
		if ( '' === $ys_cs_line ) {
			continue;
		}
		$ys_cs_cells = str_getcsv( $ys_cs_line, ',', '"', '' );
		if ( 11 !== count( $ys_cs_cells ) || (string) $ys_cs_a_auth !== (string) $ys_cs_cells[3] ) {
			$ys_cs_other[] = mb_substr( $ys_cs_line, 0, 80 );
		}
	}
	$ys_cs_check( '[7] CSV：篩選有效（每列都是這個連線、11 欄）、公式字元前面加單引號', count( $ys_cs_lines ) > 3 && [] === $ys_cs_other && false !== strpos( $ys_cs_csv_adm, "'=ysmcp03-formula" ), implode( '｜', array_slice( $ys_cs_other, 0, 3 ) ) );
	$ys_cs_check( '[7] CSV：沒有主控台權限的人匯出是空的', '' === YSConsolePage::csv( [], $ys_cs_none ) );

	/* ───── [8] 選單 ───── */
	$ys_cs_menu_has = static function ( int $as ): bool {
		global $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages;
		$menu              = [];
		$submenu           = [];
		$admin_page_hooks  = [];
		$_registered_pages = [];
		$_parent_pages     = [];
		wp_set_current_user( $as );
		YSConsolePage::register_menu();
		foreach ( (array) $menu as $item ) {
			if ( YSConsolePage::PAGE_SLUG === ( $item[2] ?? '' ) ) {
				return true;
			}
		}
		foreach ( (array) $submenu as $items ) {
			foreach ( (array) $items as $item ) {
				if ( YSConsolePage::PAGE_SLUG === ( $item[2] ?? '' ) ) {
					return true;
				}
			}
		}
		return false;
	};
	$ys_cs_check( '[8] 選單：管理員、檢視級看得到「MCP 主控台」，沒被指定的看不到', $ys_cs_menu_has( $ys_cs_adm ) && $ys_cs_menu_has( $ys_cs_viewer ) && ! $ys_cs_menu_has( $ys_cs_none ) );
	$ys_cs_check( '[8] 系統設定有「主控台存取」分頁與模板', isset( YSAdminMenu::TABS['console-access'] ) && is_readable( YS_MCP_PLUGIN_DIR . 'templates/admin/console-access.php' ) );
} finally {
	$_POST    = [];
	$_REQUEST = [];
	$_GET     = [];
	wp_set_current_user( $ys_cs_prev );
	[ $menu, $submenu, $admin_page_hooks, $_registered_pages, $_parent_pages ] = $ys_cs_menu_bak;
	// 代理：名稱 ysmcp03-con- 開頭的才清。
	$ys_cs_mine = array_values( array_unique( array_filter( array_map( 'intval', $ys_cs_agents ) ) ) );
	foreach ( YSAgentRepository::all() as $ys_cs_row ) {
		if ( 0 === strpos( (string) $ys_cs_row['name'], 'ysmcp03-con-' ) ) {
			$ys_cs_mine[] = (int) $ys_cs_row['id'];
		}
	}
	foreach ( array_unique( $ys_cs_mine ) as $ys_cs_id ) {
		$ys_cs_row = YSAgentRepository::find( $ys_cs_id );
		if ( $ys_cs_row && 0 !== strpos( (string) $ys_cs_row['name'], 'ysmcp03-con-' ) ) {
			continue; // 不是這支測試的代理
		}
		if ( $ys_cs_row ) {
			YSAgentRepository::revoke( $ys_cs_id );
			YSAgentRepository::delete( $ys_cs_id );
		}
		YSTokenRepository::delete_for_agent( $ys_cs_id );
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $ys_cs_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $ys_cs_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	foreach ( array_unique( $ys_cs_users ) as $ys_cs_uid ) {
		$ys_cs_u = get_userdata( $ys_cs_uid );
		if ( $ys_cs_u && 0 === strpos( (string) $ys_cs_u->user_login, 'ysmcp03-con-' ) ) {
			wp_delete_user( $ys_cs_uid );
		}
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'user_id' => $ys_cs_uid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	foreach ( $ys_cs_backup as $ys_cs_k => $ys_cs_row ) {
		$wpdb->delete( $ys_cs_settings, [ 'setting_key' => $ys_cs_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		if ( is_array( $ys_cs_row ) ) {
			$wpdb->insert( $ys_cs_settings, $ys_cs_row ); // phpcs:ignore WordPress.DB
		}
	}
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
	if ( class_exists( YSConsoleAccess::class ) ) {
		YSConsoleAccess::flush();
	}
	$ys_cs_secrets = [];
}

echo "\n{$ys_cs_pass} passed, {$ys_cs_fail} failed\n";
exit( $ys_cs_fail > 0 ? 1 : 0 );
