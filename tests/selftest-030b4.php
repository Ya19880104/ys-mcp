<?php
/**
 * YS MCP 0.3.0-beta.4 自我測試：模組用 ys_mcp_register 宣告樣式類別（style_classes）
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b4.php --user=<管理員>
 *   GreenShift 沒載入的情況另跑一次：加 --skip-plugins=greenshift-animation-and-page-builder-blocks（不改資料庫）。
 * 涵蓋：
 * 1 收件核對：自己的前綴（身分前綴與宣告的前綴）收下；別人的前綴、保留開頭（gs-、gspb、wp-、has-、is-、align、ct-）、格式不對、
 *   沒有 description、不是陣列、超過 300 個拒收；group 純文字（中文可以）、parent、modifiers（每個最多 20、重複只收一次、
 *   別人的或保留的逐一拒收）、example（去私用區字元）；不認得的欄位拒收；文字超過上限截斷並記 truncated 提醒；
 *   先註冊的模組採用過的名稱拒收（反射直接驗）；別人宣告了不是它自己的名稱，拒收後也佔不到這個名稱。
 * 2 .css 檢查：模組資料夾 .css 檔裡找不到的名稱記 css_missing 提醒（NOTICE_CODES、不拒收）；略過 tests、vendor、隱藏資料夾；
 *   要整個 token 相同；結果存在 YSCacheStore（不新增 wp_options 列），同簽章不重掃，主檔修改時間變了才重掃。
 * 3 classes-list：source=module 的列（module、readonly、description、group、parent、modifiers、example，不附 CSS）；
 *   source、module、prefix、search、tag 篩選與分頁；全域類別標 source=global。
 * 4 markup-validate 與寫入工具共用的驗證：模組類別與修飾類別不報 unknown_class；local 類別不能同名（local_name_is_module）；
 *   global_css 同名回 class_is_module。
 * 5 class-upsert：跟模組類別或修飾類別同名拒收（ys_mcp_gs_class_is_module），模組被排除在模組清單外也一樣。
 * 6 site-info：模組類別數與來源模組。page-read 的類別標 kind=module。module-profile 的 registration 附 style_classes。
 * 7 後台「模組註冊」分頁：明細列出樣式類別（名稱、群組、說明，跳脫）、鍵說明表有 style_classes。
 * 8 模組被 ys_mcp_modules 排除時：classes-list 不列、驗證不當已知；class-upsert 照樣擋。
 * 9 GreenShift 沒載入時：greenshift 工具包不註冊，模組註冊、後台頁、module-profile 與 YSGsEnvironment::module_classes() 照常。
 * 自建的東西一律帶 ysmcp03 前綴：wp-content/plugins/ysmcp03-b4-mod、ysmcp03-b4-two（沒有外掛標頭的暫時資料夾）、
 * 快取表裡提到 ysmcp03-b4 的列；註冊只存在這個程序。結束時讀回名稱確認後刪除。沒有寫文章、option 或使用者。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsReadTools;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleTools;

$b4_fail  = 0;
$b4_pass  = 0;
$b4_skip  = 0;
$b4_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b4_fail, &$b4_pass ): void {
	if ( $ok ) {
		++$b4_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b4_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b4_try = static function ( string $label, callable $fn ) use ( $b4_check ): void {
	try {
		$r = $fn();
		$b4_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b4_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b4_skipped = static function ( string $label, string $why ) use ( &$b4_skip ): void {
	++$b4_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b4_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$b4_call = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( ! class_exists( YSModuleRegistrations::class ) ) {
	echo "FAIL  這個環境沒有模組註冊點\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$b4_a_slug = 'ysmcp03-b4-mod';
$b4_b_slug = 'ysmcp03-b4-two';
$b4_a_dir  = WP_PLUGIN_DIR . '/' . $b4_a_slug;
$b4_b_dir  = WP_PLUGIN_DIR . '/' . $b4_b_slug;
$b4_a_file = $b4_a_dir . '/' . $b4_a_slug . '.php';
$b4_b_file = $b4_b_dir . '/' . $b4_b_slug . '.php';
$b4_a_css  = $b4_a_dir . '/assets/css/front.css';
$b4_gs     = class_exists( YSGsEnvironment::class ) && YSGsEnvironment::available();
foreach ( [ $b4_a_dir, $b4_b_dir ] as $b4_d ) {
	if ( file_exists( $b4_d ) || is_link( $b4_d ) ) {
		echo "FAIL  暫時模組資料夾已存在（上次沒清乾淨？）：{$b4_d}，停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b4_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b4_opt_names = (array) $wpdb->get_col( $b4_opt_sql ); // phpcs:ignore WordPress.DB

// ─── 暫時模組的原始碼（沒有外掛標頭；只 include 進這個程序）───
$b4_a_source = <<<'PHP'
<?php
/**
 * ysmcp03 自我測試的暫時模組 A（tests/selftest-030b4.php 建立、結束時刪除；沒有外掛標頭）。
 */
defined( 'ABSPATH' ) || exit;

// 宣告的前綴 ysmcp03b4 取自這個常數（自己原始碼定義的識別字）。
if ( ! defined( 'YSMCP03B4_STYLE_VERSION' ) ) {
	define( 'YSMCP03B4_STYLE_VERSION', '0.0.1' );
}

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_b4_a'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_b4_a_result'] = $registrar->module( 'ysmcp03-b4-mod', $cfg );
		}
	}
);
PHP;
$b4_b_source = <<<'PHP'
<?php
/**
 * ysmcp03 自我測試的暫時模組 B（tests/selftest-030b4.php 建立、結束時刪除；沒有外掛標頭）。比 A 先註冊。
 */
defined( 'ABSPATH' ) || exit;

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_b4_b'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_b4_b_result'] = $registrar->module( 'ysmcp03-b4-two', $cfg );
		}
	}
);
PHP;

$b4_many = [];
for ( $b4_i = 1; $b4_i <= 21; $b4_i++ ) {
	$b4_many[] = 'ysmcp03-b4-mod-many--' . $b4_i;
}
$b4_long_example = '<div class="ysmcp03-b4-mod-longdesc">' . "\u{E001}" . str_repeat( '範', 2100 ) . '</div>';
$b4_a_args       = [
	'contract'      => 1,
	'name'          => 'ysmcp03 b4 樣式模組',
	'prefixes'      => [ 'ysmcp03b4' ],
	'style_classes' => [
		'ysmcp03-b4-mod-cards'      => [
			'description' => '卡片列外框（三欄、手機一欄）',
			'group'       => 'card',
			'modifiers'   => [ 'ysmcp03-b4-mod-cards--three', 'ysmcp03-b4-mod-cards--three', 'ysmcp03-b4-two-x', 'gs-ysmcp03', 42, 'ysmcp03-b4-mod-cards', 'ysmcp03-b4-mod-cards--two' ],
			'example'     => '<!-- wp:greenshift-blocks/element {"className":"ysmcp03-b4-mod-cards ysmcp03-b4-mod-cards--three"} --><div class="ysmcp03-b4-mod-cards ysmcp03-b4-mod-cards--three"></div><!-- /wp:greenshift-blocks/element -->',
		],
		'ysmcp03-b4-mod-card'       => [
			'description' => '一張卡片',
			'group'       => "卡\u{E002}片",
			'parent'      => 'ysmcp03-b4-mod-cards',
		],
		'ysmcp03b4-title'           => [
			'description' => '區段標題 <h2> 用（宣告的前綴）',
			'group'       => '標題',
		],
		'ysmcp03b4-missing'         => [ 'description' => '.css 檔裡沒有的類別' ],
		'ysmcp03-b4-mod-squat'      => [ 'description' => 'B 先宣告過（B 不是主人，拒收），A 照收' ],
		'ysmcp03-b4-mod-longdesc'   => [
			'description' => str_repeat( '說', 600 ),
			'group'       => str_repeat( '組', 45 ),
			'example'     => $b4_long_example,
		],
		'ysmcp03-b4-mod-fields'     => [
			'description' => '欄位錯的類別',
			'css'         => 'color:red',
			'parent'      => 'ysmcp03-b4-two-box',
			'group'       => [ 'x' ],
			'example'     => 5,
		],
		'ysmcp03-b4-mod-selfparent' => [
			'description' => 'parent 是自己、modifiers 不是陣列',
			'parent'      => 'ysmcp03-b4-mod-selfparent',
			'modifiers'   => 'ysmcp03-b4-mod-selfparent--x',
		],
		'ysmcp03-b4-mod-many'       => [
			'description' => '修飾類別太多',
			'modifiers'   => $b4_many,
		],
		'ysmcp03-b4-two-box'        => [ 'description' => '別人的前綴' ],
		'gs-ysmcp03-b4'             => [ 'description' => '保留開頭 gs-' ],
		'gspb-ysmcp03-b4'           => [ 'description' => '保留開頭 gspb' ],
		'wp-ysmcp03-b4'             => [ 'description' => '保留開頭 wp-' ],
		'has-ysmcp03-b4'            => [ 'description' => '保留開頭 has-' ],
		'is-ysmcp03-b4'             => [ 'description' => '保留開頭 is-' ],
		'alignysmcp03'              => [ 'description' => '保留開頭 align' ],
		'ct-ysmcp03-b4'             => [ 'description' => '保留開頭 ct-' ],
		'Ysmcp03-b4-mod-Upper'      => [ 'description' => '大寫' ],
		'ysmcp03-b4-mod-bad!'       => [ 'description' => '符號' ],
		'1ysmcp03-b4-mod'           => [ 'description' => '數字開頭' ],
		'ysmcp03-b4-mod-' . str_repeat( 'x', 70 ) => [ 'description' => '太長（85 字）' ],
		'ysmcp03-b4-mod'            => [ 'description' => '只有前綴本身' ],
		'ysmcp03-b4-mod-nodesc'     => [ 'group' => 'card' ],
		'ysmcp03-b4-mod-notarray'   => '一段字串',
	],
];
$b4_b_args = [
	'contract'      => 1,
	'name'          => 'ysmcp03 b4 第二個模組',
	'style_classes' => [
		'ysmcp03-b4-two-box'   => [
			'description' => '第二個模組的盒子。',
			'group'       => 'layout',
			'modifiers'   => [ 'ysmcp03-b4-two-box--dark' ],
		],
		'ysmcp03-b4-mod-cards' => [ 'description' => '宣告 A 的類別（不是 B 的前綴）' ],
		'ysmcp03-b4-mod-squat' => [ 'description' => '搶 A 的名稱' ],
	],
];
// A 的 .css：除了 ysmcp03b4-missing 以外，宣告的名稱都放；另有一個只差在後面多字的 token。
$b4_names_in = static function ( array $args ): array {
	$out = [];
	foreach ( (array) ( $args['style_classes'] ?? [] ) as $name => $decl ) {
		$out[] = (string) $name;
		foreach ( is_array( $decl ) && is_array( $decl['modifiers'] ?? null ) ? $decl['modifiers'] : [] as $mod ) {
			if ( is_string( $mod ) ) {
				$out[] = $mod;
			}
		}
	}
	return $out;
};
$b4_css_for = static function ( array $names, array $skip ): string {
	$css = '';
	foreach ( array_unique( $names ) as $name ) {
		if ( ! in_array( $name, $skip, true ) && preg_match( '/^[a-z][a-z0-9_-]*$/', $name ) ) {
			$css .= '.' . $name . "{margin:0}\n";
		}
	}
	return $css;
};

$b4_reload = static function ( array $a_args, array $b_args ): void {
	$GLOBALS['ysmcp03_b4_a']        = $a_args;
	$GLOBALS['ysmcp03_b4_b']        = $b_args;
	$GLOBALS['ysmcp03_b4_a_result'] = null;
	$GLOBALS['ysmcp03_b4_b_result'] = null;
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	YSModuleRegistrations::collect();
};
$b4_rejected = static function ( ?array $mod, string $item ): string {
	foreach ( (array) ( $mod['rejected'] ?? [] ) as $row ) {
		if ( 'style_classes' === $row['section'] && $item === $row['item'] ) {
			return (string) $row['reason'];
		}
	}
	return '';
};
$b4_errors_of = static function ( string $slug, string $code ): array {
	$out = [];
	foreach ( YSModuleRegistrations::errors() as $row ) {
		if ( $slug === $row['slug'] && $code === $row['code'] ) {
			$out[] = (string) $row['message'];
		}
	}
	return $out;
};
$b4_cache_rows = static function () use ( $wpdb ): array {
	$t = YSCacheStore::table();
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT cache_key, cache_value FROM {$t} WHERE cache_key LIKE %s ORDER BY cache_key", $wpdb->esc_like( 'module_style_css:ysmcp03-b4-mod:' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB
};
$b4_codes = static fn( array $rows ): array => array_values( array_unique( array_map( static fn( $r ) => (string) ( $r['code'] ?? '' ), $rows ) ) );
$b4_markup = static fn( string $classes ): string => '<!-- wp:greenshift-blocks/element {"id":"gsbp-b4a0001","localId":"gsbp-b4a0001","className":"' . $classes . '"} --><div class="' . $classes . '"></div><!-- /wp:greenshift-blocks/element -->';
$b4_exclude_b = static function ( $modules ) {
	if ( is_array( $modules ) && isset( $modules['ysmcp03-b4-two'] ) ) {
		$modules['ysmcp03-b4-two']['excluded'] = 'ysmcp03-test';
	}
	return $modules;
};

try {
	$b4_made = wp_mkdir_p( $b4_a_dir . '/assets/css' ) && wp_mkdir_p( $b4_a_dir . '/tests' ) && wp_mkdir_p( $b4_a_dir . '/vendor/lib' ) && wp_mkdir_p( $b4_a_dir . '/.hidden' ) && wp_mkdir_p( $b4_b_dir . '/assets' )
		&& false !== file_put_contents( $b4_a_file, $b4_a_source ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		&& false !== file_put_contents( $b4_b_file, $b4_b_source ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		&& false !== file_put_contents( $b4_a_css, $b4_css_for( $b4_names_in( $b4_a_args ), [ 'ysmcp03b4-missing' ] ) . ".ysmcp03b4-missing-not-this{margin:0}\n" ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		&& false !== file_put_contents( $b4_a_dir . '/tests/hidden.css', ".ysmcp03b4-missing{margin:0}\n" ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		&& false !== file_put_contents( $b4_a_dir . '/vendor/lib/lib.css', ".ysmcp03b4-missing{margin:0}\n" ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		&& false !== file_put_contents( $b4_a_dir . '/.hidden/x.css', ".ysmcp03b4-missing{margin:0}\n" ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		&& false !== file_put_contents( $b4_b_dir . '/assets/two.css', ".ysmcp03-b4-two-box{margin:0}\n.ysmcp03-b4-two-box--dark{color:#fff}\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	if ( ! $b4_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	// B 先載入：B 的回呼先掛，先註冊。
	require_once $b4_b_file;
	require_once $b4_a_file;
	$b4_reload( $b4_a_args, $b4_b_args );
	$b4_a = YSModuleRegistrations::module( $b4_a_slug );
	$b4_b = YSModuleRegistrations::module( $b4_b_slug );

	// ═══════════════ 1. 收件核對 ═══════════════
	$b4_check(
		'[1] 前提：兩個暫時模組都收下、在模組清單（active）、A 的宣告前綴 ysmcp03b4 採用',
		true === ( $GLOBALS['ysmcp03_b4_a_result'] ?? null ) && true === ( $GLOBALS['ysmcp03_b4_b_result'] ?? null ) && is_array( $b4_a ) && is_array( $b4_b )
			&& 'active' === $b4_a['status'] && 'active' === $b4_b['status'] && in_array( 'ysmcp03b4', (array) $b4_a['prefixes'], true ),
		$b4_json( [ $GLOBALS['ysmcp03_b4_a_result'] ?? null, $GLOBALS['ysmcp03_b4_b_result'] ?? null, $b4_a['status'] ?? null, $b4_a['prefixes'] ?? null, YSModuleRegistrations::errors() ] )
	);
	$b4_check( '[1] style_classes 是認得的鍵（不記 unknown_key）', [] === $b4_errors_of( $b4_a_slug, 'unknown_key' ) && [] === $b4_errors_of( $b4_b_slug, 'unknown_key' ), $b4_json( YSModuleRegistrations::errors() ) );
	$b4_sc = is_array( $b4_a ) ? (array) ( $b4_a['style_classes'] ?? [] ) : [];
	$b4_check(
		'[1] 自己的前綴收下：身分前綴（ysmcp03-b4-mod-）與宣告的前綴（ysmcp03b4-）',
		isset( $b4_sc['ysmcp03-b4-mod-cards'], $b4_sc['ysmcp03-b4-mod-card'], $b4_sc['ysmcp03b4-title'], $b4_sc['ysmcp03b4-missing'] ),
		$b4_json( array_keys( $b4_sc ) )
	);
	$b4_check(
		'[1] 別人的前綴拒收（A 宣告 ysmcp03-b4-two-box；B 宣告 ysmcp03-b4-mod-cards）',
		! isset( $b4_sc['ysmcp03-b4-two-box'] ) && false !== strpos( $b4_rejected( $b4_a, 'ysmcp03-b4-two-box' ), '不是這個模組的前綴' )
			&& is_array( $b4_b ) && ! isset( $b4_b['style_classes']['ysmcp03-b4-mod-cards'] ) && '' !== $b4_rejected( $b4_b, 'ysmcp03-b4-mod-cards' ),
		$b4_json( [ $b4_rejected( $b4_a, 'ysmcp03-b4-two-box' ), $b4_rejected( $b4_b, 'ysmcp03-b4-mod-cards' ) ] )
	);
	$b4_bad_reserved = [];
	foreach ( [ 'gs-ysmcp03-b4', 'gspb-ysmcp03-b4', 'wp-ysmcp03-b4', 'has-ysmcp03-b4', 'is-ysmcp03-b4', 'alignysmcp03', 'ct-ysmcp03-b4' ] as $b4_name ) {
		if ( isset( $b4_sc[ $b4_name ] ) || false === strpos( $b4_rejected( $b4_a, $b4_name ), '保留的開頭' ) ) {
			$b4_bad_reserved[] = $b4_name . '=' . $b4_rejected( $b4_a, $b4_name );
		}
	}
	$b4_check( '[1] 保留開頭（gs-、gspb、wp-、has-、is-、align、ct-）拒收', [] === $b4_bad_reserved, $b4_json( $b4_bad_reserved ) );
	$b4_bad_format = [];
	foreach ( [ 'Ysmcp03-b4-mod-Upper', 'ysmcp03-b4-mod-bad!', '1ysmcp03-b4-mod', 'ysmcp03-b4-mod-' . str_repeat( 'x', 70 ) ] as $b4_name ) {
		if ( isset( $b4_sc[ $b4_name ] ) || false === strpos( $b4_rejected( $b4_a, $b4_name ), '格式不對' ) ) {
			$b4_bad_format[] = $b4_name;
		}
	}
	$b4_check( '[1] 格式不對（大寫、符號、數字開頭、超過 81 字）拒收', [] === $b4_bad_format, $b4_json( $b4_bad_format ) );
	$b4_check(
		'[1] 只有前綴本身（ysmcp03-b4-mod）、沒有 description、宣告不是陣列：拒收',
		! isset( $b4_sc['ysmcp03-b4-mod'], $b4_sc['ysmcp03-b4-mod-nodesc'], $b4_sc['ysmcp03-b4-mod-notarray'] ) && '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod' )
			&& false !== strpos( $b4_rejected( $b4_a, 'ysmcp03-b4-mod-nodesc' ), 'description' ) && '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod-notarray' ),
		$b4_json( [ $b4_rejected( $b4_a, 'ysmcp03-b4-mod' ), $b4_rejected( $b4_a, 'ysmcp03-b4-mod-nodesc' ), $b4_rejected( $b4_a, 'ysmcp03-b4-mod-notarray' ) ] )
	);
	$b4_cards = (array) ( $b4_sc['ysmcp03-b4-mod-cards'] ?? [] );
	$b4_check(
		'[1] modifiers：自己的收下、重複只收一次、別人的與保留的與非字串與跟自己同名的逐一拒收（類別本身照收）',
		[ 'ysmcp03-b4-mod-cards--three', 'ysmcp03-b4-mod-cards--two' ] === ( $b4_cards['modifiers'] ?? null )
			&& '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod-cards.modifiers.ysmcp03-b4-two-x' ) && false !== strpos( $b4_rejected( $b4_a, 'ysmcp03-b4-mod-cards.modifiers.gs-ysmcp03' ), '保留' )
			&& '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod-cards.modifiers.4' ) && '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod-cards.modifiers.ysmcp03-b4-mod-cards' ),
		$b4_json( [ $b4_cards['modifiers'] ?? null, $b4_a['rejected'] ?? null ] )
	);
	$b4_many_got = (array) ( $b4_sc['ysmcp03-b4-mod-many']['modifiers'] ?? [] );
	$b4_check(
		'[1] modifiers 每個類別最多 20 個：第 21 個拒收',
		20 === count( $b4_many_got ) && ! in_array( 'ysmcp03-b4-mod-many--21', $b4_many_got, true ) && false !== strpos( $b4_rejected( $b4_a, 'ysmcp03-b4-mod-many.modifiers.ysmcp03-b4-mod-many--21' ), '20' ),
		$b4_json( [ count( $b4_many_got ), $b4_rejected( $b4_a, 'ysmcp03-b4-mod-many.modifiers.ysmcp03-b4-mod-many--21' ) ] )
	);
	$b4_card = (array) ( $b4_sc['ysmcp03-b4-mod-card'] ?? [] );
	$b4_check(
		'[1] group 是純文字（中文可以、私用區字元拿掉）；parent 是自己前綴的類別名照收',
		'卡片' === ( $b4_card['group'] ?? null ) && 'ysmcp03-b4-mod-cards' === ( $b4_card['parent'] ?? null ) && '標題' === ( $b4_sc['ysmcp03b4-title']['group'] ?? null ) && 'card' === ( $b4_cards['group'] ?? null ),
		$b4_json( [ $b4_card, $b4_sc['ysmcp03b4-title'] ?? null ] )
	);
	$b4_fields = (array) ( $b4_sc['ysmcp03-b4-mod-fields'] ?? [] );
	$b4_check(
		'[1] 欄位錯只拒收那一欄：不認得的 css、別人的 parent、不是字串的 group 與 example；類別本身照收',
		[] !== $b4_fields && '' === ( $b4_fields['parent'] ?? 'x' ) && '' === ( $b4_fields['group'] ?? 'x' ) && '' === ( $b4_fields['example'] ?? 'x' ) && ! isset( $b4_fields['css'] )
			&& '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod-fields.css' ) && '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod-fields.parent' )
			&& '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod-fields.group' ) && '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod-fields.example' ),
		$b4_json( [ $b4_fields, $b4_a['rejected'] ?? null ] )
	);
	$b4_self = (array) ( $b4_sc['ysmcp03-b4-mod-selfparent'] ?? [] );
	$b4_check(
		'[1] parent 是自己、modifiers 不是陣列：那一欄拒收、類別照收',
		[] !== $b4_self && '' === ( $b4_self['parent'] ?? 'x' ) && [] === ( $b4_self['modifiers'] ?? null )
			&& false !== strpos( $b4_rejected( $b4_a, 'ysmcp03-b4-mod-selfparent.parent' ), '自己' ) && '' !== $b4_rejected( $b4_a, 'ysmcp03-b4-mod-selfparent.modifiers' ),
		$b4_json( [ $b4_self, $b4_a['rejected'] ?? null ] )
	);
	$b4_long  = (array) ( $b4_sc['ysmcp03-b4-mod-longdesc'] ?? [] );
	$b4_cuts  = $b4_errors_of( $b4_a_slug, 'truncated' );
	$b4_cut_has = static fn( string $field ): bool => [] !== array_filter( $b4_cuts, static fn( string $m ): bool => 0 === strpos( $m, $field . ' ' ) );
	$b4_check(
		'[1] 文字上限：description 500、group 40、example 2000（私用區字元先拿掉），超過截斷並記 truncated 提醒',
		500 === mb_strlen( (string) ( $b4_long['description'] ?? '' ) ) && 40 === mb_strlen( (string) ( $b4_long['group'] ?? '' ) ) && 2000 === mb_strlen( (string) ( $b4_long['example'] ?? '' ) )
			&& false === strpos( (string) ( $b4_long['example'] ?? '' ), "\u{E001}" )
			&& $b4_cut_has( 'style_classes.ysmcp03-b4-mod-longdesc.description' ) && $b4_cut_has( 'style_classes.ysmcp03-b4-mod-longdesc.group' ) && $b4_cut_has( 'style_classes.ysmcp03-b4-mod-longdesc.example' ),
		$b4_json( [ mb_strlen( (string) ( $b4_long['description'] ?? '' ) ), mb_strlen( (string) ( $b4_long['group'] ?? '' ) ), mb_strlen( (string) ( $b4_long['example'] ?? '' ) ), $b4_cuts ] )
	);
	$b4_check(
		'[1] 別人宣告了不是它自己的名稱（B 先註冊、宣告 ysmcp03-b4-mod-squat 被拒收）：A 照收',
		isset( $b4_sc['ysmcp03-b4-mod-squat'] ) && is_array( $b4_b ) && ! isset( $b4_b['style_classes']['ysmcp03-b4-mod-squat'] ) && '' !== $b4_rejected( $b4_b, 'ysmcp03-b4-mod-squat' ),
		$b4_json( [ array_keys( $b4_sc ), $b4_b['style_classes'] ?? null, $b4_rejected( $b4_a, 'ysmcp03-b4-mod-squat' ) ] )
	);
	$b4_try(
		'[1] 先註冊的模組採用過的名稱拒收（反射呼叫 check_style_classes，帶 taken）；修飾類別撞名只拒收那一個',
		static function () use ( $b4_call, $b4_json ) {
			$rejected = [];
			$reject   = static function ( string $section, string $item, string $reason ) use ( &$rejected ): void {
				$rejected[ $item ] = $reason;
			};
			$out = $b4_call(
				YSModuleRegistrations::class,
				'check_style_classes',
				[
					[ 'ysmcp03-b4-mod-' ],
					[
						'ysmcp03-b4-mod-dup' => [ 'description' => 'x' ],
						'ysmcp03-b4-mod-ok'  => [ 'description' => 'y', 'modifiers' => [ 'ysmcp03-b4-mod-dup--a', 'ysmcp03-b4-mod-ok--b' ] ],
					],
					static fn( string $name ): string => '',
					[ 'ysmcp03-b4-mod-dup' => 'ysmcp03-first', 'ysmcp03-b4-mod-dup--a' => 'ysmcp03-first' ],
					$reject,
				]
			);
			$ok = ! isset( $out['ysmcp03-b4-mod-dup'] ) && false !== strpos( (string) ( $rejected['ysmcp03-b4-mod-dup'] ?? '' ), 'ysmcp03-first' )
				&& [ 'ysmcp03-b4-mod-ok--b' ] === ( $out['ysmcp03-b4-mod-ok']['modifiers'] ?? null ) && isset( $rejected['ysmcp03-b4-mod-ok.modifiers.ysmcp03-b4-mod-dup--a'] );
			return $ok ? true : $b4_json( [ $out, $rejected ] );
		}
	);

	// ═══════════════ 2. .css 檢查 ═══════════════
	$b4_missing = $b4_errors_of( $b4_a_slug, 'css_missing' );
	$b4_check( '[2] css_missing 列在 NOTICE_CODES（後台「收件錯誤」數字不算）、有說明文字', in_array( 'css_missing', YSModuleRegistrations::NOTICE_CODES, true ) && '' !== (string) ( YSModuleRegistrations::ERROR_LABELS['css_missing'] ?? '' ) );
	$b4_check(
		'[2] A：只有 ysmcp03b4-missing 找不到（tests、vendor、隱藏資料夾裡的不算；ysmcp03b4-missing-not-this 不算同一個）、類別照收',
		1 === count( $b4_missing ) && false !== strpos( $b4_missing[0], 'ysmcp03b4-missing' ) && false === strpos( $b4_missing[0], 'ysmcp03-b4-mod-cards' )
			&& [ 'ysmcp03b4-missing' ] === ( $b4_a['style_css']['missing'] ?? null ) && true === ( $b4_a['style_css']['checked'] ?? null ) && isset( $b4_sc['ysmcp03b4-missing'] ),
		$b4_json( [ $b4_missing, $b4_a['style_css'] ?? null ] )
	);
	$b4_check( '[2] B：宣告的名稱與修飾類別都在 .css 檔裡，不記 css_missing', [] === $b4_errors_of( $b4_b_slug, 'css_missing' ) && [] === ( $b4_b['style_css']['missing'] ?? null ), $b4_json( $b4_b['style_css'] ?? null ) );
	$b4_try(
		'[2] 結果存在 YSCacheStore（module_style_css:ysmcp03-b4-mod:…，值是 missing 清單），沒有新增 wp_options 列',
		static function () use ( $b4_cache_rows, $wpdb, $b4_json ) {
			$rows  = $b4_cache_rows();
			$value = 1 === count( $rows ) ? json_decode( (string) $rows[0]['cache_value'], true ) : null;
			$opts  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%module\\_style\\_css%'" ); // phpcs:ignore WordPress.DB
			return is_array( $value ) && [ 'ysmcp03b4-missing' ] === ( $value['missing'] ?? null ) && 0 === $opts ? true : $b4_json( [ $rows, $opts ] );
		}
	);

	// ═══════════════ 3. classes-list ═══════════════
	$b4_try(
		'[3] classes-list source=module：A 與 B 的類別（不含拒收的），列有 source、module、readonly、description、group、parent、modifiers、example，不附 CSS',
		static function () use ( $b4_json ) {
			$res   = YSGsReadTools::classes_list( [ 'source' => 'module', 'per_page' => 100 ] );
			$items = [];
			foreach ( (array) ( $res['items'] ?? [] ) as $item ) {
				$items[ (string) $item['value'] ] = $item;
			}
			$cards = $items['ysmcp03-b4-mod-cards'] ?? [];
			$card  = $items['ysmcp03-b4-mod-card'] ?? [];
			$ok    = isset( $items['ysmcp03-b4-mod-cards'], $items['ysmcp03b4-title'], $items['ysmcp03-b4-two-box'] ) && ! isset( $items['ysmcp03-b4-two-x'], $items['gs-ysmcp03-b4'] )
				&& 'module' === ( $cards['source'] ?? '' ) && 'ysmcp03-b4-mod' === ( $cards['module'] ?? '' ) && true === ( $cards['readonly'] ?? null )
				&& '卡片列外框（三欄、手機一欄）' === ( $cards['description'] ?? '' ) && 'card' === ( $cards['group'] ?? '' ) && [ 'ysmcp03-b4-mod-cards--three', 'ysmcp03-b4-mod-cards--two' ] === ( $cards['modifiers'] ?? null )
				&& false !== strpos( (string) ( $cards['example'] ?? '' ), 'ysmcp03-b4-mod-cards--three' ) && 'ysmcp03-b4-mod-cards' === ( $card['parent'] ?? '' )
				&& ! array_key_exists( 'css', $cards ) && ! array_key_exists( 'css_length', $cards ) && ! array_key_exists( 'css_summary', $cards )
				&& 'ysmcp03-b4-two' === ( $items['ysmcp03-b4-two-box']['module'] ?? '' ) && 0 === (int) ( $res['global_total'] ?? -1 ) && count( $items ) === (int) ( $res['module_total'] ?? -1 );
			return $ok ? true : $b4_json( [ array_keys( $items ), $cards, $res['global_total'] ?? null, $res['module_total'] ?? null ] );
		}
	);
	$b4_try(
		'[3] classes-list：預設（all）全域在前、模組在後，全域標 source=global；source=global 不列模組；module=代稱只列那個模組；css_missing 標在列上',
		static function () use ( $b4_json ) {
			$all    = YSGsReadTools::classes_list( [ 'per_page' => 100 ] );
			$kinds  = array_map( static fn( $i ) => (string) ( $i['source'] ?? '' ), (array) ( $all['items'] ?? [] ) );
			$first  = array_search( 'module', $kinds, true );
			$after  = false === $first ? [] : array_slice( $kinds, (int) $first );
			$global = YSGsReadTools::classes_list( [ 'source' => 'global', 'per_page' => 100 ] );
			$gk     = array_unique( array_map( static fn( $i ) => (string) ( $i['source'] ?? '' ), (array) ( $global['items'] ?? [] ) ) );
			$only_b = YSGsReadTools::classes_list( [ 'module' => 'ysmcp03-b4-two', 'per_page' => 100 ] );
			$bv     = array_map( static fn( $i ) => (string) $i['value'], (array) ( $only_b['items'] ?? [] ) );
			$miss   = [];
			foreach ( (array) ( $all['items'] ?? [] ) as $i ) {
				// 只看這個測試的兩個模組（站上別的模組也可能宣告樣式類別，例 ys-acme）。
				if ( ! empty( $i['css_missing'] ) && in_array( (string) ( $i['module'] ?? '' ), [ 'ysmcp03-b4-mod', 'ysmcp03-b4-two' ], true ) ) {
					$miss[] = (string) $i['value'];
				}
			}
			$ok = false !== $first && [ 'module' ] === array_values( array_unique( $after ) ) && ! in_array( '', $kinds, true )
				&& ( [] === $gk || [ 'global' ] === array_values( $gk ) ) && 0 === (int) ( $global['module_total'] ?? -1 )
				&& [ 'ysmcp03-b4-two-box' ] === $bv && 0 === (int) ( $only_b['global_total'] ?? -1 ) && [ 'ysmcp03b4-missing' ] === $miss
				&& (int) ( $all['total'] ?? 0 ) === (int) ( $all['global_total'] ?? 0 ) + (int) ( $all['module_total'] ?? 0 ) && '' !== (string) ( $all['note'] ?? '' );
			return $ok ? true : $b4_json( [ $kinds, $gk, $bv, $miss, $all['total'] ?? null, $all['global_total'] ?? null, $all['module_total'] ?? null ] );
		}
	);
	$b4_try(
		'[3] classes-list：search 比對說明、群組、parent、modifiers；明確給 prefix 也篩模組類別；給 tag 時不列模組類別；分頁',
		static function () use ( $b4_json ) {
			// 只看這個測試的兩個模組（站上別的模組也可能宣告樣式類別，例 ys-acme）。
			$vals = static fn( array $res ): array => array_map( static fn( $i ) => (string) $i['value'], array_values( array_filter( (array) ( $res['items'] ?? [] ), static fn( $i ) => 'module' === ( $i['source'] ?? '' ) && in_array( (string) ( $i['module'] ?? '' ), [ 'ysmcp03-b4-mod', 'ysmcp03-b4-two' ], true ) ) ) );
			$s1   = $vals( YSGsReadTools::classes_list( [ 'search' => '一張卡片', 'per_page' => 100 ] ) );
			$s2   = $vals( YSGsReadTools::classes_list( [ 'search' => '標題', 'per_page' => 100 ] ) );
			$s3   = $vals( YSGsReadTools::classes_list( [ 'search' => 'cards--two', 'per_page' => 100 ] ) );
			$s4   = $vals( YSGsReadTools::classes_list( [ 'search' => 'layout', 'per_page' => 100 ] ) );
			$p1   = $vals( YSGsReadTools::classes_list( [ 'prefix' => 'ysmcp03b4-', 'per_page' => 100 ] ) );
			$t1   = YSGsReadTools::classes_list( [ 'tag' => 'h2', 'per_page' => 100 ] );
			$pg1  = YSGsReadTools::classes_list( [ 'source' => 'module', 'per_page' => 2, 'page' => 1 ] );
			$pg2  = YSGsReadTools::classes_list( [ 'source' => 'module', 'per_page' => 2, 'page' => 2 ] );
			$all  = YSGsReadTools::classes_list( [ 'source' => 'module', 'per_page' => 100 ] );
			$tot  = (int) ( $all['module_total'] ?? 0 );
			$ok   = [ 'ysmcp03-b4-mod-card' ] === $s1 && [ 'ysmcp03b4-title' ] === $s2 && [ 'ysmcp03-b4-mod-cards' ] === $s3 && [ 'ysmcp03-b4-two-box' ] === $s4
				&& [ 'ysmcp03b4-missing', 'ysmcp03b4-title' ] === $p1 && 0 === (int) ( $t1['module_total'] ?? -1 )
				&& 2 === count( (array) $pg1['items'] ) && 2 === count( (array) $pg2['items'] ) && true === $pg1['has_more'] && $tot > 4
				&& (string) $pg2['items'][0]['value'] === (string) $all['items'][2]['value'] && $tot === (int) $pg1['total'];
			return $ok ? true : $b4_json( [ $s1, $s2, $s3, $s4, $p1, $t1['module_total'] ?? null, $tot ] );
		}
	);

	// ═══════════════ 4. 驗證 ═══════════════
	$b4_try(
		'[4] markup-validate：模組類別與修飾類別不報 unknown_class；沒定義的照報',
		static function () use ( $b4_markup, $b4_codes, $b4_json ) {
			$good = YSGsReadTools::markup_validate( [ 'markup' => $b4_markup( 'ysmcp03-b4-mod-cards ysmcp03-b4-mod-cards--three ysmcp03b4-title ysmcp03-b4-two-box--dark' ) ] );
			$bad  = YSGsReadTools::markup_validate( [ 'markup' => $b4_markup( 'ysmcp03-b4-mod-cards ysmcp03-b4-nope' ) ] );
			$gw   = is_array( $good ) ? $b4_codes( (array) $good['warnings'] ) : [ 'error' ];
			$bw   = is_array( $bad ) ? (array) $bad['warnings'] : [];
			$hit  = array_values( array_filter( $bw, static fn( $w ) => 'unknown_class' === ( $w['code'] ?? '' ) ) );
			$ok   = is_array( $good ) && true === $good['ok'] && ! in_array( 'unknown_class', $gw, true ) && 1 === count( $hit ) && false !== strpos( (string) $hit[0]['message'], 'ysmcp03-b4-nope' );
			return $ok ? true : $b4_json( [ $good, $hit ] );
		}
	);
	$b4_try(
		'[4] 寫入工具共用的 ctx（markup_ctx）帶模組類別名，YSGsMarkupValidator 直接驗也不報 unknown_class',
		static function () use ( $b4_markup, $b4_codes, $b4_json ) {
			$ctx = YSGsWriteTools::markup_ctx( [], [] );
			$res = \YangSheep\MCP\Tools\GreenShift\YSGsMarkupValidator::validate( $b4_markup( 'ysmcp03-b4-mod-card ysmcp03-b4-mod-many--20' ), $ctx );
			return isset( $ctx['module_names']['ysmcp03-b4-mod-card'], $ctx['module_names']['ysmcp03-b4-mod-many--20'] ) && ! in_array( 'unknown_class', $b4_codes( (array) $res['warnings'] ), true ) && [] === $res['errors']
				? true : $b4_json( [ array_keys( (array) ( $ctx['module_names'] ?? [] ) ), $res ] );
		}
	);
	$b4_try(
		'[4] local 類別不能跟模組類別同名（local_name_is_module）；global_css 同名回 class_is_module',
		static function () use ( $b4_codes, $b4_json ) {
			$local  = YSGsReadTools::markup_validate( [ 'local_css' => [ [ 'name' => 'ysmcp03-b4-mod-card', 'css' => '.ysmcp03-b4-mod-card{margin:0}' ] ] ] );
			$global = YSGsReadTools::markup_validate( [ 'global_css' => [ 'value' => 'ysmcp03-b4-mod-cards--three', 'css' => '.ysmcp03-b4-mod-cards--three{margin:0}' ] ] );
			$okname = YSGsReadTools::markup_validate( [ 'local_css' => [ [ 'name' => 'pg-ysmcp03-b4', 'css' => '.pg-ysmcp03-b4{margin:0}' ] ] ] );
			$ok     = in_array( 'local_name_is_module', $b4_codes( (array) $local['errors'] ), true ) && in_array( 'class_is_module', $b4_codes( (array) $global['errors'] ), true )
				&& ! in_array( 'local_name_is_module', $b4_codes( (array) $okname['errors'] ), true );
			return $ok ? true : $b4_json( [ $local['errors'] ?? null, $global['errors'] ?? null, $okname['errors'] ?? null ] );
		}
	);

	// ═══════════════ 5. class-upsert ═══════════════
	$b4_try(
		'[5] class-upsert（核准前驗證）：跟模組類別、修飾類別同名拒收 ys_mcp_gs_class_is_module；不同名不是這個錯',
		static function () use ( $b4_json ) {
			$hash = YSGsEnvironment::classes_hash( YSGsEnvironment::settings() );
			$try  = static fn( string $v ) => YSGsWriteTools::validate_class_upsert( [ 'value' => $v, 'css' => '.' . $v . '{margin:0}', 'expected_class_hash' => 'new', 'expected_option_hash' => $hash ] );
			$r1   = $try( 'ysmcp03-b4-mod-cards' );
			$r2   = $try( 'ysmcp03-b4-mod-cards--two' );
			$r3   = $try( 'ysmcp03-b4-free' );
			$ok   = is_wp_error( $r1 ) && 'ys_mcp_gs_class_is_module' === $r1->get_error_code() && false !== strpos( $r1->get_error_message(), 'ysmcp03-b4-mod' )
				&& is_wp_error( $r2 ) && 'ys_mcp_gs_class_is_module' === $r2->get_error_code()
				&& ( ! is_wp_error( $r3 ) || 'ys_mcp_gs_class_is_module' !== $r3->get_error_code() );
			return $ok ? true : $b4_json( [ $b4_json( $r1 ), $b4_json( $r2 ), $b4_json( $r3 ) ] );
		}
	);

	// ═══════════════ 6. site-info、page-read、module-profile ═══════════════
	$b4_try(
		'[6] site-info：module_class_count 與來源模組（類別數、修飾類別數）',
		static function () use ( $b4_sc, $b4_json ) {
			$info = YSGsReadTools::site_info();
			$mods = [];
			foreach ( (array) ( $info['module_classes'] ?? [] ) as $row ) {
				$mods[ (string) $row['module'] ] = $row;
			}
			$a_mods = 0;
			foreach ( $b4_sc as $decl ) {
				$a_mods += count( (array) $decl['modifiers'] );
			}
			$ok = count( $b4_sc ) === (int) ( $mods['ysmcp03-b4-mod']['class_count'] ?? -1 ) && $a_mods === (int) ( $mods['ysmcp03-b4-mod']['modifier_count'] ?? -1 )
				&& 1 === (int) ( $mods['ysmcp03-b4-two']['class_count'] ?? -1 ) && (int) ( $info['module_class_count'] ?? -1 ) >= count( $b4_sc ) + 1 && '' !== (string) ( $info['module_class_note'] ?? '' );
			return $ok ? true : $b4_json( [ $info['module_class_count'] ?? null, $info['module_classes'] ?? null ] );
		}
	);
	$b4_try(
		'[6] page-read 的區塊樹：模組類別與修飾類別標 kind=module（反射呼叫 tree_row）',
		static function () use ( $b4_markup, $b4_call, $b4_json ) {
			$content = $b4_markup( 'ysmcp03-b4-mod-cards ysmcp03-b4-mod-cards--three ysmcp03-b4-nope' );
			$tree    = YSGsBlockText::tokenize( $content );
			if ( ! is_array( $tree ) ) {
				return '解析失敗';
			}
			$node  = YSGsBlockText::flatten( $tree )[0];
			$row   = $b4_call( YSGsReadTools::class, 'tree_row', [ $content, $node, [], [], 200, YSGsEnvironment::module_class_names() ] );
			$kinds = [];
			foreach ( (array) ( $row['classes'] ?? [] ) as $c ) {
				$kinds[ (string) $c['name'] ] = (string) $c['kind'];
			}
			return [ 'ysmcp03-b4-mod-cards' => 'module', 'ysmcp03-b4-mod-cards--three' => 'module', 'ysmcp03-b4-nope' => 'unknown' ] == $kinds ? true : $b4_json( $kinds ); // phpcs:ignore Universal.Operators.StrictComparisons -- 不比順序。
		}
	);
	$b4_try(
		'[6] module-profile：registration.style_classes 是採用的類別名',
		static function () use ( $b4_a_slug, $b4_sc, $b4_json ) {
			$prof  = YSModuleTools::profile( [ 'module' => $b4_a_slug ] );
			$names = is_array( $prof ) ? (array) ( $prof['registration']['style_classes'] ?? [] ) : [];
			$want  = array_keys( $b4_sc );
			sort( $names );
			sort( $want );
			return [] !== $want && $want === $names ? true : $b4_json( is_array( $prof ) ? ( $prof['registration'] ?? 'no registration' ) : $prof );
		}
	);

	// ═══════════════ 7. 後台「模組註冊」分頁 ═══════════════
	$b4_try(
		'[7] 後台：明細列出樣式類別（區段名、名稱、群組、說明、外層、修飾、css 提醒），內容跳脫；鍵說明表有 style_classes；收件錯誤有 css_missing',
		static function () {
			ob_start();
			YSAdminMenu::include_template( 'admin/modules.php', YSModuleRegistrations::admin_data() );
			$html = (string) ob_get_clean();
			$need = [
				'<td>樣式類別</td>',
				'<code>ysmcp03-b4-mod-cards</code>',
				'群組 卡片：一張卡片；外層 ysmcp03-b4-mod-cards',
				'群組 card：卡片列外框（三欄、手機一欄）；修飾 ysmcp03-b4-mod-cards--three、ysmcp03-b4-mod-cards--two',
				'群組 標題：區段標題 &lt;h2&gt; 用（宣告的前綴）',
				'ysmcp03b4-missing</code>',
				'模組的 .css 檔裡找不到這個類別名',
				'<code class="ys-mcp-code-wrap">style_classes</code>',
				'css_missing',
				'.css 檔裡找不到（css_missing）時也在這裡提醒',
				'群組 layout：第二個模組的盒子；修飾 ysmcp03-b4-two-box--dark',
			];
			$lost = array_values( array_filter( $need, static fn( string $s ): bool => false === strpos( $html, $s ) ) );
			if ( false !== strpos( $html, '區段標題 <h2> 用' ) ) {
				$lost[] = '沒跳脫的 <h2>';
			}
			if ( false !== strpos( $html, '第二個模組的盒子。；' ) ) {
				$lost[] = '說明的句號後面直接接「；」（。；）';
			}
			if ( [] === $lost ) {
				return true;
			}
			$at = mb_strpos( $html, 'ysmcp03-b4-mod-cards' );
			return '缺：' . implode( ' | ', $lost ) . ' 片段：' . ( false === $at ? '（找不到）' : mb_substr( $html, max( 0, $at - 200 ), 500 ) );
		}
	);

	// ═══════════════ 8. 模組被排除在模組清單外 ═══════════════
	add_filter( 'ys_mcp_modules', $b4_exclude_b );
	$b4_reload( $b4_a_args, $b4_b_args );
	$b4_try(
		'[8] B 被 ys_mcp_modules 排除：classes-list 不列 B、驗證把 B 的類別當沒定義；class-upsert 照樣擋 B 的類別',
		static function () use ( $b4_markup, $b4_codes, $b4_b_slug, $b4_json ) {
			$status = (string) ( YSModuleRegistrations::module( $b4_b_slug )['status'] ?? '' );
			$list   = YSGsReadTools::classes_list( [ 'source' => 'module', 'per_page' => 100 ] );
			$vals   = array_map( static fn( $i ) => (string) $i['value'], (array) ( $list['items'] ?? [] ) );
			$val    = YSGsReadTools::markup_validate( [ 'markup' => $b4_markup( 'ysmcp03-b4-two-box' ) ] );
			$hash   = YSGsEnvironment::classes_hash( YSGsEnvironment::settings() );
			$up     = YSGsWriteTools::validate_class_upsert( [ 'value' => 'ysmcp03-b4-two-box--dark', 'css' => '.ysmcp03-b4-two-box--dark{margin:0}', 'expected_class_hash' => 'new', 'expected_option_hash' => $hash ] );
			$ok     = 'inactive' === $status && ! in_array( 'ysmcp03-b4-two-box', $vals, true ) && in_array( 'ysmcp03-b4-mod-cards', $vals, true )
				&& in_array( 'unknown_class', $b4_codes( (array) ( $val['warnings'] ?? [] ) ), true ) && is_wp_error( $up ) && 'ys_mcp_gs_class_is_module' === $up->get_error_code();
			return $ok ? true : $b4_json( [ $status, $vals, $val['warnings'] ?? null, $b4_json( $up ) ] );
		}
	);
	remove_filter( 'ys_mcp_modules', $b4_exclude_b );

	// ═══════════════ 1 續：上限 300 ═══════════════
	$b4_limit = [ 'contract' => 1, 'name' => 'ysmcp03 b4 上限', 'style_classes' => [] ];
	for ( $b4_i = 1; $b4_i <= 301; $b4_i++ ) {
		$b4_limit['style_classes'][ sprintf( 'ysmcp03-b4-mod-n%03d', $b4_i ) ] = [ 'description' => 'n' . $b4_i ];
	}
	$b4_reload( $b4_limit, [ 'contract' => 1 ] );
	$b4_lim = YSModuleRegistrations::module( $b4_a_slug );
	$b4_check(
		'[1] 最多 300 個類別：第 301 個拒收',
		is_array( $b4_lim ) && 300 === count( (array) $b4_lim['style_classes'] ) && ! isset( $b4_lim['style_classes']['ysmcp03-b4-mod-n301'] ) && false !== strpos( $b4_rejected( $b4_lim, 'ysmcp03-b4-mod-n301' ), '300' ),
		$b4_json( [ is_array( $b4_lim ) ? count( (array) $b4_lim['style_classes'] ) : null, $b4_rejected( $b4_lim, 'ysmcp03-b4-mod-n301' ) ] )
	);
	$b4_try(
		'[1] 不是陣列的 style_classes：整個鍵拒收（item *），其他照收',
		static function () use ( $b4_reload, $b4_a_slug, $b4_rejected, $b4_json ) {
			$b4_reload( [ 'contract' => 1, 'style_classes' => 'ysmcp03-b4-mod-x' ], [ 'contract' => 1 ] );
			$mod = YSModuleRegistrations::module( $b4_a_slug );
			return is_array( $mod ) && [] === $mod['style_classes'] && '' !== $b4_rejected( $mod, '*' ) && true === ( $GLOBALS['ysmcp03_b4_a_result'] ?? null ) ? true : $b4_json( $mod['rejected'] ?? null );
		}
	);

	// ═══════════════ 2 續：快取 ═══════════════
	$b4_reload( $b4_a_args, $b4_b_args );
	$b4_try(
		'[2] 快取：刪掉 .css 檔後同一個簽章照用快取（不重掃）；主檔修改時間變了才重掃（找不到的變多）',
		static function () use ( $b4_a_slug, $b4_a_css, $b4_a_file, $b4_cache_rows, $b4_json ) {
			$before = (array) ( YSModuleRegistrations::module( $b4_a_slug )['style_css']['missing'] ?? [] );
			$rows1  = count( $b4_cache_rows() );
			if ( ! unlink( $b4_a_css ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				return '刪不了 .css 檔';
			}
			YSModuleRegistrations::reset();
			$cached = (array) ( YSModuleRegistrations::module( $b4_a_slug )['style_css']['missing'] ?? [] );
			$mtime  = (int) filemtime( $b4_a_file );
			touch( $b4_a_file, $mtime + 10 );
			clearstatcache();
			YSModuleRegistrations::reset();
			$fresh = YSModuleRegistrations::module( $b4_a_slug )['style_css'] ?? [];
			$rows2 = count( $b4_cache_rows() );
			$ok    = [ 'ysmcp03b4-missing' ] === $before && $before === $cached && in_array( 'ysmcp03-b4-mod-cards', (array) ( $fresh['missing'] ?? [] ), true ) && 0 === (int) ( $fresh['files'] ?? -1 ) && $rows1 >= 1 && $rows1 + 1 === $rows2;
			return $ok ? true : $b4_json( [ $before, $cached, $fresh, $rows1, $rows2 ] );
		}
	);

	// ═══════════════ 9. GreenShift 沒載入 ═══════════════
	if ( $b4_gs ) {
		$b4_skipped( '[9] GreenShift 沒載入時', '這次有載入 GreenShift；另用 --skip-plugins=greenshift-animation-and-page-builder-blocks 跑一次' );
	} else {
		$b4_try(
			'[9] GreenShift 沒載入：greenshift 工具包沒註冊；模組註冊（style_classes 照收）、後台頁、module-profile、YSGsEnvironment::module_classes() 照常',
			static function () use ( $b4_reload, $b4_a_args, $b4_b_args, $b4_a_slug, $b4_json ) {
				$b4_reload( $b4_a_args, $b4_b_args );
				$tool = function_exists( 'wp_has_ability' ) ? ( wp_has_ability( 'ys-mcp/greenshift-classes-list' ) ? 'registered' : null ) : ( function_exists( 'wp_get_ability' ) ? wp_get_ability( 'ys-mcp/greenshift-classes-list' ) : null );
				$mod  = YSModuleRegistrations::module( $b4_a_slug );
				ob_start();
				YSAdminMenu::include_template( 'admin/modules.php', YSModuleRegistrations::admin_data() );
				$html = (string) ob_get_clean();
				$prof = YSModuleTools::profile( [ 'module' => $b4_a_slug ] );
				$env  = YSGsEnvironment::module_classes();
				$ok   = null === $tool && is_array( $mod ) && isset( $mod['style_classes']['ysmcp03-b4-mod-cards'] ) && false !== strpos( $html, '<code>ysmcp03-b4-mod-cards</code>' )
					&& is_array( $prof ) && in_array( 'ysmcp03-b4-mod-cards', (array) ( $prof['registration']['style_classes'] ?? [] ), true ) && isset( $env['ysmcp03-b4-mod-cards'] );
				return $ok ? true : $b4_json( [ null === $tool, array_keys( (array) ( $mod['style_classes'] ?? [] ) ), is_array( $prof ), array_keys( $env ) ] );
			}
		);
	}
} catch ( \Throwable $e ) {
	$b4_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	remove_filter( 'ys_mcp_modules', $b4_exclude_b );
	$b4_rm = static function ( string $dir, string $base ) use ( &$b4_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$b4_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	if ( 'ysmcp03-b4-mod' === basename( $b4_a_dir ) && dirname( $b4_a_dir ) === WP_PLUGIN_DIR ) {
		$b4_rm( $b4_a_dir, 'ysmcp03-b4-mod' );
	}
	if ( 'ysmcp03-b4-two' === basename( $b4_b_dir ) && dirname( $b4_b_dir ) === WP_PLUGIN_DIR ) {
		$b4_rm( $b4_b_dir, 'ysmcp03-b4-two' );
	}
	unset( $GLOBALS['ysmcp03_b4_a'], $GLOBALS['ysmcp03_b4_b'], $GLOBALS['ysmcp03_b4_a_result'], $GLOBALS['ysmcp03_b4_b_result'] );
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSContentModels::reset();
	// 快取表裡提到這兩個暫時模組的列（樣式 .css 檢查、模組掃描、識別字，會自己重建）：讀回鍵名再刪。
	$b4_cache      = YSCacheStore::table();
	$b4_cache_like = '%' . $wpdb->esc_like( 'ysmcp03-b4' ) . '%';
	$b4_cache_lik2 = '%' . $wpdb->esc_like( 'ysmcp03_b4' ) . '%';
	$b4_cache_lik3 = '%' . $wpdb->esc_like( 'ysmcp03b4' ) . '%';
	$b4_cache_sql  = "SELECT cache_key FROM {$b4_cache} WHERE cache_key LIKE %s OR cache_value LIKE %s OR cache_key LIKE %s OR cache_value LIKE %s OR cache_value LIKE %s";
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( $b4_cache_sql, $b4_cache_like, $b4_cache_like, $b4_cache_lik2, $b4_cache_lik2, $b4_cache_lik3 ) ) as $b4_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b4_cache, [ 'cache_key' => (string) $b4_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b4_left_cache = count( (array) $wpdb->get_col( $wpdb->prepare( $b4_cache_sql, $b4_cache_like, $b4_cache_like, $b4_cache_lik2, $b4_cache_lik2, $b4_cache_lik3 ) ) ); // phpcs:ignore WordPress.DB
	$b4_opt_after  = (array) $wpdb->get_col( $b4_opt_sql ); // phpcs:ignore WordPress.DB
	$b4_check(
		'清理：兩個暫時模組資料夾、快取表裡提到 ysmcp03-b4 的列都刪乾淨；wp_options 名稱提到 ys_mcp／ysmcp03 的列跟測前一樣',
		! file_exists( $b4_a_dir ) && ! file_exists( $b4_b_dir ) && 0 === $b4_left_cache && $b4_opt_names === $b4_opt_after,
		'a=' . ( file_exists( $b4_a_dir ) ? 'yes' : 'no' ) . ' b=' . ( file_exists( $b4_b_dir ) ? 'yes' : 'no' ) . " cache={$b4_left_cache} options=" . $b4_json( [ array_values( array_diff( $b4_opt_after, $b4_opt_names ) ), array_values( array_diff( $b4_opt_names, $b4_opt_after ) ) ] )
	);
}

echo "\n合計：{$b4_pass} 通過，{$b4_fail} 失敗，{$b4_skip} 略過\n";
if ( $b4_fail > 0 ) {
	exit( 1 );
}
