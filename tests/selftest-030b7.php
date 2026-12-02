<?php
/**
 * YS MCP 0.3.0-beta.7 自我測試：模組區塊陣列屬性的子欄位、核心區塊工具的 GreenShift 屬性檢查、GreenShift 舊式全域類別、
 * 「模組註冊」明細的保留前綴列、SKILLS 模組層表格欄寬
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b7.php --user=<管理員>
 *   GreenShift 沒載入的情況另跑一次：加 --skip-plugins=greenshift-animation-and-page-builder-blocks（不改資料庫）。
 * 涵蓋：
 * 1 模組區塊陣列屬性的子欄位（YSModuleBlockRules::item_check）：拿得到定義（block.json 的 items.properties／default／example、
 *   模組的範本 .json、註冊的 examples、block_docs 的「屬性[欄位/欄位]」）時，沒宣告的子欄位拒收（訊息寫「這個欄位區塊不認得，
 *   不會生效」並列出認得的欄位）；有版型屬性（kind）時照版型分開；子欄位型別照 items.properties 與範例的形狀核對；
 *   只能從站上用法推的保留警告（同一句話、列出認得的欄位）；有定義時站上用過也照樣拒收；都沒有就不管。
 * 2 核心區塊工具的 GreenShift 區塊：GreenShift 啟用時，沒在伺服器端宣告的屬性（id、localId…）不再警告「沒有宣告屬性」，
 *   GreenShift 驗證器擋的（inlineCssStyles、style）照擋；有宣告的屬性照樣核型別；GreenShift 沒啟用時照舊。
 * 3 GreenShift 舊式全域類別：gspb_global_settings['global_classes'] 裡不是 upsert 前綴（ys-）的條目、沒有 value 的條目，
 *   classes-list 與 site-info 列成 source: global_legacy；撞到模組類別或保留前綴標 conflicts_with_module＋警告；site-info 提醒。
 * 4 後台「模組註冊」明細：「保留前綴」一列；鍵說明表有「宣告 class_prefixes 或 style_classes 即保留前綴」。
 * 5 SKILLS 表格欄寬（ys-mcp-admin.css）：說明欄 37%、來源欄 18em 加 min-width（1440 寬實測的數字寫在 CSS 註解）。
 * 6 文件與版本。
 * 自建的東西一律帶 ysmcp03 前綴：wp-content/plugins/ysmcp03-b7-blk（沒有外掛標頭的暫時資料夾）、草稿 ysmcp03-b7-usage（含修訂版本）、
 * 快取表裡提到 ysmcp03-b7／ysmcp03b7 的列。註冊與區塊類型只存在這個程序。第 3 段暫時改 gspb_global_settings（先記原值，
 * 測完還原；原本沒有就刪掉），結束時讀回比對。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsReadTools;
use YangSheep\MCP\Tools\Modules\YSModuleBlockRules;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;

$b7_fail  = 0;
$b7_pass  = 0;
$b7_skip  = 0;
$b7_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b7_fail, &$b7_pass ): void {
	if ( $ok ) {
		++$b7_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b7_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b7_skipped = static function ( string $label, string $why ) use ( &$b7_skip ): void {
	++$b7_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b7_try = static function ( string $label, callable $fn ) use ( $b7_check ): void {
	try {
		$r = $fn();
		$b7_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b7_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b7_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$b7_put  = static function ( string $path, string $body ): bool {
	return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};
$b7_call = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};
$b7_read = static fn( string $rel ): string => (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$b7_slug  = 'ysmcp03-b7-blk';
$b7_dir   = WP_PLUGIN_DIR . '/' . $b7_slug;
$b7_file  = $b7_dir . '/' . $b7_slug . '.php';
$b7_name  = 'ysmcp03 b7 區塊模組';
$b7_block = 'ysmcp03b7/sec';
$b7_post  = 0;
if ( file_exists( $b7_dir ) || is_link( $b7_dir ) ) {
	echo "FAIL  暫時資料夾已存在（上次沒清乾淨？）：{$b7_dir}，停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b7_block ) ) {
	echo "FAIL  區塊 {$b7_block} 已經註冊（不是這個測試建的），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b7_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b7_opt_names = (array) $wpdb->get_col( $b7_opt_sql ); // phpcs:ignore WordPress.DB
// 第 3 段會暫時改 GreenShift 設定：先記原值（不存在記 null）。
$b7_gs_raw = YSGsEnvironment::raw_option();

// ─── 暫時模組（沒有外掛標頭；只 include 進這個程序）───
$b7_source = "<?php\n/**\n * ysmcp03 自我測試的暫時模組（tests/selftest-030b7.php 建立、結束時刪除；沒有外掛標頭）。\n */\n"
	. "defined( 'ABSPATH' ) || exit;\n\n"
	. "add_action(\n\t'ys_mcp_register',\n\tstatic function ( \$registrar ) {\n"
	. "\t\t\$cfg = \$GLOBALS['ysmcp03_b7_cfg'] ?? null;\n"
	. "\t\tif ( is_array( \$cfg ) ) {\n\t\t\t\$GLOBALS['ysmcp03_b7_result'] = \$registrar->module( 'ysmcp03-b7-blk', \$cfg );\n\t\t}\n\t}\n);\n";
$b7_block_json = [
	'$schema'    => 'https://schemas.wp.org/trunk/block.json',
	'apiVersion' => 3,
	'name'       => $b7_block,
	'title'      => 'ysmcp03 b7 區段',
	'category'   => 'widgets',
	'attributes' => [
		'kind'   => [
			'type'    => 'string',
			'default' => '',
		],
		'title'  => [ 'type' => 'string' ],
		// 版型決定欄位：picks、features 寫在 block_docs，features 也在範本檔，quote 在註冊的 examples，gallery 在 block.json 的 example。
		'items'  => [ 'type' => 'array' ],
		// items.properties：子欄位與型別都寫在 block.json。
		'cards'  => [
			'type'  => 'array',
			'items' => [
				'type'       => 'object',
				'properties' => [
					'title' => [ 'type' => 'string' ],
					'num'   => [ 'type' => 'number' ],
				],
			],
		],
		// default：子欄位取自預設值。
		'tags'   => [
			'type'    => 'array',
			'default' => [
				[
					'label' => '新',
					'color' => 'red',
				],
			],
		],
		// 什麼定義都沒有：只能看站上用法（第 1 段的草稿用了 foo）。
		'extras' => [ 'type' => 'array' ],
		// 什麼定義都沒有、站上也沒用過。
		'misc'   => [ 'type' => 'array' ],
	],
	'example'    => [
		'attributes' => [
			'kind'  => 'gallery',
			'items' => [
				[
					'src' => 'a.jpg',
					'alt' => 'a',
				],
			],
		],
	],
];
$b7_library = [
	'sections' => [
		[
			'title'  => '特色三欄',
			'blocks' => [
				[
					$b7_block,
					[
						'kind'  => 'features',
						'title' => '特色',
						'items' => [
							[
								'icon'  => 'leaf',
								'title' => 'A',
								'text'  => 'B',
							],
						],
					],
				],
			],
		],
	],
];
$b7_args = [
	'contract'       => 1,
	'name'           => $b7_name,
	'class_prefixes' => [ 'ysmcp03b7r-' ],
	// ysmcp03b7r-hero 不宣告：第 3 段的 D 只撞類別前綴（reserved_prefix），C 撞宣告的類別（module_class）。
	'style_classes'  => [
		'ysmcp03-b7-blk-card' => [ 'description' => '卡片（身分前綴）' ],
	],
	'block_docs'     => [
		$b7_block => "內容區段，kind 決定版型。共同欄位：title。\n- picks：指定卡片（卡片）：items[ref/title/text/media/url/linkText]\n- features：特色（卡片）：items[icon/title/text]、x.columns",
	],
	'examples'       => [
		[
			'title'       => 'quote 版型',
			'description' => '引言',
			'markup'      => '<!-- wp:' . $b7_block . ' {"kind":"quote","items":[{"q":"一句話","who":"某人"}]} /-->',
		],
	],
];
$b7_reload = static function () use ( $b7_args ): void {
	$GLOBALS['ysmcp03_b7_cfg']    = $b7_args;
	$GLOBALS['ysmcp03_b7_result'] = null;
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	if ( method_exists( YSModuleBlockRules::class, 'reset' ) ) {
		YSModuleBlockRules::reset();
	}
	YSModuleRegistrations::collect();
};
// 驗證一組屬性（只核 $touched 的鍵；預設全部）。
$b7_v = static function ( array $attrs, ?array $touched = null ) use ( $b7_block ): array {
	return YSBlockTools::validate_attrs( $b7_block, $attrs, $touched ?? array_keys( $attrs ) );
};
$b7_phrase  = '這個欄位區塊不認得，不會生效';
$b7_has     = static fn( array $rows, string $needle ): bool => [] !== array_filter( $rows, static fn( $r ) => false !== strpos( (string) $r, $needle ) );
$b7_items   = static fn( array $rows ): array => array_values( array_filter( $rows, static fn( $r ) => false !== strpos( (string) $r, ' 的 items' ) || false !== strpos( (string) $r, ' 的 cards' ) || false !== strpos( (string) $r, ' 的 tags' ) || false !== strpos( (string) $r, ' 的 extras' ) || false !== strpos( (string) $r, ' 的 misc' ) ) );
$b7_clean   = static fn( array $r ): bool => [] === $r['errors'] && [] === array_filter( $r['warnings'], static fn( $w ) => false !== strpos( (string) $w, '欄位' ) );
$b7_gs_el   = static function ( array $attrs, string $classes = 'alignfull' ): string {
	$attrs = array_merge(
		[
			'id'        => 'gsbp-b7a0001',
			'localId'   => 'gsbp-b7a0001',
			'tag'       => 'div',
			'type'      => 'inner',
			'className' => $classes,
		],
		$attrs
	);
	return '<!-- wp:greenshift-blocks/element ' . serialize_block_attributes( $attrs ) . ' --><div class="' . esc_attr( $classes ) . '"></div><!-- /wp:greenshift-blocks/element -->';
};
$b7_no_decl = static fn( array $rows ): bool => [] === array_filter( $rows, static fn( $w ) => false !== strpos( (string) $w, '沒有宣告屬性' ) );
// 舊式全域類別的測試資料：A 是 upsert 前綴（ys-）的一般全域類別；B 不是 ys- 開頭；C 沒有 value、CSS 是模組類別；D 用模組的類別前綴。
$b7_fixture = [
	[
		'value'      => 'ys-ysmcp03b7-ok',
		'type'       => 'preset',
		'label'      => 'ys-ysmcp03b7-ok',
		'css'        => '.ys-ysmcp03b7-ok{margin:0}',
		'attributes' => [ 'styleAttributes' => [ 'margin' => [ '0' ] ] ],
		'tag'        => 'div',
		'selectors'  => [],
	],
	[
		'value'     => 'ysmcp03b7legacy-scope',
		'label'     => 'ysmcp03b7legacy-scope',
		'css'       => '.ysmcp03b7legacy-scope p{margin:0}',
		'tag'       => 'section',
		'selectors' => [
			[
				'value' => ' a',
				'css'   => '.ysmcp03b7legacy-scope a{color:green}',
			],
		],
	],
	[
		'label' => '舊樣式（沒有 value）',
		'css'   => '.ysmcp03-b7-blk-card{color:red}',
	],
	[
		'value' => 'ysmcp03b7r-hero',
		'label' => 'ysmcp03b7r-hero',
		'css'   => '.ysmcp03b7r-hero{padding:0}',
	],
];
$b7_gs_write = static function ( ?string $raw ): bool {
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
$b7_by_value = static function ( array $res ): array {
	$out = [];
	foreach ( (array) ( $res['items'] ?? [] ) as $i => $item ) {
		$key         = (string) ( $item['value'] ?? '' );
		$key         = '' !== $key ? $key : '#' . implode( ',', (array) ( $item['names'] ?? [] ) );
		$out[ $key ] = $item;
	}
	return $out;
};

try {
	$b7_made = $b7_put( $b7_file, $b7_source )
		&& $b7_put( $b7_dir . '/blocks/sec/block.json', (string) wp_json_encode( $b7_block_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) )
		&& $b7_put( $b7_dir . '/blocks/library.json', (string) wp_json_encode( $b7_library, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) )
		&& $b7_put( $b7_dir . '/assets/css/front.css', ".ysmcp03b7r-hero{margin:0}\n.ysmcp03-b7-blk-card{margin:0}\n" );
	if ( ! $b7_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	require_once $b7_file;
	$b7_type = register_block_type( $b7_dir . '/blocks/sec' );
	YSModuleRegistry::verify_sources( false );
	$b7_reload();
	$b7_mod = YSModuleRegistrations::module( $b7_slug );

	$b7_check(
		'[0] 前提：暫時模組收下、在模組清單（active）；區塊 ysmcp03b7/sec 已註冊並歸給這個模組；類別前綴 ysmcp03b7r- 採用',
		true === ( $GLOBALS['ysmcp03_b7_result'] ?? null ) && 'active' === ( $b7_mod['status'] ?? '' ) && $b7_type instanceof \WP_Block_Type
			&& $b7_slug === YSModuleRegistry::module_of_block( $b7_block ) && isset( $b7_mod['class_prefixes']['ysmcp03b7r-'] ),
		$b7_json( [ $GLOBALS['ysmcp03_b7_result'] ?? null, $b7_mod['status'] ?? null, $b7_mod['rejected'] ?? null, YSModuleRegistry::module_of_block( $b7_block ) ] )
	);

	// ═══════════════ 1. 陣列屬性的子欄位 ═══════════════
	$b7_try(
		'[1] block_docs 的 items[…]：kind=picks 帶自創欄位 price 拒收，訊息寫「這個欄位區塊不認得，不會生效」、列出認得的欄位（ref…linkText）',
		static function () use ( $b7_v, $b7_phrase, $b7_has, $b7_json ) {
			$r  = $b7_v( [ 'kind' => 'picks', 'items' => [ [ 'ref' => 'post:1', 'price' => '100' ] ] ], [ 'items' ] );
			$ok = $b7_has( $r['errors'], 'price' ) && $b7_has( $r['errors'], $b7_phrase ) && $b7_has( $r['errors'], 'linkText' ) && $b7_has( $r['errors'], 'ref' );
			return $ok ? true : $b7_json( $r );
		}
	);
	$b7_try(
		'[1] kind=picks 只用宣告的欄位（ref、title、linkText）：沒有錯誤、沒有欄位警告',
		static function () use ( $b7_v, $b7_clean, $b7_json ) {
			$r = $b7_v( [ 'kind' => 'picks', 'items' => [ [ 'ref' => 'post:1', 'title' => '卡面', 'linkText' => '看更多' ] ] ], [ 'items' ] );
			return $b7_clean( $r ) ? true : $b7_json( $r );
		}
	);
	$b7_try(
		'[1] 照版型分開：kind=picks 用 features 的欄位 icon 拒收；kind=features 用 picks 的 ref 拒收',
		static function () use ( $b7_v, $b7_has, $b7_json ) {
			$a = $b7_v( [ 'kind' => 'picks', 'items' => [ [ 'ref' => 'post:1', 'icon' => 'leaf' ] ] ], [ 'items' ] );
			$b = $b7_v( [ 'kind' => 'features', 'items' => [ [ 'title' => 'A', 'ref' => 'post:1' ] ] ], [ 'items' ] );
			return $b7_has( $a['errors'], 'icon' ) && $b7_has( $b['errors'], 'ref' ) ? true : $b7_json( [ $a, $b ] );
		}
	);
	$b7_try(
		'[1] 模組範本檔（blocks/library.json 的 [名稱, 屬性] 範本）：kind=features 的 icon／title／text 照收',
		static function () use ( $b7_v, $b7_clean, $b7_json ) {
			$r = $b7_v( [ 'kind' => 'features', 'items' => [ [ 'icon' => 'sun', 'title' => 'T', 'text' => 'X' ] ] ], [ 'items' ] );
			return $b7_clean( $r ) ? true : $b7_json( $r );
		}
	);
	$b7_try(
		'[1] 註冊的 examples（kind=quote 的 q／who）照收、多一個 price 拒收',
		static function () use ( $b7_v, $b7_clean, $b7_has, $b7_json ) {
			$a = $b7_v( [ 'kind' => 'quote', 'items' => [ [ 'q' => '話', 'who' => '人' ] ] ], [ 'items' ] );
			$b = $b7_v( [ 'kind' => 'quote', 'items' => [ [ 'q' => '話', 'price' => 1 ] ] ], [ 'items' ] );
			return $b7_clean( $a ) && $b7_has( $b['errors'], 'price' ) ? true : $b7_json( [ $a, $b ] );
		}
	);
	$b7_try(
		'[1] block.json 的 example（kind=gallery 的 src／alt）照收、多一個 price 拒收',
		static function () use ( $b7_v, $b7_clean, $b7_has, $b7_json ) {
			$a = $b7_v( [ 'kind' => 'gallery', 'items' => [ [ 'src' => 'b.jpg', 'alt' => 'b' ] ] ], [ 'items' ] );
			$b = $b7_v( [ 'kind' => 'gallery', 'items' => [ [ 'src' => 'b.jpg', 'price' => 1 ] ] ], [ 'items' ] );
			return $b7_clean( $a ) && $b7_has( $b['errors'], 'price' ) ? true : $b7_json( [ $a, $b ] );
		}
	);
	$b7_try(
		'[1] block.json 的 default（tags 的 label／color，不分版型）照收、多一個 price 拒收',
		static function () use ( $b7_v, $b7_clean, $b7_has, $b7_json ) {
			$a = $b7_v( [ 'kind' => 'picks', 'tags' => [ [ 'label' => '熱', 'color' => 'blue' ] ] ], [ 'tags' ] );
			$b = $b7_v( [ 'kind' => 'features', 'tags' => [ [ 'label' => '熱', 'price' => 1 ] ] ], [ 'tags' ] );
			return $b7_clean( $a ) && $b7_has( $b['errors'], 'price' ) ? true : $b7_json( [ $a, $b ] );
		}
	);
	$b7_try(
		'[1] block.json 的 items.properties（cards 的 title：string、num：number）：照收；price 拒收；title 給數字、num 給文字拒收（型別）',
		static function () use ( $b7_v, $b7_clean, $b7_has, $b7_json ) {
			$ok_r  = $b7_v( [ 'cards' => [ [ 'title' => '卡', 'num' => 3 ] ] ] );
			$extra = $b7_v( [ 'cards' => [ [ 'title' => '卡', 'price' => 3 ] ] ] );
			$t1    = $b7_v( [ 'cards' => [ [ 'title' => 123 ] ] ] );
			$t2    = $b7_v( [ 'cards' => [ [ 'num' => 'abc' ] ] ] );
			$ok    = $b7_clean( $ok_r ) && $b7_has( $extra['errors'], 'price' ) && $b7_has( $t1['errors'], 'cards[0].title' ) && $b7_has( $t2['errors'], 'cards[0].num' );
			return $ok ? true : $b7_json( [ $ok_r, $extra, $t1, $t2 ] );
		}
	);
	$b7_try(
		'[1] 子欄位形狀照範例核對：features 的 title 給陣列拒收；項目本身不是物件拒收；值是 null 照收',
		static function () use ( $b7_v, $b7_clean, $b7_has, $b7_json ) {
			$a = $b7_v( [ 'kind' => 'features', 'items' => [ [ 'title' => [ 'x' ] ] ] ], [ 'items' ] );
			$b = $b7_v( [ 'kind' => 'features', 'items' => [ '一段字' ] ], [ 'items' ] );
			$c = $b7_v( [ 'kind' => 'picks', 'items' => [ [ 'ref' => 'post:1', 'title' => null ] ] ], [ 'items' ] );
			return $b7_has( $a['errors'], 'items[0].title' ) && $b7_has( $b['errors'], 'items[0]' ) && $b7_clean( $c ) ? true : $b7_json( [ $a, $b, $c ] );
		}
	);
	$b7_try(
		'[1] 走 block-insert 的標記檢查（check_markup）：picks＋price 整筆拒收 ys_mcp_block_attrs_invalid，訊息帶那一句',
		static function () use ( $b7_call, $b7_block, $b7_phrase, $b7_json ) {
			$res = $b7_call( YSBlockTools::class, 'check_markup', [ '<!-- wp:' . $b7_block . ' {"kind":"picks","items":[{"ref":"post:1","price":"100"}]} /-->', false, true ] );
			return is_wp_error( $res ) && 'ys_mcp_block_attrs_invalid' === $res->get_error_code() && false !== strpos( $res->get_error_message(), $b7_phrase ) ? true : $b7_json( $res );
		}
	);
	$b7_try(
		'[1] 什麼定義都沒有、站上也沒用過（misc）：照舊不管（沒有錯誤、沒有警告）',
		static function () use ( $b7_v, $b7_json ) {
			$r = $b7_v( [ 'misc' => [ [ 'a' => 1 ] ] ] );
			return [] === $r['errors'] && [] === $r['warnings'] ? true : $b7_json( $r );
		}
	);

	// 站上用法：一篇草稿用了 extras 的 foo，以及 picks 的 price（之前寫壞的內容）。
	$b7_post = (int) wp_insert_post(
		[
			'post_type'    => 'post',
			'post_title'   => 'ysmcp03-b7-usage',
			'post_status'  => 'draft',
			'post_content' => '<!-- wp:' . $b7_block . ' {"kind":"picks","items":[{"ref":"post:1","price":"9"}],"extras":[{"foo":"1"}]} /-->',
		]
	);
	YSModuleRegistry::reset();
	if ( method_exists( YSModuleBlockRules::class, 'reset' ) ) {
		YSModuleBlockRules::reset();
	}
	$b7_check( '[1] 前提：草稿 ysmcp03-b7-usage 建好', $b7_post > 0 && 'ysmcp03-b7-usage' === get_the_title( $b7_post ) );
	$b7_try(
		'[1] 只能從站上用法推（extras）：多出來的 bar 是警告、不拒收，訊息寫「這個欄位區塊不認得，不會生效」並列出認得的 foo',
		static function () use ( $b7_v, $b7_phrase, $b7_has, $b7_json ) {
			$r  = $b7_v( [ 'extras' => [ [ 'foo' => '2', 'bar' => '3' ] ] ] );
			$ok = [] === $r['errors'] && $b7_has( $r['warnings'], $b7_phrase ) && $b7_has( $r['warnings'], 'bar' ) && $b7_has( $r['warnings'], 'foo' );
			return $ok ? true : $b7_json( $r );
		}
	);
	$b7_try(
		'[1] extras 只用站上用過的 foo：沒有警告',
		static function () use ( $b7_v, $b7_json ) {
			$r = $b7_v( [ 'extras' => [ [ 'foo' => '2' ] ] ] );
			return [] === $r['errors'] && [] === $r['warnings'] ? true : $b7_json( $r );
		}
	);
	$b7_try(
		'[1] 有定義時站上用過也照樣拒收：picks 的 price（草稿裡用過）照樣拒收',
		static function () use ( $b7_v, $b7_has, $b7_json ) {
			$r = $b7_v( [ 'kind' => 'picks', 'items' => [ [ 'ref' => 'post:2', 'price' => '9' ] ] ], [ 'items' ] );
			return $b7_has( $r['errors'], 'price' ) ? true : $b7_json( $r );
		}
	);
	$b7_try(
		'[1] 不是模組區塊（core/paragraph）照舊：沒宣告的屬性是警告「沒有宣告屬性」',
		static function () use ( $b7_json ) {
			$r = YSBlockTools::validate_attrs( 'core/paragraph', [ 'ysmcp03b7Bogus' => [ [ 'a' => 1 ] ] ], [ 'ysmcp03b7Bogus' ] );
			return [] === $r['errors'] && 1 === count( $r['warnings'] ) && false !== strpos( (string) $r['warnings'][0], '沒有宣告屬性 ysmcp03b7Bogus' ) ? true : $b7_json( $r );
		}
	);

	// ═══════════════ 2. 核心區塊工具的 GreenShift 區塊 ═══════════════
	$b7_gs_on = YSGsEnvironment::available() && \WP_Block_Type_Registry::get_instance()->is_registered( 'greenshift-blocks/element' );
	if ( $b7_gs_on ) {
		$b7_try(
			'[2] GreenShift 啟用：validate_attrs 對 greenshift-blocks/element 的 id、localId、tag、type 不再警告「沒有宣告屬性」',
			static function () use ( $b7_no_decl, $b7_json ) {
				$attrs = [
					'id'        => 'gsbp-b7a0001',
					'localId'   => 'gsbp-b7a0001',
					'tag'       => 'div',
					'type'      => 'inner',
					'className' => 'alignfull',
				];
				$r     = YSBlockTools::validate_attrs( 'greenshift-blocks/element', $attrs, array_keys( $attrs ) );
				return [] === $r['errors'] && $b7_no_decl( $r['warnings'] ) ? true : $b7_json( $r );
			}
		);
		$b7_try(
			'[2] 標記檢查（check_markup）：GreenShift 區塊沒有「沒有宣告屬性」的警告',
			static function () use ( $b7_call, $b7_gs_el, $b7_no_decl, $b7_json ) {
				$res = $b7_call( YSBlockTools::class, 'check_markup', [ $b7_gs_el( [] ), false, true ] );
				return is_array( $res ) && $b7_no_decl( (array) $res['warnings'] ) ? true : $b7_json( $res );
			}
		);
		$b7_try(
			'[2] block-insert 的計畫（plan_insert，草稿最後面插一個 element）：沒有「沒有宣告屬性」的警告',
			static function () use ( $b7_call, $b7_gs_el, $b7_no_decl, $b7_post, $b7_json ) {
				$post = get_post( $b7_post );
				$plan = $b7_call( YSBlockTools::class, 'plan_insert', [ [ 'post_id' => $b7_post, 'expected_hash' => md5( (string) $post->post_content ) ], $b7_gs_el( [] ), false ] );
				return is_array( $plan ) && $b7_no_decl( (array) $plan['warnings'] ) ? true : $b7_json( is_array( $plan ) ? $plan['warnings'] : $plan );
			}
		);
		$b7_try(
			'[2] GreenShift 驗證器擋的照擋：inlineCssStyles、style 拒收 ys_mcp_greenshift_rules（check_markup 與 plan_insert）',
			static function () use ( $b7_call, $b7_gs_el, $b7_post, $b7_json ) {
				$post = get_post( $b7_post );
				$a    = $b7_call( YSBlockTools::class, 'check_markup', [ $b7_gs_el( [ 'inlineCssStyles' => '.gsbp-b7a0001{color:red}' ] ), false, true ] );
				$b    = $b7_call( YSBlockTools::class, 'check_markup', [ $b7_gs_el( [ 'style' => [ 'color' => [ 'text' => 'red' ] ] ] ), false, true ] );
				$c    = $b7_call( YSBlockTools::class, 'plan_insert', [ [ 'post_id' => $b7_post, 'expected_hash' => md5( (string) $post->post_content ) ], $b7_gs_el( [ 'inlineCssStyles' => '.gsbp-b7a0001{color:red}' ] ), false ] );
				$ok   = is_wp_error( $a ) && 'ys_mcp_greenshift_rules' === $a->get_error_code() && is_wp_error( $b ) && 'ys_mcp_greenshift_rules' === $b->get_error_code()
					&& is_wp_error( $c ) && 'ys_mcp_greenshift_rules' === $c->get_error_code();
				return $ok ? true : $b7_json( [ $a, $b, $c ] );
			}
		);
		$b7_toc = \WP_Block_Type_Registry::get_instance()->get_registered( 'greenshift-blocks/toc' );
		if ( $b7_toc instanceof \WP_Block_Type && 'boolean' === ( ( (array) $b7_toc->attributes )['dynamicTOC']['type'] ?? '' ) ) {
			$b7_try(
				'[2] 有在伺服器端宣告的屬性照樣核型別（toc 的 dynamicTOC 是 boolean，給文字拒收）',
				static function () use ( $b7_json ) {
					$r = YSBlockTools::validate_attrs( 'greenshift-blocks/toc', [ 'dynamicTOC' => 'yes' ], [ 'dynamicTOC' ] );
					return [] !== $r['errors'] ? true : $b7_json( $r );
				}
			);
		} else {
			$b7_skipped( '[2] 有在伺服器端宣告的屬性照樣核型別', '這版 GreenShift 的 toc 沒有宣告 dynamicTOC' );
		}
		$b7_skipped( '[2] GreenShift 沒啟用時照舊', '這輪 GreenShift 有啟用；用 --skip-plugins 另跑' );
	} else {
		$b7_skipped( '[2] GreenShift 啟用時的四項', 'GreenShift 沒載入' );
		$b7_try(
			'[2] GreenShift 沒啟用時照舊：greenshift-blocks/element 回「沒有在這個網站註冊」警告、不擋',
			static function () use ( $b7_json ) {
				$r = YSBlockTools::validate_attrs( 'greenshift-blocks/element', [ 'id' => 'gsbp-b7a0001' ], [ 'id' ] );
				return [] === $r['errors'] && 1 === count( $r['warnings'] ) && false !== strpos( (string) $r['warnings'][0], '沒有在這個網站註冊' ) ? true : $b7_json( $r );
			}
		);
	}

	// ═══════════════ 3. GreenShift 舊式全域類別 ═══════════════
	$b7_settings                   = YSGsEnvironment::settings( $b7_gs_raw );
	$b7_settings['global_classes'] = $b7_fixture;
	$b7_check( '[3] 前提：暫時寫入 gspb_global_settings 的 global_classes（原值已記下）', $b7_gs_write( serialize( $b7_settings ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$b7_try(
		'[3] classes-list（預設）：不是 ys- 開頭與沒有 value 的條目列成 source=global_legacy（不受預設 ys- 篩選）；ys- 的照舊 source=global；legacy_total 3、total 對得上',
		static function () use ( $b7_by_value, $b7_json ) {
			$res = YSGsReadTools::classes_list( [ 'per_page' => 100 ] );
			$by  = $b7_by_value( $res );
			$ok  = 'global' === ( $by['ys-ysmcp03b7-ok']['source'] ?? '' ) && 'global_legacy' === ( $by['ysmcp03b7legacy-scope']['source'] ?? '' )
				&& 'global_legacy' === ( $by['ysmcp03b7r-hero']['source'] ?? '' ) && 'global_legacy' === ( $by['#ysmcp03-b7-blk-card']['source'] ?? '' )
				&& 3 === (int) ( $res['legacy_total'] ?? -1 ) && 1 === (int) ( $res['global_total'] ?? -1 )
				&& (int) ( $res['total'] ?? 0 ) === (int) $res['global_total'] + (int) $res['legacy_total'] + (int) ( $res['module_total'] ?? 0 );
			return $ok ? true : $b7_json( [ array_map( static fn( $i ) => $i['source'] ?? null, $by ), $res['total'] ?? null, $res['global_total'] ?? null, $res['legacy_total'] ?? null, $res['module_total'] ?? null ] );
		}
	);
	$b7_try(
		'[3] 撞名標 conflicts_with_module＋警告：C（CSS 是模組類別 ysmcp03-b7-blk-card）module_class、D（ysmcp03b7r- 開頭）reserved_prefix；B 沒撞',
		static function () use ( $b7_by_value, $b7_slug, $b7_json ) {
			$by      = $b7_by_value( YSGsReadTools::classes_list( [ 'source' => 'global_legacy', 'per_page' => 100 ] ) );
			$c       = (array) ( $by['#ysmcp03-b7-blk-card'] ?? [] );
			$d       = (array) ( $by['ysmcp03b7r-hero'] ?? [] );
			$b       = (array) ( $by['ysmcp03b7legacy-scope'] ?? [] );
			$reasons = static fn( array $row ): array => array_values( array_unique( array_map( static fn( $x ) => (string) ( $x['reason'] ?? '' ), (array) ( $row['conflicts'] ?? [] ) ) ) );
			$ok      = true === ( $c['conflicts_with_module'] ?? null ) && in_array( 'module_class', $reasons( $c ), true ) && $b7_slug === ( $c['conflicts'][0]['module'] ?? '' ) && '' !== (string) ( $c['warning'] ?? '' )
				&& true === ( $d['conflicts_with_module'] ?? null ) && in_array( 'reserved_prefix', $reasons( $d ), true ) && 'ysmcp03b7r-' === ( $d['conflicts'][0]['prefix'] ?? '' ) && false !== strpos( (string) ( $d['warning'] ?? '' ), 'ysmcp03b7r-' )
				&& false === ( $b['conflicts_with_module'] ?? null ) && array_key_exists( 'value', $c ) && null === $c['value'] && [ 'ysmcp03-b7-blk-card' ] === ( $c['names'] ?? null ) && true === ( $c['readonly'] ?? null );
			return $ok ? true : $b7_json( [ 'b' => $b['conflicts_with_module'] ?? null, 'c' => [ array_key_exists( 'value', $c ) ? $c['value'] : 'missing', $c['names'] ?? null, $c['readonly'] ?? null, $c['conflicts'] ?? null ], 'd' => [ $d['conflicts'] ?? null, $d['warning'] ?? null ] ] );
		}
	);
	$b7_try(
		'[3] 篩選：source=global 不列舊式；source=global_legacy 只列舊式；module=代稱 不列舊式；明確 prefix 套在舊式的名稱',
		static function () use ( $b7_by_value, $b7_slug, $b7_json ) {
			$g = array_keys( $b7_by_value( YSGsReadTools::classes_list( [ 'source' => 'global', 'per_page' => 100 ] ) ) );
			$l = array_keys( $b7_by_value( YSGsReadTools::classes_list( [ 'source' => 'global_legacy', 'per_page' => 100 ] ) ) );
			$m = array_values( array_filter( (array) ( YSGsReadTools::classes_list( [ 'module' => $b7_slug, 'per_page' => 100 ] )['items'] ?? [] ), static fn( $i ) => 'module' !== ( $i['source'] ?? '' ) ) );
			$p = array_keys( $b7_by_value( YSGsReadTools::classes_list( [ 'prefix' => 'ysmcp03b7legacy-', 'per_page' => 100 ] ) ) );
			sort( $l );
			$ok = [ 'ys-ysmcp03b7-ok' ] === $g && [ '#ysmcp03-b7-blk-card', 'ysmcp03b7legacy-scope', 'ysmcp03b7r-hero' ] === $l && [] === $m && [ 'ysmcp03b7legacy-scope' ] === $p;
			return $ok ? true : $b7_json( [ $g, $l, $m, $p ] );
		}
	);
	$b7_try(
		'[3] site-info：global_class_count 1、legacy_class_count 3、legacy_conflict_count 2，legacy_note 有「有舊式全域類別，會在含 GreenShift 區塊的頁面輸出」',
		static function () use ( $b7_json ) {
			$info = YSGsReadTools::site_info();
			$ok   = 1 === (int) ( $info['global_class_count'] ?? -1 ) && 3 === (int) ( $info['legacy_class_count'] ?? -1 ) && 2 === (int) ( $info['legacy_conflict_count'] ?? -1 )
				&& false !== strpos( (string) ( $info['legacy_note'] ?? '' ), '有舊式全域類別，會在含 GreenShift 區塊的頁面輸出' );
			return $ok ? true : $b7_json( array_intersect_key( $info, array_flip( [ 'global_class_count', 'legacy_class_count', 'legacy_conflict_count', 'legacy_classes', 'legacy_note' ] ) ) );
		}
	);
	$b7_try(
		'[3] 有 value 的舊式類別在 className 引用照舊算已知（markup-validate 不報 unknown_class）',
		static function () use ( $b7_gs_el, $b7_json ) {
			$val  = YSGsReadTools::markup_validate( [ 'markup' => $b7_gs_el( [], 'ysmcp03b7legacy-scope' ) ] );
			$hits = array_filter( (array) ( $val['warnings'] ?? [] ), static fn( $w ) => 'unknown_class' === ( $w['code'] ?? '' ) );
			return [] === $hits ? true : $b7_json( $val );
		}
	);
	$b7_check( '[3] 還原 gspb_global_settings（原本沒有就刪掉）', $b7_gs_write( $b7_gs_raw ) );
	$b7_try(
		'[3] 沒有舊式類別時：site-info 的 legacy_class_count 0、legacy_note 空字串；classes-list 的 legacy_total 0',
		static function () use ( $b7_json ) {
			$info = YSGsReadTools::site_info();
			$list = YSGsReadTools::classes_list( [ 'per_page' => 1 ] );
			$ok   = 0 === (int) ( $info['legacy_class_count'] ?? -1 ) && '' === ( $info['legacy_note'] ?? null ) && 0 === (int) ( $list['legacy_total'] ?? -1 );
			return $ok ? true : $b7_json( [ $info['legacy_class_count'] ?? null, $info['legacy_note'] ?? null, $list['legacy_total'] ?? null ] );
		}
	);

	// ═══════════════ 4. 後台「模組註冊」明細 ═══════════════
	$b7_try(
		'[4] 模組註冊明細有「保留前綴」一列（列出 ysmcp03b7r- 與 ysmcp03-b7-blk-）；鍵說明表有「宣告 class_prefixes 或 style_classes 即保留前綴」',
		static function () use ( $b7_slug ) {
			ob_start();
			YSAdminMenu::include_template( 'admin/modules.php', YSModuleRegistrations::admin_data() );
			$html = (string) ob_get_clean();
			$mine = (string) strstr( $html, '<code>' . $b7_slug . '</code>' );
			$mine = (string) strstr( $mine, '</details>', true );
			$lost = [];
			if ( ! preg_match( '#<td>保留前綴</td>\s*<td><code>([^<]*)</code></td>#u', $mine, $m ) ) {
				$lost[] = '這個模組的明細沒有「保留前綴」列';
			} elseif ( false === strpos( $m[1], 'ysmcp03b7r-' ) || false === strpos( $m[1], 'ysmcp03-b7-blk-' ) ) {
				$lost[] = '保留前綴列的內容是「' . $m[1] . '」';
			}
			if ( false === strpos( $html, '宣告 class_prefixes 或 style_classes 即保留前綴' ) ) {
				$lost[] = '鍵說明表沒有「宣告 class_prefixes 或 style_classes 即保留前綴」';
			}
			return [] === $lost ? true : implode( '；', $lost );
		}
	);

	// ═══════════════ 5. SKILLS 模組層表格欄寬 ═══════════════
	$b7_try(
		'[5] ys-mcp-admin.css：來源欄 18em 加 min-width: 18em（30 字一行，名稱很長時也不被擠窄）；說明欄 37%；適用欄照舊 auto',
		static function () use ( $b7_read ) {
			$css  = $b7_read( 'assets/css/ys-mcp-admin.css' );
			$lost = [];
			$want = [
				'ys-mcp-col-source'  => [ '(?<![a-z-])width:\s*18em\s*;', 'min-width:\s*18em\s*;' ],
				'ys-mcp-col-desc'    => [ '(?<![a-z-])width:\s*37%\s*;' ],
				'ys-mcp-col-applies' => [ '(?<![a-z-])width:\s*auto\s*;' ],
			];
			foreach ( $want as $class => $rules ) {
				if ( ! preg_match( '/\.' . preg_quote( $class, '/' ) . '\s*\{([^}]*)\}/', $css, $m ) ) {
					$lost[] = '找不到 .' . $class;
					continue;
				}
				foreach ( $rules as $rule ) {
					if ( ! preg_match( '/' . $rule . '/', $m[1] ) ) {
						$lost[] = '.' . $class . ' 沒有 ' . stripslashes( $rule );
					}
				}
			}
			return [] === $lost ? true : implode( '；', $lost );
		}
	);

	// ═══════════════ 6. 文件與版本 ═══════════════
	$b7_try(
		'[6] 版本不早於 0.3.0-beta.7（YS_MCP_VERSION、README 寫目前版本、CHANGELOG 有 1.0.0 段）',
		static function () use ( $b7_read ) {
			$ok = defined( 'YS_MCP_VERSION' ) && version_compare( YS_MCP_VERSION, '0.3.0-beta.7', '>=' ) && false !== strpos( $b7_read( 'README.md' ), '版本：' . YS_MCP_VERSION )
				&& false !== strpos( $b7_read( 'CHANGELOG.md' ), '## 1.0.0（2026-12-02）' );
			return $ok ? true : ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '-' );
		}
	);
	$b7_try(
		'[6] 文件：module-contract 寫子欄位規則與保留前綴列；guides/greenshift.md 寫 global_legacy；guides/modules.md 與 core.md 寫新規則',
		static function () use ( $b7_read, $b7_phrase ) {
			$lost = [];
			$want = [
				'docs/module-contract.md' => [ $b7_phrase, 'items.properties', 'global_legacy', '宣告 class_prefixes 或 style_classes 即保留前綴' ],
				'guides/greenshift.md'    => [ 'global_legacy', 'conflicts_with_module', '有舊式全域類別，會在含 GreenShift 區塊的頁面輸出' ],
				'guides/modules.md'       => [ $b7_phrase ],
				'guides/core.md'          => [ 'greenshift-blocks/' ],
			];
			foreach ( $want as $rel => $needles ) {
				$text = $b7_read( $rel );
				foreach ( $needles as $needle ) {
					if ( false === strpos( $text, $needle ) ) {
						$lost[] = $rel . ' 沒有「' . $needle . '」';
					}
				}
			}
			return [] === $lost ? true : implode( '；', $lost );
		}
	);
} catch ( \Throwable $e ) {
	$b7_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	if ( YSGsEnvironment::raw_option() !== $b7_gs_raw ) {
		$b7_gs_write( $b7_gs_raw );
	}
	if ( $b7_post > 0 && 'ysmcp03-b7-usage' === get_the_title( $b7_post ) ) {
		foreach ( wp_get_post_revisions( $b7_post ) as $b7_rev ) {
			wp_delete_post_revision( $b7_rev );
		}
		wp_delete_post( $b7_post, true );
	}
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b7_block ) ) {
		unregister_block_type( $b7_block );
	}
	$b7_rm = static function ( string $dir, string $base ) use ( &$b7_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$b7_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	if ( 0 === strpos( basename( $b7_dir ), 'ysmcp03-b7-' ) && dirname( $b7_dir ) === WP_PLUGIN_DIR ) {
		$b7_rm( $b7_dir, basename( $b7_dir ) );
	}
	unset( $GLOBALS['ysmcp03_b7_cfg'], $GLOBALS['ysmcp03_b7_result'] );
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSContentModels::reset();
	// 快取表裡提到這個暫時模組的列（模組掃描、類別前綴、樣式 .css 檢查、識別字，會自己重建）：讀回鍵名再刪。
	$b7_cache = YSCacheStore::table();
	$b7_likes = [];
	foreach ( [ 'ysmcp03-b7-blk', 'ysmcp03_b7_blk', 'ysmcp03b7' ] as $b7_word ) {
		$b7_likes[] = '%' . $wpdb->esc_like( $b7_word ) . '%';
	}
	$b7_where     = implode( ' OR ', array_fill( 0, count( $b7_likes ), 'cache_key LIKE %s OR cache_value LIKE %s' ) );
	$b7_args_sql  = [];
	foreach ( $b7_likes as $b7_like ) {
		$b7_args_sql[] = $b7_like;
		$b7_args_sql[] = $b7_like;
	}
	$b7_cache_sql = $wpdb->prepare( "SELECT cache_key FROM {$b7_cache} WHERE {$b7_where}", $b7_args_sql ); // phpcs:ignore WordPress.DB
	foreach ( (array) $wpdb->get_col( $b7_cache_sql ) as $b7_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b7_cache, [ 'cache_key' => (string) $b7_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b7_left_cache = count( (array) $wpdb->get_col( $b7_cache_sql ) ); // phpcs:ignore WordPress.DB
	$b7_opt_after  = (array) $wpdb->get_col( $b7_opt_sql ); // phpcs:ignore WordPress.DB
	$b7_left_posts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = %s OR post_parent = %d", 'ysmcp03-b7-usage', max( 1, $b7_post ) ) ); // phpcs:ignore WordPress.DB
	$b7_check(
		'清理：暫時資料夾、草稿（含修訂版本）、快取表裡提到這輪模組名的列都刪乾淨；gspb_global_settings 跟測前一樣；wp_options 名稱提到 ys_mcp／ysmcp03 的列跟測前一樣',
		! file_exists( $b7_dir ) && 0 === $b7_left_posts && 0 === $b7_left_cache && YSGsEnvironment::raw_option() === $b7_gs_raw && $b7_opt_names === $b7_opt_after,
		'dir=' . ( file_exists( $b7_dir ) ? 'left' : 'gone' ) . " posts={$b7_left_posts} cache={$b7_left_cache} gs=" . ( YSGsEnvironment::raw_option() === $b7_gs_raw ? 'same' : 'diff' ) . ' options=' . $b7_json( [ array_values( array_diff( $b7_opt_after, $b7_opt_names ) ), array_values( array_diff( $b7_opt_names, $b7_opt_after ) ) ] )
	);
}

echo "\n合計：{$b7_pass} 通過，{$b7_fail} 失敗，{$b7_skip} 略過\n";
if ( $b7_fail > 0 ) {
	exit( 1 );
}
