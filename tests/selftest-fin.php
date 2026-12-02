<?php
/**
 * YS MCP 0.2.0-beta.1 發布前最後修正（fin）自我測試（在 WordPress 內執行）
 *
 * 用法（DEV）：wp eval-file wp-content/plugins/ys-mcp/tests/selftest-fin.php
 * 涵蓋（編號對應修正項目）：
 * 1. 電子發票設定改白名單：invoice_settings、giveme 只開放明列欄位；測試、沙盒、環境、模式、通知、返回、回呼、webhook、
 *    網址、端點、網域類欄位一律拒絕；憑證與金鑰維持不能寫；沒開放的發票區塊（smilepay、Amego）改不了。
 * 2. REST：ys- 開頭、不屬於偵測到的自建模組的 namespace（WooCommerce 那邊的 YS 外掛：ys-paynow-shipping、ys-shopline、
 *    ys-helcim…）只准 GET；自建模組的 namespace（名稱對得上，或路由回呼都在模組資料夾裡）照授權走。
 * 3. 模組偵測：常數前綴也要對得上代稱或 Text Domain 才採用。
 *
 * 只在這次請求裡加測試用的模組（filter ys_mcp_modules）與 REST 路由；結束前刪掉這次產生的模組偵測快取（0.3.0-beta.1 起在快取表 YSCacheStore）。
 * 名稱一律 ysmcpfin 開頭。任何一項失敗：印出 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Tools\Core\YSRestRoutes;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleSource;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsTools;

$ys_fin_fail  = 0;
$ys_fin_pass  = 0;
$ys_fin_check = static function ( string $label, bool $ok ) use ( &$ys_fin_fail, &$ys_fin_pass ): void {
	if ( $ok ) {
		++$ys_fin_pass;
		echo "PASS  {$label}\n";
	} else {
		++$ys_fin_fail;
		echo "FAIL  {$label}\n";
	}
};
$ys_fin_try = static function ( string $label, callable $fn ) use ( $ys_fin_check ): void {
	try {
		$ys_fin_check( $label, true === $fn() );
	} catch ( \Throwable $e ) {
		$ys_fin_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 160 ) . '）', false );
	}
};
$ys_fin_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '';
$ys_fin_say  = static function ( string $text ): void {
	echo '      ' . $text . "\n";
};

$ys_fin_admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
wp_set_current_user( (int) ( $ys_fin_admins[0] ?? 0 ) );

// ═══════════════ 1. 電子發票設定白名單 ═══════════════

$ys_fin_try( '[1] invoice_settings 只開放 auto_issue_trigger、auto_issue_delay_days、max_retries', static function () use ( $ys_fin_say ): bool {
	foreach ( [ 'auto_issue_trigger', 'auto_issue_delay_days', 'max_retries' ] as $name ) {
		$e = YSCartSettingsTools::field_write_error( 'invoice_settings', $name );
		if ( null !== $e ) {
			$ys_fin_say( "invoice_settings {$name} 被擋：{$e}" );
			return false;
		}
	}
	return true;
} );
$ys_fin_try( '[1] invoice_settings：mode（手動／自動開立）、切換發票服務、取消自動作廢、沒列的欄位一律不可寫', static function () use ( $ys_fin_say ): bool {
	foreach ( [ 'mode', 'active_provider', 'active_provider_set', 'auto_void_on_cancel', 'ysmcpfin_new_field', 'invoice_test_mode', 'sandbox' ] as $name ) {
		if ( null === YSCartSettingsTools::field_write_error( 'invoice_settings', $name ) ) {
			$ys_fin_say( "沒擋：invoice_settings {$name}" );
			return false;
		}
	}
	return true;
} );
$ys_fin_try( '[1] giveme 只開放四個載具與捐贈開關', static function () use ( $ys_fin_say ): bool {
	foreach ( [ 'enable_member_carrier', 'enable_mobile_carrier', 'enable_cdc_carrier', 'enable_donate' ] as $name ) {
		$e = YSCartSettingsTools::field_write_error( 'giveme', $name );
		if ( null !== $e ) {
			$ys_fin_say( "giveme {$name} 被擋：{$e}" );
			return false;
		}
	}
	return true;
} );
$ys_fin_try( '[1] giveme：provider 總開關、課稅別、API 紀錄、統編、帳號、密碼、沒列的欄位一律不可寫', static function () use ( $ys_fin_say ): bool {
	foreach ( [ 'ys_ec_giveme_enabled', 'default_tax_type', 'oversea_tax_type', 'debug_log', 'uncode', 'idno', 'password', 'ysmcpfin_new_field' ] as $name ) {
		if ( null === YSCartSettingsTools::field_write_error( 'giveme', $name ) ) {
			$ys_fin_say( "沒擋：giveme {$name}" );
			return false;
		}
	}
	return true;
} );
$ys_fin_try( '[1] 所有發票區塊：測試、沙盒、環境、模式、通知、返回、回呼、webhook、網址、端點、網域類欄位一律拒絕（就算像白名單裡的名字）', static function () use ( $ys_fin_say ): bool {
	$sections = ( new \ReflectionClassConstant( YSCartSettingsTools::class, 'SECTIONS' ) )->getValue();
	$found    = 0;
	foreach ( $sections as $key => $def ) {
		if ( 'invoice' !== ( $def['group'] ?? '' ) ) {
			continue;
		}
		++$found;
		foreach ( [ 'enable_donate_test', 'max_retries_sandbox', 'auto_issue_env', 'auto_issue_mode', 'notify_url', 'return_url', 'callback', 'webhook', 'api_url', 'endpoint', 'domain' ] as $name ) {
			if ( null === YSCartSettingsTools::field_write_error( (string) $key, $name ) ) {
				$ys_fin_say( "沒擋：{$key} {$name}" );
				return false;
			}
		}
	}
	$ys_fin_say( "發票區塊 {$found} 個" );
	return $found >= 2;
} );
$ys_fin_try( '[1] 發票區塊沒有白名單就整個不能寫（只能讀）', static function (): bool {
	$m = new \ReflectionMethod( YSCartSettingsTools::class, 'field_write_error' );
	// 用一個假的區塊名驗不了（不在 SECTIONS 回 null＝商店分頁）；改驗規則：發票類別一律守門。
	$guarded = ( new \ReflectionClassConstant( YSCartSettingsTools::class, 'GUARDED_GROUPS' ) )->getValue();
	return $m->isPublic() && in_array( 'invoice', $guarded, true ) && in_array( 'payment', $guarded, true ) && in_array( 'shipping', $guarded, true );
} );
$ys_fin_try( '[1] 憑證與金鑰維持不能寫：統編、帳號、Grvc、密碼、verify_key', static function (): bool {
	return YSCartFormOps::is_credential( 'uncode' ) && YSCartFormOps::is_credential( 'idno' )
		&& YSCartFormOps::is_secret( 'password' ) && YSCartFormOps::is_secret( 'verify_key', 'password' );
} );
$ys_fin_try( '[1] smilepay、Amego 沒有開放的設定區塊：settings-update 直接拒絕（不開核准單）', static function () use ( $ys_fin_code, $ys_fin_say ): bool {
	foreach ( [ 'smilepay', 'amego', 'ys-ec-amego', 'ys-provider-smilepay' ] as $sec ) {
		$r = YSCartSettingsTools::validate_update( [ 'section' => $sec, 'changes' => [ 'enable_donate' => true ], 'expected' => [ 'enable_donate' => false ] ] );
		if ( 'ys_mcp_invalid_input' !== $ys_fin_code( $r ) ) {
			$ys_fin_say( "{$sec}：" . ( true === $r ? 'true' : $ys_fin_code( $r ) ) );
			return false;
		}
	}
	return true;
} );
$ys_fin_try( '[1] 金流物流白名單照舊（sec2 第 7 項沒被改壞）', static function (): bool {
	return null === YSCartSettingsTools::field_write_error( 'payuni', 'payuni_credit_enabled' )
		&& null !== YSCartSettingsTools::field_write_error( 'payuni', 'payuni_test_mode' )
		&& null !== YSCartSettingsTools::field_write_error( 'payuni', 'payuni_invoice_enabled' );
} );

// ═══════════════ 2. REST：ys- 開頭的 namespace ═══════════════

// 回呼要是真的檔案裡的函式（wp eval-file 裡的 closure 檔名是 eval()'d code）：借 YS MCP 一個不會被呼叫的靜態方法當回呼，
// 假模組的資料夾就設成那個類別檔所在的資料夾。
$ys_fin_cb_file = str_replace( '\\', '/', (string) ( new \ReflectionMethod( YSRestRoutes::class, 'namespaces' ) )->getFileName() );
$ys_fin_cb_dir  = dirname( $ys_fin_cb_file );
$ys_fin_modules = static function ( $out ) use ( $ys_fin_cb_file, $ys_fin_cb_dir ) {
	$out = is_array( $out ) ? $out : [];
	// 名稱對得上 namespace 的自建模組（單檔、檔案不存在：原始碼掃描是空的，識別字只有代稱）。
	$out['ys-ysmcpfinmod'] = [
		'slug'        => 'ys-ysmcpfinmod',
		'kind'        => 'plugin',
		'name'        => 'ysmcpfin module',
		'version'     => '0.0.1',
		'author'      => 'YANGSHEEP DESIGN',
		'text_domain' => 'ys-ysmcpfinmod',
		'file'        => WP_PLUGIN_DIR . '/ys-ysmcpfinmod-missing.php',
		'dir'         => '',
		'mtime'       => 0,
		'reasons'     => [ 'prefix' ],
		'excluded'    => '',
		'stop'        => [],
	];
	// 名稱對不上、但路由回呼在模組資料夾裡的自建模組（資料夾＝回呼類別檔所在的資料夾）。
	$out['acme-ysmcpfincb'] = [
		'slug'        => 'acme-ysmcpfincb',
		'kind'        => 'plugin',
		'name'        => 'ysmcpfin callback module',
		'version'     => '0.0.1',
		'author'      => 'YANGSHEEP DESIGN',
		'text_domain' => 'acme-ysmcpfincb',
		'file'        => $ys_fin_cb_file,
		'dir'         => $ys_fin_cb_dir,
		'mtime'       => 0,
		'reasons'     => [ 'author' ],
		'excluded'    => '',
		'stop'        => [],
	];
	return $out;
};
$ys_fin_register = static function (): void {
	// 名稱是自建模組的。
	register_rest_route( 'ys-ysmcpfinmod/v1', '/things', [ 'methods' => 'POST', 'callback' => '__return_true', 'permission_callback' => '__return_true' ] );
	// 回呼在模組資料夾裡（只登記、不會被呼叫）。
	register_rest_route(
		'ys-ysmcpfincb/v1',
		'/ping',
		[
			'methods'             => 'POST',
			'callback'            => [ YSRestRoutes::class, 'namespaces' ],
			'permission_callback' => '__return_true',
		]
	);
	// 不是任何自建模組的（回呼是 WordPress 核心函式）：模擬 WooCommerce 那邊的 YS 外掛。
	register_rest_route( 'ys-ysmcpfin-woo/v1', '/webhook', [ 'methods' => 'POST', 'callback' => '__return_true', 'permission_callback' => '__return_true' ] );
	register_rest_route( 'ys-ysmcpfin-woo/v1', '/status', [ 'methods' => 'GET', 'callback' => '__return_true', 'permission_callback' => '__return_true' ] );
};
if ( did_action( 'rest_api_init' ) ) {
	$ys_fin_register();
} else {
	add_action( 'rest_api_init', $ys_fin_register );
}
rest_get_server();

add_filter( 'ys_mcp_modules', $ys_fin_modules );
YSModuleRegistry::reset();
YSRestRoutes::reset();

$ys_fin_try( '[2] WooCommerce 那邊的 YS 外掛（ys-paynow-shipping、ys-shopline、ys-helcim、ys-paynow、ys-payuni-agent）寫入一律封鎖，大小寫不分', static function () use ( $ys_fin_say ): bool {
	foreach ( [ '/ys-paynow-shipping/v1/orders/1', '/ys-shopline/v1/webhook', '/ys-helcim/v1/webhook', '/ys-paynow/v1/webhook', '/ys-payuni-agent/v1/notify', '/YS-PayNow-Shipping/v1/x', '/ys_ysmcpfin/v1/x' ] as $path ) {
		foreach ( [ 'POST', 'PUT', 'PATCH', 'DELETE' ] as $method ) {
			if ( '' === YSRestRoutes::blocked( $path, $method ) ) {
				$ys_fin_say( "沒封鎖：{$method} {$path}" );
				return false;
			}
		}
	}
	return true;
} );
$ys_fin_try( '[2] 同一批 namespace 的 GET 不封鎖', static function () use ( $ys_fin_say ): bool {
	foreach ( [ '/ys-paynow-shipping/v1/orders/1', '/ys-helcim/v1/x', '/ys-ysmcpfin-woo/v1/status' ] as $path ) {
		$why = YSRestRoutes::blocked( $path, 'GET' );
		if ( '' !== $why ) {
			$ys_fin_say( "GET {$path} 被封鎖：{$why}" );
			return false;
		}
	}
	return true;
} );
$ys_fin_try( '[2] 不是 ys- 開頭的 namespace 不受影響（/acme/v1、/ysx/v1、/wp/v2/posts）', static function (): bool {
	return '' === YSRestRoutes::blocked( '/acme/v1/things', 'POST' ) && '' === YSRestRoutes::blocked( '/ysx/v1/things', 'POST' ) && '' === YSRestRoutes::blocked( '/wp/v2/posts/12', 'POST' );
} );
$ys_fin_try( '[2] 自建模組（名稱對得上 namespace）：寫入不封鎖，照授權走', static function () use ( $ys_fin_say ): bool {
	$why = YSRestRoutes::blocked( '/ys-ysmcpfinmod/v1/things', 'POST' );
	$ys_fin_say( 'POST /ys-ysmcpfinmod/v1/things：' . ( '' === $why ? '不封鎖' : $why ) );
	return '' === $why && '' === YSRestRoutes::blocked( '/ys-ysmcpfinmod/v1/things', 'DELETE' );
} );
$ys_fin_try( '[2] 自建模組（名稱對不上、但路由回呼都在模組資料夾裡）：寫入不封鎖', static function () use ( $ys_fin_say ): bool {
	$why = YSRestRoutes::blocked( '/ys-ysmcpfincb/v1/ping', 'POST' );
	$ys_fin_say( 'POST /ys-ysmcpfincb/v1/ping：' . ( '' === $why ? '不封鎖' : $why ) );
	return '' === $why;
} );
$ys_fin_try( '[2] 授權：POST 非模組的 ys- 路由與 namespace 根不能授權（ys_mcp_route_blocked）；GET 可以', static function () use ( $ys_fin_code, $ys_fin_say ): bool {
	$route = YSRestRoutes::grantable( 'POST', '/ys-ysmcpfin-woo/v1/webhook' );
	$root  = YSRestRoutes::grantable( 'POST', '/ys-ysmcpfin-woo/v1' );
	$get   = YSRestRoutes::grantable( 'GET', '/ys-ysmcpfin-woo/v1/status' );
	$ys_fin_say( 'POST 路由＝' . ( true === $route ? 'true' : $ys_fin_code( $route ) ) . '；POST 根＝' . ( true === $root ? 'true' : $ys_fin_code( $root ) ) . '；GET＝' . ( true === $get ? 'true' : $ys_fin_code( $get ) ) );
	return 'ys_mcp_route_blocked' === $ys_fin_code( $route ) && 'ys_mcp_route_blocked' === $ys_fin_code( $root ) && true === $get;
} );
$ys_fin_try( '[2] 授權：POST 自建模組的路由可以授權', static function () use ( $ys_fin_code, $ys_fin_say ): bool {
	$a = YSRestRoutes::grantable( 'POST', '/ys-ysmcpfinmod/v1/things' );
	$b = YSRestRoutes::grantable( 'POST', '/ys-ysmcpfincb/v1/ping' );
	$ys_fin_say( 'mod＝' . ( true === $a ? 'true' : $ys_fin_code( $a ) . ' ' . $a->get_error_message() ) . '；cb＝' . ( true === $b ? 'true' : $ys_fin_code( $b ) . ' ' . $b->get_error_message() ) );
	return true === $a && true === $b;
} );
$ys_fin_try( '[2] 自家產品 namespace 照舊只准 GET（就算有模組名稱撞上也一樣）；/ys-mcp 連 GET 都封鎖', static function (): bool {
	return '' !== YSRestRoutes::blocked( '/ys-ecommerce/v1/admin/orders/1', 'POST' )
		&& '' !== YSRestRoutes::blocked( '/ys-admin-menu/v1/menu', 'POST' )
		&& '' === YSRestRoutes::blocked( '/ys-ecommerce/v1/products', 'GET' )
		&& '' !== YSRestRoutes::blocked( '/ys-mcp/v1/mcp', 'GET' );
} );
$ys_fin_try( '[2] 模組側寫的 REST 存取狀態跟通道一致：自建模組的 POST 路由是 not_granted（可授權），不是 blocked', static function () use ( $ys_fin_say ): bool {
	$p = YSModuleRegistry::profile( 'ys-ysmcpfinmod' );
	$c = YSModuleRegistry::profile( 'acme-ysmcpfincb' );
	$a = '';
	$b = '';
	foreach ( (array) ( $p['rest_routes'] ?? [] ) as $r ) {
		if ( '/ys-ysmcpfinmod/v1/things' === $r['route'] ) {
			$a = (string) ( $r['access']['POST'] ?? '' );
		}
	}
	foreach ( (array) ( $c['rest_routes'] ?? [] ) as $r ) {
		if ( '/ys-ysmcpfincb/v1/ping' === $r['route'] ) {
			$b = (string) ( $r['access']['POST'] ?? '' );
		}
	}
	$ys_fin_say( "mod POST＝{$a}；cb POST＝{$b}" );
	return 'not_granted' === $a && 'not_granted' === $b;
} );

// 清掉這次假模組產生的偵測快取，再拿掉 filter。
YSModuleRegistry::refresh();
remove_filter( 'ys_mcp_modules', $ys_fin_modules );
YSModuleRegistry::reset();
YSRestRoutes::reset();

$ys_fin_try( '[2] 拿掉測試模組後，原本的自建模組 namespace 也回到只准 GET（沒有殘留快取）', static function () use ( $ys_fin_say ): bool {
	$why = YSRestRoutes::blocked( '/ys-ysmcpfinmod/v1/things', 'POST' );
	$ys_fin_say( $why );
	return '' !== $why;
} );

// ═══════════════ 3. 常數前綴 ═══════════════

$ys_fin_try( '[3] 常數前綴要對得上代稱或 Text Domain：內含函式庫的 STRIPE_VERSION、OTHERLIB_DIR 不收；ACME_VERSION、ACMEFORMS_PATH 收', static function () use ( $ys_fin_say ): bool {
	$src    = "<?php\ndefine( 'STRIPE_VERSION', '1' );\ndefine( 'OTHERLIB_DIR', __DIR__ );\ndefine( 'ACME_VERSION', '1' );\ndefine( 'ACMEFORMS_PATH', __DIR__ );\n";
	$tokens = YSModuleSource::tokens( [ 'slug' => 'acme-forms', 'text_domain' => 'acme-forms', 'name' => 'Acme Forms' ], $src );
	$ys_fin_say( implode( ',', $tokens ) );
	return ! in_array( 'stripe', $tokens, true ) && ! in_array( 'otherlib', $tokens, true ) && in_array( 'acme', $tokens, true ) && in_array( 'acmeforms', $tokens, true );
} );
$ys_fin_try( '[3] ys- 開頭的代稱：NOVA_VERSION、YS_NOVA_VERSION 都對得上 ys-nova；WC_VERSION 這種別家常數不收', static function () use ( $ys_fin_say ): bool {
	$src    = "<?php\ndefine( 'NOVA_VERSION', '1' );\ndefine( 'YS_NOVA_VERSION', '1' );\ndefine( 'WCPAY_VERSION', '1' );\ndefine( 'PAYNOW_PLUGIN_FILE', __FILE__ );\n";
	$tokens = YSModuleSource::tokens( [ 'slug' => 'ys-nova', 'text_domain' => '', 'name' => 'Nova' ], $src );
	$ys_fin_say( implode( ',', $tokens ) );
	return in_array( 'nova', $tokens, true ) && in_array( 'ys_nova', $tokens, true ) && ! in_array( 'wcpay', $tokens, true ) && ! in_array( 'paynow', $tokens, true );
} );
$ys_fin_try( '[3] 產品型外掛的封鎖識別字不套這條過濾：常數前綴全收（YS_MT_VERSION → ys_mt，封鎖面不能因此變窄）', static function () use ( $ys_fin_say ): bool {
	$src  = "<?php\ndefine( 'YS_MT_VERSION', '1' );\ndefine( 'STRIPE_VERSION', '1' );\ndefine( 'ACME_PATH', __DIR__ );\n";
	$all  = YSModuleSource::constant_prefixes( $src );
	$ys_fin_say( implode( ',', $all ) );
	$mod  = [ 'slug' => 'ys-cart-multi-temperature', 'text_domain' => 'ys-cart-multi-temperature', 'name' => 'YS CART 多溫層' ];
	$mine = YSModuleSource::tokens( $mod, $src );
	$deny = YSModuleSource::tokens( $mod + [ 'all_constant_prefixes' => true ], $src );
	$ys_fin_say( '認領：' . implode( ',', $mine ) . '／封鎖：' . implode( ',', $deny ) );
	return in_array( 'ys_mt', $all, true ) && in_array( 'stripe', $all, true ) && in_array( 'acme', $all, true )
		&& ! in_array( 'ys_mt', $mine, true ) && ! in_array( 'stripe', $mine, true )
		&& in_array( 'ys_mt', $deny, true ) && in_array( 'stripe', $deny, true )
		&& '' !== YSModuleOptionGuard::classify( 'ys_mt_layer', false, $deny );
} );
$ys_fin_try( '[3] 偵測快取格式版本已更新（舊快取裡沒過濾的常數識別字不會沿用）', static function (): bool {
	return (int) ( new \ReflectionClassConstant( YSModuleRegistry::class, 'SCAN_VERSION' ) )->getValue() >= 2;
} );

// ═══════════════ 清理 ═══════════════

global $wpdb;
// 0.3.0-beta.1 起偵測快取在快取表（YSCacheStore）；舊版 transient 一併查（不該有）。
$wpdb->suppress_errors( true );
$ys_fin_left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \YangSheep\MCP\Database\YSCacheStore::table() . ' WHERE cache_key LIKE %s AND cache_value LIKE %s', $wpdb->esc_like( YSModuleRegistry::CACHE_PREFIX ) . '%', '%ysmcpfin%' ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	+ (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_ys\\_mcp\\_mod\\_%' AND option_value LIKE '%ysmcpfin%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->suppress_errors( false );
$ys_fin_check( "[清理] 沒有留下含測試模組的偵測快取（{$ys_fin_left} 筆）", 0 === $ys_fin_left );

echo "\n合計：PASS {$ys_fin_pass}，FAIL {$ys_fin_fail}\n";
if ( $ys_fin_fail > 0 ) {
	exit( 1 );
}
