<?php
/**
 * YS MCP 1.2.2 自我測試：全站的代理（篩選、分頁、批次操作）與核准單展開列。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-122.php --user=<管理員>
 *
 * 涵蓋（編號＝測項分組）：
 * 1 YSAdminMenu::agent_list()：搜尋、狀態（含「啟用中但過了到期日＝已到期」）、帳號篩選；狀態數量照搜尋與帳號算、不照狀態；
 *   每頁 PER_PAGE 筆、頁碼超過最後一頁時拉回最後一頁、不認得的狀態當「全部」。
 * 2 YSAdminAjax::agent_bulk()（模擬 admin-ajax）：停用、重複停用算「沒有變動」、啟用已撤銷的失敗並寫原因、刪除啟用中的失敗、撤銷、刪除；
 *   不認得的操作、沒勾、超過 BULK_MAX 都拒絕；nonce 不對 403；每個成功的代理各寫一筆稽核；purge_revoked 刪掉全部已撤銷
 *   （站上有不是本輪建的已撤銷代理時 SKIP，免得刪到別人的）。
 * 3 畫面：全站連線有批次表單、勾選框、分頁；核准佇列每張能看的單後面有一列 ys-mcp-detail-row（hidden、colspan 7），
 *   details 的 data-ys-mcp-detail-row 指到它。
 *
 * 自建資料一律 ysmcp03- 前綴；代理、授權、稽核、核准單只刪本輪建的（讀回確認）。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminAjax;
use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;

global $wpdb;
$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . $why ) . PHP_EOL;
};
$t_skipped = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo 'SKIP ' . $label . ' — ' . $why . PHP_EOL;
};

$t_admin = get_current_user_id();
if ( $t_admin <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
$t_tag    = 'ysmcp03-122t-' . wp_generate_password( 6, false, false );
$t_ids    = [];
$t_appr   = 0;
$t_table  = $wpdb->prefix . 'ys_mcp_agents';
$t_audit  = $wpdb->prefix . 'ys_mcp_audit';
$t_before = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$t_audit}" ); // phpcs:ignore WordPress.DB

// 模擬 admin-ajax：wp_die 改成丟例外、輸出收起來，回傳解開的 JSON。
$t_ajax = static function ( array $post, bool $good_nonce = true ): array {
	$doing = static fn() => true;
	$die   = static fn() => static function () {
		throw new \RuntimeException( 'ysmcp03-ajax-die' );
	};
	add_filter( 'wp_doing_ajax', $doing, PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
	$nonce = $good_nonce ? wp_create_nonce( YSAdminMenu::NONCE_ACTION ) : 'bad';
	$_POST = $post + [ 'nonce' => $nonce ]; // phpcs:ignore WordPress.Security.NonceVerification
	$_REQUEST['nonce'] = $nonce; // phpcs:ignore WordPress.Security.NonceVerification
	ob_start();
	$other = null;
	try {
		YSAdminAjax::agent_bulk();
	} catch ( \Throwable $e ) {
		if ( 'ysmcp03-ajax-die' !== $e->getMessage() ) {
			$other = $e;
		}
	}
	$out = (string) ob_get_clean();
	remove_filter( 'wp_doing_ajax', $doing, PHP_INT_MAX );
	remove_filter( 'wp_die_ajax_handler', $die, PHP_INT_MAX );
	$_POST = []; // phpcs:ignore WordPress.Security.NonceVerification
	unset( $_REQUEST['nonce'] );
	if ( $other instanceof \Throwable ) {
		throw $other;
	}
	$json = json_decode( $out, true );
	return is_array( $json ) ? $json : [ 'success' => false, 'data' => [ 'message' => 'raw:' . $out ] ];
};
$t_status = static function ( int $id ) use ( $wpdb, $t_table ): string {
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$t_table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
};

try {
	// 33 個代理：1–5 撤銷、6–8 停用、9 已到期（啟用中但到期日已過）、其餘啟用。
	for ( $i = 1; $i <= 33; $i++ ) {
		$r = YSAgentRepository::create( [ 'name' => sprintf( '%s %02d', $t_tag, $i ), 'user_id' => $t_admin ], $t_admin );
		if ( is_wp_error( $r ) ) {
			throw new \RuntimeException( '建立代理失敗：' . $r->get_error_message() );
		}
		$t_ids[ $i ] = (int) $r[0];
		if ( $i <= 5 ) {
			YSAgentRepository::revoke( $t_ids[ $i ] );
		} elseif ( $i <= 8 ) {
			YSAgentRepository::set_status( $t_ids[ $i ], YSAgentRepository::STATUS_DISABLED, $t_admin );
		} elseif ( 9 === $i ) {
			$wpdb->update( $t_table, [ 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ], [ 'id' => $t_ids[ $i ] ] ); // phpcs:ignore WordPress.DB
		}
	}
	$t_all = YSAgentRepository::all();

	// ─── 1 agent_list ───
	$l = YSAdminMenu::agent_list( $t_all, [ 'q' => $t_tag ] );
	$t_ok( '[1] 搜尋：33 筆、第 1 頁 30 筆', 33 === $l['total'] && 30 === count( $l['agents'] ) && 1 === $l['page'], wp_json_encode( [ $l['total'], count( $l['agents'] ) ] ) );
	$t_ok( '[1] 狀態數量（全部 33、啟用中 24、已到期 1、停用 3、已撤銷 5）', [ '' => 33, 'active' => 24, 'expired' => 1, 'disabled' => 3, 'revoked' => 5 ] === $l['status_counts'], wp_json_encode( $l['status_counts'] ) );
	$t_ok( '[1] 新到舊', (int) $l['agents'][0]['id'] === $t_ids[33] );
	$l = YSAdminMenu::agent_list( $t_all, [ 'q' => $t_tag, 'paged' => '2' ] );
	$t_ok( '[1] 第 2 頁 3 筆', 3 === count( $l['agents'] ) && 2 === $l['page'] );
	$l = YSAdminMenu::agent_list( $t_all, [ 'q' => $t_tag, 'paged' => '99' ] );
	$t_ok( '[1] 頁碼超過拉回最後一頁', 2 === $l['page'] && 3 === count( $l['agents'] ) );
	$l = YSAdminMenu::agent_list( $t_all, [ 'q' => $t_tag, 'status' => 'revoked' ] );
	$t_ok( '[1] 狀態篩選：已撤銷 5、數量不受狀態篩選影響', 5 === $l['total'] && 33 === $l['status_counts'][''] );
	$l = YSAdminMenu::agent_list( $t_all, [ 'q' => $t_tag, 'status' => 'expired' ] );
	$t_ok( '[1] 已到期＝啟用中但過了到期日', 1 === $l['total'] && (int) $l['agents'][0]['id'] === $t_ids[9] );
	$l = YSAdminMenu::agent_list( $t_all, [ 'q' => $t_tag, 'status' => 'nope' ] );
	$t_ok( '[1] 不認得的狀態當全部', '' === $l['filters']['status'] && 33 === $l['total'] );
	$l = YSAdminMenu::agent_list( $t_all, [ 'q' => $t_tag, 'user_id' => (string) ( $t_admin + 999999 ) ] );
	$t_ok( '[1] 帳號篩選（沒有代理的帳號）0 筆', 0 === $l['total'] && 0 === $l['status_counts'][''] );
	$l = YSAdminMenu::agent_list( $t_all, [ 'q' => $t_tag . ' 07' ] );
	$t_ok( '[1] 搜尋名稱 1 筆', 1 === $l['total'] && (int) $l['agents'][0]['id'] === $t_ids[7] );

	// ─── 2 agent_bulk ───
	$r = $t_ajax( [ 'op' => 'disable', 'agent_ids' => [ (string) $t_ids[10], (string) $t_ids[11] ] ] );
	$t_ok( '[2] 批次停用 2 個', ! empty( $r['success'] ) && 2 === (int) $r['data']['done'] && 'disabled' === $t_status( $t_ids[10] ) && 'disabled' === $t_status( $t_ids[11] ), wp_json_encode( $r ) );
	$r = $t_ajax( [ 'op' => 'disable', 'agent_ids' => [ (string) $t_ids[10], (string) $t_ids[11] ] ] );
	$t_ok( '[2] 重複停用＝沒有變動', ! empty( $r['success'] ) && 0 === (int) $r['data']['done'] && 0 === (int) $r['data']['failed'] && false !== strpos( (string) $r['data']['message'], '2 個原本就是這個狀態' ), wp_json_encode( $r ) );
	$r = $t_ajax( [ 'op' => 'enable', 'agent_ids' => [ (string) $t_ids[1], (string) $t_ids[10] ] ] );
	$t_ok( '[2] 啟用：已撤銷的失敗寫原因、停用的啟用', ! empty( $r['success'] ) && 1 === (int) $r['data']['done'] && 1 === (int) $r['data']['failed'] && 'active' === $t_status( $t_ids[10] ) && 'revoked' === $t_status( $t_ids[1] ) && false !== strpos( (string) $r['data']['message'], '已撤銷的代理不能再啟用' ), wp_json_encode( $r ) );
	$r = $t_ajax( [ 'op' => 'delete', 'agent_ids' => [ (string) $t_ids[12] ] ] );
	$t_ok( '[2] 刪除啟用中的失敗、代理還在', ! empty( $r['success'] ) && 0 === (int) $r['data']['done'] && 1 === (int) $r['data']['failed'] && 'active' === $t_status( $t_ids[12] ), wp_json_encode( $r ) );
	$r = $t_ajax( [ 'op' => 'revoke', 'agent_ids' => [ (string) $t_ids[12], (string) $t_ids[13] ] ] );
	$t_ok( '[2] 批次撤銷 2 個', 2 === (int) ( $r['data']['done'] ?? -1 ) && 'revoked' === $t_status( $t_ids[12] ) && 'revoked' === $t_status( $t_ids[13] ), wp_json_encode( $r ) );
	$r = $t_ajax( [ 'op' => 'delete', 'agent_ids' => [ (string) $t_ids[12], (string) $t_ids[11] ] ] );
	$t_ok( '[2] 批次刪除（撤銷的、停用的）', 2 === (int) ( $r['data']['done'] ?? -1 ) && '' === $t_status( $t_ids[12] ) && '' === $t_status( $t_ids[11] ), wp_json_encode( $r ) );
	$r = $t_ajax( [ 'op' => 'delete', 'agent_ids' => [ (string) $t_ids[12] ] ] );
	$t_ok( '[2] 刪過的再刪：找不到', 1 === (int) ( $r['data']['failed'] ?? -1 ) && false !== strpos( (string) $r['data']['message'], '找不到' ), wp_json_encode( $r ) );
	$r = $t_ajax( [ 'op' => 'explode', 'agent_ids' => [ (string) $t_ids[14] ] ] );
	$t_ok( '[2] 不認得的操作拒絕', empty( $r['success'] ) && 'active' === $t_status( $t_ids[14] ) );
	$r = $t_ajax( [ 'op' => 'disable' ] );
	$t_ok( '[2] 沒勾拒絕', empty( $r['success'] ) && false !== strpos( (string) ( $r['data']['message'] ?? '' ), '請先勾選' ) );
	$r = $t_ajax( [ 'op' => 'disable', 'agent_ids' => array_map( 'strval', range( 1, YSAdminMenu::BULK_MAX + 1 ) ) ] );
	$t_ok( '[2] 超過上限拒絕、什麼都沒動', empty( $r['success'] ) && 'active' === $t_status( $t_ids[14] ) );
	$r = $t_ajax( [ 'op' => 'disable', 'agent_ids' => [ (string) $t_ids[14] ] ], false );
	$t_ok( '[2] nonce 不對拒絕', empty( $r['success'] ) && 'active' === $t_status( $t_ids[14] ) );
	$t_audits = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_audit} WHERE id > %d AND agent_id IN (" . implode( ',', array_map( 'intval', [ $t_ids[10], $t_ids[11], $t_ids[12], $t_ids[13] ] ) ) . ')', $t_before ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[2] 成功的各寫一筆稽核（停用 2、啟用 1、撤銷 2、刪除 2＝7）', 7 === $t_audits, (string) $t_audits );

	$others = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_table} WHERE status = %s AND name NOT LIKE %s", YSAgentRepository::STATUS_REVOKED, $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	if ( $others > 0 ) {
		$t_skipped( '[2] purge_revoked', '站上有 ' . $others . ' 個不是本輪建的已撤銷代理' );
	} else {
		$r    = $t_ajax( [ 'op' => 'purge_revoked' ] );
		$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_table} WHERE status = %s", YSAgentRepository::STATUS_REVOKED ) ); // phpcs:ignore WordPress.DB
		$t_ok( '[2] 刪除全部已撤銷（本輪 6 個）', 6 === (int) ( $r['data']['done'] ?? -1 ) && 0 === $left, wp_json_encode( $r ) );
	}

	// ─── 3 畫面 ───
	$t_render = static function ( array $get ): string {
		$_GET = $get + [ 'page' => YSAdminMenu::PAGE_SLUG ]; // phpcs:ignore WordPress.Security.NonceVerification
		ob_start();
		YSAdminMenu::render();
		$html = (string) ob_get_clean();
		$_GET = []; // phpcs:ignore WordPress.Security.NonceVerification
		return $html;
	};
	$html = $t_render( [ 'tab' => 'connections', 'q' => $t_tag ] );
	$t_ok( '[3] 全站連線：批次表單、表頭全選', false !== strpos( $html, 'data-ys-mcp-bulk="ys_mcp_agent_bulk"' ) && false !== strpos( $html, 'data-ys-mcp-bulk-all' ) );
	$t_ok( '[3] 全站連線：這一頁的勾選框（剩 25 個代理，一頁）', 25 === substr_count( $html, 'data-ys-mcp-bulk-item' ), (string) substr_count( $html, 'data-ys-mcp-bulk-item' ) );
	$html = $t_render( [ 'tab' => 'connections' ] );
	$total = count( YSAgentRepository::all() );
	$t_ok( '[3] 全站連線：超過 30 個有分頁、沒超過沒有', ( $total > 30 ) === ( false !== strpos( $html, 'ys-mcp-pagination' ) ), (string) $total );

	$t_appr = YSApprovalRepository::create(
		[
			'agent_id'        => $t_ids[14],
			'user_id'         => $t_admin,
			'ability'         => 'ys-mcp/block-delete',
			'risk'            => 'destructive',
			'input_hash'      => md5( $t_tag ),
			'input_preview'   => wp_json_encode( [ 'post_id' => 1, 'path' => '0', 'expected_hash' => md5( $t_tag ) ] ),
			'preview_summary' => $t_tag . ' 測試單',
		],
		1
	);
	// 1.4.3：核准佇列移到 MCP 主控台的核准單分頁。
	$_GET = [ 'page' => \YangSheep\MCP\Admin\YSConsolePage::PAGE_SLUG, 'tab' => 'approvals', 'status' => 'pending' ]; // phpcs:ignore WordPress.Security.NonceVerification
	ob_start();
	\YangSheep\MCP\Admin\YSConsolePage::render();
	$html = (string) ob_get_clean();
	$_GET = []; // phpcs:ignore WordPress.Security.NonceVerification
	$t_ok( '[3] 核准單：有展開列（hidden、colspan 7）', $t_appr > 0 && 1 === preg_match( '/<tr class="ys-mcp-detail-row" id="ys-mcp-detail-' . $t_appr . '" hidden>\s*<td colspan="7">/', $html ) );
	$t_ok( '[3] 核准單：details 指到展開列', false !== strpos( $html, 'data-ys-mcp-detail="' . $t_appr . '" data-ys-mcp-detail-action="ys_mcp_console_approval_detail" data-ys-mcp-detail-row="ys-mcp-detail-' . $t_appr . '"' ) );
} catch ( \Throwable $e ) {
	$t_ok( '例外', false, get_class( $e ) . '：' . $e->getMessage() );
} finally {
	// 清理：只刪本輪建的（名稱前綴讀回確認）。
	foreach ( $t_ids as $id ) {
		$row = YSAgentRepository::find( $id );
		if ( $row && 0 === strpos( (string) $row['name'], $t_tag ) ) {
			YSAgentRepository::revoke( $id );
			YSAgentRepository::delete( $id );
		}
	}
	if ( $t_ids ) {
		$in = implode( ',', array_map( 'intval', $t_ids ) );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}ys_mcp_approvals WHERE agent_id IN ({$in})" ); // phpcs:ignore WordPress.DB
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t_audit} WHERE id > %d AND agent_id IN ({$in})", $t_before ) ); // phpcs:ignore WordPress.DB
	}
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_table} WHERE name LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	echo '清理：本輪代理剩 ' . $left . PHP_EOL;
}

echo "\n小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
