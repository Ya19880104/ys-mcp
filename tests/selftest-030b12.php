<?php
/**
 * YS MCP 0.3.0-beta.12 自我測試：客戶站回報的殘留子鍵規則不一致，與 beta.11 列為「還沒擋」的網址檢查缺口。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b12.php --user=<有 unfiltered_html 的管理員>
 * 涵蓋（編號＝測項分組）：
 * 1 block-update 送來的值裡跟原本一樣的部分（物件的子鍵、陣列項目的子欄位、整個值）不合規只警告，列出殘留的鍵與清法；
 *   新加的子鍵、值有改的照擋；陣列項目整項比對（跟位置無關）→ uid 對應 → 位置對應；點路徑刪子鍵（x.core、items.0.price）；
 *   post-update 逐塊比對照舊。
 * 2 check_value() 的純文字路徑（text_paths）與各呼叫點的 url_depth：內容模型、rest-request（含 params.meta）、
 *   網站標題與標語（beta.11 起「JavaScript: 入門書」被擋）、Elementor 設定、Rank Math、第三方 ability、YS CART（紀錄、add-on、
 *   訂單、商品、規格）；「JavaScript: 入門書」這類正常文字不誤擋。
 * 3 data-title、alt、title 這類純文字屬性維持不看網址（對照：同樣的值放 href 拒收）。
 * V 版本與文件。
 * 自建的東西一律帶 ysmcp03-b12 前綴：暫時模組 ysmcp03-b12-blk（WP_PLUGIN_DIR 底下的資料夾，沒有外掛標頭，只 include 進這個程序）、
 * 區塊 ysmcp03b12/sec、標題 ysmcp03-b12-* 的文章、只在這個程序註冊的內容模型 ysmcp03-b12-json（meta _ysmcp03_b12_blocks）。
 * 網站標語寫過後改回原值。結束時讀回比對：文章、暫時資料夾、內容備份列、快取列都刪掉，wp_options 名稱跟測前一樣。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（0.3.0-beta.11）新參數、新方法不存在時，該項以例外或不符記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Content\YSContentBackups;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Content\YSContentTools;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\Core\YSSettingsTools;
use YangSheep\MCP\Tools\Elementor\YSElementorRules;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\Modules\YSModuleBlockRules;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSCart\YSCartAddonTools;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;
use YangSheep\MCP\Tools\YSCart\YSCartOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;

$b12_fail  = 0;
$b12_pass  = 0;
$b12_skip  = 0;
$b12_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b12_fail, &$b12_pass ): void {
	if ( $ok ) {
		++$b12_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b12_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b12_skipped = static function ( string $label, string $why ) use ( &$b12_skip ): void {
	++$b12_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b12_try = static function ( string $label, callable $fn ) use ( $b12_check ): void {
	try {
		$r = $fn();
		$b12_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b12_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b12_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$b12_put  = static function ( string $path, string $body ): bool {
	return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};
$b12_call = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};
$b12_read    = static fn( string $rel ): string => (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$b12_err     = static fn( $r, string $code ): bool => is_wp_error( $r ) && $code === $r->get_error_code();
$b12_msg     = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_message() : '';
$b12_blocked = static fn( $r ): bool => is_wp_error( $r ) && 'ys_mcp_unsafe_html' === $r->get_error_code();
$b12_warn    = static fn( $r ): string => is_array( $r ) ? implode( "\n", array_map( 'strval', (array) ( $r['warnings'] ?? [] ) ) ) : '';
$b12_has     = static fn( string $hay, string ...$needles ): bool => [] === array_filter( $needles, static fn( $n ) => false === strpos( $hay, $n ) );
$b12_book    = 'JavaScript: 入門書';
$b12_js      = 'javascript:alert(1)';
// 一組 [標籤, 輸入, 期望（block／pass／ok）] 逐個跑，回 true 或不符的清單（pass＝不是 ys_mcp_unsafe_html，其他錯誤也算 pass 並寫出來；
// ok＝完全沒有錯誤）。
$b12_matrix = static function ( array $cases, callable $run ): string|bool {
	$bad = [];
	foreach ( $cases as $case ) {
		[ $label, $input, $want ] = $case;
		$r   = $run( $input );
		$got = is_wp_error( $r ) && 'ys_mcp_unsafe_html' === $r->get_error_code() ? 'block' : 'pass';
		if ( 'ok' === $want && ! is_wp_error( $r ) ) {
			$got = 'ok';
		}
		if ( $got !== $want ) {
			$bad[] = $label . '＝' . $got . ( is_wp_error( $r ) ? '（' . $r->get_error_code() . '：' . mb_substr( $r->get_error_message(), 0, 200 ) . '）' : '' );
		}
	}
	return [] === $bad ? true : implode( '；', $bad );
};
$b12_insert = static function ( string $title, string $content, string $type = 'post', string $status = 'draft' ): int {
	global $wpdb;
	$id = (int) wp_insert_post(
		wp_slash(
			[
				'post_type'    => $type,
				'post_title'   => $title,
				'post_status'  => $status,
				'post_content' => $content,
			]
		)
	);
	if ( $id > 0 && (string) get_post( $id )->post_content !== $content ) {
		$wpdb->update( $wpdb->posts, [ 'post_content' => $content ], [ 'ID' => $id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );
	}
	return $id;
};
$b12_content = static function ( int $id ): string {
	clean_post_cache( $id );
	$post = get_post( $id );
	return $post instanceof \WP_Post ? (string) $post->post_content : '';
};
$b12_hash  = static fn( int $id ): string => md5( $b12_content( $id ) );
$b12_attrs = static function ( int $id, string $path = '0' ) use ( $b12_content ): array {
	$tree = YSGsBlockText::tokenize( $b12_content( $id ) );
	$node = is_array( $tree ) ? YSGsBlockText::find( $tree, '', $path ) : null;
	return null === $node ? [] : (array) $node['attrs'];
};

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$b12_admin = get_current_user_id();
$b12_slug  = 'ysmcp03-b12-blk';
$b12_dir   = WP_PLUGIN_DIR . '/' . $b12_slug;
$b12_file  = $b12_dir . '/' . $b12_slug . '.php';
$b12_block = 'ysmcp03b12/sec';
if ( file_exists( $b12_dir ) || is_link( $b12_dir ) ) {
	echo "FAIL  暫時資料夾已存在（上次沒清乾淨？）：{$b12_dir}，停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b12_block ) ) {
	echo "FAIL  區塊 {$b12_block} 已經註冊（不是這個測試建的），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$b12_left_sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b12-' ) . '%' ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $b12_left_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有標題 ysmcp03-b12-* 的文章（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b12_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b12_opt_names = (array) $wpdb->get_col( $b12_opt_sql ); // phpcs:ignore WordPress.DB
$b12_tagline   = (string) get_option( 'blogdescription' );

// ─── 暫時模組（沒有外掛標頭；只 include 進這個程序）：照某客戶站 ys-acme/sec 的寫法，kind 決定 x 的子鍵與 items 的欄位 ───
$b12_source     = "<?php\n/**\n * ysmcp03 自我測試的暫時模組（tests/selftest-030b12.php 建立、結束時刪除；沒有外掛標頭）。\n */\n"
	. "defined( 'ABSPATH' ) || exit;\n\n"
	. "add_action(\n\t'ys_mcp_register',\n\tstatic function ( \$registrar ) {\n"
	. "\t\t\$cfg = \$GLOBALS['ysmcp03_b12_cfg'] ?? null;\n"
	. "\t\tif ( is_array( \$cfg ) ) {\n\t\t\t\$GLOBALS['ysmcp03_b12_result'] = \$registrar->module( 'ysmcp03-b12-blk', \$cfg );\n\t\t}\n\t}\n);\n";
$b12_block_json = [
	'$schema'    => 'https://schemas.wp.org/trunk/block.json',
	'apiVersion' => 3,
	'name'       => $b12_block,
	'title'      => 'ysmcp03 b12 區段',
	'category'   => 'widgets',
	'attributes' => [
		'kind'  => [
			'type'    => 'string',
			'default' => '',
		],
		'title' => [ 'type' => 'string' ],
		'x'     => [ 'type' => 'object' ],
		'items' => [ 'type' => 'array' ],
	],
];
$b12_args       = [
	'contract'       => 1,
	'name'           => 'ysmcp03 b12 模組',
	'class_prefixes' => [ 'ysmcp03b12r-' ],
	'block_docs'     => [
		$b12_block => "內容區段，kind 決定版型。共同欄位：title。x.開頭的鍵存在屬性 x 物件裡。\n"
			. "- posts：文章卡片（卡片）：x.linkText、x.linkUrl、x.category、x.layout、x.count\n"
			. "- core-posts：核心文章（卡片）：x.core、x.series、x.count、x.linkText\n"
			. '- picks：指定卡片（卡片）：items[uid/ref/title/text/url]',
	],
];
$b12_reload     = static function () use ( $b12_args ): void {
	$GLOBALS['ysmcp03_b12_cfg']    = $b12_args;
	$GLOBALS['ysmcp03_b12_result'] = null;
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	YSModuleBlockRules::reset();
	YSModuleRegistrations::collect();
};
$b12_mk    = static fn( array $attrs ): string => '<!-- wp:' . $b12_block . ' ' . serialize_block_attributes( $attrs ) . ' /-->';
$b12_model = 'ysmcp03-b12-json';
$b12_meta  = '_ysmcp03_b12_blocks';
// 內容模型（只在這個程序註冊）：title 是 text、caption 宣告成 url（鍵名是純文字鍵）、notes 是文字清單、link 是 text（鍵名不是純文字鍵）。
$b12_models = static function ( $models ) use ( $b12_model, $b12_meta ) {
	$models                = is_array( $models ) ? $models : [];
	$models[ $b12_model ] = [
		'label'      => 'ysmcp03 b12 JSON 測試模型',
		'post_types' => [ 'post' ],
		'meta_key'   => $b12_meta,
		'format'     => 'json',
		'keys'       => [ 'id' => 'id', 'type' => 'type', 'data' => 'data' ],
		'schema'     => [
			'note' => [
				'label'  => 'Note',
				'fields' => [
					'title'   => 'text',
					'caption' => 'url',
					'notes'   => [ 'type' => 'list', 'items' => 'text' ],
					'link'    => 'text',
				],
			],
		],
	];
	return $models;
};
$b12_posts = [];

try {
	// ═══════════════ 0. 前提 ═══════════════
	$b12_check( '[0] 前提：執行的管理員有 unfiltered_html', current_user_can( 'unfiltered_html' ) );
	$b12_made = $b12_put( $b12_file, $b12_source ) && $b12_put( $b12_dir . '/blocks/sec/block.json', (string) wp_json_encode( $b12_block_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	if ( ! $b12_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	require_once $b12_file;
	$b12_type = register_block_type( $b12_dir . '/blocks/sec' );
	YSModuleRegistry::verify_sources( false );
	$b12_reload();
	$b12_mod = YSModuleRegistrations::module( $b12_slug );
	$b12_check(
		'[0] 前提：暫時模組收下（active）、區塊 ysmcp03b12/sec 已註冊並歸給這個模組',
		true === ( $GLOBALS['ysmcp03_b12_result'] ?? null ) && 'active' === ( $b12_mod['status'] ?? '' ) && $b12_type instanceof \WP_Block_Type && $b12_slug === YSModuleRegistry::module_of_block( $b12_block ),
		$b12_json( [ $GLOBALS['ysmcp03_b12_result'] ?? null, $b12_mod['status'] ?? null, $b12_mod['rejected'] ?? null ] )
	);

	// ═══════════════ 1. 跟原本一樣的子鍵、子欄位只警告 ═══════════════
	// 客戶站回報的那筆：kind=posts，x 裡的 core 是 core-posts 才有的子鍵（posts 沒宣告＝殘留）。
	$b12_zy    = [
		'kind'  => 'posts',
		'title' => '最新文章',
		'x'     => [
			'category' => 'knowledge',
			'core'     => 'nuan',
		],
	];
	$b12_zy_x  = $b12_zy['x'];
	$b12_post  = static function ( string $name, array $attrs ) use ( $b12_insert, $b12_mk, &$b12_posts ): int {
		$id          = $b12_insert( 'ysmcp03-b12-' . $name, $b12_mk( $attrs ) );
		$b12_posts[] = $id;
		return $id;
	};
	$b12_upd   = static fn( int $id, array $attributes, string $mode = 'merge' ) => YSBlockTools::update(
		[
			'post_id'       => $id,
			'expected_hash' => $b12_hash( $id ),
			'path'          => '0',
			'attrs_mode'    => $mode,
			'attributes'    => $attributes,
		]
	);
	$b12_try(
		'[1] 前提：x 有 posts 沒宣告的子鍵 core 時，沒有舊值的 validate_attrs 照擋（訊息寫 core）',
		static function () use ( $b12_block, $b12_zy, $b12_json ) {
			$r = YSBlockTools::validate_attrs( $b12_block, $b12_zy, [ 'x' ] );
			return false !== strpos( implode( ' ', $r['errors'] ), 'core' ) ? true : $b12_json( $r );
		}
	);
	$b12_try(
		'[1] 客戶站回報重現：block-update merge 送整個 x（跟原本完全一樣，含殘留子鍵 core）：照收、只警告；警告列出殘留的 x.core 與清法（點路徑 {"x.core": null}、attrs_mode=replace）；x 照舊',
		static function () use ( $b12_post, $b12_upd, $b12_zy, $b12_zy_x, $b12_attrs, $b12_warn, $b12_has, $b12_json ) {
			$id = $b12_post( 'zy-same', $b12_zy );
			$r  = $b12_upd( $id, [ 'x' => $b12_zy_x ] );
			$w  = $b12_warn( $r );
			$a  = $b12_attrs( $id );
			return is_array( $r ) && $b12_has( $w, 'core', 'x.core', '{"x.core": null}', 'attrs_mode=replace' ) && false === strpos( $w, '。。' ) && $b12_zy_x === ( $a['x'] ?? null ) ? true : $b12_json( [ $r, $a ] );
		}
	);
	$b12_try(
		'[1] 送整個 x、改了宣告過的 category（core 沒變）：照收、照改，core 只警告',
		static function () use ( $b12_post, $b12_upd, $b12_zy, $b12_attrs, $b12_warn, $b12_has, $b12_json ) {
			$id = $b12_post( 'zy-cat', $b12_zy );
			$r  = $b12_upd( $id, [ 'x' => [ 'category' => 'tips', 'core' => 'nuan' ] ] );
			$a  = $b12_attrs( $id );
			return is_array( $r ) && $b12_has( $b12_warn( $r ), 'x.core' ) && 'tips' === ( $a['x']['category'] ?? '' ) && 'nuan' === ( $a['x']['core'] ?? '' ) ? true : $b12_json( [ $r, $a ] );
		}
	);
	$b12_try(
		'[1] 新加沒宣告的子鍵 foo（core 沒變）：拒收，錯誤只列 foo、不把沿用的 core 算進去；改了殘留子鍵 core 的值：拒收；內容沒動',
		static function () use ( $b12_post, $b12_upd, $b12_zy, $b12_content, $b12_err, $b12_msg, $b12_json ) {
			$id  = $b12_post( 'zy-new', $b12_zy );
			$old = $b12_content( $id );
			$a   = $b12_upd( $id, [ 'x' => [ 'category' => 'knowledge', 'core' => 'nuan', 'foo' => 1 ] ] );
			$b   = $b12_upd( $id, [ 'x' => [ 'category' => 'knowledge', 'core' => 'kan' ] ] );
			$ok  = $b12_err( $a, 'ys_mcp_block_attrs_invalid' ) && false !== strpos( $b12_msg( $a ), 'foo' ) && false === strpos( $b12_msg( $a ), 'core' )
				&& $b12_err( $b, 'ys_mcp_block_attrs_invalid' ) && false !== strpos( $b12_msg( $b ), 'core' ) && $old === $b12_content( $id );
			return $ok ? true : $b12_json( [ $a, $b ] );
		}
	);
	$b12_try(
		'[1] attrs_mode=replace 送完整屬性（x 跟原本一樣、含 core）：照收、只警告',
		static function () use ( $b12_post, $b12_upd, $b12_zy, $b12_warn, $b12_has, $b12_json ) {
			$id = $b12_post( 'zy-replace', $b12_zy );
			$r  = $b12_upd( $id, $b12_zy, 'replace' );
			return is_array( $r ) && $b12_has( $b12_warn( $r ), 'x.core' ) ? true : $b12_json( $r );
		}
	);
	$b12_try(
		'[1] 點路徑 {"x.core": null}：刪掉殘留子鍵（category 留著），沒有殘留警告；刪掉之後再送含 core 的 x 就是新加的，拒收',
		static function () use ( $b12_post, $b12_upd, $b12_zy, $b12_zy_x, $b12_attrs, $b12_warn, $b12_err, $b12_json ) {
			$id = $b12_post( 'zy-dot', $b12_zy );
			$a  = $b12_upd( $id, [ 'x.core' => null ] );
			$x  = $b12_attrs( $id );
			$b  = $b12_upd( $id, [ 'x' => $b12_zy_x ] );
			$ok = is_array( $a ) && [ 'category' => 'knowledge' ] === ( $x['x'] ?? null ) && false === strpos( $b12_warn( $a ), 'x.core' ) && $b12_err( $b, 'ys_mcp_block_attrs_invalid' );
			return $ok ? true : $b12_json( [ $a, $x, $b ] );
		}
	);
	// 陣列項目：picks 的 items 欄位是 uid、ref、title、text、url；price 是殘留欄位。
	$b12_pk  = [
		'kind'  => 'picks',
		'items' => [
			[ 'ref' => 'post:1', 'title' => 'A', 'price' => '100' ],
			[ 'ref' => 'post:2', 'title' => 'B' ],
		],
	];
	$b12_pi  = $b12_pk['items'];
	$b12_try(
		'[1] 陣列項目：送一樣的 items（第 0 項有殘留欄位 price）：照收、只警告，列出 items.0.price',
		static function () use ( $b12_post, $b12_upd, $b12_pk, $b12_pi, $b12_warn, $b12_has, $b12_json ) {
			$id = $b12_post( 'pk-same', $b12_pk );
			$r  = $b12_upd( $id, [ 'items' => $b12_pi ] );
			return is_array( $r ) && $b12_has( $b12_warn( $r ), 'price', 'items.0.price' ) ? true : $b12_json( $r );
		}
	);
	$b12_try(
		'[1] 陣列項目：整項一樣只是換順序（整項比對跟位置無關）：照收，殘留的路徑跟著新位置（items.1.price）',
		static function () use ( $b12_post, $b12_upd, $b12_pk, $b12_pi, $b12_warn, $b12_has, $b12_json ) {
			$id = $b12_post( 'pk-swap', $b12_pk );
			$r  = $b12_upd( $id, [ 'items' => [ $b12_pi[1], $b12_pi[0] ] ] );
			return is_array( $r ) && $b12_has( $b12_warn( $r ), 'items.1.price' ) ? true : $b12_json( $r );
		}
	);
	$b12_try(
		'[1] 陣列項目沒有 uid：照位置對應；第 0 項改了 title、price 沒變：照收、price 只警告',
		static function () use ( $b12_post, $b12_upd, $b12_pk, $b12_pi, $b12_attrs, $b12_warn, $b12_has, $b12_json ) {
			$id    = $b12_post( 'pk-pos', $b12_pk );
			$items = $b12_pi;
			$items[0]['title'] = 'A2';
			$r = $b12_upd( $id, [ 'items' => $items ] );
			$a = $b12_attrs( $id );
			return is_array( $r ) && $b12_has( $b12_warn( $r ), 'items.0.price' ) && 'A2' === ( $a['items'][0]['title'] ?? '' ) ? true : $b12_json( [ $r, $a ] );
		}
	);
	$b12_try(
		'[1] 陣列項目：改了殘留欄位 price 的值、或新加一項帶 price：拒收；內容沒動',
		static function () use ( $b12_post, $b12_upd, $b12_pk, $b12_pi, $b12_content, $b12_err, $b12_msg, $b12_json ) {
			$id    = $b12_post( 'pk-bad', $b12_pk );
			$old   = $b12_content( $id );
			$items = $b12_pi;
			$items[0]['price'] = '200';
			$a = $b12_upd( $id, [ 'items' => $items ] );
			$b = $b12_upd( $id, [ 'items' => array_merge( $b12_pi, [ [ 'ref' => 'post:3', 'title' => 'C', 'price' => '1' ] ] ) ] );
			$ok = $b12_err( $a, 'ys_mcp_block_attrs_invalid' ) && false !== strpos( $b12_msg( $a ), 'price' ) && $b12_err( $b, 'ys_mcp_block_attrs_invalid' ) && $old === $b12_content( $id );
			return $ok ? true : $b12_json( [ $a, $b ] );
		}
	);
	$b12_try(
		'[1] 陣列項目有 uid：照 uid 對應（不是照位置）；兩項換順序、u1 改了 title、price 沒變：照收、只警告 items.1.price',
		static function () use ( $b12_post, $b12_upd, $b12_warn, $b12_has, $b12_json ) {
			$id = $b12_post(
				'pk-uid',
				[
					'kind'  => 'picks',
					'items' => [
						[ 'uid' => 'u1', 'ref' => 'post:1', 'title' => 'A', 'price' => '1' ],
						[ 'uid' => 'u2', 'ref' => 'post:2', 'title' => 'B' ],
					],
				]
			);
			$r  = $b12_upd(
				$id,
				[
					'items' => [
						[ 'uid' => 'u2', 'ref' => 'post:2', 'title' => 'B2' ],
						[ 'uid' => 'u1', 'ref' => 'post:1', 'title' => 'A2', 'price' => '1' ],
					],
				]
			);
			return is_array( $r ) && $b12_has( $b12_warn( $r ), 'items.1.price' ) ? true : $b12_json( $r );
		}
	);
	$b12_try(
		'[1] 點路徑 {"items.0.price": null}：刪掉第 0 項的 price（其他欄位留著），沒有殘留警告',
		static function () use ( $b12_post, $b12_upd, $b12_pk, $b12_attrs, $b12_warn, $b12_json ) {
			$id = $b12_post( 'pk-dot', $b12_pk );
			$r  = $b12_upd( $id, [ 'items.0.price' => null ] );
			$a  = $b12_attrs( $id );
			$ok = is_array( $r ) && [ 'ref' => 'post:1', 'title' => 'A' ] === ( $a['items'][0] ?? null ) && [ 'ref' => 'post:2', 'title' => 'B' ] === ( $a['items'][1] ?? null ) && false === strpos( $b12_warn( $r ), 'items.0.price' );
			return $ok ? true : $b12_json( [ $r, $a ] );
		}
	);
	$b12_try(
		'[1] post-update 逐塊比對照舊：區塊沒變只加一段照收；同一塊的 x 新加子鍵拒收',
		static function () use ( $b12_post, $b12_mk, $b12_zy, $b12_err, $b12_json ) {
			$id = $b12_post( 'zy-post', $b12_zy );
			$p  = '<!-- wp:paragraph --><p>加一段</p><!-- /wp:paragraph -->';
			$a  = YSPostTools::validate_update( [ 'post_id' => $id, 'content' => $b12_mk( $b12_zy ) . "\n\n" . $p ] );
			$z  = $b12_zy;
			$z['x']['foo'] = 1;
			$b  = YSPostTools::validate_update( [ 'post_id' => $id, 'content' => $b12_mk( $z ) ] );
			return true === $a && is_wp_error( $b ) ? true : $b12_json( [ $a, $b ] );
		}
	);

	// ═══════════════ 2. 純文字路徑與各呼叫點的 url_depth ═══════════════
	$b12_try(
		'[2] check_value 的純文字路徑：符合的字串不看網址（url_depth 以內也一樣），沒給路徑的照擋；HTML、逃出引號、字串裡的 JSON 照查',
		static fn() => $b12_matrix(
			[
				[ '路徑 [a,*]', [ [ 'a' => [ 'x' => $b12_js ] ], [ [ 'a', '*' ] ] ], 'pass' ],
				[ '沒給路徑', [ [ 'a' => [ 'x' => $b12_js ] ], [] ], 'block' ],
				[ '路徑只到 a（長度不同）', [ [ 'a' => [ 'x' => $b12_js ] ], [ [ 'a' ] ] ], 'block' ],
				[ '別的鍵', [ [ 'a' => [ 'x' => 'ok', 'y' => $b12_js ] ], [ [ 'a', 'x' ] ] ], 'block' ],
				[ 'HTML', [ [ 'title' => '<img src=x onerror=alert(1)>' ], [ [ 'title' ] ] ], 'block' ],
				[ 'a href', [ [ 'title' => '<a href="' . $b12_js . '">x</a>' ], [ [ 'title' ] ] ], 'block' ],
				[ '逃出引號', [ [ 'title' => 'x" onmouseover="alert(1)' ], [ [ 'title' ] ] ], 'block' ],
				[ '字串裡的 JSON', [ [ 'title' => '{"url":"' . $b12_js . '"}' ], [ [ 'title' ] ] ], 'block' ],
			],
			static fn( array $io ) => YSHtmlGuard::check_value( $io[0], null, 'f', false, 2, $io[1] )
		)
	);
	$b12_try(
		'[2] YSHtmlGuard::text_key：title、button_text、image_alt 是純文字鍵；url、link、values、書名不是',
		static function () use ( $b12_json ) {
			$got = [];
			foreach ( [ 'title', 'button_text', 'image_alt', 'url', 'link', 'values', '書名' ] as $k ) {
				$got[ $k ] = YSHtmlGuard::text_key( $k );
			}
			return [ true, true, true, false, false, false, false ] === array_values( $got ) ? true : $b12_json( $got );
		}
	);

	// 內容模型。
	add_filter( YSContentModels::FILTER, $b12_models );
	YSContentModels::reset();
	$b12_items = static fn( array $data ): string => (string) wp_json_encode( [ [ 'id' => 'n1', 'type' => 'note', 'data' => $data ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$b12_cm    = $b12_insert( 'ysmcp03-b12-model', '' );
	$b12_posts[] = $b12_cm;
	update_post_meta( $b12_cm, $b12_meta, wp_slash( $b12_items( [ 'title' => '目前' ] ) ) );
	$b12_cm_in = static function ( array $data ) use ( $b12_cm, $b12_model ) {
		$g = YSContentTools::get( [ 'post_id' => $b12_cm, 'model' => $b12_model ] );
		if ( ! is_array( $g ) ) {
			return $g;
		}
		return YSContentTools::plan_update(
			[
				'post_id'       => $b12_cm,
				'model'         => $b12_model,
				'expected_hash' => (string) $g['content_hash'],
				'ops'           => [ [ 'op' => 'update', 'uid' => 'n1', 'data' => $data ] ],
			]
		);
	};
	$b12_try(
		'[2] 內容模型 content-update：宣告成 text 的 title、文字清單 notes 放「JavaScript: 入門書」照收；鍵名不是純文字鍵的 link 放 javascript: 拒收',
		static fn() => $b12_matrix(
			[
				[ 'title 書名', [ 'title' => $b12_book ], 'pass' ],
				[ 'notes 書名', [ 'notes' => [ $b12_book, '第二筆' ] ], 'pass' ],
				[ 'link javascript:', [ 'link' => $b12_js ], 'block' ],
				[ 'title HTML', [ 'title' => '<img src=x onerror=alert(1)>' ], 'block' ],
			],
			$b12_cm_in
		)
	);
	$b12_bk = YSContentBackups::create( $b12_cm, $b12_model, $b12_meta, true, $b12_items( [ 'title' => '備份', 'caption' => $b12_js ] ), 'ys-mcp/content-update' );
	$b12_try(
		'[2] 內容模型 content-restore：備份裡宣告成 url 的 caption（鍵名是純文字鍵）是 javascript:、目前沒有 → 拒收（第 3 層不管鍵名看網址）',
		static function () use ( $b12_cm, $b12_bk, $b12_model, $b12_blocked, $b12_json ) {
			if ( ! is_int( $b12_bk ) || $b12_bk <= 0 ) {
				return '建不了備份：' . $b12_json( $b12_bk );
			}
			$g = YSContentTools::get( [ 'post_id' => $b12_cm, 'model' => $b12_model ] );
			if ( ! is_array( $g ) ) {
				return $b12_json( $g );
			}
			$r = YSContentTools::validate_restore( [ 'post_id' => $b12_cm, 'model' => $b12_model, 'backup_id' => $b12_bk, 'expected_hash' => (string) $g['content_hash'] ] );
			return $b12_blocked( $r ) ? true : $b12_json( $r );
		}
	);
	remove_filter( YSContentModels::FILTER, $b12_models );
	YSContentModels::reset();

	// rest-request。
	$b12_rest_post = $b12_insert( 'ysmcp03-b12-rest', '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' );
	$b12_posts[]   = $b12_rest_post;
	$b12_try(
		'[2] rest-request：params.meta 的值不管鍵名看網址（ysmcp03_b12_button_text 的 javascript: 拒收）；分類 name、description 的 javascript: 拒收（core/term-data 綁定；書名也拒收，取捨）；媒體 alt_text、留言作者與內容、選單項目 attr_title 的「JavaScript: 入門書」照收（驗證通過）；同控制器的其他參數（author_url、author_user_agent）照看網址，純文字欄位裡的 HTML（‹a href›）照查',
		static fn() => $b12_matrix(
			[
				[ 'posts meta', [ '/wp/v2/posts/' . $b12_rest_post, [ 'meta' => [ 'ysmcp03_b12_button_text' => $b12_js ] ] ], 'block' ],
				[ 'categories name', [ '/wp/v2/categories', [ 'name' => $b12_js ] ], 'block' ],
				[ 'categories description', [ '/wp/v2/categories', [ 'name' => 'ysmcp03-b12-x', 'description' => $b12_js ] ], 'block' ],
				[ 'categories name 書名（取捨）', [ '/wp/v2/categories', [ 'name' => $b12_book ] ], 'block' ],
				[ 'media alt_text 書名', [ '/wp/v2/media', [ 'alt_text' => $b12_book ] ], 'ok' ],
				[ 'comments author_name、content 書名', [ '/wp/v2/comments', [ 'post' => $b12_rest_post, 'author_name' => $b12_book, 'content' => $b12_book ] ], 'ok' ],
				[ 'comments author_url', [ '/wp/v2/comments', [ 'post' => $b12_rest_post, 'author_url' => $b12_js ] ], 'block' ],
				[ 'comments author_user_agent', [ '/wp/v2/comments', [ 'post' => $b12_rest_post, 'author_user_agent' => $b12_js ] ], 'block' ],
				[ 'comments content 裡的 ‹a href›', [ '/wp/v2/comments', [ 'post' => $b12_rest_post, 'content' => '<a href="' . $b12_js . '">x</a>' ] ], 'block' ],
				[ 'menu-items attr_title 書名', [ '/wp/v2/menu-items', [ 'title' => 'ysmcp03-b12', 'attr_title' => $b12_book ] ], 'ok' ],
				[ 'posts title（跟舊值比的欄位）', [ '/wp/v2/posts/' . $b12_rest_post, [ 'title' => $b12_book ] ], 'ok' ],
			],
			static fn( array $io ) => YSRestTools::validate( [ 'method' => 'POST', 'path' => $io[0], 'params' => $io[1] ] )
		)
	);

	// 網站標題、標語（beta.11 起「JavaScript: 入門書」被擋）。寫完改回原值。
	$b12_try(
		'[2] site-identity-update：標語「JavaScript: 入門書」照收（beta.11 的回歸）；‹img onerror› 照擋；標語改回原值',
		static function () use ( $b12_book, $b12_tagline, $b12_blocked, $b12_json ) {
			$a   = YSSettingsTools::update_identity( [ 'tagline' => $b12_book ] );
			$now = (string) get_option( 'blogdescription' );
			$b   = YSSettingsTools::update_identity( [ 'tagline' => 'ysmcp03 <img src=x onerror=alert(1)>' ] );
			update_option( 'blogdescription', $b12_tagline );
			return is_array( $a ) && $b12_book === $now && $b12_blocked( $b ) && (string) get_option( 'blogdescription' ) === $b12_tagline ? true : $b12_json( [ $a, $now, $b ] );
		}
	);

	// Elementor（這個站沒有 Elementor：元件類型拿不到，設定第 1 層一律看；有類型時純文字控制項不看）。
	$b12_try(
		'[2] Elementor 設定第 1 層不管鍵名看網址：title 放實體編碼的 javascript:、vbscript: 有 unsafe_html 錯誤（以前 title 是純文字鍵不看）',
		static function () use ( $b12_json ) {
			$got = [];
			foreach ( [ '&#106;avascript:alert(1)', 'vbscript:msgbox(1)' ] as $n => $v ) {
				$errors = YSElementorRules::validate_nodes( [ [ 'id' => 'ysb12e' . $n, 'elType' => 'container', 'settings' => [ 'title' => $v ], 'elements' => [] ] ], null );
				$got[]  = in_array( 'unsafe_html', array_column( $errors, 'code' ), true );
			}
			return [ true, true ] === $got ? true : $b12_json( $got );
		}
	);
	$b12_try(
		'[2] Elementor 純文字控制項（YSElementorRules::text_settings）：text／textarea／wysiwyg 而且鍵名是純文字鍵才算（title、button_text）；url、media 控制項、鍵名不是純文字鍵的不算',
		static function () use ( $b12_json ) {
			$type = new class() {
				/** @return array<string, array<string, string>> */
				public function get_controls(): array {
					return [
						'title'       => [ 'type' => 'textarea' ],
						'button_text' => [ 'type' => 'text' ],
						'editor'      => [ 'type' => 'wysiwyg' ],
						'link'        => [ 'type' => 'url' ],
						'caption_url' => [ 'type' => 'text' ],
						'image_title' => [ 'type' => 'media' ],
					];
				}
			};
			$got = YSElementorRules::text_settings( $type );
			return [ [ 'title' ], [ 'button_text' ] ] === $got && [] === YSElementorRules::text_settings( null ) ? true : $b12_json( $got );
		}
	);
	$b12_try(
		'[2] Rank Math schema：check_value 帶 url_depth 1（這個站沒有 Rank Math，看原始碼）',
		static function () use ( $b12_read ) {
			return false !== strpos( $b12_read( 'src/Tools/RankMath/YSRankMathTools.php' ), "check_value( \$data, null, 'data', false, 1 )" ) ? true : '原始碼沒有 url_depth 1';
		}
	);
	$b12_try(
		'[2] 第三方 ability 的輸入：最外層 label 的 javascript: 拒收（以前是純文字鍵不看）；「JavaScript: 入門書」也拒收（不知道第三方怎麼用，取捨）；第 2 層的 label 照純文字鍵排除',
		static fn() => $b12_matrix(
			[
				[ 'label javascript:', [ 'label' => $b12_js ], 'block' ],
				[ 'title 書名', [ 'title' => $b12_book ], 'block' ],
				[ '第 2 層 label', [ 'item' => [ 'label' => $b12_book ] ], 'pass' ],
				[ '一般', [ 'name' => '一般名稱', 'city' => '台北市' ], 'pass' ],
			],
			static fn( array $in ) => YSToolCaller::foreign_html_check( 'ysmcp03-b12/fake-write', YSAbilityPolicy::RISK_WRITE, $in )
		)
	);

	// YS CART。
	if ( ! \YangSheep\MCP\Tools\YSCart\YSCartEnv::available() ) {
		$b12_skipped( '[2] YS CART', '沒有 YS CART' );
	} else {
		$b12_try(
			'[2] YS CART 紀錄（check_input 帶 $text）：名稱、標題、說明放「JavaScript: 入門書」照收；button_text 的 javascript: 拒收（以前是純文字鍵不看）；設定頁（不帶 $text）的 name 也看',
			static fn() => $b12_matrix(
				[
					[ '紀錄 name 書名', [ [ 'name' => $b12_book, 'description' => $b12_book ], true ], 'pass' ],
					[ '紀錄 button_text', [ [ 'button_text' => $b12_js ], true ], 'block' ],
					[ '紀錄 name HTML', [ [ 'name' => '<img src=x onerror=alert(1)>' ], true ], 'block' ],
					[ '設定 name 書名', [ [ 'name' => $b12_book ], false ], 'block' ],
					[ '設定一般', [ [ 'store_note' => '一般' ], false ], 'pass' ],
				],
				static fn( array $io ) => YSCartFormOps::check_input( $io[0], null, $io[1] )
			)
		);
		$b12_try(
			'[2] YS CART 紀錄工具建立、修改都帶 $text（原始碼）',
			static function () use ( $b12_read ) {
				$src = $b12_read( 'src/Tools/YSCart/YSCartRecordTools.php' );
				return 2 === substr_count( $src, 'YSCartFormOps::check_input( $changes, null, true )' ) + substr_count( $src, 'YSCartFormOps::check_input( $changes, $expected, true )' ) ? true : '沒有兩處帶 true';
			}
		);
		$b12_try(
			'[2] YS CART 商品（plan_common）：名稱、短描述、SEO 標題放「JavaScript: 入門書」照收；og_image_url 的 javascript: 照擋',
			static fn() => $b12_matrix(
				[
					[ 'title 書名', [ [ 'title' => $b12_book, 'short_description' => $b12_book, 'seo_title' => $b12_book ], false ], 'pass' ],
					[ 'og_image_url', [ [ 'fields' => [ 'og_image_url' => $b12_js ] ], true ], 'block' ],
				],
				static fn( array $io ) => $b12_call( YSCartProductTools::class, 'plan_common', $io )
			)
		);
		$b12_try(
			'[2] YS CART 規格（new_variant_rows）：屬性值、規格的屬性對照值「JavaScript: 入門書」照收（以前被擋）；規格圖片網址的 javascript:、屬性值的 ‹img onerror› 照擋',
			static fn() => $b12_matrix(
				[
					[ '規格值書名', [ [ [ 'name' => '書名', 'values' => [ $b12_book ] ] ], [ [ 'attributes' => [ '書名' => $b12_book ], 'price' => 100 ] ] ], 'pass' ],
					[ '圖片 javascript:', [ [ [ 'name' => '書名', 'values' => [ 'A' ] ] ], [ [ 'attributes' => [ '書名' => 'A' ], 'price' => 100, 'image_url' => $b12_js ] ] ], 'block' ],
					[ '屬性值 HTML', [ [ [ 'name' => '書名', 'values' => [ '<img src=x onerror=alert(1)>' ] ] ], [] ], 'block' ],
				],
				static fn( array $io ) => $b12_call( YSCartProductTools::class, 'new_variant_rows', [ $io[0], $io[1], [], 0, 0, null ] )
			)
		);
		if ( defined( 'YS_AFF_VERSION' ) ) {
			$b12_try(
				'[2] YS CART add-on（yscart-addon-write，只驗證）：導購頁 title「JavaScript: 入門書」照收；cta_text 的 javascript: 拒收（以前是純文字鍵不看）',
				static fn() => $b12_matrix(
					[
						[ 'title 書名', [ 'title' => $b12_book ], 'pass' ],
						[ 'cta_text javascript:', [ 'title' => 'x', 'cta_text' => $b12_js ], 'block' ],
					],
					static fn( array $body ) => YSCartAddonTools::validate_write( [ 'action' => 'affiliate.landing_create', 'body' => $body ] )
				)
			);
		} else {
			$b12_skipped( '[2] YS CART add-on', '沒有啟用 ys-cart-affiliate' );
		}
		$b12_orders = $wpdb->prefix . 'ys_ec_orders';
		$b12_order  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $b12_orders ) ) === $b12_orders ? (int) $wpdb->get_var( "SELECT id FROM {$b12_orders} ORDER BY id DESC LIMIT 1" ) : 0; // phpcs:ignore WordPress.DB
		if ( $b12_order <= 0 || ! YSCartOrderTools::fresh( $b12_order ) ) {
			$b12_skipped( '[2] YS CART 訂單', '這個網站沒有 YS CART 訂單' );
		} else {
			$b12_try(
				'[2] YS CART 訂單 #' . $b12_order . '（validate_customer，只驗證、不寫）：billing_name 的 javascript: 拒收（以前是純文字鍵不看）',
				static function () use ( $b12_order, $b12_js, $b12_blocked, $b12_json ) {
					$r = YSCartOrderTools::validate_customer( [ 'order_id' => $b12_order, 'fields' => [ 'billing_name' => $b12_js ] ] );
					return $b12_blocked( $r ) ? true : $b12_json( $r );
				}
			);
		}
	}

	// ═══════════════ 3. data-title 這類純文字屬性（維持原狀）═══════════════
	$b12_try(
		'[3] 維持原狀：alt、title、data-title、aria-label 的「JavaScript: 入門書」照收；同樣的值放 href、data-href 拒收',
		static fn() => $b12_matrix(
			[
				[ 'alt', '<img src="/a.png" alt="' . $b12_book . '">', 'pass' ],
				[ 'title', '<a href="/x" title="' . $b12_book . '">x</a>', 'pass' ],
				[ 'data-title', '<div data-title="' . $b12_book . '">x</div>', 'pass' ],
				[ 'aria-label', '<button aria-label="' . $b12_book . '">x</button>', 'pass' ],
				[ 'href', '<a href="' . $b12_book . '">x</a>', 'block' ],
				[ 'data-href', '<a data-href="' . $b12_book . '">x</a>', 'block' ],
			],
			static fn( string $html ) => YSHtmlGuard::check_document( '<!-- wp:html -->' . $html . '<!-- /wp:html -->', '', 'content' )
		)
	);

	// ═══════════════ V. 版本與文件 ═══════════════
	$b12_try(
		'[V] 版本不早於 0.3.0-beta.12（外掛標頭等於常數、README 寫目前版本、CHANGELOG 有 1.0.0 段；不寫死等於，下一版不用改這項）',
		static function () use ( $b12_read ) {
			$main = $b12_read( 'ys-mcp.php' );
			$ok   = defined( 'YS_MCP_VERSION' ) && 1 === preg_match( '/\*\s*Version:\s*' . preg_quote( YS_MCP_VERSION, '/' ) . '\s*$/m', $main );
			$ok   = $ok && version_compare( YS_MCP_VERSION, '0.3.0-beta.12', '>=' );
			$ok   = $ok && false !== strpos( $b12_read( 'CHANGELOG.md' ), '## 1.0.0（2026-12-02）' ) && false !== strpos( $b12_read( 'README.md' ), '版本：' . YS_MCP_VERSION );
			return $ok ? true : 'YS_MCP_VERSION=' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '—' );
		}
	);
} catch ( \Throwable $e ) {
	$b12_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	wp_set_current_user( $b12_admin );
	remove_filter( YSContentModels::FILTER, $b12_models );
	if ( (string) get_option( 'blogdescription' ) !== $b12_tagline ) {
		update_option( 'blogdescription', $b12_tagline );
	}
	// 內容備份：只刪這幾篇、這個模型的列。
	$b12_bk_table = YSContentBackups::table();
	foreach ( array_unique( array_map( 'intval', $b12_posts ) ) as $b12_id ) {
		$wpdb->delete( $b12_bk_table, [ 'post_id' => $b12_id, 'model' => $b12_model ], [ '%d', '%s' ] ); // phpcs:ignore WordPress.DB
	}
	// 標題 ysmcp03-b12-* 的文章（含修訂版本；meta 跟著刪）：讀回標題再刪。
	$b12_ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s AND post_type <> 'revision'", $wpdb->esc_like( 'ysmcp03-b12-' ) . '%' ) ); // phpcs:ignore WordPress.DB
	foreach ( $b12_ids as $b12_id ) {
		$b12_id   = (int) $b12_id;
		$b12_post_obj = get_post( $b12_id );
		if ( ! $b12_post_obj instanceof \WP_Post || 0 !== strpos( (string) $b12_post_obj->post_title, 'ysmcp03-b12-' ) ) {
			continue;
		}
		foreach ( wp_get_post_revisions( $b12_id ) as $b12_rev ) {
			wp_delete_post_revision( $b12_rev );
		}
		wp_delete_post( $b12_id, true );
	}
	// 分類 ysmcp03-b12-*（rest-request 只驗證不送出，不該有；有就讀回名稱再刪）。
	foreach ( (array) get_terms( [ 'taxonomy' => 'category', 'hide_empty' => false, 'name__like' => 'ysmcp03-b12' ] ) as $b12_term ) {
		if ( $b12_term instanceof \WP_Term && 0 === strpos( $b12_term->name, 'ysmcp03-b12-' ) ) {
			wp_delete_term( $b12_term->term_id, 'category' );
		}
	}
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b12_block ) ) {
		unregister_block_type( $b12_block );
	}
	$b12_rm = static function ( string $dir, string $base ) use ( &$b12_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$b12_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	if ( 0 === strpos( basename( $b12_dir ), 'ysmcp03-b12-' ) && dirname( $b12_dir ) === WP_PLUGIN_DIR ) {
		$b12_rm( $b12_dir, basename( $b12_dir ) );
	}
	unset( $GLOBALS['ysmcp03_b12_cfg'], $GLOBALS['ysmcp03_b12_result'] );
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSContentModels::reset();
	// 快取表裡提到這輪模組名的列（模組掃描、站上用法，會自己重建）：讀回鍵名再刪。
	$b12_cache = YSCacheStore::table();
	$b12_likes = [];
	foreach ( [ 'ysmcp03-b12', 'ysmcp03_b12', 'ysmcp03b12' ] as $b12_word ) {
		$b12_likes[] = '%' . $wpdb->esc_like( $b12_word ) . '%';
	}
	$b12_where    = implode( ' OR ', array_fill( 0, count( $b12_likes ), 'cache_key LIKE %s OR cache_value LIKE %s' ) );
	$b12_args_sql = [];
	foreach ( $b12_likes as $b12_like ) {
		$b12_args_sql[] = $b12_like;
		$b12_args_sql[] = $b12_like;
	}
	$b12_cache_sql = $wpdb->prepare( "SELECT cache_key FROM {$b12_cache} WHERE {$b12_where}", $b12_args_sql ); // phpcs:ignore WordPress.DB
	foreach ( (array) $wpdb->get_col( $b12_cache_sql ) as $b12_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b12_cache, [ 'cache_key' => (string) $b12_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b12_left_cache = count( (array) $wpdb->get_col( $b12_cache_sql ) ); // phpcs:ignore WordPress.DB
	$b12_opt_after  = (array) $wpdb->get_col( $b12_opt_sql ); // phpcs:ignore WordPress.DB
	$b12_left_posts = (int) $wpdb->get_var( $b12_left_sql ); // phpcs:ignore WordPress.DB
	$b12_left_bk    = 0;
	foreach ( array_unique( array_map( 'intval', $b12_posts ) ) as $b12_id ) {
		$b12_left_bk += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$b12_bk_table} WHERE post_id = %d", $b12_id ) ); // phpcs:ignore WordPress.DB
	}
	$b12_left_terms = count( (array) get_terms( [ 'taxonomy' => 'category', 'hide_empty' => false, 'name__like' => 'ysmcp03-b12', 'fields' => 'ids' ] ) );
	$b12_check(
		'清理：ysmcp03-b12-* 文章、暫時資料夾、區塊註冊、內容備份列、快取列、分類都刪乾淨；網站標語是原值；wp_options 名稱跟測前一樣',
		0 === $b12_left_posts && ! file_exists( $b12_dir ) && ! \WP_Block_Type_Registry::get_instance()->is_registered( $b12_block ) && 0 === $b12_left_bk && 0 === $b12_left_cache && 0 === $b12_left_terms
			&& (string) get_option( 'blogdescription' ) === $b12_tagline && $b12_opt_names === $b12_opt_after,
		"posts={$b12_left_posts} dir=" . ( file_exists( $b12_dir ) ? 'yes' : 'no' ) . " backups={$b12_left_bk} cache={$b12_left_cache} terms={$b12_left_terms} options=" . $b12_json( [ array_values( array_diff( $b12_opt_after, $b12_opt_names ) ), array_values( array_diff( $b12_opt_names, $b12_opt_after ) ) ] )
	);
}

echo "\n合計：{$b12_pass} 通過，{$b12_fail} 失敗，{$b12_skip} 略過\n";
if ( $b12_fail > 0 ) {
	exit( 1 );
}
