<?php
/**
 * 解除安裝時清匯入的東西（uninstall.php 直接 require；外掛沒有載入，只用 WordPress 核心與 Action Scheduler 的函式）。
 *
 * clear_runtime()：一律清（跟「刪除外掛時一併刪除所有資料」設定無關，這些只是執行中的狀態）：
 * - Action Scheduler 群組 ys-mcp-import 裡還沒跑的動作（WooCommerce 沒啟用、Action Scheduler 不在時跳過）；
 * - WP-Cron 退路排的同名事件；
 * - 工作紀錄與附屬資料：資料表 {prefix}ys_mcp_jobs 的列（表本身在設定打開時由 YSUninstallCleaner::drop_tables() 刪）；
 * - 寫到一半的商品：標記核對通過的（YSImportPartialMark::verify()，要用工作紀錄，所以在刪工作紀錄之前）先移到垃圾桶（W6）；
 * - post meta：圖片下載計畫 _ys_mcp_import_image_plan、寫到一半的商品標記 _ys_mcp_import_partial、寫到一半的文章標記 _ys_mcp_post_import_partial。
 * 鎖是資料庫具名鎖（GET_LOCK），不留任何資料。
 * purge_meta()：設定打開時才清（這些是內容的一部分，重新安裝後比對還用得到）：
 * - 商品與文章的匯入鍵 _ys_mcp_import_key、附件的來源網址與雜湊 _ys_mcp_image_source_url／_ys_mcp_image_source_hash、文章匯入記的附件來源網址 _ys_mcp_source_url。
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

	/** 工作表短名（同 YSImportJobs::TABLE；完整表名＝前綴＋ys_mcp_＋短名）。 */
	public const JOBS_TABLE = 'jobs';

	/** 一律清的 post meta。 */
	public const RUNTIME_META = [ '_ys_mcp_import_image_plan', '_ys_mcp_import_partial', '_ys_mcp_post_import_partial' ];

	/** 設定打開時才清的 post meta。 */
	public const CONTENT_META = [ '_ys_mcp_import_key', '_ys_mcp_image_source_url', '_ys_mcp_image_source_hash', '_ys_mcp_source_url' ];

	/**
	 * 清排程、工作紀錄、圖片計畫。
	 *
	 * @return int 刪掉的工作列與 meta 列數。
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
		self::trash_partials();
		$deleted = 0;
		$table   = $wpdb->prefix . 'ys_mcp_' . self::JOBS_TABLE;
		$prev    = $wpdb->suppress_errors( true );
		$found   = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' !== $found && 0 === strcasecmp( $found, $table ) ) {
			$deleted += (int) $wpdb->query( "DELETE FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定（前綴＋常數）
		}
		$wpdb->suppress_errors( $prev );
		$deleted += self::delete_meta( self::RUNTIME_META );
		return $deleted;
	}

	/**
	 * 有效標記的半成品移到垃圾桶（不永久刪除；標記無效的商品不動，之後標記照常刪掉）。
	 *
	 * @return int 移到垃圾桶的物件數。
	 */
	public static function trash_partials(): int {
		global $wpdb;
		require_once __DIR__ . '/YSImportPartialMark.php';
		// 只認正式鍵名（BINARY：變形鍵名的 meta 不是標記）。
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND BINARY meta_key = %s ORDER BY post_id LIMIT 1000", YSImportPartialMark::META, YSImportPartialMark::META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$moved = 0;
		// 商品先、變體後（商品移到垃圾桶會連變體一起；先移變體的話同步父商品會改到它的修改時間）。
		$ids = array_map( 'intval', (array) $ids );
		usort( $ids, static fn( int $a, int $b ): int => ( 'product_variation' === get_post_type( $a ) ) <=> ( 'product_variation' === get_post_type( $b ) ) );
		foreach ( $ids as $id ) {
			if ( 'trash' === get_post_status( $id ) || '' !== YSImportPartialMark::verify( $id ) ) {
				continue;
			}
			$moved += count( YSImportPartialMark::trash( $id ) );
		}
		return $moved;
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
			$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s AND BINARY meta_key = %s", $key, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( $deleted > 0 && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		}
		return $deleted;
	}
}
