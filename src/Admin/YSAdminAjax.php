<?php
/**
 * 後台寫入（admin-ajax）
 *
 * 每個 handler 先 guard()：nonce（ys_mcp_admin）＋manage_options，不過就 403。
 * 動到既有代理或核准單的 handler 再過 YSAgentRepository::can_manage()：操作者要能管理代理（核准單）綁定的帳號，
 * 低權限管理員不能改、停用、撤銷、刪除、授權高權限帳號的代理，也不能核准或拒絕綁在高權限帳號上的核准單。
 * 輸入一律 wp_unslash 後清理；回傳 wp_send_json_success／error（訊息是給管理員看的中文）。
 * 金鑰明文只出現在「建立代理」與「重新產生金鑰」的回應裡，不寫進資料庫、transient 或紀錄。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSAssistantAccount;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Agents\YSQuickCreate;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Approvals\YSPreBackup;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Audit\YSAgentAudit;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\OAuth\YSClientRepository;
use YangSheep\MCP\OAuth\YSOAuthAudit;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\Modules\YSModuleMemory;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSAdminAjax {

	/** wp_ajax_ 動作 => 方法。 */
	public const ACTIONS = [
		'ys_mcp_agent_create'     => 'agent_create',
		'ys_mcp_agent_update'     => 'agent_update',
		'ys_mcp_agent_status'     => 'agent_status',
		'ys_mcp_agent_revoke'     => 'agent_revoke',
		'ys_mcp_agent_rotate'     => 'agent_rotate',
		'ys_mcp_agent_delete'     => 'agent_delete',
		'ys_mcp_agent_bulk'       => 'agent_bulk',
		'ys_mcp_grants_save'      => 'grants_save',
		'ys_mcp_route_grants_save' => 'route_grants_save',
		'ys_mcp_approval_decide'  => 'approval_decide',
		'ys_mcp_approval_detail'  => 'approval_detail',
		'ys_mcp_settings_save'    => 'settings_save',
		'ys_mcp_oauth_revoke'     => 'oauth_revoke',
		// 0.2.0-beta.2：存取政策、核准規則、快速建立、專用帳號。
		'ys_mcp_user_search'         => 'user_search',
		'ys_mcp_policy_allowed_save' => 'policy_allowed_save',
		'ys_mcp_policy_entry_save'   => 'policy_entry_save',
		'ys_mcp_rules_save'          => 'rules_save',
		'ys_mcp_quick_full'          => 'quick_full',
		'ys_mcp_quick_scoped'        => 'quick_scoped',
		'ys_mcp_wizard_preview'      => 'wizard_preview',
		'ys_mcp_quick_wizard'        => 'quick_wizard',
		'ys_mcp_assistant_delete'    => 'assistant_delete',
		// 1.6.0：開放給 AI 的自訂欄位。
		'ys_mcp_fields_save'         => 'fields_save',
		// 1.7.0：註冊沒有生效的模組，改回自動偵測。
		'ys_mcp_module_release'      => 'module_release',
	];

	/** nonce＋能力。 */
	private static function guard(): void {
		if ( false === check_ajax_referer( YSAdminMenu::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => '頁面已過期，請重新整理後再試。' ], 403 );
		}
		if ( ! current_user_can( YSAdminMenu::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => '權限不足。' ], 403 );
		}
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
	 * @param \WP_Error $error 錯誤。
	 */
	private static function fail( \WP_Error $error ): void {
		wp_send_json_error( [ 'message' => $error->get_error_message() ], 400 );
	}

	/**
	 * 操作者不能管理這個代理綁定的帳號就 403。
	 *
	 * @param int $agent_id 代理 ID。
	 */
	private static function require_manage_agent( int $agent_id ): void {
		$can = YSAgentRepository::can_manage_agent( get_current_user_id(), $agent_id );
		if ( is_wp_error( $can ) ) {
			wp_send_json_error( [ 'message' => $can->get_error_message() ], 403 );
		}
	}

	/**
	 * 操作者不能管理這張核准單綁定的帳號就 403（找不到核准單時放行，由呼叫端處理）。
	 *
	 * @param int $approval_id 核准單 ID。
	 * @return array<string, mixed>|null 核准單。
	 */
	private static function require_manage_approval( int $approval_id ): ?array {
		$row = YSApprovalRepository::find( $approval_id );
		if ( ! $row ) {
			return null;
		}
		$can = YSAgentRepository::can_manage( get_current_user_id(), (int) $row['user_id'] );
		if ( is_wp_error( $can ) ) {
			wp_send_json_error( [ 'message' => $can->get_error_message() ], 403 );
		}
		return $row;
	}

	/** 建立代理（回傳一次性金鑰）。 */
	public static function agent_create(): void {
		self::guard();
		$result = YSAgentRepository::create(
			[
				'name'         => self::post_text( 'name' ),
				'description'  => self::post_textarea( 'description' ),
				'user_id'      => self::post_int( 'user_id' ),
				'expires_at'   => self::post_text( 'expires_at' ),
				'ip_allowlist' => self::post_textarea( 'ip_allowlist' ),
			],
			get_current_user_id()
		);
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		[ $id, $key ] = $result;
		self::audit( YSAgentAudit::CREATED, (int) $id, '建立' );
		self::no_store();
		wp_send_json_success(
			[
				'message'  => '代理已建立。金鑰只顯示這一次，請現在複製保存；下一步替它勾選可以用的工具。',
				'agent_id' => $id,
				'key'      => $key,
				'command'  => YSAdminMenu::claude_command( $key ),
				'snippets' => YSAdminMenu::client_snippets( $key ),
				'next'     => YSAdminMenu::url( 'connections', [ 'agent' => $id ] ),
			]
		);
	}

	/** 修改代理基本資料。 */
	public static function agent_update(): void {
		self::guard();
		$id     = self::post_int( 'agent_id' );
		$before = YSAgentRepository::find( $id );
		$result = YSAgentRepository::update(
			$id,
			[
				'name'         => self::post_text( 'name' ),
				'description'  => self::post_textarea( 'description' ),
				'user_id'      => self::post_int( 'user_id' ),
				'expires_at'   => self::post_text( 'expires_at' ),
				'ip_allowlist' => self::post_textarea( 'ip_allowlist' ),
			],
			get_current_user_id()
		);
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		$after = YSAgentRepository::find( $id );
		$diff  = $before && $after ? YSAgentAudit::update_diff( $before, $after ) : '';
		if ( '' !== $diff ) {
			YSAgentAudit::record( YSAgentAudit::UPDATED, $after, get_current_user_id(), YSAgentAudit::VIA_ADMIN, '修改設定（' . $diff . '）' );
		}
		$rebound = $before && (int) $before['user_id'] !== self::post_int( 'user_id' );
		wp_send_json_success(
			[
				'message' => $rebound
					? '已儲存代理設定。代理改綁了使用者：舊金鑰已作廢、OAuth 連線與還沒用掉的核准單都已關閉，請按「重新產生金鑰」。'
					: '已儲存代理設定。',
			]
		);
	}

	/** 啟用／停用。 */
	public static function agent_status(): void {
		self::guard();
		self::require_manage_agent( self::post_int( 'agent_id' ) );
		$status = self::post_text( 'status' );
		$before = YSAgentRepository::find( self::post_int( 'agent_id' ) );
		$result = YSAgentRepository::set_status( self::post_int( 'agent_id' ), $status, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		if ( $before && (string) $before['status'] !== $status ) {
			YSAgentRepository::STATUS_ACTIVE === $status
				? self::audit( YSAgentAudit::ENABLED, (int) $before['id'], '啟用' )
				: self::audit( YSAgentAudit::DISABLED, (int) $before['id'], '停用（OAuth 連線撤銷、未用掉的核准單關閉）' );
		}
		wp_send_json_success( [ 'message' => YSAgentRepository::STATUS_ACTIVE === $status ? '代理已啟用。' : '代理已停用，金鑰暫時不能用；OAuth 連線已撤銷，要重新授權。' ] );
	}

	/** 撤銷。 */
	public static function agent_revoke(): void {
		self::guard();
		self::require_manage_agent( self::post_int( 'agent_id' ) );
		$result = YSAgentRepository::revoke( self::post_int( 'agent_id' ) );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		self::audit( YSAgentAudit::REVOKED, self::post_int( 'agent_id' ), '撤銷（金鑰與 OAuth 連線永久失效）' );
		wp_send_json_success( [ 'message' => '代理已撤銷，金鑰與 OAuth 連線永久失效。' ] );
	}

	/** 重新產生金鑰（不用金鑰的代理＝產生金鑰；回傳一次性金鑰與各用戶端設定範例）。 */
	public static function agent_rotate(): void {
		self::guard();
		$before  = YSAgentRepository::find( self::post_int( 'agent_id' ) );
		$keyless = $before && YSAgentRepository::is_keyless( $before );
		$result  = YSAgentRepository::rotate_key( self::post_int( 'agent_id' ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		self::audit( YSAgentAudit::KEY_ROTATED, self::post_int( 'agent_id' ), $keyless ? '產生金鑰（原本只用 OAuth）' : '重新產生金鑰（舊金鑰立刻失效）' );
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
		self::guard();
		self::require_manage_agent( self::post_int( 'agent_id' ) );
		$before = YSAgentRepository::find( self::post_int( 'agent_id' ) );
		$result = YSAgentRepository::delete( self::post_int( 'agent_id' ) );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		if ( $before ) {
			YSAgentAudit::record( YSAgentAudit::DELETED, $before, get_current_user_id(), YSAgentAudit::VIA_ADMIN, '刪除（連同授權；稽核紀錄保留）' );
		}
		wp_send_json_success(
			[
				'message' => '代理已刪除（稽核紀錄保留）。',
				'next'    => YSAdminMenu::url( 'connections' ),
			]
		);
	}

	/** 批次操作的動作（1.2.2）。 */
	private const BULK_OPS = [
		'disable'       => '停用',
		'enable'        => '啟用',
		'revoke'        => '撤銷',
		'delete'        => '刪除',
		'purge_revoked' => '刪除',
	];

	/**
	 * 批次操作代理（1.2.2）：op＝disable／enable／revoke／delete（agent_ids[]，最多 YSAdminMenu::BULK_MAX 個），
	 * purge_revoked＝刪除全部已撤銷的代理。每個代理照單一操作的規則逐一處理（can_manage_agent、啟用中不能刪除、
	 * 已撤銷不能啟用），各自寫稽核紀錄；一個失敗不影響其他的，回應列出沒處理的代理與原因。
	 */
	public static function agent_bulk(): void {
		self::guard();
		$op = self::post_text( 'op' );
		if ( ! isset( self::BULK_OPS[ $op ] ) ) {
			self::fail( new \WP_Error( 'ys_mcp_bulk_op', '請選擇要做的操作。' ) );
		}
		if ( 'purge_revoked' === $op ) {
			$ids = [];
			foreach ( YSAgentRepository::all() as $row ) {
				if ( YSAgentRepository::STATUS_REVOKED === (string) $row['status'] ) {
					$ids[] = (int) $row['id'];
				}
			}
		} else {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
			$raw = isset( $_POST['agent_ids'] ) && is_array( $_POST['agent_ids'] ) ? wp_unslash( $_POST['agent_ids'] ) : [];
			$ids = array_values( array_unique( array_filter( array_map( static fn( $v ): int => is_scalar( $v ) ? absint( $v ) : 0, $raw ) ) ) );
		}
		if ( [] === $ids ) {
			self::fail( new \WP_Error( 'ys_mcp_bulk_empty', 'purge_revoked' === $op ? '沒有已撤銷的代理。' : '請先勾選代理。' ) );
		}
		if ( 'purge_revoked' !== $op && count( $ids ) > YSAdminMenu::BULK_MAX ) {
			self::fail( new \WP_Error( 'ys_mcp_bulk_many', '一次最多處理 ' . YSAdminMenu::BULK_MAX . ' 個代理。' ) );
		}
		$actor   = get_current_user_id();
		$done    = 0;
		$skipped = 0;
		$failed  = [];
		foreach ( $ids as $id ) {
			$before = YSAgentRepository::find( $id );
			if ( ! $before ) {
				$failed[] = '#' . $id . '（找不到，可能已經刪除）';
				continue;
			}
			$label = '「' . (string) $before['name'] . '」';
			$can   = YSAgentRepository::can_manage_agent( $actor, $id );
			if ( is_wp_error( $can ) ) {
				$failed[] = $label . '（' . $can->get_error_message() . '）';
				continue;
			}
			$status = (string) $before['status'];
			$result = true;
			switch ( $op ) {
				case 'disable':
					if ( YSAgentRepository::STATUS_ACTIVE !== $status ) {
						++$skipped; // 已停用或已撤銷：不用再停用。
						continue 2;
					}
					$result = YSAgentRepository::set_status( $id, YSAgentRepository::STATUS_DISABLED, $actor );
					if ( true === $result ) {
						YSAgentAudit::record( YSAgentAudit::DISABLED, YSAgentRepository::find( $id ) ?? $before, $actor, YSAgentAudit::VIA_ADMIN, '批次停用（OAuth 連線撤銷、未用掉的核准單關閉）' );
					}
					break;
				case 'enable':
					if ( YSAgentRepository::STATUS_ACTIVE === $status ) {
						++$skipped;
						continue 2;
					}
					$result = YSAgentRepository::set_status( $id, YSAgentRepository::STATUS_ACTIVE, $actor );
					if ( true === $result ) {
						YSAgentAudit::record( YSAgentAudit::ENABLED, YSAgentRepository::find( $id ) ?? $before, $actor, YSAgentAudit::VIA_ADMIN, '批次啟用' );
					}
					break;
				case 'revoke':
					if ( YSAgentRepository::STATUS_REVOKED === $status ) {
						++$skipped;
						continue 2;
					}
					$result = YSAgentRepository::revoke( $id );
					if ( true === $result ) {
						YSAgentAudit::record( YSAgentAudit::REVOKED, YSAgentRepository::find( $id ) ?? $before, $actor, YSAgentAudit::VIA_ADMIN, '批次撤銷（金鑰與 OAuth 連線永久失效）' );
					}
					break;
				default: // delete、purge_revoked。
					$result = YSAgentRepository::delete( $id );
					if ( true === $result ) {
						YSAgentAudit::record( YSAgentAudit::DELETED, $before, $actor, YSAgentAudit::VIA_ADMIN, '批次刪除（連同授權；稽核紀錄保留）' );
					}
			}
			if ( is_wp_error( $result ) ) {
				$failed[] = $label . '（' . $result->get_error_message() . '）';
				continue;
			}
			++$done;
		}
		$verb = self::BULK_OPS[ $op ];
		$msg  = '已' . $verb . ' ' . $done . ' 個代理。';
		if ( $skipped > 0 ) {
			$msg .= $skipped . ' 個原本就是這個狀態，沒有變動。';
		}
		if ( [] !== $failed ) {
			$shown = array_slice( $failed, 0, 10 );
			$msg  .= count( $failed ) . ' 個沒有' . $verb . '：' . implode( '、', $shown ) . ( count( $failed ) > 10 ? ' 等' : '' ) . '。';
		}
		wp_send_json_success(
			[
				'message' => $msg,
				'done'    => $done,
				'failed'  => count( $failed ),
			]
		);
	}

	/** 儲存授權：grants[ability]=1、modes[ability]=auto|approval。 */
	public static function grants_save(): void {
		self::guard();
		$agent_id = self::post_int( 'agent_id' );
		$agent    = YSAgentRepository::find( $agent_id );
		if ( ! $agent ) {
			self::fail( new \WP_Error( 'ys_mcp_agent_not_found', '找不到這個代理。' ) );
		}
		self::require_manage_agent( $agent_id );
		if ( YSAgentRepository::STATUS_REVOKED === $agent['status'] ) {
			self::fail( new \WP_Error( 'ys_mcp_agent_revoked', '已撤銷的代理不能再授權。' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() 已驗
		$picked = isset( $_POST['grants'] ) && is_array( $_POST['grants'] ) ? array_keys( wp_unslash( $_POST['grants'] ) ) : [];
		$modes  = isset( $_POST['modes'] ) && is_array( $_POST['modes'] ) ? wp_unslash( $_POST['modes'] ) : [];
		// phpcs:enable

		$grants = [];
		foreach ( $picked as $ability ) {
			$ability = (string) $ability;
			// 只收已註冊的 ability（名稱格式在 YSGrantRepository::set 再驗一次）。
			if ( ! function_exists( 'wp_get_ability' ) || ! wp_get_ability( $ability ) instanceof \WP_Ability ) {
				continue;
			}
			// 0.4.0-beta.1：封鎖的（mcp-adapter/、提供者宣告 meta.mcp.public=false）不存，畫面上本來就不列。
			if ( YSAbilityPolicy::is_blocked( $ability ) ) {
				continue;
			}
			$mode               = isset( $modes[ $ability ] ) && is_string( $modes[ $ability ] ) ? sanitize_key( $modes[ $ability ] ) : YSAbilityPolicy::MODE_APPROVAL;
			$grants[ $ability ] = YSAbilityPolicy::sanitize_mode( $ability, $mode );
		}
		// 這次畫面上有、管理員決定的授權記成 admin 設的（執行時的核准鎖只放過管理員設的自動模式）。
		$stamped = array_keys( $grants );
		// 第三方 ability 已不存在時，原有授權保留（外掛暫時停用不該清掉設定）；只換掉這次畫面上有的。
		$prior = YSGrantRepository::for_agent( $agent_id );
		foreach ( $prior as $ability => $mode ) {
			if ( ! isset( $grants[ $ability ] ) && ( ! function_exists( 'wp_get_ability' ) || ! wp_get_ability( (string) $ability ) instanceof \WP_Ability ) ) {
				$grants[ $ability ] = (string) $mode;
			}
		}
		YSGrantRepository::replace( $agent_id, $grants, YSGrantRepository::SET_BY_ADMIN, $stamped );
		$now  = YSGrantRepository::for_agent( $agent_id );
		$diff = YSAgentAudit::grants_diff( $prior, $now );
		if ( '' !== $diff ) {
			YSAgentAudit::record( YSAgentAudit::GRANTS, $agent, get_current_user_id(), YSAgentAudit::VIA_ADMIN, '變更工具授權（' . $diff . '）' );
		}
		wp_send_json_success( [ 'message' => '已儲存授權（' . count( $now ) . ' 個工具）。' ] );
	}

	/** 核准／拒絕。 */
	/**
	 * 儲存 REST 路由授權（v0.2）：送來的是完整清單（沒送的＝不授權）。每條都在伺服器端再驗：
	 * 方法類別、樣板存在（或是 namespace 根）、沒被封鎖。有一條不合格就整批不存。
	 * 目前網站已經沒有的路由（外掛暫時停用）原有授權保留。
	 */
	public static function route_grants_save(): void {
		self::guard();
		$agent_id = self::post_int( 'agent_id' );
		$agent    = YSAgentRepository::find( $agent_id );
		if ( ! $agent ) {
			self::fail( new \WP_Error( 'ys_mcp_agent_not_found', '找不到這個代理。' ) );
		}
		self::require_manage_agent( $agent_id );
		if ( YSAgentRepository::STATUS_REVOKED === $agent['status'] ) {
			self::fail( new \WP_Error( 'ys_mcp_agent_revoked', '已撤銷的代理不能再授權。' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
		$raw = isset( $_POST['routes'] ) && is_array( $_POST['routes'] ) ? wp_unslash( $_POST['routes'] ) : [];
		if ( count( $raw ) > 500 ) {
			self::fail( new \WP_Error( 'ys_mcp_route_too_many', '一個代理最多授權 500 條路由。' ) );
		}
		$routes = [];
		$errors = [];
		foreach ( $raw as $key => $mode ) {
			$key  = (string) $key;
			$mode = is_string( $mode ) ? sanitize_key( $mode ) : '';
			if ( '' === $mode || 'none' === $mode ) {
				continue;
			}
			if ( ! in_array( $mode, [ YSAbilityPolicy::MODE_AUTO, YSAbilityPolicy::MODE_APPROVAL ], true ) || ! preg_match( YSGrantRepository::ROUTE_KEY_PATTERN, $key, $m ) ) {
				$errors[] = mb_substr( $key, 0, 120 ) . '：格式不對';
				continue;
			}
			$ok = YSRestRoutes::grantable( $m[1], $m[2] );
			if ( true !== $ok ) {
				$errors[] = $ok->get_error_message();
				continue;
			}
			$routes[ $key ] = $mode;
		}
		if ( [] !== $errors ) {
			self::fail( new \WP_Error( 'ys_mcp_route_invalid', '沒有儲存：' . implode( '；', array_slice( $errors, 0, 5 ) ) ) );
		}
		$prior = YSGrantRepository::routes_for_agent( $agent_id );
		foreach ( $prior as $key => $mode ) {
			if ( isset( $routes[ $key ] ) || ! preg_match( YSGrantRepository::ROUTE_KEY_PATTERN, (string) $key, $m ) ) {
				continue;
			}
			$check = YSRestRoutes::grantable( $m[1], $m[2] );
			if ( is_wp_error( $check ) && 'ys_mcp_route_unknown' === $check->get_error_code() ) {
				$routes[ (string) $key ] = (string) $mode; // 路由暫時不存在（外掛停用）：保留。
			}
		}
		YSGrantRepository::replace_routes( $agent_id, $routes );
		$now  = YSGrantRepository::routes_for_agent( $agent_id );
		$diff = YSAgentAudit::grants_diff( $prior, $now, true );
		if ( '' !== $diff ) {
			YSAgentAudit::record( YSAgentAudit::ROUTES, $agent, get_current_user_id(), YSAgentAudit::VIA_ADMIN, '變更 REST 路由授權（' . $diff . '）' );
		}
		wp_send_json_success( [ 'message' => '已儲存 REST 路由授權（' . count( $now ) . ' 條）。' ] );
	}

	public static function approval_decide(): void {
		self::guard();
		$id       = self::post_int( 'approval_id' );
		$decision = self::post_text( 'decision' );
		self::require_manage_approval( $id );
		if ( 'approve' === $decision ) {
			$ok = YSApprovalRepository::approve( $id, get_current_user_id(), (int) YSSettings::get( 'approval_ttl_hours' ) );
			$ok ? wp_send_json_success( [ 'message' => '已核准 #' . $id . '。AI 用相同參數加上核准單號重送後就會執行（只能用一次）。' . YSPreBackup::approved_message( $id ) ] )
				: self::fail( new \WP_Error( 'ys_mcp_approval_state', '核准單 #' . $id . ' 已經不是待核准狀態（可能已過期或處理過了）。' ) );
		}
		if ( 'retry_backup' === $decision ) {
			self::send_retry( $id );
		}
		if ( 'reject' === $decision ) {
			$ok = YSApprovalRepository::reject( $id, get_current_user_id(), mb_substr( self::post_text( 'note' ), 0, 500 ) );
			$ok ? wp_send_json_success( [ 'message' => '已拒絕 #' . $id . '。' ] )
				: self::fail( new \WP_Error( 'ys_mcp_approval_state', '核准單 #' . $id . ' 已經處理過了，不能再拒絕。' ) );
		}
		self::fail( new \WP_Error( 'ys_mcp_bad_decision', '不認得的動作。' ) );
	}

	/**
	 * 1.1.0：「重試備份」（已核准、執行前備份失敗的單）。三個核准頁共用，權限由呼叫端先檢查。
	 *
	 * @param int $id 核准單 ID。
	 */
	public static function send_retry( int $id ): void {
		$result = YSPreBackup::retry( $id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ], 400 );
		}
		if ( YSApprovalRepository::BACKUP_FAILED === $result['state'] ) {
			wp_send_json_error( [ 'message' => '#' . $id . ' 的資料庫備份還是沒有開始：' . $result['note'] ], 400 );
		}
		wp_send_json_success( [ 'message' => '#' . $id . '：' . $result['note'] . '備份完成後 AI 用相同參數重送就會執行。' ] );
	}

	/**
	 * 展開核准單：回傳完整輸入與人看的預覽（伺服器端已跳脫的 HTML）。清單只載摘要，展開時才拿這一張的內容。
	 */
	public static function approval_detail(): void {
		self::guard();
		$id  = self::post_int( 'approval_id' );
		$row = self::require_manage_approval( $id );
		if ( null === $row ) {
			self::fail( new \WP_Error( 'ys_mcp_approval_not_found', '找不到核准單 #' . $id . '。' ) );
		}
		wp_send_json_success( [ 'html' => YSAdminMenu::approval_detail_html( $row ) ] );
	}

	/**
	 * 撤銷代理的 OAuth 連線：family＝某一條連線（權杖鏈），family＝all＝這個代理的全部連線。
	 * 撤銷是永久的：客戶端要重新走授權流程。
	 */
	public static function oauth_revoke(): void {
		self::guard();
		$agent_id = self::post_int( 'agent_id' );
		$family   = self::post_text( 'family' );
		$agent    = YSAgentRepository::find( $agent_id );
		if ( ! $agent ) {
			self::fail( new \WP_Error( 'ys_mcp_agent_not_found', '找不到這個代理。' ) );
		}
		self::require_manage_agent( $agent_id );
		$client = null;
		if ( 'all' === $family ) {
			$count = YSTokenRepository::revoke_for_agent( $agent_id );
		} else {
			// 只能撤銷屬於這個代理、目前有效的連線（family 格式在 repository 再驗一次）。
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
				'user_id'  => get_current_user_id(),
				'client'   => $client,
				'message'  => 'all' === $family ? '管理員撤銷這個代理的全部 OAuth 連線' : '管理員撤銷一條 OAuth 連線',
			]
		);
		wp_send_json_success( [ 'message' => 0 < $count ? '已撤銷，客戶端要重新授權才能再連線。' : '沒有需要撤銷的連線。' ] );
	}

	/**
	 * 儲存設定。
	 *
	 * OAuth 回呼主機清單與動態註冊開關（YSSettings::PROTECTED_KEYS）只有完整權限的管理員能改
	 * （YSSettings::can_change_protected()）；沒權限的人設定頁上這兩欄是唯讀、不會送出，
	 * 硬送不同的值就整次拒絕（其他設定也不存）。沒送的保護欄位維持原值。
	 */
	public static function settings_save(): void {
		self::guard();
		$protected = [];
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() 已驗
		if ( isset( $_POST['oauth_dcr_enabled'] ) ) {
			$protected['oauth_dcr_enabled'] = self::post_int( 'oauth_dcr_enabled' );
		}
		if ( isset( $_POST['oauth_redirect_hosts'] ) ) {
			$protected['oauth_redirect_hosts'] = self::post_textarea( 'oauth_redirect_hosts' );
		}
		// 0.3.0-beta.9：允許經 MCP 寫入原始 HTML（表單沒有這個欄位時不動原值）。
		if ( isset( $_POST['allow_raw_html'] ) ) {
			$protected['allow_raw_html'] = self::post_int( 'allow_raw_html' );
		}
		// phpcs:enable
		$allowed = YSSettings::check_protected_change( get_current_user_id(), $protected );
		if ( is_wp_error( $allowed ) ) {
			wp_send_json_error( [ 'message' => $allowed->get_error_message() ], 403 );
		}
		YSSettings::set( 'audit_retention_days', self::post_int( 'audit_retention_days' ) );
		YSSettings::set( 'approval_ttl_hours', self::post_int( 'approval_ttl_hours' ) );
		YSSettings::set( 'allowed_origins', self::post_textarea( 'allowed_origins' ) );
		YSSettings::set( 'purge_on_uninstall', self::post_int( 'purge_on_uninstall' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗；表單沒有媒體欄位時不動原值
		if ( isset( $_POST['media_max_mb'] ) ) {
			YSSettings::set( 'media_max_mb', self::post_int( 'media_max_mb' ) );
			YSSettings::set( 'media_allow_svg', self::post_int( 'media_allow_svg' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗；表單沒有自建模組欄位時不動原值
		if ( isset( $_POST['module_allowlist'] ) ) {
			foreach ( [ 'module_allowlist', 'module_blocklist', 'module_domains', 'module_authors' ] as $key ) {
				YSSettings::set( $key, self::post_textarea( $key ) );
			}
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗；表單沒有這個欄位時不動原值
		if ( isset( $_POST['quick_create_enabled'] ) ) {
			YSSettings::set( 'quick_create_enabled', self::post_int( 'quick_create_enabled' ) );
		}
		// 1.1.0：破壞性操作前先備份（UpdraftPlus）。表單沒有這組欄位時不動原值。
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
		if ( isset( $_POST['updraft_pre_backup'] ) ) {
			YSSettings::set( 'updraft_pre_backup', self::post_int( 'updraft_pre_backup' ) );
			YSSettings::set( 'updraft_reuse_minutes', self::post_int( 'updraft_reuse_minutes' ) );
			YSSettings::set( 'updraft_backup_timeout_minutes', self::post_int( 'updraft_backup_timeout_minutes' ) );
		}
		// 1.7.0：「永遠要核准、但不是破壞性」的要不要也先備份。表單沒有這個欄位時不動原值。
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
		if ( isset( $_POST['updraft_pre_backup_always'] ) ) {
			YSSettings::set( 'updraft_pre_backup_always', self::post_int( 'updraft_pre_backup_always' ) );
		}
		// 1.2.0：單一入口模式。表單沒有這個欄位時不動原值。
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
		if ( isset( $_POST['single_entry'] ) ) {
			YSSettings::set( 'single_entry', self::post_int( 'single_entry' ) );
		}
		foreach ( $protected as $key => $value ) {
			YSSettings::set( $key, $value );
		}
		wp_send_json_success(
			[
				'message'  => '已儲存設定。',
				'settings' => YSSettings::all(),
			]
		);
	}

	/* ───────────── 0.2.0-beta.2：存取政策、核准規則、快速建立、專用帳號 ───────────── */

	/**
	 * 取 POST 的字串陣列（每個值 sanitize_text_field）。
	 *
	 * @param string $key 鍵。
	 * @return string[]
	 */
	private static function post_list( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 呼叫端已 guard()
		$raw = isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : [];
		$out = [];
		foreach ( $raw as $value ) {
			if ( is_scalar( $value ) ) {
				$out[] = sanitize_text_field( (string) $value );
			}
		}
		return array_slice( $out, 0, 1000 );
	}

	/**
	 * 範圍選擇器送來的範圍：presets[]、tools[]。
	 *
	 * @return array{presets: string[], tools: string[]}
	 */
	public static function post_scope(): array {
		return YSToolScope::normalize_scope(
			[
				'presets' => self::post_list( 'presets' ),
				'tools'   => self::post_list( 'tools' ),
			]
		);
	}

	/** 找使用者（存取政策的「指定使用者」、快速建立的綁定帳號）：登入名、顯示名稱、信箱，最多 20 筆。 */
	public static function user_search(): void {
		self::guard();
		$q = self::post_text( 'q' );
		if ( mb_strlen( $q ) < 1 ) {
			wp_send_json_success( [ 'users' => [] ] );
		}
		$users = get_users(
			[
				'search'         => '*' . $q . '*',
				'search_columns' => [ 'user_login', 'display_name', 'user_email', 'user_nicename' ],
				'number'         => 20,
				'orderby'        => 'login',
				'fields'         => [ 'ID', 'user_login', 'display_name' ],
			]
		);
		$out = [];
		foreach ( $users as $user ) {
			$out[] = [
				'id'    => (int) $user->ID,
				'label' => $user->display_name . '（' . $user->user_login . '）',
			];
		}
		wp_send_json_success( [ 'users' => $out ] );
	}

	/** 存取政策：可以用 MCP 的角色與使用者（留著的保留原上限，新加的上限＝唯讀）。 */
	public static function policy_allowed_save(): void {
		self::guard();
		$roles = array_values( array_filter( self::post_list( 'roles' ), static fn( string $r ): bool => (bool) preg_match( '/^[a-z0-9_-]{1,64}$/', $r ) ) );
		$users = array_values( array_filter( array_map( 'absint', self::post_list( 'users' ) ) ) );
		if ( count( $roles ) > YSAccessPolicy::MAX_ENTRIES || count( $users ) > YSAccessPolicy::MAX_ENTRIES ) {
			self::fail( new \WP_Error( 'ys_mcp_policy_too_many', '角色或使用者各最多 ' . YSAccessPolicy::MAX_ENTRIES . ' 筆。' ) );
		}
		$me = get_current_user_id();
		if ( ! YSAccessPolicy::set_allowed( $roles, $users ) ) {
			self::fail( new \WP_Error( 'ys_mcp_policy_save', '存取政策儲存失敗。' ) );
		}
		$policy = YSAccessPolicy::policy();
		wp_send_json_success(
			[
				'message' => '已儲存：' . count( $policy['roles'] ) . ' 個角色、' . count( $policy['users'] ) . ' 位指定使用者可以用 MCP。新加入的上限是「唯讀」，請在下方「權限上限」調整。'
					. ( YSAccessPolicy::user_allowed( $me ) ? '' : '注意：你自己的帳號已不在政策裡，你名下的代理暫時不能用工具。' ),
			]
		);
	}

	/** 存取政策：一筆的權限上限。 */
	public static function policy_entry_save(): void {
		self::guard();
		$type  = self::post_text( 'type' );
		$key   = self::post_text( 'key' );
		$scope = self::post_scope();
		if ( ! in_array( $type, [ 'role', 'user' ], true ) || ! preg_match( '/^[a-z0-9_-]{1,64}$/', $key ) ) {
			self::fail( new \WP_Error( 'ys_mcp_policy_entry', '對象不正確。' ) );
		}
		$policy = YSAccessPolicy::policy();
		$exists = 'role' === $type ? isset( $policy['roles'][ $key ] ) : isset( $policy['users'][ (int) $key ] );
		if ( ! $exists ) {
			self::fail( new \WP_Error( 'ys_mcp_policy_entry', '這個對象不在存取政策裡，請先在「可以用 MCP 的角色與使用者」加入。' ) );
		}
		YSAccessPolicy::set_entry( $type, $key, $scope );
		wp_send_json_success(
			[
				'message' => '已儲存權限上限：' . YSToolScope::summary( $scope ) . '。下一個請求就生效，超出上限的工具代理會立即看不到。',
				'next'    => YSAdminMenu::url( 'policy' ),
			]
		);
	}

	/** 核准規則：rules[角色]＝self／admin。 */
	public static function rules_save(): void {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
		$raw   = isset( $_POST['rules'] ) && is_array( $_POST['rules'] ) ? wp_unslash( $_POST['rules'] ) : [];
		$rules = [];
		$roles = wp_roles();
		foreach ( $raw as $role => $rule ) {
			$role = sanitize_key( (string) $role );
			if ( ! $roles->is_role( $role ) ) {
				continue;
			}
			// 1.4.0：值只收 self、admin、none（白名單）；不認得的整批不存（不默默改成別的值）。
			if ( ! YSApprovalRules::valid( $rule ) ) {
				self::fail( new \WP_Error( 'ys_mcp_rule_invalid', '核准規則的值不對（角色「' . $role . '」），沒有儲存。請重新整理頁面後再試。' ) );
			}
			$rules[ $role ] = (string) $rule;
		}
		YSApprovalRules::save( $rules );
		wp_send_json_success( [ 'message' => '已儲存核准規則。' ] );
	}

	/** 自訂欄位（1.6.0）：存這一頁的列；每一筆的檢查在 YSFieldsPage::save()。 */
	public static function fields_save(): void {
		self::guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- guard() 已驗；鍵要照原樣比對，由 YSOpenFieldRules 檢查
		$rows  = isset( $_POST['rows'] ) && is_array( $_POST['rows'] ) ? wp_unslash( $_POST['rows'] ) : [];
		$saved = YSFieldsPage::save( self::post_text( 'object_type' ), self::post_text( 'subtype' ), $rows );
		if ( is_wp_error( $saved ) ) {
			self::fail( $saved );
		}
		wp_send_json_success( [ 'message' => $saved ] );
	}

	/** 註冊沒有生效的模組（1.7.0）：step=detect 改回自動偵測、step=clear 清掉留著的限制（YSModuleMemory）。 */
	public static function module_release(): void {
		self::guard();
		$step = 'clear' === self::post_text( 'step' ) ? 'clear' : 'detect';
		$done = YSModuleMemory::release( self::post_text( 'module' ), $step );
		if ( is_wp_error( $done ) ) {
			self::fail( $done );
		}
		YSModuleRegistry::reset();
		wp_send_json_success( [ 'message' => 'clear' === $step ? '已清掉保留的限制。' : '已改回自動偵測。' ] );
	}

	/** 快速建立：最高權限 MCP（要勾警告確認）。 */
	public static function quick_full(): void {
		self::guard();
		if ( 1 !== self::post_int( 'confirm' ) ) {
			self::fail( new \WP_Error( 'ys_mcp_quick_confirm', '請先勾選「我了解這個代理能用網站上所有的工具」。' ) );
		}
		$result = YSQuickCreate::full( get_current_user_id(), self::post_text( 'name' ) );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		self::audit( YSAgentAudit::CREATED, (int) $result['agent_id'], '快速建立最高權限 MCP（授權 ' . (int) $result['granted'] . ' 個工具' . ( $result['policy_added'] ? '；權限上限加一筆個人設定「全部」' : '' ) . '）' );
		self::no_store();
		wp_send_json_success(
			[
				'message'  => '已建立最高權限 MCP（' . $result['granted'] . ' 個工具，破壞性工具預設要核准）。' . ( $result['policy_added'] ? '你的權限上限原本不是「全部」，已替你加一筆個人設定「全部」。' : '' ) . '金鑰只顯示這一次，請現在複製保存。',
				'agent_id' => $result['agent_id'],
				'key'      => $result['key'],
				'command'  => YSAdminMenu::claude_command( $result['key'] ),
				'snippets' => YSAdminMenu::client_snippets( $result['key'] ),
				'next'     => YSAdminMenu::url( 'connections', [ 'agent' => $result['agent_id'] ] ),
			]
		);
	}

	/** 快速建立：指定權限 MCP。 */
	public static function quick_scoped(): void {
		self::guard();
		$target = self::post_int( 'user_id' );
		$scope  = self::post_scope();
		$result = YSQuickCreate::scoped( get_current_user_id(), $target > 0 ? $target : get_current_user_id(), self::post_text( 'name' ), $scope, 1 === self::post_int( 'add_policy' ) );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		self::audit( YSAgentAudit::CREATED, (int) $result['agent_id'], '快速建立指定權限 MCP（範圍 ' . YSToolScope::summary( $scope ) . '，授權 ' . (int) $result['granted'] . ' 個工具' . ( $result['policy_added'] ? '；範圍加進綁定帳號的權限上限' : '' ) . '）' );
		self::no_store();
		wp_send_json_success(
			[
				'message'  => '已建立指定權限 MCP（' . $result['granted'] . ' 個工具' . ( $result['skipped'] > 0 ? '；' . $result['skipped'] . ' 個工具綁定帳號沒有權限，沒有授權' : '' ) . '）。' . ( $result['policy_added'] ? '已把這個範圍加進綁定帳號的權限上限（個人設定）。' : '' ) . ( $result['policy_covered'] ? '綁定帳號的權限上限已涵蓋這個範圍，沒有另外加個人設定。' : '' ) . '金鑰只顯示這一次，請現在複製保存。',
				'agent_id' => $result['agent_id'],
				'key'      => $result['key'],
				'command'  => YSAdminMenu::claude_command( $result['key'] ),
				'snippets' => YSAdminMenu::client_snippets( $result['key'] ),
				'next'     => YSAdminMenu::url( 'connections', [ 'agent' => $result['agent_id'] ] ),
			]
		);
	}

	/** 精靈第三步：伺服器算出要給的能力、用得到與用不到的工具（不建立任何東西）。 */
	public static function wizard_preview(): void {
		self::guard();
		$scope = self::post_scope();
		if ( YSToolScope::is_empty( $scope ) ) {
			self::fail( new \WP_Error( 'ys_mcp_quick_scope', '請至少選一個預設組合或一個工具。' ) );
		}
		$preview  = YSQuickCreate::wizard_preview( $scope );
		$unusable = [];
		foreach ( $preview['unusable'] as $name => $why ) {
			$unusable[] = [
				'tool'   => YSAbilityPolicy::tool_name( (string) $name ),
				'reason' => (string) $why,
			];
		}
		wp_send_json_success(
			[
				'summary'     => YSToolScope::summary( $scope ),
				'caps'        => $preview['caps'],
				'reasons'     => $preview['reasons'],
				'missing'     => array_values( array_filter( $preview['caps'], static fn( string $cap ): bool => ! current_user_can( $cap ) ) ),
				'usable'      => count( $preview['usable'] ),
				'third_party' => count( $preview['third_party'] ),
				'unusable'    => $unusable,
			]
		);
	}

	/** 專用帳號精靈：建立帳號、代理、授權（回傳一次性金鑰）。 */
	public static function quick_wizard(): void {
		self::guard();
		$result = YSQuickCreate::wizard(
			get_current_user_id(),
			[
				'login'        => self::post_text( 'login' ),
				'display_name' => self::post_text( 'display_name' ),
				'agent_name'   => self::post_text( 'agent_name' ),
			],
			self::post_scope()
		);
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		$bot = get_userdata( (int) $result['user_id'] );
		self::audit( YSAgentAudit::CREATED, (int) $result['agent_id'], '用專用帳號精靈建立（新帳號 ' . ( $bot ? $bot->user_login : '#' . (int) $result['user_id'] ) . '（#' . (int) $result['user_id'] . '），授權 ' . (int) $result['granted'] . ' 個工具）' );
		self::no_store();
		wp_send_json_success(
			[
				'message'  => '已建立專用帳號與代理（' . $result['granted'] . ' 個工具）。這個帳號不能登入，只能透過 MCP 使用。金鑰只顯示這一次，請現在複製保存。',
				'agent_id' => $result['agent_id'],
				'user_id'  => $result['user_id'],
				'key'      => $result['key'],
				'command'  => YSAdminMenu::claude_command( $result['key'] ),
				'snippets' => YSAdminMenu::client_snippets( $result['key'] ),
				'next'     => YSAdminMenu::url( 'connections', [ 'agent' => $result['agent_id'] ] ),
			]
		);
	}

	/** 刪除專用帳號（要確認；內容轉給操作者、名下代理停用）。 */
	public static function assistant_delete(): void {
		self::guard();
		if ( 1 !== self::post_int( 'confirm' ) ) {
			self::fail( new \WP_Error( 'ys_mcp_assistant_confirm', '請確認要刪除這個帳號。' ) );
		}
		$result = YSAssistantAccount::delete( self::post_int( 'user_id' ), get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		wp_send_json_success(
			[
				'message' => '已刪除專用帳號：名下代理已停用、金鑰作廢，內容轉給你。',
				'next'    => YSAdminMenu::url( 'connections' ),
			]
		);
	}

	/**
	 * 代理操作寫稽核（操作者＝目前管理員；代理在操作後讀，刪除的由呼叫端先讀好再記）。
	 *
	 * @param string $event    YSAgentAudit 事件。
	 * @param int    $agent_id 代理 ID。
	 * @param string $what     做了什麼。
	 */
	private static function audit( string $event, int $agent_id, string $what ): void {
		$agent = YSAgentRepository::find( $agent_id );
		if ( $agent ) {
			YSAgentAudit::record( $event, $agent, get_current_user_id(), YSAgentAudit::VIA_ADMIN, $what );
		}
	}

	/** 含金鑰的回應不准被快取。 */
	private static function no_store(): void {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		}
	}
}
