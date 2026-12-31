<?php
/**
 * woocommerce 工具包：共用的小工具（參數、分頁、金額、個資遮蔽、HTML 規則、日期）
 *
 * @package YangSheep\MCP\Tools\WooCommerce
 */

namespace YangSheep\MCP\Tools\WooCommerce;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSWooHelper {

	/** 清單每頁上限（規格 §0.5）。 */
	public const MAX_PER_PAGE = 100;

	/**
	 * 取整數參數。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param int    $default 預設值。
	 */
	public static function int_arg( $input, string $key, int $default = 0 ): int {
		return is_array( $input ) && isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? (int) $input[ $key ] : $default;
	}

	/**
	 * 取字串參數（去頭尾空白）。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param string $default 預設值。
	 */
	public static function str_arg( $input, string $key, string $default = '' ): string {
		return is_array( $input ) && isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : $default;
	}

	/**
	 * 取布林參數。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param bool   $default 預設值。
	 */
	public static function bool_arg( $input, string $key, bool $default = false ): bool {
		if ( ! is_array( $input ) || ! array_key_exists( $key, $input ) ) {
			return $default;
		}
		return true === $input[ $key ] || 1 === $input[ $key ] || '1' === $input[ $key ] || 'true' === $input[ $key ];
	}

	/**
	 * 有沒有送這個欄位（null 也算有送）。
	 *
	 * @param mixed  $input 輸入。
	 * @param string $key   鍵。
	 */
	public static function has( $input, string $key ): bool {
		return is_array( $input ) && array_key_exists( $key, $input );
	}

	/**
	 * 分頁參數。
	 *
	 * @param mixed $input 輸入。
	 * @return array{0: int, 1: int} [page, per_page]
	 */
	public static function paging( $input ): array {
		$page     = max( 1, self::int_arg( $input, 'page', 1 ) );
		$per_page = min( self::MAX_PER_PAGE, max( 1, self::int_arg( $input, 'per_page', 20 ) ) );
		return [ $page, $per_page ];
	}

	/**
	 * 分頁輸出。
	 *
	 * @param array<int, mixed> $items    這頁的資料。
	 * @param int               $total    總數。
	 * @param int               $page     頁碼。
	 * @param int               $per_page 每頁筆數。
	 * @return array<string, mixed>
	 */
	public static function page_out( array $items, int $total, int $page, int $per_page ): array {
		return [
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $page * $per_page < $total,
		];
	}

	/**
	 * 金額字串驗證：只收「非負的十進位字串」，回傳原字串；不合法回 null。
	 * 不收 float（避免 0.1+0.2 之類的誤差），也不收科學記號、負數、千分位。
	 *
	 * @param mixed $value 值。
	 */
	public static function decimal( $value ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return null;
		}
		$value = trim( (string) $value );
		return 1 === preg_match( '/^\d{1,12}(\.\d{1,6})?$/', $value ) ? $value : null;
	}

	/**
	 * 兩個金額字串比大小（-1／0／1），以站台小數位數四捨五入後比。
	 *
	 * @param string $a 金額。
	 * @param string $b 金額。
	 */
	public static function money_cmp( string $a, string $b ): int {
		$dp = function_exists( 'wc_get_price_decimals' ) ? max( 0, (int) wc_get_price_decimals() ) : 2;
		$x  = (int) round( (float) $a * ( 10 ** $dp ) );
		$y  = (int) round( (float) $b * ( 10 ** $dp ) );
		return $x <=> $y;
	}

	/**
	 * 金額輸出（站台小數位數的字串，不帶貨幣符號）。
	 *
	 * @param mixed $amount 金額。
	 */
	public static function money( $amount ): string {
		return function_exists( 'wc_format_decimal' ) ? (string) wc_format_decimal( (string) $amount, wc_get_price_decimals() ) : (string) $amount;
	}

	/* ───────────── 個資遮蔽（規格 §0.5） ───────────── */

	/**
	 * Email 只留網域。
	 *
	 * @param string $email Email。
	 */
	public static function mask_email( string $email ): string {
		$email = trim( $email );
		if ( '' === $email ) {
			return '';
		}
		$at = strrpos( $email, '@' );
		return false === $at ? '***' : '***' . substr( $email, $at );
	}

	/**
	 * 電話只留後 3 碼（其餘數字換成 *）。
	 *
	 * @param string $phone 電話。
	 */
	public static function mask_phone( string $phone ): string {
		$digits = (string) preg_replace( '/\D+/', '', $phone );
		if ( '' === $digits ) {
			return '';
		}
		$keep = substr( $digits, -3 );
		return str_repeat( '*', max( 0, strlen( $digits ) - strlen( $keep ) ) ) . $keep;
	}

	/**
	 * 姓名只留姓（沒有姓時留名的第一個字）。
	 *
	 * @param string $first 名。
	 * @param string $last  姓。
	 */
	public static function mask_name( string $first, string $last ): string {
		$last  = trim( $last );
		$first = trim( $first );
		if ( '' !== $last ) {
			return $last . '*';
		}
		if ( '' !== $first ) {
			return mb_substr( $first, 0, 1 ) . '*';
		}
		return '';
	}

	/* ───────────── HTML 規則（規格 §1.3 不可改的那幾條） ───────────── */

	/**
	 * 不准的 HTML：<script>、<style>、on* 事件屬性、javascript: 網址、Unicode 私用區字元。
	 * 回傳違規說明；沒有違規回 null。
	 *
	 * @param string $html 內容。
	 */
	public static function html_violation( string $html ): ?string {
		if ( 1 === preg_match( '/<\s*(script|style)\b/i', $html ) ) {
			return __( '不能含 <script> 或 <style>', 'ys-mcp' );
		}
		if ( 1 === preg_match( '/<[^>]*\son[a-z]+\s*=/i', $html ) ) {
			return __( '不能含 on 開頭的事件屬性（例如 onclick、onerror）', 'ys-mcp' );
		}
		if ( 1 === preg_match( '/j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t\s*:/i', $html ) ) {
			return __( '不能含 javascript: 網址', 'ys-mcp' );
		}
		if ( 1 === preg_match( '/[\x{E000}-\x{F8FF}]/u', $html ) ) {
			return __( '不能含 Unicode 私用區字元', 'ys-mcp' );
		}
		if ( YSSecretMasker::holds_mask( $html ) ) {
			return __( '不能寫回遮蔽字串', 'ys-mcp' );
		}
		// 0.3.0-beta.9：照 HTML 規格再掃一次（YSHtmlGuard：實體編碼的 javascript:、iframe、object、base、外站表單…）。
		$found = \YangSheep\MCP\Security\YSHtmlGuard::scan_document( $html );
		if ( [] !== $found ) {
			$label = \YangSheep\MCP\Security\YSHtmlGuard::unsafe_label( $found );
			$what  = (string) $found[0]['what'];
			return count( $found ) > 1 ? sprintf( /* translators: 1: 種類 2: 內容 3: 數量 */ __( '有%1$s（%2$s…共 %3$s 處）', 'ys-mcp' ), $label, $what, count( $found ) ) : sprintf( /* translators: 1: 種類 2: 內容 */ __( '有%1$s（%2$s）', 'ys-mcp' ), $label, $what );
		}
		return null;
	}

	/* ───────────── 日期 ───────────── */

	/**
	 * WC 日期輸出（ISO 8601，站台時區）；沒有回 null。
	 *
	 * @param \WC_DateTime|null $date 日期。
	 */
	public static function date_out( $date ): ?string {
		// 用 format（物件本身的時區＋正確的位移）；WC_DateTime::date() 是 gmdate(本地時間戳)，'c' 會把本地時間標成 +00:00，
		// 帶回 check_modified 就差了時區位移（DEV 實測 +8 站被誤判為「被改過」）。
		return $date instanceof \WC_DateTime ? $date->format( 'c' ) : null;
	}

	/**
	 * 樂觀鎖：AI 帶來的 expected_modified 是否等於目前的修改時間（容許 1 秒誤差）。
	 *
	 * @param string            $expected AI 帶來的值（讀取工具回傳的 date_modified）。
	 * @param \WC_DateTime|null $actual   目前的修改時間。
	 * @return true|\WP_Error
	 */
	public static function check_modified( string $expected, $actual ) {
		if ( '' === $expected ) {
			return new \WP_Error( 'ys_mcp_missing_lock', __( '缺少 expected_modified：請先用讀取工具取得 date_modified，原樣帶回來。', 'ys-mcp' ) );
		}
		$ts = strtotime( $expected );
		if ( false === $ts ) {
			return new \WP_Error( 'ys_mcp_bad_lock', __( 'expected_modified 不是日期：請原樣帶回讀取工具給的 date_modified。', 'ys-mcp' ) );
		}
		$now = $actual instanceof \WC_DateTime ? $actual->getTimestamp() : 0;
		if ( abs( $now - $ts ) > 1 ) {
			return new \WP_Error( 'content_changed', sprintf( /* translators: %s: 日期時間 */ __( '資料在你讀取之後被改過了（目前修改時間 %s）。請重新讀取，確認最新內容後再改。', 'ys-mcp' ), self::date_out( $actual ) ?? __( '無', 'ys-mcp' ) ) );
		}
		return true;
	}

	/**
	 * 日期字串（YYYY-MM-DD）驗證；合法回原字串，不合法回 null。
	 *
	 * @param string $value 值。
	 */
	public static function ymd( string $value ): ?string {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return null;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : null;
	}

	/**
	 * 純文字（筆記、原因用）：去標籤、限長度。
	 *
	 * @param string $text 文字。
	 * @param int    $max  最多字數。
	 */
	public static function plain_text( string $text, int $max ): string {
		$text = sanitize_textarea_field( $text );
		return mb_substr( $text, 0, $max );
	}
}
