<?php
/**
 * yscart 設定工具（v0.2 W2）：設定區塊列表、讀、改（永遠核准），以及通用的後台表單讀取（admin-form-get）
 *
 * 一律開 YS CART（或 add-on）自己的後台設定頁、照後台表單送出（loopback，見 YSCartAdminSession）：
 * nonce、權限、各頁 save_* 的驗證與正規化、儲存後的 hook 都照常跑。表單上沒動到的欄位原值照送，等於店家打開頁面只改那幾格按儲存。
 *
 * 規則（設計稿 §2.5）：
 * - 秘密欄位（type=password、名稱含 secret／password／hash_key／hash_iv／api_key／sign_key／client_key／check_code／token…）
 *   讀取只回「已設定／未設定」，永遠不能寫。
 * - 金流物流憑證（merchant_id、store_id、company、customer_code、idno、client_id、*_source、*_clear、銀行帳號…）
 *   讀取遮蔽到剩後 4 碼，不能寫。
 * - 系統欄位（hidden、nonce、按鈕、檔案）不能寫。
 * - 金流、物流、電子發票區塊一律白名單（只開放 writable 明列的欄位），測試、環境、模式、回呼網址類欄位一律不能寫（sec2、fin）。
 * - 商店設定各分頁（0.4.0，跟上 YS CART 3.0.2／3.0.2.1）與折扣設定也改白名單：STORE_WRITABLE；安全／反濫用（含 3.0.2.1 信任代理）、
 *   進階（Turnstile、日誌）、訂閱、多溫層、商品頁籤與 add-on 加的分頁只能讀（STORE_READ_ONLY）。
 * - 購物金、列印、進階介面、白牌、內容權限、多溫層卡片標籤也改逐欄列名（SECTIONS 的 fields），樣式、搜尋分頁
 *   改逐欄列名；沒有列欄位的區塊整個只能讀。權限類欄位（誰能切換原生介面、誰看得到儀表板小工具）不開放；金額、整數、
 *   Logo 網址、頁尾文字另有值的檢查（value_error）。
 * - 寫入永遠要核准；AI 先用 settings-get 讀，把要改的欄位現值放進 expected，預覽照 expected → 新值列；執行時重開表單比對，
 *   任何一欄不符就拒絕；送出後再讀回比對。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsTools {

	/**
	 * 設定區塊：key => 定義。
	 * page：後台頁 slug；tab：固定分頁；tabs：可帶 tab 參數；match：表單條件；group：類別；const：add-on 版本常數（有才列）；
	 * writable：只開放這些欄位（regex）。
	 */
	private const SECTIONS = [
		'discount_settings' => [ 'label' => '折扣設定（套用方式、門檻基準、取整、贈品顯示）', 'page' => 'ys-ec-discount-settings', 'match' => [ 'id' => 'ys-ec-discount-settings-form' ], 'group' => 'promotion', 'writable' => '/^(discount_apply_mode|ys_discount_tier_badge_mode|price_rounding|discount_threshold_(gift_offer_all|gift_offer_product|gift_all|gift_product|shipping_all|shipping_product)|ys_ec_gift_checkout_card_title|ys_ec_gift_checkout_reminder)$/', 'writable_note' => 'discount_apply_mode（套用模式）、ys_discount_tier_badge_mode（限定等級活動標籤給誰看）、price_rounding（折扣後金額取整：3.0.2 起捨去與進位先對應付金額取整，新台幣以元、美元以分）、discount_threshold_*（滿額門檻的計算基準）、ys_ec_gift_checkout_card_title、ys_ec_gift_checkout_reminder', 'source' => 'Admin/YSDiscountAdmin.php render_settings' ],
		'credit_settings'   => [ 'label' => '購物金設定（折抵條件、上限、到期）', 'page' => 'ys-ec-credit-settings', 'match' => [ 'id' => 'ys-ec-credit-settings-form' ], 'group' => 'promotion', 'fields' => [ 'credit_enabled', 'credit_redeem_condition', 'credit_simple_cap', 'credit_simple_cap_type', 'credit_tiers_threshold[]', 'credit_tiers_cap[]', 'credit_tiers_cap_type[]', 'credit_tier_unlimited', 'credit_allow_custom_amount', 'credit_expire_days', 'credit_expiry_reminder_enabled', 'credit_expiry_reminder_days', 'referral_enabled', 'referral_referrer_reward', 'referral_referee_reward' ], 'writable_note' => 'credit_enabled（購物金總開關）、credit_redeem_condition、credit_simple_cap、credit_simple_cap_type、credit_tiers_threshold[]、credit_tiers_cap[]、credit_tiers_cap_type[]、credit_tier_unlimited（折抵條件、上限與階梯）、credit_allow_custom_amount（結帳折抵方式）、credit_expire_days（有效天數）、credit_expiry_reminder_enabled、credit_expiry_reminder_days（到期提醒）、referral_enabled、referral_referrer_reward、referral_referee_reward（推薦獎勵）；金額照商店幣別位數、獎勵與天數要整數，不幫忙四捨五入', 'source' => 'Admin/YSCreditAdmin.php render_settings（YS CART 3.0.2 eff23c61）' ],
		'invoice_settings'  => [ 'label' => '電子發票設定（服務、自動開立、作廢）', 'page' => 'ys-ec-invoice-settings', 'match' => [ 'id' => 'ys-ec-invoice-settings-form' ], 'group' => 'invoice', 'writable' => '/^(auto_issue_trigger|auto_issue_delay_days|max_retries)$/', 'writable_note' => 'auto_issue_trigger（自動開立時機）、auto_issue_delay_days（延後天數）、max_retries（失敗重試次數）（開立方式、切換發票服務、取消自動作廢不開放）', 'source' => 'REST admin/invoice/settings' ],
		'print_settings'    => [ 'label' => '列印設定', 'page' => 'ys-ec-print-settings', 'match' => [ 'id' => 'ys-ec-print-settings-form' ], 'group' => 'store', 'fields' => [ 'invoice_enabled', 'shipping_enabled', 'mark_status_on_print', 'print_mark_status', 'send_email_on_print', 'send_email_status', 'temp_retention_days' ], 'writable_note' => 'invoice_enabled、shipping_enabled（INVOICE 與出貨單列印）、mark_status_on_print、print_mark_status（列印後切換的狀態，YS CART 只給已付款類）、send_email_on_print、send_email_status（列印後寄通知信）、temp_retention_days（1～90 天）', 'source' => 'templates/admin/print/settings.php＋Api/Admin/YSPrintAdminController.php sanitize_settings（YS CART 3.0.2 eff23c61）' ],
		'advanced_ui'       => [ 'label' => '進階介面（後台殼層、儀表板小工具）', 'page' => 'ys-cart-platform-advanced-ui', 'match' => [ 'has_field' => 'ys_ec_advanced_ui_nonce' ], 'group' => 'platform', 'fields' => [ 'ys_ec_admin_menu_mode', 'admin_shell_redirect_dashboard', 'admin_shell_content_bridge_enabled', 'dashboard_widget_enabled', 'dashboard_widget_show_orders', 'dashboard_widget_show_sparkline', 'dashboard_widget_cache_ttl' ], 'blocked' => [ 'admin_shell_wp_chrome_toggle_scope' => self::WHO_CAN_TOGGLE, 'admin_shell_wp_chrome_toggle_roles' => self::WHO_CAN_TOGGLE, 'admin_shell_wp_chrome_toggle_user_ids' => self::WHO_CAN_TOGGLE, 'dashboard_widget_roles' => '「誰看得到控制台的 YS CART 小工具」是權限設定（小工具會顯示訂單與營收），不能經 MCP 改；請網站管理員到後台改。' ], 'writable_note' => 'ys_ec_admin_menu_mode（後台選單模式）、admin_shell_redirect_dashboard、admin_shell_content_bridge_enabled、dashboard_widget_enabled、dashboard_widget_show_orders、dashboard_widget_show_sparkline、dashboard_widget_cache_ttl（60～3600 秒）（誰能切換 WordPress 原生介面、誰看得到小工具是權限設定，不開放；切換權限設成「只有自己」時整頁不能經 MCP 存）', 'source' => 'Admin/YSAdvancedUiAdmin.php save()＋templates/admin/whitelabel/advanced-ui.php（YS CART 3.0.2 eff23c61）' ],
		'whitelabel'        => [ 'label' => '白牌設置（後台 Logo、頁尾文字）', 'page' => 'ys-cart-whitelabel', 'match' => [ 'has_field' => [ 'logo_url', '_ys_ec_redirect' ] ], 'group' => 'platform', 'fields' => [ 'logo_url', 'footer_text', 'show_avatar' ], 'writable_note' => 'logo_url（文字；只收本站網址，或清空；不收空白、控制字元、引號、反斜線、角括號這類 YS CART 存檔時會刪掉的字元）、footer_text（文字；不收圖片、iframe、樣式等會自動載入外部資源的寫法，也不收控制字元）、show_avatar（帳號頭像）', 'source' => 'templates/admin/whitelabel/settings.php＋Api/Admin/YSWhiteLabelAdminController.php（YS CART 3.0.2 eff23c61）' ],
		'payment_setup'     => [ 'label' => '金流設置：啟用哪些付款方式', 'page' => 'ys-ec-payment-setup', 'match' => [ 'id' => 'ys-ec-payment-setup-form' ], 'group' => 'payment', 'writable' => '/^gateway_enabled\[\]$/', 'writable_note' => 'gateway_enabled[]（啟用哪些付款方式）', 'source' => 'Admin/YSPaymentSetupAdmin.php' ],
		'shipping_enabled'  => [ 'label' => '物流設置：運送方式、運費、免運門檻', 'page' => 'ys-ec-shipping', 'tab' => 'enabled', 'match' => [ 'id' => 'ys-ec-shipping-enabled-form' ], 'group' => 'shipping', 'fields' => [ 'shipping_enabled[]', 'shipping_payuni_home_surcharges[island_surcharge]', 'shipping_payuni_home_surcharges[weight_surcharge_threshold]', 'shipping_payuni_home_surcharges[weight_surcharge_per_kg]' ], 'method_fields' => [ 'shipping_base_fee', 'shipping_free_threshold', 'shipping_description', 'shipping_description_hidden' ], 'writable_note' => 'shipping_enabled[]（啟用哪些物流方式）、shipping_base_fee[物流方式 ID]、shipping_free_threshold[物流方式 ID]、shipping_description[物流方式 ID]、shipping_description_hidden[物流方式 ID]（物流方式 ID 要是這個站的物流方式）、shipping_payuni_home_surcharges[island_surcharge]、[weight_surcharge_threshold]、[weight_surcharge_per_kg]（PayUni 黑貓宅配加價）（自動建物流單不開放）', 'source' => 'Admin/YSShippingAdmin.php render_enabled_tab()＋save_shipping_enabled_configuration()（YS CART 3.0.2 eff23c61）' ],
		'shipping_cod'      => [ 'label' => '物流設置：貨到付款', 'page' => 'ys-ec-shipping', 'tab' => 'cod', 'match' => [ 'id' => 'ys-ec-shipping-cod-form' ], 'group' => 'shipping', 'writable' => '/^cod_methods\[\]$/', 'writable_note' => 'cod_methods[]', 'source' => 'Admin/YSShippingAdmin.php' ],
		'payuni'            => [ 'label' => 'PayUni 統一金流（非憑證欄位）', 'page' => 'ys-ec-payuni', 'tabs' => true, 'match' => [ 'id' => 'ys-ec-payuni-settings-form' ], 'group' => 'payment', 'writable' => '/^(payuni_(credit|atm|cvs|linepay|jkopay|applepay|aftee)_enabled|payuni_(atm|cvs)_expire_days|payuni_ship_(711|711_c2c|home)_enabled|payuni_tcat_delivery_time)$/', 'writable_note' => '各付款方式與物流的 *_enabled 開關、ATM／超商繳費期限、黑貓配送時段', 'source' => 'Admin/YSPayuniAdmin.php' ],
		'shopline'          => [ 'label' => 'SHOPLINE Payments（非憑證欄位）', 'page' => 'ys-ec-shopline', 'tabs' => true, 'match' => [ 'id' => 'ys-ec-shopline-settings-form' ], 'group' => 'payment', 'writable' => '/^(shopline_(credit|atm|linepay|jkopay|applepay|bnpl)_enabled|shopline_atm_expire_days)$/', 'writable_note' => '各付款方式的 *_enabled 開關（總開關不開放）、ATM 繳費期限', 'source' => 'Admin/YSShoplineAdmin.php' ],
		'ecpay'             => [ 'label' => '綠界 ECPay 金流物流（非憑證欄位）', 'page' => 'ys-provider-ecpay', 'tabs' => true, 'match' => [ 'id' => 'ys-cart-ecpay-settings-form' ], 'group' => 'payment', 'const' => 'YS_CART_ECPAY_VERSION', 'writable' => '/^ys_ec_ecpay_(credit|atm|webatm|cvs|barcode|credit_installment|unionpay|applepay|twqr|weixin|bnpl|ecpg_credit|ship_family|ship_family_c2c|ship_unimart|ship_unimart_c2c|ship_hilife|ship_hilife_c2c|ship_unimart_freeze|ship_tcat|ship_tcat_chilled|ship_tcat_frozen|ship_post)_enabled$/', 'writable_note' => '各付款方式與物流的 ys_ec_ecpay_*_enabled 開關（總開關不開放）', 'source' => 'ys-cart-ecpay Admin/EcpaySettings.php' ],
		'newebpay'          => [ 'label' => '藍新 NewebPay（非憑證欄位）', 'page' => 'ys-provider-newebpay', 'tabs' => true, 'match' => [ 'has_field' => 'ys_ec_newebpay_tab' ], 'group' => 'payment', 'const' => 'YS_CART_NEWEBPAY_VERSION', 'writable' => '/^(ys_ec_newebpay_(credit|installment|atm|cvs|barcode|linepay|applepay)_enabled|ys_ec_newebpay_(atm|cvs|barcode)_expire_days|shipping_ys_ec_newebpay_ship_(711_c2c|family_c2c|hilife_c2c|ok_c2c|711_b2c)_enabled)$/', 'writable_note' => '各付款方式與物流的 *_enabled 開關、ATM／超商／條碼繳費期限', 'source' => 'ys-cart-newebpay YSNewebpaySettings.php' ],
		'jkopay'            => [ 'label' => '街口支付（非憑證欄位）', 'page' => 'ys-provider-jkopay', 'tabs' => true, 'match' => [ 'method' => 'post', 'has_field' => '_wpnonce' ], 'group' => 'payment', 'const' => 'YS_CART_JKOPAY_VERSION', 'writable' => '/^ys_ec_jkopay_qr_valid_time$/', 'writable_note' => 'ys_ec_jkopay_qr_valid_time（付款方式類型含定期扣款，不開放）', 'source' => 'ys-cart-jkopay YSJkopaySettings.php' ],
		'paynow'            => [ 'label' => 'PayNow 金流物流（非憑證欄位）', 'page' => 'ys-provider-paynow', 'tabs' => true, 'match' => [ 'method' => 'post', 'action_contains' => 'admin-post.php' ], 'group' => 'payment', 'const' => 'YS_CART_PAYNOW_VERSION', 'writable' => '/(?!)/', 'writable_note' => '（沒有，這個區塊只能讀）', 'source' => 'ys-cart-paynow Admin/PaynowSettings.php' ],
		'hct'               => [ 'label' => '新竹物流（非憑證欄位）', 'page' => 'ys-provider-hct', 'match' => [ 'id' => 'ys-cart-hct-settings-form' ], 'group' => 'shipping', 'const' => 'YS_CART_HCT_VERSION', 'writable' => '/(?!)/', 'writable_note' => '（沒有，這個區塊只能讀）', 'source' => 'ys-cart-hct Admin/SettingsPage.php' ],
		'giveme'            => [ 'label' => 'Giveme 電子發票（非憑證欄位）', 'page' => 'ys-provider-giveme', 'match' => [ 'method' => 'post', 'has_field' => '_wpnonce' ], 'group' => 'invoice', 'const' => 'YS_GIVEME_EINVOICE_VERSION', 'writable' => '/^(enable_(member|mobile|cdc)_carrier|enable_donate)$/', 'writable_note' => 'enable_member_carrier、enable_mobile_carrier、enable_cdc_carrier、enable_donate（前台可選的載具與捐贈；provider 總開關、課稅別、API 紀錄不開放）', 'source' => 'ys-cart-giveme-einvoice templates/admin/settings.php' ],
		'shipping_date'     => [ 'label' => '出貨日設定', 'page' => 'ys-cart-shipping-date', 'match' => [ 'id' => 'ys-cart-shipping-date-form' ], 'group' => 'shipping', 'const' => 'YS_CART_SHIPPING_DATE_VERSION', 'writable' => '/^ys_cart_shipping_date_settings\[(enabled|main_store_enabled|onepage_enabled|required|label|min_days|max_days)\]$/', 'writable_note' => 'ys_cart_shipping_date_settings[enabled／main_store_enabled／onepage_enabled／required／label／min_days／max_days]', 'source' => 'ys-cart-shipping-date Admin/SettingsPage.php（options.php）' ],
		'content_access'    => [ 'label' => '內容權限：閱讀追蹤', 'page' => 'ys-ca-content-access', 'match' => [ 'id' => 'ys-ca-settings-form' ], 'group' => 'addon', 'const' => 'YS_CA_VERSION', 'fields' => [ 'ys_ca_read_tracking_enabled' ], 'writable_note' => 'ys_ca_read_tracking_enabled（我的帳號內記錄已閱讀）', 'source' => 'ys-cart-content-access src/Admin/YSPackagePage.php＋YSAdminMenu::register_settings（options.php，4509c3c）' ],
		'mt_policy'         => [ 'label' => '多溫層：啟用政策', 'page' => 'ys-cart-multi-temperature', 'match' => [ 'has_field' => 'policy_enabled' ], 'group' => 'shipping', 'const' => 'YS_MT_VERSION', 'writable' => '/^policy_enabled$/', 'writable_note' => 'policy_enabled', 'source' => 'REST admin/multi-temperature/policy' ],
		'mt_display'        => [ 'label' => '多溫層：前台卡片標籤', 'page' => 'ys-cart-multi-temperature', 'match' => [ 'has_field' => 'card_tags' ], 'group' => 'store', 'const' => 'YS_MT_VERSION', 'fields' => [ 'card_tags' ], 'writable_note' => 'card_tags（商品卡溫層標籤：只顯示非預設溫層、全部顯示、不顯示）', 'source' => 'ys-cart-multi-temperature templates/admin/temperature-layers.php＋TemperatureLayerAdmin save_display（v1.2.3）' ],
	];

	/** 進階介面「誰能切換 WordPress 原生介面」三欄的拒絕原因。 */
	private const WHO_CAN_TOGGLE = '「誰能切換 WordPress 原生介面」（範圍、角色、帳號 ID）是權限設定，不能經 MCP 改；請網站管理員到後台改。';

	/** 購物金設定的金額欄（YS CART 以 YSPriceHelper::input_amount() 照商店幣別位數存，超過位數會被捨去）。 */
	private const CREDIT_MONEY = [
		'credit_simple_cap'        => '無條件折抵上限',
		'credit_tiers_threshold[]' => '折抵門檻',
		'credit_tiers_cap[]'       => '折抵上限',
	];

	/**
	 * 整數欄位與範圍：區塊 => 欄位 => [ 最小, 最大, 名稱, 0 也可以 ]。YS CART 存檔時會取整（absint）或夾到範圍內，
	 * 這裡先擋，核准的人看到的就是會存的值。
	 */
	private const INT_FIELDS = [
		'credit_settings' => [
			'credit_expire_days'          => [ 0, 36500, '購物金有效天數', false ],
			'credit_expiry_reminder_days' => [ 1, 30, '提前幾天提醒', false ],
			'referral_referrer_reward'    => [ 0, YSCartWriteTools::MAX_AMOUNT, '推薦人獎勵金額', false ],
			'referral_referee_reward'     => [ 0, YSCartWriteTools::MAX_AMOUNT, '被推薦人獎勵金額', false ],
		],
		'print_settings'  => [
			'temp_retention_days' => [ 1, 90, '暫存檔保留天數', false ],
		],
		'advanced_ui'     => [
			'dashboard_widget_cache_ttl' => [ 60, 3600, '小工具快取秒數', false ],
		],
		'store_search'    => [
			'ys_ec_search_cache_ttl' => [ 30, 3600, '搜尋快取秒數', true ],
		],
	];

	/** 前台配色的 17 個色票（YS CART 3.0.2 YSSettingsAdmin::get_fe_color_definitions()）。 */
	private const STYLE_COLORS = [ 'fe_primary_color', 'fe_primary_dark', 'fe_primary_light', 'fe_primary_bg', 'fe_btn_color', 'fe_btn_hover', 'fe_card_bg', 'fe_text_color', 'fe_text_muted', 'fe_border_color', 'fe_link_color', 'fe_success_color', 'fe_warning_color', 'fe_danger_color', 'fe_heading_color', 'fe_price_color', 'fe_sale_badge_color' ];

	/** 頁尾文字不收的寫法：會讓每一頁後台自動向外部載入東西的標籤與屬性（YS CART 用 wp_kses_post 過濾，圖片與行內樣式會留下來）。 */
	private const FOOTER_AUTOLOAD = '/<\s*(img|iframe|frame|video|audio|source|track|picture|object|embed|link|svg|script|style|meta|base|form|input)\b|\b(src|srcset|background|poster|data)\s*=|\burl\s*\(|@import/i';

	/**
	 * 一律白名單的區塊類別：金流、物流、電子發票。只開放 SECTIONS 的 writable 明列的欄位；沒有 writable 的區塊整個只能讀。
	 * 電子發票（fin）：invoice_settings、giveme 有白名單；SmilePay、Amego 這一版沒有設定區塊（settings-update 直接拒絕），
	 * 之後加進 SECTIONS 也會自動套用這裡的規則。
	 */
	private const GUARDED_GROUPS = [ 'payment', 'shipping', 'invoice' ];

	/** 守門區塊裡名稱含這些字的欄位一律不能寫（測試模式、沙盒、環境、模式、通知、返回、回呼、webhook、網址、端點、網域）。 */
	private const PAYMENT_DENY = '/(test|sandbox|env|mode|notify|return|callback|webhook|url|endpoint|domain)/i';

	/** 商店設定分頁（YSSettingsAdmin::get_nav_pages() 讀不到時的備援）。 */
	private const STORE_TABS = [ 'general', 'pricing', 'notifications', 'product_images', 'shop', 'style', 'search', 'seo', 'checkout', 'temperature', 'subscription', 'birthday', 'legal', 'security', 'advanced' ];

	/**
	 * 商店設定分頁的白名單（YS CART 3.0.2.1 YSSettingsAdmin 各 save_* 收的欄位逐一審過；沒列的分頁與欄位一律只能讀）。
	 * 每頁 [ 規則, 說明 ]：規則是欄位名陣列（逐欄列名：樣式、搜尋兩頁）或整串完全比對的 regex（各名稱明列）。
	 * 拿掉的：基本設定的管理員信箱（訂單通知收件人）、結帳設定的付款對帳（payment_reconcile_*）與 AFTEE 強制台灣（付款行為）、
	 * 商店頁的篩選安全開關、生日頁的「立即發放」、隱私頁的會員刪除處置（清除會匿名化會員資料）。
	 */
	private const STORE_WRITABLE = [
		'general'        => [ '/^(shop_name|default_country|shop_tax_id|shop_phone|shop_email|shop_zipcode|shop_address|shop_logo_attachment_id)$/', '商店名稱、國家、統一編號、電話、聯絡信箱、地址、Logo（管理員信箱不開放）' ],
		'pricing'        => [ '/^cost_calculation_enabled$/', 'cost_calculation_enabled（成本計算）' ],
		'notifications'  => [ '/^(admin_order_notifications_enabled|admin_order_notification_sound_enabled|admin_order_notification_interval)$/', '後台新訂單通知的開關、音效、間隔' ],
		'seo'            => [ '/^(ys_ec_llms_txt_mode|ys_ec_public_catalog_routes_mode)$/', 'llms.txt 與公開商品目錄的輸出模式' ],
		'product_images' => [ '/^(product_lightbox|ys_ec_product_image_ratio|ys_ec_product_image_ratio_custom|ys_ec_product_detail_image_ratio|ys_ec_product_detail_image_ratio_custom)$/', '燈箱與商品圖片比例' ],
		'legal'          => [ '/^(privacy_policy_url|terms_of_service_url)$/', '隱私權政策與服務條款連結（會員刪除處置不開放）' ],
		'checkout'       => [ '/^(ys_ec_guest_checkout_enabled|ys_ec_guest_email_optional|order_pending_timeout|bank_transfer_wait_days|checkout_order_note|checkout_close_lname|ys_ec_orderer_address_enabled|ys_ec_register_address_enabled|ys_ec_profile_address_enabled|ys_ec_show_id_number|ys_ec_auto_complete_digital_orders|ys_ec_shipping_countries\[\]|ys_ec_cart_user_expiry_days|ys_ec_cart_guest_expiry_days|ys_ec_scoped_cart_expiry_days)$/', '訪客結帳、訪客免 Email（3.0.2；已啟用電子發票時 YS CART 鎖住不能開）、待付款逾時、轉帳等待天數、結帳欄位、運送國家、購物車保留天數（付款對帳、AFTEE 強制台灣不開放）' ],
		'style'          => [ [ ...self::STYLE_COLORS, 'ys_ec_login_appearance' ], '前台配色 17 個色票（fe_primary_color、fe_primary_dark、fe_primary_light、fe_primary_bg、fe_btn_color、fe_btn_hover、fe_card_bg、fe_text_color、fe_text_muted、fe_border_color、fe_link_color、fe_success_color、fe_warning_color、fe_danger_color、fe_heading_color、fe_price_color、fe_sale_badge_color）與登入頁外觀 ys_ec_login_appearance（色票旁的 *_hex 文字欄不用改，改色票欄就好）' ],
		'shop'           => [ '/^(ys_ec_feature_(product_url|category_url|category_seo|ajax_search|floating_cart|sidebar_filters|brands|sidebar_categories|widgets|catalog_pretty_url|checkout_partition_url)|ys_ec_product_url_base|ys_ec_shop_columns|ys_ec_product_list_template|ys_ec_product_button_align|ys_ec_shop_sidebar|ys_ec_product_detail_sidebar|ys_ec_shop_columns_mobile|ys_ec_shop_mobile_force)$/', '功能模組開關、商品網址前綴、商店頁版型（篩選安全開關不開放）' ],
		'search'         => [ [ 'ys_ec_search_scopes[]', 'ys_ec_search_custom_post_types[]', 'ys_ec_search_excluded_ids', 'ys_ec_search_excluded_slugs', 'ys_ec_search_cache_ttl', 'ys_ec_search_fuzzy_enabled', 'ys_ec_search_placeholder', 'ys_ec_search_keywords', 'ys_ec_search_keyword_mode', 'ys_ec_search_mega_enabled', 'ys_ec_sidebar_show_counts', 'ys_ec_search_button_bg', 'ys_ec_search_button_text', 'ys_ec_search_border_color', 'ys_ec_search_accent_color' ], '搜尋範圍 ys_ec_search_scopes[]、自訂文章類型 ys_ec_search_custom_post_types[]、排除 ID 與 slug、快取秒數 ys_ec_search_cache_ttl（0 或 30～3600）、模糊搜尋、提示文字、關鍵字與排序、Mega 搜尋、側邊欄計數 ys_ec_sidebar_show_counts、搜尋框四個配色' ],
		'birthday'       => [ '/^(birthday_register_mode|birthday_lock_after_set|birthday_fill_coupon_id|birthday_enabled|birthday_issue_timing|birthday_coupon_template_ids\[\]|birthday_coupon_template_days\[\])$/', '生日欄位、生日禮開關、發放時機與券（「立即發放」不開放）' ],
	];

	/** 整頁只能讀的商店設定分頁與原因（沒列在 STORE_WRITABLE、也不在這裡的分頁：add-on 或新版加的，預設只能讀）。 */
	private const STORE_READ_ONLY = [
		'security'     => '「安全／反濫用」（註冊登入速率限制、信任代理）改了可能讓限流失效，或讓偽造的來源 IP 被信任（YS CART 3.0.2.1 起也影響 ERP／POS API 金鑰的來源判定），只能由網站管理員在後台改。',
		'advanced'     => '「進階設定」（日誌、Cloudflare Turnstile 人機驗證）關掉屬於安全降級，只能由網站管理員在後台改。',
		'subscription' => '「訂閱設定」（續約訂單產生時機、自動扣款延遲）牽涉扣款，只能由網站管理員在後台改。',
		'temperature'  => '「多溫層」總開關開錯會讓整站加不進購物車，請網站管理員用多溫層啟用精靈處理。',
		'product_tabs' => '「商品頁籤」是可排序的清單，一般設定工具改不了；請用 yscart-global-tabs-get 讀、yscart-global-tabs-update 改（永遠要核准）。',
		'readiness'    => '「升級就緒」只有診斷，沒有可存的設定。',
	];

	/** 各類別的預覽提醒。 */
	private const GROUP_WARNINGS = [
		'payment'   => '這是金流設定：會影響顧客能用哪些付款方式、是否走測試環境。金鑰與憑證欄位不在可改範圍。',
		'shipping'  => '這是物流設定：運費、免運門檻、可用運送方式會立刻影響結帳金額。',
		'promotion' => '這是折扣／購物金設定：會立刻影響結帳金額與折抵規則。',
		'invoice'   => '這是電子發票設定：會影響之後的發票自動開立與作廢。',
	];

	/** 各區塊的預覽提醒：區塊 => 欄位（'*'＝改這個區塊一律提醒）=> 文字。 */
	private const SECTION_WARNINGS = [
		'credit_settings' => [
			'credit_enabled'           => '購物金總開關：關掉後結帳折抵、回饋發放與到期排程都停；已開著結帳頁、勾了購物金折抵的顧客送出時會被要求重新確認金額。',
			'credit_expire_days'       => '調整有效天數只影響之後新增的購物金；退款退回、找不到原扣抵紀錄的那部分，到期日會依新天數重算（可能延長或縮短），個別顧客的可用餘額可能增加或減少。',
			'referral_enabled'         => '推薦獎勵會在被推薦人首筆符合的訂單付款成功時，自動發購物金給雙方。',
			'referral_referrer_reward' => '推薦獎勵金額是自動發放的購物金（等同發給顧客可折抵的錢），之後每一筆符合的推薦都照新金額發。',
			'referral_referee_reward'  => '推薦獎勵金額是自動發放的購物金（等同發給顧客可折抵的錢），之後每一筆符合的推薦都照新金額發。',
		],
		'print_settings'  => [
			'mark_status_on_print' => '列印出貨單後會自動把訂單切到指定狀態（YS CART 只給已付款類狀態），切狀態可能觸發該狀態的通知信與後續流程。',
			'print_mark_status'    => '列印出貨單後會自動把訂單切到指定狀態（YS CART 只給已付款類狀態），切狀態可能觸發該狀態的通知信與後續流程。',
			'send_email_on_print'  => '列印後會寄「寄送的通知信狀態」對應的通知信給顧客；選錯狀態（例如已取消、已退款）顧客會收到不符實情的信。',
			'send_email_status'    => '列印後會寄這個狀態的通知信給顧客；選錯狀態（例如已取消、已退款）顧客會收到不符實情的信。',
		],
		'advanced_ui'     => [
			'ys_ec_admin_menu_mode' => '後台選單模式會改變所有管理員看到的後台選單與版面；有裝 YS MENU（YS Admin Menu）的站請確認兩邊的選單設定不衝突。',
			'*'                     => 'YS CART 存這頁時會把「只有自己能切換原生介面」的那位管理員記成按儲存的帳號（YS MCP 的綁定帳號）；目前不是「只有自己」模式，所以不影響誰能切換。',
		],
		'whitelabel'      => [
			'*' => '白牌設定會出現在每一頁後台（Logo、頁尾文字、帳號頭像）；頁尾文字由 YS CART 用 wp_kses_post 過濾。',
		],
		'mt_display'      => [
			'card_tags' => '商品卡、搜尋結果與商品頁的溫層標籤會立刻跟著改（溫層規則啟用後才會出現在前台）。',
		],
	];

	/** 表單讀取工具支援的種類（不含 record 種類，那些由 YSCartRecordTools::KINDS 提供）。 */
	private const FORM_KINDS = [ 'product', 'order', 'member' ];

	/** 訂單詳情頁的各張表單（觸發欄位）。 */
	private const ORDER_FORMS = [
		'status'        => 'change_status_order_id',
		'note'          => 'admin_note_order_id',
		'shipping'      => 'manual_shipping_order_id',
		'address'       => 'update_address_order_id',
		'customer_info' => 'update_customer_info_order_id',
	];

	/* ───────────── 權限 ───────────── */

	/**
	 * 設定權限（manage_options＋商店設定頁可見）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can( $input = null ) {
		$sec  = is_array( $input ) ? self::resolve( $input ) : null;
		$page = is_array( $sec ) ? $sec['page'] : 'ys-ec-settings';
		return YSCartEnv::can( $page, '管理 YS CART 設定' );
	}

	/**
	 * 表單讀取權限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_form( $input = null ) {
		$kind = is_array( $input ) ? (string) ( $input['kind'] ?? '' ) : '';
		$page = [
			'product' => YSCartEnv::PAGE_PRODUCTS,
			'order'   => YSCartEnv::PAGE_ORDERS,
			'member'  => YSCartEnv::PAGE_MEMBERS,
		][ $kind ] ?? ( YSCartRecordTools::KINDS[ $kind ]['page'] ?? '' );
		return YSCartEnv::can( $page, '讀取 YS CART 後台表單' );
	}

	/* ───────────── 區塊列表 ───────────── */

	/**
	 * 這個網站有的設定區塊。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function sections( $input = null ) {
		unset( $input );
		$out = [];
		foreach ( self::store_tabs() as $slug => $label ) {
			$out[] = [
				'section' => 'store_' . $slug,
				'label'   => '商店設定：' . $label,
				'group'   => in_array( $slug, [ 'pricing', 'checkout' ], true ) ? 'checkout' : 'store',
				'note'    => isset( self::STORE_WRITABLE[ $slug ] ) ? '只開放 ' . self::STORE_WRITABLE[ $slug ][1] . '。' : '只能讀：' . self::store_read_only_text( $slug ),
			];
		}
		foreach ( self::SECTIONS as $key => $def ) {
			if ( isset( $def['const'] ) && ! defined( $def['const'] ) ) {
				continue;
			}
			$row = [
				'section' => $key,
				'label'   => $def['label'],
				'group'   => $def['group'],
			];
			if ( ! empty( $def['tabs'] ) ) {
				$row['tabs'] = '有分頁：settings-get 不帶 tab 時讀預設分頁，回傳的 tabs 列出其他分頁。';
			}
			$guarded = in_array( (string) $def['group'], self::GUARDED_GROUPS, true );
			if ( isset( $def['writable'] ) || isset( $def['fields'] ) ) {
				$row['note'] = '只開放 ' . (string) ( $def['writable_note'] ?? '' ) . ( $guarded ? '；測試模式、環境、回呼網址類欄位一律不開放。' : '。' );
			} else {
				$row['note'] = '只能讀，沒有開放經 MCP 修改的欄位。';
			}
			$provider = YSCartEnv::provider_for_page( (string) $def['page'] );
			if ( null !== $provider ) {
				$row['provider']  = $provider['name'];
				$row['page']      = (string) $def['page'];
				$row['available'] = $provider['enabled'];
				if ( ! $provider['enabled'] ) {
					$row['note'] = self::provider_disabled_text( $provider['name'], (string) $def['group'] );
				}
			}
			$out[] = $row;
		}
		return [
			'sections' => $out,
			'rules'    => '秘密欄位（金鑰、密碼、權杖）只回「已設定／未設定」；金流物流憑證遮蔽到剩後 4 碼；兩者都不能經 MCP 修改。每個區塊與商店設定分頁都是白名單（逐欄列名，沒列的欄位一律不能改）：只開放 note 列出的欄位。改設定一律要管理員核准。',
			'other'    => '商品頁籤用 yscart-global-tabs-get／update（全站）與 yscart-product-tabs-get／update（單件商品）；自訂物流用 yscart-custom-shipping-list／update；ERP／POS API 金鑰只能用 yscart-api-keys-list 看中繼資料。',
			'not_open' => 'Email 範本內文、Webhook、社群登入、AI 設定、頁面對應、門市自取地點、物流限制規則、供應商開關、銀行轉帳的收款帳戶（新增、修改、刪除轉帳方式）、ERP／POS API 金鑰的建立、輪替、暫停、撤銷與 secret 這一版不開放。',
		];
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * 讀一個設定區塊。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$sec   = self::resolve( $input );
		if ( is_wp_error( $sec ) ) {
			return $sec;
		}
		$res = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $sec ) {
				return YSCartAdmin::load_form( $s, $sec['path'], $sec['match'] );
			}
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$form   = $res['form'];
		$fields = YSCartFormOps::fields( $form, self::writable_cb( $sec ), (int) ( $input['max_choices'] ?? 60 ) );
		$out    = [
			'section'  => $sec['key'],
			'label'    => $sec['label'],
			'group'    => $sec['group'],
			'fields'   => $fields,
			'hash'     => YSCartFormOps::hash( $form ),
			'note'     => '要改：把要改的欄位放進 settings-update 的 changes，並把這裡讀到的 value 原樣放進 expected。checkbox 用 true／false，多選與 name[] 用陣列。',
		];
		if ( '' !== $sec['tab'] ) {
			$out['tab'] = $sec['tab'];
		}
		if ( $sec['tabs'] ) {
			$out['tabs'] = self::tabs_in( (string) ( $res['html'] ?? '' ), $sec['page'] );
		}
		return $out;
	}

	/* ───────────── 改（永遠核准） ───────────── */

	/**
	 * 改設定的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 改設定的預覽（前後值）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$diff     = YSCartFormOps::diff_rows( $plan['changes'], $plan['expected'] );
		$warnings = [ '執行時會重開後台表單比對現值；任何一欄和 expected 不同就不送出。' ];
		$group    = $plan['section']['group'];
		if ( isset( self::GROUP_WARNINGS[ $group ] ) ) {
			array_unshift( $warnings, self::GROUP_WARNINGS[ $group ] );
		}
		if ( 'checkout' === $group ) {
			array_unshift( $warnings, '這是結帳／價格相關設定（稅、幣別、結帳流程），會立刻影響顧客付的金額或結帳步驟。' );
		}
		if ( array_key_exists( 'ys_ec_guest_email_optional', $plan['changes'] ) && YSCartForm::truthy( $plan['changes']['ys_ec_guest_email_optional'] ) ) {
			$warnings[] = '開啟「訪客結帳可不填電子信箱」後，沒填信箱的訪客收不到訂單成立、出貨與到貨通知信；登入會員、建立帳號、選 ATM、匯款、超商代碼等會寄繳費資訊的付款方式，以及已啟用電子發票時，YS CART 仍會要求填寫。';
		}
		foreach ( self::SECTION_WARNINGS[ (string) $plan['section']['key'] ] ?? [] as $field => $text ) {
			if ( '*' === $field || array_key_exists( $field, $plan['changes'] ) ) {
				$warnings[] = $text;
			}
		}
		if ( array_key_exists( 'price_rounding', $plan['changes'] ) ) {
			$warnings[] = 'YS CART 3.0.2 起，「無條件捨去」「無條件進位」先對折扣後的應付金額取整再算回折扣額；「四捨五入」對折扣額取整、剛好一半取偶數。新台幣以元、美元以分計算；既有訂單不受影響。';
		}
		return [
			'summary'  => '改「' . $plan['section']['label'] . '」' . ( '' !== $plan['section']['tab'] ? '（分頁 ' . $plan['section']['tab'] . '）' : '' ) . '：' . ( [] !== $diff['parts'] ? implode( '、', array_slice( $diff['parts'], 0, 6 ) ) : '（值都和現在一樣）' ),
			'rows'     => $diff['rows'],
			'warnings' => $warnings,
		];
	}

	/**
	 * 改設定。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$sec    = $plan['section'];
		$result = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $sec, $plan ) {
				$res = YSCartFormOps::submit_form(
					$s,
					$sec['path'],
					$sec['match'],
					static function ( YSCartForm $form ) use ( $plan, $sec ) {
						if ( 'advanced_ui' === $sec['key'] ) {
							$why = self::advanced_ui_scope_error( (string) $form->value( 'admin_shell_wp_chrome_toggle_scope' ) );
							if ( null !== $why ) {
								return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', $why );
							}
						}
						$ok = YSCartFormOps::check_expected( $form, $plan['expected'] );
						return is_wp_error( $ok ) ? $ok : YSCartFormOps::apply( $form, $plan['changes'], self::writable_cb( $sec ) );
					},
					null
				);
				if ( is_wp_error( $res ) || ( null !== YSCartFormOps::failure( $res['notices'], '' ) && ! YSCartFormOps::redirected( $res ) ) ) {
					return $res;
				}
				$res['readback'] = YSCartFormOps::readback( $s, $sec['path'], $sec['match'], $plan['changes'] );
				return $res;
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// 存好後導回的頁面上有錯誤時看讀回：讀回一致才不當成被拒（見 YSCartFormOps::redirected()）。
		$fail = YSCartFormOps::failure( $result['notices'], '儲存「' . $sec['label'] . '」' );
		$read = YSCartFormOps::read_error( $result['readback'] ?? null );
		if ( '' !== $read ) {
			// 讀回本身失敗（重開設定頁讀不到）：不是被拒的證據，也沒有證明寫進去了，回 uncertain。
			return YSCartFormOps::unread_error(
				'儲存「' . $sec['label'] . '」',
				$result['notices'],
				$read,
				'請先用 yscart-settings-get（section=' . $sec['key'] . ( '' !== (string) $sec['tab'] ? '，tab=' . $sec['tab'] : '' ) . '）讀一次目前的值，比對這次要改的欄位：已經是要的就不用再送；還沒改到的，expected 換成讀到的值再送一次。'
			);
		}
		if ( null !== $fail && true !== ( $result['readback']['verified'] ?? null ) ) {
			return $fail;
		}
		$rb = $result['readback'];
		if ( ! $rb['verified'] && count( $rb['differs'] ) >= count( $plan['changes'] ) ) {
			return new \WP_Error(
				'ys_mcp_yscart_write_refused',
				'送出後讀回，改的欄位都沒有變（' . implode( '、', array_slice( $rb['differs'], 0, 6 ) ) . '）。YS CART 可能拒收或正規化了這些值'
				. ( [] !== $result['notices'] ? '（YS CART：' . $result['notices'][0]['text'] . '）' : '' ) . '。請重讀確認。'
			);
		}
		YSCartFormOps::log( 'YS MCP 修改設定「' . $sec['key'] . '」', [ 'section' => $sec['key'], 'tab' => $sec['tab'], 'fields' => array_keys( $plan['changes'] ) ] );
		YSCartPageCache::site( '設定' );
		$out = [
			'section'  => $sec['key'],
			'updated'  => true,
			'readback' => $rb,
			'notices'  => $result['notices'],
		];
		if ( ! $rb['verified'] ) {
			$out['warning'] = '有欄位讀回後和送出的值不同（YS CART 可能正規化或拒收）：' . implode( '、', $rb['differs'] ) . '。';
		}
		if ( null !== $fail ) {
			$out['warnings'] = [ YSCartFormOps::landed_note( $result['notices'] ) ];
		}
		return $out;
	}

	/* ───────────── 通用表單讀取 ───────────── */

	/**
	 * 讀一張 YS CART 後台表單的全部欄位（給 AI 看有哪些欄位可改；秘密與憑證遮蔽）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function form_get( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$kind  = (string) ( $input['kind'] ?? '' );
		$id    = (int) ( $input['id'] ?? 0 );
		if ( isset( YSCartRecordTools::KINDS[ $kind ] ) ) {
			$path  = YSCartRecordTools::form_path( $kind, $id, $input );
			$match = [ 'id' => YSCartRecordTools::KINDS[ $kind ]['form'] ];
			$use   = $id > 0 ? 'yscart-promotion-update（或分類、品牌的 save 工具）' : 'yscart-promotion-create（或分類、品牌的 save 工具）';
		} elseif ( 'product' === $kind ) {
			$path  = $id > 0 ? YSCartProductTools::edit_path( $id ) : 'admin.php?page=' . YSCartEnv::PAGE_PRODUCTS . '&action=new';
			$match = YSCartProductTools::MATCH;
			$use   = 'yscart-product-update 的 fields（價格、庫存、狀態、規格有專用工具）';
		} elseif ( 'order' === $kind ) {
			$section = (string) ( $input['section'] ?? 'status' );
			if ( $id <= 0 || ! isset( self::ORDER_FORMS[ $section ] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'kind=order 要給 id（訂單 ID）與 section（' . implode( '、', array_keys( self::ORDER_FORMS ) ) . '）。' );
			}
			$path  = 'admin.php?page=' . YSCartEnv::PAGE_ORDERS . '&action=view&id=' . $id;
			$match = [ 'has_field' => self::ORDER_FORMS[ $section ] ];
			$use   = 'yscart-order-* 工具';
		} elseif ( 'member' === $kind ) {
			if ( $id <= 0 ) {
				return new \WP_Error( 'ys_mcp_invalid_input', 'kind=member 要給 id（會員 ID）。' );
			}
			$path  = 'admin.php?page=' . YSCartEnv::PAGE_MEMBERS . '&action=detail&id=' . $id;
			$match = [ 'has_field' => 'birthday_reason' ];
			$use   = 'yscart-customer-birthday-update';
		} else {
			return new \WP_Error( 'ys_mcp_invalid_input', 'kind 只能是 ' . implode( '、', array_merge( self::FORM_KINDS, array_keys( YSCartRecordTools::KINDS ) ) ) . '。' );
		}
		$res = YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $path, $match ) {
				return YSCartAdmin::load_form( $s, $path, $match );
			}
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$form      = $res['form'];
		$templates = [];
		foreach ( $form->row_templates as $proto ) {
			$templates[] = $proto['name'];
		}
		return [
			'kind'          => $kind,
			'id'            => $id,
			'fields'        => YSCartFormOps::fields( $form, null, (int) ( $input['max_choices'] ?? 60 ) ),
			'hash'          => YSCartFormOps::hash( $form ),
			'row_templates' => array_slice( $templates, 0, 80 ),
			'note'          => '這是 YS CART 後台表單的現況（checkbox 是 true／false，name[] 與多選是陣列）。要改用 ' . $use . '，並把這裡的 value 原樣放進 expected。row_templates 是可以新增的列（__i__ 等佔位字換成新索引，例如 new1）。',
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 解析區塊。
	 *
	 * @param array<string, mixed> $input 輸入（section、tab）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function resolve( array $input ) {
		$key = sanitize_key( (string) ( $input['section'] ?? '' ) );
		$tab = sanitize_key( (string) ( $input['tab'] ?? '' ) );
		if ( 0 === strpos( $key, 'store_' ) ) {
			$slug = substr( $key, 6 );
			if ( ! array_key_exists( $slug, self::store_tabs() ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "沒有「{$key}」這個商店設定分頁（用 yscart-settings-sections 查）。" );
			}
			return [
				'key'   => $key,
				'label' => '商店設定：' . self::store_tabs()[ $slug ],
				'page'  => 'ys-ec-settings',
				'tab'   => $slug,
				'tabs'  => false,
				'path'  => 'admin.php?page=ys-ec-settings&tab=' . $slug,
				'match' => [ 'id' => 'ys-ec-settings-form', 'has_field' => '_ys_ec_settings_nonce' ],
				'group' => in_array( $slug, [ 'pricing', 'checkout' ], true ) ? 'checkout' : 'store',
			];
		}
		$def = self::SECTIONS[ $key ] ?? null;
		if ( null === $def || ( isset( $def['const'] ) && ! defined( $def['const'] ) ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "沒有「{$key}」這個設定區塊，或對應的 add-on 沒有啟用（用 yscart-settings-sections 查）。" );
		}
		$provider = YSCartEnv::provider_for_page( (string) $def['page'] );
		if ( null !== $provider && ! $provider['enabled'] ) {
			return new \WP_Error( 'ys_mcp_yscart_provider_disabled', self::provider_disabled_text( $provider['name'], (string) $def['group'] ) );
		}
		$fixed = (string) ( $def['tab'] ?? '' );
		if ( '' !== $tab && empty( $def['tabs'] ) && $tab !== $fixed ) {
			return new \WP_Error( 'ys_mcp_invalid_input', "「{$key}」沒有分頁，不要帶 tab。" );
		}
		$use = '' !== $fixed ? $fixed : $tab;
		return [
			'key'      => $key,
			'label'    => $def['label'],
			'page'     => $def['page'],
			'tab'      => $use,
			'tabs'     => ! empty( $def['tabs'] ),
			'path'     => 'admin.php?page=' . $def['page'] . ( '' !== $use ? '&tab=' . $use : '' ),
			'match'    => $def['match'],
			'group'    => $def['group'],
			'writable' => $def['writable'] ?? null,
		];
	}

	/**
	 * 供應商沒啟用的說明（區塊列表的 note 與讀寫時的錯誤共用）。
	 *
	 * @param string $name  供應商名稱。
	 * @param string $group 區塊類別（invoice＝發票供應商）。
	 */
	private static function provider_disabled_text( string $name, string $group ): string {
		$where = 'invoice' === $group ? '「電子發票 → 發票供應商」' : '「金物流管理 → 供應商管理」';
		return '「' . $name . '」的 add-on 有安裝，但還沒在 YS CART ' . $where . '啟用；YS CART 只替啟用的供應商產生設定頁（直接開會回 403 沒有權限），所以這個區塊讀不到也改不了。'
			. '要用請網站管理員先到後台啟用供應商（啟用會影響結帳可用的付款／物流／發票方式，MCP 不代為啟用）。';
	}

	/**
	 * 商店設定分頁（slug => 名稱）。
	 *
	 * @return array<string, string>
	 */
	private static function store_tabs(): array {
		$class = '\YangSheep\Ecommerce\Admin\YSSettingsAdmin';
		if ( class_exists( $class ) && method_exists( $class, 'get_nav_pages' ) ) {
			try {
				$out = [];
				foreach ( (array) $class::get_nav_pages() as $slug => $page ) {
					if ( is_string( $slug ) && is_array( $page ) && ( ! array_key_exists( 'save', $page ) || null !== $page['save'] ) ) {
						$out[ sanitize_key( $slug ) ] = (string) ( $page['label'] ?? $slug );
					}
				}
				if ( [] !== $out ) {
					return $out;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return array_combine( self::STORE_TABS, self::STORE_TABS );
	}

	/**
	 * 區塊的額外可寫判斷。
	 *
	 * @param array<string, mixed> $sec 區塊。
	 */
	private static function writable_cb( array $sec ): ?callable {
		$key = (string) ( $sec['key'] ?? '' );
		if ( ! isset( self::SECTIONS[ $key ] ) && 0 !== strpos( $key, 'store_' ) ) {
			return null;
		}
		return static fn( array $f ) => null === self::field_write_error( $key, (string) $f['name'] );
	}

	/**
	 * 整頁只能讀的商店設定分頁的原因（沒列的分頁：add-on 或新版加的）。
	 *
	 * @param string $slug 分頁 slug。
	 */
	private static function store_read_only_text( string $slug ): string {
		return self::STORE_READ_ONLY[ $slug ] ?? '這個分頁是 add-on 或新版 YS CART 加的，YS MCP 還沒審過它的欄位，只能讀；請網站管理員到後台改。';
	}

	/**
	 * 這個區塊的這個欄位能不能經 MCP 寫（純函式；秘密與憑證欄位另外由 YSCartFormOps 判斷）。回 null＝可以，否則回原因。
	 * - 商店設定分頁（store_*，0.4.0 起）一律白名單：只開放 STORE_WRITABLE 列出的欄位；安全、進階、訂閱、多溫層、商品頁籤
	 *   與沒審過的分頁（add-on 或新版加的）整頁只能讀。
	 * - 金流、物流、電子發票區塊（GUARDED_GROUPS）一律白名單：只開放 SECTIONS 的 writable 列出的欄位，沒列的不能寫；
	 *   名稱含測試、沙盒、環境、模式、通知、返回、回呼、webhook、網址、端點、網域的欄位，白名單寫到也不能寫。
	 * - 其他區塊也一律白名單：fields 逐欄列名（購物金、列印、進階介面、白牌、內容權限、多溫層卡片標籤），
	 *   或 writable 的 regex；blocked 列出的欄位回各自的原因；沒有 fields 也沒有 writable 的區塊整個只能讀。
	 *
	 * @param string $key  區塊代碼。
	 * @param string $name 欄位名。
	 */
	public static function field_write_error( string $key, string $name ): ?string {
		if ( 0 === strpos( $key, 'store_' ) ) {
			$slug = substr( $key, 6 );
			$rule = self::STORE_WRITABLE[ $slug ] ?? null;
			if ( null === $rule ) {
				return self::store_read_only_text( $slug );
			}
			$ok = is_array( $rule[0] ) ? in_array( $name, $rule[0], true ) : 1 === preg_match( $rule[0], $name );
			if ( ! $ok ) {
				if ( 'style' === $slug && in_array( substr( $name, 0, -4 ), self::STYLE_COLORS, true ) && '_hex' === substr( $name, -4 ) ) {
					return "「{$name}」是色票旁的文字欄，YS CART 存檔時先讀色票欄；要改這個顏色請改「" . substr( $name, 0, -4 ) . '」。';
				}
				return "「商店設定：{$slug}」只開放 {$rule[1]}；「{$name}」請網站管理員到後台改。";
			}
			return null;
		}
		$def = self::SECTIONS[ $key ] ?? null;
		if ( null === $def ) {
			return null;
		}
		$guarded = in_array( (string) $def['group'], self::GUARDED_GROUPS, true );
		if ( $guarded && 1 === preg_match( self::PAYMENT_DENY, $name ) ) {
			return "「{$name}」和測試模式、環境、開立方式、通知或回呼網址有關，金流、物流、電子發票設定的這類欄位不能經 MCP 修改；請網站管理員到後台改。";
		}
		if ( isset( $def['blocked'][ $name ] ) ) {
			return (string) $def['blocked'][ $name ];
		}
		if ( isset( $def['fields'] ) ) {
			$ok = in_array( $name, (array) $def['fields'], true )
				|| ( isset( $def['method_fields'] ) && null !== self::method_field_id( $name, (array) $def['method_fields'] ) );
		} elseif ( isset( $def['writable'] ) ) {
			$ok = 1 === preg_match( (string) $def['writable'], $name );
		} else {
			return "「{$def['label']}」沒有開放經 MCP 修改的欄位；請網站管理員到後台改。";
		}
		if ( ! $ok ) {
			return "「{$def['label']}」只開放 " . (string) ( $def['writable_note'] ?? '' ) . "；「{$name}」請網站管理員到後台改。";
		}
		return null;
	}

	/**
	 * 這個區塊的這個欄位、這個值能不能經 MCP 寫（純函式；field_write_error 通過之後才看）。回 null＝可以。
	 * - 購物金金額照商店幣別位數（CREDIT_MONEY，YSCartWriteTools::parse_amount，不四捨五入；空字串交給 YS CART 判斷）。
	 * - 整數欄（INT_FIELDS）：要是 0 以上的整數，而且在範圍內（YS CART 會取整或夾到範圍內，這裡先擋）。
	 * - 白牌 Logo 只收本站網址（$ctx['hosts']）或清空；頁尾文字不收會自動載入外部資源的寫法（FOOTER_AUTOLOAD）：
	 *   兩者都會出現在每一頁後台，外部網址等於讓第三方知道誰、何時開了後台。兩欄都要是字串，而且照 YS CART 存檔時
	 *   整理過的值檢查（logo_url_error、footer_text_error）。
	 *
	 * @param string               $key   區塊代碼（store_* 或 SECTIONS 的鍵）。
	 * @param string               $name  欄位名。
	 * @param mixed                $value 新值。
	 * @param array<string, mixed> $ctx   decimals：商店幣別的小數位數；hosts：本站的主機名稱。
	 * @return \WP_Error|null
	 */
	public static function value_error( string $key, string $name, $value, array $ctx = [] ): ?\WP_Error {
		if ( 'credit_settings' === $key && isset( self::CREDIT_MONEY[ $name ] ) ) {
			foreach ( is_array( $value ) ? $value : [ $value ] as $one ) {
				if ( is_string( $one ) && '' === trim( $one ) ) {
					continue;
				}
				$res = YSCartWriteTools::parse_amount( $one, self::CREDIT_MONEY[ $name ], (int) ( $ctx['decimals'] ?? 0 ) );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
			}
			return null;
		}
		if ( 'shipping_enabled' === $key ) {
			return self::shipping_value_error( $name, $value, $ctx['shipping_ids'] ?? null );
		}
		$int = self::INT_FIELDS[ $key ][ $name ] ?? null;
		if ( null !== $int ) {
			[ $min, $max, $label, $zero ] = $int;
			$text = is_int( $value ) ? (string) $value : ( is_string( $value ) ? trim( $value ) : '' );
			if ( 1 !== preg_match( '/^\d{1,9}$/', $text ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "{$label}要是 0 以上的整數。" );
			}
			$n = (int) $text;
			if ( ( $n < $min || $n > $max ) && ! ( $zero && 0 === $n ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "{$label}要在 {$min}～{$max} 之間" . ( $zero ? '（或填 0）' : '' ) . '。' );
			}
			return null;
		}
		if ( 'whitelabel' === $key && in_array( $name, [ 'logo_url', 'footer_text' ], true ) && ! is_string( $value ) ) {
			// 表單上這兩欄各只有一個欄位，單元素陣列會被原樣填進去，所以不是字串一律拒絕（不拿空字串代替去檢查）。
			return new \WP_Error( 'ys_mcp_invalid_input', "「{$name}」要是一段文字（不收陣列、數字或 null）。" );
		}
		if ( 'whitelabel' === $key && 'logo_url' === $name ) {
			$why = self::logo_url_error( $value, (array) ( $ctx['hosts'] ?? [] ) );
			return null === $why ? null : new \WP_Error( 'ys_mcp_yscart_field_not_allowed', $why );
		}
		if ( 'whitelabel' === $key && 'footer_text' === $name ) {
			$why = self::footer_text_error( $value );
			return null === $why ? null : new \WP_Error( 'ys_mcp_yscart_field_not_allowed', $why );
		}
		return null;
	}

	/**
	 * 白牌 Logo 網址：照 YS CART 實際存的值檢查。YS CART 3.0.2 存檔是 trim() 後 esc_url_raw( …, [http, https] )
	 * （Api/Admin/YSWhiteLabelAdminController.php:42-50），esc_url_raw 會刪掉 tab、換行、引號、角括號、反斜線與控制字元，
	 * 刪完 /\t/外站 就變成 //外站。所以先拒絕這些字元（含空白），再要求 esc_url_raw() 的結果和原值完全相同，最後才核是不是本站。
	 *
	 * @param string   $url   網址（原值，不 trim）。
	 * @param string[] $hosts 本站主機名稱。
	 */
	private static function logo_url_error( string $url, array $hosts ): ?string {
		if ( '' === $url ) {
			return null;
		}
		if ( 1 === preg_match( '/[\x00-\x20\x7f"\'<>\\\\^`{|}]/', $url ) ) {
			return '後台 Logo 網址含不允許的字元（空白、控制字元、引號、反斜線、角括號等）：YS CART 存檔時會刪掉這些字元，刪完可能變成外部網址。請給完整、乾淨的本站網址。';
		}
		if ( esc_url_raw( $url, [ 'http', 'https' ] ) !== $url ) {
			return '後台 Logo 網址經 YS CART 存檔時的整理（esc_url_raw）會變成別的樣子，不收；請給整理過的完整本站網址（例如媒體庫上傳圖片的網址）。';
		}
		return self::same_site_url_error( $url, $hosts );
	}

	/**
	 * 白牌頁尾文字：YS CART 3.0.2 存的是 wp_kses_post() 的結果，kses 第一步會刪掉控制字元
	 * （wp_kses_no_null），刪完 <i\x01mg 就變回 <img。所以先拒絕控制字元（換行、tab 照收），原值與 kses 之後的結果
	 * 都要過 FOOTER_AUTOLOAD（不收會自動向外部載入東西的寫法）。
	 *
	 * @param string $text 頁尾文字（原值）。
	 */
	private static function footer_text_error( string $text ): ?string {
		if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text ) ) {
			return '後台頁尾文字含控制字元（看不見的字元）：YS CART 存檔時會刪掉它們，刪完的結果可能和核准畫面看到的不同，所以不收。換行與 tab 可以。';
		}
		if ( 1 === preg_match( self::FOOTER_AUTOLOAD, $text ) || 1 === preg_match( self::FOOTER_AUTOLOAD, (string) wp_kses_post( $text ) ) ) {
			return '後台頁尾文字會出現在每一頁後台；圖片、iframe、影音、行內樣式（style、url()）等會自動向外部載入東西的寫法不收。文字與連結可以；要放圖片請網站管理員到後台改。';
		}
		return null;
	}

	/**
	 * 物流設置的值（純函式）：shipping_enabled[] 的每個值、各物流方式欄位括號裡的 ID 都要過 shipping_method_id_ok()；
	 * 有這個站的物流方式清單（$known，shipping_method_ids()）時，還要在清單裡。清單是 null（讀不到 YS CART 的物流註冊）時只核格式，
	 * 執行時後台表單上沒有的欄位、沒有的勾選值照樣被擋（YSCartForm::set()）。
	 *
	 * @param string        $name  欄位名。
	 * @param mixed         $value 新值。
	 * @param string[]|null $known 這個站的物流方式 ID。
	 */
	private static function shipping_value_error( string $name, $value, $known ): ?\WP_Error {
		$ids = [];
		if ( 'shipping_enabled[]' === $name ) {
			foreach ( is_array( $value ) ? $value : [ $value ] as $one ) {
				if ( ! self::shipping_method_id_ok( $one ) ) {
					return new \WP_Error( 'ys_mcp_invalid_input', 'shipping_enabled[] 要是物流方式 ID 的清單（英數、底線、點、冒號、連字號或 %HH，最多 50 bytes）。' );
				}
				$ids[] = (string) $one;
			}
		} else {
			$id = self::method_field_id( $name, (array) self::SECTIONS['shipping_enabled']['method_fields'] );
			if ( null !== $id ) {
				$ids[] = $id;
			}
		}
		if ( ! is_array( $known ) ) {
			return null;
		}
		foreach ( $ids as $id ) {
			if ( ! in_array( $id, $known, true ) ) {
				return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', "「{$id}」不是這個站的物流方式（這個站有：" . ( [] === $known ? '（沒有）' : implode( '、', array_slice( $known, 0, 30 ) ) ) . '）。' );
			}
		}
		return null;
	}

	/**
	 * 物流方式 ID 的格式（純函式）：照 YS CART 3.0.2 YSShippingMethodId::normalize() 同一套規則逐位元組比對——
	 * 只收英數、底線、點、冒號、連字號與 %HH，1～50 bytes。中文名稱的自訂物流 ID 長得像 custom_%e5%ae%85。
	 *
	 * @param mixed $id ID。
	 */
	public static function shipping_method_id_ok( $id ): bool {
		return is_string( $id ) && '' !== $id && strlen( $id ) <= 50 && 1 === preg_match( '/^(?:[A-Za-z0-9_.:-]|%[0-9A-Fa-f]{2})+$/D', $id );
	}

	/**
	 * 「欄位族[物流方式 ID]」→ ID（純函式）。族名要完全相同、ID 要過 shipping_method_id_ok()、只能有一層括號；不是回 null。
	 *
	 * @param string   $name     欄位名。
	 * @param string[] $families 欄位族（SECTIONS 的 method_fields）。
	 */
	public static function method_field_id( string $name, array $families ): ?string {
		if ( 1 !== preg_match( '/^([a-z_]+)\[([^\[\]]+)\]$/D', $name, $m ) || ! in_array( $m[1], $families, true ) ) {
			return null;
		}
		return self::shipping_method_id_ok( $m[2] ) ? $m[2] : null;
	}

	/**
	 * Logo 網址：空字串、本站開頭為單一斜線的路徑，或 http／https 且主機是本站之一（純函式）。回 null＝可以。
	 *
	 * @param string   $url   網址。
	 * @param string[] $hosts 本站主機名稱。
	 */
	private static function same_site_url_error( string $url, array $hosts ): ?string {
		if ( '' === $url || 1 === preg_match( '#^/(?![/\\\\])#', $url ) ) {
			return null;
		}
		$parts  = parse_url( $url );
		$scheme = strtolower( (string) ( is_array( $parts ) ? ( $parts['scheme'] ?? '' ) : '' ) );
		$host   = strtolower( (string) ( is_array( $parts ) ? ( $parts['host'] ?? '' ) : '' ) );
		$hosts  = array_map( 'strtolower', array_filter( $hosts, 'is_string' ) );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host || ! in_array( $host, $hosts, true ) || isset( $parts['user'] ) ) {
			return '後台 Logo 只收本站的網址（例如媒體庫上傳的圖片）或清空：Logo 會出現在每一頁後台，外部網址會讓第三方知道誰、何時開了後台。用外部圖片請網站管理員到後台改。';
		}
		return null;
	}

	/**
	 * 進階介面「誰能切換 WordPress 原生介面」設成 self（只有存檔的那位管理員）時，整頁不能經 MCP 存（純函式）：
	 * YS CART 每次存這頁都把「那位管理員」改成按儲存的帳號（YSAdvancedUiAdmin::save() 寫 admin_shell_wp_chrome_toggle_self_user_id），
	 * 經 MCP 存等於把切換權交給 YS MCP 的綁定帳號。回 null＝可以。
	 *
	 * @param string $scope 目前的 admin_shell_wp_chrome_toggle_scope。
	 */
	public static function advanced_ui_scope_error( string $scope ): ?string {
		if ( 'self' !== $scope ) {
			return null;
		}
		return '「進階介面」的「誰能切換 WordPress 原生介面」目前設成「只有設定的那位管理員」；YS CART 存這頁時會把那位管理員改成按儲存的帳號，經 MCP 存等於把切換權交給 YS MCP 的綁定帳號，所以這頁現在不能經 MCP 存。請網站管理員到後台改。';
	}

	/**
	 * 改設定計畫（只讀；驗證、預覽、執行共用）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function plan( array $input ) {
		$sec = self::resolve( $input );
		if ( is_wp_error( $sec ) ) {
			return $sec;
		}
		$changes  = $input['changes'] ?? null;
		$expected = $input['expected'] ?? [];
		// 0.3.0-beta.12：設定頁的欄位第 1 層一律看危險網址（不給純文字欄位：設定頁的欄位很多、沒有逐欄核過前台怎麼輸出）。
		$ok = YSCartFormOps::check_input( $changes, $expected );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$changes  = (array) $changes;
		$expected = (array) $expected;
		$ok       = YSCartFormOps::require_expected( $changes, $expected, static fn( string $n ) => false );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$ctx = null;
		foreach ( array_keys( $changes ) as $name ) {
			$name = (string) $name;
			if ( YSCartFormOps::is_secret( $name ) ) {
				return new \WP_Error( 'ys_mcp_yscart_secret_field', "「{$name}」是秘密欄位（金鑰、密碼、權杖），不能經 MCP 修改；請網站管理員到後台自己改。" );
			}
			if ( YSCartFormOps::is_credential( $name ) ) {
				return new \WP_Error( 'ys_mcp_yscart_credential_field', "「{$name}」是金流物流的憑證或商店代號，不能經 MCP 修改；請網站管理員到後台自己改。" );
			}
			$why = self::field_write_error( (string) $sec['key'], $name );
			if ( null !== $why ) {
				return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', $why );
			}
			$ctx = $ctx ?? self::value_ctx( (string) $sec['key'] );
			$bad = self::value_error( (string) $sec['key'], $name, $changes[ $name ], $ctx );
			if ( null !== $bad ) {
				return $bad;
			}
		}
		if ( 'advanced_ui' === $sec['key'] ) {
			$why = self::advanced_ui_scope_error( (string) YSCartEnv::setting( 'admin_shell_wp_chrome_toggle_scope', 'admins' ) );
			if ( null !== $why ) {
				return new \WP_Error( 'ys_mcp_yscart_field_not_allowed', $why );
			}
		}
		return [
			'section'  => $sec,
			'changes'  => $changes,
			'expected' => $expected,
		];
	}

	/**
	 * value_error 需要的站台資料（只讀）：商店幣別的小數位數、本站主機名稱（home_url、site_url）；
	 * 物流設置區塊另帶這個站的物流方式 ID（shipping_method_ids()）。
	 *
	 * @param string $key 區塊代碼。
	 * @return array{decimals: int, hosts: string[], shipping_ids?: string[]|null}
	 */
	private static function value_ctx( string $key ): array {
		$hosts = [];
		foreach ( [ home_url( '/' ), site_url( '/' ) ] as $url ) {
			$host = wp_parse_url( (string) $url, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host ) {
				$hosts[] = strtolower( $host );
			}
		}
		$ctx = [
			'decimals' => YSCartEnv::money_decimals(),
			'hosts'    => array_values( array_unique( $hosts ) ),
		];
		if ( 'shipping_enabled' === $key ) {
			$ctx['shipping_ids'] = self::shipping_method_ids();
		}
		return $ctx;
	}

	/**
	 * 這個站的物流方式 ID（只讀）：和 YS CART 3.0.2 已啟用物流頁同樣的三個來源取聯集——
	 * YSShippingRegistry::get_all()（核心與已啟用的物流供應商註冊的方式）、YSShippingAdmin::get_custom_shipping_methods()（自訂物流）、
	 * YSProviderLifecycleRegistry 各供應商宣告的物流項目（在這頁關掉、沒有註冊的方式也會列在頁上）。
	 * 物流方式鍵是每個站自己的（看裝了、啟用了哪些供應商，自訂物流由店家新增），沒辦法寫死成固定清單，所以在這裡逐站列舉。
	 * 讀不到（類別不在、丟例外）回 null：只核格式，執行時由後台表單逐鍵核對。
	 *
	 * @return string[]|null
	 */
	private static function shipping_method_ids(): ?array {
		$registry  = '\YangSheep\Ecommerce\Shipping\YSShippingRegistry';
		$admin     = '\YangSheep\Ecommerce\Admin\YSShippingAdmin';
		$lifecycle = '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleRegistry';
		if ( ! class_exists( $registry ) || ! method_exists( $registry, 'get_all' ) || ! class_exists( $admin ) || ! method_exists( $admin, 'get_custom_shipping_methods' ) ) {
			return null;
		}
		$ids = [];
		try {
			foreach ( (array) $registry::get_all() as $method ) {
				if ( is_object( $method ) && method_exists( $method, 'get_id' ) ) {
					$ids[] = $method->get_id();
				}
			}
			foreach ( (array) $admin::get_custom_shipping_methods() as $row ) {
				$ids[] = is_array( $row ) ? ( $row['id'] ?? '' ) : '';
			}
			if ( class_exists( $lifecycle ) && method_exists( $lifecycle, 'all' ) && method_exists( $lifecycle, 'domain_items' ) ) {
				foreach ( (array) $lifecycle::all() as $manifest ) {
					if ( ! is_array( $manifest ) ) {
						continue;
					}
					foreach ( (array) $lifecycle::domain_items( $manifest, 'shipping' ) as $item ) {
						$ids[] = is_array( $item ) ? ( $item['id'] ?? '' ) : '';
					}
				}
			}
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：列舉 YS CART 物流方式例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return null;
		}
		return array_values( array_unique( array_filter( $ids, [ self::class, 'shipping_method_id_ok' ] ) ) );
	}

	/**
	 * 頁面上的分頁連結（同一個後台頁的 tab 參數）。
	 *
	 * @param string $html 頁面 HTML。
	 * @param string $page 後台頁 slug。
	 * @return string[]
	 */
	private static function tabs_in( string $html, string $page ): array {
		$out = [];
		if ( preg_match_all( '/href="[^"]*[?&](?:amp;)?page=' . preg_quote( $page, '/' ) . '(?:&amp;|&)tab=([a-z0-9_-]+)/i', $html, $m ) ) {
			foreach ( $m[1] as $t ) {
				$out[ sanitize_key( $t ) ] = true;
			}
		}
		return array_keys( $out );
	}
}
