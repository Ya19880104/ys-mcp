<?php
/**
 * woocommerce 工具包：商品（列、讀、改文案、改庫存、改價格）
 *
 * 一律經 WC 物件 API（wc_get_products、wc_get_product、setter→save、wc_update_product_stock），不直接寫資料表。
 *
 * @package YangSheep\MCP\Tools\WooCommerce
 */

namespace YangSheep\MCP\Tools\WooCommerce;

use YangSheep\MCP\Tools\Core\YSBlockTools;

defined( 'ABSPATH' ) || exit;

final class YSWooProductTools {

	/** 清單可篩的狀態。 */
	private const LIST_STATUSES = [ 'publish', 'draft', 'pending', 'private' ];

	/** 單一商品回傳的變體上限。 */
	private const MAX_VARIATIONS = 100;

	/** 文案欄位上限（字數）。 */
	private const MAX_NAME        = 200;
	private const MAX_DESCRIPTION = 50000;

	/**
	 * 清單的一筆。
	 *
	 * @param \WC_Product $p 商品。
	 * @return array<string, mixed>
	 */
	private static function summary( \WC_Product $p ): array {
		return [
			'id'             => $p->get_id(),
			'name'           => $p->get_name(),
			'type'           => $p->get_type(),
			'status'         => $p->get_status(),
			'sku'            => $p->get_sku(),
			'price'          => (string) $p->get_price(),
			'regular_price'  => (string) $p->get_regular_price(),
			'sale_price'     => (string) $p->get_sale_price(),
			'stock_status'   => $p->get_stock_status(),
			'manage_stock'   => $p->get_manage_stock(),
			'stock_quantity' => $p->get_stock_quantity(),
			'permalink'      => $p->get_permalink(),
		];
	}

	/**
	 * products-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_products( $input = null ): array {
		[ $page, $per_page ] = YSWooHelper::paging( $input );
		$status              = YSWooHelper::str_arg( $input, 'status', 'any' );
		$args                = [
			'paginate' => true,
			'limit'    => $per_page,
			'page'     => $page,
			'status'   => in_array( $status, self::LIST_STATUSES, true ) ? $status : self::LIST_STATUSES,
			'orderby'  => in_array( YSWooHelper::str_arg( $input, 'orderby' ), [ 'date', 'modified', 'title', 'id', 'menu_order', 'price' ], true ) ? YSWooHelper::str_arg( $input, 'orderby' ) : 'date',
			'order'    => 'asc' === strtolower( YSWooHelper::str_arg( $input, 'order' ) ) ? 'ASC' : 'DESC',
		];
		foreach ( [ 'type', 'stock_status', 'sku' ] as $key ) {
			$value = YSWooHelper::str_arg( $input, $key );
			if ( '' !== $value ) {
				$args[ $key ] = $value;
			}
		}
		$category = YSWooHelper::str_arg( $input, 'category' );
		if ( '' !== $category ) {
			$args['category'] = [ $category ];
		}
		$search = YSWooHelper::str_arg( $input, 'search' );
		if ( '' !== $search ) {
			$args['s'] = mb_substr( $search, 0, 100 );
		}
		$result = wc_get_products( $args );
		$items  = [];
		foreach ( (array) $result->products as $product ) {
			if ( $product instanceof \WC_Product ) {
				$items[] = self::summary( $product );
			}
		}
		return YSWooHelper::page_out( $items, (int) $result->total, $page, $per_page );
	}

	/**
	 * product-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_product( $input = null ) {
		$product = YSWooPermission::resolve_product( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$out = self::summary( $product ) + [
			'parent_id'         => $product->get_parent_id(),
			'description'       => $product->get_description(),
			'short_description' => $product->get_short_description(),
			'catalog_visibility' => $product->get_catalog_visibility(),
			'date_on_sale_from' => YSWooHelper::date_out( $product->get_date_on_sale_from() ),
			'date_on_sale_to'   => YSWooHelper::date_out( $product->get_date_on_sale_to() ),
			'categories'        => self::terms( $product->get_category_ids(), 'product_cat' ),
			'tags'              => self::terms( $product->get_tag_ids(), 'product_tag' ),
			'images'            => self::images( $product ),
			'attributes'        => self::attributes( $product ),
			'date_modified'     => YSWooHelper::date_out( $product->get_date_modified() ),
		];
		if ( $product->is_type( 'variable' ) ) {
			$children            = $product->get_children();
			$out['variations']   = [];
			$out['variations_total'] = count( $children );
			foreach ( array_slice( $children, 0, self::MAX_VARIATIONS ) as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( $variation instanceof \WC_Product_Variation ) {
					$out['variations'][] = [
						'id'             => $variation->get_id(),
						'attributes'     => $variation->get_attributes(),
						'sku'            => $variation->get_sku(),
						'regular_price'  => (string) $variation->get_regular_price(),
						'sale_price'     => (string) $variation->get_sale_price(),
						'stock_status'   => $variation->get_stock_status(),
						'manage_stock'   => $variation->get_manage_stock(),
						'stock_quantity' => $variation->get_stock_quantity(),
						'date_modified'  => YSWooHelper::date_out( $variation->get_date_modified() ),
					];
				}
			}
		}
		return $out;
	}

	/**
	 * 分類或標籤的摘要。
	 *
	 * @param int[]  $ids      term ID。
	 * @param string $taxonomy 分類法。
	 * @return array<int, array<string, mixed>>
	 */
	private static function terms( array $ids, string $taxonomy ): array {
		$out = [];
		foreach ( $ids as $id ) {
			$term = get_term( (int) $id, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				$out[] = [
					'id'   => $term->term_id,
					'name' => $term->name,
					'slug' => $term->slug,
				];
			}
		}
		return $out;
	}

	/**
	 * 商品圖片（主圖＋圖庫）。
	 *
	 * @param \WC_Product $product 商品。
	 * @return array<int, array<string, mixed>>
	 */
	private static function images( \WC_Product $product ): array {
		$out = [];
		$ids = array_filter( array_merge( [ (int) $product->get_image_id() ], array_map( 'intval', $product->get_gallery_image_ids() ) ) );
		foreach ( array_unique( $ids ) as $id ) {
			$url = wp_get_attachment_url( $id );
			if ( $url ) {
				$out[] = [
					'id'  => $id,
					'url' => $url,
					'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
				];
			}
		}
		return $out;
	}

	/**
	 * 商品屬性摘要。
	 *
	 * @param \WC_Product $product 商品。
	 * @return array<int, array<string, mixed>>
	 */
	private static function attributes( \WC_Product $product ): array {
		$out = [];
		foreach ( $product->get_attributes() as $key => $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute ) {
				$out[] = [
					'name'      => $attribute->get_name(),
					'label'     => wc_attribute_label( $attribute->get_name(), $product ),
					'options'   => $attribute->is_taxonomy() ? wc_get_product_terms( $product->get_id(), $attribute->get_name(), [ 'fields' => 'names' ] ) : $attribute->get_options(),
					'variation' => $attribute->get_variation(),
				];
			} elseif ( is_string( $attribute ) ) {
				$out[] = [
					'name'  => (string) $key,
					'value' => $attribute,
				];
			}
		}
		return $out;
	}

	/**
	 * product-update：只改文案與分類標籤。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_product( $input = null ) {
		$product = YSWooPermission::resolve_product( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		$lock = YSWooHelper::check_modified( YSWooHelper::str_arg( $input, 'expected_modified' ), $product->get_date_modified() );
		if ( true !== $lock ) {
			return $lock;
		}
		$fields  = [ 'name', 'description', 'short_description', 'category_ids', 'tag_ids' ];
		$changed = array_values( array_filter( $fields, static fn( string $f ): bool => YSWooHelper::has( $input, $f ) ) );
		if ( [] === $changed ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '沒有要改的欄位：name、description、short_description、category_ids、tag_ids 至少給一個。' );
		}
		if ( $product->is_type( 'variation' ) && ( YSWooHelper::has( $input, 'category_ids' ) || YSWooHelper::has( $input, 'tag_ids' ) || YSWooHelper::has( $input, 'name' ) || YSWooHelper::has( $input, 'short_description' ) ) ) {
			return new \WP_Error( 'ys_mcp_variation_fields', '變體只能改 description；名稱、短描述、分類標籤請改父商品 #' . $product->get_parent_id() . '。' );
		}

		$warnings = [];
		if ( YSWooHelper::has( $input, 'name' ) ) {
			// 0.3.0-beta.9：不安全的 HTML 拒收（不靠 sanitize_text_field 偷偷拿掉；原本的名稱就有的照收）。
			// 0.3.0-beta.10：WooCommerce 存檔經 wp_update_post（會拿掉反斜線），原樣與拿掉反斜線後都查。
			$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_stored( YSWooHelper::str_arg( $input, 'name' ), (string) $product->get_name( 'edit' ), 'name' );
			if ( is_wp_error( $unsafe ) ) {
				return $unsafe;
			}
			$name = sanitize_text_field( YSWooHelper::str_arg( $input, 'name' ) );
			if ( '' === $name || mb_strlen( $name ) > self::MAX_NAME ) {
				return new \WP_Error( 'ys_mcp_bad_name', '商品名稱不能空白，最多 ' . self::MAX_NAME . ' 字。' );
			}
			$product->set_name( $name );
		}
		foreach ( [ 'description', 'short_description' ] as $field ) {
			if ( ! YSWooHelper::has( $input, $field ) ) {
				continue;
			}
			$html = is_string( $input[ $field ] ) ? $input[ $field ] : '';
			if ( mb_strlen( $html ) > self::MAX_DESCRIPTION ) {
				return new \WP_Error( 'ys_mcp_too_long', $field . ' 太長（上限 ' . self::MAX_DESCRIPTION . ' 字）。' );
			}
			// 0.3.0-beta.10：WooCommerce 的資料存放層用 wp_update_post 存描述（不先加反斜線，存進去的是 wp_unslash 之後的樣子；
			// 變體描述經 update_post_meta 也一樣），原樣與拿掉反斜線後都查（`o\nerror` 拿掉反斜線就是 onerror）。
			$bad = YSWooHelper::html_violation( $html ) ?? YSWooHelper::html_violation( (string) wp_unslash( $html ) );
			if ( null !== $bad ) {
				return new \WP_Error( 'unsafe_html', $field . ' ' . $bad . '。' );
			}
			// 0.3.0-beta.8：描述是 post_content／post_excerpt，有區塊標記時跟 post-create 一樣逐區塊檢查（存檔之前就擋）。
			// 0.3.0-beta.9：check_content 先跑不安全 HTML 檢查（YSHtmlGuard，照 HTML 規格解析，擋實體編碼這類 html_violation 的正則看不到的寫法）；
			// 既有商品跟原值比。
			$old    = $product->get_id() > 0 ? (string) ( 'description' === $field ? $product->get_description( 'edit' ) : $product->get_short_description( 'edit' ) ) : '';
			$blocks = YSBlockTools::check_content(
				$html,
				[
					'field'  => $field,
					'old'    => $old,
					'update' => '' !== $old,
				]
			);
			if ( is_wp_error( $blocks ) ) {
				return $blocks;
			}
			$warnings = array_merge( $warnings, $blocks['warnings'] );
			$stored   = \YangSheep\MCP\Security\YSHtmlGuard::check_stored( $html, $old, $field );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}
			if ( ! current_user_can( 'unfiltered_html' ) ) {
				$clean = wp_kses_post( $html );
				if ( $clean !== $html ) {
					$warnings[] = $field . ' 有部分 HTML 被 WordPress 過濾掉（綁定帳號沒有 unfiltered_html）。';
					// 0.3.0-beta.10：過濾後的結果才是要存的，再查一次（含拿掉反斜線後）。
					$again = \YangSheep\MCP\Security\YSHtmlGuard::check_stored( $clean, $old, $field );
					if ( is_wp_error( $again ) ) {
						return $again;
					}
				}
				$html = $clean;
			}
			'description' === $field ? $product->set_description( $html ) : $product->set_short_description( $html );
		}
		foreach ( [ 'category_ids' => 'product_cat', 'tag_ids' => 'product_tag' ] as $field => $taxonomy ) {
			if ( ! YSWooHelper::has( $input, $field ) ) {
				continue;
			}
			$ids = self::existing_terms( $input[ $field ], $taxonomy );
			if ( is_wp_error( $ids ) ) {
				return $ids;
			}
			'category_ids' === $field ? $product->set_category_ids( $ids ) : $product->set_tag_ids( $ids );
		}

		$product->save();
		$fresh = wc_get_product( $product->get_id() );
		return [
			'product_id'    => $product->get_id(),
			'changed'       => $changed,
			'date_modified' => $fresh instanceof \WC_Product ? YSWooHelper::date_out( $fresh->get_date_modified() ) : null,
			'warnings'      => $warnings,
		];
	}

	/**
	 * 檢查 term ID 都存在於該分類法。
	 *
	 * @param mixed  $raw      ID 清單。
	 * @param string $taxonomy 分類法。
	 * @return int[]|\WP_Error
	 */
	private static function existing_terms( $raw, string $taxonomy ) {
		$ids = [];
		foreach ( (array) $raw as $id ) {
			$id   = is_numeric( $id ) ? (int) $id : 0;
			$term = $id > 0 ? get_term( $id, $taxonomy ) : null;
			if ( ! $term instanceof \WP_Term ) {
				return new \WP_Error( 'ys_mcp_bad_term', '分類或標籤 #' . $id . ' 不存在於 ' . $taxonomy . '。請先用 core 的 terms-list（taxonomy=' . $taxonomy . '）查 ID。' );
			}
			$ids[] = $id;
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * product-stock-update：set／increase／decrease。set 要帶目前數量防覆蓋。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_stock( $input = null ) {
		$product = YSWooPermission::resolve_product( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		if ( ! $product->managing_stock() || ( $product->is_type( 'variation' ) && 'parent' === $product->get_manage_stock() ) ) {
			return new \WP_Error( 'ys_mcp_stock_not_managed', '這個商品沒有開「管理庫存」（或變體跟著父商品管理），不能用這個工具改數量；請使用者到後台開啟後再試。' );
		}
		$operation = YSWooHelper::str_arg( $input, 'operation' );
		if ( ! in_array( $operation, [ 'set', 'increase', 'decrease' ], true ) ) {
			return new \WP_Error( 'ys_mcp_bad_operation', 'operation 只能是 set、increase、decrease。' );
		}
		$raw = $input['quantity'] ?? null;
		if ( ! is_int( $raw ) && ! ( is_string( $raw ) && ctype_digit( $raw ) ) ) {
			return new \WP_Error( 'ys_mcp_bad_quantity', 'quantity 必須是 0 以上的整數。' );
		}
		$quantity = (int) $raw;
		if ( 'set' !== $operation && $quantity <= 0 ) {
			return new \WP_Error( 'ys_mcp_bad_quantity', 'increase／decrease 的 quantity 必須大於 0。' );
		}
		$before = $product->get_stock_quantity();
		if ( 'set' === $operation ) {
			if ( ! YSWooHelper::has( $input, 'expected_quantity' ) || ! is_numeric( $input['expected_quantity'] ) ) {
				return new \WP_Error( 'ys_mcp_missing_lock', 'operation=set 要帶 expected_quantity（目前庫存，用 product-get 讀）；不想帶就改用 increase／decrease。' );
			}
			if ( (int) $input['expected_quantity'] !== (int) $before ) {
				return new \WP_Error( 'stock_changed', '庫存在你讀取之後變了（目前 ' . (int) $before . '，你帶的是 ' . (int) $input['expected_quantity'] . '），可能剛好有人下單。請重讀後再決定。' );
			}
		}
		$after = wc_update_product_stock( $product, $quantity, $operation );
		if ( false === $after || null === $after ) {
			return new \WP_Error( 'ys_mcp_stock_failed', '庫存沒有更新成功。' );
		}
		$fresh = wc_get_product( $product->get_id() );
		return [
			'product_id'     => $product->get_id(),
			'operation'      => $operation,
			'quantity'       => $quantity,
			'stock_before'   => $before,
			'stock_quantity' => $fresh instanceof \WC_Product ? $fresh->get_stock_quantity() : $after,
			'stock_status'   => $fresh instanceof \WC_Product ? $fresh->get_stock_status() : '',
		];
	}

	/**
	 * product-price-update：原價、特價、特價期間。可變商品要改變體。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_price( $input = null ) {
		$plan = self::plan_price( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$product = $plan['product'];
		$regular = $plan['regular'];
		$sale    = $plan['sale'];
		$dates   = $plan['dates'];
		$before  = $plan['before'];
		$product->set_regular_price( $regular );
		$product->set_sale_price( $sale );
		if ( array_key_exists( 'sale_from', $dates ) ) {
			$product->set_date_on_sale_from( '' === $dates['sale_from'] ? null : $dates['sale_from'] . ' 00:00:00' );
		}
		if ( array_key_exists( 'sale_to', $dates ) ) {
			$product->set_date_on_sale_to( '' === $dates['sale_to'] ? null : $dates['sale_to'] . ' 23:59:59' );
		}
		$product->save();

		$fresh = wc_get_product( $product->get_id() );
		if ( ! $fresh instanceof \WC_Product || (string) $fresh->get_regular_price() !== $regular || (string) $fresh->get_sale_price() !== $sale ) {
			return new \WP_Error( 'ys_mcp_verify_failed', '價格存檔後讀回不一致，請到後台確認這個商品的價格。' );
		}
		return [
			'product_id'    => $fresh->get_id(),
			'before'        => $before,
			'regular_price' => (string) $fresh->get_regular_price(),
			'sale_price'    => (string) $fresh->get_sale_price(),
			'price'         => (string) $fresh->get_price(),
			'sale_from'     => YSWooHelper::date_out( $fresh->get_date_on_sale_from() ),
			'sale_to'       => YSWooHelper::date_out( $fresh->get_date_on_sale_to() ),
			'date_modified' => YSWooHelper::date_out( $fresh->get_date_modified() ),
		];
	}

	/**
	 * product-price-update 的核准前驗證（核心在開單前與每次執行前呼叫；update_price 自己也會再驗）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_price( $input = null ) {
		$plan = self::plan_price( $input );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * product-price-update 的核准單預覽：商品、原價與特價改之前／改之後、特價期間（唯讀）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_price( $input = null ) {
		$plan = self::plan_price( $input );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$product = $plan['product'];
		$show    = static fn( string $v ): string => '' === $v ? __( '（未設定）', 'ys-mcp' ) : $v;
		$rows    = [
			[ 'label' => __( '商品', 'ys-mcp' ), 'value' => '' !== (string) $product->get_sku() ? sprintf( /* translators: 1: ID 2: 名稱 3: SKU */ __( '#%1$s「%2$s」（SKU %3$s）', 'ys-mcp' ), $product->get_id(), $product->get_name(), $product->get_sku() ) : sprintf( /* translators: 1: ID 2: 名稱 */ __( '#%1$s「%2$s」', 'ys-mcp' ), $product->get_id(), $product->get_name() ) ],
			[ 'label' => __( '原價', 'ys-mcp' ), 'value' => $show( $plan['before']['regular_price'] ) . ' → ' . $show( $plan['regular'] ), 'tone' => $plan['before']['regular_price'] === $plan['regular'] ? 'normal' : 'warning' ],
			[ 'label' => __( '特價', 'ys-mcp' ), 'value' => $show( $plan['before']['sale_price'] ) . ' → ' . $show( $plan['sale'] ), 'tone' => $plan['before']['sale_price'] === $plan['sale'] ? 'normal' : 'warning' ],
		];
		$before_dates = [
			'sale_from' => YSWooHelper::date_out( $product->get_date_on_sale_from() ),
			'sale_to'   => YSWooHelper::date_out( $product->get_date_on_sale_to() ),
		];
		foreach ( [ 'sale_from' => __( '特價開始', 'ys-mcp' ), 'sale_to' => __( '特價結束', 'ys-mcp' ) ] as $field => $label ) {
			if ( array_key_exists( $field, $plan['dates'] ) ) {
				$rows[] = [ 'label' => $label, 'value' => $show( (string) ( $before_dates[ $field ] ?? '' ) ) . ' → ' . $show( (string) $plan['dates'][ $field ] ) ];
			}
		}
		$warnings = [];
		if ( '' !== $plan['regular'] && 0 === YSWooHelper::money_cmp( $plan['regular'], '0' ) && '' === $plan['sale'] ) {
			$warnings[] = __( '原價是 0、沒有特價：顧客可以免費購買。', 'ys-mcp' );
		}
		return [
			'summary'  => sprintf( /* translators: 1: ID 2: 改前原價 3: 改後原價 4: 改前特價 5: 改後特價 */ __( '商品 #%1$s：原價 %2$s → %3$s；特價 %4$s → %5$s', 'ys-mcp' ), $product->get_id(), $show( $plan['before']['regular_price'] ), $show( $plan['regular'] ), $show( $plan['before']['sale_price'] ), $show( $plan['sale'] ) ),
			'rows'     => $rows,
			'warnings' => $warnings,
		];
	}

	/**
	 * product-price-update 的檢查與要寫的值（驗證、預覽、執行共用；只讀，不呼叫 setter）。
	 *
	 * @param mixed $input 輸入。
	 * @return array{product: \WC_Product, regular: string, sale: string, dates: array<string, string>, before: array<string, string>}|\WP_Error
	 */
	private static function plan_price( $input ) {
		$product = YSWooPermission::resolve_product( $input );
		if ( is_wp_error( $product ) ) {
			return $product;
		}
		if ( $product->is_type( [ 'variable', 'grouped' ] ) ) {
			return new \WP_Error( 'ys_mcp_price_on_parent', '這是' . ( $product->is_type( 'variable' ) ? '可變商品' : '組合商品' ) . '，價格在變體（或子商品）上；請先用 product-get 找變體 ID 再改。' );
		}
		$lock = YSWooHelper::check_modified( YSWooHelper::str_arg( $input, 'expected_modified' ), $product->get_date_modified() );
		if ( true !== $lock ) {
			return $lock;
		}
		$fields = [ 'regular_price', 'sale_price', 'sale_from', 'sale_to' ];
		if ( [] === array_filter( $fields, static fn( string $f ): bool => YSWooHelper::has( $input, $f ) ) ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', 'regular_price、sale_price、sale_from、sale_to 至少給一個。' );
		}

		$regular = (string) $product->get_regular_price();
		$sale    = (string) $product->get_sale_price();
		if ( YSWooHelper::has( $input, 'regular_price' ) ) {
			$regular = YSWooHelper::decimal( $input['regular_price'] ) ?? '';
			if ( '' === $regular ) {
				return new \WP_Error( 'ys_mcp_bad_price', 'regular_price 要是 0 以上的金額字串，例如 "1200" 或 "99.5"。' );
			}
		}
		if ( YSWooHelper::has( $input, 'sale_price' ) ) {
			$raw = $input['sale_price'];
			if ( '' === $raw || null === $raw ) {
				$sale = '';
			} else {
				$sale = YSWooHelper::decimal( $raw ) ?? '';
				if ( '' === $sale ) {
					return new \WP_Error( 'ys_mcp_bad_price', 'sale_price 要是 0 以上的金額字串；空字串＝取消特價。' );
				}
			}
		}
		if ( '' !== $sale && ( '' === $regular || YSWooHelper::money_cmp( $sale, $regular ) >= 0 ) ) {
			return new \WP_Error( 'ys_mcp_sale_not_lower', '特價（' . $sale . '）必須低於原價（' . ( '' === $regular ? '未設定' : $regular ) . '）。' );
		}

		$dates = [];
		foreach ( [ 'sale_from', 'sale_to' ] as $field ) {
			if ( ! YSWooHelper::has( $input, $field ) ) {
				continue;
			}
			$value = is_string( $input[ $field ] ) ? trim( $input[ $field ] ) : '';
			if ( '' !== $value && null === YSWooHelper::ymd( $value ) ) {
				return new \WP_Error( 'ys_mcp_bad_date', $field . ' 要是 YYYY-MM-DD（網站時區）；空字串＝清除。' );
			}
			$dates[ $field ] = $value;
		}
		if ( isset( $dates['sale_from'], $dates['sale_to'] ) && '' !== $dates['sale_from'] && '' !== $dates['sale_to'] && $dates['sale_from'] > $dates['sale_to'] ) {
			return new \WP_Error( 'ys_mcp_bad_date', '特價開始日不能晚於結束日。' );
		}

		return [
			'product' => $product,
			'regular' => $regular,
			'sale'    => $sale,
			'dates'   => $dates,
			'before'  => [
				'regular_price' => (string) $product->get_regular_price(),
				'sale_price'    => (string) $product->get_sale_price(),
			],
		];
	}
}
