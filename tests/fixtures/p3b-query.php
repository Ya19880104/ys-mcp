<?php
/**
 * P3-B DEV 實測：唯讀查詢與對照組（wp eval-file tests/fixtures/p3b-query.php <動作> [參數…]）
 *
 * 讓 dev-smoke-p3b.sh 不用在 ssh 命令列裡塞 PHP。只有 refund_control 會寫入（在測試訂單上用金流退款建一筆對照退款，
 * 證明探針金流真的會被呼叫）。
 *
 * @package YangSheep\MCP\Tests
 */

defined( 'ABSPATH' ) || exit;

$ys_p3b_action = (string) ( $args[0] ?? '' );
$ys_p3b_id     = (int) ( $args[1] ?? 0 );
$ys_p3b_out    = null;

switch ( $ys_p3b_action ) {
	case 'product':
		$ys_p3b_p   = wc_get_product( $ys_p3b_id );
		$ys_p3b_out = $ys_p3b_p ? [
			'name'          => $ys_p3b_p->get_name(),
			'stock'         => $ys_p3b_p->get_stock_quantity(),
			'regular_price' => $ys_p3b_p->get_regular_price(),
			'sale_price'    => $ys_p3b_p->get_sale_price(),
			'description'   => $ys_p3b_p->get_description(),
		] : null;
		break;
	case 'order':
		$ys_p3b_o   = wc_get_order( $ys_p3b_id );
		$ys_p3b_out = $ys_p3b_o ? [
			'status'         => $ys_p3b_o->get_status(),
			'total'          => $ys_p3b_o->get_total(),
			'total_refunded' => $ys_p3b_o->get_total_refunded(),
			'refunds'        => array_map(
				static fn( $r ) => [
					'id'               => $r->get_id(),
					'amount'           => $r->get_amount(),
					'reason'           => $r->get_reason(),
					'refunded_payment' => (bool) $r->get_refunded_payment(),
				],
				$ys_p3b_o->get_refunds()
			),
			'notes'          => array_map(
				static fn( $n ) => [
					'content'          => $n->content,
					'customer_note'    => (bool) $n->customer_note,
				],
				wc_get_order_notes( [ 'order_id' => $ys_p3b_id ] )
			),
		] : null;
		break;
	case 'probe_calls':
		$ys_p3b_out = (int) get_option( 'ysmcp_p3b_probe_refund_calls', 0 );
		break;
	case 'refund_control':
		// 對照組：用金流退款（refund_payment=true）退 1 元，探針次數應該 +1。
		$ys_p3b_r   = wc_create_refund(
			[
				'order_id'       => $ys_p3b_id,
				'amount'         => '1',
				'reason'         => 'ysmcptest 對照組（金流退款）',
				'refund_payment' => true,
			]
		);
		$ys_p3b_out = is_wp_error( $ys_p3b_r ) ? 'error:' . $ys_p3b_r->get_error_message() : [
			'refund_id'        => $ys_p3b_r->get_id(),
			'refunded_payment' => (bool) $ys_p3b_r->get_refunded_payment(),
			'probe_calls'      => (int) get_option( 'ysmcp_p3b_probe_refund_calls', 0 ),
		];
		break;
	case 'coupon':
		$ys_p3b_c   = new WC_Coupon( (string) ( $args[1] ?? '' ) );
		$ys_p3b_out = $ys_p3b_c->get_id() ? [
			'id'            => $ys_p3b_c->get_id(),
			'amount'        => $ys_p3b_c->get_amount(),
			'discount_type' => $ys_p3b_c->get_discount_type(),
		] : null;
		break;
	case 'page_data':
		$ys_p3b_out = json_decode( (string) get_post_meta( $ys_p3b_id, '_elementor_data', true ), true );
		break;
	case 'revisions':
		$ys_p3b_out = count( wp_get_post_revisions( $ys_p3b_id, [ 'fields' => 'ids' ] ) );
		break;
	case 'render':
		// 前台輸出：Elementor 產生的 HTML 與 CSS 檔。
		$ys_p3b_html = \Elementor\Plugin::$instance->frontend->get_builder_content( $ys_p3b_id, false );
		$ys_p3b_css  = trailingslashit( wp_upload_dir()['basedir'] ) . 'elementor/css/post-' . $ys_p3b_id . '.css';
		$ys_p3b_out  = [
			'html_len'      => strlen( (string) $ys_p3b_html ),
			'html'          => (string) $ys_p3b_html,
			'css_exists'    => file_exists( $ys_p3b_css ),
			'css'           => file_exists( $ys_p3b_css ) ? (string) file_get_contents( $ys_p3b_css ) : '', // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		];
		break;
	default:
		WP_CLI::error( '未知動作：' . $ys_p3b_action );
}

echo wp_json_encode( $ys_p3b_out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
