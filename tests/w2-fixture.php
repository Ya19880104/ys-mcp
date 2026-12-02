<?php
/**
 * v0.2 W2 DEV 實測的測試資料：建立、快照、清理（wp eval-file tests/w2-fixture.php <指令> [參數]）
 *
 * 指令：
 * - setup <管理員ID>：建立測試帳號、測試 option、P3-D 用的三個測試商品，挑既有訂單與會員（只讀），印 KEY=VALUE。
 * - snapshot：每張 wp_ys% 資料表的筆數、最大 id、小表的內容雜湊，另加 wp_posts、wp_users、ys_ec_ option；清理前後比對用。
 * - buyer [密碼]：瀏覽器下單用的測試買家 ysmcptest_w2_buyer（WP 帳號＋YS CART 轉成電商會員），印 BUYER_*。
 * - teardown BASE_…=… …：照標記清掉本次建立的資料（見下）。參數是 setup 印出的 BASE_* 各行。
 *
 * 標記（teardown 只刪符合的）：
 * - 使用者登入名 ysmcptest_ 開頭（連同它們建立的附件、文章）；YS MCP 代理名稱 ysmcptest- 開頭（連同授權、核准單、稽核列）。
 * - 商品、分類、品牌名稱 ysmcptest 開頭；優惠券代碼 YSMCPTEST 開頭；文章標題 ysmcptest- 開頭；option ysmcptest_ 開頭。
 * - 訂單：id 大於起點、帳單 Email 是 ysmcptest 開頭的；連同所有帶 order_id 欄位、指向這些訂單的列。
 * - 會員：Email 是 ysmcptest 開頭的 YS CART 會員（連同地址、購物金、等級紀錄）。
 * - ys_ec_logs：id 大於起點、而且 channel=mcp，或訊息／context 提到上面的訂單、商品、優惠券、會員。
 *
 * 這是測試清理腳本：YS CART 自己的刪除路徑（商品永久刪除、訂單刪除、分類刪除）能用的就用，
 * 被使用過的優惠券 YS CART 只會改停用保留，所以優惠券與附屬列直接刪。
 *
 * @package YangSheep\MCP\Tests
 */

defined( 'ABSPATH' ) || exit;

global $wpdb;

$ys_w2_cmd = isset( $args[0] ) ? (string) $args[0] : '';
$ys_w2_p   = $wpdb->prefix;

/**
 * 印一行 KEY=VALUE。
 *
 * @param string $key   名稱。
 * @param mixed  $value 值。
 */
$ys_w2_out = static function ( string $key, $value ): void {
	echo $key . '=' . $value . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
};

/** 這張表有沒有某欄。 */
$ys_w2_has_col = static function ( string $table, string $col ) use ( $wpdb ): bool {
	return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $col ) ); // phpcs:ignore WordPress.DB
};

/** 起點：各表最大 id。 */
$ys_w2_max = static function ( string $table ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM `{$table}`" ); // phpcs:ignore WordPress.DB
};

if ( 'snapshot' === $ys_w2_cmd ) {
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $ys_w2_p . 'ys' ) . '%' ) );
	sort( $tables );
	foreach ( $tables as $table ) {
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB
		$max   = $ys_w2_has_col( $table, 'id' ) ? $ys_w2_max( $table ) : '-';
		$hash  = '-';
		if ( $count <= 3000 ) {
			$rows = $wpdb->get_results( "SELECT * FROM `{$table}`", ARRAY_N ); // phpcs:ignore WordPress.DB
			$lines = array_map( 'serialize', (array) $rows );
			sort( $lines );
			$hash = substr( md5( implode( "\n", $lines ) ), 0, 12 );
		}
		echo "{$table} {$count} {$max} {$hash}\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
	echo 'wp_posts ' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) . ' ' . (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ) . " -\n"; // phpcs:ignore
	echo 'wp_users ' . (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) . ' ' . (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" ) . " -\n"; // phpcs:ignore
	$opts = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'ys\\_ec\\_%' AND option_name NOT LIKE '%transient%' AND option_name NOT REGEXP 'heartbeat|progress|cursor|queue|_lock|_last_' ORDER BY option_name", ARRAY_N ); // phpcs:ignore
	echo 'options_ys_ec ' . count( $opts ) . ' - ' . substr( md5( serialize( $opts ) ), 0, 12 ) . "\n"; // phpcs:ignore
	$mine = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'ysmcptest%'" ); // phpcs:ignore
	echo 'options_ysmcptest ' . (int) $mine . " - -\n"; // phpcs:ignore
	// 逐列明細：設定表、折扣表逐列雜湊，ys_ec_ option 逐項雜湊（含排程類），比對時才找得到是哪一列變了。
	foreach ( [ 'ys_ec_settings' => 'setting_key', 'ys_mcp_settings' => 'setting_key', 'ys_ec_discounts' => 'id' ] as $t => $pk ) {
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$ys_w2_p}{$t} ORDER BY {$pk}", ARRAY_A ) as $row ) { // phpcs:ignore
			echo "row:{$t}:{$row[$pk]} - - " . substr( md5( serialize( $row ) ), 0, 12 ) . "\n"; // phpcs:ignore
		}
	}
	foreach ( (array) $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'ys\\_ec\\_%' AND option_name NOT LIKE '%transient%' ORDER BY option_name", ARRAY_N ) as $opt ) { // phpcs:ignore
		echo "opt:{$opt[0]} - - " . substr( md5( (string) $opt[1] ), 0, 12 ) . "\n"; // phpcs:ignore
	}
	return;
}

if ( 'setup' === $ys_w2_cmd ) {
	$admin = isset( $args[1] ) ? (int) $args[1] : 1;
	wp_set_current_user( $admin );

	// 起點（teardown 只看這之後的列）。
	foreach ( [ 'ys_ec_orders', 'ys_ec_customers', 'ys_ec_logs', 'ys_ec_email_logs', 'ys_ec_coupons', 'ys_ec_categories', 'ys_ec_carts', 'ys_ec_webhook_fanout_receipts', 'ys_ec_webhook_deliveries', 'ys_mcp_audit', 'ys_mcp_approvals', 'ys_mcp_grants' ] as $t ) {
		$ys_w2_out( 'BASE_' . strtoupper( $t ), $ys_w2_max( $ys_w2_p . $t ) );
	}
	$ys_w2_out( 'BASE_POSTS', (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ) ); // phpcs:ignore
	$ys_w2_out( 'BASE_USERS', (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" ) ); // phpcs:ignore
	// dev-smoke.sh 收尾會寫一列 oauth_dcr_enabled＝1（預設值）；原本沒有這列的話 teardown 刪掉它。
	$ys_w2_out( 'BASE_DCR_ROW', (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ys_w2_p}ys_mcp_settings WHERE setting_key = 'oauth_dcr_enabled'" ) ); // phpcs:ignore
	// 折扣的更新時間（測試訂單套到自動折扣時 YS CART 會加使用次數、改更新時間；teardown 扣回次數並還原時間）。
	foreach ( (array) $wpdb->get_results( "SELECT id, updated_at FROM {$ys_w2_p}ys_ec_discounts WHERE updated_at IS NOT NULL" ) as $d ) { // phpcs:ignore
		$ys_w2_out( 'DISC_' . (int) $d->id . '_UPDATED', str_replace( ' ', 'T', (string) $d->updated_at ) );
	}

	// 1. 測試帳號。
	$users = [
		'ysmcptest_w2_admin'   => 'administrator',
		'ysmcptest_p3d_editor' => 'editor',
	];
	foreach ( $users as $login => $role ) {
		$user = get_user_by( 'login', $login );
		if ( $user ) {
			WP_CLI::error( "測試帳號 {$login} 已存在：先跑 teardown。" );
		}
		$uid = wp_insert_user(
			[
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 32 ),
				'user_email' => str_replace( '_', '-', $login ) . '@example.com',
				'role'       => $role,
			]
		);
		if ( is_wp_error( $uid ) ) {
			WP_CLI::error( '建立測試帳號失敗：' . $uid->get_error_message() );
		}
		$ys_w2_out( 'UID_' . strtoupper( $login ), $uid );
	}

	// 2. dev-smoke.sh 第 8 節要的測試 option。
	update_option( 'ysmcptest_settings', [ 'api_key' => 'sk_' . 'live_ysmcptest_123456', 'label' => 'ysmcptest-label' ], false );
	update_option( 'ysmcptest_api_token', 'tok_ysmcptest_abcdef', false );

	// 3. P3-D 的三個測試商品（草稿，經 YS CART 的商品模型建立）。
	$make = static function ( array $data ) use ( $ys_w2_out ): int {
		$id = \YangSheep\Ecommerce\Models\YSProduct::create( $data );
		if ( ! $id ) {
			WP_CLI::error( '建立測試商品失敗：' . $data['title'] );
		}
		return (int) $id;
	};
	$ys_w2_out(
		'P_SIMPLE',
		$make(
			[
				'title'             => 'ysmcptest-p3d-simple',
				'slug'              => 'ysmcptest-p3d-simple',
				'type'              => 'simple',
				'status'            => 'draft',
				'price'             => '1200',
				'sku'               => 'YSMCPTEST-P3D-S1',
				'stock_qty'         => -1,
				'description'       => '<p>原始描述</p>',
				'short_description' => '原始短描述',
			]
		)
	);
	$ys_w2_out(
		'P_VARIABLE',
		$make(
			[
				'title'     => 'ysmcptest-p3d-variable',
				'slug'      => 'ysmcptest-p3d-variable',
				'type'      => 'variable',
				'status'    => 'draft',
				'stock_qty' => -1,
			]
		)
	);
	$ys_w2_out(
		'P_DENIED',
		$make(
			[
				'title'     => 'ysmcptest-p3d-denied',
				'slug'      => 'ysmcptest-p3d-denied',
				'type'      => 'simple',
				'status'    => 'draft',
				'price'     => '100',
				'stock_qty' => -1,
			]
		)
	);

	// 4. 既有資料（只讀）。
	$order = (int) $wpdb->get_var( "SELECT i.order_id FROM {$ys_w2_p}ys_ec_invoices i JOIN {$ys_w2_p}ys_ec_orders o ON o.id = i.order_id WHERE i.order_id > 0 ORDER BY i.id DESC LIMIT 1" ); // phpcs:ignore
	$ys_w2_out( 'ORDER_ID', $order );
	$ys_w2_out( 'ORDER_DENIED', (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$ys_w2_p}ys_ec_orders WHERE id <> %d AND status <> 'trash' ORDER BY id DESC LIMIT 1", $order ) ) ); // phpcs:ignore
	$ys_w2_out( 'CUSTOMER_ID', (int) $wpdb->get_var( "SELECT c.id FROM {$ys_w2_p}ys_ec_customers c WHERE c.user_id > 0 ORDER BY c.id ASC LIMIT 1" ) ); // phpcs:ignore
	$ys_w2_out( 'PRODUCT_SLUG', (string) $wpdb->get_var( "SELECT slug FROM {$ys_w2_p}ys_ec_products WHERE status = 'publish' AND type = 'variable' ORDER BY id ASC LIMIT 1" ) ); // phpcs:ignore
	return;
}

if ( 'buyer' === $ys_w2_cmd ) {
	// 瀏覽器下單用的測試買家（YS CART 的優惠券要會員才能用）：WP 帳號＋YS CART「把 WP 使用者轉成電商會員」。
	// 密碼由呼叫端給（在本機產生、只存在本機暫存檔）；帳號在 teardown 刪除。
	$pass = isset( $args[1] ) ? (string) $args[1] : '';
	$user = get_user_by( 'login', 'ysmcptest_w2_buyer' );
	if ( ! $user ) {
		if ( strlen( $pass ) < 16 ) {
			WP_CLI::error( '要給至少 16 字的密碼。' );
		}
		$uid = wp_insert_user(
			[
				'user_login' => 'ysmcptest_w2_buyer',
				'user_pass'  => $pass,
				'user_email' => 'ysmcptest-w2-buyer@example.com',
				'role'       => 'subscriber',
			]
		);
		if ( is_wp_error( $uid ) ) {
			WP_CLI::error( '建立測試買家失敗：' . $uid->get_error_message() );
		}
	} else {
		$uid = (int) $user->ID;
	}
	$ys_w2_out( 'BUYER_USER', $uid );
	$ys_w2_out( 'BUYER_CUSTOMER', (int) \YangSheep\Ecommerce\Models\YSCustomer::convert_wp_user( (int) $uid ) );
	return;
}

if ( 'teardown' === $ys_w2_cmd ) {
	// 起點：setup 印出的 BASE_*，用 KEY=VALUE 參數傳進來（例：BASE_YS_EC_ORDERS=123 …）。
	// 另收 DISC_<折扣ID>_UPDATED=<日期T時間>：setup 時的折扣更新時間。
	$base         = [];
	$disc_updated = [];
	foreach ( array_slice( (array) $args, 1 ) as $arg ) {
		$arg = trim( (string) $arg );
		if ( preg_match( '/^(BASE_[A-Z_]+)=(\d+)$/', $arg, $m ) ) {
			$base[ $m[1] ] = (int) $m[2];
		} elseif ( preg_match( '/^DISC_(\d+)_UPDATED=(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)$/', $arg, $m ) ) {
			$disc_updated[ (int) $m[1] ] = str_replace( 'T', ' ', $m[2] );
		}
	}
	foreach ( [ 'BASE_YS_EC_ORDERS', 'BASE_YS_EC_CUSTOMERS', 'BASE_YS_EC_LOGS', 'BASE_POSTS', 'BASE_USERS' ] as $need ) {
		if ( ! isset( $base[ $need ] ) ) {
			WP_CLI::error( "缺 {$need}：不清理（避免刪到別人的資料）。" );
		}
	}
	$admin = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = '{$wpdb->prefix}capabilities' AND m.meta_value LIKE '%administrator%' WHERE u.user_login NOT LIKE 'ysmcptest%' ORDER BY u.ID ASC LIMIT 1" ); // phpcs:ignore
	wp_set_current_user( $admin );
	$done   = [];
	$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $ys_w2_p . 'ys' ) . '%' ) );
	$uids   = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE %s", 'ysmcptest%' ) ) ); // phpcs:ignore

	// 1. 訂單（id 大於起點、測試 Email）與指向它們的列。
	$orders = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$ys_w2_p}ys_ec_orders WHERE id > %d AND billing_email LIKE %s", $base['BASE_YS_EC_ORDERS'], 'ysmcptest%' ) ) ); // phpcs:ignore
	$done['orders'] = implode( ',', $orders );
	if ( [] !== $orders ) {
		$in = implode( ',', $orders );
		// 1a. 測試訂單套到的折扣：YS CART 下單時加了使用次數（取消不歸還），先照使用列扣回、還原更新時間，再刪使用列。
		if ( $ys_w2_has_col( $ys_w2_p . 'ys_ec_discount_usage', 'discount_id' ) ) {
			foreach ( (array) $wpdb->get_results( "SELECT discount_id, COUNT(*) AS n FROM {$ys_w2_p}ys_ec_discount_usage WHERE order_id IN ({$in}) GROUP BY discount_id" ) as $u ) { // phpcs:ignore
				$did = (int) $u->discount_id;
				$set = $wpdb->prepare( 'used_count = GREATEST(CAST(used_count AS SIGNED) - %d, 0)', (int) $u->n );
				if ( isset( $disc_updated[ $did ] ) ) {
					$set .= $wpdb->prepare( ', updated_at = %s', $disc_updated[ $did ] );
				}
				$wpdb->query( $wpdb->prepare( "UPDATE {$ys_w2_p}ys_ec_discounts SET {$set} WHERE id = %d", $did ) ); // phpcs:ignore
				$done[ 'discount_used_count:' . $did ] = '-' . (int) $u->n . ( isset( $disc_updated[ $did ] ) ? ' updated_at 還原' : ' updated_at 沒有起點值' );
			}
		}
		// 1b. 網址通知的扇出收據與投遞（source_event_id 是「事件:訂單」或「訂單:序號」）；只刪起點之後的。
		$num_re = '(^|[^0-9])(' . $in . ')([^0-9]|$)';
		$num_re = str_replace( ',', '|', $num_re );
		foreach ( $tables as $table ) {
			if ( ! $ys_w2_has_col( $table, 'source_event_id' ) ) {
				continue;
			}
			$key = 'BASE_' . strtoupper( substr( $table, strlen( $ys_w2_p ) ) );
			if ( ! isset( $base[ $key ] ) ) {
				$done[ 'skipped:' . $table ] = "沒有 {$key}";
				continue;
			}
			$n = $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE id > %d AND source_event_id REGEXP %s", $base[ $key ], $num_re ) ); // phpcs:ignore WordPress.DB
			if ( $n ) {
				$done[ 'rows:' . $table ] = $n;
			}
		}
		foreach ( $tables as $table ) {
			if ( $table === $ys_w2_p . 'ys_ec_orders' || ! $ys_w2_has_col( $table, 'order_id' ) ) {
				continue;
			}
			$n = $wpdb->query( "DELETE FROM `{$table}` WHERE order_id IN ({$in})" ); // phpcs:ignore WordPress.DB
			if ( $n ) {
				$done[ 'rows:' . $table ] = $n;
			}
		}
		// 狀態效果收據（event_id＝「訂單:序號」）、取消後付款監控（option ys_ec_cancel_watch_<訂單>）。
		foreach ( $tables as $table ) {
			if ( $ys_w2_has_col( $table, 'event_id' ) && ! $ys_w2_has_col( $table, 'order_id' ) ) {
				foreach ( $orders as $oid ) {
					$n = $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE event_id LIKE %s", $wpdb->esc_like( $oid . ':' ) . '%' ) ); // phpcs:ignore WordPress.DB
					if ( $n ) {
						$done[ 'rows:' . $table ] = ( $done[ 'rows:' . $table ] ?? 0 ) + $n;
					}
				}
			}
		}
		foreach ( $orders as $oid ) {
			if ( delete_option( 'ys_ec_cancel_watch_' . $oid ) ) {
				$done[ 'cancel_watch:' . $oid ] = 1;
			}
		}
		foreach ( $orders as $oid ) {
			if ( \YangSheep\Ecommerce\Models\YSOrder::find( $oid ) ) {
				\YangSheep\Ecommerce\Models\YSOrder::delete( $oid, 'admin_purge' );
			}
		}
	}

	// 2. 優惠券（YS CART 對用過的券只改停用，所以直接刪；連同領取與使用列）。
	$coupons = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$ys_w2_p}ys_ec_coupons WHERE code LIKE %s", 'YSMCPTEST%' ) ) ); // phpcs:ignore
	$done['coupons'] = implode( ',', $coupons );
	if ( [] !== $coupons ) {
		$in = implode( ',', $coupons );
		foreach ( [ 'ys_ec_coupon_usage', 'ys_ec_coupon_claims' ] as $t ) {
			if ( $ys_w2_has_col( $ys_w2_p . $t, 'coupon_id' ) ) {
				$wpdb->query( "DELETE FROM {$ys_w2_p}{$t} WHERE coupon_id IN ({$in})" ); // phpcs:ignore
			}
		}
		$wpdb->query( "DELETE FROM {$ys_w2_p}ys_ec_coupons WHERE id IN ({$in})" ); // phpcs:ignore
	}

	// 3. 商品（經 YS CART 的永久刪除：連同屬性、規格、圖片、分類關聯）。
	$products = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$ys_w2_p}ys_ec_products WHERE title LIKE %s", 'ysmcptest%' ) ) ); // phpcs:ignore
	$done['products'] = implode( ',', $products );
	foreach ( $products as $pid ) {
		try {
			$row = \YangSheep\Ecommerce\Models\YSProduct::find( $pid );
			if ( $row && 'trash' !== $row->status ) {
				\YangSheep\Ecommerce\Models\YSProduct::delete( $pid );
			}
			\YangSheep\Ecommerce\Models\YSProduct::force_delete( $pid );
		} catch ( \Throwable $e ) {
			$done[ 'product_error:' . $pid ] = $e->getMessage();
		}
	}
	// 永久刪除沒帶走的附屬列（修訂紀錄、溫層投影等，凡是有 product_id 欄、指向測試商品的）。
	if ( [] !== $products ) {
		$in = implode( ',', $products );
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $ys_w2_p . 'ys' ) . '%' ) ) as $table ) {
			if ( $table !== $ys_w2_p . 'ys_ec_products' && $ys_w2_has_col( $table, 'product_id' ) ) {
				$n = $wpdb->query( "DELETE FROM `{$table}` WHERE product_id IN ({$in})" ); // phpcs:ignore WordPress.DB
				if ( $n ) {
					$done[ 'rows:' . $table ] = ( $done[ 'rows:' . $table ] ?? 0 ) + $n;
				}
			}
		}
	}
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ys_w2_p}ys_ec_products WHERE title LIKE %s", 'ysmcptest%' ) ); // phpcs:ignore
	$done['products_left'] = $left;

	// 4. 分類、品牌。
	foreach ( [ 'categories' => '\YangSheep\Ecommerce\Models\YSCategory', 'brands' => '\YangSheep\Ecommerce\Models\YSBrand' ] as $t => $class ) {
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$ys_w2_p}ys_ec_{$t} WHERE name LIKE %s", 'ysmcptest%' ) ) ); // phpcs:ignore
		$done[ $t ] = implode( ',', $ids );
		foreach ( $ids as $id ) {
			if ( class_exists( $class ) && method_exists( $class, 'delete' ) ) {
				$class::delete( $id );
			}
		}
		if ( [] !== $ids ) {
			$wpdb->query( "DELETE FROM {$ys_w2_p}ys_ec_{$t} WHERE id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore
		}
	}

	// 4b. 智慧搜尋熱門關鍵字（add-on；測試中途失敗時留下的）。
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ys_w2_p . 'ys_ss_keywords' ) ) ) {
		$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$ys_w2_p}ys_ss_keywords WHERE keyword LIKE %s", 'ysmcptest%' ) ); // phpcs:ignore
		if ( $n ) {
			$done['ss_keywords'] = $n;
		}
	}

	// 5. YS CART 會員（測試 Email）。
	$customers = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$ys_w2_p}ys_ec_customers WHERE id > %d AND email LIKE %s", $base['BASE_YS_EC_CUSTOMERS'], 'ysmcptest%' ) ) ); // phpcs:ignore
	$done['customers'] = implode( ',', $customers );
	if ( [] !== $customers ) {
		$in     = implode( ',', $customers );
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $ys_w2_p . 'ys' ) . '%' ) );
		foreach ( $tables as $table ) {
			if ( $table !== $ys_w2_p . 'ys_ec_customers' && $ys_w2_has_col( $table, 'customer_id' ) ) {
				$n = $wpdb->query( "DELETE FROM `{$table}` WHERE customer_id IN ({$in})" ); // phpcs:ignore
				if ( $n ) {
					$done[ 'rows:' . $table ] = ( $done[ 'rows:' . $table ] ?? 0 ) + $n;
				}
			}
		}
		$wpdb->query( "DELETE FROM {$ys_w2_p}ys_ec_customers WHERE id IN ({$in})" ); // phpcs:ignore
	}

	// 6. 購物車：起點之後、測試帳號的或放了測試商品的（瀏覽器下單時登入前後各一台）。
	if ( isset( $base['BASE_YS_EC_CARTS'] ) ) {
		$cart_where = [ $wpdb->prepare( 'user_id > %d', $base['BASE_USERS'] ), $wpdb->prepare( 'items LIKE %s', '%' . $wpdb->esc_like( 'YSMCPTEST' ) . '%' ) ];
		if ( [] !== $uids ) {
			$cart_where[] = 'user_id IN (' . implode( ',', $uids ) . ')';
		}
		if ( [] !== $products ) {
			$cart_where[] = $wpdb->prepare( 'items REGEXP %s', '"product_id": ?"?(' . implode( '|', $products ) . ')"?([^0-9]|$)' );
		}
		$done['carts'] = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$ys_w2_p}ys_ec_carts WHERE id > %d AND (" . implode( ' OR ', $cart_where ) . ')', $base['BASE_YS_EC_CARTS'] ) ); // phpcs:ignore
	} else {
		$done['skipped:carts'] = '沒有 BASE_YS_EC_CARTS';
	}

	// 7. 寄信紀錄：起點之後寄給測試 Email 的。
	if ( isset( $base['BASE_YS_EC_EMAIL_LOGS'] ) && $ys_w2_has_col( $ys_w2_p . 'ys_ec_email_logs', 'recipient' ) ) {
		$done['email_logs'] = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$ys_w2_p}ys_ec_email_logs WHERE id > %d AND recipient LIKE %s", $base['BASE_YS_EC_EMAIL_LOGS'], '%ysmcptest%' ) ); // phpcs:ignore
	}

	// 8. YS MCP 代理：先撤銷（啟用中的不能刪），再刪（連同授權、權杖），再刪核准單與稽核列。
	$agents = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$ys_w2_p}ys_mcp_agents WHERE name LIKE %s", 'ysmcptest-%' ) ) ); // phpcs:ignore
	$done['agents'] = implode( ',', $agents );
	foreach ( $agents as $aid ) {
		\YangSheep\MCP\Agents\YSAgentRepository::revoke( $aid );
		$r = \YangSheep\MCP\Agents\YSAgentRepository::delete( $aid );
		if ( is_wp_error( $r ) ) {
			$done[ 'agent_error:' . $aid ] = $r->get_error_message();
		}
	}
	if ( [] !== $agents ) {
		$in = implode( ',', $agents );
		$done['approvals'] = (int) $wpdb->query( "DELETE FROM {$ys_w2_p}ys_mcp_approvals WHERE agent_id IN ({$in})" ); // phpcs:ignore
		$done['audit']     = (int) $wpdb->query( "DELETE FROM {$ys_w2_p}ys_mcp_audit WHERE agent_id IN ({$in})" ); // phpcs:ignore
	}
	// dev-smoke.sh 自己建、自己刪的 OAuth 代理留下的核准單、稽核、授權列（代理已不存在）；只刪起點之後的。
	foreach ( [ 'ys_mcp_approvals', 'ys_mcp_audit', 'ys_mcp_grants' ] as $t ) {
		$key = 'BASE_' . strtoupper( $t );
		if ( isset( $base[ $key ] ) ) {
			$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$ys_w2_p}{$t} WHERE id > %d AND agent_id NOT IN (SELECT id FROM {$ys_w2_p}ys_mcp_agents)", $base[ $key ] ) ); // phpcs:ignore
			if ( $n ) {
				$done[ 'orphans:' . $t ] = $n;
			}
		}
	}
	// dev-smoke.sh 收尾寫入的 oauth_dcr_enabled＝1：setup 時沒有這列、而且值是預設 1，就刪掉（讀值不變，仍是預設 1）。
	if ( isset( $base['BASE_DCR_ROW'] ) && 0 === $base['BASE_DCR_ROW'] ) {
		$dcr = $wpdb->get_var( "SELECT setting_value FROM {$ys_w2_p}ys_mcp_settings WHERE setting_key = 'oauth_dcr_enabled'" ); // phpcs:ignore
		if ( null !== $dcr ) {
			if ( '1' === trim( (string) $dcr, '" ' ) ) {
				$wpdb->delete( $ys_w2_p . 'ys_mcp_settings', [ 'setting_key' => 'oauth_dcr_enabled' ] ); // phpcs:ignore
				$done['dcr_row'] = '刪除（原本沒有、值是預設 1）';
			} else {
				$done['dcr_row'] = '保留：值不是預設 1（' . $dcr . '），要人工確認';
			}
		}
	}

	// 9. 測試帳號建立的附件與文章、標題 ysmcptest- 的文章、測試帳號、測試 option。
	$posts = [];
	if ( [] !== $uids ) {
		$posts = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_author IN (" . implode( ',', $uids ) . ')', $base['BASE_POSTS'] ) ) ); // phpcs:ignore
	}
	$posts = array_unique( array_merge( $posts, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_title LIKE %s", $base['BASE_POSTS'], 'ysmcptest%' ) ) ) ) ); // phpcs:ignore
	$done['posts'] = implode( ',', $posts );
	foreach ( $posts as $post_id ) {
		if ( 'attachment' === get_post_type( $post_id ) ) {
			wp_delete_attachment( $post_id, true );
		} else {
			wp_delete_post( $post_id, true );
		}
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $uids as $uid ) {
		wp_delete_user( $uid );
	}
	$done['users'] = implode( ',', $uids );
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'ysmcptest%'" ) as $opt ) { // phpcs:ignore
		delete_option( $opt );
	}

	// 10. ys_ec_logs（放最後：刪帳號、刪會員本身也會寫日誌）：起點之後、跟測試資料有關的列。
	// YS CART 刪訂單時把會員排進「請求結束時重算訂單統計」的佇列，在 shutdown（PHP_INT_MAX）才跑；那時會員已刪，
	// 會補寫一列「customer order stats refresh skipped missing customers」（context 有 skipped_ids）——比這裡的 DELETE 晚。
	// 所以先把佇列跑掉（YSCustomerOrderStatsService::flush），日誌就在下面的 DELETE 之前寫好；收尾再掛一個 shutdown 掃一次。
	$ys_w2_stats = '\YangSheep\Ecommerce\Services\Customer\YSCustomerOrderStatsService';
	if ( class_exists( $ys_w2_stats ) && method_exists( $ys_w2_stats, 'flush' ) ) {
		call_user_func( [ $ys_w2_stats, 'flush' ] );
		$done['stats_flush'] = 'YSCustomerOrderStatsService::flush 已先跑';
	}
	// YS CART 的 context JSON 冒號後有空白（"order_id": 123），比對時空白、引號都放寬。
	$where = [ "channel = 'mcp'", $wpdb->prepare( 'user_id > %d', $base['BASE_USERS'] ) ];
	if ( [] !== $uids ) {
		$where[] = 'user_id IN (' . implode( ',', $uids ) . ')';
	}
	foreach ( [ 'ysmcptest', 'YSMCPTEST' ] as $needle ) {
		$like    = '%' . $wpdb->esc_like( $needle ) . '%';
		$where[] = $wpdb->prepare( '(message LIKE %s OR context LIKE %s)', $like, $like );
	}
	$id_keys = [
		'order_id'    => $orders,
		'product_id'  => $products,
		'customer_id' => $customers,
	];
	foreach ( $id_keys as $k => $ids ) {
		if ( [] === $ids ) {
			continue;
		}
		$where[] = $wpdb->prepare( 'context REGEXP %s', '"' . $k . '": ?"?(' . implode( '|', $ids ) . ')"?([^0-9]|$)' );
		if ( 'order_id' === $k && $ys_w2_has_col( $ys_w2_p . 'ys_ec_logs', 'order_id' ) ) {
			$where[] = 'order_id IN (' . implode( ',', $ids ) . ')';
		}
	}
	// 刪會員後 YS CART 重算訂單統計，會寫一列「skipped_ids」列出已不存在的會員。
	if ( [] !== $customers ) {
		$where[] = $wpdb->prepare( '(context LIKE %s AND context REGEXP %s)', '%' . $wpdb->esc_like( '"skipped_ids"' ) . '%', '[^0-9](' . implode( '|', $customers ) . ')([^0-9]|$)' );
	}
	$done['ys_ec_logs'] = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$ys_w2_p}ys_ec_logs WHERE id > %d AND (" . implode( ' OR ', $where ) . ')', $base['BASE_YS_EC_LOGS'] ) ); // phpcs:ignore
	// 剩下的新日誌列印出來人工判讀（排程對別的訂單寫的、訪客結帳取 token 這類，內容認不出是不是測試造成的）。
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, channel, user_id, order_id, LEFT(message, 60) AS msg FROM {$ys_w2_p}ys_ec_logs WHERE id > %d ORDER BY id LIMIT 80", $base['BASE_YS_EC_LOGS'] ) ) as $l ) { // phpcs:ignore
		$done[ 'left_log:' . $l->id ] = $l->channel . '|u=' . ( $l->user_id ?? '-' ) . '|o=' . ( $l->order_id ?? '-' ) . '|' . preg_replace( '/\s+/', ' ', (string) $l->msg );
	}

	// 收尾：這個請求結束時（YS CART 自己的 shutdown flush 之後，同為 PHP_INT_MAX、較晚掛上所以較晚跑）再刪一次
	// 提到測試會員的 skipped_ids 日誌，並印 late_skipped_logs=筆數。
	if ( [] !== $customers ) {
		$late_like  = '%' . $wpdb->esc_like( '"skipped_ids"' ) . '%';
		$late_regex = '[^0-9](' . implode( '|', $customers ) . ')([^0-9]|$)';
		$late_base  = (int) $base['BASE_YS_EC_LOGS'];
		$late_table = $ys_w2_p . 'ys_ec_logs';
		add_action(
			'shutdown',
			static function () use ( $late_like, $late_regex, $late_base, $late_table ): void {
				global $wpdb;
				$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$late_table} WHERE id > %d AND context LIKE %s AND context REGEXP %s", $late_base, $late_like, $late_regex ) ); // phpcs:ignore
				echo 'late_skipped_logs=' . $n . "\n";
			},
			PHP_INT_MAX
		);
	}

	foreach ( $done as $k => $v ) {
		$ys_w2_out( $k, '' === $v ? '-' : $v );
	}
	return;
}

WP_CLI::error( '用法：wp eval-file tests/w2-fixture.php <setup 管理員ID|buyer 密碼|snapshot|teardown BASE_…=…>' );
