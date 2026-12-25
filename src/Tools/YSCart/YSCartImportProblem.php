<?php
/**
 * YS CART 檔案匯入：檔案內容或讀資料時的問題，說明可以直接給人看。
 *
 * 說明放在 text，不放在例外的訊息裡：會回給 AI、寫進結果的只有這裡自己寫的字；
 * 其他例外（PHP、資料庫）的原文可能帶主機路徑，一律只寫進 error_log。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartImportProblem extends \RuntimeException {

	/** 給人看的說明。 */
	public string $text;

	/** @param string $text 給人看的說明：哪裡、為什麼、怎麼辦。 */
	public function __construct( string $text ) {
		parent::__construct( 'ys_mcp_yscart_import' );
		$this->text = $text;
	}
}
