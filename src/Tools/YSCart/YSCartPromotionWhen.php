<?php
/**
 * 優惠什麼時候開始、什麼時候有效（1.6.0，純函式）：核准後馬上、某一天才開始、每月幾號、每週幾、每天幾點、什麼時候結束
 *
 * 現在有沒有輪到，判斷跟 YS CART 一樣（YSDiscountEligibilityService::passes_time_window()）：星期、時段（兩個都有才算，可以過夜）、
 * 每月幾號（可以跨到下個月）都要符合。時間都是站台時間。
 * 啟用了 YS CART 也不會用的，說為什麼：已經結束、結束時間存成 0000-00-00、手動套用、適用範圍沒有選。
 * 這兩種（0000-00-00、手動套用）在後台存一次檔就會變，修改的核准單要另外說存檔後會不會生效（saved()）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionWhen {

	/** 沒有要改、存檔時也會跟著變的（YSCartPromotionRow::turns()），那一列的標題。 */
	public const ALSO = '存檔時 YS CART 會一起改';

	/** 什麼時候生效靠表單上的哪幾欄。 */
	public const USES = [ 'type', 'schedule_ui_mode', 'start_at', 'valid_from', 'end_at', 'valid_to', 'valid_until', 'schedule_day_from', 'schedule_day_to', 'day_of_week[]', 'time_from', 'time_to', 'apply_scope', 'apply_product_ids[]', 'apply_variant_ids[]', 'apply_category_ids[]', 'apply_brand_ids[]' ];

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
		$never           = self::never( $fields, $end, $now );
		if ( [] !== $never ) {
			return [ $never, YSCartPromotionActive::NEVER ];
		}
		[ $only, $open ] = self::windows( $fields, $get, $now );
		$later           = '' !== $start && $start > $now;
		$first           = $later ? self::minute( $start ) . ' 才開始' : ( $open ? '核准後馬上生效' . ( '' !== $start ? '（開始時間 ' . self::minute( $start ) . ' 已過）' : '' ) : '核准後先不會生效，要等到下面的時間' );
		$last            = '' !== $end ? [ self::minute( $end ) . ' 結束' ] : ( isset( $fields['end_at'] ) || isset( $fields['valid_to'] ) ? [ '沒有結束時間' ] : [] );
		return [ array_merge( [ $first ], $only, $last ), $later || ! $open ? YSCartPromotionActive::LATER : YSCartPromotionActive::NOW ];
	}

	/**
	 * 沒有要改、存檔時也會跟著變的：一行一個「原本 → 存檔後」；會員等級的購物金設定被清掉的，最後說為什麼。
	 *
	 * @param string                              $kind  種類。
	 * @param array<string, array<string, mixed>> $turns YSCartPromotionRow::turns()。
	 * @param string                              $end   存檔後的結束時間；沒有是空字串。
	 */
	public static function turned( string $kind, array $turns, string $end ): string {
		$out = [];
		foreach ( $turns as $name => $m ) {
			$then  = in_array( $name, YSCartPromotionRow::TIER_CREDIT, true ) ? '沒有' : ( '' === $end ? '沒有結束時間' : self::minute( $end ) );
			$out[] = 'manual_apply' === $name ? '手動套用 → 自動套用' : $m['label'] . ' ' . YSCartPromotionActive::say( $kind, $name, $m, static fn() => null ) . ' → ' . $then;
		}
		$lost = array_intersect_key( $turns, array_flip( YSCartPromotionRow::TIER_CREDIT ) );
		return implode( "\n", array_merge( $out, [] === $lost ? [] : [ '商店沒有開購物金，存檔就會清掉；以後打開購物金，要再設一次。' ] ) );
	}

	/**
	 * 現在不會生效、存檔後就會的（手動套用、結束時間 0000-00-00），修改的核准單要寫的那一句：為什麼現在不會、存檔後會怎樣。
	 *
	 * @param array<string, array<string, mixed>> $turns  YSCartPromotionRow::turns() 裡的這兩種。
	 * @param array<string, array<string, mixed>> $fields 表單上的欄位說明。
	 * @param callable                            $after  改完的值。
	 * @param bool                                $on     現在是不是啟用中。
	 * @param string                              $now    現在的站台時間。
	 */
	public static function saved( array $turns, array $fields, callable $after, bool $on, string $now ): string {
		$form = [];
		foreach ( array_intersect_key( $fields, array_flip( self::USES ) ) as $name => $m ) {
			$form[ $name ] = [ 'value' => $after( (string) $name ) ] + $m;
		}
		[ $start, $end ] = YSCartPromotionSchedule::saved( $after );
		$form            = [ 'start_at' => [ 'value' => $start ], 'end_at' => [ 'value' => $end ] ] + array_diff_key( $form, [ 'valid_from' => 1, 'valid_to' => 1 ] );
		if ( 'recurring' !== YSCartForm::scalar( $after( YSCartPromotionSchedule::MODE ) ?? '' ) ) {
			unset( $form['schedule_day_from'], $form['schedule_day_to'] );
		}
		[ $time, $when ] = self::lines( $form, true, $now );
		$why             = implode( '；', array_map( static fn( string $name ): string => 'manual_apply' === $name ? '手動套用，YS CART 不會自動折' : '結束時間是 0000-00-00，YS CART 當成已經過期', array_keys( $turns ) ) );
		$then            = [
			YSCartPromotionActive::NOW   => $on ? '存檔後就會開始生效' : '存檔後，啟用就會生效',
			YSCartPromotionActive::LATER => ( $on ? '存檔後，時間到了就會開始生效：' : '存檔後，啟用了、時間到了就會生效：' ) . implode( '、', preg_grep( '/^核准後/u', $time, PREG_GREP_INVERT ) ),
			YSCartPromotionActive::NEVER => '存檔後還是不會生效：' . str_replace( '，啟用也不會生效', '', implode( '；', $time ) ),
		][ $when ];
		return "這筆現在不會生效（{$why}）。{$then}。";
	}

	/**
	 * 啟用了也不會生效的每一個原因；會生效的回空陣列。
	 *
	 * @param array<string, array<string, mixed>> $fields 欄位。
	 * @param string                              $end    結束時間；沒有是空字串。
	 * @param string                              $now    現在。
	 * @return string[]
	 */
	private static function never( array $fields, string $end, string $now ): array {
		$out = [];
		if ( YSCartPromotionRow::is_zero( $end ) ) {
			$out[] = '結束時間存的是 0000-00-00，YS CART 會當成已經過期，啟用也不會生效（後台看到的是空白，在後台打開再存一次就會變成沒有結束時間）';
		} elseif ( '' !== $end && $end < $now ) {
			$out[] = self::minute( $end ) . ' 已經結束，啟用也不會生效';
		}
		if ( YSCartPromotionText::is_on( $fields['manual_apply']['value'] ?? '' ) ) {
			$out[] = '這個活動是手動套用，YS CART 不會自動折，啟用也不會生效（後台編輯頁沒有這個開關，在後台打開再存一次就會變成自動套用）';
		}
		$none = YSCartPromotionUse::unpicked( $fields );
		return array_merge( $out, '' === $none ? [] : [ "適用範圍沒有選{$none}，啟用也不會生效" ] );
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
			$full          = static fn( string $time ): string => 5 === strlen( $time ) ? "{$time}:00" : $time; // 有秒的照秒比，跟 YS CART 一樣。
			[ $from, $to ] = [ $full( $from ), $full( $to ) ];
			$out[]         = '每天 ' . YSCartPromotionRow::clock( $from ) . ' 到' . ( $from > $to ? '隔天 ' : ' ' ) . YSCartPromotionRow::clock( $to );
			$open          = $open && $in( substr( $now, 11, 8 ), $from, $to );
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
