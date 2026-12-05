<?php
/**
 * YS MCP 1.0.0 自我測試：「連線 AI 助理」加上 Codex（Codex 桌面版 App 與 Codex CLI，兩者共用 ~/.codex/config.toml）。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-100.php --user=<管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 建立連線第一步的選項：有 codex（OAuth、不用金鑰），順序 chatgpt、claude、claude-code、codex、cursor、other；
 *   從它們自己的伺服器連過來的（hosted，IP 白名單會擋）只有 chatgpt、claude。
 * 2 建立 Codex 連線：不產生金鑰、回 client＝codex／auth＝oauth、出現在授權頁的代理清單；之後按「產生金鑰」，
 *   回應的設定範例有 Codex 的環境變數指令（setx、export），而且帶這把金鑰。
 * 3 設定範例：環境變數名稱（YS_MCP_KEY_＋伺服器名稱）、setx／export、codex mcp add（OAuth 與金鑰）、codex mcp login、
 *   config.toml（OAuth 只有 url；金鑰用 bearer_token_env_var，金鑰本身不寫進檔案）；終端機指令裡的網址加雙引號（zsh 的 ?）；
 *   後台總覽的 OAuth 說明列出 Codex。
 * 4 連線說明：分頁 chatgpt、claude、codex、cursor、other；Codex 頁主寫 OAuth、另附金鑰段；寫出兩個 config.toml 路徑與「共用」；
 *   不寫桌面版 App 的按鈕名稱、附 OpenAI 說明連結；各頁互斥；動態註冊關閉、回呼主機清單沒有 127.0.0.1 時 Codex 頁有提醒。
 * 5 建立連線彈窗：codex 選項 data-ys-mcp-auth＝oauth、沒有 hosted；IP 白名單提醒改看 hosted；說明文字提到 Codex。
 * 6 JS：用戶端→教學分頁有 codex、金鑰視窗留 codex 分頁、IP 白名單提醒看 data-ys-mcp-hosted。
 * 7 OAuth 與其他文字：OAUTH_REDIRECTS 有 codex（127.0.0.1）；Codex 的本機回呼能登錄、是信任主機；
 *   同意頁、「產生金鑰」確認文字、工具箱卡片、頁首說明都提到 Codex。
 * V 版本 1.0.0（外掛標頭、常數、README）；CHANGELOG 最上面是 1.0.0；README 支援的 AI 有 Codex。
 * 自建資料一律 ysmcp03-100t- 前綴（帳號、連線）；設定表 access_policy、approval_rules、policy_version、oauth_dcr_enabled、
 * oauth_redirect_hosts 先備份原始列，結束逐列還原；結束時讀回沒有殘留。金鑰只留在記憶體裡比對，不印出來。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（還沒修）新行為不存在時記 FAIL，不中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Admin\YSConnectAjax;
use YangSheep\MCP\Admin\YSConnectPage;
use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\OAuth\YSAuthorizeEndpoint;
use YangSheep\MCP\OAuth\YSRedirectUriPolicy;
use YangSheep\MCP\OAuth\YSTokenRepository;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Server\YSMcpController;

require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;

$v100_fail  = 0;
$v100_pass  = 0;
$v100_skip  = 0;
$v100_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$v100_fail, &$v100_pass ): void {
	if ( $ok ) {
		++$v100_pass;
		echo "PASS  {$label}\n";
	} else {
		++$v100_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$v100_try  = static function ( string $label, callable $fn ) use ( $v100_check ): void {
	try {
		$r = $fn();
		$v100_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$v100_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$v100_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$v100_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

$v100_runner = get_current_user_id();
if ( ! user_can( $v100_runner, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$v100_settings = YSTableMaker::table( 'settings' );
$v100_audit    = YSTableMaker::table( 'audit' );
$v100_keys     = [ 'access_policy', 'approval_rules', 'policy_version', 'oauth_dcr_enabled', 'oauth_redirect_hosts' ];
$v100_backup   = [];
foreach ( $v100_keys as $v100_k ) {
	$v100_backup[ $v100_k ] = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$v100_settings} WHERE setting_key = %s", $v100_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
}
$v100_users   = [];
$v100_agents  = [];
$v100_secrets = [];
$v100_get     = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

$v100_mkuser = static function ( string $login, string $role ) use ( &$v100_users ): int {
	$existing = get_user_by( 'login', $login );
	if ( $existing ) {
		wp_delete_user( (int) $existing->ID );
	}
	$id = wp_insert_user(
		[
			'user_login'   => $login,
			'user_pass'    => wp_generate_password( 32, true, true ),
			'user_email'   => $login . '@example.invalid',
			'display_name' => 'V100T ' . $login,
			'role'         => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試帳號 ' . $login . '：' . $id->get_error_message() );
	}
	$v100_users[] = (int) $id;
	return (int) $id;
};

// 呼叫 admin-ajax handler：攔下 wp_die、收回 JSON（同 selftest-connect-ui）。
$v100_die     = static function () {
	return static function () {
		throw new \RuntimeException( 'ys-100t-die' );
	};
};
$v100_connect = static function ( string $method, array $post, int $as ) use ( $v100_die, &$v100_secrets, &$v100_agents ): array {
	wp_set_current_user( $as );
	$_POST    = $post + [ 'nonce' => wp_create_nonce( YSConnectPage::NONCE_ACTION ) ];
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
	add_filter( 'wp_die_ajax_handler', $v100_die, PHP_INT_MAX );
	ob_start();
	try {
		YSConnectAjax::$method();
	} catch ( \RuntimeException $e ) {
		unset( $e );
	} finally {
		$out = (string) ob_get_clean();
		remove_filter( 'wp_doing_ajax', '__return_true', PHP_INT_MAX );
		remove_filter( 'wp_die_ajax_handler', $v100_die, PHP_INT_MAX );
		$_POST    = [];
		$_REQUEST = [];
	}
	$json = json_decode( $out, true );
	$json = is_array( $json ) ? $json : [ 'success' => null ];
	if ( ! empty( $json['data']['key'] ) ) {
		$v100_secrets[] = (string) $json['data']['key'];
	}
	if ( ! empty( $json['data']['agent_id'] ) ) {
		$v100_agents[] = (int) $json['data']['agent_id'];
	}
	return $json;
};
$v100_render = static function ( string $tab, int $as ): string {
	wp_set_current_user( $as );
	$_GET = [
		'page' => YSConnectPage::PAGE_SLUG,
		'tab'  => $tab,
	];
	ob_start();
	try {
		YSConnectPage::render();
	} finally {
		$html = (string) ob_get_clean();
	}
	return $html;
};
$v100_dom = static function ( string $html ): \DOMXPath {
	$dom = new \DOMDocument();
	libxml_use_internal_errors( true );
	$dom->loadHTML( '<?xml encoding="UTF-8"><div id="v100-root">' . $html . '</div>' );
	libxml_clear_errors();
	return new \DOMXPath( $dom );
};
$v100_text = static function ( \DOMXPath $x, string $query ): string {
	$nodes = $x->query( $query );
	$out   = '';
	foreach ( $nodes as $node ) {
		$out .= $node->textContent . "\n";
	}
	return $out;
};
$v100_set = static function ( string $key, $value ): void {
	YSSettings::set( $key, $value );
	YSSettings::flush_cache();
};

try {
	$v100_adm = $v100_mkuser( 'ysmcp03-100t-adm', 'administrator' );
	YSAccessPolicy::save(
		[
			'roles' => [
				'administrator' => [
					'presets' => [ 'all' ],
					'tools'   => [],
				],
			],
			'users' => [],
		]
	);
	YSApprovalRules::save( [ 'administrator' => YSApprovalRules::SELF ] );
	YSAccessPolicy::flush();
	$v100_set( 'oauth_dcr_enabled', 1 );
	$v100_set( 'oauth_redirect_hosts', '' );

	$v100_id  = YSAdminMenu::server_id();
	$v100_url = YSMcpController::endpoint_url();
	$v100_env = 'YS_MCP_KEY_' . strtoupper( str_replace( '-', '_', $v100_id ) );

	/* ───────────── 1 選項 ───────────── */
	$v100_try(
		'[1] CLIENTS 有 codex（auth＝oauth、名稱 Codex、標籤寫桌面版 App 與 Codex CLI、說明寫 config.toml），順序 chatgpt、claude、claude-code、codex、cursor、other',
		static function () use ( $v100_json ) {
			$c  = YSConnectPage::CLIENTS;
			$cx = (array) ( $c['codex'] ?? [] );
			$ok = [ 'chatgpt', 'claude', 'claude-code', 'codex', 'cursor', 'other' ] === array_keys( $c )
				&& 'oauth' === ( $cx['auth'] ?? '' ) && 'oauth' === YSConnectPage::client_auth( 'codex' ) && 'Codex' === ( $cx['name'] ?? '' )
				&& false !== strpos( (string) ( $cx['label'] ?? '' ), 'Codex' ) && false !== strpos( (string) ( $cx['label'] ?? '' ), '桌面版' ) && false !== strpos( (string) ( $cx['label'] ?? '' ), 'CLI' )
				&& false !== strpos( (string) ( $cx['hint'] ?? '' ), 'config.toml' );
			return $ok ? true : $v100_json( [ array_keys( $c ), $cx ] );
		}
	);
	$v100_try(
		'[1] 從它們自己的伺服器連過來（hosted，IP 白名單會擋）的只有 chatgpt、claude；codex 是你電腦上的程式，不是 hosted',
		static function () use ( $v100_json ) {
			$hosted = array_keys( array_filter( YSConnectPage::CLIENTS, static fn( array $c ): bool => ! empty( $c['hosted'] ) ) );
			return [ 'chatgpt', 'claude' ] === $hosted ? true : $v100_json( $hosted );
		}
	);

	/* ───────────── 2 建立 Codex 連線 ───────────── */
	$v100_r     = $v100_connect(
		'agent_create',
		[
			'client' => 'codex',
			'name'   => 'ysmcp03-100t-codex',
			'grants' => [ 'ys-mcp/posts-list' => 1 ],
			'modes'  => [ 'ys-mcp/posts-list' => 'auto' ],
		],
		$v100_adm
	);
	$v100_cx    = (int) ( $v100_r['data']['agent_id'] ?? 0 );
	$v100_cxrow = $v100_cx ? YSAgentRepository::find( $v100_cx ) : null;
	$v100_check(
		'[2] 建立 Codex 連線：成功、沒有金鑰、回應 client＝codex、auth＝oauth、訊息提到 Codex 與連線名稱',
		true === ( $v100_r['success'] ?? null ) && $v100_cx > 0 && '' === (string) ( $v100_r['data']['key'] ?? '' ) && 'codex' === ( $v100_r['data']['client'] ?? '' ) && 'oauth' === ( $v100_r['data']['auth'] ?? '' )
			&& false !== strpos( (string) ( $v100_r['data']['message'] ?? '' ), 'Codex' ) && false !== strpos( (string) ( $v100_r['data']['message'] ?? '' ), 'ysmcp03-100t-codex' ),
		$v100_json( [ $v100_r['success'] ?? null, $v100_r['data']['client'] ?? null, $v100_r['data']['auth'] ?? null, $v100_r['data']['message'] ?? null ] )
	);
	$v100_check(
		'[2] Codex 連線：資料表沒有金鑰（key_hash、key_created_at NULL）、出現在授權頁的代理清單、權限照樣存',
		is_array( $v100_cxrow ) && null === $v100_cxrow['key_hash'] && null === $v100_cxrow['key_created_at'] && isset( YSAuthorizeEndpoint::agents_for( $v100_adm )[ $v100_cx ] ) && [ 'ys-mcp/posts-list' => 'auto' ] === YSGrantRepository::for_agent( $v100_cx )
	);
	$v100_r    = $v100_cx ? $v100_connect( 'agent_rotate', [ 'agent_id' => $v100_cx ], $v100_adm ) : [];
	$v100_key  = (string) ( $v100_r['data']['key'] ?? '' );
	$v100_snip = (array) ( $v100_r['data']['snippets'] ?? [] );
	$v100_check(
		'[2] Codex 連線按「產生金鑰」：回金鑰，設定範例的 codex-setx、codex-export 帶這把金鑰與環境變數名稱',
		0 === strpos( $v100_key, 'ysmcp_' ) && 'setx ' . $v100_env . ' "' . $v100_key . '"' === ( $v100_snip['codex-setx'] ?? '' ) && 'export ' . $v100_env . '="' . $v100_key . '"' === ( $v100_snip['codex-export'] ?? '' ),
		$v100_json( [ 'has_key' => '' !== $v100_key, 'snippet_names' => array_keys( $v100_snip ) ] )
	);

	/* ───────────── 3 設定範例 ───────────── */
	$v100_try(
		'[3] 環境變數名稱＝YS_MCP_KEY_＋伺服器名稱（大寫、- 換 _）；預留字版的 setx／export 範例',
		static function () use ( $v100_env, $v100_json ) {
			$snip = YSAdminMenu::client_snippets();
			$ok   = $v100_env === YSAdminMenu::codex_env_var() && 1 === preg_match( '/^YS_MCP_KEY_[A-Z0-9_]+$/', $v100_env )
				&& 'setx ' . $v100_env . ' "' . YSAdminMenu::KEY_PLACEHOLDER . '"' === ( $snip['codex-setx'] ?? '' )
				&& 'export ' . $v100_env . '="' . YSAdminMenu::KEY_PLACEHOLDER . '"' === ( $snip['codex-export'] ?? '' );
			foreach ( [ 'claude-code', 'cursor', 'vscode', 'generic' ] as $old ) {
				$ok = $ok && isset( $snip[ $old ] );
			}
			return $ok ? true : $v100_json( [ YSAdminMenu::codex_env_var(), $snip ] );
		}
	);
	$v100_try(
		'[3] guide_data 的 codex：add、login、OAuth 用的 config.toml（只有 url）、金鑰用的 CLI 與 config.toml（bearer_token_env_var，不寫金鑰）',
		static function () use ( $v100_id, $v100_url, $v100_env, $v100_json ) {
			$g   = (array) ( YSAdminMenu::guide_data()['codex'] ?? [] );
			$exp = [
				'env'      => $v100_env,
				'add'      => 'codex mcp add ' . $v100_id . ' --url "' . $v100_url . '"',
				'login'    => 'codex mcp login ' . $v100_id,
				'toml'     => '[mcp_servers.' . $v100_id . "]\nurl = \"" . $v100_url . '"',
				'key_cli'  => 'codex mcp add ' . $v100_id . ' --url "' . $v100_url . '" --bearer-token-env-var ' . $v100_env,
				'key_toml' => '[mcp_servers.' . $v100_id . "]\nurl = \"" . $v100_url . "\"\nbearer_token_env_var = \"" . $v100_env . '"',
			];
			$bad = [];
			foreach ( $exp as $k => $v ) {
				if ( ( $g[ $k ] ?? null ) !== $v ) {
					$bad[ $k ] = $g[ $k ] ?? null;
				}
			}
			if ( false !== strpos( (string) ( $g['key_toml'] ?? '' ), YSAdminMenu::KEY_PLACEHOLDER ) || false !== strpos( (string) ( $g['key_toml'] ?? '' ), 'ysmcp_' ) ) {
				$bad['key_toml_has_key'] = true;
			}
			return [] === $bad ? true : $v100_json( $bad );
		}
	);
	$v100_try(
		'[3] 終端機指令裡的網址加雙引號（沒有固定網址的站是 ?rest_route=，zsh 把沒加引號的 ? 當萬用字元，會報 no matches found）：Claude Code 金鑰與 OAuth 指令、codex mcp add 兩種',
		static function () use ( $v100_id, $v100_url, $v100_json ) {
			$snip = YSAdminMenu::client_snippets();
			$g    = (array) ( YSAdminMenu::guide_data()['codex'] ?? [] );
			$exp  = [
				'claude-code'  => 'claude mcp add --transport http ' . $v100_id . ' "' . $v100_url . '" --header "Authorization: Bearer ' . YSAdminMenu::KEY_PLACEHOLDER . '"',
				'claude-oauth' => 'claude mcp add --transport http ' . $v100_id . ' "' . $v100_url . '"',
				'codex-add'    => (string) ( $g['add'] ?? '' ),
				'codex-key'    => (string) ( $g['key_cli'] ?? '' ),
			];
			$got  = [
				'claude-code'  => (string) ( $snip['claude-code'] ?? '' ),
				'claude-oauth' => (string) ( YSAdminMenu::guide_data()['oauth_command'] ?? '' ),
				'codex-add'    => (string) ( $g['add'] ?? '' ),
				'codex-key'    => (string) ( $g['key_cli'] ?? '' ),
			];
			$bad  = [];
			foreach ( $exp as $k => $v ) {
				if ( $got[ $k ] !== $v || false === strpos( $got[ $k ], '"' . $v100_url . '"' ) ) {
					$bad[ $k ] = $got[ $k ];
				}
			}
			return [] === $bad ? true : $v100_json( $bad );
		}
	);
	$v100_try(
		'[3] 後台總覽：OAuth 說明列出 Codex（端點說明、金鑰連線的本機客戶端、OAuth 卡片標題與 Codex 步驟）',
		static function () use ( $v100_json ) {
			$src  = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'templates/admin/overview.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$miss = [];
			foreach ( [ 'claude.ai、ChatGPT、Codex，見下方', 'Claude Code、Codex、Cursor 等本機客戶端', 'claude.ai、ChatGPT 與 Codex（OAuth）', '<p class="ysca-field__label">Codex（桌面版 App、Codex CLI）</p>' ] as $want ) {
				if ( false === strpos( $src, $want ) ) {
					$miss[] = $want;
				}
			}
			return [] === $miss ? true : $v100_json( $miss );
		}
	);

	/* ───────────── 4 連線說明 ───────────── */
	$v100_guide = $v100_render( 'guide', $v100_adm );
	$v100_gx    = $v100_dom( $v100_guide );
	$v100_tabs  = [];
	foreach ( $v100_gx->query( '//*[@data-ys-mcp-guide-tabs]//button[@role="tab"]' ) as $v100_node ) {
		$v100_tabs[] = $v100_node->getAttribute( 'data-ys-mcp-guide-tab' );
	}
	$v100_check( '[4] 連線說明分頁：chatgpt、claude、codex、cursor、other', [ 'chatgpt', 'claude', 'codex', 'cursor', 'other' ] === $v100_tabs, implode( ',', $v100_tabs ) );
	$v100_pq    = '//*[@data-ys-mcp-guide-panel="codex"]';
	$v100_codex = $v100_text( $v100_gx, $v100_pq );
	$v100_oauth = $v100_text( $v100_gx, $v100_pq . '//*[@data-ys-mcp-guide-auth="oauth"]' );
	$v100_keyb  = $v100_text( $v100_gx, $v100_pq . '//*[@data-ys-mcp-guide-auth="key"]' );
	$v100_g     = (array) ( YSAdminMenu::guide_data()['codex'] ?? [] );
	$v100_try(
		'[4] Codex 頁 OAuth 段：add、login 指令、config.toml 範例、Windows 與 macOS／Linux 的 config.toml 路徑、桌面版 App 與 CLI 共用、MCP 伺服器網址',
		static function () use ( $v100_oauth, $v100_g, $v100_url, $v100_gx, $v100_pq ) {
			$miss = [];
			foreach ( [ (string) ( $v100_g['add'] ?? '—' ), (string) ( $v100_g['login'] ?? '—' ), (string) ( $v100_g['toml'] ?? '—' ), '%USERPROFILE%\\.codex\\config.toml', '~/.codex/config.toml', '共用', '桌面版', 'Codex CLI', $v100_url, '允許連線' ] as $want ) {
				if ( false === strpos( $v100_oauth, $want ) ) {
					$miss[] = $want;
				}
			}
			if ( 1 !== $v100_gx->query( $v100_pq . '//*[@data-ys-mcp-guide-auth="oauth"]' )->length ) {
				$miss[] = 'OAuth 段不是一段';
			}
			return [] === $miss ? true : implode( ' | ', $miss );
		}
	);
	$v100_try(
		'[4] Codex 頁金鑰段（「也可以用金鑰」）：bearer_token_env_var、環境變數名稱、setx（Windows）、export（macOS／Linux）、重開 App、金鑰用的 CLI 與 config.toml；setx／export 範例會被換成帶金鑰的版本',
		static function () use ( $v100_keyb, $v100_g, $v100_env, $v100_gx, $v100_pq ) {
			$miss = [];
			foreach ( [ '也可以用金鑰', 'bearer_token_env_var', $v100_env, 'setx', 'export', 'Windows', 'macOS', '重開', (string) ( $v100_g['key_cli'] ?? '—' ), (string) ( $v100_g['key_toml'] ?? '—' ) ] as $want ) {
				if ( false === strpos( $v100_keyb, $want ) ) {
					$miss[] = $want;
				}
			}
			foreach ( [ 'codex-setx', 'codex-export' ] as $snip ) {
				if ( 1 !== $v100_gx->query( $v100_pq . '//*[@data-ys-mcp-guide-auth="key"]//*[@data-ys-mcp-snippet="' . $snip . '"]' )->length ) {
					$miss[] = 'data-ys-mcp-snippet=' . $snip;
				}
			}
			return [] === $miss ? true : implode( ' | ', $miss );
		}
	);
	$v100_try(
		'[4] Codex 頁金鑰段：Windows、macOS／Linux 小標各自包在區塊裡、前面沒有同層的文字或行內元素（中央樣式的小標是 inline-flex，跟在句子後面會擠在同一行）',
		static function () use ( $v100_gx, $v100_pq ) {
			$bad    = [];
			$labels = $v100_gx->query( $v100_pq . '//*[@data-ys-mcp-guide-auth="key"]//p[contains(concat(" ",normalize-space(@class)," ")," ysca-field__label ")]' );
			if ( 2 !== $labels->length ) {
				return '小標數 ' . $labels->length;
			}
			foreach ( $labels as $label ) {
				$name = trim( (string) $label->textContent );
				if ( 'div' !== strtolower( (string) $label->parentNode->nodeName ) ) {
					$bad[] = $name . '：上層是 ' . $label->parentNode->nodeName;
					continue;
				}
				for ( $prev = $label->previousSibling; null !== $prev; $prev = $prev->previousSibling ) {
					if ( XML_ELEMENT_NODE === $prev->nodeType || '' !== trim( (string) $prev->textContent ) ) {
						$bad[] = $name . '：前面還有 ' . $prev->nodeName;
						break;
					}
				}
			}
			return [] === $bad ? true : implode( ' | ', $bad );
		}
	);
	$v100_check(
		'[4] Codex 頁沒寫桌面版 App 的英文按鈕名稱（查證不到畫面），附 OpenAI 的 MCP 說明連結（新分頁開）',
		'' !== $v100_codex && false === stripos( $v100_codex, 'Add server' ) && false === stripos( $v100_codex, 'Authenticate' ) && false === strpos( $v100_codex, 'MCP servers' ) && false === stripos( $v100_codex, 'Restart' )
			&& 1 <= $v100_gx->query( $v100_pq . '//a[@href="https://learn.chatgpt.com/docs/extend/mcp" and @target="_blank" and contains(@rel,"noopener")]' )->length
	);
	$v100_check( '[4] Codex 頁只放 Codex 的內容（沒有 Claude、Cursor）', '' !== $v100_codex && false === stripos( $v100_codex, 'claude' ) && false === stripos( $v100_codex, 'cursor' ) );
	$v100_other_has = [];
	foreach ( [ 'chatgpt', 'claude', 'cursor', 'other' ] as $v100_p ) {
		$v100_t = $v100_text( $v100_gx, '//*[@data-ys-mcp-guide-panel="' . $v100_p . '"]' );
		if ( '' === $v100_t || false !== stripos( $v100_t, 'codex' ) ) {
			$v100_other_has[] = $v100_p;
		}
	}
	$v100_check( '[4] 其他分頁（ChatGPT、Claude、Cursor、其他）都沒有 Codex 的內容', [] === $v100_other_has, implode( ',', $v100_other_has ) );
	$v100_check( '[4] 動態註冊開著、回呼主機不限：Codex 頁沒有提醒', 0 === $v100_gx->query( $v100_pq . '//*[@data-ys-mcp-oauth-warning]' )->length );
	$v100_set( 'oauth_dcr_enabled', 0 );
	$v100_w = $v100_text( $v100_dom( $v100_render( 'guide', $v100_adm ) ), $v100_pq . '//*[@data-ys-mcp-oauth-warning]' );
	$v100_check( '[4] 動態註冊關閉：Codex 頁有提醒並寫出設定位置', false !== strpos( $v100_w, 'Codex' ) && false !== strpos( $v100_w, '允許 AI 客戶端自動登記' ) && false !== strpos( $v100_w, 'OAuth 與進階設定' ), $v100_w );
	$v100_set( 'oauth_dcr_enabled', 1 );
	$v100_set( 'oauth_redirect_hosts', "example.com\nclaude.ai" );
	$v100_w = $v100_text( $v100_dom( $v100_render( 'guide', $v100_adm ) ), $v100_pq . '//*[@data-ys-mcp-oauth-warning]' );
	$v100_check( '[4] 回呼主機清單沒有 127.0.0.1：Codex 頁提醒要加 127.0.0.1', false !== strpos( $v100_w, '127.0.0.1' ) && false !== strpos( $v100_w, 'Codex' ), $v100_w );
	$v100_set( 'oauth_redirect_hosts', "127.0.0.1\nclaude.ai\nchatgpt.com" );
	$v100_check( '[4] 回呼主機清單有 127.0.0.1：Codex 頁沒有提醒', 0 === $v100_dom( $v100_render( 'guide', $v100_adm ) )->query( $v100_pq . '//*[@data-ys-mcp-oauth-warning]' )->length );
	$v100_set( 'oauth_redirect_hosts', '' );

	/* ───────────── 5 建立連線彈窗 ───────────── */
	$v100_conn = $v100_render( 'connections', $v100_adm );
	$v100_cx2  = $v100_dom( $v100_conn );
	$v100_try(
		'[5] 彈窗的 AI 選項：codex 在 claude-code 與 cursor 之間、data-ys-mcp-auth＝oauth、預設名稱 Codex；hosted 只有 chatgpt、claude',
		static function () use ( $v100_cx2, $v100_json ) {
			$vals   = [];
			$hosted = [];
			$codex  = null;
			foreach ( $v100_cx2->query( '//*[@data-ys-mcp-modal="connect"]//input[@name="client"]' ) as $node ) {
				$vals[] = $node->getAttribute( 'value' );
				if ( '1' === $node->getAttribute( 'data-ys-mcp-hosted' ) ) {
					$hosted[] = $node->getAttribute( 'value' );
				}
				if ( 'codex' === $node->getAttribute( 'value' ) ) {
					$codex = $node;
				}
			}
			$ok = [ 'chatgpt', 'claude', 'claude-code', 'codex', 'cursor', 'other' ] === $vals && [ 'chatgpt', 'claude' ] === $hosted && null !== $codex
				&& 'oauth' === $codex->getAttribute( 'data-ys-mcp-auth' ) && 'Codex' === $codex->getAttribute( 'data-ys-mcp-default-name' );
			$label = null !== $codex ? (string) $codex->parentNode->textContent : '';
			$ok    = $ok && false !== strpos( $label, '桌面版' ) && false !== strpos( $label, 'config.toml' ) && false !== strpos( $label, 'OAuth，不用金鑰' );
			return $ok ? true : $v100_json( [ $vals, $hosted, $label ] );
		}
	);
	$v100_check(
		'[5] IP 白名單提醒改成 data-ys-mcp-hosted-only（預設隱藏、寫 ChatGPT、claude.ai），沒有舊的 data-ys-mcp-oauth-only',
		1 === $v100_cx2->query( '//*[@data-ys-mcp-modal="connect"]//*[@data-ys-mcp-hosted-only and @hidden]' )->length && false !== strpos( $v100_text( $v100_cx2, '//*[@data-ys-mcp-hosted-only]' ), 'ChatGPT' )
			&& 0 === $v100_cx2->query( '//*[@data-ys-mcp-oauth-only]' )->length
	);
	$v100_check( '[5] 選 AI 那步的說明提到 Codex（桌面版 App、CLI）是 OAuth', false !== strpos( $v100_text( $v100_cx2, '//*[@data-ys-mcp-cpanel="client"]//*[contains(@class,"ysca-wizard__panel-body")]' ), 'Codex' ) );
	$v100_check(
		'[5] 建立完成那步也有 Codex 分頁（JS 依 client＝codex 只留 Codex 的 OAuth 段）',
		1 === $v100_cx2->query( '//*[@data-ys-mcp-cpanel="done"]//*[@data-ys-mcp-guide-panel="codex"]//*[@data-ys-mcp-guide-auth="oauth"]' )->length
			&& 1 === $v100_cx2->query( '//*[@data-ys-mcp-modal="key"]//*[@data-ys-mcp-guide-panel="codex"]//*[@data-ys-mcp-guide-auth="key"]' )->length
	);
	$v100_leak = 0;
	foreach ( $v100_secrets as $v100_secret ) {
		if ( '' !== $v100_secret && ( false !== strpos( $v100_conn, $v100_secret ) || false !== strpos( $v100_guide, $v100_secret ) ) ) {
			++$v100_leak;
		}
	}
	$v100_check( '[5] 頁面原始碼不含這次拿到的金鑰（比對 ' . count( $v100_secrets ) . ' 把）', 0 === $v100_leak && count( $v100_secrets ) >= 1, 'leak=' . $v100_leak );

	/* ───────────── 6 JS ───────────── */
	$v100_try(
		'[6] ys-mcp-admin.js：CLIENT_PANEL 有 codex→codex；金鑰視窗留 claude、codex、cursor、other；IP 白名單提醒看 data-ys-mcp-hosted，不再看 auth',
		static function () use ( $v100_read ) {
			$js   = $v100_read( 'assets/js/ys-mcp-admin.js' );
			$miss = [];
			if ( 1 !== preg_match( '/var CLIENT_PANEL = \{[^}]*\bcodex: \'codex\'/', $js ) ) {
				$miss[] = 'CLIENT_PANEL';
			}
			if ( 1 !== preg_match( '/narrowGuide\( modal, \[ \'claude\', \'codex\', \'cursor\', \'other\' \], \'key\' \)/', $js ) ) {
				$miss[] = 'showKeyModal narrowGuide';
			}
			if ( false === strpos( $js, "'1' !== radio.getAttribute( 'data-ys-mcp-hosted' )" ) || false === strpos( $js, '[data-ys-mcp-hosted-only]' ) ) {
				$miss[] = 'hosted';
			}
			if ( false !== strpos( $js, 'data-ys-mcp-oauth-only' ) ) {
				$miss[] = '還有 data-ys-mcp-oauth-only';
			}
			return [] === $miss ? true : implode( ' | ', $miss );
		}
	);

	/* ───────────── 7 OAuth 與其他文字 ───────────── */
	$v100_check(
		'[7] OAUTH_REDIRECTS 有 codex（本機 127.0.0.1）；Codex 的回呼 http://127.0.0.1:<埠>/callback 能登錄、是信任主機、清單有 127.0.0.1 時放行',
		isset( YSAdminMenu::OAUTH_REDIRECTS['codex'] ) && '127.0.0.1' === YSRedirectUriPolicy::host_of( YSAdminMenu::OAUTH_REDIRECTS['codex'] )
			&& YSRedirectUriPolicy::is_allowed( 'http://127.0.0.1:14118/callback' ) && YSRedirectUriPolicy::is_trusted( 'http://127.0.0.1:14118/callback' )
			&& YSRedirectUriPolicy::host_allowed( 'http://127.0.0.1:14118/callback', "127.0.0.1\nclaude.ai" ) && ! YSRedirectUriPolicy::host_allowed( 'http://127.0.0.1:14118/callback', 'claude.ai' )
	);
	$v100_try(
		'[7] 同意頁（本機程式）、「產生金鑰」確認文字（我的連線、單一連線頁）、工具箱卡片、頁首說明都提到 Codex',
		static function () use ( $v100_read, $v100_guide ) {
			$miss = [];
			if ( false === strpos( $v100_read( 'templates/oauth/consent.php' ), '例如 Claude Code、Codex' ) ) {
				$miss[] = 'consent';
			}
			if ( false === strpos( $v100_read( 'templates/connect/connections.php' ), '給 Claude Code、Codex、Cursor 等用' ) ) {
				$miss[] = 'connections 確認文字';
			}
			if ( false === strpos( $v100_read( 'templates/partials/agent-detail.php' ), '給 Claude Code、Codex、Cursor 等用' ) ) {
				$miss[] = 'agent-detail 確認文字';
			}
			$card = (array) ( YSAdminMenu::register_toolbox_card( [] )[ YSAdminMenu::PAGE_SLUG ] ?? [] );
			if ( false === strpos( (string) ( $card['description'] ?? '' ), 'Codex' ) ) {
				$miss[] = '工具箱卡片';
			}
			if ( false === strpos( $v100_guide, '用 Claude、ChatGPT、Codex、Cursor 等 AI 連到這個網站' ) ) {
				$miss[] = '頁首說明';
			}
			return [] === $miss ? true : implode( ' | ', $miss );
		}
	);

	/* ───────────── V 版本 ───────────── */
	$v100_try(
		'[V] 版本不早於 1.0.0（外掛標頭、常數、README 一致）；CHANGELOG 最上面是目前版本、有 1.0.0 段（寫明測試版不公開），寫到 Codex、config.toml、OAuth、bearer_token_env_var；README 與外掛說明列出 Codex（1.1.0 起不寫死等於 1.0.0）',
		static function () use ( $v100_read ) {
			$main   = $v100_read( 'ys-mcp.php' );
			$readme = $v100_read( 'README.md' );
			$log    = $v100_read( 'CHANGELOG.md' );
			$from   = strpos( $log, '## 1.0.0（2026-12-02）' );
			$sec    = false !== $from ? substr( $log, $from ) : '';
			$first  = preg_match( '/^## (\S+)/m', $log, $m ) ? $m[1] : '';
			// 1.2.0：功能分支不升版號，最上面可以先有一節「X（未發布）」（X 比目前版本新），這時看下一節。發布時 X 等於版本就不算。
			if ( defined( 'YS_MCP_VERSION' ) && 1 === preg_match( '/^(\d+(?:\.\d+)*)（未發布）$/u', $first, $um ) && version_compare( $um[1], YS_MCP_VERSION, '>' ) ) {
				$first = preg_match_all( '/^## (\S+)/m', $log, $all ) && isset( $all[1][1] ) ? $all[1][1] : '';
			}
			$head   = preg_match( '/^\s*\*\s*Version:\s*(\S+)\s*$/m', $main, $hm ) ? $hm[1] : '';
			$ok     = defined( 'YS_MCP_VERSION' ) && version_compare( YS_MCP_VERSION, '1.0.0', '>=' ) && YS_MCP_VERSION === $head && false !== strpos( $readme, '版本：' . YS_MCP_VERSION )
				&& 0 === strpos( $first, YS_MCP_VERSION . '（' ) && false !== $from && false !== strpos( $sec, '1.0.0 以前的測試版不公開' ) && false === strpos( $log, '-beta.' );
			foreach ( [ 'Codex', 'config.toml', 'OAuth', 'bearer_token_env_var' ] as $word ) {
				$ok = $ok && false !== strpos( $sec, $word );
			}
			$intro = (string) strtok( $readme, "\n" ) . "\n" . (string) strtok( "\n" ) . "\n" . (string) strtok( "\n" );
			$ok    = $ok && false !== strpos( $intro, 'Codex' ) && false !== strpos( $readme, '### Codex' ) && 1 === preg_match( '/Description:[^\n]*Codex/', $main );
			return $ok ? true : 'YS_MCP_VERSION=' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '—' ) . ' 第一節=' . $first . ' 小節=' . ( '' !== $sec ? 'yes' : 'no' );
		}
	);
	$v100_try(
		'[V] 正式版：src、templates 輸出的字串（不含註解）與給 AI 的 guides 都沒有寫死「x.y.z-beta」版本或「測試版」字樣',
		static function () use ( $v100_json ) {
			$hits = [];
			$pat  = '/\b\d+\.\d+\.\d+-beta\b|測試版/u';
			foreach ( [ 'src', 'templates' ] as $dir ) {
				$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( YS_MCP_PLUGIN_DIR . $dir, \FilesystemIterator::SKIP_DOTS ) );
				foreach ( $it as $file ) {
					if ( 'php' !== strtolower( (string) $file->getExtension() ) ) {
						continue;
					}
					foreach ( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $tok ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
						if ( is_array( $tok ) && in_array( $tok[0], [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML ], true ) && 1 === preg_match( $pat, $tok[1] ) ) {
							$hits[] = $dir . '/' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( YS_MCP_PLUGIN_DIR . $dir ) + 1 ) ) . ':' . $tok[2];
						}
					}
				}
			}
			foreach ( (array) glob( YS_MCP_PLUGIN_DIR . 'guides/*.md' ) as $md ) {
				if ( 1 === preg_match( $pat, (string) file_get_contents( (string) $md ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					$hits[] = 'guides/' . basename( (string) $md );
				}
			}
			return [] === $hits ? true : $v100_json( $hits );
		}
	);
} catch ( \Throwable $v100_e ) {
	$v100_check( '設定測試資料（例外 ' . get_class( $v100_e ) . '：' . mb_substr( $v100_e->getMessage(), 0, 300 ) . ' @' . basename( $v100_e->getFile() ) . ':' . $v100_e->getLine() . '）', false );
} finally {
	$_POST    = [];
	$_REQUEST = [];
	$_GET     = $v100_get;
	wp_set_current_user( $v100_runner );
	$v100_mine = array_values( array_unique( array_filter( array_map( 'intval', $v100_agents ) ) ) );
	foreach ( YSAgentRepository::all() as $v100_row ) {
		if ( 0 === strpos( (string) $v100_row['name'], 'ysmcp03-100t-' ) ) {
			$v100_mine[] = (int) $v100_row['id'];
		}
	}
	foreach ( array_unique( $v100_mine ) as $v100_aid ) {
		$v100_row = YSAgentRepository::find( $v100_aid );
		if ( $v100_row && 0 !== strpos( (string) $v100_row['name'], 'ysmcp03-100t-' ) ) {
			continue; // 不是這支測試的連線。
		}
		YSGrantRepository::delete_for_agent( $v100_aid );
		YSTokenRepository::delete_for_agent( $v100_aid );
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $v100_aid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( $v100_audit, [ 'agent_id' => $v100_aid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		if ( $v100_row ) {
			YSAgentRepository::revoke( $v100_aid ); // 啟用中的不能直接刪。
			YSAgentRepository::delete( $v100_aid );
		}
	}
	foreach ( array_unique( $v100_users ) as $v100_uid ) {
		$v100_u = get_userdata( $v100_uid );
		$wpdb->delete( $v100_audit, [ 'user_id' => $v100_uid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		if ( $v100_u && 0 === strpos( (string) $v100_u->user_login, 'ysmcp03-100t-' ) ) {
			wp_delete_user( $v100_uid );
		}
	}
	foreach ( $v100_backup as $v100_k => $v100_row ) {
		$wpdb->delete( $v100_settings, [ 'setting_key' => $v100_k ], [ '%s' ] ); // phpcs:ignore WordPress.DB
		if ( is_array( $v100_row ) ) {
			$wpdb->insert( $v100_settings, $v100_row ); // phpcs:ignore WordPress.DB
		}
	}
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
	$v100_secrets     = [];
	$v100_left_agents = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'agents' ) . ' WHERE name LIKE %s', $wpdb->esc_like( 'ysmcp03-100t-' ) . '%' ) ); // phpcs:ignore WordPress.DB
	$v100_left_users  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( 'ysmcp03-100t-' ) . '%' ) );
	$v100_left_audit  = 0;
	foreach ( array_unique( $v100_mine ) as $v100_aid ) {
		$v100_left_audit += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$v100_audit} WHERE agent_id = %d", $v100_aid ) ); // phpcs:ignore WordPress.DB
	}
	$v100_same = true;
	foreach ( $v100_backup as $v100_k => $v100_row ) {
		$v100_now  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$v100_settings} WHERE setting_key = %s", $v100_k ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$v100_same = $v100_same && $v100_now === $v100_row;
	}
	$v100_check(
		'清理：ysmcp03-100t- 的連線、帳號、稽核列都刪乾淨；五個設定列跟測前一樣（測試帳號 ' . implode( ',', $v100_users ) . '、連線 ' . implode( ',', array_unique( $v100_mine ) ) . '）',
		0 === $v100_left_agents && 0 === $v100_left_users && 0 === $v100_left_audit && $v100_same,
		$v100_json( [ $v100_left_agents, $v100_left_users, $v100_left_audit, $v100_same ] )
	);
}

echo "\n合計：{$v100_pass} 通過，{$v100_fail} 失敗，{$v100_skip} 略過\n";
if ( $v100_fail > 0 ) {
	exit( 1 );
}
