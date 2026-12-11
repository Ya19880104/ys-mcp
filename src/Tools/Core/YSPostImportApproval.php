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
 * 更新的列另外記（複審 F-D）：這一列會動到的現值雜湊（作者、這一列給的分類法現在的分類、主圖、Rank Math 各鍵與主要分類、
 * 匯入鍵、fields 各欄位的現值；這些改了不會動到修改時間），與 fields 會清空或縮短的欄位（F-C 的判斷）。
 * 執行時重算：現值雜湊不同、或多了核准時沒有的清空或縮短欄位（原本不是破壞性、現在是）→ 整批不寫。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\RankMath\YSRankMathImport;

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
		return [
			'fp' => self::fingerprints( $plan ),
			'x'  => self::extras( $plan ),
		];
	}

	/**
	 * 每列（依列索引）會動到的現值雜湊與會清空或縮短的欄位。
	 *
	 * @param array<string, mixed> $plan YSPostImportPlan::build()。
	 * @return array<int, array{s: string, d: string[]}>
	 */
	public static function extras( array $plan ): array {
		$out = [];
		foreach ( $plan['rows'] as $r ) {
			$out[ (int) $r['index'] ] = [
				's' => self::target_state( $r ),
				'd' => array_values( array_map( 'strval', YSPostImportPlan::cleared_fields( $r ) ) ),
			];
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * 更新的列會動到的現值雜湊（作者、分類、主圖、Rank Math、匯入鍵、fields 現值）；不是更新回空字串。
	 *
	 * @param array<string, mixed> $r 列的規劃。
	 */
	public static function target_state( array $r ): string {
		if ( 'update' !== (string) $r['action'] || ! $r['post'] instanceof \WP_Post ) {
			return '';
		}
		$id  = (int) $r['post']->ID;
		$row = self::row( $id );
		$now = [
			'author' => null !== $row ? (int) $row->post_author : 0,
			'fields' => $r['fields_before'],
			'terms'  => [],
			'thumb'  => is_array( $r['featured'] ) ? (int) get_post_thumbnail_id( $id ) : null,
			'rm'     => [],
			'pt'     => [],
			'key'    => (string) get_post_meta( $id, YSPostImportPlan::KEY_META, true ),
		];
		foreach ( array_keys( $r['taxonomies'] ) as $tax ) {
			$ids = wp_get_object_terms( $id, (string) $tax, [ 'fields' => 'ids' ] );
			$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : [];
			sort( $ids );
			$now['terms'][ (string) $tax ] = $ids;
		}
		foreach ( array_keys( $r['rank_math'] ) as $key ) {
			$now['rm'][ (string) $key ] = YSRankMathImport::current( $id, (string) $key );
		}
		foreach ( array_keys( $r['primary'] ) as $tax ) {
			$now['pt'][ (string) $tax ] = YSRankMathImport::current_primary( $id, (string) $tax );
		}
		return substr( md5( (string) wp_json_encode( $now ) ), 0, 16 );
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
		$state = self::approved_state( $approval_id );
		return null !== $state ? $state['fp'] : null;
	}

	/**
	 * 核准單記的整份紀錄（指紋與每列的現值雜湊、清空欄位）；沒有或不完整回 null。
	 *
	 * @param int $approval_id 核准單號。
	 * @return array{fp: string[], x: array<int, array{s: string, d: string[]}>}|null
	 */
	public static function approved_state( int $approval_id ): ?array {
		if ( $approval_id <= 0 ) {
			return null;
		}
		$row   = YSApprovalRepository::find( $approval_id );
		$state = is_array( $row ) ? YSApprovalPreview::tool_state( (string) ( $row['human_preview'] ?? '' ) ) : null;
		if ( ! is_array( $state ) || ! is_array( $state['fp'] ?? null ) || ! is_array( $state['x'] ?? null ) ) {
			return null;
		}
		$x = [];
		foreach ( array_values( $state['x'] ) as $one ) {
			$x[] = [
				's' => is_array( $one ) ? (string) ( $one['s'] ?? '' ) : '',
				'd' => is_array( $one ) && is_array( $one['d'] ?? null ) ? array_values( array_map( 'strval', $one['d'] ) ) : [],
			];
		}
		return [
			'fp' => array_values( array_map( 'strval', $state['fp'] ) ),
			'x'  => $x,
		];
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
		$state = self::approved_state( $approval );
		if ( null === $state ) {
			return new \WP_Error( self::CODE, '整批中止，沒有寫入：核准單沒有記下開單時每一列比對到的文章（預覽產生失敗）。請先用 posts-import-preview 重新預覽，再送一次（會開新的核准單）。' );
		}
		$want  = $state['fp'];
		$now   = self::fingerprints( $plan );
		$extra = self::extras( $plan );
		$lines = [];
		if ( count( $want ) !== count( $now ) ) {
			$lines[] = '列數不同（核准時 ' . count( $want ) . ' 列，現在 ' . count( $now ) . ' 列）。';
		}
		foreach ( $now as $i => $fp ) {
			$old = $want[ $i ] ?? '';
			if ( $old !== $fp ) {
				$then    = self::describe( $old );
				$current = self::describe( $fp );
				$lines[] = $then === $current
					? '第 ' . ( $i + 1 ) . ' 列（' . $current . '：標題、內文、摘要、代稱或狀態在核准之後被改過）。'
					: '第 ' . ( $i + 1 ) . ' 列（核准時：' . $then . '；現在：' . $current . '）。';
				continue;
			}
			$was = $state['x'][ $i ] ?? null;
			$cur = $extra[ $i ] ?? [ 's' => '', 'd' => [] ];
			// 核准時沒有清空、現在會清空或縮短的欄位（原本不是破壞性的寫入變成破壞性）。
			$new_danger = array_values( array_diff( $cur['d'], is_array( $was ) ? $was['d'] : [] ) );
			if ( [] !== $new_danger ) {
				$lines[] = '第 ' . ( $i + 1 ) . ' 列（' . self::describe( $fp ) . '）：核准時不會清空，現在會清空或縮短 ' . implode( '、', $new_danger ) . '（破壞性）。';
			} elseif ( ! is_array( $was ) || $was['s'] !== $cur['s'] ) {
				$lines[] = '第 ' . ( $i + 1 ) . ' 列（' . self::describe( $fp ) . '）：作者、分類、主圖、Rank Math、匯入鍵或自訂欄位在核准之後被改過。';
			}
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
