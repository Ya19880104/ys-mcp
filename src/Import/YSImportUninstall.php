<?php
/**
 * 解除安裝時清匯入的東西（uninstall.php 直接 require；外掛沒有載入，只用 WordPress 核心與 Action Scheduler 的函式）。
 *
 * clear_runtime()：一律清（跟「刪除外掛時一併刪除所有資料」設定無關，這些只是執行中的狀態）：
 * - Action Scheduler 群組 ys-mcp-import 裡還沒跑的動作（WooCommerce 沒啟用、Action Scheduler 不在時跳過）；
 * - WP-Cron 退路排的同名事件；
 * - option：工作紀錄與附屬資料 ys_mcp_import_job_*、鎖 ys_mcp_import_lock_*；
 * - post meta：圖片下載計畫 _ys_mcp_import_image_plan。
 * purge_meta()：設定打開時才清（這些是內容的一部分，重新安裝後比對還用得到）：
 * - 商品的匯入鍵 _ys_mcp_import_key、附件的來源網址與雜湊 _ys_mcp_image_source_url／_ys_mcp_image_source_hash。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

final class YSImportUninstall {

	/** Action Scheduler 群組（同 YSImportJobs::GROUP；這支不能用自動載入）。 */
	public const GROUP = 'ys-mcp-import';

	/** 排程 hook（同 YSImportJobs::HOOKS）。 */
	public const HOOKS = [ 'ys_mcp_import_images', 'ys_mcp_import_run', 'ys_mcp_import_watch', 'ys_mcp_import_cleanup' ];

	/** 一律清的 option 前綴。 */
	public const OPTION_PREFIXES = [ 'ys_mcp_import_job_', 'ys_mcp_import_lock_' ];

	/** 一律清的 post meta。 */
	public const RUNTIME_META = [ '_ys_mcp_import_image_plan' ];

	/** 設定打開時才清的 post meta。 */
	public const CONTENT_META = [ '_ys_mcp_import_key', '_ys_mcp_image_source_url', '_ys_mcp_image_source_hash', '_ys_mcp_source_url' ];

	/**
	 * 清排程、工作紀錄、鎖、圖片計畫。
	 *
	 * @return int 刪掉的 option 與 meta 列數。
	 */
	public static function clear_runtime(): int {
		global $wpdb;
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			try {
				as_unschedule_all_actions( '', [], self::GROUP );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		foreach ( self::HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
		$deleted = 0;
		foreach ( self::OPTION_PREFIXES as $prefix ) {
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$deleted += self::delete_meta( self::RUNTIME_META );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $deleted;
	}

	/**
	 * 清匯入鍵與圖片來源（設定打開時）。
	 *
	 * @return int 刪掉的列數。
	 */
	public static function purge_meta(): int {
		return self::delete_meta( self::CONTENT_META );
	}

	/**
	 * 刪 post meta。
	 *
	 * @param string[] $keys meta key。
	 */
	private static function delete_meta( array $keys ): int {
		global $wpdb;
		$deleted = 0;
		foreach ( $keys as $key ) {
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( $deleted > 0 && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		}
		return $deleted;
	}
}
