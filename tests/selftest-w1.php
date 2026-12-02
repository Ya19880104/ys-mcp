<?php
/**
 * YS MCP v0.2 W1（WordPress 核心全支援＋受控 REST 通道）自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-w1.php
 * 涵蓋：1 工具註冊（數量、子類別、annotations、ys_risk、destructive 都有驗證與預覽、永遠核准清單）、
 * 2 REST 路由（樣板轉換、前綴比對、封鎖清單、授權比對、解析、可否授權、路徑格式、回應截斷）、
 * 3 動態政策（正規化、只認本外掛、授權存 auto）、4 SSRF（位址、主機名、網址）、5 SVG 淨化、
 * 6 區塊屬性驗證與標記檢查、7 debug.log 遮蔽、排程與暫存保護名單、8 使用者角色（防提權）、
 * 9 時區解析、選單網址、email 遮蔽、10 資料表版本與欄位。
 * 需要資料庫的測項自己建、自己清（使用者、角色前綴 ysmcpw1-）。任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\Core\YSMaintenanceTools;
use YangSheep\MCP\Tools\Core\YSMediaUploader;
use YangSheep\MCP\Tools\Core\YSMenuTools;
use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\Core\YSSettingsTools;
use YangSheep\MCP\Tools\Core\YSSvgSanitizer;
use YangSheep\MCP\Tools\Core\YSUserTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

$ys_w1_fail  = 0;
$ys_w1_pass  = 0;
$ys_w1_check = static function ( string $label, bool $ok ) use ( &$ys_w1_fail, &$ys_w1_pass ): void {
	if ( $ok ) {
		++$ys_w1_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_w1_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_w1_try = static function ( string $label, callable $fn ) use ( $ys_w1_check ): void {
	try {
		$ys_w1_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_w1_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 200 ) . '）', false );
	}
};

foreach ( [ YSRestRoutes::class, YSRestTools::class, YSMediaUploader::class, YSSvgSanitizer::class, YSBlockTools::class, YSUserTools::class, YSMaintenanceTools::class ] as $ys_w1_class ) {
	if ( ! class_exists( $ys_w1_class ) ) {
		echo "FAIL  類別不存在：{$ys_w1_class}\n";
		exit( 1 );
	}
}

// 用一個管理員身分跑（角色檢查、REST 解析要有目前使用者）。
$ys_w1_admins = get_users(
	[
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	]
);
wp_set_current_user( (int) ( $ys_w1_admins[0] ?? 0 ) );

// ═══════════════ 1. 工具註冊 ═══════════════
$ys_w1_core = YSPackRegistry::active_packs()['core'] ?? null;
$ys_w1_defs = $ys_w1_core ? $ys_w1_core->abilities() : [];
$ys_w1_check( '[1] core 包至少 90 個工具（W1 的 90 個；0.3.0-beta.1 起另加 SKILLS 工具，' . count( $ys_w1_defs ) . '）', count( $ys_w1_defs ) >= 90 );
$ys_w1_try(
	'[1] 每個工具都已註冊、有 annotations 與 ys_risk；destructive 都有 ys_validate 與 ys_preview',
	static function () use ( $ys_w1_core, $ys_w1_defs ): bool {
		$bad = [];
		foreach ( array_keys( $ys_w1_defs ) as $action ) {
			$name    = $ys_w1_core->ability_name( (string) $action );
			$ability = wp_get_ability( $name );
			if ( ! $ability instanceof \WP_Ability ) {
				$bad[] = $name . '（沒註冊）';
				continue;
			}
			$risk = (string) $ability->get_meta_item( 'ys_risk', '' );
			$ann  = (array) $ability->get_meta_item( 'annotations', [] );
			if ( ! isset( YSAbilityPolicy::RISK_LABELS[ $risk ] ) || ! array_key_exists( 'readonly', $ann ) || ! array_key_exists( 'destructive', $ann ) ) {
				$bad[] = $name . '（annotations／ys_risk）';
			}
			if ( YSAbilityPolicy::RISK_DESTRUCTIVE === $risk && ! YSAbilityPolicy::is_dynamic( $ability )
				&& ( ! is_callable( $ability->get_meta_item( 'ys_validate', null ) ) || ! is_callable( $ability->get_meta_item( 'ys_preview', null ) ) ) ) {
				$bad[] = $name . '（destructive 缺 validate／preview）';
			}
		}
		if ( [] !== $bad ) {
			echo '      ' . implode( '、', $bad ) . "\n";
		}
		return [] === $bad;
	}
);
$ys_w1_try(
	'[1] 子類別：區塊、選單、REST 等工具在各自的類別',
	static fn() => 'ys-mcp-core-blocks' === wp_get_ability( 'ys-mcp/block-update' )->get_category()
		&& 'ys-mcp-core-menus' === wp_get_ability( 'ys-mcp/navigation-update' )->get_category()
		&& 'ys-mcp-core-rest' === wp_get_ability( 'ys-mcp/rest-request' )->get_category()
		&& 'ys-mcp-core' === wp_get_ability( 'ys-mcp/post-duplicate' )->get_category()
		&& null !== wp_get_ability_category( 'ys-mcp-core-users' )
);
$ys_w1_try(
	'[1] 永遠要核准：user-create／user-role-update／password-reset／plugin-*／theme-activate／cron-event-run',
	static function (): bool {
		foreach ( [ 'user-create', 'user-role-update', 'user-password-reset-send', 'plugin-activate', 'plugin-deactivate', 'plugin-update', 'theme-activate', 'theme-update', 'cron-event-run' ] as $action ) {
			$ability = wp_get_ability( 'ys-mcp/' . $action );
			if ( ! $ability instanceof \WP_Ability || ! YSAbilityPolicy::is_always_approval( $ability ) || YSAbilityPolicy::MODE_APPROVAL !== YSAbilityPolicy::sanitize_mode( 'ys-mcp/' . $action, 'auto' ) ) {
				echo "      {$action}\n";
				return false;
			}
		}
		return true;
	}
);
$ys_w1_try( '[1] 一般寫入工具預設自動（site-identity-update、block-update）', static fn() => YSAbilityPolicy::MODE_AUTO === YSAbilityPolicy::sanitize_mode( 'ys-mcp/site-identity-update', 'auto' ) && YSAbilityPolicy::MODE_AUTO === YSAbilityPolicy::sanitize_mode( 'ys-mcp/block-update', 'auto' ) );

// ═══════════════ 2. REST 路由 ═══════════════
$ys_w1_try( '[2] 樣板：(?P<id>[\d]+) → {id}', static fn() => '/wp/v2/posts/{id}' === YSRestRoutes::to_template( '/wp/v2/posts/(?P<id>[\d]+)' ) );
$ys_w1_try( '[2] 樣板：巢狀群組', static fn() => '/wp/v2/plugins/{plugin}' === YSRestRoutes::to_template( '/wp/v2/plugins/(?P<plugin>[^.\/]+(?:\/[^.\/]+)?)' ) );
$ys_w1_try( '[2] 樣板：多個參數與無名群組', static fn() => '/wp/v2/posts/{parent}/revisions/{id}' === YSRestRoutes::to_template( '/wp/v2/posts/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' ) && '/foo/v1/x' === YSRestRoutes::to_template( '/foo/v1/x(?:/)?' ) );
$ys_w1_try( '[2] 前綴只認 / 分段：/wp/v2/posts 涵蓋 /wp/v2/posts/{id}，/wp/v2/post 不涵蓋 /wp/v2/posts', static fn() => YSRestRoutes::covers( '/wp/v2/posts', '/wp/v2/posts/{id}' ) && YSRestRoutes::covers( '/wp/v2/posts', '/wp/v2/posts' ) && ! YSRestRoutes::covers( '/wp/v2/post', '/wp/v2/posts' ) && YSRestRoutes::covers( '/wp/v2', '/wp/v2/pages/{id}' ) );
$ys_w1_try(
	'[2] 全部方法封鎖：/ys-mcp、/wp-abilities、/mcp、/batch、/oembed、/wp/v2/settings、/jwt-auth、application-passwords、autosaves',
	static function (): bool {
		foreach ( [ '/ys-mcp/v1/mcp', '/wp-abilities/v1/abilities', '/mcp/mcp-adapter-default-server', '/mosmcp/v1', '/batch/v1', '/oembed/1.0/embed', '/wp/v2/settings', '/jwt-auth/v1/token', '/simple-jwt-login/v1/auth', '/wp/v2/users/{user_id}/application-passwords', '/wp/v2/posts/{id}/autosaves' ] as $route ) {
			if ( '' === YSRestRoutes::blocked( $route, 'GET' ) ) {
				echo "      沒擋：GET {$route}\n";
				return false;
			}
		}
		return true;
	}
);
$ys_w1_try( '[2] /mcpx 這種不同分段的不算 /mcp', static fn() => '' === YSRestRoutes::blocked( '/mcpx/v1/x', 'GET' ) );
$ys_w1_try( '[2] 只准 GET：/wp/v2/users、plugins、themes', static fn() => '' === YSRestRoutes::blocked( '/wp/v2/users', 'GET' ) && '' !== YSRestRoutes::blocked( '/wp/v2/users/{id}', 'POST' ) && '' !== YSRestRoutes::blocked( '/wp/v2/users/{id}', 'DELETE' ) && '' !== YSRestRoutes::blocked( '/wp/v2/plugins', 'POST' ) && '' !== YSRestRoutes::blocked( '/wp/v2/themes', 'PATCH' ) && '' === YSRestRoutes::blocked( '/wp/v2/plugins', 'GET' ) );
$ys_w1_try(
	'[2] 寫入封鎖字：install／activate／refund／capture／charge／payout／password／token／secret／api-key／credential／blueprint／checkout',
	static function (): bool {
		foreach ( [ '/x/v1/install', '/x/v1/plugins/activate', '/wc/v3/orders/{id}/refunds', '/x/v1/capture', '/x/v1/charge', '/x/v1/payout', '/x/v1/password', '/x/v1/token', '/x/v1/secret', '/x/v1/api-key', '/x/v1/credentials', '/wc-admin/blueprint/import', '/wc/store/v1/checkout' ] as $route ) {
			if ( '' === YSRestRoutes::blocked( $route, 'POST' ) || '' === YSRestRoutes::blocked( $route, 'DELETE' ) ) {
				echo "      沒擋：{$route}\n";
				return false;
			}
			if ( '' !== YSRestRoutes::blocked( $route, 'GET' ) && false === strpos( $route, 'batch' ) ) {
				echo "      GET 也被擋：{$route}\n";
				return false;
			}
		}
		return true;
	}
);
$ys_w1_try( '[2] 一般路由三種方法都不封鎖', static fn() => '' === YSRestRoutes::blocked( '/wp/v2/posts/{id}', 'GET' ) && '' === YSRestRoutes::blocked( '/wp/v2/posts/{id}', 'PUT' ) && '' === YSRestRoutes::blocked( '/wp/v2/posts/{id}', 'DELETE' ) );
$ys_w1_try( '[2] 方法類別：PUT／PATCH 算 POST，HEAD／OPTIONS 不支援', static fn() => 'POST' === YSRestRoutes::category( 'put' ) && 'POST' === YSRestRoutes::category( 'PATCH' ) && '' === YSRestRoutes::category( 'HEAD' ) && '' !== YSRestRoutes::blocked( '/wp/v2/posts', 'OPTIONS' ) );
$ys_w1_try(
	'[2] filter ys_mcp_rest_route_blocked 只能加封鎖',
	static function (): bool {
		$add  = static fn( $reason, $route ) => '/wp/v2/pages' === $route ? '測試封鎖' : $reason;
		$free = static fn() => '';
		add_filter( 'ys_mcp_rest_route_blocked', $add, 10, 2 );
		add_filter( 'ys_mcp_rest_route_blocked', $free, 99 );
		$ok = '' === YSRestRoutes::blocked( '/wp/v2/pages', 'GET' ) && '' !== YSRestRoutes::blocked( '/ys-mcp/v1/mcp', 'GET' );
		remove_filter( 'ys_mcp_rest_route_blocked', $free, 99 );
		$ok = $ok && '測試封鎖' === YSRestRoutes::blocked( '/wp/v2/pages', 'GET' );
		remove_filter( 'ys_mcp_rest_route_blocked', $add, 10 );
		return $ok && '' === YSRestRoutes::blocked( '/wp/v2/pages', 'GET' );
	}
);
$ys_w1_try(
	'[2] 授權比對取最長、方法類別要對',
	static function (): bool {
		$grants = [
			'GET /wp/v2'          => 'approval',
			'GET /wp/v2/posts'    => 'auto',
			'DELETE /wp/v2/posts' => 'approval',
		];
		$a = YSRestRoutes::match_grant( $grants, 'GET', '/wp/v2/posts/{id}' );
		$b = YSRestRoutes::match_grant( $grants, 'GET', '/wp/v2/pages/{id}' );
		$c = YSRestRoutes::match_grant( $grants, 'POST', '/wp/v2/posts/{id}' );
		$d = YSRestRoutes::match_grant( $grants, 'GET', '/wp/v2x/posts' );
		return [ 'GET /wp/v2/posts', 'auto' ] === $a && [ 'GET /wp/v2', 'approval' ] === $b && null === $c && null === $d;
	}
);
$ys_w1_try( '[2] 路由鍵格式', static fn() => YSGrantRepository::is_route_key( 'GET /wp/v2/posts' ) && YSGrantRepository::is_route_key( 'DELETE /wp/v2/posts/{id}' ) && ! YSGrantRepository::is_route_key( 'PUT /wp/v2/posts' ) && ! YSGrantRepository::is_route_key( 'GET wp/v2' ) && ! YSGrantRepository::is_route_key( 'ys-mcp/posts-list' ) );
$ys_w1_try(
	'[2] 解析照分派順序：/wp/v2/posts/1 → /wp/v2/posts/{id}；/wp/v2/settings 解析得到但被封鎖',
	static function (): bool {
		$a = YSRestRoutes::resolve( 'GET', '/wp/v2/posts/1' );
		$b = YSRestRoutes::resolve( 'POST', '/wp/v2/settings' );
		$c = YSRestRoutes::resolve( 'GET', '/nope-ysmcpw1/v1/x' );
		return is_array( $a ) && '/wp/v2/posts/{id}' === $a['template'] && '1' === ( $a['url_params']['id'] ?? '' )
			&& is_array( $b ) && '/wp/v2/settings' === $b['template'] && '' !== YSRestRoutes::blocked( $b['template'], 'POST' )
			&& null === $c;
	}
);
$ys_w1_try( '[2] 可授權：/wp/v2/posts、/wp/v2（namespace 根）；不行：/ys-mcp/v1、POST /wp/v2/users、不存在的路由、壞格式', static fn() => true === YSRestRoutes::grantable( 'GET', '/wp/v2/posts' ) && true === YSRestRoutes::grantable( 'POST', '/wp/v2' ) && is_wp_error( YSRestRoutes::grantable( 'GET', '/ys-mcp/v1' ) ) && is_wp_error( YSRestRoutes::grantable( 'POST', '/wp/v2/users' ) ) && 'ys_mcp_route_unknown' === YSRestRoutes::grantable( 'GET', '/nope-ysmcpw1/v1' )->get_error_code() && is_wp_error( YSRestRoutes::grantable( 'PUT', '/wp/v2/posts' ) ) );
$ys_w1_try( '[2] 路徑格式：拒 ?、#、..、反斜線、/wp-json、不是 / 開頭', static fn() => YSRestTools::path_ok( '/wp/v2/posts/1' ) && YSRestTools::path_ok( '/wp/v2/templates/theme//home' ) && ! YSRestTools::path_ok( '/wp/v2/posts?x=1' ) && ! YSRestTools::path_ok( '/wp/v2/#x' ) && ! YSRestTools::path_ok( '/wp/v2/../settings' ) && ! YSRestTools::path_ok( '/wp/v2\\posts' ) && ! YSRestTools::path_ok( '/wp-json/wp/v2/posts' ) && ! YSRestTools::path_ok( 'wp/v2/posts' ) && ! YSRestTools::path_ok( '/wp/v2/ posts' ) );
$ys_w1_try( '[2] 風險：GET read、POST write、DELETE destructive', static fn() => YSAbilityPolicy::RISK_READ === YSRestTools::risk_for( 'GET' ) && YSAbilityPolicy::RISK_WRITE === YSRestTools::risk_for( 'POST' ) && YSAbilityPolicy::RISK_DESTRUCTIVE === YSRestTools::risk_for( 'DELETE' ) );
$ys_w1_try(
	'[2] 回應截斷：清單對半到 100 KB 內附說明；單筆太大回錯',
	static function (): bool {
		$list = array_fill( 0, 100, [ 'x' => str_repeat( 'a', 2000 ) ] );
		$cut  = YSRestTools::trim( $list );
		$big  = YSRestTools::trim( [ 'x' => str_repeat( 'b', 120000 ) ] );
		$one  = YSRestTools::trim( [ [ 'x' => str_repeat( 'c', 120000 ) ] ] );
		return is_array( $cut ) && count( $cut['data'] ) < 100 && strlen( (string) wp_json_encode( $cut['data'] ) ) <= YSRestTools::MAX_RESPONSE_BYTES && '' !== $cut['notice']
			&& is_wp_error( $big ) && is_wp_error( $one );
	}
);
$ys_w1_try( '[2] 沒有代理身分時 rest-request 一律未授權', static fn() => is_wp_error( YSRestTools::policy( [ 'method' => 'GET', 'path' => '/wp/v2/posts' ] ) ) && 'ys_mcp_rest_not_granted' === YSRestTools::policy( [ 'method' => 'GET', 'path' => '/wp/v2/posts' ] )->get_error_code() );
$ys_w1_try( '[2] rest-request 驗證：封鎖的路由在驗證就拒', static fn() => 'ys_mcp_rest_blocked' === YSRestTools::validate( [ 'method' => 'GET', 'path' => '/ys-mcp/v1/mcp' ] )->get_error_code() && 'ys_mcp_rest_blocked' === YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/users/1' ] )->get_error_code() );

// ═══════════════ 3. 動態政策 ═══════════════
$ys_w1_try( '[3] 正規化：不認得的風險＝destructive、不認得的模式＝approval、不是陣列＝錯誤', static fn() => [ 'risk' => 'destructive', 'mode' => 'approval' ] === YSAbilityPolicy::normalize_policy( [ 'risk' => 'x', 'mode' => 'y' ] ) && [ 'risk' => 'read', 'mode' => 'auto' ] === YSAbilityPolicy::normalize_policy( [ 'risk' => 'read', 'mode' => 'auto' ] ) && is_wp_error( YSAbilityPolicy::normalize_policy( 'auto' ) ) );
$ys_w1_try( '[3] rest-request 是動態工具，授權一律存 auto', static fn() => YSAbilityPolicy::is_dynamic( wp_get_ability( 'ys-mcp/rest-request' ) ) && YSAbilityPolicy::MODE_AUTO === YSAbilityPolicy::sanitize_mode( 'ys-mcp/rest-request', 'approval' ) && ! YSAbilityPolicy::is_dynamic( wp_get_ability( 'ys-mcp/posts-list' ) ) );

// ═══════════════ 4. SSRF ═══════════════
$ys_w1_try(
	'[4] 擋私有、保留、loopback、link-local、CGNAT、多播、benchmark、IPv6 非全域、v4-mapped、NAT64',
	static function (): bool {
		foreach ( [ '127.0.0.1', '10.1.2.3', '172.16.0.1', '10.0.0.83', '169.254.169.254', '100.64.0.1', '0.0.0.0', '198.18.0.1', '224.0.0.1', '255.255.255.255', '192.0.2.1', '::1', '::', 'fe80::1', 'fc00::1', 'ff02::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2001:db8::1', '3fff::1', '2001:0:4136:e378::1', '2002:c0a8:6453::1', '2001:2::1', '2001:10::1' ] as $ip ) {
			if ( ! YSMediaUploader::is_blocked_ip( $ip ) ) {
				echo "      沒擋：{$ip}\n";
				return false;
			}
		}
		return true;
	}
);
$ys_w1_try( '[4] 公開位址放行', static fn() => ! YSMediaUploader::is_blocked_ip( '8.8.8.8' ) && ! YSMediaUploader::is_blocked_ip( '1.1.1.1' ) && ! YSMediaUploader::is_blocked_ip( '2001:4860:4860::8888' ) );
$ys_w1_try( '[4] 主機名：拒數字主機、localhost、.internal、單一標籤', static fn() => ! YSMediaUploader::is_plausible_public_hostname( '2130706433' ) && ! YSMediaUploader::is_plausible_public_hostname( '0x7f000001' ) && ! YSMediaUploader::is_plausible_public_hostname( 'localhost' ) && ! YSMediaUploader::is_plausible_public_hostname( 'metadata.google.internal' ) && ! YSMediaUploader::is_plausible_public_hostname( 'intranet' ) && YSMediaUploader::is_plausible_public_hostname( 'example.com' ) );
$ys_w1_try(
	'[4] 網址：拒 127.0.0.1、metadata、ftp、非 80／443 埠、帶帳密',
	static function (): bool {
		foreach ( [ 'http://127.0.0.1/a.png', 'http://169.254.169.254/latest/meta-data', 'http://metadata.google.internal/x', 'ftp://example.com/a.png', 'https://example.com:8443/a.png', 'https://user:pw@example.com/a.png', 'http://[::1]/a.png', 'http://0x7f000001/a.png', 'file:///etc/passwd' ] as $url ) {
			if ( ! is_wp_error( YSMediaUploader::validate_url( $url ) ) ) {
				echo "      沒擋：{$url}\n";
				return false;
			}
		}
		return true;
	}
);

// ═══════════════ 5. SVG ═══════════════
$ys_w1_try(
	'[5] SVG：拿掉 script、事件屬性、javascript: 連結、外部 href、外部 CSS',
	static function (): bool {
		$out = YSSvgSanitizer::clean( '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><script>alert(1)</script><rect onload="x()" width="1" height="1" style="fill:url(http://evil.example/x)"/><a href="javascript:alert(1)"><text>t</text></a><image xlink:href="http://evil.example/x.png" width="1" height="1"/><circle r="2" fill="red"/></svg>' );
		if ( ! is_array( $out ) ) {
			return false;
		}
		$svg = strtolower( $out['svg'] );
		return false === strpos( $svg, '<script' ) && false === strpos( $svg, 'onload' ) && false === strpos( $svg, 'javascript:' ) && false === strpos( $svg, 'evil.example' ) && false !== strpos( $svg, '<circle' );
	}
);
$ys_w1_try( '[5] SVG：DOCTYPE／ENTITY、非 UTF-8 拒收', static fn() => is_wp_error( YSSvgSanitizer::clean( '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>' ) ) && is_wp_error( YSSvgSanitizer::clean( "<svg>\xff\xfe</svg>" ) ) );

// ═══════════════ 6. 區塊 ═══════════════
$ys_w1_try(
	'[6] 屬性驗證：core/heading level 型別錯拒收、正確通過、content 取自 HTML 只警告',
	static function (): bool {
		$bad  = YSBlockTools::validate_attrs( 'core/heading', [ 'level' => 'abc' ], [ 'level' ] );
		$good = YSBlockTools::validate_attrs( 'core/heading', [ 'level' => 3 ], [ 'level' ] );
		$src  = YSBlockTools::validate_attrs( 'core/heading', [ 'content' => 'x' ], [ 'content' ] );
		$unk  = YSBlockTools::validate_attrs( 'ysmcpw1/not-registered', [ 'a' => 1 ], [ 'a' ] );
		return [] !== $bad['errors'] && [] === $good['errors'] && [] === $src['errors'] && [] !== $src['warnings'] && [] === $unk['errors'] && [] !== $unk['warnings'];
	}
);
$ys_w1_try( '[6] 區塊樹：路徑、{} 保留、區塊數', static function (): bool {
	$tree = YSBlockTools::export_tree( "<!-- wp:group {\"style\":{}} -->\n<div class=\"wp-block-group\"><!-- wp:heading -->\n<h2 class=\"wp-block-heading\">A</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>B</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->" );
	return is_array( $tree ) && 3 === (int) $tree['block_count'] && '0' === (string) $tree['blocks'][0]['path'] && '0.1' === (string) ( $tree['blocks'][0]['children'][1]['path'] ?? '' ) && false !== strpos( (string) wp_json_encode( $tree['blocks'][0]['attributes'] ), '{}' );
} );
$ys_w1_try( '[6] 回傳前的遮蔽不會把 {} 變成 []（區塊屬性、巢狀物件；物件裡的秘密照遮）', static function (): bool {
	$tree   = YSBlockTools::export_tree( "<!-- wp:group {\"style\":{}} -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>B</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->" );
	$json   = (string) wp_json_encode( YSSecretMasker::mask_value( $tree ) );
	$nested = (string) wp_json_encode( YSSecretMasker::mask_value( [ 'a' => new \stdClass(), 'b' => (object) [ 'password' => 'hunter2-ysmcpw1-secret', 'c' => new \stdClass() ] ] ) );
	return false !== strpos( $json, '"style":{}' ) && false !== strpos( $json, '"attributes":{}' ) && false === strpos( $json, '[]' )
		&& 0 === strpos( $nested, '{"a":{},"b":{"password":"[ys-mcp-masked' ) && false !== strpos( $nested, '"c":{}' ) && false === strpos( $nested, 'hunter2' );
} );
$ys_w1_try( '[6] 標記檢查：正常的段落通過、壞掉的註解拒收', static fn() => is_array( YSBlockTools::check_new_markup( '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ) ) && is_wp_error( YSBlockTools::check_new_markup( '<!-- wp:paragraph --><p>x</p>' ) ) );

// ═══════════════ 7. 維護 ═══════════════
$ys_w1_try(
	'[7] debug.log 遮蔽：路徑、密碼、token、Bearer、JWT、email、卡號、長雜湊；一般字不誤遮',
	static function (): bool {
		$line = YSMaintenanceTools::mask_log_line( 'PHP Fatal in ' . ABSPATH . 'wp-content/plugins/a/b.php and /var/lib/other/x.php db_password=hunter2 accessToken="abc" Bearer abcdefghijk123 eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.sig12345 john.doe@example.com 4111 1111 1111 1111 5f4dcc3b5aa765d61d8327deb882cf99 passed: 3' );
		foreach ( [ 'hunter2', '"abc"', 'abcdefghijk123', 'eyJhbGci', 'john.doe@', '4111 1111', '5f4dcc3b', '/var/lib/other', rtrim( ABSPATH, '/' ) ] as $leak ) {
			if ( false !== strpos( $line, $leak ) ) {
				echo "      漏：{$leak}\n";
				return false;
			}
		}
		// sec2 第 12 項起 WP_CONTENT_DIR 換成 {WP_CONTENT_DIR}（標準安裝在 ABSPATH 底下）。
		return false !== strpos( $line, '{WP_CONTENT_DIR}/plugins/a/b.php' ) && false !== strpos( $line, 'passed: 3' ) && false !== strpos( $line, 'j***@e***.com' );
	}
);
$ys_w1_try( '[7] 排程：金流、訂單、YS CART、Action Scheduler、本外掛的不准跑', static fn() => YSMaintenanceTools::cron_blocked( 'woocommerce_scheduled_subscription_payment' ) && YSMaintenanceTools::cron_blocked( 'ys_cart_renewal' ) && YSMaintenanceTools::cron_blocked( 'action_scheduler_run_queue' ) && YSMaintenanceTools::cron_blocked( 'ys_mcp_daily_cleanup' ) && YSMaintenanceTools::cron_blocked( 'ys_ec_invoice_retry' ) && YSMaintenanceTools::cron_blocked( 'wp_version_check' ) && ! YSMaintenanceTools::cron_blocked( 'delete_expired_transients' ) ); // sec2 第 12 項起 wp_version_check 也擋
$ys_w1_try( '[7] 暫存：鎖、限流、權杖、金流的保留', static fn() => YSMaintenanceTools::keep_transient( 'wfl_login_attempts_1' ) && YSMaintenanceTools::keep_transient( 'some_rate_limit' ) && YSMaintenanceTools::keep_transient( 'ys_cart_pay_lock_12' ) && YSMaintenanceTools::keep_transient( 'doing_cron' ) && ! YSMaintenanceTools::keep_transient( 'feed_abc' ) && ! YSMaintenanceTools::keep_transient( 'dash_v2_x' ) );

// ═══════════════ 8. 使用者角色（防提權） ═══════════════
$ys_w1_tag   = 'ysmcpw1-st-' . wp_generate_password( 6, false, false );
$ys_w1_users = [];
$ys_w1_role  = 'ysmcpw1_shopmgr';
try {
	// sec2 第 8 項起 unfiltered_html 算高權限：單站的 editor 有它（能存任意 JS），不能經 YS MCP 指派。
	$ys_w1_ed_high = get_role( 'editor' ) instanceof \WP_Role && get_role( 'editor' )->has_cap( 'unfiltered_html' );
	$ys_w1_check( '[8] 管理員可以指派 subscriber、author；editor 有 unfiltered_html 時拒絕', true === YSUserTools::can_assign_role( 'subscriber' ) && true === YSUserTools::can_assign_role( 'author' ) && ( $ys_w1_ed_high ? is_wp_error( YSUserTools::can_assign_role( 'editor' ) ) : true === YSUserTools::can_assign_role( 'editor' ) ) );
	$ys_w1_check( '[8] administrator 有網站管理能力 → 拒絕', is_wp_error( YSUserTools::can_assign_role( 'administrator' ) ) );
	add_role( $ys_w1_role, 'ysmcpw1 測試', [ 'read' => true, 'manage_woocommerce' => true ] );
	$ys_w1_check( '[8] 有 manage_woocommerce 的自訂角色 → 拒絕', is_wp_error( YSUserTools::can_assign_role( $ys_w1_role ) ) );
	$ys_w1_check( '[8] 不存在的角色 → 拒絕', is_wp_error( YSUserTools::can_assign_role( 'ysmcpw1_nope' ) ) );

	$ys_w1_ed  = wp_insert_user( [ 'user_login' => $ys_w1_tag . '-ed', 'user_email' => $ys_w1_tag . '-ed@example.invalid', 'user_pass' => wp_generate_password( 24 ), 'role' => 'editor' ] );
	$ys_w1_sub = wp_insert_user( [ 'user_login' => $ys_w1_tag . '-sub', 'user_email' => $ys_w1_tag . '-sub@example.invalid', 'user_pass' => wp_generate_password( 24 ), 'role' => 'subscriber' ] );
	$ys_w1_adm = wp_insert_user( [ 'user_login' => $ys_w1_tag . '-adm', 'user_email' => $ys_w1_tag . '-adm@example.invalid', 'user_pass' => wp_generate_password( 24 ), 'role' => 'administrator' ] );
	foreach ( [ $ys_w1_ed, $ys_w1_sub, $ys_w1_adm ] as $ys_w1_uid ) {
		if ( ! is_wp_error( $ys_w1_uid ) ) {
			$ys_w1_users[] = (int) $ys_w1_uid;
		}
	}
	$ys_w1_check( '[8] 建好 3 個測試使用者', 3 === count( $ys_w1_users ) );
	if ( 3 === count( $ys_w1_users ) ) {
		$ys_w1_check( '[8] 管理員改訂閱者角色：可以', true === YSUserTools::can_change_user( get_userdata( (int) $ys_w1_sub ) ) );
		$ys_w1_check( '[8] 對方是管理員：拒絕', is_wp_error( YSUserTools::can_change_user( get_userdata( (int) $ys_w1_adm ) ) ) );
		$ys_w1_check( '[8] 改自己：拒絕', 'ys_mcp_user_self' === YSUserTools::can_change_user( wp_get_current_user() )->get_error_code() );
		$ys_w1_admin_id = get_current_user_id();
		wp_set_current_user( (int) $ys_w1_ed );
		$ys_w1_check( '[8] 編輯身分：指派 author 可以（能力是子集合）、administrator 拒絕', true === YSUserTools::can_assign_role( 'author' ) && is_wp_error( YSUserTools::can_assign_role( 'administrator' ) ) );
		$ys_w1_check( '[8] 編輯身分：沒有 create_users／promote_users（工具權限擋）', is_wp_error( YSUserTools::can_create() ) && is_wp_error( YSUserTools::can_promote( [ 'user_id' => (int) $ys_w1_sub ] ) ) );
		wp_set_current_user( $ys_w1_admin_id );
	}
} finally {
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $ys_w1_users as $ys_w1_uid ) {
		wp_delete_user( (int) $ys_w1_uid );
	}
	remove_role( $ys_w1_role );
	global $wpdb;
	$ys_w1_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( $ys_w1_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$ys_w1_check( '[8] 測試使用者與角色已清（剩 ' . $ys_w1_left . '）', 0 === $ys_w1_left && null === get_role( $ys_w1_role ) );
}

// ═══════════════ 9. 其他規則 ═══════════════
$ys_w1_try( '[9] 時區：地區名稱、UTC±n（含 .5）、不收亂寫與超過 14', static fn() => [ 'timezone_string' => 'Asia/Taipei', 'gmt_offset' => 0.0 ] === YSSettingsTools::parse_timezone( 'Asia/Taipei' ) && 8.0 === YSSettingsTools::parse_timezone( 'UTC+8' )['gmt_offset'] && -5.5 === YSSettingsTools::parse_timezone( 'UTC-5.5' )['gmt_offset'] && is_wp_error( YSSettingsTools::parse_timezone( 'Mars/Base' ) ) && is_wp_error( YSSettingsTools::parse_timezone( 'UTC+15' ) ) );
$ys_w1_try( '[9] 選單網址：拒 javascript:、data:、//；收 https、/路徑、#錨點、mailto', static fn() => is_wp_error( YSMenuTools::clean_url( 'javascript:alert(1)' ) ) && is_wp_error( YSMenuTools::clean_url( 'data:text/html,x' ) ) && is_wp_error( YSMenuTools::clean_url( ' JaVaScRiPt:alert(1)' ) ) && 'https://example.com/a' === YSMenuTools::clean_url( 'https://example.com/a' ) && '/about' === YSMenuTools::clean_url( '/about' ) && '#top' === YSMenuTools::clean_url( '#top' ) && 'mailto:a@example.com' === YSMenuTools::clean_url( 'mailto:a@example.com' ) );
$ys_w1_try( '[9] email 遮蔽', static fn() => 'j***@e***.com' === YSUserTools::mask_email( 'john.doe@example.com' ) && '' === YSUserTools::mask_email( '' ) );

// ═══════════════ 10. 資料表 ═══════════════
$ys_w1_try(
	'[10] 資料表版本 ≥ 4（0.2.0-beta.2 起是 5）、grants 有 resource_type 欄與 agent_type 索引',
	static function (): bool {
		global $wpdb;
		$table = YSTableMaker::table( 'grants' );
		$cols  = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$keys  = $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) YSTableMaker::DB_VERSION >= 4 && YSTableMaker::DB_VERSION === YSTableMaker::stored_version() && in_array( 'resource_type', (array) $cols, true ) && in_array( 'agent_type', (array) $keys, true );
	}
);

echo "\n合計：{$ys_w1_pass} 通過，{$ys_w1_fail} 失敗\n";
if ( $ys_w1_fail > 0 ) {
	exit( 1 );
}
