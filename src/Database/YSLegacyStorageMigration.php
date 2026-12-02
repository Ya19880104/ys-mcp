<?php
/**
 * 資料表版本 8 的升級：刪掉舊版留在 wp_options 的列
 *
 * 0.3.0-beta.1 起本外掛自己的資料全部放自訂表（快取放 {prefix}ys_mcp_cache，版本號放設定表）。
 * 之前的版本在 wp_options 留下：
 * - transient（_transient_／_transient_timeout_）：自建模組靜態掃描 ys_mcp_mod_*、SKILLS 索引 ys_mcp_skills_*、工具元件掃描 ys_mcp_comp_*；
 * - option：模組後台頁快照 ys_mcp_module_admin_pages、AI 翻譯鎖 ys_mcp_ml_ai_lock_*、資料表版本 ys_mcp_db_version。
 * 快取與快照都可以重建，直接刪、不搬：掃描在下一次用到時重算；後台頁快照在管理員下一次載入後台時重拍
 * （升級通常就發生在管理員開後台的那個請求，plugins_loaded 先升級、admin_menu 再拍快照）。
 * 有外部物件快取的站，舊 transient 只在物件快取裡、資料表沒有，列舉不到，等它自己過期（最長 12 小時）；舊鍵不會再被讀。
 *
 * @package YangSheep\MCP\Database
 */

namespace YangSheep\MCP\Database;

defined( 'ABSPATH' ) || exit;

final class YSLegacyStorageMigration {

	/** 舊版 transient 與鎖的前綴（option_name 照字面比對）。 */
	public const PREFIXES = [ 'ys_mcp_mod_', 'ys_mcp_skills_', 'ys_mcp_comp_', 'ys_mcp_ml_ai_lock_' ];

	/** 舊版的單一 option。 */
	public const OPTIONS = [ 'ys_mcp_module_admin_pages', YSTableMaker::LEGACY_VERSION_OPTION ];

	/**
	 * 刪掉舊的 wp_options 列。查詢失敗回 false（呼叫端就不寫新版本號，下次載入再試）；沒有東西可刪也是 true。
	 */
	public static function migrate(): bool {
		global $wpdb;
		[ $where, $args ] = self::conditions();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 條件是固定的佔位符字串
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE {$where}", $args ) );

		// option 的物件快取：自動載入的整包、「不存在」名單、單一 option 都清掉，get_option 不會拿到舊值。
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		foreach ( self::OPTIONS as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		return false !== $deleted;
	}

	/**
	 * 目前 wp_options 裡還有幾列舊版的鍵（自我測試與升級檢查用）。
	 */
	public static function remaining(): int {
		global $wpdb;
		[ $where, $args ] = self::conditions();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 條件是固定的佔位符字串
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE {$where}", $args ) );
	}

	/**
	 * WHERE 條件（佔位符）與參數：每個前綴的 option、transient、transient 到期列，加上單一 option。
	 *
	 * @return array{0: string, 1: string[]}
	 */
	private static function conditions(): array {
		global $wpdb;
		$where = [];
		$args  = [];
		foreach ( self::PREFIXES as $prefix ) {
			foreach ( [ '', '_transient_', '_transient_timeout_' ] as $head ) {
				$where[] = 'option_name LIKE %s';
				$args[]  = $wpdb->esc_like( $head . $prefix ) . '%';
			}
		}
		foreach ( self::OPTIONS as $name ) {
			$where[] = 'option_name = %s';
			$args[]  = $name;
		}
		return [ implode( ' OR ', $where ), $args ];
	}
}
