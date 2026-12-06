<?php
/**
 * 自訂器（Customizer）的共用環境（1.1.0）
 *
 * Blocksy 寫入工具與小工具工具都只走 WordPress 核心的自訂器草稿（customize_changeset），不直接寫 theme_mods 或 widget option。
 * 這裡提供同一個 PHP 程序共用的、已經註冊好設定的 WP_Customize_Manager：
 * - 自己建一個：帶一個新產生的 changeset_uuid、branching=true（不會載入或接上站上任何一份草稿，包括別人在自訂器存的），
 *   settings_previewed=false（不預覽、不改讀到的值），不載入選單元件 nav_menus（不改選單；它會在 customize_register 建一大堆選單設定）。
 * - 全域 $wp_customize 已經存在、customize_register 也跑過時（同一個程序只能註冊一次），只有它沒在預覽、也沒綁著任何草稿才借用；
 *   請求網址帶了 customize_changeset_uuid（或 wp_customize=on）時核心建的全域自訂器綁著那份草稿、讀到的是預覽值，不借用、回錯誤。
 * - 核心發布時會暫時把 manager 綁到要發布的草稿（_changeset_uuid／_changeset_post_id／_changeset_data），
 *   中途出錯會留著；publish() 結束（不論成功或出錯）一律把綁定改回這個 manager 自己的 uuid（reset_binding()）。
 *   比照核心 _wp_customize_publish_changeset()：先註冊核心的控制項，再跑一次 customize_register。
 * - 同一個程序只能跑一次 customize_register：Blocksy 的 customize_register 用 require（不是 require_once）載入類別檔，
 *   跑第二次會重複宣告類別而中止。所以核准前驗證、執行、發布都共用這一個。
 * - Blocksy 只在自訂器請求時載入它的自訂器程式（inc/customizer/init.php：註冊所有設定、掛 sanitize）；
 *   其他請求由這裡載入一次，才拿得到 Blocksy 註冊的設定（$manager->get_setting()）。
 * - 小工具的設定（widget_*[n]、sidebars_widgets[...]）在非後台請求不會在 customize_register 註冊，一律用 add_dynamic_settings()。
 *
 * @package YangSheep\MCP\Tools\Customizer
 */

namespace YangSheep\MCP\Tools\Customizer;

defined( 'ABSPATH' ) || exit;

final class YSCustomizerContext {

	/** @var \WP_Customize_Manager|null 這個程序共用的 manager。 */
	private static $manager = null;

	/** @var string 共用 manager 自己的 changeset_uuid（不對應任何草稿）。 */
	private static $uuid = '';

	/**
	 * 註冊好設定的 manager。
	 *
	 * @return \WP_Customize_Manager|\WP_Error
	 */
	public static function manager() {
		global $wp_customize;
		if ( self::$manager instanceof \WP_Customize_Manager ) {
			return self::$manager;
		}
		if ( $wp_customize instanceof \WP_Customize_Manager && did_action( 'customize_register' ) ) {
			if ( $wp_customize->is_preview() || null !== $wp_customize->changeset_post_id() ) {
				return new \WP_Error( 'ys_mcp_customizer_unavailable', '這個請求的自訂器正在預覽一份草稿（網址帶了 customize_changeset_uuid 或 wp_customize），YS MCP 不借用它，沒有讀寫任何東西。請拿掉這些參數再呼叫工具。' );
			}
			self::$manager = $wp_customize;
			self::$uuid    = (string) $wp_customize->changeset_uuid();
			return self::$manager;
		}
		if ( did_action( 'customize_register' ) ) {
			return new \WP_Error( 'ys_mcp_customizer_unavailable', '這個請求已經跑過自訂器的註冊，無法再建一次（同一個程序只能註冊一次），請重新呼叫工具。' );
		}
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
		$skip_menus = static function ( $components ) {
			return array_values( array_diff( (array) $components, [ 'nav_menus' ] ) );
		};
		$uuid = wp_generate_uuid4();
		add_filter( 'customize_loaded_components', $skip_menus, PHP_INT_MAX );
		try {
			// 明確給一個新的 uuid、開 branching：不讓核心去找「最新的未發布草稿」接上（那可能是別人的或 YS 的草稿）。
			$manager = new \WP_Customize_Manager(
				[
					'changeset_uuid'     => $uuid,
					'branching'          => true,
					'settings_previewed' => false,
				]
			);
		} finally {
			remove_filter( 'customize_loaded_components', $skip_menus, PHP_INT_MAX );
		}
		self::$uuid = $uuid;
		// 主題的自訂器程式要在 manager 建好之後才載：Blocksy 的 sync.php 宣告 WP_Customize_Partial 的子類別，
		// 那個核心類別是 manager 建立時（選擇性重新整理元件）才載入的。
		self::load_theme_customizer();
		// 註冊期間有些外掛讀全域 $wp_customize（而不是參數），暫時設成這個 manager；它沒有在預覽（is_preview() 是 false）。
		$previous     = $wp_customize;
		$wp_customize = $manager; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		try {
			remove_action( 'customize_register', [ $manager, 'register_controls' ] );
			$manager->register_controls();
			do_action( 'customize_register', $manager ); // phpcs:ignore WordPress.NamingConventions.PrefixAllNames.NonPrefixedHooknameFound -- 核心的 hook
		} finally {
			$wp_customize = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		self::$manager = $manager;
		return $manager;
	}

	/**
	 * Blocksy 的自訂器程式（只在自訂器請求時由主題載入）。已經載過（init.php 的函式在，或見 theme_customizer_loaded()）就不載。
	 */
	private static function load_theme_customizer(): void {
		if ( 'blocksy' !== get_template() || function_exists( 'blocksy_customizer_register_options' ) ) {
			return;
		}
		if ( self::theme_customizer_loaded() ) {
			return;
		}
		$file = get_template_directory() . '/inc/customizer/init.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}

	/**
	 * 判斷 Blocksy 的 validator.php、sync.php 載過沒有用的函式 => 它沒包 function_exists 時所在的檔（路徑結尾）。
	 * - blocksy_get_frontend_selector_for_prefix：sync.php（到 2.1.64 都沒包）。
	 * - blocksy_sanitize_builder_value：2.1.60 以前只在 validator.php（沒包）；2.1.61 起移到每次都載入的 inc/helpers.php（有包），
	 *   validator.php 裡的函式也都包了。
	 * 只看函式存不存在會把「搬到每次都載入的檔」誤判成載過（2.1.61 的缺陷），所以一律看定義在哪個檔。
	 */
	private const LOADED_SENTINELS = [
		'blocksy_get_frontend_selector_for_prefix' => '/inc/customizer/sync.php',
		'blocksy_sanitize_builder_value'           => '/inc/customizer/validator.php',
	];

	/**
	 * Blocksy 的 inc/customizer/init.php 會 require（不是 require_once）validator.php 與 sync.php；
	 * 裡面有沒包 function_exists 的函式，已經被載入過就不能再載（重複宣告會中止）。
	 * 函式定義在別的檔（Blocksy 搬到每次都載入的檔、外面包 function_exists）不算載過：Blocksy 自己在自訂器請求也是先載那個檔再載 init.php，
	 * 這時 validator.php、sync.php 裡的同名函式一定有包，載入不會重複宣告。
	 */
	private static function theme_customizer_loaded(): bool {
		foreach ( self::LOADED_SENTINELS as $function => $suffix ) {
			if ( self::defined_in( $function, $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 函式是否存在且定義在路徑結尾為 $suffix 的檔案（斜線方向不拘）。
	 *
	 * @param string $function 函式名稱。
	 * @param string $suffix   檔案路徑結尾，用 / 分隔。
	 */
	public static function defined_in( string $function, string $suffix ): bool {
		if ( ! function_exists( $function ) ) {
			return false;
		}
		try {
			$file = ( new \ReflectionFunction( $function ) )->getFileName();
		} catch ( \ReflectionException $e ) {
			return false;
		}
		if ( ! is_string( $file ) || '' === $file ) {
			return false;
		}
		$file = str_replace( '\\', '/', $file );
		return substr( $file, -strlen( $suffix ) ) === $suffix;
	}

	/**
	 * 清掉 manager 記住的「送進來的值」（_post_values）。發布時 Blocksy 的 customize_save 會用 set_post_value() 放清理過的頁首值，
	 * 留著的話同一個程序下一次發布會蓋過草稿裡的值。
	 *
	 * @param \WP_Customize_Manager $manager manager。
	 */
	public static function reset_post_values( \WP_Customize_Manager $manager ): void {
		$reset = \Closure::bind(
			static function ( \WP_Customize_Manager $m ): void {
				$m->_post_values = [];
			},
			null,
			\WP_Customize_Manager::class
		);
		$reset( $manager );
	}

	/**
	 * 把 manager 的草稿綁定改回它自己的 uuid（不對應任何草稿）。核心 _publish_changeset_values() 發布時暫時改成要發布的草稿，
	 * 中途拋出例外就不會改回來；留著的話同一個程序之後的 manager 會綁著那份草稿。
	 *
	 * @param \WP_Customize_Manager $manager manager。
	 */
	public static function reset_binding( \WP_Customize_Manager $manager ): void {
		if ( '' === self::$uuid || $manager !== self::$manager ) {
			return;
		}
		$reset = \Closure::bind(
			static function ( \WP_Customize_Manager $m, string $uuid ): void {
				$m->_changeset_uuid    = $uuid;
				$m->_changeset_post_id = null;
				$m->_changeset_data    = null;
			},
			null,
			\WP_Customize_Manager::class
		);
		$reset( $manager, self::$uuid );
	}

	/**
	 * 發布一份草稿：交給核心（wp_publish_post → _wp_customize_publish_changeset → 每個設定照自己的 save() 存）。
	 * 核心那段用全域 $wp_customize，這段期間設成註冊好的 manager。結束後（不論成功或出錯）把綁定改回來。
	 *
	 * @param int      $post_id     changeset 文章 ID。
	 * @param string[] $setting_ids 草稿裡的設定 ID（多維的選項設定先重讀根值，見 refresh_roots()）。
	 * @return true|\WP_Error
	 */
	public static function publish( int $post_id, array $setting_ids = [] ) {
		global $wp_customize;
		$manager = self::manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		if ( false === has_action( 'transition_post_status', '_wp_customize_publish_changeset' ) ) {
			return new \WP_Error( 'ys_mcp_customizer_unavailable', '這個站拿掉了 WordPress 發布自訂器草稿的程式（_wp_customize_publish_changeset），沒有發布。' );
		}
		self::refresh_roots( $setting_ids );
		$previous     = $wp_customize;
		$wp_customize = $manager; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		self::reset_post_values( $manager );
		try {
			wp_publish_post( $post_id );
		} finally {
			self::reset_post_values( $manager );
			self::reset_binding( $manager );
			$wp_customize = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		return true;
	}

	/**
	 * 多維的選項設定（sidebars_widgets[…]、widget_block[…]）：核心把整個選項的根值記在 WP_Customize_Setting 的靜態快取，
	 * 同一個程序第一次建立這個設定時讀一次，之後存檔是「快取的根值＋這次的鍵」整份寫回。這個程序裡選項被別的路徑改過
	 * （例：還原快照）時根值就舊了，發布前先重讀，避免把舊的根值寫回去。
	 *
	 * @param string[] $setting_ids 設定 ID。
	 */
	public static function refresh_roots( array $setting_ids ): void {
		$bases = [];
		foreach ( $setting_ids as $setting_id ) {
			if ( preg_match( '/^([^\[]+)\[/', (string) $setting_id, $m ) ) {
				$bases[ $m[1] ] = true;
			}
		}
		if ( [] === $bases || ! class_exists( '\WP_Customize_Setting' ) || ! property_exists( '\WP_Customize_Setting', 'aggregated_multidimensionals' ) ) {
			return;
		}
		$refresh = \Closure::bind(
			static function ( array $names ): void {
				foreach ( $names as $name ) {
					if ( isset( \WP_Customize_Setting::$aggregated_multidimensionals['option'][ $name ] ) ) {
						wp_cache_delete( $name, 'options' );
						\WP_Customize_Setting::$aggregated_multidimensionals['option'][ $name ]['root_value'] = get_option( $name, [] );
					}
				}
			},
			null,
			\WP_Customize_Setting::class
		);
		wp_cache_delete( 'alloptions', 'options' );
		$refresh( array_keys( $bases ) );
	}

	/**
	 * 寫完主題設定或小工具後，讓主題用新的值重產動態樣式（發布、還原都呼叫）。
	 *
	 * Blocksy 在 REST、WP-CLI 這類請求（不是後台、不是預覽、不是 AJAX）會把 theme_mods 快取在程序裡，只讀一次；
	 * 同一個程序先讀過舊值，核心發布時呼叫的 customize_save_after 讓它重產的 global.css 還是舊的（例如調色盤沒變）。
	 * 所以這裡先清掉 Blocksy 的快取再重產。
	 *
	 * @param bool $fire_save_after 是否呼叫 customize_save_after：還原是直接寫選項，要呼叫；發布時核心已經呼叫過，不再呼叫。
	 */
	public static function after_save( bool $fire_save_after = true ): void {
		self::wipe_theme_cache();
		$before = did_action( 'blocksy:dynamic-css:refresh-caches' );
		if ( $fire_save_after ) {
			$manager = self::manager();
			if ( $manager instanceof \WP_Customize_Manager ) {
				do_action( 'customize_save_after', $manager ); // phpcs:ignore WordPress.NamingConventions.PrefixAllNames.NonPrefixedHooknameFound -- 核心的 hook
			}
		}
		if ( 'blocksy' === get_template() && did_action( 'blocksy:dynamic-css:refresh-caches' ) === $before ) {
			do_action( 'blocksy:dynamic-css:refresh-caches' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllNames.NonPrefixedHooknameFound -- Blocksy 的 hook
		}
	}

	/**
	 * 清掉 Blocksy 在這個程序裡快取的 theme_mods（Blocksy\Database::wipe_cache()）。不是 Blocksy 或沒有這個方法就不動。
	 */
	private static function wipe_theme_cache(): void {
		if ( 'blocksy' !== get_template() || ! function_exists( 'blocksy_manager' ) ) {
			return;
		}
		$theme = blocksy_manager();
		$db    = is_object( $theme ) && isset( $theme->db ) ? $theme->db : null;
		if ( is_object( $db ) && method_exists( $db, 'wipe_cache' ) ) {
			$db->wipe_cache();
		}
	}
}
