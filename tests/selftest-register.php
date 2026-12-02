<?php
/**
 * YS MCP 0.3.0-beta.1 自我測試：自建模組註冊點（ys_mcp_register）
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-register.php --user=<管理員>
 * 涵蓋：
 * 1 身分：呼叫者由 backtrace 判定（不信任自報）；代稱要等於外掛資料夾；內建產品、YS MCP 自己、看不出歸屬的、重複的、契約版本不對的一律不收。
 * 2 歸屬核對：只能宣告自己註冊的文章類型、自己前綴的 option 與資料表、自己命名空間而且執行回呼在自己資料夾的 ability；
 *   宣告別人的一律拒收、記錄原因。
 * 3 封鎖清單解不開：YSOptionGuard（核心、ys_mcp_、ys_cart_、金流物流…）、交易類型、YS MCP 自己的表與核心表、產品型外掛的前綴。
 * 4 只能更嚴：破壞性 ability 不能宣告免核准；秘密名稱的 option 不能宣告可改；宣告的個資欄位只加不減；註冊的 schema 只准改列出的鍵。
 * 5 宣告錯誤不壞：型別錯、例外、不認得的鍵 → 該項不採用、記錄錯誤，其他模組與工具照常。
 * 6 跟舊 filter 並存：ys_mcp_module_profile 同鍵以註冊為準、註冊模組的 open_post_types 只看註冊；ys_mcp_content_models 同代稱、同類型＋meta 註冊優先。
 * 7 產品清單內（或黑名單）的模組：有註冊就採用（產品排除拿掉、product 標記保留）；黑名單照樣擋。
 * 8 實際工具：module-list、module-options-get／module-option-patch（schema 範圍）、module-table-describe／query（欄位白名單、個資）、
 *   文章工具看得到開放的不公開類型、內容模型、ability 的預設模式與永遠核准、授權頁分組。
 * 9 後台資料：列出模組、宣告、拒收原因；不含主機絕對路徑。
 * 10 ability 註冊時機：wp_abilities_api_init 進行中（排在後面的外掛還沒註冊 ability）做的驗證不快取。
 * 11 sec030 安全審查修正：鍵值表秘密遮蔽看整列（白名單藏起鍵欄位、columns 只選值欄位）；個資表與鍵值表的判斷看整張表；
 *   last030：鍵欄位由欄名與表結構決定、不看格子內容（值長得像名稱也遮；非鍵值表不受格子內容影響）；
 *   宣告的前綴要是自己原始碼定義的識別字（別人的、核心 option 家族拒收；ys-product-builder 的 ys_pb 照收）；
 *   身分比完整 id（mu-plugin、單檔外掛跟外掛資料夾撞名 → slug_collision）；收集中問模組資訊不留快取；
 *   always 不看模組清單、核對沒過的原始 always 照樣生效；例外訊息不露主機路徑；符號連結裝的外掛認得出。
 * 12 last030 窄核修正：沒選的鍵欄位只抓前 65 字、開頭有空白時保守遮（A）；用沒選的欄位排序照真正的欄位值（B）；
 *   外掛資料夾只差大小寫 → 撞名（D）；file:// 與 UNC 路徑也換掉（E）；停用中的同一外掛副本不算別人的識別字（F）；
 *   後台頁快照認得符號連結裝的外掛（J）；符號連結裝的 mu-plugin（資料夾、根目錄檔案）與佈景認得出歸屬（K）。
 * 13 tail030：lower_case_table_names=1＋前綴有大寫時，註冊的資料表不會被判成不存在、module-table 工具對得到表（假的 wpdb、純函式）；
 *   代稱與 Text Domain 正規化後相同又被拒收時只記一筆。
 * 自建的東西一律帶 ysmcp03 前綴：wp-content/plugins/ysmcp03-regfx-a、-b（沒有外掛標頭的暫時檔，結束時刪掉）、
 * sec030 另建 wp-content/ysmcp03-regfx-real-c（真實資料夾）與外掛目錄的符號連結 ysmcp03-regfx-c、
 * 撞名用的暫時檔 mu-plugins/ysmcp03-regfx-b.php 與 plugins/ysmcp03-regfx-a.php（測完當下刪）、
 * last030 另建（測完當下刪）：大小寫變體資料夾 plugins/ysmcp03-REGFX-A、停用副本 plugins/ysmcp03-pb-copy（有 ys-product-builder 時）、
 * 真實資料夾 wp-content/ysmcp03-regfx-real-mu、-real-mu2、-real-theme 與符號連結 mu-plugins/ysmcp03-regfx-mu、mu-plugins/ysmcp03-regfx-mu2.php、
 * themes/ysmcp03-regfx-theme、
 * option ysmcp03_regfx_a_*、資料表 {prefix}ysmcp03_regfx_a_rows、_kv、_kv2、_kv3、_people（結束時讀回名稱確認後刪除）。文章類型與 ability 只存在這個程序。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleOptionTools;
use YangSheep\MCP\Tools\Modules\YSModulePii;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrar;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleTableTools;
use YangSheep\MCP\Tools\Modules\YSModuleTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

$rg_fail  = 0;
$rg_pass  = 0;
$rg_skip  = 0;
$rg_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$rg_fail, &$rg_pass ): void {
	if ( $ok ) {
		++$rg_pass;
		echo "PASS  {$label}\n";
	} else {
		++$rg_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 700 ) . ')' : '' ) . "\n";
	}
};
$rg_try = static function ( string $label, callable $fn ) use ( $rg_check ): void {
	try {
		$r = $fn();
		$rg_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$rg_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$rg_skipped = static function ( string $label, string $why ) use ( &$rg_skip ): void {
	++$rg_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$rg_why  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$rg_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : '（不是錯誤）';

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

// 先紅：還沒有註冊點的版本，這裡就整份 FAIL。
if ( ! class_exists( YSModuleRegistrations::class ) || ! class_exists( YSModuleRegistrar::class ) ) {
	$rg_check( '[0] 註冊點類別存在（YSModuleRegistrations、YSModuleRegistrar）', false, '這個版本還沒有 ys_mcp_register 註冊點' );
	echo "\n合計：{$rg_pass} 通過，{$rg_fail} 失敗，{$rg_skip} 略過\n";
	exit( 1 );
}

global $wpdb;

// ─── 暫時的模組檔（沒有外掛標頭；只 include 進這個程序）───
$rg_dirs = [
	'a' => WP_PLUGIN_DIR . '/ysmcp03-regfx-a',
	'b' => WP_PLUGIN_DIR . '/ysmcp03-regfx-b',
];
$rg_files = [
	'a' => $rg_dirs['a'] . '/ysmcp03-regfx-a.php',
	'b' => $rg_dirs['b'] . '/ysmcp03-regfx-b.php',
];
// sec030 另外建的：符號連結裝的模組 C（連結與真實資料夾）、撞名用的 mu-plugin 檔與單檔外掛檔。
$rg_sec_paths = [
	WP_PLUGIN_DIR . '/ysmcp03-regfx-c',
	WP_CONTENT_DIR . '/ysmcp03-regfx-real-c',
	( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/ysmcp03-regfx-b.php',
	WP_PLUGIN_DIR . '/ysmcp03-regfx-a.php',
];
// last030 另外建的（測完當下刪；這裡先確認上次沒留下）。
$rg_last_paths = [
	'case'      => WP_PLUGIN_DIR . '/ysmcp03-REGFX-A',
	'pb_copy'   => WP_PLUGIN_DIR . '/ysmcp03-pb-copy',
	'mu_link'   => ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/ysmcp03-regfx-mu',
	'mu_flink'  => ( defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins' ) . '/ysmcp03-regfx-mu2.php',
	'mu_real'   => WP_CONTENT_DIR . '/ysmcp03-regfx-real-mu',
	'mu_real2'  => WP_CONTENT_DIR . '/ysmcp03-regfx-real-mu2',
	'th_link'   => get_theme_root() . '/ysmcp03-regfx-theme',
	'th_real'   => WP_CONTENT_DIR . '/ysmcp03-regfx-real-theme',
];
$rg_sec_paths = array_merge( $rg_sec_paths, array_values( $rg_last_paths ) );
foreach ( array_merge( array_values( $rg_dirs ), $rg_sec_paths ) as $rg_dir ) {
	if ( file_exists( $rg_dir ) || is_link( $rg_dir ) ) {
		echo "FAIL  暫時檔或資料夾 " . basename( $rg_dir ) . " 已存在（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
$rg_source = [
	'a' => <<<'PHP'
<?php
/**
 * ysmcp03 自我測試的暫時模組 A（tests/selftest-register.php 建立、結束時刪除；沒有外掛標頭）。
 */
defined( 'ABSPATH' ) || exit;

function ysmcp03_regfx_a_types(): void {
	register_post_type( 'ysmcp03_rfa_case', [ 'label' => 'ysmcp03 rfa case', 'public' => false, 'publicly_queryable' => false, 'show_ui' => true, 'supports' => [ 'title', 'editor', 'custom-fields' ] ] );
	register_post_type( 'ysmcp03_rfa_page', [ 'label' => 'ysmcp03 rfa page', 'public' => true, 'show_ui' => true, 'supports' => [ 'title', 'custom-fields' ] ] );
}

function ysmcp03_regfx_a_abilities( string $category, array $only = [] ): void {
	foreach ( [ 'item-get' => [ true, false ], 'item-update' => [ false, false ], 'item-delete' => [ false, true ] ] as $name => $flags ) {
		if ( [] !== $only && ! in_array( $name, $only, true ) ) {
			continue;
		}
		wp_register_ability(
			'ysmcp03-regfx-a/' . $name,
			[
				'label'               => 'ysmcp03 ' . $name,
				'description'         => 'ysmcp03 自我測試用，程序結束就不在了。',
				'category'            => $category,
				'execute_callback'    => static function () {
					return [ 'ok' => true ];
				},
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => [ 'annotations' => [ 'readonly' => $flags[0], 'destructive' => $flags[1], 'idempotent' => true ] ],
			]
		);
	}
}

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_regfx']['a'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_regfx_result']['a'] = $registrar->module( (string) $cfg['slug'], (array) $cfg['args'] );
		}
		if ( ! empty( $GLOBALS['ysmcp03_regfx']['a_twice'] ) ) {
			$GLOBALS['ysmcp03_regfx_result']['a_twice'] = $registrar->module( 'ysmcp03-regfx-a', [ 'contract' => 1, 'name' => '第二次' ] );
		}
		if ( ! empty( $GLOBALS['ysmcp03_regfx']['a_probe'] ) ) {
			// sec030：回呼裡問模組資訊（像 wp_has_ability() 觸發 Abilities API 初始化那樣），這時 B 還沒註冊。
			$GLOBALS['ysmcp03_regfx_result']['probe'] = [
				count( \YangSheep\MCP\Tools\Modules\YSModuleDetector::modules() ),
				count( \YangSheep\MCP\Tools\Content\YSContentModels::all() ),
				\YangSheep\MCP\Tools\Core\YSPostTools::is_hidden_type( 'ysmcp03_rfb_case' ),
				count( \YangSheep\MCP\Tools\Modules\YSModuleRegistry::tokens_of( 'ysmcp03-regfx-a' ) ),
			];
		}
		if ( ! empty( $GLOBALS['ysmcp03_regfx']['a_throw_path'] ) ) {
			// 檔名用 ReflectionFunction 取（wp eval-file 會把整份測試檔裡的魔術常數 FILE 字樣換成測試檔路徑，連這段原始碼字串也換）。
			throw new \RuntimeException( 'ysmcp03 例外帶路徑 ' . ( new \ReflectionFunction( 'ysmcp03_regfx_a_types' ) )->getFileName() . ' 與 ' . ABSPATH . 'wp-includes/ysmcp03-nowhere.php 與 /opt/ysmcp03-outside/deep/ysmcp03-x.php 與 C:\\ysmcp03-win\\dir\\ysmcp03-w.php 與 https://example.com/ysmcp03/keep/url' );
		}
		if ( ! empty( $GLOBALS['ysmcp03_regfx']['a_throw'] ) ) {
			throw new \RuntimeException( 'ysmcp03 故意拋出的例外' );
		}
	}
);
PHP
	,
	'b' => <<<'PHP'
<?php
/**
 * ysmcp03 自我測試的暫時模組 B（tests/selftest-register.php 建立、結束時刪除；沒有外掛標頭）。
 */
defined( 'ABSPATH' ) || exit;

function ysmcp03_regfx_b_types(): void {
	register_post_type( 'ysmcp03_rfb_case', [ 'label' => 'ysmcp03 rfb case', 'public' => false, 'publicly_queryable' => false, 'show_ui' => true, 'supports' => [ 'title' ] ] );
}

function ysmcp03_regfx_b_abilities( string $category ): void {
	// 用 A 的命名空間註冊（執行回呼在 B 的資料夾）：A 不能認領它。
	wp_register_ability(
		'ysmcp03-regfx-a/spoof',
		[
			'label'               => 'ysmcp03 spoof',
			'description'         => 'ysmcp03 自我測試用。',
			'category'            => $category,
			'execute_callback'    => static function () {
				return [ 'ok' => true ];
			},
			'permission_callback' => static function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => [ 'annotations' => [ 'readonly' => true, 'destructive' => false ] ],
		]
	);
}

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_regfx']['b'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_regfx_result']['b'] = $registrar->module( (string) $cfg['slug'], (array) $cfg['args'] );
		}
	},
	20
);
PHP
	,
];
$rg_made = [];
foreach ( $rg_dirs as $rg_key => $rg_dir ) {
	if ( wp_mkdir_p( $rg_dir ) && false !== file_put_contents( $rg_files[ $rg_key ], $rg_source[ $rg_key ] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$rg_made[ $rg_key ] = true;
	}
}
if ( count( $rg_made ) !== 2 ) {
	echo "FAIL  建不了暫時模組檔\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
require_once $rg_files['a'];
require_once $rg_files['b'];
ysmcp03_regfx_a_types();
ysmcp03_regfx_b_types();

// ─── sec030：用符號連結裝的暫時模組 C（真實資料夾在 wp-content/ysmcp03-regfx-real-c，外掛目錄放連結）───
// 外掛資料夾是符號連結時，PHP 回報的檔名是真實路徑；核心對啟用中的外掛用 wp_register_plugin_realpath() 記在 $wp_plugin_paths，
// 這裡照核心的做法登錄一次（測試結束移除）。建不了符號連結的主機略過 C 的測試。
$rg_c_link = WP_PLUGIN_DIR . '/ysmcp03-regfx-c';
$rg_c_real = WP_CONTENT_DIR . '/ysmcp03-regfx-real-c';
$rg_c_file = $rg_c_real . '/ysmcp03-regfx-c.php';
$rg_c_ok   = false;
if ( function_exists( 'symlink' ) ) {
	$rg_c_src = <<<'PHP'
<?php
/**
 * ysmcp03 自我測試的暫時模組 C（tests/selftest-register.php 建立、結束時刪除；用符號連結裝進外掛目錄，沒有外掛標頭）。
 */
defined( 'ABSPATH' ) || exit;

function ysmcp03_regfx_c_types(): void {
	register_post_type( 'ysmcp03_rfc_case', [ 'label' => 'ysmcp03 rfc case', 'public' => false, 'publicly_queryable' => false, 'show_ui' => true, 'supports' => [ 'title' ] ] );
}

// last030（J）：後台頁快照用的選單頁回呼（只在測試裡掛到選單 hook，不輸出）。
function ysmcp03_regfx_c_page(): void {
}

add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$cfg = $GLOBALS['ysmcp03_regfx']['c'] ?? null;
		if ( is_array( $cfg ) ) {
			$GLOBALS['ysmcp03_regfx_result']['c'] = $registrar->module( (string) $cfg['slug'], (array) $cfg['args'] );
		}
	},
	30
);
PHP;
	if ( wp_mkdir_p( $rg_c_real ) && false !== file_put_contents( $rg_c_file, $rg_c_src ) && @symlink( $rg_c_real, $rg_c_link ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		wp_register_plugin_realpath( $rg_c_link . '/ysmcp03-regfx-c.php' );
		require_once $rg_c_link . '/ysmcp03-regfx-c.php';
		ysmcp03_regfx_c_types();
		$rg_c_ok = true;
	}
}
$rg_cat = function_exists( 'wp_get_ability' ) && wp_get_ability( 'ys-mcp/posts-list' ) ? (string) wp_get_ability( 'ys-mcp/posts-list' )->get_category() : '';
$rg_abilities = [];
if ( '' !== $rg_cat ) {
	global $wp_current_filter;
	$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 只在註冊測試 ability 時模擬 hook 中
	try {
		ysmcp03_regfx_a_abilities( $rg_cat );
		ysmcp03_regfx_b_abilities( $rg_cat );
	} finally {
		array_pop( $wp_current_filter );
	}
	$rg_abilities = [ 'ysmcp03-regfx-a/item-get', 'ysmcp03-regfx-a/item-update', 'ysmcp03-regfx-a/item-delete', 'ysmcp03-regfx-a/spoof' ];
}

// ─── 測試資料：option 與資料表 ───
$rg_table = $wpdb->prefix . 'ysmcp03_regfx_a_rows';
$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$rg_table}` ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, title VARCHAR(100) NOT NULL DEFAULT '', email VARCHAR(100) NOT NULL DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT '', note VARCHAR(200) NOT NULL DEFAULT '', PRIMARY KEY (id) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->insert( $rg_table, [ 'title' => '王小明的訂位', 'email' => 'ysmcp03@example.com', 'status' => 'open', 'note' => 'ysmcp03 內部備註' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
add_option( 'ysmcp03_regfx_a_settings', [ 'days' => 7, 'label' => '原值', 'nested' => [ 'flag' => true ] ], '', false );
add_option( 'ysmcp03_regfx_a_api_key', 'ysmcp03-not-a-real-key', '', false );
add_option( 'ysmcp03_regfx_a_readonly', [ 'x' => 1 ], '', false );

// ─── 設定與重新收集 ───
$rg_full_a = [
	'contract'       => 1,
	'name'           => 'ysmcp03 測試模組 A',
	'description'    => 'selftest-register 的暫時模組。',
	'post_types'     => [ 'ysmcp03_rfa_case', 'ysmcp03_rfb_case', 'shop_order', 'ysmcp03_rfa_page' ],
	'content_models' => [
		'ysmcp03-rfa-layout' => [
			'label'      => 'ysmcp03 A 版面',
			'post_types' => [ 'ysmcp03_rfa_page', 'ysmcp03_rfb_case' ],
			'meta_key'   => '_ysmcp03_regfx_a_blocks',
			'format'     => 'json',
			'keys'       => [ 'id' => 'uid', 'type' => 'type', 'data' => 'data' ],
			'schema'     => [ 'note' => [ 'label' => '備註', 'fields' => [ 'text' => [ 'type' => 'text', 'max' => 100 ] ] ] ],
		],
		'ysmcp03-rfa-foreign' => [
			'post_types' => [ 'ysmcp03_rfa_page' ],
			'meta_key'   => '_someone_else_blocks',
			'format'     => 'json',
			'schema'     => [],
		],
	],
	'options'        => [
		'ysmcp03_regfx_a_settings' => [
			'writable'    => true,
			'description' => '測試設定',
			'schema'      => [
				'type'       => 'object',
				'properties' => [
					'days'  => [ 'type' => 'integer' ],
					'label' => [ 'type' => 'string' ],
				],
			],
		],
		'ysmcp03_regfx_a_api_key'  => [ 'writable' => true ],
		'ysmcp03_regfx_a_readonly' => [ 'writable' => false ],
		'ysmcp03_regfx_b_settings' => [ 'writable' => true ],
		'siteurl'                  => [ 'writable' => false ],
		'ys_mcp_settings'          => [],
		'woocommerce_currency'     => [],
	],
	'tables'         => [
		'ysmcp03_regfx_a_rows'   => [ 'columns' => [ 'id', 'title', 'email', 'status' ], 'pii' => [ 'title' ], 'description' => '測試資料表' ],
		'ysmcp03_regfx_a_none'   => [],
		'options'                => [],
		'ys_mcp_audit'           => [],
		'ysmcp03_regfx_b_rows'   => [],
	],
	'abilities'      => [
		'ysmcp03-regfx-a/item-get'    => [ 'approval' => 'approval' ],
		'ysmcp03-regfx-a/item-update' => [ 'approval' => 'always' ],
		'ysmcp03-regfx-a/item-delete' => [ 'approval' => 'auto' ],
		'ysmcp03-regfx-a/spoof'       => [],
		'ysmcp03-regfx-a/missing'     => [],
		'ys-mcp/posts-list'           => [],
	],
	'summary'        => 'ysmcp03 註冊的說明',
	'docs'           => '# ysmcp03 註冊文件',
	'prefixes'       => [ 'ys_mcp', 'ys_cart', 'ys', 'woocommerce', 'ysmcp03_rfa' ],
	'bogus_key'      => 1,
];
$rg_full_b = [
	'contract'  => 1,
	'name'      => 'ysmcp03 測試模組 B',
	'post_types' => [ 'ysmcp03_rfa_case' ],
	'options'   => [ 'ysmcp03_regfx_a_settings' => [ 'writable' => true ] ],
	'tables'    => [ 'ysmcp03_regfx_a_rows' => [] ],
	'abilities' => [ 'ysmcp03-regfx-a/item-get' => [] ],
	'prefixes'  => [ 'ysmcp03_rfa' ],
];
$rg_reload = static function ( array $cfg ): void {
	$GLOBALS['ysmcp03_regfx']        = $cfg;
	$GLOBALS['ysmcp03_regfx_result'] = [];
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	YSModuleRegistrations::collect(); // 先收集：檢查式裡先讀 $GLOBALS['ysmcp03_regfx_result'] 的，才不會讀到收集前的空值。
};
$rg_rejected = static function ( ?array $mod, string $section, string $item ): string {
	foreach ( (array) ( $mod['rejected'] ?? [] ) as $row ) {
		if ( $section === $row['section'] && $item === $row['item'] ) {
			return (string) $row['reason'];
		}
	}
	return '';
};
$rg_err = static function ( string $slug, string $code ): bool {
	foreach ( YSModuleRegistrations::errors() as $row ) {
		if ( $slug === $row['slug'] && $code === $row['code'] ) {
			return true;
		}
	}
	return false;
};

try {
	// ═══════════════ 1. 身分 ═══════════════
	$rg_reload(
		[
			'a' => [ 'slug' => 'ysmcp03-regfx-a', 'args' => $rg_full_a ],
			'b' => [ 'slug' => 'ysmcp03-regfx-b', 'args' => $rg_full_b ],
		]
	);
	$rg_a = YSModuleRegistrations::module( 'ysmcp03-regfx-a' );
	$rg_b = YSModuleRegistrations::module( 'ysmcp03-regfx-b' );
	$rg_check( '[1] 兩個暫時模組都收下（module() 回 true）、active、來源是相對路徑', true === ( $GLOBALS['ysmcp03_regfx_result']['a'] ?? null ) && true === ( $GLOBALS['ysmcp03_regfx_result']['b'] ?? null ) && is_array( $rg_a ) && is_array( $rg_b ) && YSModuleRegistrations::is_active( 'ysmcp03-regfx-a' ) && 0 === strpos( (string) $rg_a['source'], 'plugins/ysmcp03-regfx-a/' ), $rg_why( $rg_a['source'] ?? null ) );
	$rg_check( '[1] 模組清單：註冊的模組在 modules()、原因含 registered', isset( YSModuleDetector::modules()['ysmcp03-regfx-a'] ) && in_array( 'registered', (array) YSModuleDetector::modules()['ysmcp03-regfx-a']['reasons'], true ) );
	$rg_check( '[1] 不認得的鍵記錯誤（bogus_key），模組照收', $rg_err( 'ysmcp03-regfx-a', 'unknown_key' ) && is_array( $rg_a ) );

	$rg_reload(
		[
			'a'       => [ 'slug' => 'ysmcp03-regfx-b', 'args' => [ 'contract' => 1 ] ],
			'b'       => [ 'slug' => 'ysmcp03-regfx-b', 'args' => [ 'contract' => 1 ] ],
		]
	);
	$rg_check( '[1] 代稱跟呼叫的外掛不一樣（A 用 B 的代稱）→ 不收、記 slug_mismatch；B 自己的照收', false === ( $GLOBALS['ysmcp03_regfx_result']['a'] ?? null ) && $rg_err( 'ysmcp03-regfx-a', 'slug_mismatch' ) && true === ( $GLOBALS['ysmcp03_regfx_result']['b'] ?? null ) && YSModuleRegistrations::is_registered( 'ysmcp03-regfx-b' ) );

	$rg_reload(
		[
			'a'       => [ 'slug' => 'ysmcp03-regfx-a', 'args' => [ 'contract' => 1 ] ],
			'a_twice' => true,
			'b'       => [ 'slug' => 'ysmcp03-regfx-b', 'args' => [ 'contract' => 2 ] ],
		]
	);
	$rg_check( '[1] 重複註冊只收第一次（duplicate）；契約版本太新不收（contract_unsupported）', true === ( $GLOBALS['ysmcp03_regfx_result']['a'] ?? null ) && false === ( $GLOBALS['ysmcp03_regfx_result']['a_twice'] ?? null ) && $rg_err( 'ysmcp03-regfx-a', 'duplicate' ) && false === ( $GLOBALS['ysmcp03_regfx_result']['b'] ?? null ) && $rg_err( 'ysmcp03-regfx-b', 'contract_unsupported' ) );

	$rg_reload(
		[
			'a' => [ 'slug' => 'ysmcp03-regfx-a', 'args' => [ 'name' => '沒寫 contract' ] ],
			'b' => [ 'slug' => 'ysmcp03-regfx-b', 'args' => [ 'contract' => '1' ] ],
		]
	);
	$rg_check( '[1] contract 沒寫或不是整數 → 不收（contract_missing）', ! YSModuleRegistrations::is_registered( 'ysmcp03-regfx-a' ) && ! YSModuleRegistrations::is_registered( 'ysmcp03-regfx-b' ) && $rg_err( 'ysmcp03-regfx-a', 'contract_missing' ) && $rg_err( 'ysmcp03-regfx-b', 'contract_missing' ) );

	// 內建產品、YS MCP 自己、看不出歸屬：直接用收件口（不經 backtrace）模擬呼叫位置。
	$rg_receive = \Closure::bind(
		static function ( string $file, string $slug, array $args ): bool {
			return self::receive( $file, 1, $slug, $args );
		},
		null,
		YSModuleRegistrations::class
	);
	$rg_reload( [] );
	YSModuleRegistrations::collect();
	$rg_builtin = [
		'ys-cart'        => WP_PLUGIN_DIR . '/ys-cart/ys-cart.php',
		'ys-cart-mt'     => WP_PLUGIN_DIR . '/ys-cart-mt/main.php',
		'ys-admin-menu'  => WP_PLUGIN_DIR . '/ys-admin-menu/ys-admin-menu.php',
		'ys-admin-cache' => WP_PLUGIN_DIR . '/ys-admin-cache/x.php',
		'ys-mcp'         => WP_PLUGIN_DIR . '/ys-mcp/ys-mcp.php',
		'ys-plugin-hub'  => WP_PLUGIN_DIR . '/ys-plugin-hub/ys-plugin-hub.php',
	];
	$rg_bad = [];
	foreach ( $rg_builtin as $rg_slug => $rg_file ) {
		if ( false !== $rg_receive( $rg_file, $rg_slug, [ 'contract' => 1 ] ) || ! $rg_err( $rg_slug, 'builtin' ) ) {
			$rg_bad[] = $rg_slug;
		}
	}
	$rg_check( '[1] 內建產品（YS CART 與 add-on、YS MENU、YS CACHE、YS MCP、Hub）註冊也不收（builtin）', [] === $rg_bad, implode( ',', $rg_bad ) );
	$rg_check( '[1] 呼叫位置不在外掛、mu-plugins、佈景裡 → 不收（owner_unknown）', false === $rg_receive( '/tmp/ysmcp03-nowhere.php', 'ysmcp03-nowhere', [ 'contract' => 1 ] ) && $rg_err( 'ysmcp03-nowhere', 'owner_unknown' ) );

	// ═══════════════ 2～4. 歸屬核對、封鎖清單、只能更嚴 ═══════════════
	$rg_reload(
		[
			'a' => [ 'slug' => 'ysmcp03-regfx-a', 'args' => $rg_full_a ],
			'b' => [ 'slug' => 'ysmcp03-regfx-b', 'args' => $rg_full_b ],
		]
	);
	$rg_a = YSModuleRegistrations::module( 'ysmcp03-regfx-a' );
	$rg_b = YSModuleRegistrations::module( 'ysmcp03-regfx-b' );

	// 前綴
	$rg_check( '[2] 前綴：自己的代稱前綴收下；ys_mcp、ys_cart、ys、woocommerce 拒收', in_array( 'ysmcp03_regfx_a', (array) $rg_a['prefixes'], true ) && '' !== $rg_rejected( $rg_a, 'prefixes', 'ys_mcp' ) && '' !== $rg_rejected( $rg_a, 'prefixes', 'ys_cart' ) && '' !== $rg_rejected( $rg_a, 'prefixes', 'ys' ) && '' !== $rg_rejected( $rg_a, 'prefixes', 'woocommerce' ), $rg_why( $rg_a['rejected'] ?? null ) );
	$rg_check( '[2] 前綴：兩個模組宣告同一個前綴（ysmcp03_rfa）→ 兩邊都拒收', '' !== $rg_rejected( $rg_a, 'prefixes', 'ysmcp03_rfa' ) && '' !== $rg_rejected( $rg_b, 'prefixes', 'ysmcp03_rfa' ) && ! in_array( 'ysmcp03_rfa', (array) $rg_a['prefixes'], true ) );

	// 文章類型
	$rg_check( '[2] 文章類型：自己的不公開類型收下；別人的（B 的）、交易類型、公開類型拒收', [ 'ysmcp03_rfa_case' ] === $rg_a['post_types'] && '' !== $rg_rejected( $rg_a, 'post_types', 'ysmcp03_rfb_case' ) && '' !== $rg_rejected( $rg_a, 'post_types', 'shop_order' ) && '' !== $rg_rejected( $rg_a, 'post_types', 'ysmcp03_rfa_page' ), $rg_why( [ $rg_a['post_types'], $rg_a['rejected'] ] ) );
	$rg_check( '[2] 文章類型：B 宣告 A 的類型 → 拒收（不是 B 註冊的）', [] === $rg_b['post_types'] && '' !== $rg_rejected( $rg_b, 'post_types', 'ysmcp03_rfa_case' ) );
	$rg_check( '[8] 開放的不公開類型：A 的 case 文章工具看得到、B 的 case 照樣看不到', ! YSPostTools::is_hidden_type( 'ysmcp03_rfa_case' ) && YSPostTools::is_hidden_type( 'ysmcp03_rfb_case' ) && in_array( 'ysmcp03_rfa_case', YSPostTools::allowed_post_types(), true ) );

	// option
	$rg_opts = (array) $rg_a['options'];
	$rg_check( '[2] option：自己前綴的收下；B 前綴的拒收', isset( $rg_opts['ysmcp03_regfx_a_settings'] ) && true === $rg_opts['ysmcp03_regfx_a_settings']['writable'] && '' !== $rg_rejected( $rg_a, 'options', 'ysmcp03_regfx_b_settings' ), $rg_why( [ array_keys( $rg_opts ), $rg_a['rejected'] ] ) );
	$rg_check( '[3] option：siteurl、ys_mcp_settings、woocommerce_currency 宣告也解不開（拒收）', '' !== $rg_rejected( $rg_a, 'options', 'siteurl' ) && '' !== $rg_rejected( $rg_a, 'options', 'ys_mcp_settings' ) && '' !== $rg_rejected( $rg_a, 'options', 'woocommerce_currency' ) && ! isset( $rg_opts['siteurl'] ) );
	$rg_check( '[4] option：名稱像金鑰的宣告可改 → 降成唯讀並記原因', isset( $rg_opts['ysmcp03_regfx_a_api_key'] ) && false === $rg_opts['ysmcp03_regfx_a_api_key']['writable'] && '' !== $rg_rejected( $rg_a, 'options', 'ysmcp03_regfx_a_api_key' ) );
	$rg_check( '[2] option：B 宣告 A 的設定 → 拒收', [] === (array) $rg_b['options'] && '' !== $rg_rejected( $rg_b, 'options', 'ysmcp03_regfx_a_settings' ) );
	$rg_check( '[3] option：ys_mcp_blocked_options 加進去的名稱，宣告也解不開', ( static function () use ( $rg_reload, $rg_full_a, $rg_full_b, $rg_rejected ): bool {
		$extra = static fn( $list ) => array_merge( (array) $list, [ 'ysmcp03_regfx_a_readonly' ] );
		add_filter( 'ys_mcp_blocked_options', $extra );
		$rg_reload( [ 'a' => [ 'slug' => 'ysmcp03-regfx-a', 'args' => $rg_full_a ], 'b' => [ 'slug' => 'ysmcp03-regfx-b', 'args' => $rg_full_b ] ] );
		$mod = YSModuleRegistrations::module( 'ysmcp03-regfx-a' );
		remove_filter( 'ys_mcp_blocked_options', $extra );
		$rg_reload( [ 'a' => [ 'slug' => 'ysmcp03-regfx-a', 'args' => $rg_full_a ], 'b' => [ 'slug' => 'ysmcp03-regfx-b', 'args' => $rg_full_b ] ] );
		return ! isset( $mod['options']['ysmcp03_regfx_a_readonly'] ) && '' !== $rg_rejected( $mod, 'options', 'ysmcp03_regfx_a_readonly' );
	} )() );
	$rg_a = YSModuleRegistrations::module( 'ysmcp03-regfx-a' );

	// 資料表
	$rg_tables = (array) $rg_a['tables'];
	$rg_check( '[2] 資料表：自己前綴而且存在的收下；不存在的、核心表、YS MCP 的表、B 前綴的拒收', isset( $rg_tables[ $rg_table ] ) && '' !== $rg_rejected( $rg_a, 'tables', 'ysmcp03_regfx_a_none' ) && '' !== $rg_rejected( $rg_a, 'tables', 'options' ) && '' !== $rg_rejected( $rg_a, 'tables', 'ys_mcp_audit' ) && '' !== $rg_rejected( $rg_a, 'tables', 'ysmcp03_regfx_b_rows' ), $rg_why( [ array_keys( $rg_tables ), $rg_a['rejected'] ] ) );
	$rg_check( '[2] 資料表：B 宣告 A 的表 → 拒收', [] === (array) $rg_b['tables'] && '' !== $rg_rejected( $rg_b, 'tables', 'ysmcp03_regfx_a_rows' ) );

	// ability
	if ( [] === $rg_abilities ) {
		$rg_skipped( '[2] ability 認領', '找不到 ys-mcp/posts-list 的類別，註冊不了測試 ability' );
	} else {
		$rg_ab = (array) $rg_a['abilities'];
		$rg_check( '[2] ability：自己命名空間、回呼在自己資料夾的收下；回呼在 B 資料夾的（spoof）、沒註冊的、ys-mcp/ 的拒收', isset( $rg_ab['ysmcp03-regfx-a/item-get'], $rg_ab['ysmcp03-regfx-a/item-update'], $rg_ab['ysmcp03-regfx-a/item-delete'] ) && '' !== $rg_rejected( $rg_a, 'abilities', 'ysmcp03-regfx-a/spoof' ) && '' !== $rg_rejected( $rg_a, 'abilities', 'ysmcp03-regfx-a/missing' ) && '' !== $rg_rejected( $rg_a, 'abilities', 'ys-mcp/posts-list' ), $rg_why( [ array_keys( $rg_ab ), $rg_a['rejected'] ] ) );
		$rg_check( '[2] ability：B 認領 A 命名空間的 → 拒收', [] === (array) $rg_b['abilities'] && '' !== $rg_rejected( $rg_b, 'abilities', 'ysmcp03-regfx-a/item-get' ) );
		$rg_check( '[4] ability：破壞性的宣告 auto（免核准）→ 拒收這個宣告、照樣預設要核准', '' === $rg_ab['ysmcp03-regfx-a/item-delete']['approval'] && '' !== $rg_rejected( $rg_a, 'abilities', 'ysmcp03-regfx-a/item-delete' ) && YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::default_mode_for( wp_get_ability( 'ysmcp03-regfx-a/item-delete' ) ) );
		$rg_check( '[8] ability：always → 永遠要核准（授權存 auto 也變 approval）；approval → 預設要核准但可改；沒宣告的寫入照舊預設自動', YSAbilityPolicy::is_always_approval( wp_get_ability( 'ysmcp03-regfx-a/item-update' ) ) && YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::sanitize_mode( 'ysmcp03-regfx-a/item-update', 'auto' )
			&& YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::default_mode_for( wp_get_ability( 'ysmcp03-regfx-a/item-get' ) ) && YSAbilityPolicy::MODE_AUTO === YSAbilityPolicy::sanitize_mode( 'ysmcp03-regfx-a/item-get', 'auto' ) && ! YSAbilityPolicy::is_always_approval( wp_get_ability( 'ysmcp03-regfx-a/item-get' ) ) );
		$rg_check( '[8] ability：認領的歸在模組名下（授權頁分組、module_of_ability）；spoof 不歸 A', 'ysmcp03-regfx-a' === YSModuleRegistry::module_of_ability( 'ysmcp03-regfx-a/item-get' ) && isset( YSPackRegistry::abilities_by_category()[ YSPackRegistry::MODULE_GROUP_PREFIX . 'ysmcp03-regfx-a' ] ) && 'ysmcp03-regfx-a' !== YSModuleRegistrations::module_of_ability( 'ysmcp03-regfx-a/spoof' ) );
	}

	// 內容模型
	$rg_models = YSContentModels::all();
	$rg_check( '[2] 內容模型：自己的類型與前綴收下（只留自己的類型）、模組記在模型上；meta 用別人前綴的拒收', isset( $rg_models['ysmcp03-rfa-layout'] ) && [ 'ysmcp03_rfa_page' ] === $rg_models['ysmcp03-rfa-layout']['post_types'] && 'ysmcp03-regfx-a' === ( $rg_models['ysmcp03-rfa-layout']['module'] ?? '' ) && ! isset( $rg_models['ysmcp03-rfa-foreign'] ) && '' !== $rg_rejected( $rg_a, 'content_models', 'ysmcp03-rfa-foreign' ) && '' !== $rg_rejected( $rg_a, 'content_models', 'ysmcp03-rfa-layout.ysmcp03_rfb_case' ), $rg_why( [ array_keys( $rg_models ), $rg_a['rejected'] ] ) );

	// ═══════════════ 5. 宣告錯誤不壞 ═══════════════
	$rg_reload(
		[
			'a'       => [
				'slug' => 'ysmcp03-regfx-a',
				'args' => [
					'contract'       => 1,
					'options'        => 'not-an-array',
					'tables'         => 123,
					'post_types'     => [ [ 'x' ], 7, '' ],
					'abilities'      => [ 'bad name' => [], 'ysmcp03-regfx-a/item-get' => 'always' ],
					'content_models' => [ 'Bad Slug!' => [], 'ysmcp03-rfa-x' => 'nope' ],
					'examples'       => 'x',
				],
			],
			'a_throw' => true,
			'b'       => [ 'slug' => 'ysmcp03-regfx-b', 'args' => [ 'contract' => 1, 'name' => 'B 在例外之後' ] ],
		]
	);
	$rg_check( '[5] 型別錯的宣告：模組照收、各項拒收並記錄；回呼拋例外記錄 exception，後面的模組照收', ( static function () use ( $rg_err ): bool {
		$mod = YSModuleRegistrations::module( 'ysmcp03-regfx-a' );
		return is_array( $mod ) && [] === $mod['options'] && [] === $mod['tables'] && [] === $mod['post_types'] && [] === $mod['abilities'] && count( (array) $mod['rejected'] ) >= 6
			&& $rg_err( 'ysmcp03-regfx-a', 'exception' ) && YSModuleRegistrations::is_registered( 'ysmcp03-regfx-b' );
	} )(), $rg_why( YSModuleRegistrations::module( 'ysmcp03-regfx-a' )['rejected'] ?? null ) );
	$rg_try(
		'[5] 錯誤宣告之後 module-list、module-profile、site-modules 指引照常',
		static function () use ( $rg_why ) {
			$list = YSModuleTools::list_modules( [] );
			$prof = YSModuleTools::profile( [ 'module' => 'ysmcp03-regfx-a' ] );
			$text = \YangSheep\MCP\Tools\Modules\YSModuleGuide::render();
			return is_array( $list ) && in_array( 'ysmcp03-regfx-a', array_column( $list['modules'], 'slug' ), true ) && is_array( $prof ) && false !== strpos( $text, 'ysmcp03-regfx-a' ) ? true : $rg_why( [ $list, $prof ] );
		}
	);

	// ═══════════════ 6. 跟舊 filter 並存 ═══════════════
	$rg_profile = static function ( $extra, $slug ) {
		if ( 'ysmcp03-regfx-a' === $slug ) {
			$extra['summary']         = 'filter 的說明';
			$extra['option_docs']     = 'filter 的 option 說明';
			$extra['open_post_types'] = [ 'ysmcp03_rfb_case' ];
		}
		return $extra;
	};
	$rg_cm = static function ( $models ) {
		$models['ysmcp03-rfa-layout'] = [ 'post_types' => [ 'ysmcp03_rfa_page' ], 'meta_key' => '_ysmcp03_filter_blocks', 'format' => 'json', 'schema' => [] ];
		$models['ysmcp03-filter-same'] = [ 'post_types' => [ 'ysmcp03_rfa_page' ], 'meta_key' => '_ysmcp03_regfx_a_blocks', 'format' => 'json', 'schema' => [] ];
		return $models;
	};
	add_filter( 'ys_mcp_module_profile', $rg_profile, 10, 2 );
	add_filter( YSContentModels::FILTER, $rg_cm );
	$rg_reload(
		[
			'a' => [ 'slug' => 'ysmcp03-regfx-a', 'args' => $rg_full_a ],
			'b' => [ 'slug' => 'ysmcp03-regfx-b', 'args' => $rg_full_b ],
		]
	);
	$rg_extra = YSModuleRegistry::extra( 'ysmcp03-regfx-a' );
	$rg_check( '[6] ys_mcp_module_profile 同鍵以註冊為準（summary）、註冊沒給的鍵照收 filter（option_docs）', 'ysmcp03 註冊的說明' === ( $rg_extra['summary'] ?? '' ) && 'filter 的 option 說明' === ( $rg_extra['option_docs'] ?? '' ), $rg_why( $rg_extra ) );
	$rg_check( '[6] 註冊模組的 open_post_types 只看註冊（filter 想開 B 的類型沒用）', [ 'ysmcp03_rfa_case' ] === ( $rg_extra['open_post_types'] ?? null ) && YSPostTools::is_hidden_type( 'ysmcp03_rfb_case' ) );
	$rg_models = YSContentModels::all();
	$rg_check( '[6] ys_mcp_content_models 同代稱以註冊為準；同類型＋meta 的 filter 模型讓位給註冊', '_ysmcp03_regfx_a_blocks' === ( $rg_models['ysmcp03-rfa-layout']['meta_key'] ?? '' ) && isset( $rg_models['ysmcp03-filter-same'] ) && [] === $rg_models['ysmcp03-filter-same']['post_types'] && isset( $rg_models['ysmcp03-filter-same']['blocked_post_types']['ysmcp03_rfa_page'] ), $rg_why( $rg_models['ysmcp03-filter-same'] ?? null ) );
	remove_filter( 'ys_mcp_module_profile', $rg_profile, 10 );
	remove_filter( YSContentModels::FILTER, $rg_cm );

	// ═══════════════ 7. 產品清單內、黑名單（純函式）═══════════════
	$rg_out = [
		'ysmcp03-prod' => [ 'slug' => 'ysmcp03-prod', 'kind' => 'plugin', 'name' => 'x', 'file' => '/x/main.php', 'dir' => '/x', 'reasons' => [ 'prefix' ], 'excluded' => 'product', 'product' => 'product' ],
		'ysmcp03-hub'  => [ 'slug' => 'ysmcp03-hub', 'kind' => 'plugin', 'name' => 'y', 'file' => '/y/main.php', 'dir' => '/y', 'reasons' => [], 'excluded' => 'hub_client', 'product' => 'hub_client' ],
		'ysmcp03-blk'  => [ 'slug' => 'ysmcp03-blk', 'kind' => 'plugin', 'name' => 'z', 'file' => '/z/main.php', 'dir' => '/z', 'reasons' => [ 'prefix' ], 'excluded' => 'blocklist', 'product' => '' ],
	];
	$rg_reg = [
		'ysmcp03-prod' => [ 'slug' => 'ysmcp03-prod', 'kind' => 'plugin', 'dir' => '/x', 'file' => '/x/inc/reg.php', 'name' => 'x' ],
		'ysmcp03-hub'  => [ 'slug' => 'ysmcp03-hub', 'kind' => 'plugin', 'dir' => '/y', 'file' => '/y/inc/reg.php', 'name' => 'y' ],
		'ysmcp03-blk'  => [ 'slug' => 'ysmcp03-blk', 'kind' => 'plugin', 'dir' => '/z', 'file' => '/z/reg.php', 'name' => 'z' ],
		'ysmcp03-new'  => [ 'slug' => 'ysmcp03-new', 'kind' => 'mu', 'dir' => '/m/ysmcp03-new', 'file' => '/m/ysmcp03-new/a.php', 'name' => '新的' ],
	];
	// 已偵測到的外掛：註冊的 name 取代外掛標頭的名稱（後台、module-list、授權頁分組都用註冊的名稱）。
	$rg_out['ysmcp03-hdr'] = [ 'slug' => 'ysmcp03-hdr', 'kind' => 'plugin', 'name' => 'Header Name', 'file' => '/h/main.php', 'dir' => '/h', 'reasons' => [], 'excluded' => '', 'product' => '' ];
	$rg_reg['ysmcp03-hdr'] = [ 'slug' => 'ysmcp03-hdr', 'kind' => 'plugin', 'dir' => '/h', 'file' => '/h/inc/reg.php', 'name' => '註冊的名稱' ];
	$rg_merged = YSModuleDetector::merge_registered( $rg_out, $rg_reg, [ 'ysmcp03-blk' ] );
	$rg_try(
		'[7] 已偵測到的外掛有註冊 name：顯示名稱用註冊的；name（外掛標頭，用來推識別字）不變',
		static function () use ( $rg_merged, $rg_why ) {
			$e = $rg_merged['ysmcp03-hdr'] ?? [];
			return '註冊的名稱' === YSModuleDetector::display_name( $e ) && 'Header Name' === ( $e['name'] ?? '' ) && [ 'registered' ] === ( $e['reasons'] ?? [] )
				&& 'x' === YSModuleDetector::display_name( [ 'name' => 'x' ] )
				? true : $rg_why( $e );
		}
	);
	$rg_check( '[7] 產品清單內、內嵌 Hub Client 的模組有註冊就採用（排除拿掉、product 標記保留、原因含 registered）', '' === $rg_merged['ysmcp03-prod']['excluded'] && 'product' === $rg_merged['ysmcp03-prod']['product'] && in_array( 'registered', $rg_merged['ysmcp03-prod']['reasons'], true ) && '' === $rg_merged['ysmcp03-hub']['excluded'] && [ 'registered' ] === $rg_merged['ysmcp03-hub']['reasons'], $rg_why( $rg_merged ) );
	$rg_check( '[7] 黑名單照擋；偵測不到的註冊模組（mu 子資料夾）補一筆', 'blocklist' === $rg_merged['ysmcp03-blk']['excluded'] && isset( $rg_merged['ysmcp03-new'] ) && '' === $rg_merged['ysmcp03-new']['excluded'] && 'mu' === $rg_merged['ysmcp03-new']['kind'] && '/m/ysmcp03-new/a.php' === $rg_merged['ysmcp03-new']['file'] );
	if ( YSModuleRegistrations::is_active( 'ys-product-builder' ) ) {
		$rg_check( '[7] ys-product-builder（產品清單內）有註冊 → 在模組清單、產品標記保留、REST 寫入照舊當產品', isset( YSModuleDetector::modules()['ys-product-builder'] ) && YSModuleOptionGuard::is_product_module( 'ys-product-builder' ) );
	} else {
		$rg_skipped( '[7] ys-product-builder 註冊', '沒有啟用會註冊的 ys-product-builder（1.32.0 以上）' );
	}

	// ═══════════════ 8. 實際工具 ═══════════════
	$rg_reload(
		[
			'a' => [ 'slug' => 'ysmcp03-regfx-a', 'args' => $rg_full_a ],
			'b' => [ 'slug' => 'ysmcp03-regfx-b', 'args' => $rg_full_b ],
		]
	);
	$rg_try(
		'[8] module-list：註冊的模組標 registered；module-profile 有 registration（宣告與拒收）',
		static function () use ( $rg_why ) {
			$list = YSModuleTools::list_modules( [] );
			$row  = null;
			foreach ( $list['modules'] as $m ) {
				if ( 'ysmcp03-regfx-a' === $m['slug'] ) {
					$row = $m;
				}
			}
			$prof = YSModuleTools::profile( [ 'module' => 'ysmcp03-regfx-a' ] );
			return is_array( $row ) && true === ( $row['registered'] ?? null ) && is_array( $prof ) && isset( $prof['registration']['rejected'] ) && 1 === $prof['registration']['contract'] ? true : $rg_why( [ $row, $prof['registration'] ?? null ] );
		}
	);
	$rg_try(
		'[8] module-options-get：只列宣告而且存在的 option，附說明；寫入 flag 照宣告',
		static function () use ( $rg_why ) {
			$r = YSModuleOptionTools::get( [ 'module' => 'ysmcp03-regfx-a' ] );
			if ( is_wp_error( $r ) ) {
				return $rg_why( $r );
			}
			$opts = (array) $r['options'];
			return [ 'ysmcp03_regfx_a_api_key', 'ysmcp03_regfx_a_readonly', 'ysmcp03_regfx_a_settings' ] === array_keys( $opts ) && true === $opts['ysmcp03_regfx_a_settings']['writable'] && '測試設定' === ( $opts['ysmcp03_regfx_a_settings']['description'] ?? '' )
				&& false === $opts['ysmcp03_regfx_a_readonly']['writable'] && false === $opts['ysmcp03_regfx_a_api_key']['writable'] && false === strpos( (string) wp_json_encode( $r ), 'ysmcp03-not-a-real-key' ) ? true : $rg_why( $opts );
		}
	);
	$rg_try(
		'[8] module-option-patch：schema 列出的鍵改得到（讀回一致）；沒列出的鍵、唯讀 option、金鑰 option 拒絕',
		static function () use ( $rg_why, $rg_code ) {
			$get  = YSModuleOptionTools::get( [ 'module' => 'ysmcp03-regfx-a', 'option' => 'ysmcp03_regfx_a_settings' ] );
			$hash = (string) $get['option']['value_hash'];
			$out  = YSModuleOptionTools::patch( [ 'module' => 'ysmcp03-regfx-a', 'option' => 'ysmcp03_regfx_a_settings', 'expected_hash' => $hash, 'changes' => [ [ 'path' => [ 'days' ], 'value' => 14 ] ] ] );
			$bad  = YSModuleOptionTools::validate( [ 'module' => 'ysmcp03-regfx-a', 'option' => 'ysmcp03_regfx_a_settings', 'expected_hash' => is_array( $out ) ? $out['value_hash'] : '', 'changes' => [ [ 'path' => [ 'nested', 'flag' ], 'value' => false ] ] ] );
			$ro   = YSModuleOptionTools::validate( [ 'module' => 'ysmcp03-regfx-a', 'option' => 'ysmcp03_regfx_a_readonly', 'expected_hash' => 'x', 'changes' => [ [ 'path' => [ 'x' ], 'value' => 2 ] ] ] );
			$key  = YSModuleOptionTools::validate( [ 'module' => 'ysmcp03-regfx-a', 'option' => 'ysmcp03_regfx_a_api_key', 'expected_hash' => 'x', 'changes' => [ [ 'path' => [ 'x' ], 'value' => 2 ] ] ] );
			$val  = get_option( 'ysmcp03_regfx_a_settings' );
			return is_array( $out ) && 'match' === $out['readback'] && 14 === $val['days'] && 'ys_mcp_module_option_schema_path' === $rg_code( $bad ) && 'ys_mcp_module_option_readonly' === $rg_code( $ro ) && in_array( $rg_code( $key ), [ 'ys_mcp_module_option_readonly', 'ys_mcp_option_secret' ], true )
				? true : $rg_why( [ $out, $rg_code( $bad ), $rg_code( $ro ), $rg_code( $key ) ] );
		}
	);
	$rg_try(
		'[8] module-table-describe／query：只看得到白名單欄位；宣告的個資（title）與自動判斷的個資（email）都遮蔽；白名單外的欄位不能查',
		static function () use ( $rg_why, $rg_code, $rg_table ) {
			$d = YSModuleTableTools::describe( [ 'module' => 'ysmcp03-regfx-a', 'table' => $rg_table ] );
			if ( is_wp_error( $d ) ) {
				return $rg_why( $d );
			}
			$names = array_column( $d['columns'], 'name' );
			$cols  = array_column( $d['columns'], 'kind', 'name' ); // 一般欄位沒有 kind（null 會被拿掉）。
			$q     = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => $rg_table ] );
			$note  = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => $rg_table, 'columns' => [ 'note' ] ] );
			$where = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => $rg_table, 'where' => [ [ 'column' => 'note', 'op' => 'eq', 'value' => 'x' ] ] ] );
			if ( is_wp_error( $q ) ) {
				return $rg_why( $q );
			}
			$row = $q['rows'][0] ?? [];
			return [ 'id', 'title', 'email', 'status' ] === $names && 'pii' === ( $cols['title'] ?? '' ) && 'pii' === ( $cols['email'] ?? '' ) && ! isset( $cols['id'], $cols['status'] ) && ! array_key_exists( 'note', $row ) && 'open' === ( $row['status'] ?? '' )
				&& false === strpos( (string) wp_json_encode( $q, JSON_UNESCAPED_UNICODE ), '王小明' ) && false === strpos( (string) wp_json_encode( $q ), 'ysmcp03@example.com' ) && is_wp_error( $note ) && is_wp_error( $where ) && '測試資料表' === ( $d['description'] ?? '' )
				? true : $rg_why( [ $cols, $row, $rg_code( $note ), $rg_code( $where ), $d['description'] ?? null ] );
		}
	);
	$rg_try(
		'[8] 資料表：註冊模組只看宣告的表（自動偵測的同前綴表不算）',
		static function () use ( $rg_table, $rg_why ) {
			$t = YSModuleRegistry::tables_of( 'ysmcp03-regfx-a' );
			return [ $rg_table ] === $t ? true : $rg_why( $t );
		}
	);

	// ═══════════════ 9. 後台資料 ═══════════════
	$rg_try(
		'[9] 後台資料：列出兩個模組、宣告與拒收原因、操作說明的契約版本；不含主機絕對路徑',
		static function () use ( $rg_why ) {
			$data = YSModuleRegistrations::admin_data();
			$json = (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$abs  = [ rtrim( str_replace( '\\', '/', ABSPATH ), '/' ), rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ) ];
			foreach ( $abs as $path ) {
				if ( '' !== $path && false !== strpos( $json, $path ) ) {
					return '含主機路徑：' . $path;
				}
			}
			$a = $data['modules']['ysmcp03-regfx-a'] ?? null;
			return is_array( $a ) && isset( $data['modules']['ysmcp03-regfx-b'] ) && count( (array) $a['rejected'] ) > 5 && 1 === $data['contract'] && 'active' === $a['status'] ? true : $rg_why( array_keys( (array) ( $data['modules'] ?? [] ) ) );
		}
	);

	// ═══════════════ 10. ability 註冊時機 ═══════════════
	// DEV 端到端抓到的：YS MCP 在 wp_abilities_api_init 裡註冊自己的工具時（內容模型清單）就驗證了註冊，
	// 排在後面的外掛那時還沒註冊 ability，驗證結果被快取、整個請求都認領不到。
	if ( '' === $rg_cat ) {
		$rg_skipped( '[10] wp_abilities_api_init 進行中的驗證不快取', '這個站沒有 Abilities API' );
	} else {
		$rg_try(
			'[10] wp_abilities_api_init 進行中驗證（模組的 ability 還沒註冊）：結果不快取，init 結束後再問認領得到',
			static function () use ( $rg_reload, $rg_cat, $rg_full_a, $rg_why ) {
				global $wp_current_filter;
				$rg_reload( [ 'a' => [ 'slug' => 'ysmcp03-regfx-a', 'args' => $rg_full_a ] ] );
				wp_unregister_ability( 'ysmcp03-regfx-a/item-get' );
				$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 模擬 Abilities API 初始化進行中
				try {
					$during = YSModuleRegistrations::module( 'ysmcp03-regfx-a' );
					ysmcp03_regfx_a_abilities( $rg_cat, [ 'item-get' ] ); // 排在後面的外掛這時才註冊。
				} finally {
					array_pop( $wp_current_filter );
				}
				$after = YSModuleRegistrations::module( 'ysmcp03-regfx-a' );
				$name  = 'ysmcp03-regfx-a/item-get';
				return ! isset( $during['abilities'][ $name ] ) && isset( $after['abilities'][ $name ] ) && 'approval' === ( $after['abilities'][ $name ]['approval'] ?? '' )
					&& 'approval' === YSModuleRegistrations::ability_approval( $name )
					? true
					: $rg_why(
						[
							'during' => array_keys( (array) ( $during['abilities'] ?? [] ) ),
							'after'  => array_keys( (array) ( $after['abilities'] ?? [] ) ),
						]
					);
			}
		);
	}

	// ═══════════════ 11. sec030 安全審查修正 ═══════════════
	$rg_sec_tables = [
		'kv'     => $wpdb->prefix . 'ysmcp03_regfx_a_kv',
		'kv2'    => $wpdb->prefix . 'ysmcp03_regfx_a_kv2',
		'kv3'    => $wpdb->prefix . 'ysmcp03_regfx_a_kv3',
		'people' => $wpdb->prefix . 'ysmcp03_regfx_a_people',
	];
	// last030（A、B）：鍵開頭一串空白（空格、tab）＋秘密名稱（共 69 字，只抓前 65 字時名稱的 _token 被截掉）；grade 是 enum（定義順序 zeta、alpha）。
	$rg_kv3_name = 'ysmcp03_regfx_payment_gateway_merchant_connection_api_token';
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$rg_sec_tables['kv3']}` ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, setting_key VARCHAR(100) NOT NULL DEFAULT '', setting_value VARCHAR(200) NOT NULL DEFAULT '', grade ENUM('zeta','alpha') NOT NULL DEFAULT 'zeta', PRIMARY KEY (id) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->insert( $rg_sec_tables['kv3'], [ 'setting_key' => str_repeat( ' ', 10 ) . $rg_kv3_name, 'setting_value' => 'ysmcp03-kv3-secret-1', 'grade' => 'alpha' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->insert( $rg_sec_tables['kv3'], [ 'setting_key' => str_repeat( "\t", 10 ) . $rg_kv3_name, 'setting_value' => 'ysmcp03-kv3-secret-2', 'grade' => 'alpha' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->insert( $rg_sec_tables['kv3'], [ 'setting_key' => 'site_label', 'setting_value' => 'ysmcp03 kv3 一般值', 'grade' => 'zeta' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( [ 'kv', 'kv2' ] as $rg_t ) {
		$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$rg_sec_tables[ $rg_t ]}` ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, setting_key VARCHAR(64) NOT NULL DEFAULT '', setting_value VARCHAR(200) NOT NULL DEFAULT '', PRIMARY KEY (id) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// 秘密值用金鑰常見的樣子（含 +、=）；另一列的秘密值本身「看起來像名稱」（ysmcp03-kv-secret-1，last030 修正：鍵欄位看欄名，不看格子內容）。
		$wpdb->insert( $rg_sec_tables[ $rg_t ], [ 'setting_key' => 'api_key', 'setting_value' => 'ysmcp03+kv9f2aQ==' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( $rg_sec_tables[ $rg_t ], [ 'setting_key' => 'site_label', 'setting_value' => 'ysmcp03 一般值' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( $rg_sec_tables[ $rg_t ], [ 'setting_key' => 'api_token', 'setting_value' => 'ysmcp03-kv-secret-1' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$rg_sec_tables['people']}` ( id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, email VARCHAR(100) NOT NULL DEFAULT '', city VARCHAR(50) NOT NULL DEFAULT '', PRIMARY KEY (id) ) " . $wpdb->get_charset_collate() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->insert( $rg_sec_tables['people'], [ 'email' => 'ysmcp03-p@example.com', 'city' => '台北' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$rg_sec_a = [
		'contract'  => 1,
		'name'      => 'ysmcp03 sec A',
		'prefixes'  => [ 'wpseo', 'wpforms', 'nav_menu', 'sticky', 'actionscheduler', 'gf_entry', 'ysmcp03_fake', 'ysmcp03_regfx_a_types' ],
		'options'   => [
			'nav_menu_options'         => [],
			'sticky_posts'             => [],
			'ysmcp03_regfx_a_settings' => [ 'writable' => false ],
		],
		'tables'    => [
			'ysmcp03_regfx_a_kv'     => [ 'columns' => [ 'id', 'setting_value' ] ],
			'ysmcp03_regfx_a_kv2'    => [],
			'ysmcp03_regfx_a_kv3'    => [],
			'ysmcp03_regfx_a_people' => [ 'columns' => [ 'id', 'city' ] ],
		],
		'abilities' => [ 'ysmcp03-regfx-a/item-update' => [ 'approval' => 'always' ] ],
	];
	$rg_sec_b = [
		'contract'       => 1,
		'name'           => 'ysmcp03 sec B',
		'post_types'     => [ 'ysmcp03_rfb_case' ],
		'content_models' => [
			'ysmcp03-rfb-layout' => [
				'label'      => 'ysmcp03 B 版面',
				'post_types' => [ 'ysmcp03_rfb_case' ],
				'meta_key'   => '_ysmcp03_regfx_b_blocks',
				'format'     => 'json',
				'keys'       => [ 'id' => 'uid', 'type' => 'type', 'data' => 'data' ],
				'schema'     => [ 'note' => [ 'label' => '備註', 'fields' => [ 'text' => [ 'type' => 'text', 'max' => 100 ] ] ] ],
			],
		],
		// B 認領不到 A 的 ability（核對不過），但原始宣告是 always：照樣永遠要核准（只會更嚴）。
		'abilities'      => [ 'ysmcp03-regfx-a/item-get' => [ 'approval' => 'always' ] ],
	];
	$rg_sec = [
		'a' => [ 'slug' => 'ysmcp03-regfx-a', 'args' => $rg_sec_a ],
		'b' => [ 'slug' => 'ysmcp03-regfx-b', 'args' => $rg_sec_b ],
	];

	// 1：秘密遮蔽看整列（欄位白名單、columns 只選值欄位都一樣）。
	$rg_reload( $rg_sec );
	$rg_try(
		'[11-1] 鍵值表：註冊白名單藏起鍵欄位（只開 id、setting_value）→ 鍵是 api_key 的那列值照樣遮蔽；一般的列照常；鍵欄位不輸出',
		static function () use ( $rg_why ) {
			$q = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => 'ysmcp03_regfx_a_kv' ] );
			if ( is_wp_error( $q ) ) {
				return $rg_why( $q );
			}
			$json = (string) wp_json_encode( $q, JSON_UNESCAPED_UNICODE );
			$keys = array_keys( (array) ( $q['rows'][0] ?? [] ) );
			return false === strpos( $json, 'ysmcp03+kv9f2aQ==' ) && false !== strpos( $json, 'ysmcp03 一般值' ) && [ 'id', 'setting_value' ] === $keys && false === strpos( $json, 'setting_key' ) && false === strpos( $json, 'api_key' ) && in_array( 'setting_value', (array) $q['masked_columns'], true )
				? true : $json;
		}
	);
	$rg_try(
		'[11-1] 鍵值表：沒有白名單、查詢只選 setting_value（或 id、setting_value）→ 秘密照樣遮蔽、只輸出選的欄位',
		static function () use ( $rg_why ) {
			$out = [];
			foreach ( [ [ 'setting_value' ], [ 'id', 'setting_value' ] ] as $cols ) {
				$q = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => 'ysmcp03_regfx_a_kv2', 'columns' => $cols ] );
				if ( is_wp_error( $q ) ) {
					return $rg_why( $q );
				}
				$json = (string) wp_json_encode( $q, JSON_UNESCAPED_UNICODE );
				if ( false !== strpos( $json, 'ysmcp03+kv9f2aQ==' ) || false === strpos( $json, 'ysmcp03 一般值' ) || $cols !== array_keys( (array) ( $q['rows'][0] ?? [] ) ) ) {
					$out[] = $json;
				}
			}
			return [] === $out ? true : implode( ' | ', $out );
		}
	);
	// 6：個資表、鍵值表的判斷看整張表。
	$rg_try(
		'[11-6] 白名單藏起鍵欄位：值欄位照樣只准 is_null／not_null；白名單藏起 email：city 照樣算個資表的文字欄位（沒有 show_pii 不能篩選）；describe 一致',
		static function () use ( $rg_code ) {
			$kv     = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => 'ysmcp03_regfx_a_kv', 'where' => [ [ 'column' => 'setting_value', 'op' => 'eq', 'value' => 'ysmcp03+kv9f2aQ==' ] ] ] );
			$kv_ok  = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => 'ysmcp03_regfx_a_kv', 'where' => [ [ 'column' => 'setting_value', 'op' => 'not_null' ] ] ] );
			$people = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => 'ysmcp03_regfx_a_people', 'where' => [ [ 'column' => 'city', 'op' => 'eq', 'value' => '台北' ] ] ] );
			$desc   = YSModuleTableTools::describe( [ 'module' => 'ysmcp03-regfx-a', 'table' => 'ysmcp03_regfx_a_people' ] );
			$kvdesc = YSModuleTableTools::describe( [ 'module' => 'ysmcp03-regfx-a', 'table' => 'ysmcp03_regfx_a_kv' ] );
			return 'ys_mcp_table_kv_value' === $rg_code( $kv ) && ! is_wp_error( $kv_ok ) && 'ys_mcp_table_pii_table_text' === $rg_code( $people ) && is_array( $desc ) && true === ( $desc['pii_table'] ?? null ) && is_array( $kvdesc ) && false !== strpos( (string) ( $kvdesc['note'] ?? '' ), '值欄位（setting_value）' )
				? true : (string) wp_json_encode( [ $rg_code( $kv ), $rg_code( $kv_ok ), $rg_code( $people ), is_array( $desc ) ? ( $desc['pii_table'] ?? null ) : $rg_code( $desc ), is_array( $kvdesc ) ? ( $kvdesc['note'] ?? null ) : $rg_code( $kvdesc ) ], JSON_UNESCAPED_UNICODE );
		}
	);

	// 11（last030）：鍵值表的鍵欄位由欄名與表結構決定，不看格子內容；值欄位只要同列的鍵是秘密名稱就遮（值長得像名稱也一樣）。
	$rg_try(
		'[11-11] 鍵值表查詢：值長得像名稱（鍵 api_token、值 ysmcp03-kv-secret-1）照樣遮蔽——白名單藏起鍵欄位、columns 只選值欄位、整表查詢都一樣；整表查詢時鍵欄位照常顯示',
		static function () use ( $rg_why ) {
			$out = [];
			foreach ( [ [ 'ysmcp03_regfx_a_kv', [] ], [ 'ysmcp03_regfx_a_kv2', [ 'columns' => [ 'setting_value' ] ] ], [ 'ysmcp03_regfx_a_kv2', [] ] ] as [ $table, $extra ] ) {
				$q = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => $table ] + $extra );
				if ( is_wp_error( $q ) ) {
					return $rg_why( $q );
				}
				$json = (string) wp_json_encode( $q, JSON_UNESCAPED_UNICODE );
				if ( false !== strpos( $json, 'ysmcp03-kv-secret-1' ) || false === strpos( $json, 'ysmcp03 一般值' ) || ! in_array( 'setting_value', (array) $q['masked_columns'], true ) ) {
					$out[] = $table . '：' . $json;
				}
				if ( [] === $extra && 'ysmcp03_regfx_a_kv2' === $table ) {
					$keys = array_column( (array) $q['rows'], 'setting_key' );
					if ( ! in_array( 'api_token', $keys, true ) || ! in_array( 'site_label', $keys, true ) || in_array( 'setting_key', (array) $q['masked_columns'], true ) ) {
						$out[] = '鍵欄位被遮或不見：' . $json;
					}
				}
			}
			return [] === $out ? true : implode( ' | ', $out );
		}
	);
	$rg_try(
		'[11-11] mask_row 鍵值表：鍵看欄名（setting_key）不看內容——值像名稱、值像金鑰、值是普通文字但鍵是秘密名稱都遮（show_pii 也一樣）；鍵不是秘密、值像名稱的列照常；鍵欄位、數字、日期不遮',
		static function () use ( $rg_why ) {
			$cols = [
				'id'            => 'bigint(20) unsigned',
				'setting_key'   => 'varchar(64)',
				'setting_value' => 'varchar(200)',
				'note'          => 'varchar(100)',
				'updated_at'    => 'datetime',
			];
			$bad  = [];
			$cases = [
				[ 'api_token', 'my-secret-token-1', true ],     // 值像名稱。
				[ 'api_token', 'ysmcp03-kv-secret-1', true ],   // 值像名稱。
				[ 'client_secret', 'HashKey', true ],           // 值像名稱。
				[ 'hash_iv', 'ysmcp03+kv9f2aQ==', true ],       // 值像金鑰。
				[ 'MerchantKey', 'ysmcp03 普通文字', true ],    // 值是普通文字、鍵是秘密名稱。
				[ 'password', '12345', true ],                  // 值是普通文字、鍵是秘密名稱。
				[ 'site_label', 'api_key', false ],             // 鍵不是秘密、值像名稱：整列照常（鍵欄位也不能被遮）。
				[ 'site_label', 'my-secret-token-1', false ],
				[ 'color', 'red', false ],
			];
			foreach ( $cases as [ $key, $value, $mask ] ) {
				foreach ( [ false, true ] as $show ) {
					$r   = YSModulePii::mask_row( [ 'id' => '3', 'setting_key' => $key, 'setting_value' => $value, 'note' => 'ysmcp03-note', 'updated_at' => '2026-11-27 10:00:00' ], $cols, $show );
					$row = $r['row'];
					$ok  = $key === $row['setting_key'] && '3' === (string) $row['id'] && '2026-11-27 10:00:00' === $row['updated_at']
						&& ( $mask
							? YSSecretMasker::is_mask( (string) $row['setting_value'] ) && YSSecretMasker::is_mask( (string) $row['note'] ) && in_array( 'setting_value', $r['masked'], true )
							: $value === $row['setting_value'] && 'ysmcp03-note' === $row['note'] && [] === $r['masked'] );
					if ( ! $ok ) {
						$bad[] = $key . '=' . $value . '（show_pii=' . ( $show ? '1' : '0' ) . '）→ ' . $rg_why( $r );
					}
				}
			}
			return [] === $bad ? true : implode( ' | ', $bad );
		}
	);
	$rg_try(
		'[11-11] mask_row 只有鍵類欄位的表（id、name、data）：name 是秘密名稱時 data 照遮；值類欄位是數字型別也遮',
		static function () use ( $rg_why ) {
			$a = YSModulePii::mask_row( [ 'id' => '1', 'name' => 'hash_key', 'data' => 'my-secret-token-1' ], [ 'id' => 'int(11)', 'name' => 'varchar(64)', 'data' => 'text' ], true );
			$b = YSModulePii::mask_row( [ 'id' => '2', 'option_name' => 'payment_pin_password', 'option_value' => '4321' ], [ 'id' => 'int(11)', 'option_name' => 'varchar(64)', 'option_value' => 'int(11)' ], true );
			return 'hash_key' === $a['row']['name'] && YSSecretMasker::is_mask( (string) $a['row']['data'] ) && 'payment_pin_password' === $b['row']['option_name'] && YSSecretMasker::is_mask( (string) $b['row']['option_value'] ) && '2' === (string) $b['row']['id']
				? true : $rg_why( [ $a, $b ] );
		}
	);
	$rg_try(
		'[11-11] mask_row 非鍵值表不受影響：沒有鍵類欄位的表，格子內容像秘密名稱不會遮同列其他欄位；秘密欄位、個資欄位照舊（show_pii 時個資照常顯示）',
		static function () use ( $rg_why ) {
			$cols = [
				'id'         => 'bigint(20)',
				'title'      => 'varchar(191)',
				'body'       => 'text',
				'api_secret' => 'varchar(100)',
				'updated_at' => 'datetime',
			];
			$r    = YSModulePii::mask_row( [ 'id' => '5', 'title' => 'api_token', 'body' => 'ysmcp03 內文', 'api_secret' => 'ysmcp03-S9', 'updated_at' => '2026-11-27 10:00:00' ], $cols, false );
			$ok1  = 'api_token' === $r['row']['title'] && 'ysmcp03 內文' === $r['row']['body'] && YSSecretMasker::is_mask( (string) $r['row']['api_secret'] ) && [ 'api_secret' ] === $r['masked'];
			$pcol = [
				'id'     => 'bigint(20)',
				'email'  => 'varchar(100)',
				'remark' => 'varchar(100)',
			];
			$hide = YSModulePii::mask_row( [ 'id' => '6', 'email' => 'ysmcp03-p@example.com', 'remark' => 'hash_key' ], $pcol, false );
			$show = YSModulePii::mask_row( [ 'id' => '6', 'email' => 'ysmcp03-p@example.com', 'remark' => 'hash_key' ], $pcol, true );
			$ok2  = YSSecretMasker::is_mask( (string) $hide['row']['email'] ) && 'hash_key' === $hide['row']['remark'] && 'ysmcp03-p@example.com' === $show['row']['email'] && 'hash_key' === $show['row']['remark'] && [] === $show['masked'];
			return $ok1 && $ok2 ? true : $rg_why( [ $r, $hide, $show ] );
		}
	);
	$rg_try(
		'[11-11] kv_key_columns：只看欄名與型別（setting_key、option_name、meta_key、name）；存秘密本身的 api_key、數字欄位、沒有鍵類欄名的表都不算',
		static function () use ( $rg_why ) {
			if ( ! method_exists( YSModulePii::class, 'kv_key_columns' ) ) {
				return '沒有 YSModulePii::kv_key_columns';
			}
			$a = YSModulePii::kv_key_columns( [ 'id' => 'bigint', 'setting_key' => 'varchar(64)', 'setting_value' => 'text', 'api_key' => 'varchar(64)', 'field_k' => 'int(11)', 'kind' => "enum('a','b')" ] );
			$b = YSModulePii::kv_key_columns( [ 'option_name' => 'varchar(191)', 'option_value' => 'longtext' ] );
			$c = YSModulePii::kv_key_columns( [ 'meta_key' => 'varchar(255)', 'meta_value' => 'longtext', 'post_id' => 'bigint' ] );
			$d = YSModulePii::kv_key_columns( [ 'id' => 'bigint', 'name' => 'varchar(64)', 'data' => 'text' ] );
			$e = YSModulePii::kv_key_columns( [ 'id' => 'bigint', 'title' => 'varchar(191)', 'body' => 'text' ] );
			$f = YSModulePii::kv_key_columns( [ 'setting' => "enum('a','b')", 'value' => 'text' ] );
			return [ 'setting_key' ] === $a && [ 'option_name' ] === $b && [ 'meta_key' ] === $c && [ 'name' ] === $d && [] === $e && [ 'setting' ] === $f ? true : $rg_why( [ $a, $b, $c, $d, $e, $f ] );
		}
	);

	// 12（last030 窄核）A：沒選的鍵欄位只抓前 65 字；鍵開頭一串空白讓秘密名稱的結尾被截掉時，照樣當成秘密名稱（保守遮）。
	$rg_try(
		'[12-A] 鍵值表查詢：鍵欄位沒選（只抓前 65 字）、鍵開頭 10 個空格或 tab＋秘密名稱（…_api_token 被截掉）→ 同列值照樣遮；一般的列照常；整表查詢一樣',
		static function () use ( $rg_why ) {
			$out = [];
			foreach ( [ [ 'columns' => [ 'setting_value' ] ], [ 'columns' => [ 'id', 'setting_value' ] ], [] ] as $extra ) {
				$q = YSModuleTableTools::query( [ 'module' => 'ysmcp03-regfx-a', 'table' => 'ysmcp03_regfx_a_kv3', 'order_by' => [ 'id' ] ] + $extra );
				if ( is_wp_error( $q ) ) {
					return $rg_why( $q );
				}
				$json = (string) wp_json_encode( $q, JSON_UNESCAPED_UNICODE );
				if ( false !== strpos( $json, 'ysmcp03-kv3-secret-1' ) || false !== strpos( $json, 'ysmcp03-kv3-secret-2' ) || false === strpos( $json, 'ysmcp03 kv3 一般值' ) || 3 !== count( (array) $q['rows'] ) ) {
					$out[] = $json;
				}
			}
			return [] === $out ? true : implode( ' | ', $out );
		}
	);
	$rg_try(
		'[12-A] mask_row 的 $cut（只抓前 65 字的欄位）：開頭空白＋到結尾都是識別字 → 當成秘密名稱；鍵有全文、截斷但不是識別字形狀、截斷但開頭沒空白 → 照常判斷',
		static function () use ( $rg_why, $rg_kv3_name ) {
			$cols  = [ 'id' => 'bigint(20) unsigned', 'setting_key' => 'varchar(100)', 'setting_value' => 'varchar(200)' ];
			$cut   = [ 'setting_key' => true ];
			$row   = static fn( string $key ): array => [ 'id' => '1', 'setting_key' => $key, 'setting_value' => 'ysmcp03-cut-value' ];
			$space = substr( str_repeat( ' ', 10 ) . $rg_kv3_name, 0, 65 );
			$tab   = substr( str_repeat( "\t", 10 ) . $rg_kv3_name, 0, 65 );
			$text  = substr( str_repeat( ' ', 10 ) . 'ysmcp03 一般的說明文字 ' . str_repeat( 'x', 60 ), 0, 65 );
			$long  = 'ysmcp03_' . str_repeat( 'a', 57 );
			$r1    = YSModulePii::mask_row( $row( $space ), $cols, true, [], [], $cut );
			$r2    = YSModulePii::mask_row( $row( $tab ), $cols, true, [], [], $cut );
			$r3    = YSModulePii::mask_row( $row( str_repeat( ' ', 10 ) . $rg_kv3_name ), $cols, true );
			$r4    = YSModulePii::mask_row( $row( $text ), $cols, true, [], [], $cut );
			$r5    = YSModulePii::mask_row( $row( $long ), $cols, true, [], [], $cut );
			$r6    = YSModulePii::mask_row( $row( '  site_label' ), $cols, true, [], [], $cut );
			$hid   = static fn( array $r ): bool => YSSecretMasker::is_mask( (string) $r['row']['setting_value'] );
			return $hid( $r1 ) && $hid( $r2 ) && $hid( $r3 ) && ! $hid( $r4 ) && ! $hid( $r5 ) && ! $hid( $r6 ) ? true : $rg_why( [ $r1, $r2, $r3, $r4, $r5, $r6 ] );
		}
	);
	// B：用沒選的欄位排序要照資料表的欄位（不是 SELECT 裡 LEFT(…) AS 同名的判斷用欄位）。
	$rg_try(
		'[12-B] 用沒選的 enum 欄位 grade 排序：照 enum 定義順序（zeta 在 alpha 前），不是截短後的文字順序；ORDER BY 用「表.欄」',
		static function () use ( $rg_why, $wpdb ) {
			$q = YSModuleTableTools::query(
				[
					'module'   => 'ysmcp03-regfx-a',
					'table'    => 'ysmcp03_regfx_a_kv3',
					'columns'  => [ 'id' ],
					'order_by' => [ [ 'column' => 'grade', 'direction' => 'asc' ], [ 'column' => 'id', 'direction' => 'asc' ] ],
				]
			);
			if ( is_wp_error( $q ) ) {
				return $rg_why( $q );
			}
			$ids   = array_map( 'strval', array_column( (array) $q['rows'], 'id' ) );
			$built = \YangSheep\MCP\Tools\Modules\YSModuleTableQuery::build(
				$wpdb->prefix . 'ysmcp03_regfx_a_kv3',
				[
					'id'    => [ 'type' => 'bigint(20) unsigned', 'kind' => '' ],
					'grade' => [ 'type' => "enum('zeta','alpha')", 'kind' => '' ],
				],
				[ 'columns' => [ 'id' ], 'order_by' => [ 'grade' ] ],
				false,
				[ 'fetch' => [ 'grade' ] ]
			);
			$sql = is_array( $built ) ? (string) $built['sql'] : '';
			return [ '3', '1', '2' ] === $ids && false !== strpos( $sql, 'ORDER BY `' . $wpdb->prefix . 'ysmcp03_regfx_a_kv3`.`grade` ASC' ) ? true : $rg_why( [ $ids, $sql ] );
		}
	);
	// E：錯誤紀錄的路徑清理也要換 file:// 網址與 UNC 路徑。
	$rg_try(
		'[12-E] scrub_paths：file:///…、file://主機/…、file:///C:/…、\\\\server\\share\\…、//server/share/… 都換成「…/檔名」；https 網址不動',
		static function () use ( $rg_why ) {
			$in  = 'a file:///opt/ysmcp03-fo/deep/ysmcp03-f1.php b file://ysmcp03-fhost/share/ysmcp03-f2.php c file:///C:/ysmcp03-fwin/x/ysmcp03-f3.php d \\\\ysmcp03-srv\\share\\dir\\ysmcp03-u1.php e //ysmcp03-srv2/share/ysmcp03-u2.php f https://example.com/ysmcp03/keep/url';
			$out = \YangSheep\MCP\Tools\Modules\YSModuleOwnership::scrub_paths( $in );
			$bad = [];
			foreach ( [ 'ysmcp03-f1.php', 'ysmcp03-f2.php', 'ysmcp03-f3.php', 'ysmcp03-u1.php', 'ysmcp03-u2.php' ] as $base ) {
				if ( false === strpos( $out, '…/' . $base ) ) {
					$bad[] = '少 …/' . $base;
				}
			}
			foreach ( [ 'ysmcp03-fo', 'ysmcp03-fhost', 'ysmcp03-fwin', 'ysmcp03-srv', 'file:' ] as $leak ) {
				if ( false !== strpos( $out, $leak ) ) {
					$bad[] = '還有 ' . $leak;
				}
			}
			if ( false === strpos( $out, 'https://example.com/ysmcp03/keep/url' ) ) {
				$bad[] = '網址被改';
			}
			return [] === $bad ? true : implode( '、', $bad ) . ' ← ' . $out;
		}
	);
	// F：停用中的同一外掛副本（主檔識別字與 Text Domain 完全相同）不算別人的識別字。
	$rg_try(
		'[12-F] inactive_copy()：停用中、主檔識別字（不管順序）與 Text Domain 完全相同才算副本；啟用中、識別字不同、沒有識別字、Text Domain 不同都不算',
		static function () use ( $rg_why ) {
			if ( ! method_exists( YSModuleRegistrations::class, 'inactive_copy' ) ) {
				return '沒有 YSModuleRegistrations::inactive_copy()';
			}
			$own  = [ 'tokens' => [ 'ys_pb', 'ys_product' ], 'text_domain' => 'ys-product-builder' ];
			$rows = [
				'same'      => [ [ 'tokens' => [ 'ys_product', 'ys_pb' ], 'text_domain' => 'YS-Product-Builder', 'active' => false ], true ],
				'active'    => [ [ 'tokens' => [ 'ys_pb', 'ys_product' ], 'text_domain' => 'ys-product-builder', 'active' => true ], false ],
				'more'      => [ [ 'tokens' => [ 'ys_pb', 'ys_product', 'wpseo' ], 'text_domain' => 'ys-product-builder', 'active' => false ], false ],
				'fewer'     => [ [ 'tokens' => [ 'ys_pb' ], 'text_domain' => 'ys-product-builder', 'active' => false ], false ],
				'td'        => [ [ 'tokens' => [ 'ys_pb', 'ys_product' ], 'text_domain' => 'other-domain', 'active' => false ], false ],
				'empty'     => [ [ 'tokens' => [], 'text_domain' => 'ys-product-builder', 'active' => false ], false ],
			];
			$bad = [];
			foreach ( $rows as $name => [ $other, $want ] ) {
				if ( $want !== YSModuleRegistrations::inactive_copy( $own, $other ) ) {
					$bad[] = $name;
				}
			}
			$empty_own = YSModuleRegistrations::inactive_copy( [ 'tokens' => [], 'text_domain' => '' ], [ 'tokens' => [], 'text_domain' => '', 'active' => false ] );
			return [] === $bad && false === $empty_own ? true : '不對：' . implode( ',', $bad ) . ( $empty_own ? '、兩邊都沒有識別字也算副本' : '' );
		}
	);

	// 13（tail030）1：lower_case_table_names=1（SHOW TABLES 回小寫）＋資料表前綴有大寫時，宣告的表不能被判成不存在。
	$rg_try(
		'[13-1] 註冊的資料表：前綴 YSMCP03X_（大寫）、SHOW TABLES 回小寫 → 照收（鍵是前綴＋表名、欄位照讀），不記「資料表不存在」（假的 wpdb）',
		static function () use ( $rg_why ) {
			global $wpdb;
			$real = $wpdb;
			$fake = new class( $real ) {
				/** @var string */
				public $prefix = 'YSMCP03X_';
				/** @var array<int, string> */
				public array $queries = [];
				private $real;
				public function __construct( $real ) {
					$this->real = $real;
				}
				public function prepare( ...$args ) {
					return $this->real->prepare( ...$args );
				}
				public function esc_like( $text ) {
					return $this->real->esc_like( $text );
				}
				public function tables( ...$args ) {
					return $this->real->tables( ...$args );
				}
				public function suppress_errors( $flag = true ) {
					return false;
				}
				public function get_var( $query = null, $x = 0, $y = 0 ) {
					$this->queries[] = (string) $query;
					if ( preg_match( "/^SHOW TABLES LIKE '(.*)'$/s", (string) $query, $m ) ) {
						$name = strtolower( str_replace( '\\', '', $m[1] ) );
						return 'ysmcp03x_ysmcp03_lc_rows' === $name ? $name : null; // 存成小寫（lower_case_table_names=1）。
					}
					return null;
				}
				public function get_col( $query = null, $x = 0 ) {
					$this->queries[] = (string) $query;
					return false !== stripos( (string) $query, 'SHOW COLUMNS FROM `YSMCP03X_ysmcp03_lc_rows`' ) ? [ 'id', 'note' ] : [];
				}
				public function __call( $name, $args ) {
					$this->queries[] = $name . '()';
					return false;
				}
				public function __get( $name ) {
					return $this->real->$name;
				}
			};
			$method = new \ReflectionMethod( YSModuleRegistrations::class, 'check_tables' );
			$method->setAccessible( true );
			$rejected = [];
			$reject   = static function ( string $section, string $item, string $reason ) use ( &$rejected ): void {
				$rejected[] = [ $section, $item, $reason ];
			};
			$GLOBALS['wpdb'] = $fake; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 暫時換成假的 wpdb，finally 換回
			try {
				$out = $method->invoke( null, [ 'ysmcp03_lc_rows' => [ 'description' => 'ysmcp03 大小寫', 'pii' => [ 'note' ] ] ], '', static fn( string $name ): string => '', $reject );
			} finally {
				$GLOBALS['wpdb'] = $real; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			$row = $out['YSMCP03X_ysmcp03_lc_rows'] ?? null;
			return [] === $rejected && is_array( $row ) && 'ysmcp03_lc_rows' === $row['name'] && [ 'note' ] === $row['pii'] && 1 === count( $out )
				? true : $rg_why( [ 'out' => $out, 'rejected' => $rejected, 'queries' => $fake->queries ] );
		}
	);
	$rg_try(
		'[13-1] module-table 工具找表：表名寫短名、前綴大寫的全名或小寫全名都對到 SHOW TABLES 回的小寫名（lower_case_table_names=1）；完全相同的優先；不是自己的表、格式不對的不收',
		static function () use ( $rg_why ) {
			if ( ! method_exists( YSModuleTableTools::class, 'owned_table' ) ) {
				return '沒有 YSModuleTableTools::owned_table()';
			}
			$lower = [ 'ysmcp03x_ysmcp03_lc_rows', 'ysmcp03x_ysmcp03_lc_kv' ];
			$got   = [
				'short'  => YSModuleTableTools::owned_table( 'ysmcp03_lc_rows', $lower, 'YSMCP03X_' ),
				'upper'  => YSModuleTableTools::owned_table( 'YSMCP03X_ysmcp03_lc_rows', $lower, 'YSMCP03X_' ),
				'lower'  => YSModuleTableTools::owned_table( 'ysmcp03x_ysmcp03_lc_kv', $lower, 'YSMCP03X_' ),
				'other'  => YSModuleTableTools::owned_table( 'ysmcp03_lc_other', $lower, 'YSMCP03X_' ),
				'exact'  => YSModuleTableTools::owned_table( 'WP_ysmcp03_lc', [ 'wp_ysmcp03_lc', 'WP_ysmcp03_lc' ], 'wp_' ),
				'unsafe' => YSModuleTableTools::owned_table( 'ysmcp03-lc', [ 'ysmcp03-lc' ], 'wp_' ),
			];
			$want  = [
				'short'  => 'ysmcp03x_ysmcp03_lc_rows',
				'upper'  => 'ysmcp03x_ysmcp03_lc_rows',
				'lower'  => 'ysmcp03x_ysmcp03_lc_kv',
				'other'  => '',
				'exact'  => 'WP_ysmcp03_lc',
				'unsafe' => '',
			];
			return $want === $got ? true : $rg_why( $got );
		}
	);
	// 13（tail030）2：代稱與 Text Domain 正規化後相同、又被拒收時，只記一筆。
	$rg_try(
		'[13-2] prefixes()：代稱 ysmcp03-dup、Text Domain YSMCP03_Dup、宣告的 ysmcp03_dup 正規化後相同又跟別人的識別字重疊 → 只記一筆拒收、沒有收下',
		static function () use ( $rg_why ) {
			$method = new \ReflectionMethod( YSModuleRegistrations::class, 'prefixes' );
			$method->setAccessible( true );
			$rejected = [];
			$reject   = static function ( string $section, string $item, string $reason ) use ( &$rejected ): void {
				$rejected[] = [ $section, $item, $reason ];
			};
			$call = [
				'slug'        => 'ysmcp03-dup',
				'text_domain' => 'YSMCP03_Dup',
				'args'        => [ 'prefixes' => [ 'ysmcp03_dup' ] ],
				'dir'         => '',
				'file'        => '',
			];
			$out  = $method->invoke( null, $call, [ 'ysmcp03_dup' => 'ysmcp03 別人' ], $reject );
			return [] === $out && 1 === count( $rejected ) && 'prefixes' === $rejected[0][0] && 'ysmcp03_dup' === $rejected[0][1] ? true : $rg_why( [ 'out' => $out, 'rejected' => $rejected ] );
		}
	);

	// 2：宣告的前綴要是自己原始碼定義的識別字；別人的、核心的不收。
	$rg_try(
		'[11-2] 前綴：wpseo、wpforms、nav_menu、sticky、actionscheduler、gf_entry、不是自己定義的 ysmcp03_fake 拒收；自己函式名的 ysmcp03_regfx_a_types 收下；核心 option（nav_menu_options、sticky_posts）拒收',
		static function () use ( $rg_rejected, $rg_why ) {
			$a = YSModuleRegistrations::module( 'ysmcp03-regfx-a' );
			if ( ! is_array( $a ) ) {
				return $rg_why( YSModuleRegistrations::errors() );
			}
			$bad = [];
			foreach ( [ 'wpseo', 'wpforms', 'nav_menu', 'sticky', 'actionscheduler', 'gf_entry', 'ysmcp03_fake' ] as $p ) {
				if ( '' === $rg_rejected( $a, 'prefixes', $p ) || in_array( $p, (array) $a['prefixes'], true ) ) {
					$bad[] = $p;
				}
			}
			$opts = (array) $a['options'];
			return [] === $bad && in_array( 'ysmcp03_regfx_a_types', (array) $a['prefixes'], true ) && ! isset( $opts['nav_menu_options'] ) && ! isset( $opts['sticky_posts'] ) && '' !== $rg_rejected( $a, 'options', 'nav_menu_options' ) && '' !== $rg_rejected( $a, 'options', 'sticky_posts' )
				? true : 'bad=' . implode( ',', $bad ) . ' ' . $rg_why( [ $a['prefixes'], array_keys( $opts ), $a['rejected'] ] );
		}
	);
	$rg_try(
		'[11-2] 核心名稱表：nav_menu、sticky、widget_x、theme_mods_x、cron、user_roles 有問題；ys_pb、ysmcp03_regfx_a 沒問題',
		static function () {
			$core = '\\YangSheep\\MCP\\Tools\\Modules\\YSModuleCoreNames';
			if ( ! class_exists( $core ) ) {
				return '沒有 YSModuleCoreNames';
			}
			$bad = [];
			foreach ( [ 'nav_menu', 'sticky', 'widget_x', 'theme_mods_x', 'cron', 'user_roles' ] as $t ) {
				if ( '' === $core::prefix_problem( $t ) ) {
					$bad[] = '應拒 ' . $t;
				}
			}
			foreach ( [ 'ys_pb', 'ysmcp03_regfx_a' ] as $t ) {
				if ( '' !== $core::prefix_problem( $t ) ) {
					$bad[] = '應收 ' . $t;
				}
			}
			return [] === $bad ? true : implode( '、', $bad );
		}
	);
	$rg_try(
		'[11-2] 自己定義的識別字：YS_PB_VERSION → ys_pb、函式 ysmcp03_x_y → ysmcp03_x；讀別人的 option 字面值、類別方法名不算',
		static function () use ( $rg_why ) {
			$src = '\\YangSheep\\MCP\\Tools\\Modules\\YSModuleSource';
			if ( ! method_exists( $src, 'identifier_prefixes' ) ) {
				return '沒有 YSModuleSource::identifier_prefixes';
			}
			$ids = $src::identifier_prefixes( "<?php\ndefine( 'YS_PB_VERSION', '1' );\nfunction ysmcp03_x_y() { return get_option( 'wpseo_titles' ); }\nclass Foo { public function wpforms_settings() {} }\n" );
			return in_array( 'ys_pb', $ids, true ) && in_array( 'ysmcp03_x', $ids, true ) && ! in_array( 'wpseo', $ids, true ) && ! in_array( 'wpseo_titles', $ids, true ) && ! in_array( 'wpforms', $ids, true )
				? true : $rg_why( $ids );
		}
	);
	if ( YSModuleRegistrations::is_registered( 'ys-product-builder' ) ) {
		$rg_try(
			'[11-2] ys-product-builder（1.32.0）的註冊照收：前綴 ys_pb、內容模型 ys-product-builder（ys_product）、沒有拒收項目',
			static function () use ( $rg_why ) {
				$pb     = YSModuleRegistrations::module( 'ys-product-builder' );
				$models = YSContentModels::all();
				echo '      pb：' . $rg_why( [ 'prefixes' => $pb['prefixes'] ?? null, 'models' => array_keys( (array) ( $pb['content_models'] ?? [] ) ), 'rejected' => $pb['rejected'] ?? null, 'status' => $pb['status'] ?? null ] ) . "\n";
				return is_array( $pb ) && in_array( 'ys_pb', (array) $pb['prefixes'], true ) && isset( $pb['content_models']['ys-product-builder'] ) && in_array( 'ys_product', (array) ( $models['ys-product-builder']['post_types'] ?? [] ), true ) && [] === (array) $pb['rejected']
					? true : $rg_why( $pb );
			}
		);
	} else {
		$rg_skipped( '[11-2] ys-product-builder 註冊', '沒有啟用會註冊的 ys-product-builder（1.32.0 以上）' );
	}
	// 12-F：同一外掛的停用副本（plugins/ysmcp03-pb-copy/ys-product-builder.php＝主檔原樣複製、不啟用）不讓 ys_pb 被當成別人的識別字。
	$rg_pb_main = WP_PLUGIN_DIR . '/ys-product-builder/ys-product-builder.php';
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( YSModuleRegistrations::is_registered( 'ys-product-builder' ) && is_file( $rg_pb_main ) ) {
		$rg_pb_copy      = $rg_last_paths['pb_copy'];
		$rg_pb_copy_file = $rg_pb_copy . '/ys-product-builder.php';
		$rg_pb_made      = false;
		try {
			if ( wp_mkdir_p( $rg_pb_copy ) && copy( $rg_pb_main, $rg_pb_copy_file ) ) {
				$rg_pb_made = true;
			}
			wp_clean_plugins_cache( false );
			\YangSheep\MCP\Tools\Modules\YSModuleInstalledTokens::reset();
			$rg_reload( $rg_sec );
			$rg_try(
				'[12-F] ys-product-builder 有停用中的副本 ysmcp03-pb-copy（主檔一樣）：註冊照收、前綴 ys_pb 與身分前綴沒被拒、記一筆提醒 inactive_copy',
				static function () use ( $rg_why, $rg_err, $rg_pb_made ) {
					if ( ! $rg_pb_made ) {
						return '建不了副本資料夾';
					}
					$listed = array_key_exists( 'ysmcp03-pb-copy/ys-product-builder.php', (array) get_plugins() ) && ! is_plugin_active( 'ysmcp03-pb-copy/ys-product-builder.php' );
					$pb     = YSModuleRegistrations::module( 'ys-product-builder' );
					return $listed && is_array( $pb ) && in_array( 'ys_pb', (array) $pb['prefixes'], true ) && in_array( 'ys_product_builder', (array) $pb['prefixes'], true ) && [] === (array) $pb['rejected'] && $rg_err( 'ys-product-builder', 'inactive_copy' )
						? true : $rg_why( [ 'listed' => $listed, 'prefixes' => $pb['prefixes'] ?? null, 'rejected' => $pb['rejected'] ?? null, 'errors' => YSModuleRegistrations::errors() ] );
				}
			);
		} finally {
			if ( is_file( $rg_pb_copy_file ) && 'ysmcp03-pb-copy' === basename( dirname( $rg_pb_copy_file ) ) ) {
				unlink( $rg_pb_copy_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
			if ( is_dir( $rg_pb_copy ) && 'ysmcp03-pb-copy' === basename( $rg_pb_copy ) && [ '.', '..' ] === array_values( (array) scandir( $rg_pb_copy ) ) ) {
				rmdir( $rg_pb_copy ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
			wp_clean_plugins_cache( false );
			\YangSheep\MCP\Tools\Modules\YSModuleInstalledTokens::reset();
			\YangSheep\MCP\Tools\Modules\YSModuleInstalledTokens::all(); // 快取表的識別字重算一次（不留副本的那份）。
			$rg_reload( $rg_sec );
		}
	} else {
		$rg_skipped( '[12-F] ys-product-builder 的停用副本', '沒有啟用會註冊的 ys-product-builder（1.32.0 以上）' );
	}

	// 3：身分比完整 id（撞名整筆拒收）。
	$rg_try(
		'[11-3] post_type_owner() 回完整身分（plugin:ysmcp03-regfx-a/）',
		static function () use ( $rg_why ) {
			$o = \YangSheep\MCP\Tools\Modules\YSModuleOwnership::post_type_owner( 'ysmcp03_rfa_case' );
			return is_array( $o ) && 'plugin:ysmcp03-regfx-a/' === ( $o['id'] ?? '' ) ? true : $rg_why( $o );
		}
	);
	$rg_mu_dir  = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
	$rg_mu_made = false;
	$rg_mu_file = $rg_mu_dir . '/ysmcp03-regfx-b.php';
	$rg_sf_file = WP_PLUGIN_DIR . '/ysmcp03-regfx-a.php';
	try {
		if ( ! is_dir( $rg_mu_dir ) && wp_mkdir_p( $rg_mu_dir ) ) {
			$rg_mu_made = true;
		}
		file_put_contents( $rg_mu_file, "<?php\n// ysmcp03 sec030 自我測試暫時檔（跟外掛資料夾 ysmcp03-regfx-b 撞名），結束時刪除。\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$rg_reload( $rg_sec );
		$rg_check( '[11-3] mu-plugin ysmcp03-regfx-b.php 跟外掛資料夾 ysmcp03-regfx-b 撞名：資料夾的註冊整筆拒收（slug_collision）；A 照收', false === ( $GLOBALS['ysmcp03_regfx_result']['b'] ?? null ) && $rg_err( 'ysmcp03-regfx-b', 'slug_collision' ) && ! YSModuleRegistrations::is_registered( 'ysmcp03-regfx-b' ) && true === ( $GLOBALS['ysmcp03_regfx_result']['a'] ?? null ), $rg_why( YSModuleRegistrations::errors() ) );
		$rg_check( '[11-3] 反過來 mu-plugin 用同一個代稱註冊也拒收（slug_collision）', false === $rg_receive( $rg_mu_file, 'ysmcp03-regfx-b', [ 'contract' => 1 ] ) && $rg_err( 'ysmcp03-regfx-b', 'slug_collision' ) && ! YSModuleRegistrations::is_registered( 'ysmcp03-regfx-b' ) );
		unlink( $rg_mu_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		file_put_contents( $rg_sf_file, "<?php\n// ysmcp03 sec030 自我測試暫時檔（單檔外掛，跟外掛資料夾 ysmcp03-regfx-a 撞名），結束時刪除。\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$rg_reload( $rg_sec );
		$rg_check( '[11-3] 單檔外掛 ysmcp03-regfx-a.php 跟外掛資料夾 ysmcp03-regfx-a 撞名：拒收（slug_collision）；B 照收', false === ( $GLOBALS['ysmcp03_regfx_result']['a'] ?? null ) && $rg_err( 'ysmcp03-regfx-a', 'slug_collision' ) && true === ( $GLOBALS['ysmcp03_regfx_result']['b'] ?? null ), $rg_why( YSModuleRegistrations::errors() ) );
		unlink( $rg_sf_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	} finally {
		foreach ( [ $rg_mu_file, $rg_sf_file ] as $rg_tmp ) {
			if ( is_file( $rg_tmp ) && 0 === strpos( basename( $rg_tmp ), 'ysmcp03-regfx-' ) ) {
				unlink( $rg_tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		if ( $rg_mu_made && is_dir( $rg_mu_dir ) && [ '.', '..' ] === array_values( (array) scandir( $rg_mu_dir ) ) ) {
			rmdir( $rg_mu_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
	// 12-D：外掛資料夾只差大小寫（plugins/ysmcp03-regfx-a 與 plugins/ysmcp03-REGFX-A）→ 撞名，整筆拒收。
	$rg_case_dir = $rg_last_paths['case'];
	if ( file_exists( $rg_case_dir ) ) {
		$rg_skipped( '[12-D] 外掛資料夾只差大小寫', '檔案系統不分大小寫（建不出只差大小寫的資料夾）' );
	} else {
		$rg_case_made = false;
		try {
			$rg_case_made = wp_mkdir_p( $rg_case_dir ) && 'ysmcp03-REGFX-A' === basename( $rg_case_dir );
			$rg_reload( $rg_sec );
			$rg_try(
				'[12-D] 外掛資料夾 ysmcp03-regfx-a 旁邊多一個只差大小寫的 ysmcp03-REGFX-A：A 的註冊整筆拒收（slug_collision，訊息列出兩個變體）；B 照收',
				static function () use ( $rg_why, $rg_err, $rg_case_made ) {
					if ( ! $rg_case_made ) {
						return '建不了大小寫變體資料夾';
					}
					$msg = '';
					foreach ( YSModuleRegistrations::errors() as $row ) {
						if ( 'ysmcp03-regfx-a' === $row['slug'] && 'slug_collision' === $row['code'] ) {
							$msg = (string) $row['message'];
						}
					}
					$ids = \YangSheep\MCP\Tools\Modules\YSModuleOwnership::identities_of( 'ysmcp03-regfx-a' );
					return false === ( $GLOBALS['ysmcp03_regfx_result']['a'] ?? null ) && ! YSModuleRegistrations::is_registered( 'ysmcp03-regfx-a' ) && false !== strpos( $msg, 'ysmcp03-REGFX-A' )
						&& true === ( $GLOBALS['ysmcp03_regfx_result']['b'] ?? null ) && count( $ids ) >= 2
						? true : $rg_why( [ $GLOBALS['ysmcp03_regfx_result'] ?? null, $ids, YSModuleRegistrations::errors() ] );
				}
			);
		} finally {
			if ( $rg_case_made && is_dir( $rg_case_dir ) && [ '.', '..' ] === array_values( (array) scandir( $rg_case_dir ) ) ) {
				rmdir( $rg_case_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
			$rg_reload( $rg_sec );
		}
	}
	$rg_merged = YSModuleDetector::merge_registered(
		[ 'ysmcp03-mix' => [ 'slug' => 'ysmcp03-mix', 'kind' => 'mu', 'name' => 'mu 的', 'file' => '/mu/ysmcp03-mix.php', 'dir' => '', 'reasons' => [], 'excluded' => '', 'product' => '' ] ],
		[ 'ysmcp03-mix' => [ 'slug' => 'ysmcp03-mix', 'kind' => 'plugin', 'dir' => '/p/ysmcp03-mix', 'file' => '/p/ysmcp03-mix/a.php', 'name' => '外掛的' ] ],
		[]
	);
	$rg_check( '[11-3] merge_registered：同代稱但身分不同（mu 對外掛資料夾）不合併', [] === $rg_merged['ysmcp03-mix']['reasons'] && 'mu' === $rg_merged['ysmcp03-mix']['kind'] && ! isset( $rg_merged['ysmcp03-mix']['display_name'] ), $rg_why( $rg_merged ) );

	// 4：收集中算的模組清單、內容模型、類型判斷不留快取。
	$rg_reload( $rg_sec + [ 'a_probe' => true ] );
	$rg_try(
		'[11-4] A 的回呼在收集中問模組資訊（B 還沒註冊）：收集結束後 B 在模組清單、B 的內容模型在、B 開放的類型不再是不公開',
		static function () use ( $rg_why ) {
			$probe = $GLOBALS['ysmcp03_regfx_result']['probe'] ?? null;
			$ok    = is_array( $probe ) && isset( YSModuleDetector::modules()['ysmcp03-regfx-b'] ) && isset( YSContentModels::all()['ysmcp03-rfb-layout'] ) && ! YSPostTools::is_hidden_type( 'ysmcp03_rfb_case' )
				&& ( ! method_exists( YSModuleRegistrations::class, 'collecting' ) || ! YSModuleRegistrations::collecting() );
			return $ok ? true : $rg_why( [ $probe, array_keys( YSModuleDetector::modules() ), array_keys( YSContentModels::all() ), YSPostTools::is_hidden_type( 'ysmcp03_rfb_case' ) ] );
		}
	);

	// 5：always 不看模組清單；核對沒過但原始宣告是 always 也照樣生效。
	if ( [] === $rg_abilities ) {
		$rg_skipped( '[11-5] always 不看模組清單', '沒有 Abilities API' );
	} else {
		$rg_exclude = static function ( $out ) {
			if ( is_array( $out ) && isset( $out['ysmcp03-regfx-a'] ) ) {
				$out['ysmcp03-regfx-a']['excluded'] = 'blocklist';
			}
			return $out;
		};
		add_filter( 'ys_mcp_modules', $rg_exclude );
		try {
			$rg_reload( $rg_sec );
			$rg_try(
				'[11-5] A 被排除在模組清單外：A 宣告 always 的 item-update 照樣永遠要核准、只有管理員能核准；B 宣告 always 的 A 工具（B 認領不到）也照樣永遠要核准',
				static function () use ( $rg_why ) {
					$ok = ! YSModuleRegistrations::is_active( 'ysmcp03-regfx-a' ) && YSModuleRegistrations::always_approval( 'ysmcp03-regfx-a/item-update' ) && YSAbilityPolicy::is_always_approval( wp_get_ability( 'ysmcp03-regfx-a/item-update' ) )
						&& \YangSheep\MCP\Policy\YSApprovalRules::admin_only_ability( 'ysmcp03-regfx-a/item-update' ) && YSAbilityPolicy::MODE_APPROVAL === YSAbilityPolicy::sanitize_mode( 'ysmcp03-regfx-a/item-update', 'auto' )
						&& YSModuleRegistrations::always_approval( 'ysmcp03-regfx-a/item-get' ) && ! YSModuleRegistrations::always_approval( 'ysmcp03-regfx-a/item-delete' );
					return $ok ? true : $rg_why( [ YSModuleRegistrations::is_active( 'ysmcp03-regfx-a' ), YSModuleRegistrations::ability_approval( 'ysmcp03-regfx-a/item-update' ), YSModuleRegistrations::ability_approval( 'ysmcp03-regfx-a/item-get' ) ] );
				}
			);
		} finally {
			remove_filter( 'ys_mcp_modules', $rg_exclude );
		}
	}

	// 7：錯誤紀錄不露主機絕對路徑。
	$rg_reload( $rg_sec + [ 'a_throw_path' => true ] );
	$rg_try(
		'[11-7] 回呼拋出帶絕對路徑的例外：錯誤紀錄與後台資料換成相對路徑（plugins/…、…/檔名），不含 ABSPATH、WP_PLUGIN_DIR、WP_CONTENT_DIR，WordPress 以外的路徑（/opt/…、C:\\…）也換掉；網址不動',
		static function () use ( $rg_why ) {
			$msg = '';
			foreach ( YSModuleRegistrations::errors() as $row ) {
				if ( 'exception' === $row['code'] && 'ysmcp03-regfx-a' === $row['slug'] ) {
					$msg = (string) $row['message'];
				}
			}
			$json = (string) wp_json_encode( YSModuleRegistrations::admin_data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			foreach ( [ ABSPATH, WP_PLUGIN_DIR, WP_CONTENT_DIR ] as $abs ) {
				$abs = rtrim( str_replace( '\\', '/', (string) $abs ), '/' );
				if ( '' !== $abs && ( false !== strpos( $msg, $abs ) || false !== strpos( $json, $abs ) ) ) {
					return '含主機路徑：' . $msg;
				}
			}
			return false !== strpos( $msg, 'plugins/ysmcp03-regfx-a/ysmcp03-regfx-a.php' ) && false !== strpos( $msg, '…/ysmcp03-nowhere.php' )
				&& false !== strpos( $msg, '…/ysmcp03-x.php' ) && false === strpos( $msg, 'ysmcp03-outside' ) && false !== strpos( $msg, '…/ysmcp03-w.php' ) && false === strpos( $msg, 'ysmcp03-win' )
				&& false !== strpos( $msg, 'https://example.com/ysmcp03/keep/url' )
				? true : $rg_why( $msg );
		}
	);

	// 10：符號連結裝的外掛。
	if ( ! $rg_c_ok ) {
		$rg_skipped( '[11-10] 符號連結裝的外掛', '這台主機建不了符號連結' );
	} else {
		$rg_reload( $rg_sec + [ 'c' => [ 'slug' => 'ysmcp03-regfx-c', 'args' => [ 'contract' => 1, 'post_types' => [ 'ysmcp03_rfc_case' ] ] ] ] );
		$rg_try(
			'[11-10] 符號連結裝的外掛（檔名是真實路徑）：用 $wp_plugin_paths 對回外掛資料夾，註冊照收、來源是 plugins/ysmcp03-regfx-c/…、自己的文章類型認得出',
			static function () use ( $rg_why, $rg_c_file ) {
				$c     = YSModuleRegistrations::module( 'ysmcp03-regfx-c' );
				$owner = \YangSheep\MCP\Tools\Modules\YSModuleOwnership::owner_of_file( $rg_c_file );
				return true === ( $GLOBALS['ysmcp03_regfx_result']['c'] ?? null ) && is_array( $c ) && 0 === strpos( (string) $c['source'], 'plugins/ysmcp03-regfx-c/' ) && [ 'ysmcp03_rfc_case' ] === $c['post_types'] && 'plugin:ysmcp03-regfx-c/' === ( $owner['id'] ?? '' )
					? true : $rg_why( [ $GLOBALS['ysmcp03_regfx_result']['c'] ?? null, $c['source'] ?? null, $c['post_types'] ?? null, $c['rejected'] ?? null, $owner, YSModuleRegistrations::errors() ] );
			}
		);
		// 12-J：後台頁快照的歸屬用 YSModuleOwnership（符號連結對回外掛資料夾、比完整身分）。
		$rg_try(
			'[12-J] 後台頁快照：符號連結裝的外掛 C 的選單頁（回呼在真實路徑）算到 C 身上；admin_pages_of(ysmcp03-regfx-c) 讀快照看得到',
			static function () use ( $rg_why ) {
				if ( ! function_exists( 'get_plugin_page_hookname' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$key       = YSModuleRegistry::SNAPSHOT_KEY;
				$prev_snap = \YangSheep\MCP\Database\YSCacheStore::get( $key );
				$had_menu  = array_key_exists( 'menu', $GLOBALS );
				$had_sub   = array_key_exists( 'submenu', $GLOBALS );
				$prev_menu = $GLOBALS['menu'] ?? null;
				$prev_sub  = $GLOBALS['submenu'] ?? null;
				$GLOBALS['menu']    = [ [ 'ysmcp03 C 頁', 'manage_options', 'ysmcp03-regfx-c-page' ] ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 測試中暫時換，finally 換回
				$GLOBALS['submenu'] = []; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$hook               = get_plugin_page_hookname( 'ysmcp03-regfx-c-page', '' );
				add_action( $hook, 'ysmcp03_regfx_c_page' );
				try {
					\YangSheep\MCP\Database\YSCacheStore::delete( $key );
					YSModuleRegistry::snapshot_admin_pages();
					$pages = YSModuleRegistry::admin_pages_of( 'ysmcp03-regfx-c' );
				} finally {
					remove_action( $hook, 'ysmcp03_regfx_c_page' );
					if ( $had_menu ) {
						$GLOBALS['menu'] = $prev_menu; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
					} else {
						unset( $GLOBALS['menu'] );
					}
					if ( $had_sub ) {
						$GLOBALS['submenu'] = $prev_sub; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
					} else {
						unset( $GLOBALS['submenu'] );
					}
					if ( null === $prev_snap ) {
						\YangSheep\MCP\Database\YSCacheStore::delete( $key );
					} else {
						\YangSheep\MCP\Database\YSCacheStore::set( $key, $prev_snap );
					}
				}
				return 'snapshot' === ( $pages['source'] ?? '' ) && in_array( 'ysmcp03-regfx-c-page', array_column( (array) ( $pages['pages'] ?? [] ), 'slug' ), true ) ? true : $rg_why( $pages );
			}
		);
	}

	// 12-K：符號連結裝的 mu-plugin（子資料夾、根目錄 .php 檔）與佈景認得出歸屬。
	$rg_k_ok      = false;
	$rg_k         = $rg_last_paths;
	$rg_k_mu_made = false;
	if ( function_exists( 'symlink' ) && ! is_dir( $rg_mu_dir ) && wp_mkdir_p( $rg_mu_dir ) ) {
		$rg_k_mu_made = true; // 站上本來沒有 mu-plugins：測完（空的話）刪掉。
	}
	if ( function_exists( 'symlink' ) && is_dir( $rg_mu_dir ) ) {
		$rg_k_mu_file  = $rg_k['mu_real'] . '/ysmcp03-regfx-mu.php';
		$rg_k_mu2_file = $rg_k['mu_real2'] . '/ysmcp03-regfx-mu2.php';
		$rg_k_th_file  = $rg_k['th_real'] . '/ysmcp03-regfx-t.php';
		$rg_k_note     = "<?php\n// ysmcp03 last030 自我測試暫時檔（符號連結裝的 mu-plugin／佈景），結束時刪除。\n";
		try {
			$rg_k_ok = wp_mkdir_p( $rg_k['mu_real'] ) && wp_mkdir_p( $rg_k['mu_real2'] ) && wp_mkdir_p( $rg_k['th_real'] )
				&& false !== file_put_contents( $rg_k_mu_file, $rg_k_note ) && false !== file_put_contents( $rg_k_mu2_file, $rg_k_note ) && false !== file_put_contents( $rg_k_th_file, $rg_k_note ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				&& @symlink( $rg_k['mu_real'], $rg_k['mu_link'] ) && @symlink( $rg_k_mu2_file, $rg_k['mu_flink'] ) && @symlink( $rg_k['th_real'], $rg_k['th_link'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $rg_k_ok ) {
				$rg_skipped( '[12-K] 符號連結裝的 mu-plugin 與佈景', '這台主機建不了符號連結' );
			} else {
				$rg_reload( $rg_sec );
				if ( method_exists( \YangSheep\MCP\Tools\Modules\YSModuleOwnership::class, 'reset' ) ) {
					\YangSheep\MCP\Tools\Modules\YSModuleOwnership::reset();
				}
				$rg_try(
					'[12-K] 符號連結裝的 mu-plugin：子資料夾（mu-plugins/ysmcp03-regfx-mu → 真實資料夾）與根目錄檔（mu-plugins/ysmcp03-regfx-mu2.php → 真實檔）的真實路徑對回 mu-plugins，身分與相對路徑正確、註冊照收',
					static function () use ( $rg_why, $rg_receive, $rg_k_mu_file, $rg_k_mu2_file ) {
						$o1  = \YangSheep\MCP\Tools\Modules\YSModuleOwnership::owner_of_file( $rg_k_mu_file );
						$o2  = \YangSheep\MCP\Tools\Modules\YSModuleOwnership::owner_of_file( $rg_k_mu2_file );
						$rel = \YangSheep\MCP\Tools\Modules\YSModuleOwnership::relative( $rg_k_mu_file );
						$r1  = $rg_receive( $rg_k_mu_file, 'ysmcp03-regfx-mu', [ 'contract' => 1 ] );
						$r2  = $rg_receive( $rg_k_mu2_file, 'ysmcp03-regfx-mu2', [ 'contract' => 1 ] );
						return 'mu:ysmcp03-regfx-mu' === ( $o1['id'] ?? '' ) && 'mu:ysmcp03-regfx-mu2' === ( $o2['id'] ?? '' ) && 'mu-plugins/ysmcp03-regfx-mu/ysmcp03-regfx-mu.php' === $rel && true === $r1 && true === $r2
							? true : $rg_why( [ $o1, $o2, $rel, $r1, $r2, YSModuleRegistrations::errors() ] );
					}
				);
				if ( count( (array) ( $GLOBALS['wp_theme_directories'] ?? [] ) ) > 1 ) {
					$rg_skipped( '[12-K] 符號連結裝的佈景', '站上註冊了多個佈景目錄（切佈景代稱會查 theme_roots transient，不在測試裡碰）' );
				} else {
					$rg_theme = static fn() => 'ysmcp03-regfx-theme';
					add_filter( 'stylesheet', $rg_theme );
					try {
						if ( method_exists( \YangSheep\MCP\Tools\Modules\YSModuleOwnership::class, 'reset' ) ) {
							\YangSheep\MCP\Tools\Modules\YSModuleOwnership::reset();
						}
						$rg_try(
							'[12-K] 符號連結裝的佈景（themes/ysmcp03-regfx-theme → 真實資料夾；只在這個程序把目前佈景換成它）：真實路徑對回 themes，身分 theme:ysmcp03-regfx-theme、註冊照收',
							static function () use ( $rg_why, $rg_receive, $rg_k_th_file ) {
								$o   = \YangSheep\MCP\Tools\Modules\YSModuleOwnership::owner_of_file( $rg_k_th_file );
								$rel = \YangSheep\MCP\Tools\Modules\YSModuleOwnership::relative( $rg_k_th_file );
								$r   = $rg_receive( $rg_k_th_file, 'theme-ysmcp03-regfx-theme', [ 'contract' => 1 ] );
								return 'theme:ysmcp03-regfx-theme' === ( $o['id'] ?? '' ) && 'themes/ysmcp03-regfx-theme/ysmcp03-regfx-t.php' === $rel && true === $r
									? true : $rg_why( [ $o, $rel, $r, YSModuleRegistrations::errors() ] );
							}
						);
					} finally {
						remove_filter( 'stylesheet', $rg_theme );
						if ( method_exists( \YangSheep\MCP\Tools\Modules\YSModuleOwnership::class, 'reset' ) ) {
							\YangSheep\MCP\Tools\Modules\YSModuleOwnership::reset();
						}
					}
				}
			}
		} finally {
			foreach ( [ 'mu_link', 'mu_flink', 'th_link' ] as $rg_k_name ) {
				if ( is_link( $rg_k[ $rg_k_name ] ) && 0 === strpos( basename( $rg_k[ $rg_k_name ] ), 'ysmcp03-regfx-' ) ) {
					unlink( $rg_k[ $rg_k_name ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
			foreach ( [ $rg_k_mu_file, $rg_k_mu2_file, $rg_k_th_file ] as $rg_k_file ) {
				if ( is_file( $rg_k_file ) && ! is_link( $rg_k_file ) && 0 === strpos( basename( dirname( $rg_k_file ) ), 'ysmcp03-regfx-real-' ) ) {
					unlink( $rg_k_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
			foreach ( [ 'mu_real', 'mu_real2', 'th_real' ] as $rg_k_name ) {
				$rg_k_dir = $rg_k[ $rg_k_name ];
				if ( is_dir( $rg_k_dir ) && ! is_link( $rg_k_dir ) && 0 === strpos( basename( $rg_k_dir ), 'ysmcp03-regfx-real-' ) && [ '.', '..' ] === array_values( (array) scandir( $rg_k_dir ) ) ) {
					rmdir( $rg_k_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				}
			}
			if ( $rg_k_mu_made && is_dir( $rg_mu_dir ) && [ '.', '..' ] === array_values( (array) scandir( $rg_mu_dir ) ) ) {
				rmdir( $rg_mu_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
			$rg_reload( $rg_sec );
		}
	} else {
		$rg_skipped( '[12-K] 符號連結裝的 mu-plugin 與佈景', function_exists( 'symlink' ) ? '沒有 mu-plugins 資料夾' : '這台主機建不了符號連結' );
	}
} finally {
	// ─── 清理：只刪自己建的 ───
	$GLOBALS['ysmcp03_regfx'] = [];
	unregister_post_type( 'ysmcp03_rfc_case' );
	if ( is_link( $rg_c_link ) && 'ysmcp03-regfx-c' === basename( $rg_c_link ) ) {
		unlink( $rg_c_link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}
	if ( is_file( $rg_c_file ) && ! is_link( $rg_c_real ) && 'ysmcp03-regfx-real-c' === basename( dirname( $rg_c_file ) ) ) {
		unlink( $rg_c_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
	}
	if ( is_dir( $rg_c_real ) && ! is_link( $rg_c_real ) && 'ysmcp03-regfx-real-c' === basename( $rg_c_real ) && [ '.', '..' ] === array_values( (array) scandir( $rg_c_real ) ) ) {
		rmdir( $rg_c_real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
	if ( isset( $GLOBALS['wp_plugin_paths'] ) && is_array( $GLOBALS['wp_plugin_paths'] ) ) {
		foreach ( array_keys( $GLOBALS['wp_plugin_paths'] ) as $rg_pp ) {
			if ( 'ysmcp03-regfx-c' === basename( (string) $rg_pp ) ) {
				unset( $GLOBALS['wp_plugin_paths'][ $rg_pp ] );
			}
		}
	}
	foreach ( (array) ( $rg_sec_tables ?? [] ) as $rg_t ) {
		if ( 0 === strpos( (string) $rg_t, $wpdb->prefix . 'ysmcp03_' ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rg_t ) ) === $rg_t ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( "DROP TABLE `{$rg_t}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
	foreach ( $rg_abilities as $rg_name ) {
		if ( function_exists( 'wp_unregister_ability' ) && wp_get_ability( $rg_name ) ) {
			wp_unregister_ability( $rg_name );
		}
	}
	foreach ( [ 'ysmcp03_rfa_case', 'ysmcp03_rfa_page', 'ysmcp03_rfb_case' ] as $rg_type ) {
		unregister_post_type( $rg_type );
	}
	foreach ( [ 'ysmcp03_regfx_a_settings', 'ysmcp03_regfx_a_api_key', 'ysmcp03_regfx_a_readonly' ] as $rg_opt ) {
		if ( 0 === strpos( $rg_opt, 'ysmcp03_' ) ) {
			delete_option( $rg_opt );
		}
	}
	if ( 0 === strpos( $rg_table, $wpdb->prefix . 'ysmcp03_' ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rg_table ) ) === $rg_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DROP TABLE `{$rg_table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
	foreach ( $rg_files as $rg_key => $rg_file ) {
		if ( is_file( $rg_file ) && 0 === strpos( basename( dirname( $rg_file ) ), 'ysmcp03-regfx-' ) ) {
			unlink( $rg_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		if ( is_dir( $rg_dirs[ $rg_key ] ) && [ '.', '..' ] === array_values( (array) scandir( $rg_dirs[ $rg_key ] ) ) ) {
			rmdir( $rg_dirs[ $rg_key ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
	YSModuleRegistrations::reset( true );
	$rg_left = array_values( array_filter( array_merge( array_values( $rg_dirs ), $rg_sec_paths ), static fn( $p ) => file_exists( $p ) || is_link( $p ) ) );
	foreach ( array_merge( [ $rg_table ], array_values( (array) ( $rg_sec_tables ?? [] ) ) ) as $rg_t ) {
		if ( null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rg_t ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rg_left[] = $rg_t;
		}
	}
	$rg_check( '[清理] 暫時模組資料夾（含符號連結 C 與真實資料夾）、撞名暫時檔、測試 option、測試資料表都刪掉', [] === $rg_left && false === get_option( 'ysmcp03_regfx_a_settings' ), implode( ',', array_map( 'basename', $rg_left ) ) );
}

echo "\n合計：{$rg_pass} 通過，{$rg_fail} 失敗，{$rg_skip} 略過\n";
exit( $rg_fail > 0 ? 1 : 0 );
