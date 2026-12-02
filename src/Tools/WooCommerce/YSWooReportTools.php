<?php
/**
 * woocommerce 工具包：銷售摘要
 *
 * 以 wc_get_orders() 分批（每批 200、上限 20,000 筆）即時加總；不用 WC Analytics（wc-admin 的統計表有快取延遲）。
 * 只算「已付款」狀態（wc_get_is_paid_statuses()，預設 processing、completed）。
 *
 * @package YangSheep\MCP\Tools\WooCommerce
 */

namespace YangSheep\MCP\Tools\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class YSWooReportTools {

	/** 每批筆數。 */
	private const BATCH = 200;

	/** 最多加總的訂單數。 */
	private const MAX_ORDERS = 20000;

	/** 最長區間（天）。 */
	private const MAX_DAYS = 366;

	/**
	 * reports-sales。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function sales( $input = null ) {
		$from = YSWooHelper::ymd( YSWooHelper::str_arg( $input, 'date_from' ) );
		$to   = YSWooHelper::ymd( YSWooHelper::str_arg( $input, 'date_to' ) );
		if ( null === $from || null === $to ) {
			return new \WP_Error( 'ys_mcp_bad_date', 'date_from、date_to 必填，格式 YYYY-MM-DD（網站時區）。' );
		}
		if ( $from > $to ) {
			return new \WP_Error( 'ys_mcp_bad_date', 'date_from 不能晚於 date_to。' );
		}
		$tz   = wp_timezone();
		$days = (int) ( new \DateTimeImmutable( $from, $tz ) )->diff( new \DateTimeImmutable( $to, $tz ) )->days + 1;
		if ( $days > self::MAX_DAYS ) {
			return new \WP_Error( 'ys_mcp_range_too_long', '區間最長 ' . self::MAX_DAYS . ' 天（你給的是 ' . $days . ' 天），請分段查。' );
		}
		$group = YSWooHelper::str_arg( $input, 'group_by', 'day' );
		$group = in_array( $group, [ 'day', 'week', 'month' ], true ) ? $group : 'day';
		$fmt   = [
			'day'   => 'Y-m-d',
			'week'  => 'o-\WW',
			'month' => 'Y-m',
		][ $group ];

		$statuses = array_map( static fn( $s ): string => 'wc-' . YSWooOrderTools::bare_status( (string) $s ), wc_get_is_paid_statuses() );
		$count    = 0;
		$gross    = 0.0;
		$refunded = 0.0;
		$series   = [];
		$products = [];
		$page     = 1;
		$truncated = false;

		do {
			$batch = wc_get_orders(
				[
					'type'         => 'shop_order',
					'status'       => $statuses,
					'date_created' => $from . '...' . $to,
					'limit'        => self::BATCH,
					'paged'        => $page,
					'orderby'      => 'id',
					'order'        => 'ASC',
				]
			);
			foreach ( $batch as $order ) {
				if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
					continue;
				}
				if ( $count >= self::MAX_ORDERS ) {
					$truncated = true;
					break 2;
				}
				++$count;
				$total     = (float) $order->get_total();
				$back      = (float) $order->get_total_refunded();
				$gross    += $total;
				$refunded += $back;
				$created   = $order->get_date_created();
				$key       = $created instanceof \WC_DateTime ? $created->date( $fmt ) : 'unknown';
				if ( ! isset( $series[ $key ] ) ) {
					$series[ $key ] = [
						'period'   => $key,
						'orders'   => 0,
						'gross'    => 0.0,
						'refunded' => 0.0,
					];
				}
				++$series[ $key ]['orders'];
				$series[ $key ]['gross']    += $total;
				$series[ $key ]['refunded'] += $back;
				foreach ( $order->get_items( 'line_item' ) as $item ) {
					if ( ! $item instanceof \WC_Order_Item_Product ) {
						continue;
					}
					$pid = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
					if ( ! isset( $products[ $pid ] ) ) {
						$products[ $pid ] = [
							'product_id' => $pid,
							'name'       => $item->get_name(),
							'quantity'   => 0,
							'revenue'    => 0.0,
						];
					}
					$products[ $pid ]['quantity'] += $item->get_quantity();
					$products[ $pid ]['revenue']  += (float) $item->get_total();
				}
			}
			++$page;
		} while ( count( $batch ) === self::BATCH );

		usort( $products, static fn( array $a, array $b ): int => [ $b['quantity'], $b['revenue'] ] <=> [ $a['quantity'], $a['revenue'] ] );
		ksort( $series );

		return [
			'date_from'           => $from,
			'date_to'             => $to,
			'group_by'            => $group,
			'statuses'            => array_map( [ YSWooOrderTools::class, 'bare_status' ], $statuses ),
			'currency'            => get_woocommerce_currency(),
			'orders'              => $count,
			'gross_total'         => YSWooHelper::money( $gross ),
			'refunded_total'      => YSWooHelper::money( $refunded ),
			'net_total'           => YSWooHelper::money( $gross - $refunded ),
			'average_order_value' => YSWooHelper::money( $count > 0 ? $gross / $count : 0 ),
			'top_products'        => array_map(
				static fn( array $p ): array => [
					'product_id' => $p['product_id'],
					'name'       => $p['name'],
					'quantity'   => $p['quantity'],
					'revenue'    => YSWooHelper::money( $p['revenue'] ),
				],
				array_slice( $products, 0, 10 )
			),
			'series'              => array_values(
				array_map(
					static fn( array $s ): array => [
						'period'   => $s['period'],
						'orders'   => $s['orders'],
						'gross'    => YSWooHelper::money( $s['gross'] ),
						'refunded' => YSWooHelper::money( $s['refunded'] ),
					],
					$series
				)
			),
			'truncated'           => $truncated,
		];
	}
}
