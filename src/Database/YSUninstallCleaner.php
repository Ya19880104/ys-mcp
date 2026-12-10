<?php
/**
 * 解除安裝時的資料表、option 與 transient 清理
 *
 * uninstall.php 在外掛沒有載入的情況下執行，所以這支只用 WordPress 核心函式，由 uninstall.php 直接 require；
 * 唯一的例外是表名比對用 YSTableMaker::same_table_name()（跟建表、每日檢查同一個比對），類別檔由這支自己 require（tail030）。
 * 只在「刪除外掛時一併刪除所有資料」打開時呼叫。
 *
 * 清的範圍：
 * - 資料表（drop_tables）：{prefix}ys_mcp_ 加 TABLES 裡的每一張（和 YSTableMaker::TABLES 同一組，自我測試會比對）；
 *   快取表 cache（模組掃描、後台頁快照、SKILLS 索引、元件掃描，0.3.0-beta.1）與設定表（含資料表版本列）都在裡面。設定表最後刪。
 * - 本站 options（purge_site，前綴預設 ys_mcp_）：0.3.0-beta.1 起本外掛不再寫 wp_options；這裡清的是舊版留下、
 *   還沒被升級刪掉的列（ys_mcp_db_version、AI 翻譯鎖、ys_mcp_mod_*／ys_mcp_skills_*／ys_mcp_comp_* transient、
 *   ys_mcp_module_admin_pages），連 _transient_／_transient_timeout_、_site_transient_／_site_transient_timeout_ 一起比對。
 *   SKILLS 的檔案（wp-content/ys-mcp-skills/、各外掛的 ys-mcp-skills/）是站方自己的檔案，不刪。
 * - 外部物件快取（flush_object_cache）：快取表前面那層 wp_cache（群組 ys_mcp）整批失效。
 * - 多站：網路層 sitemeta 的 _site_transient_／_site_transient_timeout_（整個網路只清一次）。
 * 有外部物件快取時，舊版的 transient 不在資料表裡、無法列舉，只能等它自己過期（最長 12 小時）。
 * v0.2：另清預覽連結權杖的 post meta（purge_post_meta）。
 *
 * @package YangSheep\MCP\Database
 */

namespace YangSheep\MCP\Database;

defined( 'ABSPATH' ) || exit;

// 解除安裝時沒有自動載入：表名比對要用的 YSTableMaker 自己載進來（類別檔只有定義，載入時沒有副作用；外掛已載入時不重載）。
if ( ! class_exists( YSTableMaker::class, false ) ) {
	require_once __DIR__ . '/YSTableMaker.php';
}

final class YSUninstallCleaner {

	/** 預設前綴。 */
	public const PREFIX = 'ys_mcp_';

	/** 要刪的資料表短名（和 YSTableMaker::TABLES 同一組；設定表放最後：中途失敗時下次還讀得到「要不要刪」）。 */
	public const TABLES = [ 'jobs', 'cache', 'backups', 'tokens', 'codes', 'clients', 'audit', 'approvals', 'grants', 'agents', 'settings' ];

	/** 快取表前面那層 wp_cache 的群組（同 YSCacheStore::GROUP；這支不能用自動載入）。 */
	public const CACHE_GROUP = 'ys_mcp';

	/**
	 * 刪掉目前這個站的資料表（DROP TABLE IF EXISTS）。
	 *
	 * @param string[] $shorts 短表名（測試時用暫時的表）。
	 * @return int 原本存在、這次刪掉的表數。
	 */
	public static function drop_tables( array $shorts = self::TABLES ): int {
		global $wpdb;
		$dropped = 0;
		foreach ( $shorts as $short ) {
			if ( ! is_string( $short ) || ! preg_match( '/^[a-z0-9_]+$/', $short ) ) {
				continue;
			}
			$table  = $wpdb->prefix . self::PREFIX . $short;
			// lower_case_table_names=1＋前綴有大寫時 SHOW TABLES 回小寫：比對不分大小寫，不然表都留著（tail030）。
			$exists = YSTableMaker::same_table_name( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ), $table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $exists ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定（前綴＋常數）
			if ( false !== $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ) ) {
				++$dropped;
			}
		}
		return $dropped;
	}

	/**
	 * 清目前這個站的 option 與 transient。
	 *
	 * @param string $prefix 前綴（測試時用較窄的前綴）。
	 * @return int 刪掉的列數。
	 */
	public static function purge_site( string $prefix = self::PREFIX ): int {
		global $wpdb;
		if ( '' === $prefix ) {
			return 0;
		}
		$likes = [];
		foreach ( [ '', '_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_' ] as $head ) {
			$likes[] = $wpdb->esc_like( $head . $prefix ) . '%';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$likes
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $deleted;
	}

	/**
	 * 外部物件快取裡快取表那一層（群組 ys_mcp）整批失效（換 last_changed）。沒有外部物件快取時不做事。
	 */
	public static function flush_object_cache(): void {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_set_last_changed' ) ) {
			wp_cache_set_last_changed( self::CACHE_GROUP );
		}
	}

	/**
	 * 清本外掛寫在文章上的 post meta（v0.2：預覽連結權杖 _ys_mcp_preview_tokens）。
	 *
	 * @return int 刪掉的列數。
	 */
	public static function purge_post_meta(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", '_ys_mcp_preview_tokens' ) );
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		}
		return $deleted;
	}

	/**
	 * 多站：清網路層的 site transient（sitemeta）。單站不做事（site transient 在 options，purge_site 已清）。
	 *
	 * @param string $prefix 前綴。
	 * @return int 刪掉的列數。
	 */
	public static function purge_network( string $prefix = self::PREFIX ): int {
		global $wpdb;
		if ( '' === $prefix || ! is_multisite() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
				$wpdb->esc_like( '_site_transient_' . $prefix ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_' . $prefix ) . '%'
			)
		);
	}
}
