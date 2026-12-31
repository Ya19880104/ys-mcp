<?php
/**
 * UpdraftPlus 只備份資料庫的工作（1.1.0）：派工、背景執行、查進度、找可以引用的最近備份
 *
 * 為什麼不在 MCP 請求裡直接備份：UpdraftPlus 的 boot_backup() 在呼叫它的行程裡跑完整個備份，中途不能中止、
 * 出例外時會 die()，大一點的資料庫要幾十秒到幾分鐘，AI 客戶端的請求會逾時。所以派工只記一筆工作、排一個單次排程
 * （ys_mcp_updraft_run），由 WP-Cron 的行程去跑；沒有關掉 WP-Cron 時順手 spawn_cron() 讓它馬上開始。
 * 網站關掉 WP-Cron（DISABLE_WP_CRON）時靠主機的系統排程叫 wp-cron.php。排隊的寬限時間是 start_grace()：
 * 備份逾時的設定（至少 5 分鐘），超過還沒開始就標失敗並寫原因；設定頁在關掉 WP-Cron 時提醒系統排程的間隔要短於它（cron_notice()）。
 *
 * UpdraftPlus 自己已經有含資料庫的備份在跑（排程或別人按的）時，執行前備份不再疊一個，改追蹤那一個（follow_running()）：
 * 一樣記一筆工作紀錄（source=updraftplus，不排程、不由本外掛執行），用它的 nonce 看資料庫備好了沒。
 * 執行中的工作在資料庫備好之前 UpdraftPlus 被停用，標失敗並寫原因（已經備好的照樣算完成）。
 *
 * 觸發方式和 UpdraftPlus「立即備份（只備份資料庫）」相同：boot_backup( 0, 1, false, false, $nocloud ? 'none' : false, … )。
 * 不用 do_action( 'updraft_backup_database' )：那是排程用的，檔案與資料庫排程相同時會被合併或直接跳過。
 * nonce 自己先產生再交給 UpdraftPlus（use_nonce），才知道是哪一筆。
 *
 * 工作紀錄存在本外掛的快取表（YSCacheStore，鍵 updraft_job:<工作 ID>，7 天），不寫 wp_options。
 * 狀態：queued（排隊）→ running（執行中）→ done（資料庫備份完成）／failed（失敗，error 寫原因）。
 * 不使用 UpdraftPlus 的 always_keep（「只能手動刪除」）：那樣的備份在還沒到保留份數前照樣算進份數，擋不住舊備份被輪替，
 * 而且永遠不會自動刪，執行前備份會一直累積。
 * 判斷完成看 UpdraftPlus 自己的備份紀錄：這個 nonce 有資料庫檔（YSUpdraftEnv::db_ready）。上傳遠端還在跑也算完成。
 *
 * @package YangSheep\MCP\Tools\UpdraftPlus
 */

namespace YangSheep\MCP\Tools\UpdraftPlus;

use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Database\YSDbLock;
use YangSheep\MCP\Database\YSSettings;

defined( 'ABSPATH' ) || exit;

final class YSUpdraftJobs {

	/** 單次排程的 hook。 */
	public const CRON_HOOK = 'ys_mcp_updraft_run';

	/** 工作紀錄的快取鍵前綴。 */
	public const KEY_PREFIX = 'updraft_job:';

	/** 工作紀錄保留 7 天。 */
	public const TTL = 7 * DAY_IN_SECONDS;

	/** 排隊寬限時間的下限（秒）。實際寬限是 start_grace()：max(這個值, 備份逾時的設定)。 */
	public const START_GRACE = 300;

	public const STATE_QUEUED  = 'queued';
	public const STATE_RUNNING = 'running';
	public const STATE_DONE    = 'done';
	public const STATE_FAILED  = 'failed';

	/** 狀態的中文。 */
	public const STATE_LABELS = [
		self::STATE_QUEUED  => '排隊中（等網站排程開始）',
		self::STATE_RUNNING => '備份中',
		self::STATE_DONE    => '資料庫備份完成',
		self::STATE_FAILED  => '失敗',
	];

	/**
	 * 狀態的顯示名稱（1.8.0，跟著目前語言；鍵同 STATE_LABELS）。
	 *
	 * @return array<string, string>
	 */
	public static function state_labels(): array {
		return [
			self::STATE_QUEUED  => __( '排隊中（等網站排程開始）', 'ys-mcp' ),
			self::STATE_RUNNING => __( '備份中', 'ys-mcp' ),
			self::STATE_DONE    => __( '資料庫備份完成', 'ys-mcp' ),
			self::STATE_FAILED  => __( '失敗', 'ys-mcp' ),
		];
	}

	/** @var string 這個行程正在跑的工作（shutdown 時收尾用）。 */
	private static string $running = '';

	/** @var bool boot_backup 有沒有回來。 */
	private static bool $returned = true;

	/**
	 * 派一個只備份資料庫的工作。
	 *
	 * @param array{nocloud?: bool, label?: string, source?: string, approval_id?: int} $args 選項。
	 * @return array<string, mixed>|\WP_Error 工作紀錄（不含 nonce）。
	 */
	public static function dispatch( array $args = [] ) {
		if ( ! YSUpdraftEnv::active() ) {
			return new \WP_Error( 'ys_mcp_updraft_inactive', __( 'UpdraftPlus 沒有啟用，無法備份。', 'ys-mcp' ) );
		}
		$nonce = YSUpdraftEnv::new_nonce();
		$id    = YSUpdraftEnv::public_id( $nonce );
		$now   = time();
		$rec   = [
			'id'          => $id,
			'nonce'       => $nonce,
			'state'       => self::STATE_QUEUED,
			'nocloud'     => ! empty( $args['nocloud'] ),
			'label'       => mb_substr( (string) ( $args['label'] ?? 'YS MCP' ), 0, 60 ),
			'source'      => (string) ( $args['source'] ?? 'tool' ),
			'approval_id' => (int) ( $args['approval_id'] ?? 0 ),
			'created_at'  => $now,
			'started_at'  => 0,
			'finished_at' => 0,
			'db_ready_at' => 0,
			'db_size'     => 0,
			'error'       => '',
		];
		if ( ! self::save( $rec ) ) {
			return new \WP_Error( 'ys_mcp_updraft_store_failed', __( '工作紀錄寫不進資料表，沒有開始備份。', 'ys-mcp' ) );
		}
		$scheduled = wp_schedule_single_event( $now, self::CRON_HOOK, [ $id ], true );
		if ( is_wp_error( $scheduled ) || false === $scheduled ) {
			$rec['state'] = self::STATE_FAILED;
			$rec['error'] = __( '排不進網站排程（WP-Cron），沒有開始備份。', 'ys-mcp' );
			self::save( $rec );
			return new \WP_Error( 'ys_mcp_updraft_schedule_failed', $rec['error'] );
		}
		self::kick();
		return self::public_view( $rec );
	}

	/**
	 * 排隊的寬限時間（秒）：max(5 分鐘, 備份逾時的設定)。超過還沒開始就算失敗。
	 * 跟逾時一樣長，是因為關掉 WP-Cron 的網站要等主機的系統排程，間隔可能好幾分鐘。
	 */
	public static function start_grace(): int {
		return max( self::START_GRACE, 60 * (int) YSSettings::get( 'updraft_backup_timeout_minutes' ) );
	}

	/**
	 * 設定頁的提醒：網站關掉 WP-Cron 時，主機的系統排程間隔要短於寬限時間（沒關掉回空字串）。純函式。
	 *
	 * @param bool $cron_disabled 網站關掉了 WP-Cron（DISABLE_WP_CRON）。
	 * @param int  $grace         寬限時間（秒）。
	 */
	public static function cron_notice( bool $cron_disabled, int $grace ): string {
		if ( ! $cron_disabled ) {
			return '';
		}
		$minutes = max( 1, (int) floor( $grace / MINUTE_IN_SECONDS ) );
		return sprintf( /* translators: %s: 分鐘數 */ __( '網站關掉了 WP-Cron（DISABLE_WP_CRON），執行前備份要等主機的系統排程叫 wp-cron.php 才會開始。系統排程的間隔要短於 %s 分鐘（排隊的寬限時間，等於備份逾時、至少 5 分鐘）；超過這段時間還沒開始，備份會算失敗、不執行。', 'ys-mcp' ), $minutes );
	}

	/** 沒有關掉 WP-Cron 時叫一次 spawn_cron()（非阻塞的 loopback），讓排程馬上跑。 */
	public static function kick(): void {
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return;
		}
		/**
		 * 派工後要不要馬上叫 WP-Cron（預設要）。
		 *
		 * @param bool $spawn 要不要。
		 */
		if ( ! apply_filters( 'ys_mcp_updraft_spawn_cron', true ) ) {
			return;
		}
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * 排程回呼：跑一個排隊中的工作。也可以直接呼叫（自我測試）：只有排隊中的工作會被認領，同一個工作只會跑一次。
	 *
	 * @param string $id 工作 ID。
	 */
	public static function run( $id ): void {
		$id = is_string( $id ) ? $id : '';
		if ( ! preg_match( YSUpdraftEnv::ID_PATTERN, $id ) ) {
			return;
		}
		$rec = self::claim( $id );
		if ( null === $rec ) {
			return; // 不是排隊中（已經有人在跑、跑完了或不存在）。
		}
		wp_clear_scheduled_hook( self::CRON_HOOK, [ $id ] );
		if ( ! YSUpdraftEnv::active() ) {
			self::finish( $rec, self::STATE_FAILED, __( 'UpdraftPlus 沒有啟用，沒有備份。', 'ys-mcp' ) );
			return;
		}
		if ( ! YSUpdraftEnv::dir_writable() ) {
			self::finish( $rec, self::STATE_FAILED, __( 'UpdraftPlus 的備份目錄不能寫入（權限不足或磁碟已滿），沒有備份。請檢查 UpdraftPlus 設定的備份目錄（預設 wp-content/updraft）。', 'ys-mcp' ) );
			return;
		}
		$up              = YSUpdraftEnv::plugin();
		self::$running   = $id;
		self::$returned  = false;
		register_shutdown_function( [ self::class, 'on_shutdown' ] );
		$errors_before = isset( $up->errors ) && is_array( $up->errors ) ? count( $up->errors ) : 0;
		try {
			$ret = $up->boot_backup(
				0,
				1,
				false,
				false,
				$rec['nocloud'] ? 'none' : false,
				[
					'use_nonce' => (string) $rec['nonce'],
					'label'     => (string) $rec['label'],
				]
			);
		} catch ( \Throwable $e ) {
			$ret = false;
			error_log( 'YS MCP：UpdraftPlus 備份拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		self::$returned = true;
		self::$running  = '';
		$error          = '';
		if ( isset( $up->errors ) && is_array( $up->errors ) && count( $up->errors ) > $errors_before ) {
			$error = YSUpdraftEnv::last_error( (string) $rec['nonce'] );
		}
		if ( false === $ret ) {
			self::finish( $rec, self::STATE_FAILED, '' !== $error ? sprintf( /* translators: %s: 原因 */ __( 'UpdraftPlus 沒有完成備份：%s', 'ys-mcp' ), $error ) : __( 'UpdraftPlus 沒有開始備份（可能有另一個資料庫備份正在跑，或主機限制了備份次數）。請看 UpdraftPlus 的備份紀錄。', 'ys-mcp' ) );
			return;
		}
		self::settle( $rec, $error );
	}

	/** shutdown：boot_backup 沒有回來（UpdraftPlus die() 或 PHP 致命錯誤）時收尾。 */
	public static function on_shutdown(): void {
		if ( self::$returned || '' === self::$running ) {
			return;
		}
		$rec = self::find( self::$running );
		self::$running = '';
		if ( null !== $rec && self::STATE_RUNNING === $rec['state'] ) {
			self::settle( $rec, YSUpdraftEnv::last_error( (string) $rec['nonce'] ) );
		}
	}

	/**
	 * 看 UpdraftPlus 的紀錄決定這個工作的結果：有資料庫檔＝完成；工作還在（排了續跑）＝維持執行中；都沒有＝失敗。
	 *
	 * @param array<string, mixed> $rec   工作紀錄。
	 * @param string               $error UpdraftPlus 記下的錯誤。
	 */
	private static function settle( array $rec, string $error ): void {
		$nonce = (string) $rec['nonce'];
		$entry = YSUpdraftEnv::entry_for_nonce( $nonce, true );
		$job   = YSUpdraftEnv::jobdata( $nonce, true );
		if ( YSUpdraftEnv::db_ready( $entry, $job ) ) {
			$rec['db_ready_at'] = YSUpdraftEnv::db_completed_at( (array) $entry );
			$rec['db_size']     = (int) ( $entry['db-size'] ?? 0 );
			self::finish( $rec, self::STATE_DONE, '' );
			return;
		}
		if ( [] !== $job && 'finished' !== ( $job['jobstatus'] ?? '' ) && self::resume_scheduled( $nonce ) ) {
			return; // UpdraftPlus 排了續跑：維持執行中，查進度時再看。
		}
		self::finish( $rec, self::STATE_FAILED, '' !== $error ? sprintf( /* translators: %s: 原因 */ __( 'UpdraftPlus 沒有產生資料庫備份：%s', 'ys-mcp' ), $error ) : __( 'UpdraftPlus 的工作結束了，但沒有產生資料庫備份。請看 UpdraftPlus 的備份紀錄。', 'ys-mcp' ) );
	}

	/**
	 * 查一個工作（含時間到了的判斷）：排隊超過寬限、執行太久標失敗；執行中的看 UpdraftPlus 紀錄有沒有完成，
	 * 資料庫還沒備好而 UpdraftPlus 已經被停用也標失敗。
	 *
	 * @param string $id 工作 ID。
	 * @return array<string, mixed>|null 工作紀錄（內部格式，含 nonce）；找不到回 null。
	 */
	public static function refresh( string $id ): ?array {
		$rec = self::find( $id );
		if ( null === $rec ) {
			return null;
		}
		$now   = time();
		$grace = self::start_grace();
		if ( self::STATE_QUEUED === $rec['state'] && $now - (int) $rec['created_at'] > $grace ) {
			wp_clear_scheduled_hook( self::CRON_HOOK, [ $id ] );
			$minutes = (int) floor( $grace / MINUTE_IN_SECONDS );
			$why     = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON
				? sprintf( /* translators: %s: 分鐘數 */ __( '網站關掉了 WP-Cron（DISABLE_WP_CRON），而主機的系統排程 %s 分鐘內沒有叫 wp-cron.php，備份沒有開始。', 'ys-mcp' ), $minutes )
				: sprintf( /* translators: %s: 分鐘數 */ __( '網站排程（WP-Cron）%s 分鐘內沒有執行，備份沒有開始。可能是網站沒有流量、loopback 請求被擋，或排程塞住了。', 'ys-mcp' ), $minutes );
			return self::finish( $rec, self::STATE_FAILED, $why );
		}
		if ( self::STATE_RUNNING !== $rec['state'] ) {
			return $rec;
		}
		$nonce = (string) $rec['nonce'];
		$entry = YSUpdraftEnv::entry_for_nonce( $nonce, true );
		$job   = YSUpdraftEnv::jobdata( $nonce, true );
		if ( YSUpdraftEnv::db_ready( $entry, $job ) ) {
			// 資料庫已經備好就算完成（就算 UpdraftPlus 之後被停用，備份檔也已經在了）。
			$rec['db_ready_at'] = YSUpdraftEnv::db_completed_at( (array) $entry );
			$rec['db_size']     = (int) ( $entry['db-size'] ?? 0 );
			return self::finish( $rec, self::STATE_DONE, '' );
		}
		if ( ! YSUpdraftEnv::active() ) {
			return self::finish( $rec, self::STATE_FAILED, __( 'UpdraftPlus 在資料庫備份完成之前被停用，備份沒有完成。重新啟用 UpdraftPlus 後按「重試備份」，或到 MCP 系統設定關掉執行前備份。', 'ys-mcp' ) );
		}
		$timeout = 60 * (int) YSSettings::get( 'updraft_backup_timeout_minutes' );
		if ( $now - (int) $rec['started_at'] > $timeout ) {
			return self::finish( $rec, self::STATE_FAILED, sprintf( /* translators: %s: 分鐘數 */ __( '備份超過 %s 分鐘還沒完成，視為逾時（UpdraftPlus 可能還在背景繼續跑；完成後重試會引用那一次）。', 'ys-mcp' ), (int) ( $timeout / 60 ) ) );
		}
		if ( [] === $job && null === $entry && $now - (int) $rec['started_at'] > 120 && self::$running !== $id ) {
			return self::finish( $rec, self::STATE_FAILED, __( 'UpdraftPlus 的工作已經不在了，也沒有產生資料庫備份（可能被中斷）。請看 UpdraftPlus 的備份紀錄。', 'ys-mcp' ) );
		}
		return $rec;
	}

	/**
	 * 最近一次成功、而且在 $minutes 分鐘內完成的資料庫備份（任何方式觸發的都算）。沒有回 null。
	 *
	 * @param int $minutes 分鐘（0＝不引用）。
	 * @return array{id: string, completed_at: int, mcp: bool}|null
	 */
	public static function reusable( int $minutes ): ?array {
		if ( $minutes <= 0 || ! YSUpdraftEnv::active() ) {
			return null;
		}
		$since = time() - $minutes * MINUTE_IN_SECONDS;
		$best  = null;
		foreach ( YSUpdraftEnv::history( true ) as $time => $entry ) {
			$nonce = (string) ( $entry['nonce'] ?? '' );
			if ( ! preg_match( YSUpdraftEnv::NONCE_PATTERN, $nonce ) ) {
				continue;
			}
			$entry['_time'] = $time;
			if ( ! YSUpdraftEnv::db_ready( $entry, YSUpdraftEnv::jobdata( $nonce, true ) ) ) {
				continue;
			}
			$done = YSUpdraftEnv::db_completed_at( $entry );
			if ( $done < $since || ( null !== $best && $done <= $best['completed_at'] ) ) {
				continue;
			}
			$id   = YSUpdraftEnv::public_id( $nonce );
			$best = [
				'id'           => $id,
				'completed_at' => $done,
				'mcp'          => null !== self::find( $id ),
			];
		}
		return $best;
	}

	/**
	 * 還在排隊或執行中的工作（核准前備份先等它，不重複派）。只看本外掛派的。
	 *
	 * @return array<string, mixed>|null
	 */
	public static function in_flight(): ?array {
		global $wpdb;
		$table = YSCacheStore::table();
		$prev  = $wpdb->suppress_errors( true );
		$keys  = $wpdb->get_col( $wpdb->prepare( "SELECT cache_key FROM {$table} WHERE cache_key LIKE %s ORDER BY created_at DESC LIMIT 20", $wpdb->esc_like( self::KEY_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		$wpdb->suppress_errors( $prev );
		foreach ( (array) $keys as $key ) {
			$rec = self::refresh( substr( (string) $key, strlen( self::KEY_PREFIX ) ) );
			if ( null !== $rec && in_array( $rec['state'], [ self::STATE_QUEUED, self::STATE_RUNNING ], true ) ) {
				return $rec;
			}
		}
		return null;
	}

	/**
	 * UpdraftPlus 自己正在跑、含資料庫、資料庫還沒備好的工作（排程或別人按的「立即備份」）：追蹤它，不再疊一個。
	 * 記一筆 source=updraftplus 的工作紀錄（工作 ID 一樣是 nonce 的 HMAC；不排程、不由本外掛執行），之後照常用 refresh() 看進度。
	 * 資料庫那部分已經備好的工作（只剩檔案或上傳）不算，交給 reusable() 的引用規則。沒有回 null。
	 *
	 * @param int $approval_id 核准單 ID（記在紀錄裡；沒有給 0）。
	 * @return array<string, mixed>|null 工作紀錄（內部格式）。
	 */
	public static function follow_running( int $approval_id = 0 ): ?array {
		if ( ! YSUpdraftEnv::active() ) {
			return null;
		}
		foreach ( YSUpdraftEnv::running_jobs() as $job ) {
			if ( 'files' === $job['type'] ) {
				continue;
			}
			$nonce = (string) $job['nonce'];
			if ( YSUpdraftEnv::db_ready( YSUpdraftEnv::entry_for_nonce( $nonce, true ), YSUpdraftEnv::jobdata( $nonce, true ) ) ) {
				continue;
			}
			$id  = YSUpdraftEnv::public_id( $nonce );
			$rec = self::find( $id );
			if ( null !== $rec ) {
				if ( in_array( $rec['state'], [ self::STATE_QUEUED, self::STATE_RUNNING ], true ) ) {
					return $rec;
				}
				continue; // 已經判定結束（例如逾時）的不再追。
			}
			$now = time();
			$rec = [
				'id'          => $id,
				'nonce'       => $nonce,
				'state'       => self::STATE_RUNNING,
				'nocloud'     => false,
				'label'       => 'UpdraftPlus',
				'source'      => 'updraftplus',
				'approval_id' => $approval_id,
				'created_at'  => $now,
				'started_at'  => (int) $job['started'] > 0 ? (int) $job['started'] : $now,
				'finished_at' => 0,
				'db_ready_at' => 0,
				'db_size'     => 0,
				'error'       => '',
			];
			if ( self::save( $rec ) ) {
				return $rec;
			}
		}
		return null;
	}

	/**
	 * 讀工作紀錄（內部格式，含 nonce；不要直接回給 AI）。
	 *
	 * @param string $id 工作 ID。
	 * @return array<string, mixed>|null
	 */
	public static function find( string $id ): ?array {
		if ( ! preg_match( YSUpdraftEnv::ID_PATTERN, $id ) ) {
			return null;
		}
		$rec = YSCacheStore::get( self::KEY_PREFIX . $id );
		if ( ! is_array( $rec ) || ! isset( $rec['nonce'], $rec['state'] ) || ! preg_match( YSUpdraftEnv::NONCE_PATTERN, (string) $rec['nonce'] ) ) {
			return null;
		}
		return $rec;
	}

	/**
	 * 給 AI 與後台看的工作狀態（不含 nonce 與檔名）。
	 *
	 * @param array<string, mixed> $rec 工作紀錄。
	 * @return array<string, mixed>
	 */
	public static function public_view( array $rec ): array {
		$state   = (string) $rec['state'];
		$started = (int) ( $rec['started_at'] ?? 0 );
		$end     = (int) ( $rec['finished_at'] ?? 0 );
		$out     = [
			'job_id'      => (string) $rec['id'],
			'state'       => $state,
			'state_label' => self::state_labels()[ $state ] ?? $state,
			'database'    => self::STATE_DONE === $state,
			'created_at'  => self::local( (int) $rec['created_at'] ),
			'started_at'  => $started > 0 ? self::local( $started ) : '',
			'finished_at' => $end > 0 ? self::local( $end ) : '',
			'elapsed_seconds' => $started > 0 ? max( 0, ( $end > 0 ? $end : time() ) - $started ) : 0,
			'remote_upload'   => ! empty( $rec['nocloud'] ) ? '不上傳（nocloud）' : '照 UpdraftPlus 設定',
		];
		if ( self::STATE_DONE === $state ) {
			$out['database_size'] = size_format( (int) $rec['db_size'] );
			$out['completed_at']  = self::local( (int) $rec['db_ready_at'] );
		}
		if ( self::STATE_RUNNING === $state ) {
			$job = YSUpdraftEnv::jobdata( (string) $rec['nonce'], true );
			$out['progress'] = YSUpdraftEnv::status_label( (string) ( $job['jobstatus'] ?? '' ) );
		}
		if ( '' !== (string) $rec['error'] ) {
			$out['error'] = (string) $rec['error'];
		}
		if ( (int) ( $rec['approval_id'] ?? 0 ) > 0 ) {
			$out['approval_id'] = (int) $rec['approval_id'];
		}
		return $out;
	}

	/**
	 * 本地時間字串。
	 *
	 * @param int $ts 時間戳記。
	 */
	public static function local( int $ts ): string {
		return $ts > 0 ? wp_date( 'Y-m-d H:i:s', $ts ) : '';
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * UpdraftPlus 有沒有替這個工作排續跑（updraft_backup_resume，參數是 [續跑次數, nonce]）。
	 *
	 * @param string $nonce nonce。
	 */
	private static function resume_scheduled( string $nonce ): bool {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : [];
		foreach ( (array) $crons as $hooks ) {
			foreach ( (array) ( $hooks['updraft_backup_resume'] ?? [] ) as $event ) {
				$args = (array) ( $event['args'] ?? [] );
				if ( isset( $args[1] ) && (string) $args[1] === $nonce ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * 寫工作紀錄。
	 *
	 * @param array<string, mixed> $rec 工作紀錄。
	 */
	private static function save( array $rec ): bool {
		return YSCacheStore::set( self::KEY_PREFIX . $rec['id'], $rec, self::TTL );
	}

	/**
	 * 標結束（完成或失敗）並寫回。
	 *
	 * @param array<string, mixed> $rec   工作紀錄。
	 * @param string               $state 狀態。
	 * @param string               $error 失敗原因。
	 * @return array<string, mixed>
	 */
	private static function finish( array $rec, string $state, string $error ): array {
		$rec['state']       = $state;
		$rec['error']       = mb_substr( $error, 0, 500 );
		$rec['finished_at'] = time();
		self::save( $rec );
		return $rec;
	}

	/**
	 * 認領排隊中的工作（鎖住再讀，狀態還是 queued 才改成 running）。拿不到回 null。
	 *
	 * @param string $id 工作 ID。
	 * @return array<string, mixed>|null
	 */
	private static function claim( string $id ): ?array {
		global $wpdb;
		$lock = 'ys_mcp_ubk_' . substr( md5( DB_NAME . '|' . $wpdb->base_prefix . '|' . $id ), 0, 24 );
		if ( '1' !== YSDbLock::get( $lock, 5 ) ) {
			return null;
		}
		try {
			$rec = self::find( $id );
			if ( null === $rec || self::STATE_QUEUED !== $rec['state'] ) {
				return null;
			}
			$rec['state']      = self::STATE_RUNNING;
			$rec['started_at'] = time();
			return self::save( $rec ) ? $rec : null;
		} finally {
			YSDbLock::release( $lock );
		}
	}
}
