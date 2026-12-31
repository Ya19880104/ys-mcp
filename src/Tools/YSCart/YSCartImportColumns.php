<?php
/**
 * YS CART 檔案匯入：認得哪些欄，每一欄是什麼內容。
 *
 * 兩種檔案都先換成同一組欄位名（PRODUCT、VARIANT），之後比對、檢查、寫入都只看這組名稱：
 * - yscart：後台「匯出」的商品檔，表頭是中文（EXPORT）。3.0.6 起多兩欄「匯出時的庫存」，3.0.5.1 沒有。
 * - custom：店家自己的表格，欄名對到哪一個欄位由 mapping 指定（target()）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Admin\YSAdminUi;

defined( 'ABSPATH' ) || exit;

final class YSCartImportColumns {

	/** 商品的欄位 => [ 內容的種類（YSCartImportValue）, 顯示名稱, empty_cells=clear 時空白可不可以清掉, 最多幾個字（和 yscart-products-import 相同） ]。 */
	public const PRODUCT = [
		'title'               => [ 'code', '名稱', false, 255 ],
		'slug'                => [ 'slug', '網址代稱', false, 200 ],
		'sku'                 => [ 'code', '貨號', false, 100 ],
		'type'                => [ 'type', '類型', false ],
		'status'              => [ 'status', '狀態', false ],
		'price'               => [ 'price', '售價', false ],
		'sale_price'          => [ 'price', '特價', true ],
		'sale_price_from'     => [ 'date', '特價開始', true ],
		'sale_price_to'       => [ 'date', '特價結束', true ],
		'stock_qty'           => [ 'int', '庫存', false ],
		'weight'              => [ 'number', '重量', true ],
		'length'              => [ 'number', '長度', true ],
		'width'               => [ 'number', '寬度', true ],
		'height'              => [ 'number', '高度', true ],
		'short_description'   => [ 'short', '簡短描述', true, YSCartWriteTools::MAX_SHORT_DESCRIPTION ],
		'description'         => [ 'text', '描述', true, YSCartWriteTools::MAX_DESCRIPTION ],
		'category_ids'        => [ 'categories', '分類', true ],
		'image'               => [ 'image', '主圖', true ],
		'gallery'             => [ 'images', '圖庫', true ],
		'seo_title'           => [ 'text', 'SEO 標題', true, 255 ],
		'seo_description'     => [ 'text', 'SEO 描述', true, 500 ],
		'og_title'            => [ 'text', '分享標題', true, 255 ],
		'og_description'      => [ 'text', '分享描述', true, 500 ],
		'og_image_url'        => [ 'text', '分享圖片', true, 500 ],
		'robots_directives'   => [ 'words', '搜尋引擎指令', true ],
		'is_featured'         => [ 'flag', '精選', false ],
		'sort_order'          => [ 'int', '排序', false ],
		'low_stock_threshold' => [ 'int', '低庫存門檻', true ],
		'is_virtual'          => [ 'flag', '虛擬商品', false ],
		'no_coupon'           => [ 'flag', '不能用優惠券', false ],
		'no_discount'         => [ 'flag', '不參加折扣', false ],
		'no_credit'           => [ 'flag', '不能用購物金', false ],
	];

	/** 規格的欄位（同上）。 */
	public const VARIANT = [
		'label'           => [ 'code', '規格標籤', false, 255 ],
		'sku'             => [ 'code', '規格貨號', false, 100 ],
		'price'           => [ 'price', '規格售價', false ],
		'sale_price'      => [ 'price', '規格特價', true ],
		'sale_price_from' => [ 'date', '規格特價開始', true ],
		'sale_price_to'   => [ 'date', '規格特價結束', true ],
		'cost_price'      => [ 'price', '規格成本', true ],
		'stock_qty'       => [ 'int', '規格庫存', false ],
		'weight'          => [ 'number', '規格重量', true ],
		'is_active'       => [ 'flag', '規格啟用', false ],
	];

	/** 後台匯出檔的表頭 => [ 哪一層, 欄位 ]；空字串＝認得但不用。 */
	public const EXPORT = [
		'ID'           => [ 'product', 'product_id' ],
		'商品名稱'         => [ 'product', 'title' ],
		'代碼'           => [ 'product', 'slug' ],
		'SKU'          => [ 'product', 'sku' ],
		'類型'           => [ 'product', 'type' ],
		'狀態'           => [ 'product', 'status' ],
		'售價'           => [ 'product', 'price' ],
		'特價'           => [ 'product', 'sale_price' ],
		'庫存數量'         => [ 'product', 'stock_qty' ],
		'匯出時的庫存'       => [ 'product', 'stock_was' ],
		'重量'           => [ 'product', 'weight' ],
		'長度'           => [ 'product', 'length' ],
		'寬度'           => [ 'product', 'width' ],
		'高度'           => [ 'product', 'height' ],
		'簡短描述'         => [ 'product', 'short_description' ],
		'建立時間'         => [ '', '' ],
		'更新時間'         => [ '', '' ],
		'規格ID'         => [ 'variant', 'variant_id' ],
		'規格標籤'         => [ 'variant', 'label' ],
		'規格SKU'        => [ 'variant', 'sku' ],
		'規格售價'         => [ 'variant', 'price' ],
		'規格特價'         => [ 'variant', 'sale_price' ],
		'規格特價開始'       => [ 'variant', 'sale_price_from' ],
		'規格特價結束'       => [ 'variant', 'sale_price_to' ],
		'規格庫存'         => [ 'variant', 'stock_qty' ],
		'匯出時的規格庫存'     => [ 'variant', 'stock_was' ],
		'規格啟用'         => [ 'variant', 'is_active' ],
	];

	/** custom 的列是規格時（有父商品、規格 ID 或屬性值），這些欄是規格自己的；其他欄是商品的。 */
	public const ROW_OF_VARIANT = [ 'price', 'sale_price', 'sale_price_from', 'sale_price_to', 'stock_qty', 'weight' ];

	/** custom 才有的欄位 => 說明。 */
	private const CUSTOM = [
		'product_id'  => '商品 ID',
		'parent'      => '父商品（貨號或 id:ID）',
		'variant_id'  => '規格 ID',
		'variant_sku' => '規格貨號',
		'cost_price'  => '規格成本',
		'skip'        => '不匯入',
	];

	/**
	 * 1.8.0：商品欄位的顯示名稱（目前畫面的語言；PRODUCT 的第二項）。
	 *
	 * @param string $field 欄位。
	 */
	public static function product_name( string $field ): string {
		return match ( $field ) {
			'title'               => __( '名稱', 'ys-mcp' ),
			'slug'                => __( '網址代稱', 'ys-mcp' ),
			'sku'                 => __( '貨號', 'ys-mcp' ),
			'type'                => __( '類型', 'ys-mcp' ),
			'status'              => __( '狀態', 'ys-mcp' ),
			'price'               => __( '售價', 'ys-mcp' ),
			'sale_price'          => __( '特價', 'ys-mcp' ),
			'sale_price_from'     => __( '特價開始', 'ys-mcp' ),
			'sale_price_to'       => __( '特價結束', 'ys-mcp' ),
			'stock_qty'           => __( '庫存', 'ys-mcp' ),
			'weight'              => __( '重量', 'ys-mcp' ),
			'length'              => __( '長度', 'ys-mcp' ),
			'width'               => __( '寬度', 'ys-mcp' ),
			'height'              => __( '高度', 'ys-mcp' ),
			'short_description'   => __( '簡短描述', 'ys-mcp' ),
			'description'         => __( '描述', 'ys-mcp' ),
			'category_ids'        => YSAdminUi::pick( __( '分類|商品', 'ys-mcp' ) ),
			'image'               => __( '主圖', 'ys-mcp' ),
			'gallery'             => __( '圖庫', 'ys-mcp' ),
			'seo_title'           => __( 'SEO 標題', 'ys-mcp' ),
			'seo_description'     => __( 'SEO 描述', 'ys-mcp' ),
			'og_title'            => __( '分享標題', 'ys-mcp' ),
			'og_description'      => __( '分享描述', 'ys-mcp' ),
			'og_image_url'        => __( '分享圖片', 'ys-mcp' ),
			'robots_directives'   => __( '搜尋引擎指令', 'ys-mcp' ),
			'is_featured'         => __( '精選', 'ys-mcp' ),
			'sort_order'          => __( '排序', 'ys-mcp' ),
			'low_stock_threshold' => __( '低庫存門檻', 'ys-mcp' ),
			'is_virtual'          => __( '虛擬商品', 'ys-mcp' ),
			'no_coupon'           => __( '不能用優惠券', 'ys-mcp' ),
			'no_discount'         => __( '不參加折扣', 'ys-mcp' ),
			'no_credit'           => __( '不能用購物金', 'ys-mcp' ),
			default               => $field,
		};
	}

	/**
	 * 1.8.0：規格欄位的顯示名稱（目前畫面的語言；VARIANT 的第二項）。
	 *
	 * @param string $field 欄位。
	 */
	public static function variant_name( string $field ): string {
		return match ( $field ) {
			'label'           => __( '規格標籤', 'ys-mcp' ),
			'sku'             => __( '規格貨號', 'ys-mcp' ),
			'price'           => __( '規格售價', 'ys-mcp' ),
			'sale_price'      => __( '規格特價', 'ys-mcp' ),
			'sale_price_from' => __( '規格特價開始', 'ys-mcp' ),
			'sale_price_to'   => __( '規格特價結束', 'ys-mcp' ),
			'cost_price'      => __( '規格成本', 'ys-mcp' ),
			'stock_qty'       => __( '規格庫存', 'ys-mcp' ),
			'weight'          => __( '規格重量', 'ys-mcp' ),
			'is_active'       => __( '規格啟用', 'ys-mcp' ),
			default           => $field,
		};
	}

	/**
	 * 1.8.0：某一個規格的某一個欄位，例：規格『紅 / M』售價（目前畫面的語言）。
	 *
	 * @param string $label 規格的名稱。
	 * @param string $field 欄位。
	 */
	public static function of_variant( string $label, string $field ): string {
		$name = match ( $field ) {
			'label'      => YSAdminUi::pick( __( '標籤|規格', 'ys-mcp' ) ),
			'cost_price' => __( '成本', 'ys-mcp' ),
			'is_active'  => YSAdminUi::pick( __( '啟用|狀態', 'ys-mcp' ) ),
			default      => self::product_name( $field ),
		};
		return sprintf( /* translators: 1: 規格名稱 2: 欄位名稱 */ __( '規格『%1$s』%2$s', 'ys-mcp' ), $label, $name );
	}

	/** custom 可以對的欄位（說明與錯誤訊息用）。 */
	public static function targets(): string {
		return implode( '、', array_merge( array_keys( self::PRODUCT ), array_keys( self::CUSTOM ) ) ) . '、attribute.屬性名稱';
	}

	/**
	 * mapping 的一個目標 → [ 哪一層, 欄位 ]；不認得回 null。
	 * 哪一層：product、variant、attribute（欄位＝屬性名稱）、空字串（skip，不匯入）。
	 * yscart-products-import 的 fields.欄位（例：fields.length、fields.category_ids[]）也收，對到同一個欄位。
	 *
	 * @param string $target 目標。
	 * @return array{0: string, 1: string}|null
	 */
	public static function target( string $target ): ?array {
		$target = trim( $target );
		if ( 0 === strpos( $target, 'attribute.' ) ) {
			$name = trim( substr( $target, 10 ) );
			return '' === $name ? null : [ 'attribute', $name ];
		}
		$target = (string) preg_replace( '/^fields\.(.+?)(?:\[\])?$/', '$1', $target );
		if ( isset( self::PRODUCT[ $target ] ) ) {
			return [ 'product', $target ];
		}
		if ( ! isset( self::CUSTOM[ $target ] ) ) {
			return null;
		}
		return 'skip' === $target ? [ '', '' ] : [ in_array( $target, [ 'variant_id', 'variant_sku', 'cost_price' ], true ) ? 'variant' : 'product', 'variant_sku' === $target ? 'sku' : $target ];
	}
}
