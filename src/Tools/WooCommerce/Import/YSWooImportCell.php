<?php
/**
 * 商品匯入（format: custom）：店家表格裡的一格 → 匯入看得懂的寫法。
 *
 * 原本就看得懂的一個字都不變；看不懂的才照店家常見的寫法試（千分位、NT$、2027/1/31、是／否、有貨／缺貨…）；
 * 還是看不懂就原樣留著，規劃那一列時報錯（YSWooImportStoreSheet 說怎麼填），不猜。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Import\YSImportCell;
use YangSheep\MCP\Tools\WooCommerce\YSWooHelper;

defined( 'ABSPATH' ) || exit;

final class YSWooImportCell {

	/** 庫存狀態的寫法。「預購」有的店是有貨、有的店是還沒進貨，不收。 */
	private const STOCK = [
		'有貨'         => 'instock',
		'有庫存'       => 'instock',
		'尚有庫存'     => 'instock',
		'現貨'         => 'instock',
		'缺貨'         => 'outofstock',
		'無庫存'       => 'outofstock',
		'沒有庫存'     => 'outofstock',
		'售完'         => 'outofstock',
		'完售'         => 'outofstock',
		'可延期交貨'   => 'onbackorder',
		'允許延期交貨' => 'onbackorder',
	];

	/**
	 * 一格 → 匯入的值（清單、屬性、自訂欄位不走這裡）。
	 *
	 * @param string $target 列格式欄位（YSWooImportCsv::TARGETS）。
	 * @param string $v      內容。
	 */
	public static function read( string $target, string $v ): string {
		switch ( $target ) {
			case 'regular_price':
			case 'sale_price':
				return null !== YSWooHelper::decimal( $v ) ? $v : ( YSImportCell::number( $v ) ?? $v );
			case 'low_stock_amount':
				$n = ctype_digit( trim( $v ) ) ? null : YSImportCell::int( $v );
				return null === $n ? $v : (string) $n;
			case 'weight':
			case 'dimensions.length':
			case 'dimensions.width':
			case 'dimensions.height':
				// 只多收千分位：有幣別或單位的不收。
				return 1 === preg_match( '/^[\d,.\s]+$/', $v ) && null === YSWooHelper::decimal( $v ) ? ( YSImportCell::number( $v ) ?? $v ) : $v;
			case 'sale_from':
			case 'sale_to':
				return self::date( $v );
			case 'stock_status':
				return self::STOCK[ trim( $v ) ] ?? $v;
			case 'backorders':
				return self::backorders( $v );
		}
		return $v;
	}

	/**
	 * 整數；看不懂的原樣留著。
	 *
	 * @param string $v 內容。
	 * @return int|string
	 */
	public static function int( string $v ) {
		return YSImportCell::int( $v ) ?? $v;
	}

	/**
	 * 是或否；看不懂的原樣留著。
	 *
	 * @param string $v 內容。
	 * @return bool|string
	 */
	public static function flag( string $v ) {
		return YSImportCell::flag( $v ) ?? $v;
	}

	/**
	 * 日期。只有日期的不補時間（特價開始從 0 點、結束到當天最後一秒，由 YSWooImportProps 補）。
	 *
	 * @param string $v 內容。
	 */
	private static function date( string $v ): string {
		if ( null !== YSWooImportProps::date_value( $v, false ) ) {
			return $v;
		}
		$day = YSImportCell::date( $v );
		return null === $day ? $v : trim( $day . ' ' . YSImportCell::time( $v, true ) );
	}

	/**
	 * 允許缺貨下單：是／否，或 WooCommerce 後台那三個選項的字（這個網站的語系，和中文的常見翻法）。
	 *
	 * @param string $v 內容。
	 */
	private static function backorders( string $v ): string {
		$t = trim( $v );
		if ( in_array( strtolower( $t ), YSWooImportProps::BACKORDERS, true ) ) {
			return $v;
		}
		$on = YSImportCell::flag( $t );
		if ( null !== $on ) {
			return $on ? 'yes' : 'no';
		}
		$code = array_search( $t, wc_get_product_backorder_options(), true );
		if ( false !== $code ) {
			return (string) $code;
		}
		if ( in_array( $t, [ '允許', '不允許' ], true ) ) {
			return '允許' === $t ? 'yes' : 'no';
		}
		return 1 === preg_match( '/^允許\s*[，,、]?\s*但[^不]{0,4}(?:通知|告知|提醒)[^不]{0,4}$/u', $t ) ? 'notify' : $v;
	}
}
