<?php
/**
 * 匯入背景工作：工作紀錄與排程（Action Scheduler 群組 ys-mcp-import；沒有 Action Scheduler 時退回 WP-Cron）。
 *
 * 工作紀錄存 option `ys_mcp_import_job_<id>`（autoload 關），附屬資料各存一列（同一個前綴＋後綴）：
 * - `_s`：進度（檔案匯入：游標、計數、心跳；只有拿到 run_<id> 鎖的程序會寫）；
 * - `_c<n>`：檔案匯入第 n 段要匯入的列（建立工作時就切好）；
 * - `_r<n>`：第 n 段每一列的結果（列號、動作、商品、錯誤、警告；job-get 用游標分頁讀）；
 * - `_i`：有圖片要背景下載的物件 id（商品或變體）；每個物件的下載計畫在它自己的 meta（YSImportImageJob::META_PLAN）。
 * 讀寫都直接查資料表、寫完清 WordPress 的 option 快取（別的程序剛寫的也讀得到）。
 * 完成 7 天後（或建立 30 天後還沒完成）由每日排程清掉；解除安裝時連同排程一起清（YSImportUninstall）。
 * 測具用 run_now() 同步跑完（不排重試、不等排程）。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

final class YSImportJobs {

	public const GROUP         = 'ys-mcp-import';
	public const OPTION_PREFIX = 'ys_mcp_import_job_';
	public const HOOK_IMAGES   = 'ys_mcp_import_images';
	public const HOOK_RUN      = 'ys_mcp_import_run';
	public const HOOK_WATCH    = 'ys_mcp_import_watch';
	public const HOOK_CLEANUP  = 'ys_mcp_import_cleanup';

	/** 所有 hook（解除安裝、取消時用）。 */
	public const HOOKS = [ self::HOOK_IMAGES, self::HOOK_RUN, self::HOOK_WATCH, self::HOOK_CLEANUP ];

	public const TYPE_IMAGES = 'images';
	public const TYPE_FILE   = 'file';

	public const STATUS_QUEUED    = 'queued';
	public const STATUS_RUNNING   = 'running';
	public const STATUS_DONE      = 'done';
	public const STATUS_CANCELLED = 'cancelled';
	public const STATUS_FAILED    = 'failed';

	/** 工作 id 格式。 */
	public const ID_PATTERN = '^(img|imp)_[a-z0-9]{12}$';

	/** 完成後保留幾天。 */
	public const KEEP_DAYS = 7;

	/** 沒完成的工作最多保留幾天。 */
	public const STALE_DAYS = 30;

	/** 看門狗間隔（秒）。 */
	public const WATCH_DELAY = 300;

	/**
	 * 檔案匯入的執行者：工作紀錄的 runner 鍵 => 類別（要有 static run( string $job_id ): bool，回 true＝還沒做完）。
	 * 只認這張表裡的類別（工作紀錄被竄改也不會呼叫到別的類別）；其他線之後可以用 filter ys_mcp_import_runners 加。
	 */
	public const RUNNERS = [
		'woocommerce-products' => \YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileRunner::class,
	];

	/** @var bool run_now() 進行中（不排重試與接續，直接再跑）。 */
	private static bool $sync = false;

	/** 掛 hook（外掛主檔載入時；只有 add_action，不載入其他類別）。 */
	public static function boot(): void {
		add_action( self::HOOK_IMAGES, [ YSImportImageJob::class, 'handle' ], 10, 3 );
		add_action( self::HOOK_RUN, [ self::class, 'run' ], 10, 2 );
		add_action( self::HOOK_WATCH, [ self::class, 'watch' ], 10, 1 );
		add_action( self::HOOK_CLEANUP, [ self::class, 'cleanup' ] );
	}

	/** Action Scheduler 能不能用。 */
	public static function scheduler_ready(): bool {
		return function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_schedule_single_action' );
	}

	/** 是否在 run_now() 裡。 */
	public static function syncing(): bool {
		return self::$sync;
	}

	/* ───────────── 工作紀錄 ───────────── */

	/**
	 * 建立工作紀錄。
	 *
	 * @param string               $type 類型（images、file）。
	 * @param array<string, mixed> $data 其他內容。
	 * @return string 工作 id。
	 */
	public static function create( string $type, array $data ): string {
		$prefix = self::TYPE_IMAGES === $type ? 'img_' : 'imp_';
		do {
			$id = $prefix . strtolower( wp_generate_password( 12, false, false ) );
		} while ( null !== self::read_raw( self::OPTION_PREFIX . $id ) );
		$record = [
			'id'          => $id,
			'type'        => $type,
			'user_id'     => get_current_user_id(),
			'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
			'finished'    => '',
			'status'      => self::STATUS_QUEUED,
			'cancelled'   => false,
		] + $data;
		self::write_raw( self::OPTION_PREFIX . $id, $record );
		self::ensure_cleanup();
		return $id;
	}

	/**
	 * 讀工作紀錄（不吃快取）。
	 *
	 * @param string $id 工作 id。
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		if ( ! self::valid_id( $id ) ) {
			return null;
		}
		$v = self::read_raw( self::OPTION_PREFIX . $id );
		return is_array( $v ) ? $v : null;
	}

	/**
	 * 工作 id 格式對不對。
	 *
	 * @param string $id 工作 id。
	 */
	public static function valid_id( string $id ): bool {
		return 1 === preg_match( '/' . self::ID_PATTERN . '/', $id );
	}

	/**
	 * 改工作紀錄的幾個欄位。
	 *
	 * @param string               $id      工作 id。
	 * @param array<string, mixed> $changes 要改的欄位。
	 */
	public static function update( string $id, array $changes ): void {
		$job = self::get( $id );
		if ( null === $job ) {
			return;
		}
		self::write_raw( self::OPTION_PREFIX . $id, array_merge( $job, $changes ) );
	}

	/**
	 * 附屬資料（_s、_c<n>、_r<n>、_i）。
	 *
	 * @param string $id     工作 id。
	 * @param string $suffix 後綴（英數）。
	 * @return mixed 沒有回 null。
	 */
	public static function part( string $id, string $suffix ) {
		return self::read_raw( self::OPTION_PREFIX . $id . '_' . preg_replace( '/[^a-z0-9]/', '', $suffix ) );
	}

	/**
	 * 寫附屬資料。
	 *
	 * @param string $id     工作 id。
	 * @param string $suffix 後綴。
	 * @param mixed  $value  值。
	 */
	public static function set_part( string $id, string $suffix, $value ): void {
		self::write_raw( self::OPTION_PREFIX . $id . '_' . preg_replace( '/[^a-z0-9]/', '', $suffix ), $value );
	}

	/**
	 * 標記結束（重複呼叫無妨；已取消的不改）。
	 *
	 * @param string $id     工作 id。
	 * @param string $status done 或 failed。
	 * @param string $note   說明（選填）。
	 */
	public static function mark_finished( string $id, string $status = self::STATUS_DONE, string $note = '' ): void {
		$job = self::get( $id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) ) {
			return;
		}
		$changes = [
			'finished' => gmdate( 'Y-m-d H:i:s' ),
			'status'   => $status,
		];
		if ( '' !== $note ) {
			$changes['note'] = $note;
		}
		self::update( $id, $changes );
	}

	/**
	 * 取消：還沒跑的列不再匯入、還沒下載的圖片不再下載（已經寫好的商品與圖片留著）。
	 *
	 * @param string $id 工作 id。
	 * @return bool 這次有取消（已經結束的回 false）。
	 */
	public static function cancel( string $id ): bool {
		$job = self::get( $id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) ) {
			return false;
		}
		self::update(
			$id,
			[
				'cancelled' => true,
				'status'    => self::STATUS_CANCELLED,
				'finished'  => gmdate( 'Y-m-d H:i:s' ),
			]
		);
		self::unschedule( $id );
		YSImportImageJob::cancel_plans( $id );
		return true;
	}

	/**
	 * 這個工作被取消了沒（直接讀資料表）。
	 *
	 * @param string $id 工作 id。
	 */
	public static function cancelled( string $id ): bool {
		$job = self::get( $id );
		return null === $job || ! empty( $job['cancelled'] );
	}

	/**
	 * 這個工作的圖片物件 id。
	 *
	 * @param string $id 工作 id。
	 * @return int[]
	 */
	public static function image_ids( string $id ): array {
		$v = self::part( $id, 'i' );
		return is_array( $v ) ? array_values( array_map( 'intval', $v ) ) : [];
	}

	/**
	 * 加圖片物件 id（去重）。
	 *
	 * @param string $id  工作 id。
	 * @param int[]  $ids 物件 id。
	 */
	public static function add_image_ids( string $id, array $ids ): void {
		$all = array_values( array_unique( array_merge( self::image_ids( $id ), array_map( 'intval', $ids ) ) ) );
		self::set_part( $id, 'i', $all );
	}

	/**
	 * 現在的帳號能不能看、取消這個工作：建立的人自己，或有 manage_woocommerce。
	 *
	 * @param array<string, mixed> $job 工作紀錄。
	 */
	public static function owner_ok( array $job ): bool {
		$uid = get_current_user_id();
		return $uid > 0 && ( (int) ( $job['user_id'] ?? 0 ) === $uid || current_user_can( 'manage_woocommerce' ) );
	}

	/**
	 * 工作做完了就標記完成：圖片工作＝所有圖片計畫都結束；檔案匯入＝列都跑完而且圖片都結束。
	 *
	 * @param string $id 工作 id。
	 */
	public static function maybe_finish( string $id ): void {
		$job = self::get( $id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) ) {
			return;
		}
		if ( self::TYPE_FILE === ( $job['type'] ?? '' ) ) {
			$state = self::part( $id, 's' );
			if ( ! is_array( $state ) || empty( $state['rows_done'] ) ) {
				return;
			}
		}
		if ( YSImportImageJob::pending_objects( $id ) > 0 ) {
			return;
		}
		self::mark_finished( $id );
	}

	/* ───────────── 排程 ───────────── */

	/**
	 * 馬上跑（Action Scheduler 的非同步動作；沒有時排 WP-Cron 單次事件）。run_now() 裡不排。
	 *
	 * @param string            $hook hook。
	 * @param array<int, mixed> $args 參數。
	 */
	public static function enqueue( string $hook, array $args ): void {
		if ( self::$sync ) {
			return;
		}
		if ( self::scheduler_ready() ) {
			as_enqueue_async_action( $hook, $args, self::GROUP );
			return;
		}
		wp_schedule_single_event( time(), $hook, $args );
	}

	/**
	 * 稍後再跑（重試、看門狗）。run_now() 裡不排，交給它直接再跑。
	 *
	 * @param string            $hook  hook。
	 * @param array<int, mixed> $args  參數。
	 * @param int               $delay 幾秒後。
	 */
	public static function later( string $hook, array $args, int $delay ): void {
		if ( self::$sync ) {
			return;
		}
		if ( self::scheduler_ready() ) {
			as_schedule_single_action( time() + max( 1, $delay ), $hook, $args, self::GROUP );
			return;
		}
		wp_schedule_single_event( time() + max( 1, $delay ), $hook, $args );
	}

	/** 每日清理排程（建立工作時確認有排）。 */
	public static function ensure_cleanup(): void {
		if ( function_exists( 'as_next_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( false === as_next_scheduled_action( self::HOOK_CLEANUP, [], self::GROUP ) ) {
				as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, self::HOOK_CLEANUP, [], self::GROUP );
			}
			return;
		}
		if ( false === wp_next_scheduled( self::HOOK_CLEANUP ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::HOOK_CLEANUP );
		}
	}

	/**
	 * 排看門狗（已經有排著的就不重排）：執行者當掉、動作被主機砍掉時，把沒做完的工作接回來。
	 *
	 * @param string $id 工作 id。
	 */
	public static function schedule_watch( string $id ): void {
		if ( self::$sync ) {
			return;
		}
		if ( self::scheduler_ready() && function_exists( 'as_get_scheduled_actions' ) ) {
			$pending = as_get_scheduled_actions(
				[
					'hook'     => self::HOOK_WATCH,
					'args'     => [ $id ],
					'group'    => self::GROUP,
					'status'   => 'pending',
					'per_page' => 1,
				],
				'ids'
			);
			if ( [] === (array) $pending ) {
				as_schedule_single_action( time() + self::WATCH_DELAY, self::HOOK_WATCH, [ $id ], self::GROUP );
			}
			return;
		}
		if ( false === wp_next_scheduled( self::HOOK_WATCH, [ $id ] ) ) {
			wp_schedule_single_event( time() + self::WATCH_DELAY, self::HOOK_WATCH, [ $id ] );
		}
	}

	/**
	 * 動作：跑一段檔案匯入（時間預算用完就排下一次接著跑）。
	 *
	 * @param string $id  工作 id。
	 * @param int    $seq 第幾次（只用來讓每次的參數不同）。
	 */
	public static function run( $id, $seq = 0 ): void {
		unset( $seq );
		$id  = (string) $id;
		$job = self::get( $id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) || self::TYPE_FILE !== ( $job['type'] ?? '' ) ) {
			return;
		}
		$runner = self::runner( $job );
		if ( null === $runner ) {
			self::mark_finished( $id, self::STATUS_FAILED, '找不到這種工作的執行者。' );
			return;
		}
		self::schedule_watch( $id );
		$more = (bool) call_user_func( [ $runner, 'run' ], $id );
		if ( $more && ! self::cancelled( $id ) ) {
			$state = self::part( $id, 's' );
			$next  = is_array( $state ) ? (int) ( $state['runs'] ?? 0 ) : 0;
			self::enqueue( self::HOOK_RUN, [ $id, $next ] );
		}
	}

	/**
	 * 看門狗：工作還沒結束、也沒有排著或正在跑的執行動作 → 接著跑；還沒結束就再排下一次。
	 *
	 * @param string $id 工作 id。
	 */
	public static function watch( $id ): void {
		$id  = (string) $id;
		$job = self::get( $id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) ) {
			return;
		}
		if ( self::TYPE_FILE === ( $job['type'] ?? '' ) ) {
			$state = self::part( $id, 's' );
			if ( ! ( is_array( $state ) && ! empty( $state['rows_done'] ) ) && [] === self::live_actions( self::HOOK_RUN, $id ) && ! YSImportLock::held( 'run_' . $id ) ) {
				$next = is_array( $state ) ? (int) ( $state['runs'] ?? 0 ) : 0;
				self::enqueue( self::HOOK_RUN, [ $id, $next ] );
			}
		}
		// 圖片：計畫還沒結束、卻沒有排著的下載動作的物件，重新排一次。
		foreach ( YSImportImageJob::stuck_objects( $id ) as $oid ) {
			self::enqueue( self::HOOK_IMAGES, [ $id, $oid, 1 ] );
		}
		self::maybe_finish( $id );
		$job = self::get( $id );
		if ( null !== $job && '' === (string) ( $job['finished'] ?? '' ) ) {
			self::schedule_watch( $id );
		}
	}

	/**
	 * 工作紀錄指定的執行者類別（只認 RUNNERS 與 filter 加的）。
	 *
	 * @param array<string, mixed> $job 工作紀錄。
	 */
	private static function runner( array $job ): ?string {
		/**
		 * 匯入工作的執行者：runner 鍵 => 類別（要有 static run( string $job_id ): bool）。
		 *
		 * @param array<string, string> $runners 執行者。
		 */
		$runners = (array) apply_filters( 'ys_mcp_import_runners', self::RUNNERS );
		$class   = $runners[ (string) ( $job['runner'] ?? '' ) ] ?? null;
		return is_string( $class ) && class_exists( $class ) && method_exists( $class, 'run' ) ? $class : null;
	}

	/* ───────────── 清理 ───────────── */

	/**
	 * 所有工作 id（option 名稱掃描）。
	 *
	 * @return string[]
	 */
	public static function all_ids(): array {
		global $wpdb;
		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::OPTION_PREFIX ) . '%' )
		);
		$ids = [];
		foreach ( (array) $names as $name ) {
			$id = substr( (string) $name, strlen( self::OPTION_PREFIX ) );
			if ( self::valid_id( $id ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * 刪掉一個工作（紀錄、附屬資料、物件上屬於這個工作的圖片計畫、還沒跑的動作）。
	 *
	 * @param string $id 工作 id。
	 */
	public static function delete( string $id ): void {
		global $wpdb;
		if ( ! self::valid_id( $id ) ) {
			return;
		}
		YSImportImageJob::forget_plans( $id );
		self::unschedule( $id );
		$parts = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::OPTION_PREFIX . $id . '_' ) . '%' )
		);
		foreach ( (array) $parts as $name ) {
			self::delete_raw( (string) $name );
		}
		self::delete_raw( self::OPTION_PREFIX . $id );
	}

	/**
	 * 每日清理：完成超過 7 天、或建立超過 30 天的工作。
	 *
	 * @return string[] 刪掉的工作 id。
	 */
	public static function cleanup(): array {
		$now     = time();
		$deleted = [];
		foreach ( self::all_ids() as $id ) {
			$job = self::get( $id );
			if ( null === $job ) {
				continue;
			}
			$finished = (string) ( $job['finished'] ?? '' );
			$created  = (string) ( $job['created_gmt'] ?? '' );
			$old_done = '' !== $finished && strtotime( $finished . ' UTC' ) < $now - self::KEEP_DAYS * DAY_IN_SECONDS;
			$stale    = '' !== $created && strtotime( $created . ' UTC' ) < $now - self::STALE_DAYS * DAY_IN_SECONDS;
			if ( $old_done || $stale ) {
				self::delete( $id );
				$deleted[] = $id;
			}
		}
		return $deleted;
	}

	/**
	 * 同步跑完一個工作（測具用）：檔案匯入一段一段跑到結束，圖片每個物件照重試次數跑完。
	 *
	 * @param string $id 工作 id。
	 * @return array<string, mixed>|null 工作紀錄；工作不存在回 null。
	 */
	public static function run_now( string $id ): ?array {
		$job = self::get( $id );
		if ( null === $job ) {
			return null;
		}
		self::$sync = true;
		try {
			if ( self::TYPE_FILE === ( $job['type'] ?? '' ) ) {
				$runner = self::runner( $job );
				for ( $i = 0; null !== $runner && $i < 10000; $i++ ) {
					if ( ! (bool) call_user_func( [ $runner, 'run' ], $id ) || self::cancelled( $id ) ) {
						break;
					}
				}
			}
			foreach ( self::image_ids( $id ) as $oid ) {
				for ( $attempt = 1; $attempt <= YSImportImageJob::MAX_ATTEMPTS; $attempt++ ) {
					if ( ! YSImportImageJob::handle( $id, $oid, $attempt ) ) {
						break;
					}
				}
			}
			self::maybe_finish( $id );
		} finally {
			self::$sync = false;
		}
		self::unschedule( $id );
		return self::get( $id );
	}

	/**
	 * 取消這個工作還沒跑的動作（執行、看門狗、每個物件每次嘗試的圖片下載）。
	 *
	 * @param string $id 工作 id。
	 */
	public static function unschedule( string $id ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_WATCH, [ $id ], self::GROUP );
			foreach ( [ self::HOOK_RUN, self::HOOK_IMAGES ] as $hook ) {
				foreach ( self::live_actions( $hook, $id ) as $action ) {
					if ( 'pending' === $action['status'] && class_exists( '\ActionScheduler' ) ) {
						try {
							\ActionScheduler::store()->cancel_action( (string) $action['id'] );
						} catch ( \Throwable $e ) {
							unset( $e );
						}
					}
				}
			}
		}
		// WP-Cron 退路排的事件。
		wp_clear_scheduled_hook( self::HOOK_WATCH, [ $id ] );
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : [];
		foreach ( (array) $crons as $ts => $hooks ) {
			foreach ( [ self::HOOK_RUN, self::HOOK_IMAGES ] as $hook ) {
				foreach ( (array) ( $hooks[ $hook ] ?? [] ) as $event ) {
					$args = (array) ( $event['args'] ?? [] );
					if ( (string) ( $args[0] ?? '' ) === $id ) {
						wp_unschedule_event( (int) $ts, $hook, $args );
					}
				}
			}
		}
	}

	/**
	 * 這個工作還沒跑完的動作（pending、in-progress），附參數與狀態。
	 *
	 * @param string $hook   hook。
	 * @param string $job_id 工作 id。
	 * @return array<int, array{id: int, status: string, args: array<int, mixed>}>
	 */
	public static function live_actions( string $hook, string $job_id ): array {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return [];
		}
		$out = [];
		foreach ( [ 'pending', 'in-progress' ] as $status ) {
			$found = as_get_scheduled_actions(
				[
					'hook'     => $hook,
					'group'    => self::GROUP,
					'status'   => $status,
					'search'   => $job_id,
					'per_page' => 1000,
				]
			);
			foreach ( (array) $found as $aid => $action ) {
				$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? (array) $action->get_args() : [];
				if ( (string) ( $args[0] ?? '' ) !== $job_id ) {
					continue;
				}
				$out[] = [
					'id'     => (int) $aid,
					'status' => $status,
					'args'   => array_values( $args ),
				];
			}
		}
		return $out;
	}

	/* ───────────── option 直接讀寫 ───────────── */

	/**
	 * 讀一個 option（直接查資料表，不吃快取）。
	 *
	 * @param string $name option 名稱。
	 * @return mixed 沒有回 null。
	 */
	public static function read_raw( string $name ) {
		global $wpdb;
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_string( $v ) ? maybe_unserialize( $v ) : null;
	}

	/**
	 * 寫一個 option（autoload 關；直接寫資料表，再清 WordPress 的快取）。
	 *
	 * @param string $name  option 名稱。
	 * @param mixed  $value 值。
	 */
	public static function write_raw( string $name, $value ): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
				$name,
				maybe_serialize( $value )
			)
		);
		self::forget_cache( $name );
	}

	/**
	 * 刪一個 option（直接刪資料表，再清快取）。
	 *
	 * @param string $name option 名稱。
	 */
	private static function delete_raw( string $name ): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, [ 'option_name' => $name ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::forget_cache( $name );
	}

	/**
	 * 清 WordPress 的 option 快取。
	 *
	 * @param string $name option 名稱。
	 */
	private static function forget_cache( string $name ): void {
		wp_cache_delete( $name, 'options' );
		$not = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not ) && isset( $not[ $name ] ) ) {
			unset( $not[ $name ] );
			wp_cache_set( 'notoptions', $not, 'options' );
		}
	}
}
