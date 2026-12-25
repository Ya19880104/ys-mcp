<?php
/**
 * 讀試算表：一列一列收進來，分出表頭與資料，留下要的那一段（.xlsx 與 CSV 共用）。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetTable {

	/** 最多幾欄有資料。 */
	public const MAX_COLUMNS = 400;

	/** 留下來的內容合計最多幾個位元組（同一段長文字可以用在很多格，檔案小不代表內容少）。 */
	private const MAX_BYTES = 67108864;

	/** 這幾種格子是空白、但本來不是空的（YSSheetGrid 標的）。 */
	private const LOST = [ 'error', 'formula', 'image' ];

	/** @var int 表頭是第幾列（還沒找到＝0）。 */
	public int $header_row = 0;

	/** @var string[] 欄名。 */
	public array $header = [];

	/** @var array<int, array{line: int, cells: array<int, string>}> 要的那一段。 */
	public array $records = [];

	/** @var int 資料有幾列（空白列不算）。 */
	public int $total = 0;

	/** @var int 有內容的列數（含表頭與表頭上面的）。 */
	public int $rows = 0;

	/** @var int|null 這一段後面的下一列（沒有＝null）。 */
	public ?int $next = null;

	/** @var array<int, string> 有資料的欄。 */
	public array $used = [];

	/** @var array<int, string[]> 欄 => 空白但本來不是空的那些位置（最多各 10 個）。 */
	public array $lost = [];

	/** @var bool 列數到上限，後面沒有讀。 */
	public bool $cut = false;

	/** @var array<int, array<int, string>> 最前面幾列（有內容的）：列號 => 格子。看哪些內容要遮用（YSSheetMask）。 */
	public array $top = [];

	/** @var int 使用者指定的表頭列（0＝自動找）。 */
	private int $wanted;

	/** @var int 從第幾列開始要。 */
	private int $from;

	/** @var int 要幾列（0＝全部）。 */
	private int $limit;

	/** @var int 最多讀幾列資料。 */
	private int $max;

	/** @var int 最多讀幾格（0＝不限）。 */
	private int $max_cells;

	/** @var int 讀了幾格。 */
	private int $cells = 0;

	/** @var int 留下來的內容有幾個位元組。 */
	private int $bytes = 0;

	/** @var YSSheetNotes 注意事項。 */
	private YSSheetNotes $notes;

	/** @var array<int, array{0: int, 1: array<int, string>, 2: array<int, array<int, mixed>>, 3: bool}> 還沒決定表頭前先放著的列（空白列不放）。 */
	private array $wait = [];

	/**
	 * 要哪一段：沒有 limit＝全部都要，超過 max 列就不收；有 limit＝讀到 max 列（或 max_cells 格）就停。
	 *
	 * @param array{header_row?: int, from_row?: int, limit?: int, max: int, max_cells?: int} $want 要哪一段。
	 * @param YSSheetNotes $notes 注意事項。
	 */
	public function __construct( array $want, YSSheetNotes $notes ) {
		$this->wanted    = (int) ( $want['header_row'] ?? 0 );
		$this->from      = (int) ( $want['from_row'] ?? 0 );
		$this->limit     = (int) ( $want['limit'] ?? 0 );
		$this->max       = $want['max'];
		$this->max_cells = (int) ( $want['max_cells'] ?? 0 );
		$this->notes     = $notes;
	}

	/**
	 * 收一列。
	 *
	 * @param int                           $line   第幾列。
	 * @param array<int, string>            $cells  欄 => 內容（空白格不用給；只有空白的格子當空白）。
	 * @param array<int, array<int, mixed>> $marks  要提醒的格子：[ 種類, 欄, 內容 ]。
	 * @param bool                          $hidden 這一列是隱藏的。
	 * @return bool false＝後面不用再讀。
	 * @throws YSSheetException 表頭是空的、欄或列太多。
	 */
	public function row( int $line, array $cells, array $marks = [], bool $hidden = false ): bool {
		$cells = array_filter( $cells, static fn( string $v ): bool => ! YSSheetStrings::blank( $v ) );
		$blank = [] === $cells;
		if ( ! $blank ) {
			++$this->rows;
			$last = max( array_keys( $cells ) );
			if ( $last >= self::MAX_COLUMNS ) {
				throw new YSSheetException( 'ys_mcp_import_columns', '有資料的欄超過 ' . self::MAX_COLUMNS . ' 欄（' . YSSheetRef::letters( $last ) . $line . ' 有內容）。請把用不到的欄刪掉再試。' );
			}
			if ( $this->rows <= YSSheetMask::LOOK_ROWS ) {
				$this->top[ $line ] = $cells;
			}
		}
		if ( $this->header_row > 0 ) {
			return $this->take( $line, $cells, $marks, $hidden );
		}
		if ( 0 === $this->wanted ) {
			if ( $blank ) {
				$this->mark( $line, $marks );
				return true;
			}
			$this->wait[] = [ $line, $cells, $marks, $hidden ];
			return $this->rows < YSSheetHeader::LOOK_ROWS || $this->guess();
		}
		if ( $line < $this->wanted ) {
			return true;
		}
		if ( $line > $this->wanted || $blank ) {
			throw $this->no_header();
		}
		$this->head( $line, $cells, $marks );
		return true;
	}

	/**
	 * 讀完了。
	 *
	 * @throws YSSheetException 沒有表頭。
	 */
	public function finish(): void {
		if ( 0 === $this->header_row ) {
			if ( $this->wanted > 0 ) {
				throw $this->no_header();
			}
			if ( 0 === $this->rows ) {
				throw new YSSheetException( 'ys_mcp_import_empty', '檔案裡沒有內容。' );
			}
			$this->guess();
		}
	}

	/** 放著的列夠多了（或讀完了）：找出表頭，後面的當資料。 */
	private function guess(): bool {
		$rows = [];
		foreach ( $this->wait as [ $line, $cells ] ) {
			$rows[ $line ] = $cells;
		}
		$at         = YSSheetHeader::guess( $rows );
		$wait       = $this->wait;
		$this->wait = [];
		$more       = true;
		foreach ( $wait as [ $line, $cells, $marks, $hidden ] ) {
			if ( $line === $at ) {
				$this->head( $line, $cells, $marks );
			} elseif ( $line > $at ) {
				$more = $more && $this->take( $line, $cells, $marks, $hidden );
			}
		}
		return $more;
	}

	/**
	 * 這一列是表頭。
	 *
	 * @param int                           $line  第幾列。
	 * @param array<int, string>            $cells 內容。
	 * @param array<int, array<int, mixed>> $marks 要提醒的格子。
	 */
	private function head( int $line, array $cells, array $marks ): void {
		$this->header_row = $line;
		$this->header     = YSSheetHeader::names( $cells );
		$this->top[ $line ] = $cells; // 表頭在很下面時也要看得到。
		$this->mark( $line, $marks );
	}

	/**
	 * 收一列資料。
	 *
	 * @param int                           $line   第幾列。
	 * @param array<int, string>            $cells  內容（空的＝這一列沒有資料）。
	 * @param array<int, array<int, mixed>> $marks  要提醒的格子。
	 * @param bool                          $hidden 隱藏的列。
	 * @return bool false＝後面不用再讀。
	 */
	private function take( int $line, array $cells, array $marks, bool $hidden ): bool {
		if ( [] !== $cells && ( $this->total >= $this->max || ( $this->max_cells > 0 && $this->cells >= $this->max_cells ) ) ) {
			if ( 0 === $this->limit ) {
				throw new YSSheetException( 'ys_mcp_import_too_many_rows', '檔案超過 ' . $this->max . ' 列，請分成幾個檔案。' );
			}
			$this->cut = true;
			return false;
		}
		$this->mark( $line, $marks );
		if ( [] === $cells ) {
			return true;
		}
		foreach ( $marks as [ $type, $col ] ) {
			if ( in_array( $type, self::LOST, true ) ) {
				$this->lose( $col, YSSheetRef::letters( $col ) . $line );
			}
		}
		if ( $hidden ) {
			$this->notes->add( 'row', "第 {$line} 列" );
		}
		++$this->total;
		$this->cells += count( $cells );
		$this->used  += $cells;
		if ( $line < $this->from ) {
			return true;
		}
		$this->bytes += array_sum( array_map( 'strlen', $cells ) );
		$full         = $this->bytes > self::MAX_BYTES && [] !== $this->records;
		if ( $full && 0 === $this->limit ) {
			throw YSSheetException::too_big( '內容合計超過 ' . size_format( self::MAX_BYTES ) );
		}
		if ( ! $full && ( 0 === $this->limit || count( $this->records ) < $this->limit ) ) {
			$this->records[] = [
				'line'  => $line,
				'cells' => $cells,
			];
		} elseif ( null === $this->next ) {
			$this->next = $line;
		}
		return true;
	}

	/**
	 * 記下「空白，但本來不是空的」。
	 *
	 * @param int    $col   欄。
	 * @param string $where 位置。
	 */
	public function lose( int $col, string $where ): void {
		if ( count( $this->lost[ $col ] ?? [] ) < 10 ) {
			$this->lost[ $col ][] = $where;
		}
	}

	/**
	 * 要提醒的格子交給注意事項。
	 *
	 * @param int                           $line  第幾列。
	 * @param array<int, array<int, mixed>> $marks 格子。
	 */
	private function mark( int $line, array $marks ): void {
		foreach ( $marks as [ $type, $col, $what ] ) {
			$this->notes->add( $type, YSSheetRef::letters( $col ) . $line, $col, $what, $line );
		}
	}

	/** 指定的表頭列沒有內容。 */
	private function no_header(): YSSheetException {
		return new YSSheetException( 'ys_mcp_sheet_header', "header_row 指定的第 {$this->wanted} 列是空的，請改成欄名所在的那一列（Excel 左邊的列號）。" );
	}
}
