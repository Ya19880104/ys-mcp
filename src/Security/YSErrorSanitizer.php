<?php
/**
 * 錯誤訊息清理：回給 AI 客戶端的訊息不外洩檔案路徑與 SQL。
 *
 * @package YangSheep\MCP\Security
 */

namespace YangSheep\MCP\Security;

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
	 */
	public static function clean( string $message ): string {
		$message = wp_strip_all_tags( html_entity_decode( $message, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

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
		if ( function_exists( 'mb_substr' ) && mb_strlen( $message ) > self::MAX_LENGTH ) {
			$message = mb_substr( $message, 0, self::MAX_LENGTH ) . '…';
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
