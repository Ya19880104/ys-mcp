<?php
/**
 * Plugin Name: YS MCP P3-B 測試用探針金流（只在 DEV 測試期間放進 mu-plugins，測完刪除）
 * Description: 支援退款的假金流；process_refund() 被呼叫就把 option ysmcp_p3b_probe_refund_calls 加 1。用來證明 order-refund-create 沒有呼叫金流退款。
 *
 * 預設停用（enabled=no），不會出現在結帳頁；wc_refund_payment() 用的是全部金流清單，停用的也找得到，所以探針仍然有效。
 *
 * @package YangSheep\MCP\Tests
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}

		/**
		 * 探針金流。
		 */
		final class YS_MCP_P3B_Probe_Gateway extends WC_Payment_Gateway {

			/** 建構。 */
			public function __construct() {
				$this->id                 = 'ysmcp_p3b_probe';
				$this->method_title       = 'YS MCP P3-B 探針';
				$this->method_description = '測試用，不收款。';
				$this->title              = 'YS MCP P3-B 探針';
				$this->has_fields         = false;
				$this->supports           = [ 'products', 'refunds' ];
				$this->enabled            = 'no';
			}

			/**
			 * 停用：結帳頁不出現。
			 */
			public function is_available() {
				return false;
			}

			/**
			 * 退款探針：只記次數。
			 *
			 * @param int        $order_id 訂單 ID。
			 * @param float|null $amount   金額。
			 * @param string     $reason   原因。
			 */
			public function process_refund( $order_id, $amount = null, $reason = '' ) {
				update_option( 'ysmcp_p3b_probe_refund_calls', (int) get_option( 'ysmcp_p3b_probe_refund_calls', 0 ) + 1, false );
				return true;
			}
		}

		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = 'YS_MCP_P3B_Probe_Gateway';
				return $gateways;
			}
		);
	},
	5
);
