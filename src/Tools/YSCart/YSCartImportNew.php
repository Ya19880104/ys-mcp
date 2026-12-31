<?php
/**
 * YS CART 檔案匯入：網站上沒有的商品 → yscart-products-import 的新增列（純函式，不讀資料庫）。
 *
 * 新增一定要有貨號：重送、程序中斷之後要靠貨號確認有沒有建好，沒有貨號就對不到，會多建一件。
 * 只新增一般與多規格商品（和 yscart-products-import 相同）；多規格商品要知道每個規格的屬性，
 * 後台匯出檔只有「紅 / M」這種規格標籤，看不出屬性名稱，所以只有 format: custom 能新增多規格。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartImportNew {

	/** 一件商品最多幾個規格、幾種屬性、一種屬性最多幾個值（和 yscart-products-import 相同）。 */
	public const MAX_VARIANTS    = 100;
	private const MAX_ATTRIBUTES = 5;
	private const MAX_VALUES     = 50;

	private YSCartImportValue $value;

	/** @param YSCartImportValue $value 格子的內容怎麼看。 */
	public function __construct( YSCartImportValue $value ) {
		$this->value = $value;
	}

	/** 沒有填庫存、或填 -1 的說明（1.8.0 起是目前畫面的語言）。 */
	private static function no_stock(): string {
		return __( '不管理（不限數量）', 'ys-mcp' );
	}

	/**
	 * 新增一件。
	 *
	 * @param array<string, mixed> $item 檔案裡的（YSCartImportSheet）。
	 * @return array<string, mixed> 同 YSCartImportDiff::RESULT。
	 */
	public function create( array $item ): array {
		$out    = YSCartImportDiff::RESULT;
		$cells  = array_filter( null === $item['child'] ? $item['cells'] : [ 'sku' => $item['sku'] ] + $item['child']['cells'], static fn( string $v ): bool => '' !== $v );
		$sale   = $this->value->sale(
			[
				'cells' => $cells,
				'more'  => $item['more'],
			],
			''
		);
		$cells  = array_filter( $sale['cells'], static fn( string $v ): bool => '' !== $v );
		$item   = [ 'more' => $sale['more'] ] + $item;
		$status = YSCartImportCell::status( $cells['status'] ?? '草稿' );
		$type   = YSCartImportCell::type( $cells['type'] ?? ( [] === $item['variants'] ? 'simple' : 'variable' ) );
		if ( 'trash' === $status ) {
			$out['skip'] = '檔案裡這件商品的狀態是已刪除，沒有新增。';
			return $out;
		}
		if ( '' === ( $cells['sku'] ?? '' ) ) {
			$out['errors'][] = __( '沒有貨號，沒辦法新增：新增的商品一定要有貨號，重新匯入時才對得到、不會多建一件。', 'ys-mcp' );
		} elseif ( YSCartImportDiff::sheet_made( $cells['sku'] ) ) {
			$out['errors'][] = sprintf( /* translators: 1: 欄位名稱 2: 那一格的內容 */ __( '「%1$s」是「%2$s」，看起來被試算表改過。請把那一欄設成文字格式再填一次。', 'ys-mcp' ), YSCartImportColumns::product_name( 'sku' ), $cells['sku'] );
		}
		if ( ! isset( $cells['title'] ) ) {
			$out['errors'][] = null === $item['child'] ? __( '新增商品要有名稱。', 'ys-mcp' ) : sprintf( /* translators: %s: 父商品的貨號 */ __( '找不到父商品「%s」：網站上沒有，檔案裡也沒有它自己的列或名稱。請確認父商品的貨號，或加一列父商品。', 'ys-mcp' ), $item['sku'] );
		}
		foreach ( array_keys( $item['child']['mixed'] ?? [] ) as $field ) {
			$out['errors'][] = sprintf( /* translators: %s: 欄位名稱 */ __( '每個規格的「%s」填得不一樣，不知道商品要用哪一個。請加一列父商品自己的資料，或把每個規格填成一樣的。', 'ys-mcp' ), YSCartImportColumns::product_name( $field ) );
		}
		if ( ! in_array( $type, [ 'simple', 'variable' ], true ) ) {
			$out['errors'][] = sprintf( /* translators: %s: 檔案裡填的類型 */ __( '「類型」是「%s」：匯入只能新增一般商品和多規格商品，其他類型請到後台建立。', 'ys-mcp' ), $cells['type'] );
		} elseif ( ( 'variable' === $type ) !== ( [] !== $item['variants'] ) ) {
			$out['errors'][] = 'variable' === $type ? __( '多規格商品要有規格。請一個規格一列，填每個屬性的值。', 'ys-mcp' ) : __( '「類型」是一般商品，檔案裡卻有規格。', 'ys-mcp' );
		}
		if ( ! in_array( $status, [ 'publish', 'draft' ], true ) ) {
			$out['errors'][] = sprintf( /* translators: %s: 檔案裡填的狀態 */ __( '「狀態」是「%s」：新增的商品只能是「已發佈」或「草稿」。', 'ys-mcp' ), $cells['status'] );
		}
		$row = $this->fields( $cells, $item, $out );
		if ( 'variable' === $type ) {
			if ( isset( $row['stock_qty'] ) ) {
				unset( $row['stock_qty'] );
				$out['notes'][] = __( '有規格的商品，庫存看各規格；商品那一列的庫存沒有匯入。', 'ys-mcp' );
			}
			$row += $this->variants( $item, $row, $out );
		}
		if ( [] !== $out['errors'] ) {
			return $out;
		}
		if ( $sale['same_sale'] ) {
			$out['marks']['same_sale'] = true;
		}
		if ( 'simple' === $type && ! isset( $row['price'] ) && 'publish' === $status ) {
			$status                   = 'draft'; // 沒有售價的商品上架了顧客也不能買；YS CART 自己的匯入一樣先存成草稿。
			$out['marks']['unpriced'] = true;
			$out['notes'][]           = __( '沒有售價，先存成草稿。補上售價之後再上架。', 'ys-mcp' );
		}
		$out['row']       = [ 'type' => $type ] + $row + [ 'status' => $status ];
		$out['publish']   = 'publish' === $status;
		$out['changes'][] = sprintf(
			/* translators: %s: 一般商品，或多規格商品（幾個規格） */
			$out['publish'] ? __( '新增%s，建立後上架', 'ys-mcp' ) : __( '新增%s，存成草稿', 'ys-mcp' ),
			'variable' === $type ? sprintf( /* translators: %s: 幾個規格 */ __( '多規格商品（%s 個規格）', 'ys-mcp' ), count( $row['variants'] ) ) : YSCartImportCell::label( 'simple' )
		);
		foreach ( YSCartImportColumns::PRODUCT as $field => $spec ) {
			$form = YSCartImportDiff::FORM_FIELDS[ $field ] ?? '';
			$v    = '' === $form ? ( $row[ $field ] ?? null ) : ( $row['fields'][ $form ] ?? null );
			if ( null !== $v ) {
				$out['changes'][] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), YSCartImportColumns::product_name( $field ), $this->value->show( $spec[0], 'stock_qty' === $field && -1 === $v ? self::no_stock() : $v ) );
			}
		}
		if ( 'simple' === $type && ! isset( $row['stock_qty'] ) ) {
			$out['changes'][] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), YSCartImportColumns::product_name( 'stock_qty' ), self::no_stock() );
		}
		$free = [];
		foreach ( $row['variants'] ?? [] as $v ) {
			$name             = implode( ' / ', $v['attributes'] );
			$out['changes'][] = sprintf( /* translators: 1: 規格名稱 2: 價格、庫存、貨號 */ __( '規格：%1$s（%2$s）', 'ys-mcp' ), $name, self::variant_text( $v ) );
			$free            += self::free( $v['price'] ?? $row['price'] ?? null, $v['sale_price'] ?? null ) ? [ $name => $name ] : [];
		}
		return self::mark_free( $out, 'simple' === $type && self::free( $row['price'] ?? null, $row['sale_price'] ?? null ) ? [ '' ] : $free );
	}

	/**
	 * 商品的欄位。
	 *
	 * @param array<string, string> $cells 內容（沒有空白的）。
	 * @param array<string, mixed>  $item  檔案裡的。
	 * @param array<string, mixed>  $out   （傳址）結果。
	 * @return array<string, mixed>
	 */
	private function fields( array $cells, array $item, array &$out ): array {
		$row = [];
		foreach ( YSCartImportColumns::PRODUCT as $field => $spec ) {
			if ( ! isset( $cells[ $field ] ) || 'type' === $field || 'status' === $field ) {
				continue;
			}
			$name = YSCartImportColumns::product_name( $field );
			try {
				$v = $this->value->make( $field, $spec[0], $cells[ $field ], $name, $spec[3] ?? 0 );
				foreach ( $item['more'][ $field ] ?? [] as [ $line, $other ] ) {
					if ( $v !== $this->value->make( $field, $spec[0], $other, $name, $spec[3] ?? 0 ) ) {
						$out['errors'][] = sprintf( /* translators: 1: 欄位名稱 2: 行號 3: 內容 4: 行號 5: 內容 */ __( '「%1$s」第 %2$s 行是「%3$s」、第 %4$s 行是「%5$s」，同一件商品要填一樣的。', 'ys-mcp' ), $name, $item['line'], $cells[ $field ], $line, $other );
						break;
					}
				}
			} catch ( YSCartImportProblem $e ) {
				$out['errors'][] = $e->text;
				continue;
			}
			if ( 'slug' === $field && YSCartImportDiff::sheet_made( $cells[ $field ] ) ) {
				$out['errors'][] = sprintf( /* translators: 1: 欄位名稱 2: 那一格的內容 */ __( '「%1$s」是「%2$s」，看起來被試算表改過。請把那一欄設成文字格式再填一次。', 'ys-mcp' ), $name, $cells[ $field ] );
			}
			if ( 'stock_qty' === $field && ( $v < -1 || $v > YSCartProductTools::STOCK_QUANTITY_MAX ) ) {
				$out['errors'][] = sprintf( /* translators: 1: 欄位名稱 2: 那一格的內容 */ __( '「%1$s」是「%2$s」：請填 0 以上的整數，或 -1（不管理庫存）。', 'ys-mcp' ), $name, $cells[ $field ] );
			}
			if ( null === $v ) {
				continue;
			}
			if ( isset( YSCartImportDiff::FORM_FIELDS[ $field ] ) ) {
				$row['fields'][ YSCartImportDiff::FORM_FIELDS[ $field ] ] = $v;
			} else {
				$row[ $field ] = $v;
			}
		}
		self::check_sale( $row, 0, $out );
		return $row;
	}

	/**
	 * 屬性與規格。
	 *
	 * @param array<string, mixed> $item 檔案裡的。
	 * @param array<string, mixed> $row  商品的欄位。
	 * @param array<string, mixed> $out  （傳址）結果。
	 * @return array{attributes: array<int, array{name: string, values: string[]}>, variants: array<int, array<string, mixed>>}
	 */
	private function variants( array $item, array $row, array &$out ): array {
		$values = $item['attrs'];
		$names  = [];
		foreach ( $item['variants'] as $v ) {
			$names += $v['attrs'];
		}
		$list = [];
		$skus = [];
		$used = [];
		foreach ( $item['variants'] as $v ) {
			$lost = array_diff( array_keys( $names ), array_keys( $v['attrs'] ) );
			if ( [] === $names || [] !== $lost ) {
				$out['errors'][] = [] === $names
					/* translators: %s: 行號 */
					? sprintf( __( '第 %s 行：沒有屬性（例如顏色、尺寸），沒辦法新增規格。請用 format: custom，並把屬性的欄對到 attribute.屬性名稱。', 'ys-mcp' ), $v['line'] )
					/* translators: 1: 行號 2: 屬性名稱 */
					: sprintf( __( '第 %1$s 行：少了屬性「%2$s」的值。', 'ys-mcp' ), $v['line'], implode( __( '、', 'ys-mcp' ), $lost ) );
				continue;
			}
			$v   = $this->value->sale( $v, (string) ( $row['price'] ?? '' ) ); // 沒有自己的售價，賣的就是商品的售價。
			$new = self::variant( $this->value, $v, $out['errors'], $out['notes'] );
			if ( $v['same_sale'] ) {
				$out['marks']['same_sale'] = true;
			}
			if ( null === $new ) {
				continue;
			}
			$key = implode( "\n", $new['attributes'] );
			$sku = mb_strtolower( $new['sku'] ?? '' );
			if ( isset( $used[ $key ] ) || ( '' !== $sku && isset( $skus[ $sku ] ) ) ) {
				$out['errors'][] = isset( $used[ $key ] )
					/* translators: 1: 行號 2: 行號 3: 規格名稱 */
					? sprintf( __( '第 %1$s 行和第 %2$s 行是同一個規格「%3$s」。', 'ys-mcp' ), $used[ $key ], $v['line'], implode( ' / ', $new['attributes'] ) )
					/* translators: 1: 行號 2: 行號 3: 貨號 */
					: sprintf( __( '第 %1$s 行和第 %2$s 行的規格貨號一樣（%3$s）。', 'ys-mcp' ), $skus[ $sku ], $v['line'], $new['sku'] );
			}
			if ( ! isset( $new['price'] ) && ! isset( $row['price'] ) ) {
				$out['errors'][] = sprintf( /* translators: %s: 行號 */ __( '第 %s 行：沒有售價。請填這個規格的售價，或填商品的售價。', 'ys-mcp' ), $v['line'] );
			}
			$used[ $key ] = $v['line'];
			$skus[ $sku ] = $v['line'];
			foreach ( $new['attributes'] as $name => $value ) {
				if ( ! in_array( $value, $values[ $name ] ?? [], true ) ) {
					$values[ $name ][] = $value;
				}
			}
			$list[] = $new;
		}
		$attributes = [];
		foreach ( array_keys( $names ) as $name ) {
			$attributes[] = [
				'name'   => (string) $name,
				'values' => $values[ $name ] ?? [],
			];
			if ( count( $values[ $name ] ?? [] ) > self::MAX_VALUES ) {
				$out['errors'][] = sprintf( /* translators: 1: 屬性名稱 2: 幾個 3: 上限 */ __( '屬性「%1$s」有 %2$s 個值，最多 %3$s 個。', 'ys-mcp' ), $name, count( $values[ $name ] ), self::MAX_VALUES );
			}
		}
		if ( count( $item['variants'] ) > self::MAX_VARIANTS ) {
			$out['errors'][] = sprintf( /* translators: 1: 上限 2: 幾個 */ __( '一件商品最多 %1$s 個規格，檔案裡有 %2$s 個。', 'ys-mcp' ), self::MAX_VARIANTS, count( $item['variants'] ) );
		}
		if ( count( $names ) > self::MAX_ATTRIBUTES ) {
			$out['errors'][] = sprintf( /* translators: 1: 上限 2: 幾種 */ __( '一件商品最多 %1$s 種屬性，檔案裡有 %2$s 種。', 'ys-mcp' ), self::MAX_ATTRIBUTES, count( $names ) );
		}
		return [
			'attributes' => $attributes,
			'variants'   => $list,
		];
	}

	/**
	 * 一個新規格（新增商品、幫既有商品加規格共用）。特價期間、重量、成本跟規格一起建立：分兩次寫的話，中間那段時間特價會馬上生效。
	 *
	 * @param YSCartImportValue    $value  格子的內容怎麼看。
	 * @param array<string, mixed> $v      規格列。
	 * @param string[]             $errors （傳址）不合格的原因。
	 * @param string[]             $notes  （傳址）提醒。
	 * @return array<string, mixed>|null
	 */
	public static function variant( YSCartImportValue $value, array $v, array &$errors, array &$notes ): ?array {
		$before = count( $errors );
		foreach ( $v['attrs'] as $name => $one ) {
			if ( YSCartImportCell::sheet_number( $one ) ) {
				$errors[] = sprintf( /* translators: 1: 行號 2: 屬性名稱 3: 那一格的內容 */ __( '第 %1$s 行：「%2$s」是「%3$s」，看起來被試算表改過。請把那一欄設成文字格式再填一次。', 'ys-mcp' ), $v['line'], $name, $one );
			} elseif ( YSCartImportCell::sheet_date( $one ) ) {
				$notes[ "date{$name}{$one}" ] = sprintf( /* translators: 1: 行號 2: 屬性名稱 3: 那一格的內容 */ __( '第 %1$s 行：「%2$s」會寫成「%3$s」。如果原本填的是 10-12 這種寫法，是試算表把它變成日期了，請把那一欄設成文字格式再填一次。', 'ys-mcp' ), $v['line'], $name, $one );
			} elseif ( false !== strpos( $one, ',' ) || mb_strlen( $one ) > 100 ) {
				$errors[] = sprintf( /* translators: 1: 行號 2: 屬性名稱 3: 那一格的內容 */ __( '第 %1$s 行：「%2$s」是「%3$s」，屬性的值不能有逗號，也不能超過 100 個字。', 'ys-mcp' ), $v['line'], $name, mb_substr( $one, 0, 60 ) );
			}
		}
		$out = [ 'attributes' => $v['attrs'] ];
		foreach ( array_diff_key( YSCartImportColumns::VARIANT, [ 'label' => 1, 'is_active' => 1 ] ) as $field => $spec ) {
			$cell = $v['cells'][ $field ] ?? '';
			if ( '' === $cell ) {
				continue;
			}
			$label = sprintf( /* translators: 1: 行號 2: 欄位名稱 */ __( '第 %1$s 行的%2$s', 'ys-mcp' ), $v['line'], YSCartImportColumns::variant_name( $field ) );
			try {
				$out[ $field ] = $value->make( $field, $spec[0], $cell, $label, $spec[3] ?? 0 );
			} catch ( YSCartImportProblem $e ) {
				$errors[] = $e->text;
				continue;
			}
			if ( ( 'sku' === $field && YSCartImportDiff::sheet_made( $cell ) ) || ( 'stock_qty' === $field && ( $out[ $field ] < -1 || $out[ $field ] > YSCartProductTools::STOCK_QUANTITY_MAX ) ) ) {
				$errors[] = sprintf(
					'sku' === $field
						/* translators: 1: 欄位名稱 2: 那一格的內容 */
						? __( '「%1$s」是「%2$s」，看起來被試算表改過。請把那一欄設成文字格式再填一次。', 'ys-mcp' )
						/* translators: 1: 欄位名稱 2: 那一格的內容 */
						: __( '「%1$s」是「%2$s」，請填 0 以上的整數，或 -1（不管理庫存）。', 'ys-mcp' ),
					$label,
					$cell
				);
			}
		}
		$out  = array_filter( $out, static fn( $x ): bool => null !== $x );
		$sale = [ 'errors' => [] ];
		self::check_sale( $out, (int) $v['line'], $sale );
		$errors = array_merge( $errors, $sale['errors'] );
		return $before === count( $errors ) ? $out : null;
	}

	/**
	 * 規格的價格、庫存、貨號（給人看）。
	 *
	 * @param array<string, mixed> $v 規格。
	 */
	public static function variant_text( array $v ): string {
		$bits = [ isset( $v['price'] ) ? sprintf( /* translators: %s: 金額 */ __( '售價 %s', 'ys-mcp' ), $v['price'] ) : __( '售價同商品', 'ys-mcp' ) ];
		if ( isset( $v['sale_price'] ) ) {
			$bits[] = sprintf( /* translators: %s: 金額（後面可能接期間） */ __( '特價 %s', 'ys-mcp' ), $v['sale_price'] . self::period( $v ) );
		}
		$bits[] = -1 === ( $v['stock_qty'] ?? -1 ) ? __( '庫存不管理（不限數量）', 'ys-mcp' ) : sprintf( /* translators: %s: 數量 */ __( '庫存 %s', 'ys-mcp' ), $v['stock_qty'] );
		if ( isset( $v['sku'] ) ) {
			$bits[] = sprintf( /* translators: %s: 貨號 */ __( '貨號 %s', 'ys-mcp' ), $v['sku'] );
		}
		return implode( __( '、', 'ys-mcp' ), $bits ) . self::extras( $v );
	}

	/**
	 * 特價期間（接在特價後面）；沒有期間回空字串。
	 *
	 * @param array<string, mixed> $v 規格。
	 */
	public static function period( array $v ): string {
		$from = (string) ( $v['sale_price_from'] ?? '' );
		$to   = (string) ( $v['sale_price_to'] ?? '' );
		if ( '' === $from . $to ) {
			return '';
		}
		if ( '' === $from ) {
			return sprintf( /* translators: %s: 結束日 */ __( '（現在 ～ %s）', 'ys-mcp' ), $to );
		}
		return '' === $to
			/* translators: %s: 開始日 */
			? sprintf( __( '（%s ～ 沒有結束日）', 'ys-mcp' ), $from )
			/* translators: 1: 開始日 2: 結束日 */
			: sprintf( __( '（%1$s ～ %2$s）', 'ys-mcp' ), $from, $to );
	}

	/**
	 * 重量、成本（接在庫存、貨號後面）；沒有就回空字串。
	 *
	 * @param array<string, mixed> $v 規格。
	 */
	public static function extras( array $v ): string {
		$out = '';
		$has = static fn( string $field ): bool => '' !== (string) ( $v[ $field ] ?? '' );
		if ( $has( 'weight' ) ) {
			$out .= sprintf( /* translators: %s: 重量；接在前一項後面 */ __( '、重量 %s', 'ys-mcp' ), YSCartFormOps::show( $v['weight'] ) );
		}
		if ( $has( 'cost_price' ) ) {
			$out .= sprintf( /* translators: %s: 成本；接在前一項後面 */ __( '、成本 %s', 'ys-mcp' ), YSCartFormOps::show( $v['cost_price'] ) );
		}
		return $out;
	}

	/**
	 * 顧客會不會用 0 元買到：看特價，沒有特價（YS CART 把特價 0 當成沒有）就看售價。沒有填售價的不能買，不算。
	 *
	 * @param mixed $price 售價。
	 * @param mixed $sale  特價。
	 */
	public static function free( $price, $sale ): bool {
		return '' !== (string) $price && (float) $price <= 0 && (float) $sale <= 0;
	}

	/**
	 * 記下這一件寫完會變成 0 元。
	 *
	 * @param array<string, mixed> $out   結果。
	 * @param string[]             $names 哪些規格；商品自己的是空字串。沒有就不記。
	 * @return array<string, mixed>
	 */
	public static function mark_free( array $out, array $names ): array {
		if ( [] !== $names ) {
			$out['marks']['free'] = true;
			$which                = implode( /* translators: 兩個引號中的名稱之間 */ __( '」「', 'ys-mcp' ), array_slice( $names, 0, 5 ) );
			if ( [ '' ] === array_values( $names ) ) {
				$out['notes'][] = __( '會變成 0 元，顧客不用付錢就能買。', 'ys-mcp' );
			} elseif ( count( $names ) > 5 ) {
				$out['notes'][] = sprintf( /* translators: 1: 前五個規格 2: 幾個 */ __( '規格「%1$s」等 %2$s 個會變成 0 元，顧客不用付錢就能買。', 'ys-mcp' ), $which, count( $names ) );
			} else {
				$out['notes'][] = sprintf( /* translators: %s: 規格名稱 */ __( '規格「%s」會變成 0 元，顧客不用付錢就能買。', 'ys-mcp' ), $which );
			}
		}
		return $out;
	}

	/**
	 * 特價不能比售價高，特價開始不能比特價結束晚。
	 *
	 * @param array<string, mixed> $row  要寫的。
	 * @param int                  $line 第幾行（商品是 0）。
	 * @param array<string, mixed> $out  （傳址）結果。
	 */
	private static function check_sale( array $row, int $line, array &$out ): void {
		if ( isset( $row['price'], $row['sale_price'] ) && (float) $row['sale_price'] > (float) $row['price'] ) {
			$out['errors'][] = 0 === $line
				/* translators: 1: 特價 2: 售價 */
				? sprintf( __( '特價 %1$s 比售價 %2$s 高。', 'ys-mcp' ), $row['sale_price'], $row['price'] )
				/* translators: 1: 行號 2: 特價 3: 售價 */
				: sprintf( __( '第 %1$s 行：特價 %2$s 比售價 %3$s 高。', 'ys-mcp' ), $line, $row['sale_price'], $row['price'] );
		}
		$late = YSCartSalePeriod::reversed( $row );
		if ( '' !== $late ) {
			$out['errors'][] = 0 === $line
				/* translators: %s: 特價開始比特價結束晚的說明 */
				? sprintf( __( '商品的%s。請把兩個日期改好再匯入一次。', 'ys-mcp' ), $late )
				/* translators: 1: 行號 2: 特價開始比特價結束晚的說明 */
				: sprintf( __( '第 %1$s 行的%2$s。請把兩個日期改好再匯入一次。', 'ys-mcp' ), $line, $late );
		}
	}
}
