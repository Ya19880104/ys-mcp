<?php
/**
 * P3-B DEV 實測：清掉 setup 與測試建的資料（wp eval-file tests/fixtures/p3b-teardown.php [keep-probe]）
 *
 * 只清自己的：meta _ysmcp_p3b_test=1 或名稱／代碼／登入名帶 ysmcptest-p3b 前綴的訂單、商品、優惠券、頁面、使用者，
 * 以及探針 option。帶 keep-probe 時保留商品 ysmcptest-p3b-probe（結帳頁檢查用，最後一次才刪）。
 * 每一類印出刪了幾筆；最後印殘留檢查。
 *
 * @package YangSheep\MCP\Tests
 */

defined( 'ABSPATH' ) || exit;

$ys_p3b_keep_probe = in_array( 'keep-probe', (array) ( $args ?? [] ), true );
$ys_p3b_count      = [];

// 1. 訂單（含退款與筆記）：HPOS 用 wc_get_orders 的 meta_query。
$ys_p3b_orders = wc_get_orders(
	[
		'limit'      => -1,
		'type'       => 'shop_order',
		'status'     => array_keys( wc_get_order_statuses() ),
		'meta_query' => [ [ 'key' => '_ysmcp_p3b_test', 'value' => '1' ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	]
);
$ys_p3b_count['orders']  = 0;
$ys_p3b_count['refunds'] = 0;
$ys_p3b_count['notes']   = 0;
foreach ( $ys_p3b_orders as $ys_p3b_order ) {
	foreach ( $ys_p3b_order->get_refunds() as $ys_p3b_refund ) {
		$ys_p3b_refund->delete( true );
		++$ys_p3b_count['refunds'];
	}
	foreach ( wc_get_order_notes( [ 'order_id' => $ys_p3b_order->get_id() ] ) as $ys_p3b_note ) {
		wc_delete_order_note( $ys_p3b_note->id );
		++$ys_p3b_count['notes'];
	}
	$ys_p3b_order->delete( true );
	++$ys_p3b_count['orders'];
}

// 2. 優惠券（代碼前綴）。
$ys_p3b_coupons          = get_posts(
	[
		'post_type'      => 'shop_coupon',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		's'              => 'ysmcptest-p3b',
	]
);
$ys_p3b_count['coupons'] = 0;
foreach ( $ys_p3b_coupons as $ys_p3b_cid ) {
	$ys_p3b_coupon = new WC_Coupon( $ys_p3b_cid );
	if ( 0 === strpos( $ys_p3b_coupon->get_code(), 'ysmcptest-p3b' ) ) {
		$ys_p3b_coupon->delete( true );
		++$ys_p3b_count['coupons'];
	}
}

// 3. 商品（名稱前綴）。
$ys_p3b_count['products'] = 0;
foreach ( wc_get_products( [ 'limit' => -1, 'status' => array_keys( get_post_statuses() ), 'return' => 'objects' ] ) as $ys_p3b_product ) {
	$ys_p3b_name = $ys_p3b_product->get_name();
	if ( 0 !== strpos( $ys_p3b_name, 'ysmcptest-p3b' ) || ( $ys_p3b_keep_probe && 'ysmcptest-p3b-probe' === $ys_p3b_name ) ) {
		continue;
	}
	foreach ( $ys_p3b_product->get_children() as $ys_p3b_child ) {
		$ys_p3b_child_product = wc_get_product( $ys_p3b_child );
		if ( $ys_p3b_child_product ) {
			$ys_p3b_child_product->delete( true );
		}
	}
	$ys_p3b_product->delete( true );
	++$ys_p3b_count['products'];
}

// 4. 頁面（含修訂版本、Elementor CSS 檔）。
$ys_p3b_pages          = get_posts(
	[
		'post_type'      => 'page',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_key'       => '_ysmcp_p3b_test', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	]
);
$ys_p3b_count['pages'] = 0;
$ys_p3b_upload         = wp_upload_dir();
foreach ( $ys_p3b_pages as $ys_p3b_page ) {
	$ys_p3b_css = trailingslashit( $ys_p3b_upload['basedir'] ) . 'elementor/css/post-' . (int) $ys_p3b_page . '.css';
	wp_delete_post( $ys_p3b_page, true ); // 修訂版本一起刪。
	if ( file_exists( $ys_p3b_css ) ) {
		wp_delete_file( $ys_p3b_css );
	}
	++$ys_p3b_count['pages'];
}

// 5. 使用者。
require_once ABSPATH . 'wp-admin/includes/user.php';
$ys_p3b_count['users'] = 0;
$ys_p3b_user           = get_user_by( 'login', 'ysmcptest-p3b-e' );
if ( $ys_p3b_user ) {
	wp_delete_user( $ys_p3b_user->ID );
	++$ys_p3b_count['users'];
}

// 6. 探針 option。
delete_option( 'ysmcp_p3b_probe_refund_calls' );

foreach ( $ys_p3b_count as $ys_p3b_key => $ys_p3b_n ) {
	echo $ys_p3b_key . '=' . (int) $ys_p3b_n . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

// 殘留檢查。
global $wpdb;
$ys_p3b_left = [
	'posts_like_ysmcptest'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 'ysmcptest-p3b%'" . ( $ys_p3b_keep_probe ? " AND post_title <> 'ysmcptest-p3b-probe'" : '' ) ), // phpcs:ignore WordPress.DB
	'postmeta_p3b'          => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_ysmcp_p3b_test'" ), // phpcs:ignore WordPress.DB
	'hpos_orders_meta_p3b'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key = '_ysmcp_p3b_test'" ), // phpcs:ignore WordPress.DB
	'hpos_orders_probe_pay' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE payment_method = 'ysmcp_p3b_probe'" ), // phpcs:ignore WordPress.DB
	'users_p3b'             => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE 'ysmcptest-p3b%'" ), // phpcs:ignore WordPress.DB
	'probe_option'          => false === get_option( 'ysmcp_p3b_probe_refund_calls', false ) ? 0 : 1,
];
foreach ( $ys_p3b_left as $ys_p3b_key => $ys_p3b_n ) {
	echo 'left_' . $ys_p3b_key . '=' . (int) $ys_p3b_n . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}
