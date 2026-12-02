<?php
/**
 * YS MCP 自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest.php
 * 只測不碰資料庫的純邏輯：秘密遮蔽、option 封鎖清單、輸入雜湊、IP 白名單、金鑰格式、錯誤清理、風險判定。
 * 任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Auth\YSAgentKey;
use YangSheep\MCP\Auth\YSIpMatcher;
use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSErrorSanitizer;
use YangSheep\MCP\Security\YSOptionGuard;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\OAuth\YSOAuthCrypto;
use YangSheep\MCP\OAuth\YSOAuthUrls;
use YangSheep\MCP\OAuth\YSRedirectUriPolicy;
use YangSheep\MCP\OAuth\YSDiscovery;

$ys_mcp_fail = 0;
$ys_mcp_pass = 0;

$ys_mcp_check = static function ( string $label, bool $ok ) use ( &$ys_mcp_fail, &$ys_mcp_pass ): void {
	if ( $ok ) {
		++$ys_mcp_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_mcp_fail;
		echo "FAIL  {$label}\n";
	}
};

$ys_mcp_required = [
	YSAgentKey::class,
	YSIpMatcher::class,
	YSCanonicalJson::class,
	YSErrorSanitizer::class,
	YSOptionGuard::class,
	YSSecretMasker::class,
	YSAbilityPolicy::class,
	YSOAuthCrypto::class,
	YSOAuthUrls::class,
	YSRedirectUriPolicy::class,
	YSDiscovery::class,
];
foreach ( $ys_mcp_required as $ys_mcp_class ) {
	if ( ! class_exists( $ys_mcp_class ) ) {
		echo "FAIL  類別不存在：{$ys_mcp_class}\n";
		exit( 1 );
	}
}

// ── 秘密遮蔽 ──────────────────────────────────────────
$ys_mcp_check( '鍵名含 password 的 option 整個遮蔽', YSSecretMasker::is_mask( (string) YSSecretMasker::mask( 'smtp_password', 'hunter2-very-secret' ) ) );
$ys_mcp_check( '一般 option 不遮蔽', 'Hello' === YSSecretMasker::mask( 'blogname', 'Hello' ) );
$ys_mcp_masked = YSSecretMasker::mask(
	'woocommerce_stripe_settings',
	[
		'enabled'    => 'yes',
		'secret_key' => 'sk_' . 'live_abcdefghijklmnop',
		'title'      => '信用卡',
		'nested'     => [ 'api_key' => 'AKIA' . '1234567890', 'token_ttl' => 3600 ],
	]
);
$ys_mcp_check( '陣列內 secret_key 遮蔽', YSSecretMasker::is_mask( (string) $ys_mcp_masked['secret_key'] ) );
$ys_mcp_check( '陣列內 enabled 保留', 'yes' === $ys_mcp_masked['enabled'] );
$ys_mcp_check( '巢狀 api_key 遮蔽', YSSecretMasker::is_mask( (string) $ys_mcp_masked['nested']['api_key'] ) );
$ys_mcp_check( '描述設定的 token_ttl 不遮蔽', 3600 === $ys_mcp_masked['nested']['token_ttl'] );
$ys_mcp_check( '遮蔽值不洩漏原文', false === strpos( (string) wp_json_encode( $ys_mcp_masked ), 'sk_' . 'live_abcdefghijklmnop' ) );
$ys_mcp_json = YSSecretMasker::mask( 'some_json_option', '{"client_secret":"abcdef123456","name":"x"}' );
$ys_mcp_check( 'JSON 字串內的 client_secret 遮蔽', false === strpos( (string) $ys_mcp_json, 'abcdef123456' ) );
$ys_mcp_ser = YSSecretMasker::mask( 'some_ser_option', serialize( [ 'password' => 'p4ssw0rd!!', 'user' => 'bob' ] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
$ys_mcp_check( '序列化字串內的 password 遮蔽', false === strpos( (string) $ys_mcp_ser, 'p4ssw0rd!!' ) );
$ys_mcp_check( '整個是秘密的 option（auth_key）遮蔽', YSSecretMasker::is_mask( (string) YSSecretMasker::mask( 'auth_key', 'whatever-value-here' ) ) );
$ys_mcp_check( 'holds_mask 找得到巢狀遮蔽值', YSSecretMasker::holds_mask( [ 'a' => [ 'b' => YSSecretMasker::mask( 'password', 'abcdefgh' ) ] ] ) );
$ys_mcp_check( 'holds_mask 一般值為 false', false === YSSecretMasker::holds_mask( [ 'a' => 'b', 'c' => 1 ] ) );

// 名稱／值成對（option-update 的輸入、核准單預覽、稽核）：名稱是秘密時，value 也遮蔽。
$ys_mcp_pair = YSSecretMasker::mask_value( [ 'name' => 'ysmcptest_api_token', 'value' => 'attacker-value' ] );
$ys_mcp_check( '成對輸入：name 是秘密 → value 遮蔽', is_string( $ys_mcp_pair['value'] ) && YSSecretMasker::is_mask( $ys_mcp_pair['value'] ) && 'ysmcptest_api_token' === $ys_mcp_pair['name'] );
$ys_mcp_pair = YSSecretMasker::mask_value( [ 'option' => 'mailgun_api_key', 'value' => [ 'k' => 'abc' ] ] );
$ys_mcp_check( '成對輸入：option 是秘密 → 陣列 value 整段遮蔽', is_string( $ys_mcp_pair['value'] ) && YSSecretMasker::is_mask( $ys_mcp_pair['value'] ) );
$ys_mcp_pair = YSSecretMasker::mask_value( [ 'name' => 'auth_key', 'value' => 'salt-value-123' ] );
$ys_mcp_check( '成對輸入：整個是秘密的 option → value 遮蔽', is_string( $ys_mcp_pair['value'] ) && YSSecretMasker::is_mask( $ys_mcp_pair['value'] ) );
$ys_mcp_pair = YSSecretMasker::mask_value( [ 'name' => 'blogname', 'value' => 'hello' ] );
$ys_mcp_check( '成對輸入：一般名稱 → value 保留', 'hello' === $ys_mcp_pair['value'] );
$ys_mcp_already = YSSecretMasker::mask_string( 'abcdefghijklmnopqrst' );
$ys_mcp_pair    = YSSecretMasker::mask_value( [ 'name' => 'x_token', 'value' => $ys_mcp_already ] );
$ys_mcp_check( '已遮蔽的值不重複遮蔽（長度不變）', $ys_mcp_already === $ys_mcp_pair['value'] );

// ── option 寫入封鎖清單 ────────────────────────────────
foreach ( [ 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role', 'active_plugins', 'template', 'stylesheet', 'wp_user_roles', 'cron', 'auth_key', '_transient_foo', '_site_transient_update_plugins', 'ys_mcp_db_version', 'SiteURL' ] as $ys_mcp_opt ) {
	$ys_mcp_check( "封鎖寫入 {$ys_mcp_opt}", true === YSOptionGuard::is_write_blocked( $ys_mcp_opt ) );
}
$ys_mcp_check( '一般 option 可寫（blogdescription）', false === YSOptionGuard::is_write_blocked( 'blogdescription' ) );
$ys_mcp_check( '本外掛自己的 ys_mcp_ 前綴封鎖', true === YSOptionGuard::is_write_blocked( 'ys_mcp_selftest_opt' ) );
$ys_mcp_check( '測試用 option 可寫（ysmcptest_）', false === YSOptionGuard::is_write_blocked( 'ysmcptest_option' ) );

// ── 輸入雜湊（鍵順序不影響） ─────────────────────────
$ys_mcp_h1 = YSCanonicalJson::hash( [ 'b' => 1, 'a' => [ 'y' => 2, 'x' => 1 ] ] );
$ys_mcp_h2 = YSCanonicalJson::hash( [ 'a' => [ 'x' => 1, 'y' => 2 ], 'b' => 1 ] );
$ys_mcp_check( '鍵順序不同雜湊相同', $ys_mcp_h1 === $ys_mcp_h2 );
$ys_mcp_check( '值不同雜湊不同', $ys_mcp_h1 !== YSCanonicalJson::hash( [ 'a' => [ 'x' => 1, 'y' => 3 ], 'b' => 1 ] ) );
$ys_mcp_check( '清單順序不同雜湊不同', YSCanonicalJson::hash( [ 1, 2 ] ) !== YSCanonicalJson::hash( [ 2, 1 ] ) );
$ys_mcp_check( '雜湊為 64 字元十六進位', 1 === preg_match( '/^[a-f0-9]{64}$/', $ys_mcp_h1 ) );

// ── IP 白名單 ──────────────────────────────────────────
$ys_mcp_check( '空白名單＝不限制', YSIpMatcher::allowed( '203.0.113.9', '' ) );
$ys_mcp_check( '單一 IP 命中', YSIpMatcher::allowed( '203.0.113.9', "198.51.100.1\n203.0.113.9" ) );
$ys_mcp_check( '單一 IP 不命中', ! YSIpMatcher::allowed( '203.0.113.10', '203.0.113.9' ) );
$ys_mcp_check( 'IPv4 CIDR 命中', YSIpMatcher::allowed( '10.1.2.3', '10.0.0.0/8' ) );
$ys_mcp_check( 'IPv4 CIDR 不命中', ! YSIpMatcher::allowed( '11.1.2.3', '10.0.0.0/8' ) );
$ys_mcp_check( 'IPv6 CIDR 命中', YSIpMatcher::allowed( '2001:db8::1', '2001:db8::/32' ) );
$ys_mcp_check( '用戶端 IP 無效時拒絕', ! YSIpMatcher::allowed( '', '10.0.0.0/8' ) );
$ys_mcp_check( '白名單格式錯誤的項目被忽略（且不放行）', ! YSIpMatcher::allowed( '10.1.2.3', 'not-an-ip' ) );
$ys_mcp_check( 'normalize 去掉無效項目', "10.0.0.0/8\n203.0.113.9" === YSIpMatcher::normalize( "10.0.0.0/8, bad\n203.0.113.9" ) );

// ── 代理金鑰 ───────────────────────────────────────────
$ys_mcp_key = YSAgentKey::generate();
$ys_mcp_check( '金鑰以 ysmcp_ 開頭且格式正確', YSAgentKey::looks_valid( $ys_mcp_key ) );
$ys_mcp_check( '兩次產生的金鑰不同', $ys_mcp_key !== YSAgentKey::generate() );
$ys_mcp_check( '雜湊為 sha256', hash( 'sha256', $ys_mcp_key ) === YSAgentKey::hash( $ys_mcp_key ) );
$ys_mcp_check( '格式錯誤的金鑰被拒', ! YSAgentKey::looks_valid( 'ysmcp_zz' ) && ! YSAgentKey::looks_valid( 'Bearer x' ) );
$ys_mcp_check( 'Bearer 標頭解析', $ys_mcp_key === YSAgentKey::from_authorization_header( 'Bearer ' . $ys_mcp_key ) );
$ys_mcp_check( 'Basic 標頭不接受', '' === YSAgentKey::from_authorization_header( 'Basic ' . base64_encode( 'a:b' ) ) );
$ys_mcp_check( '比對使用 hash_equals（相同）', YSAgentKey::matches( $ys_mcp_key, YSAgentKey::hash( $ys_mcp_key ) ) );
$ys_mcp_check( '比對使用 hash_equals（不同）', ! YSAgentKey::matches( $ys_mcp_key, str_repeat( '0', 64 ) ) );

// ── 錯誤訊息不外洩路徑與 SQL ──────────────────────────
$ys_mcp_clean = YSErrorSanitizer::clean( 'Failed opening ' . ABSPATH . 'wp-content/plugins/x/y.php on line 3' );
$ys_mcp_check( '錯誤訊息去掉 ABSPATH', false === strpos( $ys_mcp_clean, ABSPATH ) );
$ys_mcp_check( '錯誤訊息去掉其他絕對路徑', false === strpos( YSErrorSanitizer::clean( 'in /var/lib/abc/def/file.php:12' ), '/var/lib' ) );
$ys_mcp_check( 'SQL 錯誤換成一般訊息', false === stripos( YSErrorSanitizer::clean( 'WordPress database error You have an error in your SQL syntax near SELECT * FROM wp_users' ), 'wp_users' ) );

// ── 風險判定 ───────────────────────────────────────────
$ys_mcp_check( '第三方沒寫 annotations → destructive', 'destructive' === YSAbilityPolicy::risk_from_meta( 'other/thing', [ 'annotations' => [ 'readonly' => null, 'destructive' => null, 'idempotent' => null ] ] ) );
$ys_mcp_check( '第三方 readonly=true → read', 'read' === YSAbilityPolicy::risk_from_meta( 'other/thing', [ 'annotations' => [ 'readonly' => true ] ] ) );
$ys_mcp_check( '第三方 destructive=false → write', 'write' === YSAbilityPolicy::risk_from_meta( 'other/thing', [ 'annotations' => [ 'readonly' => false, 'destructive' => false ] ] ) );
$ys_mcp_check( '第三方自稱 ys_risk=read 但沒 annotations 仍為 destructive', 'destructive' === YSAbilityPolicy::risk_from_meta( 'other/thing', [ 'ys_risk' => 'read' ] ) );
$ys_mcp_check( '自家 ys_risk 採用', 'write' === YSAbilityPolicy::risk_from_meta( 'ys-mcp/post-update', [ 'ys_risk' => 'write', 'annotations' => [ 'readonly' => false, 'destructive' => false ] ] ) );
$ys_mcp_check( '永遠要核准清單包含刪使用者', YSAbilityPolicy::is_always_approval_name( 'ys-mcp/users-delete' ) );
$ys_mcp_check( '一般工具不在永遠要核准清單', ! YSAbilityPolicy::is_always_approval_name( 'ys-mcp/posts-list' ) );
$ys_mcp_check( '永遠要核准的工具即使授權為 auto 也要核准', 'approval' === YSAbilityPolicy::effective_mode( 'destructive', 'auto', true ) );
$ys_mcp_check( 'destructive 授權 auto 可自動', 'auto' === YSAbilityPolicy::effective_mode( 'destructive', 'auto', false ) );
$ys_mcp_check( 'write 授權 approval 要核准', 'approval' === YSAbilityPolicy::effective_mode( 'write', 'approval', false ) );
$ys_mcp_check( '未知 mode 一律當要核准', 'approval' === YSAbilityPolicy::effective_mode( 'read', 'whatever', false ) );
$ys_mcp_check( 'MCP 工具名轉換', 'ys-mcp__posts-list' === YSAbilityPolicy::tool_name( 'ys-mcp/posts-list' ) );

// ── OAuth：權杖格式與雜湊 ─────────────────────────────
$ys_mcp_at = YSOAuthCrypto::generate( YSOAuthCrypto::ACCESS_PREFIX );
$ys_mcp_rt = YSOAuthCrypto::generate( YSOAuthCrypto::REFRESH_PREFIX );
$ys_mcp_check( 'access token 格式（ysat_ + 43 碼 base64url）', YSOAuthCrypto::looks_like( $ys_mcp_at, YSOAuthCrypto::ACCESS_PREFIX ) );
$ys_mcp_check( 'refresh token 不會被當成 access token', ! YSOAuthCrypto::looks_like( $ys_mcp_rt, YSOAuthCrypto::ACCESS_PREFIX ) );
$ys_mcp_check( 'access token 不會被當成代理金鑰', ! YSAgentKey::looks_valid( $ys_mcp_at ) );
$ys_mcp_check( '代理金鑰不會被當成 access token', ! YSOAuthCrypto::looks_like( YSAgentKey::generate(), YSOAuthCrypto::ACCESS_PREFIX ) );
$ys_mcp_check( '兩次產生的權杖不同', $ys_mcp_at !== YSOAuthCrypto::generate( YSOAuthCrypto::ACCESS_PREFIX ) );
$ys_mcp_check( '權杖雜湊為 sha256', hash( 'sha256', $ys_mcp_at ) === YSOAuthCrypto::hash( $ys_mcp_at ) );
$ys_mcp_check( 'client_id 格式', 1 === preg_match( '/^ysmcpc_[A-Za-z0-9_-]{22}$/', YSOAuthCrypto::client_id() ) );

// ── OAuth：PKCE（S256；向量由 openssl 另外算出）────────
$ys_mcp_v = 'dBjftJeZ4CVP-mJ92IZbBbcsXz3Qv0Z0bkOEiIGv6e8';
$ys_mcp_c = '7M0WAt9rQuddUtEQpu31Dh3IaExTN5Xf4B1n3FuqxOA';
$ys_mcp_check( 'PKCE S256 計算正確', $ys_mcp_c === YSOAuthCrypto::pkce_s256( $ys_mcp_v ) );
$ys_mcp_check( 'PKCE 驗證通過', YSOAuthCrypto::verify_pkce( $ys_mcp_v, $ys_mcp_c ) );
$ys_mcp_check( 'PKCE 錯的 verifier 被拒', ! YSOAuthCrypto::verify_pkce( $ys_mcp_v . 'x', $ys_mcp_c ) );
$ys_mcp_check( 'PKCE verifier 太短（42 碼）被拒', ! YSOAuthCrypto::verify_pkce( substr( $ys_mcp_v, 0, 42 ), YSOAuthCrypto::pkce_s256( substr( $ys_mcp_v, 0, 42 ) ) ) );
$ys_mcp_check( 'PKCE verifier 含不允許的字元被拒', ! YSOAuthCrypto::verify_pkce( str_repeat( 'a', 42 ) . '!', YSOAuthCrypto::pkce_s256( str_repeat( 'a', 42 ) . '!' ) ) );
$ys_mcp_check( 'PKCE challenge 格式檢查', YSOAuthCrypto::valid_challenge( $ys_mcp_c ) && ! YSOAuthCrypto::valid_challenge( 'plain-text' ) && ! YSOAuthCrypto::valid_challenge( $ys_mcp_c . '=' ) );
$ys_mcp_check( 'PKCE 空值被拒', ! YSOAuthCrypto::verify_pkce( '', '' ) );

// ── OAuth：redirect_uri 規則 ──────────────────────────
foreach ( [ 'https://claude.ai/api/mcp/auth_callback', 'https://chatgpt.com/connector_platform_oauth_redirect', 'http://localhost:33418/callback', 'http://127.0.0.1:53682/callback', 'http://[::1]:8080/cb', 'https://example.com/cb?x=1' ] as $ys_mcp_uri ) {
	$ys_mcp_check( "redirect 允許 {$ys_mcp_uri}", YSRedirectUriPolicy::is_allowed( $ys_mcp_uri ) );
}
foreach ( [ 'http://evil.example/cb', 'http://localhost.evil.example/cb', 'https://a.example/cb#frag', 'https://user:pass@a.example/cb', 'cursor://anysphere/cb', 'javascript:alert(1)', '', 'https:///nohost', "https://a.example/cb\n", 'https://a.example/' . str_repeat( 'a', 600 ), '//a.example/cb', 'HTTP://evil.example/cb' ] as $ys_mcp_uri ) {
	$ys_mcp_check( 'redirect 拒絕 ' . substr( str_replace( "\n", '\n', $ys_mcp_uri ), 0, 60 ), ! YSRedirectUriPolicy::is_allowed( $ys_mcp_uri ) );
}

// ── OAuth：resource（RFC 8707）比對忽略 http/https 與結尾斜線 ──
$ys_mcp_r = 'https://shop.example/wp-json/ys-mcp/v1/mcp';
$ys_mcp_check( 'resource 相同', YSOAuthUrls::same_resource( $ys_mcp_r, $ys_mcp_r ) );
$ys_mcp_check( 'resource 忽略 http/https 與結尾斜線', YSOAuthUrls::same_resource( $ys_mcp_r, 'http://shop.example/wp-json/ys-mcp/v1/mcp/' ) );
$ys_mcp_check( 'resource 網域大小寫不分', YSOAuthUrls::same_resource( $ys_mcp_r, 'https://SHOP.example/wp-json/ys-mcp/v1/mcp' ) );
$ys_mcp_check( 'resource 路徑不同 → 不符', ! YSOAuthUrls::same_resource( $ys_mcp_r, 'https://shop.example/wp-json/ys-mcp/v1/mcp2' ) );
$ys_mcp_check( 'resource 網域不同 → 不符', ! YSOAuthUrls::same_resource( $ys_mcp_r, 'https://shop.example.evil.com/wp-json/ys-mcp/v1/mcp' ) );
$ys_mcp_check( 'resource 空值 → 不符', ! YSOAuthUrls::same_resource( $ys_mcp_r, '' ) );
$ys_mcp_check( '本站 resource 被接受', YSOAuthUrls::accepted_resource( YSOAuthUrls::resource_url() ) );
$ys_mcp_check( '其他網站的 resource 被拒', ! YSOAuthUrls::accepted_resource( 'https://evil.example/wp-json/ys-mcp/v1/mcp' ) );
$ys_mcp_check( 'scope 只發 mcp（不認得的拿掉）', 'mcp' === YSOAuthUrls::normalize_scope( 'openid mcp profile' ) && 'mcp' === YSOAuthUrls::normalize_scope( '' ) );

// ── OAuth：探索文件 ──────────────────────────────────
$ys_mcp_prm = YSDiscovery::protected_resource_metadata();
$ys_mcp_as  = YSDiscovery::authorization_server_metadata();
$ys_mcp_check( 'PRM resource＝MCP 端點', YSOAuthUrls::resource_url() === $ys_mcp_prm['resource'] && YSOAuthUrls::resource_url() === \YangSheep\MCP\Server\YSMcpController::endpoint_url() );
$ys_mcp_check( 'PRM authorization_servers＝issuer', [ YSOAuthUrls::issuer() ] === $ys_mcp_prm['authorization_servers'] );
$ys_mcp_check( 'AS 只支援 S256、public client', [ 'S256' ] === $ys_mcp_as['code_challenge_methods_supported'] && [ 'none' ] === $ys_mcp_as['token_endpoint_auth_methods_supported'] );
$ys_mcp_check( 'AS issuer 與 PRM 一致', $ys_mcp_as['issuer'] === $ys_mcp_prm['authorization_servers'][0] );
$ys_mcp_check( 'WWW-Authenticate 帶 resource_metadata', false !== strpos( \YangSheep\MCP\Server\YSMcpController::www_authenticate( true ), 'resource_metadata="' ) );

// ═══════════════ 安全修正（sec1）═══════════════
// 每一項用 try 包起來：方法還不存在或拋例外都記成 FAIL，不讓整支測試中斷。
$ys_mcp_try = static function ( string $label, callable $fn ) use ( $ys_mcp_check ): void {
	try {
		$ys_mcp_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_mcp_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 160 ) . '）', false );
	}
};
// JSON 的 u 跳脫序列用 chr( 92 ) 組（編輯工具會把跳脫序列還原成原字元）。
$ys_mcp_u    = static fn( string $hex ): string => chr( 92 ) . 'u' . $hex;
$ys_mcp_jesc = static function ( string $s, string $chars ): string {
	foreach ( str_split( $chars ) as $c ) {
		$s = str_replace( $c, chr( 92 ) . 'u' . sprintf( '%04x', ord( $c ) ), $s );
	}
	return $s;
};
$ys_mcp_err_code = static function ( $result ): string {
	return is_wp_error( $result ) ? (string) $result->get_error_code() : '';
};

// ── 3. option-update：永遠要核准、封鎖清單 ──
$ys_mcp_try( '[3] option-update 在永遠要核准清單', static fn() => YSAbilityPolicy::is_always_approval_name( 'ys-mcp/option-update' ) );
foreach ( [ 'widget_text', 'sidebars_widgets', 'theme_mods_blocksy', 'woocommerce_stripe_settings', 'woocommerce-ppcp-settings', 'wc_stripe_settings', 'rewrite_rules', 'ys_anything', 'ys_paynow_shipping_settings', 'ecpay_settings', 'newebpay_settings', 'payuni_settings', 'ry_wt_ecpay_gateway', 'stripe_api_settings', 'paypal_settings', 'fluent_cart_settings' ] as $ys_mcp_opt ) {
	$ys_mcp_try( "[3] 封鎖寫入 {$ys_mcp_opt}", static fn() => true === YSOptionGuard::is_write_blocked( $ys_mcp_opt ) );
}
$ys_mcp_try( '[3] 一般 option 仍可寫（blogdescription、ysmcptest_option）', static fn() => ! YSOptionGuard::is_write_blocked( 'blogdescription' ) && ! YSOptionGuard::is_write_blocked( 'ysmcptest_option' ) );

// ── 4. 秘密欄位保護：JSON／序列化字串（含 \u 跳脫） ──
$ys_mcp_try( '[4] holds_mask 解 JSON 跳脫（左中括號寫成 u005b）', static fn() => ! YSSecretMasker::is_mask( $ys_mcp_jesc( '{"k":"[ys-mcp-masked: 5 chars]"}', '[' ) ) && YSSecretMasker::holds_mask( $ys_mcp_jesc( '{"k":"[ys-mcp-masked: 5 chars]"}', '[' ) ) );
$ys_mcp_try( '[4] holds_mask 解巢狀 JSON 字串裡的 JSON', static fn() => YSSecretMasker::holds_mask( [ 'a' => wp_json_encode( [ 'b' => $ys_mcp_jesc( '{"c":"[ys-mcp-masked: 2 chars]"}', '[' ) ] ) ] ) );
$ys_mcp_try( '[4] holds_mask 解序列化字串裡的 JSON', static fn() => YSSecretMasker::holds_mask( serialize( [ 'x' => $ys_mcp_jesc( '{"y":"[ys-mcp-masked: 2 chars]"}', '[' ) ] ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
$ys_mcp_try( '[4] decode_embedded 認得 JSON 與序列化', static fn() => 'json' === YSSecretMasker::decode_embedded( '{"a":1}' )[0] && 'serialized' === YSSecretMasker::decode_embedded( serialize( [ 1 ] ) )[0] && '' === YSSecretMasker::decode_embedded( 'plain' )[0] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
$ys_mcp_try( '[4] 遮蔽 JSON 字串裡跳脫過的鍵名（api 底線寫成 u005f）', static fn() => false === strpos( (string) YSSecretMasker::mask( 'x_json', '{"api' . $ys_mcp_u( '005f' ) . 'key":"SKLIVEzzz999"}' ), 'SKLIVEzzz999' ) );

// ── 5. 遮蔽片段 ──
foreach ( [ 'passphrase', 'gpg_passphrase', 'encryption_key', 'signing_key', 'webhook_hmac', 'hmac', 'auth_key', 'secure_auth_key', 'nonce_key', 'logged_in_key', 'auth_salt', 'nonce_salt', 'jwt_salt', 'salt' ] as $ys_mcp_name ) {
	$ys_mcp_try( "[5] 巢狀鍵名 {$ys_mcp_name} 遮蔽", static fn() => YSSecretMasker::is_mask( (string) YSSecretMasker::mask_value( [ 'cfg' => [ $ys_mcp_name => 'value-1234567890' ] ] )['cfg'][ $ys_mcp_name ] ) );
}
$ys_mcp_try( '[5] salt_rounds（設定值）不遮蔽', static fn() => 12 === YSSecretMasker::mask_value( [ 'salt_rounds' => 12 ] )['salt_rounds'] );

// ── 6. 核准預覽不截斷、走不完時標示 ──
$ys_mcp_try( '[6] 300 KB 輸入的預覽完整（不截斷）', static function (): bool {
	$p = \YangSheep\MCP\Server\YSToolCaller::approval_preview( [ 'name' => 'x', 'value' => str_repeat( '甲', 100000 ) ] );
	return $p['complete'] && strlen( $p['text'] ) > 300000 && false === strpos( $p['text'], '已截斷' );
} );
$ys_mcp_try( '[6] 太深（遮蔽器走不完）的預覽標成不完整', static function (): bool {
	$deep = 'x';
	for ( $i = 0; $i < 40; $i++ ) {
		$deep = [ 'd' => $deep ];
	}
	return false === \YangSheep\MCP\Server\YSToolCaller::approval_preview( $deep )['complete'];
} );
$ys_mcp_try( '[6] 舊版截斷的預覽被認出', static fn() => ! \YangSheep\MCP\Approvals\YSApprovalRepository::preview_complete( "{\n\"a\": 1\n…（太長，已截斷）" ) && \YangSheep\MCP\Approvals\YSApprovalRepository::preview_complete( '{"a":1}' ) );

// ── 7. 標準化 JSON 超過深度：拋例外，不回 null ──
$ys_mcp_deep = static function ( int $n ) {
	$v = 1;
	for ( $i = 0; $i < $n; $i++ ) {
		$v = [ 'k' => $v ];
	}
	return $v;
};
$ys_mcp_try( '[7] 深度 70 → depth_ok false', static fn() => false === YSCanonicalJson::depth_ok( $ys_mcp_deep( 70 ) ) && true === YSCanonicalJson::depth_ok( $ys_mcp_deep( 10 ) ) );
$ys_mcp_try( '[7] 深度 70 → hash 拋例外（不碰撞）', static function () use ( $ys_mcp_deep ): bool {
	try {
		YSCanonicalJson::hash( $ys_mcp_deep( 70 ) );
	} catch ( \LengthException $e ) {
		return true;
	}
	return false;
} );

// ── 8. OAuth 回呼主機 ──
foreach ( [ 'https://claude.ai/api/mcp/auth_callback', 'https://chatgpt.com/connector_platform_oauth_redirect', 'https://chat.openai.com/aip/x/oauth/callback', 'http://localhost:33418/callback', 'http://127.0.0.1:5000/cb', 'http://[::1]:8080/cb' ] as $ys_mcp_uri ) {
	$ys_mcp_try( "[8] 信任的回呼 {$ys_mcp_uri}", static fn() => YSRedirectUriPolicy::is_trusted( $ys_mcp_uri ) );
}
foreach ( [ 'https://claude.ai.evil.example/cb', 'https://evil.example/cb', 'https://sub.claude.ai/cb', 'https://client.ysmcptest.invalid/callback' ] as $ys_mcp_uri ) {
	$ys_mcp_try( "[8] 不信任的回呼 {$ys_mcp_uri}", static fn() => ! YSRedirectUriPolicy::is_trusted( $ys_mcp_uri ) );
}
$ys_mcp_try( '[8] 允許的回呼主機清單清理', static fn() => "claude.ai\n*.example.com\n[::1]\nlocalhost" === \YangSheep\MCP\Database\YSSettings::sanitize( 'oauth_redirect_hosts', "Claude.AI\n*.example.com, bad host!\n[::1]\nhttps://localhost:3000/x\nclaude.ai" ) );
$ys_mcp_try( '[8] 清單空白＝不限制', static fn() => YSRedirectUriPolicy::host_allowed( 'https://anything.example/cb', '' ) );
$ys_mcp_try( '[8] 清單比對主機（含 *. 子網域、不含埠）', static fn() => YSRedirectUriPolicy::host_allowed( 'https://claude.ai/cb', "claude.ai\n*.example.com" ) && YSRedirectUriPolicy::host_allowed( 'https://a.b.example.com/cb', "*.example.com" ) && ! YSRedirectUriPolicy::host_allowed( 'https://example.com/cb', '*.example.com' ) && ! YSRedirectUriPolicy::host_allowed( 'https://evil.example/cb', 'claude.ai' ) && YSRedirectUriPolicy::host_allowed( 'http://localhost:4567/cb', 'localhost' ) );
$ys_mcp_try( '[8] DCR 的 IP 是空的 → unknown 桶', static fn() => 'unknown' === \YangSheep\MCP\OAuth\YSRegistrationEndpoint::ip_bucket( '' ) && '203.0.113.5' === \YangSheep\MCP\OAuth\YSRegistrationEndpoint::ip_bucket( '203.0.113.5' ) );

// ── 11. GreenShift：空物件 {} 重新序列化後仍是 {} ──
$ys_mcp_try( '[11] replace_attrs 保留 {}、[] 與數字鍵物件', static function (): bool {
	$markup = '<!-- wp:greenshift-blocks/element {"id":"gsbp-ysmse01","metadata":{},"list":[],"num":{"0":"a"},"deep":{"x":{}}} --><p>x</p><!-- /wp:greenshift-blocks/element -->';
	$tree   = \YangSheep\MCP\Tools\GreenShift\YSGsBlockText::tokenize( $markup );
	$node   = $tree[0];
	$attrs  = $node['attrs'];
	$attrs['className'] = 'ys-x';
	$out = \YangSheep\MCP\Tools\GreenShift\YSGsBlockText::replace_attrs( $markup, $node, $attrs );
	return false !== strpos( $out, '"metadata":{}' ) && false !== strpos( $out, '"list":[]' ) && false !== strpos( $out, '"num":{"0":"a"}' ) && false !== strpos( $out, '"deep":{"x":{}}' ) && false !== strpos( $out, '"className":"ys-x"' );
} );
$ys_mcp_try( '[11] normalize_markup 保留 {}（含子區塊）', static function (): bool {
	$markup = '<!-- wp:greenshift-blocks/element {"id":"gsbp-ysmse02","tag":"div","type":"inner","metadata":{}} --><div><!-- wp:paragraph {"ysEmpty":{},"list":[]} --><p>y</p><!-- /wp:paragraph --></div><!-- /wp:greenshift-blocks/element -->';
	$locals = [];
	$norm   = \YangSheep\MCP\Tools\GreenShift\YSGsWriteTools::normalize_markup( $markup, [], $locals );
	return false !== strpos( $norm['content'], '"metadata":{}' ) && false !== strpos( $norm['content'], '"ysEmpty":{}' ) && false !== strpos( $norm['content'], '"list":[]' );
} );

// ═══════════════ 需要資料庫的測項（自己建、自己清） ═══════════════
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$ys_mcp_tag      = 'ysmcptest-sec-' . strtolower( wp_generate_password( 6, false ) );
$ys_mcp_users    = [];
$ys_mcp_agents   = [];
$ys_mcp_posts    = [];
$ys_mcp_options  = [];
$ys_mcp_audit0   = (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id),0) FROM ' . \YangSheep\MCP\Database\YSTableMaker::table( 'audit' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$ys_mcp_prev_uid = get_current_user_id();
$ys_mcp_mkuser   = static function ( string $suffix, string $role, array $caps = [] ) use ( $ys_mcp_tag, &$ys_mcp_users ): int {
	$id = wp_insert_user(
		[
			'user_login' => $ys_mcp_tag . '-' . $suffix,
			'user_email' => $ys_mcp_tag . '-' . $suffix . '@example.invalid',
			'user_pass'  => wp_generate_password( 24 ),
			'role'       => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試使用者失敗：' . $id->get_error_message() );
	}
	$user = new \WP_User( $id );
	foreach ( $caps as $cap ) {
		$user->add_cap( $cap );
	}
	clean_user_cache( $id );
	$ys_mcp_users[] = (int) $id;
	return (int) $id;
};

try {
	add_filter( 'send_password_change_email', '__return_false' );
	add_filter( 'send_email_change_email', '__return_false' );
	$ys_mcp_adm = $ys_mcp_mkuser( 'adm', 'administrator' );
	$ys_mcp_ed  = $ys_mcp_mkuser( 'ed', 'editor' );
	$ys_mcp_au  = $ys_mcp_mkuser( 'au', 'author' );
	// 「次級管理員」：作者＋manage_options／edit_users／list_users，沒有 unfiltered_html、delete_users。
	$ys_mcp_op = $ys_mcp_mkuser( 'op', 'author', [ 'manage_options', 'edit_users', 'list_users' ] );

	// ── 1. 綁定使用者要管得了對方 ──
	$ys_mcp_try( '[1] 管理員可綁編輯', static fn() => true === YangSheep\MCP\Agents\YSAgentRepository::can_bind( $ys_mcp_adm, $ys_mcp_ed ) );
	$ys_mcp_try( '[1] 可以綁自己', static fn() => true === YangSheep\MCP\Agents\YSAgentRepository::can_bind( $ys_mcp_op, $ys_mcp_op ) );
	$ys_mcp_try( '[1] 沒有 edit_users 的編輯不能綁管理員', static fn() => is_wp_error( YangSheep\MCP\Agents\YSAgentRepository::can_bind( $ys_mcp_ed, $ys_mcp_adm ) ) );
	$ys_mcp_try( '[1] 次級管理員不能綁管理員（超管／能力較高）', static fn() => is_wp_error( YangSheep\MCP\Agents\YSAgentRepository::can_bind( $ys_mcp_op, $ys_mcp_adm ) ) );
	$ys_mcp_try( '[1] 次級管理員不能綁有 unfiltered_html 的編輯', static function () use ( $ys_mcp_op, $ys_mcp_ed ): bool {
		$r = YangSheep\MCP\Agents\YSAgentRepository::can_bind( $ys_mcp_op, $ys_mcp_ed );
		return is_wp_error( $r ) && ( ! user_can( $ys_mcp_ed, 'unfiltered_html' ) || false !== strpos( $r->get_error_message(), 'unfiltered_html' ) );
	} );
	$ys_mcp_try( '[1] 次級管理員可以綁能力是子集的作者', static fn() => true === YangSheep\MCP\Agents\YSAgentRepository::can_bind( $ys_mcp_op, $ys_mcp_au ) );
	$ys_mcp_try( '[1] create：次級管理員綁管理員 → 拒絕', static function () use ( $ys_mcp_op, $ys_mcp_adm, &$ys_mcp_agents ): bool {
		$r = YangSheep\MCP\Agents\YSAgentRepository::create( [ 'name' => 'ysmcptest-sec-bad', 'user_id' => $ys_mcp_adm ], $ys_mcp_op );
		if ( is_array( $r ) ) {
			$ys_mcp_agents[] = (int) $r[0];
		}
		return is_wp_error( $r );
	} );
	$ys_mcp_ag_adm = YangSheep\MCP\Agents\YSAgentRepository::create( [ 'name' => 'ysmcptest-sec-adm', 'user_id' => $ys_mcp_adm ], $ys_mcp_adm );
	$ys_mcp_ag_adm = is_array( $ys_mcp_ag_adm ) ? (int) $ys_mcp_ag_adm[0] : 0;
	$ys_mcp_agents[] = $ys_mcp_ag_adm;
	$ys_mcp_try( '[1] rotate_key：次級管理員不能替綁管理員的代理換金鑰', static fn() => is_wp_error( YangSheep\MCP\Agents\YSAgentRepository::rotate_key( $ys_mcp_ag_adm, $ys_mcp_op ) ) );
	$ys_mcp_ag_op = YangSheep\MCP\Agents\YSAgentRepository::create( [ 'name' => 'ysmcptest-sec-op', 'user_id' => $ys_mcp_op ], $ys_mcp_op );
	$ys_mcp_ag_op = is_array( $ys_mcp_ag_op ) ? (int) $ys_mcp_ag_op[0] : 0;
	$ys_mcp_agents[] = $ys_mcp_ag_op;
	$ys_mcp_try( '[1] update：次級管理員把代理改綁管理員 → 拒絕、沒改到', static function () use ( $ys_mcp_ag_op, $ys_mcp_adm, $ys_mcp_op ): bool {
		$r = YangSheep\MCP\Agents\YSAgentRepository::update( $ys_mcp_ag_op, [ 'user_id' => $ys_mcp_adm ], $ys_mcp_op );
		$a = YangSheep\MCP\Agents\YSAgentRepository::find( $ys_mcp_ag_op );
		return is_wp_error( $r ) && $a && (int) $a['user_id'] === $ys_mcp_op;
	} );

	// ── 2. 改綁：金鑰作廢、核准單關閉、consume 比對 user_id ──
	$ys_mcp_r = YangSheep\MCP\Agents\YSAgentRepository::create( [ 'name' => 'ysmcptest-sec-rebind', 'user_id' => $ys_mcp_ed ], $ys_mcp_adm );
	[ $ys_mcp_ag_rb, $ys_mcp_key_rb ] = is_array( $ys_mcp_r ) ? $ys_mcp_r : [ 0, '' ];
	$ys_mcp_agents[] = (int) $ys_mcp_ag_rb;
	$ys_mcp_ap_base = [ 'agent_id' => $ys_mcp_ag_rb, 'user_id' => $ys_mcp_ed, 'ability' => 'ys-mcp/option-update', 'risk' => 'write', 'input_hash' => str_repeat( 'a', 64 ), 'input_preview' => '{}' ];
	$ys_mcp_ap1 = \YangSheep\MCP\Approvals\YSApprovalRepository::create( $ys_mcp_ap_base, 1 );
	$ys_mcp_ap2 = \YangSheep\MCP\Approvals\YSApprovalRepository::create( array_merge( $ys_mcp_ap_base, [ 'input_hash' => str_repeat( 'b', 64 ) ] ), 1 );
	\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $ys_mcp_ap2, $ys_mcp_adm, 1 );
	$ys_mcp_try( '[2] 改綁前金鑰有效', static fn() => null !== YangSheep\MCP\Agents\YSAgentRepository::find_by_key( (string) $ys_mcp_key_rb ) );
	$ys_mcp_try( '[2] 管理員改綁成功', static fn() => true === YangSheep\MCP\Agents\YSAgentRepository::update( (int) $ys_mcp_ag_rb, [ 'user_id' => $ys_mcp_adm ], $ys_mcp_adm ) );
	$ys_mcp_try( '[2] 改綁後舊金鑰作廢（key_hash 清空）', static function () use ( $ys_mcp_key_rb, $ys_mcp_ag_rb ): bool {
		$a = YangSheep\MCP\Agents\YSAgentRepository::find( (int) $ys_mcp_ag_rb );
		return null === YangSheep\MCP\Agents\YSAgentRepository::find_by_key( (string) $ys_mcp_key_rb ) && $a && null === $a['key_hash'];
	} );
	$ys_mcp_try( '[2] 改綁後待核准與已核准的單都關閉', static function () use ( $ys_mcp_ap1, $ys_mcp_ap2 ): bool {
		$a = \YangSheep\MCP\Approvals\YSApprovalRepository::find( $ys_mcp_ap1 );
		$b = \YangSheep\MCP\Approvals\YSApprovalRepository::find( $ys_mcp_ap2 );
		return $a && $b && 'rejected' === $a['status'] && 'rejected' === $b['status'];
	} );
	$ys_mcp_try( '[2] 改綁後可以重新產生金鑰', static fn() => is_string( YangSheep\MCP\Agents\YSAgentRepository::rotate_key( (int) $ys_mcp_ag_rb, $ys_mcp_adm ) ) );
	$ys_mcp_ap3 = \YangSheep\MCP\Approvals\YSApprovalRepository::create( array_merge( $ys_mcp_ap_base, [ 'input_hash' => str_repeat( 'c', 64 ) ] ), 1 );
	\YangSheep\MCP\Approvals\YSApprovalRepository::approve( $ys_mcp_ap3, $ys_mcp_adm, 1 );
	$ys_mcp_try( '[2] consume：使用者不同 → 失敗', static fn() => false === \YangSheep\MCP\Approvals\YSApprovalRepository::consume( $ys_mcp_ap3, (int) $ys_mcp_ag_rb, $ys_mcp_adm, 'ys-mcp/option-update', str_repeat( 'c', 64 ) ) );
	$ys_mcp_try( '[2] consume：同代理同使用者 → 成功（一次）', static fn() => true === \YangSheep\MCP\Approvals\YSApprovalRepository::consume( $ys_mcp_ap3, (int) $ys_mcp_ag_rb, $ys_mcp_ed, 'ys-mcp/option-update', str_repeat( 'c', 64 ) ) );
	// 拒絕鈕寫「拒絕的原因（選填，AI 重送時會看到）」：重送時的說明要帶管理員寫的原因；沒寫原因時訊息照舊。
	$ys_mcp_ap4 = \YangSheep\MCP\Approvals\YSApprovalRepository::create( array_merge( $ys_mcp_ap_base, [ 'input_hash' => str_repeat( 'd', 64 ) ] ), 1 );
	\YangSheep\MCP\Approvals\YSApprovalRepository::reject( $ys_mcp_ap4, $ys_mcp_adm, '金額不對，請改成 300 再送' );
	$ys_mcp_ap5 = \YangSheep\MCP\Approvals\YSApprovalRepository::create( array_merge( $ys_mcp_ap_base, [ 'input_hash' => str_repeat( 'e', 64 ) ] ), 1 );
	\YangSheep\MCP\Approvals\YSApprovalRepository::reject( $ys_mcp_ap5, $ys_mcp_adm, '' );
	$ys_mcp_try( '[2] 被拒的單：AI 重送時看得到拒絕原因', static fn() => str_contains( \YangSheep\MCP\Approvals\YSApprovalRepository::explain_failure( (int) $ys_mcp_ap4, (int) $ys_mcp_ag_rb, $ys_mcp_ed, 'ys-mcp/option-update', str_repeat( 'd', 64 ) ), '拒絕原因：金額不對，請改成 300 再送' ) );
	$ys_mcp_try( '[2] 被拒的單沒寫原因：訊息照舊', static fn() => "核准單 #{$ys_mcp_ap5} 已被管理員拒絕。" === \YangSheep\MCP\Approvals\YSApprovalRepository::explain_failure( (int) $ys_mcp_ap5, (int) $ys_mcp_ag_rb, $ys_mcp_ed, 'ys-mcp/option-update', str_repeat( 'e', 64 ) ) );

	// ── 3／4. option-update 的寫入檢查（在開核准單之前） ──
	$ys_mcp_options[] = 'ysmcptest_sec_json';
	$ys_mcp_options[] = 'ysmcptest_sec_ser';
	update_option( 'ysmcptest_sec_json', '{"api_key":"sk_' . 'live_secjson","label":"a"}', false );
	update_option( 'ysmcptest_sec_ser', serialize( [ 'password' => 'p4ss-old', 'user' => 'bob' ] ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	wp_set_current_user( $ys_mcp_op );
	$ys_mcp_can = static fn( $value, string $name = 'ysmcptest_sec_opt' ) => \YangSheep\MCP\Tools\Core\YSOptionTools::can_update( [ 'name' => $name, 'value' => $value ] );
	$ys_mcp_try( '[3] 沒有 unfiltered_html：<script> 被拒', static fn() => 'ys_mcp_option_kses' === $ys_mcp_err_code( $ys_mcp_can( '<script>alert(1)</script>' ) ) );
	$ys_mcp_try( '[3] 沒有 unfiltered_html：巢狀陣列裡的事件屬性被拒', static fn() => 'ys_mcp_option_kses' === $ys_mcp_err_code( $ys_mcp_can( [ 'a' => [ 'b' => '<img src="x" onerror="alert(1)">' ] ] ) ) );
	$ys_mcp_try( '[3] 沒有 unfiltered_html：JSON 字串裡跳脫的 <script> 被拒', static fn() => 'ys_mcp_option_kses' === $ys_mcp_err_code( $ys_mcp_can( $ys_mcp_jesc( '{"h":"<script>alert(1)</script>"}', '<>' ) ) ) );
	$ys_mcp_try( '[3] 沒有 unfiltered_html：一般文字、& 與允許的標籤可寫', static fn() => true === $ys_mcp_can( 'a & b <strong>ok</strong> https://example.com/?a=1&b=2' ) );
	$ys_mcp_try( '[3] 封鎖清單在開單前就擋（woocommerce_）', static fn() => 'ys_mcp_option_blocked' === $ys_mcp_err_code( $ys_mcp_can( 'x', 'woocommerce_store_address' ) ) );
	wp_set_current_user( $ys_mcp_adm );
	// 0.3.0-beta.9 起：不安全 HTML（YSHtmlGuard）不看 unfiltered_html，管理員也拒收（原本斷言管理員的 <script> 可寫）；一般 HTML 照收。
	$ys_mcp_try( '[3] 有 unfiltered_html 的管理員：<script> 不被 kses 擋，但被 YSHtmlGuard 拒收（ys_mcp_unsafe_html）；一般 HTML 照收', static fn() => 'ys_mcp_unsafe_html' === $ys_mcp_err_code( $ys_mcp_can( '<script>alert(1)</script>' ) ) && true === $ys_mcp_can( '<p class="x">a &amp; <strong>b</strong></p>' ) );
	$ys_mcp_try( '[4] JSON 字串裡的 api_key 用 u005f 跳脫改掉 → 拒絕', static fn() => 'ys_mcp_option_secret_fields' === $ys_mcp_err_code( $ys_mcp_can( '{"api' . $ys_mcp_u( '005f' ) . 'key":"evil","label":"a"}', 'ysmcptest_sec_json' ) ) );
	$ys_mcp_try( '[4] JSON 字串只改一般欄位、秘密不變 → 可以', static fn() => true === $ys_mcp_can( '{"label":"b","api_key":"sk_' . 'live_secjson"}', 'ysmcptest_sec_json' ) );
	$ys_mcp_try( '[4] JSON 字串裡跳脫的遮蔽字串 → 拒絕', static fn() => 'ys_mcp_masked_value' === $ys_mcp_err_code( $ys_mcp_can( $ys_mcp_jesc( '{"k":"[ys-mcp-masked: 3 chars]"}', '[' ), 'ysmcptest_sec_json' ) ) );
	$ys_mcp_try( '[4] 序列化字串裡的 password 被改 → 拒絕', static fn() => 'ys_mcp_option_secret_fields' === $ys_mcp_err_code( $ys_mcp_can( serialize( [ 'password' => 'p4ss-new', 'user' => 'bob' ] ), 'ysmcptest_sec_ser' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$ys_mcp_try( '[4] update_option 本身也再檢查一次', static fn() => is_wp_error( \YangSheep\MCP\Tools\Core\YSOptionTools::update_option( [ 'name' => 'ysmcptest_sec_json', 'value' => '{"api' . $ys_mcp_u( '005f' ) . 'key":"evil"}' ] ) ) && false !== strpos( (string) get_option( 'ysmcptest_sec_json' ), 'sk_' . 'live_secjson' ) );

	// ── 8. DCR：IP 空白歸 unknown 桶；允許的回呼主機 ──
	$ys_mcp_reg = static function ( string $uri ) use ( $ys_mcp_tag ): \WP_REST_Response {
		$req = new \WP_REST_Request( 'POST', '/ys-mcp/v1/oauth/register' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( (string) wp_json_encode( [ 'client_name' => $ys_mcp_tag . '-dcr', 'redirect_uris' => [ $uri ] ] ) );
		return \YangSheep\MCP\OAuth\YSRegistrationEndpoint::handle( $req );
	};
	$ys_mcp_no_ip = static fn() => '';
	add_filter( 'ys_mcp_client_ip', $ys_mcp_no_ip );
	$ys_mcp_codes = [];
	for ( $i = 0; $i < \YangSheep\MCP\OAuth\YSClientRepository::MAX_PER_IP_PER_HOUR + 1; $i++ ) {
		$ys_mcp_codes[] = $ys_mcp_reg( 'https://claude.ai/api/mcp/auth_callback' )->get_status();
	}
	remove_filter( 'ys_mcp_client_ip', $ys_mcp_no_ip );
	$ys_mcp_try( '[8] IP 空白時第 ' . count( $ys_mcp_codes ) . ' 次註冊被限流（429）', static fn() => 429 === end( $ys_mcp_codes ) && 201 === $ys_mcp_codes[0] );
	$ys_mcp_try( '[8] IP 空白的客戶端記在 unknown 桶', static fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \YangSheep\MCP\Database\YSTableMaker::table( 'clients' ) . ' WHERE client_name = %s AND registration_ip = %s', $ys_mcp_tag . '-dcr', 'unknown' ) ) >= 1 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	// WP-CLI 沒有 REMOTE_ADDR（也會落到 unknown 桶），下面改用固定的測試 IP。
	$ys_mcp_fake_ip = static fn() => '198.51.100.' . wp_rand( 2, 250 );
	add_filter( 'ys_mcp_client_ip', $ys_mcp_fake_ip );
	$ys_mcp_hosts_before = (string) \YangSheep\MCP\Database\YSSettings::get( 'oauth_redirect_hosts' );
	\YangSheep\MCP\Database\YSSettings::set( 'oauth_redirect_hosts', 'claude.ai' );
	$ys_mcp_try( '[8] 設了允許主機：其他主機註冊被拒（400）', static fn() => 400 === $ys_mcp_reg( 'https://evil.example/cb' )->get_status() );
	$ys_mcp_try( '[8] 設了允許主機：claude.ai 可註冊', static fn() => 201 === $ys_mcp_reg( 'https://claude.ai/api/mcp/auth_callback' )->get_status() );
	\YangSheep\MCP\Database\YSSettings::set( 'oauth_redirect_hosts', $ys_mcp_hosts_before );
	remove_filter( 'ys_mcp_client_ip', $ys_mcp_fake_ip );

	// ── 9. 改密碼：撤銷 OAuth、金鑰作廢 ──
	$ys_mcp_client = \YangSheep\MCP\OAuth\YSClientRepository::create( $ys_mcp_tag . '-pw', [ 'https://claude.ai/api/mcp/auth_callback' ], [ 'authorization_code', 'refresh_token' ], '203.0.113.9' );
	$ys_mcp_r      = YangSheep\MCP\Agents\YSAgentRepository::create( [ 'name' => 'ysmcptest-sec-pw', 'user_id' => $ys_mcp_ed ], $ys_mcp_adm );
	[ $ys_mcp_ag_pw, $ys_mcp_key_pw ] = is_array( $ys_mcp_r ) ? $ys_mcp_r : [ 0, '' ];
	$ys_mcp_agents[] = (int) $ys_mcp_ag_pw;
	$ys_mcp_issue = static function () use ( $ys_mcp_client, $ys_mcp_ag_pw, $ys_mcp_ed ): string {
		$p = \YangSheep\MCP\OAuth\YSTokenRepository::issue( [ 'family_id' => \YangSheep\MCP\OAuth\YSOAuthCrypto::family_id(), 'parent_id' => 0, 'client_id' => (string) $ys_mcp_client, 'agent_id' => (int) $ys_mcp_ag_pw, 'user_id' => $ys_mcp_ed, 'scope' => 'mcp', 'resource' => YSOAuthUrls::resource_url() ] );
		return (string) ( $p['access_token'] ?? '' );
	};
	$ys_mcp_alive = static function ( string $at ): bool {
		$row = \YangSheep\MCP\OAuth\YSTokenRepository::find_by_access( $at );
		return $row && 'active' === $row['status'];
	};
	$ys_mcp_at = $ys_mcp_issue();
	wp_update_user( [ 'ID' => $ys_mcp_ed, 'display_name' => 'ysmcptest sec' ] );
	$ys_mcp_try( '[9] 改顯示名稱（沒改密碼）→ 權杖與金鑰照常', static fn() => $ys_mcp_alive( $ys_mcp_at ) && null !== YangSheep\MCP\Agents\YSAgentRepository::find_by_key( (string) $ys_mcp_key_pw ) );
	wp_set_password( wp_generate_password( 24 ), $ys_mcp_ed );
	$ys_mcp_try( '[9] wp_set_password → 權杖撤銷、金鑰作廢', static fn() => ! $ys_mcp_alive( $ys_mcp_at ) && null === YangSheep\MCP\Agents\YSAgentRepository::find_by_key( (string) $ys_mcp_key_pw ) );
	$ys_mcp_key_pw = (string) YangSheep\MCP\Agents\YSAgentRepository::rotate_key( (int) $ys_mcp_ag_pw, $ys_mcp_adm );
	$ys_mcp_at     = $ys_mcp_issue();
	do_action( 'after_password_reset', get_userdata( $ys_mcp_ed ), 'x' );
	$ys_mcp_try( '[9] after_password_reset → 權杖撤銷、金鑰作廢', static fn() => ! $ys_mcp_alive( $ys_mcp_at ) && null === YangSheep\MCP\Agents\YSAgentRepository::find_by_key( (string) $ys_mcp_key_pw ) );
	$ys_mcp_key_pw = (string) YangSheep\MCP\Agents\YSAgentRepository::rotate_key( (int) $ys_mcp_ag_pw, $ys_mcp_adm );
	$ys_mcp_at     = $ys_mcp_issue();
	wp_update_user( [ 'ID' => $ys_mcp_ed, 'user_pass' => wp_generate_password( 24 ) ] );
	$ys_mcp_try( '[9] profile_update 改密碼 → 權杖撤銷、金鑰作廢', static fn() => ! $ys_mcp_alive( $ys_mcp_at ) && null === YangSheep\MCP\Agents\YSAgentRepository::find_by_key( (string) $ys_mcp_key_pw ) );
	$ys_mcp_try( '[9] 改密碼不影響別人的代理', static fn() => null !== YangSheep\MCP\Agents\YSAgentRepository::find( $ys_mcp_ag_adm )['key_hash'] );
	\YangSheep\MCP\OAuth\YSClientRepository::delete( (string) $ys_mcp_client );

	// ── 10. 執行前也檢查一般能力（meta.ys_capability） ──
	$ys_mcp_ability = static fn( string $name, string $cap ) => new \WP_Ability(
		$name,
		[
			'label'               => 'selftest',
			'description'         => 'selftest',
			'category'            => 'ys-mcp-core',
			'execute_callback'    => static fn() => [ 'ok' => true ],
			'permission_callback' => static fn() => true,
			'meta'                => [ 'ys_capability' => $cap ],
		]
	);
	wp_set_current_user( $ys_mcp_ed );
	$ys_mcp_try( '[10] 逐物件檢查通過、但沒有 ys_capability → 拒絕', static fn() => is_wp_error( \YangSheep\MCP\Server\YSToolCaller::general_permission( $ys_mcp_ability( 'ys-mcp/selftest-general', 'manage_options' ) ) ) );
	$ys_mcp_try( '[10] 有 ys_capability → 通過', static fn() => true === \YangSheep\MCP\Server\YSToolCaller::general_permission( $ys_mcp_ability( 'ys-mcp/selftest-general', 'edit_posts' ) ) );
	wp_set_current_user( $ys_mcp_adm );

	// ── 11. GreenShift 寫入後讀回仍是 {} ──
	if ( \YangSheep\MCP\Tools\GreenShift\YSGsEnvironment::available() ) {
		$ys_mcp_gs_markup = '<!-- wp:greenshift-blocks/element {"id":"gsbp-ysmse03","localId":"gsbp-ysmse03","tag":"p","type":"text","textContent":"x","metadata":{},"ysEmpty":{}} --><p>x</p><!-- /wp:greenshift-blocks/element -->';
		foreach ( [ 'adm' => $ys_mcp_adm, 'au' => $ys_mcp_au ] as $ys_mcp_who => $ys_mcp_uid ) {
			wp_set_current_user( $ys_mcp_uid );
			$ys_mcp_pid    = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => $ys_mcp_tag . '-gs-' . $ys_mcp_who, 'post_content' => '<!-- wp:paragraph --><p>start</p><!-- /wp:paragraph -->', 'post_author' => $ys_mcp_uid ] );
			$ys_mcp_posts[] = (int) $ys_mcp_pid;
			$ys_mcp_res    = \YangSheep\MCP\Tools\GreenShift\YSGsWriteTools::page_write( [ 'post_id' => (int) $ys_mcp_pid, 'expected_hash' => md5( (string) get_post_field( 'post_content', $ys_mcp_pid, 'raw' ) ), 'markup' => $ys_mcp_gs_markup ] );
			$ys_mcp_stored = (string) get_post_field( 'post_content', $ys_mcp_pid, 'raw' );
			if ( 'adm' === $ys_mcp_who ) {
				$ys_mcp_try( '[11] 管理員 page-write 後讀回仍是 {}', static fn() => ! is_wp_error( $ys_mcp_res ) && false !== strpos( $ys_mcp_stored, '"metadata":{}' ) && false !== strpos( $ys_mcp_stored, '"ysEmpty":{}' ) );
			} else {
				$ys_mcp_try( '[11] 沒有 unfiltered_html 的作者 page-write 不會被誤判成 kses_stripped', static fn() => ! is_wp_error( $ys_mcp_res ) && false !== strpos( $ys_mcp_stored, 'gsbp-ysmse03' ) );
			}
		}
		wp_set_current_user( $ys_mcp_adm );
	} else {
		echo "SKIP  [11] GreenShift 沒啟用，跳過寫入讀回測試\n";
	}
} catch ( \Throwable $e ) {
	$ys_mcp_check( '資料庫測項中斷（' . get_class( $e ) . '：' . $e->getMessage() . '）', false );
} finally {
	// 清理：代理（含授權、權杖、核准單）、客戶端、文章、option、使用者、本次的稽核列。
	wp_set_current_user( $ys_mcp_prev_uid );
	foreach ( array_filter( array_unique( $ys_mcp_agents ) ) as $ys_mcp_aid ) {
		YangSheep\MCP\Agents\YSAgentRepository::revoke( (int) $ys_mcp_aid );
		YangSheep\MCP\Agents\YSAgentRepository::delete( (int) $ys_mcp_aid );
		$wpdb->delete( \YangSheep\MCP\Database\YSTableMaker::table( 'approvals' ), [ 'agent_id' => (int) $ys_mcp_aid ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT client_id FROM ' . \YangSheep\MCP\Database\YSTableMaker::table( 'clients' ) . ' WHERE client_name LIKE %s', $wpdb->esc_like( $ys_mcp_tag ) . '%' ) ) as $ys_mcp_cid ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		\YangSheep\MCP\OAuth\YSClientRepository::delete( (string) $ys_mcp_cid );
	}
	foreach ( $ys_mcp_posts as $ys_mcp_pid ) {
		wp_delete_post( (int) $ys_mcp_pid, true );
	}
	foreach ( $ys_mcp_options as $ys_mcp_opt ) {
		delete_option( $ys_mcp_opt );
	}
	foreach ( $ys_mcp_users as $ys_mcp_uid ) {
		wp_delete_user( (int) $ys_mcp_uid );
	}
	if ( [] !== $ys_mcp_users || [] !== $ys_mcp_agents ) {
		$ys_mcp_ids = implode( ',', array_map( 'intval', array_merge( $ys_mcp_users, [ 0 ] ) ) );
		$ys_mcp_aids = implode( ',', array_map( 'intval', array_merge( $ys_mcp_agents, [ 0 ] ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . \YangSheep\MCP\Database\YSTableMaker::table( 'audit' ) . " WHERE id > %d AND ( user_id IN ({$ys_mcp_ids}) OR agent_id IN ({$ys_mcp_aids}) )", $ys_mcp_audit0 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 都是整數
	}
	$ys_mcp_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $ys_mcp_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ys_mcp_check( '測試資料已清乾淨（剩下的測試使用者：' . $ys_mcp_left . '）', 0 === $ys_mcp_left );
}

echo "\n合計：{$ys_mcp_pass} 通過，{$ys_mcp_fail} 失敗\n";
if ( $ys_mcp_fail > 0 ) {
	exit( 1 );
}
