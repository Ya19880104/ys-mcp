<?php
/**
 * woocommerce 工具包：權限檢查（規格 §3.3）
 *
 * 一律回 true 或帶中文訊息的 WP_Error。物件不存在時回「找不到」，不洩漏是哪一種權限不足。
 *
 * HPOS 實測（測試站，WooCommerce 10.4.4，HPOS 開、同步關）：
 * current_user_can( 'edit_shop_order', $id ) 會落到佔位文章（shop_order_placehold）的一般文章權限
 * （map_meta_cap 回 edit_posts／edit_others_posts），連「編輯」角色都會通過。所以訂單單筆一律照 WC 後台訂單頁的判斷：
 * 先要有 edit_shop_orders（shop_order 類型的 edit_posts），再要 edit_shop_order 對該筆或 manage_woocommerce
 * （WC `Internal\Admin\Orders\PageController` 同樣的條件）。傳統儲存時兩段都會照 shop_order 的權限算。
 *
 * @package YangSheep\MCP\Tools\WooCommerce
 */

namespace YangSheep\MCP\Tools\WooCommerce;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSWooPermission {

	/**
	 * shop_order 類型的某個 primitive capability 名稱（站台改過 capability_type 也跟著走）。
	 *
	 * @param string $which edit_posts／publish_posts 等。
	 * @param string $type  文章類型。
	 */
	public static function type_cap( string $which, string $type ): string {
		$object = get_post_type_object( $type );
		if ( $object instanceof \WP_Post_Type && isset( $object->cap->{$which} ) ) {
			return (string) $object->cap->{$which};
		}
		$fallback = [
			'shop_order'  => [ 'edit_posts' => 'edit_shop_orders' ],
			'product'     => [ 'edit_posts' => 'edit_products' ],
			'shop_coupon' => [
				'edit_posts'    => 'edit_shop_coupons',
				'publish_posts' => 'publish_shop_coupons',
			],
		];
		return $fallback[ $type ][ $which ] ?? 'manage_woocommerce';
	}

	/* ───────────── 商品 ───────────── */

	/**
	 * 商品清單：edit_products。
	 *
	 * @return true|\WP_Error
	 */
	public static function products_list() {
		return YSPermission::cap( self::type_cap( 'edit_posts', 'product' ), '查看商品' );
	}

	/**
	 * 依 product_id 取商品（含變體）；不存在、在垃圾桶回 WP_Error。
	 *
	 * @param mixed $input 輸入。
	 * @return \WC_Product|\WP_Error
	 */
	public static function resolve_product( $input ) {
		$id      = YSWooHelper::int_arg( $input, 'product_id' );
		$product = $id > 0 ? wc_get_product( $id ) : null;
		if ( ! $product instanceof \WC_Product || 'trash' === $product->get_status() || 'auto-draft' === $product->get_status() ) {
			return new \WP_Error( 'ys_mcp_product_not_found', '找不到商品 #' . $id . '（或已在垃圾桶）。' );
		}
		return $product;
	}

	/**
	 * 單一商品：edit_product 對該商品（變體檢查父商品）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function product( $input ) {
		$product = self::resolve_product( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$check_id = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();
		return YSPermission::object_cap( 'edit_product', $check_id, '編輯這個商品' );
	}

	/**
	 * 改商品文案：edit_product；有改分類標籤時另外要 assign_product_terms。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function product_update( $input ) {
		$check = self::product( $input );
		if ( true !== $check ) {
			return $check;
		}
		foreach ( [ 'category_ids' => 'product_cat', 'tag_ids' => 'product_tag' ] as $key => $taxonomy ) {
			if ( YSWooHelper::has( $input, $key ) ) {
				$tax = get_taxonomy( $taxonomy );
				$cap = $tax instanceof \WP_Taxonomy ? (string) $tax->cap->assign_terms : 'assign_product_terms';
				$ok  = YSPermission::cap( $cap, '設定商品分類或標籤' );
				if ( true !== $ok ) {
					return $ok;
				}
			}
		}
		return true;
	}

	/* ───────────── 訂單 ───────────── */

	/**
	 * 訂單清單：edit_shop_orders。
	 *
	 * @return true|\WP_Error
	 */
	public static function orders_list() {
		return YSPermission::cap( self::type_cap( 'edit_posts', 'shop_order' ), '查看訂單' );
	}

	/**
	 * 依 order_id 取一般訂單（不收退款單、訂閱、草稿結帳）。
	 *
	 * @param mixed $input 輸入。
	 * @return \WC_Order|\WP_Error
	 */
	public static function resolve_order( $input ) {
		$id    = YSWooHelper::int_arg( $input, 'order_id' );
		$order = $id > 0 ? wc_get_order( $id ) : null;
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() || 'trash' === $order->get_status() || 'checkout-draft' === $order->get_status() ) {
			return new \WP_Error( 'ys_mcp_order_not_found', '找不到訂單 #' . $id . '（只接受一般訂單，不含訂閱、退款單、垃圾桶與結帳草稿）。' );
		}
		return $order;
	}

	/**
	 * 訂單單筆：edit_shop_orders，且（edit_shop_order 對該筆，或 manage_woocommerce）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function order( $input ) {
		$order = self::resolve_order( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$base = YSPermission::cap( self::type_cap( 'edit_posts', 'shop_order' ), '處理訂單' );
		if ( true !== $base ) {
			return $base;
		}
		if ( current_user_can( 'edit_shop_order', $order->get_id() ) || current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		return YSPermission::deny( 'edit_shop_order #' . $order->get_id(), '處理這筆訂單' );
	}

	/* ───────────── 優惠券 ───────────── */

	/**
	 * 優惠券清單：edit_shop_coupons。
	 *
	 * @return true|\WP_Error
	 */
	public static function coupons_list() {
		return YSPermission::cap( self::type_cap( 'edit_posts', 'shop_coupon' ), '查看優惠券' );
	}

	/**
	 * 依 coupon_id 或 code 找優惠券 ID；找不到回 0。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function coupon_id( $input ): int {
		$id = YSWooHelper::int_arg( $input, 'coupon_id' );
		if ( $id <= 0 ) {
			$code = YSWooHelper::str_arg( $input, 'code' );
			$id   = '' !== $code ? (int) wc_get_coupon_id_by_code( $code ) : 0;
		}
		if ( $id <= 0 || 'shop_coupon' !== get_post_type( $id ) || in_array( get_post_status( $id ), [ 'trash', 'auto-draft' ], true ) ) {
			return 0;
		}
		return $id;
	}

	/**
	 * 單一優惠券：edit_shop_coupons＋edit_shop_coupon 對該張。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function coupon( $input ) {
		$base = self::coupons_list();
		if ( true !== $base ) {
			return $base;
		}
		$id = self::coupon_id( $input );
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_coupon_not_found', '找不到這張優惠券（請給 coupon_id 或 code）。' );
		}
		return YSPermission::object_cap( 'edit_shop_coupon', $id, '查看或修改這張優惠券' );
	}

	/**
	 * 新增或修改優惠券：有 coupon_id＝修改（edit_shop_coupon 對該張）；沒有＝新增（publish_shop_coupons）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function coupon_upsert( $input ) {
		if ( YSWooHelper::int_arg( $input, 'coupon_id' ) > 0 ) {
			$id = self::coupon_id( [ 'coupon_id' => YSWooHelper::int_arg( $input, 'coupon_id' ) ] );
			if ( $id <= 0 ) {
				return new \WP_Error( 'ys_mcp_coupon_not_found', '找不到優惠券 #' . YSWooHelper::int_arg( $input, 'coupon_id' ) . '。' );
			}
			return YSPermission::object_cap( 'edit_shop_coupon', $id, '修改這張優惠券' );
		}
		return YSPermission::cap( self::type_cap( 'publish_posts', 'shop_coupon' ), '新增優惠券' );
	}

	/* ───────────── 報表 ───────────── */

	/**
	 * 報表：view_woocommerce_reports。
	 *
	 * @return true|\WP_Error
	 */
	public static function reports() {
		return YSPermission::cap( 'view_woocommerce_reports', '查看銷售報表' );
	}
}
