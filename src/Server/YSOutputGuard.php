<?php
/**
 * 輸出防護：MCP 回應前清掉其他外掛的 echo／PHP notice，回應只有 JSON。
 *
 * 主檔載入時（其他外掛大多還沒跑）就看請求路徑：是本外掛的 REST 命名空間才開一層輸出緩衝；
 * REST 伺服器送出回應前（rest_pre_serve_request，priority 0）把緩衝裡的東西丟掉。
 * 只看路徑不看查詢字串，查詢字串不能把一般頁面變成受保護的請求。
 *
 * @package YangSheep\MCP\Server
 */

namespace YangSheep\MCP\Server;

defined( 'ABSPATH' ) || exit;

final class YSOutputGuard {

	/** @var int|null 開緩衝時的層數。 */
	private static ?int $level = null;

	/** 是本外掛的 REST 請求就開緩衝。 */
	public static function maybe_start(): void {
		if ( null !== self::$level || ! self::is_own_rest_request() ) {
			return;
		}
		if ( ob_start() ) {
			self::$level = ob_get_level();
		}
	}

	/** 請求路徑是不是 /wp-json/ys-mcp/…（或 ?rest_route=/ys-mcp/…）。 */
	public static function is_own_rest_request(): bool {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended -- 只比對，不儲存也不輸出
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = (string) strtok( (string) strtok( $uri, '#' ), '?' );
		if ( false !== strpos( $path, '/wp-json/ys-mcp/' ) ) {
			return true;
		}
		$route = isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ? wp_unslash( $_GET['rest_route'] ) : '';
		// phpcs:enable
		return 0 === strpos( ltrim( $route, '/' ), 'ys-mcp/' );
	}

	/**
	 * rest_pre_serve_request（priority 0）：丟掉緩衝裡的雜訊。
	 *
	 * @param bool                  $served  是否已有人送出回應。
	 * @param \WP_HTTP_Response     $result  回應。
	 * @param \WP_REST_Request|null $request 請求。
	 * @param \WP_REST_Server|null  $server  伺服器。
	 */
	public static function discard_stray_output( $served, $result = null, $request = null, $server = null ) {
		unset( $result, $request, $server );
		if ( null === self::$level ) {
			return $served;
		}
		$level       = self::$level;
		self::$level = null;
		// 別人已經送出回應，或在我們上面又開了自己的緩衝：不動。
		if ( $served || ob_get_level() !== $level ) {
			return $served;
		}
		$stray = (string) ob_get_clean();
		if ( '' !== trim( $stray ) ) {
			// 只記長度與前 200 字（去掉 HTML），不記完整內容。
			$snippet = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $stray ) ) );
			error_log( 'YS MCP：MCP 回應前丟掉了 ' . strlen( $stray ) . ' bytes 的雜訊輸出：' . mb_substr( $snippet, 0, 200 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return $served;
	}
}
