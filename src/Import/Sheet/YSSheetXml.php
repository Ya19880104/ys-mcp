<?php
/**
 * 讀試算表：用 XMLReader 一段一段讀 XML（不整份放進記憶體、不連外、不展開實體）。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetXml {

	/**
	 * 打開檔案，停在最外層的元素，交給 $fn 讀。
	 *
	 * @param string        $path   檔案位置。
	 * @param string        $name   在 .xlsx 裡的名稱（說明用）。
	 * @param YSSheetBudget $budget 整份檔案的額度。
	 * @param callable      $fn     function ( YSSheetReader $reader )。
	 * @return mixed $fn 的回傳。
	 * @throws YSSheetException 不能讀、內容壞掉。
	 */
	public static function read( string $path, string $name, YSSheetBudget $budget, callable $fn ) {
		if ( ! class_exists( 'XMLReader' ) ) {
			throw YSSheetException::no_support( 'XMLReader' );
		}
		YSSheetXmlScan::check( $path, $name, $budget );
		$reader = new YSSheetReader( $budget, $name );
		$before = libxml_use_internal_errors( true );
		libxml_clear_errors();
		try {
			// 有些網站用 libxml_disable_entity_loader() 關掉開檔，這時改從記憶體讀。
			if ( ! @$reader->open( $path, null, LIBXML_NONET | LIBXML_COMPACT ) // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				&& ! @$reader->XML( (string) file_get_contents( $path ), null, LIBXML_NONET | LIBXML_COMPACT ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				throw YSSheetException::broken( "{$name} 打不開" );
			}
			while ( $reader->read() && \XMLReader::ELEMENT !== $reader->nodeType ) {
				if ( \XMLReader::DOC_TYPE === $reader->nodeType ) {
					throw YSSheetException::unsafe( "{$name} 裡有 DOCTYPE 宣告" );
				}
			}
			$out = \XMLReader::ELEMENT === $reader->nodeType ? $fn( $reader ) : null;
			$reader->check();
			return $out;
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors( $before );
		}
	}
}
