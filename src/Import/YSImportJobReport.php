<?php
/**
 * 查匯入工作的進度與每列結果、取消工作（各種匯入的 import-job-get、import-job-cancel 共用）。
 * 只讀：工作狀態由背景程序與看門狗改；這裡做完了但還沒標記時，回報「收尾中」。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

final class YSImportJobReport {

	/** 每頁最多幾列。 */
	public const MAX_PAGE = 100;

	/** 一次最多掃幾段結果。 */
	private const MAX_SCAN_CHUNKS = 40;

	/** 有自己一組查進度工具的執行者（別組的工具看不到它們的工作）。 */
	public const OWN_TOOLS = [ 'yscart-products' ];

	/** 算「沒有寫好」的結果分類（only: errors 列這些）。 */
	private const BAD = [ 'failed', 'partial', 'uncertain' ];

	/**
	 * 看得到這個工作嗎：要存在、是自己建立的（或有 $cap）、是這一組工具管的；不透露別人的工作存不存在。
	 *
	 * @param mixed  $input  輸入（job_id）。
	 * @param string $cap    看得到全部工作的能力。
	 * @param string $runner 這一組工具只管這種執行者的工作；空字串＝OWN_TOOLS 以外的都管。
	 * @return true|\WP_Error
	 */
	public static function permission( $input, string $cap, string $runner = '' ) {
		$id   = is_array( $input ) && is_string( $input['job_id'] ?? null ) ? $input['job_id'] : '';
		$job  = YSImportJobs::get( $id );
		$kind = (string) ( $job['runner'] ?? '' );
		$mine = '' !== $runner ? $kind === $runner : ! in_array( $kind, self::OWN_TOOLS, true );
		if ( null === $job || ! $mine || ! YSImportJobs::owner_ok( $job, $cap ) ) {
			return new \WP_Error( 'ys_mcp_import_job_not_found', '找不到這個匯入工作（可能已經過期清掉，或不是這個帳號建立的）。', [ 'status' => 404 ] );
		}
		return true;
	}

	/**
	 * 進度與每列結果。
	 *
	 * @param mixed $input 輸入（job_id、cursor、limit、only、image_offset）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get( $input ) {
		$input = is_array( $input ) ? $input : [];
		$id    = (string) ( $input['job_id'] ?? '' );
		$job   = YSImportJobs::get( $id );
		if ( null === $job ) {
			return new \WP_Error( 'ys_mcp_import_job_not_found', '找不到這個匯入工作。' );
		}
		$out = [
			'job_id'   => $id,
			'type'     => $job['type'],
			'status'   => $job['status'],
			'created'  => self::local_time( (string) $job['created_gmt'] ),
			'finished' => '' !== (string) $job['finished'] ? self::local_time( (string) $job['finished'] ) : null,
			'images'   => YSImportImageJob::report( $id, max( 0, (int) ( $input['image_offset'] ?? 0 ) ), 50 ),
		];
		if ( isset( $job['note'] ) ) {
			$out['note'] = (string) $job['note'];
		}
		if ( YSImportJobs::TYPE_FILE === $job['type'] ) {
			$state           = YSImportJobs::part( $id, 's' );
			$state           = is_array( $state ) ? $state : [];
			$out['source']   = (string) ( $job['source'] ?? '' );
			$out['progress'] = [
				'total'     => (int) ( $job['total'] ?? 0 ),
				'processed' => (int) ( $state['cursor'] ?? 0 ),
				'rows_done' => ! empty( $state['rows_done'] ),
			] + (array) ( $state['counts'] ?? [] );
			$page            = self::results( $id, (int) ( $job['chunk'] ?? YSImportFileLoop::CHUNK ), (int) ( $state['cursor'] ?? 0 ), max( 0, (int) ( $input['cursor'] ?? 0 ) ), min( self::MAX_PAGE, max( 1, (int) ( $input['limit'] ?? 50 ) ) ), (string) ( $input['only'] ?? 'problems' ) );
			$out['rows']        = $page['rows'];
			$out['next_cursor'] = $page['next'];
		}
		if ( '' === (string) $job['finished'] && YSImportJobs::complete( $job ) ) {
			$out['next'] = '列與圖片都處理完了，背景程序收尾中（狀態稍後會變成 done）。';
			return $out;
		}
		$out['next'] = '' === (string) $job['finished']
			? self::pending( $job, (array) ( $out['progress'] ?? [] ), time() )
			: ( YSImportJobs::STATUS_CANCELLED === $job['status'] ? '工作已取消。' : '工作已結束。' );
		return $out;
	}

	/**
	 * 還沒結束的工作現在怎麼樣、大約還要多久（照開始寫到現在的速度估）。
	 *
	 * @param array<string, mixed> $job      工作紀錄（status、began）。
	 * @param array<string, mixed> $progress total、processed、rows_done；不是檔案匯入時是空的。
	 * @param int                  $now      現在。
	 */
	public static function pending( array $job, array $progress, int $now ): string {
		if ( ! empty( $progress['rows_done'] ) ) {
			return '每一列都處理完了，圖片還在背景下載，稍後再查。';
		}
		if ( YSImportJobs::STATUS_QUEUED === ( $job['status'] ?? '' ) ) {
			return '工作在排隊，背景排程輪到它就開始（通常一分鐘內），過一分鐘再查。';
		}
		$done  = (int) ( $progress['processed'] ?? 0 );
		$left  = (int) ( $progress['total'] ?? 0 ) - $done;
		$began = empty( $job['began'] ) ? false : strtotime( $job['began'] . ' UTC' );
		if ( $done < 1 || $left < 1 || false === $began ) {
			return '工作還在跑，稍後再查。';
		}
		$minutes = (int) ceil( max( 1, $now - $began ) / $done * $left / 60 );
		$long    = $minutes < 90 ? "{$minutes} 分鐘" : round( $minutes / 60, 1 ) . ' 小時';
		return "工作還在跑，照目前的速度大約還要 {$long}。不用一直查，到時候再查就好。";
	}

	/**
	 * 取消。
	 *
	 * @param mixed $input 輸入（job_id）。
	 * @return array<string, mixed>
	 */
	public static function cancel( $input ): array {
		$id   = is_array( $input ) ? (string) ( $input['job_id'] ?? '' ) : '';
		$done = YSImportJobs::cancel( $id );
		$job  = (array) YSImportJobs::get( $id );
		return [
			'job_id'    => $id,
			'cancelled' => $done,
			'status'    => (string) ( $job['status'] ?? '' ),
			'message'   => $done ? '已取消：還沒跑的列與還沒下載的圖片不再處理；已經寫好的商品留著。' : '這個工作已經結束（' . ( $job['status'] ?? '' ) . '），不用取消。',
		];
	}

	/**
	 * 每列結果分頁。
	 *
	 * @param string $id        工作 id。
	 * @param int    $chunk     每段幾列。
	 * @param int    $processed 已處理幾列。
	 * @param int    $cursor    從第幾列開始。
	 * @param int    $limit     最多幾列。
	 * @param string $only      problems、errors、all。
	 * @return array{rows: array<int, array<string, mixed>>, next: int|null}
	 */
	private static function results( string $id, int $chunk, int $processed, int $cursor, int $limit, string $only ): array {
		$chunk = max( 1, $chunk );
		$rows  = [];
		$i     = $cursor;
		$scan  = 0;
		while ( $i < $processed && count( $rows ) < $limit && $scan < self::MAX_SCAN_CHUNKS ) {
			$n    = intdiv( $i, $chunk );
			$part = YSImportJobs::part( $id, 'r' . $n );
			$part = is_array( $part ) ? $part : [];
			++$scan;
			for ( ; $i < min( $processed, ( $n + 1 ) * $chunk ) && count( $rows ) < $limit; $i++ ) {
				$r = $part[ $i - $n * $chunk ] ?? null;
				if ( ! is_array( $r ) ) {
					continue;
				}
				$failed  = in_array( $r['action'] ?? '', self::BAD, true );
				$problem = $failed || [] !== (array) ( $r['errors'] ?? [] ) || [] !== (array) ( $r['warnings'] ?? [] );
				if ( ( 'errors' === $only && ! $failed ) || ( 'problems' === $only && ! $problem ) ) {
					continue;
				}
				$rows[] = $r;
			}
		}
		return [
			'rows' => $rows,
			'next' => $i < $processed ? $i : null,
		];
	}

	/**
	 * GMT 時間轉網站時間。
	 *
	 * @param string $gmt Y-m-d H:i:s。
	 */
	private static function local_time( string $gmt ): string {
		return '' === $gmt ? '' : (string) get_date_from_gmt( $gmt, 'Y-m-d H:i:s' );
	}
}
