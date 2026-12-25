<?php
/**
 * YS CART 批次上架的計畫（1.4.0；只讀，不開後台、不下載圖片）。
 *
 * 每一列先對到既有商品（match_by：id＝product_id、sku＝商品 SKU，垃圾桶裡的不算），再判斷新增、更新或略過，
 * 檢查一律用單件工具同一套：
 * - 新增：product-create 的計畫（只收一般與多規格、fields 白名單、描述與文字欄位檢查、金額位數、規格列）；
 *   頁籤用新商品的空狀態算（和新增頁同一次送出，YSCartTabTools::plan_new_product）；status=publish 時建立後再上架。
 * - 更新：要帶 expected_hash（yscart-product-get 或預覽工具回的 hash）；欄位走 product-update 的計畫，價格走 product-price-update，
 *   規格走 product-variants-update，庫存走 product-stock-update，頁籤走 product-tabs-update（要帶 tabs.expected_baseline），
 *   上下架走 product-status-update。
 * - 核准（approval_when）：會上架的列、或更新到不是草稿的商品 → 要核准（和 WooCommerce、文章批次匯入相同）。
 * - 依輸入升級（risk_when）：改既有商品的價格或規格 → 破壞性，只限網站管理員核准（和 product-price-update、
 *   product-variants-update 相同）。
 * - 頁籤內容：整批新的或改過內容的頁籤，不同的內容最多 MAX_TAB_SOURCES 段（核准畫面要逐段列出 HTML 原文與連結去向）。
 *
 * strict＝false 給預覽工具用：更新列沒帶 expected_hash、頁籤沒帶 expected_baseline 不算錯，回目前的值讓 AI 帶上。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\Ecommerce\Models\YSProduct;

defined( 'ABSPATH' ) || exit;

final class YSCartImportPlanner {

	/** 一次最多幾列。 */
	public const MAX_ROWS = 20;

	/** 整批新的或改過內容的頁籤，不同的內容最多幾段。 */
	public const MAX_TAB_SOURCES = 12;

	/** 只有新增商品能帶的欄位。 */
	private const CREATE_ONLY = [ 'type', 'attributes', 'variants', 'stock_qty' ];

	/** 只有更新既有商品能帶的欄位。 */
	private const UPDATE_ONLY = [ 'expected_hash', 'manage_stock', 'initial_stock', 'variant_changes', 'stock' ];

	/** 價格（更新時走 product-price-update）。 */
	private const PRICE_KEYS = [ 'price', 'sale_price', 'sale_price_from', 'sale_price_to' ];

	/** 圖片。 */
	private const MEDIA_KEYS = [ 'image', 'gallery' ];

	/** 頁籤裡交給頁籤計畫的鍵。 */
	private const TAB_KEYS = [ 'custom', 'globals', 'description_active' ];

	/** 預覽用的欄位名稱。 */
	private const LABELS = [
		'title'               => '名稱',
		'slug'                => '網址代稱',
		'description'         => '描述',
		'short_description'   => '短描述',
		'sku'                 => 'SKU',
		'seo_title'           => 'SEO 標題',
		'seo_description'     => 'SEO 描述',
		'og_title'            => '分享標題',
		'og_description'      => '分享描述',
		'og_image_url'        => '分享圖片',
		'is_featured'         => '精選',
		'sort_order'          => '排序',
		'low_stock_threshold' => '低庫存門檻',
		'weight'              => '重量',
		'length'              => '長',
		'width'               => '寬',
		'height'              => '高',
		'is_virtual'          => '虛擬商品',
		'no_coupon'           => '不能用優惠券',
		'no_discount'         => '不參加折扣',
		'no_credit'           => '不能用購物金',
		'category_ids[]'      => '分類',
		'robots_directives[]' => '搜尋引擎指令',
		'price'               => '原價',
		'sale_price'          => '特價',
		'sale_price_from'     => '特價開始',
		'sale_price_to'       => '特價結束',
		'stock_qty'           => '庫存',
		'type'                => '類型',
	];

	/**
	 * 整批的計畫。
	 *
	 * @param mixed $input  工具輸入（match_by、on_existing、rows）。
	 * @param bool  $strict true＝執行與核准用（缺樂觀鎖算錯）；false＝預覽工具用。
	 * @return array<string, mixed>
	 */
	public static function plan( $input, bool $strict ): array {
		$input       = is_array( $input ) ? $input : [];
		$match_by    = 'id' === ( $input['match_by'] ?? 'sku' ) ? 'id' : 'sku';
		$on_existing = 'update' === ( $input['on_existing'] ?? 'skip' ) ? 'update' : 'skip';
		$list        = is_array( $input['rows'] ?? null ) ? array_values( $input['rows'] ) : [];
		$out         = [
			'match_by'           => $match_by,
			'on_existing'        => $on_existing,
			'rows'               => [],
			'batch_errors'       => [],
			'needs_approval'     => false,
			'approval_reasons'   => [],
			'admin_only'         => false,
			'admin_only_reasons' => [],
			'sources'            => [],
			'errors'             => 0,
		];
		if ( [] === $list ) {
			$out['batch_errors'][] = 'rows 至少要一列。';
		}
		if ( count( $list ) > self::MAX_ROWS ) {
			$out['batch_errors'][] = '一次最多 ' . self::MAX_ROWS . ' 列，請分批送。';
			$list                  = array_slice( $list, 0, self::MAX_ROWS );
		}
		$seen = [
			'sku' => [],
			'id'  => [],
		];
		foreach ( $list as $i => $row ) {
			$plan          = self::plan_row( is_array( $row ) ? $row : [], $i + 1, $match_by, $on_existing, $strict, $seen );
			$out['rows'][] = $plan;
			if ( [] !== $plan['errors'] ) {
				++$out['errors'];
				continue;
			}
			foreach ( $plan['approve'] as $why ) {
				$out['approval_reasons'][] = $why;
			}
			foreach ( $plan['escalate'] as $why ) {
				$out['admin_only_reasons'][] = $why;
			}
			foreach ( (array) ( $plan['tabs']['parts']['contents'] ?? [] ) as $c ) {
				$key = md5( (string) $c['html'] );
				if ( ! isset( $out['sources'][ $key ] ) ) {
					$out['sources'][ $key ] = [
						'label' => (string) $c['label'],
						'html'  => (string) $c['html'],
						'rows'  => [],
					];
				}
				$out['sources'][ $key ]['rows'][] = $plan['index'];
			}
		}
		if ( count( $out['sources'] ) > self::MAX_TAB_SOURCES ) {
			$out['batch_errors'][] = '這批新增或改內容的頁籤有 ' . count( $out['sources'] ) . ' 段不同的內容，一次最多 ' . self::MAX_TAB_SOURCES . ' 段（核准畫面要逐段列出 HTML 原文與連結去向），請分批送。';
		}
		$out['needs_approval'] = [] !== $out['approval_reasons'];
		$out['admin_only']     = [] !== $out['admin_only_reasons'];
		return $out;
	}

	/**
	 * 一列的計畫。
	 *
	 * @param array<string, mixed>                        $row         這一列。
	 * @param int                                         $index       第幾列（1 起）。
	 * @param string                                      $match_by    id｜sku。
	 * @param string                                      $on_existing update｜skip。
	 * @param bool                                        $strict      見 plan()。
	 * @param array{sku: array<string,int>, id: array<int,int>} $seen 前面的列用過的 SKU 與商品 ID（同一批不能重複）。
	 * @return array<string, mixed>
	 */
	public static function plan_row( array $row, int $index, string $match_by, string $on_existing, bool $strict, array &$seen ): array {
		$plan = [
			'index'         => $index,
			'action'        => 'error',
			'product_id'    => 0,
			'sku'           => trim( (string) ( $row['sku'] ?? '' ) ),
			'title'         => trim( (string) ( $row['title'] ?? '' ) ),
			'status'        => null,
			'hash'          => null,
			'tabs_baseline' => null,
			'row'           => $row,
			'form'          => [],
			'media'         => [],
			'variants'      => null,
			'price'         => null,
			'stock'         => [],
			'tabs'          => null,
			'target_status' => null,
			'steps'         => [],
			'changes'       => [],
			'errors'        => [],
			'notes'         => [],
			'approve'       => [],
			'escalate'      => [],
		];
		$err  = static function ( string $message ) use ( &$plan, $index ): void {
			$plan['errors'][] = "第 {$index} 列：{$message}";
		};

		// 對到既有商品。
		$product = null;
		if ( 'id' === $match_by ) {
			$id = (int) ( $row['product_id'] ?? 0 );
			if ( $id > 0 ) {
				if ( isset( $seen['id'][ $id ] ) ) {
					$err( "商品 #{$id} 和第 {$seen['id'][ $id ]} 列重複（同一件商品一次只能有一列）。" );
					return $plan;
				}
				$seen['id'][ $id ] = $index;
				$product           = YSCartProductTools::fresh_product( $id );
				if ( ! $product || 'trash' === (string) ( $product->status ?? '' ) ) {
					$err( "找不到商品 #{$id}（或在垃圾桶裡）。要新增商品的列不要給 product_id。" );
					return $plan;
				}
			} elseif ( '' !== $plan['sku'] ) {
				// 新增的列：同一批 SKU 不能重複（站上已用掉的在 plan_create 擋）。
				$key = mb_strtolower( $plan['sku'] );
				if ( isset( $seen['sku'][ $key ] ) ) {
					$err( "SKU「{$plan['sku']}」和第 {$seen['sku'][ $key ]} 列重複。" );
					return $plan;
				}
				$seen['sku'][ $key ] = $index;
			}
		} else {
			if ( array_key_exists( 'product_id', $row ) ) {
				$err( 'match_by=sku 時不收 product_id（要用商品 ID 對應請改 match_by=id）。' );
				return $plan;
			}
			if ( '' !== $plan['sku'] ) {
				$key = mb_strtolower( $plan['sku'] );
				if ( isset( $seen['sku'][ $key ] ) ) {
					$err( "SKU「{$plan['sku']}」和第 {$seen['sku'][ $key ]} 列重複。" );
					return $plan;
				}
				$seen['sku'][ $key ] = $index;
				$ids                 = self::ids_by_sku( $plan['sku'] );
				if ( count( $ids ) > 1 ) {
					$err( "SKU「{$plan['sku']}」對到 " . count( $ids ) . ' 件商品（#' . implode( '、#', $ids ) . '），請改用 match_by=id。' );
					return $plan;
				}
				if ( 1 === count( $ids ) ) {
					if ( isset( $seen['id'][ $ids[0] ] ) ) {
						$err( "商品 #{$ids[0]} 和第 {$seen['id'][ $ids[0] ]} 列重複（同一件商品一次只能有一列）。" );
						return $plan;
					}
					$seen['id'][ $ids[0] ] = $index;
					$product               = YSCartProductTools::fresh_product( $ids[0] );
				}
			}
		}

		if ( $product ) {
			$plan['product_id'] = (int) $product->id;
			$plan['status']     = (string) $product->status;
			$plan['hash']       = YSCartEnv::product_hash( $product );
			$plan['title']      = '' !== $plan['title'] ? $plan['title'] : (string) $product->title;
			$plan['sku']        = (string) ( $product->sku ?? '' );
			if ( YSCartTabTools::available() ) {
				$tabs = YSCartTabTools::product_get( [ 'product_id' => (int) $product->id ] );
				$plan['tabs_baseline'] = is_array( $tabs ) ? (string) $tabs['baseline'] : null;
			}
			if ( 'skip' === $on_existing ) {
				$plan['action']  = 'skip';
				$plan['notes'][] = "對到既有商品 #{$product->id}，on_existing=skip，這一列略過、不寫入。";
				return $plan;
			}
			$plan['action'] = 'update';
			self::plan_update( $plan, $product, $strict, $err );
		} else {
			$plan['action'] = 'create';
			self::plan_create( $plan, $err );
		}
		if ( [] !== $plan['errors'] ) {
			$plan['action'] = 'error';
		}
		return $plan;
	}

	/* ───────────── 新增 ───────────── */

	/**
	 * 新增的列。
	 *
	 * @param array<string, mixed> $plan 計畫（就地補上）。
	 * @param callable             $err  記錯誤。
	 */
	private static function plan_create( array &$plan, callable $err ): void {
		$row = $plan['row'];
		foreach ( self::UPDATE_ONLY as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$err( "這一列是新增商品（沒有對到既有商品），不能帶 {$key}（只用在更新既有商品）。" );
			}
		}
		if ( is_array( $row['tabs'] ?? null ) && array_key_exists( 'expected_baseline', $row['tabs'] ) ) {
			$err( '這一列是新增商品，tabs 不用帶 expected_baseline。' );
		}
		if ( '' !== $plan['sku'] ) {
			// match_by=id 的新增列：SKU 已經被別的商品用了就不建（YS CART 存檔不擋重複 SKU；這樣重送已建立的列也不會多建一件）。
			// match_by=sku 走不到這裡（對到就是更新或略過）。
			$used = self::ids_by_sku( $plan['sku'] );
			if ( [] !== $used ) {
				$err( "SKU「{$plan['sku']}」已經是商品 #" . implode( '、#', $used ) . ' 的 SKU。要更新那件商品請帶 product_id（或改用 match_by=sku），要新增請換一個 SKU。' );
			}
		} else {
			// 沒有 SKU 的新增列重送時對不到已建立的商品（YS CART 的商品沒有地方存匯入鍵）。
			$same            = self::ids_by_title( $plan['title'] );
			$plan['notes'][] = '這一列沒有 SKU：重送時對不到已經建立的商品，會再建立一件。結果不明（例如逾時）時先用 yscart-products-import-preview 確認站上有沒有這件商品再決定要不要重送'
				. ( [] !== $same ? '（站上已有同名商品 #' . implode( '、#', $same ) . '）' : '' ) . '；能給 SKU 就給。';
		}
		if ( [] !== $plan['errors'] ) {
			return;
		}
		$create = YSCartProductTools::plan_create( array_diff_key( $row, array_flip( [ 'product_id', 'status', 'tabs' ] ) ) );
		if ( is_wp_error( $create ) ) {
			$err( $create->get_error_message() );
			return;
		}
		$plan['form'] = $create['changes'];
		if ( ! self::check_media( $plan, $err ) ) {
			return;
		}
		$type              = (string) $create['type'];
		$plan['changes'][] = '新增「' . $plan['title'] . '」（' . ( 'variable' === $type ? '多規格' : '一般' ) . '商品）';
		foreach ( $create['changes'] as $field => $value ) {
			if ( 'type' === $field || ( false !== strpos( (string) $field, '[' ) && ! isset( self::LABELS[ $field ] ) ) ) {
				continue; // 規格列另外列。
			}
			$plan['changes'][] = self::label( (string) $field ) . '：' . YSCartFormOps::show( $value );
		}
		if ( 'variable' === $type ) {
			$plan['changes'][] = '規格：' . self::variant_list( (array) ( $row['variants'] ?? [] ), (string) ( $create['changes']['price'] ?? '' ) );
		}
		self::media_changes( $plan );
		if ( isset( $row['tabs'] ) ) {
			$prep = YSCartTabTools::plan_new_product( array_intersect_key( (array) $row['tabs'], array_flip( self::TAB_KEYS ) ) );
			if ( is_wp_error( $prep ) ) {
				$err( '頁籤：' . $prep->get_error_message() );
				return;
			}
			self::tab_changes( $plan, $prep );
		}
		$plan['steps'] = [ 'create' ];
		if ( 'publish' === ( $row['status'] ?? 'draft' ) ) {
			$plan['target_status'] = 'publish';
			$plan['steps'][]       = 'status';
			$plan['changes'][]     = '建立後上架（顧客立刻看得到、買得到）';
			$plan['approve'][]     = "第 {$plan['index']} 列新增後上架";
		} else {
			$plan['changes'][] = '存成草稿';
		}
	}

	/* ───────────── 更新 ───────────── */

	/**
	 * 更新的列。
	 *
	 * @param array<string, mixed> $plan    計畫（就地補上）。
	 * @param object               $product 既有商品。
	 * @param bool                 $strict  見 plan()。
	 * @param callable             $err     記錯誤。
	 */
	private static function plan_update( array &$plan, object $product, bool $strict, callable $err ): void {
		$row = $plan['row'];
		$id  = (int) $product->id;
		foreach ( self::CREATE_ONLY as $key ) {
			if ( array_key_exists( $key, $row ) ) {
				$err( "這一列對到既有商品 #{$id}（更新），不能帶 {$key}；規格用 variant_changes、庫存用 stock。" );
			}
		}
		if ( [] !== $plan['errors'] ) {
			return;
		}
		$can = YSCartEnv::can_product( $id, '修改這個商品' );
		if ( true !== $can ) {
			$err( $can->get_error_message() );
			return;
		}
		$expected = (string) ( $row['expected_hash'] ?? '' );
		if ( '' === $expected ) {
			if ( $strict ) {
				$err( "更新既有商品 #{$id} 要帶 expected_hash（預覽工具或 yscart-product-get 回的 hash）。" );
				return;
			}
			$plan['notes'][] = '執行時要帶 expected_hash：' . $plan['hash'] . '。';
		} elseif ( ! hash_equals( (string) $plan['hash'], $expected ) ) {
			$err( "商品 #{$id} 在讀取之後被改過（hash 不符）。請重新預覽或用 yscart-product-get 重讀，用新的 hash 送出。" );
			return;
		}
		$hash = (string) $plan['hash'];

		// 欄位（product-update 的計畫）；match_by=sku 時對應用的 SKU 沒變就不算要改。
		$fields = array_diff_key( $row, array_flip( array_merge( [ 'product_id', 'status', 'tabs', 'expected_hash', 'variant_changes', 'stock' ], self::PRICE_KEYS, self::MEDIA_KEYS ) ) );
		if ( isset( $fields['sku'] ) && (string) $fields['sku'] === (string) ( $product->sku ?? '' ) ) {
			unset( $fields['sku'] );
		}
		if ( [] !== $fields ) {
			$upd = YSCartProductTools::plan_update( $fields + [ 'product_id' => $id ] );
			if ( is_wp_error( $upd ) ) {
				$err( $upd->get_error_message() );
				return;
			}
			$plan['form'] = $upd['changes'];
			foreach ( $upd['changes'] as $field => $value ) {
				$plan['changes'][] = self::label( (string) $field ) . '：' . YSCartFormOps::show( self::current( $product, (string) $field ) ) . ' → ' . YSCartFormOps::show( $value );
			}
			foreach ( (array) ( $upd['warnings'] ?? [] ) as $w ) {
				$plan['notes'][]         = (string) $w;
				$plan['form_warnings'][] = (string) $w; // 執行時也回（YSCartImportRunner::update）。
			}
		}
		if ( ! self::check_media( $plan, $err ) ) {
			return;
		}
		self::media_changes( $plan );

		// 價格（product-price-update 的檢查）。
		$price_in = array_intersect_key( $row, array_flip( self::PRICE_KEYS ) );
		if ( [] !== $price_in ) {
			if ( ! YSCartEnv::product_writes_available() ) {
				$err( '這個站的 YS CART 版本不支援由 YS MCP 改既有商品的價格（和 yscart-product-price-update 相同），請到後台改。' );
				return;
			}
			$norm = YSCartWriteTools::normalize_price_input( $price_in, $product );
			if ( is_wp_error( $norm ) ) {
				$err( $norm->get_error_message() );
				return;
			}
			$moved = [];
			foreach ( $norm['data'] as $field => $value ) {
				$old    = $product->{$field} ?? null;
				$before = in_array( $field, [ 'price', 'sale_price' ], true ) ? YSCartEnv::money( $old ) : ( '' === (string) $old ? null : (string) $old );
				if ( $before !== $value ) {
					$moved[]           = $field;
					$plan['changes'][] = self::label( (string) $field ) . '：' . ( null === $before ? '（未設定）' : $before ) . ' → ' . ( null === $value ? '（未設定）' : (string) $value );
				}
			}
			foreach ( (array) $norm['warnings'] as $w ) {
				$plan['notes'][] = (string) $w;
			}
			if ( [] !== $moved ) {
				$plan['price']      = $price_in;
				$plan['escalate'][] = "第 {$plan['index']} 列改既有商品 #{$id} 的價格";
			} else {
				$plan['notes'][] = '價格和目前一樣，不會寫入。';
			}
		}

		// 規格（product-variants-update 的計畫；和欄位、頁籤在同一張編輯表單送出）。
		if ( isset( $row['variant_changes'] ) ) {
			$vin  = array_intersect_key( (array) $row['variant_changes'], array_flip( [ 'update', 'add', 'delete' ] ) );
			$vplan = YSCartProductTools::plan_variants( $vin + [ 'product_id' => $id, 'expected_hash' => $hash ] );
			if ( is_wp_error( $vplan ) ) {
				$err( '規格：' . $vplan->get_error_message() );
				return;
			}
			$plan['variants']   = $vplan;
			$plan['escalate'][] = "第 {$plan['index']} 列改既有商品 #{$id} 的規格";
			foreach ( $vplan['update'] as $vid => $vf ) {
				foreach ( $vf as $k => $v ) {
					$plan['changes'][] = '規格 #' . $vid . '「' . (string) $vplan['current'][ $vid ]->label . '」' . self::label( (string) $k ) . '：' . YSCartFormOps::show( $vplan['current'][ $vid ]->{$k} ?? null ) . ' → ' . YSCartFormOps::show( $v );
				}
			}
			foreach ( $vplan['add'] as $k => $v ) {
				$plan['changes'][] = '新增規格：' . ( in_array( $k, $vplan['same_price'], true ) ? self::variant_list( [ [ 'price' => '' ] + $v ], (string) $v['price'] ) : self::variant_list( [ $v ] ) );
			}
			foreach ( $vplan['delete'] as $vid ) {
				$plan['changes'][] = '刪除規格 #' . $vid . '「' . (string) $vplan['current'][ $vid ]->label . '」（被訂閱引用時 YS CART 會改成停用保留）';
			}
		}

		// 庫存（product-stock-update 的檢查；同一個商品或規格一列只能調一次）。
		$used = [];
		foreach ( array_values( (array) ( $row['stock'] ?? [] ) ) as $k => $item ) {
			$n     = $k + 1;
			$item  = is_array( $item ) ? $item : [];
			$vid   = (int) ( $item['variant_id'] ?? 0 );
			if ( isset( $used[ $vid ] ) ) {
				$err( "stock 第 {$n} 項：同一個" . ( $vid > 0 ? "規格 #{$vid}" : '商品' ) . '的庫存一列只能調一次。' );
				return;
			}
			$used[ $vid ] = true;
			$sp           = YSCartProductTools::plan_stock( array_intersect_key( $item, array_flip( [ 'variant_id', 'mode', 'delta', 'quantity', 'expected_stock' ] ) ) + [ 'product_id' => $id ] );
			if ( is_wp_error( $sp ) ) {
				$err( "stock 第 {$n} 項：" . $sp->get_error_message() );
				return;
			}
			if ( 0 === $sp['delta'] ) {
				$plan['notes'][] = "stock 第 {$n} 項：數量不變，不會寫入。";
				continue;
			}
			$plan['stock'][]   = array_intersect_key( $item, array_flip( [ 'variant_id', 'mode', 'delta', 'quantity', 'expected_stock' ] ) );
			$plan['changes'][] = '庫存（' . ( $vid > 0 ? "規格 #{$vid}" : '商品' ) . '）：' . $sp['current'] . ' → ' . ( $sp['current'] + $sp['delta'] );
		}

		// 頁籤（product-tabs-update 的計畫）。
		if ( isset( $row['tabs'] ) ) {
			$tin      = (array) $row['tabs'];
			$baseline = (string) ( $tin['expected_baseline'] ?? '' );
			if ( '' === $baseline ) {
				if ( $strict || null === $plan['tabs_baseline'] ) {
					$err( "改既有商品 #{$id} 的頁籤要帶 tabs.expected_baseline（預覽工具或 yscart-product-tabs-get 回的 baseline）。" );
					return;
				}
				$plan['notes'][] = '執行時頁籤要帶 tabs.expected_baseline：' . $plan['tabs_baseline'] . '。';
				$baseline        = (string) $plan['tabs_baseline'];
			}
			$prep = YSCartTabTools::product_plan_input( array_intersect_key( $tin, array_flip( self::TAB_KEYS ) ) + [ 'product_id' => $id, 'expected_baseline' => $baseline ] );
			if ( is_wp_error( $prep ) ) {
				$err( '頁籤：' . $prep->get_error_message() );
				return;
			}
			self::tab_changes( $plan, $prep );
		}

		// 上下架（product-status-update）。
		$status = isset( $row['status'] ) ? (string) $row['status'] : '';
		if ( '' !== $status && $status !== (string) $product->status ) {
			$plan['target_status'] = $status;
			$plan['changes'][]     = '狀態：' . (string) $product->status . ' → ' . $status;
			if ( 'publish' === $status ) {
				$plan['approve'][] = "第 {$plan['index']} 列把商品 #{$id} 上架";
				foreach ( YSCartProductTools::publish_preview_rows( $product, 'variable' === (string) $product->type ? YSCartProductTools::variant_rows( $id ) : [] ) as $k => $r ) {
					if ( $k > 0 ) {
						$plan['changes'][] = '上架時的' . (string) $r['label'] . '：' . (string) $r['value'];
					}
				}
			}
		} elseif ( '' !== $status ) {
			$plan['notes'][] = "商品已經是 {$status}，狀態不變。";
		}
		if ( 'draft' !== (string) $product->status ) {
			$plan['approve'][] = "第 {$plan['index']} 列更新的商品 #{$id} 不是草稿（現在 " . (string) $product->status . '）';
		}

		$plan['steps'] = array_values(
			array_filter(
				[
					[] !== $plan['form'] || [] !== $plan['media'] || null !== $plan['variants'] || null !== $plan['tabs'] ? 'update' : '',
					null !== $plan['price'] ? 'price' : '',
					[] !== $plan['stock'] ? 'stock' : '',
					null !== $plan['target_status'] ? 'status' : '',
				]
			)
		);
		if ( [] === $plan['steps'] ) {
			$err( "這一列對到商品 #{$id}，但沒有要改的欄位。" );
		}
		if ( 'update' === ( $plan['steps'][0] ?? '' ) && ! YSCartProductForm::has_status( (string) $product->status ) ) {
			if ( null === $plan['target_status'] ) {
				$err( "商品 #{$id} 的" . YSCartProductForm::status_text( (string) $product->status ) . '請在這一列加 status（draft 或 publish），或先用 yscart-product-status-update 改狀態。' );
				return;
			}
			// 這一列本來就要改狀態：表單先存成草稿，價格、庫存都寫好，最後一步才改成要的狀態。
			$plan['form']['status'] = 'draft';
		}
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 圖片輸入的檢查（不下載）；通過的放進 media。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @param callable             $err  記錯誤。
	 */
	private static function check_media( array &$plan, callable $err ): bool {
		$row = $plan['row'];
		if ( array_key_exists( 'image', $row ) ) {
			$plan['media']['image'] = $row['image'];
			if ( null !== $row['image'] && '' !== $row['image'] ) {
				$bad = YSCartMedia::precheck( $row['image'], '主圖' );
				if ( null !== $bad ) {
					$err( $bad->get_error_message() );
					return false;
				}
			}
		}
		if ( array_key_exists( 'gallery', $row ) ) {
			$list = array_values( (array) $row['gallery'] );
			if ( count( $list ) > 20 ) {
				$err( '圖庫最多 20 張。' );
				return false;
			}
			foreach ( $list as $k => $item ) {
				$bad = YSCartMedia::precheck( $item, '圖庫第 ' . ( $k + 1 ) . ' 張' );
				if ( null !== $bad ) {
					$err( $bad->get_error_message() );
					return false;
				}
			}
			$plan['media']['gallery'] = $list;
		}
		return true;
	}

	/**
	 * 圖片的預覽文字。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 */
	private static function media_changes( array &$plan ): void {
		if ( array_key_exists( 'image', $plan['media'] ) ) {
			$img               = $plan['media']['image'];
			$plan['changes'][] = '主圖：' . ( null === $img || '' === $img ? '移除' : self::image_text( $img ) );
		}
		if ( array_key_exists( 'gallery', $plan['media'] ) ) {
			$plan['changes'][] = '圖庫（整組取代）：' . ( [] === $plan['media']['gallery'] ? '清空' : count( $plan['media']['gallery'] ) . ' 張：' . implode( '、', array_map( [ self::class, 'image_text' ], array_slice( $plan['media']['gallery'], 0, 5 ) ) ) . ( count( $plan['media']['gallery'] ) > 5 ? '…' : '' ) );
		}
	}

	/**
	 * 頁籤計畫的預覽文字（HTML 原文另外在整批的 sources 列）。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @param array<string, mixed> $prep YSCartTabTools 的計畫。
	 */
	private static function tab_changes( array &$plan, array $prep ): void {
		$parts         = YSCartTabTools::product_preview_parts( $prep );
		$prep['parts'] = $parts;
		$plan['tabs']  = $prep;
		foreach ( $parts['rows'] as $r ) {
			$plan['changes'][] = '頁籤 ' . (string) $r['label'] . '：' . (string) $r['value'];
		}
		foreach ( $parts['warnings'] as $w ) {
			$plan['notes'][] = '頁籤：' . (string) $w;
		}
	}

	/**
	 * 規格清單文字。
	 *
	 * @param array<int, mixed> $variants 規格（attributes、price、sale_price、sale_price_from、sale_price_to、sku、stock_qty、weight、cost_price）。
	 * @param string            $base     商品的價格：沒有給價格的規格會用這個（1.4.8）。
	 */
	private static function variant_list( array $variants, string $base = '' ): string {
		$out = [];
		foreach ( array_slice( $variants, 0, 50 ) as $v ) {
			$v     = (array) $v;
			$attrs = [];
			foreach ( (array) ( $v['attributes'] ?? [] ) as $k => $val ) {
				$attrs[] = $k . '=' . YSCartForm::scalar( $val );
			}
			$bits = [ '' === (string) ( $v['price'] ?? '' ) ? '價格同商品 ' . YSCartFormOps::show( $base ) : '價格 ' . YSCartFormOps::show( $v['price'] ) ];
			$sale = YSCartForm::scalar( $v['sale_price'] ?? null );
			if ( '' !== $sale . YSCartImportNew::period( $v ) ) {
				$bits[] = '特價 ' . YSCartFormOps::show( $sale ) . YSCartImportNew::period( $v );
			}
			$bits[] = '庫存 ' . ( isset( $v['stock_qty'] ) ? (string) (int) $v['stock_qty'] : '不管理' );
			if ( '' !== (string) ( $v['sku'] ?? '' ) ) {
				$bits[] = 'SKU ' . (string) $v['sku'];
			}
			$out[] = implode( '、', $attrs ) . '（' . implode( '、', $bits ) . YSCartImportNew::extras( $v ) . '）';
		}
		return implode( '；', $out ) . ( count( $variants ) > 50 ? '…共 ' . count( $variants ) . ' 個' : '' );
	}

	/**
	 * 圖片輸入的顯示文字。
	 *
	 * @param mixed $img 圖片輸入。
	 */
	private static function image_text( $img ): string {
		if ( is_array( $img ) ) {
			$img = ! empty( $img['attachment_id'] ) ? (int) $img['attachment_id'] : (string) ( $img['url'] ?? '' );
		}
		return is_int( $img ) || ( is_string( $img ) && ctype_digit( $img ) ) ? '媒體庫 #' . (int) $img : mb_substr( (string) $img, 0, 120 );
	}

	/**
	 * 欄位的顯示名稱。
	 *
	 * @param string $field 表單欄位名。
	 */
	private static function label( string $field ): string {
		return isset( self::LABELS[ $field ] ) ? self::LABELS[ $field ] . '（' . $field . '）' : $field;
	}

	/**
	 * 既有商品某個欄位的現值（預覽用）。
	 *
	 * @param object $product 商品。
	 * @param string $field   表單欄位名。
	 * @return mixed
	 */
	private static function current( object $product, string $field ) {
		if ( 'category_ids[]' === $field ) {
			return array_map( 'strval', YSProduct::get_category_ids( (int) $product->id ) );
		}
		$prop = (string) preg_replace( '/\[\]\z/', '', $field );
		return property_exists( $product, $prop ) ? $product->{$prop} : null;
	}

	/**
	 * SKU 對到的商品（不含垃圾桶）。
	 *
	 * @param string $sku SKU。
	 * @return int[]
	 */
	public static function ids_by_sku( string $sku ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'ys_ec_products';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀、表名來自 YS CART
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE sku = %s AND status <> 'trash' ORDER BY id LIMIT 5", $sku ) ) );
	}

	/**
	 * 名稱相同的商品（不含垃圾桶；沒有 SKU 的新增列提醒用）。
	 *
	 * @param string $title 名稱。
	 * @return int[]
	 */
	public static function ids_by_title( string $title ): array {
		global $wpdb;
		if ( '' === $title ) {
			return [];
		}
		$table = $wpdb->prefix . 'ys_ec_products';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 唯讀、表名來自 YS CART
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE title = %s AND status <> 'trash' ORDER BY id LIMIT 5", $title ) ) );
	}
}
