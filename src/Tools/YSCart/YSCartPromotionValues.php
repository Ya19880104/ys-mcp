<?php
/**
 * 優惠的值送出之前就看得出不行的（1.6.0）：不是數字的、日期看不懂的、限定期間沒有日期的、每月循環的日子不對的、少了一定要給的
 *
 * 只擋兩種：YS CART 會拒絕的（核准了也存不進去），與 YS CART 不說、直接存成別的數字的
 * （會員等級、買 X 送 Y、優先順序是直接轉型，「10,000」會變成 10）。YS CART 收的寫法不擋（例如 1e3、前面有空白）；
 * 大小照舊由 YS CART 決定，日期看 YSCartPromotionDates；每一格都對、湊在一起一定會被拒絕的看 YSCartPromotionRefused。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionValues {

	/** 一種數字 => 要給什麼。 */
	private const WANT = [
		'number' => ' 0 以上的數字，只寫數字（例如 1000 或 99.5），不要加逗號、%、$ 或其他文字',
		'cents'  => ' 0 以上的數字，最多兩位小數，只寫數字（例如 1000 或 99.5），不要加逗號、%、$ 或其他文字',
		'whole'  => ' 0 以上的整數，只寫數字（例如 3），不要加逗號、%、$ 或其他文字',
		'signed' => '整數，只寫數字（例如 3），不要加逗號、%、$ 或其他文字',
		'id'     => '編號，只寫數字（例如 3）',
	];

	/** 不能有小數的寫法（YSCartPromotionMap::format()）；其他的是金額、百分比、倍數。 */
	private const WHOLE = [ '', 'days', 'months', 'years', 'day' ];

	/** 可以給負數的（YS CART 存成負數，或當成不限）。 */
	private const SIGNED = '/^(priority|sort_order|max_per_order)$/D';

	/** 每月循環的日子。 */
	private const DAYS = [ 'schedule_day_from', 'schedule_day_to' ];

	/** 新的一列一定要給的那一格：沒有給，YS CART 存檔時會整列略過。 */
	private const ROWS = [
		'addon_items' => [ '[product_id]', '新增加價購商品要給是哪一個商品', '商品編號' ],
		'nth_tiers'   => [ '[nth]', '新增一階要給是第幾件', '1 以上的整數' ],
	];

	/**
	 * 有一項不行就回那一項；都可以回 null。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位（排程模式已經補好）。
	 * @param array<string, mixed>                $was     原來的值（建立時沒有）。
	 * @param array<string, array<string, mixed>> $fields  表單上的欄位說明。
	 * @param array<string, array<string, mixed>> $new     新增一列時的欄位說明。
	 */
	public static function error( string $kind, array $changes, array $was, array $fields, array $new ): ?\WP_Error {
		$now = YSCartPromotionUse::reader( $changes, $was, $fields, $new );
		foreach ( $changes as $name => $value ) {
			$name = (string) $name;
			$m    = $fields[ $name ] ?? YSCartSettingsFields::find( $new, $name );
			$type = null === $m || in_array( $name, self::DAYS, true ) ? '' : self::type( $kind, $name, $m, $now );
			$text = is_array( $value ) ? '' : YSCartForm::scalar( $value ); // 空白等於清空，YS CART 收。
			if ( '' !== $type && '' !== trim( $text ) && ! self::fits( $type, $kind, $text, 'trigger_qty' === $name ) ) {
				$what = 'id' !== $type ? '' : ( 'variant' === YSCartPromotionMap::format( $kind, $name, $now ) ? '規格' : '商品' );
				return self::bad_number( $name, $m['label'], $what . self::WANT[ $type ], $text );
			}
		}
		$old = YSCartPromotionUse::reader( [], $was, $fields, $new );
		return YSCartPromotionDates::error( $changes, $now, $old, $fields ) ?? YSCartPromotionSchedule::undated( $changes, $now, $fields ) ?? self::days( $kind, $changes, $now, $fields ) ?? self::required( $kind, $changes, $now, $fields )
			?? YSCartPromotionRefused::error( $kind, $changes, $old, $now, $fields, [] === $was );
	}

	/**
	 * 印核准單之前，數字欄位的 1e1、+5、007 換成一般的寫法（10、5、7）；送出去的還是原來給的。
	 *
	 * @param string               $kind    種類。
	 * @param array<string, mixed> $changes 要送出的欄位。
	 * @param array<string, mixed> $was     原來的值（建立時沒有）。
	 * @param array<string, mixed> $memo    { fields, new }。
	 * @return array<string, mixed>
	 */
	public static function plain( string $kind, array $changes, array $was, array $memo ): array {
		$now = YSCartPromotionUse::reader( $changes, $was, $memo['fields'], $memo['new'] );
		foreach ( $changes as $name => $value ) {
			$m = $memo['fields'][ $name ] ?? YSCartSettingsFields::find( $memo['new'], (string) $name );
			if ( null !== $m && ! is_array( $value ) && is_numeric( YSCartForm::scalar( $value ) ) && '' !== self::type( $kind, (string) $name, $m, $now ) ) {
				$changes[ $name ] = YSCartPromotionText::number( $value );
			}
		}
		return $changes;
	}

	/**
	 * 這一欄要哪一種數字；不是數字欄位回空字串。
	 *
	 * @param string               $kind 種類。
	 * @param string               $name 欄位名。
	 * @param array<string, mixed> $m    欄位說明。
	 * @param callable             $now  改完的值。
	 */
	private static function type( string $kind, string $name, array $m, callable $now ): string {
		$how = YSCartPromotionMap::format( $kind, $name, $now );
		if ( in_array( $how, [ 'product', 'variant' ], true ) ) {
			return in_array( $m['kind'], [ 'number', 'hidden', 'text' ], true ) ? 'id' : '';
		}
		if ( 'number' !== $m['kind'] ) {
			return '';
		}
		if ( 'member_tier' === $kind && 'upgrade_amount' === $name && 0 === YSCartPromotionRefused::decimals() ) {
			return 'whole'; // 只有這一欄照網站的幣別存：不收小數的幣別，1999.5 會存成 1999。
		}
		if ( ! in_array( $how, self::WHOLE, true ) ) {
			return in_array( $kind, [ 'credit_campaign', 'credit_rule', 'addon_campaign' ], true ) ? 'cents' : 'number';
		}
		return 1 === preg_match( self::SIGNED, $name ) && ! in_array( $kind, [ 'credit_campaign', 'credit_rule' ], true ) ? 'signed' : 'whole';
	}

	/**
	 * 是這種數字嗎（純函式）。
	 *
	 * @param string $type self::type()。
	 * @param string $kind 種類。
	 * @param string $text 給的值。
	 * @param bool   $only 只能是 0～9（加價購的觸發數量；購物金的件數、天數也是）。
	 */
	private static function fits( string $type, string $kind, string $text, bool $only = false ): bool {
		$credit = in_array( $kind, [ 'credit_campaign', 'credit_rule' ], true );
		if ( 'cents' === $type ) {
			return 1 === preg_match( $credit ? '/^\s*\d+(\.\d{1,2})?\s*$/D' : '/^\s*(\d+(\.\d{1,2})?|\.\d{1,2})\s*$/D', $text );
		}
		if ( ! is_numeric( $text ) || ! is_finite( (float) $text ) || ( ( $credit || $only ) && ! ctype_digit( trim( $text ) ) ) ) {
			return false;
		}
		return ( 'signed' === $type || (float) $text >= 0 ) && ( 'number' === $type || floor( (float) $text ) === (float) $text );
	}

	/**
	 * 每月循環的日子：兩個都要是 1～31，不然 YS CART 整個不存循環。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	private static function days( string $kind, array $changes, callable $now, array $fields ): ?\WP_Error {
		if ( 'discount' !== $kind || 'recurring' !== YSCartForm::scalar( $now( YSCartPromotionSchedule::MODE ) ?? '' ) || [] === array_intersect_key( $changes, array_flip( array_merge( self::DAYS, [ YSCartPromotionSchedule::MODE ] ) ) ) ) {
			return null;
		}
		foreach ( self::DAYS as $name ) {
			$text = YSCartForm::scalar( array_key_exists( $name, $changes ) ? $changes[ $name ] : $now( $name ) );
			if ( isset( $fields[ $name ] ) && ( ! self::fits( 'whole', $kind, $text ) || (int) (float) $text < 1 || (int) (float) $text > 31 ) ) {
				return self::bad_number( $name, $fields[ $name ]['label'], ' 1～31 的整數', $text, '每月循環的日子不對時，YS CART 不會存成每月循環，活動會變成一直有效。' );
			}
		}
		return null;
	}

	/**
	 * 少了一定要給的：輸碼領取的領取碼（有的版本會拒絕，有的拿優惠券代碼當領取碼，一律請 AI 給）；新增的一列是哪一個商品、第幾件。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param callable                            $now     改完的值。
	 * @param array<string, array<string, mixed>> $fields  欄位說明。
	 */
	private static function required( string $kind, array $changes, callable $now, array $fields ): ?\WP_Error {
		if ( 'coupon' === $kind && [] !== array_intersect_key( $changes, [ 'claim_method' => 1, 'claim_code' => 1 ] ) && 'code' === YSCartForm::scalar( $now( 'claim_method' ) ?? '' ) ) {
			$code = YSCartForm::scalar( array_key_exists( 'claim_code', $changes ) ? $changes['claim_code'] : $now( 'claim_code' ) );
			return '' !== trim( $code ) ? null : self::missing( '「領取方式」是「輸碼領取」時要給「領取碼」（claim_code），顧客要輸入它才領得到；可以跟優惠券代碼一樣。' );
		}
		foreach ( array_keys( $changes ) as $name ) {
			$name = (string) $name;
			$need = 1 === preg_match( YSCartPromotionMap::CELL, $name, $hit ) ? ( self::ROWS[ $hit[1] ] ?? null ) : null;
			if ( null === $need || isset( $fields[ $name ] ) ) {
				continue;
			}
			$cell = "{$hit[1]}[{$hit[2]}]{$need[0]}";
			if ( (int) YSCartForm::scalar( $changes[ $cell ] ?? '' ) < 1 ) {
				return self::missing( "{$need[1]}（{$cell}，{$need[2]}）；沒有給的話 YS CART 會整列略過。" );
			}
		}
		return null;
	}

	/**
	 * 數字不對的錯誤（純函式）。
	 *
	 * @param string $name  欄位名。
	 * @param string $label 欄位名稱。
	 * @param string $want  要給什麼。
	 * @param string $text  給的值。
	 * @param string $why   另外要說的。
	 */
	public static function bad_number( string $name, string $label, string $want, string $text, string $why = '' ): \WP_Error {
		return new \WP_Error( 'ys_mcp_yscart_bad_number', "「{$label}」（{$name}）要給{$want}；這次給的是" . ( '' === trim( $text ) ? '空白' : '「' . mb_substr( $text, 0, 40 ) . '」' ) . "。{$why}這次沒有送出。" );
	}

	/**
	 * 少了什麼的錯誤（純函式）。
	 *
	 * @param string $text 少了什麼、要給什麼。
	 */
	private static function missing( string $text ): \WP_Error {
		return new \WP_Error( 'ys_mcp_yscart_missing_value', $text . '這次沒有送出。' );
	}
}
