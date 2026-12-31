<?php
/**
 * 匯入用的圖片下載：從網址下載圖片進媒體庫。
 *
 * 網路那段一律走 YSMediaUploader::fetch()（只收 http／https、埠 80／443、DNS 解析的每個位址都不能是內網與保留位址、
 * 轉址手動跟最多 3 次且每一跳重新檢查、cURL 釘住剛檢查過的位址並在下載後核對實際連線位址、串流寫暫存檔並限制大小）。
 * 下載後只收 jpeg／png／webp／gif（看檔案內容，不信 Content-Type）、單邊 12000、總共 4000 萬像素內（sideload 前檢查，拒收不留附件），
 * 再交給 YSMediaUploader::sideload()（require_image：類型、副檔名、PHP 標記檢查）建附件。
 * 同網址下載過（附件 meta 記來源網址雜湊）就直接重用，不重抓；本站媒體庫的網址就用那個附件（1.4.9）。
 * 錯誤訊息不回顯對方伺服器的內容。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

use YangSheep\MCP\Tools\Core\YSMediaUploader;

defined( 'ABSPATH' ) || exit;

final class YSImportImageFetcher {

	/** 附件上記的來源網址雜湊與網址。 */
	public const META_HASH = '_ys_mcp_image_source_hash';
	public const META_URL  = '_ys_mcp_image_source_url';

	/** 單邊像素上限（filter ys_mcp_import_image_max_side）。 */
	public const MAX_SIDE = 12000;

	/** 總像素上限（filter ys_mcp_import_image_max_pixels）。 */
	public const MAX_PIXELS = 40000000;

	/** 收的格式 => 副檔名。 */
	public const MIMES = [
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
		'image/gif'  => 'gif',
	];

	/**
	 * 網址字面檢查（核准前驗證用，不查 DNS、不連線）：http／https、有主機、沒有帳密、埠 80／443、不超過 2048 字。
	 * 真正下載時 YSMediaUploader::fetch() 會再做完整的檢查。
	 *
	 * @param string $url 網址。
	 * @return true|\WP_Error
	 */
	public static function literal_ok( string $url ) {
		$url = trim( $url );
		if ( '' === $url || strlen( $url ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return new \WP_Error( 'ys_mcp_import_bad_image_url', __( '圖片網址不正確（空白、太長或有不能用的字元）。', 'ys-mcp' ) );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return new \WP_Error( 'ys_mcp_import_bad_image_url', __( '圖片網址不是完整的網址。', 'ys-mcp' ) );
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || empty( $parts['host'] ) ) {
			return new \WP_Error( 'ys_mcp_import_bad_image_url', __( '圖片網址要是 http:// 或 https:// 開頭的完整網址。', 'ys-mcp' ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new \WP_Error( 'ys_mcp_import_bad_image_url', __( '圖片網址不能帶帳號密碼。', 'ys-mcp' ) );
		}
		if ( isset( $parts['port'] ) && ! in_array( (int) $parts['port'], YSMediaUploader::ALLOWED_PORTS, true ) ) {
			return new \WP_Error( 'ys_mcp_import_bad_image_url', __( '圖片網址只能用標準埠（80、443）。', 'ys-mcp' ) );
		}
		return true;
	}

	/**
	 * 正規化網址（比對同一張圖用）：協定與主機小寫、拿掉 #，其他照原樣。
	 *
	 * @param string $url 網址。
	 */
	public static function normalize( string $url ): string {
		$url   = trim( $url );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $url;
		}
		$out = strtolower( (string) ( $parts['scheme'] ?? 'https' ) ) . '://' . strtolower( (string) $parts['host'] );
		if ( isset( $parts['port'] ) ) {
			$out .= ':' . (int) $parts['port'];
		}
		$out .= (string) ( $parts['path'] ?? '/' );
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$out .= '?' . $parts['query'];
		}
		return $out;
	}

	/**
	 * 網址雜湊。
	 *
	 * @param string $url 網址。
	 */
	public static function hash( string $url ): string {
		return sha1( self::normalize( $url ) );
	}

	/**
	 * 本站媒體庫裡這個網址的附件；不是本站媒體庫的網址、或對不到（例：縮圖的網址）回 0。唯讀（1.4.9）。
	 *
	 * @param string $url 網址。
	 */
	private static function own_attachment( string $url ): int {
		$bare = static fn( string $u ): string => (string) preg_replace( '#^https?://#i', '', $u );
		$base = $bare( (string) ( wp_get_upload_dir()['baseurl'] ?? '' ) );
		if ( '' === $base || 0 !== strpos( $bare( $url ), $base . '/' ) ) {
			return 0;
		}
		return (int) attachment_url_to_postid( $url );
	}

	/**
	 * 這個網址已經在媒體庫的附件（本站媒體庫的網址，或同網址下載過；還在、是圖片）；沒有回 0。唯讀。
	 *
	 * @param string $url 網址。
	 */
	public static function find_existing( string $url ): int {
		global $wpdb;
		$own = self::own_attachment( $url );
		if ( $own > 0 && wp_attachment_is_image( $own ) && current_user_can( 'read_post', $own ) ) {
			return $own;
		}
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND BINARY pm.meta_key = %s AND pm.meta_value = %s AND p.post_type = 'attachment' AND p.post_status = 'inherit' ORDER BY pm.post_id LIMIT 5",
				self::META_HASH,
				self::META_HASH,
				self::hash( $url )
			)
		);
		foreach ( (array) $ids as $id ) {
			// 帳號要能讀這個附件（私人文章底下的媒體不重用，審查 10）。
			if ( wp_attachment_is_image( (int) $id ) && current_user_can( 'read_post', (int) $id ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * 下載一張（或重用）。失敗回 WP_Error，data['retry'] 表示可以稍後重試（連線失敗、逾時、429、5xx）。
	 *
	 * @param string $url       網址。
	 * @param int    $parent_id 附加到哪個物件（商品或變體）。
	 * @param string $alt       替代文字。
	 * @param string $title     附件標題（空字串＝用檔名）。
	 * @return int|\WP_Error 附件 id。
	 */
	public static function fetch( string $url, int $parent_id, string $alt, string $title ) {
		$literal = self::literal_ok( $url );
		if ( is_wp_error( $literal ) ) {
			return self::fail( $literal->get_error_message(), false );
		}
		$reuse = self::find_existing( $url );
		if ( $reuse > 0 ) {
			// 別人先下載的附件：帳號能編輯它才補替代文字（審查 11）。
			if ( current_user_can( 'edit_post', $reuse ) ) {
				self::maybe_alt( $reuse, $alt );
			}
			return $reuse;
		}
		$got = YSMediaUploader::fetch( $url );
		if ( is_wp_error( $got ) ) {
			return self::fail( $got->get_error_message(), self::retryable( $got ) );
		}
		$tmp  = (string) $got['path'];
		$mime = function_exists( 'wp_get_image_mime' ) ? (string) wp_get_image_mime( $tmp ) : '';
		if ( ! isset( self::MIMES[ $mime ] ) ) {
			wp_delete_file( $tmp );
			return self::fail( '下載到的不是圖片（只收 jpeg／png／webp／gif）。', false );
		}
		// 尺寸：sideload 前檢查（產生縮圖時太大的圖會吃光記憶體）；拒收時暫存檔刪掉、不建附件。
		$size = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $tmp ) : false;
		$w    = is_array( $size ) ? (int) $size[0] : 0;
		$h    = is_array( $size ) ? (int) $size[1] : 0;
		if ( $w <= 0 || $h <= 0 ) {
			wp_delete_file( $tmp );
			return self::fail( '下載到的不是圖片（讀不到寬高）。', false );
		}
		$max_side   = max( 1, (int) apply_filters( 'ys_mcp_import_image_max_side', self::MAX_SIDE ) );
		$max_pixels = max( 1, (int) apply_filters( 'ys_mcp_import_image_max_pixels', self::MAX_PIXELS ) );
		if ( $w > $max_side || $h > $max_side || $w * $h > $max_pixels ) {
			wp_delete_file( $tmp );
			return self::fail( "圖片尺寸太大（{$w}×{$h}；上限單邊 {$max_side}、總共 " . number_format( $max_pixels ) . ' 像素）。', false );
		}
		$name   = self::file_name( (string) $got['url'], self::MIMES[ $mime ], $title );
		$result = YSMediaUploader::sideload(
			$tmp,
			$name,
			[
				'require_image' => true,
				'post_id'       => $parent_id,
				'title'         => $title,
				'alt'           => $alt,
			]
		);
		if ( is_wp_error( $result ) ) {
			return self::fail( '存進媒體庫失敗：' . wp_strip_all_tags( $result->get_error_message() ), false );
		}
		$id = (int) ( $result['id'] ?? 0 );
		if ( $id <= 0 ) {
			return self::fail( '存進媒體庫失敗（沒有拿到附件 id）。', false );
		}
		update_post_meta( $id, self::META_HASH, self::hash( $url ) );
		update_post_meta( $id, self::META_URL, esc_url_raw( $url ) );
		return $id;
	}

	/**
	 * 既有附件沒有替代文字時補上。
	 *
	 * @param int    $id  附件。
	 * @param string $alt 替代文字。
	 */
	public static function maybe_alt( int $id, string $alt ): void {
		$alt = sanitize_text_field( $alt );
		if ( '' !== $alt && '' === (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
		}
	}

	/**
	 * 下載失敗可不可以稍後重試：連不上、逾時、HTTP 429、5xx。
	 *
	 * @param \WP_Error $error 錯誤。
	 */
	private static function retryable( \WP_Error $error ): bool {
		if ( 'ys_mcp_fetch_failed' !== $error->get_error_code() ) {
			return false;
		}
		$message = $error->get_error_message();
		if ( preg_match( '/HTTP (\d{3})/', $message, $m ) ) {
			$code = (int) $m[1];
			return 429 === $code || $code >= 500;
		}
		return true; // 沒有狀態碼＝連線層的錯誤（連不上、逾時）。
	}

	/**
	 * 檔名：網址路徑最後一段（拿掉副檔名、清理），加上實際格式的副檔名。
	 * 最後一段不是圖片檔名（圖片主機的網址，例：…/public）而標題是英數時用標題，不然每張都叫同一個名字（1.4.9）。
	 *
	 * @param string $url   網址。
	 * @param string $ext   副檔名。
	 * @param string $title 附件標題。
	 */
	private static function file_name( string $url, string $ext, string $title = '' ): string {
		$last = rawurldecode( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		$base = sanitize_file_name( (string) pathinfo( $last, PATHINFO_FILENAME ) );
		if ( ! preg_match( '/\.(?:jpe?g|png|webp|gif|avif|bmp|tiff?)$/i', $last ) ) {
			$named = str_replace( '.', '-', sanitize_file_name( $title ) );
			$base  = preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $named ) ? $named : $base;
		}
		$base = substr( '' !== $base ? $base : 'image', 0, 80 );
		return $base . '.' . $ext;
	}

	/**
	 * 失敗。
	 *
	 * @param string $message 原因。
	 * @param bool   $retry   可以稍後重試。
	 */
	private static function fail( string $message, bool $retry ): \WP_Error {
		return new \WP_Error( 'ys_mcp_import_image_failed', $message, [ 'retry' => $retry ] );
	}
}
