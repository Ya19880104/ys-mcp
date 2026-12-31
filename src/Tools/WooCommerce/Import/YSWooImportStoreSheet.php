<?php
/**
 * 商品匯入（format: custom）：店家表格的一列要特別看的事。
 *
 * - 特價是 0、或跟原價一樣＝沒有特價。
 * - 看不懂的格子說是哪一格、可以怎麼填（同一欄的一般錯誤訊息是寫給 AI 的代碼）。
 * - 規格（變體）掛在站上的一般商品底下：說怎麼做。
 * - 只有庫存數量時打開管理庫存；多規格商品的商品那一列不寫。
 * - 沒有管理庫存時 WooCommerce 不存低庫存門檻與允許缺貨下單：說沒有存，不當成功。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Tools\WooCommerce\YSWooHelper;

defined( 'ABSPATH' ) || exit;

final class YSWooImportStoreSheet {

	/** manage_stock 是這個值＝表格只有庫存數量、沒有「管理庫存」的欄：由 auto_stock() 決定要不要打開。 */
	public const AUTO_STOCK = 2;

	/** 要先有庫存數量才存得進去的欄。 */
	private const NEEDS_STOCK = [ 'backorders', 'low_stock_amount' ];

	private const MONEY = 'money';
	private const DAY   = 'day';
	private const FLAG  = 'flag';

	/** 欄位 => 內容的種類（看不懂時怎麼填見 hint()）。 */
	private const HINTS = [
		'regular_price'     => self::MONEY,
		'sale_price'        => self::MONEY,
		'sale_from'         => self::DAY,
		'sale_to'           => self::DAY,
		'stock_status'      => 'stock',
		'backorders'        => 'backorders',
		'featured'          => self::FLAG,
		'reviews_allowed'   => self::FLAG,
		'manage_stock'      => self::FLAG,
		'sold_individually' => self::FLAG,
		'virtual'           => self::FLAG,
		'downloadable'      => self::FLAG,
		'enabled'           => self::FLAG,
	];

	/**
	 * 看不懂時怎麼填。
	 *
	 * @param string $kind HINTS 的種類。
	 */
	private static function hint( string $kind ): string {
		return match ( $kind ) {
			self::MONEY  => __( '看不出是多少錢，請填數字，例如 1200、1,200 或 NT$1,200。', 'ys-mcp' ),
			self::DAY    => __( '看不出是哪一天，請寫成 2027-01-31（2027/1/31、2027年1月31日也可以）。', 'ys-mcp' ),
			self::FLAG   => __( '請填「是」或「否」（1、0 也可以）。', 'ys-mcp' ),
			'stock'      => __( '請填「有貨」、「缺貨」或「可延期交貨」（代碼 instock、outofstock、onbackorder 也可以）。', 'ys-mcp' ),
			'backorders' => __( '請填「是」或「否」；要允許但通知顧客，請填 notify。', 'ys-mcp' ),
		};
	}

	/**
	 * 特價其實不是特價。
	 *
	 * @param array<string, mixed> $row     列或變體。
	 * @param string               $regular 這一列沒有原價時拿來比的（站上的原價）。
	 * @return string zero（是 0）、same（跟原價一樣）或空字串。
	 */
	public static function no_sale( array $row, string $regular = '' ): string {
		$sale = YSWooHelper::decimal( $row['sale_price'] ?? null );
		if ( null === $sale ) {
			return '';
		}
		if ( 0 === YSWooHelper::money_cmp( $sale, '0' ) ) {
			return 'zero';
		}
		$price = YSWooHelper::decimal( $row['regular_price'] ?? $regular );
		return null !== $price && 0 === YSWooHelper::money_cmp( $sale, $price ) ? 'same' : '';
	}

	/**
	 * 表格只有庫存數量時：打開管理庫存。多規格商品的商品那一列不寫——庫存算在各規格上，商品層填 0 會讓整個商品變成缺貨。
	 *
	 * @param array<string, mixed> $row      列或變體。
	 * @param bool                 $variable 是可變商品的商品那一列。
	 * @return array<string, mixed>
	 */
	public static function auto_stock( array $row, bool $variable ): array {
		if ( self::AUTO_STOCK !== ( $row['manage_stock'] ?? null ) ) {
			return $row;
		}
		$row['manage_stock'] = true;
		return $variable ? array_diff_key( $row, [ 'manage_stock' => 1, 'stock_quantity' => 1 ] ) : $row;
	}

	/**
	 * 給人看的一列（dry_run 的 parsed）：「自動」換成實際會寫的，不會寫的不列。
	 *
	 * @param array<string, mixed> $row      列（含 variations）。
	 * @param bool                 $variable 是可變商品。
	 * @return array<string, mixed>
	 */
	public static function shown( array $row, bool $variable ): array {
		$row = self::auto_stock( $row, $variable );
		if ( is_array( $row['variations'] ?? null ) ) {
			$row['variations'] = array_map( static fn( $v ) => is_array( $v ) ? self::auto_stock( $v, false ) : $v, $row['variations'] );
		}
		return $row;
	}

	/**
	 * 規劃前看一列（已經照 update_fields 篩過）：拿掉看不懂的格子並說怎麼填。
	 *
	 * @param array<string, mixed> $row     列或變體。
	 * @param \WC_Product|null     $product 站上的商品（新增時 null）。
	 * @param string               $label   訊息的前綴（變體是 variations[2].）。
	 * @param string[]             $errors  （傳址）。
	 * @param string[]             $notes   （傳址）。
	 * @return array<string, mixed>
	 */
	public static function row( array $row, ?\WC_Product $product, string $label, array &$errors, array &$notes ): array {
		foreach ( self::HINTS as $field => $kind ) {
			if ( array_key_exists( $field, $row ) && ! self::readable( $field, $row[ $field ] ) ) {
				$errors[] = sprintf( /* translators: 1: 位置 2: 欄位 3: 內容 4: 怎麼填 */ __( '%1$s%2$s「%3$s」：%4$s', 'ys-mcp' ), $label, $field, mb_substr( is_scalar( $row[ $field ] ) ? trim( (string) $row[ $field ] ) : '', 0, 40 ), self::hint( $kind ) );
				unset( $row[ $field ] );
			}
		}
		if ( null !== $product && 'same' === self::no_sale( $row, (string) $product->get_regular_price( 'edit' ) ) ) {
			$row['sale_price'] = '';
			$notes[]           = "{$label}sale_price：特價跟站上的原價一樣，當成沒有特價。";
		}
		if ( null !== $product && ! empty( $row['variations'] ) && 'variable' !== $product->get_type() ) {
			$errors[] = self::not_variable( $product->get_id() );
			unset( $row['variations'] );
		}
		return $row;
	}

	/**
	 * 規格掛在不是可變商品的商品底下。
	 *
	 * @param int $id 站上的商品。
	 */
	public static function not_variable( int $id ): string {
		return sprintf( /* translators: %s: ID */ __( '商品 #%s 在站上不是可變商品，底下不能掛規格（變體）：請先到後台編輯這個商品，把「商品類型」改成「可變商品」再匯入；要做成另一個新商品的話，請換一個新的貨號。', 'ys-mcp' ), $id );
	}

	/**
	 * 沒有管理庫存時存不進去的欄拿掉，並說沒有存。
	 *
	 * @param array<string, mixed> $props    要寫入的屬性。
	 * @param \WC_Product|null     $product  站上的商品或變體（新增時 null）。
	 * @param string               $label    訊息的前綴。
	 * @param string[]             $warnings （傳址）。
	 * @return array<string, mixed>
	 */
	public static function stored( array $props, ?\WC_Product $product, string $label, array &$warnings ): array {
		$lost = self::wants_stock( $props );
		if ( [] === $lost || ( $props['manage_stock'] ?? ( null !== $product && true === $product->get_manage_stock( 'edit' ) ) ) ) {
			return $props;
		}
		$names      = array_map( static fn( string $f ): string => sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), 'backorders' === $f ? __( '允許缺貨下單', 'ys-mcp' ) : __( '低庫存門檻', 'ys-mcp' ), $f ), $lost );
		$warnings[] = sprintf( /* translators: 1: 位置 2: 清單 */ __( '%1$s%2$s沒有存進去：商品沒有管理庫存，要先有庫存數量。', 'ys-mcp' ), $label, implode( __( '、', 'ys-mcp' ), $names ) );
		return array_diff_key( $props, array_flip( $lost ) );
	}

	/**
	 * 這一列填了哪些要先有庫存數量的欄（不允許缺貨、空白的門檻本來就是預設，不算）。
	 *
	 * @param array<string, mixed> $row 列、變體或屬性。
	 * @return string[]
	 */
	public static function wants_stock( array $row ): array {
		return array_values( array_filter( self::NEEDS_STOCK, static fn( string $f ): bool => ! in_array( $row[ $f ] ?? '', [ '', 'no' ], true ) ) );
	}

	/**
	 * 這一格規劃時看不看得懂。
	 *
	 * @param string $field 欄位。
	 * @param mixed  $v     內容。
	 */
	private static function readable( string $field, $v ): bool {
		switch ( self::HINTS[ $field ] ) {
			case self::MONEY:
				return '' === $v || null !== YSWooHelper::decimal( $v );
			case self::DAY:
				return null !== YSWooImportProps::date_value( $v, false );
			case self::FLAG:
				return null !== YSWooImportProps::to_bool( $v );
		}
		return is_string( $v ) && in_array( strtolower( trim( $v ) ), 'backorders' === $field ? YSWooImportProps::BACKORDERS : YSWooImportProps::STOCK, true );
	}
}
