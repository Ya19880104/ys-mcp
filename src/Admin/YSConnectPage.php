<?php
/**
 * 頂層選單「連線 AI 助理」：被存取政策允許的人自己管自己的連線（設計稿 §7）
 *
 * - slug ys-mcp-connect、能力 ys_mcp_connect（YSAccessPolicy 在 user_has_cap 動態給，不寫進角色）、圖示 dashicons-format-chat。
 * - 位置 58：緊跟 YS 工具箱（56）、在外觀前的分隔線（59）之前，不擠到工具箱前面（開發準則 §4.7）。
 * - 只有被允許的人才註冊選單；沒權限的人直接開網址，WordPress 回 403（「抱歉，你沒有權限存取這個頁面」），render() 也再驗一次。
 * - 分頁：我的連線（列表、建立、單一代理頁）、連線說明、我的核准單、我的使用紀錄。寫入一律走 YSConnectAjax。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Tools\YSPackRegistry;

defined( 'ABSPATH' ) || exit;

final class YSConnectPage {

	/** 頁面 slug。 */
	public const PAGE_SLUG = 'ys-mcp-connect';

	/** 選單名稱（原文；畫面用 title()）。 */
	public const TITLE = '連線 AI 助理';

	/** AJAX nonce action。 */
	public const NONCE_ACTION = 'ys_mcp_connect';

	/**
	 * 選單位置：控制台（2）之後，MCP 主控台（2.02）之前。
	 * 1.4.5 起用 2.01：1.4.3 的 2.1 會跟別的外掛（例如 YS CACHE 的快取管理）撞號，WordPress 撞號時加亂數，連線 AI 助理就被排到後面。
	 * WordPress 用自然排序排選單鍵，2.01、2.02 排在 2 之後、2.1 之前。
	 */
	public const POSITION = '2.01';

	/** 每人最多幾個代理（不含已撤銷）。 */
	public const MAX_AGENTS = 20;

	/** 分頁（原文；畫面用 tab_labels()）。 */
	public const TABS = [
		'connections' => '我的連線',
		'guide'       => '連線說明',
		'approvals'   => '我的核准單',
		'activity'    => '我的使用紀錄',
	];

	/**
	 * 建立連線第一步「你要用哪個 AI」的選項：auth＝oauth 的不產生金鑰（ChatGPT、claude.ai 只能用 OAuth 登入本站授權；
	 * Codex 主推 OAuth，要用金鑰時之後再按「產生金鑰」）；auth＝key 的建立時產生金鑰。name 是名稱欄位的預設值。
	 * hosted＝true：MCP 請求從用戶端自己的伺服器連過來（不是使用者的電腦），連線的 IP 白名單會擋到，彈窗提醒留空。
	 * label、hint、name 是原文；畫面用 clients()。
	 */
	public const CLIENTS = [
		'chatgpt'     => [
			'label'  => 'ChatGPT',
			'auth'   => 'oauth',
			'hint'   => 'chatgpt.com 網頁版。登入本站授權（OAuth），不用金鑰。',
			'name'   => 'ChatGPT',
			'hosted' => true,
		],
		'claude'      => [
			'label'  => 'Claude（claude.ai、Claude Desktop）',
			'auth'   => 'oauth',
			'hint'   => '在 Claude 加自訂連接器，登入本站授權（OAuth），不用金鑰。',
			'name'   => 'Claude',
			'hosted' => true,
		],
		'claude-code' => [
			'label' => 'Claude Code',
			'auth'  => 'key',
			'hint'  => '電腦終端機裡的 Claude Code。用金鑰，貼一行指令就好。',
			'name'  => 'Claude Code',
		],
		'codex'       => [
			'label' => 'Codex（桌面版 App、Codex CLI）',
			'auth'  => 'oauth',
			'hint'  => 'OpenAI Codex。桌面版 App 與 CLI 共用同一個 config.toml，加一次兩邊都能用；登入本站授權（OAuth），也可以改用金鑰。',
			'name'  => 'Codex',
		],
		'cursor'      => [
			'label' => 'Cursor',
			'auth'  => 'key',
			'hint'  => '在 Cursor 的 mcp.json 加上網址與金鑰。',
			'name'  => 'Cursor',
		],
		'other'       => [
			'label' => '其他 MCP 用戶端',
			'auth'  => 'key',
			'hint'  => 'VS Code 等支援 HTTP 的 MCP 用戶端，用金鑰。',
			'name'  => 'AI 助理',
		],
	];

	/** 本頁的 hook suffix。 */
	private static string $hook = '';

	/** 1.8.0：選單與頁面名稱（目前畫面的語言）。 */
	public static function title(): string {
		return __( '連線 AI 助理', 'ys-mcp' );
	}

	/**
	 * 1.8.0：分頁名稱（鍵與 TABS 相同）。
	 *
	 * @return array<string, string>
	 */
	public static function tab_labels(): array {
		return [
			'connections' => __( '我的連線', 'ys-mcp' ),
			'guide'       => __( '連線說明', 'ys-mcp' ),
			'approvals'   => __( '我的核准單', 'ys-mcp' ),
			'activity'    => __( '我的使用紀錄', 'ys-mcp' ),
		];
	}

	/**
	 * 1.8.0：CLIENTS 換成目前畫面的語言（label、hint、name；auth、hosted 照原樣）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function clients(): array {
		$text = [
			'chatgpt'     => [ 'hint' => __( 'chatgpt.com 網頁版。登入本站授權（OAuth），不用金鑰。', 'ys-mcp' ) ],
			'claude'      => [
				'label' => __( 'Claude（claude.ai、Claude Desktop）', 'ys-mcp' ),
				'hint'  => __( '在 Claude 加自訂連接器，登入本站授權（OAuth），不用金鑰。', 'ys-mcp' ),
			],
			'claude-code' => [ 'hint' => __( '電腦終端機裡的 Claude Code。用金鑰，貼一行指令就好。', 'ys-mcp' ) ],
			'codex'       => [
				'label' => __( 'Codex（桌面版 App、Codex CLI）', 'ys-mcp' ),
				'hint'  => __( 'OpenAI Codex。桌面版 App 與 CLI 共用同一個 config.toml，加一次兩邊都能用；登入本站授權（OAuth），也可以改用金鑰。', 'ys-mcp' ),
			],
			'cursor'      => [ 'hint' => __( '在 Cursor 的 mcp.json 加上網址與金鑰。', 'ys-mcp' ) ],
			'other'       => [
				'label' => __( '其他 MCP 用戶端', 'ys-mcp' ),
				'hint'  => __( 'VS Code 等支援 HTTP 的 MCP 用戶端，用金鑰。', 'ys-mcp' ),
				'name'  => __( 'AI 助理', 'ys-mcp' ),
			],
		];
		$out  = [];
		foreach ( self::CLIENTS as $key => $client ) {
			$out[ $key ] = array_merge( $client, $text[ $key ] ?? [] );
		}
		return $out;
	}

	/**
	 * 用戶端要不要金鑰：oauth／key（不認得或沒帶＝key，沿用舊行為）。
	 *
	 * @param string $client 用戶端代稱。
	 */
	public static function client_auth( string $client ): string {
		return (string) ( self::CLIENTS[ $client ]['auth'] ?? 'key' );
	}

	/**
	 * 列表「編輯」鈕帶的資料（不含 key_hash、key_prefix；授權是 ability => 模式）。
	 *
	 * @param array<string, mixed>  $row    代理。
	 * @param array<string, string> $grants 授權。
	 * @return array<string, mixed>
	 */
	private static function edit_payload( array $row, array $grants ): array {
		return [
			'id'          => (int) $row['id'],
			'name'        => (string) $row['name'],
			'description' => (string) $row['description'],
			'expires'     => YSAdminMenu::local_date( $row['expires_at'] ),
			'ip'          => (string) $row['ip_allowlist'],
			'grants'      => (object) $grants,
			'keyless'     => YSAgentRepository::is_keyless( $row ),
			'tighten'     => YSAgentRepository::owner_tighten_only( $row ),
			'status'      => (string) $row['status'],
		];
	}

	/**
	 * 這個人看得到的分頁（1.4.3）：開得了主控台核准的人（網站管理員、主控台管理級）沒有「我的核准單」，統一在 MCP 主控台核准。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return array<string, string>
	 */
	public static function tabs( int $user_id ): array {
		$tabs = self::tab_labels();
		if ( YSApprovalRoute::uses_console( $user_id ) ) {
			unset( $tabs['approvals'] );
		}
		return $tabs;
	}

	/** admin_menu：只有被政策允許的人才看得到。 */
	public static function register_menu(): void {
		if ( ! current_user_can( YSAccessPolicy::CAP ) ) {
			return;
		}
		self::$hook = (string) add_menu_page( self::title(), self::title(), YSAccessPolicy::CAP, self::PAGE_SLUG, [ self::class, 'render' ], 'dashicons-format-chat', self::POSITION );
	}

	/**
	 * 頁面網址。
	 *
	 * @param string               $tab  分頁。
	 * @param array<string, mixed> $args 其他查詢參數。
	 */
	public static function url( string $tab = '', array $args = [] ): string {
		return YSAdminMenu::url( $tab, $args, self::PAGE_SLUG );
	}

	/**
	 * 載入樣式與腳本（只在本頁；nonce 用 ys_mcp_connect）。
	 *
	 * @param string $hook hook suffix。
	 */
	public static function enqueue_assets( $hook ): void {
		if ( ( '' === self::$hook || (string) $hook !== self::$hook ) && false === strpos( (string) $hook, '_page_' . self::PAGE_SLUG ) ) {
			return;
		}
		YSAdminMenu::enqueue( self::NONCE_ACTION );
	}

	/** 主畫面。 */
	public static function render(): void {
		$me = get_current_user_id();
		if ( ! YSAccessPolicy::user_allowed( $me ) ) {
			wp_die( esc_html__( '你的帳號目前不能使用 MCP。', 'ys-mcp' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只讀分頁參數
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connections';
		$tabs = self::tabs( $me );
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'connections';
		}
		$pending = YSApprovalRepository::paginate( YSApprovalRepository::STATUS_PENDING, 1, 1, $me )['total'];

		echo YSAdminMenu::page_open( self::title(), __( '用 Claude、ChatGPT、Codex、Cursor 等 AI 連到這個網站，替你處理網站上的工作。這裡管理你自己的連線：AI 只能用你勾選的工具，不會超過網站給你的權限上限與你帳號本身的權限。', 'ys-mcp' ), self::title() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape
		echo YSAdminMenu::tabs_nav( $tab, $tabs, self::PAGE_SLUG, (int) $pending, 'approvals' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape

		$data     = self::data_for( $tab, $me );
		$template = $tab;
		if ( 'connections' === $tab && ! empty( $data['agent'] ) ) {
			$template = 'agent';
		}
		YSAdminMenu::include_template( 'connect/' . $template . '.php', $data );
		echo YSAdminMenu::page_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定字串
	}

	/**
	 * 各分頁的資料（一律只有自己的）。
	 *
	 * @param string $tab 分頁。
	 * @param int    $me  目前帳號。
	 * @return array<string, mixed>
	 */
	private static function data_for( string $tab, int $me ): array {
		$base = [
			'ctx'          => 'connect',
			'ceiling'      => YSAccessPolicy::ceiling( $me ),
			'self_approve' => YSApprovalRules::can_self_approve( $me ),
			// 1.4.0：核准規則（self、admin、none）；none 時頁面改寫「不用核准（直接執行）」。
			'approval_rule' => YSApprovalRules::rule_for_user( $me ),
			'me'           => $me,
		];
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 唯讀參數
		switch ( $tab ) {
			case 'connections':
				$agent_id = isset( $_GET['agent'] ) ? absint( $_GET['agent'] ) : 0;
				$agent    = $agent_id ? YSAgentRepository::find( $agent_id ) : null;
				if ( $agent && (int) $agent['user_id'] === $me ) {
					return $base + YSAdminMenu::agent_detail_data( $agent, 'connect' );
				}
				$agents     = self::own_agents( $me );
				$selectable = YSAccessPolicy::selectable_tools( $me );
				$lock       = ! $base['self_approve'];
				$effective  = [];
				$oauth      = [];
				$edit       = [];
				foreach ( $agents as $row ) {
					$id               = (int) $row['id'];
					$grants           = YSGrantRepository::for_agent( $id );
					$effective[ $id ] = count( YSAccessPolicy::filter_grants( $me, $grants ) );
					$oauth[ $id ]     = YSTokenRepository::count_connections( $id );
					$edit[ $id ]      = self::edit_payload( $row, $grants );
				}
				return $base + [
					'agents'       => $agents,
					'effective'    => $effective,
					'oauth'        => $oauth,
					'edit'         => $edit,
					'selectable'   => count( $selectable ),
					'summary'      => null === $base['ceiling'] ? '' : YSToolScope::summary( $base['ceiling'] ),
					'limit'        => self::MAX_AGENTS,
					'missing'      => $agent_id > 0,
					// 彈窗裡的權限元件：列出全部工具，不能勾的停用並寫原因；建立時預設什麼都沒勾，編輯時由 JS 套上那個連線的授權。
					'grant_groups' => YSAdminMenu::grant_rows( YSPackRegistry::abilities_by_category(), [], $me, $selectable, $lock, true ),
					'lock'         => $lock,
					'clients'      => self::clients(),
					'guide'        => YSAdminMenu::guide_data(),
				];

			case 'guide':
				return $base + [ 'guide' => YSAdminMenu::guide_data() ];

			case 'approvals':
				return $base + YSAdminMenu::approvals_data( $me );

			case 'activity':
				return $base + YSAdminMenu::audit_data( $me );
		}
		// phpcs:enable
		return $base;
	}

	/**
	 * 這個帳號名下的代理（新的在前）。
	 *
	 * @param int $user_id 帳號。
	 * @return array<int, array<string, mixed>>
	 */
	public static function own_agents( int $user_id ): array {
		return array_values( array_filter( YSAgentRepository::all(), static fn( array $row ): bool => (int) $row['user_id'] === $user_id ) );
	}

	/**
	 * 這個帳號名下沒撤銷的代理數（建立上限用）。
	 *
	 * @param int $user_id 帳號。
	 */
	public static function count_live( int $user_id ): int {
		return count( array_filter( self::own_agents( $user_id ), static fn( array $row ): bool => YSAgentRepository::STATUS_REVOKED !== (string) $row['status'] ) );
	}
}
