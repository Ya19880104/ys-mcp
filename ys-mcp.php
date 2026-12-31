<?php
/**
 * Plugin Name: YS MCP
 * Plugin URI:  https://yangsheep.com.tw
 * Description: 站內 MCP 伺服器 — 讓 Claude、ChatGPT、Codex、Cursor 等 AI 客戶端透過代理金鑰或 OAuth 操作網站；預設什麼都不開，逐一授權工具、破壞性操作進核准佇列、每次呼叫寫稽核紀錄。
 * Version:     1.8.0
 * Author:      YANGSHEEP DESIGN
 * Author URI:  https://yangsheep.com.tw
 * License:     GPL-2.0-or-later
 * Text Domain: ys-mcp
 * Domain Path: /languages
 * Requires at least: 6.9
 * Requires PHP: 8.0
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

/* ──────────────────────────────────────────────
 * 常數定義
 * ────────────────────────────────────────────── */
define( 'YS_MCP_VERSION', '1.8.0' );
define( 'YS_MCP_PLUGIN_FILE', __FILE__ );
define( 'YS_MCP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'YS_MCP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'YS_MCP_BASENAME', plugin_basename( __FILE__ ) );
define( 'YS_MCP_REST_NAMESPACE', 'ys-mcp/v1' );

/* ──────────────────────────────────────────────
 * Hub Client（內嵌子外掛，自帶 PSR-4 autoloader 與初始化）
 * ────────────────────────────────────────────── */
$ys_mcp_hub = YS_MCP_PLUGIN_DIR . 'vendor/yangsheep/ys-plugin-hub-client/ys-plugin-hub-client.php';
if ( file_exists( $ys_mcp_hub ) ) {
	require_once $ys_mcp_hub;
}
unset( $ys_mcp_hub );

/* ──────────────────────────────────────────────
 * Fallback PSR-4 Autoloader（本外掛 src/，永遠註冊）
 * ────────────────────────────────────────────── */
spl_autoload_register( function ( $class ) {
	$prefix   = 'YangSheep\\MCP\\';
	$base_dir = YS_MCP_PLUGIN_DIR . 'src/';
	$len      = strlen( $prefix );

	if ( 0 !== strncmp( $prefix, $class, $len ) ) {
		return;
	}

	$relative = substr( $class, $len );
	$file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';

	if ( file_exists( $file ) ) {
		require_once $file;
	}
} );

/* ──────────────────────────────────────────────
 * 語言（1.8.0）：繁體中文、英文、日文
 * ────────────────────────────────────────────── */
\YangSheep\MCP\I18n\YSI18n::boot();

/* ──────────────────────────────────────────────
 * 啟用／停用
 * ────────────────────────────────────────────── */
register_activation_hook( __FILE__, [ \YangSheep\MCP\Database\YSTableMaker::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \YangSheep\MCP\Database\YSTableMaker::class, 'deactivate' ] );

/* ──────────────────────────────────────────────
 * 輸出防護：打到本外掛 REST 命名空間的請求，主檔載入時就開緩衝，
 * 回應前丟掉其他外掛印出的 notice／echo，回應只有 JSON。
 * ────────────────────────────────────────────── */
\YangSheep\MCP\Server\YSOutputGuard::maybe_start();
add_filter( 'rest_pre_serve_request', [ \YangSheep\MCP\Server\YSOutputGuard::class, 'discard_stray_output' ], 0, 4 );

/* ──────────────────────────────────────────────
 * Hub Client 註冊（priority 5，比主外掛早）
 * ────────────────────────────────────────────── */
add_action( 'plugins_loaded', function () {
	if ( class_exists( '\YangSheep\PluginHubClient\YSPluginHubClient' ) ) {
		\YangSheep\PluginHubClient\YSPluginHubClient::register( array(
			'slug'        => 'ys-mcp',
			'version'     => YS_MCP_VERSION,
			'plugin_file' => __FILE__,
			'name'        => 'YS MCP',
		) );
	}
}, 5 );

/* ──────────────────────────────────────────────
 * 資料表版本檢查（多站逐站在第一次載入時補建）
 * ────────────────────────────────────────────── */
add_action( 'plugins_loaded', [ \YangSheep\MCP\Database\YSTableMaker::class, 'maybe_upgrade' ], 12 );

/* ──────────────────────────────────────────────
 * MCP 端點（REST）
 * ────────────────────────────────────────────── */
add_action( 'rest_api_init', [ \YangSheep\MCP\Server\YSMcpController::class, 'register_routes' ] );
add_action( 'rest_api_init', [ \YangSheep\MCP\OAuth\YSOAuthRoutes::class, 'register' ] );
add_filter( 'rest_post_dispatch', [ \YangSheep\MCP\Server\YSMcpController::class, 'filter_response' ], 99, 3 );
add_filter( 'rest_pre_serve_request', [ \YangSheep\MCP\Server\YSMcpController::class, 'serve_empty_body' ], 10, 4 );
add_filter( 'rest_json_encode_options', [ \YangSheep\MCP\Server\YSMcpController::class, 'json_options' ], 10, 2 );
add_filter( 'rest_pre_dispatch', [ \YangSheep\MCP\Server\YSMcpController::class, 'pre_dispatch' ], 5, 3 );
// 1.2.0：單一入口模式（預設關）：擋其他 MCP 端點、MCP 代理與 Abilities API 的執行端點。
add_filter( 'rest_pre_dispatch', [ \YangSheep\MCP\Server\YSSingleEntry::class, 'pre_dispatch' ], 0, 3 );
add_filter( 'rest_dispatch_request', [ \YangSheep\MCP\Server\YSSingleEntry::class, 'dispatch_request' ], 0, 4 );

/* ──────────────────────────────────────────────
 * OAuth 2.1（claude.ai 連接器、ChatGPT）：探索文件、授權頁（admin-post，用登入 cookie）、
 * 使用者被刪或移出本站時撤銷他的權杖。註冊與 token 端點在上面的 rest_api_init。
 * ────────────────────────────────────────────── */
add_action( 'parse_request', [ \YangSheep\MCP\OAuth\YSDiscovery::class, 'maybe_serve' ], 0 );
add_action( 'admin_post_' . \YangSheep\MCP\OAuth\YSAuthorizeEndpoint::ACTION, [ \YangSheep\MCP\OAuth\YSAuthorizeEndpoint::class, 'handle' ] );
add_action( 'admin_post_nopriv_' . \YangSheep\MCP\OAuth\YSAuthorizeEndpoint::ACTION, [ \YangSheep\MCP\OAuth\YSAuthorizeEndpoint::class, 'handle' ] );
add_action( 'deleted_user', [ \YangSheep\MCP\OAuth\YSOAuthCleanup::class, 'on_user_deleted' ], 10, 1 );
add_action( 'remove_user_from_blog', [ \YangSheep\MCP\OAuth\YSOAuthCleanup::class, 'on_user_removed_from_blog' ], 10, 2 );

/* ──────────────────────────────────────────────
 * 帳號被刪或移出本站：名下代理一律停用、金鑰作廢、核准單關閉。
 * ────────────────────────────────────────────── */
add_action( 'deleted_user', [ \YangSheep\MCP\Agents\YSUserCleanup::class, 'on_user_deleted' ], 10, 1 );
add_action( 'remove_user_from_blog', [ \YangSheep\MCP\Agents\YSUserCleanup::class, 'on_user_removed_from_blog' ], 10, 2 );

/* ──────────────────────────────────────────────
 * 帳號改密碼：撤銷他的 OAuth 權杖、作廢他名下代理的金鑰（要重新產生）。
 * 登入時 WordPress 把舊格式雜湊重算（wp_set_password，密碼沒變）不算改密碼，見 YSPasswordWatcher::on_set_password。
 * ────────────────────────────────────────────── */
add_action( 'after_password_reset', [ \YangSheep\MCP\Agents\YSPasswordWatcher::class, 'on_after_password_reset' ], 10, 1 );
add_action( 'profile_update', [ \YangSheep\MCP\Agents\YSPasswordWatcher::class, 'on_profile_update' ], 10, 2 );
add_action( 'wp_set_password', [ \YangSheep\MCP\Agents\YSPasswordWatcher::class, 'on_set_password' ], 10, 3 );
add_action( 'ys_admin_menu_2fa_sessions_revoked', [ \YangSheep\MCP\Agents\YSPasswordWatcher::class, 'on_two_factor_sessions_revoked' ], 10, 1 );

/* ──────────────────────────────────────────────
 * 存取政策（0.2.0-beta.2）：ys_mcp_connect 依政策動態給（不寫進角色）；帳號被刪時拿掉他的個人設定。
 * 專用帳號（AI 助理）：不能登入、不提供應用程式密碼、不能重設密碼、XML-RPC 拒絕。
 * ────────────────────────────────────────────── */
add_filter( 'user_has_cap', [ \YangSheep\MCP\Policy\YSAccessPolicy::class, 'filter_user_has_cap' ], 10, 4 );
add_action( 'deleted_user', [ \YangSheep\MCP\Policy\YSAccessPolicy::class, 'forget_user' ], 20, 1 );
add_action( 'remove_user_from_blog', [ \YangSheep\MCP\Policy\YSAccessPolicy::class, 'on_user_removed_from_blog' ], 20, 2 );
// MCP 主控台（0.4.0-beta.1）：動態能力、刪帳號清設定；後台的選單、樣式、AJAX、CSV 匯出都在 YSConsolePage::boot()。
\YangSheep\MCP\Admin\YSConsolePage::boot();
add_filter( 'authenticate', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'block_login' ], 100, 3 );
add_filter( 'wp_is_application_passwords_available_for_user', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'app_passwords' ], 10, 2 );
add_filter( 'allow_password_reset', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'allow_password_reset' ], 10, 2 );
// 繞過 authenticate 的登入（一次性登入連結、SSO）也擋：不發 cookie、登入完成就登出、cookie 身分不成立、非 MCP 端點登出並 403、XML-RPC 拒絕。
// YS CART 後台迴路請求的工作階段帶標記（attach_session_information），只有它能通過。
add_filter( 'determine_current_user', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'strip_identity' ], PHP_INT_MAX, 1 );
add_action( 'init', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'enforce_session_block' ], 0 );
add_filter( 'send_auth_cookies', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'refuse_auth_cookies' ], PHP_INT_MAX, 6 );
add_action( 'wp_login', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'on_wp_login' ], 0, 2 );
add_action( 'xmlrpc_call', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'block_xmlrpc_call' ], 0, 3 );
add_filter( 'attach_session_information', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'mark_loopback_session' ], 10, 2 );
add_filter( 'ys_admin_menu_history_origin', [ \YangSheep\MCP\Agents\YSAssistantAccount::class, 'history_origin' ] );

/* ──────────────────────────────────────────────
 * 工具（WP Abilities）：類別與能力只在 Abilities API 要求時註冊
 * ────────────────────────────────────────────── */
add_action( 'wp_abilities_api_categories_init', [ \YangSheep\MCP\Tools\YSPackRegistry::class, 'register_categories' ] );
add_action( 'wp_abilities_api_init', [ \YangSheep\MCP\Tools\YSPackRegistry::class, 'register_abilities' ] );
// 核准單的人看得懂的預覽：本外掛工具包的 preview 回呼（第三方可在 priority 10 用同一個 filter 補自己的）。
add_filter( \YangSheep\MCP\Approvals\YSApprovalPreview::FILTER, [ \YangSheep\MCP\Tools\YSPackRegistry::class, 'approval_preview' ], 5, 4 );
// 1.4.0：JetEngine meta box 欄位提供者（JetEngine 有載入才掛上欄位層；不依賴工具包建構）。
add_action( 'plugins_loaded', [ \YangSheep\MCP\Tools\JetEngine\YSJetEnginePack::class, 'boot' ], 20 );
// 1.4.0：Elementor 官方 update-page-settings 的頁面設定也走資料來源規則（JetEngine listing 範本的連結與來源、頁面設定的動態標籤）。
add_filter( 'wp_register_ability_args', [ \YangSheep\MCP\Tools\Elementor\YSElementorListingSettings::class, 'ability_args' ], 10, 2 );

/* ──────────────────────────────────────────────
 * 自建模組註冊點 ys_mcp_register（0.3.0-beta.1）：wp_loaded 之後第一次需要模組資訊時收集（YSModuleRegistrations::collect）。
 * 主檔載入時就記下每個文章類型是哪個檔案註冊的（歸屬核對用）；wp_loaded 時清掉之前算的模組快取（那時還沒收集註冊）。
 * ys-product-builder 1.32.0 起自己用註冊點宣告內容模型（原本內附的轉接器已移除）。
 * ────────────────────────────────────────────── */
add_action( 'registered_post_type', [ \YangSheep\MCP\Tools\Modules\YSModuleOwnership::class, 'record_post_type' ], 0, 2 );
add_action(
	'wp_loaded',
	static function () {
		// 只清已經載入的類別（沒載入＝wp_loaded 之前沒算過，不用為了清快取多載入檔案）。清哪些由 reset_caches() 決定
		// （註冊收集結束時也呼叫同一組，sec030）。
		if ( class_exists( \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::class, false )
			|| class_exists( \YangSheep\MCP\Tools\Modules\YSModuleRegistry::class, false )
			|| class_exists( \YangSheep\MCP\Tools\Modules\YSModuleDetector::class, false )
			|| class_exists( \YangSheep\MCP\Tools\Core\YSPostTools::class, false )
			|| class_exists( \YangSheep\MCP\Tools\Content\YSContentModels::class, false ) ) {
			\YangSheep\MCP\Tools\Modules\YSModuleRegistrations::reset_caches();
		}
	},
	-1000
);

/* ──────────────────────────────────────────────
 * 預覽連結（preview-link-create）：前台帶權杖時讓草稿、待審、排程的文章免登入預覽（noindex、no-store）。
 * ────────────────────────────────────────────── */
\YangSheep\MCP\Tools\Core\YSPreviewLinks::register();

/* ──────────────────────────────────────────────
 * 自訂器防護（1.1.0）：YS MCP 的外觀草稿只能用 MCP 發布——自訂器不自動接上 YS 草稿、
 * 從預覽網址打開時不能發布或存檔（伺服器端拒收＋畫面提示）。
 * ────────────────────────────────────────────── */
\YangSheep\MCP\Tools\Customizer\YSCustomizerGuard::register();

/* ──────────────────────────────────────────────
 * 每日清理：稽核紀錄保留天數、過期核准單
 * ────────────────────────────────────────────── */
add_action( \YangSheep\MCP\Audit\YSAuditCleanup::CRON_HOOK, [ \YangSheep\MCP\Audit\YSAuditCleanup::class, 'run' ] );

/* ──────────────────────────────────────────────
 * 1.1.0 UpdraftPlus：只備份資料庫的工作在 WP-Cron 的行程裡跑；破壞性操作核准後先備份資料庫（YSPreBackup）
 * ────────────────────────────────────────────── */
add_action( \YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftJobs::CRON_HOOK, [ \YangSheep\MCP\Tools\UpdraftPlus\YSUpdraftJobs::class, 'run' ], 10, 1 );
add_action( \YangSheep\MCP\Approvals\YSApprovalRepository::APPROVED_ACTION, [ \YangSheep\MCP\Approvals\YSPreBackup::class, 'on_approved' ], 10, 1 );

/* ──────────────────────────────────────────────
 * 1.4.0 匯入背景工作（Action Scheduler 群組 ys-mcp-import）：檔案分段匯入、圖片下載、看門狗、每日清理
 * ────────────────────────────────────────────── */
\YangSheep\MCP\Import\YSImportJobs::boot();

/* ──────────────────────────────────────────────
 * 後台（YS 工具箱 → MCP 系統設定、頂層「連線 AI 助理」、頂層「MCP 主控台」、中央樣式、AJAX）
 * ────────────────────────────────────────────── */
if ( is_admin() ) {
	add_filter( 'ys_toolbox_plugins', [ \YangSheep\MCP\Admin\YSAdminMenu::class, 'register_toolbox_card' ] );
	add_action( 'admin_menu', [ \YangSheep\MCP\Admin\YSAdminMenu::class, 'register_menu' ], 26 );
	// 頂層「連線 AI 助理」：只有被存取政策允許的人看得到（1.4.3 起位置 2.1，控制台之後；主控台 2.2）。
	add_action( 'admin_menu', [ \YangSheep\MCP\Admin\YSConnectPage::class, 'register_menu' ], 26 );
	// 1.4.3：核准統一在 MCP 主控台；舊的核准佇列、主控台管理者的「我的核准單」網址轉過去。
	add_action( 'admin_init', [ \YangSheep\MCP\Admin\YSApprovalRoute::class, 'redirect_old_tabs' ] );
	add_action( 'admin_enqueue_scripts', [ \YangSheep\MCP\Admin\YSAdminUi::class, 'register_styles' ], 1 );
	add_action( 'admin_enqueue_scripts', [ \YangSheep\MCP\Admin\YSAdminMenu::class, 'enqueue_assets' ] );
	add_action( 'admin_enqueue_scripts', [ \YangSheep\MCP\Admin\YSConnectPage::class, 'enqueue_assets' ] );
	add_filter( 'admin_body_class', [ \YangSheep\MCP\Admin\YSAdminMenu::class, 'add_body_class' ] );
	// 自建模組的後台頁快照（v0.2 W3）：選單都註冊完之後，看各選單頁的回呼檔案屬於哪個外掛。
	add_action( 'admin_menu', [ \YangSheep\MCP\Tools\Modules\YSModuleRegistry::class, 'snapshot_admin_pages' ], PHP_INT_MAX );
	// 後台寫入一律走 admin-ajax（開發準則 §2.9），每個 handler 自己驗 nonce 與 manage_options。
	foreach ( \YangSheep\MCP\Admin\YSAdminAjax::ACTIONS as $ys_mcp_ajax_action => $ys_mcp_ajax_method ) {
		add_action( 'wp_ajax_' . $ys_mcp_ajax_action, [ \YangSheep\MCP\Admin\YSAdminAjax::class, $ys_mcp_ajax_method ] );
	}
	// 「連線 AI 助理」的寫入：nonce ys_mcp_connect＋仍被政策允許＋代理屬於自己（YSConnectAjax）。
	foreach ( \YangSheep\MCP\Admin\YSConnectAjax::ACTIONS as $ys_mcp_ajax_action => $ys_mcp_ajax_method ) {
		add_action( 'wp_ajax_' . $ys_mcp_ajax_action, [ \YangSheep\MCP\Admin\YSConnectAjax::class, $ys_mcp_ajax_method ] );
	}
	unset( $ys_mcp_ajax_action, $ys_mcp_ajax_method );
}

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( array $links ): array {
	if ( ! current_user_can( 'manage_options' ) ) {
		return $links;
	}
	$url = admin_url( 'admin.php?page=' . \YangSheep\MCP\Admin\YSAdminMenu::PAGE_SLUG );
	array_unshift(
		$links,
		'<a href="' . esc_url( $url ) . '">' . esc_html__( '設定', 'ys-mcp' ) . '</a>'
	);
	return $links;
} );

/* ──────────────────────────────────────────────
 * WP-CLI：wp ys-mcp …（建立代理、授權、核准、看稽核）
 * ────────────────────────────────────────────── */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'ys-mcp', \YangSheep\MCP\Cli\YSMcpCommand::class );
}
