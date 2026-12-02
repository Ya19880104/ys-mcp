<?php
/**
 * 輸入的標準化 JSON 與雜湊（核准單用）
 *
 * 物件的鍵依字典序排序、清單保持原順序，再編成 JSON 算 sha256。
 * AI 重送時鍵順序不同也會得到同一個雜湊；任何值不同就不同。
 * 「清單」只指鍵剛好是 0..n-1 且照順序的陣列；其他陣列（含 {"1":"a","0":"b"} 這種排序後才變連續的）一律當物件，
 * 排序鍵後編成 JSON 物件，不會和清單 ["b","a"] 算出同一個雜湊。
 * 超過 MAX_DEPTH 層一律拋 LengthException：不能把太深的部分換成 null（不同輸入會算出同一個雜湊），
 * 呼叫端（tools/call）先用 depth_ok() 擋掉，不開核准單。
 *
 * @package YangSheep\MCP\Security
 */

namespace YangSheep\MCP\Security;

defined( 'ABSPATH' ) || exit;

final class YSCanonicalJson {

	/** 最多幾層（根算第 0 層）。 */
	public const MAX_DEPTH = 64;

	/**
	 * 值的巢狀深度是否在上限內（物件與陣列都算一層）。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 目前深度。
	 */
	public static function depth_ok( $value, int $depth = 0 ): bool {
		if ( ! is_array( $value ) && ! is_object( $value ) ) {
			return true;
		}
		if ( $depth > self::MAX_DEPTH ) {
			return false;
		}
		foreach ( (array) ( is_object( $value ) ? get_object_vars( $value ) : $value ) as $item ) {
			if ( ! self::depth_ok( $item, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 標準化後的 JSON。
	 *
	 * @param mixed $value 值（通常是工具輸入）。
	 * @throws \LengthException 超過 MAX_DEPTH 層。
	 */
	public static function encode( $value ): string {
		return (string) wp_json_encode(
			self::normalize( $value ),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
		);
	}

	/**
	 * 標準化後的 sha256。
	 *
	 * @param mixed $value 值。
	 * @throws \LengthException 超過 MAX_DEPTH 層。
	 */
	public static function hash( $value ): string {
		return hash( 'sha256', self::encode( $value ) );
	}

	/**
	 * 遞迴排序物件的鍵。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 深度。
	 * @return mixed
	 * @throws \LengthException 超過 MAX_DEPTH 層。
	 */
	private static function normalize( $value, int $depth = 0 ) {
		if ( $depth > self::MAX_DEPTH && ( is_array( $value ) || is_object( $value ) ) ) {
			throw new \LengthException( '輸入超過 ' . self::MAX_DEPTH . ' 層，無法計算核准用的雜湊。' );
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
			if ( [] === $value ) {
				return new \stdClass();
			}
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( self::is_list( $value ) ) {
			return array_map( static fn( $item ) => self::normalize( $item, $depth + 1 ), $value );
		}
		ksort( $value, SORT_STRING );
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::normalize( $item, $depth + 1 );
		}
		// 一律編成 JSON 物件：排序後剛好變成 0..n-1 的陣列（例 {"1":"a","0":"b"}）若照陣列編，會變成清單 ["b","a"]，
		// 和真正的清單撞雜湊；工具照輸入順序處理時兩者行為不同，核准單不能混用。
		return (object) $value;
	}

	/**
	 * 是不是 0..n-1 的清單（PHP 8.0 沒有 array_is_list）。
	 *
	 * @param array<mixed> $value 陣列。
	 */
	public static function is_list( array $value ): bool {
		$i = 0;
		foreach ( $value as $key => $unused ) {
			if ( $key !== $i ) {
				return false;
			}
			++$i;
		}
		return true;
	}
}
