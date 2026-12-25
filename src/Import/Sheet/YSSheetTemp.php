<?php
/**
 * 讀試算表：暫存檔。用完一定刪；中途出錯、PHP 停掉時由收尾程式刪。
 *
 * 檔名自己取（開頭固定、後面亂數），不用試算表裡寫的檔名。PHP 被系統停掉時來不及刪的，下次讀檔順手清掉。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

defined( 'ABSPATH' ) || exit;

final class YSSheetTemp {

	/** 檔名的開頭與結尾。 */
	private const PREFIX = 'ys-sheet-';
	private const SUFFIX = '.tmp';

	/** 超過幾秒沒動的算是以前留下的。 */
	private const OLD = 3600;

	/** @var array<string, true> 還沒刪的暫存檔。 */
	private static array $held = [];

	/** @var bool 收尾程式登記過了。 */
	private static bool $hooked = false;

	/**
	 * 建一個暫存檔，回路徑。
	 *
	 * @param string $content 內容。
	 * @throws YSSheetException 建不起來。
	 */
	public static function make( string $content = '' ): string {
		$dir  = rtrim( function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir(), '/\\' ) . '/';
		$path = $dir . self::PREFIX . bin2hex( random_bytes( 16 ) ) . self::SUFFIX; // 不用 tempnam()：Windows 只留開頭三個字，之後認不出來。
		$file = @fopen( $path, 'x+b' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 失敗時下面會說明
		if ( false === $file ) {
			throw new YSSheetException( 'ys_mcp_temp_failed', '無法建立暫存檔，請確認主機的暫存資料夾可以寫入、還有空間。' );
		}
		fclose( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		@chmod( $path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- 內容可能有個資，同一台主機的別人不能讀；寫內容之前就改好
		self::$held[ $path ] = true;
		if ( ! self::$hooked ) {
			self::$hooked = true;
			register_shutdown_function( [ self::class, 'clean' ] );
			self::sweep( $dir );
		}
		if ( '' !== $content && strlen( $content ) !== @file_put_contents( $path, $content ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			self::drop( $path );
			throw new YSSheetException( 'ys_mcp_temp_failed', '暫存檔寫不進去，請確認主機的暫存資料夾還有空間。' );
		}
		return $path;
	}

	/**
	 * 刪掉一個暫存檔。
	 *
	 * @param string $path 路徑。
	 */
	public static function drop( string $path ): void {
		if ( isset( self::$held[ $path ] ) && ( ! file_exists( $path ) || @unlink( $path ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			unset( self::$held[ $path ] );
		}
	}

	/**
	 * 清掉以前留下的（只看這個資料夾第一層、自己取的檔名、一小時以前的）。
	 *
	 * @param string $dir 暫存資料夾（結尾有 /）。
	 */
	public static function sweep( string $dir ): void {
		foreach ( (array) glob( $dir . self::PREFIX . '*' . self::SUFFIX, GLOB_NOSORT ) as $path ) {
			if ( is_string( $path ) && (int) @filemtime( $path ) < time() - self::OLD ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 別的程序可能剛好刪掉
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	/** 刪掉全部還沒刪的（PHP 結束時）。 */
	public static function clean(): void {
		foreach ( self::held() as $path ) {
			self::drop( $path );
		}
	}

	/**
	 * 還沒刪的暫存檔（測試用）。
	 *
	 * @return string[]
	 */
	public static function held(): array {
		return array_map( 'strval', array_keys( self::$held ) );
	}
}
