<?php
/**
 * YS MCP 0.3.0-beta.6 自我測試：模組保留前綴、module-profile 的 class_prefixes、class_prefixes 重疊核對納入別人宣告的 prefixes、
 * SKILLS 模組層表格欄寬
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b6.php --user=<管理員>
 *   GreenShift 沒載入的情況另跑一次：加 --skip-plugins=greenshift-animation-and-page-builder-blocks（不改資料庫）。
 * 涵蓋：
 * 1 保留前綴的集合（YSModuleRegistrations::reserved_prefixes()）：宣告了 class_prefixes 或 style_classes 的模組，採用的類別前綴、
 *   身分前綴與宣告前綴推出來的樣式前綴都保留；拒收的類別前綴不保留；沒宣告（或宣告空陣列）的模組不保留；
 *   名稱比對取最長相符的前綴；只宣告 class_prefixes、沒有 style_classes 也保留。
 * 2 本頁 local 類別（local-css-set 的 prepare_locals、markup-validate 的 local_css）：保留前綴開頭拒收 local_name_is_module_prefix，
 *   訊息寫明模組、建議本頁前綴（pg-）；自己的 style_classes 同名照 beta.4 回 local_name_is_module；remove: true 不擋；
 *   沒宣告樣式的模組的前綴照收。
 * 3 class-upsert（核准前驗證）：保留前綴開頭拒收 ys_mcp_gs_class_is_module_prefix，訊息寫明模組；markup-validate 的 global_css
 *   回 class_is_module_prefix；不是保留前綴的不是這個錯。
 * 4 markup-validate：沒宣告、保留前綴開頭的類別 unknown_class 訊息改成「這是模組 X 的保留前綴，由模組自己輸出，不要手寫」，
 *   嚴重度不變（預設警告、ctx unknown_class=error 才拒收）；宣告過的 style_classes 照舊算已知；沒宣告樣式的模組的前綴用原訊息。
 * 5 site-info、classes-list：列 reserved_prefixes（classes-list 不分頁、不受篩選影響），note 有說明。
 * 6 被 ys_mcp_modules 排除的模組：前綴照樣保留（active: false），local、upsert 照擋、validate 訊息照改。
 * 7 module-profile 的 registration.class_prefixes：採用與拒收（含原因）；沒宣告的模組不列。
 * 8 class_prefixes 重疊核對：別的模組宣告的 prefixes（不管先後註冊）推出來的樣式前綴也算，原因寫明。
 * 9 SKILLS 模組層表格欄寬（ys-mcp-admin.css 與模板的欄寬 class）。
 * 自建的東西一律帶 ysmcp03 前綴：wp-content/plugins/ysmcp03-b6-mod、ysmcp03-b6-two、ysmcp03-b6-three（沒有外掛標頭的暫時資料夾）、
 * 快取表裡提到 ysmcp03-b6／ysmcp03b6／ysmcp03u 的列。註冊只存在這個程序。結束時讀回名稱確認後刪除。沒有寫文章、option 或使用者。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Admin\YSAdminMenu;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsMarkupValidator;
use YangSheep\MCP\Tools\GreenShift\YSGsReadTools;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Modules\YSModuleTools;

$b6_fail  = 0;
$b6_pass  = 0;
$b6_skip  = 0;
$b6_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b6_fail, &$b6_pass ): void {
	if ( $ok ) {
		++$b6_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b6_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b6_try = static function ( string $label, callable $fn ) use ( $b6_check ): void {
	try {
		$r = $fn();
		$b6_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b6_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b6_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$b6_put  = static function ( string $path, string $body ): bool {
	return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};
$b6_call = static function ( string $class, string $method, array $args ) {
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
$b6_a_slug = 'ysmcp03-b6-mod';
$b6_b_slug = 'ysmcp03-b6-two';
$b6_c_slug = 'ysmcp03-b6-three';
$b6_a_dir  = WP_PLUGIN_DIR . '/' . $b6_a_slug;
$b6_b_dir  = WP_PLUGIN_DIR . '/' . $b6_b_slug;
$b6_c_dir  = WP_PLUGIN_DIR . '/' . $b6_c_slug;
$b6_a_file = $b6_a_dir . '/' . $b6_a_slug . '.php';
$b6_b_file = $b6_b_dir . '/' . $b6_b_slug . '.php';
$b6_c_file = $b6_c_dir . '/' . $b6_c_slug . '.php';
$b6_a_name = 'ysmcp03 b6 保留前綴模組';
$b6_a_lbl  = $b6_a_name . '（' . $b6_a_slug . '）';
foreach ( [ $b6_a_dir, $b6_b_dir, $b6_c_dir ] as $b6_d ) {
	if ( file_exists( $b6_d ) || is_link( $b6_d ) ) {
		echo "FAIL  暫時資料夾已存在（上次沒清乾淨？）：{$b6_d}，停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b6_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b6_opt_names = (array) $wpdb->get_col( $b6_opt_sql ); // phpcs:ignore WordPress.DB

// ─── 暫時模組的原始碼（沒有外掛標頭；只 include 進這個程序）───
$b6_source = static function ( string $letter, string $slug, string $define ): string {
	return "<?php\n/**\n * ysmcp03 自我測試的暫時模組 {$letter}（tests/selftest-030b6.php 建立、結束時刪除；沒有外掛標頭）。\n */\n"
		. "defined( 'ABSPATH' ) || exit;\n\n"
		. ( '' !== $define ? "// 宣告的前綴取自這個常數（自己原始碼定義的識別字）。\nif ( ! defined( '{$define}' ) ) {\n\tdefine( '{$define}', '0.0.1' );\n}\n\n" : '' )
		. "add_action(\n\t'ys_mcp_register',\n\tstatic function ( \$registrar ) {\n"
		. "\t\t\$cfg = \$GLOBALS['ysmcp03_b6_{$letter}'] ?? null;\n"
		. "\t\tif ( is_array( \$cfg ) ) {\n\t\t\t\$GLOBALS['ysmcp03_b6_{$letter}_result'] = \$registrar->module( '{$slug}', \$cfg );\n\t\t}\n\t}\n);\n";
};
// A：類別前綴 ysmcp03ua-（.css 有）與 ysmcp03ud-（.css 也有，但跟 B 宣告的 prefixes ysmcp03ud 重疊，beta.6 起拒收）。
$b6_a_args = [
	'contract'       => 1,
	'name'           => $b6_a_name,
	'prefixes'       => [ 'ysmcp03b6' ],
	'class_prefixes' => [ 'ysmcp03ua-', 'ysmcp03ud-' ],
	'style_classes'  => [
		'ysmcp03ua-hero'      => [ 'description' => '主視覺（類別前綴 ysmcp03ua-）' ],
		'ysmcp03-b6-mod-card' => [ 'description' => '卡片（身分前綴）' ],
		'ysmcp03b6-title'     => [ 'description' => '標題（宣告的前綴）' ],
	],
];
// B：只宣告 prefixes，沒有 class_prefixes、style_classes：不保留任何前綴。比 A 晚註冊（重疊核對不管先後）。
$b6_b_args = [
	'contract' => 1,
	'name'     => 'ysmcp03 b6 沒有樣式的模組',
	'prefixes' => [ 'ysmcp03ud' ],
];
// C：只宣告 style_classes（身分前綴）；第 6 段被 ys_mcp_modules 排除。
$b6_c_args = [
	'contract'      => 1,
	'name'          => 'ysmcp03 b6 被排除的模組',
	'style_classes' => [
		'ysmcp03-b6-three-box' => [ 'description' => '盒子（身分前綴）' ],
	],
];
$b6_exclude_c = static function ( $modules ) use ( $b6_c_slug ) {
	if ( is_array( $modules ) && isset( $modules[ $b6_c_slug ] ) ) {
		$modules[ $b6_c_slug ]['excluded'] = 'ysmcp03-test';
	}
	return $modules;
};

$b6_reload = static function ( array $a_args, array $b_args, array $c_args ): void {
	foreach ( [ 'a' => $a_args, 'b' => $b_args, 'c' => $c_args ] as $k => $v ) {
		$GLOBALS[ 'ysmcp03_b6_' . $k ]             = $v;
		$GLOBALS[ 'ysmcp03_b6_' . $k . '_result' ] = null;
	}
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	YSModuleRegistrations::collect();
};
$b6_rejected = static function ( ?array $mod, string $section, string $item ): string {
	foreach ( (array) ( $mod['rejected'] ?? [] ) as $row ) {
		if ( $section === $row['section'] && $item === $row['item'] ) {
			return (string) $row['reason'];
		}
	}
	return '';
};
$b6_cp      = static fn( ?array $mod ): array => is_array( $mod ) ? (array) ( $mod['class_prefixes'] ?? [] ) : [];
$b6_codes   = static fn( array $rows ): array => array_values( array_unique( array_map( static fn( $r ) => (string) ( $r['code'] ?? '' ), $rows ) ) );
$b6_markup  = static fn( string $classes ): string => '<!-- wp:greenshift-blocks/element {"id":"gsbp-b6a0001","localId":"gsbp-b6a0001","className":"' . $classes . '"} --><div class="' . $classes . '"></div><!-- /wp:greenshift-blocks/element -->';
$b6_has_api = static fn(): bool => method_exists( YSModuleRegistrations::class, 'reserved_prefixes' ) && method_exists( YSGsEnvironment::class, 'reserved_prefix_map' );
// 保留前綴：代稱 => 排序後的前綴（舊版沒有這個方法時回 null，照樣跑出 FAIL、不中斷）。
$b6_reserved = static function () use ( $b6_has_api ): ?array {
	if ( ! $b6_has_api() ) {
		return null;
	}
	$out = [];
	foreach ( YSModuleRegistrations::reserved_prefixes() as $slug => $row ) {
		$p = array_map( 'strval', (array) $row['prefixes'] );
		sort( $p );
		$out[ (string) $slug ] = [
			'prefixes' => $p,
			'active'   => $row['active'],
			'name'     => $row['module_name'],
		];
	}
	return $out;
};
// local-css-set 走的檢查（prepare_locals 自己組 ctx；反射呼叫）：沒過回 [ 錯誤碼… ] 與訊息，過了回 'ok'。
$b6_local = static function ( array $items ) use ( $b6_call ) {
	$res = $b6_call( YSGsWriteTools::class, 'prepare_locals', [ $items, [] ] );
	if ( is_wp_error( $res ) ) {
		preg_match_all( '/^- ([a-z_]+)：/mu', $res->get_error_message(), $m );
		return [
			'code'    => $res->get_error_code(),
			'items'   => $m[1],
			'message' => $res->get_error_message(),
		];
	}
	return is_array( $res ) ? 'ok' : $res;
};
$b6_upsert = static function ( string $value ) {
	$hash = YSGsEnvironment::classes_hash( YSGsEnvironment::settings() );
	return YSGsWriteTools::validate_class_upsert( [ 'value' => $value, 'css' => '.' . $value . '{margin:0}', 'expected_class_hash' => 'new', 'expected_option_hash' => $hash ] );
};
$b6_unknown = static function ( array $rows, string $token ): array {
	return array_values( array_filter( $rows, static fn( $w ) => 'unknown_class' === ( $w['code'] ?? '' ) && false !== strpos( (string) ( $w['message'] ?? '' ), '類別 ' . $token . ' ' ) ) );
};
$b6_res_msg = static function ( string $message, string $prefix, string $label ): bool {
	return false !== strpos( $message, $prefix . ' 是模組「' . $label . '」的保留前綴，由模組自己輸出，不要手寫' );
};

try {
	$b6_made = $b6_put( $b6_a_file, $b6_source( 'a', $b6_a_slug, 'YSMCP03B6_STYLE_VERSION' ) )
		&& $b6_put( $b6_b_file, $b6_source( 'b', $b6_b_slug, 'YSMCP03UD_VERSION' ) )
		&& $b6_put( $b6_c_file, $b6_source( 'c', $b6_c_slug, '' ) )
		&& $b6_put( $b6_a_dir . '/assets/css/front.css', ".ysmcp03ua-hero{margin:0}\n.ysmcp03ud-box{margin:0}\n.ysmcp03-b6-mod-card{margin:0}\n.ysmcp03b6-title{margin:0}\n" )
		&& $b6_put( $b6_c_dir . '/assets/three.css', ".ysmcp03-b6-three-box{margin:0}\n" );
	if ( ! $b6_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	// A 先載入、B 後載入（B 的 prefixes 晚註冊也要算進 A 的重疊核對）、C 最後。
	require_once $b6_a_file;
	require_once $b6_b_file;
	require_once $b6_c_file;
	$b6_reload( $b6_a_args, $b6_b_args, $b6_c_args );
	$b6_a = YSModuleRegistrations::module( $b6_a_slug );
	$b6_b = YSModuleRegistrations::module( $b6_b_slug );
	$b6_c = YSModuleRegistrations::module( $b6_c_slug );

	$b6_check(
		'[0] 前提：三個暫時模組都收下、在模組清單（active）；A 的宣告前綴 ysmcp03b6、B 的 ysmcp03ud 都採用；A 的 style_classes 三個都收下',
		true === ( $GLOBALS['ysmcp03_b6_a_result'] ?? null ) && true === ( $GLOBALS['ysmcp03_b6_b_result'] ?? null ) && true === ( $GLOBALS['ysmcp03_b6_c_result'] ?? null )
			&& 'active' === ( $b6_a['status'] ?? '' ) && 'active' === ( $b6_b['status'] ?? '' ) && 'active' === ( $b6_c['status'] ?? '' )
			&& in_array( 'ysmcp03b6', (array) ( $b6_a['prefixes'] ?? [] ), true ) && in_array( 'ysmcp03ud', (array) ( $b6_b['prefixes'] ?? [] ), true )
			&& isset( $b6_a['style_classes']['ysmcp03ua-hero'], $b6_a['style_classes']['ysmcp03-b6-mod-card'], $b6_a['style_classes']['ysmcp03b6-title'] ),
		$b6_json( [ $GLOBALS['ysmcp03_b6_a_result'] ?? null, $b6_a['status'] ?? null, $b6_a['prefixes'] ?? null, $b6_b['prefixes'] ?? null, $b6_a['rejected'] ?? null, $b6_b['rejected'] ?? null ] )
	);

	// ═══════════════ 8. 重疊核對納入別人宣告的 prefixes ═══════════════
	$b6_ud = $b6_rejected( $b6_a, 'class_prefixes', 'ysmcp03ud-' );
	$b6_check(
		'[8] A 的類別前綴 ysmcp03ud- 跟 B（晚註冊）宣告的 prefixes ysmcp03ud 推出來的 ysmcp03ud- 重疊拒收，原因寫明模組與「宣告的 prefixes」；ysmcp03ua- 照樣通過',
		[ 'ysmcp03ua-' ] === array_keys( $b6_cp( $b6_a ) ) && false !== strpos( $b6_ud, '跟模組「' . $b6_b_slug . '」的樣式前綴 ysmcp03ud- 重疊' ) && false !== strpos( $b6_ud, '宣告的 prefixes' ),
		$b6_json( [ array_keys( $b6_cp( $b6_a ) ), $b6_ud, $b6_a['rejected'] ?? null ] )
	);
	$b6_try(
		'[8] 別人宣告、格式不像前綴的 prefixes 不算（反射呼叫 other_style_prefixes：B 改宣告 Bad!、ab 之後只剩身分前綴）',
		static function () use ( $b6_reload, $b6_a_args, $b6_c_args, $b6_b_slug, $b6_call, $b6_a_slug, $b6_json ) {
			$b6_reload( $b6_a_args, [ 'contract' => 1, 'prefixes' => [ 'Bad!', 'ab', 42 ] ], $b6_c_args );
			$out = $b6_call( YSModuleRegistrations::class, 'other_style_prefixes', [ $b6_a_slug ] );
			$who = [];
			foreach ( (array) $out as $prefix => $row ) {
				if ( $b6_b_slug === ( is_array( $row ) ? $row[0] : $row ) ) {
					$who[] = (string) $prefix;
				}
			}
			return [ $b6_b_slug . '-' ] === $who ? true : $b6_json( $out );
		}
	);
	$b6_reload( $b6_a_args, $b6_b_args, $b6_c_args );

	// ═══════════════ 1. 保留前綴的集合 ═══════════════
	$b6_r = $b6_reserved();
	$b6_check(
		'[1] reserved_prefixes()：A 保留採用的類別前綴 ysmcp03ua-、身分前綴 ysmcp03-b6-mod-、宣告前綴 ysmcp03b6-（拒收的 ysmcp03ud- 不算）；C 保留 ysmcp03-b6-three-；都標 active',
		is_array( $b6_r ) && [ 'ysmcp03-b6-mod-', 'ysmcp03b6-', 'ysmcp03ua-' ] === ( $b6_r[ $b6_a_slug ]['prefixes'] ?? null ) && true === ( $b6_r[ $b6_a_slug ]['active'] ?? null )
			&& $b6_a_name === ( $b6_r[ $b6_a_slug ]['name'] ?? null ) && [ 'ysmcp03-b6-three-' ] === ( $b6_r[ $b6_c_slug ]['prefixes'] ?? null ) && true === ( $b6_r[ $b6_c_slug ]['active'] ?? null ),
		$b6_json( $b6_r )
	);
	$b6_check(
		'[1] 沒宣告 class_prefixes／style_classes 的模組（B：只有 prefixes）不保留任何前綴',
		is_array( $b6_r ) && ! isset( $b6_r[ $b6_b_slug ] ),
		$b6_json( $b6_r )
	);
	$b6_try(
		'[1] 宣告空陣列（class_prefixes: []、style_classes: []）也不算宣告樣式，不保留',
		static function () use ( $b6_reload, $b6_a_args, $b6_b_args, $b6_c_slug, $b6_reserved, $b6_json ) {
			$b6_reload( $b6_a_args, $b6_b_args, [ 'contract' => 1, 'class_prefixes' => [], 'style_classes' => [] ] );
			$r = $b6_reserved();
			return is_array( $r ) && ! isset( $r[ $b6_c_slug ] ) && isset( $r['ysmcp03-b6-mod'] ) ? true : $b6_json( $r );
		}
	);
	$b6_try(
		'[1] 只宣告 class_prefixes、沒有 style_classes（類別不用身分前綴開頭的模組，例 acme-）：類別前綴與樣式前綴照樣保留',
		static function () use ( $b6_reload, $b6_b_args, $b6_c_args, $b6_a_name, $b6_a_slug, $b6_reserved, $b6_json ) {
			$b6_reload(
				[
					'contract'       => 1,
					'name'           => $b6_a_name,
					'prefixes'       => [ 'ysmcp03b6' ],
					'class_prefixes' => [ 'ysmcp03ua-' ],
				],
				$b6_b_args,
				$b6_c_args
			);
			$r = $b6_reserved();
			return is_array( $r ) && [ 'ysmcp03-b6-mod-', 'ysmcp03b6-', 'ysmcp03ua-' ] === ( $r[ $b6_a_slug ]['prefixes'] ?? null ) ? true : $b6_json( $r );
		}
	);
	$b6_try(
		'[1] 只宣告 class_prefixes 時：markup 裡的 ysmcp03ua-hero 沒宣告，unknown_class 訊息寫保留前綴；local 類別 ysmcp03ua-hero 拒收 local_name_is_module_prefix',
		static function () use ( $b6_markup, $b6_unknown, $b6_res_msg, $b6_a_lbl, $b6_local, $b6_json ) {
			$val   = YSGsReadTools::markup_validate( [ 'markup' => $b6_markup( 'ysmcp03ua-hero' ) ] );
			$hit   = $b6_unknown( (array) ( $val['warnings'] ?? [] ), 'ysmcp03ua-hero' );
			$local = $b6_local( [ [ 'name' => 'ysmcp03ua-hero', 'css' => '.ysmcp03ua-hero{margin:0}' ] ] );
			$ok    = 1 === count( $hit ) && $b6_res_msg( (string) $hit[0]['message'], 'ysmcp03ua-', $b6_a_lbl )
				&& is_array( $local ) && in_array( 'local_name_is_module_prefix', $local['items'], true );
			return $ok ? true : $b6_json( [ $hit, $local ] );
		}
	);
	$b6_reload( $b6_a_args, $b6_b_args, $b6_c_args );
	$b6_try(
		'[1] reserved_prefix_for()：取最長相符的前綴；module_label() 是「名稱（代稱）」、名稱等於代稱時只寫代稱',
		static function () use ( $b6_json ) {
			$map = [
				'ysmcp03ux-'    => [ 'module' => 'ysmcp03-short', 'module_name' => 'ysmcp03-short' ],
				'ysmcp03ux-in-' => [ 'module' => 'ysmcp03-long', 'module_name' => 'ysmcp03 長' ],
			];
			$long  = YSGsEnvironment::reserved_prefix_for( 'ysmcp03ux-in-a', $map );
			$short = YSGsEnvironment::reserved_prefix_for( 'ysmcp03ux-out', $map );
			$none  = YSGsEnvironment::reserved_prefix_for( 'ysmcp03ux', $map );
			$ok    = 'ysmcp03ux-in-' === ( $long['prefix'] ?? '' ) && 'ysmcp03-long' === ( $long['module'] ?? '' ) && 'ysmcp03ux-' === ( $short['prefix'] ?? '' ) && null === $none
				&& 'ysmcp03 長（ysmcp03-long）' === YSGsEnvironment::module_label( $long ) && 'ysmcp03-short' === YSGsEnvironment::module_label( $short );
			return $ok ? true : $b6_json( [ $long, $short, $none ] );
		}
	);

	// ═══════════════ 2. 本頁 local 類別 ═══════════════
	$b6_try(
		'[2] local-css-set（prepare_locals）：ysmcp03ua-new、ysmcp03-b6-mod-x、ysmcp03b6-x 都拒收 local_name_is_module_prefix，訊息寫明模組「名稱（代稱）」、前綴，建議 pg-',
		static function () use ( $b6_local, $b6_a_lbl, $b6_json ) {
			$res = $b6_local(
				[
					[ 'name' => 'ysmcp03ua-new', 'css' => '.ysmcp03ua-new{margin:0}' ],
					[ 'name' => 'ysmcp03-b6-mod-x', 'css' => '.ysmcp03-b6-mod-x{margin:0}' ],
					[ 'name' => 'ysmcp03b6-x', 'css' => '.ysmcp03b6-x{margin:0}' ],
				]
			);
			$msg = is_array( $res ) ? (string) $res['message'] : '';
			$ok  = is_array( $res ) && 'ys_mcp_gs_validation' === $res['code'] && [ 'local_name_is_module_prefix', 'local_name_is_module_prefix', 'local_name_is_module_prefix' ] === $res['items']
				&& false !== strpos( $msg, 'ysmcp03ua-new 用了模組「' . $b6_a_lbl . '」的保留前綴 ysmcp03ua-' ) && false !== strpos( $msg, '請改用本頁前綴，例 pg-new' )
				&& false !== strpos( $msg, 'ysmcp03-b6-mod-x 用了模組「' . $b6_a_lbl . '」的保留前綴 ysmcp03-b6-mod-' ) && false !== strpos( $msg, '保留前綴 ysmcp03b6-' );
			return $ok ? true : $b6_json( $res );
		}
	);
	$b6_try(
		'[2] 自己的 style_classes 同名照 beta.4 回 local_name_is_module（不是保留前綴的錯）；remove: true 不擋；不是保留前綴的 pg- 名稱照收',
		static function () use ( $b6_local, $b6_json ) {
			$own  = $b6_local( [ [ 'name' => 'ysmcp03ua-hero', 'css' => '.ysmcp03ua-hero{margin:0}' ] ] );
			$rm   = $b6_local( [ [ 'name' => 'ysmcp03ua-old', 'remove' => true ] ] );
			$free = $b6_local( [ [ 'name' => 'pg-ysmcp03-b6', 'css' => '.pg-ysmcp03-b6{margin:0}' ] ] );
			$ok   = is_array( $own ) && [ 'local_name_is_module' ] === $own['items'] && 'ok' === $rm && 'ok' === $free;
			return $ok ? true : $b6_json( [ $own, $rm, $free ] );
		}
	);
	$b6_try(
		'[2] 沒宣告樣式的模組（B）的身分前綴與宣告前綴：local 類別照收',
		static function () use ( $b6_local, $b6_json ) {
			$res = $b6_local(
				[
					[ 'name' => 'ysmcp03ud-hero', 'css' => '.ysmcp03ud-hero{margin:0}' ],
					[ 'name' => 'ysmcp03-b6-two-x', 'css' => '.ysmcp03-b6-two-x{margin:0}' ],
				]
			);
			return 'ok' === $res ? true : $b6_json( $res );
		}
	);
	$b6_try(
		'[2] markup-validate 的 local_css：保留前綴開頭回 local_name_is_module_prefix（錯誤）；check_local_class 直接帶 markup_ctx 也一樣',
		static function () use ( $b6_codes, $b6_json ) {
			$val = YSGsReadTools::markup_validate( [ 'local_css' => [ [ 'name' => 'ysmcp03ua-new', 'css' => '.ysmcp03ua-new{margin:0}' ] ] ] );
			$ctx = YSGsWriteTools::markup_ctx( [], [] );
			$res = YSGsWriteTools::check_local_class( [ 'name' => 'ysmcp03b6-new', 'css' => '.ysmcp03b6-new{margin:0}' ], $ctx, 'local_css[0]' );
			$ok  = is_array( $val ) && false === $val['ok'] && in_array( 'local_name_is_module_prefix', $b6_codes( (array) $val['errors'] ), true )
				&& [ 'local_name_is_module_prefix' ] === $b6_codes( $res['errors'] );
			return $ok ? true : $b6_json( [ $val, $res ] );
		}
	);

	// ═══════════════ 3. class-upsert ═══════════════
	$b6_try(
		'[3] class-upsert（核准前驗證）：保留前綴開頭拒收 ys_mcp_gs_class_is_module_prefix，訊息寫明模組與前綴；模組類別同名照 beta.4 回 ys_mcp_gs_class_is_module',
		static function () use ( $b6_upsert, $b6_a_lbl, $b6_json ) {
			$r1  = $b6_upsert( 'ysmcp03ua-new' );
			$r2  = $b6_upsert( 'ysmcp03-b6-mod-new' );
			$r3  = $b6_upsert( 'ysmcp03ua-hero' );
			$msg = is_wp_error( $r1 ) ? $r1->get_error_message() : '';
			$ok  = is_wp_error( $r1 ) && 'ys_mcp_gs_class_is_module_prefix' === $r1->get_error_code() && 0 === strpos( $msg, 'class_is_module_prefix：ysmcp03ua-new 用了模組「' . $b6_a_lbl . '」的保留前綴 ysmcp03ua-' )
				&& is_wp_error( $r2 ) && 'ys_mcp_gs_class_is_module_prefix' === $r2->get_error_code() && false !== strpos( $r2->get_error_message(), '保留前綴 ysmcp03-b6-mod-' )
				&& is_wp_error( $r3 ) && 'ys_mcp_gs_class_is_module' === $r3->get_error_code();
			return $ok ? true : $b6_json( [ $b6_json( $r1 ), $b6_json( $r2 ), $b6_json( $r3 ) ] );
		}
	);
	$b6_try(
		'[3] 不是保留前綴的不是這個錯（ys-ysmcp03-b6-free、B 的 ysmcp03ud-x）；markup-validate 的 global_css 回 class_is_module_prefix',
		static function () use ( $b6_upsert, $b6_codes, $b6_json ) {
			$r1  = $b6_upsert( 'ys-ysmcp03-b6-free' );
			$r2  = $b6_upsert( 'ysmcp03ud-x' );
			$val = YSGsReadTools::markup_validate( [ 'global_css' => [ 'value' => 'ysmcp03ua-new', 'css' => '.ysmcp03ua-new{margin:0}' ] ] );
			$ok  = ( ! is_wp_error( $r1 ) || 'ys_mcp_gs_class_is_module_prefix' !== $r1->get_error_code() ) && ( ! is_wp_error( $r2 ) || 'ys_mcp_gs_class_is_module_prefix' !== $r2->get_error_code() )
				&& is_array( $val ) && in_array( 'class_is_module_prefix', $b6_codes( (array) $val['errors'] ), true );
			return $ok ? true : $b6_json( [ $b6_json( $r1 ), $b6_json( $r2 ), $val ] );
		}
	);

	// ═══════════════ 4. markup-validate 的 unknown_class ═══════════════
	$b6_try(
		'[4] 沒宣告、保留前綴開頭的類別：unknown_class 訊息寫「X 是模組「名稱（代稱）」的保留前綴，由模組自己輸出，不要手寫」；0.4.0-beta.4 起另有錯誤 module_reserved_prefix（ok: false，寫入時拒收）；宣告過的 style_classes 都不報',
		static function () use ( $b6_markup, $b6_unknown, $b6_res_msg, $b6_a_lbl, $b6_json ) {
			$val  = YSGsReadTools::markup_validate( [ 'markup' => $b6_markup( 'ysmcp03ua-hero ysmcp03-b6-mod-card ysmcp03b6-title ysmcp03ua-nope ysmcp03b6-nope' ) ] );
			$w    = (array) ( $val['warnings'] ?? [] );
			$ua   = $b6_unknown( $w, 'ysmcp03ua-nope' );
			$b6   = $b6_unknown( $w, 'ysmcp03b6-nope' );
			$good = array_merge( $b6_unknown( $w, 'ysmcp03ua-hero' ), $b6_unknown( $w, 'ysmcp03-b6-mod-card' ), $b6_unknown( $w, 'ysmcp03b6-title' ) );
			$errs = array_values( array_filter( (array) ( $val['errors'] ?? [] ), static fn( $e ) => 'module_reserved_prefix' === ( $e['code'] ?? '' ) ) );
			$ok   = is_array( $val ) && false === $val['ok'] && 1 === count( $errs ) && [ 'ysmcp03ua-nope', 'ysmcp03b6-nope' ] === ( $errs[0]['classes'] ?? null ) && 1 === count( $ua ) && 1 === count( $b6 ) && [] === $good
				&& $b6_res_msg( (string) $ua[0]['message'], 'ysmcp03ua-', $b6_a_lbl ) && $b6_res_msg( (string) $b6[0]['message'], 'ysmcp03b6-', $b6_a_lbl );
			return $ok ? true : $b6_json( $val );
		}
	);
	$b6_try(
		'[4] 嚴重度不變：寫入工具的 markup_ctx 預設警告；ctx unknown_class=error 時才拒收（跟一般沒定義的類別一樣）',
		static function () use ( $b6_markup, $b6_unknown, $b6_res_msg, $b6_a_lbl, $b6_json ) {
			$ctx  = YSGsWriteTools::markup_ctx( [], [] );
			$warn = YSGsMarkupValidator::validate( $b6_markup( 'ysmcp03ua-nope ysmcp03-plain-nope' ), $ctx );
			$err  = YSGsMarkupValidator::validate( $b6_markup( 'ysmcp03ua-nope ysmcp03-plain-nope' ), [ 'unknown_class' => 'error' ] + $ctx );
			$wa   = $b6_unknown( (array) $warn['warnings'], 'ysmcp03ua-nope' );
			$ea   = $b6_unknown( (array) $err['errors'], 'ysmcp03ua-nope' );
			$ok   = 1 === count( $wa ) && $b6_res_msg( (string) $wa[0]['message'], 'ysmcp03ua-', $b6_a_lbl ) && [] === $b6_unknown( (array) $warn['errors'], 'ysmcp03ua-nope' )
				&& 1 === count( $b6_unknown( (array) $warn['warnings'], 'ysmcp03-plain-nope' ) )
				&& 1 === count( $ea ) && $b6_res_msg( (string) $ea[0]['message'], 'ysmcp03ua-', $b6_a_lbl ) && 1 === count( $b6_unknown( (array) $err['errors'], 'ysmcp03-plain-nope' ) );
			return $ok ? true : $b6_json( [ $warn, $err ] );
		}
	);
	$b6_try(
		'[4] 沒宣告樣式的模組（B）的前綴、一般沒定義的類別：unknown_class 用原訊息（不提保留前綴）',
		static function () use ( $b6_markup, $b6_unknown, $b6_json ) {
			$val = YSGsReadTools::markup_validate( [ 'markup' => $b6_markup( 'ysmcp03ud-hero ysmcp03-b6-two-x' ) ] );
			$w   = (array) ( $val['warnings'] ?? [] );
			$hit = array_merge( $b6_unknown( $w, 'ysmcp03ud-hero' ), $b6_unknown( $w, 'ysmcp03-b6-two-x' ) );
			$ok  = 2 === count( $hit ) && false === strpos( (string) $hit[0]['message'], '保留前綴' ) && false === strpos( (string) $hit[1]['message'], '保留前綴' )
				&& false !== strpos( (string) $hit[0]['message'], '沒有定義（不是全域類別' );
			return $ok ? true : $b6_json( $val );
		}
	);

	// ═══════════════ 5. site-info、classes-list ═══════════════
	$b6_try(
		'[5] site-info：reserved_prefixes 列 A（ysmcp03ua-、ysmcp03-b6-mod-、ysmcp03b6-）與 C，不列 B；reserved_note 有說明',
		static function () use ( $b6_a_slug, $b6_b_slug, $b6_c_slug, $b6_a_name, $b6_json ) {
			$info = YSGsReadTools::site_info();
			$rows = [];
			foreach ( (array) ( $info['reserved_prefixes'] ?? [] ) as $row ) {
				$rows[ (string) ( $row['module'] ?? '' ) ] = $row;
			}
			$a = (array) ( $rows[ $b6_a_slug ]['prefixes'] ?? [] );
			sort( $a );
			$ok = [ 'ysmcp03-b6-mod-', 'ysmcp03b6-', 'ysmcp03ua-' ] === $a && $b6_a_name === ( $rows[ $b6_a_slug ]['module_name'] ?? '' ) && true === ( $rows[ $b6_a_slug ]['active'] ?? null )
				&& isset( $rows[ $b6_c_slug ] ) && ! isset( $rows[ $b6_b_slug ] ) && false !== strpos( (string) ( $info['reserved_note'] ?? '' ), 'local_name_is_module_prefix' );
			return $ok ? true : $b6_json( [ $info['reserved_prefixes'] ?? null, $info['reserved_note'] ?? null ] );
		}
	);
	$b6_try(
		'[5] classes-list：頂層 reserved_prefixes（不分頁、不受 source／module／page 影響），note 有保留前綴的說明',
		static function () use ( $b6_a_slug, $b6_json ) {
			$lists = [
				YSGsReadTools::classes_list( [] ),
				YSGsReadTools::classes_list( [ 'source' => 'global', 'per_page' => 1, 'page' => 99 ] ),
				YSGsReadTools::classes_list( [ 'source' => 'module', 'module' => 'ysmcp03-b6-two' ] ),
			];
			$bad = [];
			foreach ( $lists as $i => $list ) {
				$mods = array_map( static fn( $r ) => (string) ( $r['module'] ?? '' ), (array) ( $list['reserved_prefixes'] ?? [] ) );
				if ( ! in_array( $b6_a_slug, $mods, true ) || false === strpos( (string) ( $list['note'] ?? '' ), '保留前綴' ) ) {
					$bad[ $i ] = [ $mods, $list['note'] ?? null ];
				}
			}
			return [] === $bad ? true : $b6_json( $bad );
		}
	);

	// ═══════════════ 7. module-profile ═══════════════
	$b6_try(
		'[7] module-profile：A 的 registration.class_prefixes 列採用（ysmcp03ua-）與拒收（ysmcp03ud-，含原因）；B 沒宣告不列',
		static function () use ( $b6_a_slug, $b6_b_slug, $b6_json ) {
			$a  = YSModuleTools::profile( [ 'module' => $b6_a_slug ] );
			$b  = YSModuleTools::profile( [ 'module' => $b6_b_slug ] );
			$cp = is_array( $a ) ? ( $a['registration']['class_prefixes'] ?? null ) : null;
			$rj = is_array( $cp ) ? (array) ( $cp['rejected'] ?? [] ) : [];
			$ok = is_array( $cp ) && [ 'ysmcp03ua-' ] === ( $cp['adopted'] ?? null ) && 1 === count( $rj ) && 'ysmcp03ud-' === ( $rj[0]['prefix'] ?? '' )
				&& false !== strpos( (string) ( $rj[0]['reason'] ?? '' ), '重疊' ) && is_array( $b ) && isset( $b['registration'] ) && ! array_key_exists( 'class_prefixes', (array) $b['registration'] );
			return $ok ? true : $b6_json( [ is_array( $a ) ? ( $a['registration'] ?? 'no registration' ) : $a, is_array( $b ) ? ( $b['registration'] ?? 'no registration' ) : $b ] );
		}
	);

	// ═══════════════ 6. 被排除的模組 ═══════════════
	add_filter( 'ys_mcp_modules', $b6_exclude_c );
	$b6_reload( $b6_a_args, $b6_b_args, $b6_c_args );
	$b6_try(
		'[6] C 被 ys_mcp_modules 排除：reserved_prefixes 照列（active: false）；local（含 C 自己的類別名）拒收 local_name_is_module_prefix；upsert 拒收；validate 訊息照改',
		static function () use ( $b6_c_slug, $b6_reserved, $b6_local, $b6_upsert, $b6_markup, $b6_unknown, $b6_res_msg, $b6_json ) {
			$status = (string) ( YSModuleRegistrations::module( $b6_c_slug )['status'] ?? '' );
			$r      = $b6_reserved();
			$label  = 'ysmcp03 b6 被排除的模組（' . $b6_c_slug . '）';
			$local  = $b6_local(
				[
					[ 'name' => 'ysmcp03-b6-three-new', 'css' => '.ysmcp03-b6-three-new{margin:0}' ],
					[ 'name' => 'ysmcp03-b6-three-box', 'css' => '.ysmcp03-b6-three-box{margin:0}' ],
				]
			);
			$up     = $b6_upsert( 'ysmcp03-b6-three-new' );
			$val    = YSGsReadTools::markup_validate( [ 'markup' => $b6_markup( 'ysmcp03-b6-three-box' ) ] );
			$hit    = $b6_unknown( (array) ( $val['warnings'] ?? [] ), 'ysmcp03-b6-three-box' );
			$info   = YSGsReadTools::site_info();
			$listed = false;
			foreach ( (array) ( $info['reserved_prefixes'] ?? [] ) as $row ) {
				$listed = $listed || ( $b6_c_slug === ( $row['module'] ?? '' ) && false === ( $row['active'] ?? null ) );
			}
			$ok = 'inactive' === $status && is_array( $r ) && [ 'ysmcp03-b6-three-' ] === ( $r[ $b6_c_slug ]['prefixes'] ?? null ) && false === ( $r[ $b6_c_slug ]['active'] ?? null ) && $listed
				&& is_array( $local ) && [ 'local_name_is_module_prefix', 'local_name_is_module_prefix' ] === $local['items'] && false !== strpos( (string) $local['message'], '「' . $label . '」' )
				&& is_wp_error( $up ) && 'ys_mcp_gs_class_is_module_prefix' === $up->get_error_code() && false !== strpos( $up->get_error_message(), $b6_c_slug )
				&& 1 === count( $hit ) && $b6_res_msg( (string) $hit[0]['message'], 'ysmcp03-b6-three-', $label );
			return $ok ? true : $b6_json( [ $status, $r, $local, $b6_json( $up ), $hit ] );
		}
	);
	remove_filter( 'ys_mcp_modules', $b6_exclude_c );
	$b6_reload( $b6_a_args, $b6_b_args, $b6_c_args );

	// ═══════════════ 9. SKILLS 模組層表格欄寬 ═══════════════
	$b6_try(
		'[9] SKILLS 表格：站台層與模組層的來源欄帶 ys-mcp-col-source（共用層與範例表不帶）；三層的說明欄 ys-mcp-col-desc、適用欄 ys-mcp-col-applies',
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
					$folder( 'module', 'plugins/ysmcp03-b6-mod/ys-mcp-skills' ),
					$folder( 'shared', 'ys-mcp/guides' ),
				],
				'skills'   => [
					$skill( 'site', 'ysmcp03-b6-site', 'wp-content/ys-mcp-skills/ysmcp03-b6-site.md' ),
					$skill( 'module', 'ysmcp03-b6-site-rules', 'plugins/ysmcp03-b6-mod/ys-mcp-skills/ysmcp03-b6-site-rules.md' ),
					$skill( 'shared', 'ysmcp03-b6-guide', 'ys-mcp/guides/ysmcp03-b6-guide.md' ),
				],
				'examples' => [
					[
						'block'       => 'greenshift-blocks/element',
						'title'       => '範例',
						'description' => '',
						'kind'        => 'hero',
						'layer'       => 'module',
						'source'      => 'plugins/ysmcp03-b6-mod/ys-mcp-skills/examples/hero.json',
					],
				],
				'errors'   => [],
			];
			ob_start();
			YSAdminMenu::include_template( 'admin/skills.php', $data );
			$html = (string) ob_get_clean();
			$lost = [];
			$want = [
				'<th scope="col" class="ys-mcp-col-source">來源</th>'               => 2,
				'<th scope="col">來源</th>'                                         => 2, // 共用層與範例表。
				'<th scope="col" class="ys-mcp-col-desc">說明</th>'                 => 3,
				'<th scope="col" class="ys-mcp-nowrap ys-mcp-col-applies">適用</th>' => 3,
			];
			foreach ( $want as $need => $count ) {
				if ( $count !== substr_count( $html, $need ) ) {
					$lost[] = $need . '×' . substr_count( $html, $need ) . '（要 ' . $count . '）';
				}
			}
			// 共用層那張表的來源標題不帶欄寬 class。
			$shared = (string) strstr( $html, '共用層 SKILLS' );
			$shared = (string) strstr( $shared, '</table>', true );
			if ( '' === $shared || false === strpos( $shared, '<th scope="col">來源</th>' ) ) {
				$lost[] = '共用層的來源標題要不帶 class';
			}
			return [] === $lost ? true : '缺：' . implode( ' | ', $lost );
		}
	);
	$b6_try(
		'[9] ys-mcp-admin.css：來源欄 18em、說明欄是百分比、適用欄不設寬度（auto）（說明欄的數值 0.3.0-beta.7 起由 selftest-030b7 [5] 核）',
		static function () {
			$css  = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'assets/css/ys-mcp-admin.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$lost = [];
			foreach ( [ 'ys-mcp-col-source' => '18em', 'ys-mcp-col-desc' => '…%', 'ys-mcp-col-applies' => 'auto' ] as $class => $width ) {
				$pattern = '…%' === $width ? '[0-9.]+%' : preg_quote( $width, '/' );
				if ( ! preg_match( '/\.' . preg_quote( $class, '/' ) . '\s*\{[^}]*width:\s*' . $pattern . '\s*;/', $css ) ) {
					$lost[] = '找不到 .' . $class . ' { width: ' . $width . ' }';
				}
			}
			return [] === $lost ? true : implode( '；', $lost );
		}
	);
} catch ( \Throwable $e ) {
	$b6_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	remove_filter( 'ys_mcp_modules', $b6_exclude_c );
	$b6_rm = static function ( string $dir, string $base ) use ( &$b6_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$b6_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	foreach ( [ $b6_a_dir, $b6_b_dir, $b6_c_dir ] as $b6_d ) {
		if ( 0 === strpos( basename( $b6_d ), 'ysmcp03-b6-' ) && dirname( $b6_d ) === WP_PLUGIN_DIR ) {
			$b6_rm( $b6_d, basename( $b6_d ) );
		}
	}
	foreach ( [ 'a', 'b', 'c' ] as $b6_k ) {
		unset( $GLOBALS[ 'ysmcp03_b6_' . $b6_k ], $GLOBALS[ 'ysmcp03_b6_' . $b6_k . '_result' ] );
	}
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSContentModels::reset();
	// 快取表裡提到這幾個暫時模組的列（類別前綴、樣式 .css 檢查、模組掃描、識別字，會自己重建）：讀回鍵名再刪。
	// 只比對這輪的名字（ysmcp03-b6-mod／-two／-three、ysmcp03b6、ysmcp03u），不碰 DEV 測試外掛 ysmcp03-b6-res 的列。
	$b6_cache = YSCacheStore::table();
	$b6_likes = [];
	foreach ( [ 'ysmcp03-b6-mod', 'ysmcp03-b6-two', 'ysmcp03-b6-three', 'ysmcp03_b6_mod', 'ysmcp03_b6_two', 'ysmcp03_b6_three', 'ysmcp03b6', 'ysmcp03u' ] as $b6_word ) {
		$b6_likes[] = '%' . $wpdb->esc_like( $b6_word ) . '%';
	}
	$b6_where     = implode( ' OR ', array_fill( 0, count( $b6_likes ), 'cache_key LIKE %s OR cache_value LIKE %s' ) );
	$b6_args      = [];
	foreach ( $b6_likes as $b6_like ) {
		$b6_args[] = $b6_like;
		$b6_args[] = $b6_like;
	}
	$b6_cache_sql = $wpdb->prepare( "SELECT cache_key FROM {$b6_cache} WHERE {$b6_where}", $b6_args ); // phpcs:ignore WordPress.DB
	foreach ( (array) $wpdb->get_col( $b6_cache_sql ) as $b6_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b6_cache, [ 'cache_key' => (string) $b6_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b6_left_cache = count( (array) $wpdb->get_col( $b6_cache_sql ) ); // phpcs:ignore WordPress.DB
	$b6_opt_after  = (array) $wpdb->get_col( $b6_opt_sql ); // phpcs:ignore WordPress.DB
	$b6_left_dirs  = array_values( array_filter( [ $b6_a_dir, $b6_b_dir, $b6_c_dir ], static fn( string $d ): bool => file_exists( $d ) ) );
	$b6_check(
		'清理：暫時資料夾、快取表裡提到這輪模組名的列都刪乾淨；wp_options 名稱提到 ys_mcp／ysmcp03 的列跟測前一樣',
		[] === $b6_left_dirs && 0 === $b6_left_cache && $b6_opt_names === $b6_opt_after,
		'dirs=' . $b6_json( $b6_left_dirs ) . " cache={$b6_left_cache} options=" . $b6_json( [ array_values( array_diff( $b6_opt_after, $b6_opt_names ) ), array_values( array_diff( $b6_opt_names, $b6_opt_after ) ) ] )
	);
}

echo "\n合計：{$b6_pass} 通過，{$b6_fail} 失敗，{$b6_skip} 略過\n";
if ( $b6_fail > 0 ) {
	exit( 1 );
}
