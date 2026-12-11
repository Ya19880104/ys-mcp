<?php
/**
 * 判斷兩段 HTML 是否「只差寫法」（1.4.0）。
 *
 * 用途：內容過 wp_kses_post 之後跟原文字串不同時，分辨是真的被拿掉或改了東西，還是只有寫法不同
 * （屬性順序、引號、自閉合斜線 `<img … />`、屬性名稱大小寫、實體寫法、屬性之間的空白）。
 * 只差寫法時不該警告「HTML 被安全過濾調整過」，免得 AI 或使用者以為內容被改。
 *
 * 做法：用 WordPress 的 WP_HTML_Tag_Processor 把兩段都拆成 token，標籤轉成「名稱＋排序後的屬性（解碼後的值）」，
 * 文字與註解用解碼後的內容；兩邊 token 序列完全一樣才算等價。處理器不可用或解析失敗時一律回 false（照舊警告）。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Security;

defined( 'ABSPATH' ) || exit;

final class YSHtmlEquivalence {

	/** 單段最多比幾個 token（防止超長內容拖慢）；超過就當不等價。 */
	private const MAX_TOKENS = 20000;

	/**
	 * 兩段 HTML 是否只差寫法。
	 *
	 * @param string $a 原文。
	 * @param string $b 過濾後。
	 */
	public static function same( string $a, string $b ): bool {
		if ( $a === $b ) {
			return true;
		}
		$x = self::tokens( $a );
		$y = self::tokens( $b );
		return null !== $x && null !== $y && $x === $y;
	}

	/**
	 * 拆成正規化的 token 序列；無法解析回 null。
	 *
	 * @return array<int, string>|null
	 */
	private static function tokens( string $html ): ?array {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) || ! method_exists( '\WP_HTML_Tag_Processor', 'next_token' ) ) {
			return null;
		}
		$p   = new \WP_HTML_Tag_Processor( $html );
		$out = [];
		$n   = 0;
		while ( $p->next_token() ) {
			if ( ++$n > self::MAX_TOKENS ) {
				return null;
			}
			$type = $p->get_token_type();
			if ( '#tag' === $type ) {
				$name = (string) $p->get_tag();
				if ( $p->is_tag_closer() ) {
					$out[] = '/' . $name;
					continue;
				}
				$attrs = [];
				foreach ( (array) $p->get_attribute_names_with_prefix( '' ) as $attr ) {
					$value = $p->get_attribute( $attr );
					// 沒有值的布林屬性回 true，統一成空字串（`<input disabled>` 與 `disabled=""` 等價）。
					$attrs[ strtolower( (string) $attr ) ] = true === $value ? '' : (string) $value;
				}
				ksort( $attrs, SORT_STRING );
				$out[] = $name . ' ' . wp_json_encode( $attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
				continue;
			}
			if ( '#text' === $type || '#comment' === $type || '#cdata-section' === $type ) {
				$text = method_exists( $p, 'get_modifiable_text' ) ? (string) $p->get_modifiable_text() : '';
				// 相鄰文字合併（實體寫法不同時處理器可能切成不同段）。
				$last = count( $out ) - 1;
				if ( '#text' === $type && $last >= 0 && 0 === strpos( $out[ $last ], '#text ' ) ) {
					$out[ $last ] .= $text;
				} else {
					$out[] = $type . ' ' . $text;
				}
				continue;
			}
			// doctype、處理指令等：比原始型別即可（不影響顯示的內容，兩邊都有才等價）。
			$out[] = (string) $type;
		}
		if ( method_exists( $p, 'paused_at_incomplete_token' ) && $p->paused_at_incomplete_token() ) {
			return null;
		}
		return $out;
	}
}
