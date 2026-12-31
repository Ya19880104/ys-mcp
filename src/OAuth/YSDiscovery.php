<?php
/**
 * OAuth 探索文件：受保護資源中繼資料（RFC 9728）與授權伺服器中繼資料（RFC 8414）
 *
 * - /.well-known/oauth-protected-resource（含路徑版 /.well-known/oauth-protected-resource/wp-json/ys-mcp/v1/mcp）
 * - /.well-known/oauth-authorization-server
 * 用 parse_request 直接看請求路徑提供，不需要改寫規則（不用 flush），也不受 404 轉址外掛影響。
 * REST 備援：GET ys-mcp/v1/oauth/protected-resource、ys-mcp/v1/oauth/authorization-server。
 *
 * 文件內容是公開資訊，不快取（網址會隨網站網址與 https 設定改變），允許任何來源讀取（CORS *）。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

use YangSheep\MCP\Database\YSSettings;

defined( 'ABSPATH' ) || exit;

final class YSDiscovery {

	/**
	 * 受保護資源中繼資料（RFC 9728）。
	 *
	 * @return array<string, mixed>
	 */
	public static function protected_resource_metadata(): array {
		return [
			'resource'                 => YSOAuthUrls::resource_url(),
			'authorization_servers'    => [ YSOAuthUrls::issuer() ],
			'scopes_supported'         => [ YSOAuthUrls::SCOPE ],
			'bearer_methods_supported' => [ 'header' ],
			'resource_name'            => sprintf( /* translators: %s: 網站名稱 */ __( '%s（YS MCP）', 'ys-mcp' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ),
		];
	}

	/**
	 * 授權伺服器中繼資料（RFC 8414）。關閉動態註冊時不列 registration_endpoint。
	 * scopes_supported 列 offline_access（0.4.0-beta.1）：Claude、ChatGPT 看到才會要求，MCP 規格要它列在這裡、不列在受保護資源中繼資料。
	 *
	 * @return array<string, mixed>
	 */
	public static function authorization_server_metadata(): array {
		$doc = [
			'issuer'                                         => YSOAuthUrls::issuer(),
			'authorization_endpoint'                         => YSOAuthUrls::authorize_url(),
			'token_endpoint'                                 => YSOAuthUrls::token_url(),
			'registration_endpoint'                          => YSOAuthUrls::register_url(),
			'scopes_supported'                               => [ YSOAuthUrls::SCOPE, YSOAuthUrls::OFFLINE_SCOPE ],
			'response_types_supported'                       => [ 'code' ],
			'response_modes_supported'                       => [ 'query' ],
			'grant_types_supported'                          => [ 'authorization_code', 'refresh_token' ],
			'token_endpoint_auth_methods_supported'          => [ 'none' ],
			'code_challenge_methods_supported'               => [ 'S256' ],
			'authorization_response_iss_parameter_supported' => true,
		];
		if ( ! (int) YSSettings::get( 'oauth_dcr_enabled' ) ) {
			unset( $doc['registration_endpoint'] );
		}
		return $doc;
	}

	/**
	 * 這次請求要哪份文件：prm、as，或空字串（不是探索路徑）。
	 * 路徑相對於網站首頁的路徑比對（WordPress 裝在子目錄時也找得到）。
	 */
	public static function requested_document(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 只比對，不儲存也不輸出
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( false === strpos( $uri, '/.well-known/oauth-' ) ) {
			return '';
		}
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$base = untrailingslashit( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ) );
		if ( '' !== $base && 0 === strpos( $path, $base . '/' ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		if ( preg_match( '#^/\.well-known/oauth-protected-resource(?:/.*)?$#', $path ) ) {
			return 'prm';
		}
		if ( preg_match( '#^/\.well-known/oauth-authorization-server(?:/.*)?$#', $path ) ) {
			return 'as';
		}
		return '';
	}

	/**
	 * parse_request：是探索路徑就直接回 JSON 並結束。
	 */
	public static function maybe_serve(): void {
		$which = self::requested_document();
		if ( '' === $which ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 只比對
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'OPTIONS' === $method ) {
			self::send( null, 204 );
		}
		if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			self::send( [ 'error' => 'invalid_request', 'error_description' => __( '只接受 GET。', 'ys-mcp' ) ], 405 );
		}
		self::send( 'prm' === $which ? self::protected_resource_metadata() : self::authorization_server_metadata(), 200 );
	}

	/**
	 * 送出 JSON（不快取、CORS *）並結束。
	 *
	 * @param array<string, mixed>|null $data   內容（null＝沒有內容）。
	 * @param int                       $status HTTP 狀態碼。
	 */
	private static function send( ?array $data, int $status ): void {
		// 其他外掛先印出的雜訊不能混進 JSON。
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			status_header( $status );
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'X-LiteSpeed-Cache-Control: no-cache' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Access-Control-Allow-Origin: *' );
			header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
			header( 'Access-Control-Allow-Headers: Content-Type, MCP-Protocol-Version' );
			if ( 405 === $status ) {
				header( 'Allow: GET, HEAD, OPTIONS' );
			}
			if ( null !== $data ) {
				header( 'Content-Type: application/json; charset=utf-8' );
			}
		}
		if ( null !== $data ) {
			echo wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON
		}
		exit;
	}

	/**
	 * REST 備援：受保護資源中繼資料。
	 */
	public static function rest_protected_resource(): \WP_REST_Response {
		return self::rest_response( self::protected_resource_metadata() );
	}

	/**
	 * REST 備援：授權伺服器中繼資料。
	 */
	public static function rest_authorization_server(): \WP_REST_Response {
		return self::rest_response( self::authorization_server_metadata() );
	}

	/**
	 * REST 回應（CORS *）。
	 *
	 * @param array<string, mixed> $data 內容。
	 */
	private static function rest_response( array $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, 200 );
		$response->header( 'Access-Control-Allow-Origin', '*' );
		return $response;
	}
}
