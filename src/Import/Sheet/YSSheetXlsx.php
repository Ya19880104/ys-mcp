<?php
/**
 * 讀試算表：.xlsx——選工作表、讀表頭與資料、整理注意事項。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetXlsx {

	/** 數其他工作表的列數最多花幾秒：工作表很多時，每一張都要解開來看。 */
	private const COUNT_SECONDS = 5.0;

	/** 數其他工作表的列數時，合計最多看多大（解開後）；超過的不數。 */
	private const COUNT_BYTES = 31457280;

	/**
	 * 讀一張工作表。
	 *
	 * @param YSSheetPackage       $package 檔案。
	 * @param array<string, mixed> $want    sheet、count（列出每張工作表有幾列）、count_seconds（數別張最多幾秒；測試會調小）、private（YSSheetMask 的 $kind：哪些字是密碼、個資的名稱；沒給＝不遮）＋YSSheetTable 的參數。
	 * @return array{sheets: array<int, array{name: string, rows: int|null, hidden: bool}>, sheet: string, table: YSSheetTable, mask: YSSheetMask|null, notes: string[]}
	 * @throws YSSheetException 讀不下去。
	 */
	public static function read( YSSheetPackage $package, array $want ): array {
		$notes = new YSSheetNotes();
		$book  = YSSheetWorkbook::open( $package );
		$sheet = $book->pick( (string) ( $want['sheet'] ?? '' ), $notes );
		$table = new YSSheetTable( $want, $notes );
		$grid  = new YSSheetGrid( $package, $book );
		$package->xml(
			$sheet['path'],
			static function ( YSSheetReader $reader ) use ( $grid, $table ): void {
				$grid->scan( $reader, $table );
			}
		);
		if ( 0 === $table->rows ) {
			$others = array_diff( array_column( $book->sheets, 'name' ), [ $sheet['name'] ] );
			throw new YSSheetException( 'ys_mcp_import_empty', "工作表「{$sheet['name']}」是空的" . ( [] === $others ? '。' : '，其他工作表：「' . implode( '」、「', array_slice( $others, 0, 30 ) ) . '」（用 sheet 指定）。' ) );
		}
		$table->finish();
		if ( empty( $want['header_row'] ) && $table->header_row > 1 ) {
			$notes->say( sprintf( /* translators: %s: 列號 */ __( '表頭用第 %s 列；不對的話用 header_row 指定。', 'ys-mcp' ), $table->header_row ) );
		}
		if ( $table->cut ) {
			$notes->say( sprintf( /* translators: %s: 列數 */ __( '這張工作表很長，只讀了前 %s 列資料，total_rows 是讀到的列數。', 'ys-mcp' ), $table->total ) );
		}
		$mask = isset( $want['private'] ) ? new YSSheetMask( $table->top, $table->header_row, $want['private'], ! empty( $want['show_pii'] ) ) : null;
		YSSheetHeader::check( $table->header, array_keys( $table->used ), $table->header_row, $notes, $mask );
		self::layout( $grid, $table, $notes );
		$notes->count( 'image', self::pictures( $package, $sheet['path'], $grid->drawing ) );
		return [
			'sheets' => empty( $want['count'] ) ? [] : self::counts( $package, $book, $sheet['path'], $table->rows, (float) ( $want['count_seconds'] ?? self::COUNT_SECONDS ) ),
			'sheet'  => $sheet['name'],
			'table'  => $table,
			'mask'   => $mask,
			'notes'  => $notes->texts( $mask ),
		];
	}

	/**
	 * 隱藏的欄、合併的儲存格（只說跟表頭以下有關的）。
	 *
	 * @param YSSheetGrid  $grid  工作表。
	 * @param YSSheetTable $table 讀到的列。
	 * @param YSSheetNotes $notes 注意事項。
	 */
	private static function layout( YSSheetGrid $grid, YSSheetTable $table, YSSheetNotes $notes ): void {
		$last = max( [ count( $table->header ) - 1, ...array_keys( $table->used ) ] );
		foreach ( $grid->hidden as [ $from, $to ] ) {
			for ( $col = $from; $col <= min( $to, $last ); $col++ ) {
				$notes->add( 'column', YSSheetRef::letters( $col ), $col );
			}
		}
		foreach ( $grid->merges as [ $left, $top, $right, $bottom ] ) {
			if ( $bottom < $table->header_row ) {
				continue;
			}
			$where = YSSheetRef::letters( $left ) . $top . ':' . YSSheetRef::letters( $right ) . $bottom;
			$notes->add( 'merge', $where );
			for ( $col = $bottom > $top ? $left : $left + 1; $bottom > $table->header_row && $col <= min( $right, $last ); $col++ ) {
				$table->lose( $col, $where );
			}
		}
	}

	/**
	 * 貼在這張工作表上的圖片有幾張。
	 *
	 * @param YSSheetPackage $package 檔案。
	 * @param string         $sheet   工作表檔。
	 * @param string         $id      圖片清單的關聯編號（空字串＝沒有）。
	 */
	private static function pictures( YSSheetPackage $package, string $sheet, string $id ): int {
		$part = '' === $id ? '' : ( YSSheetRels::read( $package, $sheet )[ $id ]['target'] ?? '' );
		if ( '' === $part || ! $package->has( $part ) ) {
			return 0;
		}
		return (int) $package->xml(
			$part,
			static function ( YSSheetReader $reader ): int {
				$n = 0;
				while ( $reader->read() ) {
					$n += \XMLReader::ELEMENT === $reader->nodeType && 'pic' === $reader->localName ? 1 : 0;
				}
				return $n;
			}
		);
	}

	/**
	 * 每張工作表有幾列（有內容的；太大、太複雜、時間到了還沒數的寫 null）。
	 *
	 * @param YSSheetPackage  $package 檔案。
	 * @param YSSheetWorkbook $book    活頁簿。
	 * @param string          $known   已經讀過的工作表檔。
	 * @param int             $rows    那一張的列數。
	 * @param float           $seconds 最多數幾秒（從現在算起）。
	 * @return array<int, array{name: string, rows: int|null, hidden: bool}>
	 */
	private static function counts( YSSheetPackage $package, YSSheetWorkbook $book, string $known, int $rows, float $seconds ): array {
		$out   = [];
		$left  = self::COUNT_BYTES;
		$until = microtime( true ) + $seconds;
		foreach ( $book->sheets as $sheet ) {
			$n = $rows;
			if ( $sheet['path'] !== $known ) {
				$left -= $package->size( $sheet['path'] );
				try {
					$n = $left < 0 || microtime( true ) >= $until ? null : (int) $package->xml( $sheet['path'], [ self::class, 'count_rows' ] );
				} catch ( YSSheetException $e ) {
					if ( YSSheetException::TOO_BIG !== $e->error_code ) {
						throw $e;
					}
					$n = null; // 要看的那一張已經讀好了，別張數不完不算錯。
				}
			}
			$out[] = [
				'name'   => $sheet['name'],
				'rows'   => $n,
				'hidden' => $sheet['hidden'],
			];
		}
		return $out;
	}

	/**
	 * 有內容的列有幾列（一列看到第一個有內容的格子就算）。
	 *
	 * @param YSSheetReader $reader 停在最外層的元素。
	 */
	public static function count_rows( YSSheetReader $reader ): int {
		$n    = 0;
		$seen = false;
		while ( $reader->read() ) {
			if ( \XMLReader::ELEMENT !== $reader->nodeType ) {
				continue;
			}
			$name = $reader->localName;
			if ( 'row' === $name ) {
				$seen = false;
			} elseif ( ! $seen && ( 'v' === $name || 't' === $name ) ) {
				$text = YSSheetStrings::join( '', $reader );
				$seen = null === $text || ! YSSheetStrings::blank( $text );
				$n   += (int) $seen;
			}
		}
		return $n;
	}
}
