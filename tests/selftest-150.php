<?php
/**
 * YS MCP 1.5.0 自我測試：YS CART 後台每一個設定頁都能讀、能改。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-150.php --user=<管理員>
 * 涵蓋：
 * A 區塊總表：每個區塊的定義完整；仍然不能改的欄位與原因；沒審過的分頁；動作類欄位。
 * B 後台表單：標籤不含下拉選項的字、看不見的標題當小節、一個選項一格的清單用外面那一格的標題、編輯器內容照印出來的樣子讀（含 &lt;、&nbsp;）、別張表單的樣板不算、鎖住的選項。
 * C 欄位說明：每一列的名稱、用下拉選到的當名稱、金鑰與帳號只說填了沒有、還沒填的、可以新增與刪掉的列。
 * D 值的限制：數字範圍與間隔、長度、信箱、網址、日期、時間、色碼、格式、選項、鎖住的選項、必填。
 * E 計畫：沒讀過、欄位不存在、少給現值、沒有改變、換順序、第幾筆配第幾筆、新增與刪掉一列、只在某個選擇才存的列、金鑰不收。
 * F 核准單：寫名稱與選項、換順序只寫搬動的、長文字只寫不同的地方、新的一列、新的一筆、檔名、說明。
 * G 會怎樣：只寫看不出來的後果；供應商自己的開關關著時存檔會整個關掉。
 * H 填表與讀回：現值不同不送、核准時的那一列換了不送、存成別的值、清單連順序比、新的一列與換了位置的列用內容找、刪掉的列數得出來。
 * I 由網頁程式存檔的頁：限制規則、AI 設置、聊天按鈕、進階搜尋、分潤主等級。
 * J 開關：供應商總開關、通知信；信件變數。
 * K 提示文字：欄位旁邊的錯誤原因、好幾句一起帶回、常駐通知。
 * L 登入紀錄：同一個帳號的好幾個請求同時改，不會互相蓋掉。
 * M 這個網站真的後台頁（有 YS CART 才跑）：每個區塊都讀得到、沒有回金鑰；代號不存在的不會回一張空白表單；列印設定改一次再改回來；限制規則、階梯折扣各走一次核准，前面的規則被刪掉就不送。
 * V 版本、CHANGELOG、guides。
 * 只改 YS MCP 自己的快取表；M 會把列印設定的一個欄位改掉再改回來，並建三條停用的限制規則、一個停用的折扣活動、AI 代理，做完刪掉。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSAssistantAccount;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Core\YSOptionTools;
use YangSheep\MCP\Tools\Modules\YSModuleOptionPatch;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartAdmin;
use YangSheep\MCP\Tools\YSCart\YSCartAdminSession;
use YangSheep\MCP\Tools\YSCart\YSCartAiForm;
use YangSheep\MCP\Tools\YSCart\YSCartAppForms;
use YangSheep\MCP\Tools\YSCart\YSCartChatForm;
use YangSheep\MCP\Tools\YSCart\YSCartEmailTools;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartFieldLimits;
use YangSheep\MCP\Tools\YSCart\YSCartForm;
use YangSheep\MCP\Tools\YSCart\YSCartModules;
use YangSheep\MCP\Tools\YSCart\YSCartFormMemo;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;
use YangSheep\MCP\Tools\YSCart\YSCartMaskedInput;
use YangSheep\MCP\Tools\YSCart\YSCartRecordTools;
use YangSheep\MCP\Tools\YSCart\YSCartRowMarks;
use YangSheep\MCP\Tools\YSCart\YSCartRuleForm;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsCard;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsFields;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsForm;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsGuard;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsImpact;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsLocator;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsMap;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsPlan;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsTools;
use YangSheep\MCP\Tools\YSCart\YSCartToggles;

$t_fail  = 0;
$t_pass  = 0;
$t_skip  = 0;
$t_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t_fail, &$t_pass ): void {
	if ( $ok ) {
		++$t_pass;
		echo "PASS  {$label}\n";
	} else {
		++$t_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$t_try = static function ( string $label, callable $fn ) use ( $t_check ): void {
	try {
		$r = $fn();
		$t_check( $label, true === $r, is_string( $r ) ? $r : (string) wp_json_encode( $r, 320 ) );
	} catch ( \Throwable $e ) {
		$t_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$t_skipped = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$t_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$t_dump = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : $t_json( $r );
$t_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';
$t_says = static function ( $text, array $parts ): bool { // 每一段都要有。
	foreach ( $parts as $part ) {
		if ( false === mb_strpos( (string) $text, $part ) ) {
			return false;
		}
	}
	return true;
};
/** 逐項核對：[ 名稱 => 對不對 ]；有錯的回名稱清單。 */
$t_all = static function ( array $checks ) {
	$bad = array_keys( array_filter( $checks, static fn( $ok ): bool => true !== $ok ) );
	return [] === $bad ? true : '不對的：' . implode( '、', $bad );
};

$t_defs = ( new \ReflectionClassConstant( YSCartSettingsMap::class, 'SECTIONS' ) )->getValue();
/** 一個區塊（跟 YSCartSettingsLocator::find() 回的一樣，不看這個網站有沒有）。 */
$t_sec = static function ( string $key, string $item = '' ) use ( $t_defs ): array {
	$def = $t_defs[ $key ] ?? [
		'label' => '商店設定：' . substr( $key, 6 ),
		'group' => 'store',
		'page'  => YSCartSettingsMap::STORE_PAGE,
		'match' => [ 'id' => 'ys-ec-settings-form' ],
	];
	return [
		'key'    => $key,
		'label'  => $def['label'],
		'group'  => $def['group'],
		'page'   => $def['page'],
		'tab'    => (string) ( $def['tab'] ?? '' ),
		'tabs'   => false,
		'item'   => $item,
		'choose' => false,
		'path'   => 'admin.php?page=' . $def['page'],
		'match'  => YSCartSettingsLocator::fill( $def['match'], $item ),
	];
};
/** 把一段 HTML 當成那個區塊的後台頁。 */
$t_page = static function ( array $sec, string $body, string $more = '' ): array {
	$hidden = '';
	foreach ( (array) ( $sec['match']['values'] ?? [] ) as $name => $value ) {
		$hidden .= '<input type="hidden" name="' . $name . '" value="' . $value . '">';
	}
	$html = '<!DOCTYPE html><html><body><div id="ysca-admin"><form id="' . ( $sec['match']['id'] ?? 'f' ) . '" method="post" action="https://shop.example.test/wp-admin/admin.php?page=x">' . $hidden . $body . '</form>' . $more . '</div></body></html>';
	$form = YSCartForm::from_html( $html, 'https://shop.example.test/wp-admin/admin.php?page=x', $sec['match'] );
	return [
		'form' => $form,
		'html' => $html,
	] + YSCartSettingsForm::parts( $form, $sec['key'] );
};
/** 讀 → 記下來 → 拿出來。 */
$t_memo = static function ( array $sec, array $page ): array {
	YSCartFormMemo::remember( $sec, $page );
	return (array) YSCartFormMemo::recall( $sec );
};
/** 計畫；expected 沒給就照讀到的抄。 */
$t_plan = static function ( array $sec, array $page, array $changes, ?array $expected = null, array $remove = [] ) use ( $t_memo ) {
	$expected ??= array_map( static fn( array $m ) => $m['value'], array_intersect_key( $page['meta'], $changes ) );
	$memo       = $t_memo( $sec, $page );
	$plan       = YSCartSettingsPlan::make( $sec['key'], 'new' === $sec['item'], $changes, $expected, $remove, $memo, [ 'shop.example.test' ] );
	return is_wp_error( $plan ) ? $plan : [ 'section' => $sec ] + $plan + [ 'memo' => $memo ];
};
/** 核准單的一列。 */
$t_row = static fn( array $card, string $label ): string => (string) ( array_column( $card['rows'], 'value', 'label' )[ $label ] ?? '（沒有這一列）' );

// ═══════════════ A 區塊總表 ═══════════════

$t_try(
	'[A1] 每個區塊有名稱、類別、後台頁與表單；要帶哪一筆的都說得出代號是什麼、怎麼查',
	static function () use ( $t_defs ) {
		$groups = [ 'promotion', 'store', 'checkout', 'email', 'webhook', 'platform', 'payment', 'shipping', 'invoice', 'affiliate', 'addon' ];
		foreach ( $t_defs as $key => $def ) {
			if ( '' === ( $def['label'] ?? '' ) || ! in_array( $def['group'] ?? '', $groups, true ) || '' === ( $def['page'] ?? '' ) || ! is_array( $def['match'] ?? null ) ) {
				return "{$key} 的定義不完整";
			}
			if ( isset( $def['item'] ) && ( '' === ( $def['item']['label'] ?? '' ) || false === @preg_match( $def['item']['pattern'], '' ) || ( ! isset( $def['item']['list'] ) && ! isset( $def['item']['from'] ) && ! isset( $def['item']['hint'] ) ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return "{$key} 的 item 不完整";
			}
			if ( isset( $def['new'] ) && ( ! isset( $def['item'] ) || 1 !== preg_match( $def['item']['pattern'], 'new' ) ) ) {
				return "{$key} 可以新增一筆，但 item 不收 new";
			}
			if ( isset( $def['closes'] ) && ! isset( $def['enable'] ) ) {
				return "{$key} 有 closes 沒有 enable";
			}
		}
		return count( $t_defs ) >= 55 ? true : '區塊只有 ' . count( $t_defs ) . ' 個';
	}
);
$t_try(
	'[A2] 之前不開放的都可以改：測試或正式、開立方式、課稅別、管理員信箱、對帳、安全、日誌、供應商自己的開關、順序',
	static function () use ( $t_all ) {
		$open = [
			[ 'payuni', 'payuni_test_mode' ],
			[ 'shopline', 'shopline_enabled' ],
			[ 'ecpay', 'ys_ec_ecpay_logistics_b2c_home_test_mode' ],
			[ 'invoice_settings', 'mode' ],
			[ 'invoice_settings', 'active_provider' ],
			[ 'giveme', 'default_tax_type' ],
			[ 'giveme', 'ys_ec_giveme_enabled' ],
			[ 'store_general', 'admin_email' ],
			[ 'store_checkout', 'payment_reconcile_before_timeout' ],
			[ 'store_checkout', 'ys_ec_aftee_force_tw' ],
			[ 'store_security', 'ys_ec_trusted_proxies_admin' ],
			[ 'store_advanced', 'log_enabled' ],
			[ 'store_subscription', 'sub_renewal_days_before' ],
			[ 'store_temperature', 'ys_ec_cart_partition_capability' ],
			[ 'store_legal', 'ys_ec_account_deletion_mode' ],
			[ 'store_shop', 'ys_ec_feature_filter_security' ],
			[ 'payment_setup', 'gateway_order' ],
			[ 'shipping_enabled', 'shipping_order' ],
			[ 'hct', 'shipping_capability' ],
			[ 'mt_policy', 'policy_enabled' ],
		];
		$out = [];
		foreach ( $open as [ $key, $name ] ) {
			$out[ "{$key} {$name}" ] = null === YSCartSettingsMap::write_error( $key, $name );
		}
		return $t_all( $out );
	}
);
$t_try(
	'[A3] 仍然不能改，而且說得出原因：權限、收款帳戶、一次性的動作、色碼文字欄、商品頁籤、整頁都是金鑰的',
	static function () use ( $t_all ) {
		$why  = static fn( string $key, string $name ): string => (string) YSCartSettingsMap::write_error( $key, $name );
		$hits = [
			'誰能切換原生介面'     => 1 === preg_match( '/權限/u', $why( 'advanced_ui', 'admin_shell_wp_chrome_toggle_scope' ) ) && '' !== $why( 'advanced_ui', 'admin_shell_wp_chrome_toggle_roles' ) && '' !== $why( 'advanced_ui', 'admin_shell_wp_chrome_toggle_user_ids' ),
			'誰看得到小工具'       => 1 === preg_match( '/權限/u', $why( 'advanced_ui', 'dashboard_widget_roles' ) ),
			'進階介面新的欄位'     => '' !== $why( 'advanced_ui', 'ysmcp150_new' ) && '' === $why( 'advanced_ui', 'dashboard_widget_cache_ttl' ),
			'匯款帳戶'             => 1 === preg_match( '/收款帳戶/u', $why( 'payment_setup', 'bank_methods[bank_transfer][account]' ) ),
			'立即發放生日禮'       => 1 === preg_match( '/一次性/u', $why( 'store_birthday', 'ys_ec_birthday_run_now' ) ),
			'清除這組憑證'         => 1 === preg_match( '/一次性/u', $why( 'ecpay', 'ys_ec_ecpay_logistics_c2c_clear' ) ),
			'重設配色'             => 1 === preg_match( '/一次性/u', $why( 'design_theme', 'ys_ec_design_system_frontend_theme_reset' ) ) && '' !== $why( 'admin_theme', 'ys_ec_admin_theme_reset' ),
			'重新產生密鑰'         => '' !== $why( 'webhook', 'rotate_secret' ),
			'色票的文字欄'         => 1 === preg_match( '/fe_primary_color/', $why( 'store_style', 'fe_primary_color_hex' ) ) && '' === $why( 'store_style', 'fe_primary_color' ),
			'商品頁籤'             => 1 === preg_match( '/yscart-global-tabs-update/', $why( 'store_product_tabs', 'ys_ec_global_tabs[d][active]' ) ),
			'TapPay 金鑰頁'        => 1 === preg_match( '/後台自己填/u', $why( 'tappay_production_keys', 'anything' ) ),
			'沒有這個區塊'         => '' !== $why( 'ysmcp150_nothing', 'x' ),
		];
		return $t_all( $hits );
	}
);
$t_try(
	'[A4] 附加外掛或新版加的商店設定分頁：可以改，看起來是權限的欄位不行；審過的分頁不受影響',
	static function () use ( $t_all ) {
		return $t_all(
			[
				'新分頁可以改'       => null === YSCartSettingsMap::write_error( 'store_ysmcp150addon', 'color' ),
				'新分頁記成沒審過'   => ! empty( YSCartSettingsMap::rule( 'store_ysmcp150addon' )['unreviewed'] ),
				'角色不行'           => null !== YSCartSettingsMap::write_error( 'store_ysmcp150addon', 'allowed_roles[]' ) && null !== YSCartSettingsMap::write_error( 'store_ysmcp150addon', 'manage_capability' ),
				'審過的分頁不標'     => ! isset( YSCartSettingsMap::rule( 'store_checkout' )['unreviewed'] ) && ! isset( YSCartSettingsMap::rule( 'store_meian' )['unreviewed'] ),
				'升級就緒只能看'     => isset( YSCartSettingsMap::rule( 'store_readiness' )['read'] ),
			]
		);
	}
);
$t_try(
	'[A6] 商店設定的分頁打不開時，YS CART 會顯示基本資料：表單上寫的分頁不同，就當成沒有那張表單',
	static function () use ( $t_all, $t_dump ) {
		$sec  = YSCartSettingsLocator::find( [ 'section' => 'store_checkout' ] );
		$page = static fn( string $tab ): string => '<html><body><form id="ys-ec-settings-form" method="post"><input type="hidden" name="_ys_ec_settings_nonce" value="x"><input type="hidden" name="ys_ec_tab" value="' . $tab . '"><input type="text" name="shop_name" value="店"></form></body></html>';
		$url  = 'https://shop.example.test/wp-admin/admin.php?page=ys-ec-settings&tab=checkout';
		return is_wp_error( $sec ) ? $t_dump( $sec ) : $t_all(
			[
				'是這一頁' => YSCartForm::from_html( $page( 'checkout' ), $url, $sec['match'] ) instanceof YSCartForm,
				'變成基本資料' => null === YSCartForm::from_html( $page( 'general' ), $url, $sec['match'] ),
			]
		);
	}
);
$t_try(
	'[A5] 金鑰與帳號認得出來：之前沒有遮的 PayNow 帳號、速買配 Grvc、LINE Pay、美安代號；一般欄位不會誤判',
	static function () use ( $t_all ) {
		$out = [];
		foreach ( [ 'ys_ec_ecpay_payment_hash_key', 'ys_ec_ecpay_payment_hash_iv', 'shopline_sign_key', 'password', 'api_key', 'client_secret', 'auth_password', 'webhook_secret' ] as $name ) {
			$out[ "金鑰 {$name}" ] = YSCartFormOps::is_secret( $name );
		}
		foreach ( [ 'payuni_merchant_id', 'ys_ec_ecpay_payment_merchant_id', 'uncode', 'idno', 'Grvc', 'shipping_paynow_user_account', 'ys_linepay_sandbox_channel_id', 'ys_meian_offer_id', 'ys_meian_advertiser_id' ] as $name ) {
			$out[ "帳號 {$name}" ] = YSCartFormOps::is_secret( $name ) || YSCartFormOps::is_credential( $name );
		}
		foreach ( [ 'shop_name', 'admin_email', 'payuni_credit_enabled', 'ys_ec_page_account_id', 'bank_transfer_wait_days', 'ys_ec_search_keywords', 'order_pending_timeout' ] as $name ) {
			$out[ "一般 {$name}" ] = ! YSCartFormOps::is_secret( $name ) && ! YSCartFormOps::is_credential( $name );
		}
		$out['美安的三個代號一起算']     = YSCartSettingsMap::is_credential( 'store_meian', 'ys_meian_affiliate_id' );
		$out['黑貓的客戶代號只在黑貓算'] = YSCartSettingsMap::is_credential( 'tcat', 'customer_id' ) && ! YSCartSettingsMap::is_credential( 'print_settings', 'customer_id' );
		return $t_all( $out );
	}
);
$t_try(
	'[A7] 每一個工具都會經過的遮蔽，跟設定頁認得同一批金鑰：發票、金流、物流、登入、AI、授權的每一把都遮；一般欄位不會誤遮',
	static function () use ( $t_all, $t_json ) {
		$out  = [];
		$keys = [
			'app_key', 'app_key_sealed', 'AppKey', 'amegoAppKey', 'verify_key', 'Verify_key', 'password', 'api_key_enc', 'api_id', 'privacy_key_enc',
			'payuni_hash_key', 'payuni_hash_iv', 'hash_key_encrypted', 'HashKey', 'HashIV', 'shopline_api_key', 'shopline_sign_key', 'shopline_client_key', 'shopline_sandbox_sign_key', 'shopline_sandbox_client_key', 'signKey',
			'ys_ec_ecpay_payment_credit_check_code', 'ys_ec_newebpay_hash_iv', 'ys_ec_jkopay_secret_key', 'production_channel_secret', 'partner_key', 'partner_key_sealed', 'ys_tappay_app_key',
			'verification_code', 'test_verification_code', 'production_verification_code', 'private_key', 'network_token',
			'shipping_paynow_apicode', 'apicode', 'api-code', 'live_password', 'live_token', 'secret', 'auth_credential', 'turnstile_secret_key', 'client_secret',
			'access_key_enc', 'access_certificate', 'certificate_enc', 'license_key', 'ai_key_openai', 'google-translate-key', 'consumer_key', 'github_pat',
			'ys_shopline_sign_key', 'ys_shopline_client_key', 'ys_paynow_shipping_apicode', 'note_sealed',
			'openaiapi', 'claudeapi', 'deepseekapi', 'geminiapi', 'secure_key', 'woomp_lic_Key', 'acp_activation_key', 'purchasecode', 'cron_job_key', 'smtp_pass', 'smtpPass', 'dbpass', 'ftppass', 'privkey',
			'swpsmtp_enc_key', 'encrypt_key', 'crypt_key', 'esun_mackey', 'mac_key', 'aesKey', 'aes_iv', 'sk_b64',
		];
		foreach ( $keys as $name ) {
			$out[ "金鑰 {$name}" ] = YSSecretMasker::is_secret_name( $name );
		}
		foreach ( [ 'openaiapimodel', 'openai_api_model', 'pubkey', 'license', 'license_status', 'mail_passed', 'cron_key_label', 'stomach_key', 'machine_key', 'fence_key', 'purchase_note', 'whatsapp_keyword', 'design_key', 'assign_key', 'meta_key', 'cache_key', 'field_key', 'sort_key', 'site_key', 'turnstile_site_key', 'public_key', 'app_id', 'client_id', 'google_site_verification_code', 'coupon_code', 'tracking_code', 'status_code', 'zipcode', 'certificate_title', 'certificate_version', 'app_key_label', 'verification_code_length', 'token_ttl', 'max_tokens', 'sealed', 'merchant_id', 'platform_id' ] as $name ) {
			$out[ "一般 {$name}" ] = ! YSSecretMasker::is_secret_name( $name );
		}
		$fake   = 'ysmcp03fake9f3a';
		$shown  = $t_json(
			YSSecretMasker::mask(
				'ys_ec_amego_settings',
				[
					'uncode'         => '12345675',
					'app_key'        => $fake,
					'app_key_sealed' => 'v1:' . $fake,
					'environments'   => [ 'test' => [ 'platform_id' => 'P-01', 'verification_code' => $fake ] ],
					'json'           => (string) wp_json_encode( [ 'signKey' => $fake, 'note' => '備註' ] ),
					'rows'           => [ [ 'name' => 'app_key', 'value' => $fake ] ],
				]
			)
		);
		$pair   = static fn( string $name, $value ) => YSSecretMasker::mask_value( [ 'name' => $name, 'value' => $value ] )['value'];
		$wrong  = array_filter( YSSecretMasker::PLAIN_NAMES, static fn( string $name ): bool => '300' !== $pair( $name, '300' ) || YSCartFormOps::is_secret( $name ) );
		$other  = array_filter( $keys, static fn( string $name ): bool => ! YSCartFormOps::is_secret( $name ) && ! YSCartFormOps::is_credential( $name ) );
		$out   += [
			'名字像金鑰的一般設定看得到' => [] === $wrong && 3 === count( YSSecretMasker::PLAIN_NAMES ),
			'只有完全相同的才放行'       => YSSecretMasker::is_secret_name( 'token_auth' ) && YSSecretMasker::is_secret_name( 'ys_ec_ecpay_home_credential' ) && YSCartFormOps::is_secret( 'x[token_auth]' ),
			'方括號的欄位名也認得'       => YSSecretMasker::is_secret_name( 'x[line][app_key]' ) && YSSecretMasker::is_secret_name( 'ys_x[0][signKey]' ) && YSCartFormOps::is_secret( 'ys_x[0][verify_key]' ) && ! YSSecretMasker::is_secret_name( 'x[app_key_label]' ) && ! YSSecretMasker::is_secret_name( 'rules[app][keyword]' ),
			'開關與沒有值照原樣'         => [ false, null, 0, 1, 'yes', '' ] === array_map( static fn( $one ) => $pair( 'api_key', $one ), [ false, null, 0, 1, 'yes', '' ] ) && YSSecretMasker::is_mask( (string) $pair( 'api_key', $fake ) ) && YSSecretMasker::is_mask( (string) $pair( 'api_key', 123456 ) ),
			'用 id 說是哪一欄的也認得'   => YSSecretMasker::is_mask( (string) YSSecretMasker::mask_value( [ 'id' => 'secret_key', 'value' => $fake ] )['value'] ),
			'設定頁也都不能改'           => [] === $other ? true : $t_json( array_values( $other ) ),
		];
		$log    = YSSecretMasker::mask_text( "app_key={$fake} \"signKey\":\"{$fake}\" shopline_sign_key => '{$fake}', apicode: {$fake}" );
		$plain  = 'whatsapp_keyword=早安 design_key: primary sort_key="name"';
		$out   += [
			'設定裡每一層都遮'       => false === strpos( $shown, $fake ),
			'旁邊的一般內容照樣看得到' => false !== strpos( $shown, '12345675' ) && false !== strpos( $shown, 'P-01' ) && false !== strpos( $shown, '備註' ),
			'記錄檔裡的也遮'         => false === strpos( $log, $fake ),
			'記錄檔的一般內容不動'   => $plain === YSSecretMasker::mask_text( $plain ),
		];
		return $t_all( $out );
	}
);
$t_try(
	'[A9] 欄位名看不出來的也遮：一看格式就是金鑰的值、授權資料裡的授權碼、整包都是鑰匙的選項；狀態、到期日、網址與商品的網址代稱照樣看得到',
	static function () use ( $t_all, $t_json ) {
		$long  = str_repeat( 'a1B2', 12 );
		$hex   = str_repeat( '0a1b2c3d', 4 );
		$keys  = [
			'sk-' . $long,
			'sk-' . $hex,
			'sk-' . 'proj-' . $long . '-_' . $long,
			'sk-' . 'ant-api03-' . $long,
			'sk-' . 'or-v1-' . $hex . $hex,
			'sk_' . 'live_' . $long,
			'whsec' . '_' . $long,
			'gh' . 'p_' . $long,
			'github' . '_pat_' . $long,
			'xox' . 'b-1234567890-' . $long,
			'GOC' . 'SPX-' . $long,
			'AI' . 'za' . $long,
			'SG' . '.' . $long . '.' . $long,
			'xkey' . 'sib-' . $long,
			'EA' . 'A' . $long . $long,
			'ey' . 'J' . $long . '.' . $long . '.' . $long,
			'-----BEGIN PRI' . "VATE KEY-----\n" . $long . "\n-----END PRI" . 'VATE KEY-----',
			'https://ysmcp03:' . 'pw-0001@dav.example.test/backup/',
			'redis://:' . 'pw-0001@cache.example.test:6379/0',
			'gs' . 'k_' . $long,
			'xa' . 'i-' . $long,
			'h' . 'f_' . $long,
			'glp' . 'at-' . $long,
			'ya' . '29.' . $long,
			'glp' . 'at-' . $long . '.01.0a1b2c3d4',
			'ya' . '29.c.' . $long . '.' . $long,
			' sk-' . 'ant-api03-' . $long . "\n",
		];
		$plain = [ 'sk-ii-facial-treatment-essence-230ml-2026-limited', 'sk-ii-r-n-a-power-airy-milky-lotion-80g-x2-gift-set', 'xoxo-heart-necklace-sterling-silver-925', 'sk-admin-panel-tutorial-for-beginners-2026', 'sk-SK', 'glpat-help.md', 'ya29.com', 'pk_' . 'live_' . $long, $hex, 'https://shop.example.test/?key=' . $keys[11], 'https://shop.example.test:8080/a@b', 'https://maps.example.test/@25.03,121.56,17z', 'https://shop.example.test/?mail=a:b@example.test', 'mailto:a@example.test' ];
		$hides = static fn( string $one ): bool => YSSecretMasker::is_mask( (string) YSSecretMasker::mask_value( [ 'note' => $one ] )['note'] );
		$missed = array_filter( $keys, static fn( string $one ): bool => ! $hides( $one ) || ! YSCartFormOps::is_secret( 'ys_x_note', 'text', $one ) );
		$wrong  = array_filter( $plain, static fn( string $one ): bool => $hides( $one ) || YSCartFormOps::is_secret( 'ys_x_note', 'text', $one ) );

		$code  = strtoupper( $hex );
		$paid  = [
			'status'  => 'valid',
			'expires' => '2027-05-01 23:59:59',
			'until'   => '2027-05-01T23:59:59+00:00',
			'renew'   => 'https://shop.example.test/renew/2027/05',
			'plan'    => 'GPL-2.0-or-later',
			'file'    => 'license-2026-agreement-0001.pdf',
			'key'     => $code,
			$hex      => [ 'on' => true ],
		];
		$rows  = [
			'選項名稱'       => YSSecretMasker::mask( 'ysmcp03_licenses', $paid ),
			'裡面的一格'     => YSSecretMasker::mask( 'ysmcp03_plugin', [ 'licence' => $paid ] ),
			'包在 JSON 裡'   => YSSecretMasker::mask( 'ysmcp03_license', (string) wp_json_encode( $paid ) ),
			'物件'           => YSSecretMasker::mask( 'ysmcp03_license', (object) $paid ),
			'名稱和值分開放' => YSSecretMasker::mask_value( [ 'option' => 'ysmcp03_license', 'value' => $paid ] ),
			'整個值就是'     => [ 'valid', '2027-05-01 23:59:59', '23:59:59+00:00', 'example.test', 'or-later', 'agreement-0001.pdf', YSSecretMasker::mask( 'ysmcp03_license_code', $code ) ],
		];
		$out   = [];
		foreach ( $rows as $label => $shown ) {
			$text                     = $t_json( $shown );
			$out[ "授權碼：{$label}" ] = false === stripos( $text, $hex ) && false !== strpos( $text, YSSecretMasker::MARK );
			$out[ "看得到：{$label}" ] = [] === array_filter( [ 'valid', '2027-05-01 23:59:59', '23:59:59+00:00', 'example.test', 'or-later', 'agreement-0001.pdf' ], static fn( string $part ): bool => false === strpos( $text, $part ) );
		}
		$two  = array_keys( YSSecretMasker::mask( 'ysmcp03_licenses', [ $hex => 1, strrev( $hex ) => 2, 'plan' => 3 ] ) );
		$box   = [ 'a-1' => [ 'account_name' => 'shop', 'Key' => $long . '+/==' ], 'rows' => [ [ 'key' => 'taipei-101-xinyi-district-2026', 'value' => '甲' ], [ 'key' => '_ys_paynow_store_711_b2c_code', 'value' => '乙' ], [ 'key' => 'onlylettersonlylettersonly' ] ] ];
		$kept  = YSSecretMasker::mask( 'ysmcp03_remote', $box );
		$cart  = [ 'items' => [ [ 'key' => $hex, 'qty' => 1 ] ] ];
		$whole = [ 'updraft_azure', 'updraft_backblaze', 'updraft_webdav', 'updraft_pcloud', 'recovery_keys', 'woocommerce_share_key', 'updraft_migrator_localkeys', 'updraft-central-localkeys', 'ai1wmue_plugin_key', 'acp_subscription_details_key', 'wpmdb_settings', 'elementor_connect_site_key', 'PMXI_Plugin_Options', 'WPCF7', 'connectors_x', 'auth_key' ];
		$open  = [ 'updraft_interval', 'updraft_service', 'elementor_connect_site_id', 'recovery_mode_email_last_sent', 'wpcf7_version', 'my_wpcf7', 'ai1wm_backups_labels', 'connector', 'xauth_key_label', 'plugin_options' ];

		$real = [ 'ABCD-EF12-GH34-IJ56', 'ABCD-EFGH-IJKL-1234', 'ABCDE-FGHIJ-KLMNO-12345', 'ENVATO-1234-5678-9012-ABCD', 'A1B2C-D3E4F-G5H6I-J7K8L-M9N0P', $hex, $code . "\n", '0a1b2c3d-4e5f-6a7b-8c9d-0a1b2c3d4e5f', 'pro-a1b2c3d4e5f6-site', 'license-a1b2c3d4-e5f6g', 'license-1234-5678-9012-3456', $long . $long . '==', '//' . $long . '/' . $long ];
		$word = [ 'shop2.example.com.tw', 'client-site-01.example.com', 'client-site-01.example.com:8443/shop', 'my-plugin-pro-2-license', 'annual_plan_5_sites_2026', '/licenses/agreement-2026.html', 'GPL-2.0-or-later-WITH-Classpath-exception-2.0', 'CC-BY-SA-4.0-International', '2027/01/01T00:00:00Z', '20270101T000000+0800', '2027-01-01T00:00:00+08:00', 'a1b2c3-license-2026-signed.pdf', 'uploads/a1b2c3_license_2026.pdf', 'https://shop.example.test/renew/a1b2c3d4', '//shop.example.test/renew/a1b2c3d4', 'build-2a7f-2027-05' ];
		$held = static fn( string $one ): bool => YSSecretMasker::is_mask( (string) YSSecretMasker::mask( 'ysmcp03_license', [ 'x' => $one ] )['x'] );
		$show = array_filter( $real, static fn( string $one ): bool => ! $held( $one ) );
		$lost = array_filter( $word, $held );
		$sent = $t_json(
			YSSecretMasker::mask_value(
				[
					'option'  => 'ysmcp03_line',
					'changes' => [
						[ 'path' => [ 'line', 'app_key' ], 'value' => 'ysmcp03fake' ],
						[ 'path' => [ 'license', 'code' ], 'value' => $code ],
						[ 'path' => [ 'licenses', $code ], 'delete' => true ],
						[ 'path' => [ 'cloud', 'key' ], 'value' => $hex ],
						[ 'path' => [ 'title' ], 'value' => 'ysmcp03plain' ],
					],
				]
			)
		);
		$whose = $t_json( YSSecretMasker::mask_value( [ 'option' => 'ysmcp03_demo_license', 'changes' => [ [ 'path' => [ 'code' ], 'value' => $code ], [ 'path' => [ 'status' ], 'value' => 'valid' ] ] ] ) );
		$as    = array_keys( YSSecretMasker::mask( 'ysmcp03_x', [ $keys[5] => 'on', 'note' => '甲' ] ) );

		$now  = [ 'license' => [ 'code' => $code, 'status' => 'valid', 'site' => 'shop2.example.com.tw' ], 'ref' => $keys[0], 'note' => '甲', 'cloud' => [ 'key' => $hex ] ];
		$set  = static fn( array $path, string $to ) => YSModuleOptionPatch::apply( $now, [ [ 'path' => $path, 'value' => $to ] ], null );
		$no   = static fn( $r ): bool => is_wp_error( $r ) && 'ys_mcp_patch_bad_path' === $r->get_error_code() && false === strpos( $r->get_error_message(), $code );
		return $t_all(
			$out + [
				'每一種金鑰都遮，設定頁也不能改' => [] === $missed ? true : $t_json( array_map( static fn( string $one ): string => substr( $one, 0, 12 ), array_values( $missed ) ) ),
				'一般內容不遮'                   => [] === $wrong ? true : $t_json( array_values( $wrong ) ),
				'授權碼當鍵的兩筆都留著'         => 3 === count( $two ) && 2 === count( array_filter( $two, [ YSSecretMasker::class, 'is_mask' ] ) ),
				'整包都遮的選項'                 => [] === array_filter( $whole, static fn( string $one ): bool => ! YSSecretMasker::is_secret_option( $one ) ),
				'名字像的不算'                   => [] === array_filter( $open, [ YSSecretMasker::class, 'is_secret_option' ] ),
				'模組設定：授權碼與金鑰不能改'   => $no( $set( [ 'license', 'code' ], 'x' ) ) && $no( $set( [ 'ref' ], 'x' ) ) && $no( $set( [ 'cloud', 'key' ], 'x' ) ),
				'選項裡名稱只叫 key 的長亂碼'    => YSSecretMasker::is_mask( (string) $kept['a-1']['Key'] ) && 'shop' === $kept['a-1']['account_name'] && $box['rows'] === $kept['rows'],
				'工具結果裡的 key 不動'          => $cart === YSSecretMasker::mask_value( $cart ),
				'模組設定：旁邊的照樣能改'       => ! is_wp_error( $set( [ 'license', 'status' ], 'off' ) ) && ! is_wp_error( $set( [ 'license', 'site' ], 'shop3.example.com.tw' ) ) && ! is_wp_error( $set( [ 'note' ], '乙' ) ),
				'各種授權碼都遮'                 => [] === $show ? true : $t_json( array_values( $show ) ),
				'授權資料裡的一般字看得到'       => [] === $lost ? true : $t_json( array_values( $lost ) ),
				'修改清單照路徑遮'               => false === strpos( $sent, 'ysmcp03fake' ) && false === strpos( $sent, $code ) && false === strpos( $sent, $hex ) && false !== strpos( $sent, 'app_key' ) && false !== strpos( $sent, 'ysmcp03plain' ) ? true : $sent,
				'修改清單照選項名稱遮'           => false === strpos( $whose, $code ) && false !== strpos( $whose, 'valid' ) ? true : $whose,
				'金鑰當鍵也遮'                   => 2 === count( $as ) && YSSecretMasker::is_mask( (string) $as[0] ) && 'note' === $as[1],
			]
		);
	}
);
$t_try(
	'[A8] 遮蔽字樣不能寫進 YS CART：放在哪一層、包在 JSON 裡都擋，說得出是哪一格；一般內容與其他工具包不受影響',
	static function () use ( $t_all ) {
		$mask = YSSecretMasker::mask_string( 'ysmcp03fake' );
		$says = static function ( string $tool, array $input ): string {
			$r = YSCartMaskedInput::check( 'ys-mcp/' . $tool, $input );
			return is_wp_error( $r ) && 'ys_mcp_masked_value' === $r->get_error_code() ? $r->get_error_message() : '';
		};
		$has  = static fn( string $text, string $part ): bool => false !== mb_strpos( $text, $part );
		return $t_all(
			[
				'設定'           => $has( $says( 'yscart-settings-update', [ 'section' => 'x', 'changes' => [ 'a' => '1', 'ys_x[b]' => $mask ] ] ), '「changes › ys_x[b]」' ),
				'現在的值'       => $has( $says( 'yscart-settings-update', [ 'changes' => [ 'a' => '1' ], 'expected' => [ 'a' => $mask ] ] ), '「expected › a」' ),
				'匯入的第幾列'   => $has( $says( 'yscart-products-import', [ 'rows' => [ [ 'title' => '甲' ], [ 'title' => '乙 ' . $mask . ' 丙' ] ] ] ), '「rows › 1 › title」' ),
				'包在 JSON 裡'   => $has( $says( 'yscart-product-update', [ 'fields' => [ 'spec' => (string) wp_json_encode( [ 'k' => $mask ] ) ] ] ), '「fields › spec」' ),
				'物件'           => $has( $says( 'yscart-addon-write', [ 'body' => (object) [ 'note' => $mask ] ] ), '「body › note」' ),
				'欄位名本身是'   => $has( $says( 'yscart-settings-update', [ 'changes' => [ 'a' => '1', $mask => '1' ] ] ), '「changes › [ys-mcp-masked' ),
				'一般內容'       => true === YSCartMaskedInput::check( 'ys-mcp/yscart-product-update', [ 'title' => '[遮蔽] 測試', 'price' => 100, 'on' => false, 'none' => null ] ),
				'其他工具包'     => true === YSCartMaskedInput::check( 'ys-mcp/post-update', [ 'title' => $mask ] ),
			]
		);
	}
);

// ═══════════════ B 後台表單 ═══════════════

$t_try(
	'[B1] 欄位標籤不含下拉選單裡的選項文字；標題、小節、說明、限制都讀得到',
	static function () use ( $t_sec, $t_page, $t_all ) {
		$body = '<section class="ysca-section"><h3>出貨設定</h3>'
			. '<div class="ysca-field"><label class="ysca-field__label" for="days">提前天數 <span>*</span></label><input type="number" id="days" name="days" value="3" min="1" max="30" step="1" required><p class="ysca-field__hint">填幾天前開始準備。</p></div>'
			. '<label>運送方式 <select name="ship"><option value="a" selected>宅配</option><option value="b">超商</option></select></label>'
			. '</section>';
		$page = $t_page( $t_sec( 'print_settings' ), $body );
		$days = $page['meta']['days'] ?? [];
		$ship = $page['meta']['ship'] ?? [];
		return $t_all(
			[
				'標題去掉必填的星號' => '提前天數' === ( $days['label'] ?? '' ),
				'小節'               => '出貨設定' === ( $days['area'] ?? '' ),
				'說明'               => '填幾天前開始準備。' === ( $days['hint'] ?? '' ),
				'限制'               => [ '1', '30', '1', true, 'number' ] === [ $days['min'] ?? '', $days['max'] ?? '', $days['step'] ?? '', $days['required'] ?? false, $days['input'] ?? '' ],
				'標籤沒有選項的字'   => '運送方式' === ( $ship['label'] ?? '' ),
				'選項'               => [ 'a' => '宅配', 'b' => '超商' ] === ( $ship['names'] ?? [] ),
			]
		);
	}
);
$t_try(
	'[B7] 一個選項一格的勾選清單（指定商品、指定分類）：標題和說明在外面那一格，不是小節的名字；別的欄位不受影響',
	static function () use ( $t_sec, $t_page, $t_all, $t_json ) {
		$pick = static fn( string $title, string $name, string $hint, string $one ): string => '<div class="ysca-field"><label class="ysca-field__label">' . $title . '</label><div><div class="ysca-field"><input type="text" aria-label="搜尋"></div><div class="ysca-field"><div class="form-check"><input type="checkbox" id="' . $name . '1" name="' . $name . '[]" value="1" aria-label="' . $one . '"><label class="form-check-label" for="' . $name . '1">' . $one . '</label></div></div></div><div class="ysca-field__hint">' . $hint . '</div></div>';
		$page = $t_page( $t_sec( 'credit_rules', '7' ), '<section class="ysca-section"><h3>適用條件</h3>' . $pick( '指定商品', 'applicable_products', '不勾選＝不限商品。', '蘋果' ) . $pick( '指定分類', 'applicable_categories', '不勾選＝不限分類。', '水果' ) . '<div class="ysca-field"><label class="ysca-field__label">外層</label><div class="ysca-field"><input type="text" name="own" aria-label="自己的名稱"></div></div></section>' );
		$m    = $page['meta'];
		$bad  = $t_all(
			[
				'標題' => '指定商品' === ( $m['applicable_products[]']['label'] ?? '' ) && '指定分類' === ( $m['applicable_categories[]']['label'] ?? '' ),
				'說明' => '不勾選＝不限商品。' === ( $m['applicable_products[]']['hint'] ?? '' ),
				'小節' => '適用條件' === ( $m['applicable_products[]']['area'] ?? '' ),
				'選項' => [ '1' => '蘋果' ] === ( $m['applicable_products[]']['names'] ?? [] ),
				'文字欄照舊' => '自己的名稱' === ( $m['own']['label'] ?? '' ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $m );
	}
);
$t_try(
	'[B2] 畫面上看不到的 legend 是小節的名字，不是欄位的名字；看得到的 legend 是單選的標題',
	static function () use ( $t_sec, $t_page, $t_all ) {
		$body = '<fieldset><legend class="visually-hidden">冷藏</legend><label for="fee">運費</label><input id="fee" name="fee" value="100"></fieldset>'
			. '<fieldset><legend>開立方式</legend><label><input type="radio" name="how" value="auto" checked>自動</label><label><input type="radio" name="how" value="manual">手動</label></fieldset>';
		$page = $t_page( $t_sec( 'print_settings' ), $body );
		return $t_all(
			[
				'運費'     => '運費' === ( $page['meta']['fee']['label'] ?? '' ) && '冷藏' === ( $page['meta']['fee']['area'] ?? '' ),
				'開立方式' => '開立方式' === ( $page['meta']['how']['label'] ?? '' ) && 'auto' === ( $page['meta']['how']['value'] ?? null ) && [ 'auto' => '自動', 'manual' => '手動' ] === ( $page['meta']['how']['names'] ?? [] ),
			]
		);
	}
);
$t_try(
	'[B3] 編輯器的內容：WordPress 照原文印出來的，&lt;b&gt;、&nbsp;、&amp; 讀到的要跟存的一樣；跳脫過的、一般文字框照舊',
	static function () use ( $t_sec, $t_page, $t_all, $t_json ) {
		$text = "<p>A&amp;B&nbsp;寫成文字的 &lt;b&gt;</p>\n<p>第二段</p>";
		$body = '<textarea class="wp-editor-area" name="raw" id="raw">' . $text . '</textarea>'
			. '<textarea class="wp-editor-area" autocomplete="off" name="esc" id="esc">' . htmlspecialchars( $text ) . '</textarea>'
			. '<textarea name="plain" id="plain">A &amp; B &lt;b&gt;</textarea>'
			. '<textarea class="wp-editor-area" name="end" id="end">x &lt;/textarea> y</textarea>'
			. '<textarea class="wp-editor-area" name="word" id="word">x &lt;/textarea&gt; y</textarea>';
		$page = $t_page( $t_sec( 'print_settings' ), $body );
		$got  = array_map( static fn( array $m ) => $m['value'], $page['meta'] );
		$sent = [];
		foreach ( $page['form']->pairs() as [ $name, $value ] ) {
			$sent[ $name ] = $value;
		}
		$bad = $t_all(
			[
				'原文印的'         => $text === ( $got['raw'] ?? '' ),
				'原文印的送回去'   => $text === str_replace( "\r\n", "\n", (string) ( $sent['raw'] ?? '' ) ),
				'跳脫過的'         => $text === ( $got['esc'] ?? '' ),
				'一般文字框'       => 'A & B <b>' === ( $got['plain'] ?? '' ),
				'內容裡的結束標籤' => 'x </textarea> y' === ( $got['end'] ?? '' ),
				'寫成文字的那個字' => 'x &lt;/textarea&gt; y' === ( $got['word'] ?? '' ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $got, $sent['raw'] ?? null ] );
	}
);
$t_try(
	'[B4] 樣板只收這張表單的（別張表單裡的不算），新增的列照樣板補齊；沒有名字的送出鈕不送、有名字的要指定才送',
	static function () use ( $t_all ) {
		$html = '<div id="ysca-admin"><form id="one" method="post"><input name="rows[0][name]" value="A"><template><input name="rows[__I__][name]" value=""><input type="checkbox" name="rows[__I__][on]" value="1" checked></template><button type="submit" name="act" value="save">存</button></form>'
			. '<form id="two" method="post"><input name="x" value="1"><template><input name="other[__I__][name]" value=""></template></form></div>';
		$form = YSCartForm::from_html( $html, 'https://shop.example.test/wp-admin/admin.php?page=x', [ 'id' => 'one' ] );
		$form->add_row( 'rows[new1][name]' );
		$form->set( 'rows[new1][name]', 'B' );
		$pairs = array_map( static fn( array $p ): string => $p[0] . '=' . $p[1], $form->pairs() );
		$with  = array_map( static fn( array $p ): string => $p[0] . '=' . $p[1], $form->pairs( [ 'act', 'save' ] ) );
		return $t_all(
			[
				'有自己的樣板'       => null !== $form->template_for( 'rows[new1][name]' ),
				'沒有別張表單的樣板' => null === $form->template_for( 'other[new1][name]' ),
				'新的一列'           => in_array( 'rows[new1][name]=B', $pairs, true ) && in_array( 'rows[new1][on]=1', $pairs, true ) && in_array( 'rows[0][name]=A', $pairs, true ),
				'送出鈕'             => ! in_array( 'act=save', $pairs, true ) && in_array( 'act=save', $with, true ),
			]
		);
	}
);
$t_try(
	'[B5] 被鎖住的選項讀得出原因：本來勾著的可以留著、可以取消；沒勾的不能打開；其他選項都鎖住的單選不能改',
	static function () use ( $t_sec, $t_page, $t_all ) {
		$row  = static fn( string $id, string $label, bool $on, bool $off, string $why ): string => '<div role="listitem"><label><input type="checkbox" name="gateway_enabled[]" value="' . $id . '"' . ( $on ? ' checked' : '' ) . ( $off ? ' disabled' : '' ) . ' aria-describedby="w-' . $id . '">' . $label . '</label><span id="w-' . $id . '">' . $why . '</span></div>';
		$page = $t_page(
			$t_sec( 'payment_setup' ),
			'<div role="group" aria-label="付款方式">' . $row( 'cod', '貨到付款', true, false, '可以使用' ) . $row( 'atm', 'ATM 轉帳', false, true, '還沒填金鑰' ) . '</div>'
			. '<fieldset><legend>環境</legend><label><input type="radio" name="env" value="test" checked>測試</label><label><input type="radio" name="env" value="live" disabled>正式</label></fieldset>'
		);
		$m    = $page['meta']['gateway_enabled[]'];
		return $t_all(
			[
				'標題用總表寫的'     => '結帳頁的付款方式' === $m['label'],
				'鎖住與原因'         => [ 'atm' => '還沒填金鑰' ] === ( $m['locked'] ?? [] ) && '可以使用' === ( $m['info']['cod'] ?? '' ),
				'不能打開鎖住的'     => 1 === preg_match( '/ATM 轉帳.*現在不能打開：還沒填金鑰/u', (string) YSCartFieldLimits::error( $m, [ 'cod', 'atm' ], [ 'cod' ] ) ),
				'本來勾著的不擋'     => null === YSCartFieldLimits::error( $m, [ 'cod', 'atm' ], [ 'cod', 'atm' ] ),
				'取消不擋'           => null === YSCartFieldLimits::error( $m, [], [ 'cod' ] ),
				'其他都鎖住的單選'   => 1 === preg_match( '/其他選項/u', (string) ( $page['meta']['env']['why'] ?? '' ) ),
			]
		);
	}
);
$t_try(
	'[B6] 同名欄位的第一格停用：文字欄、下拉不能改（不會說改好了卻沒有改到）；勾選清單只要還有能勾的就能改',
	static function () use ( $t_all ) {
		$html = '<div id="ysca-admin"><form id="one" method="post"><input name="n" value="1" disabled><input name="n" value="2"><select name="s" disabled><option value="a" selected>A</option><option value="b">B</option></select><select name="s"><option value="a" selected>A</option><option value="b">B</option></select>'
			. '<input type="checkbox" name="c[]" value="x" disabled><input type="checkbox" name="c[]" value="y"><input name="ok" value="1"></form></div>';
		$form = YSCartForm::from_html( $html, 'https://shop.example.test/wp-admin/admin.php?page=x', [ 'id' => 'one' ] );
		$no   = static fn( $r ): bool => is_wp_error( $r ) && 'ys_mcp_yscart_field_disabled' === $r->get_error_code();
		return $t_all(
			[
				'文字欄'           => $no( $form->set( 'n', '9' ) ) && $no( $form->set( 'n', [ '8', '9' ] ) ),
				'下拉'             => $no( $form->set( 's', [ 'b', 'b' ] ) ),
				'勾選清單照改'     => true === $form->set( 'c[]', [ 'y' ] ),
				'停用的選項不能勾' => $no( $form->set( 'c[]', [ 'x', 'y' ] ) ),
				'一般欄位照改'     => true === $form->set( 'ok', '5' ),
			]
		);
	}
);

// ═══════════════ C 欄位說明 ═══════════════

$t_try(
	'[C1] 一列一列的欄位，標籤帶那一列的名稱；用下拉選的，用選到的字；沒有名稱的寫第幾筆',
	static function () use ( $t_sec, $t_page, $t_all, $t_json ) {
		$loc  = static fn( string $i, string $name ): string => '<input type="text" name="ys_ec_pickup[locations][' . $i . '][name]" value="' . $name . '" aria-label="名稱"><label for="a' . $i . '">地址</label><input id="a' . $i . '" name="ys_ec_pickup[locations][' . $i . '][address]" value="' . ( '' !== $name ? $name . '路' : '' ) . '">';
		$page = $t_page( $t_sec( 'shipping_pickup' ), $loc( '0', '本店' ) . $loc( '1', '' ) . '<template>' . $loc( '__i__', '' ) . '</template>' );
		$size = '<select name="ys_flavor_kit[groups][0][size_id]"><option value="7" selected>大盒</option><option value="8">小盒</option></select><label for="q">份數</label><input id="q" type="number" name="ys_flavor_kit[groups][0][quantity]" value="2">';
		$kit  = $t_page( $t_sec( 'flavor_product', '5' ), $size );
		$got  = [ $page['meta']['ys_ec_pickup[locations][0][address]']['label'], $page['meta']['ys_ec_pickup[locations][1][address]']['label'], $kit['meta']['ys_flavor_kit[groups][0][quantity]']['label'] ];
		return [ '地址（本店）', '地址', '份數（大盒）' ] === $got ? true : $t_json( $got );
	}
);
$t_try(
	'[C2] 同名的欄位分得出來：先加小節，再加第幾筆；每種方式各一組的，加方式名稱',
	static function () use ( $t_sec, $t_page, $t_all, $t_json ) {
		$body = '<section><h3>付款</h3><label for="e1">環境</label><input id="e1" name="pay_env" value="a"></section><section><h3>物流</h3><label for="e2">環境</label><input id="e2" name="ship_env" value="a"></section>'
			. '<label for="d0">日期</label><input id="d0" name="dates[0][date]" value="2027-01-01"><label for="d1">日期</label><input id="d1" name="dates[1][date]" value="2027-01-02">';
		$page = $t_page( $t_sec( 'print_settings' ), $body );
		$ship = $t_page( $t_sec( 'shipping_enabled' ), '<label><input type="checkbox" name="shipping_enabled[]" value="home" checked>宅配</label><label for="f1">運費</label><input id="f1" type="number" name="shipping_base_fee[home]" value="80"><input type="hidden" name="shipping_order" value="[&quot;home&quot;,&quot;cvs&quot;]">' );
		$got  = [ $page['meta']['pay_env']['label'], $page['meta']['ship_env']['label'], $page['meta']['dates[1][date]']['label'], $ship['meta']['shipping_base_fee[home]']['label'] ];
		$bad  = $t_all(
			[
				'標籤' => [ '環境（付款）', '環境（物流）', '日期（第 2 筆）', '運費（宅配）' ] === $got,
				'順序' => 'order' === ( $ship['meta']['shipping_order']['kind'] ?? '' ) && [ 'home', 'cvs' ] === $ship['meta']['shipping_order']['value'] && '宅配' === ( $ship['meta']['shipping_order']['names']['home'] ?? '' ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $got );
	}
);
$t_try(
	'[C3] 金鑰與帳號：不回內容，只說填了沒有；帳號只留後 4 碼；都不能改；看欄位旁邊的字判斷',
	static function () use ( $t_sec, $t_page, $t_all ) {
		$body = '<label for="k">Hash Key</label><input type="password" id="k" name="ys_ec_x_hash_key" value="" placeholder="已設定，留空不變更">'
			. '<label for="m">商店代號</label><input id="m" name="ys_ec_x_merchant_id" value="MS123456789">'
			. '<label for="n">API Key</label><input type="password" id="n" name="ys_ec_x_api_key" value="" placeholder="請貼上">';
		$page = $t_page( $t_sec( 'print_settings' ), $body );
		$rows = array_column( YSCartSettingsFields::rows( $page['meta'], 60 ), null, 'name' );
		$text = (string) wp_json_encode( $rows, 320 );
		return $t_all(
			[
				'金鑰填了'     => true === $rows['ys_ec_x_hash_key']['filled'] && ! array_key_exists( 'value', $rows['ys_ec_x_hash_key'] ),
				'還沒填'       => false === $rows['ys_ec_x_api_key']['filled'],
				'商店代號遮住' => false === strpos( $text, 'MS123456789' ) && '6789' === substr( (string) ( $rows['ys_ec_x_merchant_id']['value'] ?? '' ), -4 ),
				'不能改'       => false === $rows['ys_ec_x_hash_key']['writable'] && false === $rows['ys_ec_x_merchant_id']['writable'] && '' !== (string) ( $rows['ys_ec_x_hash_key']['why_not'] ?? '' ),
				'還沒填的清單' => false !== strpos( (string) wp_json_encode( YSCartSettingsFields::not_filled( $page['meta'] ), 320 ), 'API Key' ) && false === strpos( (string) wp_json_encode( YSCartSettingsFields::not_filled( $page['meta'] ), 320 ), 'Hash Key' ),
			]
		);
	}
);
$t_try(
	'[C4] 可以新增的列、可以刪掉的列（寫得出內容）；相同的長選項只列一次',
	static function () use ( $t_sec, $t_page, $t_all, $t_json ) {
		$opts = '';
		for ( $i = 1; $i <= 12; $i++ ) {
			$opts .= '<option value="' . $i . '">頁面' . $i . '</option>';
		}
		$row  = static fn( string $i, string $name ): string => '<input type="text" aria-label="名稱" name="ys_ec_pickup[locations][' . $i . '][name]" value="' . $name . '" required>';
		$page = $t_page( $t_sec( 'shipping_pickup' ), $row( '0', '本店' ) . '<template>' . $row( '__i__', '' ) . '</template><label>甲<select name="p1">' . $opts . '</select></label><label>乙<select name="p2">' . $opts . '</select></label>' );
		$add  = YSCartSettingsFields::can_add( $page['form'], 'shipping_pickup', 60 );
		$rows = array_column( YSCartSettingsFields::rows( $page['meta'], 60 ), null, 'name' );
		$bad  = $t_all(
			[
				'可以新增'       => 1 === count( $add ) && '自取地點' === $add[0]['label'] && true === $add[0]['removable'] && 'ys_ec_pickup[locations][__i__][name]' === $add[0]['fields'][0]['name'],
				'可以刪掉的內容' => 1 === count( $page['rows'] ) && false !== strpos( (string) ( $page['rows']['ys_ec_pickup[locations][0]'] ?? '' ), '本店' ),
				'選項只列一次'   => 12 === count( $rows['p1']['choices'] ?? [] ) && ! isset( $rows['p2']['choices'] ) && 'p1' === ( $rows['p2']['choices_same_as'] ?? '' ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $add, $page['rows'], $rows ] );
	}
);

// ═══════════════ D 值的限制 ═══════════════

$t_try(
	'[D1] 數字：範圍、間隔、小數、看不懂的寫法；上限很大的只說「以上」',
	static function () use ( $t_all ) {
		$e = static fn( array $m, $v ): string => (string) YSCartFieldLimits::error( [ 'label' => '天數', 'kind' => 'text', 'input' => 'number' ] + $m, $v );
		return $t_all(
			[
				'合的'       => '' === $e( [ 'min' => '0', 'max' => '30', 'step' => '1' ], '7' ) && '' === $e( [ 'min' => '0', 'step' => '0.01' ], '12.5' ) && '' === $e( [ 'step' => 'any' ], '-0.123' ),
				'太大'       => 1 === preg_match( '/0～30/u', $e( [ 'min' => '0', 'max' => '30' ], '31' ) ),
				'太小'       => 1 === preg_match( '/1 以上/u', $e( [ 'min' => '1', 'max' => '99999999999999' ], '0' ) ),
				'要是整數'   => 1 === preg_match( '/整數/u', $e( [ 'min' => '0' ], '1.5' ) ),
				'間隔'       => 1 === preg_match( '/間隔是 5/u', $e( [ 'min' => '0', 'step' => '5' ], '7' ) ),
				'不是數字'   => 1 === preg_match( '/要是數字/u', $e( [], '七' ) ) && 1 === preg_match( '/要是數字/u', $e( [], '1e5' ) ),
				'可以留空'   => '' === $e( [ 'min' => '1' ], '' ) && 1 === preg_match( '/不能空白/u', $e( [ 'required' => true ], ' ' ) ),
			]
		);
	}
);
$t_try(
	'[D2] 信箱、網址、日期、時間、色碼、字數、後台自己的格式',
	static function () use ( $t_all ) {
		$e = static fn( string $input, $v, array $more = [] ): bool => null === YSCartFieldLimits::error( $more + [ 'label' => '欄位', 'kind' => 'text', 'input' => $input ], $v );
		return $t_all(
			[
				'信箱'       => $e( 'email', 'a@example.com' ) && ! $e( 'email', 'a@example' ) && ! $e( 'email', '王小明' ),
				'網址'       => $e( 'url', 'https://example.com/a?b=1' ) && ! $e( 'url', 'example.com' ) && ! $e( 'url', 'javascript:alert(1)' ) && ! $e( 'url', 'https://example.com/a b' ),
				'日期與時間' => $e( 'date', '2027-01-31' ) && ! $e( 'date', '2027/01/31' ) && $e( 'time', '16:30' ) && ! $e( 'time', '24:00' ) && $e( 'datetime-local', '2027-01-31T16:30' ) && ! $e( 'datetime-local', '2027-01-31 16:30' ) && ! $e( 'datetime-local', '2027-01-31' ),
				'色碼'       => $e( 'color', '#A1b2C3' ) && ! $e( 'color', '#abc' ) && ! $e( 'color', 'red' ),
				'字數'       => $e( '', '一二三', [ 'maxlength' => '3' ] ) && ! $e( '', '一二三四', [ 'maxlength' => '3' ] ),
				'格式'       => $e( '', '12345678', [ 'pattern' => '[0-9]{8}' ] ) && 1 === preg_match( '/統一編號是 8 碼數字/u', (string) YSCartFieldLimits::error( [ 'label' => '統編', 'kind' => 'text', 'pattern' => '[0-9]{8}', 'format' => '統一編號是 8 碼數字' ], '123' ) ),
				'幾碼數字寫成白話' => 1 === preg_match( '/要是 8 個數字。$/u', (string) YSCartFieldLimits::error( [ 'label' => '統編', 'kind' => 'text', 'pattern' => '\d{8}' ], '1234567' ) ),
				'看不懂的格式不擋' => $e( '', 'x', [ 'pattern' => '[\p{Script=Han' ] ),
			]
		);
	}
);
$t_try(
	'[D3] 選項：不在清單上的說出有哪些；多選至少一個；開關看得懂「開」與 0／1，不把看不懂的當成關',
	static function () use ( $t_all ) {
		$one  = [ 'label' => '方式', 'kind' => 'select', 'names' => [ 'a' => '自動', 'b' => '手動' ] ];
		$many = [ 'label' => '國家', 'kind' => 'checkbox_group', 'names' => [ 'TW' => '台灣', 'JP' => '日本' ], 'required' => true ];
		return $t_all(
			[
				'選得到'     => null === YSCartFieldLimits::error( $one, 'b', 'a' ),
				'沒有的選項' => 1 === preg_match( '/沒有「c」這個選項.*a（自動）、b（手動）/u', (string) YSCartFieldLimits::error( $one, 'c', 'a' ) ),
				'單選給陣列' => null !== YSCartFieldLimits::error( $one, [ 'a' ], 'a' ),
				'多選'       => null === YSCartFieldLimits::error( $many, [ 'TW', 'JP' ], [ 'TW' ] ) && null !== YSCartFieldLimits::error( $many, [], [ 'TW' ] ) && null !== YSCartFieldLimits::error( $many, [ 'US' ], [ 'TW' ] ),
				'開關'       => [ true, true, false, false, null, null ] === array_map( [ YSCartFieldLimits::class, 'on_off' ], [ true, '1', 'no', 0, '開', null ] ),
				'開關看不懂' => null !== YSCartFieldLimits::error( [ 'label' => '啟用', 'kind' => 'checkbox' ], '好' ),
			]
		);
	}
);

// ═══════════════ E 計畫 ═══════════════

$t_general = static function () use ( $t_sec, $t_page ): array {
	return $t_page(
		$t_sec( 'store_general' ),
		'<label for="n">商店名稱</label><input id="n" name="shop_name" value="小店" required maxlength="20"><label for="w">保留天數</label><input id="w" type="number" name="hold_days" value="3" min="1" max="30">'
		. '<label><input type="checkbox" name="show_tax" value="1">顯示稅額</label><label for="k">密鑰</label><input id="k" type="password" name="x_secret" value="">'
		. '<label for="m">說明</label><textarea id="m" name="memo">第一行</textarea>'
	);
};
$t_try(
	'[E1] 沒有這個欄位、少給現值、金鑰、超過限制都擋；跟現在一樣的拿掉，全部一樣就不送',
	static function () use ( $t_general, $t_sec, $t_plan, $t_code, $t_all, $t_dump ) {
		$sec = $t_sec( 'store_general' );
		$p   = $t_general();
		$ok  = $t_plan( $sec, $p, [ 'shop_name' => '小店二', 'hold_days' => '3', 'show_tax' => true ] );
		$bad = $t_all(
			[
				'只留有改的'   => ! is_wp_error( $ok ) && [ 'shop_name' => '小店二', 'show_tax' => true ] === $ok['changes'],
				'沒有的欄位'   => 'ys_mcp_yscart_field_missing' === $t_code( $t_plan( $sec, $p, [ 'nope' => '1' ], [ 'nope' => '0' ] ) ),
				'少給現值'     => 'ys_mcp_invalid_input' === $t_code( $t_plan( $sec, $p, [ 'shop_name' => 'x' ], [] ) ),
				'金鑰'         => 'ys_mcp_yscart_secret_field' === $t_code( $t_plan( $sec, $p, [ 'x_secret' => 'abc' ], [] ) ),
				'超過上限'     => 'ys_mcp_yscart_bad_value' === $t_code( $t_plan( $sec, $p, [ 'hold_days' => '31' ] ) ),
				'不能空白'     => 'ys_mcp_yscart_bad_value' === $t_code( $t_plan( $sec, $p, [ 'shop_name' => '' ] ) ),
				'都沒有改'     => 'ys_mcp_invalid_input' === $t_code( $t_plan( $sec, $p, [ 'hold_days' => '3' ] ) ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $ok );
	}
);
$t_try(
	'[E2] 圖片欄位要是媒體庫的圖片；白牌 Logo 只收本站網址、頁尾不收會自動載入外部內容的寫法；頭像開關已經沒有',
	static function () use ( $t_all ) {
		$g = static fn( string $key, string $name, $v ): ?string => YSCartSettingsGuard::error( $key, $name, $v, [ 'shop.example.test' ] );
		return $t_all(
			[
				'不放圖片'       => null === $g( 'store_general', 'shop_logo_attachment_id', '0' ) && null === $g( 'store_general', 'shop_logo_attachment_id', '' ),
				'不是圖片'       => null !== $g( 'store_general', 'shop_logo_attachment_id', '999999999' ) && null !== $g( 'store_general', 'shop_logo_attachment_id', 'abc' ),
				'本站 Logo'      => null === $g( 'whitelabel', 'logo_url', 'https://shop.example.test/a.png' ) && null === $g( 'whitelabel', 'logo_url', '/wp-content/a.png' ) && null === $g( 'whitelabel', 'logo_url', '' ),
				'外站 Logo'      => null !== $g( 'whitelabel', 'logo_url', 'https://evil.example.com/a.png' ) && null !== $g( 'whitelabel', 'logo_url', "/\t/evil.example.com/a.png" ) && null !== $g( 'whitelabel', 'logo_url', '//evil.example.com/a.png' ),
				'別的埠號'       => null !== $g( 'whitelabel', 'logo_url', 'https://shop.example.test:8443/a.png' ) && null === $g( 'whitelabel', 'logo_url', 'https://shop.example.test:443/a.png' ) && null === YSCartSettingsGuard::error( 'whitelabel', 'logo_url', 'https://shop.example.test:8443/a.png', [ 'shop.example.test:8443' ] ),
				'頁尾'           => null === $g( 'whitelabel', 'footer_text', '小店 <a href="https://example.com">聯絡我們</a>' ) && null !== $g( 'whitelabel', 'footer_text', '<img src=x>' ) && null !== $g( 'whitelabel', 'footer_text', "<i\x01mg src=x>" ),
				'切換權在本人'   => null === YSCartSettingsGuard::toggle_scope_error( 'all_admins' ) && null !== YSCartSettingsGuard::toggle_scope_error( 'self' ),
				'其他欄位不管'   => null === $g( 'store_general', 'shop_name', 'https://evil.example.com' ),
			]
		);
	}
);
$t_try(
	'[E3] 換順序要剛好是同一批；第幾筆配第幾筆的清單，筆數要一樣，加減一筆要整組一起給',
	static function () use ( $t_sec, $t_page, $t_plan, $t_code, $t_all, $t_dump ) {
		$pay  = $t_page( $t_sec( 'payment_setup' ), '<div role="group" aria-label="付款方式"><label><input type="checkbox" name="gateway_enabled[]" value="a" checked>甲</label><label><input type="checkbox" name="gateway_enabled[]" value="b">乙</label></div><input type="hidden" name="gateway_order" value="[&quot;a&quot;,&quot;b&quot;]">' );
		$row  = static fn( string $t, string $c, string $y ): string => '<input type="number" name="credit_tiers_threshold[]" value="' . $t . '"><input type="number" name="credit_tiers_cap[]" value="' . $c . '"><select name="credit_tiers_cap_type[]"><option value="fixed"' . ( 'fixed' === $y ? ' selected' : '' ) . '>金額</option><option value="percent"' . ( 'percent' === $y ? ' selected' : '' ) . '>百分比</option></select>';
		$tier = $t_page( $t_sec( 'credit_settings' ), $row( '100', '10', 'fixed' ) . $row( '500', '20', 'percent' ) );
		$sec  = $t_sec( 'credit_settings' );
		$ok   = $t_plan( $t_sec( 'payment_setup' ), $pay, [ 'gateway_order' => [ 'b', 'a' ] ] );
		$more = $t_plan( $sec, $tier, [ 'credit_tiers_threshold[]' => [ '100', '500', '900' ], 'credit_tiers_cap[]' => [ '10', '20', '30' ], 'credit_tiers_cap_type[]' => [ 'fixed', 'percent', 'fixed' ] ] );
		$free = $t_page( $sec, $row( '100', '10', 'fixed' ) . str_replace( '"credit_tiers_cap[]"', '"credit_tiers_cap[]" disabled', $row( '500', '0', 'fixed' ) ) . '<label><input type="checkbox" name="credit_tier_unlimited" value="1" checked>無限制</label>' );
		$last = $t_plan( $sec, $free, [ 'credit_tiers_cap[]' => [ '10', '300' ] ] );
		$bad  = $t_all(
			[
				'換順序'           => ! is_wp_error( $ok ) && [ 'gateway_order' => [ 'b', 'a' ] ] === $ok['changes'],
				'多一個或少一個'   => 'ys_mcp_yscart_bad_value' === $t_code( $t_plan( $t_sec( 'payment_setup' ), $pay, [ 'gateway_order' => [ 'b' ] ] ) ) && 'ys_mcp_yscart_bad_value' === $t_code( $t_plan( $t_sec( 'payment_setup' ), $pay, [ 'gateway_order' => [ 'b', 'a', 'c' ] ] ) ),
				'每一筆都讀到'     => [ '100', '500' ] === $tier['meta']['credit_tiers_threshold[]']['value'] && [ 'fixed', 'percent' ] === $tier['meta']['credit_tiers_cap_type[]']['value'],
				'整組加一筆'       => ! is_wp_error( $more ) && 3 === count( $more['changes']['credit_tiers_cap_type[]'] ),
				'少給一種'         => 'ys_mcp_yscart_bad_value' === $t_code( $t_plan( $sec, $tier, [ 'credit_tiers_threshold[]' => [ '100', '500', '900' ] ] ) ),
				'筆數不同'         => 'ys_mcp_yscart_bad_value' === $t_code( $t_plan( $sec, $tier, [ 'credit_tiers_threshold[]' => [ '100' ], 'credit_tiers_cap[]' => [ '10', '20' ] ] ) ),
				'只改其中一筆的值' => ! is_wp_error( $t_plan( $sec, $tier, [ 'credit_tiers_cap[]' => [ '10', '25' ] ] ) ),
				'最後一階無限制'   => 'ys_mcp_yscart_bad_value' === $t_code( $last ) && false !== strpos( $last->get_error_message(), 'credit_tier_unlimited' ),
				'一起取消無限制'   => ! is_wp_error( $t_plan( $sec, $free, [ 'credit_tiers_cap[]' => [ '10', '300' ], 'credit_tier_unlimited' => false ] ) ),
				'改的是前面那一階' => ! is_wp_error( $t_plan( $sec, $free, [ 'credit_tiers_cap[]' => [ '15', '0' ] ] ) ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $more );
	}
);
$t_pickup = static function () use ( $t_sec, $t_page ): array {
	$row = static fn( string $i, string $name, string $addr ): string => '<label for="n' . $i . '">名稱</label><input type="text" id="n' . $i . '" name="ys_ec_pickup[locations][' . $i . '][name]" value="' . $name . '" required><label for="a' . $i . '">地址</label><input type="text" id="a' . $i . '" name="ys_ec_pickup[locations][' . $i . '][address]" value="' . $addr . '"><label><input type="checkbox" name="ys_ec_pickup[locations][' . $i . '][enabled]" value="1" checked>啟用</label>';
	return $t_page( $t_sec( 'shipping_pickup' ), $row( '0', '本店', '一路 1 號' ) . $row( '1', '二店', '二路 2 號' ) . '<template>' . $row( '__i__', '', '' ) . '</template>' );
};
$t_try(
	'[E4] 新增一列用 new1，必填的要給；刪掉一列要照抄內容；同一列不能又改又刪；沒有的列不能刪',
	static function () use ( $t_pickup, $t_sec, $t_plan, $t_code, $t_all, $t_dump ) {
		$sec  = $t_sec( 'shipping_pickup' );
		$p    = $t_pickup();
		$gone = [ 'row' => 'ys_ec_pickup[locations][1]', 'content' => $p['rows']['ys_ec_pickup[locations][1]'] ];
		$add  = $t_plan( $sec, $p, [ 'ys_ec_pickup[locations][new1][name]' => '三店' ], [] );
		$del  = $t_plan( $sec, $p, [], [], [ $gone ] );
		$bad  = $t_all(
			[
				'新增'             => ! is_wp_error( $add ) && [ 'ys_ec_pickup[locations][new1][name]' => '三店' ] === $add['changes'],
				'少了必填'         => 'ys_mcp_invalid_input' === $t_code( $t_plan( $sec, $p, [ 'ys_ec_pickup[locations][new1][address]' => '三路' ], [] ) ),
				'編號亂寫'         => 'ys_mcp_invalid_input' === $t_code( $t_plan( $sec, $p, [ 'ys_ec_pickup[locations][9][name]' => '三店' ], [] ) ),
				'刪掉'             => ! is_wp_error( $del ) && [ $gone ] === $del['remove'],
				'內容不同不刪'     => 'ys_mcp_yscart_content_changed' === $t_code( $t_plan( $sec, $p, [], [], [ [ 'row' => $gone['row'], 'content' => '別的' ] ] ) ),
				'沒有的列'         => 'ys_mcp_yscart_field_missing' === $t_code( $t_plan( $sec, $p, [], [], [ [ 'row' => 'ys_ec_pickup[locations][7]', 'content' => 'x' ] ] ) ),
				'又改又刪'         => 'ys_mcp_invalid_input' === $t_code( $t_plan( $sec, $p, [ 'ys_ec_pickup[locations][1][name]' => 'x' ], null, [ $gone ] ) ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $add ) . $t_dump( $del );
	}
);
$t_try(
	'[E5] 要另一欄選了什麼才會存的欄位：讀取時就說，開單前擋下並說要一起改哪一格（清空也是）；符合的、一起改的不擋',
	static function () use ( $t_all, $t_sec, $t_page, $t_plan, $t_says, $t_dump ) {
		$pick = static fn( string $name, string $label, string $now, array $of ): string => '<label for="' . $name . '">' . $label . '</label><select id="' . $name . '" name="' . $name . '">' . implode( '', array_map( static fn( $v, $n ): string => '<option value="' . $v . '"' . ( $v === $now ? ' selected' : '' ) . '>' . $n . '</option>', array_keys( $of ), $of ) ) . '</select>';
		$text = static fn( string $name, string $label, string $now = '' ): string => '<label for="' . $name . '">' . $label . '</label><input type="text" id="' . $name . '" name="' . $name . '" value="' . $now . '">';
		$said = static fn( $r ): string => is_wp_error( $r ) && 'ys_mcp_yscart_bad_value' === $r->get_error_code() ? $r->get_error_message() : '';

		$flavor = [ $t_sec( 'flavor_product', '5' ), null ];
		$flavor[1] = $t_page( $flavor[0], $pick( 'ys_flavor_kit[mode]', '口味內容', 'fixed', [ 'choice' => '顧客自選', 'fixed' => '固定內容' ] ) . '<input type="text" name="ys_flavor_kit[groups][0][size_id]" value="1" aria-label="尺寸"><input type="text" name="ys_flavor_kit[items][0][flavor_id]" value="1" aria-label="口味">' );
		$rule   = [ $t_sec( 'credit_rules', '7' ), null ];
		$rule[1] = $t_page( $rule[0], $pick( 'rule_type', '規則類型', 'discount', [ 'earn' => '消費回饋', 'discount' => '折抵規則' ] ) . $text( 'earn_rate', '回饋率' ) . $text( 'discount_rate', '折抵率', '1' ) . $text( 'valid_from', '開始時間' ) . '<label class="form-check-label"><input type="radio" name="schedule_ui_mode" value="always" checked><span class="fw-medium">永久有效</span><span class="d-block small">無時間限制</span></label><label class="form-check-label"><input type="radio" name="schedule_ui_mode" value="scheduled"><span class="fw-medium">限定期間</span><span class="d-block small">設定起訖</span></label>' );
		$sizes  = [ $t_sec( 'flavor_catalog' ), null ];
		$cell   = static fn( string $size, bool $on ): string => '<input type="checkbox" name="ys_flavor_kit[flavors][0][sizes][' . $size . '][on]" value="1"' . ( $on ? ' checked' : '' ) . ' aria-label="尺寸' . $size . '"><input type="text" name="ys_flavor_kit[flavors][0][sizes][' . $size . '][column]" value="" aria-label="總表欄名' . $size . '">';
		$sizes[1] = $t_page( $sizes[0], $cell( 'big', true ) . $cell( 'mid', false ) );
		$find   = [ $t_sec( 'store_search' ), null ];
		$find[1] = $t_page( $find[0], '<label><input type="checkbox" name="ys_ec_search_scopes[]" value="products" checked>商品</label><label><input type="checkbox" name="ys_ec_search_scopes[]" value="custom_posts">自訂文章類型</label><label><input type="checkbox" name="ys_ec_search_custom_post_types[]" value="book">書</label><label><input type="checkbox" name="ys_ec_search_custom_post_types[]" value="film">電影</label>' );
		$try    = static fn( array $of, array $changes ) => $t_plan( $of[0], $of[1], $changes );

		$group = $said( $try( $flavor, [ 'ys_flavor_kit[groups][0][size_id]' => '2' ] ) );
		$earn  = $said( $try( $rule, [ 'earn_rate' => '5' ] ) );
		$from  = $said( $try( $rule, [ 'valid_from' => '2027-01-01T00:00' ] ) );
		$size  = $said( $try( $sizes, [ 'ys_flavor_kit[flavors][0][sizes][mid][column]' => 'M' ] ) );
		$type  = $said( $try( $find, [ 'ys_ec_search_custom_post_types[]' => [ 'book' ] ] ) );
		$note  = static fn( array $of, string $name ): string => (string) ( $of[1]['meta'][ $name ]['note'] ?? '' );
		$bad   = $t_all(
			[
				'整種列'           => $t_says( $group, [ '「尺寸組」的列要「口味內容」是「顧客自選」才會存，現在是「固定內容」', '把 ys_flavor_kit[mode] 改成 choice' ] ),
				'另一種列不擋'     => ! is_wp_error( $try( $flavor, [ 'ys_flavor_kit[items][0][flavor_id]' => '2' ] ) ),
				'單一欄位'         => $t_says( $earn, [ '「回饋率」要「規則類型」是「消費回饋」才會存，現在是「折抵規則」', '把 rule_type 改成 earn', '不是的話，這一欄就不要改' ] ),
				'符合的不擋'       => ! is_wp_error( $try( $rule, [ 'discount_rate' => '2' ] ) ),
				'一起改就好'       => ! is_wp_error( $try( $rule, [ 'earn_rate' => '5', 'rule_type' => 'earn' ] ) ),
				'這次改成別的'     => $t_says( $said( $try( $rule, [ 'discount_rate' => '2', 'rule_type' => 'earn' ] ) ), [ '「折抵率」', '這次送的是「消費回饋」' ] ),
				'清空也不會存'     => $t_says( $said( $try( $rule, [ 'discount_rate' => '', 'rule_type' => 'earn' ] ) ), [ '「折抵率」', '這次送的是「消費回饋」' ] ),
				'單選'             => $t_says( $from, [ '「開始時間」要「', '是「限定期間 設定起訖」才會存', '把 schedule_ui_mode 改成 scheduled' ] ),
				'同一格的開關'     => $t_says( $size, [ '打開才會存，現在是關的', '把 ys_flavor_kit[flavors][0][sizes][mid][on] 改成 true' ] ),
				'別格開著的不擋'   => ! is_wp_error( $try( $sizes, [ 'ys_flavor_kit[flavors][0][sizes][big][column]' => 'L' ] ) ),
				'勾選清單'         => $t_says( $type, [ '勾了「自訂文章類型」才會存，現在沒有勾', '把 custom_posts 加進 ys_ec_search_scopes[]' ] ),
				'一起勾就好'       => ! is_wp_error( $try( $find, [ 'ys_ec_search_custom_post_types[]' => [ 'book' ], 'ys_ec_search_scopes[]' => [ 'products', 'custom_posts' ] ] ) ),
				'讀取時先說'       => $t_says( $note( $rule, 'earn_rate' ), [ '規則類型', '現在是「折抵規則」' ] ) && '' === $note( $rule, 'discount_rate' ) && '' !== $note( $sizes, 'ys_flavor_kit[flavors][0][sizes][mid][column]' ) && '' === $note( $sizes, 'ys_flavor_kit[flavors][0][sizes][big][column]' ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( [ $group, $earn, $from, $size, $type ] );
	}
);
$t_try(
	'[E6] 新增一筆：用空白表單檢查，不用現值；必填沒給的說得出名稱',
	static function () use ( $t_sec, $t_page, $t_plan, $t_code, $t_all, $t_dump ) {
		$sec  = $t_sec( 'credit_rules', 'new' );
		$page = $t_page( $sec, '<label for="n">規則名稱</label><input id="n" name="rule_name" value="" required><label for="r">回饋 %</label><input id="r" type="number" name="rate" value="1" step="0.1">' );
		$ok   = $t_plan( $sec, $page, [ 'rule_name' => '週年慶', 'rate' => '1' ], [] );
		$less = $t_plan( $sec, $page, [ 'rate' => '2' ], [] );
		$bad  = $t_all(
			[
				'收下'     => ! is_wp_error( $ok ) && [ 'rule_name' => '週年慶', 'rate' => '1' ] === $ok['changes'],
				'少了名稱' => 'ys_mcp_invalid_input' === $t_code( $less ) && false !== strpos( $less->get_error_message(), '規則名稱' ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $ok ) . $t_dump( $less );
	}
);

$t_try(
	'[E7] 要一起給才算數的：限定期間沒填日期、關掉無限制沒給上限、沒有範本的生日券天數、重複的順序，開單前就說；一起給的照收',
	static function () use ( $t_all, $t_sec, $t_page, $t_plan, $t_says, $t_dump ) {
		$said = static fn( $r ): string => is_wp_error( $r ) && 'ys_mcp_yscart_bad_value' === $r->get_error_code() ? $r->get_error_message() : '';
		$ok   = static fn( $r ): bool => ! is_wp_error( $r );
		$date = static fn( string $name, string $label, string $now ): string => '<label for="' . $name . '">' . $label . '</label><input type="datetime-local" id="' . $name . '" name="' . $name . '" value="' . $now . '">';
		$mode = static fn( string $now ): string => '<div role="radiogroup" aria-label="排程模式"><label><input type="radio" name="schedule_ui_mode" value="always"' . ( 'always' === $now ? ' checked' : '' ) . '>永久有效</label><label><input type="radio" name="schedule_ui_mode" value="scheduled"' . ( 'scheduled' === $now ? ' checked' : '' ) . '>限定期間</label></div>';
		$rule = $t_sec( 'credit_rules', '7' );
		$free = $t_page( $rule, $mode( 'always' ) . $date( 'valid_from', '開始時間', '' ) . $date( 'valid_to', '結束時間', '' ) . '<input type="text" name="rule_name" value="甲" aria-label="名稱">' );
		$term = $t_page( $rule, $mode( 'scheduled' ) . $date( 'valid_from', '開始時間', '2027-01-01T00:00:00' ) . $date( 'valid_to', '結束時間', '' ) );
		$on   = $said( $t_plan( $rule, $free, [ 'schedule_ui_mode' => 'scheduled' ] ) );
		$gone = $said( $t_plan( $rule, $term, [ 'valid_from' => '' ] ) );
		$both = $t_page( $rule, $mode( 'scheduled' ) . $date( 'valid_from', '開始時間', '2027-01-01T00:00:00' ) . $date( 'valid_to', '結束時間', '2027-02-01T00:00:00' ) );
		$late = $t_plan( $rule, $both, [ 'valid_from' => '' ] );
		$fill = static fn( array $page, array $plan ) => YSCartSettingsForm::fill( clone $page['form'], '', $rule, $plan + [ 'marks' => [] ] );

		$gift = $t_sec( 'store_birthday' );
		$slot = static fn( string $id, string $days ): string => '<select name="birthday_coupon_template_ids[]" aria-label="生日券範本"><option value=""></option>' . implode( '', array_map( static fn( string $v ): string => '<option value="' . $v . '"' . ( $v === $id ? ' selected' : '' ) . '>券' . $v . '</option>', [ '11', '12', '13' ] ) ) . '</select><input type="number" name="birthday_coupon_template_days[]" value="' . $days . '" aria-label="天數">';
		$three = $t_page( $gift, $slot( '11', '30' ) . $slot( '12', '45' ) . $slot( '', '30' ) );
		$ids   = 'birthday_coupon_template_ids[]';
		$days  = 'birthday_coupon_template_days[]';
		$empty = $said( $t_plan( $gift, $three, [ $days => [ '30', '45', '60' ] ] ) );
		$kept  = static fn( string $now ): array => YSCartSettingsForm::compared( 'store_birthday', [ 'changes' => [ $ids => [ '11', '' ], $days => [ '40', '30' ] ], 'expected' => [ $ids => [ '', '' ], $days => [ '30', '30' ] ], 'remove' => [] ], $three, $t_page( $gift, $now ) )['readback'];
		$hole  = $said( $t_plan( $gift, $three, [ $ids => [ '', '12', '' ] ] ) );
		$idle  = $t_page( $gift, $slot( '', '10' ) . $slot( '12', '20' ) . $slot( '', '30' ) ); // 第 1 格的範本停用了：下拉選不到，天數還留著。
		$swap  = $said( $t_plan( $gift, $three, [ $ids => [ '12', '', '' ] ] ) );
		$same  = $t_plan( $gift, $three, [ $ids => [ '13', '12', '' ], $days => [ '30', '45', '30' ] ] );

		$reg  = $t_sec( 'store_registration' );
		$cell = static fn( string $id, string $name, bool $yes, string $no ): string => '<label><input type="checkbox" name="ys_pcg_fields[]" value="' . $id . '"' . ( $yes ? ' checked' : '' ) . '>補填' . $name . '</label><label for="o_' . $id . '">' . $name . '的順序</label><input type="number" id="o_' . $id . '" name="ys_pcg_order_' . $id . '" value="' . $no . '" min="1" max="99">';
		$form = $t_page( $reg, $cell( 'birthday', '生日', true, '1' ) . $cell( 'phone', '手機', true, '2' ) . $cell( 'display_name', '姓名', false, '3' ) );
		$twin = $said( $t_plan( $reg, $form, [ 'ys_pcg_order_birthday' => '2' ] ) );
		$off  = $said( $t_plan( $reg, $form, [ 'ys_pcg_order_display_name' => '1' ] ) );

		$cash = $t_sec( 'credit_settings' );
		$tier = $t_page( $cash, '<select name="credit_redeem_condition" aria-label="折抵條件"><option value="none">無條件</option><option value="min_amount" selected>最低金額</option></select><input type="number" name="credit_tiers_threshold[]" value="500" aria-label="門檻"><input type="number" name="credit_tiers_cap[]" value="0" aria-label="上限"><input type="hidden" name="credit_tiers_cap_type[]" value="fixed"><label><input type="checkbox" name="credit_tier_unlimited" value="1" checked>無限制</label>' );
		$cap  = $said( $t_plan( $cash, $tier, [ 'credit_tier_unlimited' => false ] ) );
		$bad  = $t_all(
			[
				'限定期間沒填日期'   => $t_says( $on, [ '「排程模式」選「限定期間」時', '「開始時間」或「結束時間」', 'valid_from、valid_to', '會改回去' ] ),
				'日期一起給'         => $ok( $t_plan( $rule, $free, [ 'schedule_ui_mode' => 'scheduled', 'valid_to' => '2027-02-01T00:00' ] ) ),
				'把唯一的日期清掉'   => '' !== $gone,
				'改回永久'           => $ok( $t_plan( $rule, $term, [ 'schedule_ui_mode' => 'always' ] ) ),
				'核准後別人清掉另一個' => $ok( $late ) && true === $fill( $both, $late ) && '' !== $said( $fill( $term, $late ) ),
				'別的欄位不受影響'   => $ok( $t_plan( $rule, $free, [ 'rule_name' => '乙' ] ) ),
				'空格的天數'         => $t_says( $empty, [ '第 3 格不會存', '沒有選「生日券範本」', $ids ] ),
				'搬到空的格子'       => $t_says( $said( $t_plan( $gift, $idle, [ $ids => [ '12', '', '' ] ] ) ), [ '第 1 格換成別的了', $days ] ) && $ok( $t_plan( $gift, $idle, [ $ids => [ '12', '', '' ], $days => [ '20', '30', '30' ] ] ) ),
				'新的放進空的格子'   => $ok( $t_plan( $gift, $three, [ $ids => [ '11', '12', '13' ] ] ) ),
				'有範本的天數'       => $ok( $t_plan( $gift, $three, [ $days => [ '30', '60', '30' ] ] ) ),
				'清掉的那一格'       => $t_says( $said( $t_plan( $gift, $three, [ $ids => [ '11', '', '' ], $days => [ '30', '60', '30' ] ] ) ), [ '第 2 格不會存', '填 30' ] ) && $ok( $t_plan( $gift, $three, [ $ids => [ '11', '', '' ], $days => [ '30', '30', '30' ] ] ) ),
				'多留的空格不算不同' => true === $kept( $slot( '11', '40' ) . $slot( '', '30' ) . $slot( '', '30' ) )['verified'] && true === $kept( $slot( '11', '40' ) )['verified'],
				'真的不同照樣說'     => [ $ids ] === $kept( $slot( '11', '40' ) . $slot( '12', '30' ) )['differs'] && [ $days ] === $kept( $slot( '11', '45' ) . $slot( '', '30' ) . $slot( '', '30' ) )['differs'],
				'前面空一格'         => $t_says( $hole, [ '前面空了一格', '往前移', $ids, $days ] ),
				'停用的範本占著前面' => $t_says( $said( $t_plan( $gift, $idle, [ $days => [ '10', '25', '30' ] ] ) ), [ '前面空了一格', $ids, $days ] ) && $ok( $t_plan( $gift, $idle, [ $ids => [ '12', '', '' ], $days => [ '25', '30', '30' ] ] ) ),
				'移好的樣子'         => $ok( $t_plan( $gift, $three, [ $ids => [ '12', '', '' ], $days => [ '45', '30', '30' ] ] ) ),
				'只換範本沒給天數'   => $t_says( $swap, [ '第 1 格換成別的了', '不會跟著搬', $days, '照抄現在的值' ] ) && '' !== $said( $t_plan( $gift, $three, [ $ids => [ '12', '11', '' ] ] ) ),
				'天數照抄現在的值'   => $ok( $same ) && [ $ids ] === array_keys( $same['changes'] ) && true === YSCartSettingsForm::fill( clone $three['form'], '', $gift, $same + [ 'marks' => YSCartRowMarks::wanted( $same ) ] ),
				'空格選一張、拿掉最後一張' => $ok( $t_plan( $gift, $three, [ $ids => [ '11', '12', '13' ] ] ) ) && $ok( $t_plan( $gift, $t_page( $gift, $slot( '11', '45' ) . $slot( '12', '30' ) . $slot( '', '30' ) ), [ $ids => [ '11', '', '' ] ] ) ),
				'順序重複'           => $t_says( $twin, [ '1 到 2、不重複', '「生日的順序」2', '「手機的順序」2' ] ),
				'對調'               => $ok( $t_plan( $reg, $form, [ 'ys_pcg_order_birthday' => '2', 'ys_pcg_order_phone' => '1' ] ) ),
				'沒勾的欄位'         => $t_says( $off, [ '「姓名的順序」不會存', '沒有勾', 'ys_pcg_fields[]' ] ),
				'勾選和順序一起給'   => $ok( $t_plan( $reg, $form, [ 'ys_pcg_fields[]' => [ 'birthday', 'phone', 'display_name' ], 'ys_pcg_order_display_name' => '1', 'ys_pcg_order_birthday' => '2', 'ys_pcg_order_phone' => '3' ] ) ),
				'只勾一個'           => $t_says( $said( $t_plan( $reg, $form, [ 'ys_pcg_fields[]' => [ 'phone' ], 'ys_pcg_order_phone' => '3' ] ) ), [ '只勾了一個欄位', '固定是 1' ] ) && $ok( $t_plan( $reg, $form, [ 'ys_pcg_fields[]' => [ 'phone' ], 'ys_pcg_order_phone' => '1' ] ) ),
				'只改勾選'           => $ok( $t_plan( $reg, $form, [ 'ys_pcg_fields[]' => [ 'phone' ] ] ) ),
				'關掉無限制'         => $t_says( $cap, [ '關掉「無限制」時', '大於 0', '0 就是不限', 'credit_tiers_cap[]' ] ),
				'上限一起給'         => $ok( $t_plan( $cash, $tier, [ 'credit_tier_unlimited' => false, 'credit_tiers_cap[]' => [ '300' ] ] ) ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( [ $on, $gone, $empty, $hole, $swap, $twin, $off, $cap ] );
	}
);

// ═══════════════ F 核准單 ═══════════════

$t_try(
	'[F1] 核准單寫後台看得到的名稱與選項：開關寫開或關，下拉寫選項名稱，空的寫（空白）；附上欄位的說明',
	static function () use ( $t_sec, $t_page, $t_plan, $t_row, $t_all, $t_json ) {
		$sec  = $t_sec( 'store_general' );
		$page = $t_page( $sec, '<div class="ysca-field"><label class="ysca-field__label" for="n">商店名稱</label><input id="n" name="shop_name" value="小店"><p class="ysca-field__hint">會印在信件最上面。</p></div><div class="ysca-field"><span class="ysca-field__label">稅額顯示</span><label><input type="checkbox" name="show_tax" value="1">啟用</label></div><label>幣別<select name="cur"><option value="TWD" selected>新台幣</option><option value="USD">美元</option></select></label>' );
		$card = YSCartSettingsCard::build( $t_plan( $sec, $page, [ 'shop_name' => '', 'show_tax' => true, 'cur' => 'USD' ] ) );
		$bad  = $t_all(
			[
				'摘要' => '修改「商店設定：general」：商店名稱、稅額顯示、幣別' === $card['summary'],
				'名稱' => '小店 → （空白）' === $t_row( $card, '商店名稱' ),
				'開關' => '關 → 開' === $t_row( $card, '稅額顯示' ),
				'選項' => '新台幣 → 美元' === $t_row( $card, '幣別' ),
				'說明' => in_array( '商店名稱：會印在信件最上面。', $card['notes'], true ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $card );
	}
);
$t_try(
	'[F2] 換順序只寫真的搬動的；勾選清單寫多出與少掉的；長文字只寫不同的地方',
	static function () use ( $t_all, $t_json ) {
		$names = [ 'a' => '甲', 'b' => '乙', 'c' => '丙', 'd' => '丁' ];
		$move  = YSCartSettingsCard::change( [ 'kind' => 'order', 'names' => $names ], [ 'a', 'b', 'c', 'd' ], [ 'd', 'a', 'b', 'c' ] );
		$pick  = YSCartSettingsCard::change( [ 'kind' => 'checkbox_group', 'names' => $names ], [ 'a', 'b' ], [ 'b', 'c' ] );
		$none  = YSCartSettingsCard::change( [ 'kind' => 'checkbox_group', 'names' => $names ], [ 'a' ], [] );
		$long  = str_repeat( '一二三四五六七八九十', 60 );
		$text  = YSCartSettingsCard::change( [ 'kind' => 'textarea', 'names' => [] ], $long . '舊的' . $long, $long . '新的' . $long );
		$bad   = $t_all(
			[
				'只有丁搬動' => '丁：第 4 個 → 第 1 個' === $move,
				'多出與少掉' => "多出：丙\n少掉：甲" === $pick,
				'一個都沒有' => false !== strpos( $none, '改完一個都沒有' ),
				'長文字'     => mb_strlen( $text ) < 200 && false !== strpos( $text, '舊的' ) && false !== strpos( $text, '新的' ) && false !== strpos( $text, '…' ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $move, $pick, $none, mb_substr( $text, 0, 300 ) ] );
	}
);
$t_try(
	'[F3] 新增的列寫出每一格，沒給的寫預設；刪掉的列是紅字、寫出內容；新增一筆列出預先填好的欄位',
	static function () use ( $t_pickup, $t_sec, $t_page, $t_plan, $t_row, $t_all, $t_json ) {
		$sec  = $t_sec( 'shipping_pickup' );
		$p    = $t_pickup();
		$gone = [ 'row' => 'ys_ec_pickup[locations][1]', 'content' => $p['rows']['ys_ec_pickup[locations][1]'] ];
		$card = YSCartSettingsCard::build( $t_plan( $sec, $p, [ 'ys_ec_pickup[locations][new1][name]' => '三店' ], [], [ $gone ] ) );
		$tone = array_column( $card['rows'], 'tone', 'label' );
		$new  = $t_sec( 'credit_rules', 'new' );
		$rule = YSCartSettingsCard::build( $t_plan( $new, $t_page( $new, '<label for="n">規則名稱</label><input id="n" name="rule_name" value="" required><label for="r">回饋 %</label><input id="r" type="number" name="rate" value="1">' ), [ 'rule_name' => '週年慶' ], [] ) );
		$bad  = $t_all(
			[
				'新增的列'     => 1 === preg_match( '/名稱：三店.*啟用 開/su', $t_row( $card, '新增自取地點' ) ),
				'刪掉的列'     => 'danger' === ( $tone['刪掉自取地點'] ?? '' ) && false !== strpos( $t_row( $card, '刪掉自取地點' ), '二店' ),
				'新的一筆'     => 0 === strpos( $rule['summary'], '新增一筆「' ) && '週年慶' === $t_row( $rule, '規則名稱' ),
				'預先填好的'   => '回饋 %：1' === $t_row( $rule, '其他欄位（預先填好的）' ),
				'已有資料的話不說' => [] === array_filter( $rule['warnings'], static fn( string $w ): bool => false !== mb_strpos( $w, '小店' ) ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $card, $rule ] );
	}
);

// ═══════════════ G 會怎樣 ═══════════════

$t_try(
	'[G1] 後果只寫從前後值看不出來的：正式環境會真的扣款、關掉紀錄、開立方式；一般文字欄不寫',
	static function () use ( $t_all, $t_json ) {
		$say = static fn( string $key, string $name, $new, $old, array $m = [] ): string => implode( ' ', YSCartSettingsImpact::lines( $key, [ $name => $new ], [ $name => $old ], [ $name => $m + [ 'label' => '欄位', 'kind' => is_bool( $new ) ? 'checkbox' : 'text', 'names' => [] ] ] ) );
		$got = [
			'PayUni 改正式'       => $say( 'payuni', 'payuni_test_mode', false, true ),
			'PayUni 改測試'       => $say( 'payuni', 'payuni_test_mode', true, false ),
			'關掉日誌'            => $say( 'store_advanced', 'log_enabled', false, true ),
			'自動開立'            => $say( 'invoice_settings', 'mode', 'auto', 'manual' ),
			'一種付款都沒有'      => $say( 'payment_setup', 'gateway_enabled[]', [], [ 'a' ], [ 'kind' => 'checkbox_group' ] ),
			'天數變少'            => $say( 'store_advanced', 'log_retention_days', '7', '30' ),
			'天數變多'            => $say( 'store_advanced', 'log_retention_days', '60', '30' ),
			'商店名稱'            => $say( 'store_general', 'shop_name', 'a', 'b' ),
			'通知來源填了'        => $say( 'tappay_payment', 'ys_tappay_notify_ips', '203.0.113.5', '' ),
			'通知來源清空'        => $say( 'tappay_payment', 'ys_tappay_notify_ips', '', '203.0.113.5' ),
			'付款方式名稱'        => $say( 'newebpay', 'ys_ec_newebpay_installment_enabled', true, false, [ 'label' => '啟用信用卡分期' ] ),
			'新增時不講已有的'    => implode( ' ', YSCartSettingsImpact::lines( 'affiliate_tier', [ 'commission_pct' => '5' ], [], [ 'commission_pct' => [ 'label' => '佣金', 'kind' => 'text', 'names' => [] ] ], true ) ),
		];
		$bad = $t_all(
			[
				'正式'           => false !== mb_strpos( $got['PayUni 改正式'], '真的扣款' ),
				'測試'           => false !== mb_strpos( $got['PayUni 改測試'], '不會真的收到錢' ),
				'日誌'           => '' !== $got['關掉日誌'],
				'發票'           => false !== mb_strpos( $got['自動開立'], '自動開立發票' ),
				'付款'           => false !== mb_strpos( $got['一種付款都沒有'], '不能結帳' ),
				'天數變少才說'   => '' !== $got['天數變少'] && '' === $got['天數變多'],
				'一般文字不說'   => '' === $got['商店名稱'],
				'通知來源'       => false !== mb_strpos( $got['通知來源填了'], '會被擋下' ) && '' === $got['通知來源清空'],
				'名稱不帶啟用'   => 1 === preg_match( '/^結帳頁會多出：信用卡分期。/u', $got['付款方式名稱'] ),
				'新增時不講已有的' => '' === $got['新增時不講已有的'],
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $got );
	}
);
$t_try(
	'[G2] 規則的欄位名對得到總表的區塊，而且每一條都是完整的一句',
	static function () use ( $t_defs ) {
		$rules = ( new \ReflectionClassConstant( YSCartSettingsImpact::class, 'RULES' ) )->getValue();
		$known = array_merge( array_keys( $t_defs ), array_map( static fn( string $t ): string => 'store_' . $t, array_merge( YSCartSettingsMap::STORE_TABS, [ 'meian', 'registration', 'readiness' ] ) ) );
		foreach ( $rules as $keys => $list ) {
			$lost = array_diff( explode( '|', $keys ), $known );
			if ( [] !== $lost ) {
				return '沒有這個區塊：' . implode( '、', $lost );
			}
			foreach ( $list as $rule ) {
				if ( false === @preg_match( $rule[0], '' ) || 1 !== preg_match( '/^(any|on|off|live|test|less|more|none|empty|filled|=.+)$/', $rule[1] ) || 1 !== preg_match( '/。$/u', $rule[2] ) || ! in_array( $rule[3] ?? '', [ '', 'old' ], true ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					return "{$keys} 的規則不完整：" . implode( '｜', $rule );
				}
			}
		}
		return true;
	}
);
$t_try(
	'[G3] 供應商自己的「啟用」關著時，存這一頁會整個關掉：核准單要說',
	static function () use ( $t_sec, $t_page, $t_plan, $t_json ) {
		$sec  = $t_sec( 'smilepay' );
		$page = $t_page( $sec, '<label><input type="checkbox" name="ys_ec_smilepay_enabled" value="1">啟用供應商</label><label for="d">備註</label><input id="d" name="note" value="a">' );
		$card = YSCartSettingsCard::build( $t_plan( $sec, $page, [ 'note' => 'b' ] ) );
		return false !== mb_strpos( implode( ' ', $card['warnings'] ), '這一家會整個關掉' ) ? true : $t_json( $card );
	}
);

// ═══════════════ H 填表與讀回 ═══════════════

$t_try(
	'[H1] 送出前照當下的表單再核一次：現值變了不送、欄位不見了不送；對的填進去',
	static function () use ( $t_general, $t_sec, $t_plan, $t_code, $t_all, $t_dump ) {
		$sec  = $t_sec( 'store_general' );
		$page = $t_general();
		$plan = $t_plan( $sec, $page, [ 'shop_name' => '小店二', 'show_tax' => true ] );
		$live = $t_general();
		$ok   = YSCartSettingsForm::fill( $live['form'], $live['html'], $sec, $plan );
		$sent = [];
		foreach ( $live['form']->pairs() as [ $name, $value ] ) {
			$sent[ $name ] = $value;
		}
		$moved = $t_general();
		$moved['form']->set( 'shop_name', '別人改的' );
		$why = YSCartSettingsForm::fill( $moved['form'], $moved['html'], $sec, $plan );
		$bad = $t_all(
			[
				'填進去'       => true === $ok && '小店二' === ( $sent['shop_name'] ?? '' ) && '1' === ( $sent['show_tax'] ?? '' ) && '3' === ( $sent['hold_days'] ?? '' ),
				'現值不同不送' => 'ys_mcp_yscart_content_changed' === $t_code( $why ) && false !== mb_strpos( $why->get_error_message(), '別人改的' ),
				'欄位不見'     => 'ys_mcp_yscart_content_changed' === $t_code( YSCartSettingsForm::fill( $live['form'], $live['html'], $sec, [ 'changes' => [ 'gone' => '1' ], 'expected' => [ 'gone' => '0' ], 'remove' => [] ] ) ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $ok ) . $t_dump( $why );
	}
);
$t_try(
	'[H2] 讀回比對：每一欄存成什麼；順序不同算沒存好；新的一列用內容找，刪掉的列數得出來；發票選「自動」後頁面顯示實際的那一家，不算沒存',
	static function () use ( $t_pickup, $t_sec, $t_page, $t_plan, $t_all, $t_json ) {
		$sec  = $t_sec( 'shipping_pickup' );
		$was  = $t_pickup();
		$gone = [ 'row' => 'ys_ec_pickup[locations][1]', 'content' => $was['rows']['ys_ec_pickup[locations][1]'] ];
		$plan = $t_plan( $sec, $was, [ 'ys_ec_pickup[locations][new1][name]' => '三店', 'ys_ec_pickup[locations][new1][address]' => '三路' ], [], [ $gone ] );
		$row  = static fn( string $i, string $name, string $addr ): string => '<input type="text" name="ys_ec_pickup[locations][' . $i . '][name]" value="' . $name . '" aria-label="名稱"><input type="text" name="ys_ec_pickup[locations][' . $i . '][address]" value="' . $addr . '"><input type="checkbox" name="ys_ec_pickup[locations][' . $i . '][enabled]" value="1" checked>';
		$now  = $t_page( $sec, $row( '0', '本店', '一路 1 號' ) . $row( '1', '三店', '三路' ) . '<template>' . $row( '__i__', '', '' ) . '</template>' );
		$good = YSCartSettingsForm::compared( 'shipping_pickup', $plan, $was, $now );
		$miss = YSCartSettingsForm::compared( 'shipping_pickup', $plan, $was, $was );
		$pay  = static fn( string $order ): array => $t_page( $t_sec( 'payment_setup' ), '<label><input type="checkbox" name="gateway_enabled[]" value="a" checked>甲</label><label><input type="checkbox" name="gateway_enabled[]" value="b">乙</label><input type="hidden" name="gateway_order" value="' . htmlspecialchars( $order ) . '">' );
		$move = [ 'changes' => [ 'gateway_order' => [ 'b', 'a' ] ], 'expected' => [ 'gateway_order' => [ 'a', 'b' ] ], 'remove' => [] ];
		$kept = YSCartSettingsForm::compared( 'payment_setup', $move, $pay( '["a","b"]' ), $pay( '["a","b"]' ) );
		$who  = $t_page( $t_sec( 'invoice_settings' ), '<label for="p">作用中供應商</label><select id="p" name="active_provider"><option value="">自動</option><option value="amego" selected>光賀</option><option value="other">別家</option></select>' );
		$auto = static fn( string $to ): array => YSCartSettingsForm::compared( 'invoice_settings', [ 'changes' => [ 'active_provider' => $to ], 'expected' => [ 'active_provider' => 'amego' ], 'remove' => [] ], $who, $who );
		$bad  = $t_all(
			[
				'存好了'         => true === $good['readback']['verified'] && [] === $good['readback']['differs'] && ! isset( $good['readback']['unread'] ),
				'新的一列'       => '三店' === ( $good['readback']['stored']['ys_ec_pickup[locations][new1][name]'] ?? '' ),
				'沒有存進去'     => [] !== ( $miss['readback']['unread'] ?? [] ) && [] !== $miss['readback']['differs'],
				'順序沒有換'     => false === $kept['readback']['verified'] && [ 'gateway_order' ] === $kept['readback']['differs'],
				'發票選自動'     => [ 'active_provider' ] === ( $auto( '' )['readback']['blind'] ?? [] ) && [] === $auto( '' )['readback']['differs'],
				'發票選別家沒存' => [ 'active_provider' ] === $auto( 'other' )['readback']['differs'],
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $good, $miss, $kept ] );
	}
);
/** 自取地點那一頁：[ 名稱, 啟用 ] 各一列。 */
$t_shops = static function ( array $shops ) use ( $t_sec, $t_page ): array {
	$out = '';
	foreach ( $shops as $i => [ $name, $on ] ) {
		$out .= '<input type="text" name="ys_ec_pickup[locations][' . $i . '][name]" value="' . $name . '" aria-label="名稱"><input type="checkbox" name="ys_ec_pickup[locations][' . $i . '][enabled]" value="1"' . ( $on ? ' checked' : '' ) . ' aria-label="啟用">';
	}
	return $t_page( $t_sec( 'shipping_pickup' ), $out );
};
$t_try(
	'[H4] 用第幾筆當編號的列：核准後前面刪掉一列、換了順序、那一列被改過，都不送；別列被改不影響；核准單沒有記的不送',
	static function () use ( $t_shops, $t_sec, $t_page, $t_plan, $t_code, $t_says, $t_all, $t_dump ) {
		$sec  = $t_sec( 'shipping_pickup' );
		$was  = $t_shops( [ [ '甲店', true ], [ '乙店', true ], [ '丙店', true ] ] );
		$off  = 'ys_ec_pickup[locations][1][enabled]';
		$mark = static fn( array $plan ): array => $plan + [ 'marks' => YSCartRowMarks::wanted( $plan ) ];
		$send = static function ( array $page, array $plan, ?array $in = null ) use ( $sec ) {
			$ok = YSCartSettingsForm::fill( $page['form'], $page['html'], $in ?? $sec, $plan );
			return is_wp_error( $ok ) ? $ok : array_column( $page['form']->pairs(), 1, 0 );
		};
		$edit  = $mark( $t_plan( $sec, $was, [ $off => false ] ) );
		$same  = $send( $t_shops( [ [ '甲店', true ], [ '乙店', true ], [ '丙店', true ] ] ), $edit );
		$other = $send( $t_shops( [ [ '甲店改名', false ], [ '乙店', true ], [ '丙店', true ] ] ), $edit );
		$shift = $send( $t_shops( [ [ '乙店', true ], [ '丙店', true ] ] ), $edit );
		$swap  = $send( $t_shops( [ [ '乙店', true ], [ '甲店', true ], [ '丙店', true ] ] ), $edit );
		$name  = $send( $t_shops( [ [ '甲店', true ], [ '乙店改名', true ], [ '丙店', true ] ] ), $edit );
		$none  = $send( $t_shops( [ [ '甲店', true ], [ '乙店', true ], [ '丙店', true ] ] ), [ 'marks' => [] ] + $edit );
		// 刪一列：rows 只寫前 400 個字，後面不同的也要看得出來。
		$long  = str_repeat( '長', 420 );
		$rows  = $t_shops( [ [ $long . '甲', true ], [ $long . '乙', true ] ] );
		$first = 'ys_ec_pickup[locations][0]';
		$drop  = $mark( $t_plan( $sec, $rows, [], [], [ [ 'row' => $first, 'content' => $rows['rows'][ $first ] ] ] ) );
		$gone  = $send( $t_shops( [ [ $long . '甲', true ], [ $long . '乙', true ] ] ), $drop );
		$wrong = $send( $t_shops( [ [ $long . '乙', true ] ] ), $drop );
		// 捐贈碼：代號就是第幾筆。
		$code  = $t_sec( 'donate_codes', '1' );
		$one   = static fn( string $no, string $who ): array => $t_page( $code, '<input type="hidden" name="idx" value="1"><label for="c">捐贈碼</label><input id="c" name="code" value="' . $no . '"><label for="n">名稱</label><input id="n" name="name" value="' . $who . '"><label><input type="checkbox" name="enabled" value="1" checked>啟用</label>' );
		$stop  = $mark( $t_plan( $code, $one( '25885', '伊甸' ), [ 'enabled' => false ] ) );
		$fine  = $send( $one( '25885', '伊甸' ), $stop, $code );
		$moved = $send( $one( '919', '創世' ), $stop, $code );
		$bad   = $t_all(
			[
				'一樣的照送'     => is_array( $same ) && ! isset( $same[ $off ] ) && isset( $same['ys_ec_pickup[locations][2][enabled]'] ),
				'別列改了照送'   => is_array( $other ) && ! isset( $other[ $off ] ),
				'前面刪掉一列'   => 'ys_mcp_yscart_content_changed' === $t_code( $shift ) && $t_says( $shift->get_error_message(), [ '內容跟送核准的時候不一樣', '沒有送出', '丙店', '重新送核准' ] ),
				'換了順序'       => 'ys_mcp_yscart_content_changed' === $t_code( $swap ) && $t_says( $swap->get_error_message(), [ '甲店' ] ),
				'那一列被改過'   => 'ys_mcp_yscart_content_changed' === $t_code( $name ),
				'核准單沒有記'   => 'ys_mcp_yscart_content_changed' === $t_code( $none ) && $t_says( $none->get_error_message(), [ '沒有記下' ] ),
				'刪一列'         => is_array( $gone ) && ! isset( $gone[ $first . '[name]' ] ) && isset( $gone['ys_ec_pickup[locations][1][name]'] ),
				'刪的不是那一列' => 'ys_mcp_yscart_content_changed' === $t_code( $wrong ),
				'捐贈碼'         => is_array( $fine ) && ! isset( $fine['enabled'] ) && '25885' === $fine['code'],
				'捐贈碼換了一筆' => 'ys_mcp_yscart_content_changed' === $t_code( $moved ) && $t_says( $moved->get_error_message(), [ '創世' ] ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $same ) . $t_dump( $other ) . $t_dump( $shift ) . $t_dump( $swap ) . $t_dump( $none ) . $t_dump( $wrong ) . $t_dump( $fine ) . $t_dump( $moved );
	}
);
$t_try(
	'[H5] 讀回比對：同一次刪掉前面一列，改的那一列照內容找到新的位置；沒有存進去的不拿別列充數',
	static function () use ( $t_shops, $t_sec, $t_plan, $t_all, $t_json ) {
		$sec  = $t_sec( 'shipping_pickup' );
		$cell = static fn( int $i ): string => 'ys_ec_pickup[locations][' . $i . '][enabled]';
		$was  = $t_shops( [ [ '甲店', true ], [ '乙店', true ], [ '丙店', true ] ] );
		$plan = $t_plan( $sec, $was, [ $cell( 1 ) => false ], null, [ [ 'row' => 'ys_ec_pickup[locations][0]', 'content' => $was['rows']['ys_ec_pickup[locations][0]'] ] ] );
		$good = YSCartSettingsForm::compared( 'shipping_pickup', $plan, $was, $t_shops( [ [ '乙店', false ], [ '丙店', true ] ] ) );
		$kept = YSCartSettingsForm::compared( 'shipping_pickup', $plan, $was, $t_shops( [ [ '乙店', true ], [ '丙店', true ] ] ) );
		$twin = $t_shops( [ [ '甲店', true ], [ '乙店', true ], [ '乙店', false ] ] );
		$lost = YSCartSettingsForm::compared( 'shipping_pickup', $t_plan( $sec, $twin, [ $cell( 1 ) => false ] ), $twin, $twin );
		$pair = $t_shops( [ [ '甲店', true ], [ '乙店', true ], [ '乙店', true ] ] );
		$half = YSCartSettingsForm::compared( 'shipping_pickup', $t_plan( $sec, $pair, [ $cell( 1 ) => false, $cell( 2 ) => false ] ), $pair, $t_shops( [ [ '甲店', true ], [ '乙店', true ], [ '乙店', false ] ] ) );
		$bad  = $t_all(
			[
				'找到新的位置'   => true === $good['readback']['verified'] && false === $good['readback']['stored'][ $cell( 1 ) ],
				'沒有存進去'     => false === $kept['readback']['verified'],
				'別列一樣不算'   => false === $lost['readback']['verified'] && [ $cell( 1 ) ] === $lost['readback']['differs'],
				'兩列只存了一列' => [ $cell( 1 ) ] === $half['readback']['differs'],
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $good, $kept, $lost, $half ] );
	}
);
$t_try(
	'[H7] 第幾筆配第幾筆的清單（購物金階梯）：只改一格，別人改了同一組的另一格也不送；別的欄位被改不影響',
	static function () use ( $t_sec, $t_page, $t_plan, $t_code, $t_says, $t_all, $t_dump ) {
		$sec  = $t_sec( 'credit_settings' );
		$page = static function ( array $tiers, bool $free = false, string $other = '1' ) use ( $sec, $t_page ): array {
			$out = '<label for="cond">折抵條件</label><select id="cond" name="credit_redeem_condition"><option value="none">無條件</option><option value="min_amount" selected>達到最低金額</option></select><label for="o">其他</label><input id="o" name="credit_other" value="' . $other . '">';
			foreach ( $tiers as [ $from, $cap, $type ] ) {
				$out .= '<input type="number" name="credit_tiers_threshold[]" value="' . $from . '" aria-label="門檻"><input type="number" name="credit_tiers_cap[]" value="' . $cap . '" aria-label="上限"><select name="credit_tiers_cap_type[]" aria-label="上限類型"><option value="fixed"' . ( 'fixed' === $type ? ' selected' : '' ) . '>固定金額</option><option value="percent"' . ( 'percent' === $type ? ' selected' : '' ) . '>百分比</option></select>';
			}
			return $t_page( $sec, $out . '<label><input type="checkbox" name="credit_tier_unlimited" value="1"' . ( $free ? ' checked' : '' ) . '>無限制</label>' );
		};
		$two  = [ [ '500', '50', 'fixed' ], [ '1000', '80', 'fixed' ] ];
		$plan = $t_plan( $sec, $page( $two ), [ 'credit_tiers_cap_type[]' => [ 'percent', 'fixed' ] ] );
		$plan = is_wp_error( $plan ) ? $plan : $plan + [ 'marks' => YSCartRowMarks::wanted( $plan ) ];
		if ( is_wp_error( $plan ) ) {
			return $t_dump( $plan );
		}
		$send = static function ( array $now, array $plan ) use ( $sec ) {
			$ok = YSCartSettingsForm::fill( $now['form'], $now['html'], $sec, $plan );
			return is_wp_error( $ok ) ? $ok : array_values( array_filter( $now['form']->pairs(), static fn( array $pair ): bool => 0 === strpos( $pair[0], 'credit_tier' ) ) );
		};
		$same = $send( $page( $two ), $plan );
		$cap  = $send( $page( [ [ '500', '500', 'fixed' ], $two[1] ] ), $plan );
		$from = $send( $page( [ [ '800', '50', 'fixed' ], $two[1] ] ), $plan );
		$free = $send( $page( $two, true ), $plan );
		$more = $send( $page( $two, false, '2' ), $plan );
		$solo = $t_plan( $sec, $page( $two ), [ 'credit_other' => '3' ] );
		$solo = is_wp_error( $solo ) ? $solo : $solo + [ 'marks' => YSCartRowMarks::wanted( $solo ) ];
		$free2 = is_wp_error( $solo ) ? $solo : $send( $page( [ [ '900', '90', 'fixed' ] ] ), $solo );
		$bad  = $t_all(
			[
				'記整組'           => [ 'credit_tiers_threshold[]' ] === array_keys( $plan['marks'] ),
				'一樣的照送'       => is_array( $same ) && [ 'credit_tiers_cap_type[]', 'percent' ] === $same[2] && [ 'credit_tiers_cap[]', '50' ] === $same[1],
				'別人改了上限'     => 'ys_mcp_yscart_content_changed' === $t_code( $cap ) && $t_says( $cap->get_error_message(), [ '這一組現在是', '500、80', '重新送核准' ] ),
				'別人改了門檻'     => 'ys_mcp_yscart_content_changed' === $t_code( $from ),
				'別人勾了無限制'   => 'ys_mcp_yscart_content_changed' === $t_code( $free ),
				'別的欄位改了照送' => is_array( $more ),
				'沒改這一組不比'   => ! is_wp_error( $solo ) && [] === $solo['marks'] && is_array( $free2 ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $same ) . $t_dump( $cap ) . $t_dump( $from ) . $t_dump( $free ) . $t_dump( $more ) . $t_dump( $solo );
	}
);
$t_try(
	'[H6] 優惠的階梯規則也用第幾列當編號：讀的時候記下每一列，前面刪掉一列、那一列改過就不送；新的一列、沒有編號的欄位不受影響',
	static function () use ( $t_code, $t_all, $t_dump ) {
		$sec   = YSCartRecordTools::section( 'discount', 7 );
		$form  = static function ( array $rules ): YSCartForm {
			$html = '<input name="title" value="滿額折">';
			foreach ( $rules as $i => [ $from, $off ] ) {
				$html .= '<input type="number" name="rules[' . $i . '][threshold_amount]" value="' . $from . '"><input type="number" name="rules[' . $i . '][discount_value]" value="' . $off . '">';
			}
			return YSCartForm::from_html( '<!DOCTYPE html><html><body><form id="ys-ec-discount-form" method="post" action="https://shop.example.test/wp-admin/admin.php?page=x">' . $html . '</form></body></html>', 'https://shop.example.test/wp-admin/admin.php?page=x', [ 'id' => 'ys-ec-discount-form' ] );
		};
		$three = [ [ 500, 50 ], [ 1000, 50 ], [ 2000, 50 ] ];
		$kept  = YSCartFormMemo::remember_rows( $sec, $form( $three ) );
		$marks = YSCartFormMemo::rows( $sec );
		$other = YSCartFormMemo::rows( YSCartRecordTools::section( 'discount', 8 ) );
		YSCartFormMemo::remember_rows( YSCartRecordTools::section( 'coupon', 7 ), $form( [] ) );
		$plan  = static function ( array $names ) use ( $sec, $marks ): array {
			$out = [ 'section' => $sec, 'changes' => array_fill_keys( $names, 80 ), 'remove' => [], 'memo' => [ 'marks' => $marks, 'fields' => array_fill_keys( $names, true ) ] ];
			return $out + [ 'marks' => YSCartRowMarks::wanted( $out ) ];
		};
		$send  = static function ( array $rules, array $plan ) use ( $sec, $form, $t_code ): string {
			$now = $form( $rules );
			return $t_code( YSCartRowMarks::error( $now, $sec, $plan, [ 'meta' => array_fill_keys( $now->names(), true ), 'rows' => [] ] ) );
		};
		$edit  = $plan( [ 'rules[1][discount_value]' ] ); // 三條的折扣都是 50，只比這一格看不出來換了一條。
		$bad   = $t_all(
			[
				'記了三列'       => true === $kept && [ 'rules[0]', 'rules[1]', 'rules[2]' ] === array_keys( (array) $marks ),
				'別筆沒有讀過'   => null === $other,
				'讀過但沒有列'   => [] === YSCartFormMemo::rows( YSCartRecordTools::section( 'coupon', 7 ) ),
				'只帶要改的'     => [ 'rules[1]' ] === array_keys( $edit['marks'] ),
				'一樣的照送'     => '' === $send( $three, $edit ),
				'別條改了照送'   => '' === $send( [ [ 600, 60 ], [ 1000, 50 ], [ 2000, 50 ] ], $edit ),
				'前面刪掉一條'   => 'ys_mcp_yscart_content_changed' === $send( [ [ 1000, 50 ], [ 2000, 50 ] ], $edit ),
				'門檻被改過'     => 'ys_mcp_yscart_content_changed' === $send( [ [ 500, 50 ], [ 1200, 50 ], [ 2000, 50 ] ], $edit ),
				'那一列不見了'   => 'ys_mcp_yscart_content_changed' === $send( [ [ 1000, 50 ], [ 2000, 50 ] ], $plan( [ 'rules[2][discount_value]' ] ) ) && 'ys_mcp_yscart_content_changed' === $send( [], $edit ),
				'新的一條'       => [] === $plan( [ 'rules[new1][discount_value]' ] )['marks'] && '' === $send( $three, $plan( [ 'rules[new1][discount_value]' ] ) ),
				'沒有編號的欄位' => [] === $plan( [ 'title' ] )['marks'] && '' === $send( [ [ 1000, 50 ] ], $plan( [ 'title' ] ) ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $marks ) . $t_dump( $edit );
	}
);
$t_try(
	'[H3] 結果怎麼說：全部存好、存成別的值、一欄沒收、整個被拒（帶原因）',
	static function () use ( $t_all, $t_code, $t_dump ) {
		$say  = static fn( array $stored, array $notices, array $more = [] ) => YSCartFormOps::settled( [ 'readback' => [ 'stored' => $stored ] + $more, 'notices' => $notices, 'code' => 200 ], [ 'a' => '2', 'b' => 'y' ], [ 'a' => '1', 'b' => 'x' ], '儲存「測試」', '請重讀。' );
		$ok   = [ [ 'tone' => 'success', 'text' => '設定已儲存。' ] ];
		$red  = [ [ 'tone' => 'danger', 'text' => '請修正標示的欄位' ], [ 'tone' => 'danger', 'text' => '正式環境要填代號。' ] ];
		$all  = $say( [ 'a' => '2', 'b' => 'y' ], $ok );
		$part = $say( [ 'a' => '2', 'b' => 'x' ], $ok );
		$else = $say( [ 'a' => '2', 'b' => 'z' ], $ok );
		$no   = $say( [ 'a' => '1', 'b' => 'x' ], $red );
		$bad  = $t_all(
			[
				'全部存好'   => is_array( $all ) && true === $all['verified'] && [] === $all['warnings'],
				'一欄沒收'   => is_array( $part ) && [ 'b' ] === $part['kept'] && false === $part['verified'],
				'存成別的'   => is_array( $else ) && false === $else['verified'] && [] !== $else['warnings'],
				'整個被拒'   => 'ys_mcp_yscart_write_refused' === $t_code( $no ) && false !== mb_strpos( $no->get_error_message(), '正式環境要填代號' ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $all ) . $t_dump( $part ) . $t_dump( $else ) . $t_dump( $no );
	}
);

// ═══════════════ I 由網頁程式存檔的頁 ═══════════════

$t_rules = static function ( array $rules ) use ( $t_sec ): array {
	$data = [
		'rules'              => $rules,
		'nonce'              => 'x',
		'ruleTypeLabels'     => [ 'block_shipping' => '禁用物流', 'require_shipping' => '限定物流', 'block_payment' => '禁用金流', 'require_payment' => '限定金流' ],
		'condTypeLabels'     => [ 'product' => '指定商品', 'category' => '指定分類', 'country' => '指定國家', 'order_amount' => '訂單金額', 'temperature_layer' => '指定溫層' ],
		'temperatureOptions' => [ 'default' => '常溫', 'mtl_1' => '冷凍' ],
	];
	$box  = static fn( string $id, string $label ): string => '<label><input type="checkbox" name="ys-ec-rule-targets[]" value="' . $id . '">' . $label . '</label>';
	$html = '<div id="ysca-admin"><div id="ys-ec-rules-root" data-ys-ec-restriction-rules="' . htmlspecialchars( (string) wp_json_encode( $data ), ENT_QUOTES ) . '"></div><div id="ys-ec-rule-targets"><span class="fw-semibold">Shipping</span>' . $box( 'home', '宅配' ) . '<span class="fw-semibold">Payment</span>' . $box( 'cod', '貨到付款' ) . $box( 'atm', 'ATM' ) . '</div></div>';
	$page = [ 'html' => $html, 'url' => 'https://shop.example.test/wp-admin/admin.php?page=ys-ec-provider-rules' ];
	$form = YSCartRuleForm::form( $page, $t_sec( 'restriction_rules' ) );
	return [ 'form' => $form ] + $page + YSCartSettingsForm::parts( $form, 'restriction_rules' );
};
$t_two = [
	[ 'name' => '冷凍 A&B &amp; "引號"', 'rule_type' => 'require_shipping', 'target_ids' => [ 'home', 'gone' ], 'condition_type' => 'temperature_layer', 'condition_operator' => '', 'condition_value' => '', 'condition_values' => [ 'mtl_1' ], 'enabled' => 1, 'keep' => [ 'x' => 1 ] ],
	[ 'name' => '大單', 'rule_type' => 'block_payment', 'target_ids' => [ 'cod' ], 'condition_type' => 'order_amount', 'condition_operator' => '>=', 'condition_value' => 5000, 'condition_values' => [], 'enabled' => 0 ],
];
$t_try(
	'[I1] 限制規則：讀得出每一條、對象分成付款與運送、已經不在的方式也看得到；沒有動到的規則原樣送回',
	static function () use ( $t_rules, $t_two, $t_all, $t_json ) {
		$page  = $t_rules( $t_two );
		$m     = $page['meta'];
		$after = YSCartAppForms::values( $page['form'] );
		$same  = YSCartRuleForm::rules( $t_two, $after, [] );
		$one   = YSCartRuleForm::rules( $t_two, array_replace( $after, [ 'rules[1][enabled]' => true ] ), [ 'rules[1][enabled]' => true ] );
		$bad   = $t_all(
			[
				'名稱原樣'       => '冷凍 A&B &amp; "引號"' === $m['rules[0][name]']['value'],
				'對象'           => [ 'home', 'gone' ] === $m['rules[0][target_ids][]']['value'] && '付款方式' === ( $m['rules[0][target_ids][]']['info']['cod'] ?? '' ) && '運送方式' === ( $m['rules[0][target_ids][]']['info']['home'] ?? '' ) && 1 === preg_match( '/現在沒有這個方式/u', $m['rules[0][target_ids][]']['names']['gone'] ?? '' ),
				'沒有動的原樣'   => $t_two === $same,
				'只換啟用'       => $t_two[0] === $one[0] && 1 === $one[1]['enabled'] && '5000' === (string) $one[1]['condition_value'] && [] === $one[1]['condition_values'],
				'每一條的標籤'   => '啟用（大單）' === $m['rules[1][enabled]']['label'],
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $m, $one ] );
	}
);
$t_try(
	'[I2] 限制規則：類型跟對象對不起來、條件沒有值、用數字比較卻沒有數字、國碼寫錯都擋；只是停用不檢查內容',
	static function () use ( $t_rules, $t_two, $t_all, $t_json ) {
		$page = $t_rules( $t_two );
		$memo = [ 'fields' => $page['meta'], 'new' => $page['new'] ];
		$e    = static fn( array $c ): string => (string) YSCartRuleForm::error( $c, $memo );
		$new  = static fn( array $c ): array => array_combine( array_map( static fn( string $k ): string => 'rules[new1][' . $k . ']', array_keys( $c ) ), $c );
		$good = [ 'name' => '新規則', 'rule_type' => 'block_payment', 'target_ids][' => [ 'atm' ], 'condition_type' => 'country', 'condition_values' => 'JP, KR' ];
		$got  = [
			'好的'         => $e( $new( $good ) ),
			'對象不對'     => $e( $new( [ 'target_ids][' => [ 'home' ] ] + $good ) ),
			'沒有對象'     => $e( $new( [ 'target_ids][' => [] ] + $good ) ),
			'國碼'         => $e( $new( [ 'condition_values' => 'jp' ] + $good ) ),
			'沒有條件值'   => $e( $new( [ 'condition_values' => '' ] + $good ) ),
			'少了數字'     => $e( [ 'rules[1][condition_value]' => '' ] ),
			'數字又給清單' => $e( [ 'rules[1][condition_values]' => 'TW' ] ),
			'停用壞掉的'   => $e( [ 'rules[0][enabled]' => false ] ),
		];
		$bad  = $t_all(
			[
				'好的'       => '' === $got['好的'] && '' === $got['停用壞掉的'],
				'對象不對'   => 1 === preg_match( '/限制付款方式.*宅配/u', $got['對象不對'] ),
				'沒有對象'   => 1 === preg_match( '/至少要選一個/u', $got['沒有對象'] ),
				'國碼'       => 1 === preg_match( '/兩個大寫英文字母/u', $got['國碼'] ),
				'沒有條件值' => 1 === preg_match( '/要有條件值/u', $got['沒有條件值'] ),
				'數字'       => '' !== $got['少了數字'] && 1 === preg_match( '/要清空/u', $got['數字又給清單'] ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $got );
	}
);
$t_try(
	'[I3] 限制規則的核准單：用一句話說改完是什麼意思；停用的寫明還沒有作用',
	static function () use ( $t_rules, $t_two, $t_sec, $t_plan, $t_all, $t_json ) {
		$page = $t_rules( $t_two );
		$card = YSCartSettingsCard::build( $t_plan( $t_sec( 'restriction_rules' ), $page, [ 'rules[1][condition_value]' => '8000', 'rules[0][target_ids][]' => [ 'home' ] ] ) );
		$text = implode( "\n", $card['notes'] );
		$bad  = $t_all(
			[
				'大單' => false !== mb_strpos( $text, '「大單」（改完是停用的，啟用後才有作用）：訂單金額大於或等於 8000 時，付款方式不能用「貨到付款」。' ),
				'冷凍' => false !== mb_strpos( $text, '購物車裡有溫層 mtl_1 的商品時，運送方式只能用「宅配」。' ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $card );
	}
);
$t_try(
	'[I4] AI 設置：不能用的服務商鎖住並說明；換服務商要一起換模型；金鑰不回也不能改',
	static function () use ( $t_sec, $t_all, $t_json ) {
		$able = static fn( string $label, bool $ok, array $models ): array => [ 'provider_label' => $label, 'supports' => true, 'usable' => $ok, 'models' => array_map( static fn( string $m ): array => [ 'id' => $m, 'label' => strtoupper( $m ) ], $models ) ];
		$all  = [ 'one' => $able( '甲家', true, [ 'a1', 'a2' ] ), 'two' => $able( '乙家', true, [ 'b1' ] ), 'off' => $able( '丙家', false, [ 'c1' ] ) ];
		$now  = [ 'enabled' => true, 'api_key_set' => true, 'api_key_masked' => '****wxyz', 'text_model' => 'a1', 'image_model' => '', 'image_quality' => 'medium' ];
		$html = YSCartAiForm::html( [ 'one' => $now, 'two' => $now, 'off' => $now, 'defaults' => [ 'text_provider' => 'one', 'text_model' => 'a1', 'monthly_budget_usd' => 0, 'budget_strict' => true ] ], [ 'text' => $all, 'structured_output' => $all, 'image_generation' => $all, 'image_edit' => $all ] );
		$form = YSCartAppForms::made( $html, 'https://shop.example.test/wp-admin/' );
		$meta = YSCartSettingsFields::meta( $form, 'ai_settings' );
		$rows = (string) wp_json_encode( YSCartSettingsFields::rows( $meta, 60 ), 320 );
		$e    = static fn( array $c ): string => (string) YSCartAiForm::error( $c, [ 'fields' => $meta ] );
		$lock = (string) YSCartFieldLimits::error( $meta['defaults[text_provider]'], 'off', 'one' );
		$bad  = $t_all(
			[
				'現值'           => 'one' === $meta['defaults[text_provider]']['value'] && 'a1' === $meta['defaults[text_model]']['value'] && true === $meta['defaults[budget_strict]']['value'],
				'不能用的'       => '' !== $lock,
				'只換服務商'     => 1 === preg_match( '/不是 乙家 的模型/u', $e( [ 'defaults[text_provider]' => 'two' ] ) ),
				'一起換'         => '' === $e( [ 'defaults[text_provider]' => 'two', 'defaults[text_model]' => 'b1' ] ) && '' === $e( [ 'defaults[text_provider]' => 'two', 'defaults[text_model]' => '' ] ),
				'改成自動'       => 1 === preg_match( '/一起改成空白/u', $e( [ 'defaults[text_provider]' => '' ] ) ),
				'金鑰'           => false === strpos( $rows, 'wxyz' ) && isset( $meta['one[api_key]']['why'] ) && true === $meta['one[api_key]']['filled'],
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $lock, $e( [ 'defaults[text_provider]' => 'two' ] ), $meta ] );
	}
);
$t_try(
	'[I5] 聊天按鈕：從頁面腳本讀聯絡方式；沒有動到的設定照原樣，刪掉一個、加一個都對；最多 20 個',
	static function () use ( $t_sec, $t_all, $t_json ) {
		$data = [ 'ajax_url' => 'https://shop.example.test/wp-admin/admin-ajax.php', 'nonce' => 'n', 'apps' => [ 'line' => [ 'title' => 'LINE', 'desc' => '填 LINE ID', 'placeholder' => '@id' ], 'tel' => [ 'title' => '電話' ] ], 'settings' => [ 'enabled' => 1, 'bottom' => 24, 'position' => 'right', 'include_pages' => [ 5 ], 'other' => [ 'z' => 1 ], 'apps' => [ [ 'key' => 'line', 'value' => '@shop', 'title' => '', 'icon' => '', 'color' => '#06c755' ], [ 'key' => 'tel', 'value' => '02', 'title' => '客服', 'icon' => '' ] ] ] ];
		$html = '<div id="ysca-admin"><div class="ysch-admin-wrap"><div class="ysch-card"><h2>按鈕外觀</h2><div class="ysch-field"><input type="checkbox" id="ysch-enabled" checked><label for="ysch-enabled">啟用浮動按鈕</label></div><div class="ysch-field"><label for="ysch-bottom">離底部</label><input type="number" id="ysch-bottom" value="24" min="0" max="400"></div></div><button id="ysch-save">儲存</button></div></div><script>var ysChatAdmin = ' . wp_json_encode( $data ) . ';</script>';
		$form = YSCartChatForm::form( [ 'html' => $html, 'url' => 'https://shop.example.test/wp-admin/admin.php?page=ys-chat-widgets' ], $t_sec( 'chat_widgets' ) );
		$meta = YSCartSettingsFields::meta( $form, 'chat_widgets' );
		$vals = YSCartAppForms::values( $form );
		$same = YSCartChatForm::settings( $data['settings'], $vals, [] );
		$less = YSCartChatForm::settings( $data['settings'], array_diff_key( $vals, array_flip( preg_grep( '/^apps\[0\]/', array_keys( $vals ) ) ) ), [] );
		$more = YSCartChatForm::settings( $data['settings'], $vals + [ 'apps[new1][key]' => 'tel', 'apps[new1][value]' => '03' ], [ 'enabled' => false, 'apps[new1][value]' => '03' ] );
		$many = [];
		for ( $i = 1; $i <= 19; $i++ ) {
			$many[ "apps[new{$i}][value]" ] = (string) $i;
		}
		$bad = $t_all(
			[
				'讀得到'         => '啟用浮動按鈕' === ( $meta['enabled']['label'] ?? '' ) && '24' === (string) ( $meta['bottom']['value'] ?? '' ) && '@shop' === ( $meta['apps[0][value]']['value'] ?? '' ),
				'沒有動的原樣'   => $data['settings'] === $same,
				'刪掉一個'       => 1 === count( $less['apps'] ) && 'tel' === $less['apps'][0]['key'],
				'加一個並關掉'   => 3 === count( $more['apps'] ) && '03' === $more['apps'][2]['value'] && 0 === $more['enabled'] && [ 'z' => 1 ] === $more['other'],
				'最多 20 個'     => null !== YSCartChatForm::error( $many, [ 'fields' => $meta ] ) && null === YSCartChatForm::error( array_slice( $many, 0, 18, true ), [ 'fields' => $meta ] ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $meta, $same, $less, $more ] );
	}
);
$t_try(
	'[I6] 進階搜尋與分潤主等級：欄位名照層級組好；等級的現值從那一列讀，封存的不能改；只送改到的',
	static function () use ( $t_sec, $t_all, $t_json, $t_code ) {
		$search = \YangSheep\MCP\Tools\YSCart\YSCartSearchForm::form( [ 'html' => '<div id="ysca-admin"><div id="ys-ss-settings-app"><label for="a">每頁幾筆</label><input id="a" type="number" data-ss-key="products.page_limit" value="24" min="6" max="60"><label><input type="checkbox" data-ss-product-field="sku" checked>SKU</label><label><input type="checkbox" data-ss-product-field="name">名稱</label></div></div>', 'url' => 'https://shop.example.test/wp-admin/' ], $t_sec( 'smart_search' ) );
		$vals   = YSCartAppForms::values( $search );
		$tier   = static fn( int $id, string $status ): string => '<tr data-tier="' . htmlspecialchars( (string) wp_json_encode( [ 'id' => (string) $id, 'name' => '第' . $id . '級', 'level' => (string) $id, 'commission_pct' => '7.5', 'is_default' => '1' === (string) $id ? '1' : '0', 'status' => $status ] ) ) . '"><td>x</td></tr>';
		$html   = '<div id="ysca-admin"><table>' . $tier( 1, 'active' ) . $tier( 2, 'archived' ) . '</table><form id="ys-aff-tier-form"><input type="hidden" name="id" value=""><label for="n">名稱</label><input id="n" name="name" value=""><label for="c">佣金</label><input id="c" type="number" step="0.01" name="commission_pct" value="5"><label><input type="checkbox" name="is_default" value="1">預設</label></form></div>';
		$page   = [ 'html' => $html, 'url' => 'https://shop.example.test/wp-admin/' ];
		$class  = \YangSheep\MCP\Tools\YSCart\YSCartAffiliateTierForm::class;
		$one    = $class::form( $page, $t_sec( 'affiliate_tier', '1' ) );
		$new    = $class::form( $page, $t_sec( 'affiliate_tier', 'new' ) );
		$bad    = $t_all(
			[
				'搜尋的欄位名'   => '24' === (string) ( $vals['products[page_limit]'] ?? '' ) && [ 'sku' ] === ( $vals['products[fields][]'] ?? null ),
				'組回層級'       => [ 'products' => [ 'page_limit' => 30, 'fields' => [ 'sku', 'name' ] ] ] === YSCartAppForms::nested( [ 'products[page_limit]' => 30, 'products[fields][]' => [ 'sku', 'name' ] ] ),
				'列出使用中的'   => [ [ 'item' => '1', 'label' => '第1級（第 1 級，預設）' ] ] === $class::items( $html ),
				'讀那一列'       => $one instanceof YSCartForm && '第1級' === $one->value( 'name' ) && '7.5' === $one->value( 'commission_pct' ) && true === $one->field( 'is_default' )['value'],
				'新增用預設'     => $new instanceof YSCartForm && '' === $new->value( 'name' ) && '5' === $new->value( 'commission_pct' ),
				'封存與沒有的'   => 'ys_mcp_not_found' === $t_code( $class::form( $page, $t_sec( 'affiliate_tier', '2' ) ) ) && 'ys_mcp_not_found' === $t_code( $class::form( $page, $t_sec( 'affiliate_tier', '9' ) ) ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $vals, $class::items( $html ) ] );
	}
);

// ═══════════════ J 開關 ═══════════════

$t_try(
	'[J1] 開關：現值不同不送、沒有的代號說怎麼查、一次有上限、跟現在一樣的不算；核准單寫開或關',
	static function () use ( $t_all, $t_code, $t_dump ) {
		$all  = [ 'a' => [ 'name' => '甲', 'enabled' => true ], 'b' => [ 'name' => '乙', 'enabled' => false ] ];
		$plan = static fn( array $c, array $e, int $max = 5 ) => YSCartToggles::plan( $all, $c, $e, $max, '供應商', '代號用 settings-get 查。' );
		$ok   = $plan( [ 'a' => false, 'b' => 'true' ], [ 'a' => true, 'b' => '0' ] );
		$card = YSCartToggles::card( $all, is_array( $ok ) ? $ok : [] );
		$bad  = $t_all(
			[
				'收下'         => [ 'a' => false, 'b' => true ] === $ok,
				'核准單'       => '關閉「甲」、打開「乙」' === $card['summary'] && '開 → 關' === $card['rows'][0]['value'] && '關 → 開' === $card['rows'][1]['value'],
				'現值不同'     => 'ys_mcp_yscart_content_changed' === $t_code( $plan( [ 'a' => false ], [ 'a' => false ] ) ),
				'沒有的代號'   => 'ys_mcp_yscart_field_missing' === $t_code( $plan( [ 'z' => true ], [ 'z' => false ] ) ),
				'少給現值'     => 'ys_mcp_invalid_input' === $t_code( $plan( [ 'a' => false ], [] ) ),
				'看不懂的值'   => 'ys_mcp_invalid_input' === $t_code( $plan( [ 'a' => '好' ], [ 'a' => true ] ) ),
				'不用改'       => 'ys_mcp_invalid_input' === $t_code( $plan( [ 'a' => true ], [ 'a' => true ] ) ),
				'太多'         => 'ys_mcp_invalid_input' === $t_code( $plan( [ 'a' => false, 'b' => true ], [ 'a' => true, 'b' => false ], 1 ) ),
				'讀不到清單'   => 'ys_mcp_yscart_form_missing' === $t_code( YSCartToggles::plan( [], [ 'a' => true ], [ 'a' => false ], 5, '供應商', '' ) ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_dump( $ok );
	}
);
$t_try(
	'[J2] 供應商總開關的核准單：開了多什麼、關了少什麼、有沒有訂閱在扣款；發票與自取各有自己的說法',
	static function () use ( $t_all, $t_json ) {
		$c    = '\YangSheep\MCP\Tools\YSCart\YSCartProviderTools';
		$pay  = [ 'id' => 'ys_ecpay', 'name' => '綠界', 'methods' => [ 'payment' => [ '信用卡', 'ATM' ], 'shipping' => [ '超商取貨' ] ] ];
		$inv  = [ 'id' => 'ys_giveme', 'name' => 'Giveme', 'methods' => [ 'invoice' => [ '電子發票' ] ] ];
		$use  = static fn( $n, bool $paid = false, bool $known = true, bool $issuing = false ): array => [ 'charging' => $n, 'paid' => $paid, 'known' => $known, 'issuing' => $issuing ];
		$say  = static fn( array $lines ): string => implode( "\n", $lines );
		$got  = [
			'開綠界'       => $say( $c::open_warnings( $pay ) ),
			'關綠界'       => $say( $c::close_warnings( $pay, $use( 3, true ) ) ),
			'沒有訂閱'     => $say( $c::close_warnings( $pay, $use( 0 ) ) ),
			'讀不到訂閱'   => $say( $c::close_warnings( $pay, $use( null ) ) ),
			'舊版查不到'   => $say( $c::close_warnings( $pay, $use( null, true, false ) ) ),
			'開發票'       => $say( $c::open_warnings( $inv ) ),
			'關使用中發票' => $say( $c::close_warnings( $inv, $use( 0, false, true, true ) ) ),
			'自取'         => $say( $c::open_warnings( [ 'id' => 'pickup', 'name' => '門市自取', 'methods' => [] ] ) ),
			'倉儲'         => $say( $c::close_warnings( [ 'id' => 'quickbuy', 'name' => 'QuickBuy', 'methods' => [] ], $use( 0 ) ) ),
		];
		$bad  = $t_all(
			[
				'開綠界'       => 1 === preg_match( '/付款方式（.*信用卡.*ATM.*）和運送方式（.*超商取貨.*）會出現在結帳頁/u', $got['開綠界'] ),
				'關綠界'       => 1 === preg_match( '/不再出現這家的付款和運送方式/u', $got['關綠界'] ) && 1 === preg_match( '/3 筆訂閱用它自動扣款，關閉後會停止扣款/u', $got['關綠界'] ) && 1 === preg_match( '/退款要到金流後台/u', $got['關綠界'] ),
				'沒有訂閱不提' => 0 === preg_match( '/訂閱/u', $got['沒有訂閱'] ),
				'讀不到要說'   => 1 === preg_match( '/讀不到有幾筆訂閱/u', $got['讀不到訂閱'] ) && 1 === preg_match( '/如果有訂閱/u', $got['舊版查不到'] ),
				'發票'         => 1 === preg_match( '/電子發票設定選它/u', $got['開發票'] ) && 1 === preg_match( '/關閉後新訂單不會開發票/u', $got['關使用中發票'] ),
				'自取與倉儲'   => 1 === preg_match( '/結帳頁會多出門市自取/u', $got['自取'] ) && 1 === preg_match( '/不會停止倉儲拋單/u', $got['倉儲'] ),
				'歸在哪一頁'   => 'invoice_providers' === $c::section_of( [ 'capabilities' => [ 'invoice' => [ 'providers' => [ 'x' ] ] ] ] ) && 'providers' === $c::section_of( [ 'capabilities' => [ 'invoice' => [ 'providers' => [ 'x' ] ], 'payment' => [ 'methods' => [ 'y' ] ] ] ] ) && 'invoice_providers' === $c::section_of( [ 'admin_group' => 'invoice' ] ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $got );
	}
);
$t_try(
	'[J3] 改信件內容：寫了這封信沒有的變數、少了原本的變數會提醒；沒有變數清單時不亂猜',
	static function () use ( $t_all, $t_json ) {
		$vars = [ '訂單' => [ '{order_no}', '{total}' ] ];
		$w    = static fn( string $new, array $v ): array => YSCartEmailTools::content_warnings( [ 'body_html' => $new ], [ 'body_html' => '訂單 {order_no}，{total}', 'subject' => '{shop}' ], $v );
		$got  = [ $w( '訂單 {order_no}，{total}', $vars ), $w( '訂單 {order_nr}', $vars ), $w( '訂單 {order_nr}，{order_no}，{total}', [] ) ];
		return $t_all(
			[
				'一樣不提醒'   => [] === $got[0],
				'錯字與少掉的' => 2 === count( $got[1] ) && false !== strpos( $got[1][0], '{order_nr}' ) && false !== strpos( $got[1][1], '{order_no}' ) && false !== strpos( $got[1][1], '{total}' ),
				'沒有清單'     => [] === $got[2],
			]
		) === true ? true : $t_json( $got );
	}
);

// ═══════════════ K 提示文字 ═══════════════

$t_try(
	'[K1] 欄位旁邊的錯誤原因都帶回，寫出是哪一欄；附加外掛的 role=alert 也算紅字；藏起來的不算',
	static function () use ( $t_all, $t_json ) {
		$html = '<div id="ysca-admin" class="ysca-kh"><div class="ysca-notice ysca-notice--danger">請修正標示的欄位</div>'
			. '<label for="o">Offer_ID *</label><input id="o" aria-describedby="o-e"><div id="o-e" class="invalid-feedback ysca-notice-line text-danger">正式環境要填這一格</div>'
			. '<label for="m">滿額門檻</label><input id="m" aria-describedby="m-e"><div id="m-e" class="invalid-feedback d-block">請填大於 0 的金額。</div><div class="invalid-feedback">還沒顯示的</div>'
			. '<p role="alert">這個月份已經匯出過</p><div role="alert" hidden>藏起來的</div></div>';
		$list = YSCartAdmin::notices( $html );
		$text = YSCartAdmin::red_text( $list );
		$bad  = $t_all(
			[
				'三句都有'     => false !== mb_strpos( $text, '請修正標示的欄位' ) && false !== mb_strpos( $text, '「Offer_ID」正式環境要填這一格' ) && false !== mb_strpos( $text, '這個月份已經匯出過' ),
				'沒有 role 的' => 1 === mb_substr_count( $text, '「滿額門檻」請填大於 0 的金額。' ),
				'藏起來的不算' => false === mb_strpos( $text, '藏起來的' ) && false === mb_strpos( $text, '還沒顯示的' ),
				'中間有分隔'   => false !== mb_strpos( $text, '請修正標示的欄位；' ),
				'當成原因'     => $text === YSCartAdmin::reason( $list ),
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( [ $list, $text ] );
	}
);
$t_try(
	'[K1b] 別的外掛印在外框外面的 role=alert 不算 YS CART 說的，語氣照它自己的樣子',
	static function () use ( $t_all, $t_json ) {
		$out  = '<div class="notice notice-error" role="alert">別的外掛要更新</div><div class="notice" role="alert">沒有寫語氣的</div><p role="alert">外框外的一段</p>';
		$in   = '<div id="ysca-admin" class="ysca-kh"><p role="alert">外框裡的一段</p><div class="notice notice-success" role="alert">外框裡存好了</div></div>';
		$say  = static fn( string $html ): array => array_map( static fn( $n ) => $n['tone'] . '：' . $n['text'], YSCartAdmin::notices( $html ) );
		$got  = [ $say( $out . $in ), $say( $out ) ];
		$bad  = $t_all(
			[
				'有外框時只收外框裡的' => [ 'danger：外框裡的一段', 'success：外框裡存好了' ] === $got[0],
				'沒有外框時照自己的語氣' => [ 'danger：別的外掛要更新', 'info：沒有寫語氣的', 'danger：外框外的一段' ] === $got[1],
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $got );
	}
);
$t_try(
	'[K2] 後台首頁的待處理事項只收 YS CART 的常駐通知；JSON 回應的訊息讀得出成功或失敗',
	static function () use ( $t_all, $t_json ) {
		$html = '<div id="ysca-admin"><div class="ysca-notice ysca-notice--warning" data-ys-notice-id="x">有 2 筆訂單要處理</div><div class="ysca-notice ysca-notice--success">已儲存</div></div><div class="notice notice-warning">別的外掛</div>';
		$ok   = YSCartAdmin::json_notice( '{"success":true,"data":{"message":"設定已儲存"}}' );
		$no   = YSCartAdmin::json_notice( '{"ok":false,"message":"沒有權限"}' );
		$got  = [ YSCartAdmin::standing( $html ), $ok, $no, YSCartAdmin::json_notice( '<html>' ) ];
		$bad  = $t_all(
			[
				'常駐的'   => [ '有 2 筆訂單要處理' ] === $got[0],
				'成功'     => 'success' === $ok[0]['tone'] && '設定已儲存' === $ok[0]['text'],
				'失敗'     => 'danger' === $no[0]['tone'] && '沒有權限' === $no[0]['text'],
				'不是JSON' => null === $got[3],
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $got );
	}
);
$t_try(
	'[K3] 清單上找得出每一筆的代號與名稱；分頁、要登記的網址（帶驗證碼的不回）讀得到；別的主機的網址不收',
	static function () use ( $t_all, $t_json ) {
		$html = '<table><tr><td>通知倉庫</td><td><a href="admin.php?page=ys-ec-webhooks&amp;view=edit&amp;id=12">編輯</a></td></tr></table>'
			. '<a href="https://shop.example.test/wp-admin/admin.php?page=ys-provider-ecpay&amp;tab=shipping">物流</a>'
			. '<h4>付款通知</h4><code>https://shop.example.test/wp-json/ys-ec/v1/notify?key=abc123</code><h4>別人的</h4><code>https://other.example.com/x</code>';
		$got  = [ YSCartSettingsLocator::items_in( $html, '/[?&]view=edit&id=([0-9]+)/', '/^[1-9][0-9]*$/' ), YSCartSettingsLocator::tabs_in( $html, 'ys-provider-ecpay' ), YSCartSettingsLocator::callbacks_in( $html, 'shop.example.test' ) ];
		$bad  = $t_all(
			[
				'每一筆' => [ [ 'item' => '12', 'label' => '通知倉庫' ] ] === $got[0],
				'分頁'   => [ 'shipping' ] === $got[1],
				'網址'   => 1 === count( $got[2] ) && 'https://shop.example.test/wp-json/ys-ec/v1/notify' === $got[2][0]['url'] && true === ( $got[2][0]['code'] ?? false ) && '付款通知' === $got[2][0]['label'],
			]
		);
		return true === $bad ? true : $bad . ' ' . $t_json( $got );
	}
);

// ═══════════════ L 登入紀錄 ═══════════════

$t_site = ! defined( 'YS_MCP_TEST_LOCAL' ); // 本機只跑純函式的部分。
$t_try(
	'[L1] 被轉回登入頁認得出來（才會換一個登入再試一次）；存檔後轉回自己後台的不算',
	static function () use ( $t_all ) {
		$to = static fn( int $code, string $where ): bool => YSCartAdminSession::to_login( [ 'code' => $code, 'location' => $where ] );
		return $t_all(
			[
				'登入頁'           => $to( 302, 'https://shop.example.test/wp-login.php?redirect_to=x&reauth=1' ),
				'自己做的登入頁'   => $to( 302, 'https://login.example.com/my-account/?redirect_to=x' ),
				'存檔後轉回後台'   => ! $to( 302, admin_url( 'admin.php?page=ys-ec-settings&saved=1' ) ),
				'一般頁面'         => ! $to( 200, '' ) && ! $to( 403, '' ),
			]
		);
	}
);
if ( ! $t_site ) {
	$t_skipped( '[L2] 同一個帳號的登入紀錄', '要在網站裡跑' );
} else {
	$t_try(
		'[L2] 同一個帳號有兩個請求同時建登入：後建的不會蓋掉另一個請求剛建的；登出只拿掉自己的',
		static function () use ( $t_all, $t_json ) {
			global $wpdb;
			$user = wp_insert_user(
				[
					'user_login' => 'ysmcp03150' . strtolower( wp_generate_password( 8, false, false ) ),
					'user_pass'  => wp_generate_password( 24 ),
					'role'       => 'subscriber',
				]
			);
			if ( is_wp_error( $user ) ) {
				return '建不出測試帳號：' . $user->get_error_message();
			}
			// phpcs:disable WordPress.DB
			$stored = static fn(): array => array_filter( (array) maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'session_tokens'", $user ) ) ) );
			$of     = static fn( string $token ): string => hash( 'sha256', $token );
			try {
				$first = YSAssistantAccount::create_loopback_session( $user, time() + 60 );
				get_user_meta( $user, 'session_tokens', true ); // 這個請求的記憶體裡已經有一份。
				$wpdb->update( // 另一個請求剛建好的登入：直接進資料庫，這個請求不知道。
					$wpdb->usermeta,
					[ 'meta_value' => maybe_serialize( $stored() + [ $of( 'ysmcp03-other' ) => [ 'expiration' => time() + 60, 'login' => time() ] ] ) ],
					[
						'user_id'  => $user,
						'meta_key' => 'session_tokens',
					]
				);
				$second = YSAssistantAccount::create_loopback_session( $user, time() + 60 );
				$three  = $stored();
				YSAssistantAccount::destroy_loopback_session( $user, $second );
				$two    = $stored();
			} finally {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $user );
			}
			// phpcs:enable
			$bad = $t_all(
				[
					'三個都在'       => 3 === count( $three ) && isset( $three[ $of( $first ) ], $three[ $of( 'ysmcp03-other' ) ], $three[ $of( $second ) ] ),
					'只拿掉自己的'   => 2 === count( $two ) && ! isset( $two[ $of( $second ) ] ) && isset( $two[ $of( 'ysmcp03-other' ) ] ),
					'測試帳號刪掉了' => false === get_userdata( $user ),
				]
			);
			return true === $bad ? true : $bad . ' ' . $t_json( [ count( $three ), count( $two ) ] );
		}
	);
}

// ═══════════════ M 這個網站真的後台頁 ═══════════════

if ( ! $t_site || ! YSCartEnv::available() ) {
	$t_skipped( '[M] 真的後台頁', $t_site ? '這個網站沒有 YS CART' : '要在網站裡跑' );
} else {
	$t_try(
		'[M0] 沒有權限的帳號讀待處理事項：回讀不到的原因，不能回空的清單（看起來像沒有事情要處理）',
		static function () use ( $t_json ) {
			$me   = get_current_user_id();
			$user = wp_insert_user(
				[
					'user_login' => 'ysmcp03150' . strtolower( wp_generate_password( 8, false, false ) ),
					'user_pass'  => wp_generate_password( 24 ),
					'role'       => 'subscriber',
				]
			);
			if ( is_wp_error( $user ) ) {
				return '建不出測試帳號：' . $user->get_error_message();
			}
			try {
				wp_set_current_user( $user );
				$got = YSCartModules::todos();
			} finally {
				wp_set_current_user( $me );
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $user );
			}
			$mine = YSCartModules::todos();
			return is_wp_error( $got ) && '' !== $got->get_error_message() && is_array( $mine ) ? true : $t_json( [ is_wp_error( $got ) ? $got->get_error_message() : $got, is_wp_error( $mine ) ? $mine->get_error_message() : $mine ] );
		}
	);
	$t_try(
		'[M1] 每個設定區塊都讀得到：欄位有名稱、內容不會太大，回傳裡沒有這個網站存的任何一把金鑰；設定頁當成金鑰的每一格，其他工具的遮蔽也都認得；可以改的每一格，回傳時都不會被遮掉',
		static function () use ( $t_json ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB -- 只讀；拿存著的金鑰來比對回傳裡有沒有。
			$stored = array_merge( $wpdb->get_results( "SELECT option_name AS k, option_value AS v FROM {$wpdb->options} WHERE option_name LIKE 'ys%'", ARRAY_A ), (array) $wpdb->get_results( "SELECT setting_key AS k, setting_value AS v FROM {$wpdb->prefix}ys_ec_settings", ARRAY_A ) );
			$keys   = [];
			foreach ( $stored as $one ) {
				$value = (string) $one['v'];
				if ( YSCartFormOps::is_secret( (string) $one['k'] ) && strlen( $value ) >= 8 && strlen( $value ) <= 500 && ! is_serialized( $value ) ) {
					$keys[ (string) $one['k'] ] = $value;
				}
			}
			$bad  = [];
			$read = 0;
			$told = [];
			foreach ( YSCartSettingsTools::sections()['sections'] as $s ) {
				$name = $s['section'];
				if ( false === ( $s['available'] ?? true ) ) {
					continue;
				}
				$got = YSCartSettingsTools::get( [ 'section' => $name ] );
				if ( is_array( $got ) && ! empty( $got['items'] ) ) {
					$got = YSCartSettingsTools::get(
						[
							'section' => $name,
							'item'    => (string) $got['items'][0]['item'],
						]
					);
				}
				if ( is_wp_error( $got ) ) {
					$bad[] = $name . ' 讀不到：' . mb_substr( $got->get_error_message(), 0, 120 );
					continue;
				}
				++$read;
				$text = (string) wp_json_encode( $got, 320 );
				if ( strlen( $text ) > 120000 ) {
					$bad[] = $name . ' 太大：' . strlen( $text );
				}
				if ( [] !== array_filter( $got['fields'] ?? [], static fn( array $f ): bool => '' === trim( (string) $f['label'] ) ) ) {
					$bad[] = $name . ' 有欄位沒有名稱';
				}
				foreach ( array_filter( $got['fields'] ?? [], static fn( array $f ): bool => YSCartSettingsFields::WHY_SECRET === ( $f['why_not'] ?? '' ) ) as $f ) {
					// 多了新設定或新的附加元件，名稱是遮蔽不認得的，會在這裡先紅：請補 YSSecretMasker::SECRET_WORDS。
					$leaf          = 1 === preg_match( '/\[([^\[\]]+)\](?:\[\])?$/', (string) $f['name'], $hit ) ? $hit[1] : (string) $f['name'];
					$told[ $leaf ] = true;
					if ( ! YSSecretMasker::is_secret_name( $leaf ) ) {
						$bad[] = $name . ' 的 ' . $f['name'] . ' 是金鑰，其他工具的遮蔽不認得';
					}
				}
				$safe = YSSecretMasker::mask_value( $got ); // 每個工具的回傳最後都會經過這一道。
				foreach ( $got['fields'] ?? [] as $i => $f ) {
					if ( ! isset( $f['why_not'] ) && $f !== $safe['fields'][ $i ] ) {
						$bad[] = $name . ' 的 ' . $f['name'] . ' 可以改，AI 看到的卻是遮蔽字樣（確定是一般設定就加進 YSSecretMasker::PLAIN_NAMES）';
					}
				}
				foreach ( $keys as $key => $value ) {
					if ( false !== strpos( $text, trim( (string) wp_json_encode( $value, 320 ), '"' ) ) ) {
						$bad[] = $name . ' 回傳裡有金鑰（' . $key . '）';
					}
				}
			}
			echo '      讀了 ' . $read . ' 個區塊，跟 ' . count( $keys ) . ' 個存著的金鑰比對；設定頁有 ' . count( $told ) . " 種金鑰欄位\n";
			return [] === $bad && $read >= 40 && count( $told ) >= 10 ? true : $t_json( [ $read, count( $told ), $bad ] );
		}
	);
	$t_try(
		'[M5] 代號不存在的那一筆：每一種有很多筆的區塊、後台表單、顧客購物金都回錯誤，不會回一張空白的表單或餘額 0；新增表單照常讀得到',
		static function () {
			$bad = [];
			foreach ( [ 'credit_rules' => '999999999', 'webhook' => '999999999', 'affiliate_tier' => '999999999', 'donate_codes' => '999', 'email_template' => 'ysmcp03_none', 'social_login_provider' => 'ysmcp03none' ] as $key => $id ) {
				if ( ! isset( YSCartSettingsMap::sections()[ $key ] ) ) {
					continue; // 這個網站沒有那個附加外掛。
				}
				$got  = YSCartSettingsTools::get( [ 'section' => $key, 'item' => $id ] );
				$code = is_wp_error( $got ) ? $got->get_error_code() : '回了 ' . count( $got['fields'] ?? [] ) . ' 欄';
				if ( ! in_array( $code, in_array( $key, [ 'credit_rules', 'webhook', 'affiliate_tier' ], true ) ? [ 'ys_mcp_not_found' ] : [ 'ys_mcp_yscart_form_missing', 'ys_mcp_not_found' ], true ) ) {
					$bad[] = $key . '：' . $code;
				}
			}
			foreach ( array_merge( [ 'product' ], array_keys( YSCartRecordTools::KINDS ) ) as $kind ) {
				$got = YSCartSettingsTools::form_get( [ 'kind' => $kind, 'id' => 999999999 ] );
				$new = 'credit_rule' === $kind ? [] : YSCartSettingsTools::form_get( [ 'kind' => $kind ] );
				if ( ! is_wp_error( $got ) || 'ys_mcp_yscart_not_found' !== $got->get_error_code() || is_wp_error( $new ) ) {
					$bad[] = '後台表單 ' . $kind . '：' . ( is_wp_error( $new ) ? '新增表單 ' . $new->get_error_code() : ( is_wp_error( $got ) ? $got->get_error_code() : '回了一張表單' ) );
				}
			}
			$credit = \YangSheep\MCP\Tools\YSCart\YSCartCustomerTools::credit_ledger( [ 'customer_id' => 999999999 ] );
			if ( ! is_wp_error( $credit ) || 'ys_mcp_yscart_not_found' !== $credit->get_error_code() ) {
				$bad[] = '購物金紀錄：' . ( is_wp_error( $credit ) ? $credit->get_error_code() : '回了餘額' );
			}
			$edit = YSCartSettingsTools::validate_update( [ 'section' => 'credit_rules', 'item' => '999999999', 'changes' => [ 'priority' => '3' ], 'expected' => [ 'priority' => '0' ] ] );
			if ( ! is_wp_error( $edit ) || 'ys_mcp_yscart_read_first' !== $edit->get_error_code() ) {
				$bad[] = '改不存在的那一筆：' . ( is_wp_error( $edit ) ? $edit->get_error_code() : '沒有擋' );
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);
	$t_try(
		'[M6] 資料庫讀取失敗的時候，不能說成找不到商品或會員，也不能說購物金是 0',
		static function () use ( $t_all, $t_json ) {
			global $wpdb;
			$ledger = static fn( int $id ) => \YangSheep\MCP\Tools\YSCart\YSCartCustomerTools::credit_ledger( [ 'customer_id' => $id ] );
			$code   = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : 'ok';
			$person = static fn( array $who ) => \YangSheep\MCP\Tools\YSCart\YSCartReadTools::get_customer( $who );
			$real   = (int) $wpdb->get_var( "SELECT MIN(id) FROM {$wpdb->prefix}ys_ec_customers" ); // phpcs:ignore WordPress.DB
			$break  = static function ( string $tables, callable $do, int $only = 0 ) use ( $wpdb ) {
				$seen   = 0;
				$broken = static function ( $sql ) use ( $tables, $only, &$seen ) {
					// $only：只讓第幾次讀這些表的查詢失敗（0＝每次），下一句照樣成功。
					return 1 === preg_match( '/\bFROM\s+`?\w*ys_ec_(?:' . $tables . ')\b/i', (string) $sql ) && in_array( ++$seen, [ $only, $only > 0 ? $only : $seen ], true ) ? 'SELECT * FROM ysmcp03_no_such_table' : $sql;
				};
				$old    = $wpdb->suppress_errors( true );
				add_filter( 'query', $broken );
				try {
					return $do();
				} finally {
					remove_filter( 'query', $broken );
					$wpdb->suppress_errors( $old );
					$wpdb->query( 'SELECT 1' ); // 把剛才故意造成的錯誤訊息清掉。
				}
			};
			// 會員編號不能跟前面測過的一樣：YS CART 會記住「沒有這個會員」，就不會再查資料庫。
			$product = $break( 'products', static fn() => \YangSheep\MCP\Tools\YSCart\YSCartProductTools::gone( 999999998 ) );
			$member  = $break( 'customers', static fn() => $ledger( 999999998 ) );
			$credit  = $break( 'credits', static fn() => $ledger( $real ) );
			$each    = array_map( static fn( int $n ): string => $code( $break( 'credits', static fn() => $ledger( $real ), $n ) ), [ 1, 2, 3, 4 ] );
			$who     = array_map( static fn( string $table ): string => $code( $break( $table, static fn() => $person( [ 'customer_id' => $real ] ) ) ), [ 'orders', 'credits', 'settings' ] );
			$mail    = $break( 'customers', static fn() => $person( [ 'email' => 'ysmcp03-nobody@example.test' ] ) );
			$after   = $ledger( $real );
			$back    = $person( [ 'customer_id' => $real ] );
			return $t_all(
				[
					'商品'           => null === $product,
					'會員'           => 'ys_mcp_yscart_uncertain' === $code( $member ) ? true : $code( $member ),
					'購物金'         => $real > 0 && 'ys_mcp_yscart_uncertain' === $code( $credit ) ? true : $real . ' ' . $code( $credit ),
					// 筆數、明細、帳本三次各壞一次（第 4 次沒有這一句，等於沒壞）：下一句成功也不能當沒事。
					'只壞一句'       => [ 'ys_mcp_yscart_uncertain', 'ys_mcp_yscart_uncertain', 'ys_mcp_yscart_uncertain', 'ok' ] === $each ? true : $t_json( $each ),
					'會員資料'       => [ 'ys_mcp_yscart_uncertain', 'ys_mcp_yscart_uncertain', 'ys_mcp_yscart_uncertain' ] === $who && 'ys_mcp_yscart_uncertain' === $code( $mail ) ? true : $t_json( [ $who, $code( $mail ) ] ),
					'會員資料恢復'   => is_array( $back ) && $real === $back['id'] && is_numeric( $back['credit_balance'] ) && 'ys_mcp_yscart_not_found' === $code( $person( [ 'email' => 'ysmcp03-nobody@example.test' ] ) ) ? true : $t_json( $back ),
					'恢復後照樣說'   => is_wp_error( \YangSheep\MCP\Tools\YSCart\YSCartProductTools::gone( 999999998 ) ) && 'ys_mcp_yscart_not_found' === $code( $ledger( 999999998 ) ),
					'恢復後照樣讀得到' => is_array( $after ) && $real === $after['customer_id'] && is_numeric( $after['balance'] ) ? true : $t_json( $after ),
				]
			);
		}
	);
	$t_try(
		'[M7] 讀網站選項的工具：電子發票、金流、授權的金鑰都換成遮蔽字樣，其他內容照樣看得到',
		static function () use ( $t_json ) {
			$name = 'ysmcp03_150_mask';
			$fake = 'ysmcp03fake' . strtolower( wp_generate_password( 12, false, false ) );
			$keys = [ 'app_key', 'app_key_sealed', 'verify_key', 'shopline_sign_key', 'shopline_client_key', 'shipping_paynow_apicode', 'verification_code', 'credit_check_code', 'certificate_enc', 'api_id' ];
			update_option( $name, [ 'uncode' => '12345675' ] + array_fill_keys( $keys, $fake ) + [ 'sandbox' => array_fill_keys( $keys, $fake ) ], false );
			try {
				$got = YSOptionTools::get_option( [ 'name' => $name ] );
			} finally {
				delete_option( $name );
			}
			$text = $t_json( $got );
			$bad  = array_values( array_filter( $keys, static fn( string $key ): bool => ! YSSecretMasker::is_mask( (string) ( $got['value'][ $key ] ?? '' ) ) || ! YSSecretMasker::is_mask( (string) ( $got['value']['sandbox'][ $key ] ?? '' ) ) ) );
			return is_array( $got ) && [] === $bad && false === strpos( $text, $fake ) && '12345675' === ( $got['value']['uncode'] ?? '' ) && true === ( $got['masked'] ?? false ) ? true : $t_json( $bad );
		}
	);
	$t_try(
		'[M9] 網站選項裡的外掛授權碼與 AI 金鑰看不到，狀態看得到；改掉或拿掉它們的寫入會擋，訊息裡不印出來',
		static function () use ( $t_all, $t_json ) {
			$name = 'ysmcp03_150_license';
			$more = 'ysmcp03_150_remote';
			$code = 'A1' . strtoupper( md5( wp_generate_password( 20 ) ) );
			$key  = 'sk-' . 'a1' . md5( wp_generate_password( 20 ) );
			$now  = [ 'status' => 'valid', 'key' => $code, 'ai' => [ 'ref' => $key ], strrev( $code ) => [ 'on' => '1' ] ];
			$box  = [ 'on' => '1', 'key' => $code ];
			$get  = static fn() => YSOptionTools::get_option( [ 'name' => $name ] );
			$ask  = static fn( $value ) => YSOptionTools::can_update( [ 'name' => $name, 'value' => $value ] );
			$no   = static fn( $r ): bool => is_wp_error( $r ) && 'ys_mcp_option_secret_fields' === $r->get_error_code() && [] === array_filter( [ $code, strrev( $code ), $key ], static fn( string $one ): bool => false !== strpos( $r->get_error_message(), $one ) );
			update_option( $name, $now, false );
			try {
				$got  = $get();
				$rows = [
					'旁邊的可以改'     => true === $ask( [ 'status' => 'off' ] + $now ),
					'授權碼不能改'     => $no( $ask( [ 'key' => 'B2' . substr( $code, 2 ) ] + $now ) ),
					'整個拿掉也不行'   => $no( $ask( [ 'status' => 'valid' ] ) ),
					'金鑰不能清掉'     => $no( $ask( [ 'ai' => [ 'ref' => '' ] ] + $now ) ),
					'當鍵的那筆也不行' => $no( $ask( array_diff_key( $now, [ strrev( $code ) => 1 ] ) ) ),
				];
				update_option( $name, $code, false );
				$one = $get();
				update_option( $more, $box, false );
				$two = YSOptionTools::get_option( [ 'name' => $more ] );
				$rows['只叫 key 的'] = ! is_wp_error( YSOptionTools::can_update( [ 'name' => $more, 'value' => [ 'on' => '0' ] + $box ] ) ) && $no( YSOptionTools::can_update( [ 'name' => $more, 'value' => [ 'on' => '1' ] ] ) );
			} finally {
				delete_option( $name );
				delete_option( $more );
			}
			$text = $t_json( [ $got, $one, $two ] );
			$bad  = $t_all(
				$rows + [
					'授權碼與金鑰看不到' => [] === array_filter( [ $code, strrev( $code ), $key ], static fn( string $part ): bool => false !== strpos( $text, $part ) ),
					'狀態看得到'         => 'valid' === ( $got['value']['status'] ?? '' ) && true === ( $got['masked'] ?? false ) && true === ( $got['writable'] ?? false ),
					'整個值就是授權碼'   => YSSecretMasker::is_mask( (string) ( $one['value'] ?? '' ) ) && false === ( $one['writable'] ?? true ),
				]
			);
			return true === $bad ? true : $bad . ' ' . $text;
		}
	);
	$t_try(
		'[M8] 把讀到的遮蔽字樣寫回設定或商品：不開核准單、不執行，說得出是哪一格；照常的內容可以開單',
		static function () use ( $t_all, $t_json ) {
			global $wpdb;
			$admin = get_current_user_id();
			$made  = YSAgentRepository::create( [ 'name' => 'ysmcp03-150-' . strtolower( wp_generate_password( 5, false, false ) ), 'user_id' => $admin ], $admin );
			if ( is_wp_error( $made ) ) {
				return '建代理失敗：' . $made->get_error_message();
			}
			$agent = (int) $made[0];
			$mask  = YSSecretMasker::mask_string( 'ysmcp03fake' );
			YSGrantRepository::replace( $agent, [ 'ys-mcp/yscart-settings-get' => 'auto', 'ys-mcp/yscart-settings-update' => 'auto', 'ys-mcp/yscart-product-update' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
			$call = static function ( string $tool, array $in ) use ( $agent ): array {
				YSRequestContext::set( YSAgentRepository::find( $agent ), '127.0.0.1' );
				$res = YSToolCaller::call( 1508, [ 'name' => YSAbilityPolicy::tool_name( 'ys-mcp/' . $tool ), 'arguments' => $in ] );
				$r   = (array) ( $res['result'] ?? [] );
				return [ 'data' => (array) ( $r['structuredContent'] ?? [] ), 'text' => (string) ( $r['content'][0]['text'] ?? ( $res['error']['message'] ?? '' ) ) ];
			};
			$open = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}ys_mcp_approvals WHERE agent_id = %d", $agent ) ); // phpcs:ignore WordPress.DB
			$set  = static fn( string $to, string $from ): array => [ 'section' => 'store_security', 'changes' => [ 'ys_ec_rl_max[token_auth]' => $to ], 'expected' => [ 'ys_ec_rl_max[token_auth]' => $from ] ];
			try {
				$read = array_column( (array) ( $call( 'yscart-settings-get', [ 'section' => 'store_security' ] )['data']['fields'] ?? [] ), 'value', 'name' );
				$now  = (string) ( $read['ys_ec_rl_max[token_auth]'] ?? '' );
				$a    = $call( 'yscart-settings-update', $set( $mask, $now ) );
				$b    = $call( 'yscart-settings-update', $set( '7', $mask ) );
				$c    = $call( 'yscart-product-update', [ 'product_id' => 1, 'expected_hash' => str_repeat( '0', 32 ), 'title' => '測試 ' . $mask ] );
				$none = $open();
				$d    = $call( 'yscart-settings-update', $set( (string) ( (int) $now + 1 ), $now ) );
				$one  = $open();
			} finally {
				$wpdb->delete( $wpdb->prefix . 'ys_mcp_approvals', [ 'agent_id' => $agent ] ); // phpcs:ignore WordPress.DB
				$wpdb->delete( $wpdb->prefix . 'ys_mcp_grants', [ 'agent_id' => $agent ] ); // phpcs:ignore WordPress.DB
				$wpdb->delete( $wpdb->prefix . 'ys_mcp_agents', [ 'id' => $agent ] ); // phpcs:ignore WordPress.DB
				YSRequestContext::clear();
			}
			$bad = $t_all(
				[
					'次數讀得到原值'   => 1 === preg_match( '/^\d+$/', $now ),
					'新的值是遮蔽字樣' => 'ys_mcp_masked_value' === ( $a['data']['code'] ?? '' ) && false !== mb_strpos( $a['text'], 'changes › ys_ec_rl_max[token_auth]' ),
					'現在的值也擋'     => 'ys_mcp_masked_value' === ( $b['data']['code'] ?? '' ) && false !== mb_strpos( $b['text'], 'expected › ' ),
					'商品也擋'         => 'ys_mcp_masked_value' === ( $c['data']['code'] ?? '' ) && false !== mb_strpos( $c['text'], '「title」' ),
					'都沒有開單'       => 0 === $none,
					'照常的內容會開單' => 1 === $one && (int) ( $d['data']['approval_id'] ?? 0 ) > 0,
				]
			);
			return true === $bad ? true : $bad . ' ' . $t_json( [ $now, $a, $b, $c, $none, $one, mb_substr( $d['text'], 0, 300 ) ] );
		}
	);
	$t_try(
		'[M2] 列印設定：改一次、讀回、再改回來，前後一模一樣；同一張核准單不會叫人先備份資料庫',
		static function () use ( $t_all, $t_dump ) {
			$read = static function (): array {
				$got = YSCartSettingsTools::get( [ 'section' => 'print_settings' ] );
				return is_wp_error( $got ) ? [] : array_column( $got['fields'], 'value', 'name' );
			};
			$old  = $read();
			$days = (string) ( $old['temp_retention_days'] ?? '' );
			$new  = '7' === $days ? '8' : '7';
			$ask  = static function ( string $to, string $from ) {
				$in = [
					'section'  => 'print_settings',
					'changes'  => [ 'temp_retention_days' => $to ],
					'expected' => [ 'temp_retention_days' => $from ],
				];
				$ok = YSCartSettingsTools::validate_update( $in );
				return is_wp_error( $ok ) ? [ $ok, null ] : [ YSCartSettingsTools::preview_update( $in ), YSCartSettingsTools::update( $in ) ];
			};
			if ( '' === $days ) {
				return '讀不到列印設定';
			}
			[ $card, $did ] = $ask( $new, $days );
			$mid            = $read();
			[ , $back ]     = $ask( $days, $new );
			$all            = function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : [];
			$plain          = array_keys( array_filter( $all, static fn( $a ): bool => YSAbilityPolicy::is_reversible( $a ) ) );
			$bad            = $t_all(
				[
					'核准單'       => is_array( $card ) && 1 === count( $card['rows'] ) && $days . ' → ' . $new === $card['rows'][0]['value'],
					'改好了'       => is_array( $did ) && true === $did['readback']['verified'] && $new === ( $mid['temp_retention_days'] ?? '' ) && [ 'temp_retention_days' ] === array_keys( array_diff_assoc( array_map( 'wp_json_encode', $old ), array_map( 'wp_json_encode', $mid ) ) ),
					'改回來'       => is_array( $back ) && true === $back['readback']['verified'] && $old === $read(),
					'不叫人先備份' => [ 'ys-mcp/yscart-settings-update' ] === array_values( array_diff( $plain, [ 'ys-mcp/yscache-settings-update' ] ) ) && in_array( YSPreBackup::plan( $all['ys-mcp/yscart-settings-update'], 'destructive' )['note'], [ '', YSPreBackup::NOTE_WILL_BACKUP ], true ) && '' !== YSPreBackup::plan( $all['ys-mcp/yscart-order-refund'] ?? $all['ys-mcp/post-trash'], 'destructive' )['note'],
				]
			);
			return true === $bad ? true : $bad . ' ' . $t_dump( $card ) . $t_dump( $did ) . $t_dump( $back ) . $t_dump( $plain );
		}
	);
	$t_try(
		'[M3] 限制規則走一次核准：核准後前面的規則被刪掉，不會改到別條；沒有被動過的照做，同一次刪一條、改一條也對得上',
		static function () use ( $t_all, $t_json ) {
			global $wpdb;
			$admin = get_current_user_id();
			$made  = YSAgentRepository::create( [ 'name' => 'ysmcp03-150-' . strtolower( wp_generate_password( 5, false, false ) ), 'user_id' => $admin ], $admin );
			if ( is_wp_error( $made ) ) {
				return '建代理失敗：' . $made->get_error_message();
			}
			$agent = (int) $made[0];
			YSGrantRepository::replace( $agent, [ 'ys-mcp/yscart-settings-get' => 'auto', 'ys-mcp/yscart-settings-update' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
			$call = static function ( string $tool, array $in ) use ( $agent ): array {
				YSRequestContext::set( YSAgentRepository::find( $agent ), '127.0.0.1' );
				$res = YSToolCaller::call( 1503, [ 'name' => YSAbilityPolicy::tool_name( 'ys-mcp/' . $tool ), 'arguments' => [ 'section' => 'restriction_rules' ] + $in ] );
				$r   = (array) ( $res['result'] ?? [] );
				return [ 'ok' => empty( $r['isError'] ) && ! isset( $res['error'] ), 'data' => (array) ( $r['structuredContent'] ?? [] ), 'text' => (string) ( $r['content'][0]['text'] ?? ( $res['error']['message'] ?? '' ) ) ];
			};
			$ask  = static function ( array $in ) use ( $call, $admin ): array { // 開核准單並核准，回帶單號的輸入。
				$r  = $call( 'yscart-settings-update', $in );
				$id = (int) ( $r['data']['approval_id'] ?? 0 );
				if ( $id <= 0 ) {
					throw new \RuntimeException( '沒有開核准單：' . mb_substr( $r['text'], 0, 400 ) );
				}
				YSApprovalRepository::approve( $id, $admin, 24 );
				return $in + [ '_ys_approval_id' => $id ];
			};
			$do   = static fn( array $in ): array => $call( 'yscart-settings-update', $in );
			$look = static function () use ( $call ): array { // 測試規則：名稱 => [ 列, 內容, 啟用 ]。
				$g   = $call( 'yscart-settings-get', [] )['data'];
				$v   = array_column( (array) ( $g['fields'] ?? [] ), 'value', 'name' );
				$out = [];
				foreach ( (array) ( $g['rows'] ?? [] ) as $row ) {
					$name = (string) ( $v[ $row['row'] . '[name]' ] ?? '' );
					if ( 0 === strpos( $name, 'ysmcp03 ' ) ) {
						$out[ $name ] = [ 'row' => $row, 'on' => $v[ $row['row'] . '[enabled]' ] ?? null ];
					}
				}
				return $out;
			};
			[ $pid, $two ] = array_pad( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}ys_ec_products WHERE status = 'publish' ORDER BY id LIMIT 2" ), 2, '' ); // phpcs:ignore WordPress.DB
			if ( '' === $two ) {
				return '網站上要有兩個上架的商品';
			}
			$add  = (array) ( $call( 'yscart-settings-get', [] )['data']['can_add'][0]['fields'] ?? [] );
			$pays = [];
			foreach ( $add as $f ) {
				foreach ( 'rules[__i__][target_ids][]' === $f['name'] ? (array) $f['choices'] : [] as $c ) {
					$pays = array_merge( $pays, '付款方式' === ( $c['info'] ?? '' ) ? [ $c['value'] ] : [] );
				}
			}
			$new  = static fn( string $i, string $name ): array => [ "rules[{$i}][name]" => $name, "rules[{$i}][enabled]" => false, "rules[{$i}][rule_type]" => 'block_payment', "rules[{$i}][target_ids][]" => [ $pays[0] ], "rules[{$i}][condition_type]" => 'product', "rules[{$i}][condition_values]" => $pid ];
			$name = static fn( array $one ): string => $one['row']['row'] . '[name]';
			$got  = [];
			try {
				$got['新增'] = $do( $ask( [ 'changes' => $new( 'new1', 'ysmcp03 甲' ) + $new( 'new2', 'ysmcp03 乙' ) + $new( 'new3', 'ysmcp03 丙' ) ] ) );
				$at          = $look();
				// 核准「乙改名」之後，甲先被另一張核准單刪掉：乙的號碼變成丙的。
				$edit        = $ask( [ 'changes' => [ $name( $at['ysmcp03 乙'] ) => 'ysmcp03 乙改' ], 'expected' => [ $name( $at['ysmcp03 乙'] ) => 'ysmcp03 乙' ] ] );
				$type        = $at['ysmcp03 乙']['row']['row'] . '[condition_values]';
				$quiet       = $ask( [ 'changes' => [ $type => $pid . ', ' . $two ], 'expected' => [ $type => $pid ] ] ); // 這一格每一條的值都一樣，只比這一格看不出來。
				$got['刪甲'] = $do( $ask( [ 'remove_rows' => [ $at['ysmcp03 甲']['row'] ] ] ) );
				$got['改名'] = $do( $edit );
				$got['同值'] = $do( $quiet );
				$mid         = $look();
				// 重讀後，同一次刪掉乙、改丙。
				$on          = $name( $mid['ysmcp03 丙'] );
				$got['一起'] = $do( $ask( [ 'changes' => [ $on => 'ysmcp03 丙改' ], 'expected' => [ $on => 'ysmcp03 丙' ], 'remove_rows' => [ $mid['ysmcp03 乙']['row'] ] ] ) );
				$end         = $look();
			} finally {
				foreach ( array_reverse( $look() ) as $one ) { // 從後面刪起，號碼不會變。
					$do( $ask( [ 'remove_rows' => [ $one['row'] ] ] ) );
				}
				$left = $look();
				$wpdb->delete( $wpdb->prefix . 'ys_mcp_grants', [ 'agent_id' => $agent ] ); // phpcs:ignore WordPress.DB
				$wpdb->delete( $wpdb->prefix . 'ys_mcp_agents', [ 'id' => $agent ] ); // phpcs:ignore WordPress.DB
				YSRequestContext::clear();
			}
			$bad = $t_all(
				[
					'新增三條'       => $got['新增']['ok'] && 3 === count( $at ),
					'刪掉甲'         => $got['刪甲']['ok'],
					'改名不送'       => ! $got['改名']['ok'] && 'ys_mcp_yscart_content_changed' === ( $got['改名']['data']['code'] ?? '' ),
					'值一樣也不送'   => ! $got['同值']['ok'] && 'ys_mcp_yscart_content_changed' === ( $got['同值']['data']['code'] ?? '' ) && false !== mb_strpos( $got['同值']['text'], 'ysmcp03 丙' ),
					'乙跟丙都沒有動' => [ 'ysmcp03 乙', 'ysmcp03 丙' ] === array_keys( $mid ),
					'一起刪又改'     => $got['一起']['ok'] && true === ( $got['一起']['data']['readback']['verified'] ?? null ) && [ 'ysmcp03 丙改' ] === array_keys( $end ),
					'清乾淨'         => [] === $left,
				]
			);
			return true === $bad ? true : $bad . ' ' . $t_json( [ array_map( static fn( array $r ): string => ( $r['ok'] ? '✓' : '✗' ) . mb_substr( $r['text'], 0, 260 ), $got ), array_keys( $mid ), array_keys( $end ), array_keys( $left ) ] );
		}
	);
	$t_try(
		'[M4] 階梯折扣走一次核准：三條規則折一樣多，核准後第一條被刪掉，不會改到別條；重讀再送改得到要改的那一條；沒讀過的不開核准單',
		static function () use ( $t_all, $t_json ) {
			global $wpdb;
			$admin = get_current_user_id();
			$made  = YSAgentRepository::create( [ 'name' => 'ysmcp03-150-' . strtolower( wp_generate_password( 5, false, false ) ), 'user_id' => $admin ], $admin );
			if ( is_wp_error( $made ) ) {
				return '建代理失敗：' . $made->get_error_message();
			}
			$agent = (int) $made[0];
			YSGrantRepository::replace( $agent, [ 'ys-mcp/yscart-admin-form-get' => 'auto', 'ys-mcp/yscart-promotion-create' => 'auto', 'ys-mcp/yscart-promotion-update' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
			$call  = static function ( string $tool, array $in ) use ( $agent ): array {
				YSRequestContext::set( YSAgentRepository::find( $agent ), '127.0.0.1' );
				$res = YSToolCaller::call( 1504, [ 'name' => YSAbilityPolicy::tool_name( 'ys-mcp/' . $tool ), 'arguments' => [ 'kind' => 'discount' ] + $in ] );
				$r   = (array) ( $res['result'] ?? [] );
				return [ 'ok' => empty( $r['isError'] ) && ! isset( $res['error'] ), 'data' => (array) ( $r['structuredContent'] ?? [] ), 'text' => (string) ( $r['content'][0]['text'] ?? ( $res['error']['message'] ?? '' ) ) ];
			};
			$t     = $wpdb->prefix . 'ys_ec_discount';
			$rules = static fn( int $id ): array => array_map( static fn( array $r ): string => (float) $r['threshold_amount'] . ' 折 ' . (float) $r['discount_value'], (array) $wpdb->get_results( $wpdb->prepare( "SELECT threshold_amount, discount_value FROM {$t}_rules WHERE discount_id = %d ORDER BY threshold_amount", $id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB
			$in    = [ 'title' => 'ysmcp03 階梯折扣', 'type' => 'step_discount' ];
			foreach ( [ 500, 1000, 2000 ] as $i => $from ) {
				$in += [ 'rules[new' . ( $i + 1 ) . '][threshold_amount]' => (string) $from, 'rules[new' . ( $i + 1 ) . '][discount_method]' => 'fixed', 'rules[new' . ( $i + 1 ) . '][discount_value]' => '50' ];
			}
			$got = [];
			$see = [];
			$id  = 0;
			try {
				$got['建立'] = $call( 'yscart-promotion-create', [ 'fields' => $in ] );
				$id          = (int) ( $got['建立']['data']['id'] ?? 0 );
				if ( $id <= 0 ) {
					return '沒有建立：' . mb_substr( $got['建立']['text'], 0, 600 );
				}
				$see['建立'] = $rules( $id );
				$edit        = static fn( string $cell ): array => [ 'id' => $id, 'changes' => [ $cell => '80' ], 'expected' => [ $cell => '50' ] ];
				$ask         = static function ( array $in ) use ( $call, $admin, &$got ): array {
					$r  = $call( 'yscart-promotion-update', $in );
					$ap = (int) ( $r['data']['approval_id'] ?? 0 );
					if ( $ap <= 0 ) {
						throw new \RuntimeException( '沒有開核准單：' . mb_substr( $r['text'], 0, 400 ) );
					}
					YSApprovalRepository::approve( $ap, $admin, 24 );
					return $in + [ '_ys_approval_id' => $ap ];
				};
				$find          = static function () use ( $call, $id ): string { // 滿 1000 的那一條現在是第幾列（YS CART 存檔時會照門檻排）。
					foreach ( (array) ( $call( 'yscart-admin-form-get', [ 'id' => $id ] )['data']['fields'] ?? [] ) as $f ) {
						if ( 1 === preg_match( '/^(rules\[\d+\])\[threshold_amount\]$/', $f['name'], $hit ) && 1000.0 === (float) $f['value'] ) {
							return $hit[1];
						}
					}
					return '';
				};
				$got['沒讀過'] = $call( 'yscart-promotion-update', $edit( 'rules[1][discount_value]' ) );
				$was           = $find();
				$two           = $ask( $edit( $was . '[discount_value]' ) );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$t}_rules WHERE discount_id = %d ORDER BY sort_order, id LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB
				$see['剩下']           = $rules( $id );
				$got['刪掉第一條之後'] = $call( 'yscart-promotion-update', $two );
				$see['沒有改到別條']   = $rules( $id );
				$now                   = $find();
				$got['重讀再送']       = $call( 'yscart-promotion-update', $ask( $edit( $now . '[discount_value]' ) ) );
				$see['改好了']         = $rules( $id );
				$got['改過沒重讀']     = $call( 'yscart-promotion-update', $edit( 'rules[1][discount_value]' ) );
				$find();
				$got['沒有這個號碼']   = $call( 'yscart-promotion-update', $edit( 'rules[2][discount_value]' ) );
				$last                  = $ask( $edit( 'rules[1][discount_value]' ) );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$t}_rules WHERE discount_id = %d ORDER BY sort_order, id LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB
				$see['剩一條']         = $rules( $id );
				$got['那一列不見了']   = $call( 'yscart-promotion-update', $last );
				$see['沒有多一條']     = $rules( $id );
			} finally {
				if ( $id > 0 && $in['title'] === $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$t}s WHERE id = %d", $id ) ) ) { // phpcs:ignore WordPress.DB
					$wpdb->delete( $t . '_rules', [ 'discount_id' => $id ] ); // phpcs:ignore WordPress.DB
					$wpdb->delete( $t . 's', [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
				}
				$wpdb->delete( $wpdb->prefix . 'ys_mcp_grants', [ 'agent_id' => $agent ] ); // phpcs:ignore WordPress.DB
				$wpdb->delete( $wpdb->prefix . 'ys_mcp_agents', [ 'id' => $agent ] ); // phpcs:ignore WordPress.DB
				YSRequestContext::clear();
			}
			$bad = $t_all(
				[
					'三條都是折 50'  => [ '500 折 50', '1000 折 50', '2000 折 50' ] === $see['建立'],
					'沒讀過不開單'   => ! $got['沒讀過']['ok'] && 'ys_mcp_yscart_read_first' === ( $got['沒讀過']['data']['code'] ?? '' ),
					'號碼往前移了'   => 'rules[1]' === $was && 'rules[0]' === $now,
					'換了一條就不送' => ! $got['刪掉第一條之後']['ok'] && 'ys_mcp_yscart_content_changed' === ( $got['刪掉第一條之後']['data']['code'] ?? '' ),
					'沒有改到別條'   => 2 === count( $see['剩下'] ) && $see['剩下'] === $see['沒有改到別條'],
					'改到對的那一條' => $got['重讀再送']['ok'] && str_replace( '1000 折 50', '1000 折 80', $see['剩下'] ) === $see['改好了'],
					'改過要重讀'     => 'ys_mcp_yscart_read_first' === ( $got['改過沒重讀']['data']['code'] ?? '' ),
					'沒讀到的號碼'   => 'ys_mcp_yscart_content_changed' === ( $got['沒有這個號碼']['data']['code'] ?? '' ) && false !== strpos( $got['沒有這個號碼']['text'], 'new1' ),
					'不見了就不送'   => ! $got['那一列不見了']['ok'] && 'ys_mcp_yscart_content_changed' === ( $got['那一列不見了']['data']['code'] ?? '' ),
					'沒有多出一條'   => 1 === count( $see['剩一條'] ) && $see['剩一條'] === $see['沒有多一條'],
				]
			);
			return true === $bad ? true : $bad . ' ' . $t_json( [ $see, array_map( static fn( array $r ): string => ( $r['ok'] ? '✓' : '✗' ) . mb_substr( $r['text'], 0, 260 ), $got ) ] );
		}
	);
}

// ═══════════════ V 文件與版本 ═══════════════

$t_file = static fn( string $path ): string => (string) file_get_contents( dirname( __DIR__ ) . '/' . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
$t_try(
	'[V1] 版本 1.5.0 以上；CHANGELOG、README、guides 寫了新的設定工具',
	static function () use ( $t_file, $t_says, $t_all ) {
		preg_match( '/^ \* Version:\s*([0-9.]+)/m', $t_file( 'ys-mcp.php' ), $v );
		return $t_all(
			[
				'版本'      => version_compare( $v[1] ?? '0', '1.5.0', '>=' ) && ( ! defined( 'YS_MCP_VERSION' ) || $v[1] === YS_MCP_VERSION ),
				'CHANGELOG' => $t_says( $t_file( 'CHANGELOG.md' ), [ '## 1.5.0', 'yscart-settings-sections', 'remove_rows', '限制規則', '供應商' ] ),
				'guides'    => $t_says( $t_file( 'guides/yscart.md' ), [ '### 設定', 'yscart-settings-get', 'expected', 'can_add', 'remove_rows', 'page_url' ] ),
				'README'    => $t_says( $t_file( 'README.md' ), [ 'yscart-settings-update' ] ),
			]
		);
	}
);
$t_try(
	'[V2] 拿掉的頭像開關、舊的內部方法不再出現在程式與說明裡',
	static function () use ( $t_file ) {
		$root = dirname( __DIR__ );
		$bad  = [];
		foreach ( array_merge( glob( $root . '/src/Tools/YSCart/*.php' ), glob( $root . '/guides/*.md' ) ) as $path ) {
			$text = $t_file( substr( $path, strlen( $root ) + 1 ) );
			foreach ( [ 'show_avatar', 'YSCartSettingsTools::SECTIONS', 'field_write_error', 'GUARDED_GROUPS' ] as $word ) {
				if ( false !== strpos( $text, $word ) ) {
					$bad[] = basename( $path ) . '：' . $word;
				}
			}
		}
		return [] === $bad ? true : implode( '、', $bad );
	}
);

echo "\n{$t_pass} PASS，{$t_fail} FAIL，{$t_skip} SKIP\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
