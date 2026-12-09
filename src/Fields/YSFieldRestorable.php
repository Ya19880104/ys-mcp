<?php
/**
 * 欄位層：能精準還原的提供者（選填介面，1.4.0）。
 *
 * YSFieldRegistry::commit() 寫入前會先拍快照，某個提供者寫失敗時，用快照把已經寫過的提供者還原。
 * - 有實作這個介面的提供者：用它自己的 snapshot()／restore()（例：ACF 的 repeater、group 要整組還原）。
 * - 沒實作的：登錄照欄位定義的 storage 自己拍快照——kind 是 meta 或 jet（文章、分類、使用者的 meta）時存整個 meta 鍵的所有值，
 *   kind 是 option 時存 option 的值；其他 storage 拍不了，失敗時結果會寫明哪些欄位沒能還原。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

defined( 'ABSPATH' ) || exit;

interface YSFieldRestorable {

	/**
	 * 寫入前的快照（只讀，不准寫）。
	 *
	 * @param int|string           $object_id 物件 ID。
	 * @param array<string, mixed> $prepared  這個提供者 prepare() 回的 prepared（要寫的欄位）。
	 * @return array<string, mixed> 之後原樣交給 restore()。
	 */
	public function snapshot( string $object_type, string $subtype, $object_id, array $prepared ): array;

	/**
	 * 用快照還原。
	 *
	 * @param int|string           $object_id 物件 ID。
	 * @param array<string, mixed> $snapshot  snapshot() 的結果。
	 * @return true|\WP_Error
	 */
	public function restore( string $object_type, string $subtype, $object_id, array $snapshot );
}
