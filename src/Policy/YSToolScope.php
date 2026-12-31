<?php
/**
 * 權限範圍：預設組合、工具家族、範圍展開、專用帳號要給的能力
 *
 * 範圍（scope）＝ { presets: string[], tools: string[] }：預設組合（可複選）＋逐一勾選的工具，兩者取聯集。
 * 預設組合是「規則」不是清單，之後新增的工具自動歸類（設計稿 §3）：
 * - read 唯讀：風險是讀取的全部工具（含第三方 readonly）。
 * - content 內容編輯：唯讀＋內容家族（核心的文章、頁面、分類標籤、媒體、區塊、選單、留言；GreenShift、Elementor、多語、YS 元件）。
 * - seo SEO：唯讀＋Rank Math 工具包＋修改文章（post-update）。
 * - store 商店管理：唯讀＋WooCommerce 與 YS CART 工具包（兩個工具包都不在時不顯示這個選項）。
 * - all 全部：所有已註冊的工具（含之後新增、第三方、自建模組）。
 * 「永遠要核准」的工具照樣算在組合裡，核准規則不變。
 *
 * 清理（normalize_scope）只做格式檢查、不呼叫 Abilities API：遷移在 plugins_loaded 就會跑，那時工具還沒註冊。
 *
 * @package YangSheep\MCP\Policy
 */

namespace YangSheep\MCP\Policy;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPackRegistry;

defined( 'ABSPATH' ) || exit;

final class YSToolScope {

	/** 預設組合（顯示順序）。 */
	public const PRESETS = [
		'read'    => '唯讀',
		'content' => '內容編輯',
		'seo'     => 'SEO',
		'store'   => '商店管理',
		'all'     => '全部',
	];

	/** 預設組合的說明。 */
	public const PRESET_HINTS = [
		'read'    => '所有只讀資料的工具（文章、設定、訂單清單等），不改任何東西；含訂單、表單填寫等個資，綁定帳號看得到的都讀得到。',
		'content' => '唯讀＋文章、頁面、分類標籤、媒體、區塊、選單、留言，以及 GreenShift、Elementor、多語、YS 元件、結構化內容的工具。',
		'seo'     => '唯讀＋Rank Math SEO 的工具＋修改文章。',
		'store'   => '唯讀＋WooCommerce 與 YS CART 的工具（商品、訂單、優惠等），含 WooCommerce 官方 abilities 的寫入。',
		'all'     => '所有工具，包含網站設定、外掛主題、使用者、之後新增的工具。',
	];

	/**
	 * 1.8.0：預設組合的名稱（目前畫面的語言；不管目前可不可用，可用的看 presets()）。
	 *
	 * @return array<string, string>
	 */
	public static function preset_labels(): array {
		return [
			'read'    => __( '唯讀', 'ys-mcp' ),
			'content' => __( '內容編輯', 'ys-mcp' ),
			'seo'     => 'SEO',
			'store'   => __( '商店管理', 'ys-mcp' ),
			'all'     => __( '全部', 'ys-mcp' ),
		];
	}

	/**
	 * 1.8.0：預設組合的說明（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function preset_hints(): array {
		return [
			'read'    => __( '所有只讀資料的工具（文章、設定、訂單清單等），不改任何東西；含訂單、表單填寫等個資，綁定帳號看得到的都讀得到。', 'ys-mcp' ),
			'content' => __( '唯讀＋文章、頁面、分類標籤、媒體、區塊、選單、留言，以及 GreenShift、Elementor、多語、YS 元件、結構化內容的工具。', 'ys-mcp' ),
			'seo'     => __( '唯讀＋Rank Math SEO 的工具＋修改文章。', 'ys-mcp' ),
			'store'   => __( '唯讀＋WooCommerce 與 YS CART 的工具（商品、訂單、優惠等），含 WooCommerce 官方 abilities 的寫入。', 'ys-mcp' ),
			'all'     => __( '所有工具，包含網站設定、外掛主題、使用者、之後新增的工具。', 'ys-mcp' ),
		];
	}

	/** 工具家族。 */
	public const FAMILY_CONTENT = 'content';
	public const FAMILY_SEO     = 'seo';
	public const FAMILY_STORE   = 'store';
	public const FAMILY_SITE    = 'site';
	public const FAMILY_OTHER   = 'other';

	/** 核心工具包裡算內容家族的類別。 */
	private const CONTENT_CORE_CATEGORIES = [ 'ys-mcp-core', 'ys-mcp-core-media', 'ys-mcp-core-blocks', 'ys-mcp-core-menus', 'ys-mcp-core-comments' ];

	/** 在核心主類別、但屬於網站管理的工具。 */
	private const SITE_TOOLS_IN_CORE = [ 'ys-mcp/option-get', 'ys-mcp/option-update', 'ys-mcp/cache-flush', 'ys-mcp/cache-purge' ];

	/** 內容家族的工具包。 */
	private const CONTENT_PACKS = [ 'greenshift', 'elementor', 'multilingual', 'ys-components', 'content' ];

	/** SEO 家族的工具包。 */
	private const SEO_PACKS = [ 'rankmath' ];

	/** 在 SEO 工具包、但屬於網站管理的工具（開關外掛模組會改網站功能，只在「全部」組合）。 */
	private const SITE_TOOLS_IN_SEO = [ 'ys-mcp/rankmath-module-toggle' ];

	/** SEO 組合另外包含的工具。 */
	private const SEO_EXTRA = [ 'ys-mcp/post-update' ];

	/** 商店家族的工具包。 */
	public const STORE_PACKS = [ 'woocommerce', 'yscart' ];

	/**
	 * 專用帳號（角色與帳號）一律不准有的能力（設計稿 §6）。另外 manage_network 開頭的全部禁用（is_forbidden_cap）。
	 */
	public const FORBIDDEN_CAPS = [
		// 使用者指定
		'manage_options',
		'edit_users',
		'promote_users',
		'unfiltered_html',
		'install_plugins',
		'edit_plugins',
		'edit_files',
		// 帳號管理
		'create_users',
		'delete_users',
		'remove_users',
		'list_users',
		// 外掛、主題、核心的安裝與更新
		'activate_plugins',
		'update_plugins',
		'delete_plugins',
		'install_themes',
		'switch_themes',
		'update_themes',
		'delete_themes',
		'edit_themes',
		'update_core',
		// 其他
		'unfiltered_upload',
		'import',
		'export',
		'manage_network',
		'manage_network_users',
		'manage_network_plugins',
		'manage_network_themes',
		'manage_network_options',
		'manage_sites',
		'create_sites',
		'delete_sites',
		'upgrade_network',
		'setup_network',
		'manage_woocommerce',
	];

	/**
	 * 一般能力 → 逐物件檢查還需要的能力（讀寫都給，讓工具對別人的文章、草稿也能用）。
	 * 專用帳號不能登入、也沒有應用程式密碼，這些能力只透過 MCP 的工具用得到，而工具受授權與上限限制。
	 */
	private const CAP_EXTRAS = [
		'edit_posts'         => [ 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'read_private_posts', 'edit_pages', 'edit_others_pages', 'edit_published_pages', 'edit_private_pages', 'read_private_pages' ],
		'publish_posts'      => [ 'publish_pages' ],
		'delete_posts'       => [ 'delete_others_posts', 'delete_published_posts', 'delete_private_posts', 'delete_pages', 'delete_others_pages', 'delete_published_pages', 'delete_private_pages' ],
		'moderate_comments'  => [ 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_pages', 'edit_others_pages', 'edit_published_pages' ],
		'upload_files'       => [ 'edit_posts', 'edit_others_posts', 'edit_published_posts' ],
		'edit_products'      => [ 'edit_others_products', 'edit_published_products', 'edit_private_products', 'read_private_products', 'manage_product_terms', 'edit_product_terms', 'assign_product_terms', 'upload_files' ],
		'edit_shop_orders'   => [ 'edit_others_shop_orders', 'edit_published_shop_orders', 'edit_private_shop_orders', 'read_private_shop_orders' ],
		'edit_shop_coupons'  => [ 'edit_others_shop_coupons', 'edit_published_shop_coupons', 'edit_private_shop_coupons', 'read_private_shop_coupons' ],
	];

	/** 寫入或破壞性的工具另外需要的能力（發佈、分類標籤、刪除）。 */
	private const WRITE_EXTRAS = [
		'edit_posts'        => [ 'publish_posts', 'publish_pages', 'manage_categories', 'upload_files' ],
		'upload_files'      => [ 'delete_posts', 'delete_others_posts', 'delete_published_posts' ],
		'edit_products'     => [ 'publish_products', 'delete_products', 'delete_others_products', 'delete_published_products' ],
		'edit_shop_orders'  => [ 'publish_shop_orders' ],
		'edit_shop_coupons' => [ 'publish_shop_coupons', 'delete_shop_coupons', 'delete_others_shop_coupons', 'delete_published_shop_coupons' ],
	];

	/**
	 * 這個網站目前可以選的預設組合（商店管理要有商店工具包）。
	 *
	 * @return array<string, string> slug => 名稱。
	 */
	public static function presets(): array {
		$out = self::preset_labels();
		if ( ! self::store_available() ) {
			unset( $out['store'] );
		}
		return $out;
	}

	/** 商店工具包（WooCommerce 或 YS CART）有任一個可用。 */
	public static function store_available(): bool {
		$active = YSPackRegistry::active_packs();
		foreach ( self::STORE_PACKS as $slug ) {
			if ( isset( $active[ $slug ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 是不是已知的預設組合（清理用，不管目前可不可用）。
	 *
	 * @param string $slug 組合代稱。
	 */
	public static function is_preset( string $slug ): bool {
		return isset( self::PRESETS[ $slug ] );
	}

	/**
	 * 範圍的清理：presets 只收已知的五個（依固定順序）、tools 只收 ns/name 格式（去重、排序、最多 YSAccessPolicy::MAX_TOOLS 個）。
	 *
	 * @param mixed $raw 原始值。
	 * @return array{presets: string[], tools: string[]}
	 */
	public static function normalize_scope( $raw ): array {
		$raw     = is_array( $raw ) ? $raw : [];
		$presets = [];
		foreach ( (array) ( $raw['presets'] ?? [] ) as $slug ) {
			if ( is_string( $slug ) && self::is_preset( $slug ) ) {
				$presets[ $slug ] = true;
			}
		}
		$ordered = array_values( array_filter( array_keys( self::PRESETS ), static fn( string $s ): bool => isset( $presets[ $s ] ) ) );
		$tools   = [];
		foreach ( (array) ( $raw['tools'] ?? [] ) as $name ) {
			if ( is_string( $name ) && strlen( $name ) <= 191 && preg_match( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $name ) ) {
				$tools[ $name ] = true;
			}
		}
		$tools = array_keys( $tools );
		sort( $tools, SORT_STRING );
		return [
			'presets' => $ordered,
			'tools'   => array_slice( $tools, 0, YSAccessPolicy::MAX_TOOLS ),
		];
	}

	/**
	 * 兩個範圍取聯集。
	 *
	 * @param array<string, mixed> $a 範圍。
	 * @param array<string, mixed> $b 範圍。
	 * @return array{presets: string[], tools: string[]}
	 */
	public static function merge( array $a, array $b ): array {
		return self::normalize_scope(
			[
				'presets' => array_merge( (array) ( $a['presets'] ?? [] ), (array) ( $b['presets'] ?? [] ) ),
				'tools'   => array_merge( (array) ( $a['tools'] ?? [] ), (array) ( $b['tools'] ?? [] ) ),
			]
		);
	}

	/**
	 * 上限（$outer）有沒有涵蓋整個範圍（$inner）——快速建立「上限比範圍小時才加」的判斷。
	 *
	 * 比的是規則，不只是目前註冊的工具（之後新增的工具也要涵蓋）：
	 * - 範圍裡的每個預設組合：上限有「全部」、有同一個組合，或範圍的組合是「唯讀」而上限有任何一個組合（內容、SEO、商店都含唯讀）；
	 * - 範圍裡逐一勾的工具：上限包含它（YSToolScope::covers）。
	 *
	 * @param array<string, mixed> $inner 範圍。
	 * @param array<string, mixed> $outer 上限。
	 */
	public static function within( array $inner, array $outer ): bool {
		$inner   = self::normalize_scope( $inner );
		$outer   = self::normalize_scope( $outer );
		$presets = $outer['presets'];
		if ( in_array( 'all', $presets, true ) ) {
			return true;
		}
		foreach ( $inner['presets'] as $preset ) {
			if ( in_array( $preset, $presets, true ) ) {
				continue;
			}
			if ( 'read' === $preset && [] !== $presets ) {
				continue;
			}
			return false;
		}
		foreach ( $inner['tools'] as $tool ) {
			if ( ! self::covers( $outer, $tool ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * 範圍是不是空的（沒有組合也沒有工具）。
	 *
	 * @param array<string, mixed> $scope 範圍。
	 */
	public static function is_empty( array $scope ): bool {
		return [] === (array) ( $scope['presets'] ?? [] ) && [] === (array) ( $scope['tools'] ?? [] );
	}

	/**
	 * 工具家族（本外掛看工具包與類別；第三方：WooCommerce 官方（woocommerce/）與擴充（類別 woocommerce）算商店，
	 * 0.4.0-beta.1；其他一律 other，可用 filter ys_mcp_tool_family 歸類）。
	 *
	 * @param \WP_Ability $ability ability。
	 */
	public static function family( \WP_Ability $ability ): string {
		$name   = $ability->get_name();
		$family = self::FAMILY_OTHER;
		if ( ! YSAbilityPolicy::is_own( $name ) && ( 0 === strpos( $name, 'woocommerce/' ) || 'woocommerce' === (string) $ability->get_category() ) ) {
			$family = self::FAMILY_STORE;
		}
		if ( YSAbilityPolicy::is_own( $name ) ) {
			$pack     = (string) $ability->get_meta_item( 'ys_pack', '' );
			$category = (string) $ability->get_category();
			if ( 'core' === $pack ) {
				$family = ! in_array( $name, self::SITE_TOOLS_IN_CORE, true ) && in_array( $category, self::CONTENT_CORE_CATEGORIES, true ) ? self::FAMILY_CONTENT : self::FAMILY_SITE;
			} elseif ( in_array( $pack, self::CONTENT_PACKS, true ) ) {
				$family = self::FAMILY_CONTENT;
			} elseif ( in_array( $pack, self::SEO_PACKS, true ) ) {
				$family = in_array( $name, self::SITE_TOOLS_IN_SEO, true ) ? self::FAMILY_SITE : self::FAMILY_SEO;
			} elseif ( in_array( $pack, self::STORE_PACKS, true ) ) {
				$family = self::FAMILY_STORE;
			} else {
				$family = self::FAMILY_SITE;
			}
		}
		/**
		 * 工具家族（決定內容編輯、SEO、商店管理組合包不包含它）。只收 content／seo／store／site／other。
		 *
		 * @param string      $family  家族。
		 * @param \WP_Ability $ability ability。
		 */
		$filtered = apply_filters( 'ys_mcp_tool_family', $family, $ability );
		return in_array( $filtered, [ self::FAMILY_CONTENT, self::FAMILY_SEO, self::FAMILY_STORE, self::FAMILY_SITE, self::FAMILY_OTHER ], true ) ? $filtered : $family;
	}

	/**
	 * 預設組合包不包含這個工具。
	 *
	 * @param string           $preset  組合代稱。
	 * @param \WP_Ability|null $ability ability（null＝沒註冊：只有「全部」包含）。
	 */
	public static function preset_matches( string $preset, ?\WP_Ability $ability ): bool {
		if ( 'all' === $preset ) {
			return true;
		}
		if ( null === $ability || ! self::is_preset( $preset ) ) {
			return false;
		}
		if ( YSAbilityPolicy::RISK_READ === YSAbilityPolicy::risk( $ability ) ) {
			return true;
		}
		$family = self::family( $ability );
		switch ( $preset ) {
			case 'content':
				return self::FAMILY_CONTENT === $family;
			case 'seo':
				return self::FAMILY_SEO === $family || in_array( $ability->get_name(), self::SEO_EXTRA, true );
			case 'store':
				return self::FAMILY_STORE === $family;
		}
		return false;
	}

	/**
	 * 範圍包不包含這個工具（逐一勾選的，或任一個預設組合包含）。
	 *
	 * @param array<string, mixed> $scope 範圍。
	 * @param string               $name  ability 名稱。
	 */
	public static function covers( array $scope, string $name ): bool {
		// 0.4.0-beta.1：封鎖的（mcp-adapter/…）連「全部」、逐一勾都不含。
		if ( YSAbilityPolicy::is_blocked( $name ) ) {
			return false;
		}
		if ( in_array( $name, (array) ( $scope['tools'] ?? [] ), true ) ) {
			return true;
		}
		$presets = (array) ( $scope['presets'] ?? [] );
		if ( [] === $presets ) {
			return false;
		}
		if ( in_array( 'all', $presets, true ) ) {
			return true;
		}
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( ! $ability instanceof \WP_Ability ) {
			return false;
		}
		foreach ( $presets as $preset ) {
			if ( self::preset_matches( (string) $preset, $ability ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 範圍包含的已註冊工具名稱。
	 *
	 * @param array<string, mixed> $scope 範圍。
	 * @return string[]
	 */
	public static function expand( array $scope ): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return [];
		}
		$out = [];
		foreach ( wp_get_abilities() as $ability ) {
			if ( self::covers( $scope, $ability->get_name() ) ) {
				$out[] = $ability->get_name();
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * 是不是專用帳號不准有的能力。
	 *
	 * @param string $cap 能力。
	 */
	public static function is_forbidden_cap( string $cap ): bool {
		return in_array( $cap, self::FORBIDDEN_CAPS, true ) || 0 === strpos( $cap, 'manage_network' );
	}

	/**
	 * 第三方工具宣告的一般能力（meta ys_capability）只收這些；其他的工具列為用不到（安全審查 0.2.0-beta.2）。
	 * 可用 filter ys_mcp_assistant_third_party_caps 加，但禁用能力（is_forbidden_cap）永遠不給。
	 */
	public const THIRD_PARTY_CAPS = [ 'read', 'read_private_posts', 'read_private_pages', 'edit_posts', 'edit_pages', 'publish_posts', 'publish_pages', 'upload_files', 'moderate_comments', 'manage_categories' ];

	/**
	 * 讀取類能力（read、read_private_*）：唯讀工具只給這一類。
	 *
	 * @param string $cap 能力。
	 */
	public static function is_read_cap( string $cap ): bool {
		return 'read' === $cap || 0 === strpos( $cap, 'read_private_' );
	}

	/**
	 * 第三方工具可以拿到的能力白名單（已拿掉禁用能力）。
	 *
	 * @return string[]
	 */
	public static function third_party_caps(): array {
		/**
		 * 專用帳號精靈：第三方工具宣告的能力白名單。
		 *
		 * @param string[] $caps 能力。
		 */
		$caps = (array) apply_filters( 'ys_mcp_assistant_third_party_caps', self::THIRD_PARTY_CAPS );
		$out  = [];
		foreach ( $caps as $cap ) {
			if ( is_string( $cap ) && preg_match( '/^[a-z0-9_]{1,100}$/', $cap ) && ! self::is_forbidden_cap( $cap ) ) {
				$out[ $cap ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * 專用帳號要給的最小能力（設計稿 §6，0.2.0-beta.2 安全審查後收緊）：
	 * - 寫入、破壞性工具：工具的一般能力＋逐物件需要的（改別人、已發佈、私人的內容）＋寫入需要的（發佈、分類標籤、上傳）；
	 *   刪除類能力（delete_*）只給破壞性工具。每個能力都記下是哪個工具要的（reasons）。
	 * - 唯讀工具：只給 read／read_private_* 類能力。工具的一般能力不是讀取類（例如列文章要 edit_posts）時，
	 *   只有範圍裡的寫入工具已經用到這個能力才算用得到，否則列為用不到。
	 * - 第三方工具：宣告的能力要在白名單（third_party_caps）裡，否則列為用不到；沒宣告（meta.ys_capability）也列為用不到
	 *   （0.3.0-beta.1：原本算成用得到，但實際呼叫會被工具自己的 permission_callback 擋，可用數跟實際不符）；不加逐物件的能力。
	 * - 需要禁用能力的工具一律列為用不到。
	 *
	 * @param string[] $names ability 名稱。
	 * @return array{caps: string[], reasons: array<string, string>, unusable: array<string, string>, usable: string[], third_party: string[]}
	 */
	public static function caps_for( array $names ): array {
		$reasons  = [ 'read' => __( '基本能力（角色「AI 助理」本來就有）', 'ys-mcp' ) ];
		$unusable = [];
		$usable   = [];
		$third    = [];
		$readers  = [];
		$white    = self::third_party_caps();
		$add      = static function ( string $cap, string $why ) use ( &$reasons ): void {
			if ( '' !== $cap && ! self::is_forbidden_cap( $cap ) && ! isset( $reasons[ $cap ] ) ) {
				$reasons[ $cap ] = $why;
			}
		};
		// 第一輪：寫入與破壞性工具（寫入能力一定對應到範圍內實際的工具）。
		foreach ( $names as $name ) {
			$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( (string) $name ) : null;
			if ( ! $ability instanceof \WP_Ability ) {
				continue;
			}
			$name = $ability->get_name();
			$cap  = YSAbilityPolicy::general_capability( $ability );
			$own  = YSAbilityPolicy::is_own( $name );
			$risk = YSAbilityPolicy::risk( $ability );
			$tool = YSAbilityPolicy::tool_name( $name );
			if ( '' !== $cap && self::is_forbidden_cap( $cap ) ) {
				$unusable[ $name ] = sprintf( /* translators: %s: 能力 */ __( '需要 %s，專用帳號不給這個能力', 'ys-mcp' ), $cap );
				continue;
			}
			if ( $own && '' === $cap ) {
				$unusable[ $name ] = __( '工具沒有宣告需要的能力，專用帳號不給', 'ys-mcp' );
				continue;
			}
			// 第三方工具沒宣告 meta.ys_capability：不知道它的 permission_callback 要什麼，專用帳號只有白名單能力，
			// 實際呼叫多半會被它自己的權限檢查擋下（例：WordPress 核心的 core/get-site-info、core/get-environment-info）。
			// 不授權、不算進可用數（少數剛好用得到的也一樣，要用請改綁一般帳號或請工具宣告能力）。
			if ( ! $own && '' === $cap ) {
				$unusable[ $name ] = __( '第三方工具沒有宣告需要的能力（meta.ys_capability），專用帳號不給；要用請改用「指定權限 MCP」綁一般帳號', 'ys-mcp' );
				continue;
			}
			if ( ! $own && '' !== $cap && ! in_array( $cap, $white, true ) ) {
				$unusable[ $name ] = sprintf( /* translators: %s: 能力 */ __( '第三方工具宣告的能力 %s 不在專用帳號的能力白名單裡', 'ys-mcp' ), $cap );
				continue;
			}
			if ( YSAbilityPolicy::RISK_READ === $risk ) {
				$readers[ $name ] = [ $cap, $own, $tool ];
				continue;
			}
			$label = YSAbilityPolicy::risk_label( YSAbilityPolicy::RISK_DESTRUCTIVE === $risk ? $risk : YSAbilityPolicy::RISK_WRITE );
			$add( $cap, sprintf( /* translators: 1: 工具 2: 風險 */ __( '%1$s（%2$s）要用', 'ys-mcp' ), $tool, $label ) );
			if ( $own ) {
				foreach ( self::CAP_EXTRAS[ $cap ] ?? [] as $extra ) {
					$add( $extra, sprintf( /* translators: 1: 工具 2: 風險 */ __( '%1$s（%2$s）處理別人、已發佈或私人的內容要用', 'ys-mcp' ), $tool, $label ) );
				}
				foreach ( self::WRITE_EXTRAS[ $cap ] ?? [] as $extra ) {
					if ( 0 === strpos( $extra, 'delete_' ) && YSAbilityPolicy::RISK_DESTRUCTIVE !== $risk ) {
						continue;
					}
					$add( $extra, sprintf( /* translators: 1: 工具 2: 風險 */ __( '%1$s（%2$s）發佈、分類標籤、上傳或刪除要用', 'ys-mcp' ), $tool, $label ) );
				}
			}
			$usable[] = $name;
			if ( ! $own ) {
				$third[] = $name;
			}
		}
		// 第二輪：唯讀工具（只給讀取類能力；一般能力要寫入工具已經給了才用得到）。
		foreach ( $readers as $name => [ $cap, $own, $tool ] ) {
			if ( '' !== $cap && ! self::is_read_cap( $cap ) && ! isset( $reasons[ $cap ] ) ) {
				$unusable[ $name ] = sprintf( /* translators: 1: 能力 */ __( '唯讀範圍只給 read／read_private_* 類能力；這個工具要 %1$s，範圍裡沒有用到 %1$s 的寫入工具', 'ys-mcp' ), $cap );
				continue;
			}
			$add( $cap, sprintf( /* translators: 1: 工具 2: 風險 */ __( '%1$s（%2$s）要用', 'ys-mcp' ), $tool, YSAbilityPolicy::risk_label( YSAbilityPolicy::RISK_READ ) ) );
			if ( $own ) {
				foreach ( self::CAP_EXTRAS[ $cap ] ?? [] as $extra ) {
					if ( self::is_read_cap( $extra ) ) {
						$add( $extra, sprintf( /* translators: 1: 工具 2: 風險 */ __( '%1$s（%2$s）讀私人內容要用', 'ys-mcp' ), $tool, YSAbilityPolicy::risk_label( YSAbilityPolicy::RISK_READ ) ) );
					}
				}
			}
			$usable[] = $name;
			if ( ! $own ) {
				$third[] = $name;
			}
		}
		$list = array_keys( $reasons );
		sort( $list, SORT_STRING );
		sort( $usable, SORT_STRING );
		ksort( $reasons, SORT_STRING );
		return [
			'caps'        => $list,
			'reasons'     => $reasons,
			'unusable'    => $unusable,
			'usable'      => $usable,
			'third_party' => $third,
		];
	}
	/**
	 * 範圍的白話摘要（「唯讀、SEO＋3 個工具」）。
	 *
	 * @param array<string, mixed> $scope 範圍。
	 */
	public static function summary( array $scope ): string {
		$parts  = [];
		$labels = self::preset_labels();
		foreach ( (array) ( $scope['presets'] ?? [] ) as $slug ) {
			$parts[] = $labels[ $slug ] ?? (string) $slug;
		}
		$text  = [] === $parts ? '' : implode( __( '、', 'ys-mcp' ), $parts );
		$tools = count( (array) ( $scope['tools'] ?? [] ) );
		if ( $tools > 0 ) {
			$text = '' === $text
				/* translators: %s: 工具數量 */
				? sprintf( __( '%s 個工具', 'ys-mcp' ), $tools )
				/* translators: 1: 預設組合名稱 2: 另外勾的工具數量 */
				: sprintf( __( '%1$s＋%2$s 個工具', 'ys-mcp' ), $text, $tools );
		}
		return '' === $text ? __( '（沒有任何工具）', 'ys-mcp' ) : $text;
	}
}
