<?php
/**
 * YS MCP 1.4.0 自我測試（W 線複審三項）：rest-request 內部 meta 鍵的巢狀上限與鍵名正規化、標記查詢只認正式鍵名、
 * 具名鎖拿不回來時全部放掉並照實說。
 *
 * 用法（DEV，要裝並啟用 WooCommerce）：wp eval-file <外掛目錄>/tests/selftest-140wt.php --user=<管理員>
 *
 * 涵蓋：
 * T1 internal_meta() 巢狀超過 10 層：拒收（不是放行）；10 層以內照常檢查。
 * T2 鍵名變形（全形、重音、組合附加符號、相容字元、數學字母、零寬字元、控制字元、結尾空白、大小寫）：
 *    資料庫比對時會等於 _ys_mcp_／_elementor_ 開頭的，一律拒收（有 intl 與模擬沒有 intl 都要擋）；一般鍵（含中文、全形的一般字）照收。
 *    另外用這個站 postmeta.meta_key 的實際定序核對：資料庫認為等於正式鍵名的變形都要拒收。
 * T3 商品匯入的 meta 查詢只認正式鍵名（BINARY meta_key）：大小寫或全形的變形 meta 不會被讀成標記、拿掉標記不會刪到它、
 *    clean() 不會挑到它；不會被當成匯入鍵、圖片來源雜湊；寫入退回只刪寫過的鍵名，變形鍵名的 meta 留著；
 *    原始碼裡標記、匯入鍵、圖片雜湊、退回、解除安裝的 meta_key 條件都帶 BINARY。
 * T4 具名鎖（模擬舊版資料庫：同一條連線拿新鎖會放掉前一把）：
 *    舊鎖拿不全（多把）或拿不回來（被別的連線拿走）：全部放掉、last_failure() 照實回 lost、refresh() 回 false；拿得回來的照舊（nesting）。
 *    背景匯入：那一列當失敗、訊息照實說；工作的鎖拿得回來就繼續下一列，拿不回來就停下、不再寫進度，下一段那一列的訊息照實說。
 *
 * 對外 HTTP 一律擋。自建資料一律 ysmcp03-140wt- 前綴，結束時讀回後刪除。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Import\YSImportImageFetcher;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Import\YSImportLock;
use YangSheep\MCP\Import\YSImportPartialMark;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportCsv;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileRunner;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportPartial;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportPlanner;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportWriter;

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . mb_substr( $why, 0, 1500 ) ) . PHP_EOL;
};
$t_code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : ( true === $r ? 'true' : ( is_array( $r ) ? 'array' : (string) $r ) );
$t_msg  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$t_js   = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! class_exists( 'WooCommerce' ) ) {
	echo "FAIL 要啟用 WooCommerce\n";
	exit( 1 );
}

global $wpdb;
$t_T       = 'ysmcp03-140wt-' . strtolower( wp_generate_password( 5, false, false ) );
$t_jobs0   = YSImportJobs::all_ids();
$t_atts    = [];
$t_metas   = [];
$t_filters = [];
$t_add     = static function ( string $hook, callable $fn, int $prio = 10, int $args = 1 ) use ( &$t_filters ): void {
	add_filter( $hook, $fn, $prio, $args );
	$t_filters[] = [ $hook, $fn, $prio ];
};
$t_http = static function ( $pre, $args, $url ) {
	unset( $args );
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	$mine = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	return ( '' !== $host && $host === $mine ) ? $pre : new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外連線：' . $host );
};
add_filter( 'pre_http_request', $t_http, PHP_INT_MAX, 3 );

$t_sku   = static fn( string $s ): string => $t_T . '-' . $s;
$t_pid   = static fn( string $s ): int => (int) wc_get_product_id_by_sku( $t_T . '-' . $s );
$t_errs  = static fn( $row ): string => is_array( $row ) ? implode( ' ', (array) ( $row['errors'] ?? [] ) ) : '';
$t_plain = static function ( string $sku ) use ( $t_T ): int {
	$p = new \WC_Product_Simple();
	$p->set_name( $t_T . ' 一般商品' );
	$p->set_sku( $sku );
	$p->set_status( 'draft' );
	return (int) $p->save();
};
$t_csv  = static function ( array $header, array $rows ): string {
	$fh = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	fputcsv( $fh, $header, ',', '"', '' );
	foreach ( $rows as $row ) {
		$line = [];
		foreach ( $header as $h ) {
			$line[] = (string) ( $row[ $h ] ?? '' );
		}
		fputcsv( $fh, $line, ',', '"', '' );
	}
	rewind( $fh );
	$out = (string) stream_get_contents( $fh );
	fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return $out;
};
$t_attach = static function ( string $name, string $content ) use ( &$t_atts, $t_T ): int {
	$up   = wp_upload_dir();
	$path = trailingslashit( (string) $up['path'] ) . $t_T . '-' . $name;
	file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	$id       = (int) wp_insert_attachment(
		[
			'post_title'     => $t_T . '-' . $name,
			'post_mime_type' => 'text/csv',
			'post_status'    => 'inherit',
		],
		$path
	);
	$t_atts[] = $id;
	return $id;
};
$t_file = static function ( array $in ) {
	YSWooImportCsv::forget();
	$d = YSWooImportFileTools::import_file( $in + [ 'dry_run' => true ] );
	if ( ! is_array( $d ) ) {
		return $d;
	}
	YSWooImportCsv::forget();
	return YSWooImportFileTools::import_file(
		$in + [
			'expected_rows' => (int) $d['total_rows'],
			'file_hash'     => (string) $d['file_hash'],
		]
	);
};
$t_finish = static function ( string $job ): ?array {
	for ( $i = 0; $i < 5; $i++ ) {
		$j = YSImportJobs::run_now( $job );
		if ( null === $j || '' !== (string) ( $j['finished'] ?? '' ) ) {
			return $j;
		}
		usleep( 300000 );
	}
	return YSImportJobs::get( $job );
};
$t_rows = static function ( string $job ): array {
	$g = YSWooImportFileTools::job_get(
		[
			'job_id' => $job,
			'only'   => 'all',
		]
	);
	return is_array( $g ) ? (array) ( $g['rows'] ?? [] ) : [];
};

// T4 用：模擬舊版資料庫與別的連線。拿任何匯入鎖（GET_LOCK）之前呼叫 $t_emu（null＝不模擬）。
$t_emu    = null;
$t_inside = false;
$t_query  = static function ( $q ) use ( &$t_emu, &$t_inside ) {
	if ( null === $t_emu || $t_inside || ! is_string( $q ) || ! preg_match( '/GET_LOCK\(\s*\'(' . preg_quote( YSImportLock::PREFIX, '/' ) . '[0-9a-f]+)\'/', $q, $m ) ) {
		return $q;
	}
	$t_inside = true;
	try {
		( $t_emu )( $m[1] );
	} finally {
		$t_inside = false;
	}
	return $q;
};
$t_add( 'query', $t_query, 10, 1 );
// 這個程序拿著的匯入鎖（資料庫裡的鎖名；測具用反射讀）。
$t_held = static function (): array {
	$r = new \ReflectionProperty( YSImportLock::class, 'held' );
	return array_keys( (array) $r->getValue() );
};
// 舊版資料庫：這條連線拿 $keep 之前，放掉它拿著的其他匯入鎖。
$t_drop = static function ( string $keep ) use ( $wpdb, $t_held ): array {
	$dropped = [];
	foreach ( $t_held() as $name ) {
		if ( $name !== $keep ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB
			$dropped[] = $name;
		}
	}
	return $dropped;
};
$t_who   = static fn( string $lock ): string => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB
$t_other = null;
$t_lockn = [];

$t_has = static fn( string $method ): bool => method_exists( YSImportLock::class, $method );

try {
	$p0 = $t_plain( $t_sku( 't0' ) );

	/* ───── T1 巢狀上限 ───── */
	$deep = [ 'meta_data' => [ [ 'key' => 'ysmcp03_note', 'value' => 'x' ] ] ];
	for ( $i = 0; $i < 12; $i++ ) {
		$deep = [ 'x' => $deep ];
	}
	$found = YSRestTools::internal_meta( $deep );
	$t_ok( '[T1] internal_meta()：巢狀超過 10 層回錯（不是回空字串放行）', '' !== $found, $t_js( $found ) );
	$v = YSRestTools::validate(
		[
			'method' => 'PUT',
			'path'   => '/wc/v3/products/' . $p0,
			'params' => $deep,
		]
	);
	$t_ok( '[T1] rest-request：params 巢狀超過 10 層拒收', is_wp_error( $v ) && 'ys_mcp_rest_too_deep' === $v->get_error_code(), $t_msg( $v ) );
	$mid = [ 'meta_data' => [ [ 'key' => '_ys_mcp_import_partial', 'value' => 'x' ] ] ];
	for ( $i = 0; $i < 8; $i++ ) {
		$mid = [ 'x' => $mid ];
	}
	$ok_mid = [ 'meta_data' => [ [ 'key' => 'ysmcp03_note', 'value' => 'x' ] ] ];
	for ( $i = 0; $i < 8; $i++ ) {
		$ok_mid = [ 'x' => $ok_mid ];
	}
	$t_ok( '[T1] 10 層以內照常檢查：內部鍵擋、一般鍵照收', '_ys_mcp_import_partial' === YSRestTools::internal_meta( $mid ) && '' === YSRestTools::internal_meta( $ok_mid ), $t_js( [ YSRestTools::internal_meta( $mid ), YSRestTools::internal_meta( $ok_mid ) ] ) );

	/* ───── T2 鍵名變形 ───── */
	$ys_vars = [
		'大小寫'             => '_YS_MCP_IMPORT_PARTIAL',
		'全形 y'             => "_\u{FF59}s_mcp_import_partial",
		'全形 ys mcp'        => "_\u{FF59}\u{FF53}_\u{FF4D}\u{FF43}\u{FF50}_import_partial",
		'全形底線'           => "\u{FF3F}ys\u{FF3F}mcp\u{FF3F}import_partial",
		'重音 ý'             => "_\u{00FD}s_mcp_import_partial",
		'組合重音'           => "_y\u{0301}s_mcp_import_partial",
		'圈字 ⓨ'             => "_\u{24E8}s_mcp_import_partial",
		'數學粗體 y'         => "_\u{1D432}s_mcp_import_partial",
		'零寬空白'           => "_ys\u{200B}_mcp_import_partial",
		'控制字元'           => "_ys\x07_mcp_import_partial",
		'結尾空白'           => '_ys_mcp_import_partial ',
	];
	$el_vars = [
		'大小寫'             => '_ELEMENTOR_DATA',
		'全形 e'             => "_\u{FF45}lementor_data",
		'重音 é'             => "_\u{00E9}l\u{00E9}mentor_data",
		'數學粗體 e'         => "_\u{1D41E}lementor_data",
		'零寬連接'           => "_elementor\u{200D}_data",
		'控制字元'           => "_elem\x01entor_data",
	];
	$benign = [ 'ysmcp03_note', '顏色', '商品的額外說明文字很長很長很長', 'x_ys_mcp_', 'ys_mcp_x', '_elementor', '備註_note', "\u{FF53}\u{FF49}\u{FF5A}\u{FF45}", '_ys_mcpx' ];
	$rej    = static fn( string $k, string $prefix ): bool => '' !== YSRestTools::internal_meta( [ 'meta_data' => [ [ 'key' => $k, 'value' => 'x' ] ] ], 0, $prefix );
	$miss   = [];
	foreach ( $ys_vars as $label => $k ) {
		if ( ! $rej( $k, '_ys_mcp_' ) ) {
			$miss[] = $label;
		}
	}
	$t_ok( '[T2] _ys_mcp_ 的變形（全形、重音、相容字元、數學字母、零寬、控制字元、結尾空白）都拒收', [] === $miss, implode( '、', $miss ) );
	$miss = [];
	foreach ( $el_vars as $label => $k ) {
		if ( ! $rej( $k, '_elementor_' ) ) {
			$miss[] = $label;
		}
	}
	$t_ok( '[T2] _elementor_ 走同一個正規化：變形都拒收', [] === $miss, implode( '、', $miss ) );
	$wrong = [];
	foreach ( $benign as $k ) {
		if ( $rej( $k, '_ys_mcp_' ) || $rej( $k, '_elementor_' ) ) {
			$wrong[] = $k;
		}
	}
	$t_ok( '[T2] 一般鍵（含中文、全形的一般字）照收', [] === $wrong, $t_js( $wrong ) );
	$where = [
		'meta 物件'  => [ 'meta' => [ "_\u{FF59}s_mcp_import_key" => 'x' ] ],
		'meta_key'   => [ 'meta_key' => "_ys\u{200B}_mcp_import_key" ],
		'巢狀項目'   => [ 'line_items' => [ [ 'meta_data' => [ [ 'key' => "_\u{00FD}s_mcp_x" ] ] ] ] ],
	];
	$miss = [];
	foreach ( $where as $label => $params ) {
		if ( '' === YSRestTools::internal_meta( $params ) ) {
			$miss[] = $label;
		}
	}
	$t_ok( '[T2] meta 物件的鍵、meta_key、巢狀 meta_data 都正規化後再比', [] === $miss, implode( '、', $miss ) );
	$v1 = YSRestTools::validate(
		[
			'method' => 'PUT',
			'path'   => '/wc/v3/products/' . $p0,
			'params' => [ 'meta_data' => [ [ 'key' => "_\u{FF59}s_mcp_import_partial", 'value' => 'x' ] ] ],
		]
	);
	$v2 = YSRestTools::validate(
		[
			'method' => 'PUT',
			'path'   => '/wc/v3/products/' . $p0,
			'params' => [ 'meta_data' => [ [ 'key' => "_\u{FF45}lementor_data", 'value' => '[]' ] ] ],
		]
	);
	$t_ok( '[T2] rest-request：全形變形的 _ys_mcp_／_elementor_ 鍵拒收', 'ys_mcp_rest_internal_meta' === $t_code( $v1 ) && 'ys_mcp_meta_builder_owned' === $t_code( $v2 ), $t_msg( $v1 ) . '｜' . $t_msg( $v2 ) );
	// 模擬沒有 intl（Normalizer）：寧嚴（去掉非 ASCII 後含 ys 與 mcp，或去掉一兩個字就是前綴的，也拒收）。
	if ( method_exists( YSRestTools::class, 'meta_key_hits' ) ) {
		$miss = [];
		foreach ( $ys_vars as $label => $k ) {
			if ( ! YSRestTools::meta_key_hits( $k, '_ys_mcp_', false ) ) {
				$miss[] = 'ys:' . $label;
			}
		}
		foreach ( $el_vars as $label => $k ) {
			if ( ! YSRestTools::meta_key_hits( $k, '_elementor_', false ) ) {
				$miss[] = 'el:' . $label;
			}
		}
		$wrong = array_values( array_filter( $benign, static fn( string $k ): bool => YSRestTools::meta_key_hits( $k, '_ys_mcp_', false ) || YSRestTools::meta_key_hits( $k, '_elementor_', false ) ) );
		$t_ok( '[T2] 沒有 intl 時：變形一樣拒收、一般鍵照收', [] === $miss && [] === $wrong, implode( '、', $miss ) . ' ' . $t_js( $wrong ) );
	} else {
		$t_ok( '[T2] 沒有 intl 時：變形一樣拒收（要有 YSRestTools::meta_key_hits()）', false, '沒有 meta_key_hits()' );
	}
	// 用這個站的實際定序核對：資料庫認為等於正式鍵名的變形，都要拒收。
	$coll  = (string) ( $wpdb->get_row( "SHOW FULL COLUMNS FROM {$wpdb->postmeta} LIKE 'meta_key'", ARRAY_A )['Collation'] ?? '' ); // phpcs:ignore WordPress.DB
	$extra = [
		'軟連字號' => "_ys\u{00AD}_mcp_import_partial",
		'前置空白' => ' _ys_mcp_import_partial',
		'西里爾 у' => "_\u{0443}s_mcp_import_partial",
		'全形空白' => "_ys_mcp_import_partial\u{3000}",
	];
	$equal = 0;
	$leak  = [];
	if ( '' !== $coll && preg_match( '/^[a-z0-9_]+$/', $coll ) ) {
		foreach ( array_merge( $ys_vars, $extra ) as $label => $k ) {
			$eq = (string) $wpdb->get_var( $wpdb->prepare( "SELECT CONVERT(%s USING utf8mb4) COLLATE {$coll} = CONVERT(%s USING utf8mb4) COLLATE {$coll}", $k, '_ys_mcp_import_partial' ) ); // phpcs:ignore WordPress.DB
			if ( '1' === $eq ) {
				++$equal;
				if ( ! $rej( $k, '_ys_mcp_' ) ) {
					$leak[] = $label;
				}
			}
		}
		$t_ok( "[T2] 資料庫定序 {$coll} 認為等於 _ys_mcp_import_partial 的變形（{$equal} 個）都拒收", [] === $leak && $equal > 0, implode( '、', $leak ) );
	} else {
		$t_ok( '[T2] 讀得到 postmeta.meta_key 的定序', false, $coll );
	}

	/* ───── T3 標記只認正式鍵名 ───── */
	$p3   = $t_plain( $t_sku( 't3' ) );
	$fake = 'ysmcp03wt' . strtolower( wp_generate_password( 6, false, false ) );
	$val  = YSImportPartialMark::VERSION . '|' . $fake . '|7|' . time() . '|' . str_repeat( 'a', 32 );
	$look = [ '_YS_MCP_IMPORT_PARTIAL', "_\u{FF59}s_mcp_import_partial" ];
	foreach ( $look as $k ) {
		$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $p3, 'meta_key' => $k, 'meta_value' => $val ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
		$t_metas[] = (int) $wpdb->insert_id;
	}
	wp_cache_delete( $p3, 'post_meta' );
	$t_look = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND ( BINARY meta_key = %s OR BINARY meta_key = %s )", $p3, $look[0], $look[1] ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[T3] 準備：變形鍵名的 meta 兩筆寫進去了', 2 === $t_look(), (string) $t_look() );
	$t_ok( '[T3] value_of()：變形鍵名不會被讀成標記', '' === YSImportPartialMark::value_of( $p3 ) && ! YSWooImportPartial::marked( $p3 ), YSImportPartialMark::value_of( $p3 ) );
	YSImportPartialMark::remove( $p3 );
	$t_ok( '[T3] remove()：只刪正式鍵名，變形鍵名的 meta 留著', 2 === $t_look(), (string) $t_look() );
	$cl = YSWooImportPartial::clean( $fake );
	$t_ok( '[T3] clean()：不會挑到變形鍵名的 meta（不拿掉、不動商品）', 2 === $t_look() && [] === $cl['kept'] && [] === $cl['trashed'] && 'draft' === get_post_status( $p3 ), $t_js( $cl ) . ' left=' . $t_look() );
	// 匯入鍵：變形鍵名不會被當成匯入鍵（不會把這一列對到別的商品）。
	$p3k = $t_plain( $t_sku( 't3k' ) );
	$kv  = $t_T . '-key';
	foreach ( [ '_YS_MCP_IMPORT_KEY', "_\u{FF59}s_mcp_import_key" ] as $k ) {
		$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $p3k, 'meta_key' => $k, 'meta_value' => $kv ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
		$t_metas[] = (int) $wpdb->insert_id;
	}
	$by_look = YSWooImportPlanner::ids_by_import_key( $kv );
	$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $p3k, 'meta_key' => YSWooImportPlanner::META_IMPORT_KEY, 'meta_value' => $kv ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
	$t_metas[] = (int) $wpdb->insert_id;
	$by_real   = YSWooImportPlanner::ids_by_import_key( $kv );
	$t_ok( '[T3] 匯入鍵：變形鍵名不會被當成匯入鍵；正式鍵名照常找得到', [] === $by_look && [ $p3k ] === $by_real, $t_js( [ $by_look, $by_real ] ) );
	// 圖片來源雜湊：變形鍵名不會被當成「同網址下載過」。
	$url = 'https://example.invalid/' . $t_T . '.png';
	$img = (int) wp_insert_attachment(
		[
			'post_title'     => $t_T . '-img',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
		],
		$t_T . '-img.png'
	);
	$t_atts[] = $img;
	foreach ( [ '_YS_MCP_IMAGE_SOURCE_HASH', "_\u{FF59}s_mcp_image_source_hash" ] as $k ) {
		$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $img, 'meta_key' => $k, 'meta_value' => YSImportImageFetcher::hash( $url ) ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
		$t_metas[] = (int) $wpdb->insert_id;
	}
	$f_look = YSImportImageFetcher::find_existing( $url );
	$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $img, 'meta_key' => YSImportImageFetcher::META_HASH, 'meta_value' => YSImportImageFetcher::hash( $url ) ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
	$t_metas[] = (int) $wpdb->insert_id;
	$f_real    = YSImportImageFetcher::find_existing( $url );
	$t_ok( '[T3] 圖片來源雜湊：變形鍵名不會被當成下載過；正式鍵名照常認得', $img > 0 && 0 === $f_look && $img === $f_real, $t_js( [ $img, $f_look, $f_real ] ) );
	// 寫入失敗退回（restore）：只刪寫過的那個鍵名，變形鍵名的 meta 留著。
	$p3r = $t_plain( $t_sku( 't3r' ) );
	$rk  = '_ysmcp03_wt_x';
	$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $p3r, 'meta_key' => $rk, 'meta_value' => 'old' ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
	$rid       = (int) $wpdb->insert_id;
	$t_metas[] = $rid;
	$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $p3r, 'meta_key' => strtoupper( $rk ), 'meta_value' => 'other' ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
	$t_metas[] = (int) $wpdb->insert_id;
	$snap      = YSWooImportWriter::snapshot( $p3r );
	$wpdb->update( $wpdb->postmeta, [ 'meta_value' => 'new' ], [ 'meta_id' => $rid ] ); // phpcs:ignore WordPress.DB
	YSWooImportWriter::restore( $p3r, $snap, [ 'meta' => [ $rk => true ] ] );
	$r_real = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND BINARY meta_key = %s", $p3r, $rk ) ); // phpcs:ignore WordPress.DB
	$r_look = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND BINARY meta_key = %s", $p3r, strtoupper( $rk ) ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[T3] 寫入退回：寫過的鍵名寫回原值，變形鍵名的 meta 留著', 'old' === $r_real && 'other' === $r_look, $t_js( [ $r_real, $r_look ] ) );

	$src  = static fn( string $rel ): string => (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$bad  = [];
	$scan = [
		'src/Import/YSImportPartialMark.php',
		'src/Import/YSImportUninstall.php',
		'src/Import/YSImportImageFetcher.php',
		'src/Tools/WooCommerce/Import/YSWooImportPartial.php',
		'src/Tools/WooCommerce/Import/YSWooImportPlanner.php',
		'src/Tools/WooCommerce/Import/YSWooImportWriter.php',
	];
	foreach ( $scan as $rel ) {
		$code = $src( $rel );
		foreach ( explode( "\n", $code ) as $n => $line ) {
			if ( false !== strpos( $line, 'postmeta' ) && preg_match( '/\bmeta_key\s*=\s*%s/', $line ) && preg_match( '/\b(SELECT|DELETE|UPDATE)\b/', $line ) && ! preg_match( '/BINARY\s+(\w+\.)?meta_key\s*=\s*%s/', $line ) ) {
				$bad[] = basename( $rel ) . ':' . ( $n + 1 );
			}
		}
		if ( preg_match( '/\$wpdb->(delete|update)\(\s*\$wpdb->postmeta,[^;]*meta_key/', $code ) ) {
			$bad[] = basename( $rel ) . '：$wpdb->delete／update 用 meta_key 當條件（不分大小寫）';
		}
	}
	$t_ok( '[T3] 原始碼：標記、匯入鍵、圖片雜湊、退回、解除安裝的 meta_key 條件都帶 BINARY', [] === $bad, implode( '、', $bad ) );

	/* ───── T4 具名鎖拿不回來 ───── */
	$t_other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$me      = (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ); // phpcs:ignore WordPress.DB
	$oc      = (string) $t_other->get_var( 'SELECT CONNECTION_ID()' );
	$t_ok( '[T4] 準備：另一條資料庫連線', '' !== $oc && $oc !== $me, "me={$me} other={$oc}" );
	$nm = static fn( string $s ): string => 'ysmcp03wt-' . $s . '-' . $t_T;
	foreach ( [ 'a', 'b', 'c' ] as $s ) {
		$t_lockn[] = YSImportLock::lock_name( $nm( $s ) );
	}
	[ $la, $lb, $lc ] = $t_lockn;

	// L1：拿著兩把，舊版資料庫拿第三把放掉前面的；拿回來時又一把放一把（只剩最後一把）＝拿不全。
	YSImportLock::reset_nesting();
	$a     = YSImportLock::acquire( $nm( 'a' ) );
	$b     = YSImportLock::acquire( $nm( 'b' ) );
	$t_emu = static function ( string $x ) use ( $t_drop ): void {
		$t_drop( $x );
	};
	$c     = YSImportLock::acquire( $nm( 'c' ) );
	$t_emu = null;
	$why   = $t_has( 'last_failure' ) ? YSImportLock::last_failure() : '(沒有 last_failure())';
	$t_ok(
		'[T4] 拿著兩把、舊版資料庫拿不全：新鎖不給、舊的全部放掉（refresh 都回 false）、last_failure()＝lost',
		'' !== $a && '' !== $b && '' === $c && 'lost' === $why && ! YSImportLock::refresh( $nm( 'a' ), $a ) && ! YSImportLock::refresh( $nm( 'b' ), $b ) && '' === $t_who( $la ) . $t_who( $lb ) . $t_who( $lc ) && [] === $t_held(),
		"why={$why} a=" . $t_who( $la ) . ' b=' . $t_who( $lb ) . ' c=' . $t_who( $lc ) . ' held=' . count( $t_held() )
	);
	YSImportLock::release( $nm( 'a' ), $a );
	YSImportLock::release( $nm( 'b' ), $b );

	// L2：拿著一把，舊版資料庫放掉它的瞬間被別的連線拿走＝拿不回來。
	YSImportLock::reset_nesting();
	$a     = YSImportLock::acquire( $nm( 'a' ) );
	$t_emu = static function ( string $x ) use ( $t_drop, $lc, $t_other ): void {
		if ( $x === $lc ) {
			foreach ( $t_drop( $x ) as $name ) {
				$t_other->get_var( $t_other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
			}
		}
	};
	$c     = YSImportLock::acquire( $nm( 'c' ) );
	$t_emu = null;
	$why   = $t_has( 'last_failure' ) ? YSImportLock::last_failure() : '(沒有 last_failure())';
	$t_ok(
		'[T4] 拿著一把、被別的連線拿走（拿不回來）：新鎖不給、舊的當成沒拿著（refresh 回 false）、last_failure()＝lost',
		'' !== $a && '' === $c && 'lost' === $why && ! YSImportLock::refresh( $nm( 'a' ), $a ) && $oc === $t_who( $la ) && '' === $t_who( $lc ) && [] === $t_held(),
		"why={$why} a=" . $t_who( $la ) . ' c=' . $t_who( $lc ) . ' held=' . count( $t_held() )
	);
	$t_other->get_var( $t_other->prepare( 'SELECT RELEASE_LOCK(%s)', $la ) );
	YSImportLock::release( $nm( 'a' ), $a );

	// L3：拿著一把、拿得回來：照舊（不給新鎖、舊的還拿著），last_failure()＝nesting。
	YSImportLock::reset_nesting();
	$a     = YSImportLock::acquire( $nm( 'a' ) );
	$t_emu = static function ( string $x ) use ( $t_drop, $lc ): void {
		if ( $x === $lc ) {
			$t_drop( $x );
		}
	};
	$c     = YSImportLock::acquire( $nm( 'c' ) );
	$t_emu = null;
	$why   = $t_has( 'last_failure' ) ? YSImportLock::last_failure() : '(沒有 last_failure())';
	$t_ok(
		'[T4] 拿著一把、拿得回來：新鎖不給、舊的還是這條連線的、last_failure()＝nesting',
		'' !== $a && '' === $c && 'nesting' === $why && YSImportLock::refresh( $nm( 'a' ), $a ) && $me === $t_who( $la ) && '' === $t_who( $lc ),
		"why={$why} a=" . $t_who( $la )
	);
	YSImportLock::release( $nm( 'a' ), $a );
	YSImportLock::reset_nesting();

	// 背景匯入用的兩列檔案。
	$map      = [
		'sku'   => 'sku',
		'name'  => 'name',
		'price' => 'regular_price',
	];
	$part_of  = static function ( string $job, int $line ): string {
		$m = new \ReflectionMethod( YSWooImportPartial::class, 'lock_name' );
		return YSImportLock::lock_name( (string) $m->invoke( null, YSWooImportPartial::job_tag( $job, $line ) ) );
	};
	$make_job = static function ( string $a, string $b ) use ( $t_attach, $t_csv, $t_file, $t_sku, $t_T, $map ): array {
		$att = $t_attach(
			$a . '.csv',
			$t_csv(
				[ 'sku', 'name', 'price' ],
				[
					[ 'sku' => $t_sku( $a ), 'name' => $t_T . ' ' . $a, 'price' => '1' ],
					[ 'sku' => $t_sku( $b ), 'name' => $t_T . ' ' . $b, 'price' => '2' ],
				]
			)
		);
		$x   = $t_file( [ 'attachment_id' => $att, 'format' => 'custom', 'mapping' => $map ] );
		$job = is_array( $x ) ? (string) $x['job_id'] : '';
		$c0  = '' !== $job ? (array) YSImportJobs::part( $job, 'c0' ) : [];
		return [ $job, (int) ( $c0[0]['line'] ?? 0 ), $x ];
	};

	// L4：背景匯入第一列拿列鎖時，舊版資料庫放掉工作的鎖、被別的連線拿走；那一列失敗（照實說），之後工作的鎖拿得回來就繼續。
	[ $job4, $line4, $x4 ] = $make_job( 't4a', 't4b' );
	if ( '' !== $job4 ) {
		$run4  = YSImportLock::lock_name( 'run_' . $job4 );
		$part4 = $part_of( $job4, $line4 );
		array_push( $t_lockn, $run4, $part4 );
		$st    = [
			'step' => 0,
			'gets' => 0,
		];
		$t_emu = static function ( string $x ) use ( &$st, $t_drop, $t_other, $run4, $part4 ): void {
			if ( 0 === $st['step'] && $x === $part4 ) {
				foreach ( $t_drop( $x ) as $name ) {
					$t_other->get_var( $t_other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
				}
				$st['step'] = 1;
				return;
			}
			if ( 1 === $st['step'] && $x === $run4 ) {
				++$st['gets'];
				if ( 2 === $st['gets'] ) {
					// 第 1 次是拿鎖時順手拿回（拿不到）；第 2 次是背景工作自己再拿：這時別的連線已經放掉。
					$t_other->get_var( $t_other->prepare( 'SELECT RELEASE_LOCK(%s)', $run4 ) );
					$st['step'] = 2;
				}
			}
		};
		$j4    = $t_finish( $job4 );
		$t_emu = null;
		$rr    = $t_rows( $job4 );
		$e0    = $t_errs( $rr[0] ?? [] );
		$t_ok(
			'[T4] 背景匯入：那一列當失敗、訊息照實說（先前拿著的鎖拿不回來、全部放掉、沒有寫入），沒建出商品',
			1 <= $st['step'] && 'failed' === ( $rr[0]['action'] ?? '' ) && false !== strpos( $e0, '拿不回來' ) && false !== strpos( $e0, '全部放掉' ) && 0 === $t_pid( 't4a' ),
			'step=' . $st['step'] . ' ' . $e0
		);
		$t_ok(
			'[T4] 背景匯入：工作的鎖拿得回來就繼續，下一列照常寫入、工作做完、鎖都放掉',
			2 === $st['step'] && 'created' === ( $rr[1]['action'] ?? '' ) && $t_pid( 't4b' ) > 0 && is_array( $j4 ) && '' !== (string) ( $j4['finished'] ?? '' ) && '' === $t_who( $run4 ) . $t_who( $part4 ),
			'step=' . $st['step'] . ' row2=' . $t_js( $rr[1] ?? null ) . ' run=' . $t_who( $run4 )
		);
	} else {
		$t_ok( '[T4] 建立背景匯入工作', false, $t_msg( $x4 ) );
	}

	// L5：同上，但工作的鎖一直被別的連線拿著：這一段停下、不再寫進度；下一段那一列的訊息照實說（不說成逾時）。
	[ $job5, $line5, $x5 ] = $make_job( 't5a', 't5b' );
	if ( '' !== $job5 ) {
		$run5  = YSImportLock::lock_name( 'run_' . $job5 );
		$part5 = $part_of( $job5, $line5 );
		array_push( $t_lockn, $run5, $part5 );
		$st5   = 0;
		$t_emu = static function ( string $x ) use ( &$st5, $t_drop, $t_other, $part5 ): void {
			if ( 0 === $st5 && $x === $part5 ) {
				foreach ( $t_drop( $x ) as $name ) {
					$t_other->get_var( $t_other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
				}
				$st5 = 1;
			}
		};
		$more  = YSWooImportFileRunner::run( $job5 );
		$t_emu = null;
		$w5    = YSImportJobs::part( $job5, 'w' );
		$s5    = YSImportJobs::part( $job5, 's' );
		$t_ok(
			'[T4] 背景匯入：工作的鎖被別的連線拿走、拿不回來：這一段停在那一列，不再寫進度、不寫下一列',
			1 === $st5 && false === $more && is_array( $w5 ) && 0 === ( $w5['inflight'] ?? null ) && [] === (array) ( $w5['done'] ?? [] ) && 0 === (int) ( $s5['cursor'] ?? -1 ) && 0 === $t_pid( 't5a' ) && 0 === $t_pid( 't5b' ) && $oc === $t_who( $run5 ),
			'st=' . $st5 . ' more=' . var_export( $more, true ) . ' w=' . $t_js( $w5 ) . ' cursor=' . $t_js( $s5['cursor'] ?? null ) . ' run=' . $t_who( $run5 )
		);
		$t_other->get_var( $t_other->prepare( 'SELECT RELEASE_LOCK(%s)', $run5 ) );
		$t_finish( $job5 );
		$rr = $t_rows( $job5 );
		$e0 = $t_errs( $rr[0] ?? [] );
		$t_ok(
			'[T4] 下一段：那一列標失敗、訊息照實說（鎖被別的程序拿走、當時的結果），不說成逾時；下一列照常寫入',
			'failed' === ( $rr[0]['action'] ?? '' ) && false !== strpos( $e0, '別的程序拿走' ) && false !== strpos( $e0, '拿不回來' ) && false === strpos( $e0, '逾時' ) && 'created' === ( $rr[1]['action'] ?? '' ) && 0 === $t_pid( 't5a' ),
			$e0 . ' ｜row2=' . $t_js( $rr[1] ?? null )
		);
	} else {
		$t_ok( '[T4] 建立背景匯入工作', false, $t_msg( $x5 ) );
	}
} catch ( \Throwable $e ) {
	$t_ok( '[例外] ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	/* ───── 清理 ───── */
	$t_emu = null;
	foreach ( $t_filters as $f ) {
		remove_filter( $f[0], $f[1], $f[2] );
	}
	if ( $t_other instanceof \wpdb ) {
		foreach ( $t_lockn as $ln ) {
			$t_other->get_var( $t_other->prepare( 'SELECT RELEASE_LOCK(%s)', $ln ) );
		}
		$t_other->get_var( 'SELECT RELEASE_ALL_LOCKS()' );
		$t_other->close();
	}
	foreach ( $t_lockn as $ln ) {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $ln ) ); // phpcs:ignore WordPress.DB
	}
	if ( method_exists( YSImportLock::class, 'reset_nesting' ) ) {
		YSImportLock::reset_nesting();
	}
	foreach ( $t_metas as $mid ) {
		$wpdb->delete( $wpdb->postmeta, [ 'meta_id' => $mid ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	$left_m = 0;
	foreach ( $t_metas as $mid ) {
		$left_m += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_id = %d", $mid ) ); // phpcs:ignore WordPress.DB
	}
	$t_ok( '[清理] 測具寫的變形鍵名 meta 都刪掉', 0 === $left_m, 'left=' . $left_m );
	foreach ( array_diff( YSImportJobs::all_ids(), $t_jobs0 ) as $jid ) {
		YSImportJobs::unschedule( $jid );
		YSImportJobs::delete( $jid );
	}
	$t_ok( '[清理] 測具建的匯入工作都刪掉', [] === array_diff( YSImportJobs::all_ids(), $t_jobs0 ) );
	$like = '%' . $wpdb->esc_like( $t_T ) . '%';
	$pids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_title LIKE %s UNION SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s", $like, $like ) ); // phpcs:ignore WordPress.DB
	foreach ( array_map( 'intval', (array) $pids ) as $pid ) {
		$post = get_post( $pid );
		if ( ! $post || ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
			continue;
		}
		if ( false === strpos( (string) $post->post_title, $t_T ) && false === strpos( (string) get_post_meta( $pid, '_sku', true ), $t_T ) ) {
			continue;
		}
		foreach ( get_children( [ 'post_parent' => $pid, 'post_type' => 'product_variation', 'fields' => 'ids', 'post_status' => 'any' ] ) as $cid ) {
			wp_delete_post( (int) $cid, true );
		}
		$prod = wc_get_product( $pid );
		if ( $prod ) {
			$prod->delete( true );
		}
		if ( get_post( $pid ) ) {
			wp_delete_post( $pid, true );
		}
	}
	$left_p = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('product','product_variation') AND post_title LIKE %s", $like ) ) // phpcs:ignore WordPress.DB
		+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s", $like ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] 測具建的商品都刪掉（含垃圾桶）', 0 === $left_p, 'left=' . $left_p );
	foreach ( array_unique( $t_atts ) as $aid ) {
		if ( $aid > 0 && 'attachment' === get_post_type( $aid ) ) {
			wp_delete_attachment( (int) $aid, true );
		}
	}
	$left_a = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ( post_title LIKE %s OR guid LIKE %s )", $like, $like ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] 測具的附件都刪掉', 0 === $left_a, 'left=' . $left_a );
	$busy = [];
	foreach ( $t_lockn as $ln ) {
		if ( '' !== $t_who( $ln ) ) {
			$busy[] = $ln;
		}
	}
	$t_ok( '[清理] 測具用的具名鎖都放掉', [] === $busy, implode( '、', $busy ) );
	remove_filter( 'pre_http_request', $t_http, PHP_INT_MAX );
	echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
	if ( $t_fail > 0 ) {
		exit( 1 );
	}
}
