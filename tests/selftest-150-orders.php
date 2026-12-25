<?php
/**
 * YS MCP 1.5.0 自我測試：改訂單狀態、移到垃圾桶、永久刪除之前，先說明 YS CART 會不會擋（YSCartOrderGuard）。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-150-orders.php --user=<管理員>
 * YS CART 3.0.6 起與更早的版本規則不同，兩邊的期望都寫在這裡，照網站上的版本比對。
 * 涵蓋：
 * 1 取消 PayUni 繳費代碼的那一句照版本寫；「訂單異常」改成結束狀態的庫存照版本寫，出貨過的不補。
 * 2 顧客回報過轉帳、訂閱續約訂單、付款還沒有結果、付款紀錄讀不出來、收過錢的「訂單異常」改回待付款：開核准單之前就說明，訂單不動。
 * 3 等候付款的繳費代碼單照舊可以取消（先查詢再取消），核准單上「取消方式」只有一列。
 * 4 永久刪除：錢還沒退、繳費代碼還沒到期的先說明；可以刪的照刪。
 * 5 送出之後 YS CART 才說要店家勾選的：狀態表單與 REST 都回同一個代碼，訂單不動。
 * 6 給店家的「新訂單」信照版本列。
 * 自建訂單編號 YSMCP03150…，結束時讀回前綴再刪。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\YSCart\YSCartEnv;
use YangSheep\MCP\Tools\YSCart\YSCartOrderGuard;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;

global $wpdb;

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
		$t_check( $label, true === $r, is_string( $r ) ? $r : '' );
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
$t_has  = static function ( string $text, array $parts ): bool {
	foreach ( $parts as $p ) {
		if ( false === mb_strpos( $text, $p ) ) {
			return false;
		}
	}
	return true;
};
$t_is   = static fn( $r, string $code, array $parts = [] ): bool => is_wp_error( $r ) && $code === $r->get_error_code() && $t_has( $r->get_error_message(), $parts );

$t_admin = get_current_user_id();
if ( ! user_can( $t_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$t_try(
	'[1] 取消繳費代碼單的那一句：YS CART 3.0.5 起寫「會自動恢復」，更早的寫「不會自動恢復」；都寫不會自動退款',
	static function () use ( $t_has, $t_json ) {
		$text = static fn( string $v ): string => YSCartOrderTools::live_code_row( $v )['value'];
		$old  = array_map( $text, [ '3.0.0', '3.0.2.1.6' ] );
		$new  = array_map( $text, [ '3.0.5', '3.0.5.1', '3.0.6' ] );
		foreach ( $old as $t ) {
			if ( ! $t_has( $t, [ '訂單不會自動恢復', '不會自動退款', '先向 PayUni 查詢' ] ) ) {
				return $t;
			}
		}
		foreach ( $new as $t ) {
			if ( ! $t_has( $t, [ '訂單會自動恢復', '不會自動退款', '先向 PayUni 查詢' ] ) || $t_has( $t, [ '不會自動恢復' ] ) ) {
				return $t;
			}
		}
		return true;
	}
);

if ( ! YSCartEnv::available() ) {
	$t_skipped( '[1]～[6] YS CART 訂單', '站上沒有 YS CART' );
} else {
	$t_ns       = '\YangSheep\Ecommerce\Services\\';
	$t_attempt  = $t_ns . 'Payment\YSPaymentAttempt';
	$t_dispatch = $t_ns . 'Payment\YSPaymentDispatch';
	$t_new6     = is_callable( [ $t_ns . 'Order\YSOrderCancelService', 'view' ] );
	$t_orders   = [];
	$t_table    = $wpdb->prefix . 'ys_ec_orders';
	$t_order    = static fn( int $id ): object => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t_table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB
	$t_new      = static function ( array $x = [], array $detail = [] ) use ( $wpdb, $t_admin, $t_table, &$t_orders ): int {
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$t_table,
			$x + [
				'order_number'       => 'YSMCP03150' . wp_rand( 100000, 999999 ),
				'customer_id'        => 0,
				'user_id'            => $t_admin,
				'status'             => 'pending',
				'subtotal'           => 100,
				'total'              => 100,
				'payment_method'     => 'ys_ec_payuni_credit',
				'gateway_id'         => 'ys_ec_payuni_credit',
				'payment_detail'     => [] === $detail ? null : wp_json_encode( $detail ),
				'billing_name'       => 'ysmcp03-150 帳單',
				'billing_phone'      => '0900000000',
				'billing_email'      => 'ysmcp03-150@example.com',
				'shipping_name'      => 'ysmcp03-150 收件',
				'shipping_phone'     => '0900000000',
				'created_at'         => current_time( 'mysql' ),
				'status_event_queue' => '[]', // YS CART 建的訂單都是這個值；空值時它不肯改狀態。
			]
		);
		if ( ! $ok ) {
			throw new \RuntimeException( '建測試訂單失敗：' . $wpdb->last_error );
		}
		$t_orders[] = (int) $wpdb->insert_id;
		return (int) $wpdb->insert_id;
	};
	// 有一筆送出去的付款：用 YS CART 自己的類別產生付款紀錄（紀錄綁訂單編號，所以先建單再寫）。
	$t_sent = static function ( array $x, array $extra = [] ) use ( $t_new, $wpdb, $t_table, $t_attempt, $t_dispatch ): int {
		$id     = $t_new( $x );
		$method = (string) ( $x['payment_method'] ?? 'ys_ec_payuni_credit' );
		$detail = $t_attempt::begin( [], $method, $method );
		$record = $t_dispatch::make( $id, $detail['ys_payment_attempt'], $method )['record'];
		$detail['ys_payment_dispatch'] = [ 'state' => 'submitted' ] + $record;
		$wpdb->update( $t_table, [ 'payment_detail' => wp_json_encode( $extra + $detail ) ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $id;
	};
	$t_code = static fn( array $x = [] ): int => $t_sent(
		$x + [ 'payment_method' => 'ys_ec_payuni_atm', 'gateway_id' => 'ys_ec_payuni_atm' ],
		[ 'mer_trade_no' => 'YSMCP03150C', 'type' => 'atm', 'pay_no' => '99981234567890', 'expire_date' => wp_date( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ]
	);
	$t_ask  = static function ( int $id, string $to, bool $paid = false ) use ( $t_order ) {
		return YSCartOrderTools::validate_status( [ 'order_id' => $id, 'status' => $to, 'expected_status' => (string) $t_order( $id )->status ] + ( $paid ? [ 'confirm_unpaid' => true ] : [] ) );
	};
	$t_card = static function ( int $id, string $to ) use ( $t_order ): array {
		$card = YSCartOrderTools::preview_status( [ 'order_id' => $id, 'status' => $to, 'expected_status' => (string) $t_order( $id )->status, 'confirm_unpaid' => true ] );
		return is_array( $card ) ? array_map( static fn( array $r ): string => $r['label'] . '：' . $r['value'], (array) $card['rows'] ) : [ is_wp_error( $card ) ? $card->get_error_code() . '：' . $card->get_error_message() : '' ];
	};
	echo '（YS CART ' . ( defined( 'YS_ECOMMERCE_VERSION' ) ? YS_ECOMMERCE_VERSION : '?' ) . '，' . ( $t_new6 ? '3.0.6 起的規則' : '3.0.5.1 以前的規則' ) . "）\n";

	/* ───── 1 庫存 ───── */
	$t_try(
		'[1] 「訂單異常」改成取消、付款失敗、逾時：3.0.6 起補回庫存，更早的不補、教怎麼補；沒付款的待付款單照舊補回',
		static function () use ( $t_new6, $t_json ) {
			$o   = static fn( string $s ): object => (object) [ 'id' => 0, 'status' => $s, 'payment_method' => 'ys_ec_bank_transfer', 'gateway_id' => 'ys_ec_bank_transfer', 'gateway_trade_no' => '', 'paid_at' => null, 'payment_detail' => '', 'total' => '100.00', 'refunded_amount' => '0.00', 'currency' => 'TWD', 'tracking_number' => '' ];
			$act = static fn( string $from, string $to ): string => implode( '｜', YSCartOrderTools::actions_for( $to, $o( $from ) ) );
			foreach ( [ 'cancelled', 'failed', 'timeout' ] as $to ) {
				$t    = $act( 'abnormal', $to );
				$back = false !== mb_strpos( $t, '補回這張訂單扣掉的庫存' );
				$no   = false !== mb_strpos( $t, '庫存不會補回' ) && false !== mb_strpos( $t, '待付款' );
				if ( $t_new6 ? ! $back || $no : $back || ! $no ) {
					return $to . '：' . $t;
				}
			}
			return false !== mb_strpos( $act( 'pending', 'cancelled' ), '補回這張訂單扣掉的庫存' ) ? true : $act( 'pending', 'cancelled' );
		}
	);

	/* ───── 2 一定會被擋的，開核准單之前就說 ───── */
	$t_try(
		'[2] 顧客回報過轉帳：不能改成待付款、等候付款、付款失敗、逾時；取消要店家先到銀行核對；改成處理中照開',
		static function () use ( $t_new, $t_ask, $t_is, $t_dump ) {
			$id = $t_new( [ 'status' => 'remit_reported', 'payment_method' => 'ys_ec_bank_transfer', 'gateway_id' => 'ys_ec_bank_transfer' ] );
			foreach ( [ 'pending', 'failed', 'timeout' ] as $to ) {
				$r = $t_ask( $id, $to );
				if ( ! $t_is( $r, YSCartOrderGuard::REFUSED, [ '回報已經轉帳', '訂單沒有動', '訂單頁' ] ) ) {
					return $to . ' ' . $t_dump( $r );
				}
			}
			$c = $t_ask( $id, 'cancelled' );
			$p = $t_ask( $id, 'processing', true );
			return $t_is( $c, YSCartOrderGuard::CONFIRM, [ '到銀行核對', 'YS MCP 不代勾', 'page=ys-ec-orders' ] ) && true === $p ? true : $t_dump( $c ) . $t_dump( $p );
		}
	);
	$t_try(
		'[2] 訂閱的續約訂單：不能用改狀態標記成已付款（帶了 confirm_unpaid 也一樣），原因是 YS CART 的原文；改成取消不受影響',
		static function () use ( $t_new, $t_ask, $t_is, $t_dump ) {
			$id = $t_new( [], [ 'type' => 'subscription_renewal', 'subscription_id' => 999999 ] );
			$r  = $t_ask( $id, 'processing', true );
			$c  = $t_ask( $id, 'cancelled' );
			return $t_is( $r, YSCartOrderGuard::REFUSED, [ '續訂單', '訂單沒有動' ] ) && ! $t_is( $c, YSCartOrderGuard::REFUSED ) ? true : $t_dump( $r ) . $t_dump( $c );
		}
	);
	$t_try(
		'[2] 有一筆付款還沒有結果：改成付款失敗、逾時不收；改成取消，3.0.6 起照開並寫「先向金流查」，更早的不收',
		static function () use ( $t_sent, $t_ask, $t_card, $t_is, $t_has, $t_new6, $t_dump, $t_json ) {
			$id = $t_sent( [] );
			foreach ( [ 'failed', 'timeout' ] as $to ) {
				$r = $t_ask( $id, $to );
				if ( ! $t_is( $r, YSCartOrderGuard::PENDING, [ '還沒有結果', '訂單沒有動' ] ) ) {
					return $to . ' ' . $t_dump( $r );
				}
			}
			$c = $t_ask( $id, 'cancelled' );
			if ( ! $t_new6 ) {
				return $t_is( $c, YSCartOrderGuard::PENDING, [ '還沒有結果', '金流後台' ] ) ? true : $t_dump( $c );
			}
			$rows = $t_card( $id, 'cancelled' );
			return true === $c && $t_has( implode( '｜', $rows ), [ '取消方式：YS CART 先向金流查這筆付款', '要店家自己在後台確認' ] ) ? true : $t_dump( $c ) . $t_json( $rows );
		}
	);
	$t_try(
		'[2] 付款紀錄讀不出來：不能改成取消、付款失敗、逾時，請店家到金流後台查',
		static function () use ( $t_new, $wpdb, $t_table, $t_ask, $t_is, $t_dump ) {
			$id = $t_new( [], [ 'ys_payment_dispatch' => [ 'state' => 'submitted' ] ] );
			foreach ( [ 'cancelled', 'failed', 'timeout' ] as $to ) {
				$r = $t_ask( $id, $to );
				if ( ! $t_is( $r, YSCartOrderGuard::REFUSED, [ '付款紀錄讀不出來', '金流後台', '訂單沒有動' ] ) ) {
					return $to . ' ' . $t_dump( $r );
				}
			}
			return true;
		}
	);
	$t_try(
		'[2] 收過錢的「訂單異常」改回待付款：3.0.6 起要店家先看過款項、自己勾選；沒收過錢的照開；更早的版本照開',
		static function () use ( $t_new, $t_ask, $t_is, $t_new6, $t_dump ) {
			$paid = $t_new( [ 'status' => 'abnormal', 'paid_at' => current_time( 'mysql' ), 'gateway_trade_no' => 'YSMCP03150T' ] );
			$none = $t_new( [ 'status' => 'abnormal' ] );
			$a    = $t_ask( $paid, 'pending' );
			$b    = $t_ask( $none, 'pending' );
			$ok   = $t_new6 ? $t_is( $a, YSCartOrderGuard::CONFIRM, [ '再付一次', 'YS MCP 不代勾', '訂單頁' ] ) : ! $t_is( $a, YSCartOrderGuard::CONFIRM );
			return $ok && true === $b ? true : $t_dump( $a ) . $t_dump( $b );
		}
	);
	$t_try(
		'[2] 一般訂單不受影響：沒付過款的待付款單可以取消、改成付款失敗；已付款的照舊回「已經收款」',
		static function () use ( $t_new, $t_ask, $t_is, $t_dump ) {
			$id   = $t_new();
			$paid = $t_new( [ 'status' => 'processing', 'paid_at' => current_time( 'mysql' ), 'gateway_trade_no' => 'YSMCP03150T' ] );
			$a    = $t_ask( $id, 'cancelled' );
			$b    = $t_ask( $id, 'failed' );
			$c    = $t_ask( $paid, 'cancelled' );
			return true === $a && true === $b && $t_is( $c, 'ys_mcp_yscart_paid_order' ) ? true : $t_dump( $a ) . $t_dump( $b ) . $t_dump( $c );
		}
	);

	/* ───── 3 繳費代碼單 ───── */
	$t_try(
		'[3] 等候付款的繳費代碼單：可以取消，「取消方式」只有一列、照版本寫；改成付款失敗不收，請改用已取消',
		static function () use ( $t_code, $t_order, $t_ask, $t_card, $t_is, $t_has, $t_dump, $t_json ) {
			$id = $t_code();
			if ( ! YSCartOrderTools::is_live_code( $t_order( $id ) ) ) {
				return '測試訂單不是等候付款的代碼單：' . $t_json( $t_order( $id )->payment_detail );
			}
			$c    = $t_ask( $id, 'cancelled' );
			$rows = $t_card( $id, 'cancelled' );
			$how  = array_values( array_filter( $rows, static fn( string $r ): bool => 0 === strpos( $r, '取消方式：' ) ) );
			$f    = $t_ask( $id, 'failed' );
			$back = version_compare( (string) YS_ECOMMERCE_VERSION, '3.0.5', '>=' ) ? '訂單會自動恢復' : '訂單不會自動恢復';
			return true === $c && 1 === count( $how ) && $t_has( $how[0], [ '先向 PayUni 查詢', '查不到結果', $back ] ) && $t_is( $f, YSCartOrderGuard::PENDING, [ '請改成「已取消」' ] ) && false === mb_strpos( implode( '｜', $rows ), '按下後' )
				? true : $t_dump( $c ) . $t_json( $rows ) . $t_dump( $f );
		}
	);

	/* ───── 4 永久刪除 ───── */
	$t_try(
		'[4] 永久刪除：沒有款項的照開；錢還沒退的先說明（3.0.6 起請店家在確認視窗勾選，更早的是 YS CART 的拒絕原因）；代碼還沒到期的 3.0.6 起要等',
		static function () use ( $t_new, $t_code, $t_is, $t_new6, $t_dump ) {
			$ask  = static fn( int $id ) => YSCartOrderTools::validate_delete( [ 'order_id' => $id ] );
			$free = $ask( $t_new( [ 'status' => 'trash' ] ) );
			$paid = $ask( $t_new( [ 'status' => 'trash', 'paid_at' => current_time( 'mysql' ), 'gateway_trade_no' => 'YSMCP03150T' ] ) );
			$code = $ask( $t_code( [ 'status' => 'trash' ] ) );
			$ok   = true === $free && ( $t_new6
				? $t_is( $paid, YSCartOrderGuard::CONFIRM, [ '沒有刪除', '永久刪除', 'YS MCP 不代勾' ] ) && $t_is( $code, YSCartOrderGuard::PENDING, [ '到期', '訂單沒有動' ] )
				: $t_is( $paid, YSCartOrderGuard::REFUSED, [ '現在不能永久刪除' ] ) );
			return $ok ? true : $t_dump( $free ) . $t_dump( $paid ) . $t_dump( $code );
		}
	);

	/* ───── 5 送出之後才說的 ───── */
	$t_try(
		'[5] 狀態表單的回應：帶「要店家勾選」記號的回 shop_confirm 並附原文；一般拒絕、別的步驟不算',
		static function () use ( $t_order, $t_new, $t_is, $t_dump ) {
			$o    = $t_order( $t_new() );
			$page = static fn( string $attr ): string => '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><div class="ysca-notice-line" ' . $attr . '><span>查不到這筆付款的結果，請先到金流後台確認。</span></div></body></html>';
			$a    = YSCartOrderGuard::page_asks( $page( 'data-ys-order-cancel-step="confirm"' ), $o );
			$b    = YSCartOrderGuard::page_asks( $page( 'data-ys-error-code="order_status_money_unconfirmed" data-ys-error-reason="unrefunded"' ), $o );
			$c    = YSCartOrderGuard::page_asks( $page( 'data-ys-order-cancel-step="refused"' ), $o );
			$d    = YSCartOrderGuard::page_asks( $page( '' ), $o );
			$ok   = $t_is( $a, YSCartOrderGuard::CONFIRM, [ '查不到這筆付款的結果', 'YS MCP 不代勾' ] ) && $t_is( $b, YSCartOrderGuard::CONFIRM, [ '查不到這筆付款的結果' ] );
			return $ok && null === $c && null === $d ? true : $t_dump( $a ) . $t_dump( $b ) . $t_dump( $c ) . $t_dump( $d );
		}
	);
	$t_try(
		'[5] REST 的回應：confirm_unpaid、money_unconfirmed 回 shop_confirm，訂單已經被改過的寫現在的狀態；其他錯誤照舊',
		static function () use ( $t_order, $t_new, $t_is, $t_dump ) {
			$o  = $t_order( $t_new( [ 'status' => 'cancelled' ] ) );
			$fn = static fn( $data ) => YSCartOrderGuard::rest_asks( [ 'data' => $data, 'message' => '請先確認沒有收到這筆款項。' ], '移到垃圾桶', $o );
			$a  = $fn( [ 'confirm_unpaid' => [ [ 'id' => 1 ] ], 'order_changed' => true ] );
			$b  = $fn( [ 'money_unconfirmed' => true ] );
			$ok = $t_is( $a, YSCartOrderGuard::CONFIRM, [ '請先確認沒有收到這筆款項', '訂單現在是「' . YSCartEnv::order_status_label( $o ) . '」', '不要重試' ] ) && $t_is( $b, YSCartOrderGuard::CONFIRM ) && false === mb_strpos( $b->get_error_message(), '訂單現在是' );
			return $ok && null === $fn( [ 'reason' => 'status_changed' ] ) && null === $fn( null ) ? true : $t_dump( $a ) . $t_dump( $b );
		}
	);
	$t_try(
		'[5] 移到垃圾桶、永久刪除沒有做成：寫原因、訂單現在的狀態、能不能再送；沒有權限與伺服器出錯的照原來的說法',
		static function () use ( $t_order, $t_new, $t_is, $t_has, $t_dump ) {
			$o    = $t_order( $t_new( [ 'status' => 'cancelled' ] ) );
			$say  = static fn( string $code, string $text, array $data = [], string $was = 'cancelled', int $status = 409, ?object $now = null ) => YSCartOrderGuard::rest_refused( [ 'status' => $status, 'ok' => false, 'data' => $data, 'message' => $text, 'code' => $code ], '把訂單移到垃圾桶', $was, $now ?? $o );
			$no   = '不要重試';
			$may  = '才可以再送一次';
			$here = '訂單現在是「' . YSCartEnv::order_status_label( $o ) . '」';
			$all  = [
				'要退款'       => [ $say( 'order_trash_requires_void', '這張訂單已收款 $900，要先退款才能刪除。' ), [ '要先退款', '（order_trash_requires_void）', $here . '。', $no ] ],
				'先取消了'     => [ $say( 'order_trash_failed', '訂單已改成「已取消」，這次沒有移到垃圾桶。', [ 'cancelled_first' => true ], 'pending' ), [ $here . '（原本是「' . YSCartEnv::order_status_label( $o, 'pending' ) . '」）', $may ] ],
				'寫入沒贏'     => [ $say( 'order_trash_write_refused', '本次沒有移到垃圾桶。', [ 'reason' => 'write_lost' ] ), [ $may ] ],
				'狀態被改'     => [ $say( 'order_trash_write_refused', '訂單狀態剛被改。', [ 'reason' => 'status_changed' ] ), [ $no ] ],
				'款項剛變'     => [ $say( 'order_trash_cancel_refused', '付款資料剛有變動。', [ 'reason' => 'payment_changed' ] ), [ $may ] ],
				'有寫時間'     => [ $say( 'order_trash_payment_in_flight', '請在 14:35 之後再按一次。' ), [ '過了上面寫的時間' ] ],
				'沒有寫時間'   => [ $say( 'order_trash_payment_in_flight', '還沒有收到結果，請開啟訂單核對收款。' ), [ $no ] ],
				'不認得的代碼' => [ $say( 'order_something_new', '這次沒有刪除。' ), [ $no ] ],
			];
			foreach ( $all as $what => [ $e, $parts ] ) {
				if ( ! $t_is( $e, 'ys_mcp_yscart_write_refused', array_merge( [ 'YS CART 沒有把訂單移到垃圾桶' ], $parts ) ) || ( ! in_array( $no, $parts, true ) && $t_has( $e->get_error_message(), [ $no ] ) ) ) {
					return $what . '：' . $t_dump( $e );
				}
			}
			$gone = YSCartOrderGuard::rest_refused( [ 'status' => 409, 'ok' => false, 'data' => null, 'message' => '', 'code' => '' ], '永久刪除訂單', 'trash', null );
			return null === $say( 'x', 'x', [], 'cancelled', 503 ) && null === $say( 'x', 'x', [], 'cancelled', 403 ) && $t_is( $gone, 'ys_mcp_yscart_write_refused', [ '沒有說明', '讀不到這張訂單' ] ) ? true : $t_dump( $gone );
		}
	);
	if ( ! $t_new6 ) {
		$t_skipped( '[5] 真的送出：付款查不到結果時不取消、不移到垃圾桶、不刪除', 'YS CART 3.0.6 起才有' );
	} else {
		$t_try(
			'[5] 真的送出取消：金流查不到結果時回 shop_confirm、訂單不動；查到沒有付款就取消',
			static function () use ( $t_sent, $t_order, $t_is, $t_dump ) {
				$id = $t_sent( [] );
				$r  = YSCartOrderTools::update_status( [ 'order_id' => $id, 'status' => 'cancelled', 'expected_status' => 'pending' ] );
				$s  = (string) $t_order( $id )->status;
				return $t_is( $r, YSCartOrderGuard::CONFIRM, [ 'YS MCP 不代勾', '訂單沒有動' ] ) && 'pending' === $s || is_array( $r ) && 'cancelled' === $r['status'] && 'cancelled' === $s ? true : $t_dump( $r ) . $s;
			}
		);
		$t_try(
			'[5] 真的移到垃圾桶：金流查不到結果時回 shop_confirm、訂單不動；查到沒有付款就移入',
			static function () use ( $t_sent, $t_order, $t_is, $t_dump ) {
				$id = $t_sent( [] );
				$r  = YSCartOrderTools::trash( [ 'order_id' => $id ] );
				$s  = (string) $t_order( $id )->status;
				return $t_is( $r, YSCartOrderGuard::CONFIRM, [ '沒有把訂單移到垃圾桶', '不要重試' ] ) && 'pending' === $s || is_array( $r ) && 'trash' === $s ? true : $t_dump( $r ) . $s;
			}
		);
		$t_try(
			'[5] 真的永久刪除（跳過開單前的檢查）：錢還沒退的回 shop_confirm，訂單還在垃圾桶',
			static function () use ( $t_new, $t_order, $t_is, $t_dump ) {
				$id = $t_new( [ 'status' => 'trash', 'paid_at' => current_time( 'mysql' ), 'gateway_trade_no' => 'YSMCP03150T' ] );
				$r  = YSCartOrderTools::delete( [ 'order_id' => $id ] );
				return $t_is( $r, YSCartOrderGuard::CONFIRM, [ '沒有永久刪除', '不要重試' ] ) && 'trash' === (string) $t_order( $id )->status ? true : $t_dump( $r );
			}
		);
	}

	/* ───── 6 信 ───── */
	$t_try(
		'[6] 給店家的「新訂單」信：3.0.6 起改回待付款不寄、寄過的不再寄；更早的照舊',
		static function () use ( $t_new, $t_order, $t_new6, $wpdb, $t_json ) {
			$once = method_exists( '\YangSheep\Ecommerce\Email\YSEmailManager', 'is_return_to_pending' );
			$keys = static fn( string $to, object $o ): array => array_column( YSCartOrderTools::emails_for( $to, $o ), 'key' );
			$o    = $t_order( $t_new( [ 'status' => 'abnormal' ] ) );
			$back = $keys( 'pending', $o );
			$paid = $keys( 'processing', $o );
			if ( $once === in_array( 'admin_new_order', $back, true ) || ! in_array( 'order_paid', $paid, true ) ) {
				return $t_json( [ $once, $back, $paid ] );
			}
			$had = in_array( 'admin_new_order', $paid, true );
			$log = '\YangSheep\Ecommerce\Email\YSEmailLog';
			if ( ! $once || ! $had || ! is_callable( [ $log, 'table' ] ) ) {
				return true;
			}
			// 這張訂單寄過：YS CART 的寄信紀錄裡有一筆。
			$ok = $wpdb->insert( $log::table(), [ 'order_id' => (int) $o->id, 'email_key' => 'admin_new_order', 'recipient' => 'ysmcp03-150@example.com', 'subject' => 'ysmcp03-150', 'status' => 'sent' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$id = (int) $wpdb->insert_id;
			$to = $keys( 'processing', $o );
			$wpdb->delete( $log::table(), [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $ok && ! in_array( 'admin_new_order', $to, true ) && in_array( 'order_paid', $to, true ) ? true : '寫入 ' . $t_json( $ok ) . ' ' . $wpdb->last_error . $t_json( $to );
		}
	);

	/* ───── 清理 ───── */
	foreach ( $t_orders as $t_id ) {
		if ( 0 !== strpos( (string) $wpdb->get_var( $wpdb->prepare( "SELECT order_number FROM {$t_table} WHERE id = %d", $t_id ) ), 'YSMCP03150' ) ) { // phpcs:ignore WordPress.DB
			continue;
		}
		foreach ( [ 'ys_ec_order_items', 'ys_ec_order_logs' ] as $t_tab ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $t_tab ) ) ) ) { // phpcs:ignore WordPress.DB
				$wpdb->delete( $wpdb->prefix . $t_tab, [ 'order_id' => $t_id ] ); // phpcs:ignore WordPress.DB
			}
		}
		$wpdb->delete( $t_table, [ 'id' => $t_id ] ); // phpcs:ignore WordPress.DB
	}
	$t_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_table} WHERE order_number LIKE %s", $wpdb->esc_like( 'YSMCP03150' ) . '%' ) ); // phpcs:ignore WordPress.DB
	$t_check( '[清理] 自建訂單都刪掉', 0 === $t_left, (string) $t_left );
}

$t_try(
	'[V] CHANGELOG、guides 寫了新的代碼與規則',
	static function () use ( $t_has ) {
		$read  = static fn( string $rel ): string => (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$codes = [ YSCartOrderGuard::CONFIRM, YSCartOrderGuard::PENDING, YSCartOrderGuard::REFUSED ];
		return $t_has( $read( 'CHANGELOG.md' ), $codes ) && $t_has( $read( 'guides/yscart.md' ), array_merge( $codes, [ '會自動恢復並照常處理', '更早的版本不會自動恢復' ] ) );
	}
);
echo "\n{$t_pass} PASS，{$t_fail} FAIL，{$t_skip} SKIP\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
