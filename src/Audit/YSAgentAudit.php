<?php
/**
 * 代理操作的稽核紀錄（建立、改設定、授權變更、重新產生金鑰、撤銷、停用／啟用、刪除）
 *
 * 格式照 OAuth 事件（YSOAuthAudit）：寫進同一張稽核表，ability 欄空白、結果「成功」，error_code 用 agent_* 辨認；
 * user_id＝操作者（管理員、本人；WP-CLI 沒帶 --user 時是 0），agent_id＝被操作的代理，
 * 說明欄寫誰（管理員／本人／WP-CLI）、對哪個代理（名稱與綁定帳號）、做什麼。
 * 不寫金鑰的任何部分（連顯示用的前綴都不寫）。
 *
 * 四個入口都記：系統設定的後台（YSAdminAjax、快速建立）、「連線 AI 助理」（YSConnectAjax）、WP-CLI（YSMcpCommand）、
 * MCP 主控台（YSConsoleAjax：停用、啟用、撤銷，以及核准、拒絕核准單，後兩者 approval_id 填核准單號；0.4.0-beta.1）。
 *
 * @package YangSheep\MCP\Audit
 */

namespace YangSheep\MCP\Audit;

use YangSheep\MCP\Auth\YSIpMatcher;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSAgentAudit {

	/** 建立代理（含快速建立、專用帳號精靈）。 */
	public const CREATED = 'agent_created';

	/** 改名稱、說明、到期日、IP 白名單、改綁帳號。 */
	public const UPDATED = 'agent_updated';

	/** 工具授權變更（勾選、模式）。 */
	public const GRANTS = 'agent_grants_changed';

	/** REST 路由授權變更。 */
	public const ROUTES = 'agent_routes_changed';

	/** 重新產生金鑰。 */
	public const KEY_ROTATED = 'agent_key_rotated';

	/** 撤銷。 */
	public const REVOKED = 'agent_revoked';

	/** 停用。 */
	public const DISABLED = 'agent_disabled';

	/** 啟用。 */
	public const ENABLED = 'agent_enabled';

	/** 刪除。 */
	public const DELETED = 'agent_deleted';

	/** 在 MCP 主控台核准核准單（0.4.0-beta.1）。 */
	public const APPROVAL_APPROVED = 'agent_approval_approved';

	/** 在 MCP 主控台拒絕核准單（0.4.0-beta.1）。 */
	public const APPROVAL_REJECTED = 'agent_approval_rejected';

	/** 入口：系統設定的後台。 */
	public const VIA_ADMIN = 'admin';

	/** 入口：「連線 AI 助理」（本人）。 */
	public const VIA_SELF = 'self';

	/** 入口：WP-CLI。 */
	public const VIA_CLI = 'cli';

	/** 入口：MCP 主控台（管理級，0.4.0-beta.1）。 */
	public const VIA_CONSOLE = 'console';

	/** 說明欄裡列幾個工具名稱就打住。 */
	private const LIST_MAX = 5;

	/**
	 * 寫一筆。
	 *
	 * @param string               $event 事件代碼（本類別的常數）。
	 * @param array<string, mixed> $agent 被操作的代理（刪除前的資料列；至少要有 id、name、user_id）。
	 * @param int                  $actor 操作者 user ID。
	 * @param string               $via   入口（VIA_*）。
	 * @param string               $what  做了什麼（「建立」「撤銷」…，可帶細節）。
	 * @param int                  $approval_id 相關的核准單（主控台核准、拒絕時填；0.4.0-beta.1）。
	 */
	public static function record( string $event, array $agent, int $actor, string $via, string $what, int $approval_id = 0 ): void {
		YSAuditRepository::record(
			[
				'agent_id'    => (int) ( $agent['id'] ?? 0 ),
				'user_id'     => max( 0, $actor ),
				'ability'     => '',
				'result'      => YSAuditRepository::RESULT_SUCCESS,
				'error_code'  => $event,
				'message'     => sprintf( /* translators: 1: 誰（例：管理員 ysadmin（#1）） 2: 做了什麼（例：撤銷） 3: 哪個代理 */ __( '%1$s%2$s：%3$s。', 'ys-mcp' ), self::actor_label( $actor, $via ), $what, self::agent_label( $agent ) ),
				'ip'          => YSIpMatcher::client_ip(),
				'approval_id' => max( 0, $approval_id ),
			]
		);
	}

	/**
	 * 「管理員 ysadmin（#1）」「本人」「WP-CLI（主機管理者）」「WP-CLI（帳號 editor01，#5）」。
	 *
	 * @param int    $actor 操作者。
	 * @param string $via   入口。
	 */
	public static function actor_label( int $actor, string $via ): string {
		$user  = $actor > 0 ? get_userdata( $actor ) : false;
		$login = $user ? (string) $user->user_login : '#' . $actor;
		switch ( $via ) {
			case self::VIA_SELF:
				return sprintf( /* translators: %s: 登入名 */ __( '本人（%s）', 'ys-mcp' ), $login );
			case self::VIA_CLI:
				return $actor > 0 ? sprintf( /* translators: 1: 登入名 2: 帳號 ID */ __( 'WP-CLI（帳號 %1$s，#%2$s）', 'ys-mcp' ), $login, $actor ) : __( 'WP-CLI（主機管理者）', 'ys-mcp' );
			case self::VIA_CONSOLE:
				return $actor > 0 && user_can( $actor, 'manage_options' )
					? sprintf( /* translators: 1: 登入名 2: 帳號 ID */ __( 'MCP 主控台的管理員 %1$s（#%2$s）', 'ys-mcp' ), $login, $actor )
					: sprintf( /* translators: 1: 登入名 2: 帳號 ID（有主控台「管理」權限、不是網站管理員的人） */ __( 'MCP 主控台的管理者 %1$s（#%2$s）', 'ys-mcp' ), $login, $actor );
			default:
				return sprintf( /* translators: 1: 登入名 2: 帳號 ID */ __( '管理員 %1$s（#%2$s）', 'ys-mcp' ), $login, $actor );
		}
	}

	/**
	 * 「代理 #12「名稱」，綁定 editor01（#5）」。
	 *
	 * @param array<string, mixed> $agent 代理。
	 */
	public static function agent_label( array $agent ): string {
		$user_id = (int) ( $agent['user_id'] ?? 0 );
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		$bound   = $user ? $user->user_login . '（#' . $user_id . '）' : sprintf( /* translators: %s: 帳號 ID */ __( '帳號 #%s（已不在）', 'ys-mcp' ), $user_id );
		return sprintf( /* translators: 1: 代理編號 2: 代理名稱 3: 帳號 */ __( '代理 #%1$s「%2$s」，綁定 %3$s', 'ys-mcp' ), (int) ( $agent['id'] ?? 0 ), mb_substr( (string) ( $agent['name'] ?? '' ), 0, 60 ), $bound );
	}

	/**
	 * 授權前後的差異說明；沒有變化回空字串（呼叫端就不記）。
	 *
	 * @param array<string, string> $before 名稱（ability 或路由鍵）=> 模式。
	 * @param array<string, string> $after  名稱 => 模式。
	 * @param bool                  $routes true＝REST 路由授權（名稱原樣顯示）；false＝工具（顯示工具名）。
	 */
	public static function grants_diff( array $before, array $after, bool $routes = false ): string {
		$added   = array_diff_key( $after, $before );
		$removed = array_diff_key( $before, $after );
		$changed = [];
		foreach ( array_intersect_key( $after, $before ) as $name => $mode ) {
			if ( (string) $before[ $name ] !== (string) $mode ) {
				$changed[ $name ] = (string) $before[ $name ] . '→' . (string) $mode;
			}
		}
		if ( [] === $added && [] === $removed && [] === $changed ) {
			return '';
		}
		$show  = static function ( array $names ) use ( $routes ): string {
			$names = array_map( static fn( $n ): string => $routes ? (string) $n : YSAbilityPolicy::tool_name( (string) $n ), $names );
			sort( $names, SORT_STRING );
			$more = count( $names ) - self::LIST_MAX;
			$list = implode( __( '、', 'ys-mcp' ), array_slice( $names, 0, self::LIST_MAX ) );
			return $more > 0 ? sprintf( /* translators: 1: 前幾個 2: 總共幾個 */ __( '%1$s 等 %2$s 個', 'ys-mcp' ), $list, count( $names ) ) : $list;
		};
		$parts = [];
		if ( [] !== $added ) {
			$parts[] = sprintf( /* translators: 1: 幾個 2: 清單 */ __( '新增 %1$s（%2$s）', 'ys-mcp' ), count( $added ), $show( array_keys( $added ) ) );
		}
		if ( [] !== $removed ) {
			$parts[] = sprintf( /* translators: 1: 幾個 2: 清單 */ __( '移除 %1$s（%2$s）', 'ys-mcp' ), count( $removed ), $show( array_keys( $removed ) ) );
		}
		if ( [] !== $changed ) {
			$labels = [];
			foreach ( $changed as $name => $flip ) {
				$labels[] = ( $routes ? (string) $name : YSAbilityPolicy::tool_name( (string) $name ) ) . ' ' . $flip;
			}
			sort( $labels, SORT_STRING );
			$more    = count( $labels ) - self::LIST_MAX;
			$list    = implode( __( '、', 'ys-mcp' ), array_slice( $labels, 0, self::LIST_MAX ) );
			$parts[] = $more > 0
				? sprintf( /* translators: 1: 幾個 2: 前幾個 */ __( '模式改變 %1$s（%2$s 等）', 'ys-mcp' ), count( $changed ), $list )
				: sprintf( /* translators: 1: 幾個 2: 清單 */ __( '模式改變 %1$s（%2$s）', 'ys-mcp' ), count( $changed ), $list );
		}
		$diff = implode( __( '；', 'ys-mcp' ), $parts );
		return $routes
			? sprintf( /* translators: 1: 差異 2: 現在幾條 */ __( '%1$s；現在共 %2$s 條', 'ys-mcp' ), $diff, count( $after ) )
			: sprintf( /* translators: 1: 差異 2: 現在幾個 */ __( '%1$s；現在共 %2$s 個', 'ys-mcp' ), $diff, count( $after ) );
	}

	/**
	 * 改設定前後的差異說明；沒有變化回空字串。
	 *
	 * @param array<string, mixed> $before 改之前的代理。
	 * @param array<string, mixed> $after  改之後的代理。
	 */
	public static function update_diff( array $before, array $after ): string {
		$labels = [
			'name'         => __( '名稱', 'ys-mcp' ),
			'description'  => __( '說明', 'ys-mcp' ),
			'expires_at'   => __( '到期日', 'ys-mcp' ),
			'ip_allowlist' => __( 'IP 白名單', 'ys-mcp' ),
		];
		$parts = [];
		foreach ( $labels as $key => $label ) {
			if ( (string) ( $before[ $key ] ?? '' ) !== (string) ( $after[ $key ] ?? '' ) ) {
				$parts[] = $label;
			}
		}
		$text = [] === $parts ? '' : sprintf( /* translators: %s: 改了哪些欄位 */ __( '改了%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $parts ) );
		if ( (int) ( $before['user_id'] ?? 0 ) !== (int) ( $after['user_id'] ?? 0 ) ) {
			$from  = get_userdata( (int) $before['user_id'] );
			$text .= ( '' === $text ? '' : __( '；', 'ys-mcp' ) ) . sprintf( /* translators: %s: 原本的帳號 */ __( '改綁帳號 %s → 新帳號（舊金鑰作廢、OAuth 連線與未用掉的核准單關閉）', 'ys-mcp' ), $from ? $from->user_login : '#' . (int) $before['user_id'] );
		}
		return $text;
	}
}
