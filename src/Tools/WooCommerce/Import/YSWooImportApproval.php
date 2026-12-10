<?php
/**
 * 商品匯入：核准單綁比對結果（審查 3）。
 *
 * 核准綁的是輸入（雜湊），但同樣的輸入在預覽與執行之間比對到的商品可能變了（有人改了商品、刪了、或新增了同 SKU 的商品）。
 * 預覽時把每列的比對指紋（YSWooImportPlanner::fingerprint：動作、商品 id、修改時間）放進核准單（YSApprovalPreview 的 ys_state，
 * 伺服器端紀錄、不顯示）；執行時（YSToolCaller::executing_approval() 有核准單號）讀回，重新規劃後逐列比，對不上的那一列不寫、
 * 回錯誤請重新預覽。沒有經核准執行（自動模式、WP-CLI、測具直接呼叫）不比。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Server\YSToolCaller;

defined( 'ABSPATH' ) || exit;

final class YSWooImportApproval {

	/** 核准單沒有記下比對結果時的訊息。 */
	public const MISSING = '核准單沒有記下預覽時的比對結果（預覽產生失敗或是舊的核准單），這一列沒有寫入；請重新送出，開一張新的核准單。';

	/**
	 * 這次執行用的核准單號（不是經核准執行回 0）。
	 */
	public static function approval_id(): int {
		return class_exists( YSToolCaller::class ) ? YSToolCaller::executing_approval() : 0;
	}

	/**
	 * 核准預覽要附的伺服器端紀錄。
	 *
	 * @param string[] $fingerprints 每列（依列索引）的指紋。
	 * @return array<string, mixed>
	 */
	public static function state( array $fingerprints ): array {
		return [ 'fp' => array_values( array_map( 'strval', $fingerprints ) ) ];
	}

	/**
	 * 核准單記的每列指紋（依列索引）；沒有回 null。
	 *
	 * @param int $approval_id 核准單號。
	 * @return string[]|null
	 */
	public static function fingerprints( int $approval_id ): ?array {
		if ( $approval_id <= 0 ) {
			return null;
		}
		$row   = YSApprovalRepository::find( $approval_id );
		$state = is_array( $row ) ? YSApprovalPreview::tool_state( (string) ( $row['human_preview'] ?? '' ) ) : null;
		return is_array( $state ) && is_array( $state['fp'] ?? null ) ? array_values( array_map( 'strval', $state['fp'] ) ) : null;
	}

	/**
	 * 對不上的訊息。
	 *
	 * @param string $want 核准時的指紋。
	 * @param string $now  現在的指紋。
	 */
	public static function mismatch( string $want, string $now ): string {
		return '核准之後這一列比對到的商品變了（核准時：' . YSWooImportPlanner::describe_fingerprint( $want ) . '；現在：' . YSWooImportPlanner::describe_fingerprint( $now ) . '），這一列沒有寫入；請重新預覽並送核准。';
	}
}
