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
use YangSheep\MCP\Admin\YSAdminUi;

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
			'reasons'       => [], // 1.8.0：同 errors，不帶「第 N 列：」（YSCartImportFilePlan::check() 用）。
			'notes'         => [],
			'approve'       => [],
			'escalate'      => [],
		];
		$err  = static function ( string $message ) use ( &$plan, $index ): void {
			$plan['reasons'][] = $message;
			$plan['errors'][]  = "第 {$index} 列：{$message}"; // 只給 AI；要不帶「第 N 列：」的用 reasons。
		};

		// 對到既有商品。
		$product = null;
		if ( 'id' === $match_by ) {
			$id = (int) ( $row['product_id'] ?? 0 );
			if ( $id > 0 ) {
				if ( isset( $seen['id'][ $id ] ) ) {
					$err( sprintf( /* translators: 1: 商品 ID 2: 第幾列 */ __( '商品 #%1$s 和第 %2$s 列重複（同一件商品一次只能有一列）。', 'ys-mcp' ), $id, $seen['id'][ $id ] ) );
					return $plan;
				}
				$seen['id'][ $id ] = $index;
				$product           = YSCartProductTools::fresh_product( $id );
				if ( ! $product || 'trash' === (string) ( $product->status ?? '' ) ) {
					$err( sprintf( /* translators: %s: 商品 ID；product_id 是參數名 */ __( '找不到商品 #%s（或在垃圾桶裡）。要新增商品的列不要給 product_id。', 'ys-mcp' ), $id ) );
					return $plan;
				}
			} elseif ( '' !== $plan['sku'] ) {
				// 新增的列：同一批 SKU 不能重複（站上已用掉的在 plan_create 擋）。
				$key = mb_strtolower( $plan['sku'] );
				if ( isset( $seen['sku'][ $key ] ) ) {
					$err( sprintf( /* translators: 1: SKU 2: 第幾列 */ __( 'SKU「%1$s」和第 %2$s 列重複。', 'ys-mcp' ), $plan['sku'], $seen['sku'][ $key ] ) );
					return $plan;
				}
				$seen['sku'][ $key ] = $index;
			}
		} else {
			if ( array_key_exists( 'product_id', $row ) ) {
				$err( __( 'match_by=sku 時不收 product_id（要用商品 ID 對應請改 match_by=id）。', 'ys-mcp' ) );
				return $plan;
			}
			if ( '' !== $plan['sku'] ) {
				$key = mb_strtolower( $plan['sku'] );
				if ( isset( $seen['sku'][ $key ] ) ) {
					$err( sprintf( /* translators: 1: SKU 2: 第幾列 */ __( 'SKU「%1$s」和第 %2$s 列重複。', 'ys-mcp' ), $plan['sku'], $seen['sku'][ $key ] ) );
					return $plan;
				}
				$seen['sku'][ $key ] = $index;
				$ids                 = self::ids_by_sku( $plan['sku'] );
				if ( count( $ids ) > 1 ) {
					$err( sprintf( /* translators: 1: SKU 2: 幾件 3: 商品 ID 清單 */ __( 'SKU「%1$s」對到 %2$s 件商品（#%3$s），請改用 match_by=id。', 'ys-mcp' ), $plan['sku'], count( $ids ), implode( __( '、', 'ys-mcp' ) . '#', $ids ) ) );
					return $plan;
				}
				if ( 1 === count( $ids ) ) {
					if ( isset( $seen['id'][ $ids[0] ] ) ) {
						$err( sprintf( /* translators: 1: 商品 ID 2: 第幾列 */ __( '商品 #%1$s 和第 %2$s 列重複（同一件商品一次只能有一列）。', 'ys-mcp' ), $ids[0], $seen['id'][ $ids[0] ] ) );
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
				$plan['notes'][] = sprintf( /* translators: %s: 商品 ID；on_existing=skip 是參數 */ __( '對到既有商品 #%s，on_existing=skip，這一列略過、不寫入。', 'ys-mcp' ), $product->id );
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
				$err( sprintf( /* translators: %s: 參數名 */ __( '這一列是新增商品（沒有對到既有商品），不能帶 %s（只用在更新既有商品）。', 'ys-mcp' ), $key ) );
			}
		}
		if ( is_array( $row['tabs'] ?? null ) && array_key_exists( 'expected_baseline', $row['tabs'] ) ) {
			$err( __( '這一列是新增商品，tabs 不用帶 expected_baseline。', 'ys-mcp' ) );
		}
		if ( '' !== $plan['sku'] ) {
			// match_by=id 的新增列：SKU 已經被別的商品用了就不建（YS CART 存檔不擋重複 SKU；這樣重送已建立的列也不會多建一件）。
			// match_by=sku 走不到這裡（對到就是更新或略過）。
			$used = self::ids_by_sku( $plan['sku'] );
			if ( [] !== $used ) {
				$err( sprintf( /* translators: 1: SKU 2: 商品 ID 清單 */ __( 'SKU「%1$s」已經是商品 #%2$s 的 SKU。要更新那件商品請帶 product_id（或改用 match_by=sku），要新增請換一個 SKU。', 'ys-mcp' ), $plan['sku'], implode( __( '、', 'ys-mcp' ) . '#', $used ) ) );
			}
		} else {
			// 沒有 SKU 的新增列重送時對不到已建立的商品（YS CART 的商品沒有地方存匯入鍵）。
			$same            = self::ids_by_title( $plan['title'] );
			$plan['notes'][] = [] !== $same
				/* translators: %s: 商品 ID 清單 */
				? sprintf( __( '這一列沒有 SKU：重送時對不到已經建立的商品，會再建立一件。結果不明（例如逾時）時先用 yscart-products-import-preview 確認站上有沒有這件商品再決定要不要重送（站上已有同名商品 #%s）；能給 SKU 就給。', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ) . '#', $same ) )
				: __( '這一列沒有 SKU：重送時對不到已經建立的商品，會再建立一件。結果不明（例如逾時）時先用 yscart-products-import-preview 確認站上有沒有這件商品再決定要不要重送；能給 SKU 就給。', 'ys-mcp' );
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
		$plan['changes'][] = 'variable' === $type
			/* translators: %s: 商品名稱 */
			? sprintf( __( '新增「%s」（多規格商品）', 'ys-mcp' ), $plan['title'] )
			/* translators: %s: 商品名稱 */
			: sprintf( __( '新增「%s」（一般商品）', 'ys-mcp' ), $plan['title'] );
		foreach ( $create['changes'] as $field => $value ) {
			if ( 'type' === $field || ( false !== strpos( (string) $field, '[' ) && null === self::field_name( (string) $field ) ) ) {
				continue; // 規格列另外列。
			}
			$plan['changes'][] = sprintf( /* translators: 1: 名稱 2: 內容 */ __( '%1$s：%2$s', 'ys-mcp' ), self::label( (string) $field ), YSCartFormOps::show( $value ) );
		}
		if ( 'variable' === $type ) {
			$plan['changes'][] = sprintf( /* translators: %s: 每一個規格 */ __( '規格：%s', 'ys-mcp' ), self::variant_list( (array) ( $row['variants'] ?? [] ), (string) ( $create['changes']['price'] ?? '' ) ) );
		}
		self::media_changes( $plan );
		if ( isset( $row['tabs'] ) ) {
			$prep = YSCartTabTools::plan_new_product( array_intersect_key( (array) $row['tabs'], array_flip( self::TAB_KEYS ) ) );
			if ( is_wp_error( $prep ) ) {
				$err( sprintf( /* translators: %s: 說明 */ __( '頁籤：%s', 'ys-mcp' ), $prep->get_error_message() ) );
				return;
			}
			self::tab_changes( $plan, $prep );
		}
		$plan['steps'] = [ 'create' ];
		if ( 'publish' === ( $row['status'] ?? 'draft' ) ) {
			$plan['target_status'] = 'publish';
			$plan['steps'][]       = 'status';
			$plan['changes'][]     = __( '建立後上架（顧客立刻看得到、買得到）', 'ys-mcp' );
			$plan['approve'][]     = "第 {$plan['index']} 列新增後上架";
		} else {
			$plan['changes'][] = __( '存成草稿', 'ys-mcp' );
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
				$err( sprintf( /* translators: 1: 商品 ID 2: 參數名；variant_changes、stock 是參數名 */ __( '這一列對到既有商品 #%1$s（更新），不能帶 %2$s；規格用 variant_changes、庫存用 stock。', 'ys-mcp' ), $id, $key ) );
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
				$err( sprintf( /* translators: %s: 商品 ID */ __( '更新既有商品 #%s 要帶 expected_hash（預覽工具或 yscart-product-get 回的 hash）。', 'ys-mcp' ), $id ) );
				return;
			}
			$plan['notes'][] = '執行時要帶 expected_hash：' . $plan['hash'] . '。';
		} elseif ( ! hash_equals( (string) $plan['hash'], $expected ) ) {
			$err( sprintf( /* translators: %s: 商品 ID */ __( '商品 #%s 在讀取之後被改過（hash 不符）。請重新預覽或用 yscart-product-get 重讀，用新的 hash 送出。', 'ys-mcp' ), $id ) );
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
				$plan['changes'][] = sprintf( /* translators: 1: 名稱 2: 改之前 3: 改之後 */ __( '%1$s：%2$s → %3$s', 'ys-mcp' ), self::label( (string) $field ), YSCartFormOps::show( self::current( $product, (string) $field ) ), YSCartFormOps::show( $value ) );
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
				$err( __( '這個站的 YS CART 版本不支援由 YS MCP 改既有商品的價格（和 yscart-product-price-update 相同），請到後台改。', 'ys-mcp' ) );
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
					$plan['changes'][] = sprintf( /* translators: 1: 名稱 2: 改之前 3: 改之後 */ __( '%1$s：%2$s → %3$s', 'ys-mcp' ), self::label( (string) $field ), null === $before ? __( '（未設定）', 'ys-mcp' ) : $before, null === $value ? __( '（未設定）', 'ys-mcp' ) : (string) $value );
				}
			}
			foreach ( (array) $norm['warnings'] as $w ) {
				$plan['notes'][] = (string) $w;
			}
			if ( [] !== $moved ) {
				$plan['price']      = $price_in;
				$plan['escalate'][] = sprintf( /* translators: 1: 第幾列 2: 商品 ID */ __( '第 %1$s 列改既有商品 #%2$s 的價格', 'ys-mcp' ), $plan['index'], $id );
			} else {
				$plan['notes'][] = __( '價格和目前一樣，不會寫入。', 'ys-mcp' );
			}
		}

		// 規格（product-variants-update 的計畫；和欄位、頁籤在同一張編輯表單送出）。
		if ( isset( $row['variant_changes'] ) ) {
			$vin  = array_intersect_key( (array) $row['variant_changes'], array_flip( [ 'update', 'add', 'delete' ] ) );
			$vplan = YSCartProductTools::plan_variants( $vin + [ 'product_id' => $id, 'expected_hash' => $hash ] );
			if ( is_wp_error( $vplan ) ) {
				$err( sprintf( /* translators: %s: 說明 */ __( '規格：%s', 'ys-mcp' ), $vplan->get_error_message() ) );
				return;
			}
			$plan['variants']   = $vplan;
			$plan['escalate'][] = sprintf( /* translators: 1: 第幾列 2: 商品 ID */ __( '第 %1$s 列改既有商品 #%2$s 的規格', 'ys-mcp' ), $plan['index'], $id );
			foreach ( $vplan['update'] as $vid => $vf ) {
				foreach ( $vf as $k => $v ) {
					$plan['changes'][] = sprintf( /* translators: 1: 規格 ID 2: 規格名稱 3: 欄位名稱 4: 改之前 5: 改之後 */ __( '規格 #%1$s「%2$s」%3$s：%4$s → %5$s', 'ys-mcp' ), $vid, (string) $vplan['current'][ $vid ]->label, self::label( (string) $k ), YSCartFormOps::show( $vplan['current'][ $vid ]->{$k} ?? null ), YSCartFormOps::show( $v ) );
				}
			}
			foreach ( $vplan['add'] as $k => $v ) {
				$plan['changes'][] = sprintf( /* translators: %s: 規格內容 */ __( '新增規格：%s', 'ys-mcp' ), in_array( $k, $vplan['same_price'], true ) ? self::variant_list( [ [ 'price' => '' ] + $v ], (string) $v['price'] ) : self::variant_list( [ $v ] ) );
			}
			foreach ( $vplan['delete'] as $vid ) {
				$plan['changes'][] = sprintf( /* translators: 1: 規格 ID 2: 規格名稱 */ __( '刪除規格 #%1$s「%2$s」（被訂閱引用時 YS CART 會改成停用保留）', 'ys-mcp' ), $vid, (string) $vplan['current'][ $vid ]->label );
			}
		}

		// 庫存（product-stock-update 的檢查；同一個商品或規格一列只能調一次）。
		$used = [];
		foreach ( array_values( (array) ( $row['stock'] ?? [] ) ) as $k => $item ) {
			$n     = $k + 1;
			$item  = is_array( $item ) ? $item : [];
			$vid   = (int) ( $item['variant_id'] ?? 0 );
			if ( isset( $used[ $vid ] ) ) {
				$err(
					$vid > 0
						/* translators: 1: 第幾項 2: 規格 ID */
						? sprintf( __( 'stock 第 %1$s 項：同一個規格 #%2$s的庫存一列只能調一次。', 'ys-mcp' ), $n, $vid )
						/* translators: %s: 第幾項 */
						: sprintf( __( 'stock 第 %s 項：同一個商品的庫存一列只能調一次。', 'ys-mcp' ), $n )
				);
				return;
			}
			$used[ $vid ] = true;
			$sp           = YSCartProductTools::plan_stock( array_intersect_key( $item, array_flip( [ 'variant_id', 'mode', 'delta', 'quantity', 'expected_stock' ] ) ) + [ 'product_id' => $id ] );
			if ( is_wp_error( $sp ) ) {
				$err( sprintf( /* translators: 1: 第幾項 2: 說明 */ __( 'stock 第 %1$s 項：%2$s', 'ys-mcp' ), $n, $sp->get_error_message() ) );
				return;
			}
			if ( 0 === $sp['delta'] ) {
				$plan['notes'][] = sprintf( /* translators: %s: 第幾項 */ __( 'stock 第 %s 項：數量不變，不會寫入。', 'ys-mcp' ), $n );
				continue;
			}
			$plan['stock'][]   = array_intersect_key( $item, array_flip( [ 'variant_id', 'mode', 'delta', 'quantity', 'expected_stock' ] ) );
			$plan['changes'][] = $vid > 0
				/* translators: 1: 規格 ID 2: 改之前 3: 改之後 */
				? sprintf( __( '庫存（規格 #%1$s）：%2$s → %3$s', 'ys-mcp' ), $vid, $sp['current'], $sp['current'] + $sp['delta'] )
				/* translators: 1: 改之前 2: 改之後 */
				: sprintf( __( '庫存（商品）：%1$s → %2$s', 'ys-mcp' ), $sp['current'], $sp['current'] + $sp['delta'] );
		}

		// 頁籤（product-tabs-update 的計畫）。
		if ( isset( $row['tabs'] ) ) {
			$tin      = (array) $row['tabs'];
			$baseline = (string) ( $tin['expected_baseline'] ?? '' );
			if ( '' === $baseline ) {
				if ( $strict || null === $plan['tabs_baseline'] ) {
					$err( sprintf( /* translators: %s: 商品 ID */ __( '改既有商品 #%s 的頁籤要帶 tabs.expected_baseline（預覽工具或 yscart-product-tabs-get 回的 baseline）。', 'ys-mcp' ), $id ) );
					return;
				}
				$plan['notes'][] = '執行時頁籤要帶 tabs.expected_baseline：' . $plan['tabs_baseline'] . '。';
				$baseline        = (string) $plan['tabs_baseline'];
			}
			$prep = YSCartTabTools::product_plan_input( array_intersect_key( $tin, array_flip( self::TAB_KEYS ) ) + [ 'product_id' => $id, 'expected_baseline' => $baseline ] );
			if ( is_wp_error( $prep ) ) {
				$err( sprintf( /* translators: %s: 說明 */ __( '頁籤：%s', 'ys-mcp' ), $prep->get_error_message() ) );
				return;
			}
			self::tab_changes( $plan, $prep );
		}

		// 上下架（product-status-update）。
		$status = isset( $row['status'] ) ? (string) $row['status'] : '';
		if ( '' !== $status && $status !== (string) $product->status ) {
			$plan['target_status'] = $status;
			$plan['changes'][]     = sprintf( /* translators: 1: 改之前 2: 改之後 */ __( '狀態：%1$s → %2$s', 'ys-mcp' ), (string) $product->status, $status );
			if ( 'publish' === $status ) {
				$plan['approve'][] = "第 {$plan['index']} 列把商品 #{$id} 上架";
				foreach ( YSCartProductTools::publish_preview_rows( $product, 'variable' === (string) $product->type ? YSCartProductTools::variant_rows( $id ) : [] ) as $k => $r ) {
					if ( $k > 0 ) {
						$plan['changes'][] = sprintf( /* translators: 1: 名稱（例如價格） 2: 內容 */ __( '上架時的%1$s：%2$s', 'ys-mcp' ), (string) $r['label'], (string) $r['value'] );
					}
				}
			}
		} elseif ( '' !== $status ) {
			$plan['notes'][] = sprintf( /* translators: %s: 狀態代號 */ __( '商品已經是 %s，狀態不變。', 'ys-mcp' ), $status );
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
			$err( sprintf( /* translators: %s: 商品 ID */ __( '這一列對到商品 #%s，但沒有要改的欄位。', 'ys-mcp' ), $id ) );
		}
		if ( 'update' === ( $plan['steps'][0] ?? '' ) && ! YSCartProductForm::has_status( (string) $product->status ) ) {
			if ( null === $plan['target_status'] ) {
				$err( sprintf( /* translators: 1: 商品 ID 2: 狀態不能存的說明（完整的一句） */ __( '商品 #%1$s 的%2$s請在這一列加 status（draft 或 publish），或先用 yscart-product-status-update 改狀態。', 'ys-mcp' ), $id, YSCartProductForm::status_text( (string) $product->status ) ) );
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
				$bad = YSCartMedia::precheck( $row['image'], __( '主圖', 'ys-mcp' ) );
				if ( null !== $bad ) {
					$err( $bad->get_error_message() );
					return false;
				}
			}
		}
		if ( array_key_exists( 'gallery', $row ) ) {
			$list = array_values( (array) $row['gallery'] );
			if ( count( $list ) > 20 ) {
				$err( sprintf( /* translators: %s: 張數 */ __( '圖庫最多 %s 張。', 'ys-mcp' ), 20 ) );
				return false;
			}
			foreach ( $list as $k => $item ) {
				$bad = YSCartMedia::precheck( $item, sprintf( /* translators: %s: 第幾張 */ __( '圖庫第 %s 張', 'ys-mcp' ), $k + 1 ) );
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
			$plan['changes'][] = null === $img || '' === $img ? __( '主圖：移除', 'ys-mcp' ) : sprintf( /* translators: 1: 欄位、2: 內容 */ __( '%1$s：%2$s', 'ys-mcp' ), __( '主圖', 'ys-mcp' ), self::image_text( $img ) );
		}
		if ( array_key_exists( 'gallery', $plan['media'] ) ) {
			$all               = $plan['media']['gallery'];
			$plan['changes'][] = [] === $all
				? __( '圖庫（整組取代）：清空', 'ys-mcp' )
				/* translators: 1: 幾張 2: 前幾張圖片 */
				: sprintf( __( '圖庫（整組取代）：%1$s 張：%2$s', 'ys-mcp' ), count( $all ), implode( __( '、', 'ys-mcp' ), array_map( [ self::class, 'image_text' ], array_slice( $all, 0, 5 ) ) ) . ( count( $all ) > 5 ? '…' : '' ) );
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
			$plan['changes'][] = sprintf( /* translators: 1: 名稱 2: 內容 */ __( '頁籤 %1$s：%2$s', 'ys-mcp' ), (string) $r['label'], (string) $r['value'] );
		}
		foreach ( $parts['warnings'] as $w ) {
			$plan['notes'][] = sprintf( /* translators: %s: 說明 */ __( '頁籤：%s', 'ys-mcp' ), (string) $w );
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
			$bits = [ '' === (string) ( $v['price'] ?? '' ) ? sprintf( /* translators: %s: 金額 */ __( '價格同商品 %s', 'ys-mcp' ), YSCartFormOps::show( $base ) ) : sprintf( /* translators: %s: 金額 */ __( '價格 %s', 'ys-mcp' ), YSCartFormOps::show( $v['price'] ) ) ];
			$sale = YSCartForm::scalar( $v['sale_price'] ?? null );
			if ( '' !== $sale . YSCartImportNew::period( $v ) ) {
				$bits[] = sprintf( /* translators: %s: 金額（後面可能接特價期間） */ __( '特價 %s', 'ys-mcp' ), YSCartFormOps::show( $sale ) . YSCartImportNew::period( $v ) );
			}
			$bits[] = sprintf( /* translators: %s: 數量 */ __( '庫存 %s', 'ys-mcp' ), isset( $v['stock_qty'] ) ? (string) (int) $v['stock_qty'] : __( '不管理', 'ys-mcp' ) );
			if ( '' !== (string) ( $v['sku'] ?? '' ) ) {
				$bits[] = 'SKU ' . (string) $v['sku'];
			}
			$out[] = sprintf( /* translators: 1: 規格的屬性 2: 價格、庫存 */ __( '%1$s（%2$s）', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $attrs ), implode( __( '、', 'ys-mcp' ), $bits ) . YSCartImportNew::extras( $v ) );
		}
		return implode( __( '；', 'ys-mcp' ), $out ) . ( count( $variants ) > 50 ? sprintf( /* translators: %s: 幾個規格 */ __( '…共 %s 個', 'ys-mcp' ), count( $variants ) ) : '' );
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
		return is_int( $img ) || ( is_string( $img ) && ctype_digit( $img ) ) ? sprintf( /* translators: %s: 附件 ID */ __( '媒體庫 #%s', 'ys-mcp' ), (int) $img ) : mb_substr( (string) $img, 0, 120 );
	}

	/**
	 * 欄位的顯示名稱。
	 *
	 * @param string $field 表單欄位名。
	 */
	private static function label( string $field ): string {
		$name = self::field_name( $field );
		return null !== $name ? sprintf( /* translators: 1: 名稱 2: 代號 */ __( '%1$s（%2$s）', 'ys-mcp' ), $name, $field ) : $field;
	}

	/**
	 * 預覽用的欄位名稱（1.8.0：目前畫面的語言）；沒有列的回 null。
	 *
	 * @param string $field 表單欄位名。
	 */
	private static function field_name( string $field ): ?string {
		return match ( $field ) {
			'title'               => __( '名稱', 'ys-mcp' ),
			'slug'                => __( '網址代稱', 'ys-mcp' ),
			'description'         => __( '描述', 'ys-mcp' ),
			'short_description'   => __( '短描述', 'ys-mcp' ),
			'sku'                 => 'SKU',
			'seo_title'           => __( 'SEO 標題', 'ys-mcp' ),
			'seo_description'     => __( 'SEO 描述', 'ys-mcp' ),
			'og_title'            => __( '分享標題', 'ys-mcp' ),
			'og_description'      => __( '分享描述', 'ys-mcp' ),
			'og_image_url'        => __( '分享圖片', 'ys-mcp' ),
			'is_featured'         => __( '精選', 'ys-mcp' ),
			'sort_order'          => __( '排序', 'ys-mcp' ),
			'low_stock_threshold' => __( '低庫存門檻', 'ys-mcp' ),
			'weight'              => __( '重量', 'ys-mcp' ),
			'length'              => __( '長', 'ys-mcp' ),
			'width'               => __( '寬', 'ys-mcp' ),
			'height'              => __( '高', 'ys-mcp' ),
			'is_virtual'          => __( '虛擬商品', 'ys-mcp' ),
			'no_coupon'           => __( '不能用優惠券', 'ys-mcp' ),
			'no_discount'         => __( '不參加折扣', 'ys-mcp' ),
			'no_credit'           => __( '不能用購物金', 'ys-mcp' ),
			'category_ids[]'      => YSAdminUi::pick( __( '分類|商品', 'ys-mcp' ) ),
			'robots_directives[]' => __( '搜尋引擎指令', 'ys-mcp' ),
			'price'               => __( '原價', 'ys-mcp' ),
			'sale_price'          => __( '特價', 'ys-mcp' ),
			'sale_price_from'     => __( '特價開始', 'ys-mcp' ),
			'sale_price_to'       => __( '特價結束', 'ys-mcp' ),
			'stock_qty'           => __( '庫存', 'ys-mcp' ),
			'type'                => __( '類型', 'ys-mcp' ),
			default => null,
		};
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
