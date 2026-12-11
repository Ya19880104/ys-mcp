<?php
/**
 * woocommerce 工具包：優惠券（列、讀、新增或修改）
 *
 * 優惠券不受 HPOS 影響（仍是 shop_coupon 文章），一律經 WC_Coupon 物件讀寫。不提供刪除。
 *
 * @package YangSheep\MCP\Tools\WooCommerce
 */

namespace YangSheep\MCP\Tools\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class YSWooCouponTools {

	/** 清單列出的狀態。 */
	private const LIST_STATUSES = [ 'publish', 'draft', 'pending', 'private', 'future' ];

	/** 商品 ID 清單上限。 */
	private const MAX_PRODUCT_IDS = 200;

	/**
	 * 一張優惠券的摘要。
	 *
	 * @param \WC_Coupon $coupon 優惠券。
	 * @param bool       $full   單筆讀取（多回商品與限制清單）。
	 * @return array<string, mixed>
	 */
	private static function describe( \WC_Coupon $coupon, bool $full ): array {
		$emails = (array) $coupon->get_email_restrictions();
		$out    = [
			'id'                   => $coupon->get_id(),
			'code'                 => $coupon->get_code(),
			'status'               => (string) get_post_status( $coupon->get_id() ),
			'discount_type'        => $coupon->get_discount_type(),
			'amount'               => YSWooHelper::money( $coupon->get_amount() ),
			'usage_count'          => $coupon->get_usage_count(),
			'usage_limit'          => $coupon->get_usage_limit(),
			'usage_limit_per_user' => $coupon->get_usage_limit_per_user(),
			'date_expires'         => YSWooHelper::date_out( $coupon->get_date_expires() ),
			'minimum_amount'       => (string) $coupon->get_minimum_amount(),
			'maximum_amount'       => (string) $coupon->get_maximum_amount(),
			'individual_use'       => $coupon->get_individual_use(),
			'free_shipping'        => $coupon->get_free_shipping(),
			'restrictions'         => [
				'product_ids'           => count( $coupon->get_product_ids() ),
				'excluded_product_ids'  => count( $coupon->get_excluded_product_ids() ),
				'product_categories'    => count( $coupon->get_product_categories() ),
				'excluded_categories'   => count( $coupon->get_excluded_product_categories() ),
				'email_restrictions'    => count( $emails ),
			],
			'date_modified'        => YSWooHelper::date_out( $coupon->get_date_modified() ),
		];
		if ( $full ) {
			$out['product_ids']          = array_map( 'intval', $coupon->get_product_ids() );
			$out['excluded_product_ids'] = array_map( 'intval', $coupon->get_excluded_product_ids() );
			$out['product_categories']   = array_map( 'intval', $coupon->get_product_categories() );
			$out['excluded_categories']  = array_map( 'intval', $coupon->get_excluded_product_categories() );
			// 限定 Email 是顧客個資：單筆也只給網域。
			$out['email_restrictions'] = array_values( array_unique( array_map( [ YSWooHelper::class, 'mask_email' ], array_map( 'strval', $emails ) ) ) );
			$out['description']        = $coupon->get_description();
		}
		return $out;
	}

	/**
	 * coupons-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_coupons( $input = null ): array {
		[ $page, $per_page ] = YSWooHelper::paging( $input );
		$args                = [
			'post_type'      => 'shop_coupon',
			'post_status'    => self::LIST_STATUSES,
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC',
		];
		$search = YSWooHelper::str_arg( $input, 'search' );
		if ( '' !== $search ) {
			$args['s'] = mb_substr( $search, 0, 100 );
		}
		$query = new \WP_Query( $args );
		$items = [];
		foreach ( $query->posts as $id ) {
			$coupon = new \WC_Coupon( (int) $id );
			if ( $coupon->get_id() > 0 ) {
				$items[] = self::describe( $coupon, false );
			}
		}
		return YSWooHelper::page_out( $items, (int) $query->found_posts, $page, $per_page );
	}

	/**
	 * coupon-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_coupon( $input = null ) {
		$id = YSWooPermission::coupon_id( $input );
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_coupon_not_found', '找不到這張優惠券。' );
		}
		return self::describe( new \WC_Coupon( $id ), true );
	}

	/**
	 * 商品 ID 清單驗證（都要是存在的商品或變體）。
	 *
	 * @param mixed  $raw   清單。
	 * @param string $field 欄位名（訊息用）。
	 * @return int[]|\WP_Error
	 */
	private static function product_ids( $raw, string $field ) {
		$ids = [];
		foreach ( (array) $raw as $id ) {
			$id = is_numeric( $id ) ? (int) $id : 0;
			if ( $id <= 0 || ! in_array( get_post_type( $id ), [ 'product', 'product_variation' ], true ) ) {
				return new \WP_Error( 'ys_mcp_bad_product_ids', $field . ' 裡的 #' . $id . ' 不是商品。' );
			}
			$ids[] = $id;
		}
		if ( count( $ids ) > self::MAX_PRODUCT_IDS ) {
			return new \WP_Error( 'ys_mcp_bad_product_ids', $field . ' 最多 ' . self::MAX_PRODUCT_IDS . ' 個。' );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * coupon-upsert：沒有 coupon_id＝新增；有＝修改（要 expected_modified）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function upsert_coupon( $input = null ) {
		$prepared = self::prepare_coupon( $input );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$coupon   = $prepared['coupon'];
		$creating = $prepared['creating'];

		$saved_id = $coupon->save();
		if ( $saved_id <= 0 ) {
			return new \WP_Error( 'ys_mcp_coupon_save_failed', '優惠券沒有存成功。' );
		}
		$fresh = new \WC_Coupon( $saved_id );
		if ( $fresh->get_code() !== $coupon->get_code() || 0 !== YSWooHelper::money_cmp( (string) $fresh->get_amount(), (string) $coupon->get_amount() ) ) {
			return new \WP_Error( 'ys_mcp_verify_failed', '優惠券存檔後讀回不一致，請到後台確認 #' . $saved_id . '。' );
		}
		return [
			'created' => $creating,
			'coupon'  => self::describe( $fresh, true ),
		];
	}

	/**
	 * coupon-upsert 的核准前驗證（upsert_coupon 自己也會再驗）：在記憶體裡套用全部欄位，不存檔。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_upsert( $input = null ) {
		$prepared = self::prepare_coupon( $input );
		return is_wp_error( $prepared ) ? $prepared : true;
	}

	/**
	 * 優惠券物件（只在記憶體裡設定，不存檔）：驗證、執行共用。
	 *
	 * @param mixed $input 輸入。
	 * @return array{coupon: \WC_Coupon, creating: bool}|\WP_Error
	 */
	private static function prepare_coupon( $input ) {
		$coupon_id = YSWooHelper::int_arg( $input, 'coupon_id' );
		$creating  = $coupon_id <= 0;
		if ( $creating ) {
			$coupon = new \WC_Coupon();
		} else {
			$id = YSWooPermission::coupon_id( [ 'coupon_id' => $coupon_id ] );
			if ( $id <= 0 ) {
				return new \WP_Error( 'ys_mcp_coupon_not_found', '找不到優惠券 #' . $coupon_id . '。' );
			}
			$coupon = new \WC_Coupon( $id );
			$lock   = YSWooHelper::check_modified( YSWooHelper::str_arg( $input, 'expected_modified' ), $coupon->get_date_modified() );
			if ( true !== $lock ) {
				return $lock;
			}
		}

		// 代碼。
		if ( YSWooHelper::has( $input, 'code' ) || $creating ) {
			$code = wc_format_coupon_code( sanitize_text_field( YSWooHelper::str_arg( $input, 'code' ) ) );
			if ( '' === $code || mb_strlen( $code ) > 100 ) {
				return new \WP_Error( 'ys_mcp_bad_code', $creating ? '新增優惠券要給 code（最多 100 字）。' : 'code 不能空白。' );
			}
			// 1.4.0 第五次審查 F1：代碼也不收會讀資料的短代碼（代碼會出現在購物車、訂單、通知信；跟目前的代碼比）。
			// 1.4.0 補審：set_code 會再跑一次 wc_format_coupon_code（再解一次實體，&amp;#x5B; 兩次就變回 [），
			// 看實際存進去的值，與它再解開實體的樣子。
			$stored = wc_format_coupon_code( $code );
			$shown  = static fn( string $one ): array => [ $one, html_entity_decode( $one, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ];
			$sc     = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $shown( $stored ), $creating ? null : $shown( (string) $coupon->get_code( 'edit' ) ), 'code' );
			if ( is_wp_error( $sc ) ) {
				return $sc;
			}
			$existing = (int) wc_get_coupon_id_by_code( $code );
			if ( $existing > 0 && $existing !== $coupon->get_id() ) {
				return new \WP_Error( 'ys_mcp_code_exists', '代碼「' . $code . '」已經被優惠券 #' . $existing . ' 用了。' );
			}
			$coupon->set_code( $code );
		}

		// 類型與金額。
		$types = array_keys( wc_get_coupon_types() );
		if ( YSWooHelper::has( $input, 'discount_type' ) ) {
			$type = YSWooHelper::str_arg( $input, 'discount_type' );
			if ( ! in_array( $type, $types, true ) ) {
				return new \WP_Error( 'ys_mcp_bad_discount_type', 'discount_type 只能是：' . implode( '、', $types ) . '。' );
			}
			$coupon->set_discount_type( $type );
		}
		if ( YSWooHelper::has( $input, 'amount' ) || $creating ) {
			$amount = YSWooHelper::decimal( $input['amount'] ?? null );
			if ( null === $amount ) {
				return new \WP_Error( 'ys_mcp_bad_amount', 'amount 要是 0 以上的金額字串（百分比折扣填 0～100）。' );
			}
			$coupon->set_amount( $amount );
		}
		if ( 'percent' === $coupon->get_discount_type() && (float) $coupon->get_amount() > 100 ) {
			return new \WP_Error( 'ys_mcp_bad_amount', '百分比折扣不能超過 100。' );
		}

		// 期限與次數。
		if ( YSWooHelper::has( $input, 'date_expires' ) ) {
			$date = is_string( $input['date_expires'] ) ? trim( $input['date_expires'] ) : '';
			if ( '' !== $date && null === YSWooHelper::ymd( $date ) ) {
				return new \WP_Error( 'ys_mcp_bad_date', 'date_expires 要是 YYYY-MM-DD（網站時區）；空字串＝不設期限。' );
			}
			$coupon->set_date_expires( '' === $date ? null : $date . ' 23:59:59' );
		}
		foreach ( [ 'usage_limit', 'usage_limit_per_user' ] as $field ) {
			if ( YSWooHelper::has( $input, $field ) ) {
				$value = $input[ $field ];
				if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
					return new \WP_Error( 'ys_mcp_bad_limit', $field . ' 要是 0 以上的整數（0＝不限）。' );
				}
				'usage_limit' === $field ? $coupon->set_usage_limit( (int) $value ) : $coupon->set_usage_limit_per_user( (int) $value );
			}
		}
		if ( YSWooHelper::has( $input, 'minimum_amount' ) ) {
			$raw = $input['minimum_amount'];
			$min = ( '' === $raw || null === $raw ) ? '' : YSWooHelper::decimal( $raw );
			if ( null === $min ) {
				return new \WP_Error( 'ys_mcp_bad_amount', 'minimum_amount 要是 0 以上的金額字串；空字串＝不限。' );
			}
			$coupon->set_minimum_amount( $min );
		}
		foreach ( [ 'product_ids' => 'set_product_ids', 'exclude_product_ids' => 'set_excluded_product_ids' ] as $field => $setter ) {
			if ( YSWooHelper::has( $input, $field ) ) {
				$ids = self::product_ids( $input[ $field ], $field );
				if ( is_wp_error( $ids ) ) {
					return $ids;
				}
				$coupon->{$setter}( $ids );
			}
		}
		if ( YSWooHelper::has( $input, 'individual_use' ) ) {
			$coupon->set_individual_use( YSWooHelper::bool_arg( $input, 'individual_use' ) );
		}
		return [
			'coupon'   => $coupon,
			'creating' => $creating,
		];
	}
}
