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

	/** 沒有填庫存、或填 -1 的說明。 */
	private const NO_STOCK = '不管理（不限數量）';

	private YSCartImportValue $value;

	/** @param YSCartImportValue $value 格子的內容怎麼看。 */
	public function __construct( YSCartImportValue $value ) {
		$this->value = $value;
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
			$out['errors'][] = '沒有貨號，沒辦法新增：新增的商品一定要有貨號，重新匯入時才對得到、不會多建一件。';
		} elseif ( YSCartImportDiff::sheet_made( $cells['sku'] ) ) {
			$out['errors'][] = "「貨號」是「{$cells['sku']}」，看起來被試算表改過。請把那一欄設成文字格式再填一次。";
		}
		if ( ! isset( $cells['title'] ) ) {
			$out['errors'][] = null === $item['child'] ? '新增商品要有名稱。' : "找不到父商品「{$item['sku']}」：網站上沒有，檔案裡也沒有它自己的列或名稱。請確認父商品的貨號，或加一列父商品。";
		}
		foreach ( array_keys( $item['child']['mixed'] ?? [] ) as $field ) {
			$out['errors'][] = '每個規格的「' . YSCartImportColumns::PRODUCT[ $field ][1] . '」填得不一樣，不知道商品要用哪一個。請加一列父商品自己的資料，或把每個規格填成一樣的。';
		}
		if ( ! in_array( $type, [ 'simple', 'variable' ], true ) ) {
			$out['errors'][] = '「類型」是「' . $cells['type'] . '」：匯入只能新增一般商品和多規格商品，其他類型請到後台建立。';
		} elseif ( ( 'variable' === $type ) !== ( [] !== $item['variants'] ) ) {
			$out['errors'][] = 'variable' === $type ? '多規格商品要有規格。請一個規格一列，填每個屬性的值。' : '「類型」是一般商品，檔案裡卻有規格。';
		}
		if ( ! in_array( $status, [ 'publish', 'draft' ], true ) ) {
			$out['errors'][] = '「狀態」是「' . $cells['status'] . '」：新增的商品只能是「已發佈」或「草稿」。';
		}
		$row = $this->fields( $cells, $item, $out );
		if ( 'variable' === $type ) {
			if ( isset( $row['stock_qty'] ) ) {
				unset( $row['stock_qty'] );
				$out['notes'][] = '有規格的商品，庫存看各規格；商品那一列的庫存沒有匯入。';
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
			$out['notes'][]           = '沒有售價，先存成草稿。補上售價之後再上架。';
		}
		$out['row']       = [ 'type' => $type ] + $row + [ 'status' => $status ];
		$out['publish']   = 'publish' === $status;
		$out['changes'][] = '新增' . ( 'variable' === $type ? '多規格商品（' . count( $row['variants'] ) . ' 個規格）' : '一般商品' ) . '，' . ( $out['publish'] ? '建立後上架' : '存成草稿' );
		foreach ( YSCartImportColumns::PRODUCT as $field => $spec ) {
			$form = YSCartImportDiff::FORM_FIELDS[ $field ] ?? '';
			$v    = '' === $form ? ( $row[ $field ] ?? null ) : ( $row['fields'][ $form ] ?? null );
			if ( null !== $v ) {
				$out['changes'][] = $spec[1] . '：' . $this->value->show( $spec[0], 'stock_qty' === $field && -1 === $v ? self::NO_STOCK : $v );
			}
		}
		if ( 'simple' === $type && ! isset( $row['stock_qty'] ) ) {
			$out['changes'][] = '庫存：' . self::NO_STOCK;
		}
		$free = [];
		foreach ( $row['variants'] ?? [] as $v ) {
			$name             = implode( ' / ', $v['attributes'] );
			$out['changes'][] = "規格：{$name}（" . self::variant_text( $v ) . '）';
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
			try {
				$v = $this->value->make( $field, $spec[0], $cells[ $field ], $spec[1], $spec[3] ?? 0 );
				foreach ( $item['more'][ $field ] ?? [] as [ $line, $other ] ) {
					if ( $v !== $this->value->make( $field, $spec[0], $other, $spec[1], $spec[3] ?? 0 ) ) {
						$out['errors'][] = "「{$spec[1]}」第 {$item['line']} 行是「{$cells[ $field ]}」、第 {$line} 行是「{$other}」，同一件商品要填一樣的。";
						break;
					}
				}
			} catch ( YSCartImportProblem $e ) {
				$out['errors'][] = $e->text;
				continue;
			}
			if ( 'slug' === $field && YSCartImportDiff::sheet_made( $cells[ $field ] ) ) {
				$out['errors'][] = "「{$spec[1]}」是「{$cells[ $field ]}」，看起來被試算表改過。請把那一欄設成文字格式再填一次。";
			}
			if ( 'stock_qty' === $field && ( $v < -1 || $v > YSCartProductTools::STOCK_QUANTITY_MAX ) ) {
				$out['errors'][] = "「{$spec[1]}」是「{$cells[ $field ]}」：請填 0 以上的整數，或 -1（不管理庫存）。";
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
		self::check_sale( $row, '', $out );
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
				$out['errors'][] = "第 {$v['line']} 行：" . ( [] === $names ? '沒有屬性（例如顏色、尺寸），沒辦法新增規格。請用 format: custom，並把屬性的欄對到 attribute.屬性名稱。' : '少了屬性「' . implode( '、', $lost ) . '」的值。' );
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
				$out['errors'][] = isset( $used[ $key ] ) ? "第 {$used[ $key ]} 行和第 {$v['line']} 行是同一個規格「" . implode( ' / ', $new['attributes'] ) . '」。' : "第 {$skus[ $sku ]} 行和第 {$v['line']} 行的規格貨號一樣（{$new['sku']}）。";
			}
			if ( ! isset( $new['price'] ) && ! isset( $row['price'] ) ) {
				$out['errors'][] = "第 {$v['line']} 行：沒有售價。請填這個規格的售價，或填商品的售價。";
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
				$out['errors'][] = "屬性「{$name}」有 " . count( $values[ $name ] ) . ' 個值，最多 ' . self::MAX_VALUES . ' 個。';
			}
		}
		if ( count( $item['variants'] ) > self::MAX_VARIANTS ) {
			$out['errors'][] = '一件商品最多 ' . self::MAX_VARIANTS . ' 個規格，檔案裡有 ' . count( $item['variants'] ) . ' 個。';
		}
		if ( count( $names ) > self::MAX_ATTRIBUTES ) {
			$out['errors'][] = '一件商品最多 ' . self::MAX_ATTRIBUTES . ' 種屬性，檔案裡有 ' . count( $names ) . ' 種。';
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
				$errors[] = "第 {$v['line']} 行：「{$name}」是「{$one}」，看起來被試算表改過。請把那一欄設成文字格式再填一次。";
			} elseif ( YSCartImportCell::sheet_date( $one ) ) {
				$notes[ "date{$name}{$one}" ] = "第 {$v['line']} 行：「{$name}」會寫成「{$one}」。如果原本填的是 10-12 這種寫法，是試算表把它變成日期了，請把那一欄設成文字格式再填一次。";
			} elseif ( false !== strpos( $one, ',' ) || mb_strlen( $one ) > 100 ) {
				$errors[] = "第 {$v['line']} 行：「{$name}」是「" . mb_substr( $one, 0, 60 ) . '」，屬性的值不能有逗號，也不能超過 100 個字。';
			}
		}
		$out = [ 'attributes' => $v['attrs'] ];
		foreach ( array_diff_key( YSCartImportColumns::VARIANT, [ 'label' => 1, 'is_active' => 1 ] ) as $field => $spec ) {
			$cell = $v['cells'][ $field ] ?? '';
			if ( '' === $cell ) {
				continue;
			}
			$label = "第 {$v['line']} 行的{$spec[1]}";
			try {
				$out[ $field ] = $value->make( $field, $spec[0], $cell, $label, $spec[3] ?? 0 );
			} catch ( YSCartImportProblem $e ) {
				$errors[] = $e->text;
				continue;
			}
			if ( ( 'sku' === $field && YSCartImportDiff::sheet_made( $cell ) ) || ( 'stock_qty' === $field && ( $out[ $field ] < -1 || $out[ $field ] > YSCartProductTools::STOCK_QUANTITY_MAX ) ) ) {
				$errors[] = "「{$label}」是「{$cell}」，" . ( 'sku' === $field ? '看起來被試算表改過。請把那一欄設成文字格式再填一次。' : '請填 0 以上的整數，或 -1（不管理庫存）。' );
			}
		}
		$out  = array_filter( $out, static fn( $x ): bool => null !== $x );
		$sale = [ 'errors' => [] ];
		self::check_sale( $out, "第 {$v['line']} 行", $sale );
		$errors = array_merge( $errors, $sale['errors'] );
		return $before === count( $errors ) ? $out : null;
	}

	/**
	 * 規格的價格、庫存、貨號（給人看）。
	 *
	 * @param array<string, mixed> $v 規格。
	 */
	public static function variant_text( array $v ): string {
		$bits = [ isset( $v['price'] ) ? '售價 ' . $v['price'] : '售價同商品' ];
		if ( isset( $v['sale_price'] ) ) {
			$bits[] = '特價 ' . $v['sale_price'] . self::period( $v );
		}
		$bits[] = '庫存' . ( -1 === ( $v['stock_qty'] ?? -1 ) ? self::NO_STOCK : ' ' . $v['stock_qty'] );
		if ( isset( $v['sku'] ) ) {
			$bits[] = '貨號 ' . $v['sku'];
		}
		return implode( '、', $bits ) . self::extras( $v );
	}

	/**
	 * 特價期間（接在特價後面）；沒有期間回空字串。
	 *
	 * @param array<string, mixed> $v 規格。
	 */
	public static function period( array $v ): string {
		$from = (string) ( $v['sale_price_from'] ?? '' );
		$to   = (string) ( $v['sale_price_to'] ?? '' );
		return '' === $from . $to ? '' : '（' . ( '' === $from ? '現在' : $from ) . ' ～ ' . ( '' === $to ? '沒有結束日' : $to ) . '）';
	}

	/**
	 * 重量、成本（接在庫存、貨號後面）；沒有就回空字串。
	 *
	 * @param array<string, mixed> $v 規格。
	 */
	public static function extras( array $v ): string {
		$out = '';
		foreach ( [ 'weight' => '重量', 'cost_price' => '成本' ] as $field => $label ) {
			$out .= '' === (string) ( $v[ $field ] ?? '' ) ? '' : "、{$label} " . YSCartFormOps::show( $v[ $field ] );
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
			$out['notes'][]       = ( [ '' ] === array_values( $names ) ? '' : '規格「' . implode( '」「', array_slice( $names, 0, 5 ) ) . '」' . ( count( $names ) > 5 ? '等 ' . count( $names ) . ' 個' : '' ) ) . '會變成 0 元，顧客不用付錢就能買。';
		}
		return $out;
	}

	/**
	 * 特價不能比售價高，特價開始不能比特價結束晚。
	 *
	 * @param array<string, mixed> $row  要寫的。
	 * @param string               $name 第幾行（商品是空字串）。
	 * @param array<string, mixed> $out  （傳址）結果。
	 */
	private static function check_sale( array $row, string $name, array &$out ): void {
		if ( isset( $row['price'], $row['sale_price'] ) && (float) $row['sale_price'] > (float) $row['price'] ) {
			$out['errors'][] = ( '' === $name ? '' : "{$name}：" ) . "特價 {$row['sale_price']} 比售價 {$row['price']} 高。";
		}
		$late = YSCartSalePeriod::reversed( $row );
		if ( '' !== $late ) {
			$out['errors'][] = ( '' === $name ? '商品' : $name ) . "的{$late}。請把兩個日期改好再匯入一次。";
		}
	}
}
