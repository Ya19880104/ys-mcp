<?php
/**
 * yscart 唯讀工具（規格 §6.3 #1～#10）
 *
 * 一律經 YS CART 的公開模型讀取（YSProduct、YSOrder、YSCustomer、YSInvoice、YSCreditHandler…）。
 * 唯一的例外是多規格商品的規格清單：YS CART 沒有公開的規格讀取方法，這裡用唯讀 SELECT 取固定欄位（與 YS CART 後台
 * YSAdminToolsController::get_product_variants 同一個查法），不寫任何資料表。
 *
 * 個資：清單一律遮蔽（姓名留第一個字、電話留後 3 碼、Email 只留網域）；單筆工具 include_pii=true 才回完整。
 * 金流交易編號、付款回呼原文、卡號類、載具號碼、身分證字號、驗證碼、物流單原始回應一律不輸出。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\Ecommerce\Models\YSCustomer;
use YangSheep\Ecommerce\Models\YSInvoice;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Models\YSProduct;
use YangSheep\MCP\Database\YSQueryErrors;

defined( 'ABSPATH' ) || exit;

final class YSCartReadTools {

	/** 規格清單最多回幾筆。 */
	private const MAX_VARIANTS = 100;

	/* ───────────── 權限 ───────────── */

	/**
	 * yscart-status。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_status( $input = null ) {
		unset( $input );
		return YSCartEnv::can( '', '讀取 YS CART 狀態' );
	}

	/**
	 * 商品清單。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_list_products( $input = null ) {
		unset( $input );
		return YSCartEnv::can( YSCartEnv::PAGE_PRODUCTS, '讀取商品清單' );
	}

	/**
	 * 單一商品（給 product_id 時做逐商品判斷；只給 sku 時先找出商品）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_get_product( $input = null ) {
		$id = self::product_id_from( is_array( $input ) ? $input : [] );
		if ( $id <= 0 ) {
			// 找不到商品：只做頁面層檢查，execute 再回「找不到」。
			return YSCartEnv::can( YSCartEnv::PAGE_PRODUCTS, '讀取商品' );
		}
		return YSCartEnv::can_product( $id, '讀取這個商品' );
	}

	/**
	 * 訂單清單。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_list_orders( $input = null ) {
		unset( $input );
		return YSCartEnv::can( YSCartEnv::PAGE_ORDERS, '讀取訂單清單' );
	}

	/**
	 * 單一訂單（order-get、order-fulfillment-get）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_get_order( $input = null ) {
		$id = is_array( $input ) && isset( $input['order_id'] ) && is_numeric( $input['order_id'] ) ? (int) $input['order_id'] : 0;
		return YSCartEnv::can_order( $id, '讀取這張訂單' );
	}

	/**
	 * 發票清單。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_list_invoices( $input = null ) {
		unset( $input );
		return YSCartEnv::can( YSCartEnv::PAGE_INVOICES, '讀取發票清單' );
	}

	/**
	 * 會員。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_get_customer( $input = null ) {
		unset( $input );
		return YSCartEnv::can( YSCartEnv::PAGE_MEMBERS, '讀取會員資料' );
	}

	/**
	 * add-on 唯讀資訊（內容權限、智慧搜尋）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_addon( $input = null ) {
		unset( $input );
		return YSCartEnv::can( '', '讀取 YS CART add-on 資訊' );
	}

	/* ───────────── 1. status ───────────── */

	/**
	 * YS CART 版本、啟用的 add-on、訂單狀態、寫入工具可用性。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function status( $input = null ): array {
		$todos  = is_array( $input ) && ! empty( $input['todos'] ) ? YSCartModules::todos() : null;
		$writes = [
			'product-content-update' => YSCartEnv::product_writes_available(),
			'product-price-update'   => YSCartEnv::product_writes_available(),
			'product-stock-update'   => method_exists( YSProduct::class, 'reduce_stock' ) && method_exists( YSProduct::class, 'restore_stock' ),
			'admin-form-tools'       => class_exists( 'WP_Session_Tokens' ),
		];
		return [
			'version'               => defined( 'YS_ECOMMERCE_VERSION' ) ? (string) YS_ECOMMERCE_VERSION : '',
			'currency'              => YSCartEnv::currency(),
			'money_decimals'        => YSCartEnv::money_decimals(),
			'features'              => [
				'product_tabs'    => YSCartTabTools::available(),
				'custom_shipping' => YSCartShippingTools::available(),
				'api_keys'        => YSCartApiKeyTools::available(),
			],
			'license'               => YSCartModules::license(),
			'addons'                => YSCartModules::all(),
			'order_statuses'        => YSOrder::get_all_statuses(),
			'product_types'         => YSProduct::get_type_labels(),
			'product_statuses'      => YSProduct::get_status_labels(),
			'write_tools_available' => $writes,
			'write_path'            => '商品、訂單、會員、優惠、設定、add-on 的寫入一律走 YS CART 後台自己的表單或後台 REST（以綁定帳號身分），YS CART 的驗證、鎖、hook 照常生效；詳見 guides/yscart。',
			'never_provided'        => '退款、請款、扣款、刷卡、取消付款；已付款訂單的「取消訂單…」（退款並取消、只取消不退款）；購物金與紅利的手動發放、扣回、調整；分潤佣金與撥款的核可；訂閱的取消、跳過、改排程、換卡、手動續扣：MCP 一律不做，請使用者到 YS CART 後台操作。金流、物流、發票的金鑰與商店代號、銀行轉帳的帳戶不能改（金鑰只看得到填了沒有，其他只看得到後 4 碼）。API 金鑰只讀中繼資料，不建立、不輪替、不暫停或撤銷，也不回 secret。',
		] + ( null === $todos ? [] : [ 'todos' => is_wp_error( $todos ) ? '讀不到待處理事項：' . $todos->get_error_message() : $todos ] );
	}

	/* ───────────── 2. products-list ───────────── */

	/**
	 * 商品清單。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_products( $input = null ): array {
		$input              = is_array( $input ) ? $input : [];
		[ $page, $per_page ] = YSCartEnv::paging( $input, 100 );
		$status             = (string) ( $input['status'] ?? '' );
		$args               = [
			'status'       => 'any' === $status ? '' : $status,
			'type'         => (string) ( $input['type'] ?? '' ),
			'search'       => mb_substr( sanitize_text_field( (string) ( $input['search'] ?? '' ) ), 0, 100 ),
			'category'     => max( 0, (int) ( $input['category'] ?? 0 ) ),
			'stock_status' => 'out' === ( $input['stock_status'] ?? '' ) ? 'out' : '',
			'orderby'      => (string) ( $input['orderby'] ?? 'id' ),
			'order'        => 'asc' === ( $input['order'] ?? 'desc' ) ? 'ASC' : 'DESC',
			'per_page'     => $per_page,
			'page'         => $page,
		];
		$result = YSProduct::get_list( $args );
		$types  = YSProduct::get_type_labels();
		$states = YSProduct::get_status_labels();
		$items  = [];
		foreach ( (array) ( $result['items'] ?? [] ) as $row ) {
			$type    = (string) ( $row->type ?? '' );
			$status  = (string) ( $row->status ?? '' );
			$items[] = [
				'id'                 => (int) $row->id,
				'title'              => (string) ( $row->title ?? '' ),
				'type'               => $type,
				'type_label'         => $types[ $type ] ?? $type,
				'status'             => $status,
				'status_label'       => $states[ $status ] ?? $status,
				'sku'                => (string) ( $row->sku ?? '' ),
				'price'              => YSCartEnv::money( $row->price ?? null ),
				'sale_price'         => YSCartEnv::money( $row->sale_price ?? null ),
				'stock_qty'          => (int) ( $row->stock_qty ?? -1 ),
				'is_variant_managed' => YSProduct::is_variant_managed_type( $type ),
				'updated_at'         => (string) ( $row->updated_at ?? '' ),
			];
		}
		$total = (int) ( $result['total'] ?? 0 );
		return [
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $page * $per_page < $total,
			'note'     => 'stock_qty -1＝不管理庫存；多規格與訂閱商品的價格、庫存在各規格上，用 yscart-product-get 看。金額是字串、時間是網站時區。',
		];
	}

	/* ───────────── 3. product-get ───────────── */

	/**
	 * 單一商品。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_product( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$id      = self::product_id_from( $input );
		$product = $id > 0 ? YSProduct::find( $id ) : null;
		if ( ! $product ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個商品（product_id 或 sku 不對，或商品已永久刪除）。可以先用 yscart-products-list 搜尋。' );
		}
		return self::product_payload( $product, ! array_key_exists( 'include_content', $input ) || false !== $input['include_content'] );
	}

	/**
	 * 商品輸出（寫入工具也用這個回傳新狀態）。
	 *
	 * @param object $product         商品列。
	 * @param bool   $include_content 是否附描述原文。
	 * @return array<string, mixed>
	 */
	public static function product_payload( object $product, bool $include_content = true ): array {
		$id      = (int) $product->id;
		$type    = (string) ( $product->type ?? '' );
		$status  = (string) ( $product->status ?? '' );
		$types   = YSProduct::get_type_labels();
		$states  = YSProduct::get_status_labels();
		$variant = YSProduct::is_variant_managed_type( $type );

		$categories = [];
		foreach ( YSProduct::get_category_ids( $id ) as $cat_id ) {
			$cat          = class_exists( '\YangSheep\Ecommerce\Models\YSCategory' ) ? \YangSheep\Ecommerce\Models\YSCategory::find( (int) $cat_id ) : null;
			$categories[] = [
				'id'   => (int) $cat_id,
				'name' => is_object( $cat ) ? (string) ( $cat->name ?? '' ) : '',
			];
		}

		$out = [
			'id'                  => $id,
			'title'               => (string) ( $product->title ?? '' ),
			'slug'                => (string) ( $product->slug ?? '' ),
			'type'                => $type,
			'type_label'          => $types[ $type ] ?? $type,
			'status'              => $status,
			'status_label'        => $states[ $status ] ?? $status,
			'sku'                 => (string) ( $product->sku ?? '' ),
			'price'               => YSCartEnv::money( $product->price ?? null ),
			'sale_price'          => YSCartEnv::money( $product->sale_price ?? null ),
			'sale_price_from'     => $product->sale_price_from ?? null,
			'sale_price_to'       => $product->sale_price_to ?? null,
			'current_price'       => YSCartEnv::money( YSProduct::get_current_price( $product ) ),
			'is_on_sale'          => YSProduct::is_on_sale( $product ),
			'stock_qty'           => (int) ( $product->stock_qty ?? -1 ),
			'stock_reserved'      => (int) ( $product->stock_reserved ?? 0 ),
			'manages_stock'       => -1 !== (int) ( $product->stock_qty ?? -1 ),
			'low_stock_threshold' => isset( $product->low_stock_threshold ) ? (int) $product->low_stock_threshold : null,
			'is_variant_managed'  => $variant,
			'categories'          => $categories,
			'image_url'           => (string) ( $product->image_url ?? '' ),
			'updated_at'          => (string) ( $product->updated_at ?? '' ),
			'hash'                => YSCartEnv::product_hash( $product ),
			'writable'            => [
				'content' => YSCartEnv::product_writes_available(),
				'price'   => YSCartEnv::product_writes_available() && ! $variant,
				'stock'   => true,
			],
		];
		if ( class_exists( '\YangSheep\Ecommerce\Services\YSStockService' ) && method_exists( '\YangSheep\Ecommerce\Services\YSStockService', 'get_available_qty' ) && ! $variant ) {
			$out['available_qty'] = (int) \YangSheep\Ecommerce\Services\YSStockService::get_available_qty( $id );
		}
		if ( $variant ) {
			$out['writable']['price_reason'] = '多規格商品的價格、特價、SKU、庫存在各規格上：用 yscart-product-variants-update（要核准）改；改庫存用 yscart-product-stock-update（帶 variant_id）。';
			$out['variants']                 = self::variants( $id );
			$range                           = YSProduct::get_variant_price_range( $id );
			$out['variant_price_range']      = null === $range ? null : [
				'min' => YSCartEnv::money( $range['min'] ),
				'max' => YSCartEnv::money( $range['max'] ),
			];
		}
		$out['writable']['stock_reason'] = '改庫存用 yscart-product-stock-update（增減或設定為某數量；走結帳同一組原子條件，不會和下單互相覆蓋）。';
		if ( $include_content ) {
			$out['short_description'] = (string) ( $product->short_description ?? '' );
			$out['description']       = (string) ( $product->description ?? '' );
		}
		return $out;
	}

	/**
	 * 規格清單（唯讀；YS CART 沒有公開的規格讀取方法）。
	 *
	 * @param int $product_id 商品 ID。
	 * @return array<string, mixed>
	 */
	private static function variants( int $product_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'ys_ec_product_variants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀、固定欄位、表名來自前綴
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, label, sku, price, sale_price, stock_qty, stock_reserved, is_active FROM {$table} WHERE product_id = %d ORDER BY sort_order ASC, id ASC LIMIT %d", $product_id, self::MAX_VARIANTS + 1 ) );
		$rows  = is_array( $rows ) ? $rows : [];
		$items = [];
		foreach ( array_slice( $rows, 0, self::MAX_VARIANTS ) as $row ) {
			$items[] = [
				'id'             => (int) $row->id,
				'label'          => (string) ( $row->label ?? '' ),
				'sku'            => (string) ( $row->sku ?? '' ),
				'price'          => YSCartEnv::money( $row->price ?? null ),
				'sale_price'     => YSCartEnv::money( $row->sale_price ?? null ),
				'stock_qty'      => (int) ( $row->stock_qty ?? -1 ),
				'stock_reserved' => (int) ( $row->stock_reserved ?? 0 ),
				'is_active'      => 1 === (int) ( $row->is_active ?? 0 ),
			];
		}
		return [
			'items'     => $items,
			'truncated' => count( $rows ) > self::MAX_VARIANTS,
		];
	}

	/**
	 * 從輸入取商品 ID（product_id 優先；只給 sku 時查一次）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 */
	private static function product_id_from( array $input ): int {
		if ( isset( $input['product_id'] ) && is_numeric( $input['product_id'] ) && (int) $input['product_id'] > 0 ) {
			return (int) $input['product_id'];
		}
		$sku = trim( sanitize_text_field( (string) ( $input['sku'] ?? '' ) ) );
		if ( '' === $sku ) {
			return 0;
		}
		$product = YSProduct::find_by_sku( $sku );
		return $product ? (int) $product->id : 0;
	}

	/* ───────────── 4. orders-list ───────────── */

	/**
	 * 訂單清單（個資遮蔽）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_orders( $input = null ) {
		$input              = is_array( $input ) ? $input : [];
		[ $page, $per_page ] = YSCartEnv::paging( $input, 50 );
		foreach ( [ 'date_from', 'date_to' ] as $key ) {
			if ( isset( $input[ $key ] ) && '' !== $input[ $key ] && ! YSCartEnv::valid_date( $input[ $key ] ) ) {
				return new \WP_Error( 'ys_mcp_yscart_bad_date', "{$key} 要是 YYYY-MM-DD（網站時區）。" );
			}
		}
		$args   = [
			'status'      => (string) ( $input['status'] ?? '' ),
			'customer_id' => max( 0, (int) ( $input['customer_id'] ?? 0 ) ),
			'search'      => mb_substr( sanitize_text_field( (string) ( $input['search'] ?? '' ) ), 0, 100 ),
			'date_from'   => (string) ( $input['date_from'] ?? '' ),
			'date_to'     => (string) ( $input['date_to'] ?? '' ),
			'shipping'    => sanitize_text_field( (string) ( $input['shipping'] ?? '' ) ),
			'orderby'     => (string) ( $input['orderby'] ?? 'created_at' ),
			'order'       => 'asc' === ( $input['order'] ?? 'desc' ) ? 'ASC' : 'DESC',
			'per_page'    => $per_page,
			'page'        => $page,
		];
		$result = YSOrder::get_list( $args );
		$probe  = YSCartEnv::payment_probe();
		$items  = [];
		foreach ( (array) ( $result['items'] ?? [] ) as $order ) {
			$status  = (string) ( $order->status ?? '' );
			$items[] = [
				'id'              => (int) $order->id,
				'order_number'    => (string) ( $order->order_number ?? '' ),
				'status'          => $status,
				'status_label'    => YSCartEnv::order_status_label( $order ),
				'payment_display' => YSCartEnv::payment_display( $order, $probe ),
				'total'           => YSCartEnv::money( $order->total ?? null ),
				'currency'        => (string) ( $order->currency ?? '' ),
				'payment_method'  => YSCartEnv::payment_name( (string) ( $order->payment_method ?? '' ) ),
				'shipping_method' => YSCartEnv::shipping_name( (string) ( $order->shipping_method_id ?? '' ) ),
				'created_at'      => (string) ( $order->created_at ?? '' ),
				'paid_at'         => $order->paid_at ?? null,
				'payment_note'    => YSCartEnv::payment_note( $order ),
				'customer'        => [
					'customer_id' => (int) ( $order->customer_id ?? 0 ),
					'name'        => YSCartEnv::mask_name( $order->billing_name ?? '' ),
					'email'       => YSCartEnv::mask_email( $order->billing_email ?? '' ),
					'phone'       => YSCartEnv::mask_phone( $order->billing_phone ?? '' ),
				],
			];
		}
		$total = (int) ( $result['total'] ?? 0 );
		$out   = [
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $page * $per_page < $total,
			'note'     => '顧客資料已遮蔽；要完整資料用 yscart-order-get 並帶 include_pii=true。時間是網站時區。',
		];
		if ( isset( $result['confirming_scan'] ) && is_array( $result['confirming_scan'] ) ) {
			$out['confirming_scan'] = [
				'ok'        => ! empty( $result['confirming_scan']['ok'] ),
				'truncated' => ! empty( $result['confirming_scan']['truncated'] ),
			];
		}
		return $out;
	}

	/* ───────────── 5. order-get ───────────── */

	/**
	 * 單一訂單。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_order( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$order = YSOrder::find( (int) ( $input['order_id'] ?? 0 ) );
		if ( ! $order ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這張訂單。可以先用 yscart-orders-list 搜尋訂單編號。' );
		}
		$pii    = true === ( $input['include_pii'] ?? false );
		$status = (string) ( $order->status ?? '' );

		$items = [];
		foreach ( YSOrder::get_items( (int) $order->id ) as $item ) {
			$items[] = [
				'product_id'      => (int) ( $item->product_id ?? 0 ),
				'variant_id'      => isset( $item->variant_id ) ? (int) $item->variant_id : null,
				'title'           => (string) ( $item->product_title ?? '' ),
				'variant_label'   => (string) ( $item->variant_label ?? '' ),
				'sku'             => (string) ( $item->sku ?? '' ),
				'quantity'        => (int) ( $item->quantity ?? 0 ),
				'unit_price'      => YSCartEnv::money( $item->unit_price ?? null ),
				'sale_unit_price' => YSCartEnv::money( $item->sale_unit_price ?? null ),
				'line_total'      => YSCartEnv::money( $item->line_total ?? null ),
				'is_subscription' => 1 === (int) ( $item->is_subscription ?? 0 ),
			];
		}

		$person = static function ( string $prefix ) use ( $order, $pii ): array {
			$name  = $order->{$prefix . '_name'} ?? '';
			$phone = $order->{$prefix . '_phone'} ?? '';
			if ( ! $pii ) {
				return [
					'name'  => YSCartEnv::mask_name( $name ),
					'phone' => YSCartEnv::mask_phone( $phone ),
				];
			}
			$out = [
				'name'     => (string) $name,
				'phone'    => (string) $phone,
				'country'  => (string) ( $order->{$prefix . '_country'} ?? '' ),
				'postcode' => (string) ( $order->{$prefix . '_postcode'} ?? '' ),
				'state'    => (string) ( $order->{$prefix . '_state'} ?? '' ),
				'city'     => (string) ( $order->{$prefix . '_city'} ?? '' ),
				'district' => (string) ( $order->{$prefix . '_district'} ?? '' ),
				'address'  => (string) ( $order->{$prefix . '_address'} ?? '' ),
				'address2' => (string) ( $order->{$prefix . '_address2'} ?? '' ),
			];
			return $out;
		};
		$billing          = $person( 'billing' );
		$billing['email'] = $pii ? (string) ( $order->billing_email ?? '' ) : YSCartEnv::mask_email( $order->billing_email ?? '' );

		$out = [
			'id'              => (int) $order->id,
			'order_number'    => (string) ( $order->order_number ?? '' ),
			'status'          => $status,
			'status_label'    => YSCartEnv::order_status_label( $order ),
			'payment_display' => YSCartEnv::payment_display( $order ),
			'currency'        => (string) ( $order->currency ?? '' ),
			'amounts'         => [
				'subtotal'        => YSCartEnv::money( $order->subtotal ?? null ),
				'shipping_total'  => YSCartEnv::money( $order->shipping_total ?? null ),
				'discount_total'  => YSCartEnv::money( $order->discount_total ?? null ),
				'coupon_discount' => YSCartEnv::money( $order->coupon_discount ?? null ),
				'tier_discount'   => YSCartEnv::money( $order->tier_discount ?? null ),
				'credit_used'     => YSCartEnv::money( $order->credit_used ?? null ),
				'total'           => YSCartEnv::money( $order->total ?? null ),
				'refunded_amount' => YSCartEnv::money( $order->refunded_amount ?? null ),
			],
			'refunded_at'     => $order->refunded_at ?? null,
			'payment'         => [
				'method'  => YSCartEnv::payment_name( (string) ( $order->payment_method ?? '' ) ),
				'paid_at' => $order->paid_at ?? null,
				'note'    => YSCartEnv::payment_note( $order ),
			],
			'shipping'        => [
				'method'          => YSCartEnv::shipping_name( (string) ( $order->shipping_method_id ?? '' ) ),
				'tracking_number' => (string) ( $order->tracking_number ?? '' ),
				'status'          => (string) ( $order->shipping_status ?? '' ),
				'updated_at'      => $order->shipping_updated_at ?? null,
				'store_name'      => (string) ( $order->cvs_store_name ?? '' ),
				'temperature'     => (string) ( $order->temperature_layer_title_snapshot ?? '' ),
			],
			'customer'        => [
				'customer_id' => (int) ( $order->customer_id ?? 0 ),
				'billing'     => $billing,
				'shipping'    => $person( 'shipping' ),
			],
			'invoice'         => [
				'type'         => (string) ( $order->invoice_type ?? '' ),
				'buyer_type'   => (string) ( $order->invoice_buyer_type ?? '' ),
				'carrier_type' => (string) ( $order->invoice_carrier_type ?? '' ),
				'tax_id'       => (string) ( $order->invoice_tax_id ?? '' ),
			],
			'items'           => $items,
			'admin_note'      => (string) ( $order->admin_note ?? '' ),
			'created_at'      => (string) ( $order->created_at ?? '' ),
			'updated_at'      => (string) ( $order->updated_at ?? '' ),
		];
		if ( $pii ) {
			$out['customer']['shipping']['store_address'] = (string) ( $order->cvs_store_addr ?? '' );
			$out['customer_note']                         = (string) ( $order->customer_note ?? '' );
			$out['invoice']['buyer_name']                 = (string) ( $order->invoice_buyer_name ?? '' );
		} else {
			$out['has_customer_note'] = '' !== trim( (string) ( $order->customer_note ?? '' ) );
			$out['note']              = '顧客資料已遮蔽；使用者需要完整姓名、電話、地址、顧客備註時再帶 include_pii=true（會把個資送給 AI 服務）。';
		}
		return $out;
	}

	/* ───────────── 6. order-fulfillment-get ───────────── */

	/**
	 * 訂單的物流單與發票。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_fulfillment( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$order = YSOrder::find( (int) ( $input['order_id'] ?? 0 ) );
		if ( ! $order ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這張訂單。' );
		}
		$label = null;
		if ( class_exists( '\YangSheep\Ecommerce\Admin\YSOrderAdmin' ) && method_exists( '\YangSheep\Ecommerce\Admin\YSOrderAdmin', 'get_shipping_label' ) ) {
			try {
				$row = \YangSheep\Ecommerce\Admin\YSOrderAdmin::get_shipping_label( (int) $order->id );
			} catch ( \Throwable $e ) {
				$row = null;
			}
			if ( is_object( $row ) ) {
				$label = [
					'provider'          => (string) ( $row->provider ?? '' ),
					'shipping_method'   => YSCartEnv::shipping_name( (string) ( $row->shipping_method ?? '' ) ),
					'logistics_subtype' => (string) ( $row->logistics_subtype ?? '' ),
					'tracking_number'   => (string) ( $row->tracking_number ?? '' ),
					'status'            => (string) ( $row->status ?? '' ),
					'status_updated_at' => $row->status_updated_at ?? null,
					'store_name'        => (string) ( $row->store_name ?? '' ),
					'delivery_type'     => (string) ( $row->delivery_type ?? '' ),
					'label_printed'     => 1 === (int) ( $row->label_printed ?? 0 ),
					'created_at'        => (string) ( $row->created_at ?? '' ),
				];
			}
		}
		$invoices = [];
		$active   = null;
		if ( class_exists( YSInvoice::class ) ) {
			foreach ( YSInvoice::find_by_order( (int) $order->id ) as $invoice ) {
				$invoices[] = self::invoice_row( $invoice );
			}
			$found  = YSInvoice::find_active_for_order( (int) $order->id );
			$active = $found ? (int) $found->id : null;
		}
		return [
			'order_id'          => (int) $order->id,
			'order_number'      => (string) ( $order->order_number ?? '' ),
			'shipping'          => [
				'method'          => YSCartEnv::shipping_name( (string) ( $order->shipping_method_id ?? '' ) ),
				'tracking_number' => (string) ( $order->tracking_number ?? '' ),
				'status'          => (string) ( $order->shipping_status ?? '' ),
				'updated_at'      => $order->shipping_updated_at ?? null,
				'label'           => $label,
			],
			'invoices'          => $invoices,
			'active_invoice_id' => $active,
			'note'              => '只回狀態、單號、門市名稱；物流單原始回應、驗證碼、載具號碼、買方姓名不輸出。建物流單、開立或作廢發票請使用者到後台操作。',
		];
	}

	/**
	 * 發票輸出（不回載具號碼、隨機碼、統編以外的買方資料、供應商原始回應）。
	 *
	 * @param object $invoice 發票列。
	 * @return array<string, mixed>
	 */
	private static function invoice_row( object $invoice ): array {
		return [
			'id'             => (int) $invoice->id,
			'order_id'       => (int) ( $invoice->order_id ?? 0 ),
			'provider'       => (string) ( $invoice->provider ?? '' ),
			'invoice_number' => (string) ( $invoice->invoice_number ?? '' ),
			'status'         => (string) ( $invoice->status ?? '' ),
			'issue_type'     => (string) ( $invoice->issue_type ?? '' ),
			'buyer_type'     => (string) ( $invoice->buyer_type ?? '' ),
			'buyer_tax_id'   => (string) ( $invoice->buyer_tax_id ?? '' ),
			'carrier_type'   => (string) ( $invoice->carrier_type ?? '' ),
			'total_amount'   => YSCartEnv::money( $invoice->total_amount ?? null ),
			'tax_amount'     => YSCartEnv::money( $invoice->tax_amount ?? null ),
			'issued_at'      => $invoice->issued_at ?? null,
			'voided_at'      => $invoice->voided_at ?? null,
			'has_error'      => '' !== trim( (string) ( $invoice->error_message ?? '' ) ),
			'created_at'     => (string) ( $invoice->created_at ?? '' ),
		];
	}

	/* ───────────── 7. invoices-list ───────────── */

	/**
	 * 發票清單。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_invoices( $input = null ): array {
		$input              = is_array( $input ) ? $input : [];
		[ $page, $per_page ] = YSCartEnv::paging( $input, 100 );
		$filters            = [];
		if ( ! empty( $input['order_id'] ) ) {
			$filters['order_id'] = (int) $input['order_id'];
		}
		foreach ( [ 'status', 'provider' ] as $key ) {
			if ( isset( $input[ $key ] ) && '' !== (string) $input[ $key ] ) {
				$filters[ $key ] = sanitize_key( (string) $input[ $key ] );
			}
		}
		if ( isset( $input['invoice_number'] ) && '' !== trim( (string) $input['invoice_number'] ) ) {
			$filters['search'] = mb_substr( sanitize_text_field( (string) $input['invoice_number'] ), 0, 20 );
		}
		$result = YSInvoice::paginate( $filters, $page, $per_page );
		$items  = array_map( static fn( object $row ): array => self::invoice_row( $row ), array_filter( (array) ( $result['items'] ?? [] ), 'is_object' ) );
		$total  = (int) ( $result['total'] ?? 0 );
		return [
			'items'    => array_values( $items ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $page * $per_page < $total,
		];
	}

	/* ───────────── 8. customer-get ───────────── */

	/**
	 * 單一會員（含購物金可用餘額，只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_customer( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$cid   = (int) ( $input['customer_id'] ?? 0 );
		$email = (string) ( $input['email'] ?? '' );
		if ( $cid <= 0 && ! is_email( $email ) ) {
			return new \WP_Error( 'ys_mcp_yscart_bad_input', '請給 customer_id 或有效的 email。' );
		}
		[ $read, $broken ] = YSQueryErrors::watch(
			static function () use ( $cid, $email ): array {
				$customer = $cid > 0 ? YSCustomer::find( $cid ) : YSCustomer::find_by_email( $email );
				if ( ! $customer ) {
					return [];
				}
				$credit  = '\YangSheep\Ecommerce\Handlers\YSCreditHandler';
				$balance = null;
				try {
					$balance = class_exists( $credit ) && method_exists( $credit, 'get_available_balance_static' ) ? YSCartEnv::money( $credit::get_available_balance_static( (int) $customer->id ) ) : null;
				} catch ( \Throwable $e ) {
					$balance = null;
				}
				return [ $customer, YSCustomer::get_order_stats( (int) $customer->id ), $balance ];
			}
		);
		// 資料庫讀不到時，YS CART 當作沒有這位會員、消費與購物金是 0：要說讀不到。
		if ( $broken ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', '讀這位會員的資料時資料庫沒有正常回覆，這次沒有讀到（不是沒有這位會員，也不是沒有購物金）。請再讀一次；一直出現請網站管理員檢查資料庫。' );
		}
		if ( [] === $read ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個會員。' );
		}
		[ $customer, $stats, $balance ] = $read;

		$pii = true === ( $input['include_pii'] ?? false );
		$id  = (int) $customer->id;

		$out = [
			'id'              => $id,
			'member_no'       => (string) ( $customer->member_no ?? '' ),
			'user_id'         => (int) ( $customer->user_id ?? 0 ),
			'name'            => $pii ? (string) ( $customer->display_name ?? '' ) : YSCartEnv::mask_name( $customer->display_name ?? '' ),
			'email'           => $pii ? (string) ( $customer->email ?? '' ) : YSCartEnv::mask_email( $customer->email ?? '' ),
			'phone'           => $pii ? (string) ( $customer->phone ?? '' ) : YSCartEnv::mask_phone( $customer->phone ?? '' ),
			'tier_id'         => isset( $customer->tier_id ) ? (int) $customer->tier_id : null,
			'tier_expires_at' => $customer->tier_expires_at ?? null,
			'email_verified'  => 1 === (int) ( $customer->email_verified ?? 0 ),
			'phone_verified'  => 1 === (int) ( $customer->phone_verified ?? 0 ),
			'registered_at'   => (string) ( $customer->created_at ?? '' ),
			'order_stats'     => is_array( $stats ) ? [
				'total_orders' => (int) $stats['total_orders'],
				'total_spent'  => YSCartEnv::money( $stats['total_spent'] ),
				'failed_count' => (int) $stats['failed_count'],
			] : null,
			'credit_balance'  => $balance,
			'credit_note'     => '購物金可用餘額（帳本重播結果，只讀）。MCP 不提供任何發放、扣回或調整購物金的工具。',
		];
		if ( $pii ) {
			$out['birthday'] = $customer->birthday ?? null;
			foreach ( [ 'billing', 'shipping' ] as $prefix ) {
				$out[ $prefix ] = [
					'name'     => (string) ( $customer->{$prefix . '_name'} ?? '' ),
					'phone'    => (string) ( $customer->{$prefix . '_phone'} ?? '' ),
					'postcode' => (string) ( $customer->{$prefix . '_postcode'} ?? '' ),
					'state'    => (string) ( $customer->{$prefix . '_state'} ?? '' ),
					'city'     => (string) ( $customer->{$prefix . '_city'} ?? '' ),
					'district' => (string) ( $customer->{$prefix . '_district'} ?? '' ),
					'address'  => (string) ( $customer->{$prefix . '_address'} ?? '' ),
					'address2' => (string) ( $customer->{$prefix . '_address2'} ?? '' ),
				];
			}
		} else {
			$out['note'] = '個資已遮蔽；使用者需要完整資料時再帶 include_pii=true（會把個資送給 AI 服務）。';
		}
		return $out;
	}

	/* ───────────── 9. content-access-packages-list（add-on） ───────────── */

	/**
	 * 內容權限方案。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function content_access_packages( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$repo  = '\YangSheep\CartContentAccess\Repository\YSPackageRepository';
		$maps  = '\YangSheep\CartContentAccess\Repository\YSProductMapRepository';
		$slug  = sanitize_key( (string) ( $input['slug'] ?? '' ) );
		if ( '' !== $slug ) {
			$one      = $repo::find_by_slug( $slug );
			$packages = $one ? [ $one ] : [];
			if ( [] === $packages ) {
				return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這個內容權限方案。' );
			}
		} else {
			$packages = (array) $repo::list_active();
		}
		$by_package = [];
		foreach ( (array) $maps::all() as $map ) {
			if ( is_object( $map ) && 1 === (int) ( $map->is_active ?? 0 ) && 'package' === (string) ( $map->grant_scope ?? '' ) && ! empty( $map->package_id ) ) {
				$by_package[ (int) $map->package_id ][] = $map;
			}
		}
		$items = [];
		foreach ( $packages as $package ) {
			$pid      = (int) $package->id;
			$products = [];
			foreach ( $by_package[ $pid ] ?? [] as $map ) {
				$product    = YSProduct::find( (int) $map->product_id );
				$products[] = [
					'product_id'    => (int) $map->product_id,
					'product_title' => $product ? (string) ( $product->title ?? '' ) : '',
					'duration_type' => (string) ( $map->duration_type ?? '' ),
					'duration_days' => isset( $map->duration_days ) ? (int) $map->duration_days : null,
				];
			}
			$items[] = [
				'id'          => $pid,
				'slug'        => (string) ( $package->slug ?? '' ),
				'title'       => (string) ( $package->title ?? '' ),
				'is_active'   => 1 === (int) ( $package->is_active ?? 0 ),
				'tier_id'     => isset( $package->tier_id ) ? (int) $package->tier_id : null,
				'description' => mb_substr( trim( wp_strip_all_tags( (string) ( $package->description ?? '' ) ) ), 0, 300 ),
				'products'    => $products,
			];
		}
		return [
			'items' => $items,
			'note'  => '不給 slug 時只列啟用中的方案。products＝購買後會開通這個方案的 YS CART 商品。',
		];
	}

	/* ───────────── 10. smart-search-stats（add-on） ───────────── */

	/**
	 * 站內搜尋統計。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function smart_search_stats( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$repo  = '\YangSheep\SmartSearch\Database\YSSsQueryRepository';
		$today = substr( current_time( 'mysql' ), 0, 10 );
		$to    = (string) ( $input['to'] ?? '' );
		$from  = (string) ( $input['from'] ?? '' );
		if ( ( '' !== $to && ! YSCartEnv::valid_date( $to ) ) || ( '' !== $from && ! YSCartEnv::valid_date( $from ) ) ) {
			return new \WP_Error( 'ys_mcp_yscart_bad_date', 'from、to 要是 YYYY-MM-DD（網站時區）。' );
		}
		$to   = '' === $to || $to > $today ? $today : $to;
		$from = '' === $from ? gmdate( 'Y-m-d', (int) strtotime( $to . ' -29 days' ) ) : $from;
		if ( $from > $to ) {
			return new \WP_Error( 'ys_mcp_yscart_bad_date', 'from 不能晚於 to。' );
		}
		if ( strtotime( $to ) - strtotime( $from ) > 366 * DAY_IN_SECONDS ) {
			return new \WP_Error( 'ys_mcp_yscart_bad_date', '區間最長 366 天。' );
		}
		$limit = max( 1, min( 50, (int) ( $input['limit'] ?? 20 ) ) );

		$counts = (array) $repo::counts();
		$out    = [
			'counts' => [
				'raw_queries' => (int) ( $counts['queries'] ?? 0 ),
				'daily_rows'  => (int) ( $counts['daily'] ?? 0 ),
			],
		];
		if ( method_exists( $repo, 'overview' ) ) {
			$overview = (array) $repo::overview( $from, $to, $limit );
			$terms    = static fn( array $rows ): array => array_map(
				static fn( $r ): array => [
					'term'      => YSCartEnv::mask_search_term( (string) ( $r['term'] ?? '' ) ),
					'hits'      => (int) ( $r['hits'] ?? 0 ),
					'zero_hits' => (int) ( $r['zero_hits'] ?? 0 ),
				],
				array_filter( $rows, 'is_array' )
			);
			$out['from']         = $from;
			$out['to']           = $to;
			$out['kpi']          = (array) ( $overview['kpi'] ?? [] );
			$out['top']          = $terms( (array) ( $overview['top'] ?? [] ) );
			$out['zero_results'] = $terms( (array) ( $overview['zero'] ?? [] ) );
			$out['note']         = '搜尋字是訪客輸入的，Email 與長串數字已遮蔽。kpi.total＝搜尋次數、unique＝不同字詞數、zero＝零結果次數。';
		} else {
			$out['note'] = '這個版本的智慧搜尋只提供筆數，沒有公開的熱門字詞統計。';
		}
		return $out;
	}
}
