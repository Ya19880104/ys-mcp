<?php
/**
 * MCP 主控台（0.4.0-beta.1）：全站的 MCP 連線、綁定帳號、使用紀錄與核准單，給「MCP 系統設定 → 主控台存取」指定的人看
 *
 * - 選單（1.4.2）：側欄頂層「MCP 主控台」（1.4.3 起位置 2.2：控制台、「連線 AI 助理」之後），不再放進 YS 工具箱；
 *   1.4.3 起核准統一在這裡（系統設定沒有核准佇列；能在這裡核准的人沒有「我的核准單」，YSApprovalRoute）；
 *   有待核准的單時選單名稱旁掛數字。只有 ys_mcp_console_view 的人看得到（YSConsoleAccess；網站管理員一律有）。
 * - 全部連線、帳號（0.4.0-beta.5）：先用便宜的欄位篩選、排序、分頁，只替這一頁的列算工具數與 OAuth 連線數（一次查完）；
 *   依「工具數」排序時才替全部篩選後的列算（同樣一次查完）。數字與 0.4.0-beta.4 逐筆相同。
 * - 分頁：總覽、全部連線（含單一連線詳情）、帳號、使用紀錄（沿用 templates/admin/audit.php）、核准單（沿用 templates/admin/approvals.php）。
 * - 資料層沿用 YSAgentRepository、YSGrantRepository、YSTokenRepository、YSAuditRepository、YSApprovalRepository；
 *   給模板的連線資料一律先拿掉 key_hash、key_prefix（safe_agent），OAuth 連線只給客戶端名稱與時間（沒有 family_id、權杖）。
 * - 使用紀錄可以匯出 CSV（admin-post，nonce ys_mcp_console_csv）：只有畫面上的欄位，不含參數內容，公式字元前面加單引號。
 * - 寫入走 YSConsoleAjax（nonce ys_mcp_console）。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Audit\YSAuditRepository;
use YangSheep\MCP\OAuth\YSClientRepository;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Policy\YSConsoleAccess;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

defined( 'ABSPATH' ) || exit;

final class YSConsolePage {

	/** 頁面 slug。 */
	public const PAGE_SLUG = 'ys-mcp-console';

	/** 選單與頁面名稱（原文；畫面用 title()）。 */
	public const TITLE = 'MCP 主控台';

	/** AJAX nonce action。 */
	public const NONCE_ACTION = 'ys_mcp_console';

	/** CSV 匯出的 admin-post 動作與 nonce。 */
	public const CSV_ACTION = 'ys_mcp_console_audit_csv';
	public const CSV_NONCE  = 'ys_mcp_console_csv';

	/** 選單位置（1.4.5 起 2.02）：控制台（2）、「連線 AI 助理」（2.01）之後，別的外掛常用的 2.1、2.2 之前。 */
	public const POSITION = '2.02';

	/** 分頁（原文；畫面用 tab_labels()）。 */
	public const TABS = [
		'overview'    => '總覽',
		'connections' => '全部連線',
		'accounts'    => '帳號',
		'logs'        => '使用紀錄',
		'approvals'   => '核准單',
	];

	/** 連線的狀態篩選（原文；畫面用 status_filters()）。 */
	public const STATUS_FILTERS = [
		''         => '全部',
		'active'   => '啟用中',
		'expiring' => '快到期（7 天內）',
		'expired'  => '已到期',
		'disabled' => '停用',
		'revoked'  => '已撤銷',
	];

	/** 連線的排序（原文；畫面用 sort_labels()）。 */
	public const SORTS = [
		'created'   => '建立時間',
		'name'      => '名稱',
		'user'      => '綁定帳號',
		'status'    => '狀態',
		'expires'   => '到期日',
		'last_used' => '最後使用',
		'grants'    => '工具數',
	];

	/** 每頁筆數。 */
	public const PER_PAGE = 30;

	/** 幾天內到期算「快到期」。 */
	public const EXPIRING_DAYS = 7;

	/** CSV 最多幾筆。 */
	public const CSV_MAX = 10000;

	/** 本頁的 hook suffix。 */
	private static string $hook = '';

	/** 1.8.0：選單與頁面名稱（目前畫面的語言）。 */
	public static function title(): string {
		return __( 'MCP 主控台', 'ys-mcp' );
	}

	/**
	 * 1.8.0：分頁名稱（鍵與 TABS 相同）。
	 *
	 * @return array<string, string>
	 */
	public static function tab_labels(): array {
		return [
			'overview'    => __( '總覽', 'ys-mcp' ),
			'connections' => __( '全部連線', 'ys-mcp' ),
			'accounts'    => YSAdminUi::pick( __( '帳號|主控台分頁', 'ys-mcp' ) ),
			'logs'        => __( '使用紀錄', 'ys-mcp' ),
			'approvals'   => __( '核准單', 'ys-mcp' ),
		];
	}

	/**
	 * 1.8.0：狀態篩選的名稱（鍵與 STATUS_FILTERS 相同）。
	 *
	 * @return array<string, string>
	 */
	public static function status_filters(): array {
		return [
			''         => __( '全部', 'ys-mcp' ),
			'active'   => __( '啟用中', 'ys-mcp' ),
			'expiring' => __( '快到期（7 天內）', 'ys-mcp' ),
			'expired'  => __( '已到期', 'ys-mcp' ),
			'disabled' => YSAdminUi::pick( __( '停用|狀態', 'ys-mcp' ) ),
			'revoked'  => __( '已撤銷', 'ys-mcp' ),
		];
	}

	/**
	 * 1.8.0：排序的名稱（鍵與 SORTS 相同）。
	 *
	 * @return array<string, string>
	 */
	public static function sort_labels(): array {
		return [
			'created'   => __( '建立時間', 'ys-mcp' ),
			'name'      => __( '名稱', 'ys-mcp' ),
			'user'      => __( '綁定帳號', 'ys-mcp' ),
			'status'    => __( '狀態', 'ys-mcp' ),
			'expires'   => __( '到期日', 'ys-mcp' ),
			'last_used' => __( '最後使用', 'ys-mcp' ),
			'grants'    => __( '工具數', 'ys-mcp' ),
		];
	}

	/** 主檔呼叫：動態能力、刪帳號或移出本站時清設定；後台再掛選單、樣式、AJAX、CSV。 */
	public static function boot(): void {
		add_filter( 'user_has_cap', [ YSConsoleAccess::class, 'filter_user_has_cap' ], 10, 4 );
		add_action( 'deleted_user', [ YSConsoleAccess::class, 'forget_user' ], 20, 1 );
		add_action( 'remove_user_from_blog', [ YSConsoleAccess::class, 'on_user_removed_from_blog' ], 20, 2 );
		// 1.8.0：「AI 助理」角色名稱在 WordPress 自己的畫面也照目前的語言顯示（角色表存的仍是中文）。
		add_filter( 'gettext_with_context_default', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'translate_role' ], 10, 3 );
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', [ self::class, 'register_menu' ], 27 );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_action( 'admin_post_' . self::CSV_ACTION, [ self::class, 'export_csv' ] );
		foreach ( YSConsoleAjax::ACTIONS as $action => $method ) {
			add_action( 'wp_ajax_' . $action, [ YSConsoleAjax::class, $method ] );
		}
	}

	/**
	 * admin_menu（1.4.2）：只有看得到主控台的人有選單，一律放在側欄頂層（1.4.3 起位置 2.2，控制台與「連線 AI 助理」之後）。
	 * 0.4.0-beta.5～1.4.1 放在 YS 工具箱底下，站主找不到核准單，所以移出來；有待核准的單時選單名稱旁掛 WordPress 的數字圓點。
	 * 權限一律是 ys_mcp_console_view。
	 */
	public static function register_menu(): void {
		if ( ! current_user_can( YSConsoleAccess::CAP_VIEW ) ) {
			return;
		}
		$pending = YSApprovalRepository::count_pending();
		$label   = esc_html( self::title() );
		if ( $pending > 0 ) {
			$label .= ' <span class="awaiting-mod count-' . (int) $pending . '"><span class="pending-count">' . esc_html( number_format_i18n( $pending ) ) . '</span></span>';
		}
		self::$hook = (string) add_menu_page( self::title(), $label, YSConsoleAccess::CAP_VIEW, self::PAGE_SLUG, [ self::class, 'render' ], 'dashicons-visibility', self::POSITION );
	}

	/**
	 * 樣式與腳本（只在本頁；共用 YSAdminMenu::enqueue，nonce 用主控台的）。
	 *
	 * @param string $hook hook suffix。
	 */
	public static function enqueue_assets( $hook ): void {
		$hook = (string) $hook;
		if ( ( '' !== self::$hook && $hook === self::$hook ) || false !== strpos( $hook, '_page_' . self::PAGE_SLUG ) ) {
			YSAdminMenu::enqueue( self::NONCE_ACTION );
		}
	}

	/** 主畫面。 */
	public static function render(): void {
		$me = get_current_user_id();
		if ( ! YSConsoleAccess::can_view( $me ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-mcp' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 只讀分頁、篩選與分頁參數
		$query = wp_unslash( $_GET );
		// phpcs:enable
		$query = is_array( $query ) ? $query : [];
		$tab   = isset( $query['tab'] ) && is_string( $query['tab'] ) ? sanitize_key( $query['tab'] ) : 'overview';
		if ( ! isset( self::TABS[ $tab ] ) ) {
			$tab = 'overview';
		}
		$level = YSConsoleAccess::level( $me );

		echo YSAdminMenu::page_open( self::title(), __( '全站的 MCP 連線、綁定的帳號、使用紀錄與核准單。誰能開這一頁，由網站管理員在「MCP 系統設定 → 主控台存取」指定。', 'ys-mcp' ), 'YS MCP' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- page_open 已 escape
		echo self::tabs_nav( $tab ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 已 escape
		if ( YSConsoleAccess::VIEW === $level ) {
			echo '<div class="ys-admin-note ys-admin-note--info"><p>' . YSAdminUi::html( __( '你的主控台權限：<strong>檢視</strong>。可以看全部連線、帳號、使用紀錄與核准單，不能停用、撤銷連線或核准單。', 'ys-mcp' ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 只留行內標籤
		} elseif ( ! YSConsoleAccess::is_site_admin( $me ) ) {
			echo '<div class="ys-admin-note ys-admin-note--info"><p>' . YSAdminUi::html( __( '你的主控台權限：<strong>管理</strong>。可以停用、啟用、撤銷別人的連線，核准或拒絕核准單；綁定帳號權限比你高的，以及「永遠要核准」的工具，要由網站管理員處理。刪除連線、重新產生金鑰、改授權只有網站管理員能在「MCP 系統設定」做。', 'ys-mcp' ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 只留行內標籤
		}

		$data     = self::data_for( $tab, $me, $query );
		$template = 'console/' . $tab . '.php';
		if ( 'connections' === $tab && ! empty( $data['agent'] ) ) {
			$template = 'console/agent.php';
		} elseif ( 'logs' === $tab ) {
			$template = 'admin/audit.php';
		} elseif ( 'approvals' === $tab ) {
			$template = 'admin/approvals.php';
		}
		YSAdminMenu::include_template( $template, $data );
		echo YSAdminMenu::page_close(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 固定字串
	}

	/**
	 * 分頁列（同系統設定的樣式；核准單分頁掛全站待核准數）。
	 *
	 * @param string $active 目前分頁。
	 */
	public static function tabs_nav( string $active ): string {
		$pending = YSApprovalRepository::count_pending();
		$out     = '<nav class="ysca-tabs ysca-tabs--navigation ys-mcp-tabs" aria-label="' . esc_attr__( 'MCP 主控台分頁', 'ys-mcp' ) . '">';
		foreach ( self::tab_labels() as $key => $label ) {
			$on    = $active === $key;
			$badge = 'approvals' === $key && $pending > 0 ? ' <span class="ysca-badge ysca-badge--warning">' . esc_html( (string) $pending ) . '</span>' : '';
			$out  .= '<a href="' . esc_url( self::url( $key ) ) . '" class="ysca-tab' . ( $on ? ' is-active' : '' ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . $badge . '</a>';
		}
		return $out . '</nav>';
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
	 * 各分頁的資料（$query＝已 wp_unslash 的查詢參數；這裡逐一清理）。
	 *
	 * @param string               $tab    分頁。
	 * @param int                  $viewer 看的人。
	 * @param array<string, mixed> $query  查詢參數。
	 * @return array<string, mixed>
	 */
	public static function data_for( string $tab, int $viewer, array $query ): array {
		switch ( $tab ) {
			case 'overview':
				return self::overview_data( $viewer );
			case 'connections':
				$agent_id = isset( $query['agent'] ) && is_scalar( $query['agent'] ) ? absint( $query['agent'] ) : 0;
				$agent    = $agent_id ? YSAgentRepository::find( $agent_id ) : null;
				if ( $agent ) {
					return self::agent_data( $agent, $viewer );
				}
				return self::connections_data( $query ) + [ 'missing' => $agent_id > 0 ];
			case 'accounts':
				return self::accounts_data( $query );
			case 'logs':
				return self::logs_data( $query );
			case 'approvals':
				return [
					'ctx'   => 'console',
					'level' => YSConsoleAccess::level( $viewer ),
				] + YSAdminMenu::approvals_data( 0 );
		}
		return [];
	}

	/* ───────────── 資料 ───────────── */

	/**
	 * 給模板的連線：拿掉金鑰雜湊與前綴，補金鑰狀態（valid／keyless／void／revoked）。
	 *
	 * @param array<string, mixed> $agent 代理資料列。
	 * @return array<string, mixed>
	 */
	public static function safe_agent( array $agent ): array {
		$revoked            = YSAgentRepository::STATUS_REVOKED === (string) $agent['status'];
		$agent['key_state'] = $revoked ? 'revoked' : ( null !== ( $agent['key_hash'] ?? null ) ? 'valid' : ( YSAgentRepository::is_keyless( $agent ) ? 'keyless' : 'void' ) );
		unset( $agent['key_hash'], $agent['key_prefix'] );
		return $agent;
	}

	/**
	 * 連線的狀態：revoked／disabled／expired／active，與是否快到期（1.2.2 起系統設定的全站連線也用）。
	 *
	 * @param array<string, mixed> $agent 代理。
	 * @return array{0: string, 1: bool}
	 */
	public static function state( array $agent ): array {
		$status = (string) $agent['status'];
		if ( YSAgentRepository::STATUS_ACTIVE !== $status ) {
			return [ $status, false ];
		}
		$exp = empty( $agent['expires_at'] ) ? 0 : (int) strtotime( $agent['expires_at'] . ' UTC' );
		if ( $exp > 0 && $exp <= time() ) {
			return [ 'expired', false ];
		}
		return [ 'active', $exp > 0 && $exp <= time() + self::EXPIRING_DAYS * DAY_IN_SECONDS ];
	}

	/**
	 * 總覽。
	 *
	 * @param int $viewer 看的人。
	 * @return array<string, mixed>
	 */
	private static function overview_data( int $viewer ): array {
		$agents   = YSAgentRepository::all();
		$active   = 0;
		$expiring = [];
		$recent   = [];
		foreach ( $agents as $agent ) {
			[ $state, $soon ] = self::state( $agent );
			if ( 'active' === $state ) {
				++$active;
			}
			if ( $soon ) {
				$expiring[] = self::safe_agent( $agent );
			}
			if ( ! empty( $agent['last_used_at'] ) ) {
				$recent[] = self::safe_agent( $agent );
			}
		}
		usort( $expiring, static fn( array $a, array $b ): int => strcmp( (string) $a['expires_at'], (string) $b['expires_at'] ) );
		usort( $recent, static fn( array $a, array $b ): int => strcmp( (string) $b['last_used_at'], (string) $a['last_used_at'] ) );
		return [
			'level'          => YSConsoleAccess::level( $viewer ),
			'total'          => count( $agents ),
			'active'         => $active,
			'expiring_count' => count( $expiring ),
			'calls_7d'       => YSAuditRepository::count_since( 7 * 24, '', true ),
			'pending'        => YSApprovalRepository::count_pending(),
			'denied_7d'      => YSAuditRepository::count_since( 7 * 24, YSAuditRepository::RESULT_DENIED ),
			'expiring'       => array_slice( $expiring, 0, 10 ),
			'recent'         => array_slice( $recent, 0, 5 ),
		];
	}

	/**
	 * 有連線的帳號 ID => 「顯示名稱（登入名）」（篩選用）。
	 *
	 * @param array<int, array<string, mixed>> $agents 代理。
	 * @return array<int, string>
	 */
	private static function owner_choices( array $agents ): array {
		$out = [];
		foreach ( $agents as $agent ) {
			$uid = (int) $agent['user_id'];
			if ( $uid > 0 && ! isset( $out[ $uid ] ) ) {
				$out[ $uid ] = YSAdminMenu::user_label( $uid );
			}
		}
		asort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * 全部連線（篩選、搜尋、排序、分頁）。
	 *
	 * @param array<string, mixed> $query 查詢參數。
	 * @return array<string, mixed>
	 */
	private static function connections_data( array $query ): array {
		$str     = static fn( string $k ): string => isset( $query[ $k ] ) && is_string( $query[ $k ] ) ? sanitize_text_field( $query[ $k ] ) : '';
		$filters = [
			'status'  => $str( 'status' ),
			'user_id' => isset( $query['user_id'] ) && is_scalar( $query['user_id'] ) ? absint( $query['user_id'] ) : 0,
			'q'       => mb_substr( $str( 'q' ), 0, 100 ),
			'sort'    => $str( 'sort' ),
			'order'   => $str( 'order' ),
		];
		if ( ! isset( self::STATUS_FILTERS[ $filters['status'] ] ) ) {
			$filters['status'] = '';
		}
		if ( ! isset( self::SORTS[ $filters['sort'] ] ) ) {
			$filters['sort'] = 'created';
		}
		if ( ! in_array( $filters['order'], [ 'asc', 'desc' ], true ) ) {
			$filters['order'] = 'desc';
		}
		$agents = YSAgentRepository::all();
		$rows   = [];
		// 0.4.0-beta.5：綁定帳號與建立者一次載進快取（原本每列各查一次）。
		self::prime_users( array_merge( array_column( $agents, 'user_id' ), array_column( $agents, 'created_by' ) ) );
		foreach ( $agents as $agent ) {
			[ $state, $soon ] = self::state( $agent );
			$uid              = (int) $agent['user_id'];
			$user             = $uid > 0 ? get_userdata( $uid ) : false;
			$creator          = (int) $agent['created_by'] > 0 ? get_userdata( (int) $agent['created_by'] ) : false;
			if ( '' !== $filters['status'] && ! ( $filters['status'] === $state || ( 'expiring' === $filters['status'] && $soon ) ) ) {
				continue;
			}
			if ( $filters['user_id'] > 0 && $filters['user_id'] !== $uid ) {
				continue;
			}
			if ( '' !== $filters['q'] ) {
				$hay = implode( "\n", [ (string) $agent['name'], (string) $agent['description'], $user ? $user->user_login . "\n" . $user->display_name : '', $creator ? $creator->user_login : '' ] );
				if ( false === mb_stripos( $hay, $filters['q'] ) ) {
					continue;
				}
			}
			$ips    = array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', (string) $agent['ip_allowlist'] ) ?: [] ) ) );
			$rows[] = self::safe_agent( $agent ) + [
				'state'         => $state,
				'expiring'      => $soon,
				'user_label'    => YSAdminMenu::user_label( $uid ),
				'user_login'    => $user ? (string) $user->user_login : '',
				'creator_label' => (int) $agent['created_by'] > 0 ? YSAdminMenu::user_label( (int) $agent['created_by'] ) : 'WP-CLI',
				// 0.4.0-beta.1：跟連線詳情同一套算法（grant_counts）：只算還在的工具，不在的另外算。
				// 0.4.0-beta.5：先佔位（鍵的順序不變），分頁後只替這一頁的列算（fill_counts，一次查完）。
				'grants'        => 0,
				'effective'     => 0,
				'gone'          => 0,
				'ips'           => $ips,
				'oauth'         => 0,
			];
		}
		$by_grants = 'grants' === $filters['sort'];
		if ( $by_grants ) {
			$rows = self::fill_counts( $rows, true, false ); // 依工具數排序要先有全部篩選後的列的數字。
		}
		$order = [ 'active' => 0, 'expired' => 1, 'disabled' => 2, 'revoked' => 3 ];
		$key   = static function ( array $row ) use ( $filters, $order ) {
			switch ( $filters['sort'] ) {
				case 'name':
					return mb_strtolower( (string) $row['name'] );
				case 'user':
					return mb_strtolower( (string) $row['user_label'] );
				case 'status':
					return $order[ $row['state'] ] ?? 9;
				case 'expires':
					return empty( $row['expires_at'] ) ? '9999' : (string) $row['expires_at'];
				case 'last_used':
					return (string) $row['last_used_at'];
				case 'grants':
					return (int) $row['effective'];
			}
			return (int) $row['id'];
		};
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $key, $filters ): int {
				$cmp = $key( $a ) <=> $key( $b );
				if ( 0 === $cmp ) {
					$cmp = (int) $a['id'] <=> (int) $b['id'];
				}
				return 'desc' === $filters['order'] ? -$cmp : $cmp;
			}
		);
		$page = isset( $query['paged'] ) && is_scalar( $query['paged'] ) ? max( 1, absint( $query['paged'] ) ) : 1;
		return [
			'filters'  => $filters,
			'rows'     => self::fill_counts( array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE ), ! $by_grants, true ),
			'total'    => count( $rows ),
			'page'     => $page,
			'per_page' => self::PER_PAGE,
			'users'    => self::owner_choices( $agents ),
		];
	}

	/**
	 * 補上連線列的工具數（grants、effective、gone）與 OAuth 連線數（oauth）：授權與權杖各一次查完（0.4.0-beta.5）。
	 * 算法跟連線詳情、beta.4 的逐列算法相同（grant_counts、count_connections 的條件）。
	 *
	 * @param array<int, array<string, mixed>> $rows   連線列（有 id、user_id）。
	 * @param bool                             $grants 要不要算工具數。
	 * @param bool                             $oauth  要不要算 OAuth 連線數。
	 * @return array<int, array<string, mixed>>
	 */
	private static function fill_counts( array $rows, bool $grants, bool $oauth ): array {
		if ( [] === $rows || ( ! $grants && ! $oauth ) ) {
			return $rows;
		}
		$ids    = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
		$all    = $grants ? YSGrantRepository::for_agents( $ids ) : [];
		$known  = $grants ? self::known_tools() : [];
		$counts = $oauth ? YSTokenRepository::count_connections_many( $ids ) : [];
		foreach ( $rows as $i => $row ) {
			$id = (int) $row['id'];
			if ( $grants ) {
				$c                       = self::grant_counts( (int) $row['user_id'], $all[ $id ] ?? [], $known );
				$rows[ $i ]['grants']    = $c['grants'];
				$rows[ $i ]['effective'] = $c['effective'];
				$rows[ $i ]['gone']      = count( $c['gone'] );
			}
			if ( $oauth ) {
				$rows[ $i ]['oauth'] = (int) ( $counts[ $id ] ?? 0 );
			}
		}
		return $rows;
	}

	/**
	 * 一次把這些帳號載進物件快取（之後的 get_userdata、user_label 不再逐一查；0.4.0-beta.5）。
	 *
	 * @param array<int, mixed> $ids 使用者 ID。
	 */
	private static function prime_users( array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( [] !== $ids && function_exists( 'cache_users' ) ) {
			cache_users( $ids );
		}
	}

	/**
	 * 還在的工具（0.4.0-beta.1）：授權頁分組列得到的 ability（YSPackRegistry::abilities_by_category()；沒註冊、
	 * 工具包依賴不在、被封鎖的都不算）。
	 *
	 * @return array<string, true>
	 */
	public static function known_tools(): array {
		$out = [];
		foreach ( YSPackRegistry::abilities_by_category() as $list ) {
			foreach ( $list as $ability ) {
				$out[ $ability->get_name() ] = true;
			}
		}
		return $out;
	}

	/**
	 * 一個連線的工具數（0.4.0-beta.1；全部連線的「可用工具 x／y」與連線詳情共用，兩邊數字一致）：
	 * grants＝還在的工具裡有授權的數目、effective＝其中在綁定帳號權限上限內的數目、gone＝授權了但工具已不在的名稱（另外標示）。
	 *
	 * @param int                   $uid    綁定帳號。
	 * @param array<string, string> $grants 授權（ability => 模式）。
	 * @param array<string, true>   $known  還在的工具（known_tools()）。
	 * @return array{grants: int, effective: int, gone: string[]}
	 */
	public static function grant_counts( int $uid, array $grants, array $known ): array {
		$live = array_intersect_key( $grants, $known );
		return [
			'grants'    => count( $live ),
			'effective' => count( YSAccessPolicy::filter_grants( $uid, $live ) ),
			'gone'      => array_map( 'strval', array_keys( array_diff_key( $grants, $known ) ) ),
		];
	}

	/**
	 * 存取政策裡，這個帳號的權限上限從哪幾筆來（角色、個人設定、超級管理員）。
	 *
	 * @param int $user_id 使用者 ID。
	 * @return string[]
	 */
	public static function ceiling_sources( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return [];
		}
		if ( is_multisite() && is_super_admin( $user_id ) ) {
			return [ __( '超級管理員：全部工具', 'ys-mcp' ) ];
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return [];
		}
		$policy = YSAccessPolicy::policy();
		$names  = YSAdminMenu::role_names();
		$out    = [];
		foreach ( (array) $user->roles as $role ) {
			if ( isset( $policy['roles'][ (string) $role ] ) ) {
				$out[] = sprintf( /* translators: 1: 角色名稱 2: 工具範圍 */ __( '角色「%1$s」：%2$s', 'ys-mcp' ), $names[ $role ] ?? $role, YSToolScope::summary( $policy['roles'][ (string) $role ] ) );
			}
		}
		if ( isset( $policy['users'][ $user_id ] ) ) {
			$out[] = sprintf( /* translators: %s: 工具範圍 */ __( '個人設定：%s', 'ys-mcp' ), YSToolScope::summary( $policy['users'][ $user_id ] ) );
		}
		return $out;
	}

	/**
	 * 單一連線的詳情（唯讀；管理級多停用、啟用、撤銷）。
	 *
	 * @param array<string, mixed> $agent  代理。
	 * @param int                  $viewer 看的人。
	 * @return array<string, mixed>
	 */
	private static function agent_data( array $agent, int $viewer ): array {
		$id      = (int) $agent['id'];
		$uid     = (int) $agent['user_id'];
		$grants  = YSGrantRepository::for_agent( $id );
		$groups  = YSPackRegistry::abilities_by_category();
		$granted = [];
		$known   = [];
		foreach ( YSAdminMenu::grant_rows( $groups, $grants, $uid, null, false ) as $cat => $rows ) {
			foreach ( $rows as $row ) {
				$known[ $row['name'] ] = true;
				if ( $row['granted'] ) {
					$row['category'] = YSPackRegistry::category_label( (string) $cat );
					$granted[]       = $row;
				}
			}
		}
		$oauth   = [];
		$conns   = YSTokenRepository::connections_for_agent( $id );
		$named   = YSClientRepository::find_many( array_column( $conns, 'client_id' ) );
		foreach ( $conns as $conn ) {
			$client  = $named[ (string) $conn['client_id'] ] ?? null;
			$oauth[] = [
				'client'       => $client && '' !== (string) $client['client_name'] ? (string) $client['client_name'] : __( '未命名客戶端', 'ys-mcp' ),
				'connected_at' => $conn['connected_at'],
				'last_used_at' => $conn['last_used_at'],
				'last_used_ip' => (string) $conn['last_used_ip'],
			];
		}
		[ $state, $soon ] = self::state( $agent );
		$counts           = self::grant_counts( $uid, $grants, $known );
		$revoked          = YSAgentRepository::STATUS_REVOKED === (string) $agent['status'];
		$toggle_to        = YSAgentRepository::STATUS_DISABLED === (string) $agent['status'] ? YSAgentRepository::STATUS_ACTIVE : YSAgentRepository::STATUS_DISABLED;
		$ceiling          = YSAccessPolicy::ceiling( $uid );
		$recent           = YSAuditRepository::paginate( [ 'agent_id' => $id ], 1, 10 )['rows'];
		foreach ( $recent as $i => $row ) {
			unset( $recent[ $i ]['input_summary'] ); // 參數在「使用紀錄」分頁依權限顯示，這裡不放。
		}
		$disabled_by = (int) ( $agent['disabled_by'] ?? 0 );
		return [
			'agent'         => self::safe_agent( $agent ),
			'state'         => $state,
			'expiring'      => $soon,
			'user_label'    => YSAdminMenu::user_label( $uid ),
			'user_missing'  => YSAgentRepository::bound_user_missing( $agent ),
			'creator_label' => (int) $agent['created_by'] > 0 ? YSAdminMenu::user_label( (int) $agent['created_by'] ) : 'WP-CLI',
			'disabled_by'   => YSAgentRepository::STATUS_DISABLED === (string) $agent['status'] ? ( $disabled_by > 0 ? YSAdminMenu::user_label( $disabled_by ) : __( '系統、WP-CLI 或舊版', 'ys-mcp' ) ) : '',
			'ips'           => array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', (string) $agent['ip_allowlist'] ) ?: [] ) ) ),
			'allowed'       => YSAccessPolicy::user_allowed( $uid ),
			'ceiling'       => null === $ceiling ? '' : YSToolScope::summary( $ceiling ),
			'sources'       => self::ceiling_sources( $uid ),
			'self_approve'  => YSApprovalRules::can_self_approve( $uid ),
			'approval_rule' => YSApprovalRules::rule_for_user( $uid ),
			'granted'       => $granted,
			'gone'          => $counts['gone'],
			'effective'     => $counts['effective'],
			'routes'        => YSGrantRepository::count_routes_for_agent( $id ),
			'oauth'         => $oauth,
			'recent'        => $recent,
			'pending'       => YSApprovalRepository::count_pending_for_agent( $id ),
			'can_toggle'    => ! $revoked && true === YSConsoleAccess::check_status( $viewer, $agent, $toggle_to ),
			'toggle_to'     => $toggle_to,
			'can_revoke'    => ! $revoked && true === YSConsoleAccess::check_revoke( $viewer, $agent ),
			'is_admin'      => YSConsoleAccess::is_site_admin( $viewer ),
			'level'         => YSConsoleAccess::level( $viewer ),
		];
	}

	/**
	 * 帳號（有連線的帳號）。
	 *
	 * @param array<string, mixed> $query 查詢參數。
	 * @return array<string, mixed>
	 */
	private static function accounts_data( array $query ): array {
		$agents = YSAgentRepository::all();
		$by     = [];
		foreach ( $agents as $agent ) {
			$uid = (int) $agent['user_id'];
			if ( ! isset( $by[ $uid ] ) ) {
				$by[ $uid ] = [
					'total'     => 0,
					'active'    => 0,
					'last_used' => '',
				];
			}
			++$by[ $uid ]['total'];
			if ( 'active' === self::state( $agent )[0] ) {
				++$by[ $uid ]['active'];
			}
			if ( (string) $agent['last_used_at'] > $by[ $uid ]['last_used'] ) {
				$by[ $uid ]['last_used'] = (string) $agent['last_used_at'];
			}
		}
		// 0.4.0-beta.5：先用名稱排序、分頁，只替這一頁的帳號算權限上限、來源、核准規則、主控台等級（欄位與順序不變）。
		self::prime_users( array_keys( $by ) );
		$rows = [];
		foreach ( $by as $uid => $counts ) {
			$rows[] = $counts + [
				'user_id' => $uid,
				'label'   => YSAdminMenu::user_label( $uid ),
			];
		}
		usort( $rows, static fn( array $a, array $b ): int => strcmp( mb_strtolower( (string) $a['label'] ), mb_strtolower( (string) $b['label'] ) ) );
		$page  = isset( $query['paged'] ) && is_scalar( $query['paged'] ) ? max( 1, absint( $query['paged'] ) ) : 1;
		$names = YSAdminMenu::role_names();
		$slice = array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		foreach ( $slice as $i => $row ) {
			$uid         = (int) $row['user_id'];
			$user        = $uid > 0 ? get_userdata( $uid ) : false;
			$ceiling     = YSAccessPolicy::ceiling( $uid );
			$slice[ $i ] = $row + [
				'exists'       => (bool) $user,
				'roles'        => $user ? array_map( static fn( $r ) => $names[ (string) $r ] ?? (string) $r, array_values( (array) $user->roles ) ) : [],
				'allowed'      => YSAccessPolicy::user_allowed( $uid ),
				'ceiling'      => null === $ceiling ? '' : YSToolScope::summary( $ceiling ),
				'sources'      => self::ceiling_sources( $uid ),
				'self_approve' => YSApprovalRules::can_self_approve( $uid ),
				'approval_rule' => YSApprovalRules::rule_for_user( $uid ),
				'console'      => YSConsoleAccess::level( $uid ),
			];
		}
		return [
			'rows'     => $slice,
			'total'    => count( $rows ),
			'page'     => $page,
			'per_page' => self::PER_PAGE,
		];
	}

	/**
	 * 使用紀錄的篩選（畫面與 CSV 共用）。
	 *
	 * @param array<string, mixed> $query 查詢參數。
	 * @return array{agent_id: int, user_id: int, result: string, ability: string, from: string, to: string}
	 */
	public static function audit_filters( array $query ): array {
		$str     = static fn( string $k ): string => isset( $query[ $k ] ) && is_string( $query[ $k ] ) ? sanitize_text_field( $query[ $k ] ) : '';
		$int     = static fn( string $k ): int => isset( $query[ $k ] ) && is_scalar( $query[ $k ] ) ? absint( $query[ $k ] ) : 0;
		$filters = [
			'agent_id' => $int( 'agent_id' ),
			'user_id'  => $int( 'user_id' ),
			'result'   => sanitize_key( $str( 'result' ) ),
			'ability'  => mb_substr( $str( 'ability' ), 0, 100 ),
			'from'     => $str( 'from' ),
			'to'       => $str( 'to' ),
		];
		foreach ( [ 'from', 'to' ] as $k ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $filters[ $k ] ) ) {
				$filters[ $k ] = '';
			}
		}
		if ( ! isset( YSAuditRepository::RESULTS[ $filters['result'] ] ) ) {
			$filters['result'] = '';
		}
		return $filters;
	}

	/**
	 * 使用紀錄（模板沿用 admin/audit.php，ctx＝console）。
	 *
	 * @param array<string, mixed> $query 查詢參數。
	 * @return array<string, mixed>
	 */
	private static function logs_data( array $query ): array {
		$filters = self::audit_filters( $query );
		$page    = isset( $query['paged'] ) && is_scalar( $query['paged'] ) ? max( 1, absint( $query['paged'] ) ) : 1;
		$users   = self::owner_choices( YSAgentRepository::all() );
		if ( $filters['user_id'] > 0 && ! isset( $users[ $filters['user_id'] ] ) ) {
			$users[ $filters['user_id'] ] = YSAdminMenu::user_label( $filters['user_id'] );
		}
		return [
			'ctx'      => 'console',
			'filters'  => $filters,
			'page'     => $page,
			'per_page' => self::PER_PAGE,
			'result'   => YSAuditRepository::paginate( $filters, $page, self::PER_PAGE ),
			'agents'   => YSAdminMenu::agent_names(),
			'users'    => $users,
			'user_id'  => 0,
			'csv_url'  => self::csv_url( $filters ),
		];
	}

	/**
	 * 系統設定「主控台存取」分頁的資料（YSAdminMenu::data_for 呼叫）。
	 *
	 * @return array<string, mixed>
	 */
	public static function access_settings_data(): array {
		$config = YSConsoleAccess::config();
		$admin  = [];
		foreach ( wp_roles()->role_objects as $slug => $role ) {
			if ( $role->has_cap( 'manage_options' ) ) {
				$admin[] = (string) $slug;
			}
		}
		$users = [];
		foreach ( $config as $level => $entry ) {
			$users[ $level ] = [];
			foreach ( $entry['users'] as $uid ) {
				$users[ $level ][ (int) $uid ] = YSAdminMenu::user_label( (int) $uid );
			}
		}
		$counts = count_users();
		return [
			'config'      => $config,
			'roles'       => YSAdminMenu::role_names(),
			'role_counts' => (array) ( $counts['avail_roles'] ?? [] ),
			'admin_roles' => $admin,
			'users'       => $users,
		];
	}

	/* ───────────── CSV ───────────── */

	/**
	 * CSV 匯出網址（帶目前的篩選與 nonce）。
	 *
	 * @param array<string, mixed> $filters 篩選。
	 */
	public static function csv_url( array $filters ): string {
		$args = array_filter( $filters, static fn( $v ) => '' !== $v && 0 !== $v && null !== $v );
		return add_query_arg(
			$args + [
				'action'   => self::CSV_ACTION,
				'_wpnonce' => wp_create_nonce( self::CSV_NONCE ),
			],
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * 一格：一律加引號；開頭是 = + - @ Tab CR 時前面加單引號（試算表不會當公式）。
	 *
	 * @param string $value 值。
	 */
	private static function csv_cell( string $value ): string {
		if ( '' !== $value && in_array( $value[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
			$value = "'" . $value;
		}
		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	/**
	 * 使用紀錄的 CSV 內容（UTF-8 BOM、CRLF；只有畫面上的欄位，不含參數內容；最多 CSV_MAX 筆）。
	 *
	 * @param array<string, mixed> $filters audit_filters() 的結果。
	 * @param int                  $viewer  匯出的人（要看得到主控台）。
	 */
	public static function csv( array $filters, int $viewer ): string {
		if ( ! YSConsoleAccess::can_view( $viewer ) ) {
			return '';
		}
		$agents = YSAdminMenu::agent_names();
		$logins = [];
		$labels = YSAuditRepository::result_labels();
		$heads  = [
			__( '時間', 'ys-mcp' ),
			'IP',
			__( '耗時 ms', 'ys-mcp' ),
			__( '連線 ID', 'ys-mcp' ),
			__( '連線名稱', 'ys-mcp' ),
			__( '帳號', 'ys-mcp' ),
			__( '工具', 'ys-mcp' ),
			__( '結果', 'ys-mcp' ),
			__( '錯誤代碼', 'ys-mcp' ),
			__( '核准單', 'ys-mcp' ),
			__( '說明', 'ys-mcp' ),
		];
		$lines  = [ implode( ',', array_map( [ self::class, 'csv_cell' ], $heads ) ) ];
		$batch  = 500;
		for ( $page = 1; ( $page - 1 ) * $batch < self::CSV_MAX; $page++ ) {
			$rows = YSAuditRepository::paginate( $filters, $page, $batch )['rows'];
			foreach ( $rows as $row ) {
				$uid = (int) $row['user_id'];
				if ( ! isset( $logins[ $uid ] ) ) {
					$user           = $uid > 0 ? get_userdata( $uid ) : false;
					$logins[ $uid ] = $user ? (string) $user->user_login : ( $uid > 0 ? '#' . $uid : '' );
				}
				$aid     = (int) $row['agent_id'];
				$lines[] = implode(
					',',
					array_map(
						[ self::class, 'csv_cell' ],
						[
							YSAdminMenu::local_time( $row['created_at'] ),
							(string) $row['ip'],
							(string) (int) $row['duration_ms'],
							(string) $aid,
							$agents[ $aid ] ?? '',
							$logins[ $uid ],
							'' !== (string) $row['ability'] ? YSAbilityPolicy::tool_name( (string) $row['ability'] ) : '',
							$labels[ (string) $row['result'] ] ?? (string) $row['result'],
							(string) $row['error_code'],
							(int) $row['approval_id'] > 0 ? '#' . (int) $row['approval_id'] : '',
							(string) $row['message'],
						]
					)
				);
				if ( count( $lines ) > self::CSV_MAX ) {
					break 2;
				}
			}
			if ( count( $rows ) < $batch ) {
				break;
			}
		}
		return "\xEF\xBB\xBF" . implode( "\r\n", $lines ) . "\r\n";
	}

	/** admin-post：下載使用紀錄 CSV（nonce＋看得到主控台）。 */
	public static function export_csv(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- 下一行驗 nonce
		$nonce = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$query = wp_unslash( $_GET );
		// phpcs:enable
		if ( ! wp_verify_nonce( $nonce, self::CSV_NONCE ) ) {
			wp_die( esc_html__( '頁面已過期，請回主控台重新整理後再匯出。', 'ys-mcp' ), 403 );
		}
		$me = get_current_user_id();
		if ( ! YSConsoleAccess::can_view( $me ) ) {
			wp_die( esc_html__( '權限不足。', 'ys-mcp' ), 403 );
		}
		$body = self::csv( self::audit_filters( is_array( $query ) ? $query : [] ), $me );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="ys-mcp-usage-' . gmdate( 'Ymd-His' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV 下載，每格已在 csv_cell 處理
		exit;
	}
}
