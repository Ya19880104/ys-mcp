<?php
/**
 * 稽核紀錄：每次 tools/call 寫一筆（允許、拒絕、待核准、錯誤）
 *
 * 輸入摘要先經 YSSecretMasker 遮蔽、再截斷；訊息經 YSErrorSanitizer 去掉路徑與 SQL。
 * 寫入失敗不影響工具呼叫（稽核表壞掉時不讓 MCP 整個掛掉，但會留 PHP error_log）。
 *
 * @package YangSheep\MCP\Audit
 */

namespace YangSheep\MCP\Audit;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Security\YSErrorSanitizer;
use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSAuditRepository {

	public const RESULT_SUCCESS = 'success';
	public const RESULT_DENIED  = 'denied';
	public const RESULT_PENDING = 'pending';
	public const RESULT_ERROR   = 'error';

	/** 結果代碼與顯示文字。 */
	public const RESULTS = [
		self::RESULT_SUCCESS => '成功',
		self::RESULT_DENIED  => '拒絕',
		self::RESULT_PENDING => '待核准',
		self::RESULT_ERROR   => '錯誤',
	];

	/**
	 * 1.8.0：結果的顯示文字（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function result_labels(): array {
		return [
			self::RESULT_SUCCESS => __( '成功', 'ys-mcp' ),
			self::RESULT_DENIED  => YSAdminUi::pick( __( '拒絕|結果', 'ys-mcp' ) ),
			self::RESULT_PENDING => __( '待核准', 'ys-mcp' ),
			self::RESULT_ERROR   => __( '錯誤', 'ys-mcp' ),
		];
	}

	/** 輸入摘要最長幾個字元。 */
	private const SUMMARY_MAX = 2000;

	private static function table(): string {
		return YSTableMaker::table( 'audit' );
	}

	/**
	 * 寫一筆。
	 *
	 * @param array<string, mixed> $entry agent_id、user_id、ability、result、error_code、message、duration_ms、ip、input、approval_id。
	 */
	public static function record( array $entry ): void {
		global $wpdb;

		$summary = '';
		if ( array_key_exists( 'input', $entry ) && null !== $entry['input'] ) {
			$summary = (string) wp_json_encode( YSSecretMasker::mask_value( $entry['input'] ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( mb_strlen( $summary ) > self::SUMMARY_MAX ) {
				$summary = mb_substr( $summary, 0, self::SUMMARY_MAX ) . '…';
			}
		}

		$result = (string) ( $entry['result'] ?? '' );
		if ( ! array_key_exists( $result, self::RESULTS ) ) {
			$result = self::RESULT_ERROR;
		}

		$wpdb->suppress_errors( true );
		$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			[
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'agent_id'      => (int) ( $entry['agent_id'] ?? 0 ),
				'user_id'       => (int) ( $entry['user_id'] ?? 0 ),
				'ability'       => mb_substr( (string) ( $entry['ability'] ?? '' ), 0, 191 ),
				'result'        => $result,
				'error_code'    => mb_substr( sanitize_key( (string) ( $entry['error_code'] ?? '' ) ), 0, 100 ),
				// 沒有訊息（成功的呼叫）就留空；clean() 會把空字串補成「工具執行失敗」，只能用在錯誤上。
				'message'       => '' === trim( (string) ( $entry['message'] ?? '' ) ) ? '' : mb_substr( YSErrorSanitizer::clean( (string) $entry['message'] ), 0, 500 ),
				'duration_ms'   => max( 0, (int) ( $entry['duration_ms'] ?? 0 ) ),
				'ip'            => mb_substr( (string) ( $entry['ip'] ?? '' ), 0, 45 ),
				'input_summary' => $summary,
				'approval_id'   => (int) ( $entry['approval_id'] ?? 0 ),
			],
			[ '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d' ]
		);
		$wpdb->suppress_errors( false );
		if ( false === $ok ) {
			error_log( 'YS MCP：稽核紀錄寫入失敗（' . (string) ( $entry['ability'] ?? '' ) . '）。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * 分頁查詢。
	 *
	 * @param array<string, mixed> $filters agent_id、user_id、result、ability（部分比對）、from、to（網站時區的 YYYY-MM-DD）。
	 * @param int                  $page    頁碼。
	 * @param int                  $per_page 每頁筆數。
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function paginate( array $filters, int $page, int $per_page ): array {
		global $wpdb;
		$where = [ '1=1' ];
		$args  = [];
		if ( ! empty( $filters['agent_id'] ) ) {
			$where[] = 'agent_id = %d';
			$args[]  = (int) $filters['agent_id'];
		}
		// 只列這個帳號的紀錄（「連線 AI 助理 → 我的使用紀錄」，0.2.0-beta.2）。
		if ( ! empty( $filters['user_id'] ) ) {
			$where[] = 'user_id = %d';
			$args[]  = (int) $filters['user_id'];
		}
		if ( ! empty( $filters['result'] ) && array_key_exists( (string) $filters['result'], self::RESULTS ) ) {
			$where[] = 'result = %s';
			$args[]  = (string) $filters['result'];
		}
		if ( ! empty( $filters['ability'] ) ) {
			$where[] = 'ability LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( (string) $filters['ability'] ) . '%';
		}
		if ( ! empty( $filters['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $filters['from'] ) ) {
			$where[] = 'created_at >= %s';
			$args[]  = get_gmt_from_date( $filters['from'] . ' 00:00:00' );
		}
		if ( ! empty( $filters['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $filters['to'] ) ) {
			$where[] = 'created_at <= %s';
			$args[]  = get_gmt_from_date( $filters['to'] . ' 23:59:59' );
		}
		$sql_where = implode( ' AND ', $where );
		$offset    = max( 0, ( $page - 1 ) * $per_page );
		$count     = 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $sql_where;
		$list      = 'SELECT * FROM ' . self::table() . ' WHERE ' . $sql_where . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名固定、條件都是 placeholder
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count, ...$args ) ) : $wpdb->get_var( $count ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( $list, ...array_merge( $args, [ $per_page, $offset ] ) ), ARRAY_A );
		// phpcs:enable
		return [
			'rows'  => is_array( $rows ) ? $rows : [],
			'total' => $total,
		];
	}

	/**
	 * 最近 N 小時的筆數（總覽頁）。
	 *
	 * @param int    $hours      小時。
	 * @param string $result     只數這個結果（空＝全部；MCP 主控台的「被拒」，0.4.0-beta.1）。
	 * @param bool   $tools_only 只數工具呼叫（ability 不是空的；不含代理操作、OAuth 事件）。
	 */
	public static function count_since( int $hours, string $result = '', bool $tools_only = false ): int {
		global $wpdb;
		$where = 'created_at >= %s';
		$args  = [ gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS ) ];
		if ( '' !== $result && array_key_exists( $result, self::RESULTS ) ) {
			$where .= ' AND result = %s';
			$args[] = $result;
		}
		if ( $tools_only ) {
			$where .= " AND ability <> ''";
		}
		$wpdb->suppress_errors( true );
		$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $where, ...$args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( false );
		return $n;
	}

	/**
	 * 刪掉某時間以前的紀錄。
	 *
	 * @param string $before UTC 時間。
	 * @param int    $limit  一次最多刪幾筆。
	 */
	public static function delete_before( string $before, int $limit = 5000 ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created_at < %s LIMIT %d', $before, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
}
