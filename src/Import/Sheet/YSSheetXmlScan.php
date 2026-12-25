<?php
/**
 * 讀試算表：把 XML 交給 XMLReader 之前先看一遍，有會讓它卡住或亂讀的內容就不讀。
 *
 * - 開頭要是文字的 XML；編碼只收 UTF-8、UTF-16，而且宣告跟內容要一樣（其他編碼可以把下面這些內容藏起來）。
 *   寫成 utf8、us-ascii 的也收：位元組跟 UTF-8 一樣，藏不了東西；內容有別的位元組時 XMLReader 會說有錯。
 * - 有 DOCTYPE、ENTITY 宣告的不讀（Excel 檔不會有；它是讀主機檔案、塞爆記憶體的常見手法）。
 * - 一個標籤的屬性太多、或一個標籤太長的不讀（XMLReader 檢查屬性的時間會暴增）。
 * - 註解、CDATA 太多的不讀（XMLReader 要讀到下一個標籤才會放掉，那部分的記憶體 PHP 的上限管不到）。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetXmlScan {

	/** 一個標籤最多幾個屬性（Excel 自己的最多幾十個）。 */
	private const MAX_ATTRIBUTES = 200;

	/** 一個標籤最多幾個位元組。 */
	private const MAX_TAG = 1048576;

	/** 一個檔案裡最多幾個註解（<!-- -->、<? ?>）；Excel 存的檔案沒有。 */
	private const MAX_COMMENTS = 10000;

	/** 一個檔案裡最多幾段 CDATA。有些匯出程式每一格都用，5,000 列 × 40 欄就有 20 萬段，不能訂太低；30 萬段又都很長時約用 300 MB。 */
	private const MAX_CDATA = 300000;

	/** 一次讀多少（要是偶數：UTF-16 一個字兩個位元組）。 */
	private const CHUNK = 1048576;

	/**
	 * 看一遍。
	 *
	 * @param string        $path   檔案位置。
	 * @param string        $name   在 .xlsx 裡的名稱（說明用）。
	 * @param YSSheetBudget $budget 整份檔案的額度（看時間）。
	 * @throws YSSheetException 不能讀。
	 */
	public static function check( string $path, string $name, YSSheetBudget $budget ): void {
		$file = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $file ) {
			throw YSSheetException::broken( "{$name} 打不開" );
		}
		try {
			$utf16 = null;
			$notes = 0;  // 看到幾個註解。
			$cdata = 0;  // 看到幾段 CDATA。
			$rest  = ''; // 上一段最後還沒看完的標籤。
			while ( ! feof( $file ) ) {
				$part = (string) stream_get_contents( $file, self::CHUNK );
				if ( null === $utf16 ) {
					$utf16 = self::utf16( $part );
					self::opening( $part, $utf16, $name );
				}
				$text   = $rest . ( '' === $utf16 ? $part : (string) mb_convert_encoding( $part, 'UTF-8', $utf16 ) );
				$rest   = self::tags( $text, $name );
				$text   = substr( $text, 0, strlen( $text ) - strlen( $rest ) ); // 留到下一段的，下一段再算，不重複。
				$notes += substr_count( $text, '<!--' ) + substr_count( $text, '<?' );
				if ( $notes > self::MAX_COMMENTS ) {
					throw YSSheetException::unsafe( "{$name} 裡有太多註解" );
				}
				$cdata += substr_count( $text, '<![CDATA[' );
				if ( $cdata > self::MAX_CDATA ) {
					throw YSSheetException::too_big( "{$name} 裡的 CDATA 超過 " . number_format( self::MAX_CDATA ) . ' 段' );
				}
				$budget->spend();
			}
		} finally {
			fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * 是哪一種 UTF-16（照 XMLReader 的認法：開頭的記號，或沒有記號但第一個字是 <）；不是就回空字串。
	 *
	 * @param string $head 檔案開頭。
	 */
	private static function utf16( string $head ): string {
		$two = substr( $head, 0, 2 );
		if ( "\xFF\xFE" === $two || "<\0" === $two ) {
			return 'UTF-16LE';
		}
		return "\xFE\xFF" === $two || "\0<" === $two ? 'UTF-16BE' : '';
	}

	/**
	 * 檔案的開頭：要是 XML，宣告的編碼要跟內容一樣。
	 *
	 * @param string $head  檔案開頭。
	 * @param string $utf16 utf16() 的結果。
	 * @param string $name  在 .xlsx 裡的名稱。
	 */
	private static function opening( string $head, string $utf16, string $name ): void {
		$head = substr( $head, 0, 4096 );
		$text = '' === $utf16 ? $head : (string) mb_convert_encoding( $head, 'UTF-8', $utf16 );
		$text = 0 === strncmp( $text, "\xEF\xBB\xBF", 3 ) ? substr( $text, 3 ) : $text;
		if ( '<' !== ( ltrim( $text )[0] ?? '' ) || false !== strpos( $text, "\0" ) ) {
			throw YSSheetException::encoding( $name );
		}
		if ( 0 !== strncmp( $text, '<?xml', 5 ) ) {
			return;
		}
		$form = '/^<\?xml\s+version\s*=\s*(["\'])1\.\d\1(?:\s+encoding\s*=\s*(["\'])([\w.-]+)\2)?(?:\s+standalone\s*=\s*(["\'])(?:yes|no)\4)?\s*\?>/';
		$same = '' === $utf16 ? [ '', 'utf-8', 'utf8', 'us-ascii' ] : [ '', 'utf-16' ];
		if ( 1 !== preg_match( $form, $text, $m ) || ! in_array( strtolower( $m[3] ?? '' ), $same, true ) ) {
			throw YSSheetException::encoding( $name );
		}
	}

	/**
	 * 看一段裡的標籤；最後一個標籤還沒寫完就留著，跟下一段接起來再看（剛好被切開的也看得到）。
	 *
	 * @param string $text 一段（UTF-8）。
	 * @param string $name 在 .xlsx 裡的名稱。
	 * @return string 還沒寫完的標籤。
	 */
	private static function tags( string $text, string $name ): string {
		if ( false !== strpos( $text, '<!' ) && 0 !== preg_match( '/<!(?:DOCTYPE|ENTITY)/i', $text ) ) {
			throw YSSheetException::unsafe( "{$name} 裡有 DOCTYPE 宣告" );
		}
		// 一連好幾個 名稱="值"；空白只算 XML 認的那四種（\s 會跟著網站的語系變）。比對失敗（false）也不讀：看不出來的不能當成沒問題。
		if ( 0 !== preg_match( '/<[^ \t\r\n<>\/!?]++(?>[ \t\r\n]++[^ \t\r\n=<>\/]++[ \t\r\n]*+=[ \t\r\n]*+(?:"[^"<]*+"|\'[^\'<]*+\')){' . ( self::MAX_ATTRIBUTES + 1 ) . '}/', $text ) ) {
			throw YSSheetException::unsafe( "{$name} 裡有一個標籤的屬性超過 " . self::MAX_ATTRIBUTES . ' 個' );
		}
		$last = strrpos( $text, '<' );
		$rest = false === $last ? '' : substr( $text, $last );
		if ( '' === $rest || 1 === preg_match( '/^<(?>[^"\'>]++|"[^"]*+"|\'[^\']*+\')*+>/', $rest ) ) {
			return '';
		}
		if ( strlen( $rest ) > self::MAX_TAG ) {
			throw YSSheetException::unsafe( "{$name} 裡有一個標籤太長" );
		}
		return $rest;
	}
}
