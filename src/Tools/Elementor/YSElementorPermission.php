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
		if ( ! $post instanceof \WP_Post || in_array( $post->post_status, [ 'auto-draft', 'trash', 'inherit' ], true ) || \YangSheep\MCP\Tools\Core\YSPostTools::is_restricted_type( $post->post_type ) ) {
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
