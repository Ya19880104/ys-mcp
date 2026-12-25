<?php
/**
 * 讀試算表：打開壓縮檔（.xlsx 是一包 XML 的 zip），用 PHP 的 zip 擴充。一段一段解，超過上限就停。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetZipArchive {

	/** @var \ZipArchive 壓縮檔。 */
	private \ZipArchive $zip;

	/**
	 * @param string $path 壓縮檔位置。
	 * @throws YSSheetException 主機不能開、檔案開不起來。
	 */
	public function __construct( string $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw YSSheetException::no_support( 'zip' );
		}
		$this->zip = new \ZipArchive();
		if ( true !== $this->zip->open( $path, \ZipArchive::RDONLY ) ) {
			throw YSSheetException::broken( '檔案打不開（可能沒有下載完整，或不是真的 .xlsx）' );
		}
	}

	/**
	 * 裡面的檔案：名稱 => 檔案自己寫的解壓後大小。
	 *
	 * @return array<string, int>
	 */
	public function entries(): array {
		$out = [];
		for ( $i = 0, $n = min( $this->zip->numFiles, YSSheetPackage::MAX_ENTRIES + 1 ); $i < $n; $i++ ) {
			$stat = $this->zip->statIndex( $i );
			if ( is_array( $stat ) ) {
				$out[ (string) $stat['name'] ] = (int) $stat['size'];
			}
		}
		return $out;
	}

	/**
	 * 解出一個檔案，寫到指定的位置。
	 *
	 * @param string $name 名稱（entries() 的鍵）。
	 * @param string $to   寫到哪裡。
	 * @param int    $max  最多幾個位元組；超過就停。
	 * @return int 寫了幾個位元組（比 $max 大＝超過了、沒有寫完）。
	 * @throws YSSheetException 解不開。
	 */
	public function extract( string $name, string $to, int $max ): int {
		$in = @$this->zip->getStream( $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 失敗時下面會說明
		if ( ! is_resource( $in ) ) {
			throw YSSheetException::broken( "裡面的 {$name} 解不開（可能有加密）" );
		}
		$out  = fopen( $to, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$size = 0;
		while ( is_resource( $out ) && $size <= $max && ! feof( $in ) ) {
			$part = @fread( $in, 65536 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $part || '' === $part ) {
				break;
			}
			$size += strlen( $part );
			fwrite( $out, $part ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( is_resource( $out ) ) {
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		return $size;
	}

	/** 關檔。 */
	public function close(): void {
		$this->zip->close();
	}
}
