<?php
/**
 * 商品的簡短描述：走後台商品表單存檔時，HTML（粗體、清單、連結）與網址裡的 %xx 不能不見。
 *
 * YS CART 的商品表單把簡短描述當純文字存：有的版本不管有沒有改都把 HTML 拿掉，有的版本沒改就照留、有改一樣拿掉；
 * YS CART 自己的 CSV 匯入則會留著 HTML。這裡不看版本號，只看存完的內容：
 * - 這次沒有要改簡短描述，存完卻變了 → 寫回存檔前的原文；
 * - 這次要改，而且新的內容有 HTML → 寫成 YS CART 匯入那一套過濾後的內容（各版本結果一樣）；
 * - 這次要改，新的內容是純文字 → 有的版本會拿掉網址裡的 %xx（中文、空白），網址就打不開；存的少了字就補寫。
 * 寫完再讀一次核對；寫不回去就回說明，呼叫端不能當成功。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartShortDescription {

	/** 表單與資料表的欄位名。 */
	public const FIELD = 'short_description';

	/**
	 * 存檔之後呼叫：簡短描述的 HTML、網址裡的 %xx 不見了就寫回去。
	 *
	 * @param int                  $id     商品 ID。
	 * @param object|null          $before 存檔前的商品（新增 null）。
	 * @param array<string, mixed> $sent   這次送出的表單欄位。
	 * @return string 空字串＝沒事或已經寫回；其他＝沒有寫回的說明。
	 */
	public static function keep( int $id, ?object $before, array $sent ): string {
		$asked = is_scalar( $sent[ self::FIELD ] ?? null );
		if ( ! $asked && null === $before ) {
			return '';
		}
		$want = $asked ? self::want( (string) $sent[ self::FIELD ] ) : (string) ( $before->{self::FIELD} ?? '' );
		$now = YSCartProductTools::fresh_product( $id );
		if ( null === $now ) {
			return '存檔後讀不到商品 #' . $id . '，沒有核對簡短描述。請用 yscart-product-get 看簡短描述的格式還在不在。';
		}
		$stored = (string) ( $now->{self::FIELD} ?? '' );
		if ( $stored === $want || ( $asked && self::same( (string) $sent[ self::FIELD ], $stored ) ) ) {
			return '';
		}
		if ( self::words( $stored ) !== self::words( $want ) ) {
			// 不只是格式不見，字也不一樣：這次要改的由呼叫端的讀回比對說明；沒有要改的是別人同時在改，不能蓋掉。
			if ( $asked ) {
				return '';
			}
			self::keep_copy( $id, $want, '在存檔的時候變成別的內容，這是存檔前的' );
			return '簡短描述在存檔的時候變成別的內容（可能有人同時在改），為了不蓋掉別人的修改沒有動。請用 yscart-product-get 看現在的內容；存檔前的內容記在 YS CART 的系統日誌（mcp），要換回來之前，請先確認別人改的還要不要。';
		}
		$saved = YSCartWriteTools::save( $id, [ self::FIELD => $want ] );
		if ( true === $saved ) {
			$after = YSCartProductTools::fresh_product( $id );
			if ( null !== $after && (string) ( $after->{self::FIELD} ?? '' ) === $want ) {
				return '';
			}
		}
		$why = '（' . ( is_wp_error( $saved ) ? $saved->get_error_message() : '讀回的內容跟要寫的不同' ) . '）。應該要有的內容記在 YS CART 的系統日誌（mcp），請到後台把它貼回去。';
		self::keep_copy( $id, $want, '沒有寫回，這是應該要有的內容' );
		return self::has_html( $want )
			? 'YS CART 存檔時拿掉了簡短描述的格式（粗體、清單、連結這些 HTML），文字還在，但格式沒有寫回去' . $why
			: '簡短描述存進去的跟要寫的不同：YS CART 存檔時會拿掉網址裡 %E7、%20 這種字，網址會打不開。這次沒有寫回去' . $why;
	}

	/**
	 * 有格式的簡短描述存進資料庫的樣子：YS CART 匯入商品用的過濾；這個版本沒有那個函式就用 wp_kses_post（同一套規則）。
	 *
	 * @param string $text 內容。
	 */
	public static function clean( string $text ): string {
		$class = '\YangSheep\Ecommerce\Services\ProductContent\YSProductDescriptionKses';
		return trim( is_callable( [ $class, 'sanitize_short' ] ) ? (string) $class::sanitize_short( $text ) : (string) wp_kses_post( $text ) );
	}

	/**
	 * 這個內容跟資料庫裡的是不是同一個：先換成應該存的樣子再比。
	 *
	 * @param string $text   檔案裡的，或送出的。
	 * @param string $stored 資料庫裡的。
	 */
	public static function same( string $text, string $stored ): bool {
		$lines = static fn( string $s ): string => trim( str_replace( [ "\r\n", "\r" ], "\n", $s ) );
		return $lines( self::want( $text ) ) === $lines( $stored );
	}

	/**
	 * 應該存進資料庫的樣子：有 HTML 的照匯入的過濾；純文字照 YS CART 3.0.6 商品表單的規則（網址裡的 %E7、%20 留著）。
	 *
	 * @param string $text 內容。
	 */
	private static function want( string $text ): string {
		$clean = self::clean( $text );
		if ( self::has_html( $clean ) ) {
			return $clean;
		}
		$class = '\YangSheep\Ecommerce\Services\ProductContent\YSProductDescriptionKses';
		if ( is_callable( [ $class, 'sanitize_typed_short' ] ) ) {
			return (string) $class::sanitize_typed_short( $text );
		}
		// 舊版沒有那個函式：% 後面先墊一個字元，sanitize_textarea_field() 就不會把 %xx 拿掉（YS CART 用同一個做法）。
		return str_replace( "%\x1F", '%', sanitize_textarea_field( str_replace( '%', "%\x1F", $text ) ) );
	}

	/**
	 * 過濾之後還有沒有 HTML 標籤（「A < B」過濾後是 &lt;，不算）。
	 *
	 * @param string $clean clean() 的結果。
	 */
	private static function has_html( string $clean ): bool {
		return false !== strpos( $clean, '<' );
	}

	/**
	 * 只剩字：去掉標籤、空白，以及後台表單存檔時會拿掉的 %xx。
	 *
	 * @param string $text 內容。
	 */
	private static function words( string $text ): string {
		return (string) preg_replace( '/%[a-f0-9]{2}|\s+/iu', '', html_entity_decode( sanitize_textarea_field( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * 沒有寫回去：把內容記進 YS CART 系統日誌，店家才找得回來。
	 *
	 * @param int    $id   商品 ID。
	 * @param string $want 內容。
	 * @param string $what 這是什麼（接在「簡短描述」後面）。
	 */
	private static function keep_copy( int $id, string $want, string $what ): void {
		YSCartFormOps::log(
			'YS MCP：商品 #' . $id . ' 的簡短描述' . $what,
			[
				'product_id' => $id,
				self::FIELD  => $want,
			]
		);
	}
}
