<?php
/**
 * 動態註冊（RFC 7591）：POST /wp-json/ys-mcp/v1/oauth/register
 *
 * - 只登記 public client：不發 client secret。客戶端要求 client_secret_post／client_secret_basic 時，
 *   照 RFC 7591 §3.2.1 改成 none 並在回應裡寫明（安全靠 PKCE S256＋逐字比對的 redirect_uri）。
 * - redirect_uris 必填，最多 5 個、每個最長 512 字，規則見 YSRedirectUriPolicy（https；本機回呼可用 http）。
 * - grant_types 只能是 authorization_code、refresh_token；response_types 只能是 code。
 * - client_name 只當顯示用（同意頁會同時列出 redirect 主機，名稱可以被冒用）；logo_uri、client_uri 等一律不存。
 * - 限制：同一 IP 一小時最多 20 個、總數最多 200 個；每次註冊先清掉沒走完授權與久未使用的客戶端。
 *   取不到 IP（REMOTE_ADDR 空白或被 ys_mcp_client_ip filter 換成無效值）時歸進 unknown 桶，一樣限流，不能跳過。
 * - 設定了「允許的回呼主機」時，redirect_uris 只要有一個不在清單裡就拒絕註冊。
 * - 設定「關閉動態註冊」時回 403（已註冊的客戶端照常可用）。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

use YangSheep\MCP\Auth\YSIpMatcher;
use YangSheep\MCP\Database\YSSettings;

defined( 'ABSPATH' ) || exit;

final class YSRegistrationEndpoint {

	/** 請求內容上限（bytes）。 */
	private const MAX_BODY = 16384;

	/** 客戶端名稱最長幾個字。 */
	private const MAX_NAME = 100;

	/**
	 * 限流用的來源桶：取不到 IP 時全部算同一個 unknown 桶（不能因為沒有 IP 就不限流）。
	 *
	 * @param string $ip YSIpMatcher::client_ip() 的結果。
	 */
	public static function ip_bucket( string $ip ): string {
		return '' === $ip ? 'unknown' : $ip;
	}

	/**
	 * POST /oauth/register。
	 *
	 * @param \WP_REST_Request $request 請求。
	 */
	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! (int) YSSettings::get( 'oauth_dcr_enabled' ) ) {
			return self::error( 'access_denied', __( '這個網站關閉了動態註冊。請網站管理員在「YS 工具箱 → MCP 系統設定 → OAuth 與進階設定」開啟，或改用代理金鑰連線。', 'ys-mcp' ), 403 );
		}
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return self::error( 'invalid_client_metadata', __( '註冊內容太大。', 'ys-mcp' ), 413 );
		}
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return self::error( 'invalid_client_metadata', __( '內容必須是 JSON 物件。', 'ys-mcp' ) );
		}

		// redirect_uris。
		$uris = $body['redirect_uris'] ?? null;
		if ( ! is_array( $uris ) || [] === $uris ) {
			return self::error( 'invalid_redirect_uri', __( '必須提供 redirect_uris（陣列）。', 'ys-mcp' ) );
		}
		if ( count( $uris ) > YSRedirectUriPolicy::MAX_COUNT ) {
			return self::error( 'invalid_redirect_uri', sprintf( /* translators: %s: 上限 */ __( 'redirect_uris 最多 %s 個。', 'ys-mcp' ), YSRedirectUriPolicy::MAX_COUNT ) );
		}
		$clean_uris = [];
		foreach ( $uris as $uri ) {
			if ( ! is_string( $uri ) || ! YSRedirectUriPolicy::is_allowed( $uri ) ) {
				return self::error( 'invalid_redirect_uri', sprintf( /* translators: %s: 上限 */ __( 'redirect_uri 必須是 https（本機 localhost／127.0.0.1／[::1] 可用 http），不能有 #片段或帳密，最長 %s 字。', 'ys-mcp' ), YSRedirectUriPolicy::MAX_LENGTH ) );
			}
			$clean_uris[] = $uri;
		}
		$clean_uris = array_values( array_unique( $clean_uris ) );
		$host_list  = (string) YSSettings::get( 'oauth_redirect_hosts' );
		foreach ( $clean_uris as $uri ) {
			if ( ! YSRedirectUriPolicy::host_allowed( $uri, $host_list ) ) {
				return self::error( 'invalid_redirect_uri', sprintf( /* translators: 1: 允許的主機 2: 這次的主機 */ __( '這個網站只允許這些回呼主機：%1$s。「%2$s」不在清單裡，請網站管理員到 YS MCP 設定加入。', 'ys-mcp' ), str_replace( "\n", __( '、', 'ys-mcp' ), $host_list ), YSRedirectUriPolicy::display_host( $uri ) ) );
			}
		}

		// grant_types、response_types。
		$grant_types = [ 'authorization_code', 'refresh_token' ];
		if ( isset( $body['grant_types'] ) ) {
			if ( ! is_array( $body['grant_types'] ) ) {
				return self::error( 'invalid_client_metadata', __( 'grant_types 必須是陣列。', 'ys-mcp' ) );
			}
			$asked = array_values( array_filter( $body['grant_types'], 'is_string' ) );
			if ( array_diff( $asked, $grant_types ) || ! in_array( 'authorization_code', $asked, true ) ) {
				return self::error( 'invalid_client_metadata', __( 'grant_types 只支援 authorization_code 與 refresh_token。', 'ys-mcp' ) );
			}
			$grant_types = array_values( array_unique( $asked ) );
		}
		if ( isset( $body['response_types'] ) ) {
			if ( ! is_array( $body['response_types'] ) || [ 'code' ] !== array_values( array_unique( array_filter( $body['response_types'], 'is_string' ) ) ) ) {
				return self::error( 'invalid_client_metadata', __( 'response_types 只支援 code。', 'ys-mcp' ) );
			}
		}
		if ( isset( $body['token_endpoint_auth_method'] ) && ! is_string( $body['token_endpoint_auth_method'] ) ) {
			return self::error( 'invalid_client_metadata', __( 'token_endpoint_auth_method 格式不正確。', 'ys-mcp' ) );
		}

		// 名稱：只留純文字。
		$name = isset( $body['client_name'] ) && is_string( $body['client_name'] ) ? sanitize_text_field( $body['client_name'] ) : '';
		$name = mb_substr( trim( $name ), 0, self::MAX_NAME );

		// 數量限制（先清理）。
		$ip = self::ip_bucket( YSIpMatcher::client_ip() );
		YSClientRepository::purge_stale();
		if ( YSClientRepository::count_recent_from_ip( $ip ) >= YSClientRepository::MAX_PER_IP_PER_HOUR ) {
			return self::error( 'temporarily_unavailable', sprintf( /* translators: %s: 上限 */ __( '這個來源一小時內已經註冊 %s 次（上限），這次沒有註冊。請改用已經註冊好的客戶端，或等一小時後再註冊。', 'ys-mcp' ), YSClientRepository::MAX_PER_IP_PER_HOUR ), 429 );
		}
		if ( YSClientRepository::count() >= YSClientRepository::MAX_CLIENTS ) {
			YSClientRepository::purge_stale( HOUR_IN_SECONDS );
			if ( YSClientRepository::count() >= YSClientRepository::MAX_CLIENTS ) {
				return self::error( 'temporarily_unavailable', __( '已註冊的客戶端數量到上限，請網站管理員清理後再試。', 'ys-mcp' ), 503 );
			}
		}

		$client_id = YSClientRepository::create( $name, $clean_uris, $grant_types, $ip );
		if ( null === $client_id ) {
			return self::error( 'server_error', __( '客戶端資料寫入資料庫失敗，這次沒有註冊。請再送一次註冊。', 'ys-mcp' ), 500 );
		}

		$response = new \WP_REST_Response(
			[
				'client_id'                  => $client_id,
				'client_id_issued_at'        => time(),
				'client_name'                => $name,
				'redirect_uris'              => $clean_uris,
				'grant_types'                => $grant_types,
				'response_types'             => [ 'code' ],
				'token_endpoint_auth_method' => 'none',
				'scope'                      => YSOAuthUrls::SCOPE . ' ' . YSOAuthUrls::OFFLINE_SCOPE,
			],
			201
		);
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * 錯誤回應（RFC 7591 §3.2.2）。
	 *
	 * @param string $error       錯誤代碼。
	 * @param string $description 說明。
	 * @param int    $status      HTTP 狀態碼。
	 */
	private static function error( string $error, string $description, int $status = 400 ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			[
				'error'             => $error,
				'error_description' => $description,
			],
			$status
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
