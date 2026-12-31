<?php
/**
 * 檔案匯入背景迴圈測試用的替身（selftest-160-loop.php；不載入 WordPress、不載入 WooCommerce）。
 *
 * - $wpdb：把背景工作表（ys_mcp_jobs）與資料庫具名鎖放在記憶體裡；每次寫入、拿鎖、放鎖都記進 YSLoopTrace。
 * - WooCommerce 那一側的規劃、寫入、半成品、圖片下載：照列裡的 `do` 做事，並記下被叫的順序與參數。
 * 紀錄裡的時間換成固定字，兩次跑出來才比得起來。
 *
 * @package YangSheep\MCP
 */

namespace {

	defined( 'ABSPATH' ) || exit;

	define( 'DAY_IN_SECONDS', 86400 );
	define( 'ARRAY_A', 'ARRAY_A' );
	define( 'ARRAY_N', 'ARRAY_N' );
	define( 'DB_NAME', 'fake' );

	/** 事情的順序。 */
	final class YSLoopTrace {

		/** @var array<int, array<int, mixed>> */
		public static array $log = [];

		/** 要不要記（量時間與記憶體時關掉）。 */
		public static bool $on = true;

		/** @param mixed ...$what 做了什麼。 */
		public static function add( ...$what ): void {
			if ( self::$on ) {
				self::$log[] = $what;
			}
		}

		/** 拿走紀錄（時間換成固定字）。 */
		public static function take(): array {
			$json      = (string) json_encode( self::$log, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			self::$log = [];
			return (array) json_decode( (string) preg_replace( '/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', 'TIME', $json ), true );
		}
	}

	class WP_Error {
		/** @var string */
		private $code;
		/** @var string */
		private $message;
		/** @var mixed */
		private $data;

		/**
		 * @param string $code    代碼。
		 * @param string $message 訊息。
		 * @param mixed  $data    資料。
		 */
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_data() {
			return empty( $this->data ) ? null : $this->data;
		}
	}

	/** 測試開關。 */
	final class YSLoopWorld {
		public static int $user = 7;
		public static bool $can = true;
		/** @var array<string, mixed> 過濾器名稱 => 值。 */
		public static array $filters = [];
		/** @var array<int, array<string, mixed>>|null 代理。 */
		public static ?array $agents = null;
		/** 排程：hook、參數、第幾秒後。 @var array<int, array<int, mixed>> */
		public static array $queue = [];
		public static int $serial = 0;
		/** @var array<int, string> 附件 => 檔案。 */
		public static array $files = [];
		public static int $approval = 0;
	}

	/** 工作表與具名鎖都在記憶體裡的 $wpdb。 */
	class YSLoopWpdb {
		public string $prefix = 'wp_';
		public string $base_prefix = 'wp_';
		public string $postmeta = 'wp_postmeta';
		public string $last_error = '';
		/** @var array<string, array<string, string>> 工作 => part => JSON。 */
		public array $jobs = [];
		/** @var array<string, int> 鎖名 => 哪一條連線。 */
		public array $locks = [];
		public int $me = 1;
		/** @var string[] 寫這些 part 會失敗。 */
		public array $fail_parts = [];
		/** 舊版資料庫：拿新鎖會放掉前面的鎖。 */
		public bool $old_nesting = false;
		/** @var string[] 放掉的瞬間被別人拿走的鎖。 */
		public array $steal = [];
		/** @var callable|null 每次拿鎖之前。 */
		public $before_lock = null;
		/** @var array<int, string> 核准單 => 預覽 JSON。 */
		public array $approvals = [];

		/**
		 * @param string $q       SQL。
		 * @param mixed  ...$args 值。
		 */
		public function prepare( $q, ...$args ): string {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			return $q . "\n--ARGS " . base64_encode( (string) json_encode( $args ) );
		}

		/** @return array{0: string, 1: array<int, mixed>} */
		protected function split( string $sql ): array {
			$p = explode( "\n--ARGS ", $sql, 2 );
			return [ $p[0], isset( $p[1] ) ? (array) json_decode( (string) base64_decode( $p[1] ), true ) : [] ];
		}
		public function suppress_errors( $on = true ) {
			unset( $on );
			return false;
		}
		public function esc_like( $t ) {
			return addcslashes( (string) $t, '_%\\' );
		}

		/** @param string $sql SQL。 */
		public function query( $sql ) {
			[ $q, $a ] = $this->split( (string) $sql );
			if ( 0 === strpos( $q, 'INSERT INTO wp_ys_mcp_jobs' ) ) {
				if ( in_array( (string) $a[1], $this->fail_parts, true ) ) {
					YSLoopTrace::add( 'write-failed', $a[0], $a[1] );
					return false;
				}
				$this->jobs[ $a[0] ][ $a[1] ] = (string) $a[2];
				YSLoopTrace::add( 'write', $a[0], $a[1], json_decode( (string) $a[2], true ) );
				return 1;
			}
			throw new \RuntimeException( '替身不認得的寫入：' . $q );
		}

		/** @param string $sql SQL。 */
		public function get_var( $sql ) {
			[ $q, $a ] = $this->split( (string) $sql );
			if ( 0 === strpos( $q, 'SELECT part_value' ) ) {
				return $this->jobs[ $a[0] ][ $a[1] ] ?? null;
			}
			if ( 0 === strpos( $q, 'SELECT GET_LOCK' ) ) {
				if ( is_callable( $this->before_lock ) ) {
					call_user_func( $this->before_lock, (string) $a[0] );
				}
				if ( isset( $this->locks[ $a[0] ] ) && $this->locks[ $a[0] ] !== $this->me ) {
					YSLoopTrace::add( 'lock-busy', $a[0], $a[1] );
					return '0';
				}
				if ( $this->old_nesting ) {
					foreach ( array_keys( $this->locks, $this->me, true ) as $old ) {
						unset( $this->locks[ $old ] );
						if ( in_array( $old, $this->steal, true ) ) {
							$this->locks[ $old ] = 99;
						}
					}
				}
				$this->locks[ $a[0] ] = $this->me;
				YSLoopTrace::add( 'lock', $a[0], $a[1] );
				return '1';
			}
			if ( 0 === strpos( $q, 'SELECT RELEASE_LOCK' ) ) {
				if ( ( $this->locks[ $a[0] ] ?? 0 ) === $this->me ) {
					unset( $this->locks[ $a[0] ] );
				}
				YSLoopTrace::add( 'unlock', $a[0] );
				return '1';
			}
			if ( 0 === strpos( $q, 'SELECT IS_USED_LOCK' ) ) {
				return isset( $this->locks[ $a[0] ] ) ? (string) $this->locks[ $a[0] ] : null;
			}
			throw new \RuntimeException( '替身不認得的查詢：' . $q );
		}

		/**
		 * @param string $sql SQL。
		 * @param string $out 格式。
		 */
		public function get_row( $sql, $out = 'OBJECT' ) {
			unset( $out );
			[ $q, $a ] = $this->split( (string) $sql );
			if ( 0 === strpos( $q, 'SELECT CONNECTION_ID()' ) ) {
				return array_merge( [ (string) $this->me ], array_map( fn( $l ) => isset( $this->locks[ $l ] ) ? (string) $this->locks[ $l ] : null, $a ) );
			}
			if ( 0 === strpos( $q, 'SELECT * FROM wp_ys_mcp_approvals WHERE id' ) ) {
				return isset( $this->approvals[ (int) $a[0] ] ) ? [ 'id' => (int) $a[0], 'human_preview' => $this->approvals[ (int) $a[0] ] ] : null;
			}
			throw new \RuntimeException( '替身不認得的查詢：' . $q );
		}

		/** @param string $sql SQL。 */
		public function get_col( $sql ) {
			unset( $sql );
			return array_keys( array_filter( $this->jobs, static fn( array $p ): bool => isset( $p[''] ) ) );
		}

		/**
		 * @param string               $table 表。
		 * @param array<string, mixed> $where 條件。
		 * @param mixed                $fmt   格式。
		 */
		public function delete( $table, $where, $fmt = null ) {
			unset( $table, $fmt );
			if ( isset( $where['part'] ) ) {
				unset( $this->jobs[ $where['job_id'] ][ $where['part'] ] );
			} else {
				unset( $this->jobs[ $where['job_id'] ] );
			}
			YSLoopTrace::add( 'delete', $where['job_id'], $where['part'] ?? '*' );
			return 1;
		}
	}

	/** 排著的動作（Action Scheduler 替身）。 */
	final class YSLoopAction {
		/** @param array<int, mixed> $args 參數。 */
		public function __construct( private array $args ) {}
		public function get_args() {
			return $this->args;
		}
	}

	function is_wp_error( $x ): bool {
		return $x instanceof WP_Error;
	}
	function wp_json_encode( $d, $f = 0, $n = 512 ) {
		return json_encode( $d, $f, $n );
	}
	function apply_filters( $hook, $value, ...$args ) {
		unset( $args );
		return array_key_exists( $hook, YSLoopWorld::$filters ) ? YSLoopWorld::$filters[ $hook ] : $value;
	}
	function add_action( ...$a ) {
		unset( $a );
	}
	function get_current_user_id(): int {
		return YSLoopWorld::$user;
	}
	function wp_set_current_user( $id ) {
		YSLoopWorld::$user = (int) $id;
		YSLoopTrace::add( 'user', (int) $id );
	}
	function current_user_can( $cap, ...$a ): bool {
		unset( $cap, $a );
		return YSLoopWorld::$can;
	}
	function get_userdata( $id ) {
		return $id > 0 ? (object) [ 'ID' => $id ] : false;
	}
	function is_multisite(): bool {
		return false;
	}
	function get_current_blog_id(): int {
		return 1;
	}
	function wp_generate_password( $n = 12, $s = false, $x = false ): string {
		unset( $s, $x );
		return str_pad( (string) ( ++YSLoopWorld::$serial ), (int) $n, '0', STR_PAD_LEFT );
	}
	function get_date_from_gmt( $t, $f = '' ) {
		unset( $f );
		return $t;
	}
	function get_post_type( $id ) {
		return isset( YSLoopWorld::$files[ (int) $id ] ) ? 'attachment' : false;
	}
	function get_attached_file( $id ) {
		return YSLoopWorld::$files[ (int) $id ] ?? '';
	}
	function size_format( $n ) {
		return $n . ' B';
	}
	function attachment_url_to_postid( $u ) {
		unset( $u );
		return 0;
	}
	function get_post_statuses() {
		return [ 'publish' => '已發佈', 'draft' => '草稿' ];
	}
	if ( ! defined( 'YS_LOOP_WP_CRON' ) ) {
	function as_enqueue_async_action( $hook, $args = [], $group = '' ) {
		unset( $group );
		YSLoopTrace::add( 'enqueue', $hook, $args );
		YSLoopWorld::$queue[] = [ $hook, $args, 0 ];
		return count( YSLoopWorld::$queue );
	}
	function as_schedule_single_action( $at, $hook, $args = [], $group = '' ) {
		unset( $group );
		YSLoopTrace::add( 'later', $hook, $args, (int) round( ( $at - time() ) / 10 ) * 10 );
		YSLoopWorld::$queue[] = [ $hook, $args, $at - time() ];
		return count( YSLoopWorld::$queue );
	}
	function as_next_scheduled_action( ...$a ) {
		unset( $a );
		return true;
	}
	function as_schedule_recurring_action( ...$a ) {
		unset( $a );
		return 1;
	}
	function as_get_scheduled_actions( $q = [], $what = 'OBJECT' ) {
		$out = [];
		foreach ( YSLoopWorld::$queue as $i => [ $hook, $args ] ) {
			if ( $hook !== $q['hook'] || 'pending' !== $q['status'] || ( isset( $q['args'] ) && $q['args'] !== $args ) ) {
				continue;
			}
			$out[ $i + 1 ] = 'ids' === $what ? $i + 1 : new YSLoopAction( $args );
		}
		return 'ids' === $what ? array_keys( $out ) : $out;
	}
	function as_unschedule_all_actions( $hook, $args = [], $group = '' ) {
		unset( $group );
		YSLoopTrace::add( 'unschedule', $hook, $args );
		YSLoopWorld::$queue = array_values( array_filter( YSLoopWorld::$queue, static fn( array $a ): bool => $a[0] !== $hook || $a[1] !== $args ) );
	}
	function wp_clear_scheduled_hook( ...$a ) {
		unset( $a );
	}
	function _get_cron_array() {
		return [];
	}
	} else { // 沒有 Action Scheduler（只裝 YS CART 的網站）：WP-Cron 的事件一樣放在 $queue（hook、參數、幾秒後）。
		function wp_schedule_single_event( $at, $hook, $args = [] ) {
			YSLoopWorld::$queue[] = [ $hook, $args, $at - time() ];
			return true;
		}
		function wp_schedule_event( $at, $every, $hook, $args = [] ) {
			unset( $every );
			return wp_schedule_single_event( $at, $hook, $args );
		}
		function wp_next_scheduled( $hook, $args = [] ) {
			foreach ( YSLoopWorld::$queue as $e ) {
				if ( $e[0] === $hook && $e[1] === $args ) {
					return time() + $e[2];
				}
			}
			return false;
		}
		function wp_unschedule_event( $at, $hook, $args = [] ) {
			unset( $at );
			YSLoopWorld::$queue = array_values( array_filter( YSLoopWorld::$queue, static fn( array $e ): bool => $e[0] !== $hook || $e[1] !== $args ) );
			return true;
		}
		function wp_clear_scheduled_hook( $hook, $args = [] ) {
			return wp_unschedule_event( 0, $hook, $args );
		}
		function _get_cron_array() {
			$out = [];
			foreach ( YSLoopWorld::$queue as [ $hook, $args, $wait ] ) {
				$out[ time() + $wait ][ $hook ][ md5( serialize( $args ) ) ] = [ 'schedule' => false, 'args' => $args ];
			}
			return $out;
		}
	}
}

namespace YangSheep\MCP\Agents {

	/** 代理：YSLoopWorld::$agents 沒設＝都有效。 */
	final class YSAgentRepository {
		public const STATUS_ACTIVE  = 'active';
		public const STATUS_REVOKED = 'revoked';
		public static function find( int $id ): ?array {
			return null === \YSLoopWorld::$agents ? [ 'status' => 'active', 'user_id' => 7 ] : ( \YSLoopWorld::$agents[ $id ] ?? null );
		}
	}
}

namespace YangSheep\MCP\Auth {

	/** 現在的代理。 */
	final class YSRequestContext {
		public static function agent_id(): int {
			return 3;
		}
	}
}

namespace YangSheep\MCP\Server {

	/** 正在執行的核准單。 */
	final class YSToolCaller {
		public static function executing_approval(): int {
			return \YSLoopWorld::$approval;
		}
	}
}

namespace YangSheep\MCP\Tools {

	/** 清快取：只記開始與結束。 */
	final class YSCachePurger {
		public const OPTIONS_GLOBAL = 'global';
		public static function begin( string $o ): void {
			\YSLoopTrace::add( 'purge-begin', $o );
		}
		public static function end( bool $ok ): void {
			\YSLoopTrace::add( 'purge-end', $ok );
		}
	}
}

namespace YangSheep\MCP\Import {

	/** 圖片下載：只記被叫。 */
	final class YSImportImageJob {
		public const MAX_ATTEMPTS = 3;
		public static int $pending = 0;
		public static function start( string $job, array $ids ): void {
			\YSLoopTrace::add( 'images-start', $job, $ids );
		}
		public static function log( string $m ): void {
			\YSLoopTrace::add( 'log', $m );
		}
		public static function pending_objects( string $job ): int {
			unset( $job );
			return self::$pending;
		}
		public static function stuck_objects( string $job ): array {
			unset( $job );
			return [];
		}
		public static function cancel_plans( string $job ): void {
			\YSLoopTrace::add( 'images-cancel', $job );
		}
		public static function forget_plans( string $job ): void {
			\YSLoopTrace::add( 'images-forget', $job );
		}
		public static function report( string $job, int $offset = 0, int $limit = 50 ): array {
			return [ 'objects' => 0, 'asked' => [ $job, $offset, $limit ] ];
		}
	}
}

namespace YangSheep\MCP\Tools\WooCommerce {

	/** 權限。 */
	final class YSWooPermission {
		public static function type_cap( string $cap, string $type ): string {
			return $cap . '_' . $type;
		}
	}
}

namespace YangSheep\MCP\Tools\WooCommerce\Import {

	/** 分類索引。 */
	final class YSWooImportTerms {
		public static function forget(): void {
			\YSLoopTrace::add( 'terms-forget' );
		}
	}

	/** 半成品。 */
	final class YSWooImportPartial {
		/** @var callable|null */
		public static $on_clean = null;
		public static function clean(): array {
			\YSLoopTrace::add( 'partial-clean' );
			if ( is_callable( self::$on_clean ) ) {
				call_user_func( self::$on_clean );
			}
			return [];
		}
		public static function job_tag( string $job, int $line ): string {
			return "job:{$job}:{$line}";
		}
		public static function outcome_part( int $line ): string {
			return 'x' . $line;
		}
	}

	/** 關聯商品。 */
	final class YSWooImportLinks {
		public static function apply_deferred( int $id, array $links ): array {
			\YSLoopTrace::add( 'links', $id, $links );
			return in_array( 'missing', $links, true ) ? [ 'SKU-沒有' ] : [];
		}
		public static function resolve( string $ref ): int {
			unset( $ref );
			return 0;
		}
	}

	/** 規劃：照列裡的 do 決定動作。 */
	final class YSWooImportPlanner {
		public const META_IMPORT_KEY = '_ys_mcp_import_key';
		public const CSV_META        = 'csv_meta';
		public static function options( $input ): array {
			return [ 'match_by' => (string) ( $input['match_by'] ?? 'sku' ), 'on_existing' => (string) ( $input['on_existing'] ?? 'update' ) ];
		}
		public static function plan( array $rows, array $opts, array $ctx = [] ): array {
			\YSLoopTrace::add( 'plan', $rows, $opts, $ctx );
			$out = [];
			foreach ( $rows as $k => $row ) {
				$do = (string) ( $row['do'] ?? 'created' );
				if ( 'throw-plan' === $do ) {
					throw new \RuntimeException( '規劃時壞掉' );
				}
				$out[] = [ 'action' => 'plan-error' === $do ? 'error' : 'create', 'type' => 'simple', 'errors' => [], 'live' => false, 'row' => $row, 'line' => $ctx['lines'][ $k ] ?? 0 ];
			}
			return [ 'rows' => $out, 'price_conflicts' => 0 ];
		}
		public static function fingerprint( array $p, bool $with = true ): string {
			unset( $with );
			return (string) ( $p['row']['fp'] ?? 'fp' );
		}
		public static function describe_fingerprint( string $fp ): string {
			return $fp;
		}
		public static function dup_text( array $dup, ?array $lines = null ): string {
			return null === $lines ? 'SKU 跟第 ' . ( $dup[2] + 1 ) . ' 列一樣' : 'SKU 跟第 ' . (int) ( $lines[ $dup[2] ] ?? 0 ) . ' 行一樣';
		}
		public static function match_only( array $rows, array $opts ): array {
			unset( $opts );
			$seen = [];
			$errs = [];
			$dup  = [];
			foreach ( array_values( $rows ) as $i => $r ) {
				$sku = (string) ( $r['sku'] ?? '' );
				if ( '' !== $sku && isset( $seen[ $sku ] ) ) {
					$dup[ $i ]  = [ 'sku', $sku, $seen[ $sku ] - 1, '' ];
					$errs[ $i ] = self::dup_text( $dup[ $i ] );
				}
				$seen[ $sku ] = $i + 1;
			}
			return [
				'errors' => $errs,
				'dup'    => $dup,
				'counts' => [ 'create' => count( $rows ) - count( $errs ), 'update' => 0, 'skip' => 0, 'error' => count( $errs ) ],
				'live'   => 0,
				'fp'     => array_map( static fn( $r ): string => 'fp-' . ( $r['sku'] ?? '' ), array_values( $rows ) ),
			];
		}
	}

	/** 列工具的顯示。 */
	final class YSWooImportTools {
		public static function row_summary( array $p, bool $x ): array {
			return [ 'line' => $p['line'], 'action' => $p['action'], 'errors' => $p['errors'], 'x' => $x ];
		}
		public static function approval_row( array $p ): array {
			return [ 'label' => '第 ' . $p['line'] . ' 行', 'value' => $p['action'] ];
		}
		public static function price_rule_row( array $input ): array {
			unset( $input );
			return [];
		}
		public static function permission( $input = null ) {
			unset( $input );
			return true;
		}
	}

	/** 寫入：照列裡的 do 回結果。 */
	final class YSWooImportWriter {
		public const LOCK_LOST = '（鎖被拿走）';
		/** @var callable|null 寫入途中（模擬程序被砍掉、鎖被放掉、有人按取消）。 */
		public static $during = null;
		public static function message( \Throwable $e ): string {
			return $e->getMessage();
		}
		public static function write( array $p, callable $job, string $tag = '' ): array {
			$row = $p['row'];
			$do  = (string) ( $row['do'] ?? 'created' );
			\YSLoopTrace::add( 'store', $tag, $job(), $row );
			if ( is_callable( self::$during ) ) {
				call_user_func( self::$during, $row, $p['line'] );
			}
			if ( 'throw-write' === $do ) {
				throw new \RuntimeException( '寫入時壞掉' );
			}
			if ( ! empty( $row['ms'] ) ) {
				usleep( 1000 * (int) $row['ms'] );
			}
			$bad = in_array( $do, [ 'failed', 'lost' ], true );
			return [
				'action'        => $bad ? 'failed' : ( 'plan-error' === $do ? 'odd-action' : $do ),
				'product_id'    => $bad ? 0 : 1000 + (int) $p['line'],
				'sku'           => (string) ( $row['sku'] ?? '' ),
				'name'          => (string) ( $row['name'] ?? '' ),
				'errors'        => $bad ? [ '這一列寫不進去 variations[0].sku' ] : [],
				'warnings'      => (array) ( $row['warn'] ?? [] ),
				'notes'         => (array) ( $row['note'] ?? [] ),
				'image_objects' => (array) ( $row['img'] ?? [] ),
				'deferred'      => (array) ( $row['later'] ?? [] ),
			];
		}
	}
}
