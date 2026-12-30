<?php
/**
 * YS MCP 1.7.2 自我測試：YS Admin Menu 兩步驟登入收回工作階段時，只撤銷 OAuth、不動代理金鑰；主控台的金鑰狀態。
 *
 * 用法（測試站）：wp eval-file <外掛目錄>/tests/selftest-172-sessions.php --user=<管理員>
 * 建立一個 ysmcp03 開頭的使用者、兩個代理與權杖，結束時刪掉。
 *
 * @package YangSheep\MCP
 */

use YangSheep\MCP\Admin\YSConsolePage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSPasswordWatcher;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSTokenRepository;

defined( 'ABSPATH' ) || exit;

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

$s_pass  = 0;
$s_fail  = 0;
$s_check = static function ( string $label, bool $ok ) use ( &$s_pass, &$s_fail ): void {
	$ok ? ++$s_pass : ++$s_fail;
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . "\n";
};
$s_user   = 0;
$s_agents = [];

try {
	global $wpdb;
	$s_name = 'ysmcp03_2fa_' . strtolower( wp_generate_password( 8, false ) );
	$s_made = wp_insert_user( [ 'user_login' => $s_name, 'user_pass' => wp_generate_password( 24 ), 'user_email' => $s_name . '@example.invalid', 'role' => 'editor' ] );
	$s_user = is_wp_error( $s_made ) ? 0 : (int) $s_made;
	$s_check( '建立測試使用者', $s_user > 0 );

	foreach ( [ 'key' => true, 'oauth' => false ] as $s_kind => $s_with_key ) {
		$s_new = YSAgentRepository::create( [ 'name' => $s_name . '_' . $s_kind, 'user_id' => $s_user ], get_current_user_id(), $s_with_key );
		$s_id  = 0;
		if ( ! is_wp_error( $s_new ) ) {
			$s_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name = %s', $s_name . '_' . $s_kind ) ); // phpcs:ignore WordPress.DB
		}
		$s_agents[ $s_kind ] = $s_id;
		$s_check( '建立代理：' . $s_kind, $s_id > 0 );
	}

	$s_state = static fn( string $kind ): string => (string) YSConsolePage::safe_agent( (array) YSAgentRepository::find( $s_agents[ $kind ] ) )['key_state'];
	$s_live  = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'tokens' ) . ' WHERE user_id = %d AND status <> %s', $s_user, YSTokenRepository::STATUS_REVOKED ) ); // phpcs:ignore WordPress.DB
	$s_logs  = static fn( string $code ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE user_id = %d AND error_code = %s', $s_user, $code ) ); // phpcs:ignore WordPress.DB
	$s_issue = static fn() => YSTokenRepository::issue( [ 'family_id' => str_replace( '-', '', wp_generate_uuid4() ), 'client_id' => 'ysmcp03', 'agent_id' => $s_agents['oauth'], 'user_id' => $s_user, 'scope' => 'mcp', 'resource' => home_url( '/' ) ] );

	$s_check( '有金鑰的代理是 valid', 'valid' === $s_state( 'key' ) );
	$s_check( '不用金鑰的代理是 keyless，不是 void', 'keyless' === $s_state( 'oauth' ) );
	$s_check( 'hook 已掛上', false !== has_action( 'ys_admin_menu_2fa_sessions_revoked', [ YSPasswordWatcher::class, 'on_two_factor_sessions_revoked' ] ) );

	$s_issue();
	$s_check( '先有一組有效的權杖', 1 === $s_live() );
	do_action( 'ys_admin_menu_2fa_sessions_revoked', 0 );
	do_action( 'ys_admin_menu_2fa_sessions_revoked', 'x' );
	$s_check( '編號不對時不動作', 1 === $s_live() );

	do_action( 'ys_admin_menu_2fa_sessions_revoked', $s_user );
	$s_check( '收回工作階段：OAuth 權杖已撤銷', 0 === $s_live() );
	$s_check( '收回工作階段：代理金鑰照常有效', 'valid' === $s_state( 'key' ) );
	$s_check( '稽核記一筆 sessions_revoked', 1 === $s_logs( 'sessions_revoked' ) );
	do_action( 'ys_admin_menu_2fa_sessions_revoked', $s_user );
	$s_check( '沒有東西可收回時不再記', 1 === $s_logs( 'sessions_revoked' ) );

	$s_issue();
	YSPasswordWatcher::handle( $s_user, '修改密碼' );
	$s_check( '改密碼照舊：權杖撤銷、金鑰作廢', 0 === $s_live() && 'void' === $s_state( 'key' ) );
	$s_check( '改密碼照舊：稽核記 password_changed', 1 === $s_logs( 'password_changed' ) );
} catch ( \Throwable $e ) {
	$s_check( '執行中斷：' . $e->getMessage(), false );
} finally {
	foreach ( array_filter( $s_agents ) as $s_id ) {
		YSTokenRepository::delete_for_agent( $s_id );
		YSAgentRepository::revoke( $s_id );
		YSAgentRepository::delete( $s_id );
	}
	if ( $s_user > 0 ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $s_user );
		$s_check( '測試使用者已刪', false === get_userdata( $s_user ) );
	}
}

echo "\n合計：{$s_pass} 通過，{$s_fail} 失敗\n";
exit( $s_fail > 0 ? 1 : 0 );
