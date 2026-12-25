<?php
/**
 * 檔案匯入：一格的內容怎麼看（YS CART 與 WooCommerce 共用，兩邊對同一格的看法一樣）。純函式，不讀資料庫。
 *
 * 收店家在表格裡常見的寫法；看不懂的回 null，不猜。單位（500g、10 cm）與分不出月日的日期（12/31/2026）都算看不懂。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

final class YSImportCell {

	/** 日期（後面可以有時間）。 */
	private const DATE = '#^(\d{4})(?:[-/]|年)(\d{1,2})(?:[-/]|月)(\d{1,2})日?(?:[ T]+(\S.*))?$#u';

	private const YES = [ '1', 'yes', 'y', 'true', 'on', '是', '啟用', '開', '開啟' ];
	private const NO  = [ '0', 'no', 'n', 'false', 'off', '否', '停用', '關', '關閉' ];

	/**
	 * 數字：收千分位（分組要對）、NT$、$、元；回去掉這些的數字。
	 *
	 * @param string $cell 內容。
	 */
	public static function number( string $cell ): ?string {
		if ( 1 !== preg_match( '/^(?:NT\$?|\$)?\s*(-?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?)\s*元?$/iu', trim( $cell ), $m ) ) {
			return null;
		}
		return str_replace( ',', '', $m[1] );
	}

	/**
	 * 整數（庫存、排序）：-1 也收；小數點後都是 0 也算（試算表會存成 5.00）。
	 *
	 * @param string $cell 內容。
	 */
	public static function int( string $cell ): ?int {
		$n = self::number( $cell );
		return null !== $n && 1 === preg_match( '/^(-?\d{1,9})(?:\.0+)?$/', $n, $m ) ? (int) $m[1] : null;
	}

	/**
	 * 日期 → YYYY-MM-DD：收 2026-12-31、2026/12/31、2026年12月31日，後面有時間也可以（時間用 time() 拿）。
	 *
	 * @param string $cell 內容。
	 */
	public static function date( string $cell ): ?string {
		if ( 1 !== preg_match( self::DATE, trim( $cell ), $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || null === self::time( $cell ) ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d', (int) $m[1], (int) $m[2], (int) $m[3] );
	}

	/**
	 * 日期後面的時間 → HH:MM；沒有時間回空字串，看不懂回 null。
	 *
	 * @param string $cell    內容。
	 * @param bool   $seconds 要不要秒（HH:MM:SS；沒寫秒＝00）。
	 */
	public static function time( string $cell, bool $seconds = false ): ?string {
		$text = 1 === preg_match( self::DATE, trim( $cell ), $m ) ? (string) ( $m[4] ?? '' ) : '';
		if ( '' === $text ) {
			return '';
		}
		if ( 1 !== preg_match( '/^(上午|下午)?\s*(\d{1,2}):([0-5]\d)(?::([0-5]\d)(?:\.\d+)?)?\s*(AM|PM)?$/iu', $text, $m ) || (int) $m[2] > 23 ) {
			return null;
		}
		$hour = (int) $m[2];
		$half = '' !== $m[1] ? ( '下午' === $m[1] ? 'PM' : 'AM' ) : strtoupper( $m[5] ?? '' );
		if ( '' !== $half && $hour <= 12 ) {
			$hour = $hour % 12 + ( 'PM' === $half ? 12 : 0 );
		}
		return sprintf( '%02d:%s', $hour, $m[3] ) . ( $seconds ? sprintf( ':%02d', (int) ( $m[4] ?? 0 ) ) : '' );
	}

	/**
	 * 是或否。
	 *
	 * @param string $cell 內容。
	 */
	public static function flag( string $cell ): ?bool {
		$v = strtolower( trim( $cell ) );
		if ( in_array( $v, self::YES, true ) ) {
			return true;
		}
		return in_array( $v, self::NO, true ) ? false : null;
	}
}
