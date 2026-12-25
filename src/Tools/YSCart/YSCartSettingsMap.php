<?php
/**
 * YS CART 設定區塊總表（1.5.0）：每個後台設定頁一個區塊，寫明在哪一頁、哪一張表單、哪些欄位不開放
 *
 * 規則：
 * - 審過的頁面（下面列的，加上 STORE_TABS 的商店設定分頁）整頁開放：表單上看得到的一般欄位都可以改，一律要核准。
 *   欄位以後台那一版的表單為準，YS CART 加欄位、拿掉欄位都不用改這裡。
 * - 金鑰、密碼、權杖與商店代號、收款帳號不能經 MCP 改（YSCartFormOps::is_secret()、is_credential()）；讀取時金鑰只說填了沒有，代號與帳號只留後 4 碼。
 * - enable：這一家自己的開關；closes：它是關的時候，存檔會把供應商總開關一起關掉，設定頁也就打不開了（YS CART 的做法）。
 * - fields：只開放列出的欄位（進階介面：其他欄位是「誰能看到什麼」的權限設定）。
 * - read：整頁只能讀，值是原因。
 * - block：這幾個欄位不開放，值是原因。
 * - 欄位名是動作、不是設定的（ACTION，例如清除、重設、立即執行）一律不開放。
 * - 按「儲存」時不是送出表單、由網頁程式呼叫 API 的頁，在 YSCartAppForms 各有一個類別處理，這裡一樣寫名稱、標題與規則。
 * - 附加外掛或新版 YS CART 加的商店設定分頁：照樣可以改，核准單會多寫一句還沒審過；看起來是權限的欄位不開放。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsMap {

	/** 商店設定頁。 */
	public const STORE_PAGE = 'ys-ec-settings';

	/** 商店設定各分頁（YSSettingsAdmin::get_nav_pages() 讀不到時的備援；名稱以 YS CART 的為準）。 */
	public const STORE_TABS = [ 'general', 'pricing', 'notifications', 'product_images', 'shop', 'style', 'search', 'seo', 'checkout', 'registration', 'temperature', 'subscription', 'birthday', 'legal', 'security', 'advanced' ];

	/** 審過的附加外掛分頁（分頁 slug）。 */
	private const ADDON_TABS = [ 'meian' ];

	/**
	 * 後台請求才登記的分頁（ys_ec_settings_pages 的 callback 只在後台掛上；MCP 的請求不是後台請求，清單裡沒有，要自己補）：
	 * 分頁 slug => [ 名稱, 有這個常數或類別才有, 還要有的（可以不寫；美安在 3.0.6 以前的 YS CART 不登記分頁） ]。
	 */
	private const LATE_TABS = [
		'registration' => [ '註冊系統設定', '\YangSheep\Ecommerce\Admin\YSRegistrationSettingsSection' ],
		'meian'        => [ '美安', 'YS_CART_MEIAN_VERSION', 'YS_ECOMMERCE_VERSION>=3.0.6' ],
	];

	/** 只能讀的商店設定分頁與原因。 */
	private const STORE_READ = [
		'product_tabs' => '「商品頁籤」是可以排序的清單，請用 yscart-global-tabs-get 讀、yscart-global-tabs-update 改。',
		'readiness'    => '「升級就緒」只有檢查結果，沒有可以存的設定。',
	];

	/** 金流設置、物流設置：清單上沒有的方式去哪裡打開。 */
	private const NOT_LISTED = '清單上沒有的方式：先看那一家的供應商總開關（section=providers），再看它自己設定區塊裡那個方式的開關；打開後才會出現在這裡。';

	/** 看起來是動作、不是設定的欄位名（欄位名最後一段）。 */
	private const ACTION = '/(^|[_\[])(run_now|action|clear|reset|delete|purge|remove|rotate_secret|rotate|regenerate|revoke)(\]|\[\])*$/i';

	/** 看起來是權限的欄位名：沒審過的分頁才看。 */
	private const PERMISSION = '/(role|capabilit|permission|user_ids?|allowed_users)/i';

	/** 「誰能切換 WordPress 原生介面」三欄的原因。 */
	private const WHO_CAN_TOGGLE = '「誰能切換 WordPress 原生介面」（範圍、角色、帳號 ID）是權限設定，不能經 MCP 改；請網站管理員到後台改。';

	/** 前台配色的 17 個色票（YS CART 3.0.2 起 YSSettingsAdmin::get_fe_color_definitions()）。 */
	private const STYLE_COLORS = [ 'fe_primary_color', 'fe_primary_dark', 'fe_primary_light', 'fe_primary_bg', 'fe_btn_color', 'fe_btn_hover', 'fe_card_bg', 'fe_text_color', 'fe_text_muted', 'fe_border_color', 'fe_link_color', 'fe_success_color', 'fe_warning_color', 'fe_danger_color', 'fe_heading_color', 'fe_price_color', 'fe_sale_badge_color' ];

	/**
	 * 區塊：代碼 => 定義。
	 * - label、group：名稱與類別；page、tab、tabs（可以帶 tab 參數）、query（接在網址後面，{item} 換成那一筆的代號）。
	 * - match：哪一張表單（YSCartForm::matches()）；needs：要有這個常數（可以接 >=版本）或類別才列（附加外掛、新版才有的頁）。
	 * - fields、read、block：見檔頭；allow：可以改的隱藏欄位（regex）；order：排序用的隱藏欄位 => 它排的是哪個勾選清單。
	 * - each：每種方式各一組的欄位 => 名稱從哪個勾選清單查；enable：這一家自己的總開關欄位。
	 * - item：這個區塊有很多筆，要帶 item（label：代號是什麼；pattern：格式；list：在頁面上元素的 id 與連結網址裡找代號的 regex；
	 *   from：清單看另一個區塊；hint：代號去哪裡查；table：那一筆在哪張資料表，編號不存在時後台仍會畫空白表單的才寫）；new：新增一筆的網址。{item2} 是代號裡「-」後面那一段。
	 * - credentials：這個區塊的商店代號、帳號（名字看不出來的）；titles：沒有標題、或跟別的欄位同名的欄位叫什麼；skip：不列出來的欄位（regex；重複的輔助欄）。
	 * - lists：好幾筆的清單欄位，每一組第幾筆配第幾筆，加一筆、少一筆要整組一起送；rows：可以刪掉的列（前綴 => 這種列叫什麼；新增看後台的樣板）。
	 * - last：清單欄位 => 勾選欄位；勾著的時候，清單最後一筆填的數字不會生效。
	 * - only：欄位、列的前綴或 regex => [ 哪一欄, 要是什麼值 ]：不是的話 YS CART 會略過不存（YSCartOnlyWhen；regex 抓到的第一段用 $1 帶進那一欄）。
	 * - wants：欄位 => [ 值, 欄位清單 ]：選了這個值，清單裡至少要填一個；slots：清單欄位 => [ 另一個清單, 沒用到的格子顯示的值 ]：同一格的另一個清單有選才會存；
	 *   ranks：[ 排順序的欄位（regex，第一段是代號）, 勾選清單 ]：存檔時重新編成 1、2、3…（這三種由 YSCartGoesTogether 檢查）。
	 * - shows：欄位 => [ 值, 說明 ]：選了這個值，YS CART 存好後頁面顯示的不是它，是現在實際用的那一個。
	 * - button：儲存鈕自己帶的欄位 [ 名稱, 值 ]（一張表單好幾個按鈕，靠它分辨要做什麼；沒有帶的話不會存）。
	 * - blind：YS CART 存好後不會再印出來的欄位（regex；沒辦法讀回比對）；post：由 JS 送出的表單 => [ 後台 REST 路徑, 借哪一張表單的驗證碼 ]；note：給 AI 的一句提醒。
	 */
	private const SECTIONS = [
		/* 折扣、購物金、會員等級 */
		'discount_settings'      => [ 'label' => '折扣設定', 'group' => 'promotion', 'page' => 'ys-ec-discount-settings', 'match' => [ 'id' => 'ys-ec-discount-settings-form' ] ],
		'credit_settings'        => [ 'label' => '購物金設定', 'group' => 'promotion', 'page' => 'ys-ec-credit-settings', 'match' => [ 'id' => 'ys-ec-credit-settings-form' ], 'titles' => [ 'credit_simple_cap_type' => '無條件折抵的上限類型', 'credit_tiers_threshold[]' => '階梯折抵：訂單達到多少', 'credit_tiers_cap[]' => '階梯折抵：最多折抵多少', 'credit_tiers_cap_type[]' => '階梯折抵：上限類型' ], 'lists' => [ [ 'credit_tiers_threshold[]', 'credit_tiers_cap[]', 'credit_tiers_cap_type[]' ] ], 'last' => [ 'credit_tiers_cap[]' => 'credit_tier_unlimited' ], 'only' => [ '/^credit_tier/' => [ 'credit_redeem_condition', 'min_amount' ], '/^credit_simple_cap/' => [ 'credit_redeem_condition', 'none' ] ] ],
		'credit_rules'           => [ 'label' => '購物金規則（消費回饋多少、結帳能折抵多少）', 'group' => 'promotion', 'page' => 'ys-ec-credit-rules', 'query' => '&action=edit&id={item}', 'new' => '&action=new', 'match' => [ 'id' => 'ys-ec-credit-rule-form' ], 'item' => [ 'label' => '規則編號；新增用 new', 'pattern' => '/^(new|[1-9][0-9]{0,9})$/', 'list' => '/[?&]action=edit&id=([0-9]+)$/', 'table' => 'credit_rules' ], 'only' => [ '/^(earn_rate|fixed_amount|max_earn_per_order|expire_days|applicable_products|applicable_categories|excluded_products)(\[|$)/' => [ 'rule_type', 'earn' ], '/^(discount_rate|max_discount_percent|max_discount_per_order)$/' => [ 'rule_type', 'discount' ], '/^valid_(from|to)$/' => [ 'schedule_ui_mode', 'scheduled' ] ], 'wants' => [ 'schedule_ui_mode' => [ 'scheduled', [ 'valid_from', 'valid_to' ] ] ], 'note' => '要限定期間，請在同一次選「限定期間」並填開始或結束時間；兩個都空白，YS CART 會存成永久有效。' ],
		'member_tier_settings'   => [ 'label' => '會員等級：總開關與到期提醒', 'group' => 'promotion', 'page' => 'ys-ec-member-tiers', 'match' => [ 'has_field' => 'ys_ec_member_tier_switch' ] ],
		'combo_settings'         => [ 'label' => '組合購：總開關', 'group' => 'promotion', 'page' => 'ys-ec-combos', 'match' => [ 'has_field' => 'ys_ec_combo_switch' ], 'needs' => '\YangSheep\Ecommerce\Admin\YSComboAdmin' ],

		/* 頁面、列印、通知信、社群登入 */
		'page_settings'          => [ 'label' => '頁面對應（商店、購物車、結帳、會員中心各用哪一頁）', 'group' => 'store', 'page' => 'ys-ec-page-settings', 'match' => [ 'id' => 'ys-ec-page-settings-form' ], 'button' => [ 'ys_ec_page_action', 'save' ] ],
		'restriction_rules'      => [ 'label' => '限制規則：什麼情況下，不能用或只能用哪些付款、運送方式', 'group' => 'checkout', 'page' => 'ys-ec-provider-rules', 'match' => [], 'rows' => [ 'rules' => '限制規則' ] ],
		'print_settings'         => [ 'label' => '列印設定', 'group' => 'store', 'page' => 'ys-ec-print-settings', 'match' => [ 'id' => 'ys-ec-print-settings-form' ] ],
		'email_template'         => [ 'label' => '通知信內容', 'group' => 'email', 'page' => 'ys-ec-emails', 'query' => '&action=edit&email_key={item}', 'match' => [ 'id' => 'ys-ec-email-template-form' ], 'item' => [ 'label' => '信件代碼', 'pattern' => '/^[a-z0-9_]{1,100}$/', 'from' => 'email_switches' ] ],
		'social_login'           => [ 'label' => '社群登入：總開關', 'group' => 'store', 'page' => 'ys-ec-social-login', 'match' => [ 'has_field' => 'social_login_enabled' ] ],
		'social_login_provider'  => [ 'label' => '社群登入：各家設定', 'group' => 'store', 'page' => 'ys-ec-social-login', 'query' => '&provider={item}', 'match' => [ 'values' => [ 'provider_id' => '{item}' ] ], 'item' => [ 'label' => '哪一家', 'heading' => '//h1', 'pattern' => '/^[a-z0-9_]{1,40}$/', 'list' => '/[?&]provider=([a-z0-9_]+)/' ] ],
		'webhook'                => [ 'label' => 'Webhook（訂單事件送到外部系統）', 'group' => 'webhook', 'page' => 'ys-ec-webhooks', 'query' => '&view=edit&id={item}', 'match' => [ 'id' => 'ys-ec-webhook-form' ], 'blind' => [ '/^url$/' ], 'titles' => [ 'events[]' => '要送出的事件' ], 'item' => [ 'label' => 'Webhook 編號', 'pattern' => '/^[1-9][0-9]{0,9}$/', 'list' => '/[?&]view=edit&id=([0-9]+)/', 'table' => 'webhooks' ], 'note' => '新增 Webhook 一定要設密鑰，請到後台新增；新增好之後，這裡可以改名稱、網址、事件與重試次數。' ],

		'ai_settings'            => [ 'label' => 'AI 設置：用哪一家的 AI、模型、每月上限', 'group' => 'platform', 'page' => 'ys-ec-ai-settings', 'match' => [], 'note' => 'API Key 要到後台填，填完按「測試連線」，那一家才會變成可以選。' ],

		/* 外觀 */
		'design_theme'           => [ 'label' => '前台配色（背景、文字、價格、優惠券）', 'group' => 'store', 'page' => 'ys-cart-design-system', 'match' => [ 'id' => 'ysca-ds-theme-form' ] ],
		'admin_theme'            => [ 'label' => '後台選單的顏色與字級', 'group' => 'platform', 'page' => 'ys-cart-admin-theme', 'match' => [ 'has_field' => [ 'ys_ec_admin_theme_nonce', 'menu_bg' ] ] ],
		'whitelabel'             => [ 'label' => '白牌設置（後台 Logo、頁尾文字）', 'group' => 'platform', 'page' => 'ys-cart-whitelabel', 'match' => [ 'has_field' => [ 'logo_url', '_ys_ec_redirect' ] ] ],
		'advanced_ui'            => [
			'label'  => '進階介面（後台選單模式、控制台小工具）',
			'group'  => 'platform',
			'page'   => 'ys-cart-platform-advanced-ui',
			'match'  => [ 'has_field' => 'ys_ec_advanced_ui_nonce' ],
			'fields' => [ 'ys_ec_admin_menu_mode', 'admin_shell_redirect_dashboard', 'admin_shell_content_bridge_enabled', 'dashboard_widget_enabled', 'dashboard_widget_show_orders', 'dashboard_widget_show_sparkline', 'dashboard_widget_cache_ttl' ],
			'block'  => [
				'admin_shell_wp_chrome_toggle_scope'    => self::WHO_CAN_TOGGLE,
				'admin_shell_wp_chrome_toggle_roles'    => self::WHO_CAN_TOGGLE,
				'admin_shell_wp_chrome_toggle_user_ids' => self::WHO_CAN_TOGGLE,
				'dashboard_widget_roles'                => '「誰看得到控制台的 YS CART 小工具」是權限設定（小工具會顯示訂單與營收），不能經 MCP 改；請網站管理員到後台改。',
			],
		],

		/* 金流設置、物流設置 */
		'payment_setup'          => [
			'label' => '金流設置：結帳頁有哪些付款方式、順序',
			'group' => 'payment',
			'page'  => 'ys-ec-payment-setup',
			'match' => [ 'id' => 'ys-ec-payment-setup-form' ],
			'order' => [ 'gateway_order' => 'gateway_enabled[]' ],
			'titles' => [ 'gateway_enabled[]' => '結帳頁的付款方式', 'gateway_order' => '付款方式的順序' ],
			'note'  => self::NOT_LISTED,
			'block' => [ '/^bank_methods\[/' => '銀行轉帳的收款帳戶不能經 MCP 改；請到後台的金流設置，按那個付款方式的「編輯」。' ],
		],
		'shipping_enabled'       => [
			'label' => '物流設置：運送方式、順序、名稱、運費、免運門檻',
			'group' => 'shipping',
			'page'  => 'ys-ec-shipping',
			'tab'   => 'enabled',
			'match' => [ 'id' => 'ys-ec-shipping-enabled-form' ],
			'order' => [ 'shipping_order' => 'shipping_enabled[]' ],
			'titles' => [ 'shipping_enabled[]' => '結帳頁的運送方式', 'shipping_order' => '運送方式的順序' ],
			'note'  => self::NOT_LISTED,
			'each'  => [ 'shipping_enabled[]', [ 'shipping_title', 'shipping_base_fee', 'shipping_free_threshold', 'shipping_description', 'shipping_description_hidden' ] ],
		],
		'shipping_cod'           => [ 'label' => '物流設置：哪些運送方式可以貨到付款', 'group' => 'shipping', 'page' => 'ys-ec-shipping', 'tab' => 'cod', 'match' => [ 'id' => 'ys-ec-shipping-cod-form' ], 'titles' => [ 'cod_methods[]' => '可以貨到付款的運送方式' ] ],
		'shipping_pickup'        => [ 'label' => '物流設置：門市自取', 'group' => 'shipping', 'page' => 'ys-ec-shipping', 'tab' => 'pickup', 'match' => [ 'id' => 'ys-ec-shipping-pickup-form' ], 'blind' => [ '/\[webhook\]\[url\]$/' ], 'rows' => [ 'ys_ec_pickup[locations]' => '自取地點', 'ys_ec_pickup[special_caps_flat]' => '特殊日上限', 'ys_ec_pickup[schedule][time][slots]' => '自取時段', 'ys_ec_pickup[schedule][closures]' => '不開放自取的日期' ] ],

		/* 金流供應商 */
		'payuni'                 => [ 'label' => 'PayUni 統一金流', 'group' => 'payment', 'page' => 'ys-ec-payuni', 'tabs' => true, 'match' => [ 'id' => 'ys-ec-payuni-settings-form' ] ],
		'shopline'               => [ 'label' => 'SHOPLINE Payments', 'group' => 'payment', 'page' => 'ys-ec-shopline', 'tabs' => true, 'match' => [ 'id' => 'ys-ec-shopline-settings-form' ], 'enable' => 'shopline_enabled', 'closes' => true ],
		'ecpay'                  => [
			'label'  => '綠界 ECPay 金流、物流',
			'group'  => 'payment',
			'page'   => 'ys-provider-ecpay',
			'tabs'   => true,
			'match'  => [ 'id' => 'ys-cart-ecpay-settings-form' ],
			'needs'  => 'YS_CART_ECPAY_VERSION',
			'enable' => 'ys_ec_ecpay_enabled', 'closes' => true,
			'titles' => [
				'ys_ec_ecpay_payment_merchant_id'           => '金流：商店代號',
				'ys_ec_ecpay_payment_hash_key'              => '金流：Hash Key',
				'ys_ec_ecpay_payment_hash_iv'               => '金流：Hash IV',
				'ys_ec_ecpay_logistics_b2c_home_merchant_id' => 'B2C 超商／宅配：商店代號',
				'ys_ec_ecpay_logistics_b2c_home_hash_key'   => 'B2C 超商／宅配：Hash Key',
				'ys_ec_ecpay_logistics_b2c_home_hash_iv'    => 'B2C 超商／宅配：Hash IV',
				'ys_ec_ecpay_logistics_b2c_home_clear'      => 'B2C 超商／宅配：清除此組憑證',
				'ys_ec_ecpay_logistics_c2c_merchant_id'     => 'C2C 店到店：商店代號',
				'ys_ec_ecpay_logistics_c2c_hash_key'        => 'C2C 店到店：Hash Key',
				'ys_ec_ecpay_logistics_c2c_hash_iv'         => 'C2C 店到店：Hash IV',
				'ys_ec_ecpay_logistics_c2c_clear'           => 'C2C 店到店：清除此組憑證',
			],
		],
		'newebpay'               => [ 'label' => '藍新 NewebPay 金流、物流', 'group' => 'payment', 'page' => 'ys-provider-newebpay', 'tabs' => true, 'match' => [ 'has_field' => 'ys_ec_newebpay_tab' ], 'needs' => 'YS_CART_NEWEBPAY_VERSION', 'enable' => 'ys_ec_newebpay_enabled', 'closes' => true ],
		'jkopay'                 => [ 'label' => '街口支付', 'group' => 'payment', 'page' => 'ys-provider-jkopay', 'match' => [ 'values' => [ 'action' => 'ys_ec_jkopay_save_settings' ] ], 'needs' => 'YS_CART_JKOPAY_VERSION', 'enable' => 'ys_ec_jkopay_enabled', 'closes' => true ],
		'linepay'                => [ 'label' => 'LINE Pay 直連', 'group' => 'payment', 'page' => 'ys-provider-linepay', 'match' => [ 'values' => [ 'action' => 'ys_linepay_save_settings' ] ], 'needs' => 'YS_CART_LINEPAY_VERSION' ],
		'tappay'                 => [ 'label' => 'TapPay：測試或正式環境', 'group' => 'payment', 'page' => 'ys-provider-tappay', 'match' => [ 'values' => [ 'action' => 'ys_tappay_save_environment' ] ], 'needs' => 'YS_CART_TAPPAY_VERSION' ],
		'tappay_payment'         => [ 'label' => 'TapPay：付款選項與防盜刷', 'group' => 'payment', 'page' => 'ys-provider-tappay', 'match' => [ 'values' => [ 'action' => 'ys_tappay_save_payment_options' ] ], 'needs' => 'YS_CART_TAPPAY_VERSION' ],
		'tappay_sandbox_keys'    => [ 'label' => 'TapPay：測試環境的金鑰（只看填了沒有）', 'group' => 'payment', 'page' => 'ys-provider-tappay', 'match' => [ 'values' => [ 'action' => 'ys_tappay_save_credentials', 'ys_tappay_env' => 'sandbox' ] ], 'needs' => 'YS_CART_TAPPAY_VERSION', 'read' => '這一頁都是金鑰與商店代號，請到後台自己填。' ],
		'tappay_production_keys' => [ 'label' => 'TapPay：正式環境的金鑰（只看填了沒有）', 'group' => 'payment', 'page' => 'ys-provider-tappay', 'match' => [ 'values' => [ 'action' => 'ys_tappay_save_credentials', 'ys_tappay_env' => 'production' ] ], 'needs' => 'YS_CART_TAPPAY_VERSION', 'read' => '這一頁都是金鑰與商店代號，請到後台自己填。' ],
		'firstbank_twpay'        => [ 'label' => '台灣Pay（第一銀行）', 'group' => 'payment', 'page' => 'ys-provider-firstbank-twpay', 'match' => [ 'values' => [ 'action' => 'ys_fb_twpay_save_settings' ] ], 'needs' => 'YS_CART_FIRSTBANK_TWPAY_VERSION', 'enable' => 'enabled' ],

		/* 物流供應商 */
		'paynow'                 => [ 'label' => 'PayNow 物流', 'group' => 'shipping', 'page' => 'ys-provider-paynow', 'match' => [ 'id' => 'ys-cart-paynow-settings-form' ], 'needs' => 'YS_CART_PAYNOW_VERSION' ],
		'hct'                    => [ 'label' => '新竹物流', 'group' => 'shipping', 'page' => 'ys-provider-hct', 'match' => [ 'id' => 'ys-cart-hct-settings-form' ], 'needs' => 'YS_CART_HCT_VERSION', 'enable' => 'shipping_capability' ],
		'tcat'                   => [ 'label' => '黑貓宅急便直串', 'group' => 'shipping', 'page' => 'ys-provider-tcat', 'match' => [ 'id' => 'ys-cart-tcat-settings-form' ], 'needs' => 'YS_CART_TCAT_VERSION', 'enable' => 'shipping_capability', 'credentials' => [ 'customer_id' ] ],
		'quickbuy'               => [ 'label' => 'QuickBuy 倉儲拋單', 'group' => 'shipping', 'page' => 'ys-provider-quickbuy', 'tab' => 'settings', 'match' => [ 'values' => [ 'action' => 'ys_ec_save_quickbuy_settings' ] ], 'needs' => 'YS_QUICKBUY_VERSION', 'enable' => 'ys_ec_quickbuy_enabled', 'closes' => true ],
		'quickbuy_logistics'     => [ 'label' => 'QuickBuy：每種運送方式用倉庫的哪一種物流', 'group' => 'shipping', 'page' => 'ys-provider-quickbuy', 'tab' => 'logistics', 'match' => [ 'id' => 'ys-qb-logistics-form' ], 'needs' => 'YS_QUICKBUY_VERSION>=0.3.9' ],

		/* 電子發票 */
		'invoice_settings'       => [ 'label' => '電子發票設定（由哪一家開、手動或自動、什麼時候開）', 'group' => 'invoice', 'page' => 'ys-ec-invoice-settings', 'match' => [ 'id' => 'ys-ec-invoice-settings-form' ], 'shows' => [ 'active_provider' => [ '', '選「自動」存好後，後台和這裡顯示的都是現在實際開發票的那一家，不會顯示「自動」。' ] ] ],
		'amego'                  => [ 'label' => '光賀電子發票（Amego）', 'group' => 'invoice', 'page' => 'ys-ec-amego', 'match' => [ 'id' => 'ys-ec-amego-settings-form' ], 'enable' => 'ys_ec_amego_enabled', 'closes' => true ],
		'donate_codes'           => [ 'label' => '電子發票：捐贈碼', 'group' => 'invoice', 'page' => 'ys-ec-amego', 'query' => '&tab=donate-codes&action=edit&idx={item}', 'new' => '&tab=donate-codes&action=add', 'match' => [ 'has_field' => [ 'code', 'name', 'idx' ] ], 'item' => [ 'label' => '第幾筆（從 0 起）；新增用 new', 'moves' => true, 'pattern' => '/^(new|0|[1-9][0-9]{0,4})$/', 'list' => '/[?&]action=edit&idx=([0-9]+)$/', 'page' => '&tab=donate-codes' ], 'note' => '代號是第幾筆，前面有人刪掉一筆，後面的號碼就會往前移；所以每次都要先讀。' ],
		'smilepay'               => [ 'label' => '速買配電子發票（SmilePay）', 'group' => 'invoice', 'page' => 'ys-provider-smilepay', 'match' => [ 'values' => [ 'action' => 'ys_ec_save_smilepay_settings' ] ], 'needs' => 'YS_SMILEPAY_VERSION', 'enable' => 'ys_ec_smilepay_enabled', 'closes' => true ],
		'giveme'                 => [ 'label' => 'Giveme 電子發票', 'group' => 'invoice', 'page' => 'ys-provider-giveme', 'match' => [ 'values' => [ 'action' => 'ys_ec_save_giveme_settings' ] ], 'needs' => 'YS_GIVEME_EINVOICE_VERSION', 'enable' => 'ys_ec_giveme_enabled', 'closes' => true ],

		/* 附加外掛 */
		'shipping_date'          => [ 'label' => '出貨日設定', 'group' => 'shipping', 'page' => 'ys-cart-shipping-date', 'match' => [ 'id' => 'ys-cart-shipping-date-form' ], 'needs' => 'YS_CART_SHIPPING_DATE_VERSION', 'rows' => [ 'ys_cart_shipping_date_settings[closures]' => '不出貨的日期', 'ys_cart_shipping_date_settings[special_caps]' => '特殊日上限' ] ],
		'preorder_custom'        => [ 'label' => '預購文字', 'group' => 'store', 'page' => 'ys-cart-preorder-custom', 'match' => [ 'values' => [ 'action' => 'ys_cpoc_save_settings' ] ], 'needs' => 'YS_CPOC_VERSION' ],
		'affiliate'              => [ 'label' => '分潤設定', 'group' => 'affiliate', 'page' => 'ys-aff-settings', 'match' => [ 'id' => 'ys-aff-settings-form' ], 'needs' => 'YS_AFF_VERSION' ],
		'affiliate_tier'         => [ 'label' => '分潤主等級', 'group' => 'affiliate', 'page' => 'ys-aff-tiers', 'match' => [ 'id' => 'ys-aff-tier-form' ], 'needs' => 'YS_AFF_VERSION>=1.1.11', 'new' => '', 'item' => [ 'label' => '等級編號；新增用 new', 'pattern' => '/^(new|[1-9][0-9]{0,9})$/', 'list' => 'app' ], 'only' => [ 'duration_fixed_date' => [ 'duration_type', 'fixed_date' ], 'downgrade_tier_id' => [ 'downgrade_target', 'tier' ] ], 'note' => '要「分潤設定」開啟分潤主等級才會用到。封存、刪除等級，和調整某一位分潤主的等級，請到後台做。' ],
		'smart_search'           => [
			'label'  => '進階搜尋',
			'group'  => 'addon',
			'page'   => 'ys-cart-smart-search',
			'match'  => [],
			'needs'  => 'YS_SMART_SEARCH_VERSION',
			'titles' => [
				'products[fields][]'     => '商品：搜尋比對欄位',
				'products[show_image]'   => '商品結果：顯示縮圖',
				'products[show_price]'   => '商品結果：顯示價格',
				'products[show_sku]'     => '商品結果：顯示 SKU',
				'categories[limit]'      => '分類：筆數',
				'posts[limit]'           => '文章／頁面：筆數',
				'posts[show_thumb]'      => '文章／頁面：顯示縮圖',
				'posts[post_types][]'    => '納入的文章類型',
			],
			'note'   => '手動關鍵字用 yscart-addon-write 的 smart_search.keyword_create、keyword_update、keyword_delete。',
		],
		'chat_widgets'           => [
			'label'  => '聊天按鈕：聯絡方式、外觀、顯示在哪些頁面',
			'group'  => 'addon',
			'page'   => 'ys-chat-widgets',
			'match'  => [],
			'needs'  => 'YS_CHAT_WIDGETS_VERSION',
			'rows'   => [ 'apps' => '聯絡方式' ],
			'titles' => [
				'include_pages[]' => '指定顯示的頁面',
				'exclude_pages[]' => '指定隱藏的頁面',
			],
		],
		'content_access'         => [ 'label' => '內容權限：閱讀追蹤', 'group' => 'addon', 'page' => 'ys-ca-content-access', 'match' => [ 'id' => 'ys-ca-settings-form' ], 'needs' => 'YS_CA_VERSION' ],
		'mt_policy'              => [ 'label' => '多溫層：啟用溫層規則', 'group' => 'shipping', 'page' => 'ys-cart-multi-temperature', 'match' => [ 'has_field' => 'policy_enabled' ], 'needs' => 'YS_MT_VERSION' ],
		'mt_display'             => [ 'label' => '多溫層：前台卡片標籤', 'group' => 'store', 'page' => 'ys-cart-multi-temperature', 'match' => [ 'has_field' => 'card_tags' ], 'needs' => 'YS_MT_VERSION' ],
		'mt_webhook'             => [ 'label' => '多溫層：每個溫層的 Webhook', 'group' => 'webhook', 'page' => 'ys-cart-multi-temperature', 'match' => [ 'id' => 'ys-mt-webhook-form-{item}' ], 'needs' => 'YS_MT_VERSION', 'post' => [ 'multi-temperature/layers/{item}/webhook', 'ys-mt-form-{item}' ], 'blind' => [ '/^url$/' ], 'item' => [ 'label' => '溫層代號', 'pattern' => '/^(default|mtl_[0-9a-z]{1,40})$/', 'list' => '/^ys-mt-webhook-form-([a-z0-9_]+)$/' ] ],
		'mt_layer'               => [ 'label' => '多溫層：每個溫層的名稱、付款與運送方式', 'group' => 'shipping', 'page' => 'ys-cart-multi-temperature', 'match' => [ 'id' => 'ys-mt-form-{item}' ], 'needs' => 'YS_MT_VERSION', 'item' => [ 'label' => '溫層代號', 'pattern' => '/^(default|mtl_[0-9a-z]{1,40})$/', 'list' => '/^ys-mt-form-([a-z0-9_]+)$/' ] ],
		'flavor_catalog'         => [ 'label' => '自選口味：規格與口味清單', 'group' => 'addon', 'page' => 'ys-flavor-kit', 'match' => [ 'values' => [ 'ys_flavor_kit[kind]' => 'catalog' ] ], 'needs' => '\YangSheep\YSCartFlavorKit\SettingsPage', 'add' => [ 'ys_flavor_kit[sizes]' => '尺寸', 'ys_flavor_kit[flavors]' => '口味' ], 'only' => [ '/^(ys_flavor_kit\[flavors\]\[[^\[\]]+\]\[sizes\]\[[^\[\]]+\])\[(column|image_id|sold_out)\]$/' => [ '$1[on]', '1' ] ], 'note' => '已經存過的尺寸和口味不能刪，不用的把「使用中」關掉。' ],
		'flavor_picker'          => [ 'label' => '自選口味：顧客選口味的方式', 'group' => 'addon', 'page' => 'ys-flavor-kit', 'match' => [ 'values' => [ 'ys_flavor_kit[kind]' => 'picker' ] ], 'needs' => '\YangSheep\YSCartFlavorKit\SettingsPage' ],
		'flavor_product'         => [ 'label' => '自選口味：每個商品用哪些口味', 'group' => 'addon', 'page' => 'ys-flavor-kit', 'query' => '&ys_flavor_product={item}&ys_flavor_variant={item2}', 'match' => [ 'id' => 'ys-flavor-binding-form' ], 'needs' => '\YangSheep\YSCartFlavorKit\SettingsPage', 'item' => [ 'label' => '商品編號；單一規格寫成「商品編號-規格編號」', 'heading' => [ '//*[@id="ys-flavor-binding"]//h3', '//select[@name="ys_flavor_variant"]/option[@selected and @value!="0"]' ], 'pattern' => '/^[1-9][0-9]{0,9}(-[1-9][0-9]{0,9})?$/', 'hint' => '商品編號用 yscart-products-list 查，規格編號用 yscart-product-get 查。' ], 'rows' => [ 'ys_flavor_kit[groups]' => '尺寸組', 'ys_flavor_kit[items]' => '固定內容' ], 'called' => [ 'ys_flavor_kit[groups]' => 'size_id' ], 'only' => [ 'ys_flavor_kit[groups]' => [ 'ys_flavor_kit[mode]', 'choice' ], 'ys_flavor_kit[items]' => [ 'ys_flavor_kit[mode]', 'fixed' ] ], 'note' => '「口味內容」是「顧客自選」時用「尺寸組」的列，是「固定內容」時用「固定內容」的列；要換另一種時，同一次把新的列一起加上。開了「使用全部啟用中的通用口味」，尺寸組只要填份數，不用勾口味。' ],
		'flavor_daily'           => [ 'label' => '每日訂單總表：欄位名稱、順序、克數', 'group' => 'addon', 'page' => 'ys-ec-reports', 'tab' => 'ys_flavor_daily', 'match' => [ 'has_field' => 'ys_flavor_daily_size_grams' ], 'button' => [ 'ys_flavor_daily_operation', 'save_columns' ], 'needs' => '\YangSheep\YSCartFlavorDaily\ReportAdmin' ],
		'watermark'              => [ 'label' => '電子書浮水印：文字', 'group' => 'addon', 'page' => 'ys-cart-watermark', 'tab' => 'settings', 'match' => [ 'id' => 'ys-cw-settings-form' ], 'needs' => 'YS_CW_VERSION>=0.3.0' ],
		'audiobook_player'       => [ 'label' => '有聲書：每個系列的播放器樣式', 'group' => 'addon', 'page' => 'ys-ab-series', 'query' => '&series_id={item}&mode=player_settings', 'match' => [ 'values' => [ 'ys_ab_action' => 'update_series_style' ] ], 'needs' => 'YS_AB_VERSION', 'item' => [ 'label' => '系列編號', 'heading' => '//h1', 'pattern' => '/^[1-9][0-9]{0,9}$/', 'list' => '/[?&]series_id=([0-9]+)$/' ] ],
	];

	/** 商店設定分頁的特別規則（其他分頁整頁開放）。 */
	private const STORE_RULES = [
		'general'        => [ 'allow' => [ '/^shop_logo_attachment_id$/' ], 'images' => [ 'shop_logo_attachment_id' ] ],
		'checkout'       => [ 'titles' => [ 'ys_ec_shipping_countries[]' => '可以寄送的國家' ] ],
		'search'         => [ 'only' => [ 'ys_ec_search_custom_post_types' => [ 'ys_ec_search_scopes[]', 'custom_posts' ] ] ],
		'registration'   => [ 'ranks' => [ '/^ys_pcg_order_(.+)$/', 'ys_pcg_fields[]' ], 'note' => '補填欄位的順序存好後會重新編成 1、2、3…：要換位置，請把要對調的幾個順序在同一次一起改。沒有勾的欄位不排順序。' ],
		'birthday'       => [
			'titles' => [
				'birthday_coupon_template_ids[]'  => '生日券範本',
				'birthday_coupon_template_days[]' => '生日券發放後可用天數',
			],
			'lists'  => [ [ 'birthday_coupon_template_ids[]', 'birthday_coupon_template_days[]' ] ],
			'only'   => [ 'ys_birthday_advance_days' => [ 'birthday_issue_timing', 'advance' ] ],
			'slots'  => [ 'birthday_coupon_template_days[]' => [ 'birthday_coupon_template_ids[]', '30' ] ],
			'note'   => '可用天數要跟同一格選到的生日券範本一起存；那一格沒有選範本，天數不會存。',
		],
		'style'          => [ 'skip' => '/_hex$/' ],
		'meian'          => [ 'skip' => '/^ys_meian_export_/', 'credentials' => [ 'ys_meian_affiliate_id' ] ], // skip：匯出訂單的起訖日，是旁邊「匯出」按鈕用的；credentials：美安給的三個代號同一組。
		'product_images' => [
			'titles' => [
				'ys_ec_product_image_ratio_custom'        => '商品圖片的自訂比例（寬／高）',
				'ys_ec_product_detail_image_ratio_custom' => '單一商品頁主圖的自訂比例（寬／高）',
			],
		],
		'shop'           => [
			'titles' => [
				'ys_ec_buy_buttons_detail_add_to_cart' => '商品介紹頁的「加入購物車」按鈕',
				'ys_ec_buy_buttons_detail_buy_now'     => '商品介紹頁的「直接購買」按鈕',
				'ys_ec_buy_buttons_list_add_to_cart'   => '商品列表的「加入購物車」按鈕',
				'ys_ec_buy_buttons_list_buy_now'       => '商品列表的「直接購買」按鈕',
			],
		],
	];

	/* ───────────── 查 ───────────── */

	/**
	 * 這個網站有的區塊（附加外掛沒裝、舊版沒有的頁不列；不含商店設定分頁與供應商開關）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function sections(): array {
		return array_filter( self::SECTIONS, static fn( array $def ): bool => self::present( (string) ( $def['needs'] ?? '' ) ) );
	}

	/**
	 * 這個網站有的、後台請求才登記的商店設定分頁。
	 *
	 * @return array<string, string> 分頁 slug => 名稱。
	 */
	public static function late_tabs(): array {
		return array_column( array_filter( array_map( static fn( string $slug, array $one ): array => self::present( $one[1] ) && self::present( $one[2] ?? '' ) ? [ $slug, $one[0] ] : [], array_keys( self::LATE_TABS ), self::LATE_TABS ) ), 1, 0 );
	}

	/**
	 * 一個區塊的定義（不看這個網站有沒有；沒有這個代碼回 null）。商店設定分頁的代碼是 store_{分頁}。
	 *
	 * @param string $key 區塊代碼。
	 * @return array<string, mixed>|null
	 */
	public static function rule( string $key ): ?array {
		if ( 0 === strpos( $key, YSCartPromotionMap::PREFIX ) ) {
			$kind = substr( $key, strlen( YSCartPromotionMap::PREFIX ) );
			return YSCartPromotionMap::has( $kind ) ? YSCartPromotionMap::rule( $kind ) : null; // 優惠的編輯表單；分類、品牌沒有定義。
		}
		if ( 0 !== strpos( $key, 'store_' ) ) {
			return self::SECTIONS[ $key ] ?? null;
		}
		$slug = substr( $key, 6 );
		$rule = self::STORE_RULES[ $slug ] ?? [];
		if ( isset( self::STORE_READ[ $slug ] ) ) {
			$rule['read'] = self::STORE_READ[ $slug ];
		}
		if ( ! in_array( $slug, self::STORE_TABS, true ) && ! in_array( $slug, self::ADDON_TABS, true ) && ! isset( self::STORE_READ[ $slug ] ) ) {
			$rule['unreviewed'] = true;
		}
		return $rule;
	}

	/**
	 * 常數或類別在不在；空字串＝不用看。
	 *
	 * @param string $needs 常數名（後面可以接 >=版本），或反斜線開頭的類別名。
	 */
	private static function present( string $needs ): bool {
		if ( '' === $needs || '\\' === $needs[0] ) {
			return '' === $needs || class_exists( $needs );
		}
		[ $const, $least ] = array_pad( explode( '>=', $needs ), 2, '' );
		return defined( $const ) && ( '' === $least || version_compare( (string) constant( $const ), $least, '>=' ) );
	}

	/**
	 * 是不是商店代號、帳號類的欄位（共用規則加上這個區塊自己列的）。
	 *
	 * @param string $key  區塊代碼。
	 * @param string $name 欄位名。
	 */
	public static function is_credential( string $key, string $name ): bool {
		return YSCartFormOps::is_credential( $name ) || in_array( $name, (array) ( self::rule( $key )['credentials'] ?? [] ), true );
	}

	/**
	 * YS CART 存好後不會照樣印出來、沒辦法讀回比對的欄位。
	 *
	 * @param string $key  區塊代碼。
	 * @param string $name 欄位名。
	 * @param mixed  $want 這次送的值（有的欄位選了某個值才這樣：總表的 shows）。
	 */
	public static function is_blind( string $key, string $name, $want = null ): bool {
		$rule = (array) self::rule( $key );
		return ( isset( $rule['shows'][ $name ] ) && $rule['shows'][ $name ][0] === $want ) || [] !== array_filter( (array) ( $rule['blind'] ?? [] ), static fn( string $re ): bool => 1 === preg_match( $re, $name ) );
	}

	/**
	 * 一列一列的設定，每一種列叫什麼：rows 可以新增也可以刪，add 只能新增。
	 *
	 * @param string $key 區塊代碼。
	 * @return array<string, string> 列的前綴 => 名稱。
	 */
	public static function row_names( string $key ): array {
		$rule = (array) self::rule( $key );
		return (array) ( $rule['rows'] ?? [] ) + (array) ( $rule['add'] ?? [] );
	}

	/**
	 * 可以改的隱藏欄位（regex）：排序欄位與 allow 列的。
	 *
	 * @param string $key 區塊代碼。
	 * @return string[]
	 */
	public static function hidden_ok( string $key ): array {
		$rule = (array) self::rule( $key );
		return array_merge( array_map( static fn( string $name ): string => '/^' . preg_quote( $name, '/' ) . '$/D', array_keys( (array) ( $rule['order'] ?? [] ) ) ), (array) ( $rule['allow'] ?? [] ) );
	}

	/**
	 * 後台頁 slug => 區塊代碼（同一頁有好幾個區塊時取第一個；給供應商開關指路用）。
	 *
	 * @return array<string, string>
	 */
	public static function by_page(): array {
		$out = [];
		foreach ( self::sections() as $key => $def ) {
			$out += [ (string) $def['page'] => $key ];
		}
		return $out;
	}

	/**
	 * 這個欄位為什麼不能改（純函式；金鑰、密碼、商店代號另外由 YSCartFormOps 判斷）。回 null＝可以改。
	 *
	 * @param string $key  區塊代碼。
	 * @param string $name 欄位名。
	 */
	public static function write_error( string $key, string $name ): ?string {
		$rule = self::rule( $key );
		if ( null === $rule ) {
			return "沒有「{$key}」這個設定區塊。";
		}
		if ( isset( $rule['read'] ) ) {
			return (string) $rule['read'];
		}
		foreach ( (array) ( $rule['block'] ?? [] ) as $pattern => $why ) {
			if ( $name === $pattern || ( '/' === $pattern[0] && 1 === preg_match( $pattern, $name ) ) ) {
				return (string) $why;
			}
		}
		if ( isset( $rule['fields'] ) && ! in_array( $name, (array) $rule['fields'], true ) ) {
			return "「{$name}」不開放經 MCP 改；請網站管理員到後台改。";
		}
		if ( 1 === preg_match( self::ACTION, $name ) ) {
			return "「{$name}」是一次性的動作，不是設定，不能經 MCP 做；請網站管理員到後台按。";
		}
		if ( isset( $rule['unreviewed'] ) && 1 === preg_match( self::PERMISSION, $name ) ) {
			return "「{$name}」看起來是權限設定，不能經 MCP 改；請網站管理員到後台改。";
		}
		if ( 'store_style' === $key && '_hex' === substr( $name, -4 ) && in_array( substr( $name, 0, -4 ), self::STYLE_COLORS, true ) ) {
			return "「{$name}」是色票旁邊的色碼文字欄，YS CART 存檔時先讀色票欄；要改這個顏色請改「" . substr( $name, 0, -4 ) . '」。';
		}
		return null;
	}
}
