<?php
/**
 * YS MCP 1.6.0 自我測試：WooCommerce 檔案匯入的背景執行，抽出共用迴圈之後行為跟之前一模一樣（不載入 WordPress，用替身）。
 *
 * 用法：php tests/selftest-160-loop.php
 *
 * 每個情境把整段過程（寫進資料表的每一筆、拿鎖與放鎖、規劃與寫入被叫的順序和參數、排程、記錄）記下來，跟
 * tests/fixtures/import-loop-golden.json 逐項比對。這份標準答案是用抽出共用迴圈之前的程式（1.5.0）跑出來的，
 * 之後改共用迴圈時不能重產；只有 WooCommerce 的行為真的要改時才重產：php tests/selftest-160-loop.php --write。
 * 任何一項不同：印 FAIL 並以非 0 結束。
 *
 * @package YangSheep\MCP
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( defined( 'ABSPATH' ) ) {
	echo "這支測試不載入 WordPress，請直接用 php 執行：php tests/selftest-160-loop.php\n";
	return;
}
define( 'ABSPATH', __DIR__ . '/' );
require_once __DIR__ . '/fixtures/i18n-stubs.php';
require __DIR__ . '/fixtures/import-loop-fakes.php';
$lp_src = getenv( 'YS_SRC' ) ?: dirname( __DIR__ ) . '/src';
spl_autoload_register(
	static function ( string $class ) use ( $lp_src ): void {
		if ( 0 === strncmp( 'YangSheep\\MCP\\', $class, 14 ) ) {
			$file = $lp_src . '/' . str_replace( '\\', '/', substr( $class, 14 ) ) . '.php';
			is_file( $file ) && require_once $file;
		}
	}
);

use YangSheep\MCP\Import\YSImportImageJob;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Import\YSImportLock;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportCsv;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileRunner;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileTools;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportPartial;
use YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportWriter;

/** 全部歸零。 */
$lp_reset = static function (): void {
	$GLOBALS['wpdb']               = new YSLoopWpdb();
	YSLoopWorld::$user             = 7;
	YSLoopWorld::$can              = true;
	YSLoopWorld::$filters          = [ 'ys_mcp_import_time_budget' => 100000 ];
	YSLoopWorld::$agents           = null;
	YSLoopWorld::$queue            = [];
	YSLoopWorld::$serial           = 0;
	YSLoopWorld::$approval         = 0;
	YSWooImportWriter::$during     = null;
	YSWooImportPartial::$on_clean  = null;
	YSImportImageJob::$pending     = 0;
	$held                          = new ReflectionProperty( YSImportLock::class, 'held' );
	if ( PHP_VERSION_ID < 80100 ) {
		$held->setAccessible( true );
	}
	$held->setValue( null, [] );
	YSImportLock::reset_nesting();
	YSWooImportCsv::forget();
	YSLoopTrace::$log = [];
};
/** 建一個檔案工作（跟 import_file() 存的一樣）。 */
$lp_job = static function ( array $rows, array $more = [] ): string {
	$items = [];
	foreach ( $rows as $i => $row ) {
		$items[] = [
			'line'   => $i + 2,
			'vlines' => (array) ( $row['vlines'] ?? [] ),
			'row'    => array_diff_key( $row, [ 'vlines' => 1, 'expect' => 1, 'error' => 1 ] ),
			'error'  => (string) ( $row['error'] ?? '' ),
		] + ( isset( $row['expect'] ) ? [ 'expect' => $row['expect'] ] : [] );
	}
	$job = YSImportJobs::create( YSImportJobs::TYPE_FILE, $more + [ 'runner' => 'woocommerce-products', 'source' => '附件 #9', 'format' => 'custom', 'total' => count( $items ), 'options' => [ 'match_by' => 'sku' ], 'chunk' => 25 ] );
	foreach ( array_chunk( $items, 25 ) as $n => $chunk ) {
		YSImportJobs::set_part( $job, 'c' . $n, $chunk );
	}
	YSImportJobs::set_part( $job, 'k', [ 'A1' => true ] );
	YSImportJobs::set_part( $job, 's', [ 'cursor' => 0, 'runs' => 0, 'counts' => [ 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 ], 'rows_done' => false, 'deferred' => [] ] );
	YSLoopTrace::$log = [];
	return $job;
};
$lp_rows = static function ( int $n, string $do = 'created' ): array {
	$out = [];
	for ( $i = 1; $i <= $n; $i++ ) {
		$out[] = [ 'sku' => 'A' . $i, 'name' => '商品' . $i, 'do' => $do ];
	}
	return $out;
};
$lp_parts = static fn( string $job ): array => array_map( static fn( string $j ) => json_decode( $j, true ), $GLOBALS['wpdb']->jobs[ $job ] ?? [] );
$lp_file  = static function ( string $text ): void {
	$f = sys_get_temp_dir() . '/ys-loop-' . getmypid() . '.csv';
	file_put_contents( $f, $text );
	YSLoopWorld::$files = [ 9 => $f ];
};

$lp_cases = [];

$lp_cases['一般：30 列、各種結果、延後關聯、圖片、指紋'] = static function () use ( $lp_job, $lp_rows ): array {
	$rows = $lp_rows( 30 );
	$rows[1]['do']     = 'updated';
	$rows[2]['do']     = 'skipped';
	$rows[3]['do']     = 'failed';
	$rows[3]['vlines'] = [ 55 ];
	$rows[4]['do']     = 'throw-plan';
	$rows[5]['do']     = 'throw-write';
	$rows[6]['error']  = '這一列在建立工作時就標錯了';
	$rows[7]['later']  = [ 'upsell' => 'A30' ];
	$rows[8]['later']  = [ 'missing' ];
	$rows[9]['img']    = [ 501, 502 ];
	$rows[10]         += [ 'fp' => 'a', 'expect' => 'a' ];
	$rows[11]         += [ 'fp' => 'b', 'expect' => 'a' ];
	$rows[12]         += [ 'fp' => 'b', 'expect' => 'a' ];
	$rows[12]['do']    = 'plan-error';
	$rows[13]['warn']  = [ '變體 variations[0] 有問題', '另一句' ];
	$rows[13]['note']  = [ '說明 variations[1]' ];
	$rows[13]['vlines'] = [ 77 ];
	$job = $lp_job( $rows );
	$r   = YSWooImportFileRunner::run( $job );
	$t   = [ $r, YSLoopTrace::take() ];
	return [ $t, YSWooImportFileRunner::run( $job ), YSLoopTrace::take() ];
};
$lp_cases['時間預算 0：一段一列'] = static function () use ( $lp_job, $lp_rows ): array {
	YSLoopWorld::$filters['ys_mcp_import_time_budget'] = 0;
	$job = $lp_job( $lp_rows( 3 ) );
	$out = [];
	for ( $i = 0; $i < 4; $i++ ) {
		$out[] = YSWooImportFileRunner::run( $job );
	}
	return [ $out, YSLoopTrace::take() ];
};
$lp_cases['估時間：下一列有 100 個變體，會超過就留到下一段'] = static function () use ( $lp_job, $lp_rows ): array {
	YSLoopWorld::$filters['ys_mcp_import_time_budget'] = 3;
	$rows                  = $lp_rows( 3 );
	$rows[0]['ms']         = 120;
	$rows[1]['variations'] = array_fill( 0, 100, [ 'sku' => 'v' ] );
	$job                   = $lp_job( $rows );
	return [ YSWooImportFileRunner::run( $job ), YSWooImportFileRunner::run( $job ), YSLoopTrace::take() ];
};
$lp_cases['存進度的時機：12 列，每 5 列一次'] = static function () use ( $lp_job, $lp_rows ): array {
	$job = $lp_job( $lp_rows( 12 ) );
	YSWooImportFileRunner::run( $job );
	return YSLoopTrace::take();
};
// 程序被砍掉：寫到一半時的資料庫照樣留著，再跑下一段。
$lp_kill = static function ( int $line, array $more = [], ?callable $between = null ) use ( $lp_job, $lp_rows, $lp_parts ): array {
	$rows = $lp_rows( 8 );
	$job  = $lp_job( $rows );
	$snap = null;
	YSWooImportWriter::$during = static function ( array $row, int $at ) use ( $line, &$snap ): void {
		unset( $row );
		if ( $at === $line && null === $snap ) {
			$snap = $GLOBALS['wpdb']->jobs;
		}
	};
	YSWooImportFileRunner::run( $job );
	YSWooImportWriter::$during = null;
	$GLOBALS['wpdb']->jobs     = $snap;
	$GLOBALS['wpdb']->locks    = [];
	foreach ( $more as $part => $v ) {
		$GLOBALS['wpdb']->jobs[ $job ][ $part ] = json_encode( $v );
	}
	if ( null !== $between ) {
		$between( $job );
	}
	YSLoopTrace::$log = [];
	return [ YSWooImportFileRunner::run( $job ), YSLoopTrace::take(), $lp_parts( $job ) ];
};
$lp_cases['中斷：第 4 行寫到一半'] = static fn(): array => $lp_kill( 4 );
$lp_cases['中斷：第 7 行（剛存過一次進度之後）'] = static fn(): array => $lp_kill( 7 );
$lp_cases['中斷：第一列'] = static fn(): array => $lp_kill( 2 );
$lp_cases['中斷：清了哪些半成品'] = static fn(): array => $lp_kill( 4, [ 'x4' => [ 'trashed' => [ 11, 12 ], 'kept' => [] ] ] );
$lp_cases['中斷：有核對沒過的'] = static fn(): array => $lp_kill( 4, [ 'x4' => [ 'trashed' => [ 11 ], 'kept' => [ 13 ] ] ] );
$lp_cases['中斷：上一段是鎖被拿走'] = static fn(): array => $lp_kill( 4, [ 'x4' => [ 'trashed' => [ 11 ], 'lock' => [ '當時的錯誤' ] ] ] );
$lp_cases['中斷：w 的起點對不上（舊紀錄）'] = static fn(): array => $lp_kill( 4, [ 'w' => [ 'base' => 3, 'inflight' => 3, 'attempts' => 1, 'done' => [] ] ] );
$lp_cases['中斷：接回時寫不進資料庫'] = static fn(): array => $lp_kill(
	4,
	[],
	static function (): void {
		$GLOBALS['wpdb']->fail_parts = [ 'r0' ];
	}
);
// 舊版資料庫：這一列拿鎖時放掉了工作的鎖。
$lp_lost = static function ( bool $stolen, string $do ) use ( $lp_job, $lp_rows, $lp_parts ): array {
	$rows          = $lp_rows( 4 );
	$rows[1]['do'] = $do;
	$job           = $lp_job( $rows );
	YSWooImportWriter::$during = static function ( array $row, int $at ) use ( $job, $stolen ): void {
		unset( $row );
		if ( 3 !== $at ) {
			return;
		}
		$run = YSImportLock::lock_name( 'run_' . $job );
		$GLOBALS['wpdb']->old_nesting = true;
		$GLOBALS['wpdb']->steal       = [ $run ];
		YSImportLock::acquire( 'part_x' );
		$GLOBALS['wpdb']->old_nesting = false;
		if ( ! $stolen ) {
			unset( $GLOBALS['wpdb']->locks[ $run ] ); // 別的程序很快就放掉了。
		}
	};
	$r = YSWooImportFileRunner::run( $job );
	$t = YSLoopTrace::take();
	YSWooImportWriter::$during = null;
	$GLOBALS['wpdb']->locks    = [];
	return [ $r, $t, YSWooImportFileRunner::run( $job ), YSLoopTrace::take(), $lp_parts( $job ) ];
};
$lp_cases['鎖被拿走：拿不回來就停在這一列，下一段照實說'] = static fn(): array => $lp_lost( true, 'lost' );
$lp_cases['鎖被拿走：這一列沒有錯誤訊息時的說法'] = static fn(): array => $lp_lost( true, 'created' );
$lp_cases['鎖被放掉：拿得回來就繼續'] = static fn(): array => $lp_lost( false, 'lost' );
$lp_cases['清半成品時鎖被拿走：這一段不做'] = static function () use ( $lp_job, $lp_rows ): array {
	$job = $lp_job( $lp_rows( 2 ) );
	YSWooImportPartial::$on_clean = static function () use ( $job ): void {
		$GLOBALS['wpdb']->old_nesting = true;
		$GLOBALS['wpdb']->steal       = [ YSImportLock::lock_name( 'run_' . $job ) ];
		YSImportLock::acquire( 'part_x' );
	};
	return [ YSWooImportFileRunner::run( $job ), YSLoopTrace::take() ];
};
$lp_cases['別的程序正在跑：不做'] = static function () use ( $lp_job, $lp_rows ): array {
	$job = $lp_job( $lp_rows( 2 ) );
	$GLOBALS['wpdb']->locks[ YSImportLock::lock_name( 'run_' . $job ) ] = 5;
	return [ YSWooImportFileRunner::run( $job ), YSLoopTrace::take() ];
};
$lp_cases['途中取消'] = static function () use ( $lp_job, $lp_rows, $lp_parts ): array {
	$job = $lp_job( $lp_rows( 6 ) );
	YSWooImportWriter::$during = static function ( array $row, int $at ) use ( $job ): void {
		unset( $row );
		if ( 4 === $at ) {
			YSImportJobs::cancel( $job );
		}
	};
	return [ YSWooImportFileRunner::run( $job ), YSWooImportFileRunner::run( $job ), YSLoopTrace::take(), $lp_parts( $job ) ];
};
foreach ( [ 'w' => '進行中的紀錄', 's' => '進度', 'r0' => '結果' ] as $lp_part => $lp_what ) {
	$lp_cases[ "寫不進資料庫：{$lp_what}" ] = static function () use ( $lp_job, $lp_rows, $lp_part ): array {
		$job                         = $lp_job( $lp_rows( 7 ) );
		$GLOBALS['wpdb']->fail_parts = [ $lp_part ];
		return [ YSWooImportFileRunner::run( $job ), YSLoopTrace::take() ];
	};
}
$lp_cases['換段時寫不進資料庫'] = static function () use ( $lp_job, $lp_rows ): array {
	$job                         = $lp_job( $lp_rows( 27 ) );
	$GLOBALS['wpdb']->fail_parts = [ 'r1' ];
	return [ YSWooImportFileRunner::run( $job ), YSLoopTrace::take() ];
};
$lp_cases['進度不見了、列都跑完了、工作不在、已結束'] = static function () use ( $lp_job, $lp_rows, $lp_parts ): array {
	$out = [];
	$job = $lp_job( $lp_rows( 1 ) );
	unset( $GLOBALS['wpdb']->jobs[ $job ]['s'] );
	$out[] = [ YSWooImportFileRunner::run( $job ), YSLoopTrace::take(), $lp_parts( $job ) ];
	$job   = $lp_job( $lp_rows( 1 ) );
	YSImportJobs::set_part( $job, 's', [ 'cursor' => 1, 'runs' => 1, 'counts' => [], 'rows_done' => true, 'deferred' => [] ] );
	YSImportImageJob::$pending = 1;
	$out[] = [ YSWooImportFileRunner::run( $job ), YSLoopTrace::take() ];
	YSImportImageJob::$pending = 0;
	$out[] = [ YSWooImportFileRunner::run( $job ), YSWooImportFileRunner::run( $job ), YSLoopTrace::take() ];
	$out[] = [ YSWooImportFileRunner::run( 'imp_aaaaaaaaaaaa' ), YSLoopTrace::take() ];
	return $out;
};
$lp_cases['這一段的列不見了'] = static function () use ( $lp_job, $lp_rows ): array {
	$job = $lp_job( $lp_rows( 2 ) );
	unset( $GLOBALS['wpdb']->jobs[ $job ]['c0'] );
	return [ YSWooImportFileRunner::run( $job ), YSLoopTrace::take() ];
};
$lp_cases['代理：撤銷、停用、過期、刪除、換帳號'] = static function () use ( $lp_job, $lp_rows, $lp_parts ): array {
	$out = [];
	foreach (
		[
			[ 3 => [ 'status' => 'revoked', 'user_id' => 7 ] ],
			[ 3 => [ 'status' => 'paused', 'user_id' => 7 ] ],
			[ 3 => [ 'status' => 'active', 'user_id' => 7, 'expires_at' => '2020-01-01 00:00:00' ] ],
			[],
			[ 3 => [ 'status' => 'active', 'user_id' => 8 ] ],
		] as $agents
	) {
		YSLoopWorld::$agents = $agents;
		$job                 = $lp_job( $lp_rows( 2 ) );
		$out[]               = [ YSWooImportFileRunner::run( $job ), YSLoopTrace::take(), $lp_parts( $job )[''] ?? null ];
	}
	return $out;
};
$lp_cases['換成建立工作的帳號，做完換回來'] = static function () use ( $lp_job, $lp_rows ): array {
	$job               = $lp_job( $lp_rows( 1 ) );
	YSLoopWorld::$user = 0;
	return [ YSWooImportFileRunner::run( $job ), YSLoopWorld::$user, YSLoopTrace::take() ];
};
$lp_cases['排程：一段一段接著跑、看門狗、沒有進展就停'] = static function () use ( $lp_job, $lp_rows, $lp_parts ): array {
	YSLoopWorld::$filters['ys_mcp_import_time_budget'] = 0;
	$job = $lp_job( $lp_rows( 3 ) );
	for ( $i = 0; $i < 3; $i++ ) {
		YSImportJobs::run( $job, $i );
	}
	$out = [ YSLoopTrace::take(), YSLoopWorld::$queue, $lp_parts( $job ) ];
	YSLoopWorld::$queue = [];
	$job                = $lp_job( $lp_rows( 3 ) );
	for ( $i = 0; $i < 21; $i++ ) {
		YSLoopWorld::$queue = [];
		YSImportJobs::watch( $job );
	}
	$out[] = YSLoopTrace::take();
	$out[] = $lp_parts( $job );
	return $out;
};
$lp_cases['找不到執行者'] = static function () use ( $lp_job, $lp_rows, $lp_parts ): array {
	$job = $lp_job( $lp_rows( 1 ), [ 'runner' => 'nothing' ] );
	YSImportJobs::run( $job );
	return [ YSLoopTrace::take(), $lp_parts( $job ) ];
};
$lp_cases['同步跑完（測具用）'] = static function () use ( $lp_job, $lp_rows, $lp_parts ): array {
	YSLoopWorld::$filters['ys_mcp_import_time_budget'] = 0;
	$job = $lp_job( $lp_rows( 3 ) );
	return [ YSImportJobs::run_now( $job ), YSLoopTrace::take(), $lp_parts( $job ) ];
};

/* ───────────── 建立工作、查工作、取消 ───────────── */

$lp_csv  = "貨號,名稱,原價\n" . implode( '', array_map( static fn( int $i ): string => "B{$i},檔案商品{$i},{$i}00\n", range( 1, 60 ) ) );
$lp_args = [ 'attachment_id' => 9, 'format' => 'custom', 'mapping' => [ '貨號' => 'sku', '名稱' => 'name', '原價' => 'regular_price' ] ];
$lp_cases['預覽'] = static function () use ( $lp_file, $lp_csv, $lp_args ): array {
	$lp_file( $lp_csv );
	return [ YSWooImportFileTools::import_file( $lp_args + [ 'dry_run' => true ] ), YSLoopTrace::take(), YSWooImportFileTools::approval_preview( $lp_args ) ];
};
$lp_cases['正式執行：確認、建立工作、查、分頁、取消'] = static function () use ( $lp_file, $lp_csv, $lp_args, $lp_parts ): array {
	$lp_file( $lp_csv . "B7,重複的貨號,1\n" );
	$out   = [];
	$say   = static fn( $r ) => is_wp_error( $r ) ? [ $r->get_error_code(), $r->get_error_message() ] : $r;
	$dry   = YSWooImportFileTools::import_file( $lp_args + [ 'dry_run' => true ] );
	$out[] = $say( YSWooImportFileTools::import_file( $lp_args ) );
	$out[] = $say( YSWooImportFileTools::import_file( $lp_args + [ 'expected_rows' => 5, 'file_hash' => $dry['file_hash'] ] ) );
	$out[] = $say( YSWooImportFileTools::import_file( $lp_args + [ 'expected_rows' => $dry['total_rows'], 'file_hash' => str_repeat( '0', 64 ) ] ) );
	$go    = $lp_args + [ 'expected_rows' => $dry['total_rows'], 'file_hash' => $dry['file_hash'] ];
	YSLoopTrace::$log = [];
	$r     = YSWooImportFileTools::import_file( $go );
	$out[] = [ $say( $r ), YSLoopTrace::take() ];
	$job   = (string) $r['job_id'];
	$out[] = $lp_parts( $job );
	$get   = static fn( array $more = [] ) => $say( YSWooImportFileTools::job_get( [ 'job_id' => $job ] + $more ) );
	$out[] = $get();
	YSImportJobs::run( $job );
	$out[] = $get();
	$out[] = $get( [ 'only' => 'all', 'limit' => 20 ] );
	$out[] = $get( [ 'only' => 'all', 'limit' => 100, 'cursor' => 40, 'image_offset' => 3 ] );
	$out[] = $get( [ 'only' => 'errors' ] );
	$out[] = YSWooImportFileTools::job_cancel( [ 'job_id' => $job ] );
	$out[] = $say( YSWooImportFileTools::import_file( $go ) );
	$out[] = YSWooImportFileTools::job_cancel( [ 'job_id' => 'imp_000000000002' ] );
	$out[] = $get2 = $say( YSWooImportFileTools::job_get( [ 'job_id' => 'imp_000000000002' ] ) );
	unset( $get2 );
	return $out;
};
$lp_cases['經核准執行：指紋放進每一列、對不上筆數就不建立'] = static function () use ( $lp_file, $lp_csv, $lp_args, $lp_parts ): array {
	$lp_file( $lp_csv );
	$say = static fn( $r ) => is_wp_error( $r ) ? [ $r->get_error_code(), $r->get_error_message() ] : $r;
	$dry = YSWooImportFileTools::import_file( $lp_args + [ 'dry_run' => true ] );
	$go  = $lp_args + [ 'expected_rows' => $dry['total_rows'], 'file_hash' => $dry['file_hash'] ];
	$pv  = YSWooImportFileTools::approval_preview( $go );
	YSLoopWorld::$approval = 41;
	$out = [ $say( YSWooImportFileTools::import_file( $go ) ) ];
	$GLOBALS['wpdb']->approvals[41] = json_encode( [ 'ys_state' => [ 'fp' => [ 'x' ] ] ] );
	$out[] = $say( YSWooImportFileTools::import_file( $go ) );
	$GLOBALS['wpdb']->approvals[41] = json_encode( [ 'ys_state' => $pv['ys_state'] ] );
	$r     = $say( YSWooImportFileTools::import_file( $go ) );
	$out[] = $r;
	$out[] = $lp_parts( (string) $r['job_id'] );
	return $out;
};
$lp_cases['建立工作時寫不進資料庫'] = static function () use ( $lp_file, $lp_csv, $lp_args ): array {
	$out = [];
	$dry = null;
	foreach ( [ '', 'c1', 'k', 's' ] as $part ) {
		$lp_file( $lp_csv );
		$dry                         = $dry ?? YSWooImportFileTools::import_file( $lp_args + [ 'dry_run' => true ] );
		$GLOBALS['wpdb']->fail_parts = [ $part ];
		YSLoopTrace::$log            = [];
		$r                           = YSWooImportFileTools::import_file( $lp_args + [ 'expected_rows' => $dry['total_rows'], 'file_hash' => $dry['file_hash'] ] );
		$out[]                       = [ is_wp_error( $r ) ? [ $r->get_error_code(), $r->get_error_message() ] : $r, YSLoopTrace::take(), array_keys( $GLOBALS['wpdb']->jobs ) ];
	}
	return $out;
};
$lp_cases['工作的權限：不存在、別人的'] = static function () use ( $lp_job, $lp_rows ): array {
	$say = static fn( $r ) => is_wp_error( $r ) ? [ $r->get_error_code(), $r->get_error_message(), $r->get_error_data() ] : $r;
	$job = $lp_job( $lp_rows( 1 ) );
	$out = [ $say( YSWooImportFileTools::job_permission( [ 'job_id' => $job ] ) ), $say( YSWooImportFileTools::job_permission( [ 'job_id' => 'imp_zzzzzzzzzzzz' ] ) ), $say( YSWooImportFileTools::job_permission( [] ) ) ];
	YSLoopWorld::$user = 8;
	$out[] = $say( YSWooImportFileTools::job_permission( [ 'job_id' => $job ] ) );
	return $out;
};

/* ───────────── 比對 ───────────── */

$lp_gold  = __DIR__ . '/fixtures/import-loop-golden.json';
$lp_write = in_array( '--write', $argv ?? [], true );
$lp_want  = $lp_write ? [] : (array) json_decode( (string) file_get_contents( $lp_gold ), true );
// 1.6.0 刻意改過的字（核准單不寫程式裡的代號）：標準答案不重產，比對前換成新的。
$lp_words = [
	'附件 #9；格式 custom；60 個商品（CSV 60 列）；file_hash 7259d3e3eae8…' => '附件 #9：60 個商品（CSV 60 列）',
	'其餘 40 個商品在背景執行時逐列驗證；不合格的列略過，記在工作結果裡（woocommerce-import-job-get）。' => '其餘 40 個商品在背景執行時逐列檢查；不合格的略過，做完後可以請 AI 列出來。',
];
array_walk_recursive(
	$lp_want,
	static function ( &$v ) use ( $lp_words ): void {
		$v = is_string( $v ) ? ( $lp_words[ $v ] ?? $v ) : $v;
	}
);
$lp_got   = [];
$lp_began = 0;
$lp_pass  = 0;
$lp_fail  = 0;
/** 第一個不同的地方。 */
$lp_diff = static function ( $a, $b, string $at = '' ) use ( &$lp_diff ): string {
	if ( is_array( $a ) && is_array( $b ) ) {
		foreach ( array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) ) as $k ) {
			if ( ! array_key_exists( $k, $a ) || ! array_key_exists( $k, $b ) ) {
				return "{$at}/{$k}：" . ( array_key_exists( $k, $a ) ? '少了 ' . json_encode( $a[ $k ], 256 ) : '多了 ' . json_encode( $b[ $k ], 256 ) );
			}
			$d = $lp_diff( $a[ $k ], $b[ $k ], "{$at}/{$k}" );
			if ( '' !== $d ) {
				return $d;
			}
		}
		return array_keys( $a ) === array_keys( $b ) ? '' : "{$at}：順序不同";
	}
	return $a === $b ? '' : "{$at}：原本 " . json_encode( $a, 256 ) . '，現在 ' . json_encode( $b, 256 );
};
foreach ( $lp_cases as $lp_name => $lp_fn ) {
	$lp_reset();
	try {
		$lp_out = $lp_fn();
	} catch ( \Throwable $e ) {
		$lp_out = [ '例外' => get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() ];
	}
	// 經過一次 JSON（浮點與物件的寫法一致），時間換成固定字。
	$lp_json            = (string) preg_replace( '/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', 'TIME', (string) json_encode( $lp_out, 256 | 64 ) );
	$lp_json            = str_replace( ',"began":"TIME"', '', $lp_json, $lp_n ); // 1.6.0 多記「什麼時候開始寫」（下面另外檢查），其他要跟標準答案一樣。
	$lp_began          += $lp_n;
	$lp_json            = str_replace( '工作在排隊，背景排程輪到它就開始（通常一分鐘內），過一分鐘再查。', '工作還在跑，稍後再查。', $lp_json ); // 同上：1.6.0 說得更清楚。
	$lp_got[ $lp_name ] = json_decode( $lp_json, true );
	if ( $lp_write ) {
		continue;
	}
	$lp_d = array_key_exists( $lp_name, $lp_want ) ? $lp_diff( $lp_want[ $lp_name ], $lp_got[ $lp_name ] ) : '標準答案裡沒有這一項';
	if ( '' === $lp_d ) {
		++$lp_pass;
		echo "PASS  {$lp_name}\n";
	} else {
		++$lp_fail;
		echo "FAIL  {$lp_name}（" . mb_substr( $lp_d, 0, 600 ) . "）\n";
	}
}
@unlink( sys_get_temp_dir() . '/ys-loop-' . getmypid() . '.csv' );
if ( $lp_write ) {
	$lp_lines = [];
	foreach ( $lp_got as $lp_name => $lp_v ) {
		$lp_lines[] = json_encode( (string) $lp_name, 256 | 64 ) . ':' . json_encode( $lp_v, 256 | 64 );
	}
	file_put_contents( $lp_gold, "{\n" . implode( ",\n", $lp_lines ) . "\n}\n" ); // 一個情境一行。
	echo '寫好 ' . count( $lp_got ) . " 個情境\n";
	exit( 0 );
}
foreach ( array_diff_key( $lp_want, $lp_got ) as $lp_name => $lp_x ) {
	++$lp_fail;
	echo "FAIL  {$lp_name}（這個情境沒有跑）\n";
}
// 查進度時說大約還要多久：排隊的時間不算，速度照開始寫到現在算。
$lp_now   = 1790000000;
$lp_say   = static fn( array $job, array $progress ): string => \YangSheep\MCP\Import\YSImportJobReport::pending( $job, $progress, $lp_now );
$lp_run   = static fn( int $ago ): array => [
	'status' => 'running',
	'began'  => gmdate( 'Y-m-d H:i:s', $lp_now - $ago ),
];
$lp_at    = static fn( int $done, int $total ): array => [
	'total'     => $total,
	'processed' => $done,
	'rows_done' => false,
];
$lp_reset();
$lp_id    = $lp_job( [ [ 'sku' => 'A', 'name' => 'A' ], [ 'sku' => 'B', 'name' => 'B' ] ] );
$lp_was   = YSImportJobs::get( $lp_id );
YSWooImportFileRunner::run( $lp_id );
$lp_is    = YSImportJobs::get( $lp_id );
$lp_eta   = [
	'開始寫的時間：排隊時沒有，開始時記一次'   => $lp_began > 0 && ! isset( $lp_was['began'] ) && 1 === preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) ( $lp_is['began'] ?? '' ) ),
	'60 秒寫了 20 件、還有 480 件：大約 24 分鐘' => str_contains( $lp_say( $lp_run( 60 ), $lp_at( 20, 500 ) ), '大約還要 24 分鐘。' ),
	'10 分鐘寫了 200 件、還有 4800 件：4 小時' => str_contains( $lp_say( $lp_run( 600 ), $lp_at( 200, 5000 ) ), '大約還要 4 小時。' ),
	'快寫完：至少說 1 分鐘'                     => str_contains( $lp_say( $lp_run( 30 ), $lp_at( 99, 100 ) ), '大約還要 1 分鐘。' ),
	'排隊中：說會自己開始'                      => str_contains( $lp_say( [ 'status' => 'queued' ], $lp_at( 0, 5 ) ), '在排隊' ),
	'一件都還沒寫完、或舊版建立的工作：不亂估'  => ! str_contains( $lp_say( $lp_run( 5 ), $lp_at( 0, 5 ) ) . $lp_say( [ 'status' => 'running' ], $lp_at( 3, 5 ) ), '大約' ),
	'列都寫好、剩圖片：說是在下載圖片'          => str_contains( $lp_say( $lp_run( 90 ), [ 'rows_done' => true ] + $lp_at( 5, 5 ) ), '圖片還在背景下載' ),
];
foreach ( $lp_eta as $lp_name => $lp_yes ) {
	$lp_yes ? ++$lp_pass : ++$lp_fail;
	echo ( $lp_yes ? 'PASS' : 'FAIL' ) . "  查進度：{$lp_name}\n";
}
echo "\n{$lp_pass} PASS，{$lp_fail} FAIL\n";
exit( $lp_fail > 0 ? 1 : 0 );
