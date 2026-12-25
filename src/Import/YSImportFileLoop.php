<?php
/**
 * 檔案匯入的背景執行：跑一段（跟匯入什麼無關的部分；每一列怎麼處理由 YSImportFileRows 的子類別決定）。
 *
 * 每次執行（一段）：拿工作的鎖 → 確認建立工作的代理還有效（撤銷、停用就取消並記原因）→ 用建立工作的帳號 →
 * 子類別的準備 → 從游標往下一列一列處理 → 時間預算快用完就停、回 true 讓 YSImportJobs 排下一次接著跑。
 *
 * 進度怎麼存：
 * - `w`（很小）：每列處理前記「進行中的列＋第幾次」，做完記這一列的結果；
 * - `r<段>`（這一段每列的結果）與 `s`（游標、計數、延後的事）：每 FLUSH_ROWS 列、每 FLUSH_SECONDS 秒、換段與這次結束時才存，
 *   存完把 `w` 清成從新游標開始。
 * 程序被砍掉：下一段開始時把 `w` 裡已經做完的列補進結果；`w` 記著進行中的那一列 → 這是第 2 次碰到它，不重試（結果由子類別照實說）、往下。
 * 開始一列前估這一列要多久（平均秒數 × 子類別說的倍數），會超過時間預算就留到下一段。
 * 子類別也可以說「這一列還沒寫入、留到下一段」（圖片下載完就沒時間了）：換過的內容存回 `c<段>`，下一段從這一列開始。
 * 任何進度寫不進資料庫就停下來、把工作標成失敗。取消了就停。全部跑完標記 rows_done；圖片下載完工作才算結束。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

use YangSheep\MCP\Tools\YSCachePurger;

defined( 'ABSPATH' ) || exit;

final class YSImportFileLoop {

	/** 每段幾列（建立工作時切好）。 */
	public const CHUNK = 25;

	/** 每次執行的時間預算（秒；filter ys_mcp_import_time_budget）。 */
	public const TIME_BUDGET = 20;

	/** 每幾列存一次進度。 */
	public const FLUSH_ROWS = 5;

	/** 每幾秒存一次進度。 */
	public const FLUSH_SECONDS = 5;

	/** 還沒有量到速度時，每個物件（商品、規格、圖片）先估幾秒。 */
	private const DEFAULT_OBJECT_SECONDS = 0.5;

	/**
	 * 跑一段。
	 *
	 * @param YSImportFileRows $rows 怎麼處理一列。
	 * @return bool 還沒做完（要再排一次）。
	 */
	public static function run( YSImportFileRows $rows ): bool {
		$job_id = $rows->job_id;
		$job    = YSImportJobs::get( $job_id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) || ! empty( $job['cancelled'] ) ) {
			return false;
		}
		$lock_name = $rows::lock_name( $job_id );
		$token     = YSImportLock::acquire( $lock_name );
		if ( '' === $token ) {
			$rows->busy();
			return false; // 別的程序正在跑；看門狗會確認。
		}
		try {
			// 每段開始確認代理還有效。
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
				$rows->prepare();
				// 準備時可能拿別的鎖：舊版資料庫會放掉工作的鎖，拿不回來（別的程序接手了）就不做。
				if ( ! self::keep_lock( $lock_name, $token ) ) {
					return false;
				}
				return self::run_locked( $rows, $job, $lock_name, $token );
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
	 * @param YSImportFileRows     $rows      怎麼處理一列。
	 * @param array<string, mixed> $job       工作紀錄。
	 * @param string               $lock_name 工作的鎖。
	 * @param string               $token     （傳址）工作的鎖的代號（拿回來時換新的）。
	 */
	private static function run_locked( YSImportFileRows $rows, array $job, string $lock_name, string &$token ): bool {
		$job_id = $rows->job_id;
		$state  = YSImportJobs::part( $job_id, 's' );
		if ( ! is_array( $state ) ) {
			YSImportJobs::mark_finished( $job_id, YSImportJobs::STATUS_FAILED, '工作的進度資料不見了。' );
			return false;
		}
		if ( ! empty( $state['rows_done'] ) ) {
			YSImportJobs::maybe_finish( $job_id );
			return false;
		}
		if ( YSImportJobs::STATUS_QUEUED === ( $job['status'] ?? '' ) ) {
			YSImportJobs::update(
				$job_id,
				[
					'status' => YSImportJobs::STATUS_RUNNING,
					'began'  => gmdate( 'Y-m-d H:i:s' ), // 查進度時用來估還要多久（排隊的時間不算）。
				]
			);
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
		if ( ! self::recover( $run, $rows ) ) {
			return self::write_failed( $rows );
		}

		$rows->open( $job );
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
				return self::write_failed( $rows );
			}
			$at   = $cursor - $run['loaded'] * $run['chunk'];
			$item = $run['rows'][ $at ] ?? null;
			// 時間預算：每次至少做一列；之後估這一列要多久，會超過就留到下一段。
			if ( $done > 0 ) {
				$per      = $objects > 0 ? $spent / $objects : self::DEFAULT_OBJECT_SECONDS;
				$estimate = $per * $rows->weight( $item );
				if ( microtime( true ) - $start + $estimate > $budget ) {
					$more = true;
					break;
				}
			}
			// 處理前記下進行中的列（程序被砍掉時，下一段靠它知道這一列做到一半）。
			$run['journal']['inflight'] = $cursor;
			$run['journal']['attempts'] = 1;
			if ( ! self::save_journal( $run ) ) {
				return self::write_failed( $rows );
			}
			$t      = microtime( true );
			$out    = is_array( $item ) ? $rows->row( $item, $start + $budget ) : [ 'result' => $rows->failed( [], [ '這一列的資料不見了。' ] ) ];
			$again  = $out['again'] ?? null;
			$result = (array) ( $out['result'] ?? $rows->failed( (array) $item, [ '處理這一列時停在半路。' ] ) );
			// 這一列拿鎖時，舊版資料庫可能放掉了工作的鎖（YSImportLock::FAIL_LOST，那一列已經當失敗、訊息照實說）：拿得回來就照常記結果、
			// 繼續；拿不回來（別的程序拿走、接手這個工作）就停下，不再寫進度（免得兩個程序同時寫），只把這一列當時的結果留給下一段照實說。
			if ( ! self::keep_lock( $lock_name, $token ) ) {
				$rows->lock_lost( $item, $result );
				return false;
			}
			if ( is_array( $again ) ) {
				// 還沒寫入，留到下一段：換過的內容存回去，進行中的紀錄拿掉（這不是中斷）。
				$run['rows'][ $at ]         = $again;
				$run['journal']['inflight'] = null;
				if ( ! YSImportJobs::set_part( $job_id, 'c' . $run['loaded'], $run['rows'] ) || ! self::save_journal( $run ) ) {
					return self::write_failed( $rows );
				}
				$run['dirty'] = true; // 執行次數也要存（下一次排程的參數）。
				$more         = true;
				break;
			}
			$spent   += microtime( true ) - $t;
			$objects += $rows->weight( $item );
			++$done;
			$entry = [
				'i' => $cursor,
				'r' => $result,
			];
			if ( [] !== ( $out['deferred'] ?? [] ) ) {
				$entry['d'] = $out['deferred'];
			}
			self::apply_entry( $run, $entry );
			$run['journal']['inflight'] = null;
			$run['journal']['done'][]  = $entry;
			if ( ! self::save_journal( $run ) ) {
				return self::write_failed( $rows );
			}
			$boundary = 0 === (int) $run['state']['cursor'] % $run['chunk'];
			if ( $boundary || count( $run['journal']['done'] ) >= self::FLUSH_ROWS || microtime( true ) - $flushed >= self::FLUSH_SECONDS ) {
				if ( ! self::flush( $run ) ) {
					return self::write_failed( $rows );
				}
				$flushed = microtime( true );
			}
		}
		if ( ! $more && (int) $run['state']['cursor'] >= $run['total'] ) {
			$rows->finish( (array) ( $run['state']['deferred'] ?? [] ) );
			$run['state']['deferred']  = [];
			$run['state']['rows_done'] = true;
			$run['dirty']              = true;
		}
		if ( ! self::flush( $run ) ) {
			return self::write_failed( $rows );
		}
		if ( ! empty( $run['state']['rows_done'] ) ) {
			YSImportJobs::maybe_finish( $job_id );
		}
		return $more;
	}

	/**
	 * 上次中斷的接續：w 的起點跟 s 的游標一樣才算數（不一樣＝w 是存進度之前的舊紀錄）。
	 *
	 * @param array<string, mixed> $run  （傳址）執行狀態。
	 * @param YSImportFileRows     $rows 怎麼處理一列。
	 * @return bool 寫得進資料庫。
	 */
	private static function recover( array &$run, YSImportFileRows $rows ): bool {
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
			// 第 2 次碰到這一列：不重試。
			if ( ! self::load_chunk( $run, intdiv( (int) $inflight, $run['chunk'] ) ) ) {
				return false;
			}
			$item   = (array) ( $run['rows'][ (int) $inflight - $run['loaded'] * $run['chunk'] ] ?? [] );
			$result = $rows->interrupted( $item );
			self::apply_entry(
				$run,
				[
					'i' => (int) $inflight,
					'r' => $result,
				]
			);
			YSImportImageJob::log( "匯入工作 {$run['job']}：第 " . (int) ( $item['line'] ?? 0 ) . ' 行上次處理時程序中斷，' . ( 'failed' === ( $result['action'] ?? '' ) ? '標失敗' : '' ) . '不重試。' );
			$touched = true;
		}
		return ! $touched || self::flush( $run );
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
	 * 把一列的結果算進進度（結果、計數、延後的事、游標）。算哪幾種結果＝建立工作時計數裡有的那幾種，其他的算失敗。
	 *
	 * @param array<string, mixed> $run   （傳址）執行狀態（那一段已經讀進來）。
	 * @param array<string, mixed> $entry { i, r, d? }。
	 */
	private static function apply_entry( array &$run, array $entry ): void {
		$i      = (int) $entry['i'];
		$result = (array) $entry['r'];
		$action = (string) ( $result['action'] ?? '' );
		$known  = array_merge( YSImportFileJob::ACTIONS, array_keys( (array) ( $run['state']['counts'] ?? [] ) ) );
		$key    = in_array( $action, $known, true ) ? $action : 'failed';
		$run['res'][ $i - $run['loaded'] * $run['chunk'] ] = $result;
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
	 * @param YSImportFileRows $rows 怎麼處理一列。
	 */
	private static function write_failed( YSImportFileRows $rows ): bool {
		YSImportImageJob::log( "匯入工作 {$rows->job_id}：進度寫不進資料庫，工作停止。" );
		YSImportJobs::mark_finished( $rows->job_id, YSImportJobs::STATUS_FAILED, $rows->write_failed() );
		return false;
	}
}
