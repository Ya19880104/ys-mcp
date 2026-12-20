<?php
/**
 * yscart 報表、日誌、訂閱（v0.2 W2；全部唯讀）
 *
 * - 報表：YS CART 後台報表頁用的資料集服務 YSReportDatasetService::get（Services/Reports/YSReportDatasetService.php:39）。
 * - 系統日誌：ys_ec_logs（後台「系統日誌」頁讀同一張表）；唯讀 SELECT，不回 context 欄（可能含個資或秘密）。
 * - 寄信紀錄：YSEmailLog::get_list（Email/YSEmailLog.php:56），收件人遮蔽。
 * - 訂閱：YSSubscription::get_list（Models/YSSubscription.php:3176）、find（:278）。取消、跳過、改排程、換卡、手動續扣不提供
 *   （決定之後的自動扣款，屬動錢相鄰）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartReportTools {

	/** 報表種類（YSReportDatasetService::BUILDERS 的鍵）。 */
	public const REPORTS = [ 'analytics', 'sources', 'sales', 'products', 'inventory', 'customers', 'subscriptions', 'promotions', 'profit' ];

	/** 訂閱回傳欄位（不含卡片、金流客戶代碼、鎖）。 */
	private const SUB_FIELDS = [ 'id', 'customer_id', 'product_id', 'variant_id', 'status', 'product_title', 'variant_label', 'quantity', 'amount', 'next_amount', 'currency', 'billing_period', 'billing_interval', 'trial_end_date', 'start_date', 'end_date', 'next_payment_date', 'gateway_id', 'retry_count', 'max_retries', 'grace_end_date', 'suspended_at', 'initial_order_id', 'coupon_id', 'cancelled_at', 'renewal_shipping_total', 'schedule_authority', 'created_at', 'updated_at' ];

	/* ───────────── 權限 ───────────── */

	/**
	 * 報表頁權限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_reports( $input = null ) {
		unset( $input );
		return YSCartEnv::can( 'ys-ec-reports', '讀取報表' );
	}

	/**
	 * 系統日誌權限（商店設定頁）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_logs( $input = null ) {
		unset( $input );
		return YSCartEnv::can( 'ys-ec-logs', '讀取系統日誌' );
	}

	/**
	 * 寄信紀錄權限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_email_logs( $input = null ) {
		unset( $input );
		return YSCartEnv::can( 'ys-ec-emails', '讀取寄信紀錄' );
	}

	/**
	 * 訂閱權限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_subscriptions( $input = null ) {
		unset( $input );
		return YSCartEnv::can( 'ys-ec-subscriptions', '讀取訂閱' );
	}

	/* ───────────── 報表 ───────────── */

	/**
	 * 報表資料集。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function report( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$tab   = (string) ( $input['report'] ?? 'sales' );
		$svc   = '\YangSheep\Ecommerce\Services\Reports\YSReportDatasetService';
		if ( ! class_exists( $svc ) ) {
			return new \WP_Error( 'ys_mcp_yscart_unavailable', '這個版本的 YS CART 沒有報表資料集服務。' );
		}
		$supported = method_exists( $svc, 'supported_tabs' ) ? (array) $svc::supported_tabs() : self::REPORTS;
		if ( ! in_array( $tab, $supported, true ) ) {
			return new \WP_Error( 'ys_mcp_invalid_input', 'report 只能是 ' . implode( '、', $supported ) . '。' );
		}
		foreach ( [ 'date_from', 'date_to' ] as $k ) {
			if ( isset( $input[ $k ] ) && '' !== $input[ $k ] && ! YSCartEnv::valid_date( (string) $input[ $k ] ) ) {
				return new \WP_Error( 'ys_mcp_invalid_input', "{$k} 要是 YYYY-MM-DD。" );
			}
		}
		$filters = array_intersect_key( $input, array_flip( [ 'date_from', 'date_to', 'group_by', 'sort_by', 'top_n', 'paid_only', 'credit_as_discount' ] ) );
		try {
			$data = $svc::get( $tab, $filters );
		} catch ( \Throwable $e ) {
			// 例外原文只寫 error_log，回給 AI 的是固定文字（同自訂物流的 read_exception）。
			return \YangSheep\MCP\Security\YSErrorSanitizer::from_exception( 'ys_mcp_yscart_unavailable', 'YS CART 產生報表時發生錯誤，詳細內容只記在伺服器的錯誤紀錄（error_log），不回給 AI；請網站管理員到 YS CART 後台的報表頁確認。', 'yscart 報表 ' . $tab, $e );
		}
		return [
			'report' => $tab,
			'data'   => YSCartAddonTools::clean( $data, ! empty( $input['include_pii'] ) ),
			'note'   => '金額是 YS CART 報表的計算結果（paid_only 預設只算已付款）。顧客姓名、Email 預設遮蔽。',
		];
	}

	/* ───────────── 日誌 ───────────── */

	/**
	 * 系統日誌（不回 context）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function logs( $input = null ) {
		global $wpdb;
		$input          = is_array( $input ) ? $input : [];
		[ $page, $per ] = YSCartEnv::paging( $input, 100 );
		$where          = [];
		$values         = [];
		foreach ( [ 'level', 'channel' ] as $k ) {
			$v = sanitize_key( (string) ( $input[ $k ] ?? '' ) );
			if ( '' !== $v ) {
				$where[]  = "{$k} = %s";
				$values[] = $v;
			}
		}
		if ( ! empty( $input['order_id'] ) ) {
			$where[]  = 'order_id = %d';
			$values[] = (int) $input['order_id'];
		}
		if ( '' !== trim( (string) ( $input['search'] ?? '' ) ) ) {
			$where[]  = 'message LIKE %s';
			$values[] = '%' . $wpdb->esc_like( mb_substr( trim( (string) $input['search'] ), 0, 100 ) ) . '%';
		}
		foreach ( [ 'date_from' => '>=', 'date_to' => '<=' ] as $k => $op ) {
			$d = (string) ( $input[ $k ] ?? '' );
			if ( YSCartEnv::valid_date( $d ) ) {
				$where[]  = "created_at {$op} %s";
				$values[] = $d . ( '>=' === $op ? ' 00:00:00' : ' 23:59:59' );
			}
		}
		$table = $wpdb->prefix . 'ys_ec_logs';
		$sql   = "SELECT id, level, channel, message, order_id, subscription_id, user_id, created_at FROM {$table}"
			. ( [] !== $where ? ' WHERE ' . implode( ' AND ', $where ) : '' ) . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		$values[] = $per;
		$values[] = ( $page - 1 ) * $per;
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$values ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$items    = [];
		foreach ( $rows as $r ) {
			$items[] = [
				'id'              => (int) $r['id'],
				'level'           => (string) $r['level'],
				'channel'         => (string) $r['channel'],
				'message'         => self::scrub( (string) $r['message'] ),
				'order_id'        => null !== $r['order_id'] ? (int) $r['order_id'] : null,
				'subscription_id' => null !== $r['subscription_id'] ? (int) $r['subscription_id'] : null,
				'user_id'         => null !== $r['user_id'] ? (int) $r['user_id'] : null,
				'created_at'      => (string) $r['created_at'],
			];
		}
		return [
			'items' => $items,
			'page'  => $page,
			'note'  => '不回 context 欄；訊息裡的 Email 與長串數字已遮蔽。',
		];
	}

	/**
	 * 寄信紀錄（收件人遮蔽）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function email_logs( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$cls   = '\YangSheep\Ecommerce\Email\YSEmailLog';
		if ( ! class_exists( $cls ) ) {
			return new \WP_Error( 'ys_mcp_yscart_unavailable', '這個版本的 YS CART 沒有寄信紀錄。' );
		}
		[ $page, $per ] = YSCartEnv::paging( $input, 100 );
		$args = [
			'per_page' => $per,
			'page'     => $page,
		];
		foreach ( [ 'email_key', 'status' ] as $k ) {
			if ( '' !== (string) ( $input[ $k ] ?? '' ) ) {
				$args[ $k ] = sanitize_key( (string) $input[ $k ] );
			}
		}
		foreach ( [ 'order_id', 'subscription_id' ] as $k ) {
			if ( ! empty( $input[ $k ] ) ) {
				$args[ $k ] = (int) $input[ $k ];
			}
		}
		foreach ( [ 'date_from', 'date_to' ] as $k ) {
			if ( YSCartEnv::valid_date( (string) ( $input[ $k ] ?? '' ) ) ) {
				$args[ $k ] = (string) $input[ $k ];
			}
		}
		$res   = $cls::get_list( $args );
		$items = [];
		foreach ( (array) ( $res['items'] ?? [] ) as $r ) {
			$r       = (array) $r;
			$items[] = [
				'id'              => (int) ( $r['id'] ?? 0 ),
				'email_key'       => (string) ( $r['email_key'] ?? '' ),
				'recipient'       => YSCartEnv::mask_email( $r['recipient'] ?? '' ),
				'subject'         => mb_substr( (string) ( $r['subject'] ?? '' ), 0, 200 ),
				'status'          => (string) ( $r['status'] ?? '' ),
				'error_message'   => self::scrub( mb_substr( (string) ( $r['error_message'] ?? '' ), 0, 300 ) ),
				'order_id'        => isset( $r['order_id'] ) ? (int) $r['order_id'] : null,
				'subscription_id' => isset( $r['subscription_id'] ) ? (int) $r['subscription_id'] : null,
				'created_at'      => self::email_log_time( $r ),
			];
		}
		return [
			'items' => $items,
			'total' => (int) ( $res['total'] ?? 0 ),
			'pages' => (int) ( $res['pages'] ?? 0 ),
		];
	}

	/**
	 * 寄信紀錄的建立時間，用網站時區寫出。
	 *
	 * YS CART 3.0.6 起每一列多帶 ys_created_ts（絕對時間戳），日期篩選也照網站時區的當天算；
	 * created_at 是資料庫連線時區的原字串，兩者時區不同時會跟篩選條件對不上，所以有 ys_created_ts 就用它換成網站時間。
	 * 沒有（YS CART 3.0.5 以前）照舊回原字串。
	 *
	 * @param array $r 一列寄信紀錄。
	 * @return string
	 */
	public static function email_log_time( array $r ): string {
		$ts = $r['ys_created_ts'] ?? null;
		if ( is_numeric( $ts ) && (int) $ts > 0 ) {
			$out = wp_date( 'Y-m-d H:i:s', (int) $ts );
			if ( is_string( $out ) && '' !== $out ) {
				return $out;
			}
		}
		return (string) ( $r['created_at'] ?? '' );
	}

	/* ───────────── 訂閱 ───────────── */

	/**
	 * 訂閱列表。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function subscriptions( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$cls   = '\YangSheep\Ecommerce\Models\YSSubscription';
		if ( ! class_exists( $cls ) || ! method_exists( $cls, 'get_list' ) ) {
			return new \WP_Error( 'ys_mcp_yscart_unavailable', '這個版本的 YS CART 沒有訂閱。' );
		}
		[ $page, $per ] = YSCartEnv::paging( $input, 100 );
		$args = [
			'status'      => sanitize_key( (string) ( $input['status'] ?? '' ) ),
			'customer_id' => (int) ( $input['customer_id'] ?? 0 ),
			'search'      => mb_substr( trim( (string) ( $input['search'] ?? '' ) ), 0, 100 ),
			'orderby'     => in_array( (string) ( $input['orderby'] ?? 'id' ), [ 'id', 'status', 'amount', 'billing_period', 'next_payment_date', 'created_at' ], true ) ? (string) ( $input['orderby'] ?? 'id' ) : 'id',
			'order'       => 'asc' === strtolower( (string) ( $input['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC',
			'per_page'    => $per,
			'page'        => $page,
		];
		$res   = $cls::get_list( $args );
		$items = [];
		foreach ( (array) ( $res['items'] ?? [] ) as $row ) {
			$items[] = self::sub_payload( $row );
		}
		return [
			'items' => $items,
			'total' => (int) ( $res['total'] ?? 0 ),
			'pages' => (int) ( $res['pages'] ?? 0 ),
			'note'  => '唯讀。取消、跳過、改排程、換卡、手動續扣不提供（會改變之後的自動扣款），請店家在後台處理。',
		];
	}

	/**
	 * 一筆訂閱。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function subscription( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$cls   = '\YangSheep\Ecommerce\Models\YSSubscription';
		$id    = (int) ( $input['subscription_id'] ?? 0 );
		$row   = $id > 0 && class_exists( $cls ) ? $cls::find( $id ) : null;
		if ( ! is_object( $row ) ) {
			return new \WP_Error( 'ys_mcp_yscart_not_found', '找不到這筆訂閱。' );
		}
		$out         = self::sub_payload( $row );
		$out['note'] = '唯讀。續扣訂單用 yscart-orders-list 查（initial_order_id 是第一張訂單）。';
		return $out;
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 訂閱資料（只取安全欄位）。
	 *
	 * @param object|array<string, mixed> $row 資料列。
	 * @return array<string, mixed>
	 */
	private static function sub_payload( $row ): array {
		$row = (array) $row;
		$out = [];
		foreach ( self::SUB_FIELDS as $k ) {
			if ( array_key_exists( $k, $row ) ) {
				$out[ $k ] = in_array( $k, [ 'amount', 'next_amount', 'renewal_shipping_total' ], true ) ? YSCartEnv::money( $row[ $k ] ) : $row[ $k ];
			}
		}
		return $out;
	}

	/**
	 * 訊息裡的 Email 與長串數字遮蔽。
	 *
	 * @param string $text 文字。
	 */
	private static function scrub( string $text ): string {
		$text = (string) preg_replace_callback( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', static fn( $m ) => YSCartEnv::mask_email( $m[0] ), $text );
		return (string) preg_replace_callback( '/\b09\d{8}\b|\d{12,}/', static fn( $m ) => str_repeat( '•', strlen( $m[0] ) - 4 ) . substr( $m[0], -4 ), $text );
	}
}
