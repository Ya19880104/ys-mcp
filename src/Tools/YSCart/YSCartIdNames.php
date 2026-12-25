<?php
/**
 * 編號 → 名稱（1.6.0）：商品、規格、分類、會員等級、品牌
 *
 * 核准單與錯誤說明用：YS CART 的欄位存的是編號，店家看不懂。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartIdNames {

	/** 種類 => [ 資料表（不含前綴）, 名稱欄 ]。 */
	private const TABLES = [
		'product'  => [ 'ys_ec_products', 'title' ],
		'variant'  => [ 'ys_ec_product_variants', 'label' ],
		'category' => [ 'ys_ec_categories', 'name' ],
		'tier'     => [ 'ys_ec_member_tiers', 'name' ],
		'brand'    => [ 'ys_ec_brands', 'name' ],
	];

	/**
	 * 有沒有這一種。
	 *
	 * @param string $type 種類。
	 */
	public static function has( string $type ): bool {
		return isset( self::TABLES[ $type ] );
	}

	/**
	 * 查名稱（唯讀）。
	 *
	 * @param string   $type product、variant、category、tier 或 brand。
	 * @param string[] $ids  編號。
	 * @return array<int|string, string>|null 編號 => 名稱（沒有的不在裡面）；查不到資料表回 null。
	 */
	public static function of( string $type, array $ids ): ?array {
		global $wpdb;
		$ids = array_values( array_filter( array_unique( $ids ), static fn( string $id ): bool => 1 === preg_match( '/^[1-9]\d*$/D', $id ) ) );
		if ( ! self::has( $type ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return null;
		}
		if ( [] === $ids ) {
			return [];
		}
		[ $table, $label ] = self::TABLES[ $type ];
		$rows              = $wpdb->get_results( $wpdb->prepare( "SELECT id, {$label} AS name FROM {$wpdb->prefix}{$table} WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return is_array( $rows ) && '' === (string) $wpdb->last_error ? array_column( $rows, 'name', 'id' ) : null;
	}

	/**
	 * YS CART 後台的商品選單現在列得到哪些（唯讀，跟後台同一個條件：上架與隱藏的，照名稱排序的前幾個）。
	 *
	 * @param int $limit 列幾個。
	 * @return array<int|string, string>|null 編號 => 名稱；查不到資料表回 null。
	 */
	public static function product_menu( int $limit ): ?array {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return null;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, title AS name FROM {$wpdb->prefix}ys_ec_products WHERE status IN (%s,%s) ORDER BY title ASC LIMIT %d", 'publish', 'hidden', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return is_array( $rows ) && '' === (string) $wpdb->last_error ? array_column( $rows, 'name', 'id' ) : null;
	}
}
