<?php
/**
 * posts-import：寫到一半的新文章標記與清理（1.4.0；比照商品匯入的 YSWooImportPartial）。
 *
 * 新建的文章在 wp_insert_post 那一次就帶 meta _ys_mcp_post_import_partial（跟匯入鍵一起，meta_input），整列寫完才拿掉；
 * 某一列失敗或時間用完時那一列還原（新建的整篇刪掉，連標記一起）。
 * 程序在寫到一半時被砍掉（逾時、記憶體不足）時標記會留下來：
 * - 規劃（YSPostImportPlan）把「帶標記、而且不是上線狀態」的文章當成不存在（直接查資料表），重送時這一列是新建，不會被當成已存在而略過；
 * - 下一次 posts-import 拿到匯入鍵後、重新規劃前，clean() 把它們丟到垃圾桶（不永久刪除；網站關掉垃圾桶時只拿掉標記、文章留著）；
 *   帶標記但已經是上線狀態的（最後一步改狀態之後才中斷，內容是完整的）只拿掉標記。
 * 只有 posts-import 會寫這個標記，而且整批都拿著匯入鍵（同一個站一次只跑一批），所以拿到鎖時還在的標記一定是中斷留下的。
 * 跟商品匯入的標記分開（不同 meta key），兩邊的清理互不影響。解除安裝時一律清（YSImportUninstall::RUNTIME_META）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

defined( 'ABSPATH' ) || exit;

final class YSPostImportPartial {

	/** 標記的 meta key。 */
	public const META = '_ys_mcp_post_import_partial';

	/** 一次最多清幾篇。 */
	private const MAX_CLEAN = 100;

	/**
	 * 一列的標記值（輸入雜湊前 12 碼＋列索引；只用來看出是哪一批）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @param int                  $index 列索引。
	 */
	public static function tag( array $input, int $index ): string {
		return 'p:' . substr( md5( (string) wp_json_encode( $input ) ), 0, 12 ) . ':' . $index;
	}

	/**
	 * 是不是中斷留下的半成品：帶標記、而且不是上線狀態（直接查資料表，不看快取：別的請求剛寫完、拿掉標記也看得到）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function is_partial( int $post_id ): bool {
		global $wpdb;
		if ( $post_id <= 0 ) {
			return false;
		}
		$status = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.post_status FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.ID = %d AND m.meta_key = %s LIMIT 1",
				$post_id,
				self::META
			)
		);
		return null !== $status && ! in_array( (string) $status, YSPostImportPlan::LIVE, true );
	}

	/**
	 * 整列寫完：拿掉標記。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function unmark( int $post_id ): void {
		if ( $post_id > 0 ) {
			delete_post_meta( $post_id, self::META );
		}
	}

	/**
	 * 清掉中斷留下的半成品（呼叫端要拿著 posts-import 的匯入鎖）：不是上線狀態的丟到垃圾桶，上線狀態的只拿掉標記。
	 *
	 * @return array{trashed: int[], unmarked: int[]}
	 */
	public static function clean(): array {
		global $wpdb;
		$out  = [
			'trashed'  => [],
			'unmarked' => [],
		];
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT p.ID, p.post_status FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s ORDER BY p.ID ASC LIMIT %d",
				self::META,
				self::MAX_CLEAN
			)
		);
		foreach ( (array) $rows as $row ) {
			$id     = (int) $row->ID;
			$status = (string) $row->post_status;
			// 網站關掉垃圾桶（EMPTY_TRASH_DAYS＝0）時 wp_trash_post 會直接永久刪除：這裡不刪，只拿掉標記。
			if ( 'trash' !== $status && ! in_array( $status, YSPostImportPlan::LIVE, true ) && EMPTY_TRASH_DAYS && wp_trash_post( $id ) ) {
				$out['trashed'][] = $id;
			} else {
				$out['unmarked'][] = $id;
			}
			delete_post_meta( $id, self::META );
		}
		return $out;
	}
}
