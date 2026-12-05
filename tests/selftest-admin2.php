<?php
/**
 * YS MCP 自我測試：後台改版（admin-v2，0.2.0-beta.2）——存取政策、權限上限、閘門、核准規則、遷移、快速建立、專用帳號
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-admin2.php
 *
 * 自己建立、自己清理（finally）：
 * - 使用者 ysmcpadm-st-ed（編輯）、ysmcpadm-st-au（作者）、ysmcpadm-st-adm（管理員）、精靈建立的 ysmcpadm-st-bot；
 * - 名稱 ysmcpadm-st- 開頭的代理（連同授權、核准單、這些代理的稽核列）；
 * - 設定表的 access_policy、approval_rules、quick_create_enabled、policy_version 先備份原始列，結束時逐列還原（原本沒有就刪掉）。
 * 每項印 PASS／FAIL；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSAssistantAccount;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Agents\YSQuickCreate;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSPolicyMigration;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;

require_once ABSPATH . 'wp-admin/includes/user.php';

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

foreach ( [ YSAccessPolicy::class, YSToolScope::class, YSApprovalRules::class, YSPolicyMigration::class, YSAssistantAccount::class, YSQuickCreate::class ] as $ys_mcp_class ) {
	if ( ! class_exists( $ys_mcp_class ) ) {
		echo "FAIL  類別不存在：{$ys_mcp_class}\n";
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
$ys_mcp_users  = [];
$ys_mcp_agents = [];
$ys_mcp_prev   = get_current_user_id();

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

$ys_mcp_mkagent = static function ( string $name, int $user_id ) use ( &$ys_mcp_agents ): int {
	$r = YSAgentRepository::create( [ 'name' => $name, 'user_id' => $user_id ], 0 );
	if ( is_wp_error( $r ) ) {
		echo 'FAIL  建立測試代理 ' . $name . '：' . $r->get_error_message() . "\n";
		exit( 1 );
	}
	$ys_mcp_agents[] = (int) $r[0];
	return (int) $r[0];
};

try {
	$ys_mcp_ed  = $ys_mcp_mkuser( 'ysmcpadm-st-ed', 'editor' );
	$ys_mcp_au  = $ys_mcp_mkuser( 'ysmcpadm-st-au', 'author' );
	$ys_mcp_adm = $ys_mcp_mkuser( 'ysmcpadm-st-adm', 'administrator' );

	// 從已知狀態開始：只有管理員、全部。
	YSAccessPolicy::save( [ 'roles' => [ 'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ] ], 'users' => [] ] );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF ] );

	// ── 1. 清理規則 ─────────────────────────────────────
	$ys_mcp_n = YSAccessPolicy::normalize_policy(
		[
			'roles' => [
				'editor'     => [ 'presets' => [ 'content', 'bogus', 'content' ], 'tools' => [ 'ys-mcp/posts-list', 'bad name', 'ys-mcp/posts-list' ] ],
				'Bad Role!!' => [ 'presets' => [ 'all' ] ],
			],
			'users' => [ '12' => [ 'presets' => [ 'seo' ] ], 'abc' => [ 'presets' => [ 'all' ] ], '-3' => [] ],
		]
	);
	$ys_mcp_check( '清理：不認得的組合丟掉、去重', [ 'content' ] === $ys_mcp_n['roles']['editor']['presets'] );
	$ys_mcp_check( '清理：格式不對的工具丟掉、去重', [ 'ys-mcp/posts-list' ] === $ys_mcp_n['roles']['editor']['tools'] );
	$ys_mcp_check( '清理：不合法的角色鍵丟掉', ! isset( $ys_mcp_n['roles']['Bad Role!!'] ) && 1 === count( $ys_mcp_n['roles'] ) );
	$ys_mcp_check( '清理：使用者鍵只收正整數', [ 12 ] === array_keys( $ys_mcp_n['users'] ) );

	// ── 2. 允許與 ys_mcp_connect（即時、不寫進角色） ─────
	$ys_mcp_check( '編輯預設不被允許', ! YSAccessPolicy::user_allowed( $ys_mcp_ed ) );
	$ys_mcp_check( '編輯預設沒有 ys_mcp_connect', ! user_can( $ys_mcp_ed, YSAccessPolicy::CAP ) );
	$ys_mcp_check( '管理員預設被允許', YSAccessPolicy::user_allowed( $ys_mcp_adm ) && user_can( $ys_mcp_adm, YSAccessPolicy::CAP ) );
	YSAccessPolicy::set_allowed( [ 'administrator', 'editor' ], [] );
	$ys_mcp_check( '加入編輯角色後立即允許', YSAccessPolicy::user_allowed( $ys_mcp_ed ) && user_can( $ys_mcp_ed, YSAccessPolicy::CAP ) );
	$ys_mcp_check( '新加入的角色預設上限＝唯讀', [ 'read' ] === ( YSAccessPolicy::ceiling( $ys_mcp_ed )['presets'] ?? null ) );
	$ys_mcp_check( 'ys_mcp_connect 沒寫進角色資料庫', ! get_role( 'editor' )->has_cap( YSAccessPolicy::CAP ) );
	YSAccessPolicy::set_allowed( [ 'administrator' ], [] );
	$ys_mcp_check( '拿掉編輯角色後立即收回', ! YSAccessPolicy::user_allowed( $ys_mcp_ed ) && ! user_can( $ys_mcp_ed, YSAccessPolicy::CAP ) );
	YSAccessPolicy::set_allowed( [ 'administrator' ], [ $ys_mcp_au ] );
	$ys_mcp_check( '指定使用者（作者）被允許、其他作者不受影響', YSAccessPolicy::user_allowed( $ys_mcp_au ) && ! YSAccessPolicy::user_allowed( $ys_mcp_ed ) );

	// ── 3. 預設組合 ─────────────────────────────────────
	$ys_mcp_ab = static fn( string $n ) => function_exists( 'wp_get_ability' ) ? wp_get_ability( $n ) : null;
	$ys_mcp_check( '唯讀含 posts-list', YSToolScope::preset_matches( 'read', $ys_mcp_ab( 'ys-mcp/posts-list' ) ) );
	$ys_mcp_check( '唯讀不含 post-update', ! YSToolScope::preset_matches( 'read', $ys_mcp_ab( 'ys-mcp/post-update' ) ) );
	$ys_mcp_check( '內容編輯含 post-update、post-trash', YSToolScope::preset_matches( 'content', $ys_mcp_ab( 'ys-mcp/post-update' ) ) && YSToolScope::preset_matches( 'content', $ys_mcp_ab( 'ys-mcp/post-trash' ) ) );
	$ys_mcp_check( '內容編輯不含 option-update、cache-flush', ! YSToolScope::preset_matches( 'content', $ys_mcp_ab( 'ys-mcp/option-update' ) ) && ! YSToolScope::preset_matches( 'content', $ys_mcp_ab( 'ys-mcp/cache-flush' ) ) );
	$ys_mcp_check( 'SEO 含 post-update、不含 post-trash', YSToolScope::preset_matches( 'seo', $ys_mcp_ab( 'ys-mcp/post-update' ) ) && ! YSToolScope::preset_matches( 'seo', $ys_mcp_ab( 'ys-mcp/post-trash' ) ) );
	$ys_mcp_check( '全部含 option-update', YSToolScope::preset_matches( 'all', $ys_mcp_ab( 'ys-mcp/option-update' ) ) );
	if ( $ys_mcp_ab( 'ys-mcp/yscart-orders-list' ) || $ys_mcp_ab( 'ys-mcp/woocommerce-orders-list' ) ) {
		$ys_mcp_store = $ys_mcp_ab( 'ys-mcp/yscart-orders-list' ) ?: $ys_mcp_ab( 'ys-mcp/woocommerce-orders-list' );
		$ys_mcp_check( '商店管理組合可用（有商店工具包）', isset( YSToolScope::presets()['store'] ) );
		$ys_mcp_check( '商店管理含商店的訂單工具', YSToolScope::preset_matches( 'store', $ys_mcp_store ) );
		$ys_mcp_check( '內容編輯不含商店的寫入工具', ! YSToolScope::preset_matches( 'content', $ys_mcp_ab( 'ys-mcp/yscart-order-status-update' ) ?: $ys_mcp_ab( 'ys-mcp/woocommerce-order-status-update' ) ) );
	}
	$ys_mcp_check( '逐一勾選的工具算在上限內', YSToolScope::covers( [ 'presets' => [], 'tools' => [ 'ys-mcp/option-get' ] ], 'ys-mcp/option-get' ) );
	$ys_mcp_check( '空上限什麼都不含', ! YSToolScope::covers( [ 'presets' => [], 'tools' => [] ], 'ys-mcp/posts-list' ) );

	// ── 4. 聯集、過濾、拒絕原因 ─────────────────────────
	YSAccessPolicy::save(
		[
			'roles' => [
				'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ],
				'editor'        => [ 'presets' => [ 'read' ], 'tools' => [] ],
			],
			'users' => [ $ys_mcp_ed => [ 'presets' => [ 'seo' ], 'tools' => [ 'ys-mcp/post-trash' ] ] ],
		]
	);
	$ys_mcp_c = YSAccessPolicy::ceiling( $ys_mcp_ed );
	$ys_mcp_check( '角色＋個人設定取聯集', is_array( $ys_mcp_c ) && [ 'read', 'seo' ] === $ys_mcp_c['presets'] && [ 'ys-mcp/post-trash' ] === $ys_mcp_c['tools'] );
	$ys_mcp_grants = [ 'ys-mcp/posts-list' => 'auto', 'ys-mcp/post-update' => 'auto', 'ys-mcp/post-trash' => 'approval', 'ys-mcp/option-update' => 'approval' ];
	$ys_mcp_f      = YSAccessPolicy::filter_grants( $ys_mcp_ed, $ys_mcp_grants );
	$ys_mcp_check( '過濾：上限內的留下', isset( $ys_mcp_f['ys-mcp/posts-list'], $ys_mcp_f['ys-mcp/post-update'], $ys_mcp_f['ys-mcp/post-trash'] ) );
	$ys_mcp_check( '過濾：超出上限的拿掉', ! isset( $ys_mcp_f['ys-mcp/option-update'] ) );
	$ys_mcp_check( '拒絕原因：工具超出上限', YSAccessPolicy::DENY_TOOL === YSAccessPolicy::deny_code( $ys_mcp_ed, 'ys-mcp/option-update' ) );
	$ys_mcp_check( '拒絕原因：上限內沒有原因', '' === YSAccessPolicy::deny_code( $ys_mcp_ed, 'ys-mcp/post-update' ) );
	$ys_mcp_check( '拒絕原因：帳號不在政策', YSAccessPolicy::DENY_USER === YSAccessPolicy::deny_code( $ys_mcp_au, 'ys-mcp/posts-list' ) );
	$ys_mcp_check( '不在政策的帳號授權全部拿掉', [] === YSAccessPolicy::filter_grants( $ys_mcp_au, $ys_mcp_grants ) );
	$ys_mcp_sel = YSAccessPolicy::selectable_tools( $ys_mcp_ed );
	$ys_mcp_check( '可勾選：上限 ∩ 自己的能力（有 post-update）', isset( $ys_mcp_sel['ys-mcp/post-update'] ) );
	$ys_mcp_check( '可勾選：沒有超出上限的 option-update', ! isset( $ys_mcp_sel['ys-mcp/option-update'] ) );
	YSAccessPolicy::save(
		[
			'roles' => [
				'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ],
				'editor'        => [ 'presets' => [ 'all' ], 'tools' => [] ],
			],
			'users' => [],
		]
	);
	$ys_mcp_sel = YSAccessPolicy::selectable_tools( $ys_mcp_ed );
	$ys_mcp_check( '上限全部也不超過 WP 能力（編輯沒有 option-get）', ! isset( $ys_mcp_sel['ys-mcp/option-get'] ) && isset( $ys_mcp_sel['ys-mcp/posts-list'] ) );

	// ── 5. 閘門（YSRequestContext → tools/list、tools/call） ─
	$ys_mcp_agent = $ys_mcp_mkagent( 'ysmcpadm-st-gate', $ys_mcp_ed );
	YSGrantRepository::replace( $ys_mcp_agent, [ 'ys-mcp/posts-list' => 'auto', 'ys-mcp/post-update' => 'auto', 'ys-mcp/option-get' => 'auto' ] );
	YSAccessPolicy::save(
		[
			'roles' => [
				'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ],
				'editor'        => [ 'presets' => [ 'read' ], 'tools' => [] ],
			],
			'users' => [],
		]
	);
	$ys_mcp_set_ctx = static function ( int $agent_id ): void {
		$row = YSAgentRepository::find( $agent_id );
		wp_set_current_user( (int) $row['user_id'] );
		YSRequestContext::set( $row, '127.0.0.1' );
	};
	$ys_mcp_set_ctx( $ys_mcp_agent );
	$ys_mcp_names = array_column( YSToolCatalog::list_tools(), 'name' );
	$ys_mcp_check( 'tools/list：唯讀上限只列 posts-list', in_array( 'ys-mcp__posts-list', $ys_mcp_names, true ) && ! in_array( 'ys-mcp__post-update', $ys_mcp_names, true ) );
	$ys_mcp_check( 'raw_grants 保留原始授權', isset( YSRequestContext::raw_grants()['ys-mcp/post-update'] ) );
	$ys_mcp_res = YSToolCaller::call( 1, [ 'name' => 'ys-mcp__post-update', 'arguments' => [ 'post_id' => 1, 'title' => 'x' ] ] );
	$ys_mcp_code = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT error_code FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d ORDER BY id DESC LIMIT 1', $ys_mcp_agent ) ); // phpcs:ignore WordPress.DB
	$ys_mcp_check( 'tools/call 超出上限：工具錯誤、稽核 policy_tool_denied', true === ( $ys_mcp_res['result']['isError'] ?? null ) && YSAccessPolicy::DENY_TOOL === $ys_mcp_code, $ys_mcp_code );
	// 政策放寬：同一個代理立即拿到工具（新請求）。
	YSAccessPolicy::set_entry( 'role', 'editor', [ 'presets' => [ 'content' ], 'tools' => [] ] );
	$ys_mcp_set_ctx( $ys_mcp_agent );
	$ys_mcp_names = array_column( YSToolCatalog::list_tools(), 'name' );
	$ys_mcp_check( '放寬上限後立即列出 post-update', in_array( 'ys-mcp__post-update', $ys_mcp_names, true ) );
	$ys_mcp_check( '上限內但沒有 WP 能力的 option-get 仍不列', ! in_array( 'ys-mcp__option-get', $ys_mcp_names, true ) );
	// 收回整個角色：代理還在、工具立即消失、稽核 policy_user_denied。
	YSAccessPolicy::set_allowed( [ 'administrator' ], [] );
	$ys_mcp_set_ctx( $ys_mcp_agent );
	$ys_mcp_check( '收回角色後 tools/list 是空的', [] === YSToolCatalog::list_tools() );
	$ys_mcp_res  = YSToolCaller::call( 2, [ 'name' => 'ys-mcp__posts-list', 'arguments' => [] ] );
	$ys_mcp_code = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT error_code FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d ORDER BY id DESC LIMIT 1', $ys_mcp_agent ) ); // phpcs:ignore WordPress.DB
	$ys_mcp_check( 'tools/call 帳號不在政策：稽核 policy_user_denied', true === ( $ys_mcp_res['result']['isError'] ?? null ) && YSAccessPolicy::DENY_USER === $ys_mcp_code, $ys_mcp_code );
	$ys_mcp_check( '收回政策不刪代理、不刪授權', null !== YSAgentRepository::find( $ys_mcp_agent ) && 3 === YSGrantRepository::count_for_agent( $ys_mcp_agent ) );
	YSRequestContext::clear();
	wp_set_current_user( $ys_mcp_prev );

	// ── 6. 核准規則 ─────────────────────────────────────
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF ] );
	$ys_mcp_check( '預設：管理員可以核准自己的單', YSApprovalRules::can_self_approve( $ys_mcp_adm ) );
	$ys_mcp_check( '預設：編輯只有管理員能核准', ! YSApprovalRules::can_self_approve( $ys_mcp_ed ) );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF, 'editor' => YSApprovalRules::SELF ] );
	$ys_mcp_check( '編輯改成本人可核准', YSApprovalRules::can_self_approve( $ys_mcp_ed ) );
	$ys_mcp_check( '作者仍只有管理員能核准', ! YSApprovalRules::can_self_approve( $ys_mcp_au ) );
	$ys_mcp_check( '規則清理：不認得的值當 admin', YSApprovalRules::ADMIN === ( YSApprovalRules::normalize( [ 'author' => 'whatever' ] )['author'] ?? '' ) );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF ] );

	// ── 7. 遷移（可重入、不覆蓋收緊過的政策） ─────────────
	$ys_mcp_mig = $ys_mcp_mkagent( 'ysmcpadm-st-mig', $ys_mcp_au );
	YSGrantRepository::replace( $ys_mcp_mig, [ 'ys-mcp/posts-list' => 'auto', 'ys-mcp/post-create' => 'auto' ] );
	YSAccessPolicy::save( [ 'roles' => [ 'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ] ], 'users' => [] ] );
	YSSettings::set( 'policy_version', 0 );
	$ys_mcp_check( '遷移回傳成功', true === YSPolicyMigration::migrate() );
	$ys_mcp_pa = YSAccessPolicy::policy();
	$ys_mcp_check( '遷移：作者改加個人設定（不把整個角色加進政策）', ! isset( $ys_mcp_pa['roles']['author'] ) && isset( $ys_mcp_pa['users'][ $ys_mcp_au ] ) );
	$ys_mcp_check( '遷移：上限包含代理已授權的工具', isset( $ys_mcp_pa['users'][ $ys_mcp_au ] ) && [] === array_diff( [ 'ys-mcp/post-create', 'ys-mcp/posts-list' ], $ys_mcp_pa['users'][ $ys_mcp_au ]['tools'] ) );
	$ys_mcp_check( '遷移：管理員角色是全部', [ 'all' ] === ( $ys_mcp_pa['roles']['administrator']['presets'] ?? null ) );
	$ys_mcp_check( '遷移：policy_version＝1', 1 === (int) YSSettings::get( 'policy_version' ) );
	$ys_mcp_check( '遷移後代理照常可用（作者有 post-create）', isset( YSAccessPolicy::filter_grants( $ys_mcp_au, YSGrantRepository::for_agent( $ys_mcp_mig ) )['ys-mcp/post-create'] ) );
	// 管理員收緊後再跑一次：版本已是 1，不會加回去。
	YSAccessPolicy::set_allowed( [ 'administrator' ], [] );
	YSPolicyMigration::migrate();
	$ys_mcp_check( '遷移不重跑（收緊過的政策不被加回）', ! isset( YSAccessPolicy::policy()['users'][ $ys_mcp_au ] ) );
	// 中途失敗重跑（版本還是 0）：結果相同（聯集）。
	YSSettings::set( 'policy_version', 0 );
	YSPolicyMigration::migrate();
	$ys_mcp_once = YSAccessPolicy::policy();
	YSSettings::set( 'policy_version', 0 );
	YSPolicyMigration::migrate();
	$ys_mcp_check( '遷移可重入（跑兩次結果相同）', $ys_mcp_once === YSAccessPolicy::policy() );

	// ── 8. 精靈的能力計算 ───────────────────────────────
	$ys_mcp_caps = YSToolScope::caps_for( YSToolScope::expand( [ 'presets' => [ 'content' ], 'tools' => [] ] ) );
	$ys_mcp_check( '內容編輯範圍：有 edit_posts、edit_others_posts、upload_files', [] === array_diff( [ 'read', 'edit_posts', 'edit_others_posts', 'upload_files' ], $ys_mcp_caps['caps'] ) );
	$ys_mcp_check( '內容編輯範圍：不含任何禁用能力', [] === array_intersect( YSToolScope::FORBIDDEN_CAPS, $ys_mcp_caps['caps'] ) );
	$ys_mcp_all = YSToolScope::caps_for( YSToolScope::expand( [ 'presets' => [ 'all' ], 'tools' => [] ] ) );
	$ys_mcp_check( '全部範圍：仍不含任何禁用能力', [] === array_intersect( YSToolScope::FORBIDDEN_CAPS, $ys_mcp_all['caps'] ) );
	$ys_mcp_check( '全部範圍：要 manage_options 的工具列為用不到', isset( $ys_mcp_all['unusable']['ys-mcp/option-get'] ) );
	foreach ( [ 'manage_options', 'edit_users', 'promote_users', 'unfiltered_html', 'install_plugins', 'edit_plugins', 'edit_files' ] as $ys_mcp_cap ) {
		$ys_mcp_check( "禁用清單含 {$ys_mcp_cap}", in_array( $ys_mcp_cap, YSToolScope::FORBIDDEN_CAPS, true ) );
	}

	// ── 9. 專用帳號精靈 ─────────────────────────────────
	wp_set_current_user( $ys_mcp_adm );
	$ys_mcp_w = YSQuickCreate::wizard(
		$ys_mcp_adm,
		[
			'login'        => 'ysmcpadm-st-bot',
			'display_name' => 'ST 機器人',
			'agent_name'   => 'ysmcpadm-st-bot-agent',
		],
		[ 'presets' => [ 'content' ], 'tools' => [] ]
	);
	$ys_mcp_check( '精靈建立成功', is_array( $ys_mcp_w ), is_wp_error( $ys_mcp_w ) ? $ys_mcp_w->get_error_message() : '' );
	if ( is_array( $ys_mcp_w ) ) {
		$ys_mcp_users[]  = (int) $ys_mcp_w['user_id'];
		$ys_mcp_agents[] = (int) $ys_mcp_w['agent_id'];
		$ys_mcp_bot      = get_userdata( (int) $ys_mcp_w['user_id'] );
		$ys_mcp_role     = get_role( YSAssistantAccount::ROLE );
		$ys_mcp_check( '精靈：角色 ys_mcp_assistant 存在、只有 read', $ys_mcp_role && [ 'read' ] === array_keys( array_filter( $ys_mcp_role->capabilities ) ) );
		$ys_mcp_check( '精靈：帳號角色是 AI 助理', $ys_mcp_bot && in_array( YSAssistantAccount::ROLE, (array) $ys_mcp_bot->roles, true ) );
		$ys_mcp_bot_caps = array_keys( array_filter( (array) $ys_mcp_bot->allcaps ) );
		$ys_mcp_check( '精靈：帳號能力不含任何禁用能力', [] === array_intersect( YSToolScope::FORBIDDEN_CAPS, $ys_mcp_bot_caps ), implode( ',', array_intersect( YSToolScope::FORBIDDEN_CAPS, $ys_mcp_bot_caps ) ) );
		$ys_mcp_check( '精靈：帳號有內容編輯需要的 edit_others_posts', user_can( $ys_mcp_bot, 'edit_others_posts' ) );
		$ys_mcp_check( '精靈：帳號沒有 manage_options、edit_users', ! user_can( $ys_mcp_bot, 'manage_options' ) && ! user_can( $ys_mcp_bot, 'edit_users' ) );
		$ys_mcp_check( '精靈：帳號標記為專用帳號', YSAssistantAccount::is_assistant( (int) $ys_mcp_w['user_id'] ) );
		$ys_mcp_auth = apply_filters( 'authenticate', $ys_mcp_bot, 'ysmcpadm-st-bot', 'whatever' );
		$ys_mcp_check( '精靈：帳號不能登入（authenticate 回錯誤）', is_wp_error( $ys_mcp_auth ) );
		$ys_mcp_check( '精靈：不提供應用程式密碼', ! wp_is_application_passwords_available_for_user( $ys_mcp_bot ) );
		$ys_mcp_check( '精靈：信箱用保留網域', '.invalid' === substr( (string) $ys_mcp_bot->user_email, -8 ) );
		$ys_mcp_check( '精靈：代理綁專用帳號、有授權', (int) YSAgentRepository::find( (int) $ys_mcp_w['agent_id'] )['user_id'] === (int) $ys_mcp_w['user_id'] && YSGrantRepository::count_for_agent( (int) $ys_mcp_w['agent_id'] ) > 0 );
		$ys_mcp_check( '精靈：授權都在範圍內（沒有 option-update）', ! isset( YSGrantRepository::for_agent( (int) $ys_mcp_w['agent_id'] )['ys-mcp/option-update'] ) );
		$ys_mcp_check( '精靈：帳號加入存取政策', YSAccessPolicy::user_allowed( (int) $ys_mcp_w['user_id'] ) );
		$ys_mcp_check( '精靈：金鑰格式正確', is_string( $ys_mcp_w['key'] ) && 0 === strpos( $ys_mcp_w['key'], 'ysmcp_' ) );
		// 刪除：代理停用、政策拿掉、角色沒人用時移除；文章轉給操作者。
		$ys_mcp_post = wp_insert_post( [ 'post_title' => 'ysmcpadm-st-bot-post', 'post_status' => 'draft', 'post_author' => (int) $ys_mcp_w['user_id'] ] );
		$ys_mcp_del  = YSAssistantAccount::delete( (int) $ys_mcp_w['user_id'], $ys_mcp_adm );
		$ys_mcp_check( '刪除專用帳號成功', true === $ys_mcp_del, is_wp_error( $ys_mcp_del ) ? $ys_mcp_del->get_error_message() : '' );
		$ys_mcp_check( '刪除後帳號不在', false === get_userdata( (int) $ys_mcp_w['user_id'] ) );
		$ys_mcp_check( '刪除後代理停用、金鑰作廢', YSAgentRepository::STATUS_DISABLED === YSAgentRepository::find( (int) $ys_mcp_w['agent_id'] )['status'] && null === YSAgentRepository::find( (int) $ys_mcp_w['agent_id'] )['key_hash'] );
		$ys_mcp_check( '刪除後政策裡沒有這個帳號', ! isset( YSAccessPolicy::policy()['users'][ (int) $ys_mcp_w['user_id'] ] ) );
		$ys_mcp_check( '刪除後文章轉給操作者（沒被刪）', $ys_mcp_post && (int) get_post( $ys_mcp_post )->post_author === $ys_mcp_adm );
		if ( $ys_mcp_post ) {
			wp_delete_post( $ys_mcp_post, true );
		}
		$ys_mcp_check( '沒有專用帳號時角色移除', null === get_role( YSAssistantAccount::ROLE ) || [] !== YSAssistantAccount::all() );
	}
	$ys_mcp_check( '一般帳號不能用專用帳號刪除', is_wp_error( YSAssistantAccount::delete( $ys_mcp_ed, $ys_mcp_adm ) ) && false !== get_userdata( $ys_mcp_ed ) );
	$ys_mcp_bad = YSQuickCreate::wizard( $ys_mcp_adm, [ 'login' => 'ysmcpadm-st-ed', 'agent_name' => 'x' ], [ 'presets' => [ 'read' ], 'tools' => [] ] );
	$ys_mcp_check( '精靈：登入名已存在就拒絕', is_wp_error( $ys_mcp_bad ) );
	$ys_mcp_bad = YSQuickCreate::wizard( $ys_mcp_ed, [ 'login' => 'ysmcpadm-st-bot2', 'agent_name' => 'x' ], [ 'presets' => [ 'read' ], 'tools' => [] ] );
	$ys_mcp_check( '精靈：沒有 create_users 的人不能用', is_wp_error( $ys_mcp_bad ) && false === get_user_by( 'login', 'ysmcpadm-st-bot2' ) );

	// ── 10. 快速建立 ────────────────────────────────────
	YSAccessPolicy::save( [ 'roles' => [ 'administrator' => [ 'presets' => [ 'read' ], 'tools' => [] ] ], 'users' => [] ] );
	$ys_mcp_full = YSQuickCreate::full( $ys_mcp_adm, 'ysmcpadm-st-full' );
	$ys_mcp_check( '最高權限：建立成功', is_array( $ys_mcp_full ), is_wp_error( $ys_mcp_full ) ? $ys_mcp_full->get_error_message() : '' );
	if ( is_array( $ys_mcp_full ) ) {
		$ys_mcp_agents[] = (int) $ys_mcp_full['agent_id'];
		// 1.2.0：扣掉 YS MCP 封鎖的（例：Elementor 內附 MCP Adapter 註冊的 mcp-adapter/），快速建立本來就不給。
		$ys_mcp_registered = count( array_filter( function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : [], static fn( $a ) => ! \YangSheep\MCP\Tools\YSAbilityPolicy::is_blocked( (string) $a->get_name() ) ) );
		$ys_mcp_check( '最高權限：授權全部已註冊工具', YSGrantRepository::count_for_agent( (int) $ys_mcp_full['agent_id'] ) === $ys_mcp_registered, YSGrantRepository::count_for_agent( (int) $ys_mcp_full['agent_id'] ) . '/' . $ys_mcp_registered );
		$ys_mcp_check( '最高權限：綁目前管理員', (int) YSAgentRepository::find( (int) $ys_mcp_full['agent_id'] )['user_id'] === $ys_mcp_adm );
		$ys_mcp_check( '最高權限：管理員上限不是全部時自動補個人設定 all', in_array( 'all', YSAccessPolicy::ceiling( $ys_mcp_adm )['presets'] ?? [], true ) && true === $ys_mcp_full['policy_added'] );
		$ys_mcp_check( '最高權限：破壞性工具預設要核准', 'approval' === ( YSGrantRepository::for_agent( (int) $ys_mcp_full['agent_id'] )['ys-mcp/post-trash'] ?? '' ) );
	}
	$ys_mcp_check( '最高權限：非管理員不能用', is_wp_error( YSQuickCreate::full( $ys_mcp_ed, 'ysmcpadm-st-full2' ) ) );
	$ys_mcp_sc = YSQuickCreate::scoped( $ys_mcp_adm, $ys_mcp_ed, 'ysmcpadm-st-scoped', [ 'presets' => [ 'seo' ], 'tools' => [] ], true );
	$ys_mcp_check( '指定權限：建立成功', is_array( $ys_mcp_sc ), is_wp_error( $ys_mcp_sc ) ? $ys_mcp_sc->get_error_message() : '' );
	if ( is_array( $ys_mcp_sc ) ) {
		$ys_mcp_agents[] = (int) $ys_mcp_sc['agent_id'];
		$ys_mcp_g        = YSGrantRepository::for_agent( (int) $ys_mcp_sc['agent_id'] );
		$ys_mcp_check( '指定權限：有 post-update、沒有 post-trash', isset( $ys_mcp_g['ys-mcp/post-update'] ) && ! isset( $ys_mcp_g['ys-mcp/post-trash'] ) );
		$ys_mcp_check( '指定權限：只授權綁定帳號能力夠的（沒有 option-get）', ! isset( $ys_mcp_g['ys-mcp/option-get'] ) );
		$ys_mcp_check( '指定權限：帳號加入存取政策', YSAccessPolicy::user_allowed( $ys_mcp_ed ) && in_array( 'seo', YSAccessPolicy::ceiling( $ys_mcp_ed )['presets'], true ) );
	}
	$ys_mcp_check( '指定權限：低權限的人不能綁給管理員', is_wp_error( YSQuickCreate::scoped( $ys_mcp_ed, $ys_mcp_adm, 'x', [ 'presets' => [ 'read' ], 'tools' => [] ], false ) ) );
	YSSettings::set( 'quick_create_enabled', 0 );
	$ys_mcp_check( '關閉快速建立後最高權限被拒', is_wp_error( YSQuickCreate::full( $ys_mcp_adm, 'ysmcpadm-st-full3' ) ) );
	YSSettings::set( 'quick_create_enabled', 1 );

	// ── 11. OAuth 同意頁：只列政策允許的帳號自己的代理 ────
	YSAccessPolicy::save( [ 'roles' => [ 'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ] ], 'users' => [] ] );
	$ys_mcp_check( 'OAuth：不在政策的編輯看不到自己的代理', [] === \YangSheep\MCP\OAuth\YSAuthorizeEndpoint::agents_for( $ys_mcp_ed ) );
	YSAccessPolicy::set_allowed( [ 'administrator', 'editor' ], [] );
	$ys_mcp_oauth = \YangSheep\MCP\OAuth\YSAuthorizeEndpoint::agents_for( $ys_mcp_ed );
	$ys_mcp_check( 'OAuth：允許後只列自己的啟用代理', isset( $ys_mcp_oauth[ $ys_mcp_agent ] ) && [] === array_filter( $ys_mcp_oauth, static fn( $a ) => (int) $a['user_id'] !== $ys_mcp_ed ) );

	// ── 12. 刪除帳號時政策跟著拿掉 ───────────────────────
	YSAccessPolicy::add_user_scope( $ys_mcp_au, [ 'presets' => [ 'read' ], 'tools' => [] ] );
	$ys_mcp_check( 'add_user_scope 加入個人設定', isset( YSAccessPolicy::policy()['users'][ $ys_mcp_au ] ) );
	YSAccessPolicy::add_user_scope( $ys_mcp_au, [ 'presets' => [ 'seo' ], 'tools' => [ 'ys-mcp/post-trash' ] ] );
	$ys_mcp_check( 'add_user_scope 取聯集', [ 'read', 'seo' ] === YSAccessPolicy::policy()['users'][ $ys_mcp_au ]['presets'] );
} finally {
	YSRequestContext::clear();
	wp_set_current_user( $ys_mcp_prev );
	foreach ( array_unique( $ys_mcp_agents ) as $ys_mcp_id ) {
		$ys_mcp_row = YSAgentRepository::find( $ys_mcp_id );
		if ( $ys_mcp_row && 0 === strpos( (string) $ys_mcp_row['name'], 'ysmcpadm-st-' ) ) {
			YSAgentRepository::revoke( $ys_mcp_id );
			YSAgentRepository::delete( $ys_mcp_id );
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $ys_mcp_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $ys_mcp_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	foreach ( array_unique( $ys_mcp_users ) as $ys_mcp_uid ) {
		$ys_mcp_u = get_userdata( $ys_mcp_uid );
		if ( $ys_mcp_u && 0 === strpos( (string) $ys_mcp_u->user_login, 'ysmcpadm-st-' ) ) {
			wp_delete_user( $ys_mcp_uid );
		}
	}
	if ( class_exists( YSAssistantAccount::class ) && [] === YSAssistantAccount::all() ) {
		remove_role( YSAssistantAccount::ROLE );
	}
	foreach ( $ys_mcp_backup as $ys_mcp_k => $ys_mcp_row ) {
		$wpdb->delete( $ys_mcp_settings_table, [ 'setting_key' => $ys_mcp_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		if ( is_array( $ys_mcp_row ) ) {
			$wpdb->insert( $ys_mcp_settings_table, $ys_mcp_row ); // phpcs:ignore WordPress.DB
		}
	}
	YSSettings::flush_cache();
	if ( class_exists( YSAccessPolicy::class ) ) {
		YSAccessPolicy::flush();
	}
}

echo "\n{$ys_mcp_pass} passed, {$ys_mcp_fail} failed\n";
exit( $ys_mcp_fail > 0 ? 1 : 0 );
