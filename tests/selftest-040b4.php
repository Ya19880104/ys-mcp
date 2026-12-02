<?php
/**
 * YS MCP 0.4.0-beta.4 自我測試：GreenShift 區塊的保留前綴一樣嚴、舊 GreenShift 全域類別不放行、模組前台 CSS 類別的警告、假模組 ys-acme 的 SKILLS 回歸（有設計物件屬性的範例）。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-040b4.php --user=<管理員>
 * 再用 --skip-plugins=greenshift-animation-and-page-builder-blocks 跑一次（沒載入 GreenShift 時，GreenShift 寫入工具那幾項略過，其他照跑）。
 * 涵蓋（編號＝測項分組）：
 * 1 greenshift-blocks/* 的 className 與 dynamicGClasses（type=data 的不算）也套保留前綴規則：不是模組宣告的 style_classes（含修飾類別）
 *   拒收 ys_mcp_block_attrs_invalid（details 的 rule=module_reserved_prefix）；宣告的照收；被排除的模組一律拒收；
 *   block-insert（check_markup）、block-update 的 attributes（validate_attrs）同一條規則。
 * 2 舊 GreenShift 全域類別（模擬 0.3.0-beta.6 以前建的、保留前綴開頭的全域類別）：新內容用到拒收，訊息寫明是 GreenShift 全域類別；
 *   舊內容沒改只警告、改了區塊但類別沒動只警告、另外新增一段用同一個拒收、刪除不擋；markup-validate 回錯誤；
 *   GreenShift 寫入工具（page-create、page-write、block-update）同一條規則。
 * 3 非 GreenShift 區塊的規則照舊（beta.3）。
 * 4 非 GreenShift 區塊的 className 用了模組前台 CSS 的類別（不在保留前綴底下、不是宣告的 style_classes）：警告不拒收，
 *   訊息寫模組、檔案、「這是模組 render 輸出的類別」、module-block-example；舊內容就有的不再警告；WordPress 自己的類別不看。
 * 5 假模組回歸：自造夾具 tests/fixtures/acme-module/skills-b（examples/*.json 20 個、.md 有區塊標記的 fence 10 段）全部沒有錯誤（印出警告）；
 *   .md 標「反例」的 fence 拒收（不算定義）；acmeDesign 範例聯集以外的子鍵（allSlideSubs、box、title）拒收；
 *   d.color=red 會不會被拒照實印出（值域由模組自己的 render 處理，YS MCP 不擋）。
 * V 版本與文件。
 * 自建的東西一律帶 ysmcp03 前綴：暫時模組資料夾 wp-content/plugins/ysmcp03-040b4-acme（假模組夾具區塊改命名空間 ysmcp03ac4/）、
 * ysmcp03-040b4-sty（類別前綴 ysmcp03s4-）、ysmcp03-040b4-exc（類別前綴 ysmcp03x4-，第 1 段被 ys_mcp_modules 排除），都沒有外掛標頭、
 * 區塊只在這個程序註冊；草稿 ysmcp03-040b4-*；gspb_global_settings 暫時加一個舊式全域類別 ysmcp03s4-legacy，第 2 段結束與 finally 都還原。
 * SKILLS 索引只在這個程序換成假模組的（不寫快取表）。結束時讀回比對：wp_options 名稱跟測前一樣、gspb_global_settings 原值一樣、
 * 沒有留下文章、暫時資料夾與快取列都刪乾淨。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（還沒修）新方法不存在時，該項以例外或不符記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsReadTools;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;
use YangSheep\MCP\Tools\Modules\YSModuleBlockRules;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;

$v4_fail  = 0;
$v4_pass  = 0;
$v4_skip  = 0;
$v4_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$v4_fail, &$v4_pass ): void {
	if ( $ok ) {
		++$v4_pass;
		echo "PASS  {$label}\n";
	} else {
		++$v4_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$v4_try     = static function ( string $label, callable $fn ) use ( $v4_check ): void {
	try {
		$r = $fn();
		$v4_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$v4_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$v4_skipped = static function ( string $label, string $why ) use ( &$v4_skip ): void {
	++$v4_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$v4_json    = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$v4_read    = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$v4_put     = static function ( string $path, string $body ): bool {
	return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};
$v4_call    = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};
$v4_set_static = static function ( string $class, string $prop, $value ): void {
	$p = new \ReflectionProperty( $class, $prop );
	if ( PHP_VERSION_ID < 80100 ) {
		$p->setAccessible( true );
	}
	$p->setValue( null, $value );
};

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$v4_phrase   = '這個欄位區塊不認得，不會生效';
$v4_front_ph = '這是模組 render 輸出的類別';
$v4_admin    = get_current_user_id();
$v4_slug     = 'ysmcp03-040b4-acme';
$v4_dir      = WP_PLUGIN_DIR . '/' . $v4_slug;
$v4_sty_slug = 'ysmcp03-040b4-sty';
$v4_sty_dir  = WP_PLUGIN_DIR . '/' . $v4_sty_slug;
$v4_exc_slug = 'ysmcp03-040b4-exc';
$v4_exc_dir  = WP_PLUGIN_DIR . '/' . $v4_exc_slug;
$v4_fixture  = YS_MCP_PLUGIN_DIR . 'tests/fixtures/acme-module/';
$v4_fx_skill = $v4_fixture . 'skills-b/';
$v4_ns_from  = 'ys-acme/';
$v4_ns_to    = 'ysmcp03ac4/';
$v4_blocks   = []; // 這個程序註冊的區塊名。
$v4_posts    = [];
$v4_index    = null;
$v4_prefix   = 'acme-';
$v4_legacy   = 'ysmcp03s4-legacy';
$v4_skill_md = [ 'acme-catalog-data.md', 'acme-design-rules.md', 'acme-hero-slider.md', 'acme-photo-carousel.md', 'acme-product-blocks.md', 'acme-site-rules.md', 'acme-theme-notes.md' ];
$v4_skill_js = [ 'examples/hero-slider.json', 'examples/photo-carousel.json', 'examples/product-blocks.json' ];
$v4_gs_on    = YSGsEnvironment::available() && \WP_Block_Type_Registry::get_instance()->is_registered( 'greenshift-blocks/element' );
$v4_gs_raw   = YSGsEnvironment::raw_option(); // gspb_global_settings 測前原值（null＝沒有這個 option）。

foreach ( [ $v4_dir, $v4_sty_dir, $v4_exc_dir ] as $v4_d ) {
	if ( file_exists( $v4_d ) || is_link( $v4_d ) ) {
		echo "FAIL  暫時資料夾已存在（上次沒清乾淨？）：{$v4_d}，停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
if ( \WP_Block_Type_Registry::get_instance()->is_registered( 'ysmcp03ac4/hero-slider' ) ) {
	echo "FAIL  區塊 ysmcp03ac4/hero-slider 已經註冊（不是這個測試建的），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( ! is_readable( $v4_fixture . 'blocks.json' ) ) {
	echo "FAIL  讀不到夾具 {$v4_fixture}blocks.json，停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( isset( YSGsEnvironment::global_map()[ $v4_legacy ] ) ) {
	echo "FAIL  gspb_global_settings 已經有 {$v4_legacy}（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$v4_left_sql  = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( 'ysmcp03-040b4' ) . '%' ); // phpcs:ignore WordPress.DB
$v4_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$v4_opt_names = (array) $wpdb->get_col( $v4_opt_sql ); // phpcs:ignore WordPress.DB
$v4_posts_all = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $v4_left_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有標題含 ysmcp03-040b4 的文章（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

// ─── gspb_global_settings 原樣寫回或改寫（同 selftest-030b7 的作法：直接改 option 列、清 option 快取、讀回比對）───
$v4_gs_write = static function ( ?string $raw ): bool {
	global $wpdb;
	if ( null === $raw ) {
		$wpdb->delete( $wpdb->options, [ 'option_name' => YSGsEnvironment::OPTION ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	} elseif ( null === YSGsEnvironment::raw_option() ) {
		$wpdb->insert( $wpdb->options, [ 'option_name' => YSGsEnvironment::OPTION, 'option_value' => $raw, 'autoload' => 'auto' ], [ '%s', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->update( $wpdb->options, [ 'option_value' => $raw ], [ 'option_name' => YSGsEnvironment::OPTION ], [ '%s' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	wp_cache_delete( YSGsEnvironment::OPTION, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return YSGsEnvironment::raw_option() === $raw;
};
// 測前原值加一個舊式全域類別（保留前綴 ysmcp03s4- 開頭、模組沒宣告；模擬 0.3.0-beta.6 以前建的）。
$v4_gs_with_legacy = static function () use ( $v4_gs_raw, $v4_legacy ): string {
	$settings                     = YSGsEnvironment::settings( $v4_gs_raw );
	$classes                      = isset( $settings['global_classes'] ) && is_array( $settings['global_classes'] ) ? $settings['global_classes'] : [];
	$classes[]                    = [
		'value' => $v4_legacy,
		'label' => $v4_legacy,
		'type'  => 'preset',
		'css'   => '.' . $v4_legacy . '{padding:0}',
	];
	$settings['global_classes'] = $classes;
	return maybe_serialize( $settings );
};

// ─── 暫時模組的主檔（沒有外掛標頭；只 include 進這個程序）───
$v4_main = static function ( string $slug, string $key ): string {
	return "<?php\n/**\n * ysmcp03 自我測試的暫時模組（tests/selftest-040b4.php 建立、結束時刪除；沒有外掛標頭）。\n */\n"
		. "defined( 'ABSPATH' ) || exit;\n\n"
		. "add_action(\n\t'ys_mcp_register',\n\tstatic function ( \$registrar ) {\n"
		. "\t\t\$cfg = \$GLOBALS['ysmcp03_v4_cfg_{$key}'] ?? null;\n"
		. "\t\tif ( is_array( \$cfg ) ) {\n\t\t\t\$GLOBALS['ysmcp03_v4_result']['{$key}'] = \$registrar->module( '{$slug}', \$cfg );\n\t\t}\n\t}\n);\n";
};
$v4_block_json = static function ( string $name, array $extra ): string {
	return (string) wp_json_encode(
		array_merge(
			[
				'$schema'    => 'https://schemas.wp.org/trunk/block.json',
				'apiVersion' => 3,
				'name'       => $name,
				'title'      => 'ysmcp03 ' . $name,
				'category'   => 'widgets',
			],
			$extra
		),
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
	);
};
$v4_sty_cfg = [
	'contract'       => 1,
	'name'           => 'ysmcp03 040b4 樣式模組',
	'class_prefixes' => [ 'ysmcp03s4-' ],
	'style_classes'  => [
		'ysmcp03s4-card' => [
			'description' => '卡片（可以手寫在 className）',
			'modifiers'   => [ 'ysmcp03s4-card--wide' ],
		],
	],
];
$v4_exc_cfg = [
	'contract'       => 1,
	'name'           => 'ysmcp03 040b4 會被排除的模組',
	'class_prefixes' => [ 'ysmcp03x4-' ],
	'style_classes'  => [
		'ysmcp03x4-box' => [ 'description' => '盒子（模組在清單裡時可以手寫）' ],
	],
];
$v4_exclude = static function ( $modules ) use ( $v4_exc_slug ) {
	if ( is_array( $modules ) && isset( $modules[ $v4_exc_slug ] ) ) {
		$modules[ $v4_exc_slug ]['excluded'] = 'ysmcp03-test';
	}
	return $modules;
};
$v4_inject = static function () use ( &$v4_index, $v4_set_static ): void {
	if ( is_array( $v4_index ) ) {
		$v4_set_static( YSSkillRepository::class, 'index', $v4_index );
		$v4_set_static( YSSkillRepository::class, 'verified', true );
	}
};
$v4_reload = static function () use ( &$v4_prefix, $v4_sty_cfg, $v4_exc_cfg, $v4_inject ): void {
	$GLOBALS['ysmcp03_v4_cfg_acme'] = [
		'contract'       => 1,
		'name'           => 'ysmcp03 040b4 假模組夾具',
		'class_prefixes' => [ $v4_prefix ],
	];
	$GLOBALS['ysmcp03_v4_cfg_sty']  = $v4_sty_cfg;
	$GLOBALS['ysmcp03_v4_cfg_exc']  = $v4_exc_cfg;
	$GLOBALS['ysmcp03_v4_result']   = [];
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleBlockRules::reset();
	YSModuleRegistrations::collect();
	$v4_inject();
};
$v4_v     = static fn( string $name, array $attrs, ?array $touched = null, ?array $old = null ): array => YSBlockTools::validate_attrs( $name, $attrs, $touched ?? array_keys( $attrs ), $old );
$v4_cc    = static fn( string $content, array $opts = [] ) => YSBlockTools::check_content( $content, $opts );
$v4_has   = static fn( array $rows, string $needle ): bool => [] !== array_filter( $rows, static fn( $r ) => false !== strpos( is_array( $r ) ? (string) ( $r['message'] ?? '' ) : (string) $r, $needle ) );
$v4_err   = static fn( $r ): bool => is_wp_error( $r ) && 'ys_mcp_block_attrs_invalid' === $r->get_error_code();
$v4_msg   = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_message() : '';
$v4_rules = static function ( $r ): array {
	$data = is_wp_error( $r ) ? $r->get_error_data() : null;
	return is_array( $data ) ? array_values( array_filter( array_map( static fn( $d ) => is_array( $d ) ? (string) ( $d['rule'] ?? '' ) : '', (array) ( $data['details'] ?? [] ) ) ) ) : [];
};
$v4_warns = static fn( $r ): array => is_array( $r ) ? array_values( (array) ( $r['warnings'] ?? [] ) ) : [];
$v4_codes = static fn( array $rows ): array => array_values( array_unique( array_map( static fn( $r ) => (string) ( is_array( $r ) ? ( $r['code'] ?? '' ) : '' ), $rows ) ) );
$v4_para  = static fn( string $cls, string $text ): string => '<!-- wp:paragraph ' . serialize_block_attributes( [ 'className' => $cls ] ) . ' --><p class="' . esc_attr( $cls ) . '">' . $text . '</p><!-- /wp:paragraph -->';
$v4_plain = static fn( string $text ): string => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
// GreenShift element 區塊（id 不同才不會被當成同一個；extra 例 dynamicGClasses、tag）。
$v4_gs    = static function ( string $classes, string $id = 'gsbp-v4a0001', array $extra = [] ): string {
	$attrs = [
		'id'      => $id,
		'localId' => $id,
	];
	if ( '' !== $classes ) {
		$attrs['className'] = $classes;
	}
	$attrs = array_merge( $attrs, $extra );
	return '<!-- wp:greenshift-blocks/element ' . serialize_block_attributes( $attrs ) . ' --><div class="' . esc_attr( trim( $id . ' ' . $classes ) ) . '"></div><!-- /wp:greenshift-blocks/element -->';
};
$v4_dgc   = static fn( string $value, string $type = 'local' ): array => [
	'dynamicGClasses' => [
		[
			'value' => $value,
			'type'  => $type,
			'label' => $value,
		],
	],
];
$v4_blk   = static fn( string $name, array $attrs ): string => '<!-- wp:' . $name . ( [] === $attrs ? '' : ' ' . serialize_block_attributes( $attrs ) ) . ' /-->';
$v4_slide = static fn( array $slide, array $slider = [] ): string => '<!-- wp:ysmcp03ac4/hero-slider ' . serialize_block_attributes( array_merge( [ 'kind' => 'text' ], $slider ) ) . ' -->' . "\n" . $v4_blk( 'ysmcp03ac4/hero-slide', $slide ) . "\n" . '<!-- /wp:ysmcp03ac4/hero-slider -->';
// 測試自己的 fence 抽取（不靠被測的實作）：``` 開頭到 ``` 結尾，資訊字串照原樣。
$v4_fences = static function ( string $text ): array {
	$out = [];
	if ( preg_match_all( '/^```([^\n]*)\n(.*?)^```[ \t]*$/ms', $text, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $hit ) {
			$out[] = [
				'info' => trim( (string) $hit[1] ),
				'body' => (string) $hit[2],
			];
		}
	}
	return $out;
};

try {
	// ═══════════════ 0. 前提：暫時模組、區塊、SKILLS 索引 ═══════════════
	$v4_fix = json_decode( str_replace( $v4_ns_from, $v4_ns_to, (string) file_get_contents( $v4_fixture . 'blocks.json' ) ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	if ( ! is_array( $v4_fix ) || ! is_array( $v4_fix['blocks'] ?? null ) ) {
		throw new \RuntimeException( '夾具 blocks.json 解不開' );
	}
	$v4_made = $v4_put( $v4_dir . '/' . $v4_slug . '.php', $v4_main( $v4_slug, 'acme' ) )
		&& $v4_put( $v4_dir . '/assets/css/front.css', ".acme-slide-photo{margin:0}\n.ysmcp03a4-slide-photo{margin:0}\n" )
		&& $v4_put( $v4_sty_dir . '/' . $v4_sty_slug . '.php', $v4_main( $v4_sty_slug, 'sty' ) )
		// ysmcp03f4-sec 不在任何保留前綴底下（第 4 段）；alignwide、is-style-ysmcp03f4 是 WordPress 自己的類別（不警告）。
		&& $v4_put( $v4_sty_dir . '/assets/css/front.css', ".ysmcp03s4-card{margin:0}\n.ysmcp03s4-card--wide{width:100%}\n.ysmcp03s4-inner{padding:0}\n.ysmcp03f4-sec{padding:0}\n.ysmcp03f4-sec .alignwide{margin:0}\n.is-style-ysmcp03f4{color:red}\n" )
		&& $v4_put( $v4_exc_dir . '/' . $v4_exc_slug . '.php', $v4_main( $v4_exc_slug, 'exc' ) )
		&& $v4_put( $v4_exc_dir . '/assets/css/front.css', ".ysmcp03x4-box{margin:0}\n" );
	// 假模組夾具的區塊（命名空間換成 ysmcp03ac4/）。
	foreach ( $v4_fix['blocks'] as $v4_name => $v4_row ) {
		$v4_extra = [ 'attributes' => (array) $v4_row['attributes'] ];
		foreach ( [ 'parent', 'ancestor', 'allowedBlocks', 'supports', 'example' ] as $v4_k ) {
			if ( isset( $v4_row[ $v4_k ] ) ) {
				$v4_extra[ $v4_k ] = $v4_row[ $v4_k ];
			}
		}
		$v4_made = $v4_made && $v4_put( $v4_dir . '/blocks/acme-' . substr( (string) $v4_name, strlen( $v4_ns_to ) ) . '/block.json', $v4_block_json( (string) $v4_name, $v4_extra ) );
	}
	// SKILLS：夾具 skills-b 的檔（只換命名空間）。
	foreach ( array_merge( $v4_skill_md, $v4_skill_js ) as $v4_rel ) {
		$v4_src  = (string) file_get_contents( $v4_fx_skill . $v4_rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$v4_made = $v4_made && '' !== $v4_src && $v4_put( $v4_dir . '/ys-mcp-skills/' . $v4_rel, str_replace( $v4_ns_from, $v4_ns_to, $v4_src ) );
	}
	if ( ! $v4_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	require_once $v4_dir . '/' . $v4_slug . '.php';
	require_once $v4_sty_dir . '/' . $v4_sty_slug . '.php';
	require_once $v4_exc_dir . '/' . $v4_exc_slug . '.php';
	foreach ( (array) glob( $v4_dir . '/blocks/*', GLOB_ONLYDIR ) as $v4_bdir ) {
		$v4_type = register_block_type( (string) $v4_bdir );
		if ( $v4_type instanceof \WP_Block_Type ) {
			$v4_blocks[] = $v4_type->name;
		}
	}
	// 在 init 之後註冊的區塊不會自動加上 supports 的屬性（className 等），補跑一次（只補沒有的屬性）。
	if ( class_exists( '\WP_Block_Supports' ) ) {
		\WP_Block_Supports::init();
	}
	// SKILLS 索引：只放假模組夾具的 skills 資料夾（假模組不是啟用中的外掛，roots() 看不到）。
	$v4_index = YSSkillRepository::build(
		[
			[
				'id'     => 'plugin:' . $v4_slug,
				'layer'  => 'module',
				'rank'   => 2,
				'dir'    => $v4_dir . '/ys-mcp-skills',
				'anchor' => $v4_dir,
				'label'  => 'plugins/' . $v4_slug . '/ys-mcp-skills',
				'module' => $v4_slug,
			],
		]
	);
	YSModuleRegistry::verify_sources( false );
	$v4_reload();
	$v4_mod = YSModuleRegistrations::module( $v4_slug );
	if ( ! isset( $v4_mod['class_prefixes']['acme-'] ) ) {
		echo 'INFO  類別前綴 acme- 沒採用（站上別的 CSS 或註冊撞到），改用 ysmcp03a4-：' . $v4_json( $v4_mod['rejected'] ?? null ) . "\n";
		$v4_prefix = 'ysmcp03a4-';
		$v4_reload();
		$v4_mod = YSModuleRegistrations::module( $v4_slug );
	}
	$v4_sty_mod = YSModuleRegistrations::module( $v4_sty_slug );
	$v4_exc_mod = YSModuleRegistrations::module( $v4_exc_slug );
	$v4_check(
		'[0] 前提：三個暫時模組收下、在模組清單；假模組夾具 ' . count( $v4_fix['blocks'] ) . ' 個區塊註冊並歸給模組；類別前綴 ' . $v4_prefix . '、ysmcp03s4-、ysmcp03x4- 採用；ysmcp03s4-card、ysmcp03x4-box 宣告收下',
		true === ( $GLOBALS['ysmcp03_v4_result']['acme'] ?? null ) && true === ( $GLOBALS['ysmcp03_v4_result']['sty'] ?? null ) && true === ( $GLOBALS['ysmcp03_v4_result']['exc'] ?? null )
			&& 'active' === ( $v4_mod['status'] ?? '' ) && 'active' === ( $v4_sty_mod['status'] ?? '' ) && 'active' === ( $v4_exc_mod['status'] ?? '' )
			&& count( $v4_blocks ) === count( $v4_fix['blocks'] ) && $v4_slug === YSModuleRegistry::module_of_block( 'ysmcp03ac4/hero-slide' )
			&& isset( $v4_mod['class_prefixes'][ $v4_prefix ] ) && isset( $v4_sty_mod['class_prefixes']['ysmcp03s4-'] ) && isset( $v4_exc_mod['class_prefixes']['ysmcp03x4-'] )
			&& isset( $v4_sty_mod['style_classes']['ysmcp03s4-card'] ) && isset( $v4_exc_mod['style_classes']['ysmcp03x4-box'] ),
		$v4_json( [ $GLOBALS['ysmcp03_v4_result'] ?? null, $v4_mod['status'] ?? null, $v4_sty_mod['status'] ?? null, $v4_exc_mod['status'] ?? null, count( $v4_blocks ), $v4_mod['rejected'] ?? null, $v4_sty_mod['rejected'] ?? null, $v4_exc_mod['rejected'] ?? null ] )
	);
	$v4_front = YSModuleRegistrations::front_css_class_sources();
	$v4_check(
		'[0] 前提：模組前台 CSS 認得 ysmcp03f4-sec（樣式模組的 assets/css/front.css），它不在任何保留前綴底下；ysmcp03s4-inner 在保留前綴 ysmcp03s4- 底下',
		$v4_sty_slug === ( $v4_front['ysmcp03f4-sec']['slug'] ?? '' ) && 'assets/css/front.css' === ( $v4_front['ysmcp03f4-sec']['file'] ?? '' )
			&& null === YSGsEnvironment::reserved_prefix_for( 'ysmcp03f4-sec' ) && 'ysmcp03s4-' === ( YSGsEnvironment::reserved_prefix_for( 'ysmcp03s4-inner' )['prefix'] ?? '' ),
		$v4_json( [ $v4_front['ysmcp03f4-sec'] ?? null, YSGsEnvironment::reserved_prefix_for( 'ysmcp03f4-sec' ) ] )
	);
	$v4_skill_names = array_map( static fn( $s ) => (string) $s['name'], (array) ( $v4_index['skills'] ?? [] ) );
	$v4_check(
		'[0] 前提：假模組的 SKILLS 索引有夾具 7 個 .md、範例 20 個（skills-b：hero-slider 12、photo-carousel 2、product-blocks 6），沒有錯誤',
		7 === count( $v4_skill_names ) && in_array( 'acme-hero-slider', $v4_skill_names, true ) && 20 === count( (array) ( $v4_index['examples'] ?? [] ) ) && [] === (array) ( $v4_index['errors'] ?? [] ),
		$v4_json( [ $v4_skill_names, count( (array) ( $v4_index['examples'] ?? [] ) ), $v4_index['errors'] ?? null ] )
	);
	echo 'INFO  GreenShift ' . ( $v4_gs_on ? '有載入（' . YSGsEnvironment::version() . '）' : '沒載入（GreenShift 寫入工具那幾項略過）' ) . "\n";

	// ═══════════════ 1. GreenShift 區塊的保留前綴 ═══════════════
	$v4_try(
		'[1] greenshift-blocks/element 的 className 用保留前綴、模組沒宣告的類別（ysmcp03s4-inner，模組 CSS 有）：拒收 ys_mcp_block_attrs_invalid，rule=module_reserved_prefix，訊息寫模組、前綴、render 自己輸出、greenshift-classes-list 的 source=module',
		static function () use ( $v4_cc, $v4_gs, $v4_err, $v4_msg, $v4_rules, $v4_sty_slug, $v4_json ) {
			$r   = $v4_cc( $v4_gs( 'ysmcp03s4-inner' ) );
			$msg = $v4_msg( $r );
			$ok  = $v4_err( $r ) && in_array( 'module_reserved_prefix', $v4_rules( $r ), true ) && false !== strpos( $msg, 'ysmcp03s4-inner' ) && false !== strpos( $msg, '保留前綴 ysmcp03s4-' )
				&& false !== strpos( $msg, $v4_sty_slug ) && false !== strpos( $msg, 'render 自己輸出' ) && false !== strpos( $msg, 'greenshift-classes-list 的 source=module' );
			return $ok ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[1] GreenShift 區塊用模組宣告的 style_classes（ysmcp03s4-card、修飾類別 ysmcp03s4-card--wide）與一般類別：照收，沒有保留前綴的錯誤或警告',
		static function () use ( $v4_cc, $v4_gs, $v4_warns, $v4_has, $v4_json ) {
			$r = $v4_cc( $v4_gs( 'ysmcp03s4-card ysmcp03s4-card--wide pg-v4-own' ) );
			return ! is_wp_error( $r ) && ! $v4_has( $v4_warns( $r ), '保留前綴' ) ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[1] dynamicGClasses 的類別也算（type local）：保留前綴沒宣告的拒收，訊息寫 dynamicGClasses；type=data 的是 data 屬性名，不算',
		static function () use ( $v4_cc, $v4_gs, $v4_dgc, $v4_err, $v4_msg, $v4_json ) {
			$a  = $v4_cc( $v4_gs( '', 'gsbp-v4a0001', $v4_dgc( 'ysmcp03s4-inner' ) ) );
			$b  = $v4_cc( $v4_gs( '', 'gsbp-v4a0001', $v4_dgc( 'ysmcp03s4-inner', 'data' ) ) );
			$ok = $v4_err( $a ) && false !== strpos( $v4_msg( $a ), 'dynamicGClasses' ) && false !== strpos( $v4_msg( $a ), 'ysmcp03s4-inner' ) && ! is_wp_error( $b );
			return $ok ? true : $v4_json( [ $a, $b ] );
		}
	);
	$v4_try(
		'[1] block_class_tokens／reserved_hits／reserved_class_hits：GreenShift 區塊不再略過；className 與 dynamicGClasses 同名只算一次；一般區塊不看 dynamicGClasses',
		static function () use ( $v4_json ) {
			$attrs = [
				'className'       => 'ysmcp03s4-inner pg-x',
				'dynamicGClasses' => [
					[
						'value' => 'ysmcp03s4-inner',
						'type'  => 'local',
					],
					[
						'value' => 'ysmcp03s4-other',
						'type'  => 'global',
					],
					[
						'value' => 'ysmcp03s4-attr',
						'type'  => 'data',
					],
				],
			];
			$gs    = YSModuleBlockRules::block_class_tokens( 'greenshift-blocks/element', $attrs );
			$core  = YSModuleBlockRules::block_class_tokens( 'core/group', $attrs );
			$hits  = YSModuleBlockRules::reserved_hits( 'greenshift-blocks/element', $attrs );
			$old   = YSModuleBlockRules::reserved_class_hits( 'greenshift-blocks/element', 'ysmcp03s4-inner' );
			$ok    = [
				'ysmcp03s4-inner' => 'className',
				'pg-x'            => 'className',
				'ysmcp03s4-other' => 'dynamicGClasses',
			] === $gs && [
				'ysmcp03s4-inner' => 'className',
				'pg-x'            => 'className',
			] === $core && [ 'ysmcp03s4-inner', 'ysmcp03s4-other' ] === array_map( static fn( $h ) => $h['token'], $hits ) && 1 === count( $old );
			return $ok ? true : $v4_json( [ $gs, $core, $hits, $old ] );
		}
	);
	add_filter( 'ys_mcp_modules', $v4_exclude );
	$v4_reload();
	$v4_try(
		'[1] 模組被 ys_mcp_modules 排除：它宣告的 ysmcp03x4-box 在 GreenShift 區塊、一般區塊都拒收，訊息寫「被排除」',
		static function () use ( $v4_cc, $v4_gs, $v4_para, $v4_err, $v4_msg, $v4_exc_slug, $v4_json ) {
			$status = (string) ( YSModuleRegistrations::module( $v4_exc_slug )['status'] ?? '' );
			$a      = $v4_cc( $v4_gs( 'ysmcp03x4-box' ) );
			$b      = $v4_cc( $v4_para( 'ysmcp03x4-box', 'x' ) );
			$ok     = 'inactive' === $status && $v4_err( $a ) && $v4_err( $b ) && false !== strpos( $v4_msg( $a ), '被排除' ) && false !== strpos( $v4_msg( $b ), '被排除' );
			return $ok ? true : $v4_json( [ $status, $a, $b ] );
		}
	);
	remove_filter( 'ys_mcp_modules', $v4_exclude );
	$v4_reload();
	$v4_try(
		'[1] 模組回到清單：ysmcp03x4-box 在 GreenShift 區塊照收',
		static function () use ( $v4_cc, $v4_gs, $v4_json ) {
			$r = $v4_cc( $v4_gs( 'ysmcp03x4-box' ) );
			return ! is_wp_error( $r ) ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[1] block-insert 的標記檢查（check_markup）：GreenShift 區塊一樣拒收 ys_mcp_block_attrs_invalid',
		static function () use ( $v4_call, $v4_gs, $v4_err, $v4_json ) {
			$r = $v4_call( YSBlockTools::class, 'check_markup', [ $v4_gs( 'ysmcp03s4-inner' ), false, true ] );
			return $v4_err( $r ) ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[1] block-update 的 attributes（validate_attrs 帶原本的屬性）：GreenShift 區塊 className 跟原本一樣只算 legacy；多加的拒收；dynamicGClasses 新加的拒收、原本 className 就有的只算 legacy',
		static function () use ( $v4_v, $v4_dgc, $v4_has, $v4_json ) {
			$name = 'greenshift-blocks/element';
			$old  = [
				'id'        => 'gsbp-v4a0001',
				'className' => 'ysmcp03s4-inner',
			];
			$same = $v4_v( $name, $old, [ 'className' ], $old );
			$more = $v4_v( $name, [ 'className' => 'ysmcp03s4-inner ysmcp03s4-extra' ] + $old, [ 'className' ], $old );
			$dnew = $v4_v( $name, $old + $v4_dgc( 'ysmcp03s4-extra' ), [ 'dynamicGClasses' ], $old );
			$dold = $v4_v( $name, $old + $v4_dgc( 'ysmcp03s4-inner' ), [ 'dynamicGClasses' ], $old );
			$ok   = [] === $same['errors'] && $v4_has( $same['legacy'], 'ysmcp03s4-inner' )
				&& $v4_has( $more['errors'], 'ysmcp03s4-extra' ) && ! $v4_has( $more['errors'], 'ysmcp03s4-inner' )
				&& $v4_has( $dnew['errors'], 'ysmcp03s4-extra' ) && $v4_has( $dnew['errors'], 'dynamicGClasses' )
				&& [] === $dold['errors'] && $v4_has( $dold['legacy'], 'ysmcp03s4-inner' );
			return $ok ? true : $v4_json( [ $same, $more, $dnew, $dold ] );
		}
	);

	// ═══════════════ 2. 舊 GreenShift 全域類別（模擬 0.3.0-beta.6 以前建的）═══════════════
	$v4_check( '[2] 前提：gspb_global_settings 暫時加上舊式全域類別 ' . $v4_legacy . '（讀回一樣）', $v4_gs_write( $v4_gs_with_legacy() ) && isset( YSGsEnvironment::global_map()[ $v4_legacy ] ) );
	$v4_try(
		'[2] 前提：classes-list 把它列成 global_legacy、撞到保留前綴（conflicts_with_module）',
		static function () use ( $v4_legacy, $v4_json ) {
			$list = YSGsReadTools::classes_list(
				[
					'source'   => 'global_legacy',
					'search'   => $v4_legacy,
					'per_page' => 50,
				]
			);
			$row  = [];
			foreach ( (array) ( $list['items'] ?? [] ) as $item ) {
				if ( $v4_legacy === ( $item['value'] ?? '' ) ) {
					$row = $item;
				}
			}
			return 'global_legacy' === ( $row['source'] ?? '' ) && true === ( $row['conflicts_with_module'] ?? null ) ? true : $v4_json( $list );
		}
	);
	$v4_gs_old = $v4_gs( $v4_legacy, 'gsbp-v4b0001' );
	$v4_try(
		'[2] 新內容用舊式全域類別 ' . $v4_legacy . '（GreenShift 區塊）：拒收 module_reserved_prefix，訊息寫明是 GreenShift 全域類別、class-upsert 現在不能建（1.0.0 起訊息不寫 beta 版本號）、全域類別裡有它不代表能用',
		static function () use ( $v4_cc, $v4_gs_old, $v4_err, $v4_msg, $v4_rules, $v4_legacy, $v4_json ) {
			$r   = $v4_cc( $v4_gs_old );
			$msg = $v4_msg( $r );
			echo '      訊息：' . mb_substr( $msg, 0, 700 ) . "\n";
			$ok = $v4_err( $r ) && in_array( 'module_reserved_prefix', $v4_rules( $r ), true ) && false !== strpos( $msg, $v4_legacy ) && false !== strpos( $msg, 'GreenShift 全域類別' )
				&& false !== strpos( $msg, '不能建保留前綴開頭的全域類別' ) && false === strpos( $msg, '-beta' ) && false !== strpos( $msg, '不代表能用' );
			return $ok ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[2] 一般區塊（core/group）用舊式全域類別：一樣拒收、一樣寫是 GreenShift 全域類別',
		static function () use ( $v4_cc, $v4_legacy, $v4_err, $v4_msg, $v4_json ) {
			$r = $v4_cc( '<!-- wp:group ' . serialize_block_attributes( [ 'className' => $v4_legacy ] ) . ' --><div class="wp-block-group ' . esc_attr( $v4_legacy ) . '"></div><!-- /wp:group -->' );
			return $v4_err( $r ) && false !== strpos( $v4_msg( $r ), 'GreenShift 全域類別' ) ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[2] markup-validate：ok=false，錯誤 code＝rule＝module_reserved_prefix（classes 列出類別），不給 normalized_markup；舊式全域類別照舊不報 unknown_class',
		static function () use ( $v4_gs_old, $v4_legacy, $v4_codes, $v4_json ) {
			$val  = YSGsReadTools::markup_validate( [ 'markup' => $v4_gs_old ] );
			$errs = array_values( array_filter( (array) ( $val['errors'] ?? [] ), static fn( $e ) => 'module_reserved_prefix' === ( $e['code'] ?? '' ) ) );
			$unk  = array_filter( (array) ( $val['warnings'] ?? [] ), static fn( $w ) => 'unknown_class' === ( $w['code'] ?? '' ) && false !== strpos( (string) ( $w['message'] ?? '' ), $v4_legacy ) );
			$ok   = is_array( $val ) && false === $val['ok'] && 1 === count( $errs ) && 'module_reserved_prefix' === ( $errs[0]['rule'] ?? '' ) && [ $v4_legacy ] === ( $errs[0]['classes'] ?? null )
				&& '0' === (string) ( $errs[0]['path'] ?? '' ) && '' === $val['normalized_markup'] && [] === $unk;
			return $ok ? true : $v4_json( [ $val, $v4_codes( (array) ( $val['warnings'] ?? [] ) ) ] );
		}
	);
	$v4_try(
		'[2] 舊內容沒變（後面加一段沒有 class 的）：不擋，警告「沒有變動的既有區塊不合規」並寫出類別',
		static function () use ( $v4_cc, $v4_gs_old, $v4_plain, $v4_legacy, $v4_warns, $v4_has, $v4_json ) {
			$r = $v4_cc( $v4_gs_old . "\n\n" . $v4_plain( '新段落' ), [ 'update' => true, 'old' => $v4_gs_old ] );
			return ! is_wp_error( $r ) && $v4_has( $v4_warns( $r ), '沒有變動的既有區塊不合規' ) && $v4_has( $v4_warns( $r ), $v4_legacy ) ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[2] 舊區塊改了別的屬性（tag）、類別沒動：舊內容有這個類別，只警告「舊內容原本就有的類別」',
		static function () use ( $v4_cc, $v4_gs, $v4_gs_old, $v4_legacy, $v4_warns, $v4_has, $v4_json ) {
			$r = $v4_cc( $v4_gs( $v4_legacy, 'gsbp-v4b0001', [ 'tag' => 'section' ] ), [ 'update' => true, 'old' => $v4_gs_old ] );
			return ! is_wp_error( $r ) && $v4_has( $v4_warns( $r ), '舊內容原本就有的類別' ) && $v4_has( $v4_warns( $r ), $v4_legacy ) ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[2] 舊的一段沒變、另外新增一段用同一個類別：舊的只有一個，新的那段（path 1）拒收',
		static function () use ( $v4_cc, $v4_gs, $v4_gs_old, $v4_legacy, $v4_err, $v4_json ) {
			$r    = $v4_cc( $v4_gs_old . "\n\n" . $v4_gs( $v4_legacy, 'gsbp-v4b0002' ), [ 'update' => true, 'old' => $v4_gs_old ] );
			$data = is_wp_error( $r ) ? $r->get_error_data() : null;
			return $v4_err( $r ) && '1' === (string) ( $data['details'][0]['block_path'] ?? '' ) ? true : $v4_json( [ $r, $data ] );
		}
	);
	$v4_try(
		'[2] 刪掉舊的那段：不擋',
		static function () use ( $v4_cc, $v4_gs_old, $v4_plain, $v4_json ) {
			$r = $v4_cc( $v4_plain( '只剩這段' ), [ 'update' => true, 'old' => $v4_gs_old ] );
			return ! is_wp_error( $r ) ? true : $v4_json( $r );
		}
	);
	if ( $v4_gs_on ) {
		$v4_try(
			'[2] greenshift-page-create：用舊式全域類別拒收 ys_mcp_block_attrs_invalid（rule=module_reserved_prefix），沒有建頁面',
			static function () use ( $v4_gs_old, $v4_err, $v4_rules, $v4_json ) {
				global $wpdb;
				$r = YSGsWriteTools::page_create(
					[
						'title'  => 'ysmcp03-040b4-gs-new',
						'markup' => $v4_gs_old,
					]
				);
				$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = %s", 'ysmcp03-040b4-gs-new' ) ); // phpcs:ignore WordPress.DB
				return $v4_err( $r ) && in_array( 'module_reserved_prefix', $v4_rules( $r ), true ) && 0 === $n ? true : $v4_json( [ $r, $n ] );
			}
		);
		// 舊頁面：直接寫進資料庫（模擬 beta.4 以前就有的內容）。
		$v4_page_content = $v4_gs_old . "\n\n" . $v4_plain( '舊頁面的段落' );
		$v4_page         = (int) wp_insert_post(
			wp_slash(
				[
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => 'ysmcp03-040b4-gs-old',
					'post_content' => $v4_page_content,
				]
			)
		);
		if ( $v4_page > 0 ) {
			$v4_posts[] = $v4_page;
		}
		$v4_try(
			'[2] greenshift-page-write（核准單預覽 preview_page_write）：舊區塊原樣留著、後面加一段：照過，警告寫出舊類別',
			static function () use ( $v4_page, $v4_page_content, $v4_plain, $v4_legacy, $v4_has, $v4_json ) {
				$post = get_post( $v4_page );
				if ( ! $post instanceof \WP_Post || $post->post_content !== $v4_page_content ) {
					return '舊頁面沒有建好：' . $v4_json( $post );
				}
				$r = YSGsWriteTools::preview_page_write(
					[
						'post_id'       => $v4_page,
						'expected_hash' => md5( $post->post_content ),
						'markup'        => $v4_page_content . "\n\n" . $v4_plain( '新加的段落' ),
					]
				);
				return is_array( $r ) && $v4_has( (array) $r['warnings'], $v4_legacy ) ? true : $v4_json( $r );
			}
		);
		$v4_try(
			'[2] greenshift-page-write（核准前驗證 validate_page_write）：另外新增一個 GreenShift 區塊用同一個舊類別：拒收，頁面沒動',
			static function () use ( $v4_page, $v4_page_content, $v4_gs, $v4_legacy, $v4_err, $v4_json ) {
				$r = YSGsWriteTools::validate_page_write(
					[
						'post_id'       => $v4_page,
						'expected_hash' => md5( $v4_page_content ),
						'markup'        => $v4_page_content . "\n\n" . $v4_gs( $v4_legacy, 'gsbp-v4b0003' ),
					]
				);
				return $v4_err( $r ) && get_post( $v4_page )->post_content === $v4_page_content ? true : $v4_json( $r );
			}
		);
		$v4_try(
			'[2] greenshift-block-update：換掉舊區塊（tag 改 section、類別沒動）：照寫，警告寫出舊類別',
			static function () use ( $v4_page, $v4_page_content, $v4_gs, $v4_legacy, $v4_has, $v4_json ) {
				$r = YSGsWriteTools::block_update(
					[
						'post_id'       => $v4_page,
						'expected_hash' => md5( $v4_page_content ),
						'block_path'    => '0',
						'markup'        => $v4_gs( $v4_legacy, 'gsbp-v4b0001', [ 'tag' => 'section' ] ),
					]
				);
				return is_array( $r ) && $v4_has( (array) $r['warnings'], $v4_legacy ) && false !== strpos( (string) get_post( $v4_page )->post_content, '"tag":"section"' ) ? true : $v4_json( $r );
			}
		);
		$v4_try(
			'[2] greenshift-block-update：把舊區塊換成多一個保留前綴類別（ysmcp03s4-extra）：拒收新加的那個',
			static function () use ( $v4_page, $v4_gs, $v4_legacy, $v4_err, $v4_msg, $v4_json ) {
				$before = (string) get_post( $v4_page )->post_content;
				$r      = YSGsWriteTools::block_update(
					[
						'post_id'       => $v4_page,
						'expected_hash' => md5( $before ),
						'block_path'    => '0',
						'markup'        => $v4_gs( $v4_legacy . ' ysmcp03s4-extra', 'gsbp-v4b0001', [ 'tag' => 'section' ] ),
					]
				);
				return $v4_err( $r ) && false !== strpos( $v4_msg( $r ), 'ysmcp03s4-extra' ) && get_post( $v4_page )->post_content === $before ? true : $v4_json( $r );
			}
		);
	} else {
		$v4_skipped( '[2] GreenShift 寫入工具（page-create、page-write、block-update）', 'GreenShift 沒載入' );
	}
	$v4_check( '[2] 還原 gspb_global_settings（原本沒有就刪掉；讀回一樣）', $v4_gs_write( $v4_gs_raw ) );

	// ═══════════════ 3. 非 GreenShift 區塊照舊 ═══════════════
	$v4_try(
		'[3] core/paragraph 的 className 用保留前綴、模組沒宣告的類別：照舊拒收（訊息寫 className、registration.style_classes、render 自己輸出）',
		static function () use ( $v4_cc, $v4_para, $v4_err, $v4_msg, $v4_rules, $v4_json ) {
			$r   = $v4_cc( $v4_para( 'ysmcp03s4-inner', 'x' ) );
			$msg = $v4_msg( $r );
			$ok  = $v4_err( $r ) && in_array( 'module_reserved_prefix', $v4_rules( $r ), true ) && false !== strpos( $msg, 'wp:core/paragraph 的 className 用了' )
				&& false !== strpos( $msg, 'registration.style_classes' ) && false !== strpos( $msg, 'render 自己輸出' );
			return $ok ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[3] 宣告的 style_classes 與一般類別：core/group 照收，沒有保留前綴的警告',
		static function () use ( $v4_cc, $v4_warns, $v4_has, $v4_json ) {
			$r = $v4_cc( '<!-- wp:group ' . serialize_block_attributes( [ 'className' => 'ysmcp03s4-card ysmcp03s4-card--wide alignwide my-v4-x' ] ) . ' --><div class="wp-block-group ysmcp03s4-card ysmcp03s4-card--wide alignwide my-v4-x"></div><!-- /wp:group -->' );
			return ! is_wp_error( $r ) && ! $v4_has( $v4_warns( $r ), '保留前綴' ) ? true : $v4_json( $r );
		}
	);
	$v4_old_p = $v4_para( 'ysmcp03s4-inner', '舊的段落' );
	$v4_try(
		'[3] 舊內容沒變只警告；另外新增一段用同一個類別拒收（path 1）；刪掉不擋',
		static function () use ( $v4_cc, $v4_old_p, $v4_para, $v4_plain, $v4_err, $v4_warns, $v4_has, $v4_json ) {
			$keep = $v4_cc( $v4_old_p . "\n\n" . $v4_plain( '新段落' ), [ 'update' => true, 'old' => $v4_old_p ] );
			$dup  = $v4_cc( $v4_old_p . "\n\n" . $v4_para( 'ysmcp03s4-inner', '另一段' ), [ 'update' => true, 'old' => $v4_old_p ] );
			$del  = $v4_cc( $v4_plain( '只剩這段' ), [ 'update' => true, 'old' => $v4_old_p ] );
			$data = is_wp_error( $dup ) ? $dup->get_error_data() : null;
			$ok   = ! is_wp_error( $keep ) && $v4_has( $v4_warns( $keep ), '沒有變動的既有區塊不合規' ) && $v4_err( $dup ) && '1' === (string) ( $data['details'][0]['block_path'] ?? '' ) && ! is_wp_error( $del );
			return $ok ? true : $v4_json( [ $keep, $dup, $del ] );
		}
	);
	$v4_try(
		'[3] block-update 的 attributes：一般區塊 className 跟原本一樣只算 legacy（residual 是 className）；多加的拒收',
		static function () use ( $v4_v, $v4_has, $v4_json ) {
			$same = $v4_v( 'core/paragraph', [ 'className' => 'ysmcp03s4-inner' ], [ 'className' ], [ 'className' => 'ysmcp03s4-inner' ] );
			$more = $v4_v( 'core/paragraph', [ 'className' => 'ysmcp03s4-inner ysmcp03s4-extra' ], [ 'className' ], [ 'className' => 'ysmcp03s4-inner' ] );
			$ok   = [] === $same['errors'] && $v4_has( $same['legacy'], 'ysmcp03s4-inner' ) && [ 'className' ] === $same['residual']
				&& $v4_has( $more['errors'], 'ysmcp03s4-extra' ) && ! $v4_has( $more['errors'], 'ysmcp03s4-inner' );
			return $ok ? true : $v4_json( [ $same, $more ] );
		}
	);

	// ═══════════════ 4. 模組前台 CSS 的類別 ═══════════════
	$v4_try(
		'[4] core/paragraph 的 className 用模組前台 CSS 的類別（ysmcp03f4-sec，不在保留前綴底下、沒宣告）：照收，警告寫模組、檔案、「這是模組 render 輸出的類別」、module-block-example',
		static function () use ( $v4_cc, $v4_para, $v4_warns, $v4_front_ph, $v4_sty_slug, $v4_json ) {
			$r = $v4_cc( $v4_para( 'ysmcp03f4-sec my-v4-x', '一段字' ) );
			$w = array_values( array_filter( $v4_warns( $r ), static fn( $x ) => false !== strpos( (string) $x, $v4_front_ph ) ) );
			echo '      警告：' . mb_substr( (string) ( $w[0] ?? '' ), 0, 500 ) . "\n";
			$ok = ! is_wp_error( $r ) && 1 === count( $w ) && false !== strpos( $w[0], 'ysmcp03f4-sec' ) && false !== strpos( $w[0], $v4_sty_slug ) && false !== strpos( $w[0], 'assets/css/front.css' )
				&& false !== strpos( $w[0], 'module-block-example' ) && false === strpos( $w[0], 'my-v4-x' );
			return $ok ? true : $v4_json( $r );
		}
	);
	$v4_try(
		'[4] WordPress 自己的類別（alignwide、is-style-ysmcp03f4，模組 CSS 裡也有）不警告',
		static function () use ( $v4_cc, $v4_para, $v4_warns, $v4_has, $v4_front_ph, $v4_json ) {
			$r = $v4_cc( $v4_para( 'alignwide is-style-ysmcp03f4', 'x' ) );
			return ! is_wp_error( $r ) && ! $v4_has( $v4_warns( $r ), $v4_front_ph ) ? true : $v4_json( $r );
		}
	);
	$v4_old_f = $v4_para( 'ysmcp03f4-sec', '舊的段落' );
	$v4_try(
		'[4] 舊內容就有：沒變的不警告、改了文字但類別沒動的不警告；另外新增一段用同一個類別才警告（一則）',
		static function () use ( $v4_cc, $v4_old_f, $v4_para, $v4_plain, $v4_warns, $v4_front_ph, $v4_json ) {
			$count = static fn( $r ): int => count( array_filter( $v4_warns( $r ), static fn( $x ) => false !== strpos( (string) $x, $v4_front_ph ) ) );
			$keep  = $v4_cc( $v4_old_f . "\n\n" . $v4_plain( '新段落' ), [ 'update' => true, 'old' => $v4_old_f ] );
			$edit  = $v4_cc( $v4_para( 'ysmcp03f4-sec', '改過的段落' ), [ 'update' => true, 'old' => $v4_old_f ] );
			$dup   = $v4_cc( $v4_old_f . "\n\n" . $v4_para( 'ysmcp03f4-sec', '另一段' ), [ 'update' => true, 'old' => $v4_old_f ] );
			$ok    = ! is_wp_error( $keep ) && 0 === $count( $keep ) && ! is_wp_error( $edit ) && 0 === $count( $edit ) && ! is_wp_error( $dup ) && 1 === $count( $dup );
			return $ok ? true : $v4_json( [ $keep, $edit, $dup ] );
		}
	);
	$v4_try(
		'[4] block-update 的 attributes：新加的前台 CSS 類別給警告（不是錯誤）；原本就有的不警告',
		static function () use ( $v4_v, $v4_has, $v4_front_ph, $v4_json ) {
			$add  = $v4_v( 'core/paragraph', [ 'className' => 'ysmcp03f4-sec' ], [ 'className' ], [ 'className' => 'my-v4-x' ] );
			$same = $v4_v( 'core/paragraph', [ 'className' => 'ysmcp03f4-sec' ], [ 'className' ], [ 'className' => 'ysmcp03f4-sec' ] );
			$ok   = [] === $add['errors'] && $v4_has( $add['warnings'], $v4_front_ph ) && [] === $same['errors'] && ! $v4_has( $same['warnings'], $v4_front_ph );
			return $ok ? true : $v4_json( [ $add, $same ] );
		}
	);
	$v4_try(
		'[4] block-insert（check_markup）：照收、有警告；markup-validate：ok=true、警告 code=module_front_class',
		static function () use ( $v4_call, $v4_para, $v4_has, $v4_front_ph, $v4_json ) {
			$a   = $v4_call( YSBlockTools::class, 'check_markup', [ $v4_para( 'ysmcp03f4-sec', 'x' ), false, true ] );
			$val = YSGsReadTools::markup_validate( [ 'markup' => $v4_para( 'ysmcp03f4-sec', 'x' ) ] );
			$hit = array_values( array_filter( (array) ( $val['warnings'] ?? [] ), static fn( $w ) => 'module_front_class' === ( $w['code'] ?? '' ) ) );
			$ok  = is_array( $a ) && $v4_has( (array) $a['warnings'], $v4_front_ph ) && is_array( $val ) && true === $val['ok'] && 1 === count( $hit ) && [ 'ysmcp03f4-sec' ] === ( $hit[0]['classes'] ?? null );
			return $ok ? true : $v4_json( [ $a, $val ] );
		}
	);
	$v4_try(
		'[4] GreenShift 區塊不套這條警告（沒定義的類別由 GreenShift 驗證器報 unknown_class）',
		static function () use ( $v4_cc, $v4_gs, $v4_warns, $v4_has, $v4_front_ph, $v4_json ) {
			$r = $v4_cc( $v4_gs( 'ysmcp03f4-sec' ) );
			return ! is_wp_error( $r ) && ! $v4_has( $v4_warns( $r ), $v4_front_ph ) ? true : $v4_json( $r );
		}
	);

	// ═══════════════ 5. 假模組夾具（skills-b）回歸 ═══════════════
	$v4_examples = array_values(
		array_filter(
			(array) ( $v4_index['examples'] ?? [] ),
			static fn( $e ) => is_array( $e ) && 0 === strpos( (string) ( $e['block'] ?? '' ), $v4_ns_to )
		)
	);
	$v4_md_fences = [];
	$v4_md_neg    = []; // 資訊字串標「反例」的 fence：不算定義，要被拒收。
	foreach ( $v4_skill_md as $v4_rel ) {
		foreach ( $v4_fences( (string) file_get_contents( $v4_dir . '/ys-mcp-skills/' . $v4_rel ) ) as $v4_i => $v4_fence ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false !== strpos( $v4_fence['body'], '<!-- wp:' ) ) {
				$v4_row = [ 'label' => $v4_rel . ' 第 ' . ( $v4_i + 1 ) . ' 段（info=' . ( '' !== $v4_fence['info'] ? $v4_fence['info'] : '空' ) . '）' ] + $v4_fence;
				if ( false !== strpos( $v4_fence['info'], '反例' ) ) {
					$v4_md_neg[] = $v4_row;
				} else {
					$v4_md_fences[] = $v4_row;
				}
			}
		}
	}
	$v4_check( '[5] 前提：夾具的 .json 範例 20 個（hero-slider 12、photo-carousel 2、product-blocks 6）、.md 有區塊標記的 fence 10 段、標反例的 1 段', 20 === count( $v4_examples ) && 10 === count( $v4_md_fences ) && 1 === count( $v4_md_neg ), count( $v4_examples ) . '／' . count( $v4_md_fences ) . '／' . count( $v4_md_neg ) );
	foreach ( $v4_md_neg as $v4_f ) {
		$v4_try(
			'[5] 反例 fence（' . $v4_f['label'] . '）：不算定義，整段拒收 ys_mcp_block_attrs_invalid（按鈕自創 color、acmeDesign.box）',
			static function () use ( $v4_cc, $v4_f, $v4_err, $v4_msg, $v4_json ) {
				$r = $v4_cc( (string) $v4_f['body'] );
				return $v4_err( $r ) && false !== strpos( $v4_msg( $r ), 'color' ) && false !== strpos( $v4_msg( $r ), 'box' ) ? true : $v4_json( $r );
			}
		);
	}
	$v4_warn_total = 0;
	$v4_regress    = static function ( string $label, string $markup ) use ( $v4_cc, $v4_check, $v4_json, &$v4_warn_total ): void {
		try {
			$r = $v4_cc( $markup );
		} catch ( \Throwable $e ) {
			$r = new \WP_Error( 'exception', get_class( $e ) . '：' . $e->getMessage() );
		}
		$v4_check( '[5] 回歸：' . $label . ' 沒有錯誤', ! is_wp_error( $r ), $v4_json( $r ) );
		foreach ( is_array( $r ) ? (array) $r['warnings'] : [] as $w ) {
			++$v4_warn_total;
			echo '      警告：' . mb_substr( (string) $w, 0, 400 ) . "\n";
		}
	};
	foreach ( $v4_examples as $v4_e ) {
		$v4_regress( basename( (string) $v4_e['source'] ) . '「' . mb_substr( (string) $v4_e['title'], 0, 40 ) . '」', (string) $v4_e['markup'] );
	}
	foreach ( $v4_md_fences as $v4_f ) {
		$v4_regress( $v4_f['label'], (string) $v4_f['body'] );
	}
	echo 'INFO  假模組夾具回歸：' . count( $v4_examples ) . ' 個 .json 範例＋' . count( $v4_md_fences ) . ' 段 .md fence，警告合計 ' . $v4_warn_total . " 則\n";
	$v4_slide_base = [
		'layout' => 'text',
		'tone'   => 'light',
		'title'  => '精準測量',
		'sub'    => '副標',
	];
	$v4_try(
		'[5] acmeDesign 表上的寫法照收：hero-slide 的 slideTitle＋sub、hero-slider 的 allSlideTitles',
		static function () use ( $v4_cc, $v4_slide, $v4_slide_base, $v4_json ) {
			$a = $v4_cc( $v4_slide( $v4_slide_base + [ 'acmeDesign' => [ 'slideTitle' => [ 'd' => [ 'color' => 'orange' ] ], 'sub' => [ 'd' => [ 'color' => 'white' ] ] ] ] ) );
			$b = $v4_cc( $v4_slide( $v4_slide_base, [ 'acmeDesign' => [ 'allSlideTitles' => [ 'd' => [ 'color' => 'orange' ] ] ] ] ) );
			return ! is_wp_error( $a ) && ! is_wp_error( $b ) ? true : $v4_json( [ $a, $b ] );
		}
	);
	foreach ( [ 'allSlideSubs', 'box', 'title' ] as $v4_key ) {
		$v4_try(
			'[5] acmeDesign 範例聯集以外的子鍵 ' . $v4_key . '：hero-slide、hero-slider 都拒收（訊息寫「' . $v4_phrase . '」與這個子鍵）',
			static function () use ( $v4_key, $v4_cc, $v4_slide, $v4_slide_base, $v4_err, $v4_msg, $v4_phrase, $v4_json ) {
				$a  = $v4_cc( $v4_slide( $v4_slide_base + [ 'acmeDesign' => [ $v4_key => [ 'd' => [ 'color' => 'orange' ] ] ] ] ) );
				$b  = $v4_cc( $v4_slide( $v4_slide_base, [ 'acmeDesign' => [ $v4_key => [ 'd' => [ 'color' => 'orange' ] ] ] ] ) );
				$ok = $v4_err( $a ) && $v4_err( $b ) && false !== strpos( $v4_msg( $a ), $v4_phrase ) && false !== strpos( $v4_msg( $a ), $v4_key ) && false !== strpos( $v4_msg( $b ), $v4_key );
				if ( 'allSlideSubs' === $v4_key ) {
					echo '      訊息（hero-slide）：' . mb_substr( $v4_msg( $a ), 0, 500 ) . "\n";
				}
				return $ok ? true : $v4_json( [ $a, $b ] );
			}
		);
	}
	$v4_try(
		'[5] acmeDesign 的值不核（d.color 的值域由模組自己的 render 白名單處理，YS MCP 不擋）：slideTitle 的 d.color=red 目前照收；印出實際結果',
		static function () use ( $v4_cc, $v4_slide, $v4_slide_base, $v4_json ) {
			$red  = $v4_cc( $v4_slide( $v4_slide_base + [ 'acmeDesign' => [ 'slideTitle' => [ 'd' => [ 'color' => 'red' ] ] ] ] ) );
			$deep = $v4_cc( $v4_slide( $v4_slide_base + [ 'acmeDesign' => [ 'slideTitle' => [ 'x' => [ 'zzz' => 'red' ] ] ] ] ) );
			echo 'INFO  acmeDesign.slideTitle.d.color=red：' . ( is_wp_error( $red ) ? '會被拒（' . $red->get_error_message() . '）' : '不會被拒（YS MCP 只核 acmeDesign 第一層子鍵與形狀，不核下一層與值）' ) . "\n";
			echo 'INFO  acmeDesign.slideTitle.x.zzz（下一層自創鍵）：' . ( is_wp_error( $deep ) ? '會被拒' : '不會被拒' ) . "\n";
			return ! is_wp_error( $red ) ? true : $v4_json( $red );
		}
	);
	$v4_try(
		'[5] 修改現有投影片：原本就有的 acmeDesign 子鍵（業主在編輯器調的 box）照原樣留著、只加 slideTitle（validate_attrs 帶原本的屬性）：不擋，box 只算 legacy',
		static function () use ( $v4_v, $v4_slide_base, $v4_has, $v4_json ) {
			$old = $v4_slide_base + [ 'acmeDesign' => [ 'box' => [ 'd' => [ 'padding' => '10px' ] ] ] ];
			$new = $v4_slide_base + [ 'acmeDesign' => [ 'box' => [ 'd' => [ 'padding' => '10px' ] ], 'slideTitle' => [ 'd' => [ 'color' => 'orange' ] ] ] ];
			$r   = $v4_v( 'ysmcp03ac4/hero-slide', $new, [ 'acmeDesign' ], $old );
			return [] === $r['errors'] && $v4_has( $r['legacy'], 'box' ) ? true : $v4_json( $r );
		}
	);

	// ═══════════════ V. 版本與文件 ═══════════════
	$v4_try(
		'[V] 版本 0.4.0-beta.4 以上（外掛標頭、常數、README 跟常數一致）；CHANGELOG 的 1.0.0 段寫到 GreenShift、dynamicGClasses、全域類別、前台 CSS',
		static function () use ( $v4_read ) {
			$main   = $v4_read( 'ys-mcp.php' );
			$readme = $v4_read( 'README.md' );
			$log    = $v4_read( 'CHANGELOG.md' );
			$from   = strpos( $log, '## 1.0.0（2026-12-02）' );
			$sec    = false !== $from ? substr( $log, $from ) : '';
			$ok     = defined( 'YS_MCP_VERSION' ) && version_compare( YS_MCP_VERSION, '0.4.0-beta.4', '>=' ) && 1 === preg_match( '/\*\s*Version:\s*' . preg_quote( YS_MCP_VERSION, '/' ) . '\s*$/m', $main ) && false !== strpos( $readme, '版本：' . YS_MCP_VERSION )
				&& false !== $from && false !== strpos( $sec, 'GreenShift' ) && false !== strpos( $sec, 'dynamicGClasses' ) && false !== strpos( $sec, '全域類別' )
				&& false !== strpos( $sec, '前台 CSS' );
			return $ok ? true : 'YS_MCP_VERSION=' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '—' ) . ' 小節=' . ( '' !== $sec ? 'yes' : 'no' );
		}
	);
	$v4_try(
		'[V] 文件：docs/module-contract.md 的規則表寫到 GreenShift 區塊與 dynamicGClasses、模組前台 CSS 的警告；guides/greenshift.md 寫到 module_reserved_prefix',
		static function () use ( $v4_read ) {
			$contract = $v4_read( 'docs/module-contract.md' );
			$guide    = $v4_read( 'guides/greenshift.md' );
			$ok       = false !== strpos( $contract, 'dynamicGClasses' ) && false !== strpos( $contract, 'module_front_class' ) && false !== strpos( $guide, 'module_reserved_prefix' );
			return $ok ? true : 'contract=' . ( '' !== $contract ? 'yes' : 'no' ) . ' guide=' . ( '' !== $guide ? 'yes' : 'no' );
		}
	);
} catch ( \Throwable $e ) {
	$v4_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	wp_set_current_user( $v4_admin );
	remove_filter( 'ys_mcp_modules', $v4_exclude );
	$v4_gs_back = YSGsEnvironment::raw_option() === $v4_gs_raw || $v4_gs_write( $v4_gs_raw );
	// 自己記下的頁面，加上標題是 ysmcp03-040b4- 開頭的（紅燈那輪 page-create 沒擋時建出來的；修訂版跟著母文章刪）。
	$v4_found = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s AND post_type <> 'revision'", $wpdb->esc_like( 'ysmcp03-040b4-' ) . '%' ) ) ); // phpcs:ignore WordPress.DB
	foreach ( array_unique( array_merge( $v4_posts, $v4_found ) ) as $v4_pid ) {
		if ( $v4_pid > 0 && 0 === strpos( (string) get_the_title( $v4_pid ), 'ysmcp03-040b4-' ) ) {
			wp_delete_post( $v4_pid, true );
		}
	}
	foreach ( $v4_blocks as $v4_n ) {
		if ( 0 === strpos( $v4_n, 'ysmcp03ac4/' ) && \WP_Block_Type_Registry::get_instance()->is_registered( $v4_n ) ) {
			unregister_block_type( $v4_n );
		}
	}
	$v4_rm = static function ( string $dir, string $base ) use ( &$v4_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$v4_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	foreach ( [ $v4_dir, $v4_sty_dir, $v4_exc_dir ] as $v4_d ) {
		if ( 0 === strpos( basename( $v4_d ), 'ysmcp03-040b4-' ) && dirname( $v4_d ) === WP_PLUGIN_DIR ) {
			$v4_rm( $v4_d, basename( $v4_d ) );
		}
	}
	unset( $GLOBALS['ysmcp03_v4_cfg_acme'], $GLOBALS['ysmcp03_v4_cfg_sty'], $GLOBALS['ysmcp03_v4_cfg_exc'], $GLOBALS['ysmcp03_v4_result'] );
	YSSkillRepository::reset();
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleBlockRules::reset();
	// 快取表裡提到這輪模組的列（模組掃描、前台 CSS、類別前綴掃描，會自己重建）：讀回鍵名再刪。
	$v4_cache = YSCacheStore::table();
	$v4_likes = [];
	foreach ( [ 'ysmcp03-040b4', 'ysmcp03_v4', 'ysmcp03ac4', 'ysmcp03s4', 'ysmcp03x4', 'ysmcp03f4', 'ysmcp03a4' ] as $v4_word ) {
		$v4_likes[] = '%' . $wpdb->esc_like( $v4_word ) . '%';
	}
	$v4_where    = implode( ' OR ', array_fill( 0, count( $v4_likes ), 'cache_key LIKE %s OR cache_value LIKE %s' ) );
	$v4_args_sql = [];
	foreach ( $v4_likes as $v4_like ) {
		$v4_args_sql[] = $v4_like;
		$v4_args_sql[] = $v4_like;
	}
	$v4_cache_sql = $wpdb->prepare( "SELECT cache_key FROM {$v4_cache} WHERE {$v4_where}", $v4_args_sql ); // phpcs:ignore WordPress.DB
	foreach ( (array) $wpdb->get_col( $v4_cache_sql ) as $v4_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $v4_cache, [ 'cache_key' => (string) $v4_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$v4_left_cache  = count( (array) $wpdb->get_col( $v4_cache_sql ) ); // phpcs:ignore WordPress.DB
	$v4_left_blocks = array_values( array_filter( $v4_blocks, static fn( $n ) => \WP_Block_Type_Registry::get_instance()->is_registered( $n ) ) );
	$v4_opt_after   = (array) $wpdb->get_col( $v4_opt_sql ); // phpcs:ignore WordPress.DB
	$v4_left_posts  = (int) $wpdb->get_var( $v4_left_sql ); // phpcs:ignore WordPress.DB
	$v4_posts_end   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
	$v4_check(
		'清理：暫時資料夾、區塊、草稿（含修訂版）、快取列都刪乾淨；沒有留下文章；wp_options 名稱跟測前一樣；gspb_global_settings 跟測前一樣',
		! file_exists( $v4_dir ) && ! file_exists( $v4_sty_dir ) && ! file_exists( $v4_exc_dir ) && [] === $v4_left_blocks && 0 === $v4_left_cache && 0 === $v4_left_posts
			&& $v4_posts_end === $v4_posts_all && $v4_opt_names === $v4_opt_after && $v4_gs_back && YSGsEnvironment::raw_option() === $v4_gs_raw,
		$v4_json(
			[
				'dir'     => [ file_exists( $v4_dir ), file_exists( $v4_sty_dir ), file_exists( $v4_exc_dir ) ],
				'blocks'  => $v4_left_blocks,
				'cache'   => $v4_left_cache,
				'posts'   => [ $v4_left_posts, $v4_posts_all, $v4_posts_end ],
				'options' => [ array_values( array_diff( $v4_opt_after, $v4_opt_names ) ), array_values( array_diff( $v4_opt_names, $v4_opt_after ) ) ],
				'gspb'    => [ $v4_gs_back, YSGsEnvironment::raw_option() === $v4_gs_raw ],
			]
		)
	);
}

echo "\n合計：{$v4_pass} 通過，{$v4_fail} 失敗，{$v4_skip} 略過\n";
if ( $v4_fail > 0 ) {
	exit( 1 );
}
