<?php
/**
 * 商品匯入：整個檔案跟站上比對完之後，先告訴使用者的事（dry_run 與核准單）。
 *
 * - woocommerce、webtoffee：有幾列特價是 0，會以 0 元販售（照檔案匯入，只提醒）。
 * - custom：幾個新商品會建成可變商品；幾列會打開管理庫存、幾個多規格商品的商品層庫存沒有寫；幾列的庫存設定存不進去。
 * 略過、對不到、不更新的欄不算。每一列的結果由規劃寫，這裡只算有幾列。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Tools\WooCommerce\YSWooHelper;

defined( 'ABSPATH' ) || exit;

final class YSWooImportFileNotes {

	/**
	 * 要說的事。
	 *
	 * @param array<int, array<string, mixed>> $items YSWooImportCsv::load() 的 items。
	 * @param string[]                         $fp    YSWooImportPlanner::match_only() 的 fp（c＝新增、u＝更新，跟 items 同順序）。
	 * @param array<string, mixed>             $opts  YSWooImportPlanner::options()。
	 * @return string[]
	 */
	public static function all( array $items, array $fp, array $opts ): array {
		$custom = 'custom' === ( $opts['format'] ?? '' );
		$zero   = 0;
		$made   = 0;
		$auto   = 0;
		$above  = 0;
		$lost   = [
			'c' => 0,
			'u' => 0,
		];
		foreach ( $items as $i => $it ) {
			$action = substr( (string) ( $fp[ $i ] ?? '' ), 0, 1 );
			if ( '' !== (string) $it['error'] || ! isset( $lost[ $action ] ) ) {
				continue;
			}
			$groups = 'c' === $action ? null : $opts['update_fields'];
			$kids   = array_values( (array) ( $it['row']['variations'] ?? [] ) );
			$made  += (int) ( $custom && 'c' === $action && [] !== $kids && ! isset( $it['row']['type'] ) );
			foreach ( array_merge( [ $it['row'] ], $kids ) as $n => $row ) {
				if ( ! $custom && self::applies( 'price', $groups, $n > 0 ) && 'zero' === YSWooImportStoreSheet::no_sale( $row ) ) {
					// 原價也是 0 的不是便宜賣；沒有原價的，更新時照站上的原價，新增時會報錯。
					$price = YSWooHelper::decimal( $row['regular_price'] ?? null );
					$zero += (int) ( null === $price ? 'u' === $action : YSWooHelper::money_cmp( $price, '0' ) > 0 );
				}
				if ( ! $custom || ! self::applies( 'inventory', $groups, $n > 0 ) ) {
					continue;
				}
				$on = $row['manage_stock'] ?? null;
				if ( YSWooImportStoreSheet::AUTO_STOCK === $on ) {
					$on     = $n > 0 || ! self::is_variable( $it['row'], (string) $fp[ $i ] );
					$auto  += (int) $on;
					$above += (int) ( ! $on && 0 !== $row['stock_quantity'] );
				}
				if ( true !== $on && [] !== YSWooImportStoreSheet::wants_stock( $row ) ) {
					++$lost[ $action ];
				}
			}
		}
		return array_column(
			array_filter(
				[
					[ $zero, sprintf( /* translators: %s: 數量 */ __( '有 %s 列特價是 0，匯入後會以 0 元販售。不是要賣 0 元的話，先把那幾格特價清空。', 'ys-mcp' ), $zero ) ],
					[ $made, sprintf( /* translators: %s: 數量 */ __( '有 %s 個新商品沒有寫類型、底下有規格，會建成可變商品。', 'ys-mcp' ), $made ) ],
					[ $auto, sprintf( /* translators: %s: 數量 */ __( '有 %s 列填了庫存數量，會一起打開管理庫存（檔案沒有「管理庫存」的欄），空白的不動。', 'ys-mcp' ), $auto ) ],
					[ $above, sprintf( /* translators: %s: 數量 */ __( '有 %s 個多規格商品的商品層庫存沒有寫：庫存算在各規格上；要管商品層的庫存，表格要有「管理庫存」的欄（對應 manage_stock）。', 'ys-mcp' ), $above ) ],
					[ $lost['c'], sprintf( /* translators: %s: 數量 */ __( '有 %s 列填了低庫存門檻或允許缺貨下單，但沒有庫存數量：這兩欄不會存進去，要先有庫存數量。', 'ys-mcp' ), $lost['c'] ) ],
					[ $lost['u'], sprintf( /* translators: %s: 數量 */ __( '有 %s 列要更新的填了低庫存門檻或允許缺貨下單，但沒有庫存數量：站上有在管理庫存的才存得進去，其他的不會存（每一列的結果會寫）。', 'ys-mcp' ), $lost['u'] ) ],
				],
				static fn( array $say ): bool => $say[0] > 0
			),
			1
		);
	}

	/**
	 * 這個商品匯入後是不是可變商品：更新看站上的類型，新增看檔案（跟規劃一樣）。
	 *
	 * @param array<string, mixed> $row 商品那一列。
	 * @param string               $fp  比對指紋（u<商品 id>@…＝更新）。
	 */
	private static function is_variable( array $row, string $fp ): bool {
		if ( 'u' === $fp[0] ) {
			return 'variable' === \WC_Product_Factory::get_product_type( (int) substr( $fp, 1 ) );
		}
		return isset( $row['type'] ) ? 'variable' === $row['type'] : ! empty( $row['variations'] );
	}

	/**
	 * 這次會不會寫這一群欄位。
	 *
	 * @param string        $group     欄位群。
	 * @param string[]|null $groups    update_fields（null＝全部）。
	 * @param bool          $variation 是變體（variations＝變體的全部欄位）。
	 */
	private static function applies( string $group, ?array $groups, bool $variation ): bool {
		return null === $groups || in_array( $group, $groups, true ) || ( $variation && in_array( 'variations', $groups, true ) );
	}
}
