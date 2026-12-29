<?php
/**
 * YS CART 的工具不收遮蔽字樣
 *
 * 讀取時，名稱像金鑰、密碼、權杖的內容會換成 [ys-mcp-masked…]（YSSecretMasker）。AI 把讀到的整份照抄寫回，真正的內容就會被這段字蓋掉。
 * YS CART 的工具多、欄位跟著網站走，所以叫工具之前統一在這裡擋：不開核准單、不執行。其他工具包在自己的驗證裡擋。
 *
 * 顧客個資遮過的字（王＊＊、＊＊＊678、＊＊＊@example.com；YSCartEnv::mask_*）看起來像正常內容，1.7.0 起改訂單、改會員的工具
 * 在自己的驗證裡用 customer_error() 擋：不能寫進去，也不能當成現值比對。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSCartMaskedInput {

	/** 這一包工具的名稱開頭。 */
	private const TOOLS = 'ys-mcp/yscart-';

	/**
	 * 輸入裡有遮蔽字樣就回錯誤。
	 *
	 * @param string $tool  ability 名稱。
	 * @param mixed  $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function check( string $tool, $input ) {
		if ( 0 !== strpos( $tool, self::TOOLS ) || ! YSSecretMasker::holds_mask( $input ) ) {
			return true;
		}
		$at = implode( ' › ', self::at( $input ) );
		return new \WP_Error( 'ys_mcp_masked_value', "「{$at}」裡有遮蔽字樣（" . YSSecretMasker::MARK . '…]）。這是 YS MCP 讀取時用來蓋住金鑰、密碼的字，不是真正的內容，不能寫進 YS CART。不改的欄位不要帶；要改就給真正的內容，金鑰和密碼請使用者自己到後台填。' );
	}

	/**
	 * 是不是顧客個資遮過的字（純函式；1.7.0）：有連續兩個以上的星號。原本的內容就有星號的（例：地址寫「**請按電鈴**」），
	 * 只有跟它遮過的樣子一模一樣才算。
	 *
	 * @param mixed $value 要寫的值。
	 * @param mixed $was   現在的值。
	 */
	public static function is_customer_mask( $value, $was = '' ): bool {
		$find = static fn( $one ): bool => is_scalar( $one ) && 1 === preg_match( '/[＊*]{2,}/u', (string) $one );
		return $find( $value ) && ( ! $find( $was ) || in_array( trim( (string) $value ), [ '＊＊＊', YSCartEnv::mask_name( $was ), YSCartEnv::mask_phone( $was ), YSCartEnv::mask_email( $was ) ], true ) );
	}

	/**
	 * 拿遮過的字來寫或來比對的錯誤：寫清楚怎麼重讀（1.7.0）。
	 *
	 * @param string $field 哪一欄。
	 * @param string $read  重讀要帶的參數（例：kind=member、id=7）。
	 */
	public static function customer_error( string $field, string $read ): \WP_Error {
		return new \WP_Error( 'ys_mcp_masked_value', "「{$field}」是 YS MCP 讀取時遮過的顧客資料（＊＊ 蓋住的），不是真正的內容，不能寫進 YS CART，也不能拿來比對。不改的欄位不要帶；要看現在的內容，用 yscart-admin-form-get（{$read}、include_pii=true）重讀一次，再照真正的內容送。" );
	}

	/**
	 * 第一個遮蔽字樣在哪一格（純函式）。
	 *
	 * @param mixed $value 值。
	 * @return string[] 一層一層的欄位名。
	 */
	private static function at( $value ): array {
		foreach ( is_array( $value ) || is_object( $value ) ? (array) $value : [] as $key => $item ) {
			if ( YSSecretMasker::is_mask( (string) $key ) || YSSecretMasker::holds_mask( $item ) ) {
				return array_merge( [ (string) $key ], self::at( $item ) );
			}
		}
		return [];
	}
}
