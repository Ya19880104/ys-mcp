<?php
/**
 * MCP 主控台的寫入（admin-ajax，0.4.0-beta.1）
 *
 * 每個 handler 先 guard()：nonce（ys_mcp_console）＋主控台等級（檢視或管理），不過就 403；目標（連線、核准單）不存在回 404。
 * 管理動作再過 YSConsoleAccess::check_*（權限比自己高的帳號不能動、「永遠要核准」只有管理員能核准、自己的單照核准規則）。
 * 操作都寫稽核（YSAgentAudit，入口＝主控台，user_id＝操作者）。
 * 主控台沒有刪除連線、重新產生金鑰、改授權：那些只有 manage_options，在「MCP 系統設定」。
 *
 * 存取設定的儲存（access_save）是系統設定頁「主控台存取」分頁送來的：nonce ys_mcp_admin＋manage_options。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Audit\YSAgentAudit;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Policy\YSConsoleAccess;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

final class YSConsoleAjax {

	/** wp_ajax_ 動作 => 方法。 */
	public const ACTIONS = [
		'ys_mcp_console_agent_status'    => 'agent_status',
		'ys_mcp_console_agent_revoke'    => 'agent_revoke',
		'ys_mcp_console_approval_decide' => 'approval_decide',
		'ys_mcp_console_approval_detail' => 'approval_detail',
		'ys_mcp_console_access_save'     => 'access_save',
	];

	/**
	 * nonce＋主控台等級。回傳目前使用者 ID。
	 *
	 * @param string $level YSConsoleAccess::VIEW／MANAGE。
	 */
	private static function guard( string $level ): int {
		if ( false === check_ajax_referer( YSConsolePage::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( '頁面已過期，請重新整理後再試。', 'ys-mcp' ) ], 403 );
		}
		$me = get_current_user_id();
		$ok = YSConsoleAccess::MANAGE === $level ? YSConsoleAccess::can_manage( $me ) : YSConsoleAccess::can_view( $me );
		if ( ! $ok ) {
			wp_send_json_error( [ 'message' => YSConsoleAccess::can_view( $me ) ? __( '你的主控台權限是「檢視」，只能看，不能操作。', 'ys-mcp' ) : __( '權限不足。', 'ys-mcp' ) ], 403 );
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
	 * 取 POST 整數。
	 *
	 * @param string $key 鍵。
	 */
	private static function post_int( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() 已驗
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? absint( $_POST[ $key ] ) : 0;
	}

	/**
	 * 取 POST 字串陣列。
	 *
	 * @param string $key 鍵。
	 * @return string[]
	 */
	private static function post_list( string $key ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 呼叫端已驗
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
	 * WP_Error → JSON 錯誤。
	 *
	 * @param \WP_Error $error  錯誤。
	 * @param int       $status HTTP 狀態碼。
	 */
	private static function fail( \WP_Error $error, int $status = 400 ): void {
		wp_send_json_error( [ 'message' => $error->get_error_message() ], $status );
	}

	/**
	 * 取連線；不存在就 404。
	 *
	 * @return array<string, mixed>
	 */
	private static function require_agent(): array {
		$agent = YSAgentRepository::find( self::post_int( 'agent_id' ) );
		if ( ! $agent ) {
			self::fail( new \WP_Error( 'ys_mcp_agent_not_found', __( '找不到這個連線。', 'ys-mcp' ) ), 404 );
		}
		return (array) $agent;
	}

	/**
	 * 取核准單；不存在就 404。
	 *
	 * @return array<string, mixed>
	 */
	private static function require_approval(): array {
		$id  = self::post_int( 'approval_id' );
		$row = YSApprovalRepository::find( $id );
		if ( ! $row ) {
			self::fail( new \WP_Error( 'ys_mcp_approval_not_found', sprintf( /* translators: %s: 核准單號 */ __( '找不到核准單 #%s。', 'ys-mcp' ), $id ) ), 404 );
		}
		return (array) $row;
	}

	/** 停用／啟用別人的連線。 */
	public static function agent_status(): void {
		$me     = self::guard( YSConsoleAccess::MANAGE );
		$agent  = self::require_agent();
		$status = self::post_text( 'status' );
		$can    = YSConsoleAccess::check_status( $me, $agent, $status );
		if ( is_wp_error( $can ) ) {
			self::fail( $can, 403 );
		}
		$result = YSAgentRepository::set_status( (int) $agent['id'], $status, $me );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		$after = YSAgentRepository::find( (int) $agent['id'] );
		if ( $after && (string) $agent['status'] !== $status ) {
			YSAgentRepository::STATUS_ACTIVE === $status
				? YSAgentAudit::record( YSAgentAudit::ENABLED, $after, $me, YSAgentAudit::VIA_CONSOLE, YSAdminUi::pick( __( '啟用|稽核', 'ys-mcp' ) ) )
				: YSAgentAudit::record( YSAgentAudit::DISABLED, $after, $me, YSAgentAudit::VIA_CONSOLE, __( '停用（OAuth 連線撤銷、未用掉的核准單關閉）', 'ys-mcp' ) );
		}
		wp_send_json_success( [ 'message' => YSAgentRepository::STATUS_ACTIVE === $status ? __( '連線已啟用。', 'ys-mcp' ) : __( '連線已停用，金鑰暫時不能用；OAuth 連線已撤銷，要重新授權。', 'ys-mcp' ) ] );
	}

	/** 撤銷別人的連線（金鑰與 OAuth 連線永久失效）。 */
	public static function agent_revoke(): void {
		$me    = self::guard( YSConsoleAccess::MANAGE );
		$agent = self::require_agent();
		$can   = YSConsoleAccess::check_revoke( $me, $agent );
		if ( is_wp_error( $can ) ) {
			self::fail( $can, 403 );
		}
		$result = YSAgentRepository::revoke( (int) $agent['id'] );
		if ( is_wp_error( $result ) ) {
			self::fail( $result );
		}
		$after = YSAgentRepository::find( (int) $agent['id'] );
		YSAgentAudit::record( YSAgentAudit::REVOKED, $after ? $after : $agent, $me, YSAgentAudit::VIA_CONSOLE, __( '撤銷（金鑰與 OAuth 連線永久失效）', 'ys-mcp' ) );
		wp_send_json_success( [ 'message' => __( '連線已撤銷，金鑰與 OAuth 連線永久失效。', 'ys-mcp' ) ] );
	}

	/** 核准或拒絕核准單。 */
	public static function approval_decide(): void {
		$me       = self::guard( YSConsoleAccess::MANAGE );
		$row      = self::require_approval();
		$id       = (int) $row['id'];
		$decision = self::post_text( 'decision' );
		$agent    = YSAgentRepository::find( (int) $row['agent_id'] );
		$agent    = $agent ? $agent : [ 'id' => (int) $row['agent_id'], 'name' => '', 'user_id' => (int) $row['user_id'] ];
		$tool     = YSAbilityPolicy::tool_name( (string) $row['ability'] );
		if ( 'approve' === $decision ) {
			$can = YSConsoleAccess::check_approve( $me, $row );
			if ( is_wp_error( $can ) ) {
				self::fail( $can, 403 );
			}
			if ( ! YSApprovalRepository::approve( $id, $me, (int) YSSettings::get( 'approval_ttl_hours' ) ) ) {
				self::fail( new \WP_Error( 'ys_mcp_approval_state', sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 已經不是待核准狀態（可能已過期或處理過了）。', 'ys-mcp' ), $id ) ) );
			}
			YSAgentAudit::record( YSAgentAudit::APPROVAL_APPROVED, $agent, $me, YSAgentAudit::VIA_CONSOLE, sprintf( /* translators: 1: 核准單號 2: 工具 */ __( '核准核准單 #%1$s（%2$s）', 'ys-mcp' ), $id, $tool ), $id );
			wp_send_json_success( [ 'message' => YSAdminUi::sentences( [ sprintf( /* translators: %s: 核准單號 */ __( '已核准 #%s。AI 用相同參數加上核准單號重送後就會執行（只能用一次）。', 'ys-mcp' ), $id ), \YangSheep\MCP\Approvals\YSPreBackup::approved_message( $id ) ] ) ] );
		}
		// 1.1.0：重試執行前備份——和核准同樣的權限。
		if ( 'retry_backup' === $decision ) {
			$can = YSConsoleAccess::check_approve( $me, $row );
			if ( is_wp_error( $can ) ) {
				self::fail( $can, 403 );
			}
			YSAdminAjax::send_retry( $id );
		}
		if ( 'reject' === $decision ) {
			$can = YSConsoleAccess::check_reject( $me, $row );
			if ( is_wp_error( $can ) ) {
				self::fail( $can, 403 );
			}
			if ( ! YSApprovalRepository::reject( $id, $me, mb_substr( self::post_text( 'note' ), 0, 500 ) ) ) {
				self::fail( new \WP_Error( 'ys_mcp_approval_state', sprintf( /* translators: %s: 核准單號 */ __( '核准單 #%s 已經處理過了，不能再拒絕。', 'ys-mcp' ), $id ) ) );
			}
			YSAgentAudit::record( YSAgentAudit::APPROVAL_REJECTED, $agent, $me, YSAgentAudit::VIA_CONSOLE, sprintf( /* translators: 1: 核准單號 2: 工具 */ __( '拒絕核准單 #%1$s（%2$s）', 'ys-mcp' ), $id, $tool ), $id );
			wp_send_json_success( [ 'message' => sprintf( /* translators: %s: 核准單號 */ __( '已拒絕 #%s。', 'ys-mcp' ), $id ) ] );
		}
		self::fail( new \WP_Error( 'ys_mcp_bad_decision', __( '不認得的動作。', 'ys-mcp' ) ) );
	}

	/** 展開核准單內容（檢視級也可以；權限比自己高的帳號的單看不到）。 */
	public static function approval_detail(): void {
		$me  = self::guard( YSConsoleAccess::VIEW );
		$row = self::require_approval();
		if ( ! YSConsoleAccess::can_see_content( $me, (int) $row['user_id'], 'approval' ) ) {
			self::fail( new \WP_Error( 'ys_mcp_console_denied', __( '綁定的帳號有你沒有的權限，看不到這張單的內容。', 'ys-mcp' ) ), 403 );
		}
		wp_send_json_success( [ 'html' => YSAdminMenu::approval_detail_html( $row ) ] );
	}

	/** 系統設定「主控台存取」：兩級各自的角色與使用者（只有 manage_options）。 */
	public static function access_save(): void {
		if ( false === check_ajax_referer( YSAdminMenu::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( '頁面已過期，請重新整理後再試。', 'ys-mcp' ) ], 403 );
		}
		if ( ! current_user_can( YSAdminMenu::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( '只有網站管理員能改主控台存取。', 'ys-mcp' ) ], 403 );
		}
		$config = [];
		foreach ( [ YSConsoleAccess::VIEW, YSConsoleAccess::MANAGE ] as $level ) {
			$roles = self::post_list( $level . '_roles' );
			$users = array_values( array_filter( array_map( 'absint', self::post_list( $level . '_users' ) ) ) );
			if ( count( $roles ) > YSConsoleAccess::MAX_ENTRIES || count( $users ) > YSConsoleAccess::MAX_ENTRIES ) {
				self::fail( new \WP_Error( 'ys_mcp_console_too_many', sprintf( /* translators: %s: 上限 */ __( '每一級的角色或使用者各最多 %s 筆。', 'ys-mcp' ), YSConsoleAccess::MAX_ENTRIES ) ) );
			}
			$config[ $level ] = [
				'roles' => $roles,
				'users' => $users,
			];
		}
		if ( ! YSConsoleAccess::save( $config ) ) {
			self::fail( new \WP_Error( 'ys_mcp_console_save', __( '主控台存取儲存失敗。', 'ys-mcp' ) ) );
		}
		$saved = YSConsoleAccess::config();
		wp_send_json_success(
			[
				'message' => sprintf(
					/* translators: 1: 檢視級角色數 2: 檢視級使用者數 3: 管理級角色數 4: 管理級使用者數 */
					__( '已儲存。檢視：%1$s 個角色、%2$s 位使用者；管理：%3$s 個角色、%4$s 位使用者（網站管理員一律可以用）。', 'ys-mcp' ),
					count( $saved['view']['roles'] ),
					count( $saved['view']['users'] ),
					count( $saved['manage']['roles'] ),
					count( $saved['manage']['users'] )
				),
			]
		);
	}
}
