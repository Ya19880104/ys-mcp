<?php
/**
 * 讀試算表：讀不下去的原因（代碼＋給人看的說明）。
 *
 * 只在 YangSheep\MCP\Import\Sheet 裡面丟，由 YSSheet 換成 WP_Error 交出去。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetException extends \RuntimeException {

	/** 太大、太久的代碼。 */
	public const TOO_BIG = 'ys_mcp_sheet_too_big';

	/** @var string 錯誤代碼（ys_mcp_…）。 */
	public string $error_code;

	/** @var string 給人看的說明（都是自己寫的句子；PHP、libxml 的錯誤原文不放進來）。 */
	private string $text;

	/**
	 * @param string $code    錯誤代碼。
	 * @param string $message 哪裡、為什麼、怎麼辦。
	 */
	public function __construct( string $code, string $message ) {
		parent::__construct( $message );
		$this->error_code = $code;
		$this->text       = $message;
	}

	/** 換成 WP_Error。 */
	public function to_error(): \WP_Error {
		return new \WP_Error( $this->error_code, $this->text );
	}

	/**
	 * 檔案內容有問題。
	 *
	 * @param string $why 哪裡有問題。
	 */
	public static function broken( string $why ): self {
		return new self( 'ys_mcp_sheet_broken', "Excel 檔讀不完整：{$why}。請用 Excel 打開後另存一份 .xlsx 再試。" );
	}

	/**
	 * 有可能害到網站的內容。
	 *
	 * @param string $why 哪裡有問題。
	 */
	public static function unsafe( string $why ): self {
		return new self( 'ys_mcp_sheet_unsafe', "這個檔案不能讀：{$why}，一般的 Excel 檔不會這樣。請用 Excel 開新檔、把資料貼過去再存一份 .xlsx。" );
	}

	/**
	 * XML 的文字編碼不收。
	 *
	 * @param string $name 哪個檔案。
	 */
	public static function encoding( string $name ): self {
		return new self( 'ys_mcp_sheet_encoding', "Excel 檔裡的 {$name} 用了不收的文字編碼（只收 UTF-8、UTF-16）。請用 Excel 打開後另存一份 .xlsx 再試。" );
	}

	/**
	 * 主機少了要用的 PHP 擴充。
	 *
	 * @param string $extension 擴充的名稱。
	 */
	public static function no_support( string $extension ): self {
		return new self( 'ys_mcp_sheet_no_support', "這台主機的 PHP 沒有 {$extension} 擴充，不能讀 .xlsx。請另存成 CSV（UTF-8）再試，或請主機商開啟這個擴充。" );
	}

	/** 讀太久、內容太多。 */
	public static function too_complex(): self {
		return new self( self::TOO_BIG, '檔案太大或太複雜，請分成幾份（建議一份 1,000 列以內），用不到的工作表、欄、空白列也請刪掉。' );
	}

	/**
	 * 太大。
	 *
	 * @param string $why 什麼太大。
	 */
	public static function too_big( string $why ): self {
		return new self( self::TOO_BIG, "檔案太大：{$why}。請把用不到的工作表、圖片、空白列拿掉，或分成幾個檔案。" );
	}
}
