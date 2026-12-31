<?php
/**
 * core：文章與頁面（列、讀、建、改、移到垃圾桶）
 *
 * 安全原則：
 * - 只開放「後台看得到的內容類型」，排除媒體、版型、全域樣式、導覽、字型、可重用區塊、頁面建構器的樣式庫、YS CART 類型
 *   （ys_mcp_core_post_types 可調整，但硬排除清單不能被加回來）。
 * - 交易資料一律排除：WooCommerce 的訂單、退款、HPOS 佔位、優惠券、商品、變體、訂閱（COMMERCE_EXCLUDED）。
 *   改這些要走 woocommerce／yscart 工具包（有樂觀鎖、核准、寄信提示），不能用 post-update 繞過。
 *   其他外掛可用 filter ys_mcp_core_excluded_post_types 再補（只能加，不能拿掉內建的）。
 *   五個工具（posts-list、post-get、post-create、post-update、post-trash）都經過 allowed_post_types()。
 * - 不公開的自訂類型（public=false 而且 publicly_queryable=false，0.2.0-beta.3）預設不開放：可能是表單收到的個資。
 *   模組用 ys_mcp_module_profile 的 open_post_types、或 filter ys_mcp_open_post_types 明確開放才算（is_hidden_type()）；
 *   其他工具包讀文章的入口用 is_restricted_type()（交易類型＋不公開類型）。
 * - terms-list 另用 taxonomy_source_types()：含商品（product_cat 等分類只讀，woocommerce 工具包要用它找 ID）。
 * - 權限一律以綁定的 WordPress 帳號逐物件檢查（edit_post／delete_post／publish_posts／assign_terms）。
 * - 內容經 wp_insert_post 的 kses（綁定帳號沒有 unfiltered_html 時會過濾 script 之類的標籤）。
 * - post-update 只改有送來的欄位；改內容前若沒有任何修訂版本，先存一份目前的內容。
 * - post-trash 只移到垃圾桶；網站關閉垃圾桶（EMPTY_TRASH_DAYS=0）時拒絕，避免變成永久刪除。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSPostTools {

	/** 一律不開放的類型（filter 也加不回來）。 */
	private const HARD_EXCLUDED = [
		'attachment',
		'revision',
		'nav_menu_item',
		'custom_css',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_template',
		'wp_template_part',
		'wp_global_styles',
		'wp_navigation',
		'wp_font_family',
		'wp_font_face',
	];

	/**
	 * 交易資料（訂單、退款、優惠券、商品、訂閱）：文章工具一律不開放（filter 也加不回來）。
	 * shop_order_placehold 是 HPOS 開啟時 wp_posts 裡和訂單同 ID 的佔位列。
	 */
	public const COMMERCE_EXCLUDED = [
		'shop_order',
		'shop_order_refund',
		'shop_order_placehold',
		'shop_coupon',
		'product',
		'product_variation',
		'shop_subscription',
	];

	/**
	 * 一律不開放的類型前綴：YS CART（商品、訂單、優惠、會員都在 YS CART 自己的資料表；
	 * 3.0.x 核心與 add-on 都沒有註冊文章類型，萬一之後註冊了也照前綴擋）。
	 */
	private const HARD_EXCLUDED_PREFIXES = [ 'ys_ec_', 'ys-ec-', 'ys_cart', 'ys-cart', 'yscart' ];

	/** 預設不開放、但站台可用 filter 加回來的類型。 */
	private const DEFAULT_EXCLUDED = [ 'wp_block', 'gspbstylebook', 'elementor_library' ];

	/**
	 * 不公開、但工具包本來就在用、內容是版面設計（沒有訪客資料）的外掛內部類型（0.2.0-beta.3）。
	 * WordPress 核心的類型（_builtin）不走不公開的規則，照上面的硬排除清單處理。
	 * elementor_component：Elementor 4 的元件文件（public=false），elementor 工具包可以讀寫它的元素樹。
	 */
	public const INTERNAL_TYPES = [ 'elementor_component' ];

	/** 不公開類型的判斷結果（同一請求內快取；null＝還沒算）。 @var array<string, bool>|null */
	private static ?array $hidden_cache = null;

	/** 模組與 filter 明確開放的類型（同一請求內快取）。 @var string[]|null */
	private static ?array $opened_cache = null;

	/** 新增與修改可以設的狀態。 */
	private const WRITABLE_STATUSES = [ 'draft', 'pending', 'private', 'publish', 'future' ];

	/** 需要 publish_posts 的狀態。 */
	private const PUBLISHING_STATUSES = [ 'publish', 'future', 'private' ];

	/**
	 * 開放給 YS MCP 的內容類型。
	 *
	 * @return string[]
	 */
	public static function allowed_post_types(): array {
		return self::open_types( true );
	}

	/**
	 * terms-list 用來找分類法的類型：和 allowed_post_types() 一樣，但保留商品類（只讀分類，例如 product_cat）。
	 *
	 * @return string[]
	 */
	public static function taxonomy_source_types(): array {
		return self::open_types( false );
	}

	/**
	 * 後台看得到、沒被排除的類型。
	 *
	 * @param bool $exclude_commerce 是否排除交易資料（文章工具要排除；terms-list 不排除）。
	 * @return string[]
	 */
	private static function open_types( bool $exclude_commerce ): array {
		$types = [];
		foreach ( get_post_types( [ 'show_ui' => true ], 'names' ) as $type ) {
			if ( ! in_array( $type, self::DEFAULT_EXCLUDED, true ) ) {
				$types[] = (string) $type;
			}
		}
		/**
		 * core 工具包開放的內容類型。
		 *
		 * @param string[] $types 類型。
		 */
		$types = (array) apply_filters( 'ys_mcp_core_post_types', $types );
		$out   = [];
		foreach ( $types as $type ) {
			if ( ! is_string( $type ) || ! post_type_exists( $type ) || self::hard_excluded( $type ) || self::is_hidden_type( $type ) ) {
				continue;
			}
			if ( $exclude_commerce && self::is_excluded_type( $type ) ) {
				continue;
			}
			$out[ $type ] = $type;
		}
		return array_values( $out );
	}

	/** 交易類型（訂單、退款、優惠券、訂閱）：任何工具包都不准拿來當一般內容讀寫。 */
	public const TRANSACTION_TYPES = [
		'shop_order',
		'shop_order_refund',
		'shop_order_placehold',
		'shop_coupon',
		'shop_subscription',
	];

	/**
	 * 是否為交易類型或 YS CART 類型（頁面建構器、SEO、多語系等工具包共用的防線）。
	 * 商品（product）不算：SEO、翻譯、頁面建構器編輯商品描述是正常用途。
	 *
	 * @param string $type 類型。
	 */
	public static function is_transaction_type( string $type ): bool {
		if ( in_array( $type, self::TRANSACTION_TYPES, true ) ) {
			return true;
		}
		$lower = strtolower( $type );
		foreach ( self::HARD_EXCLUDED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $lower, $prefix ) ) {
				return true;
			}
		}
		$extra = (array) apply_filters( 'ys_mcp_transaction_post_types', [] );
		return in_array( $type, array_filter( $extra, 'is_string' ), true );
	}

	/**
	 * 不公開的自訂類型（0.2.0-beta.3）：非核心、public=false 而且 publicly_queryable=false 的類型，預設不給任何讀寫文章的工具用
	 * （例如聯絡表單把訪客的姓名、電話、Email 存成文章）。沒註冊的類型（外掛停用後留下的文章）一樣當成不公開。
	 * 例外：INTERNAL_TYPES、模組用 ys_mcp_module_profile 的 open_post_types 或 filter ys_mcp_open_post_types 明確開放的。
	 * 交易類型另外由 is_transaction_type() 擋，開放也沒用；WordPress 核心的類型（_builtin）照硬排除清單處理，不走這條規則。
	 *
	 * @param string $type 類型。
	 */
	public static function is_hidden_type( string $type ): bool {
		if ( '' === $type ) {
			return false;
		}
		if ( isset( self::$hidden_cache[ $type ] ) ) {
			return self::$hidden_cache[ $type ];
		}
		$object = get_post_type_object( $type );
		if ( $object instanceof \WP_Post_Type && ( $object->_builtin || $object->public || $object->publicly_queryable ) ) {
			$hidden = false;
		} else {
			$hidden = ! in_array( $type, self::INTERNAL_TYPES, true ) && ! in_array( $type, self::opened_types(), true );
		}
		if ( $object instanceof \WP_Post_Type && ! self::module_collecting() ) {
			self::$hidden_cache          = self::$hidden_cache ?? [];
			self::$hidden_cache[ $type ] = $hidden;
		}
		return $hidden;
	}

	/** 模組註冊收集中（sec030）：模組清單還不完整，類型判斷不快取。 */
	private static function module_collecting(): bool {
		return class_exists( \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::class, false ) && \YangSheep\MCP\Tools\Modules\YSModuleRegistrations::collecting();
	}

	/**
	 * 交易類型或不公開的類型：頁面建構器、SEO、多語系、留言、模組範例、REST 通道等讀文章的入口共用的防線（0.2.0-beta.3）。
	 *
	 * @param string $type 類型。
	 */
	public static function is_restricted_type( string $type ): bool {
		return self::is_transaction_type( $type ) || self::is_hidden_type( $type );
	}

	/**
	 * 明確開放的不公開類型：filter ys_mcp_open_post_types，加上偵測到的自建模組在 ys_mcp_module_profile 宣告的 open_post_types。
	 * 只在有不公開的候選類型時才算（要讀模組清單）；同一請求內快取。
	 *
	 * @return string[]
	 */
	public static function opened_types(): array {
		if ( null !== self::$opened_cache ) {
			return self::$opened_cache;
		}
		self::$opened_cache = []; // 先放空值：模組的 filter 回頭問類型時不會遞迴。
		/**
		 * 開放不公開的自訂類型給 YS MCP 的文章工具（例：模組自己的「案例」類型 public=false 但內容可以給 AI 編）。
		 * 只能開放確定沒有訪客個資的類型；交易類型與硬排除的結構性類型開放也沒用。
		 *
		 * @param string[] $types 類型（預設空陣列）。
		 */
		$list = (array) apply_filters( 'ys_mcp_open_post_types', [] );
		try {
			foreach ( array_keys( \YangSheep\MCP\Tools\Modules\YSModuleDetector::modules() ) as $slug ) {
				foreach ( (array) ( \YangSheep\MCP\Tools\Modules\YSModuleRegistry::extra( (string) $slug )['open_post_types'] ?? [] ) as $name ) {
					$list[] = $name;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // 讀不到模組就只看 filter（只會更嚴）。
		}
		$out = [];
		foreach ( $list as $name ) {
			if ( is_string( $name ) && preg_match( '/^[a-z0-9_\-]{1,20}$/', $name ) ) {
				$out[ $name ] = true;
			}
		}
		$opened = array_keys( $out );
		// 註冊收集中（sec030）：只當下用（上面先放的空值保護遞迴，算完清掉）。
		self::$opened_cache = self::module_collecting() ? null : $opened;
		return $opened;
	}

	/**
	 * 目前註冊的不公開類型（非核心）。
	 *
	 * @return string[]
	 */
	public static function hidden_types(): array {
		$out = [];
		foreach ( get_post_types( [ '_builtin' => false ], 'names' ) as $type ) {
			if ( self::is_hidden_type( (string) $type ) ) {
				$out[] = (string) $type;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * 不公開類型的 REST 路由前綴（有 show_in_rest 的才有）：/wp/v2/<rest_base> 或自訂 rest_namespace。
	 *
	 * @return array<string, string> 前綴（小寫）=> 類型。
	 */
	public static function hidden_rest_prefixes(): array {
		$out = [];
		foreach ( self::hidden_types() as $type ) {
			$object = get_post_type_object( $type );
			if ( ! $object instanceof \WP_Post_Type || ! $object->show_in_rest ) {
				continue;
			}
			$ns   = trim( is_string( $object->rest_namespace ?? null ) && '' !== $object->rest_namespace ? $object->rest_namespace : 'wp/v2', '/' );
			$base = trim( is_string( $object->rest_base ) && '' !== $object->rest_base ? $object->rest_base : $type, '/' );
			$out[ strtolower( '/' . $ns . '/' . $base ) ] = $type;
		}
		return $out;
	}

	/**
	 * $wpdb 直查用的排除片段：交易類型與不公開類型（已註冊的；沒註冊的類型請在 PHP 端再用 is_restricted_type() 過濾）。
	 *
	 * @return array{0: string, 1: string[]} [' AND post_type NOT IN (%s,…)' 或空字串, 佔位符的值]
	 */
	public static function restricted_types_sql(): array {
		$types = self::TRANSACTION_TYPES;
		foreach ( get_post_types( [], 'names' ) as $type ) {
			if ( self::is_restricted_type( (string) $type ) ) {
				$types[] = (string) $type;
			}
		}
		$types = array_values( array_unique( $types ) );
		return [ ' AND post_type NOT IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')', $types ];
	}

	/** 清類型判斷的請求快取（自我測試、類型或 filter 改變後用）。 */
	public static function reset_type_cache(): void {
		self::$hidden_cache = null;
		self::$opened_cache = null;
	}

	/**
	 * 文章工具不開放的類型（硬排除、交易資料、其他外掛用 filter 補的）。
	 *
	 * @param string $type 類型。
	 */
	public static function is_excluded_type( string $type ): bool {
		if ( self::hard_excluded( $type ) || in_array( $type, self::COMMERCE_EXCLUDED, true ) ) {
			return true;
		}
		return in_array( $type, self::extra_excluded(), true );
	}

	/**
	 * 其他外掛補充的排除類型（filter ys_mcp_core_excluded_post_types；只能加，內建的拿不掉）。
	 *
	 * @return string[]
	 */
	public static function extra_excluded(): array {
		/**
		 * core 文章工具（posts-list、post-get、post-create、post-update、post-trash）額外排除的內容類型。
		 * 用來擋掉自己外掛的資料類型（例如訂單、會員、表單紀錄），讓 AI 只能走該外掛自己的工具。
		 * 回傳值只會跟內建清單合併，內建的排除拿不掉。
		 *
		 * @param string[] $types 要排除的類型（預設空陣列）。
		 */
		$extra = (array) apply_filters( 'ys_mcp_core_excluded_post_types', [] );
		return array_values( array_filter( $extra, 'is_string' ) );
	}

	/**
	 * 是否在硬排除清單（結構性類型與 YS CART 前綴）。
	 *
	 * @param string $type 類型。
	 */
	private static function hard_excluded( string $type ): bool {
		if ( in_array( $type, self::HARD_EXCLUDED, true ) ) {
			return true;
		}
		$lower = strtolower( $type );
		foreach ( self::HARD_EXCLUDED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $lower, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 取開放的類型物件；不開放回 WP_Error。
	 *
	 * @param string $type 類型。
	 * @return \WP_Post_Type|\WP_Error
	 */
	public static function type_object( string $type ) {
		$object = in_array( $type, self::allowed_post_types(), true ) ? get_post_type_object( $type ) : null;
		if ( ! $object instanceof \WP_Post_Type ) {
			return new \WP_Error(
				'ys_mcp_post_type_not_allowed',
				'這個內容類型不存在或不開放給 YS MCP：' . mb_substr( $type, 0, 40 ) . '。可用的類型：' . implode( '、', self::allowed_post_types() ) . '。'
			);
		}
		return $object;
	}

	/**
	 * 依輸入的 post_id 取文章；不存在或類型不開放都回同一個錯誤（不洩漏其他類型的 ID）。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Post|\WP_Error
	 */
	public static function resolve( $input ) {
		$id   = YSPermission::int_arg( $input, 'post_id' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status || ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			return new \WP_Error( 'ys_mcp_post_not_found', '找不到這篇文章或頁面（#' . $id . '），或它的類型不開放給 YS MCP。' );
		}
		return $post;
	}

	/**
	 * 取字串參數。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param string $default 預設值。
	 */
	public static function str_arg( $input, string $key, string $default = '' ): string {
		return is_array( $input ) && isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? (string) $input[ $key ] : $default;
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * posts-list 權限：類型開放、有該類型的 edit_posts。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_list( $input = null ) {
		$type = self::type_object( self::str_arg( $input, 'post_type', 'post' ) );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		return YSPermission::cap( $type->cap->edit_posts, '列出' . $type->labels->name );
	}

	/**
	 * post-get 權限：這篇的 edit_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'edit_post', $post->ID, '編輯這篇內容' );
	}

	/**
	 * post-create 權限：create_posts；要發佈或私密時 publish_posts；設分類標籤時 assign_terms。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_create( $input = null ) {
		$type = self::type_object( self::str_arg( $input, 'post_type', 'post' ) );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$check = YSPermission::cap( $type->cap->create_posts, '建立' . $type->labels->singular_name );
		if ( true !== $check ) {
			return $check;
		}
		$status = self::str_arg( $input, 'status', 'draft' );
		if ( in_array( $status, self::PUBLISHING_STATUSES, true ) ) {
			$check = YSPermission::cap( $type->cap->publish_posts, '發佈或設為私密' );
			if ( true !== $check ) {
				return $check;
			}
		}
		return self::can_assign_terms( $input, $type->name );
	}

	/**
	 * post-update 權限：這篇的 edit_post；狀態改成發佈／排程／私密時 publish_posts；設分類標籤時 assign_terms。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_update( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$check = YSPermission::object_cap( 'edit_post', $post->ID, '編輯這篇內容' );
		if ( true !== $check ) {
			return $check;
		}
		$status = self::str_arg( $input, 'status' );
		if ( '' !== $status && $status !== $post->post_status && in_array( $status, self::PUBLISHING_STATUSES, true ) ) {
			$type  = get_post_type_object( $post->post_type );
			$check = YSPermission::cap( $type instanceof \WP_Post_Type ? $type->cap->publish_posts : 'publish_posts', '發佈或設為私密' );
			if ( true !== $check ) {
				return $check;
			}
		}
		return self::can_assign_terms( $input, $post->post_type );
	}

	/**
	 * post-update 這一次是不是一定要核准（條件核准）：要改狀態、而這篇目前不是草稿或待審（已發佈、排程、私密）。
	 * 沒有這條時，授權「自動」的代理可以「已發佈→草稿（自動）→ 用 content-update 改草稿（自動）→ 再發佈（自動）」，
	 * 繞過 content-update「已發佈的文章任何改動都要核准」。草稿、待審改成發佈照授權（跟 post-create 一樣）。
	 * 找不到文章時回 false（執行前的驗證會擋下）。
	 *
	 * @param mixed $input 輸入。
	 */
	public static function update_approval_when( $input = null ): bool {
		$input  = is_array( $input ) ? $input : [];
		$status = isset( $input['status'] ) && is_string( $input['status'] ) ? $input['status'] : '';
		if ( '' === $status ) {
			return false;
		}
		$post = get_post( YSPermission::int_arg( $input, 'post_id' ) );
		if ( ! $post instanceof \WP_Post || $status === $post->post_status ) {
			return false;
		}
		return ! in_array( $post->post_status, [ 'draft', 'pending', 'auto-draft' ], true );
	}

	/**
	 * post-trash 權限：這篇的 delete_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_delete( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'delete_post', $post->ID, '刪除這篇內容' );
	}

	/**
	 * 有送分類或標籤時，檢查 assign_terms。
	 *
	 * @param mixed  $input     輸入。
	 * @param string $post_type 類型。
	 * @return true|\WP_Error
	 */
	private static function can_assign_terms( $input, string $post_type ) {
		foreach ( [ 'categories' => 'category', 'tags' => 'post_tag' ] as $key => $taxonomy ) {
			if ( ! is_array( $input ) || ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$tax = get_taxonomy( $taxonomy );
			if ( ! $tax instanceof \WP_Taxonomy || ! is_object_in_taxonomy( $post_type, $taxonomy ) ) {
				// 0.3.0-beta.9：空陣列當沒給（AI 常把 categories: [] 當預設值送來）；非空時說明要用 terms-assign。
				if ( self::empty_terms( $input[ $key ] ) ) {
					continue;
				}
				return self::taxonomy_error( $post_type, $taxonomy );
			}
			$check = YSPermission::cap( $tax->cap->assign_terms, '指定' . $tax->labels->name );
			if ( true !== $check ) {
				return $check;
			}
		}
		return true;
	}

	/* ───────────── 執行 ───────────── */

	/**
	 * posts-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_posts( $input = null ) {
		$type = self::type_object( self::str_arg( $input, 'post_type', 'post' ) );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$status   = self::str_arg( $input, 'status', 'any' );
		$per_page = max( 1, min( 50, YSPermission::int_arg( $input, 'per_page' ) ?: 20 ) );
		$page     = max( 1, YSPermission::int_arg( $input, 'page' ) ?: 1 );
		$orderby  = self::str_arg( $input, 'orderby', 'date' );
		$order    = 'asc' === strtolower( self::str_arg( $input, 'order', 'desc' ) ) ? 'ASC' : 'DESC';

		$args = [
			'post_type'              => $type->name,
			'post_status'            => 'any' === $status ? [ 'publish', 'future', 'draft', 'pending', 'private' ] : $status,
			'posts_per_page'         => $per_page,
			'paged'                  => $page,
			'orderby'                => in_array( $orderby, [ 'date', 'modified', 'title', 'menu_order', 'ID' ], true ) ? $orderby : 'date',
			'order'                  => $order,
			'ignore_sticky_posts'    => true,
			'suppress_filters'       => false,
			'update_post_term_cache' => false,
			'perm'                   => 'editable',
		];
		$search = self::str_arg( $input, 'search' );
		if ( '' !== $search ) {
			$args['s'] = mb_substr( $search, 0, 200 );
		}
		// 不能編輯別人內容的帳號，只列自己的。
		if ( ! current_user_can( $type->cap->edit_others_posts ) ) {
			$args['author'] = get_current_user_id();
		}

		$query = new \WP_Query( $args );
		$items = [];
		foreach ( $query->posts as $post ) {
			if ( $post instanceof \WP_Post && current_user_can( 'edit_post', $post->ID ) ) {
				$items[] = self::summary( $post );
			}
		}
		return [
			'post_type'   => $type->name,
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => (int) $query->found_posts,
			'total_pages' => (int) $query->max_num_pages,
			'items'       => $items,
		];
	}

	/**
	 * post-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_post( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$with_content = ! ( is_array( $input ) && array_key_exists( 'include_content', $input ) && false === $input['include_content'] );
		return self::detail( $post, $with_content );
	}

	/**
	 * post-create。
	 *
	 * @param mixed                $input      輸入。
	 * @param array<string, mixed> $meta_input 1.4.0：程式內部用（不是工具參數），跟文章同一次 wp_insert_post 寫入的 meta（posts-import 的匯入鍵）。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_post( $input = null, array $meta_input = [] ) {
		$input = is_array( $input ) ? $input : [];
		$type  = self::type_object( self::str_arg( $input, 'post_type', 'post' ) );
		if ( is_wp_error( $type ) ) {
			return $type;
		}
		$blocks = self::content_check( $input, false );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}
		$input['status'] = self::str_arg( $input, 'status', 'draft' );

		$postarr = self::postarr_from_input( $input, $type->name, null );
		if ( is_wp_error( $postarr ) ) {
			return $postarr;
		}
		$postarr['post_type']   = $type->name;
		$postarr['post_author'] = get_current_user_id();
		$postarr['post_title']  = $postarr['post_title'] ?? '';
		$postarr['post_content'] = $postarr['post_content'] ?? '';
		if ( [] !== $meta_input ) {
			$postarr['meta_input'] = $meta_input;
		}

		// 1.4.0 複審 D1：要公開的（publish、future、private）先存成草稿，讀回再檢查通過才改成要求的狀態：
		// 存檔時被過濾後才拼出來的會讀資料的短代碼，在檢查完之前不會公開（也不會被頁面快取存下來）。
		$want   = (string) ( $postarr['post_status'] ?? 'draft' );
		$staged = in_array( $want, self::PUBLISHING_STATUSES, true );
		$first  = $staged ? [ 'post_status' => 'draft' ] + $postarr : $postarr;
		$post_id = wp_insert_post( wp_slash( $first ), true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		$post_id = (int) $post_id;
		// 1.4.0 複審 D：實際存下的內容、標題、摘要再檢查一次會讀資料的短代碼（kses 拿掉標籤之後才拼出來的），有就整篇刪掉。
		YSPostRollback::arm( $post_id, null, '文章' );
		$recheck = YSPostRollback::recheck( $post_id, null, $postarr, '文章 #' . $post_id );
		if ( null !== $recheck ) {
			return $recheck;
		}
		// 1.4.0 複審 D2 L8：分類、標籤、精選圖片在改成公開之前就設好（以前公開之後才設：公開那一刻的通知、快取、外部同步看到的是沒有分類的文章）。
		$extra = self::apply_relations( $post_id, $input );
		if ( is_wp_error( $extra ) ) {
			$draft = $staged ? '（還是草稿，沒有改成「' . self::status_label( $want ) . '」）' : '';
			return new \WP_Error( $extra->get_error_code(), '已建立 #' . $post_id . $draft . '，但' . $extra->get_error_message() );
		}
		if ( $staged ) {
			$publish = [
				'ID'          => $post_id,
				'post_status' => $want,
			];
			foreach ( [ 'post_name', 'post_date', 'post_date_gmt' ] as $col ) {
				if ( isset( $postarr[ $col ] ) ) {
					$publish[ $col ] = $postarr[ $col ];
				}
			}
			if ( isset( $publish['post_date'] ) ) {
				$publish['edit_date'] = true;
			}
			YSPostRollback::arm( $post_id, null, '文章' );
			$done = wp_update_post( wp_slash( $publish ), true );
			if ( is_wp_error( $done ) ) {
				YSPostRollback::disarm( $post_id );
				return new \WP_Error( $done->get_error_code(), '已建立草稿 #' . $post_id . '，但改成「' . self::status_label( $want ) . '」時失敗：' . $done->get_error_message() );
			}
			// 改狀態會再存一次（內容再過一次 kses 與其他外掛的 filter）：再檢查一次，不過就整篇刪掉。
			$recheck = YSPostRollback::recheck( $post_id, null, $postarr, '文章 #' . $post_id );
			if ( null !== $recheck ) {
				return $recheck;
			}
		}

		$post = get_post( $post_id );
		return [
			'message' => '已建立' . $type->labels->singular_name . ' #' . $post_id . '（' . self::status_label( (string) $post->post_status ) . '）。',
			'post'    => self::detail( $post, false ),
		] + ( [] !== $blocks ? [ 'warnings' => $blocks ] : [] );
	}

	/**
	 * post-create 的核准前驗證（0.3.0-beta.8）：content 有區塊標記時跟 block-insert 一樣逐區塊檢查（執行時會再檢查一次）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_create( $input = null ) {
		$blocks = self::content_check( is_array( $input ) ? $input : [], false );
		return is_wp_error( $blocks ) ? $blocks : true;
	}

	/**
	 * post-update 的核准前驗證（0.3.0-beta.8）：有送 content 才檢查區塊（0.3.0-beta.9 起跟資料庫逐塊比，只擋新增或改動的區塊）；
	 * title、excerpt、content 另跑不安全 HTML 檢查。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_update( $input = null ) {
		$blocks = self::content_check( is_array( $input ) ? $input : [], true );
		return is_wp_error( $blocks ) ? $blocks : true;
	}

	/**
	 * 送來的 content 的區塊檢查（0.3.0-beta.8，YSBlockTools::check_content）：沒送 content、沒有區塊標記回空陣列。
	 *
	 * 0.3.0-beta.9：
	 * - title、excerpt、content 都跑不安全 HTML 檢查（YSHtmlGuard；前台原樣輸出 HTML，不看 unfiltered_html），
	 *   這兩個工具接受「允許原始 HTML」（打開時要核准）；
	 * - post-update 跟資料庫裡的舊值比：只擋這次新增或改動的部分（content 逐塊比，沒變的區塊不合規只警告）。
	 *
	 * @param array<string, mixed> $input  輸入。
	 * @param bool                 $update 是不是 post-update。
	 * @return string[]|\WP_Error 警告。
	 */
	private static function content_check( array $input, bool $update ) {
		$old = null;
		if ( $update ) {
			$found = self::resolve( $input );
			$old   = $found instanceof \WP_Post ? $found : null;
		}
		$warnings = [];
		foreach ( [ 'title' => 'post_title', 'excerpt' => 'post_excerpt' ] as $key => $column ) {
			if ( array_key_exists( $key, $input ) && is_scalar( $input[ $key ] ) ) {
				$check = YSHtmlGuard::check_document( (string) $input[ $key ], null !== $old ? (string) $old->$column : '', $key, true );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				$warnings = array_merge( $warnings, $check );
			}
		}
		if ( ! array_key_exists( 'content', $input ) || ! is_scalar( $input['content'] ) ) {
			return $warnings;
		}
		$check = YSBlockTools::check_content(
			(string) $input['content'],
			[
				'field'  => 'content',
				'update' => $update,
				'old'    => null !== $old ? (string) $old->post_content : '',
				'raw'    => true,
			]
		);
		return is_wp_error( $check ) ? $check : array_values( array_merge( $warnings, $check['warnings'] ) );
	}

	/**
	 * 分類或標籤的輸入是不是空的（[]、null、空字串、0、"0"、false；名稱字串如 "News" 不算空）。
	 *
	 * @param mixed $value 輸入。
	 */
	private static function empty_terms( $value ): bool {
		foreach ( (array) $value as $item ) {
			if ( null === $item || false === $item || 0 === $item ) {
				continue;
			}
			if ( is_string( $item ) && in_array( trim( $item ), [ '', '0' ], true ) ) {
				continue;
			}
			return false;
		}
		return true;
	}

	/**
	 * 類型沒有 category／post_tag 時的錯誤（0.3.0-beta.9：說明要用 terms-assign、列出類型有的分類法）。
	 *
	 * @param string $post_type 類型。
	 * @param string $taxonomy  category 或 post_tag。
	 */
	private static function taxonomy_error( string $post_type, string $taxonomy ): \WP_Error {
		return new \WP_Error(
			'ys_mcp_taxonomy_not_supported',
			'這個內容類型（' . $post_type . '）沒有' . ( 'category' === $taxonomy ? '文章分類（category），categories' : '文章標籤（post_tag），tags' ) . ' 不能用；'
				. '這個類型的分類法請用 terms-assign。它有的分類法：' . self::taxonomy_list( $post_type ) . '。'
		);
	}

	/**
	 * 一個內容類型有的分類法（代稱（名稱）、…；沒有時回「（沒有）」）。
	 *
	 * @param string $post_type 類型。
	 */
	private static function taxonomy_list( string $post_type ): string {
		$out = [];
		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $tax ) {
			if ( $tax instanceof \WP_Taxonomy && ( $tax->public || $tax->show_ui ) ) {
				$out[] = $tax->name . '（' . (string) $tax->labels->name . '）';
			}
		}
		return [] === $out ? '（沒有）' : implode( '、', array_slice( $out, 0, 10 ) );
	}

	/**
	 * post-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_post( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'trash' === $post->post_status ) {
			return new \WP_Error( 'ys_mcp_post_trashed', '這篇在垃圾桶裡，請先從後台還原再修改。' );
		}
		$blocks = self::content_check( is_array( $input ) ? $input : [], true );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}

		$postarr = self::postarr_from_input( $input, $post->post_type, $post );
		if ( is_wp_error( $postarr ) ) {
			return $postarr;
		}
		$relations = array_intersect( array_keys( (array) $input ), [ 'categories', 'tags', 'featured_media' ] );
		if ( [] === $postarr && [] === $relations ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '沒有要修改的欄位：請至少送一個要改的欄位（title、content、status…）。' );
		}

		$revision_id = 0;
		if ( [] !== $postarr ) {
			// 改之前先保留目前內容：沒有修訂版本、或最新修訂版本跟目前不同時，wp_save_post_revision 會存一份。
			if ( wp_revisions_enabled( $post ) && array_intersect( array_keys( $postarr ), [ 'post_title', 'post_content', 'post_excerpt' ] ) ) {
				$saved = wp_save_post_revision( $post->ID );
				if ( is_int( $saved ) ) {
					$revision_id = $saved;
				}
			}
			$postarr['ID'] = $post->ID;
			if ( isset( $postarr['post_date'] ) ) {
				$postarr['edit_date'] = true;
			}
			// 1.4.0 複審 D1：寫入前的整列快照（狀態、網址代稱、日期、上層、排序、範本都記），存完讀回再檢查不過就整列換回。
			$snap = YSPostRollback::snapshot( $post->ID );
			if ( null !== $snap ) {
				YSPostRollback::arm( $post->ID, $snap, '文章' );
			}
			$updated = wp_update_post( wp_slash( $postarr ), true );
			if ( is_wp_error( $updated ) ) {
				YSPostRollback::disarm( $post->ID );
				return $updated;
			}
			// 1.4.0 複審 D：實際存下的再檢查一次會讀資料的短代碼（kses 拿掉標籤之後才拼出來的），有就換回寫入前的整列。
			if ( null !== $snap ) {
				$recheck = YSPostRollback::recheck( $post->ID, $snap, $postarr, '文章 #' . $post->ID );
				if ( null !== $recheck ) {
					return $recheck;
				}
			}
		}

		$extra = self::apply_relations( $post->ID, (array) $input );
		if ( is_wp_error( $extra ) ) {
			return $extra;
		}

		$fresh   = get_post( $post->ID );
		$changed = array_values( array_diff( array_keys( (array) $input ), [ 'post_id' ] ) );
		return [
			'message'         => '已修改 #' . $post->ID . '：' . implode( '、', $changed ) . '。',
			'changed'         => $changed,
			'before_revision' => $revision_id,
			'post'            => self::detail( $fresh, false ),
		] + ( [] !== $blocks ? [ 'warnings' => $blocks ] : [] );
	}

	/**
	 * post-trash 的核准前驗證：文章存在、網站沒有關掉垃圾桶（執行時會再檢查一次）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_trash( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! EMPTY_TRASH_DAYS ) {
			return new \WP_Error( 'ys_mcp_trash_disabled', '這個網站關閉了垃圾桶（EMPTY_TRASH_DAYS=0），移到垃圾桶會變成永久刪除，所以不執行。請到後台處理。' );
		}
		return true;
	}

	/**
	 * 把文章移到垃圾桶。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function trash_post( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! EMPTY_TRASH_DAYS ) {
			return new \WP_Error( 'ys_mcp_trash_disabled', '這個網站關閉了垃圾桶（EMPTY_TRASH_DAYS=0），移到垃圾桶會變成永久刪除，所以不執行。請到後台處理。' );
		}
		if ( 'trash' === $post->post_status ) {
			return [
				'message' => '#' . $post->ID . ' 已經在垃圾桶裡。',
				'post_id' => $post->ID,
				'status'  => 'trash',
			];
		}
		$result = wp_trash_post( $post->ID );
		if ( ! $result ) {
			return new \WP_Error( 'ys_mcp_trash_failed', '無法把 #' . $post->ID . ' 移到垃圾桶（可能被其他外掛擋下）。' );
		}
		return [
			'message' => '已把 #' . $post->ID . '「' . get_the_title( $post ) . '」移到垃圾桶，可從後台還原；' . (int) EMPTY_TRASH_DAYS . ' 天後自動永久刪除。',
			'post_id' => $post->ID,
			'status'  => 'trash',
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 把輸入轉成 wp_insert_post 的欄位（只轉有送來的）。
	 *
	 * @param mixed         $input     輸入。
	 * @param string        $post_type 類型。
	 * @param \WP_Post|null $existing  修改時的原文章。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function postarr_from_input( $input, string $post_type, ?\WP_Post $existing ) {
		$input = is_array( $input ) ? $input : [];
		$out   = [];
		$map   = [
			'title'      => 'post_title',
			'content'    => 'post_content',
			'excerpt'    => 'post_excerpt',
			'slug'       => 'post_name',
			'menu_order' => 'menu_order',
		];
		foreach ( $map as $key => $field ) {
			if ( array_key_exists( $key, $input ) ) {
				$out[ $field ] = 'menu_order' === $key ? (int) $input[ $key ] : (string) $input[ $key ];
			}
		}
		if ( isset( $out['post_name'] ) ) {
			$out['post_name'] = sanitize_title( $out['post_name'] );
		}

		if ( array_key_exists( 'status', $input ) ) {
			$status = (string) $input['status'];
			if ( ! in_array( $status, self::WRITABLE_STATUSES, true ) ) {
				return new \WP_Error( 'ys_mcp_bad_status', '狀態只能是：' . implode( '、', self::WRITABLE_STATUSES ) . '。' );
			}
			$out['post_status'] = $status;
		}

		if ( array_key_exists( 'parent', $input ) ) {
			$parent = (int) $input['parent'];
			if ( $parent > 0 ) {
				if ( ! is_post_type_hierarchical( $post_type ) ) {
					return new \WP_Error( 'ys_mcp_bad_parent', '這個內容類型不能設上層。' );
				}
				$parent_post = get_post( $parent );
				if ( ! $parent_post instanceof \WP_Post || $parent_post->post_type !== $post_type || ( $existing && $parent === $existing->ID ) ) {
					return new \WP_Error( 'ys_mcp_bad_parent', '上層 #' . $parent . ' 不存在、類型不同，或是自己。' );
				}
			}
			$out['post_parent'] = $parent;
		}

		if ( array_key_exists( 'date', $input ) ) {
			$date = trim( (string) $input['date'] );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $date ) ) {
				return new \WP_Error( 'ys_mcp_bad_date', '日期格式要是 YYYY-MM-DD HH:MM:SS（網站時區）。' );
			}
			$date = str_replace( 'T', ' ', $date );
			if ( 16 === strlen( $date ) ) {
				$date .= ':00';
			}
			$out['post_date']     = $date;
			$out['post_date_gmt'] = get_gmt_from_date( $date );
		}
		$final_status = $out['post_status'] ?? ( $existing ? $existing->post_status : 'draft' );
		if ( 'future' === $final_status && ! isset( $out['post_date'] ) && ( ! $existing || 'future' !== $existing->post_status ) ) {
			return new \WP_Error( 'ys_mcp_need_date', '排程發佈（future）要一起送 date。' );
		}

		if ( array_key_exists( 'template', $input ) ) {
			$template = (string) $input['template'];
			if ( '' === $template || 'default' === $template ) {
				$out['page_template'] = 'default';
			} else {
				$templates = wp_get_theme()->get_page_templates( $existing, $post_type );
				if ( ! isset( $templates[ $template ] ) ) {
					return new \WP_Error(
						'ys_mcp_bad_template',
						'這個主題沒有這個範本：' . mb_substr( $template, 0, 80 ) . '。可用的：' . ( [] === $templates ? '（無）' : implode( '、', array_keys( $templates ) ) ) . '。'
					);
				}
				$out['page_template'] = $template;
			}
		}

		foreach ( [ 'categories' => 'category', 'tags' => 'post_tag' ] as $key => $taxonomy ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( ! is_object_in_taxonomy( $post_type, $taxonomy ) ) {
				// 0.3.0-beta.9：空陣列當沒給（AI 常把 categories: [] 當預設值送來）。
				if ( self::empty_terms( $input[ $key ] ) ) {
					continue;
				}
				return self::taxonomy_error( $post_type, $taxonomy );
			}
			foreach ( (array) $input[ $key ] as $term_id ) {
				$term = get_term( (int) $term_id, $taxonomy );
				if ( ! $term instanceof \WP_Term ) {
					return new \WP_Error( 'ys_mcp_bad_term', ( 'category' === $taxonomy ? '分類' : '標籤' ) . ' #' . (int) $term_id . ' 不存在（先用 terms-list 找 ID）。' );
				}
			}
		}

		if ( array_key_exists( 'featured_media', $input ) ) {
			$media = (int) $input['featured_media'];
			if ( $media > 0 ) {
				if ( ! post_type_supports( $post_type, 'thumbnail' ) ) {
					return new \WP_Error( 'ys_mcp_no_thumbnail', '這個內容類型不支援精選圖片。' );
				}
				if ( ! wp_attachment_is_image( $media ) ) {
					return new \WP_Error( 'ys_mcp_bad_media', '媒體 #' . $media . ' 不存在或不是圖片（先用 media-list 找 ID）。' );
				}
			}
		}

		return $out;
	}

	/**
	 * 分類、標籤、精選圖片（已在 postarr_from_input 驗過）。
	 *
	 * @param int                  $post_id 文章 ID。
	 * @param array<string, mixed> $input   輸入。
	 * @return true|\WP_Error
	 */
	private static function apply_relations( int $post_id, array $input ) {
		foreach ( [ 'categories' => 'category', 'tags' => 'post_tag' ] as $key => $taxonomy ) {
			// 0.3.0-beta.9：類型沒有這個分類法時（只會是空陣列，postarr_from_input 已擋非空的）不動。
			if ( array_key_exists( $key, $input ) && is_object_in_taxonomy( (string) get_post_type( $post_id ), $taxonomy ) ) {
				$ids    = array_values( array_unique( array_filter( array_map( 'intval', (array) $input[ $key ] ) ) ) );
				$result = wp_set_object_terms( $post_id, $ids, $taxonomy, false );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}
		if ( array_key_exists( 'featured_media', $input ) ) {
			$media = (int) $input['featured_media'];
			if ( $media > 0 ) {
				set_post_thumbnail( $post_id, $media );
			} else {
				delete_post_thumbnail( $post_id );
			}
		}
		return true;
	}

	/**
	 * 列表用的摘要。
	 *
	 * @param \WP_Post $post 文章。
	 * @return array<string, mixed>
	 */
	public static function summary( \WP_Post $post ): array {
		$author = get_userdata( (int) $post->post_author );
		return [
			'id'       => $post->ID,
			'type'     => $post->post_type,
			'title'    => $post->post_title,
			'status'   => $post->post_status,
			'date'     => $post->post_date,
			'modified' => $post->post_modified,
			'author'   => $author instanceof \WP_User ? $author->display_name : '',
			'link'     => (string) get_permalink( $post ),
		];
	}

	/**
	 * 單篇詳細。
	 *
	 * @param \WP_Post $post         文章。
	 * @param bool     $with_content 是否含內文。
	 * @return array<string, mixed>
	 */
	public static function detail( \WP_Post $post, bool $with_content ): array {
		$data = self::summary( $post ) + [
			'slug'           => $post->post_name,
			'parent'         => (int) $post->post_parent,
			'menu_order'     => (int) $post->menu_order,
			'excerpt'        => $post->post_excerpt,
			'has_password'   => '' !== $post->post_password,
			'featured_media' => (int) get_post_thumbnail_id( $post ),
			'template'       => (string) get_page_template_slug( $post ),
			'edit_link'      => admin_url( 'post.php?post=' . $post->ID . '&action=edit' ),
		];
		foreach ( [ 'categories' => 'category', 'tags' => 'post_tag' ] as $key => $taxonomy ) {
			if ( is_object_in_taxonomy( $post->post_type, $taxonomy ) ) {
				$terms        = wp_get_object_terms( $post->ID, $taxonomy, [ 'fields' => 'id=>name' ] );
				$data[ $key ] = is_wp_error( $terms ) ? [] : array_map(
					static fn( $id, $name ) => [
						'id'   => (int) $id,
						'name' => (string) $name,
					],
					array_keys( $terms ),
					array_values( $terms )
				);
			}
		}
		if ( $with_content ) {
			$data['content'] = $post->post_content;
		}
		return $data;
	}

	/**
	 * 狀態的顯示名稱（1.8.0 起跟著目前語言）。
	 *
	 * @param string $status 狀態。
	 */
	public static function status_label( string $status ): string {
		$labels = [
			'draft'   => __( '草稿', 'ys-mcp' ),
			'pending' => __( '待審', 'ys-mcp' ),
			'private' => __( '私密', 'ys-mcp' ),
			'publish' => __( '已發佈', 'ys-mcp' ),
			'future'  => __( '排程', 'ys-mcp' ),
			'trash'   => __( '垃圾桶', 'ys-mcp' ),
		];
		return $labels[ $status ] ?? $status;
	}
}
