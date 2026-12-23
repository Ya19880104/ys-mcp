<?php
/**
 * 檔案匯入的背景執行者（YSImportJobs::RUNNERS 的 woocommerce-products）。
 *
 * 每次執行（一段）：拿 run_<工作> 鎖 → 確認建立工作的代理還有效（撤銷、停用就取消並記原因）→ 用建立工作的帳號 →
 * 清掉中斷留下的半成品、重讀分類索引 → 從游標往下一列一列「規劃 → 比對核准時的指紋 → 寫入」（YSWooImportPlanner、YSWooImportWriter；
 * 權限、HTML 檢查、核准規則跟 products-import 一樣）→ 時間預算快用完就停、回 true 讓 YSImportJobs 排下一次接著跑。
 *
 * 進度怎麼存（審查 4、7）：
 * - `w`（很小）：每列寫入前記「進行中的列＋第幾次」，寫完記這一列的結果；
 * - `r<段>`（這一段每列的結果）與 `s`（游標、計數、延後的關聯）：每 FLUSH_ROWS 列、每 FLUSH_SECONDS 秒、換段與這次結束時才存，
 *   存完把 `w` 清成從新游標開始；
 * - `k`：整個檔案的 SKU，建立工作時存一次，這裡只讀。
 * 程序被砍掉：下一段開始時把 `w` 裡已經做完的列補進結果；`w` 記著進行中的那一列 → 這是第 2 次碰到它，
 * 不重試、標失敗並往下（新建到一半的商品由半成品標記清掉；更新到一半的商品請人確認）。
 * 開始一列前估這一列要多久（每個物件（商品、變體）平均秒數 × 物件數），會超過時間預算就留到下一段。
 * 任何進度寫不進資料庫就停下來、把工作標成失敗。取消了就停。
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

	/** 每幾列存一次進度。 */
	public const FLUSH_ROWS = 5;

	/** 每幾秒存一次進度。 */
	public const FLUSH_SECONDS = 5;

	/** 還沒有量到速度時，每個物件（商品、變體）先估幾秒。 */
	private const DEFAULT_OBJECT_SECONDS = 0.5;

	/** 程序中斷後不重試的那一列的訊息。 */
	public const INTERRUPTED = '上次處理這一列時程序中斷（可能逾時或記憶體不足），為了不重複寫入沒有重試。';

	/** 上一段處理這一列時工作的鎖被拿走而停下（不是中斷）的訊息開頭。 */
	public const LOCK_LOST = '上次處理這一列時，資料庫放掉了匯入工作的鎖、又被別的程序拿走（拿不回來），那一段停在這一列，為了不重複寫入沒有重試。';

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
		$token     = YSImportLock::acquire( $lock_name );
		if ( '' === $token ) {
			return false; // 別的程序正在跑；看門狗會確認。
		}
		try {
			// 每段開始確認代理還有效（審查 14）。
			if ( YSImportJobs::stop_if_agent_gone( $job_id, $job ) ) {
				return false;
			}
			$restore_user = get_current_user_id();
			$owner        = (int) ( $job['user_id'] ?? 0 );
			if ( $owner > 0 && $owner !== $restore_user ) {
				wp_set_current_user( $owner );
			}
			$purge = class_exists( YSCachePurger::class );
			if ( $purge ) {
				YSCachePurger::begin( YSCachePurger::OPTIONS_GLOBAL );
			}
			try {
				YSWooImportTerms::forget(); // 別的程序可能改過分類。
				YSWooImportPartial::clean();
				// 清半成品時會拿列鎖：舊版資料庫可能放掉工作的鎖，拿不回來（別的程序接手了）就不做。
				if ( ! self::keep_lock( $lock_name, $token ) ) {
					return false;
				}
				return self::run_locked( $job_id, $job, $lock_name, $token );
			} finally {
				if ( $purge ) {
					YSCachePurger::end( true );
				}
				if ( $owner > 0 && $owner !== $restore_user ) {
					wp_set_current_user( $restore_user );
				}
			}
		} finally {
			YSImportLock::release( $lock_name, $token );
		}
	}

	/**
	 * run() 的本體（拿著鎖、已經是工作帳號）。
	 *
	 * @param string               $job_id    工作 id。
	 * @param array<string, mixed> $job       工作紀錄。
	 * @param string               $lock_name 工作的鎖（run_<工作 id>）。
	 * @param string               $token     （傳址）工作的鎖的代號（拿回來時換新的）。
	 */
	private static function run_locked( string $job_id, array $job, string $lock_name, string &$token ): bool {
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
		$run = [
			'job'     => $job_id,
			'total'   => (int) ( $job['total'] ?? 0 ),
			'chunk'   => max( 1, (int) ( $job['chunk'] ?? self::CHUNK ) ),
			'state'   => $state,
			'loaded'  => -1,
			'rows'    => [],
			'res'     => [],
			'dirty'   => false,
			'journal' => [],
		];
		$run['state']['runs'] = (int) ( $state['runs'] ?? 0 ) + 1;

		// 上次中斷：補回 w 裡做完的列；進行中的那一列不重試。
		if ( ! self::recover( $run ) ) {
			return self::write_failed( $job_id );
		}

		$opts    = YSWooImportPlanner::options( (array) ( $job['options'] ?? [] ) );
		$skus    = YSImportJobs::part( $job_id, 'k' );
		$skus    = is_array( $skus ) ? $skus : [];
		$budget  = (float) apply_filters( 'ys_mcp_import_time_budget', self::TIME_BUDGET );
		$start   = microtime( true );
		$flushed = $start;
		$done    = 0;
		$objects = 0;
		$spent   = 0.0;
		$more    = false;
		while ( (int) $run['state']['cursor'] < $run['total'] ) {
			if ( YSImportJobs::cancelled( $job_id ) ) {
				self::flush( $run );
				return false;
			}
			$cursor = (int) $run['state']['cursor'];
			if ( ! self::load_chunk( $run, intdiv( $cursor, $run['chunk'] ) ) ) {
				return self::write_failed( $job_id );
			}
			$item = $run['rows'][ $cursor - $run['loaded'] * $run['chunk'] ] ?? null;
			// 時間預算：每次至少做一列；之後估這一列要多久，會超過就留到下一段。
			if ( $done > 0 ) {
				$per      = $objects > 0 ? $spent / $objects : self::DEFAULT_OBJECT_SECONDS;
				$estimate = $per * self::objects_in( $item );
				if ( microtime( true ) - $start + $estimate > $budget ) {
					$more = true;
					break;
				}
			}
			// 寫入前記下進行中的列（程序被砍掉時，下一段靠它知道這一列做到一半）。
			$run['journal']['inflight'] = $cursor;
			$run['journal']['attempts'] = 1;
			if ( ! self::save_journal( $run ) ) {
				return self::write_failed( $job_id );
			}
			$t      = microtime( true );
			$result = is_array( $item ) ? self::one( $job_id, $item, $opts, $skus, $deferred ) : [
				'row'        => 0,
				'action'     => 'failed',
				'product_id' => null,
				'sku'        => '',
				'name'       => '',
				'errors'     => [ '這一列的資料不見了。' ],
				'warnings'   => [],
			];
			// 這一列拿鎖時，舊版資料庫可能放掉了工作的鎖（YSImportLock::FAIL_LOST，那一列已經當失敗、訊息照實說）：拿得回來就照常記結果、
			// 繼續；拿不回來（別的程序拿走、接手這個工作）就停下，不再寫進度（免得兩個程序同時寫），只把這一列當時的結果留給下一段照實說。
			if ( ! self::keep_lock( $lock_name, $token ) ) {
				self::note_lock_lost( $job_id, $item, $result );
				return false;
			}
			$spent   += microtime( true ) - $t;
			$objects += self::objects_in( $item );
			++$done;
			$entry = [
				'i' => $cursor,
				'r' => $result,
			];
			if ( isset( $deferred ) && [] !== $deferred ) {
				$entry['d'] = $deferred;
			}
			unset( $deferred );
			self::apply_entry( $run, $entry );
			$run['journal']['inflight'] = null;
			$run['journal']['done'][]  = $entry;
			if ( ! self::save_journal( $run ) ) {
				return self::write_failed( $job_id );
			}
			$boundary = 0 === (int) $run['state']['cursor'] % $run['chunk'];
			if ( $boundary || count( $run['journal']['done'] ) >= self::FLUSH_ROWS || microtime( true ) - $flushed >= self::FLUSH_SECONDS ) {
				if ( ! self::flush( $run ) ) {
					return self::write_failed( $job_id );
				}
				$flushed = microtime( true );
			}
		}
		if ( ! $more && (int) $run['state']['cursor'] >= $run['total'] ) {
			// 延後的關聯商品：整個檔案寫完再補。
			foreach ( (array) ( $run['state']['deferred'] ?? [] ) as $pid => $links ) {
				$missing = YSWooImportLinks::apply_deferred( (int) $pid, (array) $links );
				if ( [] !== $missing ) {
					YSImportJobs::update( $job_id, [ 'note' => '有關聯商品找不到（那幾列沒有寫成功）：' . implode( '、', array_slice( $missing, 0, 20 ) ) ] );
				}
			}
			$run['state']['deferred']  = [];
			$run['state']['rows_done'] = true;
			$run['dirty']              = true;
		}
		if ( ! self::flush( $run ) ) {
			return self::write_failed( $job_id );
		}
		if ( ! empty( $run['state']['rows_done'] ) ) {
			YSImportJobs::maybe_finish( $job_id );
		}
		return $more;
	}

	/**
	 * 上次中斷的接續：w 的起點跟 s 的游標一樣才算數（不一樣＝w 是存進度之前的舊紀錄）。
	 *
	 * @param array<string, mixed> $run （傳址）執行狀態。
	 * @return bool 寫得進資料庫。
	 */
	private static function recover( array &$run ): bool {
		$journal = YSImportJobs::part( $run['job'], 'w' );
		$cursor  = (int) ( $run['state']['cursor'] ?? 0 );
		$run['journal'] = [
			'base'     => $cursor,
			'inflight' => null,
			'attempts' => 0,
			'done'     => [],
		];
		if ( ! is_array( $journal ) || (int) ( $journal['base'] ?? -1 ) !== $cursor ) {
			return true;
		}
		$touched = false;
		foreach ( (array) ( $journal['done'] ?? [] ) as $entry ) {
			if ( ! is_array( $entry ) || (int) ( $entry['i'] ?? -1 ) !== (int) $run['state']['cursor'] ) {
				break;
			}
			if ( ! self::load_chunk( $run, intdiv( (int) $entry['i'], $run['chunk'] ) ) ) {
				return false;
			}
			self::apply_entry( $run, $entry );
			$touched = true;
		}
		$inflight = $journal['inflight'] ?? null;
		if ( null !== $inflight && (int) $inflight === (int) $run['state']['cursor'] && (int) $inflight < $run['total'] ) {
			// 第 2 次碰到這一列：不重試，標失敗（半成品在 run() 開頭已經核對、通過的移到垃圾桶）。
			if ( ! self::load_chunk( $run, intdiv( (int) $inflight, $run['chunk'] ) ) ) {
				return false;
			}
			$item  = $run['rows'][ (int) $inflight - $run['loaded'] * $run['chunk'] ] ?? [];
			$line  = (int) ( $item['line'] ?? 0 );
			$entry = [
				'i' => (int) $inflight,
				'r' => [
					'row'        => (int) ( $item['line'] ?? 0 ),
					'action'     => 'failed',
					'product_id' => null,
					'sku'        => is_string( $item['row']['sku'] ?? null ) ? $item['row']['sku'] : '',
					'name'       => is_string( $item['row']['name'] ?? null ) ? mb_substr( $item['row']['name'], 0, 80 ) : '',
					'errors'     => [ self::interrupted_message( $run['job'], $line ) ],
					'warnings'   => [],
				],
			];
			self::apply_entry( $run, $entry );
			YSImportImageJob::log( "匯入工作 {$run['job']}：第 " . (int) ( $item['line'] ?? 0 ) . ' 行上次處理時程序中斷，標失敗不重試。' );
			$touched = true;
		}
		return ! $touched || self::flush( $run );
	}

	/**
	 * 中斷那一列的訊息（W4）：照 clean() 記在工作紀錄的結果說清了哪些；沒有紀錄就不說清了什麼
	 *（中斷可能在這一列開始寫之前，也可能寫了一部分）。
	 *
	 * @param string $job_id 工作 id。
	 * @param int    $line   行號。
	 */
	private static function interrupted_message( string $job_id, int $line ): string {
		$x       = YSImportJobs::part( $job_id, YSWooImportPartial::outcome_part( $line ) );
		$trashed = is_array( $x ) ? array_map( 'intval', (array) ( $x['trashed'] ?? [] ) ) : [];
		$kept    = is_array( $x ) ? array_map( 'intval', (array) ( $x['kept'] ?? [] ) ) : [];
		$lock    = is_array( $x ) ? array_values( array_filter( array_map( 'strval', (array) ( $x['lock'] ?? [] ) ), 'strlen' ) ) : [];
		if ( [] !== $lock ) {
			// 上一段不是中斷，是工作的鎖被拿走而停下（note_lock_lost()）：照當時這一列的結果說。
			$msg = self::LOCK_LOST . '當時這一列的結果：' . implode( ' ', $lock );
			if ( [] !== $trashed ) {
				$msg .= '這一列新建到一半的商品或變體已移到垃圾桶：#' . implode( '、#', $trashed ) . '。';
			}
			return $msg . '請到後台確認後，再把這一列單獨匯入。';
		}
		$msg = self::INTERRUPTED;
		if ( [] !== $trashed ) {
			$msg .= '這一列新建到一半的商品或變體已移到垃圾桶：#' . implode( '、#', $trashed ) . '。';
		}
		if ( [] !== $kept ) {
			$msg .= '#' . implode( '、#', $kept ) . ' 帶著這一列的半成品標記，但核對沒過（中斷之後被改過或紀錄不完整），留著沒動。';
		}
		if ( [] === $trashed && [] === $kept ) {
			$msg .= '沒有留下寫到哪一步的紀錄：可能還沒開始寫，也可能寫了一部分。';
		}
		return $msg . '如果這一列是更新既有商品，可能沒改或只改了一部分；請到後台確認後，再把這一列單獨匯入。';
	}

	/**
	 * 確認還拿著工作的鎖；拿別的鎖時被舊版資料庫放掉了（YSImportLock::FAIL_LOST）就馬上拿回來（不等）。
	 *
	 * @param string $lock_name 工作的鎖。
	 * @param string $token     （傳址）代號；拿回來時換新的，拿不回來時變空字串。
	 * @return bool 還拿著（或拿回來了）。
	 */
	private static function keep_lock( string $lock_name, string &$token ): bool {
		if ( YSImportLock::refresh( $lock_name, $token ) ) {
			return true;
		}
		$token = YSImportLock::acquire( $lock_name );
		if ( '' === $token ) {
			return false;
		}
		YSImportImageJob::log( '匯入工作的鎖被資料庫放掉後拿回來了（' . $lock_name . '），繼續。' );
		return true;
	}

	/**
	 * 工作的鎖被拿走、這一段停在這一列：把這一列當時的結果記在工作紀錄（x<行號> 的 lock），下一段照實說（interrupted_message()）。
	 * 只寫這一列自己的附屬資料，不碰進度（s、w）：接手的程序會自己寫。
	 *
	 * @param string               $job_id 工作 id。
	 * @param mixed                $item   這一列（{line, row}）。
	 * @param array<string, mixed> $result 這一列的結果。
	 */
	private static function note_lock_lost( string $job_id, $item, array $result ): void {
		$line = is_array( $item ) ? (int) ( $item['line'] ?? 0 ) : 0;
		$part = YSWooImportPartial::outcome_part( $line );
		$x    = YSImportJobs::part( $job_id, $part );
		$x    = is_array( $x ) ? $x : [];
		$errs = array_values( array_filter( array_map( 'strval', (array) ( $result['errors'] ?? [] ) ), 'strlen' ) );
		$x['lock'] = [] !== $errs ? $errs : [ YSWooImportWriter::LOCK_LOST ];
		YSImportJobs::set_part( $job_id, $part, $x );
		YSImportImageJob::log( "匯入工作 {$job_id}：第 {$line} 行拿鎖時，資料庫放掉了工作的鎖、又被別的程序拿走，這一段停在這一列。" );
	}

	/**
	 * 把一列的結果算進進度（結果、計數、延後的關聯、游標）。
	 *
	 * @param array<string, mixed> $run   （傳址）執行狀態（那一段已經讀進來）。
	 * @param array<string, mixed> $entry { i, r, d? }。
	 */
	private static function apply_entry( array &$run, array $entry ): void {
		$i      = (int) $entry['i'];
		$result = (array) $entry['r'];
		$run['res'][ $i - $run['loaded'] * $run['chunk'] ] = $result;
		$key = in_array( $result['action'] ?? '', [ 'created', 'updated', 'skipped', 'failed' ], true ) ? (string) $result['action'] : 'failed';
		$run['state']['counts'][ $key ] = (int) ( $run['state']['counts'][ $key ] ?? 0 ) + 1;
		foreach ( (array) ( $entry['d'] ?? [] ) as $pid => $links ) {
			$run['state']['deferred'][ (int) $pid ] = $links;
		}
		$run['state']['cursor'] = $i + 1;
		$run['dirty']           = true;
	}

	/**
	 * 讀第 n 段的列與結果（換段前先把上一段的結果存掉）。
	 *
	 * @param array<string, mixed> $run （傳址）執行狀態。
	 * @param int                  $n   第幾段。
	 * @return bool 寫得進資料庫。
	 */
	private static function load_chunk( array &$run, int $n ): bool {
		if ( $n === $run['loaded'] ) {
			return true;
		}
		if ( $run['loaded'] >= 0 && $run['dirty'] && ! self::flush( $run ) ) {
			return false;
		}
		$rows          = YSImportJobs::part( $run['job'], 'c' . $n );
		$res           = YSImportJobs::part( $run['job'], 'r' . $n );
		$run['rows']   = is_array( $rows ) ? array_values( $rows ) : [];
		$run['res']    = is_array( $res ) ? $res : [];
		$run['loaded'] = $n;
		return true;
	}

	/**
	 * 存進度：這一段的結果 r<n> → s → 把 w 清成從新游標開始（順序不能換：中途被砍掉時 w 的起點對不上 s 就不會重複算）。
	 *
	 * @param array<string, mixed> $run （傳址）執行狀態。
	 * @return bool 寫得進資料庫。
	 */
	private static function flush( array &$run ): bool {
		if ( ! $run['dirty'] ) {
			return true;
		}
		$ok = $run['loaded'] < 0 || YSImportJobs::set_part( $run['job'], 'r' . $run['loaded'], $run['res'] );
		$ok = $ok && YSImportJobs::set_part( $run['job'], 's', $run['state'] );
		if ( ! $ok ) {
			return false;
		}
		$run['journal'] = [
			'base'     => (int) $run['state']['cursor'],
			'inflight' => null,
			'attempts' => 0,
			'done'     => [],
		];
		$run['dirty'] = false;
		return self::save_journal( $run );
	}

	/**
	 * 存 w。
	 *
	 * @param array<string, mixed> $run 執行狀態。
	 */
	private static function save_journal( array $run ): bool {
		return YSImportJobs::set_part( $run['job'], 'w', $run['journal'] );
	}

	/**
	 * 進度寫不進資料庫：停下來，盡量把工作標成失敗。
	 *
	 * @param string $job_id 工作 id。
	 */
	private static function write_failed( string $job_id ): bool {
		YSImportImageJob::log( "匯入工作 {$job_id}：進度寫不進資料庫，工作停止。" );
		YSImportJobs::mark_finished( $job_id, YSImportJobs::STATUS_FAILED, '進度寫不進資料庫（資料表 ' . YSImportJobs::table() . '），工作停止；已經寫好的商品留著，請看 WooCommerce → 狀態 → 記錄（來源 ys-mcp-import）。' );
		return false;
	}

	/**
	 * 一列有幾個物件（商品＋變體；估時間用）。
	 *
	 * @param mixed $item 一列。
	 */
	private static function objects_in( $item ): int {
		$v = is_array( $item ) && is_array( $item['row']['variations'] ?? null ) ? count( $item['row']['variations'] ) : 0;
		return 1 + $v;
	}

	/**
	 * 一列：規劃、比對核准時的指紋、寫入、記圖片。
	 *
	 * @param string               $job_id   工作 id。
	 * @param array<string, mixed> $item     { line, vlines, row, error, expect? }。
	 * @param array<string, mixed> $opts     options()。
	 * @param array<string, bool>  $skus     整個檔案的 SKU。
	 * @param array<int, mixed>    $deferred （傳出）這一列延後的關聯（商品 id => 關聯）。
	 * @return array<string, mixed>
	 */
	private static function one( string $job_id, array $item, array $opts, array $skus, &$deferred ): array {
		$deferred = [];
		$line     = (int) ( $item['line'] ?? 0 );
		$fail     = static fn( array $errors ): array => [
			'row'        => $line,
			'action'     => 'failed',
			'product_id' => null,
			'sku'        => is_string( $item['row']['sku'] ?? null ) ? $item['row']['sku'] : '',
			'name'       => is_string( $item['row']['name'] ?? null ) ? mb_substr( $item['row']['name'], 0, 80 ) : '',
			'errors'     => $errors,
			'warnings'   => [],
		];
		if ( '' !== (string) ( $item['error'] ?? '' ) ) {
			return $fail( [ (string) $item['error'] ] );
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
			$p = $plan['rows'][0];
			// 核准時的比對指紋（審查 3）：對不上就不寫。
			if ( isset( $item['expect'] ) && 'error' !== $p['action'] ) {
				$now = YSWooImportPlanner::fingerprint( $p, false );
				if ( $now !== (string) $item['expect'] ) {
					return $fail( [ YSWooImportApproval::mismatch( (string) $item['expect'], $now ) ] );
				}
			}
			$res = YSWooImportWriter::write( $p, static fn(): string => $job_id, YSWooImportPartial::job_tag( $job_id, $line ) );
		} catch ( \Throwable $e ) {
			return $fail( [ '處理這一列時出錯（' . YSWooImportWriter::message( $e ) . '）。' ] );
		}
		if ( [] !== $res['image_objects'] ) {
			YSImportImageJob::start( $job_id, $res['image_objects'] );
		}
		if ( [] !== $res['deferred'] && (int) $res['product_id'] > 0 ) {
			$deferred[ (int) $res['product_id'] ] = $res['deferred'];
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
		] + ( [] !== $res['notes'] ? [ 'notes' => array_values( array_map( $fix, array_slice( $res['notes'], 0, 20 ) ) ) ] : [] );
	}
}
