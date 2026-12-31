<?php
/**
 * woocommerce 工具包：訂單（列、讀、筆記、改狀態、退款紀錄）
 *
 * 一律 HPOS 相容：wc_get_orders()、wc_get_order()、$order->get_*()、add_order_note()、update_status()、wc_create_refund()。
 * 不用 get_post_meta()、WP_Query 或直查 posts／wc_orders。
 *
 * 退款：refund_payment 固定 false——只在 WooCommerce 記一筆退款，不呼叫金流退錢；
 * 工具輸入沒有這個參數，AI 改不了。真的要退錢由人到金流後台或 WC 訂單頁操作。
 *
 * @package YangSheep\MCP\Tools\WooCommerce
 */

namespace YangSheep\MCP\Tools\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class YSWooOrderTools {

	/** 不能用 order-status-update 轉過去的狀態（refunded 走退款工具；trash／草稿不開放）。 */
	private const FORBIDDEN_TARGETS = [ 'refunded', 'trash', 'checkout-draft', 'draft', 'auto-draft' ];

	/** 筆記上限（字）。 */
	public const MAX_NOTE = 2000;

	/** 退款原因上限（字）。 */
	private const MAX_REASON = 500;

	/** 清單的個資遮蔽：一筆訂單的顧客摘要。 */
	private static function masked_customer( \WC_Order $order ): array {
		return [
			'name'  => YSWooHelper::mask_name( $order->get_billing_first_name(), $order->get_billing_last_name() ),
			'email' => YSWooHelper::mask_email( $order->get_billing_email() ),
			'phone' => YSWooHelper::mask_phone( $order->get_billing_phone() ),
		];
	}

	/**
	 * 狀態代稱正規化（去掉 wc- 前綴、轉小寫）。
	 *
	 * @param string $status 狀態。
	 */
	public static function bare_status( string $status ): string {
		$status = strtolower( trim( $status ) );
		return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}

	/**
	 * 可不可以用 order-status-update 轉成這個狀態。
	 *
	 * @param string $status 目標狀態。
	 */
	public static function status_target_allowed( string $status ): bool {
		$status = self::bare_status( $status );
		if ( '' === $status || in_array( $status, self::FORBIDDEN_TARGETS, true ) ) {
			return false;
		}
		return array_key_exists( 'wc-' . $status, wc_get_order_statuses() );
	}

	/**
	 * 高風險轉換：已退款或已取消的訂單轉回處理中或完成（會重新觸發寄信、庫存、會員權限）。
	 *
	 * @param string $from 目前狀態。
	 * @param string $to   目標狀態。
	 */
	public static function is_risky_transition( string $from, string $to ): bool {
		return in_array( self::bare_status( $from ), [ 'refunded', 'cancelled' ], true )
			&& in_array( self::bare_status( $to ), [ 'processing', 'completed' ], true );
	}

	/**
	 * 這個狀態轉換會觸發的 WooCommerce 信件（看 WC_Email 掛在轉換通知 hook 上的 trigger）。
	 *
	 * @param string $from 目前狀態。
	 * @param string $to   目標狀態。
	 * @return array<int, array<string, mixed>>
	 */
	public static function transition_emails( string $from, string $to ): array {
		global $wp_filter;
		if ( ! function_exists( 'WC' ) ) {
			return [];
		}
		WC()->mailer()->get_emails(); // 確保各信件類別已建立並掛好 hook。
		$from  = self::bare_status( $from );
		$to    = self::bare_status( $to );
		$hooks = [ "woocommerce_order_status_{$from}_to_{$to}_notification", "woocommerce_order_status_{$to}_notification" ];
		$out   = [];
		foreach ( $hooks as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn = $callback['function'] ?? null;
					if ( is_array( $fn ) && ( $fn[0] ?? null ) instanceof \WC_Email ) {
						$email            = $fn[0];
						$out[ $email->id ] = [
							'id'          => $email->id,
							'title'       => $email->get_title(),
							'enabled'     => $email->is_enabled(),
							'to_customer' => $email->is_customer_email(),
						];
					}
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * 改成這個狀態時會被呼叫的回呼來源（外掛名稱）：看掛在 woocommerce_order_status_{to}、
	 * woocommerce_order_status_{from}_to_{to}、woocommerce_order_status_changed 上的回呼。
	 * 只讀 $wp_filter 與回呼所在的檔案，不執行任何回呼。找不到所屬外掛時用回呼字串。
	 * 外部金流、物流、發票外掛常掛在這幾個 hook 上（請款、建物流單、開發票），核准頁要讓管理員看到。
	 *
	 * @param string $from 目前狀態。
	 * @param string $to   目標狀態。
	 * @return array<int, array{source: string, hooks: string[], callbacks: int}> 依來源分組；WooCommerce 自己排最後。
	 */
	public static function status_hook_sources( string $from, string $to ): array {
		global $wp_filter;
		$from    = self::bare_status( $from );
		$to      = self::bare_status( $to );
		$hooks   = [ "woocommerce_order_status_{$to}", "woocommerce_order_status_{$from}_to_{$to}", 'woocommerce_order_status_changed' ];
		$sources = [];
		foreach ( $hooks as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( (array) $callbacks as $callback ) {
					$source = self::callback_source( $callback['function'] ?? null );
					if ( ! isset( $sources[ $source ] ) ) {
						$sources[ $source ] = [
							'source'    => $source,
							'hooks'     => [],
							'callbacks' => 0,
						];
					}
					$sources[ $source ]['hooks'][ $hook ] = $hook;
					++$sources[ $source ]['callbacks'];
				}
			}
		}
		$out = [];
		foreach ( $sources as $row ) {
			$row['hooks'] = array_values( $row['hooks'] );
			$out[]        = $row;
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				$wa = 'WooCommerce' === $a['source'] ? 1 : 0;
				$wb = 'WooCommerce' === $b['source'] ? 1 : 0;
				return $wa <=> $wb ?: strcmp( $a['source'], $b['source'] );
			}
		);
		return $out;
	}

	/**
	 * 回呼的來源名稱：所屬外掛（外掛標頭的 Name）、mu-plugin 檔名、主題名稱、WordPress 核心；查不到時回回呼字串。
	 * 只用 Reflection 讀檔案位置，不呼叫回呼。
	 *
	 * @param mixed $fn 回呼。
	 */
	public static function callback_source( $fn ): string {
		$label = self::callback_label( $fn );
		try {
			if ( is_string( $fn ) && false !== strpos( $fn, '::' ) ) {
				$fn = explode( '::', $fn, 2 );
			}
			if ( is_array( $fn ) && 2 === count( $fn ) && ( is_object( $fn[0] ) || is_string( $fn[0] ) ) && is_string( $fn[1] ) ) {
				$ref = new \ReflectionMethod( $fn[0], $fn[1] );
			} elseif ( $fn instanceof \Closure || ( is_string( $fn ) && function_exists( $fn ) ) ) {
				$ref = new \ReflectionFunction( $fn );
			} elseif ( is_object( $fn ) && method_exists( $fn, '__invoke' ) ) {
				$ref = new \ReflectionMethod( $fn, '__invoke' );
			} else {
				return $label;
			}
			$file = (string) $ref->getFileName();
		} catch ( \Throwable $e ) {
			return $label;
		}
		$owner = '' !== $file ? self::file_owner( $file ) : '';
		return '' !== $owner ? $owner : $label;
	}

	/**
	 * 回呼字串（函式名、類別::方法、Closure）。
	 *
	 * @param mixed $fn 回呼。
	 */
	private static function callback_label( $fn ): string {
		if ( is_string( $fn ) ) {
			return $fn;
		}
		if ( is_array( $fn ) && 2 === count( $fn ) ) {
			$class = is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0];
			return $class . '::' . ( is_string( $fn[1] ) ? $fn[1] : '?' );
		}
		if ( $fn instanceof \Closure ) {
			return 'Closure';
		}
		return is_object( $fn ) ? get_class( $fn ) : __( '（無法辨識的回呼）', 'ys-mcp' );
	}

	/**
	 * 檔案屬於哪個外掛、mu-plugin、主題或 WordPress 核心；都不是回空字串。
	 *
	 * @param string $file 檔案絕對路徑。
	 */
	private static function file_owner( string $file ): string {
		$file    = wp_normalize_path( $file );
		$plugins = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		if ( 0 === strpos( $file, $plugins ) ) {
			$relative = substr( $file, strlen( $plugins ) );
			$folder   = (string) strtok( $relative, '/' );
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $basename => $data ) {
				if ( $basename === $relative || 0 === strpos( (string) $basename, $folder . '/' ) ) {
					$name = trim( (string) ( $data['Name'] ?? '' ) );
					return '' !== $name ? $name : $folder;
				}
			}
			return $folder;
		}
		$mu = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
		if ( 0 === strpos( $file, $mu ) ) {
			return sprintf( /* translators: %s: 檔名 */ __( 'mu-plugin：%s', 'ys-mcp' ), (string) strtok( substr( $file, strlen( $mu ) ), '/' ) );
		}
		$themes = trailingslashit( wp_normalize_path( get_theme_root() ) );
		if ( 0 === strpos( $file, $themes ) ) {
			$slug  = (string) strtok( substr( $file, strlen( $themes ) ), '/' );
			$theme = wp_get_theme( $slug );
			return sprintf( /* translators: %s: 主題名稱 */ __( '主題：%s', 'ys-mcp' ), $theme->exists() ? (string) $theme->get( 'Name' ) : $slug );
		}
		if ( 0 === strpos( $file, trailingslashit( wp_normalize_path( ABSPATH . WPINC ) ) ) ) {
			return __( 'WordPress 核心', 'ys-mcp' );
		}
		return '';
	}

	/* ───────────── 讀取 ───────────── */

	/**
	 * orders-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_orders( $input = null ) {
		[ $page, $per_page ] = YSWooHelper::paging( $input );
		$args                = [
			'type'     => 'shop_order',
			'paginate' => true,
			'limit'    => $per_page,
			'paged'    => $page,
			'orderby'  => in_array( YSWooHelper::str_arg( $input, 'orderby' ), [ 'date', 'id', 'modified', 'total' ], true ) ? YSWooHelper::str_arg( $input, 'orderby' ) : 'date',
			'order'    => 'asc' === strtolower( YSWooHelper::str_arg( $input, 'order' ) ) ? 'ASC' : 'DESC',
		];
		$statuses = [];
		foreach ( (array) ( is_array( $input ) ? ( $input['status'] ?? [] ) : [] ) as $status ) {
			$status = is_string( $status ) ? self::bare_status( $status ) : '';
			if ( array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ) {
				$statuses[] = 'wc-' . $status;
			}
		}
		$args['status'] = [] !== $statuses ? $statuses : array_values( array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft' ] ) );
		$customer_id    = YSWooHelper::int_arg( $input, 'customer_id' );
		if ( $customer_id > 0 ) {
			$args['customer_id'] = $customer_id;
		}
		$from = YSWooHelper::str_arg( $input, 'date_from' );
		$to   = YSWooHelper::str_arg( $input, 'date_to' );
		foreach ( [ 'date_from' => $from, 'date_to' => $to ] as $key => $value ) {
			if ( '' !== $value && null === YSWooHelper::ymd( $value ) ) {
				return new \WP_Error( 'ys_mcp_bad_date', $key . ' 要是 YYYY-MM-DD（網站時區）。' );
			}
		}
		if ( '' !== $from || '' !== $to ) {
			$args['date_created'] = ( '' !== $from ? $from : '1970-01-01' ) . '...' . ( '' !== $to ? $to : '2999-12-31' );
		}
		$search = YSWooHelper::str_arg( $input, 'search' );
		if ( '' !== $search ) {
			// wc_order_search() 兩種儲存方式都支援（HPOS 用 OrdersTableSearchQuery），再以 post__in（HPOS 對應 id）限定。
			$ids = array_map( 'intval', (array) wc_order_search( mb_substr( $search, 0, 100 ) ) );
			if ( [] === $ids ) {
				return YSWooHelper::page_out( [], 0, $page, $per_page );
			}
			$args['post__in'] = $ids;
		}
		$result = wc_get_orders( $args );
		$items  = [];
		foreach ( (array) $result->orders as $order ) {
			if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
				continue;
			}
			$items[] = [
				'id'                   => $order->get_id(),
				'number'               => $order->get_order_number(),
				'status'               => $order->get_status(),
				'total'                => YSWooHelper::money( $order->get_total() ),
				'currency'             => $order->get_currency(),
				'date_created'         => YSWooHelper::date_out( $order->get_date_created() ),
				'customer'             => self::masked_customer( $order ),
				'items_count'          => $order->get_item_count(),
				'payment_method_title' => $order->get_payment_method_title(),
			];
		}
		return YSWooHelper::page_out( $items, (int) $result->total, $page, $per_page );
	}

	/**
	 * order-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_order( $input = null ) {
		$order = YSWooPermission::resolve_order( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$pii   = YSWooHelper::bool_arg( $input, 'include_pii' );
		$items = [];
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$items[] = [
				'item_id'         => (int) $item_id,
				'name'            => $item->get_name(),
				'product_id'      => $item->get_product_id(),
				'variation_id'    => $item->get_variation_id(),
				'sku'             => $product instanceof \WC_Product ? $product->get_sku() : '',
				'quantity'        => $item->get_quantity(),
				'subtotal'        => YSWooHelper::money( $item->get_subtotal() ),
				'total'           => YSWooHelper::money( $item->get_total() ),
				'total_tax'       => YSWooHelper::money( $item->get_total_tax() ),
				'taxes'           => array_map( [ YSWooHelper::class, 'money' ], (array) ( $item->get_taxes()['total'] ?? [] ) ),
				'refunded_qty'    => abs( (int) $order->get_qty_refunded_for_item( $item_id ) ),
				'refunded_total'  => YSWooHelper::money( $order->get_total_refunded_for_item( $item_id ) ),
			];
		}
		$shipping = [];
		foreach ( $order->get_items( 'shipping' ) as $item_id => $item ) {
			$shipping[] = [
				'item_id'      => (int) $item_id,
				'method_id'    => $item instanceof \WC_Order_Item_Shipping ? $item->get_method_id() : '',
				'method_title' => $item->get_name(),
				'total'        => YSWooHelper::money( $item instanceof \WC_Order_Item_Shipping ? $item->get_total() : 0 ),
			];
		}
		$fees = [];
		foreach ( $order->get_items( 'fee' ) as $item_id => $item ) {
			$fees[] = [
				'item_id' => (int) $item_id,
				'name'    => $item->get_name(),
				'total'   => YSWooHelper::money( $item instanceof \WC_Order_Item_Fee ? $item->get_total() : 0 ),
			];
		}
		$refunds = [];
		foreach ( $order->get_refunds() as $refund ) {
			$refunds[] = [
				'id'               => $refund->get_id(),
				'amount'           => YSWooHelper::money( $refund->get_amount() ),
				'reason'           => $refund->get_reason(),
				'date_created'     => YSWooHelper::date_out( $refund->get_date_created() ),
				'refunded_payment' => (bool) $refund->get_refunded_payment(),
			];
		}
		$current = $order->get_status();
		$next    = [];
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$status = self::bare_status( (string) $key );
			if ( $status === $current || ! self::status_target_allowed( $status ) ) {
				continue;
			}
			$next[] = [
				'status' => $status,
				'label'  => $label,
				'risky'  => self::is_risky_transition( $current, $status ),
				'emails' => self::transition_emails( $current, $status ),
			];
		}

		$out = [
			'id'                      => $order->get_id(),
			'number'                  => $order->get_order_number(),
			'status'                  => $current,
			'currency'                => $order->get_currency(),
			'prices_include_tax'      => $order->get_prices_include_tax(),
			'subtotal'                => YSWooHelper::money( $order->get_subtotal() ),
			'discount_total'          => YSWooHelper::money( $order->get_discount_total() ),
			'shipping_total'          => YSWooHelper::money( $order->get_shipping_total() ),
			'total_tax'               => YSWooHelper::money( $order->get_total_tax() ),
			'total'                   => YSWooHelper::money( $order->get_total() ),
			'total_refunded'          => YSWooHelper::money( $order->get_total_refunded() ),
			'remaining_refund_amount' => YSWooHelper::money( $order->get_remaining_refund_amount() ),
			'items'                   => $items,
			'shipping_lines'          => $shipping,
			'fee_lines'               => $fees,
			'coupon_codes'            => $order->get_coupon_codes(),
			'payment_method'          => $order->get_payment_method(),
			'payment_method_title'    => $order->get_payment_method_title(),
			'transaction_id'          => $order->get_transaction_id(),
			'customer_id'             => $order->get_customer_id(),
			'customer'                => self::masked_customer( $order ),
			'has_customer_note'       => '' !== trim( $order->get_customer_note() ),
			'date_created'            => YSWooHelper::date_out( $order->get_date_created() ),
			'date_paid'               => YSWooHelper::date_out( $order->get_date_paid() ),
			'date_completed'          => YSWooHelper::date_out( $order->get_date_completed() ),
			'date_modified'           => YSWooHelper::date_out( $order->get_date_modified() ),
			'refunds'                 => $refunds,
			'next_statuses'           => $next,
			'pii_included'            => $pii,
		];
		if ( $pii ) {
			$out['billing']       = $order->get_address( 'billing' );
			$out['shipping']      = $order->get_address( 'shipping' );
			$out['customer_note'] = $order->get_customer_note();
		}
		return $out;
	}

	/**
	 * order-notes-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_notes( $input = null ) {
		$order = YSWooPermission::resolve_order( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$type  = YSWooHelper::str_arg( $input, 'type', 'any' );
		$args  = [ 'order_id' => $order->get_id() ];
		if ( in_array( $type, [ 'customer', 'internal' ], true ) ) {
			$args['type'] = $type;
		}
		$notes = [];
		foreach ( wc_get_order_notes( $args ) as $note ) {
			$notes[] = [
				'id'            => (int) $note->id,
				'date_created'  => YSWooHelper::date_out( $note->date_created ),
				'content'       => wp_strip_all_tags( (string) $note->content ),
				'customer_note' => (bool) $note->customer_note,
				'added_by'      => (string) $note->added_by,
			];
		}
		return [
			'order_id' => $order->get_id(),
			'notes'    => $notes,
		];
	}

	/* ───────────── 寫入 ───────────── */

	/**
	 * 取筆記內容（純文字、限長）。
	 *
	 * @param mixed $input 輸入。
	 * @return string|\WP_Error
	 */
	private static function note_arg( $input ) {
		$raw = is_array( $input ) && isset( $input['note'] ) && is_string( $input['note'] ) ? $input['note'] : '';
		if ( mb_strlen( $raw ) > self::MAX_NOTE ) {
			return new \WP_Error( 'ys_mcp_note_too_long', '筆記最多 ' . self::MAX_NOTE . ' 字。' );
		}
		// 0.3.0-beta.9：不安全的 HTML 拒收（顧客筆記會寄信；不靠 sanitize_textarea_field 偷偷拿掉）。
		// 0.3.0-beta.10：訂單筆記經 wp_insert_comment 存（會拿掉反斜線），原樣與拿掉反斜線後都查。
		$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_stored( $raw, '', 'note' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$note = YSWooHelper::plain_text( $raw, self::MAX_NOTE );
		if ( '' === trim( $note ) ) {
			return new \WP_Error( 'ys_mcp_note_empty', '筆記內容不能空白（只收純文字）。' );
		}
		return $note;
	}

	/**
	 * order-note-add：內部筆記（顧客看不到），前綴 [AI]。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function add_note( $input = null ) {
		$order = YSWooPermission::resolve_order( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$note = self::note_arg( $input );
		if ( is_wp_error( $note ) ) {
			return $note;
		}
		$note_id = $order->add_order_note( '[AI] ' . $note, 0, true );
		if ( ! $note_id ) {
			return new \WP_Error( 'ys_mcp_note_failed', '筆記沒有加成功。' );
		}
		return [
			'order_id'      => $order->get_id(),
			'note_id'       => (int) $note_id,
			'customer_note' => false,
		];
	}

	/**
	 * order-customer-note-add：給顧客的筆記（WooCommerce 會寄信給顧客）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function add_customer_note( $input = null ) {
		$order = YSWooPermission::resolve_order( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$note = self::note_arg( $input );
		if ( is_wp_error( $note ) ) {
			return $note;
		}
		$note_id = $order->add_order_note( $note, 1, true );
		if ( ! $note_id ) {
			return new \WP_Error( 'ys_mcp_note_failed', '筆記沒有加成功。' );
		}
		return [
			'order_id'      => $order->get_id(),
			'note_id'       => (int) $note_id,
			'customer_note' => true,
			'email'         => '已交給 WooCommerce 寄「顧客備註」信（信件設定關閉時不寄）。',
		];
	}

	/**
	 * order-status-update：expected_status 對了才改；不准轉成 refunded／trash／草稿。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_status( $input = null ) {
		$plan = self::plan_status( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$order   = $plan['order'];
		$current = $plan['from'];
		$new     = $plan['to'];
		$note    = $plan['note'];
		$emails  = self::transition_emails( $current, $new );
		$risky   = self::is_risky_transition( $current, $new );

		$order->update_status( $new, $note, true );

		$fresh = wc_get_order( $order->get_id() );
		if ( ! $fresh instanceof \WC_Order || $fresh->get_status() !== $new ) {
			return new \WP_Error( 'ys_mcp_verify_failed', '狀態沒有變成「' . $new . '」（可能被其他外掛擋下或改回）。目前是「' . ( $fresh instanceof \WC_Order ? $fresh->get_status() : '?' ) . '」。' );
		}
		return [
			'order_id'      => $fresh->get_id(),
			'from'          => $current,
			'to'            => $new,
			'risky'         => $risky,
			'emails'        => $emails,
			'date_modified' => YSWooHelper::date_out( $fresh->get_date_modified() ),
		];
	}

	/**
	 * 退款品項正規化：{ item_id: { qty, refund_total, refund_tax: { rate_id: amount } } }。
	 *
	 * @param mixed $raw 輸入。
	 * @return array<int, array{qty: int, refund_total: string, refund_tax: array<int, string>}>|\WP_Error
	 */
	public static function normalize_refund_lines( $raw ) {
		if ( ! is_array( $raw ) ) {
			return new \WP_Error( 'ys_mcp_bad_line_items', 'line_items 要是物件：{ 品項ID: { qty, refund_total, refund_tax } }。' );
		}
		$out = [];
		foreach ( $raw as $item_id => $line ) {
			if ( ! is_int( $item_id ) && ! ( is_string( $item_id ) && ctype_digit( $item_id ) ) ) {
				return new \WP_Error( 'ys_mcp_bad_line_items', 'line_items 的鍵要是訂單品項 ID（order-get 的 items[].item_id），收到「' . mb_substr( (string) $item_id, 0, 20 ) . '」。' );
			}
			if ( ! is_array( $line ) ) {
				return new \WP_Error( 'ys_mcp_bad_line_items', '品項 #' . $item_id . ' 的內容要是物件。' );
			}
			$qty = $line['qty'] ?? 0;
			if ( ! is_int( $qty ) && ! ( is_string( $qty ) && ctype_digit( $qty ) ) ) {
				return new \WP_Error( 'ys_mcp_bad_line_items', '品項 #' . $item_id . ' 的 qty 要是 0 以上的整數。' );
			}
			$total = YSWooHelper::decimal( $line['refund_total'] ?? '0' );
			if ( null === $total ) {
				return new \WP_Error( 'ys_mcp_bad_line_items', '品項 #' . $item_id . ' 的 refund_total 要是 0 以上的金額字串。' );
			}
			$taxes = [];
			foreach ( (array) ( $line['refund_tax'] ?? [] ) as $rate_id => $amount ) {
				$amount = YSWooHelper::decimal( $amount );
				if ( null === $amount || ! is_numeric( $rate_id ) ) {
					return new \WP_Error( 'ys_mcp_bad_line_items', '品項 #' . $item_id . ' 的 refund_tax 要是 { 稅率ID: 金額字串 }。' );
				}
				$taxes[ (int) $rate_id ] = $amount;
			}
			$out[ (int) $item_id ] = [
				'qty'          => (int) $qty,
				'refund_total' => $total,
				'refund_tax'   => $taxes,
			];
		}
		return $out;
	}

	/**
	 * 退款品項的合計（金額＋稅）。
	 *
	 * @param array<int, array{qty: int, refund_total: string, refund_tax: array<int, string>}> $lines 已正規化的品項。
	 */
	public static function refund_lines_total( array $lines ): string {
		$sum = 0.0;
		foreach ( $lines as $line ) {
			$sum += (float) $line['refund_total'];
			foreach ( $line['refund_tax'] as $amount ) {
				$sum += (float) $amount;
			}
		}
		return (string) round( $sum, 6 );
	}

	/**
	 * order-refund-create：只建立退款紀錄，refund_payment 固定 false（不退錢）。永遠要核准。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_refund( $input = null ) {
		$plan = self::plan_refund( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$order   = $plan['order'];
		$amount  = $plan['amount'];
		$reason  = $plan['reason'];
		$lines   = $plan['lines'];
		$restock = $plan['restock'];

		$refund = wc_create_refund(
			[
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				'reason'         => '[AI] ' . $reason,
				'line_items'     => $lines,
				'refund_payment' => false, // 不呼叫金流退錢，固定值，不由輸入決定。
				'restock_items'  => $restock,
			]
		);
		if ( is_wp_error( $refund ) ) {
			return new \WP_Error( 'ys_mcp_refund_failed', '退款紀錄沒有建立：' . $refund->get_error_message() );
		}
		if ( ! $refund instanceof \WC_Order_Refund ) {
			return new \WP_Error( 'ys_mcp_refund_failed', '退款紀錄沒有建立。' );
		}
		$fresh = wc_get_order( $order->get_id() );
		return [
			'order_id'         => $order->get_id(),
			'refund_id'        => $refund->get_id(),
			'amount'           => YSWooHelper::money( $refund->get_amount() ),
			'reason'           => $refund->get_reason(),
			'refunded_payment' => (bool) $refund->get_refunded_payment(),
			'restocked'        => $restock,
			'order_status'     => $fresh instanceof \WC_Order ? $fresh->get_status() : '',
			'total_refunded'   => $fresh instanceof \WC_Order ? YSWooHelper::money( $fresh->get_total_refunded() ) : '',
			'notice'           => '這只是 WooCommerce 裡的退款紀錄，沒有退錢給顧客。請提醒使用者到金流後台（或 WooCommerce 訂單頁用金流退款按鈕）實際退款。',
		];
	}

	/* ───────────── 核准前驗證與核准單預覽 ───────────── */

	/**
	 * order-customer-note-add 的核准前驗證：訂單存在、筆記是非空白純文字且不超過上限。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_customer_note( $input = null ) {
		$order = YSWooPermission::resolve_order( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$note = self::note_arg( $input );
		return is_wp_error( $note ) ? $note : true;
	}

	/**
	 * order-status-update 的核准前驗證（update_status 自己也會再驗）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_status( $input = null ) {
		$plan = self::plan_status( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * order-status-update 的核准單預覽：狀態轉換、這個轉換會寄出的信（只列啟用中的）、高風險轉換標紅（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_status( $input = null ) {
		$plan = self::plan_status( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$order    = $plan['order'];
		$names    = wc_get_order_statuses();
		$label    = static fn( string $s ): string => sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), $names[ 'wc-' . $s ] ?? $s, $s );
		$emails   = self::transition_emails( $plan['from'], $plan['to'] );
		$on       = array_values( array_filter( $emails, static fn( array $e ): bool => ! empty( $e['enabled'] ) ) );
		$rows     = [
			[ 'label' => __( '訂單', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 訂單編號 2: ID 3: 金額 4: 幣別 */ __( '#%1$s（ID %2$s），金額 %3$s %4$s', 'ys-mcp' ), $order->get_order_number(), $order->get_id(), YSWooHelper::money( $order->get_total() ), $order->get_currency() ) ],
			[ 'label' => __( '狀態', 'ys-mcp' ), 'value' => $label( $plan['from'] ) . ' → ' . $label( $plan['to'] ), 'tone' => self::is_risky_transition( $plan['from'], $plan['to'] ) ? 'danger' : 'warning' ],
			[ 'label' => __( '訂單備註', 'ys-mcp' ), 'value' => $plan['note'] ],
		];
		$mail_lines = [];
		foreach ( $on as $email ) {
			$mail_lines[] = sprintf( ! empty( $email['to_customer'] ) ? /* translators: %s: 信件名稱 */ __( '%s（寄給顧客）', 'ys-mcp' ) : /* translators: %s: 信件名稱 */ __( '%s（寄給管理員）', 'ys-mcp' ), $email['title'] );
		}
		$rows[]   = [ 'label' => __( '會寄出的信', 'ys-mcp' ), 'value' => [] !== $mail_lines ? implode( "\n", $mail_lines ) : __( '沒有（或相關信件都已關閉）', 'ys-mcp' ), 'tone' => [] !== $mail_lines ? 'warning' : 'normal' ];
		// 掛在狀態 hook 上的外部串接（只列來源名稱，不執行）。
		$hook_lines = [];
		foreach ( self::status_hook_sources( $plan['from'], $plan['to'] ) as $src ) {
			$hook_lines[] = $src['callbacks'] > 1 ? sprintf( /* translators: 1: 外掛名稱 2: hook 清單 3: 數量 */ __( '%1$s（%2$s，%3$s 個回呼）', 'ys-mcp' ), $src['source'], implode( __( '、', 'ys-mcp' ), $src['hooks'] ), $src['callbacks'] ) : sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), $src['source'], implode( __( '、', 'ys-mcp' ), $src['hooks'] ) );
		}
		$rows[] = [
			'label' => __( '改狀態時會執行的外掛', 'ys-mcp' ),
			'value' => [] !== $hook_lines ? implode( "\n", $hook_lines ) : __( '沒有外掛掛在這次狀態變更的 hook 上', 'ys-mcp' ),
			'tone'  => [] !== $hook_lines ? 'warning' : 'normal',
		];
		// 頂端提示（第一則警示）：改狀態可能讓金流、物流外掛真的去請款、退款、建物流單。
		$warnings = [ __( '改狀態可能觸發外部金流或物流動作（請款、退款、建立物流單、開立發票、通知外部系統）；請看「改狀態時會執行的外掛」確認。', 'ys-mcp' ) ];
		if ( self::is_risky_transition( $plan['from'], $plan['to'] ) ) {
			$warnings[] = sprintf( /* translators: 1: 原狀態 2: 新狀態 */ __( '從「%1$s」轉回「%2$s」：會重新觸發寄信、庫存、訂閱或會員權限等動作。', 'ys-mcp' ), $plan['from'], $plan['to'] );
		}
		if ( [] !== array_filter( $on, static fn( array $e ): bool => ! empty( $e['to_customer'] ) ) ) {
			$warnings[] = __( '核准後會寄信給顧客，寄出就收不回。', 'ys-mcp' );
		}
		return [
			'summary'  => [] !== $mail_lines ? sprintf( /* translators: 1: 訂單編號 2: 原狀態 3: 新狀態 4: 數量 */ __( '訂單 #%1$s：%2$s → %3$s（會寄 %4$s 封信）', 'ys-mcp' ), $order->get_order_number(), $plan['from'], $plan['to'], count( $mail_lines ) ) : sprintf( /* translators: 1: 訂單編號 2: 原狀態 3: 新狀態 */ __( '訂單 #%1$s：%2$s → %3$s', 'ys-mcp' ), $order->get_order_number(), $plan['from'], $plan['to'] ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * order-refund-create 的核准前驗證（create_refund 自己也會再驗）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_refund( $input = null ) {
		$plan = self::plan_refund( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * order-refund-create 的核准單預覽：金額、可退餘額、退完的已退總額、是否變成全額退款（狀態改「已退款」與寄信）（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_refund( $input = null ) {
		$plan = self::plan_refund( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$order    = $plan['order'];
		$after    = YSWooHelper::money( (float) $order->get_total_refunded() + (float) $plan['amount'] );
		$full     = 0 === YSWooHelper::money_cmp( $plan['amount'], $plan['remaining'] );
		$rows     = [
			[ 'label' => __( '訂單', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 訂單編號 2: ID 3: 狀態 4: 金額 5: 幣別 */ __( '#%1$s（ID %2$s），狀態 %3$s，總額 %4$s %5$s', 'ys-mcp' ), $order->get_order_number(), $order->get_id(), $order->get_status(), YSWooHelper::money( $order->get_total() ), $order->get_currency() ) ],
			[ 'label' => __( '這次退款金額', 'ys-mcp' ), 'value' => $plan['amount'], 'tone' => 'warning' ],
			[ 'label' => __( '已退金額', 'ys-mcp' ), 'value' => YSWooHelper::money( $order->get_total_refunded() ) . ' → ' . $after ],
			[ 'label' => __( '可退餘額', 'ys-mcp' ), 'value' => $plan['remaining'] . ' → ' . YSWooHelper::money( (float) $plan['remaining'] - (float) $plan['amount'] ) ],
			[ 'label' => __( '原因', 'ys-mcp' ), 'value' => $plan['reason'] ],
			[ 'label' => __( '退回庫存', 'ys-mcp' ), 'value' => $plan['restock'] ? __( '是', 'ys-mcp' ) : __( '否', 'ys-mcp' ) ],
		];
		foreach ( $plan['lines'] as $item_id => $line ) {
			$item   = $order->get_item( $item_id );
			$name   = $item instanceof \WC_Order_Item ? $item->get_name() : '';
			$rows[] = [
				'label' => sprintf( /* translators: %s: ID */ __( '品項 #%s', 'ys-mcp' ), $item_id ),
				'value' => [] !== $line['refund_tax'] ? sprintf( /* translators: 1: 品名 2: 數量 3: 金額 4: 稅額 */ __( '%1$s：數量 %2$s、金額 %3$s、稅 %4$s', 'ys-mcp' ), $name, $line['qty'], $line['refund_total'], implode( __( '／', 'ys-mcp' ), $line['refund_tax'] ) ) : sprintf( /* translators: 1: 品名 2: 數量 3: 金額 */ __( '%1$s：數量 %2$s、金額 %3$s', 'ys-mcp' ), $name, $line['qty'], $line['refund_total'] ),
			];
		}
		$warnings = [ __( '這個工具只在 WooCommerce 記一筆退款，不會退錢給顧客；實際退款要到金流後台處理。', 'ys-mcp' ) ];
		if ( $full ) {
			$emails = array_values( array_filter( self::transition_emails( $order->get_status(), 'refunded' ), static fn( array $e ): bool => ! empty( $e['enabled'] ) ) );
			$titles = array_map( static fn( array $e ): string => (string) $e['title'], $emails );
			$warnings[] = [] !== $titles ? sprintf( /* translators: %s: 信件清單 */ __( '退到全額：訂單會改成「已退款」，並寄出：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $titles ) ) : __( '退到全額：訂單會改成「已退款」。', 'ys-mcp' );
		}
		return [
			'summary'  => sprintf( $full ? /* translators: 1: 訂單編號 2: 金額 */ __( '訂單 #%1$s：記一筆退款 %2$s（全額），不退錢', 'ys-mcp' ) : /* translators: 1: 訂單編號 2: 金額 */ __( '訂單 #%1$s：記一筆退款 %2$s，不退錢', 'ys-mcp' ), $order->get_order_number(), $plan['amount'] ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * order-status-update 的檢查（驗證、預覽、執行共用；只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array{order: \WC_Order, from: string, to: string, note: string}|\WP_Error
	 */
	private static function plan_status( $input ) {
		$order = YSWooPermission::resolve_order( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$new      = self::bare_status( YSWooHelper::str_arg( $input, 'new_status' ) );
		$expected = self::bare_status( YSWooHelper::str_arg( $input, 'expected_status' ) );
		if ( ! self::status_target_allowed( $new ) ) {
			return new \WP_Error( 'ys_mcp_status_not_allowed', '不能用這個工具把訂單改成「' . $new . '」。refunded 請用 order-refund-create；垃圾桶與結帳草稿不開放。' );
		}
		$current = $order->get_status();
		if ( '' === $expected || $expected !== $current ) {
			return new \WP_Error( 'status_changed', '訂單目前狀態是「' . $current . '」，不是你帶的 expected_status「' . $expected . '」。請重新讀取訂單再決定。' );
		}
		if ( $new === $current ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '訂單已經是「' . $current . '」。' );
		}
		$note_raw = is_array( $input ) && isset( $input['note'] ) && is_string( $input['note'] ) ? $input['note'] : '';
		// 1.4.0 第六次審查 S1：附帶的備註也不收會讀資料的短代碼（跟退款原因一致）。
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( YSWooHelper::plain_text( $note_raw, self::MAX_NOTE ), null, 'note' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		return [
			'order' => $order,
			'from'  => $current,
			'to'    => $new,
			'note'  => '' !== trim( $note_raw ) ? '[AI] ' . YSWooHelper::plain_text( $note_raw, self::MAX_NOTE ) : __( '[AI] 由 YS MCP 變更狀態。', 'ys-mcp' ),
		];
	}

	/**
	 * order-refund-create 的檢查（驗證、預覽、執行共用；只讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array{order: \WC_Order, amount: string, reason: string, lines: array<int, array<string, mixed>>, restock: bool, remaining: string}|\WP_Error
	 */
	private static function plan_refund( $input ) {
		$order = YSWooPermission::resolve_order( $input );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$amount = YSWooHelper::decimal( $input['amount'] ?? null );
		if ( null === $amount || YSWooHelper::money_cmp( $amount, '0' ) <= 0 ) {
			return new \WP_Error( 'ys_mcp_bad_amount', 'amount 要是大於 0 的金額字串，例如 "150" 或 "99.50"。' );
		}
		$reason = YSWooHelper::plain_text( is_array( $input ) && is_string( $input['reason'] ?? null ) ? $input['reason'] : '', self::MAX_REASON );
		if ( '' === trim( $reason ) ) {
			return new \WP_Error( 'ys_mcp_reason_required', 'reason（退款原因）必填。' );
		}
		// 1.4.0 第五次審查 F1：退款原因也不收會讀資料的短代碼（會進訂單備註、退款紀錄、通知信）。
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $reason, null, 'reason' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}

		// 鎖：狀態與已退金額都要跟 AI 讀到的一樣（防重送造成重複退款紀錄）。
		$expected_status = self::bare_status( YSWooHelper::str_arg( $input, 'expected_status' ) );
		if ( $expected_status !== $order->get_status() ) {
			return new \WP_Error( 'status_changed', '訂單目前狀態是「' . $order->get_status() . '」，不是你帶的 expected_status「' . $expected_status . '」。請重新讀取訂單。' );
		}
		$expected_refunded = YSWooHelper::decimal( $input['expected_refunded_total'] ?? null );
		$refunded_now      = YSWooHelper::money( $order->get_total_refunded() );
		if ( null === $expected_refunded || 0 !== YSWooHelper::money_cmp( $expected_refunded, $refunded_now ) ) {
			return new \WP_Error( 'refund_changed', '這筆訂單目前已退 ' . $refunded_now . '，跟你帶的 expected_refunded_total 不一樣（可能已經退過）。請重新讀取訂單，確認後再決定要不要再退。' );
		}
		$remaining = YSWooHelper::money( (float) $order->get_total() - (float) $order->get_total_refunded() );
		if ( YSWooHelper::money_cmp( $amount, $remaining ) > 0 ) {
			return new \WP_Error( 'ys_mcp_amount_too_large', '退款金額 ' . $amount . ' 超過可退餘額 ' . $remaining . '。' );
		}

		$lines = [];
		if ( YSWooHelper::has( $input, 'line_items' ) && [] !== $input['line_items'] && null !== $input['line_items'] ) {
			$lines = self::normalize_refund_lines( $input['line_items'] );
			if ( is_wp_error( $lines ) ) {
				return $lines;
			}
			foreach ( $lines as $item_id => $line ) {
				$item = $order->get_item( $item_id );
				if ( ! $item instanceof \WC_Order_Item || ! in_array( $item->get_type(), [ 'line_item', 'shipping', 'fee' ], true ) ) {
					return new \WP_Error( 'ys_mcp_bad_line_items', '品項 #' . $item_id . ' 不屬於這筆訂單（用 order-get 的 items[].item_id）。' );
				}
				if ( $line['qty'] > 0 ) {
					$left = $item instanceof \WC_Order_Item_Product ? $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item_id ) ) : 0;
					if ( $line['qty'] > $left ) {
						return new \WP_Error( 'ys_mcp_bad_line_items', '品項 #' . $item_id . ' 最多還能退 ' . max( 0, $left ) . ' 件。' );
					}
				}
			}
			if ( 0 !== YSWooHelper::money_cmp( self::refund_lines_total( $lines ), $amount ) ) {
				return new \WP_Error( 'ys_mcp_amount_mismatch', 'line_items 的金額加稅合計 ' . self::refund_lines_total( $lines ) . '，跟 amount ' . $amount . ' 不一致。' );
			}
		}
		$restock = YSWooHelper::bool_arg( $input, 'restock_items' );
		if ( $restock && [] === array_filter( $lines, static fn( array $l ): bool => $l['qty'] > 0 ) ) {
			return new \WP_Error( 'ys_mcp_restock_needs_qty', 'restock_items=true 時要在 line_items 給要退回庫存的 qty。' );
		}
		return [
			'order'     => $order,
			'amount'    => $amount,
			'reason'    => $reason,
			'lines'     => $lines,
			'restock'   => $restock,
			'remaining' => $remaining,
		];
	}
}
