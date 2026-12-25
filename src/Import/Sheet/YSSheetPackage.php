<?php
/**
 * 讀試算表：.xlsx 這一包檔案——先檢查再取用。
 *
 * - 檔案數、單一檔案、合計的解壓後大小都有上限（防小檔解開變超大檔）；檔案寫的大小跟實際不同就停。
 * - 名稱不分大小寫、反斜線當斜線（不同軟體存的寫法不同）；名稱帶 ../ 的整個檔案不讀。
 * - 解出來的只放在系統給的暫存檔，看完就刪。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetPackage {

	/** 裡面最多幾個檔案。 */
	public const MAX_ENTRIES = 10000;

	/** 裡面單一檔案解開後的上限。 */
	public const MAX_PART = 104857600;

	/** 全部檔案解開後的上限。 */
	public const MAX_TOTAL = 314572800;

	/** @var YSSheetZipArchive 壓縮檔。 */
	private YSSheetZipArchive $archive;

	/** @var YSSheetBudget 整份檔案的額度。 */
	private YSSheetBudget $budget;

	/** @var array<string, array{0: string, 1: int}> 小寫名稱 => [ 原本的名稱, 大小 ]。 */
	private array $parts = [];

	/**
	 * @param YSSheetZipArchive  $archive 壓縮檔。
	 * @param YSSheetBudget|null $budget  整份檔案的額度（沒給＝一般的上限）。
	 * @throws YSSheetException 檔案太多、太大或名稱有問題。
	 */
	public function __construct( YSSheetZipArchive $archive, ?YSSheetBudget $budget = null ) {
		$this->archive = $archive;
		$this->budget  = $budget ?? new YSSheetBudget();
		$entries       = $archive->entries();
		if ( count( $entries ) > self::MAX_ENTRIES ) {
			throw YSSheetException::too_big( '裡面超過 ' . self::MAX_ENTRIES . ' 個檔案' );
		}
		if ( array_sum( $entries ) > self::MAX_TOTAL ) {
			throw YSSheetException::too_big( '解開後超過 ' . size_format( self::MAX_TOTAL ) );
		}
		foreach ( $entries as $name => $size ) {
			$key = self::key( (string) $name );
			if ( in_array( '..', explode( '/', $key ), true ) ) {
				throw YSSheetException::unsafe( '壓縮檔裡有指到外面資料夾的路徑' );
			}
			$this->parts[ $key ] = [ (string) $name, $size ];
		}
	}

	/**
	 * 有沒有這個檔案。
	 *
	 * @param string $name 名稱。
	 */
	public function has( string $name ): bool {
		return isset( $this->parts[ self::key( $name ) ] );
	}

	/**
	 * 這個檔案寫的解壓後大小（沒有＝0）。
	 *
	 * @param string $name 名稱。
	 */
	public function size( string $name ): int {
		return $this->parts[ self::key( $name ) ][1] ?? 0;
	}

	/**
	 * 打開裡面的一個 XML 給 $fn 讀，讀完刪掉解出來的暫存檔。
	 *
	 * @param string   $name 名稱。
	 * @param callable $fn   function ( YSSheetReader $reader )：讀取位置在最外層的元素。
	 * @return mixed $fn 的回傳。
	 * @throws YSSheetException 沒有這個檔案、太大、內容壞掉。
	 */
	public function xml( string $name, callable $fn ) {
		$part = $this->parts[ self::key( $name ) ] ?? null;
		if ( null === $part ) {
			throw YSSheetException::broken( "少了 {$name}" );
		}
		[ $real, $size ] = $part;
		if ( $size > self::MAX_PART ) {
			throw YSSheetException::too_big( "{$name} 解開後超過 " . size_format( self::MAX_PART ) );
		}
		$file = YSSheetTemp::make();
		try {
			if ( $this->archive->extract( $real, $file, $size ) !== $size ) {
				throw YSSheetException::broken( "{$name} 的大小跟檔案寫的不一樣" );
			}
			return YSSheetXml::read( $file, $name, $this->budget, $fn );
		} finally {
			YSSheetTemp::drop( $file );
		}
	}

	/** 關檔。 */
	public function close(): void {
		$this->archive->close();
	}

	/**
	 * 比對用的名稱。
	 *
	 * @param string $name 名稱。
	 */
	private static function key( string $name ): string {
		return strtolower( ltrim( str_replace( '\\', '/', $name ), '/' ) );
	}
}
