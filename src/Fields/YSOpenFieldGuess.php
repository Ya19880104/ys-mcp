<?php
/**
 * 欄位層：看現有的值猜型別（1.6.0），給管理員在後台當預設；管理員可以改。
 *
 * 只回有把握的：是／否的另一個存法、日月哪個在前看不出來時，format 留空，由管理員選。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

defined( 'ABSPATH' ) || exit;

final class YSOpenFieldGuess {

	/** 單選：最多幾種值、每種最多幾個字、平均至少重複幾次、至少要有幾件有值。 */
	private const SELECT_MAX = 8;
	private const SELECT_LEN = 30;
	private const SELECT_REPEAT = 3;
	private const SELECT_MIN = 10;

	/** 文字超過這麼長就猜多行。 */
	private const LONG_TEXT = 200;

	/**
	 * 猜。
	 *
	 * @param array<int|string, int> $values 不同的值 => 出現幾次（空字串＝存了但沒有內容）。
	 * @return array{type: string, format: string, options: array<string, string>}
	 */
	public static function guess( array $values ): array {
		$all   = array_map( 'strval', array_keys( $values ) );
		$full  = array_values( array_filter( $all, 'strlen' ) );
		$blank = count( $all ) > count( $full );
		if ( [] === $full ) {
			return self::result( 'text' );
		}
		$boolean = self::boolean( $full, $blank );
		if ( null !== $boolean ) {
			return self::result( 'boolean', $boolean );
		}
		$dates = array_filter( array_keys( YSOpenFieldValue::DATES ), static fn( string $format ): bool => ! in_array( '', array_map( static fn( string $v ): string => YSOpenFieldValue::to_iso( $v, $format ), $full ), true ) );
		if ( [] !== $dates ) {
			return self::result( 'date', 1 === count( $dates ) ? (string) reset( $dates ) : '' );
		}
		if ( self::every( $full, static fn( string $v ): bool => ! is_string( YSOpenFieldValue::to_ai( [ 'type' => 'number' ], $v ) ) || 1 === preg_match( '/^-?(?:0|[1-9]\d{0,14})\.\d+$/D', $v ) ) ) {
			return self::result( 'number' );
		}
		if ( self::every( $full, static fn( string $v ): bool => 1 === preg_match( '#^https?://\S+$#iD', $v ) ) ) {
			return self::result( 'url' );
		}
		if ( ! self::every( $full, static fn( string $v ): bool => 1 !== preg_match( '#<(?:p|br|div|ul|ol|li|h[1-6]|a|strong|b|em|table|img|span)\b[^>]*>#i', $v ) ) ) {
			return self::result( 'wysiwyg' );
		}
		if ( ! self::every( $full, static fn( string $v ): bool => false === strpos( $v, "\n" ) && mb_strlen( $v ) <= self::LONG_TEXT ) ) {
			return self::result( 'textarea' );
		}
		$total = array_sum( $values ) - ( $values[''] ?? 0 );
		if ( $total >= self::SELECT_MIN && count( $full ) > 1 && count( $full ) <= self::SELECT_MAX && count( $full ) * self::SELECT_REPEAT <= $total && self::every( $full, static fn( string $v ): bool => mb_strlen( $v ) <= self::SELECT_LEN ) ) {
			$options = array_combine( $full, $full );
			// 選項在後台是一行「值|名稱」：值裡有 |、前後有空白的，存一次就走樣，不猜單選。
			if ( YSOpenFieldRules::parse_options( YSOpenFieldRules::options_text( $options ) ) === $options ) {
				return self::result( 'select', '', $options );
			}
		}
		return self::result( 'text' );
	}

	/**
	 * 是／否：回存法；看得出是是／否、但看不出另一邊怎麼存時回空字串；不是是／否回 null。
	 *
	 * @param string[] $full  有內容的值。
	 * @param bool     $blank 有沒有空白的。
	 */
	private static function boolean( array $full, bool $blank ): ?string {
		foreach ( array_keys( YSOpenFieldValue::BOOLEANS ) as $format ) {
			[ $yes, $no ] = explode( '|', $format );
			if ( '' === $no ? ( $blank && [ $yes ] === $full ) : ( 2 === count( $full ) && [] === array_diff( $full, [ $yes, $no ] ) ) ) {
				return $format;
			}
		}
		// 只看到其中一種值：yes、no、on、off、true、false、1 像是是／否；0 比較像數字。
		return 1 === count( $full ) && in_array( $full[0], [ 'yes', 'no', 'on', 'off', 'true', 'false', '1' ], true ) ? '' : null;
	}

	/**
	 * 每一個值都符合。
	 *
	 * @param string[] $values 值。
	 */
	private static function every( array $values, callable $test ): bool {
		foreach ( $values as $value ) {
			if ( ! $test( $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 結果。
	 *
	 * @param array<int|string, string> $options 單選的選項。
	 * @return array{type: string, format: string, options: array<string, string>}
	 */
	private static function result( string $type, string $format = '', array $options = [] ): array {
		return [
			'type'    => $type,
			'format'  => $format,
			'options' => $options,
		];
	}
}
