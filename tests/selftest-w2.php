<?php
/**
 * YS MCP v0.2 W2 自我測試（YS CART 全支援的純邏輯）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-w2.php
 * 不寫資料庫、不開 loopback：表單解析與改值、秘密與憑證判斷、遮蔽、輸入驗證、SSRF 判斷、圖片格式、
 * 設定區塊與 add-on 動作的驗證（只走 plan，不送出）、工具清單的風險與核准。
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\Core\YSMediaUploader;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartAddonTools;
use YangSheep\MCP\Tools\YSCart\YSCartAdminSession;
use YangSheep\MCP\Tools\YSCart\YSCartCustomerTools;
use YangSheep\MCP\Tools\YSCart\YSCartForm;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;
use YangSheep\MCP\Tools\YSCart\YSCartMedia;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartPack;
use YangSheep\MCP\Tools\YSCart\YSCartRecordTools;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsTools;

$ys_w2_fail  = 0;
$ys_w2_pass  = 0;
$ys_w2_check = static function ( string $label, bool $ok ) use ( &$ys_w2_fail, &$ys_w2_pass ): void {
	if ( $ok ) {
		++$ys_w2_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_w2_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_w2_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';

foreach ( [ YSCartForm::class, YSCartFormOps::class, YSCartMedia::class, YSCartAddonTools::class, YSCartSettingsTools::class, YSCartRecordTools::class, YSCartOrderTools::class, YSCartCustomerTools::class, YSCartPack::class ] as $ys_w2_class ) {
	if ( ! class_exists( $ys_w2_class ) ) {
		echo "FAIL  類別不存在：{$ys_w2_class}\n";
		exit( 1 );
	}
}

// ── 表單解析 ─────────────────────────────────────
$ys_w2_html = <<<'HTML'
<html><body>
<form method="get" action="admin.php"><input name="page" value="x"><input name="s" value=""></form>
<form id="f1" method="post" action="">
  <input type="hidden" name="_ys_nonce" value="abc">
  <label for="t1">名稱</label><input id="t1" type="text" name="title" value="舊名稱">
  <input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" checked>
  <input type="checkbox" name="methods[]" value="a" checked><input type="checkbox" name="methods[]" value="b">
  <select name="mode"><option value="x">X</option><option value="y" selected>Y</option></select>
  <input type="password" name="api_key" value="sekret">
  <input type="text" name="payuni_merchant_id" value="MER123456">
  <input type="text" name="locked" value="1" disabled>
  <textarea name="note">a
b</textarea>
  <button type="submit" name="save" value="1">儲存</button>
</form>
<template><input type="text" name="rules[__i__][amount]" value=""></template>
</body></html>
HTML;
$ys_w2_form = YSCartForm::from_html( $ys_w2_html, 'https://example.test/wp-admin/admin.php?page=x', [ 'id' => 'f1' ] );
$ys_w2_check( '表單：用 id 找到 POST 表單', null !== $ys_w2_form && 'post' === $ys_w2_form->method );
$ys_w2_check( '表單：method 條件（get 表單不會被 post 條件選到）', null === YSCartForm::from_html( $ys_w2_html, 'https://example.test/', [ 'method' => 'post', 'has_field' => 's' ] ) );
$ys_w2_check( '表單：method 條件（get 表單用 get 選得到）', null !== YSCartForm::from_html( $ys_w2_html, 'https://example.test/', [ 'method' => 'get', 'has_field' => 's' ] ) );
if ( null !== $ys_w2_form ) {
	$ys_w2_check( '欄位：單一 checkbox 是 bool', true === $ys_w2_form->field( 'enabled' )['value'] && 'checkbox' === $ys_w2_form->field( 'enabled' )['kind'] );
	$ys_w2_check( '欄位：name[] 是群組、值是陣列', 'checkbox_group' === $ys_w2_form->field( 'methods[]' )['kind'] && [ 'a' ] === $ys_w2_form->field( 'methods[]' )['value'] );
	$ys_w2_check( '欄位：select 值與選項', 'y' === $ys_w2_form->field( 'mode' )['value'] && 2 === count( $ys_w2_form->field( 'mode' )['choices'] ) );
	$ys_w2_check( '欄位：label 對得到', '名稱' === $ys_w2_form->field( 'title' )['label'] );
	$ys_w2_check( '樣板列：收進 row_templates', null !== $ys_w2_form->template_for( 'rules[new1][amount]' ) );

	$ys_w2_fields = YSCartFormOps::fields( $ys_w2_form );
	$ys_w2_by     = [];
	foreach ( $ys_w2_fields as $ys_w2_f ) {
		$ys_w2_by[ $ys_w2_f['name'] ] = $ys_w2_f;
	}
	$ys_w2_check( '讀取：秘密欄位不回值、不可寫', array_key_exists( 'api_key', $ys_w2_by ) && null === $ys_w2_by['api_key']['value'] && false === $ys_w2_by['api_key']['writable'] && ! empty( $ys_w2_by['api_key']['secret'] ) );
	$ys_w2_check( '讀取：憑證遮蔽到剩後 4 碼、不可寫', '••••3456' === $ys_w2_by['payuni_merchant_id']['value'] && false === $ys_w2_by['payuni_merchant_id']['writable'] );
	$ys_w2_check( '讀取：nonce 不列出', ! array_key_exists( '_ys_nonce', $ys_w2_by ) );
	$ys_w2_check( '讀取：按鈕不列出', ! array_key_exists( 'save', $ys_w2_by ) );
	$ys_w2_check( '讀取：disabled 欄位不可寫', false === $ys_w2_by['locked']['writable'] );
	$ys_w2_check( '讀取：一般欄位可寫', true === $ys_w2_by['title']['writable'] && true === $ys_w2_by['enabled']['writable'] );
	$ys_w2_hash = YSCartFormOps::hash( $ys_w2_form );
	$ys_w2_check( 'hash：32 碼、不含秘密值', 32 === strlen( $ys_w2_hash ) );

	// expected 比對
	$ys_w2_check( 'expected：相同就過', true === YSCartFormOps::check_expected( $ys_w2_form, [ 'title' => '舊名稱', 'enabled' => true, 'methods[]' => [ 'a' ], 'mode' => 'y' ] ) );
	$ys_w2_check( 'expected：不同就拒絕', 'ys_mcp_yscart_content_changed' === $ys_w2_code( YSCartFormOps::check_expected( $ys_w2_form, [ 'title' => '別的' ] ) ) );
	$ys_w2_check( 'expected：換行 CRLF 與 LF 視為相同', true === YSCartFormOps::check_expected( $ys_w2_form, [ 'note' => "a\r\nb" ] ) );

	// 套用
	$ys_w2_check( '套用：秘密欄位拒絕', 'ys_mcp_yscart_secret_field' === $ys_w2_code( YSCartFormOps::apply( $ys_w2_form, [ 'api_key' => 'x' ] ) ) );
	$ys_w2_check( '套用：憑證拒絕', 'ys_mcp_yscart_credential_field' === $ys_w2_code( YSCartFormOps::apply( $ys_w2_form, [ 'payuni_merchant_id' => 'x' ] ) ) );
	$ys_w2_check( '套用：hidden 系統欄位拒絕', 'ys_mcp_yscart_field_readonly' === $ys_w2_code( YSCartFormOps::apply( $ys_w2_form, [ '_ys_nonce' => 'x' ] ) ) );
	$ys_w2_check( '套用：disabled 拒絕', 'ys_mcp_yscart_field_disabled' === $ys_w2_code( YSCartFormOps::apply( $ys_w2_form, [ 'locked' => '2' ] ) ) );
	$ys_w2_check( '套用：表單上沒有的欄位拒絕', 'ys_mcp_yscart_field_missing' === $ys_w2_code( YSCartFormOps::apply( $ys_w2_form, [ 'nope' => '1' ] ) ) );
	$ys_w2_check( '套用：select 不在選項內拒絕', 'ys_mcp_yscart_bad_choice' === $ys_w2_code( YSCartFormOps::apply( $ys_w2_form, [ 'mode' => 'z' ] ) ) );
	$ys_w2_check( '套用：群組勾選不在選項內拒絕', 'ys_mcp_yscart_bad_choice' === $ys_w2_code( YSCartFormOps::apply( $ys_w2_form, [ 'methods[]' => [ 'c' ] ] ) ) );
	$ys_w2_ok = YSCartFormOps::apply( $ys_w2_form, [ 'title' => '新名稱', 'enabled' => false, 'methods[]' => [ 'b' ], 'mode' => 'x', 'rules[new1][amount]' => '100' ] );
	$ys_w2_pairs = $ys_w2_form->pairs( [ 'save', '1' ] );
	$ys_w2_flat  = array_map( static fn( $p ) => $p[0] . '=' . $p[1], $ys_w2_pairs );
	$ys_w2_check( '送出：改的欄位照新值', true === $ys_w2_ok && in_array( 'title=新名稱', $ys_w2_flat, true ) && in_array( 'mode=x', $ys_w2_flat, true ) );
	$ys_w2_check( '送出：checkbox 取消勾選時只留 hidden 0', in_array( 'enabled=0', $ys_w2_flat, true ) && ! in_array( 'enabled=1', $ys_w2_flat, true ) );
	$ys_w2_check( '送出：群組只送勾的', in_array( 'methods[]=b', $ys_w2_flat, true ) && ! in_array( 'methods[]=a', $ys_w2_flat, true ) );
	$ys_w2_check( '送出：沒動的欄位原值照送（含秘密原值、nonce）', in_array( '_ys_nonce=abc', $ys_w2_flat, true ) && in_array( 'api_key=sekret', $ys_w2_flat, true ) && in_array( 'payuni_merchant_id=MER123456', $ys_w2_flat, true ) );
	$ys_w2_check( '送出：disabled 欄位不送', ! in_array( 'locked=1', $ys_w2_flat, true ) );
	$ys_w2_check( '送出：樣板新列有送', in_array( 'rules[new1][amount]=100', $ys_w2_flat, true ) );
	$ys_w2_check( '送出：按鈕只送指定那顆', in_array( 'save=1', $ys_w2_flat, true ) );
}

// ── 秘密、憑證、遮蔽 ─────────────────────────────────
foreach ( [ 'payuni_hash_key', 'payuni_hash_iv', 'shopline_api_key', 'shopline_sandbox_sign_key', 'shopline_client_key', 'test_password', 'ys_ec_ecpay_payment_credit_check_code', 'webhook_secret', 'access_token' ] as $ys_w2_n ) {
	$ys_w2_check( "秘密欄位：{$ys_w2_n}", YSCartFormOps::is_secret( $ys_w2_n ) );
}
foreach ( [ 'payuni_merchant_id', 'ys_ec_ecpay_logistics_b2c_home_source', 'live_company', 'customer_code', 'bank_methods[ys_ec_bank_transfer][account_no]', 'bank_methods[x][bank_code]', 'shopline_apple_verify_env' ] as $ys_w2_n ) {
	$ys_w2_check( "憑證欄位：{$ys_w2_n}", YSCartFormOps::is_credential( $ys_w2_n ) );
}
foreach ( [ 'shop_name', 'shipping_base_fee[ys_ec_payuni_ship_711]', 'gateway_enabled[]', 'discount_apply_mode', 'credit_expire_days', 'payuni_test_mode' ] as $ys_w2_n ) {
	$ys_w2_check( "一般欄位：{$ys_w2_n}", ! YSCartFormOps::is_secret( $ys_w2_n ) && ! YSCartFormOps::is_credential( $ys_w2_n ) );
}
$ys_w2_check( '遮蔽：4 碼以內全遮', '•••' === YSCartFormOps::mask_tail( 'abc' ) && '' === YSCartFormOps::mask_tail( '' ) );
$ys_w2_check( '輸入：changes 不是物件拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartFormOps::check_input( 'x', [] ) ) );
$ys_w2_check( '輸入：changes 太多拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartFormOps::check_input( array_fill_keys( array_map( static fn( $i ) => 'f' . $i, range( 1, 81 ) ), 1 ), [] ) ) );
$ys_w2_check( '輸入：少 expected 拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartFormOps::require_expected( [ 'a' => 1 ], [], static fn( $n ) => false ) ) );
$ys_w2_check( '輸入：新列欄位不用 expected', true === YSCartFormOps::require_expected( [ 'rules[new1][a]' => 1 ], [], static fn( $n ) => false !== strpos( $n, '[new' ) ) );
$ys_w2_diff = YSCartFormOps::diff_rows( [ 'a' => 2, 'b' => 'x' ], [ 'a' => 1, 'b' => 'x' ] );
$ys_w2_check( '預覽：前後值列、只有變動的進摘要', 2 === count( $ys_w2_diff['rows'] ) && [ 'a' ] === $ys_w2_diff['parts'] && '1 → 2' === $ys_w2_diff['rows'][0]['value'] );

// ── 圖片網址（SSRF）：v0.2 int2 起商品圖走核心 YSMediaUploader（同一套位址、網址、類型規則；DNS rebinding 見 selftest-int2） ──
foreach ( [ '127.0.0.1', '10.1.2.3', '172.16.0.5', '172.16.100.55', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '::1', 'fc00::1', 'fe80::1', '::ffff:127.0.0.1' ] as $ys_w2_ip ) {
	$ys_w2_check( "內網或保留位址拒絕：{$ys_w2_ip}", true === YSMediaUploader::is_blocked_ip( $ys_w2_ip ) );
}
$ys_w2_check( '公開位址可以：8.8.8.8', false === YSMediaUploader::is_blocked_ip( '8.8.8.8' ) );
foreach ( [ 'ftp://example.com/a.jpg', 'file:///etc/passwd', 'http://user:pw@example.com/a.jpg', 'http://example.com:8080/a.jpg', 'gopher://x/' ] as $ys_w2_u ) {
	$ys_w2_check( "網址拒絕：{$ys_w2_u}", is_wp_error( YSMediaUploader::validate_url( $ys_w2_u ) ) );
}
$ys_w2_admins = get_users(
	[
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	]
);
$ys_w2_prev_user = get_current_user_id();
wp_set_current_user( (int) ( $ys_w2_admins[0] ?? 0 ) ); // 從網址下載商品圖要 upload_files。
foreach ( [ 'http://127.0.0.1/a.png', 'http://localhost/a.png', 'http://172.16.100.55/a.png', 'http://[::1]/a.png' ] as $ys_w2_h ) {
	$ys_w2_check( "商品圖網址拒絕（走核心）：{$ys_w2_h}", 'ys_mcp_address_not_permitted' === $ys_w2_code( YSCartMedia::resolve( [ 'url' => $ys_w2_h ], '主圖' ) ) );
}
wp_set_current_user( $ys_w2_prev_user );

// ── add-on 回傳遮蔽與白名單 ─────────────────────────────
$ys_w2_clean = YSCartAddonTools::clean( [ 'email' => 'someone@example.com', 'phone' => '0912345678', 'webhook_secret' => 'abc', 'api_key' => '', 'nested' => [ 'display_name' => '王小明', 'amount' => 100 ] ], false );
$ys_w2_check( 'add-on 遮蔽：Email', 'someone@example.com' !== $ys_w2_clean['email'] && false !== strpos( (string) $ys_w2_clean['email'], '@' ) );
$ys_w2_check( 'add-on 遮蔽：秘密一律遮', '（已設定，不回傳）' === $ys_w2_clean['webhook_secret'] && '（未設定）' === $ys_w2_clean['api_key'] );
$ys_w2_check( 'add-on 遮蔽：巢狀姓名遮、金額不動', '王小明' !== $ys_w2_clean['nested']['display_name'] && 100 === $ys_w2_clean['nested']['amount'] );
$ys_w2_raw = YSCartAddonTools::clean( [ 'email' => 'someone@example.com', 'token' => 't' ], true );
$ys_w2_check( 'add-on 遮蔽：include_pii 時個資照回、秘密仍遮', 'someone@example.com' === $ys_w2_raw['email'] && '（已設定，不回傳）' === $ys_w2_raw['token'] );
$ys_w2_check( 'add-on 寫入：沒有動錢的動作', [] === array_filter( array_keys( YSCartAddonTools::WRITE ), static fn( $a ) => 1 === preg_match( '/commission|payout|purge|webhook|refund/', $a ) ) );
$ys_w2_check( 'add-on 寫入：不認得的動作拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartAddonTools::validate_write( [ 'action' => 'affiliate.payout_approve' ] ) ) );
if ( defined( 'YS_SMART_SEARCH_VERSION' ) ) {
	$ys_w2_check( 'add-on 寫入：body 裡有秘密欄位拒絕', 'ys_mcp_yscart_secret_field' === $ys_w2_code( YSCartAddonTools::validate_write( [ 'action' => 'smart_search.settings_update', 'body' => [ 'x' => [ 'api_key' => 'k' ] ] ] ) ) );
	$ys_w2_check( 'add-on 寫入：要 id 的動作沒給 id 拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartAddonTools::validate_write( [ 'action' => 'smart_search.keyword_delete' ] ) ) );
}
if ( defined( 'YS_MT_VERSION' ) ) {
	$ys_w2_check( 'add-on 寫入：溫層代碼格式不對拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartAddonTools::validate_write( [ 'action' => 'mt.layer_update', 'key' => '../x', 'body' => [ 'title' => 'x' ] ] ) ) );
}

// ── 設定區塊驗證（只走 plan，不送出） ─────────────────────────
$ys_w2_check( '設定：不認得的區塊拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartSettingsTools::validate_update( [ 'section' => 'nope', 'changes' => [ 'a' => 1 ], 'expected' => [ 'a' => 0 ] ] ) ) );
$ys_w2_check( '設定：秘密欄位拒絕', 'ys_mcp_yscart_secret_field' === $ys_w2_code( YSCartSettingsTools::validate_update( [ 'section' => 'payuni', 'changes' => [ 'payuni_hash_key' => 'x' ], 'expected' => [ 'payuni_hash_key' => '' ] ] ) ) );
$ys_w2_check( '設定：憑證欄位拒絕', 'ys_mcp_yscart_credential_field' === $ys_w2_code( YSCartSettingsTools::validate_update( [ 'section' => 'payuni', 'changes' => [ 'payuni_merchant_id' => 'x' ], 'expected' => [ 'payuni_merchant_id' => '' ] ] ) ) );
$ys_w2_check( '設定：金流設置只開放 gateway_enabled[]', 'ys_mcp_yscart_field_not_allowed' === $ys_w2_code( YSCartSettingsTools::validate_update( [ 'section' => 'payment_setup', 'changes' => [ 'gateway_order' => 'x' ], 'expected' => [ 'gateway_order' => '' ] ] ) ) );
$ys_w2_check( '設定：少 expected 拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartSettingsTools::validate_update( [ 'section' => 'store_general', 'changes' => [ 'shop_name' => 'x' ] ] ) ) );
$ys_w2_check( '設定：沒有分頁的區塊帶 tab 拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartSettingsTools::validate_update( [ 'section' => 'discount_settings', 'tab' => 'x', 'changes' => [ 'a' => 1 ], 'expected' => [ 'a' => 0 ] ] ) ) );
$ys_w2_check( '設定：商店設定分頁可解析', true === YSCartSettingsTools::validate_update( [ 'section' => 'store_general', 'changes' => [ 'shop_name' => 'x' ], 'expected' => [ 'shop_name' => 'y' ] ] ) );
// 物流方式鍵要是這個站的物流方式（讀得到清單時）；用站上第一個，沒有就用 x（讀不到清單時只核格式）。
$ys_w2_ship_ids = ( new \ReflectionMethod( YSCartSettingsTools::class, 'shipping_method_ids' ) )->invoke( null );
$ys_w2_ship     = is_array( $ys_w2_ship_ids ) && [] !== $ys_w2_ship_ids ? (string) $ys_w2_ship_ids[0] : 'x';
$ys_w2_prev     = YSCartSettingsTools::preview_update( [ 'section' => 'shipping_enabled', 'changes' => [ "shipping_free_threshold[{$ys_w2_ship}]" => '1000' ], 'expected' => [ "shipping_free_threshold[{$ys_w2_ship}]" => '800' ] ] );
if ( is_array( $ys_w2_ship_ids ) && [] === $ys_w2_ship_ids ) {
	$ys_w2_check( '設定：這個站沒有物流方式，物流方式鍵一律拒絕', 'ys_mcp_yscart_field_not_allowed' === $ys_w2_code( $ys_w2_prev ) );
} else {
	$ys_w2_check( '設定：預覽列前後值與物流提醒', is_array( $ys_w2_prev ) && '800 → 1000' === ( $ys_w2_prev['rows'][0]['value'] ?? '' ) && false !== strpos( implode( '', $ys_w2_prev['warnings'] ), '物流' ) );
}
$ys_w2_secs = array_column( YSCartSettingsTools::sections()['sections'], 'section' );
$ys_w2_check( '設定：區塊列表含商店設定與金流物流', in_array( 'store_general', $ys_w2_secs, true ) && in_array( 'payment_setup', $ys_w2_secs, true ) && in_array( 'shipping_enabled', $ys_w2_secs, true ) );

// ── 優惠、訂單、會員的驗證 ─────────────────────────────
$ys_w2_check( '訂單狀態：不提供已退款', ! in_array( 'refunded', YSCartOrderTools::TARGETS, true ) );
$ys_w2_check( '代碼單判斷：信用卡待付款不是代碼單', false === YSCartOrderTools::is_live_code( (object) [ 'id' => 1, 'status' => 'pending', 'payment_method' => 'ys_ec_payuni_credit', 'payment_detail' => '{}' ] ) );
$ys_w2_check( '代碼單判斷：已付款的 ATM 單不是（要走退款，不提供）', false === YSCartOrderTools::is_live_code( (object) [ 'id' => 1, 'status' => 'processing', 'payment_method' => 'ys_ec_payuni_atm', 'payment_detail' => '{}' ] ) );
$ys_w2_check( '代碼單判斷：付款明細讀不出來就不是（照 YS CART 的條件）', false === YSCartOrderTools::is_live_code( (object) [ 'id' => 1, 'status' => 'offline_payment', 'payment_method' => 'ys_ec_payuni_atm', 'payment_detail' => null ] ) );
$ys_w2_check( '優惠：不認得的 kind 拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartRecordTools::validate_bulk( [ 'kind' => 'gift_card', 'ids' => [ 1 ] ] ) ) );
// 刪除結果的說法：品牌是 YS CART 的軟刪除（停用保留），優惠券、折扣是「有使用紀錄才保留」，不能混用。
$ys_w2_outcome = static fn( string $kind, $row ) => method_exists( YSCartRecordTools::class, 'delete_outcome' ) ? (string) YSCartRecordTools::delete_outcome( $kind, $row ) : '';
$ys_w2_check( '刪除結果：資料列沒了＝deleted', 'deleted' === $ys_w2_outcome( 'category', null ) );
$ys_w2_check( '刪除結果：還在而且啟用＝kept', 'kept' === $ys_w2_outcome( 'coupon', [ 'is_active' => 1 ] ) );
$ys_w2_check( '刪除結果：優惠券停用保留＝有使用紀錄', 0 === strpos( $ys_w2_outcome( 'coupon', [ 'is_active' => 0 ] ), 'deactivated' ) && false !== strpos( $ys_w2_outcome( 'coupon', [ 'is_active' => 0 ] ), '有使用紀錄' ) );
$ys_w2_check( '刪除結果：品牌停用保留＝YS CART 的品牌刪除本來就是停用，不說成有使用紀錄', 0 === strpos( $ys_w2_outcome( 'brand', [ 'is_active' => 0 ] ), 'deactivated' ) && false === strpos( $ys_w2_outcome( 'brand', [ 'is_active' => 0 ] ), '有使用紀錄' ) && false !== strpos( $ys_w2_outcome( 'brand', [ 'is_active' => 0 ] ), '停用保留' ) );
$ys_w2_check( '刪除結果：分類停用保留＝YS CART 的分類刪除本來就是停用（商品移出分類），不說成有使用紀錄', 0 === strpos( $ys_w2_outcome( 'category', [ 'is_active' => 0 ] ), 'deactivated' ) && false === strpos( $ys_w2_outcome( 'category', [ 'is_active' => 0 ] ), '有使用紀錄' ) && false !== strpos( $ys_w2_outcome( 'category', [ 'is_active' => 0 ] ), '停用保留' ) );
$ys_w2_check( '分類刪除的工具說明寫明是停用保留', false !== strpos( (string) ( ( new YSCartPack() )->abilities()['category-delete']['description'] ?? '' ), '停用保留' ) );
$ys_w2_check( '品牌刪除的工具說明寫明是停用保留',false !== strpos( (string) ( ( new YSCartPack() )->abilities()['brand-delete']['description'] ?? '' ), '停用' ) );
$ys_w2_check( '優惠：ids 超過 20 拒絕','ys_mcp_invalid_input' === $ys_w2_code( YSCartRecordTools::validate_bulk( [ 'kind' => 'coupon', 'ids' => range( 1, 21 ) ] ) ) );
$ys_w2_check( '會員生日：沒有原因拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartCustomerTools::validate_birthday( [ 'customer_id' => 1, 'birthday' => '2000-01-01', 'reason' => '' ] ) ) );
$ys_w2_check( '會員生日：日期格式錯拒絕', 'ys_mcp_invalid_input' === $ys_w2_code( YSCartCustomerTools::validate_birthday( [ 'customer_id' => 1, 'birthday' => '01/01/2000', 'reason' => 'x' ] ) ) );
$ys_w2_check( '會員等級：expiry_mode 不合法拒絕（會員不存在時先回找不到）', in_array( $ys_w2_code( YSCartCustomerTools::validate_tier( [ 'customer_id' => 999999999, 'tier_id' => 1, 'expiry_mode' => 'forever' ] ) ), [ 'ys_mcp_yscart_not_found', 'ys_mcp_invalid_input' ], true ) );

// ── loopback 只對本站後台與本站 YS CART 後台 REST ─────────────
$ys_w2_check( 'loopback：別的主機不行', false === YSCartAdminSession::is_own_admin_url( 'https://evil.example/wp-admin/admin.php' ) );
$ys_w2_check( 'loopback：本站後台可以', true === YSCartAdminSession::is_own_admin_url( admin_url( 'admin.php?page=ys-ec-settings' ) ) );
$ys_w2_check( 'loopback：路徑跳脫不行', false === YSCartAdminSession::is_own_admin_url( admin_url( '../wp-login.php' ) ) );
$ys_w2_check( 'loopback：YS CART 後台 REST 可以', true === YSCartAdminSession::is_own_admin_rest_url( rest_url( 'ys-ecommerce-headless/v1/admin/invoice/settings' ) ) );
$ys_w2_check( 'loopback：其他 REST 不行', false === YSCartAdminSession::is_own_admin_rest_url( rest_url( 'wp/v2/users' ) ) );

// ── 工具清單 ─────────────────────────────────────
$ys_w2_tools = ( new YSCartPack() )->abilities();
$ys_w2_names = array_keys( $ys_w2_tools );
$ys_w2_want  = [ 'admin-form-get', 'categories-list', 'category-save', 'category-delete', 'brands-list', 'brand-save', 'brand-delete', 'product-create', 'product-update', 'product-variants-update', 'product-stock-update', 'product-status-update', 'product-duplicate', 'product-trash', 'product-restore', 'product-delete', 'order-status-update', 'order-note-add', 'order-tracking-update', 'order-customer-update', 'order-shipment-create', 'order-trash', 'order-delete', 'order-invoice-issue', 'invoice-refresh', 'customers-list', 'customer-birthday-update', 'customer-tier-assign', 'customer-credit-ledger', 'promotions-list', 'promotion-create', 'promotion-update', 'promotion-set-active', 'promotion-delete', 'settings-sections', 'settings-get', 'settings-update', 'reports-get', 'logs-list', 'email-logs-list', 'subscriptions-list', 'subscription-get' ];
$ys_w2_check( 'W2 工具都註冊了（缺：' . implode( ',', array_diff( $ys_w2_want, $ys_w2_names ) ) . '）', [] === array_diff( $ys_w2_want, $ys_w2_names ) );
$ys_w2_check( '沒有動錢的工具', [] === array_filter( $ys_w2_names, static fn( $n ) => 1 === preg_match( '/refund|charge|capture|payout|commission|credit-(add|deduct|grant|adjust|issue|revoke)|bonus|point|invoice-void|subscription-(cancel|skip|renew|reschedule)/', $n ) ) );
$ys_w2_always = [ 'order-status-update', 'product-trash', 'product-delete', 'product-variants-update', 'category-delete', 'brand-delete', 'promotion-update', 'promotion-set-active', 'promotion-delete', 'customer-tier-assign', 'customer-birthday-update', 'order-shipment-create', 'order-trash', 'order-delete', 'order-invoice-issue', 'settings-update' ];
$ys_w2_check( '要永遠核准的工具都標了 always_approval', [] === array_filter( $ys_w2_always, static fn( $n ) => true !== ( $ys_w2_tools[ $n ]['always_approval'] ?? false ) ) );
$ys_w2_check( 'always_approval 的工具都有 validate 與 preview', [] === array_filter( $ys_w2_tools, static fn( $d ) => ! empty( $d['always_approval'] ) && ( ! is_callable( $d['validate'] ?? null ) || ! is_callable( $d['preview'] ?? null ) ) ) );
$ys_w2_check( '關鍵工具在 ALWAYS_APPROVAL 名單（雙保險）', [] === array_diff( [ 'ys-mcp/yscart-order-status-update', 'ys-mcp/yscart-product-delete', 'ys-mcp/yscart-settings-update', 'ys-mcp/yscart-addon-write', 'ys-mcp/yscart-promotion-set-active' ], YSAbilityPolicy::ALWAYS_APPROVAL ) );
$ys_w2_check( '每個工具都有 permission 與 execute', [] === array_filter( $ys_w2_tools, static fn( $d ) => ! is_callable( $d['permission'] ?? null ) || ! is_callable( $d['execute'] ?? null ) ) );
$ys_w2_check( '讀取工具沒有標 always_approval', [] === array_filter( $ys_w2_tools, static fn( $d ) => YSAbilityPolicy::RISK_READ === $d['risk'] && ! empty( $d['always_approval'] ) ) );
$ys_w2_check( '工具總數（' . count( $ys_w2_tools ) . '）', count( $ys_w2_tools ) >= 52 );

echo "\n結果：PASS {$ys_w2_pass}　FAIL {$ys_w2_fail}\n";
if ( $ys_w2_fail > 0 ) {
	exit( 1 );
}
