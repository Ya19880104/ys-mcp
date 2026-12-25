<?php
/**
 * woocommerce 工具包（規格 §3）
 *
 * 22 個工具：讀 10、寫 6、破壞性 6。退款與改訂單狀態「永遠要核准」。
 * 1.4.0 加 6 個批次上架與匯入工具（Import\：products-import-preview、products-import、products-import-file、import-job-get、import-job-cancel、products-bulk-status）。
 * capability：本核心的格式是 capability（列 tools/list 前的一般能力）＋permission（逐物件，回 true 或 WP_Error）；
 * 規格 §0.3 的 meta.ys_cap（cap／object／also／custom）以核心實作為準，對應寫在各工具的 permission。
 *
 * @package YangSheep\MCP\Tools\WooCommerce
 */

namespace YangSheep\MCP\Tools\WooCommerce;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSWooCommercePack extends YSAbstractPack {

	public function slug(): string {
		return 'woocommerce';
	}

	public function label(): string {
		return 'WooCommerce';
	}

	public function description(): string {
		return 'WooCommerce：商品、庫存、價格、訂單（讀、筆記、改狀態）、退款紀錄（不退錢）、優惠券、銷售摘要。';
	}

	public function dependency(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_order' );
	}

	public function guides(): array {
		return [ 'woocommerce', 'woocommerce-basics', 'woocommerce-import' ];
	}

	public function guide_meta(): array {
		return [
			'woocommerce'        => [ 'WooCommerce', 'YS MCP 工具包「WooCommerce」的指引。' ],
			// 0.4.0-beta.1：給 AI 的 WooCommerce 入門（initialize 在有 WooCommerce、沒有 YS CART 時提示先讀）。
			'woocommerce-basics' => [ 'WooCommerce 入門', '動商品、訂單、優惠券之前先讀：商品類型、規格與變體、價格與庫存、訂單狀態、退款、優惠券、運送與稅、常見陷阱，附 YS MCP 工具與 WooCommerce 官方 abilities。' ],
			// 1.4.0：批次上架與匯入（取代 CSV 匯入）。
			'woocommerce-import' => [ 'WooCommerce 批次上架與匯入', '一次建立或更新很多商品、從 Excel 或 CSV 檔匯入（WooCommerce／WebToffee／自訂對應）、匯出改價再匯回、背景工作怎麼查，以及跟 WebToffee、WP All Import 的欄位對照。' ],
		];
	}

	public function abilities(): array {
		$paging = [
			'page'     => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1, 'description' => '頁碼（1 起）。' ],
			'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20, 'description' => '每頁筆數（1～100）。' ],
		];
		$product_id = [ 'type' => 'integer', 'minimum' => 1, 'description' => '商品 ID（變體也可以）。' ];
		$order_id   = [ 'type' => 'integer', 'minimum' => 1, 'description' => '訂單 ID。' ];
		$money      = [ 'type' => 'string', 'pattern' => '^\d{1,12}(\.\d{1,6})?$', 'description' => '金額字串（不要用數字型別），例如 "1200" 或 "99.50"。' ];
		$modified   = [ 'type' => 'string', 'minLength' => 1, 'description' => '樂觀鎖：讀取工具回傳的 date_modified，原樣帶回。' ];
		$ymd        = [ 'type' => 'string', 'description' => 'YYYY-MM-DD（網站時區）。' ];
		$ids        = [ 'type' => 'array', 'items' => [ 'type' => 'integer', 'minimum' => 1 ], 'maxItems' => 200 ];
		$object     = static fn( array $props, array $required = [] ): array => array_filter(
			[
				'type'                 => 'object',
				'properties'           => $props,
				'required'             => $required,
				'additionalProperties' => false,
			],
			static fn( $v ): bool => [] !== $v
		) + [ 'additionalProperties' => false ];

		return array_merge(
			[
			/* ───────────── 讀取 ───────────── */
			'products-list'           => [
				'label'        => '列出商品',
				'description'  => '依關鍵字、狀態、類型、分類代稱、庫存狀態、SKU 篩選商品。回傳 ID、名稱、類型、狀態、SKU、價格（字串）、庫存。先用篩選縮小範圍。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_products',
				'input_schema' => $object(
					array_merge(
						[
							'search'       => [ 'type' => 'string', 'maxLength' => 100, 'description' => '關鍵字（名稱、內容）。' ],
							'status'       => [ 'type' => 'string', 'enum' => [ 'any', 'publish', 'draft', 'pending', 'private' ], 'default' => 'any' ],
							'type'         => [ 'type' => 'string', 'enum' => [ 'simple', 'variable', 'grouped', 'external' ], 'description' => '商品類型。' ],
							'category'     => [ 'type' => 'string', 'description' => '商品分類代稱（slug）。' ],
							'stock_status' => [ 'type' => 'string', 'enum' => [ 'instock', 'outofstock', 'onbackorder' ] ],
							'sku'          => [ 'type' => 'string', 'maxLength' => 100, 'description' => 'SKU（部分比對）。' ],
							'orderby'      => [ 'type' => 'string', 'enum' => [ 'date', 'modified', 'title', 'id', 'menu_order', 'price' ], 'default' => 'date' ],
							'order'        => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'desc' ],
						],
						$paging
					)
				) + [ 'default' => [] ],
				'execute'      => [ YSWooProductTools::class, 'list_products' ],
				'permission'   => static fn() => YSWooPermission::products_list(),
			],
			'product-get'             => [
				'label'        => '讀取商品',
				'description'  => '讀一個商品：描述、短描述、分類、標籤、圖片、屬性、變體摘要（最多 100 筆）。回傳的 date_modified 是改文案或價格時要帶的樂觀鎖。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_products',
				'input_schema' => $object( [ 'product_id' => $product_id ], [ 'product_id' ] ),
				'execute'      => [ YSWooProductTools::class, 'get_product' ],
				'permission'   => [ YSWooPermission::class, 'product' ],
			],
			'orders-list'             => [
				'label'        => '列出訂單',
				'description'  => '依狀態、顧客、日期區間、關鍵字列出訂單。顧客個資已遮蔽（姓名留姓、Email 只留網域、電話留後 3 碼）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_shop_orders',
				'input_schema' => $object(
					array_merge(
						[
							'status'      => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'maxItems' => 20, 'description' => '狀態清單，例 ["processing","on-hold"]；不給＝全部（不含結帳草稿）。' ],
							'customer_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '顧客的使用者 ID。' ],
							'date_from'   => $ymd,
							'date_to'     => $ymd,
							'search'      => [ 'type' => 'string', 'maxLength' => 100, 'description' => '關鍵字（訂單編號、姓名、Email、地址…）。' ],
							'orderby'     => [ 'type' => 'string', 'enum' => [ 'date', 'id', 'modified', 'total' ], 'default' => 'date' ],
							'order'       => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'desc' ],
						],
						$paging
					)
				) + [ 'default' => [] ],
				'execute'      => [ YSWooOrderTools::class, 'list_orders' ],
				'permission'   => static fn() => YSWooPermission::orders_list(),
			],
			'order-get'               => [
				'label'        => '讀取訂單',
				'description'  => '讀一筆訂單：狀態、金額明細、品項（含 item_id）、運送、付款方式、退款紀錄、可以轉換的下一個狀態（含會寄出的信）。預設不回完整個資；include_pii=true 才回帳單、運送地址與顧客備註——這些個資會送到 AI 服務，只在使用者需要時才用。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_shop_orders',
				'input_schema' => $object(
					[
						'order_id'    => $order_id,
						'include_pii' => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝回傳完整帳單／運送地址與顧客備註（個資會送到 AI 服務）。' ],
					],
					[ 'order_id' ]
				),
				'execute'      => [ YSWooOrderTools::class, 'get_order' ],
				'permission'   => [ YSWooPermission::class, 'order' ],
			],
			'order-notes-list'        => [
				'label'        => '列出訂單筆記',
				'description'  => '列出一筆訂單的筆記（內部筆記與給顧客的筆記）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_shop_orders',
				'input_schema' => $object(
					[
						'order_id' => $order_id,
						'type'     => [ 'type' => 'string', 'enum' => [ 'any', 'customer', 'internal' ], 'default' => 'any' ],
					],
					[ 'order_id' ]
				),
				'execute'      => [ YSWooOrderTools::class, 'list_notes' ],
				'permission'   => [ YSWooPermission::class, 'order' ],
			],
			'coupons-list'            => [
				'label'        => '列出優惠券',
				'description'  => '列出優惠券：代碼、類型、金額、使用次數與上限、到期日、限制摘要。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_shop_coupons',
				'input_schema' => $object( array_merge( [ 'search' => [ 'type' => 'string', 'maxLength' => 100, 'description' => '代碼關鍵字。' ] ], $paging ) ) + [ 'default' => [] ],
				'execute'      => [ YSWooCouponTools::class, 'list_coupons' ],
				'permission'   => static fn() => YSWooPermission::coupons_list(),
			],
			'coupon-get'              => [
				'label'        => '讀取優惠券',
				'description'  => '用 coupon_id 或 code 讀一張優惠券的完整設定。回傳的 date_modified 是修改時要帶的樂觀鎖。限定 Email 只回網域。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_shop_coupons',
				'input_schema' => $object(
					[
						'coupon_id' => [ 'type' => 'integer', 'minimum' => 1 ],
						'code'      => [ 'type' => 'string', 'maxLength' => 100 ],
					]
				) + [ 'default' => [] ],
				'execute'      => [ YSWooCouponTools::class, 'get_coupon' ],
				'permission'   => [ YSWooPermission::class, 'coupon' ],
			],
			'reports-sales'           => [
				'label'        => '銷售摘要',
				'description'  => '指定期間（最長 366 天）的已付款訂單數、總額、退款額、淨額、平均客單、熱銷前 10，並依日／週／月分組。即時從訂單加總，最多 20,000 筆（超過回 truncated=true）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'view_woocommerce_reports',
				'input_schema' => $object(
					[
						'date_from' => $ymd,
						'date_to'   => $ymd,
						'group_by'  => [ 'type' => 'string', 'enum' => [ 'day', 'week', 'month' ], 'default' => 'day' ],
					],
					[ 'date_from', 'date_to' ]
				),
				'execute'      => [ YSWooReportTools::class, 'sales' ],
				'permission'   => static fn() => YSWooPermission::reports(),
			],

			/* ───────────── 寫入 ───────────── */
			'product-update'          => [
				'label'        => '修改商品文案與分類',
				'description'  => '只改名稱、描述、短描述、分類、標籤（只送要改的）。不收價格、庫存、狀態、類型、SKU。描述不能有 script、style、on* 事件屬性、javascript: 網址。要帶 product-get 回傳的 date_modified。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_products',
				'idempotent'   => true,
				'input_schema' => $object(
					[
						'product_id'        => $product_id,
						'name'              => [ 'type' => 'string', 'maxLength' => 200 ],
						'description'       => [ 'type' => 'string', 'description' => '完整描述（HTML）。' ],
						'short_description' => [ 'type' => 'string', 'description' => '短描述（HTML）。' ],
						'category_ids'      => $ids + [ 'description' => '商品分類 ID（整份取代；先用 core 的 terms-list，taxonomy=product_cat）。' ],
						'tag_ids'           => $ids + [ 'description' => '商品標籤 ID（整份取代；taxonomy=product_tag）。' ],
						'expected_modified' => $modified,
					],
					[ 'product_id', 'expected_modified' ]
				),
				'execute'      => [ YSWooProductTools::class, 'update_product' ],
				'permission'   => [ YSWooPermission::class, 'product_update' ],
			],
			'product-stock-update'    => [
				'label'        => '修改庫存',
				'description'  => '改有開「管理庫存」的商品或變體的數量。優先用 increase／decrease（不會跟結帳搶）；set 是覆蓋，要帶 expected_quantity（目前數量），不符就拒絕。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_products',
				'idempotent'   => false,
				'input_schema' => $object(
					[
						'product_id'        => $product_id,
						'operation'         => [ 'type' => 'string', 'enum' => [ 'set', 'increase', 'decrease' ] ],
						'quantity'          => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 1000000 ],
						'expected_quantity' => [ 'type' => 'integer', 'description' => 'operation=set 時必填：目前的庫存數量。' ],
					],
					[ 'product_id', 'operation', 'quantity' ]
				),
				'execute'      => [ YSWooProductTools::class, 'update_stock' ],
				'permission'   => [ YSWooPermission::class, 'product' ],
			],
			'order-note-add'          => [
				'label'        => '加訂單內部筆記',
				'description'  => '在訂單加一則內部筆記（顧客看不到、不寄信），內容前面自動加 [AI]。純文字，最多 2,000 字。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_shop_orders',
				'idempotent'   => false,
				'input_schema' => $object(
					[
						'order_id' => $order_id,
						'note'     => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 2000 ],
					],
					[ 'order_id', 'note' ]
				),
				'execute'      => [ YSWooOrderTools::class, 'add_note' ],
				'permission'   => [ YSWooPermission::class, 'order' ],
			],

			/* ───────────── 破壞性 ───────────── */
			'product-price-update'    => [
				'label'        => '修改商品價格',
				'description'  => '改原價、特價（空字串＝取消特價）與特價期間。價格用字串；特價要低於原價。可變商品要改變體（父商品會被拒絕）。要帶 date_modified。直接影響顧客付的錢，需要核准。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_products',
				'idempotent'   => true,
				'input_schema' => $object(
					[
						'product_id'        => $product_id,
						'regular_price'     => $money,
						'sale_price'        => [ 'type' => 'string', 'pattern' => '^(\d{1,12}(\.\d{1,6})?)?$', 'description' => '特價字串；空字串＝取消特價。' ],
						'sale_from'         => [ 'type' => 'string', 'description' => '特價開始 YYYY-MM-DD；空字串＝清除。' ],
						'sale_to'           => [ 'type' => 'string', 'description' => '特價結束 YYYY-MM-DD；空字串＝清除。' ],
						'expected_modified' => $modified,
					],
					[ 'product_id', 'expected_modified' ]
				),
				'execute'      => [ YSWooProductTools::class, 'update_price' ],
				'permission'   => [ YSWooPermission::class, 'product' ],
				'validate'     => [ YSWooProductTools::class, 'validate_price' ],
				'preview'      => [ YSWooProductTools::class, 'preview_price' ],
			],
			'order-customer-note-add' => [
				'label'        => '加給顧客的訂單筆記（會寄信）',
				'description'  => '加一則顧客看得到的訂單筆記，WooCommerce 會寄信給顧客，寄出就收不回。純文字，最多 2,000 字。需要核准。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_shop_orders',
				'idempotent'   => false,
				'input_schema' => $object(
					[
						'order_id' => $order_id,
						'note'     => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 2000 ],
					],
					[ 'order_id', 'note' ]
				),
				'execute'      => [ YSWooOrderTools::class, 'add_customer_note' ],
				'permission'   => [ YSWooPermission::class, 'order' ],
				'validate'     => [ YSWooOrderTools::class, 'validate_customer_note' ],
				// 筆記會寄給顧客：輸入有遮蔽值（管理員核准時看不到）就拒絕。
				'customer_facing' => true,
			],
			'order-status-update'     => [
				'label'        => '修改訂單狀態',
				'description'  => '把訂單改成新狀態。要帶 expected_status（order-get 讀到的目前狀態），不符就拒絕。會觸發寄信、扣庫存、訂閱或會員權限、外部串接（order-get 的 next_statuses 列了會寄的信）。不能改成 refunded（用 order-refund-create）、垃圾桶或草稿。永遠要網站管理員核准。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_shop_orders',
				'idempotent'   => true,
				'always_approval' => true,
				'input_schema' => $object(
					[
						'order_id'        => $order_id,
						'new_status'      => [ 'type' => 'string', 'minLength' => 1, 'description' => '新狀態，例 completed、processing、on-hold、cancelled。' ],
						'expected_status' => [ 'type' => 'string', 'minLength' => 1, 'description' => '目前狀態（樂觀鎖）。' ],
						'note'            => [ 'type' => 'string', 'maxLength' => 2000, 'description' => '狀態變更的內部說明（選填）。' ],
					],
					[ 'order_id', 'new_status', 'expected_status' ]
				),
				'execute'      => [ YSWooOrderTools::class, 'update_status' ],
				'permission'   => [ YSWooPermission::class, 'order' ],
				'validate'     => [ YSWooOrderTools::class, 'validate_status' ],
				'preview'      => [ YSWooOrderTools::class, 'preview_status' ],
			],
			'order-refund-create'     => [
				'label'        => '建立退款紀錄（不退錢）',
				'description'  => '在 WooCommerce 訂單上記一筆退款（金額、原因、可選的品項與退回庫存）。這個工具不會退錢：不呼叫金流的退款 API，真的要把錢退給顧客，要請使用者到金流後台或 WooCommerce 訂單頁用金流退款。退到全額時 WooCommerce 會把訂單改成「已退款」並可能寄信。要帶 expected_status 與 expected_refunded_total（目前已退金額）防止重複退款。永遠要網站管理員核准。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_shop_orders',
				'idempotent'   => false,
				'always_approval' => true,
				'input_schema' => $object(
					[
						'order_id'                => $order_id,
						'amount'                  => $money + [ 'description' => '退款金額字串（含稅），不能超過可退餘額。' ],
						'reason'                  => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'description' => '退款原因（必填）。' ],
						'line_items'              => [
							'type'                 => 'object',
							'description'          => '選填：{ 品項ID: { qty, refund_total, refund_tax: { 稅率ID: 金額 } } }；品項 ID 用 order-get 的 items[].item_id。給了的話合計要等於 amount。',
							'maxProperties'        => 200,
							'additionalProperties' => [
								'type'                 => 'object',
								'properties'           => [
									'qty'          => [ 'type' => 'integer', 'minimum' => 0 ],
									'refund_total' => [ 'type' => 'string', 'pattern' => '^\d{1,12}(\.\d{1,6})?$' ],
									'refund_tax'   => [
										'type'                 => 'object',
										'additionalProperties' => [ 'type' => 'string', 'pattern' => '^\d{1,12}(\.\d{1,6})?$' ],
									],
								],
								'additionalProperties' => false,
							],
						],
						'restock_items'           => [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝把 line_items 的數量退回庫存。' ],
						'expected_status'         => [ 'type' => 'string', 'minLength' => 1, 'description' => '目前訂單狀態（樂觀鎖）。' ],
						'expected_refunded_total' => $money + [ 'description' => '目前已退金額（order-get 的 total_refunded），防重複退款。' ],
					],
					[ 'order_id', 'amount', 'reason', 'expected_status', 'expected_refunded_total' ]
				),
				'execute'      => [ YSWooOrderTools::class, 'create_refund' ],
				'permission'   => [ YSWooPermission::class, 'order' ],
				'validate'     => [ YSWooOrderTools::class, 'validate_refund' ],
				'preview'      => [ YSWooOrderTools::class, 'preview_refund' ],
				// 退款原因會出現在顧客的退款信與「我的帳戶」訂單明細：輸入有遮蔽值就拒絕。
				'customer_facing' => true,
			],
			'coupon-upsert'           => [
				'label'        => '新增或修改優惠券',
				'description'  => '沒有 coupon_id＝新增（要 code、amount；代碼不能重複）；有 coupon_id＝修改（要帶 coupon-get 的 date_modified，只送要改的欄位）。新增的優惠券立即可用。不提供刪除。發出折扣會影響營收，需要核准。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_shop_coupons',
				'idempotent'   => false,
				'input_schema' => $object(
					[
						'coupon_id'            => [ 'type' => 'integer', 'minimum' => 1, 'description' => '修改時給。' ],
						'code'                 => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 100 ],
						'discount_type'        => [ 'type' => 'string', 'enum' => [ 'percent', 'fixed_cart', 'fixed_product' ] ],
						'amount'               => $money,
						'date_expires'         => [ 'type' => 'string', 'description' => '到期日 YYYY-MM-DD（當天結束前有效）；空字串＝不設期限。' ],
						'usage_limit'          => [ 'type' => 'integer', 'minimum' => 0, 'description' => '總使用次數上限（0＝不限）。' ],
						'usage_limit_per_user' => [ 'type' => 'integer', 'minimum' => 0, 'description' => '每人使用次數上限（0＝不限）。' ],
						'minimum_amount'       => [ 'type' => 'string', 'pattern' => '^(\d{1,12}(\.\d{1,6})?)?$', 'description' => '最低消費；空字串＝不限。' ],
						'product_ids'          => $ids + [ 'description' => '限定商品 ID（整份取代）。' ],
						'exclude_product_ids'  => $ids + [ 'description' => '排除商品 ID（整份取代）。' ],
						'individual_use'       => [ 'type' => 'boolean', 'description' => 'true＝不能和其他優惠券併用。' ],
						'expected_modified'    => [ 'type' => 'string', 'description' => '修改時必填：coupon-get 的 date_modified。' ],
					]
				),
				'execute'      => [ YSWooCouponTools::class, 'upsert_coupon' ],
				'permission'   => [ YSWooPermission::class, 'coupon_upsert' ],
				'validate'     => [ YSWooCouponTools::class, 'validate_upsert' ],
			],
			],
			// 1.4.0：批次上架與匯入（列匯入、Excel 與 CSV 檔匯入、背景工作、批次改狀態）。
			Import\YSWooImportTools::definitions(),
			Import\YSWooImportFileTools::definitions(),
			Import\YSWooBulkStatusTools::definitions()
		);
	}
}
