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
	 * @param callable $read 要執行的程式。
	 * @return array{0: mixed, 1: bool} [回傳值, 有沒有查詢失敗]
	 * @throws \Throwable 程式丟的例外照樣往外丟（filter 已拿掉）。
	 */
	public static function watch( callable $read ): array {
		global $wpdb;
		$failed = false;
		$look   = static function ( $query ) use ( &$failed ) {
			global $wpdb;
			$failed = $failed || '' !== (string) $wpdb->last_error;
			return $query;
		};
		$wpdb->last_error = ''; // 前面別人留下的錯誤不算這次的。
		add_filter( 'query', $look, PHP_INT_MIN );
		try {
			$result = $read();
		} finally {
			remove_filter( 'query', $look, PHP_INT_MIN );
		}
		return [ $result, $failed || '' !== (string) $wpdb->last_error ];
	}
}
