<?php
/**
 * 建立一個檔案匯入的背景工作：列切成一段一段存進工作資料表，寫好才排第一次執行與看門狗。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

final class YSImportFileJob {

	/** 每一種匯入都有的結果分類。 */
	public const ACTIONS = [ 'created', 'updated', 'skipped', 'failed' ];

	/**
	 * 建立工作。
	 *
	 * @param array<string, mixed>             $job     工作紀錄（runner、source、format、hash、options…；total 與 chunk 這裡補）。
	 * @param array<int, array<string, mixed>> $rows    全部的列。
	 * @param array<string, mixed>|null        $extra   整個檔案共用、執行時只讀的資料（存在 k；沒有給 null）。
	 * @param string[]                         $actions 結果分類（查進度時一種一個數字）。
	 * @return string|\WP_Error 工作 id。
	 */
	public static function create( array $job, array $rows, ?array $extra = null, array $actions = self::ACTIONS ) {
		$id = YSImportJobs::create(
			YSImportJobs::TYPE_FILE,
			$job + [
				'total' => count( $rows ),
				'chunk' => YSImportFileLoop::CHUNK,
			]
		);
		$ok = '' !== $id;
		foreach ( $ok ? array_chunk( $rows, YSImportFileLoop::CHUNK ) : [] as $n => $chunk ) {
			$ok = $ok && YSImportJobs::set_part( $id, 'c' . $n, $chunk );
		}
		if ( null !== $extra ) {
			$ok = $ok && YSImportJobs::set_part( $id, 'k', $extra );
		}
		$ok = $ok && YSImportJobs::set_part(
			$id,
			's',
			[
				'cursor'    => 0,
				'runs'      => 0,
				'counts'    => array_fill_keys( $actions, 0 ),
				'rows_done' => false,
				'deferred'  => [],
			]
		);
		if ( ! $ok ) {
			if ( '' !== $id ) {
				YSImportJobs::delete( $id );
			}
			return new \WP_Error( 'ys_mcp_import_job_write', '工作資料寫不進資料庫（資料表 ' . YSImportJobs::table() . '），沒有建立工作。請再送一次；一直出現請網站管理員檢查資料庫（這張資料表要能寫入）。' );
		}
		YSImportJobs::enqueue( YSImportJobs::HOOK_RUN, [ $id, 0 ] );
		YSImportJobs::schedule_watch( $id );
		return $id;
	}
}
