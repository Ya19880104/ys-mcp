<?php
/**
 * YS CART 的讀取工具：中間有查詢失敗時，結果多寫一句「內容可能不完整」（1.6.0）
 *
 * YS CART 的查詢失敗時通常回空的，AI 會當成沒有訂單、沒有商品。只看 YS CART 自己的資料表：
 * 別的外掛（統計、快取）有的每個請求都有固定失敗的查詢，算進來會一直誤報。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Database\YSQueryErrors;

defined( 'ABSPATH' ) || exit;

final class YSCartReadWatch {

	/** 結果多的那個欄位。 */
	public const KEY = 'read_warning';

	/** 給 AI 看的說明。 */
	private const TEXT = '這次讀取有資料庫查詢失敗，內容可能不完整；請再讀一次，不要當成沒有資料。';

	/** YS CART 工具的 ability 名稱開頭。 */
	private const PREFIX = 'ys-mcp/yscart-';

	/** 自己已經會說讀取失敗的（YSCartReadTools、YSCartCustomerTools），不重複。 */
	private const OWN = [ 'customer-get', 'customer-credit-ledger' ];

	/**
	 * 這個工具要不要看（純函式；是不是唯讀由呼叫端判斷）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function covers( string $name ): bool {
		return 0 === strpos( $name, self::PREFIX ) && ! in_array( substr( $name, strlen( self::PREFIX ) ), self::OWN, true );
	}

	/**
	 * 執行；有失敗的查詢，結果（陣列）多一個欄位。
	 *
	 * @param callable $run 執行。
	 * @return mixed
	 */
	public static function run( callable $run ) {
		[ $result, $broken ] = YSQueryErrors::watch( $run, [ self::class, 'is_cart_query' ] );
		return $broken && is_array( $result ) ? $result + [ self::KEY => self::TEXT ] : $result;
	}

	/**
	 * 這一句有沒有查到 YS CART 的資料表；引號裡的文字不算。
	 *
	 * @param string $sql SQL。
	 */
	public static function is_cart_query( string $sql ): bool {
		global $wpdb;
		$bare = preg_replace( "/'(?:[^'\\\\]++|\\\\.|'')*+'/s", "''", $sql ) ?? $sql;
		foreach ( [ defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ? (string) YS_ECOMMERCE_TABLE_PREFIX : 'ys_ec_', 'ys_ecommerce_' ] as $own ) {
			if ( 1 === preg_match( '/(?<![A-Za-z0-9_$])' . preg_quote( $wpdb->prefix . $own, '/' ) . '/i', $bare ) ) {
				return true;
			}
		}
		return false;
	}
}
