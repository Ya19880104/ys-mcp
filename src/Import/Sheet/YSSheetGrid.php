<?php
/**
 * 讀試算表：一張工作表的 XML → 一列一列的文字（跟使用者會打的一樣）。
 *
 * - 沒有寫位置的儲存格照順序往右排；沒有寫列號的列照順序往下。
 * - 公式用檔案裡存好的結果；沒有結果、錯誤值、格子裡的圖片都當空白，並標出來。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetGrid {

	/** 合併的範圍、隱藏的欄各最多記幾個。 */
	private const MAX_RANGES = 5000;

	/** 最多幾列、幾欄（Excel 的上限）。 */
	private const MAX_LINES   = 1048576;
	private const LAST_COLUMN = 16384;

	/** 認得的錯誤值；其他的不照寫（那一格可以放任何字）。 */
	private const ERRORS = [ '#N/A', '#VALUE!', '#REF!', '#DIV/0!', '#NUM!', '#NAME?', '#NULL!', '#SPILL!', '#CALC!', '#GETTING_DATA', '#FIELD!', '#BLOCKED!', '#CONNECT!', '#UNKNOWN!', '#BUSY!', '#PYTHON!', '#EXTERNAL!' ];

	/** @var int[][] 合併的範圍 [ 左欄, 上列, 右欄, 下列 ]（讀完才有）。 */
	public array $merges = [];

	/** @var int[][] 隱藏的欄 [ 從, 到 ]。 */
	public array $hidden = [];

	/** @var string 貼在工作表上的圖片清單（關聯編號；沒有＝空字串）。 */
	public string $drawing = '';

	/** @var YSSheetWorkbook 活頁簿。 */
	private YSSheetWorkbook $book;

	/** @var array<int, string|null> 共用字串（null＝太長）。 */
	private array $strings;

	/** @var YSSheetStyles 樣式。 */
	private YSSheetStyles $styles;

	/** @var bool 檔案裡有「放在格子裡的圖片」。 */
	private bool $cell_images;

	/**
	 * @param YSSheetPackage  $package 檔案。
	 * @param YSSheetWorkbook $book    活頁簿。
	 */
	public function __construct( YSSheetPackage $package, YSSheetWorkbook $book ) {
		$this->book        = $book;
		$this->strings     = YSSheetStrings::read( $package, $book->strings );
		$this->styles      = new YSSheetStyles( $package, $book->styles );
		$this->cell_images = $package->has( 'xl/richData/richValueRel.xml' );
	}

	/**
	 * 從頭讀到尾，每一列交給 $table。
	 *
	 * @param YSSheetReader $reader 停在最外層的元素。
	 * @param YSSheetTable  $table  收列的。
	 */
	public function scan( YSSheetReader $reader, YSSheetTable $table ): void {
		$line   = 0;
		$col    = -1;
		$cells  = [];
		$marks  = [];
		$hidden = false;
		while ( $reader->read() ) {
			$node = $reader->nodeType; // 屬性讀一次就好：這個迴圈每一格要跑好幾次。
			$name = $reader->localName;
			if ( \XMLReader::END_ELEMENT === $node ) {
				if ( 'row' === $name && ( [] !== $cells || [] !== $marks ) && ! $table->row( $line, $cells, $marks, $hidden ) ) {
					return;
				}
				continue;
			}
			if ( \XMLReader::ELEMENT !== $node ) {
				continue;
			}
			if ( 'c' === $name ) {
				$ref = $reader->getAttribute( 'r' );
				$at  = null === $ref ? $col + 1 : YSSheetRef::col( $ref );
				if ( $at < 0 ) {
					throw YSSheetException::broken( '儲存格的位置寫錯了（' . mb_substr( (string) $ref, 0, 20 ) . '）' );
				}
				$col = $at;
				if ( $reader->isEmptyElement ) {
					continue; // 只有格式、沒有內容。
				}
				[ $text, $mark, $what ] = $this->cell( $reader, $col, $line );
				if ( '' !== $mark && $col < YSSheetTable::MAX_COLUMNS ) {
					$marks[ $col ] = [ $mark, $col, $what ]; // 同一格寫很多次只記一次。
				}
				if ( '' !== $text ) {
					$cells[ $col ] = $text;
				}
			} elseif ( 'row' === $name ) {
				$last = $line;
				$at   = (string) ( $reader->getAttribute( 'r' ) ?? $line + 1 );
				$line = preg_match( '/^\d{1,7}$/', $at ) ? (int) $at : 0;
				if ( $line <= $last || $line > self::MAX_LINES ) {
					throw YSSheetException::broken( "第 {$last} 列後面的列號寫錯了（" . mb_substr( $at, 0, 20 ) . '）' );
				}
				$col    = -1;
				$cells  = [];
				$marks  = [];
				$hidden = YSSheetWorkbook::on( $reader->getAttribute( 'hidden' ) );
			} elseif ( 'col' === $name && YSSheetWorkbook::on( $reader->getAttribute( 'hidden' ) ) && count( $this->hidden ) < self::MAX_RANGES ) {
				$from = max( 1, (int) $reader->getAttribute( 'min' ) );
				$to   = (int) $reader->getAttribute( 'max' );
				if ( $from <= $to && $to <= self::LAST_COLUMN ) {
					$this->hidden[] = [ $from - 1, $to - 1 ];
				}
			} elseif ( 'mergeCell' === $name && count( $this->merges ) < self::MAX_RANGES ) {
				$range = YSSheetRef::range( (string) $reader->getAttribute( 'ref' ) );
				if ( null !== $range ) {
					$this->merges[] = $range;
				}
			} elseif ( 'drawing' === $name ) {
				$this->drawing = YSSheetWorkbook::rel_id( $reader );
			}
		}
	}

	/**
	 * 一格（讀到 </c>）。
	 *
	 * @param YSSheetReader $reader 停在 <c>。
	 * @param int           $col    第幾欄。
	 * @param int           $line   第幾列。
	 * @return array{0: string, 1: string, 2: string} [ 文字, 要提醒的種類, 內容 ]。
	 * @throws YSSheetException 這一格太長、指到沒有的文字。
	 */
	private function cell( YSSheetReader $reader, int $col, int $line ): array {
		$type    = (string) $reader->getAttribute( 't' );
		$style   = $reader->getAttribute( 's' );
		$rich    = null !== $reader->getAttribute( 'vm' );
		$value   = '';
		$formula = null;
		$ruby    = false;
		while ( $reader->read() ) {
			$node = $reader->nodeType;
			if ( \XMLReader::END_ELEMENT === $node ) {
				$name = $reader->localName;
				if ( 'c' === $name ) {
					break;
				}
				$ruby = $ruby && 'rPh' !== $name;
			} elseif ( \XMLReader::ELEMENT === $node ) {
				$name = $reader->localName;
				if ( 'v' === $name || ( 't' === $name && ! $ruby ) ) {
					$value = YSSheetStrings::join( $value, $reader );
				} elseif ( 'f' === $name ) {
					$formula = YSSheetStrings::join( '', $reader );
					$value   = YSSheetStrings::too_long( $formula ) ? null : $value;
				} elseif ( 'rPh' === $name ) {
					$ruby = ! $reader->isEmptyElement;
				}
				if ( null === $value ) {
					throw self::long( $col, $line );
				}
			}
		}
		$value = self::fits( 'str' === $type || 'inlineStr' === $type ? YSSheetStrings::decode( $value ) : $value, $col, $line );
		if ( null !== $formula && false !== strpos( $formula, 'DISPIMG' ) ) {
			return [ '', 'image', '' ]; // WPS 放在格子裡的圖片。
		}
		if ( 'e' === $type ) {
			return $rich && $this->cell_images ? [ '', 'image', '' ] : [ '', 'error', in_array( trim( $value ), self::ERRORS, true ) ? trim( $value ) : '不明錯誤' ];
		}
		if ( null !== $formula && 'str' !== $type && ( '' === $value || ( '0' === $value && $this->book->uncalculated ) ) ) {
			return [ '', 'formula', '' ];
		}
		switch ( $type ) {
			case 's':
				if ( '' === $value ) {
					return [ '', '', '' ];
				}
				if ( ! array_key_exists( (int) $value, $this->strings ) ) {
					throw YSSheetException::broken( '少了 ' . YSSheetRef::letters( $col ) . $line . ' 用的共用文字' );
				}
				return [ self::fits( $this->strings[ (int) $value ], $col, $line ), '', '' ];
			case 'str':
			case 'inlineStr':
				return [ $value, '', '' ];
			case 'b':
				return [ '1' === trim( $value ) ? 'TRUE' : 'FALSE', '', '' ];
			case 'd':
				return [ YSSheetDate::iso( trim( $value ) ), '', '' ];
			default:
				if ( '' === $value ) {
					return [ '', '', '' ];
				}
				$got = YSSheetNumber::text( $value, $this->styles->format( $style ), $this->book->y1904 );
				return [ $got['text'], $got['mark'], '' === $got['shown'] ? ( 'date' === $got['mark'] ? $got['text'] : '' ) : "存 {$got['text']}、畫面 {$got['shown']}" ];
		}
	}

	/**
	 * 一格的文字；太長就不收。
	 *
	 * @param string|null $text 文字（null＝太長）。
	 * @param int         $col  第幾欄。
	 * @param int         $line 第幾列。
	 * @throws YSSheetException 太長。
	 */
	private static function fits( ?string $text, int $col, int $line ): string {
		if ( null === $text || YSSheetStrings::too_long( $text ) ) {
			throw self::long( $col, $line );
		}
		return $text;
	}

	/**
	 * 這一格太長。
	 *
	 * @param int $col  第幾欄。
	 * @param int $line 第幾列。
	 */
	private static function long( int $col, int $line ): YSSheetException {
		return YSSheetException::too_big( YSSheetRef::letters( $col ) . $line . ' 這一格超過 ' . number_format( YSSheetStrings::MAX_CELL ) . ' 字' );
	}
}
