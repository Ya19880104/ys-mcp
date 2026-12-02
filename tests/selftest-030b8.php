<?php
/**
 * YS MCP 0.3.0-beta.8 自我測試：整篇內容的區塊檢查（post-create／post-update 與其他寫 post_content 的工具）、模組區塊物件屬性的子鍵、
 * class-upsert 同步 GreenShift 的 greenshift_global_classes、source=global 撞名、SKILLS「適用」欄的標籤
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b8.php --user=<管理員>
 * 涵蓋：
 * 1 物件屬性的子鍵（YSModuleBlockRules::object_check）：block_docs 的「x.子鍵」（依版型分）、註冊的 examples、block.json 的 properties
 *   （附型別）與 default；有定義就拒收沒宣告的子鍵、核子鍵型別與形狀；additionalProperties 開著不擋；值是清單拒收；
 *   沒有定義時照站上用法給警告（寫明「這個區塊沒有宣告子鍵，是照站上已有的內容判斷的」）；都沒有就不管；
 *   模組範本 .json 第 20 個以後的實例也算定義（客戶站 library.json 實測時 layer-bottom 的 items.url 被誤擋）。
 * 2 post-create／post-update：content 有區塊標記時跟 block-insert 一樣逐區塊核（GreenShift 規則；0.3.0-beta.9 起沒動的舊區塊只警告），錯誤寫明位置與怎麼改；
 *   核准前驗證（ys_validate）就擋；純 HTML、傳統內容照收；沒送 content 不核；區塊結構不平衡拒收。
 * 3 其他寫 post_content 的工具：GreenShift page-create／page-write／block-update、media-update／media-upload 的 description、
 *   rest-request（/wp/v2/posts 新增與修改）；WooCommerce 沒裝時略過。
 * 4 class-upsert 同步 greenshift_global_classes：存在時依 value 換掉或補上（只在這份裡的條目不動）、不存在不建、讀不懂不寫。
 * 5 source=global 撞名：class-upsert 管的類別撞到模組宣告的類別或保留前綴，classes-list 標 conflicts_with_module＋警告，site-info 計數。
 * 6 SKILLS「適用」欄：每個值是不換行的小標籤，每類最多 3 個，其餘「+N」（title 放完整清單、可展開）。
 * 7 文件與版本。
 * 自建的東西一律帶 ysmcp03 前綴：wp-content/plugins/ysmcp03-b8-blk（沒有外掛標頭的暫時資料夾）、標題 ysmcp03-b8-* 的文章、頁面、
 * 附件（含修訂版本與上傳檔）、快取表裡提到 ysmcp03-b8／ysmcp03b8 的列。第 4、5 段暫時改 gspb_global_settings 與 greenshift_global_classes
 * （先記原值，測完還原；原本沒有就刪掉），結束時讀回比對。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\Core\YSMediaWriteTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsReadTools;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;
use YangSheep\MCP\Tools\Modules\YSModuleBlockRules;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\YSAbilityPolicy;

$b8_fail  = 0;
$b8_pass  = 0;
$b8_skip  = 0;
$b8_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b8_fail, &$b8_pass ): void {
	if ( $ok ) {
		++$b8_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b8_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b8_skipped = static function ( string $label, string $why ) use ( &$b8_skip ): void {
	++$b8_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b8_try = static function ( string $label, callable $fn ) use ( $b8_check ): void {
	try {
		$r = $fn();
		$b8_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b8_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b8_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$b8_put  = static function ( string $path, string $body ): bool {
	return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};
$b8_call = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};
$b8_read = static fn( string $rel ): string => (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$b8_slug  = 'ysmcp03-b8-blk';
$b8_dir   = WP_PLUGIN_DIR . '/' . $b8_slug;
$b8_file  = $b8_dir . '/' . $b8_slug . '.php';
$b8_name  = 'ysmcp03 b8 區塊模組';
$b8_block = 'ysmcp03b8/sec';
$b8_copy  = 'greenshift_global_classes';
if ( file_exists( $b8_dir ) || is_link( $b8_dir ) ) {
	echo "FAIL  暫時資料夾已存在（上次沒清乾淨？）：{$b8_dir}，停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b8_block ) ) {
	echo "FAIL  區塊 {$b8_block} 已經註冊（不是這個測試建的），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$b8_left_sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b8-' ) . '%' ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $b8_left_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有標題 ysmcp03-b8-* 的文章（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp、ysmcp03 或 GreenShift 兩份全域類別）。
$b8_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' OR option_name IN ( 'gspb_global_settings', 'greenshift_global_classes' ) ) ORDER BY option_name";
$b8_opt_names = (array) $wpdb->get_col( $b8_opt_sql ); // phpcs:ignore WordPress.DB
// 第 4、5 段會暫時改 GreenShift 兩份設定：先記原值（不存在記 null）。
$b8_raw_of     = static function ( string $name ): ?string {
	global $wpdb;
	$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB
	return null === $v ? null : (string) $v;
};
$b8_gs_raw     = YSGsEnvironment::raw_option();
$b8_copy_raw   = $b8_raw_of( $b8_copy );
$b8_opt_write  = static function ( string $name, ?string $raw ) use ( $b8_raw_of ): bool {
	global $wpdb;
	if ( null === $raw ) {
		$wpdb->delete( $wpdb->options, [ 'option_name' => $name ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	} elseif ( null === $b8_raw_of( $name ) ) {
		$wpdb->insert( $wpdb->options, [ 'option_name' => $name, 'option_value' => $raw, 'autoload' => 'auto' ], [ '%s', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->update( $wpdb->options, [ 'option_value' => $raw ], [ 'option_name' => $name ], [ '%s' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	wp_cache_delete( $name, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return $b8_raw_of( $name ) === $raw;
};

// ─── 暫時模組（沒有外掛標頭；只 include 進這個程序）───
$b8_source     = "<?php\n/**\n * ysmcp03 自我測試的暫時模組（tests/selftest-030b8.php 建立、結束時刪除；沒有外掛標頭）。\n */\n"
	. "defined( 'ABSPATH' ) || exit;\n\n"
	. "add_action(\n\t'ys_mcp_register',\n\tstatic function ( \$registrar ) {\n"
	. "\t\t\$cfg = \$GLOBALS['ysmcp03_b8_cfg'] ?? null;\n"
	. "\t\tif ( is_array( \$cfg ) ) {\n\t\t\t\$GLOBALS['ysmcp03_b8_result'] = \$registrar->module( 'ysmcp03-b8-blk', \$cfg );\n\t\t}\n\t}\n);\n";
$b8_block_json = [
	'$schema'    => 'https://schemas.wp.org/trunk/block.json',
	'apiVersion' => 3,
	'name'       => $b8_block,
	'title'      => 'ysmcp03 b8 區段',
	'category'   => 'widgets',
	'attributes' => [
		'kind'  => [
			'type'    => 'string',
			'default' => '',
		],
		'title' => [ 'type' => 'string' ],
		// 陣列屬性（beta.7 規則）：picks 的 items[ref/title] 寫在 block_docs。
		'items' => [ 'type' => 'array' ],
		// 物件屬性、沒有 properties：子鍵寫在 block_docs（picks：x.count、x.layout；features：x.columns），quote 在註冊的 examples（x.tone）。
		'x'     => [ 'type' => 'object' ],
		// 物件屬性、block.json 有 properties（附型別）。
		'opts'  => [
			'type'       => 'object',
			'properties' => [
				'size'  => [ 'type' => 'number' ],
				'label' => [ 'type' => 'string' ],
			],
		],
		// 物件屬性、子鍵取自預設值。
		'look'  => [
			'type'    => 'object',
			'default' => [
				'theme' => 'light',
				'dense' => false,
			],
		],
		// 物件屬性、properties 加 additionalProperties: true（不擋沒宣告的子鍵，有宣告的照核型別）。
		'free'  => [
			'type'                 => 'object',
			'properties'           => [ 'a' => [ 'type' => 'string' ] ],
			'additionalProperties' => true,
		],
		// 什麼定義都沒有：只能看站上用法（草稿用了 a）。
		'meta'  => [ 'type' => 'object' ],
		// 什麼定義都沒有、站上也沒用過。
		'misc'  => [ 'type' => 'object' ],
	],
];
$b8_args       = [
	'contract'       => 1,
	'name'           => $b8_name,
	'class_prefixes' => [ 'ysmcp03b8r-' ],
	'style_classes'  => [
		'ysmcp03-b8-blk-card' => [ 'description' => '卡片（身分前綴）' ],
	],
	'block_docs'     => [
		$b8_block => "內容區段，kind 決定版型。共同欄位：title。x.開頭的鍵存在屬性 x 物件裡。\n- picks：指定卡片（卡片）：items[ref/title]、x.count、x.layout\n- features：特色（卡片）：x.columns",
	],
	'examples'       => [
		[
			'title'       => 'quote 版型',
			'description' => '引言',
			'markup'      => '<!-- wp:' . $b8_block . ' {"kind":"quote","x":{"tone":"dark"}} /-->',
		],
	],
];
$b8_reload     = static function () use ( $b8_args ): void {
	$GLOBALS['ysmcp03_b8_cfg']    = $b8_args;
	$GLOBALS['ysmcp03_b8_result'] = null;
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	YSModuleBlockRules::reset();
	YSModuleRegistrations::collect();
};
$b8_v       = static fn( array $attrs, ?array $touched = null ): array => YSBlockTools::validate_attrs( $b8_block, $attrs, $touched ?? array_keys( $attrs ) );
$b8_phrase  = '這個欄位區塊不認得，不會生效';
$b8_has     = static fn( array $rows, string $needle ): bool => [] !== array_filter( $rows, static fn( $r ) => false !== strpos( (string) $r, $needle ) );
$b8_clean   = static fn( array $r ): bool => [] === $r['errors'] && [] === array_filter( $r['warnings'], static fn( $w ) => false !== strpos( (string) $w, '子鍵' ) || false !== strpos( (string) $w, '欄位' ) );
$b8_mk      = static fn( array $attrs ): string => '<!-- wp:' . $b8_block . ' ' . serialize_block_attributes( $attrs ) . ' /-->';
$b8_good    = $b8_mk( [ 'kind' => 'picks', 'title' => '精選', 'items' => [ [ 'ref' => 'post:1', 'title' => '卡' ] ], 'x' => [ 'count' => 3, 'layout' => 'grid' ] ] );
$b8_bad_top = $b8_mk( [ 'kind' => 'picks', 'ysmcp03b8Bogus' => 'x' ] );
$b8_bad_sub = $b8_mk( [ 'kind' => 'picks', 'items' => [ [ 'ref' => 'post:1', 'price' => '100' ] ] ] );
$b8_bad_obj = $b8_mk( [ 'kind' => 'picks', 'x' => [ 'count' => 3, 'price' => 100 ] ] );
$b8_gs_el   = static function ( array $attrs ): string {
	$attrs = array_merge(
		[
			'id'        => 'gsbp-b8a0001',
			'localId'   => 'gsbp-b8a0001',
			'tag'       => 'div',
			'type'      => 'inner',
			'className' => 'alignfull',
		],
		$attrs
	);
	return '<!-- wp:greenshift-blocks/element ' . serialize_block_attributes( $attrs ) . ' --><div class="alignfull"></div><!-- /wp:greenshift-blocks/element -->';
};
$b8_err     = static fn( $r, string $code ): bool => is_wp_error( $r ) && $code === $r->get_error_code();
$b8_msg     = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_message() : '';
$b8_count   = static function ( string $title ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = %s", $title ) ); // phpcs:ignore WordPress.DB
};
$b8_ab      = static fn( string $name ) => function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
$b8_allow   = static function ( array $blocks ) use ( $b8_block ): array {
	$blocks[] = $b8_block;
	return $blocks;
};
// 元件庫範本（客戶站 library.json 的寫法：整頁範本裡一串 [名稱, 屬性]）：前 24 個是 t1～t24 版型，第 25 個才是 late 版型
// （items 有 url、x 有 late）。0.3.0-beta.8 起範本走訪不在第 20 個停，late 的定義拿得到。
$b8_library = [ 'pages' => [ [ 'name' => 'ysmcp03-b8-lib', 'blocks' => [] ] ] ];
for ( $i = 1; $i <= 24; $i++ ) {
	$b8_library['pages'][0]['blocks'][] = [ $b8_block, [ 'kind' => 't' . $i, 'title' => '範本 ' . $i ] ];
}
$b8_library['pages'][0]['blocks'][] = [ $b8_block, [ 'kind' => 'late', 'items' => [ [ 'ref' => 'post:1', 'url' => '/ysmcp03/' ] ], 'x' => [ 'late' => 1 ] ] ];
// 第 5 段：模擬 upsert 前綴跟模組前綴重疊的站（只在這個程序）。
$b8_prefix_filter = static fn( array $p ): array => array_merge( $p, [ 'ysmcp03b8r-', 'ysmcp03-b8-blk-' ] );

try {
	$b8_made = $b8_put( $b8_file, $b8_source )
		&& $b8_put( $b8_dir . '/blocks/sec/block.json', (string) wp_json_encode( $b8_block_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) )
		&& $b8_put( $b8_dir . '/assets/css/front.css', ".ysmcp03b8r-hero{margin:0}\n.ysmcp03-b8-blk-card{margin:0}\n" )
		&& $b8_put( $b8_dir . '/templates/library.json', (string) wp_json_encode( $b8_library, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	if ( ! $b8_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	require_once $b8_file;
	$b8_type = register_block_type( $b8_dir . '/blocks/sec' );
	YSModuleRegistry::verify_sources( false );
	$b8_reload();
	$b8_mod = YSModuleRegistrations::module( $b8_slug );
	$b8_check(
		'[0] 前提：暫時模組收下、在模組清單（active）；區塊 ysmcp03b8/sec 已註冊並歸給這個模組；類別前綴 ysmcp03b8r- 採用',
		true === ( $GLOBALS['ysmcp03_b8_result'] ?? null ) && 'active' === ( $b8_mod['status'] ?? '' ) && $b8_type instanceof \WP_Block_Type
			&& $b8_slug === YSModuleRegistry::module_of_block( $b8_block ) && isset( $b8_mod['class_prefixes']['ysmcp03b8r-'] ),
		$b8_json( [ $GLOBALS['ysmcp03_b8_result'] ?? null, $b8_mod['status'] ?? null, $b8_mod['rejected'] ?? null, YSModuleRegistry::module_of_block( $b8_block ) ] )
	);

	// ═══════════════ 1. 物件屬性的子鍵 ═══════════════
	$b8_try(
		'[1] block_docs 的 x.子鍵：kind=picks 的 x 用 count、layout 照收（沒有錯誤、沒有子鍵警告）',
		static function () use ( $b8_v, $b8_clean, $b8_json ) {
			$r = $b8_v( [ 'kind' => 'picks', 'x' => [ 'count' => 3, 'layout' => 'grid' ] ], [ 'x' ] );
			return $b8_clean( $r ) ? true : $b8_json( $r );
		}
	);
	$b8_try(
		'[1] kind=picks 的 x 自創子鍵 price 拒收：訊息寫「這個欄位區塊不認得，不會生效」、「子鍵」、列出認得的 count／layout 與依據 block_docs',
		static function () use ( $b8_v, $b8_has, $b8_phrase, $b8_json ) {
			$r  = $b8_v( [ 'kind' => 'picks', 'x' => [ 'count' => 3, 'price' => 100 ] ], [ 'x' ] );
			$ok = $b8_has( $r['errors'], 'price' ) && $b8_has( $r['errors'], $b8_phrase ) && $b8_has( $r['errors'], '子鍵' ) && $b8_has( $r['errors'], 'layout' ) && $b8_has( $r['errors'], 'block_docs' ) && $b8_has( $r['errors'], 'kind=picks' );
			return $ok ? true : $b8_json( $r );
		}
	);
	$b8_try(
		'[1] 照版型分開：kind=features 的 x 用 picks 的 count 拒收；用自己的 columns 照收',
		static function () use ( $b8_v, $b8_has, $b8_clean, $b8_json ) {
			$a = $b8_v( [ 'kind' => 'features', 'x' => [ 'count' => 3 ] ], [ 'x' ] );
			$b = $b8_v( [ 'kind' => 'features', 'x' => [ 'columns' => 3 ] ], [ 'x' ] );
			return $b8_has( $a['errors'], 'count' ) && $b8_clean( $b ) ? true : $b8_json( [ $a, $b ] );
		}
	);
	$b8_try(
		'[1] 註冊的 examples（kind=quote 的 x.tone）：照收；多一個 price 拒收；tone 給清單拒收（形狀照範例）',
		static function () use ( $b8_v, $b8_has, $b8_clean, $b8_json ) {
			$a = $b8_v( [ 'kind' => 'quote', 'x' => [ 'tone' => 'light' ] ], [ 'x' ] );
			$b = $b8_v( [ 'kind' => 'quote', 'x' => [ 'tone' => 'light', 'price' => 1 ] ], [ 'x' ] );
			$c = $b8_v( [ 'kind' => 'quote', 'x' => [ 'tone' => [ 'a' ] ] ], [ 'x' ] );
			return $b8_clean( $a ) && $b8_has( $b['errors'], 'price' ) && $b8_has( $c['errors'], 'x.tone' ) ? true : $b8_json( [ $a, $b, $c ] );
		}
	);
	$b8_try(
		'[1] block.json 的 properties（opts 的 size：number、label：string）：照收；size 給文字拒收（opts.size）；自創 bogus 拒收',
		static function () use ( $b8_v, $b8_has, $b8_clean, $b8_json ) {
			$a = $b8_v( [ 'opts' => [ 'size' => 3, 'label' => '大' ] ] );
			$b = $b8_v( [ 'opts' => [ 'size' => 'abc' ] ] );
			$c = $b8_v( [ 'opts' => [ 'size' => 3, 'bogus' => 1 ] ] );
			return $b8_clean( $a ) && $b8_has( $b['errors'], 'opts.size' ) && $b8_has( $c['errors'], 'bogus' ) && $b8_has( $c['errors'], 'block.json 的 properties' ) ? true : $b8_json( [ $a, $b, $c ] );
		}
	);
	$b8_try(
		'[1] block.json 的 default（look 的 theme、dense）：照收；自創 foo 拒收',
		static function () use ( $b8_v, $b8_has, $b8_clean, $b8_json ) {
			$a = $b8_v( [ 'look' => [ 'theme' => 'dark' ] ] );
			$b = $b8_v( [ 'look' => [ 'theme' => 'dark', 'foo' => 1 ] ] );
			return $b8_clean( $a ) && $b8_has( $b['errors'], 'foo' ) ? true : $b8_json( [ $a, $b ] );
		}
	);
	$b8_try(
		'[1] additionalProperties: true：沒宣告的子鍵不擋；有宣告的 a 給數字照樣拒收（型別）',
		static function () use ( $b8_v, $b8_has, $b8_clean, $b8_json ) {
			$a = $b8_v( [ 'free' => [ 'a' => 'x', 'other' => 1 ] ] );
			$b = $b8_v( [ 'free' => [ 'a' => 3 ] ] );
			return $b8_clean( $a ) && $b8_has( $b['errors'], 'free.a' ) ? true : $b8_json( [ $a, $b ] );
		}
	);
	$b8_try(
		'[1] 物件屬性給非空清單拒收（應該是物件）；空陣列照收（kses 會把 {} 存成 []）',
		static function () use ( $b8_v, $b8_has, $b8_clean, $b8_json ) {
			$a = $b8_v( [ 'kind' => 'picks', 'x' => [ 'a', 'b' ] ], [ 'x' ] );
			$b = $b8_v( [ 'kind' => 'picks', 'x' => [] ], [ 'x' ] );
			return $b8_has( $a['errors'], '應該是物件' ) && $b8_clean( $b ) ? true : $b8_json( [ $a, $b ] );
		}
	);
	$b8_try(
		'[1] 走 block-insert 的標記檢查（check_markup）：x 自創子鍵整筆拒收 ys_mcp_block_attrs_invalid，訊息帶那一句',
		static function () use ( $b8_call, $b8_bad_obj, $b8_phrase, $b8_err, $b8_msg, $b8_json ) {
			$res = $b8_call( YSBlockTools::class, 'check_markup', [ $b8_bad_obj, false, true ] );
			return $b8_err( $res, 'ys_mcp_block_attrs_invalid' ) && false !== strpos( $b8_msg( $res ), $b8_phrase ) && false !== strpos( $b8_msg( $res ), 'price' ) ? true : $b8_json( $res );
		}
	);
	$b8_try(
		'[1] 什麼定義都沒有、站上也沒用過（misc）：不管（沒有錯誤、沒有警告）',
		static function () use ( $b8_v, $b8_json ) {
			$r = $b8_v( [ 'misc' => [ 'z' => 1 ] ] );
			return [] === $r['errors'] && [] === $r['warnings'] ? true : $b8_json( $r );
		}
	);

	// 站上用法：一篇草稿用了 meta 的 a。
	$b8_usage = (int) wp_insert_post(
		[
			'post_type'    => 'post',
			'post_title'   => 'ysmcp03-b8-usage',
			'post_status'  => 'draft',
			'post_content' => $b8_mk( [ 'kind' => 'picks', 'meta' => [ 'a' => 1 ] ] ),
		]
	);
	YSModuleRegistry::reset();
	YSModuleBlockRules::reset();
	$b8_check( '[1] 前提：草稿 ysmcp03-b8-usage 建好', $b8_usage > 0 && 'ysmcp03-b8-usage' === get_the_title( $b8_usage ) );
	$b8_try(
		'[1] 只能從站上用法推（meta）：多出來的 b 是警告、不拒收，訊息寫那一句、「這個區塊沒有宣告子鍵，是照站上已有的內容判斷的」並列出認得的 a',
		static function () use ( $b8_v, $b8_has, $b8_phrase, $b8_json ) {
			$r  = $b8_v( [ 'meta' => [ 'a' => 2, 'b' => 3 ] ] );
			$ok = [] === $r['errors'] && $b8_has( $r['warnings'], $b8_phrase ) && $b8_has( $r['warnings'], '這個區塊沒有宣告子鍵，是照站上已有的內容判斷的' ) && $b8_has( $r['warnings'], '：b' ) && $b8_has( $r['warnings'], '認得的子鍵：a' );
			return $ok ? true : $b8_json( $r );
		}
	);
	$b8_try(
		'[1] meta 只用站上用過的 a：沒有警告',
		static function () use ( $b8_v, $b8_json ) {
			$r = $b8_v( [ 'meta' => [ 'a' => 5 ] ] );
			return [] === $r['errors'] && [] === $r['warnings'] ? true : $b8_json( $r );
		}
	);

	$b8_try(
		'[1] 模組範本 .json 第 25 個實例（late 版型：items 的 url、x 的 late）的定義也算：照收；late 自創 bogus 欄位、子鍵照樣拒收（範本走訪不在第 20 個停）',
		static function () use ( $b8_v, $b8_has, $b8_clean, $b8_json ) {
			$a = $b8_v( [ 'kind' => 'late', 'items' => [ [ 'ref' => 'post:2', 'url' => '/a/' ] ], 'x' => [ 'late' => 2 ] ] );
			$b = $b8_v( [ 'kind' => 'late', 'items' => [ [ 'ref' => 'post:2', 'bogus' => '1' ] ], 'x' => [ 'bogus' => 1 ] ] );
			return $b8_clean( $a ) && $b8_has( $b['errors'], '項目有區塊沒有宣告的欄位：bogus' ) && $b8_has( $b['errors'], '有區塊沒有宣告的子鍵：bogus' ) && $b8_has( $b['errors'], '模組範本檔' ) ? true : $b8_json( [ $a, $b ] );
		}
	);

	// ═══════════════ 2. post-create／post-update ═══════════════
	$b8_try(
		'[2] post-create：模組區塊自創屬性拒收 ys_mcp_block_attrs_invalid，訊息寫 content、位置 0、屬性名與怎麼改（module-block-get），沒有建文章',
		static function () use ( $b8_bad_top, $b8_err, $b8_msg, $b8_count, $b8_json ) {
			$r   = YSPostTools::create_post( [ 'title' => 'ysmcp03-b8-create-top', 'content' => $b8_bad_top ] );
			$msg = $b8_msg( $r );
			$ok  = $b8_err( $r, 'ys_mcp_block_attrs_invalid' ) && false !== strpos( $msg, 'content' ) && false !== strpos( $msg, '0 wp:ysmcp03b8/sec' ) && false !== strpos( $msg, 'ysmcp03b8Bogus' )
				&& false !== strpos( $msg, 'module-block-get' ) && 0 === $b8_count( 'ysmcp03-b8-create-top' );
			return $ok ? true : $b8_json( [ $r, $b8_count( 'ysmcp03-b8-create-top' ) ] );
		}
	);
	$b8_try(
		'[2] post-create：陣列屬性自創子欄位（items 的 price）與物件屬性自創子鍵（x 的 price）都拒收，訊息帶那一句，沒有建文章',
		static function () use ( $b8_bad_sub, $b8_bad_obj, $b8_err, $b8_msg, $b8_phrase, $b8_count, $b8_json ) {
			$a  = YSPostTools::create_post( [ 'title' => 'ysmcp03-b8-create-sub', 'content' => $b8_bad_sub ] );
			$b  = YSPostTools::create_post( [ 'title' => 'ysmcp03-b8-create-obj', 'content' => '<!-- wp:paragraph --><p>前言</p><!-- /wp:paragraph -->' . "\n\n" . $b8_bad_obj ] );
			$ok = $b8_err( $a, 'ys_mcp_block_attrs_invalid' ) && false !== strpos( $b8_msg( $a ), $b8_phrase ) && $b8_err( $b, 'ys_mcp_block_attrs_invalid' ) && false !== strpos( $b8_msg( $b ), '1 wp:ysmcp03b8/sec' )
				&& 0 === $b8_count( 'ysmcp03-b8-create-sub' ) + $b8_count( 'ysmcp03-b8-create-obj' );
			return $ok ? true : $b8_json( [ $a, $b ] );
		}
	);
	$b8_gs_on = YSGsEnvironment::available() && \WP_Block_Type_Registry::get_instance()->is_registered( 'greenshift-blocks/element' );
	if ( $b8_gs_on ) {
		$b8_try(
			'[2] post-create：GreenShift 規則照 block-insert（inlineCssStyles、style 拒收 ys_mcp_greenshift_rules），沒有建文章',
			static function () use ( $b8_gs_el, $b8_err, $b8_count, $b8_json ) {
				$a  = YSPostTools::create_post( [ 'title' => 'ysmcp03-b8-create-gs', 'content' => $b8_gs_el( [ 'inlineCssStyles' => '.gsbp-b8a0001{color:red}' ] ) ] );
				$b  = YSPostTools::create_post( [ 'title' => 'ysmcp03-b8-create-gs', 'content' => $b8_gs_el( [ 'style' => [ 'color' => [ 'text' => 'red' ] ] ] ) ] );
				$ok = $b8_err( $a, 'ys_mcp_greenshift_rules' ) && $b8_err( $b, 'ys_mcp_greenshift_rules' ) && 0 === $b8_count( 'ysmcp03-b8-create-gs' );
				return $ok ? true : $b8_json( [ $a, $b ] );
			}
		);
	} else {
		$b8_skipped( '[2] post-create 的 GreenShift 規則', 'GreenShift 沒載入' );
	}
	$b8_try(
		'[2] 核准前驗證（ys_validate）：post-create、post-update 帶不合規的 content 在開核准單前就擋；post-update 沒送 content 不核',
		static function () use ( $b8_ab, $b8_bad_obj, $b8_err, $b8_usage, $b8_json ) {
			$create = $b8_ab( 'ys-mcp/post-create' );
			$update = $b8_ab( 'ys-mcp/post-update' );
			if ( ! $create instanceof \WP_Ability || ! $update instanceof \WP_Ability ) {
				return '找不到 ability';
			}
			$a  = YSToolCaller::pre_validate( $create, [ 'title' => 'ysmcp03-b8-pre', 'content' => $b8_bad_obj ] );
			$b  = YSToolCaller::pre_validate( $update, [ 'post_id' => $b8_usage, 'content' => $b8_bad_obj ] );
			$c  = YSToolCaller::pre_validate( $update, [ 'post_id' => $b8_usage, 'title' => 'ysmcp03-b8-usage' ] );
			$ok = null !== YSAbilityPolicy::validator( $create ) && $b8_err( $a, 'ys_mcp_block_attrs_invalid' ) && $b8_err( $b, 'ys_mcp_block_attrs_invalid' ) && true === $c;
			return $ok ? true : $b8_json( [ $a, $b, $c ] );
		}
	);
	$b8_plain_id = 0;
	$b8_try(
		'[2] post-create：純 HTML（沒有區塊標記）照收，內容原樣存',
		static function () use ( &$b8_plain_id, $b8_json ) {
			$html = '<p>ysmcp03 純 HTML</p><div class="x">傳統內容</div>';
			$r    = YSPostTools::create_post( [ 'title' => 'ysmcp03-b8-plain', 'content' => $html ] );
			if ( is_wp_error( $r ) ) {
				return $b8_json( $r );
			}
			$b8_plain_id = (int) ( $r['post']['id'] ?? 0 );
			$post        = get_post( $b8_plain_id );
			return $post instanceof \WP_Post && $html === $post->post_content ? true : $b8_json( [ $r, $post ? $post->post_content : null ] );
		}
	);
	$b8_try(
		'[2] post-create：合規的模組區塊、核心段落、區塊外的文字（freeform）照收',
		static function () use ( $b8_good, $b8_json ) {
			$content = "前言文字\n\n<!-- wp:paragraph --><p>段落</p><!-- /wp:paragraph -->\n\n" . $b8_good;
			$r       = YSPostTools::create_post( [ 'title' => 'ysmcp03-b8-good', 'content' => $content ] );
			if ( is_wp_error( $r ) ) {
				return $b8_json( $r );
			}
			$post = get_post( (int) ( $r['post']['id'] ?? 0 ) );
			return $post instanceof \WP_Post && $content === $post->post_content ? true : $b8_json( $r );
		}
	);
	// 舊內容：直接用 wp_insert_post 寫一篇有自創子欄位的（之前寫壞的內容）。
	$b8_legacy_html = '<!-- wp:paragraph --><p>舊段落</p><!-- /wp:paragraph -->' . "\n\n" . $b8_bad_sub;
	$b8_legacy      = (int) wp_insert_post(
		[
			'post_type'    => 'post',
			'post_title'   => 'ysmcp03-b8-legacy',
			'post_status'  => 'draft',
			'post_content' => $b8_legacy_html,
		]
	);
	$b8_check( '[2] 前提：舊內容草稿 ysmcp03-b8-legacy 建好', $b8_legacy > 0 && $b8_legacy_html === get_post( $b8_legacy )->post_content );
	$b8_try(
		'[2] post-update 沒送 content（只改 title、excerpt）：不核，照改；內容沒動',
		static function () use ( $b8_legacy, $b8_legacy_html, $b8_json ) {
			$r = YSPostTools::update_post( [ 'post_id' => $b8_legacy, 'title' => 'ysmcp03-b8-legacy', 'excerpt' => '摘要' ] );
			return ! is_wp_error( $r ) && $b8_legacy_html === get_post( $b8_legacy )->post_content && '摘要' === get_post( $b8_legacy )->post_excerpt ? true : $b8_json( $r );
		}
	);
	// 0.3.0-beta.9 起（規則改成「只擋這次新增或修改的部分」）：沒動的舊區塊不合規只警告，這兩項改成新規則（原本斷言舊區塊照樣拒收）。
	$b8_try(
		'[2] post-update 送 content：原本就在文章裡、沒動的區塊（舊區塊的 price）只警告不擋（0.3.0-beta.9 起），警告寫位置 1 與清法；新段落寫入',
		static function () use ( $b8_legacy, $b8_legacy_html, $b8_json ) {
			$new = $b8_legacy_html . "\n\n<!-- wp:paragraph --><p>新段落</p><!-- /wp:paragraph -->";
			$r   = YSPostTools::update_post( [ 'post_id' => $b8_legacy, 'content' => $new ] );
			$w   = is_array( $r ) ? implode( ' ', (array) ( $r['warnings'] ?? [] ) ) : '';
			$ok  = ! is_wp_error( $r ) && false !== strpos( $w, '沒有變動的既有區塊不合規' ) && false !== strpos( $w, '1 wp:ysmcp03b8/sec' ) && false !== strpos( $w, 'attrs_mode=replace' )
				&& $new === get_post( $b8_legacy )->post_content;
			// 還原成舊內容，後面幾項照原本的前提跑。
			wp_update_post( wp_slash( [ 'ID' => $b8_legacy, 'post_content' => $b8_legacy_html ] ) );
			return $ok && $b8_legacy_html === get_post( $b8_legacy )->post_content ? true : $b8_json( $r );
		}
	);
	// 端點實測發現：回給 AI 的錯誤訊息經 YSErrorSanitizer::clean 截到 500 字，怎麼改的說明排在錯誤清單後面會被截掉。
	$b8_try(
		'[2] AI 看到的訊息（YSErrorSanitizer::clean 截到 500 字後）：一次三個新錯誤時，「只擋這次新增或改動的區塊」、path 的說明、第一個錯誤（位置 2）都還在；舊區塊（位置 1）不在錯誤裡',
		static function () use ( $b8_legacy, $b8_legacy_html, $b8_bad_obj, $b8_bad_top, $b8_mk, $b8_msg, $b8_json ) {
			$extra = $b8_mk( [ 'kind' => 'picks', 'items' => [ [ 'ref' => 'post:2', 'price' => '200' ] ] ] );
			$r     = YSPostTools::update_post( [ 'post_id' => $b8_legacy, 'content' => $b8_legacy_html . "\n\n" . $b8_bad_obj . "\n\n" . $b8_bad_top . "\n\n" . $extra ] );
			$raw   = $b8_msg( $r );
			$ai    = \YangSheep\MCP\Security\YSErrorSanitizer::clean( $raw );
			$ok    = is_wp_error( $r ) && mb_strlen( $raw ) > 500 && false !== strpos( $ai, '只擋這次新增或改動的區塊' )
				&& false !== strpos( $ai, 'blocks-get 的 path' ) && false !== strpos( $ai, '2 wp:ysmcp03b8/sec' ) && false !== strpos( $ai, 'price' ) && false === strpos( $raw, '1 wp:ysmcp03b8/sec' );
			return $ok ? true : $b8_json( [ 'raw_len' => mb_strlen( $raw ), 'ai' => $ai ] );
		}
	);
	$b8_try(
		'[2] post-update 送修好的 content：照改',
		static function () use ( $b8_legacy, $b8_good, $b8_json ) {
			$content = '<!-- wp:paragraph --><p>舊段落</p><!-- /wp:paragraph -->' . "\n\n" . $b8_good;
			$r       = YSPostTools::update_post( [ 'post_id' => $b8_legacy, 'content' => $content ] );
			return ! is_wp_error( $r ) && $content === get_post( $b8_legacy )->post_content ? true : $b8_json( $r );
		}
	);
	$b8_try(
		'[2] 區塊開關不平衡（沒有結尾註解）拒收 ys_mcp_markup_invalid（不讓沒關的區塊繞過檢查）',
		static function () use ( $b8_legacy, $b8_err, $b8_json ) {
			$r = YSPostTools::update_post( [ 'post_id' => $b8_legacy, 'content' => '<!-- wp:paragraph --><p>沒有關</p>' ] );
			return $b8_err( $r, 'ys_mcp_markup_invalid' ) ? true : $b8_json( $r );
		}
	);

	// ═══════════════ 3. 其他寫 post_content 的工具 ═══════════════
	if ( $b8_gs_on ) {
		add_filter( 'ys_mcp_greenshift_allowed_blocks', $b8_allow );
		$b8_gs_page = 0;
		$b8_try(
			'[3] greenshift-page-create：GreenShift 驗證器之後一樣核模組區塊的屬性（自創屬性、自創子鍵拒收 ys_mcp_block_attrs_invalid），沒有建頁面',
			static function () use ( $b8_gs_el, $b8_bad_top, $b8_bad_obj, $b8_err, $b8_count, $b8_json ) {
				$a  = YSGsWriteTools::page_create( [ 'title' => 'ysmcp03-b8-gs-bad', 'markup' => $b8_gs_el( [] ) . "\n\n" . $b8_bad_top ] );
				$b  = YSGsWriteTools::page_create( [ 'title' => 'ysmcp03-b8-gs-bad', 'markup' => $b8_bad_obj ] );
				$ok = $b8_err( $a, 'ys_mcp_block_attrs_invalid' ) && $b8_err( $b, 'ys_mcp_block_attrs_invalid' ) && 0 === $b8_count( 'ysmcp03-b8-gs-bad' );
				return $ok ? true : $b8_json( [ $a, $b ] );
			}
		);
		$b8_try(
			'[3] greenshift-page-create：合規的 GreenShift 區塊＋模組區塊照建',
			static function () use ( &$b8_gs_page, $b8_gs_el, $b8_good, $b8_json ) {
				$r          = YSGsWriteTools::page_create( [ 'title' => 'ysmcp03-b8-gs-page', 'markup' => $b8_gs_el( [] ) . "\n\n" . $b8_good ] );
				$b8_gs_page = is_array( $r ) ? (int) ( $r['post_id'] ?? 0 ) : 0;
				return $b8_gs_page > 0 ? true : $b8_json( $r );
			}
		);
		$b8_try(
			'[3] greenshift-page-write（核准前驗證 validate_page_write）與 greenshift-block-update：模組區塊自創子鍵拒收 ys_mcp_block_attrs_invalid，頁面沒動',
			static function () use ( &$b8_gs_page, $b8_gs_el, $b8_bad_obj, $b8_err, $b8_json ) {
				if ( $b8_gs_page <= 0 ) {
					return '上一項沒有建好頁面';
				}
				$before = (string) get_post( $b8_gs_page )->post_content;
				$hash   = md5( $before );
				$a      = YSGsWriteTools::validate_page_write( [ 'post_id' => $b8_gs_page, 'expected_hash' => $hash, 'markup' => $b8_gs_el( [] ) . "\n\n" . $b8_bad_obj ] );
				$b      = YSGsWriteTools::block_update( [ 'post_id' => $b8_gs_page, 'expected_hash' => $hash, 'block_path' => '1', 'markup' => $b8_bad_obj ] );
				$ok     = $b8_err( $a, 'ys_mcp_block_attrs_invalid' ) && $b8_err( $b, 'ys_mcp_block_attrs_invalid' ) && get_post( $b8_gs_page )->post_content === $before;
				return $ok ? true : $b8_json( [ $a, $b ] );
			}
		);
		remove_filter( 'ys_mcp_greenshift_allowed_blocks', $b8_allow );
	} else {
		$b8_skipped( '[3] GreenShift 寫入工具的三項', 'GreenShift 沒載入' );
	}
	$b8_att = (int) wp_insert_attachment(
		[
			'post_title'     => 'ysmcp03-b8-att',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'post_content'   => '',
		],
		false,
		0,
		true
	);
	$b8_check( '[3] 前提：附件 ysmcp03-b8-att 建好（沒有檔案）', $b8_att > 0 && 'attachment' === get_post_type( $b8_att ) );
	$b8_try(
		'[3] media-update 的 description（附件的 post_content）：自創子鍵拒收；合規的照改',
		static function () use ( $b8_att, $b8_bad_obj, $b8_good, $b8_err, $b8_json ) {
			$a  = YSMediaWriteTools::update( [ 'media_id' => $b8_att, 'description' => $b8_bad_obj ] );
			$b  = YSMediaWriteTools::update( [ 'media_id' => $b8_att, 'description' => $b8_good ] );
			$ok = $b8_err( $a, 'ys_mcp_block_attrs_invalid' ) && ! is_wp_error( $b ) && $b8_good === get_post( $b8_att )->post_content;
			return $ok ? true : $b8_json( [ $a, $b ] );
		}
	);
	$b8_try(
		'[3] media-upload 的 description 不合規：上傳前就拒收，沒有建附件',
		static function () use ( $b8_bad_obj, $b8_err, $b8_count, $b8_json ) {
			$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
			$r   = YSMediaWriteTools::upload( [ 'data' => $png, 'filename' => 'ysmcp03-b8-upload.png', 'title' => 'ysmcp03-b8-upload', 'description' => $b8_bad_obj ] );
			return $b8_err( $r, 'ys_mcp_block_attrs_invalid' ) && 0 === $b8_count( 'ysmcp03-b8-upload' ) ? true : $b8_json( [ $r, $b8_count( 'ysmcp03-b8-upload' ) ] );
		}
	);
	$b8_try(
		'[3] rest-request 的核准前驗證：POST /wp/v2/posts 的 content 不合規拒收；POST /wp/v2/posts/{id}（改既有文章）的 content.raw 不合規拒收；合規的、GET 照過',
		static function () use ( $b8_legacy, $b8_bad_obj, $b8_bad_top, $b8_good, $b8_err, $b8_json ) {
			$a  = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts', 'params' => [ 'title' => 'ysmcp03-b8-rest', 'content' => $b8_bad_obj ] ] );
			$b  = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts/' . $b8_legacy, 'params' => [ 'content' => [ 'raw' => $b8_bad_top ] ] ] );
			$c  = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts', 'params' => [ 'title' => 'ysmcp03-b8-rest', 'content' => $b8_good ] ] );
			$d  = YSRestTools::validate( [ 'method' => 'GET', 'path' => '/wp/v2/posts', 'params' => [ 'search' => 'ysmcp03' ] ] );
			$ok = $b8_err( $a, 'ys_mcp_block_attrs_invalid' ) && $b8_err( $b, 'ys_mcp_block_attrs_invalid' ) && true === $c && true === $d;
			return $ok ? true : $b8_json( [ $a, $b, $c, $d ] );
		}
	);
	$b8_skipped( '[3] product-update 的 description、short_description', class_exists( 'WooCommerce' ) ? '這個測試不建 WooCommerce 商品' : 'WooCommerce 沒裝' );

	// ═══════════════ 4. class-upsert 同步 greenshift_global_classes ═══════════════
	if ( $b8_gs_on ) {
		$b8_entry = static fn( string $value, string $css ): array => [
			'value'      => $value,
			'type'       => 'global',
			'label'      => $value,
			'css'        => $css,
			'attributes' => [ 'styleAttributes' => [] ],
			'tag'        => 'div',
			'selectors'  => [],
		];
		$b8_set   = YSGsEnvironment::settings( $b8_gs_raw );
		$b8_set['global_classes'] = [ $b8_entry( 'ys-ysmcp03b8-a', '.ys-ysmcp03b8-a{margin:0}' ) ];
		$b8_copy_list             = [ $b8_entry( 'ys-ysmcp03b8-a', '.ys-ysmcp03b8-a{margin:0}' ), $b8_entry( 'ys-ysmcp03b8-copyonly', '.ys-ysmcp03b8-copyonly{margin:0}' ) ];
		$b8_check(
			'[4] 前提：暫時寫入 gspb_global_settings（ys-ysmcp03b8-a）與 greenshift_global_classes（a 的舊版＋只在這份裡的 copyonly）',
			$b8_opt_write( YSGsEnvironment::OPTION, serialize( $b8_set ) ) && $b8_opt_write( $b8_copy, serialize( $b8_copy_list ) ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		);
		$b8_upsert = static function ( string $value, string $css, bool $is_new ) {
			$settings = YSGsEnvironment::settings();
			$map      = YSGsEnvironment::global_map();
			return YSGsWriteTools::class_upsert(
				[
					'value'                => $value,
					'css'                  => $css,
					'expected_class_hash'  => $is_new ? 'new' : YSGsEnvironment::entry_hash( (array) ( $map[ $value ] ?? [] ) ),
					'expected_option_hash' => YSGsEnvironment::classes_hash( $settings ),
				]
			);
		};
		$b8_copy_now = static function () use ( $b8_raw_of, $b8_copy ) {
			$raw = $b8_raw_of( $b8_copy );
			return null === $raw ? null : maybe_unserialize( $raw );
		};
		$b8_try(
			'[4] 修改 a：greenshift_global_classes 依 value 換成新版（跟主設定的條目一樣），copyonly 不動、筆數 2；回應 global_classes_copy=synced',
			static function () use ( $b8_upsert, $b8_copy_now, $b8_json ) {
				$r    = $b8_upsert( 'ys-ysmcp03b8-a', '.ys-ysmcp03b8-a{margin:1px}', false );
				$copy = $b8_copy_now();
				$main = YSGsEnvironment::global_map();
				$by   = [];
				foreach ( (array) $copy as $c ) {
					$by[ (string) ( $c['value'] ?? '' ) ] = $c;
				}
				$ok = is_array( $r ) && 'synced' === ( $r['global_classes_copy'] ?? null ) && is_array( $copy ) && 2 === count( $copy )
					&& isset( $by['ys-ysmcp03b8-a'], $main['ys-ysmcp03b8-a'] ) && YSGsEnvironment::entry_hash( $by['ys-ysmcp03b8-a'] ) === YSGsEnvironment::entry_hash( $main['ys-ysmcp03b8-a'] )
					&& '.ys-ysmcp03b8-copyonly{margin:0}' === ( $by['ys-ysmcp03b8-copyonly']['css'] ?? '' );
				return $ok ? true : $b8_json( [ $r, $copy ] );
			}
		);
		$b8_try(
			'[4] 新增 b：補在 greenshift_global_classes 最後面（筆數 3）；核准單預覽有一列講 greenshift_global_classes',
			static function () use ( $b8_upsert, $b8_copy_now, $b8_json ) {
				$settings = YSGsEnvironment::settings();
				$preview  = YSGsWriteTools::preview_class_upsert( [ 'value' => 'ys-ysmcp03b8-b', 'css' => '.ys-ysmcp03b8-b{margin:0}', 'expected_class_hash' => 'new', 'expected_option_hash' => YSGsEnvironment::classes_hash( $settings ) ] );
				$r        = $b8_upsert( 'ys-ysmcp03b8-b', '.ys-ysmcp03b8-b{margin:0}', true );
				$copy     = array_values( (array) $b8_copy_now() );
				$rows     = is_array( $preview ) ? (array) ( $preview['rows'] ?? [] ) : [];
				$has_row  = [] !== array_filter( $rows, static fn( $row ) => false !== strpos( (string) ( $row['label'] ?? '' ) . (string) ( $row['value'] ?? '' ), 'greenshift_global_classes' ) );
				$ok       = is_array( $r ) && 'synced' === ( $r['global_classes_copy'] ?? null ) && 3 === count( $copy ) && 'ys-ysmcp03b8-b' === ( $copy[2]['value'] ?? '' ) && $has_row;
				return $ok ? true : $b8_json( [ $r, count( $copy ), $rows ] );
			}
		);
		$b8_try(
			'[4] greenshift_global_classes 不存在：照樣寫主設定，不建這份（回應 absent）',
			static function () use ( $b8_opt_write, $b8_copy, $b8_upsert, $b8_raw_of, $b8_json ) {
				$b8_opt_write( $b8_copy, null );
				$r = $b8_upsert( 'ys-ysmcp03b8-c', '.ys-ysmcp03b8-c{margin:0}', true );
				return is_array( $r ) && 'absent' === ( $r['global_classes_copy'] ?? null ) && null === $b8_raw_of( $b8_copy ) && isset( YSGsEnvironment::global_map()['ys-ysmcp03b8-c'] ) ? true : $b8_json( $r );
			}
		);
		$b8_try(
			'[4] greenshift_global_classes 讀不懂（不是陣列）：不寫這份、回應 unreadable 並警告；主設定照寫',
			static function () use ( $b8_opt_write, $b8_copy, $b8_upsert, $b8_raw_of, $b8_json ) {
				$b8_opt_write( $b8_copy, 's:3:"bad";' );
				$r     = $b8_upsert( 'ys-ysmcp03b8-d', '.ys-ysmcp03b8-d{margin:0}', true );
				$warns = is_array( $r ) ? implode( '｜', (array) ( $r['warnings'] ?? [] ) ) : '';
				$ok    = is_array( $r ) && 'unreadable' === ( $r['global_classes_copy'] ?? null ) && false !== strpos( $warns, 'greenshift_global_classes' ) && 's:3:"bad";' === $b8_raw_of( $b8_copy ) && isset( YSGsEnvironment::global_map()['ys-ysmcp03b8-d'] );
				return $ok ? true : $b8_json( $r );
			}
		);
		$b8_check( '[4] 還原 gspb_global_settings 與 greenshift_global_classes（原本沒有就刪掉）', $b8_opt_write( YSGsEnvironment::OPTION, $b8_gs_raw ) && $b8_opt_write( $b8_copy, $b8_copy_raw ) );

		// ═══════════════ 5. source=global 撞名 ═══════════════
		// 模擬 upsert 前綴跟模組前綴重疊的站（例 ys-acme-）：暫時把模組的兩個開頭加進 upsert 前綴（只在這個程序）。
		add_filter( 'ys_mcp_greenshift_class_prefixes', $b8_prefix_filter );
		$b8_set                   = YSGsEnvironment::settings( $b8_gs_raw );
		$b8_set['global_classes'] = [
			$b8_entry( 'ys-ysmcp03b8-ok', '.ys-ysmcp03b8-ok{margin:0}' ),
			$b8_entry( 'ysmcp03-b8-blk-card', '.ysmcp03-b8-blk-card{color:red}' ),
			$b8_entry( 'ysmcp03b8r-hero', '.ysmcp03b8r-hero{padding:0}' ),
			$b8_entry( 'ys-ysmcp03b8-mix', '.ys-ysmcp03b8-mix{margin:0}.ysmcp03-b8-blk-card{color:blue}' ),
		];
		$b8_check( '[5] 前提：暫時寫入 gspb_global_settings 的 4 個 upsert 管的類別', $b8_opt_write( YSGsEnvironment::OPTION, serialize( $b8_set ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$b8_try(
			'[5] classes-list source=global：撞模組類別（名稱或 CSS）標 module_class、撞保留前綴標 reserved_prefix，conflicts_with_module＋warning；沒撞的 false',
			static function () use ( $b8_slug, $b8_json ) {
				$res = YSGsReadTools::classes_list( [ 'source' => 'global', 'prefix' => '', 'per_page' => 100 ] );
				$by  = [];
				foreach ( (array) ( $res['items'] ?? [] ) as $item ) {
					$by[ (string) ( $item['value'] ?? '' ) ] = $item;
				}
				$reason = static fn( array $row ): array => array_values( array_unique( array_map( static fn( $c ) => (string) ( $c['reason'] ?? '' ), (array) ( $row['conflicts'] ?? [] ) ) ) );
				$card   = (array) ( $by['ysmcp03-b8-blk-card'] ?? [] );
				$hero   = (array) ( $by['ysmcp03b8r-hero'] ?? [] );
				$mix    = (array) ( $by['ys-ysmcp03b8-mix'] ?? [] );
				$ok_row = (array) ( $by['ys-ysmcp03b8-ok'] ?? [] );
				$ok     = 4 === count( $by ) && true === ( $card['conflicts_with_module'] ?? null ) && [ 'module_class' ] === $reason( $card ) && $b8_slug === ( $card['conflicts'][0]['module'] ?? '' ) && '' !== (string) ( $card['warning'] ?? '' )
					&& true === ( $hero['conflicts_with_module'] ?? null ) && [ 'reserved_prefix' ] === $reason( $hero ) && 'ysmcp03b8r-' === ( $hero['conflicts'][0]['prefix'] ?? '' ) && false !== strpos( (string) ( $hero['warning'] ?? '' ), 'ysmcp03b8r-' )
					&& true === ( $mix['conflicts_with_module'] ?? null ) && 'ysmcp03-b8-blk-card' === ( $mix['conflicts'][0]['class'] ?? '' )
					&& false === ( $ok_row['conflicts_with_module'] ?? null ) && ! isset( $ok_row['warning'] );
				return $ok ? true : $b8_json( $by );
			}
		);
		$b8_try(
			'[5] site-info：global_class_count 4、global_conflict_count 3、global_conflicts 3 筆、global_conflict_note 有說明',
			static function () use ( $b8_json ) {
				$info = YSGsReadTools::site_info();
				$ok   = 4 === (int) ( $info['global_class_count'] ?? -1 ) && 3 === (int) ( $info['global_conflict_count'] ?? -1 ) && 3 === count( (array) ( $info['global_conflicts'] ?? [] ) )
					&& false !== strpos( (string) ( $info['global_conflict_note'] ?? '' ), 'conflicts_with_module' );
				return $ok ? true : $b8_json( array_intersect_key( $info, array_flip( [ 'global_class_count', 'global_conflict_count', 'global_conflicts', 'global_conflict_note' ] ) ) );
			}
		);
		remove_filter( 'ys_mcp_greenshift_class_prefixes', $b8_prefix_filter );
		$b8_check( '[5] 還原 gspb_global_settings（原本沒有就刪掉）', $b8_opt_write( YSGsEnvironment::OPTION, $b8_gs_raw ) );
		$b8_try(
			'[5] 沒有撞名時：site-info 的 global_conflict_count 0、global_conflict_note 空字串',
			static function () use ( $b8_json ) {
				$info = YSGsReadTools::site_info();
				return 0 === (int) ( $info['global_conflict_count'] ?? -1 ) && '' === ( $info['global_conflict_note'] ?? null ) ? true : $b8_json( array_intersect_key( $info, array_flip( [ 'global_conflict_count', 'global_conflict_note' ] ) ) );
			}
		);
	} else {
		$b8_skipped( '[4] class-upsert 同步 greenshift_global_classes', 'GreenShift 沒載入' );
		$b8_skipped( '[5] source=global 撞名', 'GreenShift 沒載入' );
	}

	// ═══════════════ 6. SKILLS「適用」欄 ═══════════════
	$b8_try(
		'[6] SKILLS「適用」：每個值一個不換行的 <code class="ys-mcp-tag">；7 個區塊名只顯示前 3 個，其餘「+4」（title 列完整清單、<details> 可展開）；不再用「、」串成一段；同一個命名空間只寫一次（ysmcp03-product-blocks/），標籤寫 / 後面的名稱、title 是完整名稱',
		static function () {
			$blocks = [];
			foreach ( [ 'product-hero', 'product-gallery', 'product-specs', 'product-faq', 'product-compare', 'product-related', 'product-cta' ] as $n ) {
				$blocks[] = 'ysmcp03-product-blocks/' . $n;
			}
			$data = [
				'folders'  => [],
				'skills'   => [
					[
						'name'        => 'ysmcp03-b8-applies',
						'description' => '測試',
						'layer'       => 'module',
						'source'      => 'plugins/ysmcp03-b8/ys-mcp-skills/ysmcp03-b8-applies.md',
						'applies_to'  => [
							'blocks' => $blocks,
							'packs'  => [ 'module' ],
						],
						'shadowed'    => false,
					],
				],
				'examples' => [],
				'errors'   => [],
			];
			ob_start();
			YSAdminMenu::include_template( 'admin/skills.php', $data );
			$html = (string) ob_get_clean();
			$cell = (string) strstr( (string) strstr( $html, 'ysmcp03-b8-applies</code>' ), '</tr>', true );
			$lost = [];
			// 收起時看得到的＝不在 <details>…</details> 裡的標籤（工具包那列排在 <details> 後面，不能只切 <details 之後的字串）。
			$outside = (string) preg_replace( '#<details\b.*?</details>#su', '', $cell );
			if ( 4 !== substr_count( $outside, '<code class="ys-mcp-tag"' ) ) {
				$lost[] = '收起時要看得到 4 個標籤（區塊 3 個＋工具包 1 個）：' . substr_count( $outside, '<code class="ys-mcp-tag"' );
			}
			// 1440 寬實測：完整名稱（約 35 字）不換行時，適用欄最窄就是最長的名稱，說明欄被擠到約 190px。命名空間只寫一次，標籤只寫 / 後面。
			if ( 1 !== substr_count( $outside, '<span class="ys-mcp-applies__ns">ysmcp03-product-blocks/</span>' ) || false === strpos( $outside, '<code class="ys-mcp-tag" title="ysmcp03-product-blocks/product-hero">product-hero</code>' )
				|| false !== strpos( $cell, '>ysmcp03-product-blocks/product-' ) || false === strpos( $outside, '<code class="ys-mcp-tag" title="module">module</code>' ) ) {
				$lost[] = '命名空間 ysmcp03-product-blocks/ 要在收起時只出現一次、標籤寫 product-hero（title 是完整名稱）、工具包 module 照原樣';
			}
			if ( 7 + 1 !== substr_count( $cell, '<code class="ys-mcp-tag"' ) ) {
				$lost[] = '展開後總共要有 8 個標籤';
			}
			if ( ! preg_match( '#<details[^>]*>\s*<summary[^>]*title="([^"]*)"[^>]*>\+4</summary>#u', $cell, $m ) || false === strpos( $m[1], 'ysmcp03-product-blocks/product-cta' ) || false === strpos( $m[1], 'ysmcp03-product-blocks/product-hero' ) ) {
				$lost[] = '要有 <details><summary title="完整清單">+4</summary>';
			}
			if ( false !== strpos( $cell, 'product-hero、' ) ) {
				$lost[] = '還有用「、」串起來的區塊名';
			}
			$css = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'assets/css/ys-mcp-admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! preg_match( '/\.ys-mcp-tag\s*\{[^}]*white-space:\s*nowrap/', $css ) || ! preg_match( '/\.ys-mcp-applies__row\s*(?:,[^{]*)?\{[^}]*flex-wrap:\s*wrap/', $css ) ) {
				$lost[] = 'ys-mcp-admin.css 要有 .ys-mcp-tag { white-space: nowrap } 與 .ys-mcp-applies__row { flex-wrap: wrap }';
			}
			return [] === $lost ? true : implode( '；', $lost ) . ' 片段：' . mb_substr( $cell, 0, 900 );
		}
	);
	$b8_try(
		'[6] SKILLS「適用」：沒寫 applies_to 照舊顯示「整站通用」；值 3 個以內不出現「+N」',
		static function () {
			$row  = static fn( string $name, array $applies ): array => [
				'name'        => $name,
				'description' => '測試',
				'layer'       => 'site',
				'source'      => 'wp-content/ys-mcp-skills/' . $name . '.md',
				'applies_to'  => $applies,
				'shadowed'    => false,
			];
			$data = [
				'folders'  => [],
				'skills'   => [ $row( 'ysmcp03-b8-general', [] ), $row( 'ysmcp03-b8-three', [ 'blocks' => [ 'core/paragraph', 'core/image', 'core/list' ] ] ), $row( 'ysmcp03-b8-one', [ 'blocks' => [ 'ys-acme/*' ] ] ) ],
				'examples' => [],
				'errors'   => [],
			];
			ob_start();
			YSAdminMenu::include_template( 'admin/skills.php', $data );
			$html  = (string) ob_get_clean();
			$gen   = (string) strstr( (string) strstr( $html, 'ysmcp03-b8-general</code>' ), '</tr>', true );
			$three = (string) strstr( (string) strstr( $html, 'ysmcp03-b8-three</code>' ), '</tr>', true );
			$one   = (string) strstr( (string) strstr( $html, 'ysmcp03-b8-one</code>' ), '</tr>', true );
			$ok    = false !== strpos( $gen, '整站通用' ) && 3 === substr_count( $three, '<code class="ys-mcp-tag"' ) && false === strpos( $three, '<details' )
				&& 1 === substr_count( $three, '<span class="ys-mcp-applies__ns">core/</span>' ) && false !== strpos( $three, '>paragraph</code>' )
				&& false !== strpos( $one, '<code class="ys-mcp-tag" title="ys-acme/*">ys-acme/*</code>' ) && false === strpos( $one, 'ys-mcp-applies__ns' );
			return $ok ? true : mb_substr( $gen . ' ／ ' . $three . ' ／ ' . $one, 0, 1200 );
		}
	);

	// ═══════════════ 7. 文件與版本 ═══════════════
	$b8_try(
		'[7] 版本不早於 0.3.0-beta.8（YS_MCP_VERSION、README 寫目前版本、CHANGELOG 有 1.0.0 段；不寫死等於，下一版不用改這項）',
		static function () use ( $b8_read ) {
			$ok = defined( 'YS_MCP_VERSION' ) && version_compare( YS_MCP_VERSION, '0.3.0-beta.8', '>=' ) && false !== strpos( $b8_read( 'README.md' ), '版本：' . YS_MCP_VERSION )
				&& false !== strpos( $b8_read( 'CHANGELOG.md' ), '## 1.0.0（2026-12-02）' );
			return $ok ? true : ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '-' );
		}
	);
	$b8_try(
		'[7] 文件：guides/core.md 寫 post-create／post-update 的區塊檢查；guides/greenshift.md 寫 greenshift_global_classes 與 source=global 撞名；module-contract 寫物件屬性子鍵',
		static function () use ( $b8_read, $b8_phrase ) {
			$lost = [];
			$want = [
				// 0.3.0-beta.9 起 post-update 改成逐塊比（舊句「原本就在文章裡的區塊也算」改寫）。
				'guides/core.md'          => [ 'post-create', '跟資料庫裡的內容逐塊比' ],
				'guides/greenshift.md'    => [ 'greenshift_global_classes', 'global_conflict_count' ],
				'docs/module-contract.md' => [ '物件屬性的子鍵', 'x.count', $b8_phrase, '這個區塊沒有宣告子鍵，是照站上已有的內容判斷的' ],
			];
			foreach ( $want as $rel => $needles ) {
				$text = $b8_read( $rel );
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
	$b8_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	remove_filter( 'ys_mcp_greenshift_class_prefixes', $b8_prefix_filter );
	remove_filter( 'ys_mcp_greenshift_allowed_blocks', $b8_allow );
	if ( YSGsEnvironment::raw_option() !== $b8_gs_raw ) {
		$b8_opt_write( YSGsEnvironment::OPTION, $b8_gs_raw );
	}
	if ( $b8_raw_of( $b8_copy ) !== $b8_copy_raw ) {
		$b8_opt_write( $b8_copy, $b8_copy_raw );
	}
	// 標題 ysmcp03-b8-* 的文章、頁面、附件（含修訂版本與上傳檔）：讀回標題再刪。
	$b8_ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s AND post_type <> 'revision'", $wpdb->esc_like( 'ysmcp03-b8-' ) . '%' ) ); // phpcs:ignore WordPress.DB
	foreach ( $b8_ids as $b8_id ) {
		$b8_id = (int) $b8_id;
		if ( 0 !== strpos( (string) get_the_title( $b8_id ), 'ysmcp03-b8-' ) ) {
			continue;
		}
		if ( 'attachment' === get_post_type( $b8_id ) ) {
			wp_delete_attachment( $b8_id, true );
			continue;
		}
		foreach ( wp_get_post_revisions( $b8_id ) as $b8_rev ) {
			wp_delete_post_revision( $b8_rev );
		}
		wp_delete_post( $b8_id, true );
	}
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b8_block ) ) {
		unregister_block_type( $b8_block );
	}
	$b8_rm = static function ( string $dir, string $base ) use ( &$b8_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$b8_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	if ( 0 === strpos( basename( $b8_dir ), 'ysmcp03-b8-' ) && dirname( $b8_dir ) === WP_PLUGIN_DIR ) {
		$b8_rm( $b8_dir, basename( $b8_dir ) );
	}
	unset( $GLOBALS['ysmcp03_b8_cfg'], $GLOBALS['ysmcp03_b8_result'] );
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSContentModels::reset();
	// 快取表裡提到這個暫時模組的列（模組掃描、類別前綴、樣式 .css 檢查、識別字，會自己重建）：讀回鍵名再刪。
	$b8_cache = YSCacheStore::table();
	$b8_likes = [];
	foreach ( [ 'ysmcp03-b8-blk', 'ysmcp03_b8_blk', 'ysmcp03b8' ] as $b8_word ) {
		$b8_likes[] = '%' . $wpdb->esc_like( $b8_word ) . '%';
	}
	$b8_where    = implode( ' OR ', array_fill( 0, count( $b8_likes ), 'cache_key LIKE %s OR cache_value LIKE %s' ) );
	$b8_args_sql = [];
	foreach ( $b8_likes as $b8_like ) {
		$b8_args_sql[] = $b8_like;
		$b8_args_sql[] = $b8_like;
	}
	$b8_cache_sql = $wpdb->prepare( "SELECT cache_key FROM {$b8_cache} WHERE {$b8_where}", $b8_args_sql ); // phpcs:ignore WordPress.DB
	foreach ( (array) $wpdb->get_col( $b8_cache_sql ) as $b8_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b8_cache, [ 'cache_key' => (string) $b8_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b8_left_cache = count( (array) $wpdb->get_col( $b8_cache_sql ) ); // phpcs:ignore WordPress.DB
	$b8_opt_after  = (array) $wpdb->get_col( $b8_opt_sql ); // phpcs:ignore WordPress.DB
	$b8_left_posts = (int) $wpdb->get_var( $b8_left_sql ); // phpcs:ignore WordPress.DB
	$b8_check(
		'清理：暫時資料夾、ysmcp03-b8-* 文章／頁面／附件（含修訂版本）、快取表裡提到這輪模組名的列都刪乾淨；GreenShift 兩份設定跟測前一樣；wp_options 名稱跟測前一樣',
		! file_exists( $b8_dir ) && 0 === $b8_left_posts && 0 === $b8_left_cache && YSGsEnvironment::raw_option() === $b8_gs_raw && $b8_raw_of( $b8_copy ) === $b8_copy_raw && $b8_opt_names === $b8_opt_after,
		'dir=' . ( file_exists( $b8_dir ) ? 'left' : 'gone' ) . " posts={$b8_left_posts} cache={$b8_left_cache} gs=" . ( YSGsEnvironment::raw_option() === $b8_gs_raw ? 'same' : 'diff' ) . ' copy=' . ( $b8_raw_of( $b8_copy ) === $b8_copy_raw ? 'same' : 'diff' ) . ' options=' . $b8_json( [ array_values( array_diff( $b8_opt_after, $b8_opt_names ) ), array_values( array_diff( $b8_opt_names, $b8_opt_after ) ) ] )
	);
}

echo "\n合計：{$b8_pass} 通過，{$b8_fail} 失敗，{$b8_skip} 略過\n";
if ( $b8_fail > 0 ) {
	exit( 1 );
}
