<?php
/**
 * YS CART 檔案匯入：整個檔案跟網站比對的結果（只讀）。
 *
 * dry_run、核准單、建立背景工作都用同一份：每一件商品會新增、更新、略過還是不合格，要改哪些格子。
 * 比對只看檔案跟網站上的內容；內容本身能不能存（描述的 HTML、圖片、權限…）由 yscart-products-import 同一套檢查決定，
 * 這裡只先檢查前 PREVIEW 件，其餘的在背景寫入前逐件檢查。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Import\YSImportFileSource;

defined( 'ABSPATH' ) || exit;

final class YSCartImportFilePlan {

	/** 預覽（列出改前 → 改後）的件數；最多檢查幾件來湊（前面都不合格時不要一直查）。 */
	public const PREVIEW    = 20;
	private const MAX_CHECK = 60;

	/** 整件都跟網站上一樣的說明。 */
	public const SAME = '沒有要改的。';

	/** 只有庫存不同，而且分不出是誰改的，沒有寫。 */
	private const STOCK_KEPT = '只有庫存跟網站不同，沒有寫。';

	/** 影響比對結果的參數。 */
	private const KEYS = [ 'attachment_id', 'url', 'sheet', 'header_row', 'format', 'mapping', 'list_separator', 'encoding', 'empty_cells', 'match_by', 'on_existing', 'overwrite_stock' ];

	/** @var array<string, array<string, mixed>> 同一次請求裡驗證、預覽、執行共用。 */
	private static array $cache = [];

	/**
	 * 比對整個檔案。
	 *
	 * @param array<string, mixed> $input 工具輸入。
	 * @return array<string, mixed>|\WP_Error hash、about、columns、total（件）、csv_rows（列）、match_by、on_existing、warnings、
	 *         counts（create、update、skip、error、price、publish、stock）、marks（YSCartImportFileTools::mark_texts() 的鍵 => 第幾行）、items。
	 *         items：{ line, lines, action（create、update、skip、error）, id, sku, name, hash, row, was, why（略過的原因）, changes, errors, notes, price, publish }。
	 */
	public static function make( array $input ) {
		$key = md5( (string) wp_json_encode( array_intersect_key( $input, array_flip( self::KEYS ) ) ) . '|' . get_current_user_id() . '|' . YSI18n::current() ); // 1.8.0：結果裡有給人看的字，換語言要重算。
		if ( ! isset( self::$cache[ $key ] ) ) {
			try {
				$plan = self::build( $input );
			} catch ( YSCartImportProblem $e ) {
				$plan = new \WP_Error( 'ys_mcp_yscart_import_read_failed', $e->text );
			}
			if ( is_wp_error( $plan ) ) {
				return $plan;
			}
			self::$cache = [ $key => $plan ];
		}
		return self::$cache[ $key ];
	}

	/** 清掉這次請求記著的結果（檔案很大時少占記憶體；測試也用）。 */
	public static function forget(): void {
		self::$cache = [];
	}

	/**
	 * 每一件的指紋：核准時跟建立工作時比，不一樣＝核准之後檔案對到的商品被改過。
	 * 圖片不算在內：同一張圖在這段時間被別的匯入下載過，網址會換成媒體庫 ID，不是商品被改。
	 *
	 * @param array<string, mixed> $item 一件（make() 的 items）。
	 */
	public static function fingerprint( array $item ): string {
		$row = array_diff_key( $item['row'], [ 'image' => 1, 'gallery' => 1 ] );
		return substr( md5( (string) wp_json_encode( [ $item['action'], $item['id'], $item['hash'], $row, $item['was'] ] ) ), 0, 12 );
	}

	/**
	 * yscart-products-import 對這一件的檢查（跟單件工具同一套；只讀）。
	 *
	 * @param array<string, mixed> $item 一件。
	 * @return array<string, mixed> YSCartImportPlanner::plan_row() 的計畫；errors 不帶「第 N 列：」。
	 */
	public static function check( array $item ): array {
		$seen = [
			'sku' => [],
			'id'  => [],
		];
		$row            = $item['row'] + ( $item['id'] > 0 ? [ 'expected_hash' => $item['hash'] ] : [] );
		$plan           = YSCartImportPlanner::plan_row( $row, (int) $item['line'], 'id', 'update', true, $seen );
		$plan['errors'] = $plan['reasons']; // 1.8.0：不從文字拆「第 N 列：」，別的語言才不會拆錯。
		return $plan;
	}

	/**
	 * make() 的內容。
	 *
	 * @param array<string, mixed> $input 工具輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function build( array $input ) {
		$source = YSImportFileSource::read( $input, YSCartImportSheet::MAX_ROWS );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$rows  = count( $source['records'] );
		$sheet = YSCartImportSheet::items( $source['header'], $source['records'], $input );
		if ( is_wp_error( $sheet ) ) {
			return $sheet;
		}
		$warnings = array_merge( $source['notes'], $sheet['warnings'] );
		if ( [] !== $sheet['columns']['ignored'] ) {
			$warnings[] = sprintf( /* translators: %s: 欄名清單 */ __( '這些欄不認得，沒有匯入：%s。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_slice( $sheet['columns']['ignored'], 0, 20 ) ) );
		}
		$cost = array_keys( $sheet['columns']['used'], 'cost_price', true );
		if ( [] !== $cost && ! YSCartImportSite::costs() ) {
			$sheet['columns']['used']    = array_diff_key( $sheet['columns']['used'], array_flip( $cost ) );
			$sheet['columns']['ignored'] = array_merge( $sheet['columns']['ignored'], $cost );
			$sheet['items']              = array_map( [ self::class, 'without_cost' ], $sheet['items'] );
			$warnings[]                  = sprintf( /* translators: %s: 檔案的欄名 */ __( '網站沒有開成本功能，「%s」這一欄沒有匯入，其他欄照寫。', 'ys-mcp' ), $cost[0] );
		}
		$used = $sheet['columns']['used'];
		if ( 'clear' === ( $input['empty_cells'] ?? 'skip' ) ) {
			$lost = self::lost( $source, $used );
			if ( null !== $lost ) {
				return $lost;
			}
		}
		$skip  = 'skip' === ( $input['on_existing'] ?? 'update' );
		$keep  = 'custom' === ( $input['format'] ?? 'yscart' ) || true === ( $input['overwrite_stock'] ?? false ) ? [] : array_keys( array_diff(
			[
				'product' => 'stock_was',
				'variant' => 'variant.stock_was',
			],
			$used
		) );
		$items = self::compare( $sheet['items'], $input, $skip, $keep );
		unset( $sheet['items'] );
		$counts = self::counts( $items );
		if ( $counts['stock'] > 0 && ! in_array( 'stock_was', $used, true ) && ! in_array( 'variant.stock_was', $used, true ) ) {
			$warnings[] = sprintf( /* translators: %s: 幾件 */ __( '有 %s 件會改庫存。檔案沒有「匯出時的庫存」這一欄，分不出哪些是真的有改：只要跟網站上不同，就會改成檔案裡的數字，匯出之後賣掉的也會被蓋掉。不想改庫存，請把檔案裡的庫存欄刪掉再試。', 'ys-mcp' ), $counts['stock'] );
		}
		return [
			'hash'        => $source['hash'],
			'about'       => $source['about'],
			'columns'     => $sheet['columns'],
			'total'       => count( $items ),
			'csv_rows'    => $rows,
			'match_by'    => $sheet['match_by'],
			'on_existing' => $skip ? 'skip' : 'update',
			'warnings'    => $warnings,
			'counts'      => $counts,
			'marks'       => self::marks( $items ),
			'items'       => $items,
		];
	}

	/**
	 * 拿掉規格成本那一格（網站沒有開成本功能，後台商品頁沒有這一欄，寫了整件會失敗）。
	 *
	 * @param array<string, mixed> $item 檔案裡的。
	 * @return array<string, mixed>
	 */
	private static function without_cost( array $item ): array {
		foreach ( array_keys( $item['variants'] ) as $k ) {
			unset( $item['variants'][ $k ]['cells']['cost_price'] );
		}
		return $item;
	}

	/**
	 * 每一件對到網站上的哪一件、要改什麼。
	 *
	 * @param array<int, array<string, mixed>> $list  檔案裡的（YSCartImportSheet）。
	 * @param array<string, mixed>             $input 工具輸入（list_separator、format）。
	 * @param bool                             $skip  網站上已經有的不改（on_existing=skip）。
	 * @param string[]                         $keep  不寫的庫存（YSCartImportDiff）。
	 * @return array<int, array<string, mixed>>
	 */
	private static function compare( array $list, array $input, bool $skip, array $keep ): array {
		$sep    = (string) ( $input['list_separator'] ?? '|' );
		$custom = 'custom' === ( $input['format'] ?? 'yscart' );
		$skus   = [];
		$images = [];
		foreach ( $list as $item ) {
			if ( '' !== $item['sku'] ) {
				$skus[] = $item['sku'];
			}
			foreach ( [ 'image', 'gallery' ] as $field ) {
				$cell   = $item['cells'][ $field ] ?? $item['child']['cells'][ $field ] ?? '';
				$images = '' === $cell ? $images : array_merge( $images, 'image' === $field ? [ $cell ] : YSCartImportCell::split( $cell, $sep ) );
			}
		}
		$by_sku = YSCartImportSite::ids_by_sku( $skus );
		$value  = new YSCartImportValue( YSCartImportSite::context( $sep, $images ), $custom );
		$diff   = new YSCartImportDiff( $value, $keep );
		$new    = new YSCartImportNew( $value );
		$taken  = new YSCartImportSkus();
		$zeros  = null;
		$used   = [];
		$tried  = [ 0, 0 ];
		$out    = [];
		foreach ( array_chunk( array_keys( $list ), YSCartImportSite::CHUNK ) as $part ) {
			$target = [];
			foreach ( $part as $i ) {
				$ids          = 'id' === $list[ $i ]['by'] ? array_filter( [ $list[ $i ]['id'] ] ) : ( $by_sku[ mb_strtolower( $list[ $i ]['sku'] ) ] ?? [] );
				$target[ $i ] = array_values( $ids );
			}
			$products = YSCartImportSite::products( array_merge( [], ...array_values( $target ) ) );
			$batch    = [];
			foreach ( $part as $i ) {
				$item = $list[ $i ];
				unset( $list[ $i ] );
				$ids = $target[ $i ];
				$sku = '';
				$id  = 1 === count( $ids ) ? $ids[0] : 0;
				if ( [] !== $item['errors'] ) {
					$got = YSCartImportDiff::RESULT; // 檔案這一件本身就看不懂，不用再比。
				} elseif ( $id > 0 && isset( $products[ $id ] ) ) {
					$got = $skip ? [ 'skip' => '網站上已經有這件商品，on_existing 是 skip，沒有改。' ] + YSCartImportDiff::RESULT : $diff->update( $item, $products[ $id ] );
				} elseif ( $id > 0 ) {
					$got = [ 'errors' => [ sprintf( /* translators: %s: 商品 ID */ __( '網站上沒有商品 #%s。要新增商品請把 ID 留空白。', 'ys-mcp' ), $id ) ] ] + YSCartImportDiff::RESULT;
				} elseif ( [] !== $ids ) {
					$got = [ 'errors' => [ sprintf( /* translators: 1: 貨號 2: 幾件 3: 商品 ID 清單 */ __( '貨號「%1$s」在網站上對到 %2$s 件商品（#%3$s），請改用商品 ID 對（match_by: id）。', 'ys-mcp' ), $item['sku'], count( $ids ), implode( __( '、', 'ys-mcp' ) . '#', $ids ) ) ] ] + YSCartImportDiff::RESULT;
				} else {
					$got = $new->create( $item );
					$sku = '' === $got['skip'] ? $item['sku'] : '';
					// 網站上沒有這個貨號，但有前面多幾個 0 的：是試算表把 0 拿掉了。
					$zeros = null === $zeros && ctype_digit( $sku ) ? YSCartImportSite::zero_skus() : $zeros;
					if ( isset( $zeros[ $sku ] ) && ! isset( $by_sku[ mb_strtolower( $sku ) ] ) ) {
						$got['errors'][] = sprintf( /* translators: 1: 檔案裡的貨號 2: 網站上的貨號 */ __( '網站上沒有貨號「%1$s」，但有「%2$s」，可能是試算表把前面的 0 拿掉了。請把貨號那一欄設成文字格式再填一次。', 'ys-mcp' ), $sku, $zeros[ $sku ] );
					}
				}
				$got['errors'] = array_merge( $item['errors'], $got['errors'] );
				$batch[]       = [
					'item' => $item,
					'got'  => $got,
					'row'  => $got['row'],
					'sku'  => $sku,
					'id'   => $id,
				];
			}
			$taken->load( $batch );
			foreach ( $batch as [ 'item' => $item, 'got' => $got, 'sku' => $sku, 'id' => $id ] ) {
				// 同一件商品（或同一個新貨號）在檔案裡出現兩次：只有第一次算，後面的說清楚。
				$key = $id > 0 ? "#{$id}" : 's' . mb_strtolower( $item['sku'] );
				if ( isset( $used[ $key ] ) && '' === $got['skip'] && 's' !== $key ) {
					$got['errors'][] = $id > 0
						/* translators: 1: 行號 2: 商品 ID */
						? sprintf( __( '跟第 %1$s 行是同一件商品（#%2$s），一個檔案裡一件商品只能出現一次。', 'ys-mcp' ), $used[ $key ], $id )
						/* translators: 1: 行號 2: 貨號 */
						: sprintf( __( '跟第 %1$s 行是同一件商品（貨號「%2$s」），一個檔案裡一件商品只能出現一次。', 'ys-mcp' ), $used[ $key ], $item['sku'] );
				} else {
					$got = $taken->check( $got, $sku, $id, $item['line'], $custom );
				}
				$used[ $key ] = $used[ $key ] ?? $item['line'];
				$out[]        = self::result( $item, $got, $products[ $id ] ?? null, $tried );
			}
		}
		return $out;
	}

	/**
	 * 一件的結果；前 PREVIEW 件要寫的再用 yscart-products-import 的檢查看一次（不合格的不占名額，最多看 MAX_CHECK 件）。
	 *
	 * @param array<string, mixed>      $item    檔案裡的。
	 * @param array<string, mixed>      $got     比對的結果。
	 * @param array<string, mixed>|null $product 網站上的。
	 * @param array{0: int, 1: int}     $tried   （傳址）已經預覽幾件、檢查幾件。
	 * @return array<string, mixed>
	 */
	private static function result( array $item, array $got, ?array $product, array &$tried ): array {
		$ok  = [] === $got['errors'];
		$out = [
			'line'    => $item['line'],
			'lines'   => $item['lines'],
			'action'  => ! $ok ? 'error' : ( '' !== $got['skip'] || [] === $got['row'] ? 'skip' : ( null === $product ? 'create' : 'update' ) ),
			'id'      => (int) ( $product['id'] ?? 0 ),
			'sku'     => '' !== $item['sku'] ? $item['sku'] : (string) ( $product['now']['sku'] ?? '' ),
			'name'    => mb_substr( (string) ( $item['cells']['title'] ?? $product['now']['title'] ?? $item['child']['cells']['title'] ?? '' ), 0, 80 ),
			'hash'    => (string) ( $product['hash'] ?? '' ),
			'row'     => $got['row'],
			'was'     => $got['was'],
			'why'     => '' !== $got['skip'] ? $got['skip'] : ( $ok && [] === $got['row'] ? ( isset( $got['marks']['stock_kept'] ) ? self::STOCK_KEPT : self::SAME ) : '' ),
			'changes' => [],
			'errors'  => array_values( array_unique( $got['errors'] ) ),
			'notes'   => array_values( $got['notes'] ),
			'price'   => $got['price'],
			'publish' => $got['publish'],
			'marks'   => array_keys( $got['marks'] ),
		];
		if ( in_array( $out['action'], [ 'create', 'update' ], true ) && $tried[0] < self::PREVIEW && $tried[1] < self::MAX_CHECK ) {
			++$tried[1];
			$plan           = self::check( $out );
			$out['changes'] = $got['changes'];
			$out['errors']  = array_values( $plan['errors'] );
			$out['notes']   = array_values( array_unique( array_merge( $out['notes'], array_map( 'strval', $plan['notes'] ) ) ) );
			$out['action']  = [] === $out['errors'] ? $out['action'] : 'error';
			$tried[0]      += [] === $out['errors'] ? 1 : 0;
		}
		if ( 'error' === $out['action'] ) {
			$out['row']   = [];
			$out['was']   = [];
			$out['marks'] = [];
			$out['price'] = $out['publish'] = false;
		}
		return $out;
	}

	/**
	 * 要單獨列出來的，各在第幾行。
	 *
	 * @param array<int, array<string, mixed>> $items 全部。
	 * @return array<string, int[]>
	 */
	private static function marks( array $items ): array {
		$out = [];
		foreach ( $items as $item ) {
			foreach ( $item['marks'] as $mark ) {
				$out[ $mark ][] = $item['line'];
			}
		}
		return $out;
	}

	/**
	 * 整個檔案各有幾件。
	 *
	 * @param array<int, array<string, mixed>> $items 全部。
	 * @return array{create: int, update: int, skip: int, error: int, price: int, publish: int, stock: int}
	 */
	private static function counts( array $items ): array {
		$out = array_fill_keys( [ 'create', 'update', 'skip', 'error', 'price', 'publish', 'stock' ], 0 );
		foreach ( $items as $item ) {
			++$out[ $item['action'] ];
			$out['price']   += $item['price'] ? 1 : 0;
			$out['publish'] += $item['publish'] ? 1 : 0;
			$out['stock']   += isset( $item['row']['stock'] ) || isset( $item['row']['manage_stock'] ) ? 1 : 0;
		}
		return $out;
	}

	/**
	 * empty_cells=clear 時，「看起來空白、其實不是空的」格子（公式沒有存結果、錯誤值…）不能當成要清掉。
	 *
	 * @param array<string, mixed>  $source 讀檔的結果。
	 * @param array<string, string> $used   用到的欄。
	 */
	private static function lost( array $source, array $used ): ?\WP_Error {
		$where = [];
		foreach ( $source['lost'] as $col => $cells ) {
			$name = $source['header'][ $col ] ?? '';
			if ( isset( $used[ $name ] ) ) {
				$where[] = "「{$name}」" . implode( '、', $cells );
			}
		}
		return [] === $where ? null : new \WP_Error( 'ys_mcp_sheet_blank', '這些格子讀到的是空白，但不是真的空的（錯誤值、公式沒有存結果、放在格子裡的圖片，或被合併儲存格蓋住）：' . implode( '；', array_slice( $where, 0, 10 ) ) . '。empty_cells 是 clear，照匯入會把商品原本的資料清掉，所以整個檔案先不匯入。請在 Excel 補好這些格子再試，或改用 empty_cells: skip（空白不改）。' );
	}
}
