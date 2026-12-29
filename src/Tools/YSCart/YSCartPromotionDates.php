<?php
/**
 * 優惠的日期送出之前就看得出不行的（1.6.0）：看不懂的字、沒有這一天、沒有寫幾點、結束比開始早
 *
 * 起訖時間 YS CART 存檔只把 T 換成空白、補上秒數，其他照存：「明年二月」「2027/2/31」進了資料庫會變成 0000-00-00，
 * 開始時間變成不限、結束時間變成已經過期。只寫日期的，YS CART 有的頁面拒絕、有的當成那天 0 點（結束時間就少了一天）。
 * 會員等級的到期日也照存，但看不懂的那個等級就不會自動升上去。其他的（領取期間、最晚到期、會員等級的起迄日期）
 * YS CART 會拒絕，但那時已經請店家核准過了。只看這次有改的：讀到什麼原樣送回、清空都不擋。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionDates {

	/** 哪一欄收哪一種寫法（SHAPES）。 */
	private const FIELDS = [
		'valid_from'           => 'time',
		'valid_to'             => 'time',
		'start_at'             => 'time',
		'end_at'               => 'time',
		'valid_until'          => 'time',
		'claim_start'          => 'strict',
		'claim_end'            => 'strict',
		'upgrade_period_start' => 'day',
		'upgrade_period_end'   => 'day',
		'duration_fixed_date'  => 'day',
	];

	/** 後台收的寫法：年-月-日，接 T（或空白），時:分，可以再接秒；strict 是用空白隔開時一定要有秒；day 只有日期。 */
	private const SHAPES = [
		'time'   => '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/D',
		'strict' => '/^(?!.{10} \d\d:\d\d$)(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/D',
		'day'    => '/^(\d{4})-(\d{2})-(\d{2})$/D',
	];

	/** 開始 => [ 結束, 反過來會怎樣 ]。 */
	private const PAIRS = [
		'valid_from'           => [ 'valid_to', '活動不會生效' ],
		'start_at'             => [ 'end_at', '活動不會生效' ],
		'claim_start'          => [ 'claim_end', '顧客領不到' ],
		'upgrade_period_start' => [ 'upgrade_period_end', '算不到任何消費' ],
	];

	/**
	 * 有一個日期不行就回那一個；都可以回 null。
	 *
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $now     改完的值。
	 * @param callable                            $old     原來的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	public static function error( array $changes, callable $now, callable $old, array $fields ): ?\WP_Error {
		$sent = array_filter( array_intersect_key( $changes, self::FIELDS ), static fn( $value, string $name ): bool => $value !== $old( $name ), ARRAY_FILTER_USE_BOTH );
		foreach ( $sent as $name => $value ) {
			if ( ! self::blank( $value ) && null === self::read( $name, $value ) ) {
				$text = is_array( $value ) ? '一串清單' : mb_substr( YSCartForm::scalar( $value ), 0, 40 );
				$why  = 'YS CART 看不懂這個日期。';
				if ( 'day' === self::FIELDS[ $name ] ) {
					$how = '2027-02-28 這樣（年-月-日，月、日都是兩位數）';
					$why = null !== self::read( 'start_at', $text ) ? '這一格只寫日期，不要寫幾點。' : $why;
				} else {
					$how = '2027-02-28T23:59 這樣（年-月-日T時:分，月、日、時、分都是兩位數）';
					$why = null !== self::read( 'duration_fixed_date', $text ) ? '沒有寫幾點。那一天要整天都算，開始寫 T00:00，結束寫 T23:59。' : $why;
				}
				return new \WP_Error( 'ys_mcp_yscart_bad_date', self::label( $fields, $name ) . "（{$name}）要寫成 {$how}，而且要是真的有的日期；這次給的是「{$text}」，{$why}這次沒有送出。" );
			}
		}
		foreach ( self::PAIRS as $from => [ $to, $then ] ) {
			if ( [] === array_intersect_key( $sent, [ $from => 1, $to => 1 ] ) ) {
				continue;
			}
			$time = array_map( static fn( string $name ): ?string => self::read( $name, array_key_exists( $name, $sent ) ? $sent[ $name ] : $now( $name ) ), [ $from, $to ] );
			if ( null !== $time[0] && null !== $time[1] && $time[1] < $time[0] ) {
				$say = static fn( string $name, string $at ): string => self::label( $fields, $name ) . "（{$name}，" . (string) preg_replace( '/:00$/D', '', $at ) . ( array_key_exists( $name, $sent ) ? '' : '，這次沒改' ) . '）';
				return new \WP_Error( 'ys_mcp_yscart_bad_date', $say( $to, $time[1] ) . '比' . $say( $from, $time[0] ) . "還早，{$then}；請改其中一個。這次沒有送出。" );
			}
		}
		return null;
	}

	/**
	 * 看得懂的日期 → Y-m-d H:i:s（只有日期的是 Y-m-d；可以直接比先後）；看不懂、沒有這一天回 null（純函式）。
	 *
	 * @param string $name  欄位名。
	 * @param mixed  $value 值。
	 */
	private static function read( string $name, $value ): ?string {
		$type = self::FIELDS[ $name ];
		if ( ! is_string( $value ) || 1 !== preg_match( self::SHAPES[ $type ], 'strict' === $type ? $value : trim( $value ), $at ) || ! checkdate( (int) $at[2], (int) $at[3], (int) $at[1] ) ) {
			return null;
		}
		if ( 'day' === $type ) {
			return "{$at[1]}-{$at[2]}-{$at[3]}";
		}
		$at += [ 6 => '00' ];
		return (int) $at[4] < 24 && (int) $at[5] < 60 && (int) $at[6] < 60 ? "{$at[1]}-{$at[2]}-{$at[3]} {$at[4]}:{$at[5]}:{$at[6]}" : null;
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
