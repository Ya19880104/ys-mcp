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

use YangSheep\MCP\Admin\YSAdminUi;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionWhen {

	/** 什麼時候生效靠表單上的哪幾欄。 */
	public const USES = [ 'type', 'schedule_ui_mode', 'start_at', 'valid_from', 'end_at', 'valid_to', 'valid_until', 'schedule_day_from', 'schedule_day_to', 'day_of_week[]', 'time_from', 'time_to', 'apply_scope', 'apply_product_ids[]', 'apply_variant_ids[]', 'apply_category_ids[]', 'apply_brand_ids[]' ];

	/** 沒有要改、存檔時也會跟著變的（YSCartPromotionRow::turns()），那一列的標題。 */
	public static function also(): string {
		return __( '存檔時 YS CART 會一起改', 'ys-mcp' );
	}

	/**
	 * 星期的名稱，跟 YS CART 一樣從週日（0）起。
	 *
	 * @return string[]
	 */
	private static function week(): array {
		return [ __( '週日', 'ys-mcp' ), __( '週一', 'ys-mcp' ), __( '週二', 'ys-mcp' ), __( '週三', 'ys-mcp' ), __( '週四', 'ys-mcp' ), __( '週五', 'ys-mcp' ), __( '週六', 'ys-mcp' ) ];
	}

	/**
	 * 生效時間的每一行，與啟用後是馬上、以後、還是不會開始。
	 *
	 * @param array<string, array<string, mixed>> $fields 欄位（YSCartPromotionRow::fields()）。
	 * @param bool                                $to     true＝啟用，false＝停用。
	 * @param string                              $now    現在的站台時間（Y-m-d H:i:s）。
	 * @param bool                                $brief  1.8.0：true＝saved() 用，不寫「核准後…」那一行，也不寫「啟用也不會生效」。
	 * @return array{0: string[], 1: string}
	 */
	public static function lines( array $fields, bool $to, string $now, bool $brief = false ): array {
		if ( ! $to ) {
			return [ [ __( '核准後馬上停用', 'ys-mcp' ) ], YSCartPromotionActive::NOW ];
		}
		$get            = static fn( string ...$names ): string => (string) current( array_filter( array_map( static fn( string $name ): string => is_string( $fields[ $name ]['value'] ?? null ) ? $fields[ $name ]['value'] : '', $names ) ) );
		[ $start, $end ] = [ $get( 'start_at', 'valid_from' ), $get( 'end_at', 'valid_to' ) ];
		$never           = self::never( $fields, $end, $now, $brief );
		if ( [] !== $never ) {
			return [ $never, YSCartPromotionActive::NEVER ];
		}
		[ $only, $open ] = self::windows( $fields, $get, $now );
		$later           = '' !== $start && $start > $now;
		if ( $later ) {
			$first = [ sprintf( /* translators: %s: 日期時間 */ __( '%s 才開始', 'ys-mcp' ), self::minute( $start ) ) ];
		} elseif ( $brief ) {
			$first = [];
		} elseif ( $open ) {
			$first = [ '' !== $start ? sprintf( /* translators: %s: 日期時間 */ __( '核准後馬上生效（開始時間 %s 已過）', 'ys-mcp' ), self::minute( $start ) ) : __( '核准後馬上生效', 'ys-mcp' ) ];
		} else {
			$first = [ __( '核准後先不會生效，要等到下面的時間', 'ys-mcp' ) ];
		}
		$last = '' !== $end ? [ sprintf( /* translators: %s: 日期時間 */ __( '%s 結束', 'ys-mcp' ), self::minute( $end ) ) ] : ( isset( $fields['end_at'] ) || isset( $fields['valid_to'] ) ? [ __( '沒有結束時間', 'ys-mcp' ) ] : [] );
		return [ array_merge( $first, $only, $last ), $later || ! $open ? YSCartPromotionActive::LATER : YSCartPromotionActive::NOW ];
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
			$then  = in_array( $name, YSCartPromotionRow::TIER_CREDIT, true ) ? __( '沒有', 'ys-mcp' ) : ( '' === $end ? __( '沒有結束時間', 'ys-mcp' ) : self::minute( $end ) );
			$out[] = 'manual_apply' === $name ? __( '手動套用 → 自動套用', 'ys-mcp' ) : $m['label'] . ' ' . YSCartPromotionActive::say( $kind, $name, $m, static fn() => null ) . ' → ' . $then;
		}
		$lost = array_intersect_key( $turns, array_flip( YSCartPromotionRow::TIER_CREDIT ) );
		return implode( "\n", array_merge( $out, [] === $lost ? [] : [ __( '商店沒有開購物金，存檔就會清掉；以後打開購物金，要再設一次。', 'ys-mcp' ) ] ) );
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
		[ $time, $when ] = self::lines( $form, true, $now, true );
		$why             = implode( __( '；', 'ys-mcp' ), array_map( static fn( string $name ): string => 'manual_apply' === $name ? __( '手動套用，YS CART 不會自動折', 'ys-mcp' ) : __( '結束時間是 0000-00-00，YS CART 當成已經過期', 'ys-mcp' ), array_keys( $turns ) ) );
		if ( YSCartPromotionActive::NOW === $when ) {
			$then = $on ? __( '存檔後就會開始生效。', 'ys-mcp' ) : __( '存檔後，啟用就會生效。', 'ys-mcp' );
		} elseif ( YSCartPromotionActive::LATER === $when ) {
			$then = sprintf( $on ? /* translators: %s: 什麼時候 */ __( '存檔後，時間到了就會開始生效：%s。', 'ys-mcp' ) : /* translators: %s: 什麼時候 */ __( '存檔後，啟用了、時間到了就會生效：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $time ) );
		} else {
			$then = sprintf( /* translators: %s: 原因 */ __( '存檔後還是不會生效：%s。', 'ys-mcp' ), implode( __( '；', 'ys-mcp' ), $time ) );
		}
		return YSAdminUi::sentences( [ sprintf( /* translators: %s: 原因 */ __( '這筆現在不會生效（%s）。', 'ys-mcp' ), $why ), $then ] );
	}

	/**
	 * 啟用了也不會生效的每一個原因；會生效的回空陣列。
	 *
	 * @param array<string, array<string, mixed>> $fields 欄位。
	 * @param string                              $end    結束時間；沒有是空字串。
	 * @param string                              $now    現在。
	 * @param bool                                $brief  true＝不寫「啟用也不會生效」（saved() 自己會說）。
	 * @return string[]
	 */
	private static function never( array $fields, string $end, string $now, bool $brief ): array {
		$out = [];
		if ( YSCartPromotionRow::is_zero( $end ) ) {
			$out[] = $brief
				? __( '結束時間存的是 0000-00-00，YS CART 會當成已經過期（後台看到的是空白，在後台打開再存一次就會變成沒有結束時間）', 'ys-mcp' )
				: __( '結束時間存的是 0000-00-00，YS CART 會當成已經過期，啟用也不會生效（後台看到的是空白，在後台打開再存一次就會變成沒有結束時間）', 'ys-mcp' );
		} elseif ( '' !== $end && $end < $now ) {
			$out[] = sprintf( $brief ? /* translators: %s: 日期時間 */ __( '%s 已經結束', 'ys-mcp' ) : /* translators: %s: 日期時間 */ __( '%s 已經結束，啟用也不會生效', 'ys-mcp' ), self::minute( $end ) );
		}
		if ( YSCartPromotionText::is_on( $fields['manual_apply']['value'] ?? '' ) ) {
			$out[] = $brief
				? __( '這個活動是手動套用，YS CART 不會自動折（後台編輯頁沒有這個開關，在後台打開再存一次就會變成自動套用）', 'ys-mcp' )
				: __( '這個活動是手動套用，YS CART 不會自動折，啟用也不會生效（後台編輯頁沒有這個開關，在後台打開再存一次就會變成自動套用）', 'ys-mcp' );
		}
		$none = YSCartPromotionUse::unpicked( $fields );
		if ( '' !== $none ) {
			$out[] = sprintf( $brief ? /* translators: %s: 商品、分類或品牌 */ __( '適用範圍沒有選%s', 'ys-mcp' ) : /* translators: %s: 商品、分類或品牌 */ __( '適用範圍沒有選%s，啟用也不會生效', 'ys-mcp' ), $none );
		}
		return $out;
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
			if ( $from === $to ) {
				$out[] = sprintf( /* translators: %d: 幾號 */ __( '每月 %d 號', 'ys-mcp' ), $from );
			} else {
				$out[] = sprintf( $from > $to ? /* translators: 1: 幾號起 2: 下個月幾號止 */ __( '每月 %1$d 號到下個月 %2$d 號', 'ys-mcp' ) : /* translators: 1: 幾號起 2: 幾號止 */ __( '每月 %1$d 號到 %2$d 號', 'ys-mcp' ), $from, $to );
			}
			$open  = $in( (int) substr( $now, 8, 2 ), $from, $to );
		}
		$week = self::week();
		$days = array_values( array_intersect( array_keys( $week ), array_map( 'intval', array_filter( (array) ( $fields['day_of_week[]']['value'] ?? [] ), 'is_numeric' ) ) ) );
		if ( [] !== $days ) {
			$out[] = sprintf( /* translators: %s: 星期幾 */ __( '每%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_map( static fn( int $day ): string => $week[ $day ], $days ) ) );
			$open  = $open && in_array( (int) gmdate( 'w', (int) strtotime( substr( $now, 0, 10 ) . ' UTC' ) ), $days, true );
		}
		[ $from, $to ] = [ $get( 'time_from' ), $get( 'time_to' ) ];
		if ( '' !== $from && '' !== $to ) {
			$full          = static fn( string $time ): string => 5 === strlen( $time ) ? "{$time}:00" : $time; // 有秒的照秒比，跟 YS CART 一樣。
			[ $from, $to ] = [ $full( $from ), $full( $to ) ];
			$out[]         = sprintf( $from > $to ? /* translators: 1: 幾點起 2: 隔天幾點止 */ __( '每天 %1$s 到隔天 %2$s', 'ys-mcp' ) : /* translators: 1: 幾點起 2: 幾點止 */ __( '每天 %1$s 到 %2$s', 'ys-mcp' ), YSCartPromotionRow::clock( $from ), YSCartPromotionRow::clock( $to ) );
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
