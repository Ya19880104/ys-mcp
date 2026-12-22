<?php
/**
 * yscart 訂單寫入工具（v0.2 W2）：改狀態、內部備註、追蹤號、帳單與收件資料、建物流單、垃圾桶、永久刪除、補開發票、重查發票
 *
 * 訂單詳情頁的動作走詳情頁上的各張表單（src/Admin/YSOrderAdmin.php：狀態 :4992、備註 :5637、手動出貨 :5677、地址 :5763），
 * 和店家在後台按的是同一個 handler：nonce、權限、expected_status 防撞、YSOrder::transition_status 的狀態機與 outbox 副作用
 * （寄信、庫存、購物金、優惠券、數位內容、發票、自動出貨、add-on）全部照常。
 * 物流單、垃圾桶、刪除、發票走 YS CART 後台 REST（rest_do_request，權限回呼照常）。
 *
 * 不做（動錢）：退款、取消已付款訂單、續訂單手動入帳、作廢發票。改成「已退款」狀態也不提供（狀態不等於退錢，容易誤會）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\MCP\Security\YSHtmlGuard;

defined( 'ABSPATH' ) || exit;

final class YSCartOrderTools {

	/** MCP 可以改成的狀態（後台 manual_status_targets 扣掉 refunded、abnormal、trash）。 */
	public const TARGETS = [ 'pending', 'offline_payment', 'processing', 'awaiting_ship', 'shipped', 'completed', 'cancelled', 'timeout', 'failed' ];

	/** 付款後狀態（YS CART 3.0.x YSOrderStatusSets::PAID_VALUES，src/Services/Order/YSOrderStatusSets.php:35；2.x 沒有這個類別，照抄）。 */
	public const PAID_STATUSES = [ 'paid', 'processing', 'completed', 'awaiting_ship', 'shipping', 'shipped' ];

	/** 尚未付款的狀態（YSOrderStatusEventEnvelope::NON_PAID_STATUSES，:54）：從這些進到付款後狀態＝付款世代。 */
	public const NON_PAID_STATUSES = [ 'pending', 'offline_payment', 'remit_reported', 'failed', 'timeout' ];

	/** 沒有付款紀錄的訂單改成這些狀態，要帶 confirm_unpaid=true（再加管理員核准）。 */
	public const UNPAID_GUARDED = [ 'processing', 'awaiting_ship', 'shipped', 'completed' ];

	/** 狀態 → 會寄的信（YS CART 信件範本 key）。 */
	private const EMAILS = [
		'pending'         => [ 'order_pending' => '顧客：訂單成立（待付款）', 'admin_new_order' => '管理員：新訂單通知' ],
		'offline_payment' => [ 'order_offline_payment' => '顧客：等待線下付款' ],
		'processing'      => [ 'order_paid' => '顧客：付款完成', 'admin_new_order' => '管理員：新訂單通知' ],
		'shipped'         => [ 'order_shipped' => '顧客：已出貨' ],
		'completed'       => [ 'order_completed' => '顧客：訂單完成' ],
		'cancelled'       => [ 'order_cancelled' => '顧客：訂單取消' ],
	];

	/* ───────────── 權限 ───────────── */

	/**
	 * 改某張訂單。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit( $input = null ) {
		$id = is_array( $input ) && isset( $input['order_id'] ) && is_numeric( $input['order_id'] ) ? (int) $input['order_id'] : 0;
		return YSCartEnv::can_order( $id, '修改這張訂單' );
	}

	/**
	 * 發票重查（只要發票頁權限）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_invoice( $input = null ) {
		unset( $input );
		return YSCartEnv::can( YSCartEnv::PAGE_INVOICES, '重查電子發票' );
	}

	/* ───────────── 改狀態（永遠核准） ───────────── */

	/**
	 * 改狀態的驗證（只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_status( $input = null ) {
		$plan = self::plan_status( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 改狀態的預覽：會寄哪些信、YS CART 與 add-on 會做哪些事。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_status( $input = null ) {
		$plan = self::plan_status( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$o      = $plan['order'];
		$to     = $plan['to'];
		$emails = self::emails_for( $to );
		$acts   = self::actions_for( $to, $o );
		$rows   = [
			[ 'label' => '訂單', 'value' => (string) ( $o->order_number ?? '' ) . '（#' . (int) $o->id . '，總額 ' . YSCartEnv::money( $o->total ?? 0 ) . '）' ],
			[ 'label' => '狀態', 'value' => YSCartEnv::status_label( (string) $o->status ) . ' → ' . YSCartEnv::status_label( $to ), 'tone' => 'warning' ],
		];
		$unpaid = self::unpaid_row( $o, $to );
		if ( null !== $unpaid ) {
			array_unshift( $rows, $unpaid );
		}
		foreach ( $emails as $e ) {
			$rows[] = [
				'label' => '寄信',
				'value' => $e['label'] . ( $e['enabled'] ? '' : '（範本已停用，不會寄）' ),
				'tone'  => $e['enabled'] ? 'warning' : 'normal',
			];
		}
		if ( [] === $emails ) {
			$rows[] = [ 'label' => '寄信', 'value' => '這個狀態不寄信' ];
		}
		foreach ( $acts as $a ) {
			$rows[] = [
				'label' => '會執行',
				'value' => $a,
				'tone'  => 'warning',
			];
		}
		$send = array_filter( $emails, static fn( $e ) => $e['enabled'] );
		if ( 'cancelled' === $to && self::is_live_code( $o ) ) {
			$rows[] = [
				'label' => '取消方式',
				'value' => '等候付款的 PayUni ATM／超商代碼單：用 YS CART 的「取消訂單（先向 PayUni 查詢）」。查到已付款就不取消。原本的繳費代碼仍可能有效；取消後若顧客付款，訂單不會自動恢復、也不會自動退款，要店家核對後退款。核准即代表確認這一點。',
				'tone'  => 'warning',
			];
		}
		return [
			'summary'  => ( null !== $unpaid ? '【沒有付款紀錄】' : '' ) . '訂單 ' . (string) ( $o->order_number ?? '' ) . '：' . YSCartEnv::status_label( (string) $o->status ) . ' → ' . YSCartEnv::status_label( $to ) . ( [] !== $send ? '（會寄 ' . count( $send ) . ' 封信）' : '' ),
			'rows'     => $rows,
			'warnings' => array_values( array_filter( [ 'cancelled' === $to && ! empty( $o->paid_at ) ? self::paid_cancel_warning() : '', '信件與 add-on 動作在狀態改變後由 YS CART 自動執行，改了就收不回。' ] ) ),
		];
	}

	/**
	 * 已付款訂單改取消的提醒（純函式）。YS CART 3.0.2 起已付款訂單要從訂單頁的「取消訂單…」選「退款並取消」或「只取消，不退款」，
	 * 兩種都決定款項怎麼處理（只取消會保留券、活動名額、購物金折抵，也不作廢發票），YS MCP 不代為操作。
	 */
	public static function paid_cancel_warning(): string {
		return '這張訂單已付款：狀態表單不能直接改成取消，YS CART 會擋下來。YS CART 3.0.2 起要到後台訂單頁按「取消訂單…」，選「退款並取消」或「只取消，不退款」（只取消會保留券、活動使用次數與購物金折抵，也不會自動作廢發票）；這兩種都決定款項怎麼處理，YS MCP 不代為操作，請店家在後台處理。';
	}

	/**
	 * 幣別相關的提醒（純函式；YS CART 3.0.2）：
	 * - shipment：非新台幣的貨到付款訂單，YS CART 不會把代收物流單送交物流商（會被擋，原因記在訂單紀錄）。
	 * - invoice：外幣訂單 YS CART 不會新開台灣電子發票。
	 *
	 * @param object $o    訂單（currency、payment_method）。
	 * @param string $what shipment｜invoice。
	 * @return string[]
	 */
	public static function currency_warnings( object $o, string $what ): array {
		$currency = strtoupper( trim( (string) ( $o->currency ?? '' ) ) );
		if ( '' === $currency || 'TWD' === $currency ) {
			return [];
		}
		if ( 'shipment' === $what && 'ys_ec_cod' === (string) ( $o->payment_method ?? '' ) ) {
			return [ "這是 {$currency} 的貨到付款訂單：YS CART 3.0.2 起非新台幣的代收物流單不會送交物流商，這次會被擋下來（原因記在訂單紀錄）。也不能改成不代收貨款的物流單；請聯絡顧客取消後改用預付方式重新下單。" ];
		}
		if ( 'invoice' === $what ) {
			return [ "這是 {$currency} 的外幣訂單：YS CART 不會為外幣訂單新開台灣電子發票。如需開立，請店家換算成新台幣後到電子發票平台手動開立。" ];
		}
		return [];
	}

	/**
	 * 改狀態：詳情頁的狀態表單（change_status_order_id＋new_status＋expected_status）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_status( $input = null ) {
		$plan = self::plan_status( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		// 1.4.7：這次寫入當場動到庫存的話，商品頁與列表上的「已售完」跟著變（取消補回的庫存多半由 YS CART 的排程稍後補，不在這裡）。
		return YSCartPageCache::with_order_stock( (int) $plan['order']->id, static fn() => self::change_status( $plan ) );
	}

	/**
	 * update_status() 的本體。
	 *
	 * @param array<string, mixed> $plan 計畫（plan_status()）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function change_status( array $plan ) {
		$id = (int) $plan['order']->id;
		$to = $plan['to'];
		if ( 'cancelled' === $to && self::is_live_code( $plan['order'] ) ) {
			return self::cancel_live_code( $plan['order'] );
		}
		$res = self::detail_form(
			$id,
			'change_status_order_id',
			static function ( YSCartForm $form ) use ( $plan, $to ) {
				if ( (string) $form->value( 'expected_status' ) !== (string) $plan['order']->status ) {
					return new \WP_Error( 'ys_mcp_yscart_content_changed', '訂單狀態剛被改過，沒有送出；請重讀。' );
				}
				return $form->set( 'new_status', $to );
			},
			null
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$after = self::fresh( $id );
		if ( ! $after ) {
			return YSCartFormOps::unread_error( '改訂單 #' . $id . ' 的狀態', $res['notices'], '讀不到這張訂單。', '請先用 yscart-order-get（order_id=' . $id . '）看現在的狀態：已經是要的就不用再送；還是原來的再送一次。' );
		}
		$now      = (string) ( $after->status ?? '' );
		$warnings = [];
		if ( $now !== $to ) {
			$detail = '訂單現在是「' . YSCartEnv::status_label( $now ) . '」。';
			if ( $now === (string) $plan['order']->status || ! YSCartAdmin::has_tone( $res['notices'], 'success' ) ) {
				return YSCartFormOps::refused( $res['notices'], '改訂單狀態', '訂單沒有變成「' . YSCartEnv::status_label( $to ) . '」。', $detail );
			}
			// 1.4.8：YS CART 說改好了，但接著又變成別的狀態（例：開了「純數位訂單付款後自動完成」）：不是被拒，照現在的狀態回。
			$warnings[] = 'YS CART 回報狀態已更新成「' . YSCartEnv::status_label( $to ) . '」，讀回時' . $detail . '可能是 YS CART 接著自動改的，或有人同時改了。';
		}
		if ( YSCartAdmin::has_tone( $res['notices'], 'danger' ) ) {
			// 1.4.8：狀態改好了，另有店家要處理的事（例：訂單已取消，但物流單已進入配送、沒有跟著取消）。
			$warnings[] = YSCartFormOps::landed_note( $res['notices'], false, '訂單現在是「' . YSCartEnv::status_label( $now ) . '」（已經讀回確認）；請把這則訊息告訴使用者，照它說的處理。' );
		}
		YSCartFormOps::log( "YS MCP 改訂單 #{$id} 狀態", [ 'order_id' => $id, 'from' => (string) $plan['order']->status, 'to' => $to ] );
		$out = [
			'order_id'     => $id,
			'order_number' => (string) ( $after->order_number ?? '' ),
			'from'         => (string) $plan['order']->status,
			'status'       => $now,
			'status_label' => YSCartEnv::status_label( $now ),
			'notices'      => $res['notices'],
		];
		if ( [] !== $warnings ) {
			$out['warnings'] = $warnings;
		}
		return $out;
	}

	/**
	 * 等候付款的 PayUni ATM／超商代碼單：YS CART 後台不准用狀態表單取消，要按「取消訂單（先向 PayUni 查詢）」。
	 * 判斷用 YS CART 自己決定要不要顯示那個按鈕的條件（只讀）。
	 *
	 * @param object $o 訂單。
	 */
	public static function is_live_code( object $o ): bool {
		if ( ! in_array( (string) ( $o->status ?? '' ), [ 'pending', 'offline_payment' ], true ) || ! in_array( (string) ( $o->payment_method ?? '' ), [ 'ys_ec_payuni_atm', 'ys_ec_payuni_cvs' ], true ) ) {
			return false;
		}
		$policy = '\YangSheep\Ecommerce\Services\Payment\YSPaymentSettlementPolicy';
		if ( ! class_exists( $policy ) || ! method_exists( $policy, 'live_code_cancel_eligibility' ) ) {
			return false;
		}
		try {
			return true === ( $policy::live_code_cancel_eligibility( $o )['eligible'] ?? false );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * 代碼單取消：跟後台按鈕同一組 REST（先 cancel-unpaid-check 向 PayUni 查詢、拿到查詢憑證，再 cancel-unpaid 確認）。
	 * 查到已付款或查不到，YS CART 自己拒絕，訂單不動。不向金流撤銷交易、不退款；核准單預覽已列出「原代碼仍可能有效」的提醒，核准即確認。
	 *
	 * @param object $o 訂單。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function cancel_live_code( object $o ) {
		$id    = (int) $o->id;
		$check = YSCartRest::call( 'POST', "/admin/orders/{$id}/cancel-unpaid-check" );
		if ( ! $check['ok'] ) {
			return YSCartRest::error( $check, '取消前向 PayUni 查詢付款狀態' );
		}
		$data     = is_array( $check['data'] ) ? $check['data'] : [];
		$check_id = is_string( $data['check_id'] ?? null ) ? $data['check_id'] : '';
		if ( '' === $check_id ) {
			return new \WP_Error( 'ys_mcp_yscart_write_refused', 'YS CART 查詢後沒有給確認憑證，訂單沒有取消。' );
		}
		$res = YSCartRest::call(
			'POST',
			"/admin/orders/{$id}/cancel-unpaid",
			[
				'check_id'     => $check_id,
				'acknowledged' => true,
			]
		);
		if ( ! $res['ok'] ) {
			return YSCartRest::error( $res, '取消訂單' );
		}
		$after = self::fresh( $id );
		if ( 'cancelled' !== (string) ( $after->status ?? '' ) ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', 'YS CART 回報已取消，但讀回訂單狀態是 ' . YSCartEnv::status_label( (string) ( $after->status ?? '' ) ) . '。請先用 yscart-order-get 重讀：已取消就不用再送；還是待付款再送一次；變成其他狀態就不要再送，把狀態告訴使用者。' );
		}
		YSCartFormOps::log( "YS MCP 取消代碼訂單 #{$id}（先向 PayUni 查詢）", [ 'order_id' => $id, 'from' => (string) $o->status, 'kind' => (string) ( $data['kind'] ?? '' ) ] );
		$lines = array_values( array_filter( (array) ( $data['lines'] ?? [] ), 'is_string' ) );
		return [
			'order_id'     => $id,
			'order_number' => (string) ( $after->order_number ?? '' ),
			'from'         => (string) $o->status,
			'status'       => 'cancelled',
			'status_label' => YSCartEnv::status_label( 'cancelled' ),
			'via'          => 'YS CART「取消訂單（先向 PayUni 查詢）」',
			'payuni_check' => (string) ( $data['kind'] ?? '' ),
			'notes'        => $lines,
		];
	}

	/* ───────────── 備註、追蹤號、顧客資料 ───────────── */

	/**
	 * 內部備註（顧客看不到）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function add_note( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$id    = (int) ( $input['order_id'] ?? 0 );
		$note  = trim( (string) ( $input['note'] ?? '' ) );
		$o     = self::fresh( $id );
		if ( ! $o ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這張訂單。' );
		}
		$checked = self::note_check( $note );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		// YS CART 3.0.1 的後台寫 admin_notes，資料表欄位是 admin_note（後台顯示「已新增」但沒有存進去）；兩個都讀，照實回報。
		$read   = static fn( $row ): string => (string) ( $row->admin_notes ?? $row->admin_note ?? '' );
		$before = $read( $o );
		$res    = self::detail_form( $id, 'admin_note_order_id', static fn( YSCartForm $f ) => $f->set( 'admin_note', $note ), null );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$now = self::fresh( $id );
		if ( ! $now ) {
			return YSCartFormOps::unread_error( '在訂單 #' . $id . ' 加備註', $res['notices'], '讀不到這張訂單。', '請先用 yscart-order-get（order_id=' . $id . '）看內部備註有沒有這一則：有就不要再送，沒有再送一次。' );
		}
		// YS CART 存之前會整理（sanitize_textarea_field()：拿掉 HTML 標籤與 %xx 編碼），照整理後的比（1.4.8），免得已經存好卻說沒有、重送多一則。
		$plain = static fn( string $s ): string => str_replace( "\r\n", "\n", $s );
		$after = $read( $now );
		if ( $after === $before || false === strpos( $plain( $after ), mb_substr( $plain( sanitize_textarea_field( $note ) ), 0, 50 ) ) ) {
			return YSCartFormOps::refused( $res['notices'], '加備註', '備註已經送出，但讀回訂單沒有這則備註（這個網站的 YS CART 後台備註可能沒有存進資料庫）；備註沒有加上。' );
		}
		YSCartFormOps::log( "YS MCP 訂單 #{$id} 加內部備註", [ 'order_id' => $id, 'length' => mb_strlen( $note ) ] );
		return [
			'order_id' => $id,
			'added'    => true,
			'note'     => '內部備註，顧客看不到。',
		];
	}

	/**
	 * 追蹤號與物流商（手動出貨紀錄；不推進貨態、不改訂單狀態）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_tracking( $input = null ) {
		$input    = is_array( $input ) ? $input : [];
		$id       = (int) ( $input['order_id'] ?? 0 );
		$tracking = trim( (string) ( $input['tracking_number'] ?? '' ) );
		$carrier  = trim( (string) ( $input['carrier'] ?? '' ) );
		$o        = self::fresh( $id );
		if ( ! $o ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這張訂單。' );
		}
		$checked = self::tracking_check( $o, $tracking, $carrier );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$before = (string) ( $o->tracking_number ?? '' );
		$res    = self::detail_form(
			$id,
			'manual_shipping_order_id',
			static function ( YSCartForm $f ) use ( $tracking, $carrier ) {
				$ok = $f->set( 'manual_tracking', $tracking );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
				if ( $f->has( 'manual_carrier' ) ) {
					$ok = $f->set( 'manual_carrier', $carrier );
					if ( is_wp_error( $ok ) ) {
						return $ok;
					}
				}
				// 貨態保持空白（不推進物流狀態；要出貨用 yscart-order-status-update）。
				if ( $f->has( 'manual_pipeline_state' ) ) {
					$f->remove( 'manual_pipeline_state' );
				}
				return true;
			},
			null
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$now = self::fresh( $id );
		if ( ! $now ) {
			return YSCartFormOps::unread_error( '設定訂單 #' . $id . ' 的追蹤號', $res['notices'], '讀不到這張訂單。', '請先用 yscart-order-get（order_id=' . $id . '）看追蹤號：已經是要的就不用再送；還是原來的再送一次。' );
		}
		$after = (string) ( $now->tracking_number ?? '' );
		$want  = sanitize_text_field( $tracking ); // YS CART 存之前也這樣整理。
		if ( $after !== $want || ( $before === $want && YSCartAdmin::has_tone( $res['notices'], 'danger' ) ) ) {
			// 追蹤號本來就一樣（只改物流商）時讀回看不出差別，頁面上有紅字就是沒有存（1.4.8）。
			return YSCartFormOps::refused( $res['notices'], '設定追蹤號', 'YS CART 沒有存這個追蹤號。', '訂單現在的追蹤號：' . ( '' !== $after ? $after : '（空）' ) . '。' );
		}
		YSCartFormOps::log( "YS MCP 訂單 #{$id} 設定追蹤號", [ 'order_id' => $id, 'carrier' => $carrier ] );
		return [
			'order_id'        => $id,
			'tracking_number' => $after,
			'before'          => $before,
			'carrier'         => $carrier,
		];
	}

	/**
	 * 帳單與收件資料（詳情頁的地址表單；收件資料由 YS CART 的 revise_recipient_from_admin 檢查）。
	 * YS CART 的帳單一律會存，收件資料可能不准改（例如已經建了物流單），原因只印一行灰字：1.4.8 起讀回訂單比對，
	 * 要改的欄位都還是原來的值就回錯誤，只有一部分沒改到的寫在 warnings，兩種都附上 YS CART 說的原因。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_customer( $input = null ) {
		$plan = self::plan_customer( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$id      = (int) $plan['order']->id;
		$changes = $plan['changes'];
		$res     = self::detail_form( $id, 'update_address_order_id', static fn( YSCartForm $f ) => YSCartFormOps::apply( $f, $changes ), [ 'update_address', '' ] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$what = '修改訂單 #' . $id . ' 的帳單或收件資料';
		$o    = self::fresh( $id );
		if ( ! $o ) {
			return YSCartFormOps::unread_error( $what, $res['notices'], '讀不到這張訂單。', '請先用 yscart-order-get（order_id=' . $id . '）讀一次，比對這次要改的欄位：已經是要的就不用再送；不是的話再送一次。' );
		}
		$is   = YSCartFormOps::compare( get_object_vars( $o ), $changes, get_object_vars( $plan['order'] ) );
		$fail = YSCartFormOps::failure( $res['notices'], $what );
		if ( [] === $is['changed'] && [] !== $is['kept'] ) {
			return YSCartFormOps::refused( $res['notices'], $what, '要改的欄位都沒有改到。', '讀回還是原來的值：' . implode( '、', $is['kept'] ) . '。' );
		}
		if ( [] === $is['changed'] && null !== $fail ) {
			return $fail; // 送出的值本來就是現在的值，或訂單資料裡讀不到這些欄位：讀回證明不了，頁面上的紅字就是這次的結果。
		}
		$warnings = [];
		if ( [] !== $is['kept'] ) {
			$warnings[] = YSCartFormOps::kept_note( $is['kept'], $res['notices'] );
		} elseif ( null !== $fail ) {
			$warnings[] = YSCartFormOps::landed_note( $res['notices'], YSCartFormOps::redirected( $res ), [] === $is['other'] && [] === $is['unread'] ? '' : '不是每個欄位都確認存好了，見下一句。' );
		}
		if ( [] !== $is['other'] ) {
			$warnings[] = '這些欄位有改到，但讀回的值和送出的不同（' . ( null === $fail ? 'YS CART 可能整理過，' : '' ) . '現在的值用 yscart-order-get 看，聯絡資料要帶 include_pii=true）：' . implode( '、', $is['other'] ) . '。';
		}
		if ( [] !== $is['unread'] ) {
			$warnings[] = '這些欄位在訂單資料裡讀不到，沒辦法確認有沒有存：' . implode( '、', $is['unread'] ) . '。';
		}
		$differs = array_values( array_intersect( array_map( 'strval', array_keys( $changes ) ), array_merge( $is['kept'], $is['other'] ) ) );
		if ( [] !== $is['changed'] ) {
			YSCartFormOps::log( "YS MCP 訂單 #{$id} 修改帳單或收件資料", [ 'order_id' => $id, 'fields' => $is['changed'] ] );
		}
		$out = [
			'order_id' => $id,
			'changed'  => $is['changed'],
			'verified' => [] === $differs && [] === $is['unread'],
			'differs'  => $differs,
			'notices'  => $res['notices'],
		];
		if ( [] === $is['changed'] && [] === $is['unread'] ) {
			$out['note'] = '送出的值跟訂單現在的一樣，資料沒有變。';
		}
		if ( [] !== $warnings ) {
			$out['warnings'] = $warnings;
		}
		return $out;
	}

	/* ───────────── REST：物流單、垃圾桶、刪除、發票（永遠核准） ───────────── */

	/**
	 * 這幾個 REST 動作的驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_order_exists( $input = null ) {
		$o = self::fresh( (int) ( ( is_array( $input ) ? $input : [] )['order_id'] ?? 0 ) );
		return $o ? true : new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這張訂單。' );
	}

	/**
	 * 共用預覽。
	 *
	 * @param mixed  $input 輸入。
	 * @param string $what  動作。
	 * @param string $warn  提醒。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function simple_preview( $input, string $what, string $warn, string $currency_check = '' ) {
		$ok = self::validate_order_exists( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$o        = self::fresh( (int) $input['order_id'] );
		$currency = trim( (string) ( $o->currency ?? '' ) );
		return [
			'summary'  => $what . '：訂單 ' . (string) ( $o->order_number ?? '' ),
			'rows'     => [
				[ 'label' => '訂單', 'value' => (string) ( $o->order_number ?? '' ) . '（#' . (int) $o->id . '，' . YSCartEnv::status_label( (string) $o->status ) . '，總額 ' . ( '' !== $currency ? $currency . ' ' : '' ) . YSCartEnv::money( $o->total ?? 0 ) . '）' ],
				[ 'label' => '付款方式', 'value' => YSCartEnv::payment_name( (string) ( $o->payment_method ?? '' ) ) ],
				[ 'label' => '運送方式', 'value' => YSCartEnv::shipping_name( (string) ( $o->shipping_method_id ?? '' ) ) ],
				[ 'label' => '動作', 'value' => $what, 'tone' => 'warning' ],
			],
			'warnings' => array_merge( '' !== $currency_check ? self::currency_warnings( $o, $currency_check ) : [], [ $warn ] ),
		];
	}

	/** @param mixed $input 輸入。 */
	public static function preview_shipment( $input = null ) {
		return self::simple_preview( $input, '建立物流單（向物流商取號）', '會呼叫物流商 API 建立真實的託運單；建立後要取消得到物流商後台處理。', 'shipment' );
	}

	/** @param mixed $input 輸入。 */
	public static function preview_trash( $input = null ) {
		return self::simple_preview( $input, '把訂單移到垃圾桶', '垃圾桶裡的訂單不會出現在列表與報表；可以在後台還原。' );
	}

	/** @param mixed $input 輸入。 */
	public static function preview_delete( $input = null ) {
		return self::simple_preview( $input, '永久刪除訂單', '永久刪除不能復原；YS CART 只准刪垃圾桶裡的訂單。' );
	}

	/** @param mixed $input 輸入。 */
	public static function preview_invoice_issue( $input = null ) {
		return self::simple_preview( $input, '開立電子發票', '會呼叫電子發票服務開立真實的發票；開立後要作廢得在後台處理。', 'invoice' );
	}

	/**
	 * 建立物流單。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_shipment( $input = null ) {
		return self::rest_action( $input, 'POST', '/admin/orders/%d/shipment', [], '建立物流單' );
	}

	/**
	 * 移到垃圾桶。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function trash( $input = null ) {
		// 沒付款的訂單丟垃圾桶，YS CART 會先取消、補回庫存。
		$res = YSCartPageCache::with_order_stock( (int) ( ( is_array( $input ) ? $input : [] )['order_id'] ?? 0 ), static fn() => self::rest_action( $input, 'POST', '/admin/orders/%d/trash', [], '把訂單移到垃圾桶' ) );
		if ( ! is_wp_error( $res ) ) {
			$res['status'] = (string) ( self::fresh( (int) $input['order_id'] )->status ?? '' );
		}
		return $res;
	}

	/**
	 * 永久刪除（只能刪垃圾桶裡的）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$res = self::rest_action( $input, 'DELETE', '/admin/orders/%d', [], '永久刪除訂單' );
		if ( ! is_wp_error( $res ) ) {
			YSOrder::forget( (int) $input['order_id'] );
			$res['deleted'] = null === YSOrder::find( (int) $input['order_id'] );
		}
		return $res;
	}

	/**
	 * 補開發票。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function issue_invoice( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$params = [];
		if ( ! empty( $input['provider_id'] ) ) {
			$params['provider_id'] = sanitize_key( (string) $input['provider_id'] );
		}
		return self::rest_action( $input, 'POST', '/admin/orders/%d/invoice/issue', $params, '開立發票' );
	}

	/**
	 * 重查發票狀態（向發票服務查詢並更新本地狀態）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function refresh_invoice( $input = null ) {
		$id = (int) ( ( is_array( $input ) ? $input : [] )['invoice_id'] ?? 0 );
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '要給 invoice_id（yscart-invoices-list 的 id）。' );
		}
		$res = YSCartRest::call( 'POST', '/admin/invoices/' . $id . '/refresh' );
		if ( ! $res['ok'] ) {
			return YSCartRest::error( $res, '重查發票' );
		}
		return [
			'invoice_id' => $id,
			'result'     => self::safe_data( $res['data'] ),
			'message'    => $res['message'],
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 改狀態計畫（只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{order: object, to: string}|\WP_Error
	 */
	private static function plan_status( array $input ) {
		$o = self::fresh( (int) ( $input['order_id'] ?? 0 ) );
		if ( ! $o ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這張訂單。' );
		}
		$to = (string) ( $input['status'] ?? '' );
		if ( ! in_array( $to, self::TARGETS, true ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'status 只能是：' . implode( '、', self::TARGETS ) . '（退款與「已退款」狀態不提供）。' );
		}
		if ( (string) ( $input['expected_status'] ?? '' ) !== (string) $o->status ) {
			return new \WP_Error( 'ys_mcp_yscart_content_changed', '訂單現在的狀態是 ' . (string) $o->status . '，和 expected_status 不同。請重讀。' );
		}
		if ( 'trash' === (string) $o->status ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '垃圾桶裡的訂單不能改狀態。' );
		}
		if ( $to === (string) $o->status ) {
			return new \WP_Error( 'ys_mcp_invalid_input', '訂單已經是這個狀態。' );
		}
		// 沒有付款紀錄就改成付款後狀態：要明確帶 confirm_unpaid=true，否則在開核准單前就拒絕。
		$unpaid = self::unpaid_guard( $o, $to, $input );
		if ( true !== $unpaid ) {
			return $unpaid;
		}
		return [
			'order' => $o,
			'to'    => $to,
		];
	}

	/* ───────────── 沒有付款紀錄的訂單（純函式，方便測試） ───────────── */

	/**
	 * 這張訂單有沒有付款紀錄：paid_at 有值，或已經是付款後狀態（YS CART 的已付判斷）。
	 *
	 * @param object $o 訂單。
	 */
	public static function has_payment_record( object $o ): bool {
		$paid_at = trim( (string) ( $o->paid_at ?? '' ) );
		if ( '' !== $paid_at && 0 !== strpos( $paid_at, '0000-00-00' ) ) {
			return true;
		}
		return in_array( (string) ( $o->status ?? '' ), self::PAID_STATUSES, true );
	}

	/**
	 * 沒有付款紀錄的訂單改成處理中／待出貨／已出貨／已完成：要 confirm_unpaid=true（布林）才放行。
	 *
	 * @param object               $o     訂單。
	 * @param string               $to    目標狀態。
	 * @param array<string, mixed> $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function unpaid_guard( object $o, string $to, array $input ) {
		if ( ! in_array( $to, self::UNPAID_GUARDED, true ) || self::has_payment_record( $o ) ) {
			return true;
		}
		if ( true === ( $input['confirm_unpaid'] ?? null ) ) {
			return true;
		}
		return new \WP_Error(
			'ys_mcp_yscart_unpaid_confirm',
			'這張訂單沒有付款紀錄（沒有付款時間，狀態是「' . YSCartEnv::status_label( (string) ( $o->status ?? '' ) ) . '」）。改成「' . YSCartEnv::status_label( $to ) . '」會當成已付款處理，觸發：'
			. implode( '、', self::unpaid_effects( $o, $to ) ) . '。'
			. '請先跟使用者確認真的收到款項；確定要改，再帶 confirm_unpaid: true 呼叫（之後仍要網站管理員核准）。沒收到款就不要改。'
		);
	}

	/**
	 * 核准單預覽的 danger 列（有付款紀錄或不是付款後狀態回 null）。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 * @return array{label: string, value: string, tone: string}|null
	 */
	public static function unpaid_row( object $o, string $to ): ?array {
		if ( ! in_array( $to, self::UNPAID_GUARDED, true ) || self::has_payment_record( $o ) ) {
			return null;
		}
		return [
			'label' => '沒有付款紀錄',
			'value' => '這張訂單沒有付款紀錄；改成此狀態會觸發' . implode( '、', self::unpaid_effects( $o, $to ) ) . '。請確認真的收到款項再核准。',
			'tone'  => 'danger',
		];
	}

	/**
	 * 沒有付款紀錄的訂單改成某狀態會觸發的事（讀這個網站的設定與啟用中的 add-on）。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 * @return string[]
	 */
	public static function unpaid_effects( object $o, string $to ): array {
		$inv = get_option( 'ys_ec_invoice_settings', [] );
		return self::unpaid_effects_for(
			(string) ( $o->status ?? '' ),
			$to,
			[
				'affiliate'  => defined( 'YS_AFF_VERSION' ),
				'content'    => defined( 'YS_CA_VERSION' ),
				'invoice'    => is_array( $inv ) ? $inv : [],
				'auto_label' => '1' === (string) self::setting( 'shipping_auto_create_label' ),
			]
		);
	}

	/**
	 * 副作用清單（純函式）。依 YS CART 3.0.x 原始碼：
	 * - 付款世代（從尚未付款狀態進到付款後狀態）的核心消費者 YSOrderStatusEventPhasePlan::paid_core_plan（:78）：
	 *   購物金折抵確認、優惠券、購物金回饋、訂閱、會員等級、推薦、數位內容；分潤 add-on 的 commission-paid（:104）。
	 * - YSOrder 寫入付款時間：改成處理中／已完成，或第一次進入付款後狀態。
	 * - 自動開發票 YSInvoiceManager::status_transition_should_issue（:1326）：mode=auto；觸發 processing＝改成處理中；
	 *   觸發 paid（預設）＝第一次進入付款後狀態或改成已完成。
	 * - 自動建物流單：只在改成處理中、商店設定 shipping_auto_create_label=1（YSShippingAdmin.php:1359）。
	 *
	 * @param string               $from 目前狀態。
	 * @param string               $to   目標狀態。
	 * @param array<string, mixed> $env  affiliate、content（bool）、invoice（發票設定陣列）、auto_label（bool）。
	 * @return string[]
	 */
	public static function unpaid_effects_for( string $from, string $to, array $env ): array {
		$out      = [];
		$paid_gen = in_array( $from, self::NON_PAID_STATUSES, true ) && in_array( $to, self::PAID_STATUSES, true );
		$enters   = ! in_array( $from, self::PAID_STATUSES, true ) && in_array( $to, self::PAID_STATUSES, true );
		if ( $enters || in_array( $to, [ 'processing', 'completed' ], true ) ) {
			$out[] = '寫入付款時間（之後一律當成已付款訂單）';
		}
		if ( $paid_gen ) {
			$out[] = '購物金折抵確認';
			$out[] = '優惠券使用計入';
			$out[] = '購物金回饋';
			$out[] = '訂閱付款處理（訂閱訂單會開始或延長訂閱）';
			$out[] = '會員等級累計';
			$out[] = '推薦獎勵';
			$out[] = '數位內容權限';
			if ( ! empty( $env['affiliate'] ) ) {
				$out[] = '分潤佣金（affiliate 建立這張訂單的佣金）';
			}
			if ( ! empty( $env['content'] ) ) {
				$out[] = '內容權限 add-on 開通購買的內容';
			}
		}
		$inv     = is_array( $env['invoice'] ?? null ) ? $env['invoice'] : [];
		$trigger = (string) ( $inv['auto_issue_trigger'] ?? 'paid' );
		if ( 'auto' === (string) ( $inv['mode'] ?? '' ) ) {
			$issue = 'processing' === $trigger
				? 'processing' === $to && 'processing' !== $from
				: $enters || ( 'completed' === $to && 'completed' !== $from );
			if ( $issue ) {
				$out[] = '自動開立電子發票（發票設定 auto_issue_trigger=' . $trigger . '，會向發票服務開立真實發票）';
			}
		}
		if ( 'processing' === $to && ! empty( $env['auto_label'] ) ) {
			$out[] = '自動建立物流單（商店設定「自動出貨」已開啟，會呼叫物流商 API）';
		}
		return [] !== $out ? $out : [ '訂單被當成已付款（依目前設定沒有其他自動動作）' ];
	}

	/* ───────────── 帳單與收件資料：已付款或已出貨、或改聯絡資料一律核准（純函式，方便測試） ───────────── */

	/** 改了就要核准的聯絡欄位（收件人、帳單姓名、email、電話；fix3：未付款訂單也一樣）。 */
	public const CONTACT_FIELD_PATTERN = '/^(billing|shipping)_[a-z_]*(name|email|phone|mobile|tel)$/';

	/**
	 * order-customer-update 這一次是不是一定要核准（approval_when 回呼）：已付款或已出貨的訂單、或改收件人／email／電話一律要。
	 * 讀不到訂單也回 true（保守；驗證會再擋）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function customer_approval_when( $input = null ): bool {
		$id     = is_array( $input ) && isset( $input['order_id'] ) && is_numeric( $input['order_id'] ) ? (int) $input['order_id'] : 0;
		$fields = is_array( $input ) && is_array( $input['fields'] ?? null ) ? $input['fields'] : [];
		return self::customer_update_needs_approval( self::fresh( $id ), $fields );
	}

	/**
	 * 要不要核准：
	 * - 已付款（paid_at 或付款後狀態）或已出貨（已出貨、已完成、有追蹤號）的訂單：改帳單收件資料一律核准。
	 * - 未付款的訂單：改收件人、帳單姓名、email、電話（CONTACT_FIELD_PATTERN）也要核准（通知信、物流簡訊會改寄到新的聯絡資料）；
	 *   只改地址照授權。
	 *
	 * @param object|null          $o       訂單（null＝讀不到，保守回 true）。
	 * @param array<string, mixed> $changes 這次要改的欄位 => 新值（省略＝只看訂單狀態）。
	 */
	public static function customer_update_needs_approval( ?object $o, array $changes = [] ): bool {
		if ( null === $o ) {
			return true;
		}
		if ( [] !== self::contact_fields_in( $changes ) ) {
			return true;
		}
		return self::customer_locked( $o );
	}

	/**
	 * 這次要改的欄位裡的聯絡欄位（收件人、帳單姓名、email、電話）。
	 *
	 * @param array<string, mixed> $changes 欄位 => 新值。
	 * @return string[]
	 */
	public static function contact_fields_in( array $changes ): array {
		return array_values( array_filter( array_map( 'strval', array_keys( $changes ) ), static fn( string $name ): bool => 1 === preg_match( self::CONTACT_FIELD_PATTERN, $name ) ) );
	}

	/**
	 * 預覽的提醒（純函式）：依要核准的原因寫，未付款訂單不寫成已付款。
	 *
	 * @param object               $o       訂單。
	 * @param array<string, mixed> $changes 欄位 => 新值。
	 * @return string[]
	 */
	public static function customer_preview_warnings( object $o, array $changes ): array {
		$out = [];
		if ( self::customer_locked( $o ) ) {
			$out[] = '這張訂單已付款或已出貨：收件資料改了可能和已建立的物流單、已開的發票不一致，物流單與發票不會自動跟著改。';
		}
		$contact = self::contact_fields_in( $changes );
		if ( [] !== $contact ) {
			$out[] = '這次改的是聯絡資料（' . implode( '、', $contact ) . '）：之後的訂單通知信、付款提醒、物流與取貨通知會寄到新的收件人、email 或電話；請確認是顧客本人要求，不是冒用。';
		}
		return $out;
	}

	/**
	 * 訂單已付款或已出貨（改收件資料一律核准）。
	 *
	 * @param object $o 訂單。
	 */
	private static function customer_locked( object $o ): bool {
		if ( self::has_payment_record( $o ) ) {
			return true;
		}
		if ( in_array( (string) ( $o->status ?? '' ), [ 'shipped', 'shipping', 'completed', 'refunded' ], true ) ) {
			return true;
		}
		return '' !== trim( (string) ( $o->tracking_number ?? '' ) );
	}

	/**
	 * order-customer-update 的驗證（只讀）：訂單存在、欄位名是 billing_*／shipping_*。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_customer( $input = null ) {
		$plan = self::plan_customer( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * order-customer-update 的核准單預覽：每個欄位改前 → 改後。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_customer( $input = null ) {
		$plan = self::plan_customer( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$o = $plan['order'];
		return [
			'summary'  => '修改訂單 ' . (string) ( $o->order_number ?? '' ) . ' 的帳單或收件資料（' . count( $plan['changes'] ) . ' 個欄位）',
			'rows'     => self::customer_preview_rows( $o, $plan['changes'] ),
			'warnings' => self::customer_preview_warnings( $o, $plan['changes'] ),
		];
	}

	/**
	 * 預覽列（純函式）：訂單一列＋每個欄位「改前 → 改後」。
	 *
	 * @param object               $o       訂單。
	 * @param array<string, mixed> $changes 欄位 => 新值。
	 * @return array<int, array{label: string, value: string, tone?: string}>
	 */
	public static function customer_preview_rows( object $o, array $changes ): array {
		$paid  = self::has_payment_record( $o ) ? '有付款紀錄' : '沒有付款紀錄';
		$track = trim( (string) ( $o->tracking_number ?? '' ) );
		$rows  = [
			[ 'label' => '訂單', 'value' => (string) ( $o->order_number ?? '' ) . '（#' . (int) ( $o->id ?? 0 ) . '，' . YSCartEnv::status_label( (string) ( $o->status ?? '' ) ) . '，' . $paid . ( '' !== $track ? '，追蹤號 ' . $track : '' ) . '）' ],
		];
		foreach ( $changes as $name => $value ) {
			$before = property_exists( $o, (string) $name ) ? $o->{$name} : null;
			$rows[] = [
				'label' => (string) $name,
				'value' => YSCartFormOps::show( $before ) . ' → ' . YSCartFormOps::show( $value ),
				'tone'  => 'warning',
			];
		}
		return $rows;
	}

	/**
	 * 帳單收件資料計畫（只讀；驗證、預覽、執行共用）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{order: object, changes: array<string, mixed>}|\WP_Error
	 */
	private static function plan_customer( array $input ) {
		$o = self::fresh( (int) ( $input['order_id'] ?? 0 ) );
		if ( ! $o ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這張訂單。' );
		}
		$changes = (array) ( $input['fields'] ?? [] );
		if ( [] === $changes ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'fields 要給至少一個欄位（billing_*、shipping_*）。' );
		}
		$old = [];
		foreach ( array_keys( $changes ) as $name ) {
			// 欄名可以帶數字（YS CART 真實欄位有 billing_address2、shipping_address2）。這裡只是格式初篩；
			// 真正把關的是寫入時的 YSCartFormOps::writable_error（地址表單上沒有、hidden、系統、停用、憑證欄位一律拒收）。
			if ( 1 !== preg_match( '/^(billing|shipping)_[a-z0-9_]+$/', (string) $name ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "「{$name}」不是帳單或收件欄位（billing_*、shipping_*）。" );
			}
			if ( property_exists( $o, (string) $name ) ) {
				$old[ $name ] = $o->{$name};
			}
		}
		// 0.3.0-beta.10：帳單收件資料顧客看得到（訂單頁、信件）：不安全的 HTML 拒收，跟訂單原本的值比（原本就有的只警告）。
		// 0.3.0-beta.12：每個欄位（第 1 層）不管鍵名都看危險網址（billing_name、shipping_name 以前因鍵名不看）；沒有純文字欄位：
		// 姓名、地址以 javascript: 開頭不是正常資料，訂單原本就有的照舊只警告。
		$unsafe = YSHtmlGuard::check_value( $changes, $old, 'fields', false, 1 );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		return [
			'order'   => $o,
			'changes' => $changes,
		];
	}

	/**
	 * 0.3.0-beta.10：內部備註的檢查（驗證與執行共用）：長度、不安全的 HTML（備註顯示在後台訂單頁）。
	 *
	 * @param string $note 備註（已 trim）。
	 * @return true|\WP_Error
	 */
	private static function note_check( string $note ) {
		if ( '' === $note || mb_strlen( $note ) > 2000 ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'note 要 1～2000 字。' );
		}
		$unsafe = YSHtmlGuard::check_document( $note, '', 'note' );
		return is_wp_error( $unsafe ) ? $unsafe : true;
	}

	/**
	 * 0.3.0-beta.10：追蹤號與物流商的檢查（驗證與執行共用）：長度、不安全的 HTML（顧客的訂單頁與信件看得到），跟訂單原本的值比。
	 *
	 * @param object $o        訂單。
	 * @param string $tracking 追蹤號（已 trim）。
	 * @param string $carrier  物流商（已 trim）。
	 * @return true|\WP_Error
	 */
	private static function tracking_check( object $o, string $tracking, string $carrier ) {
		if ( '' === $tracking || mb_strlen( $tracking ) > 100 || mb_strlen( $carrier ) > 100 ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'tracking_number 要 1～100 字，carrier 最多 100 字。' );
		}
		$unsafe = YSHtmlGuard::check_value(
			[
				'tracking_number' => $tracking,
				'carrier'         => $carrier,
			],
			[
				'tracking_number' => (string) ( $o->tracking_number ?? '' ),
				'carrier'         => (string) ( $o->shipping_carrier ?? $o->carrier ?? '' ),
			],
			'tracking',
			false,
			1 // 0.3.0-beta.12：兩個欄位都不管鍵名看危險網址（鍵名本來就不是純文字鍵，行為不變；寫明層數）。
		);
		return is_wp_error( $unsafe ) ? $unsafe : true;
	}

	/**
	 * order-note-add 的核准前驗證（0.3.0-beta.10）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_note( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		if ( ! self::fresh( (int) ( $input['order_id'] ?? 0 ) ) ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這張訂單。' );
		}
		return self::note_check( trim( (string) ( $input['note'] ?? '' ) ) );
	}

	/**
	 * order-tracking-update 的核准前驗證（0.3.0-beta.10）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_tracking( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$o     = self::fresh( (int) ( $input['order_id'] ?? 0 ) );
		if ( ! $o ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這張訂單。' );
		}
		return self::tracking_check( $o, trim( (string) ( $input['tracking_number'] ?? '' ) ), trim( (string) ( $input['carrier'] ?? '' ) ) );
	}

	/**
	 * 會寄的信（範本是否啟用由 YS CART 判斷）。
	 *
	 * @param string $to 目標狀態。
	 * @return array<int, array{key:string, label:string, enabled:bool}>
	 */
	public static function emails_for( string $to ): array {
		$out = [];
		foreach ( self::EMAILS[ $to ] ?? [] as $key => $label ) {
			$enabled = true;
			$mgr     = '\YangSheep\Ecommerce\Email\YSEmailManager';
			if ( class_exists( $mgr ) && method_exists( $mgr, 'is_template_enabled' ) ) {
				try {
					$enabled = (bool) $mgr::is_template_enabled( $key );
				} catch ( \Throwable $e ) {
					$enabled = true;
				}
			}
			$out[] = [
				'key'     => $key,
				'label'   => $label,
				'enabled' => $enabled,
			];
		}
		return $out;
	}

	/**
	 * 狀態改變後 YS CART 與 add-on 會做的事（依設定與啟用中的 add-on）。
	 *
	 * @param string $to 目標狀態。
	 * @param object $o  訂單。
	 * @return string[]
	 */
	public static function actions_for( string $to, object $o ): array {
		$out = [];
		if ( in_array( $to, [ 'cancelled', 'timeout', 'failed' ], true ) ) {
			$out[] = 'YS CART 回補這張訂單扣掉的庫存、撤銷數位內容權限';
			if ( defined( 'YS_AFF_VERSION' ) ) {
				$out[] = '分潤（affiliate）：取消這張訂單的佣金';
			}
		}
		if ( 'processing' === $to ) {
			$out[] = 'YS CART 付款完成流程：購物金回饋、優惠券使用、會員等級累計、推薦獎勵、數位內容權限';
			if ( '1' === (string) self::setting( 'shipping_auto_create_label' ) ) {
				$out[] = '自動建立物流單（商店設定「自動出貨」已開啟，會呼叫物流商 API）';
			}
			if ( defined( 'YS_CA_VERSION' ) ) {
				$out[] = '內容權限（content-access）：開通購買的內容';
			}
			if ( defined( 'YS_AFF_VERSION' ) ) {
				$out[] = '分潤（affiliate）：建立這張訂單的佣金';
			}
		}
		if ( in_array( $to, [ 'processing', 'completed' ], true ) ) {
			$inv     = get_option( 'ys_ec_invoice_settings', [] );
			$trigger = is_array( $inv ) ? (string) ( $inv['auto_issue_trigger'] ?? '' ) : '';
			$mode    = is_array( $inv ) ? (string) ( $inv['mode'] ?? '' ) : '';
			if ( 'auto' === $mode && ( ( 'paid' === $trigger && 'processing' === $to ) || $trigger === $to ) ) {
				$out[] = '自動開立電子發票（發票設定 auto_issue_trigger=' . $trigger . '）';
			}
		}
		if ( 'completed' === $to ) {
			$out[] = 'YS CART 發放數位內容下載權限';
		}
		if ( 'shipped' === $to && defined( 'YS_CART_HCT_VERSION' ) ) {
			$out[] = '新竹物流（hct）：處理延後的託運標籤';
		}
		unset( $o );
		return $out;
	}

	/**
	 * 開訂單詳情頁的某張表單、改、送出。
	 *
	 * @param int                           $id        訂單 ID。
	 * @param string                        $trigger   表單的觸發欄位（*_order_id）。
	 * @param callable                      $mutate    改表單。
	 * @param array{0:string,1:string}|null $submitter 按鈕。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function detail_form( int $id, string $trigger, callable $mutate, ?array $submitter ) {
		return YSCartAdminSession::with(
			static function ( YSCartAdminSession $s ) use ( $id, $trigger, $mutate, $submitter ) {
				return YSCartFormOps::submit_form(
					$s,
					'admin.php?page=' . YSCartEnv::PAGE_ORDERS . '&action=view&id=' . $id,
					[ 'has_field' => $trigger ],
					static function ( YSCartForm $form ) use ( $id, $trigger, $mutate ) {
						if ( (string) $id !== (string) $form->value( $trigger ) ) {
							return new \WP_Error( 'ys_mcp_yscart_form_missing', '後台詳情頁開的不是這張訂單。' );
						}
						return $mutate( $form );
					},
					$submitter
				);
			}
		);
	}

	/**
	 * 呼叫 YS CART 後台 REST 的訂單動作。
	 *
	 * @param mixed                $input  輸入。
	 * @param string               $method 方法。
	 * @param string               $route  路由（%d＝訂單 ID）。
	 * @param array<string, mixed> $params 參數。
	 * @param string               $what   動作。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function rest_action( $input, string $method, string $route, array $params, string $what ) {
		$ok = self::validate_order_exists( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$id  = (int) $input['order_id'];
		$res = YSCartRest::call( $method, sprintf( $route, $id ), $params );
		if ( ! $res['ok'] ) {
			return YSCartRest::error( $res, $what );
		}
		YSCartFormOps::log( "YS MCP {$what}：訂單 #{$id}", [ 'order_id' => $id ] );
		return [
			'order_id' => $id,
			'done'     => true,
			'message'  => $res['message'],
			'result'   => self::safe_data( $res['data'] ),
		];
	}

	/**
	 * REST 回傳資料只留純量摘要（不回個資、金流原文）。
	 *
	 * @param mixed $data 資料。
	 * @return array<string, mixed>
	 */
	private static function safe_data( $data ): array {
		$out = [];
		foreach ( is_array( $data ) ? $data : [] as $k => $v ) {
			if ( is_scalar( $v ) && 1 !== preg_match( '/(email|phone|name|address|token|secret|raw|payload|carrier_num|random)/i', (string) $k ) ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	/**
	 * 重讀訂單。
	 *
	 * @param int $id 訂單 ID。
	 */
	public static function fresh( int $id ): ?object {
		if ( $id <= 0 ) {
			return null;
		}
		YSOrder::forget( $id );
		$o = YSOrder::find( $id );
		return is_object( $o ) ? $o : null;
	}

	/**
	 * YS CART 設定值（唯讀）。
	 *
	 * @param string $key 鍵。
	 * @return mixed
	 */
	private static function setting( string $key ) {
		$ec = '\YangSheep\Ecommerce\YSEcommerce';
		if ( class_exists( $ec ) && method_exists( $ec, 'get_instance' ) ) {
			try {
				return $ec::get_instance()->get_setting( $key );
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		return null;
	}
}
