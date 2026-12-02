<?php
/**
 * YS MCP 自我測試：「連線 AI 助理 → 我的連線」改成按鈕＋彈窗（0.4.0-beta.1 後台）
 *
 * 用法（DEV）：wp eval-file <外掛或原始碼目錄>/tests/selftest-connect-ui.php
 *
 * 1 建立連線一次送出名稱＋用戶端＋權限（ys_mcp_connect_agent_create）：
 *   金鑰用戶端（claude-code、cursor、other，沒帶 client 的舊呼叫也算）產生金鑰、回各用戶端設定範例（都帶這把金鑰）；
 *   OAuth 用戶端（chatgpt、claude）不產生金鑰（key_hash、key_prefix、key_created_at 都空）、照樣出現在授權頁的代理清單；
 *   權限只收可以勾的工具（上限外的拒收、回報數量），核准規則「只有管理員能核准」時破壞性工具存成要核准；寫建立與授權兩筆稽核。
 * 2 編輯（ys_mcp_connect_agent_update）：沒帶 with_grants 時不動授權；帶 with_grants=1 才換授權；不能改別人的連線（403）；
 *   nonce 錯、帳號不在存取政策：403。
 * 3 不用金鑰的連線可以「產生金鑰」（agent_rotate），回應帶設定範例；系統設定後台的建立、重新產生金鑰也回設定範例。
 * 4 畫面：我的連線沒有內嵌建立表單、有「建立連線」按鈕與彈窗（role=dialog、aria-modal）；每列有編輯鈕，編輯資料不含金鑰；
 *   權限元件：上限外的工具停用並寫原因、分組全選有 aria-label、有預設組合、「全部」、「全部取消」；不用金鑰的連線顯示「不用金鑰」；
 *   頁面原始碼不含這次拿到的任何金鑰。單一連線頁（不用金鑰）顯示「產生金鑰」。
 * 5 連線說明：依用戶端分頁（ChatGPT、Claude、Codex、Cursor、其他；Codex 1.0.0 加），各頁只放那一家的內容；動態註冊關閉或回呼主機清單不含
 *   chatgpt.com 時有提醒並寫出設定位置；說明圖片在外掛裡、有 alt、單張小於 150KB。
 *
 * 自己建立、自己清理（finally）：使用者 ysmcp03-cui- 開頭；名稱 ysmcp03-cui- 開頭的代理（連同授權、核准單、OAuth 權杖、稽核列）；
 * 設定表 access_policy、approval_rules、policy_version、oauth_dcr_enabled、oauth_redirect_hosts 先備份原始列，結束時逐列還原。
 * 金鑰只留在記憶體裡做比對，不印出來。每項印 PASS／FAIL；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminAjax;
use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConnectAjax;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSAuthorizeEndpoint;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Server\YSMcpController;

require_once ABSPATH . 'wp-admin/includes/user.php';

$cui_fail  = 0;
$cui_pass  = 0;
$cui_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$cui_fail, &$cui_pass ): void {
	if ( $ok ) {
		++$cui_pass;
		echo "PASS  {$label}\n";
	} else {
		++$cui_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? "  ({$extra})" : '' ) . "\n";
	}
};

global $wpdb;
$cui_settings = YSTableMaker::table( 'settings' );
$cui_audit    = YSTableMaker::table( 'audit' );
$cui_keys     = [ 'access_policy', 'approval_rules', 'policy_version', 'oauth_dcr_enabled', 'oauth_redirect_hosts' ];
$cui_backup   = [];
foreach ( $cui_keys as $cui_k ) {
	$cui_backup[ $cui_k ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$cui_settings} WHERE setting_key = %s", $cui_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
$cui_users   = [];
$cui_agents  = [];
$cui_secrets = [];
$cui_prev    = get_current_user_id();
$cui_get     = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

$cui_mkuser = static function ( string $login, string $role ) use ( &$cui_users ): int {
	$existing = get_user_by( 'login', $login );
	if ( $existing ) {
		wp_delete_user( (int) $existing->ID );
	}
	$id = wp_insert_user(
		[
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 32, true, true ),
			'user_email' => $login . '@example.invalid',
			'role'       => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		echo 'FAIL  建立測試帳號 ' . $login . '：' . $id->get_error_message() . "\n";
		exit( 1 );
	}
	$cui_users[] = (int) $id;
	return (int) $id;
};

// 呼叫 admin-ajax handler：攔下 wp_die、收回 JSON。
$cui_die  = static function () {
	return static function () {
		throw new \RuntimeException( 'ys-cui-die' );
	};
};
$cui_ajax = static function ( string $class, string $method, array $post, int $as, string $nonce_action, bool $bad_nonce = false ) use ( $cui_die, &$cui_secrets, &$cui_agents ): array {
	wp_set_current_user( $as );
	$_POST    = $post + [ 'nonce' => $bad_nonce ? 'ysmcp03-bad' : wp_create_nonce( $nonce_action ) ];
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $cui_die, PHP_INT_MAX );
	ob_start();
	try {
		$class::$method();
	} catch ( \RuntimeException $e ) {
		unset( $e );
	} finally {
		$out = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
		remove_filter( 'wp_die_ajax_handler', $cui_die, PHP_INT_MAX );
		$_POST    = [];
		$_REQUEST = [];
	}
	$json = json_decode( $out, true );
	$json = is_array( $json ) ? $json : [ 'success' => null ];
	if ( ! empty( $json['data']['key'] ) ) {
		$cui_secrets[] = (string) $json['data']['key'];
	}
	if ( ! empty( $json['data']['agent_id'] ) ) {
		$cui_agents[] = (int) $json['data']['agent_id'];
	}
	return $json;
};
$cui_connect = static function ( string $method, array $post, int $as, bool $bad_nonce = false ) use ( $cui_ajax ): array {
	return $cui_ajax( YSConnectAjax::class, $method, $post, $as, YSConnectPage::NONCE_ACTION, $bad_nonce );
};
$cui_admin = static function ( string $method, array $post, int $as ) use ( $cui_ajax ): array {
	return $cui_ajax( YSAdminAjax::class, $method, $post, $as, YSAdminMenu::NONCE_ACTION );
};
$cui_msg = static function ( array $r ): string {
	return (string) ( $r['data']['message'] ?? '' );
};
$cui_last = static function ( int $agent_id, string $code ) use ( $cui_audit ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$cui_audit} WHERE agent_id = %d AND error_code = %s ORDER BY id DESC LIMIT 1", $agent_id, $code ), ARRAY_A ); // phpcs:ignore WordPress.DB
	return is_array( $row ) ? $row : null;
};
// 設定範例都帶這把金鑰與端點。
$cui_snips_ok = static function ( $snips, string $key ): bool {
	if ( ! is_array( $snips ) || '' === $key ) {
		return false;
	}
	foreach ( [ 'claude-code', 'cursor', 'vscode', 'generic' ] as $name ) {
		$text = (string) ( $snips[ $name ] ?? '' );
		if ( false === strpos( $text, $key ) || false === strpos( $text, YSMcpController::endpoint_url() ) ) {
			return false;
		}
	}
	foreach ( [ 'cursor', 'vscode', 'generic' ] as $name ) {
		if ( ! is_array( json_decode( (string) $snips[ $name ], true ) ) ) {
			return false;
		}
	}
	return true;
};
// 畫面：用 DOM 讀（data-* 屬性與文字）。
$cui_dom = static function ( string $html ): \DOMXPath {
	$dom = new \DOMDocument();
	libxml_use_internal_errors( true );
	$dom->loadHTML( '<?xml encoding="UTF-8"><div id="cui-root">' . $html . '</div>' );
	libxml_clear_errors();
	return new \DOMXPath( $dom );
};
$cui_render = static function ( string $tab, array $args, int $as ): string {
	wp_set_current_user( $as );
	$_GET = [ 'page' => YSConnectPage::PAGE_SLUG, 'tab' => $tab ] + $args;
	ob_start();
	try {
		YSConnectPage::render();
	} finally {
		$html = (string) ob_get_clean();
	}
	return $html;
};
$cui_settings_set = static function ( string $key, $value ): void {
	YSSettings::set( $key, $value );
	YSSettings::flush_cache();
};

$cui_ability = static function ( string $name ): bool {
	return function_exists( 'wp_get_ability' ) && wp_get_ability( $name ) instanceof \WP_Ability;
};

try {
	$cui_adm = $cui_mkuser( 'ysmcp03-cui-adm', 'administrator' );
	$cui_ed  = $cui_mkuser( 'ysmcp03-cui-ed', 'editor' );
	$cui_ed2 = $cui_mkuser( 'ysmcp03-cui-ed2', 'editor' );
	$cui_au  = $cui_mkuser( 'ysmcp03-cui-au', 'author' ); // 不在存取政策
	YSAccessPolicy::save( [ 'roles' => [ 'administrator' => [ 'presets' => [ 'all' ], 'tools' => [] ], 'editor' => [ 'presets' => [ 'content' ], 'tools' => [] ] ], 'users' => [] ] );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF, 'editor' => YSApprovalRules::SELF ] );
	YSAccessPolicy::flush();

	$cui_tools_ok = $cui_ability( 'ys-mcp/posts-list' ) && $cui_ability( 'ys-mcp/post-get' ) && $cui_ability( 'ys-mcp/option-update' ) && $cui_ability( 'ys-mcp/post-trash' );
	$cui_check( '[0] 測試用到的工具都有註冊（posts-list、post-get、option-update、post-trash）', $cui_tools_ok );
	$cui_check( '[0] 前提：編輯的上限「內容編輯」不含 option-update、含 post-trash', ! isset( YSAccessPolicy::selectable_tools( $cui_ed )['ys-mcp/option-update'] ) && isset( YSAccessPolicy::selectable_tools( $cui_ed )['ys-mcp/post-trash'] ) );

	// ── 1. 建立：金鑰用戶端 ─────────────────────────────────────
	$cui_r  = $cui_connect(
		'agent_create',
		[
			'client'      => 'claude-code',
			'name'        => 'ysmcp03-cui-key',
			'description' => 'ysmcp03 金鑰用戶端',
			'grants'      => [ 'ys-mcp/posts-list' => 1, 'ys-mcp/post-get' => 1, 'ys-mcp/option-update' => 1 ],
			'modes'       => [ 'ys-mcp/posts-list' => 'auto', 'ys-mcp/post-get' => 'approval', 'ys-mcp/option-update' => 'auto' ],
		],
		$cui_ed
	);
	$cui_k1  = (int) ( $cui_r['data']['agent_id'] ?? 0 );
	$cui_key = (string) ( $cui_r['data']['key'] ?? '' );
	$cui_check( '[1] 金鑰用戶端：建立成功、回金鑰（ysmcp_ 開頭）', true === ( $cui_r['success'] ?? null ) && $cui_k1 > 0 && 0 === strpos( $cui_key, 'ysmcp_' ), $cui_msg( $cui_r ) );
	$cui_check( '[1] 金鑰用戶端：回應標出 client＝claude-code、auth＝key', 'claude-code' === ( $cui_r['data']['client'] ?? '' ) && 'key' === ( $cui_r['data']['auth'] ?? '' ) );
	$cui_check( '[1] 金鑰用戶端：設定範例（Claude Code 指令、Cursor、VS Code、通用 JSON）都帶這把金鑰與端點', $cui_snips_ok( $cui_r['data']['snippets'] ?? null, $cui_key ) );
	$cui_g1 = YSGrantRepository::for_agent( $cui_k1 );
	$cui_check( '[1] 權限一起存：posts-list 自動、post-get 要核准；上限外的 option-update 沒存', [ 'ys-mcp/post-get' => 'approval', 'ys-mcp/posts-list' => 'auto' ] == $cui_g1, wp_json_encode( $cui_g1 ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	$cui_check( '[1] 回應寫出拒收數量（1 個超出上限）', false !== strpos( $cui_msg( $cui_r ), '1 個工具' ), $cui_msg( $cui_r ) );
	$cui_check( '[1] 稽核：agent_created 與 agent_grants_changed 都有，操作者＝本人', null !== $cui_last( $cui_k1, 'agent_created' ) && null !== $cui_last( $cui_k1, 'agent_grants_changed' ) && $cui_ed === (int) ( $cui_last( $cui_k1, 'agent_grants_changed' )['user_id'] ?? 0 ) );

	// ── 1. 建立：OAuth 用戶端（不產生金鑰）──────────────────────
	$cui_r  = $cui_connect(
		'agent_create',
		[
			'client' => 'chatgpt',
			'name'   => 'ysmcp03-cui-gpt',
			'grants' => [ 'ys-mcp/posts-list' => 1 ],
			'modes'  => [ 'ys-mcp/posts-list' => 'auto' ],
		],
		$cui_ed
	);
	$cui_o1  = (int) ( $cui_r['data']['agent_id'] ?? 0 );
	$cui_row = $cui_o1 ? YSAgentRepository::find( $cui_o1 ) : null;
	$cui_check( '[1] OAuth 用戶端（ChatGPT）：建立成功、回應沒有金鑰、auth＝oauth', true === ( $cui_r['success'] ?? null ) && $cui_o1 > 0 && '' === (string) ( $cui_r['data']['key'] ?? '' ) && 'oauth' === ( $cui_r['data']['auth'] ?? '' ), $cui_msg( $cui_r ) );
	$cui_check( '[1] OAuth 用戶端：資料表 key_hash、key_created_at 是 NULL、key_prefix 空', is_array( $cui_row ) && null === $cui_row['key_hash'] && null === $cui_row['key_created_at'] && '' === (string) $cui_row['key_prefix'], is_array( $cui_row ) ? wp_json_encode( [ $cui_row['key_hash'], $cui_row['key_prefix'], $cui_row['key_created_at'] ] ) : 'no row' );
	$cui_check( '[1] OAuth 用戶端：出現在授權頁的代理清單（agents_for）', isset( YSAuthorizeEndpoint::agents_for( $cui_ed )[ $cui_o1 ] ) );
	$cui_check( '[1] OAuth 用戶端：權限照樣存', [ 'ys-mcp/posts-list' => 'auto' ] === YSGrantRepository::for_agent( $cui_o1 ) );
	$cui_check( '[1] OAuth 用戶端：回應提醒授權時選這個連線名稱', false !== strpos( $cui_msg( $cui_r ), 'ysmcp03-cui-gpt' ), $cui_msg( $cui_r ) );
	$cui_r  = $cui_connect( 'agent_create', [ 'client' => 'claude', 'name' => 'ysmcp03-cui-claude' ], $cui_ed );
	$cui_check( '[1] OAuth 用戶端（claude.ai／Desktop）：一樣不產生金鑰', true === ( $cui_r['success'] ?? null ) && '' === (string) ( $cui_r['data']['key'] ?? '' ) );

	// 沒帶 client 的舊呼叫：照舊產生金鑰。
	$cui_r = $cui_connect( 'agent_create', [ 'name' => 'ysmcp03-cui-legacy' ], $cui_ed );
	$cui_check( '[1] 沒帶 client（舊呼叫）：照舊產生金鑰', true === ( $cui_r['success'] ?? null ) && 0 === strpos( (string) ( $cui_r['data']['key'] ?? '' ), 'ysmcp_' ) );

	// 核准規則「只有管理員能核准」：破壞性工具存成要核准。
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF, 'editor' => YSApprovalRules::ADMIN ] );
	$cui_r  = $cui_connect( 'agent_create', [ 'client' => 'cursor', 'name' => 'ysmcp03-cui-lock', 'grants' => [ 'ys-mcp/post-trash' => 1 ], 'modes' => [ 'ys-mcp/post-trash' => 'auto' ] ], $cui_ed );
	$cui_l1 = (int) ( $cui_r['data']['agent_id'] ?? 0 );
	$cui_check( '[1] 只有管理員能核准：破壞性工具送「自動」也存成要核准', [ 'ys-mcp/post-trash' => 'approval' ] === YSGrantRepository::for_agent( $cui_l1 ), wp_json_encode( YSGrantRepository::for_agent( $cui_l1 ) ) );
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF, 'editor' => YSApprovalRules::SELF ] );

	// 403：nonce 錯、帳號不在存取政策。
	$cui_n = count( YSConnectPage::own_agents( $cui_ed ) );
	$cui_r = $cui_connect( 'agent_create', [ 'client' => 'claude-code', 'name' => 'ysmcp03-cui-badnonce' ], $cui_ed, true );
	$cui_check( '[1] nonce 錯：失敗、沒有建立', false === ( $cui_r['success'] ?? null ) && count( YSConnectPage::own_agents( $cui_ed ) ) === $cui_n );
	$cui_r = $cui_connect( 'agent_create', [ 'client' => 'claude-code', 'name' => 'ysmcp03-cui-author' ], $cui_au );
	$cui_check( '[1] 帳號不在存取政策：失敗、沒有建立', false === ( $cui_r['success'] ?? null ) && [] === YSConnectPage::own_agents( $cui_au ) );

	// ── 2. 編輯 ─────────────────────────────────────────────────
	$cui_r = $cui_connect( 'agent_update', [ 'agent_id' => $cui_k1, 'name' => 'ysmcp03-cui-key2', 'description' => 'ysmcp03 改說明', 'grants' => [ 'ys-mcp/post-trash' => 1 ] ], $cui_ed );
	$cui_check( '[2] 沒帶 with_grants：改了名稱、授權不動', true === ( $cui_r['success'] ?? null ) && 'ysmcp03-cui-key2' === ( YSAgentRepository::find( $cui_k1 )['name'] ?? '' ) && $cui_g1 == YSGrantRepository::for_agent( $cui_k1 ), wp_json_encode( YSGrantRepository::for_agent( $cui_k1 ) ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	$cui_r = $cui_connect(
		'agent_update',
		[
			'agent_id'    => $cui_k1,
			'name'        => 'ysmcp03-cui-key2',
			'description' => 'ysmcp03 改說明',
			'with_grants' => 1,
			'grants'      => [ 'ys-mcp/post-trash' => 1, 'ys-mcp/posts-list' => 1, 'ys-mcp/option-update' => 1 ],
			'modes'       => [ 'ys-mcp/post-trash' => 'approval', 'ys-mcp/posts-list' => 'approval', 'ys-mcp/option-update' => 'auto' ],
		],
		$cui_ed
	);
	$cui_g2 = YSGrantRepository::for_agent( $cui_k1 );
	$cui_check( '[2] 帶 with_grants=1：授權換成這次勾的（post-get 拿掉、post-trash 加入、上限外的不收）', [ 'ys-mcp/post-trash' => 'approval', 'ys-mcp/posts-list' => 'approval' ] == $cui_g2, wp_json_encode( $cui_g2 ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	$cui_check( '[2] 帶 with_grants=1：寫授權稽核、回應有拒收數量', null !== $cui_last( $cui_k1, 'agent_grants_changed' ) && false !== strpos( (string) ( $cui_last( $cui_k1, 'agent_grants_changed' )['message'] ?? '' ), 'post-trash' ) && false !== strpos( $cui_msg( $cui_r ), '1 個工具' ), $cui_msg( $cui_r ) );
	$cui_r = $cui_connect( 'agent_update', [ 'agent_id' => $cui_k1, 'name' => 'ysmcp03-cui-hijack', 'with_grants' => 1, 'grants' => [ 'ys-mcp/posts-list' => 1 ] ], $cui_ed2 );
	$cui_check( '[2] 別人的連線：403、名稱與授權都沒變', false === ( $cui_r['success'] ?? null ) && 'ysmcp03-cui-key2' === ( YSAgentRepository::find( $cui_k1 )['name'] ?? '' ) && $cui_g2 == YSGrantRepository::for_agent( $cui_k1 ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
	$cui_r = $cui_connect( 'agent_update', [ 'agent_id' => $cui_k1, 'name' => 'ysmcp03-cui-nonce', 'with_grants' => 1 ], $cui_ed, true );
	$cui_check( '[2] nonce 錯：失敗、授權沒被清空', false === ( $cui_r['success'] ?? null ) && $cui_g2 == YSGrantRepository::for_agent( $cui_k1 ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual

	// ── 3. 產生金鑰、後台回設定範例 ─────────────────────────────
	$cui_r   = $cui_connect( 'agent_rotate', [ 'agent_id' => $cui_o1 ], $cui_ed );
	$cui_key2 = (string) ( $cui_r['data']['key'] ?? '' );
	$cui_check( '[3] 不用金鑰的連線按「產生金鑰」：成功、回設定範例', true === ( $cui_r['success'] ?? null ) && $cui_snips_ok( $cui_r['data']['snippets'] ?? null, $cui_key2 ) );
	$cui_check( '[3] 產生後 key_created_at 有值（列表改顯示金鑰前綴）', null !== ( YSAgentRepository::find( $cui_o1 )['key_created_at'] ?? null ) );
	$cui_r = $cui_admin( 'agent_create', [ 'name' => 'ysmcp03-cui-adm1', 'user_id' => $cui_ed ], $cui_adm );
	$cui_a1 = (int) ( $cui_r['data']['agent_id'] ?? 0 );
	$cui_check( '[3] 系統設定建立代理：回設定範例', true === ( $cui_r['success'] ?? null ) && $cui_snips_ok( $cui_r['data']['snippets'] ?? null, (string) ( $cui_r['data']['key'] ?? '' ) ) );
	$cui_r = $cui_admin( 'agent_rotate', [ 'agent_id' => $cui_a1 ], $cui_adm );
	$cui_check( '[3] 系統設定重新產生金鑰：回設定範例', true === ( $cui_r['success'] ?? null ) && $cui_snips_ok( $cui_r['data']['snippets'] ?? null, (string) ( $cui_r['data']['key'] ?? '' ) ) );

	// ── 4. 畫面：我的連線 ───────────────────────────────────────
	// 再建一個 OAuth 連線（不用金鑰）給列表看。
	$cui_r  = $cui_connect( 'agent_create', [ 'client' => 'chatgpt', 'name' => 'ysmcp03-cui-gpt2' ], $cui_ed );
	$cui_o2 = (int) ( $cui_r['data']['agent_id'] ?? 0 );
	$cui_html = $cui_render( 'connections', [], $cui_ed );
	$cui_x    = $cui_dom( $cui_html );
	$cui_check( '[4] 列表下方沒有內嵌建立表單', false === strpos( $cui_html, 'data-ys-mcp-form="ys_mcp_connect_agent_create"' ) );
	$cui_open = $cui_x->query( '//button[@data-ys-mcp-open="connect"]' );
	$cui_check( '[4] 有「建立連線」按鈕', $cui_open->length > 0 && false !== strpos( $cui_open->item( 0 )->textContent, '建立連線' ) );
	$cui_modal = $cui_x->query( '//*[@data-ys-mcp-modal="connect"]' );
	$cui_dialog = $cui_x->query( '//*[@data-ys-mcp-modal="connect"]//*[@role="dialog" and @aria-modal="true" and @aria-labelledby]' );
	$cui_check( '[4] 有建立彈窗（中央 .ysca-modal、role=dialog、aria-modal、預設隱藏）', 1 === $cui_modal->length && $cui_modal->item( 0 )->hasAttribute( 'hidden' ) && 1 === $cui_dialog->length && false !== strpos( (string) $cui_dialog->item( 0 )->getAttribute( 'class' ), 'ysca-modal' ) );
	$cui_clients = [];
	foreach ( $cui_x->query( '//*[@data-ys-mcp-modal="connect"]//input[@name="client"]' ) as $cui_node ) {
		$cui_clients[] = $cui_node->getAttribute( 'value' );
	}
	// 1.0.0：加 codex（Codex 桌面版 App 與 CLI，OAuth），放在 claude-code 與 cursor 之間（selftest-100 [1]、[5]）。
	$cui_check( '[4] 彈窗第一步先選 AI 用戶端（chatgpt、claude、claude-code、codex、cursor、other）', [ 'chatgpt', 'claude', 'claude-code', 'codex', 'cursor', 'other' ] === $cui_clients, implode( ',', $cui_clients ) );
	$cui_edits = $cui_x->query( '//button[@data-ys-mcp-edit]' );
	$cui_edit_ok = $cui_edits->length >= 3;
	$cui_edit_ids = [];
	foreach ( $cui_edits as $cui_node ) {
		$cui_json = json_decode( $cui_node->getAttribute( 'data-ys-mcp-edit' ), true );
		if ( ! is_array( $cui_json ) || isset( $cui_json['key_hash'] ) || isset( $cui_json['key_prefix'] ) || ! isset( $cui_json['grants'], $cui_json['name'], $cui_json['id'] ) || '' === $cui_node->getAttribute( 'aria-label' ) ) {
			$cui_edit_ok = false;
		}
		$cui_edit_ids[] = (int) ( $cui_json['id'] ?? 0 );
	}
	$cui_check( '[4] 每列有「編輯」鈕（帶 aria-label）；編輯資料有名稱與授權、不含 key_hash／key_prefix', $cui_edit_ok && in_array( $cui_k1, $cui_edit_ids, true ), 'edits=' . $cui_edits->length );
	$cui_leak = 0;
	foreach ( $cui_secrets as $cui_secret ) {
		if ( '' !== $cui_secret && false !== strpos( $cui_html, $cui_secret ) ) {
			++$cui_leak;
		}
	}
	$cui_check( '[4] 頁面原始碼不含這次拿到的任何金鑰（比對 ' . count( $cui_secrets ) . ' 把）', 0 === $cui_leak && count( $cui_secrets ) >= 4, 'leak=' . $cui_leak );
	$cui_row_o2 = $cui_x->query( '//tr[@data-ys-mcp-agent-row="' . $cui_o2 . '"]' );
	$cui_check( '[4] 不用金鑰的連線：列表顯示「不用金鑰」、動作是「產生金鑰」', 1 === $cui_row_o2->length && false !== strpos( $cui_row_o2->item( 0 )->textContent, '不用金鑰' ) && false !== strpos( $cui_row_o2->item( 0 )->textContent, '產生金鑰' ) && false === strpos( $cui_row_o2->item( 0 )->textContent, '重新產生金鑰' ) );
	// 權限元件（在彈窗裡）。
	$cui_picker = '//*[@data-ys-mcp-modal="connect"]//*[@data-ys-mcp-grant-picker]';
	$cui_check( '[4] 彈窗裡有共用權限元件', 1 === $cui_x->query( $cui_picker )->length );
	$cui_beyond = $cui_x->query( $cui_picker . '//tr[@data-ys-mcp-ability="ys-mcp/option-update"]' );
	$cui_check(
		'[4] 上限外的工具（option-update）列出來但停用，寫原因「超出你的權限上限」',
		1 === $cui_beyond->length
			&& 1 === $cui_x->query( './/input[@data-ys-mcp-grant and @disabled]', $cui_beyond->item( 0 ) )->length
			&& false !== strpos( $cui_beyond->item( 0 )->textContent, '超出你的權限上限' )
	);
	$cui_ok_row = $cui_x->query( $cui_picker . '//tr[@data-ys-mcp-ability="ys-mcp/posts-list"]//input[@data-ys-mcp-grant and not(@disabled)]' );
	$cui_check( '[4] 上限內的工具（posts-list）可以勾', 1 === $cui_ok_row->length );
	$cui_trash = $cui_x->query( $cui_picker . '//tr[@data-ys-mcp-ability="ys-mcp/post-trash"]' );
	$cui_check( '[4] 每列帶預設模式（破壞性 post-trash＝approval）與所屬預設組合', 1 === $cui_trash->length && 'approval' === $cui_trash->item( 0 )->getAttribute( 'data-ys-mcp-default' ) && false !== strpos( $cui_trash->item( 0 )->getAttribute( 'data-ys-mcp-presets' ), 'content' ) );
	$cui_alls = $cui_x->query( $cui_picker . '//input[@data-ys-mcp-group-all]' );
	$cui_all_ok = $cui_alls->length > 0;
	foreach ( $cui_alls as $cui_node ) {
		if ( 0 !== strpos( $cui_node->getAttribute( 'aria-label' ), '全選 ' ) || 'checkbox' !== $cui_node->getAttribute( 'type' ) ) {
			$cui_all_ok = false;
		}
		// 全選勾選框在 details 外面（分組收起來也能勾）。
		if ( 'details' === strtolower( $cui_node->parentNode->nodeName ) || 'summary' === strtolower( $cui_node->parentNode->nodeName ) ) {
			$cui_all_ok = false;
		}
	}
	$cui_check( '[4] 每個分組有「全選」勾選框（aria-label「全選 分類名」、放在折疊框外）', $cui_all_ok, 'groups=' . $cui_alls->length );
	$cui_check( '[4] 有「全部」「全部取消」與預設組合按鈕、選取摘要（role=status）', 1 === $cui_x->query( $cui_picker . '//button[@data-ys-mcp-grant-all]' )->length && 1 === $cui_x->query( $cui_picker . '//button[@data-ys-mcp-grant-none]' )->length && $cui_x->query( $cui_picker . '//button[@data-ys-mcp-grant-preset="read"]' )->length > 0 && 0 === $cui_x->query( $cui_picker . '//button[@data-ys-mcp-grant-preset="all"]' )->length && 1 === $cui_x->query( $cui_picker . '//*[@data-ys-mcp-grant-summary and @role="status"]' )->length );
	$cui_check( '[4] 金鑰顯示彈窗（重新產生金鑰用）在頁面上、預設隱藏、金鑰欄位是空的預留字', 1 === $cui_x->query( '//*[@data-ys-mcp-modal="key" and @hidden]' )->length && 0 === preg_match( '/ysmcp_[A-Za-z0-9]{20,}/', $cui_html ) );
	// 單一連線頁：不用金鑰的顯示「產生金鑰」。
	$cui_detail = $cui_render( 'connections', [ 'agent' => $cui_o2 ], $cui_ed );
	$cui_check( '[4] 單一連線頁（不用金鑰）：寫「不用金鑰（OAuth）」、按鈕是「產生金鑰」', false !== strpos( $cui_detail, '不用金鑰（OAuth）' ) && false !== strpos( $cui_detail, '>產生金鑰<' ) && false === strpos( $cui_detail, '>重新產生金鑰<' ) );
	$cui_dx = $cui_dom( $cui_detail );
	$cui_check( '[4] 單一連線頁的授權表也是共用元件（分組全選、全部、全部取消）', $cui_dx->query( '//form//*[@data-ys-mcp-grant-picker]//input[@data-ys-mcp-group-all]' )->length > 0 && 1 === $cui_dx->query( '//form//*[@data-ys-mcp-grant-picker]//button[@data-ys-mcp-grant-all]' )->length );
	// 系統設定的代理頁也套用。
	wp_set_current_user( $cui_adm );
	ob_start();
	YSAdminMenu::include_template( 'partials/agent-detail.php', YSAdminMenu::agent_detail_data( (array) YSAgentRepository::find( $cui_a1 ), 'admin' ) );
	$cui_adm_html = (string) ob_get_clean();
	$cui_ax       = $cui_dom( $cui_adm_html );
	$cui_check( '[4] 系統設定「全站連線」代理頁的授權表套用同一個元件', $cui_ax->query( '//*[@data-ys-mcp-grant-picker]//input[@data-ys-mcp-group-all]' )->length > 0 && 1 === $cui_ax->query( '//*[@data-ys-mcp-grant-picker]//button[@data-ys-mcp-grant-none]' )->length );
	$cui_check( '[4] 系統設定代理頁有金鑰顯示彈窗（重新產生金鑰用），沒有舊的金鑰框', 1 === $cui_ax->query( '//*[@data-ys-mcp-modal="key"]' )->length && false === strpos( $cui_adm_html, 'data-ys-mcp-keybox' ) );

	// ── 5. 連線說明 ─────────────────────────────────────────────
	$cui_settings_set( 'oauth_dcr_enabled', 1 );
	$cui_settings_set( 'oauth_redirect_hosts', '' );
	$cui_guide = $cui_render( 'guide', [], $cui_ed );
	$cui_gx    = $cui_dom( $cui_guide );
	$cui_panel = static function ( \DOMXPath $x, string $name ): string {
		$nodes = $x->query( '//*[@data-ys-mcp-guide-panel="' . $name . '"]' );
		return 1 === $nodes->length ? (string) $nodes->item( 0 )->ownerDocument->saveHTML( $nodes->item( 0 ) ) : '';
	};
	$cui_tabs = [];
	foreach ( $cui_gx->query( '//*[@data-ys-mcp-guide-tabs]//button[@role="tab"]' ) as $cui_node ) {
		$cui_tabs[] = $cui_node->getAttribute( 'data-ys-mcp-guide-tab' );
	}
	$cui_check( '[5] 連線說明依用戶端分頁：chatgpt、claude、codex、cursor、other（role=tab）', [ 'chatgpt', 'claude', 'codex', 'cursor', 'other' ] === $cui_tabs, implode( ',', $cui_tabs ) );
	$cui_p_gpt    = $cui_panel( $cui_gx, 'chatgpt' );
	$cui_p_claude = $cui_panel( $cui_gx, 'claude' );
	$cui_p_codex  = $cui_panel( $cui_gx, 'codex' );
	$cui_p_cursor = $cui_panel( $cui_gx, 'cursor' );
	$cui_p_other  = $cui_panel( $cui_gx, 'other' );
	$cui_endpoint = YSMcpController::endpoint_url();
	$cui_check( '[5] ChatGPT 分頁：新增自訂 MCP 伺服器、伺服器 URL＋端點、OAuth、「繼續」、方案說明連結', '' !== $cui_p_gpt && false !== strpos( $cui_p_gpt, '新增自訂 MCP 伺服器' ) && false !== strpos( $cui_p_gpt, '伺服器 URL' ) && false !== strpos( $cui_p_gpt, esc_html( $cui_endpoint ) ) && false !== strpos( $cui_p_gpt, 'OAuth' ) && false !== strpos( $cui_p_gpt, '繼續' ) && false !== strpos( $cui_p_gpt, 'https://help.openai.com/articles/12584461' ) && false !== strpos( $cui_p_gpt, '我的核准單' ) );
	$cui_check( '[5] ChatGPT 分頁沒有 Claude、Codex、Cursor、金鑰的內容', '' !== $cui_p_gpt && false === stripos( $cui_p_gpt, 'claude' ) && false === stripos( $cui_p_gpt, 'codex' ) && false === stripos( $cui_p_gpt, 'cursor' ) && false === strpos( $cui_p_gpt, 'Bearer' ) && false === strpos( $cui_p_gpt, 'ysmcp_' ) );
	$cui_check( '[5] Claude 分頁：claude.ai／Desktop（OAuth）與 Claude Code（金鑰）都有，沒有 ChatGPT、Codex、Cursor', '' !== $cui_p_claude && false !== strpos( $cui_p_claude, 'claude.ai' ) && false !== strpos( $cui_p_claude, 'Claude Desktop' ) && false !== strpos( $cui_p_claude, 'claude mcp add' ) && false === stripos( $cui_p_claude, 'chatgpt' ) && false === stripos( $cui_p_claude, 'codex' ) && false === stripos( $cui_p_claude, 'cursor' ) );
	$cui_check( '[5] Codex 分頁：codex mcp add／login、config.toml（OAuth）與金鑰段（bearer_token_env_var），沒有 Claude、Cursor', '' !== $cui_p_codex && false !== strpos( $cui_p_codex, 'codex mcp add' ) && false !== strpos( $cui_p_codex, 'codex mcp login' ) && false !== strpos( $cui_p_codex, 'config.toml' ) && false !== strpos( $cui_p_codex, 'bearer_token_env_var' ) && false === stripos( $cui_p_codex, 'claude' ) && false === stripos( $cui_p_codex, 'cursor' ) );
	$cui_check( '[5] Cursor 分頁：mcp.json、金鑰，沒有 ChatGPT、Claude、Codex', '' !== $cui_p_cursor && false !== strpos( $cui_p_cursor, 'mcp.json' ) && false !== strpos( $cui_p_cursor, 'Bearer' ) && false === stripos( $cui_p_cursor, 'chatgpt' ) && false === stripos( $cui_p_cursor, 'claude' ) && false === stripos( $cui_p_cursor, 'codex' ) );
	$cui_check( '[5] 其他分頁：通用 JSON、VS Code，沒有 ChatGPT、Claude、Codex、Cursor', '' !== $cui_p_other && false !== strpos( $cui_p_other, 'mcpServers' ) && false !== strpos( $cui_p_other, 'VS Code' ) && false === stripos( $cui_p_other, 'chatgpt' ) && false === stripos( $cui_p_other, 'claude' ) && false === stripos( $cui_p_other, 'codex' ) && false === stripos( $cui_p_other, 'cursor' ) );
	$cui_check( '[5] 動態註冊開著、回呼主機不限：沒有 OAuth 提醒', 0 === $cui_gx->query( '//*[@data-ys-mcp-oauth-warning]' )->length );
	$cui_imgs   = $cui_gx->query( '//*[@data-ys-mcp-guide-panel="chatgpt"]//img' );
	$cui_img_ok = 3 === $cui_imgs->length;
	foreach ( $cui_imgs as $cui_node ) {
		$cui_src  = (string) $cui_node->getAttribute( 'src' );
		$cui_file = YS_MCP_PLUGIN_DIR . ltrim( (string) wp_parse_url( str_replace( YS_MCP_PLUGIN_URL, '/', $cui_src ), PHP_URL_PATH ), '/' );
		if ( '' === trim( (string) $cui_node->getAttribute( 'alt' ) ) || 0 !== strpos( $cui_src, YS_MCP_PLUGIN_URL . 'assets/img/guide/' ) || ! is_file( $cui_file ) || filesize( $cui_file ) >= 150 * 1024 ) {
			$cui_img_ok = false;
			echo 'INFO  圖片 ' . $cui_src . ' alt=' . $cui_node->getAttribute( 'alt' ) . ' file=' . ( is_file( $cui_file ) ? filesize( $cui_file ) : 'missing' ) . "\n";
		}
	}
	$cui_check( '[5] ChatGPT 分頁有 3 張說明圖（外掛內 assets/img/guide/、有 alt、單張 <150KB）', $cui_img_ok, 'imgs=' . $cui_imgs->length );
	$cui_check( '[5] ChatGPT 圖下有「畫面可能更新」小字、「繼續」那步是醒目提示框', false !== strpos( $cui_p_gpt, 'ChatGPT 畫面可能更新，以實際畫面為準' ) && 1 <= $cui_gx->query( '//*[@data-ys-mcp-guide-panel="chatgpt"]//*[contains(@class,"ys-admin-note--warning") and contains(.,"繼續")]' )->length );
	$cui_check( '[5] ChatGPT 分頁有「怎麼確認連上了」（最後使用時間、列出可以用的工具）', false !== strpos( $cui_p_gpt, '怎麼確認連上了' ) && false !== strpos( $cui_p_gpt, '最後使用' ) );
	$cui_settings_set( 'oauth_dcr_enabled', 0 );
	$cui_gx2 = $cui_dom( $cui_render( 'guide', [], $cui_ed ) );
	$cui_w   = $cui_gx2->query( '//*[@data-ys-mcp-guide-panel="chatgpt"]//*[@data-ys-mcp-oauth-warning]' );
	$cui_check( '[5] 動態註冊關閉：ChatGPT 分頁有提醒並寫出設定位置', $cui_w->length > 0 && false !== strpos( $cui_w->item( 0 )->textContent, '允許 AI 客戶端自動登記' ) && false !== strpos( $cui_w->item( 0 )->textContent, 'OAuth 與進階設定' ) );
	$cui_check( '[5] 動態註冊關閉：Claude 分頁的 claude.ai 段也有提醒', $cui_gx2->query( '//*[@data-ys-mcp-guide-panel="claude"]//*[@data-ys-mcp-oauth-warning]' )->length > 0 );
	$cui_settings_set( 'oauth_dcr_enabled', 1 );
	$cui_settings_set( 'oauth_redirect_hosts', "example.com\nclaude.ai" );
	$cui_gx3 = $cui_dom( $cui_render( 'guide', [], $cui_ed ) );
	$cui_w   = $cui_gx3->query( '//*[@data-ys-mcp-guide-panel="chatgpt"]//*[@data-ys-mcp-oauth-warning]' );
	$cui_check( '[5] 回呼主機清單沒有 chatgpt.com：ChatGPT 分頁提醒、Claude 分頁不提醒', $cui_w->length > 0 && false !== strpos( $cui_w->item( 0 )->textContent, 'chatgpt.com' ) && 0 === $cui_gx3->query( '//*[@data-ys-mcp-guide-panel="claude"]//*[@data-ys-mcp-oauth-warning]' )->length );
} finally {
	$_POST    = [];
	$_REQUEST = [];
	$_GET     = $cui_get;
	wp_set_current_user( $cui_prev );
	$cui_mine = array_values( array_unique( array_filter( array_map( 'intval', $cui_agents ) ) ) );
	foreach ( YSAgentRepository::all() as $cui_row ) {
		if ( 0 === strpos( (string) $cui_row['name'], 'ysmcp03-cui-' ) ) {
			$cui_mine[] = (int) $cui_row['id'];
		}
	}
	foreach ( array_unique( $cui_mine ) as $cui_id ) {
		$cui_row = YSAgentRepository::find( $cui_id );
		if ( $cui_row && 0 !== strpos( (string) $cui_row['name'], 'ysmcp03-cui-' ) ) {
			continue; // 不是這支測試的代理
		}
		if ( $cui_row ) {
			YSAgentRepository::revoke( $cui_id );
			YSAgentRepository::delete( $cui_id );
		}
		YSTokenRepository::delete_for_agent( $cui_id );
		$wpdb->delete( $cui_audit, [ 'agent_id' => $cui_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $cui_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	foreach ( array_unique( $cui_users ) as $cui_uid ) {
		$cui_u = get_userdata( $cui_uid );
		if ( $cui_u && 0 === strpos( (string) $cui_u->user_login, 'ysmcp03-cui-' ) ) {
			wp_delete_user( $cui_uid );
		}
		$wpdb->delete( $cui_audit, [ 'user_id' => $cui_uid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	foreach ( $cui_backup as $cui_k => $cui_row ) {
		$wpdb->delete( $cui_settings, [ 'setting_key' => $cui_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		if ( is_array( $cui_row ) ) {
			$wpdb->insert( $cui_settings, $cui_row ); // phpcs:ignore WordPress.DB
		}
	}
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
	$cui_secrets = [];
}

echo "\n{$cui_pass} passed, {$cui_fail} failed\n";
exit( $cui_fail > 0 ? 1 : 0 );
