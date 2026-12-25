<?php
/**
 * 設定值的安全檢查（1.5.0 從 YSCartSettingsTools 搬出來）：白牌的 Logo 與頁尾文字、圖片欄位、進階介面的切換權
 *
 * 選項、範圍、長度這些限制照後台表單（YSCartFieldLimits）；這裡只管表單上看不出來的：
 * 白牌的 Logo 與頁尾文字會出現在每一頁後台，外部網址等於讓第三方知道誰、什麼時候開了後台；
 * 圖片欄位填到不是圖片的檔案時，YS CART 會存成 0，原本的圖片就不見了。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSettingsGuard {

	/** 頁尾文字不收的寫法：會讓每一頁後台自動向外部載入東西的標籤與屬性（YS CART 用 wp_kses_post 過濾，圖片與行內樣式會留下來）。 */
	private const AUTOLOAD = '/<\s*(img|iframe|frame|video|audio|source|track|picture|object|embed|link|svg|script|style|meta|base|form|input)\b|\b(src|srcset|background|poster|data)\s*=|\burl\s*\(|@import/i';

	/**
	 * 這個值可不可以存；可以回 null。
	 *
	 * @param string   $key   區塊代碼。
	 * @param string   $name  欄位名。
	 * @param mixed    $value 新值。
	 * @param string[] $hosts 本站的主機名稱。
	 */
	public static function error( string $key, string $name, $value, array $hosts ): ?string {
		if ( in_array( $name, (array) ( ( (array) YSCartSettingsMap::rule( $key ) )['images'] ?? [] ), true ) ) {
			return self::image_error( YSCartForm::scalar( is_array( $value ) ? '' : $value ) );
		}
		if ( 'whitelabel' !== $key || ! in_array( $name, [ 'logo_url', 'footer_text' ], true ) ) {
			return null;
		}
		if ( ! is_string( $value ) ) {
			return "「{$name}」要是一段文字（不收陣列、數字或 null）。";
		}
		return 'logo_url' === $name ? self::logo_error( $value, $hosts ) : self::footer_error( $value );
	}

	/**
	 * 圖片欄位：0（或空白）＝不放；其他要是媒體庫裡的圖片。
	 *
	 * @param string $id 媒體庫編號。
	 */
	private static function image_error( string $id ): ?string {
		$id = trim( $id );
		if ( '' === $id || '0' === $id ) {
			return null;
		}
		return ctype_digit( $id ) && wp_attachment_is_image( (int) $id ) ? null : "媒體庫沒有編號「{$id}」的圖片。請先用 media-list 找，或用 media-sideload、media-upload 上傳，再填它的編號；不放圖片填 0。";
	}

	/**
	 * 白牌 Logo 網址：只收本站網址或清空，照 YS CART 實際存的值檢查。
	 * YS CART 存檔是 trim() 後 esc_url_raw( …, [http, https] )，esc_url_raw 會刪掉 tab、換行、引號、角括號、反斜線與控制字元，
	 * 刪完 /\t/外站 就變成 //外站。所以先拒絕這些字元（含空白），再要求 esc_url_raw() 的結果和原值完全相同，最後才核是不是本站。
	 *
	 * @param string   $url   網址（原值，不 trim）。
	 * @param string[] $hosts 本站主機名稱（hosts()）。
	 */
	private static function logo_error( string $url, array $hosts ): ?string {
		if ( '' === $url ) {
			return null;
		}
		if ( 1 === preg_match( '/[\x00-\x20\x7f"\'<>\\\\^`{|}]/', $url ) || esc_url_raw( $url, [ 'http', 'https' ] ) !== $url ) {
			return '後台 Logo 網址有 YS CART 存檔時會刪掉或改掉的字元，存進去會變成別的網址。請給完整、乾淨的本站網址（例如媒體庫圖片的網址）。';
		}
		if ( 1 === preg_match( '#^/(?![/\\\\])#', $url ) ) {
			return null;
		}
		$parts = (array) parse_url( $url );
		$ours  = in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) && in_array( self::host( $url ), array_diff( array_map( 'strtolower', $hosts ), [ '' ] ), true ) && ! isset( $parts['user'] );
		return $ours ? null : '後台 Logo 只收本站的網址（例如媒體庫的圖片）或清空：Logo 會出現在每一頁後台，外部網址會讓別人知道誰、什麼時候開了後台。';
	}

	/**
	 * 白牌頁尾文字：YS CART 存的是 wp_kses_post() 的結果，kses 第一步會刪掉控制字元，刪完 <i\x01mg 就變回 <img。
	 * 所以先拒絕控制字元（換行、tab 照收），原值與 kses 之後的結果都不能有會自動向外部載入東西的寫法。
	 *
	 * @param string $text 頁尾文字（原值）。
	 */
	private static function footer_error( string $text ): ?string {
		if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text ) ) {
			return '後台頁尾文字有看不見的控制字元，YS CART 存檔時會刪掉，結果會跟核准時看到的不同，所以不收。換行與 tab 可以。';
		}
		if ( 1 === preg_match( self::AUTOLOAD, $text ) || 1 === preg_match( self::AUTOLOAD, (string) wp_kses_post( $text ) ) ) {
			return '後台頁尾文字會出現在每一頁後台，圖片、影片、內嵌頁面、行內樣式等會自動向外部載入東西的寫法不收；文字與連結可以。';
		}
		return null;
	}

	/**
	 * 進階介面「誰能切換 WordPress 原生介面」設成只有自己時，整頁不能經 MCP 存（純函式）；可以存回 null。
	 * YS CART 每次存這頁都把那位管理員改成按儲存的帳號，經 MCP 存等於把切換權交給 YS MCP 的綁定帳號。
	 *
	 * @param string $scope 目前的 admin_shell_wp_chrome_toggle_scope。
	 */
	public static function toggle_scope_error( string $scope ): ?string {
		return 'self' === $scope ? '「進階介面」的「原生介面切換按鈕顯示對象」目前是「僅顯示給自己」；YS CART 存這頁時會把那個人改成按儲存的帳號，經 MCP 存就會變成 YS MCP 的帳號，所以現在不能經 MCP 存。請網站管理員到後台改。' : null;
	}

	/**
	 * 本站的主機名稱（埠號不是預設的才接在後面）。
	 *
	 * @return string[]
	 */
	public static function hosts(): array {
		return array_values( array_unique( array_filter( [ self::host( (string) home_url( '/' ) ), self::host( (string) site_url( '/' ) ) ] ) ) );
	}

	/**
	 * 網址的主機名稱（小寫）；埠號不是預設的才接在後面：cookie 不分埠號，同一台主機的別的埠號可能是別的服務（純函式）。
	 *
	 * @param string $url 網址。
	 */
	private static function host( string $url ): string {
		$parts = (array) parse_url( $url );
		$port  = (int) ( $parts['port'] ?? 0 );
		$usual = [
			'http'  => 80,
			'https' => 443,
		][ strtolower( (string) ( $parts['scheme'] ?? '' ) ) ] ?? 0;
		return strtolower( (string) ( $parts['host'] ?? '' ) ) . ( in_array( $port, [ 0, $usual ], true ) ? '' : ':' . $port );
	}
}
