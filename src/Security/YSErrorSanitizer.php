<?php
/**
 * 錯誤訊息清理：回給 AI 客戶端的訊息不外洩檔案路徑與 SQL。
 *
 * @package YangSheep\MCP\Security
 */

namespace YangSheep\MCP\Security;

use YangSheep\MCP\Approvals\YSApprovalPreview;

defined( 'ABSPATH' ) || exit;

final class YSErrorSanitizer {

	/** 回傳訊息最長幾個字元。 */
	private const MAX_LENGTH = 500;

	/** 看起來是資料庫錯誤時改回這句。 */
	public const DB_MESSAGE = '資料庫發生錯誤，詳細內容不回傳給 AI 客戶端。';

	/**
	 * 清理一段錯誤訊息。
	 *
	 * @param string $message 原始訊息。
	 * @param int|null $max     最長幾個字元；不給＝中文 500，英文、日文放寬（1.8.0）。
	 */
	public static function clean( string $message, ?int $max = null ): string {
		$max ??= YSApprovalPreview::room( self::MAX_LENGTH );
		// 1.4.0：短代碼錯誤教 AI 照字面寫 &#x5B;（十進位 &#91; 不算），方括號的數字實體照原文回，不換回 [ ]，
		// 不然 AI 照提示重送又會被擋。其他實體照舊先換回再清。
		$keep    = [];
		$message = (string) preg_replace_callback(
			'/&#(?:[xX]0*5[bBdD]|0*9[13]);/',
			static function ( array $m ) use ( &$keep ): string {
				$keep[] = $m[0];
				return "\u{E000}" . ( count( $keep ) - 1 ) . "\u{E001}";
			},
			$message
		);
		$message = wp_strip_all_tags( html_entity_decode( $message, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$message = (string) preg_replace_callback(
			'/\x{E000}(\d+)\x{E001}/u',
			static function ( array $m ) use ( $keep ): string {
				return $keep[ (int) $m[1] ] ?? '';
			},
			$message
		);

		if ( preg_match( '/(SQL syntax|database error|SQLSTATE|mysqli|PDOException|wpdb|Duplicate entry|Unknown column|Table \S+ doesn\'t exist|SELECT\s.+\sFROM\s|INSERT\s+INTO|UPDATE\s+\S+\s+SET|DELETE\s+FROM)/i', $message ) ) {
			return self::DB_MESSAGE;
		}

		// 先把站台已知的目錄換掉（Windows 反斜線也算）。
		$roots = [];
		foreach ( [ 'WP_PLUGIN_DIR', 'WP_CONTENT_DIR', 'ABSPATH' ] as $const ) {
			if ( defined( $const ) ) {
				$dir = rtrim( str_replace( '\\', '/', (string) constant( $const ) ), '/' );
				if ( '' !== $dir ) {
					$roots[] = $dir;
				}
			}
		}
		$message = str_replace( '\\', '/', $message );
		foreach ( $roots as $dir ) {
			$message = str_replace( $dir, '[site]', $message );
		}

		// 其他看起來像絕對路徑的片段。
		$message = (string) preg_replace( '#(?:[A-Za-z]:)?/(?:var|home|srv|usr|opt|tmp|www|data|mnt|Users|private)/[^\s\'"<>,;)]+#', '[path]', $message );
		$message = (string) preg_replace( '#\[site\][^\s\'"<>,;)]*#', '[site]', $message );
		$message = trim( (string) preg_replace( '/\s+/', ' ', $message ) );

		if ( '' === $message ) {
			$message = '工具執行失敗。';
		}
		if ( function_exists( 'mb_substr' ) && mb_strlen( $message ) > $max ) {
			$message = mb_substr( $message, 0, $max ) . '…';
		}
		return $message;
	}

	/**
	 * 工具裡接到的例外 → 回給 AI 的錯誤：例外的類別、原始訊息與發生位置只寫進伺服器的 error_log，
	 * 回給 AI 的是呼叫端給的固定文字。例外原文常帶表名、SQL、路徑或資料內容（顧客 Email 這類），clean() 只能擋掉其中幾種，
	 * 所以一律不回。
	 *
	 * @param string     $code    錯誤代碼。
	 * @param string     $text    回給 AI 的固定文字。
	 * @param string     $context 寫進 error_log 的位置說明（例：yscart 報表）。
	 * @param \Throwable $e       例外。
	 */
	public static function from_exception( string $code, string $text, string $context, \Throwable $e ): \WP_Error {
		error_log( 'YS MCP：' . $context . ' 例外 ' . get_class( $e ) . '：' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return new \WP_Error( $code, $text );
	}
}
