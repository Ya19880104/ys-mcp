<?php
/**
 * 寫入後清快取，以及 cache-purge 工具的單頁、整站清除
 *
 * 工具執行期間記下被改到的文章與「全站性」變更（option、選單、分類、主題、小工具等），成功後：
 * - 清 WordPress 物件快取裡的文章；
 * - 只改到文章時逐頁清（1.1.0）：每篇文章的網址（改網址、移到垃圾桶、刪除前的舊網址也算），加上會列出這篇文章的頁面
 *   （related_urls()：首頁、所屬分類與標籤等公開分類法的彙整頁與上層分類、文章類型彙整頁、feed，一般文章再加文章頁、作者與日期彙整，
 *   商品再加商店頁；改之前公開的也記改之前的），
 *   多語網站再加上各語言的網址，全部經 own_url() 只留本站網址。
 *   YS CACHE 用 YSCache::purgePage()（本機 HTML 與 CDN 的那一頁）；改到超過 PAGE_LIMIT 篇、網址超過 URL_LIMIT 個，
 *   或 YS CACHE 回報某一層（例如 YS CLOUD）只能整站清除時，改清整站。cache-purge 工具的 post_id 單頁只清那一頁（post_urls()）。
 * - 有全站性變更時清整站：YS CACHE 用 YSCache::purge( 'cdn' )（本機 HTML＋CDN；不重設 OPcache，所以不用 'all'）。
 * - 舊版 YS CACHE 沒有 purgePage()：逐頁退回 YSCache::purge( 'local' )（只清本機、整站）；
 *   清整站先 purge( 'local' ) 再 purge( 'cdn' )（舊版的 cdn 只清 CDN，不清本機 HTML）。
 * - LiteSpeed Cache、WP Rocket、W3 Total Cache、WP Super Cache、SiteGround Optimizer，以及 1.4.6 起的 FlyingPress、Cache Enabler、
 *   WP Fastest Cache、Breeze、Nginx Helper，照各自的單篇或整站函式清。沒裝就不呼叫。
 * - 1.4.6：只寫文章欄位的工具（精選圖片、post meta、ACF、附件）也記得到（META_HOOKS）；附件與變體改清所屬的文章；
 *   導覽、範本、頁首頁尾、表單這類印在每一頁上的共用版面（GLOBAL_POST_TYPES）改到就清整站。
 * - 1.4.7：別的外掛在文章更新、媒體上傳時順帶寫的 option（計數、紀錄、快取版本）不再算全站性變更。怎麼算由 begin() 的參數決定：
 *   直接改設定的工具每個 option 都算；其他工具只算每一頁都會用到的設定（GLOBAL_OPTIONS）；第三方 ability 看這次有沒有改到公開的內容。
 *   清整站的原因寫出是哪個設定、選單或分類。工具回錯誤、但途中已經改到東西時照樣清。
 * - 1.4.8：工具回「結果待確認」時，照這個工具改的東西決定清哪些頁（end() 的第三個參數）；看不出來才清整站。
 * - 1.4.9：網站關掉 YS CACHE 的「自動清除」時，寫入後不替它清（YS CACHE 自己也不清），稽核寫明；使用者叫 AI 清的
 *   cache-purge、cache-flush（manual()）照樣清。內容下架、設為私人、刪除時，YS CACHE 自己一定會清那一頁。
 * 其他快取外掛可以掛 ys_mcp_purge_cache；多語外掛的其他網址可以用 ys_mcp_purge_urls 補。
 *
 * 每一層的結果（快取、層、狀態 ok／skipped／error、說明）記在 report() 的 results，cache-purge 工具原樣回給 AI。
 *
 * @package YangSheep\MCP\Tools
 */

namespace YangSheep\MCP\Tools;

use YangSheep\MCP\Tools\Multilingual\YSMultilingualEnv;

defined( 'ABSPATH' ) || exit;

final class YSCachePurger {

	/** 一次逐頁清最多幾篇文章，超過就清整站。 */
	public const PAGE_LIMIT = 20;

	/** 一次逐頁清最多幾個網址（含相關網址與各語言），超過就清整站。 */
	public const URL_LIMIT = 100;

	/** YS CACHE 的類別。 */
	private const YS_CACHE = '\YangSheep\Cache\YSCache';

	/** 網站關掉「自動清除」時的說明（1.4.9；結果的 message 與稽核；1.8.0 起跟著目前語言）。 */
	private static function auto_off(): string {
		return __( '網站關掉了 YS CACHE 的「自動清除」，改完內容不清快取；要馬上更新請用 cache-purge 清', 'ys-mcp' );
	}

	/** @var int[] 改到的文章。 */
	private static array $posts = [];

	/** @var string[] 改之前的網址（改網址、移到垃圾桶、刪除前記下），以及 on_url() 記的網址。 */
	private static array $before = [];

	/** 有全站性的變更。 */
	private static bool $site_wide = false;

	/** option 變更怎麼算（begin() 的參數，1.4.7）：每個都算。給直接改設定的工具（option-update、啟用外掛…）。 */
	public const OPTIONS_ALL = 'all';

	/** option 變更怎麼算：只算 GLOBAL_OPTIONS。給文章、媒體、商品這類改內容的工具，別的外掛順帶寫的 option 不算。 */
	public const OPTIONS_GLOBAL = 'global';

	/**
	 * option 變更怎麼算：這次沒有改到公開的內容時每個都算，有改到時只算 GLOBAL_OPTIONS。
	 * 給不知道會改什麼的 ability（第三方、外掛的 REST 路由、排程）：只改設定的照樣清整站，改文章時順帶寫的不算。
	 */
	public const OPTIONS_ALONE = 'alone';

	/** 這次 option 變更怎麼算。 */
	private static string $options = self::OPTIONS_ALL;

	/** @var array<string, true> 算全站性變更的 option 名稱（給稽核訊息）。 */
	private static array $changed_options = [];

	/** @var array<string, int> option 開始寫的順序：先開始的是原因，別的外掛接在它的 hook 裡寫的會比它更早寫完（1.4.7）。 */
	private static array $option_order = [];

	/** @var array<string, true> OPTIONS_ALONE 時先記著的 option：結束時沒有改到公開的內容才算。 */
	private static array $other_options = [];

	/** @var array<string, true> 其他全站性變更（選單、分類項目、佈景主題…，給稽核訊息）。 */
	private static array $causes = [];

	/** 改之前就公開的文章或頁面（丟垃圾桶、刪除、下架後就看不出來），以及 on_url() 記的頁面（給 content_changed()）。 */
	private static bool $content = false;

	/** 正在記錄中。 */
	private static bool $tracking = false;

	/** 正在清快取（清除本身寫的 option 不算變更）。 */
	private static bool $purging = false;

	/** @var array<string, mixed> 上一次 end() 的清除結果。 */
	private static array $last = [];

	/** 文章變更的 hook（→ on_post）。附件更新不觸發 save_post，另外聽 attachment_updated（1.4.6）。 */
	private const POST_HOOKS = [ 'save_post', 'deleted_post', 'trashed_post', 'untrashed_post', 'set_object_terms', 'attachment_updated' ];

	/** 改之前要先記網址的 hook（→ on_post_before）。刪除附件不經過 before_delete_post，另外聽 delete_attachment（1.4.6）。 */
	private const BEFORE_HOOKS = [ 'pre_post_update', 'wp_trash_post', 'before_delete_post', 'delete_attachment' ];

	/**
	 * 文章欄位變更的 hook（→ on_post_meta，1.4.6）：精選圖片、post-meta-update、ACF 與已註冊的欄位、附件替代文字都只寫欄位，
	 * 不觸發 save_post。只在寫入工具執行期間記錄，所以不會被訪客瀏覽時寫的欄位（瀏覽計數之類）觸發。
	 */
	private const META_HOOKS = [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ];

	/** 不算內容變更的文章欄位（編輯鎖、YS MCP 自己的紀錄、跟著文章儲存一起寫的內部欄位）。 */
	private const QUIET_META = [ '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_encloseme', '_pingme', '_wp_desired_post_slug' ];

	/** 不算內容變更的文章欄位前綴。 */
	private const QUIET_META_PREFIXES = [ '_ys_mcp_', 'ys_mcp_', '_wp_trash_meta_' ];

	/** 沒有自己頁面的類型：變更時改清所屬的文章（附件另外清用它當精選圖片的文章）。 */
	private const CHILD_POST_TYPES = [ 'attachment', 'product_variation' ];

	/**
	 * 印在每一頁上、沒有自己網址的共用版面類型（1.4.6）：改到就清整站。清單跟 YS CACHE 的一樣，網站可以用 ys_mcp_global_post_types 增減。
	 */
	private const GLOBAL_POST_TYPES = [
		'custom_css', 'nav_menu_item', 'wp_block', 'wp_global_styles', 'wp_navigation', 'wp_template', 'wp_template_part',
		// 表單：欄位與設定印在每個放了這張表單的頁面裡。
		'wpcf7_contact_form', 'wpforms', 'jet-form-builder', 'kadence_form', 'mc4wp-form', 'metform-form', 'everest_form', 'sureforms_form',
		'forminator_forms', 'forminator_polls', 'forminator_quizzes',
		// 頁面產生器的頁首、頁尾、浮動按鈕、彈窗與列表範本。
		'elementor_library', 'elementor_component', 'elementor_snippet', 'elementor_font', 'elementor_icons',
		'e-floating-buttons', 'elementor-hf', 'elementskit_template', 'elementskit_content',
		'wpr_templates', 'wpr_mega_menu', 'ha_library', 'jet-theme-core', 'jet-engine', 'jet-popup', 'bricks_template',
		'et_pb_layout', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'et_code_snippet', 'et_theme_options',
		'fl-builder-template', 'fl-theme-layout', 'ct_template',
		'breakdance_template', 'breakdance_header', 'breakdance_footer', 'breakdance_block', 'brizy-layout', 'brizy-global-block',
		// 佈景的頁首、頁尾與共用區塊。
		'ct_content_block', 'kadence_element', 'kadence_header', 'kadence_navigation', 'kadence_lottie', 'kadence_vector', 'gp_elements',
		'astra-advanced-hook', 'oceanwp_library', 'blocks', 'cms_block',
		// 彈窗、投影片與表格。
		'popup', 'popup_theme', 'spectra-popup', 'ml-slider', 'ml-slide', 'tablepress_table',
		// 程式碼片段與追蹤事件（1.4.7）：WPCode、PixelYourSite。
		'wpcode', 'pys_event',
	];

	/**
	 * 每一頁都會用到、或會改到網址的設定（1.4.7）：不管哪個工具改到都清整站（例如刪掉的圖正好是網站標誌、丟掉的頁面正好是首頁）。
	 * 結尾的 * 代表開頭相同就算。網站可以用 ys_mcp_global_options 增減；加一個 '*' 就回到每個 option 都算。
	 */
	private const GLOBAL_OPTIONS = [
		// 網站名稱與標誌、首頁與網址。
		'blogname', 'blogdescription', 'site_icon', 'site_logo', 'home', 'siteurl', 'blog_public',
		'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'sticky_posts',
		'permalink_structure', 'category_base', 'tag_base',
		// 佈景主題、小工具、日期與語言。
		'template', 'stylesheet', 'theme_mods_*', 'sidebars_widgets', 'widget_*',
		'date_format', 'time_format', 'timezone_string', 'gmt_offset', 'WPLANG',
		// 頁首與選單常連到的購物車、結帳、會員頁。
		'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'ys_ec_page_*',
		// GreenShift 的全域類別與樣式。
		'gspb_global_settings',
		// YS CART 公開商品目錄的版本：商品、分類、價格改到，或取消訂單補回庫存時會換。YS CART 的商品不是 WordPress 文章，靠它才知道要清；
		// 改商品的工具自己標記要清哪些頁，不看它（YSCartPageCache 呼叫 settle_option()）。
		'ys_ec_product_sitemap_generation',
	];

	/** @var array<int, true> 已經展開過所屬文章的附件與變體（同一次寫入只查一次）。 */
	private static array $expanded = [];

	/** @var string[]|null 共用版面類型（篩選後，每次 begin() 重算）。 */
	private static ?array $global_types = null;

	/** @var string[]|null 每一頁都會用到的設定（篩選後，每次 begin() 重算）。 */
	private static ?array $global_options = null;

	/** 改到的共用版面類型（給稽核訊息；只記第一個）。 */
	private static string $layout = '';

	/** option 變更的 hook（→ on_option）。 */
	private const OPTION_HOOKS = [ 'updated_option', 'added_option', 'deleted_option' ];

	/** option 開始寫的 hook（→ on_option_start，1.4.7）：只記順序，有沒有寫成看 OPTION_HOOKS。 */
	private const OPTION_START_HOOKS = [ 'update_option', 'add_option', 'delete_option' ];

	/** 全站性變更的 hook（→ on_site_hook）=> 寫在稽核的說明。後四個 1.4.7 起。 */
	private const SITE_HOOKS = [
		'wp_update_nav_menu'        => '選單',
		'wp_update_nav_menu_item'   => '選單',
		'wp_delete_nav_menu'        => '選單',
		'created_term'              => '分類項目',
		'edited_term'               => '分類項目',
		'delete_term'               => '分類項目',
		'switch_theme'              => '佈景主題',
		'customize_save_after'      => '外觀自訂',
		'activated_plugin'          => '啟用外掛',
		'deactivated_plugin'        => '停用外掛',
		'upgrader_process_complete' => '更新外掛或佈景主題',
	];

	/**
	 * SITE_HOOKS 的說明（1.8.0，跟著目前語言）。分類項目的三個 hook 在 on_site_hook() 另外寫出分類法。
	 *
	 * @return array<string, string>
	 */
	private static function site_hook_labels(): array {
		return [
			'wp_update_nav_menu'        => __( '選單', 'ys-mcp' ),
			'wp_update_nav_menu_item'   => __( '選單', 'ys-mcp' ),
			'wp_delete_nav_menu'        => __( '選單', 'ys-mcp' ),
			'created_term'              => __( '分類項目', 'ys-mcp' ),
			'edited_term'               => __( '分類項目', 'ys-mcp' ),
			'delete_term'               => __( '分類項目', 'ys-mcp' ),
			'switch_theme'              => __( '佈景主題', 'ys-mcp' ),
			'customize_save_after'      => __( '外觀自訂', 'ys-mcp' ),
			'activated_plugin'          => __( '啟用外掛', 'ys-mcp' ),
			'deactivated_plugin'        => __( '停用外掛', 'ys-mcp' ),
			'upgrader_process_complete' => __( '更新外掛或佈景主題', 'ys-mcp' ),
		];
	}

	/** 留言變更的 hook（→ on_comment）。 */
	private const COMMENT_HOOKS = [ 'wp_set_comment_status', 'comment_post', 'deleted_comment' ];

	/** WooCommerce 只改庫存的 hook（直接寫資料表，不經過欄位 hook；→ on_wc_stock，1.4.6）。 */
	private const STOCK_HOOKS = [ 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status' ];

	/**
	 * 開始記錄。
	 *
	 * @param string $options 工具執行期間的 option 變更怎麼算（OPTIONS_*，1.4.7；依工具決定的在 YSAbilityPolicy::option_scope()）。
	 */
	public static function begin( string $options = self::OPTIONS_ALL ): void {
		self::$options   = in_array( $options, [ self::OPTIONS_GLOBAL, self::OPTIONS_ALONE ], true ) ? $options : self::OPTIONS_ALL;
		self::$site_wide = false;
		self::$tracking  = true;
		self::$last      = [];
		self::forget();
		self::hooks( 'add_action' );
		RankMath\YSRankMathSitemapWatch::start(); // Rank Math 的網站地圖：REST 進來的變更它自己不會接到（1.6.0）。
	}

	/**
	 * 背景寫入（Action Scheduler、WP-Cron）不經過工具呼叫：包起來記變更，做完清（1.4.7）。
	 * 已經在記錄中（工具裡同步跑）就直接執行，由外層清；YS CACHE 自己會接到文章與商品的變更，裝了就不重複清。
	 *
	 * @param callable $write 寫入。
	 * @return mixed 寫入的結果。
	 */
	public static function track( callable $write ) {
		if ( self::$tracking || self::ys_cache_watches() ) {
			return $write();
		}
		self::begin( self::OPTIONS_GLOBAL );
		try {
			return $write();
		} finally {
			self::end( true );
		}
	}

	/** YS CACHE 0.2.0-beta.12 起自己會偵測文章、商品與外掛資料表（JetEngine 自訂內容類型等）的寫入。 */
	private static function ys_cache_watches(): bool {
		return class_exists( self::YS_CACHE ) && defined( 'YS_CACHE_VERSION' ) && version_compare( (string) YS_CACHE_VERSION, '0.2.0b12', '>=' ); // b12 就是 beta.12，version_compare() 當成同一版。
	}

	/** 清掉這次記的東西（開始前與結束後）。 */
	private static function forget(): void {
		self::$posts           = [];
		self::$before          = [];
		self::$expanded        = [];
		self::$global_types    = null;
		self::$global_options  = null;
		self::$layout          = '';
		self::$changed_options = [];
		self::$option_order    = [];
		self::$other_options   = [];
		self::$causes          = [];
		self::$content         = false;
	}

	/**
	 * 結束記錄；有改到東西就清快取。回傳清了哪些快取（給稽核訊息；完整結果用 last()）。
	 *
	 * 工具回錯誤時（1.4.7）：途中已經改到的照樣清（例如商品的其他欄位存了、只有描述被換回）；只有順帶寫的 option 不算。
	 * 錯誤碼是「結果待確認」（_uncertain 結尾）：問 $unsure 該標記哪些頁，它不認得就清整站（1.4.8）。途中記到別的東西
	 * （例如先上傳的圖片）也一樣要問：那不是這次要改的內容。
	 *
	 * @param bool          $succeeded 工具是否成功。
	 * @param string        $error     失敗的錯誤碼。
	 * @param callable|null $unsure    結果待確認時，照這個工具改的東西標記要清哪些頁；回 true＝處理好了（可以一頁都不用清）。
	 * @return string[]
	 */
	public static function end( bool $succeeded, string $error = '', ?callable $unsure = null ): array {
		self::hooks( 'remove_action' );
		self::$tracking = false;

		if ( $succeeded && [] !== self::$other_options && ! self::content_changed() ) {
			// OPTIONS_ALONE：只改了設定、沒有改到公開的內容，這些 option 就是這次要改的東西。
			self::$changed_options += self::$other_options;
		}
		if ( ! $succeeded && str_ends_with( $error, '_uncertain' ) && ( null === $unsure || true !== $unsure() ) ) {
			self::on_site_wide( __( '結果待確認的寫入', 'ys-mcp' ) );
		}
		if ( self::$site_wide || [] !== self::$changed_options || [] !== self::$posts || [] !== self::$before ) {
			self::$last = self::report( array_values( array_unique( self::$posts ) ), self::$site_wide || [] !== self::$changed_options, self::$before );
		}
		self::forget();
		return self::$last['caches'] ?? [];
	}

	/**
	 * 這次有沒有改到訪客看得到的文章或頁面（OPTIONS_ALONE 用）。只有草稿或只有媒體檔不算：上傳圖片再存進設定時，
	 * 要清的是那個設定影響的頁面，跟順帶寫的設定分不出來，就照設定算。
	 */
	private static function content_changed(): bool {
		if ( self::$content ) {
			return true;
		}
		foreach ( array_unique( self::$posts ) as $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post && 'attachment' !== $post->post_type && is_post_publicly_viewable( $post ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 上一次 end() 的清除結果（沒有清就是空陣列）。
	 *
	 * @return array<string, mixed>
	 */
	public static function last(): array {
		return self::$last;
	}

	/**
	 * 上一次 end() 因為網站關掉「自動清除」而沒有清：回說明（給稽核訊息）；不是這種情況回空字串（1.4.9）。
	 */
	public static function held(): string {
		foreach ( (array) ( self::$last['results'] ?? [] ) as $row ) {
			if ( self::auto_off() === ( $row['message'] ?? '' ) ) {
				return self::auto_off();
			}
		}
		return '';
	}

	/**
	 * 文章變更。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function on_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! self::$purging && $post_id > 0 && ! wp_is_post_revision( $post_id ) ) {
			self::$posts[] = $post_id;
			self::expand( $post_id );
		}
	}

	/**
	 * 文章欄位變更（1.4.6）：內部欄位不算；只記公開的文章、共用版面與附件、變體（草稿改欄位不用清）。
	 *
	 * @param int|int[] $meta_id   欄位 ID（刪除時是陣列，不使用）。
	 * @param int       $object_id 文章 ID。
	 * @param string    $meta_key  欄位名稱。
	 */
	public static function on_post_meta( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		$post_id = (int) $object_id;
		$key     = (string) $meta_key;
		if ( self::$purging || $post_id <= 0 || in_array( $key, self::QUIET_META, true ) ) {
			return;
		}
		foreach ( self::QUIET_META_PREFIXES as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return;
			}
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'revision' === $post->post_type ) {
			return;
		}
		if ( is_post_publicly_viewable( $post ) || self::is_global_type( $post->post_type ) || in_array( $post->post_type, self::CHILD_POST_TYPES, true ) ) {
			self::on_post( $post_id );
		}
	}

	/**
	 * WooCommerce 庫存或庫存狀態變更（1.4.6）：記那個商品；變體由 expand() 換成所屬商品。
	 *
	 * @param int|\WC_Product $product 商品 ID 或商品物件（*_set_stock 給物件，*_set_stock_status 給 ID）。
	 */
	public static function on_wc_stock( $product ): void {
		$id = is_object( $product ) && method_exists( $product, 'get_id' ) ? (int) $product->get_id() : ( is_numeric( $product ) ? (int) $product : 0 );
		self::on_post( $id );
	}

	/**
	 * 共用版面類型改到就記成全站變更；附件與變體加上所屬的文章（附件另外加用它當精選圖片的文章）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	private static function expand( int $post_id ): void {
		if ( isset( self::$expanded[ $post_id ] ) ) {
			return;
		}
		self::$expanded[ $post_id ] = true;
		$post                       = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( self::is_global_type( $post->post_type ) ) {
			if ( ! self::$purging ) {
				self::$site_wide = true;
				self::$layout    = '' !== self::$layout ? self::$layout : $post->post_type;
			}
			return;
		}
		if ( ! in_array( $post->post_type, self::CHILD_POST_TYPES, true ) ) {
			return;
		}
		$parent = (int) $post->post_parent;
		if ( $parent > 0 && $parent !== $post_id ) {
			self::$posts[] = $parent;
		}
		if ( 'attachment' === $post->post_type ) {
			global $wpdb;
			// 多查一篇：超過 PAGE_LIMIT 篇時 report() 會改清整站。
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT %d", (string) $post_id, self::PAGE_LIMIT + 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( (array) $ids as $id ) {
				if ( (int) $id > 0 && (int) $id !== $post_id ) {
					self::$posts[] = (int) $id;
				}
			}
		}
	}

	/**
	 * 是不是印在每一頁上的共用版面類型（ys_mcp_global_post_types 可以增減）。
	 *
	 * @param string $type 文章類型。
	 */
	public static function is_global_type( string $type ): bool {
		if ( null === self::$global_types ) {
			/**
			 * 印在每一頁上、改到要清整站的文章類型（導覽、範本、頁首頁尾、表單等）。
			 *
			 * @param string[] $types 文章類型。
			 */
			self::$global_types = array_values( array_filter( (array) apply_filters( 'ys_mcp_global_post_types', self::GLOBAL_POST_TYPES ), 'is_string' ) );
		}
		return in_array( $type, self::$global_types, true );
	}

	/**
	 * 文章改之前（更新、移到垃圾桶、永久刪除）：公開的文章先記下目前的網址與相關網址（改之前的分類、標籤），
	 * 改完網址變了、不公開了或換了分類，也清得到舊的那幾頁。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function on_post_before( $post_id ): void {
		$post_id = (int) $post_id;
		if ( self::$purging || $post_id <= 0 || wp_is_post_revision( $post_id ) ) {
			return;
		}
		// 刪除後就查不到類型與所屬文章：共用版面、附件與變體在改之前先展開（1.4.6）。
		self::expand( $post_id );
		if ( count( self::$before ) > self::URL_LIMIT ) {
			return;
		}
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post && str_ends_with( (string) $post->post_name, '__trashed' ) && 'trash' !== $post->post_status ) {
			// 移到垃圾桶時 wp_insert_post 先把 post_name 加上 __trashed 才觸發 pre_post_update：用原本的 slug 算舊網址。
			$post            = clone $post;
			$post->post_name = substr( (string) $post->post_name, 0, -strlen( '__trashed' ) );
		}
		$url = $post instanceof \WP_Post ? self::permalink( $post ) : '';
		if ( '' !== $url ) {
			self::$before  = array_merge( self::$before, [ $url ], self::related_urls( $post ) );
			self::$before  = array_values( array_unique( self::$before ) );
			self::$content = self::$content || 'attachment' !== $post->post_type;
		}
	}

	/**
	 * 是不是每一頁都會用到的設定（ys_mcp_global_options 可以增減；結尾 * 代表開頭相同就算）。
	 *
	 * @param string $option option 名稱。
	 */
	public static function is_global_option( string $option ): bool {
		if ( null === self::$global_options ) {
			/**
			 * 每一頁都會用到、不管哪個工具改到都要清整站的設定。結尾的 * 代表開頭相同就算；只放一個 '*' 就是每個 option 都算。
			 *
			 * @param string[] $options option 名稱。
			 */
			self::$global_options = array_values( array_filter( (array) apply_filters( 'ys_mcp_global_options', self::GLOBAL_OPTIONS ), 'is_string' ) );
		}
		foreach ( self::$global_options as $name ) {
			if ( $name === $option || ( str_ends_with( $name, '*' ) && 0 === strpos( $option, substr( $name, 0, -1 ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * option 變更：暫存與 cron 之類的內部 option 不算；其他的照 begin() 的參數（1.4.7）。
	 *
	 * @param string $option option 名稱。
	 */
	public static function on_option( $option ): void {
		if ( self::$purging ) {
			return;
		}
		$option = (string) $option;
		foreach ( [ '_transient', '_site_transient', 'cron', 'ys_mcp_', 'rewrite_rules' ] as $quiet ) {
			if ( 0 === strpos( $option, $quiet ) ) {
				return;
			}
		}
		if ( self::OPTIONS_ALL === self::$options || self::is_global_option( $option ) ) {
			self::$changed_options[ $option ] = true;
		} elseif ( self::OPTIONS_ALONE === self::$options ) {
			self::$other_options[ $option ] = true;
		}
	}

	/**
	 * option 開始寫：記下順序，原因把先開始的寫在前面。
	 *
	 * @param string $option option 名稱。
	 */
	public static function on_option_start( $option ): void {
		if ( ! self::$purging ) {
			self::$option_order[ (string) $option ] ??= count( self::$option_order );
		}
	}

	/**
	 * 這個 option 是這次寫入自己帶出來的，工具已經另外標記要清哪些頁，不要再當成設定變更（1.4.7）。
	 * 例如改 YS CART 的商品會跟著換商品目錄的版本：草稿不用清、隱藏的商品只清它自己的頁，不該因為那個版本就清整站。
	 *
	 * @param string $option option 名稱。
	 */
	public static function settle_option( string $option ): void {
		unset( self::$changed_options[ $option ], self::$other_options[ $option ] );
	}

	/**
	 * 留言變更：清留言所屬文章的快取（刪除後查不到文章就算了）。
	 *
	 * @param int|string $comment_id 留言 ID。
	 */
	public static function on_comment( $comment_id ): void {
		if ( self::$purging ) {
			return;
		}
		$comment = get_comment( (int) $comment_id );
		if ( $comment instanceof \WP_Comment && (int) $comment->comment_post_ID > 0 ) {
			self::$posts[] = (int) $comment->comment_post_ID;
		}
	}

	/**
	 * 不是 WordPress 文章的頁面改了（例如 YS CART 的商品頁，1.4.7）：工具結束時跟文章一樣逐頁清。
	 * 帶查詢字串的（/shop/?product=…）改清同一個路徑、不帶查詢字串的那一頁：單頁清除只收沒有查詢字串的網址，
	 * YS CACHE 清一個路徑時會連同這個路徑帶查詢字串的副本一起清。
	 *
	 * @param string $url 網址（只收本站的，見 own_url()）。
	 */
	public static function on_url( string $url ): void {
		$url = (string) preg_replace( '/[?#].*$/s', '', $url );
		if ( ! self::$purging && '' !== $url ) {
			self::$before[] = $url;
			self::$content  = true;
		}
	}

	/**
	 * 全站性變更：工具改到 hook 記不到、但每一頁都看得到的東西時自己呼叫（全域類別、轉址、SEO 設定、多語規則…）。
	 *
	 * @param mixed $why 改了什麼（給稽核訊息，1.4.7）；沒寫就用概括的說法。
	 */
	public static function on_site_wide( $why = '' ): void {
		if ( self::$purging ) {
			return;
		}
		self::$site_wide = true;
		if ( is_string( $why ) && '' !== $why ) {
			self::$causes[ $why ] = true;
		}
	}

	/**
	 * 工具寫了沒有 hook 的外掛資料表，看不出內容印在哪些頁（例如 JetEngine 的自訂內容類型，1.4.7）：清整站。
	 * YS CACHE 自己會偵測這種資料表（ys_cache_watches()），裝了就不重複清；但它只看能編輯文章（edit_posts）的人改的，
	 * JetEngine 的自訂內容類型可以指定別的權限，沒有 edit_posts 的帳號改到時照樣自己清（1.4.8）。
	 *
	 * @param string $why 改了什麼（給稽核訊息）。
	 */
	public static function on_plugin_table( string $why ): void {
		if ( ! self::ys_cache_watches() || ! current_user_can( 'edit_posts' ) ) {
			self::on_site_wide( $why );
		}
	}

	/**
	 * SITE_HOOKS 的變更：選單、分類項目、佈景主題、外掛（1.4.7 起在稽核寫出是哪一種）。
	 *
	 * @param mixed ...$args hook 的參數（分類項目的三個 hook 第三個是分類法）。
	 */
	public static function on_site_hook( ...$args ): void {
		$hook   = (string) current_action();
		$labels = self::site_hook_labels();
		$why    = $labels[ $hook ] ?? '';
		if ( in_array( $hook, [ 'created_term', 'edited_term', 'delete_term' ], true ) && is_string( $args[2] ?? null ) ) {
			// 選單也是一種分類項目（nav_menu）。
			$why = 'nav_menu' === $args[2] ? $labels['wp_update_nav_menu'] : sprintf( /* translators: %s: 分類法代稱 */ __( '分類項目 %s', 'ys-mcp' ), $args[2] );
		}
		self::on_site_wide( $why );
	}

	/**
	 * 清整站的原因：寫出改到的設定（最多 3 個名稱）、選單、分類項目、共用版面這些來源（1.4.7）。
	 * 設定寫在最前面，先開始寫的排第一：改設定時別的外掛可能跟著改它的版面文章或寫自己的設定
	 * （改網站標題，Elementor 會更新它的樣式套件，其他外掛再因為那次存檔寫設定），要看得出是從哪個設定開始的。
	 */
	private static function site_reason(): string {
		if ( '' !== self::$layout && [] === self::$causes && [] === self::$changed_options ) {
			return self::layout_reason( self::$layout );
		}
		$short   = static fn( $text ): string => mb_strlen( (string) $text ) > 64 ? mb_substr( (string) $text, 0, 63 ) . '…' : (string) $text;
		$causes  = array_map( $short, array_keys( self::$causes ) );
		$options = array_keys( self::$changed_options );
		usort( $options, static fn( $a, $b ): int => ( self::$option_order[ $a ] ?? PHP_INT_MAX ) <=> ( self::$option_order[ $b ] ?? PHP_INT_MAX ) );
		$options = array_map( $short, $options );
		if ( [] !== $options ) {
			$total = count( $options );
			$names = implode( __( '、', 'ys-mcp' ), array_slice( $options, 0, 3 ) );
			array_unshift( $causes, $total > 3 ? sprintf( /* translators: 1: 設定名稱 2: 總數 */ __( '設定 %1$s 等 %2$s 個', 'ys-mcp' ), $names, $total ) : sprintf( /* translators: %s: 設定名稱 */ __( '設定 %s', 'ys-mcp' ), $names ) );
		}
		if ( '' !== self::$layout ) {
			$causes[] = sprintf( /* translators: %s: 文章類型 */ __( '共用版面 %s', 'ys-mcp' ), self::$layout );
		}
		return sprintf( /* translators: %s: 改了什麼 */ __( '有全站性的變更（%s）', 'ys-mcp' ), [] !== $causes ? implode( __( '；', 'ys-mcp' ), array_slice( $causes, 0, 4 ) ) : __( '設定、選單、分類、主題或版面', 'ys-mcp' ) );
	}

	/**
	 * 只改到共用版面時的原因。
	 *
	 * @param string $type 文章類型。
	 */
	private static function layout_reason( string $type ): string {
		return sprintf( /* translators: %s: 文章類型 */ __( '改到每一頁都有的共用版面（%s）', 'ys-mcp' ), $type );
	}

	/**
	 * 清快取（舊介面：第三方呼叫）。回傳清了哪些快取。
	 *
	 * @param int[] $post_ids  文章。
	 * @param bool  $site_wide 全站。
	 * @return string[]
	 */
	public static function purge( array $post_ids, bool $site_wide ): array {
		return self::report( $post_ids, $site_wide )['caches'];
	}

	/**
	 * 清快取並回傳每一層的結果。
	 * 只有文章變更時逐頁清；全站性變更、文章或網址太多、YS CACHE 說某一層只能整站清時清整站。
	 *
	 * @param int[]    $post_ids   改到的文章。
	 * @param bool     $site_wide  有全站性變更。
	 * @param string[] $extra_urls 另外要清的網址（例如改之前的舊網址）。
	 * @return array{scope: string, reason: string, urls: string[], results: array<int, array<string, string>>, caches: string[]}
	 */
	public static function report( array $post_ids, bool $site_wide, array $extra_urls = [] ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		foreach ( $post_ids as $id ) {
			clean_post_cache( $id );
		}
		$reason = $site_wide ? self::site_reason() : '';
		$urls   = [];
		if ( ! $site_wide ) {
			foreach ( $post_ids as $id ) {
				$type = get_post_type( $id );
				if ( is_string( $type ) && self::is_global_type( $type ) ) {
					// 導覽、範本、頁首頁尾這類印在每一頁上、沒有自己網址的版面（1.4.6）。
					$site_wide = true;
					$reason    = self::layout_reason( $type );
					break;
				}
			}
		}
		if ( ! $site_wide && count( $post_ids ) > self::PAGE_LIMIT ) {
			$site_wide = true;
			$reason    = sprintf( /* translators: 1: 篇數 2: 上限 */ __( '改到 %1$s 篇，超過 %2$s 篇改清整站', 'ys-mcp' ), count( $post_ids ), self::PAGE_LIMIT );
		}
		if ( ! $site_wide ) {
			$urls = $extra_urls;
			foreach ( $post_ids as $id ) {
				$url = self::permalink( $id );
				if ( '' !== $url ) {
					$urls[] = $url;
					$urls   = array_merge( $urls, self::related_urls( $id ) );
				}
			}
			$urls = self::with_languages( $urls, $post_ids );
			if ( count( $urls ) > self::URL_LIMIT ) {
				$site_wide = true;
				$reason    = sprintf( /* translators: 1: 網址數 2: 上限 */ __( '%1$s 個網址，超過 %2$s 個改清整站', 'ys-mcp' ), count( $urls ), self::URL_LIMIT );
				$urls      = [];
			}
		}
		if ( $site_wide ) {
			return self::run( 'site', [], $post_ids, $reason, true );
		}
		return self::run( 'page', $urls, $post_ids, '', true );
	}

	/**
	 * cache-purge 工具：清一頁（給網址）或整站。網址要先經 own_url() 驗證。
	 *
	 * @param string   $scope    page 或 site。
	 * @param string[] $urls     要清的網址（page）。
	 * @param int[]    $post_ids 對應的文章（page，給其他快取外掛用；沒有就空陣列）。
	 * @return array{scope: string, reason: string, urls: string[], results: array<int, array<string, string>>, caches: string[]}
	 */
	public static function manual( string $scope, array $urls, array $post_ids ): array {
		foreach ( $post_ids as $id ) {
			clean_post_cache( (int) $id );
		}
		return 'site' === $scope ? self::run( 'site', [], [], '手動清整站', false ) : self::run( 'page', $urls, $post_ids, '', false );
	}

	/**
	 * 一篇文章公開時的網址（含各語言），不公開或找不到回空陣列。
	 *
	 * @param int $post_id 文章 ID。
	 * @return string[]
	 */
	public static function post_urls( int $post_id ): array {
		$url = self::permalink( $post_id );
		return '' === $url ? [] : self::with_languages( [ $url ], [ $post_id ] );
	}

	/**
	 * 一篇公開文章被列出的頁面（只改文章時跟文章一起清）：首頁、所屬的公開分類法項目的彙整頁（含上層分類）、
	 * 文章類型彙整頁、feed（一般文章＝網站 feed；有彙整頁的自訂類型＝那個類型的 feed）。
	 * 不公開的文章回空陣列。回傳的是原始網址，呼叫端再經 own_url() 只留本站的（例如沒開固定網址時帶 ? 的彙整頁會被丟掉）。
	 *
	 * @param int|\WP_Post $post 文章 ID 或文章物件（改之前的狀態可以傳物件）。
	 * @return string[]
	 */
	public static function related_urls( $post ): array {
		$post = get_post( $post );
		if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
			return [];
		}
		$urls = [ home_url( '/' ) ];
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( ! $taxonomy instanceof \WP_Taxonomy || ! $taxonomy->public || ! $taxonomy->publicly_queryable ) {
				continue;
			}
			$terms = get_the_terms( $post, $taxonomy->name );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$ids = array_merge( [ (int) $term->term_id ], $taxonomy->hierarchical ? array_map( 'intval', get_ancestors( (int) $term->term_id, $taxonomy->name, 'taxonomy' ) ) : [] );
				foreach ( $ids as $term_id ) {
					$link = get_term_link( $term_id, $taxonomy->name );
					if ( is_string( $link ) ) {
						$urls[] = $link;
					}
				}
			}
		}
		$archive = get_post_type_archive_link( $post->post_type );
		if ( is_string( $archive ) ) {
			$urls[] = $archive;
		}
		if ( 'post' === $post->post_type ) {
			// 1.4.6：靜態首頁的網站，文章列表在「文章頁」（page_for_posts）；一般文章也列在作者與日期彙整頁。
			$blog = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
			if ( $blog > 0 ) {
				$link = get_permalink( $blog );
				if ( is_string( $link ) && '' !== $link ) {
					$urls[] = $link;
				}
			}
			if ( (int) $post->post_author > 0 ) {
				$urls[] = get_author_posts_url( (int) $post->post_author );
			}
			$time = strtotime( (string) $post->post_date );
			if ( false !== $time ) {
				$y      = (int) gmdate( 'Y', $time );
				$m      = (int) gmdate( 'm', $time );
				$urls[] = get_year_link( $y );
				$urls[] = get_month_link( $y, $m );
				$urls[] = get_day_link( $y, $m, (int) gmdate( 'd', $time ) );
			}
		}
		if ( 'product' === $post->post_type && function_exists( 'wc_get_page_id' ) ) {
			// 1.4.6：WooCommerce 的商店頁網址可能跟商品類型的彙整網址不一樣。
			$shop = (int) wc_get_page_id( 'shop' );
			if ( $shop > 0 ) {
				$link = get_permalink( $shop );
				if ( is_string( $link ) && '' !== $link ) {
					$urls[] = $link;
				}
			}
		}
		$feed = 'post' === $post->post_type ? get_feed_link() : ( is_string( $archive ) ? get_post_type_archive_feed_link( $post->post_type ) : false );
		if ( is_string( $feed ) ) {
			$urls[] = $feed;
		}
		return array_values( array_unique( $urls ) );
	}

	/**
	 * 本站的網址才收：主機與連接埠相同、在網站路徑底下、沒有帳號密碼、查詢字串、錨點、. 與 .. 段、編碼過的斜線。
	 * 通過回正規化的網址（協定換成本站的），不通過回 WP_Error（說明原因）。
	 *
	 * @param string $url 網址。
	 * @return string|\WP_Error
	 */
	public static function own_url( string $url ) {
		$url  = trim( $url );
		$site = wp_parse_url( home_url( '/' ) );
		$home = is_array( $site ) ? (string) ( $site['host'] ?? '' ) : '';
		if ( '' === $url || strlen( $url ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return new \WP_Error( 'ys_mcp_cache_url_invalid', '網址格式不對（空白、太長或有控制字元）。' );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( (string) $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
			return new \WP_Error( 'ys_mcp_cache_url_invalid', '要給完整的網址（http:// 或 https:// 開頭）。' );
		}
		if ( '' === $home || 0 !== strcasecmp( (string) $parts['host'], $home ) ) {
			return new \WP_Error( 'ys_mcp_cache_url_foreign', '只能清本站（' . $home . '）的網址，其他網站的網址不收。' );
		}
		$scheme    = strtolower( (string) ( $site['scheme'] ?? 'https' ) );
		$default   = 'https' === $scheme ? 443 : 80;
		$site_port = (int) ( $site['port'] ?? $default );
		// 沒寫連接埠就當成本站的（http:// 開頭的本站網址照收，協定換成本站的）；有寫就要跟本站一樣。
		if ( isset( $parts['port'] ) && (int) $parts['port'] !== $site_port ) {
			return new \WP_Error( 'ys_mcp_cache_url_foreign', '只能清本站（' . $home . '）的網址，連接埠不同。' );
		}
		if ( array_intersect( [ 'user', 'pass', 'query', 'fragment' ], array_keys( $parts ) ) ) {
			return new \WP_Error( 'ys_mcp_cache_url_invalid', '網址不能有帳號密碼、? 查詢字串或 # 錨點；頁面快取只存沒有查詢字串的網址。' );
		}
		$path     = (string) ( $parts['path'] ?? '/' );
		$path     = '' === $path ? '/' : $path;
		$decoded  = rawurldecode( $path );
		$base     = rtrim( rawurldecode( (string) ( $site['path'] ?? '/' ) ), '/' );
		$in_scope = $decoded === $base || 0 === strpos( $decoded, $base . '/' );
		// 規則跟 YS CACHE 的單頁清除一樣：編碼過的斜線、反斜線、% 本身與不完整的 % 編碼不收。
		if ( 0 !== strpos( $path, '/' ) || false !== strpos( $path, '//' ) || preg_match( '~%(?:2f|5c|25)|%(?![0-9a-f]{2})~i', $path )
			|| preg_match( '~[\x00-\x20\x7f?#\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $decoded ) || ! $in_scope ) {
			return new \WP_Error( 'ys_mcp_cache_url_invalid', '網址的路徑不對（要在本站的路徑底下，不能有 . 或 .. 段、編碼過的斜線或不完整的 % 編碼）。' );
		}
		$authority = $scheme . '://' . $home . ( isset( $site['port'] ) && (int) $site['port'] !== $default ? ':' . (int) $site['port'] : '' );
		return $authority . $path;
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 掛上或拿掉記錄用的 hook。
	 *
	 * @param string $fn add_action 或 remove_action。
	 */
	private static function hooks( string $fn ): void {
		foreach ( self::POST_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_post' ], 99 );
		}
		foreach ( self::BEFORE_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_post_before' ], 1 );
		}
		foreach ( self::OPTION_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_option' ], 99 );
		}
		foreach ( self::OPTION_START_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_option_start' ], 1 );
		}
		foreach ( array_keys( self::SITE_HOOKS ) as $hook ) {
			$fn( $hook, [ self::class, 'on_site_hook' ], 99, 3 );
		}
		foreach ( self::COMMENT_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_comment' ], 99 );
		}
		foreach ( self::META_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_post_meta' ], 99, 3 );
		}
		foreach ( self::STOCK_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_wc_stock' ], 99 );
		}
	}

	/**
	 * 公開文章目前的網址；不公開（草稿、私密、不公開的類型）或找不到回空字串。
	 *
	 * @param int|\WP_Post $post_id 文章 ID 或文章物件。
	 */
	private static function permalink( $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
			return '';
		}
		$url = get_permalink( $post );
		return is_string( $url ) && '' !== $url ? $url : '';
	}

	/**
	 * 加上各語言的網址（TranslatePress：同一篇文章各語言一個網址），再交給 ys_mcp_purge_urls。只留本站的、去重。
	 *
	 * @param string[] $urls     網址。
	 * @param int[]    $post_ids 文章。
	 * @return string[]
	 */
	private static function with_languages( array $urls, array $post_ids ): array {
		$all = $urls;
		if ( [] !== $urls && class_exists( YSMultilingualEnv::class ) && YSMultilingualEnv::tp_available() ) {
			$default = YSMultilingualEnv::default_language();
			foreach ( YSMultilingualEnv::published_languages() as $language ) {
				if ( $language === $default ) {
					continue;
				}
				foreach ( $urls as $url ) {
					$all[] = YSMultilingualEnv::url_for_language( $language, $url );
				}
			}
		}
		/**
		 * 逐頁清除前，補上同一篇文章的其他網址（例如其他多語外掛的語言網址）。只收本站的網址。
		 *
		 * @param string[] $all      網址。
		 * @param int[]    $post_ids 改到的文章。
		 */
		$all = (array) apply_filters( 'ys_mcp_purge_urls', $all, $post_ids );
		$out = [];
		foreach ( $all as $url ) {
			$own = is_string( $url ) ? self::own_url( $url ) : null;
			if ( is_string( $own ) ) {
				$out[ $own ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * 實際清除。
	 *
	 * @param string   $scope    page 或 site。
	 * @param string[] $urls     page 的網址。
	 * @param int[]    $post_ids 文章（其他快取外掛逐篇清用）。
	 * @param string   $reason   清整站的原因。
	 * @param bool     $auto     寫入後自動清（YS CACHE 某一層只能整站清時自動改清整站；網站關掉「自動清除」時不清 YS CACHE）；
	 *                           手動照清，某一層只能整站清時不自動改，回報給 AI。
	 * @return array{scope: string, reason: string, urls: string[], results: array<int, array<string, string>>, caches: string[]}
	 */
	private static function run( string $scope, array $urls, array $post_ids, string $reason, bool $auto ): array {
		self::$purging = true;
		try {
			$results = [];
			$caches  = [];

			// YS CACHE。
			if ( $auto && self::ys_cache_auto_off() ) {
				$results[] = [
					'cache'   => 'YS CACHE',
					'layer'   => 'YS CACHE',
					'status'  => 'skipped',
					'message' => self::auto_off(),
				];
			} elseif ( class_exists( self::YS_CACHE ) && method_exists( self::YS_CACHE, 'purge' ) ) {
				$ys = 'site' === $scope ? self::ys_cache_site() : self::ys_cache_pages( $urls );
				if ( 'page' === $scope && $auto && $ys['site_only'] ) {
					// 例如 YS CLOUD 只能整站清除：跟 YS CACHE 自己的規則一樣，內容變更改清整站。
					$scope  = 'site';
					$reason = $ys['site_only'];
					$ys     = self::ys_cache_site();
				}
				$results = array_merge( $results, $ys['results'] );
				if ( [] !== $ys['results'] ) {
					$caches[] = self::scope_label( 'YS CACHE', $scope, count( $urls ), $ys['fallback'] );
				}
			}

			// 其他頁面快取外掛（各自的單篇或整站函式）。
			foreach ( self::third_party( $scope, $urls, $post_ids ) as $row ) {
				$results[] = $row;
				if ( 'ok' === $row['status'] ) {
					$caches[] = sprintf( 'site' === $scope ? /* translators: %s: 快取名稱 */ __( '%s（整站）', 'ys-mcp' ) : /* translators: %s: 快取名稱 */ __( '%s（單頁）', 'ys-mcp' ), $row['cache'] );
				}
			}

			/**
			 * 其他快取外掛在這裡清。
			 *
			 * @param int[] $post_ids  改到的文章（手動清整站時是空陣列）。
			 * @param bool  $site_wide 是否清整站。
			 * @param string[] $urls   逐頁清的網址（1.1.0；清整站時是空陣列）。
			 */
			do_action( 'ys_mcp_purge_cache', $post_ids, 'site' === $scope, 'site' === $scope ? [] : $urls );
		} finally {
			self::$purging = false;
		}
		return [
			'scope'   => $scope,
			'reason'  => $reason,
			'urls'    => 'site' === $scope ? [] : array_values( $urls ),
			'results' => $results,
			'caches'  => array_values( array_unique( $caches ) ),
		];
	}

	/**
	 * 網站有沒有關掉 YS CACHE 的「自動清除」（1.4.9）。讀不出這個設定（很舊的版本、讀取出錯）就當成開著，照清。
	 */
	private static function ys_cache_auto_off(): bool {
		$class = self::YS_CACHE;
		if ( ! class_exists( $class ) || ! is_callable( [ $class, 'settings' ] ) ) {
			return false;
		}
		try {
			$settings = $class::settings();
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：讀不到 YS CACHE 的設定 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return false;
		}
		return is_array( $settings ) && array_key_exists( 'auto_purge', $settings ) && empty( $settings['auto_purge'] );
	}

	/**
	 * YS CACHE 逐頁清。沒有 purgePage() 的舊版退回清本機整站。
	 *
	 * @param string[] $urls 網址。
	 * @return array{results: array<int, array<string, string>>, site_only: string, fallback: bool}
	 */
	private static function ys_cache_pages( array $urls ): array {
		$class = self::YS_CACHE;
		if ( [] === $urls ) {
			return [ 'results' => [], 'site_only' => '', 'fallback' => false ];
		}
		if ( ! method_exists( $class, 'purgePage' ) ) {
			return [ 'results' => self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'local' ) ), '' ), 'site_only' => '', 'fallback' => true ];
		}
		$results   = [];
		$site_only = '';
		foreach ( $urls as $url ) {
			$rows = self::rows( 'YS CACHE', self::call( static fn() => $class::purgePage( $url ) ), $url );
			foreach ( $rows as $row ) {
				// YS CACHE 本機那層以外的錯誤（例如 YS CLOUD「只能整站清除」）：這一層沒辦法逐頁清。
				if ( 'error' === $row['status'] && 'YS CACHE' !== $row['layer'] && '' === $site_only ) {
					$site_only = sprintf( /* translators: %s: 哪一層快取 */ __( '「%s」只能整站清除，改清整站', 'ys-mcp' ), $row['layer'] );
				}
			}
			$results = array_merge( $results, $rows );
		}
		return [ 'results' => $results, 'site_only' => $site_only, 'fallback' => false ];
	}

	/**
	 * YS CACHE 清整站：本機 HTML＋CDN（purge('cdn')）；不認得 cdn（沒有結果）時退回 local。
	 * 舊版（沒有 purgePage()）的 purge('cdn') 只清 CDN、不清本機 HTML：先 purge('local') 再 purge('cdn')，
	 * 跟新版一樣先清本機，CDN 清完回源時才不會又拿到舊的本機 HTML。
	 *
	 * @return array{results: array<int, array<string, string>>, site_only: string, fallback: bool}
	 */
	private static function ys_cache_site(): array {
		$class = self::YS_CACHE;
		if ( ! method_exists( $class, 'purgePage' ) ) {
			$local = self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'local' ) ), '' );
			$cdn   = self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'cdn' ) ), '' );
			return [ 'results' => array_merge( $local, $cdn ), 'site_only' => '', 'fallback' => [] === $cdn ];
		}
		$rows     = self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'cdn' ) ), '' );
		$fallback = false;
		if ( [] === $rows ) {
			$rows     = self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'local' ) ), '' );
			$fallback = true;
		}
		return [ 'results' => $rows, 'site_only' => '', 'fallback' => $fallback ];
	}

	/**
	 * 呼叫 YS CACHE，例外當成一筆錯誤。
	 *
	 * @param callable $fn 呼叫。
	 * @return array<int, mixed>
	 */
	private static function call( callable $fn ): array {
		try {
			$out = $fn();
			return is_array( $out ) ? $out : [];
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：YS CACHE 清除拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return [ [ 'layer' => 'YS CACHE', 'status' => 'error', 'message' => 'YS CACHE 清除時發生錯誤。' ] ];
		}
	}

	/**
	 * YS CACHE 回傳的結果整理成固定欄位（快取、層、狀態、說明、網址）。
	 *
	 * @param string            $cache 快取名稱。
	 * @param array<int, mixed> $raw   YS CACHE 的結果。
	 * @param string            $url   網址（整站時空字串）。
	 * @return array<int, array<string, string>>
	 */
	private static function rows( string $cache, array $raw, string $url ): array {
		$out = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$status = (string) ( $row['status'] ?? '' );
			$item   = [
				'cache'   => $cache,
				'layer'   => sanitize_text_field( (string) ( $row['layer'] ?? $cache ) ),
				'status'  => in_array( $status, [ 'ok', 'skipped', 'error' ], true ) ? $status : 'ok',
				'message' => sanitize_text_field( (string) ( $row['message'] ?? '' ) ),
			];
			if ( '' !== $url ) {
				$item['url'] = $url;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * 其他頁面快取外掛。逐頁時有網址的用網址函式，沒有就用文章函式；整站用整站函式。
	 *
	 * @param string   $scope    page 或 site。
	 * @param string[] $urls     網址。
	 * @param int[]    $post_ids 文章。
	 * @return array<int, array<string, string>>
	 */
	private static function third_party( string $scope, array $urls, array $post_ids ): array {
		$site = 'site' === $scope;
		$out  = [];
		$ok   = static function ( string $cache, string $message ) use ( &$out ): void {
			$out[] = [ 'cache' => $cache, 'layer' => $cache, 'status' => 'ok', 'message' => $message ];
		};
		$page_msg = '已要求清除這' . ( count( $urls ) > 1 || count( $post_ids ) > 1 ? '幾' : '' ) . '頁。';

		// LiteSpeed Cache。
		if ( defined( 'LSCWP_V' ) || has_action( 'litespeed_purge_all' ) ) {
			if ( $site ) {
				do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed 的 hook
			} else {
				foreach ( $post_ids as $id ) {
					do_action( 'litespeed_purge_post', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				}
				foreach ( $urls as $url ) {
					do_action( 'litespeed_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				}
			}
			$ok( 'LiteSpeed Cache', $site ? '已要求清除整站。' : $page_msg );
		}

		// WP Rocket。
		if ( $site && function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$ok( 'WP Rocket', '已要求清除整站。' );
		} elseif ( ! $site && ( function_exists( 'rocket_clean_post' ) || function_exists( 'rocket_clean_files' ) ) ) {
			foreach ( $post_ids as $id ) {
				if ( function_exists( 'rocket_clean_post' ) ) {
					rocket_clean_post( $id );
				}
			}
			if ( [] !== $urls && function_exists( 'rocket_clean_files' ) ) {
				rocket_clean_files( $urls );
			}
			$ok( 'WP Rocket', $page_msg );
		}

		// W3 Total Cache。
		if ( $site && function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$ok( 'W3 Total Cache', '已要求清除整站。' );
		} elseif ( ! $site && ( function_exists( 'w3tc_flush_post' ) || function_exists( 'w3tc_flush_url' ) ) ) {
			foreach ( $post_ids as $id ) {
				if ( function_exists( 'w3tc_flush_post' ) ) {
					w3tc_flush_post( $id );
				}
			}
			foreach ( $urls as $url ) {
				if ( function_exists( 'w3tc_flush_url' ) ) {
					w3tc_flush_url( $url );
				}
			}
			$ok( 'W3 Total Cache', $page_msg );
		}

		// WP Super Cache。
		if ( $site && function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			$ok( 'WP Super Cache', '已要求清除整站。' );
		} elseif ( ! $site && ( function_exists( 'wp_cache_post_change' ) || function_exists( 'wpsc_delete_url_cache' ) ) ) {
			foreach ( $post_ids as $id ) {
				if ( function_exists( 'wp_cache_post_change' ) ) {
					wp_cache_post_change( $id );
				}
			}
			foreach ( $urls as $url ) {
				if ( function_exists( 'wpsc_delete_url_cache' ) ) {
					wpsc_delete_url_cache( $url );
				}
			}
			$ok( 'WP Super Cache', $page_msg );
		}

		// SiteGround Optimizer（給網址只清那一頁，不給清整站；逐頁卻沒有網址時，例如只改了草稿，不清）。
		if ( function_exists( 'sg_cachepress_purge_cache' ) && ( $site || [] !== $urls ) ) {
			if ( $site ) {
				sg_cachepress_purge_cache();
				$ok( 'SiteGround Optimizer', '已要求清除整站。' );
			} else {
				foreach ( $urls as $url ) {
					sg_cachepress_purge_cache( $url );
				}
				$ok( 'SiteGround Optimizer', $page_msg );
			}
		}

		// FlyingPress（1.4.6）：逐頁照網址清，整站只清 HTML 頁面（purge_pages，不刪最佳化過的 CSS、JS）。逐頁卻沒有網址時不清。
		if ( class_exists( '\FlyingPress\Purge' ) && ( $site || [] !== $urls ) ) {
			if ( $site && method_exists( '\FlyingPress\Purge', 'purge_pages' ) ) {
				\FlyingPress\Purge::purge_pages();
				$ok( 'FlyingPress', '已要求清除整站。' );
			} elseif ( ! $site && method_exists( '\FlyingPress\Purge', 'purge_urls' ) ) {
				\FlyingPress\Purge::purge_urls( array_values( $urls ) );
				$ok( 'FlyingPress', $page_msg );
			}
		}

		// Cache Enabler（1.4.6）：有網址照網址清，沒有就照文章清。
		if ( class_exists( 'Cache_Enabler' ) ) {
			if ( $site ) {
				do_action( 'cache_enabler_clear_site_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Cache Enabler 的 hook
				$ok( 'Cache Enabler', '已要求清除整站。' );
			} elseif ( [] !== $urls || [] !== $post_ids ) {
				foreach ( $urls as $url ) {
					do_action( 'cache_enabler_clear_page_cache_by_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				}
				if ( [] === $urls ) {
					foreach ( $post_ids as $id ) {
						do_action( 'cache_enabler_clear_page_cache_by_post', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					}
				}
				$ok( 'Cache Enabler', $page_msg );
			}
		}

		// WP Fastest Cache（1.4.6）：有網址照網址清，沒有就照文章清。
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			if ( $site ) {
				wpfc_clear_all_cache();
				$ok( 'WP Fastest Cache', '已要求清除整站。' );
			} elseif ( ( [] !== $urls && function_exists( 'wpfc_clear_cache_by_url' ) ) || ( [] !== $post_ids && function_exists( 'wpfc_clear_post_cache_by_id' ) ) ) {
				foreach ( $urls as $url ) {
					if ( function_exists( 'wpfc_clear_cache_by_url' ) ) {
						wpfc_clear_cache_by_url( $url );
					}
				}
				if ( [] === $urls ) {
					foreach ( $post_ids as $id ) {
						wpfc_clear_post_cache_by_id( $id );
					}
				}
				$ok( 'WP Fastest Cache', $page_msg );
			}
		}

		// Breeze（1.4.6）：只能照文章清（它自己算相關網址），只有網址、沒有文章時不清。
		if ( class_exists( 'Breeze_PurgeCache' ) ) {
			if ( $site ) {
				do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze 的 hook
				$ok( 'Breeze', '已要求清除整站。' );
			} elseif ( [] !== $post_ids ) {
				foreach ( $post_ids as $id ) {
					do_action( 'purge_post_cache', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				}
				$ok( 'Breeze', $page_msg );
			}
		}

		// Nginx Helper（1.4.6）：設定裡有開啟清除才清。
		global $nginx_purger, $nginx_helper_admin;
		if ( is_object( $nginx_purger ) && method_exists( $nginx_purger, 'purge_all' ) ) {
			$options = is_object( $nginx_helper_admin ) && isset( $nginx_helper_admin->options ) && is_array( $nginx_helper_admin->options ) ? $nginx_helper_admin->options : [];
			if ( empty( $options['enable_purge'] ) ) {
				$out[] = [ 'cache' => 'Nginx Helper', 'layer' => 'Nginx Helper', 'status' => 'skipped', 'message' => 'Nginx Helper 的設定沒有開啟清除，沒有清。' ];
			} elseif ( $site ) {
				$nginx_purger->purge_all();
				$ok( 'Nginx Helper', '已要求清除整站。' );
			} elseif ( [] !== $urls && method_exists( $nginx_purger, 'purge_url' ) ) {
				foreach ( $urls as $url ) {
					$nginx_purger->purge_url( $url );
				}
				$ok( 'Nginx Helper', $page_msg );
			}
		}

		return $out;
	}

	/**
	 * 稽核訊息用的快取名稱與範圍。
	 *
	 * @param string $cache    快取名稱（1.8.0）。
	 * @param string $scope    page 或 site。
	 * @param int    $urls     網址數。
	 * @param bool   $fallback YS CACHE 舊版退回本機整站。
	 */
	private static function scope_label( string $cache, string $scope, int $urls, bool $fallback ): string {
		if ( $fallback ) {
			return sprintf( /* translators: %s: 快取名稱 */ __( '%s（本機整站）', 'ys-mcp' ), $cache );
		}
		return 'site' === $scope ? sprintf( /* translators: %s: 快取名稱 */ __( '%s（整站）', 'ys-mcp' ), $cache ) : sprintf( /* translators: 1: 快取名稱 2: 網址數 */ __( '%1$s（單頁 %2$s 個網址）', 'ys-mcp' ), $cache, $urls );
	}
}
