<?php
/**
 * OAuth 資料清理（每日排程跟著稽核清理一起跑）
 *
 * - 授權碼：過期超過一小時的刪掉（用過的碼留一小時，偵測重用要看得到）。
 * - 權杖：refresh 過期超過一天的列刪掉（不論狀態）。
 * - 客戶端：註冊後一天沒走完授權的、90 天沒用且沒有有效權杖的刪掉。
 * - 使用者被刪或移出本站時，撤銷他的所有權杖（hook）。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

defined( 'ABSPATH' ) || exit;

final class YSOAuthCleanup {

	/**
	 * 執行清理，回傳各類刪除數。
	 *
	 * @return array{codes: int, tokens: int, clients: int}
	 */
	public static function run(): array {
		$codes = 0;
		$tokens = 0;
		for ( $i = 0; $i < 20; $i++ ) {
			$n      = YSCodeRepository::purge_expired();
			$codes += $n;
			if ( $n < 5000 ) {
				break;
			}
		}
		for ( $i = 0; $i < 20; $i++ ) {
			$n       = YSTokenRepository::purge_expired();
			$tokens += $n;
			if ( $n < 5000 ) {
				break;
			}
		}
		return [
			'codes'   => $codes,
			'tokens'  => $tokens,
			'clients' => YSClientRepository::purge_stale(),
		];
	}

	/**
	 * deleted_user：使用者被刪，撤銷他的權杖與授權碼。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function on_user_deleted( $user_id ): void {
		YSTokenRepository::revoke_for_user( (int) $user_id );
	}

	/**
	 * remove_user_from_blog：多站時使用者被移出本站，撤銷他在本站的權杖。
	 *
	 * @param int $user_id 使用者 ID。
	 * @param int $blog_id 站台 ID。
	 */
	public static function on_user_removed_from_blog( $user_id, $blog_id = 0 ): void {
		$switched = $blog_id && (int) $blog_id !== get_current_blog_id();
		if ( $switched ) {
			switch_to_blog( (int) $blog_id );
		}
		YSTokenRepository::revoke_for_user( (int) $user_id );
		if ( $switched ) {
			restore_current_blog();
		}
	}
}
