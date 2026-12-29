<?php
/**
 * yscart 工具包（規格 §6；YS CART 3.0.x）
 *
 * 讀：status、products-list、product-get、orders-list、order-get、order-fulfillment-get、invoices-list、customer-get，
 *     以及 add-on 啟用時的 content-access-packages-list、smart-search-stats。
 * 寫（v0.1）：product-content-update（write）、product-price-update（destructive，預設要核准）。
 *
 * 後台能做的都提供，一律呼叫 YS CART 後台自己的
 * 表單（loopback，YSCartAdminSession）或後台 REST（rest_do_request），YS CART 的驗證、鎖、hook 照常生效：商品、規格、庫存、
 * 上下架、垃圾桶；訂單狀態、備註、追蹤號、地址、物流單、發票；會員生日與等級；優惠與會員等級；分類、品牌；設定區塊；add-on；
 * 報表、日誌、訂閱（唯讀）。見 admin_tools()。
 *
 * v0.4（跟上 YS CART 3.0.2／3.0.2.1）：全站與單件商品頁籤（global-tabs-get／update、product-tabs-get／update）、
 * 自訂物流（custom-shipping-list／update）、API 金鑰只讀（api-keys-list）；各自在 YS CART 有對應功能時才註冊。
 * 金額位數照商店幣別（新台幣整數元、美元到分）。
 *
 * 1.5.0：後台每一個設定頁都能讀、能改（settings-sections／get／update，總表在 YSCartSettingsMap）：基本設定、金流設置、
 * 物流設置、供應商總開關與各家設定、發票、通知信、頁面對應、Webhook、社群登入、附加外掛；模組與待處理事項看 status。
 *
 * 永遠不提供（動錢）：退款、請款、扣款、刷卡、取消付款、購物金與紅利的手動發放扣回調整、分潤佣金與撥款核可、
 * 訂閱扣款相關動作。金流、物流、發票的金鑰與商店代號、匯款帳號不能改：金鑰只看得到填了沒有，其他只看得到後 4 碼。
 *
 * 權限：全部工具要 manage_options（YS CART 後台 REST 的下限）＋對應後台頁面可見（YS CART／YS MENU 的選單權限）
 * ＋逐物件判斷（商品 ys_ec_ai_can_edit_product、訂單 ys_ec_admin_can_edit_order）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSCartPack extends YSAbstractPack {

	public function slug(): string {
		return 'yscart';
	}

	public function label(): string {
		return 'YS CART';
	}

	public function description(): string {
		return 'YS CART 3.x：商品（含多規格、庫存、圖片、商品頁籤）、訂單（狀態、備註、追蹤號、物流單、發票）、會員、優惠、分類品牌、設定、自訂物流、add-on、報表。一律走 YS CART 後台自己的流程；重要動作要核准。不退款、不扣款、不發放或扣回購物金、不碰金鑰（API 金鑰只讀中繼資料）。';
	}

	public function dependency(): bool {
		return YSCartEnv::available();
	}

	public function guides(): array {
		return [ 'yscart' ];
	}

	public function abilities(): array {
		$paging   = [
			'page'     => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1, 'description' => '頁碼（1 起）。' ],
			'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20, 'description' => '每頁筆數（1～100）。' ],
		];
		$order_id = [ 'type' => 'integer', 'minimum' => 1, 'description' => '訂單 ID（不是訂單編號；用 yscart-orders-list 查）。' ];
		$pid      = [ 'type' => 'integer', 'minimum' => 1, 'description' => 'YS CART 商品 ID。' ];
		$hash     = [ 'type' => 'string', 'minLength' => 32, 'maxLength' => 32, 'description' => 'yscart-product-get 回傳的 hash（樂觀鎖：讀取之後商品被改過就拒絕寫入）。' ];
		$pii      = [ 'type' => 'boolean', 'default' => false, 'description' => 'true＝回完整姓名、電話、Email、地址（會把個資送給 AI 服務；只在使用者需要時才開）。' ];
		$money    = [ 'type' => [ 'number', 'string', 'null' ], 'description' => '金額（照商店幣別：新台幣整數元、美元可到分，例如 12.50；yscart-status 的 money_decimals）。' ];
		$date     = [ 'type' => [ 'string', 'null' ], 'description' => 'YYYY-MM-DD（網站時區）；null＝清除。' ];

		$tools = [
			'status'                => [
				'label'        => 'YS CART 狀態',
				'description'  => '回傳 YS CART 版本、授權有沒有效、這個網站裝了哪些附加外掛（有沒有啟用、版本、能不能更新、對應哪些設定區塊與工具）、訂單狀態與商品類型對照、哪些寫入工具可用。todos=true 會一併讀後台首頁的待處理事項（要處理的續約單、資料庫要整理…）。開始操作 YS CART 前先呼叫一次。YS CART 不是 WooCommerce。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'todos' => [
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'true＝一併讀後台首頁的待處理事項（多花一兩秒）。',
						],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSCartReadTools::class, 'status' ],
				'permission'   => [ YSCartReadTools::class, 'can_status' ],
			],
			'products-list'         => [
				'label'        => '列出 YS CART 商品',
				'description'  => '依狀態、類型、關鍵字（標題、SKU）、分類、缺貨列出商品，回傳 ID、標題、類型、狀態、SKU、價格、特價、庫存（-1＝不管理）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'status'       => [ 'type' => 'string', 'enum' => [ 'any', 'publish', 'hidden', 'draft', 'pending', 'private', 'trash' ], 'default' => 'any', 'description' => 'any＝垃圾桶以外全部。' ],
							'type'         => [ 'type' => 'string', 'enum' => [ '', 'simple', 'variable', 'subscription', 'gift', 'digital' ], 'default' => '', 'description' => '商品類型；空字串＝全部。' ],
							'search'       => [ 'type' => 'string', 'maxLength' => 100, 'description' => '標題或 SKU 關鍵字。' ],
							'category'     => [ 'type' => 'integer', 'minimum' => 0, 'description' => '分類 ID。' ],
							'stock_status' => [ 'type' => 'string', 'enum' => [ '', 'out' ], 'default' => '', 'description' => 'out＝只列庫存 0 的商品。' ],
							'orderby'      => [ 'type' => 'string', 'enum' => [ 'id', 'title', 'type', 'status', 'sku', 'price', 'stock_qty', 'sort_order', 'created_at', 'updated_at', 'total_sales' ], 'default' => 'id' ],
							'order'        => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'desc' ],
						],
						$paging
					),
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSCartReadTools::class, 'list_products' ],
				'permission'   => [ YSCartReadTools::class, 'can_list_products' ],
			],
			'product-get'           => [
				'label'        => '讀取 YS CART 商品',
				'description'  => '用商品 ID 或 SKU 讀一個商品：價格、特價與期間、庫存、分類、描述原文、多規格商品的規格清單（唯讀），以及寫入工具要用的 hash 與 writable（哪些欄位能用 MCP 改）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'product_id'      => $pid,
						'sku'             => [ 'type' => 'string', 'maxLength' => 100, 'description' => '沒有 product_id 時用 SKU 找。' ],
						'include_content' => [ 'type' => 'boolean', 'default' => true, 'description' => 'false＝不回描述原文（省流量）。' ],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ YSCartReadTools::class, 'get_product' ],
				'permission'   => [ YSCartReadTools::class, 'can_get_product' ],
			],
			'orders-list'           => [
				'label'        => '列出 YS CART 訂單',
				'description'  => '依狀態、會員、關鍵字（訂單編號、姓名、Email、電話）、日期、運送方式列出訂單。顧客資料一律遮蔽（姓名留第一個字、電話留後 3 碼、Email 只留網域）；付款與運送方式回名稱。status=payment_confirming 是「付款確認中」篩選。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'status'      => [ 'type' => 'string', 'enum' => [ '', 'pending', 'offline_payment', 'processing', 'awaiting_ship', 'shipped', 'completed', 'cancelled', 'timeout', 'failed', 'abnormal', 'refunded', 'trash', 'payment_confirming' ], 'default' => '', 'description' => '空字串＝垃圾桶以外全部。' ],
						'customer_id' => [ 'type' => 'integer', 'minimum' => 0, 'description' => '會員 ID（yscart-customer-get 的 id）。' ],
						'search'      => [ 'type' => 'string', 'maxLength' => 100, 'description' => '訂單編號、姓名、Email 或電話。' ],
						'date_from'   => [ 'type' => 'string', 'description' => '建立日期起（YYYY-MM-DD，網站時區）。' ],
						'date_to'     => [ 'type' => 'string', 'description' => '建立日期迄（YYYY-MM-DD，網站時區）。' ],
						'shipping'    => [ 'type' => 'string', 'maxLength' => 50, 'description' => '運送方式代碼。' ],
						'orderby'     => [ 'type' => 'string', 'enum' => [ 'id', 'order_number', 'status', 'total', 'created_at', 'updated_at', 'paid_at' ], 'default' => 'created_at' ],
						'order'       => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'desc' ],
						'page'        => $paging['page'],
						'per_page'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20, 'description' => '每頁筆數（1～50）。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSCartReadTools::class, 'list_orders' ],
				'permission'   => [ YSCartReadTools::class, 'can_list_orders' ],
			],
			'order-get'             => [
				'label'        => '讀取 YS CART 訂單',
				'description'  => '讀一張訂單：狀態、金額明細（小計、運費、折扣、購物金折抵、總額、已退金額）、品項、付款與運送摘要、內部備註。顧客資料預設遮蔽；include_pii=true 才回完整姓名、電話、地址與顧客備註（會把個資送給 AI 服務）。不回金流交易編號與付款回呼內容。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'order_id'    => $order_id,
						'include_pii' => $pii,
					],
					'required'             => [ 'order_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSCartReadTools::class, 'get_order' ],
				'permission'   => [ YSCartReadTools::class, 'can_get_order' ],
			],
			'order-fulfillment-get' => [
				'label'        => '讀取訂單的物流與發票',
				'description'  => '讀一張訂單目前的物流單（物流商、單號、狀態、門市名稱）與電子發票（號碼、狀態、金額、開立與作廢時間）。不建物流單、不開立或作廢發票。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'order_id' => $order_id ],
					'required'             => [ 'order_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSCartReadTools::class, 'get_fulfillment' ],
				'permission'   => [ YSCartReadTools::class, 'can_get_order' ],
			],
			'invoices-list'         => [
				'label'        => '列出電子發票',
				'description'  => '依狀態、發票服務、訂單、發票號碼列出電子發票。不回載具號碼、隨機碼與統編以外的買方資料。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'status'         => [ 'type' => 'string', 'maxLength' => 20, 'description' => '發票狀態（例：issued、voided、pending、failed）。' ],
							'provider'       => [ 'type' => 'string', 'maxLength' => 50, 'description' => '發票服務代碼。' ],
							'order_id'       => [ 'type' => 'integer', 'minimum' => 1, 'description' => '訂單 ID。' ],
							'invoice_number' => [ 'type' => 'string', 'maxLength' => 20, 'description' => '發票號碼（部分比對）。' ],
						],
						$paging
					),
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSCartReadTools::class, 'list_invoices' ],
				'permission'   => [ YSCartReadTools::class, 'can_list_invoices' ],
			],
			'customer-get'          => [
				'label'        => '讀取 YS CART 會員',
				'description'  => '用會員 ID 或 Email 讀一個會員：會員編號、等級、註冊時間、訂單統計、購物金可用餘額（只讀）。個資預設遮蔽；include_pii=true 才回完整（會把個資送給 AI 服務）。不提供任何發放、扣回、調整購物金的動作。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'customer_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '會員 ID（YS CART 的會員，不是 WordPress 使用者 ID）。' ],
						'email'       => [ 'type' => 'string', 'maxLength' => 191, 'description' => '沒有 customer_id 時用 Email 找。' ],
						'include_pii' => $pii,
					],
					'additionalProperties' => false,
				],
				'execute'      => [ YSCartReadTools::class, 'get_customer' ],
				'permission'   => [ YSCartReadTools::class, 'can_get_customer' ],
			],
		];

		// v0.2 W2：後台能做的都走 YS CART 後台自己的表單或後台 REST（動錢的除外）。
		$tools = array_merge( $tools, $this->admin_tools( $paging, $order_id, $pid, $hash, $pii ) );

		if ( YSCartEnv::content_access_available() ) {
			$tools['content-access-packages-list'] = [
				'label'        => '列出內容權限方案',
				'description'  => '（內容權限 add-on）列出內容權限方案與購買後會開通它的 YS CART 商品。不給 slug 時只列啟用中的方案。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'slug' => [ 'type' => 'string', 'maxLength' => 191, 'description' => '方案代稱；給了就只回這一個（含停用的）。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSCartReadTools::class, 'content_access_packages' ],
				'permission'   => [ YSCartReadTools::class, 'can_addon' ],
			];
		}
		if ( YSCartEnv::smart_search_available() ) {
			$tools['smart-search-stats'] = [
				'label'        => '站內搜尋統計',
				'description'  => '（智慧搜尋 add-on）回傳一段期間的搜尋次數、不同字詞數、零結果次數，以及熱門字詞與零結果字詞排行。搜尋字是訪客輸入的，Email 與長串數字會遮蔽。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'from'  => [ 'type' => 'string', 'description' => '起日 YYYY-MM-DD；預設迄日前 29 天。' ],
						'to'    => [ 'type' => 'string', 'description' => '迄日 YYYY-MM-DD；預設今天（網站時區）。區間最長 366 天。' ],
						'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20, 'description' => '排行筆數。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSCartReadTools::class, 'smart_search_stats' ],
				'permission'   => [ YSCartReadTools::class, 'can_addon' ],
			];
		}

		if ( YSCartEnv::product_writes_available() ) {
			$tools['product-content-update'] = [
				'label'        => '修改商品描述',
				'description'  => '修改一個 YS CART 商品的描述（HTML）或短描述（純文字），只改送來的欄位。先用 yscart-product-get 取得 hash 再送 expected_hash；讀取之後商品被改過就會拒絕。描述不收 script、style 標籤、iframe、事件屬性、javascript: 網址。回 ys_mcp_yscart_uncertain（送出了、還沒讀回結果）時先用 yscart-product-get 重讀，比對要改的欄位，已經是要的就不用再送。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'manage_options',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'product_id'        => $pid,
						'description'       => [ 'type' => 'string', 'maxLength' => YSCartWriteTools::MAX_DESCRIPTION, 'description' => '商品描述（HTML）。' ],
						'short_description' => [ 'type' => 'string', 'maxLength' => YSCartWriteTools::MAX_SHORT_DESCRIPTION, 'description' => '短描述（純文字）。' ],
						'expected_hash'     => $hash,
					],
					'required'             => [ 'product_id', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSCartWriteTools::class, 'update_content' ],
				'permission'   => [ YSCartWriteTools::class, 'can_update_product' ],
			];
			$tools['product-price-update']   = [
				'label'        => '修改商品價格',
				'description'  => '修改單一規格商品（一般、數位、贈品）的原價、特價與特價期間；多規格與訂閱商品不行。金額 0 以上、位數照商店幣別：新台幣整數元、美元可到分（例如 12.50），超過位數直接拒絕、不幫忙四捨五入；特價不能高於原價，取消特價傳 sale_price: null。要帶 expected_hash 以及目前的 expected_price、expected_sale_price（都從 yscart-product-get 取得），讓核准的人看得到改之前的價格。影響顧客付的錢，預設要管理員核准。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'manage_options',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'product_id'          => $pid,
						'price'               => [ 'type' => [ 'number', 'string' ], 'description' => '新的原價（新台幣整數元；美元可到分）。' ],
						'sale_price'          => $money,
						'sale_price_from'     => $date,
						'sale_price_to'       => $date,
						'expected_hash'       => $hash,
						'expected_price'      => [ 'type' => [ 'number', 'string', 'null' ], 'description' => '目前的原價（yscart-product-get 的 price）。' ],
						'expected_sale_price' => [ 'type' => [ 'number', 'string', 'null' ], 'description' => '目前的特價（yscart-product-get 的 sale_price；沒有特價傳 null）。' ],
					],
					'required'             => [ 'product_id', 'expected_hash', 'expected_price', 'expected_sale_price' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSCartWriteTools::class, 'update_price' ],
				'permission'   => [ YSCartWriteTools::class, 'can_update_product' ],
				'validate'     => [ YSCartWriteTools::class, 'validate_price' ],
				'preview'      => [ YSCartWriteTools::class, 'preview_price' ],
			];
		}

		return $tools;
	}

	/**
	 * 商品、訂單、會員、優惠、設定、add-on、報表的後台工具。
	 *
	 * @param array<string, mixed> $paging   分頁參數。
	 * @param array<string, mixed> $order_id 訂單 ID 參數。
	 * @param array<string, mixed> $pid      商品 ID 參數。
	 * @param array<string, mixed> $hash     商品 hash 參數。
	 * @param array<string, mixed> $pii      include_pii 參數。
	 * @return array<string, array<string, mixed>>
	 */
	private function admin_tools( array $paging, array $order_id, array $pid, array $hash, array $pii ): array {
		$obj      = static fn( array $props, array $required = [], string $desc = '' ) => array_filter(
			[
				'type'                 => 'object',
				'properties'           => $props,
				'required'             => $required,
				'additionalProperties' => false,
				'description'          => $desc,
			],
			static fn( $v ) => [] !== $v && '' !== $v
		) + ( [] === $required ? [ 'default' => [] ] : [] );
		$changes  = [ 'type' => 'object', 'description' => '欄位名 → 新值（欄位名照讀取工具回傳的 name）。checkbox 用 true／false；name[] 與多選用陣列。' ];
		$expected = [ 'type' => 'object', 'description' => '每個要改的欄位讀到的現值（讀取工具回傳的 value 原樣抄過來）；執行時後台現值不同就拒絕。' ];
		$fields   = [ 'type' => 'object', 'description' => '後台表單欄位名 → 值（用 yscart-admin-form-get 看有哪些欄位）。' ];
		$image    = [ 'type' => [ 'integer', 'string', 'object', 'null' ], 'description' => '圖片：媒體庫附件 ID，或 http(s) 圖片網址（會先下載進媒體庫，規則和 media-sideload 相同：只收圖片、依檔案內容判斷，大小上限看 YS MCP 設定與伺服器上限，內網與保留位址一律拒絕，轉址最多 3 次）；null＝移除。' ];
		$ids      = [ 'type' => 'array', 'items' => [ 'type' => 'integer', 'minimum' => 1 ], 'minItems' => 1, 'maxItems' => 20, 'description' => 'ID（1～20 個）。' ];
		$promo    = [ 'type' => 'string', 'enum' => [ 'coupon', 'discount', 'addon_campaign', 'credit_campaign', 'credit_rule', 'member_tier' ], 'description' => 'coupon 優惠券、discount 折扣活動、addon_campaign 加價購、credit_campaign 購物金活動、credit_rule 購物金事件規則、member_tier 會員等級。' ];
		$cid      = [ 'type' => 'integer', 'minimum' => 1, 'description' => 'YS CART 會員 ID。' ];
		$typed    = [
			'title'               => [ 'type' => 'string', 'maxLength' => 255 ],
			'slug'                => [ 'type' => 'string', 'maxLength' => 200 ],
			'description'         => [ 'type' => 'string', 'maxLength' => YSCartWriteTools::MAX_DESCRIPTION, 'description' => '商品描述（HTML；不收 script、style、iframe、事件屬性）。' ],
			'short_description'   => [ 'type' => 'string', 'maxLength' => YSCartWriteTools::MAX_SHORT_DESCRIPTION ],
			'sku'                 => [ 'type' => 'string', 'maxLength' => 100 ],
			'seo_title'           => [ 'type' => 'string', 'maxLength' => 255 ],
			'seo_description'     => [ 'type' => 'string', 'maxLength' => 500 ],
			'og_title'            => [ 'type' => 'string', 'maxLength' => 255 ],
			'og_description'      => [ 'type' => 'string', 'maxLength' => 500 ],
			'is_featured'         => [ 'type' => 'boolean' ],
			'sort_order'          => [ 'type' => 'integer' ],
			'low_stock_threshold' => [ 'type' => [ 'integer', 'string' ] ],
			'weight'              => [ 'type' => [ 'number', 'string' ] ],
			'is_virtual'          => [ 'type' => 'boolean' ],
			'no_coupon'           => [ 'type' => 'boolean', 'description' => '不能用優惠券。' ],
			'no_discount'         => [ 'type' => 'boolean', 'description' => '不參加折扣活動。' ],
			'no_credit'           => [ 'type' => 'boolean', 'description' => '不能用購物金折抵。' ],
			'category_ids'        => [ 'type' => 'array', 'items' => [ 'type' => 'integer', 'minimum' => 1 ], 'maxItems' => 50, 'description' => '分類 ID（整組取代；yscart-categories-list 查）。' ],
			'image'               => $image,
			'gallery'             => [ 'type' => 'array', 'maxItems' => 20, 'items' => $image, 'description' => '圖庫（整組取代，最多 20 張）。' ],
			'fields'              => $fields,
		];
		$variant  = [
			'type'       => 'object',
			'properties' => [
				'attributes'      => [ 'type' => 'object', 'description' => '屬性名 → 值（每個屬性都要給）。' ],
				'price'           => [ 'type' => [ 'number', 'string' ], 'description' => '不給＝用商品的價格（商品也沒有價格就不能新增）；要 0 元請寫明 0。' ],
				'sale_price'      => [ 'type' => [ 'number', 'string', 'null' ] ],
				'sale_price_from' => [ 'type' => [ 'string', 'null' ], 'description' => '特價開始 YYYY-MM-DD；特價開始、結束都不給＝特價立刻生效。' ],
				'sale_price_to'   => [ 'type' => [ 'string', 'null' ], 'description' => '特價結束 YYYY-MM-DD。' ],
				'sku'             => [ 'type' => 'string', 'maxLength' => 100 ],
				'stock_qty'       => [ 'type' => 'integer', 'minimum' => -1, 'description' => '-1＝不管理庫存。' ],
				'weight'          => [ 'type' => [ 'number', 'string', 'null' ] ],
				'cost_price'      => [ 'type' => [ 'number', 'string', 'null' ], 'description' => '成本；網站有開成本功能才能給。' ],
			],
			'required'   => [ 'attributes' ],
		];
		// 1.4.0：新增商品的屬性、改規格的 update 項目，product-create／product-variants-update 與批次上架共用。
		$attrs    = [
			'type'     => 'array',
			'maxItems' => 5,
			'items'    => [
				'type'       => 'object',
				'properties' => [
					'name'         => [ 'type' => 'string', 'maxLength' => 100 ],
					'values'       => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'maxLength' => 100 ], 'minItems' => 1, 'maxItems' => 50 ],
					'display_type' => [ 'type' => 'string', 'enum' => [ 'pill', 'select', 'color', 'image' ], 'default' => 'pill' ],
				],
				'required'   => [ 'name', 'values' ],
			],
		];
		$v_update = [
			'type'     => 'array',
			'maxItems' => 100,
			'items'    => [
				'type'       => 'object',
				'properties' => [
					'variant_id'      => [ 'type' => 'integer', 'minimum' => 1 ],
					'price'           => [ 'type' => [ 'number', 'string' ] ],
					'sale_price'      => [ 'type' => [ 'number', 'string', 'null' ] ],
					'cost_price'      => [ 'type' => [ 'number', 'string', 'null' ] ],
					'sku'             => [ 'type' => 'string', 'maxLength' => 100 ],
					'sale_price_from' => [ 'type' => [ 'string', 'null' ], 'description' => '特價開始 YYYY-MM-DD；null＝清除。' ],
					'sale_price_to'   => [ 'type' => [ 'string', 'null' ], 'description' => '特價結束 YYYY-MM-DD；null＝清除。' ],
					'weight'          => [ 'type' => [ 'number', 'string', 'null' ] ],
					'expected_price'  => [ 'type' => [ 'number', 'string' ] ],
				],
				'required'   => [ 'variant_id' ],
			],
		];

		$t = [];

		/* ── 通用表單讀取 ── */
		$t['admin-form-get'] = [
			'label'        => '讀取 YS CART 後台表單',
			'description'  => '讀一張 YS CART 後台表單的全部欄位與現值：商品（product）、訂單詳情的各張表單（order＋section）、會員（member），以及優惠券、折扣、加價購、購物金活動與規則、會員等級、分類、品牌。秘密欄位不回值、憑證遮蔽；訂單（section=address、customer_info）與會員的顧客個資預設遮蔽，要看才帶 include_pii=true。要改某筆資料前先用它看欄位名與現值，把現值放進寫入工具的 expected（遮過的不能放，也不能寫回）。id 給 0＝新增表單（看新增時有哪些欄位）。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj(
				[
					'kind'        => [ 'type' => 'string', 'enum' => [ 'product', 'order', 'member', 'coupon', 'discount', 'addon_campaign', 'credit_campaign', 'credit_rule', 'member_tier', 'category', 'brand' ] ],
					'id'          => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0 ],
					'section'     => [ 'type' => 'string', 'enum' => [ 'status', 'note', 'shipping', 'address', 'customer_info' ], 'description' => 'kind=order 時：哪一張表單。' ],
					'max_choices' => [ 'type' => 'integer', 'minimum' => 5, 'maximum' => 500, 'default' => 60, 'description' => '每個下拉選單最多列幾個選項。' ],
					'include_pii' => $pii, // 1.7.0
				],
				[ 'kind' ]
			),
			'execute'      => [ YSCartSettingsTools::class, 'form_get' ],
			'permission'   => [ YSCartSettingsTools::class, 'can_form' ],
		];

		/* ── 分類、品牌 ── */
		foreach ( [ 'category' => [ '商品分類', 'categories', 'category' ], 'brand' => [ '品牌', 'brands', 'brand' ] ] as $kind => [ $label, $plural, $one ] ) {
			$t[ $plural . '-list' ]  = [
				'label'        => '列出' . $label,
				'description'  => '列出 YS CART 的' . $label . '（ID、名稱、排序、啟用）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => $obj( [ 'search' => [ 'type' => 'string', 'maxLength' => 100 ], 'active' => [ 'type' => [ 'boolean', 'null' ] ] ] + $paging ),
				'execute'      => [ YSCartRecordTools::class, 'list_' . $plural ],
				'permission'   => [ YSCartRecordTools::class, 'can_' . $one ],
			];
			$t[ $one . '-save' ]     = [
				'label'        => '新增或修改' . $label,
				'description'  => '沒給 id＝新增（fields 是後台新增表單的欄位）；給 id＝修改，fields 只放要改的欄位，並把 yscart-admin-form-get 讀到的現值放進 expected。走 YS CART 後台的' . $label . '表單。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'manage_options',
				'input_schema' => $obj(
					[
						'id'       => [ 'type' => 'integer', 'minimum' => 1 ],
						'fields'   => $fields,
						'expected' => $expected,
					],
					[ 'fields' ]
				),
				'execute'      => [ YSCartRecordTools::class, 'save_' . $one ],
				'permission'   => [ YSCartRecordTools::class, 'can_' . $one ],
			];
			$t[ $one . '-delete' ]   = [
				'label'           => '刪除' . $label,
				'description'     => 'brand' === $kind
					? '刪除品牌（YS CART 後台的刪除連結；YS CART 的品牌刪除是停用保留：品牌改成停用、資料列留著，回 deactivated）。永遠要管理員核准。'
					: '刪除商品分類（YS CART 後台的刪除連結；YS CART 的分類刪除是停用保留：分類改成停用、商品移出這個分類（商品不刪）、子分類改掛到上一層，回 deactivated）。永遠要管理員核准。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'manage_options',
				'always_approval' => true,
				'input_schema'    => $obj( [ 'ids' => $ids ], [ 'ids' ] ),
				'execute'         => [ YSCartRecordTools::class, 'delete_' . $one ],
				'permission'      => [ YSCartRecordTools::class, 'can_' . $one ],
				'validate'        => [ YSCartRecordTools::class, 'validate_delete_' . $one ],
				'preview'         => [ YSCartRecordTools::class, 'preview_delete_' . $one ],
			];
		}

		/* ── 商品 ── */
		$t['product-create']          = [
			'label'        => '新增商品（草稿）',
			'description'  => '在 YS CART 新增商品，一律存成草稿（上架另外用 yscart-product-status-update）。可給價格、特價、庫存（stock_qty，-1＝不管理）、分類、主圖與圖庫（附件 ID 或圖片網址）、SEO。多規格商品 type=variable，給 attributes（[{name, values[]}]）與 variants（[{attributes:{屬性名:值}, price, sale_price, sku, stock_qty}]）。其他後台欄位放 fields。',
			'risk'         => YSAbilityPolicy::RISK_WRITE,
			'capability'   => 'manage_options',
			'input_schema' => $obj(
				[
					'type'            => [ 'type' => 'string', 'enum' => [ 'simple', 'variable' ], 'default' => 'simple', 'description' => '只建立一般（simple）或多規格（variable）商品；訂閱、數位、贈品類型請到 YS CART 後台建立。' ],
					'price'           => [ 'type' => [ 'number', 'string' ] ],
					'sale_price'      => [ 'type' => [ 'number', 'string', 'null' ] ],
					'sale_price_from' => [ 'type' => [ 'string', 'null' ], 'description' => '特價開始 YYYY-MM-DD；特價開始、結束都不給＝特價立刻生效。' ],
					'sale_price_to'   => [ 'type' => [ 'string', 'null' ], 'description' => '特價結束 YYYY-MM-DD。' ],
					'stock_qty'       => [ 'type' => 'integer', 'minimum' => -1 ],
					'attributes'      => $attrs,
					'variants'        => [ 'type' => 'array', 'maxItems' => 100, 'items' => $variant ],
				] + $typed,
				[ 'title' ]
			),
			'execute'      => [ YSCartProductTools::class, 'create' ],
			'validate'     => [ YSCartProductTools::class, 'validate_create' ],
			'permission'   => [ YSCartProductTools::class, 'can_create' ],
		];
		$t['product-update']          = [
			'label'        => '修改商品',
			'description'  => '修改 YS CART 商品：名稱、網址代稱、描述、SKU、分類、主圖與圖庫、SEO、重量、標記。fields 只收白名單裡的後台欄位：' . implode( '、', YSCartProductTools::UPDATE_FIELDS ) . '；其他欄位（訂閱、下載、稅別、贈品、加購、數位檔、可升級商品、物流方式、自訂 CSS、add-on 欄位等）一律拒絕，請到 YS CART 後台改。只改送來的欄位。要帶 yscart-product-get 的 expected_hash。價格用 product-price-update、規格用 product-variants-update、庫存用 product-stock-update（開始管理庫存用 manage_stock＋initial_stock）、上下架用 product-status-update。',
			'risk'         => YSAbilityPolicy::RISK_WRITE,
			'capability'   => 'manage_options',
			'input_schema' => $obj(
				[
					'product_id'    => $pid,
					'expected_hash' => $hash,
					'manage_stock'  => [ 'type' => 'boolean', 'description' => 'true＝開始管理庫存（要給 initial_stock）；false＝不管理（-1）。YS CART 3.0.5 起，開表單後庫存被訂單或別人改過時會保留現在的庫存、其他欄位照存：回 stock（applied=false、current、next_step），不算失敗，不要自動重送。' ],
					'initial_stock' => [ 'type' => 'integer', 'minimum' => 0 ],
				] + $typed,
				[ 'product_id', 'expected_hash' ]
			),
			'execute'      => [ YSCartProductTools::class, 'update' ],
			'validate'     => [ YSCartProductTools::class, 'validate_update' ],
			'permission'   => [ YSCartProductTools::class, 'can_edit' ],
		];
		$t['product-variants-update'] = [
			'label'           => '修改商品規格',
			'description'     => '多規格商品的規格：update 改既有規格的價格、特價、成本、SKU、特價期間、重量（可帶 expected_price）；add 新增規格（新的屬性值會自動補進屬性；可帶特價期間、重量、成本）；delete 刪除規格。走後台編輯頁同一張表單。影響顧客付的錢，永遠要管理員核准；預覽列出每個規格的改前改後。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'input_schema'    => $obj(
				[
					'product_id'    => $pid,
					'expected_hash' => $hash,
					'update'        => $v_update,
					'add'           => [ 'type' => 'array', 'maxItems' => 50, 'items' => $variant ],
					'delete'        => [ 'type' => 'array', 'maxItems' => 50, 'items' => [ 'type' => 'integer', 'minimum' => 1 ] ],
				],
				[ 'product_id', 'expected_hash' ]
			),
			'execute'         => [ YSCartProductTools::class, 'update_variants' ],
			'permission'      => [ YSCartProductTools::class, 'can_edit' ],
			'validate'        => [ YSCartProductTools::class, 'validate_variants' ],
			'preview'         => [ YSCartProductTools::class, 'preview_variants' ],
		];
		$t['product-stock-update']    = [
			'label'        => '調整商品庫存',
			'description'  => '加減庫存（mode=adjust，delta 正數加、負數減）或設成某數量（mode=set，quantity＋讀到的 expected_stock）。多規格商品要給 variant_id。用 YS CART 結帳同一組原子條件寫入，不會和同時間的下單互相覆蓋；不夠減就拒絕。沒在管理庫存的商品要先用 product-update 的 manage_stock。',
			'risk'         => YSAbilityPolicy::RISK_WRITE,
			'capability'   => 'manage_options',
			'input_schema' => $obj(
				[
					'product_id'     => $pid,
					'variant_id'     => [ 'type' => 'integer', 'minimum' => 1 ],
					'mode'           => [ 'type' => 'string', 'enum' => [ 'adjust', 'set' ], 'default' => 'adjust' ],
					'delta'          => [ 'type' => 'integer', 'minimum' => -YSCartProductTools::STOCK_DELTA_MAX, 'maximum' => YSCartProductTools::STOCK_DELTA_MAX ],
					'quantity'       => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => YSCartProductTools::STOCK_QUANTITY_MAX ],
					'expected_stock' => [ 'type' => 'integer', 'minimum' => 0 ],
				],
				[ 'product_id' ]
			),
			'execute'      => [ YSCartProductTools::class, 'update_stock' ],
			'permission'   => [ YSCartProductTools::class, 'can_edit' ],
		];
		$t['product-status-update']   = [
			'label'        => '商品上架或下架',
			'description'   => '把商品上架（publish）或改回草稿（draft），走商品列表的批次動作（YS CART 的上架檢查照常跑）。上架一律要管理員核准（預覽列出價格、特價與各規格價格）；改回草稿照授權。',
			'risk'          => YSAbilityPolicy::RISK_WRITE,
			'capability'    => 'manage_options',
			'input_schema'  => $obj( [ 'product_id' => $pid, 'status' => [ 'type' => 'string', 'enum' => [ 'publish', 'draft' ] ] ], [ 'product_id', 'status' ] ),
			'execute'       => [ YSCartProductTools::class, 'update_status' ],
			'permission'    => [ YSCartProductTools::class, 'can_edit' ],
			'validate'      => [ YSCartProductTools::class, 'validate_status' ],
			'preview'       => [ YSCartProductTools::class, 'preview_status' ],
			'approval_when' => [ YSCartProductTools::class, 'status_approval_when' ],
		];
		$t['product-duplicate']       = [
			'label'        => '複製商品',
			'description'  => '用 YS CART 後台的「複製」複製一個商品（新商品是草稿）。',
			'risk'         => YSAbilityPolicy::RISK_WRITE,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [ 'product_id' => $pid ], [ 'product_id' ] ),
			'execute'      => [ YSCartProductTools::class, 'duplicate' ],
			'permission'   => [ YSCartProductTools::class, 'can_edit' ],
		];
		$t['product-trash']           = [
			'label'           => '商品移到垃圾桶',
			'description'     => '把商品移到垃圾桶（前台看不到、不能買；可以用 product-restore 還原）。永遠要管理員核准。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'input_schema'    => $obj( [ 'product_id' => $pid ], [ 'product_id' ] ),
			'execute'         => [ YSCartProductTools::class, 'trash' ],
			'permission'      => [ YSCartProductTools::class, 'can_edit' ],
			'validate'        => [ YSCartProductTools::class, 'validate_trash' ],
			'preview'         => [ YSCartProductTools::class, 'preview_trash' ],
		];
		$t['product-restore']         = [
			'label'        => '從垃圾桶還原商品',
			'description'  => '把垃圾桶裡的商品還原（YS CART 還原後的狀態照它的規則）。',
			'risk'         => YSAbilityPolicy::RISK_WRITE,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [ 'product_id' => $pid ], [ 'product_id' ] ),
			'execute'      => [ YSCartProductTools::class, 'restore' ],
			'permission'   => [ YSCartProductTools::class, 'can_edit' ],
		];
		$t['product-delete']          = [
			'label'           => '永久刪除商品',
			'description'     => '永久刪除垃圾桶裡的商品（YS CART 只准刪垃圾桶裡的；有訂單的商品 YS CART 可能拒絕）。不能復原，永遠要管理員核准。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'input_schema'    => $obj( [ 'product_id' => $pid ], [ 'product_id' ] ),
			'execute'         => [ YSCartProductTools::class, 'delete' ],
			'permission'      => [ YSCartProductTools::class, 'can_edit' ],
			'validate'        => [ YSCartProductTools::class, 'validate_delete' ],
			'preview'         => [ YSCartProductTools::class, 'preview_delete' ],
		];

		/* ── 訂單 ── */
		$order_only = $obj( [ 'order_id' => $order_id ], [ 'order_id' ] );
		$t['order-status-update']   = [
			'label'           => '修改訂單狀態',
			'description'     => '用訂單詳情頁的狀態表單改狀態（YS CART 的狀態守門、庫存回補、購物金、優惠券、數位內容、發票、物流與 add-on 動作照常跑）。要帶讀到的 expected_status。預覽列出會寄給顧客的信與會觸發的動作。沒有付款紀錄的訂單改成處理中、待出貨、已出貨、已完成會被當成已付款（觸發購物金回饋、佣金、數位內容、自動開發票、自動建物流單），要先跟使用者確認收到款項並帶 confirm_unpaid: true，否則直接拒絕。不提供「已退款」與退款；已收款的訂單不能直接改成取消、付款失敗、逾時（會直接拒絕，請店家在後台按「取消訂單…」處理款項）。貨到付款、門市自取付款的訂單完成才算收到錢，之前可以直接取消。有一筆付款還沒有結果、或要店家自己在後台勾選確認的（顧客回報過轉帳、收過錢的「訂單異常」改回待付款…），會直接拒絕並說明去哪裡處理：把原因轉告使用者，不要重試。永遠要管理員核准。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'input_schema'    => $obj(
				[
					'order_id'        => $order_id,
					'status'          => [ 'type' => 'string', 'enum' => YSCartOrderTools::TARGETS ],
					'expected_status' => [ 'type' => 'string', 'maxLength' => 32, 'description' => '目前的狀態（yscart-order-get 的 status）。' ],
					'confirm_unpaid'  => [ 'type' => 'boolean', 'description' => '訂單沒有付款紀錄、卻要改成處理中／待出貨／已出貨／已完成時，確認真的收到款項才給 true。' ],
				],
				[ 'order_id', 'status', 'expected_status' ]
			),
			'execute'         => [ YSCartOrderTools::class, 'update_status' ],
			'permission'      => [ YSCartOrderTools::class, 'can_edit' ],
			'validate'        => [ YSCartOrderTools::class, 'validate_status' ],
			'preview'         => [ YSCartOrderTools::class, 'preview_status' ],
		];
		$t['order-note-add']        = [
			'label'        => '新增訂單備註',
			'description'  => '在訂單加一則管理員備註（後台詳情頁的備註表單；顧客看不到）。寫完會讀回訂單確認，讀回沒有這則備註就照實回報失敗（不重試）。YS CART 3.0.1～3.0.3 後台備註欄位有缺陷（表單欄位名和資料表欄位不一致，後台顯示已新增但沒存進去），若讀回失敗代表 YS CART 尚未修正。',
			'risk'         => YSAbilityPolicy::RISK_WRITE,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [ 'order_id' => $order_id, 'note' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 2000 ] ], [ 'order_id', 'note' ] ),
			'execute'      => [ YSCartOrderTools::class, 'add_note' ],
			'permission'   => [ YSCartOrderTools::class, 'can_edit' ],
			'validate'     => [ YSCartOrderTools::class, 'validate_note' ],
		];
		$t['order-tracking-update'] = [
			'label'           => '設定訂單物流追蹤號',
			'description'     => '設定手動出貨的物流商與追蹤號（後台詳情頁的手動出貨表單；不改訂單狀態、不向物流商建單）。',
			'risk'            => YSAbilityPolicy::RISK_WRITE,
			'capability'      => 'manage_options',
			'input_schema'    => $obj(
				[
					'order_id'        => $order_id,
					'tracking_number' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 100 ],
					'carrier'         => [ 'type' => 'string', 'maxLength' => 100, 'description' => '物流商名稱。' ],
				],
				[ 'order_id', 'tracking_number' ]
			),
			'execute'         => [ YSCartOrderTools::class, 'update_tracking' ],
			'permission'      => [ YSCartOrderTools::class, 'can_edit' ],
			'validate'        => [ YSCartOrderTools::class, 'validate_tracking' ],
			'customer_facing' => true, // 0.3.0-beta.10：追蹤號顧客的訂單頁與出貨信看得到。
		];
		$t['order-customer-update'] = [
			'label'           => '修改訂單帳單或收件資料',
			'description'     => '修改訂單的帳單與收件欄位（billing_*、shipping_*；後台詳情頁的地址表單）。欄位名用 yscart-admin-form-get kind=order section=address 查；那裡的內容預設遮蔽，遮過的字（王＊＊）不能寫回，要照現在的內容改時先帶 include_pii=true 重讀。已付款或已出貨的訂單，或改收件人、姓名、email、電話（未付款也一樣），一律要管理員核准（預覽列出每個欄位改前改後）。',
			'risk'            => YSAbilityPolicy::RISK_WRITE,
			'capability'      => 'manage_options',
			'input_schema'    => $obj( [ 'order_id' => $order_id, 'fields' => $fields ], [ 'order_id', 'fields' ] ),
			'execute'         => [ YSCartOrderTools::class, 'update_customer' ],
			'permission'      => [ YSCartOrderTools::class, 'can_edit' ],
			'validate'        => [ YSCartOrderTools::class, 'validate_customer' ],
			'preview'         => [ YSCartOrderTools::class, 'preview_customer' ],
			'approval_when'   => [ YSCartOrderTools::class, 'customer_approval_when' ],
			'customer_facing' => true, // 0.3.0-beta.10：帳單收件資料顧客的訂單頁與信件看得到。
		];
		foreach (
			[
				'order-shipment-create' => [ '建立物流單', '向物流商建立託運單並取號（YS CART 後台的建立物流單；會產生真實的託運單）。永遠要管理員核准。', 'create_shipment', 'preview_shipment', [] ],
				'order-trash'           => [ '訂單移到垃圾桶', '把訂單移到垃圾桶。移進去之後不能還原，只能再永久刪除；只是不出貨請改用 yscart-order-status-update 改成已取消。還沒收到錢的訂單 YS CART 會先取消（補回庫存）再移入；錢還沒退的、有款項要店家自己核對的不收。「訂單異常」YS CART 3.0.6 起沒有還沒退的錢就收，更早的版本不收。不收的會說明原因。永遠要管理員核准。', 'trash', 'preview_trash', [] ],
				'order-delete'          => [ '永久刪除訂單', '永久刪除垃圾桶裡的訂單（YS CART 只准刪垃圾桶裡的）。還有款項要店家確認的、繳費代碼還沒到期的，YS CART 3.0.6 起不能從這裡刪，會說明原因。不能復原，永遠要管理員核准。', 'delete', 'preview_delete', [] ],
				'order-invoice-issue'   => [ '開立電子發票', '為訂單開立電子發票（YS CART 後台的補開發票；會向發票服務開立真實發票）。作廢不提供。永遠要管理員核准。', 'issue_invoice', 'preview_invoice_issue', [ 'provider_id' => [ 'type' => 'string', 'maxLength' => 50, 'description' => '發票服務代碼（不給＝用預設）。' ] ] ],
			] as $name => [ $label, $desc, $exec, $prev, $extra ]
		) {
			$t[ $name ] = [
				'label'           => $label,
				'description'     => $desc,
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'manage_options',
				'always_approval' => true,
				'input_schema'    => [] === $extra ? $order_only : $obj( [ 'order_id' => $order_id ] + $extra, [ 'order_id' ] ),
				'execute'         => [ YSCartOrderTools::class, $exec ],
				'permission'      => [ YSCartOrderTools::class, 'order-invoice-issue' === $name ? 'can_invoice' : 'can_edit' ],
				'validate'        => [ YSCartOrderTools::class, [ 'order-trash' => 'validate_trash', 'order-delete' => 'validate_delete' ][ $name ] ?? 'validate_order_exists' ],
				'preview'         => [ YSCartOrderTools::class, $prev ],
			];
		}
		$t['invoice-refresh']       = [
			'label'        => '重查發票狀態',
			'description'  => '向電子發票服務查詢一張發票的最新狀態並更新本地紀錄（YS CART 後台的重新整理；不開立、不作廢）。',
			'risk'         => YSAbilityPolicy::RISK_WRITE,
			'capability'   => 'manage_options',
			'idempotent'   => true,
			'input_schema' => $obj( [ 'invoice_id' => [ 'type' => 'integer', 'minimum' => 1 ] ], [ 'invoice_id' ] ),
			'execute'      => [ YSCartOrderTools::class, 'refresh_invoice' ],
			'permission'   => [ YSCartOrderTools::class, 'can_invoice' ],
		];

		/* ── 會員 ── */
		$t['customers-list']           = [
			'label'        => '列出 YS CART 會員',
			'description'  => '列出會員（YS CART 後台會員列表的資料）：可用關鍵字、等級篩選。姓名、Email、電話遮蔽；完整資料用 yscart-customer-get include_pii=true。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [ 'search' => [ 'type' => 'string', 'maxLength' => 100 ], 'tier_id' => [ 'type' => 'integer', 'minimum' => 0 ] ] + $paging ),
			'execute'      => [ YSCartCustomerTools::class, 'list' ],
			'permission'   => [ YSCartCustomerTools::class, 'can' ],
		];
		$t['customer-birthday-update'] = [
			'label'           => '修改會員生日',
			'description'     => '修改會員生日（後台會員詳情頁的生日表單；YS CART 要求修改原因）。birthday 空字串＝清除。生日會連動生日購物金，永遠要管理員核准。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'input_schema'    => $obj(
				[
					'customer_id'       => $cid,
					'birthday'          => [ 'type' => 'string', 'maxLength' => 10, 'description' => 'YYYY-MM-DD；空字串＝清除。' ],
					'reason'            => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 500 ],
					'expected_birthday' => [ 'type' => [ 'string', 'null' ], 'description' => '（選填）讀到的現值；不同就拒絕。讀取時生日預設遮蔽，要帶 include_pii=true 才有。' ],
				],
				[ 'customer_id', 'birthday', 'reason' ]
			),
			'execute'         => [ YSCartCustomerTools::class, 'update_birthday' ],
			'permission'      => [ YSCartCustomerTools::class, 'can' ],
			'validate'        => [ YSCartCustomerTools::class, 'validate_birthday' ],
			'preview'         => [ YSCartCustomerTools::class, 'preview_birthday' ],
		];
		$t['customer-tier-assign']     = [
			'label'           => '指派會員等級',
			'description'     => '手動指派會員等級（YS CART 後台的改等級；會連動全站折扣、生日購物金等權益）。expected_tier_id 是讀到的現在等級。有給 expiry_mode 時要給 reason。永遠要管理員核准。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'input_schema'    => $obj(
				[
					'customer_id'      => $cid,
					'tier_id'          => [ 'type' => 'integer', 'minimum' => 1, 'description' => '等級 ID（yscart-promotions-list kind=member_tier）。' ],
					'expected_tier_id' => [ 'type' => 'integer', 'minimum' => 0 ],
					'expiry_mode'      => [ 'type' => 'string', 'enum' => [ 'tier_default', 'permanent', 'custom' ] ],
					'expires_at'       => [ 'type' => 'string', 'maxLength' => 10 ],
					'reason'           => [ 'type' => 'string', 'maxLength' => 500 ],
				],
				[ 'customer_id', 'tier_id' ]
			),
			'execute'         => [ YSCartCustomerTools::class, 'assign_tier' ],
			'permission'      => [ YSCartCustomerTools::class, 'can' ],
			'validate'        => [ YSCartCustomerTools::class, 'validate_tier' ],
			'preview'         => [ YSCartCustomerTools::class, 'preview_tier' ],
		];
		$t['customer-credit-ledger']   = [
			'label'        => '讀取會員購物金明細',
			'description'  => '會員的購物金異動明細與可用餘額（唯讀）。發放、扣回、調整購物金不提供。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [ 'customer_id' => $cid ] + $paging, [ 'customer_id' ] ),
			'execute'      => [ YSCartCustomerTools::class, 'credit_ledger' ],
			'permission'   => [ YSCartCustomerTools::class, 'can' ],
		];

		/* ── 優惠促銷、會員等級 ── */
		$t['promotions-list']      = [
			'label'        => '列出優惠與會員等級',
			'description'  => '列出優惠券、折扣活動、加價購、購物金活動、購物金事件規則或會員等級（直接讀 YS CART 的資料表，唯讀）。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [ 'kind' => $promo, 'active' => [ 'type' => [ 'boolean', 'null' ] ], 'search' => [ 'type' => 'string', 'maxLength' => 100 ] ] + $paging, [ 'kind' ] ),
			'execute'      => [ YSCartRecordTools::class, 'list' ],
			'permission'   => [ YSCartRecordTools::class, 'can' ],
		];
		$t['promotion-create']     = [
			'label'        => '建立優惠（停用狀態）',
			'description'  => '用 YS CART 後台的新增表單建立優惠券、折扣、加價購、購物金活動或規則、會員等級。建立時一律停用（不准帶啟用欄位）；確認內容後用 yscart-promotion-set-active 啟用（要核准）。fields 的欄位名用 yscart-admin-form-get（id=0）查，要核准時一定要先讀過（核准單上的欄位名稱從那裡來）；規則列的佔位字（__i__ 等）換成新索引。選的類型用不到的欄位不要給，會被擋下。',
			'risk'         => YSAbilityPolicy::RISK_WRITE,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [ 'kind' => $promo, 'fields' => $fields ], [ 'kind', 'fields' ] ),
			'execute'      => [ YSCartRecordTools::class, 'create' ],
			'permission'   => [ YSCartRecordTools::class, 'can' ],
			'validate'     => [ YSCartRecordTools::class, 'validate_create' ],
			'preview'      => [ YSCartRecordTools::class, 'preview_create' ],
		];
		$t['promotion-update']     = [
			'label'           => '修改優惠',
			'description'     => '修改優惠或會員等級的內容（金額、條件、期間、適用範圍…）；changes 只放要改的欄位，expected 放 yscart-admin-form-get 讀到的現值（一定要先讀過那一筆）。現在的類型用不到的欄位不能改，要改就在同一次把類型一起改。啟用停用用 promotion-set-active。永遠要管理員核准，預覽列出前後值。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'input_schema'    => $obj( [ 'kind' => $promo, 'id' => [ 'type' => 'integer', 'minimum' => 1 ], 'changes' => $changes, 'expected' => $expected ], [ 'kind', 'id', 'changes', 'expected' ] ),
			'execute'         => [ YSCartRecordTools::class, 'update' ],
			'permission'      => [ YSCartRecordTools::class, 'can' ],
			'validate'        => [ YSCartRecordTools::class, 'validate_update' ],
			'preview'         => [ YSCartRecordTools::class, 'preview_update' ],
		];
		$t['promotion-set-active'] = [
			'label'           => '啟用或停用優惠',
			'description'     => '啟用或停用優惠（列表的批次動作，或該筆的編輯表單）。啟用後會立刻影響結帳金額，永遠要管理員核准。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'input_schema'    => $obj( [ 'kind' => $promo, 'ids' => $ids, 'active' => [ 'type' => 'boolean' ] ], [ 'kind', 'ids', 'active' ] ),
			'execute'         => [ YSCartRecordTools::class, 'set_active' ],
			'permission'      => [ YSCartRecordTools::class, 'can' ],
			'validate'        => [ YSCartRecordTools::class, 'validate_bulk' ],
			'preview'         => [ YSCartRecordTools::class, 'preview_set_active' ],
		];
		$t['promotion-delete']     = [
			'label'           => '刪除優惠',
			'description'     => '刪除優惠（YS CART 後台的刪除；會員等級沒有刪除，可以停用）。已用過的優惠，歷史訂單不受影響。永遠要管理員核准。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'input_schema'    => $obj( [ 'kind' => $promo, 'ids' => $ids ], [ 'kind', 'ids' ] ),
			'execute'         => [ YSCartRecordTools::class, 'delete' ],
			'permission'      => [ YSCartRecordTools::class, 'can' ],
			'validate'        => [ YSCartRecordTools::class, 'validate_bulk' ],
			'preview'         => [ YSCartRecordTools::class, 'preview_delete' ],
		];

		/* ── 設定 ── */
		$section = [ 'type' => 'string', 'maxLength' => 60, 'description' => '區塊代碼（yscart-settings-sections）。' ];
		$tab     = [ 'type' => 'string', 'maxLength' => 40, 'description' => '分頁（區塊列表標 tabs 的才用；有哪些看 settings-get 回傳的 tabs，不帶就是第一個分頁）。' ];
		$item    = [ 'type' => 'string', 'maxLength' => 100, 'description' => '哪一筆（區塊列表有 item 的才用，例如哪一封信、哪一個 Webhook）；settings-get 不帶 item 會列出有哪些。' ];
		$t['settings-sections'] = [
			'label'        => '列出 YS CART 設定區塊',
			'description'  => '列出這個網站的 YS CART 設定區塊，每個區塊就是一個後台設定頁：供應商總開關（providers、invoice_providers）、通知信開關、商店設定各分頁、金流設置、物流設置、各家金流、物流、發票的設定、頁面對應、Webhook、社群登入、配色，以及附加外掛的設定。available=false 是供應商總開關還沒打開。不能經 MCP 做的寫在 not_open。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [] ),
			'execute'      => [ YSCartSettingsTools::class, 'sections' ],
			'permission'   => [ YSCartSettingsTools::class, 'can' ],
		];
		$t['settings-get']      = [
			'label'        => '讀取 YS CART 設定',
			'description'  => '讀一個設定區塊：每個欄位的名稱、現值、選項、限制、能不能改，還沒填的欄位（not_filled）、可以新增或刪掉的列（can_add、rows）、要拿去登記的網址（callback_urls）與後台網址（page_url）。金鑰與密碼只回填了沒有（filled），商店代號與帳號遮到剩後 4 碼，都不能改；請把 page_url 給使用者，請他自己填。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [ 'section' => $section, 'tab' => $tab, 'item' => $item, 'max_choices' => [ 'type' => 'integer', 'minimum' => 5, 'maximum' => 500, 'default' => 60, 'description' => '每個欄位最多列幾個選項。' ] ], [ 'section' ] ),
			'execute'      => [ YSCartSettingsTools::class, 'get' ],
			'permission'   => [ YSCartSettingsTools::class, 'can' ],
		];
		$t['settings-update']   = [
			'label'           => '修改 YS CART 設定',
			'description'     => '改一個設定區塊。先用 settings-get 讀（section、tab、item 要一樣），changes 只放要改的欄位，expected 放讀到的現值；用後台自己的設定表單送出，送出後讀回比對。可以新增一列（欄位名照 can_add，編號寫 new1）、刪掉一列（remove_rows）、新增一筆（item=new，區塊列表的 item 有寫才可以）。金鑰、密碼、商店代號、收款帳號不能改。永遠要管理員核准，核准單會寫每一項從什麼改成什麼、顧客會看到什麼不同。',
			'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
			'capability'      => 'manage_options',
			'always_approval' => true,
			'reversible'      => true,
			'input_schema'    => $obj(
				[
					'section'     => $section,
					'tab'         => $tab,
					'item'        => $item,
					'changes'     => $changes,
					'expected'    => [ 'type' => 'object', 'description' => '每個要改的欄位讀到的現值（settings-get 回傳的 value 原樣抄過來）；送出時後台現值不同就不送。新增的列、新增的一筆不用。' ],
					'remove_rows' => [
						'type'        => 'array',
						'maxItems'    => 20,
						'description' => '要刪掉的列，照 settings-get 回傳的 rows 原樣抄。',
						'items'       => $obj(
							[
								'row'     => [ 'type' => 'string', 'maxLength' => 200 ],
								'content' => [ 'type' => 'string', 'maxLength' => 1000 ],
							],
							[ 'row', 'content' ]
						),
					],
				],
				[ 'section' ]
			),
			'execute'         => [ YSCartSettingsTools::class, 'update' ],
			'permission'      => [ YSCartSettingsTools::class, 'can' ],
			'validate'        => [ YSCartSettingsTools::class, 'validate_update' ],
			'preview'         => [ YSCartSettingsTools::class, 'preview_update' ],
		];

		/* ── 商品頁籤（YS CART 3.0.2） ── */
		if ( YSCartTabTools::available() ) {
			$content = [ 'type' => 'string', 'maxLength' => YSCartTabTools::MAX_CONTENT, 'description' => '頁籤內容（HTML；不收 script、style 標籤、iframe 等嵌入、事件屬性、javascript: 網址；其他照 WordPress 的 wp_kses_post 過濾）。' ];
			$title   = [ 'type' => 'string', 'minLength' => 1, 'maxLength' => YSCartTabTools::MAX_TITLE, 'description' => '頁籤名稱（1～255 字，純文字）。' ];
			// 1.4.0：單件商品頁籤的參數，product-tabs-update 與批次上架（每列的 tabs）共用。
			$tab_custom  = [
				'type'        => 'array',
				'maxItems'    => YSCartTabTools::MAX_CUSTOM,
				'items'       => [
					'type'                 => 'object',
					'properties'           => [
						'title'   => $title,
						'content' => $content,
						'active'  => [ 'type' => 'boolean', 'default' => true ],
					],
					'required'             => [ 'title' ],
					'additionalProperties' => false,
				],
				'description' => '這件商品自己的頁籤（整組取代）。',
			];
			$tab_globals = [
				'type'                 => 'object',
				'additionalProperties' => [
					'type'                 => 'object',
					'properties'           => [
						'mode'    => [ 'type' => 'string', 'enum' => [ 'show', 'hide', 'override' ] ],
						'title'   => $title,
						'content' => $content,
						'active'  => [ 'type' => 'boolean' ],
					],
					'required'             => [ 'mode' ],
					'additionalProperties' => false,
				],
				'description'          => '全域頁籤 id → 這件商品的狀態（只放要改的）。',
			];
			$tab_desc    = [ 'type' => 'boolean', 'description' => '這件商品要不要顯示「商品描述」。' ];
			$tab_base    = [ 'type' => 'string', 'pattern' => '^ystb1:[0-9a-f]{64}$', 'description' => 'yscart-product-tabs-get 回傳的 baseline（樂觀鎖）。' ];
			$t['global-tabs-get']    = [
				'label'        => '讀取全站商品頁籤',
				'description'  => '讀商店設定「商品頁籤」分頁：商品頁的頁籤順序（商品描述 d、每件商品自己的頁籤 p、全域頁籤 g{id}）、每個全域頁籤的名稱、內容、套用範圍（全部商品或指定分類）、開關，以及寫入工具要用的 hash。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => $obj( [] ),
				'execute'      => [ YSCartTabTools::class, 'global_get' ],
				'permission'   => [ YSCartTabTools::class, 'can_global' ],
			];
			$t['global-tabs-update'] = [
				'label'           => '修改全站商品頁籤',
				'description'     => '整份更新商品頁的頁籤順序與全域頁籤：tabs 照新順序列出每一列（{key: d｜p｜g{id}, …要改的欄位}；新增用 {key: "new", title, content, apply_to, categories, active}），要刪的全域頁籤 id 放 delete；每個現有的列都要出現在 tabs 或 delete，商品描述與每件商品自己的頁籤是固定項目、不能刪。全域頁籤最多 30 個。用 YS CART 後台的設定表單送出，送出後讀回比對。會改變所有商品頁，永遠要管理員核准；預覽列出順序與每一列的改前改後。要帶 yscart-global-tabs-get 的 expected_hash。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'manage_options',
				'always_approval' => true,
				'input_schema'    => $obj(
					[
						'tabs'          => [
							'type'     => 'array',
							'minItems' => 2,
							'maxItems' => YSCartTabTools::MAX_GLOBAL + 2,
							'items'    => [
								'type'                 => 'object',
								'properties'           => [
									'key'        => [ 'type' => 'string', 'maxLength' => 16, 'description' => 'd、p、g{id}（yscart-global-tabs-get 的 key），或 new＝新增。' ],
									'title'      => $title,
									'content'    => $content,
									'apply_to'   => [ 'type' => 'string', 'enum' => [ 'all', 'categories' ], 'description' => 'all＝全部商品；categories＝指定分類（含子分類）。' ],
									'categories' => [ 'type' => 'array', 'items' => [ 'type' => 'integer', 'minimum' => 1 ], 'maxItems' => 200, 'description' => '分類 ID（apply_to=categories 時必填；yscart-categories-list 查）。' ],
									'active'     => [ 'type' => 'boolean', 'description' => '顯示與否（商品描述的 active＝全站開關）。' ],
								],
								'required'             => [ 'key' ],
								'additionalProperties' => false,
							],
							'description' => '新的整份順序。',
						],
						'delete'        => [ 'type' => 'array', 'items' => [ 'type' => 'integer', 'minimum' => 1 ], 'maxItems' => YSCartTabTools::MAX_GLOBAL, 'description' => '要刪除的全域頁籤 id。' ],
						'expected_hash' => [ 'type' => 'string', 'minLength' => 32, 'maxLength' => 32, 'description' => 'yscart-global-tabs-get 回傳的 hash（樂觀鎖）。' ],
					],
					[ 'tabs', 'expected_hash' ]
				),
				'execute'         => [ YSCartTabTools::class, 'global_update' ],
				'permission'      => [ YSCartTabTools::class, 'can_global' ],
				'validate'        => [ YSCartTabTools::class, 'validate_global_update' ],
				'preview'         => [ YSCartTabTools::class, 'preview_global_update' ],
			];
			$t['product-tabs-get']    = [
				'label'        => '讀取商品頁籤',
				'description'  => '讀一件商品的頁籤：這件商品自己的頁籤（custom）、每個全域頁籤在這件商品的狀態（show 照全站設定、hide 不顯示、override 改用自己的標題與內容）、這件商品要不要顯示「商品描述」，以及寫入工具要用的 baseline。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => $obj( [ 'product_id' => $pid ], [ 'product_id' ] ),
				'execute'      => [ YSCartTabTools::class, 'product_get' ],
				'permission'   => [ YSCartTabTools::class, 'can_product' ],
			];
			$t['product-tabs-update'] = [
				'label'        => '修改商品頁籤',
				'description'  => '改一件商品的頁籤：custom 整組取代這件商品自己的頁籤（[{title, content, active}]，照順序，最多 20 個；空陣列＝全部刪除）；globals 是全域頁籤 id → {mode: show｜hide｜override, title, content, active}，只放要改的；description_active 改這件商品要不要顯示「商品描述」。沒給的部分照舊。用 YS CART 後台的商品編輯表單送出（商品其他欄位原樣送回），送出後讀回比對。要帶 yscart-product-tabs-get 的 expected_baseline。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'manage_options',
				'input_schema' => $obj(
					[
						'product_id'         => $pid,
						'custom'             => $tab_custom,
						'globals'            => $tab_globals,
						'description_active' => $tab_desc,
						'expected_baseline'  => $tab_base,
					],
					[ 'product_id', 'expected_baseline' ]
				),
				'execute'      => [ YSCartTabTools::class, 'product_update' ],
				'permission'   => [ YSCartTabTools::class, 'can_product' ],
				'validate'     => [ YSCartTabTools::class, 'validate_product_update' ],
				'preview'      => [ YSCartTabTools::class, 'preview_product_update' ],
			];
		}

		/* ── 批次上架（1.4.0） ── */
		$row = [
			'product_id'      => array_merge( $pid, [ 'description' => 'match_by=id 時：要更新的商品 ID；不給＝新增。match_by=sku 時不收。' ] ),
			'type'            => [ 'type' => 'string', 'enum' => [ 'simple', 'variable' ], 'description' => '新增時：simple（一般，預設）或 variable（多規格）。更新時不收。' ],
			'price'           => [ 'type' => [ 'number', 'string' ], 'description' => '原價（新台幣整數元；美元可到分）。改既有商品的價格會讓這批只限網站管理員核准。' ],
			'sale_price'      => [ 'type' => [ 'number', 'string', 'null' ], 'description' => '特價；null＝取消特價（更新時）。' ],
			'sale_price_from' => [ 'type' => [ 'string', 'null' ], 'description' => '特價開始 YYYY-MM-DD；null＝清除。' ],
			'sale_price_to'   => [ 'type' => [ 'string', 'null' ], 'description' => '特價結束 YYYY-MM-DD；null＝清除。' ],
			'stock_qty'       => [ 'type' => 'integer', 'minimum' => -1, 'description' => '新增時的庫存（-1＝不管理）。更新時用 stock。' ],
			'attributes'      => $attrs + [ 'description' => '新增多規格商品時：[{name, values[]}]。' ],
			'variants'        => [ 'type' => 'array', 'maxItems' => 100, 'items' => $variant, 'description' => '新增多規格商品時：[{attributes:{屬性名:值}, price, sale_price, sale_price_from, sale_price_to, sku, stock_qty, weight, cost_price}]。' ],
			'status'          => [ 'type' => 'string', 'enum' => [ 'draft', 'publish' ], 'description' => 'draft＝草稿（新增預設）；publish＝上架（一律要核准）。更新時不給＝狀態不變。' ],
			'expected_hash'   => array_merge( $hash, [ 'description' => '更新既有商品時必帶：yscart-products-import-preview 或 yscart-product-get 回的 hash。' ] ),
			'manage_stock'    => [ 'type' => 'boolean', 'description' => '更新時：true＝開始管理庫存（要給 initial_stock）；false＝不管理（-1）。' ],
			'initial_stock'   => [ 'type' => 'integer', 'minimum' => 0 ],
			'variant_changes' => [
				'type'                 => 'object',
				'properties'           => [
					'update' => $v_update,
					'add'    => [ 'type' => 'array', 'maxItems' => 50, 'items' => $variant ],
					'delete' => [ 'type' => 'array', 'maxItems' => 50, 'items' => [ 'type' => 'integer', 'minimum' => 1 ] ],
				],
				'additionalProperties' => false,
				'description'          => '更新多規格商品的規格（和 yscart-product-variants-update 相同）；會讓這批只限網站管理員核准。',
			],
			'stock'           => [
				'type'        => 'array',
				'maxItems'    => 100,
				'items'       => [
					'type'                 => 'object',
					'properties'           => [
						'variant_id'     => [ 'type' => 'integer', 'minimum' => 1 ],
						'mode'           => [ 'type' => 'string', 'enum' => [ 'adjust', 'set' ], 'default' => 'adjust' ],
						'delta'          => [ 'type' => 'integer', 'minimum' => -100000, 'maximum' => 100000 ],
						'quantity'       => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 10000000 ],
						'expected_stock' => [ 'type' => 'integer', 'minimum' => 0 ],
					],
					'additionalProperties' => false,
				],
				'description' => '更新時調庫存（和 yscart-product-stock-update 相同；多規格給 variant_id，每個商品或規格一列只能一項）。',
			],
		] + $typed;
		if ( YSCartTabTools::available() ) {
			$row['tabs'] = [
				'type'                 => 'object',
				'properties'           => [
					'custom'             => $tab_custom,
					'globals'            => $tab_globals,
					'description_active' => $tab_desc,
					'expected_baseline'  => array_merge( $tab_base, [ 'description' => '更新既有商品的頁籤時必帶：預覽或 yscart-product-tabs-get 回的 baseline。新增時不給。' ] ),
				],
				'additionalProperties' => false,
				'description'          => '這件商品的頁籤（和 yscart-product-tabs-update 相同的規則；新增商品時和商品一起送出）。',
			];
		}
		$import = [
			'type'                 => 'object',
			'properties'           => [
				'match_by'    => [ 'type' => 'string', 'enum' => [ 'sku', 'id' ], 'default' => 'sku', 'description' => 'sku（預設）＝用每列的 sku 找既有商品；id＝用每列的 product_id。找不到就新增。' ],
				'on_existing' => [ 'type' => 'string', 'enum' => [ 'skip', 'update' ], 'default' => 'skip', 'description' => '對到既有商品時：skip（預設）＝略過不寫；update＝更新。' ],
				'rows'        => [
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => YSCartImportPlanner::MAX_ROWS,
					'items'    => [
						'type'                 => 'object',
						'properties'           => $row,
						'additionalProperties' => false,
					],
				],
			],
			'required'             => [ 'rows' ],
			'additionalProperties' => false,
		];
		$t['products-import-preview'] = [
			'label'        => '預覽批次上架',
			'description'  => '批次上架前先預覽（不寫入）：每一列會新增、更新或略過，會改什麼（改前→改後），哪一列不合格與原因，以及執行要帶的 hash（更新列的 expected_hash）與頁籤 baseline（tabs.expected_baseline）、這批要不要核准。參數和 yscart-products-import 相同。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $import,
			'execute'      => [ YSCartImportTools::class, 'preview' ],
			'permission'   => [ YSCartImportTools::class, 'can_preview' ],
		];
		$t['products-import']         = [
			'label'         => '批次上架商品',
			'description'   => '一次新增或更新最多 ' . YSCartImportPlanner::MAX_ROWS . ' 件 YS CART 商品，每列一件：欄位、價格、庫存、規格、圖片、分類、商品頁籤（tabs），status=publish 建立後上架。match_by 用 sku（預設）或 id 對既有商品，on_existing 決定對到時略過（預設）或更新；更新的列要帶 expected_hash（有 tabs 再帶 tabs.expected_baseline）。先用 yscart-products-import-preview 看結果。規則和單件工具相同：fields 白名單、描述與頁籤 HTML 檢查；有列會上架或更新到不是草稿的商品就要核准，改既有商品的價格或規格只限網站管理員核准。有任何一列不合格整批不執行；執行時逐列寫入，一列失敗不影響其他列，結果逐列列出 result（created、updated、skipped、partial、uncertain、failed、not_run）、written（已寫入的步驟）與 failed_step；uncertain＝那一步可能已經寫入，先重讀核對，不要直接重送。',
			'risk'          => YSAbilityPolicy::RISK_WRITE,
			'capability'    => 'manage_options',
			'input_schema'  => $import,
			'execute'       => [ YSCartImportTools::class, 'import' ],
			'permission'    => [ YSCartImportTools::class, 'can_import' ],
			'validate'      => [ YSCartImportTools::class, 'validate' ],
			'preview'       => [ YSCartImportTools::class, 'approval_preview' ],
			'approval_when' => [ YSCartImportTools::class, 'approval_when' ],
			'risk_when'     => [ YSCartImportTools::class, 'risk_when' ],
			'risk_reason'   => '會改到現有商品的價格或規格',
		];
		/* ── 用檔案匯入（1.6.0） ── */
		$t += YSCartImportFileTools::definitions();

		/* ── 自訂物流 ── */
		if ( YSCartShippingTools::available() ) {
			$t['custom-shipping-list']   = [
				'label'        => '列出自訂物流',
				'description'  => '列出物流設置裡的自訂物流（id、名稱、說明、運費、免運門檻、啟用），以及商店幣別、金額位數與寫入工具要用的 hash。後台列表看不到的列（例如美元小數運費切回新台幣後）會附 warning。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => $obj( [] ),
				'execute'      => [ YSCartShippingTools::class, 'list_custom' ],
				'permission'   => [ YSCartShippingTools::class, 'can' ],
			];
			$t['custom-shipping-update'] = [
				'label'           => '修改自訂物流',
				'description'     => '整份更新自訂物流：methods 是改完後的整份清單（照順序；現有的列帶 id、只放要改的欄位，新的列不帶 id），要刪的 id 放 delete；每個現有的列都要出現在 methods 或 delete。金額照商店幣別：新台幣整數元、美元可到分；0＝免運費／不設門檻。走 YS CART 後台「儲存自訂物流」的同一個端點，YS CART 照常驗證。運費會立刻改變顧客付的錢，永遠要管理員核准；預覽逐列列出改前改後。要帶 yscart-custom-shipping-list 的 expected_hash。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'manage_options',
				'always_approval' => true,
				'input_schema'    => $obj(
					[
						'methods'       => [
							'type'     => 'array',
							'maxItems' => YSCartShippingTools::MAX_METHODS,
							'items'    => [
								'type'                 => 'object',
								'properties'           => [
									'id'             => [ 'type' => 'string', 'maxLength' => 191, 'description' => '現有的列才帶（custom_…）。' ],
									'name'           => [ 'type' => 'string', 'maxLength' => 100 ],
									'description'    => [ 'type' => 'string', 'maxLength' => 500 ],
									'base_cost'      => [ 'type' => [ 'number', 'string' ], 'description' => '運費（新台幣整數元；美元可到分）。' ],
									'free_threshold' => [ 'type' => [ 'number', 'string' ], 'description' => '免運門檻（0＝不設）。' ],
									'enabled'        => [ 'type' => 'boolean' ],
								],
								'additionalProperties' => false,
							],
							'description' => '改完後的整份清單。',
						],
						'delete'        => [ 'type' => 'array', 'items' => [ 'type' => 'string', 'maxLength' => 191 ], 'maxItems' => YSCartShippingTools::MAX_METHODS, 'description' => '要刪除的自訂物流 id。' ],
						'expected_hash' => [ 'type' => 'string', 'minLength' => 32, 'maxLength' => 32, 'description' => 'yscart-custom-shipping-list 回傳的 hash（樂觀鎖）。' ],
					],
					[ 'methods', 'expected_hash' ]
				),
				'execute'         => [ YSCartShippingTools::class, 'custom_update' ],
				'permission'      => [ YSCartShippingTools::class, 'can' ],
				'validate'        => [ YSCartShippingTools::class, 'validate_custom_update' ],
				'preview'         => [ YSCartShippingTools::class, 'preview_custom_update' ],
			];
		}

		/* ── API 金鑰（YS CART 3.0.2.1；只讀中繼資料） ── */
		if ( YSCartApiKeyTools::available() ) {
			$t['api-keys-list'] = [
				'label'        => '列出 API 金鑰',
				'description'  => '只讀：列出 YS CART 的 API 金鑰中繼資料（金鑰代號、名稱、權限範圍、狀態、到期與最後使用時間、來源規則筆數）與站台鎖狀態。不回 secret、雜湊、來源 IP。建立、輪替、暫停、恢復、撤銷與站台鎖操作都不提供，請網站管理員到 YS CART 後台「API 金鑰」頁操作。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => $obj( [ 'status' => [ 'type' => 'string', 'maxLength' => 30, 'description' => '只列某個實際狀態：active、suspended、revoked、expired、grace（輪替後的寬限期）、grace_ended。' ] ] ),
				'execute'      => [ YSCartApiKeyTools::class, 'list' ],
				'permission'   => [ YSCartApiKeyTools::class, 'can' ],
			];
		}

		/* ── add-on ── */
		$reads  = YSCartAddonTools::read_actions();
		$writes = YSCartAddonTools::write_actions();
		if ( [] !== $reads ) {
			$t['addon-read'] = [
				'label'        => '讀取 add-on 資料',
				'description'  => '讀 YS CART add-on 的後台資料（分潤、智慧搜尋、內容權限、多溫層，依這個網站啟用的 add-on）。個資預設遮蔽、秘密一律遮蔽。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => $obj(
					[
						'action'      => [ 'type' => 'string', 'enum' => $reads ],
						'id'          => [ 'type' => 'integer', 'minimum' => 1 ],
						'params'      => [ 'type' => 'object', 'description' => '查詢參數（分頁、篩選；只收純量）。' ],
						'include_pii' => $pii,
					],
					[ 'action' ]
				),
				'execute'      => [ YSCartAddonTools::class, 'read' ],
				'permission'   => [ YSCartAddonTools::class, 'can' ],
			];
		}
		if ( [] !== $writes ) {
			$t['addon-write'] = [
				'label'           => '執行 add-on 動作',
				'description'     => '執行 YS CART add-on 的後台動作（白名單）：分潤設定、分潤主、規則、一頁商店、導購頁；智慧搜尋設定與熱門關鍵字；內容權限方案、商品對應、規則、手動授權與撤銷；多溫層溫層與分類指派。body 照 add-on 後台送出的欄位。佣金核可駁回、撥款、清除搜尋紀錄、Webhook 不提供。永遠要管理員核准。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'manage_options',
				'always_approval' => true,
				'input_schema'    => $obj(
					[
						'action' => [ 'type' => 'string', 'enum' => $writes ],
						'id'     => [ 'type' => 'integer', 'minimum' => 1 ],
						'key'    => [ 'type' => 'string', 'maxLength' => 30, 'description' => '溫層代碼（mt.layer_update）。' ],
						'body'   => [ 'type' => 'object' ],
					],
					[ 'action' ]
				),
				'execute'         => [ YSCartAddonTools::class, 'write' ],
				'permission'      => [ YSCartAddonTools::class, 'can' ],
				'validate'        => [ YSCartAddonTools::class, 'validate_write' ],
				'preview'         => [ YSCartAddonTools::class, 'preview_write' ],
			];
		}

		/* ── 報表、日誌、訂閱（唯讀） ── */
		$range = [
			'date_from' => [ 'type' => 'string', 'maxLength' => 10, 'description' => 'YYYY-MM-DD。' ],
			'date_to'   => [ 'type' => 'string', 'maxLength' => 10, 'description' => 'YYYY-MM-DD。' ],
		];
		$t['reports-get']        = [
			'label'        => '讀取 YS CART 報表',
			'description'  => 'YS CART 報表頁的資料集：analytics、sources、sales、products、inventory、customers、subscriptions、promotions、profit。日期預設本月。顧客個資預設遮蔽。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj(
				[
					'report'             => [ 'type' => 'string', 'enum' => YSCartReportTools::REPORTS, 'default' => 'sales' ],
					'group_by'           => [ 'type' => 'string', 'enum' => [ 'day', 'week', 'month' ], 'default' => 'day' ],
					'sort_by'            => [ 'type' => 'string', 'enum' => [ 'qty', 'revenue' ], 'default' => 'qty' ],
					'top_n'              => [ 'type' => 'integer', 'minimum' => 5, 'maximum' => 50, 'default' => 20 ],
					'paid_only'          => [ 'type' => 'boolean', 'default' => true ],
					'credit_as_discount' => [ 'type' => 'boolean', 'default' => true ],
					'include_pii'        => $pii,
				] + $range
			),
			'execute'      => [ YSCartReportTools::class, 'report' ],
			'permission'   => [ YSCartReportTools::class, 'can_reports' ],
		];
		$t['logs-list']          = [
			'label'        => '讀取 YS CART 系統日誌',
			'description'  => 'YS CART 系統日誌（新到舊；不回 context，訊息裡的 Email 與手機號碼遮蔽）。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj(
				[
					'level'    => [ 'type' => 'string', 'maxLength' => 10 ],
					'channel'  => [ 'type' => 'string', 'maxLength' => 50 ],
					'order_id' => [ 'type' => 'integer', 'minimum' => 1 ],
					'search'   => [ 'type' => 'string', 'maxLength' => 100 ],
				] + $range + $paging
			),
			'execute'      => [ YSCartReportTools::class, 'logs' ],
			'permission'   => [ YSCartReportTools::class, 'can_logs' ],
		];
		$t['email-logs-list']    = [
			'label'        => '讀取寄信紀錄',
			'description'  => 'YS CART 寄出的信件紀錄（收件人遮蔽）：可用信件代碼、狀態、訂單、訂閱、日期篩選。YS CART 3.0.6 起日期篩選和 created_at 都照網站時區。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj(
				[
					'email_key'       => [ 'type' => 'string', 'maxLength' => 50 ],
					'status'          => [ 'type' => 'string', 'maxLength' => 20 ],
					'order_id'        => [ 'type' => 'integer', 'minimum' => 1 ],
					'subscription_id' => [ 'type' => 'integer', 'minimum' => 1 ],
				] + $range + $paging
			),
			'execute'      => [ YSCartReportTools::class, 'email_logs' ],
			'permission'   => [ YSCartReportTools::class, 'can_email_logs' ],
		];
		$t['subscriptions-list'] = [
			'label'        => '列出訂閱',
			'description'  => 'YS CART 訂閱列表（唯讀；不回卡片與金流客戶代碼）。取消、跳過、改排程、換卡、手動續扣不提供。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj(
				[
					'status'      => [ 'type' => 'string', 'maxLength' => 32 ],
					'customer_id' => [ 'type' => 'integer', 'minimum' => 1 ],
					'search'      => [ 'type' => 'string', 'maxLength' => 100 ],
					'orderby'     => [ 'type' => 'string', 'enum' => [ 'id', 'status', 'amount', 'billing_period', 'next_payment_date', 'created_at' ], 'default' => 'id' ],
					'order'       => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'desc' ],
				] + $paging
			),
			'execute'      => [ YSCartReportTools::class, 'subscriptions' ],
			'permission'   => [ YSCartReportTools::class, 'can_subscriptions' ],
		];
		$t['subscription-get']   = [
			'label'        => '讀取一筆訂閱',
			'description'  => '一筆訂閱的狀態、金額、週期、下次扣款日、重試次數（唯讀）。',
			'risk'         => YSAbilityPolicy::RISK_READ,
			'capability'   => 'manage_options',
			'input_schema' => $obj( [ 'subscription_id' => [ 'type' => 'integer', 'minimum' => 1 ] ], [ 'subscription_id' ] ),
			'execute'      => [ YSCartReportTools::class, 'subscription' ],
			'permission'   => [ YSCartReportTools::class, 'can_subscriptions' ],
		];

		return $t;
	}
}
