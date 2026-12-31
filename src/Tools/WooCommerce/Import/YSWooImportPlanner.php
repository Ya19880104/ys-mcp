<?php
/**
 * 商品匯入：規劃（唯讀）——每列判斷建立／更新／略過、驗證所有欄位、解析分類與屬性、欄位層與 Rank Math、算出要不要核准。
 *
 * 比對（match_by）：id、sku（預設）、global_unique_id、import_key（_ys_mcp_import_key，例：來源網址）。
 * 找到：on_existing＝update（預設）或 skip；找不到：on_missing＝create（預設）或 skip。
 * 比對值是空的（例：沒有 SKU）一律當新增（警告：重複匯入會建重複的商品）。match_by=id 找不到時新增成新商品（新 ID，警告）。
 * update_fields：只更新列出的欄位群（像 WP All Import 的「Choose which data to update」），其他欄位略過；新增的列一律全部套用。
 * 欄位群：見 GROUPS；變體上的欄位照同一張表分群（例 update_fields: ["price"] 只改商品與變體的價格）。
 * on_price_conflict：這一列給了價格、自訂欄位的計算也算出價格而且不一樣時照哪邊（error 預設＝這一列不合格；row＝這一列；computed＝算出的）。
 *   選 row 時，價格不在 update_fields 就完全不動售價（held_prices()）。
 * 核准：任何一列會變成上架（publish、private）或更新已上架（publish、private、future）的商品 → 要核准；只建或改草稿、待審 → 自動。
 * 新增的商品沒給 status 一律是草稿。這裡只讀不寫；寫入由 YSWooImportWriter 照同一份規劃做。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Tools\WooCommerce\YSWooHelper;
use YangSheep\MCP\Tools\WooCommerce\YSWooPermission;

defined( 'ABSPATH' ) || exit;

final class YSWooImportPlanner {

	public const MAX_ROWS             = 50;
	public const MAX_PREVIEW_ROWS     = 100;
	public const MAX_VARIATIONS       = 100;
	public const MAX_VARIATIONS_TOTAL = 300;
	public const META_IMPORT_KEY      = '_ys_mcp_import_key';
	public const MAX_IMPORT_KEY       = 500;

	public const MATCH_BY = [ 'id', 'sku', 'global_unique_id', 'import_key' ];

	/** 欄位群 => 列的鍵。 */
	public const GROUPS = [
		'content'     => [ 'name', 'slug', 'description', 'short_description', 'purchase_note', 'menu_order', 'reviews_allowed', 'comment_status' ],
		'status'      => [ 'status', 'catalog_visibility', 'featured' ],
		'identifiers' => [ 'sku', 'global_unique_id' ],
		'price'       => [ 'regular_price', 'sale_price', 'sale_from', 'sale_to', 'tax_status', 'tax_class' ],
		'inventory'   => [ 'manage_stock', 'stock_quantity', 'stock_status', 'backorders', 'low_stock_amount', 'sold_individually' ],
		'shipping'    => [ 'weight', 'dimensions', 'shipping_class', 'virtual', 'downloadable' ],
		'taxonomies'  => [ 'categories', 'tags', 'brands' ],
		'attributes'  => [ 'attributes', 'default_attributes' ],
		'variations'  => [ 'variations' ],
		'linked'      => [ 'upsell_skus', 'cross_sell_skus', 'grouped_skus' ],
		'external'    => [ 'external_url', 'button_text' ],
		'images'      => [ 'images' ],
		'fields'      => [ 'fields', self::CSV_META ],
		'rank_math'   => [ 'rank_math' ],
	];

	/** 檔案匯入時欄位層（商品 ID 0）還對不上的 meta 欄（meta key => 值）：逐列用商品與預計的分類再對一次（只有檔案轉出來的列有）。 */
	public const CSV_META = 'csv_meta';

	/** 變體的鍵 => 欄位群。 */
	public const VARIATION_GROUPS = [
		'description'      => 'content',
		'menu_order'       => 'content',
		'enabled'          => 'status',
		'sku'              => 'identifiers',
		'global_unique_id' => 'identifiers',
		'regular_price'    => 'price',
		'sale_price'       => 'price',
		'sale_from'        => 'price',
		'sale_to'          => 'price',
		'tax_class'        => 'price',
		'manage_stock'     => 'inventory',
		'stock_quantity'   => 'inventory',
		'stock_status'     => 'inventory',
		'backorders'       => 'inventory',
		'low_stock_amount' => 'inventory',
		'weight'           => 'shipping',
		'dimensions'       => 'shipping',
		'shipping_class'   => 'shipping',
		'virtual'          => 'shipping',
		'downloadable'     => 'shipping',
		'image'            => 'images',
		'fields'           => 'fields',
		'attributes'       => 'attributes',
	];

	/** 永遠看的鍵（比對與樂觀鎖）。 */
	public const ALWAYS = [ 'id', 'import_key', 'type', 'expected_modified' ];

	public const TYPES = [ 'simple', 'variable', 'external', 'grouped' ];

	/** 價格不一樣時照哪邊。 */
	public const PRICE_RULES = [ 'error', 'row', 'computed' ];

	/** 上架中的狀態（更新這些商品要核准）。 */
	public const LIVE = [ 'publish', 'private', 'future' ];

	/**
	 * 工具參數 → 選項。
	 *
	 * @param mixed $input 輸入。
	 * @return array{match_by: string, on_existing: string, on_missing: string, update_fields: string[]|null, create_missing_terms: bool, on_price_conflict: string, format: string}
	 *         format：檔案匯入的格式（跟著工作存；不是檔案匯入時是空字串）。custom 的列多看幾件事（YSWooImportStoreSheet）。
	 */
	public static function options( $input ): array {
		$input  = is_array( $input ) ? $input : [];
		$fields = null;
		if ( isset( $input['update_fields'] ) && is_array( $input['update_fields'] ) ) {
			$fields = array_values( array_intersect( array_keys( self::GROUPS ), array_map( 'strval', $input['update_fields'] ) ) );
		}
		return [
			'match_by'             => in_array( $input['match_by'] ?? '', self::MATCH_BY, true ) ? (string) $input['match_by'] : 'sku',
			'on_existing'          => 'skip' === ( $input['on_existing'] ?? '' ) ? 'skip' : 'update',
			'on_missing'           => 'skip' === ( $input['on_missing'] ?? '' ) ? 'skip' : 'create',
			'update_fields'        => $fields,
			'create_missing_terms' => ! empty( $input['create_missing_terms'] ),
			'on_price_conflict'    => in_array( $input['on_price_conflict'] ?? '', self::PRICE_RULES, true ) ? (string) $input['on_price_conflict'] : 'error',
			'format'               => in_array( $input['format'] ?? '', YSWooImportCsv::FORMATS, true ) ? (string) $input['format'] : '',
		];
	}

	/**
	 * 規劃一批。
	 *
	 * @param array<int, mixed>    $rows 列。
	 * @param array<string, mixed> $opts options()。
	 * @param array<string, mixed> $ctx  lines（列索引 => 檔案行號）、file_skus（整個檔案會寫的 SKU，延後關聯用）。
	 * @return array{rows: array<int, array<string, mixed>>, counts: array<string, int>, live: bool, invalid: int, image_pending: int, price_conflicts: int}
	 *         price_conflicts：這一列給的價格跟自訂欄位算出的不一樣的有幾列。
	 */
	public static function plan( array $rows, array $opts, array $ctx = [] ): array {
		$rows  = array_values( $rows );
		$batch = self::batch_index( $rows, $opts );
		if ( isset( $ctx['file_skus'] ) && is_array( $ctx['file_skus'] ) ) {
			$batch['skus'] = array_merge( $batch['skus'], $ctx['file_skus'] );
		}
		$plans  = [];
		$counts = [
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
			'error'  => 0,
		];
		$live    = false;
		$pending = 0;
		$total_v = 0;
		foreach ( $rows as $i => $row ) {
			$p = self::row( $i, $row, $opts, $batch, $ctx );
			$total_v += count( $p['variations'] );
			if ( 'error' !== $p['action'] && $total_v > self::MAX_VARIATIONS_TOTAL && empty( $ctx['no_total_limit'] ) ) {
				$p['errors'][] = sprintf( /* translators: %s: 上限 */ __( '這一批的變體合計超過 %s 個，請分批送。', 'ys-mcp' ), self::MAX_VARIATIONS_TOTAL );
				$p['action']   = 'error';
			}
			++$counts[ $p['action'] ];
			$live     = $live || $p['live'];
			$pending += $p['image_pending'];
			$plans[]  = $p;
		}
		return [
			'rows'          => $plans,
			'counts'        => $counts,
			'live'          => $live,
			'invalid'       => $counts['error'],
			'image_pending' => $pending,
			'price_conflicts' => count( array_filter( $plans, static fn( array $p ): bool => ! empty( $p['price_conflict'] ) ) ),
		];
	}

	/**
	 * 只做比對（檔案匯入的核准單用：整個檔案算建立／更新／略過與上架數，不逐欄驗證）。
	 *
	 * @param array<int, mixed>    $rows 列。
	 * @param array<string, mixed> $opts options()。
	 * @return array{counts: array<string, int>, live: int, errors: array<int, string>, dup: array<int, array{0: string, 1: string, 2: int, 3: string}>, fp: string[]}
	 *         dup＝errors 裡跟別列重複的（dup_text() 的 $dup）；fp＝每列的比對指紋（只看商品本身，同 fingerprint( $p, false )）。
	 */
	public static function match_only( array $rows, array $opts ): array {
		$batch  = self::batch_index( array_values( $rows ), $opts );
		$counts = [
			'create' => 0,
			'update' => 0,
			'skip'   => 0,
			'error'  => 0,
		];
		$live   = 0;
		$errors = [];
		$fp     = [];
		$ids    = [];
		foreach ( array_values( $rows ) as $i => $row ) {
			$row = is_array( $row ) ? $row : [];
			if ( isset( $batch['dup'][ $i ] ) ) {
				++$counts['error'];
				$errors[ $i ] = self::dup_text( $batch['dup'][ $i ] );
				$fp[ $i ]     = 'e';
				continue;
			}
			$m = self::match( $row, $opts );
			if ( '' !== $m['error'] ) {
				++$counts['error'];
				$errors[ $i ] = $m['error'];
				$fp[ $i ]     = 'e';
				continue;
			}
			$action = null !== $m['product'] ? ( 'skip' === $opts['on_existing'] ? 'skip' : 'update' ) : ( 'skip' === $opts['on_missing'] ? 'skip' : 'create' );
			$pid    = null !== $m['product'] ? (int) $m['product']->get_id() : 0;
			$fp[ $i ] = [ 'create' => 'c', 'skip' => 's' . $pid, 'update' => 'u' . $pid ][ $action ];
			if ( 'update' === $action ) {
				$ids[ $i ] = $pid;
			}
			++$counts[ $action ];
			$status = is_string( $row['status'] ?? null ) ? $row['status'] : '';
			if ( null !== $opts['update_fields'] && 'update' === $action && ! in_array( 'status', $opts['update_fields'], true ) ) {
				$status = '';
			}
			if ( 'skip' !== $action && ( in_array( $status, [ 'publish', 'private' ], true ) || ( null !== $m['product'] && in_array( $m['product']->get_status(), self::LIVE, true ) ) ) ) {
				++$live;
			}
		}
		$mod = self::modified( array_values( $ids ) );
		foreach ( $ids as $i => $pid ) {
			$fp[ $i ] .= '@' . ( $mod[ $pid ] ?? '' );
		}
		ksort( $fp );
		return [
			'counts' => $counts,
			'live'   => $live,
			'errors' => $errors,
			'dup'    => $batch['dup'],
			'fp'     => array_values( $fp ),
		];
	}

	/**
	 * 一列的比對指紋（審查 3：核准單記下預覽時的值，執行時重新規劃再比，對不上那一列就不寫）。
	 * 不合格＝e；建立＝c；略過＝s<商品 id>；更新＝u<商品 id>@<修改時間 GMT>，$with_variations 時再接「,<變體 id>@<修改時間>」（id 由小到大）。
	 * 修改時間直接查資料表（別的程序剛改的也看得到）。檔案匯入只比商品本身（match_only() 的 fp）。
	 *
	 * @param array<string, mixed> $p               plan() 的一列。
	 * @param bool                 $with_variations 連既有的變體一起比。
	 */
	public static function fingerprint( array $p, bool $with_variations = true ): string {
		$pid = (int) ( $p['product_id'] ?? 0 );
		switch ( (string) ( $p['action'] ?? '' ) ) {
			case 'create':
				return 'c';
			case 'skip':
				return 's' . $pid;
			case 'update':
				$vids = [];
				if ( $with_variations ) {
					foreach ( (array) ( $p['variations'] ?? [] ) as $v ) {
						if ( (int) ( $v['id'] ?? 0 ) > 0 ) {
							$vids[] = (int) $v['id'];
						}
					}
					sort( $vids );
				}
				$mod = self::modified( array_merge( [ $pid ], $vids ) );
				$out = 'u' . $pid . '@' . ( $mod[ $pid ] ?? '' );
				foreach ( $vids as $vid ) {
					$out .= ',' . $vid . '@' . ( $mod[ $vid ] ?? '' );
				}
				return $out;
		}
		return 'e';
	}

	/**
	 * 指紋的說明（錯誤訊息用）。
	 *
	 * @param string $fp fingerprint()。
	 */
	public static function describe_fingerprint( string $fp ): string {
		if ( 'c' === $fp ) {
			return '建立新商品';
		}
		if ( 'e' === $fp || '' === $fp ) {
			return '不合格';
		}
		if ( 's' === $fp[0] ) {
			return '略過' . ( '0' !== substr( $fp, 1 ) ? ' #' . substr( $fp, 1 ) : '' );
		}
		$parts = explode( ',', substr( $fp, 1 ) );
		$head  = explode( '@', (string) array_shift( $parts ), 2 );
		$out   = '更新 #' . $head[0] . '（修改時間 ' . ( '' !== ( $head[1] ?? '' ) ? get_date_from_gmt( (string) $head[1], 'Y-m-d H:i:s' ) : '？' ) . '）';
		if ( [] !== $parts ) {
			$out .= '與既有變體 #' . implode( '、#', array_map( static fn( string $v ): string => (string) strtok( $v, '@' ), $parts ) );
		}
		return $out;
	}

	/**
	 * 文章的修改時間（GMT；直接查資料表）。
	 *
	 * @param int[] $ids 文章 id。
	 * @return array<int, string>
	 */
	public static function modified( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = [];
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in   = implode( ',', array_map( 'intval', $chunk ) );
			$rows = $wpdb->get_results( "SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE ID IN ({$in})", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 全是整數
			foreach ( (array) $rows as $r ) {
				$out[ (int) $r['ID'] ] = (string) $r['post_modified_gmt'];
			}
		}
		return $out;
	}

	/**
	 * 一批的重複檢查：比對值、SKU（含變體）在這一批裡重複的，後面那一列算錯。
	 *
	 * @param array<int, mixed>    $rows 列。
	 * @param array<string, mixed> $opts options()。
	 * @return array{dup: array<int, array{0: string, 1: string, 2: int, 3: string}>, skus: array<string, bool>} dup：dup_text() 的 $dup。
	 */
	private static function batch_index( array $rows, array $opts ): array {
		$dup   = [];
		$keys  = [];
		$skus  = [];
		$owner = [];
		foreach ( $rows as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$key = self::match_value( $row, $opts['match_by'] );
			if ( '' !== $key ) {
				if ( isset( $keys[ $key ] ) ) {
					$dup[ $i ] = [ 'key', mb_substr( $key, 0, 60 ), $keys[ $key ], $opts['match_by'] ];
					continue;
				}
				$keys[ $key ] = $i;
			}
			$row_skus = [];
			if ( is_scalar( $row['sku'] ?? null ) && '' !== trim( (string) $row['sku'] ) ) {
				$row_skus[] = trim( (string) $row['sku'] );
				$skus[ trim( (string) $row['sku'] ) ] = true;
			}
			foreach ( is_array( $row['variations'] ?? null ) ? $row['variations'] : [] as $v ) {
				if ( is_array( $v ) && is_scalar( $v['sku'] ?? null ) && '' !== trim( (string) $v['sku'] ) ) {
					$row_skus[] = trim( (string) $v['sku'] );
				}
			}
			foreach ( $row_skus as $sku ) {
				if ( isset( $owner[ $sku ] ) && $owner[ $sku ] !== $i ) {
					$dup[ $i ] = [ 'sku', mb_substr( $sku, 0, 60 ), $owner[ $sku ], '' ];
					break;
				}
				if ( isset( $owner[ $sku ] ) && $owner[ $sku ] === $i && count( array_keys( $row_skus, $sku, true ) ) > 1 ) {
					$dup[ $i ] = [ 'self', mb_substr( $sku, 0, 60 ), $i, '' ];
					break;
				}
				$owner[ $sku ] = $i;
			}
		}
		return [
			'dup'  => $dup,
			'skus' => $skus,
		];
	}

	/**
	 * 重複的列要說的話。
	 *
	 * @param array{0: string, 1: string, 2: int, 3: string} $dup   [ key（比對值）、sku 或 self（同一列裡重複）, 重複的值, 先出現的列索引, 比對方式 ]。
	 * @param int[]|null                                     $lines 列索引 => 檔案行號（null＝說第幾列）。
	 */
	public static function dup_text( array $dup, ?array $lines = null ): string {
		[ $kind, $value, $first, $by ] = $dup;
		if ( 'self' === $kind ) {
			return sprintf( /* translators: %s: 貨號 */ __( 'SKU %s 在這一列（含變體）出現不只一次。', 'ys-mcp' ), $value );
		}
		$no = null === $lines ? $first + 1 : (int) ( $lines[ $first ] ?? 0 );
		if ( 'sku' === $kind ) {
			return null === $lines
				? sprintf( /* translators: 1: 貨號 2: 列號 */ __( 'SKU %1$s 跟第 %2$s 列重複。', 'ys-mcp' ), $value, $no )
				: sprintf( /* translators: 1: 貨號 2: 檔案行號 */ __( 'SKU %1$s 跟第 %2$s 行重複。', 'ys-mcp' ), $value, $no );
		}
		return null === $lines
			? sprintf( /* translators: 1: 列號 2: 比對方式 3: 重複的值 */ __( '跟第 %1$s 列的 %2$s（%3$s）重複。', 'ys-mcp' ), $no, $by, $value )
			: sprintf( /* translators: 1: 檔案行號 2: 比對方式 3: 重複的值 */ __( '跟第 %1$s 行的 %2$s（%3$s）重複。', 'ys-mcp' ), $no, $by, $value );
	}

	/**
	 * 列的比對值。
	 *
	 * @param array<string, mixed> $row      列。
	 * @param string               $match_by 比對方式。
	 */
	private static function match_value( array $row, string $match_by ): string {
		$v = $row[ $match_by ] ?? null;
		if ( 'id' === $match_by ) {
			return is_numeric( $v ) && (int) $v > 0 ? (string) (int) $v : '';
		}
		return is_scalar( $v ) ? trim( (string) $v ) : '';
	}

	/**
	 * 比對既有商品。
	 *
	 * @param array<string, mixed> $row  列。
	 * @param array<string, mixed> $opts options()。
	 * @return array{product: \WC_Product|null, error: string, warning: string}
	 */
	public static function match( array $row, array $opts ): array {
		$out   = [
			'product' => null,
			'error'   => '',
			'warning' => '',
		];
		$by    = $opts['match_by'];
		$value = self::match_value( $row, $by );
		if ( '' === $value ) {
			$out['warning'] = sprintf( /* translators: %s: 內容 */ __( '這一列沒有 %s，一律新增（重複匯入會建出重複的商品）。', 'ys-mcp' ), $by );
			return $out;
		}
		$id = 0;
		switch ( $by ) {
			case 'id':
				$id = (int) $value;
				if ( ! in_array( get_post_type( $id ), [ 'product', 'product_variation' ], true ) ) {
					$out['warning'] = sprintf( /* translators: %s: ID */ __( '找不到商品 #%s，會新增成新商品（新的 ID）。', 'ys-mcp' ), $id );
					return $out;
				}
				break;
			case 'sku':
				$id = (int) wc_get_product_id_by_sku( $value );
				break;
			case 'global_unique_id':
				if ( ! function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
					$out['error'] = __( 'match_by=global_unique_id：這個 WooCommerce 版本沒有 GTIN 欄位（要 9.2 以上）。', 'ys-mcp' );
					return $out;
				}
				$id = (int) wc_get_product_id_by_global_unique_id( $value );
				break;
			case 'import_key':
				if ( mb_strlen( $value ) > self::MAX_IMPORT_KEY ) {
					$out['error'] = sprintf( /* translators: %s: 上限 */ __( 'import_key 太長（最多 %s 字）。', 'ys-mcp' ), self::MAX_IMPORT_KEY );
					return $out;
				}
				$ids = self::ids_by_import_key( $value );
				if ( count( $ids ) > 1 ) {
					$out['error'] = sprintf( /* translators: %s: 清單 */ __( 'import_key 對到不只一個商品（#%s），請改用 id 比對。', 'ys-mcp' ), implode( __( '、#', 'ys-mcp' ), $ids ) );
					return $out;
				}
				$id = $ids[0] ?? 0;
				break;
		}
		if ( $id <= 0 ) {
			return $out;
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post ) {
			return $out;
		}
		if ( 'product_variation' === $post->post_type ) {
			$out['error'] = sprintf( /* translators: 1: 內容 2: 內容 3: 內容 */ __( '%1$s %2$s 是商品 #%3$s 的變體（只能比對商品本身；變體請寫在父商品的 variations）。', 'ys-mcp' ), $by, $value, $post->post_parent );
			return $out;
		}
		if ( 'trash' === $post->post_status ) {
			$out['error'] = sprintf( /* translators: %s: ID */ __( '商品 #%s 在垃圾桶（請先到後台還原或永久刪除）。', 'ys-mcp' ), $id );
			return $out;
		}
		if ( 'auto-draft' === $post->post_status ) {
			return $out;
		}
		// 上次匯入中斷留下的半成品（標記核對通過的）：執行前會先移到垃圾桶（YSWooImportPartial::clean），這裡當成不存在。
		if ( YSWooImportPartial::cleanable( $id ) ) {
			$out['warning'] = sprintf( /* translators: %s: ID */ __( '商品 #%s 是上次匯入中斷留下、寫到一半的商品，執行時會先移到垃圾桶，這一列當成新增。', 'ys-mcp' ), $id );
			return $out;
		}
		$product = wc_get_product( $id );
		if ( ! $product instanceof \WC_Product ) {
			$out['error'] = sprintf( /* translators: %s: ID */ __( '商品 #%s 讀不到。', 'ys-mcp' ), $id );
			return $out;
		}
		$out['product'] = $product;
		return $out;
	}

	/**
	 * 用匯入鍵找商品（不含垃圾桶、自動草稿與中斷留下、核對通過的半成品）。
	 *
	 * @param string $key 匯入鍵。
	 * @return int[]
	 */
	public static function ids_by_import_key( string $key ): array {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND BINARY pm.meta_key = %s AND pm.meta_value = %s AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft') ORDER BY pm.post_id LIMIT 6",
				self::META_IMPORT_KEY,
				self::META_IMPORT_KEY,
				$key
			)
		);
		$out = [];
		foreach ( array_unique( array_map( 'intval', (array) $ids ) ) as $id ) {
			if ( ! YSWooImportPartial::cleanable( $id ) ) {
				$out[] = $id;
			}
		}
		return array_slice( $out, 0, 3 );
	}

	/**
	 * 規劃一列。
	 *
	 * @param int                  $i     索引。
	 * @param mixed                $row   列。
	 * @param array<string, mixed> $opts  options()。
	 * @param array<string, mixed> $batch batch_index()。
	 * @param array<string, mixed> $ctx   lines。
	 * @return array<string, mixed>
	 */
	private static function row( int $i, $row, array $opts, array $batch, array $ctx ): array {
		$p = [
			'index'         => $i,
			'line'          => (int) ( $ctx['lines'][ $i ] ?? ( $i + 1 ) ),
			'action'        => 'error',
			'product_id'    => 0,
			'type'          => '',
			'name'          => '',
			'sku'           => '',
			'errors'        => [],
			'warnings'      => [],
			'notes'         => [],
			'price_conflict' => false,
			'props'         => [],
			'terms'         => [],
			'term_creates'  => [],
			'attributes'    => null,
			'attr_list'     => [],
			'default_attrs' => null,
			'variations'    => [],
			'images'        => null,
			'image_pending' => 0,
			'links'         => [],
			'fields'        => null,
			'rank_math'     => null,
			'import_key'    => '',
			'live'          => false,
			'status_before' => '',
			'status_after'  => '',
			'changes'       => [],
			'create_terms'  => ! empty( $opts['create_missing_terms'] ),
		];
		if ( ! is_array( $row ) ) {
			$p['errors'][] = __( '這一列要是物件。', 'ys-mcp' );
			return $p;
		}
		$p['sku']  = is_scalar( $row['sku'] ?? null ) ? trim( (string) $row['sku'] ) : '';
		$p['name'] = is_scalar( $row['name'] ?? null ) ? mb_substr( wp_strip_all_tags( (string) $row['name'] ), 0, 80 ) : '';
		if ( isset( $batch['dup'][ $i ] ) ) {
			$p['errors'][] = self::dup_text( $batch['dup'][ $i ] );
			return $p;
		}
		$m = self::match( $row, $opts );
		if ( '' !== $m['error'] ) {
			$p['errors'][] = $m['error'];
			return $p;
		}
		if ( '' !== $m['warning'] ) {
			$p['warnings'][] = $m['warning'];
		}
		$product = $m['product'];
		if ( null !== $product ) {
			$p['product_id']    = $product->get_id();
			$p['status_before'] = (string) $product->get_status();
			$p['name']          = '' !== $p['name'] ? $p['name'] : mb_substr( (string) $product->get_name( 'edit' ), 0, 80 );
			if ( 'skip' === $opts['on_existing'] ) {
				$p['action']     = 'skip';
				$p['warnings'][] = sprintf( /* translators: %s: ID */ __( '已經有商品 #%s，on_existing=skip 略過。', 'ys-mcp' ), $product->get_id() );
				return $p;
			}
			$p['action'] = 'update';
		} else {
			if ( 'skip' === $opts['on_missing'] ) {
				$p['action']     = 'skip';
				$p['warnings'][] = __( '站上沒有這個商品，on_missing=skip 略過。', 'ys-mcp' );
				return $p;
			}
			$p['action'] = 'create';
		}

		// 權限：既有商品逐個 edit_product；新增要 edit_products（工具層已查）。
		if ( null !== $product && ! current_user_can( 'edit_product', $product->get_id() ) ) {
			$p['errors'][] = sprintf( /* translators: %s: ID */ __( '綁定的 WordPress 帳號沒有權限編輯商品 #%s。', 'ys-mcp' ), $product->get_id() );
			$p['action']   = 'error';
			return $p;
		}

		// 類型。
		$shop = 'custom' === $opts['format'];
		$type = null !== $product ? (string) $product->get_type() : 'simple';
		if ( array_key_exists( 'type', $row ) ) {
			$want = is_string( $row['type'] ) ? strtolower( trim( $row['type'] ) ) : '';
			if ( ! in_array( $want, self::TYPES, true ) ) {
				$p['errors'][] = sprintf( /* translators: %s: 清單 */ __( 'type 只能是 %s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), self::TYPES ) );
			} elseif ( null !== $product && $want !== $type ) {
				$p['errors'][] = sprintf( /* translators: 1: ID 2: 類型 3: 內容 */ __( '不能把商品 #%1$s 從 %2$s 改成 %3$s（請在後台改類型，或新增一個商品）。', 'ys-mcp' ), $product->get_id(), $type, $want );
			} else {
				$type = $want;
			}
		} elseif ( $shop && null === $product && ! empty( $row['variations'] ) ) {
			$type = 'variable'; // 店家的表格多半沒有類型欄：底下有規格的新商品就是可變商品。
		}
		if ( ! in_array( $type, self::TYPES, true ) ) {
			$p['errors'][] = sprintf( /* translators: 1: ID 2: 類型 3: 清單 */ __( '商品 #%1$s 的類型 %2$s 不支援匯入（只支援 %3$s）。', 'ys-mcp' ), $p['product_id'], $type, implode( __( '、', 'ys-mcp' ), self::TYPES ) );
		}
		$p['type'] = $type;

		// 樂觀鎖（選填）。
		if ( null !== $product && is_string( $row['expected_modified'] ?? null ) && '' !== $row['expected_modified'] ) {
			$lock = YSWooHelper::check_modified( $row['expected_modified'], $product->get_date_modified() );
			if ( true !== $lock ) {
				$p['errors'][] = $lock->get_error_message();
			}
		}

		// update_fields：更新時只看列出的欄位群。
		$apply = self::filter_row( $row, null !== $product ? $opts['update_fields'] : null, $p['warnings'] );

		// 一般欄位。
		$errors   = [];
		$warnings = [];
		if ( $shop ) {
			$apply = YSWooImportStoreSheet::auto_stock( $apply, 'variable' === $type );
			$apply = YSWooImportStoreSheet::row( $apply, $product, '', $errors, $p['notes'] );
		}
		$props    = YSWooImportProps::product( $apply, $product, $type, $errors, $warnings );
		if ( null === $product && ! isset( $props['status'] ) ) {
			$props['status'] = 'draft';
		}
		self::check_unique( $props, $p['product_id'], $errors );

		// 匯入鍵。
		if ( is_scalar( $row['import_key'] ?? null ) && '' !== trim( (string) $row['import_key'] ) ) {
			$key = trim( (string) $row['import_key'] );
			if ( mb_strlen( $key ) > self::MAX_IMPORT_KEY ) {
				$errors[] = sprintf( /* translators: %s: 上限 */ __( 'import_key 太長（最多 %s 字）。', 'ys-mcp' ), self::MAX_IMPORT_KEY );
			} else {
				$others = array_diff( self::ids_by_import_key( $key ), [ $p['product_id'] ] );
				if ( [] !== $others ) {
					$errors[] = sprintf( /* translators: %s: 清單 */ __( 'import_key 已經被商品 #%s 用了。', 'ys-mcp' ), implode( __( '、#', 'ys-mcp' ), $others ) );
				}
				$p['import_key'] = $key;
			}
		}

		// 分類、標籤、品牌。
		$cat_after = null !== $product ? array_map( 'intval', $product->get_category_ids( 'edit' ) ) : [];
		$planned   = [];
		foreach ( [ 'categories' => YSWooImportTerms::CAT, 'tags' => YSWooImportTerms::TAG, 'brands' => YSWooImportTerms::BRAND ] as $key => $taxonomy ) {
			if ( ! array_key_exists( $key, $apply ) ) {
				continue;
			}
			if ( ! is_array( $apply[ $key ] ) ) {
				$errors[] = sprintf( /* translators: %s: 欄位 */ __( '%s 要是陣列（id 或「父 > 子」路徑）。', 'ys-mcp' ), $key );
				continue;
			}
			if ( ! taxonomy_exists( $taxonomy ) ) {
				$errors[] = 'brands' === $key ? sprintf( /* translators: 1: 欄位 2: 內容 */ __( '%1$s：站上沒有 %2$s 分類法（WooCommerce 9.6 起內建品牌，或品牌外掛沒啟用）。', 'ys-mcp' ), $key, $taxonomy ) : sprintf( /* translators: 1: 欄位 2: 內容 */ __( '%1$s：站上沒有 %2$s 分類法。', 'ys-mcp' ), $key, $taxonomy );
				continue;
			}
			$values = array_values( $apply[ $key ] );
			$plan   = YSWooImportTerms::plan( $taxonomy, $values, $p['create_terms'] );
			foreach ( $plan['errors'] as $e ) {
				$errors[] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), $key, $e );
			}
			$tax = get_taxonomy( $taxonomy );
			if ( [] !== $values && ! current_user_can( $tax instanceof \WP_Taxonomy ? (string) $tax->cap->assign_terms : 'assign_product_terms' ) ) {
				$errors[] = sprintf( /* translators: 1: 欄位 2: 名稱 */ __( '%1$s：綁定的 WordPress 帳號沒有權限設定%2$s。', 'ys-mcp' ), $key, YSWooImportTerms::label( $taxonomy ) );
			}
			if ( [] !== $plan['create'] && ! current_user_can( $tax instanceof \WP_Taxonomy ? (string) $tax->cap->edit_terms : 'manage_product_terms' ) ) {
				$errors[] = sprintf( /* translators: 1: 欄位 2: 名稱 */ __( '%1$s：要新增%2$s，但綁定的 WordPress 帳號沒有權限新增。', 'ys-mcp' ), $key, YSWooImportTerms::label( $taxonomy ) );
			}
			$p['terms'][ $taxonomy ] = $values;
			foreach ( $plan['create'] as $c ) {
				$p['term_creates'][] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), YSWooImportTerms::label( $taxonomy ), $c );
			}
			$before = null !== $product ? self::term_names( $taxonomy, wp_get_object_terms( $product->get_id(), $taxonomy, [ 'fields' => 'ids' ] ) ) : '';
			$after  = implode( __( '、', 'ys-mcp' ), array_merge( array_map( static fn( int $id ): string => YSWooImportTerms::path( $taxonomy, $id ), $plan['ids'] ), array_map( static fn( string $c ): string => sprintf( /* translators: %s: 內容 */ __( '%s（新增）', 'ys-mcp' ), $c ), $plan['create'] ) ) );
			if ( $before !== $after ) {
				$p['changes'][] = [ $key, $before, $after ];
			}
			if ( YSWooImportTerms::CAT === $taxonomy ) {
				$cat_after = $plan['ids'];
			}
			$planned[ $taxonomy ] = array_map( 'intval', $plan['ids'] );
		}

		// 欄位層（含 compute 的 props）：排在分類之後，ACF 依商品分類／類型限定的欄位群組照預計的分類、類型判斷（審查 15）。
		$planned['product_type'] = [ $type ];
		$fields_in               = array_key_exists( 'fields', $apply ) ? $apply['fields'] : null;
		if ( isset( $apply[ self::CSV_META ] ) && is_array( $apply[ self::CSV_META ] ) && [] !== $apply[ self::CSV_META ] ) {
			// 檔案匯入的 meta 欄（商品 ID 0 時欄位層對不上的）：用這個商品與預計的分類再對一次。
			$resolved = YSWooImportFields::resolve_meta( $p['product_id'], $apply[ self::CSV_META ], $planned, $warnings );
			if ( [] !== $resolved ) {
				$fields_in = ( is_array( $fields_in ) ? $fields_in : [] ) + $resolved;
			}
		}
		if ( null !== $fields_in ) {
			if ( ! is_array( $fields_in ) || [] === $fields_in ) {
				$errors[] = __( 'fields 要是 { 欄位名稱: 值 }。', 'ys-mcp' );
			} else {
				$rule = (string) ( $opts['on_price_conflict'] ?? 'error' );
				$held = self::held_prices( $row, null !== $product ? $opts['update_fields'] : null, $rule );
				$f    = YSWooImportFields::plan( 'product', $p['product_id'], $fields_in, 'fields', $planned, $props + ( $held ?? [] ), $rule );
				if ( null !== $held ) {
					$kept = YSWooImportFields::without_prices( $f['props'] );
					if ( [] !== $held || $kept !== $f['props'] ) {
						$p['notes'][] = 'fields：regular_price、sale_price 不在 update_fields，售價不動（自訂欄位算出的價格也不套）。';
					}
					$f['props'] = $kept;
				}
				$errors   = array_merge( $errors, $f['errors'] );
				$warnings = array_merge( $warnings, $f['warnings'] );
				if ( [] !== $f['props'] && 'variable' === $type && [] !== array_intersect_key( $f['props'], array_flip( [ 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to' ] ) ) ) {
					$errors[] = __( 'fields：可變商品的價格要算在變體上（變體的 fields），父商品不能收 compute 的價格。', 'ys-mcp' );
				}
				$props       = YSWooImportFields::merge_props( $props, $f['props'], 'fields', $errors, $rule, $p );
				if ( [] !== $f['props'] ) {
					// compute 算出的價格、庫存併進來之後再檢查一次（特價低於原價、特價期間、管理庫存；審查 12）。
					YSWooImportProps::recheck( $props, $product, $type, '', $errors, $warnings );
				}
				$p['fields'] = $f;
				foreach ( $f['after'] as $name => $value ) {
					$p['changes'][] = [ 'fields.' . $name, self::show( $f['before'][ $name ] ?? null ), self::show( $value ) ];
				}
			}
		}

		// 屬性、變體、預設屬性。
		self::plan_attributes( $p, $apply, $product, $type, $opts, $errors, $warnings );

		// 圖片。
		if ( array_key_exists( 'images', $apply ) ) {
			$slots       = YSWooImportImages::plan( $apply['images'], 'images', false, $errors );
			$p['images'] = $slots;
			$p['image_pending'] += YSWooImportImages::pending( $slots );
			$p['changes'][] = [ 'images', null !== $product ? self::image_names( $product ) : '', YSWooImportImages::describe( $slots ) ];
		}

		// 關聯商品。
		foreach ( YSWooImportLinks::FIELDS as $key => $prop ) {
			if ( array_key_exists( $key, $apply ) ) {
				$p['links'][ $key ] = YSWooImportLinks::plan( $apply[ $key ], $key, $batch['skus'], $errors, $warnings );
				$p['changes'][] = [ $key, '', implode( __( '、', 'ys-mcp' ), array_merge( array_map( static fn( int $id ): string => '#' . $id, $p['links'][ $key ]['ids'] ), $p['links'][ $key ]['deferred'] ) ) ];
			}
		}

		// Rank Math。
		if ( array_key_exists( 'rank_math', $apply ) ) {
			if ( ! is_array( $apply['rank_math'] ) ) {
				$errors[] = __( 'rank_math 要是物件。', 'ys-mcp' );
			} else {
				$rm               = YSWooImportRankMath::plan( $apply['rank_math'], $p['product_id'], $cat_after, isset( $ctx['lines'] ) );
				$errors           = array_merge( $errors, $rm['errors'] );
				$warnings         = array_merge( $warnings, $rm['warnings'] );
				$p['rank_math']   = $rm['set'];
				foreach ( $rm['after'] as $meta => $after ) {
					$p['changes'][] = [ $meta, (string) ( $rm['before'][ $meta ] ?? '' ), $after ];
				}
			}
		}

		// 狀態、上架、發佈權限。
		$status_after      = (string) ( $props['status'] ?? $p['status_before'] );
		$p['status_after'] = $status_after;
		$p['live']         = in_array( $status_after, [ 'publish', 'private' ], true ) || in_array( $p['status_before'], self::LIVE, true );
		if ( in_array( $status_after, [ 'publish', 'private' ], true ) && ! in_array( $p['status_before'], self::LIVE, true ) && ! current_user_can( YSWooPermission::type_cap( 'publish_posts', 'product' ) ) ) {
			$errors[] = sprintf( /* translators: %s: 類型 */ __( 'status：綁定的 WordPress 帳號沒有權限上架商品（需要 %s）。', 'ys-mcp' ), YSWooPermission::type_cap( 'publish_posts', 'product' ) );
		}

		if ( $shop ) {
			$props = YSWooImportStoreSheet::stored( $props, $product, '', $warnings );
		}

		// 一般欄位的前 → 後（顯示）。
		$p['changes'] = array_merge( $p['changes'], self::prop_changes( $product, $props ) );

		$p['props']    = $props;
		$p['errors']   = array_values( array_unique( array_merge( $p['errors'], $errors ) ) );
		$p['warnings'] = array_values( array_unique( array_merge( $p['warnings'], $warnings ) ) );
		if ( [] !== $p['errors'] ) {
			$p['action'] = 'error';
			$p['live']   = false;
		}
		return $p;
	}

	/**
	 * 屬性、預設屬性、變體。
	 *
	 * @param array<string, mixed> $p        （傳址）列的規劃。
	 * @param array<string, mixed> $apply    要套用的欄位。
	 * @param \WC_Product|null     $product  既有。
	 * @param string               $type     類型。
	 * @param array<string, mixed> $opts     options()。
	 * @param string[]             $errors   （傳址）。
	 * @param string[]             $warnings （傳址）。
	 */
	private static function plan_attributes( array &$p, array $apply, ?\WC_Product $product, string $type, array $opts, array &$errors, array &$warnings ): void {
		$list = null;
		if ( array_key_exists( 'attributes', $apply ) ) {
			if ( ! is_array( $apply['attributes'] ) ) {
				$errors[] = __( 'attributes 要是陣列。', 'ys-mcp' );
				return;
			}
			$creates = [];
			$list    = YSWooImportAttributes::plan( $apply['attributes'], $p['create_terms'], $errors, $creates );
			foreach ( $creates as $c ) {
				$p['term_creates'][] = sprintf( /* translators: %s: 內容 */ __( '屬性選項 %s', 'ys-mcp' ), $c );
			}
			if ( [] !== $creates && ! current_user_can( 'manage_product_terms' ) ) {
				$errors[] = __( 'attributes：要新增全域屬性的選項，但綁定的 WordPress 帳號沒有 manage_product_terms 權限。', 'ys-mcp' );
			}
			$p['changes'][] = [ 'attributes', null !== $product ? self::attr_text( YSWooImportAttributes::from_product( $product ) ) : '', self::attr_text( $list ) ];
		}
		$known = $list ?? ( null !== $product ? YSWooImportAttributes::from_product( $product ) : [] );

		if ( 'variable' === $type && array_key_exists( 'variations', $apply ) ) {
			if ( ! is_array( $apply['variations'] ) ) {
				$errors[] = __( 'variations 要是陣列。', 'ys-mcp' );
			} elseif ( count( $apply['variations'] ) > self::MAX_VARIATIONS ) {
				$errors[] = sprintf( /* translators: %s: 上限 */ __( 'variations 一列最多 %s 個。', 'ys-mcp' ), self::MAX_VARIATIONS );
			} else {
				self::plan_variations( $p, array_values( $apply['variations'] ), $product, $known, $opts, $errors, $warnings );
			}
		} elseif ( 'variable' === $type && null === $product && [] === $p['variations'] ) {
			$warnings[] = __( '可變商品沒有 variations：前台不能購買，之後要再補變體。', 'ys-mcp' );
		}

		// 被變體用到的屬性，沒指定 variation 的自動打開；指定 false 的報錯。
		foreach ( $p['variations'] as $v ) {
			foreach ( array_keys( $v['values'] ) as $key ) {
				foreach ( $known as $k => $item ) {
					if ( $item['key'] !== $key ) {
						continue;
					}
					if ( ! $item['variation'] && $item['variation_set'] && null !== $list ) {
						$errors[] = sprintf( /* translators: %s: 名稱 */ __( 'attributes：%s 被變體用到，不能設 variation: false。', 'ys-mcp' ), $item['name'] );
					}
					if ( ! $item['variation'] && null !== $list ) {
						$known[ $k ]['variation'] = true;
					} elseif ( ! $item['variation'] && null === $list ) {
						$errors[] = sprintf( /* translators: %s: 名稱 */ __( 'variations：屬性 %s 沒有設成「用於變體」，請在 attributes 一起送（variation: true）。', 'ys-mcp' ), $item['name'] );
					}
				}
			}
		}
		if ( null !== $list ) {
			$p['attributes'] = $known;
		}
		$p['attr_list'] = $known;

		if ( array_key_exists( 'default_attributes', $apply ) ) {
			if ( 'variable' !== $type ) {
				$errors[] = __( 'default_attributes 只有可變商品可以用。', 'ys-mcp' );
			} elseif ( [] === $apply['default_attributes'] || null === $apply['default_attributes'] ) {
				$p['default_attrs'] = [];
			} else {
				$p['default_attrs'] = YSWooImportAttributes::values( $apply['default_attributes'], $known, 'default_attributes', false, $errors );
			}
		}
	}

	/**
	 * 變體。
	 *
	 * @param array<string, mixed>             $p        （傳址）。
	 * @param array<int, mixed>                $list     variations。
	 * @param \WC_Product|null                 $product  既有父商品。
	 * @param array<int, array<string, mixed>> $known    屬性。
	 * @param array<string, mixed>             $opts     options()。
	 * @param string[]                         $errors   （傳址）。
	 * @param string[]                         $warnings （傳址）。
	 */
	private static function plan_variations( array &$p, array $list, ?\WC_Product $product, array $known, array $opts, array &$errors, array &$warnings ): void {
		$children = [];
		if ( null !== $product ) {
			foreach ( $product->get_children() as $cid ) {
				$child = wc_get_product( $cid );
				if ( $child instanceof \WC_Product_Variation ) {
					$children[ (int) $cid ] = $child;
				}
			}
		}
		$groups  = null !== $product ? $opts['update_fields'] : null;
		$combos  = [];
		$used    = [];
		$created = 0;
		$updated = 0;
		foreach ( $list as $j => $v ) {
			$label = "variations[{$j}]";
			if ( ! is_array( $v ) ) {
				$errors[] = sprintf( /* translators: %s: 位置 */ __( '%s 要是物件。', 'ys-mcp' ), $label );
				continue;
			}
			// 比對既有變體：id → SKU → 屬性組合。
			$match = null;
			if ( isset( $v['id'] ) ) {
				$vid = is_numeric( $v['id'] ) ? (int) $v['id'] : 0;
				if ( ! isset( $children[ $vid ] ) ) {
					$errors[] = sprintf( /* translators: 1: 位置 2: ID */ __( '%1$s：#%2$s 不是這個商品的變體。', 'ys-mcp' ), $label, $vid );
					continue;
				}
				$match = $children[ $vid ];
			}
			$vsku = is_scalar( $v['sku'] ?? null ) ? trim( (string) $v['sku'] ) : '';
			if ( null === $match && '' !== $vsku ) {
				foreach ( $children as $child ) {
					if ( (string) $child->get_sku( 'edit' ) === $vsku ) {
						$match = $child;
						break;
					}
				}
			}
			$e      = [];
			$values = array_key_exists( 'attributes', $v ) ? YSWooImportAttributes::values( $v['attributes'], $known, $label . '.attributes', true, $e ) : null;
			if ( null === $match && null !== $values && [] === $e ) {
				foreach ( $children as $child ) {
					if ( self::same_combo( $child->get_attributes( 'edit' ), $values, $known ) ) {
						$match = $child;
						break;
					}
				}
			}
			if ( null !== $match && isset( $used[ $match->get_id() ] ) ) {
				$errors[] = sprintf( /* translators: 1: 位置 2: ID 3: ID */ __( '%1$s：跟 variations[%2$s] 對到同一個變體 #%3$s。', 'ys-mcp' ), $label, $used[ $match->get_id() ], $match->get_id() );
				continue;
			}
			if ( null === $match && null !== $groups && ! in_array( 'variations', $groups, true ) ) {
				$warnings[] = sprintf( /* translators: %s: 位置 */ __( '%s：找不到對應的既有變體；update_fields 沒有 variations，不新增。', 'ys-mcp' ), $label );
				continue;
			}
			if ( null === $match && [] !== $e ) {
				$errors = array_merge( $errors, $e ); // 屬性值有錯（例：不是選項）就回那個錯，不要只說「要有 attributes」。
				continue;
			}
			if ( null === $match && ( null === $values || [] === $values ) ) {
				$errors[] = sprintf( /* translators: %s: 位置 */ __( '%s：新增變體要有 attributes（{ 屬性名稱: 值 }）。', 'ys-mcp' ), $label );
				continue;
			}
			$errors = array_merge( $errors, $e );
			if ( null !== $values && [] === $e ) {
				$combo = self::combo_key( $values );
				if ( isset( $combos[ $combo ] ) ) {
					$errors[] = sprintf( /* translators: 1: 位置 2: 內容 */ __( '%1$s：屬性組合跟 variations[%2$s] 一樣。', 'ys-mcp' ), $label, $combos[ $combo ] );
					continue;
				}
				$combos[ $combo ] = $j;
			}
			// 欄位（照 update_fields 分群）。
			$fv = $v;
			unset( $fv['id'], $fv['attributes'] );
			if ( null !== $match && null !== $groups && ! in_array( 'variations', $groups, true ) ) {
				foreach ( array_keys( $fv ) as $k ) {
					$group = self::VARIATION_GROUPS[ $k ] ?? '';
					if ( ! in_array( $group, $groups, true ) ) {
						unset( $fv[ $k ] );
					}
				}
				if ( ! in_array( 'attributes', $groups, true ) ) {
					$values = null;
				}
			}
			$ve    = [];
			if ( 'custom' === $opts['format'] ) {
				$fv = YSWooImportStoreSheet::row( YSWooImportStoreSheet::auto_stock( $fv, false ), $match, $label . '.', $ve, $p['notes'] );
			}
			$props = YSWooImportProps::variation( array_diff_key( $fv, [ 'image' => true, 'fields' => true ] ), $match, $label, $ve, $warnings );
			if ( null === $match && ! isset( $props['status'] ) ) {
				$props['status'] = 'publish';
			}
			if ( array_key_exists( 'sku', $props ) && '' !== $props['sku'] ) {
				$other = (int) wc_get_product_id_by_sku( (string) $props['sku'] );
				if ( $other > 0 && ( null === $match || $other !== $match->get_id() ) && ! YSWooImportPartial::cleanable( $other ) ) {
					$ve[] = sprintf( /* translators: 1: 位置 2: 內容 3: ID */ __( '%1$s.sku %2$s 已經被商品 #%3$s 用了。', 'ys-mcp' ), $label, $props['sku'], $other );
				}
			}
			$slots = null;
			if ( array_key_exists( 'image', $fv ) ) {
				$slots              = YSWooImportImages::plan( $fv['image'], $label . '.image', true, $ve );
				$p['image_pending'] += YSWooImportImages::pending( $slots );
			}
			$fields = null;
			if ( array_key_exists( 'fields', $fv ) ) {
				if ( ! is_array( $fv['fields'] ) || [] === $fv['fields'] ) {
					$ve[] = sprintf( /* translators: %s: 位置 */ __( '%s.fields 要是 { 欄位名稱: 值 }。', 'ys-mcp' ), $label );
				} else {
					$rule   = (string) ( $opts['on_price_conflict'] ?? 'error' );
					$held   = self::held_prices( $v, null !== $match && null !== $groups && ! in_array( 'variations', $groups, true ) ? $groups : null, $rule );
					$fields = YSWooImportFields::plan( 'product_variation', null !== $match ? $match->get_id() : 0, $fv['fields'], $label . '.fields', [], $props + ( $held ?? [] ), $rule );
					if ( null !== $held ) {
						$kept = YSWooImportFields::without_prices( $fields['props'] );
						if ( [] !== $held || $kept !== $fields['props'] ) {
							$p['notes'][] = "{$label}.fields：regular_price、sale_price 不在 update_fields，售價不動（自訂欄位算出的價格也不套）。";
						}
						$fields['props'] = $kept;
					}
					$ve     = array_merge( $ve, $fields['errors'] );
					$warnings = array_merge( $warnings, $fields['warnings'] );
					$props  = YSWooImportFields::merge_props( $props, $fields['props'], $label . '.fields', $ve, $rule, $p );
					if ( [] !== $fields['props'] ) {
						YSWooImportProps::recheck( $props, $match, 'variation', $label . '.', $ve, $warnings );
					}
				}
			}
			if ( null === $match && ! isset( $props['regular_price'] ) ) {
				$warnings[] = sprintf( /* translators: %s: 位置 */ __( '%s：新的變體沒有 regular_price，前台不能購買。', 'ys-mcp' ), $label );
			}
			if ( 'custom' === $opts['format'] ) {
				$props = YSWooImportStoreSheet::stored( $props, $match, $label . '.', $warnings );
			}
			$errors = array_merge( $errors, $ve );
			if ( [] !== $ve ) {
				continue;
			}
			if ( null !== $match ) {
				$used[ $match->get_id() ] = $j;
				++$updated;
			} else {
				++$created;
			}
			$p['variations'][] = [
				'index'  => $j,
				'id'     => null !== $match ? $match->get_id() : 0,
				'values' => $values ?? [],
				'set_values' => null !== $values,
				'props'  => $props,
				'image'  => $slots,
				'fields' => $fields,
				'live'   => null !== $match && 'publish' === $match->get_status(),
				'name'   => self::variation_name( $match, (array) $values, $vsku ),
				'changes' => self::prop_changes( $match, $props ),
			];
		}
		if ( $created + $updated > 0 ) {
			$untouched = count( $children ) - $updated;
			$p['changes'][] = [ 'variations', null !== $product ? sprintf( /* translators: %s: 數量 */ __( '%s 個', 'ys-mcp' ), count( $children ) ) : '', $untouched > 0 ? sprintf( /* translators: 1: 內容 2: 內容 3: 內容 */ __( '新增 %1$s、更新 %2$s（其他 %3$s 個既有變體不動）', 'ys-mcp' ), $created, $updated, $untouched ) : sprintf( /* translators: 1: 內容 2: 內容 */ __( '新增 %1$s、更新 %2$s', 'ys-mcp' ), $created, $updated ) ];
		}
	}

	/**
	 * 既有變體的屬性是不是跟這組值一樣。
	 *
	 * @param array<string, string>            $attrs  變體的屬性（key => 存的值）。
	 * @param array<string, string>            $values values() 的結果（key => 顯示名稱）。
	 * @param array<int, array<string, mixed>> $known  屬性。
	 */
	private static function same_combo( array $attrs, array $values, array $known ): bool {
		foreach ( array_unique( array_merge( array_map( 'strval', array_keys( $attrs ) ), array_map( 'strval', array_keys( $values ) ) ) ) as $key ) {
			$stored = (string) ( $attrs[ $key ] ?? '' );
			$shown  = (string) ( $values[ $key ] ?? '' );
			if ( '' === $stored || '' === $shown ) {
				// 「任何」（空字串）只跟「任何」一樣。
				if ( $stored !== $shown ) {
					return false;
				}
				continue;
			}
			$item = null;
			foreach ( $known as $k ) {
				if ( $k['key'] === $key ) {
					$item = $k;
					break;
				}
			}
			$stored_shown = null !== $item ? ( $item['norms'][ $stored ] ?? ( $item['norms'][ YSWooImportTerms::norm( $stored ) ] ?? $stored ) ) : $stored;
			if ( YSWooImportTerms::norm( (string) $stored_shown ) !== YSWooImportTerms::norm( $shown ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 屬性組合的鍵。
	 *
	 * @param array<string, string> $values 值。
	 */
	private static function combo_key( array $values ): string {
		ksort( $values );
		return (string) wp_json_encode( array_map( [ YSWooImportTerms::class, 'norm' ], $values ) );
	}

	/**
	 * 選了「照這一列的價格」，但價格不在 update_fields：這次不寫售價，算出的價格也不套（這一列有沒有給價格都一樣）。
	 * 回這一列給的價格（沒給是空陣列；交給 compute 參考）。不是這種情況回 null。
	 *
	 * @param array<string, mixed> $given  這一列原本給的。
	 * @param string[]|null        $groups 這次更新的欄位群（null＝全部，新增時也是）。
	 * @param string               $rule   on_price_conflict。
	 * @return array<string, string>|null
	 */
	private static function held_prices( array $given, ?array $groups, string $rule ): ?array {
		if ( 'row' !== $rule || null === $groups || in_array( 'price', $groups, true ) ) {
			return null;
		}
		$out = [];
		foreach ( [ 'regular_price', 'sale_price' ] as $prop ) {
			if ( array_key_exists( $prop, $given ) && is_scalar( $given[ $prop ] ) && '' !== trim( (string) $given[ $prop ] ) ) {
				$out[ $prop ] = (string) $given[ $prop ];
			}
		}
		return $out;
	}

	/**
	 * 依 update_fields 篩這一列要套用的鍵（新增時 $groups=null，全部套用）。
	 *
	 * @param array<string, mixed> $row      列。
	 * @param string[]|null        $groups   欄位群。
	 * @param string[]             $warnings （傳址）。
	 * @return array<string, mixed>
	 */
	private static function filter_row( array $row, ?array $groups, array &$warnings ): array {
		$apply = [];
		foreach ( $row as $key => $value ) {
			if ( in_array( $key, self::ALWAYS, true ) ) {
				continue;
			}
			$apply[ $key ] = $value;
		}
		if ( null === $groups ) {
			return $apply;
		}
		$allowed = [];
		foreach ( $groups as $g ) {
			$allowed = array_merge( $allowed, self::GROUPS[ $g ] ?? [] );
		}
		// 變體裡有 update_fields 列到的欄位群時，variations 也要進來（變體層再篩）。
		$variation_groups = array_unique( array_values( self::VARIATION_GROUPS ) );
		if ( array_intersect( $groups, $variation_groups ) ) {
			$allowed[] = 'variations';
		}
		$skipped = [];
		foreach ( array_keys( $apply ) as $key ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				$skipped[] = $key;
				unset( $apply[ $key ] );
			}
		}
		if ( [] !== $skipped ) {
			$warnings[] = sprintf( /* translators: %s: 清單 */ __( '不在 update_fields 的欄位略過：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $skipped ) );
		}
		return $apply;
	}

	/**
	 * SKU、GTIN 不能跟別的商品重複。
	 *
	 * @param array<string, mixed> $props  屬性。
	 * @param int                  $own_id 自己（新增時 0）。
	 * @param string[]             $errors （傳址）。
	 */
	private static function check_unique( array $props, int $own_id, array &$errors ): void {
		// 中斷留下、核對通過的半成品（YSWooImportPartial）執行前會先移到垃圾桶，不算佔用。
		if ( isset( $props['sku'] ) && '' !== $props['sku'] ) {
			$other = (int) wc_get_product_id_by_sku( (string) $props['sku'] );
			if ( $other > 0 && $other !== $own_id && ! YSWooImportPartial::cleanable( $other ) ) {
				$errors[] = sprintf( /* translators: 1: 內容 2: ID */ __( 'sku %1$s 已經被商品 #%2$s 用了。', 'ys-mcp' ), $props['sku'], $other );
			}
		}
		if ( isset( $props['global_unique_id'] ) && '' !== $props['global_unique_id'] && function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
			$other = (int) wc_get_product_id_by_global_unique_id( (string) $props['global_unique_id'] );
			if ( $other > 0 && $other !== $own_id && ! YSWooImportPartial::cleanable( $other ) ) {
				$errors[] = sprintf( /* translators: 1: ID 2: ID */ __( 'global_unique_id %1$s 已經被商品 #%2$s 用了。', 'ys-mcp' ), $props['global_unique_id'], $other );
			}
		}
	}

	/* ───────────── 顯示 ───────────── */

	/**
	 * 商品目前的屬性值（顯示用）。
	 *
	 * @param \WC_Product $product 商品。
	 * @param string      $prop    屬性。
	 */
	public static function prop_value( \WC_Product $product, string $prop ): string {
		$getter = 'get_' . $prop;
		if ( ! is_callable( [ $product, $getter ] ) ) {
			return '';
		}
		return self::show( $product->{$getter}( 'edit' ) );
	}

	/**
	 * 屬性要改的：前 → 後（一樣的不列）。
	 *
	 * @param \WC_Product|null     $product 商品或變體（null＝新的）。
	 * @param array<string, mixed> $props   要寫的屬性。
	 * @return array<int, array{0: string, 1: string, 2: string}>
	 */
	private static function prop_changes( ?\WC_Product $product, array $props ): array {
		$out = [];
		foreach ( $props as $prop => $value ) {
			$before = null !== $product ? self::prop_value( $product, $prop ) : '';
			$after  = self::show( $value );
			if ( null === $product || $before !== $after ) {
				$out[] = [ $prop, $before, $after ];
			}
		}
		return $out;
	}

	/**
	 * 變體的稱呼（給人看）：屬性的值「紅 / M」；沒有就用貨號。
	 *
	 * @param \WC_Product|null      $match  既有的變體。
	 * @param array<string, string> $values 這一列給的屬性值。
	 * @param string                $sku    這一列給的貨號。
	 */
	private static function variation_name( ?\WC_Product $match, array $values, string $sku ): string {
		if ( [] === $values && $match instanceof \WC_Product_Variation ) {
			$name = str_replace( ', ', ' / ', wp_strip_all_tags( (string) wc_get_formatted_variation( $match, true, false ) ) );
			$sku  = '' !== $sku ? $sku : (string) $match->get_sku( 'edit' );
		} else {
			$name = implode( ' / ', array_map( static fn( string $one ): string => '' === $one ? __( '任何', 'ys-mcp' ) : $one, $values ) );
		}
		if ( '' === trim( $name ) ) {
			$name = '' !== $sku ? $sku : '#' . ( null !== $match ? $match->get_id() : 0 );
		}
		return mb_substr( $name, 0, 80 );
	}

	/**
	 * 值轉成顯示字串。
	 *
	 * @param mixed $value 值。
	 */
	public static function show( $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( $value instanceof \WC_DateTime ) {
			return $value->date_i18n( 'Y-m-d H:i:s' );
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			return (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		$text = (string) $value;
		return mb_strlen( $text ) > 300 ? sprintf( /* translators: 1: 內容 2: 內容 */ __( '%1$s…（共 %2$s 字）', 'ys-mcp' ), mb_substr( wp_strip_all_tags( $text ), 0, 300 ), mb_strlen( $text ) ) : $text;
	}

	/**
	 * 分類名稱（顯示用）。
	 *
	 * @param string $taxonomy 分類法。
	 * @param mixed  $ids      id。
	 */
	private static function term_names( string $taxonomy, $ids ): string {
		return implode( __( '、', 'ys-mcp' ), array_map( static fn( $id ): string => YSWooImportTerms::path( $taxonomy, (int) $id ), is_array( $ids ) ? $ids : [] ) );
	}

	/**
	 * 屬性（顯示用）。
	 *
	 * @param array<int, array<string, mixed>> $list 屬性。
	 */
	private static function attr_text( array $list ): string {
		$out = [];
		foreach ( $list as $item ) {
			$out[] = $item['variation'] ? sprintf( /* translators: 1: 名稱 2: 清單 */ __( '%1$s：%2$s（變體）', 'ys-mcp' ), $item['name'], implode( __( '｜', 'ys-mcp' ), array_values( array_unique( $item['norms'] ) ) ) ) : sprintf( __( '%1$s：%2$s', 'ys-mcp' ), $item['name'], implode( __( '｜', 'ys-mcp' ), array_values( array_unique( $item['norms'] ) ) ) );
		}
		return implode( __( '；', 'ys-mcp' ), $out );
	}

	/**
	 * 目前的圖片（顯示用）。
	 *
	 * @param \WC_Product $product 商品。
	 */
	private static function image_names( \WC_Product $product ): string {
		$ids = array_filter( array_merge( [ (int) $product->get_image_id( 'edit' ) ], array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ) ) );
		return [] === $ids ? '' : '#' . implode( __( '、#', 'ys-mcp' ), $ids );
	}
}
