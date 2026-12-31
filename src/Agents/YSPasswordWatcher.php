<?php
/**
 * 帳號改密碼時收回 AI 的存取權
 *
 * 密碼換了通常代表帳號可能外洩，或擁有者要收回所有已發出的存取權。這時：
 * - 撤銷這個帳號的所有 OAuth 權杖與授權碼（claude.ai、ChatGPT 要重新授權）；
 * - 作廢綁定這個帳號的所有代理金鑰（key_hash 清空、狀態不變；管理員按「重新產生金鑰」就能再用）；
 * - 有收回東西時寫一筆稽核。
 *
 * 觸發點（hook 都在主檔 ys-mcp.php 掛）：
 * - after_password_reset：忘記密碼流程重設完成。
 * - profile_update：wp_update_user() 改到密碼（比對更新前後的密碼雜湊，其他欄位改了不算）。
 * - wp_set_password：直接呼叫 wp_set_password()（WP-CLI、其他外掛）；重設流程也會先經過這裡，第二次收不到東西就不寫稽核。
 *   WordPress 6.8 起登入成功時，若密碼雜湊是舊格式（phpass）或演算法設定變了，wp_authenticate_username_password()／
 *   wp_authenticate_email_password() 會用「同一個明文」呼叫 wp_set_password() 重算雜湊（wp-includes/user.php）。
 *   這不是改密碼，所以第三個參數（6.7 起：更新前的使用者資料）的舊雜湊能驗過這次的明文時不動作。
 *
 * - ys_admin_menu_2fa_sessions_revoked：YS Admin Menu 的兩步驟登入被重設、第一次啟用或登出所有裝置；只撤銷 OAuth，不動代理金鑰。
 *
 * 帳號被刪除另由 YSUserCleanup 處理（代理停用）。
 *
 * 多站：代理與權杖的資料表是每個站各一份，逐一切到這個帳號所屬的站處理（站上沒有本外掛的表就跳過）。
 *
 * @package YangSheep\MCP\Agents
 */

namespace YangSheep\MCP\Agents;

use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Auth\YSIpMatcher;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSTokenRepository;

defined( 'ABSPATH' ) || exit;

final class YSPasswordWatcher {

	/**
	 * after_password_reset。
	 *
	 * @param \WP_User|mixed $user 使用者。
	 */
	public static function on_after_password_reset( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::handle( (int) $user->ID, __( '重設密碼', 'ys-mcp' ) );
		}
	}

	/**
	 * profile_update：只有密碼雜湊真的變了才處理。
	 *
	 * @param int            $user_id       使用者 ID。
	 * @param \WP_User|mixed $old_user_data 更新前的使用者資料。
	 */
	public static function on_profile_update( $user_id, $old_user_data = null ): void {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! is_object( $old_user_data ) ) {
			return;
		}
		$old = (string) ( $old_user_data->user_pass ?? '' );
		// 直接讀資料庫，不受使用者物件快取影響。
		$new = (string) $wpdb->get_var( $wpdb->prepare( "SELECT user_pass FROM {$wpdb->users} WHERE ID = %d", $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' === $new || hash_equals( $old, $new ) ) {
			return;
		}
		self::handle( $user_id, __( '修改密碼', 'ys-mcp' ) );
	}

	/**
	 * wp_set_password：密碼真的換了才處理。
	 *
	 * @param string              $password      這次設定的明文（只拿來比對舊雜湊，不保存、不記錄）。
	 * @param int                 $user_id       使用者 ID。
	 * @param \WP_User|mixed|null $old_user_data 更新前的使用者資料（WordPress 6.7 起才有；沒有時照舊當成改密碼）。
	 */
	public static function on_set_password( $password = '', $user_id = 0, $old_user_data = null ): void {
		if ( self::is_same_password( $password, $old_user_data ) ) {
			return; // 登入時重算雜湊，或設回同一個密碼：密碼沒變，不收回存取權。
		}
		self::handle( (int) $user_id, __( '設定新密碼', 'ys-mcp' ) );
	}

	/**
	 * 這次設定的明文是否就是原本的密碼（舊雜湊驗得過）。
	 *
	 * 不帶 user_id 呼叫 wp_check_password()：舊版 WordPress 帶 user_id 時會順手重算雜湊（再呼叫 wp_set_password），
	 * 不帶就只比對、沒有副作用。拿不到舊雜湊或明文不是字串時回 false（照舊當成改密碼，寧可多收回）。
	 *
	 * @param mixed $password      明文。
	 * @param mixed $old_user_data 更新前的使用者資料。
	 */
	public static function is_same_password( $password, $old_user_data ): bool {
		if ( ! is_string( $password ) || '' === $password || ! is_object( $old_user_data ) ) {
			return false;
		}
		$old_hash = isset( $old_user_data->user_pass ) && is_string( $old_user_data->user_pass ) ? $old_user_data->user_pass : '';
		if ( '' === $old_hash ) {
			return false;
		}
		return true === wp_check_password( $password, $old_hash );
	}

	/**
	 * 撤銷這個帳號的 OAuth 權杖、作廢他名下代理的金鑰（所屬的每個站）。
	 *
	 * @param int    $user_id   使用者 ID。
	 * @param string $why       原因（稽核用）。
	 * @param bool   $with_keys 是否連代理金鑰一起作廢。
	 */
	public static function handle( int $user_id, string $why, bool $with_keys = true ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		if ( ! is_multisite() ) {
			self::handle_current_site( $user_id, $why, $with_keys );
			return;
		}
		foreach ( array_keys( (array) get_blogs_of_user( $user_id ) ) as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			try {
				self::handle_current_site( $user_id, $why, $with_keys );
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * ys_admin_menu_2fa_sessions_revoked（YS Admin Menu 1.13.0 起）：兩步驟登入被重設、第一次啟用，或管理員替他登出所有裝置。
	 *
	 * 只撤銷 OAuth 權杖與授權碼（那是登入這個網站換來的），重新登入授權就能再用；代理金鑰是另外產生的，不動。
	 *
	 * @param int|mixed $user_id 使用者 ID。
	 */
	public static function on_two_factor_sessions_revoked( $user_id = 0 ): void {
		self::handle( is_numeric( $user_id ) ? (int) $user_id : 0, __( '重設兩步驟登入或登出所有裝置', 'ys-mcp' ), false );
	}

	/**
	 * 目前這個站的處理。
	 *
	 * @param int    $user_id   使用者 ID。
	 * @param string $why       原因。
	 * @param bool   $with_keys 是否連代理金鑰一起作廢。
	 */
	private static function handle_current_site( int $user_id, string $why, bool $with_keys = true ): void {
		global $wpdb;
		$table = YSTableMaker::table( 'agents' );
		// lower_case_table_names=1＋前綴有大寫（WP_）時 SHOW TABLES 回小寫：直接比會永遠當成沒有表，改密碼就不會收回存取權（tail030）。
		if ( ! YSTableMaker::same_table_name( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ), $table ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return; // 這個站沒有本外掛的資料表。
		}
		$tokens = YSTokenRepository::revoke_for_user( $user_id );
		$keys   = $with_keys ? YSAgentRepository::invalidate_keys_for_user( $user_id ) : 0;
		if ( $tokens + $keys <= 0 ) {
			return;
		}
		YSAuditRepository::record(
			[
				'user_id'    => $user_id,
				'result'     => YSAuditRepository::RESULT_SUCCESS,
				'error_code' => $with_keys ? 'password_changed' : 'sessions_revoked',
				'message'    => $with_keys
					? sprintf( /* translators: 1: 原因（例：重設密碼） 2: 權杖數 3: 金鑰數 */ __( '帳號%1$s：撤銷 %2$s 個 OAuth 權杖、作廢 %3$s 把代理金鑰（要在後台重新產生金鑰、重新授權）。', 'ys-mcp' ), $why, $tokens, $keys )
					: sprintf( /* translators: 1: 原因 2: 權杖數 */ __( '帳號%1$s：撤銷 %2$s 個 OAuth 權杖（AI 要重新登入授權；代理金鑰照常可用）。', 'ys-mcp' ), $why, $tokens ),
				'ip'         => YSIpMatcher::client_ip(),
			]
		);
	}
}
