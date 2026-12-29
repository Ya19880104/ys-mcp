<?php
/**
 * 商品匯入：跟「好用版擴充（WooMP）」的前台規格介面相容（1.7.0，GitHub #5）。
 *
 * WooMP 把每個規格屬性的前台樣式（標籤、單選、下拉）存在父商品的 meta：attribute_<屬性代稱>_type，只有送出後台的
 * 商品表單才會寫；前台讀不到就維持下拉選單，不看它自己的「預設為標籤式」設定。匯入不經過後台表單，所以由這裡補。
 *
 * - 只有 WooMP 啟用、前台規格介面打開，而且「可變商品規格預設為標籤式」打開時才補 tag，等於在後台打開商品直接存檔。
 *   預設不是標籤式時，沒有這筆 meta 本來就是下拉選單，不用補。
 * - 只補還沒有設定的；店家選過的樣式不動。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

defined( 'ABSPATH' ) || exit;

final class YSWooImportWoomp {

	/** WooMP 的設定（後兩段中間是全形底線，照 WooMP 的寫法）。 */
	private const OPT_ADMIN_UI = 'wc_woomp_setting_product_variations_ui';
	private const OPT_FRONT_UI = 'wc_woomp_setting_product_variations_frontend_ui';
	private const OPT_DEFAULT  = 'wc_woomp_setting_product_variations_frontend_ui＿default';

	/**
	 * 要不要補：WooMP 啟用、前台規格介面打開、預設為標籤式。判斷跟 WooMP 一樣。
	 */
	public static function wants_tag(): bool {
		return class_exists( '\WooMP_Product', false )
			&& 'no' !== get_option( self::OPT_ADMIN_UI, 1 )
			&& 'yes' === get_option( self::OPT_FRONT_UI, 1 )
			&& wc_string_to_bool( get_option( self::OPT_DEFAULT ) );
	}

	/**
	 * 屬性樣式的 meta 鍵（跟 WooMP 一樣：sanitize_title 後轉小寫；WordPress 會把長名稱截到 200 字元，放得進 meta_key）。
	 *
	 * @param string $name 屬性名稱（全域屬性是 pa_ 開頭的分類法）。
	 */
	public static function meta_key( string $name ): string {
		return 'attribute_' . strtolower( sanitize_title( $name ) ) . '_type';
	}

	/**
	 * 可變商品裡用在變體、還沒有樣式的屬性補成標籤式（存檔前呼叫，跟商品一起存、失敗時一起退回）。
	 *
	 * @param \WC_Product                          $product    商品。
	 * @param array<string, \WC_Product_Attribute> $attributes 這次要存的屬性。
	 */
	public static function fill( \WC_Product $product, array $attributes ): void {
		if ( ! $product->is_type( 'variable' ) || ! self::wants_tag() ) {
			return;
		}
		foreach ( $attributes as $attribute ) {
			if ( ! $attribute->get_variation() ) {
				continue;
			}
			$key = self::meta_key( $attribute->get_name() );
			if ( empty( $product->get_meta( $key, true, 'edit' ) ) ) {
				$product->update_meta_data( $key, 'tag' );
			}
		}
	}
}
