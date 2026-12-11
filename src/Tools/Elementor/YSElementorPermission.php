<?php
/**
 * elementor 工具包：權限
 *
 * 單頁：edit_post 對該篇＋\Elementor\User::is_current_user_can_edit()（DEV 原始碼核過：含 Elementor 角色管理的排除角色
 * elementor_exclude_user_roles、文章類型是否支援 Elementor、垃圾桶、首頁文章頁與商店頁不可用 Elementor）。
 * 清單類（元件、控制項、Kit）：edit_posts。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSElementorPermission {

	/**
	 * 1.4.0：elementor 工具包另外可以編的不公開類型（只在這個工具包，文章、SEO、REST 通道等其他工具照舊不開放）。
	 * jet-engine：JetEngine 的 listing 範本（Listing Grid 每一格的版面），內容是 Elementor 版面、沒有訪客資料；
	 * JetEngine 只在註冊當下的使用者有 edit_posts 時才把它設成 public，MCP 請求在那之後才認出使用者，所以一般的判斷會當成不公開。
	 */
	public const EXTRA_TYPES = [ 'jet-engine' ];

	/**
	 * elementor 工具包不能讀寫的類型：交易類型、不公開的類型（EXTRA_TYPES 例外）。
	 *
	 * @param string $type 文章類型。
	 */
	public static function restricted_type( string $type ): bool {
		if ( \YangSheep\MCP\Tools\Core\YSPostTools::is_transaction_type( $type ) ) {
			return true;
		}
		return ! in_array( $type, self::EXTRA_TYPES, true ) && \YangSheep\MCP\Tools\Core\YSPostTools::is_restricted_type( $type );
	}

	/**
	 * 一般：edit_posts。
	 *
	 * @return true|\WP_Error
	 */
	public static function general() {
		return YSPermission::cap( 'edit_posts', '使用 Elementor 工具' );
	}

	/**
	 * 單頁：edit_post＋Elementor 編輯權。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function edit( $input = null ) {
		$id   = YSPermission::int_arg( $input, 'post_id' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || in_array( $post->post_status, [ 'auto-draft', 'trash', 'inherit' ], true ) || self::restricted_type( $post->post_type ) ) {
			return new \WP_Error( 'ys_mcp_post_not_found', '找不到文章或頁面 #' . $id . '（或已在垃圾桶）。' );
		}
		$check = YSPermission::object_cap( 'edit_post', $post->ID, '編輯這篇內容' );
		if ( true !== $check ) {
			return $check;
		}
		if ( class_exists( '\Elementor\User' ) && ! \Elementor\User::is_current_user_can_edit( $post->ID ) ) {
			return new \WP_Error( 'ys_mcp_forbidden', '綁定的 WordPress 帳號不能用 Elementor 編輯這篇（Elementor「角色管理」排除了這個角色，或這個文章類型沒開 Elementor，或它是商店頁／文章列表頁）。' );
		}
		return true;
	}
}
