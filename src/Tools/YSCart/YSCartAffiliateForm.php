<?php
/**
 * 分潤設定（1.5.0；附加外掛 ys-cart-affiliate 的「分潤設定」頁）
 *
 * 頁面上是一般表單，但按「儲存」由 JS 呼叫 PATCH /admin/affiliate/settings；直接送出表單不會存。
 * 那支 API 只收得到的欄位，沒有送的不動；有幾格不對時，對的照樣存，回應列出不對的是哪幾格。
 * 分潤中心的網址改了以後，由附加外掛自己更新網址規則。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartAffiliateForm {

	/**
	 * 表單。
	 *
	 * @param array{html: string, url: string} $page 頁面。
	 * @param array<string, mixed>             $sec  區塊。
	 * @return YSCartForm|\WP_Error|null
	 */
	public static function form( array $page, array $sec ) {
		return YSCartForm::from_html( $page['html'], $page['url'], $sec['match'] );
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
		return YSCartAppForms::said( YSCartRest::call( 'PATCH', '/admin/affiliate/settings', $changed, self::route_ns() ), $page['form'] );
	}

	/** 分潤外掛的 REST namespace。 */
	public static function route_ns(): string {
		return defined( 'YS_AFF_REST_NAMESPACE' ) ? (string) YS_AFF_REST_NAMESPACE : YSCartRest::ADMIN_NS;
	}
}
