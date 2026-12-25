<?php
/**
 * 讀試算表的入口：.xlsx 與 CSV 都從這裡讀，錯誤一律是 WP_Error。
 *
 * - parse()：匯入用，全部的列，回 { header, records: [ { line, cells } ] }；CSV 的結果跟以前一樣。
 * - page()：看內容用，一段一段的列，另外有工作表清單、總列數。
 *
 * 看檔案內容決定怎麼讀，不看副檔名（副檔名常常寫錯）。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheet {

	/** 看內容時最多讀幾列、幾格；更長的只讀前面（讓一次查詢在幾秒內回來）。 */
	public const MAX_LOOK_ROWS = 10000;
	private const MAX_LOOK_CELLS = 300000;

	/**
	 * 匯入用：整張表。
	 *
	 * @param array{raw: string, ext: string} $source YSSheetSource::read() 的結果。
	 * @param array<string, mixed>            $want   sheet、header_row（.xlsx 沒給就自動找，CSV 是第 1 行）、encoding（CSV）。
	 * @param int                             $max    最多幾列資料。
	 * @return array<string, mixed>|\WP_Error header、records＋CSV：encoding、delimiter；.xlsx：sheet、header_row、notes、lost（欄 => 空白但本來不是空的位置）。
	 */
	public static function parse( array $source, array $want, int $max = YSSheetCsv::MAX_ROWS ) {
		$kind = self::kind( $source, $want );
		if ( is_wp_error( $kind ) ) {
			return $kind;
		}
		if ( 'csv' === $kind ) {
			$text = YSSheetCsv::to_utf8( $source['raw'], (string) ( $want['encoding'] ?? 'auto' ) );
			if ( is_wp_error( $text ) ) {
				return $text;
			}
			$got = YSSheetCsv::records( $text['text'], max( 1, (int) ( $want['header_row'] ?? 1 ) ), $max );
			return is_wp_error( $got ) ? $got : $got + [ 'encoding' => $text['encoding'] ];
		}
		return self::open(
			$source['raw'],
			static function ( YSSheetPackage $package ) use ( $want, $max ): array {
				$got   = YSSheetXlsx::read(
					$package,
					[
						'sheet'      => $want['sheet'] ?? '',
						'header_row' => $want['header_row'] ?? 0,
						'max'        => $max,
					]
				);
				$table = $got['table'];
				if ( [] === $table->records ) {
					throw new YSSheetException( 'ys_mcp_import_empty', "工作表「{$got['sheet']}」第 {$table->header_row} 列是表頭，下面沒有資料列。" . implode( '', $got['notes'] ) );
				}
				return [
					'header'     => $table->header,
					'records'    => $table->records,
					'sheet'      => $got['sheet'],
					'header_row' => $table->header_row,
					'notes'      => $got['notes'],
					'lost'       => $table->lost,
				];
			}
		);
	}

	/**
	 * 看內容用：一段。
	 *
	 * @param array{raw: string, ext: string} $source YSSheetSource::read() 的結果。
	 * @param array<string, mixed>            $want   sheet、header_row、from_row、limit（預設 50）、encoding（CSV）、count、private（同 YSSheetXlsx::read）。
	 * @return array<string, mixed>|\WP_Error type、header_row、header、records、width（到第幾欄）、total、next、mask（YSSheetMask；沒給 private＝null）、notes＋.xlsx：sheets、sheet；CSV：encoding、delimiter。
	 */
	public static function page( array $source, array $want ) {
		$kind = self::kind( $source, $want );
		if ( is_wp_error( $kind ) ) {
			return $kind;
		}
		$want['limit']     = max( 1, (int) ( $want['limit'] ?? 50 ) );
		$want['max']       = self::MAX_LOOK_ROWS;
		$want['max_cells'] = self::MAX_LOOK_CELLS;
		if ( 'csv' === $kind ) {
			$text = YSSheetCsv::to_utf8( $source['raw'], (string) ( $want['encoding'] ?? 'auto' ) );
			if ( is_wp_error( $text ) ) {
				return $text;
			}
			$head  = max( 1, (int) ( $want['header_row'] ?? 1 ) );
			$notes = new YSSheetNotes();
			$table = new YSSheetTable( [ 'header_row' => $head ] + $want, $notes );
			try {
				$delim = YSSheetCsv::each( $text['text'], static fn( int $line, array $cells ): bool => $table->row( $line, $cells ), $head );
				$table->finish();
			} catch ( YSSheetException $e ) {
				return $e->to_error();
			}
			if ( $table->cut ) {
				$notes->say( "這個檔案很長，只讀了前 {$table->total} 列資料，total_rows 是讀到的列數。" );
			}
			$mask = isset( $want['private'] ) ? new YSSheetMask( $table->top, $table->header_row, $want['private'], ! empty( $want['show_pii'] ) ) : null;
			YSSheetHeader::check( $table->header, array_keys( $table->used ), $table->header_row, $notes, $mask );
			return self::result( 'csv', $table, $mask, $notes->texts( $mask ) ) + [
				'encoding'  => $text['encoding'],
				'delimiter' => $delim,
			];
		}
		return self::open(
			$source['raw'],
			static function ( YSSheetPackage $package ) use ( $want ): array {
				$got = YSSheetXlsx::read( $package, $want );
				return self::result( 'xlsx', $got['table'], $got['mask'], $got['notes'] ) + [
					'sheets' => $got['sheets'],
					'sheet'  => $got['sheet'],
				];
			}
		);
	}

	/**
	 * page() 的結果。
	 *
	 * @param string           $type  xlsx 或 csv。
	 * @param YSSheetTable     $table 讀到的列。
	 * @param YSSheetMask|null $mask  要遮的格子。
	 * @param string[]         $notes 注意事項。
	 * @return array<string, mixed>
	 */
	private static function result( string $type, YSSheetTable $table, ?YSSheetMask $mask, array $notes ): array {
		return [
			'type'       => $type,
			'header_row' => $table->header_row,
			'header'     => $table->header,
			'records'    => $table->records,
			'width'      => max( [ count( $table->header ), ...array_map( static fn( int $c ): int => $c + 1, array_keys( $table->used ) ) ] ),
			'total'      => $table->total,
			'next'       => $table->next,
			'mask'       => $mask,
			'notes'      => $notes,
		];
	}

	/**
	 * 是哪一種檔案。
	 *
	 * @param array{raw: string, ext: string} $source 來源。
	 * @param array<string, mixed>            $want   參數。
	 * @return string|\WP_Error xlsx 或 csv。
	 */
	private static function kind( array $source, array $want ) {
		$raw = $source['raw'];
		if ( "PK\x03\x04" === substr( $raw, 0, 4 ) ) {
			return 'xlsx';
		}
		if ( "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" === substr( $raw, 0, 8 ) ) {
			// 舊版 Office 的容器：加了密碼的 .xlsx 也包在這裡面。
			return false !== strpos( $raw, "E\0n\0c\0r\0y\0p\0t\0e\0d\0P\0a\0c\0k\0a\0g\0e\0" )
				? new \WP_Error( 'ys_mcp_sheet_password', '這個 Excel 檔有設密碼，讀不到內容。請用 Excel 打開，從「檔案 → 資訊 → 保護活頁簿」把密碼拿掉再存一次。' )
				: new \WP_Error( 'ys_mcp_sheet_old_format', '這是舊版 Excel（.xls）的格式，不能直接讀。請用 Excel 或 Google 試算表打開，另存成 .xlsx 或 CSV（UTF-8）。' );
		}
		if ( 'xlsx' === $source['ext'] ) {
			return new \WP_Error( 'ys_mcp_sheet_not_excel', '檔名是 .xlsx，但內容不是 Excel 檔（可能下載到登入頁，或檔案沒有下載完整）。請確認檔案能用 Excel 打開再試。' );
		}
		if ( '' !== trim( (string) ( $want['sheet'] ?? '' ) ) ) {
			return new \WP_Error( 'ys_mcp_sheet_name', '這是 CSV，沒有工作表，請拿掉 sheet。' );
		}
		return 'csv';
	}

	/**
	 * 打開 .xlsx 交給 $fn，做完把暫存檔刪掉。
	 *
	 * @param string   $raw 檔案內容。
	 * @param callable $fn  function ( YSSheetPackage $package ): array。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function open( string $raw, callable $fn ) {
		$file    = '';
		$archive = null;
		try {
			$file    = YSSheetTemp::make( $raw );
			$archive = new YSSheetZipArchive( $file );
			return $fn( new YSSheetPackage( $archive ) );
		} catch ( YSSheetException $e ) {
			return $e->to_error();
		} finally {
			if ( null !== $archive ) {
				$archive->close();
			}
			YSSheetTemp::drop( $file );
		}
	}
}
