<?php
/**
 * YS MCP P3-B 自我測試：woocommerce、elementor 兩包的純邏輯（在 WordPress 內執行）
 *
 * 用法（DEV，WooCommerce 與 Elementor 都要啟用）：
 *   wp eval-file wp-content/plugins/ys-mcp/tests/selftest-p3b.php
 * 不寫資料庫。任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\Elementor\YSElementorPack;
use YangSheep\MCP\Tools\Elementor\YSElementorRules;
use YangSheep\MCP\Tools\Elementor\YSElementorTree;
use YangSheep\MCP\Tools\WooCommerce\YSWooCommercePack;
use YangSheep\MCP\Tools\WooCommerce\YSWooHelper;
use YangSheep\MCP\Tools\WooCommerce\YSWooOrderTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

/**
 * 比較兩個金額字串（測試用；不依賴 bcmath）。
 *
 * @param string $a 金額。
 * @param string $b 金額。
 */
function bccomp_fallback_p3b( string $a, string $b ): int {
	return round( (float) $a, 4 ) <=> round( (float) $b, 4 );
}

$ys_p3b_fail = 0;
$ys_p3b_pass = 0;

$ys_p3b_check = static function ( string $label, bool $ok ) use ( &$ys_p3b_fail, &$ys_p3b_pass ): void {
	if ( $ok ) {
		++$ys_p3b_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_p3b_fail;
		echo "FAIL  {$label}\n";
	}
};

foreach ( [ YSWooCommercePack::class, YSWooHelper::class, YSWooOrderTools::class, YSElementorPack::class, YSElementorTree::class, YSElementorRules::class ] as $ys_p3b_class ) {
	if ( ! class_exists( $ys_p3b_class ) ) {
		echo "FAIL  類別不存在：{$ys_p3b_class}\n";
		exit( 1 );
	}
}

/* ── 共用檔的加行 ───────────────────────────────────── */
$ys_p3b_check( 'DEFAULT_PACKS 有 woocommerce 包', in_array( YSWooCommercePack::class, YSPackRegistry::DEFAULT_PACKS, true ) );
$ys_p3b_check( 'DEFAULT_PACKS 有 elementor 包', in_array( YSElementorPack::class, YSPackRegistry::DEFAULT_PACKS, true ) );
$ys_p3b_check( '退款在永遠要核准清單', YSAbilityPolicy::is_always_approval_name( 'ys-mcp/woocommerce-order-refund-create' ) );
$ys_p3b_check( '改訂單狀態在永遠要核准清單', YSAbilityPolicy::is_always_approval_name( 'ys-mcp/woocommerce-order-status-update' ) );
$ys_p3b_check( '永遠要核准的工具存授權時改不成 auto', YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::sanitize_mode( 'ys-mcp/woocommerce-order-status-update', YSAbilityPolicy::MODE_AUTO ) );

/* ── 工具定義（規格 §3.4、§2.4 的名稱與風險） ───────────── */
$ys_p3b_expect = [
	'woocommerce' => [
		new YSWooCommercePack(),
		[
			'products-list'         => 'read',
			'product-get'           => 'read',
			'orders-list'           => 'read',
			'order-get'             => 'read',
			'order-notes-list'      => 'read',
			'coupons-list'          => 'read',
			'coupon-get'            => 'read',
			'reports-sales'         => 'read',
			'product-update'        => 'write',
			'product-stock-update'  => 'write',
			'order-note-add'        => 'write',
			'product-price-update'  => 'destructive',
			'order-customer-note-add' => 'destructive',
			'order-status-update'   => 'destructive',
			'order-refund-create'   => 'destructive',
			'coupon-upsert'         => 'destructive',
			// 1.4.0：批次上架與匯入。
			'products-import-preview' => 'read',
			'products-import'       => 'write',
			'products-import-file'  => 'write',
			'import-job-get'        => 'read',
			'import-job-cancel'     => 'write',
			'products-bulk-status'  => 'destructive',
		],
	],
	'elementor'   => [
		new YSElementorPack(),
		[
			'page-read'           => 'read',
			'element-get'         => 'read',
			'widgets-list'        => 'read',
			'widget-schema'       => 'read',
			'kit-get'             => 'read',
			'dynamic-tags-list'   => 'read', // 1.4.0。
			'element-set-content' => 'write',
			'element-set-style'   => 'write',
			'element-insert'      => 'write',
			'element-move'        => 'write',
			'element-duplicate'   => 'write',
			'element-delete'      => 'destructive',
			'page-write'          => 'destructive',
		],
	],
];
foreach ( $ys_p3b_expect as $ys_p3b_slug => [ $ys_p3b_pack, $ys_p3b_tools ] ) {
	$ys_p3b_defs = $ys_p3b_pack->abilities();
	$ys_p3b_check( "{$ys_p3b_slug}：工具數 " . count( $ys_p3b_tools ) . '（實際 ' . count( $ys_p3b_defs ) . '）', count( $ys_p3b_defs ) === count( $ys_p3b_tools ) );
	$ys_p3b_check( "{$ys_p3b_slug}：slug 正確", $ys_p3b_slug === $ys_p3b_pack->slug() );
	$ys_p3b_check( "{$ys_p3b_slug}：依賴已偵測到", true === $ys_p3b_pack->dependency() );
	$ys_p3b_check( "{$ys_p3b_slug}：附指引 {$ys_p3b_slug}", in_array( $ys_p3b_slug, $ys_p3b_pack->guides(), true ) && is_readable( YS_MCP_PLUGIN_DIR . 'guides/' . $ys_p3b_slug . '.md' ) );
	foreach ( $ys_p3b_tools as $ys_p3b_action => $ys_p3b_risk ) {
		$ys_p3b_def = $ys_p3b_defs[ $ys_p3b_action ] ?? null;
		$ys_p3b_ok  = is_array( $ys_p3b_def )
			&& $ys_p3b_risk === ( $ys_p3b_def['risk'] ?? '' )
			&& is_callable( $ys_p3b_def['execute'] ?? null )
			&& is_callable( $ys_p3b_def['permission'] ?? null )
			&& '' !== (string) ( $ys_p3b_def['capability'] ?? '' )
			&& '' !== (string) ( $ys_p3b_def['label'] ?? '' )
			&& '' !== (string) ( $ys_p3b_def['description'] ?? '' )
			&& 'object' === ( $ys_p3b_def['input_schema']['type'] ?? '' )
			&& false === ( $ys_p3b_def['input_schema']['additionalProperties'] ?? null );
		$ys_p3b_check( "{$ys_p3b_slug}-{$ys_p3b_action}：{$ys_p3b_risk}、有 execute／permission／capability／schema", $ys_p3b_ok );
	}
}
$ys_p3b_woo = ( new YSWooCommercePack() )->abilities();
$ys_p3b_check( '退款工具 always_approval', ! empty( $ys_p3b_woo['order-refund-create']['always_approval'] ) );
$ys_p3b_check( '改狀態工具 always_approval', ! empty( $ys_p3b_woo['order-status-update']['always_approval'] ) );
$ys_p3b_check( '退款工具輸入沒有 refund_payment／api_refund 參數（固定不走金流退款）', ! isset( $ys_p3b_woo['order-refund-create']['input_schema']['properties']['refund_payment'] ) && ! isset( $ys_p3b_woo['order-refund-create']['input_schema']['properties']['api_refund'] ) );
$ys_p3b_check( '退款工具描述寫明不退錢', false !== mb_strpos( (string) $ys_p3b_woo['order-refund-create']['description'], '不會退錢' ) );
$ys_p3b_check( 'order-get 描述寫明 include_pii 會送個資', false !== mb_strpos( (string) $ys_p3b_woo['order-get']['description'], '個資' ) );

/* ── WooCommerce：個資遮蔽、金額、HTML ───────────────── */
$ys_p3b_check( 'Email 只留網域', '***@example.com' === YSWooHelper::mask_email( 'alice.chen@example.com' ) );
$ys_p3b_check( 'Email 空字串保持空', '' === YSWooHelper::mask_email( '' ) );

// 樂觀鎖的日期：讀取工具給的 date_modified 原樣帶回要過（DEV 實測：站台時區 +8 時曾被當成改過）。
$ys_p3b_dt = new WC_DateTime( '@1700000000' );
$ys_p3b_dt->setTimezone( new DateTimeZone( '+08:00' ) );
$ys_p3b_check( 'date_out 的時區標示正確（+08:00 的站）', '2023-11-15T06:13:20+08:00' === YSWooHelper::date_out( $ys_p3b_dt ) );
$ys_p3b_check( 'date_out 原樣帶回 check_modified → 通過', true === YSWooHelper::check_modified( (string) YSWooHelper::date_out( $ys_p3b_dt ), $ys_p3b_dt ) );
$ys_p3b_check( '差 2 秒 → content_changed', 'content_changed' === YSWooHelper::check_modified( '2023-11-15T06:13:22+08:00', $ys_p3b_dt )->get_error_code() );
$ys_p3b_check( '電話留後 3 碼', '*******678' === YSWooHelper::mask_phone( '0912-345-678' ) );
$ys_p3b_check( '姓名留姓（中文）', '王*' === YSWooHelper::mask_name( '小明', '王' ) );
$ys_p3b_check( '姓名留姓（只有名）', '小*' === YSWooHelper::mask_name( '小明', '' ) );
$ys_p3b_check( '金額 12.50 合法', '12.50' === YSWooHelper::decimal( '12.50' ) );
$ys_p3b_check( '金額 100 合法', '100' === YSWooHelper::decimal( '100' ) );
$ys_p3b_check( '金額負數拒收', null === YSWooHelper::decimal( '-1' ) );
$ys_p3b_check( '金額科學記號拒收', null === YSWooHelper::decimal( '1e3' ) );
$ys_p3b_check( '金額文字拒收', null === YSWooHelper::decimal( 'abc' ) );
$ys_p3b_check( '金額 float 不收（要字串）', null === YSWooHelper::decimal( 12.5 ) );
$ys_p3b_check( 'HTML 一般段落通過', null === YSWooHelper::html_violation( '<p><strong>好</strong> <a href="https://example.com">連結</a></p>' ) );
$ys_p3b_check( 'HTML <script> 拒收', null !== YSWooHelper::html_violation( 'x<script>alert(1)</script>' ) );
$ys_p3b_check( 'HTML <style> 拒收', null !== YSWooHelper::html_violation( '<STYLE>p{}</STYLE>' ) );
$ys_p3b_check( 'HTML on* 事件屬性拒收', null !== YSWooHelper::html_violation( '<img src=x onerror="a()">' ) );
$ys_p3b_check( 'HTML javascript: 拒收', null !== YSWooHelper::html_violation( '<a href=" JavaScript:alert(1)">x</a>' ) );
$ys_p3b_check( 'HTML 私用區字元拒收', null !== YSWooHelper::html_violation( "a\u{E001}b" ) );
$ys_p3b_check( '文字含 online= 不誤判', null === YSWooHelper::html_violation( 'buy online=good deal' ) );

/* ── WooCommerce：訂單狀態與退款 ─────────────────────── */
$ys_p3b_check( '狀態目標 refunded 不准（走退款工具）', false === YSWooOrderTools::status_target_allowed( 'refunded' ) );
$ys_p3b_check( '狀態目標 trash 不准', false === YSWooOrderTools::status_target_allowed( 'trash' ) );
$ys_p3b_check( '狀態目標 checkout-draft 不准', false === YSWooOrderTools::status_target_allowed( 'checkout-draft' ) );
$ys_p3b_check( '狀態目標 completed 可以', true === YSWooOrderTools::status_target_allowed( 'completed' ) );
$ys_p3b_check( '狀態目標 wc-completed 前綴也認得', true === YSWooOrderTools::status_target_allowed( 'wc-completed' ) );
$ys_p3b_check( '不存在的狀態不准', false === YSWooOrderTools::status_target_allowed( 'nope' ) );
$ys_p3b_check( 'cancelled → processing 是高風險轉換', true === YSWooOrderTools::is_risky_transition( 'cancelled', 'processing' ) );
$ys_p3b_check( 'refunded → completed 是高風險轉換', true === YSWooOrderTools::is_risky_transition( 'refunded', 'completed' ) );
$ys_p3b_check( 'processing → completed 不是高風險轉換', false === YSWooOrderTools::is_risky_transition( 'processing', 'completed' ) );

$ys_p3b_lines = YSWooOrderTools::normalize_refund_lines(
	[
		'11' => [ 'qty' => 1, 'refund_total' => '30', 'refund_tax' => [ '1' => '1.50' ] ],
		'12' => [ 'qty' => 0, 'refund_total' => '20' ],
	]
);
$ys_p3b_check( '退款品項正規化成功', is_array( $ys_p3b_lines ) && 2 === count( $ys_p3b_lines ) && '30' === $ys_p3b_lines[11]['refund_total'] && [ 1 => '1.50' ] === $ys_p3b_lines[11]['refund_tax'] );
$ys_p3b_check( '退款品項合計 51.50', is_array( $ys_p3b_lines ) && 0 === bccomp_fallback_p3b( YSWooOrderTools::refund_lines_total( $ys_p3b_lines ), '51.5' ) );
$ys_p3b_check( '退款品項負數拒收', is_wp_error( YSWooOrderTools::normalize_refund_lines( [ '11' => [ 'qty' => 1, 'refund_total' => '-5' ] ] ) ) );
$ys_p3b_check( '退款品項非數字 ID 拒收', is_wp_error( YSWooOrderTools::normalize_refund_lines( [ 'abc' => [ 'qty' => 1, 'refund_total' => '5' ] ] ) ) );

/* ── Elementor：元素樹操作 ───────────────────────────── */
$ys_p3b_tree = [
	[
		'id'       => 'aaaa0001',
		'elType'   => 'container',
		'settings' => [],
		'elements' => [
			[
				'id'         => 'bbbb0001',
				'elType'     => 'widget',
				'widgetType' => 'heading',
				'settings'   => [ 'title' => '原標題' ],
				'elements'   => [],
			],
			[
				'id'         => 'bbbb0002',
				'elType'     => 'widget',
				'widgetType' => 'text-editor',
				'settings'   => [ 'editor' => '<p>內文</p>' ],
				'elements'   => [],
			],
		],
	],
	[
		'id'       => 'aaaa0002',
		'elType'   => 'container',
		'settings' => [],
		'elements' => [],
	],
];
$ys_p3b_check( 'new_id 是 8 碼小寫 hex', 1 === preg_match( '/^[0-9a-f]{8}$/', YSElementorTree::new_id() ) );
$ys_p3b_check( 'locate 找到 bbbb0002 在 [0,1]', [ [ 0, 1 ] ] === YSElementorTree::locate( $ys_p3b_tree, 'bbbb0002' ) );
$ys_p3b_check( 'resolve_one 找不到回 WP_Error', is_wp_error( YSElementorTree::resolve_one( $ys_p3b_tree, 'zzzz9999' ) ) );
$ys_p3b_dup      = $ys_p3b_tree;
$ys_p3b_dup[1]['id'] = 'aaaa0001';
$ys_p3b_check( 'resolve_one 重複 ID 回 element_id_ambiguous', 'element_id_ambiguous' === ( YSElementorTree::resolve_one( $ys_p3b_dup, 'aaaa0001' ) instanceof WP_Error ? YSElementorTree::resolve_one( $ys_p3b_dup, 'aaaa0001' )->get_error_code() : '' ) );
$ys_p3b_check( 'count_nodes＝4', 4 === YSElementorTree::count_nodes( $ys_p3b_tree ) );
$ys_p3b_check( 'max_depth＝2', 2 === YSElementorTree::max_depth( $ys_p3b_tree ) );
$ys_p3b_check( 'node_at [0,0] 是 heading', 'heading' === ( YSElementorTree::node_at( $ys_p3b_tree, [ 0, 0 ] )['widgetType'] ?? '' ) );

$ys_p3b_used  = YSElementorTree::collect_ids( $ys_p3b_tree );
$ys_p3b_copy  = YSElementorTree::regen_ids( $ys_p3b_tree[0], $ys_p3b_used );
$ys_p3b_new   = YSElementorTree::collect_ids( [ $ys_p3b_copy ] );
$ys_p3b_check( 'regen_ids 產生 3 個新 ID、都不重複舊的', 3 === count( $ys_p3b_new ) && [] === array_intersect( array_keys( $ys_p3b_new ), [ 'aaaa0001', 'bbbb0001', 'bbbb0002', 'aaaa0002' ] ) );
$ys_p3b_check( 'regen_ids 保留內容', '原標題' === ( $ys_p3b_copy['elements'][0]['settings']['title'] ?? '' ) );

$ys_p3b_t2 = $ys_p3b_tree;
$ys_p3b_removed = YSElementorTree::remove_at( $ys_p3b_t2, [ 0, 0 ] );
$ys_p3b_check( 'remove_at 拿掉 heading', 'bbbb0001' === ( $ys_p3b_removed['id'] ?? '' ) && 1 === count( $ys_p3b_t2[0]['elements'] ) );
$ys_p3b_ok = YSElementorTree::insert_at( $ys_p3b_t2, [ 1 ], 0, $ys_p3b_removed );
$ys_p3b_check( 'insert_at 放進第二個容器', true === $ys_p3b_ok && 'bbbb0001' === ( $ys_p3b_t2[1]['elements'][0]['id'] ?? '' ) );
$ys_p3b_ok = YSElementorTree::insert_at( $ys_p3b_t2, [], 99, [ 'id' => 'cccc0001', 'elType' => 'container', 'settings' => [], 'elements' => [] ] );
$ys_p3b_check( 'insert_at 位置超過就放最後', true === $ys_p3b_ok && 'cccc0001' === ( end( $ys_p3b_t2 )['id'] ?? '' ) );
$ys_p3b_check( 'is_ancestor：容器是自己子元素的祖先', true === YSElementorTree::is_ancestor_path( [ 0 ], [ 0, 1 ] ) && false === YSElementorTree::is_ancestor_path( [ 0, 1 ], [ 0 ] ) );

/* ── Elementor：結構與內容規則 ───────────────────────── */
$ys_p3b_codes = static function ( array $errors ): array {
	return array_values( array_unique( array_column( $errors, 'code' ) ) );
};
$ys_p3b_check( '頂層容器＋元件：通過', [] === YSElementorRules::validate_nodes( $ys_p3b_tree, null ) );
$ys_p3b_check( '元件放頂層：widget_at_root', in_array( 'widget_at_root', $ys_p3b_codes( YSElementorRules::validate_nodes( [ $ys_p3b_tree[0]['elements'][0] ], null ) ), true ) );
$ys_p3b_check( 'column 放進 container：bad_parent', in_array( 'bad_parent', $ys_p3b_codes( YSElementorRules::validate_nodes( [ [ 'id' => 'x1', 'elType' => 'column', 'settings' => [], 'elements' => [] ] ], 'container' ) ), true ) );
$ys_p3b_section = [
	'id'       => 's1',
	'elType'   => 'section',
	'settings' => [],
	'elements' => [
		[
			'id'       => 'c1',
			'elType'   => 'column',
			'settings' => [ '_column_size' => 100 ],
			'elements' => [ [ 'id' => 'w1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'x' ], 'elements' => [] ] ],
		],
	],
];
$ys_p3b_check( '舊式 section > column > widget：通過', [] === YSElementorRules::validate_nodes( [ $ys_p3b_section ], null ) );
$ys_p3b_check( '元件放進 section（少 column）：bad_parent', in_array( 'bad_parent', $ys_p3b_codes( YSElementorRules::validate_nodes( [ $ys_p3b_tree[0]['elements'][0] ], 'section' ) ), true ) );
$ys_p3b_check( '未註冊的元件：unknown_widget_type', in_array( 'unknown_widget_type', $ys_p3b_codes( YSElementorRules::validate_nodes( [ [ 'id' => 'q', 'elType' => 'container', 'settings' => [], 'elements' => [ [ 'id' => 'q2', 'elType' => 'widget', 'widgetType' => 'ysmcp-no-such-widget', 'settings' => [], 'elements' => [] ] ] ] ], null ) ), true ) );
$ys_p3b_check( 'custom_css 拒收', in_array( 'forbidden_setting', $ys_p3b_codes( YSElementorRules::validate_nodes( [ [ 'id' => 'q', 'elType' => 'container', 'settings' => [ 'custom_css' => 'body{}' ], 'elements' => [] ] ], null ) ), true ) );
$ys_p3b_check( '文字裡有 <script> 拒收', in_array( 'unsafe_html', $ys_p3b_codes( YSElementorRules::validate_nodes( [ [ 'id' => 'q', 'elType' => 'container', 'settings' => [], 'elements' => [ [ 'id' => 'q3', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>x</p><script>1</script>' ], 'elements' => [] ] ] ] ], null ) ), true ) );
$ys_p3b_check( '遮蔽字串不能寫回', in_array( 'masked_value', $ys_p3b_codes( YSElementorRules::validate_nodes( [ [ 'id' => 'q', 'elType' => 'container', 'settings' => [ 'x' => '[ys-mcp-masked: 12 chars]' ], 'elements' => [] ] ], null ) ), true ) );
$ys_p3b_check( 'HTML 規則與 Woo 一致：on* 拒收', null !== YSElementorRules::html_violation( '<div onmouseover="x()">' ) );
$ys_p3b_check( '色碼判斷：#fff、#A1B2C3、rgba() 是寫死', YSElementorRules::is_literal_color( '#fff' ) && YSElementorRules::is_literal_color( '#A1B2C3' ) && YSElementorRules::is_literal_color( 'rgba(0,0,0,.5)' ) );
$ys_p3b_check( '色碼判斷：空字串不是寫死', ! YSElementorRules::is_literal_color( '' ) );
$ys_p3b_check( 'Kit 參照格式', 'globals/colors?id=primary' === YSElementorRules::global_ref( 'colors', 'primary' ) && 'globals/typography?id=abc123' === YSElementorRules::global_ref( 'typography', 'abc123' ) );

// 插入或搬進一般元件（不是巢狀元件）底下：要擋。
$ys_p3b_check( 'container 放進一般元件 heading 底下：bad_parent', in_array( 'bad_parent', $ys_p3b_codes( YSElementorRules::validate_nodes( [ [ 'id' => 'n1', 'elType' => 'container', 'settings' => [], 'elements' => [] ] ], 'widget:heading' ) ), true ) );
$ys_p3b_check( 'parent_problem：一般元件底下不能放東西', null !== YSElementorRules::parent_problem( 'widget:heading', 'container' ) );

// 寫死樣式偵測（含裝置版本的鍵：Elementor 3.4 起 _tablet／_mobile 沒有獨立控制項）。
$ys_p3b_w = static fn( array $settings ): array => [ [ 'id' => 'L1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => $settings, 'elements' => [] ] ];
$ys_p3b_check( '寫死色碼 → literal_color_rejected', [ 'literal_color_rejected' ] === $ys_p3b_codes( YSElementorRules::new_literals( $ys_p3b_w( [ 'title_color' => '#123456' ] ), [] ) ) );
$ys_p3b_check( '裝置版本的寫死色碼（title_color_tablet）也擋', [ 'literal_color_rejected' ] === $ys_p3b_codes( YSElementorRules::new_literals( $ys_p3b_w( [ 'title_color_tablet' => '#abcdef' ] ), [] ) ) );
$ys_p3b_check( '寫死字型 → literal_font_rejected', [ 'literal_font_rejected' ] === $ys_p3b_codes( YSElementorRules::new_literals( $ys_p3b_w( [ 'typography_font_family' => 'Roboto' ] ), [] ) ) );
$ys_p3b_check( '只有 Kit 參照 → 不擋', [] === YSElementorRules::new_literals( $ys_p3b_w( [ '__globals__' => [ 'title_color' => 'globals/colors?id=primary' ] ] ), [] ) );
$ys_p3b_check( '原本就有的寫死色碼（page-write 沿用）→ 不擋', [] === YSElementorRules::new_literals( $ys_p3b_w( [ 'title_color' => '#123456' ] ), YSElementorRules::literal_fingerprints( $ys_p3b_w( [ 'title_color' => '#123456' ] ) ) ) );
$ys_p3b_check( '新的動態標籤 → dynamic_tag_rejected', [ 'dynamic_tag_rejected' ] === $ys_p3b_codes( YSElementorRules::new_literals( $ys_p3b_w( [ '__dynamic__' => [ 'title' => '[elementor-tag id="x" name="post-title"]' ] ] ), [] ) ) );
$ys_p3b_check( '管理員沒開允許 → literal_allowed 為 false', false === YSElementorRules::literal_allowed() );

echo "\n結果：PASS {$ys_p3b_pass}　FAIL {$ys_p3b_fail}\n";
exit( $ys_p3b_fail > 0 ? 1 : 0 );
