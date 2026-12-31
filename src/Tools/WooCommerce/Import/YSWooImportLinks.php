<?php
/**
 * 商品匯入：關聯商品（upsell_skus、cross_sell_skus、grouped_skus）。
 *
 * 每個參照是 SKU 或「id:商品ID」。這一批（或同一個檔案）裡才要建立的 SKU 先記著，等那幾列寫完再補上；
 * 站上與這一批都找不到的略過並警告。組合商品的子商品不能是變體。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

defined( 'ABSPATH' ) || exit;

final class YSWooImportLinks {

	public const MAX_REFS = 100;

	/** 列的鍵 => 商品屬性。 */
	public const FIELDS = [
		'upsell_skus'     => 'upsell_ids',
		'cross_sell_skus' => 'cross_sell_ids',
		'grouped_skus'    => 'children',
	];

	/**
	 * 找一個參照（唯讀）。
	 *
	 * @param string $ref SKU 或 id:N。
	 * @return int 商品 id；找不到 0。
	 */
	public static function resolve( string $ref ): int {
		$ref = trim( $ref );
		if ( preg_match( '/^id:(\d+)$/i', $ref, $m ) ) {
			$id   = (int) $m[1];
			$post = get_post( $id );
			return $post instanceof \WP_Post && in_array( $post->post_type, [ 'product', 'product_variation' ], true ) && 'trash' !== $post->post_status ? $id : 0;
		}
		return '' === $ref ? 0 : (int) wc_get_product_id_by_sku( $ref );
	}

	/**
	 * 規劃一個欄位。
	 *
	 * @param mixed                $refs       參照清單。
	 * @param string               $field      欄位。
	 * @param array<string, bool>  $batch_skus 這一批會寫的 SKU。
	 * @param string[]             $errors     （傳址）。
	 * @param string[]             $warnings   （傳址）。
	 * @return array{ids: int[], deferred: string[]}
	 */
	public static function plan( $refs, string $field, array $batch_skus, array &$errors, array &$warnings ): array {
		$out = [
			'ids'      => [],
			'deferred' => [],
		];
		if ( ! is_array( $refs ) || count( $refs ) > self::MAX_REFS ) {
			$errors[] = sprintf( /* translators: 1: 欄位 2: 上限 */ __( '%1$s 要是 SKU（或 id:商品ID）的陣列，最多 %2$s 個。', 'ys-mcp' ), $field, self::MAX_REFS );
			return $out;
		}
		$missing = [];
		foreach ( $refs as $ref ) {
			$ref = is_scalar( $ref ) ? trim( (string) $ref ) : '';
			if ( '' === $ref ) {
				continue;
			}
			$id = self::resolve( $ref );
			if ( $id > 0 ) {
				if ( 'grouped_skus' === $field && 'product_variation' === get_post_type( $id ) ) {
					$errors[] = sprintf( /* translators: %s: 內容 */ __( 'grouped_skus：%s 是變體，組合商品的子商品要是商品本身。', 'ys-mcp' ), $ref );
					continue;
				}
				$out['ids'][] = $id;
				continue;
			}
			if ( isset( $batch_skus[ $ref ] ) ) {
				$out['deferred'][] = $ref;
				continue;
			}
			$missing[] = $ref;
		}
		if ( [] !== $missing ) {
			$warnings[] = sprintf( /* translators: 1: 欄位 2: 清單 3: 數量 */ __( '%1$s：找不到 %2$s%3$s，略過。', 'ys-mcp' ), $field, implode( __( '、', 'ys-mcp' ), array_slice( $missing, 0, 10 ) ), count( $missing ) > 10 ? '…' : '' );
		}
		$out['ids']      = array_values( array_unique( $out['ids'] ) );
		$out['deferred'] = array_values( array_unique( $out['deferred'] ) );
		return $out;
	}

	/**
	 * 補上延後的參照（這一批寫完之後）。
	 *
	 * @param int                                     $product_id 商品。
	 * @param array<string, array{ids: int[], deferred: string[]}> $links  欄位 => plan()。
	 * @return string[] 還是找不到的（警告用）。
	 */
	public static function apply_deferred( int $product_id, array $links ): array {
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return [];
		}
		$missing = [];
		$changed = false;
		foreach ( $links as $field => $plan ) {
			if ( [] === ( $plan['deferred'] ?? [] ) || ! isset( self::FIELDS[ $field ] ) ) {
				continue;
			}
			$ids = (array) ( $plan['ids'] ?? [] );
			foreach ( $plan['deferred'] as $ref ) {
				$id = self::resolve( (string) $ref );
				if ( $id > 0 && $id !== $product_id ) {
					$ids[] = $id;
				} else {
					$missing[] = (string) $ref;
				}
			}
			$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
			if ( 'children' === self::FIELDS[ $field ] ) {
				if ( $product->is_type( 'grouped' ) ) {
					$product->set_children( $ids );
					$changed = true;
				}
			} elseif ( 'upsell_ids' === self::FIELDS[ $field ] ) {
				$product->set_upsell_ids( $ids );
				$changed = true;
			} else {
				$product->set_cross_sell_ids( $ids );
				$changed = true;
			}
		}
		if ( $changed ) {
			$product->save();
		}
		return $missing;
	}
}
