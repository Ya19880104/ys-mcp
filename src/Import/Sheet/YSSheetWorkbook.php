<?php
/**
 * 讀試算表：活頁簿——有哪些工作表、日期從 1900 還是 1904 起算、公式結果是不是真的算過。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetWorkbook {

	/** 最多幾張工作表。 */
	private const MAX_SHEETS = 1000;

	/** @var array<int, array{name: string, path: string, hidden: bool}> 工作表（照檔案的順序；圖表頁不算）。 */
	public array $sheets = [];

	/** @var bool 日期從 1904 年起算（舊的 Mac 版 Excel）。 */
	public bool $y1904 = false;

	/** @var bool 檔案要求開檔時全部重算：程式產生、沒有算過的檔會這樣寫，公式的結果先填 0。 */
	public bool $uncalculated = false;

	/** @var string 共用字串檔（沒有＝空字串）。 */
	public string $strings = '';

	/** @var string 樣式檔（沒有＝空字串）。 */
	public string $styles = '';

	/**
	 * 讀活頁簿。
	 *
	 * @param YSSheetPackage $package 檔案。
	 * @throws YSSheetException 不是 Excel 活頁簿、沒有工作表。
	 */
	public static function open( YSSheetPackage $package ): self {
		$part = 'xl/workbook.xml';
		foreach ( YSSheetRels::read( $package, '' ) as $rel ) {
			if ( 'officeDocument' === $rel['type'] ) {
				$part = $rel['target'];
			}
		}
		if ( ! $package->has( $part ) || '.xml' !== strtolower( substr( $part, -4 ) ) ) {
			throw new YSSheetException( 'ys_mcp_sheet_not_excel', '這個檔案不是 .xlsx 的內容（可能是 Numbers、OpenDocument、.xlsb 或其他壓縮檔改了副檔名）。請用 Excel 或 Google 試算表另存成 .xlsx 或 CSV（UTF-8）。' );
		}
		$book = new self();
		$list = [];
		$package->xml(
			$part,
			static function ( \XMLReader $reader ) use ( $book, &$list ): void {
				while ( $reader->read() ) {
					if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
						continue;
					}
					if ( 'workbookPr' === $reader->localName ) {
						$book->y1904 = self::on( $reader->getAttribute( 'date1904' ) );
					} elseif ( 'calcPr' === $reader->localName ) {
						$book->uncalculated = self::on( $reader->getAttribute( 'fullCalcOnLoad' ) );
					} elseif ( 'sheet' === $reader->localName ) {
						$list[] = [ mb_substr( (string) $reader->getAttribute( 'name' ), 0, 100 ), self::rel_id( $reader ), in_array( $reader->getAttribute( 'state' ), [ 'hidden', 'veryHidden' ], true ) ];
						if ( count( $list ) > self::MAX_SHEETS ) {
							throw YSSheetException::too_big( '超過 ' . self::MAX_SHEETS . ' 張工作表' );
						}
					}
				}
			}
		);
		$rels = YSSheetRels::read( $package, $part );
		foreach ( $rels as $rel ) {
			if ( 'sharedStrings' === $rel['type'] ) {
				$book->strings = $rel['target'];
			} elseif ( 'styles' === $rel['type'] ) {
				$book->styles = $rel['target'];
			}
		}
		foreach ( $list as [ $name, $id, $hidden ] ) {
			if ( 'worksheet' === ( $rels[ $id ]['type'] ?? '' ) ) {
				$book->sheets[] = [
					'name'   => $name,
					'path'   => $rels[ $id ]['target'],
					'hidden' => $hidden,
				];
			}
		}
		if ( [] === $book->sheets ) {
			throw new YSSheetException( 'ys_mcp_sheet_not_excel', '這個 Excel 檔沒有工作表（只有圖表頁也算沒有）。' );
		}
		return $book;
	}

	/**
	 * 選工作表：有指定的照名稱找；沒指定用第一張看得到的，有好幾張時說用了哪一張。
	 *
	 * @param string       $name  名稱（空字串＝沒指定）。
	 * @param YSSheetNotes $notes 注意事項。
	 * @return array{name: string, path: string, hidden: bool}
	 * @throws YSSheetException 沒有這張工作表。
	 */
	public function pick( string $name, YSSheetNotes $notes ): array {
		$names = implode( __( '、', 'ys-mcp' ), array_map( static fn( array $s ): string => sprintf( __( '「%s」', 'ys-mcp' ), $s['name'] ), array_slice( $this->sheets, 0, 30 ) ) );
		if ( '' === trim( $name ) ) {
			$shown = array_values( array_filter( $this->sheets, static fn( array $s ): bool => ! $s['hidden'] ) );
			$sheet = $shown[0] ?? $this->sheets[0];
			if ( count( $this->sheets ) > 1 ) {
				$notes->say( sprintf( /* translators: 1: 數量 2: 工作表清單 3: 工作表名稱 */ __( '這個檔案有 %1$s 張工作表（%2$s），沒有指定 sheet，用的是「%3$s」。', 'ys-mcp' ), count( $this->sheets ), $names, $sheet['name'] ) );
			}
			return $sheet;
		}
		foreach ( $this->sheets as $sheet ) {
			if ( mb_strtolower( trim( $sheet['name'] ) ) === mb_strtolower( trim( $name ) ) ) {
				if ( $sheet['hidden'] ) {
					$notes->say( sprintf( /* translators: %s: 工作表名稱 */ __( '「%s」是隱藏的工作表。', 'ys-mcp' ), $sheet['name'] ) );
				}
				return $sheet;
			}
		}
		throw new YSSheetException( 'ys_mcp_sheet_name', '檔案裡沒有「' . mb_substr( $name, 0, 60 ) . "」這張工作表，有的是：{$names}。" );
	}

	/**
	 * 元素上「指到哪個檔案」的編號（r:id）。
	 *
	 * @param \XMLReader $reader 停在那個元素。
	 */
	public static function rel_id( \XMLReader $reader ): string {
		$id = '';
		while ( $reader->moveToNextAttribute() ) {
			if ( 'id' === $reader->localName && '' !== $reader->prefix ) {
				$id = $reader->value;
			}
		}
		$reader->moveToElement();
		return $id;
	}

	/**
	 * XML 的是非值。
	 *
	 * @param string|null $value 值。
	 */
	public static function on( ?string $value ): bool {
		return '1' === $value || 'true' === $value;
	}
}
