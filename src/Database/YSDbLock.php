<?php
/**
 * 資料庫具名鎖（GET_LOCK／RELEASE_LOCK，sec030）
 *
 * GET_LOCK 是連線層級的：拿鎖、放鎖要在同一條連到主庫的連線上，別的請求才會看到同一把鎖。
 * 讀寫分離的 db.php drop-in（HyperDB、LudicrousDB）只看 SQL 開頭判斷讀寫，SELECT GET_LOCK(...) 會被當成讀、送到唯讀副本：
 * 每台副本各有各的鎖，兩個請求可以同時「拿到」同一把鎖，互斥就失效了。
 * 這裡拿鎖前先叫 drop-in 把之後的讀取都送主庫（LudicrousDB 新版 send_reads_to_primaries()、HyperDB 與舊版 LudicrousDB
 * send_reads_to_masters()；兩個都是公開方法，原生 wpdb 沒有就不做事）。代價：這個請求之後的讀取都走主庫
 * （只有要拿鎖的寫入請求才會這樣：結構化內容寫入、AI 翻譯）。
 * 其他自己做讀寫分離、又沒有這兩個方法的 drop-in 不保證（README「已知限制」）。
 *
 * @package YangSheep\MCP\Database
 */

namespace YangSheep\MCP\Database;

defined( 'ABSPATH' ) || exit;

final class YSDbLock {

	/** drop-in 把讀取送主庫的方法（先試新名稱）。 */
	public const PRIMARY_METHODS = [ 'send_reads_to_primaries', 'send_reads_to_masters' ];

	/**
	 * 拿具名鎖。
	 *
	 * @param string $name    鎖名（≤ 64 字）。
	 * @param int    $timeout 最多等幾秒（0＝不等）。
	 * @return string|null GET_LOCK 的結果：'1' 拿到、'0' 別人拿著、null 資料庫出錯。
	 */
	public static function get( string $name, int $timeout ): ?string {
		global $wpdb;
		self::route_to_primary();
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, $timeout ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null === $got ? null : (string) $got;
	}

	/**
	 * 放掉具名鎖。
	 *
	 * @param string $name 鎖名。
	 */
	public static function release( string $name ): void {
		global $wpdb;
		self::route_to_primary();
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 叫讀寫分離的 drop-in 把讀取送主庫。回用了哪個方法（原生 wpdb 回空字串）。
	 */
	public static function route_to_primary(): string {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return '';
		}
		foreach ( self::PRIMARY_METHODS as $method ) {
			if ( method_exists( $wpdb, $method ) && is_callable( [ $wpdb, $method ] ) ) {
				$wpdb->{$method}();
				return $method;
			}
		}
		return '';
	}
}
