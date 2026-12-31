<?php
/**
 * 檔案匯入：把使用者給的檔案（媒體庫附件或網址）讀成表頭與資料列；.xlsx 與 CSV 回一樣的樣子。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

use YangSheep\MCP\Import\Sheet\YSSheet;
use YangSheep\MCP\Import\Sheet\YSSheetSource;

defined( 'ABSPATH' ) || exit;

final class YSImportFileSource {

	/**
	 * 讀檔。
	 *
	 * @param array<string, mixed> $input 工具輸入（attachment_id 或 url、sheet、header_row、encoding）。
	 * @param int                  $max   最多幾列資料。
	 * @return array<string, mixed>|\WP_Error header、records（{ line 行號, cells } 的清單；空白的格子可能不在裡面）、
	 *         hash（檔案內容的 sha256）、notes（要讓使用者知道的事）、lost（第幾欄 => 看起來空白但本來不是空的格子）、
	 *         about（dry_run 照原樣回的：.xlsx 是 sheet、header_row；CSV 是 encoding、delimiter）。
	 */
	public static function read( array $input, int $max ) {
		$source = YSSheetSource::read( $input );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$hash = hash( 'sha256', $source['raw'] );
		$got  = YSSheet::parse( $source, $input, $max );
		if ( is_wp_error( $got ) ) {
			return $got;
		}
		return [
			'header'  => $got['header'],
			'records' => $got['records'],
			'hash'    => $hash,
			'notes'   => $got['notes'] ?? [],
			'lost'    => $got['lost'] ?? [],
			'about'   => array_intersect_key( $got, array_flip( [ 'sheet', 'header_row', 'encoding', 'delimiter' ] ) ),
		];
	}

	/**
	 * 檔案有幾列、用哪張表、哪一列是欄名（核准單用）。
	 *
	 * @param array<string, mixed> $about read() 的 about。
	 * @param int                  $rows  幾列。
	 */
	public static function rows_label( array $about, int $rows ): string {
		return isset( $about['sheet'] ) ? sprintf( /* translators: 1: 列數 2: 工作表名稱 3: 列號 */ __( 'Excel %1$s 列，工作表「%2$s」、第 %3$s 列是欄名', 'ys-mcp' ), $rows, $about['sheet'], $about['header_row'] ) : sprintf( /* translators: %s: 列數 */ __( 'CSV %s 列', 'ys-mcp' ), $rows );
	}

	/**
	 * 檔案的名稱（核准單與工作紀錄用；網址不留 ? 後面的部分，可能有權杖）。
	 *
	 * @param array<string, mixed> $input 工具輸入。
	 */
	public static function label( array $input ): string {
		$id = (int) ( $input['attachment_id'] ?? 0 );
		if ( $id > 0 ) {
			$name = basename( (string) get_attached_file( $id ) );
			return '' === $name ? sprintf( /* translators: %s: ID */ __( '媒體庫 #%s', 'ys-mcp' ), $id ) : sprintf( /* translators: 1: 檔名 2: ID */ __( '「%1$s」（媒體庫 #%2$s）', 'ys-mcp' ), $name, $id );
		}
		return sprintf( /* translators: %s: 網址 */ __( '網址 %s', 'ys-mcp' ), mb_substr( (string) preg_replace( '/[?#].*$/', '', (string) ( $input['url'] ?? '' ) ), 0, 160 ) );
	}
}
