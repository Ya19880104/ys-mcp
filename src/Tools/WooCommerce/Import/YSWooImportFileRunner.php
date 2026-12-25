<?php
/**
 * WooCommerce 檔案匯入的背景執行：處理一列（YSImportJobs::RUNNERS 的 woocommerce-products）。
 * 鎖、游標、進度、時間預算、中斷接回、取消在 YSImportFileLoop。
 *
 * 每一段開始前清掉中斷留下的半成品、重讀分類索引；每一列「規劃 → 比對核准時的指紋 → 寫入」（YSWooImportPlanner、YSWooImportWriter；
 * 權限、HTML 檢查、核准規則跟 products-import 一樣）。工作紀錄的 `k` 是整個檔案的 SKU（延後關聯用），建立工作時存一次，這裡只讀。
 * 中斷的那一列標失敗：新建到一半的商品由半成品標記清掉；更新到一半的商品請人確認。
 * 全部跑完：補延後的關聯商品（指到檔案裡後面才建的 SKU）。圖片另外在背景下載。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Import\YSImportFileLoop;
use YangSheep\MCP\Import\YSImportFileRows;
use YangSheep\MCP\Import\YSImportImageJob;
use YangSheep\MCP\Import\YSImportJobs;

defined( 'ABSPATH' ) || exit;

final class YSWooImportFileRunner extends YSImportFileRows {

	/** 程序中斷後不重試的那一列的訊息。 */
	public const INTERRUPTED = '上次處理這一列時程序中斷（可能逾時或記憶體不足），為了不重複寫入沒有重試。';

	/** 上一段處理這一列時工作的鎖被拿走而停下（不是中斷）的訊息開頭。 */
	public const LOCK_LOST = '上次處理這一列時，資料庫放掉了匯入工作的鎖、又被別的程序拿走（拿不回來），那一段停在這一列，為了不重複寫入沒有重試。';

	/** @var array<string, mixed> YSWooImportPlanner::options()。 */
	private array $opts = [];

	/** @var array<string, bool> 整個檔案的 SKU。 */
	private array $skus = [];

	/**
	 * 跑一段。
	 *
	 * @param string $job_id 工作 id。
	 * @return bool 還沒做完（要再排一次）。
	 */
	public static function run( string $job_id ): bool {
		return YSImportFileLoop::run( new self( $job_id ) );
	}

	/** 別的程序可能改過分類；上次中斷可能留下半成品。 */
	public function prepare(): void {
		YSWooImportTerms::forget();
		YSWooImportPartial::clean();
	}

	/**
	 * 這個工作的選項與整個檔案的 SKU。
	 *
	 * @param array<string, mixed> $job 工作紀錄。
	 */
	public function open( array $job ): void {
		$skus       = YSImportJobs::part( $this->job_id, 'k' );
		$this->opts = YSWooImportPlanner::options( (array) ( $job['options'] ?? [] ) );
		$this->skus = is_array( $skus ) ? $skus : [];
	}

	/**
	 * 商品＋變體有幾個。
	 *
	 * @param mixed $item 一列。
	 */
	public function weight( $item ): int {
		return 1 + ( is_array( $item ) && is_array( $item['row']['variations'] ?? null ) ? count( $item['row']['variations'] ) : 0 );
	}

	/**
	 * 一列：規劃、比對核准時的指紋、寫入、記圖片。
	 *
	 * @param array<string, mixed> $item     { line, vlines, row, error, expect? }。
	 * @param float                $deadline 不用（圖片在背景下載，一列一定做完）。
	 * @return array<string, mixed>
	 */
	public function row( array $item, float $deadline ): array {
		unset( $deadline );
		$line = (int) ( $item['line'] ?? 0 );
		if ( '' !== (string) ( $item['error'] ?? '' ) ) {
			return [ 'result' => $this->failed( $item, [ (string) $item['error'] ] ) ];
		}
		try {
			$plan = YSWooImportPlanner::plan(
				[ (array) ( $item['row'] ?? [] ) ],
				$this->opts,
				[
					'lines'          => [ $line ],
					'file_skus'      => $this->skus,
					'no_total_limit' => true,
				]
			);
			$p = $plan['rows'][0];
			// 核准時的比對指紋（審查 3）：對不上就不寫。
			if ( isset( $item['expect'] ) && 'error' !== $p['action'] ) {
				$now = YSWooImportPlanner::fingerprint( $p, false );
				if ( $now !== (string) $item['expect'] ) {
					return [ 'result' => $this->failed( $item, [ YSWooImportApproval::mismatch( (string) $item['expect'], $now ) ] ) ];
				}
			}
			$res = YSWooImportWriter::write( $p, fn(): string => $this->job_id, YSWooImportPartial::job_tag( $this->job_id, $line ) );
		} catch ( \Throwable $e ) {
			return [ 'result' => $this->failed( $item, [ '處理這一列時出錯（' . YSWooImportWriter::message( $e ) . '）。' ] ) ];
		}
		if ( [] !== $res['image_objects'] ) {
			YSImportImageJob::start( $this->job_id, $res['image_objects'] );
		}
		$pid    = (int) $res['product_id'];
		$vlines = array_map( 'intval', (array) ( $item['vlines'] ?? [] ) );
		$fix    = static function ( string $msg ) use ( $vlines ): string {
			return (string) preg_replace_callback(
				'/variations\[(\d+)\]/',
				static fn( array $m ): string => isset( $vlines[ (int) $m[1] ] ) ? $m[0] . '（第 ' . $vlines[ (int) $m[1] ] . ' 行）' : $m[0],
				$msg
			);
		};
		return [
			'result'   => [
				'row'        => $line,
				'action'     => (string) $res['action'],
				'product_id' => $pid > 0 ? $pid : null,
				'sku'        => (string) $res['sku'],
				'name'       => (string) $res['name'],
				'errors'     => array_values( array_map( $fix, array_slice( (array) $res['errors'], 0, 20 ) ) ),
				'warnings'   => array_values( array_map( $fix, array_slice( (array) $res['warnings'], 0, 20 ) ) ),
			] + ( [] !== $res['notes'] ? [ 'notes' => array_values( array_map( $fix, array_slice( $res['notes'], 0, 20 ) ) ) ] : [] ),
			'deferred' => [] !== $res['deferred'] && $pid > 0 ? [ $pid => $res['deferred'] ] : [],
		];
	}

	/**
	 * 中斷的那一列（W4）：照 clean() 記在工作紀錄的結果說清了哪些；沒有紀錄就不說清了什麼
	 *（中斷可能在這一列開始寫之前，也可能寫了一部分）。
	 *
	 * @param array<string, mixed> $item 一列。
	 * @return array<string, mixed>
	 */
	public function interrupted( array $item ): array {
		$x       = YSImportJobs::part( $this->job_id, YSWooImportPartial::outcome_part( (int) ( $item['line'] ?? 0 ) ) );
		$trashed = is_array( $x ) ? array_map( 'intval', (array) ( $x['trashed'] ?? [] ) ) : [];
		$kept    = is_array( $x ) ? array_map( 'intval', (array) ( $x['kept'] ?? [] ) ) : [];
		$lock    = is_array( $x ) ? array_values( array_filter( array_map( 'strval', (array) ( $x['lock'] ?? [] ) ), 'strlen' ) ) : [];
		$gone    = [] !== $trashed ? '這一列新建到一半的商品或變體已移到垃圾桶：#' . implode( '、#', $trashed ) . '。' : '';
		if ( [] !== $lock ) {
			// 上一段不是中斷，是工作的鎖被拿走而停下（lock_lost()）：照當時這一列的結果說。
			return $this->failed( $item, [ self::LOCK_LOST . '當時這一列的結果：' . implode( ' ', $lock ) . $gone . '請到後台確認後，再把這一列單獨匯入。' ] );
		}
		$msg = self::INTERRUPTED . $gone;
		if ( [] !== $kept ) {
			$msg .= '#' . implode( '、#', $kept ) . ' 帶著這一列的半成品標記，但核對沒過（中斷之後被改過或紀錄不完整），留著沒動。';
		}
		if ( [] === $trashed && [] === $kept ) {
			$msg .= '沒有留下寫到哪一步的紀錄：可能還沒開始寫，也可能寫了一部分。';
		}
		return $this->failed( $item, [ $msg . '如果這一列是更新既有商品，可能沒改或只改了一部分；請到後台確認後，再把這一列單獨匯入。' ] );
	}

	/**
	 * 工作的鎖被拿走、這一段停在這一列：把這一列當時的結果記在工作紀錄（x<行號> 的 lock），下一段照實說（interrupted()）。
	 * 只寫這一列自己的附屬資料，不碰進度（s、w）：接手的程序會自己寫。
	 *
	 * @param mixed                $item   一列。
	 * @param array<string, mixed> $result 這一列的結果。
	 */
	public function lock_lost( $item, array $result ): void {
		$line = is_array( $item ) ? (int) ( $item['line'] ?? 0 ) : 0;
		$part = YSWooImportPartial::outcome_part( $line );
		$x    = YSImportJobs::part( $this->job_id, $part );
		$x    = is_array( $x ) ? $x : [];
		$errs = array_values( array_filter( array_map( 'strval', (array) ( $result['errors'] ?? [] ) ), 'strlen' ) );
		$x['lock'] = [] !== $errs ? $errs : [ YSWooImportWriter::LOCK_LOST ];
		YSImportJobs::set_part( $this->job_id, $part, $x );
		YSImportImageJob::log( "匯入工作 {$this->job_id}：第 {$line} 行拿鎖時，資料庫放掉了工作的鎖、又被別的程序拿走，這一段停在這一列。" );
	}

	/**
	 * 延後的關聯商品：整個檔案寫完再補。
	 *
	 * @param array<int, mixed> $deferred 商品 id => 關聯。
	 */
	public function finish( array $deferred ): void {
		foreach ( $deferred as $pid => $links ) {
			$missing = YSWooImportLinks::apply_deferred( (int) $pid, (array) $links );
			if ( [] !== $missing ) {
				YSImportJobs::update( $this->job_id, [ 'note' => '有關聯商品找不到（那幾列沒有寫成功）：' . implode( '、', array_slice( $missing, 0, 20 ) ) ] );
			}
		}
	}

	/** 進度寫不進資料庫的說明。 */
	public function write_failed(): string {
		return '進度寫不進資料庫（資料表 ' . YSImportJobs::table() . '），工作停止；已經寫好的商品留著，請看 WooCommerce → 狀態 → 記錄（來源 ys-mcp-import）。';
	}
}
