<?php
/**
 * 優惠什麼時候開始、什麼時候有效（1.6.0，純函式）：核准後馬上、某一天才開始、每月幾號、每週幾、每天幾點、什麼時候結束
 *
 * 現在有沒有輪到，判斷跟 YS CART 一樣（YSDiscountEligibilityService::passes_time_window()）：星期、時段（兩個都有才算，可以過夜）、
 * 每月幾號（可以跨到下個月）都要符合。時間都是站台時間。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionWhen {

	/** 星期的名稱，跟 YS CART 一樣從週日（0）起。 */
	private const WEEK = [ '週日', '週一', '週二', '週三', '週四', '週五', '週六' ];

	/**
	 * 生效時間的每一行，與啟用後是馬上、以後、還是不會開始。
	 *
	 * @param array<string, array<string, mixed>> $fields 欄位（YSCartPromotionRow::fields()）。
	 * @param bool                                $to     true＝啟用，false＝停用。
	 * @param string                              $now    現在的站台時間（Y-m-d H:i:s）。
	 * @return array{0: string[], 1: string}
	 */
	public static function lines( array $fields, bool $to, string $now ): array {
		if ( ! $to ) {
			return [ [ '核准後馬上停用' ], YSCartPromotionActive::NOW ];
		}
		$get            = static fn( string ...$names ): string => (string) current( array_filter( array_map( static fn( string $name ): string => is_string( $fields[ $name ]['value'] ?? null ) ? $fields[ $name ]['value'] : '', $names ) ) );
		[ $start, $end ] = [ $get( 'start_at', 'valid_from' ), $get( 'end_at', 'valid_to' ) ];
		if ( '' !== $end && $end < $now ) {
			return [ [ self::minute( $end ) . ' 已經結束，啟用也不會生效' ], YSCartPromotionActive::NEVER ];
		}
		[ $only, $open ] = self::windows( $fields, $get, $now );
		$later           = '' !== $start && $start > $now;
		$first           = $later ? self::minute( $start ) . ' 才開始' : ( $open ? '核准後馬上生效' . ( '' !== $start ? '（開始時間 ' . self::minute( $start ) . ' 已過）' : '' ) : '核准後先不會生效，要等到下面的時間' );
		$last            = '' !== $end ? [ self::minute( $end ) . ' 結束' ] : ( isset( $fields['end_at'] ) || isset( $fields['valid_to'] ) ? [ '沒有結束時間' ] : [] );
		return [ array_merge( [ $first ], $only, $last ), $later || ! $open ? YSCartPromotionActive::LATER : YSCartPromotionActive::NOW ];
	}

	/**
	 * 每月幾號、每週幾、每天幾點，與現在有沒有都輪到。
	 *
	 * @param array<string, array<string, mixed>> $fields 欄位。
	 * @param callable                            $get    function( 欄位名 ): 文字。
	 * @param string                              $now    現在。
	 * @return array{0: string[], 1: bool}
	 */
	private static function windows( array $fields, callable $get, string $now ): array {
		$out  = [];
		$open = true;
		$in   = static fn( $value, $from, $to ): bool => $from <= $to ? $value >= $from && $value <= $to : $value >= $from || $value <= $to;
		$from = (int) $get( 'schedule_day_from' );
		$to   = (int) $get( 'schedule_day_to' );
		if ( $from > 0 && $to > 0 ) {
			$out[] = "每月 {$from} 號" . ( $from === $to ? '' : '到' . ( $from > $to ? '下個月 ' : ' ' ) . "{$to} 號" );
			$open  = $in( (int) substr( $now, 8, 2 ), $from, $to );
		}
		$days = array_values( array_intersect( array_keys( self::WEEK ), array_map( 'intval', array_filter( (array) ( $fields['day_of_week[]']['value'] ?? [] ), 'is_numeric' ) ) ) );
		if ( [] !== $days ) {
			$out[] = '每' . implode( '、', array_map( static fn( int $day ): string => self::WEEK[ $day ], $days ) );
			$open  = $open && in_array( (int) gmdate( 'w', (int) strtotime( substr( $now, 0, 10 ) . ' UTC' ) ), $days, true );
		}
		[ $from, $to ] = [ $get( 'time_from' ), $get( 'time_to' ) ];
		if ( '' !== $from && '' !== $to ) {
			$out[] = "每天 {$from} 到" . ( $from > $to ? '隔天 ' : ' ' ) . $to;
			$open  = $open && $in( substr( $now, 11, 8 ), "{$from}:00", "{$to}:00" );
		}
		return [ $out, $open ];
	}

	/**
	 * 寫到分鐘：2027-01-01 00:00:00 → 2027-01-01 00:00。
	 *
	 * @param string $time 時間。
	 */
	private static function minute( string $time ): string {
		return substr( $time, 0, 16 );
	}
}
