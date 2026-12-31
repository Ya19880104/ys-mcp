<?php
/**
 * 商品匯入：每列（與每個變體）一般欄位的驗證，轉成 WooCommerce 商品屬性（WC_Data::set_props 的鍵）。
 *
 * 金額一律字串（"1200"、"99.50"；空字串＝清掉特價），不收浮點數、千分位、負數。特價要低於原價（跟目前的值合併後比）。
 * 日期收 YYYY-MM-DD（特價開始＝當天 00:00、結束＝當天 23:59:59）或 YYYY-MM-DD HH:MM[:SS]（網站時區），空字串＝清除。
 * HTML 欄位（描述、短描述、購買備註、變體描述）照 product-update 的檢查：不安全 HTML 拒收（舊內容就有的只警告）、
 * 有區塊標記時逐區塊檢查、沒有 unfiltered_html 時用 wp_kses_post 過濾後再查一次。
 * 每種商品類型不收的欄位直接報錯（例：可變商品的價格要寫在變體上）。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\WooCommerce\YSWooHelper;

defined( 'ABSPATH' ) || exit;

final class YSWooImportProps {

	public const MAX_NAME          = 200;
	public const MAX_DESCRIPTION   = 50000;
	public const MAX_SHORT         = 20000;
	public const MAX_PURCHASE_NOTE = 5000;
	public const MAX_SKU           = 100;
	public const MAX_STOCK         = 10000000;

	public const STATUSES   = [ 'publish', 'draft', 'pending', 'private' ];
	public const VISIBILITY = [ 'visible', 'catalog', 'search', 'hidden' ];
	public const STOCK      = [ 'instock', 'outofstock', 'onbackorder' ];
	public const BACKORDERS = [ 'no', 'notify', 'yes' ];
	public const TAX_STATUS = [ 'taxable', 'shipping', 'none' ];

	/** 各類型不收的鍵（給了就報錯）。 */
	public const NOT_FOR_TYPE = [
		'simple'   => [ 'external_url', 'button_text', 'grouped_skus', 'variations', 'default_attributes' ],
		'variable' => [ 'regular_price', 'sale_price', 'sale_from', 'sale_to', 'virtual', 'downloadable', 'external_url', 'button_text', 'grouped_skus' ],
		'grouped'  => [ 'regular_price', 'sale_price', 'sale_from', 'sale_to', 'manage_stock', 'stock_quantity', 'backorders', 'low_stock_amount', 'weight', 'dimensions', 'shipping_class', 'virtual', 'downloadable', 'tax_status', 'tax_class', 'external_url', 'button_text', 'variations', 'default_attributes' ],
		'external' => [ 'manage_stock', 'stock_quantity', 'backorders', 'low_stock_amount', 'virtual', 'downloadable', 'grouped_skus', 'variations', 'default_attributes' ],
	];

	/**
	 * 商品本身的欄位。
	 *
	 * @param array<string, mixed> $row      列（已依 update_fields 篩過）。
	 * @param \WC_Product|null     $product  既有商品（新增時 null）。
	 * @param string               $type     商品類型。
	 * @param string[]             $errors   （傳址）錯誤。
	 * @param string[]             $warnings （傳址）警告。
	 * @return array<string, mixed> WC 屬性 => 值。
	 */
	public static function product( array $row, ?\WC_Product $product, string $type, array &$errors, array &$warnings ): array {
		foreach ( self::NOT_FOR_TYPE[ $type ] ?? [] as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$errors[] = 'variable' === $type && in_array( $key, [ 'regular_price', 'sale_price', 'sale_from', 'sale_to' ], true ) ? sprintf( /* translators: 1: 欄位 2: 類型 */ __( '%1$s：%2$s 類型的商品不收這個欄位（價格請寫在 variations 的每個變體）。', 'ys-mcp' ), $key, $type ) : sprintf( /* translators: 1: 欄位 2: 類型 */ __( '%1$s：%2$s 類型的商品不收這個欄位。', 'ys-mcp' ), $key, $type );
			}
		}
		$props = [];
		if ( array_key_exists( 'name', $row ) ) {
			$name = self::text_field( $row['name'], (string) ( $product ? $product->get_name( 'edit' ) : '' ), 'name', self::MAX_NAME, $errors );
			if ( null !== $name ) {
				if ( '' === $name ) {
					$errors[] = __( 'name：商品名稱不能空白。', 'ys-mcp' );
				} else {
					$props['name'] = $name;
				}
			}
		} elseif ( null === $product ) {
			$errors[] = __( 'name：新增商品要有名稱。', 'ys-mcp' );
		}
		if ( array_key_exists( 'slug', $row ) ) {
			$slug = is_scalar( $row['slug'] ) ? sanitize_title( (string) $row['slug'] ) : '';
			if ( '' === $slug && '' !== trim( (string) ( is_scalar( $row['slug'] ) ? $row['slug'] : '' ) ) ) {
				$errors[] = __( 'slug：代稱清理後是空的。', 'ys-mcp' );
			} elseif ( mb_strlen( $slug ) > 200 ) {
				$errors[] = __( 'slug：代稱太長（最多 200 字）。', 'ys-mcp' );
			} else {
				$props['slug'] = $slug;
			}
		}
		self::enum( $row, 'status', self::STATUSES, $props, $errors );
		self::enum( $row, 'catalog_visibility', self::VISIBILITY, $props, $errors );
		self::boolean( $row, 'featured', 'featured', $props, $errors );
		foreach ( [ 'description' => self::MAX_DESCRIPTION, 'short_description' => self::MAX_SHORT ] as $field => $max ) {
			if ( array_key_exists( $field, $row ) ) {
				$old  = $product ? (string) ( 'description' === $field ? $product->get_description( 'edit' ) : $product->get_short_description( 'edit' ) ) : '';
				$html = self::html_field( $row[ $field ], $old, $field, $max, $errors, $warnings );
				if ( null !== $html ) {
					$props[ $field ] = $html;
				}
			}
		}
		if ( array_key_exists( 'purchase_note', $row ) ) {
			$html = self::html_field( $row['purchase_note'], $product ? (string) $product->get_purchase_note( 'edit' ) : '', 'purchase_note', self::MAX_PURCHASE_NOTE, $errors, $warnings );
			if ( null !== $html ) {
				$props['purchase_note'] = $html;
			}
		}
		self::common( $row, $product, $props, $errors, $warnings, '' );
		if ( array_key_exists( 'sold_individually', $row ) ) {
			self::boolean( $row, 'sold_individually', 'sold_individually', $props, $errors );
		}
		if ( array_key_exists( 'menu_order', $row ) ) {
			self::integer( $row, 'menu_order', 'menu_order', -1000000, 1000000, $props, $errors );
		}
		$reviews = null;
		if ( array_key_exists( 'reviews_allowed', $row ) ) {
			$reviews = self::to_bool( $row['reviews_allowed'] );
			if ( null === $reviews ) {
				$errors[] = __( 'reviews_allowed 要是 true 或 false。', 'ys-mcp' );
			}
		}
		if ( array_key_exists( 'comment_status', $row ) ) {
			$cs = is_scalar( $row['comment_status'] ) ? strtolower( trim( (string) $row['comment_status'] ) ) : '';
			if ( ! in_array( $cs, [ 'open', 'closed' ], true ) ) {
				$errors[] = __( 'comment_status 只能是 open 或 closed。', 'ys-mcp' );
			} elseif ( null !== $reviews && $reviews !== ( 'open' === $cs ) ) {
				$errors[] = __( 'reviews_allowed 與 comment_status 互相矛盾（兩個是同一件事，給一個就好）。', 'ys-mcp' );
			} else {
				$reviews = 'open' === $cs;
			}
		}
		if ( null !== $reviews ) {
			$props['reviews_allowed'] = $reviews;
		}
		if ( array_key_exists( 'external_url', $row ) ) {
			$url   = is_scalar( $row['external_url'] ) ? trim( (string) $row['external_url'] ) : '';
			$ok    = '' === $url ? true : YSHtmlGuard::check_url( $url, 'external_url' );
			$clean = esc_url_raw( $url );
			// 1.4.0 第六次審查 B1：清理後的網址再過 check_url（帳號密碼段與主機的方括號 esc_url_raw 不編碼）；跟商品目前的網址比（CSV 匯入同一條路）。
			$was = $product && is_callable( [ $product, 'get_product_url' ] ) ? (string) $product->get_product_url( 'edit' ) : '';
			$sc  = '' === $clean ? [] : \YangSheep\MCP\Security\YSShortcodeGuard::check_url( $clean, $was, 'external_url' );
			if ( '' !== $url && ( true !== $ok || ! preg_match( '#^https?://#i', $url ) || strlen( $url ) > 2000 ) ) {
				$errors[] = __( 'external_url 要是 http:// 或 https:// 開頭的網址（最多 2000 字）。', 'ys-mcp' );
			} elseif ( is_wp_error( $sc ) ) {
				$errors[] = $sc->get_error_message();
			} else {
				$props['product_url'] = $clean;
				$warnings             = array_merge( $warnings, $sc );
			}
		}
		if ( array_key_exists( 'button_text', $row ) ) {
			$text = self::text_field( $row['button_text'], $product && $product->is_type( 'external' ) ? (string) $product->get_button_text( 'edit' ) : '', 'button_text', 200, $errors );
			if ( null !== $text ) {
				$props['button_text'] = $text;
			}
		}
		if ( 'external' === $type && array_key_exists( 'stock_status', $props ) && 'instock' !== $props['stock_status'] ) {
			$errors[] = __( 'stock_status：外部商品只能是 instock。', 'ys-mcp' );
		}
		self::cross_checks( $props, $product, $type, $errors, $warnings );
		return $props;
	}

	/**
	 * 變體的欄位。
	 *
	 * @param array<string, mixed>       $v         變體。
	 * @param \WC_Product_Variation|null $variation 既有變體。
	 * @param string                     $label     訊息前綴（例 variations[2]）。
	 * @param string[]                   $errors    （傳址）錯誤。
	 * @param string[]                   $warnings  （傳址）警告。
	 * @return array<string, mixed>
	 */
	public static function variation( array $v, ?\WC_Product_Variation $variation, string $label, array &$errors, array &$warnings ): array {
		$props = [];
		$e     = [];
		$w     = [];
		if ( array_key_exists( 'description', $v ) ) {
			$html = self::html_field( $v['description'], $variation ? (string) $variation->get_description( 'edit' ) : '', 'description', self::MAX_SHORT, $e, $w );
			if ( null !== $html ) {
				$props['description'] = $html;
			}
		}
		if ( array_key_exists( 'enabled', $v ) ) {
			$on = self::to_bool( $v['enabled'] );
			if ( null === $on ) {
				$e[] = __( 'enabled 要是 true 或 false。', 'ys-mcp' );
			} else {
				$props['status'] = $on ? 'publish' : 'private';
			}
		}
		self::common( $v, $variation, $props, $e, $w, 'variation' );
		if ( array_key_exists( 'menu_order', $v ) ) {
			self::integer( $v, 'menu_order', 'menu_order', -1000000, 1000000, $props, $e );
		}
		self::cross_checks( $props, $variation, 'variation', $e, $w );
		foreach ( $e as $msg ) {
			$errors[] = $label . '.' . $msg;
		}
		foreach ( $w as $msg ) {
			$warnings[] = $label . '.' . $msg;
		}
		return $props;
	}

	/**
	 * 商品與變體共用的欄位：SKU、GTIN、價格、稅、庫存、重量尺寸、運送類別、虛擬、可下載。
	 *
	 * @param array<string, mixed> $row      列。
	 * @param \WC_Product|null     $product  既有。
	 * @param array<string, mixed> $props    （傳址）結果。
	 * @param string[]             $errors   （傳址）錯誤。
	 * @param string[]             $warnings （傳址）警告。
	 * @param string               $kind     ''＝商品、variation＝變體。
	 */
	private static function common( array $row, ?\WC_Product $product, array &$props, array &$errors, array &$warnings, string $kind ): void {
		if ( array_key_exists( 'sku', $row ) ) {
			$sku = is_scalar( $row['sku'] ) ? trim( wc_clean( (string) $row['sku'] ) ) : null;
			$sc = null === $sku ? [] : \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $sku, $product ? $product->get_sku( 'edit' ) : null, 'sku' );
			if ( null === $sku || mb_strlen( $sku ) > self::MAX_SKU ) {
				$errors[] = sprintf( /* translators: %s: 上限 */ __( 'sku 要是文字（最多 %s 字）。', 'ys-mcp' ), self::MAX_SKU );
			} elseif ( is_wp_error( $sc ) ) {
				$errors[] = $sc->get_error_message(); // 1.4.0 第五次審查 F1：sku 也不收會讀資料的短代碼。
			} else {
				$props['sku'] = $sku;
				$warnings     = array_merge( $warnings, $sc );
			}
		}
		if ( array_key_exists( 'global_unique_id', $row ) ) {
			$gid = is_scalar( $row['global_unique_id'] ) ? trim( (string) $row['global_unique_id'] ) : null;
			if ( ! method_exists( '\WC_Product', 'set_global_unique_id' ) ) {
				$errors[] = __( 'global_unique_id：這個 WooCommerce 版本沒有 GTIN／UPC／EAN／ISBN 欄位（要 9.2 以上）。', 'ys-mcp' );
			} elseif ( null === $gid || ( '' !== $gid && ! preg_match( '/^[0-9\-]{1,50}$/', $gid ) ) ) {
				$errors[] = __( 'global_unique_id（GTIN、UPC、EAN、ISBN）只能有數字與連字號。', 'ys-mcp' );
			} else {
				$props['global_unique_id'] = $gid;
			}
		}
		foreach ( [ 'regular_price', 'sale_price' ] as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				continue;
			}
			$raw = $row[ $field ];
			if ( '' === $raw || null === $raw ) {
				$props[ $field ] = '';
				continue;
			}
			$money = YSWooHelper::decimal( $raw );
			if ( null === $money ) {
				$errors[] = sprintf( /* translators: %s: 欄位 */ __( '%s 要是金額字串（例 "1200"、"99.50"；不要千分位、負數或小數點後超過 6 位）。', 'ys-mcp' ), $field );
				continue;
			}
			$props[ $field ] = $money;
		}
		foreach ( [ 'sale_from' => 'date_on_sale_from', 'sale_to' => 'date_on_sale_to' ] as $field => $prop ) {
			if ( ! array_key_exists( $field, $row ) ) {
				continue;
			}
			$date = self::date_value( $row[ $field ], 'sale_to' === $field );
			if ( null === $date ) {
				$errors[] = sprintf( /* translators: %s: 欄位 */ __( '%s 要是 YYYY-MM-DD（或 YYYY-MM-DD HH:MM，網站時區）；空字串＝清除。', 'ys-mcp' ), $field );
				continue;
			}
			$props[ $prop ] = $date;
		}
		if ( 'variation' !== $kind ) {
			self::enum( $row, 'tax_status', self::TAX_STATUS, $props, $errors );
		}
		if ( array_key_exists( 'tax_class', $row ) ) {
			$class = is_scalar( $row['tax_class'] ) ? sanitize_title( (string) $row['tax_class'] ) : null;
			$known = class_exists( '\WC_Tax' ) ? array_merge( [ '' ], \WC_Tax::get_tax_class_slugs() ) : [ '' ];
			if ( 'variation' === $kind ) {
				$known[] = 'parent';
			}
			if ( in_array( $class, [ 'standard', 'standard-rate' ], true ) ) {
				$class = '';
			}
			if ( null === $class || ! in_array( $class, $known, true ) ) {
				$errors[] = sprintf( /* translators: %s: 清單 */ __( 'tax_class：站上沒有這個稅率類別（可用：%s）。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_map( static fn( $c ): string => '' === $c ? __( '空字串＝標準', 'ys-mcp' ) : $c, $known ) ) );
			} else {
				$props['tax_class'] = $class;
			}
		}
		if ( array_key_exists( 'manage_stock', $row ) ) {
			$on = self::to_bool( $row['manage_stock'] );
			if ( null === $on ) {
				$errors[] = __( 'manage_stock 要是 true 或 false。', 'ys-mcp' );
			} else {
				$props['manage_stock'] = $on;
			}
		}
		if ( array_key_exists( 'stock_quantity', $row ) ) {
			$q = $row['stock_quantity'];
			if ( ( is_string( $q ) && preg_match( '/^-?\d{1,8}$/', trim( $q ) ) ) || is_int( $q ) ) {
				$q = (int) $q;
				if ( abs( $q ) > self::MAX_STOCK ) {
					$errors[] = __( 'stock_quantity 超出範圍。', 'ys-mcp' );
				} else {
					$props['stock_quantity'] = $q;
				}
			} elseif ( '' === $q || null === $q ) {
				$props['stock_quantity'] = null === $q ? '' : '';
			} else {
				$errors[] = __( 'stock_quantity 要是整數。', 'ys-mcp' );
			}
		}
		self::enum( $row, 'stock_status', self::STOCK, $props, $errors );
		self::enum( $row, 'backorders', self::BACKORDERS, $props, $errors );
		if ( array_key_exists( 'low_stock_amount', $row ) ) {
			$l = $row['low_stock_amount'];
			if ( null === $l || '' === $l ) {
				$props['low_stock_amount'] = '';
			} elseif ( is_int( $l ) || ( is_string( $l ) && ctype_digit( trim( $l ) ) ) ) {
				$props['low_stock_amount'] = (int) $l;
			} else {
				$errors[] = __( 'low_stock_amount 要是 0 以上的整數（空字串＝用全站設定）。', 'ys-mcp' );
			}
		}
		if ( array_key_exists( 'weight', $row ) ) {
			self::measure( $row['weight'], 'weight', 'weight', $props, $errors );
		}
		if ( array_key_exists( 'dimensions', $row ) ) {
			if ( ! is_array( $row['dimensions'] ) ) {
				$errors[] = __( 'dimensions 要是 { length, width, height }。', 'ys-mcp' );
			} else {
				foreach ( [ 'length', 'width', 'height' ] as $d ) {
					if ( array_key_exists( $d, $row['dimensions'] ) ) {
						self::measure( $row['dimensions'][ $d ], 'dimensions.' . $d, $d, $props, $errors );
					}
				}
			}
		}
		if ( array_key_exists( 'shipping_class', $row ) ) {
			$v   = $row['shipping_class'];
			$cid = YSWooImportTerms::shipping_class( is_int( $v ) ? $v : ( is_scalar( $v ) ? (string) $v : '' ) );
			if ( is_wp_error( $cid ) ) {
				$errors[] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), 'shipping_class', $cid->get_error_message() );
			} else {
				$props['shipping_class_id'] = $cid;
			}
		}
		foreach ( [ 'virtual', 'downloadable' ] as $flag ) {
			if ( array_key_exists( $flag, $row ) ) {
				self::boolean( $row, $flag, $flag, $props, $errors );
			}
		}
		unset( $product, $warnings );
	}

	/**
	 * 合併目前的值之後的檢查：特價低於原價、特價期間、管理庫存。
	 * 欄位層 compute 算出的價格併進來之後，規劃要再跑一次（recheck()；審查 12）。
	 *
	 * @param array<string, mixed> $props    這次要設的。
	 * @param \WC_Product|null     $product  既有。
	 * @param string               $type     類型（variation＝變體）。
	 * @param string[]             $errors   （傳址）。
	 * @param string[]             $warnings （傳址）。
	 */
	public static function cross_checks( array $props, ?\WC_Product $product, string $type, array &$errors, array &$warnings ): void {
		$regular = array_key_exists( 'regular_price', $props ) ? (string) $props['regular_price'] : ( $product ? (string) $product->get_regular_price( 'edit' ) : '' );
		$sale    = array_key_exists( 'sale_price', $props ) ? (string) $props['sale_price'] : ( $product ? (string) $product->get_sale_price( 'edit' ) : '' );
		if ( '' !== $sale && '' !== $regular && YSWooHelper::money_cmp( $sale, $regular ) >= 0 ) {
			$errors[] = sprintf( /* translators: 1: 金額 2: 金額 */ __( 'sale_price（%1$s）要低於 regular_price（%2$s）。', 'ys-mcp' ), $sale, $regular );
		}
		if ( '' !== $sale && '' === $regular && ( array_key_exists( 'sale_price', $props ) || array_key_exists( 'regular_price', $props ) ) && in_array( $type, [ 'simple', 'external', 'variation' ], true ) ) {
			$errors[] = self::sale_alone();
		}
		$from = array_key_exists( 'date_on_sale_from', $props ) ? (string) $props['date_on_sale_from'] : '';
		$to   = array_key_exists( 'date_on_sale_to', $props ) ? (string) $props['date_on_sale_to'] : '';
		if ( '' !== $from && '' !== $to && $from > $to ) {
			$errors[] = __( 'sale_from 不能晚於 sale_to。', 'ys-mcp' );
		}
		if ( '' !== $to && $to < current_time( 'mysql' ) ) {
			$warnings[] = sprintf( /* translators: %s: 日期時間 */ __( 'sale_to（%s）已經過了：WooCommerce 存檔時會清掉特價與特價期間。', 'ys-mcp' ), $to );
		}
		$manage = array_key_exists( 'manage_stock', $props ) ? (bool) $props['manage_stock'] : ( $product ? true === $product->get_manage_stock( 'edit' ) : false );
		if ( array_key_exists( 'stock_quantity', $props ) && '' !== $props['stock_quantity'] && ! $manage ) {
			$errors[] = __( 'stock_quantity：要一起給 manage_stock: true（沒有管理庫存時數量不會生效）。', 'ys-mcp' );
		}
		if ( array_key_exists( 'stock_status', $props ) && $manage && 'variable' !== $type ) {
			$warnings[] = __( 'stock_status：有管理庫存時庫存狀態由數量決定，這個值可能被覆蓋。', 'ys-mcp' );
		}
		if ( 'variable' === $type && array_key_exists( 'stock_status', $props ) && ! $manage ) {
			$warnings[] = __( 'stock_status：可變商品的庫存狀態由變體決定，父商品的值會被覆蓋。', 'ys-mcp' );
		}
	}

	/** 只有特價、沒有原價的訊息（YSWooImportFields::validate_props 用同一句認出來拿掉）。 */
	public static function sale_alone(): string {
		return __( 'sale_price 要搭配 regular_price（沒有原價時不能只有特價）。', 'ys-mcp' );
	}

	/**
	 * 欄位層 compute 的 props 併進來之後再檢查一次；只加第一次沒有的訊息（審查 12）。
	 *
	 * @param array<string, mixed> $props    合併後的 props。
	 * @param \WC_Product|null     $product  既有。
	 * @param string               $type     類型（variation＝變體）。
	 * @param string               $prefix   訊息前綴（變體用 variations[n].；商品空字串）。
	 * @param string[]             $errors   （傳址）。
	 * @param string[]             $warnings （傳址）。
	 */
	public static function recheck( array $props, ?\WC_Product $product, string $type, string $prefix, array &$errors, array &$warnings ): void {
		$e = [];
		$w = [];
		self::cross_checks( $props, $product, $type, $e, $w );
		foreach ( $e as $msg ) {
			if ( ! in_array( $prefix . $msg, $errors, true ) ) {
				$errors[] = $prefix . $msg;
			}
		}
		foreach ( $w as $msg ) {
			if ( ! in_array( $prefix . $msg, $warnings, true ) ) {
				$warnings[] = $prefix . $msg;
			}
		}
	}

	/* ───────────── 小工具 ───────────── */

	/**
	 * HTML 欄位（描述、短描述、購買備註、變體描述）。
	 *
	 * @param mixed    $value    值。
	 * @param string   $old      目前的值。
	 * @param string   $field    欄位名。
	 * @param int      $max      最多幾字。
	 * @param string[] $errors   （傳址）。
	 * @param string[] $warnings （傳址）。
	 * @return string|null 要存的 HTML；錯誤回 null。
	 */
	public static function html_field( $value, string $old, string $field, int $max, array &$errors, array &$warnings ): ?string {
		if ( null === $value ) {
			$value = '';
		}
		if ( ! is_scalar( $value ) ) {
			$errors[] = sprintf( /* translators: %s: 欄位 */ __( '%s 要是文字（HTML）。', 'ys-mcp' ), $field );
			return null;
		}
		$html = (string) $value;
		if ( mb_strlen( $html ) > $max ) {
			$errors[] = sprintf( /* translators: 1: 欄位 2: 上限 */ __( '%1$s 太長（上限 %2$s 字）。', 'ys-mcp' ), $field, $max );
			return null;
		}
		if ( '' === $html ) {
			return '';
		}
		$bad = YSWooHelper::html_violation( $html ) ?? YSWooHelper::html_violation( (string) wp_unslash( $html ) );
		if ( null !== $bad && ! self::only_legacy( $html, $old, $field ) ) {
			$errors[] = sprintf( /* translators: 1: 欄位 2: 原因 */ __( '%1$s %2$s。', 'ys-mcp' ), $field, $bad );
			return null;
		}
		$blocks = YSBlockTools::check_content(
			$html,
			[
				'field'  => $field,
				'old'    => $old,
				'update' => '' !== $old,
			]
		);
		if ( is_wp_error( $blocks ) ) {
			$errors[] = wp_strip_all_tags( $blocks->get_error_message() );
			return null;
		}
		$warnings = array_merge( $warnings, (array) ( $blocks['warnings'] ?? [] ) );
		$stored   = YSHtmlGuard::check_stored( $html, $old, $field );
		if ( is_wp_error( $stored ) ) {
			$errors[] = wp_strip_all_tags( $stored->get_error_message() );
			return null;
		}
		$warnings = array_merge( $warnings, $stored );
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$clean = wp_kses_post( $html );
			if ( $clean !== $html ) {
				$warnings[] = sprintf( /* translators: %s: 欄位 */ __( '%s 有部分 HTML 被 WordPress 過濾掉（綁定帳號沒有 unfiltered_html）。', 'ys-mcp' ), $field );
				$again      = YSHtmlGuard::check_stored( $clean, $old, $field );
				if ( is_wp_error( $again ) ) {
					$errors[] = wp_strip_all_tags( $again->get_error_message() );
					return null;
				}
			}
			$html = $clean;
		}
		return $html;
	}

	/**
	 * html_violation 擋下的是不是全部都是舊內容就有的（照 product-update：沒有變動的部分只警告）。
	 * 只有新舊完全相同時才算（其他情況交給 check_stored 細分）。
	 *
	 * @param string $html  新內容。
	 * @param string $old   舊內容。
	 * @param string $field 欄位。
	 */
	private static function only_legacy( string $html, string $old, string $field ): bool {
		unset( $field );
		return '' !== $old && $html === $old;
	}

	/**
	 * 純文字欄位（名稱、按鈕文字）：不安全 HTML 拒收，之後 sanitize_text_field。
	 *
	 * @param mixed    $value  值。
	 * @param string   $old    目前的值。
	 * @param string   $field  欄位名。
	 * @param int      $max    最多幾字。
	 * @param string[] $errors （傳址）。
	 */
	public static function text_field( $value, string $old, string $field, int $max, array &$errors ): ?string {
		if ( ! is_scalar( $value ) ) {
			$errors[] = sprintf( /* translators: %s: 欄位 */ __( '%s 要是文字。', 'ys-mcp' ), $field );
			return null;
		}
		$raw    = (string) $value;
		$unsafe = YSHtmlGuard::check_stored( $raw, $old, $field );
		if ( is_wp_error( $unsafe ) ) {
			$errors[] = wp_strip_all_tags( $unsafe->get_error_message() );
			return null;
		}
		$text = sanitize_text_field( $raw );
		if ( mb_strlen( $text ) > $max ) {
			$errors[] = sprintf( /* translators: 1: 欄位 2: 上限 */ __( '%1$s 最多 %2$s 字。', 'ys-mcp' ), $field, $max );
			return null;
		}
		return $text;
	}

	/**
	 * 日期：''＝清除；YYYY-MM-DD（開始 00:00:00、結束 23:59:59）；YYYY-MM-DD HH:MM[:SS]；YYYY-MM-DDTHH:MM:SS（可帶時區）。
	 *
	 * @param mixed $value 值。
	 * @param bool  $end   是結束日。
	 * @return string|null 'Y-m-d H:i:s'（網站時區）或 ''；不合法回 null。
	 */
	public static function date_value( $value, bool $end ): ?string {
		if ( null === $value || '' === $value ) {
			return '';
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		if ( null !== YSWooHelper::ymd( $value ) ) {
			return $value . ( $end ? ' 23:59:59' : ' 00:00:00' );
		}
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m ) && null !== YSWooHelper::ymd( $m[1] ) && (int) $m[2] < 24 && (int) $m[3] < 60 && (int) ( $m[4] ?? 0 ) < 60 ) {
			return sprintf( '%s %02d:%02d:%02d', $m[1], (int) $m[2], (int) $m[3], (int) ( $m[4] ?? 0 ) );
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+\-]\d{2}:?\d{2})$/', $value ) ) {
			try {
				$dt = new \DateTimeImmutable( $value );
				return $dt->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
			} catch ( \Exception $e ) {
				unset( $e );
				return null;
			}
		}
		return null;
	}

	/**
	 * true／false（也收 1、0、yes、no、"true"、"false"）。
	 *
	 * @param mixed $value 值。
	 */
	public static function to_bool( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) && in_array( $value, [ 0, 1 ], true ) ) {
			return 1 === $value;
		}
		$v = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		if ( in_array( $v, [ '1', 'yes', 'true', 'on' ], true ) ) {
			return true;
		}
		if ( in_array( $v, [ '0', 'no', 'false', 'off' ], true ) ) {
			return false;
		}
		return null;
	}

	/**
	 * 列舉欄位。
	 *
	 * @param array<string, mixed> $row    列。
	 * @param string               $key    鍵。
	 * @param string[]             $allow  可用值。
	 * @param array<string, mixed> $props  （傳址）。
	 * @param string[]             $errors （傳址）。
	 */
	private static function enum( array $row, string $key, array $allow, array &$props, array &$errors ): void {
		if ( ! array_key_exists( $key, $row ) ) {
			return;
		}
		$v = is_scalar( $row[ $key ] ) ? strtolower( trim( (string) $row[ $key ] ) ) : '';
		if ( ! in_array( $v, $allow, true ) ) {
			$errors[] = sprintf( /* translators: 1: 欄位 2: 清單 */ __( '%1$s 只能是 %2$s。', 'ys-mcp' ), $key, implode( __( '、', 'ys-mcp' ), $allow ) );
			return;
		}
		$props[ $key ] = $v;
	}

	/**
	 * 布林欄位。
	 *
	 * @param array<string, mixed> $row    列。
	 * @param string               $key    鍵。
	 * @param string               $prop   WC 屬性。
	 * @param array<string, mixed> $props  （傳址）。
	 * @param string[]             $errors （傳址）。
	 */
	private static function boolean( array $row, string $key, string $prop, array &$props, array &$errors ): void {
		if ( ! array_key_exists( $key, $row ) ) {
			return; // 沒給＝不改。
		}
		$b = self::to_bool( $row[ $key ] );
		if ( null === $b ) {
			$errors[] = sprintf( /* translators: %s: 欄位 */ __( '%s 要是 true 或 false。', 'ys-mcp' ), $key );
			return;
		}
		$props[ $prop ] = $b;
	}

	/**
	 * 整數欄位。
	 *
	 * @param array<string, mixed> $row    列。
	 * @param string               $key    鍵。
	 * @param string               $prop   WC 屬性。
	 * @param int                  $min    最小。
	 * @param int                  $max    最大。
	 * @param array<string, mixed> $props  （傳址）。
	 * @param string[]             $errors （傳址）。
	 */
	private static function integer( array $row, string $key, string $prop, int $min, int $max, array &$props, array &$errors ): void {
		$v = $row[ $key ];
		if ( is_string( $v ) && preg_match( '/^-?\d{1,9}$/', trim( $v ) ) ) {
			$v = (int) $v;
		}
		if ( ! is_int( $v ) || $v < $min || $v > $max ) {
			$errors[] = sprintf( /* translators: 1: 欄位 2: 內容 3: 上限 */ __( '%1$s 要是 %2$s～%3$s 的整數。', 'ys-mcp' ), $key, $min, $max );
			return;
		}
		$props[ $prop ] = $v;
	}

	/**
	 * 重量、尺寸（十進位字串；空字串＝清除）。
	 *
	 * @param mixed                $value  值。
	 * @param string               $label  訊息用。
	 * @param string               $prop   WC 屬性。
	 * @param array<string, mixed> $props  （傳址）。
	 * @param string[]             $errors （傳址）。
	 */
	private static function measure( $value, string $label, string $prop, array &$props, array &$errors ): void {
		if ( null === $value || '' === $value ) {
			$props[ $prop ] = '';
			return;
		}
		$d = YSWooHelper::decimal( $value );
		if ( null === $d ) {
			$errors[] = sprintf( /* translators: %s: 位置 */ __( '%s 要是數字字串（例 "1.5"）；空字串＝清除。', 'ys-mcp' ), $label );
			return;
		}
		$props[ $prop ] = $d;
	}
}
