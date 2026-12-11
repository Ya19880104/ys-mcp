<?php
/**
 * JetEngine 工具包：環境——模組與元件有沒有開、找 CCT 與選項頁、權限判斷（照 JetEngine 原始碼的判斷方式）。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Tools\JetEngine;

defined( 'ABSPATH' ) || exit;

/**
 * JetEngine 存取點。只讀 JetEngine 自己公開的物件與方法。
 */
final class YSJetEnv {

	/** JetEngine 的 CCT 模組代稱。 */
	public const CCT_MODULE = 'custom-content-types';

	/**
	 * JetEngine 有沒有載入。
	 */
	public static function jet_loaded(): bool {
		return function_exists( 'jet_engine' ) && is_object( jet_engine() );
	}

	/**
	 * CCT 模組狀態：active、inactive、unknown（JetEngine 還沒初始化模組，例如 init 之前）。
	 */
	public static function cct_state(): string {
		if ( ! self::jet_loaded() ) {
			return 'inactive';
		}
		$modules = jet_engine()->modules ?? null;
		if ( ! is_object( $modules ) || ! method_exists( $modules, 'is_module_active' ) ) {
			return 'unknown';
		}
		return $modules->is_module_active( self::CCT_MODULE ) ? 'active' : 'inactive';
	}

	/**
	 * CCT 管理器（JetEngine 的 Custom_Content_Types\Manager）。
	 *
	 * @return object|\WP_Error
	 */
	public static function cct_manager() {
		$inactive = new \WP_Error( 'ys_mcp_jet_cct_inactive', 'JetEngine 沒有啟用，或它的「Custom Content Types」模組沒有開，內容類型（CCT）工具不能用。請網站管理員到 JetEngine → 模組開啟。' );
		if ( 'active' !== self::cct_state() ) {
			return $inactive;
		}
		$class = '\Jet_Engine\Modules\Custom_Content_Types\Module';
		if ( ! class_exists( $class ) ) {
			return $inactive;
		}
		$manager = $class::instance()->manager ?? null;
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'get_content_types' ) ) {
			return new \WP_Error( 'ys_mcp_jet_not_ready', 'JetEngine 的內容類型（CCT）管理器在這個請求裡還沒載入完成，這次沒有讀寫。請再送一次；一直出現請網站管理員確認 JetEngine 的版本與「Custom Content Types」模組。' );
		}
		return $manager;
	}

	/**
	 * 已註冊的 CCT：代稱 => JetEngine 的 Factory。
	 *
	 * @return array<string, object>
	 */
	public static function cct_types(): array {
		$manager = self::cct_manager();
		if ( is_wp_error( $manager ) ) {
			return [];
		}
		$out = [];
		foreach ( (array) $manager->get_content_types() as $slug => $factory ) {
			if ( is_object( $factory ) && isset( $factory->db ) ) {
				$out[ (string) $slug ] = $factory;
			}
		}
		return $out;
	}

	/**
	 * 找一個 CCT。
	 *
	 * @param string $slug 代稱。
	 * @return object|\WP_Error JetEngine 的 Factory。
	 */
	public static function cct( string $slug ) {
		$manager = self::cct_manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		$factory = '' !== $slug ? $manager->get_content_types( $slug ) : false;
		if ( ! is_object( $factory ) || ! isset( $factory->db ) ) {
			return new \WP_Error( 'ys_mcp_jet_cct_not_found', sprintf( '找不到內容類型「%s」。先用 ys-mcp/jetengine-cct-list 查代稱（slug）。', $slug ) );
		}
		return $factory;
	}

	/**
	 * CCT 的名稱。
	 *
	 * @param object $factory JetEngine 的 Factory。
	 */
	public static function cct_name( $factory ): string {
		$name = $factory->get_arg( 'name', '' );
		return is_string( $name ) && '' !== $name ? $name : (string) $factory->get_arg( 'slug', '' );
	}

	/**
	 * 目前帳號能不能動這個 CCT：照 JetEngine 後台（Factory::user_has_access()：CCT 設定的 capability，
	 * 沒設＝manage_options，再過 JetEngine 的 filter）。
	 *
	 * @param object $factory JetEngine 的 Factory。
	 * @return true|\WP_Error
	 */
	public static function cct_access( $factory ) {
		if ( (bool) $factory->user_has_access() ) {
			return true;
		}
		return new \WP_Error(
			'ys_mcp_jet_forbidden',
			sprintf( '綁定的 WordPress 帳號沒有內容類型「%s」的權限（JetEngine 設定要能力 %s）。', self::cct_name( $factory ), (string) $factory->user_cap() )
		);
	}

	/**
	 * 用 ARRAY_A 格式跑 CCT 的資料庫查詢，跑完還原（JetEngine 自己的快速編輯也這樣保護，避免別的外掛把格式切成物件）。
	 *
	 * @param object   $factory JetEngine 的 Factory。
	 * @param callable $fn      收到 JetEngine 的 DB 物件。
	 * @return mixed
	 */
	public static function cct_query( $factory, callable $fn ) {
		$db   = $factory->db;
		$flag = $db->get_format_flag();
		$db->set_format_flag( ARRAY_A );
		try {
			return $fn( $db );
		} finally {
			$db->set_format_flag( $flag );
		}
	}

	/**
	 * 讀一筆（不用 JetEngine 的單筆快取，讀到的是資料庫現在的值）。
	 *
	 * @param object $factory JetEngine 的 Factory。
	 * @param int    $id      _ID。
	 * @return array<string, mixed>|null
	 */
	public static function cct_item( $factory, int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		return self::cct_query(
			$factory,
			static function ( $db ) use ( $id ) {
				$db->reset_found_items_cache();
				$item = $db->get_item( $id );
				$db->reset_found_items_cache();
				return is_array( $item ) ? $item : null;
			}
		);
	}

	/**
	 * JetEngine 的選項頁元件。
	 *
	 * @return object|\WP_Error
	 */
	public static function options_component() {
		if ( ! self::jet_loaded() ) {
			return new \WP_Error( 'ys_mcp_jet_inactive', 'JetEngine 沒有啟用，選項頁工具不能用。' );
		}
		$component = jet_engine()->options_pages ?? null;
		if ( ! is_object( $component ) || ! isset( $component->registered_pages ) ) {
			return new \WP_Error( 'ys_mcp_jet_options_inactive', 'JetEngine 的選項頁元件沒有載入，選項頁工具不能用。' );
		}
		return $component;
	}

	/**
	 * 已註冊的選項頁：代稱 => JetEngine 的 Jet_Engine_Options_Page_Factory。
	 *
	 * @return array<string, object>
	 */
	public static function options_pages(): array {
		$component = self::options_component();
		if ( is_wp_error( $component ) || ! is_array( $component->registered_pages ) ) {
			return [];
		}
		$out = [];
		foreach ( $component->registered_pages as $slug => $page ) {
			if ( is_object( $page ) && isset( $page->page ) && is_array( $page->page ) ) {
				$out[ (string) $slug ] = $page;
			}
		}
		return $out;
	}

	/**
	 * 找一個選項頁。
	 *
	 * @param string $slug 代稱。
	 * @return object|\WP_Error
	 */
	public static function options_page( string $slug ) {
		$component = self::options_component();
		if ( is_wp_error( $component ) ) {
			return $component;
		}
		$pages = self::options_pages();
		if ( '' === $slug || ! isset( $pages[ $slug ] ) ) {
			return new \WP_Error( 'ys_mcp_jet_page_not_found', sprintf( '找不到選項頁「%s」。先用 ys-mcp/jetengine-options-pages-list 查代稱（slug）。', $slug ) );
		}
		return $pages[ $slug ];
	}

	/**
	 * 選項頁的名稱。
	 *
	 * @param object $page 選項頁。
	 */
	public static function page_name( $page ): string {
		$name = $page->page['labels']['name'] ?? '';
		return is_string( $name ) && '' !== $name ? $name : (string) $page->slug;
	}

	/**
	 * 選項頁要的能力（JetEngine 註冊選單與儲存時用的 capability；沒設＝manage_options）。
	 *
	 * @param object $page 選項頁。
	 */
	public static function page_capability( $page ): string {
		$cap = $page->page['capability'] ?? '';
		return is_string( $cap ) && '' !== $cap ? $cap : 'manage_options';
	}

	/**
	 * 目前帳號能不能讀寫這個選項頁。
	 *
	 * @param object $page 選項頁。
	 * @return true|\WP_Error
	 */
	public static function options_access( $page ) {
		$cap = self::page_capability( $page );
		if ( current_user_can( $cap ) ) {
			return true;
		}
		return new \WP_Error(
			'ys_mcp_jet_forbidden',
			sprintf( '綁定的 WordPress 帳號沒有選項頁「%s」的權限（JetEngine 設定要能力 %s）。', self::page_name( $page ), $cap )
		);
	}

	/**
	 * JetEngine 的 Query Builder 管理器。
	 *
	 * @return object|\WP_Error
	 */
	public static function query_manager() {
		if ( ! self::jet_loaded() ) {
			return new \WP_Error( 'ys_mcp_jet_inactive', 'JetEngine 沒有啟用，Query Builder 工具不能用。' );
		}
		$class = '\Jet_Engine\Query_Builder\Manager';
		if ( ! class_exists( $class ) ) {
			return new \WP_Error( 'ys_mcp_jet_query_inactive', 'JetEngine 的 Query Builder 沒有載入。' );
		}
		$manager = $class::instance();
		if ( ! is_object( $manager ) || ! is_object( $manager->data ?? null ) || ! function_exists( 'jet_engine_safe_unserialize_array' ) ) {
			return new \WP_Error( 'ys_mcp_jet_not_ready', 'JetEngine 的 Query Builder 在這個請求裡還沒載入完成，這次沒有讀寫。請再送一次；一直出現請網站管理員確認 JetEngine 的版本。' );
		}
		return $manager;
	}
}
