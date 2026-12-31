<?php
/**
 * WP-CLI：wp ys-mcp …
 *
 * 管理代理、授權、核准單，查稽核紀錄與工具清單。金鑰明文只在 agent create／agent rotate 印一次。
 *
 * @package YangSheep\MCP\Cli
 */

namespace YangSheep\MCP\Cli;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Audit\YSAgentAudit;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * 管理 YS MCP 的代理、授權、核准單與稽核紀錄。
 */
final class YSMcpCommand {

	/**
	 * 代理：create、list、update、enable、disable、rotate、revoke、delete。
	 *
	 * create、改綁（update --bind-user）、rotate 會檢查綁定權限：帶 WP-CLI 全域參數 --user=<帳號> 執行時照那個帳號檢查
	 * （要能管理對方、不能綁給權限比自己大的人）；沒帶 --user 時視為主機管理者。改綁後舊金鑰作廢，要再 rotate。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-mcp agent create --name="Claude Code" --bind-user=editor01 --expires=2026-12-31 --ip=203.0.113.0/24
	 *     wp ys-mcp agent create --name=test --bind-user=1 --porcelain
	 *     wp ys-mcp agent list --format=json
	 *     wp ys-mcp agent update 3 --name="新名稱" --expires=
	 *     wp ys-mcp agent disable 3
	 *     wp ys-mcp agent rotate 3 --porcelain
	 *     wp ys-mcp agent revoke 3
	 *     wp ys-mcp agent delete 3
	 *
	 * @param array<int, string>    $args       位置參數。
	 * @param array<string, string> $assoc_args 選項。
	 */
	public function agent( $args, $assoc_args ): void {
		$action = (string) ( $args[0] ?? '' );
		$id     = isset( $args[1] ) ? absint( $args[1] ) : 0;
		switch ( $action ) {
			case 'create':
				$data   = $this->agent_fields( $assoc_args );
				$result = YSAgentRepository::create( $data, get_current_user_id() );
				$this->check( $result );
				[ $new_id, $key ] = $result;
				$this->record_agent_op( YSAgentAudit::CREATED, (int) $new_id, \YangSheep\MCP\Admin\YSAdminUi::pick( __( '建立|稽核', 'ys-mcp' ) ) );
				if ( isset( $assoc_args['porcelain'] ) ) {
					\WP_CLI::line( $new_id . "\t" . $key );
					return;
				}
				\WP_CLI::success( "代理 #{$new_id} 已建立。金鑰只顯示這一次：" );
				\WP_CLI::line( $key );
				\WP_CLI::line( '還沒授權任何工具：wp ys-mcp grant set ' . $new_id . ' ys-mcp/site-overview' );
				return;

			case 'list':
				$rows = [];
				foreach ( YSAgentRepository::all() as $row ) {
					$user   = get_userdata( (int) $row['user_id'] );
					$rows[] = [
						'id'         => (int) $row['id'],
						'name'       => $row['name'],
						'user'       => $user ? $user->user_login : '#' . (int) $row['user_id'],
						'status'     => $row['status'],
						'key_prefix' => null !== $row['key_hash'] ? $row['key_prefix'] : '',
						'grants'     => YSGrantRepository::count_for_agent( (int) $row['id'] ),
						'expires_at' => (string) $row['expires_at'],
						'ip'         => str_replace( "\n", ',', (string) $row['ip_allowlist'] ),
						'last_used'  => (string) $row['last_used_at'],
					];
				}
				\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, [ 'id', 'name', 'user', 'status', 'key_prefix', 'grants', 'expires_at', 'ip', 'last_used' ] );
				return;

			case 'update':
				$this->need_id( $id );
				$before = YSAgentRepository::find( $id );
				$this->check( YSAgentRepository::update( $id, $this->agent_fields( $assoc_args, true ), get_current_user_id() ) );
				$after = YSAgentRepository::find( $id );
				$diff  = $before && $after ? YSAgentAudit::update_diff( $before, $after ) : '';
				if ( '' !== $diff ) {
					YSAgentAudit::record( YSAgentAudit::UPDATED, $after, get_current_user_id(), YSAgentAudit::VIA_CLI, sprintf( /* translators: %s: 改了哪些欄位 */ __( '修改設定（%s）', 'ys-mcp' ), $diff ) );
				}
				if ( $before && $after && (int) $before['user_id'] !== (int) $after['user_id'] ) {
					\WP_CLI::success( "代理 #{$id} 已改綁使用者：舊金鑰已作廢、OAuth 連線與還沒用掉的核准單已關閉。請執行 wp ys-mcp agent rotate {$id} 產生新金鑰。" );
					return;
				}
				\WP_CLI::success( "代理 #{$id} 已更新。" );
				return;

			case 'enable':
			case 'disable':
				$this->need_id( $id );
				$this->check( YSAgentRepository::can_manage_agent( get_current_user_id(), $id ) );
				$before = YSAgentRepository::find( $id );
				$status = 'enable' === $action ? YSAgentRepository::STATUS_ACTIVE : YSAgentRepository::STATUS_DISABLED;
				$this->check( YSAgentRepository::set_status( $id, $status, get_current_user_id() ) );
				if ( $before && (string) $before['status'] !== $status ) {
					'enable' === $action
						? $this->record_agent_op( YSAgentAudit::ENABLED, $id, \YangSheep\MCP\Admin\YSAdminUi::pick( __( '啟用|稽核', 'ys-mcp' ) ) )
						: $this->record_agent_op( YSAgentAudit::DISABLED, $id, __( '停用（OAuth 連線撤銷、未用掉的核准單關閉）', 'ys-mcp' ) );
				}
				\WP_CLI::success( "代理 #{$id} 已" . ( 'enable' === $action ? '啟用' : '停用' ) . '。' );
				return;

			case 'rotate':
				$this->need_id( $id );
				$key = YSAgentRepository::rotate_key( $id, get_current_user_id() );
				$this->check( $key );
				$this->record_agent_op( YSAgentAudit::KEY_ROTATED, $id, __( '重新產生金鑰（舊金鑰立刻失效）', 'ys-mcp' ) );
				if ( isset( $assoc_args['porcelain'] ) ) {
					\WP_CLI::line( (string) $key );
					return;
				}
				\WP_CLI::success( "代理 #{$id} 的新金鑰（只顯示這一次，舊金鑰已失效）：" );
				\WP_CLI::line( (string) $key );
				return;

			case 'revoke':
				$this->need_id( $id );
				$this->check( YSAgentRepository::can_manage_agent( get_current_user_id(), $id ) );
				$this->check( YSAgentRepository::revoke( $id ) );
				$this->record_agent_op( YSAgentAudit::REVOKED, $id, __( '撤銷（金鑰與 OAuth 連線永久失效）', 'ys-mcp' ) );
				\WP_CLI::success( "代理 #{$id} 已撤銷。" );
				return;

			case 'delete':
				$this->need_id( $id );
				$this->check( YSAgentRepository::can_manage_agent( get_current_user_id(), $id ) );
				$before = YSAgentRepository::find( $id );
				$result = YSAgentRepository::delete( $id );
				// 1.4.1：啟用中的代理不能刪，錯誤訊息附上可以直接執行的下一步指令（自動化腳本好接）。
				if ( is_wp_error( $result ) && 'ys_mcp_agent_active' === $result->get_error_code() ) {
					\WP_CLI::error( $result->get_error_message() . "撤銷：wp ys-mcp agent revoke {$id}；停用：wp ys-mcp agent disable {$id}" );
				}
				$this->check( $result );
				if ( $before ) {
					YSAgentAudit::record( YSAgentAudit::DELETED, $before, get_current_user_id(), YSAgentAudit::VIA_CLI, __( '刪除（連同授權；稽核紀錄保留）', 'ys-mcp' ) );
				}
				\WP_CLI::success( "代理 #{$id} 已刪除（稽核紀錄保留）。" );
				return;
		}
		\WP_CLI::error( '用法：wp ys-mcp agent <create|list|update|enable|disable|rotate|revoke|delete> …' );
	}

	/**
	 * 授權：set、remove、list。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-mcp grant set 3 ys-mcp/posts-list ys-mcp/post-get
	 *     wp ys-mcp grant set 3 ys-mcp/post-trash --mode=approval
	 *     wp ys-mcp grant set 3 --pack=core
	 *     wp ys-mcp grant set 3 --pack=core-blocks
	 *     wp ys-mcp grant set 3 --pack=ys-mcp-core-blocks
	 *     wp ys-mcp grant remove 3 ys-mcp/post-trash
	 *     wp ys-mcp grant list 3
	 *
	 * @param array<int, string>    $args       位置參數。
	 * @param array<string, string> $assoc_args 選項。
	 */
	public function grant( $args, $assoc_args ): void {
		$action   = (string) ( $args[0] ?? '' );
		$agent_id = isset( $args[1] ) ? absint( $args[1] ) : 0;
		$this->need_id( $agent_id );
		if ( ! YSAgentRepository::find( $agent_id ) ) {
			\WP_CLI::error( "找不到代理 #{$agent_id}。" );
		}
		$names = array_slice( $args, 2 );
		if ( 'list' !== $action ) {
			$this->check( YSAgentRepository::can_manage_agent( get_current_user_id(), $agent_id ) );
		}
		$prior = YSGrantRepository::for_agent( $agent_id );

		switch ( $action ) {
			case 'set':
				if ( isset( $assoc_args['pack'] ) ) {
					// 0.2.0-beta.3：工具包代稱或類別都收（core、core-blocks、ys-mcp-core-blocks）；找不到時列出可用的名稱。
					$picked = YSPackRegistry::resolve_pack_selector( (string) $assoc_args['pack'] );
					if ( is_wp_error( $picked ) ) {
						\WP_CLI::error( $picked->get_error_message() );
					}
					\WP_CLI::log( $picked['label'] . '：' . count( $picked['names'] ) . ' 個工具。' );
					$names = array_merge( $names, $picked['names'] );
				}
				if ( [] === $names ) {
					\WP_CLI::error( '請指定 ability 名稱或 --pack。' );
				}
				foreach ( $names as $name ) {
					$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
					if ( ! $ability instanceof \WP_Ability ) {
						\WP_CLI::warning( "沒有這個 ability：{$name}" );
						continue;
					}
					// 1.2.0：封鎖的（mcp-adapter/、提供者宣告 meta.mcp.public=false、filter 加的）跟後台一樣不存，並說明原因。
					$blocked = YSAbilityPolicy::blocked_reason( (string) $name );
					if ( '' !== $blocked ) {
						\WP_CLI::warning( '沒有授權：' . $blocked );
						continue;
					}
					$mode = isset( $assoc_args['mode'] ) ? (string) $assoc_args['mode'] : YSAbilityPolicy::default_mode_for( $ability );
					if ( ! YSGrantRepository::set( $agent_id, $name, $mode, YSGrantRepository::SET_BY_ADMIN ) ) {
						\WP_CLI::warning( "授權失敗：{$name}" );
						continue;
					}
					$saved = YSGrantRepository::for_agent( $agent_id )[ $name ] ?? $mode;
					\WP_CLI::log( "已授權 {$name}（{$saved}）" );
				}
				$this->audit_grants( $agent_id, $prior );
				\WP_CLI::success( '完成。' );
				return;

			case 'remove':
				foreach ( $names as $name ) {
					YSGrantRepository::remove( $agent_id, $name );
				}
				$this->audit_grants( $agent_id, $prior );
				\WP_CLI::success( '已移除 ' . count( $names ) . ' 個授權。' );
				return;

			case 'list':
				$rows = [];
				foreach ( YSGrantRepository::for_agent( $agent_id ) as $name => $mode ) {
					$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( (string) $name ) : null;
					$rows[]  = [
						'ability'   => $name,
						'tool'      => YSAbilityPolicy::tool_name( (string) $name ),
						'mode'      => $mode,
						'risk'      => $ability instanceof \WP_Ability ? YSAbilityPolicy::risk( $ability ) : '（未註冊）',
						'available' => $ability instanceof \WP_Ability && YSPackRegistry::dependency_ok( (string) $name ) ? 'yes' : 'no',
					];
				}
				\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, [ 'ability', 'tool', 'mode', 'risk', 'available' ] );
				return;
		}
		\WP_CLI::error( '用法：wp ys-mcp grant <set|remove|list> <代理ID> [ability…]' );
	}

	/**
	 * 列出網站的 REST 路由（樣板、namespace、方法類別與能不能授權）；給 --agent 時另列那個代理的授權模式。
	 *
	 * ## OPTIONS
	 *
	 * [--namespace=<namespace>]
	 * : 只列這個 namespace（例：/wp/v2）。
	 *
	 * [--search=<text>]
	 * : 樣板含這段文字。
	 *
	 * [--agent=<id>]
	 * : 代理 ID（顯示授權模式）。
	 *
	 * [--format=<format>]
	 * : table、json、csv。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-mcp routes --namespace=/wp/v2
	 *     wp ys-mcp routes --agent=3 --search=posts --format=json
	 *
	 * @param array<int, string>    $args       位置參數。
	 * @param array<string, string> $assoc_args 選項。
	 */
	public function routes( $args, $assoc_args ): void {
		unset( $args );
		$namespace = isset( $assoc_args['namespace'] ) ? '/' . trim( (string) $assoc_args['namespace'], '/' ) : '';
		$search    = strtolower( (string) ( $assoc_args['search'] ?? '' ) );
		$grants    = isset( $assoc_args['agent'] ) ? YSGrantRepository::routes_for_agent( absint( $assoc_args['agent'] ) ) : [];
		$rows      = [];
		foreach ( YSRestRoutes::table() as $entry ) {
			if ( '' !== $namespace && ! YSRestRoutes::covers( $namespace, $entry['template'] ) ) {
				continue;
			}
			if ( '' !== $search && false === strpos( strtolower( $entry['template'] ), $search ) ) {
				continue;
			}
			$row = [
				'route'     => $entry['template'],
				'namespace' => $entry['namespace'],
			];
			foreach ( YSRestRoutes::CATEGORIES as $category ) {
				$has = false;
				foreach ( $entry['methods'] as $method ) {
					$has = $has || YSRestRoutes::category( $method ) === $category;
				}
				if ( ! $has ) {
					$row[ $category ] = '-';
					continue;
				}
				if ( '' !== YSRestRoutes::blocked( $entry['template'], $category ) ) {
					$row[ $category ] = 'blocked';
					continue;
				}
				$match            = YSRestRoutes::match_grant( $grants, $category, $entry['template'] );
				$row[ $category ] = null === $match ? ( [] === $grants ? 'grantable' : 'none' ) : $match[1];
			}
			$rows[] = $row;
		}
		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, [ 'route', 'namespace', 'GET', 'POST', 'DELETE' ] );
	}

	/**
	 * REST 路由授權（給 rest-request 工具用）：set、remove、list。方法類別 GET／POST（＝POST、PUT、PATCH）／DELETE。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-mcp route-grant set 3 GET /wp/v2/posts
	 *     wp ys-mcp route-grant set 3 POST /wp/v2/pages --mode=approval
	 *     wp ys-mcp route-grant set 3 DELETE /wp/v2/posts
	 *     wp ys-mcp route-grant remove 3 GET /wp/v2/posts
	 *     wp ys-mcp route-grant list 3
	 *
	 * @subcommand route-grant
	 *
	 * @param array<int, string>    $args       位置參數。
	 * @param array<string, string> $assoc_args 選項。
	 */
	public function route_grant( $args, $assoc_args ): void {
		$action   = (string) ( $args[0] ?? '' );
		$agent_id = isset( $args[1] ) ? absint( $args[1] ) : 0;
		$this->need_id( $agent_id );
		if ( ! YSAgentRepository::find( $agent_id ) ) {
			\WP_CLI::error( "找不到代理 #{$agent_id}。" );
		}
		if ( 'list' === $action ) {
			$rows = [];
			foreach ( YSGrantRepository::routes_for_agent( $agent_id ) as $key => $mode ) {
				$rows[] = [
					'grant' => $key,
					'mode'  => $mode,
				];
			}
			\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, [ 'grant', 'mode' ] );
			return;
		}
		$category = strtoupper( (string) ( $args[2] ?? '' ) );
		$prefix   = '/' . trim( (string) ( $args[3] ?? '' ), '/' );
		if ( ! in_array( $category, YSRestRoutes::CATEGORIES, true ) || '/' === $prefix ) {
			\WP_CLI::error( '用法：wp ys-mcp route-grant <set|remove|list> <代理ID> <GET|POST|DELETE> <路由前綴>' );
		}
		$this->check( YSAgentRepository::can_manage_agent( get_current_user_id(), $agent_id ) );
		$key   = $category . ' ' . $prefix;
		$prior = YSGrantRepository::routes_for_agent( $agent_id );
		switch ( $action ) {
			case 'set':
				$agent = YSAgentRepository::find( $agent_id );
				if ( YSAgentRepository::STATUS_REVOKED === ( $agent['status'] ?? '' ) ) {
					\WP_CLI::error( '已撤銷的代理不能再授權。' );
				}
				$this->check( YSRestRoutes::grantable( $category, $prefix ) );
				$mode = (string) ( $assoc_args['mode'] ?? ( 'DELETE' === $category ? YSAbilityPolicy::MODE_APPROVAL : YSAbilityPolicy::MODE_AUTO ) );
				if ( ! in_array( $mode, [ YSAbilityPolicy::MODE_AUTO, YSAbilityPolicy::MODE_APPROVAL ], true ) ) {
					\WP_CLI::error( '--mode 只能是 auto 或 approval。' );
				}
				if ( ! YSGrantRepository::set_route( $agent_id, $key, $mode ) ) {
					\WP_CLI::error( "授權失敗：{$key}" );
				}
				$this->audit_grants( $agent_id, $prior, true );
				\WP_CLI::success( "已授權 {$key}（{$mode}）。" );
				return;

			case 'remove':
				YSGrantRepository::remove_route( $agent_id, $key );
				$this->audit_grants( $agent_id, $prior, true );
				\WP_CLI::success( "已移除 {$key}。" );
				return;
		}
		\WP_CLI::error( '用法：wp ys-mcp route-grant <set|remove|list> <代理ID> <GET|POST|DELETE> <路由前綴>' );
	}

	/**
	 * 核准單：list、approve、reject、retry-backup（1.1.0：執行前備份失敗後重試）。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-mcp approval list --status=pending
	 *     wp ys-mcp approval approve 12
	 *     wp ys-mcp approval reject 12 --note="不要刪這篇"
	 *     wp ys-mcp approval retry-backup 12
	 *
	 * @param array<int, string>    $args       位置參數。
	 * @param array<string, string> $assoc_args 選項。
	 */
	public function approval( $args, $assoc_args ): void {
		$action = (string) ( $args[0] ?? '' );
		$id     = isset( $args[1] ) ? absint( $args[1] ) : 0;
		switch ( $action ) {
			case 'list':
				YSApprovalRepository::expire_stale();
				$status = (string) ( $assoc_args['status'] ?? '' );
				$result = YSApprovalRepository::paginate( 'all' === $status ? '' : $status, 1, max( 1, (int) ( $assoc_args['limit'] ?? 50 ) ) );
				$rows   = array_map(
					static fn( array $r ): array => [
						'id'         => (int) $r['id'],
						'agent_id'   => (int) $r['agent_id'],
						'ability'    => $r['ability'],
						'risk'       => $r['risk'],
						'status'     => $r['status'],
						'created_at' => $r['created_at'],
						'expires_at' => $r['expires_at'],
						'alert'      => empty( $r['preview_alert'] ) ? '' : 'yes',
						'summary'    => (string) ( $r['preview_summary'] ?? '' ),
						'backup'     => trim( (string) ( $r['backup_state'] ?? '' ) . ' ' . (string) ( $r['backup_job'] ?? '' ) ),
					],
					$result['rows']
				);
				\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, [ 'id', 'agent_id', 'ability', 'risk', 'status', 'created_at', 'expires_at', 'alert', 'summary', 'backup' ] );
				return;

			case 'approve':
				$this->need_id( $id );
				$this->check_approval_manage( $id );
				if ( ! YSApprovalRepository::approve( $id, get_current_user_id(), (int) YSSettings::get( 'approval_ttl_hours' ) ) ) {
					\WP_CLI::error( "核准單 #{$id} 不是待核准狀態（可能已過期或處理過）。" );
				}
				\WP_CLI::success( "已核准 #{$id}。" . \YangSheep\MCP\Approvals\YSPreBackup::approved_message( $id ) );
				return;

			case 'retry-backup':
				// 1.1.0：已核准、執行前備份失敗的單重新開始備份。
				$this->need_id( $id );
				$this->check_approval_manage( $id );
				$retry = \YangSheep\MCP\Approvals\YSPreBackup::retry( $id );
				if ( is_wp_error( $retry ) ) {
					\WP_CLI::error( $retry->get_error_message() );
				}
				if ( YSApprovalRepository::BACKUP_FAILED === $retry['state'] ) {
					\WP_CLI::error( "#{$id} 的資料庫備份還是沒有開始：" . $retry['note'] );
				}
				\WP_CLI::success( "#{$id}：" . $retry['note'] );
				return;

			case 'reject':
				$this->need_id( $id );
				$this->check_approval_manage( $id );
				if ( ! YSApprovalRepository::reject( $id, get_current_user_id(), mb_substr( sanitize_text_field( (string) ( $assoc_args['note'] ?? '' ) ), 0, 500 ) ) ) {
					\WP_CLI::error( "核准單 #{$id} 已經處理過了。" );
				}
				\WP_CLI::success( "已拒絕 #{$id}。" );
				return;
		}
		\WP_CLI::error( '用法：wp ys-mcp approval <list|approve|reject|retry-backup> [單號]' );
	}

	/**
	 * 稽核紀錄：list。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-mcp audit list --agent=3 --result=denied --limit=20
	 *
	 * @param array<int, string>    $args       位置參數。
	 * @param array<string, string> $assoc_args 選項。
	 */
	public function audit( $args, $assoc_args ): void {
		if ( 'list' !== ( $args[0] ?? '' ) ) {
			\WP_CLI::error( '用法：wp ys-mcp audit list [--agent=<ID>] [--result=<success|denied|pending|error>] [--ability=<文字>] [--limit=<N>]' );
		}
		$result = YSAuditRepository::paginate(
			[
				'agent_id' => absint( $assoc_args['agent'] ?? 0 ),
				'result'   => (string) ( $assoc_args['result'] ?? '' ),
				'ability'  => (string) ( $assoc_args['ability'] ?? '' ),
			],
			1,
			max( 1, (int) ( $assoc_args['limit'] ?? 20 ) )
		);
		$rows = array_map(
			static fn( array $r ): array => [
				'id'          => (int) $r['id'],
				'created_at'  => $r['created_at'],
				'agent_id'    => (int) $r['agent_id'],
				'ability'     => $r['ability'],
				'result'      => $r['result'],
				'error_code'  => $r['error_code'],
				'approval_id' => (int) $r['approval_id'],
				'message'     => $r['message'],
				'input'       => $r['input_summary'],
			],
			$result['rows']
		);
		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, [ 'id', 'created_at', 'agent_id', 'ability', 'result', 'error_code', 'approval_id', 'message', 'input' ] );
	}

	/**
	 * 列出所有已註冊的工具（含第三方）與風險、預設模式。
	 *
	 * ## EXAMPLES
	 *
	 *     wp ys-mcp tools --format=json
	 *
	 * @param array<int, string>    $args       位置參數。
	 * @param array<string, string> $assoc_args 選項。
	 */
	public function tools( $args, $assoc_args ): void {
		unset( $args );
		$rows = [];
		foreach ( YSPackRegistry::abilities_by_category() as $category => $abilities ) {
			foreach ( $abilities as $ability ) {
				$risk   = YSAbilityPolicy::risk( $ability );
				$always = YSAbilityPolicy::is_always_approval( $ability );
				$rows[] = [
					'ability'      => $ability->get_name(),
					'tool'         => YSAbilityPolicy::tool_name( $ability->get_name() ),
					'category'     => $category,
					'risk'         => $risk,
					'default_mode' => $always ? 'approval（永遠）' : YSAbilityPolicy::default_mode_for( $ability ),
					'own'          => YSAbilityPolicy::is_own( $ability->get_name() ) ? 'yes' : 'no',
				];
			}
		}
		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, [ 'ability', 'tool', 'category', 'risk', 'default_mode', 'own' ] );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 代理欄位。
	 *
	 * @param array<string, string> $assoc  選項。
	 * @param bool                  $update 是否為修改（只帶有送的欄位）。
	 * @return array<string, mixed>
	 */
	private function agent_fields( array $assoc, bool $update = false ): array {
		$data = [];
		if ( isset( $assoc['name'] ) || ! $update ) {
			$data['name'] = (string) ( $assoc['name'] ?? '' );
		}
		if ( isset( $assoc['description'] ) ) {
			$data['description'] = (string) $assoc['description'];
		}
		// 不用 --user：那是 WP-CLI 的全域參數（切換執行身分），不會傳進來。
		if ( isset( $assoc['bind-user'] ) || ! $update ) {
			$data['user_id'] = $this->resolve_user( (string) ( $assoc['bind-user'] ?? '' ) );
		}
		if ( array_key_exists( 'expires', $assoc ) ) {
			$data['expires_at'] = true === $assoc['expires'] ? '' : (string) $assoc['expires'];
		}
		if ( array_key_exists( 'ip', $assoc ) ) {
			$data['ip_allowlist'] = str_replace( ',', "\n", true === $assoc['ip'] ? '' : (string) $assoc['ip'] );
		}
		return $data;
	}

	/**
	 * 使用者：ID、帳號或 email。
	 *
	 * @param string $value 輸入。
	 */
	private function resolve_user( string $value ): int {
		if ( '' === $value ) {
			\WP_CLI::error( '請用 --bind-user 指定綁定的 WordPress 帳號（ID、帳號或 email）。' );
		}
		$user = ctype_digit( $value ) ? get_user_by( 'id', (int) $value ) : ( get_user_by( 'login', $value ) ?: get_user_by( 'email', $value ) );
		if ( ! $user ) {
			\WP_CLI::error( "找不到使用者：{$value}" );
		}
		return (int) $user->ID;
	}

	/**
	 * 代理操作寫稽核（操作者＝--user 指定的帳號，沒帶時 0＝主機管理者）。
	 *
	 * @param string $event    YSAgentAudit 事件。
	 * @param int    $agent_id 代理 ID。
	 * @param string $what     做了什麼。
	 */
	private function record_agent_op( string $event, int $agent_id, string $what ): void {
		$agent = YSAgentRepository::find( $agent_id );
		if ( $agent ) {
			YSAgentAudit::record( $event, $agent, get_current_user_id(), YSAgentAudit::VIA_CLI, $what );
		}
	}

	/**
	 * 授權變更寫稽核（沒有變化就不記）。
	 *
	 * @param int                   $agent_id 代理 ID。
	 * @param array<string, string> $prior    變更前的授權。
	 * @param bool                  $routes   REST 路由授權。
	 */
	private function audit_grants( int $agent_id, array $prior, bool $routes = false ): void {
		$now  = $routes ? YSGrantRepository::routes_for_agent( $agent_id ) : YSGrantRepository::for_agent( $agent_id );
		$diff = YSAgentAudit::grants_diff( $prior, $now, $routes );
		if ( '' !== $diff ) {
			$this->record_agent_op( $routes ? YSAgentAudit::ROUTES : YSAgentAudit::GRANTS, $agent_id, sprintf(
				$routes
					/* translators: %s: 前後差異 */
					? __( '變更 REST 路由授權（%s）', 'ys-mcp' )
					/* translators: %s: 前後差異 */
					: __( '變更工具授權（%s）', 'ys-mcp' ),
				$diff
			) );
		}
	}

	/**
	 * 需要 ID。
	 *
	 * @param int $id ID。
	 */
	private function need_id( int $id ): void {
		if ( $id <= 0 ) {
			\WP_CLI::error( '請指定 ID。' );
		}
	}

	/**
	 * WP_Error 就結束。
	 *
	 * @param mixed $result 結果。
	 */
	private function check( $result ): void {
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
	}

	/**
	 * 帶 --user 時，操作者要能管理核准單綁定的帳號（和後台相同規則）。
	 *
	 * @param int $id 核准單 ID。
	 */
	private function check_approval_manage( int $id ): void {
		$row = YSApprovalRepository::find( $id );
		if ( $row ) {
			$this->check( YSAgentRepository::can_manage( get_current_user_id(), (int) $row['user_id'] ) );
		}
	}
}
