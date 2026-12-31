<?php
/**
 * 優惠的期間（1.6.0）：排程模式（永久有效、限定期間、每月循環）跟後台藏起來的 schedule_mode 要一起改
 *
 * 後台畫面上選了排程模式，頁面的 JS（ys-ec-schedule-field.js 的 applyMode）會把隱藏的 schedule_mode 改成
 * monthly（每月循環）或 once（其他），YS CART 存檔只看 schedule_mode 決定要不要循環。這裡沒有 JS，要自己算，
 * 不然核准單寫「每月循環」、存的卻是一直有效。AI 只要給 schedule_ui_mode。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionSchedule {

	/** 店家看得到的排程模式。 */
	public const MODE = 'schedule_ui_mode';

	/** 後台藏起來的那一格：monthly 或 once。 */
	public const HIDDEN = 'schedule_mode';

	/** 起訖日期。 */
	public const DATES = [ 'valid_from', 'valid_to', 'start_at', 'end_at' ];

	/**
	 * schedule_mode 給了 YS CART 看不懂的（會存成一直有效），或跟排程模式互相矛盾（純函式）；沒有就回 null。
	 *
	 * @param array<string, mixed> $changes 要送出的欄位。
	 */
	public static function conflict( array $changes ): ?\WP_Error {
		if ( ! array_key_exists( self::HIDDEN, $changes ) ) {
			return null;
		}
		$hidden = YSCartForm::scalar( $changes[ self::HIDDEN ] );
		$tell   = '請只給 schedule_ui_mode（排程模式），schedule_mode 會自動跟著改。這次沒有送出。';
		if ( ! in_array( $hidden, [ 'once', 'monthly' ], true ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "schedule_mode 沒有「{$hidden}」這個選項。{$tell}" );
		}
		$mode = isset( $changes[ self::MODE ] ) ? YSCartForm::scalar( $changes[ self::MODE ] ) : null;
		return null === $mode || ( 'recurring' === $mode ) === ( 'monthly' === $hidden ) ? null : new \WP_Error( 'ys_mcp_invalid_input', "schedule_ui_mode（{$mode}）跟 schedule_mode（{$hidden}）互相矛盾。{$tell}" );
	}

	/**
	 * 補上沒有給的模式（純函式）：
	 * - 給了起訖日期、沒給模式：改成限定期間（表單預設是永久有效，送出時會把起訖清空）；原本是每月循環的不動。
	 * - 只給 schedule_mode（以前的指引教的）：算出排程模式。
	 * - 有排程模式：schedule_mode 一律跟著算。
	 *
	 * @param array<string, array<string, mixed>> $fields  表單上的欄位說明（有哪些模式、現在的值）。
	 * @param array<string, mixed>                $changes 要改的欄位。
	 * @return array<string, mixed>
	 */
	public static function filled( array $fields, array $changes ): array {
		$modes = (array) ( $fields[ self::MODE ]['names'] ?? [] );
		if ( ! isset( $modes['scheduled'] ) ) {
			return $changes;
		}
		$loops = isset( $modes['recurring'], $fields[ self::HIDDEN ] );
		if ( ! array_key_exists( self::MODE, $changes ) ) {
			$to = self::implied( $fields, $changes, $loops && 'recurring' === YSCartForm::scalar( $fields[ self::MODE ]['value'] ?? '' ), $loops ? YSCartForm::scalar( $changes[ self::HIDDEN ] ?? '' ) : '' );
			if ( '' === $to ) {
				return $changes;
			}
			$changes[ self::MODE ] = $to;
		}
		return $loops ? [ self::HIDDEN => 'recurring' === YSCartForm::scalar( $changes[ self::MODE ] ) ? 'monthly' : 'once' ] + $changes : $changes;
	}

	/**
	 * 沒有給模式時，從給的東西看出要哪一種（純函式）；看不出來回空字串（不改）。
	 *
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 * @param array<string, mixed>                $changes 要改的欄位。
	 * @param bool                                $loop    現在是不是每月循環。
	 * @param string                              $hidden  給的 schedule_mode。
	 */
	private static function implied( array $fields, array $changes, bool $loop, string $hidden ): string {
		if ( 'monthly' === $hidden ) {
			return 'recurring';
		}
		if ( $loop ) {
			$left = array_intersect_key( $changes + array_map( static fn( array $m ) => $m['value'] ?? null, $fields ), array_flip( self::DATES ) );
			return 'once' !== $hidden ? '' : ( [] === array_filter( $left, [ self::class, 'has' ] ) ? 'always' : 'scheduled' );
		}
		return [] === array_filter( array_intersect_key( $changes, array_flip( self::DATES ) ), [ self::class, 'has' ] ) ? '' : 'scheduled';
	}

	/**
	 * YS CART 存檔後的起訖（純函式）：永久有效的清空；優惠券「領取後 N 天」沒有開始，結束看最晚到期；其他照表單上的。
	 * 後台表單上的時間中間是 T、有秒，換成跟資料庫同一種寫法（跟 YSAdminApp::parse_schedule_input() 一樣），才能跟現在比先後。
	 *
	 * @param callable $now 改完的值。
	 * @return array{0: string, 1: string} [ 開始, 結束 ]；沒有設是空字串。
	 */
	public static function saved( callable $now ): array {
		$get  = static fn( string ...$names ): string => (string) current( array_filter( array_map( static fn( string $name ): string => trim( YSCartForm::scalar( $now( $name ) ?? '' ) ), $names ) ) );
		$mode = $get( self::MODE );
		$both = 'always' === $mode ? [ '', '' ] : ( 'relative_days' === $mode ? [ '', $get( 'valid_until' ) ] : [ $get( 'start_at', 'valid_from' ), $get( 'end_at', 'valid_to' ) ] );
		$both = str_replace( 'T', ' ', $both );
		return array_map( static fn( string $time ): string => 1 === substr_count( $time, ':' ) ? "{$time}:00" : $time, $both );
	}

	/**
	 * 選了限定期間，開始與結束時間卻都空白：YS CART 只存日期，會變成一直有效；有一個就回 null。
	 * 沒有給模式、只把日期清掉的不擋，核准單會寫「限定期間 → 永久有效」（emptied()）。
	 *
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	public static function undated( array $changes, callable $now, array $fields ): ?\WP_Error {
		$dates = array_intersect_key( $fields, array_flip( self::DATES ) );
		if ( [] === $dates || 'scheduled' !== YSCartForm::scalar( $changes[ self::MODE ] ?? '' ) || self::any( $dates, $changes, $now ) ) {
			return null;
		}
		$m    = $fields[ self::MODE ] ?? [];
		$name = static fn( string $value, string $else ): string => '「' . ( $m['names'][ $value ] ?? $else ) . '」';
		$mode = '「' . ( $m['label'] ?? '排程模式' ) . '」';
		$ask  = implode( '或', array_map( static fn( string $field, array $one ): string => "「{$one['label']}」（{$field}）", array_keys( $dates ), $dates ) );
		return new \WP_Error( 'ys_mcp_yscart_missing_value', $mode . '選' . $name( 'scheduled', '限定期間' ) . "時，至少要給{$ask}；兩個都空白，YS CART 會存成一直有效。要一直有效，{$mode}（" . self::MODE . '）請選' . $name( 'always', '永久有效' ) . '（always）。這次沒有送出。' );
	}

	/**
	 * 原本是限定期間，這次把日期都清掉、沒有給模式：存進去會變成永久有效，核准單要寫出來。
	 *
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $old     原來的值。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 * @return string[] 空著的那幾個日期（開單後有人補了就不能送）；不是這種情形是空的。
	 */
	public static function emptied( array $changes, callable $old, callable $now, array $fields ): array {
		$dates = array_intersect_key( $fields, array_flip( self::DATES ) );
		$is    = ! array_key_exists( self::MODE, $changes ) && 'scheduled' === YSCartForm::scalar( $old( self::MODE ) ?? '' ) && self::any( $dates, [], $old ) && ! self::any( $dates, $changes, $now );
		return $is ? array_keys( $dates ) : [];
	}

	/**
	 * 這幾個日期有沒有任何一個有填；給 null 的算清空。
	 *
	 * @param array<string, array<string, mixed>> $dates   日期欄位。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $now     值怎麼找。
	 */
	private static function any( array $dates, array $changes, callable $now ): bool {
		return [] !== array_filter( array_keys( $dates ), static fn( string $name ): bool => self::has( array_key_exists( $name, $changes ) ? $changes[ $name ] : $now( $name ) ) );
	}

	/**
	 * 核准單要另外說的：每月循環時後台編輯頁看不到起訖日，但到了結束日真的會停；改回限定期間會用到原本藏著的起訖日。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $old     原來的值（YSCartPromotionUse::reader()）。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 * @return array<string, string[]> [ 那句話 => 寫到哪幾欄 ]；沒有要說的是空的。
	 */
	public static function notes( string $kind, array $changes, callable $old, callable $now, array $fields ): array {
		$say = [];
		foreach ( self::DATES as $name ) {
			if ( isset( $fields[ $name ] ) && self::has( $now( $name ) ) ) {
				$say[ $name ] = YSCartPromotionText::value( $kind, $name, $fields[ $name ], $now( $name ), $now );
			}
		}
		$mode = YSCartForm::scalar( $now( self::MODE ) ?? '' );
		if ( [] === $say || [] === array_intersect_key( $changes, array_flip( array_merge( self::DATES, [ self::MODE ] ) ) ) ) {
			return [];
		}
		if ( 'recurring' === $mode ) {
			if ( isset( $say['start_at'], $say['end_at'] ) ) {
				$text = sprintf( /* translators: 1: 開始日 2: 結束日 */ __( '這個活動是每月循環，後台編輯頁看不到起訖日；開始日（%1$s）之前不會開始，到了結束日（%2$s）活動就會停止。', 'ys-mcp' ), $say['start_at'], $say['end_at'] );
			} elseif ( isset( $say['start_at'] ) ) {
				$text = sprintf( /* translators: %s: 開始日 */ __( '這個活動是每月循環，後台編輯頁看不到起訖日；開始日（%s）之前不會開始。', 'ys-mcp' ), $say['start_at'] );
			} else {
				$text = sprintf( /* translators: %s: 結束日 */ __( '這個活動是每月循環，後台編輯頁看不到起訖日；到了結束日（%s）活動就會停止。', 'ys-mcp' ), $say['end_at'] );
			}
			return [ $text => array_keys( $say ) ];
		}
		$kept = array_diff_key( $say, $changes );
		if ( 'scheduled' !== $mode || 'recurring' !== YSCartForm::scalar( $old( self::MODE ) ?? '' ) || [] === $kept ) {
			return [];
		}
		$list = implode( __( '、', 'ys-mcp' ), array_map( static fn( string $name, string $text ): string => $fields[ $name ]['label'] . ' ' . $text, array_keys( $kept ), $kept ) );
		return [ sprintf( /* translators: %s: 開始時間、結束時間 */ __( '限定期間用的是原本就有的時間：%s。', 'ys-mcp' ), $list ) => array_keys( $kept ) ];
	}

	/**
	 * 有沒有填（純函式）。
	 *
	 * @param mixed $value 值。
	 */
	private static function has( $value ): bool {
		return is_scalar( $value ) && '' !== trim( (string) $value );
	}
}
