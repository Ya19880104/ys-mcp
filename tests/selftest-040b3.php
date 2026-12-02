<?php
/**
 * YS MCP 0.4.0-beta.3 自我測試：className 撞模組保留前綴、巢狀子區塊的子欄位定義、read 預設說明、假模組 ys-acme 的 SKILLS 回歸。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-040b3.php --user=<管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 className（任何區塊；0.4.0-beta.4 起 greenshift-blocks/* 也套，見 selftest-040b4）切成類別，用了模組保留前綴的：模組有宣告 style_classes 時只收宣告的（含修飾類別），
 *   沒宣告一律拒收 ys_mcp_block_attrs_invalid（details 的 rule=module_reserved_prefix）；模組前台 CSS 有的類別不放行、只改訊息。
 *   只擋新增或改動的：舊內容有的類別照多重集合抵掉只警告；刪除不擋；block-update 的 attributes 跟原本的 className 比。
 * 2 巢狀子區塊的子欄位定義：SKILLS .json 範例與 .md code fence 的標記、模組 examples、block.json example.innerBlocks 都遞迴收子區塊；
 *   有定義就拒收自創子欄位；block.json 有 items.properties／properties 時以 schema 為準；fence 標 wrong 的反例不算；
 *   站上內容不當定義；完全沒有定義的照舊只警告；宣告過的頂層物件屬性（acmeDesign）不算自創。
 * 3 假模組回歸：自造夾具 tests/fixtures/acme-module/skills-a（examples/*.json 的範例、.md 的 code fence）在假模組裡全部沒有錯誤（印出警告）；
 *   .md 標「反例」的 fence 拒收（不算定義）；對照組：hero-slide 的 className 用保留前綴拒收、buttons 自創 color 拒收。
 * 4 權限預設「read」的說明寫到個資。
 * V 版本。
 * 自建的東西一律帶 ysmcp03 前綴：暫時模組資料夾 wp-content/plugins/ysmcp03-040b3-acme（假模組夾具 22 個區塊改命名空間 ysmcp03acme/、
 * 測試區塊 ysmcp03b3/*、skills 資料夾）與 ysmcp03-040b3-sty（宣告 style_classes 的模組、區塊 ysmcp03sb/box），都沒有外掛標頭、
 * 區塊只在這個程序註冊；草稿 ysmcp03-040b3-usage。SKILLS 索引只在這個程序換成假模組的（不寫快取表），結束時清掉。
 * 結束時讀回比對：wp_options 名稱跟測前一樣、沒有留下文章、暫時資料夾與快取列都刪乾淨。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（還沒修）新方法不存在時，該項以例外或不符記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Policy\YSToolScope;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\Modules\YSModuleBlockRules;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Skills\YSSkillRepository;

$b3_fail  = 0;
$b3_pass  = 0;
$b3_skip  = 0;
$b3_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b3_fail, &$b3_pass ): void {
	if ( $ok ) {
		++$b3_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b3_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$b3_try   = static function ( string $label, callable $fn ) use ( $b3_check ): void {
	try {
		$r = $fn();
		$b3_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b3_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b3_json  = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$b3_read  = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$b3_put   = static function ( string $path, string $body ): bool {
	return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};
$b3_call  = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};
$b3_set_static = static function ( string $class, string $prop, $value ): void {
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
$b3_phrase   = '這個欄位區塊不認得，不會生效';
$b3_admin    = get_current_user_id();
$b3_slug     = 'ysmcp03-040b3-acme';
$b3_dir      = WP_PLUGIN_DIR . '/' . $b3_slug;
$b3_sty_slug = 'ysmcp03-040b3-sty';
$b3_sty_dir  = WP_PLUGIN_DIR . '/' . $b3_sty_slug;
$b3_fixture  = YS_MCP_PLUGIN_DIR . 'tests/fixtures/acme-module/';
$b3_fx_skill = $b3_fixture . 'skills-a/';
$b3_ns_from  = 'ys-acme/';
$b3_ns_to    = 'ysmcp03acme/';
$b3_blocks   = []; // 這個程序註冊的區塊名。
$b3_posts    = [];
$b3_index    = null;
$b3_prefix   = 'acme-';
$b3_skill_md = [ 'acme-catalog-data.md', 'acme-design-rules.md', 'acme-hero-slider.md', 'acme-photo-carousel.md', 'acme-product-blocks.md', 'acme-site-rules.md', 'acme-theme-notes.md' ];
$b3_skill_js = [ 'examples/hero-slider.json', 'examples/photo-carousel.json', 'examples/product-blocks.json' ];

foreach ( [ $b3_dir, $b3_sty_dir ] as $b3_d ) {
	if ( file_exists( $b3_d ) || is_link( $b3_d ) ) {
		echo "FAIL  暫時資料夾已存在（上次沒清乾淨？）：{$b3_d}，停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
foreach ( [ 'ysmcp03acme/hero-slider', 'ysmcp03b3/item', 'ysmcp03sb/box' ] as $b3_n ) {
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b3_n ) ) {
		echo "FAIL  區塊 {$b3_n} 已經註冊（不是這個測試建的），停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
if ( ! is_readable( $b3_fixture . 'blocks.json' ) ) {
	echo "FAIL  讀不到夾具 {$b3_fixture}blocks.json，停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$b3_left_sql  = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( 'ysmcp03-040b3' ) . '%' ); // phpcs:ignore WordPress.DB
$b3_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b3_opt_names = (array) $wpdb->get_col( $b3_opt_sql ); // phpcs:ignore WordPress.DB
$b3_posts_all = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $b3_left_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有標題含 ysmcp03-040b3 的文章（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

// ─── 暫時模組的主檔（沒有外掛標頭；只 include 進這個程序）───
$b3_main = static function ( string $slug, string $key ): string {
	return "<?php\n/**\n * ysmcp03 自我測試的暫時模組（tests/selftest-040b3.php 建立、結束時刪除；沒有外掛標頭）。\n */\n"
		. "defined( 'ABSPATH' ) || exit;\n\n"
		. "add_action(\n\t'ys_mcp_register',\n\tstatic function ( \$registrar ) {\n"
		. "\t\t\$cfg = \$GLOBALS['ysmcp03_b3_cfg_{$key}'] ?? null;\n"
		. "\t\tif ( is_array( \$cfg ) ) {\n\t\t\t\$GLOBALS['ysmcp03_b3_result']['{$key}'] = \$registrar->module( '{$slug}', \$cfg );\n\t\t}\n\t}\n);\n";
};
$b3_block_json = static function ( string $name, array $extra ): string {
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
// 第 2 段的測試區塊（ysmcp03b3/*，歸在假模組夾具）。
$b3_test_blocks = [
	'wrap'  => [ 'attributes' => [ 'title' => [ 'type' => 'string' ] ] ],
	// variant 是版型屬性（KIND_LIKE）；links 陣列、cfg 物件，都沒有 schema，定義只來自範例。
	'item'  => [
		'attributes' => [
			'variant' => [
				'type'    => 'string',
				'default' => '',
			],
			'links'   => [ 'type' => 'array' ],
			'cfg'     => [ 'type' => 'object' ],
		],
	],
	// 外層 block.json 的 example.innerBlocks 才有 inner 的 rows。
	'outer' => [
		'attributes' => [ 'title' => [ 'type' => 'string' ] ],
		'example'    => [
			'attributes'  => [ 'title' => '外層' ],
			'innerBlocks' => [
				[
					'name'       => 'ysmcp03b3/inner',
					'attributes' => [
						'rows' => [
							[
								'k' => 'a',
								'v' => '1',
							],
						],
					],
				],
			],
		],
	],
	'inner' => [ 'attributes' => [ 'rows' => [ 'type' => 'array' ] ] ],
	// schema 優先：items.properties 與 properties 有寫，範例（模組 examples）多寫的 extra、b 不算。
	'typed' => [
		'attributes' => [
			'pairs' => [
				'type'  => 'array',
				'items' => [
					'type'       => 'object',
					'properties' => [
						'k' => [ 'type' => 'string' ],
						'v' => [ 'type' => 'number' ],
					],
				],
			],
			'opt'   => [
				'type'       => 'object',
				'properties' => [ 'a' => [ 'type' => 'string' ] ],
			],
		],
	],
	// 什麼定義都沒有：只能看站上用法。
	'bare'  => [ 'attributes' => [ 'things' => [ 'type' => 'array' ] ] ],
];
$b3_profile_examples = [
	[
		'title'       => 'ysmcp03 巢狀（模組 examples）',
		'description' => '外層 wrap 裡的 item，links 帶 rel。',
		'markup'      => '<!-- wp:ysmcp03b3/wrap -->' . "\n" . '<!-- wp:ysmcp03b3/item {"links":[{"label":"C","rel":"nofollow"}]} /-->' . "\n" . '<!-- /wp:ysmcp03b3/wrap -->',
	],
	[
		'title'       => 'ysmcp03 typed（模組 examples）',
		'description' => '範例多寫 schema 沒有的 extra 與 b。',
		'markup'      => '<!-- wp:ysmcp03b3/typed {"pairs":[{"k":"a","v":1,"extra":"z"}],"opt":{"a":"x","b":"y"}} /-->',
	],
];
$b3_nested_md = "---\nname: ysmcp03-b3-nested\ndescription: ysmcp03 040b3 自我測試用（巢狀子區塊的 .md 標記來源），測完刪除。\napplies_to:\n  blocks: [ysmcp03b3/*]\n---\n\n# ysmcp03 巢狀範例\n\n"
	. "照這樣寫：\n\n```\n<!-- wp:ysmcp03b3/wrap -->\n<!-- wp:ysmcp03b3/item {\"links\":[{\"label\":\"A\",\"url\":\"/a\"}],\"cfg\":{\"a\":\"1\"}} /-->\n<!-- /wp:ysmcp03b3/wrap -->\n```\n\n"
	. "反例（不要這樣寫）：\n\n```html wrong\n<!-- wp:ysmcp03b3/wrap -->\n<!-- wp:ysmcp03b3/item {\"links\":[{\"label\":\"A\",\"bogus\":\"x\"}],\"cfg\":{\"zzz\":\"1\"}} /-->\n<!-- /wp:ysmcp03b3/wrap -->\n```\n";
$b3_nested_json = (string) wp_json_encode(
	[
		[
			'title'  => 'ysmcp03 外層範例（skills .json，block 是外層）',
			'block'  => 'ysmcp03b3/wrap',
			'kind'   => 'promo',
			'markup' => '<!-- wp:ysmcp03b3/wrap -->' . "\n" . '<!-- wp:ysmcp03b3/item {"links":[{"label":"B","icon":"star"}],"cfg":{"b":"2"}} /-->' . "\n" . '<!-- /wp:ysmcp03b3/wrap -->',
		],
	],
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
);
$b3_sty_cfg = [
	'contract'       => 1,
	'name'           => 'ysmcp03 040b3 樣式模組',
	'class_prefixes' => [ 'ysmcp03sb-' ],
	'style_classes'  => [
		'ysmcp03sb-card' => [
			'description' => '卡片（可以手寫在 className）',
			'modifiers'   => [ 'ysmcp03sb-card--wide' ],
		],
	],
];
$b3_inject = static function () use ( &$b3_index, $b3_set_static ): void {
	if ( is_array( $b3_index ) ) {
		$b3_set_static( YSSkillRepository::class, 'index', $b3_index );
		$b3_set_static( YSSkillRepository::class, 'verified', true );
	}
};
$b3_reload = static function () use ( &$b3_prefix, $b3_profile_examples, $b3_sty_cfg, $b3_inject ): void {
	$GLOBALS['ysmcp03_b3_cfg_acme'] = [
		'contract'       => 1,
		'name'           => 'ysmcp03 040b3 假模組夾具',
		'class_prefixes' => [ $b3_prefix ],
		'examples'       => $b3_profile_examples,
	];
	$GLOBALS['ysmcp03_b3_cfg_sty']  = $b3_sty_cfg;
	$GLOBALS['ysmcp03_b3_result']   = [];
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleBlockRules::reset();
	YSModuleRegistrations::collect();
	$b3_inject();
};
$b3_tok   = static function ( string $rest ) use ( &$b3_prefix ): string {
	return $b3_prefix . $rest;
};
$b3_v     = static fn( string $name, array $attrs, ?array $touched = null, ?array $old = null ): array => YSBlockTools::validate_attrs( $name, $attrs, $touched ?? array_keys( $attrs ), $old );
$b3_cc    = static fn( string $content, array $opts = [] ) => YSBlockTools::check_content( $content, $opts );
$b3_has   = static fn( array $rows, string $needle ): bool => [] !== array_filter( $rows, static fn( $r ) => false !== strpos( (string) $r, $needle ) );
$b3_clean = static fn( array $r ): bool => [] === $r['errors'] && [] === array_filter( $r['warnings'], static fn( $w ) => false !== strpos( (string) $w, '欄位' ) || false !== strpos( (string) $w, '子鍵' ) );
$b3_err   = static fn( $r ): bool => is_wp_error( $r ) && 'ys_mcp_block_attrs_invalid' === $r->get_error_code();
$b3_msg   = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_message() : '';
$b3_rules = static function ( $r ): array {
	$data = is_wp_error( $r ) ? $r->get_error_data() : null;
	return is_array( $data ) ? array_values( array_filter( array_map( static fn( $d ) => is_array( $d ) ? (string) ( $d['rule'] ?? '' ) : '', (array) ( $data['details'] ?? [] ) ) ) ) : [];
};
$b3_warns = static fn( $r ): array => is_array( $r ) ? array_values( (array) ( $r['warnings'] ?? [] ) ) : [];
$b3_para  = static fn( string $cls, string $text ): string => '<!-- wp:paragraph ' . serialize_block_attributes( [ 'className' => $cls ] ) . ' --><p class="' . esc_attr( $cls ) . '">' . $text . '</p><!-- /wp:paragraph -->';
$b3_plain = static fn( string $text ): string => '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
$b3_blk   = static fn( string $name, array $attrs ): string => '<!-- wp:' . $name . ( [] === $attrs ? '' : ' ' . serialize_block_attributes( $attrs ) ) . ' /-->';
$b3_slide = static fn( array $slide ): string => '<!-- wp:ysmcp03acme/hero-slider {"kind":"text"} -->' . "\n" . $b3_blk( 'ysmcp03acme/hero-slide', $slide ) . "\n" . '<!-- /wp:ysmcp03acme/hero-slider -->';
$b3_item  = static fn( array $attrs ): string => '<!-- wp:ysmcp03b3/wrap -->' . "\n" . $b3_blk( 'ysmcp03b3/item', $attrs ) . "\n" . '<!-- /wp:ysmcp03b3/wrap -->';
// 測試自己的 fence 抽取（不靠被測的實作）：``` 開頭到 ``` 結尾，資訊字串照原樣。
$b3_fences = static function ( string $text ): array {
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
	$b3_fix = json_decode( str_replace( $b3_ns_from, $b3_ns_to, (string) file_get_contents( $b3_fixture . 'blocks.json' ) ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	if ( ! is_array( $b3_fix ) || ! is_array( $b3_fix['blocks'] ?? null ) ) {
		throw new \RuntimeException( '夾具 blocks.json 解不開' );
	}
	$b3_made = $b3_put( $b3_dir . '/' . $b3_slug . '.php', $b3_main( $b3_slug, 'acme' ) )
		&& $b3_put( $b3_dir . '/assets/css/front.css', ".acme-slide-photo{margin:0}\n.acme-hero{margin:0}\n.ysmcp03am-slide-photo{margin:0}\n.ysmcp03am-hero{margin:0}\n" )
		&& $b3_put( $b3_sty_dir . '/' . $b3_sty_slug . '.php', $b3_main( $b3_sty_slug, 'sty' ) )
		&& $b3_put( $b3_sty_dir . '/assets/css/front.css', ".ysmcp03sb-card{margin:0}\n.ysmcp03sb-card--wide{width:100%}\n.ysmcp03sb-inner{padding:0}\n" )
		&& $b3_put( $b3_sty_dir . '/blocks/box/block.json', $b3_block_json( 'ysmcp03sb/box', [ 'attributes' => [ 'title' => [ 'type' => 'string' ] ] ] ) );
	// 假模組夾具的區塊（命名空間換成 ysmcp03acme/）。
	foreach ( $b3_fix['blocks'] as $b3_name => $b3_row ) {
		$b3_extra = [ 'attributes' => (array) $b3_row['attributes'] ];
		foreach ( [ 'parent', 'ancestor', 'allowedBlocks', 'supports', 'example' ] as $b3_k ) {
			if ( isset( $b3_row[ $b3_k ] ) ) {
				$b3_extra[ $b3_k ] = $b3_row[ $b3_k ];
			}
		}
		$b3_made = $b3_made && $b3_put( $b3_dir . '/blocks/acme-' . substr( (string) $b3_name, strlen( $b3_ns_to ) ) . '/block.json', $b3_block_json( (string) $b3_name, $b3_extra ) );
	}
	foreach ( $b3_test_blocks as $b3_short => $b3_extra ) {
		$b3_made = $b3_made && $b3_put( $b3_dir . '/blocks/b3-' . $b3_short . '/block.json', $b3_block_json( 'ysmcp03b3/' . $b3_short, $b3_extra ) );
	}
	// SKILLS：夾具 skills-a 的檔（只換命名空間）＋巢狀測試用的 .md 與 .json。
	foreach ( array_merge( $b3_skill_md, $b3_skill_js ) as $b3_rel ) {
		$b3_src  = (string) file_get_contents( $b3_fx_skill . $b3_rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$b3_made = $b3_made && '' !== $b3_src && $b3_put( $b3_dir . '/ys-mcp-skills/' . $b3_rel, str_replace( $b3_ns_from, $b3_ns_to, $b3_src ) );
	}
	$b3_made = $b3_made && $b3_put( $b3_dir . '/ys-mcp-skills/ysmcp03-b3-nested.md', $b3_nested_md ) && $b3_put( $b3_dir . '/ys-mcp-skills/examples/ysmcp03-b3-nested.json', $b3_nested_json );
	if ( ! $b3_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	require_once $b3_dir . '/' . $b3_slug . '.php';
	require_once $b3_sty_dir . '/' . $b3_sty_slug . '.php';
	foreach ( (array) glob( $b3_dir . '/blocks/*', GLOB_ONLYDIR ) as $b3_bdir ) {
		$b3_type = register_block_type( (string) $b3_bdir );
		if ( $b3_type instanceof \WP_Block_Type ) {
			$b3_blocks[] = $b3_type->name;
		}
	}
	$b3_type = register_block_type( $b3_sty_dir . '/blocks/box' );
	if ( $b3_type instanceof \WP_Block_Type ) {
		$b3_blocks[] = $b3_type->name;
	}
	// 在 init 之後註冊的區塊不會自動加上 supports 的屬性（className 等），補跑一次（只補沒有的屬性）。
	if ( class_exists( '\WP_Block_Supports' ) ) {
		\WP_Block_Supports::init();
	}
	// SKILLS 索引：只放這個暫時模組的 skills 資料夾（假模組不是啟用中的外掛，roots() 看不到）。
	$b3_index = YSSkillRepository::build(
		[
			[
				'id'     => 'plugin:' . $b3_slug,
				'layer'  => 'module',
				'rank'   => 2,
				'dir'    => $b3_dir . '/ys-mcp-skills',
				'anchor' => $b3_dir,
				'label'  => 'plugins/' . $b3_slug . '/ys-mcp-skills',
				'module' => $b3_slug,
			],
		]
	);
	YSModuleRegistry::verify_sources( false );
	$b3_reload();
	$b3_mod = YSModuleRegistrations::module( $b3_slug );
	if ( ! isset( $b3_mod['class_prefixes']['acme-'] ) ) {
		echo 'INFO  類別前綴 acme- 沒採用（站上別的 CSS 或註冊撞到），改用 ysmcp03am-：' . $b3_json( $b3_mod['rejected'] ?? null ) . "\n";
		$b3_prefix = 'ysmcp03am-';
		$b3_reload();
		$b3_mod = YSModuleRegistrations::module( $b3_slug );
	}
	$b3_sty_mod = YSModuleRegistrations::module( $b3_sty_slug );
	$b3_check(
		'[0] 前提：兩個暫時模組收下、在模組清單；區塊都註冊並歸給模組（假模組夾具 ' . count( $b3_fix['blocks'] ) . ' 個＋測試 6 個＋ysmcp03sb/box）；類別前綴 ' . $b3_prefix . ' 與 ysmcp03sb- 採用、ysmcp03sb-card 宣告收下',
		true === ( $GLOBALS['ysmcp03_b3_result']['acme'] ?? null ) && true === ( $GLOBALS['ysmcp03_b3_result']['sty'] ?? null )
			&& 'active' === ( $b3_mod['status'] ?? '' ) && 'active' === ( $b3_sty_mod['status'] ?? '' )
			&& count( $b3_blocks ) === count( $b3_fix['blocks'] ) + 7
			&& $b3_slug === YSModuleRegistry::module_of_block( 'ysmcp03acme/hero-slide' ) && $b3_slug === YSModuleRegistry::module_of_block( 'ysmcp03b3/item' )
			&& $b3_sty_slug === YSModuleRegistry::module_of_block( 'ysmcp03sb/box' )
			&& isset( $b3_mod['class_prefixes'][ $b3_prefix ] ) && isset( $b3_sty_mod['class_prefixes']['ysmcp03sb-'] ) && isset( $b3_sty_mod['style_classes']['ysmcp03sb-card'] ),
		$b3_json( [ $GLOBALS['ysmcp03_b3_result'] ?? null, $b3_mod['status'] ?? null, $b3_sty_mod['status'] ?? null, count( $b3_blocks ), $b3_mod['rejected'] ?? null, $b3_sty_mod['rejected'] ?? null, YSModuleRegistry::module_of_block( 'ysmcp03acme/hero-slide' ) ] )
	);
	$b3_skill_names = array_map( static fn( $s ) => (string) $s['name'], (array) ( $b3_index['skills'] ?? [] ) );
	$b3_check(
		'[0] 前提：假模組的 SKILLS 索引有夾具 7 個 .md、巢狀測試 1 個 .md，範例 18 個（夾具 9＋2＋6、測試 1），沒有錯誤',
		8 === count( $b3_skill_names ) && in_array( 'acme-hero-slider', $b3_skill_names, true ) && in_array( 'ysmcp03-b3-nested', $b3_skill_names, true )
			&& 18 === count( (array) ( $b3_index['examples'] ?? [] ) ) && [] === (array) ( $b3_index['errors'] ?? [] ),
		$b3_json( [ $b3_skill_names, count( (array) ( $b3_index['examples'] ?? [] ) ), $b3_index['errors'] ?? null ] )
	);
	$b3_check(
		'[0] 前提：hero-slide 有 className 屬性（supports 補上）、buttons 是 array、acmeDesign 是 object',
		isset( \WP_Block_Type_Registry::get_instance()->get_registered( 'ysmcp03acme/hero-slide' )->attributes['className'] )
			&& 'array' === ( \WP_Block_Type_Registry::get_instance()->get_registered( 'ysmcp03acme/hero-slide' )->attributes['buttons']['type'] ?? '' )
			&& 'object' === ( \WP_Block_Type_Registry::get_instance()->get_registered( 'ysmcp03acme/hero-slide' )->attributes['acmeDesign']['type'] ?? '' )
	);

	// ═══════════════ 1. className 撞模組保留前綴 ═══════════════
	$b3_try(
		'[1] core/paragraph 的 className 用沒宣告 style_classes 的模組保留前綴（模組 CSS 有這個類別）：拒收 ys_mcp_block_attrs_invalid，訊息寫模組、前綴、「區塊 render 自己輸出」、「沒有宣告能手寫的 style_classes」，details 的 rule=module_reserved_prefix',
		static function () use ( $b3_cc, $b3_para, $b3_tok, $b3_err, $b3_msg, $b3_rules, $b3_json, &$b3_prefix, $b3_slug ) {
			$r   = $b3_cc( $b3_para( $b3_tok( 'slide-photo' ), '一段字' ) );
			$msg = $b3_msg( $r );
			$ok  = $b3_err( $r ) && false !== strpos( $msg, $b3_tok( 'slide-photo' ) ) && false !== strpos( $msg, '保留前綴 ' . $b3_prefix ) && false !== strpos( $msg, $b3_slug )
				&& false !== strpos( $msg, 'render 自己輸出' ) && false !== strpos( $msg, '沒有宣告能手寫的 style_classes' ) && in_array( 'module_reserved_prefix', $b3_rules( $r ), true );
			return $ok ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[1] 模組區塊（假模組夾具 hero-slide）的 className 用保留前綴：拒收，訊息寫保留前綴',
		static function () use ( $b3_cc, $b3_slide, $b3_tok, $b3_err, $b3_msg, $b3_json ) {
			$r = $b3_cc(
				$b3_slide(
					[
						'layout'    => 'text',
						'title'     => '標題',
						'className' => $b3_tok( 'slide-photo' ),
					]
				)
			);
			return $b3_err( $r ) && false !== strpos( $b3_msg( $r ), $b3_tok( 'slide-photo' ) ) && false !== strpos( $b3_msg( $r ), '保留前綴' ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[1] 保留前綴、模組 CSS 也沒有的類別：一樣拒收（訊息不提 render）',
		static function () use ( $b3_cc, $b3_para, $b3_tok, $b3_err, $b3_msg, $b3_json ) {
			$r = $b3_cc( '<!-- wp:group ' . serialize_block_attributes( [ 'className' => $b3_tok( 'made-up' ) ] ) . ' --><div class="wp-block-group ' . esc_attr( $b3_tok( 'made-up' ) ) . '"></div><!-- /wp:group -->' );
			return $b3_err( $r ) && false !== strpos( $b3_msg( $r ), $b3_tok( 'made-up' ) ) && false === strpos( $b3_msg( $r ), 'render 自己輸出' ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[1] 模組宣告的 style_classes（ysmcp03sb-card、修飾類別 ysmcp03sb-card--wide）與一般類別：core/group、模組區塊 ysmcp03sb/box 都照收，沒有保留前綴的警告',
		static function () use ( $b3_cc, $b3_blk, $b3_warns, $b3_has, $b3_json ) {
			$a = $b3_cc( '<!-- wp:group ' . serialize_block_attributes( [ 'className' => 'ysmcp03sb-card ysmcp03sb-card--wide alignwide my-own-x' ] ) . ' --><div class="wp-block-group ysmcp03sb-card ysmcp03sb-card--wide alignwide my-own-x"></div><!-- /wp:group -->' );
			$b = $b3_cc( $b3_blk( 'ysmcp03sb/box', [ 'className' => 'ysmcp03sb-card' ] ) );
			$ok = ! is_wp_error( $a ) && ! is_wp_error( $b ) && ! $b3_has( $b3_warns( $a ), '保留前綴' ) && ! $b3_has( $b3_warns( $b ), '保留前綴' );
			return $ok ? true : $b3_json( [ $a, $b ] );
		}
	);
	$b3_try(
		'[1] 有宣告 style_classes 的模組、沒宣告的類別（ysmcp03sb-inner，模組 CSS 有）：拒收，訊息指到 module-get 的 registration.style_classes',
		static function () use ( $b3_cc, $b3_para, $b3_err, $b3_msg, $b3_json ) {
			$r   = $b3_cc( $b3_para( 'ysmcp03sb-inner', 'x' ) );
			$msg = $b3_msg( $r );
			return $b3_err( $r ) && false !== strpos( $msg, 'ysmcp03sb-inner' ) && false !== strpos( $msg, 'registration.style_classes' ) && false !== strpos( $msg, 'render 自己輸出' ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[1] 代稱推出來的樣式前綴（ysmcp03-040b3-acme-）也算保留：拒收',
		static function () use ( $b3_cc, $b3_para, $b3_err, $b3_json ) {
			$r = $b3_cc( $b3_para( 'ysmcp03-040b3-acme-x', 'x' ) );
			return $b3_err( $r ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[1] reserved_class_hits：一般類別不算、保留前綴算；0.4.0-beta.4 起 greenshift-blocks/* 也套（selftest-040b4 第 1 段）',
		static function () use ( $b3_tok, $b3_json ) {
			$gs    = YSModuleBlockRules::reserved_class_hits( 'greenshift-blocks/element', $b3_tok( 'slide-photo' ) );
			$plain = YSModuleBlockRules::reserved_class_hits( 'core/paragraph', 'alignwide has-text-color my-x is-style-y' );
			$hit   = YSModuleBlockRules::reserved_class_hits( 'core/paragraph', 'my-x ' . $b3_tok( 'slide-photo' ) );
			return 1 === count( $gs ) && [] === $plain && 1 === count( $hit ) && $b3_tok( 'slide-photo' ) === ( $hit[0]['token'] ?? '' ) ? true : $b3_json( [ $gs, $plain, $hit ] );
		}
	);
	// 舊內容：只擋新增或改動的（多重集合）。
	$b3_old = $b3_para( $b3_tok( 'slide-photo' ), '舊的段落' );
	$b3_try(
		'[1] 舊內容沒變（後面加一段沒有 class 的）：不擋，警告「沒有變動的既有區塊不合規」並寫出類別',
		static function () use ( $b3_cc, $b3_old, $b3_plain, $b3_tok, $b3_warns, $b3_has, $b3_json ) {
			$r = $b3_cc( $b3_old . "\n\n" . $b3_plain( '新段落' ), [ 'update' => true, 'old' => $b3_old ] );
			return ! is_wp_error( $r ) && $b3_has( $b3_warns( $r ), '沒有變動的既有區塊不合規' ) && $b3_has( $b3_warns( $r ), $b3_tok( 'slide-photo' ) ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[1] 舊區塊改了文字、className 沒動：舊內容有這個類別，只警告',
		static function () use ( $b3_cc, $b3_old, $b3_para, $b3_tok, $b3_warns, $b3_has, $b3_json ) {
			$r = $b3_cc( $b3_para( $b3_tok( 'slide-photo' ), '改過的段落' ), [ 'update' => true, 'old' => $b3_old ] );
			return ! is_wp_error( $r ) && $b3_has( $b3_warns( $r ), $b3_tok( 'slide-photo' ) ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[1] 舊的一段沒變、另外新增一段用同一個類別：舊的只有一個，新的那段（path 1）拒收',
		static function () use ( $b3_cc, $b3_old, $b3_para, $b3_tok, $b3_err, $b3_json ) {
			$r    = $b3_cc( $b3_old . "\n\n" . $b3_para( $b3_tok( 'slide-photo' ), '另一段' ), [ 'update' => true, 'old' => $b3_old ] );
			$data = is_wp_error( $r ) ? $r->get_error_data() : null;
			return $b3_err( $r ) && '1' === (string) ( $data['details'][0]['block_path'] ?? '' ) ? true : $b3_json( [ $r, $data ] );
		}
	);
	$b3_try(
		'[1] 刪掉舊的那段：不擋',
		static function () use ( $b3_cc, $b3_old, $b3_plain, $b3_json ) {
			$r = $b3_cc( $b3_plain( '只剩這段' ), [ 'update' => true, 'old' => $b3_old ] );
			return ! is_wp_error( $r ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[1] 舊區塊的 className 多加一個保留前綴類別：拒收新加的（訊息只有新加的那個）',
		static function () use ( $b3_cc, $b3_old, $b3_para, $b3_tok, $b3_err, $b3_msg, $b3_json ) {
			$r   = $b3_cc( $b3_para( $b3_tok( 'slide-photo' ) . ' ' . $b3_tok( 'hero' ), '舊的段落' ), [ 'update' => true, 'old' => $b3_old ] );
			$msg = $b3_msg( $r );
			return $b3_err( $r ) && false !== strpos( $msg, $b3_tok( 'hero' ) ) && false === strpos( $msg, $b3_tok( 'slide-photo' ) ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[1] block-update 的 attributes（validate_attrs 帶原本的屬性）：className 跟原本一樣只算 legacy；多加的拒收；沒有原本的值（沿用的舊鍵）一樣是錯（呼叫端降成警告）',
		static function () use ( $b3_v, $b3_tok, $b3_has, $b3_json ) {
			$same = $b3_v( 'core/paragraph', [ 'className' => $b3_tok( 'slide-photo' ) ], [ 'className' ], [ 'className' => $b3_tok( 'slide-photo' ) ] );
			$more = $b3_v( 'core/paragraph', [ 'className' => $b3_tok( 'slide-photo' ) . ' ' . $b3_tok( 'hero' ) ], [ 'className' ], [ 'className' => $b3_tok( 'slide-photo' ) ] );
			$left = $b3_v( 'core/paragraph', [ 'className' => $b3_tok( 'slide-photo' ) ], [ 'className' ] );
			$ok   = [] === $same['errors'] && $b3_has( $same['legacy'], $b3_tok( 'slide-photo' ) )
				&& $b3_has( $more['errors'], $b3_tok( 'hero' ) ) && ! $b3_has( $more['errors'], $b3_tok( 'slide-photo' ) )
				&& $b3_has( $left['errors'], $b3_tok( 'slide-photo' ) );
			return $ok ? true : $b3_json( [ $same, $more, $left ] );
		}
	);
	$b3_try(
		'[1] block-insert 的標記檢查（check_markup）：拒收 ys_mcp_block_attrs_invalid',
		static function () use ( $b3_call, $b3_para, $b3_tok, $b3_err, $b3_json ) {
			$r = $b3_call( YSBlockTools::class, 'check_markup', [ $b3_para( $b3_tok( 'hero' ), 'x' ), false, true ] );
			return $b3_err( $r ) ? true : $b3_json( $r );
		}
	);

	// ═══════════════ 2. 巢狀子區塊的子欄位定義 ═══════════════
	$b3_try(
		'[2] item（只出現在外層 wrap 裡）的 links：.md fence 的 label／url、skills .json（block 是外層）的 icon、模組 examples 的 rel 都認得，照收',
		static function () use ( $b3_v, $b3_clean, $b3_json ) {
			$r = $b3_v(
				'ysmcp03b3/item',
				[
					'links' => [
						[
							'label' => 'L',
							'url'   => '/u',
							'icon'  => 'i',
							'rel'   => 'r',
						],
					],
				],
				[ 'links' ]
			);
			return $b3_clean( $r ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[2] item 的 links 自創 color：拒收，訊息帶「這個欄位區塊不認得，不會生效」，依據列出 SKILLS 的 .md 標記、SKILLS 範例、模組的 examples',
		static function () use ( $b3_v, $b3_has, $b3_phrase, $b3_json ) {
			$r  = $b3_v( 'ysmcp03b3/item', [ 'links' => [ [ 'label' => 'L', 'color' => 'red' ] ] ], [ 'links' ] );
			$ok = $b3_has( $r['errors'], 'color' ) && $b3_has( $r['errors'], $b3_phrase ) && $b3_has( $r['errors'], 'SKILLS 的 .md 標記' ) && $b3_has( $r['errors'], 'SKILLS 範例' ) && $b3_has( $r['errors'], '模組的 examples' );
			return $ok ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[2] fence 資訊字串標 wrong 的反例不算定義：links 的 bogus、cfg 的 zzz 拒收',
		static function () use ( $b3_v, $b3_has, $b3_json ) {
			$a = $b3_v( 'ysmcp03b3/item', [ 'links' => [ [ 'label' => 'L', 'bogus' => 'x' ] ] ], [ 'links' ] );
			$b = $b3_v( 'ysmcp03b3/item', [ 'cfg' => [ 'zzz' => '1' ] ], [ 'cfg' ] );
			return $b3_has( $a['errors'], 'bogus' ) && $b3_has( $b['errors'], 'zzz' ) ? true : $b3_json( [ $a, $b ] );
		}
	);
	$b3_try(
		'[2] 物件屬性 cfg 的子鍵：.md 的 a、skills .json 的 b 照收；自創 c 拒收',
		static function () use ( $b3_v, $b3_clean, $b3_has, $b3_json ) {
			$a = $b3_v(
				'ysmcp03b3/item',
				[
					'cfg' => [
						'a' => '1',
						'b' => '2',
					],
				],
				[ 'cfg' ]
			);
			$b = $b3_v( 'ysmcp03b3/item', [ 'cfg' => [ 'c' => '3' ] ], [ 'cfg' ] );
			return $b3_clean( $a ) && $b3_has( $b['errors'], '子鍵：c' ) ? true : $b3_json( [ $a, $b ] );
		}
	);
	$b3_try(
		'[2] 別的區塊 block.json 的 example.innerBlocks：inner 的 rows（k、v）照收；自創 zz 拒收，依據寫 block.json 的 example',
		static function () use ( $b3_v, $b3_clean, $b3_has, $b3_json ) {
			$a = $b3_v(
				'ysmcp03b3/inner',
				[
					'rows' => [
						[
							'k' => 'b',
							'v' => '2',
						],
					],
				],
				[ 'rows' ]
			);
			$b = $b3_v( 'ysmcp03b3/inner', [ 'rows' => [ [ 'k' => 'b', 'zz' => '2' ] ] ], [ 'rows' ] );
			return $b3_clean( $a ) && $b3_has( $b['errors'], 'zz' ) && $b3_has( $b['errors'], 'block.json 的 example' ) ? true : $b3_json( [ $a, $b ] );
		}
	);
	$b3_try(
		'[2] schema 優先：typed 的 pairs（items.properties 有 k、v）、opt（properties 有 a）照收；模組 examples 多寫的 extra、b 拒收，依據只寫 block.json',
		static function () use ( $b3_v, $b3_clean, $b3_has, $b3_json ) {
			$ok_a = $b3_v(
				'ysmcp03b3/typed',
				[
					'pairs' => [
						[
							'k' => 'a',
							'v' => 2,
						],
					],
					'opt'   => [ 'a' => 'x' ],
				]
			);
			$bad1 = $b3_v( 'ysmcp03b3/typed', [ 'pairs' => [ [ 'k' => 'a', 'extra' => 'z' ] ] ] );
			$bad2 = $b3_v( 'ysmcp03b3/typed', [ 'opt' => [ 'a' => 'x', 'b' => 'y' ] ] );
			$ok   = $b3_clean( $ok_a ) && $b3_has( $bad1['errors'], 'extra' ) && $b3_has( $bad1['errors'], '依據：block.json 的 items.properties）' )
				&& $b3_has( $bad2['errors'], '子鍵：b' ) && $b3_has( $bad2['errors'], '依據：block.json 的 properties）' );
			return $ok ? true : $b3_json( [ $ok_a, $bad1, $bad2 ] );
		}
	);
	$b3_try(
		'[2] 整篇內容（check_content）：外層 wrap 裡 item 的 links 自創 color 拒收',
		static function () use ( $b3_cc, $b3_item, $b3_err, $b3_msg, $b3_phrase, $b3_json ) {
			$r = $b3_cc( $b3_item( [ 'links' => [ [ 'label' => 'L', 'color' => 'red' ] ] ] ) );
			return $b3_err( $r ) && false !== strpos( $b3_msg( $r ), $b3_phrase ) && false !== strpos( $b3_msg( $r ), 'color' ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[2] 宣告過的頂層物件屬性 acmeDesign（預設空物件、沒有範例）：寫 {} 或有子鍵都不算自創（沒有錯誤）',
		static function () use ( $b3_cc, $b3_json ) {
			$markup = '<!-- wp:ysmcp03acme/hero-slider {"kind":"text"} -->' . "\n"
				. '<!-- wp:ysmcp03acme/hero-slide {"layout":"text","title":"A","acmeDesign":{}} /-->' . "\n"
				. '<!-- wp:ysmcp03acme/hero-slide {"layout":"text","title":"B","acmeDesign":{"title":{"d":{"size":"20"}}}} /-->' . "\n"
				. '<!-- /wp:ysmcp03acme/hero-slider -->';
			$r      = $b3_cc( $markup );
			return ! is_wp_error( $r ) ? true : $b3_json( $r );
		}
	);
	// 站上用法：草稿用了 bare 的 p，以及 item links 的 color（之前寫壞的內容）。
	$b3_posts[] = (int) wp_insert_post(
		[
			'post_type'    => 'post',
			'post_title'   => 'ysmcp03-040b3-usage',
			'post_status'  => 'draft',
			'post_content' => $b3_blk( 'ysmcp03b3/bare', [ 'things' => [ [ 'p' => '1' ] ] ] ) . "\n\n" . $b3_item( [ 'links' => [ [ 'label' => 'x', 'color' => 'red' ] ] ] ),
		]
	);
	YSModuleRegistry::reset();
	YSModuleBlockRules::reset();
	$b3_inject();
	$b3_check( '[2] 前提：草稿 ysmcp03-040b3-usage 建好', $b3_posts[0] > 0 && 'ysmcp03-040b3-usage' === get_the_title( $b3_posts[0] ) );
	$b3_try(
		'[2] 站上內容不當定義：草稿用過 links 的 color，照樣拒收',
		static function () use ( $b3_v, $b3_has, $b3_json ) {
			$r = $b3_v( 'ysmcp03b3/item', [ 'links' => [ [ 'label' => 'L', 'color' => 'blue' ] ] ], [ 'links' ] );
			return $b3_has( $r['errors'], 'color' ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[2] 完全沒有定義（bare 的 things）：照舊只警告（列出站上認得的 p），不拒收',
		static function () use ( $b3_v, $b3_has, $b3_phrase, $b3_json ) {
			$r = $b3_v(
				'ysmcp03b3/bare',
				[
					'things' => [
						[
							'p' => '2',
							'q' => '3',
						],
					],
				]
			);
			return [] === $r['errors'] && $b3_has( $r['warnings'], $b3_phrase ) && $b3_has( $r['warnings'], 'q' ) ? true : $b3_json( $r );
		}
	);

	// ═══════════════ 3. 假模組夾具（skills-a）回歸 ═══════════════
	$b3_examples = array_values(
		array_filter(
			(array) ( $b3_index['examples'] ?? [] ),
			static fn( $e ) => is_array( $e ) && 0 === strpos( (string) ( $e['block'] ?? '' ), 'ysmcp03acme/' )
		)
	);
	$b3_md_fences = [];
	$b3_md_neg    = []; // 資訊字串標「反例」的 fence：不算定義，要被拒收。
	foreach ( $b3_skill_md as $b3_rel ) {
		foreach ( $b3_fences( (string) file_get_contents( $b3_dir . '/ys-mcp-skills/' . $b3_rel ) ) as $b3_i => $b3_fence ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false !== strpos( $b3_fence['body'], '<!-- wp:' ) ) {
				$b3_row = [ 'label' => $b3_rel . ' 第 ' . ( $b3_i + 1 ) . ' 段（info=' . ( '' !== $b3_fence['info'] ? $b3_fence['info'] : '空' ) . '）' ] + $b3_fence;
				if ( false !== strpos( $b3_fence['info'], '反例' ) ) {
					$b3_md_neg[] = $b3_row;
				} else {
					$b3_md_fences[] = $b3_row;
				}
			}
		}
	}
	$b3_check( '[3] 前提：夾具的 .json 範例 17 個（hero-slider 9、photo-carousel 2、product-blocks 6）、.md 有區塊標記的 fence 8 段、標反例的 1 段', 17 === count( $b3_examples ) && 8 === count( $b3_md_fences ) && 1 === count( $b3_md_neg ), count( $b3_examples ) . '／' . count( $b3_md_fences ) . '／' . count( $b3_md_neg ) );
	foreach ( $b3_md_neg as $b3_f ) {
		$b3_try(
			'[3] 反例 fence（' . $b3_f['label'] . '）：不算定義，整段拒收 ys_mcp_block_attrs_invalid（按鈕自創 color）',
			static function () use ( $b3_cc, $b3_f, $b3_err, $b3_msg, $b3_json ) {
				$r = $b3_cc( (string) $b3_f['body'] );
				return $b3_err( $r ) && false !== strpos( $b3_msg( $r ), 'color' ) ? true : $b3_json( $r );
			}
		);
	}
	$b3_regress = static function ( string $label, string $markup ) use ( $b3_cc, $b3_check, $b3_json ): void {
		try {
			$r = $b3_cc( $markup );
		} catch ( \Throwable $e ) {
			$r = new \WP_Error( 'exception', get_class( $e ) . '：' . $e->getMessage() );
		}
		$b3_check( '[3] 回歸：' . $label . ' 沒有錯誤', ! is_wp_error( $r ), $b3_json( $r ) );
		foreach ( is_array( $r ) ? (array) $r['warnings'] : [] as $w ) {
			echo '      警告：' . mb_substr( (string) $w, 0, 400 ) . "\n";
		}
	};
	foreach ( $b3_examples as $b3_e ) {
		$b3_regress( basename( (string) $b3_e['source'] ) . '「' . mb_substr( (string) $b3_e['title'], 0, 40 ) . '」', (string) $b3_e['markup'] );
	}
	foreach ( $b3_md_fences as $b3_f ) {
		$b3_regress( $b3_f['label'], (string) $b3_f['body'] );
	}
	$b3_try(
		'[3] 對照組：hero-slide 的 className 用保留前綴（' . $b3_tok( 'slide-photo' ) . '）拒收',
		static function () use ( $b3_cc, $b3_slide, $b3_tok, $b3_err, $b3_msg, $b3_json ) {
			$r = $b3_cc(
				$b3_slide(
					[
						'layout'    => 'text',
						'tone'      => 'dark',
						'title'     => '精準測量',
						'className' => $b3_tok( 'slide-photo' ),
					]
				)
			);
			return $b3_err( $r ) && false !== strpos( $b3_msg( $r ), '保留前綴' ) && false !== strpos( $b3_msg( $r ), $b3_tok( 'slide-photo' ) ) ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[3] 對照組：hero-slide 的 buttons 自創 color 拒收（認得的欄位 label、url、newTab、variant，依據含 SKILLS 範例與 SKILLS 的 .md 標記）',
		static function () use ( $b3_cc, $b3_slide, $b3_err, $b3_msg, $b3_phrase, $b3_json ) {
			$r   = $b3_cc(
				$b3_slide(
					[
						'layout'  => 'text',
						'title'   => '精準測量',
						'buttons' => [
							[
								'label'   => '了解更多',
								'url'     => '/products/',
								'newTab'  => false,
								'variant' => 'line',
								'color'   => 'orange',
							],
						],
					]
				)
			);
			$msg = $b3_msg( $r );
			echo '      訊息：' . mb_substr( $msg, 0, 600 ) . "\n";
			$ok = $b3_err( $r ) && false !== strpos( $msg, $b3_phrase ) && false !== strpos( $msg, 'color' ) && false !== strpos( $msg, 'variant' ) && false !== strpos( $msg, 'newTab' )
				&& false !== strpos( $msg, 'SKILLS 範例' ) && false !== strpos( $msg, 'SKILLS 的 .md 標記' );
			return $ok ? true : $b3_json( $r );
		}
	);
	$b3_try(
		'[3] 對照組：hero-slide 的 buttons 只用範例裡的欄位（label、url、newTab、variant）照收',
		static function () use ( $b3_cc, $b3_slide, $b3_json ) {
			$r = $b3_cc(
				$b3_slide(
					[
						'layout'  => 'text',
						'title'   => '精準測量',
						'buttons' => [
							[
								'label'   => '了解更多',
								'url'     => '/products/',
								'newTab'  => true,
								'variant' => 'solid',
							],
						],
					]
				)
			);
			return ! is_wp_error( $r ) ? true : $b3_json( $r );
		}
	);

	// ═══════════════ 4. 權限預設 read 的說明 ═══════════════
	$b3_try(
		'[4] PRESET_HINTS[read] 寫「含訂單、表單填寫等個資，綁定帳號看得到的都讀得到」',
		static function () {
			$hint = (string) ( YSToolScope::PRESET_HINTS['read'] ?? '' );
			return false !== strpos( $hint, '含訂單、表單填寫等個資，綁定帳號看得到的都讀得到' ) ? true : $hint;
		}
	);

	// ═══════════════ V. 版本與文件 ═══════════════
	$b3_try(
		'[V] 版本 0.4.0-beta.3 以上（外掛標頭跟常數一致）；CHANGELOG 的 1.0.0 段寫到 className、保留前綴、巢狀',
		static function () use ( $b3_read ) {
			$main = $b3_read( 'ys-mcp.php' );
			$log  = $b3_read( 'CHANGELOG.md' );
			$from = strpos( $log, '## 1.0.0（2026-12-02）' );
			$sec  = false !== $from ? substr( $log, $from ) : '';
			$head = 1 === preg_match( '/\*\s*Version:\s*(\S+)\s*$/m', $main, $m ) ? $m[1] : '';
			$ok   = defined( 'YS_MCP_VERSION' ) && version_compare( YS_MCP_VERSION, '0.4.0-beta.3', '>=' ) && YS_MCP_VERSION === $head
				&& false !== $from && false !== strpos( $sec, 'className' ) && false !== strpos( $sec, '保留前綴' ) && false !== strpos( $sec, '巢狀' );
			return $ok ? true : 'YS_MCP_VERSION=' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '—' ) . ' 標頭=' . $head . ' 小節=' . ( '' !== $sec ? 'yes' : 'no' );
		}
	);
} catch ( \Throwable $e ) {
	$b3_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	wp_set_current_user( $b3_admin );
	foreach ( $b3_posts as $b3_pid ) {
		if ( $b3_pid > 0 && 0 === strpos( (string) get_the_title( $b3_pid ), 'ysmcp03-040b3' ) ) {
			wp_delete_post( $b3_pid, true );
		}
	}
	foreach ( $b3_blocks as $b3_n ) {
		if ( ( 0 === strpos( $b3_n, 'ysmcp03acme/' ) || 0 === strpos( $b3_n, 'ysmcp03b3/' ) || 0 === strpos( $b3_n, 'ysmcp03sb/' ) ) && \WP_Block_Type_Registry::get_instance()->is_registered( $b3_n ) ) {
			unregister_block_type( $b3_n );
		}
	}
	$b3_rm = static function ( string $dir, string $base ) use ( &$b3_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$b3_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	foreach ( [ $b3_dir, $b3_sty_dir ] as $b3_d ) {
		if ( 0 === strpos( basename( $b3_d ), 'ysmcp03-040b3-' ) && dirname( $b3_d ) === WP_PLUGIN_DIR ) {
			$b3_rm( $b3_d, basename( $b3_d ) );
		}
	}
	unset( $GLOBALS['ysmcp03_b3_cfg_acme'], $GLOBALS['ysmcp03_b3_cfg_sty'], $GLOBALS['ysmcp03_b3_result'] );
	YSSkillRepository::reset();
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleBlockRules::reset();
	// 快取表裡提到這輪模組的列（模組掃描、前台 CSS、類別前綴掃描，會自己重建）：讀回鍵名再刪。
	$b3_cache = YSCacheStore::table();
	$b3_likes = [];
	foreach ( [ 'ysmcp03-040b3', 'ysmcp03_b3', 'ysmcp03b3', 'ysmcp03acme', 'ysmcp03sb' ] as $b3_word ) {
		$b3_likes[] = '%' . $wpdb->esc_like( $b3_word ) . '%';
	}
	$b3_where    = implode( ' OR ', array_fill( 0, count( $b3_likes ), 'cache_key LIKE %s OR cache_value LIKE %s' ) );
	$b3_args_sql = [];
	foreach ( $b3_likes as $b3_like ) {
		$b3_args_sql[] = $b3_like;
		$b3_args_sql[] = $b3_like;
	}
	$b3_cache_sql = $wpdb->prepare( "SELECT cache_key FROM {$b3_cache} WHERE {$b3_where}", $b3_args_sql ); // phpcs:ignore WordPress.DB
	foreach ( (array) $wpdb->get_col( $b3_cache_sql ) as $b3_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b3_cache, [ 'cache_key' => (string) $b3_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b3_left_cache  = count( (array) $wpdb->get_col( $b3_cache_sql ) ); // phpcs:ignore WordPress.DB
	$b3_left_blocks = array_values( array_filter( $b3_blocks, static fn( $n ) => \WP_Block_Type_Registry::get_instance()->is_registered( $n ) ) );
	$b3_opt_after   = (array) $wpdb->get_col( $b3_opt_sql ); // phpcs:ignore WordPress.DB
	$b3_left_posts  = (int) $wpdb->get_var( $b3_left_sql ); // phpcs:ignore WordPress.DB
	$b3_posts_end   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
	$b3_check(
		'清理：暫時資料夾、區塊、草稿、快取列都刪乾淨；沒有留下文章；wp_options 名稱跟測前一樣',
		! file_exists( $b3_dir ) && ! file_exists( $b3_sty_dir ) && [] === $b3_left_blocks && 0 === $b3_left_cache && 0 === $b3_left_posts && $b3_posts_end === $b3_posts_all && $b3_opt_names === $b3_opt_after,
		$b3_json(
			[
				'dir'     => [ file_exists( $b3_dir ), file_exists( $b3_sty_dir ) ],
				'blocks'  => $b3_left_blocks,
				'cache'   => $b3_left_cache,
				'posts'   => [ $b3_left_posts, $b3_posts_all, $b3_posts_end ],
				'options' => [ array_values( array_diff( $b3_opt_after, $b3_opt_names ) ), array_values( array_diff( $b3_opt_names, $b3_opt_after ) ) ],
			]
		)
	);
}

echo "\n合計：{$b3_pass} 通過，{$b3_fail} 失敗，{$b3_skip} 略過\n";
if ( $b3_fail > 0 ) {
	exit( 1 );
}
