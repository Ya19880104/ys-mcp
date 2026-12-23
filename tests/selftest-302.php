<?php
/**
 * YS MCP 跟上 YS CART 3.0.2／3.0.2.1 的自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-302.php
 * 涵蓋：
 * A. 商店設定分頁改白名單（安全、進階、訂閱、多溫層、商品頁籤與不認得的分頁只能讀；其他分頁只開放審過的欄位）；折扣設定白名單。
 * B. 全站商品頁籤：表單解析、整份順序計畫（每個現有頁籤都要出現或刪除、固定項目不能刪、上限、內容檢查）、送出欄位、雜湊。
 * C. 單件商品頁籤：計畫（自訂整組取代、全域頁籤逐一改顯示／隱藏／覆寫、描述開關）、送出欄位；有 YS CART 3.0.2 時核對基準值算法。
 * D. 自訂物流：整份清單計畫（id 對得上、刪除要明列、幣別位數、後台看不到的列要擋）、雜湊。
 * E. API 金鑰：只回白名單中繼資料（沒有 secret、來源 IP）；REST 通道連讀都不開。
 * F. 金額：依幣別位數（新台幣整數、美元到分）；改價、規格、新增商品、自訂物流都一樣。
 * G. 訂單提醒：非新台幣的貨到付款物流單、外幣發票、已付款訂單取消。
 * H. 工具定義：新工具、核准、風險等級、ALWAYS_APPROVAL 雙保險、status 的幣別與功能。
 * J. 核准頁（所有工具共用）：預覽與完整參數逐字顯示（&#92; 這類實體不解碼）、一般內容顯示不變、長內容收成三行加「展開」（只用中央樣式）；
 *    稽核紀錄頁的工具名稱、說明、參數也逐字顯示（J5，實際載入模板輸出）；頁籤預覽的去向列寫網域總數、超過 20 個改紅色（J6，誘餌網域負例）。
 *
 * 純邏輯測項不碰資料庫；任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartApiKeyTools;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartForm;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartPack;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartReadTools;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsTools;
use YangSheep\MCP\Tools\YSCart\YSCartShippingTools;
use YangSheep\MCP\Tools\YSCart\YSCartTabTools;
use YangSheep\MCP\Tools\YSCart\YSCartWriteTools;

$ys_302_fail  = 0;
$ys_302_pass  = 0;
$ys_302_check = static function ( string $label, bool $ok ) use ( &$ys_302_fail, &$ys_302_pass ): void {
	if ( $ok ) {
		++$ys_302_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_302_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_302_try = static function ( string $label, callable $fn ) use ( $ys_302_check ): void {
	try {
		$ys_302_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_302_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 160 ) . '）', false );
	}
};
$ys_302_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';
$ys_302_say  = static function ( string $text ): void {
	echo '      ' . $text . "\n";
};

// ═══════════════ A. 設定白名單 ═══════════════

$ys_302_try( '[A1] 結帳設定：訪客免 Email、轉帳等待天數、運送國家、購物車天數可以改', static function () use ( $ys_302_say ): bool {
	foreach ( [ 'ys_ec_guest_email_optional', 'ys_ec_guest_checkout_enabled', 'bank_transfer_wait_days', 'ys_ec_shipping_countries[]', 'ys_ec_cart_guest_expiry_days', 'checkout_order_note', 'ys_ec_auto_complete_digital_orders' ] as $name ) {
		$why = YSCartSettingsTools::field_write_error( 'store_checkout', $name );
		if ( null !== $why ) {
			$ys_302_say( "不該擋：{$name}（{$why}）" );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[A2] 結帳設定：付款對帳、AFTEE 強制台灣、不認得的欄位不能改', static function (): bool {
	return null !== YSCartSettingsTools::field_write_error( 'store_checkout', 'payment_reconcile_before_timeout' )
		&& null !== YSCartSettingsTools::field_write_error( 'store_checkout', 'payment_reconcile_max_holds' )
		&& null !== YSCartSettingsTools::field_write_error( 'store_checkout', 'ys_ec_aftee_force_tw' )
		&& null !== YSCartSettingsTools::field_write_error( 'store_checkout', 'ysmcp302_unknown' );
} );
$ys_302_try( '[A3] 基本設定：管理員信箱不能改、商店名稱可以改', static function (): bool {
	return null !== YSCartSettingsTools::field_write_error( 'store_general', 'admin_email' )
		&& null === YSCartSettingsTools::field_write_error( 'store_general', 'shop_name' );
} );
$ys_302_try( '[A4] 安全／進階／訂閱／多溫層分頁整頁只能讀（信任代理、速率限制、Turnstile、日誌、續扣）', static function () use ( $ys_302_say ): bool {
	$cases = [
		'store_security'     => [ 'ys_ec_trusted_proxies_admin', 'ys_ec_rate_limit_enabled', 'ys_ec_rl_max' ],
		'store_advanced'     => [ 'turnstile_checkout_enabled', 'turnstile_order_lookup_enabled', 'log_level' ],
		'store_subscription' => [ 'renewal_lead_days' ],
		'store_temperature'  => [ 'ys_ec_cart_partition_capability' ],
	];
	foreach ( $cases as $key => $names ) {
		foreach ( $names as $name ) {
			if ( null === YSCartSettingsTools::field_write_error( $key, $name ) ) {
				$ys_302_say( "沒擋：{$key} {$name}" );
				return false;
			}
		}
	}
	return true;
} );
$ys_302_try( '[A5] 商品頁籤分頁不能用一般設定工具改，訊息指向專用工具', static function (): bool {
	$why = (string) YSCartSettingsTools::field_write_error( 'store_product_tabs', 'ys_ec_global_tabs[d][active]' );
	return '' !== $why && false !== strpos( $why, 'yscart-global-tabs-update' );
} );
$ys_302_try( '[A6] add-on 或新版加的不認得分頁預設只能讀', static function (): bool {
	return null !== YSCartSettingsTools::field_write_error( 'store_ysmcp302addon', 'anything' );
} );
$ys_302_try( '[A7] 商店頁：篩選安全開關不能改、欄數可以改；生日：立即發放不能改、開關可以改', static function (): bool {
	return null !== YSCartSettingsTools::field_write_error( 'store_shop', 'ys_ec_feature_filter_security' )
		&& null === YSCartSettingsTools::field_write_error( 'store_shop', 'ys_ec_shop_columns' )
		&& null !== YSCartSettingsTools::field_write_error( 'store_birthday', 'ys_ec_birthday_run_now' )
		&& null === YSCartSettingsTools::field_write_error( 'store_birthday', 'birthday_enabled' );
} );
$ys_302_try( '[A8] 隱私與條款：會員刪除處置不能改、連結可以改；樣式色票可以改', static function (): bool {
	return null !== YSCartSettingsTools::field_write_error( 'store_legal', 'ys_ec_account_deletion_mode' )
		&& null === YSCartSettingsTools::field_write_error( 'store_legal', 'privacy_policy_url' )
		&& null === YSCartSettingsTools::field_write_error( 'store_style', 'fe_primary_color' );
} );
$ys_302_try( '[A9] 折扣設定改白名單：取整、套用模式、門檻基準、贈品顯示可以改，其他不行', static function (): bool {
	foreach ( [ 'price_rounding', 'discount_apply_mode', 'ys_discount_tier_badge_mode', 'discount_threshold_gift_all', 'discount_threshold_shipping_product', 'ys_ec_gift_checkout_card_title', 'ys_ec_gift_checkout_reminder' ] as $name ) {
		if ( null !== YSCartSettingsTools::field_write_error( 'discount_settings', $name ) ) {
			return false;
		}
	}
	return null !== YSCartSettingsTools::field_write_error( 'discount_settings', 'ysmcp302_other' );
} );

// A10～A18：剩下六個設定區與樣式、搜尋分頁改成逐欄列名的白名單（欄位照 YS CART 3.0.2 eff23c61 的後台頁）。
$ys_302_allow = static function ( string $key, array $names ) use ( $ys_302_say ): bool {
	foreach ( $names as $name ) {
		$why = YSCartSettingsTools::field_write_error( $key, $name );
		if ( null !== $why ) {
			$ys_302_say( "不該擋：{$key} {$name}（{$why}）" );
			return false;
		}
	}
	return true;
};
$ys_302_deny = static function ( string $key, array $names ) use ( $ys_302_say ): bool {
	foreach ( $names as $name ) {
		if ( null === YSCartSettingsTools::field_write_error( $key, $name ) ) {
			$ys_302_say( "沒擋：{$key} {$name}" );
			return false;
		}
	}
	return true;
};
$ys_302_val = static fn( string $key, string $name, $value, int $decimals = 0 ) => YSCartSettingsTools::value_error( $key, $name, $value, [ 'decimals' => $decimals, 'hosts' => [ 'shop.example.test' ] ] );

$ys_302_try( '[A10] 購物金設定：折抵條件、上限、階梯、有效天數、到期提醒、推薦獎勵可以改；nonce 與不認得的欄位不行', static function () use ( $ys_302_allow, $ys_302_deny ): bool {
	return $ys_302_allow( 'credit_settings', [ 'credit_enabled', 'credit_redeem_condition', 'credit_simple_cap', 'credit_simple_cap_type', 'credit_tiers_threshold[]', 'credit_tiers_cap[]', 'credit_tiers_cap_type[]', 'credit_tier_unlimited', 'credit_allow_custom_amount', 'credit_expire_days', 'credit_expiry_reminder_enabled', 'credit_expiry_reminder_days', 'referral_enabled', 'referral_referrer_reward', 'referral_referee_reward' ] )
		&& $ys_302_deny( 'credit_settings', [ '_ys_ec_credit_settings_nonce', '_wp_http_referer', 'credit_redeem_tiers', 'credit_max_use_percent', 'ysmcp302_other' ] );
} );
$ys_302_try( '[A11] 購物金金額照幣別位數、獎勵與天數要整數（不四捨五入）', static function () use ( $ys_302_val, $ys_302_say ): bool {
	$bad  = [
		[ 'credit_simple_cap', '10.5', 0 ],
		[ 'credit_simple_cap', '10.555', 2 ],
		[ 'credit_tiers_threshold[]', [ '100', '200.5' ], 0 ],
		[ 'credit_tiers_cap[]', [ '1e1', '-5' ], 0 ],
		[ 'referral_referrer_reward', '10.5', 2 ],
		[ 'referral_referee_reward', 'abc', 0 ],
		[ 'credit_expiry_reminder_days', '31', 0 ],
		[ 'credit_expiry_reminder_days', '0', 0 ],
		[ 'credit_expire_days', '1.5', 0 ],
	];
	$good = [
		[ 'credit_simple_cap', '10', 0 ],
		[ 'credit_simple_cap', '10.5', 2 ],
		[ 'credit_simple_cap', '', 0 ],
		[ 'credit_tiers_threshold[]', [ '0', '1000' ], 0 ],
		[ 'credit_tiers_cap[]', [ '50', '' ], 0 ],
		[ 'referral_referrer_reward', '100', 0 ],
		[ 'credit_expiry_reminder_days', '30', 0 ],
		[ 'credit_expire_days', '0', 0 ],
		[ 'credit_enabled', true, 0 ],
	];
	foreach ( $bad as [ $name, $value, $dec ] ) {
		if ( null === $ys_302_val( 'credit_settings', $name, $value, $dec ) ) {
			$ys_302_say( "沒擋：{$name} " . wp_json_encode( $value ) . "（{$dec} 位）" );
			return false;
		}
	}
	foreach ( $good as [ $name, $value, $dec ] ) {
		$err = $ys_302_val( 'credit_settings', $name, $value, $dec );
		if ( null !== $err ) {
			$ys_302_say( "不該擋：{$name} " . wp_json_encode( $value ) . '（' . $err->get_error_message() . '）' );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[A12] 列印設定：七個欄位可以改、轉址與 nonce 不行；暫存天數 1～90', static function () use ( $ys_302_allow, $ys_302_deny, $ys_302_val ): bool {
	return $ys_302_allow( 'print_settings', [ 'invoice_enabled', 'shipping_enabled', 'mark_status_on_print', 'print_mark_status', 'send_email_on_print', 'send_email_status', 'temp_retention_days' ] )
		&& $ys_302_deny( 'print_settings', [ '_ys_ec_redirect', '_wpnonce', 'ysmcp302_other' ] )
		&& null !== $ys_302_val( 'print_settings', 'temp_retention_days', '91' )
		&& null !== $ys_302_val( 'print_settings', 'temp_retention_days', '0' )
		&& null === $ys_302_val( 'print_settings', 'temp_retention_days', '7' );
} );
$ys_302_try( '[A13] 進階介面：選單模式、儀表板導向、小工具顯示可以改；誰能切換原生介面、誰看得到小工具（權限類）不行；scope=self 時整頁不能經 MCP 存', static function () use ( $ys_302_allow, $ys_302_deny, $ys_302_val ): bool {
	$why = (string) YSCartSettingsTools::field_write_error( 'advanced_ui', 'dashboard_widget_roles' );
	return $ys_302_allow( 'advanced_ui', [ 'ys_ec_admin_menu_mode', 'admin_shell_redirect_dashboard', 'admin_shell_content_bridge_enabled', 'dashboard_widget_enabled', 'dashboard_widget_show_orders', 'dashboard_widget_show_sparkline', 'dashboard_widget_cache_ttl' ] )
		&& $ys_302_deny( 'advanced_ui', [ 'admin_shell_wp_chrome_toggle_scope', 'admin_shell_wp_chrome_toggle_roles', 'admin_shell_wp_chrome_toggle_user_ids', 'dashboard_widget_roles', 'ys_ec_advanced_ui_nonce', 'ysmcp302_other' ] )
		&& false !== strpos( $why, '權限' )
		&& null !== $ys_302_val( 'advanced_ui', 'dashboard_widget_cache_ttl', '30' )
		&& null === $ys_302_val( 'advanced_ui', 'dashboard_widget_cache_ttl', '300' )
		&& null !== YSCartSettingsTools::advanced_ui_scope_error( 'self' )
		&& null === YSCartSettingsTools::advanced_ui_scope_error( 'admins' )
		&& null === YSCartSettingsTools::advanced_ui_scope_error( 'roles' );
} );
$ys_302_try( '[A14] 白牌：Logo 只收本站網址、頁尾文字不收會自動載入外部資源的標籤、頭像開關可以改；轉址與標記欄不行', static function () use ( $ys_302_allow, $ys_302_deny, $ys_302_val ): bool {
	return $ys_302_allow( 'whitelabel', [ 'logo_url', 'footer_text', 'show_avatar' ] )
		&& $ys_302_deny( 'whitelabel', [ '_ys_ec_redirect', 'show_avatar_present', '_wpnonce', 'ysmcp302_other' ] )
		&& null === $ys_302_val( 'whitelabel', 'logo_url', '' )
		&& null === $ys_302_val( 'whitelabel', 'logo_url', 'https://shop.example.test/wp-content/uploads/logo.png' )
		&& null !== $ys_302_val( 'whitelabel', 'logo_url', 'https://tracker.example.net/pixel.png' )
		&& null !== $ys_302_val( 'whitelabel', 'logo_url', '//tracker.example.net/a.png' )
		&& null !== $ys_302_val( 'whitelabel', 'logo_url', 'javascript:alert(1)' )
		&& null === $ys_302_val( 'whitelabel', 'footer_text', '由 <a href="https://shop.example.test/">本店</a> 提供' )
		&& null !== $ys_302_val( 'whitelabel', 'footer_text', '<img src="https://tracker.example.net/p.gif">' )
		&& null !== $ys_302_val( 'whitelabel', 'footer_text', '<span style="background:url(https://tracker.example.net/p.gif)">x</span>' )
		&& null !== $ys_302_val( 'whitelabel', 'footer_text', '<iframe src="https://x.example.net"></iframe>' );
} );
$ys_302_try( '[A15] 內容權限只開放閱讀追蹤；多溫層卡片標籤只開放 card_tags；options.php 與 REST 表單的系統欄不行', static function () use ( $ys_302_allow, $ys_302_deny ): bool {
	return $ys_302_allow( 'content_access', [ 'ys_ca_read_tracking_enabled' ] )
		&& $ys_302_deny( 'content_access', [ 'option_page', 'action', '_wpnonce', '_wp_http_referer', 'ys_ca_ysmcp302' ] )
		&& $ys_302_allow( 'mt_display', [ 'card_tags' ] )
		&& $ys_302_deny( 'mt_display', [ '_wpnonce', 'policy_enabled', 'ysmcp302_other' ] );
} );
$ys_302_try( '[A16] 樣式分頁逐欄列名：17 個色票與登入頁外觀可以改；_hex 文字欄與新的 fe_ 欄位不行', static function () use ( $ys_302_allow, $ys_302_deny ): bool {
	$colors = [ 'fe_primary_color', 'fe_primary_dark', 'fe_primary_light', 'fe_primary_bg', 'fe_btn_color', 'fe_btn_hover', 'fe_card_bg', 'fe_text_color', 'fe_text_muted', 'fe_border_color', 'fe_link_color', 'fe_success_color', 'fe_warning_color', 'fe_danger_color', 'fe_heading_color', 'fe_price_color', 'fe_sale_badge_color' ];
	return $ys_302_allow( 'store_style', array_merge( $colors, [ 'ys_ec_login_appearance' ] ) )
		&& $ys_302_deny( 'store_style', [ 'fe_primary_color_hex', 'fe_sale_badge_color_hex', 'fe_ysmcp302_new', 'fe_' ] )
		&& false !== strpos( (string) YSCartSettingsTools::field_write_error( 'store_style', 'fe_primary_color_hex' ), 'fe_primary_color' );
} );
$ys_302_try( '[A17] 搜尋分頁逐欄列名：15 個欄位可以改、新的 ys_ec_search_ 欄位不行；快取秒數 0 或 30～3600', static function () use ( $ys_302_allow, $ys_302_deny, $ys_302_val ): bool {
	return $ys_302_allow( 'store_search', [ 'ys_ec_search_scopes[]', 'ys_ec_search_custom_post_types[]', 'ys_ec_search_excluded_ids', 'ys_ec_search_excluded_slugs', 'ys_ec_search_cache_ttl', 'ys_ec_search_fuzzy_enabled', 'ys_ec_search_placeholder', 'ys_ec_search_keywords', 'ys_ec_search_keyword_mode', 'ys_ec_search_mega_enabled', 'ys_ec_sidebar_show_counts', 'ys_ec_search_button_bg', 'ys_ec_search_button_text', 'ys_ec_search_border_color', 'ys_ec_search_accent_color' ] )
		&& $ys_302_deny( 'store_search', [ 'ys_ec_search_ysmcp302_new', 'ys_ec_search_rate_limit', 'ys_ec_search_scopes' ] )
		&& null !== $ys_302_val( 'store_search', 'ys_ec_search_cache_ttl', '10' )
		&& null !== $ys_302_val( 'store_search', 'ys_ec_search_cache_ttl', '3601' )
		&& null === $ys_302_val( 'store_search', 'ys_ec_search_cache_ttl', '0' )
		&& null === $ys_302_val( 'store_search', 'ys_ec_search_cache_ttl', '300' );
} );
$ys_302_try( '[A18] 每個設定區塊都是白名單：不認得的欄位一律擋（沒有列欄位的區塊整個只能讀）', static function () use ( $ys_302_deny ): bool {
	foreach ( [ 'discount_settings', 'credit_settings', 'invoice_settings', 'print_settings', 'advanced_ui', 'whitelabel', 'payment_setup', 'shipping_enabled', 'shipping_cod', 'payuni', 'shopline', 'ecpay', 'newebpay', 'jkopay', 'paynow', 'hct', 'giveme', 'shipping_date', 'content_access', 'mt_policy', 'mt_display' ] as $key ) {
		if ( ! $ys_302_deny( $key, [ 'ysmcp302_unknown_field' ] ) ) {
			return false;
		}
	}
	return true;
} );

// ═══════════════ B. 全站商品頁籤 ═══════════════

$ys_302_rows = [
	[ 'key' => 'd', 'id' => 1, 'type' => 'description', 'title' => '', 'content' => '', 'apply_to' => '', 'active' => 1, 'categories' => [] ],
	[ 'key' => 'p', 'id' => 2, 'type' => 'product', 'title' => '', 'content' => '', 'apply_to' => '', 'active' => 1, 'categories' => [] ],
	[ 'key' => 'g3', 'id' => 3, 'type' => 'tab', 'title' => '運送說明', 'content' => '<p>三天內出貨</p>', 'apply_to' => 'all', 'active' => 1, 'categories' => [] ],
	[ 'key' => 'g4', 'id' => 4, 'type' => 'tab', 'title' => '保存方式', 'content' => '<p>冷藏</p>', 'apply_to' => 'categories', 'active' => 1, 'categories' => [ 5, 7 ] ],
];

$ys_302_try( '[B1] 只調順序：照給的順序排、沒提到的欄位保留原值', static function () use ( $ys_302_rows ): bool {
	$plan = YSCartTabTools::plan_global( $ys_302_rows, [ [ 'key' => 'g3' ], [ 'key' => 'd' ], [ 'key' => 'p' ], [ 'key' => 'g4' ] ], [] );
	if ( is_wp_error( $plan ) ) {
		return false;
	}
	$keys = array_map( static fn( $r ) => $r['key'], $plan['rows'] );
	return [ 'g3', 'd', 'p', 'g4' ] === $keys && '運送說明' === $plan['rows'][0]['title'] && [ 5, 7 ] === $plan['rows'][3]['categories'] && [] === $plan['deleted'];
} );
$ys_302_try( '[B2] 現有全域頁籤沒出現在 tabs 也沒列在 delete：拒絕', static function () use ( $ys_302_rows, $ys_302_code ): bool {
	return 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_global( $ys_302_rows, [ [ 'key' => 'd' ], [ 'key' => 'p' ], [ 'key' => 'g3' ] ], [] ) );
} );
$ys_302_try( '[B3] 刪除＋新增：刪除清單是 id、新列用新鍵、id 0', static function () use ( $ys_302_rows ): bool {
	$plan = YSCartTabTools::plan_global(
		$ys_302_rows,
		[ [ 'key' => 'd' ], [ 'key' => 'p' ], [ 'key' => 'g3', 'title' => '出貨說明' ], [ 'key' => 'new', 'title' => '常見問題', 'content' => '<p>Q&amp;A</p>', 'apply_to' => 'all', 'active' => true ] ],
		[ 4 ]
	);
	if ( is_wp_error( $plan ) ) {
		return false;
	}
	$new = $plan['rows'][3];
	return [ 4 ] === $plan['deleted'] && 'n1' === $new['key'] && 0 === $new['id'] && 'tab' === $new['type'] && '出貨說明' === $plan['rows'][2]['title'];
} );
$ys_302_try( '[B4] 固定項目（商品描述、商品自己的頁籤）不能刪、不能少、不能重複', static function () use ( $ys_302_rows, $ys_302_code ): bool {
	$all = [ [ 'key' => 'd' ], [ 'key' => 'p' ], [ 'key' => 'g3' ], [ 'key' => 'g4' ] ];
	return 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_global( $ys_302_rows, [ [ 'key' => 'p' ], [ 'key' => 'g3' ], [ 'key' => 'g4' ] ], [] ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_global( $ys_302_rows, $all, [ 1 ] ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_global( $ys_302_rows, array_merge( $all, [ [ 'key' => 'g3' ] ] ), [] ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_global( $ys_302_rows, $all, [ 3 ] ) );
} );
// 合併主線 0.3.0-beta.12 後：script、iframe、事件屬性由主線的 YSHtmlGuard 先擋（錯誤代碼 ys_mcp_unsafe_html、帶 details），
// YSHtmlGuard 不管、YS CART 規則另外擋的 style 標籤照舊是 ys_mcp_yscart_html_rejected。
$ys_302_try( '[B5] 新頁籤內容有 script／iframe／事件屬性：拒絕（主線 ys_mcp_unsafe_html）；style 標籤：拒絕（ys_mcp_yscart_html_rejected）', static function () use ( $ys_302_rows, $ys_302_code, $ys_302_say ): bool {
	$base = [ [ 'key' => 'd' ], [ 'key' => 'p' ], [ 'key' => 'g3' ], [ 'key' => 'g4' ] ];
	$want = [
		'<script>x</script>'                         => 'ys_mcp_unsafe_html',
		'<iframe src="https://e.example"></iframe>' => 'ys_mcp_unsafe_html',
		'<p onclick="x()">a</p>'                     => 'ys_mcp_unsafe_html',
		'<style>p{color:red}</style><p>a</p>'        => 'ys_mcp_yscart_html_rejected',
	];
	foreach ( $want as $bad => $code ) {
		$plan = YSCartTabTools::plan_global( $ys_302_rows, array_merge( $base, [ [ 'key' => 'new', 'title' => 'x', 'content' => $bad ] ] ), [] );
		if ( $code !== $ys_302_code( $plan ) ) {
			$ys_302_say( '內容 ' . $bad . ' 回 ' . $ys_302_code( $plan ) . '，應該是 ' . $code );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[B6] 指定分類卻沒給分類、標題空白、標題超過 255 字：拒絕', static function () use ( $ys_302_rows, $ys_302_code ): bool {
	$base = [ [ 'key' => 'd' ], [ 'key' => 'p' ], [ 'key' => 'g3' ], [ 'key' => 'g4' ] ];
	return 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_global( $ys_302_rows, array_merge( $base, [ [ 'key' => 'new', 'title' => 'x', 'content' => '', 'apply_to' => 'categories', 'categories' => [] ] ] ), [] ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_global( $ys_302_rows, array_merge( $base, [ [ 'key' => 'new', 'title' => '  ', 'content' => '' ] ] ), [] ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_global( $ys_302_rows, array_merge( $base, [ [ 'key' => 'new', 'title' => str_repeat( '長', 256 ), 'content' => '' ] ] ), [] ) );
} );
$ys_302_try( '[B7] 全域頁籤超過 30 個：拒絕', static function () use ( $ys_302_rows, $ys_302_code ): bool {
	$tabs = [ [ 'key' => 'd' ], [ 'key' => 'p' ], [ 'key' => 'g3' ], [ 'key' => 'g4' ] ];
	for ( $i = 0; $i < 29; $i++ ) {
		$tabs[] = [ 'key' => 'new', 'title' => 'ysmcp302 ' . $i, 'content' => '' ];
	}
	return 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_global( $ys_302_rows, $tabs, [] ) );
} );
$ys_302_try( '[B8] 送出欄位：每列的 id、type、分類多值、刪除清單', static function () use ( $ys_302_rows ): bool {
	$plan  = YSCartTabTools::plan_global( $ys_302_rows, [ [ 'key' => 'd', 'active' => false ], [ 'key' => 'p' ], [ 'key' => 'g4' ], [ 'key' => 'new', 'title' => '新頁籤', 'content' => '<p>x</p>' ] ], [ 3 ] );
	$pairs = YSCartTabTools::global_pairs( $plan['rows'], $plan['deleted'] );
	$has   = static fn( string $n, string $v ) => in_array( [ $n, $v ], $pairs, true );
	$cats  = array_values( array_filter( $pairs, static fn( $p ) => 'ys_ec_global_tabs[g4][categories][]' === $p[0] ) );
	return $has( 'ys_ec_global_tabs[d][id]', '1' ) && $has( 'ys_ec_global_tabs[d][type]', 'description' ) && $has( 'ys_ec_global_tabs[d][active]', '0' )
		&& $has( 'ys_ec_global_tabs[p][type]', 'product' ) && $has( 'ys_ec_global_tabs[g4][apply_to]', 'categories' ) && 2 === count( $cats )
		&& $has( 'ys_ec_global_tabs[n1][id]', '0' ) && $has( 'ys_ec_global_tabs[n1][type]', 'tab' ) && $has( 'ys_ec_global_tabs[n1][apply_to]', 'all' )
		&& $has( 'ys_ec_global_tabs_deleted[]', '3' ) && 'ys_ec_global_tabs[d][id]' === $pairs[0][0];
} );
$ys_302_try( '[B9] 從後台表單解析現有列：新增列範本（data-ys-ec-name）不算', static function () use ( $ys_302_say ): bool {
	$h    = static fn( string $n, string $v ) => '<input type="hidden" name="' . esc_attr( $n ) . '" value="' . esc_attr( $v ) . '">';
	$html = '<form id="ys-ec-settings-form" method="post" action="admin.php?page=ys-ec-settings&tab=product_tabs">'
		. $h( '_ys_ec_settings_nonce', 'n' ) . $h( 'ys_ec_global_tabs_present', '1' )
		. $h( 'ys_ec_global_tabs[d][id]', '1' ) . $h( 'ys_ec_global_tabs[d][type]', 'description' ) . $h( 'ys_ec_global_tabs[d][active]', '1' )
		. $h( 'ys_ec_global_tabs[p][id]', '2' ) . $h( 'ys_ec_global_tabs[p][type]', 'product' ) . $h( 'ys_ec_global_tabs[p][active]', '1' )
		. $h( 'ys_ec_global_tabs[g4][id]', '4' ) . $h( 'ys_ec_global_tabs[g4][type]', 'tab' ) . $h( 'ys_ec_global_tabs[g4][title]', '保存方式' ) . $h( 'ys_ec_global_tabs[g4][content]', '<p>冷藏</p>' )
		. $h( 'ys_ec_global_tabs[g4][apply_to]', 'categories' ) . $h( 'ys_ec_global_tabs[g4][active]', '1' ) . $h( 'ys_ec_global_tabs[g4][categories][]', '5' ) . $h( 'ys_ec_global_tabs[g4][categories][]', '7' )
		. '<template id="ys-ec-gt-row"><input type="hidden" data-ys-ec-name="ys_ec_global_tabs[__K__][type]" value="tab"></template>'
		. $h( 'ys_ec_form_end', 'ysf1.x' ) . '</form>';
	$form = YSCartForm::from_html( '<html><body>' . $html . '</body></html>', admin_url( 'admin.php?page=ys-ec-settings&tab=product_tabs' ), [ 'id' => 'ys-ec-settings-form' ] );
	if ( null === $form ) {
		$ys_302_say( '表單解析不到' );
		return false;
	}
	$rows = YSCartTabTools::form_global_rows( $form );
	return 3 === count( $rows ) && 'g4' === $rows[2]['key'] && 4 === $rows[2]['id'] && [ 5, 7 ] === $rows[2]['categories'] && 'description' === $rows[0]['type'] && 1 === $rows[0]['active'];
} );
$ys_302_try( '[B10] 雜湊：內容一樣就一樣，標題或順序改了就不同', static function () use ( $ys_302_rows ): bool {
	$a       = YSCartTabTools::global_hash( $ys_302_rows );
	$changed = $ys_302_rows;
	$changed[2]['title'] = '另一個標題';
	return $a === YSCartTabTools::global_hash( $ys_302_rows ) && $a !== YSCartTabTools::global_hash( $changed ) && $a !== YSCartTabTools::global_hash( array_reverse( $ys_302_rows ) ) && 32 === strlen( $a );
} );

$ys_302_try( '[B11] 有 YS CART 3.0.2 時：從資料表列推出的頁籤列和後台表單送出的一樣（驗證與預覽不開工作階段，靠這個對得上執行時的表單）', static function () use ( $ys_302_say ): bool {
	if ( ! class_exists( '\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabState' ) ) {
		$ys_302_say( '這個站沒有 YS CART 3.0.2 的商品頁籤，略過（算 PASS）' );
		return true;
	}
	$store = [
		[ 'id' => 9, 'tab_title' => '', 'tab_content' => 'ys-tab-slot:product', 'apply_to' => 'all', 'apply_ids' => null, 'sort_order' => 0, 'is_active' => 1 ],
		[ 'id' => 3, 'tab_title' => "運送\r\n說明", 'tab_content' => "<p>a</p>\r\n<p>b</p>", 'apply_to' => 'categories', 'apply_ids' => '[7,5,5]', 'sort_order' => 1, 'is_active' => 1 ],
		[ 'id' => 4, 'tab_title' => '舊資料', 'tab_content' => 'x', 'apply_to' => 'ysmcp302-unknown', 'apply_ids' => null, 'sort_order' => 2, 'is_active' => 1 ],
		[ 'id' => 5, 'tab_title' => '  ', 'tab_content' => 'broken', 'apply_to' => 'all', 'apply_ids' => null, 'sort_order' => 3, 'is_active' => 1 ],
		[ 'id' => 6, 'tab_title' => '範本', 'tab_content' => 't', 'apply_to' => 'template', 'apply_ids' => null, 'sort_order' => 4, 'is_active' => 1 ],
		[ 'id' => 8, 'tab_title' => '', 'tab_content' => 'ys-tab-slot:description', 'apply_to' => 'all', 'apply_ids' => null, 'sort_order' => 5, 'is_active' => 0 ],
	];
	$rows = YSCartTabTools::rows_from_store( $store );
	$keys = array_column( $rows, 'key' );
	$ok   = [ 'p', 'g3', 'g4', 'd' ] === $keys
		&& 9 === $rows[0]['id'] && 1 === $rows[0]['active']
		&& "運送\n說明" === $rows[1]['title'] && "<p>a</p>\n<p>b</p>" === $rows[1]['content'] && 'categories' === $rows[1]['apply_to'] && [ 5, 7 ] === $rows[1]['categories'] && 1 === $rows[1]['active']
		&& 'all' === $rows[2]['apply_to'] && 0 === $rows[2]['active']
		&& 8 === $rows[3]['id'] && 0 === $rows[3]['active'];
	$none = YSCartTabTools::rows_from_store( [] );
	if ( ! $ok ) {
		$ys_302_say( '推出來的列：' . wp_json_encode( $rows, JSON_UNESCAPED_UNICODE ) );
	}
	return $ok && [ 'd', 'p' ] === array_column( $none, 'key' ) && 0 === $none[0]['id'] && 1 === $none[0]['active'];
} );

// ═══════════════ C. 單件商品頁籤 ═══════════════

$ys_302_state = [
	'custom'  => [ [ 'title' => '尺寸', 'content' => '<p>S、M</p>', 'active' => 1, 'orphan' => false ] ],
	'globals' => [ 3 => [ 'mode' => 'hide', 'active' => 0 ] ],
	'desc'    => 1,
];
$ys_302_gids = [ 3, 4 ];

$ys_302_try( '[C1] 自訂頁籤整組取代、全域與描述保持原樣', static function () use ( $ys_302_state, $ys_302_gids ): bool {
	$plan = YSCartTabTools::plan_product( $ys_302_state, [ 'custom' => [ [ 'title' => '尺寸', 'content' => '<p>S</p>' ], [ 'title' => '材質', 'content' => '<p>棉</p>', 'active' => false ] ] ], $ys_302_gids );
	return ! is_wp_error( $plan ) && 2 === count( $plan['custom'] ) && 0 === $plan['custom'][1]['active'] && 1 === $plan['custom'][0]['active'] && isset( $plan['globals'][3] ) && 1 === $plan['desc'];
} );
$ys_302_try( '[C2] 全域頁籤：覆寫一個（預設顯示）、另一個維持隱藏', static function () use ( $ys_302_state, $ys_302_gids ): bool {
	$plan = YSCartTabTools::plan_product( $ys_302_state, [ 'globals' => [ '4' => [ 'mode' => 'override', 'title' => '這件的保存方式', 'content' => '<p>常溫</p>' ] ] ], $ys_302_gids );
	return ! is_wp_error( $plan ) && 'hide' === $plan['globals'][3]['mode'] && 'override' === $plan['globals'][4]['mode'] && 1 === $plan['globals'][4]['active'] && '這件的保存方式' === $plan['globals'][4]['title'];
} );
$ys_302_try( '[C3] 全域頁籤改回顯示＝拿掉這件商品的狀態；描述可以關', static function () use ( $ys_302_state, $ys_302_gids ): bool {
	$plan = YSCartTabTools::plan_product( $ys_302_state, [ 'globals' => [ '3' => [ 'mode' => 'show' ] ], 'description_active' => false ], $ys_302_gids );
	return ! is_wp_error( $plan ) && [] === $plan['globals'] && 0 === $plan['desc'] && 1 === count( $plan['custom'] );
} );
$ys_302_try( '[C4] 不是這個站的全域頁籤 id、模式不對、覆寫沒給標題：拒絕', static function () use ( $ys_302_state, $ys_302_gids, $ys_302_code ): bool {
	return 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_product( $ys_302_state, [ 'globals' => [ '99' => [ 'mode' => 'hide' ] ] ], $ys_302_gids ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_product( $ys_302_state, [ 'globals' => [ '4' => [ 'mode' => 'delete' ] ] ], $ys_302_gids ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_product( $ys_302_state, [ 'globals' => [ '4' => [ 'mode' => 'override', 'content' => 'x' ] ] ], $ys_302_gids ) );
} );
// 合併主線後 iframe 由 YSHtmlGuard 先擋：代碼從 ys_mcp_yscart_html_rejected 改成主線的 ys_mcp_unsafe_html（見 B5）。
$ys_302_try( '[C5] 自訂頁籤超過 20 個、內容有 iframe（主線 ys_mcp_unsafe_html）、沒有要改的：拒絕', static function () use ( $ys_302_state, $ys_302_gids, $ys_302_code ): bool {
	$many = array_fill( 0, 21, [ 'title' => 't', 'content' => '' ] );
	return 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_product( $ys_302_state, [ 'custom' => $many ], $ys_302_gids ) )
		&& 'ys_mcp_unsafe_html' === $ys_302_code( YSCartTabTools::plan_product( $ys_302_state, [ 'custom' => [ [ 'title' => 't', 'content' => '<iframe src="x"></iframe>' ] ] ], $ys_302_gids ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartTabTools::plan_product( $ys_302_state, [], $ys_302_gids ) );
} );
$ys_302_try( '[C6] 送出欄位：自訂列 c1…、全域只送非預設、描述開關', static function () use ( $ys_302_state, $ys_302_gids ): bool {
	$plan  = YSCartTabTools::plan_product( $ys_302_state, [ 'globals' => [ '4' => [ 'mode' => 'override', 'title' => '覆寫', 'content' => '<p>c</p>', 'active' => false ] ] ], $ys_302_gids );
	$pairs = YSCartTabTools::product_pairs( $plan );
	$has   = static fn( string $n, string $v ) => in_array( [ $n, $v ], $pairs, true );
	return $has( 'ys_ec_tabs[c1][title]', '尺寸' ) && $has( 'ys_ec_tabs[c1][active]', '1' )
		&& $has( 'ys_ec_tabs_globals[3][mode]', 'show' ) && $has( 'ys_ec_tabs_globals[3][active]', '0' )
		&& $has( 'ys_ec_tabs_globals[4][mode]', 'override' ) && $has( 'ys_ec_tabs_globals[4][active]', '0' ) && $has( 'ys_ec_tabs_globals[4][title]', '覆寫' )
		&& $has( 'ys_ec_tabs_description_active', '1' );
} );
$ys_302_try( '[C7] 有 YS CART 3.0.2 時：MCP 算的基準值和 YS CART 存檔後讀回的一樣', static function () use ( $ys_302_state, $ys_302_gids, $ys_302_say ): bool {
	$state = '\YangSheep\Ecommerce\Services\ProductTabs\YSProductTabState';
	if ( ! class_exists( $state ) ) {
		$ys_302_say( '這個站沒有 YS CART 3.0.2 的商品頁籤，略過（算 PASS）' );
		return true;
	}
	$plan    = YSCartTabTools::plan_product( $ys_302_state, [ 'globals' => [ '4' => [ 'mode' => 'override', 'title' => '覆寫', 'content' => '<p>c</p>' ] ] ], $ys_302_gids );
	$globals = [
		[ 'id' => 3, 'tab_title' => 'G3', 'tab_content' => 'x', 'apply_to' => 'all', 'apply_ids' => null, 'sort_order' => 0, 'is_active' => 1 ],
		[ 'id' => 4, 'tab_title' => 'G4', 'tab_content' => 'y', 'apply_to' => 'all', 'apply_ids' => null, 'sort_order' => 1, 'is_active' => 1 ],
	];
	$rows = $state::product_rows_for_save( [ 'tabs' => $plan['custom'], 'globals' => $plan['globals'], 'desc' => $plan['desc'] ], true );
	foreach ( $rows as $i => $row ) {
		$rows[ $i ]['id'] = $i + 1;
	}
	return $state::admin_state( $rows, $globals )['baseline'] === YSCartTabTools::state_baseline( $plan );
} );

// ═══════════════ D. 自訂物流 ═══════════════

$ys_302_methods = [
	[ 'id' => 'custom_peisong', 'name' => '配送', 'description' => '', 'base_cost' => 0, 'free_threshold' => 0, 'enabled' => 1 ],
	[ 'id' => 'custom_lengdong', 'name' => '冷凍宅配', 'description' => '週二出貨', 'base_cost' => 150, 'free_threshold' => 2000, 'enabled' => 0 ],
];

$ys_302_try( '[D1] 改一筆運費、新增一筆、另一筆沒提到的欄位保留原值', static function () use ( $ys_302_methods ): bool {
	$plan = YSCartShippingTools::plan_custom( $ys_302_methods, [ [ 'id' => 'custom_peisong', 'base_cost' => 60 ], [ 'id' => 'custom_lengdong' ], [ 'name' => 'ysmcp302 自取', 'base_cost' => 0, 'free_threshold' => 0, 'enabled' => true ] ], [], 0 );
	if ( is_wp_error( $plan ) ) {
		return false;
	}
	$m = $plan['methods'];
	return 3 === count( $m ) && 'custom_peisong' === $m[0]['id'] && '60' === $m[0]['base_cost'] && '配送' === $m[0]['name']
		&& '150' === $m[1]['base_cost'] && '2000' === $m[1]['free_threshold'] && 0 === $m[1]['enabled'] && '週二出貨' === $m[1]['description']
		&& ! array_key_exists( 'id', $m[2] ) && 1 === $m[2]['enabled'];
} );
$ys_302_try( '[D2] 幣別位數：新台幣不收小數；美元收到分、超過兩位拒絕', static function () use ( $ys_302_methods, $ys_302_code ): bool {
	$keep = [ [ 'id' => 'custom_lengdong' ] ];
	$usd  = YSCartShippingTools::plan_custom( $ys_302_methods, array_merge( [ [ 'id' => 'custom_peisong', 'base_cost' => '12.5' ] ], $keep ), [], 2 );
	return 'ys_mcp_yscart_price_not_integer' === $ys_302_code( YSCartShippingTools::plan_custom( $ys_302_methods, array_merge( [ [ 'id' => 'custom_peisong', 'base_cost' => 60.5 ] ], $keep ), [], 0 ) )
		&& ! is_wp_error( $usd ) && '12.50' === $usd['methods'][0]['base_cost']
		&& 'ys_mcp_yscart_price_too_precise' === $ys_302_code( YSCartShippingTools::plan_custom( $ys_302_methods, array_merge( [ [ 'id' => 'custom_peisong', 'base_cost' => '12.345' ] ], $keep ), [], 2 ) );
} );
$ys_302_try( '[D3] 現有物流沒出現也沒列在 delete、不認得的 id、重複 id：拒絕；列在 delete 就刪', static function () use ( $ys_302_methods, $ys_302_code ): bool {
	$del = YSCartShippingTools::plan_custom( $ys_302_methods, [ [ 'id' => 'custom_peisong' ] ], [ 'custom_lengdong' ], 0 );
	return 'ys_mcp_invalid_input' === $ys_302_code( YSCartShippingTools::plan_custom( $ys_302_methods, [ [ 'id' => 'custom_peisong' ] ], [], 0 ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartShippingTools::plan_custom( $ys_302_methods, [ [ 'id' => 'custom_peisong' ], [ 'id' => 'custom_lengdong' ], [ 'id' => 'custom_ysmcp302x' ] ], [], 0 ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartShippingTools::plan_custom( $ys_302_methods, [ [ 'id' => 'custom_peisong' ], [ 'id' => 'custom_peisong' ], [ 'id' => 'custom_lengdong' ] ], [], 0 ) )
		&& ! is_wp_error( $del ) && 1 === count( $del['methods'] ) && [ 'custom_lengdong' ] === $del['deleted'];
} );
$ys_302_try( '[D4] 負數、非數字、名稱空白：拒絕', static function () use ( $ys_302_methods, $ys_302_code ): bool {
	$keep = [ [ 'id' => 'custom_lengdong' ] ];
	return 'ys_mcp_yscart_price_negative' === $ys_302_code( YSCartShippingTools::plan_custom( $ys_302_methods, array_merge( [ [ 'id' => 'custom_peisong', 'base_cost' => -1 ] ], $keep ), [], 0 ) )
		&& 'ys_mcp_yscart_price_invalid' === $ys_302_code( YSCartShippingTools::plan_custom( $ys_302_methods, array_merge( [ [ 'id' => 'custom_peisong', 'free_threshold' => 'abc' ] ], $keep ), [], 0 ) )
		&& 'ys_mcp_invalid_input' === $ys_302_code( YSCartShippingTools::plan_custom( $ys_302_methods, array_merge( [ [ 'id' => 'custom_peisong', 'name' => ' ' ] ], $keep ), [], 0 ) );
} );
$ys_302_try( '[D5] 後台列表看不到的物流（例如幣別切換後的小數運費）：整份送出會刪掉它，擋下來', static function () use ( $ys_302_methods, $ys_302_code ): bool {
	$raw = array_merge( $ys_302_methods, [ [ 'id' => 'custom_hidden', 'name' => '舊的', 'base_cost' => 0.49, 'free_threshold' => 0, 'enabled' => 1 ] ] );
	return 1 === YSCartShippingTools::hidden_count( $raw, $ys_302_methods )
		&& 0 === YSCartShippingTools::hidden_count( $ys_302_methods, $ys_302_methods )
		&& 'ys_mcp_yscart_custom_shipping_hidden' === $ys_302_code( YSCartShippingTools::check_hidden( $raw, $ys_302_methods ) );
} );
$ys_302_try( '[D6] 雜湊：清單一樣就一樣，運費改了就不同', static function () use ( $ys_302_methods ): bool {
	$b                 = $ys_302_methods;
	$b[0]['base_cost'] = 60;
	return YSCartShippingTools::hash( $ys_302_methods ) === YSCartShippingTools::hash( $ys_302_methods ) && YSCartShippingTools::hash( $ys_302_methods ) !== YSCartShippingTools::hash( $b );
} );

// ═══════════════ E. API 金鑰 ═══════════════

$ys_302_try( '[E1] 金鑰列只回白名單中繼資料：沒有 secret、salt、指紋、來源規則內容、最後使用 IP', static function (): bool {
	$row = YSCartApiKeyTools::public_key(
		[
			'key_id'             => 'ysk_0123456789ABCDEFGHJK',
			'name'               => 'POS',
			'scopes'             => [ 'orders:read' ],
			'status'             => 'active',
			'effective_status'   => 'active',
			'source_rules'       => [ [ 'type' => 'ip', 'value' => '203.0.113.5' ], [ 'type' => 'ip', 'value' => '203.0.113.6' ] ],
			'last_used_ip'       => '203.0.113.5',
			'secret'             => 'shh',
			'salt'               => 'x',
			'fingerprint'        => 'y',
			'secret_hash'        => 'z',
			'wrong_source_streak' => 2,
		]
	);
	$json = (string) wp_json_encode( $row );
	return 'ysk_0123456789ABCDEFGHJK' === $row['key_id'] && 2 === $row['source_rule_count'] && 2 === $row['wrong_source_streak']
		&& false === strpos( $json, 'shh' ) && false === strpos( $json, '203.0.113' ) && ! array_key_exists( 'salt', $row ) && ! array_key_exists( 'fingerprint', $row ) && ! array_key_exists( 'secret_hash', $row );
} );
$ys_302_try( '[E2] REST 通道：API 金鑰與站台鎖的後台端點連 GET 都封鎖（要用 yscart-api-keys-list）', static function (): bool {
	return '' !== YSRestRoutes::blocked( '/ys-ecommerce-headless/v1/admin/api-keys', 'GET' )
		&& '' !== YSRestRoutes::blocked( '/ys-ecommerce-headless/v1/admin/api-keys/ysk_0123456789ABCDEFGHJK', 'GET' )
		&& '' !== YSRestRoutes::blocked( '/ys-ecommerce-headless/v1/admin/site-lock/relock', 'POST' )
		&& '' === YSRestRoutes::blocked( '/ys-ecommerce-headless/v1/admin/orders', 'GET' );
} );

// ═══════════════ F. 金額 ═══════════════

$ys_302_try( '[F1] 金額位數：新台幣整數；美元到分；超過拒絕、不幫忙四捨五入', static function () use ( $ys_302_code ): bool {
	return '60.00' === YSCartWriteTools::parse_amount( '60', '原價', 0 )
		&& '60.00' === YSCartWriteTools::parse_amount( 60.0, '原價', 0 )
		&& 'ys_mcp_yscart_price_not_integer' === $ys_302_code( YSCartWriteTools::parse_amount( '60.5', '原價', 0 ) )
		&& '12.50' === YSCartWriteTools::parse_amount( '12.5', '原價', 2 )
		&& '12.50' === YSCartWriteTools::parse_amount( '12.50', '原價', 2 )
		&& '0.49' === YSCartWriteTools::parse_amount( 0.49, '原價', 2 )
		&& 'ys_mcp_yscart_price_too_precise' === $ys_302_code( YSCartWriteTools::parse_amount( '12.345', '原價', 2 ) )
		&& 'ys_mcp_yscart_price_negative' === $ys_302_code( YSCartWriteTools::parse_amount( -1, '原價', 2 ) )
		&& 'ys_mcp_yscart_price_invalid' === $ys_302_code( YSCartWriteTools::parse_amount( true, '原價', 2 ) );
} );
$ys_302_try( '[F4] 金額位數：指數、正號、省略整數位的寫法也照實際位數判斷，不會偷偷四捨五入', static function () use ( $ys_302_code ): bool {
	return 'ys_mcp_yscart_price_too_precise' === $ys_302_code( YSCartWriteTools::parse_amount( '1.555e0', '原價', 2 ) )
		&& 'ys_mcp_yscart_price_too_precise' === $ys_302_code( YSCartWriteTools::parse_amount( '+12.555', '原價', 2 ) )
		&& 'ys_mcp_yscart_price_too_precise' === $ys_302_code( YSCartWriteTools::parse_amount( '.555', '原價', 2 ) )
		&& 'ys_mcp_yscart_price_too_precise' === $ys_302_code( YSCartWriteTools::parse_amount( 12.555, '原價', 2 ) )
		&& '0.50' === YSCartWriteTools::parse_amount( '.5', '原價', 2 )
		&& '12.50' === YSCartWriteTools::parse_amount( '+12.5', '原價', 2 )
		&& '15.00' === YSCartWriteTools::parse_amount( '1.5e1', '原價', 0 )
		&& '1.55' === YSCartWriteTools::parse_amount( '1.55e0', '原價', 2 )
		&& 'ys_mcp_yscart_price_not_integer' === $ys_302_code( YSCartWriteTools::parse_amount( '.5', '原價', 0 ) );
} );
$ys_302_try( '[F3] 規格與新增商品的金額也照幣別位數（YS CART 後台會默默取整，預覽才不會和實際存的不同）', static function () use ( $ys_302_code ): bool {
	return null === YSCartProductTools::money_input_error( '60', '價格', 0 )
		&& null === YSCartProductTools::money_input_error( '', '特價', 0 )
		&& null === YSCartProductTools::money_input_error( null, '特價', 0 )
		&& 'ys_mcp_yscart_price_not_integer' === $ys_302_code( YSCartProductTools::money_input_error( '60.5', '價格', 0 ) )
		&& null === YSCartProductTools::money_input_error( '12.5', '價格', 2 )
		&& 'ys_mcp_yscart_price_too_precise' === $ys_302_code( YSCartProductTools::money_input_error( '12.345', '價格', 2 ) )
		&& 'ys_mcp_yscart_price_negative' === $ys_302_code( YSCartProductTools::money_input_error( -3, '價格', 2 ) );
} );
$ys_302_try( '[F5] 新增商品：YS CART 3.0.2 導回 created=1、3.0.1 導回 updated=1 都算存好；都沒有不算', static function (): bool {
	return YSCartProductTools::created_ok( [ 'page' => 'ys-ec-products', 'action' => 'edit', 'id' => '2', 'created' => '1' ] )
		&& YSCartProductTools::created_ok( [ 'page' => 'ys-ec-products', 'action' => 'edit', 'id' => '2', 'updated' => '1' ] )
		&& ! YSCartProductTools::created_ok( [ 'page' => 'ys-ec-products', 'action' => 'new' ] )
		&& ! YSCartProductTools::created_ok( [ 'created' => '0' ] );
} );
$ys_302_try( '[F2] 商店幣別與位數讀得到（新台幣 0、其他 0～2）', static function () use ( $ys_302_say ): bool {
	$cur = YSCartEnv::currency();
	$dec = YSCartEnv::money_decimals();
	$ys_302_say( "這個站：{$cur}，{$dec} 位" );
	return 1 === preg_match( '/^[A-Z]{3}$/', $cur ) && $dec >= 0 && $dec <= 2 && ( 'TWD' !== $cur || 0 === $dec );
} );

// ═══════════════ G. 訂單提醒 ═══════════════

$ys_302_try( '[G1] 非新台幣的貨到付款訂單建物流單：提醒 YS CART 不會送交物流商；新台幣不提醒', static function (): bool {
	$usd = YSCartOrderTools::currency_warnings( (object) [ 'currency' => 'USD', 'payment_method' => 'ys_ec_cod' ], 'shipment' );
	$twd = YSCartOrderTools::currency_warnings( (object) [ 'currency' => 'TWD', 'payment_method' => 'ys_ec_cod' ], 'shipment' );
	return 1 === count( $usd ) && false !== strpos( $usd[0], '新台幣' ) && [] === $twd;
} );
$ys_302_try( '[G2] 外幣訂單開發票：提醒不會開台灣電子發票', static function (): bool {
	$usd = YSCartOrderTools::currency_warnings( (object) [ 'currency' => 'USD', 'payment_method' => 'ys_ec_payuni_credit' ], 'invoice' );
	return 1 === count( $usd ) && false !== strpos( $usd[0], '外幣' );
} );
$ys_302_try( '[G3] 已付款訂單改取消的提醒提到 3.0.2 的「只取消，不退款」也不經 MCP', static function (): bool {
	$text = YSCartOrderTools::paid_cancel_warning();
	return false !== strpos( $text, '只取消，不退款' ) && false !== strpos( $text, '後台' );
} );

// ═══════════════ H. 工具定義 ═══════════════

$ys_302_tools = ( new YSCartPack() )->abilities();

$ys_302_try( '[H1] 有對應功能的站才註冊新工具（商品頁籤、自訂物流、API 金鑰）', static function () use ( $ys_302_tools, $ys_302_say ): bool {
	$want = [];
	if ( YSCartTabTools::available() ) {
		$want = array_merge( $want, [ 'global-tabs-get', 'global-tabs-update', 'product-tabs-get', 'product-tabs-update' ] );
	}
	if ( YSCartShippingTools::available() ) {
		$want = array_merge( $want, [ 'custom-shipping-list', 'custom-shipping-update' ] );
	}
	if ( YSCartApiKeyTools::available() ) {
		$want[] = 'api-keys-list';
	}
	$missing = array_diff( $want, array_keys( $ys_302_tools ) );
	$ys_302_say( '這個站該有：' . ( [] === $want ? '（沒有）' : implode( '、', $want ) ) );
	if ( [] !== $missing ) {
		$ys_302_say( '缺：' . implode( '、', $missing ) );
	}
	$extra = array_filter( [ 'api-keys-list' => YSCartApiKeyTools::available(), 'global-tabs-update' => YSCartTabTools::available(), 'custom-shipping-update' => YSCartShippingTools::available() ], static fn( $ok, $n ) => ! $ok && isset( $ys_302_tools[ $n ] ), ARRAY_FILTER_USE_BOTH );
	return [] === $missing && [] === $extra;
} );
$ys_302_try( '[H2] 核准與風險：全站頁籤、自訂物流永遠核准；商品頁籤寫入有 validate＋preview；API 金鑰只讀', static function (): bool {
	$defs = [
		'global-tabs-update'     => [ 'risk' => YSAbilityPolicy::RISK_DESTRUCTIVE, 'always_approval' => true, 'validate' => [ YSCartTabTools::class, 'validate_global_update' ], 'preview' => [ YSCartTabTools::class, 'preview_global_update' ] ],
		'custom-shipping-update' => [ 'risk' => YSAbilityPolicy::RISK_DESTRUCTIVE, 'always_approval' => true, 'validate' => [ YSCartShippingTools::class, 'validate_custom_update' ], 'preview' => [ YSCartShippingTools::class, 'preview_custom_update' ] ],
	];
	$tools = ( new YSCartPack() )->abilities();
	foreach ( $defs as $name => $want ) {
		if ( ! isset( $tools[ $name ] ) ) {
			continue; // H1 已核存不存在。
		}
		$d = $tools[ $name ];
		if ( $want['risk'] !== $d['risk'] || true !== ( $d['always_approval'] ?? false ) || ! is_callable( $d['validate'] ?? null ) || ! is_callable( $d['preview'] ?? null ) ) {
			return false;
		}
	}
	if ( isset( $tools['product-tabs-update'] ) && ( YSAbilityPolicy::RISK_WRITE !== $tools['product-tabs-update']['risk'] || ! is_callable( $tools['product-tabs-update']['validate'] ?? null ) || ! is_callable( $tools['product-tabs-update']['preview'] ?? null ) ) ) {
		return false;
	}
	foreach ( [ 'api-keys-list', 'global-tabs-get', 'product-tabs-get', 'custom-shipping-list' ] as $read ) {
		if ( isset( $tools[ $read ] ) && YSAbilityPolicy::RISK_READ !== $tools[ $read ]['risk'] ) {
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[H3] ALWAYS_APPROVAL 雙保險有全站頁籤與自訂物流', static function (): bool {
	return [] === array_diff( [ 'ys-mcp/yscart-global-tabs-update', 'ys-mcp/yscart-custom-shipping-update' ], YSAbilityPolicy::ALWAYS_APPROVAL );
} );
$ys_302_try( '[H4] 金鑰相關只有一支唯讀工具（不建立、不輪替、不暫停、不撤銷）', static function () use ( $ys_302_tools ): bool {
	$keys = array_values( array_filter( array_keys( $ys_302_tools ), static fn( $n ) => 1 === preg_match( '/api-?key|site-lock|secret/', $n ) ) );
	return [] === $keys || [ 'api-keys-list' ] === $keys;
} );
$ys_302_try( '[H5] 改價工具說明寫到美元可到分', static function () use ( $ys_302_tools ): bool {
	$desc = (string) ( $ys_302_tools['product-price-update']['description'] ?? '' );
	return '' === $desc || ( false !== strpos( $desc, '美元' ) && false === strpos( $desc, '金額是 0 以上的整數元' ) );
} );
$ys_302_try( '[H6] status 回商店幣別、金額位數與 3.0.2 功能', static function (): bool {
	$s = YSCartReadTools::status();
	return isset( $s['currency'], $s['money_decimals'], $s['features'] ) && is_array( $s['features'] ) && array_key_exists( 'product_tabs', $s['features'] ) && array_key_exists( 'api_keys', $s['features'] );
} );
$ys_302_try( '[H7] 設定區塊列表：商店設定分頁帶可改欄位說明，唯讀分頁標明', static function (): bool {
	$rows = YSCartSettingsTools::sections()['sections'] ?? [];
	foreach ( $rows as $row ) {
		if ( 0 === strpos( (string) $row['section'], 'store_' ) && '' === (string) ( $row['note'] ?? '' ) ) {
			return false;
		}
	}
	return [] !== $rows;
} );

// ═══════════════ I. 安全補強 ═══════════════

$ys_302_try( '[I1] 頁籤內容的連結與表單去向：列出網域、相對網址算本站、編碼過的 javascript: 也認得', static function () use ( $ys_302_say ): bool {
	$html = '<p><a href="https://Evil.example.net/x?a=1">a</a> <a href=\'/about\'>b</a> <a href=#top>c</a>'
		. '<form action="//forms.example.org/post"><button formaction="https://btn.example.com/go">x</button></form>'
		. '<a href="mailto:hi@example.test">m</a><a href="&#x6a;avascript:alert(1)">j</a><form action=""></form></p>';
	$got  = YSCartTabTools::link_targets( $html );
	$want = [ 'evil.example.net', '本站（相對網址）', 'forms.example.org', 'btn.example.com', 'mailto:', 'javascript:' ];
	if ( [] !== array_diff( $want, $got ) || count( $got ) !== count( $want ) ) {
		$ys_302_say( '去向：' . implode( '、', $got ) );
		return false;
	}
	return [] === YSCartTabTools::link_targets( '<p>沒有連結</p>' );
} );
$ys_302_try( '[I2] 預覽加「HTML 原文」列（截 600 字）與「連結與表單指向」列；空白內容不加', static function (): bool {
	$long  = '<p>' . str_repeat( '甲', 700 ) . '</p>';
	$rows  = YSCartTabTools::source_rows( '新增頁籤', $long );
	$first = $rows[0]['value'] ?? '';
	$links = YSCartTabTools::source_rows( '頁籤', '<p><a href="https://x.example.net/">x</a></p>' );
	return 1 === count( $rows ) && 0 === mb_strpos( $first, '<p>' . str_repeat( '甲', 597 ) ) && mb_strlen( $first ) < 700 && false !== mb_strpos( $first, '只列前 600 字' )
		&& 2 === count( $links ) && '<p><a href="https://x.example.net/">x</a></p>' === $links[0]['value'] && false !== strpos( $links[1]['value'], 'x.example.net' ) && 'warning' === $links[1]['tone']
		&& [] === YSCartTabTools::source_rows( '頁籤', "  \n " );
} );
$ys_302_try( '[I3] 新增商品與規格的金額送正規化的值（新台幣整數字串、美元兩位小數）', static function (): bool {
	return '10' === YSCartProductTools::money_form_value( '1e1', 0 )
		&& '12' === YSCartProductTools::money_form_value( ' 12', 0 )
		&& '12' === YSCartProductTools::money_form_value( '0012', 0 )
		&& '10' === YSCartProductTools::money_form_value( 10, 0 )
		&& '12.50' === YSCartProductTools::money_form_value( '12.5', 2 )
		&& '0.00' === YSCartProductTools::money_form_value( '0', 2 )
		&& '' === YSCartProductTools::money_form_value( '', 0 )
		&& '' === YSCartProductTools::money_form_value( null, 2 );
} );
$ys_302_try( '[I4] REST 通道寫死封鎖：重新驗證、個資匯出與下載、主機資訊、卡片、外送內容、選單權限；一般客戶與訂閱路由不受影響', static function () use ( $ys_302_say ): bool {
	$ns      = '/ys-ecommerce-headless/v1/admin';
	$blocked = [ '/reauth', '/import-export/export', '/import-export/download', '/export-jobs', '/export-jobs/0123456789abcdef0123456789abcdef/download', '/export-jobs/{job_id}/download', '/members/export.csv', '/orders/export', '/subscriptions/export', '/mt-wizard/support-export', '/server/info', '/webhook-deliveries', '/webhook-deliveries/{id}/retry', '/permissions/menu-config', '/permissions/menu-enumeration', '/customers/12/cards', '/customers/{id}/cards', '/Customers/12/Cards/', '/subscriptions/7/card', '/subscriptions/{id}/card' ];
	foreach ( $blocked as $path ) {
		if ( '' === YSRestRoutes::hard_blocked( $ns . $path ) ) {
			$ys_302_say( "沒擋：{$path}" );
			return false;
		}
	}
	foreach ( [ '/customers/12', '/customers/{id}', '/subscriptions/7', '/subscriptions/{id}/cardx', '/orders', '/members' ] as $path ) {
		if ( '' !== YSRestRoutes::hard_blocked( $ns . $path ) ) {
			$ys_302_say( "不該擋：{$path}" );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[I5] 讀自訂物流的例外：回固定文字，不把原始訊息（表名、SQL）回給 AI', static function (): bool {
	$err = YSCartShippingTools::read_exception( new \RuntimeException( "SELECT setting_value FROM wp_ys_ec_settings WHERE 1 -- ysmcp302" ) );
	$msg = $err->get_error_message();
	return 'ys_mcp_yscart_uncertain' === $err->get_error_code() && false === strpos( $msg, 'SELECT' ) && false === strpos( $msg, 'wp_ys_ec_settings' ) && false === strpos( $msg, 'ysmcp302' ) && '' !== $msg;
} );
$ys_302_try( '[I6] 全站頁籤表單要同時有 ys_ec_global_tabs_present=1 與 ys_ec_tab=product_tabs', static function (): bool {
	$make = static function ( string $tab ): ?YSCartForm {
		$hidden = '<input type="hidden" name="_ys_ec_settings_nonce" value="n"><input type="hidden" name="ys_ec_global_tabs_present" value="1">'
			. ( '' !== $tab ? '<input type="hidden" name="ys_ec_tab" value="' . $tab . '">' : '' );
		return YSCartForm::from_html( '<html><body><form id="ys-ec-settings-form" method="post" action="admin.php?page=ys-ec-settings&tab=product_tabs">' . $hidden . '</form></body></html>', 'https://shop.example.test/wp-admin/admin.php?page=ys-ec-settings&tab=product_tabs', [ 'id' => 'ys-ec-settings-form' ] );
	};
	$ok      = $make( 'product_tabs' );
	$wrong   = $make( 'security' );
	$missing = $make( '' );
	if ( null === $ok || null === $wrong || null === $missing ) {
		return false;
	}
	$code = static fn( ?\WP_Error $e ): string => null === $e ? '' : (string) $e->get_error_code();
	return '' === $code( YSCartTabTools::global_form_problem( $ok ) )
		&& 'ys_mcp_yscart_form_missing' === $code( YSCartTabTools::global_form_problem( $wrong ) )
		&& 'ys_mcp_yscart_form_missing' === $code( YSCartTabTools::global_form_problem( $missing ) );
} );

// ═══════════════ I 續. 例外訊息一律不回給 AI；物流方式鍵逐鍵核對 ═══════════════

$ys_302_try( '[I7] 例外轉成錯誤：回固定文字與代碼，原始訊息（SQL、路徑、資料）不出現在回給 AI 的訊息', static function (): bool {
	$err = \YangSheep\MCP\Security\YSErrorSanitizer::from_exception( 'ys_mcp_yscart_unavailable', 'YS CART 產生報表時發生錯誤。', 'yscart 報表', new \RuntimeException( "SELECT * FROM wp_ys_ec_orders WHERE email='a@example.test' /var/lib/x/ysmcp302.php" ) );
	$msg = $err->get_error_message();
	return 'ys_mcp_yscart_unavailable' === $err->get_error_code() && 'YS CART 產生報表時發生錯誤。' === $msg
		&& false === strpos( $msg, 'SELECT' ) && false === strpos( $msg, 'a@example.test' ) && false === strpos( $msg, '/var/lib' );
} );
$ys_302_try( '[I8] 整個外掛 src：出現 getMessage() 的每一行都是寫 error_log（例外原文不回給 AI）；只有後台「模組註冊」分頁的紀錄例外（已換掉路徑、只給管理員看）', static function () use ( $ys_302_say ): bool {
	$src   = dirname( (string) ( new \ReflectionClass( YSCartTabTools::class ) )->getFileName(), 3 );
	$allow = [ 'Tools/Modules/YSModuleRegistrations.php' ];
	$bad   = [];
	$seen  = 0;
	$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src, \FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		if ( 'php' !== strtolower( (string) $file->getExtension() ) ) {
			continue;
		}
		$rel = str_replace( '\\', '/', substr( (string) $file->getPathname(), strlen( $src ) + 1 ) );
		foreach ( (array) file( (string) $file->getPathname() ) as $n => $line ) {
			if ( false === strpos( (string) $line, 'getMessage(' ) ) {
				continue;
			}
			++$seen;
			// 只拿例外訊息跟固定字串比對、沒有回給 AI 的那種寫法不算。
			$compare = 1 === preg_match( '/0 === strpos\( \$e->getMessage\(\), \'[^\']+\' \)/', (string) $line );
			if ( false === strpos( (string) $line, 'error_log(' ) && ! $compare && ! in_array( $rel, $allow, true ) ) {
				$bad[] = $rel . ':' . ( $n + 1 );
			}
		}
	}
	if ( [] !== $bad ) {
		$ys_302_say( '還有回給 AI 的例外原文：' . implode( '、', $bad ) );
		return false;
	}
	return $seen > 5;
} );
$ys_302_try( '[I9] 物流設置的鍵：固定的逐鍵列名（PayUni 宅配加價三個子鍵）、物流方式鍵照 YS CART 的 ID 規則嚴格比對，有站上清單時還要是這個站的物流方式', static function () use ( $ys_302_say ): bool {
	$sec = 'shipping_enabled';
	foreach ( [ 'shipping_enabled[]', 'shipping_base_fee[ys_ec_payuni_ship_home]', 'shipping_free_threshold[custom_%e5%ae%85%e9%85%8d]', 'shipping_description[ys.ec:cvs-711]', 'shipping_description_hidden[x]', 'shipping_payuni_home_surcharges[island_surcharge]', 'shipping_payuni_home_surcharges[weight_surcharge_threshold]', 'shipping_payuni_home_surcharges[weight_surcharge_per_kg]' ] as $name ) {
		if ( null !== YSCartSettingsTools::field_write_error( $sec, $name ) ) {
			$ys_302_say( "不該擋：{$name}" );
			return false;
		}
	}
	foreach ( [ 'shipping_payuni_home_surcharges', 'shipping_payuni_home_surcharges[other]', 'shipping_payuni_home_surcharges[island_surcharge][x]', 'shipping_base_fee[]', 'shipping_base_fee[a b]', 'shipping_base_fee[%zz]', 'shipping_base_fee[' . str_repeat( 'a', 51 ) . ']', 'shipping_base_fee[x][y]', 'shipping_auto_create_label', 'shipping_base_fee_x[x]', 'shipping_description_fields', 'shipping_free_threshold[x' ] as $name ) {
		if ( null === YSCartSettingsTools::field_write_error( $sec, $name ) ) {
			$ys_302_say( "沒擋：{$name}" );
			return false;
		}
	}
	$ctx = [ 'shipping_ids' => [ 'ys_ec_payuni_ship_home', 'custom_a' ] ];
	$err = static fn( string $name, $value, array $c ): bool => null !== YSCartSettingsTools::value_error( $sec, $name, $value, $c );
	return $err( 'shipping_base_fee[custom_b]', '10', $ctx ) && ! $err( 'shipping_base_fee[custom_a]', '10', $ctx )
		&& $err( 'shipping_enabled[]', [ 'custom_a', 'zzz' ], $ctx ) && ! $err( 'shipping_enabled[]', [ 'custom_a' ], $ctx )
		&& ! $err( 'shipping_payuni_home_surcharges[island_surcharge]', '30', $ctx )
		&& $err( 'shipping_enabled[]', [ 'a b' ], [] ) && ! $err( 'shipping_enabled[]', [ 'custom_b' ], [] ) && ! $err( 'shipping_base_fee[custom_b]', '10', [] );
} );

// ═══════════════ I 續. 白牌照 YS CART 存的值檢查；連結去向照瀏覽器的解析 ═══════════════

$ys_302_try( '[I10] 白牌 Logo、頁尾文字不是字串（陣列、null、數字）一律拒絕，單元素陣列也不行', static function () use ( $ys_302_val, $ys_302_say ): bool {
	foreach ( [ [ 'logo_url', [ '//evil.example.net/p.gif' ] ], [ 'logo_url', [ 'https://shop.example.test/wp-content/uploads/logo.png' ] ], [ 'logo_url', null ], [ 'logo_url', 12 ], [ 'footer_text', [ '<img src=x>' ] ], [ 'footer_text', [ '本店' ] ], [ 'footer_text', null ] ] as [ $name, $value ] ) {
		$e = $ys_302_val( 'whitelabel', $name, $value );
		if ( null === $e || 'ys_mcp_invalid_input' !== $e->get_error_code() ) {
			$ys_302_say( "沒擋或代碼不對：{$name} " . wp_json_encode( $value ) );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[I11] Logo：空白、控制字元、引號、反斜線、角括號一律拒絕；esc_url_raw() 整理後和原值不同也拒絕；正常的本站網址照收', static function () use ( $ys_302_val, $ys_302_say ): bool {
	$bad = [ "/\t/evil.example/p.gif", '/"/evil.example/p.gif', "/\x01/evil.example", "/\n/evil.example/p.gif", "/\r/evil.example", '/\\evil.example/p.gif', '/ /evil.example', ' /wp-content/uploads/logo.png', '/wp-content/uploads/logo.png ', "https://shop.example.test/a'b.png", '/<x>/p.gif', "/\x7f/evil.example", '/wp-content/%0a/logo.png', 'wp-content/uploads/logo.png' ];
	foreach ( $bad as $url ) {
		if ( null === $ys_302_val( 'whitelabel', 'logo_url', $url ) ) {
			$ys_302_say( '沒擋：' . wp_json_encode( $url ) );
			return false;
		}
	}
	foreach ( [ '', '/wp-content/uploads/logo.png', 'https://shop.example.test/wp-content/uploads/2026/11/logo.png?ver=2' ] as $url ) {
		$e = $ys_302_val( 'whitelabel', 'logo_url', $url );
		if ( null !== $e ) {
			$ys_302_say( '不該擋：' . wp_json_encode( $url ) . '：' . $e->get_error_message() );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[I12] 頁尾文字：控制字元一律拒絕（<i\x01mg、u\x01rl( 經 kses 會變回 <img、url(）；kses 之後的結果再核一次外部資源規則；換行與 tab 照收', static function () use ( $ys_302_val, $ys_302_say ): bool {
	foreach ( [ "<i\x01mg src=\"https://evil.example/p.gif\">", "<span style=\"background-image:u\x01rl(https://evil.example/p)\">x</span>", "本店\x7f", "本店\x00", "<a href=\"https://shop.example.test/\">本店</a>\x1b[2J" ] as $text ) {
		if ( null === $ys_302_val( 'whitelabel', 'footer_text', $text ) ) {
			$ys_302_say( '沒擋：' . wp_json_encode( $text ) );
			return false;
		}
	}
	$e = $ys_302_val( 'whitelabel', 'footer_text', "第一行\n第二行\t<a href=\"https://shop.example.test/\">本店</a>\r\n" );
	if ( null !== $e ) {
		$ys_302_say( '不該擋：' . $e->get_error_message() );
		return false;
	}
	return true;
} );
$ys_302_try( '[I13] 連結去向：反斜線當斜線（\\\\外站、/\\外站、\\/外站、&#92;&#92;外站、https://外站\\@本站）、多個斜線、百分比編碼的主機都認得外站；帶帳號另外標示；https:外站 回看不懂', static function () use ( $ys_302_say ): bool {
	$cases = [
		'\\\\evil.example'                            => 'evil.example',
		'/\\evil.example'                             => 'evil.example',
		'\\/evil.example'                             => 'evil.example',
		'&#92;&#92;evil.example'                      => 'evil.example',
		'&#x5c;/evil.example/p'                       => 'evil.example',
		'https://evil.example\\@shop.example.test/'   => 'evil.example',
		'HTTPS:\\\\evil.example'                      => 'evil.example',
		'///evil.example'                             => 'evil.example',
		'https:///evil.example/x'                     => 'evil.example',
		'//evil%2Eexample/x'                          => 'evil.example',
		'https://evil.example@shop.example.test/'     => '（含帳號的網址，實際主機可能不同）shop.example.test',
		'//u:p@evil.example/'                         => '（含帳號的網址，實際主機可能不同）evil.example',
		'https:evil.example'                          => '（看不懂的網址）',
		'https://'                                    => '（看不懂的網址）',
		'/about\\x'                                   => '本站（相對網址）',
		'?q=\\\\evil.example'                         => '本站（相對網址）',
	];
	foreach ( $cases as $href => $want ) {
		$got = YSCartTabTools::link_targets( '<a href="' . $href . '">x</a>' );
		if ( [ $want ] !== $got ) {
			$ys_302_say( "{$href} → " . implode( '、', $got ) . "（要 {$want}）" );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[I14] 會自動載入的去向：img src、video poster、srcset、style 的 url() 另列一行（warning），不和連結混在一起', static function () use ( $ys_302_say ): bool {
	$html = '<p><img src="https://img.example.net/a.png"><video poster="//poster.example.org/p.jpg"></video>'
		. '<img srcset="https://s1.example.com/a.png 1x, /local.png 2x" src="&#92;&#92;s2.example.com/b.png">'
		. '<span style="background:url(&quot;https://css.example.io/p.gif&quot;)">x</span>'
		. "<span style='background-image: url( \"https://css2.example.io/q.png\" )'>y</span><a href=\"https://link.example.net/\">z</a></p>";
	$got  = YSCartTabTools::autoload_targets( $html );
	$want = [ 'img.example.net', 'poster.example.org', 's2.example.com', 's1.example.com', '本站（相對網址）', 'css.example.io', 'css2.example.io' ];
	if ( [] !== array_diff( $want, $got ) || count( $got ) !== count( $want ) ) {
		$ys_302_say( '自動載入：' . implode( '、', $got ) );
		return false;
	}
	$rows = YSCartTabTools::source_rows( '頁籤', $html );
	$auto = array_values( array_filter( $rows, static fn( $r ) => false !== mb_strpos( $r['label'], '會自動載入' ) ) );
	$link = array_values( array_filter( $rows, static fn( $r ) => false !== mb_strpos( $r['label'], '連結與表單指向' ) ) );
	return 3 === count( $rows ) && 1 === count( $auto ) && 'warning' === $auto[0]['tone'] && false !== strpos( $auto[0]['value'], 'css2.example.io' )
		&& 1 === count( $link ) && [ 'link.example.net' ] === YSCartTabTools::link_targets( $html )
		&& [] === YSCartTabTools::autoload_targets( '<p><a href="https://x.example.net/">只有連結</a></p>' );
} );
$ys_302_try( '[I15] 一次新增或改內容的頁籤最多 ' . YSCartTabTools::MAX_CONTENT_CHANGES . ' 個（超過就拒絕、請分批）；預覽的 HTML 原文與去向排最前面', static function () use ( $ys_302_say ): bool {
	$tab     = static fn( string $key, string $content ): array => [ 'key' => $key, 'type' => 'tab', 'content' => $content ];
	$current = [ [ 'key' => 'd', 'type' => 'description', 'content' => '' ], $tab( 'g1', '<p>舊</p>' ), $tab( 'g2', '<p>不變</p>' ) ];
	$rows    = [ $current[0], $tab( 'g1', '<p>新</p>' ), $tab( 'g2', '<p>不變</p>' ), $tab( 'n1', '<p>a</p>' ), $tab( 'n2', '' ) ];
	if ( 3 !== YSCartTabTools::global_content_changes( $current, $rows ) ) {
		$ys_302_say( '算出 ' . YSCartTabTools::global_content_changes( $current, $rows ) . ' 個' );
		return false;
	}
	$max = YSCartTabTools::MAX_CONTENT_CHANGES;
	$e   = YSCartTabTools::content_changes_error( $max + 1 );
	if ( null !== YSCartTabTools::content_changes_error( $max ) || null === $e || 'ys_mcp_invalid_input' !== $e->get_error_code() || false === mb_strpos( $e->get_error_message(), '分批' ) ) {
		return false;
	}
	// 頁籤預覽最多的列數：每個改內容的頁籤 3 列（原文、連結、自動載入），全部排在前面也要在核准畫面的列數上限之內。
	if ( 3 * $max > \YangSheep\MCP\Approvals\YSApprovalPreview::MAX_ROWS - 10 ) {
		return false;
	}
	$src    = YSCartTabTools::source_rows( '新增「x」', '<a href="https://evil.example/">x</a>' );
	$merged = YSCartTabTools::preview_rows( $src, [ [ 'label' => '順序', 'value' => 'a → b', 'tone' => 'warning' ] ] );
	return 3 === count( $merged ) && false !== mb_strpos( $merged[0]['label'], 'HTML 原文' ) && false !== mb_strpos( $merged[1]['label'], '連結與表單指向' ) && '順序' === $merged[2]['label'];
} );
$ys_302_try( '[I16] REST 通道封鎖 YS CART 報表匯出（/admin/reports/export.csv）', static function (): bool {
	return '' !== YSRestRoutes::hard_blocked( '/ys-ecommerce-headless/v1/admin/reports/export.csv' )
		&& '' !== YSRestRoutes::hard_blocked( '/ys-ecommerce-headless/v1/admin/Reports/Export.csv' )
		&& '' === YSRestRoutes::hard_blocked( '/ys-ecommerce-headless/v1/admin/orders' );
} );

// ═══════════════ J. 核准頁逐字顯示；一般內容顯示不變；長內容收成三行加「展開」 ═══════════════

$ys_302_try( '[J1] 逐字顯示：預覽各欄（摘要、標籤、值、警示、錯誤、附註）與完整參數裡的 &#92;、&amp;、&lt; 這類實體照原文顯示（重複編碼），不會被瀏覽器解成字元', static function () use ( $ys_302_say ): bool {
	$cases = [
		'&#92;&#92;evil.example' => '&amp;#92;&amp;#92;evil.example',
		'&#x5c;/evil.example'    => '&amp;#x5c;/evil.example',
		'&#092;'                 => '&amp;#092;',
		'&amp;'                  => '&amp;amp;',
		'&lt;script&gt;'         => '&amp;lt;script&amp;gt;',
		'&nbsp;&quot;'           => '&amp;nbsp;&amp;quot;',
	];
	foreach ( $cases as $raw => $want ) {
		$got = YSApprovalPreview::esc_literal( (string) $raw );
		if ( $want !== $got ) {
			$ys_302_say( "{$raw} → {$got}（要 {$want}）" );
			return false;
		}
	}
	$raw     = '<a href="&#92;&#92;evil.example">&amp;</a>';
	$want    = '&lt;a href=&quot;&amp;#92;&amp;#92;evil.example&quot;&gt;&amp;amp;&lt;/a&gt;';
	$preview = YSApprovalPreview::decode(
		wp_json_encode(
			[
				'summary'  => $raw,
				'rows'     => [ [ 'label' => $raw, 'value' => $raw, 'tone' => 'normal' ], [ 'label' => '去向', 'value' => $raw, 'tone' => 'danger' ] ],
				'warnings' => [ $raw ],
				'error'    => $raw,
				'notes'    => [ $raw ],
			]
		)
	);
	$html    = YSApprovalPreview::render_html( $preview );
	if ( 7 !== substr_count( $html, $want ) || false !== strpos( $html, '&#92;' ) || false !== strpos( $html, '&#092;' ) ) {
		$ys_302_say( '預覽：' . substr_count( $html, $want ) . ' 處逐字（要 7 處：摘要、標籤、兩個值、警示、錯誤、附註）' );
		return false;
	}
	$detail = YSAdminMenu::approval_detail_html( [ 'input_preview' => '{"content":"&#92;&#92;evil.example &amp; &lt;b&gt;"}', 'human_preview' => null ] );
	if ( false === strpos( $detail, '<pre class="ys-mcp-pre">{&quot;content&quot;:&quot;&amp;#92;&amp;#92;evil.example &amp;amp; &amp;lt;b&amp;gt;&quot;}</pre>' ) ) {
		$ys_302_say( '完整參數沒有逐字顯示' );
		return false;
	}
	return true;
} );
$ys_302_try( '[J2] 一般內容的顯示不受影響：沒有實體的文字（中文、英數、< > " \' &、換行、tab、網址查詢字串、emoji）跳脫結果和 esc_html() 一樣；預覽與完整參數看不到重複編碼', static function () use ( $ys_302_say ): bool {
	$fixed = [
		'原價 1,200 → 990'                   => '原價 1,200 → 990',
		'<b>"粗體" & \'單引號\'</b>'           => '&lt;b&gt;&quot;粗體&quot; &amp; &#039;單引號&#039;&lt;/b&gt;',
		"第一行\n第二行\t縮排"                 => "第一行\n第二行\t縮排",
		'https://shop.example.test/?a=1&b=2' => 'https://shop.example.test/?a=1&amp;b=2',
		'50% off ✨ a&b'                      => '50% off ✨ a&amp;b',
		''                                   => '',
	];
	foreach ( $fixed as $raw => $want ) {
		$raw = (string) $raw;
		if ( $want !== YSApprovalPreview::esc_literal( $raw ) || $want !== esc_html( $raw ) ) {
			$ys_302_say( wp_json_encode( $raw ) . ' → ' . YSApprovalPreview::esc_literal( $raw ) . '（esc_html：' . esc_html( $raw ) . '；要 ' . $want . '）' );
			return false;
		}
	}
	$texts = [
		'summary' => '改 2 件商品的價格',
		'label'   => '「T 恤」原價',
		'value'   => '1,200 → 990',
		'label2'  => '寄信對象',
		'value2'  => '顧客 <a@b.test> & "管理員"',
		'warning' => '會寄信給\'顧客\'',
		'note'    => '有 1 個寫入被擋下',
	];
	$html  = YSApprovalPreview::render_html(
		YSApprovalPreview::decode(
			wp_json_encode(
				[
					'summary'  => $texts['summary'],
					'rows'     => [ [ 'label' => $texts['label'], 'value' => $texts['value'], 'tone' => 'normal' ], [ 'label' => $texts['label2'], 'value' => $texts['value2'], 'tone' => 'warning' ] ],
					'warnings' => [ $texts['warning'] ],
					'notes'    => [ $texts['note'] ],
				]
			)
		)
	);
	foreach ( $texts as $key => $text ) {
		if ( false === strpos( $html, '>' . esc_html( $text ) . '<' ) ) {
			$ys_302_say( "預覽的 {$key} 和 esc_html() 不同" );
			return false;
		}
	}
	$json   = '{"price":"1,200 → 990","note":"a & b <c> \'d\'"}';
	$detail = YSAdminMenu::approval_detail_html( [ 'input_preview' => $json, 'human_preview' => null ] );
	if ( false === strpos( $detail, '<pre class="ys-mcp-pre">' . esc_html( $json ) . '</pre>' ) ) {
		$ys_302_say( '完整參數和 esc_html() 不同' );
		return false;
	}
	foreach ( [ '&amp;amp;', '&amp;lt;', '&amp;gt;', '&amp;quot;', '&amp;#0' ] as $double ) {
		if ( false !== strpos( $html . $detail, $double ) ) {
			$ys_302_say( "出現重複編碼 {$double}" );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[J3] 長內容收合：一般列的值包成可收合的框（data-ys-mcp-clamp＋預設隱藏的「展開」按鈕，按鈕用中央樣式的 class）；警示、黃色／紅色列、錯誤不收合；列表摘要用同一個框', static function () use ( $ys_302_say ): bool {
	$html     = YSApprovalPreview::render_html(
		YSApprovalPreview::decode(
			wp_json_encode(
				[
					'summary'  => '摘要',
					'rows'     => [ [ 'label' => 'n', 'value' => 'N&#92;', 'tone' => 'normal' ], [ 'label' => 'w', 'value' => 'W', 'tone' => 'warning' ], [ 'label' => 'd', 'value' => 'D', 'tone' => 'danger' ] ],
					'warnings' => [ 'X' ],
					'error'    => 'E',
				]
			)
		)
	);
	$box      = YSApprovalPreview::clampable( 'N&#92;', 'ys-mcp-pre-wrap' );
	$want_box = '<div class="ys-mcp-pre-wrap" data-ys-mcp-clamp>N&amp;#92;</div><button type="button" class="ysca-btn ysca-btn--sm ysca-btn--outline" data-ys-mcp-clamp-toggle aria-expanded="false" hidden>展開</button>';
	if ( $want_box !== $box ) {
		$ys_302_say( '收合框：' . $box );
		return false;
	}
	if ( 1 !== substr_count( $html, 'data-ys-mcp-clamp>' ) || 1 !== substr_count( $html, 'data-ys-mcp-clamp-toggle' ) || false === strpos( $html, $want_box ) ) {
		$ys_302_say( '一般列沒有收合框，或收合框不只一個' );
		return false;
	}
	if ( false === strpos( $html, '<span class="ys-mcp-pre-wrap">W</span>' ) || false === strpos( $html, '<span class="ys-mcp-pre-wrap">D</span>' ) || false === strpos( $html, '<li>X</li>' ) ) {
		$ys_302_say( '黃色／紅色列或警示被收合了' );
		return false;
	}
	$summary = YSApprovalPreview::clampable( '列表摘要 <b>', 'ys-mcp-approval-summary' );
	return 0 === strpos( $summary, '<div class="ys-mcp-approval-summary" data-ys-mcp-clamp>列表摘要 &lt;b&gt;</div><button type="button" ' );
} );
$ys_302_try( '[J4] 收合只用中央樣式：ysca-line-clamp-3 在內附的中央樣式有定義、本外掛的 CSS 沒有加收合規則；JS 先量過真的超過三行才收（量不到就照樣全部顯示），核准單內容讀進來後也會跑', static function () use ( $ys_302_say ): bool {
	$dir    = YS_MCP_PLUGIN_DIR;
	$base   = (string) file_get_contents( $dir . 'assets/ys-admin-ui/ysca-admin-base.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$own    = (string) file_get_contents( $dir . 'assets/css/ys-mcp-admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$script = (string) file_get_contents( $dir . 'assets/js/ys-mcp-admin.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$checks = [
		'中央樣式有 .ysca-line-clamp-3'        => 1 === preg_match( '/^\.ysca-line-clamp-3\s*\{[^}]*-webkit-line-clamp:\s*3;/m', $base ),
		'本外掛既有的 [hidden] 生效規則還在'   => false !== strpos( $own, '.ys-mcp-page [hidden]' ),
		'本外掛 CSS 沒有加收合規則'            => false === strpos( $own, 'line-clamp' ) && false === strpos( $own, 'ys-mcp-clamp' ),
		'JS 用中央 class、先量高度'            => false !== strpos( $script, "'ysca-line-clamp-3'" ) && false !== strpos( $script, 'scrollHeight' ),
		'JS 在頁面載入與核准單內容讀進來後都跑' => false !== strpos( $script, 'clampLong( document )' ) && false !== strpos( $script, 'clampLong( target )' ),
	];
	foreach ( $checks as $what => $pass ) {
		if ( ! $pass ) {
			$ys_302_say( "不符：{$what}" );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[J5] 稽核紀錄頁逐字顯示：工具名稱、說明、參數裡的 &#92; 照原文顯示（重複編碼）；一般內容和 esc_html() 一樣（實際載入 templates/admin/audit.php 的輸出）', static function () use ( $ys_302_say ): bool {
	$row    = static fn( array $over ): array => $over + [
		'user_id'       => 0,
		'created_at'    => '2026-11-28 12:00:00',
		'ip'            => '127.0.0.1',
		'duration_ms'   => 0,
		'agent_id'      => 0,
		'ability'       => '',
		'result'        => YSAuditRepository::RESULT_DENIED,
		'error_code'    => '',
		'approval_id'   => 0,
		'message'       => '',
		'input_summary' => '',
	];
	$entity = $row(
		[
			'ability'       => 'ysmcp302/x&#92;y',
			'error_code'    => 'unknown_tool',
			'message'       => '工具不存在 &#92;&#92;evil.example',
			'input_summary' => '{"content":"&#92;&#92;evil.example &amp; <b>"}',
		]
	);
	$normal = $row(
		[
			'ability'       => 'ysmcp302/post-update',
			'result'        => YSAuditRepository::RESULT_SUCCESS,
			'message'       => '已清快取：首頁、<商品> & "分類"',
			'input_summary' => '{"price":"1,200 → 990","note":"a & b \'c\'"}',
		]
	);
	$ys_mcp = [
		'ctx'      => '',
		'filters'  => [ 'agent_id' => 0, 'result' => '', 'ability' => '', 'from' => '', 'to' => '' ],
		'agents'   => [],
		'result'   => [ 'rows' => [ $entity, $normal ], 'total' => 2 ],
		'page'     => 1,
		'per_page' => 50,
	];
	ob_start();
	include YS_MCP_PLUGIN_DIR . 'templates/admin/audit.php';
	$html = (string) ob_get_clean();
	$want = [
		'工具名稱逐字' => '<code class="ys-mcp-toolname">ysmcp302__x&amp;#92;y</code>',
		'說明逐字'     => '<td class="ys-mcp-audit__msg">工具不存在 &amp;#92;&amp;#92;evil.example</td>',
		'參數逐字'     => '<pre class="ys-mcp-pre">{&quot;content&quot;:&quot;&amp;#92;&amp;#92;evil.example &amp;amp; &lt;b&gt;&quot;}</pre>',
		'一般工具名稱' => '<code class="ys-mcp-toolname">' . esc_html( 'ysmcp302__post-update' ) . '</code>',
		'一般說明'     => '<td class="ys-mcp-audit__msg">' . esc_html( $normal['message'] ) . '</td>',
		'一般參數'     => '<pre class="ys-mcp-pre">' . esc_html( $normal['input_summary'] ) . '</pre>',
	];
	foreach ( $want as $what => $needle ) {
		if ( false === strpos( $html, $needle ) ) {
			$ys_302_say( "不符：{$what}" );
			return false;
		}
	}
	if ( false !== strpos( $html, '&#92;' ) || false !== strpos( $html, '&#092;' ) ) {
		$ys_302_say( '輸出裡還有會被瀏覽器解碼的 &#92;' );
		return false;
	}
	return true;
} );
$ys_302_try( '[J6] 誘餌網域（負例）：去向列開頭寫「共 N 個網域」；超過 20 個改紅色、只列前 20 個並註明其餘見完整參數；名稱很長的誘餌也擠不掉後面的外站', static function () use ( $ys_302_say ): bool {
	$max   = YSCartTabTools::TARGET_LIST_MAX;
	if ( 20 !== $max ) {
		$ys_302_say( 'TARGET_LIST_MAX 不是 20' );
		return false;
	}
	$find  = static function ( array $rows, string $needle ): ?array {
		foreach ( $rows as $row ) {
			if ( false !== mb_strpos( $row['label'], $needle ) ) {
				return $row;
			}
		}
		return null;
	};
	$links = static function ( array $hosts ): string {
		$html = '<p>';
		foreach ( $hosts as $host ) {
			$html .= '<a href="https://' . $host . '/">x</a> ';
		}
		return $html . '</p>';
	};
	// 1. 25 個誘餌網域＋最後一個真正的外站：共 26 個、紅色、只列前 20 個，真正的外站不在畫面上但有註明、列表會標「要注意」。
	$decoys = [];
	for ( $i = 1; $i <= 25; $i++ ) {
		$decoys[] = 'decoy' . $i . '.example.net';
	}
	$link = $find( YSCartTabTools::source_rows( '頁籤', $links( array_merge( $decoys, [ 'real-evil.example' ] ) ) ), '連結與表單指向' );
	if ( null === $link || 'danger' !== $link['tone'] || 0 !== mb_strpos( $link['value'], '共 26 個網域，只列前 ' . $max . ' 個，其餘見完整參數：decoy1.example.net、' )
		|| false === mb_strpos( $link['value'], 'decoy20.example.net' ) || false !== mb_strpos( $link['value'], 'decoy21.example.net' ) || false !== mb_strpos( $link['value'], 'real-evil.example' ) ) {
		$ys_302_say( '26 個網域：' . wp_json_encode( $link ) );
		return false;
	}
	$preview = YSApprovalPreview::normalize( [ 'summary' => 's', 'rows' => [ $link ] ] );
	if ( ! YSApprovalPreview::is_alert( (array) $preview ) || false !== strpos( YSApprovalPreview::render_html( $preview ), 'data-ys-mcp-clamp>' ) ) {
		$ys_302_say( '紅色的去向列沒有讓列表標「要注意」，或被收合了' );
		return false;
	}
	// 2. 剛好 20 個：照舊黃色、全部列出、沒有「其餘」。
	$twenty = $find( YSCartTabTools::source_rows( '頁籤', $links( array_slice( $decoys, 0, $max ) ) ), '連結與表單指向' );
	if ( null === $twenty || 'warning' !== $twenty['tone'] || 0 !== mb_strpos( $twenty['value'], '共 ' . $max . ' 個網域：decoy1.example.net、' ) || false === mb_strpos( $twenty['value'], 'decoy20.example.net' ) || false !== mb_strpos( $twenty['value'], '其餘' ) ) {
		$ys_302_say( '20 個網域：' . wp_json_encode( $twenty ) );
		return false;
	}
	// 3. 3 個超長的誘餌主機名稱＋真正的外站：個數沒超過，但長名稱只留頭尾、改紅色，真正的外站還在畫面上，整列不會超過核准頁每列的上限。
	$long = [];
	foreach ( [ 'a', 'b', 'c' ] as $c ) {
		$long[] = str_repeat( $c, 3000 ) . '.decoy.example.net';
	}
	$row = $find( YSCartTabTools::source_rows( '頁籤', $links( array_merge( $long, [ 'real-evil.example' ] ) ) ), '連結與表單指向' );
	if ( null === $row || 'danger' !== $row['tone'] || 0 !== mb_strpos( $row['value'], '共 4 個網域' ) || false === mb_strpos( $row['value'], '、real-evil.example' )
		|| mb_strlen( $row['value'] ) >= YSApprovalPreview::MAX_VALUE || 3 !== substr_count( $row['value'], '.decoy.example.net' ) || 3 !== substr_count( $row['value'], '…' ) ) {
		$ys_302_say( '長名稱：' . mb_substr( wp_json_encode( $row ), 0, 300 ) . '（' . mb_strlen( (string) ( $row['value'] ?? '' ) ) . ' 字）' );
		return false;
	}
	// 4. 會自動載入也一樣：22 個圖片網域。
	$imgs = '<p>';
	for ( $i = 1; $i <= 22; $i++ ) {
		$imgs .= '<img src="https://img' . $i . '.example.net/p.gif" alt="">';
	}
	$auto = $find( YSCartTabTools::source_rows( '頁籤', $imgs . '</p>' ), '會自動載入' );
	if ( null === $auto || 'danger' !== $auto['tone'] || 0 !== mb_strpos( $auto['value'], '共 22 個網域' ) || false === mb_strpos( $auto['value'], '只列前 ' . $max . ' 個，其餘見完整參數：img1.example.net、' ) || false !== mb_strpos( $auto['value'], 'img21.example.net' ) ) {
		$ys_302_say( '自動載入 22 個：' . wp_json_encode( $auto ) );
		return false;
	}
	// 5. 一般情況：1 個網域、黃色。
	$one = $find( YSCartTabTools::source_rows( '頁籤', '<p><a href="https://x.example.net/">x</a></p>' ), '連結與表單指向' );
	return null !== $one && '共 1 個網域：x.example.net' === $one['value'] && 'warning' === $one['tone'];
} );

// ═══════════════ K（合併主線 0.3.0-beta.12）. 新寫入工具接主線的不安全 HTML 檢查（YSHtmlGuard） ═══════════════
// 全站頁籤、單件商品頁籤、自訂物流的內容與文字欄位：新的或改動的不安全 HTML／危險網址拒收（ys_mcp_unsafe_html，錯誤帶 details），
// 舊內容本來就有的只警告（有舊值就傳舊值）；標題、物流名稱與說明是純文字（text_paths，不看危險網址，HTML 與事件屬性照查）。

$ys_302_details = static function ( $r ): array {
	$data = is_wp_error( $r ) ? $r->get_error_data() : null;
	return is_array( $data ) && is_array( $data['details'] ?? null ) ? $data['details'] : [];
};
$ys_302_warned  = static function ( $plan, string $needle ): bool {
	foreach ( is_array( $plan ) ? (array) ( $plan['warnings'] ?? [] ) : [] as $w ) {
		if ( false !== mb_strpos( (string) $w, $needle ) ) {
			return true;
		}
	}
	return false;
};
$ys_302_tabs_all = [ [ 'key' => 'd' ], [ 'key' => 'p' ], [ 'key' => 'g3' ], [ 'key' => 'g4' ] ];

$ys_302_try( '[K1] 全站頁籤：新內容的危險網址（實體編碼的 javascript:、data:text/html）、script、事件屬性 → ys_mcp_unsafe_html，details 寫到第幾項', static function () use ( $ys_302_rows, $ys_302_tabs_all, $ys_302_code, $ys_302_details, $ys_302_say ): bool {
	$cases = [
		'<p><a href="jav&#x61;script:alert(1)">x</a></p>',
		'<p><a href="data:text/html;base64,PHNjcmlwdD4=">x</a></p>',
		'<script>x</script>',
		'<p onclick="x()">a</p>',
	];
	foreach ( $cases as $bad ) {
		$r = YSCartTabTools::plan_global( $ys_302_rows, array_merge( $ys_302_tabs_all, [ [ 'key' => 'new', 'title' => 'ysmcp302 k1', 'content' => $bad ] ] ), [] );
		$d = $ys_302_details( $r );
		if ( 'ys_mcp_unsafe_html' !== $ys_302_code( $r ) || [] === $d || false === mb_strpos( (string) ( $d[0]['field'] ?? '' ), 'tabs 第 5 項' ) ) {
			$ys_302_say( '內容 ' . $bad . ' → ' . $ys_302_code( $r ) . ' details=' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) );
			return false;
		}
	}
	return true;
} );
$ys_302_try( '[K2] 全站頁籤：現有內容本來就有的不安全 HTML 原樣送回只警告（WordPress 過濾照常）；多加一個、抄到新頁籤：拒絕', static function () use ( $ys_302_rows, $ys_302_tabs_all, $ys_302_code, $ys_302_warned, $ys_302_say ): bool {
	$rows                 = $ys_302_rows;
	$rows[2]['content']   = '<p onclick="a()">舊</p>';
	$keep                 = $ys_302_tabs_all;
	$keep[2]['content']   = '<p onclick="a()">舊</p><p>新增一段</p>';
	$plan                 = YSCartTabTools::plan_global( $rows, $keep, [] );
	if ( is_wp_error( $plan ) || ! $ys_302_warned( $plan, '既有內容含不安全 HTML' ) || false !== strpos( (string) $plan['rows'][2]['content'], 'onclick' ) ) {
		$ys_302_say( '原樣送回：' . ( is_wp_error( $plan ) ? $plan->get_error_code() . ' ' . $plan->get_error_message() : wp_json_encode( $plan['warnings'], JSON_UNESCAPED_UNICODE ) ) );
		return false;
	}
	$more               = $ys_302_tabs_all;
	$more[2]['content'] = '<p onclick="a()">舊</p><p onclick="b()">新</p>';
	$copy               = array_merge( $ys_302_tabs_all, [ [ 'key' => 'new', 'title' => 'ysmcp302 k2', 'content' => '<p onclick="a()">舊</p>' ] ] );
	return 'ys_mcp_unsafe_html' === $ys_302_code( YSCartTabTools::plan_global( $rows, $more, [] ) )
		&& 'ys_mcp_unsafe_html' === $ys_302_code( YSCartTabTools::plan_global( $rows, $copy, [] ) );
} );
$ys_302_try( '[K3] 頁籤標題是純文字（前台 esc_html 輸出）：「JavaScript: 入門」照收；標題含事件屬性 → ys_mcp_unsafe_html；現有標題本來就有的只警告', static function () use ( $ys_302_rows, $ys_302_tabs_all, $ys_302_code, $ys_302_warned, $ys_302_say ): bool {
	$ok = YSCartTabTools::plan_global( $ys_302_rows, array_merge( $ys_302_tabs_all, [ [ 'key' => 'new', 'title' => 'JavaScript: 入門與 javascript:void(0)', 'content' => '' ] ] ), [] );
	if ( is_wp_error( $ok ) || 'JavaScript: 入門與 javascript:void(0)' !== $ok['rows'][4]['title'] ) {
		$ys_302_say( '純文字標題：' . ( is_wp_error( $ok ) ? $ok->get_error_code() : wp_json_encode( $ok['rows'][4] ) ) );
		return false;
	}
	$bad = YSCartTabTools::plan_global( $ys_302_rows, array_merge( $ys_302_tabs_all, [ [ 'key' => 'new', 'title' => '<img src=x onerror=alert(1)>', 'content' => '' ] ] ), [] );
	if ( 'ys_mcp_unsafe_html' !== $ys_302_code( $bad ) ) {
		$ys_302_say( '標題含事件屬性：' . $ys_302_code( $bad ) );
		return false;
	}
	$rows              = $ys_302_rows;
	$rows[2]['title']  = 'x" onfocus="a()';
	$same              = $ys_302_tabs_all;
	$same[2]['title']  = 'x" onfocus="a()';
	$legacy            = YSCartTabTools::plan_global( $rows, $same, [] );
	$fresh             = YSCartTabTools::plan_global( $ys_302_rows, $same, [] );
	return ! is_wp_error( $legacy ) && $ys_302_warned( $legacy, '既有內容含不安全 HTML' ) && 'ys_mcp_unsafe_html' === $ys_302_code( $fresh );
} );
$ys_302_try( '[K4] YS CART 規則另外擋的 style 標籤：新的拒收（ys_mcp_yscart_html_rejected，帶 details）；現有內容本來就有的只警告', static function () use ( $ys_302_rows, $ys_302_tabs_all, $ys_302_code, $ys_302_details, $ys_302_warned, $ys_302_say ): bool {
	$r = YSCartTabTools::plan_global( $ys_302_rows, array_merge( $ys_302_tabs_all, [ [ 'key' => 'new', 'title' => 'ysmcp302 k4', 'content' => '<style>p{color:red}</style><p>x</p>' ] ] ), [] );
	$d = $ys_302_details( $r );
	if ( 'ys_mcp_yscart_html_rejected' !== $ys_302_code( $r ) || [] === $d || 'style_tag' !== ( $d[0]['rule'] ?? '' ) || false === mb_strpos( (string) ( $d[0]['field'] ?? '' ), 'tabs 第 5 項' ) ) {
		$ys_302_say( '新的 style：' . $ys_302_code( $r ) . ' ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) );
		return false;
	}
	$rows               = $ys_302_rows;
	$rows[2]['content'] = '<style>p{}</style><p>三天內出貨</p>';
	$keep               = $ys_302_tabs_all;
	$keep[2]['content'] = '<style>p{}</style><p>兩天內出貨</p>';
	$plan               = YSCartTabTools::plan_global( $rows, $keep, [] );
	return ! is_wp_error( $plan ) && $ys_302_warned( $plan, 'style_tag' );
} );
$ys_302_try( '[K5] 單件商品自訂頁籤（整組取代）：原樣送回、換位置、改文字只警告；複製一份不安全的頁籤（多一個）：拒絕', static function () use ( $ys_302_gids, $ys_302_code, $ys_302_warned, $ys_302_say ): bool {
	$state = [
		'custom'  => [
			[ 'title' => '尺寸', 'content' => '<p onclick="a()">S</p>', 'active' => 1, 'orphan' => false ],
			[ 'title' => '材質', 'content' => '<p>棉</p>', 'active' => 1, 'orphan' => false ],
		],
		'globals' => [],
		'desc'    => 1,
	];
	$unsafe = [ 'title' => '尺寸', 'content' => '<p onclick="a()">S</p>' ];
	$cotton = [ 'title' => '材質', 'content' => '<p>棉</p>' ];
	$cases  = [
		'原樣'   => [ $unsafe, $cotton ],
		'換位置' => [ $cotton, $unsafe ],
		'改文字' => [ [ 'title' => '尺寸', 'content' => '<p onclick="a()">S、M、L</p>' ], $cotton ],
	];
	foreach ( $cases as $label => $custom ) {
		$plan = YSCartTabTools::plan_product( $state, [ 'custom' => $custom ], $ys_302_gids );
		if ( is_wp_error( $plan ) || ! $ys_302_warned( $plan, '既有內容含不安全 HTML' ) ) {
			$ys_302_say( $label . '：' . ( is_wp_error( $plan ) ? $plan->get_error_code() . ' ' . $plan->get_error_message() : '沒有警告' ) );
			return false;
		}
	}
	$dup = YSCartTabTools::plan_product( $state, [ 'custom' => [ $unsafe, [ 'title' => '尺寸 2', 'content' => '<p onclick="a()">S</p>' ], $cotton ] ], $ys_302_gids );
	return 'ys_mcp_unsafe_html' === $ys_302_code( $dup );
} );
$ys_302_try( '[K6] 全域頁籤覆寫：這件商品原本的覆寫內容原樣送回只警告；新的覆寫（沒有舊覆寫）有不安全 HTML：拒絕', static function () use ( $ys_302_gids, $ys_302_code, $ys_302_warned, $ys_302_say ): bool {
	$state = [
		'custom'  => [],
		'globals' => [ 3 => [ 'mode' => 'override', 'active' => 1, 'title' => '舊覆寫', 'content' => '<p onclick="a()">x</p>' ] ],
		'desc'    => 1,
	];
	$keep = YSCartTabTools::plan_product( $state, [ 'globals' => [ '3' => [ 'mode' => 'override', 'content' => '<p onclick="a()">x</p><p>補一句</p>' ] ] ], $ys_302_gids );
	if ( is_wp_error( $keep ) || ! $ys_302_warned( $keep, '既有內容含不安全 HTML' ) ) {
		$ys_302_say( '舊覆寫：' . ( is_wp_error( $keep ) ? $keep->get_error_code() : '沒有警告' ) );
		return false;
	}
	return 'ys_mcp_unsafe_html' === $ys_302_code( YSCartTabTools::plan_product( $state, [ 'globals' => [ '4' => [ 'mode' => 'override', 'title' => 'G4', 'content' => '<p onclick="a()">x</p>' ] ] ], $ys_302_gids ) )
		&& 'ys_mcp_unsafe_html' === $ys_302_code( YSCartTabTools::plan_product( $state, [ 'globals' => [ '4' => [ 'mode' => 'override', 'title' => '<b onmouseover="a()">G4</b>' ] ] ], $ys_302_gids ) );
} );
$ys_302_try( '[K7] 自訂物流：名稱與說明是純文字（結帳頁 esc_html、前台 SDK escapeHtml）：javascript: 字樣照收；含 HTML 事件屬性、逃出引號 → ys_mcp_unsafe_html；現有說明本來就有的只警告', static function () use ( $ys_302_methods, $ys_302_code, $ys_302_details, $ys_302_warned, $ys_302_say ): bool {
	$keep = [ [ 'id' => 'custom_peisong' ], [ 'id' => 'custom_lengdong' ] ];
	$ok   = YSCartShippingTools::plan_custom( $ys_302_methods, array_merge( $keep, [ [ 'name' => 'javascript:void(0) 自取', 'base_cost' => 0 ] ] ), [], 0 );
	if ( is_wp_error( $ok ) || 'javascript:void(0) 自取' !== $ok['methods'][2]['name'] ) {
		$ys_302_say( '純文字名稱：' . ( is_wp_error( $ok ) ? $ok->get_error_code() : wp_json_encode( $ok['methods'][2], JSON_UNESCAPED_UNICODE ) ) );
		return false;
	}
	$bad = YSCartShippingTools::plan_custom( $ys_302_methods, array_merge( $keep, [ [ 'name' => '<img src=x onerror=alert(1)>自取', 'base_cost' => 0 ] ] ), [], 0 );
	$d   = $ys_302_details( $bad );
	if ( 'ys_mcp_unsafe_html' !== $ys_302_code( $bad ) || [] === $d || false === mb_strpos( (string) ( $d[0]['field'] ?? '' ), 'methods 第 3 筆' ) ) {
		$ys_302_say( '名稱含事件屬性：' . $ys_302_code( $bad ) . ' ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) );
		return false;
	}
	if ( 'ys_mcp_unsafe_html' !== $ys_302_code( YSCartShippingTools::plan_custom( $ys_302_methods, [ [ 'id' => 'custom_peisong', 'description' => 'x" onmouseover="alert(1)' ], [ 'id' => 'custom_lengdong' ] ], [], 0 ) ) ) {
		$ys_302_say( '說明逃出引號沒擋' );
		return false;
	}
	$current                   = $ys_302_methods;
	$current[1]['description'] = 'y" onfocus="a()';
	$plan                      = YSCartShippingTools::plan_custom( $current, [ [ 'id' => 'custom_peisong' ], [ 'id' => 'custom_lengdong', 'description' => 'y" onfocus="a()', 'base_cost' => 160 ] ], [], 0 );
	return ! is_wp_error( $plan ) && $ys_302_warned( $plan, '既有內容含不安全 HTML' ) && '160' === $plan['methods'][1]['base_cost'];
} );
$ys_302_try( '[K8] 白牌設定走主線 check_input（設定頁第 1 層一律看危險網址、不拿 expected 當舊值）：頁尾文字的實體編碼 javascript:、Logo 的 javascript: → ys_mcp_unsafe_html（合併前就成立，確認沒被候選蓋掉）', static function () use ( $ys_302_code, $ys_302_say ): bool {
	$r1 = YSCartSettingsTools::validate_update( [ 'section' => 'whitelabel', 'changes' => [ 'footer_text' => '<a href="jav&#x61;script:alert(1)">x</a>' ], 'expected' => [ 'footer_text' => '' ] ] );
	if ( 'ys_mcp_invalid_input' === $ys_302_code( $r1 ) && false !== mb_strpos( $r1->get_error_message(), '沒有「whitelabel」' ) ) {
		$ys_302_say( '這個站沒有白牌設定區塊，略過（算 PASS）' );
		return true;
	}
	$r2 = YSCartSettingsTools::validate_update( [ 'section' => 'whitelabel', 'changes' => [ 'logo_url' => 'javascript:alert(1)' ], 'expected' => [ 'logo_url' => '' ] ] );
	if ( 'ys_mcp_unsafe_html' !== $ys_302_code( $r1 ) || 'ys_mcp_unsafe_html' !== $ys_302_code( $r2 ) ) {
		$ys_302_say( 'footer_text → ' . $ys_302_code( $r1 ) . '；logo_url → ' . $ys_302_code( $r2 ) );
		return false;
	}
	return true;
} );
$ys_302_try( '[K9] 註冊後的工具：全站頁籤、自訂物流有 ys_always_approval（核准不能改自動）；三支寫入工具都有 ys_validate、ys_preview', static function () use ( $ys_302_say ): bool {
	if ( ! function_exists( 'wp_get_ability' ) ) {
		$ys_302_say( '沒有 Abilities API，略過（算 PASS）' );
		return true;
	}
	$want = [
		'ys-mcp/yscart-global-tabs-update'     => true,
		'ys-mcp/yscart-custom-shipping-update' => true,
		'ys-mcp/yscart-product-tabs-update'    => false,
	];
	foreach ( $want as $name => $always ) {
		$ability = wp_get_ability( $name );
		if ( null === $ability ) {
			$ys_302_say( $name . ' 沒有註冊（這個站沒有對應功能時正常；H1 核過），略過' );
			continue;
		}
		if ( ! is_callable( $ability->get_meta_item( 'ys_validate', null ) ) || ! is_callable( $ability->get_meta_item( 'ys_preview', null ) ) ) {
			$ys_302_say( $name . ' 少了 ys_validate 或 ys_preview' );
			return false;
		}
		if ( $always && ( ! YSAbilityPolicy::is_always_approval( $ability ) || true !== $ability->get_meta_item( 'ys_always_approval', false ) ) ) {
			$ys_302_say( $name . ' 沒有永遠要核准' );
			return false;
		}
	}
	return true;
} );

echo "\n結果：PASS {$ys_302_pass}　FAIL {$ys_302_fail}\n";
if ( $ys_302_fail > 0 ) {
	exit( 1 );
}
