<?php
/**
 * core：維護（清暫存、排程事件、讀 debug.log；v0.2）
 *
 * - transients-clear：expired（預設）只清過期的；all 清全部，但名稱看起來是鎖、限流、登入嘗試、權杖、
 *   金流訂單、YS 外掛自己的暫存一律跳過（清掉會讓限流歸零或讓付款流程重跑）。
 * - cron-event-run：在這次請求裡多跑一次，原排程不變；金流、訂單、訂閱續扣、YS CART、Action Scheduler 佇列、
 *   本外掛自己的事件一律不准跑（永遠要核准）。
 * - debug-log-tail：只讀 WP_DEBUG_LOG 指到的檔案（或 wp-content/debug.log）尾段，最多 256 KB；
 *   秘密、權杖、email、卡號樣式的數字、絕對路徑都先遮蔽。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSMaintenanceTools {

	/** debug.log 最多讀這麼多位元組。 */
	public const LOG_MAX_BYTES = 262144;

	/** transients-clear all 一次最多清幾筆。 */
	private const CLEAR_BATCH = 5000;

	/** transient 名稱含這些字就不清（小寫比對）。 */
	public const TRANSIENT_KEEP = [
		'lock',
		'limit',
		'rate',
		'throttle',
		'attempt',
		'lockout',
		'blocked',
		'ban_',
		'nonce',
		'token',
		'session',
		'otp',
		'verify',
		'captcha',
		'doing_cron',
		'pay',
		'order',
		'refund',
		'charge',
		'subscri',
		'renew',
		'ys_mcp',
		'ys_cart',
		'yscart',
		'ys_ec',
		'ysc_',
	];

	/** 排程事件名稱含這些字就不准手動跑（小寫比對）。 */
	public const CRON_BLOCKED = [
		'pay',
		'charge',
		'refund',
		'capture',
		'payout',
		'renew',
		'subscri',
		'invoice',
		'billing',
		'order',
		'ys_cart',
		'yscart',
		'ys-cart',
		'ys_ec',
		'ysc_',
		'action_scheduler',
		'woocommerce',
		'wc_',
		'ys_mcp',
		// sec2：add-on 的佣金、追回、內容權限、延後推送排程。
		'ys_aff',
		'ys_ca_',
		'ys_quickbuy',
		'commission',
		'clawback',
	];

	/**
	 * 排程事件名稱完全相同就不准手動跑（sec2）。
	 *
	 * WordPress 自動更新與檢查更新：手動觸發會在 YS MCP 請求裡下載、安裝外掛或主題更新。
	 * YS CART 續訂扣款與付款結算：每小時排程會驅動續訂扣款。
	 * YS CART 的名稱已被上面的 ys_ec 子字串擋住，這裡再列一次，避免日後有人刪子字串時漏掉。
	 */
	public const CRON_BLOCKED_HOOKS = [
		'wp_maybe_auto_update',
		'wp_version_check',
		'wp_update_plugins',
		'wp_update_themes',
		'ys_ec_cron_hourly',
		'ys_ec_process_subscription_renewal',
		'ys_ec_cron_payment_settlement',
		'ys_ec_cron_payment_notice_drain',
	];

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$cat = 'ys-mcp-core-site';
		return [
			'transients-clear' => [
				'label'        => '清除暫存（transient）',
				'description'  => 'scope=expired（預設）只清過期的暫存；scope=all 清全部暫存，但鎖、限流、登入嘗試、權杖、金流與訂單、YS 外掛自己的暫存會跳過。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'scope' => [ 'type' => 'string', 'enum' => [ 'expired', 'all' ], 'default' => 'expired' ] ],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'clear_transients' ],
				'permission'   => static fn() => YSPermission::cap( 'manage_options', '清除暫存' ),
			],
			'cron-events-list' => [
				'label'        => '列出排程事件',
				'description'  => '列出 WP-Cron 排程事件：事件名稱、下次執行時間（網站時區）、週期、參數數量、是否可以手動執行（can_run）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'search' => [ 'type' => 'string', 'maxLength' => 100 ],
						'limit'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 100 ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_cron' ],
				'permission'   => static fn() => YSPermission::cap( 'manage_options', '讀取排程事件' ),
			],
			'cron-event-run'   => [
				'label'        => '立即執行排程事件',
				'description'  => '在這次請求裡立刻多跑一次某個排程事件（永遠要管理員核准；原排程不變）。給 cron-events-list 的 hook、timestamp、key。金流、訂單、訂閱續扣、YS CART、Action Scheduler 佇列的事件不准跑。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'hook'      => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
						'timestamp' => [ 'type' => 'integer', 'minimum' => 1 ],
						'key'       => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{32}$', 'description' => 'cron-events-list 的 key（參數的雜湊）。' ],
					],
					'required'             => [ 'hook', 'timestamp', 'key' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'run_cron' ],
				'permission'   => static fn() => YSPermission::cap( 'manage_options', '執行排程事件' ),
				'validate'     => [ self::class, 'validate_cron_run' ],
				'preview'      => [ self::class, 'preview_cron_run' ],
			],
			'debug-log-tail'   => [
				'label'        => '讀取除錯記錄（debug.log）尾段',
				'description'  => '讀 WP_DEBUG_LOG 的最後 1～500 行（預設 100，最多讀 256 KB）。秘密、權杖、email、卡號樣式數字、伺服器路徑會被遮蔽。沒開 WP_DEBUG_LOG 時回傳沒有記錄檔。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'lines'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'default' => 100 ],
						'search' => [ 'type' => 'string', 'maxLength' => 100, 'description' => '只回含這段文字的行（每行先遮蔽再比對，不分大小寫；搜秘密值或完整 email 找不到）。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'tail_log' ],
				'permission'   => static fn() => YSPermission::cap( 'manage_options', '讀取除錯記錄' ),
			],
		];
	}

	/* ───────────── transient ───────────── */

	/**
	 * 這個 transient 名稱要不要保留（不清）。
	 *
	 * @param string $name transient 名稱（不含 _transient_ 前綴）。
	 */
	public static function keep_transient( string $name ): bool {
		$lower = strtolower( $name );
		foreach ( self::TRANSIENT_KEEP as $part ) {
			if ( false !== strpos( $lower, $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * transients-clear。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function clear_transients( $input = null ): array {
		global $wpdb;
		$scope = YSPostTools::str_arg( $input, 'scope', 'expired' );
		if ( 'all' !== $scope ) {
			delete_expired_transients( true );
			return [
				'scope'   => 'expired',
				'message' => wp_using_ext_object_cache() ? '網站用外部物件快取，暫存放在快取裡、會自己過期；資料庫裡過期的暫存已清。' : '已清除過期的暫存。',
			];
		}
		if ( wp_using_ext_object_cache() ) {
			return [
				'scope'   => 'all',
				'message' => '網站用外部物件快取，暫存不在資料庫裡，沒辦法逐筆挑選；要清請用 cache-flush（會清整個物件快取）。',
				'deleted' => 0,
			];
		}
		$deleted = 0;
		$kept    = 0;
		$sets    = [
			[ $wpdb->options, 'option_name', '_transient_', '_transient_timeout_', 'delete_transient' ],
		];
		if ( is_multisite() ) {
			$sets[] = [ $wpdb->sitemeta, 'meta_key', '_site_transient_', '_site_transient_timeout_', 'delete_site_transient' ];
		} else {
			$sets[] = [ $wpdb->options, 'option_name', '_site_transient_', '_site_transient_timeout_', 'delete_site_transient' ];
		}
		$left = self::CLEAR_BATCH;
		foreach ( $sets as [ $table, $column, $head, $timeout, $delete ] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名與欄名是 WordPress 的固定值。
			$names = (array) $wpdb->get_col( $wpdb->prepare( "SELECT {$column} FROM {$table} WHERE {$column} LIKE %s AND {$column} NOT LIKE %s LIMIT %d", $wpdb->esc_like( $head ) . '%', $wpdb->esc_like( $timeout ) . '%', self::CLEAR_BATCH * 2 ) );
			foreach ( $names as $option ) {
				$name = substr( (string) $option, strlen( $head ) );
				if ( '' === $name || self::keep_transient( $name ) ) {
					++$kept;
					continue;
				}
				if ( $left <= 0 ) {
					break 2;
				}
				$delete( $name );
				++$deleted;
				--$left;
			}
		}
		return [
			'scope'   => 'all',
			'deleted' => $deleted,
			'kept'    => $kept,
			'more'    => $left <= 0,
			'message' => '已清除 ' . $deleted . ' 筆暫存，跳過 ' . $kept . ' 筆受保護的（鎖、限流、權杖、金流…）。' . ( $left <= 0 ? '還有沒清完的，再跑一次。' : '' ),
		];
	}

	/* ───────────── cron ───────────── */

	/**
	 * 這個事件能不能手動跑。
	 *
	 * @param string $hook 事件名稱。
	 */
	public static function cron_blocked( string $hook ): bool {
		$lower = strtolower( trim( $hook ) );
		if ( in_array( $lower, self::CRON_BLOCKED_HOOKS, true ) ) {
			return true;
		}
		foreach ( self::CRON_BLOCKED as $part ) {
			if ( false !== strpos( $lower, $part ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 所有排程事件（攤平）。
	 *
	 * @return array<int, array{hook: string, timestamp: int, key: string, schedule: string, interval: int, args: array<int|string, mixed>}>
	 */
	private static function events(): array {
		$out   = [];
		$crons = _get_cron_array();
		if ( ! is_array( $crons ) ) {
			return $out;
		}
		foreach ( $crons as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $events ) {
				foreach ( (array) $events as $key => $event ) {
					$out[] = [
						'hook'      => (string) $hook,
						'timestamp' => (int) $timestamp,
						'key'       => (string) $key,
						'schedule'  => isset( $event['schedule'] ) && false !== $event['schedule'] ? (string) $event['schedule'] : '',
						'interval'  => (int) ( $event['interval'] ?? 0 ),
						'args'      => isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : [],
					];
				}
			}
		}
		return $out;
	}

	/**
	 * cron-events-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_cron( $input = null ): array {
		$search = strtolower( YSPostTools::str_arg( $input, 'search' ) );
		$limit  = max( 1, min( 200, YSPermission::int_arg( $input, 'limit' ) ?: 100 ) );
		$items  = [];
		$total  = 0;
		foreach ( self::events() as $event ) {
			if ( '' !== $search && false === strpos( strtolower( $event['hook'] ), $search ) ) {
				continue;
			}
			++$total;
			if ( count( $items ) >= $limit ) {
				continue;
			}
			$items[] = [
				'hook'      => $event['hook'],
				'timestamp' => $event['timestamp'],
				'next_run'  => wp_date( 'Y-m-d H:i:s', $event['timestamp'] ),
				'overdue'   => $event['timestamp'] < time(),
				'schedule'  => '' !== $event['schedule'] ? $event['schedule'] : 'once',
				'interval'  => $event['interval'],
				'key'       => $event['key'],
				'args'      => count( $event['args'] ),
				'can_run'   => ! self::cron_blocked( $event['hook'] ),
			];
		}
		return [
			'total'      => $total,
			'shown'      => count( $items ),
			'doing_cron' => (bool) get_transient( 'doing_cron' ),
			'disabled'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'items'      => $items,
		];
	}

	/**
	 * 找輸入指定的事件。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function find_event( $input ) {
		$hook      = YSPostTools::str_arg( $input, 'hook' );
		$timestamp = YSPermission::int_arg( $input, 'timestamp' );
		$key       = YSPostTools::str_arg( $input, 'key' );
		foreach ( self::events() as $event ) {
			if ( $event['hook'] === $hook && $event['timestamp'] === $timestamp && hash_equals( $event['key'], $key ) ) {
				return $event;
			}
		}
		return new \WP_Error( 'ys_mcp_cron_not_found', '找不到這個排程事件（可能已經跑過或改期了），請重新用 cron-events-list 查 hook、timestamp、key。' );
	}

	/**
	 * cron-event-run 的驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_cron_run( $input = null ) {
		$hook = YSPostTools::str_arg( $input, 'hook' );
		if ( self::cron_blocked( $hook ) ) {
			return new \WP_Error( 'ys_mcp_cron_blocked', '排程事件 ' . mb_substr( $hook, 0, 100 ) . ' 和 WordPress 自動更新、金流、訂單、訂閱、佣金、YS CART 或背景佇列有關，不能用 YS MCP 手動執行。' );
		}
		$event = self::find_event( $input );
		return is_wp_error( $event ) ? $event : true;
	}

	/**
	 * cron-event-run 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_cron_run( $input = null ) {
		$event = self::find_event( $input );
		if ( is_wp_error( $event ) ) {
			return $event;
		}
		return [
			'summary'  => sprintf( /* translators: %s: 事件名稱 */ __( '立即執行排程事件 %s', 'ys-mcp' ), $event['hook'] ),
			'rows'     => [
				[ 'label' => __( '事件', 'ys-mcp' ), 'value' => $event['hook'] ],
				[ 'label' => __( '原本排在', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 時間 2: 頻率 */ __( '%1$s（%2$s）', 'ys-mcp' ), wp_date( 'Y-m-d H:i:s', (int) $event['timestamp'] ), '' !== $event['schedule'] ? $event['schedule'] : __( '只跑一次', 'ys-mcp' ) ) ],
				[ 'label' => __( '參數', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個', 'ys-mcp' ), count( $event['args'] ) ), 'tone' => 'warning' ],
			],
			'warnings' => [ __( '會在這次請求裡多跑一次，原排程不變；事件做的事（寄信、同步、清資料）都會真的發生。', 'ys-mcp' ) ],
		];
	}

	/**
	 * cron-event-run。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function run_cron( $input = null ) {
		$checked = self::validate_cron_run( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$event = self::find_event( $input );
		if ( ! has_action( $event['hook'] ) ) {
			return [
				'message' => '排程事件 ' . $event['hook'] . ' 目前沒有任何程式接（外掛可能已停用），沒有執行任何東西。',
				'ran'     => false,
			];
		}
		$start = microtime( true );
		ob_start();
		do_action_ref_array( $event['hook'], array_values( $event['args'] ) );
		$output = (string) ob_get_clean();
		return [
			'message'          => '已執行排程事件 ' . $event['hook'] . '。',
			'ran'              => true,
			'seconds'          => round( microtime( true ) - $start, 3 ),
			'unexpected_output' => '' !== trim( $output ) ? self::mask_log_line( mb_substr( wp_strip_all_tags( $output ), 0, 300 ) ) : null,
		];
	}

	/* ───────────── debug.log ───────────── */

	/**
	 * 記錄檔路徑：WP_DEBUG_LOG 是字串就用它，是 true 就用 wp-content/debug.log；沒開回空字串。
	 */
	public static function log_path(): string {
		if ( ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG ) {
			return '';
		}
		$path = is_string( WP_DEBUG_LOG ) && ! in_array( strtolower( WP_DEBUG_LOG ), [ '1', 'true' ], true ) ? WP_DEBUG_LOG : WP_CONTENT_DIR . '/debug.log';
		return (string) $path;
	}

	/**
	 * 遮蔽一行記錄：秘密的 key=value、Bearer／JWT、長的雜湊或 base64、email、卡號樣式數字、伺服器絕對路徑。
	 *
	 * @param string $line 一行。
	 */
	public static function mask_log_line( string $line ): string {
		$line = self::mask_paths( $line );
		// 秘密（Bearer、JWT、私鑰、key=value、長雜湊、base64、卡號）。
		$line = YSSecretMasker::mask_text( $line );
		// email。
		return (string) preg_replace_callback(
			'/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/',
			static fn( $m ) => YSUserTools::mask_email( $m[0] ),
			$line
		);
	}

	/**
	 * 遮蔽伺服器路徑：WP_CONTENT_DIR → {WP_CONTENT_DIR}、ABSPATH → {ABSPATH}（含反斜線與 JSON 跳脫的 \/ 寫法），
	 * 其他任何絕對路徑（Unix、Windows、JSON 跳脫）只留最後一段檔名：{path}/檔名。網址（https://…/a/b）不動。
	 *
	 * @param string $line 一行。
	 */
	public static function mask_paths( string $line ): string {
		$roots = [];
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots['{WP_CONTENT_DIR}'] = (string) WP_CONTENT_DIR;
		}
		$roots['{ABSPATH}'] = (string) ABSPATH;
		foreach ( $roots as $holder => $dir ) {
			$dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
			if ( strlen( $dir ) < 2 ) {
				continue;
			}
			$line = str_replace( [ $dir, str_replace( '/', '\\', $dir ), str_replace( '/', '\\/', $dir ) ], $holder, $line );
		}
		$seg = '[^\s\/\\\\:\'",;()<>\[\]{}|*?]+';
		// JSON 跳脫的 Unix 路徑：\/a\/b\/c.php。
		$line = (string) preg_replace( '#(?<![\w.:{}~%-])\\\\/(?:' . $seg . '\\\\/)+(' . $seg . ')#', '{path}/$1', $line );
		// Unix 絕對路徑：/a/b/c.php（前面不是字母數字、冒號、斜線、反斜線或 }，所以網址與 {ABSPATH}/x 不會被當成路徑）。
		$line = (string) preg_replace( '#(?<![\w.:/\\\\{}~%-])/(?:' . $seg . '/)+(' . $seg . ')#', '{path}/$1', $line );
		// Windows：C:\a\b.php、C:/a/b.php、C:\\a\\b.php（JSON 跳脫）。
		$line = (string) preg_replace( '#\b[A-Za-z]:(?:[\\\\/]{1,2}' . $seg . ')*[\\\\/]{1,2}(' . $seg . ')#', '{path}/$1', $line );
		return $line;
	}

	/**
	 * 記錄行：去掉空行 → 每行截到 2000 字並遮蔽 → 才用 search 篩（搜尋只比對遮蔽後的內容，
	 * 不能拿秘密值或完整 email 一個一個猜「有沒有這行」）→ 取最後 $limit 行。
	 *
	 * @param array<int, mixed> $all    原始行。
	 * @param string            $search 搜尋字（空字串＝不篩）。
	 * @param int               $limit  最多幾行。
	 * @return string[]
	 */
	public static function filter_log_lines( array $all, string $search, int $limit ): array {
		$limit = max( 1, $limit );
		$all   = array_values( array_filter( array_map( 'strval', $all ), static fn( string $l ): bool => '' !== trim( $l ) ) );
		if ( '' === $search ) {
			$all = array_slice( $all, -$limit ); // 不篩時只遮最後幾行（讀檔上限 256 KB）。
		}
		$out = [];
		foreach ( $all as $line ) {
			$masked = self::mask_log_line( mb_substr( $line, 0, 2000 ) );
			if ( '' !== $search && false === stripos( $masked, $search ) ) {
				continue;
			}
			$out[] = $masked;
		}
		return array_slice( $out, -$limit );
	}

	/**
	 * debug-log-tail。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function tail_log( $input = null ) {
		$lines  = max( 1, min( 500, YSPermission::int_arg( $input, 'lines' ) ?: 100 ) );
		$search = YSPostTools::str_arg( $input, 'search' );
		$path   = self::log_path();
		if ( '' === $path ) {
			return [
				'enabled' => false,
				'message' => '網站沒有開 WP_DEBUG_LOG，沒有除錯記錄檔。',
				'lines'   => [],
			];
		}
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return [
				'enabled' => true,
				'message' => '除錯記錄檔還不存在或讀不到（還沒有錯誤寫進去）。',
				'lines'   => [],
			];
		}
		$size = (int) filesize( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 只讀尾段，不能整檔讀進記憶體。
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return new \WP_Error( 'ys_mcp_log_unreadable', '除錯記錄檔打不開。' );
		}
		$offset = max( 0, $size - self::LOG_MAX_BYTES );
		fseek( $handle, $offset );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$chunk = (string) fread( $handle, self::LOG_MAX_BYTES );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
		$all = preg_split( '/\r\n|\r|\n/', $chunk );
		if ( $offset > 0 && is_array( $all ) ) {
			array_shift( $all ); // 第一行可能被切一半。
		}
		$out = self::filter_log_lines( (array) $all, $search, $lines );
		return [
			'enabled'    => true,
			'file_bytes' => $size,
			'read_bytes' => $size - $offset,
			'truncated'  => $offset > 0,
			'count'      => count( $out ),
			'lines'      => $out,
		];
	}
}
