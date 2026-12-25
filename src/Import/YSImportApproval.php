<?php
/**
 * 匯入的核准單綁整批每一列的指紋：產生核准預覽時算好放進伺服器端紀錄（YSApprovalPreview::STATE_KEY，不顯示也不寫進工具結果），
 * 核准後執行時照 approval_id 讀回來逐列比（對不上怎麼說由各種匯入自己寫）。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Server\YSToolCaller;

defined( 'ABSPATH' ) || exit;

final class YSImportApproval {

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
}
