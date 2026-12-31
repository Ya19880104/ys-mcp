<?php
/**
 * 授權端點：/wp-admin/admin-post.php?action=ys_mcp_authorize（GET 顯示同意頁、POST 送出決定）
 *
 * 放在 admin-post.php 而不是 REST：REST 路由沒有 nonce 時 WordPress 一律把請求當訪客，看不到登入 cookie。
 *
 * 檢查順序：
 * 1. client_id 存在、redirect_uri 與登錄值逐字相同——不符時只顯示錯誤頁、絕不轉址（防開放轉址）。
 * 2. response_type 必須是 code；PKCE 必須是 S256 且 challenge 格式正確；resource 有帶就必須是本站 MCP 端點
 *    （RFC 8707）。這些錯誤同樣只顯示錯誤頁：使用者看過同意頁、自己按了按鈕之後才會轉回客戶端
 *    （帶 error 或 code、原樣的 state、iss）。
 * 3. 未登入：轉到 wp-login，登入後回到這裡（參數原樣帶回）。
 * 4. GET：同意頁。顯示客戶端名稱、授權後回到的主機、要求的 scope、登入帳號，讓登入者選要連到哪個代理
 *    （只列綁定自己、啟用中、未到期的代理）；沒有代理就只顯示說明與取消。
 * 5. POST：驗 nonce（綁定這組參數）→ 拒絕就轉回 access_denied；允許時再確認選的代理仍綁定自己且可用，
 *    發 5 分鐘一次性授權碼（存 sha256，綁 client、redirect_uri、PKCE challenge、代理、使用者、resource）。
 *
 * 回呼主機（sec1）：設定了「允許的回呼主機」時，清單外的主機在第 1 步就停在錯誤頁。不是內建信任主機
 * （YSRedirectUriPolicy::TRUSTED_HOSTS）時，同意頁顯示紅色警告，POST 允許時必須帶 trust_site=1（勾選「我確認信任這個網站」），
 * 沒勾就重新顯示同意頁。
 *
 * 頁面不准被嵌入（X-Frame-Options: DENY、CSP frame-ancestors 'none'），不快取、不送 Referer。
 *
 * 存取政策（0.2.0-beta.2）：登入者不被 MCP 存取政策允許時，同意頁不列任何代理、說明「目前不能使用 MCP」；
 * POST 一樣擋下並寫稽核。代理旁的工具數是有效工具數（授權經權限上限過濾後）。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;

defined( 'ABSPATH' ) || exit;

final class YSAuthorizeEndpoint {

	/** admin-post 的 action。 */
	public const ACTION = 'ys_mcp_authorize';

	/** nonce 欄位名稱。 */
	public const NONCE_FIELD = '_ys_mcp_nonce';

	/** 請求參數與長度上限。 */
	private const PARAMS = [
		'response_type'         => 20,
		'client_id'             => 64,
		'redirect_uri'          => 512,
		'scope'                 => 500,
		'state'                 => 1024,
		'code_challenge'        => 128,
		'code_challenge_method' => 10,
		'resource'              => 500,
	];

	/**
	 * admin_post_(nopriv_)ys_mcp_authorize。
	 */
	public static function handle(): void {
		self::security_headers();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 只比對
		$is_post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === strtoupper( (string) $_SERVER['REQUEST_METHOD'] );
		// phpcs:ignore WordPress.Security.NonceVerification -- GET 是 OAuth 授權請求；POST 在下面驗 nonce
		$p = self::params( $is_post ? $_POST : $_GET );

		// 1. 客戶端與 redirect_uri：不符就停在這裡，不轉址。
		$client = YSClientRepository::find( $p['client_id'] );
		if ( ! $client ) {
			self::fatal( __( '找不到這個 OAuth 客戶端（client_id 不存在或已被清理）。請回到 AI 客戶端重新連線。', 'ys-mcp' ) );
		}
		if ( ! YSClientRepository::has_redirect_uri( $client, $p['redirect_uri'] ) ) {
			self::fatal( __( '授權後要回到的網址（redirect_uri）和這個客戶端登錄的不符，為了安全已停止。', 'ys-mcp' ) );
		}
		if ( ! YSRedirectUriPolicy::host_allowed( $p['redirect_uri'], (string) \YangSheep\MCP\Database\YSSettings::get( 'oauth_redirect_hosts' ) ) ) {
			self::fatal( sprintf( /* translators: %s: 主機 */ __( '授權後要回到的主機「%s」不在這個網站允許的回呼主機清單裡，為了安全已停止。請網站管理員到 YS MCP 設定確認。', 'ys-mcp' ), YSRedirectUriPolicy::display_host( $p['redirect_uri'] ) ) );
		}

		// 2. 參數錯誤也停在錯誤頁、不自動轉址：開放動態註冊時任何人都能登記回呼網址，
		//    使用者還沒看過同意頁就自動轉走等於開放轉址（RFC 9700 §4.11.2）。正常的客戶端不會送錯這些參數。
		if ( 'code' !== $p['response_type'] ) {
			self::fatal( __( '不支援的 response_type（只支援 code）。請回到 AI 客戶端重新連線。', 'ys-mcp' ) );
		}
		if ( 'S256' !== $p['code_challenge_method'] || ! YSOAuthCrypto::valid_challenge( $p['code_challenge'] ) ) {
			self::fatal( __( '這個連線請求沒有使用 PKCE（code_challenge_method 必須是 S256），為了安全已停止。', 'ys-mcp' ) );
		}
		if ( '' !== $p['resource'] && ! YSOAuthUrls::accepted_resource( $p['resource'] ) ) {
			self::fatal( __( '連線請求的 resource 不是這個網站的 MCP 端點，為了安全已停止。', 'ys-mcp' ) );
		}

		// 3. 未登入：先登入再回來。
		if ( ! is_user_logged_in() ) {
			if ( $is_post ) {
				self::fatal( __( '登入狀態已失效，請回到 AI 客戶端重新連線。', 'ys-mcp' ), 403 );
			}
			wp_safe_redirect( wp_login_url( self::self_url( $p ) ) );
			exit;
		}

		$user   = wp_get_current_user();
		$agents = self::agents_for( (int) $user->ID );

		// 4. 同意頁。
		if ( ! $is_post ) {
			self::render( $p, $client, $user, $agents );
			exit;
		}

		// 5. 送出決定。
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) && is_string( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::nonce_action( $p ) ) ) {
			self::fatal( __( '這個授權頁已過期或不是從本站送出的，請回到 AI 客戶端重新連線。', 'ys-mcp' ), 403 );
		}
		$decision = isset( $_POST['decision'] ) && is_string( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		if ( 'approve' !== $decision ) {
			YSOAuthAudit::record(
				YSOAuthAudit::DENIED,
				YSAuditRepository::RESULT_DENIED,
				[
					'user_id' => (int) $user->ID,
					'client'  => $client,
					'message' => __( '使用者在同意頁按了拒絕', 'ys-mcp' ),
				]
			);
			self::redirect_error( $p, 'access_denied', __( '使用者拒絕授權。', 'ys-mcp' ) );
		}

		$agent_id = isset( $_POST['agent_id'] ) && is_scalar( $_POST['agent_id'] ) ? absint( $_POST['agent_id'] ) : 0;
		// 存取政策（0.2.0-beta.2）：帳號不被允許時不能授權（agents_for 也已經是空的；這裡另外寫清楚原因）。
		if ( ! YSAccessPolicy::user_allowed( (int) $user->ID ) ) {
			YSOAuthAudit::record(
				YSOAuthAudit::AUTHORIZE_REFUSED,
				YSAuditRepository::RESULT_DENIED,
				[
					'agent_id' => $agent_id,
					'user_id'  => (int) $user->ID,
					'client'   => $client,
					'message'  => sprintf( /* translators: %s: 代碼 */ __( '帳號不在 MCP 存取政策裡，不能授權（%s）', 'ys-mcp' ), YSAccessPolicy::DENY_USER ),
				]
			);
			self::fatal( __( '你的帳號目前不能使用 MCP（不在網站的 MCP 存取政策裡）。請網站管理員到「YS 工具箱 → MCP 系統設定 → 存取政策」允許你的帳號或角色。', 'ys-mcp' ), 403 );
		}
		if ( ! isset( $agents[ $agent_id ] ) ) {
			YSOAuthAudit::record(
				YSOAuthAudit::AUTHORIZE_REFUSED,
				YSAuditRepository::RESULT_DENIED,
				[
					'agent_id' => $agent_id,
					'user_id'  => (int) $user->ID,
					'client'   => $client,
					'message'  => __( '選擇的代理不存在、未啟用、已到期或不是綁定這個帳號', 'ys-mcp' ),
				]
			);
			self::fatal( __( '選擇的代理不能用（不存在、未啟用、已到期，或不是綁定你的帳號）。請重新整理授權頁再選一次。', 'ys-mcp' ), 403 );
		}

		// 不是內建信任的回呼主機：一定要勾「我確認信任這個網站」。
		$trusted = YSRedirectUriPolicy::is_trusted( $p['redirect_uri'] );
		if ( ! $trusted ) {
			$confirmed = isset( $_POST['trust_site'] ) && is_string( $_POST['trust_site'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['trust_site'] ) );
			if ( ! $confirmed ) {
				self::render( $p, $client, $user, $agents, __( '這個客戶端授權後會回到不常見的網站，請先勾選「我確認信任這個網站」再按允許；不認識這個網站就按拒絕。', 'ys-mcp' ) );
				exit;
			}
		}

		$code = YSCodeRepository::issue(
			[
				'client_id'      => (string) $client['client_id'],
				'agent_id'       => $agent_id,
				'user_id'        => (int) $user->ID,
				'redirect_uri'   => $p['redirect_uri'],
				'code_challenge' => $p['code_challenge'],
				'scope'          => YSOAuthUrls::normalize_scope( $p['scope'] ),
				'resource'       => YSOAuthUrls::resource_url(),
			]
		);
		if ( null === $code ) {
			self::redirect_error( $p, 'server_error', __( '授權碼寫入資料庫失敗，這次沒有完成授權。請重新開始授權。', 'ys-mcp' ) );
		}

		YSOAuthAudit::record(
			YSOAuthAudit::AUTHORIZED,
			YSAuditRepository::RESULT_SUCCESS,
			[
				'agent_id' => $agent_id,
				'user_id'  => (int) $user->ID,
				'client'   => $client,
				'message'  => sprintf(
					$trusted
						/* translators: 1: 代理名稱 2: 主機 */
						? __( '已授權連到代理「%1$s」，回到 %2$s', 'ys-mcp' )
						/* translators: 1: 代理名稱 2: 主機 */
						: __( '已授權連到代理「%1$s」，回到 %2$s（不是內建信任的回呼主機，使用者已勾選確認信任）', 'ys-mcp' ),
					(string) $agents[ $agent_id ]['name'],
					YSRedirectUriPolicy::display_host( $p['redirect_uri'] )
				),
			]
		);

		self::redirect_to_client( $p, [ 'code' => $code ] );
	}

	/**
	 * 取參數：只收字串、原樣保留（state 要原樣回傳，redirect_uri 要逐字比對），超過長度就當空的。
	 *
	 * @param array<string, mixed> $source  $_GET、$_POST（WordPress 加過斜線）或 REST 的查詢參數（已去斜線）。
	 * @param bool                 $slashed 來源是否加過斜線。
	 * @return array<string, string>
	 */
	private static function params( array $source, bool $slashed = true ): array {
		$out = [];
		foreach ( self::PARAMS as $key => $max ) {
			$raw         = isset( $source[ $key ] ) && is_string( $source[ $key ] ) ? $source[ $key ] : '';
			$value       = $slashed ? (string) wp_unslash( $raw ) : $raw;
			$out[ $key ] = strlen( $value ) <= $max && ! preg_match( '/[\x00-\x1f\x7f]/', $value ) ? $value : '';
		}
		return $out;
	}

	/**
	 * 綁定這組參數的 nonce action（換了客戶端、回呼網址、PKCE、state 任何一個都不能沿用）。
	 *
	 * @param array<string, string> $p 參數。
	 */
	public static function nonce_action( array $p ): string {
		return 'ys_mcp_authorize|' . hash( 'sha256', (string) wp_json_encode( $p ) );
	}

	/**
	 * 這個登入者能選的代理：帳號被存取政策允許、綁定自己、啟用中、未到期（ID => 代理列）。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return array<int, array<string, mixed>>
	 */
	public static function agents_for( int $user_id ): array {
		if ( $user_id <= 0 || ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) || ! YSAccessPolicy::user_allowed( $user_id ) ) {
			return [];
		}
		$out = [];
		foreach ( YSAgentRepository::active_for_user( $user_id ) as $agent ) {
			if ( ! empty( $agent['expires_at'] ) && strtotime( (string) $agent['expires_at'] . ' UTC' ) <= time() ) {
				continue;
			}
			$out[ (int) $agent['id'] ] = $agent;
		}
		return $out;
	}

	/**
	 * 授權端點自己的網址（登入後回來用；參數原樣帶回）。
	 *
	 * @param array<string, string> $p 參數。
	 */
	private static function self_url( array $p ): string {
		$args = [ 'action' => self::ACTION ];
		foreach ( $p as $key => $value ) {
			if ( '' !== $value ) {
				$args[ $key ] = $value;
			}
		}
		return admin_url( 'admin-post.php' ) . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * 轉回客戶端（redirect_uri 已逐字比對過）：附上參數與 state、iss（RFC 9207）。
	 *
	 * @param array<string, string> $p    參數。
	 * @param array<string, string> $args 要帶的參數（code 或 error）。
	 */
	private static function redirect_to_client( array $p, array $args ): void {
		if ( '' !== $p['state'] ) {
			$args['state'] = $p['state'];
		}
		$args['iss'] = YSOAuthUrls::issuer();
		$uri         = $p['redirect_uri'];
		$location    = $uri . ( false === strpos( $uri, '?' ) ? '?' : '&' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
		nocache_headers();
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- redirect_uri 已與客戶端登錄值逐字比對
		wp_redirect( $location, 302, 'YS MCP' );
		exit;
	}

	/**
	 * 錯誤轉回客戶端。
	 *
	 * @param array<string, string> $p           參數。
	 * @param string                $error       OAuth 錯誤代碼。
	 * @param string                $description 說明。
	 */
	private static function redirect_error( array $p, string $error, string $description = '' ): void {
		$args = [ 'error' => $error ];
		if ( '' !== $description ) {
			$args['error_description'] = $description;
		}
		self::redirect_to_client( $p, $args );
	}

	/**
	 * 不能轉址的錯誤：顯示錯誤頁。
	 *
	 * @param string $message 訊息。
	 * @param int    $status  HTTP 狀態碼。
	 */
	private static function fatal( string $message, int $status = 400 ): void {
		wp_die( esc_html( $message ), esc_html__( 'YS MCP 授權錯誤', 'ys-mcp' ), [ 'response' => $status ] );
		exit;
	}

	/** 不准嵌入、不快取、不送 Referer。 */
	private static function security_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
	}

	/**
	 * 同意頁。
	 *
	 * @param array<string, string>            $p      參數。
	 * @param array<string, mixed>             $client 客戶端。
	 * @param \WP_User                         $user   登入者。
	 * @param array<int, array<string, mixed>> $agents 可選的代理。
	 * @param string                           $error  要顯示在頁首的錯誤（重新顯示時用）。
	 */
	private static function render( array $p, array $client, \WP_User $user, array $agents, string $error = '' ): void {
		YSAdminUi::register_styles();
		wp_register_style( 'ys-mcp-consent', YS_MCP_PLUGIN_URL . 'assets/css/ys-mcp-consent.css', [ 'ys-admin-ui' ], YS_MCP_VERSION );

		// 工具數＝有效工具數（授權經存取政策的權限上限過濾後）。
		$grant_counts = [];
		foreach ( array_keys( $agents ) as $agent_id ) {
			$grant_counts[ $agent_id ] = count( YSAccessPolicy::filter_grants( (int) $user->ID, YSGrantRepository::for_agent( (int) $agent_id ) ) );
		}

		$ys_mcp = [
			'params'       => $p,
			'client'       => $client,
			'client_name'  => '' !== (string) $client['client_name'] ? (string) $client['client_name'] : __( '未命名的客戶端', 'ys-mcp' ),
			'host'         => YSRedirectUriPolicy::display_host( $p['redirect_uri'] ),
			'loopback'     => YSRedirectUriPolicy::is_loopback( $p['redirect_uri'] ),
			'trusted'      => YSRedirectUriPolicy::is_trusted( $p['redirect_uri'] ),
			'error'        => $error,
			'scope'        => '' !== trim( $p['scope'] ) ? trim( $p['scope'] ) : YSOAuthUrls::SCOPE,
			'issued_scope' => YSOAuthUrls::normalize_scope( $p['scope'] ),
			'user'         => $user,
			'agents'       => $agents,
			'grant_counts' => $grant_counts,
			'policy_ok'    => YSAccessPolicy::user_allowed( (int) $user->ID ),
			'connect_url'  => admin_url( 'admin.php?page=' . \YangSheep\MCP\Admin\YSConnectPage::PAGE_SLUG ),
			'site_name'    => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'form_action'  => admin_url( 'admin-post.php' ),
			'nonce_action' => self::nonce_action( $p ),
			'nonce_field'  => self::NONCE_FIELD,
			'action'       => self::ACTION,
		];
		status_header( '' === $error ? 200 : 400 );
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		( static function ( array $ys_mcp ) {
			include YS_MCP_PLUGIN_DIR . 'templates/oauth/consent.php';
		} )( $ys_mcp );
	}

	/**
	 * REST 的 GET ys-mcp/v1/oauth/authorize：轉到真正的授權端點（參數原樣帶過去）。
	 *
	 * @param \WP_REST_Request $request 請求。
	 */
	public static function rest_redirect( \WP_REST_Request $request ): \WP_REST_Response {
		$p      = self::params( (array) $request->get_query_params(), false );
		$args   = array_filter( $p, static fn( $v ) => '' !== $v );
		$target = YSOAuthUrls::authorize_url() . ( $args ? '&' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) : '' );
		$response = new \WP_REST_Response( null, 302 );
		$response->header( 'Location', $target );
		return $response;
	}
}
