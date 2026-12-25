<?php
/**
 * 讀試算表：哪些格子不能照原樣給人看（純函式；一個字算不算密碼、個資的名稱由呼叫的人判斷）。
 *
 * 不只看當欄名的那一列：header_row 可能指錯，欄名那一列就會變成資料列、或被略過。所以最前面 50 列每一格的字都看：
 * - 某一格是密碼、金鑰、個資的名稱：那一欄從下一列起都遮。
 * - 某一格是密碼、金鑰的名稱：同一列右邊那一格也遮（「名稱｜值」的表）。當欄名的那一列也一樣：看不出右邊是欄名還是密碼。
 * 商品那一列的分類、品名、規格、品牌不當成名稱（YSSheetGoods），整欄不遮：「手機」「密碼」是分類與規格的內容。「密碼」右邊那一格
 * 看得出是貨號、價格或規格才照原樣給，不然還是遮：「後台密碼｜Passw0rd!｜0」這種列也有價格。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetMask {

	/** 看最前面幾列（有內容的）；當欄名的那一列另外算。 */
	public const LOOK_ROWS = 50;

	/** @var array<int, int> 欄 => 從這一列的下一列起要遮。 */
	private array $columns = [];

	/** @var array<int, array<int, true>> 列 => 欄 => 要遮的那一格。 */
	private array $cells = [];

	/**
	 * @param array<int, array<int, string>> $rows     列號 => 欄 => 內容（YSSheetTable::$top）。
	 * @param int                            $head     當欄名的是第幾列。
	 * @param callable                       $kind     function ( string $text, bool $is_header ): string：secret、pii、self（只遮這一格）或空字串。
	 * @param bool                           $show_pii 個資可以顯示：只遮密碼、金鑰。
	 */
	public function __construct( array $rows, int $head, callable $kind, bool $show_pii = false ) {
		// 指定的那一列，和照內容看最像欄名的那一列（header_row 指錯時是不同列），都當欄名看。
		$heads = [ $head, [] === $rows ? 0 : YSSheetHeader::guess( $rows ) ];
		foreach ( $heads as $at ) { // 商品表的欄名在 $at。
			$goods = new YSSheetGoods( $rows[ $at ] ?? [] );
			if ( $goods->found() ) {
				break;
			}
		}
		foreach ( $rows as $line => $cells ) {
			ksort( $cells );
			$columns = array_keys( $cells );
			$skips   = $line > $at ? $goods->skips( $cells, $kind ) : [];
			foreach ( $columns as $i => $col ) {
				$type  = $kind( $cells[ $col ], in_array( $line, $heads, true ) );
				$skip  = isset( $skips[ $col ] ) && 'self' !== $type;
				$right = $columns[ $i + 1 ] ?? null; // 右邊第一個有內容的格子。
				if ( 'secret' === $type && null !== $right && ! ( $skip && $goods->plain( $cells, $right ) ) ) {
					$this->cells[ $line ][ $right ] = true;
				}
				if ( $skip || ( $show_pii && 'secret' !== $type ) ) {
					continue;
				}
				if ( 'self' === $type ) {
					$this->cells[ $line ][ $col ] = true;
				}
				if ( '' === $type || 'self' === $type ) {
					continue;
				}
				$this->columns[ $col ] = min( $line, $this->columns[ $col ] ?? $line );
			}
		}
	}

	/**
	 * 這一格要不要遮。
	 *
	 * @param int $line 第幾列。
	 * @param int $col  第幾欄。
	 */
	public function hides( int $line, int $col ): bool {
		return $line > ( $this->columns[ $col ] ?? PHP_INT_MAX ) || isset( $this->cells[ $line ][ $col ] );
	}

	/**
	 * 這一欄整欄（或下面的部分）要遮。
	 *
	 * @param int $col 第幾欄。
	 */
	public function has( int $col ): bool {
		return isset( $this->columns[ $col ] );
	}
}
