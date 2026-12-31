<?php
/**
 * 商品匯入：讀 .xlsx 或 CSV 檔、轉成列格式（同 woocommerce-products-import 的 rows）。
 *
 * 來源：媒體庫的附件（attachment_id）或網址；讀檔、拆成一列一列在 YangSheep\MCP\Import\Sheet，這裡只管欄位怎麼對。
 * 格式：
 * - woocommerce：WooCommerce 內建匯出（欄名可以是英文或網站語系的翻譯；「父 > 子」分類、Attribute N …、Meta: …、變體列用 Parent 掛到父商品）。
 * - webtoffee：WebToffee 匯出（post_title… 欄、tax:分類法、meta:欄位、attribute:屬性、變體列用 parent_sku／post_parent）。
 * - custom：mapping 指定「欄名 → 列格式欄位」；店家表格的寫法（1,200、2027/1/31、是／否…）用 YSWooImportCell 轉；
 *   只有庫存數量、沒有管理庫存的欄時，有數字的列一起打開管理庫存（多規格商品的商品那一列除外）；特價是 0 或跟原價一樣的當成沒有特價。
 * 空白儲存格預設＝不改（empty_cells=clear 才清掉）；數字、價格、日期欄裡的 null 當空白（匯出工具與試算表常見）。
 * 狀態收代碼（publish…）也收匯出檔印的標籤（已發佈、草稿…，照網站語系與常見寫法）。
 * 變體列併進父商品那一列的 variations；父商品不在檔案裡時用站上的商品。
 * Meta 欄：rank_math_* 轉成 rank_math；欄位層認得的轉成 fields；其他略過並警告。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Import\Sheet\YSSheet;
use YangSheep\MCP\Import\Sheet\YSSheetCsv;
use YangSheep\MCP\Import\Sheet\YSSheetHeader;
use YangSheep\MCP\Import\Sheet\YSSheetRef;
use YangSheep\MCP\Import\Sheet\YSSheetSource;
use YangSheep\MCP\Import\Sheet\YSSheetStrings;
use YangSheep\MCP\Import\YSImportListHint;

defined( 'ABSPATH' ) || exit;

final class YSWooImportCsv {

	public const FORMATS = [ 'woocommerce', 'webtoffee', 'custom' ];

	/** 檔案最多幾列資料（不含表頭）。 */
	public const MAX_FILE_ROWS = YSSheetCsv::MAX_ROWS;

	/** 一格最多幾個位元組。 */
	public const MAX_CELL = 60000;

	/** 清單欄位最多幾項。 */
	private const MAX_LIST = 50;

	/** 變體可以有的鍵（其他的變體列欄位略過）。 */
	private const VARIATION_KEYS = [ 'id', 'attributes', 'enabled', 'description', 'menu_order', 'image', 'fields', 'sku', 'global_unique_id', 'regular_price', 'sale_price', 'sale_from', 'sale_to', 'tax_class', 'manage_stock', 'stock_quantity', 'stock_status', 'backorders', 'low_stock_amount', 'weight', 'dimensions', 'shipping_class', 'virtual', 'downloadable' ];

	/** custom 的 mapping 可以對到的欄位：鍵 => 型別。 */
	public const TARGETS = [
		'id'                 => 'int',
		'import_key'         => 'text',
		'type'               => 'text',
		'name'               => 'text',
		'slug'               => 'text',
		'status'             => 'text',
		'catalog_visibility' => 'text',
		'featured'           => 'bool',
		'description'        => 'text',
		'short_description'  => 'text',
		'purchase_note'      => 'text',
		'menu_order'         => 'int',
		'reviews_allowed'    => 'bool',
		'comment_status'     => 'text',
		'external_url'       => 'text',
		'button_text'        => 'text',
		'sku'                => 'text',
		'global_unique_id'   => 'text',
		'regular_price'      => 'text',
		'sale_price'         => 'text',
		'sale_from'          => 'text',
		'sale_to'            => 'text',
		'tax_status'         => 'text',
		'tax_class'          => 'text',
		'manage_stock'       => 'bool',
		'stock_quantity'     => 'int',
		'stock_status'       => 'text',
		'backorders'         => 'text',
		'low_stock_amount'   => 'text',
		'sold_individually'  => 'bool',
		'weight'             => 'text',
		'dimensions.length'  => 'text',
		'dimensions.width'   => 'text',
		'dimensions.height'  => 'text',
		'shipping_class'     => 'text',
		'virtual'            => 'bool',
		'downloadable'       => 'bool',
		'categories'         => 'list',
		'tags'               => 'list',
		'brands'             => 'list',
		'images'             => 'list',
		'upsell_skus'        => 'list',
		'cross_sell_skus'    => 'list',
		'grouped_skus'       => 'list',
		'parent'             => 'text',
		'enabled'            => 'bool',
		'skip'               => 'skip',
	];

	/** WooCommerce 匯出的欄名（英文；比對時也用網站語系的翻譯）=> 內部鍵。 */
	private const WC_COLUMNS = [
		'ID'                      => 'id',
		'Type'                    => 'type',
		'SKU'                     => 'sku',
		'GTIN, UPC, EAN, or ISBN' => 'global_unique_id',
		'Name'                    => 'name',
		'Published'               => 'published',
		'Is featured?'            => 'featured',
		'Visibility in catalog'   => 'catalog_visibility',
		'Short description'       => 'short_description',
		'Description'             => 'description',
		'Date sale price starts'  => 'sale_from',
		'Date sale price ends'    => 'sale_to',
		'Tax status'              => 'tax_status',
		'Tax class'               => 'tax_class',
		'In stock?'               => 'in_stock',
		'Stock'                   => 'stock',
		'Low stock amount'        => 'low_stock_amount',
		'Backorders allowed?'     => 'backorders',
		'Sold individually?'      => 'sold_individually',
		'Weight (%s)'             => 'weight',
		'Length (%s)'             => 'length',
		'Width (%s)'              => 'width',
		'Height (%s)'             => 'height',
		'Allow customer reviews?' => 'reviews_allowed',
		'Purchase note'           => 'purchase_note',
		'Sale price'              => 'sale_price',
		'Regular price'           => 'regular_price',
		'Categories'              => 'categories',
		'Tags'                    => 'tags',
		'Shipping class'          => 'shipping_class',
		'Images'                  => 'images',
		'Download limit'          => 'download',
		'Download expiry days'    => 'download',
		'Parent'                  => 'parent',
		'Grouped products'        => 'grouped_skus',
		'Upsells'                 => 'upsell_skus',
		'Cross-sells'             => 'cross_sell_skus',
		'External URL'            => 'external_url',
		'Button text'             => 'button_text',
		'Position'                => 'menu_order',
		'Brands'                  => 'brands',
	];

	/** WooCommerce 匯出的編號欄名樣板。 */
	private const WC_NUMBERED = [
		'Attribute %d name'      => 'attr_name',
		'Attribute %d value(s)'  => 'attr_values',
		'Attribute %d visible'   => 'attr_visible',
		'Attribute %d global'    => 'attr_global',
		'Attribute %d default'   => 'attr_default',
		'Download %d ID'         => 'download',
		'Download %d name'       => 'download',
		'Download %d URL'        => 'download',
	];

	/** WebToffee 的欄名 => 內部鍵。 */
	private const WT_COLUMNS = [
		'id'                     => 'id',
		'post_title'             => 'name',
		'post_name'              => 'slug',
		'post_status'            => 'status',
		'post_content'           => 'description',
		'post_excerpt'           => 'short_description',
		'post_parent'            => 'parent_id',
		'parent_sku'             => 'parent_sku',
		'menu_order'             => 'menu_order',
		'comment_status'         => 'comment_status',
		'sku'                    => 'sku',
		'downloadable'           => 'downloadable',
		'virtual'                => 'virtual',
		'stock'                  => 'stock',
		'manage_stock'           => 'manage_stock',
		'stock_status'           => 'stock_status',
		'backorders'             => 'backorders',
		'sold_individually'      => 'sold_individually',
		'low_stock_amount'       => 'low_stock_amount',
		'regular_price'          => 'regular_price',
		'sale_price'             => 'sale_price',
		'sale_price_dates_from'  => 'sale_from',
		'sale_price_dates_to'    => 'sale_to',
		'weight'                 => 'weight',
		'length'                 => 'length',
		'width'                  => 'width',
		'height'                 => 'height',
		'tax_status'             => 'tax_status',
		'tax_class'              => 'tax_class',
		'visibility'             => 'catalog_visibility',
		'featured'               => 'featured',
		'purchase_note'          => 'purchase_note',
		'product_url'            => 'external_url',
		'button_text'            => 'button_text',
		'upsell_ids'             => 'upsell_ids',
		'crosssell_ids'          => 'crosssell_ids',
		'children'               => 'children',
		'images'                 => 'images',
		'global_unique_id'       => 'global_unique_id',
		'tax:product_type'       => 'type',
		'tax:product_cat'        => 'categories',
		'tax:product_tag'        => 'tags',
		'tax:product_brand'      => 'brands',
		'tax:product_shipping_class' => 'shipping_class',
		'tax:product_visibility' => 'product_visibility',
		'meta:_global_unique_id' => 'global_unique_id',
	];

	/** WebToffee 認得但不匯入的欄（不警告）。 */
	private const WT_SILENT = [ 'post_date', 'post_date_gmt', 'post_author', 'post_password', 'post_modified', 'post_modified_gmt', 'comment_count', 'ping_status', 'product_page_url', 'meta:total_sales', 'meta:_edit_lock', 'meta:_edit_last' ];

	/** 內容是 null（不分大小寫）時當空白的欄（內部鍵）：數字、價格、日期。文字欄不換（商品名稱可以就叫 Null）。 */
	private const NULLABLE = [ 'id', 'parent_id', 'stock', 'stock_quantity', 'low_stock_amount', 'regular_price', 'sale_price', 'sale_from', 'sale_to', 'weight', 'length', 'width', 'height', 'dimensions.length', 'dimensions.width', 'dimensions.height', 'menu_order' ];

	/** 狀態欄的標籤 => 代碼（WordPress 目前語系的標籤另外用 get_post_statuses() 比對）。 */
	private const STATUS_LABELS = [
		'publish' => [ 'published', '已發佈', '已發布', '已发布', '已发表', '發佈', '發布', '发布', '已上架', '上架', '公開' ],
		'draft'   => [ '草稿' ],
		'pending' => [ 'pending review', '待審', '待審中', '待審閱', '待審核', '等待審閱', '等待審核', '待审', '待审核', '等待复审' ],
		'private' => [ 'privately published', '私人', '私密', '私密發佈', '私密發布', '私密发布', '已私密發佈', '不公開' ],
	];

	/** @var array<string, string>|null 狀態標籤（小寫）=> 代碼。 */
	private static ?array $statuses = null;

	/** @var array<string, mixed> 同一個請求裡的解析結果（驗證、核准、執行用同一份內容）。 */
	private static array $cache = [];

	/**
	 * 讀檔並轉成列。
	 *
	 * @param array<string, mixed> $input 工具輸入（attachment_id 或 url、sheet、header_row、format、mapping、encoding、list_separator、empty_cells、match_by）。
	 * @return array{items: array<int, array<string, mixed>>, total: int, csv_rows: int, hash: string, encoding?: string, delimiter?: string, sheet?: string, header_row?: int, notes?: string[], columns: array<string, mixed>, warnings: string[]}|\WP_Error
	 *         items：每個商品一筆 { line, vlines（變體所在的行）, row, error }。
	 */
	public static function load( array $input ) {
		$key = md5( (string) wp_json_encode( array_intersect_key( $input, array_flip( [ 'attachment_id', 'url', 'sheet', 'header_row', 'format', 'mapping', 'encoding', 'list_separator', 'empty_cells', 'match_by' ] ) ) ) . '|' . get_current_user_id() );
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$out                 = self::load_fresh( $input );
		self::$cache         = [ $key => $out ];
		return $out;
	}

	/** 清掉解析快取。 */
	public static function forget(): void {
		self::$cache    = [];
		self::$statuses = null;
	}

	/**
	 * load() 的本體。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function load_fresh( array $input ) {
		$format = (string) ( $input['format'] ?? 'woocommerce' );
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			return new \WP_Error( 'ys_mcp_import_format', 'format 只能是 ' . implode( '、', self::FORMATS ) . '。' );
		}
		if ( 'custom' === $format && ( ! is_array( $input['mapping'] ?? null ) || [] === $input['mapping'] ) ) {
			return new \WP_Error( 'ys_mcp_import_mapping', 'format=custom 要給 mapping（{ 檔案的欄名: 列格式欄位 }）。' );
		}
		$source = YSSheetSource::read( $input );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$hash   = hash( 'sha256', $source['raw'] );
		$parsed = YSSheet::parse( $source, $input );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$warnings = [];
		$columns  = [
			'used'    => [],
			'ignored' => [],
		];
		$empty    = 'clear' === ( $input['empty_cells'] ?? '' ) ? 'clear' : 'skip';
		$sep      = is_string( $input['list_separator'] ?? null ) && '' !== $input['list_separator'] ? (string) $input['list_separator'] : '|';
		if ( 'woocommerce' === $format ) {
			$items = self::convert_wc( $parsed['header'], $parsed['records'], $empty, $columns, $warnings );
		} elseif ( 'webtoffee' === $format ) {
			$items = self::convert_wt( $parsed['header'], $parsed['records'], $empty, $columns, $warnings );
		} else {
			$items = self::convert_custom( $parsed['header'], $parsed['records'], (array) $input['mapping'], $sep, $empty, $columns, $warnings );
		}
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		if ( [] === $columns['used'] ) {
			return new \WP_Error( 'ys_mcp_import_columns', "檔案裡沒有 {$format} 格式認得的欄（format 選對了嗎？檔案的欄名：" . implode( '、', array_slice( $parsed['header'], 0, 30 ) ) . '）。' );
		}
		$lost = 'clear' === $empty ? self::lost_cells( $parsed, $columns, 'custom' === $format ? (array) $input['mapping'] : [] ) : null;
		if ( null !== $lost ) {
			return $lost;
		}
		$items = self::group( $items, (string) ( $input['match_by'] ?? 'sku' ), 'custom' === $format );
		$about = isset( $parsed['sheet'] ) ? [
			'sheet'      => $parsed['sheet'],
			'header_row' => $parsed['header_row'],
			'notes'      => $parsed['notes'],
		] : [
			'encoding'  => $parsed['encoding'],
			'delimiter' => $parsed['delimiter'],
		];
		return [
			'items'    => $items,
			'total'    => count( $items ),
			'csv_rows' => count( $parsed['records'] ),
			'hash'     => $hash,
		] + $about + [
			'columns'  => $columns,
			'warnings' => array_values( array_unique( $warnings ) ),
		];
	}

	/**
	 * CSV 拆成表頭與資料列（YSSheetCsv::records）。
	 *
	 * @param string $text UTF-8 內容。
	 * @return array{header: string[], records: array<int, array{line: int, cells: string[]}>, delimiter: string}|\WP_Error
	 */
	public static function records( string $text ) {
		return YSSheetCsv::records( $text );
	}

	/**
	 * 空白儲存格要清掉資料時（empty_cells: clear），「空白但本來不是空的」格子不能當空白：會把商品原本的資料清掉。
	 *
	 * @param array<string, mixed> $parsed  YSSheet::parse() 的結果。
	 * @param array<string, mixed> $columns 欄位對應（ignored 的欄不看）。
	 * @param array<string, mixed> $mapping format=custom 的對應。
	 * @return \WP_Error|null
	 */
	private static function lost_cells( array $parsed, array $columns, array $mapping ): ?\WP_Error {
		$where = [];
		foreach ( $parsed['lost'] ?? [] as $col => $cells ) {
			$name = $parsed['header'][ $col ] ?? '';
			if ( '' !== $name && 'skip' !== ( $mapping[ $name ] ?? '' ) && ! in_array( $name, $columns['ignored'], true ) ) {
				$where[] = "「{$name}」" . implode( '、', $cells );
			}
		}
		if ( [] === $where ) {
			return null;
		}
		return new \WP_Error( 'ys_mcp_sheet_blank', '這些格子讀到的是空白，但不是真的空的（錯誤值、公式沒有存結果、放在格子裡的圖片，或被合併儲存格蓋住）：' . implode( '；', array_slice( $where, 0, 10 ) ) . '。empty_cells 是 clear，照匯入會把商品原本的資料清掉，所以整個檔案先不匯入。請在 Excel 補好這些格子再試，或改用 empty_cells: skip（空白不改）。' );
	}

	/* ───────────── WooCommerce 格式 ───────────── */

	/**
	 * WooCommerce 匯出格式 → 列。
	 *
	 * @param string[]                         $header   表頭。
	 * @param array<int, array<string, mixed>> $records  資料列。
	 * @param string                           $empty    skip 或 clear。
	 * @param array<string, mixed>             $columns  （傳址）欄位對應。
	 * @param string[]                         $warnings （傳址）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function convert_wc( array $header, array $records, string $empty, array &$columns, array &$warnings ): array {
		$names = [];
		foreach ( self::WC_COLUMNS as $en => $key ) {
			$names[ self::header_norm( $en ) ] = $key;
			$names[ self::header_norm( __( $en, 'woocommerce' ) ) ] = $key; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- 比對 WooCommerce 自己翻譯的欄名
		}
		$patterns = [];
		foreach ( self::WC_NUMBERED as $en => $key ) {
			foreach ( array_unique( [ $en, __( $en, 'woocommerce' ) ] ) as $tpl ) { // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
				$patterns[ '/^' . str_replace( '%d', '(\d+)', preg_quote( self::header_norm( (string) $tpl ), '/' ) ) . '$/u' ] = $key;
			}
		}
		$meta_tpls = array_unique( [ 'Meta: %s', __( 'Meta: %s', 'woocommerce' ) ] ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment
		$map       = [];
		foreach ( $header as $i => $h ) {
			$n = self::header_norm( $h );
			if ( isset( $names[ $n ] ) ) {
				$map[ $i ] = [ $names[ $n ], 0 ];
				continue;
			}
			foreach ( $patterns as $re => $key ) {
				if ( preg_match( $re, $n, $m ) ) {
					$map[ $i ] = [ $key, (int) $m[1] ];
					continue 2;
				}
			}
			foreach ( $meta_tpls as $tpl ) {
				$prefix = trim( str_replace( '%s', '', (string) $tpl ) );
				if ( '' !== $prefix && 0 === stripos( $h, $prefix ) ) {
					$map[ $i ] = [ 'meta', trim( substr( $h, strlen( $prefix ) ) ) ];
					continue 2;
				}
			}
			if ( '' !== $h ) {
				$columns['ignored'][] = $h;
			}
		}
		self::note_used( $map, $header, $columns );
		$downloads = false;
		$items     = [];
		$meta_keys = self::meta_targets( $map, $columns, $warnings );
		foreach ( $records as $rec ) {
			$row   = [];
			$attrs = [];
			$meta  = [];
			$kind  = 'product';
			$ref   = '';
			$own   = 0;
			$error = '';
			foreach ( $map as $i => [ $key, $n ] ) {
				$v = self::cell( $rec['cells'][ $i ] ?? '', $error, (string) $key, 'meta' === $key && isset( $meta_keys['null'][ $n ] ) );
				if ( '' === $v && 'clear' !== $empty ) {
					continue;
				}
				switch ( $key ) {
					case 'id':
						$own = (int) $v;
						if ( $own > 0 ) {
							$row['id'] = $own;
						}
						break;
					case 'type':
						$tokens = array_map( 'trim', explode( ',', strtolower( $v ) ) );
						foreach ( [ 'simple', 'variable', 'grouped', 'external' ] as $t ) {
							if ( in_array( $t, $tokens, true ) ) {
								$row['type'] = $t;
							}
						}
						if ( in_array( 'variation', $tokens, true ) ) {
							$kind = 'variation';
						}
						// virtual／downloadable 只對簡單商品與變體有意義：其他類型沒寫這兩個詞就不送（寫了照送，讓規劃回錯誤）。
						$plain = 'variation' === $kind || 'simple' === ( $row['type'] ?? '' );
						foreach ( [ 'virtual', 'downloadable' ] as $flag ) {
							$has = in_array( $flag, $tokens, true );
							if ( $has || $plain ) {
								$row[ $flag ] = $has;
							}
						}
						if ( ! isset( $row['type'] ) && 'variation' !== $kind && '' !== $v ) {
							$row['type'] = $v; // 讓規劃回錯誤。
						}
						break;
					case 'published':
						$row['status'] = [ '1' => 'publish', '0' => 'draft', '-1' => 'private' ][ trim( $v ) ] ?? self::status_value( $v );
						break;
					case 'description':
					case 'short_description':
					case 'purchase_note':
						$row[ $key ] = strtr( $v, [ '\\\\n' => '\\n', '\\n' => "\n" ] );
						break;
					case 'in_stock':
						$row['stock_status'] = [ '1' => 'instock', '0' => 'outofstock', 'backorder' => 'onbackorder', 'onbackorder' => 'onbackorder' ][ strtolower( trim( $v ) ) ] ?? $v;
						break;
					case 'stock':
						if ( '' === trim( $v ) ) {
							$row['manage_stock'] = false;
						} elseif ( 'parent' !== strtolower( trim( $v ) ) ) {
							$row['manage_stock']   = true;
							$row['stock_quantity'] = self::int_or_text( $v );
						}
						break;
					case 'backorders':
						$row['backorders'] = [ '1' => 'yes', '0' => 'no', 'notify' => 'notify' ][ strtolower( trim( $v ) ) ] ?? $v;
						break;
					case 'featured':
					case 'sold_individually':
					case 'reviews_allowed':
						if ( '' !== $v ) {
							$row[ $key ] = self::bool_or_text( $v );
						}
						break;
					case 'length':
					case 'width':
					case 'height':
						$row['dimensions'][ $key ] = $v;
						break;
					case 'categories':
					case 'tags':
					case 'brands':
					case 'grouped_skus':
					case 'upsell_skus':
					case 'cross_sell_skus':
						$row[ $key ] = self::split( $v, ',', true );
						break;
					case 'images':
						$row['images'] = self::images( self::split( $v, ',', true ) );
						break;
					case 'menu_order':
						$row['menu_order'] = self::int_or_text( $v );
						break;
					case 'parent':
						$ref = trim( $v );
						break;
					case 'download':
						$downloads = $downloads || '' !== $v;
						break;
					case 'attr_name':
					case 'attr_values':
					case 'attr_visible':
					case 'attr_global':
					case 'attr_default':
						$attrs[ $n ][ $key ] = $v;
						break;
					case 'meta':
						$meta[ (string) $n ] = $v;
						break;
					default:
						$row[ $key ] = $v;
				}
			}
			foreach ( $attrs as $a ) {
				$name = trim( (string) ( $a['attr_name'] ?? '' ) );
				if ( '' === $name ) {
					continue;
				}
				if ( 'variation' === $kind ) {
					$row['attributes'][ $name ] = trim( (string) ( $a['attr_values'] ?? '' ) );
					continue;
				}
				$item = [
					'name'    => $name,
					'options' => self::split( (string) ( $a['attr_values'] ?? '' ), ',', true ),
				];
				if ( isset( $a['attr_visible'] ) && '' !== $a['attr_visible'] ) {
					$item['visible'] = self::bool_or_text( $a['attr_visible'] );
				}
				if ( isset( $a['attr_global'] ) && '' !== $a['attr_global'] ) {
					$item['global'] = self::bool_or_text( $a['attr_global'] );
				}
				$row['attributes'][] = $item;
				if ( isset( $a['attr_default'] ) && '' !== trim( $a['attr_default'] ) ) {
					$row['default_attributes'][ $name ] = trim( $a['attr_default'] );
				}
			}
			self::apply_meta( $row, $meta, $meta_keys, (string) $kind, $warnings );
			$items[] = self::item( $rec['line'], $kind, $row, $ref, $own, $error );
		}
		if ( $downloads ) {
			$warnings[] = __( '可下載檔案（Download …）欄不支援匯入，略過。', 'ys-mcp' );
		}
		return $items;
	}

	/* ───────────── WebToffee 格式 ───────────── */

	/**
	 * WebToffee 匯出格式 → 列。
	 *
	 * @param string[]                         $header   表頭。
	 * @param array<int, array<string, mixed>> $records  資料列。
	 * @param string                           $empty    skip 或 clear。
	 * @param array<string, mixed>             $columns  （傳址）。
	 * @param string[]                         $warnings （傳址）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function convert_wt( array $header, array $records, string $empty, array &$columns, array &$warnings ): array {
		$map = [];
		foreach ( $header as $i => $h ) {
			$l = strtolower( trim( $h ) );
			if ( isset( self::WT_COLUMNS[ $l ] ) ) {
				$map[ $i ] = [ self::WT_COLUMNS[ $l ], '' ];
			} elseif ( in_array( $l, self::WT_SILENT, true ) ) {
				continue;
			} elseif ( 0 === strpos( $l, 'attribute_data:' ) ) {
				$map[ $i ] = [ 'attr_data', trim( substr( $h, 15 ) ) ];
			} elseif ( 0 === strpos( $l, 'attribute_default:' ) ) {
				$map[ $i ] = [ 'attr_default', trim( substr( $h, 18 ) ) ];
			} elseif ( 0 === strpos( $l, 'attribute:' ) ) {
				$map[ $i ] = [ 'attr', trim( substr( $h, 10 ) ) ];
			} elseif ( 0 === strpos( $l, 'meta:attribute_' ) ) {
				$map[ $i ] = [ 'var_attr', trim( substr( $h, 15 ) ) ];
			} elseif ( 0 === strpos( $l, 'meta:' ) ) {
				$map[ $i ] = [ 'meta', trim( substr( $h, 5 ) ) ];
			} elseif ( 0 === strpos( $l, 'tax:' ) ) {
				$columns['ignored'][] = $h;
			} elseif ( in_array( $l, [ 'downloadable_files', 'download_limit', 'download_expiry' ], true ) ) {
				$map[ $i ] = [ 'download', '' ];
			} elseif ( '' !== $h ) {
				$columns['ignored'][] = $h;
			}
		}
		self::note_used( $map, $header, $columns );
		$meta_keys = self::meta_targets( $map, $columns, $warnings );
		$downloads = false;
		$items     = [];
		foreach ( $records as $rec ) {
			$row      = [];
			$meta     = [];
			$attrs    = [];
			$var_attr = [];
			$kind     = 'product';
			$ref      = '';
			$own      = 0;
			$error    = '';
			$vis      = null;
			foreach ( $map as $i => [ $key, $n ] ) {
				$v = self::cell( $rec['cells'][ $i ] ?? '', $error, (string) $key, 'meta' === $key && isset( $meta_keys['null'][ $n ] ) );
				if ( '' === $v && 'clear' !== $empty ) {
					continue;
				}
				switch ( $key ) {
					case 'id':
						$own = (int) $v;
						if ( $own > 0 ) {
							$row['id'] = $own;
						}
						break;
					case 'type':
						$t = strtolower( trim( $v ) );
						if ( 'variation' === $t ) {
							$kind = 'variation';
						} else {
							$row['type'] = $t;
						}
						break;
					case 'status':
						$row['status'] = self::status_value( $v );
						break;
					case 'parent_id':
						if ( (int) $v > 0 && '' === $ref ) {
							$ref = 'id:' . (int) $v;
						}
						break;
					case 'parent_sku':
						if ( '' !== trim( $v ) ) {
							$ref = trim( $v );
						}
						break;
					case 'stock':
						if ( '' !== trim( $v ) ) {
							$row['stock_quantity'] = self::int_or_text( $v );
						}
						break;
					case 'downloadable':
					case 'virtual':
					case 'manage_stock':
					case 'sold_individually':
					case 'featured':
						if ( '' !== $v ) {
							$row[ $key ] = self::bool_or_text( $v );
						}
						break;
					case 'sale_from':
					case 'sale_to':
						$row[ $key ] = ctype_digit( trim( $v ) ) && strlen( trim( $v ) ) >= 9 ? wp_date( 'Y-m-d H:i:s', (int) $v ) : $v;
						break;
					case 'length':
					case 'width':
					case 'height':
						$row['dimensions'][ $key ] = $v;
						break;
					case 'menu_order':
						$row['menu_order'] = self::int_or_text( $v );
						break;
					case 'categories':
					case 'tags':
					case 'brands':
						$row[ $key ] = self::split( $v, '|', false );
						break;
					case 'shipping_class':
						$parts                 = self::split( $v, '|', false );
						$row['shipping_class'] = $parts[0] ?? '';
						break;
					case 'product_visibility':
						$vis = array_map( 'trim', explode( '|', strtolower( $v ) ) );
						break;
					case 'upsell_ids':
					case 'crosssell_ids':
					case 'children':
						$field         = [ 'upsell_ids' => 'upsell_skus', 'crosssell_ids' => 'cross_sell_skus', 'children' => 'grouped_skus' ][ $key ];
						$row[ $field ] = array_map( static fn( string $x ): string => ctype_digit( $x ) ? 'id:' . $x : $x, self::split( $v, ( false !== strpos( $v, '|' ) ? '|' : ',' ), false ) );
						break;
					case 'images':
						$row['images'] = self::wt_images( $v );
						break;
					case 'attr':
						$attrs[ $n ]['options'] = self::split( $v, '|', false );
						break;
					case 'attr_data':
						$attrs[ $n ]['data'] = $v;
						break;
					case 'attr_default':
						$attrs[ $n ]['default'] = $v;
						break;
					case 'var_attr':
						$var_attr[ $n ] = $v;
						break;
					case 'download':
						$downloads = $downloads || '' !== $v;
						break;
					case 'meta':
						$meta[ (string) $n ] = $v;
						break;
					default:
						$row[ $key ] = $v;
				}
			}
			if ( null !== $vis && ! isset( $row['catalog_visibility'] ) ) {
				$cat_hidden = in_array( 'exclude-from-catalog', $vis, true );
				$search_off = in_array( 'exclude-from-search', $vis, true );
				$row['catalog_visibility'] = $cat_hidden && $search_off ? 'hidden' : ( $cat_hidden ? 'search' : ( $search_off ? 'catalog' : 'visible' ) );
			}
			if ( null !== $vis && ! isset( $row['featured'] ) ) {
				$row['featured'] = in_array( 'featured', $vis, true );
			}
			if ( isset( $row['stock_quantity'] ) && ! isset( $row['manage_stock'] ) ) {
				$row['manage_stock'] = true;
			}
			if ( 'variation' === $kind ) {
				foreach ( $var_attr as $name => $value ) {
					$row['attributes'][ $name ] = trim( (string) $value );
				}
				if ( isset( $row['status'] ) ) {
					$row['enabled'] = 'publish' === $row['status'];
				}
			} else {
				foreach ( $attrs as $name => $a ) {
					if ( empty( $a['options'] ) ) {
						continue;
					}
					$item = [
						'name'    => (string) $name,
						'options' => $a['options'],
					];
					if ( isset( $a['data'] ) && preg_match( '/^\s*(\d+)?\s*\|\s*([01])\s*\|\s*([01])\s*$/', (string) $a['data'], $m ) ) {
						$item['visible']   = '1' === $m[2];
						$item['variation'] = '1' === $m[3];
					}
					$row['attributes'][] = $item;
					if ( isset( $a['default'] ) && '' !== trim( (string) $a['default'] ) ) {
						$row['default_attributes'][ (string) $name ] = trim( (string) $a['default'] );
					}
				}
			}
			self::apply_meta( $row, $meta, $meta_keys, (string) $kind, $warnings );
			$items[] = self::item( $rec['line'], $kind, $row, $ref, $own, $error );
		}
		if ( $downloads ) {
			$warnings[] = __( '可下載檔案（downloadable_files、download_limit、download_expiry）欄不支援匯入，略過。', 'ys-mcp' );
		}
		return $items;
	}

	/**
	 * WebToffee 的圖片欄：網址 ! alt : 文字 ! title : 文字 | 下一張。
	 *
	 * @param string $v 儲存格。
	 * @return array<int, array<string, mixed>>
	 */
	private static function wt_images( string $v ): array {
		$out = [];
		foreach ( self::split( $v, '|', false ) as $part ) {
			$bits = array_map( 'trim', explode( '!', $part ) );
			$url  = (string) array_shift( $bits );
			if ( '' === $url ) {
				continue;
			}
			$img = self::images( [ $url ] )[0];
			foreach ( $bits as $b ) {
				if ( preg_match( '/^(alt|title)\s*:\s*(.*)$/is', $b, $m ) && '' !== trim( $m[2] ) ) {
					$img[ strtolower( $m[1] ) ] = trim( $m[2] );
				}
			}
			$out[] = $img;
		}
		return $out;
	}

	/* ───────────── 自訂對應 ───────────── */

	/**
	 * mapping 對應 → 列。
	 *
	 * @param string[]                         $header   表頭。
	 * @param array<int, array<string, mixed>> $records  資料列。
	 * @param array<string, mixed>             $mapping  欄名 => 欄位。
	 * @param string                           $sep      清單分隔符號。
	 * @param string                           $empty    skip 或 clear。
	 * @param array<string, mixed>             $columns  （傳址）。
	 * @param string[]                         $warnings （傳址）。
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	private static function convert_custom( array $header, array $records, array $mapping, string $sep, string $empty, array &$columns, array &$warnings ) {
		$map  = [];
		$seen = [];
		foreach ( $header as $i => $h ) {
			if ( ! array_key_exists( $h, $mapping ) ) {
				if ( '' !== $h ) {
					$columns['ignored'][] = $h;
				}
				continue;
			}
			$seen[ $h ] = true;
			$target     = is_string( $mapping[ $h ] ) ? trim( $mapping[ $h ] ) : '';
			if ( isset( self::TARGETS[ $target ] ) ) {
				if ( 'skip' !== self::TARGETS[ $target ] ) {
					$map[ $i ] = [ $target, '' ];
				}
				continue;
			}
			if ( preg_match( '/^(fields|rank_math|attribute)\.(.+)$/u', $target, $m ) && '' !== trim( $m[2] ) ) {
				if ( 'rank_math' === $m[1] && ! in_array( $m[2], YSWooImportRankMath::KEYS, true ) ) {
					return new \WP_Error( 'ys_mcp_import_mapping', "mapping：「{$h}」對到 {$target}，rank_math 只有 " . implode( '、', YSWooImportRankMath::KEYS ) . '。' );
				}
				$map[ $i ] = [ $m[1], trim( $m[2] ) ];
				continue;
			}
			return new \WP_Error( 'ys_mcp_import_mapping', "mapping：「{$h}」對到的「{$target}」不是可以匯入的欄位（可用：" . implode( '、', array_keys( self::TARGETS ) ) . '、fields.欄位名稱、rank_math.鍵、attribute.屬性名稱）。' );
		}
		$missing = array_diff( array_map( 'strval', array_keys( $mapping ) ), array_keys( $seen ) );
		if ( [] !== $missing ) {
			return new \WP_Error( 'ys_mcp_import_mapping', 'mapping 裡的欄名在檔案表頭找不到：' . implode( '、', array_slice( $missing, 0, 20 ) ) . '（檔案的欄名：' . implode( '、', array_slice( $header, 0, 40 ) ) . '）。' );
		}
		$twice = [];
		foreach ( YSSheetHeader::twice( $header ) as $h => $cols ) {
			if ( isset( $map[ $cols[0] ] ) ) {
				$twice[] = '「' . mb_substr( (string) $h, 0, 60 ) . '」（' . implode( '、', array_map( [ YSSheetRef::class, 'letters' ], array_slice( $cols, 0, 10 ) ) ) . ' 欄）';
			}
		}
		if ( [] !== $twice ) {
			return new \WP_Error( 'ys_mcp_import_mapping', 'mapping 對應到的欄名重複，分不出要用哪一欄：' . implode( '、', array_slice( $twice, 0, 10 ) ) . '。請把其中一欄改名，或刪掉不要的那一欄，再重新對應。' );
		}
		foreach ( $map as $i => [ $key ] ) {
			$columns['used'][ $header[ $i ] ] = $key;
		}
		$to    = array_column( $map, 0 );
		$null  = in_array( 'fields', $to, true ) ? YSWooImportFields::nullable()['name'] : [];
		$items = [];
		// 店家的表格多半只有「庫存」、沒有「管理庫存」：有數字的列當成要管理庫存（同 WooCommerce 內建匯入），空白的不動。多規格商品的商品那一列不算，規劃時才看得出來。
		$auto  = ! in_array( 'manage_stock', $to, true );
		$hint  = new YSImportListHint( $sep );
		$sales = [
			'zero' => 0,
			'same' => 0,
		];
		foreach ( $records as $rec ) {
			$cells = array_filter( $rec['cells'], static fn( string $v ): bool => ! YSSheetStrings::blank( $v ) ); // 只有空白（含全形空白）的格子當空白。
			if ( [] === $cells ) {
				continue;
			}
			$row   = [];
			$attrs = [];
			$ref   = '';
			$error = '';
			$own   = 0;
			foreach ( $map as $i => [ $key, $n ] ) {
				$v = self::cell( $cells[ $i ] ?? '', $error, (string) $key, 'fields' === $key && isset( $null[ $n ] ) );
				if ( '' === $v && ( 'clear' !== $empty || 'type' === $key ) ) {
					continue; // 類型清不掉：空白就是沒寫。
				}
				if ( 'fields' === $key ) {
					$row['fields'][ $n ] = $v;
					continue;
				}
				if ( 'rank_math' === $key ) {
					if ( 'schema' === $n ) {
						// schema 儲存格：JSON 或 PHP 序列化的 { 類型: schema } 或 schema 陣列；空的＝刪掉全部。
						$decoded                = YSWooImportRankMath::decode_cell( $v );
						$row['rank_math'][ $n ] = '' === $decoded ? null : $decoded;
						continue;
					}
					$row['rank_math'][ $n ] = in_array( $n, [ 'focus_keywords', 'robots' ], true ) ? self::split( $v, ',', false ) : ( in_array( $n, [ 'pillar_content', 'twitter_use_facebook' ], true ) ? YSWooImportCell::flag( $v ) : ( in_array( $n, [ 'facebook_image_id', 'twitter_image_id' ], true ) ? self::int_or_text( $v ) : $v ) );
					continue;
				}
				if ( 'attribute' === $key ) {
					$attrs[ $n ] = $v;
					continue;
				}
				if ( 'parent' === $key ) {
					$ref = trim( $v );
					continue;
				}
				if ( 'status' === $key ) {
					$v = self::status_value( $v );
				}
				$type = self::TARGETS[ $key ];
				if ( 'int' === $type ) {
					$v = self::int_or_text( $v );
					$v = is_int( $v ) ? $v : YSWooImportCell::int( $v );
					if ( 'id' === $key ) {
						$own = is_int( $v ) ? $v : 0;
					}
				} elseif ( 'bool' === $type ) {
					if ( '' === $v ) {
						continue;
					}
					$v = YSWooImportCell::flag( $v );
				} elseif ( 'list' === $type ) {
					$hint->look( (string) $header[ $i ], (string) $v );
					$v = self::split( (string) $v, $sep, false );
					if ( 'images' === $key ) {
						$v = self::images( $v );
					}
				} else {
					$v = YSWooImportCell::read( (string) $key, $v );
				}
				if ( 0 === strpos( $key, 'dimensions.' ) ) {
					$row['dimensions'][ substr( $key, 11 ) ] = $v;
					continue;
				}
				$row[ $key ] = $v;
			}
			if ( $auto && is_int( $row['stock_quantity'] ?? null ) ) {
				$row['manage_stock'] = YSWooImportStoreSheet::AUTO_STOCK;
			}
			$none = YSWooImportStoreSheet::no_sale( $row );
			if ( '' !== $none ) {
				$row['sale_price'] = '';
				++$sales[ $none ];
			}
			$kind = '' !== $ref ? 'variation' : 'product';
			foreach ( $attrs as $name => $v ) {
				if ( 'variation' === $kind ) {
					$row['attributes'][ $name ] = trim( (string) $v );
				} elseif ( '' !== trim( (string) $v ) ) {
					$hint->look( (string) $name, (string) $v, true );
					$row['attributes'][] = [
						'name'    => (string) $name,
						'options' => self::split( (string) $v, $sep, false ),
					];
				}
			}
			$items[] = self::item( $rec['line'], $kind, $row, $ref, $own, $error );
		}
		if ( [] === $items ) {
			return new \WP_Error( 'ys_mcp_import_empty', '檔案只有表頭，沒有資料列。' );
		}
		if ( $sales['zero'] > 0 ) {
			$warnings[] = sprintf( /* translators: %s: 數量 */ __( '特價是 0 的 %s 列當成沒有特價，不會以 0 元販售。', 'ys-mcp' ), $sales['zero'] );
		}
		if ( $sales['same'] > 0 ) {
			$warnings[] = sprintf( /* translators: %s: 數量 */ __( '特價跟原價一樣的 %s 列當成沒有特價。', 'ys-mcp' ), $sales['same'] );
		}
		$warnings = array_merge( $warnings, $hint->notes() );
		return $items;
	}

	/* ───────────── 變體併進父商品 ───────────── */

	/**
	 * 變體列併進父商品那一列；父商品不在檔案裡就用站上的（只帶比對欄位）。
	 *
	 * @param array<int, array<string, mixed>> $items    item()。
	 * @param string                           $match_by 比對方式。
	 * @param bool                             $shop     格式是 custom。
	 * @return array<int, array<string, mixed>> 每個商品一筆 { line, vlines, row, error }。
	 */
	private static function group( array $items, string $match_by, bool $shop ): array {
		$out     = [];
		$by_sku  = [];
		$by_id   = [];
		$synth   = [];
		foreach ( $items as $it ) {
			if ( 'product' !== $it['kind'] ) {
				continue;
			}
			$pos         = count( $out );
			$out[ $pos ] = [
				'line'   => $it['line'],
				'vlines' => [],
				'row'    => $it['row'],
				'error'  => $it['error'],
			];
			if ( is_string( $it['row']['sku'] ?? null ) && '' !== trim( $it['row']['sku'] ) ) {
				$by_sku[ trim( $it['row']['sku'] ) ] = $pos;
			}
			if ( $it['own'] > 0 ) {
				$by_id[ $it['own'] ] = $pos;
			}
		}
		foreach ( $items as $it ) {
			if ( 'variation' !== $it['kind'] ) {
				continue;
			}
			$ref = $it['ref'];
			$pos = null;
			if ( preg_match( '/^id:(\d+)$/i', $ref, $m ) ) {
				$pos = $by_id[ (int) $m[1] ] ?? null;
			} elseif ( '' !== $ref ) {
				$pos = $by_sku[ $ref ] ?? null;
			}
			if ( null === $pos && '' !== $ref ) {
				$pid = YSWooImportLinks::resolve( $ref );
				if ( $pid > 0 ) {
					if ( ! isset( $synth[ $pid ] ) ) {
						$row = self::parent_row( $pid, $match_by, $shop );
						if ( is_wp_error( $row ) ) {
							$out[] = [
								'line'   => $it['line'],
								'vlines' => [],
								'row'    => [],
								'error'  => $row->get_error_message(),
							];
							continue;
						}
						$synth[ $pid ] = count( $out );
						$out[]         = [
							'line'   => $it['line'],
							'vlines' => [],
							'row'    => $row,
							'error'  => '',
						];
					}
					$pos = $synth[ $pid ];
				}
			}
			if ( null === $pos ) {
				$out[] = [
					'line'   => $it['line'],
					'vlines' => [],
					'row'    => [],
					'error'  => '' === $ref ? __( '這是變體列，但沒有父商品（Parent／parent_sku／post_parent）。', 'ys-mcp' ) : sprintf( /* translators: %s: 內容 */ __( '變體的父商品「%s」不在這個檔案裡，站上也找不到。', 'ys-mcp' ), mb_substr( $ref, 0, 80 ) ),
				];
				continue;
			}
			$src = $it['row'];
			if ( isset( $src['images'] ) && ! isset( $src['image'] ) && is_array( $src['images'] ) && [] !== $src['images'] ) {
				$src['image'] = $src['images'][0]; // 變體只有一張圖。
			}
			if ( isset( $src['status'] ) && ! isset( $src['enabled'] ) ) {
				$src['enabled'] = 'publish' === $src['status'];
			}
			$v = array_intersect_key( $src, array_flip( self::VARIATION_KEYS ) );
			if ( 'id' !== $match_by ) {
				unset( $v['id'] );
			}
			if ( '' !== $it['error'] ) {
				$out[ $pos ]['error'] = trim( sprintf( /* translators: 1: 內容 2: 列號 3: 內容 */ __( '%1$s 第 %2$s 行（變體）：%3$s', 'ys-mcp' ), $out[ $pos ]['error'], $it['line'], $it['error'] ) );
			}
			$out[ $pos ]['row']['variations'][] = $v;
			$out[ $pos ]['vlines'][]            = $it['line'];
		}
		return array_values( $out );
	}

	/**
	 * 父商品不在檔案裡：用站上的商品組一列（只有比對欄位，變體另外加）。
	 *
	 * @param int    $pid      商品。
	 * @param string $match_by 比對方式。
	 * @param bool   $shop     格式是 custom。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function parent_row( int $pid, string $match_by, bool $shop ) {
		$product = wc_get_product( $pid );
		if ( ! $product instanceof \WC_Product || ! $product->is_type( 'variable' ) ) {
			return new \WP_Error( 'ys_mcp_import_parent', $shop ? YSWooImportStoreSheet::not_variable( $pid ) : sprintf( /* translators: %s: ID */ __( '變體的父商品 #%s 不是可變商品。', 'ys-mcp' ), $pid ) );
		}
		switch ( $match_by ) {
			case 'id':
				return [ 'id' => $pid ];
			case 'sku':
				$v = (string) $product->get_sku( 'edit' );
				break;
			case 'global_unique_id':
				$v = is_callable( [ $product, 'get_global_unique_id' ] ) ? (string) $product->get_global_unique_id( 'edit' ) : '';
				break;
			default:
				$v = (string) $product->get_meta( YSWooImportPlanner::META_IMPORT_KEY, true, 'edit' );
		}
		if ( '' === $v ) {
			return new \WP_Error( 'ys_mcp_import_parent', sprintf( /* translators: 1: ID 2: 內容 */ __( '變體的父商品 #%1$s 沒有 %2$s，對不到；請改用 match_by=id 或把父商品那一列放進檔案。', 'ys-mcp' ), $pid, $match_by ) );
		}
		return [ $match_by => $v ];
	}

	/* ───────────── 小工具 ───────────── */

	/**
	 * 一筆。
	 *
	 * @param int                  $line  行號。
	 * @param string               $kind  product 或 variation。
	 * @param array<string, mixed> $row   列。
	 * @param string               $ref   變體的父商品。
	 * @param int                  $own   ID 欄。
	 * @param string               $error 錯誤。
	 * @return array<string, mixed>
	 */
	private static function item( int $line, string $kind, array $row, string $ref, int $own, string $error ): array {
		return [
			'line'  => $line,
			'kind'  => $kind,
			'row'   => $row,
			'ref'   => $ref,
			'own'   => $own,
			'error' => $error,
		];
	}

	/**
	 * 狀態欄：代碼原樣；匯出檔印的標籤（已發佈、草稿…）換成代碼；都不是就原樣回（讓規劃回錯誤）。
	 *
	 * @param string $v 值。
	 */
	private static function status_value( string $v ): string {
		$t = mb_strtolower( trim( $v ) );
		if ( '' === $t || in_array( $t, YSWooImportProps::STATUSES, true ) ) {
			return $t;
		}
		if ( null === self::$statuses ) {
			self::$statuses = [];
			foreach ( self::STATUS_LABELS as $code => $labels ) {
				self::$statuses += array_fill_keys( $labels, $code );
			}
			foreach ( get_post_statuses() as $code => $label ) {
				if ( in_array( (string) $code, YSWooImportProps::STATUSES, true ) ) {
					self::$statuses[ mb_strtolower( trim( (string) $label ) ) ] = (string) $code;
				}
			}
		}
		return self::$statuses[ $t ] ?? $v;
	}

	/**
	 * 儲存格：去掉試算表防公式注入的前置單引號；太長記錯誤；數字、價格、日期欄的 null 當空白。
	 *
	 * @param string $v     值。
	 * @param string $error （傳址）。
	 * @param string $key   內部鍵（哪一欄）。
	 * @param bool   $null  這一欄的 null 也當空白（數字、日期類的自訂欄位）。
	 */
	private static function cell( string $v, string &$error, string $key = '', bool $null = false ): string {
		if ( strlen( $v ) > self::MAX_CELL ) {
			$error = sprintf( /* translators: %s: 上限 */ __( '有儲存格超過 %s 位元組。', 'ys-mcp' ), self::MAX_CELL );
			return '';
		}
		if ( strlen( $v ) >= 2 && "'" === $v[0] && in_array( $v[1], [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
			$v = substr( $v, 1 );
		}
		if ( 'null' === strtolower( trim( $v ) ) && ( $null || in_array( $key, self::NULLABLE, true ) ) ) {
			return '';
		}
		return $v;
	}

	/**
	 * 清單：用分隔符號切開（逗號可以用 \, 跳脫）、去空白、去空的。
	 *
	 * @param string $v       值。
	 * @param string $sep     分隔符號。
	 * @param bool   $escaped 支援 \, 跳脫（WooCommerce 格式）。
	 * @return string[]
	 */
	public static function split( string $v, string $sep, bool $escaped ): array {
		if ( '' === trim( $v ) ) {
			return [];
		}
		$parts = $escaped && ',' === $sep ? preg_split( '/(?<!\\\\),/', $v ) : explode( $sep, $v );
		$out   = [];
		foreach ( (array) $parts as $p ) {
			$p = trim( $escaped ? str_replace( '\\,', ',', (string) $p ) : (string) $p );
			if ( '' !== $p ) {
				$out[] = $p;
			}
		}
		return array_slice( $out, 0, self::MAX_LIST );
	}

	/**
	 * 圖片網址 → images（本站媒體庫的網址直接用附件）。
	 *
	 * @param string[] $urls 網址。
	 * @return array<int, array<string, mixed>>
	 */
	private static function images( array $urls ): array {
		$out = [];
		foreach ( $urls as $url ) {
			$att = ctype_digit( $url ) ? (int) $url : (int) attachment_url_to_postid( $url );
			$out[] = $att > 0 && 'attachment' === get_post_type( $att ) ? [ 'attachment_id' => $att ] : [ 'url' => $url ];
		}
		return $out;
	}

	/**
	 * 整數字串轉整數（不是整數原樣回傳，讓規劃回錯誤）。
	 *
	 * @param string $v 值。
	 * @return int|string
	 */
	private static function int_or_text( string $v ) {
		$t = trim( $v );
		return preg_match( '/^-?\d{1,12}$/', $t ) ? (int) $t : $t;
	}

	/**
	 * 布林字串轉布林（1、0、yes、no、true、false）。
	 *
	 * @param string $v 值。
	 * @return bool|string
	 */
	private static function bool_or_text( string $v ) {
		$b = YSWooImportProps::to_bool( strtolower( trim( $v ) ) );
		return null === $b ? $v : $b;
	}

	/**
	 * 表頭正規化：去掉結尾括號（單位）、小寫、去空白。
	 *
	 * @param string $h 欄名。
	 */
	private static function header_norm( string $h ): string {
		$h = (string) preg_replace( '/\s*[\(（][^\)）]*[\)）]\s*$/u', '', trim( $h ) );
		return mb_strtolower( trim( $h ) );
	}

	/**
	 * 記下用到的欄（meta 欄由 meta_targets() 記）。
	 *
	 * @param array<int, array{0: string, 1: mixed}> $map     對應。
	 * @param string[]                               $header  表頭。
	 * @param array<string, mixed>                   $columns （傳址）。
	 */
	private static function note_used( array $map, array $header, array &$columns ): void {
		foreach ( $map as $i => [ $key ] ) {
			if ( 'meta' !== $key ) {
				$columns['used'][ $header[ $i ] ] = $key;
			}
		}
	}

	/**
	 * Meta 欄的去向：Rank Math 的 → rank_math；欄位層用 storage 的 meta key 認得的 → fields（換成欄位名稱）；
	 * 商品 ID 0 時對不上、但名稱是站上某個 ACF 欄位的 → later（逐列用商品與預計的分類再對一次，ACF 依商品分類／類型限定的欄位群組；審查 15）；其他略過並警告。
	 *
	 * @param array<int, array{0: string, 1: mixed}> $map      對應。
	 * @param array<string, mixed>                   $columns  （傳址）。
	 * @param string[]                               $warnings （傳址）。
	 * @return array{targets: array<string, string>, keys: array<string, array<string, string>>, null: array<string, true>} targets：meta key => rank_math、fields、later、import_key 或 skip；keys：product／product_variation 的 meta key => 欄位名稱；null：內容是 null 就當空白的 meta key。
	 */
	private static function meta_targets( array $map, array &$columns, array &$warnings ): array {
		$names = [];
		foreach ( $map as [ $key, $n ] ) {
			if ( 'meta' === $key ) {
				$names[] = (string) $n;
			}
		}
		$keys = [
			'product'           => [],
			'product_variation' => [],
		];
		if ( [] !== $names ) {
			$keys['product']           = YSWooImportFields::meta_keys( 'product', 0 );
			$keys['product_variation'] = YSWooImportFields::meta_keys( 'product_variation', 0 );
		}
		// 名稱是站上某個 ACF 欄位、只是新商品看不到（位置規則限定分類或類型）的，才逐列再對。
		$acf     = [] !== $names && YSWooImportFields::available() ? YSWooImportFields::acf_names() : [];
		$out     = [];
		$skipped = [];
		$pending = [];
		foreach ( $names as $n ) {
			if ( YSWooImportRankMath::is_meta( $n ) ) {
				$out[ $n ] = 'rank_math';
			} elseif ( YSWooImportPlanner::META_IMPORT_KEY === $n ) {
				$out[ $n ] = 'import_key';
			} elseif ( isset( $keys['product'][ $n ] ) || isset( $keys['product_variation'][ $n ] ) ) {
				$out[ $n ] = 'fields';
			} elseif ( isset( $acf[ $n ] ) ) {
				$out[ $n ]  = 'later';
				$pending[] = $n;
			} else {
				$out[ $n ]  = 'skip';
				$skipped[] = $n;
			}
		}
		foreach ( $out as $n => $t ) {
			if ( 'fields' === $t ) {
				$columns['used'][ 'meta:' . $n ] = 'fields.' . ( $keys['product'][ $n ] ?? $keys['product_variation'][ $n ] );
			} elseif ( 'later' === $t ) {
				$columns['used'][ 'meta:' . $n ] = 'fields（逐列照商品的分類再對）';
			} elseif ( 'skip' !== $t ) {
				$columns['used'][ 'meta:' . $n ] = $t;
			}
		}
		if ( [] !== $pending ) {
			$warnings[] = sprintf( /* translators: 1: 清單 2: 數量 */ __( 'meta 欄位在新商品看不到對應的欄位，逐列照這個商品（與預計的分類、類型）再對一次，還是對不上的略過：%1$s%2$s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_slice( $pending, 0, 30 ) ), count( $pending ) > 30 ? '…' : '' );
		}
		if ( [] !== $skipped ) {
			$columns['ignored'] = array_merge( $columns['ignored'], array_map( static fn( string $n ): string => 'meta:' . $n, $skipped ) );
			$warnings[]         = sprintf( /* translators: 1: 清單 2: 數量 */ __( 'meta 欄位不是欄位層認得的欄位，略過：%1$s%2$s（要匯入請網站管理員到「MCP 系統設定 → 自訂欄位」開放，或註冊成 show_in_rest 的 meta、在模組、ACF、JetEngine 宣告；用 fields-schema 查）。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_slice( $skipped, 0, 30 ) ), count( $skipped ) > 30 ? '…' : '' );
		}
		return [
			'targets' => $out,
			'keys'    => $keys,
			'null'    => in_array( 'fields', $out, true ) || in_array( 'later', $out, true ) ? YSWooImportFields::nullable()['meta'] : [],
		];
	}

	/**
	 * 把一列的 meta 套到 rank_math、fields（欄位名稱）、csv_meta（逐列再對）、import_key。
	 *
	 * @param array<string, mixed>  $row      （傳址）列。
	 * @param array<string, string> $meta     meta key => 值。
	 * @param array<string, mixed>  $plan     meta_targets()。
	 * @param string                $kind     列的種類（variation＝變體列）。
	 * @param string[]              $warnings （傳址）。
	 */
	private static function apply_meta( array &$row, array $meta, array $plan, string $kind, array &$warnings ): void {
		$rm  = [];
		$sub = 'variation' === $kind ? 'product_variation' : 'product';
		foreach ( $meta as $n => $v ) {
			$n = (string) $n;
			$t = $plan['targets'][ $n ] ?? 'skip';
			if ( 'rank_math' === $t ) {
				$rm[ $n ] = $v;
			} elseif ( 'fields' === $t || 'later' === $t ) {
				$name = $plan['keys'][ $sub ][ $n ] ?? '';
				if ( '' !== $name ) {
					$row['fields'][ $name ] = YSWooImportRankMath::decode_cell( $v );
				} elseif ( 'product' === $sub ) {
					$row[ YSWooImportPlanner::CSV_META ][ $n ] = YSWooImportRankMath::decode_cell( $v );
				}
			} elseif ( 'import_key' === $t && '' !== trim( $v ) && ! isset( $row['import_key'] ) ) {
				$row['import_key'] = trim( $v );
			}
		}
		if ( [] !== $rm ) {
			$converted = YSWooImportRankMath::from_meta( $rm, $warnings );
			if ( [] !== $converted ) {
				$row['rank_math'] = $converted;
			}
		}
	}
}
