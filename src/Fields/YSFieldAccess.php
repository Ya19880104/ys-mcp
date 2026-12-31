<?php
/**
 * 欄位層：物件與權限的共用判斷（1.4.0）。
 *
 * - 物件種類（object_type）：post（subtype＝文章類型）、term（subtype＝分類法）、user（subtype 空字串）、option（subtype＝選項頁代稱）。
 * - 開放的文章類型：core 工具包看得到的類型（含商品），扣掉交易類型與不公開類型，再加上商品變體（product_variation）。
 * - 開放的分類法：core 工具包開放的分類法。
 * - 物件權限：post＝edit_post、term＝edit_term、user＝edit_user；object_id 0（還沒建立的新物件）改看類型層的權限。
 *   option 由提供者宣告的能力決定（ACF 選項頁的 capability）。
 * - 逐鍵的 meta 權限：照 map_meta_cap 的 edit_{type}_meta；object_id 0 時照核心的規則模擬（類型權限＋auth_*_meta_* filter）。
 * - 受保護的 meta 鍵（模組宣告不能認領、meta 提供者只讀）：WordPress 內部、WooCommerce 內部、YS MCP 自己、Rank Math、Elementor。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Fields;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSTermTools;

defined( 'ABSPATH' ) || exit;

final class YSFieldAccess {

	/** 物件種類。 */
	public const OBJECT_TYPES = [ 'post', 'term', 'user', 'option' ];

	/** 受保護鍵的前綴（小寫比對）。 */
	private const PROTECTED_PREFIXES = [ '_wp_', '_edit_', '_ys_mcp_', 'ys_mcp_', '_rank_math_', 'rank_math_', '_elementor_', '_wc_', '_woocommerce_', '_transient_', '_site_transient_', '_oembed_', '_menu_item_' ];

	/** 受保護的完整鍵（WordPress 與 WooCommerce 內部；價格、庫存請用 WooCommerce 工具或模組的 props）。 */
	private const PROTECTED_KEYS = [
		'_thumbnail_id', '_encloseme', '_pingme', '_trackbackme', '_menu_order',
		'_price', '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to', '_sku', '_global_unique_id',
		'_stock', '_stock_status', '_manage_stock', '_backorders', '_low_stock_amount', '_sold_individually',
		'_weight', '_length', '_width', '_height', '_virtual', '_downloadable', '_downloadable_files', '_download_limit', '_download_expiry',
		'_tax_status', '_tax_class', '_purchase_note', '_featured', '_visibility', '_product_attributes', '_default_attributes',
		'_product_image_gallery', '_upsell_ids', '_crosssell_ids', '_children', '_product_url', '_button_text', '_product_version',
		'_variation_description', '_wc_average_rating', '_wc_rating_count', '_wc_review_count', 'total_sales',
		'_customer_user', '_order_key', '_order_total', '_billing_email', '_edit_lock', '_edit_last',
		'session_tokens', 'wp_capabilities', 'wp_user_level', 'capabilities', 'user_level',
	];

	/**
	 * 欄位層開放的文章類型。
	 *
	 * @return string[]
	 */
	public static function post_types(): array {
		$out = [];
		foreach ( YSPostTools::taxonomy_source_types() as $type ) {
			if ( ! YSPostTools::is_transaction_type( $type ) ) {
				$out[ $type ] = $type;
			}
		}
		// 商品變體：show_ui=false 所以不在上面的清單，但價格、自訂欄位常常掛在變體上。
		if ( post_type_exists( 'product_variation' ) && isset( $out['product'] ) ) {
			$out['product_variation'] = 'product_variation';
		}
		return array_values( $out );
	}

	/**
	 * 欄位層開放的分類法。
	 *
	 * @return string[]
	 */
	public static function taxonomies(): array {
		return YSTermTools::allowed_taxonomies();
	}

	/**
	 * 物件種類與子類型是否開放（不看物件本身）。
	 */
	public static function subtype_open( string $object_type, string $subtype ): bool {
		switch ( $object_type ) {
			case 'post':
				return '' !== $subtype && in_array( $subtype, self::post_types(), true );
			case 'term':
				return '' !== $subtype && in_array( $subtype, self::taxonomies(), true );
			case 'user':
				return '' === $subtype;
			case 'option':
				return '' !== $subtype;
		}
		return false;
	}

	/**
	 * 解析物件：檢查存在、子類型對得上（subtype 空字串時從物件推出來）。
	 *
	 * @param int|string $object_id 物件 ID（option 不用；0＝還沒建立的新物件）。
	 * @return array{object_type: string, subtype: string, object_id: int|string}|\WP_Error
	 */
	public static function resolve( string $object_type, string $subtype, $object_id ) {
		if ( ! in_array( $object_type, self::OBJECT_TYPES, true ) ) {
			return new \WP_Error( 'ys_mcp_fields_object_type', 'object_type 只能是 post、term、user、option。' );
		}
		if ( 'option' === $object_type ) {
			if ( '' === $subtype ) {
				return new \WP_Error( 'ys_mcp_fields_subtype', 'object_type 是 option 時，subtype 要給選項頁的代稱（例 options；用 fields-schema 不帶 subtype 看有哪些）。' );
			}
			return [
				'object_type' => 'option',
				'subtype'     => $subtype,
				'object_id'   => 0,
			];
		}
		$id = is_numeric( $object_id ) ? (int) $object_id : -1;
		if ( $id < 0 ) {
			return new \WP_Error( 'ys_mcp_fields_object_id', 'object_id 要是整數（0＝還沒建立的新物件）。' );
		}
		if ( 'post' === $object_type ) {
			if ( $id > 0 ) {
				$post = get_post( $id );
				if ( ! $post instanceof \WP_Post ) {
					return new \WP_Error( 'ys_mcp_fields_not_found', '找不到文章 #' . $id . '。' );
				}
				if ( '' !== $subtype && $subtype !== $post->post_type ) {
					return new \WP_Error( 'ys_mcp_fields_subtype', '#' . $id . ' 的類型是 ' . $post->post_type . '，不是 ' . $subtype . '。' );
				}
				$subtype = $post->post_type;
			}
			if ( ! self::subtype_open( 'post', $subtype ) ) {
				return new \WP_Error( 'ys_mcp_fields_subtype', '' === $subtype ? 'object_id 是 0 時要給 subtype（文章類型）。' : '文章類型 ' . $subtype . ' 不開放給欄位工具（交易資料、不公開或不存在的類型）。' );
			}
		} elseif ( 'term' === $object_type ) {
			if ( $id > 0 ) {
				$term = get_term( $id );
				if ( ! $term instanceof \WP_Term ) {
					return new \WP_Error( 'ys_mcp_fields_not_found', '找不到分類項目 #' . $id . '。' );
				}
				if ( '' !== $subtype && $subtype !== $term->taxonomy ) {
					return new \WP_Error( 'ys_mcp_fields_subtype', '#' . $id . ' 的分類法是 ' . $term->taxonomy . '，不是 ' . $subtype . '。' );
				}
				$subtype = $term->taxonomy;
			}
			if ( ! self::subtype_open( 'term', $subtype ) ) {
				return new \WP_Error( 'ys_mcp_fields_subtype', '' === $subtype ? 'object_id 是 0 時要給 subtype（分類法）。' : '分類法 ' . $subtype . ' 不開放給欄位工具。' );
			}
		} else {
			if ( '' !== $subtype ) {
				return new \WP_Error( 'ys_mcp_fields_subtype', 'object_type 是 user 時 subtype 要留空。' );
			}
			if ( $id > 0 && ! get_userdata( $id ) instanceof \WP_User ) {
				return new \WP_Error( 'ys_mcp_fields_not_found', '找不到使用者 #' . $id . '。' );
			}
		}
		return [
			'object_type' => $object_type,
			'subtype'     => $subtype,
			'object_id'   => $id,
		];
	}

	/**
	 * 綁定帳號能不能讀寫這個物件的欄位（物件層；option 由 $option_cap 決定）。
	 *
	 * @param int|string $object_id  物件 ID。
	 * @param string     $option_cap option 物件要的能力（提供者宣告；空字串＝manage_options）。
	 * @return true|\WP_Error
	 */
	public static function can_edit( string $object_type, string $subtype, $object_id, string $option_cap = '' ) {
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		switch ( $object_type ) {
			case 'post':
				if ( $id > 0 ) {
					return current_user_can( 'edit_post', $id ) ? true : self::deny( 'edit_post #' . $id, '編輯這篇內容的欄位' );
				}
				$type = get_post_type_object( $subtype );
				$cap  = $type instanceof \WP_Post_Type ? (string) $type->cap->edit_posts : 'edit_posts';
				return current_user_can( $cap ) ? true : self::deny( $cap, '編輯這個類型的欄位' );
			case 'term':
				if ( $id > 0 ) {
					return current_user_can( 'edit_term', $id ) ? true : self::deny( 'edit_term #' . $id, '編輯這個分類項目的欄位' );
				}
				$tax = get_taxonomy( $subtype );
				$cap = $tax instanceof \WP_Taxonomy ? (string) $tax->cap->edit_terms : 'manage_categories';
				return current_user_can( $cap ) ? true : self::deny( $cap, '編輯這個分類法的欄位' );
			case 'user':
				if ( $id > 0 ) {
					return current_user_can( 'edit_user', $id ) ? true : self::deny( 'edit_user #' . $id, '編輯這個使用者的欄位' );
				}
				return current_user_can( 'create_users' ) ? true : self::deny( 'create_users', '編輯新使用者的欄位' );
			case 'option':
				$cap = '' !== $option_cap ? $option_cap : 'manage_options';
				return current_user_can( $cap ) ? true : self::deny( $cap, '編輯這個選項頁的欄位' );
		}
		return new \WP_Error( 'ys_mcp_fields_object_type', 'object_type 只能是 post、term、user、option。' );
	}

	/**
	 * 逐鍵的 meta 權限（edit_{type}_meta／delete_{type}_meta）。object_id 0 照 map_meta_cap 的規則模擬。
	 *
	 * @param int|string $object_id 物件 ID。
	 * @param string     $key       meta 鍵。
	 * @param bool       $delete    刪除（delete_*_meta）。
	 */
	public static function meta_cap( string $object_type, string $subtype, $object_id, string $key, bool $delete = false ): bool {
		if ( ! in_array( $object_type, [ 'post', 'term', 'user' ], true ) ) {
			return false;
		}
		$id  = is_numeric( $object_id ) ? (int) $object_id : 0;
		$cap = ( $delete ? 'delete_' : 'edit_' ) . $object_type . '_meta';
		if ( $id > 0 ) {
			return current_user_can( $cap, $id, $key );
		}
		if ( true !== self::can_edit( $object_type, $subtype, 0 ) ) {
			return false;
		}
		$allowed = ! is_protected_meta( $key, $object_type );
		$user_id = get_current_user_id();
		$caps    = [];
		if ( '' !== $subtype && has_filter( "auth_{$object_type}_meta_{$key}_for_{$subtype}" ) ) {
			$allowed = (bool) apply_filters( "auth_{$object_type}_meta_{$key}_for_{$subtype}", $allowed, $key, 0, $user_id, $cap, $caps ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- 核心的 hook
		} else {
			$allowed = (bool) apply_filters( "auth_{$object_type}_meta_{$key}", $allowed, $key, 0, $user_id, $cap, $caps ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- 核心的 hook
		}
		return $allowed;
	}

	/**
	 * 有沒有外掛自己規定這個 meta 鍵誰能改（register_meta 的 auth_callback）。
	 * _ 開頭的鍵沒寫 auth_callback 時，WordPress 自己補 __return_false（一律不准），那不是外掛的規定，不算。
	 */
	public static function has_meta_rule( string $object_type, string $subtype, string $key ): bool {
		global $wp_filter;
		$hook = "auth_{$object_type}_meta_{$key}";
		foreach ( [ $hook, $hook . '_for_' . ( 'user' === $object_type ? 'user' : $subtype ) ] as $name ) {
			foreach ( isset( $wp_filter[ $name ] ) ? $wp_filter[ $name ]->callbacks : [] as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( '__return_false' !== $callback['function'] ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * 受保護的 meta 鍵（模組宣告不能認領；meta 提供者只讀）。
	 *
	 * @param string $key meta 鍵。
	 */
	public static function is_protected_key( string $key ): bool {
		$lower = strtolower( trim( $key ) );
		if ( '' === $lower || in_array( $lower, self::PROTECTED_KEYS, true ) ) {
			return true;
		}
		foreach ( self::PROTECTED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $lower, $prefix ) ) {
				return true;
			}
		}
		// 使用者的角色、等級與核心偏好：前面是資料表前綴（wp_、wp_2_；前綴不一定用底線結尾）。
		return 1 === preg_match( '/^[a-z0-9_]*(capabilities|user_level|user-settings|user-settings-time|dashboard_quick_press_last_post_id)$/', $lower );
	}

	/**
	 * 受保護的鍵是誰的（protected_reason()、protected_reason_label() 照這個代碼給說明；1.8.0 起拆開）。
	 *
	 * @param string $key meta 鍵。
	 */
	private static function protected_owner( string $key ): string {
		$lower = strtolower( $key );
		if ( 0 === strpos( $lower, 'rank_math_' ) || 0 === strpos( $lower, '_rank_math_' ) ) {
			return 'rankmath';
		}
		if ( 0 === strpos( $lower, '_elementor_' ) ) {
			return 'elementor';
		}
		if ( 0 === strpos( $lower, 'ys_mcp_' ) || 0 === strpos( $lower, '_ys_mcp_' ) ) {
			return 'ysmcp';
		}
		if ( 0 === strpos( $lower, '_wc_' ) || 0 === strpos( $lower, '_woocommerce_' ) || in_array( $lower, [ '_price', '_regular_price', '_sale_price', '_sku', '_stock', '_stock_status', '_manage_stock', 'total_sales' ], true ) ) {
			return 'woocommerce';
		}
		return 'internal';
	}

	/**
	 * 受保護鍵的原因（給 AI 看，不翻譯）。
	 *
	 * @param string $key meta 鍵。
	 */
	public static function protected_reason( string $key ): string {
		return [
			'rankmath'    => 'Rank Math 的欄位，請用 rankmath 工具改。',
			'elementor'   => 'Elementor 的資料，請用 elementor 工具改。',
			'ysmcp'       => 'YS MCP 自己的資料，不能用欄位工具改。',
			'woocommerce' => 'WooCommerce 內部欄位，請用 woocommerce 工具改（價格可以由模組宣告的 compute 回傳 props）。',
			'internal'    => 'WordPress 或外掛的內部欄位，不能用欄位工具改。',
		][ self::protected_owner( $key ) ];
	}

	/**
	 * 受保護鍵的原因（後台顯示用，照目前語言；1.8.0）。
	 *
	 * @param string $key meta 鍵。
	 */
	public static function protected_reason_label( string $key ): string {
		return [
			'rankmath'    => __( 'Rank Math 的欄位，請用 rankmath 工具改。', 'ys-mcp' ),
			'elementor'   => __( 'Elementor 的資料，請用 elementor 工具改。', 'ys-mcp' ),
			'ysmcp'       => __( 'YS MCP 自己的資料，不能用欄位工具改。', 'ys-mcp' ),
			'woocommerce' => __( 'WooCommerce 內部欄位，請用 woocommerce 工具改（價格可以由模組宣告的 compute 回傳 props）。', 'ys-mcp' ),
			'internal'    => __( 'WordPress 或外掛的內部欄位，不能用欄位工具改。', 'ys-mcp' ),
		][ self::protected_owner( $key ) ];
	}

	/**
	 * 物件是不是「上線中」（fields-update 的核准規則）：文章是 publish、private、future；已存在的分類項目、使用者、選項頁一律算。
	 *
	 * @param int|string $object_id 物件 ID。
	 */
	public static function is_live( string $object_type, string $subtype, $object_id ): bool {
		unset( $subtype );
		$id = is_numeric( $object_id ) ? (int) $object_id : 0;
		if ( 'post' === $object_type ) {
			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post instanceof \WP_Post ) {
				return false;
			}
			$status = $post->post_status;
			if ( 'product_variation' === $post->post_type && $post->post_parent > 0 ) {
				$parent = get_post( $post->post_parent );
				$status = $parent instanceof \WP_Post && 'publish' === $parent->post_status ? 'publish' : $status;
			}
			return in_array( $status, [ 'publish', 'private', 'future' ], true );
		}
		if ( 'option' === $object_type ) {
			return true;
		}
		return $id > 0;
	}

	/**
	 * 個資或秘密欄位給 AI 看的值（遮成 [ys-mcp-masked: N chars]）；null 原樣。
	 *
	 * @param mixed $value 值。
	 * @return mixed
	 */
	public static function masked( $value ) {
		if ( null === $value || '' === $value || [] === $value ) {
			return $value;
		}
		return YSSecretMasker::mask_string( is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ) );
	}

	/**
	 * 權限不足的錯誤（跟 YSPermission::deny 同格式）。
	 *
	 * @param string $cap  缺少的能力。
	 * @param string $what 做什麼。
	 */
	public static function deny( string $cap, string $what ): \WP_Error {
		return new \WP_Error( 'ys_mcp_forbidden', '綁定的 WordPress 帳號沒有權限' . $what . '（需要 ' . $cap . '）。' );
	}
}
