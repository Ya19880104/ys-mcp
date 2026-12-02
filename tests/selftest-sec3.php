<?php
/**
 * YS MCP 自我測試：0.2.0-beta.2 安全審查修正（sec3）
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-sec3.php
 *
 * 1 核准鎖執行時也檢查（grants.set_by；舊資料當 self）；2 遷移：administrator 以外一律個人設定、版本先寫、重跑只補不擴大；
 * 3 代理 created_by／disabled_by（管理員停用的本人不能重新啟用；不是本人建立的只能收緊 IP 與到期日）；
 * 5 精靈能力（唯讀只給讀取類、寫入能力附理由、刪除類只給破壞性、第三方白名單、操作者要有全部能力）；
 * 6 政策收回時名下代理的核准單關閉、OAuth 權杖撤銷；7 「永遠要核准」的工具本人一律不能核准。
 * （4 專用帳號的迴路工作階段標記在 selftest-assistant.php。）
 *
 * 自己建立、自己清理（finally）：
 * - 使用者 ysmcpe2e-s3- 開頭；名稱 ysmcpe2e-s3- 開頭的代理（連同授權、核准單、OAuth 權杖、這些代理的稽核列）；
 * - 標題 ysmcpe2e-s3- 開頭的文章（永久刪除）；測試用的第三方 ability ysmcpe2e-test/*（取消註冊）；
 * - 設定表 access_policy、approval_rules、quick_create_enabled、policy_version 先備份原始列，結束時逐列還原；
 * - $_POST、$_REQUEST 結束時清空；測試用的 filter 結束時拿掉。
 * 每項印 PASS／FAIL；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSConnectAjax;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Agents\YSQuickCreate;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSPolicyMigration;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\YSAbilityPolicy;

require_once ABSPATH . 'wp-admin/includes/user.php';

$ys_s3_fail = 0;
$ys_s3_pass = 0;
$ys_s3_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$ys_s3_fail, &$ys_s3_pass ): void {
	if ( $ok ) {
		++$ys_s3_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_s3_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? "  ({$extra})" : '' ) . "\n";
	}
};

global $wpdb;
$ys_s3_settings = YSTableMaker::table( 'settings' );
$ys_s3_keys     = [ 'access_policy', 'approval_rules', 'quick_create_enabled', 'policy_version' ];
$ys_s3_backup   = [];
foreach ( $ys_s3_keys as $ys_s3_k ) {
	$ys_s3_backup[ $ys_s3_k ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ys_s3_settings} WHERE setting_key = %s", $ys_s3_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
$ys_s3_role_existed = null !== get_role( \YangSheep\MCP\Agents\YSAssistantAccount::ROLE );
$ys_s3_users   = [];
$ys_s3_agents  = [];
$ys_s3_posts   = [];
$ys_s3_probes  = [];
$ys_s3_prev    = get_current_user_id();
$ys_s3_filters = [];

$ys_s3_mkuser = static function ( string $login, string $role ) use ( &$ys_s3_users ): int {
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
	$ys_s3_users[] = (int) $id;
	return (int) $id;
};
$ys_s3_mkagent = static function ( string $name, int $user_id, int $by ) use ( &$ys_s3_agents ): int {
	$r = YSAgentRepository::create( [ 'name' => $name, 'user_id' => $user_id ], $by );
	if ( is_wp_error( $r ) ) {
		echo 'FAIL  建立測試代理 ' . $name . '：' . $r->get_error_message() . "\n";
		exit( 1 );
	}
	$ys_s3_agents[] = (int) $r[0];
	return (int) $r[0];
};
$ys_s3_last_audit = static function ( int $agent_id ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT error_code FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d ORDER BY id DESC LIMIT 1', $agent_id ) ); // phpcs:ignore WordPress.DB
};
// 呼叫「連線 AI 助理」的 AJAX handler：攔下 wp_die、收回 JSON。
$ys_s3_die = static function () {
	return static function () {
		throw new \RuntimeException( 'ys-s3-die' );
	};
};
$ys_s3_ajax = static function ( string $method, array $post, int $as ) use ( $ys_s3_die ): array {
	wp_set_current_user( $as );
	$_POST    = $post + [ 'nonce' => wp_create_nonce( YSConnectPage::NONCE_ACTION ) ];
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $ys_s3_die, PHP_INT_MAX );
	ob_start();
	try {
		YSConnectAjax::$method();
	} catch ( \RuntimeException $e ) {
		unset( $e );
	} finally {
		$out = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
		remove_filter( 'wp_die_ajax_handler', $ys_s3_die, PHP_INT_MAX );
		$_POST    = [];
		$_REQUEST = [];
	}
	$json = json_decode( $out, true );
	return is_array( $json ) ? $json : [ 'success' => null, 'raw' => $out ];
};
// 讓某個設定的寫入失敗（$wpdb->replace 走 query filter）。
$ys_s3_fail_write = static function ( string $key ) use ( &$ys_s3_filters ): callable {
	$table = YSTableMaker::table( 'settings' );
	$fn    = static function ( $query ) use ( $table, $key ) {
		if ( is_string( $query ) && 0 === stripos( ltrim( $query ), 'REPLACE INTO' ) && false !== strpos( $query, $table ) && false !== strpos( $query, "'" . $key . "'" ) ) {
			return 'SELECT * FROM ysmcpe2e_s3_no_such_table_x';
		}
		return $query;
	};
	add_filter( 'query', $fn, PHP_INT_MAX );
	$ys_s3_filters[] = [ 'query', $fn ];
	return $fn;
};

try {
	$ys_s3_adm = $ys_s3_mkuser( 'ysmcpe2e-s3-adm', 'administrator' );
	$ys_s3_ed  = $ys_s3_mkuser( 'ysmcpe2e-s3-ed', 'editor' );
	$ys_s3_ed2 = $ys_s3_mkuser( 'ysmcpe2e-s3-ed2', 'editor' );
	$ys_s3_ed3 = $ys_s3_mkuser( 'ysmcpe2e-s3-ed3', 'editor' ); // 沒有代理
	YSAccessPolicy::save( [ 'roles' => [ 'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ], 'editor' => [ 'presets' => [ 'content' ], 'tools' => [] ] ], 'users' => [] ] );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF ] );
	YSSettings::set( 'quick_create_enabled', 1 );

	// ── 0. 資料表 v6 ─────────────────────────────────────────
	$ys_s3_check( '資料表版本 6 以上（0.3.0-beta.1 起是 8，版本號在設定表）', (int) YSTableMaker::DB_VERSION >= 6 && YSTableMaker::DB_VERSION === YSTableMaker::stored_version() );
	$ys_s3_check( 'grants.set_by、agents.disabled_by 欄位都在', [] === YSTableMaker::missing_columns(), implode( ',', YSTableMaker::missing_columns() ) );

	// ── 1. 授權記錄設定者、執行時的核准鎖 ─────────────────────
	$ys_s3_a1 = $ys_s3_mkagent( 'ysmcpe2e-s3-lock', $ys_s3_ed, $ys_s3_adm );
	YSGrantRepository::set( $ys_s3_a1, 'ys-mcp/post-trash', 'auto' );
	$ys_s3_check( 'set 預設記成 self', YSGrantRepository::SET_BY_SELF === YSGrantRepository::set_by( $ys_s3_a1, 'ys-mcp/post-trash' ) );
	YSGrantRepository::replace( $ys_s3_a1, [ 'ys-mcp/post-trash' => 'auto', 'ys-mcp/posts-list' => 'auto' ], YSGrantRepository::SET_BY_ADMIN, [ 'ys-mcp/posts-list' ] );
	$ys_s3_check( '管理員儲存：畫面外保留的列（模式沒變）不蓋成 admin', YSGrantRepository::SET_BY_SELF === YSGrantRepository::set_by( $ys_s3_a1, 'ys-mcp/post-trash' ) );
	$ys_s3_check( '管理員儲存：畫面上的新列記成 admin', YSGrantRepository::SET_BY_ADMIN === YSGrantRepository::set_by( $ys_s3_a1, 'ys-mcp/posts-list' ) );
	YSGrantRepository::replace( $ys_s3_a1, [ 'ys-mcp/post-trash' => 'auto', 'ys-mcp/posts-list' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
	$ys_s3_check( '管理員儲存：畫面上模式沒變的列也記成 admin', YSGrantRepository::SET_BY_ADMIN === YSGrantRepository::set_by( $ys_s3_a1, 'ys-mcp/post-trash' ) );
	YSGrantRepository::replace( $ys_s3_a1, [ 'ys-mcp/post-trash' => 'auto', 'ys-mcp/posts-list' => 'auto' ], YSGrantRepository::SET_BY_SELF );
	$ys_s3_check( '本人儲存：模式沒變時保留管理員的設定', YSGrantRepository::SET_BY_ADMIN === YSGrantRepository::set_by( $ys_s3_a1, 'ys-mcp/post-trash' ) );
	YSGrantRepository::replace( $ys_s3_a1, [ 'ys-mcp/post-trash' => 'approval', 'ys-mcp/posts-list' => 'auto' ], YSGrantRepository::SET_BY_SELF );
	YSGrantRepository::replace( $ys_s3_a1, [ 'ys-mcp/post-trash' => 'auto', 'ys-mcp/posts-list' => 'auto' ], YSGrantRepository::SET_BY_SELF );
	$ys_s3_check( '本人改模式：記成 self', YSGrantRepository::SET_BY_SELF === YSGrantRepository::set_by( $ys_s3_a1, 'ys-mcp/post-trash' ) );
	$ys_s3_check( '沒有這筆授權時當 self', YSGrantRepository::SET_BY_SELF === YSGrantRepository::set_by( $ys_s3_a1, 'ys-mcp/no-such-tool' ) );

	$ys_s3_ctx = static function ( int $agent_id ): void {
		$row = YSAgentRepository::find( $agent_id );
		wp_set_current_user( (int) $row['user_id'] );
		YSRequestContext::set( $row, '127.0.0.1' );
	};
	$ys_s3_ctx( $ys_s3_a1 );
	$ys_s3_check( '核准鎖：編輯（只有管理員能核准）＋破壞性＋self 設的自動 → 鎖', YSToolCaller::approval_locked( 'ys-mcp/post-trash', YSAbilityPolicy::RISK_DESTRUCTIVE ) );
	$ys_s3_check( '核准鎖：寫入工具不鎖', ! YSToolCaller::approval_locked( 'ys-mcp/post-update', YSAbilityPolicy::RISK_WRITE ) );
	$ys_s3_post = wp_insert_post( [ 'post_title' => 'ysmcpe2e-s3-trash', 'post_status' => 'draft', 'post_author' => $ys_s3_ed ] );
	$ys_s3_posts[] = (int) $ys_s3_post;
	$ys_s3_res  = YSToolCaller::call( 1, [ 'name' => 'ys-mcp__post-trash', 'arguments' => [ 'post_id' => (int) $ys_s3_post ] ] );
	$ys_s3_check( 'tools/call：self 設的自動被改成開核准單（approval_required）、文章沒動', true === ( $ys_s3_res['result']['isError'] ?? null ) && 'approval_required' === $ys_s3_last_audit( $ys_s3_a1 ) && 'draft' === get_post_status( $ys_s3_post ), $ys_s3_last_audit( $ys_s3_a1 ) );
	YSApprovalRepository::close_for_agent( $ys_s3_a1, 'ysmcpe2e-s3 測試' );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF, 'editor' => YSApprovalRules::SELF ] );
	$ys_s3_ctx( $ys_s3_a1 );
	$ys_s3_check( '核准鎖：編輯改成本人可核准就不鎖', ! YSToolCaller::approval_locked( 'ys-mcp/post-trash', YSAbilityPolicy::RISK_DESTRUCTIVE ) );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF ] );
	YSGrantRepository::replace( $ys_s3_a1, [ 'ys-mcp/post-trash' => 'auto', 'ys-mcp/posts-list' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
	$ys_s3_ctx( $ys_s3_a1 );
	$ys_s3_check( '核准鎖：管理員在系統設定設的自動不鎖', ! YSToolCaller::approval_locked( 'ys-mcp/post-trash', YSAbilityPolicy::RISK_DESTRUCTIVE ) );
	$ys_s3_res = YSToolCaller::call( 2, [ 'name' => 'ys-mcp__post-trash', 'arguments' => [ 'post_id' => (int) $ys_s3_post ] ] );
	$ys_s3_check( 'tools/call：管理員設的自動直接執行（測試文章進垃圾桶）', false === ( $ys_s3_res['result']['isError'] ?? null ) && 'trash' === get_post_status( $ys_s3_post ), wp_json_encode( $ys_s3_res ) );
	YSRequestContext::clear();
	wp_set_current_user( $ys_s3_prev );

	// 個人頁儲存：鎖住時本人不能把破壞性工具設成自動；管理員設的保留。
	YSGrantRepository::replace( $ys_s3_a1, [ 'ys-mcp/posts-list' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
	$ys_s3_r = $ys_s3_ajax( 'grants_save', [ 'agent_id' => $ys_s3_a1, 'grants' => [ 'ys-mcp/post-trash' => '1', 'ys-mcp/posts-list' => '1' ], 'modes' => [ 'ys-mcp/post-trash' => 'auto', 'ys-mcp/posts-list' => 'auto' ] ], $ys_s3_ed );
	$ys_s3_g = YSGrantRepository::for_agent( $ys_s3_a1 );
	$ys_s3_check( '個人頁：只有管理員能核准的人送自動，破壞性工具存成要核准、記成 self', true === ( $ys_s3_r['success'] ?? null ) && 'approval' === ( $ys_s3_g['ys-mcp/post-trash'] ?? '' ) && YSGrantRepository::SET_BY_SELF === YSGrantRepository::set_by( $ys_s3_a1, 'ys-mcp/post-trash' ), wp_json_encode( $ys_s3_r ) );
	YSGrantRepository::replace( $ys_s3_a1, [ 'ys-mcp/post-trash' => 'auto', 'ys-mcp/posts-list' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
	$ys_s3_ajax( 'grants_save', [ 'agent_id' => $ys_s3_a1, 'grants' => [ 'ys-mcp/post-trash' => '1', 'ys-mcp/posts-list' => '1' ], 'modes' => [ 'ys-mcp/post-trash' => 'approval', 'ys-mcp/posts-list' => 'auto' ] ], $ys_s3_ed );
	$ys_s3_g = YSGrantRepository::for_agent( $ys_s3_a1 );
	$ys_s3_check( '個人頁：管理員設的破壞性自動，本人儲存時原樣保留', 'auto' === ( $ys_s3_g['ys-mcp/post-trash'] ?? '' ) && YSGrantRepository::SET_BY_ADMIN === YSGrantRepository::set_by( $ys_s3_a1, 'ys-mcp/post-trash' ) );

	// ── 7. 永遠要核准的工具：本人一律不能核准 ─────────────────
	$ys_s3_check( '永遠要核准：option-update 只有管理員能核准', YSApprovalRules::admin_only_ability( 'ys-mcp/option-update' ) );
	$ys_s3_check( '永遠要核准：post-trash 不在清單', ! YSApprovalRules::admin_only_ability( 'ys-mcp/post-trash' ) );
	$ys_s3_check( '管理員本人也不能核准永遠要核准的單', ! YSApprovalRules::can_self_approve_ability( $ys_s3_adm, 'ys-mcp/option-update' ) && YSApprovalRules::can_self_approve_ability( $ys_s3_adm, 'ys-mcp/post-trash' ) );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF, 'editor' => YSApprovalRules::SELF ] );
	$ys_s3_mkappr = static function ( int $agent_id, int $user_id, string $ability ): int {
		return YSApprovalRepository::create(
			[
				'agent_id'      => $agent_id,
				'user_id'       => $user_id,
				'ability'       => $ability,
				'risk'          => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'input_hash'    => hash( 'sha256', 'ysmcpe2e-s3-' . $ability . wp_generate_password( 8, false ) ),
				'input_preview' => '{"ysmcpe2e":"s3"}',
			],
			1
		);
	};
	$ys_s3_ap1 = $ys_s3_mkappr( $ys_s3_a1, $ys_s3_ed, 'ys-mcp/option-update' );
	$ys_s3_r   = $ys_s3_ajax( 'approval_decide', [ 'approval_id' => $ys_s3_ap1, 'decision' => 'approve' ], $ys_s3_ed );
	$ys_s3_check( '個人頁：本人可核准的角色也不能核准永遠要核准的單', false === ( $ys_s3_r['success'] ?? null ) && YSApprovalRepository::STATUS_PENDING === ( YSApprovalRepository::find( $ys_s3_ap1 )['status'] ?? '' ), wp_json_encode( $ys_s3_r ) );
	$ys_s3_r = $ys_s3_ajax( 'approval_decide', [ 'approval_id' => $ys_s3_ap1, 'decision' => 'reject' ], $ys_s3_ed );
	$ys_s3_check( '個人頁：永遠要核准的單本人仍可以拒絕', true === ( $ys_s3_r['success'] ?? null ) && YSApprovalRepository::STATUS_REJECTED === ( YSApprovalRepository::find( $ys_s3_ap1 )['status'] ?? '' ) );
	$ys_s3_ap2 = $ys_s3_mkappr( $ys_s3_a1, $ys_s3_ed, 'ys-mcp/post-trash' );
	$ys_s3_r   = $ys_s3_ajax( 'approval_decide', [ 'approval_id' => $ys_s3_ap2, 'decision' => 'approve' ], $ys_s3_ed );
	$ys_s3_check( '個人頁：一般破壞性工具，本人可核准的角色照常核准', true === ( $ys_s3_r['success'] ?? null ) && YSApprovalRepository::STATUS_APPROVED === ( YSApprovalRepository::find( $ys_s3_ap2 )['status'] ?? '' ), wp_json_encode( $ys_s3_r ) );
	YSApprovalRepository::close_for_agent( $ys_s3_a1, 'ysmcpe2e-s3 測試' );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF ] );

	// ── 3. created_by／disabled_by ─────────────────────────────
	$ys_s3_own   = $ys_s3_mkagent( 'ysmcpe2e-s3-own', $ys_s3_ed, $ys_s3_ed );
	$ys_s3_given = $ys_s3_mkagent( 'ysmcpe2e-s3-given', $ys_s3_ed, $ys_s3_adm );
	$ys_s3_check( '本人建立的代理：不限收緊', ! YSAgentRepository::owner_tighten_only( YSAgentRepository::find( $ys_s3_own ) ) );
	$ys_s3_check( '管理員替他建立的代理：只能收緊', YSAgentRepository::owner_tighten_only( YSAgentRepository::find( $ys_s3_given ) ) );
	$ys_s3_base = [ 'expires_at' => '2030-06-30 15:59:59', 'ip_allowlist' => "203.0.113.0/24\n198.51.100.7" ];
	$ys_s3_cases = [
		'到期日提前（收緊）'              => [ [ 'expires_at' => '2030-01-01 15:59:59' ], true ],
		'到期日延後（放寬）'              => [ [ 'expires_at' => '2031-01-01 15:59:59' ], false ],
		'取消到期日（放寬）'              => [ [ 'expires_at' => null ], false ],
		'IP 刪掉一項（收緊）'             => [ [ 'ip_allowlist' => '198.51.100.7' ], true ],
		'IP 改成網段內單一位址（收緊）'   => [ [ 'ip_allowlist' => '203.0.113.9' ], true ],
		'IP 加新位址（放寬）'             => [ [ 'ip_allowlist' => "198.51.100.7\n192.0.2.1" ], false ],
		'IP 換成更大的網段（放寬）'       => [ [ 'ip_allowlist' => '203.0.0.0/16' ], false ],
		'IP 清空（放寬）'                 => [ [ 'ip_allowlist' => '' ], false ],
	];
	foreach ( $ys_s3_cases as $ys_s3_label => [ $ys_s3_change, $ys_s3_ok ] ) {
		$ys_s3_why = YSAgentRepository::loosening( $ys_s3_base, array_merge( $ys_s3_base, $ys_s3_change ) );
		$ys_s3_check( "收緊判斷：{$ys_s3_label}", $ys_s3_ok === ( '' === $ys_s3_why ), $ys_s3_why );
	}
	$ys_s3_check( '收緊判斷：原本不限 IP、不會到期時怎麼設都算收緊', '' === YSAgentRepository::loosening( [ 'expires_at' => null, 'ip_allowlist' => '' ], [ 'expires_at' => '2030-01-01 00:00:00', 'ip_allowlist' => '192.0.2.1' ] ) );
	// 實際走個人頁 AJAX：管理員建立的代理，延後到期被拒、提前到期成功。
	$wpdb->update( YSTableMaker::table( 'agents' ), [ 'expires_at' => '2030-06-30 15:59:59', 'ip_allowlist' => '203.0.113.0/24' ], [ 'id' => $ys_s3_given ] ); // phpcs:ignore WordPress.DB
	$ys_s3_r = $ys_s3_ajax( 'agent_update', [ 'agent_id' => $ys_s3_given, 'name' => 'ysmcpe2e-s3-given', 'expires_at' => '2031-12-31', 'ip_allowlist' => '203.0.113.0/24' ], $ys_s3_ed );
	$ys_s3_check( '個人頁：管理員建立的代理延後到期被拒', false === ( $ys_s3_r['success'] ?? null ) && '2030-06-30 15:59:59' === (string) YSAgentRepository::find( $ys_s3_given )['expires_at'], wp_json_encode( $ys_s3_r ) );
	$ys_s3_r = $ys_s3_ajax( 'agent_update', [ 'agent_id' => $ys_s3_given, 'name' => 'ysmcpe2e-s3-given', 'expires_at' => '2030-01-15', 'ip_allowlist' => '203.0.113.5' ], $ys_s3_ed );
	$ys_s3_check( '個人頁：管理員建立的代理提前到期、縮小 IP 成功', true === ( $ys_s3_r['success'] ?? null ) && '203.0.113.5' === (string) YSAgentRepository::find( $ys_s3_given )['ip_allowlist'], wp_json_encode( $ys_s3_r ) );
	$ys_s3_r = $ys_s3_ajax( 'agent_update', [ 'agent_id' => $ys_s3_own, 'name' => 'ysmcpe2e-s3-own', 'expires_at' => '', 'ip_allowlist' => '' ], $ys_s3_ed );
	$ys_s3_check( '個人頁：本人建立的代理照常可以放寬', true === ( $ys_s3_r['success'] ?? null ), wp_json_encode( $ys_s3_r ) );

	YSAgentRepository::set_status( $ys_s3_given, YSAgentRepository::STATUS_DISABLED, $ys_s3_adm );
	$ys_s3_check( '管理員停用：記下 disabled_by', $ys_s3_adm === (int) YSAgentRepository::find( $ys_s3_given )['disabled_by'] );
	$ys_s3_r = $ys_s3_ajax( 'agent_status', [ 'agent_id' => $ys_s3_given, 'status' => 'active' ], $ys_s3_ed );
	$ys_s3_check( '個人頁：管理員停用的連線本人不能重新啟用', false === ( $ys_s3_r['success'] ?? null ) && YSAgentRepository::STATUS_DISABLED === YSAgentRepository::find( $ys_s3_given )['status'], wp_json_encode( $ys_s3_r ) );
	$ys_s3_ajax( 'agent_status', [ 'agent_id' => $ys_s3_given, 'status' => 'disabled' ], $ys_s3_ed );
	$ys_s3_check( '本人對已停用的再按停用，不會蓋掉管理員的 disabled_by', $ys_s3_adm === (int) YSAgentRepository::find( $ys_s3_given )['disabled_by'] );
	YSAgentRepository::set_status( $ys_s3_given, YSAgentRepository::STATUS_ACTIVE, $ys_s3_adm );
	$ys_s3_check( '重新啟用：disabled_by 清成 0', 0 === (int) YSAgentRepository::find( $ys_s3_given )['disabled_by'] );
	$ys_s3_r = $ys_s3_ajax( 'agent_status', [ 'agent_id' => $ys_s3_own, 'status' => 'disabled' ], $ys_s3_ed );
	$ys_s3_r = $ys_s3_ajax( 'agent_status', [ 'agent_id' => $ys_s3_own, 'status' => 'active' ], $ys_s3_ed );
	$ys_s3_check( '個人頁：本人自己停用的可以自己重新啟用', true === ( $ys_s3_r['success'] ?? null ) && YSAgentRepository::STATUS_ACTIVE === YSAgentRepository::find( $ys_s3_own )['status'], wp_json_encode( $ys_s3_r ) );
	YSAgentRepository::set_status( $ys_s3_own, YSAgentRepository::STATUS_DISABLED, 0 );
	$ys_s3_check( 'WP-CLI（沒有使用者）停用的，本人也不能重新啟用', ! YSAgentRepository::owner_can_enable( YSAgentRepository::find( $ys_s3_own ), $ys_s3_ed ) );
	YSAgentRepository::set_status( $ys_s3_own, YSAgentRepository::STATUS_ACTIVE, $ys_s3_adm );

	// ── 6. 政策收回：核准單關閉、OAuth 撤銷 ───────────────────
	$ys_s3_tok_issue = static function ( int $agent_id, int $user_id ): int {
		$t = YSTokenRepository::issue(
			[
				'family_id' => substr( hash( 'sha256', 'ysmcpe2e-s3' . wp_generate_password( 12, false ) ), 0, 32 ),
				'client_id' => 'ysmcpe2e-s3-client',
				'agent_id'  => $agent_id,
				'user_id'   => $user_id,
				'scope'     => 'mcp',
				'resource'  => '',
			]
		);
		return is_array( $t ) ? (int) $t['id'] : 0;
	};
	$ys_s3_active_tokens = static function ( int $agent_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'tokens' ) . ' WHERE agent_id = %d AND status = %s', $agent_id, YSTokenRepository::STATUS_ACTIVE ) ); // phpcs:ignore WordPress.DB
	};
	$ys_s3_a6  = $ys_s3_mkagent( 'ysmcpe2e-s3-revoke', $ys_s3_ed, $ys_s3_adm );
	$ys_s3_a6b = $ys_s3_mkagent( 'ysmcpe2e-s3-keep', $ys_s3_ed2, $ys_s3_adm );
	$ys_s3_tok_issue( $ys_s3_a6, $ys_s3_ed );
	$ys_s3_tok_issue( $ys_s3_a6b, $ys_s3_ed2 );
	$ys_s3_ap6  = $ys_s3_mkappr( $ys_s3_a6, $ys_s3_ed, 'ys-mcp/post-trash' );
	$ys_s3_ap6b = $ys_s3_mkappr( $ys_s3_a6b, $ys_s3_ed2, 'ys-mcp/post-trash' );
	$ys_s3_check( '（前置）兩個代理各有有效的 OAuth 權杖與待核准單', 1 === $ys_s3_active_tokens( $ys_s3_a6 ) && 1 === $ys_s3_active_tokens( $ys_s3_a6b ) && $ys_s3_ap6 > 0 && $ys_s3_ap6b > 0 );
	YSAccessPolicy::set_allowed( [ 'administrator' ], [ $ys_s3_ed2 ] );
	$ys_s3_check( 'set_allowed 收回編輯角色：失去資格的人 OAuth 權杖撤銷', 0 === $ys_s3_active_tokens( $ys_s3_a6 ) );
	$ys_s3_check( 'set_allowed 收回編輯角色：失去資格的人核准單關閉', YSApprovalRepository::STATUS_PENDING !== ( YSApprovalRepository::find( $ys_s3_ap6 )['status'] ?? '' ) );
	$ys_s3_check( '仍被允許（個人設定）的人不受影響', 1 === $ys_s3_active_tokens( $ys_s3_a6b ) && YSApprovalRepository::STATUS_PENDING === ( YSApprovalRepository::find( $ys_s3_ap6b )['status'] ?? '' ) );
	$ys_s3_check( '政策收回不刪代理、不刪授權', null !== YSAgentRepository::find( $ys_s3_a6 ) && YSAgentRepository::STATUS_ACTIVE === YSAgentRepository::find( $ys_s3_a6 )['status'] );
	YSAccessPolicy::remove_entry( 'user', (string) $ys_s3_ed2 );
	$ys_s3_check( 'remove_entry 拿掉個人設定：OAuth 權杖撤銷、核准單關閉', 0 === $ys_s3_active_tokens( $ys_s3_a6b ) && YSApprovalRepository::STATUS_PENDING !== ( YSApprovalRepository::find( $ys_s3_ap6b )['status'] ?? '' ) );
	$ys_s3_check( 'revoke_for_user 回傳處理的代理數', 1 <= YSAccessPolicy::revoke_for_user( $ys_s3_ed2 ) );

	// ── 2. 遷移：administrator 以外一律個人設定 ───────────────
	$ys_s3_mig = $ys_s3_mkagent( 'ysmcpe2e-s3-mig', $ys_s3_ed, $ys_s3_adm );
	YSGrantRepository::replace( $ys_s3_mig, [ 'ys-mcp/posts-list' => 'auto', 'ys-mcp/post-create' => 'auto' ] );
	YSAccessPolicy::save( [ 'roles' => [ 'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ] ], 'users' => [] ] );
	YSSettings::set( 'policy_version', 0 );
	$ys_s3_check( '遷移回傳成功', true === YSPolicyMigration::migrate() );
	$ys_s3_p = YSAccessPolicy::policy();
	$ys_s3_check( '遷移：不再把編輯角色整個加進政策', ! isset( $ys_s3_p['roles']['editor'] ) );
	$ys_s3_check( '遷移：有代理的編輯改加個人設定（上限＝代理授權）', isset( $ys_s3_p['users'][ $ys_s3_ed ] ) && [] === array_diff( [ 'ys-mcp/post-create', 'ys-mcp/posts-list' ], $ys_s3_p['users'][ $ys_s3_ed ]['tools'] ) );
	$ys_s3_check( '遷移：同角色沒有代理的人不會因此能用 MCP', ! YSAccessPolicy::user_allowed( $ys_s3_ed3 ) && ! isset( $ys_s3_p['users'][ $ys_s3_ed3 ] ) );
	$ys_s3_check( '遷移：administrator 角色仍是全部', [ 'all' ] === ( $ys_s3_p['roles']['administrator']['presets'] ?? null ) );
	$ys_s3_check( '遷移：policy_version＝1', 1 === (int) YSSettings::get( 'policy_version' ) );
	// 只補不擴大：收緊過的個人設定，重跑也不放寬。
	YSAccessPolicy::set_entry( 'user', (string) $ys_s3_ed, [ 'presets' => [ 'read' ], 'tools' => [] ] );
	YSSettings::set( 'policy_version', 0 );
	YSPolicyMigration::migrate();
	$ys_s3_check( '重跑只補不擴大：收緊過的個人設定不被放寬', [ 'read' ] === YSAccessPolicy::policy()['users'][ $ys_s3_ed ]['presets'] && [] === YSAccessPolicy::policy()['users'][ $ys_s3_ed ]['tools'] );
	// 版本寫不進去：整個不做（政策不動）。
	YSAccessPolicy::remove_entry( 'user', (string) $ys_s3_ed );
	YSSettings::set( 'policy_version', 0 );
	$ys_s3_before = YSAccessPolicy::policy();
	$wpdb->suppress_errors( true );
	$ys_s3_fn = $ys_s3_fail_write( 'policy_version' );
	$ys_s3_ok = YSPolicyMigration::migrate();
	remove_filter( 'query', $ys_s3_fn, PHP_INT_MAX );
	$wpdb->suppress_errors( false );
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
	$ys_s3_check( '版本寫不進去：遷移回 false、政策不動、版本仍是 0', false === $ys_s3_ok && $ys_s3_before === YSAccessPolicy::policy() && 0 === (int) YSSettings::get( 'policy_version' ) );
	// 政策寫不進去：版本改回 0、回 false。
	$wpdb->suppress_errors( true );
	$ys_s3_fn = $ys_s3_fail_write( 'access_policy' );
	$ys_s3_ok = YSPolicyMigration::migrate();
	remove_filter( 'query', $ys_s3_fn, PHP_INT_MAX );
	$wpdb->suppress_errors( false );
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
	$ys_s3_check( '政策寫不進去：遷移回 false、版本改回 0、政策不動', false === $ys_s3_ok && 0 === (int) YSSettings::get( 'policy_version' ) && $ys_s3_before === YSAccessPolicy::policy() );
	$ys_s3_check( '寫入恢復後重跑成功、補上個人設定', true === YSPolicyMigration::migrate() && isset( YSAccessPolicy::policy()['users'][ $ys_s3_ed ] ) );

	// ── 5. 精靈的能力 ─────────────────────────────────────────
	$ys_s3_read = YSToolScope::caps_for( YSToolScope::expand( [ 'presets' => [ 'read' ], 'tools' => [] ] ) );
	$ys_s3_bad  = array_values( array_filter( $ys_s3_read['caps'], static fn( string $c ): bool => ! YSToolScope::is_read_cap( $c ) ) );
	$ys_s3_check( '唯讀範圍：只給 read／read_private_* 類能力', [] === $ys_s3_bad, implode( ',', $ys_s3_bad ) );
	$ys_s3_check( '唯讀範圍：要 edit_posts 的讀取工具列為用不到、說明原因', isset( $ys_s3_read['unusable']['ys-mcp/posts-list'] ) && false !== strpos( $ys_s3_read['unusable']['ys-mcp/posts-list'], '唯讀' ) );
	$ys_s3_check( '唯讀範圍：只要 read 的工具照常用得到', in_array( 'ys-mcp/site-overview', $ys_s3_read['usable'], true ) );
	$ys_s3_w = YSToolScope::caps_for( [ 'ys-mcp/post-update', 'ys-mcp/posts-list' ] );
	$ys_s3_check( '寫入工具：給 edit_posts，理由指向 post-update', in_array( 'edit_posts', $ys_s3_w['caps'], true ) && false !== strpos( (string) ( $ys_s3_w['reasons']['edit_posts'] ?? '' ), 'ys-mcp__post-update' ) );
	$ys_s3_check( '寫入工具：不給刪除類能力', [] === array_values( array_filter( $ys_s3_w['caps'], static fn( string $c ): bool => 0 === strpos( $c, 'delete_' ) ) ) );
	$ys_s3_check( '寫入工具在範圍內時，要 edit_posts 的讀取工具也用得到', in_array( 'ys-mcp/posts-list', $ys_s3_w['usable'], true ) );
	$ys_s3_d = YSToolScope::caps_for( [ 'ys-mcp/post-trash' ] );
	$ys_s3_check( '破壞性工具：給刪除類能力', in_array( 'delete_posts', $ys_s3_d['caps'], true ) && in_array( 'delete_others_posts', $ys_s3_d['caps'], true ) );
	$ys_s3_c = YSToolScope::caps_for( YSToolScope::expand( [ 'presets' => [ 'content' ], 'tools' => [] ] ) );
	$ys_s3_noreason = array_values( array_filter( $ys_s3_c['caps'], static fn( string $c ): bool => '' === (string) ( $ys_s3_c['reasons'][ $c ] ?? '' ) ) );
	$ys_s3_check( '內容編輯範圍：每個能力都有理由', [] === $ys_s3_noreason, implode( ',', $ys_s3_noreason ) );
	$ys_s3_tools  = array_map( [ YSAbilityPolicy::class, 'tool_name' ], $ys_s3_c['usable'] );
	$ys_s3_orphan = [];
	foreach ( $ys_s3_c['reasons'] as $ys_s3_cap => $ys_s3_why ) {
		if ( 'read' === $ys_s3_cap ) {
			continue;
		}
		$ys_s3_hit = false;
		foreach ( $ys_s3_tools as $ys_s3_t ) {
			if ( 0 === strpos( (string) $ys_s3_why, $ys_s3_t . '（' ) ) {
				$ys_s3_hit = true;
				break;
			}
		}
		if ( ! $ys_s3_hit ) {
			$ys_s3_orphan[] = $ys_s3_cap;
		}
	}
	$ys_s3_check( '內容編輯範圍：每個能力的理由都指向範圍內用得到的工具', [] === $ys_s3_orphan, implode( ',', $ys_s3_orphan ) );
	$ys_s3_check( '內容編輯範圍：仍不含任何禁用能力', [] === array_intersect( YSToolScope::FORBIDDEN_CAPS, $ys_s3_c['caps'] ) );

	// 第三方工具：宣告的能力要在白名單。
	$ys_s3_cat = function_exists( 'wp_get_ability' ) && wp_get_ability( 'ys-mcp/posts-list' ) ? (string) wp_get_ability( 'ys-mcp/posts-list' )->get_category() : '';
	$ys_s3_reg = static function ( string $name, string $cap ) use ( $ys_s3_cat, &$ys_s3_probes ): bool {
		global $wp_current_filter;
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊這一個測試 ability 時模擬 hook 中
		try {
			$ok = wp_register_ability(
				$name,
				[
					'label'               => 'ysmcpe2e 能力測試',
					'description'         => 'ysmcpe2e 測試用，測完取消註冊。',
					'category'            => $ys_s3_cat,
					'execute_callback'    => static fn() => true,
					'permission_callback' => '__return_true',
					'meta'                => [
						'ys_capability' => $cap,
						'annotations'   => [
							'readonly'    => false,
							'destructive' => false,
						],
					],
				]
			);
		} finally {
			array_pop( $wp_current_filter );
		}
		if ( $ok ) {
			$ys_s3_probes[] = $name;
		}
		return (bool) $ok;
	};
	if ( '' !== $ys_s3_cat && $ys_s3_reg( 'ysmcpe2e-test/cap-themeopts', 'edit_theme_options' ) && $ys_s3_reg( 'ysmcpe2e-test/cap-edit', 'edit_posts' ) ) {
		$ys_s3_tp = YSToolScope::caps_for( [ 'ysmcpe2e-test/cap-themeopts', 'ysmcpe2e-test/cap-edit' ] );
		$ys_s3_check( '第三方：宣告不在白名單的能力（edit_theme_options）列為用不到', isset( $ys_s3_tp['unusable']['ysmcpe2e-test/cap-themeopts'] ) && ! in_array( 'edit_theme_options', $ys_s3_tp['caps'], true ) );
		$ys_s3_check( '第三方：白名單內的能力（edit_posts）照給、不加逐物件能力', in_array( 'ysmcpe2e-test/cap-edit', $ys_s3_tp['usable'], true ) && in_array( 'edit_posts', $ys_s3_tp['caps'], true ) && ! in_array( 'edit_others_posts', $ys_s3_tp['caps'], true ) );
	} else {
		$ys_s3_check( '第三方白名單：註冊測試 ability', false, '無法註冊測試 ability' );
	}
	$ys_s3_check( '第三方白名單：不含禁用能力、可以 filter 但禁用能力加不進去', ! in_array( 'manage_options', ( static function () {
		$add = static fn( $caps ) => array_merge( (array) $caps, [ 'manage_options' ] );
		add_filter( 'ys_mcp_assistant_third_party_caps', $add );
		$out = YSToolScope::third_party_caps();
		remove_filter( 'ys_mcp_assistant_third_party_caps', $add );
		return $out;
	} )(), true ) );

	// 精靈：操作者自己要有全部能力。
	$ys_s3_weak = $ys_s3_mkuser( 'ysmcpe2e-s3-weakadm', 'administrator' );
	$ys_s3_wu   = get_userdata( $ys_s3_weak );
	$ys_s3_wu->add_cap( 'edit_others_posts', false );
	$ys_s3_wz = YSQuickCreate::wizard( $ys_s3_weak, [ 'login' => 'ysmcpe2e-s3-bot1', 'agent_name' => 'ysmcpe2e-s3-bot1' ], [ 'presets' => [ 'content' ], 'tools' => [] ] );
	$ys_s3_check( '精靈：操作者沒有的能力（edit_others_posts）不能交出去', is_wp_error( $ys_s3_wz ) && 'ys_mcp_wizard_caps' === $ys_s3_wz->get_error_code() && false === get_user_by( 'login', 'ysmcpe2e-s3-bot1' ), is_wp_error( $ys_s3_wz ) ? $ys_s3_wz->get_error_code() : 'created' );
	if ( is_array( $ys_s3_wz ) ) {
		$ys_s3_users[]  = (int) $ys_s3_wz['user_id'];
		$ys_s3_agents[] = (int) $ys_s3_wz['agent_id'];
	}
	$ys_s3_wz = YSQuickCreate::wizard( $ys_s3_adm, [ 'login' => 'ysmcpe2e-s3-bot2', 'agent_name' => 'ysmcpe2e-s3-bot2' ], [ 'presets' => [ 'content' ], 'tools' => [] ] );
	$ys_s3_check( '精靈：能力都有的管理員照常建立，授權記成 admin', is_array( $ys_s3_wz ) && YSGrantRepository::SET_BY_ADMIN === YSGrantRepository::set_by( (int) $ys_s3_wz['agent_id'], 'ys-mcp/post-update' ), is_wp_error( $ys_s3_wz ) ? $ys_s3_wz->get_error_message() : '' );
	if ( is_array( $ys_s3_wz ) ) {
		$ys_s3_users[]  = (int) $ys_s3_wz['user_id'];
		$ys_s3_agents[] = (int) $ys_s3_wz['agent_id'];
	}
} finally {
	foreach ( $ys_s3_filters as [ $ys_s3_hook, $ys_s3_fn ] ) {
		remove_filter( $ys_s3_hook, $ys_s3_fn, PHP_INT_MAX );
	}
	$wpdb->suppress_errors( false );
	$_POST    = [];
	$_REQUEST = [];
	YSRequestContext::clear();
	wp_set_current_user( $ys_s3_prev );
	foreach ( $ys_s3_probes as $ys_s3_name ) {
		if ( function_exists( 'wp_unregister_ability' ) ) {
			wp_unregister_ability( $ys_s3_name );
		}
	}
	foreach ( array_unique( $ys_s3_posts ) as $ys_s3_pid ) {
		$ys_s3_post_obj = get_post( $ys_s3_pid );
		if ( $ys_s3_post_obj && 0 === strpos( (string) $ys_s3_post_obj->post_title, 'ysmcpe2e-s3-' ) ) {
			wp_delete_post( $ys_s3_pid, true );
		}
	}
	foreach ( array_unique( $ys_s3_agents ) as $ys_s3_id ) {
		$ys_s3_row = YSAgentRepository::find( $ys_s3_id );
		if ( $ys_s3_row && 0 === strpos( (string) $ys_s3_row['name'], 'ysmcpe2e-s3-' ) ) {
			YSAgentRepository::revoke( $ys_s3_id );
			YSAgentRepository::delete( $ys_s3_id );
			YSTokenRepository::delete_for_agent( $ys_s3_id );
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $ys_s3_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $ys_s3_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	foreach ( array_unique( $ys_s3_users ) as $ys_s3_uid ) {
		$ys_s3_u = get_userdata( $ys_s3_uid );
		if ( $ys_s3_u && 0 === strpos( (string) $ys_s3_u->user_login, 'ysmcpe2e-s3-' ) ) {
			wp_delete_user( $ys_s3_uid );
		}
	}
	if ( ! $ys_s3_role_existed && [] === \YangSheep\MCP\Agents\YSAssistantAccount::all() ) {
		remove_role( \YangSheep\MCP\Agents\YSAssistantAccount::ROLE );
	}
	foreach ( $ys_s3_backup as $ys_s3_k => $ys_s3_row ) {
		$wpdb->delete( $ys_s3_settings, [ 'setting_key' => $ys_s3_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		if ( is_array( $ys_s3_row ) ) {
			$wpdb->insert( $ys_s3_settings, $ys_s3_row ); // phpcs:ignore WordPress.DB
		}
	}
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
}

echo "\n{$ys_s3_pass} passed, {$ys_s3_fail} failed\n";
exit( $ys_s3_fail > 0 ? 1 : 0 );
