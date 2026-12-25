<?php
/**
 * YS MCP 1.4.0 自我測試（W 線發版前審查）：半成品標記不能被拿來刪商品、具名鎖巢狀、中斷訊息、解除安裝。
 *
 * 用法（DEV，要裝並啟用 WooCommerce）：wp eval-file <外掛目錄>/tests/selftest-140ws.php --user=<管理員>
 *
 * 涵蓋：
 * W1 標記＝工作＋行號＋建立時間＋簽章（wp_hash）；clean() 只清：格式與簽章對、工作存在而且認領紀錄列了它、建立時間一致、
 *    標記之後沒被改過；通過的移到垃圾桶（不永久刪除），其他的只拿掉標記、商品留著。規劃也只把能清的當成不存在。
 *    寫入流程留下的標記本身是有效的（同步匯入、變體）；寫完、退回都不留標記、認領紀錄與同步匯入的工作紀錄。
 *    rest-request 的請求內容擋 _ys_mcp_ 開頭的 meta 鍵（meta、meta_data，任何深度，不分大小寫）。
 * W2 具名鎖：同一條連線拿多把，拿完核對每一把都還是這條連線的（IS_USED_LOCK＝CONNECTION_ID）；舊版資料庫會放掉前一把，
 *    要偵測出來、不拿；README 寫明版本。
 * W4 背景工作中斷的那一列：訊息照實說（有清才說清了哪幾個）。
 * W6 解除安裝：刪標記前先把有效標記的半成品移到垃圾桶，無效標記的商品留著。
 *
 * 對外 HTTP 一律擋。自建資料一律 ysmcp03-140ws- 前綴，結束時讀回後刪除。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Fields\YSFieldProvider;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Import\YSImportLock;
use YangSheep\MCP\Import\YSImportPartialMark;
use YangSheep\MCP\Import\YSImportUninstall;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportCsv;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileRunner;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportPartial;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools;

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . mb_substr( $why, 0, 1500 ) ) . PHP_EOL;
};
$t_skipf = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo 'SKIP ' . $label . ' — ' . $why . PHP_EOL;
};
$t_code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : ( true === $r ? 'true' : ( is_array( $r ) ? 'array' : (string) $r ) );
$t_msg  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! class_exists( 'WooCommerce' ) ) {
	echo "FAIL 要啟用 WooCommerce\n";
	exit( 1 );
}
if ( ! class_exists( YSImportPartialMark::class ) ) {
	echo "FAIL 外掛沒有 YSImportPartialMark（標記簽章）\n";
	exit( 1 );
}

global $wpdb;
$t_admin   = get_current_user_id();
$t_T       = 'ysmcp03-140ws-' . strtolower( wp_generate_password( 5, false, false ) );
$t_jobs0   = YSImportJobs::all_ids();
$t_marks0  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", YSImportPartialMark::META ) ); // phpcs:ignore WordPress.DB
$t_atts    = [];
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
$t_add( 'pre_http_request', $t_http, PHP_INT_MAX, 3 );

$t_sku   = static fn( string $s ): string => $t_T . '-' . $s;
$t_pid   = static fn( string $s ): int => (int) wc_get_product_id_by_sku( $t_T . '-' . $s );
$t_imp   = static function ( array $rows, array $opts = [] ) {
	YSWooImportTools::forget();
	return YSWooImportTools::import( [ 'rows' => $rows ] + $opts );
};
$t_prev  = static function ( array $rows, array $opts = [] ) {
	YSWooImportTools::forget();
	return YSWooImportTools::preview_tool( [ 'rows' => $rows ] + $opts );
};
$t_errs  = static fn( $row ): string => is_array( $row ) ? implode( ' ', (array) ( $row['errors'] ?? [] ) ) : '';
$t_warn  = static fn( $row ): string => is_array( $row ) ? implode( ' ', (array) ( $row['warnings'] ?? [] ) ) : '';
$t_mark  = static fn( int $id ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $id, YSImportPartialMark::META ) ); // phpcs:ignore WordPress.DB
$t_claims = static fn( string $job ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSImportJobs::table() . " WHERE job_id = %s AND part LIKE 'm%%'", $job ) ); // phpcs:ignore WordPress.DB
$t_plain = static function ( string $sku, string $status = 'draft' ) use ( $t_T ): int {
	$p = new \WC_Product_Simple();
	$p->set_name( $t_T . ' 一般商品' );
	$p->set_sku( $sku );
	$p->set_status( $status );
	return (int) $p->save();
};
// 照寫入流程做一個「中斷留下的半成品」：標記（stamp）→ 存檔 → 認領（claim）。
$t_half = static function ( string $sku, string $job, int $line, bool $claim = true ) use ( $t_T ): int {
	$tag = YSWooImportPartial::job_tag( $job, $line );
	$p   = new \WC_Product_Simple();
	$p->set_name( $t_T . ' 半成品' );
	$p->set_sku( $sku );
	$p->set_status( 'draft' );
	YSWooImportPartial::stamp( $p, $tag );
	$id = (int) $p->save();
	if ( $claim ) {
		YSWooImportPartial::claim( $tag, [ $id ] );
	}
	return $id;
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

// 測試用的欄位提供者：ysmcp03_140ws_cost；值是 boom 時先跑 $on_boom（寫入中、商品已存、鎖還拿著）再寫入失敗。
$t_provider = new class() implements YSFieldProvider {
	/** @var callable|null */
	public static $on_boom = null;
	public function id(): string {
		return 'ysmcp03ws';
	}
	public function supports( string $object_type, string $subtype ): bool {
		return 'post' === $object_type && in_array( $subtype, [ 'product', 'product_variation' ], true );
	}
	public function fields( string $object_type, string $subtype, $object_id = 0 ): array {
		return [
			[
				'name'     => 'ysmcp03_140ws_cost',
				'label'    => '測試',
				'type'     => 'text',
				'writable' => true,
				'storage'  => [
					'kind' => 'meta',
					'key'  => '_ysmcp03_140ws_cost',
				],
			],
		];
	}
	public function read( string $object_type, string $subtype, $object_id, array $names, array $opts ): array {
		return [ 'ysmcp03_140ws_cost' => (string) get_post_meta( (int) $object_id, '_ysmcp03_140ws_cost', true ) ];
	}
	public function prepare( string $object_type, string $subtype, $object_id, array $values, array $ctx ): array {
		return [
			'prepared' => [ 'ysmcp03_140ws_cost' => (string) ( $values['ysmcp03_140ws_cost'] ?? '' ) ],
			'errors'   => [],
			'warnings' => [],
		];
	}
	public function write( string $object_type, string $subtype, $object_id, array $prepared ) {
		if ( 'boom' === ( $prepared['ysmcp03_140ws_cost'] ?? '' ) ) {
			if ( is_callable( self::$on_boom ) ) {
				call_user_func( self::$on_boom, (int) $object_id );
			}
			return new \WP_Error( 'ysmcp03_boom', '測試提供者故意寫入失敗' );
		}
		update_post_meta( (int) $object_id, '_ysmcp03_140ws_cost', (string) ( $prepared['ysmcp03_140ws_cost'] ?? '' ) );
		return true;
	}
};
$t_add(
	'ys_mcp_field_providers',
	static function ( $list ) use ( $t_provider ) {
		$list[] = $t_provider;
		return $list;
	}
);
$t_boom = static function ( ?callable $fn ) use ( $t_provider ): void {
	$cls           = get_class( $t_provider );
	$cls::$on_boom = $fn;
};

try {
	/* ───── W1 標記格式與簽章 ───── */
	$job  = YSImportJobs::create( YSImportJobs::TYPE_SYNC, [ 'source' => $t_T ] );
	$now  = time();
	$mark = YSImportPartialMark::make( $job, 7, $now );
	$pp   = YSImportPartialMark::parse( $mark );
	$t_ok( '[W1] 標記帶工作、行號、建立時間、簽章；解得回來', '' !== $job && is_array( $pp ) && $job === $pp['job'] && 7 === $pp['line'] && $now === $pp['created'] && false === strpos( $mark, 'job:' ), $mark );
	$bad_sig = substr( $mark, 0, -4 ) . ( 'aaaa' === substr( $mark, -4 ) ? 'bbbb' : 'aaaa' );
	$t_ok(
		'[W1] 解不開：簽章錯、舊格式（job:…）、亂字串、改了行號沒重簽',
		null === YSImportPartialMark::parse( $bad_sig ) && null === YSImportPartialMark::parse( 'job:' . $job . ':7' ) && null === YSImportPartialMark::parse( 'x' )
			&& null === YSImportPartialMark::parse( str_replace( '|7|', '|8|', $mark ) )
	);

	/* ───── W1 clean() 只清有效的、只丟垃圾桶 ───── */
	$good   = $t_half( $t_sku( 'good' ), $job, 1 );
	$forged = $t_plain( $t_sku( 'forged' ), 'publish' );
	update_post_meta( $forged, YSImportPartialMark::META, 'job:' . $job . ':1' );
	$badsig = $t_plain( $t_sku( 'badsig' ) );
	update_post_meta( $badsig, YSImportPartialMark::META, $bad_sig );
	$replay = $t_plain( $t_sku( 'replay' ) );
	update_post_meta( $replay, YSImportPartialMark::META, $t_mark( $good ) ); // 抄別的半成品的有效標記
	$wpdb->update( $wpdb->posts, [ 'post_date_gmt' => get_post( $good )->post_date_gmt ], [ 'ID' => $replay ] ); // phpcs:ignore WordPress.DB
	clean_post_cache( $replay );
	$noclaim = $t_half( $t_sku( 'noclaim' ), $job, 2, false );
	$edited  = $t_half( $t_sku( 'edited' ), $job, 3 );
	YSImportJobs::set_part( $job, YSImportPartialMark::claim_part( 3 ), [ 'ids' => [ $edited ], 'at' => time() - 3600 ] );
	$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s' ), 'post_modified' => current_time( 'mysql' ) ], [ 'ID' => $edited ] ); // phpcs:ignore WordPress.DB
	clean_post_cache( $edited );
	$redate = $t_half( $t_sku( 'redate' ), $job, 4 );
	$wpdb->update( $wpdb->posts, [ 'post_date_gmt' => '2001-01-01 00:00:00', 'post_date' => '2001-01-01 00:00:00' ], [ 'ID' => $redate ] ); // phpcs:ignore WordPress.DB
	clean_post_cache( $redate );
	$job2   = YSImportJobs::create( YSImportJobs::TYPE_SYNC, [ 'source' => $t_T ] );
	$nojob  = $t_half( $t_sku( 'nojob' ), $job2, 1 );
	YSImportJobs::delete( $job2 );
	$busy   = $t_half( $t_sku( 'busy' ), $job, 5 );
	$v_good = YSImportPartialMark::verify( $good );
	$t_ok(
		'[W1] verify：有效的回空字串；偽造、簽章錯、抄來的、沒有認領、之後被改過、建立時間對不上、工作不在都不算',
		'' === $v_good && '' !== YSImportPartialMark::verify( $forged ) && '' !== YSImportPartialMark::verify( $badsig ) && '' !== YSImportPartialMark::verify( $replay )
			&& '' !== YSImportPartialMark::verify( $noclaim ) && '' !== YSImportPartialMark::verify( $edited ) && '' !== YSImportPartialMark::verify( $redate ) && '' !== YSImportPartialMark::verify( $nojob ),
		$v_good . '｜' . YSImportPartialMark::verify( $replay ) . '｜' . YSImportPartialMark::verify( $edited )
	);
	$pv = $t_prev(
		[
			[ 'sku' => $t_sku( 'good' ), 'name' => $t_T . ' 甲' ],
			[ 'sku' => $t_sku( 'forged' ), 'name' => $t_T . ' 乙' ],
		]
	);
	$t_ok(
		'[W1] 規劃：只有有效標記的半成品當成不存在（新增）；塞了標記的一般商品照常比對成既有商品',
		'create' === ( $pv['rows'][0]['action'] ?? '' ) && false !== strpos( $t_warn( $pv['rows'][0] ?? [] ), '垃圾桶' ) && 'update' === ( $pv['rows'][1]['action'] ?? '' ) && $forged === (int) ( $pv['rows'][1]['product_id'] ?? 0 ),
		$t_msg( $pv['rows'] ?? [] )
	);
	$tok = YSWooImportPartial::begin( YSWooImportPartial::job_tag( $job, 5 ) );
	$res = YSWooImportPartial::clean();
	YSWooImportPartial::end( YSWooImportPartial::job_tag( $job, 5 ), $tok );
	$st  = static fn( int $id ): string => (string) get_post_status( $id );
	$t_ok(
		'[W1] clean()：有效的移到垃圾桶（不是永久刪除）、拿掉標記與認領紀錄',
		'trash' === $st( $good ) && '' === $t_mark( $good ) && null === YSImportJobs::part( $job, YSImportPartialMark::claim_part( 1 ) ) && in_array( $good, (array) ( $res['trashed'][ YSWooImportPartial::job_tag( $job, 1 ) ] ?? [] ), true ),
		$t_msg( $res ) . ' status=' . $st( $good )
	);
	$t_ok(
		'[W1] clean()：偽造（已上架的商品）、簽章錯、抄來的、沒有認領、之後被改過、建立時間對不上、工作不在：商品留著（狀態不變）、只拿掉標記',
		'publish' === $st( $forged ) && 'draft' === $st( $badsig ) && 'draft' === $st( $replay ) && 'draft' === $st( $noclaim ) && 'draft' === $st( $edited ) && 'draft' === $st( $redate ) && 'draft' === $st( $nojob )
			&& '' === $t_mark( $forged ) . $t_mark( $badsig ) . $t_mark( $replay ) . $t_mark( $noclaim ) . $t_mark( $edited ) . $t_mark( $redate ) . $t_mark( $nojob ),
		$t_msg( $res )
	);
	$t_ok( '[W1] clean()：正在寫（這一列的鎖有人拿）的不動', '' !== $tok && 'draft' === $st( $busy ) && '' !== $t_mark( $busy ) );
	YSWooImportPartial::clean();
	$t_ok( '[W1] 鎖放掉之後再清：移到垃圾桶', 'trash' === $st( $busy ) );

	/* ───── W1 寫入流程留下的標記是有效的；寫完、退回都不留 ───── */
	$seen = [];
	$t_boom(
		static function ( int $oid ) use ( &$seen, $t_mark ): void {
			$p      = wc_get_product( $oid );
			$ids    = $p instanceof \WC_Product ? array_merge( [ $oid ], $p->get_children() ) : [ $oid ];
			foreach ( $ids as $id ) {
				$m           = $t_mark( (int) $id );
				$pp          = YSImportPartialMark::parse( $m );
				$seen[ $id ] = [ 'mark' => '' !== $m, 'job' => is_array( $pp ) ? $pp['job'] : '', 'verify' => YSImportPartialMark::verify( (int) $id ) ];
			}
		}
	);
	$r = $t_imp(
		[
			[
				'sku'        => $t_sku( 'var' ),
				'name'       => $t_T . ' 變體商品',
				'type'       => 'variable',
				'attributes' => [ [ 'name' => '尺寸', 'options' => [ 'S', 'M' ], 'variation' => true ] ],
				'variations' => [
					[ 'attributes' => [ '尺寸' => 'S' ], 'regular_price' => '10' ],
					[ 'attributes' => [ '尺寸' => 'M' ], 'regular_price' => '12' ],
				],
				'fields'     => [ 'ysmcp03_140ws_cost' => 'boom' ],
			],
		]
	);
	$t_boom( null );
	$sync_job = (string) ( reset( $seen )['job'] ?? '' );
	$all_ok   = 3 === count( $seen ) && [] === array_filter( $seen, static fn( array $s ): bool => ! $s['mark'] || '' !== $s['verify'] );
	$t_ok( '[W1] 同步匯入寫到一半（商品＋2 個變體）：每個都帶有效標記（同步匯入也有工作紀錄與認領）', $all_ok && '' !== $sync_job, $t_msg( $seen ) );
	$t_ok( '[W1] 那一列退回：商品與變體刪掉、認領紀錄與同步匯入的工作紀錄不留', 1 === (int) ( $r['summary']['failed'] ?? 0 ) && [] === array_filter( array_keys( $seen ), static fn( $id ): bool => null !== get_post( (int) $id ) ) && null === YSImportJobs::get( $sync_job ), $t_msg( $r ) );
	$caught = '';
	$t_cap  = static function ( $mid, $oid, $key, $value ) use ( &$caught ): void {
		unset( $mid, $oid );
		if ( YSImportPartialMark::META === $key ) {
			$caught = (string) $value;
		}
	};
	$t_add( 'added_post_meta', $t_cap, 10, 4 );
	$r = $t_imp( [ [ 'sku' => $t_sku( 'ok' ), 'name' => $t_T . ' 成功' ] ] );
	remove_action( 'added_post_meta', $t_cap, 10 );
	$okp = YSImportPartialMark::parse( $caught );
	$t_ok( '[W1] 同步匯入寫成功：沒有標記、同步匯入的工作紀錄刪掉', 1 === (int) ( $r['summary']['created'] ?? 0 ) && '' === $t_mark( $t_pid( 'ok' ) ) && is_array( $okp ) && null === YSImportJobs::get( $okp['job'] ), $t_msg( $r ) . ' ' . $caught );
	$r = $t_imp( [ [ 'sku' => $t_sku( 'ok' ), 'name' => $t_T . ' 成功改名' ] ] );
	$t_ok( '[W1] 只更新、沒有新建物件：不建同步匯入的工作紀錄', 1 === (int) ( $r['summary']['updated'] ?? 0 ) && [] === array_diff( YSImportJobs::all_ids(), array_merge( $t_jobs0, [ $job ] ) ), $t_msg( array_diff( YSImportJobs::all_ids(), $t_jobs0 ) ) );

	/* ───── W1 rest-request 擋 _ys_mcp_ meta ───── */
	$pid  = $t_pid( 'ok' );
	$cases = [
		'meta_data（WooCommerce）'      => [ 'PUT', '/wc/v3/products/' . $pid, [ 'meta_data' => [ [ 'key' => '_ys_mcp_import_partial', 'value' => $mark ] ] ] ],
		'大小寫、前後空白'              => [ 'PUT', '/wc/v3/products/' . $pid, [ 'meta_data' => [ [ 'key' => ' _YS_MCP_Import_Partial', 'value' => 'x' ] ] ] ],
		'meta 物件（WordPress 核心）'   => [ 'POST', '/wp/v2/posts', [ 'title' => 'x', 'meta' => [ '_ys_mcp_import_key' => 'x' ] ] ],
		'巢狀（訂單項目的 meta_data）'  => [ 'PUT', '/wc/v3/orders/999999999', [ 'line_items' => [ [ 'id' => 1, 'meta_data' => [ [ 'key' => '_ys_mcp_x', 'value' => 'x' ] ] ] ] ] ],
	];
	$all = true;
	$why = [];
	foreach ( $cases as $label => [ $method, $path, $params ] ) {
		$v = YSRestTools::validate(
			[
				'method' => $method,
				'path'   => $path,
				'params' => $params,
			]
		);
		if ( 'ys_mcp_rest_internal_meta' !== $t_code( $v ) ) {
			$all   = false;
			$why[] = $label . '：' . $t_msg( $v );
		}
	}
	$t_ok( '[W1] rest-request：請求內容有 _ys_mcp_ 開頭的 meta 鍵就拒收（meta、meta_data、巢狀、不分大小寫）', $all, implode( '｜', $why ) );
	$nested = YSRestTools::internal_meta( [ 'requests' => [ [ 'body' => [ 'update' => [ [ 'meta_data' => [ [ 'key' => '_ys_mcp_import_partial' ] ] ] ] ] ] ] ] );
	$t_ok( '[W1] internal_meta()：批次的 requests[].body 也看得到（批次路由本身另外整條擋）', '_ys_mcp_import_partial' === $nested && '' === YSRestTools::internal_meta( [ 'meta' => [ 'ys_mcp_x' => 1, 'x_ys_mcp_' => 1 ] ] ), $nested );
	$v = YSRestTools::validate(
		[
			'method' => 'PUT',
			'path'   => '/wc/v3/products/' . $pid,
			'params' => [ 'meta_data' => [ [ 'key' => 'ysmcp03_note', 'value' => 'x' ] ] ],
		]
	);
	$t_ok( '[W1] rest-request：一般 meta 鍵照收', 'ys_mcp_rest_internal_meta' !== $t_code( $v ), $t_msg( $v ) );

	/* ───── W2 具名鎖 ───── */
	$a  = YSImportLock::acquire( 'ysmcp03a-' . $t_T );
	$b  = YSImportLock::acquire( 'ysmcp03b-' . $t_T );
	$cn = (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ); // phpcs:ignore WordPress.DB
	$ua = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', YSImportLock::lock_name( 'ysmcp03a-' . $t_T ) ) ); // phpcs:ignore WordPress.DB
	$ub = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', YSImportLock::lock_name( 'ysmcp03b-' . $t_T ) ) ); // phpcs:ignore WordPress.DB
	YSImportLock::release( 'ysmcp03b-' . $t_T, $b );
	$t_ok( '[W2] 同一條連線拿兩把：兩把都還是這條連線的', '' !== $a && '' !== $b && $cn === $ua && $cn === $ub && ! YSImportLock::nesting_broken(), "conn={$cn} a={$ua} b={$ub}" );
	// 模擬舊版資料庫：拿第二把時資料庫放掉前一把。
	$lock_a = YSImportLock::lock_name( 'ysmcp03a-' . $t_T );
	$lock_c = YSImportLock::lock_name( 'ysmcp03c-' . $t_T );
	$inside = false;
	$old_db = static function ( $q ) use ( &$inside, $wpdb, $lock_a, $lock_c ) {
		if ( ! $inside && is_string( $q ) && false !== stripos( $q, 'GET_LOCK(' ) && false !== strpos( $q, $lock_c ) ) {
			$inside = true;
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_a ) ); // phpcs:ignore WordPress.DB
			$inside = false;
		}
		return $q;
	};
	add_filter( 'query', $old_db );
	$c = YSImportLock::acquire( 'ysmcp03c-' . $t_T );
	remove_filter( 'query', $old_db );
	$ua2 = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock_a ) ); // phpcs:ignore WordPress.DB
	$uc2 = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock_c ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[W2] 舊版資料庫（拿新鎖放掉舊鎖）：偵測出來、不給新鎖、把前一把拿回來', '' === $c && YSImportLock::nesting_broken() && $cn === $ua2 && '' === $uc2, "c={$c} a={$ua2} c={$uc2}" );
	YSImportLock::release( 'ysmcp03a-' . $t_T, $a );
	YSImportLock::reset_nesting();
	$readme = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'README.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$t_ok( '[W2] README 寫明 MySQL 5.7.5／MariaDB 10.0.2 以上', false !== strpos( $readme, 'MySQL 5.7.5' ) && false !== strpos( $readme, 'MariaDB 10.0.2' ) );

	/* ───── W4 背景工作中斷那一列的訊息 ───── */
	// 不排進背景：別的程序（Action Scheduler 的非同步執行）會搶在下面擺好中斷的樣子之前把工作跑完。
	$t_add( 'pre_as_enqueue_async_action', static fn( $pre, $hook ) => YSImportJobs::HOOK_RUN === $hook ? 0 : $pre, 10, 2 );
	$map  = [
		'sku'   => 'sku',
		'name'  => 'name',
		'price' => 'regular_price',
	];
	$att  = $t_attach(
		'w4.csv',
		$t_csv(
			[ 'sku', 'name', 'price' ],
			[
				[ 'sku' => $t_sku( 'w4a' ), 'name' => $t_T . ' W4A', 'price' => '1' ],
				[ 'sku' => $t_sku( 'w4b' ), 'name' => $t_T . ' W4B', 'price' => '2' ],
			]
		)
	);
	$x    = $t_file( [ 'attachment_id' => $att, 'format' => 'custom', 'mapping' => $map ] );
	$fjob = is_array( $x ) ? (string) $x['job_id'] : '';
	if ( '' !== $fjob ) {
		$c0   = (array) YSImportJobs::part( $fjob, 'c0' );
		$h    = $t_half( $t_sku( 'w4a' ), $fjob, (int) ( $c0[0]['line'] ?? 0 ) );
		YSImportJobs::set_part( $fjob, 'w', [ 'base' => 0, 'inflight' => 0, 'attempts' => 1, 'done' => [] ] );
		$t_finish( $fjob );
		$rr = $t_rows( $fjob );
		$e0 = $t_errs( $rr[0] ?? [] );
		$t_ok( '[W4] 中斷的那一列寫了一半：訊息說移到垃圾桶的是哪幾個', 'failed' === ( $rr[0]['action'] ?? '' ) && false !== strpos( $e0, '程序中斷' ) && false !== strpos( $e0, '垃圾桶' ) && false !== strpos( $e0, '#' . $h ) && 'trash' === get_post_status( $h ), $e0 );
	} else {
		$t_ok( '[W4] 建立工作', false, $t_msg( $x ) );
	}
	$x    = $t_file( [ 'attachment_id' => $att, 'format' => 'custom', 'mapping' => $map, 'on_existing' => 'skip' ] );
	$gjob = is_array( $x ) ? (string) $x['job_id'] : '';
	if ( '' !== $gjob ) {
		YSImportJobs::set_part( $gjob, 'w', [ 'base' => 0, 'inflight' => 0, 'attempts' => 1, 'done' => [] ] );
		$t_finish( $gjob );
		$rr = $t_rows( $gjob );
		$e0 = $t_errs( $rr[0] ?? [] );
		$t_ok( '[W4] 中斷的那一列還沒寫（沒有半成品）：不說清掉了什麼，說可能還沒寫或只寫了一部分', 'failed' === ( $rr[0]['action'] ?? '' ) && false !== strpos( $e0, '程序中斷' ) && false === strpos( $e0, '垃圾桶' ) && false === strpos( $e0, '已經清掉' ), $e0 );
	} else {
		$t_ok( '[W4] 建立工作', false, $t_msg( $x ) );
	}

	/* ───── W6 解除安裝 ───── */
	$others = array_diff( YSImportJobs::all_ids(), array_merge( $t_jobs0, [ $job ] ), [ $fjob, $gjob ] );
	if ( [] !== $t_jobs0 || $t_marks0 > 0 ) {
		$t_skipf( '[W6] 解除安裝', '站上有測具之前就存在的匯入工作或標記，clear_runtime() 會一併清掉，所以不跑' );
	} else {
		$u_good   = $t_half( $t_sku( 'ugood' ), $job, 11 );
		$u_forged = $t_plain( $t_sku( 'uforged' ), 'publish' );
		update_post_meta( $u_forged, YSImportPartialMark::META, 'job:' . $job . ':11' );
		YSImportUninstall::clear_runtime();
		$t_ok(
			'[W6] 解除安裝：有效標記的半成品先移到垃圾桶，再刪標記；塞了標記的一般商品留著（上架不變）',
			'trash' === get_post_status( $u_good ) && 'publish' === get_post_status( $u_forged ) && '' === $t_mark( $u_good ) . $t_mark( $u_forged ) && [] === YSImportJobs::all_ids(),
			'good=' . get_post_status( $u_good ) . ' forged=' . get_post_status( $u_forged ) . ' others=' . implode( ',', $others )
		);
	}
} catch ( \Throwable $e ) {
	$t_ok( '[例外] ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	/* ───── 清理 ───── */
	$t_boom( null );
	foreach ( $t_filters as $f ) {
		if ( 'pre_http_request' !== $f[0] ) {
			remove_filter( $f[0], $f[1], $f[2] );
		}
	}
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
	if ( class_exists( YSImportLock::class ) && method_exists( YSImportLock::class, 'reset_nesting' ) ) {
		YSImportLock::reset_nesting();
	}
	remove_filter( 'pre_http_request', $t_http, PHP_INT_MAX );
	echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
	if ( $t_fail > 0 ) {
		exit( 1 );
	}
}
