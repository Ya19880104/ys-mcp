<?php
/**
 * 分潤主等級（1.5.0；附加外掛 ys-cart-affiliate 1.1.11 起的「分潤主等級」頁）
 *
 * 一頁列出全部等級，每一列的 data-tier 放那一級的資料；按「編輯」由 JS 填進同一張表單，儲存走 /admin/affiliate/tiers。
 * 這裡照樣把那一列的資料填進表單。已封存的等級後台不能編輯，不列。
 * 封存、刪除、初始分級、調整某一位分潤主的等級，都不是設定，不在這裡做。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartAffiliateTierForm {

	/**
	 * 某一級的表單；item=new 是空白的新增表單（後台預先填好的預設值照印出來的）。
	 *
	 * @param array{html: string, url: string} $page 頁面。
	 * @param array<string, mixed>             $sec  區塊。
	 * @return YSCartForm|\WP_Error|null
	 */
	public static function form( array $page, array $sec ) {
		$form = YSCartForm::from_html( $page['html'], $page['url'], $sec['match'] );
		if ( ! $form instanceof YSCartForm || 'new' === $sec['item'] ) {
			return $form;
		}
		$tier = self::tiers( $page['html'] )[ $sec['item'] ] ?? null;
		if ( null === $tier || 'active' !== ( $tier['status'] ?? '' ) ) {
			return new \WP_Error( 'ys_mcp_not_found', null === $tier ? "沒有編號 {$sec['item']} 的分潤主等級。" : "等級「{$tier['name']}」已經封存，後台不能編輯。" );
		}
		foreach ( $form->names() as $name ) {
			$f = array_key_exists( $name, $tier ) ? $form->field( $name ) : null;
			if ( null !== $f ) {
				$form->set( $name, 'checkbox' === $f['kind'] ? '1' === (string) $tier[ $name ] : (string) ( $tier[ $name ] ?? '' ) );
			}
		}
		return $form;
	}

	/**
	 * 有哪幾級（純函式）。
	 *
	 * @param string $html 頁面。
	 * @return array<int, array{item: string, label: string}>
	 */
	public static function items( string $html ): array {
		$out = [];
		foreach ( self::tiers( $html ) as $id => $tier ) {
			if ( 'active' === ( $tier['status'] ?? '' ) ) {
				$out[] = [
					'item'  => (string) $id,
					'label' => $tier['name'] . '（第 ' . (int) ( $tier['level'] ?? 0 ) . ' 級' . ( '1' === (string) ( $tier['is_default'] ?? '' ) ? '，預設' : '' ) . '）',
				];
			}
		}
		return $out;
	}

	/**
	 * 存：改的只送改到的；新增的整張送。
	 *
	 * @param YSCartAdminSession   $s       工作階段。
	 * @param array<string, mixed> $sec     區塊。
	 * @param array<string, mixed> $page    { form, html, url }。
	 * @param array<string, mixed> $after   每個欄位現在的值。
	 * @param array<string, mixed> $changed 改到的。
	 * @return array<int, array{tone: string, text: string}>
	 */
	public static function save( YSCartAdminSession $s, array $sec, array $page, array $after, array $changed ): array {
		$new = 'new' === $sec['item'];
		$res = YSCartRest::call( $new ? 'POST' : 'PATCH', '/admin/affiliate/tiers' . ( $new ? '' : '/' . $sec['item'] ), array_diff_key( $new ? $after : $changed, [ 'id' => true ] ), YSCartAffiliateForm::route_ns() );
		return YSCartAppForms::said( $res, $page['form'] );
	}

	/**
	 * 頁面上每一級的資料（純函式）。
	 *
	 * @param string $html 頁面。
	 * @return array<int|string, array<string, mixed>> 編號 => 資料。
	 */
	private static function tiers( string $html ): array {
		$dom = YSCartForm::dom( $html );
		$out = [];
		foreach ( null === $dom ? [] : ( ( new \DOMXPath( $dom ) )->query( '//tr[@data-tier]' ) ?: [] ) as $row ) {
			$tier = $row instanceof \DOMElement ? json_decode( $row->getAttribute( 'data-tier' ), true ) : null;
			if ( is_array( $tier ) && isset( $tier['id'], $tier['name'] ) ) {
				$out[ (string) $tier['id'] ] = $tier;
			}
		}
		return $out;
	}
}
