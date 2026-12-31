<?php
/**
 * core：外掛與主題（列、檢查更新、啟用、停用、更新；v0.2）
 *
 * 啟用、停用、更新、換主題一律要核准（YSAbilityPolicy::ALWAYS_APPROVAL），而且都只處理「已經安裝」的東西：
 * 不提供從 zip 或網址安裝、也不提供刪除。YS MCP 自己不能被停用或從這裡更新（請從後台），
 * 多站的「只能網路啟用」外掛、已網路啟用的外掛也不從這裡動（要網路管理員）。
 * 更新用 WordPress 內建的 Plugin_Upgrader／Theme_Upgrader（Automatic 外觀，不輸出畫面）；
 * 外掛原本是啟用的，更新完照 WordPress 後台的做法再啟用回來。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSExtensionTools {

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$cat    = 'ys-mcp-core-site';
		$plugin = [
			'type'        => 'string',
			'minLength'   => 3,
			'maxLength'   => 200,
			'description' => '外掛檔案（plugins-list 的 plugin 欄，例：akismet/akismet.php）。',
		];
		$theme  = [
			'type'        => 'string',
			'minLength'   => 1,
			'maxLength'   => 100,
			'description' => '主題資料夾名稱（themes-list 的 stylesheet 欄）。',
		];
		return [
			'plugins-list'      => [
				'label'        => '列出外掛',
				'description'  => '列出已安裝的外掛：名稱、版本、是否啟用、有沒有可用更新（資料來自上次檢查，要最新先跑 updates-check）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'activate_plugins',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'status' => [ 'type' => 'string', 'enum' => [ 'all', 'active', 'inactive', 'update' ], 'default' => 'all' ],
						'search' => [ 'type' => 'string', 'maxLength' => 100 ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_plugins' ],
				'permission'   => static fn() => YSPermission::cap( 'activate_plugins', '列出外掛' ),
			],
			'updates-check'     => [
				'label'        => '檢查外掛與主題更新',
				'description'  => '向 WordPress.org（和外掛自己的更新來源）檢查外掛與主題有沒有新版，回傳可更新的清單。不會更新任何東西。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'update_plugins',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'check_updates' ],
				'permission'   => static fn() => YSPermission::cap( 'update_plugins', '檢查更新' ),
			],
			'plugin-activate'   => [
				'label'        => '啟用外掛',
				'description'  => '啟用一個已安裝的外掛（永遠要管理員核准）。外掛啟用時會跑它自己的安裝程式，可能改資料庫。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'activate_plugins',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => self::one( 'plugin', $plugin ),
				'execute'      => [ self::class, 'activate_plugin' ],
				'permission'   => [ self::class, 'can_activate' ],
				'validate'     => [ self::class, 'validate_activate' ],
				'preview'      => [ self::class, 'preview_plugin' ],
			],
			'plugin-deactivate' => [
				'label'        => '停用外掛',
				'description'  => '停用一個啟用中的外掛（永遠要管理員核准）。不能停用 YS MCP 本身；網路啟用的外掛不從這裡停用。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'activate_plugins',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => self::one( 'plugin', $plugin ),
				'execute'      => [ self::class, 'deactivate_plugin' ],
				'permission'   => [ self::class, 'can_activate' ],
				'validate'     => [ self::class, 'validate_deactivate' ],
				'preview'      => [ self::class, 'preview_plugin' ],
			],
			'plugin-update'     => [
				'label'        => '更新外掛',
				'description'  => '把一個有可用更新的外掛更新到新版（永遠要管理員核准；先跑 updates-check）。YS MCP 本身請從後台更新。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'update_plugins',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => self::one( 'plugin', $plugin ),
				'execute'      => [ self::class, 'update_plugin' ],
				'permission'   => static fn() => YSPermission::cap( 'update_plugins', '更新外掛' ),
				'validate'     => [ self::class, 'validate_update_plugin' ],
				'preview'      => [ self::class, 'preview_plugin' ],
			],
			'themes-list'       => [
				'label'        => '列出主題',
				'description'  => '列出已安裝的主題：名稱、版本、是否使用中、上層主題、是不是區塊主題、有沒有可用更新。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'switch_themes',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_themes' ],
				'permission'   => static fn() => YSPermission::cap( 'switch_themes', '列出主題' ),
			],
			'theme-activate'    => [
				'label'        => '切換主題',
				'description'  => '把網站換成另一個已安裝的主題（永遠要管理員核准）。換主題會改變整站外觀、小工具與選單位置。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'switch_themes',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => self::one( 'stylesheet', $theme ),
				'execute'      => [ self::class, 'activate_theme' ],
				'permission'   => static fn() => YSPermission::cap( 'switch_themes', '切換主題' ),
				'validate'     => [ self::class, 'validate_theme_activate' ],
				'preview'      => [ self::class, 'preview_theme' ],
			],
			'theme-update'      => [
				'label'        => '更新主題',
				'description'  => '把一個有可用更新的主題更新到新版（永遠要管理員核准；先跑 updates-check）。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'update_themes',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => self::one( 'stylesheet', $theme ),
				'execute'      => [ self::class, 'update_theme' ],
				'permission'   => static fn() => YSPermission::cap( 'update_themes', '更新主題' ),
				'validate'     => [ self::class, 'validate_theme_update' ],
				'preview'      => [ self::class, 'preview_theme' ],
			],
		];
	}

	/**
	 * 只有一個必填欄位的 schema。
	 *
	 * @param string               $key    欄位。
	 * @param array<string, mixed> $schema 欄位 schema。
	 * @return array<string, mixed>
	 */
	private static function one( string $key, array $schema ): array {
		return [
			'type'                 => 'object',
			'properties'           => [ $key => $schema ],
			'required'             => [ $key ],
			'additionalProperties' => false,
		];
	}

	/** 載入外掛相關函式。 */
	private static function load(): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'wp_update_plugins' ) ) {
			require_once ABSPATH . WPINC . '/update.php';
		}
	}

	/* ───────────── 外掛 ───────────── */

	/**
	 * YS MCP 自己的外掛檔名。
	 */
	public static function self_plugin(): string {
		return defined( 'YS_MCP_BASENAME' ) ? (string) YS_MCP_BASENAME : 'ys-mcp/ys-mcp.php';
	}

	/**
	 * 可用更新（外掛）。
	 *
	 * @return array<string, object>
	 */
	private static function plugin_updates(): array {
		$transient = get_site_transient( 'update_plugins' );
		return is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response ) ? $transient->response : [];
	}

	/**
	 * 取已安裝的外掛。
	 *
	 * @param mixed $input 輸入。
	 * @return array{0: string, 1: array<string, mixed>}|\WP_Error
	 */
	private static function resolve_plugin( $input ) {
		self::load();
		$file = YSPostTools::str_arg( $input, 'plugin' );
		if ( '' === $file || 0 !== validate_file( $file ) || ! preg_match( '/\.php$/', $file ) ) {
			return new \WP_Error( 'ys_mcp_plugin_not_found', '外掛檔名格式不對（例：akismet/akismet.php）。' );
		}
		$plugins = get_plugins();
		if ( ! isset( $plugins[ $file ] ) ) {
			return new \WP_Error( 'ys_mcp_plugin_not_found', '沒有安裝這個外掛：' . mb_substr( $file, 0, 100 ) . '（先用 plugins-list 找 plugin 欄）。' );
		}
		return [ $file, $plugins[ $file ] ];
	}

	/**
	 * 啟用、停用的權限：activate_plugin 對這個外掛（meta cap）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_activate( $input = null ) {
		$found = self::resolve_plugin( $input );
		if ( is_wp_error( $found ) ) {
			return YSPermission::cap( 'activate_plugins', '啟用或停用外掛' );
		}
		if ( current_user_can( 'activate_plugin', $found[0] ) || current_user_can( 'deactivate_plugin', $found[0] ) ) {
			return true;
		}
		return YSPermission::deny( 'activate_plugin', '啟用或停用這個外掛' );
	}

	/**
	 * 外掛資料（清單與結果用）。
	 *
	 * @param string               $file    檔名。
	 * @param array<string, mixed> $data    get_plugins 的資料。
	 * @param array<string, object> $updates 可用更新。
	 * @return array<string, mixed>
	 */
	private static function plugin_data( string $file, array $data, array $updates ): array {
		$update = $updates[ $file ] ?? null;
		return [
			'plugin'         => $file,
			'name'           => wp_strip_all_tags( (string) ( $data['Name'] ?? $file ) ),
			'version'        => (string) ( $data['Version'] ?? '' ),
			'active'         => is_plugin_active( $file ),
			'network_active' => is_multisite() && is_plugin_active_for_network( $file ),
			'update'         => is_object( $update ) && isset( $update->new_version ) ? (string) $update->new_version : null,
			'requires_php'   => (string) ( $data['RequiresPHP'] ?? '' ),
			'is_ys_mcp'      => self::self_plugin() === $file,
		];
	}

	/**
	 * plugins-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_plugins( $input = null ): array {
		self::load();
		$status  = YSPostTools::str_arg( $input, 'status', 'all' );
		$search  = mb_strtolower( YSPostTools::str_arg( $input, 'search' ) );
		$updates = self::plugin_updates();
		$items   = [];
		foreach ( get_plugins() as $file => $data ) {
			$row = self::plugin_data( (string) $file, (array) $data, $updates );
			if ( ( 'active' === $status && ! $row['active'] ) || ( 'inactive' === $status && $row['active'] ) || ( 'update' === $status && null === $row['update'] ) ) {
				continue;
			}
			if ( '' !== $search && false === mb_strpos( mb_strtolower( $row['name'] . ' ' . $file ), $search ) ) {
				continue;
			}
			$items[] = $row;
		}
		$checked = get_site_transient( 'update_plugins' );
		return [
			'total'        => count( $items ),
			'last_checked' => is_object( $checked ) && ! empty( $checked->last_checked ) ? wp_date( 'Y-m-d H:i:s', (int) $checked->last_checked ) : null,
			'items'        => $items,
		];
	}

	/**
	 * updates-check。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return array<string, mixed>
	 */
	public static function check_updates( $input = null ): array {
		unset( $input );
		self::load();
		if ( ! function_exists( 'wp_clean_themes_cache' ) ) {
			require_once ABSPATH . 'wp-admin/includes/theme.php';
		}
		wp_clean_plugins_cache( true );
		wp_clean_themes_cache( true );
		wp_update_plugins();
		wp_update_themes();
		$plugins = [];
		$all     = get_plugins();
		foreach ( self::plugin_updates() as $file => $update ) {
			if ( isset( $all[ $file ] ) && is_object( $update ) ) {
				$plugins[] = [
					'plugin'      => (string) $file,
					'name'        => wp_strip_all_tags( (string) $all[ $file ]['Name'] ),
					'version'     => (string) $all[ $file ]['Version'],
					'new_version' => (string) ( $update->new_version ?? '' ),
				];
			}
		}
		$themes = [];
		foreach ( self::theme_updates() as $stylesheet => $update ) {
			$theme = wp_get_theme( (string) $stylesheet );
			if ( $theme->exists() ) {
				$themes[] = [
					'stylesheet'  => (string) $stylesheet,
					'name'        => (string) $theme->get( 'Name' ),
					'version'     => (string) $theme->get( 'Version' ),
					'new_version' => (string) ( $update['new_version'] ?? '' ),
				];
			}
		}
		return [
			'message' => '已檢查更新：外掛 ' . count( $plugins ) . ' 個、主題 ' . count( $themes ) . ' 個有新版。',
			'plugins' => $plugins,
			'themes'  => $themes,
		];
	}

	/**
	 * plugin-activate 的驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_activate( $input = null ) {
		$found = self::resolve_plugin( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		[ $file ] = $found;
		if ( is_plugin_active( $file ) ) {
			return new \WP_Error( 'ys_mcp_plugin_active', '外掛 ' . $file . ' 已經是啟用的。' );
		}
		if ( is_multisite() && is_network_only_plugin( $file ) ) {
			return new \WP_Error( 'ys_mcp_plugin_network_only', '外掛 ' . $file . ' 只能由網路管理員網路啟用。' );
		}
		$valid = validate_plugin( $file );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$requirements = validate_plugin_requirements( $file );
		return is_wp_error( $requirements ) ? $requirements : true;
	}

	/**
	 * plugin-deactivate 的驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_deactivate( $input = null ) {
		$found = self::resolve_plugin( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		[ $file ] = $found;
		if ( self::self_plugin() === $file ) {
			return new \WP_Error( 'ys_mcp_plugin_self', '不能用 YS MCP 停用 YS MCP 本身（請從後台）。' );
		}
		if ( is_multisite() && is_plugin_active_for_network( $file ) ) {
			return new \WP_Error( 'ys_mcp_plugin_network_active', '外掛 ' . $file . ' 是網路啟用的，要由網路管理員停用。' );
		}
		if ( ! is_plugin_active( $file ) ) {
			return new \WP_Error( 'ys_mcp_plugin_inactive', '外掛 ' . $file . ' 本來就沒有啟用。' );
		}
		return true;
	}

	/**
	 * plugin-update 的驗證：要有可用更新、不是 YS MCP 本身。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update_plugin( $input = null ) {
		$found = self::resolve_plugin( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		[ $file ] = $found;
		if ( self::self_plugin() === $file ) {
			return new \WP_Error( 'ys_mcp_plugin_self', 'YS MCP 本身請從後台更新。' );
		}
		$updates = self::plugin_updates();
		if ( ! isset( $updates[ $file ] ) || empty( $updates[ $file ]->package ) ) {
			return new \WP_Error( 'ys_mcp_no_update', '外掛 ' . $file . ' 沒有可用更新（或更新需要授權，請從後台處理）。先跑 updates-check。' );
		}
		if ( is_multisite() && is_plugin_active_for_network( $file ) && ! current_user_can( 'manage_network_plugins' ) ) {
			return new \WP_Error( 'ys_mcp_plugin_network_active', '網路啟用的外掛要由網路管理員更新。' );
		}
		return true;
	}

	/**
	 * 外掛工具的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_plugin( $input = null ) {
		$found = self::resolve_plugin( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		[ $file, $data ] = $found;
		$row     = self::plugin_data( $file, $data, self::plugin_updates() );
		$rows    = [
			[ 'label' => __( '外掛', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 名稱 2: 檔案 */ __( '%1$s（%2$s）', 'ys-mcp' ), $row['name'], $file ) ],
			[ 'label' => __( '目前', 'ys-mcp' ), 'value' => sprintf( $row['active'] ? /* translators: %s: 版本 */ __( '啟用中，版本 %s', 'ys-mcp' ) : /* translators: %s: 版本 */ __( '未啟用，版本 %s', 'ys-mcp' ), $row['version'] ) ],
		];
		$warning = [];
		if ( null !== $row['update'] ) {
			$rows[] = [ 'label' => __( '可更新到', 'ys-mcp' ), 'value' => (string) $row['update'], 'tone' => 'warning' ];
		}
		if ( $row['active'] ) {
			$warning[] = __( '停用或更新期間，這個外掛提供的功能（例如表單、金流、物流）會暫時無法使用。', 'ys-mcp' );
		} else {
			$warning[] = __( '啟用時會執行外掛自己的安裝程式，可能建立資料表或改設定。', 'ys-mcp' );
		}
		return [
			'summary'  => $file,
			'rows'     => $rows,
			'warnings' => $warning,
		];
	}

	/**
	 * plugin-activate。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function activate_plugin( $input = null ) {
		$checked = self::validate_activate( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$file = YSPostTools::str_arg( $input, 'plugin' );
		ob_start();
		$result = activate_plugin( $file, '', false, false );
		$output = (string) ob_get_clean();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_plugin_active( $file ) ) {
			return new \WP_Error( 'ys_mcp_plugin_activate_failed', '外掛 ' . $file . ' 沒有啟用成功。' );
		}
		return [
			'message'          => '已啟用外掛 ' . $file . '。',
			'unexpected_output' => '' !== trim( $output ) ? mb_substr( wp_strip_all_tags( $output ), 0, 300 ) : null,
		];
	}

	/**
	 * plugin-deactivate。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function deactivate_plugin( $input = null ) {
		$checked = self::validate_deactivate( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$file = YSPostTools::str_arg( $input, 'plugin' );
		deactivate_plugins( $file, false, false );
		if ( is_plugin_active( $file ) ) {
			return new \WP_Error( 'ys_mcp_plugin_deactivate_failed', '外掛 ' . $file . ' 沒有停用成功。' );
		}
		return [ 'message' => '已停用外掛 ' . $file . '。' ];
	}

	/**
	 * 載入升級器。
	 *
	 * @return true|\WP_Error
	 */
	private static function load_upgrader() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/theme.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! class_exists( '\WP_Ajax_Upgrader_Skin' ) ) {
			return new \WP_Error( 'ys_mcp_upgrader_missing', '這個 WordPress 版本沒有可用的升級器。' );
		}
		if ( 'direct' !== get_filesystem_method() ) {
			return new \WP_Error( 'ys_mcp_filesystem', '這個網站更新外掛或主題需要 FTP／SSH 帳密（檔案系統不是直接寫入），請從後台更新。' );
		}
		return true;
	}

	/**
	 * 升級器的錯誤整理。
	 *
	 * @param mixed                $result  upgrade() 回傳。
	 * @param \WP_Ajax_Upgrader_Skin $skin  外觀。
	 * @return true|\WP_Error
	 */
	private static function upgrade_result( $result, $skin ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return new \WP_Error( 'ys_mcp_update_failed', '更新失敗：' . mb_substr( wp_strip_all_tags( (string) $skin->get_error_messages() ), 0, 500 ) );
		}
		if ( true !== $result && ! is_array( $result ) ) {
			return new \WP_Error( 'ys_mcp_update_failed', '更新沒有完成（升級器沒有回報成功）。' );
		}
		return true;
	}

	/**
	 * plugin-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_plugin( $input = null ) {
		$checked = self::validate_update_plugin( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$loaded = self::load_upgrader();
		if ( true !== $loaded ) {
			return $loaded;
		}
		$file    = YSPostTools::str_arg( $input, 'plugin' );
		$before  = (string) ( get_plugins()[ $file ]['Version'] ?? '' );
		$active  = is_plugin_active( $file );
		$skin    = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		ob_start();
		$result = $upgrader->upgrade( $file );
		ob_end_clean();
		$ok = self::upgrade_result( $result, $skin );
		if ( true !== $ok ) {
			return $ok;
		}
		wp_clean_plugins_cache( true );
		$reactivated = null;
		if ( $active && ! is_plugin_active( $file ) ) {
			ob_start();
			$again       = activate_plugin( $file, '', false, true );
			ob_end_clean();
			$reactivated = ! is_wp_error( $again ) && is_plugin_active( $file );
		}
		$after = (string) ( get_plugins()[ $file ]['Version'] ?? '' );
		return [
			'message'     => '已更新外掛 ' . $file . '：' . $before . ' → ' . $after . ( false === $reactivated ? '。注意：更新後沒能重新啟用，請到後台確認。' : '。' ),
			'from'        => $before,
			'to'          => $after,
			'active'      => is_plugin_active( $file ),
			'reactivated' => $reactivated,
		];
	}

	/* ───────────── 主題 ───────────── */

	/**
	 * 可用更新（主題）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function theme_updates(): array {
		$transient = get_site_transient( 'update_themes' );
		return is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response ) ? $transient->response : [];
	}

	/**
	 * 取主題。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Theme|\WP_Error
	 */
	private static function resolve_theme( $input ) {
		$stylesheet = YSPostTools::str_arg( $input, 'stylesheet' );
		if ( '' === $stylesheet || ! preg_match( '/^[A-Za-z0-9._-]+$/', $stylesheet ) ) {
			return new \WP_Error( 'ys_mcp_theme_not_found', '主題名稱格式不對（themes-list 的 stylesheet 欄）。' );
		}
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			return new \WP_Error( 'ys_mcp_theme_not_found', '沒有安裝這個主題：' . $stylesheet . '。' );
		}
		return $theme;
	}

	/**
	 * themes-list。
	 *
	 * @param mixed $input 輸入（不使用）。
	 * @return array<string, mixed>
	 */
	public static function list_themes( $input = null ): array {
		unset( $input );
		$active  = get_stylesheet();
		$updates = self::theme_updates();
		$items   = [];
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$parent  = $theme->parent();
			$items[] = [
				'stylesheet'  => (string) $stylesheet,
				'name'        => (string) $theme->get( 'Name' ),
				'version'     => (string) $theme->get( 'Version' ),
				'active'      => $active === $stylesheet,
				'parent'      => $parent instanceof \WP_Theme ? $parent->get_stylesheet() : null,
				'block_theme' => method_exists( $theme, 'is_block_theme' ) ? $theme->is_block_theme() : false,
				'update'      => isset( $updates[ $stylesheet ]['new_version'] ) ? (string) $updates[ $stylesheet ]['new_version'] : null,
				'errors'      => is_wp_error( $theme->errors() ) ? $theme->errors()->get_error_message() : null,
			];
		}
		return [
			'active' => $active,
			'total'  => count( $items ),
			'items'  => $items,
		];
	}

	/**
	 * theme-activate 的驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_theme_activate( $input = null ) {
		$theme = self::resolve_theme( $input );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		if ( get_stylesheet() === $theme->get_stylesheet() ) {
			return new \WP_Error( 'ys_mcp_theme_active', '主題 ' . $theme->get_stylesheet() . ' 已經在使用中。' );
		}
		if ( is_wp_error( $theme->errors() ) ) {
			return new \WP_Error( 'ys_mcp_theme_broken', '主題有問題，不能啟用：' . $theme->errors()->get_error_message() );
		}
		if ( ! $theme->is_allowed() ) {
			return new \WP_Error( 'ys_mcp_theme_not_allowed', '這個網站不允許使用主題 ' . $theme->get_stylesheet() . '。' );
		}
		if ( function_exists( 'validate_theme_requirements' ) ) {
			$requirements = validate_theme_requirements( $theme->get_stylesheet() );
			if ( is_wp_error( $requirements ) ) {
				return $requirements;
			}
		}
		return true;
	}

	/**
	 * theme-update 的驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_theme_update( $input = null ) {
		$theme = self::resolve_theme( $input );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		$updates = self::theme_updates();
		if ( empty( $updates[ $theme->get_stylesheet() ]['package'] ) ) {
			return new \WP_Error( 'ys_mcp_no_update', '主題 ' . $theme->get_stylesheet() . ' 沒有可用更新（或更新需要授權，請從後台處理）。先跑 updates-check。' );
		}
		return true;
	}

	/**
	 * 主題工具的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_theme( $input = null ) {
		$theme = self::resolve_theme( $input );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		$current = wp_get_theme();
		$updates = self::theme_updates();
		$rows    = [
			[ 'label' => __( '主題', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 名稱 2: 資料夾 3: 版本 */ __( '%1$s（%2$s，版本 %3$s）', 'ys-mcp' ), $theme->get( 'Name' ), $theme->get_stylesheet(), $theme->get( 'Version' ) ) ],
			[ 'label' => __( '目前使用中', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 名稱 2: 資料夾 */ __( '%1$s（%2$s）', 'ys-mcp' ), $current->get( 'Name' ), $current->get_stylesheet() ) ],
		];
		if ( isset( $updates[ $theme->get_stylesheet() ]['new_version'] ) ) {
			$rows[] = [ 'label' => __( '可更新到', 'ys-mcp' ), 'value' => (string) $updates[ $theme->get_stylesheet() ]['new_version'], 'tone' => 'warning' ];
		}
		return [
			'summary'  => $theme->get_stylesheet(),
			'rows'     => $rows,
			'warnings' => [ __( '換主題或更新主題會影響整站外觀；主題設定、小工具、選單位置可能要重新設定。', 'ys-mcp' ) ],
		];
	}

	/**
	 * theme-activate。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function activate_theme( $input = null ) {
		$checked = self::validate_theme_activate( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$theme  = self::resolve_theme( $input );
		$before = get_stylesheet();
		switch_theme( $theme->get_stylesheet() );
		if ( get_stylesheet() !== $theme->get_stylesheet() ) {
			return new \WP_Error( 'ys_mcp_theme_switch_failed', '主題沒有切換成功。' );
		}
		return [
			'message' => '已把主題從 ' . $before . ' 換成 ' . $theme->get_stylesheet() . '。要換回來用 theme-activate stylesheet=' . $before . '。',
			'from'    => $before,
			'to'      => $theme->get_stylesheet(),
		];
	}

	/**
	 * theme-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_theme( $input = null ) {
		$checked = self::validate_theme_update( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$loaded = self::load_upgrader();
		if ( true !== $loaded ) {
			return $loaded;
		}
		$theme    = self::resolve_theme( $input );
		$before   = (string) $theme->get( 'Version' );
		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Theme_Upgrader( $skin );
		ob_start();
		$result = $upgrader->upgrade( $theme->get_stylesheet() );
		ob_end_clean();
		$ok = self::upgrade_result( $result, $skin );
		if ( true !== $ok ) {
			return $ok;
		}
		wp_clean_themes_cache( true );
		$after = (string) wp_get_theme( $theme->get_stylesheet() )->get( 'Version' );
		return [
			'message' => '已更新主題 ' . $theme->get_stylesheet() . '：' . $before . ' → ' . $after . '。',
			'from'    => $before,
			'to'      => $after,
		];
	}
}
