<?php
/**
 * 帳號被刪除（或移出本站）時收回綁在他身上的代理
 *
 * - deleted_user：單站刪帳號；多站時 wp_delete_user() 也會在目前這個站觸發。
 * - remove_user_from_blog：多站把帳號移出某個站（含網路刪帳號時逐站移出）。
 *
 * 處理：名下代理一律停用（已撤銷的維持撤銷）、金鑰作廢（key_hash 清空）、OAuth 權杖撤銷、
 * 待核准與已核准未使用的核准單關閉，並寫一筆稽核。帳號不在了，代理不能再重新產生金鑰（綁定檢查會擋），
 * 管理員只能刪除或改綁。
 *
 * hook 在主檔 ys-mcp.php 掛；OAuth 權杖另由 YSOAuthCleanup 撤銷（重複撤銷沒有副作用）。
 *
 * @package YangSheep\MCP\Agents
 */

namespace YangSheep\MCP\Agents;

use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Auth\YSIpMatcher;
use YangSheep\MCP\Database\YSTableMaker;

defined( 'ABSPATH' ) || exit;

final class YSUserCleanup {

	/**
	 * deleted_user。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function on_user_deleted( $user_id ): void {
		self::handle_current_site( (int) $user_id, true );
	}

	/**
	 * remove_user_from_blog：多站時帳號被移出某個站。
	 *
	 * @param int $user_id 使用者 ID。
	 * @param int $blog_id 站台 ID。
	 */
	public static function on_user_removed_from_blog( $user_id, $blog_id = 0 ): void {
		$switched = $blog_id && (int) $blog_id !== get_current_blog_id();
		if ( $switched ) {
			switch_to_blog( (int) $blog_id );
		}
		try {
			self::handle_current_site( (int) $user_id, false );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * 目前這個站的處理（站上沒有本外掛的資料表就跳過）。
	 *
	 * @param int    $user_id 使用者 ID。
	 * @param bool   $deleted true＝帳號刪除；false＝移出本站（稽核與核准單備註用）。
	 */
	private static function handle_current_site( int $user_id, bool $deleted ): void {
		global $wpdb;
		if ( $user_id <= 0 ) {
			return;
		}
		$table = YSTableMaker::table( 'agents' );
		// 表名比對不分大小寫（lower_case_table_names=1＋前綴有大寫時 SHOW TABLES 回小寫；tail030）。
		if ( ! YSTableMaker::same_table_name( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ), $table ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		$ids = YSAgentRepository::disable_for_user( $user_id, $deleted ? __( '綁定的帳號已刪除', 'ys-mcp' ) : __( '綁定的帳號已移出本站', 'ys-mcp' ) );
		foreach ( $ids as $id ) {
			YSAuditRepository::record(
				[
					'agent_id'   => $id,
					'user_id'    => $user_id,
					'result'     => YSAuditRepository::RESULT_SUCCESS,
					'error_code' => 'user_removed',
					'message'    => $deleted
						? __( '綁定的帳號已刪除：代理停用、金鑰作廢、OAuth 權杖撤銷、未完成的核准單關閉。', 'ys-mcp' )
						: __( '綁定的帳號已移出本站：代理停用、金鑰作廢、OAuth 權杖撤銷、未完成的核准單關閉。', 'ys-mcp' ),
					'ip'         => YSIpMatcher::client_ip(),
				]
			);
		}
	}
}
