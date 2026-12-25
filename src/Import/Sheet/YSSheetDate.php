<?php
/**
 * 讀試算表：日期與時間（純函式）。Excel 存的是「從 1900（或 1904）年起第幾天」，小數是時間。
 *
 * 寫法：2026-12-24、2026-12-24 09:30（秒不是 0 才寫秒）、只有時間 09:30、累計時數 36:00。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetDate {

	private const DAY = 86400;

	/** 9999-12-31 是第幾天（從 1900 起算）。 */
	private const LAST_DAY = 2958465;

	/** 1904 起算的第 0 天，是 1900 起算的第幾天。 */
	private const SHIFT_1904 = 1462;

	/**
	 * 存的數字 → 日期文字；不在日期範圍回 null。
	 *
	 * @param float         $serial 第幾天。
	 * @param YSSheetFormat $format 格式（要有日期或時間）。
	 * @param bool          $y1904  從 1904 年起算。
	 */
	public static function text( float $serial, YSSheetFormat $format, bool $y1904 ): ?string {
		if ( $serial < 0 || $serial >= self::LAST_DAY + 1 ) {
			return null;
		}
		$seconds = (int) round( $serial * self::DAY );
		$clock   = $seconds % self::DAY;
		if ( ! $format->date && ( $format->elapsed || $seconds < self::DAY ) ) {
			return self::clock( $seconds );
		}
		$day = intdiv( $seconds, self::DAY ) + ( $y1904 ? self::SHIFT_1904 : 0 );
		if ( $day > self::LAST_DAY ) {
			return null;
		}
		if ( $day < 1 ) {
			return $format->time ? self::clock( $clock ) : null; // 第 0 天只有時間才有意義。
		}
		// Excel 把 1900 年當閏年：第 60 天是不存在的 2/29，之後的天數都多一天。
		$date = 60 === $day ? '1900-02-29' : gmdate( 'Y-m-d', ( $day - ( $day > 60 ? 25569 : 25568 ) ) * self::DAY );
		return $format->time || $clock > 0 ? $date . ' ' . self::clock( $clock ) : $date;
	}

	/**
	 * 檔案直接寫成 ISO 日期的（2026-12-24T09:30:00）→ 同樣的寫法；看不懂照原樣。
	 *
	 * @param string $value 值。
	 */
	public static function iso( string $value ): string {
		if ( ! preg_match( '/^(\d{4}-\d\d-\d\d)(?:T(\d\d):(\d\d)(?::(\d\d))?)?/', $value, $m ) ) {
			return $value;
		}
		return $m[1] . ( isset( $m[2] ) ? ' ' . self::clock( (int) $m[2] * 3600 + (int) $m[3] * 60 + (int) ( $m[4] ?? 0 ) ) : '' );
	}

	/**
	 * 幾秒 → 時:分（秒不是 0 才寫秒）。
	 *
	 * @param int $seconds 秒。
	 */
	private static function clock( int $seconds ): string {
		$out = sprintf( '%02d:%02d', intdiv( $seconds, 3600 ), intdiv( $seconds, 60 ) % 60 );
		return 0 === $seconds % 60 ? $out : $out . sprintf( ':%02d', $seconds % 60 );
	}
}
