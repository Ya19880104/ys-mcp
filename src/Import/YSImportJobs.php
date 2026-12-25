<?php
/**
 * 匯入背景工作：工作紀錄與排程（Action Scheduler 群組 ys-mcp-import；沒有 Action Scheduler 時退回 WP-Cron）。
 *
 * 工作紀錄存在本外掛的資料表 {prefix}ys_mcp_jobs（YSTableMaker v10；不放 wp_options），一個工作一列主紀錄（part 空字串），
 * 附屬資料各一列（part）：
 * - `s`：進度（檔案匯入：游標、計數、延後的關聯；只有拿到 run_<id> 鎖的程序會寫，每幾列或每幾秒存一次）；
 * - `w`：進行中的那一列與上次存進度之後做完的列（每列寫入前後各存一次，很小；程序被砍掉時靠它接回來）；
 * - `k`：整個檔案會寫的 SKU（建立工作時存一次，延後關聯用）；
 * - `c<n>`：檔案匯入第 n 段要匯入的列（建立工作時就切好）；
 * - `r<n>`：第 n 段每一列的結果（列號、動作、商品、錯誤、警告；job-get 用游標分頁讀）；
 * - `i`：有圖片要背景下載的物件 id（商品或變體）；每個物件的下載計畫在它自己的 meta（YSImportImageJob::META_PLAN）。
 * 值存 JSON；讀寫都直接查資料表（沒有快取，別的程序剛寫的也讀得到）。寫入失敗回 false，呼叫端要停下來。
 * 工作記下建立時的代理（agent_id）：代理被撤銷、停用或刪除，背景工作在下一段開始時就取消並記下原因（agent_problem()）。
 * 看門狗最多重排 MAX_REQUEUES 次（每次都沒有進展才算），超過就標失敗。
 * 完成 7 天後（或建立 30 天後還沒完成）由每日排程清掉；解除安裝時連同排程一起清（YSImportUninstall）。
 * 測具用 run_now() 同步跑完（不排重試、不等排程）。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

use YangSheep\MCP\Database\YSTableMaker;

defined( 'ABSPATH' ) || exit;

final class YSImportJobs {

	public const GROUP        = 'ys-mcp-import';
	public const HOOK_IMAGES  = 'ys_mcp_import_images';
	public const HOOK_RUN     = 'ys_mcp_import_run';
	public const HOOK_WATCH   = 'ys_mcp_import_watch';
	public const HOOK_CLEANUP = 'ys_mcp_import_cleanup';

	/** 資料表短名（YSTableMaker::table）。 */
	public const TABLE = 'jobs';

	/** 所有 hook（解除安裝、取消時用）。 */
	public const HOOKS = [ self::HOOK_IMAGES, self::HOOK_RUN, self::HOOK_WATCH, self::HOOK_CLEANUP ];

	public const TYPE_IMAGES = 'images';
	public const TYPE_FILE   = 'file';

	/** 同步匯入（products-import）記寫到一半的商品用（YSWooImportPartial::sync_job()；沒有排程、建立就標完成）。 */
	public const TYPE_SYNC = 'sync';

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

	/** 看門狗最多重排幾次（沒有進展才算一次）。 */
	public const MAX_REQUEUES = 20;

	/**
	 * 檔案匯入的執行者：工作紀錄的 runner 鍵 => 類別（要有 static run( string $job_id ): bool，回 true＝還沒做完）。
	 * 只認這張表裡的類別（工作紀錄被竄改也不會呼叫到別的類別）；其他線之後可以用 filter ys_mcp_import_runners 加。
	 */
	public const RUNNERS = [
		'woocommerce-products' => \YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportFileRunner::class,
		'yscart-products'      => \YangSheep\MCP\Tools\YSCart\YSCartImportFileRunner::class,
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
	 * @return string 工作 id；寫不進資料庫回空字串。
	 */
	public static function create( string $type, array $data ): string {
		$prefix = self::TYPE_IMAGES === $type ? 'img_' : 'imp_';
		$tries  = 0;
		do {
			$id = $prefix . strtolower( wp_generate_password( 12, false, false ) );
			++$tries;
		} while ( null !== self::read_raw( $id, '' ) && $tries < 5 );
		$agent  = class_exists( \YangSheep\MCP\Auth\YSRequestContext::class ) ? \YangSheep\MCP\Auth\YSRequestContext::agent_id() : 0;
		$record = [
			'id'          => $id,
			'type'        => $type,
			'user_id'     => get_current_user_id(),
			'agent_id'    => $agent,
			'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
			'finished'    => '',
			'status'      => self::STATUS_QUEUED,
			'cancelled'   => false,
		] + $data;
		if ( ! self::write_raw( $id, '', $record ) ) {
			return '';
		}
		self::ensure_cleanup();
		return $id;
	}

	/**
	 * 讀工作紀錄（直接查資料表）。
	 *
	 * @param string $id 工作 id。
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		if ( ! self::valid_id( $id ) ) {
			return null;
		}
		$v = self::read_raw( $id, '' );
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
	 * @return bool 寫進去了（工作不存在回 false）。
	 */
	public static function update( string $id, array $changes ): bool {
		$job = self::get( $id );
		if ( null === $job ) {
			return false;
		}
		return self::write_raw( $id, '', array_merge( $job, $changes ) );
	}

	/**
	 * 附屬資料（s、w、k、c<n>、r<n>、i）。
	 *
	 * @param string $id     工作 id。
	 * @param string $suffix 後綴（英數）。
	 * @return mixed 沒有回 null。
	 */
	public static function part( string $id, string $suffix ) {
		$suffix = self::suffix( $suffix );
		if ( '' === $suffix || ! self::valid_id( $id ) ) {
			return null;
		}
		return self::read_raw( $id, $suffix );
	}

	/**
	 * 寫附屬資料。
	 *
	 * @param string $id     工作 id。
	 * @param string $suffix 後綴。
	 * @param mixed  $value  值。
	 * @return bool 寫進去了。
	 */
	public static function set_part( string $id, string $suffix, $value ): bool {
		$suffix = self::suffix( $suffix );
		if ( '' === $suffix || ! self::valid_id( $id ) ) {
			return false;
		}
		return self::write_raw( $id, $suffix, $value );
	}

	/**
	 * 刪附屬資料。
	 *
	 * @param string $id     工作 id。
	 * @param string $suffix 後綴。
	 */
	public static function delete_part( string $id, string $suffix ): bool {
		global $wpdb;
		$suffix = self::suffix( $suffix );
		if ( '' === $suffix || ! self::valid_id( $id ) ) {
			return false;
		}
		return false !== $wpdb->delete( self::table(), [ 'job_id' => $id, 'part' => $suffix ], [ '%s', '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
	 * @param string $id   工作 id。
	 * @param string $note 取消的原因（選填；代理被撤銷時寫）。
	 * @return bool 這次有取消（已經結束的回 false）。
	 */
	public static function cancel( string $id, string $note = '' ): bool {
		$job = self::get( $id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) ) {
			return false;
		}
		$changes = [
			'cancelled' => true,
			'status'    => self::STATUS_CANCELLED,
			'finished'  => gmdate( 'Y-m-d H:i:s' ),
		];
		if ( '' !== $note ) {
			$changes['note'] = $note;
		}
		self::update( $id, $changes );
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
	 * 建立工作的代理還能不能用（照 YS MCP 的驗證：存在、啟用中、金鑰沒過期、綁定的帳號還在）。
	 * 不是代理建立的工作（WP-CLI、測具）不檢查。能用回空字串，不能用回原因。
	 *
	 * @param array<string, mixed> $job 工作紀錄。
	 */
	public static function agent_problem( array $job ): string {
		$aid = (int) ( $job['agent_id'] ?? 0 );
		if ( $aid <= 0 || ! class_exists( \YangSheep\MCP\Agents\YSAgentRepository::class ) ) {
			return '';
		}
		$agent = \YangSheep\MCP\Agents\YSAgentRepository::find( $aid );
		if ( ! is_array( $agent ) ) {
			return "建立這個工作的代理 #{$aid} 已經刪除，工作停止。";
		}
		if ( \YangSheep\MCP\Agents\YSAgentRepository::STATUS_ACTIVE !== (string) ( $agent['status'] ?? '' ) ) {
			return "建立這個工作的代理 #{$aid} 已經" . ( \YangSheep\MCP\Agents\YSAgentRepository::STATUS_REVOKED === (string) $agent['status'] ? '撤銷' : '停用' ) . '，工作停止。';
		}
		if ( ! empty( $agent['expires_at'] ) && strtotime( (string) $agent['expires_at'] . ' UTC' ) <= time() ) {
			return "建立這個工作的代理 #{$aid} 的金鑰已經過期，工作停止。";
		}
		$uid  = (int) ( $agent['user_id'] ?? 0 );
		$user = get_userdata( $uid );
		if ( ! $user || ( is_multisite() && ! is_user_member_of_blog( $uid ) ) || $uid !== (int) ( $job['user_id'] ?? 0 ) ) {
			return "建立這個工作的代理 #{$aid} 綁定的帳號已經不在（或換了帳號），工作停止。";
		}
		return '';
	}

	/**
	 * 代理不能用了就取消工作並記原因。回 true＝已經停了，呼叫端不要再做。
	 *
	 * @param string               $id  工作 id。
	 * @param array<string, mixed> $job 工作紀錄。
	 */
	public static function stop_if_agent_gone( string $id, array $job ): bool {
		$why = self::agent_problem( $job );
		if ( '' === $why ) {
			return false;
		}
		self::cancel( $id, $why );
		YSImportImageJob::log( "匯入工作 {$id}：{$why}" );
		return true;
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
	public static function add_image_ids( string $id, array $ids ): bool {
		$all = array_values( array_unique( array_merge( self::image_ids( $id ), array_map( 'intval', $ids ) ) ) );
		return self::set_part( $id, 'i', $all );
	}

	/**
	 * 現在的帳號能不能看、取消這個工作：建立的人自己，或有看全部工作的能力。
	 *
	 * @param array<string, mixed> $job 工作紀錄。
	 * @param string               $cap 看全部工作的能力。
	 */
	public static function owner_ok( array $job, string $cap = 'manage_woocommerce' ): bool {
		$uid = get_current_user_id();
		return $uid > 0 && ( (int) ( $job['user_id'] ?? 0 ) === $uid || current_user_can( $cap ) );
	}

	/**
	 * 做完了沒（唯讀）：圖片工作＝所有圖片計畫都結束；檔案匯入＝列都跑完而且圖片都結束。
	 *
	 * @param array<string, mixed> $job 工作紀錄。
	 */
	public static function complete( array $job ): bool {
		$id = (string) ( $job['id'] ?? '' );
		if ( self::TYPE_FILE === ( $job['type'] ?? '' ) ) {
			$state = self::part( $id, 's' );
			if ( ! is_array( $state ) || empty( $state['rows_done'] ) ) {
				return false;
			}
		}
		return 0 === YSImportImageJob::pending_objects( $id );
	}

	/**
	 * 工作做完了就標記完成（背景程序呼叫；查詢工具不呼叫）。
	 *
	 * @param string $id 工作 id。
	 */
	public static function maybe_finish( string $id ): void {
		$job = self::get( $id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) ) {
			return;
		}
		if ( self::complete( $job ) ) {
			self::mark_finished( $id );
		}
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
		if ( self::stop_if_agent_gone( $id, $job ) ) {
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
	 * 接著跑（或重排卡住的圖片）算一次重排；兩次之間有進展（游標往前、圖片少了）就歸零，連續 MAX_REQUEUES 次沒進展就標失敗。
	 *
	 * @param string $id 工作 id。
	 */
	public static function watch( $id ): void {
		$id  = (string) $id;
		$job = self::get( $id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) ) {
			return;
		}
		if ( self::stop_if_agent_gone( $id, $job ) ) {
			return;
		}
		$state    = self::TYPE_FILE === ( $job['type'] ?? '' ) ? self::part( $id, 's' ) : null;
		$progress = ( is_array( $state ) ? (int) ( $state['cursor'] ?? 0 ) : 0 ) . '|' . YSImportImageJob::pending_objects( $id );
		$requeued = false;
		if ( self::TYPE_FILE === ( $job['type'] ?? '' ) ) {
			if ( ! ( is_array( $state ) && ! empty( $state['rows_done'] ) ) && [] === self::live_actions( self::HOOK_RUN, $id ) && ! YSImportLock::held( self::lock_name( $job ) ) ) {
				$next = is_array( $state ) ? (int) ( $state['runs'] ?? 0 ) : 0;
				self::enqueue( self::HOOK_RUN, [ $id, $next ] );
				$requeued = true;
			}
		}
		// 圖片：計畫還沒結束、卻沒有排著的下載動作的物件，重新排一次。
		foreach ( YSImportImageJob::stuck_objects( $id ) as $oid ) {
			self::enqueue( self::HOOK_IMAGES, [ $id, $oid, 1 ] );
			$requeued = true;
		}
		self::maybe_finish( $id );
		$job = self::get( $id );
		if ( null === $job || '' !== (string) ( $job['finished'] ?? '' ) ) {
			return;
		}
		if ( $requeued ) {
			$count = ( (string) ( $job['watch_progress'] ?? '' ) === $progress ) ? (int) ( $job['watch_requeues'] ?? 0 ) + 1 : 1;
			if ( $count > self::MAX_REQUEUES ) {
				self::unschedule( $id );
				YSImportImageJob::cancel_plans( $id );
				self::mark_finished( $id, self::STATUS_FAILED, '背景工作一直沒有進展（看門狗重排了 ' . self::MAX_REQUEUES . ' 次），已停止。' . ( function_exists( 'wc_get_logger' ) || 'yscart-products' !== ( $job['runner'] ?? '' ) ? '請看 WooCommerce → 狀態 → 記錄（來源 ys-mcp-import）。' : '請網站管理員確認網站的排程（WP-Cron 或 Action Scheduler）有在執行。' ) );
				return;
			}
			self::update(
				$id,
				[
					'watch_requeues' => $count,
					'watch_progress' => $progress,
				]
			);
		}
		self::schedule_watch( $id );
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

	/**
	 * 這個工作執行時拿的鎖（YS CART 匯入跟一次 20 列的批次上架用同一把，其他的一個工作一把）。
	 *
	 * @param array<string, mixed> $job 工作紀錄。
	 */
	private static function lock_name( array $job ): string {
		$runner = self::runner( $job );
		$id     = (string) ( $job['id'] ?? '' );
		return null !== $runner && is_callable( [ $runner, 'lock_name' ] ) ? (string) call_user_func( [ $runner, 'lock_name' ], $id ) : 'run_' . $id;
	}

	/* ───────────── 清理 ───────────── */

	/**
	 * 所有工作 id。
	 *
	 * @return string[]
	 */
	public static function all_ids(): array {
		global $wpdb;
		$table = self::table();
		$prev  = $wpdb->suppress_errors( true );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT job_id FROM {$table} WHERE part = %s", '' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		$wpdb->suppress_errors( $prev );
		return array_values( array_filter( array_map( 'strval', (array) $ids ), [ self::class, 'valid_id' ] ) );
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
		$wpdb->delete( self::table(), [ 'job_id' => $id ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 每日清理：完成超過 7 天、或建立超過 30 天的工作。
	 *
	 * @return string[] 刪掉的工作 id。
	 */
	public static function cleanup(): array {
		// 先清匯入寫到一半被砍掉留下的半成品（核對要用到工作紀錄與認領，所以在刪舊工作之前；審查 4、W1）。
		$partial = '\YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportPartial';
		if ( class_exists( $partial ) && function_exists( 'wc_get_product' ) ) {
			call_user_func( [ $partial, 'clean' ] );
		}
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
			if ( self::TYPE_FILE === ( $job['type'] ?? '' ) && ! self::stop_if_agent_gone( $id, $job ) ) {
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
		foreach ( [ self::HOOK_RUN, self::HOOK_IMAGES ] as $hook ) {
			foreach ( self::cron_events( $hook, $id ) as [ $ts, $args ] ) {
				wp_unschedule_event( $ts, $hook, $args );
			}
		}
	}

	/**
	 * 這個工作在 WP-Cron 排著的事件（沒有 Action Scheduler 時用的）。
	 *
	 * @param string $hook   hook。
	 * @param string $job_id 工作 id。
	 * @return array<int, array{0: int, 1: array<int, mixed>}> 時間、參數。
	 */
	private static function cron_events( string $hook, string $job_id ): array {
		$out = [];
		foreach ( (array) ( function_exists( '_get_cron_array' ) ? _get_cron_array() : [] ) as $ts => $hooks ) {
			foreach ( (array) ( $hooks[ $hook ] ?? [] ) as $event ) {
				$args = (array) ( $event['args'] ?? [] );
				if ( (string) ( $args[0] ?? '' ) === $job_id ) {
					$out[] = [ (int) $ts, $args ];
				}
			}
		}
		return $out;
	}

	/**
	 * 這個工作還沒跑完的動作（pending、in-progress），附參數與狀態。
	 * 沒有 Action Scheduler 時看 WP-Cron 排著的事件：前面還有別的工作時，後面那個只是在等，不能當成沒有人排。
	 *
	 * @param string $hook   hook。
	 * @param string $job_id 工作 id。
	 * @return array<int, array{id: int, status: string, args: array<int, mixed>}> WP-Cron 的事件沒有編號，id 是 0。
	 */
	public static function live_actions( string $hook, string $job_id ): array {
		if ( ! self::scheduler_ready() ) {
			return array_map(
				static fn( array $event ): array => [
					'id'     => 0,
					'status' => 'pending',
					'args'   => array_values( $event[1] ),
				],
				self::cron_events( $hook, $job_id )
			);
		}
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

	/* ───────────── 資料表直接讀寫 ───────────── */

	/** 完整表名。 */
	public static function table(): string {
		return YSTableMaker::table( self::TABLE );
	}

	/**
	 * 讀一列（直接查資料表）。
	 *
	 * @param string $id   工作 id。
	 * @param string $part 附屬資料（空字串＝工作紀錄）。
	 * @return mixed 沒有回 null。
	 */
	private static function read_raw( string $id, string $part ) {
		global $wpdb;
		$table = self::table();
		$prev  = $wpdb->suppress_errors( true );
		$v     = $wpdb->get_var( $wpdb->prepare( "SELECT part_value FROM {$table} WHERE job_id = %s AND part = %s", $id, $part ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		$wpdb->suppress_errors( $prev );
		if ( ! is_string( $v ) ) {
			return null;
		}
		return json_decode( $v, true );
	}

	/**
	 * 寫一列（有就換掉）。
	 *
	 * @param string $id    工作 id。
	 * @param string $part  附屬資料（空字串＝工作紀錄）。
	 * @param mixed  $value 值（存 JSON）。
	 * @return bool 寫進去了。
	 */
	private static function write_raw( string $id, string $part, $value ): bool {
		global $wpdb;
		$json = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( ! is_string( $json ) ) {
			return false;
		}
		$table = self::table();
		$ok    = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$table} (job_id, part, part_value, updated_at) VALUES (%s, %s, %s, %s) ON DUPLICATE KEY UPDATE part_value = VALUES(part_value), updated_at = VALUES(updated_at)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
				$id,
				$part,
				$json,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		return false !== $ok;
	}

	/**
	 * 附屬資料的後綴：小寫英數、最長 32 字。
	 *
	 * @param string $suffix 後綴。
	 */
	private static function suffix( string $suffix ): string {
		return substr( (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $suffix ) ), 0, 32 );
	}
}
