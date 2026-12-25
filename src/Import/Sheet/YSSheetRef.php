<?php
/**
 * 讀試算表：儲存格位置（A1、AB12）與欄的編號互換（純函式）。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetRef {

	/**
	 * 欄的編號（從 0 起）→ 字母：0 → A、27 → AB。
	 *
	 * @param int $col 欄。
	 */
	public static function letters( int $col ): string {
		$out = '';
		for ( $n = $col + 1; $n > 0; $n = intdiv( $n - 1, 26 ) ) {
			$out = chr( 65 + ( $n - 1 ) % 26 ) . $out;
		}
		return $out;
	}

	/**
	 * 位置 → 欄的編號（AB12 → 27）；看不懂回 -1。
	 *
	 * @param string $ref 位置。
	 */
	public static function col( string $ref ): int {
		$n   = 0;
		$len = strspn( $ref, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' );
		if ( $len < 1 || $len > 3 ) {
			return -1;
		}
		for ( $i = 0; $i < $len; $i++ ) {
			$n = $n * 26 + ord( $ref[ $i ] ) - 64;
		}
		return $n - 1;
	}

	/**
	 * 範圍（A3:B4）→ [ 左欄, 上列, 右欄, 下列 ]；看不懂回 null。
	 *
	 * @param string $ref 範圍。
	 * @return int[]|null
	 */
	public static function range( string $ref ): ?array {
		if ( ! preg_match( '/^([A-Z]{1,3})(\d{1,7})(?::([A-Z]{1,3})(\d{1,7}))?$/', $ref, $m ) ) {
			return null;
		}
		return [ self::col( $m[1] ), (int) $m[2], self::col( $m[3] ?? $m[1] ), (int) ( $m[4] ?? $m[2] ) ];
	}
}
