<?php
/**
 * 執行一段讀資料的程式，記下中間有沒有任何一次查詢失敗
 *
 * wpdb 每次查詢一開始就清掉上一次的錯誤（last_error）。別人的程式連著查好幾次時，前一句讀不到、下一句成功，
 * 事後再看 last_error 已經是空的，讀不到就會被當成「沒有資料」「金額是 0」。這裡在每次查詢送出前先看一眼上一次的結果。
 *
 * @package YangSheep\MCP\Database
 */

namespace YangSheep\MCP\Database;

defined( 'ABSPATH' ) || exit;

final class YSQueryErrors {

	/**
	 * 執行並記錄。
	 *
	 * @param callable      $read   要執行的程式。
	 * @param callable|null $counts 1.6.0：function( string 失敗的那一句 SQL ): bool，要不要算；不給＝都算。
	 * @return array{0: mixed, 1: bool} [回傳值, 有沒有查詢失敗]
	 * @throws \Throwable 程式丟的例外照樣往外丟（filter 已拿掉）。
	 */
	public static function watch( callable $read, ?callable $counts = null ): array {
		global $wpdb;
		$failed = false;
		$bad    = static function () use ( $counts ): bool {
			global $wpdb; // 下一句還沒送出，last_query 跟 last_error 都還是上一句的。
			return '' !== (string) $wpdb->last_error && ( null === $counts || $counts( (string) $wpdb->last_query ) );
		};
		$look   = static function ( $query ) use ( &$failed, $bad ) {
			$failed = $failed || $bad();
			return $query;
		};
		$wpdb->last_error = ''; // 前面別人留下的錯誤不算這次的。
		add_filter( 'query', $look, PHP_INT_MIN );
		try {
			$result = $read();
		} finally {
			remove_filter( 'query', $look, PHP_INT_MIN );
		}
		return [ $result, $failed || $bad() ];
	}

	/**
	 * 這張表現在查不查得到（1.6.0）。資料庫沒連上時 wpdb 不寫 last_error，只有 query() 會回 false，所以要直接問一次。
	 *
	 * @param string $table 資料表名稱（不含前綴，寫死在程式裡的）。
	 */
	public static function reachable( string $table ): bool {
		global $wpdb;
		return false !== $wpdb->query( "SELECT 1 FROM `{$wpdb->prefix}{$table}` LIMIT 1" ); // phpcs:ignore WordPress.DB
	}
}
