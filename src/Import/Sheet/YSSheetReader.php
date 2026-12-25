<?php
/**
 * 讀試算表：XMLReader 加上三個限制——讀了多少、花了多久、內容有沒有錯。
 *
 * 讀的程式照平常的 read() 用，不用自己記得檢查。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetReader extends \XMLReader {

	/** 每讀幾個節點檢查一次（一個節點最慢可以到零點幾秒，不能隔太久才看時間）。 */
	private const EVERY = 8;

	/** @var YSSheetBudget 整份檔案的額度。 */
	private YSSheetBudget $budget;

	/** @var string 在 .xlsx 裡的名稱（說明用）。 */
	private string $part;

	/** @var int 讀了幾個節點。 */
	private int $nodes = 0;

	/**
	 * @param YSSheetBudget $budget 整份檔案的額度。
	 * @param string        $part   在 .xlsx 裡的名稱。
	 */
	public function __construct( YSSheetBudget $budget, string $part ) {
		$this->budget = $budget;
		$this->part   = $part;
	}

	/**
	 * 下一個節點。
	 *
	 * @throws YSSheetException 內容有錯、太大、太久。
	 */
	public function read(): bool {
		if ( 0 === ++$this->nodes % self::EVERY ) {
			$this->budget->spend( self::EVERY );
			$this->check();
		}
		return parent::read();
	}

	/**
	 * 內容有錯就停。錯誤會一筆一筆留在記憶體，看完就清掉。
	 *
	 * @throws YSSheetException 內容有錯。
	 */
	public function check(): void {
		if ( false === libxml_get_last_error() ) {
			return;
		}
		foreach ( libxml_get_errors() as $error ) {
			if ( $error->level >= LIBXML_ERR_ERROR ) {
				throw YSSheetException::broken( "{$this->part} 第 {$error->line} 行的內容有錯（檔案可能不完整）" );
			}
		}
		libxml_clear_errors();
	}

	/**
	 * 停在一個元素上：把它裡面的文字接起來（讀到這個元素結束）。
	 *
	 * 不用 readString()：它會先把整個元素的內容都放進記憶體。
	 *
	 * @param int $max 最多幾個位元組；超過就停在半路。
	 * @return string|null 文字；null＝太長。
	 */
	public function text( int $max ): ?string {
		$out = '';
		if ( $this->isEmptyElement ) {
			return $out;
		}
		$depth = $this->depth;
		while ( $this->read() && $this->depth > $depth ) {
			$node = $this->nodeType;
			if ( self::TEXT === $node || self::CDATA === $node || self::SIGNIFICANT_WHITESPACE === $node || self::WHITESPACE === $node ) {
				$out .= $this->value;
				if ( strlen( $out ) > $max ) {
					return null;
				}
			}
		}
		return $out;
	}
}
