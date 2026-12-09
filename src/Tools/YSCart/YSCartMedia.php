<?php
/**
 * 商品圖片：媒體庫 ID 或圖片網址 → 本站媒體庫的圖片網址（YS CART 的商品圖存網址字串）
 *
 * 網址會下載進媒體庫（不直接外連別人的圖）。v0.2 int2 起一律走核心的媒體上傳（YSMediaUploader::from_url），
 * 和 media-sideload 同一套規則：
 * - SSRF：只收 http／https、埠 80／443；主機解析出的每個位址都要是公開位址；cURL 用 CURLOPT_RESOLVE 鎖在檢查過的位址，
 *   下載後再核對實際連線位址（DNS rebinding）；轉址最多 3 次、每一跳重新檢查；不是 cURL 或走代理就不下載。
 * - 類型與大小：網站允許的類型、依檔案內容判斷、拒收網頁與程式類與含 PHP 標記的檔案；SVG 預設拒收（設定打開時先淨化）；
 *   大小上限＝設定 media_max_mb 與伺服器上傳上限取小的。商品圖另外要求是圖片（require_image）。
 * - 要 upload_files 權限。本站媒體庫的網址直接沿用，不重下載。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Tools\Core\YSMediaUploader;

defined( 'ABSPATH' ) || exit;

final class YSCartMedia {

	/**
	 * 圖片輸入（{attachment_id} 或 {url}，或直接給整數／字串）→ 本站圖片網址。
	 *
	 * @param mixed  $input 輸入。
	 * @param string $label 欄位名（訊息用）。
	 * @return array{url:string, attachment_id:int, sideloaded:bool}|\WP_Error
	 */
	public static function resolve( $input, string $label ) {
		if ( is_int( $input ) || ( is_string( $input ) && ctype_digit( $input ) ) ) {
			$input = [ 'attachment_id' => (int) $input ];
		} elseif ( is_string( $input ) ) {
			$input = [ 'url' => $input ];
		}
		if ( ! is_array( $input ) ) {
			return new \WP_Error( 'ys_mcp_yscart_image', "{$label}要給 attachment_id（媒體庫 ID）或 url（圖片網址）。" );
		}
		if ( ! empty( $input['attachment_id'] ) ) {
			$id = (int) $input['attachment_id'];
			if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) {
				return new \WP_Error( 'ys_mcp_yscart_image', "{$label}：媒體庫 #{$id} 不是圖片。" );
			}
			if ( ! current_user_can( 'edit_post', $id ) && ! current_user_can( 'upload_files' ) ) {
				return new \WP_Error( 'ys_mcp_forbidden', "{$label}：綁定的帳號不能使用媒體庫 #{$id}。" );
			}
			$url = (string) wp_get_attachment_url( $id );
			return '' === $url ? new \WP_Error( 'ys_mcp_yscart_image', "{$label}：媒體庫 #{$id} 沒有網址。" ) : [
				'url'           => $url,
				'attachment_id' => $id,
				'sideloaded'    => false,
			];
		}
		$url = trim( (string) ( $input['url'] ?? '' ) );
		if ( '' === $url ) {
			return new \WP_Error( 'ys_mcp_yscart_image', "{$label}要給 attachment_id 或 url。" );
		}
		$own = attachment_url_to_postid( $url );
		if ( $own > 0 && wp_attachment_is_image( $own ) ) {
			return [
				'url'           => (string) wp_get_attachment_url( $own ),
				'attachment_id' => $own,
				'sideloaded'    => false,
			];
		}
		return self::sideload( $url, $label );
	}

	/**
	 * 1.4.0：核准前的圖片輸入檢查（只讀，不下載）：媒體庫 ID 要是圖片、帳號用得到；網址要是 http(s)、
	 * 本站的媒體網址直接認，外部網址要有上傳權限（真正下載在執行時，SSRF 規則照 resolve()）。
	 *
	 * @param mixed  $input 輸入（同 resolve()）。
	 * @param string $label 欄位名（訊息用）。
	 */
	public static function precheck( $input, string $label ): ?\WP_Error {
		if ( is_int( $input ) || ( is_string( $input ) && ctype_digit( $input ) ) ) {
			$input = [ 'attachment_id' => (int) $input ];
		} elseif ( is_string( $input ) ) {
			$input = [ 'url' => $input ];
		}
		if ( ! is_array( $input ) ) {
			return new \WP_Error( 'ys_mcp_yscart_image', "{$label}要給 attachment_id（媒體庫 ID）或 url（圖片網址）。" );
		}
		if ( ! empty( $input['attachment_id'] ) ) {
			$id = (int) $input['attachment_id'];
			if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) {
				return new \WP_Error( 'ys_mcp_yscart_image', "{$label}：媒體庫 #{$id} 不是圖片。" );
			}
			return current_user_can( 'edit_post', $id ) || current_user_can( 'upload_files' ) ? null : new \WP_Error( 'ys_mcp_forbidden', "{$label}：綁定的帳號不能使用媒體庫 #{$id}。" );
		}
		$url = trim( (string) ( $input['url'] ?? '' ) );
		if ( '' === $url ) {
			return new \WP_Error( 'ys_mcp_yscart_image', "{$label}要給 attachment_id 或 url。" );
		}
		// 這裡不查 DNS、不連線（核准前只讀）；內網與保留位址在執行時下載那一步擋。
		if ( ! in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), [ 'http', 'https' ], true ) || '' === (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return new \WP_Error( 'ys_mcp_yscart_image', "{$label}：網址要是公開的 http(s) 圖片網址。" );
		}
		$own = attachment_url_to_postid( $url );
		if ( $own > 0 && wp_attachment_is_image( $own ) ) {
			return null;
		}
		return current_user_can( 'upload_files' ) ? null : new \WP_Error( 'ys_mcp_forbidden', "{$label}：綁定的帳號沒有上傳檔案的權限（upload_files），不能從網址下載圖片；請改給媒體庫 ID。" );
	}

	/**
	 * 1.4.0：這個圖片輸入在執行時要不要從外部網址下載（媒體庫 ID、本站的媒體網址不用）。
	 * 批次上架在每張要下載的圖片之前看時間預算，用這個判斷。
	 *
	 * @param mixed $input 輸入（同 resolve()）。
	 */
	public static function needs_download( $input ): bool {
		if ( is_int( $input ) || ( is_string( $input ) && ctype_digit( $input ) ) ) {
			return false;
		}
		if ( is_string( $input ) ) {
			$input = [ 'url' => $input ];
		}
		if ( ! is_array( $input ) || ! empty( $input['attachment_id'] ) ) {
			return false;
		}
		$url = trim( (string) ( $input['url'] ?? '' ) );
		if ( '' === $url ) {
			return false;
		}
		$own = attachment_url_to_postid( $url );
		return ! ( $own > 0 && wp_attachment_is_image( $own ) );
	}

	/**
	 * 下載進媒體庫（核心 YSMediaUploader；只收圖片）。
	 *
	 * @param string $url   網址。
	 * @param string $label 欄位名。
	 * @return array{url:string, attachment_id:int, sideloaded:bool}|\WP_Error
	 */
	private static function sideload( string $url, string $label ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new \WP_Error( 'ys_mcp_forbidden', "{$label}：綁定的帳號沒有上傳檔案的權限（upload_files），不能從網址下載圖片；請改給媒體庫 ID。" );
		}
		$result = YSMediaUploader::from_url( $url, '', [ 'require_image' => true ] );
		if ( is_wp_error( $result ) ) {
			// 保留核心的錯誤碼（SSRF、類型、大小），訊息前面加上是哪個欄位。
			return new \WP_Error( $result->get_error_code(), "{$label}：" . $result->get_error_message() );
		}
		$id = (int) ( $result['id'] ?? 0 );
		if ( $id <= 0 || ! wp_attachment_is_image( $id ) ) {
			if ( $id > 0 ) {
				wp_delete_attachment( $id, true );
			}
			return new \WP_Error( 'ys_mcp_not_image', "{$label}：下載的檔案不是 WordPress 認得的圖片。" );
		}
		return [
			'url'           => (string) wp_get_attachment_url( $id ),
			'attachment_id' => $id,
			'sideloaded'    => true,
		];
	}
}
