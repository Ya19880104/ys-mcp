<?php
/**
 * 讀試算表：要告訴使用者的事。同一種只說一句（幾格、舉例），不逐格列。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetNotes {

	/** 種類 => 舉幾個例；照這個順序說（句子見 text()）。 */
	private const KEEP = [
		'error'   => 10,
		'formula' => 10,
		'longer'  => 1,
		'digits'  => 1,
		'mask'    => 1,
		'date'    => 1,
		'image'   => 0,
		'row'     => 3,
		'column'  => 10,
		'merge'   => 3,
	];

	/** @var string[] 直接說的句子。 */
	private array $said = [];

	/** @var array<string, int> 種類 => 幾個。 */
	private array $count = [];

	/** @var array<string, array<int, array{0: string, 1: int, 2: string, 3: int}>> 種類 => 例子 [ 位置, 欄, 內容, 列 ]。 */
	private array $seen = [];

	/**
	 * 每一種的句子（%1$s 幾個、%2$s 例子）。
	 *
	 * @param string $type 種類（KEEP 的鍵）。
	 */
	private static function text( string $type ): string {
		return match ( $type ) {
			/* translators: 1: 數量 2: 例子 */
			'error'   => __( '%1$s 格是錯誤值（%2$s），當空白處理；請在 Excel 修好公式，或改成直接填值。', 'ys-mcp' ),
			/* translators: 1: 數量 2: 例子 */
			'formula' => __( '%1$s 格公式沒有存計算結果（%2$s），當空白處理；用 Excel 打開檔案再存一次，結果就會存進去。', 'ys-mcp' ),
			/* translators: 1: 數量 2: 例子 */
			'longer'  => __( '%1$s 格存的內容比畫面上顯示的長，用的是存的內容（例如 %2$s）。', 'ys-mcp' ),
			/* translators: 1: 數量 2: 例子 */
			'digits'  => __( '%1$s 格數字超過 15 位（例如 %2$s）。Excel 只記得前 15 位，後面會變成 0；條碼、編號要先把欄位格式改成「文字」再重新輸入。', 'ys-mcp' ),
			/* translators: 1: 數量 2: 例子 */
			'mask'    => __( '%1$s 格的格式會在畫面上加字或補 0（例如 %2$s），用的是裡面的數字，不含加上去的字。', 'ys-mcp' ),
			/* translators: 1: 數量 2: 例子 */
			'date'    => __( '%1$s 格是日期格式，但裡面的數字不是有效的日期（例如 %2$s），照數字給。', 'ys-mcp' ),
			/* translators: 1: 數量 2: 例子 */
			'image'   => __( '有 %1$s 張圖片放在檔案裡，讀不到。商品圖片請先放進媒體庫，在圖片欄填網址或媒體 ID。', 'ys-mcp' ),
			/* translators: 1: 數量 2: 例子 */
			'row'     => __( '%1$s 列是隱藏的（%2$s），照樣讀進來了；不要的話用 Excel 刪掉那些列。', 'ys-mcp' ),
			/* translators: 1: 數量 2: 例子 */
			'column'  => __( '隱藏的欄也讀進來了：%2$s。', 'ys-mcp' ),
			/* translators: 1: 數量 2: 例子 */
			'merge'   => __( '有 %1$s 個合併儲存格（%2$s），只有左上角那一格有內容，其他格是空白。', 'ys-mcp' ),
		};
	}

	/**
	 * 直接說一句。
	 *
	 * @param string $text 句子。
	 */
	public function say( string $text ): void {
		$this->said[] = $text;
	}

	/**
	 * 記一格（或一列、一欄、一個範圍）。
	 *
	 * @param string $type  種類（KEEP 的鍵）。
	 * @param string $where 位置。
	 * @param int    $col   欄（沒有＝-1）。
	 * @param string $what  內容（要遮的格子不會寫出來）。
	 * @param int    $line  列（沒有＝0）。
	 */
	public function add( string $type, string $where, int $col = -1, string $what = '', int $line = 0 ): void {
		$this->count( $type, 1 );
		if ( count( $this->seen[ $type ] ?? [] ) < self::KEEP[ $type ] ) {
			$this->seen[ $type ][] = [ $where, $col, $what, $line ];
		}
	}

	/**
	 * 只加數量。
	 *
	 * @param string $type 種類。
	 * @param int    $n    幾個。
	 */
	public function count( string $type, int $n ): void {
		$this->count[ $type ] = ( $this->count[ $type ] ?? 0 ) + $n;
	}

	/**
	 * 全部的句子。
	 *
	 * @param YSSheetMask|null $mask 要遮的格子：內容不寫出來。
	 * @return string[]
	 */
	public function texts( ?YSSheetMask $mask = null ): array {
		$out = $this->said;
		foreach ( self::KEEP as $type => $keep ) {
			$n = $this->count[ $type ] ?? 0;
			if ( $n < 1 ) {
				continue;
			}
			$list = [];
			foreach ( $this->seen[ $type ] ?? [] as [ $where, $col, $what, $line ] ) {
				$list[] = $where . ( '' === $what || ( null !== $mask && $mask->hides( $line, $col ) ) ? '' : ' ' . $what );
			}
			$out[] = sprintf( self::text( $type ), number_format( $n ), implode( __( '、', 'ys-mcp' ), $list ) . ( $keep > 1 && $n > count( $list ) ? '…' : '' ) );
		}
		return $out;
	}
}
