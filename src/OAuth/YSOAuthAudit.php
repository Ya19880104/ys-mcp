<?php
/**
 * OAuth 事件的稽核紀錄（寫進同一張稽核表；ability 欄空白，error_code 用 oauth_* 辨認）
 *
 * 只記誰、哪個客戶端、哪個代理、結果與原因；不寫權杖、授權碼、code_verifier、state 的內容。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Auth\YSIpMatcher;

defined( 'ABSPATH' ) || exit;

final class YSOAuthAudit {

	/** 授權（同意頁按允許）。 */
	public const AUTHORIZED = 'oauth_authorized';

	/** 使用者按拒絕。 */
	public const DENIED = 'oauth_denied';

	/** 授權被拒（選的代理不能用等）。 */
	public const AUTHORIZE_REFUSED = 'oauth_authorize_refused';

	/** 發 token（授權碼兌換、refresh 輪替、寬限期重試）。 */
	public const TOKEN_ISSUED = 'oauth_token_issued';

	/** 授權碼重用 → 撤銷整條鏈。 */
	public const CODE_REUSE = 'oauth_code_reuse';

	/** refresh 重用 → 撤銷整條鏈。 */
	public const REFRESH_REUSE = 'oauth_refresh_reuse';

	/** 兌換或輪替時代理已不能用（停用、改綁、使用者不在）→ 撤銷。 */
	public const GRANT_INVALID = 'oauth_grant_invalid';

	/** 管理員在後台撤銷連線。 */
	public const REVOKED = 'oauth_revoked';

	/**
	 * 寫一筆。
	 *
	 * @param string               $event   事件代碼（本類別的常數，或 MCP 端點的拒絕原因）。
	 * @param string               $result  YSAuditRepository::RESULT_*。
	 * @param array<string, mixed> $context agent_id、user_id、client（客戶端資料列）、message。
	 */
	public static function record( string $event, string $result, array $context = [] ): void {
		$message = (string) ( $context['message'] ?? '' );
		$client  = isset( $context['client'] ) && is_array( $context['client'] ) ? $context['client'] : null;
		if ( $client ) {
			$name    = '' !== (string) $client['client_name'] ? (string) $client['client_name'] : __( '未命名客戶端', 'ys-mcp' );
			$message = trim( sprintf( /* translators: 1: 說明 2: 客戶端名稱 3: client_id */ __( '%1$s（客戶端：%2$s，%3$s）', 'ys-mcp' ), $message, mb_substr( $name, 0, 60 ), (string) $client['client_id'] ) );
		}
		YSAuditRepository::record(
			[
				'agent_id'   => (int) ( $context['agent_id'] ?? 0 ),
				'user_id'    => (int) ( $context['user_id'] ?? 0 ),
				'ability'    => '',
				'result'     => $result,
				'error_code' => $event,
				'message'    => $message,
				'ip'         => YSIpMatcher::client_ip(),
			]
		);
	}
}
