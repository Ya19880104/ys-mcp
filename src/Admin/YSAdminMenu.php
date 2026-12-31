<?php
/**
 * 後台頁：YS 工具箱 → MCP 系統設定（0.2.0-beta.2 起；原「YS MCP」）
 *
 * 分頁（?tab=）：總覽、存取政策、核准規則、全站連線、快速建立、稽核紀錄（1.4.3 起核准佇列移到 MCP 主控台的核准單）、SKILLS、模組註冊（0.3.0-beta.1，唯讀＋操作說明）、
 * 自訂欄位（1.6.0；YSFieldsPage）、OAuth 與進階設定。全部需要 manage_options。
 * 舊網址 tab=agents 視同 tab=connections（舊測試、舊訊息不壞）。快速建立關閉時那個分頁不出現。
 * 頁面只讀資料與輸出（一律 escape）；寫入一律走 YSAdminAjax（nonce＋manage_options）。
 *
 * 個人頁「連線 AI 助理」在 YSConnectPage；兩邊共用這裡的版面骨架與小工具（page_open、徽章、時間、授權表資料）。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSAssistantAccount;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Agents\YSQuickCreate;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\OAuth\YSClientRepository;
use YangSheep\MCP\OAuth\YSRedirectUriPolicy;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Server\YSMcpController;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

defined( 'ABSPATH' ) || exit;

final class YSAdminMenu {

	/** 頁面 slug。 */
	public const PAGE_SLUG = 'ys-mcp';

	/** YS 工具箱頂層 slug（hub-client 建立）。 */
	public const TOOLBOX_SLUG = 'ys-toolbox';

	/** 能力。 */
	public const CAPABILITY = 'manage_options';

	/** AJAX nonce action。 */
	public const NONCE_ACTION = 'ys_mcp_admin';

	/** 分頁（代稱 => 原文；畫面用 tab_labels()）。 */
	public const TABS = [
		'overview'    => '總覽',
		'policy'      => '存取政策',
		'rules'       => '核准規則',
		'connections' => '全站連線',
		'quick'       => '快速建立',
		'audit'       => '稽核紀錄',
		'skills'      => 'SKILLS',
		'modules'     => '模組註冊',
		'fields'      => '自訂欄位',
		'settings'    => 'OAuth 與進階設定',
		'console-access' => '主控台存取', // MCP 主控台的檢視、管理兩級（0.4.0-beta.1；YSConsolePage）。
	];

	/** 舊分頁名 => 新分頁名。 */
	private const TAB_ALIASES = [ 'agents' => 'connections' ];

	/** 設定範例裡金鑰的預留字。 */
	public const KEY_PLACEHOLDER = 'ysmcp_你的金鑰';

	/** 設定範例裡金鑰的預留字，照目前畫面的語言（1.8.0）。 */
	public static function key_placeholder(): string {
		return __( 'ysmcp_你的金鑰', 'ys-mcp' );
	}

	/**
	 * 走 OAuth 的用戶端與它們的回呼網址（只用來判斷「允許的回呼主機」有沒有擋到；主機比對不看埠）。
	 * codex：Codex（桌面版 App、CLI）登入時在使用者電腦上開本機埠接回呼，redirect_uri 是 http://127.0.0.1:<隨機埠>/callback。
	 */
	public const OAUTH_REDIRECTS = [
		'chatgpt' => 'https://chatgpt.com/connector_platform_oauth_redirect',
		'claude'  => 'https://claude.ai/api/mcp/auth_callback',
		'codex'   => 'http://127.0.0.1/callback',
	];

	/** 每頁筆數。 */
	private const PER_PAGE = 30;

	/** 本頁的 hook suffix。 */
	private static string $hook = '';

	/** 選單與頁面名稱（1.8.0：照目前畫面的語言）。 */
	public static function title(): string {
		return __( 'MCP 系統設定', 'ys-mcp' );
	}

	/**
	 * 分頁名稱（1.8.0：照目前畫面的語言；鍵與順序同 TABS）。
	 *
	 * @return array<string, string>
	 */
	public static function tab_labels(): array {
		return [
			'overview'       => __( '總覽', 'ys-mcp' ),
			'policy'         => __( '存取政策', 'ys-mcp' ),
			'rules'          => __( '核准規則', 'ys-mcp' ),
			'connections'    => __( '全站連線', 'ys-mcp' ),
			'quick'          => __( '快速建立', 'ys-mcp' ),
			'audit'          => __( '稽核紀錄', 'ys-mcp' ),
			'skills'         => 'SKILLS',
			'modules'        => __( '模組註冊', 'ys-mcp' ),
			'fields'         => __( '自訂欄位', 'ys-mcp' ),
			'settings'       => __( 'OAuth 與進階設定', 'ys-mcp' ),
			'console-access' => __( '主控台存取', 'ys-mcp' ),
		];
	}

	/**
	 * 工具箱首頁的卡片。
	 *
	 * @param array<string, array<string, string>> $plugins 卡片。
	 * @return array<string, array<string, string>>
	 */
	public static function register_toolbox_card( $plugins ) {
		$plugins                   = is_array( $plugins ) ? $plugins : [];
		$plugins[ self::PAGE_SLUG ] = [
			'name'        => 'YS MCP',
			'description' => __( '讓 AI 客戶端（Claude、ChatGPT、Codex、Cursor）透過代理金鑰或 OAuth 連線操作網站：存取政策決定誰能用、各自的權限上限，破壞性操作要核准、每次呼叫都有稽核紀錄。', 'ys-mcp' ),
			'icon'        => 'dashicons-rest-api',
			'url'         => self::url(),
		];
		return $plugins;
	}

	/** admin_menu：掛在 YS 工具箱底下；工具箱不存在時自建頂層。 */
	public static function register_menu(): void {
		global $menu;
		$toolbox = false;
		foreach ( (array) $menu as $item ) {
			if ( is_array( $item ) && self::TOOLBOX_SLUG === ( $item[2] ?? '' ) ) {
				$toolbox = true;
				break;
			}
		}
		if ( $toolbox ) {
			self::$hook = (string) add_submenu_page( self::TOOLBOX_SLUG, self::title(), self::title(), self::CAPABILITY, self::PAGE_SLUG, [ self::class, 'render' ] );
			return;
		}
		self::$hook = (string) add_menu_page( self::title(), self::title(), self::CAPABILITY, self::PAGE_SLUG, [ self::class, 'render' ], 'dashicons-rest-api', 57 );
	}

	/**
	 * 頁面網址。
	 *
	 * @param string               $tab  分頁。
	 * @param array<string, mixed> $args 其他查詢參數。
	 * @param string               $page 頁面 slug（個人頁用 YSConnectPage::PAGE_SLUG）。
	 */
	public static function url( string $tab = '', array $args = [], string $page = self::PAGE_SLUG ): string {
		$query = [ 'page' => $page ];
		if ( '' !== $tab ) {
			$query['tab'] = $tab;
		}
		return add_query_arg( array_merge( $query, $args ), admin_url( 'admin.php' ) );
	}

	/** 是不是本外掛的頁面。 */
	private static function is_own_screen( string $hook ): bool {
		return ( '' !== self::$hook && $hook === self::$hook ) || false !== strpos( $hook, '_page_' . self::PAGE_SLUG ) && false === strpos( $hook, '_page_' . self::PAGE_SLUG . '-' );
	}

	/**
	 * 載入樣式與腳本（只在本頁）。
	 *
	 * @param string $hook hook suffix。
	 */
	public static function enqueue_assets( $hook ): void {
		if ( ! self::is_own_screen( (string) $hook ) ) {
			return;
		}
		self::enqueue( self::NONCE_ACTION );
	}

	/**
	 * 兩個頁面共用的樣式與腳本（nonce 依頁面不同）。
	 *
	 * @param string $nonce_action nonce action。
	 */
	public static function enqueue( string $nonce_action ): void {
		wp_enqueue_style( 'ys-mcp-admin', YS_MCP_PLUGIN_URL . 'assets/css/ys-mcp-admin.css', [ 'ys-admin-ui' ], YS_MCP_VERSION );
		wp_enqueue_script( 'ys-mcp-admin', YS_MCP_PLUGIN_URL . 'assets/js/ys-mcp-admin.js', [], YS_MCP_VERSION, true );
		wp_localize_script(
			'ys-mcp-admin',
			'ysMcpAdmin',
			[
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( $nonce_action ),
				'endpoint' => YSMcpController::endpoint_url(),
				'serverId' => self::server_id(),
				'strings'  => (object) \YangSheep\MCP\I18n\YSI18n::script_strings(),
				'i18n'     => [
					'saving'   => __( '處理中…', 'ys-mcp' ),
					'saved'    => __( '已儲存。', 'ys-mcp' ),
					'failed'   => __( '操作失敗，請重新整理後再試。', 'ys-mcp' ),
					'copy'     => __( '複製', 'ys-mcp' ),
					'confirm'  => __( '確定要這樣做嗎？', 'ys-mcp' ),
					'loading'  => __( '讀取中…', 'ys-mcp' ),
					'expand'   => __( '展開', 'ys-mcp' ),
					'collapse' => __( '收合', 'ys-mcp' ),
					'more'     => __( '更多資料', 'ys-mcp' ),
					'unsaved'  => __( '還沒儲存', 'ys-mcp' ),
					'leave'    => __( '有修改還沒儲存，換過去就不見了。確定要換？', 'ys-mcp' ),
					'noResult' => __( '沒有符合的使用者。', 'ys-mcp' ),
					'remove'   => __( '移除', 'ys-mcp' ),
				],
			]
		);
	}

	/**
	 * body class：中央樣式的白底。
	 *
	 * @param string $classes body class。
	 * @return string
	 */
	public static function add_body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, self::PAGE_SLUG ) ) {
			$classes .= ' ys-admin-screen ys-mcp-screen';
		}
		return $classes;
	}

	/** 給 claude mcp add 用的伺服器名稱（站名的小寫英數）。 */
	public static function server_id(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$id   = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $host ) ), '-' );
		return '' !== $id ? $id : 'wordpress';
	}

	/**
	 * 目前看得到的分頁（快速建立關閉時拿掉）。
	 *
	 * @return array<string, string>
	 */
	public static function tabs(): array {
		$tabs = self::tab_labels();
		if ( ! YSQuickCreate::enabled() ) {
			unset( $tabs['quick'] );
		}
		return $tabs;
	}

	/** 主畫面。 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-mcp' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只讀分頁參數
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tab  = self::TAB_ALIASES[ $tab ] ?? $tab;
		$tabs = self::tabs();
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}

		echo self::page_open( self::title(), __( '管理誰可以用 MCP、各自的權限上限與核准規則，以及全站的連線與稽核紀錄。核准單統一在「MCP 主控台 → 核准單」核准；個人的連線由各人在「連線 AI 助理」自己管理。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page_open 已 escape
		echo self::tabs_nav( $tab, $tabs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tabs_nav 已 escape

		if ( ! function_exists( 'wp_register_ability' ) ) {
			echo '<div class="ys-admin-note ys-admin-note--error"><p>' . esc_html__( '這個網站的 WordPress 沒有 Abilities API（需要 6.9 以上），YS MCP 的工具無法註冊。請先升級 WordPress。', 'ys-mcp' ) . '</p></div>';
		}

		$data     = self::data_for( $tab );
		$template = $tab;
		if ( 'connections' === $tab && ! empty( $data['agent'] ) ) {
			$template = 'agent';
		}
		self::include_template( 'admin/' . $template . '.php', $data );
		echo self::page_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定字串
	}

	/**
	 * 載入模板（只給它 $ys_mcp）。
	 *
	 * @param string               $relative templates/ 底下的路徑。
	 * @param array<string, mixed> $data     資料。
	 */
	public static function include_template( string $relative, array $data ): void {
		$file = YS_MCP_PLUGIN_DIR . 'templates/' . $relative;
		if ( is_readable( $file ) ) {
			( static function ( string $ys_mcp_file, array $ys_mcp ) {
				include $ys_mcp_file;
			} )( $file, $data );
		}
	}

	/**
	 * 頁面骨架（同 YS 後台中央樣式的其他頁）。
	 *
	 * @param string $title      標題。
	 * @param string $desc       說明。
	 * @param string $breadcrumb 頁首小字（空＝YS 工具箱）。
	 */
	public static function page_open( string $title, string $desc, string $breadcrumb = '' ): string {
		$breadcrumb = '' === $breadcrumb ? __( 'YS 工具箱', 'ys-mcp' ) : $breadcrumb;
		return '<div class="wrap ysca-native-wrap ys-admin-page ys-mcp-page">'
			. '<div class="ysca-page-head ysca-page-head--native"><div>'
			. '<p class="ysca-page-head__breadcrumb ysca-page-head__breadcrumb--native">' . esc_html( $breadcrumb ) . '</p>'
			. '<h1 class="ysca-page-head__title ysca-page-head__title--native">' . esc_html( $title ) . '</h1>'
			. '<p class="ys-admin-page-desc">' . esc_html( $desc ) . '</p>'
			. '</div></div><hr class="wp-header-end"><div class="ysca-page-root ysca-page-root--flush">';
	}

	/** page_open() 的收尾。 */
	public static function page_close(): string {
		return '</div></div>';
	}

	/**
	 * 分頁列。
	 *
	 * @param string                $active 目前分頁。
	 * @param array<string, string> $tabs   分頁。
	 * @param string                $page   頁面 slug。
	 * @param int                   $pending 核准分頁的徽章數字（-1＝全站待核准數）。
	 * @param string                $approvals_tab 掛徽章的分頁。
	 */
	public static function tabs_nav( string $active, array $tabs, string $page = self::PAGE_SLUG, int $pending = -1, string $approvals_tab = 'approvals' ): string {
		$pending = $pending < 0 ? YSApprovalRepository::count_pending() : $pending;
		$out     = '<nav class="ysca-tabs ysca-tabs--navigation ys-mcp-tabs" aria-label="' . esc_attr( self::PAGE_SLUG === $page ? __( 'MCP 系統設定分頁', 'ys-mcp' ) : __( '連線 AI 助理分頁', 'ys-mcp' ) ) . '">';
		foreach ( $tabs as $key => $label ) {
			$on    = $active === $key;
			$badge = $approvals_tab === $key && $pending > 0 ? ' <span class="ysca-badge ysca-badge--warning">' . esc_html( (string) $pending ) . '</span>' : '';
			$out  .= '<a href="' . esc_url( self::url( $key, [], $page ) ) . '" class="ysca-tab' . ( $on ? ' is-active' : '' ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . $badge . '</a>';
		}
		return $out . '</nav>';
	}

	/**
	 * 各分頁的資料。
	 *
	 * @param string $tab 分頁。
	 * @return array<string, mixed>
	 */
	private static function data_for( string $tab ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 以下都是唯讀的篩選與分頁參數
		switch ( $tab ) {
			case 'overview':
				$policy = YSAccessPolicy::policy();
				return [
					'endpoint'      => YSMcpController::endpoint_url(),
					'server_id'     => self::server_id(),
					'active_agents' => YSAgentRepository::count_active(),
					'pending'       => YSApprovalRepository::count_pending(),
					'calls_24h'     => YSAuditRepository::count_since( 24 ),
					'abilities_api' => function_exists( 'wp_register_ability' ),
					'packs'         => YSPackRegistry::packs(),
					'dcr_enabled'   => (bool) (int) YSSettings::get( 'oauth_dcr_enabled' ),
					'policy_roles'  => count( $policy['roles'] ),
					'policy_users'  => count( $policy['users'] ),
				];

			case 'policy':
				$edit = isset( $_GET['edit'] ) ? sanitize_text_field( wp_unslash( $_GET['edit'] ) ) : '';
				return self::policy_data( $edit );

			case 'rules':
				return [
					'roles'  => self::role_names(),
					'rules'  => YSApprovalRules::rules(),
					'policy' => YSAccessPolicy::policy(),
				];

			case 'connections':
				$agent_id = isset( $_GET['agent'] ) ? absint( $_GET['agent'] ) : 0;
				$agent    = $agent_id ? YSAgentRepository::find( $agent_id ) : null;
				if ( $agent ) {
					return self::agent_detail_data( $agent, 'admin' );
				}
				$all = YSAgentRepository::all();
				// 1.2.2：全站的代理加篩選（搜尋、狀態、綁定帳號）與分頁；工具數、OAuth 數只替這一頁的列算（一次查完）。
				$list  = self::agent_list( $all, $_GET );
				$ids   = array_map( static fn( array $row ): int => (int) $row['id'], $list['agents'] );
				$raw   = YSGrantRepository::for_agents( $ids );
				$oauth = YSTokenRepository::count_connections_many( array_map( static fn( array $row ): int => (int) $row['id'], $all ) );
				$counts    = [];
				$effective = [];
				$allowed   = [];
				foreach ( $list['agents'] as $row ) {
					$id                 = (int) $row['id'];
					$counts[ $id ]      = count( $raw[ $id ] ?? [] );
					$effective[ $id ]   = count( YSAccessPolicy::filter_grants( (int) $row['user_id'], $raw[ $id ] ?? [] ) );
					$allowed[ $id ]     = YSAccessPolicy::user_allowed( (int) $row['user_id'] );
				}
				// 全站的 OAuth 連線（不分頁；只查有連線的代理）。
				$conns = [];
				foreach ( $all as $row ) {
					$id = (int) $row['id'];
					if ( (int) ( $oauth[ $id ] ?? 0 ) > 0 ) {
						foreach ( YSTokenRepository::connections_for_agent( $id ) as $conn ) {
							$conn['agent_id']   = $id;
							$conn['agent_name'] = (string) $row['name'];
							$conns[]            = $conn;
						}
					}
				}
				return [
					'agents'        => $list['agents'],
					'all_agents'    => $all,
					'filters'       => $list['filters'],
					'status_counts' => $list['status_counts'],
					'total'         => $list['total'],
					'page'          => $list['page'],
					'per_page'      => self::PER_PAGE,
					'owners'        => $list['owners'],
					'grant_count'   => $counts,
					'effective'     => $effective,
					'oauth_count'   => $oauth,
					'allowed'       => $allowed,
					'connections'   => $conns,
					'oauth_clients' => YSClientRepository::find_many( array_column( $conns, 'client_id' ) ),
					'assistants'    => YSAssistantAccount::all(),
					'users'         => self::user_choices(),
					'quick_enabled' => YSQuickCreate::enabled(),
					'guide'         => self::guide_data(),
				];

			case 'quick':
				return [
					'presets'   => YSToolScope::presets(),
					'abilities' => YSPackRegistry::abilities_by_category(),
					'users'     => self::user_choices(),
					'me'        => get_current_user_id(),
					'can_users' => current_user_can( 'create_users' ),
					'guide'     => self::guide_data(),
				];

			case 'audit':
				return self::audit_data( 0 );

			case 'skills':
				// SKILLS（0.3.0-beta.1）：唯讀列出三層來源、被蓋掉的版本與檔案錯誤。
				try {
					return YSSkillRepository::admin_data();
				} catch ( \Throwable $e ) {
					error_log( 'YS MCP：SKILLS 分頁讀取失敗 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					return [ 'failed' => true ];
				}

			case 'modules':
				// 模組註冊（0.3.0-beta.1）：唯讀列出 ys_mcp_register 收到的模組、宣告、拒收原因，附操作說明。
				try {
					return \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::admin_data();
				} catch ( \Throwable $e ) {
					error_log( 'YS MCP：模組註冊分頁讀取失敗 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					return [ 'failed' => true ];
				}

			case 'fields':
				// 自訂欄位（1.6.0）：最近的內容實際有哪些欄位，管理員勾選開放給 AI。
				try {
					return YSFieldsPage::data( wp_unslash( $_GET ) );
				} catch ( \Throwable $e ) {
					error_log( 'YS MCP：自訂欄位分頁讀取失敗 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					return [ 'failed' => true ];
				}

			case 'settings':
				return [
					'settings' => YSSettings::all(),
				];

			case 'console-access':
				return YSConsolePage::access_settings_data();
		}
		// phpcs:enable
		return [];
	}

	/** 全站的代理：狀態篩選（1.2.2；空字串＝全部，名稱用 agent_status_filters()）。 */
	private const AGENT_STATUS_FILTERS = [ '', 'active', 'expired', 'disabled', 'revoked' ];

	/**
	 * 狀態篩選的名稱（1.8.0：照目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function agent_status_filters(): array {
		return [
			''         => __( '全部', 'ys-mcp' ),
			'active'   => __( '啟用中', 'ys-mcp' ),
			'expired'  => __( '已到期', 'ys-mcp' ),
			'disabled' => YSAdminUi::pick( __( '停用|狀態', 'ys-mcp' ) ),
			'revoked'  => __( '已撤銷', 'ys-mcp' ),
		];
	}

	/** 批次操作一次最多幾個代理（1.2.2）。 */
	public const BULK_MAX = 200;

	/**
	 * 全站的代理列表（1.2.2）：搜尋（名稱、說明、帳號）、狀態、綁定帳號篩選，新到舊，每頁 PER_PAGE 筆。
	 * 狀態跟 MCP 主控台同一套（YSConsolePage::state：啟用中但過了到期日＝已到期）。
	 *
	 * @param array<int, array<string, mixed>> $all   全部代理（新到舊）。
	 * @param array<string, mixed>             $query 網址參數（$_GET）。
	 * @return array{agents: array<int, array<string, mixed>>, filters: array<string, mixed>, status_counts: array<string, int>, total: int, page: int, owners: array<int, string>}
	 */
	public static function agent_list( array $all, array $query ): array {
		$str     = static fn( string $k ): string => isset( $query[ $k ] ) && is_string( $query[ $k ] ) ? sanitize_text_field( wp_unslash( $query[ $k ] ) ) : '';
		$filters = [
			'status'  => sanitize_key( $str( 'status' ) ),
			'user_id' => isset( $query['user_id'] ) && is_scalar( $query['user_id'] ) ? absint( $query['user_id'] ) : 0,
			'q'       => mb_substr( $str( 'q' ), 0, 100 ),
		];
		if ( ! in_array( $filters['status'], self::AGENT_STATUS_FILTERS, true ) ) {
			$filters['status'] = '';
		}
		$uids = array_values( array_unique( array_filter( array_map( static fn( array $row ): int => (int) $row['user_id'], $all ) ) ) );
		if ( [] !== $uids && function_exists( 'cache_users' ) ) {
			cache_users( $uids );
		}
		$counts = array_fill_keys( self::AGENT_STATUS_FILTERS, 0 );
		$owners = [];
		$rows   = [];
		foreach ( $all as $row ) {
			[ $state ] = YSConsolePage::state( $row );
			$uid       = (int) $row['user_id'];
			$user      = $uid > 0 ? get_userdata( $uid ) : false;
			if ( $uid > 0 && ! isset( $owners[ $uid ] ) ) {
				$owners[ $uid ] = $user ? (string) $user->user_login : sprintf( /* translators: %s: 帳號編號 */ __( '#%s（帳號已刪除）', 'ys-mcp' ), $uid );
			}
			// 狀態按鈕上的數字：照搜尋與帳號篩選算，不照狀態篩選。
			if ( $filters['user_id'] > 0 && $filters['user_id'] !== $uid ) {
				continue;
			}
			if ( '' !== $filters['q'] ) {
				$hay = implode( "\n", [ (string) $row['name'], (string) $row['description'], $user ? $user->user_login . "\n" . $user->display_name : '' ] );
				if ( false === mb_stripos( $hay, $filters['q'] ) ) {
					continue;
				}
			}
			++$counts[''];
			if ( isset( $counts[ $state ] ) ) {
				++$counts[ $state ];
			}
			if ( '' === $filters['status'] || $filters['status'] === $state ) {
				$row['ys_state'] = $state;
				$rows[]          = $row;
			}
		}
		asort( $owners, SORT_STRING );
		$total = count( $rows );
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page  = isset( $query['paged'] ) && is_scalar( $query['paged'] ) ? min( $pages, max( 1, absint( $query['paged'] ) ) ) : 1;
		return [
			'agents'        => array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ),
			'filters'       => $filters,
			'status_counts' => $counts,
			'total'         => $total,
			'page'          => $page,
			'owners'        => $owners,
		];
	}

	/**
	 * 存取政策分頁的資料。
	 *
	 * @param string $edit 正在編輯的對象（role:<角色>、user:<ID>，空＝列表）。
	 * @return array<string, mixed>
	 */
	private static function policy_data( string $edit ): array {
		$policy = YSAccessPolicy::policy();
		$users  = [];
		foreach ( array_keys( $policy['users'] ) as $uid ) {
			$users[ (int) $uid ] = self::user_label( (int) $uid );
		}
		$counts = count_users();
		$data   = [
			'policy'      => $policy,
			'roles'       => self::role_names(),
			'role_counts' => (array) ( $counts['avail_roles'] ?? [] ),
			'users'       => $users,
			'rules'       => YSApprovalRules::rules(),
			'edit'        => null,
		];
		if ( preg_match( '/^(role|user):([a-z0-9_-]{1,64})$/', $edit, $m ) ) {
			$type  = $m[1];
			$key   = $m[2];
			$entry = 'role' === $type ? ( $policy['roles'][ $key ] ?? null ) : ( $policy['users'][ (int) $key ] ?? null );
			if ( null !== $entry ) {
				$data['edit'] = [
					'type'      => $type,
					'key'       => $key,
					'label'     => 'role' === $type ? ( $data['roles'][ $key ] ?? $key ) : self::user_label( (int) $key ),
					'scope'     => $entry,
					'presets'   => YSToolScope::presets(),
					'abilities' => YSPackRegistry::abilities_by_category(),
				];
			}
		}
		return $data;
	}

	/**
	 * 單一代理頁的資料（系統設定與個人頁共用）。
	 *
	 * @param array<string, mixed> $agent 代理。
	 * @param string               $ctx   admin／connect。
	 * @return array<string, mixed>
	 */
	public static function agent_detail_data( array $agent, string $ctx ): array {
		$id          = (int) $agent['id'];
		$user_id     = (int) $agent['user_id'];
		$connections = YSTokenRepository::connections_for_agent( $id );
		$grants      = YSGrantRepository::for_agent( $id );
		$groups      = YSPackRegistry::abilities_by_category();
		$selectable  = null;
		$lock        = false;
		if ( 'connect' === $ctx ) {
			$selectable = YSAccessPolicy::selectable_tools( $user_id );
			$lock       = ! YSApprovalRules::can_self_approve( $user_id );
		}
		return [
			'ctx'           => $ctx,
			'agent'         => $agent,
			'connections'   => $connections,
			'oauth_clients' => YSClientRepository::find_many( array_column( $connections, 'client_id' ) ),
			'grants'        => $grants,
			'grant_groups'  => self::grant_rows( $groups, $grants, $user_id, $selectable, $lock, 'connect' === $ctx ),
			'guide'         => self::guide_data(),
			'allowed'       => YSAccessPolicy::user_allowed( $user_id ),
			'ceiling'       => YSAccessPolicy::ceiling( $user_id ),
			'effective'     => count( YSAccessPolicy::filter_grants( $user_id, $grants ) ),
			'lock'          => $lock,
			// 1.4.0：綁定帳號的核准規則（self、admin、none）；none 時授權頁寫「依核准規則：不用核准（直接執行）」。
			'approval_rule' => YSApprovalRules::rule_for_user( $user_id ),
			'route_groups'  => 'admin' === $ctx ? \YangSheep\MCP\Tools\Core\YSRestRoutes::admin_groups( YSGrantRepository::routes_for_agent( $id ) ) : [],
			'users'         => 'admin' === $ctx ? self::user_choices() : [],
			'endpoint'      => YSMcpController::endpoint_url(),
			'server_id'     => self::server_id(),
		];
	}

	/**
	 * 授權表（共用權限元件）的資料：每個工具一列，標出超出上限、帳號沒有權限、鎖在要核准。
	 *
	 * 每列另外帶：default（剛勾起來時的模式：鎖住的＝要核准，其他照 YSAbilityPolicy::default_mode_for）、
	 * presets（屬於哪些預設組合，「全部」不列）、bulk（「全選」「全部」「預設組合」會不會勾它：可以勾、在上限內、帳號也有權限）、
	 * reason（不能勾的原因，個人頁顯示）。
	 *
	 * @param array<string, \WP_Ability[]>     $groups     類別 => 工具。
	 * @param array<string, string>            $grants     目前授權。
	 * @param int                              $user_id    綁定帳號。
	 * @param array<string, \WP_Ability>|null  $selectable 可以勾的工具（個人頁）；null＝全部可以勾（系統設定）。
	 * @param bool                             $lock       破壞性工具鎖在要核准（只有管理員能核准的人）。
	 * @param bool                             $list_all   個人頁也列出不能勾的工具（停用、寫原因）；false＝只列可以勾的與原本就有授權的。
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public static function grant_rows( array $groups, array $grants, int $user_id, ?array $selectable, bool $lock, bool $list_all = false ): array {
		$ceiling = YSAccessPolicy::ceiling( $user_id );
		$presets = array_keys( self::picker_presets() );
		$out     = [];
		foreach ( $groups as $cat => $list ) {
			foreach ( $list as $ability ) {
				$name    = $ability->get_name();
				$granted = array_key_exists( $name, $grants );
				if ( null !== $selectable && ! isset( $selectable[ $name ] ) && ! $granted && ! $list_all ) {
					continue;
				}
				$risk    = YSAbilityPolicy::risk( $ability );
				$always  = YSAbilityPolicy::is_always_approval( $ability );
				$locked  = $always || ( $lock && YSAbilityPolicy::RISK_DESTRUCTIVE === $risk && ! YSAbilityPolicy::is_dynamic( $ability ) );
				$default = $locked ? YSAbilityPolicy::MODE_APPROVAL : YSAbilityPolicy::default_mode_for( $ability );
				$mode    = $granted
					? YSAbilityPolicy::effective_mode( $risk, (string) $grants[ $name ], $always )
					: $default;
				if ( $locked ) {
					$mode = YSAbilityPolicy::MODE_APPROVAL;
				}
				$beyond     = null === $ceiling || ! YSToolScope::covers( $ceiling, $name );
				$no_cap     = $user_id > 0 && ! YSAccessPolicy::user_can_use( $user_id, $ability );
				$can_pick   = null === $selectable || isset( $selectable[ $name ] );
				$covered    = array_values( array_filter( $presets, static fn( string $slug ): bool => YSToolScope::preset_matches( $slug, $ability ) ) );
				$reason     = '';
				if ( ! $can_pick ) {
					if ( $beyond ) {
						$reason = __( '超出你的權限上限', 'ys-mcp' );
					} else {
						$cap    = YSAbilityPolicy::general_capability( $ability );
						$reason = '' !== $cap ? sprintf( /* translators: %s: WordPress 能力代碼 */ __( '你的帳號沒有「%s」權限', 'ys-mcp' ), $cap ) : __( '你的帳號沒有這個工具要的權限', 'ys-mcp' );
					}
				}
				$out[ (string) $cat ][] = [
					'ability'    => $ability,
					'name'       => $name,
					'risk'       => $risk,
					'always'     => $always,
					'locked'     => $locked,
					'granted'    => $granted,
					'mode'       => $mode,
					'default'    => $default,
					'presets'    => $covered,
					'beyond'     => $beyond,
					'no_cap'     => $no_cap,
					'selectable' => $can_pick,
					'bulk'       => $can_pick && ! $beyond && ! $no_cap,
					'reason'     => $reason,
				];
			}
		}
		return $out;
	}

	/**
	 * 核准單列表的資料（主控台＝全站；user_id > 0＝只列這個帳號的單，給「我的核准單」）。
	 *
	 * @param int $user_id 帳號。
	 * @return array<string, mixed>
	 */
	public static function approvals_data( int $user_id ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 唯讀的篩選與分頁參數
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : YSApprovalRepository::STATUS_PENDING;
		$valid  = [ '', YSApprovalRepository::STATUS_PENDING, YSApprovalRepository::STATUS_APPROVED, YSApprovalRepository::STATUS_REJECTED, YSApprovalRepository::STATUS_CONSUMED, YSApprovalRepository::STATUS_EXPIRED ];
		if ( 'all' === $status || ! in_array( $status, $valid, true ) ) {
			$status = '';
		}
		YSApprovalRepository::expire_stale();
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		return [
			'status'   => $status,
			'page'     => $page,
			'per_page' => self::PER_PAGE,
			'result'   => YSApprovalRepository::paginate( $status, $page, self::PER_PAGE, $user_id ),
			'agents'   => self::agent_names(),
			'user_id'  => $user_id,
		];
	}

	/**
	 * 稽核紀錄的資料（user_id > 0＝只列這個帳號的紀錄）。
	 *
	 * @param int $user_id 帳號。
	 * @return array<string, mixed>
	 */
	public static function audit_data( int $user_id ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 唯讀的篩選與分頁參數
		$filters = [
			'agent_id' => isset( $_GET['agent_id'] ) ? absint( $_GET['agent_id'] ) : 0,
			'result'   => isset( $_GET['result'] ) ? sanitize_key( wp_unslash( $_GET['result'] ) ) : '',
			'ability'  => isset( $_GET['ability'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_GET['ability'] ) ), 0, 100 ) : '',
			'from'     => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '',
			'to'       => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '',
		];
		$page    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		foreach ( [ 'from', 'to' ] as $k ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $filters[ $k ] ) ) {
				$filters[ $k ] = '';
			}
		}
		if ( ! isset( YSAuditRepository::RESULTS[ $filters['result'] ] ) ) {
			$filters['result'] = '';
		}
		$agents = self::agent_names();
		if ( $user_id > 0 ) {
			$own = [];
			foreach ( YSAgentRepository::all() as $row ) {
				if ( (int) $row['user_id'] === $user_id ) {
					$own[ (int) $row['id'] ] = (string) $row['name'];
				}
			}
			$agents = $own;
			if ( $filters['agent_id'] && ! isset( $own[ $filters['agent_id'] ] ) ) {
				$filters['agent_id'] = 0;
			}
		}
		return [
			'filters'  => $filters,
			'page'     => $page,
			'per_page' => self::PER_PAGE,
			'result'   => YSAuditRepository::paginate( $filters + ( $user_id > 0 ? [ 'user_id' => $user_id ] : [] ), $page, self::PER_PAGE ),
			'agents'   => $agents,
			'user_id'  => $user_id,
		];
	}

	/**
	 * 角色 => 顯示名稱（翻譯後）。
	 *
	 * @return array<string, string>
	 */
	public static function role_names(): array {
		$out = [];
		foreach ( wp_roles()->get_names() as $role => $name ) {
			$out[ (string) $role ] = translate_user_role( (string) $name );
		}
		return $out;
	}

	/**
	 * 使用者顯示文字「顯示名稱（登入名）」。
	 *
	 * @param int $user_id 使用者 ID。
	 */
	public static function user_label( int $user_id ): string {
		$user = get_userdata( $user_id );
		/* translators: %s: 帳號編號 */
		return $user ? self::account_name( (string) $user->display_name, (string) $user->user_login ) : sprintf( __( '（帳號 #%s 已刪除）', 'ys-mcp' ), $user_id );
	}

	/**
	 * 「顯示名稱（登入名）」。
	 *
	 * @param string $display 顯示名稱。
	 * @param string $login   登入名。
	 */
	public static function account_name( string $display, string $login ): string {
		/* translators: 1: 顯示名稱 2: 登入名 */
		return sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), $display, $login );
	}

	/**
	 * 可綁定的使用者（最多 300 位；能編輯文章以上的角色）。
	 *
	 * @return array<int, string>
	 */
	public static function user_choices(): array {
		$users = get_users(
			[
				'capability__in' => [ 'edit_posts' ],
				'number'         => 300,
				'orderby'        => 'login',
				'fields'         => [ 'ID', 'user_login', 'display_name' ],
			]
		);
		$out = [];
		foreach ( $users as $user ) {
			$out[ (int) $user->ID ] = self::account_name( (string) $user->display_name, (string) $user->user_login );
		}
		return $out;
	}

	/**
	 * 代理 ID => 名稱。
	 *
	 * @return array<int, string>
	 */
	public static function agent_names(): array {
		$out = [];
		foreach ( YSAgentRepository::all() as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['name'];
		}
		return $out;
	}

	/* ───────────── 模板用的小工具 ───────────── */

	/**
	 * UTC 時間轉網站時區顯示。
	 *
	 * @param string|null $utc UTC（Y-m-d H:i:s）。
	 */
	public static function local_time( ?string $utc ): string {
		if ( null === $utc || '' === $utc || '0000-00-00 00:00:00' === $utc ) {
			return '—';
		}
		$ts = strtotime( $utc . ' UTC' );
		return false === $ts ? '—' : wp_date( 'Y-m-d H:i', $ts );
	}

	/**
	 * UTC 到期時間轉網站時區日期（表單用）。
	 *
	 * @param string|null $utc UTC。
	 */
	public static function local_date( ?string $utc ): string {
		if ( null === $utc || '' === $utc ) {
			return '';
		}
		$ts = strtotime( $utc . ' UTC' );
		return false === $ts ? '' : wp_date( 'Y-m-d', $ts );
	}

	/**
	 * 代理狀態徽章。
	 *
	 * @param array<string, mixed> $agent 代理。
	 */
	public static function agent_status_badge( array $agent ): string {
		$status  = (string) $agent['status'];
		$expired = ! empty( $agent['expires_at'] ) && strtotime( $agent['expires_at'] . ' UTC' ) <= time();
		if ( YSAgentRepository::STATUS_ACTIVE === $status && $expired ) {
			return '<span class="ysca-badge ysca-badge--warning">' . esc_html__( '已到期', 'ys-mcp' ) . '</span>';
		}
		$map = [
			YSAgentRepository::STATUS_ACTIVE   => [ 'ysca-badge--success', YSAdminUi::pick( __( '啟用|狀態', 'ys-mcp' ) ) ],
			YSAgentRepository::STATUS_DISABLED => [ 'ysca-badge--neutral', YSAdminUi::pick( __( '停用|狀態', 'ys-mcp' ) ) ],
			YSAgentRepository::STATUS_REVOKED  => [ 'ysca-badge--danger', __( '已撤銷', 'ys-mcp' ) ],
		];
		[ $class, $label ] = $map[ $status ] ?? [ 'ysca-badge--neutral', $status ];
		return '<span class="ysca-badge ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * 存取政策徽章（已允許／不在政策）。
	 *
	 * @param bool $allowed 帳號是否被允許。
	 */
	public static function policy_badge( bool $allowed ): string {
		return $allowed
			? '<span class="ysca-badge ysca-badge--success">' . esc_html__( '已允許', 'ys-mcp' ) . '</span>'
			: '<span class="ysca-badge ysca-badge--danger">' . esc_html__( '不在政策', 'ys-mcp' ) . '</span>';
	}

	/**
	 * 風險徽章。
	 *
	 * @param string $risk 風險。
	 */
	public static function risk_badge( string $risk ): string {
		$map = [
			YSAbilityPolicy::RISK_READ        => 'ysca-badge--info',
			YSAbilityPolicy::RISK_WRITE       => 'ysca-badge--warning',
			YSAbilityPolicy::RISK_DESTRUCTIVE => 'ysca-badge--danger',
		];
		return '<span class="ysca-badge ' . esc_attr( $map[ $risk ] ?? 'ysca-badge--neutral' ) . '">' . esc_html( YSAbilityPolicy::risk_label( $risk ) ) . '</span>';
	}

	/** 1.2.0：授權頁工具說明的摘要行數與字數上限（超過就收起來、可展開看全文）。 */
	public const EXCERPT_LINES = 3;
	public const EXCERPT_CHARS = 200;

	/**
	 * 1.2.0：工具說明的摘要（授權頁、權限上限勾選用）：前三個非空行、最多 200 字；有截掉時 cut=true。
	 * 第三方的說明可能很長（例：Elementor 的 build-composition 約 2.8 萬字）。給 AI 的 tools/list 說明不截。
	 *
	 * @param string $text 說明全文。
	 * @return array{text: string, cut: bool}
	 */
	public static function description_excerpt( string $text ): array {
		$text  = trim( str_replace( [ "\r\n", "\r" ], "\n", $text ) );
		$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $text ) ), static fn( string $l ): bool => '' !== $l ) );
		$head  = implode( "\n", array_slice( $lines, 0, self::EXCERPT_LINES ) );
		$cut   = count( $lines ) > self::EXCERPT_LINES;
		if ( mb_strlen( $head ) > self::EXCERPT_CHARS ) {
			$head = rtrim( mb_substr( $head, 0, self::EXCERPT_CHARS ) );
			$cut  = true;
		}
		return [
			'text' => $cut ? $head . '…' : $text,
			'cut'  => $cut,
		];
	}

	/**
	 * 核准單狀態徽章。
	 *
	 * @param string $status 狀態。
	 */
	public static function approval_badge( string $status ): string {
		$map = [
			YSApprovalRepository::STATUS_PENDING  => [ 'ysca-badge--warning', __( '待核准', 'ys-mcp' ) ],
			YSApprovalRepository::STATUS_APPROVED => [ 'ysca-badge--info', __( '已核准、待使用', 'ys-mcp' ) ],
			YSApprovalRepository::STATUS_REJECTED => [ 'ysca-badge--danger', __( '已拒絕', 'ys-mcp' ) ],
			YSApprovalRepository::STATUS_CONSUMED => [ 'ysca-badge--success', __( '已使用', 'ys-mcp' ) ],
			YSApprovalRepository::STATUS_EXPIRED  => [ 'ysca-badge--neutral', __( '已過期', 'ys-mcp' ) ],
		];
		[ $class, $label ] = $map[ $status ] ?? [ 'ysca-badge--neutral', $status ];
		return '<span class="ysca-badge ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * 核准單展開後的內容：人看的預覽＋完整參數（全部在伺服器端跳脫，前端直接放進畫面）。
	 * 完整參數用 YSApprovalPreview::esc_literal() 逐字顯示（內容裡的 &#92; 這類實體不會被瀏覽器解碼）。
	 *
	 * @param array<string, mixed> $row YSApprovalRepository::find() 的整列。
	 */
	public static function approval_detail_html( array $row ): string {
		$preview  = (string) ( $row['input_preview'] ?? '' );
		$complete = YSApprovalRepository::preview_complete( $preview );
		$masked   = YSApprovalRepository::preview_masked( $preview );
		$preview  = YSApprovalRepository::strip_markers( $preview );
		$out      = YSApprovalPreview::render_html( YSApprovalPreview::decode( isset( $row['human_preview'] ) ? (string) $row['human_preview'] : null ) );
		// 1.2.2：提醒一律一般文字（列表那列與頁首已有紅色標示），不用帶色的說明框。
		$out .= '<p class="ys-mcp-detail__label">' . esc_html( sprintf( /* translators: %s: 大小 */ __( '完整參數（%s）', 'ys-mcp' ), size_format( strlen( $preview ), strlen( $preview ) >= KB_IN_BYTES ? 1 : 0 ) ) ) . '</p>';
		if ( ! $complete ) {
			$out .= '<p class="ys-mcp-detail__note">' . esc_html__( '參數太長、太深或太多，下面的完整參數有部分沒辦法顯示（被截斷或整段遮蔽）。看不到完整內容就不要核准。', 'ys-mcp' ) . '</p>';
		}
		if ( $masked ) {
			$out .= '<p class="ys-mcp-detail__note">' . YSAdminUi::html( __( '內容有遮蔽：下面的完整參數有部分換成了 <code>[ys-mcp-masked: …]</code>（像密碼、金鑰、權杖的欄位，或看起來是序列化資料卻解不開的字串），你看不到原文。核准前先確認被遮蔽的是什麼值（例如問這張單綁定帳號的使用者）；確認不了就不要核准。', 'ys-mcp' ) ) . '</p>';
		}
		$out .= '<pre class="ys-mcp-pre">' . YSApprovalPreview::esc_literal( $preview ) . '</pre>';
		return $out;
	}

	/**
	 * 稽核結果徽章。
	 *
	 * @param string $result 結果。
	 */
	public static function result_badge( string $result ): string {
		$map = [
			YSAuditRepository::RESULT_SUCCESS => 'ysca-badge--success',
			YSAuditRepository::RESULT_DENIED  => 'ysca-badge--danger',
			YSAuditRepository::RESULT_PENDING => 'ysca-badge--warning',
			YSAuditRepository::RESULT_ERROR   => 'ysca-badge--danger',
		];
		return '<span class="ysca-badge ' . esc_attr( $map[ $result ] ?? 'ysca-badge--neutral' ) . '">' . esc_html( YSAuditRepository::result_labels()[ $result ] ?? $result ) . '</span>';
	}

	/**
	 * 分頁連結。
	 *
	 * @param int                  $total    總數。
	 * @param int                  $page     目前頁。
	 * @param int                  $per_page 每頁。
	 * @param string               $tab      分頁。
	 * @param array<string, mixed> $args     其他查詢參數。
	 * @param string               $slug     頁面 slug。
	 */
	public static function pagination( int $total, int $page, int $per_page, string $tab, array $args = [], string $slug = self::PAGE_SLUG ): string {
		$pages = (int) ceil( $total / max( 1, $per_page ) );
		if ( $pages <= 1 ) {
			return '';
		}
		$args  = array_filter( $args, static fn( $v ) => '' !== $v && 0 !== $v && null !== $v );
		$links = paginate_links(
			[
				'base'      => add_query_arg( 'paged', '%#%', self::url( $tab, $args, $slug ) ),
				'format'    => '',
				'current'   => $page,
				'total'     => $pages,
				'prev_text' => __( '‹ 上一頁', 'ys-mcp' ),
				'next_text' => __( '下一頁 ›', 'ys-mcp' ),
			]
		);
		return '<div class="ys-mcp-pagination tablenav"><div class="tablenav-pages"><span class="displaying-num">' . esc_html( sprintf( /* translators: %s: 筆數 */ __( '共 %s 筆', 'ys-mcp' ), number_format_i18n( $total ) ) ) . '</span> ' . wp_kses_post( (string) $links ) . '</div></div>';
	}

	/**
	 * OAuth 客戶端的回呼主機（去重複，逗號分隔）。客戶端已被清掉時回空字串。
	 *
	 * @param array<string, mixed>|null $client YSClientRepository::find() 的結果。
	 */
	public static function redirect_hosts( ?array $client ): string {
		if ( ! $client ) {
			return '';
		}
		$hosts = [];
		foreach ( (array) ( $client['redirect_list'] ?? [] ) as $uri ) {
			$host = YSRedirectUriPolicy::display_host( (string) $uri );
			if ( '' !== $host ) {
				$hosts[ $host ] = true;
			}
		}
		return implode( __( '、', 'ys-mcp' ), array_keys( $hosts ) );
	}

	/**
	 * claude mcp add 指令範例。
	 *
	 * @param string $key 金鑰（沒有時用預留字）。
	 */
	public static function claude_command( string $key = '' ): string {
		$key = '' !== $key ? $key : self::key_placeholder();
		return 'claude mcp add --transport http ' . self::server_id() . ' ' . self::shell_url() . ' --header "Authorization: Bearer ' . $key . '"';
	}

	/** Claude Code 改走 OAuth 時的指令（不帶金鑰；加完在 Claude Code 裡輸入 /mcp 登入）。 */
	public static function claude_oauth_command(): string {
		return 'claude mcp add --transport http ' . self::server_id() . ' ' . self::shell_url();
	}

	/**
	 * 終端機指令裡的 MCP 端點網址，加雙引號：沒有固定網址的站是 ?rest_route=…，zsh 把沒加引號的 ? 當萬用字元
	 * （報 no matches found）。雙引號在 zsh、bash、PowerShell、cmd 都通用；網址本身來自 rest_url()，不含雙引號。
	 */
	private static function shell_url(): string {
		return '"' . str_replace( '"', '%22', YSMcpController::endpoint_url() ) . '"';
	}

	/**
	 * Codex 讀金鑰用的環境變數名稱：YS_MCP_KEY_＋伺服器名稱（大寫、非英數換底線）。一個網站一個名稱，同一台電腦連好幾個網站也不會撞。
	 */
	public static function codex_env_var(): string {
		return 'YS_MCP_KEY_' . strtoupper( (string) preg_replace( '/[^A-Za-z0-9]+/', '_', self::server_id() ) );
	}

	/**
	 * Codex 的 config.toml 範例（桌面版 App 與 Codex CLI 共用同一個檔）：[mcp_servers.伺服器名稱]＋url；
	 * 帶環境變數名稱時加 bearer_token_env_var（Codex 從這個環境變數讀金鑰，金鑰本身不寫進檔案）。
	 *
	 * @param string $env 環境變數名稱（空＝OAuth 用，只有 url）。
	 */
	public static function codex_toml( string $env = '' ): string {
		$toml = '[mcp_servers.' . self::server_id() . "]\nurl = " . self::toml_string( YSMcpController::endpoint_url() );
		return '' !== $env ? $toml . "\nbearer_token_env_var = " . self::toml_string( $env ) : $toml;
	}

	/**
	 * TOML 基本字串（雙引號；反斜線與雙引號跳脫）。
	 *
	 * @param string $value 值。
	 */
	private static function toml_string( string $value ): string {
		return '"' . str_replace( [ '\\', '"' ], [ '\\\\', '\\"' ], $value ) . '"';
	}

	/**
	 * 連線說明 Codex 頁用的指令與設定（都不含金鑰；帶金鑰的 setx、export 在 client_snippets()）。
	 *
	 * - add、login：codex mcp add 伺服器名稱 --url "網址"（shell_url()），再 codex mcp login 伺服器名稱（OAuth；Codex CLI 0.172.0 實測）；
	 * - toml：OAuth 用的 config.toml 段落；
	 * - key_cli、key_toml：改用金鑰時的 codex mcp add（--bearer-token-env-var）與 config.toml（bearer_token_env_var）；
	 * - env：環境變數名稱。
	 *
	 * @return array<string, string>
	 */
	public static function codex_guide(): array {
		$id  = self::server_id();
		$url = self::shell_url();
		$env = self::codex_env_var();
		return [
			'env'      => $env,
			'add'      => 'codex mcp add ' . $id . ' --url ' . $url,
			'login'    => 'codex mcp login ' . $id,
			'toml'     => self::codex_toml(),
			'key_cli'  => 'codex mcp add ' . $id . ' --url ' . $url . ' --bearer-token-env-var ' . $env,
			'key_toml' => self::codex_toml( $env ),
		];
	}

	/**
	 * 其他 MCP 客戶端的 JSON 設定範例（通用格式：mcpServers＋type http＋headers）。
	 *
	 * @param string $key 金鑰（沒有時用預留字）。
	 */
	public static function json_config( string $key = '' ): string {
		$key = '' !== $key ? $key : self::key_placeholder();
		return self::pretty_json(
			[
				'mcpServers' => [
					self::server_id() => [
						'type'    => 'http',
						'url'     => YSMcpController::endpoint_url(),
						'headers' => [ 'Authorization' => 'Bearer ' . $key ],
					],
				],
			]
		);
	}

	/**
	 * 各用戶端的設定範例（連線說明、建立連線完成、重新產生金鑰共用）。只有建立與重新產生金鑰的 AJAX 回應會帶真的金鑰。
	 *
	 * - claude-code：claude mcp add 指令；
	 * - cursor：~/.cursor/mcp.json（mcpServers＋url＋headers）；
	 * - vscode：Copilot 原生設定 ~/.copilot/mcp-config.json（或工作區根目錄的 .mcp.json）的 mcpServers＋type http＋url＋headers＋tools（0.4.0-beta.1；
	 *   VS Code 官方文件 https://code.visualstudio.com/docs/agents/reference/mcp-configuration（2026-11-25 版）：新設定用 mcpServers，
	 *   .vscode/mcp.json 的 servers 是已淘汰的 Local harness 格式；金鑰不要放進會分享的 .mcp.json）；
	 * - generic：其他支援 HTTP 的 MCP 用戶端（mcpServers＋type http＋headers）；
	 * - codex-setx、codex-export：Codex 改用金鑰時，把金鑰存進環境變數（codex_env_var()）的指令：Windows 用 setx（寫進使用者環境變數），
	 *   macOS／Linux 用 export（加進 shell 設定檔）。config.toml 只寫環境變數名稱（codex_guide()）。
	 *
	 * @param string $key 金鑰（空＝預留字）。
	 * @return array<string, string>
	 */
	public static function client_snippets( string $key = '' ): array {
		$key  = '' !== $key ? $key : self::key_placeholder();
		$id   = self::server_id();
		$url  = YSMcpController::endpoint_url();
		$auth = [ 'Authorization' => 'Bearer ' . $key ];
		$env  = self::codex_env_var();
		return [
			'claude-code'  => self::claude_command( $key ),
			'cursor'       => self::pretty_json( [ 'mcpServers' => [ $id => [ 'url' => $url, 'headers' => $auth ] ] ] ),
			'vscode'       => self::pretty_json( [ 'mcpServers' => [ $id => [ 'type' => 'http', 'url' => $url, 'headers' => $auth, 'tools' => [ '*' ] ] ] ] ),
			'generic'      => self::json_config( $key ),
			'codex-setx'   => 'setx ' . $env . ' "' . $key . '"',
			'codex-export' => 'export ' . $env . '="' . $key . '"',
		];
	}

	/**
	 * JSON（縮排、斜線與中文不跳脫）。
	 *
	 * @param array<string, mixed> $data 資料。
	 */
	private static function pretty_json( array $data ): string {
		return (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * 連線說明（「連線說明」分頁、建立連線完成、金鑰視窗共用）的資料。
	 *
	 * redirect_blocked：系統設定的「允許的回呼主機」有填、又沒有包含 chatgpt.com／claude.ai／127.0.0.1（Codex）時，那個用戶端會被擋（用戶端 => 主機）。
	 * codex：Codex 頁的指令與 config.toml（codex_guide()）。
	 *
	 * @return array<string, mixed>
	 */
	public static function guide_data(): array {
		$hosts   = (string) YSSettings::get( 'oauth_redirect_hosts' );
		$blocked = [];
		foreach ( self::OAUTH_REDIRECTS as $client => $uri ) {
			if ( ! YSRedirectUriPolicy::host_allowed( $uri, $hosts ) ) {
				$blocked[ $client ] = YSRedirectUriPolicy::host_of( $uri );
			}
		}
		return [
			'endpoint'         => YSMcpController::endpoint_url(),
			'server_id'        => self::server_id(),
			'dcr_enabled'      => (bool) (int) YSSettings::get( 'oauth_dcr_enabled' ),
			'redirect_blocked' => $blocked,
			'snippets'         => self::client_snippets(),
			'oauth_command'    => self::claude_oauth_command(),
			'codex'            => self::codex_guide(),
			'settings_url'     => current_user_can( self::CAPABILITY ) ? self::url( 'settings' ) : '',
			'connections_url'  => YSConnectPage::url( 'connections' ),
			'approvals_url'    => YSApprovalRoute::uses_console( get_current_user_id() ) ? YSConsolePage::url( 'approvals' ) : YSConnectPage::url( 'approvals' ),
			'approvals_label'  => YSApprovalRoute::uses_console( get_current_user_id() ) ? __( 'MCP 主控台 → 核准單', 'ys-mcp' ) : __( '我的核准單', 'ys-mcp' ),
			'approvals_own'    => YSApprovalRoute::decides_own( get_current_user_id() ),
		];
	}

	/**
	 * 列表上的金鑰欄文字：前綴、不用金鑰（OAuth）、已作廢、已撤銷。
	 *
	 * @param array<string, mixed> $agent 代理。
	 * @return array{0:string,1:string} [類型 prefix|keyless|void|revoked, 顯示文字]
	 */
	public static function key_state( array $agent ): array {
		if ( null !== $agent['key_hash'] ) {
			return [ 'prefix', (string) $agent['key_prefix'] . '…' ];
		}
		if ( YSAgentRepository::STATUS_REVOKED === (string) $agent['status'] ) {
			return [ 'revoked', '—' ];
		}
		if ( YSAgentRepository::is_keyless( $agent ) ) {
			return [ 'keyless', __( '不用金鑰（OAuth）', 'ys-mcp' ) ];
		}
		return [ 'void', __( '金鑰已作廢，請重新產生', 'ys-mcp' ) ];
	}

	/**
	 * 權限元件的工具列：可以一鍵加入的預設組合（「全部」另有按鈕，不重複列）。
	 *
	 * @return array<string, string>
	 */
	public static function picker_presets(): array {
		$presets = YSToolScope::presets();
		unset( $presets['all'] );
		return $presets;
	}
}
