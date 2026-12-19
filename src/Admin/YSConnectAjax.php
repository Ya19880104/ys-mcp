<?php
/**
 * 「連線 AI 助理」的寫入（admin-ajax，設計稿 §7）
 *
 * 每個 handler 先 guard()：nonce（ys_mcp_connect）＋當下仍被存取政策允許，不過就 403。
 * 動到代理的動作一律再驗代理屬於自己（user_id＝自己）；代理一律綁自己，不能改綁。
 * 工具只收「權限上限 ∩ 自己的一般能力」（YSAccessPolicy::selectable_tools），伺服器端再濾一次；
 * 核准規則是「只有管理員能核准」的人，破壞性工具一律存成要核准。REST 路由授權只在系統設定的代理頁改。
 * 金鑰明文只出現在「建立」與「重新產生金鑰」的回應裡。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Audit\YSAgentAudit;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\OAuth\YSClientRepository;
use YangSheep\MCP\OAuth\YSOAuthAudit;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSConsoleAccess;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSConnectAjax {

	/** wp_ajax_ 動作 => 方法。 */
	public const ACTIONS = [
		'ys_mcp_connect_agent_create'     => 'agent_create',
		'ys_mcp_connect_agent_update'     => 'agent_update',
		'ys_mcp_connect_agent_status'     => 'agent_status',
		'ys_mcp_connect_agent_revoke'     => 'agent_revoke',
		'ys_mcp_connect_agent_rotate'     => 'agent_rotate',
		'ys_mcp_connect_agent_delete'     => 'agent_delete',
		'ys_mcp_connect_grants_save'      => 'grants_save',
		'ys_mcp_connect_oauth_revoke'     => 'oauth_revoke',
		'ys_mcp_connect_approval_decide'  => 'approval_decide',
		'ys_mcp_connect_approval_detail'  => 'approval_detail',
	];

	/** nonce＋政策。回傳目前帳號。 */
	private static function guard(): int {
		if ( false === check_ajax_referer( YSConnectPage::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => '頁面已過期，請重新整理後再試。' ], 403 );
		}
		$me = get_current_user_id();
		if ( $me <= 0 || ! current_user_can( YSAccessPolicy::CAP ) ) {
			wp_send_json_error( [ 'message' => '你的帳號目前不能使用 MCP。' ], 403 );
		}
		return $me;
	}

	/**
	 * 取 POST 字串。
	 *
	 * @param string $key 鍵。
	 */
	private static function post_text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * 取 POST 多行文字。
	 *
	 * @param string $key 鍵。
	 */
	private static function post_textarea( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * 取 POST 整數。
	 *
	 * @param string $key 鍵。
	 */
	private static function post_int( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? absint( $_POST[ $key ] ) : 0;
	}

	/**
	 * WP_Error → JSON 錯誤。
	 *
	 * @param \WP_Error $error  錯誤。
	 * @param int       $status HTTP 狀態碼。
	 */
	private static function fail( \WP_Error $error, int $status = 400 ): void {
		wp_send_json_error( [ 'message' => $error->get_error_message() ], $status );
	}

	/**
	 * 代理要存在而且綁自己，否則 403。
	 *
	 * @param int $agent_id 代理 ID。
	 * @param int $me       目前帳號。
	 * @return array<string, mixed>
	 */
	private static function own_agent( int $agent_id, int $me ): array {
		$agent = YSAgentRepository::find( $agent_id );
		if ( ! $agent || (int) $agent['user_id'] !== $me ) {
			wp_send_json_error( [ 'message' => '找不到這個連線，或它不是你的。' ], 403 );
		}
		return $agent;
	}

	/**
	 * 代理操作寫稽核（操作者＝本人；代理在操作後讀）。
	 *
	 * @param string $event    YSAgentAudit 事件。
	 * @param int    $agent_id 代理 ID。
	 * @param int    $me       本人。
	 * @param string $what     做了什麼。
	 */
	private static function audit( string $event, int $agent_id, int $me, string $what ): void {
		$agent = YSAgentRepository::find( $agent_id );
		if ( $agent ) {
			YSAgentAudit::record( $event, $agent, $me, YSAgentAudit::VIA_SELF, $what );
		}
	}

	/** 含金鑰的回應不准被快取。 */
	private static function no_store(): void {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		}
	}

	/**
	 * 建立連線（一律綁自己）：名稱、說明、到期、IP 與工具權限一次送出（彈窗「選 AI → 基本資料 → 選擇權限 → 建立」）。
	 *
	 * client＝chatgpt、claude（只能用 OAuth 的用戶端）、codex（主推 OAuth；要金鑰時之後按「產生金鑰」）時不產生金鑰；其他（claude-code、cursor、other，或沒帶 client 的舊呼叫）
	 * 產生金鑰，回應帶金鑰與各用戶端設定範例（只在這次回應出現）。權限照 grants_save 的規則存（apply_grants）。
	 */
	public static function agent_create(): void {
		$me = self::guard();
		if ( YSConnectPage::count_live( $me ) >= YSConnectPage::MAX_AGENTS ) {
			self::fail( new \WP_Error( 'ys_mcp_connect_limit', '每個人最多 ' . YSConnectPage::MAX_AGENTS . ' 個連線（已撤銷的不算）。請先撤銷用不到的連線。' ) );
		}
		$client = self::post_text( 'client' );
		$client = isset( YSConnectPage::CLIENTS[ $client ] ) ? $client : '';
		$auth   = YSConnectPage::client_auth( $client );
		$result = YSAgentRepository::create(
			[
				'name'         => self::post_text( 'name' ),
				'description'  => self::post_textarea( 'description' ),
				'user_id'      => $me,
				'expires_at'   => self::post_text( 'expires_at' ),
				'ip_allowlist' => self::post_textarea( 'ip_allowlist' ),
			],
			$me,
			'key' === $auth
		);
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		[ $id, $key ] = $result;
		$label        = '' !== $client ? (string) YSConnectPage::CLIENTS[ $client ]['label'] : '';
		self::audit( YSAgentAudit::CREATED, (int) $id, $me, '建立連線' . ( 'oauth' === $auth ? '（不用金鑰，給 ' . $label . ' 用 OAuth 授權）' : '' ) );
		$agent = (array) YSAgentRepository::find( (int) $id );
		[ $effective, $refused ] = self::apply_grants( (int) $id, $agent, $me );
		$name    = (string) ( $agent['name'] ?? '' );
		$tools   = '可以用的工具 ' . $effective . ' 個。' . self::refused_note( $refused );
		$message = 'oauth' === $auth
			? '連線「' . $name . '」已建立（不用金鑰），' . $tools . '接著照下面的步驟在 ' . $label . ' 加上這個網站；授權頁「要連到哪個代理」選「' . $name . '」。'
			: '連線「' . $name . '」已建立，' . $tools . '金鑰只顯示這一次，請現在複製保存；關掉這個視窗後就看不到了，只能重新產生。';
		self::no_store();
		wp_send_json_success(
			[
				'message'  => $message,
				'agent_id' => $id,
				'name'     => $name,
				'client'   => '' !== $client ? $client : 'other',
				'auth'     => $auth,
				'key'      => $key,
				'command'  => '' !== $key ? YSAdminMenu::claude_command( $key ) : '',
				'snippets' => '' !== $key ? YSAdminMenu::client_snippets( $key ) : [],
				'granted'  => $effective,
				'refused'  => $refused,
				'next'     => YSConnectPage::url( 'connections', [ 'agent' => $id ] ),
			]
		);
	}

	/**
	 * 修改名稱、說明、到期、IP（不能改綁；管理員替你建立的連線，IP 白名單與到期日只能收緊）。
	 * with_grants=1 時一併換掉工具權限（列表「編輯」彈窗；規則同 grants_save）；沒帶就不動授權。
	 */
	public static function agent_update(): void {
		$me          = self::guard();
		$id          = self::post_int( 'agent_id' );
		$agent       = self::own_agent( $id, $me );
		$with_grants = 1 === self::post_int( 'with_grants' );
		if ( $with_grants && YSAgentRepository::STATUS_REVOKED === $agent['status'] ) {
			self::fail( new \WP_Error( 'ys_mcp_agent_revoked', '已撤銷的連線不能再授權。' ) );
		}
		$result = YSAgentRepository::update(
			$id,
			[
				'name'         => self::post_text( 'name' ),
				'description'  => self::post_textarea( 'description' ),
				'user_id'      => $me,
				'expires_at'   => self::post_text( 'expires_at' ),
				'ip_allowlist' => self::post_textarea( 'ip_allowlist' ),
			],
			$me,
			YSAgentRepository::owner_tighten_only( $agent )
		);
		if ( is_wp_error( $result ) ) {
			self::fail( $result, 'ys_mcp_agent_tighten_only' === $result->get_error_code() ? 403 : 400 );
		}
		$after = YSAgentRepository::find( $id );
		$diff  = $after ? YSAgentAudit::update_diff( $agent, $after ) : '';
		if ( '' !== $diff ) {
			YSAgentAudit::record( YSAgentAudit::UPDATED, $after, $me, YSAgentAudit::VIA_SELF, '修改設定（' . $diff . '）' );
		}
		if ( ! $with_grants ) {
			wp_send_json_success( [ 'message' => '已儲存。' ] );
		}
		[ $effective, $refused ] = self::apply_grants( $id, (array) $after, $me );
		wp_send_json_success( [ 'message' => '已儲存（可以用的工具 ' . $effective . ' 個）。' . self::refused_note( $refused ) ] );
	}

	/**
	 * 拒收工具的說明（0＝空字串）。
	 *
	 * @param int $refused 拒收數。
	 */
	private static function refused_note( int $refused ): string {
		return $refused > 0 ? $refused . ' 個工具超出你的權限上限或你的帳號沒有權限，沒有加入。' : '';
	}

	/** 啟用／停用（管理員停用的連線，本人不能重新啟用）。 */
	public static function agent_status(): void {
		$me     = self::guard();
		$id     = self::post_int( 'agent_id' );
		$agent  = self::own_agent( $id, $me );
		$status = self::post_text( 'status' );
		if ( YSAgentRepository::STATUS_ACTIVE === $status && ! YSAgentRepository::owner_can_enable( $agent, $me ) ) {
			self::fail( new \WP_Error( 'ys_mcp_agent_admin_disabled', '這個連線是網站管理員停用的，要由管理員到「MCP 系統設定 → 全站連線」重新啟用。' ), 403 );
		}
		$result = YSAgentRepository::set_status( $id, $status, $me );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		if ( (string) $agent['status'] !== $status ) {
			YSAgentRepository::STATUS_ACTIVE === $status
				? self::audit( YSAgentAudit::ENABLED, $id, $me, '啟用連線' )
				: self::audit( YSAgentAudit::DISABLED, $id, $me, '停用連線（OAuth 連線撤銷、未用掉的核准單關閉）' );
		}
		wp_send_json_success( [ 'message' => YSAgentRepository::STATUS_ACTIVE === $status ? '連線已啟用。' : '連線已停用，金鑰暫時不能用；OAuth 連線已撤銷，要重新授權。' ] );
	}

	/** 撤銷。 */
	public static function agent_revoke(): void {
		$me = self::guard();
		$id = self::post_int( 'agent_id' );
		self::own_agent( $id, $me );
		$result = YSAgentRepository::revoke( $id );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		self::audit( YSAgentAudit::REVOKED, $id, $me, '撤銷連線（金鑰與 OAuth 連線永久失效）' );
		wp_send_json_success( [ 'message' => '連線已撤銷，金鑰與 OAuth 連線永久失效。' ] );
	}

	/** 重新產生金鑰（不用金鑰的連線＝產生金鑰；回傳一次性金鑰與各用戶端設定範例）。 */
	public static function agent_rotate(): void {
		$me      = self::guard();
		$id      = self::post_int( 'agent_id' );
		$keyless = YSAgentRepository::is_keyless( self::own_agent( $id, $me ) );
		$result  = YSAgentRepository::rotate_key( $id, $me );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		self::audit( YSAgentAudit::KEY_ROTATED, $id, $me, $keyless ? '產生金鑰（原本只用 OAuth）' : '重新產生金鑰（舊金鑰立刻失效）' );
		self::no_store();
		wp_send_json_success(
			[
				'message'  => ( $keyless ? '已產生金鑰。' : '已產生新金鑰，舊金鑰立刻失效。' ) . '金鑰只顯示這一次，請現在複製保存；關掉這個視窗後就看不到了。',
				'key'      => $result,
				'command'  => YSAdminMenu::claude_command( (string) $result ),
				'snippets' => YSAdminMenu::client_snippets( (string) $result ),
			]
		);
	}

	/** 刪除（非啟用中）。 */
	public static function agent_delete(): void {
		$me = self::guard();
		$id     = self::post_int( 'agent_id' );
		$before = self::own_agent( $id, $me );
		$result = YSAgentRepository::delete( $id );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		YSAgentAudit::record( YSAgentAudit::DELETED, $before, $me, YSAgentAudit::VIA_SELF, '刪除連線（連同授權；使用紀錄保留）' );
		wp_send_json_success(
			[
				'message' => '連線已刪除（使用紀錄保留）。',
				'next'    => YSConnectPage::url( 'connections' ),
			]
		);
	}

	/**
	 * 儲存工具：grants[ability]=1、modes[ability]=auto|approval。
	 * 只收可以勾的工具；畫面上沒有、原本就有的授權（超出上限或外掛暫停）保留，由閘門決定能不能用。
	 */
	public static function grants_save(): void {
		$me    = self::guard();
		$id    = self::post_int( 'agent_id' );
		$agent = self::own_agent( $id, $me );
		if ( YSAgentRepository::STATUS_REVOKED === $agent['status'] ) {
			self::fail( new \WP_Error( 'ys_mcp_agent_revoked', '已撤銷的連線不能再授權。' ) );
		}
		[ $effective, $refused ] = self::apply_grants( $id, $agent, $me );
		wp_send_json_success( [ 'message' => '已儲存（可以用的工具 ' . $effective . ' 個）。' . self::refused_note( $refused ) ] );
	}

	/**
	 * 依 POST 的 grants[ability]=1、modes[ability]=auto|approval 換掉這個連線的工具授權（建立、編輯、儲存授權共用）。
	 *
	 * 呼叫端先驗過 guard()、own_agent() 與「不是已撤銷」。只收可以勾的工具（上限 ∩ 自己的一般能力），其他算拒收；
	 * 核准規則是「只有管理員能核准」時破壞性工具存成要核准（管理員設的模式照原樣保留）；
	 * 畫面上不能勾、原本就有的授權保留（由閘門決定能不能用）。有變動才寫稽核。
	 *
	 * @param int                  $id    代理 ID。
	 * @param array<string, mixed> $agent 代理（稽核用）。
	 * @param int                  $me    本人。
	 * @return array{0:int,1:int} [可以用的工具數, 拒收數]
	 */
	private static function apply_grants( int $id, array $agent, int $me ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- 呼叫端 guard() 已驗
		$picked = isset( $_POST['grants'] ) && is_array( $_POST['grants'] ) ? array_keys( wp_unslash( $_POST['grants'] ) ) : [];
		$modes  = isset( $_POST['modes'] ) && is_array( $_POST['modes'] ) ? wp_unslash( $_POST['modes'] ) : [];
		// phpcs:enable
		$selectable = YSAccessPolicy::selectable_tools( $me );
		$lock       = ! YSApprovalRules::can_self_approve( $me );
		$current    = YSGrantRepository::for_agent( $id );
		$grants     = [];
		$refused    = 0;
		foreach ( $picked as $ability ) {
			$ability = (string) $ability;
			if ( ! isset( $selectable[ $ability ] ) ) {
				++$refused;
				continue;
			}
			$mode = isset( $modes[ $ability ] ) && is_string( $modes[ $ability ] ) ? sanitize_key( $modes[ $ability ] ) : YSAbilityPolicy::MODE_APPROVAL;
			if ( $lock && YSAbilityPolicy::RISK_DESTRUCTIVE === YSAbilityPolicy::risk( $selectable[ $ability ] ) ) {
				// 鎖在要核准；管理員在系統設定設的模式（set_by＝admin）本人改不動，照原樣保留。
				$mode = isset( $current[ $ability ] ) && YSGrantRepository::SET_BY_ADMIN === YSGrantRepository::set_by( $id, $ability )
					? (string) $current[ $ability ]
					: YSAbilityPolicy::MODE_APPROVAL;
			}
			$grants[ $ability ] = YSAbilityPolicy::sanitize_mode( $ability, $mode );
		}
		// 不在可勾清單裡的既有授權保留（畫面上看不到、也不能改；管理員收回上限時由閘門擋）。
		$stamped = array_keys( $grants );
		foreach ( $current as $ability => $mode ) {
			if ( ! isset( $grants[ $ability ] ) && ! isset( $selectable[ $ability ] ) ) {
				$grants[ $ability ] = (string) $mode;
			}
		}
		YSGrantRepository::replace( $id, $grants, YSGrantRepository::SET_BY_SELF, $stamped );
		$now  = YSGrantRepository::for_agent( $id );
		$diff = YSAgentAudit::grants_diff( $current, $now );
		if ( '' !== $diff ) {
			YSAgentAudit::record( YSAgentAudit::GRANTS, $agent, $me, YSAgentAudit::VIA_SELF, '變更工具授權（' . $diff . '）' );
		}
		return [ count( YSAccessPolicy::filter_grants( $me, $now ) ), $refused ];
	}

	/** 撤銷 OAuth 連線（family＝某一條或 all）。 */
	public static function oauth_revoke(): void {
		$me       = self::guard();
		$agent_id = self::post_int( 'agent_id' );
		self::own_agent( $agent_id, $me );
		$family = self::post_text( 'family' );
		$client = null;
		if ( 'all' === $family ) {
			$count = YSTokenRepository::revoke_for_agent( $agent_id );
		} else {
			$match = null;
			foreach ( YSTokenRepository::connections_for_agent( $agent_id ) as $row ) {
				if ( hash_equals( (string) $row['family_id'], $family ) ) {
					$match = $row;
					break;
				}
			}
			if ( null === $match ) {
				self::fail( new \WP_Error( 'ys_mcp_oauth_not_found', '找不到這個連線，可能已經失效。請重新整理。' ) );
			}
			$client = YSClientRepository::find( (string) $match['client_id'] );
			$count  = YSTokenRepository::revoke_family_for_agent( $agent_id, $family );
		}
		YSOAuthAudit::record(
			YSOAuthAudit::REVOKED,
			YSAuditRepository::RESULT_SUCCESS,
			[
				'agent_id' => $agent_id,
				'user_id'  => $me,
				'client'   => $client,
				'message'  => 'all' === $family ? '本人撤銷這個連線的全部 OAuth 連線' : '本人撤銷一條 OAuth 連線',
			]
		);
		wp_send_json_success( [ 'message' => 0 < $count ? '已撤銷，客戶端要重新授權才能再連線。' : '沒有需要撤銷的連線。' ] );
	}

	/**
	 * 核准單要綁自己，否則 403。
	 *
	 * @param int $approval_id 核准單 ID。
	 * @param int $me          目前帳號。
	 * @return array<string, mixed>
	 */
	private static function own_approval( int $approval_id, int $me ): array {
		$row = YSApprovalRepository::find( $approval_id );
		if ( ! $row || (int) $row['user_id'] !== $me ) {
			wp_send_json_error( [ 'message' => '找不到這張核准單，或它不是你的。' ], 403 );
		}
		return $row;
	}

	/** 核准／拒絕自己的單（核准要核准規則允許；拒絕自己的單一律可以）。 */
	public static function approval_decide(): void {
		$me       = self::guard();
		$id       = self::post_int( 'approval_id' );
		$decision = self::post_text( 'decision' );
		$row      = self::own_approval( $id, $me );
		// 1.4.3：網站管理員在「我的核准單」也能核准自己的任何單（跟核准佇列、主控台同一套規則：網站管理員什麼單都能核准）。
		$site_admin = YSConsoleAccess::is_site_admin( $me );
		if ( 'approve' === $decision ) {
			if ( ! $site_admin && ! YSApprovalRules::can_self_approve( $me ) ) {
				self::fail( new \WP_Error( 'ys_mcp_self_approve_denied', '你的角色設定為「只有管理員能核准」，請網站管理員到「MCP 主控台 → 核准單」核准。' ), 403 );
			}
			// 1.2.0：工具在「永遠要核准」清單，或這張單依輸入算破壞性（例：Elementor 刪元素、改頁首）：只有網站管理員能核准。
			$admin_only = $site_admin ? '' : YSApprovalRules::admin_only_why( $row );
			if ( '' !== $admin_only ) {
				self::fail( new \WP_Error( 'ys_mcp_self_approve_denied', $admin_only . '，只有網站管理員能核准，請網站管理員到「MCP 主控台 → 核准單」核准。' ), 403 );
			}
			$ok = YSApprovalRepository::approve( $id, $me, (int) YSSettings::get( 'approval_ttl_hours' ) );
			$ok ? wp_send_json_success( [ 'message' => '已核准 #' . $id . '。AI 用相同參數加上核准單號重送後就會執行（只能用一次）。' . \YangSheep\MCP\Approvals\YSPreBackup::approved_message( $id ) ] )
				: self::fail( new \WP_Error( 'ys_mcp_approval_state', '核准單 #' . $id . ' 已經不是待核准狀態（可能已過期或處理過了）。' ) );
		}
		// 1.1.0：重試執行前備份——和核准同樣的規則（核准規則允許、不是「永遠要核准」的工具）。
		if ( 'retry_backup' === $decision ) {
			if ( ! $site_admin && ( ! YSApprovalRules::can_self_approve( $me ) || '' !== YSApprovalRules::admin_only_why( $row ) ) ) {
				self::fail( new \WP_Error( 'ys_mcp_self_approve_denied', '這張單要由網站管理員到「MCP 主控台 → 核准單」重試備份。' ), 403 );
			}
			YSAdminAjax::send_retry( $id );
		}
		if ( 'reject' === $decision ) {
			$ok = YSApprovalRepository::reject( $id, $me, mb_substr( self::post_text( 'note' ), 0, 500 ) );
			$ok ? wp_send_json_success( [ 'message' => '已拒絕 #' . $id . '。' ] )
				: self::fail( new \WP_Error( 'ys_mcp_approval_state', '核准單 #' . $id . ' 已經處理過了，不能再拒絕。' ) );
		}
		self::fail( new \WP_Error( 'ys_mcp_bad_decision', '不認得的動作。' ) );
	}

	/** 展開自己的核准單內容。 */
	public static function approval_detail(): void {
		$me  = self::guard();
		$row = self::own_approval( self::post_int( 'approval_id' ), $me );
		wp_send_json_success( [ 'html' => YSAdminMenu::approval_detail_html( $row ) ] );
	}
}
