<?php
/**
 * 不載入 WordPress 的測試用：翻譯函式的替身。語言當成繁體中文，原文照樣回傳。
 *
 * 在 ABSPATH 定義之後、載入 src/ 之前 require。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = '' ) { // phpcs:ignore
		unset( $domain );
		return $text;
	}
	function esc_html__( $text, $domain = '' ) { // phpcs:ignore
		unset( $domain );
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
	function esc_attr__( $text, $domain = '' ) { // phpcs:ignore
		unset( $domain );
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
	function esc_html_e( $text, $domain = '' ) { // phpcs:ignore
		echo esc_html__( $text, $domain );
	}
	function esc_attr_e( $text, $domain = '' ) { // phpcs:ignore
		echo esc_attr__( $text, $domain );
	}
	function wp_kses( $html, $allowed = [], $protocols = [] ) { // phpcs:ignore -- 不過濾，只給 YSAdminUi::html() 用。
		unset( $allowed, $protocols );
		return $html;
	}
	function determine_locale() { // phpcs:ignore
		return 'zh_TW';
	}
	function get_locale() { // phpcs:ignore
		return 'zh_TW';
	}
}
