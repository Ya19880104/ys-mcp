<?php
/**
 * P3-B DEV 實測：建立測試資料（wp eval-file tests/fixtures/p3b-setup.php <管理員ID>）
 *
 * 全部帶 ysmcptest-p3b 前綴或 meta _ysmcp_p3b_test=1，teardown 照這兩個條件清：
 * - 使用者 ysmcptest-p3b-e（shop_manager，之後腳本會改成 editor）
 * - 商品 ysmcptest-p3b-simple（private、目錄隱藏、管理庫存 10、原價 100）
 * - 訂單（2 × 測試商品＝200，付款方式＝探針金流，狀態 processing）
 * - Elementor 頁面 ysmcptest-p3b-elementor（private）：container[A] > heading＋text-editor＋button，container[B] 空（沒有 Elementor 時不建）
 *
 * 輸出 KEY=VALUE，給 dev-smoke-p3b.sh 讀。
 *
 * @package YangSheep\MCP\Tests
 */

defined( 'ABSPATH' ) || exit;

$ys_p3b_admin = isset( $args[0] ) ? (int) $args[0] : 1;
wp_set_current_user( $ys_p3b_admin );

// 1. 測試帳號。
$ys_p3b_login = 'ysmcptest-p3b-e';
$ys_p3b_user  = get_user_by( 'login', $ys_p3b_login );
if ( ! $ys_p3b_user ) {
	$ys_p3b_uid = wp_insert_user(
		[
			'user_login' => $ys_p3b_login,
			'user_pass'  => wp_generate_password( 32 ),
			'user_email' => 'ysmcptest-p3b-e@example.com',
			'role'       => 'shop_manager',
		]
	);
	if ( is_wp_error( $ys_p3b_uid ) ) {
		WP_CLI::error( '建立測試帳號失敗：' . $ys_p3b_uid->get_error_message() );
	}
} else {
	$ys_p3b_uid = $ys_p3b_user->ID;
	( new WP_User( $ys_p3b_uid ) )->set_role( 'shop_manager' );
}

// 2. 測試商品。
$ys_p3b_product = new WC_Product_Simple();
$ys_p3b_product->set_name( 'ysmcptest-p3b-simple' );
$ys_p3b_product->set_status( 'private' );
$ys_p3b_product->set_catalog_visibility( 'hidden' );
$ys_p3b_product->set_regular_price( '100' );
$ys_p3b_product->set_manage_stock( true );
$ys_p3b_product->set_stock_quantity( 10 );
$ys_p3b_product->set_description( '<p>ysmcptest 原始描述</p>' );
$ys_p3b_product->update_meta_data( '_ysmcp_p3b_test', '1' );
$ys_p3b_pid = $ys_p3b_product->save();

// 3. 測試訂單（HPOS：只用 WC 物件 API）。
$ys_p3b_order = wc_create_order( [ 'created_via' => 'ysmcp-p3b-test' ] );
$ys_p3b_order->add_product( wc_get_product( $ys_p3b_pid ), 2 );
$ys_p3b_order->set_address(
	[
		'first_name' => '小明',
		'last_name'  => '王',
		'email'      => 'ysmcptest-p3b-buyer@example.com',
		'phone'      => '0912-345-678',
		'address_1'  => '測試路 1 號',
		'city'       => '台北市',
		'country'    => 'TW',
	],
	'billing'
);
$ys_p3b_order->set_payment_method( 'ysmcp_p3b_probe' );
$ys_p3b_order->set_payment_method_title( 'YS MCP P3-B 探針' );
$ys_p3b_order->set_customer_note( 'ysmcptest 顧客備註' );
$ys_p3b_order->update_meta_data( '_ysmcp_p3b_test', '1' );
$ys_p3b_order->calculate_totals( false );
$ys_p3b_order->save();
$ys_p3b_order->update_status( 'processing', 'ysmcptest 建立' );
$ys_p3b_oid = $ys_p3b_order->get_id();

// 4. Elementor 測試頁（經 Elementor 的 documents->create 與 Document::save）。沒有 Elementor 時不建：PAGE_ID=0、ELEMENTOR=0，
//    dev-smoke-p3b.sh 會略過 Elementor 的測項。
$ys_p3b_page = 0;
if ( class_exists( '\Elementor\Plugin' ) ) {
	$ys_p3b_doc = \Elementor\Plugin::$instance->documents->create(
		'wp-page',
		[
			'post_title'  => 'ysmcptest-p3b-elementor',
			'post_status' => 'private',
		]
	);
	if ( is_wp_error( $ys_p3b_doc ) || ! $ys_p3b_doc ) {
		WP_CLI::error( '建立 Elementor 頁面失敗。' );
	}
	$ys_p3b_tree = [
		[
			'id'       => 'a1000001',
			'elType'   => 'container',
			'settings' => [],
			'elements' => [
				[
					'id'         => 'a1000002',
					'elType'     => 'widget',
					'widgetType' => 'heading',
					'settings'   => [ 'title' => 'ysmcptest 標題', 'typography_typography' => 'custom', 'typography_font_size_tablet' => [ 'unit' => 'px', 'size' => 20, 'sizes' => [] ] ],
					'elements'   => [],
				],
				[
					'id'         => 'a1000003',
					'elType'     => 'widget',
					'widgetType' => 'text-editor',
					'settings'   => [ 'editor' => '<p>ysmcptest 內文</p>' ],
					'elements'   => [],
				],
				[
					'id'         => 'a1000004',
					'elType'     => 'widget',
					'widgetType' => 'button',
					'settings'   => [
						'text' => 'ysmcptest 按鈕',
						'link' => [ 'url' => 'https://example.com/', 'is_external' => '', 'nofollow' => '' ],
					],
					'elements'   => [],
				],
			],
		],
		[
			'id'       => 'b2000001',
			'elType'   => 'container',
			'settings' => [],
			'elements' => [],
		],
	];
	$ys_p3b_doc->save( [ 'elements' => $ys_p3b_tree ] );
	$ys_p3b_page = $ys_p3b_doc->get_main_id();
	update_post_meta( $ys_p3b_page, '_ysmcp_p3b_test', '1' );
}

echo 'USER_E=' . (int) $ys_p3b_uid . "\n";
echo 'PRODUCT_ID=' . (int) $ys_p3b_pid . "\n";
echo 'ORDER_ID=' . (int) $ys_p3b_oid . "\n";
echo 'PAGE_ID=' . (int) $ys_p3b_page . "\n";
echo 'ELEMENTOR=' . ( class_exists( '\Elementor\Plugin' ) ? 1 : 0 ) . "\n";
