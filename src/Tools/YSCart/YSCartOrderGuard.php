<?php
/**
 * 改訂單狀態、永久刪除之前，先用 YS CART 自己的判斷看會不會被擋（1.5.0）
 *
 * YS CART 3.0.6 起，會牽涉款項的動作要店家自己在後台勾選確認（在金流後台查過、到銀行核對過）。YS MCP 不代勾，
 * 所以一定會被擋的在開核准單之前就說明原因與去哪裡做，不讓人核准一張一定失敗的單；說不準的（要先向金流查）寫在核准單上。
 * 只讀這一張訂單，不查金流、不寫入。YS CART 舊版沒有的判斷略過，照舊由它在送出時決定。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartOrderGuard {

	/** 要店家自己在後台勾選確認的。 */
	public const CONFIRM = 'ys_mcp_yscart_shop_confirm';

	/** 有一筆付款還沒有結果，現在不能做。 */
	public const PENDING = 'ys_mcp_yscart_payment_pending';

	/** YS CART 不准這樣改。 */
	public const REFUSED = 'ys_mcp_yscart_status_refused';

	private const ORDER   = '\YangSheep\Ecommerce\Services\Order\\';
	private const PAYMENT = '\YangSheep\Ecommerce\Services\Payment\\';

	/** 移到垃圾桶、永久刪除沒有做成，再送一次可能就好的代碼（剛好撞在一起、還沒處理完）；其他的再送也一樣。 */
	private const AGAIN = [ 'order_trash_events_pending', 'order_trash_failed', 'order_delete_failed', 'order_delete_guard_unavailable', 'order_delete_log_failed', 'order_delete_shipment_log_failed' ];

	/** 句子裡寫了幾點之後再做的，過了那個時間才可以再送。 */
	private const TIMED = [ 'order_trash_payment_in_flight', 'order_delete_events_pending', 'order_delete_affiliate_obligation_pending', 'order_delete_shipment_active', 'order_delete_subscription_busy' ];

	/** 改成結束狀態時，YS CART 會先看付款有沒有結果的狀態（YSOrder::unpaid_terminal_transition_requires_interlock()）。 */
	private const WATCHED = [ 'pending', 'offline_payment', 'remit_reported', 'failed', 'timeout', 'abnormal' ];

	/**
	 * 這次改狀態，YS CART 一定不會做的原因。可以做、或要送出才知道的回 null。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 */
	public static function status_refusal( object $o, string $to ): ?\WP_Error {
		try {
			return self::remit( $o, $to )
				?? self::renewal( $o, $to )
				?? self::unrecorded_money( $o, $to )
				?? self::pending_payment( $o, $to )
				?? self::abnormal_reopen( $o, $to );
		} catch ( \Throwable $e ) {
			return null; // 判斷不了就照舊送出，由 YS CART 決定。
		}
	}

	/**
	 * 取消這張訂單，核准單上要多寫的列：YS CART 會先向金流查一次（3.0.6 起），與它在「取消訂單」視窗寫的提醒。
	 *
	 * @param object $o    訂單。
	 * @param bool   $live 等候付款的 PayUni 代碼單（怎麼取消、代碼還能不能繳已經寫在 YSCartOrderTools::live_code_row()）。
	 * @return array<int, array{label: string, value: string, tone: string}>
	 */
	public static function cancel_rows( object $o, bool $live = false ): array {
		$class = self::ORDER . 'YSOrderCancelService';
		$out   = [];
		try {
			if ( ! $live && is_callable( [ $class, 'has_unfinished_payment' ] ) && $class::has_unfinished_payment( $o ) ) {
				$out[] = [ 'label' => __( '取消方式', 'ys-mcp' ), 'value' => __( 'YS CART 先向金流查這筆付款：查到已付款就不取消；查不到結果時，要店家自己在後台確認沒有收到款項，這次不會取消', 'ys-mcp' ), 'tone' => 'warning' ];
			}
			foreach ( is_callable( [ $class, 'hints' ] ) ? (array) $class::hints( $o ) : [] as $hint ) {
				$hint = self::text( $hint );
				if ( '' !== $hint && 0 !== strpos( $hint, '按下後' ) && ! ( $live && false !== strpos( $hint, '繳費代碼' ) ) ) {
					$out[] = [ 'label' => __( '取消之後', 'ys-mcp' ), 'value' => $hint, 'tone' => 'warning' ];
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $out;
	}

	/**
	 * 永久刪除：垃圾桶裡這張訂單，YS CART 現在不刪的原因（繳費代碼還沒到期、錢還沒退、付款紀錄讀不出來；3.0.6 起另有款項要店家勾選）。
	 * 可以刪、或要送出才知道的回 null。
	 *
	 * @param object $o 訂單。
	 */
	public static function purge_refusal( object $o ): ?\WP_Error {
		$class = self::ORDER . 'YSOrderPurgeUnrefunded';
		try {
			$wait = is_callable( [ $class, 'live_code_message' ] ) ? self::text( $class::live_code_message( $o ) ) : '';
			if ( '' !== $wait ) {
				return new \WP_Error( self::PENDING, '現在不能永久刪除，訂單沒有動。' . $wait );
			}
			$no = self::removal_guard( $o );
			if ( is_array( $no ) ) {
				return new \WP_Error( 'order_trash_payment_watch_active' === ( $no['code'] ?? '' ) ? self::PENDING : self::REFUSED, '現在不能永久刪除，訂單沒有動。' . self::text( $no['message'] ?? '' ) . '訂單頁：' . self::url( $o ) );
			}
			$ask = is_callable( [ $class, 'for_order' ] ) ? $class::for_order( $o ) : null;
			if ( ! is_array( $ask ) ) {
				return null;
			}
			$lines = array_filter( array_map( [ self::class, 'text' ], (array) ( $ask['dialog']['lines'] ?? [] ) ) );
			return new \WP_Error(
				self::CONFIRM,
				'這張訂單還有款項要店家確認，沒有刪除' . ( [] !== $lines ? '：' . implode( '；', array_slice( $lines, 0, 5 ) ) : '。' )
				. self::text( $ask['dialog']['next'] ?? '' ) . '處理好之後，請店家在 YS CART 訂單列表的垃圾桶按「永久刪除」，在確認視窗勾選；YS MCP 不代勾。'
			);
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * YS CART 刪除訂單前的款項守門（店家勾選也不能放行的那些）。沒有這個判斷的版本回 null。
	 *
	 * @param object $o 訂單。
	 * @return array<string, mixed>|null
	 */
	private static function removal_guard( object $o ): ?array {
		$money = self::ORDER . 'YSOrderRemovalMoney';
		$guard = self::ORDER . 'YSOrderRefundEligibility';
		if ( is_callable( [ $money, 'refusal' ] ) && is_callable( [ $money, 'open' ] ) ) {
			return $money::refusal( $o, $money::open( $o ) );
		}
		return is_callable( [ $guard, 'deletion_refusal' ] ) ? $guard::deletion_refusal( $o ) : null;
	}

	/**
	 * 狀態表單送出後，YS CART 回的是「要店家勾選確認」（查不到金流的結果、款項剛變動）。不是的回 null。
	 *
	 * @param string $html 送出後的頁面。
	 * @param object $o    訂單（剛讀回的）。
	 */
	public static function page_asks( string $html, object $o ): ?\WP_Error {
		if ( false === strpos( $html, 'data-ys-order-cancel-step="confirm"' ) && false === strpos( $html, 'data-ys-error-code="order_status_money_unconfirmed"' ) ) {
			return null;
		}
		$dom  = YSCartForm::dom( $html );
		$node = null !== $dom ? ( new \DOMXPath( $dom ) )->query( '//*[@data-ys-order-cancel-step="confirm" or @data-ys-error-code="order_status_money_unconfirmed"]' )->item( 0 ) : null;
		$why  = $node instanceof \DOMElement ? trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) ) : '';
		return self::confirm( $o, $why );
	}

	/**
	 * 訂單動作（移到垃圾桶、永久刪除）的 REST 回應是「要店家勾選確認」。不是的回 null。
	 *
	 * @param array<string, mixed> $res  YSCartRest::call() 的結果。
	 * @param string               $what 動作。
	 * @param object|null          $o    訂單（剛讀回的）。
	 */
	public static function rest_asks( array $res, string $what, ?object $o ): ?\WP_Error {
		$data = is_array( $res['data'] ?? null ) ? $res['data'] : [];
		if ( empty( $data['money_unconfirmed'] ) && empty( $data['confirm_unpaid'] ) ) {
			return null;
		}
		$now = ! empty( $data['order_changed'] ) && null !== $o ? '訂單現在是「' . YSCartEnv::order_status_label( $o ) . '」。' : '';
		return new \WP_Error( self::CONFIRM, "YS CART 沒有{$what}：" . self::text( $res['message'] ?? '' ) . $now . '這要店家自己確認：請店家在 YS CART 的訂單列表操作，在確認視窗勾選；YS MCP 不代勾，不要重試。' );
	}

	/**
	 * 移到垃圾桶、永久刪除沒有做成：YS CART 的原因、訂單現在的狀態（移入前那一步可能已經改成已取消）、能不能再送一次。
	 * 沒有權限、伺服器出錯的回 null（照 YSCartRest::error()）。
	 *
	 * @param array<string, mixed> $res  YSCartRest::call() 的結果。
	 * @param string               $what 動作。
	 * @param string               $was  送出前的狀態。
	 * @param object|null          $o    訂單（剛讀回的）。
	 */
	public static function rest_refused( array $res, string $what, string $was, ?object $o ): ?\WP_Error {
		if ( $res['status'] >= 500 || in_array( $res['status'], [ 401, 403, 404 ], true ) ) {
			return null;
		}
		$why    = self::text( $res['message'] );
		$code   = $res['code'];
		$reason = is_array( $res['data'] ) ? (string) ( $res['data']['reason'] ?? '' ) : '';
		$now    = null !== $o ? '訂單現在是「' . YSCartEnv::order_status_label( $o ) . '」' . ( (string) ( $o->status ?? '' ) !== $was ? '（原本是「' . YSCartEnv::order_status_label( $o, $was ) . '」）' : '' ) . '。' : '現在讀不到這張訂單，請用 yscart-orders-list 確認。';
		$again  = in_array( $code, self::AGAIN, true ) || 'write_lost' === $reason || ( 'payment_changed' === $reason && 'order_trash_cancel_refused' === $code );
		$next   = '再送一次結果也一樣，不要重試；請把原因告訴使用者。';
		if ( in_array( $code, self::TIMED, true ) && 1 === preg_match( '/\d{1,2}[:：]\d{2}/u', $why ) ) {
			$next = '過了上面寫的時間，重讀訂單，狀態沒有再變才可以再送一次。';
		} elseif ( $again ) {
			$next = '重讀訂單，狀態沒有再變才可以再送一次；還是不行就把原因告訴使用者。';
		}
		return new \WP_Error( 'ys_mcp_yscart_write_refused', "YS CART 沒有{$what}：" . ( '' !== $why ? $why : '（沒有說明）' ) . ( '' !== $code ? "（{$code}）" : '' ) . $now . $next );
	}

	/**
	 * 訂單頁的網址。
	 *
	 * @param object $o 訂單。
	 */
	public static function url( object $o ): string {
		return admin_url( 'admin.php?page=' . YSCartEnv::PAGE_ORDERS . '&action=view&id=' . (int) ( $o->id ?? 0 ) );
	}

	/* ───────────── 各種原因 ───────────── */

	/**
	 * 顧客回報過轉帳、還沒確認收款（3.0.2 起）：只能改成已付款後的狀態，或由店家核對後取消。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 */
	private static function remit( object $o, string $to ): ?\WP_Error {
		if ( 'remit_reported' !== (string) ( $o->status ?? '' ) || in_array( $to, YSCartOrderTools::PAID_STATUSES, true ) ) {
			return null;
		}
		if ( 'cancelled' === $to ) {
			return self::confirm( $o, '顧客回報已經轉帳，還沒有確認收款，現在不能取消。請先到銀行核對：已經入帳的按「確認收款」；沒有入帳的，請店家在訂單頁把狀態改成「已取消」，並勾選「已到銀行核對，這筆轉帳沒有入帳」。' );
		}
		return new \WP_Error( self::REFUSED, '顧客回報已經轉帳，這張訂單只能改成已付款後的狀態，或由店家核對後取消，訂單沒有動。沒有收到這筆轉帳、要請顧客重新付款的，請店家在訂單頁按「回報不符」：' . self::url( $o ) );
	}

	/**
	 * 續約訂單：不能用改狀態的方式標記成已付款，作廢的也不能改回來。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 */
	private static function renewal( object $o, string $to ): ?\WP_Error {
		$class = '\YangSheep\Ecommerce\Services\Subscription\YSSubscriptionRenewalSettlementConsumer';
		if ( ! class_exists( $class ) || ! is_callable( [ $class, 'admin_status_change_blocked' ] ) ) {
			return null;
		}
		$is = (array) $class::admin_status_change_blocked( $o, $to );
		return true === ( $is['blocked'] ?? false ) ? new \WP_Error( self::REFUSED, '訂單沒有動。' . self::text( $is['message'] ?? '' ) . '訂單頁：' . self::url( $o ) ) : null;
	}

	/**
	 * 取消：金流收到過錢、卻沒有入帳到這張訂單的（3.0.6 起），店家要勾選知道取消後得退款。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 */
	private static function unrecorded_money( object $o, string $to ): ?\WP_Error {
		$service = self::ORDER . 'YSOrderCancelService';
		$closure = self::ORDER . 'YSUnfinishedPaymentClosure';
		if ( 'cancelled' !== $to || ! class_exists( $service ) || ! is_callable( [ $service, 'has_open_question' ] ) || ! is_callable( [ $closure, 'kind' ] ) || ! is_callable( [ $closure, 'received_note' ] ) || ! $service::has_open_question( $o ) ) {
			return null;
		}
		$detail = self::detail( $o );
		if ( null === $detail || 'received' !== $closure::kind( $o, $detail ) ) {
			return null;
		}
		$note = $closure::received_note( $o );
		return is_array( $note ) ? self::confirm( $o, self::text( $note['message'] ?? '' ) . '請店家在訂單頁按「取消訂單」，並勾選確認。' ) : null;
	}

	/**
	 * 改成取消、付款失敗、逾時：有一筆付款還沒有結果，或付款紀錄讀不出來。
	 * 等候付款的 PayUni 代碼單取消時走「先查詢再取消」，不在這裡擋；3.0.6 起其他的取消也由 YS CART 先向金流查（cancel_rows()），
	 * 剛送出、還在等回覆的那幾分鐘例外，訊息寫幾點之後再處理。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 */
	private static function pending_payment( object $o, string $to ): ?\WP_Error {
		$dispatch = self::PAYMENT . 'YSPaymentDispatch';
		if ( ! in_array( $to, YSCartOrderTools::CLOSING, true ) || ! in_array( (string) ( $o->status ?? '' ), self::WATCHED, true ) || ! class_exists( $dispatch ) || ! is_callable( [ $dispatch, 'classify_unpaid_terminal_interlock' ] ) ) {
			return null;
		}
		$live = YSCartOrderTools::is_live_code( $o );
		if ( $live && 'cancelled' === $to ) {
			return null;
		}
		$detail  = self::detail( $o );
		$verdict = null === $detail ? $dispatch::UNPAID_TERMINAL_MALFORMED : $dispatch::classify_unpaid_terminal_interlock( $detail, (int) ( $o->id ?? 0 ) );
		if ( $dispatch::UNPAID_TERMINAL_MALFORMED === $verdict ) {
			return new \WP_Error( self::REFUSED, '這張訂單的付款紀錄讀不出來，YS CART 不讓它改成這個狀態，訂單沒有動。請店家到金流後台查有沒有收款，把結果寫在「管理員備註」。訂單頁：' . self::url( $o ) );
		}
		if ( $dispatch::UNPAID_TERMINAL_BLOCKED !== $verdict ) {
			return null;
		}
		$asks = is_callable( [ self::ORDER . 'YSOrderCancelService', 'view' ] );
		if ( 'cancelled' === $to && $asks ) {
			$wait = self::wait_note( $o, $detail );
			return '' === $wait ? null : new \WP_Error( self::PENDING, '現在不能取消，訂單沒有動。' . $wait );
		}
		return new \WP_Error( self::PENDING, '這張訂單有一筆付款還沒有結果，現在不能改成「' . YSCartEnv::order_status_label( $o, $to ) . '」，訂單沒有動：之後如果扣款成功，會變成收了錢、訂單卻已經結束。' . ( $asks || $live ? '要結束這張訂單請改成「已取消」，會先向金流查一次。' : '請店家到金流後台查這筆付款，過一會再看這張訂單的付款狀態。' ) );
	}

	/**
	 * 收過錢的「訂單異常」改回待付款、等候付款（3.0.6 起）：顧客會被要求再付一次，店家要先看過款項、勾選。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 */
	private static function abnormal_reopen( object $o, string $to ): ?\WP_Error {
		$class = self::ORDER . 'YSAbnormalOrderReopen';
		$is    = class_exists( $class ) && is_callable( [ $class, 'warning' ] ) ? $class::warning( $o, $to ) : null;
		return is_array( $is ) ? self::confirm( $o, self::text( $is['message'] ?? '' ) ) : null;
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 「要店家自己在後台勾選」的錯誤。
	 *
	 * @param object $o   訂單。
	 * @param string $why 原因與怎麼做。
	 */
	private static function confirm( object $o, string $why ): \WP_Error {
		return new \WP_Error( self::CONFIRM, $why . '這要店家自己確認，YS MCP 不代勾，訂單沒有動。訂單頁：' . self::url( $o ) );
	}

	/**
	 * 剛送出、金流還沒回覆的付款：YS CART 說幾點之後再處理。不用等的回空字串。
	 *
	 * @param object               $o      訂單。
	 * @param array<string, mixed> $detail 付款紀錄。
	 */
	private static function wait_note( object $o, array $detail ): string {
		$closure = self::ORDER . 'YSUnfinishedPaymentClosure';
		$until   = is_callable( [ $closure, 'unsent_until' ] ) ? (int) $closure::unsent_until( $o, $detail ) : 0;
		$until   = max( $until, is_callable( [ $closure, 'card_wait_until' ] ) ? (int) $closure::card_wait_until( $o, $detail ) : 0 );
		$service = self::ORDER . 'YSOrderCancelService';
		return $until > time() ? self::text( ( (array) $service::view( $o ) )['note'] ?? '' ) : '';
	}

	/**
	 * 付款紀錄；讀不出來回 null。
	 *
	 * @param object $o 訂單。
	 * @return array<string, mixed>|null
	 */
	private static function detail( object $o ): ?array {
		$policy = self::PAYMENT . 'YSPaymentSettlementPolicy';
		if ( ! class_exists( $policy ) || ! is_callable( [ $policy, 'decode_detail' ] ) ) {
			return [];
		}
		$detail = $policy::decode_detail( $o->payment_detail ?? null );
		return is_array( $detail ) ? $detail : null;
	}

	/**
	 * YS CART 給的一句話：拿掉 HTML 與頭尾空白。
	 *
	 * @param mixed $v 值。
	 */
	private static function text( $v ): string {
		$text = trim( wp_strip_all_tags( is_scalar( $v ) ? (string) $v : '' ) );
		return (string) preg_replace( [ '/([。；：！？，、])\s*\R\s*/u', '/\s*\R\s*/u' ], [ '$1', '；' ], $text ); // 分行寫的接成一段。
	}
}
