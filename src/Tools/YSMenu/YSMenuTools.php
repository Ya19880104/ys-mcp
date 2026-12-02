<?php
/**
 * ysmenu 工具包的實作（全部唯讀，不提供寫入）
 *
 * 只走 YS MENU 公開介面：YSAdminMenuApi（API_VERSION 1）與承諾給 YS CART 的 YSMenuRouter::get_config()。
 * 不直接讀寫 ys_admin_menu_config／ys_ec_menu_config，不叫其他內部類別。
 *
 * 設定投影只回排序、改名、隱藏、圖示與權限「旗標」；不回角色名單、帳號 ID、使用者覆寫、登入頁設定。
 *
 * @package YangSheep\MCP\Tools\YSMenu
 */

namespace YangSheep\MCP\Tools\YSMenu;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSMenuTools {

	/** YS MENU 對外介面類別。 */
	public const API_CLASS = '\YangSheep\AdminMenu\Api\YSAdminMenuApi';

	/** YS MENU 的設定讀取（承諾給 YS CART 的公開方法）。 */
	public const ROUTER_CLASS = '\YangSheep\AdminMenu\Menu\YSMenuRouter';

	/** 可以讀的分段（不含 user_overrides：那是逐帳號的設定）。 */
	public const SECTIONS = [ 'wp_native', 'ys_cart', 'top_copies', 'custom_items' ];

	/** YS MENU 介面在不在、版本夠不夠。 */
	public static function available(): bool {
		return class_exists( self::API_CLASS )
			&& defined( self::API_CLASS . '::API_VERSION' )
			&& (int) constant( self::API_CLASS . '::API_VERSION' ) >= 1;
	}

	/**
	 * 全部工具共用的權限：manage_options ＋ YS MENU「外掛使用權限」（授權目前請求，不帶帳號參數）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_use( $input = null ) {
		unset( $input );
		$cap = YSPermission::cap( 'manage_options', '讀取 YS MENU 設定' );
		if ( true !== $cap ) {
			return $cap;
		}
		if ( ! self::available() ) {
			return new \WP_Error( 'ys_mcp_ysmenu_unavailable', '這個網站沒有啟用 YS MENU，或版本太舊（沒有對外介面）。' );
		}
		$api = self::API_CLASS;
		if ( ! $api::can_manage() ) {
			return new \WP_Error( 'ys_mcp_forbidden', '綁定的帳號不在 YS MENU 的「外掛使用權限」名單裡，不能讀 YS MENU 設定。' );
		}
		return true;
	}

	/* ───────────── 1. status ───────────── */

	/**
	 * 版本與狀態。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function status( $input = null ): array {
		unset( $input );
		$api    = self::API_CLASS;
		$config = self::config();
		$counts = [];
		foreach ( self::SECTIONS as $section ) {
			$counts[ $section ] = count( self::section_items( $config, $section ) );
		}
		return [
			'version'           => $api::version(),
			'api_version'       => (int) constant( self::API_CLASS . '::API_VERSION' ),
			'owns_menu_routing' => $api::owns_menu_routing(),
			'login_page_enabled' => $api::login_page_enabled(),
			'writes_available'  => false,
			'writes_note'       => 'YS MCP v0.1 只提供讀取；要排序、改名或隱藏選單，請到 YS MENU 的設定頁自己改。',
			'section_counts'    => $counts,
			'hash'              => self::config_hash( $config ),
		];
	}

	/* ───────────── 2. config-get ───────────── */

	/**
	 * 讀選單排序、改名、隱藏設定。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function config_get( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$section = isset( $input['section'] ) && is_string( $input['section'] ) ? $input['section'] : 'all';
		if ( 'all' !== $section && ! in_array( $section, self::SECTIONS, true ) ) {
			return new \WP_Error( 'ys_mcp_ysmenu_bad_section', '分段只能是 wp_native、ys_cart、top_copies、custom_items 或 all。' );
		}
		$config = self::config();
		$rows   = self::project_rows( $config, $section );
		return [
			'section' => $section,
			'count'   => count( $rows ),
			'items'   => $rows,
			'hash'    => self::config_hash( $config ),
			'note'    => '沒改過名的列 title_override 是 null（這裡拿不到側欄的原始標題，請用 slug 判斷是哪個選單）。權限只回旗標；hide=true 代表直接開網址也進不去。',
		];
	}

	/* ───────────── 3. access-check ───────────── */

	/**
	 * 試算某帳號看不看得到某選單、進不進得去某頁（只用來顯示，不拿來授權任何事）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function access_check( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$user_id = YSPermission::int_arg( $input, 'user_id' );
		$page    = isset( $input['page'] ) && is_string( $input['page'] ) ? trim( $input['page'] ) : '';
		$slug    = isset( $input['slug'] ) && is_string( $input['slug'] ) ? trim( $input['slug'] ) : '';
		$parent  = isset( $input['parent'] ) && is_string( $input['parent'] ) && '' !== trim( $input['parent'] ) ? trim( $input['parent'] ) : null;

		if ( $user_id <= 0 ) {
			return new \WP_Error( 'ys_mcp_ysmenu_user_required', '請給要試算的帳號 ID（user_id）。' );
		}
		if ( '' === $page && '' === $slug ) {
			return new \WP_Error( 'ys_mcp_ysmenu_target_required', '請至少給 page（頁面網址或代稱）或 slug（側欄選單）其中一個。' );
		}
		if ( false === get_userdata( $user_id ) ) {
			return new \WP_Error( 'ys_mcp_ysmenu_user_not_found', '找不到帳號 #' . $user_id . '。' );
		}

		$api = self::API_CLASS;
		$out = [ 'user_id' => $user_id ];
		if ( '' !== $page ) {
			$out['page']        = $page;
			$out['url_allowed'] = $api::url_allows( $page, $user_id );
		}
		if ( '' !== $slug ) {
			$out['slug']            = $slug;
			$out['parent']          = $parent;
			$out['sidebar_visible'] = $api::sidebar_allows( $slug, $user_id, $parent );
		}
		$out['note'] = '這是照目前已存的 YS MENU 設定試算；WordPress 本身的能力（例如沒有 edit_posts）不在這裡算。認不得的頁面寫法一律回 false。';
		return $out;
	}

	/* ───────────── 純邏輯（自我測試會直接叫） ───────────── */

	/**
	 * 把設定整理成給 AI 看的列：只留排序、改名、隱藏、圖示與權限旗標。
	 *
	 * @param array<string, mixed> $config  YS MENU 設定。
	 * @param string               $section 分段或 all；不認得的（含 user_overrides）回空陣列。
	 * @return array<int, array<string, mixed>>
	 */
	public static function project_rows( array $config, string $section ): array {
		$sections = 'all' === $section ? self::SECTIONS : ( in_array( $section, self::SECTIONS, true ) ? [ $section ] : [] );
		$rows     = [];
		foreach ( $sections as $name ) {
			foreach ( self::section_items( $config, $name ) as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$rows[] = self::project_row( $name, $item );
			}
		}
		return $rows;
	}

	/**
	 * 設定原文雜湊（之後的寫入工具做樂觀鎖用；內容變就變）。
	 *
	 * @param array<string, mixed> $config 設定。
	 */
	public static function config_hash( array $config ): string {
		return md5( (string) wp_json_encode( $config ) );
	}

	/**
	 * 一列的投影。
	 *
	 * @param string               $section 分段。
	 * @param array<string, mixed> $item    原始列。
	 * @return array<string, mixed>
	 */
	private static function project_row( string $section, array $item ): array {
		if ( ! empty( $item['separator'] ) ) {
			return [
				'section' => $section,
				'kind'    => 'separator',
				'title'   => self::text( $item['title'] ?? null ),
				'order'   => isset( $item['order'] ) && is_numeric( $item['order'] ) ? (int) $item['order'] : null,
				'hide'    => ! empty( $item['hide'] ),
			];
		}

		$row = [
			'section' => $section,
			'kind'    => 'custom_items' === $section ? 'custom_link' : ( 'top_copies' === $section ? 'top_copy' : 'item' ),
			'slug'    => self::text( $item['slug'] ?? null ),
			'parent'  => self::text( $item['parent_slug'] ?? null ),
		];

		if ( 'custom_items' === $section ) {
			$row['title'] = self::text( $item['title'] ?? null );
			$row['url']   = self::url_without_query( self::text( $item['url'] ?? null ) );
		}
		if ( 'top_copies' === $section ) {
			return $row;
		}

		$row['order']          = isset( $item['order'] ) && is_numeric( $item['order'] ) ? (int) $item['order'] : null;
		$row['title_override'] = self::text( $item['title_override'] ?? null );
		$row['hide']           = ! empty( $item['hide'] );
		$row['icon']           = self::text( $item['icon'] ?? null );
		if ( 'ys_cart' === $section ) {
			$row['level']          = 'sub' === ( $item['level'] ?? 'top' ) ? 'sub' : 'top';
			$row['promote_to_top'] = ! empty( $item['promote_to_top'] );
		}
		$row['has_access_rule'] = self::has_access_rule( $item['access'] ?? null );
		$row['roles_limited']   = is_array( $item['roles'] ?? null ) && [] !== array_filter( $item['roles'] );
		$row['self_only']       = isset( $item['self_only_uid'] ) && (int) $item['self_only_uid'] > 0;
		return $row;
	}

	/**
	 * 列上有沒有「誰看得到」的限制（只回旗標，不回名單）。
	 *
	 * @param mixed $access access 欄位。
	 */
	private static function has_access_rule( $access ): bool {
		if ( ! is_array( $access ) ) {
			return false;
		}
		foreach ( [ 'allow', 'deny' ] as $kind ) {
			$list = $access[ $kind ] ?? null;
			if ( is_array( $list ) ) {
				foreach ( [ 'roles', 'users' ] as $who ) {
					if ( is_array( $list[ $who ] ?? null ) && [] !== array_filter( $list[ $who ] ) ) {
						return true;
					}
				}
			}
		}
		return 'deny' === ( $access['others'] ?? '' );
	}

	/**
	 * 分段的列。
	 *
	 * @param array<string, mixed> $config  設定。
	 * @param string               $section 分段。
	 * @return array<int, mixed>
	 */
	private static function section_items( array $config, string $section ): array {
		$items = $config[ $section ]['items'] ?? [];
		return is_array( $items ) ? array_values( $items ) : [];
	}

	/** 讀設定（YS MENU 承諾給 YS CART 的公開方法；不直接 get_option）。 */
	private static function config(): array {
		$router = self::ROUTER_CLASS;
		if ( ! class_exists( $router ) || ! method_exists( $router, 'get_config' ) ) {
			return [];
		}
		try {
			$config = $router::get_config();
		} catch ( \Throwable $e ) {
			return [];
		}
		return is_array( $config ) ? $config : [];
	}

	/**
	 * 純量轉字串；空值回 null。
	 *
	 * @param mixed $value 值。
	 */
	private static function text( $value ): ?string {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$value = (string) $value;
		return '' === $value ? null : $value;
	}

	/**
	 * 自訂連結不回查詢字串（可能帶外部服務的憑證）。
	 *
	 * @param string|null $url 網址。
	 */
	private static function url_without_query( ?string $url ): ?string {
		if ( null === $url ) {
			return null;
		}
		$cut = strcspn( $url, '?#' );
		return $cut < strlen( $url ) ? substr( $url, 0, $cut ) . '?…' : $url;
	}
}
