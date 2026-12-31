<?php
/**
 * YS CART 檔案匯入：表頭與資料列 → 一件商品一筆（純函式，不讀資料庫）。
 *
 * - yscart：後台匯出的商品檔。多規格商品一個規格一列、商品的欄每一列都重複，照商品 ID 併成一件。
 * - custom：店家自己的表格，欄位照 mapping。有「父商品」（貨號或 id:ID）的列是那件商品的規格；沒有父商品欄時，
 *   有屬性值的列照貨號（沒有貨號照名稱）併成一件。
 *
 * 一件商品：
 * - line、lines：檔案裡的行號（第一行、其他行）
 * - by、id、sku：用商品 ID 還是貨號對網站上的商品，跟對的值
 * - cells：商品的欄位 => 內容（YSCartImportCell::text 整理過；空白的欄不在裡面，empty_cells=clear 時每一行都空白的欄是空字串）
 * - more：同一欄在別行填了不一樣的內容，欄位 => [ [ 行號, 內容 ], … ]（跟網站上比過之後才知道算不算衝突）
 * - variants：規格 => { line, id, attrs（屬性 => 值）, cells }
 * - attrs：商品那一列寫的屬性選項
 * - child：檔案裡只有規格列、沒有商品自己的列時，規格列上的商品欄位 { cells, mixed（各列填得不一樣的欄） }；只在新增時用
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Import\YSImportCell;
use YangSheep\MCP\Import\YSImportListHint;

defined( 'ABSPATH' ) || exit;

final class YSCartImportSheet {

	/** 格式。 */
	public const FORMATS = [ 'yscart', 'custom' ];

	/** 一個檔案最多幾件商品（規格算在那一件裡）。 */
	public const MAX_ITEMS = 5000;

	/** 一個檔案最多幾列（商品加規格）。 */
	public const MAX_ROWS = 20000;

	/** 空的一件。 */
	private const ITEM = [
		'line'     => 0,
		'lines'    => [],
		'by'       => 'id',
		'id'       => 0,
		'sku'      => '',
		'cells'    => [],
		'more'     => [],
		'variants' => [],
		'attrs'    => [],
		'child'    => null,
		'errors'   => [],
	];

	/** @var bool 空白的格子要清掉（empty_cells=clear）。 */
	private bool $clear;

	/** @var array<string, array<string, mixed>> 併到一半的商品。 */
	private array $items = [];

	/** @var array<string, array<string, bool>> 每件商品哪些欄出現過空白（只在 clear 時記）。 */
	private array $blank = [];

	/** @var string[] 整個檔案的提醒。 */
	private array $warnings = [];

	/** @param bool $clear 空白的格子要清掉。 */
	private function __construct( bool $clear ) {
		$this->clear = $clear;
	}

	/**
	 * 表頭與資料列 → 商品。
	 *
	 * @param string[]                                       $header  表頭。
	 * @param array<int, array{line: int, cells: string[]}>  $records （傳址）資料列；一列一列用完就放掉，大檔案不會在記憶體裡留兩份。
	 * @param array<string, mixed>                           $input   工具輸入（format、mapping、list_separator、empty_cells、match_by）。
	 * @return array{items: array<int, array<string, mixed>>, columns: array{used: array<string, string>, ignored: string[]}, warnings: string[], match_by: string}|\WP_Error
	 */
	public static function items( array $header, array &$records, array $input ) {
		$custom   = 'custom' === ( $input['format'] ?? 'yscart' );
		$match_by = (string) ( $input['match_by'] ?? ( $custom ? 'sku' : 'id' ) );
		$columns  = $custom ? self::custom_columns( $header, $input['mapping'] ?? null ) : self::export_columns( $header );
		if ( is_wp_error( $columns ) ) {
			return $columns;
		}
		$fields = array_map( static fn( array $c ): string => $c[0] . '.' . $c[1], $columns['map'] );
		$needed = 'id' === $match_by ? 'product.product_id' : 'product.sku';
		if ( ! in_array( $needed, $fields, true ) && ! in_array( 'product.parent', $fields, true ) ) {
			return new \WP_Error( 'ys_mcp_import_columns', ( 'id' === $match_by ? 'match_by 是 id，但檔案裡沒有商品 ID 的欄' : 'match_by 是 sku，但檔案裡沒有貨號的欄' ) . '，沒辦法對到網站上的商品。' . ( $custom ? '請在 mapping 加上這一欄，或改 match_by。' : '請用後台匯出的原始欄名，或改 match_by。' ) );
		}
		$sheet = new self( 'clear' === ( $input['empty_cells'] ?? 'skip' ) );
		if ( $custom ) {
			$sheet->custom( $records, $columns['map'], $match_by, (string) ( $input['list_separator'] ?? '|' ) );
		} else {
			$sheet->export( $records, $columns['map'], $match_by );
		}
		$items = $sheet->finish();
		if ( count( $items ) > self::MAX_ITEMS ) {
			return new \WP_Error( 'ys_mcp_import_too_many_rows', '檔案裡有 ' . count( $items ) . ' 件商品，一次最多 ' . self::MAX_ITEMS . ' 件，請分成幾個檔案。' );
		}
		return [
			'items'    => $items,
			'columns'  => [
				'used'    => $columns['used'],
				'ignored' => $columns['ignored'],
			],
			'warnings' => array_values( array_unique( $sheet->warnings ) ),
			'match_by' => $match_by,
		];
	}

	/* ───────────── 後台匯出檔 ───────────── */

	/**
	 * 匯出檔的表頭 → 每一欄是哪個欄位。
	 *
	 * @param string[] $header 表頭。
	 * @return array{map: array<int, array{0: string, 1: string}>, used: array<string, string>, ignored: string[]}|\WP_Error
	 */
	private static function export_columns( array $header ) {
		$map     = [];
		$ignored = [];
		foreach ( $header as $i => $name ) {
			$at = YSCartImportColumns::EXPORT[ $name ] ?? null;
			if ( null === $at || ( '' !== $at[0] && in_array( $at, $map, true ) ) ) {
				if ( '' !== $name ) {
					$ignored[] = $name;
				}
				continue;
			}
			if ( '' !== $at[0] ) {
				$map[ $i ] = $at;
			}
		}
		if ( count( $map ) < 2 ) {
			return new \WP_Error( 'ys_mcp_import_columns', '這個檔案不像 YS CART 後台匯出的商品檔（要有「ID」「商品名稱」這些欄；檔案的欄名：' . implode( '、', array_slice( array_filter( $header ), 0, 30 ) ) . '）。自己做的表格請用 format: custom，並用 mapping 指定每一欄是什麼。' );
		}
		return self::described( $header, $map, $ignored );
	}

	/**
	 * 匯出檔的列。
	 *
	 * @param array<int, array{line: int, cells: string[]}> $records  資料列。
	 * @param array<int, array{0: string, 1: string}>       $map      每一欄是哪個欄位。
	 * @param string                                        $match_by id 或 sku。
	 */
	private function export( array &$records, array $map, string $match_by ): void {
		foreach ( array_keys( $records ) as $k ) {
			$row     = self::cells( $records[ $k ]['cells'], $map );
			$line    = (int) $records[ $k ]['line'];
			$id      = (string) ( $row['product']['product_id'] ?? '' );
			$variant = '' !== implode( '', $row['variant'] );
			unset( $records[ $k ], $row['product']['product_id'] );
			if ( 'sku' === $match_by ) {
				unset( $row['variant']['variant_id'] ); // 用貨號對＝別的網站匯出的檔案也能用，那邊的規格 ID 在這裡不算數。
			}
			// 同一件商品的好幾列用商品 ID 併；沒有 ID 的列是新商品，一列一件。
			$key = '' !== $id ? 'i' . $id : 'l' . $line;
			$this->open( $key, $line, $match_by, $id, (string) ( $row['product']['sku'] ?? '' ) );
			$this->product( $key, $row['product'], $line );
			if ( $variant ) {
				$this->variant( $key, $line, $row['variant'], [] );
			}
		}
	}

	/* ───────────── 自己的表格 ───────────── */

	/**
	 * mapping → 每一欄是哪個欄位。
	 *
	 * @param string[] $header  表頭。
	 * @param mixed    $mapping 欄名 => 欄位。
	 * @return array{map: array<int, array{0: string, 1: string}>, used: array<string, string>, ignored: string[]}|\WP_Error
	 */
	private static function custom_columns( array $header, $mapping ) {
		if ( ! is_array( $mapping ) || [] === $mapping ) {
			return new \WP_Error( 'ys_mcp_import_mapping', 'format=custom 要給 mapping（{ 檔案的欄名: 欄位 }）。可用的欄位：' . YSCartImportColumns::targets() . '。' );
		}
		$missing = array_diff( array_map( 'strval', array_keys( $mapping ) ), $header );
		if ( [] !== $missing ) {
			return new \WP_Error( 'ys_mcp_import_mapping', 'mapping 裡的欄名在檔案表頭找不到：' . implode( '、', array_slice( $missing, 0, 20 ) ) . '（檔案的欄名：' . implode( '、', array_slice( array_filter( $header ), 0, 40 ) ) . '）。' );
		}
		$map     = [];
		$ignored = [];
		foreach ( $header as $i => $name ) {
			if ( ! array_key_exists( $name, $mapping ) ) {
				if ( '' !== $name ) {
					$ignored[] = $name;
				}
				continue;
			}
			$target = is_string( $mapping[ $name ] ) ? $mapping[ $name ] : '';
			$at     = YSCartImportColumns::target( $target );
			if ( null === $at ) {
				return new \WP_Error( 'ys_mcp_import_mapping', "mapping：「{$name}」對到的「{$target}」不是可以匯入的欄位（可用：" . YSCartImportColumns::targets() . '）。' );
			}
			if ( '' === $at[0] ) {
				continue;
			}
			if ( in_array( $at, $map, true ) ) {
				return new \WP_Error( 'ys_mcp_import_mapping', "mapping：有兩欄都對到「{$target}」（第二欄是「{$name}」），請只留一欄，另一欄改成 skip。" );
			}
			$map[ $i ] = $at;
		}
		return self::described( $header, $map, $ignored );
	}

	/**
	 * 自己的表格的列。
	 *
	 * @param array<int, array{line: int, cells: string[]}> $records  資料列。
	 * @param array<int, array{0: string, 1: string}>       $map      每一欄是哪個欄位。
	 * @param string                                        $match_by id 或 sku。
	 * @param string                                        $sep      清單分隔符號。
	 */
	private function custom( array &$records, array $map, string $match_by, string $sep ): void {
		$has_parent = in_array( [ 'product', 'parent' ], $map, true );
		$rows       = [];
		$by_title   = [];
		$sku_rows   = [];
		$hint       = new YSImportListHint( $sep );
		foreach ( array_keys( $records ) as $k ) {
			$row = self::cells( $records[ $k ]['cells'], $map ) + [ 'line' => (int) $records[ $k ]['line'] ];
			unset( $records[ $k ] );
			$p              = $row['product'];
			$row['parent']  = (string) ( $p['parent'] ?? '' );
			$row['id']      = (string) ( $p['product_id'] ?? '' );
			$row['sku']     = (string) ( $p['sku'] ?? '' );
			$row['title']   = (string) ( $p['title'] ?? '' );
			$row['options'] = array_filter( $row['attribute'], static fn( string $v ): bool => '' !== $v );
			$row['is_var']  = '' !== $row['parent'] || '' !== (string) ( $row['variant']['variant_id'] ?? '' ) || '' !== (string) ( $row['variant']['sku'] ?? '' ) || ( ! $has_parent && [] !== $row['options'] );
			unset( $row['product']['parent'], $row['product']['product_id'], $row['attribute'] );
			$hint->look( YSCartImportColumns::product_name( 'category_ids' ), (string) ( $p['category_ids'] ?? '' ) );
			$hint->look( YSCartImportColumns::product_name( 'gallery' ), (string) ( $p['gallery'] ?? '' ) );
			foreach ( $row['is_var'] ? [] : $row['options'] as $name => $list ) {
				$hint->look( (string) $name, $list, true );
			}
			if ( $row['is_var'] && '' === $row['parent'] && '' !== $row['sku'] && '' !== $row['title'] ) {
				$sku                                = mb_strtolower( $row['sku'] );
				$by_title[ $row['title'] ][ $sku ] = true;
				$sku_rows[ $sku ]                   = ( $sku_rows[ $sku ] ?? 0 ) + 1;
			}
			$rows[] = $row;
		}
		$this->warnings = array_merge( $this->warnings, $hint->notes() );
		// 先放商品自己的列，規格列才知道父商品在不在檔案裡（規格寫在父商品前面也可以）。
		$alias = [];
		foreach ( [ false, true ] as $child ) {
			foreach ( $rows as $k => $row ) {
				if ( $child !== ( '' !== $row['parent'] ) ) {
					continue;
				}
				unset( $rows[ $k ] );
				$child ? $this->child_row( $row, $alias ) : $this->own_row( $row, $match_by, $sep, $alias, $by_title, $sku_rows );
			}
		}
	}

	/**
	 * 商品自己的一列，或沒有父商品欄時的規格列。
	 *
	 * @param array<string, mixed>              $row      一列。
	 * @param string                            $match_by id 或 sku。
	 * @param string                            $sep      清單分隔符號。
	 * @param array<string, string>             $alias    （傳址）貨號 => 併到哪一件。
	 * @param array<string, array<string,bool>> $by_title 名稱 => 用過的貨號。
	 * @param array<string, int>                $sku_rows 貨號 => 幾列。
	 */
	private function own_row( array $row, string $match_by, string $sep, array &$alias, array $by_title, array $sku_rows ): void {
		$sku  = mb_strtolower( $row['sku'] );
		$same = $row['is_var'] && isset( $by_title[ $row['title'] ] ) ? array_keys( $by_title[ $row['title'] ] ) : [];
		$own  = count( $same ) > 1 && [] === array_filter( $same, static fn( $s ): bool => $sku_rows[ $s ] > 1 );
		if ( 'id' === $match_by && '' !== $row['id'] ) {
			$key = 'i' . $row['id'];
		} elseif ( $own ) {
			$key = 't' . $row['title'];
		} elseif ( '' !== $sku ) {
			$key = 's' . $sku;
		} else {
			$key = $row['is_var'] && '' !== $row['title'] ? 't' . $row['title'] : 'l' . $row['line'];
		}
		if ( 'sku' === $match_by && '' !== $row['id'] ) {
			$this->warnings[] = __( 'match_by 是 sku，用貨號對商品，檔案裡的商品 ID 沒有用到。', 'ys-mcp' );
		}
		$this->open( $key, $row['line'], $match_by, $row['id'], $own ? '' : $row['sku'] );
		if ( '' !== $sku ) {
			$alias[ $sku ] = $alias[ $sku ] ?? $key;
		}
		if ( ! $row['is_var'] ) {
			if ( '' !== (string) ( $row['variant']['cost_price'] ?? '' ) ) {
				$this->warnings[] = __( '沒有規格的商品，成本要到後台改，檔案裡的成本沒有匯入。', 'ys-mcp' );
			}
			$this->product( $key, $row['product'], $row['line'] );
			foreach ( $row['options'] as $name => $list ) {
				$this->items[ $key ]['attrs'][ $name ] = YSCartImportCell::split( $list, $sep );
			}
			return;
		}
		if ( $own ) {
			$this->items[ $key ]['errors']['own'] = sprintf( /* translators: %s: 商品名稱；parent 是欄位代號 */ __( '「%s」有好幾列、每一列的貨號都不同，看起來是同一件商品的不同規格。請加一欄「父商品」，每一列都填這件商品自己的貨號，再把那一欄對到 parent。', 'ys-mcp' ), $row['title'] );
		}
		$mine = array_intersect_key( $row['product'], array_flip( YSCartImportColumns::ROW_OF_VARIANT ) );
		$this->product( $key, array_diff_key( $row['product'], $mine, $own ? [ 'sku' => 1 ] : [] ), $row['line'] );
		$this->variant( $key, $row['line'], $mine + $row['variant'], $row['options'] );
	}

	/**
	 * 有父商品的一列。
	 *
	 * @param array<string, mixed>  $row   一列。
	 * @param array<string, string> $alias 貨號 => 併到哪一件。
	 */
	private function child_row( array $row, array $alias ): void {
		$id  = 1 === preg_match( '/^id:\s*(\d+)$/i', $row['parent'], $m ) ? $m[1] : '';
		$sku = '' === $id ? mb_strtolower( $row['parent'] ) : '';
		$key = '' !== $id ? 'i' . $id : ( $alias[ $sku ] ?? 's' . $sku );
		$new = ! isset( $this->items[ $key ] );
		$this->open( $key, $row['line'], '' !== $id ? 'id' : 'sku', $id, '' === $id ? $row['parent'] : '' );
		if ( $new ) {
			$this->items[ $key ]['child'] = [
				'cells' => [],
				'mixed' => [],
			];
		}
		$mine = array_intersect_key( $row['product'], array_flip( array_merge( YSCartImportColumns::ROW_OF_VARIANT, [ 'sku' ] ) ) );
		if ( null !== $this->items[ $key ]['child'] ) {
			foreach ( array_filter( array_diff_key( $row['product'], $mine ), static fn( string $v ): bool => '' !== $v ) as $field => $cell ) {
				$first = $this->items[ $key ]['child']['cells'][ $field ] ?? $cell;
				$this->items[ $key ]['child']['cells'][ $field ] = $first;
				if ( $first !== $cell ) {
					$this->items[ $key ]['child']['mixed'][ $field ] = true;
				}
			}
		}
		$this->variant( $key, $row['line'], array_diff_key( $mine, [ 'sku' => 1 ] ) + $row['variant'] + $mine, $row['options'] );
	}

	/* ───────────── 併成一件 ───────────── */

	/**
	 * 開一件商品，或在既有的那一件記下這一行。
	 *
	 * @param string $key  併的依據。
	 * @param int    $line 行號。
	 * @param string $by   id 或 sku。
	 * @param string $id   商品 ID 那一格。
	 * @param string $sku  貨號。
	 */
	private function open( string $key, int $line, string $by, string $id, string $sku ): void {
		if ( isset( $this->items[ $key ] ) ) {
			$this->items[ $key ]['lines'][] = $line;
			return;
		}
		$n = '' === $id ? 0 : YSImportCell::int( $id );
		$this->items[ $key ] = [
			'line' => $line,
			'by'   => $by,
			'id'   => max( 0, (int) $n ),
			'sku'  => $sku,
		] + self::ITEM;
		if ( 'id' === $by && '' !== $id && ( null === $n || $n <= 0 ) ) {
			$this->items[ $key ]['errors']['id'] = sprintf( /* translators: %s: 那一格的內容 */ __( '商品 ID「%s」看不懂，要是數字。要新增商品請把 ID 留空白。', 'ys-mcp' ), $id );
		}
	}

	/**
	 * 商品的欄位：同一欄在別行填了不一樣的內容，另外記下來。
	 *
	 * @param string                $key   哪一件。
	 * @param array<string, string> $cells 欄位 => 內容。
	 * @param int                   $line  行號。
	 */
	private function product( string $key, array $cells, int $line ): void {
		$item = &$this->items[ $key ];
		foreach ( $cells as $field => $cell ) {
			if ( '' === $cell ) {
				if ( $this->clear ) {
					$this->blank[ $key ][ $field ] = true;
				}
				continue;
			}
			if ( ! isset( $item['cells'][ $field ] ) ) {
				$item['cells'][ $field ] = $cell;
			} elseif ( $item['cells'][ $field ] !== $cell ) {
				$item['more'][ $field ][] = [ $line, $cell ];
			}
		}
	}

	/**
	 * 一個規格。
	 *
	 * @param string                $key   哪一件。
	 * @param int                   $line  行號。
	 * @param array<string, string> $cells 欄位 => 內容。
	 * @param array<string, string> $attrs 屬性 => 值。
	 */
	private function variant( string $key, int $line, array $cells, array $attrs ): void {
		$item = &$this->items[ $key ];
		$id   = (string) ( $cells['variant_id'] ?? '' );
		$n    = '' === $id ? 0 : YSImportCell::int( $id );
		unset( $cells['variant_id'] );
		if ( null === $n || $n < 0 ) {
			$item['errors'][] = sprintf( /* translators: 1: 行號 2: 那一格的內容 */ __( '第 %1$s 行：規格 ID「%2$s」看不懂，要是數字。', 'ys-mcp' ), $line, $id );
		}
		$item['variants'][] = [
			'line'  => $line,
			'id'    => max( 0, (int) $n ),
			'attrs' => $attrs,
			'cells' => $this->clear ? $cells : array_filter( $cells, static fn( string $v ): bool => '' !== $v ),
		];
	}

	/**
	 * 全部併好：每一行都空白的欄記成空字串（只在 clear 時），照檔案的順序排。
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function finish(): array {
		foreach ( $this->blank as $key => $fields ) {
			$this->items[ $key ]['cells'] += array_fill_keys( array_keys( $fields ), '' );
		}
		$items       = array_values( $this->items );
		$this->items = [];
		usort( $items, static fn( array $a, array $b ): int => $a['line'] <=> $b['line'] );
		foreach ( $items as $i => $item ) {
			$items[ $i ]['errors'] = array_values( $item['errors'] );
		}
		return $items;
	}

	/* ───────────── 小工具 ───────────── */

	/**
	 * 一列的格子照層分開。
	 *
	 * @param string[]                                $cells 一列。
	 * @param array<int, array{0: string, 1: string}> $map   每一欄是哪個欄位。
	 * @return array{product: array<string, string>, variant: array<string, string>, attribute: array<string, string>}
	 */
	private static function cells( array $cells, array $map ): array {
		$out = [
			'product'   => [],
			'variant'   => [],
			'attribute' => [],
		];
		foreach ( $map as $i => [ $layer, $field ] ) {
			$out[ $layer ][ $field ] = YSCartImportCell::text( (string) ( $cells[ $i ] ?? '' ) );
		}
		return $out;
	}

	/**
	 * 欄位對應的結果（dry_run 會列出來）。
	 *
	 * @param string[]                                $header  表頭。
	 * @param array<int, array{0: string, 1: string}> $map     每一欄是哪個欄位。
	 * @param string[]                                $ignored 沒有用到的欄。
	 * @return array{map: array<int, array{0: string, 1: string}>, used: array<string, string>, ignored: string[]}
	 */
	private static function described( array $header, array $map, array $ignored ): array {
		$used = [];
		foreach ( $map as $i => [ $layer, $field ] ) {
			$used[ $header[ $i ] ] = 'product' === $layer || 'variant_id' === $field || 'cost_price' === $field ? $field : ( 'attribute' === $layer ? "attribute.{$field}" : "variant.{$field}" );
		}
		return [
			'map'     => $map,
			'used'    => $used,
			'ignored' => array_values( array_unique( $ignored ) ),
		];
	}
}
