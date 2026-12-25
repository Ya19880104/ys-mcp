<?php
/**
 * YS MCP 自我測試：專用帳號（AI 助理）登入防護（0.2.0-beta.2 強化）
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-assistant.php
 *
 * 驗的是「繞過 authenticate 的登入」也進不來：一次性登入連結、SSO 這類外掛直接發登入 cookie 或直接認人時，
 * - determine_current_user：專用帳號的身分一律不成立（cookie、應用程式密碼、其他外掛認出來的都一樣）；
 * - init：非 MCP 端點的請求立即登出（銷毀工作階段、清 cookie）並回 403；MCP 端點只丟掉 cookie 身分，金鑰／OAuth 照常驗；
 * - send_auth_cookies：不發登入 cookie，剛建的工作階段銷毀；
 * - wp_login：登入流程走到這裡也立即登出並回 403；
 * - xmlrpc_call：XML-RPC 登入後的呼叫拒絕；
 * - 應用程式密碼不提供、不能重設密碼（既有，再驗一次）。
 *
 * 自己建立、自己清理（finally）：
 * - 使用者 ysmcpe2e-st-adm（管理員）、ysmcpe2e-st-ed（編輯）、精靈建立的 ysmcpe2e-st-bot；
 * - 名稱 ysmcpe2e-st- 開頭的代理（連同授權、核准單、這些代理的稽核列）；
 * - 設定表 access_policy、approval_rules、quick_create_enabled、policy_version 先備份原始列，結束時逐列還原；
 * - $_SERVER['REQUEST_URI']、$_GET['rest_route'] 先備份、結束還原；測試用的 wp_die 攔截 filter 結束時拿掉。
 * 每項印 PASS／FAIL；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSAssistantAccount;
use YangSheep\MCP\Agents\YSQuickCreate;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSAccessPolicy;

require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . WPINC . '/class-IXR.php';

$ys_mcp_fail = 0;
$ys_mcp_pass = 0;
$ys_mcp_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$ys_mcp_fail, &$ys_mcp_pass ): void {
	if ( $ok ) {
		++$ys_mcp_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_mcp_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? "  ({$extra})" : '' ) . "\n";
	}
};

foreach ( [ 'strip_identity', 'enforce_session_block', 'refuse_auth_cookies', 'on_wp_login', 'block_xmlrpc_call', 'blocked_user', 'create_loopback_session', 'mark_loopback_session' ] as $ys_mcp_m ) {
	if ( ! method_exists( YSAssistantAccount::class, $ys_mcp_m ) ) {
		echo "FAIL  YSAssistantAccount::{$ys_mcp_m}() 不存在\n";
		echo "\n0 passed, 1 failed\n";
		exit( 1 );
	}
}

global $wpdb;
$ys_mcp_settings_table = YSTableMaker::table( 'settings' );
$ys_mcp_keys           = [ 'access_policy', 'approval_rules', 'quick_create_enabled', 'policy_version' ];
$ys_mcp_backup         = [];
foreach ( $ys_mcp_keys as $ys_mcp_k ) {
	$ys_mcp_backup[ $ys_mcp_k ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ys_mcp_settings_table} WHERE setting_key = %s", $ys_mcp_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
$ys_mcp_role_existed = null !== get_role( YSAssistantAccount::ROLE );
$ys_mcp_users        = [];
$ys_mcp_agents       = [];
$ys_mcp_prev         = get_current_user_id();
$ys_mcp_uri_backup   = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
$ys_mcp_route_backup = $_GET['rest_route'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput

// 攔下 wp_die：丟例外，訊息帶 HTTP 狀態，測試接住後檢查（不讓 eval-file 真的結束）。
$ys_mcp_die = static function () {
	return static function ( $message, $title = '', $args = [] ) {
		unset( $message, $title );
		$status = is_array( $args ) && isset( $args['response'] ) ? (string) $args['response'] : '';
		throw new \RuntimeException( 'ys-mcp-die:' . $status );
	};
};
$ys_mcp_die_filters = [ 'wp_die_handler', 'wp_die_ajax_handler', 'wp_die_json_handler', 'wp_die_jsonp_handler', 'wp_die_xmlrpc_handler', 'wp_die_xml_handler' ];
foreach ( $ys_mcp_die_filters as $ys_mcp_f ) {
	add_filter( $ys_mcp_f, $ys_mcp_die, PHP_INT_MAX );
}
$ys_mcp_try = static function ( callable $fn ): string {
	try {
		$fn();
	} catch ( \RuntimeException $e ) {
		return $e->getMessage();
	}
	return '';
};
$ys_mcp_sessions = static function ( int $user_id ): int {
	return count( \WP_Session_Tokens::get_instance( $user_id )->get_all() );
};
$ys_mcp_new_session = static function ( int $user_id ): string {
	return (string) \WP_Session_Tokens::get_instance( $user_id )->create( time() + 600 );
};
$ys_mcp_set_uri = static function ( string $uri ): void {
	$_SERVER['REQUEST_URI'] = $uri;
	unset( $_GET['rest_route'] );
};

$ys_mcp_mkuser = static function ( string $login, string $role ) use ( &$ys_mcp_users ): int {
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
	$ys_mcp_users[] = (int) $id;
	return (int) $id;
};

try {
	// ── 0. hook 掛在主檔（Tier 1），優先序對 ─────────────────
	$ys_mcp_cls = YSAssistantAccount::class;
	$ys_mcp_check( 'determine_current_user 掛最後（PHP_INT_MAX）', PHP_INT_MAX === has_filter( 'determine_current_user', [ $ys_mcp_cls, 'strip_identity' ] ) );
	$ys_mcp_check( 'init 優先序 0 執行登出與拒絕', 0 === has_action( 'init', [ $ys_mcp_cls, 'enforce_session_block' ] ) );
	$ys_mcp_check( 'send_auth_cookies 掛最後（PHP_INT_MAX）', PHP_INT_MAX === has_filter( 'send_auth_cookies', [ $ys_mcp_cls, 'refuse_auth_cookies' ] ) );
	$ys_mcp_check( 'wp_login 優先序 0', 0 === has_action( 'wp_login', [ $ys_mcp_cls, 'on_wp_login' ] ) );
	$ys_mcp_check( 'xmlrpc_call 優先序 0', 0 === has_action( 'xmlrpc_call', [ $ys_mcp_cls, 'block_xmlrpc_call' ] ) );
	$ys_mcp_check( 'attach_session_information 加迴路標記', false !== has_filter( 'attach_session_information', [ $ys_mcp_cls, 'mark_loopback_session' ] ) );
	$ys_mcp_check( 'authenticate 擋登入仍在（100）', 100 === has_filter( 'authenticate', [ $ys_mcp_cls, 'block_login' ] ) );
	$ys_mcp_check( '應用程式密碼 filter 仍在', false !== has_filter( 'wp_is_application_passwords_available_for_user', [ $ys_mcp_cls, 'app_passwords' ] ) );
	$ys_mcp_check( '重設密碼 filter 仍在', false !== has_filter( 'allow_password_reset', [ $ys_mcp_cls, 'allow_password_reset' ] ) );

	// ── 1. 準備：管理員、編輯、精靈建立的專用帳號 ─────────────
	$ys_mcp_adm = $ys_mcp_mkuser( 'ysmcpe2e-st-adm', 'administrator' );
	$ys_mcp_ed  = $ys_mcp_mkuser( 'ysmcpe2e-st-ed', 'editor' );
	$ys_mcp_bot_login = 'ysmcpe2e-st-bot';
	$ys_mcp_old_bot   = get_user_by( 'login', $ys_mcp_bot_login );
	if ( $ys_mcp_old_bot ) {
		wp_delete_user( (int) $ys_mcp_old_bot->ID );
	}
	wp_set_current_user( $ys_mcp_adm );
	YSSettings::set( 'quick_create_enabled', 1 );
	$ys_mcp_w = YSQuickCreate::wizard(
		$ys_mcp_adm,
		[
			'login'        => $ys_mcp_bot_login,
			'display_name' => 'E2E 機器人',
			'agent_name'   => 'ysmcpe2e-st-bot-agent',
		],
		[ 'presets' => [ 'content' ], 'tools' => [] ]
	);
	if ( ! is_array( $ys_mcp_w ) ) {
		$ys_mcp_check( '精靈建立專用帳號', false, is_wp_error( $ys_mcp_w ) ? $ys_mcp_w->get_error_message() : '' );
		throw new \LogicException( 'wizard failed' );
	}
	$ys_mcp_bot       = (int) $ys_mcp_w['user_id'];
	$ys_mcp_users[]   = $ys_mcp_bot;
	$ys_mcp_agents[]  = (int) $ys_mcp_w['agent_id'];
	$ys_mcp_bot_key   = (string) $ys_mcp_w['key'];
	$ys_mcp_bot_user  = get_userdata( $ys_mcp_bot );
	$ys_mcp_ed_user   = get_userdata( $ys_mcp_ed );
	$ys_mcp_check( '精靈建立專用帳號', YSAssistantAccount::is_assistant( $ys_mcp_bot ) );
	$ys_mcp_check( '專用帳號本身帶 read（不只靠角色）', ! empty( $ys_mcp_bot_user->caps['read'] ) );

	// 角色被其他外掛暫時移除時（YS CART 每次請求重建角色的競態），set_caps 不能順手把角色從帳號拿掉。
	$ys_mcp_caps_before = array_keys( array_filter( (array) $ys_mcp_bot_user->caps ) );
	remove_role( YSAssistantAccount::ROLE );
	YSAssistantAccount::set_caps( $ys_mcp_bot, array_values( array_diff( $ys_mcp_caps_before, [ 'read', YSAssistantAccount::ROLE ] ) ) );
	clean_user_cache( $ys_mcp_bot );
	$ys_mcp_gone = get_userdata( $ys_mcp_bot );
	$ys_mcp_check( '角色暫時不存在時：帳號仍可 read', $ys_mcp_gone && $ys_mcp_gone->has_cap( 'read' ) );
	YSAssistantAccount::ensure_role();
	clean_user_cache( $ys_mcp_bot );
	$ys_mcp_back = get_userdata( $ys_mcp_bot );
	$ys_mcp_check( '角色重建後：帳號仍掛著 ys_mcp_assistant 角色', $ys_mcp_back && in_array( YSAssistantAccount::ROLE, (array) $ys_mcp_back->roles, true ) );
	$ys_mcp_bot_user = $ys_mcp_back;
	wp_set_current_user( 0 );

	// ── 1b. 社群登入走 authenticate（第一個參數是帳號物件、密碼是空字串） ─────────
	$ys_mcp_r = apply_filters( 'authenticate', $ys_mcp_bot_user, $ys_mcp_bot_user->user_login, '' );
	$ys_mcp_check( '社群登入（沒有密碼）：專用帳號一樣擋', is_wp_error( $ys_mcp_r ) && 'ys_mcp_assistant_login' === $ys_mcp_r->get_error_code(), is_wp_error( $ys_mcp_r ) ? $ys_mcp_r->get_error_code() : '沒有擋' );
	$ys_mcp_r = YSAssistantAccount::block_login( $ys_mcp_ed_user, $ys_mcp_ed_user->user_login, '' );
	$ys_mcp_check( '社群登入（沒有密碼）：一般帳號原樣放行', $ys_mcp_r === $ys_mcp_ed_user );

	// ── 2. determine_current_user：專用帳號身分不成立 ─────────
	// 直接呼叫本外掛的濾鏡（最後順位）：前面核心的 cookie 驗證器在沒有 cookie 時會把傳入的 ID 換成 false，
	// 整條濾鏡鏈的情況由 2b 帶 cookie 的測試涵蓋。
	$ys_mcp_check( '開始時沒有待處理的專用帳號身分', 0 === YSAssistantAccount::blocked_user() );
	$ys_mcp_check( '一般帳號（編輯）身分照常成立', $ys_mcp_ed === (int) YSAssistantAccount::strip_identity( $ys_mcp_ed ) );
	$ys_mcp_check( '一般帳號不留待處理標記', 0 === YSAssistantAccount::blocked_user() );
	$ys_mcp_check( '沒有身分（false）原樣傳下去', false === YSAssistantAccount::strip_identity( false ) );
	$ys_mcp_r = YSAssistantAccount::strip_identity( $ys_mcp_bot );
	$ys_mcp_check( '專用帳號身分一律不成立（cookie、應用程式密碼、其他外掛認出來的都一樣）', empty( $ys_mcp_r ), var_export( $ys_mcp_r, true ) );
	$ys_mcp_check( '記下要登出的專用帳號', $ys_mcp_bot === YSAssistantAccount::blocked_user() );
	$ys_mcp_check( '再判斷一般帳號不會蓋掉標記', $ys_mcp_ed === (int) YSAssistantAccount::strip_identity( $ys_mcp_ed ) && $ys_mcp_bot === YSAssistantAccount::blocked_user() );
	$ys_mcp_r = apply_filters( 'determine_current_user', $ys_mcp_bot );
	$ys_mcp_check( '整條濾鏡鏈：專用帳號身分不成立', empty( $ys_mcp_r ), var_export( $ys_mcp_r, true ) );
	// 把這節記下的標記處理掉（MCP 端點：只登出、不回 403），後面各節從乾淨狀態開始。
	$ys_mcp_set_uri( '/wp-json/ys-mcp/v1/mcp' );
	$ys_mcp_try( [ YSAssistantAccount::class, 'enforce_session_block' ] );
	$ys_mcp_check( '處理後沒有待處理的專用帳號身分', 0 === YSAssistantAccount::blocked_user() );

	// ── 2b. YS CART 後台迴路請求（工作階段帶標記）照常通過 ─────
	$ys_mcp_exp   = time() + 300;
	$ys_mcp_lb    = YSAssistantAccount::create_loopback_session( $ys_mcp_bot, $ys_mcp_exp );
	$ys_mcp_lbs   = \WP_Session_Tokens::get_instance( $ys_mcp_bot )->get( $ys_mcp_lb );
	$ys_mcp_plain = $ys_mcp_new_session( $ys_mcp_bot );
	$ys_mcp_pls   = \WP_Session_Tokens::get_instance( $ys_mcp_bot )->get( $ys_mcp_plain );
	$ys_mcp_check( '迴路工作階段帶標記', is_array( $ys_mcp_lbs ) && ! empty( $ys_mcp_lbs[ YSAssistantAccount::LOOPBACK_MARK ] ) );
	$ys_mcp_check( '一般工作階段沒有標記（客戶端改不了伺服器端的工作階段資料）', is_array( $ys_mcp_pls ) && empty( $ys_mcp_pls[ YSAssistantAccount::LOOPBACK_MARK ] ) );
	$ys_mcp_cookie_backup = $_COOKIE[ LOGGED_IN_COOKIE ] ?? null;
	$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $ys_mcp_bot, $ys_mcp_exp, 'logged_in', $ys_mcp_lb );
	$ys_mcp_check( '帶迴路工作階段 cookie：專用帳號身分成立、不留標記', $ys_mcp_bot === (int) apply_filters( 'determine_current_user', $ys_mcp_bot ) && 0 === YSAssistantAccount::blocked_user() );
	$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $ys_mcp_bot, $ys_mcp_exp, 'logged_in', $ys_mcp_plain );
	$ys_mcp_check( '帶一般工作階段 cookie（例：一次性登入連結）：身分不成立', empty( apply_filters( 'determine_current_user', $ys_mcp_bot ) ) && $ys_mcp_bot === YSAssistantAccount::blocked_user() );
	$ys_mcp_set_uri( '/wp-json/ys-mcp/v1/mcp' );
	$ys_mcp_try( [ YSAssistantAccount::class, 'enforce_session_block' ] );
	$ys_mcp_check( '登出時：這次 cookie 的工作階段銷毀、迴路工作階段保留', null === \WP_Session_Tokens::get_instance( $ys_mcp_bot )->get( $ys_mcp_plain ) && null !== \WP_Session_Tokens::get_instance( $ys_mcp_bot )->get( $ys_mcp_lb ) );
	if ( null === $ys_mcp_cookie_backup ) {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	} else {
		$_COOKIE[ LOGGED_IN_COOKIE ] = $ys_mcp_cookie_backup;
	}
	\WP_Session_Tokens::get_instance( $ys_mcp_bot )->destroy( $ys_mcp_lb );

	// 真的打一次迴路請求（另一個 PHP 行程，跑的是站上部署的程式）：YSCartAdminSession 建的工作階段能開後台；
	// 自己產生的一般工作階段 cookie（模擬一次性登入連結）回 403，而且工作階段被銷毀。
	wp_set_current_user( $ys_mcp_bot );
	$ys_mcp_session = \YangSheep\MCP\Tools\YSCart\YSCartAdminSession::open();
	if ( $ys_mcp_session instanceof \YangSheep\MCP\Tools\YSCart\YSCartAdminSession ) {
		$ys_mcp_marked = array_filter( \WP_Session_Tokens::get_instance( $ys_mcp_bot )->get_all(), static fn( $s ) => is_array( $s ) && ! empty( $s[ YSAssistantAccount::LOOPBACK_MARK ] ) );
		$ys_mcp_check( 'YSCartAdminSession 建的工作階段帶迴路標記', 1 === count( $ys_mcp_marked ) );
		$ys_mcp_lr = $ys_mcp_session->get( admin_url( 'profile.php' ) );
		$ys_mcp_check( '迴路請求：專用帳號開後台不受登入防護影響（不是 403、沒有拒絕訊息）', is_array( $ys_mcp_lr ) && 403 !== $ys_mcp_lr['code'] && $ys_mcp_lr['code'] > 0 && false === strpos( $ys_mcp_lr['body'], 'AI 助理專用帳號' ) && false === strpos( (string) $ys_mcp_lr['location'], 'wp-login' ), is_array( $ys_mcp_lr ) ? (string) $ys_mcp_lr['code'] . ' ' . $ys_mcp_lr['location'] : $ys_mcp_lr->get_error_message() );
		$ys_mcp_session->close();
		$ys_mcp_check( 'YSCartAdminSession 關閉後工作階段銷毀', [] === array_filter( \WP_Session_Tokens::get_instance( $ys_mcp_bot )->get_all(), static fn( $s ) => is_array( $s ) && ! empty( $s[ YSAssistantAccount::LOOPBACK_MARK ] ) ) );
	} else {
		$ys_mcp_check( 'YSCartAdminSession::open()', false, is_wp_error( $ys_mcp_session ) ? $ys_mcp_session->get_error_message() : '' );
	}
	wp_set_current_user( 0 );
	$ys_mcp_secure = 'https' === wp_parse_url( admin_url(), PHP_URL_SCHEME );
	$ys_mcp_tok    = $ys_mcp_new_session( $ys_mcp_bot );
	$ys_mcp_http   = wp_remote_get(
		admin_url( 'profile.php' ),
		[
			'timeout'     => 60,
			'redirection' => 0,
			'sslverify'   => (bool) apply_filters( 'ys_mcp_yscart_loopback_sslverify', true ),
			'cookies'     => [
				( $ys_mcp_secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE ) => wp_generate_auth_cookie( $ys_mcp_bot, time() + 600, $ys_mcp_secure ? 'secure_auth' : 'auth', $ys_mcp_tok ),
				LOGGED_IN_COOKIE => wp_generate_auth_cookie( $ys_mcp_bot, time() + 600, 'logged_in', $ys_mcp_tok ),
			],
		]
	);
	$ys_mcp_hc = is_wp_error( $ys_mcp_http ) ? 0 : (int) wp_remote_retrieve_response_code( $ys_mcp_http );
	wp_cache_delete( $ys_mcp_bot, 'user_meta' ); // 工作階段是另一個行程改的，清掉這邊的快取再讀。
	$ys_mcp_check( '一般工作階段 cookie 開後台：403、而且被登出（工作階段銷毀）', 403 === $ys_mcp_hc && null === \WP_Session_Tokens::get_instance( $ys_mcp_bot )->get( $ys_mcp_tok ), (string) $ys_mcp_hc );

	// ── 3. init：非 MCP 端點立即登出並 403 ───────────────────
	$ys_mcp_new_session( $ys_mcp_bot );
	$ys_mcp_new_session( $ys_mcp_bot );
	$ys_mcp_set_uri( '/wp-admin/' );
	$ys_mcp_check( '（前置）專用帳號有 2 個工作階段', 2 === $ys_mcp_sessions( $ys_mcp_bot ) );
	YSAssistantAccount::strip_identity( $ys_mcp_bot ); // 模擬這個請求認出專用帳號身分（2b 已經把上一個標記處理掉）
	$ys_mcp_out = $ys_mcp_try( [ YSAssistantAccount::class, 'enforce_session_block' ] );
	$ys_mcp_check( '後台請求：回 403', 'ys-mcp-die:403' === $ys_mcp_out, $ys_mcp_out );
	$ys_mcp_check( '後台請求：專用帳號全部工作階段銷毀（登出）', 0 === $ys_mcp_sessions( $ys_mcp_bot ) );
	$ys_mcp_check( '後台請求：目前使用者是訪客', 0 === get_current_user_id() );
	$ys_mcp_check( '處理後標記清掉', 0 === YSAssistantAccount::blocked_user() );

	foreach (
		[
			'前台'           => '/?p=1',
			'admin-ajax'     => '/wp-admin/admin-ajax.php',
			'REST（cookie）' => '/wp-json/wp/v2/users/me',
			'XML-RPC'        => '/xmlrpc.php',
			'OAuth 同意頁'   => '/wp-admin/admin-post.php?action=ys_mcp_oauth_authorize',
		] as $ys_mcp_label => $ys_mcp_uri
	) {
		$ys_mcp_new_session( $ys_mcp_bot );
		$ys_mcp_set_uri( $ys_mcp_uri );
		YSAssistantAccount::strip_identity( $ys_mcp_bot );
		$ys_mcp_out = $ys_mcp_try( [ YSAssistantAccount::class, 'enforce_session_block' ] );
		$ys_mcp_check( "{$ys_mcp_label}：登出並回 403", 'ys-mcp-die:403' === $ys_mcp_out && 0 === $ys_mcp_sessions( $ys_mcp_bot ), $ys_mcp_out );
	}
	// admin-ajax 走 wp_die 的 ajax handler，同樣 403。
	add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
	$ys_mcp_set_uri( '/wp-admin/admin-ajax.php' );
	YSAssistantAccount::strip_identity( $ys_mcp_bot );
	$ys_mcp_out = $ys_mcp_try( [ YSAssistantAccount::class, 'enforce_session_block' ] );
	remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
	$ys_mcp_check( 'admin-ajax（wp_doing_ajax）：403', 'ys-mcp-die:403' === $ys_mcp_out, $ys_mcp_out );

	// ── 4. init：MCP 端點只丟掉 cookie 身分，不擋 ─────────────
	$ys_mcp_new_session( $ys_mcp_bot );
	$ys_mcp_set_uri( '/wp-json/ys-mcp/v1/mcp' );
	YSAssistantAccount::strip_identity( $ys_mcp_bot );
	$ys_mcp_out = $ys_mcp_try( [ YSAssistantAccount::class, 'enforce_session_block' ] );
	$ys_mcp_check( 'MCP 端點：不回 403', '' === $ys_mcp_out, $ys_mcp_out );
	$ys_mcp_check( 'MCP 端點：cookie 的工作階段一樣銷毀', 0 === $ys_mcp_sessions( $ys_mcp_bot ) );
	$_SERVER['REQUEST_URI'] = '/index.php';
	$_GET['rest_route']     = '/ys-mcp/v1/mcp';
	YSAssistantAccount::strip_identity( $ys_mcp_bot );
	$ys_mcp_out = $ys_mcp_try( [ YSAssistantAccount::class, 'enforce_session_block' ] );
	$ys_mcp_check( 'MCP 端點（?rest_route=）：不回 403', '' === $ys_mcp_out, $ys_mcp_out );
	unset( $_GET['rest_route'] );

	// MCP 端點用代理金鑰照常成功（綁專用帳號）。
	$ys_mcp_req = new \WP_REST_Request( 'POST', '/ys-mcp/v1/mcp' );
	$ys_mcp_req->set_header( 'authorization', 'Bearer ' . $ys_mcp_bot_key );
	$ys_mcp_req->set_header( 'content_type', 'application/json' );
	$ys_mcp_req->set_body( (string) wp_json_encode( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list' ] ) );
	$ys_mcp_res  = rest_do_request( $ys_mcp_req );
	$ys_mcp_data = $ys_mcp_res->get_data();
	$ys_mcp_names = is_array( $ys_mcp_data ) ? array_column( (array) ( $ys_mcp_data['result']['tools'] ?? [] ), 'name' ) : [];
	$ys_mcp_check( 'MCP 端點：專用帳號的代理金鑰 tools/list 成功', 200 === $ys_mcp_res->get_status() && in_array( 'ys-mcp__posts-list', $ys_mcp_names, true ), (string) $ys_mcp_res->get_status() );
	$ys_mcp_check( 'MCP 端點：目前使用者是代理綁定的專用帳號', $ys_mcp_bot === get_current_user_id() );
	$ys_mcp_req = new \WP_REST_Request( 'POST', '/ys-mcp/v1/mcp' );
	$ys_mcp_req->set_header( 'authorization', 'Bearer ' . $ys_mcp_bot_key );
	$ys_mcp_req->set_header( 'content_type', 'application/json' );
	$ys_mcp_req->set_body( (string) wp_json_encode( [ 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [ 'name' => 'ys-mcp__posts-list', 'arguments' => [ 'per_page' => 1 ] ] ] ) );
	$ys_mcp_res  = rest_do_request( $ys_mcp_req );
	$ys_mcp_data = $ys_mcp_res->get_data();
	$ys_mcp_check( 'MCP 端點：專用帳號的代理 tools/call 成功', 200 === $ys_mcp_res->get_status() && false === ( $ys_mcp_data['result']['isError'] ?? null ), wp_json_encode( $ys_mcp_data ) );
	$ys_mcp_check( 'MCP 端點：代理金鑰直接 wp_set_current_user，不經 determine_current_user，不留標記', 0 === YSAssistantAccount::blocked_user() );
	YSRequestContext::clear();
	wp_set_current_user( 0 );

	// ── 5. init：沒有標記（一般帳號）什麼都不做 ───────────────
	$ys_mcp_ed_token = $ys_mcp_new_session( $ys_mcp_ed );
	$ys_mcp_set_uri( '/wp-admin/' );
	apply_filters( 'determine_current_user', $ys_mcp_ed );
	$ys_mcp_out = $ys_mcp_try( [ YSAssistantAccount::class, 'enforce_session_block' ] );
	$ys_mcp_check( '一般帳號：不擋、工作階段還在', '' === $ys_mcp_out && null !== \WP_Session_Tokens::get_instance( $ys_mcp_ed )->get( $ys_mcp_ed_token ), $ys_mcp_out );

	// ── 6. send_auth_cookies：不發專用帳號的登入 cookie ───────
	$ys_mcp_token = $ys_mcp_new_session( $ys_mcp_bot );
	$ys_mcp_send  = apply_filters( 'send_auth_cookies', true, time() + 600, time() + 600, $ys_mcp_bot, 'auth', $ys_mcp_token );
	$ys_mcp_check( 'send_auth_cookies：專用帳號回 false（不發 cookie）', false === $ys_mcp_send );
	$ys_mcp_check( 'send_auth_cookies：剛建的工作階段銷毀', null === \WP_Session_Tokens::get_instance( $ys_mcp_bot )->get( $ys_mcp_token ) );
	$ys_mcp_check( 'send_auth_cookies：一般帳號照常發', true === YSAssistantAccount::refuse_auth_cookies( true, time() + 600, time() + 600, $ys_mcp_ed, 'auth', $ys_mcp_ed_token ) && null !== \WP_Session_Tokens::get_instance( $ys_mcp_ed )->get( $ys_mcp_ed_token ) );
	$ys_mcp_check( 'send_auth_cookies：登出清 cookie（user 0）照常', true === YSAssistantAccount::refuse_auth_cookies( true, 0, 0, 0, '', '' ) );
	// 一次性登入連結外掛的做法：直接 wp_set_auth_cookie。
	$ys_mcp_before = $ys_mcp_sessions( $ys_mcp_bot );
	wp_set_auth_cookie( $ys_mcp_bot, false );
	$ys_mcp_check( 'wp_set_auth_cookie（一次性登入連結的做法）：不留工作階段', $ys_mcp_before === $ys_mcp_sessions( $ys_mcp_bot ) && 0 === $ys_mcp_sessions( $ys_mcp_bot ) );

	// ── 7. wp_login：登入流程走到這裡也立即登出並 403 ─────────
	$ys_mcp_new_session( $ys_mcp_bot );
	$ys_mcp_out = $ys_mcp_try( static function () use ( $ys_mcp_bot_user ) {
		do_action( 'wp_login', $ys_mcp_bot_user->user_login, $ys_mcp_bot_user );
	} );
	$ys_mcp_check( 'wp_login：專用帳號回 403', 'ys-mcp-die:403' === $ys_mcp_out, $ys_mcp_out );
	$ys_mcp_check( 'wp_login：專用帳號工作階段全部銷毀', 0 === $ys_mcp_sessions( $ys_mcp_bot ) );
	$ys_mcp_out = $ys_mcp_try( static function () use ( $ys_mcp_ed_user ) {
		YSAssistantAccount::on_wp_login( $ys_mcp_ed_user->user_login, $ys_mcp_ed_user );
	} );
	$ys_mcp_check( 'wp_login：一般帳號不擋', '' === $ys_mcp_out && null !== \WP_Session_Tokens::get_instance( $ys_mcp_ed )->get( $ys_mcp_ed_token ), $ys_mcp_out );

	// ── 8. XML-RPC：登入後的呼叫拒絕 ──────────────────────────
	$ys_mcp_rpc = new class() extends \IXR_Server {
		// phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod
		public function __construct() {}
		/**
		 * @param mixed $error   錯誤。
		 * @param mixed $message 訊息。
		 */
		public function error( $error, $message = false ) {
			unset( $message );
			throw new \RuntimeException( 'ys-mcp-xmlrpc:' . ( is_object( $error ) ? (string) $error->code : (string) $error ) );
		}
	};
	wp_set_current_user( $ys_mcp_bot );
	$ys_mcp_out = $ys_mcp_try( static function () use ( $ys_mcp_rpc ) {
		do_action( 'xmlrpc_call', 'wp.getUsersBlogs', [], $ys_mcp_rpc );
	} );
	$ys_mcp_check( 'XML-RPC：專用帳號登入後的呼叫回 403 錯誤', 'ys-mcp-xmlrpc:403' === $ys_mcp_out, $ys_mcp_out );
	$ys_mcp_check( 'XML-RPC：之後目前使用者是訪客', 0 === get_current_user_id() );
	wp_set_current_user( $ys_mcp_ed );
	$ys_mcp_out = $ys_mcp_try( static function () use ( $ys_mcp_rpc ) {
		YSAssistantAccount::block_xmlrpc_call( 'wp.getUsersBlogs', [], $ys_mcp_rpc );
	} );
	$ys_mcp_check( 'XML-RPC：一般帳號不擋', '' === $ys_mcp_out && $ys_mcp_ed === get_current_user_id(), $ys_mcp_out );
	wp_set_current_user( 0 );
	$ys_mcp_auth = apply_filters( 'authenticate', $ys_mcp_bot_user, $ys_mcp_bot_login, 'whatever' );
	$ys_mcp_check( 'XML-RPC／帳密：authenticate 鏈仍回錯誤', is_wp_error( $ys_mcp_auth ) && 'ys_mcp_assistant_login' === $ys_mcp_auth->get_error_code() );

	// ── 9. 應用程式密碼、重設密碼 ─────────────────────────────
	$ys_mcp_check( '應用程式密碼：專用帳號不提供', ! wp_is_application_passwords_available_for_user( $ys_mcp_bot_user ) );
	$ys_mcp_check( '應用程式密碼：一般帳號不受影響（filter 原值傳回）', true === YSAssistantAccount::app_passwords( true, $ys_mcp_ed_user ) );
	$ys_mcp_check( '重設密碼：專用帳號不允許', false === wp_is_password_reset_allowed_for_user( $ys_mcp_bot_user ) );
	$ys_mcp_check( '重設密碼：一般帳號不受影響（filter 原值傳回）', true === YSAssistantAccount::allow_password_reset( true, $ys_mcp_ed ) );
} catch ( \LogicException $e ) {
	unset( $e );
} finally {
	foreach ( $ys_mcp_die_filters as $ys_mcp_f ) {
		remove_filter( $ys_mcp_f, $ys_mcp_die, PHP_INT_MAX );
	}
	remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
	if ( null === $ys_mcp_uri_backup ) {
		unset( $_SERVER['REQUEST_URI'] );
	} else {
		$_SERVER['REQUEST_URI'] = $ys_mcp_uri_backup;
	}
	if ( null === $ys_mcp_route_backup ) {
		unset( $_GET['rest_route'] );
	} else {
		$_GET['rest_route'] = $ys_mcp_route_backup;
	}
	if ( method_exists( YSAssistantAccount::class, 'enforce_session_block' ) && YSAssistantAccount::blocked_user() > 0 ) {
		// 測試中途失敗留下的標記：設成 MCP 路徑再消化掉，不讓它 403。
		$_SERVER['REQUEST_URI'] = '/wp-json/ys-mcp/v1/mcp';
		YSAssistantAccount::enforce_session_block();
		if ( null === $ys_mcp_uri_backup ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $ys_mcp_uri_backup;
		}
	}
	YSRequestContext::clear();
	wp_set_current_user( $ys_mcp_prev );
	foreach ( array_unique( $ys_mcp_agents ) as $ys_mcp_id ) {
		$ys_mcp_row = YSAgentRepository::find( $ys_mcp_id );
		if ( $ys_mcp_row && 0 === strpos( (string) $ys_mcp_row['name'], 'ysmcpe2e-st-' ) ) {
			YSAgentRepository::revoke( $ys_mcp_id );
			YSAgentRepository::delete( $ys_mcp_id );
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $ys_mcp_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $ys_mcp_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	foreach ( array_unique( $ys_mcp_users ) as $ys_mcp_uid ) {
		$ys_mcp_u = get_userdata( $ys_mcp_uid );
		if ( $ys_mcp_u && 0 === strpos( (string) $ys_mcp_u->user_login, 'ysmcpe2e-st-' ) ) {
			wp_delete_user( $ys_mcp_uid );
		}
	}
	if ( ! $ys_mcp_role_existed && [] === YSAssistantAccount::all() ) {
		remove_role( YSAssistantAccount::ROLE );
	}
	foreach ( $ys_mcp_backup as $ys_mcp_k => $ys_mcp_row ) {
		$wpdb->delete( $ys_mcp_settings_table, [ 'setting_key' => $ys_mcp_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		if ( is_array( $ys_mcp_row ) ) {
			$wpdb->insert( $ys_mcp_settings_table, $ys_mcp_row ); // phpcs:ignore WordPress.DB
		}
	}
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
}

echo "\n{$ys_mcp_pass} passed, {$ys_mcp_fail} failed\n";
exit( $ys_mcp_fail > 0 ? 1 : 0 );
