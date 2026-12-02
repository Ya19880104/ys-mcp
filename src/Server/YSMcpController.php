<?php
/**
 * MCP 端點：POST /wp-json/ys-mcp/v1/mcp（Streamable HTTP，回應一律 application/json，不開 SSE）
 *
 * - POST：JSON-RPC 2.0 單則訊息；不收批次。通知與客戶端回應回 202、沒有內容。
 * - GET／PUT／PATCH／DELETE：405（不提供 SSE 串流，也沒有 session 可刪）。
 * - 輸入上限 1 MB（Content-Length 與實際長度都檢查），超過回 413。
 * - 帶 Origin 標頭時只接受本站與設定裡允許的來源（防 DNS rebinding），其他回 403。
 * - initialize 以外的請求若帶 MCP-Protocol-Version，必須是支援的版本，否則 400。
 * - 回應一律不快取（Cache-Control、LiteSpeed、DONOTCACHEPAGE）。
 * - 401 帶 WWW-Authenticate: Bearer＋resource_metadata（RFC 9728，指向受保護資源中繼資料，OAuth 客戶端由此找到授權伺服器）。
 * - WordPress 自己產生的錯誤（JSON 壞掉、401…）改寫成 JSON-RPC 錯誤格式（只在 MCP 路由；OAuth 路由改成 OAuth 錯誤格式）。
 *
 * @package YangSheep\MCP\Server
 */

namespace YangSheep\MCP\Server;

use YangSheep\MCP\Auth\YSAuthenticator;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\OAuth\YSOAuthUrls;

defined( 'ABSPATH' ) || exit;

final class YSMcpController {

	/** 路由（不含命名空間）。 */
	public const ROUTE = '/mcp';

	/** 不快取標頭。 */
	private const NO_CACHE_HEADERS = [
		'Cache-Control'             => 'no-store, no-cache, must-revalidate, max-age=0, private',
		'Pragma'                    => 'no-cache',
		'Expires'                   => 'Wed, 11 Jan 1984 05:00:00 GMT',
		'X-LiteSpeed-Cache-Control' => 'no-cache',
		'X-Content-Type-Options'    => 'nosniff',
	];

	/** 完整路由（/ys-mcp/v1/mcp）。 */
	public static function full_route(): string {
		return '/' . YS_MCP_REST_NAMESPACE . self::ROUTE;
	}

	/**
	 * 端點網址。也是 OAuth 的 resource（audience），所以從 home 組、不受多語系外掛改寫 rest_url() 影響；
	 * 後台給使用者複製的網址必須和受保護資源中繼資料裡的 resource 完全一樣。
	 */
	public static function endpoint_url(): string {
		return YSOAuthUrls::resource_url();
	}

	/** rest_api_init：註冊路由。 */
	public static function register_routes(): void {
		register_rest_route(
			YS_MCP_REST_NAMESPACE,
			self::ROUTE,
			[
				[
					'methods'             => 'POST',
					'callback'            => [ self::class, 'handle' ],
					'permission_callback' => [ YSAuthenticator::class, 'authenticate' ],
				],
				[
					'methods'             => 'GET, PUT, PATCH, DELETE',
					'callback'            => [ self::class, 'method_not_allowed' ],
					'permission_callback' => '__return_true',
				],
			]
		);
	}

	/**
	 * 405。
	 *
	 * @param \WP_REST_Request $request 請求。
	 */
	public static function method_not_allowed( \WP_REST_Request $request ): \WP_REST_Response {
		unset( $request );
		$response = new \WP_REST_Response( YSProtocol::error( null, YSProtocol::INVALID_REQUEST, 'Method Not Allowed：這個端點只接受 POST（不提供 SSE 串流）。' ), 405 );
		$response->header( 'Allow', 'POST' );
		return $response;
	}

	/**
	 * POST：處理 JSON-RPC。
	 *
	 * @param \WP_REST_Request $request 請求。
	 */
	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		// 來源檢查（瀏覽器帶 Origin 時）。
		$origin = trim( (string) $request->get_header( 'origin' ) );
		if ( '' !== $origin && ! self::origin_allowed( $origin ) ) {
			return new \WP_REST_Response( YSProtocol::error( null, YSProtocol::FORBIDDEN_ORIGIN, 'Forbidden：不接受這個來源（Origin）的請求。' ), 403 );
		}

		// 大小限制。
		$length = (int) $request->get_header( 'content_length' );
		$body   = (string) $request->get_body();
		if ( $length > YSProtocol::MAX_INPUT_BYTES || strlen( $body ) > YSProtocol::MAX_INPUT_BYTES ) {
			return new \WP_REST_Response( YSProtocol::error( null, YSProtocol::TOO_LARGE, '請求太大：上限 1 MB。' ), 413 );
		}

		$decoded = json_decode( $body, true, 128 );
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			return new \WP_REST_Response( YSProtocol::error( null, YSProtocol::PARSE_ERROR, 'Parse error：內容不是有效的 JSON。' ), 400 );
		}
		if ( is_array( $decoded ) && [] !== $decoded && \YangSheep\MCP\Security\YSCanonicalJson::is_list( $decoded ) ) {
			return new \WP_REST_Response( YSProtocol::error( null, YSProtocol::INVALID_REQUEST, 'Invalid Request：不支援 JSON-RPC 批次。' ), 400 );
		}

		// 協定版本標頭（initialize 不檢查）。
		$method  = is_array( $decoded ) && isset( $decoded['method'] ) && is_string( $decoded['method'] ) ? $decoded['method'] : '';
		$version = trim( (string) $request->get_header( 'mcp_protocol_version' ) );
		if ( 'initialize' !== $method && '' !== $version && ! in_array( $version, YSProtocol::VERSIONS, true ) ) {
			$id = is_array( $decoded ) && isset( $decoded['id'] ) && ( is_string( $decoded['id'] ) || is_int( $decoded['id'] ) ) ? $decoded['id'] : null;
			return new \WP_REST_Response( YSProtocol::error( $id, YSProtocol::BAD_PROTOCOL, '不支援的 MCP-Protocol-Version：' . mb_substr( $version, 0, 40 ) . '（支援 ' . implode( '、', YSProtocol::VERSIONS ) . '）。' ), 400 );
		}

		$response = YSMcpServer::dispatch( $decoded );
		if ( null === $response ) {
			return new \WP_REST_Response( null, 202 );
		}
		return new \WP_REST_Response( $response, 200 );
	}

	/**
	 * rest_post_dispatch：本外掛路由加不快取標頭、401 加 WWW-Authenticate、WordPress 錯誤改成 JSON-RPC 格式。
	 *
	 * @param mixed            $result  回應。
	 * @param \WP_REST_Server  $server  伺服器。
	 * @param \WP_REST_Request $request 請求。
	 * @return mixed
	 */
	public static function filter_response( $result, $server, $request ) {
		unset( $server );
		if ( ! $result instanceof \WP_HTTP_Response || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}
		$route = (string) $request->get_route();
		if ( 0 !== strpos( $route, '/' . YS_MCP_REST_NAMESPACE ) && 0 !== strpos( $route, '/ys-mcp/' ) ) {
			return $result;
		}

		foreach ( self::NO_CACHE_HEADERS as $name => $value ) {
			$result->header( $name, $value );
		}
		do_action( 'litespeed_control_set_nocache', 'ys-mcp' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache 的 hook
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- 頁面快取外掛共用的常數
		}

		$status = (int) $result->get_status();
		$data   = $result->get_data();

		// MCP 以外的路由（OAuth 註冊、token、探索文件）：WordPress 自己的錯誤改成 OAuth 錯誤格式（RFC 6749 §5.2）。
		if ( self::full_route() !== untrailingslashit( $route ) ) {
			if ( $status >= 400 && is_array( $data ) && isset( $data['code'], $data['message'] ) && ! isset( $data['error'] ) ) {
				$result->set_data(
					[
						'error'             => 'invalid_request',
						'error_description' => 'rest_invalid_json' === $data['code'] ? '內容不是有效的 JSON。' : wp_strip_all_tags( (string) $data['message'] ),
					]
				);
			}
			return $result;
		}

		if ( 401 === $status ) {
			$invalid = is_array( $data ) && ! empty( $data['data']['invalid_token'] );
			$result->header( 'WWW-Authenticate', self::www_authenticate( $invalid ) );
			$result->set_data( YSProtocol::error( null, YSProtocol::UNAUTHORIZED, is_array( $data ) && isset( $data['message'] ) ? (string) $data['message'] : '需要有效的 YS MCP 代理金鑰。' ) );
			return $result;
		}

		// WordPress 自己的錯誤（{code, message, data}）改成 JSON-RPC。
		if ( $status >= 400 && is_array( $data ) && isset( $data['code'], $data['message'] ) && ! isset( $data['jsonrpc'] ) ) {
			$code = 'rest_invalid_json' === $data['code'] ? YSProtocol::PARSE_ERROR : YSProtocol::INVALID_REQUEST;
			$text = 'rest_invalid_json' === $data['code'] ? 'Parse error：內容不是有效的 JSON。' : wp_strip_all_tags( (string) $data['message'] );
			$result->set_data( YSProtocol::error( null, $code, $text ) );
		}
		return $result;
	}

	/**
	 * rest_pre_dispatch：超過 1 MB 的請求在 WordPress 解析 JSON 之前就回 413
	 * （WordPress 會先解析 JSON，壞掉的大內容會變成 400，也白白花時間解析）。
	 *
	 * @param mixed            $result  前面的結果。
	 * @param \WP_REST_Server  $server  伺服器。
	 * @param \WP_REST_Request $request 請求。
	 * @return mixed
	 */
	public static function pre_dispatch( $result, $server = null, $request = null ) {
		unset( $server );
		if ( null !== $result || ! $request instanceof \WP_REST_Request || self::full_route() !== untrailingslashit( (string) $request->get_route() ) ) {
			return $result;
		}
		$length = (int) $request->get_header( 'content_length' );
		if ( $length > YSProtocol::MAX_INPUT_BYTES || strlen( (string) $request->get_body() ) > YSProtocol::MAX_INPUT_BYTES ) {
			return new \WP_REST_Response( YSProtocol::error( null, YSProtocol::TOO_LARGE, '請求太大：上限 1 MB。' ), 413 );
		}
		return $result;
	}

	/**
	 * rest_json_encode_options：本端點的回應不跳脫中文與斜線（MCP 客戶端直接把文字給模型看，跳脫後又長又難讀）。
	 * PHP 預設仍會跳脫 U+2028／U+2029。
	 *
	 * @param int                   $options json_encode 選項。
	 * @param \WP_REST_Request|null $request 請求。
	 */
	public static function json_options( $options, $request = null ): int {
		$options = (int) $options;
		if ( $request instanceof \WP_REST_Request && 0 === strpos( (string) $request->get_route(), '/' . YS_MCP_REST_NAMESPACE . '/' ) ) {
			$options |= JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		}
		return $options;
	}

	/**
	 * rest_pre_serve_request：202 不送內容（WordPress 預設會印 "null"）。
	 *
	 * @param bool                  $served  是否已送出。
	 * @param \WP_HTTP_Response     $result  回應。
	 * @param \WP_REST_Request|null $request 請求。
	 * @param \WP_REST_Server|null  $server  伺服器。
	 * @return bool
	 */
	public static function serve_empty_body( $served, $result = null, $request = null, $server = null ) {
		unset( $server );
		if ( $served || ! $result instanceof \WP_HTTP_Response || ! $request instanceof \WP_REST_Request ) {
			return $served;
		}
		if ( self::full_route() === untrailingslashit( (string) $request->get_route() ) && 202 === (int) $result->get_status() ) {
			return true;
		}
		return $served;
	}

	/**
	 * WWW-Authenticate 標頭值。
	 *
	 * @param bool $invalid_token 有送金鑰但無效。
	 */
	public static function www_authenticate( bool $invalid_token ): string {
		$parts = [ 'Bearer realm="ys-mcp"' ];
		if ( $invalid_token ) {
			$parts[] = 'error="invalid_token"';
		}
		/**
		 * OAuth 受保護資源中繼資料網址（RFC 9728）。預設是本站的 /.well-known/oauth-protected-resource/…；
		 * 網站在反向代理後面、對外網址不同時可以換掉。回空字串＝不輸出。
		 *
		 * @param string $url 網址。
		 */
		$metadata = (string) apply_filters( 'ys_mcp_resource_metadata_url', YSOAuthUrls::protected_resource_metadata_url() );
		if ( '' !== $metadata ) {
			$parts[] = 'resource_metadata="' . esc_url_raw( $metadata ) . '"';
		}
		return implode( ', ', $parts );
	}

	/**
	 * Origin 是否允許：本站（home／siteurl）與設定裡列的來源。
	 *
	 * @param string $origin Origin 標頭。
	 */
	public static function origin_allowed( string $origin ): bool {
		$origin = strtolower( rtrim( $origin, '/' ) );
		if ( '' === $origin || 'null' === $origin ) {
			return false;
		}
		$allowed = [];
		foreach ( [ home_url(), site_url() ] as $url ) {
			$p = wp_parse_url( $url );
			if ( is_array( $p ) && ! empty( $p['scheme'] ) && ! empty( $p['host'] ) ) {
				$allowed[] = strtolower( $p['scheme'] . '://' . $p['host'] ) . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' );
			}
		}
		foreach ( explode( "\n", (string) YSSettings::get( 'allowed_origins' ) ) as $item ) {
			$item = trim( $item );
			if ( '' !== $item ) {
				$allowed[] = $item;
			}
		}
		return in_array( $origin, $allowed, true );
	}
}
