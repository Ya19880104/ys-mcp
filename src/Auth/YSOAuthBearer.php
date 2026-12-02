<?php
/**
 * MCP 端點的 OAuth access token 驗證（YSAuthenticator 看到 ysat_ 開頭的 Bearer 時交給這裡）
 *
 * 檢查順序：依 sha256 找權杖（hash_equals 再比一次）→ 狀態 active、access 未過期
 *          → audience：權杖的 resource 必須是本站 MCP 端點（RFC 8707，忽略 http／https）
 *          → 客戶端仍存在 → 代理存在、啟用、未到期 → 代理仍綁定發權杖時的那個使用者 → 使用者存在（多站要是成員）
 *          → 代理的 IP 白名單 → wp_set_current_user(使用者)。
 * 通過後與代理金鑰走同一套閘門：YSRequestContext 設成這個代理，工具清單與呼叫都看「代理授權 ∩ 帳號能力」。
 *
 * 權杖不存在、已撤銷、已過期：不寫稽核（避免被掃描洗表），回統一的 401。
 * 權杖有效但被拒（audience 不符、代理停用、改綁、使用者不在、IP 不符）：寫一筆稽核；
 * 除了 IP 不符以外，同時撤銷這條連線（這些狀況不會自己恢復，重新啟用代理也不該讓舊權杖復活）。
 *
 * @package YangSheep\MCP\Auth
 */

namespace YangSheep\MCP\Auth;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\OAuth\YSClientRepository;
use YangSheep\MCP\OAuth\YSOAuthUrls;
use YangSheep\MCP\OAuth\YSTokenRepository;

defined( 'ABSPATH' ) || exit;

final class YSOAuthBearer {

	/**
	 * 驗證 access token。通過時回傳 [代理列, IP]；不通過時回傳原因代碼（invalid 或下列之一）。
	 *
	 * @param string $token access token 明文。
	 * @return array{0: array<string, mixed>, 1: string}|string
	 */
	public static function verify( string $token ) {
		$row = YSTokenRepository::find_by_access( $token );
		if ( ! $row || YSTokenRepository::STATUS_ACTIVE !== (string) $row['status'] ) {
			return 'invalid';
		}
		if ( strtotime( (string) $row['access_expires_at'] . ' UTC' ) <= time() ) {
			return 'invalid';
		}

		$ip     = YSIpMatcher::client_ip();
		$agent  = YSAgentRepository::find( (int) $row['agent_id'] );
		$client = YSClientRepository::find( (string) $row['client_id'] );
		$reason = '';
		if ( ! YSOAuthUrls::same_resource( (string) $row['resource'], YSOAuthUrls::resource_url() ) ) {
			$reason = 'audience_mismatch';
		} elseif ( ! $client ) {
			$reason = 'client_missing';
		} elseif ( ! $agent || YSAgentRepository::STATUS_ACTIVE !== (string) $agent['status'] ) {
			$reason = 'agent_disabled';
		} elseif ( ! empty( $agent['expires_at'] ) && strtotime( (string) $agent['expires_at'] . ' UTC' ) <= time() ) {
			$reason = 'key_expired';
		} elseif ( (int) $agent['user_id'] !== (int) $row['user_id'] ) {
			$reason = 'agent_rebound';
		} elseif ( ! get_userdata( (int) $row['user_id'] ) || ( is_multisite() && ! is_user_member_of_blog( (int) $row['user_id'] ) ) ) {
			$reason = 'user_missing';
		} elseif ( ! YSIpMatcher::allowed( $ip, (string) $agent['ip_allowlist'] ) ) {
			$reason = 'ip_not_allowed';
		}

		if ( '' !== $reason ) {
			if ( 'ip_not_allowed' !== $reason ) {
				YSTokenRepository::revoke_family( (string) $row['family_id'] );
			}
			YSAuditRepository::record(
				[
					'agent_id'   => (int) $row['agent_id'],
					'user_id'    => (int) $row['user_id'],
					'ability'    => '',
					'result'     => YSAuditRepository::RESULT_DENIED,
					'error_code' => $reason,
					'message'    => 'OAuth：' . self::reason_text( $reason ),
					'ip'         => $ip,
				]
			);
			return $reason;
		}

		YSTokenRepository::touch( $row, $ip );
		YSClientRepository::touch( $client );
		return [ $agent, $ip ];
	}

	/**
	 * 原因說明（稽核用）。
	 *
	 * @param string $reason 原因代碼。
	 */
	public static function reason_text( string $reason ): string {
		$map = [
			'audience_mismatch' => '權杖不是發給這個 MCP 端點的（audience 不符），已撤銷這條連線',
			'client_missing'    => '發權杖的客戶端已不存在，已撤銷這條連線',
			'agent_disabled'    => '代理已停用、撤銷或刪除，已撤銷這條連線',
			'key_expired'       => '代理已到期，已撤銷這條連線',
			'agent_rebound'     => '代理已改綁其他使用者，已撤銷這條連線',
			'user_missing'      => '綁定的使用者不存在或不是本站成員，已撤銷這條連線',
			'ip_not_allowed'    => '來源 IP 不在代理的白名單',
		];
		return $map[ $reason ] ?? '驗證失敗';
	}
}
