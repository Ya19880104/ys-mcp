<?php
/**
 * YS MCP 1.1.0 自我測試：開核准單時回給 AI 的訊息，照實際能核准的人指向「我的核准單」或「核准佇列」。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-110e.php --user=<管理員>
 * 涵蓋（YSToolCaller::approval_gate 回的 approval_required）：
 * 1 本人能核准（核准規則 administrator＝self）呼叫一般要核准的工具（授權設「要核准」的 post-trash）：
 *   開頭「這個操作需要核准」，指向「連線 AI 助理 → 我的核准單」，不提核准佇列。
 * 2 同一個人呼叫永遠要核准的工具（內建清單的 user-password-reset-send；用 ys_mcp_always_approval_abilities 宣告永遠要核准的 post-trash）：
 *   只指向「YS 工具箱 → MCP 系統設定 → 核准佇列」，註明「我的核准單」不能核准這張單，不叫人到「我的核准單」核准。
 * 3 核准規則改成 administrator＝admin 後，同一個人呼叫一般要核准的工具：只指向核准佇列。
 * 只開核准單、不重送，工具不會真的執行。
 * 自建資料一律 ysmcp03-110e 前綴（文章、代理）；設定表的 approval_rules 先備份原始列，結束還原並讀回；
 * 這個測試開的核准單與稽核在結束時隨代理一起刪掉。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\YSAbilityPolicy;

global $wpdb;

$e_fail  = 0;
$e_pass  = 0;
$e_skip  = 0;
$e_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$e_fail, &$e_pass ): void {
	if ( $ok ) {
		++$e_pass;
		echo "PASS  {$label}\n";
	} else {
		++$e_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$e_try = static function ( string $label, callable $fn ) use ( $e_check ): void {
	try {
		$r = $fn();
		$e_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$e_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$e_skipped = static function ( string $label, string $why ) use ( &$e_skip ): void {
	++$e_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$e_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );

$e_admin = get_current_user_id();
if ( ! user_can( $e_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$e_settings  = YSTableMaker::table( 'settings' );
$e_atable    = YSTableMaker::table( 'approvals' );
$e_rules_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$e_settings} WHERE setting_key = %s", 'approval_rules' ), ARRAY_A ); // phpcs:ignore WordPress.DB
$e_posts     = [];
$e_agent     = 0;
$e_mine      = '連線 AI 助理 → 我的核准單';
$e_queue     = 'MCP 主控台 → 核准單'; // 1.4.3：核准統一在 MCP 主控台。
$e_reset     = 'ys-mcp/user-password-reset-send';
$e_always    = static fn( $names ) => array_merge( (array) $names, [ 'ys-mcp/post-trash' ] );

$e_rpc = static function ( int $rpc, string $tool, array $args ): array {
	$res = YSToolCaller::call( $rpc, [ 'name' => $tool, 'arguments' => $args ] );
	$r   = (array) ( $res['result'] ?? [] );
	return [
		'error' => true === ( $r['isError'] ?? null ),
		'text'  => (string) ( $r['content'][0]['text'] ?? '' ),
		'sc'    => is_array( $r['structuredContent'] ?? null ) ? $r['structuredContent'] : null,
	];
};
$e_mkpost = static function ( string $title ) use ( &$e_posts ): int {
	$id = wp_insert_post( [ 'post_title' => $title, 'post_name' => sanitize_title( $title ), 'post_status' => 'draft', 'post_type' => 'post', 'post_content' => 'ysmcp03-110e' ], true );
	if ( is_wp_error( $id ) ) {
		return 0;
	}
	$e_posts[] = (int) $id;
	return (int) $id;
};
// 開了一張新的待核准單、訊息開頭是「這個操作需要核准」；$want＝self：只指向「我的核准單」；queue：只指向核准佇列。
$e_msg = static function ( array $r, string $want ) use ( $e_mine, $e_queue, $e_json, $e_admin ) {
	$t    = $r['text'];
	$id   = (int) ( $r['sc']['approval_id'] ?? 0 );
	$row  = $id > 0 ? YSApprovalRepository::find( $id ) : null;
	$base = $r['error'] && 'approval_required' === ( $r['sc']['code'] ?? '' ) && is_array( $row ) && YSApprovalRepository::STATUS_PENDING === $row['status']
		&& 0 === strpos( $t, '這個操作需要核准，已送出核准單 #' . $id . '（' );
	if ( 'self' === $want ) {
		// 1.4.3：寫這個人實際核准的地方（網站管理員＝主控台）。
		$ok = $base && false !== strpos( $t, \YangSheep\MCP\Admin\YSApprovalRoute::place( $e_admin ) . '核准' ) && false === strpos( $t, '核准佇列' ) && false === strpos( $t, '只有網站管理員' );
	} else {
		$ok = $base && false !== strpos( $t, '「' . $e_queue . '」核准' ) && false !== strpos( $t, '「我的核准單」只能拒絕' ) && false === strpos( $t, $e_mine ) && false === strpos( $t, '核准佇列' );
	}
	return $ok ? true : $e_json( [ 'want' => $want, 'text' => $t, 'sc' => $r['sc'], 'status' => is_array( $row ) ? $row['status'] : null ] );
};

try {
	$e_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-110e-agent', 'user_id' => $e_admin ], $e_admin );
	if ( is_wp_error( $e_made ) ) {
		$e_check( '[0] 建立測試代理', false, $e_made->get_error_message() );
		throw new \RuntimeException( 'no agent' );
	}
	$e_agent = (int) $e_made[0];
	YSGrantRepository::replace( $e_agent, [ 'ys-mcp/post-trash' => 'approval', $e_reset => 'approval' ] );
	YSRequestContext::set( YSAgentRepository::find( $e_agent ), '127.0.0.1' );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF ] );
	YSSettings::flush_cache();

	$e_self_ok = YSApprovalRules::can_self_approve( $e_admin );
	$e_check( '[0] 前提：核准規則 administrator＝self 時，這個管理員能核准自己的 AI 送來的單', $e_self_ok );

	/* ───── 1 本人能核准、一般要核准的工具 ───── */
	$e_try(
		'[1] 本人能核准（self）呼叫一般要核准的工具（post-trash 授權設要核准）：開頭「這個操作需要核准」、指向「我的核准單」、不提核准佇列',
		static function () use ( $e_mkpost, $e_rpc, $e_msg, $e_admin, $e_json ) {
			$p = $e_mkpost( 'ysmcp03-110e self' );
			if ( $p <= 0 ) {
				return '建不了測試文章';
			}
			if ( ! YSApprovalRules::can_self_approve_ability( $e_admin, 'ys-mcp/post-trash' ) ) {
				return $e_json( [ 'can_self_approve_ability' => false ] );
			}
			return $e_msg( $e_rpc( 3101, 'ys-mcp__post-trash', [ 'post_id' => $p ] ), 'self' );
		}
	);

	/* ───── 2 同一個人、永遠要核准的工具 ───── */
	if ( ! wp_get_ability( $e_reset ) instanceof \WP_Ability ) {
		$e_skipped( '[2] 永遠要核准的內建工具（user-password-reset-send）', '站上沒有註冊這個工具' );
	} else {
		$e_try(
			'[2] 同一個人呼叫永遠要核准的工具（user-password-reset-send）：只指向核准佇列、註明「我的核准單」不能核准這張單',
			static function () use ( $e_rpc, $e_msg, $e_admin, $e_reset, $e_json ) {
				$ability = wp_get_ability( $e_reset );
				if ( ! YSAbilityPolicy::is_always_approval( $ability ) || YSApprovalRules::can_self_approve_ability( $e_admin, $e_reset ) ) {
					return $e_json( [ 'always' => YSAbilityPolicy::is_always_approval( $ability ), 'self' => YSApprovalRules::can_self_approve_ability( $e_admin, $e_reset ) ] );
				}
				return $e_msg( $e_rpc( 3201, 'ys-mcp__user-password-reset-send', [ 'user_id' => $e_admin ] ), 'queue' );
			}
		);
	}
	$e_try(
		'[2] 同一個人呼叫用 ys_mcp_always_approval_abilities 宣告永遠要核准的破壞性工具（post-trash）：只指向核准佇列',
		static function () use ( $e_mkpost, $e_rpc, $e_msg, $e_admin, $e_always, $e_json ) {
			$p = $e_mkpost( 'ysmcp03-110e always' );
			if ( $p <= 0 ) {
				return '建不了測試文章';
			}
			add_filter( 'ys_mcp_always_approval_abilities', $e_always );
			try {
				if ( YSApprovalRules::can_self_approve_ability( $e_admin, 'ys-mcp/post-trash' ) ) {
					return $e_json( [ 'can_self_approve_ability' => true ] );
				}
				$r = $e_rpc( 3202, 'ys-mcp__post-trash', [ 'post_id' => $p ] );
			} finally {
				remove_filter( 'ys_mcp_always_approval_abilities', $e_always );
			}
			return $e_msg( $r, 'queue' );
		}
	);

	/* ───── 3 核准規則是 admin 的角色、一般要核准的工具 ───── */
	if ( is_multisite() && is_super_admin( $e_admin ) ) {
		$e_skipped( '[3] 核准規則 administrator＝admin', '多站的超級管理員一律能核准自己的單' );
	} else {
		$e_try(
			'[3] 核准規則改成 administrator＝admin 後呼叫一般要核准的工具（post-trash）：只指向核准佇列',
			static function () use ( $e_mkpost, $e_rpc, $e_msg, $e_admin, $e_json ) {
				$p = $e_mkpost( 'ysmcp03-110e admin-rule' );
				if ( $p <= 0 ) {
					return '建不了測試文章';
				}
				YSApprovalRules::save( [ 'administrator' => YSApprovalRules::ADMIN ] );
				YSSettings::flush_cache();
				if ( YSApprovalRules::can_self_approve( $e_admin ) ) {
					return $e_json( [ 'rules' => YSApprovalRules::rules(), 'roles' => (array) get_userdata( $e_admin )->roles ] );
				}
				return $e_msg( $e_rpc( 3301, 'ys-mcp__post-trash', [ 'post_id' => $p ] ), 'queue' );
			}
		);
	}
} catch ( \RuntimeException $e ) {
	echo 'STOP  ' . $e->getMessage() . "\n";
} finally {
	/* ───── 清理 ───── */
	remove_filter( 'ys_mcp_always_approval_abilities', $e_always );
	YSRequestContext::clear();
	foreach ( $e_posts as $e_pid ) {
		$e_post = get_post( $e_pid );
		if ( $e_post && 0 === strpos( (string) $e_post->post_title, 'ysmcp03-110e' ) ) {
			wp_delete_post( $e_pid, true );
		}
	}
	if ( $e_agent > 0 ) {
		$e_ag = YSAgentRepository::find( $e_agent );
		if ( is_array( $e_ag ) && 'ysmcp03-110e-agent' === $e_ag['name'] ) {
			$wpdb->delete( $e_atable, [ 'agent_id' => $e_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $e_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			YSAgentRepository::revoke( $e_agent );
			YSAgentRepository::delete( $e_agent );
		}
	}
	if ( is_array( $e_rules_row ) ) {
		$wpdb->replace( $e_settings, $e_rules_row ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->delete( $e_settings, [ 'setting_key' => 'approval_rules' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	YSSettings::flush_cache();
	// 讀回：沒有殘留、核准規則跟測試前同一列。
	$e_rules_now  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$e_settings} WHERE setting_key = %s", 'approval_rules' ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$e_left_posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 'ysmcp03-110e%'" ); // phpcs:ignore WordPress.DB
	$e_left_agent = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name = %s', 'ysmcp03-110e-agent' ) ); // phpcs:ignore WordPress.DB
	$e_left_appr  = $e_agent > 0 ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$e_atable} WHERE agent_id = %d", $e_agent ) ) : 0; // phpcs:ignore WordPress.DB
	$e_rules_ok   = $e_rules_row === $e_rules_now;
	$e_check( '[清理] 測試文章、代理、核准單都刪掉了；核准規則還原成測試前的原始列', 0 === $e_left_posts && 0 === $e_left_agent && 0 === $e_left_appr && $e_rules_ok, "posts={$e_left_posts} agents={$e_left_agent} approvals={$e_left_appr} rules=" . ( $e_rules_ok ? 'ok' : 'changed' ) );
}

echo "\n合計：PASS {$e_pass}、FAIL {$e_fail}、SKIP {$e_skip}\n";
exit( $e_fail > 0 ? 1 : 0 );
