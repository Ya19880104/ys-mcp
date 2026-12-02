<?php
/**
 * MCP 端點的驗證（REST permission_callback）
 *
 * 接受兩種 Bearer：
 * 1. 代理金鑰：Authorization: Bearer ysmcp_…（主機把 Authorization 標頭吃掉時，也接受 X-YS-MCP-Key 標頭）。
 * 2. OAuth access token：Authorization: Bearer ysat_…（P2，交給 YSOAuthBearer 驗證：audience、代理、綁定使用者）。
 * 兩種通過後都設定 YSRequestContext（哪個代理）與 wp_set_current_user（代理綁定的使用者），之後是同一套閘門。
 * 不接受 cookie 登入、不接受應用程式密碼（Basic）：這兩種都沒有 Bearer，一律 401；
 * 就算 WordPress 已經從 cookie 或應用程式密碼認出使用者，也會被換成代理綁定的使用者。
 * 使用者只在這個路由的 permission_callback 裡切換，其他 REST 路由與頁面不會因為帶了 Bearer 而登入。
 *
 * 代理金鑰的檢查順序：金鑰格式 → 依 sha256 查代理（hash_equals 再比一次）→ 狀態 active → 未到期 → IP 白名單
 *          → 綁定的使用者存在（多站要是本站成員）→ wp_set_current_user(綁定的使用者)。
 * 金鑰正確但被停用、過期、IP 不符時寫一筆稽核（金鑰錯誤的不寫，避免被掃描洗表）。
 * 回給客戶端的 401 訊息都一樣，不透露是哪個條件不符。
 *
 * @package YangSheep\MCP\Auth
 */

namespace YangSheep\MCP\Auth;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\OAuth\YSOAuthCrypto;

defined( 'ABSPATH' ) || exit;

final class YSAuthenticator {

	/** 401 的錯誤代碼（filter_response 用它辨認，加上 WWW-Authenticate）。 */
	public const ERROR_CODE = 'ys_mcp_unauthorized';

	/**
	 * REST permission_callback。
	 *
	 * @param \WP_REST_Request $request 請求。
	 * @return true|\WP_Error
	 */
	public static function authenticate( \WP_REST_Request $request ) {
		// 同一個請求物件只驗一次：WordPress 回應前算 Allow 標頭（rest_send_allow_header）會再叫一次 permission_callback，
		// 不記住的話被拒的請求會寫兩筆稽核、成功的請求多查一次資料庫。用 WeakMap，請求物件釋放後不會被別的請求誤用。
		self::$memo ??= new \WeakMap();
		if ( isset( self::$memo[ $request ] ) ) {
			[ $result, $agent, $ip ] = self::$memo[ $request ];
			if ( true === $result && is_array( $agent ) ) {
				wp_set_current_user( (int) $agent['user_id'] );
				YSRequestContext::set( $agent, (string) $ip );
			}
			return $result;
		}
		$result                  = self::verify( $request );
		self::$memo[ $request ] = [ $result, YSRequestContext::agent(), YSRequestContext::ip() ];
		return $result;
	}

	/** @var \WeakMap<\WP_REST_Request, array{0: true|\WP_Error, 1: array<string, mixed>|null, 2: string}>|null 已驗過的請求。 */
	private static ?\WeakMap $memo = null;

	/**
	 * 實際驗證。
	 *
	 * @param \WP_REST_Request $request 請求。
	 * @return true|\WP_Error
	 */
	private static function verify( \WP_REST_Request $request ) {
		YSRequestContext::clear();

		// OAuth access token（ysat_…）。
		$bearer = self::bearer_value( self::raw_authorization( $request ) );
		if ( YSOAuthCrypto::looks_like( $bearer, YSOAuthCrypto::ACCESS_PREFIX ) ) {
			$verified = YSOAuthBearer::verify( $bearer );
			if ( ! is_array( $verified ) ) {
				return self::unauthorized( 'invalid' );
			}
			[ $agent, $ip ] = $verified;
			wp_set_current_user( (int) $agent['user_id'] );
			YSRequestContext::set( $agent, $ip );
			YSAgentRepository::touch( $agent, $ip );
			return true;
		}

		$key = self::extract_key( $request );
		if ( '' === $key ) {
			return self::unauthorized( '' === self::raw_authorization( $request ) ? 'missing' : 'invalid' );
		}

		$agent = YSAgentRepository::find_by_key( $key );
		if ( ! $agent ) {
			return self::unauthorized( 'invalid' );
		}

		$ip     = YSIpMatcher::client_ip();
		$reason = '';
		if ( YSAgentRepository::STATUS_ACTIVE !== (string) $agent['status'] ) {
			$reason = 'agent_disabled';
		} elseif ( ! empty( $agent['expires_at'] ) && strtotime( (string) $agent['expires_at'] . ' UTC' ) <= time() ) {
			$reason = 'key_expired';
		} elseif ( ! YSIpMatcher::allowed( $ip, (string) $agent['ip_allowlist'] ) ) {
			$reason = 'ip_not_allowed';
		} else {
			$user = get_userdata( (int) $agent['user_id'] );
			if ( ! $user || ( is_multisite() && ! is_user_member_of_blog( (int) $agent['user_id'] ) ) ) {
				$reason = 'user_missing';
			}
		}

		if ( '' !== $reason ) {
			YSAuditRepository::record(
				[
					'agent_id'   => (int) $agent['id'],
					'user_id'    => (int) $agent['user_id'],
					'ability'    => '',
					'result'     => YSAuditRepository::RESULT_DENIED,
					'error_code' => $reason,
					'message'    => self::reason_text( $reason ),
					'ip'         => $ip,
				]
			);
			return self::unauthorized( $reason );
		}

		wp_set_current_user( (int) $agent['user_id'] );
		YSRequestContext::set( $agent, $ip );
		YSAgentRepository::touch( $agent, $ip );
		return true;
	}

	/**
	 * 取出金鑰：Authorization: Bearer，退而求其次 X-YS-MCP-Key。
	 *
	 * @param \WP_REST_Request $request 請求。
	 */
	public static function extract_key( \WP_REST_Request $request ): string {
		$key = YSAgentKey::from_authorization_header( self::raw_authorization( $request ) );
		if ( '' !== $key ) {
			return $key;
		}
		$alt = trim( (string) $request->get_header( 'x_ys_mcp_key' ) );
		return YSAgentKey::looks_valid( $alt ) ? $alt : '';
	}

	/**
	 * Authorization: Bearer 後面的值（不檢查格式；不是 Bearer 時空字串）。
	 *
	 * @param string $header Authorization 標頭值。
	 */
	private static function bearer_value( string $header ): string {
		return preg_match( '/^Bearer\s+(\S+)$/i', trim( $header ), $m ) ? $m[1] : '';
	}

	/**
	 * 原始 Authorization 標頭（有些主機只放在 REDIRECT_HTTP_AUTHORIZATION）。
	 *
	 * @param \WP_REST_Request $request 請求。
	 */
	private static function raw_authorization( \WP_REST_Request $request ): string {
		$header = (string) $request->get_header( 'authorization' );
		if ( '' !== $header ) {
			return $header;
		}
		foreach ( [ 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ] as $server_key ) {
			if ( ! empty( $_SERVER[ $server_key ] ) && is_string( $_SERVER[ $server_key ] ) ) {
				return trim( sanitize_text_field( wp_unslash( $_SERVER[ $server_key ] ) ) );
			}
		}
		return '';
	}

	/**
	 * 給後台與稽核看的原因說明。
	 *
	 * @param string $reason 原因代碼。
	 */
	public static function reason_text( string $reason ): string {
		$map = [
			'agent_disabled' => '代理已停用或撤銷',
			'key_expired'    => '金鑰已過期',
			'ip_not_allowed' => '來源 IP 不在白名單',
			'user_missing'   => '綁定的使用者不存在或不是本站成員',
		];
		return $map[ $reason ] ?? '驗證失敗';
	}

	/**
	 * 統一的 401（訊息相同，不透露哪個條件不符；token 有送但不對時帶 error="invalid_token"）。
	 *
	 * @param string $reason 原因代碼（不回給客戶端）。
	 */
	private static function unauthorized( string $reason ): \WP_Error {
		return new \WP_Error(
			self::ERROR_CODE,
			'需要有效的 YS MCP 代理金鑰（Authorization: Bearer ysmcp_…）或 OAuth 存取權杖。',
			[
				'status'        => 401,
				'invalid_token' => 'missing' !== $reason,
			]
		);
	}
}
