<?php
/**
 * 檔案匯入的背景工作裡，「一列怎麼處理」的那一半（另一半是 YSImportFileLoop：鎖、游標、進度、時間預算、中斷接回、取消）。
 * 每種匯入（WooCommerce 商品、YS CART 商品）各寫一個子類別，再登記到 YSImportJobs::RUNNERS。
 *
 * 一列（$item）是建立工作時存的 { line, row, error, … }，其他鍵由各子類別自己決定。
 * 一列的結果是 { row, action, product_id, sku, name, errors, warnings, … }，查進度的工具照這個樣子回。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

abstract class YSImportFileRows {

	/** 工作 id。 */
	public string $job_id;

	/** @param string $job_id 工作 id。 */
	final public function __construct( string $job_id ) {
		$this->job_id = $job_id;
	}

	/**
	 * 這種工作執行時拿的鎖（YSImportLock 的名稱）。預設一個工作一把。
	 *
	 * @param string $job_id 工作 id。
	 */
	public static function lock_name( string $job_id ): string {
		return 'run_' . $job_id;
	}

	/** 鎖被別人拿著，這一段不做（預設不用做什麼：正在跑同一個工作的程序會接著排）。 */
	public function busy(): void {}

	/** 每一段開始前的準備（拿著鎖、已經換成建立工作的帳號）。 */
	public function prepare(): void {}

	/**
	 * 開始處理列之前：這個工作的選項等。
	 *
	 * @param array<string, mixed> $job 工作紀錄。
	 */
	abstract public function open( array $job ): void;

	/**
	 * 這一列大約是一般一列的幾倍時間（估時間用；規格、圖片多的列比較久）。
	 *
	 * @param mixed $item 一列。
	 */
	public function weight( $item ): int {
		unset( $item );
		return 1;
	}

	/**
	 * 處理一列。
	 *
	 * @param array<string, mixed> $item     一列。
	 * @param float                $deadline 這一段的截止時間（microtime）。
	 * @return array<string, mixed> result＝這一列的結果；deferred＝全部的列做完才能補的事（商品 id => 資料）。
	 *         還沒寫入、要留到下一段再做時只回 again＝換過內容的這一列。
	 */
	abstract public function row( array $item, float $deadline ): array;

	/**
	 * 上一段做到這一列時程序中斷：不重試，回這一列的結果。
	 *
	 * @param array<string, mixed> $item 一列。
	 * @return array<string, mixed>
	 */
	abstract public function interrupted( array $item ): array;

	/**
	 * 工作的鎖在處理這一列時被別的程序拿走，這一段停在這裡：留紀錄給下一段照實說（interrupted()）。
	 *
	 * @param mixed                $item   一列。
	 * @param array<string, mixed> $result 這一列當時的結果。
	 */
	public function lock_lost( $item, array $result ): void {
		unset( $item, $result );
	}

	/**
	 * 全部的列都做完了：補延後的事。
	 *
	 * @param array<int, mixed> $deferred 商品 id => 資料。
	 */
	public function finish( array $deferred ): void {
		unset( $deferred );
	}

	/** 進度寫不進資料庫、工作停止時的說明。 */
	abstract public function write_failed(): string;

	/**
	 * 一列失敗的結果。
	 *
	 * @param array<string, mixed> $item   一列。
	 * @param string[]             $errors 原因。
	 * @return array<string, mixed>
	 */
	public function failed( array $item, array $errors ): array {
		return [
			'row'        => (int) ( $item['line'] ?? 0 ),
			'action'     => 'failed',
			'product_id' => null,
			'sku'        => is_string( $item['row']['sku'] ?? null ) ? $item['row']['sku'] : '',
			'name'       => is_string( $item['row']['name'] ?? null ) ? mb_substr( $item['row']['name'], 0, 80 ) : '',
			'errors'     => $errors,
			'warnings'   => [],
		];
	}
}
