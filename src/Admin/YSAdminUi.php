<?php
/**
 * YS 後台中央樣式（內附 assets/ys-admin-ui/ 1.2.0）
 *
 * 四支：設計系統三支（ysca-tokens、ysca-admin-base、ys-cart-admin-components）＋共用版面 ys-admin-ui.css。
 * 其他 YS 外掛內附同一份、用同一組代稱；同一頁只註冊一份，取版本最高的那份。
 * 本外掛的頁面只用這裡的元件，自己的 CSS（assets/css/ys-mcp-admin.css）只放獨有的元件。
 *
 * @package YangSheep\MCP\Admin
 */

namespace YangSheep\MCP\Admin;

use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSAdminUi {

	/** 內附的中央樣式版本（assets/ys-admin-ui/ys-admin-ui.css 檔頭的 @version）。 */
	public const VERSION = '1.2.0';

	/**
	 * 註冊四支樣式（只註冊，用到的頁面再 enqueue ys-admin-ui）。
	 * 別的外掛已經註冊、版本不低於本外掛內附的就沿用；比較舊就換成本外掛這份。
	 */
	public static function register_styles(): void {
		$have = wp_styles()->query( 'ys-admin-ui', 'registered' );
		if ( $have && version_compare( (string) $have->ver, self::VERSION, '>=' ) ) {
			return;
		}
		$url = YS_MCP_PLUGIN_URL . 'assets/ys-admin-ui/';
		foreach ( [ 'ys-admin-ui', 'ys-admin-ui-components', 'ys-admin-ui-base', 'ys-admin-ui-tokens' ] as $handle ) {
			wp_deregister_style( $handle );
		}
		wp_register_style( 'ys-admin-ui-tokens', $url . 'ysca-tokens.css', [], self::VERSION );
		wp_register_style( 'ys-admin-ui-base', $url . 'ysca-admin-base.css', [ 'ys-admin-ui-tokens' ], self::VERSION );
		wp_register_style( 'ys-admin-ui-components', $url . 'ys-cart-admin-components.css', [ 'ys-admin-ui-base' ], self::VERSION );
		wp_register_style( 'ys-admin-ui', $url . 'ys-admin-ui.css', [ 'ys-admin-ui-components' ], self::VERSION );
	}

	/** 說明文字裡可以有的標籤（1.8.0）；其他標籤一律拿掉。 */
	private const INLINE_TAGS = [
		'code'   => [ 'data-*' => true ],
		'strong' => [],
		'br'     => [],
		'span'   => [
			'class'  => true,
			'hidden' => true,
			'data-*' => true,
		],
		'a'      => [
			'href'   => true,
			'target' => true,
			'rel'    => true,
		],
	];

	/**
	 * 含 <code>、<strong>、連結的整句譯文，輸出前只留 INLINE_TAGS（1.8.0）。
	 * 句子裡有變數時先 esc_html()／esc_url() 再 sprintf()。
	 *
	 * @param string $html 譯文。
	 */
	public static function html( string $html ): string {
		return wp_kses( $html, self::INLINE_TAGS );
	}

	/**
	 * 同一個中文在不同地方要翻成不同字時（例：狀態「啟用」與按鈕「啟用」），原文寫成「啟用|狀態」，顯示時拿掉「|」後面的註記（1.8.0）。
	 *
	 * @param string $text __() 的結果。
	 */
	public static function pick( string $text ): string {
		return explode( '|', $text, 2 )[0];
	}

	/**
	 * 好幾句接成一段（空的略過）：中文、日文直接相連，英文中間空一格（1.8.0）。
	 *
	 * @param string[] $sentences 句子。
	 */
	public static function sentences( array $sentences ): string {
		return implode( 'en' === YSI18n::current() ? ' ' : '', array_filter( $sentences, static fn( string $s ): bool => '' !== $s ) );
	}
}
