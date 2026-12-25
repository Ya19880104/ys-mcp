<?php
/**
 * 優惠的起訖日期送出之前就看得出不行的（1.6.0）：看不懂的字、沒有這一天、沒有寫幾點、結束比開始早
 *
 * YS CART 存檔只把 T 換成空白、補上秒數，其他照存：「明年二月」「2027/2/31」進了資料庫會變成沒有日期，優惠就一直有效。
 * 只寫日期的，YS CART 有的頁面拒絕、有的當成那天 0 點（結束時間就少了一天）；後台那一格也一定要選幾點幾分。
 * 結束比開始早的 YS CART 會拒絕，但那時已經請店家核准過了。只看這次有送的；空白等於清掉。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionDates {

	/** 開始 => 結束。 */
	private const PAIRS = [
		'valid_from' => 'valid_to',
		'start_at'   => 'end_at',
	];

	/** 後台收的寫法：年-月-日，接 T（或空白），時:分，可以再接秒。 */
	private const SHAPE = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/D';

	/**
	 * 有一個日期不行就回那一個；都可以回 null。
	 *
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	public static function error( array $changes, callable $now, array $fields ): ?\WP_Error {
		$sent = array_intersect_key( $changes, array_flip( YSCartPromotionSchedule::DATES ) );
		foreach ( $sent as $name => $value ) {
			if ( ! self::blank( $value ) && null === self::read( $value ) ) {
				$text = is_array( $value ) ? '一串清單' : mb_substr( trim( YSCartForm::scalar( $value ) ), 0, 40 );
				$why  = null !== self::read( "{$text}T00:00" ) ? '沒有寫幾點。那一天要整天都算，開始寫 T00:00，結束寫 T23:59。' : 'YS CART 看不懂的日期會存成沒有日期，等於不限。';
				return new \WP_Error( 'ys_mcp_yscart_bad_date', self::label( $fields, $name ) . "（{$name}）要寫成 2027-02-28T23:59 這樣（年-月-日T時:分，月、日、時、分都是兩位數），而且要是真的有的日期；這次給的是「{$text}」，{$why}這次沒有送出。" );
			}
		}
		foreach ( self::PAIRS as $from => $to ) {
			if ( [] === array_intersect_key( $sent, [ $from => 1, $to => 1 ] ) ) {
				continue;
			}
			$time = array_map( static fn( string $name ): ?string => self::read( array_key_exists( $name, $sent ) ? $sent[ $name ] : $now( $name ) ), [ $from, $to ] );
			if ( null !== $time[0] && null !== $time[1] && $time[1] < $time[0] ) {
				$say = static fn( string $name, string $at ): string => self::label( $fields, $name ) . "（{$name}，" . (string) preg_replace( '/:00$/D', '', $at ) . ( array_key_exists( $name, $sent ) ? '' : '，這次沒改' ) . '）';
				return new \WP_Error( 'ys_mcp_yscart_bad_date', $say( $to, $time[1] ) . '比' . $say( $from, $time[0] ) . '還早，活動不會生效；請改其中一個。這次沒有送出。' );
			}
		}
		return null;
	}

	/**
	 * 看得懂的日期 → Y-m-d H:i:s（可以直接比先後）；看不懂、沒有這一天回 null（純函式）。
	 *
	 * @param mixed $value 值。
	 */
	private static function read( $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( self::SHAPE, trim( $value ), $at ) ) {
			return null;
		}
		$at += [ 6 => '00' ];
		$is  = checkdate( (int) $at[2], (int) $at[3], (int) $at[1] ) && (int) $at[4] < 24 && (int) $at[5] < 60 && (int) $at[6] < 60;
		return $is ? "{$at[1]}-{$at[2]}-{$at[3]} {$at[4]}:{$at[5]}:{$at[6]}" : null;
	}

	/**
	 * 沒有填（純函式）：清掉日期。
	 *
	 * @param mixed $value 值。
	 */
	private static function blank( $value ): bool {
		return null === $value || ( is_string( $value ) && '' === trim( $value ) );
	}

	/**
	 * 欄位在後台叫什麼。
	 *
	 * @param array<string, array<string, mixed>> $fields 欄位說明。
	 * @param string                              $name   欄位名。
	 */
	private static function label( array $fields, string $name ): string {
		return '「' . ( $fields[ $name ]['label'] ?? $name ) . '」';
	}
}
