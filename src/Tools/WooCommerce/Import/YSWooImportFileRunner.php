<?php
/**
 * 檔案匯入的背景執行者（YSImportJobs::RUNNERS 的 woocommerce-products）。
 *
 * 每次執行：拿 run_<工作> 鎖 → 用建立工作的帳號 → 從游標往下一列一列「規劃 → 寫入」（YSWooImportPlanner、YSWooImportWriter；
 * 權限、HTML 檢查、核准規則跟 products-import 一樣），時間預算用完就停、回 true 讓 YSImportJobs 排下一次接著跑。
 * 每列寫完就記結果（_r<段>）與游標（_s）：程序被砍掉也從下一列接。取消了就停。
 * 全部跑完：補延後的關聯商品（指到檔案裡後面才建的 SKU）、標記 rows_done；圖片下載完工作才算結束。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Import\YSImportImageJob;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Import\YSImportLock;
use YangSheep\MCP\Tools\YSCachePurger;

defined( 'ABSPATH' ) || exit;

final class YSWooImportFileRunner {

	/** 每段幾列（建立工作時切好）。 */
	public const CHUNK = 25;

	/** 每次執行的時間預算（秒；filter ys_mcp_import_time_budget）。 */
	public const TIME_BUDGET = 20;

	/** 執行鎖的有效秒數（每列續租）。 */
	private const LOCK_TTL = 120;

	/**
	 * 跑一段。
	 *
	 * @param string $job_id 工作 id。
	 * @return bool 還沒做完（要再排一次）。
	 */
	public static function run( string $job_id ): bool {
		$job = YSImportJobs::get( $job_id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) || ! empty( $job['cancelled'] ) ) {
			return false;
		}
		$lock_name = 'run_' . $job_id;
		$token     = YSImportLock::acquire( $lock_name, self::LOCK_TTL );
		if ( '' === $token ) {
			return false; // 別的程序正在跑；看門狗會確認。
		}
		$restore_user = get_current_user_id();
		$owner        = (int) ( $job['user_id'] ?? 0 );
		if ( $owner > 0 && $owner !== $restore_user ) {
			wp_set_current_user( $owner );
		}
		$purge = class_exists( YSCachePurger::class );
		if ( $purge ) {
			YSCachePurger::begin();
		}
		try {
			return self::run_locked( $job_id, $job, $lock_name, $token );
		} finally {
			if ( $purge ) {
				YSCachePurger::end( true );
			}
			if ( $owner > 0 && $owner !== $restore_user ) {
				wp_set_current_user( $restore_user );
			}
			YSImportLock::release( $lock_name, $token );
		}
	}

	/**
	 * run() 的本體（拿著鎖、已經是工作帳號）。
	 *
	 * @param string               $job_id    工作 id。
	 * @param array<string, mixed> $job       工作紀錄。
	 * @param string               $lock_name 鎖。
	 * @param string               $token     鎖的代號。
	 */
	private static function run_locked( string $job_id, array $job, string $lock_name, string $token ): bool {
		$state = YSImportJobs::part( $job_id, 's' );
		if ( ! is_array( $state ) ) {
			YSImportJobs::mark_finished( $job_id, YSImportJobs::STATUS_FAILED, '工作的進度資料不見了。' );
			return false;
		}
		if ( ! empty( $state['rows_done'] ) ) {
			YSImportJobs::maybe_finish( $job_id );
			return false;
		}
		if ( YSImportJobs::STATUS_QUEUED === ( $job['status'] ?? '' ) ) {
			YSImportJobs::update( $job_id, [ 'status' => YSImportJobs::STATUS_RUNNING ] );
		}
		$total  = (int) ( $job['total'] ?? 0 );
		$chunk  = max( 1, (int) ( $job['chunk'] ?? self::CHUNK ) );
		$opts   = (array) ( $job['options'] ?? [] );
		$opts   = YSWooImportPlanner::options( $opts );
		$budget = (float) apply_filters( 'ys_mcp_import_time_budget', self::TIME_BUDGET );
		$start  = microtime( true );
		$cursor = (int) ( $state['cursor'] ?? 0 );
		$state['runs'] = (int) ( $state['runs'] ?? 0 ) + 1;
		$rows   = null;
		$res    = null;
		$loaded = -1;
		$more   = false;
		$done   = 0;
		while ( $cursor < $total ) {
			if ( YSImportJobs::cancelled( $job_id ) ) {
				return false;
			}
			if ( $done > 0 && microtime( true ) - $start > $budget ) { // 每次至少做一列。
				$more = true;
				break;
			}
			$n = intdiv( $cursor, $chunk );
			if ( $n !== $loaded ) {
				$rows   = YSImportJobs::part( $job_id, 'c' . $n );
				$rows   = is_array( $rows ) ? array_values( $rows ) : [];
				$res    = YSImportJobs::part( $job_id, 'r' . $n );
				$res    = is_array( $res ) ? $res : [];
				$loaded = $n;
			}
			$item   = $rows[ $cursor - $n * $chunk ] ?? null;
			$result = is_array( $item ) ? self::one( $job_id, $item, $opts, (array) ( $state['skus'] ?? [] ), $state ) : [
				'row'        => 0,
				'action'     => 'failed',
				'product_id' => null,
				'sku'        => '',
				'name'       => '',
				'errors'     => [ '這一列的資料不見了。' ],
				'warnings'   => [],
			];
			$res[ $cursor - $n * $chunk ] = $result;
			$key                          = in_array( $result['action'], [ 'created', 'updated', 'skipped', 'failed' ], true ) ? $result['action'] : 'failed';
			$state['counts'][ $key ]      = (int) ( $state['counts'][ $key ] ?? 0 ) + 1;
			++$cursor;
			++$done;
			$state['cursor'] = $cursor;
			YSImportJobs::set_part( $job_id, 'r' . $n, $res );
			YSImportJobs::set_part( $job_id, 's', $state );
			YSImportLock::refresh( $lock_name, $token, self::LOCK_TTL );
		}
		if ( ! $more && $cursor >= $total ) {
			// 延後的關聯商品：整個檔案寫完再補。
			foreach ( (array) ( $state['deferred'] ?? [] ) as $pid => $links ) {
				$missing = YSWooImportLinks::apply_deferred( (int) $pid, (array) $links );
				if ( [] !== $missing ) {
					YSImportJobs::update( $job_id, [ 'note' => '有關聯商品找不到（那幾列沒有寫成功）：' . implode( '、', array_slice( $missing, 0, 20 ) ) ] );
				}
			}
			$state['deferred']  = [];
			$state['rows_done'] = true;
			YSImportJobs::set_part( $job_id, 's', $state );
			YSImportJobs::maybe_finish( $job_id );
		}
		return $more;
	}

	/**
	 * 一列：規劃、寫入、記圖片與延後的關聯。
	 *
	 * @param string               $job_id 工作 id。
	 * @param array<string, mixed> $item   { line, vlines, row, error }。
	 * @param array<string, mixed> $opts   options()。
	 * @param array<string, bool>  $skus   整個檔案的 SKU。
	 * @param array<string, mixed> $state  （傳址）進度。
	 * @return array<string, mixed>
	 */
	private static function one( string $job_id, array $item, array $opts, array $skus, array &$state ): array {
		$line = (int) ( $item['line'] ?? 0 );
		if ( '' !== (string) ( $item['error'] ?? '' ) ) {
			return [
				'row'        => $line,
				'action'     => 'failed',
				'product_id' => null,
				'sku'        => is_string( $item['row']['sku'] ?? null ) ? $item['row']['sku'] : '',
				'name'       => is_string( $item['row']['name'] ?? null ) ? mb_substr( $item['row']['name'], 0, 80 ) : '',
				'errors'     => [ (string) $item['error'] ],
				'warnings'   => [],
			];
		}
		try {
			$plan = YSWooImportPlanner::plan(
				[ (array) ( $item['row'] ?? [] ) ],
				$opts,
				[
					'lines'          => [ $line ],
					'file_skus'      => $skus,
					'no_total_limit' => true,
				]
			);
			$res  = YSWooImportWriter::write( $plan['rows'][0], static fn(): string => $job_id );
		} catch ( \Throwable $e ) {
			YSImportImageJob::log( '匯入第 ' . $line . ' 行時出錯：' . get_class( $e ) );
			$res = [
				'row'           => $line,
				'action'        => 'failed',
				'product_id'    => 0,
				'sku'           => '',
				'name'          => '',
				'errors'        => [ '處理這一列時出錯（' . get_class( $e ) . '）。' ],
				'warnings'      => [],
				'image_objects' => [],
				'deferred'      => [],
			];
		}
		if ( [] !== $res['image_objects'] ) {
			YSImportImageJob::start( $job_id, $res['image_objects'] );
		}
		if ( [] !== $res['deferred'] && (int) $res['product_id'] > 0 ) {
			$state['deferred'][ (int) $res['product_id'] ] = $res['deferred'];
		}
		$vlines = array_map( 'intval', (array) ( $item['vlines'] ?? [] ) );
		$fix    = static function ( string $msg ) use ( $vlines ): string {
			return (string) preg_replace_callback(
				'/variations\[(\d+)\]/',
				static fn( array $m ): string => isset( $vlines[ (int) $m[1] ] ) ? $m[0] . '（第 ' . $vlines[ (int) $m[1] ] . ' 行）' : $m[0],
				$msg
			);
		};
		return [
			'row'        => $line,
			'action'     => (string) $res['action'],
			'product_id' => (int) $res['product_id'] > 0 ? (int) $res['product_id'] : null,
			'sku'        => (string) $res['sku'],
			'name'       => (string) $res['name'],
			'errors'     => array_values( array_map( $fix, array_slice( (array) $res['errors'], 0, 20 ) ) ),
			'warnings'   => array_values( array_map( $fix, array_slice( (array) $res['warnings'], 0, 20 ) ) ),
		];
	}
}
