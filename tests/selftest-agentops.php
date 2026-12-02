<?php
/**
 * YS MCP 自我測試：代理操作的稽核、快速建立的權限上限、孤兒代理不能啟用、專用帳號精靈的工具數（0.3.0-beta.1 收尾）
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-agentops.php
 *
 * 1 快速建立「指定權限」：開關開著時，帳號不在存取政策裡、或上限比範圍小才加個人設定（上限已涵蓋就不加）；YSToolScope::within 規則。
 * 2 代理操作寫稽核（ability 空、結果成功、error_code agent_*、user_id＝操作者、agent_id＝代理、說明寫誰對哪個代理做什麼）：
 *   系統設定後台（建立、改設定、工具授權、REST 路由授權、重新產生金鑰、停用、啟用、撤銷、刪除、三種快速建立）、
 *   「連線 AI 助理」（同上，本人）、WP-CLI（同上，主機管理者與 --user）。說明與參數欄都不含金鑰或金鑰前綴。
 * 3 綁定帳號被刪的代理：伺服器端拒絕啟用（後台 AJAX 回錯誤、狀態不變），畫面上不出「啟用」按鈕。
 * 4 專用帳號精靈：第三方工具沒宣告 meta.ys_capability 列為用不到、不授權（數字＝實際授權數）；
 *   前提核對：專用帳號呼叫這種工具時被它自己的 permission_callback 擋下（測試工具與站上的 WordPress 核心工具）。
 *
 * 自己建立、自己清理（finally）：
 * - 使用者 ysmcp03-ops- 開頭（含精靈建立的專用帳號）；名稱 ysmcp03-ops- 開頭的代理（連同授權、核准單、OAuth 權杖、這些代理的稽核列）；
 * - 測試用的第三方 ability ysmcp03-ops/*（取消註冊）；
 * - 設定表 access_policy、approval_rules、quick_create_enabled、policy_version 先備份原始列，結束時逐列還原；
 * - $_POST、$_REQUEST 結束時清空；測試用的 filter 結束時拿掉；目前使用者還原。
 * 金鑰只留在記憶體裡做「稽核沒有金鑰」的比對，不印出來。每項印 PASS／FAIL；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminAjax;
use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConnectAjax;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSAssistantAccount;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Agents\YSQuickCreate;
use YangSheep\MCP\Auth\YSAgentKey;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Tools\YSAbilityPolicy;

require_once ABSPATH . 'wp-admin/includes/user.php';

$ys_op_fail  = 0;
$ys_op_pass  = 0;
$ys_op_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$ys_op_fail, &$ys_op_pass ): void {
	if ( $ok ) {
		++$ys_op_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_op_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? "  ({$extra})" : '' ) . "\n";
	}
};

global $wpdb;
$ys_op_settings = YSTableMaker::table( 'settings' );
$ys_op_audit    = YSTableMaker::table( 'audit' );
$ys_op_keys     = [ 'access_policy', 'approval_rules', 'quick_create_enabled', 'policy_version' ];
$ys_op_backup   = [];
foreach ( $ys_op_keys as $ys_op_k ) {
	$ys_op_backup[ $ys_op_k ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ys_op_settings} WHERE setting_key = %s", $ys_op_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
$ys_op_role_existed = null !== get_role( YSAssistantAccount::ROLE );
$ys_op_users        = [];
$ys_op_agents       = [];
$ys_op_probes       = [];
$ys_op_secrets      = []; // 這次拿到的金鑰（只比對、不印）。
$ys_op_prev         = get_current_user_id();

$ys_op_mkuser = static function ( string $login, string $role ) use ( &$ys_op_users ): int {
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
	$ys_op_users[] = (int) $id;
	return (int) $id;
};
$ys_op_mkagent = static function ( string $name, int $user_id, int $by ) use ( &$ys_op_agents, &$ys_op_secrets ): int {
	$r = YSAgentRepository::create( [ 'name' => $name, 'user_id' => $user_id ], $by );
	if ( is_wp_error( $r ) ) {
		echo 'FAIL  建立測試代理 ' . $name . '：' . $r->get_error_message() . "\n";
		exit( 1 );
	}
	$ys_op_agents[]  = (int) $r[0];
	$ys_op_secrets[] = (string) $r[1];
	return (int) $r[0];
};
// 某代理最新一筆稽核（只看 agent_* 事件）。
$ys_op_last = static function ( int $agent_id, string $code = '' ) use ( $ys_op_audit ): ?array {
	global $wpdb;
	$sql = $code
		? $wpdb->prepare( "SELECT * FROM {$ys_op_audit} WHERE agent_id = %d AND error_code = %s ORDER BY id DESC LIMIT 1", $agent_id, $code ) // phpcs:ignore WordPress.DB
		: $wpdb->prepare( "SELECT * FROM {$ys_op_audit} WHERE agent_id = %d AND error_code LIKE %s ORDER BY id DESC LIMIT 1", $agent_id, 'agent\_%' ); // phpcs:ignore WordPress.DB
	$row = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB
	return is_array( $row ) ? $row : null;
};
// 一筆稽核合不合格式。
$ys_op_row_ok = static function ( ?array $row, string $code, int $actor, string $who, string $needle = '' ): bool {
	return is_array( $row )
		&& $code === (string) $row['error_code']
		&& '' === (string) $row['ability']
		&& 'success' === (string) $row['result']
		&& $actor === (int) $row['user_id']
		&& '' === (string) $row['input_summary']
		&& false !== strpos( (string) $row['message'], $who )
		&& ( '' === $needle || false !== strpos( (string) $row['message'], $needle ) );
};
$ys_op_show = static function ( ?array $row ): string {
	return is_array( $row ) ? (string) $row['error_code'] . ' u' . (int) $row['user_id'] . ' ' . mb_substr( (string) $row['message'], 0, 160 ) : '沒有紀錄';
};

// 呼叫 admin-ajax handler：攔下 wp_die、收回 JSON。
$ys_op_die  = static function () {
	return static function () {
		throw new \RuntimeException( 'ys-op-die' );
	};
};
$ys_op_ajax = static function ( string $class, string $method, array $post, int $as, string $nonce_action ) use ( $ys_op_die ): array {
	wp_set_current_user( $as );
	$_POST    = $post + [ 'nonce' => wp_create_nonce( $nonce_action ) ];
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $ys_op_die, PHP_INT_MAX );
	ob_start();
	try {
		$class::$method();
	} catch ( \RuntimeException $e ) {
		unset( $e );
	} finally {
		$out = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
		remove_filter( 'wp_die_ajax_handler', $ys_op_die, PHP_INT_MAX );
		$_POST    = [];
		$_REQUEST = [];
	}
	$json = json_decode( $out, true );
	return is_array( $json ) ? $json : [ 'success' => null ];
};
$ys_op_admin = static function ( string $method, array $post, int $as ) use ( $ys_op_ajax, &$ys_op_secrets ): array {
	$r = $ys_op_ajax( YSAdminAjax::class, $method, $post, $as, YSAdminMenu::NONCE_ACTION );
	if ( ! empty( $r['data']['key'] ) ) {
		$ys_op_secrets[] = (string) $r['data']['key'];
	}
	return $r;
};
$ys_op_connect = static function ( string $method, array $post, int $as ) use ( $ys_op_ajax, &$ys_op_secrets ): array {
	$r = $ys_op_ajax( YSConnectAjax::class, $method, $post, $as, YSConnectPage::NONCE_ACTION );
	if ( ! empty( $r['data']['key'] ) ) {
		$ys_op_secrets[] = (string) $r['data']['key'];
	}
	return $r;
};
$ys_op_msg = static function ( array $r ): string {
	return (string) ( $r['data']['message'] ?? '' );
};

// 註冊測試用的第三方 ability（只在這次請求）。
$ys_op_cat = function_exists( 'wp_get_ability' ) && wp_get_ability( 'ys-mcp/site-overview' ) ? (string) wp_get_ability( 'ys-mcp/site-overview' )->get_category() : '';
$ys_op_reg = static function ( string $name, ?string $cap, callable $permission ) use ( $ys_op_cat, &$ys_op_probes ): bool {
	global $wp_current_filter;
	if ( '' === $ys_op_cat || ! function_exists( 'wp_register_ability' ) ) {
		return false;
	}
	$meta = [ 'annotations' => [ 'readonly' => true, 'destructive' => false ] ];
	if ( null !== $cap ) {
		$meta['ys_capability'] = $cap;
	}
	$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊這一個測試 ability 時模擬 hook 中
	try {
		$ok = wp_register_ability(
			$name,
			[
				'label'               => 'ysmcp03 第三方工具測試',
				'description'         => 'ysmcp03 測試用，測完取消註冊。',
				'category'            => $ys_op_cat,
				'execute_callback'    => static fn() => [ 'ok' => true ],
				'permission_callback' => $permission,
				'meta'                => $meta,
			]
		);
	} finally {
		array_pop( $wp_current_filter );
	}
	if ( $ok ) {
		$ys_op_probes[] = $name;
	}
	return (bool) $ok;
};

try {
	$ys_op_adm = $ys_op_mkuser( 'ysmcp03-ops-adm', 'administrator' );
	$ys_op_ed  = $ys_op_mkuser( 'ysmcp03-ops-ed', 'editor' );
	$ys_op_au  = $ys_op_mkuser( 'ysmcp03-ops-au', 'author' ); // 不在存取政策
	YSAccessPolicy::save( [ 'roles' => [ 'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ], 'editor' => [ 'presets' => [ 'content' ], 'tools' => [] ] ], 'users' => [] ] );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF, 'editor' => YSApprovalRules::SELF ] );
	YSSettings::set( 'quick_create_enabled', 1 );
	wp_set_current_user( $ys_op_adm );

	// ── 1. 快速建立的權限上限 ─────────────────────────────────
	$ys_op_within = method_exists( YSToolScope::class, 'within' );
	$ys_op_check( '[1] YSToolScope::within() 存在', $ys_op_within );
	if ( $ys_op_within ) {
		$ys_op_check( '[1] within：上限「全部」涵蓋任何範圍', YSToolScope::within( [ 'presets' => [ 'seo', 'store' ], 'tools' => [ 'ys-mcp/option-get' ] ], [ 'presets' => [ 'all' ], 'tools' => [] ] ) );
		$ys_op_check( '[1] within：內容編輯涵蓋唯讀、不涵蓋 SEO', YSToolScope::within( [ 'presets' => [ 'read' ], 'tools' => [] ], [ 'presets' => [ 'content' ], 'tools' => [] ] ) && ! YSToolScope::within( [ 'presets' => [ 'seo' ], 'tools' => [] ], [ 'presets' => [ 'content' ], 'tools' => [] ] ) );
		// 唯讀工具在每個組合裡（option-get 也算在內容編輯內）；網站設定的寫入工具 option-update 不在內容編輯。
		$ys_op_check( '[1] within：逐一勾的工具要被上限包含（post-update、option-get 在內容編輯內，option-update 不在）', YSToolScope::within( [ 'presets' => [], 'tools' => [ 'ys-mcp/post-update', 'ys-mcp/option-get' ] ], [ 'presets' => [ 'content' ], 'tools' => [] ] ) && ! YSToolScope::within( [ 'presets' => [], 'tools' => [ 'ys-mcp/option-update' ] ], [ 'presets' => [ 'content' ], 'tools' => [] ] ) && YSToolScope::within( [ 'presets' => [], 'tools' => [ 'ys-mcp/option-update' ] ], [ 'presets' => [ 'content' ], 'tools' => [ 'ys-mcp/option-update' ] ] ) );
		$ys_op_check( '[1] within：「全部」範圍只有「全部」上限涵蓋；空上限不涵蓋唯讀', ! YSToolScope::within( [ 'presets' => [ 'all' ], 'tools' => [] ], [ 'presets' => [ 'content', 'seo' ], 'tools' => [] ] ) && ! YSToolScope::within( [ 'presets' => [ 'read' ], 'tools' => [] ], [ 'presets' => [], 'tools' => [ 'ys-mcp/post-get' ] ] ) );
	}
	$ys_op_users_before = array_keys( YSAccessPolicy::policy()['users'] );
	// 管理員（上限已是全部）＋唯讀範圍＋開關開 → 不加。
	$ys_op_q1 = YSQuickCreate::scoped( $ys_op_adm, $ys_op_adm, 'ysmcp03-ops-q1', [ 'presets' => [ 'read' ], 'tools' => [] ], true );
	if ( is_array( $ys_op_q1 ) ) {
		$ys_op_agents[]  = (int) $ys_op_q1['agent_id'];
		$ys_op_secrets[] = (string) $ys_op_q1['key'];
	}
	$ys_op_check( '[1] 管理員上限已是「全部」：開關開著也不加個人設定', is_array( $ys_op_q1 ) && false === $ys_op_q1['policy_added'] && ! isset( YSAccessPolicy::policy()['users'][ $ys_op_adm ] ), is_wp_error( $ys_op_q1 ) ? $ys_op_q1->get_error_message() : wp_json_encode( YSAccessPolicy::policy()['users'] ) );
	// 編輯（上限內容編輯）＋唯讀 → 不加。
	$ys_op_q2 = YSQuickCreate::scoped( $ys_op_adm, $ys_op_ed, 'ysmcp03-ops-q2', [ 'presets' => [ 'read' ], 'tools' => [] ], true );
	if ( is_array( $ys_op_q2 ) ) {
		$ys_op_agents[]  = (int) $ys_op_q2['agent_id'];
		$ys_op_secrets[] = (string) $ys_op_q2['key'];
	}
	$ys_op_check( '[1] 編輯上限「內容編輯」＋範圍「唯讀」：已涵蓋，不加', is_array( $ys_op_q2 ) && false === $ys_op_q2['policy_added'] && ! isset( YSAccessPolicy::policy()['users'][ $ys_op_ed ] ) );
	// 編輯＋SEO → 上限比範圍小，加。
	$ys_op_q3 = YSQuickCreate::scoped( $ys_op_adm, $ys_op_ed, 'ysmcp03-ops-q3', [ 'presets' => [ 'seo' ], 'tools' => [] ], true );
	if ( is_array( $ys_op_q3 ) ) {
		$ys_op_agents[]  = (int) $ys_op_q3['agent_id'];
		$ys_op_secrets[] = (string) $ys_op_q3['key'];
	}
	$ys_op_check( '[1] 編輯上限「內容編輯」＋範圍「SEO」：上限比範圍小，加一筆個人設定', is_array( $ys_op_q3 ) && true === $ys_op_q3['policy_added'] && [ 'seo' ] === ( YSAccessPolicy::policy()['users'][ $ys_op_ed ]['presets'] ?? null ) );
	// 作者不在政策＋唯讀 → 加。
	$ys_op_q4 = YSQuickCreate::scoped( $ys_op_adm, $ys_op_au, 'ysmcp03-ops-q4', [ 'presets' => [ 'read' ], 'tools' => [] ], true );
	if ( is_array( $ys_op_q4 ) ) {
		$ys_op_agents[]  = (int) $ys_op_q4['agent_id'];
		$ys_op_secrets[] = (string) $ys_op_q4['key'];
	}
	$ys_op_check( '[1] 帳號不在存取政策：加一筆個人設定', is_array( $ys_op_q4 ) && true === $ys_op_q4['policy_added'] && isset( YSAccessPolicy::policy()['users'][ $ys_op_au ] ), is_wp_error( $ys_op_q4 ) ? $ys_op_q4->get_error_message() : '' );
	// 開關關著：一律不加。
	$ys_op_q5 = YSQuickCreate::scoped( $ys_op_adm, $ys_op_ed, 'ysmcp03-ops-q5', [ 'presets' => [ 'store', 'seo' ], 'tools' => [] ], false );
	if ( is_array( $ys_op_q5 ) ) {
		$ys_op_agents[]  = (int) $ys_op_q5['agent_id'];
		$ys_op_secrets[] = (string) $ys_op_q5['key'];
	}
	$ys_op_check( '[1] 開關關著：不加', is_array( $ys_op_q5 ) && false === $ys_op_q5['policy_added'] && [ 'seo' ] === ( YSAccessPolicy::policy()['users'][ $ys_op_ed ]['presets'] ?? null ) );
	// AJAX：管理員綁自己、上限已涵蓋 → 訊息說沒加。
	$ys_op_r = $ys_op_admin( 'quick_scoped', [ 'name' => 'ysmcp03-ops-q6', 'user_id' => 0, 'presets' => [ 'read' ], 'add_policy' => 1 ], $ys_op_adm );
	if ( ! empty( $ys_op_r['data']['agent_id'] ) ) {
		$ys_op_agents[] = (int) $ys_op_r['data']['agent_id'];
	}
	$ys_op_check( '[1] AJAX 快速建立：上限已涵蓋時訊息寫「沒有另外加」、政策沒有管理員的個人設定', true === ( $ys_op_r['success'] ?? null ) && false !== strpos( $ys_op_msg( $ys_op_r ), '沒有另外加' ) && ! isset( YSAccessPolicy::policy()['users'][ $ys_op_adm ] ), $ys_op_msg( $ys_op_r ) );

	// ── 2. 稽核：系統設定後台 ─────────────────────────────────
	$ys_op_r  = $ys_op_admin( 'agent_create', [ 'name' => 'ysmcp03-ops-a1', 'user_id' => $ys_op_ed ], $ys_op_adm );
	$ys_op_a1 = (int) ( $ys_op_r['data']['agent_id'] ?? 0 );
	if ( $ys_op_a1 ) {
		$ys_op_agents[] = $ys_op_a1;
	}
	$ys_op_check( '[2] 後台建立：agent_created、操作者＝管理員、說明有代理名稱與綁定帳號', $ys_op_row_ok( $ys_op_last( $ys_op_a1 ), 'agent_created', $ys_op_adm, '管理員 ysmcp03-ops-adm', 'ysmcp03-ops-a1' ) && false !== strpos( (string) ( $ys_op_last( $ys_op_a1 )['message'] ?? '' ), 'ysmcp03-ops-ed' ), $ys_op_show( $ys_op_last( $ys_op_a1 ) ) );
	$ys_op_r = $ys_op_admin( 'agent_update', [ 'agent_id' => $ys_op_a1, 'name' => 'ysmcp03-ops-a1b', 'description' => 'ysmcp03 改說明', 'user_id' => $ys_op_ed ], $ys_op_adm );
	$ys_op_check( '[2] 後台改設定：agent_updated、說明列出改了名稱與說明', $ys_op_row_ok( $ys_op_last( $ys_op_a1 ), 'agent_updated', $ys_op_adm, '管理員', '名稱、說明' ), $ys_op_show( $ys_op_last( $ys_op_a1 ) ) );
	$ys_op_n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ys_op_audit} WHERE agent_id = %d", $ys_op_a1 ) ); // phpcs:ignore WordPress.DB
	$ys_op_admin( 'agent_update', [ 'agent_id' => $ys_op_a1, 'name' => 'ysmcp03-ops-a1b', 'description' => 'ysmcp03 改說明', 'user_id' => $ys_op_ed ], $ys_op_adm );
	$ys_op_check( '[2] 後台改設定沒有變化：不記', $ys_op_n === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ys_op_audit} WHERE agent_id = %d", $ys_op_a1 ) ) ); // phpcs:ignore WordPress.DB
	$ys_op_admin( 'grants_save', [ 'agent_id' => $ys_op_a1, 'grants' => [ 'ys-mcp/posts-list' => 1, 'ys-mcp/post-get' => 1 ], 'modes' => [ 'ys-mcp/posts-list' => 'auto', 'ys-mcp/post-get' => 'auto' ] ], $ys_op_adm );
	$ys_op_check( '[2] 後台工具授權：agent_grants_changed、說明列新增的工具', $ys_op_row_ok( $ys_op_last( $ys_op_a1 ), 'agent_grants_changed', $ys_op_adm, '管理員', 'posts-list' ), $ys_op_show( $ys_op_last( $ys_op_a1 ) ) );
	$ys_op_admin( 'route_grants_save', [ 'agent_id' => $ys_op_a1, 'routes' => [ 'GET /wp/v2/posts' => 'auto' ] ], $ys_op_adm );
	$ys_op_check( '[2] 後台 REST 路由授權：agent_routes_changed', $ys_op_row_ok( $ys_op_last( $ys_op_a1 ), 'agent_routes_changed', $ys_op_adm, '管理員', 'GET /wp/v2/posts' ), $ys_op_show( $ys_op_last( $ys_op_a1 ) ) );
	$ys_op_admin( 'agent_rotate', [ 'agent_id' => $ys_op_a1 ], $ys_op_adm );
	$ys_op_check( '[2] 後台重新產生金鑰：agent_key_rotated', $ys_op_row_ok( $ys_op_last( $ys_op_a1 ), 'agent_key_rotated', $ys_op_adm, '管理員', '重新產生金鑰' ), $ys_op_show( $ys_op_last( $ys_op_a1 ) ) );
	$ys_op_admin( 'agent_status', [ 'agent_id' => $ys_op_a1, 'status' => 'disabled' ], $ys_op_adm );
	$ys_op_check( '[2] 後台停用：agent_disabled', $ys_op_row_ok( $ys_op_last( $ys_op_a1 ), 'agent_disabled', $ys_op_adm, '管理員', '停用' ), $ys_op_show( $ys_op_last( $ys_op_a1 ) ) );
	$ys_op_admin( 'agent_status', [ 'agent_id' => $ys_op_a1, 'status' => 'active' ], $ys_op_adm );
	$ys_op_check( '[2] 後台啟用：agent_enabled', $ys_op_row_ok( $ys_op_last( $ys_op_a1 ), 'agent_enabled', $ys_op_adm, '管理員', '啟用' ), $ys_op_show( $ys_op_last( $ys_op_a1 ) ) );
	$ys_op_admin( 'agent_revoke', [ 'agent_id' => $ys_op_a1 ], $ys_op_adm );
	$ys_op_check( '[2] 後台撤銷：agent_revoked', $ys_op_row_ok( $ys_op_last( $ys_op_a1 ), 'agent_revoked', $ys_op_adm, '管理員', '撤銷' ), $ys_op_show( $ys_op_last( $ys_op_a1 ) ) );
	$ys_op_r = $ys_op_admin( 'agent_delete', [ 'agent_id' => $ys_op_a1 ], $ys_op_adm );
	$ys_op_check( '[2] 後台刪除：agent_deleted（代理已不在，稽核留著；說明有原本的名稱）', true === ( $ys_op_r['success'] ?? null ) && null === YSAgentRepository::find( $ys_op_a1 ) && $ys_op_row_ok( $ys_op_last( $ys_op_a1 ), 'agent_deleted', $ys_op_adm, '管理員', 'ysmcp03-ops-a1b' ), $ys_op_show( $ys_op_last( $ys_op_a1 ) ) );
	// 快速建立三種。
	$ys_op_r = $ys_op_admin( 'quick_full', [ 'name' => 'ysmcp03-ops-full', 'confirm' => 1 ], $ys_op_adm );
	$ys_op_f = (int) ( $ys_op_r['data']['agent_id'] ?? 0 );
	if ( $ys_op_f ) {
		$ys_op_agents[] = $ys_op_f;
	}
	$ys_op_check( '[2] 快速建立最高權限：agent_created、說明寫最高權限', $ys_op_row_ok( $ys_op_last( $ys_op_f ), 'agent_created', $ys_op_adm, '管理員', '最高權限' ), $ys_op_show( $ys_op_last( $ys_op_f ) ) );
	$ys_op_q6 = 0;
	foreach ( YSAgentRepository::all() as $ys_op_row ) {
		if ( 'ysmcp03-ops-q6' === (string) $ys_op_row['name'] ) {
			$ys_op_q6 = (int) $ys_op_row['id'];
		}
	}
	$ys_op_check( '[2] 快速建立指定權限（AJAX）：agent_created、說明寫範圍', $ys_op_row_ok( $ys_op_last( $ys_op_q6 ), 'agent_created', $ys_op_adm, '管理員', '指定權限' ), $ys_op_show( $ys_op_last( $ys_op_q6 ) ) );

	// ── 2. 稽核：「連線 AI 助理」（本人）─────────────────────────
	$ys_op_r  = $ys_op_connect( 'agent_create', [ 'name' => 'ysmcp03-ops-c1' ], $ys_op_ed );
	$ys_op_c1 = (int) ( $ys_op_r['data']['agent_id'] ?? 0 );
	if ( $ys_op_c1 ) {
		$ys_op_agents[] = $ys_op_c1;
	}
	$ys_op_check( '[2] 本人建立連線：agent_created、操作者＝本人', $ys_op_row_ok( $ys_op_last( $ys_op_c1 ), 'agent_created', $ys_op_ed, '本人（ysmcp03-ops-ed）', 'ysmcp03-ops-c1' ), $ys_op_show( $ys_op_last( $ys_op_c1 ) ) );
	$ys_op_connect( 'agent_update', [ 'agent_id' => $ys_op_c1, 'name' => 'ysmcp03-ops-c1', 'description' => 'ysmcp03 本人改說明' ], $ys_op_ed );
	$ys_op_check( '[2] 本人改設定：agent_updated', $ys_op_row_ok( $ys_op_last( $ys_op_c1 ), 'agent_updated', $ys_op_ed, '本人', '說明' ), $ys_op_show( $ys_op_last( $ys_op_c1 ) ) );
	$ys_op_connect( 'grants_save', [ 'agent_id' => $ys_op_c1, 'grants' => [ 'ys-mcp/posts-list' => 1 ], 'modes' => [ 'ys-mcp/posts-list' => 'auto' ] ], $ys_op_ed );
	$ys_op_check( '[2] 本人工具授權：agent_grants_changed', $ys_op_row_ok( $ys_op_last( $ys_op_c1 ), 'agent_grants_changed', $ys_op_ed, '本人', 'posts-list' ), $ys_op_show( $ys_op_last( $ys_op_c1 ) ) );
	$ys_op_connect( 'agent_rotate', [ 'agent_id' => $ys_op_c1 ], $ys_op_ed );
	$ys_op_check( '[2] 本人重新產生金鑰：agent_key_rotated', $ys_op_row_ok( $ys_op_last( $ys_op_c1 ), 'agent_key_rotated', $ys_op_ed, '本人' ), $ys_op_show( $ys_op_last( $ys_op_c1 ) ) );
	$ys_op_connect( 'agent_status', [ 'agent_id' => $ys_op_c1, 'status' => 'disabled' ], $ys_op_ed );
	$ys_op_check( '[2] 本人停用：agent_disabled', $ys_op_row_ok( $ys_op_last( $ys_op_c1 ), 'agent_disabled', $ys_op_ed, '本人' ), $ys_op_show( $ys_op_last( $ys_op_c1 ) ) );
	$ys_op_connect( 'agent_status', [ 'agent_id' => $ys_op_c1, 'status' => 'active' ], $ys_op_ed );
	$ys_op_check( '[2] 本人啟用：agent_enabled', $ys_op_row_ok( $ys_op_last( $ys_op_c1 ), 'agent_enabled', $ys_op_ed, '本人' ), $ys_op_show( $ys_op_last( $ys_op_c1 ) ) );
	$ys_op_connect( 'agent_revoke', [ 'agent_id' => $ys_op_c1 ], $ys_op_ed );
	$ys_op_check( '[2] 本人撤銷：agent_revoked', $ys_op_row_ok( $ys_op_last( $ys_op_c1 ), 'agent_revoked', $ys_op_ed, '本人' ), $ys_op_show( $ys_op_last( $ys_op_c1 ) ) );
	$ys_op_connect( 'agent_delete', [ 'agent_id' => $ys_op_c1 ], $ys_op_ed );
	$ys_op_check( '[2] 本人刪除：agent_deleted', null === YSAgentRepository::find( $ys_op_c1 ) && $ys_op_row_ok( $ys_op_last( $ys_op_c1 ), 'agent_deleted', $ys_op_ed, '本人', 'ysmcp03-ops-c1' ), $ys_op_show( $ys_op_last( $ys_op_c1 ) ) );

	// ── 2. 稽核：WP-CLI ───────────────────────────────────────
	$ys_op_cli_ok = class_exists( '\WP_CLI' ) && class_exists( '\YangSheep\MCP\Cli\YSMcpCommand' ) && class_exists( '\WP_CLI\Loggers\Execution' )
		&& class_exists( '\WP_CLI\ExitException' ) && method_exists( '\WP_CLI', 'get_logger' ) && method_exists( '\WP_CLI', 'set_logger' ) && property_exists( '\WP_CLI', 'capture_exit' );
	if ( $ys_op_cli_ok ) {
		// 指令的輸出有兩條路：WP_CLI::line 用 echo（ob 收得到），success／error 走 logger 寫 STDOUT／STDERR（ob 收不到）。
		// 兩條都收進記憶體、不印（金鑰會出現在 line 裡）：ob＋換成 WP-CLI 的 Execution logger；
		// 並開 capture_exit（WP_CLI::error 丟 ExitException、不直接 exit，finally 的清理才跑得到；這個屬性是 private，用 Reflection）。結束時還原。
		$ys_op_capture      = new \ReflectionProperty( '\WP_CLI', 'capture_exit' );
		$ys_op_logger_prev  = \WP_CLI::get_logger();
		$ys_op_capture_prev = $ys_op_capture->getValue();
		$ys_op_exec         = new \WP_CLI\Loggers\Execution();
		\WP_CLI::set_logger( $ys_op_exec );
		$ys_op_capture->setValue( null, true );
		ob_start();
		\WP_CLI::line( 'ysmcp03-ops-probe' );
		\WP_CLI::success( 'ysmcp03-ops-probe2' );
		$ys_op_buf          = (string) ob_get_clean() . (string) $ys_op_exec->stdout;
		$ys_op_probe        = false !== strpos( $ys_op_buf, 'ysmcp03-ops-probe' ) && false !== strpos( $ys_op_buf, 'ysmcp03-ops-probe2' );
		$ys_op_exec->stdout = '';
		$ys_op_cli_err      = '';
		$ys_op_cli          = new \YangSheep\MCP\Cli\YSMcpCommand();
		$ys_op_cli_q        = static function ( callable $fn ) use ( &$ys_op_secrets, $ys_op_exec, &$ys_op_cli_err ): void {
			ob_start();
			try {
				$fn();
			} catch ( \WP_CLI\ExitException $e ) {
				$ys_op_cli_err .= trim( (string) $ys_op_exec->stderr ) . ' ';
			} finally {
				$out = (string) ob_get_clean() . (string) $ys_op_exec->stdout;
			}
			foreach ( preg_split( '/\s+/', $out ) ?: [] as $tok ) {
				if ( YSAgentKey::looks_valid( (string) $tok ) ) {
					$ys_op_secrets[] = (string) $tok;
				}
			}
			$ys_op_exec->stdout = '';
			$ys_op_exec->stderr = '';
		};
	}
	if ( $ys_op_cli_ok ) {
		if ( ! $ys_op_probe ) {
			\WP_CLI::set_logger( $ys_op_logger_prev );
			$ys_op_capture->setValue( null, $ys_op_capture_prev );
			$ys_op_cli_ok = false;
		}
	}
	if ( $ys_op_cli_ok ) {
		try {
			wp_set_current_user( 0 );
			$ys_op_cli_q( static fn() => $ys_op_cli->agent( [ 'create' ], [ 'name' => 'ysmcp03-ops-cli1', 'bind-user' => (string) $ys_op_ed, 'porcelain' => true ] ) );
			$ys_op_k1 = 0;
			foreach ( YSAgentRepository::all() as $ys_op_row ) {
				if ( 'ysmcp03-ops-cli1' === (string) $ys_op_row['name'] ) {
					$ys_op_k1 = (int) $ys_op_row['id'];
				}
			}
			if ( $ys_op_k1 ) {
				$ys_op_agents[] = $ys_op_k1;
			}
			$ys_op_check( '[2] WP-CLI 建立（沒帶 --user）：agent_created、操作者 0、說明寫主機管理者', $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_created', 0, 'WP-CLI（主機管理者）', 'ysmcp03-ops-cli1' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			wp_set_current_user( $ys_op_adm );
			$ys_op_cli_q( static fn() => $ys_op_cli->agent( [ 'update', (string) $ys_op_k1 ], [ 'description' => 'ysmcp03 CLI 改說明' ] ) );
			$ys_op_check( '[2] WP-CLI 改設定（--user）：agent_updated、說明寫帳號', $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_updated', $ys_op_adm, 'WP-CLI（帳號 ysmcp03-ops-adm', '說明' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			$ys_op_cli_q( static fn() => $ys_op_cli->grant( [ 'set', (string) $ys_op_k1, 'ys-mcp/posts-list' ], [] ) );
			$ys_op_check( '[2] WP-CLI grant set：agent_grants_changed', $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_grants_changed', $ys_op_adm, 'WP-CLI', 'posts-list' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			$ys_op_cli_q( static fn() => $ys_op_cli->grant( [ 'remove', (string) $ys_op_k1, 'ys-mcp/posts-list' ], [] ) );
			$ys_op_check( '[2] WP-CLI grant remove：agent_grants_changed（移除）', $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_grants_changed', $ys_op_adm, 'WP-CLI', '移除 1' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			$ys_op_cli_q( static fn() => $ys_op_cli->route_grant( [ 'set', (string) $ys_op_k1, 'GET', '/wp/v2/posts' ], [] ) );
			$ys_op_check( '[2] WP-CLI route-grant set：agent_routes_changed', $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_routes_changed', $ys_op_adm, 'WP-CLI', 'GET /wp/v2/posts' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			$ys_op_cli_q( static fn() => $ys_op_cli->agent( [ 'rotate', (string) $ys_op_k1 ], [ 'porcelain' => true ] ) );
			$ys_op_check( '[2] WP-CLI rotate：agent_key_rotated', $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_key_rotated', $ys_op_adm, 'WP-CLI' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			$ys_op_cli_q( static fn() => $ys_op_cli->agent( [ 'disable', (string) $ys_op_k1 ], [] ) );
			$ys_op_check( '[2] WP-CLI disable：agent_disabled', $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_disabled', $ys_op_adm, 'WP-CLI' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			$ys_op_cli_q( static fn() => $ys_op_cli->agent( [ 'enable', (string) $ys_op_k1 ], [] ) );
			$ys_op_check( '[2] WP-CLI enable：agent_enabled', $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_enabled', $ys_op_adm, 'WP-CLI' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			$ys_op_cli_q( static fn() => $ys_op_cli->agent( [ 'revoke', (string) $ys_op_k1 ], [] ) );
			$ys_op_check( '[2] WP-CLI revoke：agent_revoked', $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_revoked', $ys_op_adm, 'WP-CLI' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			$ys_op_cli_q( static fn() => $ys_op_cli->agent( [ 'delete', (string) $ys_op_k1 ], [] ) );
			$ys_op_check( '[2] WP-CLI delete：agent_deleted', null === YSAgentRepository::find( $ys_op_k1 ) && $ys_op_row_ok( $ys_op_last( $ys_op_k1 ), 'agent_deleted', $ys_op_adm, 'WP-CLI', 'ysmcp03-ops-cli1' ), $ys_op_show( $ys_op_last( $ys_op_k1 ) ) );
			$ys_op_check( '[2] WP-CLI 指令都沒有報錯', '' === trim( $ys_op_cli_err ), mb_substr( $ys_op_cli_err, 0, 200 ) );
		} finally {
			\WP_CLI::set_logger( $ys_op_logger_prev );
			$ys_op_capture->setValue( null, $ys_op_capture_prev );
		}
	} else {
		echo "SKIP  [2] WP-CLI：不在 wp eval-file 底下，或這版 WP-CLI 沒有 Execution logger／capture_exit（會印金鑰的指令不在這裡跑）\n";
	}

	// 稽核裡沒有金鑰（說明、參數欄都不含這次拿到的任何金鑰或它的顯示前綴）。
	$ys_op_ids  = array_values( array_unique( array_filter( array_map( 'intval', $ys_op_agents ) ) ) );
	$ys_op_rows = [] === $ys_op_ids ? [] : (array) $wpdb->get_results( "SELECT message, input_summary FROM {$ys_op_audit} WHERE agent_id IN (" . implode( ',', $ys_op_ids ) . ')', ARRAY_A ); // phpcs:ignore WordPress.DB
	$ys_op_leak = 0;
	foreach ( $ys_op_rows as $ys_op_row ) {
		$ys_op_text = (string) $ys_op_row['message'] . ' ' . (string) $ys_op_row['input_summary'];
		foreach ( $ys_op_secrets as $ys_op_secret ) {
			if ( '' !== $ys_op_secret && ( false !== strpos( $ys_op_text, $ys_op_secret ) || false !== strpos( $ys_op_text, YSAgentKey::display_prefix( $ys_op_secret ) ) ) ) {
				++$ys_op_leak;
			}
		}
	}
	$ys_op_check( '[2] 稽核列不含金鑰或金鑰前綴（比對 ' . count( $ys_op_secrets ) . ' 把、' . count( $ys_op_rows ) . ' 列）', 0 === $ys_op_leak && count( $ys_op_secrets ) > 0 && count( $ys_op_rows ) > 0, 'leak=' . $ys_op_leak );

	// ── 3. 綁定帳號被刪的代理不能啟用 ─────────────────────────
	$ys_op_orph_user = $ys_op_mkuser( 'ysmcp03-ops-orphan', 'editor' );
	$ys_op_orph      = $ys_op_mkagent( 'ysmcp03-ops-orph', $ys_op_orph_user, $ys_op_adm );
	$ys_op_ctrl      = $ys_op_mkagent( 'ysmcp03-ops-ctrl', $ys_op_ed, $ys_op_adm );
	YSAgentRepository::set_status( $ys_op_ctrl, YSAgentRepository::STATUS_DISABLED, $ys_op_adm );
	wp_delete_user( $ys_op_orph_user );
	$ys_op_row = YSAgentRepository::find( $ys_op_orph );
	$ys_op_check( '[3] 帳號刪掉後代理自動停用、金鑰作廢（既有行為）', $ys_op_row && 'disabled' === $ys_op_row['status'] && null === $ys_op_row['key_hash'] );
	$ys_op_res = YSAgentRepository::set_status( $ys_op_orph, YSAgentRepository::STATUS_ACTIVE, $ys_op_adm );
	$ys_op_check( '[3] 伺服器端：孤兒代理 set_status(active) 回錯誤 ys_mcp_agent_user_missing、狀態仍停用', is_wp_error( $ys_op_res ) && 'ys_mcp_agent_user_missing' === $ys_op_res->get_error_code() && 'disabled' === ( YSAgentRepository::find( $ys_op_orph )['status'] ?? '' ), is_wp_error( $ys_op_res ) ? $ys_op_res->get_error_code() : 'no error' );
	$ys_op_r = $ys_op_admin( 'agent_status', [ 'agent_id' => $ys_op_orph, 'status' => 'active' ], $ys_op_adm );
	$ys_op_check( '[3] 後台 AJAX 按啟用：回失敗與明確訊息、狀態仍停用、不記 agent_enabled', false === ( $ys_op_r['success'] ?? null ) && false !== strpos( $ys_op_msg( $ys_op_r ), '綁定的帳號已經不在' ) && 'disabled' === ( YSAgentRepository::find( $ys_op_orph )['status'] ?? '' ) && null === $ys_op_last( $ys_op_orph, 'agent_enabled' ), $ys_op_msg( $ys_op_r ) );
	$ys_op_check( '[3] 停用仍可以（孤兒代理）', true === YSAgentRepository::set_status( $ys_op_orph, YSAgentRepository::STATUS_DISABLED, $ys_op_adm ) );
	wp_set_current_user( $ys_op_adm );
	$ys_op_html = static function ( int $agent_id ): string {
		ob_start();
		YSAdminMenu::include_template( 'partials/agent-detail.php', YSAdminMenu::agent_detail_data( (array) YSAgentRepository::find( $agent_id ), 'admin' ) );
		return (string) ob_get_clean();
	};
	$ys_op_h1 = $ys_op_html( $ys_op_orph );
	$ys_op_h2 = $ys_op_html( $ys_op_ctrl );
	$ys_op_check( '[3] 畫面：孤兒代理沒有「啟用」按鈕、改顯示說明', false === strpos( $ys_op_h1, 'data-status="active"' ) && false !== strpos( $ys_op_h1, 'data-ys-mcp-enable-blocked' ) );
	$ys_op_check( '[3] 畫面：一般停用中的代理照常有「啟用」按鈕（對照）', false !== strpos( $ys_op_h2, 'data-status="active"' ) && false === strpos( $ys_op_h2, 'data-ys-mcp-enable-blocked' ) );

	// ── 4. 專用帳號精靈的工具數 ───────────────────────────────
	$ys_op_ok_reg = $ys_op_reg( 'ysmcp03-ops/no-cap', null, static fn() => current_user_can( 'manage_options' ) )
		&& $ys_op_reg( 'ysmcp03-ops/with-cap', 'read', '__return_true' );
	$ys_op_check( '[4] 註冊測試用的第三方工具', $ys_op_ok_reg );
	if ( $ys_op_ok_reg ) {
		$ys_op_tp = YSToolScope::caps_for( [ 'ysmcp03-ops/no-cap', 'ysmcp03-ops/with-cap' ] );
		$ys_op_check( '[4] 第三方沒宣告 ys_capability：列為用不到、說明原因', isset( $ys_op_tp['unusable']['ysmcp03-ops/no-cap'] ) && ! in_array( 'ysmcp03-ops/no-cap', $ys_op_tp['usable'], true ) && false !== strpos( (string) ( $ys_op_tp['unusable']['ysmcp03-ops/no-cap'] ?? '' ), 'ys_capability' ), wp_json_encode( $ys_op_tp['unusable'], JSON_UNESCAPED_UNICODE ) );
		$ys_op_check( '[4] 第三方宣告白名單能力（read）：照常用得到', in_array( 'ysmcp03-ops/with-cap', $ys_op_tp['usable'], true ) && in_array( 'ysmcp03-ops/with-cap', $ys_op_tp['third_party'], true ) );
		// 站上所有沒宣告的第三方工具（含 WordPress 核心的 core/*）在「全部」範圍都列為用不到。
		$ys_op_all  = YSToolScope::caps_for( YSToolScope::expand( [ 'presets' => [ 'all' ], 'tools' => [] ] ) );
		$ys_op_nocap = [];
		foreach ( wp_get_abilities() as $ys_op_ab ) {
			if ( ! YSAbilityPolicy::is_own( $ys_op_ab->get_name() ) && '' === YSAbilityPolicy::general_capability( $ys_op_ab ) ) {
				$ys_op_nocap[] = $ys_op_ab->get_name();
			}
		}
		$ys_op_wrong = array_values( array_intersect( $ys_op_nocap, $ys_op_all['usable'] ) );
		$ys_op_check( '[4] 「全部」範圍：沒宣告能力的第三方工具（' . count( $ys_op_nocap ) . ' 個）都不在可用清單', [] === $ys_op_wrong, implode( ',', array_slice( $ys_op_wrong, 0, 8 ) ) );
		echo 'INFO  站上沒宣告 ys_capability 的第三方工具：' . implode( ', ', $ys_op_nocap ) . "\n";
		// 精靈建立：授權數＝預覽的可用數，沒宣告的不授權。
		$ys_op_scope = [ 'presets' => [ 'read' ], 'tools' => [ 'ysmcp03-ops/no-cap' ] ];
		$ys_op_prev4 = YSQuickCreate::wizard_preview( $ys_op_scope );
		$ys_op_wz    = YSQuickCreate::wizard( $ys_op_adm, [ 'login' => 'ysmcp03-ops-bot', 'agent_name' => 'ysmcp03-ops-bot' ], $ys_op_scope );
		if ( is_array( $ys_op_wz ) ) {
			$ys_op_users[]   = (int) $ys_op_wz['user_id'];
			$ys_op_agents[]  = (int) $ys_op_wz['agent_id'];
			$ys_op_secrets[] = (string) $ys_op_wz['key'];
			$ys_op_granted   = YSGrantRepository::for_agent( (int) $ys_op_wz['agent_id'] );
			$ys_op_check( '[4] 精靈：沒宣告的第三方工具不授權；授權數＝預覽的可用數', ! isset( $ys_op_granted['ysmcp03-ops/no-cap'] ) && count( $ys_op_granted ) === count( $ys_op_prev4['usable'] ) && (int) $ys_op_wz['granted'] === count( $ys_op_prev4['usable'] ), count( $ys_op_granted ) . ' vs ' . count( $ys_op_prev4['usable'] ) );
			// 前提核對：專用帳號呼叫沒宣告能力的工具，被工具自己的 permission_callback 擋下。
			wp_set_current_user( (int) $ys_op_wz['user_id'] );
			$ys_op_blocked = true !== wp_get_ability( 'ysmcp03-ops/no-cap' )->check_permissions( null );
			$ys_op_core    = [];
			foreach ( $ys_op_nocap as $ys_op_name ) {
				if ( 0 !== strpos( $ys_op_name, 'core/' ) ) {
					continue;
				}
				try {
					$ys_op_core[ $ys_op_name ] = true === wp_get_ability( $ys_op_name )->check_permissions( null ) ? '可以' : '被擋';
				} catch ( \Throwable $e ) {
					$ys_op_core[ $ys_op_name ] = '例外';
				}
			}
			wp_set_current_user( $ys_op_adm );
			$ys_op_check( '[4] 前提：專用帳號呼叫沒宣告能力的測試工具被擋（permission_callback）', $ys_op_blocked );
			echo 'INFO  專用帳號呼叫核心工具（空輸入）的權限檢查：' . ( [] === $ys_op_core ? '站上沒有 core/* 工具' : urldecode( http_build_query( $ys_op_core, '', '，' ) ) ) . "\n";
		} else {
			$ys_op_check( '[4] 精靈建立專用帳號', false, is_wp_error( $ys_op_wz ) ? $ys_op_wz->get_error_message() : '' );
		}
	}
} finally {
	$_POST    = [];
	$_REQUEST = [];
	wp_set_current_user( $ys_op_prev );
	foreach ( $ys_op_probes as $ys_op_name ) {
		if ( function_exists( 'wp_unregister_ability' ) ) {
			wp_unregister_ability( $ys_op_name );
		}
	}
	// 代理：名稱 ysmcp03-ops- 開頭的才清（含 AJAX 建的、已刪的只清稽核）。
	$ys_op_mine = array_values( array_unique( array_filter( array_map( 'intval', $ys_op_agents ) ) ) );
	foreach ( YSAgentRepository::all() as $ys_op_row ) {
		if ( 0 === strpos( (string) $ys_op_row['name'], 'ysmcp03-ops-' ) ) {
			$ys_op_mine[] = (int) $ys_op_row['id'];
		}
	}
	foreach ( array_unique( $ys_op_mine ) as $ys_op_id ) {
		$ys_op_row = YSAgentRepository::find( $ys_op_id );
		if ( $ys_op_row && 0 !== strpos( (string) $ys_op_row['name'], 'ysmcp03-ops-' ) ) {
			continue; // 不是這支測試的代理
		}
		if ( $ys_op_row ) {
			YSAgentRepository::revoke( $ys_op_id );
			YSAgentRepository::delete( $ys_op_id );
		}
		YSTokenRepository::delete_for_agent( $ys_op_id );
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $ys_op_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $ys_op_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	foreach ( array_unique( $ys_op_users ) as $ys_op_uid ) {
		$ys_op_u = get_userdata( $ys_op_uid );
		if ( $ys_op_u && 0 === strpos( (string) $ys_op_u->user_login, 'ysmcp03-ops-' ) ) {
			wp_delete_user( $ys_op_uid );
		}
		// 刪帳號時 YSUserCleanup 寫的列（代理已清）與以這些帳號為操作者的列。
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'user_id' => $ys_op_uid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	if ( ! $ys_op_role_existed && [] === YSAssistantAccount::all() ) {
		remove_role( YSAssistantAccount::ROLE );
	}
	foreach ( $ys_op_backup as $ys_op_k => $ys_op_row ) {
		$wpdb->delete( $ys_op_settings, [ 'setting_key' => $ys_op_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		if ( is_array( $ys_op_row ) ) {
			$wpdb->insert( $ys_op_settings, $ys_op_row ); // phpcs:ignore WordPress.DB
		}
	}
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
	$ys_op_secrets = [];
}

echo "\n{$ys_op_pass} passed, {$ys_op_fail} failed\n";
exit( $ys_op_fail > 0 ? 1 : 0 );
