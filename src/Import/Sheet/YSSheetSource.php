<?php
/**
 * 讀試算表：檔案從哪裡來——媒體庫的附件，或網址（走 YSMediaUploader::fetch 的安全下載）。
 *
 * 內容整份讀進來：檔案雜湊與解析用的是同一份，中途換檔也不會對不起來。
 *
 * @package YangSheep\MCP\Import\Sheet
 */

namespace YangSheep\MCP\Import\Sheet;

use YangSheep\MCP\Tools\Core\YSMediaUploader;

defined( 'ABSPATH' ) || exit;

final class YSSheetSource {

	/** 檔案大小上限。 */
	public const MAX_BYTES = 20971520;

	/** 收的副檔名。 */
	private const TYPES = [ 'xlsx', 'csv', 'txt', 'tsv' ];

	/** 是試算表、但要另存的副檔名。 */
	private const SAVE_AS = [ 'xls', 'xlsm', 'xlsb', 'xltx', 'ods', 'numbers' ];

	/**
	 * 讀來源檔。
	 *
	 * @param array<string, mixed> $input attachment_id 或 url。
	 * @return array{raw: string, ext: string}|\WP_Error ext：副檔名（網址看不出來時是空字串）。
	 */
	public static function read( array $input ) {
		$att = (int) ( $input['attachment_id'] ?? 0 );
		$url = is_string( $input['url'] ?? null ) ? trim( (string) $input['url'] ) : '';
		if ( ( $att > 0 ) === ( '' !== $url ) ) {
			return new \WP_Error( 'ys_mcp_import_source', '要給 attachment_id（媒體庫裡的 .xlsx 或 CSV）或 url（檔案網址）其中一個。' );
		}
		if ( $att > 0 ) {
			if ( 'attachment' !== get_post_type( $att ) ) {
				return new \WP_Error( 'ys_mcp_import_source', "媒體庫沒有附件 #{$att}。" );
			}
			if ( ! current_user_can( 'edit_post', $att ) ) {
				return new \WP_Error( 'ys_mcp_import_source', "綁定的 WordPress 帳號沒有權限讀附件 #{$att}。" );
			}
			$file = (string) get_attached_file( $att );
			$ext  = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
			if ( in_array( $ext, self::SAVE_AS, true ) ) {
				return new \WP_Error( 'ys_mcp_import_source', "附件 #{$att} 是 .{$ext}，這個格式不能直接讀。請用 Excel 或 Google 試算表打開，另存成 .xlsx 或 CSV（UTF-8）再放進媒體庫。" );
			}
			if ( ! in_array( $ext, self::TYPES, true ) ) {
				return new \WP_Error( 'ys_mcp_import_source', "附件 #{$att} 不是試算表（副檔名要是 .xlsx、.csv、.txt 或 .tsv）。" );
			}
			if ( ! is_readable( $file ) ) {
				return new \WP_Error( 'ys_mcp_import_source', "附件 #{$att} 的檔案讀不到。" );
			}
			$raw = self::content( $file );
		} else {
			if ( ! preg_match( '#^https?://#i', $url ) || strlen( $url ) > 2048 ) {
				return new \WP_Error( 'ys_mcp_import_source', 'url 要是 http 或 https 網址。' );
			}
			$got = YSMediaUploader::fetch( $url );
			if ( is_wp_error( $got ) ) {
				return $got;
			}
			$ext = strtolower( (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			$raw = self::content( $got['path'] );
			wp_delete_file( $got['path'] );
		}
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		if ( '' === $raw ) {
			return new \WP_Error( 'ys_mcp_import_empty', '檔案是空的。' );
		}
		return [
			'raw' => $raw,
			'ext' => $ext,
		];
	}

	/**
	 * 檔案內容（超過上限不讀）。
	 *
	 * @param string $path 位置。
	 * @return string|\WP_Error
	 */
	private static function content( string $path ) {
		if ( (int) filesize( $path ) > self::MAX_BYTES ) {
			return new \WP_Error( 'ys_mcp_import_too_large', '檔案超過 ' . size_format( self::MAX_BYTES ) . '，請分成幾個檔案。' );
		}
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
}
