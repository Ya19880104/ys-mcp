<?php
/**
 * option 寫入封鎖清單（設計稿 §3.5）
 *
 * 網站身分（網址、管理員信箱）、註冊與預設角色、外掛與主題啟用、角色表、排程、密鑰與 salt、
 * 更新暫存（升級器會從裡面讀下載網址）、上傳路徑一律不准經 MCP 寫入。
 * 另外封鎖幾組前綴：所有 transient、本外掛與 Hub Client 自己的、YS CART（要走 yscart 工具包的服務層）、
 * YS MENU（登入安全設定，要走 ysmenu 工具包）。
 * sec1 追加：小工具（widget_*、sidebars_widgets）、主題設定（theme_mods_*）、固定網址規則（rewrite_rules）、
 * 所有 YS 外掛（ys_*）、WooCommerce（woocommerce_*、wc_*）與常見金流／物流外掛的設定——這些存的是前台會原樣
 * 輸出的 HTML、付款與出貨行為，或 AI 不該碰的帳務設定。
 *
 * 清單可以用 filter ys_mcp_blocked_options 加項目，但不能拿掉內建的。
 *
 * 自建模組：module-option-patch 改「被偵測為自建模組、而且 option 屬於該模組」的設定時用模組模式
 * （is_write_blocked( $name, true )）：只放行裸的 ys_ 前綴，其他全部照擋——包含 ys_mcp_、ys_hub_、ys_ec_、ys_cart_、
 * ys_admin_menu_、YS CART 供應商生命週期鍵（ys_provider_、ys_capability_、ys_methods_）。產品型外掛的其他 ys_* 設定由
 * Tools\Modules\YSModuleOptionGuard 另外擋。核心 option-update 永遠用一般模式（ys_* 一律封鎖）。
 *
 * @package YangSheep\MCP\Security
 */

namespace YangSheep\MCP\Security;

defined( 'ABSPATH' ) || exit;

final class YSOptionGuard {

	/** 完全相同（不分大小寫）就封鎖。 */
	public const BLOCKED = [
		'siteurl',
		'home',
		'admin_email',
		'new_admin_email',
		'adminhash',
		'users_can_register',
		'default_role',
		'active_plugins',
		'active_sitewide_plugins',
		'wp_force_deactivated_plugins',
		'recently_activated',
		'uninstall_plugins',
		'auto_update_plugins',
		'auto_update_themes',
		'template',
		'stylesheet',
		'current_theme',
		'theme_switched',
		'db_version',
		'initial_db_version',
		'db_upgraded',
		'wp_user_roles',
		'cron',
		'upload_path',
		'upload_url_path',
		'fileupload_url',
		'mailserver_url',
		'mailserver_login',
		'mailserver_pass',
		'mailserver_port',
		'auth_key',
		'secure_auth_key',
		'logged_in_key',
		'nonce_key',
		'auth_salt',
		'secure_auth_salt',
		'logged_in_salt',
		'nonce_salt',
		'secret_key',
		'wordpress_api_key',
		'can_compress_scripts',
		'fresh_site',
		'sidebars_widgets',
		'rewrite_rules',
	];

	/** 開頭符合就封鎖。 */
	public const BLOCKED_PREFIXES = [
		'_transient_',
		'_site_transient_',
		'ys_mcp_',
		'ys_hub_',
		'connectors_',
		'ys_ec_',
		'ys_cart_',
		'ys_admin_menu_',
		'ys_provider_',
		'ys_capability_',
		'ys_methods_',
		self::BARE_YS_PREFIX,
		'widget_',
		'theme_mods_',
		'woocommerce_',
		'woocommerce-',
		'wc_',
		'wc-',
		'ecpay',
		'ry_',
		'newebpay',
		'payuni',
		'linepay',
		'line_pay',
		'line-pay',
		'jkopay',
		'jko_',
		'tappay',
		'smilepay',
		'pchomepay',
		'ezpay',
		'paynow',
		'hct_',
		'tcat_',
		'stripe',
		'paypal',
		'ppcp',
		'square',
		'braintree',
		'mollie',
		'klarna',
		'adyen',
		'razorpay',
		'authorize_net',
		'amazon_pay',
		'helcim',
		'shopline',
		'fluent_cart',
		'fluent-cart',
		'fluentcart',
		'fct_',
		'edd_',
	];

	/** 所有 YS 外掛的設定（一般模式封鎖；模組模式只拿掉這一條）。 */
	public const BARE_YS_PREFIX = 'ys_';

	/**
	 * 這個 option 能不能經 MCP 寫入。
	 *
	 * @param string $option       option 名稱。
	 * @param bool   $module_owned 模組模式：呼叫端已確認 option 屬於被偵測到的自建模組（非產品型），只放行裸 ys_ 前綴。
	 * @return bool true＝封鎖。
	 */
	public static function is_write_blocked( string $option, bool $module_owned = false ): bool {
		global $wpdb;

		// 資料庫的 option_name 定序不分大小寫、也不分重音（SiteURL、sitéurl 都會寫到 siteurl，結尾空白也會被忽略），
		// 所以只收 ASCII 英數與 _-.: 的名稱，再一律轉小寫比對；其他字元或超過欄位長度直接封鎖。
		$name = strtolower( $option );
		if ( '' === $name || strlen( $name ) > 191 || ! preg_match( '/^[a-z0-9_\-\.:]+$/', $name ) ) {
			return true;
		}

		$exact    = self::BLOCKED;
		$exact[]  = strtolower( $wpdb->prefix . 'user_roles' ); // 角色表的 option 名稱帶資料表前綴
		$prefixes = self::BLOCKED_PREFIXES;
		if ( $module_owned ) {
			$prefixes = array_values( array_diff( $prefixes, [ self::BARE_YS_PREFIX ] ) );
		}

		/**
		 * 額外封鎖的 option（完全相同）或前綴（結尾 *）。只能加，不能拿掉內建的。
		 *
		 * @param string[] $extra 額外項目。
		 */
		$extra = apply_filters( 'ys_mcp_blocked_options', [] );
		foreach ( (array) $extra as $item ) {
			if ( ! is_string( $item ) || '' === trim( $item ) ) {
				continue;
			}
			$item = strtolower( trim( $item ) );
			if ( '*' === substr( $item, -1 ) ) {
				$prefixes[] = substr( $item, 0, -1 );
			} else {
				$exact[] = $item;
			}
		}

		if ( in_array( $name, $exact, true ) ) {
			return true;
		}
		foreach ( $prefixes as $prefix ) {
			if ( '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}
		return false;
	}
}
