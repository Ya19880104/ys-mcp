<?php
/**
 * yscart 訂單寫入工具（v0.2 W2）：改狀態、內部備註、追蹤號、帳單與收件資料、建物流單、垃圾桶、永久刪除、補開發票、重查發票
 *
 * 訂單詳情頁的動作走詳情頁上的各張表單（src/Admin/YSOrderAdmin.php：狀態 :4992、備註 :5637、手動出貨 :5677、地址 :5763），
 * 和店家在後台按的是同一個 handler：nonce、權限、expected_status 防撞、YSOrder::transition_status 的狀態機與 outbox 副作用
 * （寄信、庫存、購物金、優惠券、數位內容、發票、自動出貨、add-on）全部照常。
 * 物流單、垃圾桶、刪除、發票走 YS CART 後台 REST（rest_do_request，權限回呼照常）。
 *
 * 不做（動錢）：退款、取消已收款訂單、續訂單手動入帳、作廢發票。改成「已退款」狀態也不提供（狀態不等於退錢，容易誤會）。
 *
 * 1.4.9：貨到付款與門市自取付款的訂單，YS CART 在成立時就寫付款時間、進「處理中」，錢要到訂單完成才算收到——
 * 有沒有收款一律用 money_collected()（YS CART 自己的收款判斷），預覽不把這種訂單寫成已付款。
 *
 * 1.5.0：要店家自己在後台勾選確認的、付款還沒有結果的，開核准單之前就說明（YSCartOrderGuard）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Security\YSHtmlGuard;

defined( 'ABSPATH' ) || exit;

final class YSCartOrderTools {

	/** MCP 可以改成的狀態（後台 manual_status_targets 扣掉 refunded、abnormal、trash）。 */
	public const TARGETS = [ 'pending', 'offline_payment', 'processing', 'awaiting_ship', 'shipped', 'completed', 'cancelled', 'timeout', 'failed' ];

	/** 付款後狀態（YS CART 3.0.x YSOrderStatusSets::PAID_VALUES，src/Services/Order/YSOrderStatusSets.php:35；2.x 沒有這個類別，照抄）。 */
	public const PAID_STATUSES = [ 'paid', 'processing', 'completed', 'awaiting_ship', 'shipping', 'shipped' ];

	/** 尚未付款的狀態（YSOrderStatusEventEnvelope::NON_PAID_STATUSES）：從這些進到付款後狀態＝付款世代。只在 YS CART 沒有自己的判斷時用（is_paid_generation()）。 */
	public const NON_PAID_STATUSES = [ 'pending', 'offline_payment', 'remit_reported', 'failed', 'timeout' ];

	/** 沒有付款紀錄的訂單改成這些狀態，要帶 confirm_unpaid=true（再加管理員核准）。 */
	public const UNPAID_GUARDED = [ 'processing', 'awaiting_ship', 'shipped', 'completed' ];

	/** 訂單結束（沒有成交）的狀態：已收款的訂單不能直接改成這些。 */
	public const CLOSING = [ 'cancelled', 'timeout', 'failed' ];

	/** 移到垃圾桶、永久刪除這兩個動作的叫法（核准單與錯誤訊息一樣）。 */
	private const TRASH = '把訂單移到垃圾桶';
	private const PURGE = '永久刪除訂單';

	/** 改成結束狀態時會補回庫存的狀態（出貨前）。只在 YS CART 沒有自己的判斷時用（stock_effect()）。 */
	private const RESTOCK_FROM = [ 'pending', 'offline_payment', 'remit_reported', 'processing', 'awaiting_ship' ];

	/** 狀態 → 會寄的信（YS CART 信件範本 key）。貨到付款、門市自取付款另外換，3.0.6 起給店家的那封一張訂單只寄一次（emails_for()）。 */
	private const EMAILS = [
		'pending'         => [ 'order_pending' => '顧客：訂單成立（待付款）', 'admin_new_order' => '管理員：新訂單通知' ],
		'offline_payment' => [ 'order_offline_payment' => '顧客：等待線下付款' ],
		'processing'      => [ 'order_paid' => '顧客：付款完成', 'admin_new_order' => '管理員：新訂單通知' ],
		'shipped'         => [ 'order_shipped' => '顧客：已出貨' ],
		'completed'       => [ 'order_completed' => '顧客：訂單完成' ],
		'cancelled'       => [ 'order_cancelled' => '顧客：訂單取消' ],
	];

	/**
	 * 1.8.0：信件範本的顯示名稱（目前畫面的語言；EMAILS 與貨到付款那封）。
	 *
	 * @return array<string, string>
	 */
	private static function email_labels(): array {
		return [
			'order_pending'         => __( '顧客：訂單成立（待付款）', 'ys-mcp' ),
			'admin_new_order'       => __( '管理員：新訂單通知', 'ys-mcp' ),
			'order_offline_payment' => __( '顧客：等待線下付款', 'ys-mcp' ),
			'order_paid'            => __( '顧客：付款完成', 'ys-mcp' ),
			'order_shipped'         => __( '顧客：已出貨', 'ys-mcp' ),
			'order_completed'       => __( '顧客：訂單完成', 'ys-mcp' ),
			'order_cancelled'       => __( '顧客：訂單取消', 'ys-mcp' ),
			'order_cod_placed'      => __( '顧客：貨到付款訂單成立', 'ys-mcp' ),
		];
	}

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
		$emails = self::emails_for( $to, $o );
		$acts   = self::actions_for( $to, $o );
		$move   = YSCartEnv::order_status_label( $o ) . ' → ' . YSCartEnv::order_status_label( $o, $to );
		$rows   = [
			[ 'label' => __( '訂單', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 訂單編號 2: 訂單 ID 3: 總額 */ __( '%1$s（#%2$s，總額 %3$s）', 'ys-mcp' ), (string) ( $o->order_number ?? '' ), (int) $o->id, YSCartEnv::money( $o->total ?? 0 ) ) ],
			[ 'label' => __( '狀態', 'ys-mcp' ), 'value' => $move, 'tone' => 'warning' ],
		];
		if ( YSCartEnv::is_deferred( $o ) && (float) ( $o->total ?? 0 ) > 0 && ! self::money_collected( $o ) ) {
			$rows[] = self::collection_row( $to );
		} elseif ( in_array( $to, self::CLOSING, true ) && self::has_payment_record( $o ) && (float) ( $o->total ?? 0 ) > (float) ( $o->refunded_amount ?? 0 ) ) {
			$rows[] = [ 'label' => __( '付款', 'ys-mcp' ), 'value' => __( '這張訂單有付款紀錄，YS CART 沒有算到還留著的款項。請先到金流後台核對是不是收過錢、要不要退款，再核准；改狀態不會退款。', 'ys-mcp' ), 'tone' => 'warning' ];
		}
		$unpaid = self::unpaid_row( $o, $to );
		if ( null !== $unpaid ) {
			array_unshift( $rows, $unpaid );
		}
		foreach ( $emails as $e ) {
			$rows[] = [
				'label' => __( '寄信', 'ys-mcp' ),
				'value' => $e['enabled'] ? $e['label'] : sprintf( /* translators: %s: 信件名稱 */ __( '%s（範本已停用，不會寄）', 'ys-mcp' ), $e['label'] ),
				'tone'  => $e['enabled'] ? 'warning' : 'normal',
			];
		}
		if ( [] === $emails ) {
			$rows[] = [ 'label' => __( '寄信', 'ys-mcp' ), 'value' => __( '這個狀態不寄信', 'ys-mcp' ) ];
		}
		foreach ( $acts as $a ) {
			$rows[] = [
				'label' => __( '會執行', 'ys-mcp' ),
				'value' => $a,
				'tone'  => 'warning',
			];
		}
		$send = array_filter( $emails, static fn( $e ) => $e['enabled'] );
		$no   = (string) ( $o->order_number ?? '' );
		if ( 'cancelled' === $to ) {
			$live = self::is_live_code( $o );
			$rows = array_merge( $rows, $live ? [ self::live_code_row() ] : [], YSCartOrderGuard::cancel_rows( $o, $live ) );
		}
		return [
			'summary'  => ( null !== $unpaid ? __( '【沒有付款紀錄】', 'ys-mcp' ) : '' ) . ( [] !== $send
				? sprintf( /* translators: 1: 訂單編號 2: 狀態改前 → 改後 3: 幾封信 */ __( '訂單 %1$s：%2$s（會寄 %3$s 封信）', 'ys-mcp' ), $no, $move, count( $send ) )
				: sprintf( /* translators: 1: 訂單編號 2: 狀態改前 → 改後 */ __( '訂單 %1$s：%2$s', 'ys-mcp' ), $no, $move ) ),
			'rows'     => $rows,
			'warnings' => [ __( '信件與 add-on 動作在狀態改變後由 YS CART 自動執行，改了就收不回。', 'ys-mcp' ) ],
		];
	}

	/**
	 * 取消等候付款的 PayUni 代碼單，核准單上那一列。取消後顧客又繳了款：YS CART 3.0.5 起會恢復訂單，更早的版本不會（1.5.0 起照版本寫）。
	 *
	 * @param string $version YS CART 版本（空字串＝這個網站的）。
	 * @return array{label: string, value: string, tone: string}
	 */
	public static function live_code_row( string $version = '' ): array {
		$version = '' !== $version ? $version : ( defined( 'YS_ECOMMERCE_VERSION' ) ? (string) YS_ECOMMERCE_VERSION : '' );
		return [
			'label' => __( '取消方式', 'ys-mcp' ),
			'value' => version_compare( $version, '3.0.5', '>=' )
				? __( '等候付款的 PayUni ATM／超商代碼單：先向 PayUni 查詢，查到已付款、或查不到結果，都不會取消。原本的繳費代碼可能還能繳；取消後顧客如果繳了款，訂單會自動恢復並照常處理，不會自動退款。核准即代表確認這一點。', 'ys-mcp' )
				: __( '等候付款的 PayUni ATM／超商代碼單：先向 PayUni 查詢，查到已付款、或查不到結果，都不會取消。原本的繳費代碼可能還能繳；取消後顧客如果繳了款，訂單不會自動恢復、也不會自動退款，要店家核對後退款。核准即代表確認這一點。', 'ys-mcp' ),
			'tone'  => 'warning',
		];
	}

	/**
	 * 還沒收到錢的貨到付款訂單，核准單上多一列（純函式；1.4.9）。
	 *
	 * @param string $to 目標狀態。
	 * @return array{label: string, value: string, tone: string}
	 */
	private static function collection_row( string $to ): array {
		if ( in_array( $to, self::CLOSING, true ) ) {
			$text = __( '取貨時才付款，還沒收到錢，不用退款。貨如果已經寄出，請另外聯絡物流商；已取號的物流單不一定會一起取消，改完請看訂單頁的物流資訊。', 'ys-mcp' );
		} elseif ( 'completed' === $to ) {
			$text = __( '取貨時才付款；改成「已完成」就是當成已經收到錢，請先確認真的收到款項再核准。', 'ys-mcp' );
		} else {
			$text = __( '取貨時才付款，還沒收到錢；這次改狀態不代表收到錢。', 'ys-mcp' );
		}
		return [ 'label' => __( '付款', 'ys-mcp' ), 'value' => $text, 'tone' => 'warning' ];
	}

	/**
	 * 這張訂單手上有沒有收到、還沒退的錢（1.4.9；用 YS CART 自己的判斷，狀態表單擋不擋也是看它）。
	 * 貨到付款、門市自取付款完成才算收到；總額 0 的不算；算不出來（紀錄缺漏或矛盾）當成有，跟 YS CART 一樣不能直接取消。
	 *
	 * @param object $o 訂單。
	 */
	public static function money_collected( object $o ): bool {
		$class = '\YangSheep\Ecommerce\Services\Order\YSOrderRefundEligibility';
		try {
			if ( class_exists( $class ) && is_callable( [ $class, 'money_held' ] ) ) {
				return (float) $class::money_held( $o ) > 0.0;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		// YS CART 3.0.0、3.0.1 沒有這個判斷，狀態表單也不擋：照同樣的原則看。
		$total = (float) ( $o->total ?? 0 );
		if ( $total <= 0 || (float) ( $o->refunded_amount ?? 0 ) >= $total ) {
			return false;
		}
		return YSCartEnv::is_deferred( $o ) ? 'completed' === (string) ( $o->status ?? '' ) : self::has_payment_record( $o );
	}

	/**
	 * 已收款訂單不能直接改成取消、付款失敗、逾時的說明（純函式；1.4.9 起開核准單前就拒絕）。YS CART 3.0.2 起要從訂單頁的
	 * 「取消訂單…」選「退款並取消」或「只取消，不退款」，兩種都決定款項怎麼處理（只取消會保留券、活動名額、購物金折抵，也不作廢發票），
	 * YS MCP 不代為操作。
	 */
	public static function paid_cancel_warning(): string {
		return '這張訂單已經收款（或算不出收了多少錢），不能直接改成取消、付款失敗或逾時，訂單沒有動。請店家到後台這張訂單按「取消訂單…」，選「退款並取消」或「只取消，不退款」（只取消會保留券、活動使用次數與購物金折抵，也不會自動作廢發票；YS CART 3.0.2 以前沒有這個按鈕，要先在訂單頁退款）；沒有那個按鈕時照訂單頁上的說明處理。這些都決定款項怎麼處理，YS MCP 不代為操作。';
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
			return [ sprintf( /* translators: %s: 幣別 */ __( '這是 %s 的貨到付款訂單：YS CART 3.0.2 起非新台幣的代收物流單不會送交物流商，這次會被擋下來（原因記在訂單紀錄）。也不能改成不代收貨款的物流單；請聯絡顧客取消後改用預付方式重新下單。', 'ys-mcp' ), $currency ) ];
		}
		if ( 'invoice' === $what ) {
			return [ sprintf( /* translators: %s: 幣別 */ __( '這是 %s 的外幣訂單：YS CART 不會為外幣訂單新開台灣電子發票。如需開立，請店家換算成新台幣後到電子發票平台手動開立。', 'ys-mcp' ), $currency ) ];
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
			$detail = '訂單現在是「' . YSCartEnv::order_status_label( $after ) . '」。';
			if ( $now === (string) $plan['order']->status || ! YSCartAdmin::has_tone( $res['notices'], 'success' ) ) {
				$no = YSCartFormOps::refused( $res['notices'], '改訂單狀態', '訂單沒有變成「' . YSCartEnv::order_status_label( $after, $to ) . '」。', $detail );
				return YSCartOrderGuard::page_asks( (string) ( $res['html'] ?? '' ), $after ) ?? $no;
			}
			// 1.4.8：YS CART 說改好了，但接著又變成別的狀態（例：開了「純數位訂單付款後自動完成」）：不是被拒，照現在的狀態回。
			$warnings[] = 'YS CART 回報狀態已更新成「' . YSCartEnv::order_status_label( $after, $to ) . '」，讀回時' . $detail . '可能是 YS CART 接著自動改的，或有人同時改了。';
		}
		if ( YSCartAdmin::has_tone( $res['notices'], 'danger' ) ) {
			// 1.4.8：狀態改好了，另有店家要處理的事（例：訂單已取消，但物流單已進入配送、沒有跟著取消）。
			$warnings[] = YSCartFormOps::landed_note( $res['notices'], false, '訂單現在是「' . YSCartEnv::order_status_label( $after ) . '」（已經讀回確認）；請把這則訊息告訴使用者，照它說的處理。' );
		}
		YSCartFormOps::log( "YS MCP 改訂單 #{$id} 狀態", [ 'order_id' => $id, 'from' => (string) $plan['order']->status, 'to' => $to ] );
		$out = [
			'order_id'     => $id,
			'order_number' => (string) ( $after->order_number ?? '' ),
			'from'         => (string) $plan['order']->status,
			'status'       => $now,
			'status_label' => YSCartEnv::order_status_label( $after ),
			'notices'      => $res['notices'],
		];
		if ( [] !== $warnings ) {
			$out['warnings'] = $warnings;
		}
		return $out;
	}

	/**
	 * 等候付款的 PayUni ATM／超商代碼單：取消前先向 PayUni 查詢（3.0.5 以前的後台不准用狀態表單取消這種單；3.0.6 起准，但不會先查，
	 * 所以照舊走這條）。判斷用 YS CART 自己的條件（只讀）。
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
	 * 代碼單取消：YS CART 後台 REST 的兩步（先 cancel-unpaid-check 向 PayUni 查詢、拿到查詢憑證，再 cancel-unpaid 確認）。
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
			'via'          => '先向 PayUni 查詢，再取消',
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
		$rows     = [
			[ 'label' => __( '訂單', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 訂單編號 2: 訂單 ID 3: 狀態 4: 總額 */ __( '%1$s（#%2$s，%3$s，總額 %4$s）', 'ys-mcp' ), (string) ( $o->order_number ?? '' ), (int) $o->id, YSCartEnv::order_status_label( $o ), ( '' !== $currency ? $currency . ' ' : '' ) . YSCartEnv::money( $o->total ?? 0 ) ) ],
			[ 'label' => __( '付款方式', 'ys-mcp' ), 'value' => YSCartEnv::payment_name( (string) ( $o->payment_method ?? '' ) ) ],
			[ 'label' => __( '運送方式', 'ys-mcp' ), 'value' => YSCartEnv::shipping_name( (string) ( $o->shipping_method_id ?? '' ) ) ],
			[ 'label' => YSAdminUi::pick( __( '動作|核准單', 'ys-mcp' ) ), 'value' => $what, 'tone' => 'warning' ],
		];
		return [
			'summary'  => sprintf( /* translators: 1: 動作 2: 訂單編號 */ __( '%1$s：訂單 %2$s', 'ys-mcp' ), $what, (string) ( $o->order_number ?? '' ) ),
			'rows'     => array_values( array_filter( $rows, static fn( array $r ): bool => '' !== $r['value'] ) ), // 不用運送的訂單沒有運送方式。
			'warnings' => array_merge( '' !== $currency_check ? self::currency_warnings( $o, $currency_check ) : [], [ $warn ] ),
		];
	}

	/** @param mixed $input 輸入。 */
	public static function preview_shipment( $input = null ) {
		return self::simple_preview( $input, __( '建立物流單（向物流商取號）', 'ys-mcp' ), __( '會呼叫物流商 API 建立真實的託運單；建立後要取消得到物流商後台處理。', 'ys-mcp' ), 'shipment' );
	}

	/**
	 * 移到垃圾桶的驗證：訂單存在，而且 YS CART 會收（1.4.9；用 YS CART 自己的判斷，會拒絕的不開核准單）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_trash( $input = null ) {
		$ok = self::validate_order_exists( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$plan = self::trash_plan( self::fresh( (int) $input['order_id'] ) );
		return 'refuse' === $plan['plan'] ? new \WP_Error( 'ys_mcp_yscart_trash_refused', '這張訂單現在不能移到垃圾桶，訂單沒有動。' . $plan['message'] ) : true;
	}

	/**
	 * YS CART 會怎麼處理移到垃圾桶（1.4.9；用 YS CART 自己的判斷，只讀）：direct 直接移入、cancel 先取消再移入、
	 * query 先向金流查一次再決定（3.0.6 起）、refuse 拒絕（帶原因）；沒有這個判斷的版本（3.0.2.1.5 以前）回空字串。
	 *
	 * @param object $o 訂單。
	 * @return array{plan: string, message: string, cancels: bool, notes: string[], mail: bool, restock: bool|null}
	 *         cancels 會先改成已取消；notes 核准單上要多寫的句子；mail 取消那一步會不會寄信；restock 會不會補回庫存（null＝照一般取消）。
	 */
	private static function trash_plan( object $o ): array {
		$ns   = '\YangSheep\Ecommerce\Services\Order\\';
		$text = static fn( $v ): string => trim( wp_strip_all_tags( is_scalar( $v ) ? (string) $v : '' ) );
		$out  = [ 'plan' => '', 'message' => '', 'cancels' => false, 'notes' => [], 'mail' => ! defined( ltrim( $ns, '\\' ) . 'YSOrderStatusSets::ADMIN_TRASH_EVENT_SOURCE' ), 'restock' => null ];
		try {
			$service = $ns . 'YSOrderTrashService';
			$new     = $ns . 'YSOrderTrashPlan'; // 3.0.6 起。
			$guard   = $ns . 'YSOrderRefundEligibility';
			if ( class_exists( $new ) && is_callable( [ $new, 'for_order' ] ) ) {
				$plan           = (array) $new::for_order( $o );
				$out['plan']    = (string) ( $plan['plan'] ?? '' );
				$out['message'] = $text( $plan['message'] ?? '' );
				if ( 'refuse' !== $out['plan'] && ! empty( $plan['money'] ) ) {
					// 還有沒處理的款：YS CART 要店家在確認視窗逐筆勾選（確認沒有收到、或已經處理好），不代勾。
					$rows           = array_filter( array_map( static fn( $r ): string => $text( is_array( $r ) ? ( $r['text'] ?? '' ) : '' ), (array) ( ( (array) $plan['money'] )['rows'] ?? [] ) ) );
					$out['plan']    = 'refuse';
					$out['message'] = '還有款項要店家自己核對' . ( [] !== $rows ? '：' . implode( '；', array_slice( $rows, 0, 5 ) ) : '' ) . '。請店家在 YS CART 的訂單列表按「移到垃圾桶」，在確認視窗勾選後移入；YS MCP 不代勾。';
				}
				if ( 'refuse' !== $out['plan'] ) {
					$out['cancels'] = is_callable( [ $new, 'cancels_first' ] ) ? (bool) $new::cancels_first( $o, $plan ) : 'cancel' === $out['plan'];
					if ( 'query' === $out['plan'] ) {
						$out['notes'][] = ! empty( $plan['ack'] )
							? __( 'YS CART 先向金流查這筆付款：查到已付款就不移入；查不到結果時，要店家自己在後台確認沒有收到款項，這次不會移入', 'ys-mcp' )
							: __( 'YS CART 先向金流查這筆付款：查到已付款就不移入；沒有付款或查不到結果就照下面做完，原本的繳費代碼可能還能繳', 'ys-mcp' );
					}
					$out['notes'][] = is_callable( [ $new, 'confirm_note' ] ) ? $text( $new::confirm_note( $o, $plan ) ) : '';
				}
			} elseif ( class_exists( $service ) && is_callable( [ $service, 'admin_trash_plan' ] ) ) {
				$plan           = (array) $service::admin_trash_plan( $o );
				$out['plan']    = (string) ( $plan['plan'] ?? '' );
				$out['message'] = $text( $plan['message'] ?? '' );
				$out['cancels'] = 'cancel' === $out['plan'];
				// 已經結束的單直接移入，但取消後又收到款、付款監控還沒結束的，移入那一步才擋：先問。
				$no = 'direct' === $out['plan'] && is_callable( [ $guard, 'deletion_refusal' ] ) ? $guard::deletion_refusal( $o ) : null;
				if ( is_array( $no ) ) {
					$out['plan']    = 'refuse';
					$out['message'] = $text( $no['message'] ?? '' );
				}
			}
			if ( $out['cancels'] && is_callable( [ $service, 'cancel_first_restocks' ] ) ) {
				$out['restock'] = (bool) $service::cancel_first_restocks( (string) ( $o->status ?? '' ), $o );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$out['notes'] = array_values( array_filter( $out['notes'] ) );
		return $out;
	}

	/** @param mixed $input 輸入。 */
	public static function preview_trash( $input = null ) {
		$card = self::simple_preview( $input, __( '把訂單移到垃圾桶', 'ys-mcp' ), __( '移到垃圾桶之後不能還原（YS CART 沒有還原），只能再永久刪除；訂單也不會出現在列表與報表。只是不想出貨的話，改成「已取消」就好。', 'ys-mcp' ) );
		if ( is_wp_error( $card ) ) {
			return $card;
		}
		$o    = self::fresh( (int) $input['order_id'] );
		$plan = self::trash_plan( $o );
		if ( self::money_collected( $o ) ) {
			$card['rows'][] = [ 'label' => __( '付款', 'ys-mcp' ), 'value' => __( '這張訂單已經收到錢；移到垃圾桶不會退款，要退款請店家自己處理。', 'ys-mcp' ), 'tone' => 'warning' ];
		}
		foreach ( $plan['notes'] as $note ) {
			$card['rows'][] = [ 'label' => __( '會執行', 'ys-mcp' ), 'value' => $note, 'tone' => 'warning' ];
		}
		if ( $plan['cancels'] ) {
			$card['rows'][] = [ 'label' => __( '會執行', 'ys-mcp' ), 'value' => __( 'YS CART 先把這張訂單改成「已取消」，再移到垃圾桶', 'ys-mcp' ), 'tone' => 'warning' ];
			foreach ( $plan['mail'] ? self::emails_for( 'cancelled', $o ) : [] as $e ) {
				$card['rows'][] = [ 'label' => __( '寄信', 'ys-mcp' ), 'value' => $e['enabled'] ? $e['label'] : sprintf( __( '%s（範本已停用，不會寄）', 'ys-mcp' ), $e['label'] ), 'tone' => $e['enabled'] ? 'warning' : 'normal' ];
			}
			if ( ! $plan['mail'] ) {
				$card['rows'][] = [ 'label' => __( '寄信', 'ys-mcp' ), 'value' => __( '移到垃圾桶不寄取消通知', 'ys-mcp' ) ];
			}
			foreach ( self::actions_for( 'cancelled', $o, $plan['restock'] ) as $a ) {
				$card['rows'][] = [ 'label' => __( '會執行', 'ys-mcp' ), 'value' => $a, 'tone' => 'warning' ];
			}
			$card['rows'][] = [ 'label' => __( '物流單', 'ys-mcp' ), 'value' => __( '不會向物流商取消；已取號的要到物流商後台作廢', 'ys-mcp' ) ];
		}
		return $card;
	}

	/**
	 * 永久刪除的驗證：訂單存在，而且在垃圾桶裡（1.4.9：YS CART 只刪垃圾桶裡的，其他的不開核准單）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$ok = self::validate_order_exists( $input );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$o = self::fresh( (int) $input['order_id'] );
		if ( 'trash' === (string) ( $o->status ?? '' ) ) {
			return YSCartOrderGuard::purge_refusal( $o ) ?? true;
		}
		return new \WP_Error( 'ys_mcp_yscart_not_in_trash', '只能永久刪除垃圾桶裡的訂單；這張訂單現在是「' . YSCartEnv::order_status_label( $o ) . '」，沒有動。先用 yscart-order-trash 移到垃圾桶。' );
	}

	/** @param mixed $input 輸入。 */
	public static function preview_delete( $input = null ) {
		return self::simple_preview( $input, __( '永久刪除訂單', 'ys-mcp' ), __( '永久刪除不能復原；YS CART 只准刪垃圾桶裡的訂單。', 'ys-mcp' ) );
	}

	/** @param mixed $input 輸入。 */
	public static function preview_invoice_issue( $input = null ) {
		return self::simple_preview( $input, __( '開立電子發票', 'ys-mcp' ), __( '會呼叫電子發票服務開立真實的發票；開立後要作廢得在後台處理。', 'ys-mcp' ), 'invoice' );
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
		$res = YSCartPageCache::with_order_stock( (int) ( ( is_array( $input ) ? $input : [] )['order_id'] ?? 0 ), static fn() => self::rest_action( $input, 'POST', '/admin/orders/%d/trash', [], self::TRASH ) );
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
		$res = self::rest_action( $input, 'DELETE', '/admin/orders/%d', [], self::PURGE );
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
		// 1.4.9：已收款的訂單不能直接取消，YS CART 3.0.2 起會擋；開核准單前就說，不讓人核准一張一定會失敗（或沒退款就取消）的單。
		if ( in_array( $to, self::CLOSING, true ) && self::money_collected( $o ) ) {
			return new \WP_Error( 'ys_mcp_yscart_paid_order', self::paid_cancel_warning() );
		}
		$no = YSCartOrderGuard::status_refusal( $o, $to );
		if ( null !== $no ) {
			return $no;
		}
		$back = self::revival_check( $o, $to );
		if ( $back['blocked'] ) {
			return new \WP_Error( 'ys_mcp_yscart_stock_returned', '這張訂單不能改成「' . YSCartEnv::order_status_label( $o, $to ) . '」，訂單沒有動。' . $back['message'] );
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

	/**
	 * 已取消、付款失敗、逾時的訂單改回來（1.4.9；用 YS CART 自己的判斷）：庫存已經歸還的，YS CART 不讓直接改回；
	 * 沒有庫存紀錄的舊單可以改，但不會重新扣庫存（message 是那一句提醒）。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 * @return array{blocked: bool, message: string}
	 */
	private static function revival_check( object $o, string $to ): array {
		$class = '\YangSheep\Ecommerce\Services\Checkout\YSStockRestoreService';
		$out   = [ 'blocked' => false, 'message' => '' ];
		try {
			if ( class_exists( $class ) && is_callable( [ $class, 'admin_revival_blocked' ] ) ) {
				$is = (array) $class::admin_revival_blocked( $o, $to );
				// 「歸還還沒跑完」是暫時的：YS CART 送出時會先把它跑完再判斷，這裡不擋。
				$out['blocked'] = ! empty( $is['blocked'] ) && 'stock_restore_pending' !== (string) ( $is['code'] ?? '' );
				$out['message'] = 'stock_restore_pending' !== (string) ( $is['code'] ?? '' ) ? trim( wp_strip_all_tags( (string) ( $is['message'] ?? '' ) ) ) : '';
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $out;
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
	 * 改成這個狀態要不要先確認收到款項：沒有付款紀錄、又要改成付款後狀態。取貨時才收錢的訂單只有改成「已完成」才算收到（1.4.9）。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 */
	private static function needs_payment_check( object $o, string $to ): bool {
		return in_array( $to, self::UNPAID_GUARDED, true ) && ! self::has_payment_record( $o ) && ( 'completed' === $to || ! YSCartEnv::is_deferred( $o ) );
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
		if ( ! self::needs_payment_check( $o, $to ) ) {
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
		if ( ! self::needs_payment_check( $o, $to ) ) {
			return null;
		}
		return [
			'label' => __( '沒有付款紀錄', 'ys-mcp' ),
			'value' => sprintf( /* translators: %s: 會觸發的事，頓號分隔 */ __( '這張訂單沒有付款紀錄；改成此狀態會觸發%s。請確認真的收到款項再核准。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), self::unpaid_effects( $o, $to ) ) ),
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
		return self::unpaid_effects_for( (string) ( $o->status ?? '' ), $to, self::effects_env( $o, $to ) );
	}

	/**
	 * 副作用清單要的設定（讀這個網站的設定、啟用中的 add-on 與這張訂單；1.4.9 從 unpaid_effects() 分出來）。
	 *
	 * @param object $o  訂單。
	 * @param string $to 目標狀態。
	 * @return array<string, mixed>
	 */
	private static function effects_env( object $o, string $to ): array {
		$inv     = get_option( 'ys_ec_invoice_settings', [] );
		$paid_at = trim( (string) ( $o->paid_at ?? '' ) );
		return [
			'affiliate'  => defined( 'YS_AFF_VERSION' ),
			'content'    => defined( 'YS_CA_VERSION' ),
			'invoice'    => is_array( $inv ) ? $inv : [],
			'auto_label' => '1' === (string) self::setting( 'shipping_auto_create_label' ),
			'has_paid_at' => '' !== $paid_at && 0 !== strpos( $paid_at, '0000-00-00' ),
			'deferred'   => YSCartEnv::is_deferred( $o ),
			'paid_generation' => self::is_paid_generation( (string) ( $o->status ?? '' ), $to ),
			'revival'    => self::revival_check( $o, $to )['message'],
		];
	}

	/**
	 * 這次改狀態，YS CART 算不算一次付款（算的話購物金回饋、優惠券、訂閱、會員等級、推薦、數位內容、分潤都會跑）。
	 * YS CART 3.0.2 起有自己的判斷，從「已取消」「訂單異常」改成付款後狀態也算；更早的版本照那時的清單。
	 *
	 * @param string $from 目前狀態。
	 * @param string $to   目標狀態。
	 */
	private static function is_paid_generation( string $from, string $to ): bool {
		$class = '\YangSheep\Ecommerce\Services\Order\YSOrderStatusEventPhasePlan';
		try {
			if ( class_exists( $class ) && is_callable( [ $class, 'is_paid_generation' ] ) ) {
				return (bool) $class::is_paid_generation( $from, $to );
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return in_array( $from, self::NON_PAID_STATUSES, true ) && in_array( $to, self::PAID_STATUSES, true );
	}

	/**
	 * 副作用清單（純函式）。依 YS CART 3.0.x 原始碼：
	 * - 付款世代（從尚未付款狀態進到付款後狀態）的核心消費者 YSOrderStatusEventPhasePlan::paid_core_plan（:78）：
	 *   購物金折抵確認、優惠券、購物金回饋、訂閱、會員等級、推薦、數位內容；分潤 add-on 的 commission-paid（:104）。
	 * - YSOrder 寫入付款時間：改成處理中／已完成，或第一次進入付款後狀態。
	 * - 自動開發票 YSInvoiceManager::status_transition_should_issue：mode=auto；觸發 processing＝改成處理中；
	 *   觸發 completed（3.0.6 起）＝改成已完成；觸發 paid（預設）＝第一次進入付款後狀態或改成已完成。
	 * - 自動建物流單：只在改成處理中、商店設定 shipping_auto_create_label=1（YSShippingAdmin.php:1359）。
	 *
	 * @param string               $from 目前狀態。
	 * @param string               $to   目標狀態。
	 * @param array<string, mixed> $env  affiliate、content（bool）、invoice（發票設定陣列）、auto_label（bool）；
	 *                                   has_paid_at（已有付款時間）、deferred（取貨時才收錢）沒給＝否；
	 *                                   paid_generation（算不算一次付款）沒給＝照 NON_PAID_STATUSES；revival（改回來時的庫存提醒）。
	 * @return string[]
	 */
	public static function unpaid_effects_for( string $from, string $to, array $env ): array {
		$out = self::paid_effects_for( $from, $to, $env );
		return [] !== $out ? $out : [ __( '訂單被當成已付款（依目前設定沒有其他自動動作）', 'ys-mcp' ) ];
	}

	/**
	 * unpaid_effects_for() 的本體：沒有會做的事回空陣列（1.4.9；actions_for() 也用這份，一般訂單與沒付款的訂單同一套規則）。
	 *
	 * @param string               $from 目前狀態。
	 * @param string               $to   目標狀態。
	 * @param array<string, mixed> $env  同 unpaid_effects_for()。
	 * @return string[]
	 */
	private static function paid_effects_for( string $from, string $to, array $env ): array {
		$out      = [];
		$deferred = ! empty( $env['deferred'] );
		$paid_gen = isset( $env['paid_generation'] ) ? (bool) $env['paid_generation'] : in_array( $from, self::NON_PAID_STATUSES, true ) && in_array( $to, self::PAID_STATUSES, true );
		$enters   = ! in_array( $from, self::PAID_STATUSES, true ) && in_array( $to, self::PAID_STATUSES, true );
		if ( empty( $env['has_paid_at'] ) && ( $enters || in_array( $to, [ 'processing', 'completed' ], true ) ) ) {
			$out[] = $deferred && 'completed' !== $to ? __( '寫入付款時間（取貨時才收錢的訂單，這不代表收到錢）', 'ys-mcp' ) : __( '寫入付款時間（之後一律當成已付款訂單）', 'ys-mcp' );
		}
		if ( $paid_gen ) {
			$out[] = __( '購物金折抵確認', 'ys-mcp' );
			$out[] = __( '優惠券使用計入', 'ys-mcp' );
			$out[] = __( '購物金回饋', 'ys-mcp' );
			$out[] = __( '訂閱付款處理（訂閱訂單會開始或延長訂閱）', 'ys-mcp' );
			$out[] = __( '會員等級累計', 'ys-mcp' );
			$out[] = __( '推薦獎勵', 'ys-mcp' );
			if ( ! $deferred ) {
				$out[] = __( '數位內容權限', 'ys-mcp' );
			}
			if ( ! empty( $env['affiliate'] ) ) {
				$out[] = __( '分潤佣金（affiliate 建立這張訂單的佣金）', 'ys-mcp' );
			}
			if ( ! empty( $env['content'] ) ) {
				$out[] = __( '內容權限 add-on 開通購買的內容', 'ys-mcp' );
			}
		}
		if ( $deferred && 'completed' === $to ) {
			$out[] = __( '數位內容權限（取貨時才收錢的訂單，完成才開放）', 'ys-mcp' );
		}
		$inv     = is_array( $env['invoice'] ?? null ) ? $env['invoice'] : [];
		$trigger = (string) ( $inv['auto_issue_trigger'] ?? 'paid' );
		if ( 'auto' === (string) ( $inv['mode'] ?? '' ) ) {
			$issue = in_array( $trigger, [ 'processing', 'completed' ], true )
				? $trigger === $to && $trigger !== $from
				: $enters || ( 'completed' === $to && 'completed' !== $from );
			if ( $issue ) {
				$out[] = sprintf( /* translators: %s: 發票設定值 */ __( '自動開立電子發票（發票設定 auto_issue_trigger=%s，會向發票服務開立真實發票）', 'ys-mcp' ), $trigger );
			}
		}
		if ( 'processing' === $to && ! empty( $env['auto_label'] ) ) {
			$out[] = __( '自動建立物流單（商店設定「自動出貨」已開啟，會呼叫物流商 API）', 'ys-mcp' );
		}
		if ( '' !== trim( (string) ( $env['revival'] ?? '' ) ) ) {
			$out[] = trim( (string) $env['revival'] );
		}
		return $out;
	}

	/**
	 * 改成取消、付款失敗、逾時會做的事（純函式；1.4.9）。YS CART 一項一項各自判斷，這裡照著寫：
	 * 庫存看 stock_effect()；購物金折抵與優惠券，訂單還占著時（待付款、付款後、訂單異常）三種都退回；數位內容三種都收回；
	 * 推薦獎勵與分潤佣金只有改成取消才收回，不看原本的狀態；發票只有取消、付款失敗會自動作廢。
	 *
	 * @param string $from      目前狀態。
	 * @param string $to        目標狀態。
	 * @param bool   $affiliate 分潤 add-on 啟用中。
	 * @param bool   $void      這張訂單有開立中的發票，而且發票設定會自動作廢（auto_voids_invoice()）。
	 * @param string $stock     庫存那一句（stock_effect()；空字串＝不寫）。
	 * @return string[]
	 */
	public static function closing_effects( string $from, string $to, bool $affiliate, bool $void = false, string $stock = '' ): array {
		$ended = in_array( $from, self::CLOSING, true ) || 'refunded' === $from; // 已經結束的訂單：購物金、優惠券、下載權限當時就處理過了。
		$out   = '' !== $stock ? [ $stock ] : [];
		if ( ! $ended ) {
			$out[] = __( '退回這張訂單折抵的購物金、還原優惠券使用次數、收回數位內容的下載權限', 'ys-mcp' );
		}
		if ( 'cancelled' === $to ) {
			$out[] = $ended ? __( '收回這張訂單的推薦獎勵（還沒收回的話）', 'ys-mcp' ) : __( '收回這張訂單的推薦獎勵', 'ys-mcp' );
			if ( $affiliate ) {
				$out[] = __( '分潤（affiliate）：取消這張訂單的佣金', 'ys-mcp' );
			}
		}
		if ( $void && in_array( $to, [ 'cancelled', 'failed' ], true ) ) {
			$out[] = __( '自動作廢這張訂單已開立的發票（發票設定「訂單取消時自動作廢」已開啟）', 'ys-mcp' );
		}
		return $out;
	}

	/**
	 * 改成取消、付款失敗、逾時，庫存會怎樣（1.4.9；用 YS CART 自己的判斷）。
	 *
	 * @param object    $o       訂單。
	 * @param string    $to      目標狀態。
	 * @param bool|null $restock 已經知道會不會補回（移到垃圾桶）；null＝問 YS CART。
	 * @return string 跟庫存無關（早就歸還了）回空字串。
	 */
	private static function stock_effect( object $o, string $to, ?bool $restock = null ): string {
		$from  = (string) ( $o->status ?? '' );
		$class = '\YangSheep\Ecommerce\Services\Checkout\YSStockRestoreService';
		$back  = $restock ?? in_array( $from, self::RESTOCK_FROM, true );
		$note  = '';
		try {
			if ( null === $restock && class_exists( $class ) && is_callable( [ $class, 'restores_on_status_transition' ] ) ) {
				$back = (bool) $class::restores_on_status_transition( $from, $to );
				// 這幾種狀態看不出出貨了沒有，YS CART 另外看物流進度：出貨過的不補（1.5.0）。
				if ( $back && in_array( $from, [ 'paid', 'shipping', 'abnormal' ], true ) && is_callable( [ $class, 'order_has_shipped' ] ) && true === $class::order_has_shipped( $o ) ) {
					return __( '庫存不會自動補回（這張訂單已經出貨過）；貨退回來請自己調整庫存', 'ys-mcp' );
				}
			}
			if ( class_exists( $class ) && is_callable( [ $class, 'returned_restore_note' ] ) ) {
				$note = trim( wp_strip_all_tags( (string) $class::returned_restore_note( $o, $to ) ) ); // 3.0.6：包裹退回來了沒有。
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		if ( '' !== $note ) {
			return $note;
		}
		if ( $back ) {
			return __( '補回這張訂單扣掉的庫存（YS CART 的排程處理，約一分鐘內）', 'ys-mcp' );
		}
		if ( 'abnormal' === $from ) {
			return __( '庫存不會補回（訂單異常直接改成這個狀態時）；要補回庫存，請先改回「待付款」，再改成取消', 'ys-mcp' );
		}
		return in_array( $from, self::PAID_STATUSES, true ) ? __( '庫存不會自動補回（這張訂單已經出貨）；貨退回來請自己調整庫存', 'ys-mcp' ) : '';
	}

	/**
	 * 這張訂單取消時 YS CART 會不會自動作廢發票（唯讀；1.4.9）：有啟用中的發票服務、設定開著、這張訂單有開立中的發票。
	 *
	 * @param object $o 訂單。
	 */
	private static function auto_voids_invoice( object $o ): bool {
		$registry = '\YangSheep\Ecommerce\Invoice\YSInvoiceRegistry';
		$manager  = '\YangSheep\Ecommerce\Invoice\YSInvoiceManager';
		$model    = '\YangSheep\Ecommerce\Models\YSInvoice';
		try {
			if ( ! class_exists( $registry ) || ! class_exists( $manager ) || ! class_exists( $model ) ) {
				return false;
			}
			$provider = $registry::get_active();
			if ( ! $provider || empty( $manager::get_settings()['auto_void_on_cancel'] ) ) {
				return false;
			}
			if ( is_callable( [ $registry, 'unsupported_auto_actions' ] ) && in_array( 'void', (array) $registry::unsupported_auto_actions( $provider ), true ) ) {
				return false; // 這家發票服務不支援自動作廢。
			}
			return ! empty( $model::find_active_for_order( (int) ( $o->id ?? 0 ) ) );
		} catch ( \Throwable $e ) {
			return false;
		}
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
			$out[] = YSCartEnv::awaiting_collection( $o )
				? __( '這張訂單已經在處理或已出貨（取貨時才付款）：收件資料改了可能和已建立的物流單、已開的發票不一致，物流單與發票不會自動跟著改。', 'ys-mcp' )
				: __( '這張訂單已付款或已出貨：收件資料改了可能和已建立的物流單、已開的發票不一致，物流單與發票不會自動跟著改。', 'ys-mcp' );
		}
		$contact = self::contact_fields_in( $changes );
		if ( [] !== $contact ) {
			$out[] = sprintf( /* translators: %s: 欄位名清單 */ __( '這次改的是聯絡資料（%s）：之後的訂單通知信、付款提醒、物流與取貨通知會寄到新的收件人、email 或電話；請確認是顧客本人要求，不是冒用。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $contact ) );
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
			'summary'  => sprintf( /* translators: 1: 訂單編號 2: 欄位數 */ __( '修改訂單 %1$s 的帳單或收件資料（%2$s 個欄位）', 'ys-mcp' ), (string) ( $o->order_number ?? '' ), count( $plan['changes'] ) ),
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
		$paid  = YSCartEnv::awaiting_collection( $o ) ? __( '還沒收到錢', 'ys-mcp' ) : ( self::has_payment_record( $o ) ? __( '有付款紀錄', 'ys-mcp' ) : __( '沒有付款紀錄', 'ys-mcp' ) );
		$track = trim( (string) ( $o->tracking_number ?? '' ) );
		$text  = '' !== $track
			/* translators: 1: 訂單編號 2: 訂單 ID 3: 狀態 4: 付款情形 5: 追蹤號 */
			? __( '%1$s（#%2$s，%3$s，%4$s，追蹤號 %5$s）', 'ys-mcp' )
			/* translators: 1: 訂單編號 2: 訂單 ID 3: 狀態 4: 付款情形 */
			: __( '%1$s（#%2$s，%3$s，%4$s）', 'ys-mcp' );
		$rows  = [
			[ 'label' => __( '訂單', 'ys-mcp' ), 'value' => sprintf( $text, (string) ( $o->order_number ?? '' ), (int) ( $o->id ?? 0 ), YSCartEnv::order_status_label( $o ), $paid, $track ) ],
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
			if ( YSCartMaskedInput::is_customer_mask( $changes[ $name ], $old[ $name ] ?? '' ) ) {
				return YSCartMaskedInput::customer_error( (string) $name, 'kind=order、section=address、id=' . (int) $o->id );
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
	 * 1.4.9：貨到付款、門市自取付款的訂單，YS CART 3.0.2.1.1 起「處理中」寄的是「貨到付款訂單成立」，待付款、等候付款不寄顧客信。
	 *
	 * @param string      $to 目標狀態。
	 * @param object|null $o  訂單。
	 * @return array<int, array{key:string, label:string, enabled:bool}>
	 */
	public static function emails_for( string $to, ?object $o = null ): array {
		$out  = [];
		$mgr  = '\YangSheep\Ecommerce\Email\YSEmailManager';
		$list = self::EMAILS[ $to ] ?? [];
		if ( null !== $o && YSCartEnv::is_deferred( $o ) && class_exists( $mgr ) && method_exists( $mgr, 'deferred_payment_method' ) ) {
			unset( $list['order_pending'], $list['order_offline_payment'] );
			if ( isset( $list['order_paid'] ) ) {
				unset( $list['order_paid'] );
				$list = [ 'order_cod_placed' => '顧客：貨到付款訂單成立' ] + $list;
			}
		}
		if ( isset( $list['admin_new_order'] ) && self::skips_admin_mail( $to, $o ) ) {
			unset( $list['admin_new_order'] );
		}
		$names = self::email_labels();
		foreach ( $list as $key => $label ) {
			$enabled = true;
			if ( class_exists( $mgr ) && method_exists( $mgr, 'is_template_enabled' ) ) {
				try {
					$enabled = (bool) $mgr::is_template_enabled( $key );
				} catch ( \Throwable $e ) {
					$enabled = true;
				}
			}
			$out[] = [
				'key'     => $key,
				'label'   => $names[ $key ] ?? $label,
				'enabled' => $enabled,
			];
		}
		return $out;
	}

	/**
	 * YS CART 3.0.6 起，給店家的「新訂單」信一張訂單只寄一次，改回「待付款」也不寄（1.5.0）。寄過沒有看它的寄信紀錄。
	 *
	 * @param string      $to 目標狀態。
	 * @param object|null $o  訂單。
	 */
	private static function skips_admin_mail( string $to, ?object $o ): bool {
		$mgr = '\YangSheep\Ecommerce\Email\YSEmailManager';
		$log = '\YangSheep\Ecommerce\Email\YSEmailLog';
		if ( null === $o || ! class_exists( $mgr ) || ! method_exists( $mgr, 'is_return_to_pending' ) ) {
			return false;
		}
		if ( 'pending' === $to ) {
			return true;
		}
		try {
			return is_callable( [ $log, 'get_list' ] ) && (int) ( $log::get_list( [ 'email_key' => 'admin_new_order', 'order_id' => (int) ( $o->id ?? 0 ), 'status' => 'sent', 'per_page' => 1 ] )['total'] ?? 0 ) > 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * 狀態改變後 YS CART 與 add-on 會做的事（依設定、啟用中的 add-on 與訂單現在的狀態）。
	 * 1.4.9：照訂單從哪個狀態來——付款完成那一套只有從還沒付款的狀態進來才跑；庫存只有出貨前才補回。
	 *
	 * @param string    $to      目標狀態。
	 * @param object    $o       訂單。
	 * @param bool|null $restock 會不會補回庫存（移到垃圾桶時 YS CART 另外判斷；null＝照一般改狀態）。
	 * @return string[]
	 */
	public static function actions_for( string $to, object $o, ?bool $restock = null ): array {
		$from = (string) ( $o->status ?? '' );
		if ( in_array( $to, self::CLOSING, true ) ) {
			return self::closing_effects( $from, $to, defined( 'YS_AFF_VERSION' ), self::auto_voids_invoice( $o ), self::stock_effect( $o, $to, $restock ) );
		}
		if ( in_array( $to, self::PAID_STATUSES, true ) ) {
			return self::paid_effects_for( $from, $to, self::effects_env( $o, $to ) );
		}
		$back = self::revival_check( $o, $to )['message'];
		return '' !== $back ? [ $back ] : [];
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
		$was = (string) ( self::fresh( $id )->status ?? '' );
		$res = YSCartRest::call( $method, sprintf( $route, $id ), $params );
		if ( ! $res['ok'] ) {
			$now = self::fresh( $id );
			return YSCartOrderGuard::rest_asks( $res, $what, $now ) ?? ( in_array( $what, [ self::TRASH, self::PURGE ], true ) ? YSCartOrderGuard::rest_refused( $res, $what, $was, $now ) : null ) ?? YSCartRest::error( $res, $what );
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
