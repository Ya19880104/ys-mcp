<?php
/**
 * 優惠的一個值寫成店家看得懂的字（1.6.0）：$1,000、組合售價 $999、15%、2 倍、12 個月、杯子（#3）、2027-01-01 00:00、選項的名稱
 *
 * 是元還是 %、折多少還是賣多少、編號是商品還是分類，看 YSCartPromotionMap。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Admin\YSAdminUi;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionText {

	/** 選了好幾個的欄位。 */
	private const MANY = [ 'checkbox_group', 'select_multiple' ];

	/** 數字的寫法 => 前後要加的字；MONEY 的寫成金額。 */
	private const WORDS = [
		'money'      => '%s',
		'set_price'  => '組合售價 %s',
		'unit_price' => '售價 %s',
		'percent'    => '%s%%',
		'times'      => '%s 倍',
		'days'       => '%s 天',
		'months'     => '%s 個月',
		'years'      => '%s 年',
		'day'        => '%s 號',
		'plain'      => '%s',
	];
	private const MONEY = [ 'money', 'set_price', 'unit_price' ];

	/**
	 * WORDS 換成目前畫面的語言（1.8.0）。
	 *
	 * @return array<string, string>
	 */
	private static function words(): array {
		return [
			'set_price'  => /* translators: %s: 金額 */ __( '組合售價 %s', 'ys-mcp' ),
			'unit_price' => YSAdminUi::pick( /* translators: %s: 金額 */ __( '售價 %s|單獨一行', 'ys-mcp' ) ),
			'times'      => /* translators: %s: 幾倍 */ __( '%s 倍', 'ys-mcp' ),
			'days'       => /* translators: %s: 幾天 */ __( '%s 天', 'ys-mcp' ),
			'months'     => /* translators: %s: 幾個月 */ __( '%s 個月', 'ys-mcp' ),
			'years'      => /* translators: %s: 幾年 */ __( '%s 年', 'ys-mcp' ),
			'day'        => /* translators: %s: 每月幾號 */ __( '%s 號', 'ys-mcp' ),
		] + self::WORDS;
	}

	/**
	 * 一個值。空的回空字串。
	 *
	 * @param string               $kind  種類。
	 * @param string               $name  欄位名。
	 * @param array<string, mixed> $m     欄位說明（YSCartPromotionForm::parts()）。
	 * @param mixed                $value 值。
	 * @param callable             $now   function( 欄位名 ): 那一欄的值（金額是元還是 % 要看折扣方式）。
	 */
	public static function value( string $kind, string $name, array $m, $value, callable $now ): string {
		if ( 'checkbox' === ( $m['kind'] ?? '' ) ) {
			return self::is_on( $value ) ? __( '開', 'ys-mcp' ) : __( '關', 'ys-mcp' );
		}
		$how = YSCartPromotionMap::format( $kind, $name, $now );
		if ( YSCartIdNames::has( $how ) ) {
			$m['names'] = self::id_names( $how, $value, (array) ( $m['names'] ?? [] ) );
			return YSCartSettingsFields::text( $m, $value );
		}
		$text = YSCartSettingsFields::text( $m, $value );
		if ( '' !== $how && is_numeric( $text ) ) {
			return sprintf( self::words()[ $how ], in_array( $how, self::MONEY, true ) ? self::money( $text ) : self::number( $text ) );
		}
		return in_array( $m['input'] ?? '', [ 'date', 'datetime-local' ], true ) ? self::time( $text ) : $text;
	}

	/**
	 * 改了什麼。沒有變回空字串。
	 *
	 * @param string               $kind 種類。
	 * @param string               $name 欄位名。
	 * @param array<string, mixed> $m    欄位說明。
	 * @param mixed                $old  原來的值。
	 * @param mixed                $new  新的值。
	 * @param callable             $was  function( 欄位名 ): 原來的值。
	 * @param callable             $now  function( 欄位名 ): 改完的值。
	 */
	public static function change( string $kind, string $name, array $m, $old, $new, callable $was, callable $now ): string {
		if ( in_array( $m['kind'] ?? '', self::MANY, true ) ) {
			$both = [ array_map( [ YSCartForm::class, 'scalar' ], (array) $old ), array_map( [ YSCartForm::class, 'scalar' ], (array) $new ) ];
			if ( [] === array_diff( ...$both ) && [] === array_diff( $both[1], $both[0] ) ) {
				return '';
			}
			$how = YSCartPromotionMap::format( $kind, $name, $now );
			if ( YSCartIdNames::has( $how ) ) {
				$m['names'] = self::id_names( $how, array_merge( ...$both ), (array) ( $m['names'] ?? [] ) );
			}
			return YSCartSettingsCard::change( $m, $both[0], $both[1] );
		}
		$from = self::value( $kind, $name, $m, $old, $was );
		$to   = self::value( $kind, $name, $m, $new, $now );
		if ( $from !== $to ) {
			return YSCartSettingsCard::change( [ 'kind' => 'text' ], $from, $to );
		}
		// 寫出來一樣、值卻不同（兩個選項同名）：把代號也寫出來，不能當成沒有變。
		return 'checkbox' === ( $m['kind'] ?? '' ) || [] === (array) ( $m['names'] ?? [] ) || YSCartForm::same_value( $old, $new ) ? '' : self::with_code( $from, $old ) . ' → ' . self::with_code( $to, $new );
	}

	/**
	 * 選項名稱後面加代號。
	 *
	 * @param string $text  名稱。
	 * @param mixed  $value 代號。
	 */
	private static function with_code( string $text, $value ): string {
		return sprintf( /* translators: 1: 選項的名稱 2: 代號 */ __( '%1$s（%2$s）', 'ys-mcp' ), $text, YSCartForm::scalar( $value ) );
	}

	/**
	 * 開著嗎；同名的好幾個勾選框讀出來是陣列，有勾就是開。
	 *
	 * @param mixed $value 值。
	 */
	public static function is_on( $value ): bool {
		return is_array( $value ) ? [] !== $value : YSCartForm::truthy( $value );
	}

	/**
	 * 金額：$1,000、$99.50（跟 YS CART 後台的列表一樣，整數不寫小數）。
	 *
	 * @param mixed $value 數字。
	 */
	public static function money( $value ): string {
		$number = (float) $value;
		$cents  = round( $number, 2 );
		return abs( $number - $cents ) > 0.000001 ? '$' . self::number( $value ) : '$' . number_format( $cents, floor( $cents ) === $cents ? 0 : 2 );
	}

	/**
	 * 一般的寫法：去掉小數後面多的 0（15.00 → 15）；1e1、+5、007、.5 寫成 10、5、7、0.5。
	 *
	 * @param mixed $value 數字。
	 */
	public static function number( $value ): string {
		$text = trim( YSCartForm::scalar( $value ) );
		if ( is_numeric( $text ) && is_finite( (float) $text ) && 1 !== preg_match( '/^-?(0|[1-9]\d*)(\.\d+)?$/D', $text ) ) {
			$text = number_format( (float) $text, 6, '.', '' );
		}
		return 1 === preg_match( '/^-?\d+\.\d+$/D', $text ) ? rtrim( rtrim( $text, '0' ), '.' ) : $text;
	}

	/**
	 * 日期時間：2027-01-01T00:00:00 → 2027-01-01 00:00。
	 *
	 * @param string $text 文字。
	 */
	private static function time( string $text ): string {
		return (string) preg_replace( '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::00)?$/D', '$1 $2', $text );
	}

	/**
	 * 編號的名稱：杯子（#3）。表單上有選項名稱的直接用，沒有的查 YS CART 的資料表；查不到寫 #3（找不到這一筆）。
	 *
	 * @param string                $type  編號的種類（YSCartIdNames）。
	 * @param mixed                 $value 一個或好幾個編號。
	 * @param array<string, string> $known 表單上的選項名稱。
	 * @return array<string, string> 編號 => 名稱。
	 */
	private static function id_names( string $type, $value, array $known ): array {
		$ids   = array_map( [ YSCartForm::class, 'scalar' ], is_array( $value ) ? $value : [ $value ] );
		$out   = [];
		$known = array_filter( $known, static fn( $label ): bool => 1 !== preg_match( '/請選|^已選項目 #/u', (string) $label ) ); // 「-- 請選擇 --」不是名稱；「已選項目 #4（目前不在清單）」是後台沒列到的，去查名稱。
		$ask   = array_values( array_filter( array_diff( $ids, [ '', '0' ] ), static fn( string $id ): bool => ! isset( $known[ $id ] ) ) );
		$found = [] === $ask ? [] : YSCartIdNames::of( $type, $ask );
		foreach ( $ids as $id ) {
			if ( in_array( $id, [ '', '0' ], true ) ) {
				$out[ $id ] = (string) ( $known[ $id ] ?? '' );
				continue;
			}
			$label      = (string) ( $known[ $id ] ?? ( $found[ $id ] ?? '' ) );
			if ( '' !== $label ) {
				$out[ $id ] = self::with_code( $label, '#' . $id );
				continue;
			}
			$out[ $id ] = null === $found || isset( $found[ $id ] ) ? '#' . $id : sprintf( /* translators: %s: 編號 */ __( '#%s（找不到這一筆）', 'ys-mcp' ), $id );
		}
		return $out;
	}
}
