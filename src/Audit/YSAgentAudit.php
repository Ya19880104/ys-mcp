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
				'message'     => self::actor_label( $actor, $via ) . $what . '：' . self::agent_label( $agent ) . '。',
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
				return '本人（' . $login . '）';
			case self::VIA_CLI:
				return $actor > 0 ? 'WP-CLI（帳號 ' . $login . '，#' . $actor . '）' : 'WP-CLI（主機管理者）';
			case self::VIA_CONSOLE:
				return 'MCP 主控台的' . ( $actor > 0 && user_can( $actor, 'manage_options' ) ? '管理員 ' : '管理者 ' ) . $login . '（#' . $actor . '）';
			default:
				return '管理員 ' . $login . '（#' . $actor . '）';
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
		$bound   = $user ? $user->user_login . '（#' . $user_id . '）' : '帳號 #' . $user_id . '（已不在）';
		return '代理 #' . (int) ( $agent['id'] ?? 0 ) . '「' . mb_substr( (string) ( $agent['name'] ?? '' ), 0, 60 ) . '」，綁定 ' . $bound;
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
			return implode( '、', array_slice( $names, 0, self::LIST_MAX ) ) . ( $more > 0 ? ' 等 ' . count( $names ) . ' 個' : '' );
		};
		$parts = [];
		if ( [] !== $added ) {
			$parts[] = '新增 ' . count( $added ) . '（' . $show( array_keys( $added ) ) . '）';
		}
		if ( [] !== $removed ) {
			$parts[] = '移除 ' . count( $removed ) . '（' . $show( array_keys( $removed ) ) . '）';
		}
		if ( [] !== $changed ) {
			$labels = [];
			foreach ( $changed as $name => $flip ) {
				$labels[] = ( $routes ? (string) $name : YSAbilityPolicy::tool_name( (string) $name ) ) . ' ' . $flip;
			}
			sort( $labels, SORT_STRING );
			$more    = count( $labels ) - self::LIST_MAX;
			$parts[] = '模式改變 ' . count( $changed ) . '（' . implode( '、', array_slice( $labels, 0, self::LIST_MAX ) ) . ( $more > 0 ? ' 等' : '' ) . '）';
		}
		return implode( '；', $parts ) . '；現在共 ' . count( $after ) . ( $routes ? ' 條' : ' 個' );
	}

	/**
	 * 改設定前後的差異說明；沒有變化回空字串。
	 *
	 * @param array<string, mixed> $before 改之前的代理。
	 * @param array<string, mixed> $after  改之後的代理。
	 */
	public static function update_diff( array $before, array $after ): string {
		$labels = [
			'name'         => '名稱',
			'description'  => '說明',
			'expires_at'   => '到期日',
			'ip_allowlist' => 'IP 白名單',
		];
		$parts = [];
		foreach ( $labels as $key => $label ) {
			if ( (string) ( $before[ $key ] ?? '' ) !== (string) ( $after[ $key ] ?? '' ) ) {
				$parts[] = $label;
			}
		}
		$text = [] === $parts ? '' : '改了' . implode( '、', $parts );
		if ( (int) ( $before['user_id'] ?? 0 ) !== (int) ( $after['user_id'] ?? 0 ) ) {
			$from  = get_userdata( (int) $before['user_id'] );
			$text .= ( '' === $text ? '' : '；' ) . '改綁帳號 ' . ( $from ? $from->user_login : '#' . (int) $before['user_id'] ) . ' → 新帳號（舊金鑰作廢、OAuth 連線與未用掉的核准單關閉）';
		}
		return $text;
	}
}
