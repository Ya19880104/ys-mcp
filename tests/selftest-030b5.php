<?php
/**
 * YS MCP 0.3.0-beta.5 自我測試：類別前綴 class_prefixes、SKILLS 來源欄、classes-list 的 per_page、模組註冊明細「項目」欄
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b5.php --user=<管理員>
 *   GreenShift 沒載入的情況另跑一次：加 --skip-plugins=greenshift-animation-and-page-builder-blocks（不改資料庫）。
 * 涵蓋：
 * 1 收件核對：class_prefixes 是認得的鍵；格式（小寫英數、字母開頭、2～31 字加一個連字號）與個數（最多 5 個）；不是陣列、不是字串；
 *   保留開頭（gs-、gspb、is-、align、ct-、wp-、has-）與工具類前綴（Bootstrap、Tailwind、Font Awesome…；mt- 的原因寫 Bootstrap）拒收；
 *   跟自己的樣式前綴相同拒收；先註冊的模組已宣告拒收；跟別的模組的身分樣式前綴重疊拒收；
 *   自己資料夾的 .css 沒有（只在註解、字串、url() 裡，或只在 vendor、node_modules）拒收；
 *   站上其他啟用中的外掛（含 mu-plugins 子資料夾）、目前佈景的 .css 有用到拒收，原因寫明是誰、哪個檔、哪個類別；
 *   別人的 vendor、node_modules 不算。
 * 2 通過後：style_classes 的類別名、modifiers 可以用類別前綴；身分前綴與宣告的前綴照樣能用；沒採用的前綴照樣拒收。
 *   GreenShift 有載入時：classes-list 列出、markup-validate 不報 unknown_class（沒採用的照報）。
 * 3 快取：結果存在 YSCacheStore（module_class_prefix:<代稱>:…，值有檔案指紋），沒有新增 wp_options 列；
 *   一般請求只看簽章（.css 改了照用快取）；verify_class_prefixes() 打開時比指紋，不一樣就重掃；主檔修改時間變了換鍵；
 *   admin_data() 會打開比對、結束後還原。
 * 4 後台「模組註冊」：明細列出類別前綴（通過的類別數與例子、拒收原因寫明撞到誰）；鍵說明表有 class_prefixes；
 *   兩張明細表有 ys-mcp-reg-table，ys-mcp-admin.css 讓第一欄不折行。
 * 5 SKILLS 來源欄：只顯示該層根資料夾後面的相對路徑（子站資料夾比站台根資料夾優先），完整路徑在 title；範例區一樣；
 *   ys-mcp-admin.css 拿掉 42% 欄寬；三張 skills 表的說明欄、適用欄有欄寬 class（範例表不動；0.3.0-beta.6 改了數值、
 *   站台層與模組層的來源欄加 ys-mcp-col-source，數值由 selftest-030b6 [9] 核）。
 * 6 greenshift-classes-list 的 per_page：說明寫的預設值、最大值跟程式一致。
 * 自建的東西一律帶 ysmcp03 前綴：wp-content/plugins/ysmcp03-b5-mod、ysmcp03-b5-two、ysmcp03-b5-clash、ysmcp03-b5-theme
 * （沒有外掛標頭的暫時資料夾）、mu-plugins/ysmcp03-b5-mu（只有站上已經有 mu-plugins 資料夾才建）、快取表裡提到 ysmcp03-b5 的列；
 * ysmcp03-b5-clash 只在這個程序裡用 option_active_plugins filter 當成啟用中（不寫資料庫）；佈景用 stylesheet_directory filter 暫時指過去。
 * 註冊只存在這個程序。結束時讀回名稱確認後刪除。沒有寫文章、option 或使用者。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\GreenShift\YSGreenShiftPack;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsReadTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;

$b5_fail  = 0;
$b5_pass  = 0;
$b5_skip  = 0;
$b5_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b5_fail, &$b5_pass ): void {
	if ( $ok ) {
		++$b5_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b5_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b5_try = static function ( string $label, callable $fn ) use ( $b5_check ): void {
	try {
		$r = $fn();
		$b5_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b5_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b5_skipped = static function ( string $label, string $why ) use ( &$b5_skip ): void {
	++$b5_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b5_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$b5_put  = static function ( string $path, string $body ): bool {
	return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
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
$b5_a_slug  = 'ysmcp03-b5-mod';
$b5_b_slug  = 'ysmcp03-b5-two';
$b5_c_slug  = 'ysmcp03-b5-clash';
$b5_a_dir   = WP_PLUGIN_DIR . '/' . $b5_a_slug;
$b5_b_dir   = WP_PLUGIN_DIR . '/' . $b5_b_slug;
$b5_c_dir   = WP_PLUGIN_DIR . '/' . $b5_c_slug;
$b5_t_dir   = WP_PLUGIN_DIR . '/ysmcp03-b5-theme';
$b5_mu_root = defined( 'WPMU_PLUGIN_DIR' ) ? rtrim( str_replace( '\\', '/', (string) WPMU_PLUGIN_DIR ), '/' ) : '';
$b5_mu_dir  = '' !== $b5_mu_root && is_dir( $b5_mu_root ) ? $b5_mu_root . '/ysmcp03-b5-mu' : '';
$b5_a_file  = $b5_a_dir . '/' . $b5_a_slug . '.php';
$b5_b_file  = $b5_b_dir . '/' . $b5_b_slug . '.php';
$b5_c_base  = $b5_c_slug . '/' . $b5_c_slug . '.php';
$b5_a_css   = $b5_a_dir . '/assets/css/front.css';
$b5_c_css   = $b5_c_dir . '/assets/clash.css';
$b5_gs      = class_exists( YSGsEnvironment::class ) && YSGsEnvironment::available();
foreach ( array_filter( [ $b5_a_dir, $b5_b_dir, $b5_c_dir, $b5_t_dir, $b5_mu_dir ] ) as $b5_d ) {
	if ( file_exists( $b5_d ) || is_link( $b5_d ) ) {
		echo "FAIL  暫時資料夾已存在（上次沒清乾淨？）：{$b5_d}，停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b5_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b5_opt_names = (array) $wpdb->get_col( $b5_opt_sql ); // phpcs:ignore WordPress.DB

// ─── 暫時模組的原始碼（沒有外掛標頭；只 include 進這個程序）───
$b5_a_source = <<<'PHP'
<?php
/**
 * ysmcp03 自我測試的暫時模組 A（tests/selftest-030b5.php 建立、結束時刪除；沒有外掛標頭）。
 */
defined( 'ABSPATH' ) || exit;

// 宣告的前綴 ysmcp03b5 取自這個常數（自己原始碼定義的識別字）。
if ( ! defined( 'YSMCP03B5_STYLE_VERSION' ) ) {
	define( 'YSMCP03B5_STYLE_VERSION', '0.0.1' );
}

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_b5_a'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_b5_a_result'] = $registrar->module( 'ysmcp03-b5-mod', $cfg );
		}
	}
);
PHP;
$b5_b_source = <<<'PHP'
<?php
/**
 * ysmcp03 自我測試的暫時模組 B（tests/selftest-030b5.php 建立、結束時刪除；沒有外掛標頭）。比 A 先註冊。
 */
defined( 'ABSPATH' ) || exit;

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_b5_b'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_b5_b_result'] = $registrar->module( 'ysmcp03-b5-two', $cfg );
		}
	}
);
PHP;

// A 的 .css：sx- 有三個類別；sq- 只出現在註解、字串、url() 與 vendor、node_modules 裡（都不算）；sy- 也在 C 的 .css 裡（撞用）。
$b5_a_css_full = <<<'CSS'
/* .ysmcp03sq-in-comment{margin:0} */
.ysmcp03sx-hero,.ysmcp03sx-hero--dark{color:red;background:url(img/ysmcp03sq-url.png)}
.ysmcp03sx-card{content:".ysmcp03sq-str"}
.ysmcp03sy-thing{margin:0}
.ysmcp03sw-box{margin:0}
.ysmcp03sm-a{margin:0}
.ysmcp03st-a{margin:0}
.ysmcp03-b5-mod-card{margin:0}
.ysmcp03b5-title{margin:0}
CSS;
$b5_a_css_no_sx = <<<'CSS'
.ysmcp03sy-thing{margin:0}
.ysmcp03-b5-mod-card{margin:0}
.ysmcp03b5-title{margin:0}
CSS;
$b5_a_args = [
	'contract'       => 1,
	'name'           => 'ysmcp03 b5 類別前綴模組',
	'prefixes'       => [ 'ysmcp03b5' ],
	'class_prefixes' => [ 'ysmcp03sx-', 'ysmcp03sy-', 'ysmcp03sw-', 'ysmcp03sq-', 'ysmcp03b5-' ],
	'style_classes'  => [
		'ysmcp03sx-hero'      => [
			'description' => '首頁主視覺（類別前綴 sx-）',
			'group'       => 'hero',
			'modifiers'   => [ 'ysmcp03sx-hero--dark' ],
		],
		'ysmcp03-b5-mod-card' => [
			'description' => '卡片（身分前綴；修飾類別用類別前綴）',
			'modifiers'   => [ 'ysmcp03sx-card' ],
		],
		'ysmcp03b5-title'     => [ 'description' => '標題（宣告的前綴）' ],
		'ysmcp03sy-thing'     => [ 'description' => '撞用的前綴（沒採用）' ],
		'ysmcp03sw-box'       => [ 'description' => 'B 的類別前綴（A 沒採用）' ],
	],
];
$b5_b_args = [
	'contract'       => 1,
	'name'           => 'ysmcp03 b5 第二個模組',
	'class_prefixes' => [ 'ysmcp03sw-' ],
	'style_classes'  => [
		'ysmcp03sw-box' => [ 'description' => '第二個模組的盒子（類別前綴 sw-）' ],
	],
];

$b5_clash_on = static function ( $plugins ) use ( $b5_c_base ) {
	$plugins = is_array( $plugins ) ? $plugins : [];
	if ( ! in_array( $b5_c_base, $plugins, true ) ) {
		$plugins[] = $b5_c_base;
	}
	return $plugins;
};
$b5_theme_dir = static fn() => $b5_t_dir;

$b5_reload = static function ( array $a_args, array $b_args ): void {
	$GLOBALS['ysmcp03_b5_a']        = $a_args;
	$GLOBALS['ysmcp03_b5_b']        = $b_args;
	$GLOBALS['ysmcp03_b5_a_result'] = null;
	$GLOBALS['ysmcp03_b5_b_result'] = null;
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	YSModuleRegistrations::collect();
};
$b5_rejected = static function ( ?array $mod, string $section, string $item ): string {
	foreach ( (array) ( $mod['rejected'] ?? [] ) as $row ) {
		if ( $section === $row['section'] && $item === $row['item'] ) {
			return (string) $row['reason'];
		}
	}
	return '';
};
$b5_errors_of = static function ( string $slug, string $code ): array {
	$out = [];
	foreach ( YSModuleRegistrations::errors() as $row ) {
		if ( $slug === $row['slug'] && $code === $row['code'] ) {
			$out[] = (string) $row['message'];
		}
	}
	return $out;
};
// 用字面字串（不用新常數）：舊版沒有這個常數時照樣能跑出 FAIL，不會中斷。
$b5_cache_rows = static function () use ( $wpdb, $b5_a_slug ): array {
	$t = YSCacheStore::table();
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT cache_key, cache_value FROM {$t} WHERE cache_key LIKE %s ORDER BY cache_key", $wpdb->esc_like( 'module_class_prefix:' . $b5_a_slug . ':' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB
};
$b5_cp     = static fn( ?array $mod ): array => is_array( $mod ) ? (array) ( $mod['class_prefixes'] ?? [] ) : [];
$b5_codes  = static fn( array $rows ): array => array_values( array_unique( array_map( static fn( $r ) => (string) ( $r['code'] ?? '' ), $rows ) ) );
$b5_markup = static fn( string $classes ): string => '<!-- wp:greenshift-blocks/element {"id":"gsbp-b5a0001","localId":"gsbp-b5a0001","className":"' . $classes . '"} --><div class="' . $classes . '"></div><!-- /wp:greenshift-blocks/element -->';
$b5_verify = static function ( bool $on ): void {
	YSModuleRegistrations::verify_class_prefixes( $on );
};

try {
	$b5_made = $b5_put( $b5_a_file, $b5_a_source )
		&& $b5_put( $b5_b_file, $b5_b_source )
		&& $b5_put( $b5_a_css, $b5_a_css_full . "\n" )
		&& $b5_put( $b5_a_dir . '/vendor/lib/v.css', ".ysmcp03sq-vendor{margin:0}\n" )
		&& $b5_put( $b5_a_dir . '/node_modules/pkg/n.css', ".ysmcp03sq-node{margin:0}\n" )
		&& $b5_put( $b5_b_dir . '/assets/two.css', ".ysmcp03sw-box{margin:0}\n" )
		&& $b5_put( $b5_c_dir . '/' . $b5_c_slug . '.php', "<?php\n// ysmcp03 自我測試的撞用外掛（tests/selftest-030b5.php 建立、結束時刪除；沒有外掛標頭、不載入）。\n" )
		&& $b5_put( $b5_c_css, "/* 撞用 */\n.wrap .ysmcp03sy-thing:hover{margin:0}\n" )
		&& $b5_put( $b5_c_dir . '/vendor/lib/lib.css', ".ysmcp03sy-vendor{margin:0}\n" )
		&& $b5_put( $b5_c_dir . '/node_modules/pkg/n.css', ".ysmcp03sx-hero{margin:0}\n" );
	if ( ! $b5_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	add_filter( 'option_active_plugins', $b5_clash_on, 99 );
	// B 先載入：B 的回呼先掛，先註冊。
	require_once $b5_b_file;
	require_once $b5_a_file;
	$b5_reload( $b5_a_args, $b5_b_args );
	$b5_a  = YSModuleRegistrations::module( $b5_a_slug );
	$b5_b  = YSModuleRegistrations::module( $b5_b_slug );
	$b5_ap = $b5_cp( $b5_a );
	$b5_sc = is_array( $b5_a ) ? (array) ( $b5_a['style_classes'] ?? [] ) : [];

	// ═══════════════ 1. 收件核對 ═══════════════
	$b5_check(
		'[1] 前提：兩個暫時模組都收下、在模組清單（active）；撞用外掛在這個程序裡算啟用中',
		true === ( $GLOBALS['ysmcp03_b5_a_result'] ?? null ) && true === ( $GLOBALS['ysmcp03_b5_b_result'] ?? null ) && is_array( $b5_a ) && is_array( $b5_b )
			&& 'active' === $b5_a['status'] && 'active' === $b5_b['status'] && in_array( $b5_c_base, (array) get_option( 'active_plugins', [] ), true ),
		$b5_json( [ $GLOBALS['ysmcp03_b5_a_result'] ?? null, $GLOBALS['ysmcp03_b5_b_result'] ?? null, $b5_a['status'] ?? null, YSModuleRegistrations::errors() ] )
	);
	$b5_check(
		'[1] class_prefixes 是認得的鍵（不記 unknown_key）、在 KEYS 裡、上限 5',
		[] === $b5_errors_of( $b5_a_slug, 'unknown_key' ) && [] === $b5_errors_of( $b5_b_slug, 'unknown_key' ) && in_array( 'class_prefixes', YSModuleRegistrations::KEYS, true )
			&& 5 === ( YSModuleRegistrations::LIMITS['class_prefixes'] ?? null ),
		$b5_json( YSModuleRegistrations::errors() )
	);
	$b5_check(
		'[1] B 先註冊：ysmcp03sw- 通過（自己的 .css 有 1 個類別），style_classes 的 ysmcp03sw-box 收下',
		[ 'ysmcp03sw-' ] === array_keys( $b5_cp( $b5_b ) ) && 1 === (int) ( $b5_cp( $b5_b )['ysmcp03sw-']['classes'] ?? 0 ) && isset( $b5_b['style_classes']['ysmcp03sw-box'] ),
		$b5_json( [ $b5_cp( $b5_b ), $b5_b['rejected'] ?? null ] )
	);
	$b5_check(
		'[1] A：只有 ysmcp03sx- 通過；類別數 3、例子排序；別人的 node_modules 有 .ysmcp03sx-hero 不算撞用',
		[ 'ysmcp03sx-' ] === array_keys( $b5_ap ) && 3 === (int) ( $b5_ap['ysmcp03sx-']['classes'] ?? 0 )
			&& [ 'ysmcp03sx-card', 'ysmcp03sx-hero', 'ysmcp03sx-hero--dark' ] === ( $b5_ap['ysmcp03sx-']['sample'] ?? null ) && is_bool( $b5_ap['ysmcp03sx-']['partial'] ?? null ),
		$b5_json( [ $b5_ap, $b5_a['rejected'] ?? null ] )
	);
	$b5_sy = $b5_rejected( $b5_a, 'class_prefixes', 'ysmcp03sy-' );
	$b5_check(
		'[1] 別人的 .css 有用到拒收，寫明撞到誰（外掛 ysmcp03-b5-clash、assets/clash.css、.ysmcp03sy-thing）；別人的 vendor 不算第二個檔',
		false !== strpos( $b5_sy, '外掛 ysmcp03-b5-clash' ) && false !== strpos( $b5_sy, 'assets/clash.css' ) && false !== strpos( $b5_sy, '.ysmcp03sy-thing' ) && false === strpos( $b5_sy, 'vendor' ),
		$b5_sy
	);
	$b5_sw = $b5_rejected( $b5_a, 'class_prefixes', 'ysmcp03sw-' );
	$b5_check( '[1] 先註冊的模組已宣告拒收（寫明是 ysmcp03-b5-two）', false !== strpos( $b5_sw, '已經由模組「ysmcp03-b5-two」宣告' ), $b5_sw );
	$b5_sq = $b5_rejected( $b5_a, 'class_prefixes', 'ysmcp03sq-' );
	$b5_check( '[1] 自己的 .css 沒有拒收（只在註解、字串、url()、vendor、node_modules 裡的不算）', false !== strpos( $b5_sq, '找不到用這個前綴的類別選擇器' ), $b5_sq );
	$b5_own = $b5_rejected( $b5_a, 'class_prefixes', 'ysmcp03b5-' );
	$b5_check( '[1] 跟自己的樣式前綴（宣告的前綴 ysmcp03b5 推出來的 ysmcp03b5-）相同拒收', false !== strpos( $b5_own, '已經是這個模組的樣式前綴' ), $b5_own );

	// ═══════════════ 2. 通過後 style_classes 可以用 ═══════════════
	$b5_check(
		'[2] style_classes：用類別前綴的類別與修飾類別收下（ysmcp03sx-hero、--dark；身分前綴類別的修飾 ysmcp03sx-card）；身分前綴、宣告的前綴照收',
		isset( $b5_sc['ysmcp03sx-hero'], $b5_sc['ysmcp03-b5-mod-card'], $b5_sc['ysmcp03b5-title'] ) && [ 'ysmcp03sx-hero--dark' ] === ( $b5_sc['ysmcp03sx-hero']['modifiers'] ?? null )
			&& [ 'ysmcp03sx-card' ] === ( $b5_sc['ysmcp03-b5-mod-card']['modifiers'] ?? null ) && [] === $b5_errors_of( $b5_a_slug, 'css_missing' ),
		$b5_json( [ array_keys( $b5_sc ), $b5_a['rejected'] ?? null, $b5_errors_of( $b5_a_slug, 'css_missing' ) ] )
	);
	$b5_ny = $b5_rejected( $b5_a, 'style_classes', 'ysmcp03sy-thing' );
	$b5_nw = $b5_rejected( $b5_a, 'style_classes', 'ysmcp03sw-box' );
	$b5_check(
		'[2] 沒採用的類別前綴開頭的類別拒收（ysmcp03sy-thing、ysmcp03sw-box），原因列出身分前綴與採用的類別前綴',
		! isset( $b5_sc['ysmcp03sy-thing'], $b5_sc['ysmcp03sw-box'] ) && false !== strpos( $b5_ny, '不是這個模組的前綴' ) && false !== strpos( $b5_ny, 'ysmcp03sx-' )
			&& false !== strpos( $b5_ny, 'ysmcp03-b5-mod-' ) && '' !== $b5_nw,
		$b5_json( [ $b5_ny, $b5_nw ] )
	);
	if ( $b5_gs ) {
		$b5_try(
			'[2] classes-list：module=ysmcp03-b5-mod 列出類別前綴的類別（含修飾類別），不列拒收的',
			static function () use ( $b5_json ) {
				$res   = YSGsReadTools::classes_list( [ 'module' => 'ysmcp03-b5-mod', 'per_page' => 100 ] );
				$items = [];
				foreach ( (array) ( $res['items'] ?? [] ) as $item ) {
					$items[ (string) $item['value'] ] = $item;
				}
				$ok = isset( $items['ysmcp03sx-hero'], $items['ysmcp03-b5-mod-card'], $items['ysmcp03b5-title'] ) && ! isset( $items['ysmcp03sy-thing'], $items['ysmcp03sw-box'] )
					&& [ 'ysmcp03sx-hero--dark' ] === ( $items['ysmcp03sx-hero']['modifiers'] ?? null ) && 'module' === ( $items['ysmcp03sx-hero']['source'] ?? '' );
				return $ok ? true : $b5_json( array_keys( $items ) );
			}
		);
		$b5_try(
			'[2] markup-validate：類別前綴的類別與修飾類別、B 的 ysmcp03sw-box 不報 unknown_class；沒採用的 ysmcp03sy-thing 照報',
			static function () use ( $b5_markup, $b5_codes, $b5_json ) {
				$good = YSGsReadTools::markup_validate( [ 'markup' => $b5_markup( 'ysmcp03sx-hero ysmcp03sx-hero--dark ysmcp03sx-card ysmcp03sw-box' ) ] );
				$bad  = YSGsReadTools::markup_validate( [ 'markup' => $b5_markup( 'ysmcp03sx-hero ysmcp03sy-thing' ) ] );
				$hit  = array_values( array_filter( (array) ( $bad['warnings'] ?? [] ), static fn( $w ) => 'unknown_class' === ( $w['code'] ?? '' ) ) );
				$ok   = is_array( $good ) && true === $good['ok'] && ! in_array( 'unknown_class', $b5_codes( (array) $good['warnings'] ), true )
					&& 1 === count( $hit ) && false !== strpos( (string) $hit[0]['message'], 'ysmcp03sy-thing' );
				return $ok ? true : $b5_json( [ $good, $hit ] );
			}
		);
	} else {
		$b5_skipped( '[2] classes-list、markup-validate', 'GreenShift 沒載入' );
	}

	// ═══════════════ 3. 快取（第一段：存在哪裡）═══════════════
	$b5_try(
		'[3] 掃描結果存在 YSCacheStore（module_class_prefix:ysmcp03-b5-mod:…，值有 32 字指紋與撞用紀錄），沒有新增 wp_options 列',
		static function () use ( $b5_cache_rows, $wpdb, $b5_json ) {
			$rows  = $b5_cache_rows();
			$value = 1 === count( $rows ) ? json_decode( (string) $rows[0]['cache_value'], true ) : null;
			$opts  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%module\\_class\\_prefix%'" ); // phpcs:ignore WordPress.DB
			$ok    = is_array( $value ) && true === ( $value['checked'] ?? null ) && preg_match( '/^[0-9a-f]{32}$/', (string) ( $value['fingerprint'] ?? '' ) )
				&& 3 === (int) ( $value['own']['ysmcp03sx-']['count'] ?? 0 ) && '外掛 ysmcp03-b5-clash' === ( $value['others']['ysmcp03sy-'][0]['who'] ?? '' ) && 0 === $opts
				&& (int) ( $value['roots'] ?? 0 ) >= 1 && (int) ( $value['other_files'] ?? 0 ) >= 1;
			return $ok ? true : $b5_json( [ array_column( $rows, 'cache_key' ), is_array( $value ) ? array_diff_key( $value, [ 'own' => 1 ] ) : $value, $opts ] );
		}
	);

	// ═══════════════ 4. 後台「模組註冊」═══════════════
	$b5_try(
		'[4] 後台：明細列出類別前綴（通過的類別數與例子、拒收原因寫明撞到誰）；鍵說明表有 class_prefixes；明細表有 ys-mcp-reg-table',
		static function () use ( $b5_json ) {
			ob_start();
			YSAdminMenu::include_template( 'admin/modules.php', YSModuleRegistrations::admin_data() );
			$html = (string) ob_get_clean();
			$need = [
				'<td>類別前綴</td>',
				'<code>ysmcp03sx-</code>',
				'通過：模組的 .css 有 3 個這個開頭的類別（例 ysmcp03sx-card、ysmcp03sx-hero、ysmcp03sx-hero--dark）',
				'style_classes 可以用這個開頭',
				'<code>ysmcp03sy-</code>',
				'外掛 ysmcp03-b5-clash（assets/clash.css 的 .ysmcp03sy-thing）',
				'已經由模組「ysmcp03-b5-two」宣告',
				'<code class="ys-mcp-code-wrap">class_prefixes</code>',
				'ys-mcp-reg-table',
				'<td>樣式類別</td>',
			];
			$lost = array_values( array_filter( $need, static fn( string $s ): bool => false === strpos( $html, $s ) ) );
			if ( 2 > substr_count( $html, 'ysca-table ys-admin-table--compact ys-mcp-reg-table' ) ) {
				$lost[] = '兩張明細表都要有 ys-mcp-reg-table';
			}
			if ( [] === $lost ) {
				return true;
			}
			$at = mb_strpos( $html, 'ysmcp03sx-' );
			return '缺：' . implode( ' | ', $lost ) . ' 片段：' . ( false === $at ? '（找不到）' : mb_substr( $html, max( 0, $at - 200 ), 600 ) );
		}
	);
	$b5_try(
		'[4] admin_data() 打開指紋比對、結束後還原成關閉',
		static function () {
			YSModuleRegistrations::admin_data();
			return false === YSModuleRegistrations::verify_class_prefixes( false ) ? true : '結束後還是打開';
		}
	);
	$b5_try(
		'[4] ys-mcp-admin.css：模組註冊明細第一欄（項目）不折行',
		static function () {
			$css = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'assets/css/ys-mcp-admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			return preg_match( '/\.ys-mcp-reg-table\s+td:first-child\s*\{[^}]*white-space:\s*nowrap/', $css ) ? true : '找不到 .ys-mcp-reg-table td:first-child { white-space: nowrap }';
		}
	);

	// ═══════════════ 3 續：簽章與指紋 ═══════════════
	$b5_try(
		'[3] 一般請求只看簽章：拿掉自己 .css 的 sx- 類別後照用快取（sx- 仍通過）；打開 verify 才比指紋、重掃，sx- 改成拒收，ysmcp03sx-hero 跟著拒收',
		static function () use ( $b5_a_slug, $b5_a_css, $b5_a_css_no_sx, $b5_put, $b5_cp, $b5_rejected, $b5_cache_rows, $b5_verify, $b5_json ) {
			if ( ! $b5_put( $b5_a_css, $b5_a_css_no_sx . "\n" ) ) {
				return '改不了 .css 檔';
			}
			YSModuleRegistrations::reset();
			$cached = $b5_cp( YSModuleRegistrations::module( $b5_a_slug ) );
			$b5_verify( true );
			YSModuleRegistrations::reset();
			$mod   = YSModuleRegistrations::module( $b5_a_slug );
			$fresh = $b5_cp( $mod );
			$b5_verify( false );
			$why  = $b5_rejected( $mod, 'class_prefixes', 'ysmcp03sx-' );
			$ok   = [ 'ysmcp03sx-' ] === array_keys( $cached ) && [] === $fresh && false !== strpos( $why, '找不到' )
				&& ! isset( $mod['style_classes']['ysmcp03sx-hero'] ) && '' !== $b5_rejected( $mod, 'style_classes', 'ysmcp03sx-hero' ) && 1 === count( $b5_cache_rows() );
			return $ok ? true : $b5_json( [ $cached, $fresh, $why, count( $b5_cache_rows() ) ] );
		}
	);
	$b5_try(
		'[3] 撞用的外掛拿掉 .css（只剩 vendor）：不打開 verify 照用快取；打開 verify 就重掃，sx- 與 sy- 都通過、ysmcp03sy-thing 改成收下',
		static function () use ( $b5_a_slug, $b5_a_css, $b5_a_css_full, $b5_c_css, $b5_put, $b5_cp, $b5_verify, $b5_json ) {
			if ( ! $b5_put( $b5_a_css, $b5_a_css_full . "\n" ) || ! unlink( $b5_c_css ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				return '改不了 .css 檔';
			}
			YSModuleRegistrations::reset();
			$cached = $b5_cp( YSModuleRegistrations::module( $b5_a_slug ) );
			$b5_verify( true );
			YSModuleRegistrations::reset();
			$mod   = YSModuleRegistrations::module( $b5_a_slug );
			$fresh = $b5_cp( $mod );
			$b5_verify( false );
			$keys = array_keys( $fresh );
			sort( $keys );
			$ok = [] === $cached && [ 'ysmcp03sx-', 'ysmcp03sy-' ] === $keys && isset( $mod['style_classes']['ysmcp03sy-thing'], $mod['style_classes']['ysmcp03sx-hero'] );
			return $ok ? true : $b5_json( [ $cached, $fresh, $mod['rejected'] ?? null ] );
		}
	);
	$b5_try(
		'[3] 主檔修改時間變了換鍵（不打開 verify 也重掃，快取表多一列）',
		static function () use ( $b5_a_slug, $b5_a_file, $b5_cp, $b5_cache_rows, $b5_json ) {
			$rows1 = count( $b5_cache_rows() );
			touch( $b5_a_file, (int) filemtime( $b5_a_file ) + 10 );
			clearstatcache();
			YSModuleRegistrations::reset();
			$keys  = array_keys( $b5_cp( YSModuleRegistrations::module( $b5_a_slug ) ) );
			$rows2 = count( $b5_cache_rows() );
			sort( $keys );
			return 1 === $rows1 && 2 === $rows2 && [ 'ysmcp03sx-', 'ysmcp03sy-' ] === $keys ? true : $b5_json( [ $rows1, $rows2, $keys ] );
		}
	);

	// ═══════════════ 1 續：格式、個數、不是陣列 ═══════════════
	$b5_reload(
		[
			'contract'       => 1,
			'class_prefixes' => [ 42, 'Ab-', 'ysmcp03', 'ysmcp03-x-', 'c-', 'a' . str_repeat( 'b', 31 ) . '-', 'ysmcp03sx-', 'ysmcp03sx-' ],
		],
		[ 'contract' => 1 ]
	);
	$b5_fm = YSModuleRegistrations::module( $b5_a_slug );
	$b5_bad = [];
	foreach ( [ 'Ab-', 'ysmcp03', 'ysmcp03-x-', 'c-', 'a' . str_repeat( 'b', 31 ) . '-' ] as $b5_v ) {
		if ( false === strpos( $b5_rejected( $b5_fm, 'class_prefixes', $b5_v ), '格式不對' ) ) {
			$b5_bad[] = $b5_v . '=' . $b5_rejected( $b5_fm, 'class_prefixes', $b5_v );
		}
	}
	$b5_check(
		'[1] 格式不對拒收：大寫、沒有連字號、中間有連字號、只有 1 字、超過 31 字；不是字串的拒收',
		[] === $b5_bad && false !== strpos( $b5_rejected( $b5_fm, 'class_prefixes', '42' ), '要是字串' ),
		$b5_json( [ $b5_bad, $b5_fm['rejected'] ?? null ] )
	);
	$b5_check(
		'[1] 最多 5 個（拒收的也算，重複只算一次）：第 6 個拒收、沒有採用',
		[] === $b5_cp( $b5_fm ) && false !== strpos( $b5_rejected( $b5_fm, 'class_prefixes', 'ysmcp03sx-' ), '超過 5 個' ) && true === ( $GLOBALS['ysmcp03_b5_a_result'] ?? null ),
		$b5_json( $b5_fm['rejected'] ?? null )
	);
	$b5_try(
		'[1] 長度邊界：31 字（加連字號共 32 字）可以、2 字可以',
		static function () {
			$long = YSModuleRegistrations::class_prefix_problem( 'a' . str_repeat( 'b', 30 ) . '-' );
			$two  = YSModuleRegistrations::class_prefix_problem( 'ab-' );
			return '' === $long && '' === $two ? true : $long . ' | ' . $two;
		}
	);
	$b5_reload( [ 'contract' => 1, 'class_prefixes' => 'ysmcp03sx-' ], [ 'contract' => 1 ] );
	$b5_na = YSModuleRegistrations::module( $b5_a_slug );
	$b5_check(
		'[1] 不是陣列的 class_prefixes：整個鍵拒收（item *），模組照收',
		is_array( $b5_na ) && [] === $b5_cp( $b5_na ) && '' !== $b5_rejected( $b5_na, 'class_prefixes', '*' ) && true === ( $GLOBALS['ysmcp03_b5_a_result'] ?? null ),
		$b5_json( $b5_na['rejected'] ?? null )
	);

	// ═══════════════ 1 續：保留開頭與工具類前綴 ═══════════════
	$b5_reload( [ 'contract' => 1, 'class_prefixes' => [ 'gs-', 'is-', 'ct-', 'mt-', 'fa-' ] ], [ 'contract' => 1 ] );
	$b5_rs = YSModuleRegistrations::module( $b5_a_slug );
	$b5_mt = $b5_rejected( $b5_rs, 'class_prefixes', 'mt-' );
	$b5_check(
		'[1] 經註冊：保留開頭 gs-、is-、ct- 與工具類 mt-、fa- 拒收；mt- 的原因寫 Bootstrap、fa- 寫 Font Awesome',
		[] === $b5_cp( $b5_rs ) && false !== strpos( $b5_rejected( $b5_rs, 'class_prefixes', 'gs-' ), '保留的開頭' ) && false !== strpos( $b5_rejected( $b5_rs, 'class_prefixes', 'is-' ), '保留的開頭' )
			&& false !== strpos( $b5_rejected( $b5_rs, 'class_prefixes', 'ct-' ), '保留的開頭' ) && false !== strpos( $b5_mt, 'Bootstrap' ) && false !== strpos( $b5_mt, '工具類' )
			&& false !== strpos( $b5_rejected( $b5_rs, 'class_prefixes', 'fa-' ), 'Font Awesome' ),
		$b5_json( $b5_rs['rejected'] ?? null )
	);
	$b5_try(
		'[1] class_prefix_problem()：其他保留開頭（gspbx-、alignx-、wp-、has-）與工具類（col-、text-、btn-、bg-、dashicons-、bi-、ys-）都拒收；ys- 的建議寫 ys-acme-；一般前綴可以',
		static function () use ( $b5_json ) {
			$bad = [];
			foreach ( [ 'gspbx-', 'alignx-', 'wp-', 'has-' ] as $v ) {
				if ( false === strpos( YSModuleRegistrations::class_prefix_problem( $v ), '保留的開頭' ) ) {
					$bad[] = $v;
				}
			}
			foreach ( [ 'col-', 'text-', 'btn-', 'bg-', 'dashicons-', 'bi-', 'ys-' ] as $v ) {
				if ( false === strpos( YSModuleRegistrations::class_prefix_problem( $v ), '的前綴，站上的主題或外掛很可能也在用' ) ) {
					$bad[] = $v;
				}
			}
			$ys = YSModuleRegistrations::class_prefix_problem( 'ys-' );
			if ( false === strpos( $ys, 'ys-acme-' ) || false !== strpos( $ys, 'ys-ys-' ) ) {
				$bad[] = 'ys- 的建議：' . $ys;
			}
			foreach ( [ 'ab-', 'ysmcp03sx-', 'mtx-', 'cols2-' ] as $v ) {
				if ( '' !== YSModuleRegistrations::class_prefix_problem( $v ) ) {
					$bad[] = $v . ' 應該可以';
				}
			}
			$utility = YSModuleRegistrations::CLASS_PREFIX_UTILITY;
			$all     = array_merge( ...array_values( $utility ) );
			if ( ! in_array( 'mt', $all, true ) || ! in_array( 'fa', $all, true ) || count( $all ) !== count( array_unique( $all ) ) ) {
				$bad[] = '工具類清單要有 mt、fa、不能重複';
			}
			return [] === $bad ? true : $b5_json( $bad );
		}
	);

	// ═══════════════ 1 續：重疊、mu-plugins、佈景 ═══════════════
	$b5_mu_made = '' !== $b5_mu_dir && $b5_put( $b5_mu_dir . '/assets/mu.css', ".ysmcp03sm-a{margin:0}\n" );
	if ( ! $b5_put( $b5_t_dir . '/assets/t.css', ".ysmcp03st-a{margin:0}\n" ) ) {
		throw new \RuntimeException( '建不了暫時佈景資料夾' );
	}
	add_filter( 'stylesheet_directory', $b5_theme_dir, 99 );
	$b5_reload( [ 'contract' => 1, 'class_prefixes' => [ 'ysmcp03sx-', 'ysmcp03sm-', 'ysmcp03st-', 'ysmcp03-' ] ], $b5_b_args );
	$b5_r5 = YSModuleRegistrations::module( $b5_a_slug );
	remove_filter( 'stylesheet_directory', $b5_theme_dir, 99 );
	$b5_ov = $b5_rejected( $b5_r5, 'class_prefixes', 'ysmcp03-' );
	$b5_st = $b5_rejected( $b5_r5, 'class_prefixes', 'ysmcp03st-' );
	$b5_check(
		'[1] 跟別的模組的身分樣式前綴重疊拒收（ysmcp03- 是 ysmcp03-b5-two- 的開頭）；sx- 照樣通過',
		false !== strpos( $b5_ov, '重疊' ) && false !== strpos( $b5_ov, '樣式前綴' ) && isset( $b5_cp( $b5_r5 )['ysmcp03sx-'] ),
		$b5_json( [ $b5_ov, $b5_cp( $b5_r5 ) ] )
	);
	$b5_check(
		'[1] 目前佈景的 .css 有用到拒收（寫明「佈景 …」、assets/t.css、.ysmcp03st-a）',
		false !== strpos( $b5_st, '佈景 ' ) && false !== strpos( $b5_st, 'assets/t.css' ) && false !== strpos( $b5_st, '.ysmcp03st-a' ),
		$b5_st
	);
	if ( $b5_mu_made ) {
		$b5_sm = $b5_rejected( $b5_r5, 'class_prefixes', 'ysmcp03sm-' );
		$b5_check( '[1] mu-plugins 子資料夾的 .css 有用到拒收（寫明 mu-plugin ysmcp03-b5-mu）', false !== strpos( $b5_sm, 'mu-plugin ysmcp03-b5-mu' ) && false !== strpos( $b5_sm, '.ysmcp03sm-a' ), $b5_sm );
	} else {
		$b5_skipped( '[1] mu-plugins 子資料夾撞用', '站上沒有 mu-plugins 資料夾（不另外建）' );
	}

	// ═══════════════ 5. SKILLS 來源欄 ═══════════════
	$b5_try(
		'[5] SKILLS 來源欄：只顯示該層根資料夾後面的相對路徑（子站資料夾優先），title 是完整路徑；範例區一樣；不在任何根資料夾下的照原樣',
		static function () {
			$folder = static fn( string $layer, string $label ): array => [
				'id'       => $layer . ':' . $label,
				'layer'    => $layer,
				'label'    => $label,
				'module'   => '',
				'exists'   => true,
				'files'    => 1,
				'bytes'    => 100,
				'skills'   => 1,
				'examples' => 0,
				'errors'   => 0,
			];
			$skill  = static fn( string $layer, string $name, string $source ): array => [
				'name'        => $name,
				'description' => '說明',
				'layer'       => $layer,
				'source'      => $source,
				'applies_to'  => [],
				'shadowed'    => false,
			];
			$data   = [
				'folders'  => [
					$folder( 'site', 'wp-content/ys-mcp-skills' ),
					$folder( 'site', 'wp-content/ys-mcp-skills/sites/3' ),
					$folder( 'module', 'plugins/ysmcp03-b5-mod/ys-mcp-skills' ),
					$folder( 'shared', 'ys-mcp/guides' ),
				],
				'skills'   => [
					$skill( 'site', 'ysmcp03-site', 'wp-content/ys-mcp-skills/ysmcp03-site.md' ),
					$skill( 'site', 'ysmcp03-sub', 'wp-content/ys-mcp-skills/sites/3/ysmcp03-sub.md' ),
					$skill( 'module', 'ysmcp03-rules', 'plugins/ysmcp03-b5-mod/ys-mcp-skills/ysmcp03-rules.md' ),
					$skill( 'module', 'ysmcp03-deep', 'plugins/ysmcp03-b5-mod/ys-mcp-skills/sub/ysmcp03-deep.md' ),
					$skill( 'module', 'ysmcp03-esc', 'plugins/ysmcp03-b5-mod/ys-mcp-skills/ysmcp03-<x>&.md' ),
					$skill( 'shared', 'ysmcp03-guide', 'ys-mcp/guides/ysmcp03-guide.md' ),
					$skill( 'module', 'ysmcp03-other', 'other/ysmcp03-other.md' ),
				],
				'examples' => [
					[
						'block'       => 'greenshift-blocks/element',
						'title'       => '範例',
						'description' => '',
						'kind'        => 'hero',
						'layer'       => 'module',
						'source'      => 'plugins/ysmcp03-b5-mod/ys-mcp-skills/examples/hero.json',
					],
				],
				'errors'   => [],
			];
			ob_start();
			YSAdminMenu::include_template( 'admin/skills.php', $data );
			$html = (string) ob_get_clean();
			$need = [
				'<code class="ys-mcp-code-path" title="wp-content/ys-mcp-skills/ysmcp03-site.md">ysmcp03-site.md</code>',
				'<code class="ys-mcp-code-path" title="wp-content/ys-mcp-skills/sites/3/ysmcp03-sub.md">ysmcp03-sub.md</code>',
				'<code class="ys-mcp-code-path" title="plugins/ysmcp03-b5-mod/ys-mcp-skills/ysmcp03-rules.md">ysmcp03-rules.md</code>',
				'<code class="ys-mcp-code-path" title="plugins/ysmcp03-b5-mod/ys-mcp-skills/sub/ysmcp03-deep.md">sub/<wbr>ysmcp03-deep.md</code>',
				'<code class="ys-mcp-code-path" title="plugins/ysmcp03-b5-mod/ys-mcp-skills/ysmcp03-&lt;x&gt;&amp;.md">ysmcp03-&lt;x&gt;&amp;.md</code>',
				'<code class="ys-mcp-code-path" title="ys-mcp/guides/ysmcp03-guide.md">ysmcp03-guide.md</code>',
				'<code class="ys-mcp-code-path" title="other/ysmcp03-other.md">other/<wbr>ysmcp03-other.md</code>',
				'<code class="ys-mcp-code-path" title="plugins/ysmcp03-b5-mod/ys-mcp-skills/examples/hero.json">examples/<wbr>hero.json</code>',
			];
			$lost = array_values( array_filter( $need, static fn( string $s ): bool => false === strpos( $html, $s ) ) );
			// 三層各一張 skills 表＋範例表：4 個「來源」欄標題，都不再帶 ys-mcp-col-path（42% 欄寬）。
			// 0.3.0-beta.6 起站台層與模組層的來源標題帶 ys-mcp-col-source（selftest-030b6 [9] 核），共用層與範例表照舊不帶 class。
			if ( false !== strpos( $html, 'ys-mcp-col-path' ) || 2 !== substr_count( $html, '<th scope="col">來源</th>' ) || 2 !== substr_count( $html, '<th scope="col" class="ys-mcp-col-source">來源</th>' ) || 4 !== substr_count( $html, '>來源</th>' ) ) {
				$lost[] = '來源欄標題要是 4 個、都不帶 ys-mcp-col-path（42% 欄寬）：' . substr_count( $html, '>來源</th>' ) . '／' . substr_count( $html, 'ys-mcp-col-path' );
			}
			// 三張 skills 表的「說明」「適用」標題帶欄寬 class（說明拿多數寬度、適用設上限）；範例表的「標題」不帶。
			if ( 3 !== substr_count( $html, '<th scope="col" class="ys-mcp-col-desc">說明</th>' ) || 3 !== substr_count( $html, '<th scope="col" class="ys-mcp-nowrap ys-mcp-col-applies">適用</th>' ) || 3 !== substr_count( $html, 'ys-mcp-col-desc' ) ) {
				$lost[] = '三張 skills 表的說明、適用標題要帶 ys-mcp-col-desc、ys-mcp-col-applies：' . substr_count( $html, 'ys-mcp-col-desc' ) . '／' . substr_count( $html, 'ys-mcp-col-applies' );
			}
			if ( [] === $lost ) {
				return true;
			}
			$at = mb_strpos( $html, 'ysmcp03-rules' );
			return '缺：' . implode( ' | ', $lost ) . ' 片段：' . ( false === $at ? '（找不到）' : mb_substr( $html, max( 0, $at - 100 ), 600 ) );
		}
	);
	$b5_try(
		'[5] SKILLS 頁用站上真的資料：每一列來源的 title 是完整路徑',
		static function () use ( $b5_json ) {
			$data = YSSkillRepository::admin_data();
			ob_start();
			YSAdminMenu::include_template( 'admin/skills.php', $data );
			$html = (string) ob_get_clean();
			$lost = [];
			foreach ( array_merge( (array) ( $data['skills'] ?? [] ), (array) ( $data['examples'] ?? [] ) ) as $row ) {
				if ( false === strpos( $html, 'title="' . esc_attr( (string) $row['source'] ) . '"' ) ) {
					$lost[] = (string) $row['source'];
				}
			}
			return [] !== (array) ( $data['skills'] ?? [] ) && [] === $lost ? true : $b5_json( [ count( (array) ( $data['skills'] ?? [] ) ), $lost ] );
		}
	);
	$b5_try(
		'[5] ys-mcp-admin.css：來源欄拿掉 42% 欄寬；skills 表說明欄、適用欄有欄寬規則（0.3.0-beta.6 起的數值由 selftest-030b6 [9] 核）',
		static function () {
			$css  = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'assets/css/ys-mcp-admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$lost = [];
			if ( false !== strpos( $css, '42%' ) ) {
				$lost[] = '還有 42%';
			}
			if ( ! preg_match( '/\.ys-mcp-col-desc\s*\{[^}]*width:\s*[0-9.]+%/', $css ) ) {
				$lost[] = '找不到 .ys-mcp-col-desc { width: …% }';
			}
			if ( ! preg_match( '/\.ys-mcp-col-applies\s*\{[^}]*width:/', $css ) ) {
				$lost[] = '找不到 .ys-mcp-col-applies { width: … }';
			}
			return [] === $lost ? true : implode( '；', $lost );
		}
	);

	// ═══════════════ 6. per_page ═══════════════
	$b5_try(
		'[6] greenshift-classes-list 的 per_page：說明寫的預設值與 schema 的 maximum 跟 classes_list() 一致',
		static function () use ( $b5_json ) {
			$abilities = ( new YSGreenShiftPack() )->abilities();
			$schema    = (array) ( $abilities['classes-list']['input_schema']['properties']['per_page'] ?? [] );
			$desc      = (string) ( $schema['description'] ?? '' );
			$default   = preg_match( '/預設\s*(\d+)/u', $desc, $m ) ? (int) $m[1] : -1;
			$most      = preg_match( '/最多\s*(\d+)/u', $desc, $n ) ? (int) $n[1] : -1;
			$got       = (int) ( YSGsReadTools::classes_list( [] )['per_page'] ?? -2 );
			$cap       = (int) ( YSGsReadTools::classes_list( [ 'per_page' => 100000 ] )['per_page'] ?? -2 );
			return $default === $got && $most === $cap && $cap === (int) ( $schema['maximum'] ?? -3 ) ? true : $b5_json( [ $desc, $got, $cap, $schema['maximum'] ?? null ] );
		}
	);
} catch ( \Throwable $e ) {
	$b5_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	remove_filter( 'option_active_plugins', $b5_clash_on, 99 );
	remove_filter( 'stylesheet_directory', $b5_theme_dir, 99 );
	if ( method_exists( YSModuleRegistrations::class, 'verify_class_prefixes' ) ) {
		YSModuleRegistrations::verify_class_prefixes( false );
	}
	$b5_rm = static function ( string $dir, string $base ) use ( &$b5_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$b5_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	foreach ( [ $b5_a_dir, $b5_b_dir, $b5_c_dir, $b5_t_dir ] as $b5_d ) {
		if ( 0 === strpos( basename( $b5_d ), 'ysmcp03-b5-' ) && dirname( $b5_d ) === WP_PLUGIN_DIR ) {
			$b5_rm( $b5_d, basename( $b5_d ) );
		}
	}
	if ( '' !== $b5_mu_dir && 'ysmcp03-b5-mu' === basename( $b5_mu_dir ) && dirname( $b5_mu_dir ) === $b5_mu_root ) {
		$b5_rm( $b5_mu_dir, 'ysmcp03-b5-mu' );
	}
	unset( $GLOBALS['ysmcp03_b5_a'], $GLOBALS['ysmcp03_b5_b'], $GLOBALS['ysmcp03_b5_a_result'], $GLOBALS['ysmcp03_b5_b_result'] );
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSContentModels::reset();
	// 快取表裡提到這幾個暫時模組的列（類別前綴、樣式 .css 檢查、模組掃描、識別字，會自己重建）：讀回鍵名再刪。
	$b5_cache      = YSCacheStore::table();
	$b5_cache_like = '%' . $wpdb->esc_like( 'ysmcp03-b5' ) . '%';
	$b5_cache_lik2 = '%' . $wpdb->esc_like( 'ysmcp03_b5' ) . '%';
	$b5_cache_lik3 = '%' . $wpdb->esc_like( 'ysmcp03b5' ) . '%';
	$b5_cache_sql  = "SELECT cache_key FROM {$b5_cache} WHERE cache_key LIKE %s OR cache_value LIKE %s OR cache_key LIKE %s OR cache_value LIKE %s OR cache_value LIKE %s";
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( $b5_cache_sql, $b5_cache_like, $b5_cache_like, $b5_cache_lik2, $b5_cache_lik2, $b5_cache_lik3 ) ) as $b5_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b5_cache, [ 'cache_key' => (string) $b5_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b5_left_cache = count( (array) $wpdb->get_col( $wpdb->prepare( $b5_cache_sql, $b5_cache_like, $b5_cache_like, $b5_cache_lik2, $b5_cache_lik2, $b5_cache_lik3 ) ) ); // phpcs:ignore WordPress.DB
	$b5_opt_after  = (array) $wpdb->get_col( $b5_opt_sql ); // phpcs:ignore WordPress.DB
	$b5_left_dirs  = array_values( array_filter( [ $b5_a_dir, $b5_b_dir, $b5_c_dir, $b5_t_dir, $b5_mu_dir ], static fn( string $d ): bool => '' !== $d && file_exists( $d ) ) );
	$b5_check(
		'清理：暫時資料夾（含 mu-plugins/ysmcp03-b5-mu）、快取表裡提到 ysmcp03-b5 的列都刪乾淨；active_plugins 沒有撞用外掛；wp_options 名稱提到 ys_mcp／ysmcp03 的列跟測前一樣',
		[] === $b5_left_dirs && 0 === $b5_left_cache && $b5_opt_names === $b5_opt_after && ! in_array( $b5_c_base, (array) get_option( 'active_plugins', [] ), true ),
		'dirs=' . $b5_json( $b5_left_dirs ) . " cache={$b5_left_cache} options=" . $b5_json( [ array_values( array_diff( $b5_opt_after, $b5_opt_names ) ), array_values( array_diff( $b5_opt_names, $b5_opt_after ) ) ] )
	);
}

echo "\n合計：{$b5_pass} 通過，{$b5_fail} 失敗，{$b5_skip} 略過\n";
if ( $b5_fail > 0 ) {
	exit( 1 );
}
