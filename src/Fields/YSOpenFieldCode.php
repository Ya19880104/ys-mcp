<?php
/**
 * 欄位層：一個自訂欄位存的是不是程式碼（CSS、JavaScript、PHP；1.6.0）。
 *
 * 有些佈景主題和外掛讓管理員在文章旁邊填自訂 CSS、JavaScript，存在 meta，前台原樣印出來。開放給 AI 改，等於讓只能寫文章的帳號
 * 也能在網站上跑程式，所以這種欄位只能開只讀（YSOpenFieldRules::check()、YSOpenFieldList::normalize()、後台頁面都看這裡）。
 *
 * 看鍵名（is_name()）和現有的值（is_value()），任一個像就算。值的判斷寧可漏掉也不抓一般文字：HTML 內文、有大括號的句子都不算。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

defined( 'ABSPATH' ) || exit;

final class YSOpenFieldCode {

	/** 鍵名（YSOpenFieldRules::snake() 拆開之後）：css、js、php 這些字，或 custom_code、header_code 這種組合。單獨的 code 不算（post_code 是郵遞區號）。 */
	private const NAME = '/(?:^|_)(?:css|js|javascript|scripts?|php|(?:custom|header|footer|head|inline|extra)_codes?)(?:_|$)/';

	/** HTML 裡夾的程式碼。 */
	private const TAG = '/<(?:script|style)\b|<\?/i';

	/** 整段是 CSS：開頭是 @media {、@import "…"，或「選擇器 { 屬性: 」（選擇器不收引號，短代碼 [box css="…{…}"] 才不會中）。 */
	private const CSS = '/^(?:@(?:import|charset)\s+(?:url\(|["\'])|@(?:media|supports|font-face|keyframes|layer|container)\b[^{}]*\{|[.#:*a-z][\w\s.,#:*>+~()\[\]=-]*\{\s*-{0,2}[a-z][\w-]*\s*:)/i';

	/** 整段是 JavaScript 或 PHP：宣告變數、函式、對瀏覽器物件呼叫或指定（都要在一句的開頭）。 */
	private const SCRIPT = [
		'/(?:^|[;{}\n])\s*(?:var|let|const)\s+[\w$]+\s*[=;]/',
		'/\bfunction\s*[\w$]*\s*\([^)]*\)\s*\{/',
		'/(?:^|[;{}(\n])\s*(?:console|document|window|navigator|location|localStorage|sessionStorage|dataLayer|jQuery|\$)(?:\.[\w$]+)+(?:\(|\s*=[^=])/',
		'/(?:^|[;{}(\n])\s*(?:fetch|eval|alert|setTimeout|setInterval|gtag|fbq|add_action|add_filter|jQuery|\$)\(\s*["\'`(\w]/',
	];

	/**
	 * 鍵名是不是放程式碼的。
	 */
	public static function is_name( string $key ): bool {
		return 1 === preg_match( self::NAME, YSOpenFieldRules::snake( $key ) );
	}

	/**
	 * 值是不是程式碼（掃描只拿開頭一段，看得到的部分像就算）。
	 */
	public static function is_value( string $value ): bool {
		if ( 1 === preg_match( self::TAG, $value ) ) {
			return true;
		}
		$text = ltrim( (string) preg_replace( '#^(?:\s*/\*.*?\*/)+#s', '', $value ) );
		if ( '' === $text || '<' === $text[0] ) {
			return false; // HTML 內文裡提到程式不算。
		}
		return 1 === preg_match( self::CSS, $text ) || [] !== array_filter( self::SCRIPT, static fn( string $pattern ): bool => 1 === preg_match( $pattern, $text ) );
	}
}
