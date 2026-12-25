<?php
/**
 * 讀試算表：存的數字＋格式 → 使用者會打的字（純函式）。
 *
 * - 幣別、千分位不留（1200，不是 NT$1,200）；百分比給 15%；科學記號展開（條碼 4710000000001）。
 * - 小數最多 15 位有效數字（Excel 就只記這麼多），19.989999999999998 還原成 19.99。
 * - 前面補 0 的格式（00000）照補。
 * - 存的比畫面顯示的長時給存的值並標出來：價格少一位會算錯，照畫面給就看不出來了。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetNumber {

	/** Excel 記得的有效位數。 */
	private const DIGITS = 15;

	/** 一般格式最多顯示幾個字。 */
	private const GENERAL_WIDTH = 11;

	/**
	 * 一格數字的文字。
	 *
	 * @param string        $raw    檔案裡存的數字。
	 * @param YSSheetFormat $format 格式。
	 * @param bool          $y1904  日期從 1904 起算。
	 * @return array{text: string, mark: string, shown: string} mark：longer（存的比畫面長）、digits（超過 15 位）、
	 *         mask（格式會加字）、date（日期格式但不在日期範圍）、空字串；shown：longer 與 mask 時畫面上的樣子。
	 */
	public static function text( string $raw, YSSheetFormat $format, bool $y1904 = false ): array {
		$plain = self::plain( $raw );
		if ( null === $plain ) {
			return self::result( trim( $raw ) );
		}
		if ( $format->date || $format->time ) {
			$date = YSSheetDate::text( (float) $raw, $format, $y1904 );
			if ( null === $date ) {
				return self::result( $plain, 'date' );
			}
			return $format->date && ! $format->time && strlen( $date ) > 10 ? self::result( $date, 'longer', substr( $date, 0, 10 ) ) : self::result( $date );
		}
		$dot = strpos( $plain, '.' );
		if ( strlen( ltrim( $plain, '-' ) ) > self::DIGITS && false === $dot ) {
			return self::result( $plain, 'digits' );
		}
		if ( $format->general ) {
			$shown = false === $dot || strlen( ltrim( $plain, '-' ) ) <= self::GENERAL_WIDTH ? $plain : self::round( $plain, max( 0, self::GENERAL_WIDTH - 1 - strlen( ltrim( substr( $plain, 0, $dot ), '-' ) ) ) );
			return $shown === $plain ? self::result( $plain ) : self::result( $plain, 'longer', $shown );
		}
		if ( ! $format->fixed ) {
			return self::result( $plain );
		}
		if ( $format->pad > 0 && '-' !== $plain[0] ) {
			if ( $format->conditional ) {
				return self::result( $plain, 'mask' );
			}
			if ( false !== $dot ) {
				return self::result( $plain, 'longer', $format->mask( str_pad( self::round( $plain, 0 ), $format->pad, '0', STR_PAD_LEFT ) ) );
			}
			$text  = str_pad( $plain, $format->pad, '0', STR_PAD_LEFT );
			$shown = trim( $format->mask( $text ) );
			return $shown === $text ? self::result( $text ) : self::result( $text, 'mask', $shown );
		}
		$unit  = $format->percent ? '%' : '';
		$value = self::shift( $plain, $format->percent ? 2 : 0 );
		$scale = self::shift( $value, -3 * $format->thousands );
		$at    = strpos( $scale, '.' );
		if ( false === $at || strlen( $scale ) - $at - 1 <= $format->decimals ) {
			return self::result( $value . $unit );
		}
		return self::result( $value . $unit, 'longer', number_format( (float) $scale, $format->decimals ) . $unit );
	}

	/**
	 * 存的數字 → 一般寫法（沒有科學記號、沒有多的 0）；不是數字回 null。
	 *
	 * @param string $raw 檔案裡存的數字。
	 */
	public static function plain( string $raw ): ?string {
		$raw = trim( $raw );
		if ( strlen( $raw ) <= self::DIGITS && preg_match( '/^-?(?:[1-9]\d*|0\.\d*[1-9]|[1-9]\d*\.\d*[1-9])$/', $raw ) ) {
			return $raw; // 大部分的數字本來就是一般寫法。
		}
		if ( preg_match( '/^(-?)0*(\d+)$/', $raw, $m ) ) {
			return ( '0' === $m[2] ? '' : $m[1] ) . $m[2];
		}
		if ( ! is_numeric( $raw ) || ! is_finite( (float) $raw ) ) {
			return null;
		}
		// 先取 15 位有效數字，再把小數點移到該在的位置。
		[ $digits, $power ] = explode( 'E', sprintf( '%.' . ( self::DIGITS - 1 ) . 'E', (float) $raw ) );
		return self::shift( $digits, (int) $power );
	}

	/**
	 * 小數點往右（正）或往左（負）移幾位，去掉多的 0。
	 *
	 * @param string $value 數字。
	 * @param int    $move  幾位。
	 */
	private static function shift( string $value, int $move ): string {
		$sign   = '-' === $value[0] ? '-' : '';
		$parts  = explode( '.', ltrim( $value, '-' ) );
		$digits = $parts[0] . ( $parts[1] ?? '' );
		$at     = strlen( $parts[0] ) + $move;
		if ( $at <= 0 ) {
			$digits = str_repeat( '0', 1 - $at ) . $digits;
			$at     = 1;
		}
		$digits = str_pad( $digits, $at, '0' );
		$whole  = ltrim( substr( $digits, 0, $at ), '0' );
		$rest   = rtrim( substr( $digits, $at ), '0' );
		$out    = ( '' === $whole ? '0' : $whole ) . ( '' === $rest ? '' : '.' . $rest );
		return '0' === $out ? '0' : $sign . $out;
	}

	/**
	 * 四捨五入到幾位小數，去掉多的 0。
	 *
	 * @param string $plain    數字。
	 * @param int    $decimals 幾位。
	 */
	private static function round( string $plain, int $decimals ): string {
		return self::shift( number_format( (float) $plain, $decimals, '.', '' ), 0 );
	}

	/**
	 * 回傳的樣子。
	 *
	 * @param string $text  文字。
	 * @param string $mark  要提醒的事。
	 * @param string $shown 畫面上的樣子。
	 * @return array{text: string, mark: string, shown: string}
	 */
	private static function result( string $text, string $mark = '', string $shown = '' ): array {
		return [
			'text'  => $text,
			'mark'  => $mark,
			'shown' => $shown,
		];
	}
}
