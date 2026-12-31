<?php
/**
 * YS MCP 1.6.0 自我測試：YS CACHE 的全部設定都能讀，能改的都能改。
 *
 * 用法：
 * - 本機：php tests/selftest-160-yscache.php（不載入 WordPress；需要 WordPress 或 YS CACHE 的項目寫 SKIP）
 * - 網站：wp eval-file <外掛目錄>/tests/selftest-160-yscache.php --user=<管理員>
 * 涵蓋：
 * A 清單：YS CACHE 的 76 格與舊版的 1 格都有歸類（可以改、只能看、不開放）；人工確認的勾選、金鑰、編號都不能改。
 * B 讀：每一格的名稱、現值、選項、上下限；金鑰只說填了沒有、編號只剩後 4 碼；網站沒有的不列、不認得的照列。
 * 測試材料的最外層格子照這個網站的 YS CACHE 版本留；這一版沒有的格子寫 SKIP。
 * C 計畫：開關、數字範圍、選項、長度、遮蔽字樣、少給現值、讀取之後被改過、CDN 層換過、沒有改變。
 * D 整組送回：最外層只送要改的；assets、providers、preload_types 整組送，金鑰送空字串，沒有要改的都還在。
 * E 送出：nonce、存檔後重讀、存成別的值、被別的快取擋下（409）、沒有回應、登入被擋、舊版沒有這個動作。
 * F 核准單：名稱、前 → 後、會怎樣。
 * G YS CACHE 自己的程式（有裝才跑）：試算、整站規則、每一格的中文名稱。
 * H 真的存一次（有裝 YS CACHE 而且這個網站沒有 CDN 與 YS CLOUD 連線才跑）：放兩層測試用的 CDN 與假權杖，改幾格再改回來。
 * V 工具包、一律核准、文件。
 * H 會暫時改 YS CACHE 的設定，做完（或中途出錯）還原。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Policy\YSApprovalRules;
use YangSheep\MCP\Security\YSReadOnlyGuard;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCache\YSCacheCard;
use YangSheep\MCP\Tools\YSCache\YSCacheCatalog;
use YangSheep\MCP\Tools\YSCache\YSCacheChecks;
use YangSheep\MCP\Tools\YSCache\YSCacheEnv;
use YangSheep\MCP\Tools\YSCache\YSCacheFields;
use YangSheep\MCP\Tools\YSCache\YSCacheGroups;
use YangSheep\MCP\Tools\YSCache\YSCacheInput;
use YangSheep\MCP\Tools\YSCache\YSCacheNameRules;
use YangSheep\MCP\Tools\YSCache\YSCachePack;
use YangSheep\MCP\Tools\YSCache\YSCachePathRules;
use YangSheep\MCP\Tools\YSCache\YSCachePlan;
use YangSheep\MCP\Tools\YSCache\YSCacheSaver;
use YangSheep\MCP\Tools\YSCache\YSCacheSettingsTools;
use YangSheep\MCP\Tools\YSPackRegistry;

$t_alone = ! defined( 'ABSPATH' );
if ( $t_alone && 'cli' !== PHP_SAPI ) {
	exit;
}
if ( $t_alone ) { // 不載入 WordPress：只補這裡用得到的幾個函式；警告與 deprecated 都當失敗。
	define( 'ABSPATH', __DIR__ . '/' );
	require_once __DIR__ . '/fixtures/i18n-stubs.php';
	error_reporting( E_ALL );
	set_error_handler(
		static function ( int $no, string $msg, string $file, int $line ): bool {
			throw new \ErrorException( $msg, 0, $no, $file, $line );
		}
	);
	spl_autoload_register(
		static function ( string $class ): void {
			$file = dirname( __DIR__ ) . '/src/' . str_replace( '\\', '/', substr( $class, strlen( 'YangSheep\\MCP\\' ) ) ) . '.php';
			if ( 0 === strpos( $class, 'YangSheep\\MCP\\' ) && is_file( $file ) ) {
				require_once $file;
			}
		}
	);
	final class WP_Error {
		private string $code;
		private string $message;
		public function __construct( string $code = '', string $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
	}
	function is_wp_error( $thing ): bool {
		return $thing instanceof \WP_Error;
	}
	function wp_json_encode( $value, int $flags = 0 ) {
		return json_encode( $value, $flags );
	}
	function wp_hash( string $text ): string {
		return hash_hmac( 'md5', $text, 'selftest' );
	}
	function wp_parse_url( string $url, int $part = -1 ) {
		return parse_url( $url, $part );
	}
	function admin_url( string $path = '' ): string {
		return 'https://shop.example.test/wp-admin/' . $path;
	}
	function wp_login_url( string $redirect = '', bool $reauth = false ): string { // 換過登入網址的網站。
		return 'https://shop.example.test/enter/' . ( '' === $redirect ? '' : '?redirect_to=' . rawurlencode( $redirect ) . ( $reauth ? '&reauth=1' : '' ) );
	}
	function translate( string $text, string $domain = '' ): string {
		return $text;
	}
	function is_serialized( string $text ): bool {
		return 1 === preg_match( '/^[aOsbid]:\d/', $text );
	}
}

$t_fail  = 0;
$t_pass  = 0;
$t_skip  = 0;
$t_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t_fail, &$t_pass ): void {
	if ( $ok ) {
		++$t_pass;
		echo "PASS  {$label}\n";
	} else {
		++$t_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$t_try = static function ( string $label, callable $fn ) use ( $t_check ): void {
	try {
		$r = $fn();
		$t_check( $label, true === $r, is_string( $r ) ? $r : (string) wp_json_encode( $r, 320 ) );
	} catch ( \Throwable $e ) {
		$t_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$t_skipped = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$t_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$t_dump = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : $t_json( $r );
$t_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';
$t_says = static function ( $text, array $parts ): bool { // 每一段都要有。
	foreach ( $parts as $part ) {
		if ( false === mb_strpos( (string) $text, $part ) ) {
			return false;
		}
	}
	return true;
};
/** 逐項核對：[ 名稱 => 對不對 ]；有錯的回名稱清單。 */
$t_all = static function ( array $checks ) {
	$bad = array_keys( array_filter( $checks, static fn( $ok ): bool => true !== $ok ) );
	return [] === $bad ? true : '不對的：' . implode( '、', $bad );
};

/* ───────────── 這個網站的 YS CACHE ───────────── */

$t_repo   = '\YangSheep\Cache\Database\YSCacheSettingsRepo';
$t_live   = YSCacheEnv::available() ? YSCacheEnv::site( true ) : null;
$t_whole  = method_exists( '\YangSheep\Cache\YSCache', 'sanitize' ); // 這一版有沒有整份的整理程式；沒有就只能試算整組的。
$t_locked = null !== $t_live && null !== $t_live['locked'];
$t_tops   = null !== $t_live && ! $t_locked && is_callable( [ $t_repo, 'defaults' ] ) ? array_keys( $t_repo::defaults() ) : null; // 這一版最外層有哪些格子。
/** 會走到試算的項目：只能看的版本在試算之前就擋下來了，拿新版的材料去算它的程式沒有意義。 */
$t_try_edit = static function ( string $label, callable $fn ) use ( $t_try, $t_skipped, $t_locked ): void {
	$t_locked ? $t_skipped( $label, '這一版 YS CACHE 只能看，改之前就擋下來，走不到這一步' ) : $t_try( $label, $fn );
};

/* ───────────── 測試用的設定（跟 YS CACHE 存在資料表裡的一樣） ───────────── */

$t_zone  = str_repeat( 'a1b2c3d4', 4 );
$t_token = [
	'cloudflare' => 'cf-test-token-0001',
	'bunny'      => 'bunny-test-key-0002',
	'enhance'    => 'enhance-test-token-0003',
];
$t_layers = [
	[ 'provider' => 'cloudflare', 'enabled' => true, 'auto_purge' => 'inherit', 'zone_id' => $t_zone, 'auth_email' => 'owner@example.test', 'hostname' => '', 'scope' => 'all', 'role' => 'site', 'rewrite_urls' => false, 'rewrite_images' => false, 'purge_entire_zone' => false, 'token' => $t_token['cloudflare'], 'html_cache_verified' => true ],
	[ 'provider' => 'bunny', 'enabled' => true, 'auto_purge' => 'off', 'zone_id' => '654321', 'auth_email' => '', 'hostname' => 'cdn.example.test', 'scope' => 'static', 'role' => 'images', 'rewrite_urls' => true, 'rewrite_images' => false, 'purge_entire_zone' => false, 'token' => $t_token['bunny'], 'html_cache_verified' => false ],
];
$t_providers = [
	'enhance'     => [ 'enabled' => true, 'delegate_html' => false, 'rules_verified' => true, 'url' => 'https://panel.example.test/api', 'domain_id' => '11111111-2222-3333-4444-555555555555', 'org_id' => '', 'token' => $t_token['enhance'] ],
	'litespeed'   => [ 'enabled' => false, 'rules_verified' => true ],
	'nginx'       => [ 'enabled' => false, 'rules_verified' => false ],
	'alias_hosts' => [ 'alias.example.test' ],
	'cdn'         => $t_layers,
];
$t_settings = [
	'enabled' => true, 'ttl_seconds' => 28800, 'ttl_unit' => 'hr', 'auto_purge' => true, 'always_purge' => '/news/', 'auto_detect' => true, 'early' => true, 'serve_cart_visitors' => false,
	'serve_ys_cart_visitors' => false, 'share_devices' => false, 'preload' => true, 'preload_pages' => 45, 'preload_delay' => 0.5, 'preload_skip' => [ 'tags' ], 'preload_exclude' => '', 'prefetch' => true, 'opcache_upkeep' => 'full',
	'object_upkeep' => 'full', 'object_limit_mb' => 256, 'upkeep_hour' => 5, 'ignore_params' => '', 'cache_query_params' => '', 'cache_search' => false, 'early_paths' => '', 'early_pixel_shell' => false,
	'guest_template' => false, 'exclude_paths' => "/members/*\n/orders/*", 'exclude_cookies' => '', 'exclude_agents' => '', 'ttl_paths' => '', 'public_cf7_paths' => '', 'public_form_fragments' => false,
	'providers' => $t_providers,
	'assets'    => [ 'css_minify' => true, 'js_minify' => false, 'js_defer' => false, 'css_excludes' => 'theme-style', 'js_excludes' => 'jquery-core', 'js_defer_include' => '' ],
];
$t_absent = null === $t_tops ? [] : array_diff_key( $t_settings, array_flip( $t_tops ) ); // 0.2.0-beta.21 有、這一版沒有的格子。
$t_settings = array_diff_key( $t_settings, $t_absent );
$t_shape = [
	'enhance'     => [ 'enabled' => false, 'delegate_html' => false, 'rules_verified' => false, 'url' => '', 'domain_id' => '', 'org_id' => '', 'token' => '' ],
	'litespeed'   => [ 'enabled' => false, 'rules_verified' => false ],
	'nginx'       => [ 'enabled' => false, 'rules_verified' => false ],
	'alias_hosts' => [],
	'cdn'         => [ [ 'provider' => 'cloudflare', 'enabled' => true, 'auto_purge' => 'inherit', 'zone_id' => '', 'auth_email' => '', 'hostname' => '', 'scope' => 'all', 'role' => 'site', 'rewrite_urls' => false, 'rewrite_images' => false, 'purge_entire_zone' => false, 'token' => '', 'html_cache_verified' => false ] ],
];
$t_targets = [ 'home' => '首頁', 'pages' => '頁面', 'posts' => '文章', 'tags' => '標籤' ];
/** 一個網站（YSCacheEnv::site() 回的樣子），可以換掉幾格設定。 */
$t_site = static function ( array $settings = [], array $more = [] ) use ( $t_settings, $t_shape, $t_targets ): array {
	return $more + [
		'version'   => '0.2.0-beta.15',
		'settings'  => array_replace( $t_settings, $settings ),
		'tops'      => array_keys( $t_settings ),
		'shape'     => $t_shape,
		'assets'    => array_keys( $t_settings['assets'] ),
		'targets'   => $t_targets,
		'connected' => true,
		'locked'    => null,
	];
};
$t_fields = static fn( array $site ): array => YSCacheFields::all( $site );
/** 找 CDN 第幾層的某一格現在叫什麼名字（層的名字帶識別碼）。 */
$t_cdn = static function ( array $site, int $layer, string $key ) use ( $t_fields ): string {
	foreach ( array_keys( $t_fields( $site ) ) as $name ) {
		if ( 1 === preg_match( '/^providers\.cdn\[' . $layer . '-[0-9a-f]+\]\.' . $key . '$/', (string) $name ) ) {
			return (string) $name;
		}
	}
	return '';
};
/** 把讀到的現值當 expected，做一份計畫。 */
$t_plan = static function ( array $changes, ?array $site = null, ?array $expected = null ) use ( $t_site, $t_fields ) {
	$site   = $site ?? $t_site();
	$fields = $t_fields( $site );
	$now    = [];
	foreach ( array_keys( $changes ) as $name ) {
		$now[ $name ] = $fields[ $name ]['value'] ?? null;
	}
	return YSCachePlan::make( $site, [ 'changes' => $changes, 'expected' => $expected ?? $now ] );
};

/* ───────────── A 清單 ───────────── */

echo "── A 清單\n";

/** YS CACHE 0.2.0-beta.21 的 76 格，加上 0.2.0-beta.14 以前的 providers.opcache.enabled，與歸類：w 可以改、r 只能看、x 不開放。 */
$t_names = [];
foreach (
	[
		'w' => 'enabled ttl_seconds ttl_unit early serve_cart_visitors serve_ys_cart_visitors share_devices cache_search preload preload_pages preload_delay preload_types.home preload_types.shop preload_types.blog preload_types.pages preload_types.posts'
			. ' preload_types.products preload_types.product_categories preload_types.ys_products preload_types.ys_categories preload_types.categories preload_types.tags preload_types.other preload_types.sitemap preload_exclude prefetch'
			. ' ignore_params cache_query_params auto_purge always_purge exclude_paths exclude_cookies exclude_agents ttl_paths public_cf7_paths public_form_fragments upkeep_hour opcache_upkeep object_upkeep object_limit_mb'
			. ' assets.css_minify assets.css_excludes assets.js_minify assets.js_defer assets.js_defer_include assets.js_excludes auto_detect providers.alias_hosts providers.cdn[].scope providers.cdn[].auto_purge providers.cdn[].enabled'
			. ' providers.cdn[].rewrite_urls providers.cdn[].rewrite_images providers.cdn[].purge_entire_zone providers.enhance.enabled',
		'r' => 'providers.cdn providers.cdn[].provider providers.cdn[].hostname providers.cdn[].zone_id providers.cdn[].auth_type providers.cdn[].token providers.cdn[].auth_email providers.cdn[].html_cache_verified'
			. ' providers.enhance.url providers.enhance.domain_id providers.enhance.org_id providers.enhance.token providers.enhance.delegate_html providers.enhance.rules_verified providers.nginx.enabled providers.nginx.rules_verified'
			. ' providers.litespeed.enabled providers.litespeed.rules_verified providers.opcache.enabled',
		'x' => 'providers.cdn[].clear_token providers.enhance.clear_token ys_cache_never_cache',
	] as $t_kind => $t_list
) {
	foreach ( explode( ' ', $t_list ) as $t_one ) {
		$t_names[ $t_one ] = $t_kind;
	}
}

$t_try(
	'[A1] 76 格與舊版的 1 格都有歸類，而且歸得對',
	static function () use ( $t_names ) {
		$bad = [];
		foreach ( $t_names as $name => $kind ) {
			$got = YSCacheCatalog::classify( $name );
			if ( $kind !== $got ) {
				$bad[] = $name . '＝' . ( '' === $got ? '沒有歸類' : $got );
			}
		}
		return 77 === count( $t_names ) && [] === $bad ? true : count( $t_names ) . ' 格；' . implode( '、', $bad );
	}
);
$t_try(
	'[A2] 清單裡沒有多出這 77 格以外的名稱；每一格都有分頁、中文名稱、種類、一句「會怎樣」；只能看的有原因',
	static function () use ( $t_names ) {
		$bad = [];
		foreach ( YSCacheCatalog::FIELDS as $name => $def ) {
			$kind = YSCacheCatalog::PRELOAD === $name ? 'w' : ( $t_names[ $name ] ?? '' ); // 預載分類在清單裡只有一筆，有哪幾類照網站。
			$ok   = '' !== $kind && isset( YSCacheCatalog::TABS[ $def['tab'] ] ) && 1 === preg_match( '/\p{Han}|Cookie|User-Agent/u', $def['label'] ) && isset( $def['kind'], $def['hint'] );
			if ( ! $ok || ( 'r' === $kind ) !== isset( $def['why'] ) ) {
				$bad[] = $name;
			}
		}
		return [] === $bad ? true : implode( '、', $bad );
	}
);
$t_try(
	'[A3] 「存檔後頁面快取留著」的格子跟 YS CACHE 說的一樣（其他的都會清整站）',
	static function () use ( $t_names ) {
		$keep = [ 'preload', 'preload_pages', 'preload_delay', 'preload_exclude', 'always_purge', 'upkeep_hour', 'opcache_upkeep', 'object_upkeep', 'object_limit_mb' ];
		$bad  = [];
		foreach ( array_keys( $t_names ) as $name ) {
			$want = in_array( $name, $keep, true ) || 0 === strpos( $name, 'preload_types.' );
			if ( 'x' !== $t_names[ $name ] && $want !== YSCacheCatalog::keeps_pages( $name ) ) {
				$bad[] = $name;
			}
		}
		return [] === $bad ? true : implode( '、', $bad );
	}
);

/* ───────────── B 讀 ───────────── */

echo "── B 讀\n";

$t_try(
	'[B1] 每一格都讀得出來：名稱、現值、選項、上下限；CDN 每一層各一組',
	static function () use ( $t_site, $t_fields, $t_cdn, $t_all ) {
		$site = $t_site();
		$f    = $t_fields( $site );
		$get  = static fn( string $name ) => $f[ $name ] ?? [];
		return $t_all(
			[
				'總開關'     => true === ( $get( 'enabled' )['value'] ?? null ),
				'時效'       => 28800 === ( $get( 'ttl_seconds' )['value'] ?? null ) && 1 === $get( 'ttl_seconds' )['min'] && 43200 === $get( 'ttl_seconds' )['max'] && false !== strpos( $get( 'ttl_seconds' )['note'] ?? '', '8 小時' ),
				'單位的選項' => [ 's', 'min', 'hr', 'day' ] === array_map( 'strval', array_keys( $get( 'ttl_unit' )['names'] ?? [] ) ),
				'間隔'       => 0.5 === ( $get( 'preload_delay' )['value'] ?? null ),
				'多行'       => "/members/*\n/orders/*" === ( $get( 'exclude_paths' )['value'] ?? null ),
				'預載分類'   => true === ( $get( 'preload_types.home' )['value'] ?? null ) && false === ( $get( 'preload_types.tags' )['value'] ?? null ),
				'壓縮'       => true === ( $get( 'assets.css_minify' )['value'] ?? null ) && 'theme-style' === $get( 'assets.css_excludes' )['value'],
				'別名'       => 'alias.example.test' === ( $get( 'providers.alias_hosts' )['value'] ?? null ),
				'第一層範圍' => 'all' === ( $get( $t_cdn( $site, 1, 'scope' ) )['value'] ?? null ),
				'第二層改寫' => true === ( $get( $t_cdn( $site, 2, 'rewrite_urls' ) )['value'] ?? null ),
				'層的名稱'   => false !== strpos( $get( $t_cdn( $site, 2, 'scope' ) )['label'] ?? '', '第 2 層（Bunny CDN，cdn.example.test）' ),
				'幾層'       => 2 === count( (array) ( $get( 'providers.cdn' )['value'] ?? [] ) ),
			]
		);
	}
);
$t_try(
	'[B2] 金鑰只說填了沒有；編號、Email、網址只剩後 4 碼；整份輸出找不到任何真的金鑰或編號，經過遮蔽也不變',
	static function () use ( $t_site, $t_fields, $t_cdn, $t_token, $t_zone, $t_json, $t_all ) {
		$site = $t_site();
		$rows = [];
		foreach ( array_keys( YSCacheCatalog::TABS ) as $tab ) {
			foreach ( YSCacheFields::rows( $t_fields( $site ), $tab ) as $row ) {
				$rows[ $row['name'] ] = $row;
			}
		}
		$text  = $t_json( $rows );
		$token = $rows[ $t_cdn( $site, 1, 'token' ) ] ?? [];
		return $t_all(
			[
				'層的金鑰'     => true === ( $token['filled'] ?? null ) && ! array_key_exists( 'value', $token ) && false === $token['writable'],
				'YS CLOUD 權杖' => true === ( $rows['providers.enhance.token']['filled'] ?? null ) && ! array_key_exists( 'value', $rows['providers.enhance.token'] ),
				'編號'         => '••••' . substr( $t_zone, -4 ) === ( $rows[ $t_cdn( $site, 1, 'zone_id' ) ]['value'] ?? '' ),
				'Email'        => '••••test' === ( $rows[ $t_cdn( $site, 1, 'auth_email' ) ]['value'] ?? '' ),
				'沒填的'       => false === ( $rows['providers.enhance.org_id']['filled'] ?? null ),
				'找不到'       => [] === array_filter( array_merge( array_values( $t_token ), [ $t_zone, 'owner@example.test', '11111111-2222', 'panel.example.test', '654321' ] ), static fn( string $one ): bool => false !== strpos( $text, $one ) ),
				'遮蔽後一樣'   => array_values( $rows ) === YSSecretMasker::mask_value( array_values( $rows ) ),
			]
		);
	}
);
$t_try(
	'[B3] 網站沒有的格子不列；不認得的格子照列、只能看：開關與數字給值，文字只說填了沒有',
	static function () use ( $t_site, $t_fields, $t_settings, $t_shape, $t_all, $t_cdn ) {
		$old = $t_settings;
		unset( $old['cache_search'], $old['always_purge'], $old['upkeep_hour'] );
		$shape = $t_shape;
		unset( $shape['cdn'][0]['purge_entire_zone'] );
		$site             = $t_site( [], [ 'shape' => $shape, 'assets' => [ 'css_minify', 'js_minify', 'js_defer', 'font_swap' ] ] );
		$site['settings'] = $old + [ 'brotli' => 'auto', 'edge_level' => 3, 'edge_account_id' => 99887766, 'edge_note' => '', 'edge_api_token' => 'real-secret-value', 'edge_zone_id' => 'zone-abcdef', 'notify_mail' => 'owner@example.test', 'early_hosts' => [ 'a' => 'inner-value' ] ];
		$site['settings']['assets']                      = [ 'css_minify' => true, 'font_swap' => true ];
		$site['settings']['providers']['nginx']['purge'] = 'all';
		$f    = $t_fields( $site );
		$rows = array_column( YSCacheFields::rows( $f, YSCacheCatalog::OTHER_TAB ), null, 'name' );
		$only = static fn( string $name, bool $filled ): bool => $filled === ( $rows[ $name ]['filled'] ?? null ) && ! array_key_exists( 'value', $rows[ $name ] );
		return $t_all(
			[
				'沒有的不列'     => ! isset( $f['cache_search'] ) && ! isset( $f['always_purge'] ) && ! isset( $f['upkeep_hour'] ) && ! isset( $f['assets.css_excludes'] ) && '' === $t_cdn( $site, 1, 'purge_entire_zone' ),
				'商店分類沒有'   => ! isset( $f['preload_types.products'] ),
				'不認得的文字'   => $only( 'brotli', true ) && false === $rows['brotli']['writable'] && false !== strpos( $rows['brotli']['why_not'], '不認得這一格' ),
				'沒填的文字'     => $only( 'edge_note', false ),
				'數字'           => 3 === ( $rows['edge_level']['value'] ?? null ),
				'整組裡的'       => true === ( $rows['assets.font_swap']['value'] ?? null ) && $only( 'providers.nginx.purge', true ),
				'金鑰編號信箱'   => $only( 'edge_api_token', true ) && $only( 'edge_zone_id', true ) && $only( 'edge_account_id', true ) && $only( 'notify_mail', true ),
				'還有好幾項的'   => $only( 'early_hosts', true ),
				'舊版留下的不列' => ! isset( $f['early_paths'] ) && ! isset( $f['guest_template'] ) && ! isset( $f['preload_skip'] ),
			]
		);
	}
);
$t_try(
	'[B4] CNAME 層只有它用得到的格子；圖片改寫關著就不能再打開；沒有整組結構的舊版照樣讀得到',
	static function () use ( $t_site, $t_fields, $t_providers, $t_layers, $t_cdn, $t_all ) {
		$cname = [ 'provider' => 'cname', 'hostname' => 'static.example.test', 'scope' => 'static', 'rewrite_urls' => true, 'enabled' => false, 'zone_id' => '', 'token' => '' ] + $t_layers[1];
		$legacy = [ 'rewrite_images' => true ] + $t_layers[1];
		$site  = $t_site( [ 'providers' => [ 'cdn' => [ $cname, $legacy ] ] + $t_providers ] );
		$f     = $t_fields( $site );
		$old   = $t_fields( $t_site( [], [ 'shape' => null, 'targets' => null, 'assets' => null ] ) );
		return $t_all(
			[
				'cname 沒有的'   => '' === $t_cdn( $site, 1, 'token' ) . $t_cdn( $site, 1, 'zone_id' ) . $t_cdn( $site, 1, 'enabled' ) . $t_cdn( $site, 1, 'auto_purge' ) . $t_cdn( $site, 1, 'html_cache_verified' ),
				'cname 的範圍'   => [ 'code', 'static' ] === array_keys( $f[ $t_cdn( $site, 1, 'scope' ) ]['names'] ?? [] ),
				'圖片改寫'       => isset( $f[ $t_cdn( $site, 1, 'rewrite_images' ) ]['why'] ) && ! isset( $f[ $t_cdn( $site, 2, 'rewrite_images' ) ]['why'] ) && true === $f[ $t_cdn( $site, 2, 'rewrite_images' ) ]['value'],
				'bunny 沒有的'   => '' === $t_cdn( $site, 2, 'purge_entire_zone' ) . $t_cdn( $site, 2, 'auth_email' ) . $t_cdn( $site, 2, 'auth_type' ),
				'舊版讀得到'     => 28800 === ( $old['ttl_seconds']['value'] ?? null ) && isset( $old['providers.alias_hosts'], $old['assets.css_minify'] ),
			]
		);
	}
);
$t_try(
	'[B8] YS CLOUD 的連線寫在 wp-config.php 時，說是由 wp-config.php 設定，不說沒填；沒有寫的那一項也說清楚',
	static function () use ( $t_site, $t_fields, $t_providers, $t_says, $t_all ) {
		$blank = [ 'enhance' => [ 'url' => '', 'domain_id' => '', 'org_id' => '', 'token' => '' ] + $t_providers['enhance'] ] + $t_providers;
		$conf  = [ 'url' => true, 'domain_id' => true, 'org_id' => false, 'token' => true ];
		$rows  = static fn( array $site ): array => array_column( YSCacheFields::rows( $t_fields( $site ), 'ys-cloud' ), null, 'name' );
		$here  = $rows( $t_site( [ 'providers' => $blank ], [ 'in_config' => $conf ] ) );
		$both  = $rows( $t_site( [], [ 'in_config' => $conf ] ) );
		$none  = $rows( $t_site( [ 'providers' => $blank ] ) );
		$out   = [];
		foreach ( [ 'url', 'domain_id', 'token' ] as $key ) {
			$row                 = $here[ 'providers.enhance.' . $key ];
			$out[ $key ]         = true === $row['filled'] && $t_says( $row['note'] ?? '', [ '由 wp-config.php 設定' ] ) && ! isset( $row['value'] ) && false === $row['writable'];
			$out[ $key . '存著的不算' ] = ! isset( $both[ 'providers.enhance.' . $key ]['value'] );
			$out[ $key . '沒寫' ] = false === $none[ 'providers.enhance.' . $key ]['filled'] && ! isset( $none[ 'providers.enhance.' . $key ]['note'] );
		}
		$out['沒寫的那一項'] = false === $here['providers.enhance.org_id']['filled'] && $t_says( $here['providers.enhance.org_id']['note'] ?? '', [ 'wp-config.php', '沒有寫' ] );
		$out['別的格不變']   = ! isset( $here['providers.enhance.enabled']['note'] );
		return $t_all( $out );
	}
);
$t_try(
	'[B9] 舊版的「清除整站時重設 OPcache」：那一版有就列、只能看；更新之後留在設定裡的不列',
	static function () use ( $t_site, $t_fields, $t_providers, $t_shape, $t_says, $t_all ) {
		$stored = [ 'providers' => [ 'opcache' => [ 'enabled' => true ] ] + $t_providers ];
		$here   = array_column( YSCacheFields::rows( $t_fields( $t_site( $stored, [ 'shape' => [ 'opcache' => [ 'enabled' => false ] ] + $t_shape ] ) ), 'opcache' ), null, 'name' );
		$row    = $here['providers.opcache.enabled'] ?? [];
		return $t_all(
			[
				'列出來' => true === ( $row['value'] ?? null ) && 'checkbox' === $row['kind'] && $t_says( $row['label'], [ 'OPcache' ] ),
				'只能看' => false === ( $row['writable'] ?? null ) && $t_says( $row['why_not'] ?? '', [ '舊版', '後台' ] ),
				'留下的' => ! isset( $t_fields( $t_site( $stored ) )['providers.opcache.enabled'] ),
				'別的照列' => isset( $t_fields( $t_site( [ 'providers' => [ 'varnish' => [ 'enabled' => true ] ] + $t_providers ] ) )['providers.varnish.enabled'] ),
			]
		);
	}
);
$t_try(
	'[B10] 認得、但這一版 YS CACHE 沒有的最外層格子（換回舊版時會留在設定裡）：不列；改它會說這個網站沒有這一格；改別的不受影響',
	static function () use ( $t_site, $t_fields, $t_plan, $t_code, $t_dump, $t_says, $t_all ) {
		$site = $t_site( [ 'prefetch' => true ], [ 'tops' => array_values( array_diff( $t_site()['tops'], [ 'prefetch' ] ) ) ] );
		$r    = $t_plan( [ 'prefetch' => false ], $site, [ 'prefetch' => true ] );
		$old  = $t_fields( [ 'tops' => null ] + $t_site() );
		$left = static function ( array $stored ) use ( $t_site ): array {
			$names = array_keys( YSCacheFields::leftover( $t_site( $stored, [ 'tops' => array_values( array_diff( $t_site()['tops'], array_keys( $stored ) ) ) ] ) ) );
			sort( $names );
			return $names;
		};
		return $t_all(
			[
				'不列'       => ! isset( $t_fields( $site )['prefetch'] ) && isset( $t_fields( $t_site() )['prefetch'] ),
				'說沒有'     => 'ys_mcp_yscache_unknown_field' === $t_code( $r ) && $t_says( $t_dump( $r ), [ '這個網站的 YS CACHE 沒有「prefetch」這一格' ] ),
				'別的照改'   => ! is_wp_error( $t_plan( [ 'enabled' => false ], $site ) ),
				'改過的才說' => [ 'opcache_upkeep', 'prefetch', 'upkeep_hour' ] === $left( [ 'prefetch' => true, 'opcache_upkeep' => 'off', 'object_upkeep' => 'full', 'object_limit_mb' => '256', 'upkeep_hour' => 0 ] ),
				'空的不說'   => [] === $left( [ 'prefetch' => false, 'opcache_upkeep' => '', 'object_upkeep' => null, 'object_limit_mb' => 256, 'upkeep_hour' => 5 ] ),
				'留下哪幾格' => [ 'prefetch' ] === array_keys( YSCacheFields::leftover( $site ) ) && [] === YSCacheFields::leftover( [ 'settings' => [ 'prefetch' => false ] + $site['settings'] ] + $site ) && [] === YSCacheFields::leftover( $t_site( [ 'old_top' => 'x' ] ) ) && [] === YSCacheFields::leftover( [ 'tops' => null ] + $site ),
				'不知道就列' => isset( $old['prefetch'], $old['ttl_seconds'] ),
			]
		);
	}
);
if ( [] !== $t_absent ) {
	$t_skipped( '[C2][F3] 裡用到「' . implode( '、', array_keys( $t_absent ) ) . '」的情況', '這一版 YS CACHE 沒有這幾格' );
}

/* ───────────── C 計畫 ───────────── */

echo "── C 計畫\n";

$t_try(
	'[C1] 開關：字串 "false" 要送成真正的 false、不能變成開；數字、選項、多行的整理',
	static function () use ( $t_site, $t_fields, $t_all ) {
		$f     = $t_fields( $t_site() );
		$clean = static fn( string $name, $value ): array => YSCacheInput::clean( $f[ $name ], $value );
		return $t_all(
			[
				'false 字串' => [ false, '' ] === $clean( 'serve_cart_visitors', 'false' ),
				'true'       => [ true, '' ] === $clean( 'serve_cart_visitors', true ),
				'看不懂的'   => '' !== $clean( 'serve_cart_visitors', 'maybe' )[1] && '' !== $clean( 'serve_cart_visitors', [] )[1] && '' !== $clean( 'serve_cart_visitors', null )[1],
				'數字字串'   => [ 7200, '' ] === $clean( 'ttl_seconds', '7200' ),
				'小數'       => [ 1.5, '' ] === $clean( 'preload_delay', '1.5' ) && '' !== $clean( 'ttl_seconds', 1.5 )[1] && '' !== $clean( 'preload_delay', 0.25 )[1],
				'不是數字'   => '' !== $clean( 'ttl_seconds', '8 小時' )[1] && '' !== $clean( 'ttl_seconds', true )[1],
				'選項'       => [ 'min', '' ] === $clean( 'ttl_unit', 'min' ) && false !== mb_strpos( $clean( 'ttl_unit', 'week' )[1], '小時' ),
				'多行'       => [ "/a/\n/b/", '' ] === $clean( 'exclude_paths', "/a/\r\n/b/\r\n" ),
				'太長'       => false !== mb_strpos( $clean( 'exclude_paths', str_repeat( "/abc/\n", 2001 ) )[1], '12,000' ),
				'不是文字'   => '' !== $clean( 'exclude_paths', [ '/a/' ] )[1],
			]
		);
	}
);
$t_try(
	'[C2] 數字超出範圍：不送，說出上下限（YS CACHE 自己不會報錯，會默默改成上下限）',
	static function () use ( $t_plan, $t_site, $t_fields, $t_code, $t_says, $t_dump, $t_all ) {
		$out = [];
		$has = $t_fields( $t_site() );
		foreach ( [ 'ttl_seconds' => [ 0, 43201, '1～43200' ], 'preload_pages' => [ 0, 501, '1～500' ], 'preload_delay' => [ -1, 10.5, '0～10' ], 'object_limit_mb' => [ 31, 65537, '32～65536' ], 'upkeep_hour' => [ -1, 24, '0～23' ] ] as $name => [ $low, $high, $range ] ) {
			foreach ( isset( $has[ $name ] ) ? [ $low, $high ] : [] as $value ) {
				$r = $t_plan( [ $name => $value ] );
				$out[ "{$name}={$value}" ] = 'ys_mcp_yscache_bad_value' === $t_code( $r ) && $t_says( $t_dump( $r ), [ $range ] );
			}
		}
		return $t_all( $out );
	}
);
$t_try(
	'[C3] 讀取之後被改過就不寫；少給現值也不寫；現值對得上才往下走',
	static function () use ( $t_plan, $t_site, $t_code, $t_all ) {
		return $t_all(
			[
				'被改過'   => 'ys_mcp_yscache_changed' === $t_code( $t_plan( [ 'ttl_seconds' => 3600 ], null, [ 'ttl_seconds' => 7200 ] ) ),
				'開關'     => 'ys_mcp_yscache_changed' === $t_code( $t_plan( [ 'serve_cart_visitors' => true ], $t_site( [ 'serve_cart_visitors' => false ] ), [ 'serve_cart_visitors' => true ] ) ),
				'多行'     => 'ys_mcp_yscache_changed' === $t_code( $t_plan( [ 'exclude_paths' => '/x/' ], null, [ 'exclude_paths' => '/members/*' ] ) ),
				'沒給'     => 'ys_mcp_yscache_expected_missing' === $t_code( $t_plan( [ 'ttl_seconds' => 3600 ], null, [] ) ),
				'對得上'   => ! is_wp_error( $t_plan( [ 'ttl_seconds' => 3600 ], null, [ 'ttl_seconds' => '28800' ] ) ),
				'換行寫法' => ! is_wp_error( $t_plan( [ 'exclude_paths' => '/x/' ], null, [ 'exclude_paths' => "/members/*\r\n/orders/*" ] ) ),
			]
		);
	}
);
$t_try(
	'[C4] 不能改的都擋：金鑰、編號、網址、供應商、人工確認的勾選、由伺服器接管、整層增減、刪金鑰、單篇不快取；訊息有後台網址',
	static function () use ( $t_plan, $t_site, $t_shape, $t_cdn, $t_code, $t_dump, $t_names ) {
		$site = $t_site( [], [ 'shape' => [ 'opcache' => [ 'enabled' => false ] ] + $t_shape ] );
		$bad  = [];
		foreach ( $t_names as $name => $kind ) {
			if ( 'w' === $kind ) {
				continue;
			}
			$real = 1 === preg_match( '/^providers\.cdn\[\]\.(\w+)$/', $name, $hit ) ? $t_cdn( $site, 1, $hit[1] ) : $name;
			$real = '' === $real ? $name : $real;
			$r    = $t_plan( [ $real => true ], $site );
			if ( 'ys_mcp_yscache_field_not_allowed' !== $t_code( $r ) || false === strpos( $t_dump( $r ), 'admin.php?page=ys-cache' ) ) {
				$bad[] = $name . '：' . $t_dump( $r );
			}
		}
		return [] === $bad ? true : implode( '；', $bad );
	}
);
$t_try(
	'[C5] 遮蔽字樣不收（••••、****、[ys-mcp-masked）；沒有這一格、沒有要改的、沒給 changes 都說明',
	static function () use ( $t_plan, $t_site, $t_code, $t_all ) {
		return $t_all(
			[
				'圓點'     => 'ys_mcp_yscache_masked_value' === $t_code( $t_plan( [ 'exclude_paths' => '••••1234' ] ) ),
				'星號'     => 'ys_mcp_yscache_masked_value' === $t_code( $t_plan( [ 'ignore_params' => '********' ] ) ),
				'遮蔽字樣' => 'ys_mcp_yscache_masked_value' === $t_code( $t_plan( [ 'exclude_paths' => YSSecretMasker::MARK . ' 8]' ] ) ),
				'現值遮過' => 'ys_mcp_yscache_masked_value' === $t_code( $t_plan( [ 'exclude_paths' => '/a/' ], null, [ 'exclude_paths' => YSSecretMasker::MARK . ' 8]' ] ) ),
				'沒有這格' => 'ys_mcp_yscache_unknown_field' === $t_code( $t_plan( [ 'ttl' => 60 ] ) ),
				'沒有改變' => 'ys_mcp_yscache_nothing_to_change' === $t_code( $t_plan( [ 'ttl_seconds' => 28800 ] ) ),
				'空的'     => 'ys_mcp_invalid_input' === $t_code( YSCachePlan::make( $t_site(), [] ) ) && 'ys_mcp_invalid_input' === $t_code( YSCachePlan::make( $t_site(), [ 'changes' => [], 'expected' => [] ] ) ),
			]
		);
	}
);
$t_try_edit(
	'[C6] CDN 層換了順序、換了網域或編號：讀到的名稱對不上，要重讀，不會改到別層',
	static function () use ( $t_plan, $t_site, $t_providers, $t_layers, $t_cdn, $t_code, $t_all ) {
		$read  = $t_cdn( $t_site(), 2, 'auto_purge' );
		$swap  = $t_site( [ 'providers' => [ 'cdn' => array_reverse( $t_layers ) ] + $t_providers ] );
		$other = $t_layers;
		$other[1]['zone_id'] = '999999';
		return $t_all(
			[
				'原來的可以' => ! is_wp_error( $t_plan( [ $read => 'inherit' ] ) ),
				'換順序'     => 'ys_mcp_yscache_layer_changed' === $t_code( $t_plan( [ $read => 'inherit' ], $swap, [ $read => 'off' ] ) ),
				'換編號'     => 'ys_mcp_yscache_layer_changed' === $t_code( $t_plan( [ $read => 'inherit' ], $t_site( [ 'providers' => [ 'cdn' => $other ] + $t_providers ] ), [ $read => 'off' ] ) ),
				'層被刪掉'   => 'ys_mcp_yscache_layer_changed' === $t_code( $t_plan( [ $read => 'inherit' ], $t_site( [ 'providers' => [ 'cdn' => [ $t_layers[0] ] ] + $t_providers ] ), [ $read => 'off' ] ) ),
			]
		);
	}
);
$t_try(
	'[C7] 舊版 YS CACHE（沒有這個存檔動作或結構不同）：不能改，說要先更新',
	static function () use ( $t_plan, $t_site, $t_code, $t_says, $t_dump ) {
		$r = $t_plan( [ 'ttl_seconds' => 3600 ], $t_site( [], [ 'locked' => '這個網站的 YS CACHE 是 0.1.0，要先更新。' ] ) );
		return 'ys_mcp_yscache_update_needed' === $t_code( $r ) && $t_says( $t_dump( $r ), [ '0.1.0', '更新' ] ) ? true : $t_dump( $r );
	}
);
$t_try_edit(
	'[C8] 圖片改寫只能關、不能開；只能看的狀態不因為值一樣就放行',
	static function () use ( $t_plan, $t_site, $t_providers, $t_layers, $t_cdn, $t_code, $t_all ) {
		$site = $t_site( [ 'providers' => [ 'cdn' => [ [ 'rewrite_images' => true ] + $t_layers[1] ] ] + $t_providers ] );
		$name = $t_cdn( $site, 1, 'rewrite_images' );
		return $t_all(
			[
				'關'       => ! is_wp_error( $t_plan( [ $name => false ], $site ) ),
				'開'       => 'ys_mcp_yscache_field_not_allowed' === $t_code( $t_plan( [ $t_cdn( $t_site(), 1, 'rewrite_images' ) => true ] ) ),
				'同值也擋' => 'ys_mcp_yscache_field_not_allowed' === $t_code( $t_plan( [ 'providers.enhance.rules_verified' => true ] ) ),
			]
		);
	}
);
$t_try(
	'[C9] 多行的格子有 < 或看不見的字元就不收，說是第幾行；每一個能改的多行格子都一樣',
	static function () use ( $t_plan, $t_site, $t_fields, $t_code, $t_dump, $t_says ) {
		$bad  = [];
		$seen = 0;
		foreach ( $t_fields( $t_site() ) as $name => $m ) {
			if ( 'textarea' !== $m['kind'] || isset( $m['why'] ) ) {
				continue;
			}
			++$seen;
			foreach ( [ "/ok/\n/sale<b/" => '第 2 行', "/ok/\n\n/a\tb/" => '第 3 行', "/a\x07/" => '第 1 行', "/ok/\n/a\u{200B}/" => '第 2 行' ] as $value => $line ) {
				$r = $t_plan( [ $name => $value ] );
				if ( 'ys_mcp_yscache_bad_value' !== $t_code( $r ) || ! $t_says( $t_dump( $r ), [ $line, false !== strpos( $value, '<' ) ? '「<」' : '看不見的字元' ] ) ) {
					$bad[] = $name . ' ' . $line . '：' . ( is_wp_error( $r ) ? $t_dump( $r ) : '收了' );
				}
			}
		}
		return [] === $bad && $seen >= 13 ? true : $seen . ' 格；' . implode( '；', array_slice( $bad, 0, 4 ) );
	}
);
$t_try(
	'[C10] 排除路徑、公開表單路徑、縮短時效：比對不到任何頁面的寫法不收，直接給正確寫法；原本就在的行不擋',
	static function () use ( $t_plan, $t_site, $t_code, $t_dump, $t_says ) {
		$bad = [];
		foreach (
			[
				[ 'exclude_paths', "/orders/*\nmembers/*", [ '第 2 行', '請寫成 /members/*' ] ],
				[ 'exclude_paths', 'https://shop.example.test/members/*', [ '第 1 行', '請寫成 /members/*' ] ],
				[ 'exclude_paths', '//shop.example.test/members/*', [ '請寫成 /members/*' ] ],
				[ 'exclude_paths', '/members/*?tab=1', [ '請寫成 /members/*' ] ],
				[ 'exclude_paths', '/members/#top', [ '請寫成 /members/。' ] ],
				[ 'exclude_paths', '/members/*, /orders/*', [ '一行只放一條', '請分成 2 行：「/members/*」「/orders/*」' ] ],
				[ 'exclude_paths', '/members/* /vip/*', [ '請分成 2 行：「/members/*」「/vip/*」' ] ],
				[ 'exclude_paths', '/members/*、/orders/*', [ '第 1 行', '一行只放一條', '請分成 2 行：「/members/*」「/orders/*」' ] ],
				[ 'exclude_paths', '/members;/orders/*', [ '請分成 2 行：「/members」「/orders/*」' ] ],
				[ 'exclude_paths', '/members /orders/*', [ '請分成 2 行：「/members」「/orders/*」' ] ],
				[ 'exclude_paths', '/members/*; /orders/*', [ '請分成 2 行：「/members/*」「/orders/*」' ] ],
				[ 'exclude_paths', '/members/*；/orders/*', [ '請分成 2 行：「/members/*」「/orders/*」' ] ],
				[ 'exclude_paths', '/members/*|/orders/*|*/vip/*', [ '請分成 3 行：「/members/*」「/orders/*」「*/vip/*」' ] ],
				[ 'exclude_paths', '/members/，/orders/', [ '請分成 2 行：「/members/」「/orders/」' ] ],
				[ 'exclude_paths', '/members/*、https://shop.example.test/orders/*', [ '請分成 2 行：「/members/*」「/orders/*」' ] ],
				[ 'exclude_paths', '/members/(.*)', [ '不是正規式', '請寫成 /members/*' ] ],
				[ 'exclude_paths', '/members/.*', [ '不是正規式', '請寫成 /members/*' ] ],
				[ 'exclude_paths', '/members/.+', [ '不是正規式', '請寫成 /members/*' ] ],
				[ 'exclude_paths', '／members／＊', [ '半形', '請寫成 /members/*' ] ],
				[ 'exclude_paths', '/members/＊', [ '半形', '請寫成 /members/*' ] ],
				[ 'exclude_paths', '／members／*', [ '半形', '請寫成 /members/*' ] ],
				[ 'exclude_paths', '/members／*', [ '半形', '請寫成 /members/*' ] ],
				[ 'exclude_paths', '/members/＊/print/', [ '半形', '請寫成 /members/*/print/' ] ],
				[ 'exclude_paths', '＊/print/', [ '請寫成 */print/' ] ],
				[ 'exclude_paths', '/?s=*', [ '第 1 行', '? 後面' ] ],
				[ 'exclude_paths', '/my page/', [ '第 1 行', '空白' ] ],
				[ 'exclude_paths', "a/*\nb/*", [ '第 1 行', '請寫成 /a/*', '第 2 行', '請寫成 /b/*' ] ],
				[ 'public_cf7_paths', 'contact/', [ '請寫成 /contact/' ] ],
				[ 'ttl_paths', 'news/* 300', [ '請寫成 /news/* 300' ] ],
				[ 'ttl_paths', 'https://shop.example.test/news/*  300', [ '請寫成 /news/* 300' ] ],
				[ 'ttl_paths', '/news/*, /blog/* 300', [ '請分成 2 行：「/news/* 300」「/blog/* 300」' ] ],
				[ 'ttl_paths', '/news/*、/blog/* 60', [ '請分成 2 行：「/news/* 60」「/blog/* 60」' ] ],
				[ 'public_cf7_paths', '/contact/；/ask/', [ '請分成 2 行：「/contact/」「/ask/」' ] ],
			] as [ $name, $value, $words ]
		) {
			$r = $t_plan( [ $name => $value ] );
			if ( 'ys_mcp_yscache_bad_value' !== $t_code( $r ) || ! $t_says( $t_dump( $r ), $words ) ) {
				$bad[] = $value . '：' . ( is_wp_error( $r ) ? $t_dump( $r ) : '收了' );
			}
		}
		// 給不出一定對的寫法時，只說原因，不教一個照樣對不到、或會符合整站的寫法。
		foreach ( [ '^/members/', '\\/members/*', '"/members/*"', '//members/*', '/members/[a-z]+', '/members$', '/(members|orders)/*', '/members/\\d+', '/members/{id}/*', '“/members/*”', 'members/*,orders/*', '/members/*、orders/*', 'https://shop.example.test/*', 'https://shop.example.test', 'members、orders', '/?s=*', '/members/*、/orders/[0-9]+', 'https://shop.example.test/上衣／外套/', '上衣／外套/', '／members／profile／', 'https://shop.example.test/關於我們，/', '/members/*、/', '/members /', '/members/* /', '/關於我們，/子頁/', 'https://shop.example.test/關於我們，/子頁/', '/關於我們，/*', '/關於我們，', '/，乙/', '/members、/orders/' ] as $value ) {
			foreach ( [ 'exclude_paths' => '', 'public_cf7_paths' => '', 'ttl_paths' => ' 300' ] as $name => $after ) {
				$r = $t_plan( [ $name => $value . $after ] );
				$mark = 1 === preg_match( '/[、；，／＊]/u', $value );
				if ( 'ys_mcp_yscache_bad_value' !== $t_code( $r ) || ! $t_says( $t_dump( $r ), [ '第 1 行' ] ) || $mark !== $t_says( $t_dump( $r ), [ '編碼過的網址' ] ) || $t_says( $t_dump( $r ), [ '請寫成' ] ) || $t_says( $t_dump( $r ), [ '請分成' ] ) ) {
					$bad[] = $name . ' ' . $value . '：' . ( is_wp_error( $r ) ? $t_dump( $r ) : '收了' );
				}
			}
		}
		// YS CACHE 把 * 以外的字都當字面比，網址裡合法的字照收；中文標題的網址會有全形標點。
		foreach ( [ "/members/*\n*/print/\n/會員/*\n/a/%E6%9C%83/\n/robots.txt\n/sitemap.*", '/', "/c++/*\n/a+b/\n/item(1)/*\n/it's/*\n/你好，世界/*\n/甲、乙/", "/product-category/上衣／外套/\n/上衣／外套/*\n/product/a＊b-聯名/\n/關於我們，/\n/甲、/\n/甲；/" ] as $value ) {
			$r = $t_plan( [ 'exclude_paths' => $value ] );
			if ( is_wp_error( $r ) ) {
				$bad[] = '該收的沒收：' . $t_dump( $r );
			}
		}
		$r = $t_plan( [ 'ttl_paths' => "/上衣／外套/ 300\n/關於我們，/ 60", 'public_cf7_paths' => '/關於我們，/' ] );
		if ( is_wp_error( $r ) ) {
			$bad[] = '該收的沒收：' . $t_dump( $r );
		}
		$old = $t_plan( [ 'exclude_paths' => "members/*\n/orders/*\n/vip/*", 'public_cf7_paths' => "contact/\n/ask/", 'ttl_paths' => "/x/ soon\n/news/* 300" ], $t_site( [ 'exclude_paths' => "members/*\n/orders/*", 'public_cf7_paths' => 'contact/', 'ttl_paths' => '/x/ soon' ] ) );
		if ( is_wp_error( $old ) ) {
			$bad[] = '原本就在的行被擋：' . $t_dump( $old );
		}
		return [] === $bad ? true : implode( '；', $bad );
	}
);
$t_try_edit(
	'[C11] 勾過「我已確認…」的 CDN 層，傳遞範圍放大、縮小都不能改，請到後台；沒勾的可以',
	static function () use ( $t_plan, $t_site, $t_fields, $t_providers, $t_cdn, $t_code, $t_dump, $t_says, $t_all ) {
		$site  = $t_site();
		$name  = $t_cdn( $site, 1, 'scope' );
		$plain = $t_providers;
		$plain['cdn'][0]['html_cache_verified'] = false;
		$rows = array_column( YSCacheFields::rows( $t_fields( $site ), 'cdn' ), null, 'name' );
		$no   = static fn( $r ): bool => 'ys_mcp_yscache_field_not_allowed' === $t_code( $r ) && $t_says( $t_dump( $r ), [ '第 1 層', '我已確認', '#ys-cache-panel-cdn' ] );
		$small = $t_providers;
		$small['cdn'][0]['scope'] = 'html';
		return $t_all(
			[
				'縮小'       => $no( $t_plan( [ $name => 'html' ], $site ) ) && $no( $t_plan( [ $name => 'static' ], $site ) ),
				'放大'       => $no( $t_plan( [ $name => 'all' ], $t_site( [ 'providers' => $small ] ) ) ),
				'讀得出來'   => false === ( $rows[ $name ]['writable'] ?? null ) && 'all' === $rows[ $name ]['value'] && $t_says( $rows[ $name ]['why_not'], [ '我已確認' ] ),
				'別的格照改' => ! is_wp_error( $t_plan( [ $t_cdn( $site, 1, 'auto_purge' ) => 'off' ], $site ) ),
				'沒勾的可以' => ! is_wp_error( $t_plan( [ $name => 'html' ], $t_site( [ 'providers' => $plain ] ) ) ) && true === ( $rows[ $t_cdn( $site, 2, 'scope' ) ]['writable'] ?? null ),
			]
		);
	}
);
$t_try(
	'[C12] Cookie 名稱、參數名稱一行寫兩個、或帶著等號，不收；Cookie 名稱有中文或太長也不收，說要填哪一種；User-Agent 可以有空白、括號與 ;，只擋用「、」「；」寫兩個的；原本就在的行不擋',
	static function () use ( $t_plan, $t_site, $t_code, $t_dump, $t_says ) {
		$bad  = [];
		$name = [ 'a_, b_', 'a_,b_', 'a_ b_', 'a_、b_', 'a_，b_', 'a_;b_', 'a_；b_', 'a_=1', 'a_＝1' ];
		foreach ( [ 'exclude_cookies' => $name, 'ignore_params' => $name, 'cache_query_params' => $name, 'exclude_agents' => [ 'ExampleBot、OtherBot', 'ExampleBot；OtherBot' ] ] as $field => $lines ) {
			foreach ( $lines as $line ) {
				$r = $t_plan( [ $field => "ok_name\n" . $line ] );
				if ( 'ys_mcp_yscache_bad_value' !== $t_code( $r ) || ! $t_says( $t_dump( $r ), [ '第 2 行（' . $line . '）', '一行' ] ) || $t_says( $t_dump( $r ), [ '等於沒寫' ] ) ) {
					$bad[] = $field . ' ' . $line . '：' . ( is_wp_error( $r ) ? $t_dump( $r ) : '收了' );
				}
			}
		}
		foreach ( [ '會員_', str_repeat( 'a', 129 ) ] as $line ) {
			$r = $t_plan( [ 'exclude_cookies' => $line ] );
			if ( 'ys_mcp_yscache_bad_value' !== $t_code( $r ) || ! $t_says( $t_dump( $r ), [ '第 1 行（' . $line . '）', '128 個字', '開發者工具', '%E6' ] ) ) {
				$bad[] = 'exclude_cookies ' . $line . '：' . ( is_wp_error( $r ) ? $t_dump( $r ) : '收了' );
			}
		}
		$fine = [ 'exclude_cookies' => "private_session_\nvip_*\na*b\n%E6%9C%83_\nitem[a]\na|b\na(b):\"c\"\n" . str_repeat( 'a', 128 ), 'ignore_params' => "ref\nitem[]", 'cache_query_params' => "color\npa_size", 'exclude_agents' => "Mozilla/5.0 (compatible; ExampleBot/2.1; +https://bot.example.test)\nExample Bot, v2\nFBAN/FBIOS;FBAV" ];
		foreach ( $fine as $field => $value ) {
			$r = $t_plan( [ $field => $value ] );
			if ( is_wp_error( $r ) ) {
				$bad[] = '該收的沒收：' . $t_dump( $r );
			}
		}
		$old = $t_site( [ 'exclude_cookies' => "a_, b_\n會員_" ] );
		foreach ( [ '原本就在的行' => [ 'exclude_cookies' => "a_, b_\n會員_\nvip_" ], '別的格子' => [ 'serve_cart_visitors' => true ] ] as $what => $changes ) {
			$r = $t_plan( $changes, $old );
			if ( is_wp_error( $r ) ) {
				$bad[] = $what . '被擋：' . $t_dump( $r );
			}
		}
		return [] === $bad ? true : implode( '；', $bad );
	}
);

$t_try(
	'[C13] 參數名稱照 YS CACHE 收的字檢查：萬用字元、中文、太長的不收並說原因，? 與 = 多寫的直接給正確寫法；原本就存著的不擋，也不影響改別的格子',
	static function () use ( $t_plan, $t_site, $t_code, $t_dump, $t_says ) {
		$bad = [];
		foreach (
			[
				[ 'ignore_params', 'utm_*', [ '不支援萬用字元 *', '一個一個寫', 'utm_ 開頭的' ], '' ],
				[ 'ignore_params', '?ref', [], 'ref' ],
				[ 'ignore_params', '&ref', [], 'ref' ],
				[ 'ignore_params', '?ref=vip', [], 'ref' ],
				[ 'ignore_params', '優惠', [ '英文' ], '' ],
				[ 'ignore_params', '?優惠', [ '英文' ], '' ],
				[ 'ignore_params', 'ref&from', [ '一行只放一個' ], '' ],
				[ 'ignore_params', '?ref=1&from=2', [ '一行只放一個' ], '' ],
				[ 'ignore_params', 'a|b', [ '英文' ], '' ],
				[ 'ignore_params', str_repeat( 'a', 65 ), [ '64 個字' ], '' ],
				[ 'cache_query_params', 'filter_*', [ '不支援萬用字元 *' ], '' ],
				[ 'cache_query_params', '?color=red', [], 'color' ],
				[ 'cache_query_params', 'PA_Size', [ '小寫' ], '' ],
				[ 'cache_query_params', '?PA_Size', [ '小寫' ], '' ],
				[ 'cache_query_params', 'item[]', [ '小寫' ], '' ],
				[ 'cache_query_params', 'a.b', [ '小寫' ], '' ],
				[ 'cache_query_params', 'color!', [ '小寫' ], '' ],
			] as [ $name, $line, $words, $right ]
		) {
			$r    = $t_plan( [ $name => "ok\n" . $line ] );
			$says = $t_says( $t_dump( $r ), array_merge( [ '第 2 行（' . $line . '）' ], $words, '' === $right ? [] : [ '請寫成 ' . $right ] ) );
			if ( 'ys_mcp_yscache_bad_value' !== $t_code( $r ) || ! $says || ( '' === $right && $t_says( $t_dump( $r ), [ '請寫成' ] ) ) ) {
				$bad[] = $name . ' ' . $line . '：' . ( is_wp_error( $r ) ? $t_dump( $r ) : '收了' );
			}
		}
		$old  = $t_site( [ 'ignore_params' => "utm_*\n優惠" ] );
		$fine = [
			'一般的'     => $t_plan( [ 'ignore_params' => "ref\nRef-ID\nitem[]\na.b\n" . str_repeat( 'a', 64 ), 'cache_query_params' => "color\npa_size-1\n1" ] ),
			'原本就在的' => $t_plan( [ 'ignore_params' => "utm_*\n優惠\nref" ], $old ),
			'改別的格子' => $t_plan( [ 'serve_cart_visitors' => true ], $old ),
		];
		foreach ( $fine as $what => $r ) {
			if ( is_wp_error( $r ) ) {
				$bad[] = $what . '被擋：' . $t_dump( $r );
			}
		}
		return [] === $bad ? true : implode( '；', $bad );
	}
);

/* ───────────── D 整組送回 ───────────── */

echo "── D 整組送回\n";

$t_payload = static function ( array $changes, ?array $site = null ) use ( $t_plan ) {
	$plan = $t_plan( $changes, $site );
	return is_wp_error( $plan ) ? $plan : $plan['payload'];
};
$t_try(
	'[D1] 最外層：只送要改的那幾格，assets、providers、preload_types 都不送',
	static function () use ( $t_payload, $t_dump ) {
		$p = $t_payload( [ 'serve_cart_visitors' => true, 'ttl_paths' => '/news/* 300' ] );
		return [ 'serve_cart_visitors' => true, 'ttl_paths' => '/news/* 300' ] === $p ? true : $t_dump( $p );
	}
);
$t_try(
	'[D2] assets：改一格，整組送回，其他五格都是原來的值',
	static function () use ( $t_payload, $t_settings, $t_dump ) {
		$p    = $t_payload( [ 'assets.js_minify' => true ] );
		$want = [ 'assets' => [ 'js_minify' => true ] + $t_settings['assets'] ];
		ksort( $want['assets'] );
		if ( is_array( $p ) && isset( $p['assets'] ) ) {
			ksort( $p['assets'] );
		}
		return $want === $p ? true : $t_dump( $p );
	}
);
$t_try(
	'[D3] preload_types：整組送，每一格都是真正的 true／false，原本關掉的還是關',
	static function () use ( $t_payload, $t_dump ) {
		$p = $t_payload( [ 'preload_types.posts' => 'off' ] );
		return [ 'preload_types' => [ 'home' => true, 'pages' => true, 'posts' => false, 'tags' => false ] ] === $p ? true : $t_dump( $p );
	}
);
$t_try_edit(
	'[D4] providers：改一層的一格，另一層、YS CLOUD、Nginx、LiteSpeed、別名都原樣送回；三個權杖都送空字串，Email 還在的送 global_key',
	static function () use ( $t_payload, $t_site, $t_cdn, $t_providers, $t_all ) {
		$p = $t_payload( [ $t_cdn( $t_site(), 2, 'auto_purge' ) => 'inherit' ] );
		if ( is_wp_error( $p ) ) {
			return $p->get_error_message();
		}
		$sent   = $p['providers'];
		$layer  = $t_providers['cdn'][0];
		$second = $t_providers['cdn'][1];
		return $t_all(
			[
				'只有 providers' => [ 'providers' ] === array_keys( $p ),
				'第一層'         => [ 'token' => '', 'auth_type' => 'global_key' ] + $layer == $sent['cdn'][0], // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 順序不拘。
				'第二層'         => [ 'token' => '', 'auth_type' => 'token', 'auto_purge' => 'inherit' ] + $second == $sent['cdn'][1], // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 順序不拘。
				'YS CLOUD'       => [ 'token' => '' ] + $t_providers['enhance'] == $sent['enhance'], // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 順序不拘。
				'其他'           => $t_providers['nginx'] === $sent['nginx'] && $t_providers['litespeed'] === $sent['litespeed'] && [ 'alias.example.test' ] === $sent['alias_hosts'],
				'沒有刪金鑰'     => false === strpos( (string) wp_json_encode( $p ), 'clear_token' ),
			]
		);
	}
);
$t_try_edit(
	'[D5] 送出的內容裡沒有任何權杖，也沒有遮過的值',
	static function () use ( $t_payload, $t_site, $t_cdn, $t_token, $t_json ) {
		$text = $t_json( $t_payload( [ $t_cdn( $t_site(), 1, 'purge_entire_zone' ) => true, 'providers.alias_hosts' => "alias.example.test\nm.example.test" ] ) );
		foreach ( array_merge( array_values( $t_token ), [ '•', '****', YSSecretMasker::MARK ] ) as $one ) {
			if ( false !== strpos( $text, $one ) ) {
				return $one . ' 在送出的內容裡';
			}
		}
		return false !== strpos( $text, '"alias_hosts":["alias.example.test","m.example.test"]' ) ? true : $text;
	}
);
$t_try(
	'[D6] 三組一起改：三組都整組送，最外層也在',
	static function () use ( $t_payload, $t_dump ) {
		$p = $t_payload( [ 'providers.alias_hosts' => '', 'assets.js_defer' => true, 'preload_types.tags' => true, 'serve_cart_visitors' => true ] );
		return is_array( $p ) && [ 'providers', 'assets', 'preload_types', 'serve_cart_visitors' ] === array_keys( $p ) && [] === $p['providers']['alias_hosts'] && 2 === count( $p['providers']['cdn'] ) && 6 === count( $p['assets'] ) && 4 === count( $p['preload_types'] ) ? true : $t_dump( $p );
	}
);
$t_try(
	'[D7] 新版多出來的供應商開關：試算前後一樣、或 YS CACHE 每次儲存都會自己動的，不擋；這次的改動真的會動到的才擋；人工確認與金鑰不管哪一種都擋',
	static function () use ( $t_site, $t_fields, $t_providers, $t_shape, $t_code, $t_dump, $t_says, $t_all ) {
		$with = static fn( array $more, array $shape = [] ): array => $t_fields( $t_site( [ 'providers' => $more + $t_providers ], [ 'shape' => $shape + $t_shape ] ) );
		$new  = static fn( bool $on, string $mode = 'auto' ): array => $with( [ 'varnish' => [ 'enabled' => $on, 'mode' => $mode ] ] );
		$old  = static fn( bool $on ): array => $with( [ 'opcache' => [ 'enabled' => $on ] ], [ 'opcache' => [ 'enabled' => false ] ] );
		$cdn  = $t_providers['cdn'];
		$cdn[0]['html_cache_verified'] = false;
		$key  = $t_providers['cdn'];
		$key[1]['token'] = '';
		$ok   = static fn( array $now, array $after, array $idle ): bool => null === YSCacheChecks::trial_problem( $now, $after, $idle, [] );
		$no   = static fn( array $now, array $after, array $idle, string $word ): bool => 'ys_mcp_yscache_side_effect' === $t_code( $r = YSCacheChecks::trial_problem( $now, $after, $idle, [] ) ) && $t_says( $t_dump( $r ), [ $word, '這樣改' ] ) && ! $t_says( $t_dump( $r ), [ '按一次儲存' ] ); // 人工確認與金鑰會不見的，不能叫人去按儲存。
		return $t_all(
			[
				'一樣'                 => $ok( $new( true ), $new( true ), $new( true ) ),
				'每次儲存都會多出來'   => $ok( $with( [] ), $new( true ), $new( true ) ),
				'每次儲存都會拿掉'     => $ok( $new( true ), $with( [] ), $with( [] ) ),
				'每次儲存都會換'       => $ok( $new( true, 'a' ), $new( false, 'b' ), $new( false, 'b' ) ),
				'舊開關也一樣'         => $ok( $old( true ), $old( false ), $old( false ) ) && $ok( $old( true ), $old( true ), $old( true ) ),
				'這次才會關掉'         => $no( $new( true ), $new( false ), $new( true ), 'providers.varnish.enabled' ),
				'這次才會改文字'       => $no( $new( true, 'a' ), $new( true, 'b' ), $new( true, 'a' ), 'providers.varnish.mode' ),
				'這次才會拿掉'         => $no( $new( true ), $with( [] ), $new( true ), 'providers.varnish.enabled' ),
				'這次才會多出來'       => $no( $with( [] ), $new( true ), $with( [] ), 'providers.varnish.enabled' ),
				'舊開關這次才會關掉'   => $no( $old( true ), $old( false ), $old( true ), 'OPcache' ),
				'人工確認每次都會取消' => $no( $with( [] ), $with( [ 'cdn' => $cdn ] ), $with( [ 'cdn' => $cdn ] ), '我已確認' ),
				'換回舊版留下的'       => $ok( $t_fields( $t_site() ), array_diff_key( $t_fields( $t_site() ), [ 'prefetch' => 1 ] ), array_diff_key( $t_fields( $t_site() ), [ 'prefetch' => 1 ] ) ) && $no( $t_fields( $t_site() ), array_diff_key( $t_fields( $t_site() ), [ 'prefetch' => 1 ] ), $t_fields( $t_site() ), '預' ),
				'哪幾格的內容會不見'   => [ 'providers.varnish.enabled' => true, 'providers.varnish.mode' => true, 'providers.varnish.off' => false, 'providers.varnish.new' => false ] === array_map( static fn( array $m ): bool => $m['lost'], YSCacheChecks::every_save( $with( [ 'varnish' => [ 'enabled' => true, 'mode' => 'x', 'off' => false ] ] ), $with( [ 'varnish' => [ 'mode' => '', 'new' => true ] ] ), $with( [ 'varnish' => [ 'mode' => '', 'new' => true ] ] ) ) ),
				'列得出來'             => [ 'providers.varnish.enabled', 'providers.varnish.mode' ] === array_keys( YSCacheChecks::every_save( $new( true, 'a' ), $new( false, 'b' ), $new( false, 'b' ) ) ) && [] === YSCacheChecks::every_save( $new( true ), $new( false ), $new( true ) ) && [] === YSCacheChecks::every_save( $with( [] ), $with( [ 'cdn' => $cdn ] ), $with( [ 'cdn' => $cdn ] ) ),
				'金鑰每次都會不見'     => $no( $with( [] ), $with( [ 'cdn' => $key ] ), $with( [ 'cdn' => $key ] ), '金鑰' ),
			]
		);
	}
);
$t_try(
	'[D8] 對照用的「同樣那幾組、什麼都沒改」：跟要送的只差要改的那一格，沒有要送的組不放，權杖也是空的',
	static function () use ( $t_site, $t_cdn, $t_json, $t_token, $t_all ) {
		$site = $t_site();
		$name = $t_cdn( $site, 2, 'auto_purge' );
		$pay  = YSCacheGroups::payload( $site, [ $name => 'inherit', 'assets.js_minify' => true, 'preload_types.posts' => false, 'serve_cart_visitors' => true ] );
		$same = YSCacheGroups::unchanged( $site, $pay );
		$back = $same;
		$back['providers']['cdn'][1]['auto_purge'] = 'inherit';
		$back['assets']['js_minify']               = true;
		$back['preload_types']['posts']            = false;
		return $t_all(
			[
				'只差那幾格' => $back == array_diff_key( $pay, [ 'serve_cart_visitors' => 1 ] ) && $same != $back, // phpcs:ignore Universal.Operators.StrictComparisons -- 順序不拘。
				'沒送的不放' => [] === YSCacheGroups::unchanged( $site, YSCacheGroups::payload( $site, [ 'serve_cart_visitors' => true ] ) ) && [ 'assets' ] === array_keys( YSCacheGroups::unchanged( $site, YSCacheGroups::payload( $site, [ 'assets.js_minify' => true ] ) ) ),
				'沒有權杖'   => [] === array_filter( $t_token, static fn( string $one ): bool => false !== strpos( $t_json( $same ), $one ) ),
			]
		);
	}
);
$t_try(
	'[D9] 原本存著的內容就不合規則、YS CACHE 存檔時會改寫：說是哪一格、改成什麼樣，請先到後台按一次儲存或這次一起改；不說成是這次改動造成的',
	static function () use ( $t_site, $t_fields, $t_code, $t_dump, $t_says, $t_all ) {
		$is   = static fn( array $settings ): array => $t_fields( $t_site( $settings ) );
		$now  = $is( [ 'preload_exclude' => "/a/\n/blog/(.*)" ] );
		$new  = $is( [ 'preload_exclude' => "/a/\n/blog/*" ] );
		$both = $is( [ 'preload_exclude' => "/a/\n/blog/*", 'ignore_params' => 'x' ] );
		$num  = YSCacheChecks::trial_problem( $is( [ 'preload_pages' => 900 ] ), $is( [ 'preload_pages' => 500 ] ), $is( [ 'preload_pages' => 500 ] ), [] );
		$a    = YSCacheChecks::trial_problem( $now, $new, $new, [] );
		$b    = YSCacheChecks::trial_problem( $now, $both, $new, [] );
		$gone = array_diff_key( $now, [ 'assets.js_minify' => 1 ] );
		$c    = YSCacheChecks::trial_problem( $now, $gone, $gone, [] );
		return $t_all(
			[
				'說清楚'         => 'ys_mcp_yscache_side_effect' === $t_code( $a ) && $t_says( $t_dump( $a ), [ '原本存的內容', $now['preload_exclude']['label'], '第 2 行（/blog/(.*)）', '/blog/*', '按一次儲存', '一起改' ] ) && ! $t_says( $t_dump( $a ), [ '這樣改' ] ),
				'數字'           => $t_says( $t_dump( $num ), [ '原本存的內容', '900', '500', '按一次儲存' ] ),
				'整格不見'       => $t_says( $t_dump( $c ), [ '這樣改', $now['assets.js_minify']['label'] ] ),
				'這次造成的先說' => $t_says( $t_dump( $b ), [ '這樣改', $now['ignore_params']['label'] ] ) && ! $t_says( $t_dump( $b ), [ $now['preload_exclude']['label'] ] ),
			]
		);
	}
);
$t_try(
	'[D10] 要改的那一格存完整格不見：說這個網站的 YS CACHE 沒有這一格；CDN 的那一層不適用時才說缺少設定',
	static function () use ( $t_site, $t_fields, $t_cdn, $t_code, $t_dump, $t_says, $t_all ) {
		$now  = $t_fields( $t_site() );
		$try  = static fn( string $name, $value ) => YSCacheChecks::trial_problem( $now, array_diff_key( $now, [ $name => 1 ] ), $now, [ $name => $value ] );
		$none = [ $try( 'prefetch', false ), $try( 'ignore_params', 'ref' ), $try( 'assets.js_minify', true ) ];
		$cdn  = $try( $t_cdn( $t_site(), 2, 'rewrite_urls' ), false );
		return $t_all(
			[
				'沒有這一格' => [] === array_filter( $none, static fn( $r ): bool => 'ys_mcp_yscache_not_kept' !== $t_code( $r ) || ! $t_says( $t_dump( $r ), [ '這個網站的 YS CACHE 沒有這一格' ] ) || $t_says( $t_dump( $r ), [ '主機名稱' ] ) ),
				'CDN 的'     => $t_says( $t_dump( $cdn ), [ '主機名稱', '這一層不適用' ] ),
			]
		);
	}
);

/* ───────────── E 送出 ───────────── */

echo "── E 送出\n";

/**
 * 假的 YS CACHE 後台：開頁回 nonce、收到的內容照規則合進設定。
 *
 * @param array<string, mixed> $with { page, reply, while_open, stored, broken（第幾次重讀設定時資料庫查詢失敗） }
 */
$t_send = static function ( array $changes, array $with = [], ?array $expected = null ) use ( $t_site, $t_fields ) {
	$state = [
		'site' => $t_site(),
		'sent' => [],
		'got'  => [],
	];
	$fields = $t_fields( $state['site'] );
	$now    = [];
	foreach ( array_keys( $changes ) as $name ) {
		$now[ $name ] = $fields[ $name ]['value'] ?? null;
	}
	$get  = static function ( string $url ) use ( &$state, $with ) {
		$state['got'][] = $url;
		if ( isset( $with['while_open'] ) ) {
			$state['site'] = $with['while_open']( $state['site'] ); // 開後台頁的這段時間，有人改了設定。
		}
		return $with['page'] ?? [ 'code' => 200, 'body' => '<div class="wrap" id="ys-cache-admin" data-nonce="abc123def4" data-error="x">', 'location' => '' ];
	};
	$post = static function ( string $url, array $pairs, string $referer ) use ( &$state, $with ) {
		$state['sent'][] = array_column( $pairs, 1, 0 ) + [ 'url' => $url, 'referer' => $referer ];
		if ( isset( $with['reply'] ) ) {
			return $with['reply'];
		}
		$in = json_decode( (string) array_column( $pairs, 1, 0 )['settings'], true );
		foreach ( $in['preload_types'] ?? [] as $key => $on ) {
			$state['site']['settings']['preload_skip'] = array_values( array_diff( $state['site']['settings']['preload_skip'], [ $key ] ) );
			if ( true !== $on ) {
				$state['site']['settings']['preload_skip'][] = $key;
			}
		}
		unset( $in['preload_types'] );
		if ( isset( $in['providers'] ) ) { // 空的權杖＝保留原本的。
			$old = $state['site']['settings']['providers'];
			$in['providers']['enhance']['token'] = $old['enhance']['token'];
			foreach ( array_keys( $in['providers']['cdn'] ) as $i ) {
				$in['providers']['cdn'][ $i ]['token'] = $old['cdn'][ $i ]['token'];
			}
		}
		$state['site']['settings'] = array_replace( $state['site']['settings'], $in );
		if ( isset( $with['stored'] ) ) {
			$state['site']['settings'] = array_replace( $state['site']['settings'], $with['stored'] );
		}
		return [ 'code' => 200, 'body' => (string) wp_json_encode( [ 'success' => true, 'data' => [ 'message' => '設定已儲存，原有 YS CACHE HTML 快取已失效。' ] ] ), 'location' => '' ];
	};
	$reads    = 0;
	$now_site = static function () use ( &$state, &$reads, $with ) {
		return ++$reads === ( $with['broken'] ?? 0 ) ? new \WP_Error( 'ys_mcp_yscache_unreadable', '這次讀不到 YS CACHE 的設定。' ) : $state['site'];
	};
	$out = YSCacheSaver::run( $get, $post, $now_site, [ 'changes' => $changes, 'expected' => $expected ?? $now ] );
	return [ $out, $state ];
};
$t_reply = static fn( int $code, string $body ): array => [ 'code' => $code, 'body' => $body, 'location' => '' ];

$t_try(
	'[E1] 送的是 YS CACHE 自己的存檔動作：動作、nonce、JSON、Referer；存檔後重讀，回它的訊息與存下的值',
	static function () use ( $t_send, $t_all ) {
		[ $r, $state ] = $t_send( [ 'serve_cart_visitors' => true, 'ttl_seconds' => 14400 ] );
		if ( is_wp_error( $r ) ) {
			return $r->get_error_message();
		}
		$sent = $state['sent'][0] ?? [];
		$back = array_column( $r['readback'], null, 'name' );
		return $t_all(
			[
				'一次'     => 1 === count( $state['sent'] ) && 1 === count( $state['got'] ),
				'動作'     => 'ys_cache_save' === ( $sent['action'] ?? '' ) && 'abc123def4' === $sent['nonce'] && '/admin-ajax.php' === substr( $sent['url'], -15 ) && false !== strpos( $sent['referer'], 'page=ys-cache' ),
				'內容'     => [ 'serve_cart_visitors' => true, 'ttl_seconds' => 14400 ] === json_decode( $sent['settings'], true ),
				'結果'     => true === $r['updated'] && '設定已儲存，原有 YS CACHE HTML 快取已失效。' === $r['message'] && ! isset( $r['warnings'] ),
				'讀回'     => 14400 === ( $back['ttl_seconds']['value'] ?? null ) && true === $back['serve_cart_visitors']['value'],
			]
		);
	}
);
$t_try_edit(
	'[E2] 存成別的值要說：數字被改成上下限、格式不對的被拿掉、整格變空；沒有要改的東西變了也要說',
	static function () use ( $t_send, $t_says, $t_json, $t_all, $t_providers ) {
		[ $num ]   = $t_send( [ 'ttl_seconds' => 40000 ], [ 'stored' => [ 'ttl_seconds' => 21600 ] ] );
		[ $line ]  = $t_send( [ 'cache_query_params' => "color\nsize" ], [ 'stored' => [ 'cache_query_params' => 'color' ] ] );
		[ $blank ] = $t_send( [ 'ignore_params' => 'ref' ], [ 'stored' => [ 'ignore_params' => '' ] ] );
		[ $other ] = $t_send( [ 'ttl_seconds' => 40000 ], [ 'stored' => [ 'exclude_paths' => '' ] ] );
		$free      = [ 'providers' => [ 'old_switch' => [ 'enabled' => true ] ] + $t_providers ];
		[ $new ]   = $t_send( [ 'ttl_seconds' => 40000 ], [ 'stored' => $free ] );
		[ $gone ]  = $t_send( [ 'providers.alias_hosts' => 'b.example.test' ], [ 'stored' => [ 'providers' => [ 'cdn' => [], 'alias_hosts' => [ 'b.example.test' ] ] + $t_providers ] ] );
		$w         = static fn( $r ): string => is_array( $r ) ? $t_json( $r['warnings'] ?? [] ) : 'error';
		return $t_all(
			[
				'數字'       => $t_says( $w( $num ), [ '快取時效', '40000', '21600' ] ),
				'少一行'     => $t_says( $w( $line ), [ '「size」', '沒有存' ] ) && true === $line['updated'],
				'變空的'     => $t_says( $w( $blank ), [ '額外忽略的查詢參數', '空白' ] ) && false === $blank['updated'],
				'別的也變了' => $t_says( $w( $other ), [ '沒有要改', '路徑' ] ),
				'不認得的'   => $t_says( $w( $new ), [ '沒有要改', 'old_switch' ] ),
				'層不見了'   => $t_says( $w( $gone ), [ '沒有要改', '第 1 層' ] ),
			]
		);
	}
);
$t_try(
	'[E3] 被別的快取擋下（409）、規則不合（400）、沒有權限（403）、存不進去（500）：YS CACHE 的中文原因直接轉達，說明有沒有改到',
	static function () use ( $t_send, $t_reply, $t_code, $t_dump, $t_says, $t_all ) {
		$out = [];
		foreach ( [ 409 => 'WP Rocket 正在使用中，而且有自己的頁面快取。', 400 => '「路徑」第 1 行（/*）會符合整個網站，因此沒有儲存設定。', 403 => '你沒有權限。', 500 => '無法儲存設定。' ] as $code => $text ) {
			[ $r ]        = $t_send( [ 'serve_cart_visitors' => true ], [ 'reply' => $t_reply( $code, (string) wp_json_encode( [ 'success' => false, 'data' => [ 'message' => $text ] ] ) ) ] );
			$out[ $code ] = 'ys_mcp_yscache_refused' === $t_code( $r ) && $t_says( $t_dump( $r ), [ $text, 500 === $code ? '重讀' : '沒有改' ] );
		}
		return $t_all( $out );
	}
);
$t_try(
	'[E4] 沒有回應、伺服器出錯、回應看不懂：說結果要確認，只送一次、不重送',
	static function () use ( $t_send, $t_reply, $t_code, $t_dump, $t_says, $t_all ) {
		$out = [];
		foreach (
			[
				'逾時'   => new \WP_Error( 'ys_mcp_yscart_uncertain', '這次的內容已經送到 YS CART 後台，但等了 60 秒沒有收到回應。' ),
				'502'    => $t_reply( 502, '<html>Bad Gateway</html>' ),
				'空的'   => $t_reply( 200, '' ),
				'看不懂' => $t_reply( 200, '{"ok":1}' ),
			] as $case => $reply
		) {
			[ $r, $state ]  = $t_send( [ 'serve_cart_visitors' => true ], [ 'reply' => $reply ] );
			$out[ $case ] = 'ys_mcp_yscache_uncertain' === $t_code( $r ) && $t_says( $t_dump( $r ), [ '結果要確認', '不要直接重送' ] ) && false === strpos( $t_dump( $r ), 'YS CART' ) && 1 === count( $state['sent'] );
		}
		return $t_all( $out );
	}
);
$t_try(
	'[E5] 還沒送出就知道不行：連不到後台、被轉回登入頁、沒有權限、頁面上沒有 nonce、這一版沒有這個動作；都沒有送出或沒有改到',
	static function () use ( $t_send, $t_reply, $t_code, $t_dump, $t_says, $t_all ) {
		$is = static function ( array $with, string $code, int $sent, array $words = [] ) use ( $t_send, $t_code, $t_dump, $t_says ): bool {
			[ $r, $state ] = $t_send( [ 'serve_cart_visitors' => true ], $with );
			return $code === $t_code( $r ) && $sent === count( $state['sent'] ) && false === strpos( $t_dump( $r ), 'YS CART' ) && $t_says( $t_dump( $r ), $words );
		};
		return $t_all(
			[
				'連不到'     => $is( [ 'page' => new \WP_Error( 'ys_mcp_yscart_loopback_failed', '網站連不到自己的後台，YS CART 後台寫入工具無法使用。' ) ], 'ys_mcp_yscache_unreachable', 0 ),
				'登入頁'     => $is( [ 'page' => [ 'code' => 302, 'body' => '', 'location' => wp_login_url( admin_url(), true ) ] ], 'ys_mcp_yscache_unreachable', 0, [ '被轉回登入頁' ] ),
				'沒有權限'   => $is( [ 'page' => $t_reply( 403, 'no' ) ], 'ys_mcp_yscache_unreachable', 0, [ 'HTTP 403' ] ),
				'沒有 nonce' => $is( [ 'page' => $t_reply( 200, '<div class="wrap">YS CACHE</div>' ) ], 'ys_mcp_yscache_update_needed', 0 ),
				'沒有動作'   => $is( [ 'reply' => $t_reply( 400, '0' ) ], 'ys_mcp_yscache_update_needed', 1 ),
				'nonce 不收' => $is( [ 'reply' => $t_reply( 403, '-1' ) ], 'ys_mcp_yscache_unreachable', 1 ),
				'送時連不到' => $is( [ 'reply' => new \WP_Error( 'ys_mcp_yscart_loopback_failed', '網站連不到自己的後台，YS CART 後台寫入工具無法使用。' ) ], 'ys_mcp_yscache_unreachable', 1 ),
			]
		);
	}
);
$t_try(
	'[E6] 送出前再讀一次：開後台頁的這段時間被別人改了要改的那一格就不送；改了同一組的別格，送的是最新的整組',
	static function () use ( $t_send, $t_code, $t_dump, $t_all ) {
		[ $hit, $a ] = $t_send( [ 'assets.css_minify' => false ], [ 'while_open' => static function ( array $site ): array { $site['settings']['assets']['css_minify'] = false; return $site; } ] );
		[ $ok, $b ]  = $t_send( [ 'assets.css_minify' => false ], [ 'while_open' => static function ( array $site ): array { $site['settings']['assets']['js_excludes'] = 'new-handle'; return $site; } ] );
		return $t_all(
			[
				'不送'     => 'ys_mcp_yscache_changed' === $t_code( $hit ) && [] === $a['sent'],
				'最新整組' => is_array( $ok ) && 'new-handle' === ( json_decode( $b['sent'][0]['settings'] ?? '', true )['assets']['js_excludes'] ?? '' ),
			]
		);
	}
);
$t_try(
	'[E7] 送出前那一次讀不到設定：不送；存完重讀讀不到：結果要確認，不說存好了，也不說失敗',
	static function () use ( $t_send, $t_plan, $t_code, $t_dump, $t_says, $t_all ) {
		[ $r, $before ] = $t_send( [ 'providers.alias_hosts' => 'b.example.test' ], [ 'broken' => 1 ] );
		[ $x, $after ]  = $t_send( [ 'serve_cart_visitors' => true ], [ 'broken' => 2 ] );
		$plan           = YSCachePlan::make( new \WP_Error( 'ys_mcp_yscache_unreadable', '讀不到。' ), [ 'changes' => [ 'enabled' => false ], 'expected' => [ 'enabled' => true ] ] );
		return $t_all(
			[
				'不送'     => 'ys_mcp_yscache_unreadable' === $t_code( $r ) && [] === $before['sent'],
				'要確認'   => 'ys_mcp_yscache_uncertain' === $t_code( $x ) && 1 === count( $after['sent'] ) && $t_says( $t_dump( $x ), [ '重讀', '結果要確認', '不要直接重送' ] ),
				'不亂說'   => false === strpos( $t_dump( $x ), '存好了' ) && false === strpos( $t_dump( $x ), '沒有改' ),
				'計畫'     => 'ys_mcp_yscache_unreadable' === $t_code( $plan ),
			]
		);
	}
);

/* ───────────── F 核准單 ───────────── */

echo "── F 核准單\n";

$t_card = static function ( array $changes, ?array $site = null, ?array $expected = null ) use ( $t_plan ): array {
	$plan = $t_plan( $changes, $site, $expected );
	return is_wp_error( $plan ) ? [ 'summary' => $plan->get_error_message(), 'rows' => [], 'warnings' => [], 'notes' => [] ] : YSCacheCard::build( $plan );
};
$t_try_edit(
	'[F1] 一格一列：後台的名稱、前 → 後、選項與開關寫中文、時效寫看得懂的時間',
	static function () use ( $t_card, $t_site, $t_cdn, $t_json, $t_all ) {
		$c    = $t_card( [ 'serve_cart_visitors' => true, 'ttl_seconds' => 1800, 'ttl_unit' => 'min', $t_cdn( $t_site(), 2, 'scope' ) => 'code', 'ttl_paths' => '/news/* 300' ] );
		$rows = array_column( $c['rows'], 'value', 'label' );
		return $t_all(
			[
				'摘要'   => 0 === mb_strpos( $c['summary'], '修改 YS CACHE 設定：' ),
				'開關'   => '關 → 開' === ( $rows['對購物車內有商品的顧客也送出快取頁面'] ?? '' ),
				'時效'   => '28800 秒（8 小時） → 1800 秒（30 分鐘）' === ( $rows['快取時效'] ?? '' ),
				'選項'   => 'HR（小時） → MIN（分鐘）' === ( $rows['時間單位'] ?? '' ),
				'CDN'    => 'JavaScript、CSS、圖片等靜態資源 → JavaScript、CSS' === ( $rows['CDN 第 2 層（Bunny CDN，cdn.example.test）：CDN 傳遞範圍'] ?? '' ),
				'空白的' => '（空白） → /news/* 300' === ( $rows['依路徑縮短 HTML 快取時效'] ?? '' ),
				'沒有代號' => false === strpos( $t_json( $c ), 'serve_cart_visitors' ) && false === strpos( $t_json( $c ), 'ttl_paths' ),
			]
		);
	}
);
$t_try(
	'[F2] 會發生什麼：清整站快取、伺服器與 CDN 一起清；只改預載的留著不清；快取本來就關著的不說會變慢',
	static function () use ( $t_card, $t_site, $t_providers, $t_says, $t_json, $t_all ) {
		$none  = [ 'cdn' => [], 'enhance' => [ 'enabled' => false ] + $t_providers['enhance'] ] + $t_providers;
		$words = static fn( array $c ): string => $t_json( [ $c['warnings'], $c['notes'] ] );
		return $t_all(
			[
				'清整站'       => $t_says( $words( $t_card( [ 'serve_cart_visitors' => true ] ) ), [ '整站的頁面快取會清掉', '變慢' ] ),
				'一起清'       => $t_says( $words( $t_card( [ 'serve_cart_visitors' => true ] ) ), [ 'CDN' ] ) && ! $t_says( $words( $t_card( [ 'serve_cart_visitors' => true ], $t_site( [ 'providers' => $none ] ) ) ), [ 'CDN' ] ),
				'自動清除關著' => ! $t_says( $words( $t_card( [ 'serve_cart_visitors' => true ], $t_site( [ 'auto_purge' => false ] ) ) ), [ 'CDN 的快取也會一起清' ] ),
				'留著'         => ! $t_says( $words( $t_card( [ 'preload_pages' => 20 ] ) ), [ '整站的頁面快取會清掉' ] ) && $t_says( $words( $t_card( [ 'preload_pages' => 20 ] ) ), [ '頁面快取會留著' ] ),
				'關著'         => ! $t_says( $words( $t_card( [ 'serve_cart_visitors' => true ], $t_site( [ 'enabled' => false ] ) ) ), [ '變慢' ] ),
			]
		);
	}
);
$t_try_edit(
	'[F3] 風險高的寫在提醒：關掉自動清除、關掉快取、延後 JavaScript、購物車顧客看快取、電腦手機共用、少掉排除規則、清整個 Cloudflare 區域、公開表單',
	static function () use ( $t_card, $t_site, $t_cdn, $t_says, $t_json, $t_all, $t_absent ) {
		$w = static fn( array $changes, ?array $site = null ): string => $t_json( $t_card( $changes, $site )['warnings'] );
		return $t_all(
			[
				'自動清除' => $t_says( $w( [ 'auto_purge' => false ] ), [ '不會自動更新', '8 小時' ] ),
				'總開關'   => $t_says( $w( [ 'enabled' => false ] ), [ '重新產生' ] ),
				'延後'     => $t_says( $w( [ 'assets.js_defer' => true ] ), [ '購物車', '結帳', '實際' ] ),
				'延後清單' => $t_says( $w( [ 'assets.js_defer_include' => 'slider' ] ), [ '結帳', '實際' ] ) && $t_says( $w( [ 'assets.js_defer_include' => '' ], $t_site( [ 'assets' => [ 'js_defer_include' => 'slider' ] + $t_site()['settings']['assets'] ] ) ), [ '結帳', '實際' ] ),
				'YS CART 購物車' => isset( $t_absent['serve_ys_cart_visitors'] ) || ( $t_says( $w( [ 'serve_ys_cart_visitors' => true ] ), [ '3.0.7', '佈景主題' ] ) && ! $t_says( $w( [ 'serve_ys_cart_visitors' => false ], $t_site( [ 'serve_ys_cart_visitors' => true ] ) ), [ '3.0.7' ] ) ),
				'購物車'   => $t_says( $w( [ 'serve_cart_visitors' => true ] ), [ '佈景主題' ] ) && ! $t_says( $w( [ 'serve_cart_visitors' => false ], $t_site( [ 'serve_cart_visitors' => true ] ) ), [ '佈景主題' ] ),
				'共用'     => isset( $t_absent['share_devices'] ) || $t_says( $w( [ 'share_devices' => true ] ), [ '手機' ] ),
				'少掉'     => $t_says( $w( [ 'exclude_paths' => '/orders/*' ] ), [ '/members/*', '開始被快取' ] ) && ! $t_says( $w( [ 'exclude_paths' => "/members/*\n/orders/*\n/new/" ] ), [ '開始被快取' ] ),
				'整個區域' => $t_says( $w( [ $t_cdn( $t_site(), 1, 'purge_entire_zone' ) => true ] ), [ '其他網站' ] ),
				'表單'     => $t_says( $w( [ 'public_cf7_paths' => '/contact/' ] ), [ '付款', '個人資料' ] ),
				'提前快取' => $t_says( $t_json( $t_card( [ 'early' => true ], $t_site( [ 'early' => false ] ) ) ), [ 'wp-config.php' ] ),
			]
		);
	}
);
$t_try(
	'[F4] 清單（多行）只寫多出與少掉的，一行一條、分得出是一條還是兩條；改很多格時摘要寫得下；核准單裡沒有金鑰與編號',
	static function () use ( $t_card, $t_token, $t_zone, $t_json, $t_all ) {
		$row  = static fn( array $changes ): string => (string) ( $t_card( $changes )['rows'][0]['value'] ?? '' );
		$c    = $t_card( [ 'exclude_paths' => "/orders/*\n/new/*" ] );
		$many = $t_card( [ 'serve_cart_visitors' => true, 'early' => false, 'preload' => false, 'prefetch' => false, 'auto_detect' => false, 'assets.js_minify' => true, 'assets.css_minify' => false, 'providers.alias_hosts' => '' ] );
		$text = $t_json( [ $c, $many ] );
		return $t_all(
			[
				'多出少掉' => "多出：/new/*\n少掉：/members/*" === ( $c['rows'][0]['value'] ?? '' ),
				'好幾行'   => [
					"多出：\n/new/*\n/x/\n少掉：\n/members/*\n/orders/*",
					"（空白） →\nvip_\nmember_",
					"/members/*\n/orders/*\n→ （空白）",
				] === [ $row( [ 'exclude_paths' => "/new/*\n/x/" ] ), $row( [ 'exclude_cookies' => "vip_\nmember_" ] ), $row( [ 'exclude_paths' => '' ] ) ],
				'提醒裡'   => false !== mb_strpos( $t_json( $t_card( [ 'exclude_paths' => '' ] )['warnings'] ), '「/members/*」「/orders/*」' ),
				'被改過'   => false !== mb_strpos( $t_card( [ 'exclude_paths' => '' ], null, [ 'exclude_paths' => '/x/' ] )['summary'], '現在是：「/members/*」「/orders/*」。' ),
				'等幾項'   => false !== mb_strpos( $many['summary'], '等 8 項' ) && 8 === count( $many['rows'] ),
				'沒有金鑰' => [] === array_filter( array_merge( array_values( $t_token ), [ $t_zone ] ), static fn( string $one ): bool => false !== strpos( $text, $one ) ),
			]
		);
	}
);
$t_try(
	'[F5] 排除 Cookie、User-Agent 寫得太寬：提醒幾乎所有訪客都看不到快取；只看這次多出來的行',
	static function () use ( $t_card, $t_site, $t_says, $t_json, $t_all ) {
		$w   = static fn( array $changes, array $site = [] ): string => $t_json( $t_card( $changes, $t_site( $site ) )['warnings'] );
		$out = [];
		foreach ( [ 'exclude_agents' => [ 'Mozilla', 'AppleWebKit', 'safari', 'Chrome/120.0', 'Gecko', 'x', 'Go' ], 'exclude_cookies' => [ '*', '_ga', 'a', 'wp*' ] ] as $name => $lines ) {
			foreach ( $lines as $line ) {
				$out[ $line ] = $t_says( $w( [ $name => $line ] ), [ '幾乎所有訪客都看不到快取', '：「' . $line . '」' ] );
			}
		}
		foreach ( [ 'exclude_agents' => 'ExampleBot', 'exclude_cookies' => 'private_session_' ] as $name => $line ) {
			$out[ $line ] = ! $t_says( $w( [ $name => $line ] ), [ '幾乎所有訪客' ] );
		}
		$out['User-Agent 的 *'] = $t_says( $w( [ 'exclude_agents' => 'ExampleBot*' ] ), [ '不能用 *', 'ExampleBot*' ] );
		$out['有 ; 的']         = $t_says( $w( [ 'exclude_agents' => 'ExampleBot; OtherBot' ] ), [ '不會拆成兩個', '「ExampleBot; OtherBot」' ] ) && $t_says( $w( [ 'exclude_agents' => 'FBAN/FBIOS;FBAV' ] ), [ '不會拆成兩個', '「FBAN/FBIOS;FBAV」' ] );
		$out['原本就在的']      = ! $t_says( $w( [ 'exclude_agents' => "Mozilla\nExampleBot" ], [ 'exclude_agents' => 'Mozilla' ] ), [ '幾乎所有訪客' ] );
		return $t_all( $out );
	}
);
$t_try(
	'[F6] 存完內容會不見的不認得的格子放在提醒，不說後台存也會這樣；只是補上或換掉的寫在說明',
	static function () use ( $t_plan, $t_says, $t_json, $t_all ) {
		$plan = $t_plan( [ 'serve_cart_visitors' => true ] );
		if ( is_wp_error( $plan ) ) {
			return $plan->get_error_message();
		}
		$one  = static fn( string $name, bool $lost ): array => [ 'name' => $name, 'label' => $name, 'lost' => $lost ];
		$card = YSCacheCard::build( [ 'also' => [ 'edge_key' => $one( 'edge_key', true ), 'providers.x.new' => $one( 'providers.x.new', false ) ] ] + $plan );
		$none = YSCacheCard::build( [ 'also' => [] ] + $plan );
		$w    = $t_json( $card['warnings'] );
		$n    = $t_json( $card['notes'] );
		return $t_all(
			[
				'提醒'     => $t_says( $w, [ '存完這幾格的內容會不見：「edge_key」', '這一版 YS CACHE 沒有', '不是這次要改的' ] ) && ! $t_says( $w, [ 'providers.x.new' ] ) && ! $t_says( $w, [ '每次儲存' ] ),
				'說明'     => $t_says( $n, [ 'providers.x.new' ] ) && ! $t_says( $n, [ 'edge_key' ] ),
				'平常不說' => ! $t_says( $t_json( $none ), [ '會不見' ] ) && ! $t_says( $t_json( $none ), [ '不是這次要改的' ] ),
			]
		);
	}
);

/* ───────────── G YS CACHE 自己的程式 ───────────── */

echo "── G YS CACHE 自己的程式\n";

if ( null === $t_live ) {
	$t_skipped( '[G] 試算、整站規則、中文名稱', '這個網站沒有 YS CACHE' );
} elseif ( null !== $t_live['locked'] ) {
	$t_try(
		'[G0] 這一版 YS CACHE 改不了：讀得到、不出錯，送出改動會說要先更新',
		static function () use ( $t_code, $t_dump ) {
			$read = YSCacheSettingsTools::get( [] );
			$r    = YSCacheSettingsTools::validate_update( [ 'changes' => [ 'enabled' => true ], 'expected' => [ 'enabled' => false ] ] );
			return ( is_wp_error( $read ) ? 'ys_mcp_yscache_unreadable' === $t_code( $read ) : isset( $read['note'] ) ) && 'ys_mcp_yscache_update_needed' === $t_code( $r ) ? true : $t_dump( $read ) . '／' . $t_dump( $r );
		}
	);
} else {
	$t_try(
		'[G1] 用 YS CACHE 的整理程式試算：改一層的一格，兩層與三個權杖都還在；人工確認的勾選沒有變',
		static function () use ( $t_plan, $t_site, $t_cdn, $t_token, $t_all ) {
			$site = $t_site();
			$plan = $t_plan( [ $t_cdn( $site, 2, 'auto_purge' ) => 'inherit' ], $site );
			if ( is_wp_error( $plan ) ) {
				return $plan->get_error_message();
			}
			$after = YSCacheGroups::trial( $site['settings'], $plan['payload'] )['providers'];
			return $t_all(
				[
					'改到了'   => 'inherit' === $after['cdn'][1]['auto_purge'] && 'inherit' === $after['cdn'][0]['auto_purge'],
					'權杖'     => $t_token['cloudflare'] === $after['cdn'][0]['token'] && $t_token['bunny'] === $after['cdn'][1]['token'] && $t_token['enhance'] === $after['enhance']['token'],
					'人工確認' => true === $after['cdn'][0]['html_cache_verified'] && true === $after['enhance']['rules_verified'] && true === $after['litespeed']['rules_verified'],
				]
			);
		}
	);
	$t_try(
		'[G2] 會連帶清掉沒有要改的東西就不送：關 YS CLOUD、關掉有人工確認的那一層、拿掉它的別名',
		static function () use ( $t_plan, $t_site, $t_cdn, $t_providers, $t_layers, $t_code, $t_dump, $t_says, $t_all ) {
			$site  = $t_site();
			$is    = static fn( $r, array $words ): bool => 'ys_mcp_yscache_side_effect' === $t_code( $r ) && $t_says( $t_dump( $r ), $words );
			$plain = $t_providers;
			$plain['enhance']['rules_verified']        = false;
			$plain['cdn'][0]['html_cache_verified']    = false;
			$alias = $t_site( [ 'providers' => [ 'cdn' => [ [ 'hostname' => 'alias.example.test' ] + $t_layers[0] ] ] + $t_providers ] );
			return $t_all(
				[
					'YS CLOUD' => $is( $t_plan( [ 'providers.enhance.enabled' => false ], $site ), [ '繞過快取' ] ),
					'關一層'   => $is( $t_plan( [ $t_cdn( $site, 1, 'enabled' ) => false ], $site ), [ '第 1 層', '我已確認' ] ),
					'別名'     => $is( $t_plan( [ 'providers.alias_hosts' => '' ], $alias ), [ '第 1 層' ] ),
					'沒勾的可以' => ! is_wp_error( $t_plan( [ 'providers.enhance.enabled' => false ], $t_site( [ 'providers' => $plain ] ) ) ) && ! is_wp_error( $t_plan( [ $t_cdn( $site, 1, 'enabled' ) => false ], $t_site( [ 'providers' => $plain ] ) ) ),
				]
			);
		}
	);
	$t_try(
		'[G3] 送了也存不進去或沒有作用的先說：沒有主機名稱不能改寫網址、YS CLOUD 還沒連線與 CDN 層沒填金鑰不能開、壓縮排除的寫法不對',
		static function () use ( $t_plan, $t_site, $t_cdn, $t_providers, $t_code, $t_dump, $t_says, $t_all ) {
			$site = $t_site();
			$off  = $t_site( [ 'providers' => [ 'enhance' => [ 'enabled' => false, 'rules_verified' => false, 'delegate_html' => false, 'url' => '', 'domain_id' => '', 'org_id' => '', 'token' => '' ] ] + $t_providers ], [ 'connected' => false ] );
			$a    = $t_plan( [ $t_cdn( $site, 1, 'rewrite_urls' ) => true ], $site );
			$b    = $t_plan( [ 'providers.enhance.enabled' => true ], $off );
			$c    = $t_plan( [ 'assets.css_excludes' => "theme-style\nbad rule here" ], $site );
			$open = static function ( string $token ) use ( $t_plan, $t_site, $t_cdn, $t_providers ) { // 打開一層關著的 CDN。
				$one = $t_site( [ 'providers' => [ 'cdn' => [ [ 'provider' => 'bunny', 'enabled' => false, 'zone_id' => '654321', 'hostname' => 'cdn.example.test', 'scope' => 'static', 'token' => $token ] + $t_providers['cdn'][1] ] ] + $t_providers ] );
				return $t_plan( [ $t_cdn( $one, 1, 'enabled' ) => true ], $one );
			};
			$d    = $open( '' );
			$e    = $open( 'bunny-test-key-0009' );
			return $t_all(
				[
					'改寫網址' => 'ys_mcp_yscache_not_kept' === $t_code( $a ) && $t_says( $t_dump( $a ), [ '第 1 層' ] ),
					'YS CLOUD' => 'ys_mcp_yscache_not_connected' === $t_code( $b ),
					'沒填金鑰' => 'ys_mcp_yscache_not_connected' === $t_code( $d ) && $t_says( $t_dump( $d ), [ '第 1 層', '金鑰', 'ys-cache-panel-cdn' ] ),
					'填了可以' => ! is_wp_error( $e ),
					'排除寫法' => 'ys_mcp_yscache_not_kept' === $t_code( $c ) && $t_says( $t_dump( $c ), [ 'bad rule here' ] ),
				]
			);
		}
	);
	$t_try(
		'[G4] 會符合整站的排除規則、不能用的永遠清除路徑、看不懂的縮短時效，在開核准單之前就說是哪一行',
		static function () use ( $t_plan, $t_code, $t_dump, $t_says, $t_all ) {
			$is = static fn( $r, array $words ): bool => 'ys_mcp_yscache_bad_value' === $t_code( $r ) && $t_says( $t_dump( $r ), $words );
			return $t_all(
				[
					'不快取整站' => $is( $t_plan( [ 'exclude_paths' => "/members/*\n/*" ] ), [ '第 2 行', '整個網站' ] ),
					'不預載整站' => $is( $t_plan( [ 'preload_exclude' => '/*' ] ), [ '第 1 行', '整個網站' ] ),
					'萬用字元'   => $is( $t_plan( [ 'always_purge' => "/news/\n/blog/*" ] ), [ '第 2 行', '萬用字元' ] ),
					'別的網站'   => $is( $t_plan( [ 'always_purge' => 'https://other.example.org/x/' ] ), [ '第 1 行' ] ),
					'太多行'     => $is( $t_plan( [ 'always_purge' => implode( "\n", array_map( static fn( int $i ): string => "/p{$i}/", range( 1, 51 ) ) ) ] ), [ '50' ] ),
					'時效寫錯'   => $is( $t_plan( [ 'ttl_paths' => "/news/* 300\n/blog/* 5min" ] ), [ '第 2 行', '路徑 秒數' ] ),
					'一般的可以' => ! is_wp_error( $t_plan( [ 'exclude_paths' => '/account/*', 'always_purge' => "/news/\n/blog/", 'ttl_paths' => "/news/* 300\n/blog/ 60" ] ) ),
				]
			);
		}
	);
	if ( ! $t_whole ) {
		$t_skipped( '[G9][G10] 整份試算', '這一版 YS CACHE 沒有整份的整理程式' );
	} else {
		$t_try(
			'[G9] 整份試算：YS CACHE 會拿掉、會改寫的行，在開核准單之前就說是哪一行、會變成什麼；一般的寫法照過',
			static function () use ( $t_plan, $t_code, $t_dump, $t_says, $t_all ) {
				$is   = static fn( $r, array $words ): bool => 'ys_mcp_yscache_not_kept' === $t_code( $r ) && $t_says( $t_dump( $r ), $words );
				$mix  = static function ( bool $slash, string $kept ) use ( $t_plan, $is ): bool { // 固定網址結尾有沒有斜線，存下來的不一樣。
					$was                                         = $GLOBALS['wp_rewrite']->use_trailing_slashes;
					$GLOBALS['wp_rewrite']->use_trailing_slashes = $slash;
					$r                                         = $t_plan( [ 'preload_exclude' => "/x/(.*)\n/y/?a=1" ] );
					$GLOBALS['wp_rewrite']->use_trailing_slashes = $was;
					return $is( $r, [ '第 1 行', '第 2 行', '不會照原來的寫法存', '存下來的只有：「' . $kept . '」' ] );
				};
				return $t_all(
					[
						'永遠清除'   => $is( $t_plan( [ 'always_purge' => "/news/\n" . home_url( '/blog/' ) ] ), [ '第 2 行', '會存成 /blog/' ] ),
						'不預載'     => $is( $t_plan( [ 'preload_exclude' => 'author/*' ] ), [ '第 1 行', '會存成 /author/*' ] ),
						'混在一起'   => $mix( false, '/x/*' ),
						'結尾有斜線' => $mix( true, '/x/*/' ),
					'別名網域'   => $is( $t_plan( [ 'providers.alias_hosts' => "alias.example.test\nbad_host" ] ), [ '第 2 行', 'bad_host' ] ),
						'一般的可以' => ! is_wp_error( $t_plan( [ 'cache_query_params' => "color\nsize", 'always_purge' => '/news/', 'preload_exclude' => '/author/*', 'ignore_params' => 'ref', 'exclude_cookies' => 'private_session_', 'exclude_agents' => 'ExampleBot' ] ) ),
					]
				);
			}
		);
		$t_try(
			'[G10] 整份試算跟只算整組的結果一樣；叫不到整份的整理程式時照樣算得出整組',
			static function () use ( $t_site, $t_cdn, $t_all ) {
				$site  = $t_site();
				$pay   = YSCacheGroups::payload( $site, [ $t_cdn( $site, 2, 'auto_purge' ) => 'inherit', 'assets.js_minify' => true, 'preload_types.posts' => false, 'serve_cart_visitors' => true ] );
				$old   = [ 'old_top' => 'x' ] + $site['settings']; // 真的存檔會丟掉最外層不認得的，試算不能把它補回來。
				$whole = YSCacheGroups::trial( $old, $pay );
				$parts = YSCacheGroups::trial_parts( $old, $pay );
				return $t_all(
					[
						'是整份的' => is_array( YSCacheEnv::inside( 'sanitize', [ $pay, $site['settings'] ] ) ) && ! array_key_exists( 'old_top', (array) $whole ) && array_key_exists( 'old_top', (array) $parts ) && [] === array_diff( [ 'posts', 'tags' ], $whole['preload_skip'] ),
						'整組一樣' => $whole['providers'] === $parts['providers'] && $whole['assets'] === $parts['assets'] && true === $whole['serve_cart_visitors'],
						'叫不到'   => null === YSCacheEnv::inside( 'no_such_method', [] ),
					]
				);
			}
		);
	}
	$t_try(
		'[G11] 設定裡有這一版 YS CACHE 已經沒有的舊格子時（供應商裡的、最外層的），照樣可以改別的；核准單先提醒哪幾格的內容會不見',
		static function () use ( $t_plan, $t_site, $t_providers, $t_cdn, $t_json, $t_says, $t_dump, $t_all, $t_whole, $t_absent ) {
			$t_term = static fn( string $name ): string => '「' . YSCacheEnv::term( [ YSCacheCatalog::def( $name )['id'], YSCacheCatalog::def( $name )['label'] ] ) . '」';
			$old    = $t_providers;
			$old['enhance']['old_flag'] = true;
			$old['cdn'][1]['old_text']  = 'x';
			$old['opcache']             = [ 'enabled' => true ]; // 0.2.0-beta.14 以前偵測到 OPcache 就會存下來。
			$old['old_switch']          = [ 'enabled' => true, 'mode' => 'x' ];
			$site = $t_site( [ 'old_top' => 'x', 'old_on' => true, 'old_off' => false, 'providers' => $old ] );
			$a    = $t_plan( [ 'serve_cart_visitors' => true ], $site );
			$b    = $t_plan( [ $t_cdn( $site, 2, 'auto_purge' ) => 'inherit' ], $site );
			if ( is_wp_error( $a ) || is_wp_error( $b ) ) {
				return $t_dump( $a ) . $t_dump( $b );
			}
			$back  = $t_plan( [ 'serve_cart_visitors' => true ], $t_site( array_intersect_key( [ 'object_upkeep' => 'daily', 'upkeep_hour' => 0 ], $t_absent ) + $t_absent ) ); // 從新版換回來的網站，這兩格改過。
			$warn  = static fn( array $plan ): string => $t_json( YSCacheCard::build( $plan )['warnings'] );
			$notes = static fn( array $plan ): string => $t_json( YSCacheCard::build( $plan )['notes'] );
			$site  = $t_site( [ 'providers' => YSCacheGroups::trial( $t_site()['settings'], YSCacheGroups::unchanged( $t_site(), [ 'providers' => 1 ] ) )['providers'] ] ); // 這一版自己會補的格子先補齊。
			$plain = $t_plan( [ $t_cdn( $site, 2, 'auto_purge' ) => 'inherit' ], $site );
			return $t_all(
				[
					'供應商裡的' => $t_says( $warn( $b ), [ '內容會不見', 'old_switch.enabled', 'old_switch.mode' ] ) && ! $t_says( $warn( $b ), [ 'OPcache' ] ),
					'最外層的'   => ! $t_whole || ( $t_says( $warn( $a ), [ '內容會不見', '「old_top」', '「old_on」' ] ) && ! $t_says( $warn( $a ), [ 'old_off' ] ) && $t_says( $notes( $a ), [ 'old_off' ] ) && $t_says( $warn( $b ), [ '「old_top」' ] ) ),
					'換回舊版的' => ! isset( $t_absent['object_upkeep'] ) || ( ! is_wp_error( $back ) && $t_says( $warn( $back ), [ '內容會不見', $t_term( 'object_upkeep' ), $t_term( 'upkeep_hour' ) ] ) && ! $t_says( $warn( $back ), [ $t_term( 'share_devices' ) ] ) && ! $t_says( $warn( $back ), [ $t_term( 'object_limit_mb' ) ] ) && ! $t_says( $warn( $back ), [ $t_term( 'opcache_upkeep' ) ] ) ),
					'沒送供應商' => ! $t_whole || $t_says( $warn( $a ), [ 'old_switch.enabled' ] ), // 整份整理時供應商也會重新整理。
					'平常不說'   => ! $t_says( $warn( $plain ), [ '會不見' ] ) && ! $t_says( $notes( $plain ), [ '不是這次要改的' ] ),
				]
			);
		}
	);
	$t_try(
		'[G12] 資料庫這次查不到設定：讀、開單前的檢查、核准單都說讀不到，不把預設值當成現值',
		static function () use ( $t_code, $t_dump, $t_says, $t_all ) {
			$break = static fn( $q ) => 1 === preg_match( "/ys_cache_settings WHERE setting_name = 'settings'/", (string) $q ) ? 'SELECT broken FROM ysmcp_no_such_table' : $q;
			$input = [ 'changes' => [ 'providers.alias_hosts' => 'b.example.test' ], 'expected' => [ 'providers.alias_hosts' => '' ] ];
			$hide  = $GLOBALS['wpdb']->suppress_errors( true );
			add_filter( 'query', $break );
			$got   = [ '讀' => YSCacheSettingsTools::get( [] ), '檢查' => YSCacheSettingsTools::validate_update( $input ), '核准單' => YSCacheSettingsTools::preview_update( $input ), '改' => YSCacheSettingsTools::update( $input ) ];
			remove_filter( 'query', $break );
			$GLOBALS['wpdb']->suppress_errors( $hide );
			YSCacheEnv::site( true );
			return $t_all( array_map( static fn( $r ): bool => 'ys_mcp_yscache_unreadable' === $t_code( $r ) && $t_says( $t_dump( $r ), [ '這次讀不到', '沒有改任何東西', '讀得到再改' ] ), $got ) );
		}
	);
	if ( ! $t_whole ) {
		$t_skipped( '[G13] 原本存著的內容不合規則', '這一版 YS CACHE 沒有整份的整理程式' );
	} else {
		$t_try(
			'[G13] 原本存著的內容 YS CACHE 存檔時會改寫：改別的格子先擋下，說是哪一格；這次一起改那一格就可以',
			static function () use ( $t_plan, $t_site, $t_code, $t_dump, $t_says, $t_all ) {
				$site = $t_site( [ 'preload_exclude' => '/blog/(.*)' ] );
				$size = $t_site( [ 'cache_query_params' => "color\nPA_Size" ] );
				$r    = $t_plan( [ 'serve_cart_visitors' => true ], $site );
				return $t_all(
					[
						'擋下'   => 'ys_mcp_yscache_side_effect' === $t_code( $r ) && $t_says( $t_dump( $r ), [ '原本存的內容', '（/blog/(.*)）會存成 /blog/*', '按一次儲存', '一起改' ] ),
						'一起改' => ! is_wp_error( $t_plan( [ 'serve_cart_visitors' => true, 'preload_exclude' => '/blog/*' ], $site ) ),
						'參數'   => $t_says( $t_dump( $t_plan( [ 'serve_cart_visitors' => true ], $size ) ), [ '原本存的內容', '（PA_Size）', '按一次儲存' ] ) && ! is_wp_error( $t_plan( [ 'serve_cart_visitors' => true, 'cache_query_params' => 'color' ], $size ) ),
					]
				);
			}
		);
	}
	$t_try_edit(
		'[G14] 參數與 Cookie 名稱收不收，跟這個網站的 YS CACHE 真的會用的一樣；標題有全形標點的網址照填會收，YS CACHE 也對得到；照填會被擋的，編碼過的網址會收',
		static function () use ( $t_live ) {
			$bad   = [];
			$early = '\\YangSheep\\Cache\\YSCacheEarly';
			$uses  = [
				'ignore_params'      => static fn( string $line ): array => $early::config( [ 'ignore_params' => $line ] + $t_live['settings'], true )['ignore_params'],
				'cache_query_params' => static fn( string $line ): array => YSCacheInput::lines( (string) YSCacheEnv::inside( 'queryNames', [ $line ] ) ),
			];
			foreach ( [ 'ref', 'Ref', 'a.b', 'a-b', 'a_b', 'item[]', '1', 'utm_*', '?ref', '&ref', 'ref=1', '優惠', 'a|b', 'a+b', 'a%20b', 'a:b', 'a~b', 'a,b', str_repeat( 'a', 64 ), str_repeat( 'a', 65 ) ] as $line ) {
				foreach ( $uses as $name => $use ) {
					$takes = [ strtolower( $line ) ] === $use( $line );
					if ( $takes !== ( '' === YSCacheNameRules::problem( $name, $line, '' ) ) ) {
						$bad[] = $name . ' ' . $line . ( $takes ? ' YS CACHE 會用，這裡擋了' : ' YS CACHE 不會用，這裡收了' );
					}
				}
			}
			$deny = static fn( string $line ): array => $early::config( [ 'exclude_cookies' => $line ] + $t_live['settings'], true )['deny_cookies'];
			foreach ( [ 'vip_', 'vip_*', 'a*b', 'a|b', 'a(b)', 'a:b', '"a"', 'a/b', 'item[]', '%E6%9C%83_', '會員_', 'a_ b_', 'a_=1', 'a_、b_', str_repeat( 'a', 128 ), str_repeat( 'a', 129 ) ] as $line ) {
				$takes = [ rtrim( $line, '*' ) ] === array_values( array_diff( $deny( $line ), $deny( '' ) ) );
				if ( $takes !== ( '' === YSCacheNameRules::problem( 'exclude_cookies', $line, '' ) ) ) {
					$bad[] = 'exclude_cookies ' . $line . ( $takes ? ' YS CACHE 會用，這裡擋了' : ' YS CACHE 不會用，這裡收了' );
				}
			}
			$early::config( $t_live['settings'], true );
			foreach ( [ [ '關於我們，', '子頁' ], [ '，乙' ] ] as $titles ) {
				$path = '/' . implode( '/', array_map( 'sanitize_title', $titles ) ) . '/';
				$line = '/' . implode( '/', array_map( 'rawurlencode', $titles ) ) . '/'; // 網址列複製出來的是大寫。
				if ( '' === YSCachePathRules::problem( 'exclude_paths', rawurldecode( $line ), '' ) ) {
					$bad[] = rawurldecode( $line ) . ' 照填就收了';
				}
				if ( '' !== YSCachePathRules::problem( 'exclude_paths', $line, '' ) || true !== YSCacheEnv::inside( 'excludedPath', [ [ 'exclude_paths' => $line ], $path ] ) ) {
					$bad[] = $line . ' 不收，或 YS CACHE 對不到：' . YSCachePathRules::problem( 'exclude_paths', $line, '' );
				}
			}
			foreach ( [ '上衣／外套', 'A＊B 聯名', '關於我們，' ] as $title ) {
				$line = rawurldecode( '/product-category/' . sanitize_title( $title ) . '/' );
				$why  = YSCachePathRules::problem( 'exclude_paths', $line, '' );
				if ( '' !== $why || true !== YSCacheEnv::inside( 'match', [ $line, $line, 'path' ] ) || 1 !== preg_match( '/[／＊，]/u', $line ) ) {
					$bad[] = $title . ' ' . $line . '：' . $why;
				}
			}
			return [] === $bad ? true : implode( '；', $bad );
		}
	);
	$t_defaults = array_intersect_key( array_filter( array_map( static fn( array $def ) => $def['base'] ?? null, YSCacheCatalog::FIELDS ), static fn( $v ): bool => null !== $v ), (array) YSCacheEnv::call( 'Database\\YSCacheSettingsRepo::defaults' ) );
	if ( [] === $t_defaults && [] !== $t_absent ) {
		$t_skipped( '[G15] 清單裡寫的預設值跟 YS CACHE 的一樣', '這一版 YS CACHE 沒有這幾格' );
	} else {
		$t_try(
			'[G15] 清單裡寫的預設值跟 YS CACHE 的一樣（換回舊版時，用來看留下的格子有沒有改過）',
			static function () use ( $t_defaults, $t_json ) {
				$real = array_intersect_key( YSCacheEnv::call( 'Database\\YSCacheSettingsRepo::defaults' ), $t_defaults );
				ksort( $real );
				ksort( $t_defaults );
				return 4 === count( $t_defaults ) && $real === $t_defaults ? true : $t_json( $real ) . '／' . $t_json( $t_defaults );
			}
		);
	}
	$t_try(
		'[G5] 別的外掛的頁面快取在運作時，不能打開 YS CACHE 的快取，原因用 YS CACHE 的說法；改別的格子照樣可以',
		static function () use ( $t_plan, $t_site, $t_code, $t_dump, $t_says, $t_all ) {
			$other  = static fn( $list ): array => array_merge( (array) $list, [ 'wp-rocket/wp-rocket.php' ] );
			add_filter( 'option_active_plugins', $other );
			$a = $t_plan( [ 'enabled' => true ], $t_site( [ 'enabled' => false ] ) );
			$b = $t_plan( [ 'ttl_paths' => '/news/* 300' ] );
			$c = YSCacheEnv::page_cache( $t_site()['settings'] );
			remove_filter( 'option_active_plugins', $other );
			return $t_all(
				[
					'擋下'     => 'ys_mcp_yscache_blocked' === $t_code( $a ) && $t_says( $t_dump( $a ), [ 'WP Rocket' ] ),
					'別的可以' => ! is_wp_error( $b ),
					'讀得到'   => $t_says( $c['blocked_by'] ?? '', [ 'WP Rocket' ] ),
					'拿掉就好' => ! is_wp_error( $t_plan( [ 'enabled' => true ], $t_site( [ 'enabled' => false ] ) ) ) || '' !== ( YSCacheEnv::page_cache( $t_site()['settings'] )['blocked_by'] ?? '' ),
				]
			);
		}
	);
	$t_try(
		'[G6] 這一版的每一格都認得（沒有「不認得」的）、名稱都是中文；上下限從 YS CACHE 讀',
		static function () use ( $t_live ) {
			$bad = [];
			foreach ( YSCacheFields::all( $t_live ) as $name => $m ) {
				if ( YSCacheCatalog::OTHER_TAB === $m['tab'] || ( 1 !== preg_match( '/\p{Han}/u', $m['label'] ) && ! in_array( $m['label'], [ 'Cookie', 'User-Agent' ], true ) ) ) {
					$bad[] = $name . '（' . $m['label'] . '）';
				}
			}
			return [] === $bad ? true : implode( '、', $bad );
		}
	);
	if ( 'zh_TW' === get_locale() && version_compare( $t_live['version'], '0.2.0-beta.15', '>=' ) ) {
		$t_try(
			'[G7] 自己備用的中文名稱與選項，跟 YS CACHE 畫面上的一樣（0.2.0-beta.15 以上；這一版沒有的格子不看；每一句英文原文都找得到翻譯）',
			static function () use ( $t_absent ) {
				$bad  = [];
				$gone = array_map( static fn( string $name ): string => YSCacheCatalog::def( $name )['id'] ?? '', array_keys( $t_absent ) );
				foreach ( YSCacheCatalog::terms() as $id => $own ) {
					if ( in_array( $id, $gone, true ) ) {
						continue;
					}
					$theirs = translate( $id, 'ys-cache' ); // phpcs:ignore WordPress.WP.I18n -- 核對用。
					if ( $theirs !== $own ) {
						$bad[] = "{$id}：{$theirs} ≠ {$own}";
					}
				}
				return [] === $bad ? true : implode( '；', $bad );
			}
		);
	} else {
		$t_skipped( '[G7] 備用的中文名稱跟畫面一樣', '只在繁體中文網站、0.2.0-beta.15 以上核對' );
	}
	$t_try(
		'[G16] 資料庫沒連上時（wpdb 不留錯誤訊息，YS CACHE 會回預設值）：讀設定要回讀不到，不能把預設值當現值',
		static function () use ( $t_code, $t_all ) {
			global $wpdb;
			$was = $wpdb->ready;
			try {
				$wpdb->ready = false;
				$down        = \YangSheep\MCP\Tools\YSCache\YSCacheEnv::site( true );
			} finally {
				$wpdb->ready = $was;
			}
			$back = \YangSheep\MCP\Tools\YSCache\YSCacheEnv::site( true );
			return $t_all(
				[
					'沒連上回讀不到' => 'ys_mcp_yscache_unreadable' === $t_code( $down ),
					'連上後照常讀'   => is_array( $back ) && [] !== $back['settings'],
				]
			);
		}
	);
	$t_try(
		'[G8] 讀取工具：每個分頁都有、金鑰沒有值、頁面快取由誰負責；可以只讀一個分頁；讀不改任何東西',
		static function () use ( $t_all, $t_dump ) {
			$before = YSCacheEnv::site( true )['settings'];
			$run    = YSReadOnlyGuard::run( static fn() => YSCacheSettingsTools::get( [] ) );
			$all    = is_array( $run ) && array_key_exists( 'result', $run ) ? $run['result'] : $run;
			$one    = YSCacheSettingsTools::get( [ 'tab' => 'opcache' ] );
			if ( ! is_array( $all ) || ! is_array( $one ) ) {
				return $t_dump( $all ) . '／' . $t_dump( $one );
			}
			return $t_all(
				[
					'分頁'       => count( $all['tabs'] ) >= 10 && [ 'opcache' ] === array_column( $one['tabs'], 'tab' ),
					'誰負責'     => '' !== ( $all['page_cache']['label'] ?? '' ),
					'網址'       => false !== strpos( $one['tabs'][0]['page_url'], 'admin.php?page=ys-cache#ys-cache-panel-opcache' ),
					'沒有改'     => $before === YSCacheEnv::site( true )['settings'],
					'分頁不存在' => 'ys_mcp_invalid_input' === ( is_wp_error( $x = YSCacheSettingsTools::get( [ 'tab' => 'nope' ] ) ) ? $x->get_error_code() : '' ),
				]
			);
		}
	);
}

/* ───────────── H 真的存一次 ───────────── */

echo "── H 真的存一次\n";

$t_busy = null !== $t_live && ( [] !== (array) ( $t_live['settings']['providers']['cdn'] ?? [] ) || $t_live['connected'] );
if ( null === $t_live || null !== $t_live['locked'] || ! class_exists( $t_repo ) ) {
	$t_skipped( '[H] 存一次再改回來', '沒有 YS CACHE，或這一版改不了' );
} elseif ( $t_busy ) {
	$t_skipped( '[H] 存一次再改回來', '這個網站有真的 CDN 或 YS CLOUD 連線，不拿來測' );
} elseif ( ! current_user_can( 'manage_options' ) ) {
	$t_skipped( '[H] 存一次再改回來', '要用網站管理員的身分跑（--user）' );
} else {
	$t_original = $t_repo::get( true );
	$t_restore  = static function () use ( $t_repo, $t_original ): void { // 清一次：測試期間用測試設定產生的頁面不能再送出去，YS CACHE 也會照還原的設定重寫它的讀取檔。
		static $done = false;
		if ( ! $done ) {
			$done = true;
			$t_repo::save( $t_original );
			YSCacheEnv::call( 'YSCache::purge', [ 'local' ] );
		}
	};
	register_shutdown_function( $t_restore );
	// 兩層測試用的 CDN：API 清除與網址改寫都關著，不會連到任何 CDN 商，網頁上的檔案網址也不會變。權杖是假的。
	$t_test_layers = [ [ 'enabled' => false, 'html_cache_verified' => false, 'auth_email' => '' ] + $t_layers[0], [ 'enabled' => false, 'rewrite_urls' => false ] + $t_layers[1] ];
	$t_test        = $t_original;
	$t_test['providers']                = $t_live['shape'];
	$t_test['providers']['cdn']         = $t_test_layers;
	$t_test['providers']['alias_hosts'] = [ 'alias.example.test' ];
	$t_test['providers']['enhance']     = [ 'enabled' => false, 'rules_verified' => false, 'delegate_html' => false ] + $t_providers['enhance'];
	$t_test['providers']['old_switch']  = [ 'enabled' => true ]; // 這一版不認得的開關與更新前留下的開關：第一次儲存會被 YS CACHE 拿掉，不能因此改不了，也不是別人改的。
	$t_test['providers']['opcache']     = [ 'enabled' => true ];
	$t_test['old_top']                  = 'x'; // 最外層的也一樣。
	$t_test                            += $t_absent; // 從新版換回來的網站，設定裡會留著這一版沒有的格子。
	$t_repo::save( $t_test );
	/** 讀、改、送：expected 用讀取工具回的值。 */
	$t_update = static function ( array $changes, ?array $expected = null ) {
		$now = [];
		foreach ( YSCacheSettingsTools::get( [] )['tabs'] as $tab ) {
			foreach ( $tab['fields'] as $row ) {
				if ( array_key_exists( $row['name'], $changes ) ) {
					$now[ $row['name'] ] = $row['value'];
				}
			}
		}
		return YSCacheSettingsTools::update( [ 'changes' => $changes, 'expected' => $expected ?? $now ] );
	};
	$t_now = static fn(): array => $t_repo::get( true );
	try {
		$t_try(
			'[H1] 改 providers 裡的一格（設定裡還有不認得的開關）：存進去了，另一層、別名、三個權杖都還在',
			static function () use ( $t_update, $t_now, $t_cdn, $t_token, $t_dump, $t_all, $t_absent ) {
				$here = array_intersect_key( YSCacheFields::all( YSCacheEnv::site( true ) ), $t_absent );
				$r    = $t_update( [ $t_cdn( YSCacheEnv::site( true ), 2, 'auto_purge' ) => 'inherit' ] );
				if ( is_wp_error( $r ) ) {
					return $t_dump( $r );
				}
				$p = $t_now()['providers'];
				return $t_all(
					[
						'結果'   => true === $r['updated'] && ! isset( $r['warnings'] ),
						'留下的' => [] === $here && [] === array_intersect_key( $t_now(), $t_absent + [ 'old_top' => 1 ] ),
						'改到'   => 'inherit' === $p['cdn'][1]['auto_purge'],
						'兩層'   => 2 === count( $p['cdn'] ) && 'cdn.example.test' === $p['cdn'][1]['hostname'] && 'static' === $p['cdn'][1]['scope'],
						'權杖'   => $t_token['cloudflare'] === $p['cdn'][0]['token'] && $t_token['bunny'] === $p['cdn'][1]['token'] && $t_token['enhance'] === $p['enhance']['token'],
						'別名'   => [ 'alias.example.test' ] === $p['alias_hosts'],
						'編號'   => '11111111-2222-3333-4444-555555555555' === $p['enhance']['domain_id'],
					]
				);
			}
		);
		$t_try(
			'[H2] 最外層與 assets：購物車顧客看快取、/news/ 存 5 分鐘、壓縮 CSS 一起存；其他格子一個都沒變',
			static function () use ( $t_update, $t_now, $t_dump, $t_all ) {
				$before = $t_now();
				$cart   = ! $before['serve_cart_visitors'];
				$css    = empty( $before['assets']['css_minify'] );
				$r      = $t_update( [ 'serve_cart_visitors' => $cart, 'ttl_paths' => '/news/* 300', 'assets.css_minify' => $css ] );
				if ( is_wp_error( $r ) ) {
					return $t_dump( $r );
				}
				$after = $t_now();
				$rest  = static function ( array $s ): array {
					unset( $s['serve_cart_visitors'], $s['ttl_paths'], $s['assets']['css_minify'] );
					return [ YSCacheFields::all( [ 'settings' => $s ] + YSCacheEnv::site( true ) ), $s['providers'] ];
				};
				return $t_all(
					[
						'存了'   => $cart === $after['serve_cart_visitors'] && '/news/* 300' === $after['ttl_paths'] && $css === $after['assets']['css_minify'],
						'沒警告' => ! isset( $r['warnings'] ),
						'其他'   => $rest( $before ) == $rest( $after ), // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 順序不拘。
						'訊息'   => '' !== $r['message'],
					]
				);
			}
		);
		$t_try(
			'[H3] 預載分類：關一類，其他不變；讀取之後被改過就不寫',
			static function () use ( $t_update, $t_now, $t_code, $t_dump, $t_all ) {
				$a = $t_update( [ 'preload_types.pages' => false ] );
				$s = $t_now()['preload_skip'];
				$b = $t_update( [ 'preload_types.pages' => true ], [ 'preload_types.pages' => true ] );
				return $t_all(
					[
						'關掉'   => is_array( $a ) && in_array( 'pages', $s, true ) && ! in_array( 'home', $s, true ),
						'改過'   => 'ys_mcp_yscache_changed' === $t_code( $b ) && in_array( 'pages', $t_now()['preload_skip'], true ),
					]
				);
			}
		);
		$t_try(
			'[H4] YS CACHE 會改寫的行（永遠清除寫了完整網址，它只存路徑）：開單前就擋，沒有存任何東西；算不出來的版本，存完重讀會說',
			static function () use ( $t_update, $t_now, $t_whole, $t_code, $t_says, $t_dump, $t_all ) {
				$before = $t_now();
				$r      = $t_update( [ 'always_purge' => "/news/\n" . home_url( '/blog/' ) ] );
				if ( ! $t_whole ) {
					return is_array( $r ) && "/news/\n/blog/" === $t_now()['always_purge'] && $t_says( implode( '', $r['warnings'] ?? [] ), [ home_url( '/blog/' ) ] ) ? true : $t_dump( $r );
				}
				return $t_all( [ '擋下' => 'ys_mcp_yscache_not_kept' === $t_code( $r ) && $t_says( $t_dump( $r ), [ '第 2 行', '會存成 /blog/' ] ), '沒有存' => $before === $t_now() ] );
			}
		);
		$t_try(
			'[H5] 核准前的檢查與核准單在唯讀防護下做得出來，而且沒有寫任何東西',
			static function () use ( $t_now, $t_dump, $t_all ) {
				$input  = [ 'changes' => [ 'auto_purge' => false ], 'expected' => [ 'auto_purge' => true ] ];
				$before = $t_now();
				$check  = YSReadOnlyGuard::run( static fn() => YSCacheSettingsTools::validate_update( $input ) );
				$card   = YSReadOnlyGuard::run( static fn() => YSCacheSettingsTools::preview_update( $input ) );
				$get    = static fn( $run ) => is_array( $run ) && array_key_exists( 'result', $run ) ? $run['result'] : $run;
				return $t_all(
					[
						'檢查'   => true === $get( $check ),
						'核准單' => is_array( $get( $card ) ) && '開 → 關' === ( $get( $card )['rows'][0]['value'] ?? '' ) && 0 === (int) ( $card['blocked'] ?? 0 ),
						'沒有寫' => $before === $t_now(),
					]
				);
			}
		);
		$t_try(
			'[H6] 像 AI 一樣走一次：讀 → 送出（開核准單、還沒改）→ 網站管理員核准 → 帶單號重送，存進去了',
			static function () use ( $t_now, $t_json, $t_all ) {
				global $wpdb;
				$admin = get_current_user_id();
				$made  = YSAgentRepository::create( [ 'name' => 'ysmcp03-160k-' . strtolower( wp_generate_password( 5, false, false ) ), 'user_id' => $admin ], $admin );
				if ( is_wp_error( $made ) ) {
					return '建代理失敗：' . $made->get_error_message();
				}
				$agent = (int) $made[0];
				YSGrantRepository::replace( $agent, [ 'ys-mcp/yscache-settings-get' => 'auto', 'ys-mcp/yscache-settings-update' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
				$call = static function ( string $tool, array $in ) use ( $agent ): array {
					YSRequestContext::set( YSAgentRepository::find( $agent ), '127.0.0.1' );
					$res = YSToolCaller::call( 1606, [ 'name' => YSAbilityPolicy::tool_name( 'ys-mcp/' . $tool ), 'arguments' => $in ] );
					return (array) ( $res['result']['structuredContent'] ?? $res );
				};
				try {
					$old  = $t_now()['prefetch'];
					$read = array_column( $call( 'yscache-settings-get', [ 'tab' => 'html' ] )['tabs'][0]['fields'] ?? [], 'value', 'name' );
					$in   = [ 'changes' => [ 'prefetch' => ! $old ], 'expected' => [ 'prefetch' => $read['prefetch'] ?? null ] ];
					$ask  = $call( 'yscache-settings-update', $in );
					$wait = $t_now()['prefetch'];
					$id   = (int) ( $ask['approval_id'] ?? 0 );
					YSApprovalRepository::approve( $id, $admin, 24 );
					$did  = $call( 'yscache-settings-update', $in + [ '_ys_approval_id' => $id ] );
				} finally {
					foreach ( [ 'ys_mcp_approvals' => 'agent_id', 'ys_mcp_grants' => 'agent_id', 'ys_mcp_agents' => 'id' ] as $table => $key ) {
						$wpdb->delete( $wpdb->prefix . $table, [ $key => $agent ] ); // phpcs:ignore WordPress.DB
					}
					YSRequestContext::clear();
				}
				$bad = $t_all(
					[
						'讀到現值'   => $old === ( $read['prefetch'] ?? null ),
						'授權設自動也開單' => $id > 0 && $old === $wait,
						'存進去'     => true === ( $did['updated'] ?? null ) && ! $old === $t_now()['prefetch'],
					]
				);
				return true === $bad ? true : $bad . ' ' . $t_json( [ $ask, $did ] );
			}
		);
		$t_try(
			'[H8] 送出前那一次查不到設定：不送，CDN 層與權杖都還在；存完重讀查不到：說結果要確認',
			static function () use ( $t_update, $t_now, $t_repo, $t_code, $t_dump, $t_token, $t_all ) {
				$start = $t_now();
				$start['providers']['alias_hosts'] = []; // 現值剛好等於預設值時，舊寫法會把預設值整組送回去。
				$t_repo::save( $start );
				$fail = static function ( int $nth, array $changes, array $expected ) use ( $t_update ) { // 第幾次讀設定時失敗。
					$n     = 0;
					$break = static function ( $q ) use ( &$n, $nth ) {
						return 1 === preg_match( "/ys_cache_settings WHERE setting_name = 'settings'/", (string) $q ) && $nth === ++$n ? 'SELECT broken FROM ysmcp_no_such_table' : $q;
					};
					$hide = $GLOBALS['wpdb']->suppress_errors( true );
					add_filter( 'query', $break );
					$r = YSCacheSettingsTools::update( [ 'changes' => $changes, 'expected' => $expected ] );
					remove_filter( 'query', $break );
					$GLOBALS['wpdb']->suppress_errors( $hide );
					return $r;
				};
				$a    = $fail( 2, [ 'providers.alias_hosts' => 'b.example.test' ], [ 'providers.alias_hosts' => '' ] );
				$mid  = $t_now();
				$b    = $fail( 3, [ 'serve_cart_visitors' => ! $start['serve_cart_visitors'] ], [ 'serve_cart_visitors' => $start['serve_cart_visitors'] ] );
				$last = $t_now();
				$bad  = $t_all(
					[
						'不送'     => 'ys_mcp_yscache_unreadable' === $t_code( $a ) && $start === $mid,
						'權杖還在' => $t_token['bunny'] === ( $mid['providers']['cdn'][1]['token'] ?? '' ) && $t_token['enhance'] === ( $mid['providers']['enhance']['token'] ?? '' ),
						'要確認'   => 'ys_mcp_yscache_uncertain' === $t_code( $b ) && ! $start['serve_cart_visitors'] === $last['serve_cart_visitors'],
					]
				);
				return true === $bad ? true : $bad . ' ' . $t_dump( $a ) . '／' . $t_dump( $b );
			}
		);
		$t_check( '[H7] 測試用的 CDN 沒有改寫網頁上的網址', [ false, false ] === array_column( $t_now()['providers']['cdn'], 'rewrite_urls' ) );
	} finally {
		$t_round  = static fn(): string => (string) YSCacheEnv::call( 'Database\\YSCacheSettingsRepo::generation', [], '' ); // 全站清一次就換一個；沒有這個方法的版本是空字串。
		$t_before = $t_round();
		$t_restore();
	}
	$t_check( '[H9] 設定都還原了，測試期間存的頁面也清掉了', $t_original === $t_repo::get( true ) && ( '' === $t_before || $t_before !== $t_round() ) );
}

/* ───────────── V 工具包與文件 ───────────── */

echo "── V 工具包與文件\n";

$t_file = static fn( string $path ): string => (string) file_get_contents( dirname( __DIR__ ) . '/' . $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$t_try(
	'[V1] 工具包：代稱 yscache、只有兩支工具、改設定是破壞性而且一律核准、看得到前後的值；裝了 YS CACHE 才註冊',
	static function () use ( $t_all ) {
		$pack = new YSCachePack();
		$defs = $pack->abilities();
		$w    = $defs['settings-update'] ?? [];
		return $t_all(
			[
				'代稱'     => 'yscache' === $pack->slug() && in_array( YSCachePack::class, YSPackRegistry::DEFAULT_PACKS, true ),
				'兩支'     => [ 'settings-get', 'settings-update' ] === array_keys( $defs ),
				'讀'       => YSAbilityPolicy::RISK_READ === $defs['settings-get']['risk'] && 'manage_options' === $defs['settings-get']['capability'],
				'改'       => YSAbilityPolicy::RISK_DESTRUCTIVE === ( $w['risk'] ?? '' ) && true === ( $w['always_approval'] ?? null ) && true === ( $w['reversible'] ?? null ) && 'manage_options' === $w['capability'],
				'只有管理員核准' => ! YSCacheEnv::available() || YSApprovalRules::admin_only_ability( $pack->ability_name( 'settings-update' ) ),
				'都能叫'   => [] === array_filter( [ $w['execute'], $w['permission'], $w['validate'], $w['preview'], $defs['settings-get']['execute'], $defs['settings-get']['permission'] ], static fn( $fn ): bool => ! is_callable( $fn ) ),
				'有裝才有' => YSCacheEnv::available() === $pack->dependency(),
			]
		);
	}
);
if ( $t_alone ) {
	$t_skipped( '[V2] 沒有管理員權限不能讀也不能改', '沒有載入 WordPress' );
} else {
	$t_try(
		'[V2] 沒有管理員權限不能讀也不能改',
		static function () use ( $t_code, $t_all ) {
			$who = get_current_user_id();
			wp_set_current_user( 0 );
			$r = YSCacheSettingsTools::can( [] );
			wp_set_current_user( $who );
			return $t_all( [ '沒登入' => 'ys_mcp_forbidden' === $t_code( $r ), '管理員' => ! current_user_can( 'manage_options' ) || true === YSCacheSettingsTools::can( [] ) ] );
		}
	);
}
$t_try(
	'[V3] README、指引寫了這兩支工具；指引說清楚哪些不能改',
	static function () use ( $t_file, $t_says, $t_all ) {
		return $t_all(
			[
				'README' => $t_says( $t_file( 'README.md' ), [ '| yscache |', 'yscache-settings-update' ] ),
				'指引'   => $t_says( $t_file( 'guides/yscache.md' ), [ 'yscache-settings-get', 'yscache-settings-update', 'expected', '金鑰', '後台', 'ys_mcp_yscache_unreadable', '勾過「我已確認…」', '以 `/` 或 `*` 開頭', '「<」' ] ),
				'清單'   => [ 'yscache' ] === ( new YSCachePack() )->guides(),
			]
		);
	}
);
$t_try(
	'[V4] 不直接寫 YS CACHE 的資料表、不用 transient 與 wp_options、不提供刪金鑰、不寫死版本號',
	static function () {
		$bad = [];
		foreach ( (array) glob( dirname( __DIR__ ) . '/src/Tools/YSCache/*.php' ) as $path ) {
			$code = php_strip_whitespace( (string) $path );
			if ( 1 === preg_match( '/\$wpdb|set_transient|update_option|add_option|SettingsRepo::save|YSCache::save|clear_token\'\s*=>\s*true|0\.\d+\.\d+-beta/', $code, $hit ) ) {
				$bad[] = basename( (string) $path ) . '：' . $hit[0];
			}
		}
		return [] === $bad && count( (array) glob( dirname( __DIR__ ) . '/src/Tools/YSCache/*.php' ) ) > 5 ? true : implode( '、', $bad );
	}
);

echo "\n結果：PASS {$t_pass}　FAIL {$t_fail}　SKIP {$t_skip}\n";
if ( $t_fail > 0 ) {
	exit( 1 );
}
