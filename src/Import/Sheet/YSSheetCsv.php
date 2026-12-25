<?php
/**
 * 讀試算表：CSV——認編碼、拆成一列一列。
 *
 * 行號是檔案裡的實體行（儲存格裡有換行時，一筆資料會跨好幾行）。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetCsv {

	/** 匯入最多幾列資料（不含表頭）。 */
	public const MAX_ROWS = 5000;

	/** 最多幾欄。 */
	public const MAX_COLUMNS = YSSheetTable::MAX_COLUMNS;

	/** 每讀幾列看一次時間。 */
	private const EVERY = 256;

	/** 整個檔案最多幾個分隔符號（5,000 列 × 400 欄）。一列可以全是分隔符號，拆開會塞滿記憶體，所以拆之前先數。 */
	private const MAX_DELIMITERS = 2000000;

	/** 一筆資料最多幾個分隔符號：一筆兩百萬欄時，拆開要兩百多 MB。 */
	private const MAX_IN_RECORD = 50000;

	/**
	 * 轉成 UTF-8（auto：UTF-8／UTF-16 BOM，不是 UTF-8 就當 Big5）。
	 *
	 * @param string $raw      原始內容。
	 * @param string $encoding auto、utf-8、big5。
	 * @return array{text: string, encoding: string}|\WP_Error
	 */
	public static function to_utf8( string $raw, string $encoding ) {
		if ( "\xFF\xFE" === substr( $raw, 0, 2 ) || "\xFE\xFF" === substr( $raw, 0, 2 ) ) {
			$from = "\xFF\xFE" === substr( $raw, 0, 2 ) ? 'UTF-16LE' : 'UTF-16BE';
			$text = (string) mb_convert_encoding( substr( $raw, 2 ), 'UTF-8', $from );
			return [
				'text'     => $text,
				'encoding' => strtolower( $from ),
			];
		}
		if ( "\xEF\xBB\xBF" === substr( $raw, 0, 3 ) ) {
			$raw = substr( $raw, 3 );
		}
		if ( false !== strpos( $raw, "\0" ) ) {
			return new \WP_Error( 'ys_mcp_import_not_text', '這不是 CSV 文字檔（有二進位內容）。' );
		}
		if ( 'big5' === $encoding || ( 'auto' === $encoding && ! mb_check_encoding( $raw, 'UTF-8' ) ) ) {
			$text = mb_convert_encoding( $raw, 'UTF-8', 'CP950' );
			if ( ! is_string( $text ) || ! mb_check_encoding( $text, 'UTF-8' ) ) {
				return new \WP_Error( 'ys_mcp_import_encoding', '檔案編碼認不出來（請存成 UTF-8 的 CSV）。' );
			}
			return [
				'text'     => $text,
				'encoding' => 'big5',
			];
		}
		if ( ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			return new \WP_Error( 'ys_mcp_import_encoding', '檔案不是 UTF-8（Excel 存的中文 CSV 通常是 Big5，改用 encoding: big5）。' );
		}
		return [
			'text'     => $raw,
			'encoding' => 'utf-8',
		];
	}

	/**
	 * 拆成表頭與資料列（匯入用：全部都要，太多就不收）。
	 *
	 * @param string $text       UTF-8 內容。
	 * @param int    $header_row 表頭在第幾行（前面的不看）。
	 * @param int    $max        最多幾列資料。
	 * @return array{header: string[], records: array<int, array{line: int, cells: string[]}>, delimiter: string}|\WP_Error
	 */
	public static function records( string $text, int $header_row = 1, int $max = self::MAX_ROWS ) {
		$header  = null;
		$records = [];
		$error   = null;
		$take    = static function ( int $line, array $cells ) use ( $header_row, $max, &$header, &$records, &$error ): bool {
			if ( $line < $header_row ) {
				return true;
			}
			if ( null === $header ) {
				$header = array_map( 'trim', $cells );
				if ( count( $header ) > self::MAX_COLUMNS ) {
					$error = new \WP_Error( 'ys_mcp_import_columns', '欄位超過 ' . self::MAX_COLUMNS . ' 欄。' );
				}
				return null === $error;
			}
			if ( '' === trim( implode( '', $cells ) ) ) {
				return true;
			}
			if ( count( $records ) >= $max ) {
				$error = new \WP_Error( 'ys_mcp_import_too_many_rows', '檔案超過 ' . $max . ' 列，請分成幾個檔案。' );
				return false;
			}
			$records[] = [
				'line'  => $line,
				'cells' => $cells,
			];
			return true;
		};
		try {
			$delim = self::each( $text, $take, $header_row );
		} catch ( YSSheetException $e ) {
			return $e->to_error();
		}
		if ( null !== $error ) {
			return $error;
		}
		if ( null === $header || [] === array_filter( $header, static fn( string $h ): bool => '' !== $h ) ) {
			return new \WP_Error( 'ys_mcp_import_parse', '檔案沒有表頭（第一列要是欄名）。' );
		}
		if ( [] === $records ) {
			return new \WP_Error( 'ys_mcp_import_empty', '檔案只有表頭，沒有資料列。' );
		}
		return [
			'header'    => $header,
			'records'   => $records,
			'delimiter' => $delim,
		];
	}

	/**
	 * 一列一列交給 $fn（RFC 4180；分隔符號從表頭那一行判斷：逗號、分號、Tab）。
	 *
	 * @param string             $text       UTF-8 內容。
	 * @param callable           $fn         function ( int $line, string[] $cells ): bool；false＝不用再讀。
	 * @param int                $header_row 表頭在第幾行。
	 * @param YSSheetBudget|null $budget     整份檔案的額度（只看時間；沒給＝一般的上限）。
	 * @return string 分隔符號（Tab 寫成 tab）。
	 * @throws YSSheetException 分隔符號太多、太久。
	 */
	public static function each( string $text, callable $fn, int $header_row = 1, ?YSSheetBudget $budget = null ): string {
		$budget = $budget ?? new YSSheetBudget();
		$at     = 0;
		for ( $n = 1; $n < $header_row && false !== strpos( $text, "\n", $at ); $n++ ) {
			$at = strpos( $text, "\n", $at ) + 1;
		}
		$first = strtok( substr( $text, $at ), "\n" );
		$first = false === $first ? '' : $first;
		$delim = ',';
		$best  = substr_count( $first, ',' );
		foreach ( [ ';', "\t" ] as $d ) {
			if ( substr_count( $first, $d ) > $best ) {
				$best  = substr_count( $first, $d );
				$delim = $d;
			}
		}
		if ( substr_count( $text, $delim ) > self::MAX_DELIMITERS ) {
			throw new YSSheetException( 'ys_mcp_import_columns', '這個 CSV 的欄太多：分隔符號超過 ' . number_format( self::MAX_DELIMITERS ) . ' 個。請把用不到的欄刪掉，或分成幾個檔案。' );
		}
		$record = substr_count( $text, $delim ) > self::MAX_IN_RECORD ? self::record( $delim ) : '';
		$fh     = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $fh, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $fh );
		// 行號：讀之前的位置之前有幾個換行 +1。
		$line = 1;
		$pos  = 0;
		for ( $n = 0; true; $n++ ) {
			if ( 0 === $n % self::EVERY ) {
				$budget->spend();
			}
			$at = ftell( $fh );
			$at = false === $at ? $pos : (int) $at;
			if ( $at > $pos ) {
				$line += substr_count( $text, "\n", $pos, $at - $pos );
			}
			$pos = $at;
			if ( '' !== $record && ( 1 !== preg_match( $record, $text, $m, 0, $at ) || substr_count( $m[0], $delim ) > self::MAX_IN_RECORD ) ) {
				throw new YSSheetException( 'ys_mcp_import_columns', "這個 CSV 第 {$line} 行的欄太多：分隔符號超過 " . number_format( self::MAX_IN_RECORD ) . ' 個。請把用不到的欄刪掉，或確認檔案沒有存壞。' );
			}
			$cells = fgetcsv( $fh, 0, $delim, '"', '' );
			if ( false === $cells || ! $fn( $line, array_map( 'strval', (array) $cells ) ) ) {
				break;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return "\t" === $delim ? 'tab' : $delim;
	}

	/**
	 * 找出一筆資料到哪裡（拆開之前就要知道有幾個分隔符號）：格子裡可以有換行，一筆會跨好幾行。跟 fgetcsv() 的看法一樣：
	 * 引號開頭（前面可以有空白）的格子到下一個單獨的引號為止，後面的字照原樣接到分隔符號；其他格子裡的引號只是一般的字。
	 *
	 * @param string $delim 分隔符號（逗號、分號、Tab）。
	 * @return string 樣式：從 \G 開始，到這一筆最後一個分隔符號。
	 */
	private static function record( string $delim ): string {
		$space = '[ \r\f\x0B' . ( "\t" === $delim ? '' : '\t' ) . ']';
		return '/\G(?>(?:' . $space . '*+"(?>[^"]++|"")*+"?+)?+[^' . $delim . '\n]*+' . $delim . ')*+/';
	}
}
