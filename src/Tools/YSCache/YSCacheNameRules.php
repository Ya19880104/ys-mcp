<?php
/**
 * Cookie、參數、User-Agent 的寫法：一行寫了兩個的、YS CACHE 不收的字，在開核准單之前就說（純函式）
 *
 * YS CACHE 一行當成一個。「vip_, member_」「utm_*」它照存、不報錯，但比對時不用。只看這次多出來的行，原本就在的不擋。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

defined( 'ABSPATH' ) || exit;

final class YSCacheNameRules {

	/**
	 * 格子 => [ 不收的寫法, 該怎麼寫 ]。
	 *
	 * Cookie 名稱收的字跟 YS CACHE 送出快取的那一段一樣（中文它不看，帶著的訪客照樣拿到快取頁），另外擋逗號與分號：Cookie 名稱不會有，是兩個寫在一行。
	 * User-Agent 本來就有空白、逗號與 ;，只擋明顯是兩個寫在一行的。
	 */
	private const RULES = [
		'exclude_cookies' => [ '/^(?![\x21-\x7e]{1,128}$)|[,;=]/D', '一行只放一個 Cookie 名稱，只收英文、數字與半形符號，最多 128 個字，不能有空白、逗號、分號；等號與後面的值不用寫。請照瀏覽器開發者工具看到的 Cookie 名稱填，中文多半是 %E6… 這種，填那個' ],
		'exclude_agents'  => [ '/[、；]/u', '一行只放一段識別文字，要寫兩個請分成兩行' ],
	];

	/** 兩格參數 => [ 不收的寫法, 該怎麼寫 ]。收的字跟 YS CACHE 自己的檢查一樣，兩格不同。 */
	private const PARAMS = [
		'ignore_params'      => [ '/^(?![a-zA-Z0-9_.\-\[\]]{1,64}$)/D', '一行只放一個參數名稱，只收英文、數字、_ . - [ ]，最多 64 個字。不支援萬用字元 *，要一個一個寫；utm_ 開頭的 YS CACHE 本來就會忽略，不用寫' ],
		'cache_query_params' => [ '/^(?![a-z0-9_-]{1,64}$)/D', '一行只放一個參數名稱，只收小寫英文、數字、_ -，最多 64 個字。不支援萬用字元 *，要一個一個寫' ],
	];

	/** 從網址抄來的一個參數，前面多了 ?、& 或後面帶著值；第一組是名稱。 */
	private const FROM_URL = '/^[?&]?([^?&=]+)(?:=[^&]*)?$/D';

	/**
	 * 這一格多出來的行哪裡不對；沒問題、或不是這幾格回空字串。
	 *
	 * @param string $name  名稱。
	 * @param string $value 整理好的新值。
	 * @param string $now   現值。
	 */
	public static function problem( string $name, string $value, string $now ): string {
		[ $wrong, $how ] = self::RULES[ $name ] ?? self::PARAMS[ $name ] ?? [ '', '' ];
		if ( '' === $wrong ) {
			return '';
		}
		$say = [];
		foreach ( preg_grep( $wrong, array_diff( YSCacheInput::numbered( $value ), YSCacheInput::lines( $now ) ) ) as $at => $line ) {
			$right = isset( self::PARAMS[ $name ] ) && 1 === preg_match( self::FROM_URL, $line, $hit ) && 1 !== preg_match( $wrong, $hit[1] );
			$say[] = "第 {$at} 行（{$line}）" . ( $right ? "請寫成 {$hit[1]}" : '' );
		}
		return [] === $say ? '' : implode( '、', array_slice( $say, 0, 5 ) ) . '：' . $how . '。';
	}
}
