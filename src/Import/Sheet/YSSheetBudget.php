<?php
/**
 * 讀試算表：一份檔案最多讀多少、最多花多久。
 *
 * 檔案小不代表讀得快：幾十 KB 的壓縮檔可以解開成上億個空格子。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetBudget {

	/** 一份檔案最多花幾秒。 */
	public const SECONDS = 20.0;

	/** 一份檔案合計最多幾個 XML 節點（5,000 列 × 100 欄全部填滿約 250 萬個）。 */
	public const NODES = 10000000;

	/** @var float 到什麼時候。 */
	private float $until;

	/** @var int 還可以讀幾個節點。 */
	private int $left;

	/**
	 * @param float $seconds 最多花幾秒（測試會調小）。
	 * @param int   $nodes   最多幾個節點（測試會調小）。
	 */
	public function __construct( float $seconds = self::SECONDS, int $nodes = self::NODES ) {
		$this->until = microtime( true ) + $seconds;
		$this->left  = $nodes;
	}

	/**
	 * 又讀了幾個節點（0＝只看時間）。
	 *
	 * @param int $nodes 幾個。
	 * @throws YSSheetException 太多或太久。
	 */
	public function spend( int $nodes = 0 ): void {
		$this->left -= $nodes;
		if ( $this->left < 0 || microtime( true ) > $this->until ) {
			throw YSSheetException::too_complex();
		}
	}
}
