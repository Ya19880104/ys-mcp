<?php
/**
 * token 端點：POST /wp-json/ys-mcp/v1/oauth/token（application/x-www-form-urlencoded，也收 JSON）
 *
 * authorization_code：
 *   client 存在 → 搶下授權碼（一次性；已用過＝重用 → 撤銷這次授權發出的整條鏈）→ 未過期 → client 相同
 *   → redirect_uri 逐字相同 → PKCE S256 → resource（有帶時）相同 → 代理仍可用、仍綁定同一個使用者 → 發一組權杖。
 * refresh_token（輪替）：
 *   active：條件式 UPDATE 搶下舊的一組（記下接手者），發新的一組；舊的 access 同時失效。
 *   rotated 且在 30 秒寬限期內：當成「回應沒收到的重試」，換發新的一組，前一次發的那組標成 replaced。
 *   rotated 超過寬限期、或 replaced 的 refresh 又出現：重用 → 撤銷整條鏈並寫稽核。
 * 代理停用、改綁、使用者不存在時一律拒絕並撤銷這條鏈。
 *
 * 只有 public client：不驗 client secret（沒有發），client_id 從內容或 Basic 標頭的帳號欄取。
 * 回應一律 Cache-Control: no-store。錯誤用 RFC 6749 §5.2 格式。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Audit\YSAuditRepository;

defined( 'ABSPATH' ) || exit;

final class YSTokenEndpoint {

	/** 請求內容上限（bytes）。 */
	private const MAX_BODY = 16384;

	/**
	 * POST /oauth/token。
	 *
	 * @param \WP_REST_Request $request 請求。
	 */
	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return self::error( 'invalid_request', __( '請求內容太大。', 'ys-mcp' ), 413 );
		}
		$params = self::params( $request );
		if ( is_wp_error( $params ) ) {
			return self::error( 'invalid_request', $params->get_error_message() );
		}

		$client = YSClientRepository::find( $params['client_id'] );
		if ( ! $client ) {
			return self::error( 'invalid_client', __( '不認得這個 client_id，請重新註冊客戶端。', 'ys-mcp' ), 401 );
		}

		switch ( $params['grant_type'] ) {
			case 'authorization_code':
				return self::authorization_code( $params, $client );
			case 'refresh_token':
				if ( ! in_array( 'refresh_token', explode( ' ', (string) $client['grant_types'] ), true ) ) {
					return self::error( 'unauthorized_client', __( '這個客戶端沒有登記 refresh_token。', 'ys-mcp' ) );
				}
				return self::refresh_token( $params, $client );
		}
		return self::error( 'unsupported_grant_type', __( '只支援 authorization_code 與 refresh_token。', 'ys-mcp' ) );
	}

	/**
	 * 取參數：表單或 JSON 內容（不看網址查詢字串），只收字串；client_id 也可以放在 Basic 標頭。
	 *
	 * @param \WP_REST_Request $request 請求。
	 * @return array<string, string>|\WP_Error
	 */
	private static function params( \WP_REST_Request $request ) {
		$source = $request->get_body_params();
		if ( ! is_array( $source ) || [] === $source ) {
			$json   = $request->get_json_params();
			$source = is_array( $json ) ? $json : [];
		}
		$out = [];
		foreach ( [ 'grant_type', 'code', 'redirect_uri', 'code_verifier', 'client_id', 'refresh_token', 'resource', 'scope' ] as $key ) {
			$value = $source[ $key ] ?? '';
			if ( ! is_string( $value ) ) {
				return new \WP_Error( 'ys_mcp_oauth_param', sprintf( /* translators: %s: 參數名 */ __( '參數 %s 格式不正確。', 'ys-mcp' ), $key ) );
			}
			$out[ $key ] = strlen( $value ) <= 2048 ? $value : '';
		}

		$basic = self::basic_client_id( (string) $request->get_header( 'authorization' ) );
		if ( '' !== $basic ) {
			if ( '' !== $out['client_id'] && ! hash_equals( $out['client_id'], $basic ) ) {
				return new \WP_Error( 'ys_mcp_oauth_param', __( 'client_id 不一致。', 'ys-mcp' ) );
			}
			$out['client_id'] = $basic;
		}
		return $out;
	}

	/**
	 * Basic 標頭裡的 client_id（public client 偶爾仍會這樣送；密碼欄忽略）。
	 *
	 * @param string $header Authorization 標頭。
	 */
	private static function basic_client_id( string $header ): string {
		if ( ! preg_match( '/^Basic\s+([A-Za-z0-9+\/=]+)$/i', trim( $header ), $m ) ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 解 HTTP Basic，不是混淆
		$decoded = base64_decode( $m[1], true );
		if ( false === $decoded || false === strpos( $decoded, ':' ) ) {
			return '';
		}
		return rawurldecode( (string) strstr( $decoded, ':', true ) );
	}

	/**
	 * authorization_code。
	 *
	 * @param array<string, string> $params 參數。
	 * @param array<string, mixed>  $client 客戶端。
	 */
	private static function authorization_code( array $params, array $client ): \WP_REST_Response {
		if ( '' === $params['code'] || '' === $params['code_verifier'] || '' === $params['redirect_uri'] ) {
			return self::error( 'invalid_request', __( '缺少 code、code_verifier 或 redirect_uri。', 'ys-mcp' ) );
		}

		[ $state, $row ] = YSCodeRepository::claim( $params['code'] );
		if ( 'unknown' === $state || null === $row ) {
			return self::error( 'invalid_grant', __( '授權碼無效。', 'ys-mcp' ) );
		}
		if ( 'reused' === $state ) {
			$n = YSTokenRepository::revoke_family( (string) $row['family_id'] );
			YSOAuthAudit::record(
				YSOAuthAudit::CODE_REUSE,
				YSAuditRepository::RESULT_DENIED,
				[
					'agent_id' => (int) $row['agent_id'],
					'user_id'  => (int) $row['user_id'],
					'client'   => $client,
					'message'  => sprintf( /* translators: %s: 幾組 */ __( '同一個授權碼被兌換第二次，已撤銷這次授權發出的權杖（%s 組）', 'ys-mcp' ), $n ),
				]
			);
			return self::error( 'invalid_grant', __( '授權碼已經用過。', 'ys-mcp' ) );
		}

		if ( ! hash_equals( (string) $row['client_id'], (string) $client['client_id'] ) ) {
			return self::error( 'invalid_grant', __( '授權碼不是發給這個客戶端的。', 'ys-mcp' ) );
		}
		if ( strtotime( (string) $row['expires_at'] . ' UTC' ) <= time() ) {
			return self::error( 'invalid_grant', __( '授權碼已過期，請重新授權。', 'ys-mcp' ) );
		}
		if ( ! hash_equals( (string) $row['redirect_uri'], $params['redirect_uri'] ) ) {
			return self::error( 'invalid_grant', __( 'redirect_uri 和授權時的不同。', 'ys-mcp' ) );
		}
		if ( ! YSOAuthCrypto::verify_pkce( $params['code_verifier'], (string) $row['code_challenge'] ) ) {
			return self::error( 'invalid_grant', __( 'PKCE 驗證失敗（code_verifier 不符）。', 'ys-mcp' ) );
		}
		if ( '' !== $params['resource'] && ! YSOAuthUrls::same_resource( $params['resource'], (string) $row['resource'] ) ) {
			return self::error( 'invalid_target', __( 'resource 和授權時的不同。', 'ys-mcp' ) );
		}

		$reason = self::binding_problem( (int) $row['agent_id'], (int) $row['user_id'] );
		if ( '' !== $reason ) {
			YSOAuthAudit::record(
				YSOAuthAudit::GRANT_INVALID,
				YSAuditRepository::RESULT_DENIED,
				[
					'agent_id' => (int) $row['agent_id'],
					'user_id'  => (int) $row['user_id'],
					'client'   => $client,
					'message'  => sprintf( /* translators: %s: 原因 */ __( '兌換授權碼時代理已不能用：%s', 'ys-mcp' ), $reason ),
				]
			);
			return self::error( 'invalid_grant', __( '這個連線的代理已停用或改變，請重新授權。', 'ys-mcp' ) );
		}

		$pair = YSTokenRepository::issue(
			[
				'family_id'    => (string) $row['family_id'],
				'parent_id'    => 0,
				'client_id'    => (string) $client['client_id'],
				'agent_id'     => (int) $row['agent_id'],
				'user_id'      => (int) $row['user_id'],
				'scope'        => (string) $row['scope'],
				'resource'     => (string) $row['resource'],
				'last_used_at' => gmdate( 'Y-m-d H:i:s' ),
			]
		);
		if ( null === $pair ) {
			return self::error( 'server_error', __( '權杖寫入資料庫失敗，這次沒有發出權杖；授權碼已經用掉，請重新授權。', 'ys-mcp' ), 500 );
		}
		// 發完再確認：兌換的同時有人重用這個授權碼，就把剛發的也撤銷。
		if ( YSCodeRepository::is_reused( (int) $row['id'] ) ) {
			YSTokenRepository::revoke_family( (string) $row['family_id'] );
			return self::error( 'invalid_grant', __( '授權碼已經用過。', 'ys-mcp' ) );
		}

		YSClientRepository::touch( $client );
		YSOAuthAudit::record(
			YSOAuthAudit::TOKEN_ISSUED,
			YSAuditRepository::RESULT_SUCCESS,
			[
				'agent_id' => (int) $row['agent_id'],
				'user_id'  => (int) $row['user_id'],
				'client'   => $client,
				'message'  => __( '以授權碼發放 access／refresh token', 'ys-mcp' ),
			]
		);
		return self::token_response( $pair, (string) $row['scope'] );
	}

	/**
	 * refresh_token。
	 *
	 * @param array<string, string> $params 參數。
	 * @param array<string, mixed>  $client 客戶端。
	 */
	private static function refresh_token( array $params, array $client ): \WP_REST_Response {
		if ( '' === $params['refresh_token'] ) {
			return self::error( 'invalid_request', __( '缺少 refresh_token。', 'ys-mcp' ) );
		}
		$row = YSTokenRepository::find_by_refresh( $params['refresh_token'] );
		if ( ! $row || ! hash_equals( (string) $row['client_id'], (string) $client['client_id'] ) ) {
			return self::error( 'invalid_grant', __( 'refresh token 無效。', 'ys-mcp' ) );
		}
		if ( '' !== $params['resource'] && ! YSOAuthUrls::same_resource( $params['resource'], (string) $row['resource'] ) ) {
			return self::error( 'invalid_target', __( 'resource 和授權時的不同。', 'ys-mcp' ) );
		}

		$status = (string) $row['status'];
		if ( YSTokenRepository::STATUS_REVOKED === $status ) {
			return self::error( 'invalid_grant', __( 'refresh token 已撤銷，請重新授權。', 'ys-mcp' ) );
		}
		if ( YSTokenRepository::STATUS_REPLACED === $status ) {
			return self::reuse_detected( $row, $client, __( '已被重試換掉的 refresh token 又被使用', 'ys-mcp' ) );
		}
		if ( strtotime( (string) $row['refresh_expires_at'] . ' UTC' ) <= time() ) {
			return self::error( 'invalid_grant', __( 'refresh token 已過期，請重新授權。', 'ys-mcp' ) );
		}

		$reason = self::binding_problem( (int) $row['agent_id'], (int) $row['user_id'] );
		if ( '' !== $reason ) {
			YSTokenRepository::revoke_family( (string) $row['family_id'] );
			YSOAuthAudit::record(
				YSOAuthAudit::GRANT_INVALID,
				YSAuditRepository::RESULT_DENIED,
				[
					'agent_id' => (int) $row['agent_id'],
					'user_id'  => (int) $row['user_id'],
					'client'   => $client,
					'message'  => sprintf( /* translators: %s: 原因 */ __( '換發 token 時代理已不能用：%s；已撤銷這條連線', 'ys-mcp' ), $reason ),
				]
			);
			return self::error( 'invalid_grant', __( '這個連線的代理已停用或改變，請重新授權。', 'ys-mcp' ) );
		}

		if ( YSTokenRepository::STATUS_ACTIVE === $status ) {
			$successor = YSOAuthCrypto::generate( YSOAuthCrypto::REFRESH_PREFIX );
			$spent     = YSTokenRepository::spend( (int) $row['id'], YSOAuthCrypto::hash( $successor ) );
			if ( false === $spent ) {
				return self::error( 'server_error', __( '換發時寫入資料庫失敗，這次沒有發出新的權杖。請用同一個 refresh token 再換一次；換不到就重新授權。', 'ys-mcp' ), 500 );
			}
			if ( 1 === $spent ) {
				$pair = YSTokenRepository::issue( self::grant_from( $row, (int) $row['id'] ), $successor );
				if ( null === $pair ) {
					YSTokenRepository::unspend( (int) $row['id'] );
					return self::error( 'server_error', __( '換發時寫入資料庫失敗，這次沒有發出新的權杖。請用同一個 refresh token 再換一次；換不到就重新授權。', 'ys-mcp' ), 500 );
				}
				if ( ! hash_equals( YSTokenRepository::successor_hash( (int) $row['id'] ), YSOAuthCrypto::hash( $successor ) ) ) {
					// 寫入期間被重試接手：這組作廢，只留一組活的。
					YSTokenRepository::revoke_pair( (int) $pair['id'] );
					return self::error( 'temporarily_unavailable', __( '同一個 refresh token 同時有另一個換發請求，這次沒有發出可用的權杖。請用同一個 refresh token 再換一次。', 'ys-mcp' ), 503 );
				}
				return self::issued( $pair, $row, $client, __( '以 refresh token 輪替發放', 'ys-mcp' ) );
			}
			// 被同時進來的另一個請求搶先換掉：重新讀，照 rotated 處理。
			$row = YSTokenRepository::find( (int) $row['id'] );
			if ( ! $row || YSTokenRepository::STATUS_ROTATED !== (string) $row['status'] ) {
				return self::error( 'invalid_grant', __( 'refresh token 無效。', 'ys-mcp' ) );
			}
		}

		if ( YSTokenRepository::STATUS_ROTATED === (string) $row['status'] ) {
			$rotated_at = strtotime( (string) $row['rotated_at'] . ' UTC' );
			if ( $rotated_at && ( time() - $rotated_at ) <= YSTokenRepository::REFRESH_GRACE ) {
				return self::retry( $row, $client );
			}
			return self::reuse_detected( $row, $client, __( '已輪替過的 refresh token 在寬限期後又被使用', 'ys-mcp' ) );
		}
		return self::error( 'invalid_grant', __( 'refresh token 無效。', 'ys-mcp' ) );
	}

	/**
	 * 寬限期內的重試：換發新的一組，前一次發的那組標成 replaced。
	 *
	 * @param array<string, mixed> $row    換過的那組。
	 * @param array<string, mixed> $client 客戶端。
	 */
	private static function retry( array $row, array $client ): \WP_REST_Response {
		$previous = (string) $row['successor_hash'];
		if ( '' !== $previous ) {
			$current = YSTokenRepository::find_by_refresh_hash( $previous );
			if ( $current && YSTokenRepository::STATUS_ACTIVE !== (string) $current['status'] ) {
				// 接手的那組已經被用來換過（或已撤銷）：舊的 refresh 不可能是正常重試。
				return self::reuse_detected( $row, $client, __( '接手的 refresh token 已被使用後，舊的又出現', 'ys-mcp' ) );
			}
		}
		$successor = YSOAuthCrypto::generate( YSOAuthCrypto::REFRESH_PREFIX );
		$claimed   = YSTokenRepository::claim_retry( (int) $row['id'], $previous, YSOAuthCrypto::hash( $successor ) );
		if ( false === $claimed ) {
			return self::error( 'server_error', __( '換發時寫入資料庫失敗，這次沒有發出新的權杖。請用同一個 refresh token 再換一次；換不到就重新授權。', 'ys-mcp' ), 500 );
		}
		if ( 0 === $claimed ) {
			return self::error( 'temporarily_unavailable', __( '同一個 refresh token 同時有另一個換發請求，這次沒有發出可用的權杖。請用同一個 refresh token 再換一次。', 'ys-mcp' ), 503 );
		}
		if ( '' !== $previous ) {
			YSTokenRepository::mark_replaced( $previous );
		}
		$pair = YSTokenRepository::issue( self::grant_from( $row, (int) $row['id'] ), $successor );
		if ( null === $pair ) {
			return self::error( 'server_error', __( '換發時寫入資料庫失敗，這次沒有發出新的權杖。請用同一個 refresh token 再換一次；換不到就重新授權。', 'ys-mcp' ), 500 );
		}
		if ( ! hash_equals( YSTokenRepository::successor_hash( (int) $row['id'] ), YSOAuthCrypto::hash( $successor ) ) ) {
			YSTokenRepository::revoke_pair( (int) $pair['id'] );
			return self::error( 'temporarily_unavailable', __( '同一個 refresh token 同時有另一個換發請求，這次沒有發出可用的權杖。請用同一個 refresh token 再換一次。', 'ys-mcp' ), 503 );
		}
		return self::issued( $pair, $row, $client, __( '寬限期內重送同一個 refresh token（視為回應遺失的重試），換發新的一組並作廢前一組', 'ys-mcp' ) );
	}

	/**
	 * refresh 重用：撤銷整條鏈、寫稽核、回 invalid_grant。
	 *
	 * @param array<string, mixed> $row    被重用的那組。
	 * @param array<string, mixed> $client 客戶端。
	 * @param string               $why    原因。
	 */
	private static function reuse_detected( array $row, array $client, string $why ): \WP_REST_Response {
		$n = YSTokenRepository::revoke_family( (string) $row['family_id'] );
		YSOAuthAudit::record(
			YSOAuthAudit::REFRESH_REUSE,
			YSAuditRepository::RESULT_DENIED,
			[
				'agent_id' => (int) $row['agent_id'],
				'user_id'  => (int) $row['user_id'],
				'client'   => $client,
				'message'  => sprintf( /* translators: 1: 發生什麼 2: 幾組 */ __( '%1$s，疑似外洩，已撤銷整條連線（%2$s 組）', 'ys-mcp' ), $why, $n ),
			]
		);
		return self::error( 'invalid_grant', __( 'refresh token 已失效，請重新授權。', 'ys-mcp' ) );
	}

	/**
	 * 新一組權杖沿用的欄位。
	 *
	 * @param array<string, mixed> $row       舊的一組。
	 * @param int                  $parent_id 舊的一組 ID。
	 * @return array<string, mixed>
	 */
	private static function grant_from( array $row, int $parent_id ): array {
		return [
			'family_id'    => (string) $row['family_id'],
			'parent_id'    => $parent_id,
			'client_id'    => (string) $row['client_id'],
			'agent_id'     => (int) $row['agent_id'],
			'user_id'      => (int) $row['user_id'],
			'scope'        => (string) $row['scope'],
			'resource'     => (string) $row['resource'],
			'last_used_at' => gmdate( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * 發放成功：記客戶端使用時間、寫稽核、回權杖。
	 *
	 * @param array<string, mixed> $pair    新的一組（含明文）。
	 * @param array<string, mixed> $row     舊的一組。
	 * @param array<string, mixed> $client  客戶端。
	 * @param string               $message 稽核訊息。
	 */
	private static function issued( array $pair, array $row, array $client, string $message ): \WP_REST_Response {
		YSClientRepository::touch( $client );
		YSOAuthAudit::record(
			YSOAuthAudit::TOKEN_ISSUED,
			YSAuditRepository::RESULT_SUCCESS,
			[
				'agent_id' => (int) $row['agent_id'],
				'user_id'  => (int) $row['user_id'],
				'client'   => $client,
				'message'  => $message,
			]
		);
		return self::token_response( $pair, (string) $row['scope'] );
	}

	/**
	 * 代理與使用者的綁定是否還有效；有問題時回原因（給稽核看），沒問題回空字串。
	 *
	 * @param int $agent_id 代理 ID。
	 * @param int $user_id  發權杖時的使用者 ID。
	 */
	public static function binding_problem( int $agent_id, int $user_id ): string {
		$agent = YSAgentRepository::find( $agent_id );
		if ( ! $agent ) {
			return __( '代理已刪除', 'ys-mcp' );
		}
		if ( YSAgentRepository::STATUS_ACTIVE !== (string) $agent['status'] ) {
			return __( '代理已停用或撤銷', 'ys-mcp' );
		}
		if ( ! empty( $agent['expires_at'] ) && strtotime( (string) $agent['expires_at'] . ' UTC' ) <= time() ) {
			return __( '代理已到期', 'ys-mcp' );
		}
		if ( (int) $agent['user_id'] !== $user_id ) {
			return __( '代理已改綁其他使用者', 'ys-mcp' );
		}
		if ( ! get_userdata( $user_id ) || ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) ) {
			return __( '綁定的使用者不存在或不是本站成員', 'ys-mcp' );
		}
		return '';
	}

	/**
	 * 權杖回應（RFC 6749 §5.1）。
	 *
	 * @param array<string, mixed> $pair  新的一組（含明文）。
	 * @param string               $scope scope。
	 */
	private static function token_response( array $pair, string $scope ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			[
				'access_token'  => (string) $pair['access_token'],
				'token_type'    => 'Bearer',
				'expires_in'    => YSTokenRepository::ACCESS_TTL,
				'refresh_token' => (string) $pair['refresh_token'],
				'scope'         => '' !== $scope ? $scope : YSOAuthUrls::SCOPE,
			],
			200
		);
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}

	/**
	 * 錯誤回應（RFC 6749 §5.2）。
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
		$response->header( 'Pragma', 'no-cache' );
		return $response;
	}
}
