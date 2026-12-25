<?php
/**
 * YS CACHE 設定的兩支工具：讀（settings-get）、改（settings-update）
 *
 * 改一律要核准，而且只有網站管理員能核准。清除快取用 cache-purge、cache-flush，不在這裡。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSCacheSettingsTools {

	/**
	 * 權限：網站管理員（跟 YS CACHE 設定頁一樣）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'manage_options', '管理 YS CACHE 設定' );
	}

	/**
	 * 讀設定。
	 *
	 * @param mixed $input 輸入（tab 選填）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$only = is_array( $input ) ? (string) ( $input['tab'] ?? '' ) : '';
		$site = YSCacheEnv::site( true );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		if ( [] === $site['settings'] ) {
			return new \WP_Error( 'ys_mcp_yscache_unreadable', '讀不到 YS CACHE 的設定，可能是版本太舊。請先更新 YS CACHE，或請使用者到後台看：' . YSCacheEnv::page_url() );
		}
		$fields = YSCacheFields::all( $site );
		$tabs   = [];
		foreach ( YSCacheCatalog::TABS + [ YSCacheCatalog::OTHER_TAB => [ '', '其他（YS MCP 不認得的設定）' ] ] as $tab => $title ) {
			$rows = '' === $only || $tab === $only ? YSCacheFields::rows( $fields, $tab ) : [];
			if ( [] !== $rows ) {
				$tabs[] = [
					'tab'      => $tab,
					'label'    => YSCacheEnv::term( $title ),
					'page_url' => YSCacheEnv::page_url( $tab ),
					'fields'   => $rows,
				];
			}
		}
		if ( [] === $tabs ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "這個網站的 YS CACHE 沒有「{$only}」這個分頁。分頁有：" . implode( '、', array_keys( YSCacheCatalog::TABS ) ) . '。' );
		}
		return [
			'version'    => $site['version'],
			'page_cache' => YSCacheEnv::page_cache( $site['settings'] ),
			'tabs'       => $tabs,
			'note'       => $site['locked'] ?? '要改：要改的格子放進 yscache-settings-update 的 changes（名稱照 name，開關用 true／false，選項給 value），並把這裡讀到的 value 原樣放進 expected。writable 是 false 的不能改，把 page_url 給使用者，請他自己到後台改。',
		];
	}

	/**
	 * 改設定的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$plan = self::plan( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 改設定的核准單。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_update( $input = null ) {
		$plan = self::plan( $input );
		return is_wp_error( $plan ) ? $plan : YSCacheCard::build( $plan );
	}

	/**
	 * 改設定。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan( $input ); // 不能改的先說，不用開後台。
		return is_wp_error( $plan ) ? $plan : YSCacheSaver::save( (array) $input );
	}

	/**
	 * 這次要改什麼（用剛讀到的設定）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan( $input ) {
		return YSCachePlan::make( YSCacheEnv::site( true ), is_array( $input ) ? $input : [] );
	}
}
