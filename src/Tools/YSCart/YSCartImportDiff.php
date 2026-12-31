<?php
/**
 * YS CART 檔案匯入：檔案裡的一件商品跟網站上的比，只留下不一樣的格子（純函式，不讀資料庫）。
 *
 * 結果（每一件）：
 * - row：yscart-products-import 的列格式，只有要改的格子；空陣列＝沒有要改的。
 * - was：每個要改的格子現在網站上的內容；背景寫入之前再讀一次比，不一樣就不寫（now()）。
 * - changes：改前 → 改後（給人看）；errors：不合格的原因；notes：要讓店家知道、但不影響匯入的事。
 * - price：會改價格；publish：會上架；skip：整件不處理的原因（在垃圾桶裡）。
 * - marks：核准單要另外列出來的（YSCartImportFileTools::mark_texts()）。
 *
 * 規則照 YS CART 3.0.6 自己的匯入（YSProductImportUpdater）：
 * - 貨號、代碼、名稱是網站原值被試算表改過的寫法（10-12 變成 10月12日、00123 變成 123）→ 保留原值，其他格照寫。
 *   看起來被試算表改過、又不是原值的寫法 → 這一件不寫，請店家確認。
 * - 庫存跟「匯出時的庫存」一樣＝沒有改過，不寫（匯出之後賣掉的不會被蓋回去）。匯出檔沒有「匯出時的庫存」這一欄（YS CART 3.0.5.1）＝
 *   分不出是店家改的還是賣掉的，預設不寫。
 * - 多規格、訂閱、組合商品不是用商品這一層的售價在賣：有改也不寫，說明原因。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Import\YSImportCell;

defined( 'ABSPATH' ) || exit;

final class YSCartImportDiff {

	/** 空的結果。 */
	public const RESULT = [
		'row'     => [],
		'was'     => [],
		'changes' => [],
		'errors'  => [],
		'notes'   => [],
		'price'   => false,
		'publish' => false,
		'skip'    => '',
		'marks'   => [],
	];

	/** 會改到顧客付多少錢的欄位。 */
	public const PRICES = [ 'price', 'sale_price', 'sale_price_from', 'sale_price_to' ];

	/** 走 yscart-products-import 的 fields 的欄位 => 表單欄位名。 */
	public const FORM_FIELDS = [
		'length'            => 'length',
		'width'             => 'width',
		'height'            => 'height',
		'og_image_url'      => 'og_image_url',
		'robots_directives' => 'robots_directives[]',
	];

	/** 不經過商品表單寫的（其他的都要存一次表單）。 */
	private const OFF_FORM = [ 'product_id', 'price', 'sale_price', 'sale_price_from', 'sale_price_to', 'stock', 'status' ];

	private YSCartImportValue $value;

	/** @var string[] 這些庫存不寫：product（商品的）、variant（規格的）。 */
	private array $keep_stock;

	/** @var array<string, mixed> 這一件的結果。 */
	private array $out = self::RESULT;

	/**
	 * 建構。
	 *
	 * @param YSCartImportValue $value      格子的內容怎麼看。
	 * @param string[]          $keep_stock 庫存跟網站不同也不寫的：product、variant（檔案沒有「匯出時的庫存」）。
	 */
	public function __construct( YSCartImportValue $value, array $keep_stock = [] ) {
		$this->value      = $value;
		$this->keep_stock = $keep_stock;
	}

	/**
	 * 比一件。
	 *
	 * @param array<string, mixed> $item    檔案裡的（YSCartImportSheet）。
	 * @param array<string, mixed> $product 網站上的（YSCartImportSite::products()）。
	 * @return array<string, mixed>
	 */
	public function update( array $item, array $product ): array {
		$this->out = self::RESULT;
		if ( 'trash' === $product['status'] ) {
			$this->out['skip'] = '這件商品在垃圾桶裡，沒有匯入。要用的話請先到後台還原。';
			return $this->out;
		}
		if ( 'id' === $item['by'] && ! $this->looks_same( $item, $product ) ) {
			$this->out['errors'][] = sprintf( /* translators: 1: 商品 ID 2: 商品名稱；match_by 是參數名 */ __( '檔案裡的名稱、代碼、貨號跟網站上的商品 #%1$s「%2$s」都不同，可能是別的網站的檔案，沒有匯入。是別的網站匯出的檔案請改用 match_by: sku；真的是同一件商品，請分兩次改，不要一次全改。', 'ys-mcp' ), $product['id'], $product['now']['title'] );
			return $this->out;
		}
		$managed = in_array( $product['type'], [ 'variable', 'subscription' ], true );
		if ( ! $managed && [] !== $item['variants'] ) {
			$this->out['errors'][] = sprintf( /* translators: %s: 商品 ID */ __( '網站上的商品 #%s 沒有規格，檔案裡卻有規格。一般商品不能用匯入改成多規格，請到後台修改。', 'ys-mcp' ), $product['id'] );
			return $this->out;
		}
		if ( ! $managed && 'kit' !== $product['type'] ) {
			$item = $this->sale( $item, $product['now']['price'] );
		}
		foreach ( YSCartImportColumns::PRODUCT as $field => $spec ) {
			if ( isset( $item['cells'][ $field ] ) ) {
				$spec[1] = YSCartImportColumns::product_name( $field ); // 1.8.0：目前畫面的語言。
				$this->product_field( $field, $spec, $item, $product, $managed );
			}
		}
		$this->variants( $item, $product );
		$this->check_sale( $this->out['row'], $product['now'], null );
		if ( [] !== $this->out['row'] ) {
			$this->out        = YSCartImportNew::mark_free( $this->out, $this->freed( $product ) );
			$this->out['row'] = [ 'product_id' => $product['id'] ] + $this->out['row'];
			$form             = [] !== array_diff_key( $this->out['row'], array_flip( self::OFF_FORM ) );
			if ( $form && $this->has_hours( $product ) ) {
				$this->out['notes'][] = __( '這件商品的特價期間有設定到幾點，存檔後會變成整天（YS CART 的商品表單只存日期）。', 'ys-mcp' );
			}
			if ( $form && ! isset( $this->out['row']['status'] ) && ! YSCartProductForm::has_status( $product['status'] ) ) {
				$this->out['errors'][] = sprintf( /* translators: %s: 狀態不能存的說明（完整的一句） */ __( '這件商品的%s請把檔案裡這件商品的「狀態」填成「草稿」或「已發佈」（自己的表格填在商品那一列，不是規格列），或先用 yscart-product-status-update 改狀態，再匯入一次。', 'ys-mcp' ), YSCartProductForm::status_text( $product['status'] ) );
			}
		}
		return $this->out;
	}

	/**
	 * 某個格子現在網站上的內容（跟 was 比；太長的只留摘要）。
	 *
	 * @param array<string, mixed>|null $product 網站上的商品（YSCartImportSite::products()）；沒有了給 null。
	 * @param string                    $path    was 的鍵：欄位、v<規格 ID>.欄位，或「+」接新規格的屬性（JSON）＝網站上現在有沒有這個規格。
	 */
	public static function now( ?array $product, string $path ): ?string {
		if ( '+' === $path[0] ) {
			$want = self::attributes( [ 'attributes' => substr( $path, 1 ) ] );
			foreach ( $product['variants'] ?? [] as $id => $variant ) {
				$have = self::attributes( $variant );
				if ( count( $have ) === count( $want ) && [] === array_diff_assoc( $want, $have ) ) {
					return "#{$id}「{$variant['label']}」";
				}
			}
			return null;
		}
		$part = explode( '.', $path, 2 );
		$now  = isset( $part[1] ) ? ( $product['variants'][ (int) substr( $part[0], 1 ) ][ $part[1] ] ?? null ) : ( $product['now'][ $path ] ?? null );
		return null !== $now && strlen( $now ) > 60 ? 'md5:' . md5( $now ) : $now;
	}

	/* ───────────── 商品 ───────────── */

	/**
	 * 商品的一個欄位。
	 *
	 * @param string                        $field   欄位。
	 * @param array{0:string,1:string,2:bool,3?:int} $spec 欄位的說明。
	 * @param array<string, mixed>          $item    檔案裡的。
	 * @param array<string, mixed>          $product 網站上的。
	 * @param bool                          $managed 售價與庫存在規格上。
	 */
	private function product_field( string $field, array $spec, array $item, array $product, bool $managed ): void {
		$now = $product['now'][ $field ];
		if ( 'sku' === $field && 'sku' === $item['by'] ) {
			return; // 用來對商品的貨號。
		}
		if ( 'stock_qty' === $field ) {
			foreach ( $item['more'][ $field ] ?? [] as [ $line, $other ] ) {
				if ( YSImportCell::int( $other ) !== YSImportCell::int( $item['cells'][ $field ] ) ) {
					$this->out['errors'][] = sprintf( /* translators: 1: 欄位名稱 2: 行號 3: 內容 4: 行號 5: 內容 */ __( '「%1$s」第 %2$s 行是「%3$s」、第 %4$s 行是「%5$s」，同一件商品要填一樣的。', 'ys-mcp' ), $spec[1], $item['line'], $item['cells'][ $field ], $line, $other );
					return;
				}
			}
			$want = $this->stock( $item['cells'], (int) $now, $spec[1], 'product' );
			if ( null === $want ) {
				return;
			}
			if ( $managed ) {
				$this->out['errors'][] = sprintf( /* translators: 1: 欄位名稱 2: 要改成多少 */ __( '「%1$s」改成 %2$s：有規格的商品，庫存在各規格上，請改「規格庫存」。', 'ys-mcp' ), $spec[1], $want );
				return;
			}
			$this->out['was']['stock_qty'] = self::now( $product, 'stock_qty' );
			$this->change( $spec[1], '-1' === $now ? __( '不管理', 'ys-mcp' ) : $now, -1 === $want ? __( '不管理', 'ys-mcp' ) : (string) $want );
			if ( -1 === $want ) {
				$this->out['row']['manage_stock'] = false;
			} elseif ( -1 === (int) $now ) {
				$this->out['row'] += [
					'manage_stock'  => true,
					'initial_stock' => $want,
				];
			} else {
				$this->out['row']['stock'][] = [
					'mode'           => 'set',
					'quantity'       => $want,
					'expected_stock' => (int) $now,
				];
			}
			return;
		}
		$got = $this->field( $field, $spec, array_merge( [ [ $item['line'], $item['cells'][ $field ] ] ], $item['more'][ $field ] ?? [] ), $now );
		if ( null === $got ) {
			return;
		}
		[ $want ] = $got;
		if ( ( $managed || 'kit' === $product['type'] ) && in_array( $field, self::PRICES, true ) ) {
			$this->out['notes']['unsold'] = 'kit' === $product['type'] ? __( '組合商品賣的是套組價，商品本身的售價沒有匯入。', 'ys-mcp' ) : __( '有規格的商品賣的是規格的售價，商品本身的售價沒有匯入；要改價請改規格那幾欄。', 'ys-mcp' );
			return;
		}
		if ( 'type' === $field ) {
			$this->out['errors'][] = sprintf( /* translators: %s: 類型 */ __( '「類型」改成 %s：商品類型不能用匯入修改，請到後台修改。', 'ys-mcp' ), YSCartImportCell::label( (string) $want ) );
			return;
		}
		if ( 'status' === $field ) {
			if ( ! in_array( $want, [ 'publish', 'draft' ], true ) ) {
				$this->out['errors'][] = 'trash' === $want ? __( '「狀態」是已刪除：匯入不會刪除商品，請到後台刪除。', 'ys-mcp' ) : sprintf( /* translators: %s: 狀態 */ __( '「狀態」改成%s：匯入只能改成「已發佈」或「草稿」，請到後台修改。', 'ys-mcp' ), YSCartImportCell::label( (string) $want ) );
				return;
			}
			$this->out['publish'] = 'publish' === $want;
		}
		$this->out['price']         = $this->out['price'] || in_array( $field, self::PRICES, true );
		$this->out['was'][ $field ] = self::now( $product, $field );
		$this->change( $spec[1], $this->value->show( $spec[0], $now ), $this->value->show( $spec[0], $want ) );
		if ( isset( self::FORM_FIELDS[ $field ] ) ) {
			$this->out['row']['fields'][ self::FORM_FIELDS[ $field ] ] = $want;
		} else {
			$this->out['row'][ $field ] = $want;
		}
	}

	/**
	 * 一個欄位要不要改：跟網站上一樣的不算；同一件商品的好幾列改成不同內容＝不合格。
	 *
	 * @param string                                 $field 欄位。
	 * @param array{0:string,1:string,2:bool,3?:int} $spec  欄位的說明。
	 * @param array<int, array{0:int, 1:string}>     $cells 每一列的內容（行號、內容）。
	 * @param string                                 $now   網站上的。
	 * @return array{0: mixed}|null 要改成的值；null＝不改。
	 */
	private function field( string $field, array $spec, array $cells, string $now ): ?array {
		[ $kind, $label, $clear ] = $spec;
		$want                     = null;
		$first                    = [];
		foreach ( $cells as [ $line, $cell ] ) {
			if ( $this->value->same( $kind, $cell, $now ) || ( '' === $cell && ! $clear ) ) {
				continue;
			}
			if ( in_array( $kind, [ 'code', 'slug' ], true ) ) {
				if ( '' !== $now && YSCartImportCell::sheet_form_of( $cell, $now ) ) {
					$this->out['notes'][ 'kept' . $label ] = sprintf( /* translators: 1: 欄位名稱 2: 檔案裡的 3: 網站上的 */ __( '「%1$s」檔案裡是「%2$s」，是試算表把「%3$s」改掉的寫法，保留網站上原本的。', 'ys-mcp' ), $label, $cell, rawurldecode( $now ) );
					continue;
				}
				if ( 'title' !== $field && self::sheet_made( $cell ) ) {
					$this->out['errors'][] = '' === $now
						/* translators: 1: 欄位名稱 2: 那一格的內容 */
						? sprintf( __( '「%1$s」是「%2$s」，看起來被試算表改過。請把那一欄設成文字格式再填一次。', 'ys-mcp' ), $label, $cell )
						/* translators: 1: 欄位名稱 2: 那一格的內容 3: 網站上的 */
						: sprintf( __( '「%1$s」是「%2$s」，看起來被試算表改過（網站上是「%3$s」）。請把那一欄設成文字格式再填一次。', 'ys-mcp' ), $label, $cell, rawurldecode( $now ) );
					continue;
				}
			}
			try {
				$value = $this->value->make( $field, $kind, $cell, $label, $spec[3] ?? 0 );
			} catch ( YSCartImportProblem $e ) {
				$this->out['errors'][] = $e->text;
				continue;
			}
			if ( '' === $now && in_array( $value, [ null, '', [] ], true ) ) {
				continue; // 特價 0 而網站上沒有特價之類的：一樣是沒有。
			}
			if ( null !== $want && $want[0] !== $value ) {
				$this->out['errors'][] = sprintf( /* translators: 1: 欄位名稱 2: 行號 3: 內容 4: 行號 5: 內容 */ __( '「%1$s」第 %2$s 行是「%3$s」、第 %4$s 行是「%5$s」，同一件商品要填一樣的。', 'ys-mcp' ), $label, $first[0], $first[1], $line, $cell );
				return null;
			}
			$first = $first ?: [ $line, $cell ];
			$want  = [ $value ];
		}
		return $want;
	}

	/**
	 * 庫存要改成多少；null＝不改。
	 *
	 * @param array<string, string> $cells 內容（stock_qty、stock_was＝匯出時的庫存）。
	 * @param int                   $now   網站上的（-1＝不管理庫存）。
	 * @param string                $label 欄位名稱。
	 * @param string                $where product 或 variant。
	 */
	private function stock( array $cells, int $now, string $label, string $where ): ?int {
		$cell = $cells['stock_qty'] ?? '';
		if ( '' === $cell ) {
			return null;
		}
		$want = YSImportCell::int( $cell );
		if ( null === $want || $want < -1 || $want > YSCartProductTools::STOCK_QUANTITY_MAX ) {
			$this->out['errors'][] = sprintf( /* translators: 1: 欄位名稱 2: 那一格的內容 */ __( '「%1$s」是「%2$s」：請填 0 以上的整數，或 -1（不管理庫存）。', 'ys-mcp' ), $label, $cell );
			return null;
		}
		$was = YSImportCell::int( $cells['stock_was'] ?? '' );
		if ( $want === $was || $want === $now ) {
			return null;
		}
		if ( in_array( $where, $this->keep_stock, true ) ) {
			$this->out['marks']['stock_kept'] = true;
			return null;
		}
		if ( null !== $was && $was !== $now ) {
			$this->out['notes'][] = sprintf( /* translators: 1: 欄位名稱 2: 匯出時 3: 現在 4: 檔案裡 */ __( '「%1$s」匯出時是 %2$s，現在是 %3$s（可能有人下單），會改成檔案裡的 %4$s。', 'ys-mcp' ), $label, $was, $now, $want );
		}
		return $want;
	}

	/* ───────────── 規格 ───────────── */

	/**
	 * 全部的規格。
	 *
	 * @param array<string, mixed> $item    檔案裡的。
	 * @param array<string, mixed> $product 網站上的。
	 */
	private function variants( array $item, array $product ): void {
		$used = [];
		foreach ( $item['variants'] as $row ) {
			$id = $this->find_variant( $row, $product );
			if ( null === $id ) {
				continue;
			}
			if ( 0 === $id ) {
				$this->add_variant( $row, $product );
				continue;
			}
			if ( isset( $used[ $id ] ) ) {
				$this->out['errors'][] = sprintf( /* translators: 1: 行號 2: 行號 3: 規格 ID 4: 規格名稱 */ __( '第 %1$s 行和第 %2$s 行是同一個規格（#%3$s「%4$s」），請只留一行。', 'ys-mcp' ), $used[ $id ], $row['line'], $id, $product['variants'][ $id ]['label'] );
				continue;
			}
			$used[ $id ] = $row['line'];
			$this->update_variant( $id, $row, $product );
		}
		$have = count( array_filter( $product['variants'], static fn( array $v ): bool => '1' === $v['is_active'] ) ) + count( $this->out['row']['variant_changes']['add'] ?? [] );
		if ( isset( $this->out['row']['variant_changes'] ) && $have > YSCartImportNew::MAX_VARIANTS ) {
			$this->out['errors'][] = sprintf( /* translators: 1: 幾個規格 2: 上限 */ __( '這件商品有 %1$s 個規格，超過 %2$s 個的不能用匯入改規格，請到後台修改。', 'ys-mcp' ), $have, YSCartImportNew::MAX_VARIANTS );
		}
	}

	/**
	 * 這一列是網站上的哪一個規格：規格 ID → 規格貨號 → 屬性值 → 規格標籤。
	 *
	 * @param array<string, mixed> $row     規格列。
	 * @param array<string, mixed> $product 網站上的。
	 * @return int|null 規格 ID；0＝網站上沒有，要新增；null＝對不出來（已經記原因）。
	 */
	private function find_variant( array $row, array $product ): ?int {
		$sku   = $row['cells']['sku'] ?? '';
		$label = $row['cells']['label'] ?? '';
		if ( $row['id'] > 0 ) {
			if ( isset( $product['variants'][ $row['id'] ] ) ) {
				return $row['id'];
			}
			$this->out['errors'][] = sprintf( /* translators: 1: 行號 2: 商品 ID 3: 規格 ID */ __( '第 %1$s 行：商品 #%2$s 沒有規格 #%3$s。', 'ys-mcp' ), $row['line'], $product['id'], $row['id'] );
			return null;
		}
		$by_sku = [];
		$by_map = [];
		$by_tag = [];
		foreach ( $product['variants'] as $id => $v ) {
			if ( '' !== $sku && mb_strtolower( $v['sku'] ) === mb_strtolower( $sku ) ) {
				$by_sku[] = $id;
			}
			if ( [] !== $row['attrs'] && [] === array_diff_assoc( $row['attrs'], self::attributes( $v ) ) ) {
				$by_map[] = $id;
			}
			if ( '' !== $label && $v['label'] === $label ) {
				$by_tag[] = $id;
			}
		}
		$ways = [
			/* translators: %s: 貨號 */
			[ __( '貨號「%s」', 'ys-mcp' ), $sku, $by_sku ],
			/* translators: %s: 屬性的值 */
			[ __( '屬性「%s」', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $row['attrs'] ), $by_map ],
			/* translators: %s: 規格標籤 */
			[ __( '規格標籤「%s」', 'ys-mcp' ), $label, $by_tag ],
		];
		foreach ( $ways as [ $how, $what, $ids ] ) {
			if ( count( $ids ) > 1 ) {
				$this->out['errors'][] = sprintf( /* translators: 1: 行號 2: 用什麼對的 3: 幾個 4: 規格 ID 清單 */ __( '第 %1$s 行：%2$s在網站上對到 %3$s 個規格（#%4$s），請改用規格 ID。', 'ys-mcp' ), $row['line'], sprintf( $how, $what ), count( $ids ), implode( __( '、', 'ys-mcp' ) . '#', $ids ) );
				return null;
			}
			if ( 1 === count( $ids ) ) {
				if ( [] !== $row['attrs'] && ! in_array( $ids[0], $by_map, true ) ) {
					$this->out['errors'][] = sprintf( /* translators: 1: 行號 2: 用什麼對的 3: 網站上的規格 4: 檔案裡的屬性 */ __( '第 %1$s 行：%2$s在網站上是「%3$s」，跟檔案裡的「%4$s」不同。規格的屬性不能用匯入修改，請到後台修改。', 'ys-mcp' ), $row['line'], sprintf( $how, $what ), $product['variants'][ $ids[0] ]['label'], implode( __( '、', 'ys-mcp' ), $row['attrs'] ) );
					return null;
				}
				return $ids[0];
			}
		}
		if ( [] !== $row['attrs'] ) {
			return 0;
		}
		$this->out['errors'][] = '' !== $sku
			/* translators: 1: 行號 2: 貨號 */
			? sprintf( __( '第 %1$s 行：看不出是網站上的哪一個規格（沒有貨號是「%2$s」的規格）。這種檔案不能新增規格；要新增請用 format: custom，並填每個屬性的值。', 'ys-mcp' ), $row['line'], $sku )
			/* translators: %s: 行號 */
			: sprintf( __( '第 %s 行：看不出是網站上的哪一個規格（沒有規格 ID、規格貨號，也沒有屬性）。這種檔案不能新增規格；要新增請用 format: custom，並填每個屬性的值。', 'ys-mcp' ), $row['line'] );
		return null;
	}

	/**
	 * 改一個規格。
	 *
	 * @param int                  $id      規格 ID。
	 * @param array<string, mixed> $row     規格列。
	 * @param array<string, mixed> $product 網站上的。
	 */
	private function update_variant( int $id, array $row, array $product ): void {
		$now    = $product['variants'][ $id ];
		$row    = $this->sale( $row, $now['price'] );
		$label  = $now['label'];
		$before = count( $this->out['errors'] );
		$set    = [];
		$qty    = YSCartImportColumns::of_variant( $label, 'stock_qty' );
		$stock  = $this->stock( $row['cells'], (int) $now['stock_qty'], $qty, 'variant' );
		foreach ( YSCartImportColumns::VARIANT as $field => $spec ) {
			if ( 'stock_qty' === $field || ! isset( $row['cells'][ $field ] ) ) {
				continue;
			}
			$spec[1] = YSCartImportColumns::of_variant( $label, $field );
			$got     = $this->field( $field, $spec, [ [ $row['line'], $row['cells'][ $field ] ] ], $now[ $field ] );
			if ( null === $got ) {
				continue;
			}
			if ( 'label' === $field || 'is_active' === $field ) {
				$this->out['errors'][] = sprintf(
					'label' === $field
						/* translators: 1: 欄位名稱 2: 要改成什麼 */
						? __( '「%1$s」改成%2$s：規格的名稱不能用匯入修改，請到後台修改。', 'ys-mcp' )
						/* translators: 1: 欄位名稱 2: 要改成什麼 */
						: __( '「%1$s」改成%2$s：規格要不要啟用不能用匯入修改，請到後台修改。', 'ys-mcp' ),
					$spec[1],
					$this->value->show( $spec[0], $got[0] )
				);
				continue;
			}
			$set[ $field ] = $got[0];
			$this->out['was'][ "v{$id}.{$field}" ] = self::now( $product, "v{$id}.{$field}" );
			$this->change( $spec[1], $this->value->show( $spec[0], $now[ $field ] ), $this->value->show( $spec[0], $got[0] ) );
		}
		if ( ( [] !== $set || null !== $stock ) && '1' !== $now['is_active'] ) {
			$this->out['errors'][] = sprintf( /* translators: %s: 規格名稱 */ __( '規格『%s』在網站上是停用的，不能用匯入修改，請到後台修改。', 'ys-mcp' ), $label );
		}
		if ( [] !== $set && 'variable' !== $product['type'] ) {
			$this->out['errors'][] = sprintf( /* translators: %s: 規格名稱 */ __( '規格『%s』：訂閱商品的規格除了庫存以外不能用匯入修改，請到後台修改。', 'ys-mcp' ), $label );
		}
		if ( null !== $stock && ( -1 === $stock || '-1' === $now['stock_qty'] ) ) {
			$this->out['errors'][] = sprintf(
				-1 === $stock
					/* translators: %s: 欄位名稱 */
					? __( '「%s」改成不管理庫存：規格要不要管理庫存不能用匯入修改，請到後台修改。', 'ys-mcp' )
					/* translators: %s: 欄位名稱 */
					: __( '「%s」現在是不管理庫存（-1）：規格要不要管理庫存不能用匯入修改，請到後台修改。', 'ys-mcp' ),
				$qty
			);
		}
		if ( $before !== count( $this->out['errors'] ) ) {
			return;
		}
		if ( null !== $stock ) {
			$this->out['was'][ "v{$id}.stock_qty" ] = $now['stock_qty'];
			$this->change( $qty, $now['stock_qty'], (string) $stock );
			$this->out['row']['stock'][] = [
				'variant_id'     => $id,
				'mode'           => 'set',
				'quantity'       => $stock,
				'expected_stock' => (int) $now['stock_qty'],
			];
		}
		if ( [] !== $set ) {
			$this->check_sale( $set, $now, $label );
			$this->out['price'] = $this->out['price'] || [] !== array_intersect( self::PRICES, array_keys( $set ) );
			$this->out['row']['variant_changes']['update'][] = [ 'variant_id' => $id ] + $set + [ 'expected_price' => $now['price'] ];
		}
	}

	/**
	 * 新增一個規格（只有自己的表格、而且每個屬性都有填）。
	 *
	 * @param array<string, mixed> $row     規格列。
	 * @param array<string, mixed> $product 網站上的。
	 */
	private function add_variant( array $row, array $product ): void {
		$name  = implode( ' / ', $row['attrs'] );
		$names = array_keys( [] === $product['variants'] ? $row['attrs'] : self::attributes( reset( $product['variants'] ) ) );
		if ( 'variable' !== $product['type'] || [] !== array_merge( array_diff( $names, array_keys( $row['attrs'] ) ), array_diff( array_keys( $row['attrs'] ), $names ) ) ) {
			$this->out['errors'][] = 'variable' !== $product['type']
				/* translators: 1: 行號 2: 規格名稱 */
				? sprintf( __( '第 %1$s 行：網站上沒有規格「%2$s」，訂閱商品不能用匯入新增規格。', 'ys-mcp' ), $row['line'], $name )
				/* translators: 1: 行號 2: 規格名稱 3: 屬性名稱 */
				: sprintf( __( '第 %1$s 行：網站上沒有規格「%2$s」，新增規格要填齊這件商品的每個屬性（%3$s）。', 'ys-mcp' ), $row['line'], $name, implode( __( '、', 'ys-mcp' ), $names ) );
			return;
		}
		foreach ( $row['attrs'] as $attr => $cell ) {
			foreach ( array_unique( array_column( array_map( [ self::class, 'attributes' ], $product['variants'] ), $attr ) ) as $have ) {
				if ( YSCartImportCell::sheet_form_of( $cell, $have ) ) {
					$this->out['errors'][] = sprintf( /* translators: 1: 行號 2: 屬性名稱 3: 檔案裡的 4: 網站上的 */ __( '第 %1$s 行：「%2$s」是「%3$s」，是試算表把「%4$s」改掉的寫法。請把那一欄設成文字格式再填一次。', 'ys-mcp' ), $row['line'], $attr, $cell, $have );
					return;
				}
			}
		}
		$new = YSCartImportNew::variant( $this->value, $this->sale( $row, $product['now']['price'] ), $this->out['errors'], $this->out['notes'] );
		if ( null !== $new ) {
			$path = '+' . wp_json_encode( $row['attrs'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( array_key_exists( $path, $this->out['was'] ) ) {
				$this->out['errors'][] = sprintf( /* translators: 1: 行號 2: 規格名稱 */ __( '第 %1$s 行：新規格「%2$s」在檔案裡有兩行，請只留一行。', 'ys-mcp' ), $row['line'], $name );
				return;
			}
			$this->out['was'][ $path ] = null; // 現在還沒有這個規格。
			$this->out['row']['variant_changes']['add'][] = $new;
			$this->change( __( '新增規格', 'ys-mcp' ), '', sprintf( __( '%1$s（%2$s）', 'ys-mcp' ), $name, YSCartImportNew::variant_text( $new ) ) );
		}
	}

	/* ───────────── 小工具 ───────────── */

	/**
	 * 特價填跟售價一樣的，當成沒有特價（YSCartImportValue::sale()），並記下來。
	 *
	 * @param array<string, mixed> $one   商品或規格列。
	 * @param string               $price 檔案沒有填售價時拿來比的。
	 * @return array<string, mixed>
	 */
	private function sale( array $one, string $price ): array {
		$one                = $this->value->sale( $one, $price );
		$this->out['marks'] = $one['same_sale'] ? [ 'same_sale' => true ] + $this->out['marks'] : $this->out['marks'];
		return $one;
	}

	/**
	 * 規格的屬性 => 值。
	 *
	 * @param array<string, string> $variant 網站上的規格。
	 * @return array<string, string>
	 */
	private static function attributes( array $variant ): array {
		$map = json_decode( $variant['attributes'], true );
		$out = [];
		foreach ( array_filter( is_array( $map ) ? $map : [], 'is_scalar' ) as $name => $value ) {
			$out[ trim( (string) $name ) ] = trim( (string) $value );
		}
		return $out;
	}

	/**
	 * 這次寫入才變成 0 元的：商品自己（空字串），或哪幾個規格。
	 *
	 * @param array<string, mixed> $product 網站上的。
	 * @return string[]
	 */
	private function freed( array $product ): array {
		$turns = static function ( array $set, array $now ): bool {
			$after = $set + $now;
			return YSCartImportNew::free( $after['price'], $after['sale_price'] ) && ! YSCartImportNew::free( $now['price'], $now['sale_price'] );
		};
		if ( [] !== array_intersect_key( $this->out['row'], array_flip( self::PRICES ) ) && $turns( $this->out['row'], $product['now'] ) ) {
			return [ '' ];
		}
		$out = [];
		foreach ( $this->out['row']['variant_changes']['update'] ?? [] as $v ) {
			$now = $product['variants'][ $v['variant_id'] ];
			if ( $turns( $v, [ 'price' => '' === $now['price'] ? '0' : $now['price'] ] + $now ) ) { // 規格沒有售價，YS CART 就是算 0 元。
				$out[] = $now['label'];
			}
		}
		foreach ( $this->out['row']['variant_changes']['add'] ?? [] as $v ) {
			if ( YSCartImportNew::free( $v['price'] ?? $product['now']['price'], $v['sale_price'] ?? null ) ) {
				$out[] = implode( ' / ', $v['attributes'] );
			}
		}
		return $out;
	}

	/**
	 * 商品或啟用中的規格，特價期間有沒有設定到幾點（後台的商品表單只有日期，存一次就變成 00:00 到 23:59）。這次就把特價清掉、或改了日期的不算。
	 *
	 * @param array<string, mixed> $product 網站上的。
	 */
	private function has_hours( array $product ): bool {
		$set = [ 0 => $this->out['row'] ] + array_column( $this->out['row']['variant_changes']['update'] ?? [], null, 'variant_id' );
		foreach ( [ 0 => $product['now'] ] + array_filter( $product['variants'], static fn( array $v ): bool => '1' === $v['is_active'] ) as $id => $now ) {
			$one = ( $set[ $id ] ?? [] ) + $now; // 改了日期的是「2027-02-01」，沒有幾點。
			if ( null !== $one['sale_price'] && ( ! in_array( YSImportCell::time( (string) $one['sale_price_from'] ), [ '', '00:00' ], true ) || ! in_array( YSImportCell::time( (string) $one['sale_price_to'] ), [ '', '23:59' ], true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 檔案跟網站上的是不是同一件商品：兩個網站的商品 ID 會相同但不是同一件，名稱、代碼、貨號給了兩個以上時至少要有一個對得上。
	 *
	 * @param array<string, mixed> $item    檔案裡的。
	 * @param array<string, mixed> $product 網站上的。
	 */
	private function looks_same( array $item, array $product ): bool {
		$given = 0;
		foreach ( [ 'title', 'slug', 'sku' ] as $field ) {
			$cell = $item['cells'][ $field ] ?? '';
			if ( '' === $cell ) {
				continue;
			}
			++$given;
			$now = $product['now'][ $field ];
			if ( YSCartImportCell::same( 'slug' === $field ? 'slug' : 'code', $cell, $now ) || YSCartImportCell::sheet_form_of( $cell, $now ) ) {
				return true;
			}
		}
		foreach ( $item['variants'] as $row ) {
			if ( '' !== ( $row['cells']['sku'] ?? '' ) && in_array( mb_strtolower( $row['cells']['sku'] ), array_map( 'mb_strtolower', array_column( $product['variants'], 'sku' ) ), true ) ) {
				return true;
			}
		}
		return $given < 2;
	}

	/**
	 * 貨號、代碼看起來是不是試算表改過的。
	 *
	 * @param string $cell 內容。
	 */
	public static function sheet_made( string $cell ): bool {
		return YSCartImportCell::sheet_date( $cell ) || YSCartImportCell::sheet_number( $cell );
	}

	/**
	 * 特價不能比售價高，特價開始不能比特價結束晚。
	 *
	 * @param array<string, mixed>  $set  要改的。
	 * @param array<string, string> $now  網站上的。
	 * @param string|null           $variant 哪一個規格（商品是 null）。
	 */
	private function check_sale( array $set, array $now, ?string $variant ): void {
		$late = YSCartSalePeriod::reversed( $set, $now );
		if ( '' !== $late ) {
			$this->out['errors'][] = null === $variant
				/* translators: %s: 特價開始比特價結束晚的說明 */
				? sprintf( __( '商品的%s。請把兩個日期改好再匯入一次。', 'ys-mcp' ), $late )
				/* translators: 1: 規格名稱 2: 特價開始比特價結束晚的說明 */
				: sprintf( __( '規格『%1$s』的%2$s。請把兩個日期改好再匯入一次。', 'ys-mcp' ), $variant, $late );
		}
		if ( [] === array_intersect_key( $set, [ 'price' => 1, 'sale_price' => 1 ] ) ) {
			return;
		}
		$price = (string) ( array_key_exists( 'price', $set ) ? $set['price'] : $now['price'] );
		$sale  = (string) ( array_key_exists( 'sale_price', $set ) ? $set['sale_price'] : $now['sale_price'] );
		if ( '' !== $sale && '' !== $price && (float) $sale > (float) $price ) {
			$sale                  = $this->value->show( 'price', $sale );
			$price                 = $this->value->show( 'price', $price );
			$this->out['errors'][] = null === $variant
				/* translators: 1: 特價 2: 售價 */
				? sprintf( __( '特價 %1$s 比售價 %2$s 高。', 'ys-mcp' ), $sale, $price )
				/* translators: 1: 規格名稱 2: 特價 3: 售價 */
				: sprintf( __( '規格『%1$s』特價 %2$s 比售價 %3$s 高。', 'ys-mcp' ), $variant, $sale, $price );
		}
	}

	/**
	 * 記一筆改前 → 改後。
	 *
	 * @param string $label 欄位。
	 * @param string $from  改前（空字串＝沒有）。
	 * @param string $to    改後。
	 */
	private function change( string $label, string $from, string $to ): void {
		$this->out['changes'][] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), $label, ( '' === $from ? '' : $from . ' → ' ) . $to );
	}
}
