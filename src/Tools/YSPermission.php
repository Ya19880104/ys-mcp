<?php
/**
 * 工具的權限檢查輔助（各工具包共用）
 *
 * 回傳 true 或帶中文訊息的 WP_Error（MCP 端在執行前先呼叫 check_permissions()，訊息直接給 AI 轉告使用者）。
 *
 * @package YangSheep\MCP\Tools
 */

namespace YangSheep\MCP\Tools;

defined( 'ABSPATH' ) || exit;

final class YSPermission {

	/**
	 * 一般能力。
	 *
	 * @param string $cap  能力。
	 * @param string $what 做什麼（訊息用）。
	 * @return true|\WP_Error
	 */
	public static function cap( string $cap, string $what = '' ) {
		if ( current_user_can( $cap ) ) {
			return true;
		}
		return self::deny( $cap, $what );
	}

	/**
	 * 對某個物件的能力（meta capability，例：edit_post 對文章 12）。
	 *
	 * @param string $cap  meta capability。
	 * @param int    $id   物件 ID。
	 * @param string $what 做什麼（訊息用）。
	 * @return true|\WP_Error
	 */
	public static function object_cap( string $cap, int $id, string $what = '' ) {
		if ( $id > 0 && current_user_can( $cap, $id ) ) {
			return true;
		}
		return self::deny( $cap . ' #' . $id, $what );
	}

	/**
	 * 拒絕訊息。
	 *
	 * @param string $cap  缺少的能力。
	 * @param string $what 做什麼。
	 */
	public static function deny( string $cap, string $what = '' ): \WP_Error {
		return new \WP_Error(
			'ys_mcp_forbidden',
			'綁定的 WordPress 帳號沒有權限' . ( '' !== $what ? $what : '執行這個動作' ) . '（需要 ' . $cap . '）。'
		);
	}

	/**
	 * 取整數參數。
	 *
	 * @param mixed  $input 輸入。
	 * @param string $key   鍵。
	 */
	public static function int_arg( $input, string $key ): int {
		return is_array( $input ) && isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? (int) $input[ $key ] : 0;
	}
}
