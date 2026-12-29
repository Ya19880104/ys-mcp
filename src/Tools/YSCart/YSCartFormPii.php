<?php
/**
 * 讀 YS CART 後台表單時遮掉顧客個資（純函式；1.7.0）
 *
 * 訂單的帳單收件、聯絡資料與會員這三張表單整張都是顧客資料：有值的欄位一律遮（以後 YS CART 多出來的欄位也是），
 * 系統用的編號不遮。寫法跟 yscart-order-get 一樣：姓名留第一個字、電話留後 3 碼、Email 留網域，其他整格換成 ＊＊＊。
 * 訂單的其他表單（狀態、備註、出貨）照欄名看，現在沒有個資欄位，內容不變。
 * 遮過的字寫回來由 YSCartMaskedInput 擋。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Tools\Modules\YSModulePii;

defined( 'ABSPATH' ) || exit;

final class YSCartFormPii {

	/** 整張都是顧客資料的訂單表單。 */
	private const ORDER_SECTIONS = [ 'address', 'customer_info' ];

	/** 系統用的欄位：哪一筆、哪一個動作。 */
	private const SYSTEM = '/_order_id$|^customer_id$|^ys_ec_member_action$/';

	/**
	 * 遮掉欄位清單裡的個資。
	 *
	 * @param string                            $kind    表單種類。
	 * @param string                            $section 訂單的哪一張表單。
	 * @param array<int, array<string, mixed>>  $fields  YSCartFormOps::fields() 的結果。
	 * @return array<int, array<string, mixed>> 遮掉的欄位多一個 masked。
	 */
	public static function mask( string $kind, string $section, array $fields ): array {
		if ( 'order' !== $kind && 'member' !== $kind ) {
			return $fields;
		}
		$whole = 'member' === $kind || in_array( $section, self::ORDER_SECTIONS, true );
		foreach ( $fields as $i => $row ) {
			$name  = (string) $row['name'];
			$value = $row['value'] ?? null;
			if ( isset( $row['masked'] ) || is_bool( $value ) || in_array( $value, [ null, '', [] ], true ) || 1 === preg_match( self::SYSTEM, $name ) || ( ! $whole && ! YSModulePii::is_pii_name( $name ) ) ) {
				continue;
			}
			$fields[ $i ]['value']  = is_array( $value ) ? [ '＊＊＊' ] : self::one( $name, (string) $value );
			$fields[ $i ]['masked'] = true;
		}
		return $fields;
	}

	/**
	 * 一格遮過的樣子。
	 *
	 * @param string $name  欄名。
	 * @param string $value 值。
	 */
	private static function one( string $name, string $value ): string {
		if ( 1 === preg_match( '/_name$/', $name ) ) {
			return YSCartEnv::mask_name( $value );
		}
		if ( 1 === preg_match( '/_phone$/', $name ) ) {
			return YSCartEnv::mask_phone( $value );
		}
		return 1 === preg_match( '/_email$/', $name ) ? YSCartEnv::mask_email( $value ) : '＊＊＊';
	}
}
