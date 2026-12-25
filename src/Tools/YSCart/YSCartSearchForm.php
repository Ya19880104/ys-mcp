<?php
/**
 * 進階搜尋（1.5.0；附加外掛 ys-cart-smart-search 的設定頁）
 *
 * 欄位沒有 name，用 data-ss-key（products.limit）、data-ss-product-field、data-ss-posttype 標示；儲存由 JS 呼叫 POST /admin/smart-search/settings，
 * 那支 API 把送來的合併到現在的設定，沒有送的不動。這裡把欄位名寫成 products[limit]、products[fields][]、posts[post_types][]。
 * 手動關鍵字另外存（yscart-addon-write 的 smart_search.keyword_*）；清除搜尋紀錄是動作，不在這裡做。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartSearchForm {

	/**
	 * 表單。
	 *
	 * @param array{html: string, url: string} $page 頁面。
	 * @param array<string, mixed>             $sec  區塊。
	 */
	public static function form( array $page, array $sec ): ?YSCartForm {
		return YSCartAppForms::wrap(
			$page,
			'//*[@id="ys-ss-settings-app"]',
			static function ( \DOMElement $el ): string {
				foreach ( [
					'data-ss-product-field' => 'products[fields][]',
					'data-ss-posttype'      => 'posts[post_types][]',
				] as $attr => $name ) {
					if ( $el->hasAttribute( $attr ) ) {
						$el->setAttribute( 'value', $el->getAttribute( $attr ) );
						return $name;
					}
				}
				$path = explode( '.', $el->getAttribute( 'data-ss-key' ) );
				return $path[0] . implode( '', array_map( static fn( string $part ): string => '[' . $part . ']', array_slice( $path, 1 ) ) );
			}
		);
	}

	/**
	 * 存：只送改到的。
	 *
	 * @param YSCartAdminSession   $s       工作階段。
	 * @param array<string, mixed> $sec     區塊。
	 * @param array<string, mixed> $page    { form, html, url }。
	 * @param array<string, mixed> $after   每個欄位現在的值。
	 * @param array<string, mixed> $changed 改到的。
	 * @return array<int, array{tone: string, text: string}>
	 */
	public static function save( YSCartAdminSession $s, array $sec, array $page, array $after, array $changed ): array {
		foreach ( $changed as $name => $value ) {
			$changed[ $name ] = 'number' === ( $page['form']->describe( (string) $name )['input'] ?? '' ) ? (int) $value : $value;
		}
		return YSCartAppForms::said( YSCartRest::call( 'POST', '/admin/smart-search/settings', YSCartAppForms::nested( $changed ) ), $page['form'] );
	}
}
