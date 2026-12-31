<?php
/**
 * rankmath：404 監控（Rank Math 的 404 Monitor 模組，1.3.0）
 *
 * 工具：rankmath-404-list（讀）、rankmath-404-delete（寫；all: true 清空整個紀錄要核准）。
 * 只在 Rank Math 的 404 Monitor 模組開著時註冊（YSRankMathPack::module_active）。
 * 由 YSRankMathRedirectTools::definitions() 帶入（同一份 W3 工具）。
 *
 * 一律經 Rank Math 自己的程式（與 Rank Math 1.0.283 原始碼核對）：
 * - 讀：\RankMath\Monitor\DB::get_logs()、get_count()、get_stats()。
 * - 刪：DB::delete_log( ids )、DB::clear_logs()（清空整張表，同 Rank Math 後台的「Clear Log」）。
 * - 每筆附「已經有轉址」：同 Rank Math 404 列表的「View Redirection」判斷（先查轉址快取 get_by_url，再 match_redirections）。
 * 從 404 紀錄建轉址：rankmath-redirects-create 帶 from_404_id（find_log() 給它用）；Rank Math 建了轉址也不刪紀錄，這裡照做。
 * 權限：Rank Math 的 rank_math_404_monitor。
 *
 * 資料在 Rank Math 自己的資料表（不是文章或訂單），不涉及 HPOS。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRankMath404Tools {

	/** 一次最多刪幾筆（指定 ids 時）。 */
	public const MAX_DELETE = 500;

	/** Rank Math 的 404 紀錄資料表（不含前綴）。 */
	private const TABLE = 'rank_math_404_logs';

	/** Rank Math 的 404 監控權限。 */
	private const CAP = 'rank_math_404_monitor';

	/** 輸入的排序欄位 → Rank Math 的欄位。 */
	private const ORDERBY = [
		'hits'     => 'times_accessed',
		'accessed' => 'accessed',
		'uri'      => 'uri',
		'id'       => 'id',
	];

	/* ───────────── 定義 ───────────── */

	/**
	 * 404 監控工具（模組沒開回空陣列）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		if ( ! YSRankMathPack::module_active( '404-monitor' ) ) {
			return [];
		}
		return [
			'404-list'   => [
				'label'        => '列出 404 紀錄',
				'description'  => '列出 Rank Math 404 監控記到的「找不到頁面」網址：每筆的 id、uri（解碼後，等於 exact 轉址的來源寫法）、url、被打了幾次 hits、最後一次 accessed（進階模式另有 referer、user_agent），以及這個網址是不是已經有轉址（redirection）。預設依次數由多到少。search 比對網址裡的一段文字，不能含 /。要幫某筆建轉址：rankmath-redirects-create 帶 from_404_id。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => self::CAP,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'page'     => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
						'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ],
						'search'   => [ 'type' => 'string', 'maxLength' => 200, 'description' => '網址裡的一段文字（例 old-page）；不能含 /（Rank Math 搜尋時會把 / 編碼，比對不到）。' ],
						'orderby'  => [ 'type' => 'string', 'enum' => array_keys( self::ORDERBY ), 'default' => 'hits', 'description' => 'hits＝次數、accessed＝最後一次時間、uri、id。' ],
						'order'    => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'desc' ],
					],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'list_items' ],
				'permission'   => [ self::class, 'can_read' ],
			],
			'404-delete' => [
				'label'         => '刪除 404 紀錄',
				'description'   => '刪除 Rank Math 的 404 紀錄：ids（一次最多 ' . self::MAX_DELETE . ' 筆）或 all: true（清空全部紀錄，要網站管理員核准），二擇一。只刪紀錄，不影響網站與轉址；之後再有人打到同一個網址會重新記一筆。',
				'risk'          => YSAbilityPolicy::RISK_WRITE,
				'capability'    => self::CAP,
				'input_schema'  => [
					'type'                 => 'object',
					'properties'           => [
						'ids' => [
							'type'     => 'array',
							'items'    => [ 'type' => 'integer', 'minimum' => 1 ],
							'minItems' => 1,
							'maxItems' => self::MAX_DELETE,
						],
						'all' => [ 'type' => 'boolean', 'description' => 'true＝清空全部 404 紀錄（要核准）。' ],
					],
					'additionalProperties' => false,
				],
				'execute'       => [ self::class, 'delete' ],
				'permission'    => [ self::class, 'can_write' ],
				'validate'      => [ self::class, 'validate_delete' ],
				'preview'       => [ self::class, 'preview_delete' ],
				'approval_when' => [ self::class, 'approval_when_delete' ],
			],
		];
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * 讀：rank_math_404_monitor。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		unset( $input );
		return YSPermission::cap( self::CAP, '讀取 Rank Math 的 404 紀錄' );
	}

	/**
	 * 刪：rank_math_404_monitor。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_write( $input = null ) {
		unset( $input );
		return YSPermission::cap( self::CAP, '刪除 Rank Math 的 404 紀錄' );
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * rankmath-404-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_items( $input = null ) {
		$ready = self::ready();
		if ( true !== $ready ) {
			return $ready;
		}
		$in     = is_array( $input ) ? $input : [];
		$search = is_string( $in['search'] ?? null ) ? mb_substr( trim( wp_strip_all_tags( $in['search'] ) ), 0, 200 ) : '';
		if ( false !== strpos( $search, '/' ) ) {
			return new \WP_Error( 'ys_mcp_rm_404_search', 'search 不能含 /（Rank Math 的 404 搜尋會把 / 編碼後比對，永遠找不到）；請只搜網址裡的一段，例 old-page。' );
		}
		$page     = max( 1, YSPermission::int_arg( $in, 'page' ) );
		$per_page = YSPermission::int_arg( $in, 'per_page' );
		$per_page = $per_page > 0 ? min( 100, $per_page ) : 20;
		$orderby  = is_string( $in['orderby'] ?? null ) && isset( self::ORDERBY[ $in['orderby'] ] ) ? self::ORDERBY[ $in['orderby'] ] : 'times_accessed';
		$order    = 'asc' === ( $in['order'] ?? 'desc' ) ? 'ASC' : 'DESC';
		$result   = \RankMath\Monitor\DB::get_logs(
			[
				'orderby' => $orderby,
				'order'   => $order,
				'limit'   => $per_page,
				'paged'   => $page,
				'search'  => $search,
			]
		);
		$check    = self::can_match_redirections();
		$items    = [];
		foreach ( (array) ( $result['logs'] ?? [] ) as $row ) {
			if ( is_array( $row ) ) {
				$items[] = self::present( $row, $check );
			}
		}
		$total = (int) ( $result['count'] ?? 0 );
		$stats = \RankMath\Monitor\DB::get_stats();
		$mode  = self::mode();
		return [
			'items'       => $items,
			'total'       => $total,
			'page'        => $page,
			'per_page'    => $per_page,
			'total_pages' => (int) ceil( $total / $per_page ),
			'stats'       => [
				'logs' => (int) ( is_object( $stats ) ? ( $stats->total ?? 0 ) : 0 ),
				'hits' => (int) ( is_object( $stats ) ? ( $stats->hits ?? 0 ) : 0 ),
			],
			'mode'        => $mode,
			'note'        => ( 'simple' === $mode ? '簡易模式：同一個網址只記一筆，hits 是累計次數。' : '進階模式：每次都記一筆（含 referer、user_agent），同一個網址會有很多筆。' )
				. ( $check ? '' : '（轉址模組沒開，沒有比對 redirection。）' ),
		];
	}

	/**
	 * 一筆 404 紀錄（rankmath-redirects-create 的 from_404_id 用）。
	 *
	 * @param int $id 紀錄 ID。
	 * @return array{id: int, uri: string, uri_raw: string, hits: int}|\WP_Error
	 */
	public static function find_log( int $id ) {
		$ready = self::ready();
		if ( true !== $ready ) {
			return $ready;
		}
		if ( $id > 0 ) {
			$result = \RankMath\Monitor\DB::get_logs(
				[
					'ids'     => [ $id ],
					'orderby' => '',
					'limit'   => 1,
					'paged'   => 1,
				]
			);
			foreach ( (array) ( $result['logs'] ?? [] ) as $row ) {
				if ( is_array( $row ) && (int) ( $row['id'] ?? 0 ) === $id ) {
					return [
						'id'      => $id,
						'uri'     => urldecode( (string) $row['uri'] ),
						'uri_raw' => (string) $row['uri'],
						'hits'    => (int) ( $row['times_accessed'] ?? 0 ),
					];
				}
			}
		}
		return new \WP_Error( 'ys_mcp_rm_404_not_found', '找不到 404 紀錄 #' . $id . '（先用 rankmath-404-list 找 id；紀錄可能已被清掉）。' );
	}

	/* ───────────── 刪除 ───────────── */

	/**
	 * rankmath-404-delete 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$plan = self::plan_delete( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * all: true（清空）要核准。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function approval_when_delete( $input = null ): bool {
		return is_array( $input ) && true === ( $input['all'] ?? null );
	}

	/**
	 * rankmath-404-delete 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_delete( $input = null ): array {
		$plan = self::plan_delete( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => __( '刪除 404 紀錄（輸入有誤，執行時會被拒絕）', 'ys-mcp' ),
				'rows'     => [],
				'warnings' => [ $plan->get_error_message() ],
			];
		}
		if ( $plan['all'] ) {
			return [
				'summary'  => sprintf( /* translators: %s: 幾筆 */ __( '清空 Rank Math 的 404 紀錄（共 %s 筆）', 'ys-mcp' ), $plan['count'] ),
				'rows'     => [
					[
						'label' => __( '404 紀錄', 'ys-mcp' ),
						'value' => sprintf( /* translators: %s: 幾筆 */ __( '%s 筆 → 0 筆', 'ys-mcp' ), $plan['count'] ),
						'tone'  => 'danger',
					],
				],
				'warnings' => [ __( '清空後無法復原；之前記到的網址與次數都會消失（網站與轉址不受影響）。', 'ys-mcp' ) ],
			];
		}
		$rows = [];
		foreach ( $plan['rows'] as $row ) {
			$rows[] = [
				'label' => sprintf( /* translators: 1: 紀錄編號 2: 次數 */ __( '#%1$s（%2$s 次）', 'ys-mcp' ), $row['id'], $row['hits'] ),
				'value' => $row['uri'],
				'tone'  => 'warning',
			];
		}
		return [
			'summary'  => sprintf( /* translators: %s: 幾筆 */ __( '刪除 %s 筆 Rank Math 404 紀錄', 'ys-mcp' ), count( $plan['rows'] ) ),
			'rows'     => $rows,
			'warnings' => [],
		];
	}

	/**
	 * rankmath-404-delete。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$plan = self::plan_delete( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( $plan['all'] ) {
			\RankMath\Monitor\DB::clear_logs();
			$left = (int) \RankMath\Monitor\DB::get_count();
			if ( 0 !== $left ) {
				return new \WP_Error( 'ys_mcp_rm_readback_failed', '清空後讀回還有 ' . $left . ' 筆 404 紀錄（可能是清空時剛好有新的 404 被記下）。' );
			}
			return [
				'message' => '已清空 Rank Math 的 404 紀錄（原本 ' . $plan['count'] . ' 筆）。',
				'deleted' => $plan['count'],
			];
		}
		$ids = array_map( 'intval', array_keys( $plan['rows'] ) );
		\RankMath\Monitor\DB::delete_log( $ids );
		$check = \RankMath\Monitor\DB::get_logs(
			[
				'ids'     => $ids,
				'orderby' => '',
				'limit'   => count( $ids ),
				'paged'   => 1,
			]
		);
		$left  = [];
		foreach ( (array) ( $check['logs'] ?? [] ) as $row ) {
			$left[] = (int) ( $row['id'] ?? 0 );
		}
		if ( [] !== $left ) {
			return new \WP_Error( 'ys_mcp_rm_readback_failed', '刪除後讀回 #' . implode( '、#', $left ) . ' 還在。' );
		}
		return [
			'message' => '已刪除 ' . count( $ids ) . ' 筆 404 紀錄。',
			'deleted' => array_values( $plan['rows'] ),
		];
	}

	/**
	 * 刪除的檢查：ids 與 all 二擇一；ids 每筆都要在。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{all: bool, count: int, rows: array<int, array<string, mixed>>}|\WP_Error
	 */
	private static function plan_delete( array $input ) {
		$ready = self::ready();
		if ( true !== $ready ) {
			return $ready;
		}
		$all     = true === ( $input['all'] ?? null );
		$has_ids = array_key_exists( 'ids', $input );
		if ( $all === $has_ids ) {
			return new \WP_Error( 'ys_mcp_rm_404_target', 'ids（要刪的紀錄 ID）與 all: true（清空全部）要給、而且只能給其中一個。' );
		}
		if ( $all ) {
			return [
				'all'   => true,
				'count' => (int) \RankMath\Monitor\DB::get_count(),
				'rows'  => [],
			];
		}
		$ids = [];
		foreach ( (array) $input['ids'] as $raw ) {
			if ( ( is_int( $raw ) || ( is_string( $raw ) && ctype_digit( $raw ) ) ) && (int) $raw > 0 ) {
				$ids[ (int) $raw ] = true;
			}
		}
		if ( [] === $ids ) {
			return new \WP_Error( 'ys_mcp_rm_404_target', 'ids 要是 404 紀錄 ID 的陣列（rankmath-404-list 找）。' );
		}
		if ( count( $ids ) > self::MAX_DELETE ) {
			return new \WP_Error( 'ys_mcp_rm_404_target', '一次最多刪 ' . self::MAX_DELETE . ' 筆；要全部清掉用 all: true。' );
		}
		$found = \RankMath\Monitor\DB::get_logs(
			[
				'ids'     => array_keys( $ids ),
				'orderby' => 'id',
				'order'   => 'ASC',
				'limit'   => count( $ids ),
				'paged'   => 1,
			]
		);
		$rows  = [];
		foreach ( (array) ( $found['logs'] ?? [] ) as $row ) {
			if ( is_array( $row ) ) {
				$rows[ (int) $row['id'] ] = self::present( $row, false );
			}
		}
		$missing = array_values( array_diff( array_keys( $ids ), array_keys( $rows ) ) );
		if ( [] !== $missing ) {
			return new \WP_Error( 'ys_mcp_rm_404_not_found', '找不到 404 紀錄 #' . implode( '、#', $missing ) . '（可能已被刪掉或清空）。' );
		}
		return [
			'all'   => false,
			'count' => count( $rows ),
			'rows'  => $rows,
		];
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * Rank Math 的模組、程式與資料表都在。
	 *
	 * @return true|\WP_Error
	 */
	public static function ready() {
		if ( ! class_exists( '\RankMath\Monitor\DB' ) ) {
			return new \WP_Error( 'ys_mcp_rm_404_unavailable', '這個版本的 Rank Math 沒有 404 監控模組的程式。' );
		}
		if ( ! YSRankMathPack::module_active( '404-monitor' ) ) {
			return new \WP_Error( 'ys_mcp_rm_module_off', 'Rank Math 的 404 Monitor 模組沒有開。' );
		}
		if ( ! YSRankMathRedirectTools::table_exists( self::TABLE ) ) {
			return new \WP_Error( 'ys_mcp_rm_table_missing', 'Rank Math 的 404 紀錄資料表不存在（模組可能不是從 Rank Math 後台開的）。請到 Rank Math → 儀表板 → 模組，把 404 Monitor 關掉再打開（Rank Math 會建資料表），再重試。' );
		}
		return true;
	}

	/**
	 * 404 監控模式：simple（同網址累計次數）或 advanced（每次一筆）。
	 */
	private static function mode(): string {
		$mode = class_exists( '\RankMath\Helper' ) ? \RankMath\Helper::get_settings( 'general.404_monitor_mode' ) : '';
		return 'simple' === $mode ? 'simple' : 'advanced';
	}

	/**
	 * 能不能比對轉址（轉址模組開著、程式與資料表在）。
	 */
	private static function can_match_redirections(): bool {
		return YSRankMathPack::module_active( 'redirections' )
			&& class_exists( '\RankMath\Redirections\DB' )
			&& YSRankMathRedirectTools::table_exists( 'rank_math_redirections' );
	}

	/**
	 * 一筆 → 輸出格式。
	 *
	 * @param array<string, mixed> $row   DB 的一列。
	 * @param bool                 $match 要不要比對轉址。
	 * @return array<string, mixed>
	 */
	private static function present( array $row, bool $match ): array {
		$raw = (string) ( $row['uri'] ?? '' );
		$uri = urldecode( $raw );
		$out = [
			'id'       => (int) ( $row['id'] ?? 0 ),
			'uri'      => $uri,
			'uri_raw'  => $raw,
			'url'      => home_url( '/' . ltrim( $raw, '/' ) ),
			'hits'     => (int) ( $row['times_accessed'] ?? 0 ),
			'accessed' => (string) ( $row['accessed'] ?? '' ),
		];
		if ( '' !== (string) ( $row['referer'] ?? '' ) ) {
			$out['referer'] = (string) $row['referer'];
		}
		if ( '' !== (string) ( $row['user_agent'] ?? '' ) ) {
			$out['user_agent'] = (string) $row['user_agent'];
		}
		if ( $match ) {
			$out['redirection'] = self::redirection_for( $uri );
		}
		return $out;
	}

	/**
	 * 這個網址已經有的轉址（同 Rank Math 404 列表的「View Redirection」：先查轉址快取，再比對生效中的轉址）。
	 *
	 * @param string $uri 解碼後的網址。
	 * @return array{id: int, url_to: string, header_code: int}|null
	 */
	private static function redirection_for( string $uri ): ?array {
		if ( '' === $uri ) {
			return null;
		}
		$id = 0;
		if ( class_exists( '\RankMath\Redirections\Cache' ) && YSRankMathRedirectTools::table_exists( 'rank_math_redirections_cache' ) ) {
			$cached = \RankMath\Redirections\Cache::get_by_url( $uri );
			if ( is_object( $cached ) && isset( $cached->redirection_id ) ) {
				$id = (int) $cached->redirection_id;
			}
		}
		$row = $id > 0 ? \RankMath\Redirections\DB::get_redirection_by_id( $id, 'active' ) : false;
		if ( ! is_array( $row ) ) {
			$row = \RankMath\Redirections\DB::match_redirections( $uri );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		return [
			'id'          => (int) $row['id'],
			'url_to'      => (string) ( $row['url_to'] ?? '' ),
			'header_code' => (int) ( $row['header_code'] ?? 0 ),
		];
	}
}
