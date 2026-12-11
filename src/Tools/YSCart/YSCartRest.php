<?php
/**
 * 站內呼叫 YS CART 後台 REST（rest_do_request，以目前的綁定帳號身分）
 *
 * YS CART 的後台 REST（namespace ys-ecommerce-headless/v1、路徑 /admin/…）全部走 YSAdminRestAuth::permission_admin
 * （src/Api/Admin/YSAdminRestAuth.php:48）：manage_options、wp_rest nonce、body 大小上限。這裡在同一個請求裡替目前使用者
 * 產生 wp_rest nonce 放進 X-WP-Nonce，讓權限回呼照常跑（不繞過）。回應是 YSAdminResponse 的
 * { ok, data, message, code, meta }（src/Api/Admin/YSAdminResponse.php）。
 *
 * add-on 自己的後台 REST（例如 ys-cart-affiliate 的 /ys-aff/v1）也用這個入口，namespace 由呼叫端給。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartRest {

	/** YS CART 後台 REST 的 namespace。 */
	public const ADMIN_NS = 'ys-ecommerce-headless/v1';

	/**
	 * 呼叫。
	 *
	 * @param string               $method GET／POST／PUT／DELETE。
	 * @param string               $route  路徑（/admin/orders/12/trash）；不含 namespace 時用 ADMIN_NS。
	 * @param array<string, mixed> $params 參數（GET 放查詢字串，其他放 JSON 本文）。
	 * @param string               $ns     namespace。
	 * @return array{status:int, ok:bool, data:mixed, message:string, code:string}
	 */
	public static function call( string $method, string $route, array $params = [], string $ns = self::ADMIN_NS ): array {
		if ( ! function_exists( 'rest_do_request' ) ) {
			return self::fail( 500, 'rest_unavailable', 'WordPress REST 不可用。' );
		}
		$method  = strtoupper( $method );
		$request = new \WP_REST_Request( $method, '/' . trim( $ns, '/' ) . '/' . ltrim( $route, '/' ) );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( [] !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
			$request->set_body_params( [] );
		}
		try {
			$response = rest_do_request( $request );
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：yscart REST 例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return self::fail( 500, 'rest_exception', 'YS CART 處理這次請求時丟出例外（內容記在伺服器的錯誤紀錄）' );
		}
		$status = (int) $response->get_status();
		$server = rest_get_server();
		$data   = $server->response_to_data( $response, false );
		if ( is_array( $data ) && array_key_exists( 'ok', $data ) ) {
			return [
				'status'  => $status,
				'ok'      => true === $data['ok'] && $status < 400,
				'data'    => $data['data'] ?? null,
				'message' => is_scalar( $data['message'] ?? null ) ? (string) $data['message'] : '',
				'code'    => is_scalar( $data['code'] ?? null ) ? (string) $data['code'] : '',
			];
		}
		if ( $status >= 400 ) {
			$message = is_array( $data ) && is_scalar( $data['message'] ?? null ) ? (string) $data['message'] : '';
			$code    = is_array( $data ) && is_scalar( $data['code'] ?? null ) ? (string) $data['code'] : 'http_' . $status;
			return self::fail( $status, $code, $message );
		}
		return [
			'status'  => $status,
			'ok'      => true,
			'data'    => $data,
			'message' => '',
			'code'    => 'ok',
		];
	}

	/**
	 * 把 YS CART 的失敗轉成給 AI 的 WP_Error。
	 *
	 * 5xx：請求送到了、回應裡沒有處理結果。這裡不知道呼叫端做的是修改、新增還是讀取，三種的下一步都寫：
	 * 修改先讀再決定要不要再送；新增、複製先在列表找剛建立的那一筆（YSCartAdmin::CREATE_NEXT）；讀取直接再讀。
	 *
	 * @param array{status:int, ok:bool, data:mixed, message:string, code:string} $res  回應。
	 * @param string                                                             $what 做什麼。
	 */
	public static function error( array $res, string $what ): \WP_Error {
		$msg = '' !== $res['message'] ? $res['message'] : '（沒有說明）';
		if ( 403 === $res['status'] || 401 === $res['status'] ) {
			return new \WP_Error( 'ys_mcp_forbidden', "YS CART 不允許綁定的帳號{$what}：{$msg}" );
		}
		if ( $res['status'] >= 500 ) {
			return new \WP_Error( 'ys_mcp_yscart_uncertain', "YS CART {$what}時回了錯誤（HTTP {$res['status']}：{$msg}），回應裡沒有處理結果。這次是修改的話，請先用對應的讀取工具讀一次，確認有沒有改到：已經改到就不用再送，沒有再送一次。" . YSCartAdmin::CREATE_NEXT . '只是讀取的話，直接再讀一次。' );
		}
		return new \WP_Error( 'ys_mcp_yscart_write_refused', "YS CART 拒絕了這次{$what}：{$msg}" . ( '' !== $res['code'] ? "（{$res['code']}）" : '' ) );
	}

	/**
	 * 失敗結果。
	 *
	 * @param int    $status  HTTP 狀態。
	 * @param string $code    代碼。
	 * @param string $message 訊息。
	 * @return array{status:int, ok:bool, data:mixed, message:string, code:string}
	 */
	private static function fail( int $status, string $code, string $message ): array {
		return [
			'status'  => $status,
			'ok'      => false,
			'data'    => null,
			'message' => $message,
			'code'    => $code,
		];
	}
}
