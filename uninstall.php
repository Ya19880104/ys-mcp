<?php
/**
 * 解除安裝
 *
 * 一律清掉每日排程。設定「刪除外掛時一併刪除所有資料」打開時，才刪資料表（含快取表 cache 與存資料表版本的設定表）、
 * 舊版留在 wp_options 的 ys_mcp_ 開頭 option 與 transient（0.3.0-beta.1 起本外掛不再寫 wp_options；這裡清升級前留下的）、
 * 快取表前面那層物件快取（有外部物件快取時）與預覽連結權杖的 post meta；多站逐站，網路層 site transient 清一次。
 * 這支在外掛主檔沒有載入的情況下執行，所以不用自動載入；清理的 YSUninstallCleaner 直接 require（只用核心函式；
 * 表名比對用的 YSTableMaker 由它自己 require）。
 *
 * @package YangSheep\MCP
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Database/YSUninstallCleaner.php';
require_once __DIR__ . '/src/Import/YSImportUninstall.php'; // 1.4.0：匯入的排程、工作紀錄、鎖、圖片計畫。

/**
 * 清一個站。
 *
 * @return bool 有沒有刪資料（設定打開）。
 */
function ys_mcp_uninstall_site(): bool {
	global $wpdb;

	wp_clear_scheduled_hook( 'ys_mcp_daily_cleanup' );
	wp_unschedule_hook( 'ys_mcp_updraft_run' ); // 1.1.0：還在排隊的 UpdraftPlus 備份工作。
	\YangSheep\MCP\Import\YSImportUninstall::clear_runtime(); // 1.4.0：一律清（只是執行中的狀態）。

	$settings = $wpdb->prefix . 'ys_mcp_settings';
	$wpdb->suppress_errors( true );
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT setting_value FROM {$settings} WHERE setting_key = %s", 'purge_on_uninstall' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
	$wpdb->suppress_errors( false );
	if ( 1 !== (int) json_decode( (string) $raw, true ) ) {
		return false; // 沒打開：資料保留。
	}

	\YangSheep\MCP\Database\YSUninstallCleaner::drop_tables();
	\YangSheep\MCP\Database\YSUninstallCleaner::purge_site();
	\YangSheep\MCP\Database\YSUninstallCleaner::flush_object_cache();
	\YangSheep\MCP\Database\YSUninstallCleaner::purge_post_meta();
	\YangSheep\MCP\Import\YSImportUninstall::purge_meta();
	return true;
}

if ( is_multisite() ) {
	$ys_mcp_purged = false;
	foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $ys_mcp_site_id ) {
		switch_to_blog( (int) $ys_mcp_site_id );
		$ys_mcp_purged = ys_mcp_uninstall_site() || $ys_mcp_purged;
		restore_current_blog();
	}
	if ( $ys_mcp_purged ) {
		\YangSheep\MCP\Database\YSUninstallCleaner::purge_network();
	}
} else {
	ys_mcp_uninstall_site();
}
