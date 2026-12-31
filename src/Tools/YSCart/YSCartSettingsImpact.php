<?php
/**
 * 改了這個設定會怎樣（1.5.0）：核准單上「注意」那幾句
 *
 * 只寫核准的人從「原來的值 → 新的值」看不出來的後果：顧客會看到什麼、會不會真的收錢、會不會自動寄信或作廢發票。
 * 沒有列在這裡的欄位不另外說（不寫「請確認內容」這種沒有資訊的話），核准單會附 YS CART 自己寫在欄位旁邊的說明。
 * 1.8.0：這裡加一句或改一句，YSCartSettingsImpactTexts 也要跟著改（翻譯用）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsImpact {

	/** 金流供應商（自己的設定頁上有「執行環境」的）。 */
	private const PAY = 'payuni|shopline|ecpay|newebpay|jkopay|linepay|tappay|firstbank_twpay';

	/** 金流的執行環境欄位。 */
	private const PAY_ENV = '/^(payuni_test_mode|shopline_test_mode|ys_ec_(ecpay_payment|newebpay|jkopay)_test_mode|ys_(linepay|tappay)_environment|environment)$/';

	/** 物流的執行環境欄位。 */
	private const SHIP_ENV = '/^(ys_ec_ecpay_logistics_(b2c_home|c2c)_test_mode|test_mode|shipping_paynow_testmode)$/';

	/** 供應商設定頁上一種付款或運送方式的開關（跟金流設置、物流設置是同一個開關）。 */
	private const METHOD = '/_(credit|installment|credit_installment|ecpg_credit|atm|webatm|cvs|barcode|unionpay|applepay|linepay|jkopay|aftee|bnpl|twqr|weixin|ship_[a-z0-9_]+)_enabled$/';

	/**
	 * 區塊（用 | 分開）=> [ 欄位（regex）, 什麼時候, 說什麼, old＝講的是已經有的資料、新增一筆時不說（可以不寫） ]。
	 * 什麼時候：any＝有改；on、off＝打開、關閉；live、test＝正式、測試環境；less、more＝數字變小、變大；none＝清單變成空的；empty＝清空；filled＝改成別的內容（不是清空）；=值＝改成這個值。
	 * {label}＝改到的欄位名稱（同一條中了好幾個就列在一起）；{what}＝同上，去掉開頭的「啟用」；{new}＝新的值。
	 */
	private const RULES = [
		/* 商店設定 */
		'store_general'         => [
			[ '/^admin_email$/', 'any', '訂單通知和系統通知會改寄到新的信箱。' ],
			[ '/^shop_tax_id$/', 'any', '之後的電子發票會用新的賣方統一編號開立；清空就不能開發票。' ],
		],
		'store_checkout'        => [
			[ '/^ys_ec_guest_checkout_enabled$/', 'off', '沒有登入的顧客要先登入或註冊，才能結帳。' ],
			[ '/^ys_ec_guest_email_optional$/', 'on', '沒有填信箱的訪客，收不到訂單成立、出貨、到貨的通知信。' ],
			[ '/^order_pending_timeout$/', 'less', '已經成立、還沒付款的訂單會更快被自動取消。' ],
			[ '/^bank_transfer_wait_days$/', 'less', '還沒回報轉帳的訂單會更早被自動取消。' ],
			[ '/^payment_reconcile_before_timeout$/', 'off', '自動取消訂單前不會先向金流公司查詢；顧客已經付款、但付款通知沒有送到的訂單，可能會被取消。' ],
			[ '/^ys_ec_shipping_countries\[\]$/', 'none', '一個國家都沒有選時，只能寄到台灣。' ],
			[ '/^ys_ec_aftee_force_tw$/', 'off', 'AFTEE 只支援台灣地址；選其他國家的顧客用 AFTEE 會付不了款。' ],
		],
		'store_shop'            => [
			[ '/^ys_ec_product_url_base$/', 'any', '所有商品和分類的網址都會變，舊網址（搜尋引擎、分享出去的連結）會打不開。' ],
			[ '/^ys_ec_feature_(product|category)_url$/', 'any', '「{label}」改了之後，網址的寫法會變，分享出去的舊連結可能打不開。' ],
			[ '/^ys_ec_feature_filter_security$/', 'off', '篩選結果頁不再限制同一個 IP 的請求次數，也可能被搜尋引擎收錄。' ],
		],
		'store_security'        => [
			[ '/^ys_ec_rate_limit_enabled$/', 'off', '登入、註冊和 API 認證，不再限制同一個 IP 可以試幾次。' ],
			[ '/^ys_ec_rl_max\[/', 'more', '同一個 IP 可以試的次數變多：{label}。' ],
			[ '/^ys_ec_trusted_proxies_admin$/', 'any', 'YS CART 會相信這些主機說的來源 IP；填錯時，登入次數限制和 API 金鑰的 IP 限制會失效。' ],
		],
		'store_advanced'        => [
			[ '/^log_enabled$/', 'off', '之後的訂單處理和 API 呼叫不會留下紀錄，出問題時沒有紀錄可以查。' ],
			[ '/^log_retention_days$/', 'less', '超過天數的舊日誌會被刪掉，不能復原。' ],
			[ '/^turnstile_[a-z_]+_enabled$/', 'off', '這些地方不再擋機器人：{what}。' ],
			[ '/^turnstile_[a-z_]+_enabled$/', 'on', '顧客要通過 Turnstile 人機驗證才能送出：{what}。金鑰沒有填好時不會出現。' ],
		],
		'store_subscription'    => [
			[ '/^sub_accept_manual_renewal$/', 'on', '含訂閱商品的結帳，也會出現 ATM 轉帳、超商代碼這些不能自動扣款的付款方式。' ],
			[ '/^sub_accept_manual_renewal$/', 'off', '含訂閱商品的結帳，只剩可以自動扣款的付款方式；已經成立的人工續約訂閱不變。' ],
			[ '/^sub_renewal_days_before$/', 'any', '所有訂閱產生下一期訂單的時間都會改變。提前天數大於或等於方案週期時，顧客一付款就會馬上再產生下一期。' ],
			[ '/^sub_charge_days_after$/', 'any', '所有訂閱自動扣款的時間都會改變；填 0 是訂單一產生就扣款。' ],
			[ '/^sub_hold_cancel_days$/', 'any', '扣款失敗或逾期的訂閱，超過這個天數會自動取消；填 0 是不自動取消。' ],
		],
		'store_temperature'     => [
			[ '/^ys_ec_cart_partition_capability$/', 'on', '不同溫層的商品會分開結帳。YS CART 的就緒檢查沒有全部通過時，不會打開。' ],
			[ '/^ys_ec_cart_partition_capability$/', 'off', '顧客購物車裡的冷藏、冷凍商品會被清掉，重新打開也不會回來。' ],
		],
		'store_legal'           => [
			[ '/^ys_ec_account_deletion_mode$/', '=purge', '之後刪除 WordPress 帳號時，會員資料會改成匿名、地址簿會刪掉，救不回來；訂單會留著。' ],
		],
		'store_birthday'        => [
			[ '/^birthday_enabled$/', 'on', 'YS CART 會照這一頁的設定，自動發生日購物金和生日券給會員。' ],
			[ '/^birthday_enabled$/', 'off', '不會再發生日購物金和生日券。' ],
			[ '/^(birthday_issue_timing|ys_birthday_advance_days)$/', 'any', '還沒過補發期限、也還沒領到的會員，會照新的時間自動補發。' ],
		],
		'store_registration'    => [
			[ '/^ys_pcg_enabled$/', 'on', '用社群帳號登入的會員，要先補填資料才能繼續。' ],
		],
		'store_meian'           => [
			[ '/^ys_meian_enabled$/', 'on', '付款完成的美安訂單會記錄下來；正式模式時會送給美安。' ],
			[ '/^ys_meian_enabled$/', 'off', '不會再記錄新的美安訂單，也不會送給美安。' ],
			[ '/^ys_meian_mode$/', '=live', '付款完成的美安訂單會真的送給美安。' ],
		],

		/* 優惠、購物金、會員等級、組合購 */
		'discount_settings'     => [
			[ '/^(discount_apply_mode|price_rounding)$/', 'any', '結帳金額的算法會馬上改變：{label}。已經成立的訂單不受影響。' ],
			[ '/^discount_threshold_/', 'any', '滿額的算法改變後，正在購物的顧客可能突然達到或達不到門檻。' ],
		],
		'credit_settings'       => [
			[ '/^credit_enabled$/', 'on', '顧客可以在結帳時用購物金折抵。' ],
			[ '/^credit_enabled$/', 'off', '顧客不能用購物金折抵，也不會再發放回饋。' ],
			[ '/^credit_(redeem_condition|simple_cap|simple_cap_type|tiers_.+|tier_unlimited|allow_custom_amount)$/', 'any', '結帳時可以折抵多少購物金，會馬上改變。' ],
			[ '/^credit_expire_days$/', 'any', '只影響之後發的購物金；退款退回的購物金，到期日可能照新的天數重算。' ],
			[ '/^credit_expiry_reminder_enabled$/', 'on', '購物金快到期的會員會收到提醒信。' ],
			[ '/^referral_enabled$/', 'on', '被推薦的人第一次付款成功時，雙方會自動拿到購物金。' ],
			[ '/^referral_.+_reward$/', 'any', '之後每一筆符合的推薦，都照新金額自動發購物金。' ],
		],
		'credit_rules'          => [
			[ '/./', 'any', '之後的訂單發多少購物金、結帳能折抵多少，會照新的規則；已經發出去的不變。' ],
		],
		'member_tier_settings'  => [
			[ '/^member_tier_enabled$/', 'on', '會員會照消費自動升降級，並套用等級的優惠。' ],
			[ '/^member_tier_enabled$/', 'off', '會員等級的優惠和升降級都會停止。' ],
		],
		'combo_settings'        => [
			[ '/^combo_enabled$/', 'on', '設定好的組合購會出現在商品頁，成組購買用組合價。' ],
			[ '/^combo_enabled$/', 'off', '商品頁不再顯示組合購，購物車裡已經成組的商品會恢復原價。' ],
		],

		/* 頁面、信件、登入、Webhook */
		'page_settings'         => [
			[ '/^ys_ec_page_.+_id$/', 'any', '前台會改用新選的頁面：{label}。選到沒有對應內容的頁面時，顧客會不能購物、結帳或登入。' ],
			[ '/^ys_ec_coupon_center_enabled$/', 'off', '顧客不能再到領券中心領優惠券。' ],
		],
		'print_settings'        => [
			[ '/^(mark_status_on_print|print_mark_status)$/', 'any', '「列印時切換訂單狀態」開著時，列印出貨單後，訂單會自動改成選的狀態，可能一起寄出那個狀態的通知信。' ],
			[ '/^(send_email_on_print|send_email_status)$/', 'any', '「列印時寄送通知信」開著時，列印後會寄選的那個狀態的通知信給顧客，請確認狀態選對。' ],
		],
		'email_template'        => [
			[ '/./', 'any', '之後寄出的這封信，會用新的內容。' ],
		],
		'social_login'          => [
			[ '/^social_login_enabled$/', 'off', '顧客不能再用 Google、LINE 等社群帳號登入。' ],
		],
		'social_login_provider' => [
			[ '/\[enabled\]$/', 'on', '登入頁會出現這一家的按鈕；金鑰要先填好。' ],
			[ '/\[enabled\]$/', 'off', '顧客不能再用這一家的帳號登入。' ],
		],
		'webhook'               => [
			[ '/^url$/', 'any', '之後的訂單與會員資料會送到新的網址；換成別的主機時，原本存的認證憑證會清掉，要到後台重新填。' ],
			[ '/^auth_type$/', 'any', '換認證方式後，原本存的認證憑證會清掉，要到後台重新填。' ],
		],

		/* 外觀 */
		'advanced_ui'           => [
			[ '/^ys_ec_admin_menu_mode$/', 'any', '所有管理員看到的後台選單和版面都會改變。' ],
		],
		'whitelabel'            => [
			[ '/^(logo_url|footer_text)$/', 'any', '會出現在每一頁後台。' ],
		],
		'mt_display'            => [
			[ '/^card_tags$/', 'any', '商品卡、搜尋結果和商品頁的溫層標籤會馬上改變。' ],
		],

		/* 金流設置、物流設置 */
		'payment_setup'         => [
			[ '/^gateway_enabled\[\]$/', 'none', '一種付款方式都沒有時，顧客不能結帳。' ],
		],
		'shipping_enabled'      => [
			[ '/^shipping_enabled\[\]$/', 'none', '一種運送方式都沒有時，要寄送的商品不能結帳。' ],
			[ '/^shipping_(base_fee|free_threshold|payuni_home_surcharges)\[/', 'any', '結帳的運費會馬上改變；已經成立的訂單不受影響。' ],
			[ '/^shipping_auto_create_label$/', 'on', '訂單變成「處理中」時，會自動向物流公司建立物流單；正式環境建立的物流單是真的，會有運費。' ],
		],
		'shipping_pickup'       => [
			[ '/^ys_ec_pickup\[enabled\]$/', 'on', '結帳頁會多出「門市自取」。' ],
			[ '/^ys_ec_pickup\[enabled\]$/', 'off', '結帳頁不再出現「門市自取」；已經成立的自取訂單照常處理。' ],
			[ '/^ys_ec_pickup\[onsite_payment_enabled\]$/', 'on', '選自取的顧客，可以到門市再付款。' ],
			[ '/\[webhook\]\[(enabled|url)\]$/', 'any', '這個地點的訂單資料會送到設定的網址。' ],
		],
		'shipping_date'         => [
			[ '/\[enabled\]$/', 'on', '顧客結帳時會看到選日期的欄位。' ],
			[ '/\[(required|min_days|max_days|daily_cap)\]$/', 'any', '顧客結帳時可以選哪些日期、要不要選，會馬上改變。' ],
		],

		/* 金流、物流供應商 */
		self::PAY               => [
			[ self::PAY_ENV, 'live', '顧客付款會真的扣款。正式環境的金鑰沒有填好時，這些付款方式不能用。' ],
			[ self::PAY_ENV, 'test', '顧客付款不會真的收到錢；營業中的網站不要用測試環境。' ],
			[ self::SHIP_ENV, 'live', '建立的物流單會是真的，會有運費。' ],
			[ self::SHIP_ENV, 'test', '建立的物流單是假的，物流公司不會來收件。' ],
			[ self::METHOD, 'on', '結帳頁會多出：{what}。沒有跟這家公司開通的方式，顧客選了也用不了。' ],
			[ self::METHOD, 'off', '結帳頁會少掉：{what}。' ],
			[ '/_inst_fee_enabled$/', 'on', '選分期的顧客要多付手續費（商品總額 × 費率）。' ],
			[ '/_inst_fee_enabled$/', 'off', '選分期的顧客不用再付手續費，由商店負擔。' ],
			[ '/_inst_fee_\d+$/', 'any', '「分期費率」開著時，選分期的顧客要付的金額會馬上改變。' ],
			[ '/^payuni_credit_mode$/', '=embed', '免跳轉要先把主機的 IP 加進 PayUni 的白名單；這個模式不能由 PayUni 代開發票。' ],
			[ '/^payuni_credit_mode$/', '=upp', '顧客刷卡時會跳到 PayUni 的付款頁。' ],
			[ '/^payuni_invoice_enabled$/', 'on', '用 PayUni 付款的訂單會由 PayUni 開發票；請確認沒有同時用別家開，以免重複。' ],
			[ '/_debug_enabled$/', 'on', '會記錄詳細的往來內容，查完問題請關掉。' ],
		],
		'payuni|newebpay'       => [
			[ '/_test_mode$/', 'any', '這一家的物流單也用同一個環境。' ],
		],
		'tappay_payment'        => [
			[ '/^ys_tappay_three_ds$/', 'off', '遇到盜刷時，損失由商店負擔。' ],
			[ '/^ys_tappay_velocity_per_/', 'more', '同一個人可以試更多次刷卡：{label}。' ],
			[ '/^ys_tappay_notify_ips$/', 'filled', '只收這些 IP 送來的付款通知，其他的會被擋下；填錯時，已經付款的訂單會比較晚才變成已付款。' ],
		],
		'paynow|hct|tcat'       => [
			[ self::SHIP_ENV, 'live', '建立的物流單會是真的，會有運費。正式環境的帳號沒有填好時不能建立。' ],
			[ self::SHIP_ENV, 'test', '建立的物流單是假的，物流公司不會來收件。' ],
		],
		'quickbuy'              => [
			[ '/enabled$/', 'on', '「{label}」：付款完成的訂單會自動送到倉庫，之前漏掉的也會補送。QuickBuy 沒有測試環境，送出去就是真的。' ],
			[ '/^(ys_ec_quickbuy_)?enabled$/', 'off', '之後付款的訂單不會再送到倉庫。' ],
			[ '/stock_sync_enabled$/', 'on', '商店的庫存會被倉庫的數量蓋掉。' ],
			[ '/log_mode$/', '=full', '紀錄裡會有顧客的個資，7 天後自動改回隱藏。' ],
		],

		/* 電子發票 */
		'invoice_settings'      => [
			[ '/^active_provider$/', 'any', '之後的發票改由「{new}」開立；已經開立的不變。' ],
			[ '/^mode$/', '=auto', '之後付款的訂單會自動開立發票。' ],
			[ '/^mode$/', '=manual', '之後的訂單不會自動開發票，要到後台一張一張開。' ],
			[ '/^auto_issue_(trigger|delay_days)$/', 'any', '自動開立發票的時間會改變。' ],
			[ '/^auto_void_on_cancel$/', 'on', '訂單取消、退款或付款失敗時，會自動作廢已經開立的發票。' ],
			[ '/^auto_void_on_cancel$/', 'off', '取消或退款的訂單，不會自動作廢發票，要自己處理。' ],
		],
		'amego|smilepay|giveme' => [
			[ '/^sandbox$/', 'live', '開出的發票會是真的，會送到財政部。' ],
			[ '/^sandbox$/', 'test', '開出的發票不是真的，這段期間的訂單之後要補開。' ],
			[ '/_tax_type$/', 'any', '之後開立的發票會用新的課稅別。' ],
			[ '/^debug_log$/', 'on', '會記錄詳細的往來內容，查完問題請關掉。' ],
		],

		/* 分潤、多溫層、浮水印 */
		'affiliate'             => [
			[ '/^ys_aff_allow_self_commission$/', 'on', '分潤主自己下的訂單，也能領佣金。' ],
			[ '/^ys_aff_cooling_days$/', 'any', '佣金要過多久才算確定，會改變。' ],
			[ '/^ys_aff_credit_ratio$/', 'any', '之後佣金換成購物金的金額會改變。' ],
			[ '/^ys_aff_tier_enabled$/', 'on', '每天會自動升降級、把佣金轉成購物金，也可能寄信給分潤主。' ],
			[ '/^ys_aff_dashboard_path$/', 'any', '分潤中心的舊網址會打不開。' ],
			[ '/^ys_aff_landing_url_prefix$/', 'any', '一頁式商店的舊網址會打不開；改完要到「設定 → 永久連結」按一次儲存，新網址才會通。' ],
			[ '/^ys_aff_frontend_report_enabled$/', 'off', '分潤主在前台看不到自己的報表。' ],
		],
		'affiliate_tier'        => [
			[ '/^payout_policy$/', '=credit_auto', '之後每天會自動把這一級分潤主的佣金轉成購物金。' ],
			[ '/^(up_|renew_)/', 'any', '每天評估時會照新的條件升級、續級。', 'old' ],
			[ '/^(level|downgrade_|grace_days)/', 'any', '沒有達到續級條件的分潤主，會照新的順序和規則降級。', 'old' ],
			[ '/^commission_pct$/', 'any', '之後付款的訂單照新的 % 算佣金；已經算好的不變。', 'old' ],
		],

		/* 結帳限制、AI、搜尋、聊天按鈕 */
		'ai_settings'           => [
			[ '/\[enabled\]$/', 'off', '「{label}」關掉後，用這一家的商品文案、圖片功能會停。' ],
			[ '/^defaults\[budget_strict\]$/', 'off', '這個月花到上限之後，AI 功能還是會繼續用、繼續計費。' ],
		],
		'smart_search'          => [
			[ '/^takeover$/', 'on', '前台的搜尋框和篩選側邊欄，會改用進階搜尋的樣子。' ],
			[ '/^takeover$/', 'off', '前台的搜尋框和篩選側邊欄，會變回 YS CART 原本的樣子。' ],
			[ '/^results_mode$/', '=page', '還沒有搜尋結果頁時，會自動新增一個公開的頁面。' ],
			[ '/^retention_days$/', 'less', '超過新天數的搜尋紀錄會被刪掉，刪了救不回來。' ],
		],
		'chat_widgets'          => [
			[ '/^enabled$/', 'off', '前台的聊天按鈕會不見。' ],
			[ '/^enabled$/', 'on', '前台會出現聊天按鈕。' ],
		],
		'mt_policy'             => [
			[ '/^policy_enabled$/', '=1', '購物車會照溫層分開。' ],
			[ '/^policy_enabled$/', '=0', '停用前，要先關掉商店設定的多溫層總開關，不然 YS CART 不會存。' ],
		],
		'mt_layer'              => [
			[ '/^public_slug$/', 'any', '這個溫層的前台網址會變，舊連結會打不開。' ],
			[ '/^payment\[\]$/', 'none', '這個溫層一種付款方式都沒有時，顧客不能結帳。' ],
		],
		'mt_webhook'            => [
			[ '/^(enabled|url)$/', 'any', '啟用時，這個溫層的訂單資料會送到設定的網址。' ],
		],
		'watermark'             => [
			[ '/./', 'any', '之後下載的電子書會用新的浮水印。' ],
		],
	];

	/**
	 * 這次的修改會怎樣（純函式）。
	 *
	 * @param string                              $key      區塊代碼。
	 * @param array<string, mixed>                $changes  新值。
	 * @param array<string, mixed>                $expected 舊值。
	 * @param array<string, array<string, mixed>> $fields   欄位說明（YSCartFormMemo）；新的一列不在裡面，不看。
	 * @param bool                                $new      是不是新增的一筆：第四格寫 old 的規則講的是已經有的資料，新增時不說。
	 * @return string[]
	 */
	public static function lines( string $key, array $changes, array $expected, array $fields, bool $new = false ): array {
		$out = [];
		foreach ( self::rules( $key ) as $rule ) {
			if ( $new && 'old' === ( $rule[3] ?? '' ) ) {
				continue;
			}
			[ $field, $when, $text ] = $rule;
			$labels                  = [];
			$shown                   = '';
			foreach ( $changes as $name => $value ) {
				$m = $fields[ $name ] ?? null;
				if ( null === $m || 1 !== preg_match( $field, (string) $name ) || YSCartSettingsFields::same( $m, $expected[ $name ] ?? null, $value ) || ! self::hit( $when, $value, $expected[ $name ] ?? null ) ) {
					continue;
				}
				$m        = YSCartSettingsTexts::field( $key, (string) $name, $m );
				$labels[] = $m['label'];
				$shown    = YSCartSettingsFields::text( $m, $value );
			}
			if ( [] !== $labels ) {
				$out[] = strtr(
					YSCartSettingsImpactTexts::of( $text ),
					[
						'{label}' => implode( __( '、', 'ys-mcp' ), $labels ),
						'{what}'  => implode( __( '、', 'ys-mcp' ), array_map( static fn( $x ) => (string) preg_replace( '/^啟用於?\s*(?=\S)/u', '', $x ), $labels ) ),
						'{new}'   => $shown,
					]
				);
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * 這個區塊的規則。
	 *
	 * @param string $key 區塊代碼。
	 * @return array<int, array{0: string, 1: string, 2: string, 3?: string}>
	 */
	public static function rules( string $key ): array {
		$out = [];
		foreach ( self::RULES as $keys => $rules ) {
			if ( in_array( $key, explode( '|', $keys ), true ) ) {
				$out = array_merge( $out, $rules );
			}
		}
		return $out;
	}

	/**
	 * 新的值符不符合「什麼時候」（純函式）。
	 *
	 * @param string $when  見 RULES。
	 * @param mixed  $value 新值。
	 * @param mixed  $old   舊值。
	 */
	private static function hit( string $when, $value, $old ): bool {
		$text = is_array( $value ) ? '' : YSCartForm::scalar( $value );
		switch ( $when ) {
			case 'any':
				return true;
			case 'on':
			case 'off':
				return ( 'on' === $when ) === YSCartFieldLimits::on_off( $value );
			case 'live':
				return in_array( $text, [ '0', 'production' ], true );
			case 'test':
				return in_array( $text, [ '1', 'sandbox', 'test' ], true );
			case 'less':
			case 'more':
				$was = is_array( $old ) ? '' : YSCartForm::scalar( $old );
				return is_numeric( $text ) && ( 'less' === $when ? '' === $was || (float) $text < (float) $was : is_numeric( $was ) && (float) $text > (float) $was );
			case 'none':
				return [] === $value;
			case 'empty':
			case 'filled':
				return ( 'empty' === $when ) === ( '' === $text );
		}
		return substr( $when, 1 ) === $text;
	}
}
