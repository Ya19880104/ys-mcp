<?php
/**
 * fix2 DEV 端點實測的資料準備、讀回、清理（wp eval-file tests/fixtures/fix2-e2e.php <動作> [參數…]）
 *
 * 讓 dev-smoke-fix2.sh 不用在 ssh 命令列裡塞 PHP。輸出最後一行是 JSON。
 * - setup <標籤>：建測試物件（ys_ec_e2etest、ysmcpf2_e2extra、ysmcpf2_e2plain 各一篇草稿；有 WooCommerce 時再建草稿商品、
 *   優惠券、待付款訂單），回傳 ID。類型由 fix2-cpt-mu.php（暫時放進 mu-plugins）註冊。
 * - state <ID…>：每個物件的標題、狀態、修改時間（訂單另回 WooCommerce 狀態與顧客筆記數）。
 * - count_title <標題>：wp_posts 裡這個標題的筆數。
 * - approvals <代理 ID>：這個代理的核准單（狀態、ability、預覽開頭、human_preview 的 JSON）。
 * - teardown <ID…>：刪掉這些物件（訂單、商品、優惠券走 WooCommerce API；其他永久刪除），再清同標籤的殘留文章。
 *
 * @package YangSheep\MCP\Tests
 */

defined( 'ABSPATH' ) || exit;

$ys_f2e_action = (string) ( $args[0] ?? '' );
$ys_f2e_rest   = array_slice( (array) $args, 1 );
$ys_f2e_out    = null;
$ys_f2e_woo    = class_exists( 'WooCommerce' ) && function_exists( 'wc_create_order' );
global $wpdb;

switch ( $ys_f2e_action ) {
	case 'setup':
		$ys_f2e_tag = (string) ( $ys_f2e_rest[0] ?? 'ysmcptest-fix2-e2e' );
		$ys_f2e_out = [ 'woo' => $ys_f2e_woo ];
		foreach ( [ 'ysec' => 'ys_ec_e2etest', 'extra' => 'ysmcpf2_e2extra', 'plain' => 'ysmcpf2_e2plain' ] as $ys_f2e_k => $ys_f2e_type ) {
			$ys_f2e_out[ $ys_f2e_k ] = (int) wp_insert_post(
				[
					'post_type'   => $ys_f2e_type,
					'post_status' => 'draft',
					'post_title'  => $ys_f2e_tag . '-' . $ys_f2e_type,
				]
			);
		}
		if ( $ys_f2e_woo ) {
			$ys_f2e_p = new \WC_Product_Simple();
			$ys_f2e_p->set_name( $ys_f2e_tag . '-product' );
			$ys_f2e_p->set_status( 'draft' );
			$ys_f2e_p->set_regular_price( '100' );
			$ys_f2e_out['product'] = (int) $ys_f2e_p->save();
			$ys_f2e_c              = new \WC_Coupon();
			$ys_f2e_c->set_code( $ys_f2e_tag . '-cpn' );
			$ys_f2e_c->set_amount( 1 );
			if ( method_exists( $ys_f2e_c, 'set_status' ) ) {
				$ys_f2e_c->set_status( 'draft' );
			}
			$ys_f2e_out['coupon'] = (int) $ys_f2e_c->save();
			$ys_f2e_o             = wc_create_order( [ 'status' => 'pending', 'created_via' => 'ysmcptest-fix2' ] );
			$ys_f2e_out['order']  = is_wp_error( $ys_f2e_o ) ? 0 : (int) $ys_f2e_o->get_id();
			$ys_f2e_post          = get_post( $ys_f2e_out['order'] );
			$ys_f2e_out['order_post_type'] = $ys_f2e_post instanceof \WP_Post ? $ys_f2e_post->post_type : '';
		}
		break;

	case 'state':
		$ys_f2e_out = [];
		foreach ( $ys_f2e_rest as $ys_f2e_id ) {
			$ys_f2e_id = (int) $ys_f2e_id;
			clean_post_cache( $ys_f2e_id );
			$ys_f2e_post = get_post( $ys_f2e_id );
			$ys_f2e_row  = $ys_f2e_post instanceof \WP_Post ? [
				'type'     => $ys_f2e_post->post_type,
				'title'    => $ys_f2e_post->post_title,
				'status'   => $ys_f2e_post->post_status,
				'modified' => $ys_f2e_post->post_modified_gmt,
			] : null;
			if ( $ys_f2e_woo && $ys_f2e_row ) {
				$ys_f2e_o = wc_get_order( $ys_f2e_id );
				if ( $ys_f2e_o instanceof \WC_Order ) {
					$ys_f2e_row['order_status']   = $ys_f2e_o->get_status();
					$ys_f2e_row['customer_notes'] = count( wc_get_order_notes( [ 'order_id' => $ys_f2e_id, 'type' => 'customer' ] ) );
					$ys_f2e_row['all_notes']      = count( wc_get_order_notes( [ 'order_id' => $ys_f2e_id ] ) );
				}
			}
			$ys_f2e_out[ (string) $ys_f2e_id ] = $ys_f2e_row;
		}
		break;

	case 'count_title':
		$ys_f2e_out = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = %s", (string) ( $ys_f2e_rest[0] ?? '' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		break;

	case 'approvals':
		$ys_f2e_out = [];
		$ys_f2e_tbl = \YangSheep\MCP\Database\YSTableMaker::table( 'approvals' );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, status, ability, LEFT(input_preview, 120) AS head, input_preview, human_preview FROM {$ys_f2e_tbl} WHERE agent_id = %d ORDER BY id", (int) ( $ys_f2e_rest[0] ?? 0 ) ), ARRAY_A ) as $ys_f2e_r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ys_f2e_out[] = [
				'id'       => (int) $ys_f2e_r['id'],
				'status'   => $ys_f2e_r['status'],
				'ability'  => $ys_f2e_r['ability'],
				'head'     => $ys_f2e_r['head'],
				'preview'  => mb_substr( (string) $ys_f2e_r['input_preview'], 0, 4000 ),
				'masked'   => \YangSheep\MCP\Approvals\YSApprovalRepository::preview_masked( (string) $ys_f2e_r['input_preview'] ),
				'complete' => \YangSheep\MCP\Approvals\YSApprovalRepository::preview_complete( (string) $ys_f2e_r['input_preview'] ),
				'human'    => json_decode( (string) $ys_f2e_r['human_preview'], true ),
			];
		}
		break;

	case 'teardown':
		$ys_f2e_out = [];
		$ys_f2e_tag = '';
		foreach ( $ys_f2e_rest as $ys_f2e_id ) {
			if ( ! ctype_digit( (string) $ys_f2e_id ) ) {
				$ys_f2e_tag = (string) $ys_f2e_id; // 標籤（清殘留）
				continue;
			}
			$ys_f2e_id = (int) $ys_f2e_id;
			if ( $ys_f2e_id <= 0 ) {
				continue;
			}
			$ys_f2e_done = false;
			if ( $ys_f2e_woo ) {
				$ys_f2e_o = wc_get_order( $ys_f2e_id );
				if ( $ys_f2e_o instanceof \WC_Order ) {
					$ys_f2e_done = (bool) $ys_f2e_o->delete( true );
				} elseif ( 'shop_coupon' === get_post_type( $ys_f2e_id ) ) {
					$ys_f2e_done = (bool) ( new \WC_Coupon( $ys_f2e_id ) )->delete( true );
				} else {
					$ys_f2e_p = wc_get_product( $ys_f2e_id );
					if ( $ys_f2e_p ) {
						$ys_f2e_done = (bool) $ys_f2e_p->delete( true );
					}
				}
			}
			if ( ! $ys_f2e_done && get_post( $ys_f2e_id ) ) {
				$ys_f2e_done = (bool) wp_delete_post( $ys_f2e_id, true );
			}
			$ys_f2e_out[ (string) $ys_f2e_id ] = $ys_f2e_done;
		}
		if ( '' !== $ys_f2e_tag ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( $ys_f2e_tag ) . '%' ) ) as $ys_f2e_left ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				wp_delete_post( (int) $ys_f2e_left, true );
				$ys_f2e_out[ 'left-' . $ys_f2e_left ] = true;
			}
			$ys_f2e_out['remaining'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( $ys_f2e_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		break;
}

echo wp_json_encode( $ys_f2e_out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
