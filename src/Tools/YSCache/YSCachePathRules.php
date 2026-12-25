<?php
/**
 * 路徑的寫法：比對不到任何頁面的行，在開核准單之前就說，有把握的給正確寫法（純函式）
 *
 * YS CACHE 拿整條規則跟網址的路徑比（/members/profile/），除了 * 以外的字都當成網址裡真的有那個字。寫成 members/*、
 * https://…/members/*、/members/*?tab=1、正規式，或兩條寫在同一行，它都照存、不報錯，但一頁都對不到，頁面還是會被快取。
 * 只看這次多出來的行，原本就在的不擋。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

defined( 'ABSPATH' ) || exit;

final class YSCachePathRules {

	/** 用同一套寫法的格子 => 路徑後面有沒有秒數。 */
	private const FIELDS = [
		'exclude_paths'    => false,
		'public_cf7_paths' => false,
		'ttl_paths'        => true,
	];

	/**
	 * 隔開兩條路徑的寫法，後面要是另一條路徑才算。拆錯會教人排除別的頁面，甚至首頁，所以寧可不教。
	 *
	 * 中文標題的網址裡會有「、」「，」「；」，也會以它們結尾（/關於我們，/子頁/），前面是 / 或 * 才算隔開。
	 */
	private const SPLIT = '~(?<=[/*])\s*[、；，]\s*(?=/.|\*|https?:)|\s*[;|,]\s*(?=/.|\*|https?:)|\s+(?=/.|\*|https?:)~iu';

	/**
	 * 對不到頁面的寫法 => 原因。+ ( ) ' 是網址裡合法的字，YS CACHE 也照字面比，不在這裡。
	 *
	 * 標題裡的全形「／」「＊」WordPress 會留在網址裡（/上衣／外套/），只有明顯當成 / 與 * 用的才算：開頭的「／」、* 前面的「／」、單獨一段的「＊」。
	 */
	private const WRONG = [
		'~^(?![/*])~'                                              => '開頭要是 / 或 *',
		'~://|^//~'                                                => '只寫路徑，不要有網域，開頭只能有一個 /',
		'~[?#]~'                                                   => '這一格只看路徑，? 後面的不比對，也不要寫 #',
		'~[\s,]|(?<=[/*])[、;；|，]|[、;；|，](?:/.|\*|https?:|$)~iu' => '一行只放一條路徑，不能有空白、逗號，也不能用頓號、分號隔開',
		'~^／|/＊(?=/|$)|／[*＊]~u'                                  => '* 與 / 要用半形的',
		'~[\\\\^$"\[\]{}|]|\(\.[*+]\)|/\.\*|\.\+~'                  => '這裡不是正規式，只有 * 代表任意文字',
	];

	/**
	 * 這一格多出來的行哪裡不對；沒問題、或不是路徑的格子回空字串。
	 *
	 * @param string $name  名稱。
	 * @param string $value 整理好的新值。
	 * @param string $now   現值。
	 */
	public static function problem( string $name, string $value, string $now ): string {
		if ( ! isset( self::FIELDS[ $name ] ) ) {
			return '';
		}
		$say = [];
		foreach ( array_diff( YSCacheInput::numbered( $value ), YSCacheInput::lines( $now ) ) as $at => $line ) {
			$after = '';
			$path  = $line;
			if ( self::FIELDS[ $name ] ) {
				if ( 1 !== preg_match( '/^(.*\S)\s+(\d+)$/Du', $line, $hit ) ) {
					continue; // 沒有秒數：由 YS CACHE 自己的檢查說。
				}
				$path  = $hit[1];
				$after = ' ' . $hit[2];
			}
			$why = self::wrong( $path );
			if ( [] !== $why ) {
				$say[] = "第 {$at} 行（{$line}）" . implode( '；', $why ) . self::advice( $path, $after ) . '。';
			}
		}
		return [] === $say ? '' : '有比對不到任何頁面的寫法：' . implode( '', array_slice( $say, 0, 5 ) );
	}

	/**
	 * 一條路徑為什麼對不到頁面；沒問題回空陣列。
	 *
	 * @param string $path 路徑。
	 * @return string[]
	 */
	private static function wrong( string $path ): array {
		return array_values( array_filter( self::WRONG, static fn( string $pattern ): bool => 0 !== preg_match( $pattern, $path ), ARRAY_FILTER_USE_KEY ) );
	}

	/**
	 * 該怎麼改；算不出一定對得到的寫法時不教，有全形標點的請使用者貼編碼過的網址（那樣一定分得出來）。
	 *
	 * @param string $path  路徑（不含秒數）。
	 * @param string $after 秒數（前面帶一格空白）；沒有是空字串。
	 */
	private static function advice( string $path, string $after ): string {
		$right = array_map( [ self::class, 'right' ], (array) preg_split( self::SPLIT, $path, -1, PREG_SPLIT_NO_EMPTY ) );
		if ( [] === $right || in_array( '', $right, true ) ) {
			return 1 === preg_match( '/[、；，／＊]/u', $path ) ? '；標題裡本來就有這種標點的，請貼網址列複製出來、編碼過的網址' : '';
		}
		return 1 === count( $right ) ? '，請寫成 ' . $right[0] . $after : '，請分成 ' . count( $right ) . ' 行：' . YSCacheInput::quoted( array_map( static fn( string $one ): string => $one . $after, $right ), count( $right ) );
	}

	/**
	 * 一條路徑的正確寫法：當成 / 與 * 用的全形換半形，拿掉網域、? 與 # 後面的，正規式的 (.*) 換成 *，補上開頭的 /。
	 *
	 * 算出來的再照同一套檢查一次：還是對不到、會符合整站、只剩首頁，看不出是不是兩條、或看不出全形的「／」「＊」是不是標題裡的，回空字串。
	 *
	 * @param string $path 路徑或網址。
	 */
	private static function right( string $path ): string {
		$right = (string) preg_replace(
			[ '~^／|／(?=[*＊])~u', '~(?<![^/])＊(?=/|$)~u', '~^(?:[a-z][a-z0-9+.-]*:)//[^/?#]*|^//[^/?#]*\.[^/?#]*~i', '~[?#].*$~s', '~\(\.[*+]\)|(?<=/)\.[*+]~', '~^(?=[\p{L}\p{N}%_.\~-])~u' ],
			[ '/', '*', '', '', '*', '/' ],
			$path
		);
		$home  = '/' === $right && false !== strpbrk( $path, '?#' );
		return [] !== self::wrong( $right ) || $home || 1 === preg_match( '~^[/*]*\*[/*]*$|[、;；，／＊]~u', $right ) ? '' : $right;
	}
}
