<?php
/**
 * posts-import：核准單綁比對結果（1.4.0；比照商品匯入的 YSWooImportApproval）。
 *
 * 核准綁的是輸入（雜湊），但同樣的輸入在開單與執行之間比對到的文章可能變了：例如核准「slug x 新建並發佈」之後，
 * 有人先建了一篇 slug x 的草稿再重送，同樣的輸入就變成「更新那篇草稿並發佈」，發佈出去的內容（主圖、欄位、作者…）不是核准時看到的。
 * 開單時（核准單預覽）把每列的比對指紋放進核准單（YSApprovalPreview 的 ys_state，伺服器端紀錄、不顯示）；
 * 經核准執行時（YSToolCaller::executing_approval() 有核准單號）拿到匯入鎖、重新規劃後逐列比，任何一列對不上就整批不寫，
 * 回錯誤請重新預覽（重送會開新的核准單）。沒有經核准執行（全部草稿照授權自動、WP-CLI、測具直接呼叫）不比。
 *
 * 指紋：新建＝c；略過＝s<id>；更新＝u<id>@<修改時間 GMT>#<內容 hash 前 12 碼>；不合格＝e。
 * 修改時間與內容直接查資料表（別的程序剛改的也看得到；同一秒內改了狀態、標題、內文也比得出來）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Server\YSToolCaller;

defined( 'ABSPATH' ) || exit;

final class YSPostImportApproval {

	/** 錯誤代碼。 */
	public const CODE = 'ys_mcp_import_approval_changed';

	/**
	 * 這次執行用的核准單號（不是經核准執行回 0）。
	 */
	public static function approval_id(): int {
		return class_exists( YSToolCaller::class ) ? YSToolCaller::executing_approval() : 0;
	}

	/**
	 * 核准預覽要附的伺服器端紀錄。
	 *
	 * @param array<string, mixed> $plan YSPostImportPlan::build()。
	 * @return array<string, mixed>
	 */
	public static function state( array $plan ): array {
		return [ 'fp' => self::fingerprints( $plan ) ];
	}

	/**
	 * 每列（依列索引）的指紋。
	 *
	 * @param array<string, mixed> $plan YSPostImportPlan::build()。
	 * @return string[]
	 */
	public static function fingerprints( array $plan ): array {
		$out = [];
		foreach ( $plan['rows'] as $r ) {
			$out[ (int) $r['index'] ] = self::fingerprint( $r );
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * 一列的指紋。
	 *
	 * @param array<string, mixed> $r 列的規劃。
	 */
	public static function fingerprint( array $r ): string {
		$id = $r['post'] instanceof \WP_Post ? (int) $r['post']->ID : 0;
		switch ( (string) $r['action'] ) {
			case 'create':
				return 'c';
			case 'skip':
				return 's' . $id;
			case 'update':
				$row = self::row( $id );
				if ( null === $row ) {
					return 'u' . $id . '@';
				}
				return 'u' . $id . '@' . $row->post_modified_gmt . '#' . substr( YSPostImportPlan::hash( $row ), 0, 12 );
		}
		return 'e';
	}

	/**
	 * 核准單記的每列指紋；沒有回 null（預覽產生失敗或核准單不是這支工具開的）。
	 *
	 * @param int $approval_id 核准單號。
	 * @return string[]|null
	 */
	public static function approved( int $approval_id ): ?array {
		if ( $approval_id <= 0 ) {
			return null;
		}
		$row   = YSApprovalRepository::find( $approval_id );
		$state = is_array( $row ) ? YSApprovalPreview::tool_state( (string) ( $row['human_preview'] ?? '' ) ) : null;
		return is_array( $state ) && is_array( $state['fp'] ?? null ) ? array_values( array_map( 'strval', $state['fp'] ) ) : null;
	}

	/**
	 * 經核准執行時，現在的規劃要跟核准時一樣（不是經核准執行一律通過）。
	 *
	 * @param array<string, mixed> $plan 拿到匯入鎖後重新規劃的結果。
	 * @return true|\WP_Error
	 */
	public static function check( array $plan ) {
		$approval = self::approval_id();
		if ( $approval <= 0 ) {
			return true;
		}
		$want = self::approved( $approval );
		if ( null === $want ) {
			return new \WP_Error( self::CODE, '整批中止，沒有寫入：核准單沒有記下開單時每一列比對到的文章（預覽產生失敗）。請先用 posts-import-preview 重新預覽，再送一次（會開新的核准單）。' );
		}
		$now   = self::fingerprints( $plan );
		$lines = [];
		if ( count( $want ) !== count( $now ) ) {
			$lines[] = '列數不同（核准時 ' . count( $want ) . ' 列，現在 ' . count( $now ) . ' 列）。';
		}
		foreach ( $now as $i => $fp ) {
			$old = $want[ $i ] ?? '';
			if ( $old === $fp ) {
				continue;
			}
			$then    = self::describe( $old );
			$current = self::describe( $fp );
			$lines[] = $then === $current
				? '第 ' . ( $i + 1 ) . ' 列（' . $current . '：標題、內文、摘要、代稱或狀態在核准之後被改過）。'
				: '第 ' . ( $i + 1 ) . ' 列（核准時：' . $then . '；現在：' . $current . '）。';
		}
		if ( [] === $lines ) {
			return true;
		}
		return new \WP_Error(
			self::CODE,
			'整批中止，沒有寫入：核准之後比對到的文章變了，跟核准單上的不一樣：' . implode( ' ', array_slice( $lines, 0, 15 ) ) . ' 請先用 posts-import-preview 重新預覽，再送一次（會開新的核准單）。'
		);
	}

	/**
	 * 指紋的說明（錯誤訊息用）。
	 *
	 * @param string $fp fingerprint()。
	 */
	public static function describe( string $fp ): string {
		if ( 'c' === $fp ) {
			return '新建';
		}
		if ( '' === $fp || 'e' === $fp ) {
			return '無法處理';
		}
		if ( 's' === $fp[0] ) {
			return '略過已存在的 #' . substr( $fp, 1 );
		}
		$id   = (string) strtok( substr( $fp, 1 ), '@' );
		$rest = (string) substr( $fp, strlen( $id ) + 2 );
		$time = (string) strtok( $rest, '#' );
		return '更新 #' . $id . ( '' !== $time ? '（修改時間 ' . get_date_from_gmt( $time, 'Y-m-d H:i:s' ) . '）' : '' );
	}

	/**
	 * 文章的資料列（直接查資料表，不看快取）。
	 *
	 * @param int $id 文章 ID。
	 */
	private static function row( int $id ): ?\WP_Post {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_object( $row ) ? new \WP_Post( $row ) : null;
	}
}
