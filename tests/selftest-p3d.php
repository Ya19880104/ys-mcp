<?php
/**
 * YS MCP P3-D 自我測試（yscart／ysmenu 的純邏輯）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-p3d.php
 * 不碰資料庫：個資遮蔽、金額字串、商品雜湊、日期、描述 HTML 檢查、價格輸入驗證、YS MENU 設定投影、工具清單與風險。
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartPack;
use YangSheep\MCP\Tools\YSCart\YSCartWriteTools;
use YangSheep\MCP\Tools\YSMenu\YSMenuPack;
use YangSheep\MCP\Tools\YSMenu\YSMenuTools;

$ys_p3d_fail  = 0;
$ys_p3d_pass  = 0;
$ys_p3d_check = static function ( string $label, bool $ok ) use ( &$ys_p3d_fail, &$ys_p3d_pass ): void {
	if ( $ok ) {
		++$ys_p3d_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_p3d_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_p3d_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';

foreach ( [ YSCartEnv::class, YSCartPack::class, YSCartWriteTools::class, YSMenuPack::class, YSMenuTools::class ] as $ys_p3d_class ) {
	if ( ! class_exists( $ys_p3d_class ) ) {
		echo "FAIL  類別不存在：{$ys_p3d_class}\n";
		exit( 1 );
	}
}

// ── 個資遮蔽 ──────────────────────────────────────────
$ys_p3d_check( '姓名留第一個字', '王＊＊' === YSCartEnv::mask_name( '王小明' ) );
$ys_p3d_check( '姓名前後空白不影響', '陳＊＊' === YSCartEnv::mask_name( '  陳大文 ' ) );
$ys_p3d_check( '空姓名回空字串', '' === YSCartEnv::mask_name( '' ) && '' === YSCartEnv::mask_name( null ) );
$ys_p3d_check( '電話留後 3 碼', '＊＊＊678' === YSCartEnv::mask_phone( '0912-345-678' ) );
$ys_p3d_check( '太短的電話全遮', '＊＊＊' === YSCartEnv::mask_phone( '12' ) );
$ys_p3d_check( '空電話回空字串', '' === YSCartEnv::mask_phone( '' ) && '' === YSCartEnv::mask_phone( null ) );
$ys_p3d_check( 'Email 只留網域', '＊＊＊@example.com' === YSCartEnv::mask_email( 'Someone@Example.com' ) );
$ys_p3d_check( '不是 Email 的字串全遮', '＊＊＊' === YSCartEnv::mask_email( 'not-an-email' ) );
$ys_p3d_check( '搜尋字：Email 遮成網域', '＊＊＊@gmail.com 退貨' === YSCartEnv::mask_search_term( 'abc@gmail.com 退貨' ) );
$ys_p3d_check( '搜尋字：8 碼以上數字只留後 3 碼', '＊＊＊678' === YSCartEnv::mask_search_term( '0912345678' ) );
$ys_p3d_check( '搜尋字：一般字詞不動', '保溫杯 500ml' === YSCartEnv::mask_search_term( '保溫杯 500ml' ) );

// ── 金額、日期 ─────────────────────────────────────────
$ys_p3d_check( 'DECIMAL 字串原樣', '1200.00' === YSCartEnv::money( '1200.00' ) );
$ys_p3d_check( '整數與浮點轉兩位小數字串', '1200.00' === YSCartEnv::money( 1200 ) && '12.50' === YSCartEnv::money( 12.5 ) );
$ys_p3d_check( 'null／空字串回 null', null === YSCartEnv::money( null ) && null === YSCartEnv::money( '' ) );
$ys_p3d_check( '日期格式 YYYY-MM-DD', YSCartEnv::valid_date( '2026-11-24' ) && ! YSCartEnv::valid_date( '2026-02-30' ) && ! YSCartEnv::valid_date( '2026/11/24' ) && ! YSCartEnv::valid_date( '' ) );

// ── 商品雜湊（樂觀鎖）────────────────────────────────
$ys_p3d_product = (object) [
	'id'                => 12,
	'type'              => 'simple',
	'status'            => 'publish',
	'description'       => '<p>原文</p>',
	'short_description' => '短',
	'price'             => '1200.00',
	'sale_price'        => null,
	'sale_price_from'   => null,
	'sale_price_to'     => null,
	'stock_qty'         => '5',
	'updated_at'        => '2026-11-24 10:00:00',
];
$ys_p3d_hash = YSCartEnv::product_hash( $ys_p3d_product );
$ys_p3d_check( '雜湊是 32 碼', 1 === preg_match( '/^[0-9a-f]{32}$/', $ys_p3d_hash ) );
$ys_p3d_other = clone $ys_p3d_product;
$ys_p3d_other->stock_qty  = '4';
$ys_p3d_other->updated_at = '2026-11-24 10:05:00';
$ys_p3d_check( '結帳扣庫存（庫存與 updated_at 變）不影響雜湊', $ys_p3d_hash === YSCartEnv::product_hash( $ys_p3d_other ) );
$ys_p3d_other              = clone $ys_p3d_product;
$ys_p3d_other->description = '<p>改過</p>';
$ys_p3d_check( '描述變了雜湊就變', $ys_p3d_hash !== YSCartEnv::product_hash( $ys_p3d_other ) );
$ys_p3d_other        = clone $ys_p3d_product;
$ys_p3d_other->price = '1100.00';
$ys_p3d_check( '價格變了雜湊就變', $ys_p3d_hash !== YSCartEnv::product_hash( $ys_p3d_other ) );
$ys_p3d_other             = clone $ys_p3d_product;
$ys_p3d_other->sale_price = '1000.00';
$ys_p3d_check( '特價變了雜湊就變', $ys_p3d_hash !== YSCartEnv::product_hash( $ys_p3d_other ) );
$ys_p3d_other        = clone $ys_p3d_product;
$ys_p3d_other->price = '1200';
$ys_p3d_check( '金額寫法不同（1200 與 1200.00）雜湊一樣', $ys_p3d_hash === YSCartEnv::product_hash( $ys_p3d_other ) );

// ── 描述 HTML 檢查 ─────────────────────────────────────
$ys_p3d_check( '一般 HTML（含 style 屬性）不違規', [] === YSCartWriteTools::description_violations( '<h2 style="color:red">標題</h2><p><a href="https://x.test/">連結</a></p><img src="https://x.test/a.png" alt="">' ) );
$ys_p3d_check( '拒收 script', in_array( 'script', YSCartWriteTools::description_violations( '<p>a</p><SCRIPT>alert(1)</SCRIPT>' ), true ) );
$ys_p3d_check( '拒收 style 標籤', in_array( 'style_tag', YSCartWriteTools::description_violations( '<style>.x{}</style>' ), true ) );
$ys_p3d_check( '拒收 iframe', in_array( 'iframe', YSCartWriteTools::description_violations( '<iframe src="https://x.test"></iframe>' ), true ) );
$ys_p3d_check( '拒收事件屬性', in_array( 'event_attribute', YSCartWriteTools::description_violations( '<img src=x onerror="alert(1)">' ), true ) );
$ys_p3d_check( '拒收 javascript: 網址', in_array( 'javascript_url', YSCartWriteTools::description_violations( '<a href=" JavaScript:alert(1)">x</a>' ), true ) );
$ys_p3d_check( '文字裡的 onion= 不算事件屬性', [] === YSCartWriteTools::description_violations( '<p>onion=洋蔥</p>' ) );

// ── 價格輸入驗證 ───────────────────────────────────────
$ys_p3d_p = (object) [ 'type' => 'simple', 'price' => '1200.00', 'sale_price' => null, 'sale_price_from' => null, 'sale_price_to' => null ];
$ys_p3d_r = YSCartWriteTools::normalize_price_input( [ 'price' => 1100 ], $ys_p3d_p );
$ys_p3d_check( '只改原價', is_array( $ys_p3d_r ) && [ 'price' => '1100.00' ] === $ys_p3d_r['data'] );
$ys_p3d_r = YSCartWriteTools::normalize_price_input( [ 'sale_price' => 990, 'sale_price_from' => '2026-12-01', 'sale_price_to' => '2026-12-31' ], $ys_p3d_p );
$ys_p3d_check( '設特價與期間（起日 00:00:00、迄日 23:59:59）', is_array( $ys_p3d_r ) && [ 'sale_price' => '990.00', 'sale_price_from' => '2026-12-01 00:00:00', 'sale_price_to' => '2026-12-31 23:59:59' ] === $ys_p3d_r['data'] );
$ys_p3d_check( '特價高於原價拒收', 'ys_mcp_yscart_sale_above_price' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [ 'sale_price' => 1300 ], $ys_p3d_p ) ) );
$ys_p3d_check( '同時改原價時以新原價比較', is_array( YSCartWriteTools::normalize_price_input( [ 'price' => 1500, 'sale_price' => 1300 ], $ys_p3d_p ) ) );
$ys_p3d_check( '特價 0 拒收（取消特價要傳 null）', 'ys_mcp_yscart_sale_zero' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [ 'sale_price' => 0 ], $ys_p3d_p ) ) );
$ys_p3d_r = YSCartWriteTools::normalize_price_input( [ 'sale_price' => null ], (object) [ 'type' => 'simple', 'price' => '1200.00', 'sale_price' => '990.00', 'sale_price_from' => null, 'sale_price_to' => null ] );
$ys_p3d_check( 'null＝取消特價', is_array( $ys_p3d_r ) && array_key_exists( 'sale_price', $ys_p3d_r['data'] ) && null === $ys_p3d_r['data']['sale_price'] );
$ys_p3d_check( '金額不是整數拒收', 'ys_mcp_yscart_price_not_integer' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [ 'price' => 99.5 ], $ys_p3d_p ) ) );
$ys_p3d_check( '負數拒收', 'ys_mcp_yscart_price_negative' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [ 'price' => -1 ], $ys_p3d_p ) ) );
$ys_p3d_check( '期間起日晚於迄日拒收', 'ys_mcp_yscart_sale_dates' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [ 'sale_price' => 990, 'sale_price_from' => '2026-12-31', 'sale_price_to' => '2026-12-01' ], $ys_p3d_p ) ) );
$ys_p3d_check( '日期格式錯拒收', 'ys_mcp_yscart_sale_dates' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [ 'sale_price_from' => '12/01' ], $ys_p3d_p ) ) );
$ys_p3d_check( '多規格商品拒收', 'ys_mcp_yscart_variant_managed' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [ 'price' => 100 ], (object) [ 'type' => 'variable', 'price' => null, 'sale_price' => null, 'sale_price_from' => null, 'sale_price_to' => null ] ) ) );
$ys_p3d_check( '訂閱商品拒收', 'ys_mcp_yscart_variant_managed' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [ 'price' => 100 ], (object) [ 'type' => 'subscription', 'price' => '100.00', 'sale_price' => null, 'sale_price_from' => null, 'sale_price_to' => null ] ) ) );
$ys_p3d_check( '沒有要改的欄位拒收', 'ys_mcp_yscart_nothing_to_change' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [], $ys_p3d_p ) ) );
$ys_p3d_r = YSCartWriteTools::normalize_price_input( [ 'price' => 0 ], $ys_p3d_p );
$ys_p3d_check( '原價 0 可以但有警告', is_array( $ys_p3d_r ) && [] !== $ys_p3d_r['warnings'] );
$ys_p3d_check( '既有特價高於新原價也拒收', 'ys_mcp_yscart_sale_above_price' === $ys_p3d_code( YSCartWriteTools::normalize_price_input( [ 'price' => 900 ], (object) [ 'type' => 'simple', 'price' => '1200.00', 'sale_price' => '990.00', 'sale_price_from' => null, 'sale_price_to' => null ] ) ) );
$ys_p3d_check( '金額比對：1200 與 1200.00 相同、null 與空字串相同', YSCartWriteTools::same_money( 1200, '1200.00' ) && YSCartWriteTools::same_money( null, '' ) && ! YSCartWriteTools::same_money( null, '0.00' ) && ! YSCartWriteTools::same_money( '990', '990.01' ) );

// ── YS MENU 設定投影 ───────────────────────────────────
$ys_p3d_config = [
	'wp_native'      => [
		'items'          => [
			[ 'separator' => true, 'title' => '電商管理', 'order' => 5 ],
			[ 'slug' => 'edit.php', 'title_override' => '文章', 'order' => 10, 'color' => null, 'roles' => [ 'editor' ], 'hide' => false, 'self_only_uid' => 0 ],
			[ 'slug' => 'tools.php', 'title_override' => null, 'order' => 20, 'roles' => [], 'hide' => true, 'self_only_uid' => 7, 'access' => [ 'v' => 1, 'deny' => [ 'roles' => [ 'ys_demo' ], 'users' => [ 3 ] ] ] ],
		],
		'user_overrides' => [ 7 => [ 'x' ] ],
	],
	'ys_cart'        => [ 'items' => [ [ 'slug' => 'ys-ec-orders', 'order' => 10, 'roles' => [], 'level' => 'sub', 'parent_slug' => 'ys-cart', 'hide' => false, 'self_only_uid' => 0, 'title_override' => null ] ] ],
	'user_overrides' => [ 'items' => [ [ 'user_id' => 1, 'user_login' => 'boss', 'user_email' => 'boss@example.com', 'visible_slugs' => [] ] ] ],
	'custom_items'   => [ 'items' => [ [ 'slug' => 'ys-custom-1', 'title' => '說明', 'url' => 'https://example.com/help', 'order' => 99, 'hide' => false ] ] ],
];
$ys_p3d_rows = YSMenuTools::project_rows( $ys_p3d_config, 'all' );
$ys_p3d_json = (string) wp_json_encode( $ys_p3d_rows, JSON_UNESCAPED_UNICODE );
$ys_p3d_check( '投影：四段共 5 列（含分隔線、不含使用者覆寫）', 5 === count( $ys_p3d_rows ) );
$ys_p3d_check( '投影：不帶角色名單、帳號、Email', false === strpos( $ys_p3d_json, 'ys_demo' ) && false === strpos( $ys_p3d_json, 'boss' ) && false === strpos( $ys_p3d_json, '"editor"' ) && false === strpos( $ys_p3d_json, 'user_overrides' ) );
$ys_p3d_tools_row = null;
foreach ( $ys_p3d_rows as $ys_p3d_row ) {
	if ( 'tools.php' === ( $ys_p3d_row['slug'] ?? '' ) ) {
		$ys_p3d_tools_row = $ys_p3d_row;
	}
}
$ys_p3d_check( '投影：權限欄位只回旗標', is_array( $ys_p3d_tools_row ) && true === $ys_p3d_tools_row['has_access_rule'] && true === $ys_p3d_tools_row['self_only'] && false === $ys_p3d_tools_row['roles_limited'] && true === $ys_p3d_tools_row['hide'] && ! array_key_exists( 'self_only_uid', $ys_p3d_tools_row ) );
$ys_p3d_check( '投影：ys_cart 列帶 parent', 'ys-cart' === ( YSMenuTools::project_rows( $ys_p3d_config, 'ys_cart' )[0]['parent'] ?? '' ) );
$ys_p3d_check( '投影：分隔線標成 separator', 'separator' === ( $ys_p3d_rows[0]['kind'] ?? '' ) );
$ys_p3d_check( '投影：不認得的分段回空', [] === YSMenuTools::project_rows( $ys_p3d_config, 'user_overrides' ) );
$ys_p3d_check( '設定雜湊穩定、內容變就變', YSMenuTools::config_hash( $ys_p3d_config ) === YSMenuTools::config_hash( $ys_p3d_config ) && YSMenuTools::config_hash( $ys_p3d_config ) !== YSMenuTools::config_hash( [ 'wp_native' => [] ] ) );

// ── 工具清單與風險 ─────────────────────────────────────
$ys_p3d_cart   = ( new YSCartPack() )->abilities();
$ys_p3d_menu   = ( new YSMenuPack() )->abilities();
$ys_p3d_names  = array_keys( $ys_p3d_cart );
// v0.2 W2：改狀態、備註、庫存、刪除、開發票已開放（走 YS CART 後台流程、要核准）；動錢的仍禁止。
$ys_p3d_forbid = array_filter( $ys_p3d_names, static fn( $n ) => 1 === preg_match( '/refund|credit-(add|deduct|grant|adjust|issue|revoke)|charge|capture|payout|commission|bonus|point|invoice-void|subscription-(cancel|skip|renew|reschedule)/', (string) $n ) );
$ys_p3d_check( 'yscart 沒有退款、扣款、購物金或紅利寫入、佣金撥款、作廢發票、訂閱扣款工具', [] === $ys_p3d_forbid );
$ys_p3d_core = [ 'status', 'products-list', 'product-get', 'orders-list', 'order-get', 'order-fulfillment-get', 'invoices-list', 'customer-get', 'product-content-update', 'product-price-update' ];
$ys_p3d_check( 'yscart 核心工具都在', [] === array_diff( $ys_p3d_core, $ys_p3d_names ) );
$ys_p3d_check( 'product-content-update 是 write', YSAbilityPolicy::RISK_WRITE === ( $ys_p3d_cart['product-content-update']['risk'] ?? '' ) );
$ys_p3d_check( 'product-price-update 是 destructive', YSAbilityPolicy::RISK_DESTRUCTIVE === ( $ys_p3d_cart['product-price-update']['risk'] ?? '' ) );
// v0.2 W2：不再「只有兩個寫入」；改成破壞性工具都要有驗證與預覽。
$ys_p3d_destr = array_filter( $ys_p3d_cart, static fn( $d ) => YSAbilityPolicy::RISK_DESTRUCTIVE === $d['risk'] );
$ys_p3d_check( 'yscart 破壞性工具都有 validate 與 preview（' . count( $ys_p3d_destr ) . ' 個）', [] === array_filter( $ys_p3d_destr, static fn( $d ) => ! is_callable( $d['validate'] ?? null ) || ! is_callable( $d['preview'] ?? null ) ) );
$ys_p3d_check( 'yscart 全部工具的列表能力是 manage_options', [] === array_filter( $ys_p3d_cart, static fn( $d ) => 'manage_options' !== ( $d['capability'] ?? '' ) ) );
$ys_p3d_check( 'ysmenu 只有三個唯讀工具', [ 'status', 'config-get', 'access-check' ] === array_keys( $ys_p3d_menu ) && [] === array_filter( $ys_p3d_menu, static fn( $d ) => YSAbilityPolicy::RISK_READ !== $d['risk'] ) );
$ys_p3d_check( '兩包每個工具都有 permission 與 execute', [] === array_filter( array_merge( array_values( $ys_p3d_cart ), array_values( $ys_p3d_menu ) ), static fn( $d ) => ! is_callable( $d['permission'] ?? null ) || ! is_callable( $d['execute'] ?? null ) ) );
$ys_p3d_check( '兩包都在預設工具包清單', in_array( YSCartPack::class, \YangSheep\MCP\Tools\YSPackRegistry::DEFAULT_PACKS, true ) && in_array( YSMenuPack::class, \YangSheep\MCP\Tools\YSPackRegistry::DEFAULT_PACKS, true ) );
$ys_p3d_check( '工具包代稱 yscart、ysmenu', 'yscart' === ( new YSCartPack() )->slug() && 'ysmenu' === ( new YSMenuPack() )->slug() );
$ys_p3d_check( '工具名稱 ys-mcp/yscart-status', 'ys-mcp/yscart-status' === ( new YSCartPack() )->ability_name( 'status' ) );

echo "\n結果：PASS {$ys_p3d_pass}　FAIL {$ys_p3d_fail}\n";
if ( $ys_p3d_fail > 0 ) {
	exit( 1 );
}
