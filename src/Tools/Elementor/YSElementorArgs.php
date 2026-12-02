<?php
/**
 * elementor 工具包：輸入參數與分頁的小工具（不依賴 WooCommerce 包）
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

defined( 'ABSPATH' ) || exit;

final class YSElementorArgs {

	/**
	 * 取字串參數（去頭尾空白）。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param string $default 預設值。
	 */
	public static function str( $input, string $key, string $default = '' ): string {
		return is_array( $input ) && isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : $default;
	}

	/**
	 * 取布林參數。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param bool   $default 預設值。
	 */
	public static function bool( $input, string $key, bool $default = false ): bool {
		if ( ! is_array( $input ) || ! array_key_exists( $key, $input ) ) {
			return $default;
		}
		return true === $input[ $key ] || 1 === $input[ $key ] || '1' === $input[ $key ] || 'true' === $input[ $key ];
	}

	/**
	 * 分頁參數（每頁 1～100，預設 20）。
	 *
	 * @param mixed $input 輸入。
	 * @return array{0: int, 1: int}
	 */
	public static function paging( $input ): array {
		$page     = is_array( $input ) && isset( $input['page'] ) && is_numeric( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
		$per_page = is_array( $input ) && isset( $input['per_page'] ) && is_numeric( $input['per_page'] ) ? (int) $input['per_page'] : 20;
		return [ $page, min( 100, max( 1, $per_page ) ) ];
	}

	/**
	 * 分頁輸出。
	 *
	 * @param array<int, mixed> $items    這頁的資料。
	 * @param int               $total    總數。
	 * @param int               $page     頁碼。
	 * @param int               $per_page 每頁筆數。
	 * @return array<string, mixed>
	 */
	public static function page_out( array $items, int $total, int $page, int $per_page ): array {
		return [
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $page * $per_page < $total,
		];
	}
}
