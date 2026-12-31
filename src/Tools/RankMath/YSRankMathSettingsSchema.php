<?php
/**
 * rankmath：全站設定的白名單與欄位規格（1.3.0）
 *
 * 照 Rank Math 1.0.283 原始碼整理：
 * - 欄位：includes/settings/titles/*.php、includes/settings/general/*.php、
 *   includes/modules/{local-seo/views/titles-options,image-seo/options,llms/options,robots-txt/options,sitemap/settings/*,woocommerce/views/options-general}.php；
 * - 存法：React 設定頁（assets/admin/js/{title,general,sitemap}Settings.js）的欄位類型，交給 Rank Math 自己的
 *   RankMath\Admin\Sanitize_Settings::sanitize_field()（React 設定頁存檔用的同一支）清理後才存。
 * 三個 option：rank-math-options-titles（Rank Math 權限 rank_math_titles）、rank-math-options-general（rank_math_general）、
 * rank-math-options-sitemap（rank_math_sitemap）。分組照 Rank Math 設定頁的分頁。
 *
 * 白名單外的鍵一律不讀不寫。金鑰、密碼、外部帳號連線資料、遙測、伺服器檔案與外掛偏好列在 EXCLUDED（永遠不在白名單）。
 * 文章類型與分類法的鍵依站上 Rank Math 認得的類型展開（Helper::get_accessible_post_types()／get_accessible_taxonomies()）。
 *
 * 這個類別只讀（WordPress 與 Rank Math 的唯讀函式），驗證、預覽在唯讀防護下也能用。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

defined( 'ABSPATH' ) || exit;

final class YSRankMathSettingsSchema {

	/** 設定類型 => option 名稱。 */
	public const OPTIONS = [
		'titles'  => 'rank-math-options-titles',
		'general' => 'rank-math-options-general',
		'sitemap' => 'rank-math-options-sitemap',
	];

	/** 設定類型 => Rank Math 權限（includes/admin/class-option-center.php、includes/rest/class-rest-helper.php can_manage_settings）。 */
	public const CAPS = [
		'titles'  => 'rank_math_titles',
		'general' => 'rank_math_general',
		'sitemap' => 'rank_math_sitemap',
	];

	/** robots 可用值（Helper::choices_robots()；Rank Math 的模板沒有 follow）。 */
	public const ROBOTS = [ 'index', 'noindex', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' ];

	/** 進階 robots 的預設（titleSettings.js advanced_robots_global 的 default）。 */
	public const ADV_DEFAULT = [
		'max-snippet'       => -1,
		'max-video-preview' => -1,
		'max-image-preview' => 'large',
	];

	/** 欄位種類 => Rank Math Sanitize_Settings 的欄位類型（React 設定頁的 type）。 */
	public const RM_TYPE = [
		'bool'         => 'toggle',
		'enum'         => 'select',
		'text'         => 'text',
		'lines'        => 'textarea',
		'html'         => 'textarea',
		'robots'       => 'checkboxlist',
		'list'         => 'checkboxlist',
		'adv_robots'   => 'component',
		'image'        => 'file',
		'url'          => 'text',
		'url_lines'    => 'textarea',
		'domain_lines' => 'textarea',
		'int'          => 'text',
		'page'         => 'searchPage',
		'id_list'      => 'text',
		'separator'    => 'toggleGroup',
		'verify'       => 'text',
		'meta_tags'    => 'textarea',
		'robots_txt'   => 'textarea',
		'email'        => 'text',
		'phone'        => 'text',
		'geo'          => 'text',
		'username'     => 'text',
		'digits'       => 'text',
		'slug'         => 'text',
		'address'      => 'group',
		'hours'        => 'repeatableGroup',
		'phones'       => 'repeatableGroup',
		'org_info'     => 'repeatableGroup',
	];

	/**
	 * 改了要重建網址規則的鍵：Option_Center::check_updated_fields() 的清單加上 WooCommerce 模組（modules/woocommerce/class-admin.php flush_fields）。
	 * 執行時另外套 Rank Math 的 filter rank_math/flush_fields。
	 */
	public const FLUSH_FIELDS = [
		'strip_category_base',
		'disable_author_archives',
		'url_author_base',
		'attachment_redirect_urls',
		'attachment_redirect_default',
		'nofollow_external_links',
		'nofollow_image_links',
		'nofollow_domains',
		'nofollow_exclude_domains',
		'new_window_external_links',
		'redirections_header_code',
		'redirections_post_redirect',
		'redirections_debug',
		'wc_remove_product_base',
		'wc_remove_category_base',
		'wc_remove_category_parent_slugs',
	];

	/** 在地商家 KML 會看的鍵（modules/local-seo/class-kml-file.php before_settings_save）。 */
	public const LOCAL_KML_FIELDS = [ 'knowledgegraph_name', 'url', 'email', 'local_address', 'local_business_type', 'opening_hours', 'phone_numbers', 'price_range', 'geo' ];

	/**
	 * 刻意排除、永遠不讀不寫的鍵（逐一核對 Rank Math 1.0.283 原始碼）：鍵 => 原因。
	 */
	public const EXCLUDED = [
		'facebook_secret'         => 'Facebook App Secret（金鑰；titles，設定頁用密碼欄）',
		'maps_api_key'            => 'Google Maps API 金鑰（titles，設定頁用密碼欄）',
		'console_profile'         => 'Google Search Console 連線資料（general）',
		'searchConsole'           => 'Google Search Console 連線資料（general）',
		'analyticsData'           => 'Google Analytics 連線資料（general）',
		'analytics'               => 'Analytics 模組連線設定（general）',
		'console_caching_control' => 'Analytics 模組設定（要連 Google 帳號）',
		'console_email_reports'   => 'Analytics 模組的報表信（要連 Google 帳號）',
		'console_email_frequency' => 'Analytics 模組的報表信（要連 Google 帳號）',
		'analytics_stats'         => 'Analytics 模組設定（要連 Google 帳號）',
		'usage_tracking'          => '回傳使用資料給 Rank Math（遙測）',
		'htaccess_allow_editing'  => '.htaccess（伺服器檔案）',
		'htaccess_content'        => '.htaccess（伺服器檔案）',
		'htaccess_accept_changes' => '.htaccess（伺服器檔案）',
		'setup_mode'              => 'Rank Math 外掛偏好（不是 SEO 設定）',
		'update_notification_email' => 'Rank Math 外掛偏好（不是 SEO 設定）',
		'beta_optin'              => 'Rank Math 外掛偏好（不是 SEO 設定）',
		'indexnow_api_key'        => 'IndexNow API 金鑰（rank-math-options-instant-indexing）',
		'bing_post_types'         => 'Instant Indexing 設定（rank-math-options-instant-indexing，不在這個工具）',
		'html_sitemap_shortcode'  => '設定頁只顯示、不能改',
	];

	/** 刻意排除的前綴：前綴 => 原因。 */
	public const EXCLUDED_PREFIXES = [
		'content_ai_'  => 'Content AI 模組（要連 Rank Math 帳號）',
		'console_'     => 'Analytics 模組（要連 Google 帳號）',
		'redirections_' => '轉址模組的設定（不在這個工具）',
		'404_monitor_' => '404 監控模組的設定（不在這個工具）',
		'toc_block_'   => '目錄區塊的預設（不在這個工具）',
		'bp_group_'    => 'BuddyPress 群組（不在這個工具）',
		'htaccess_'    => '.htaccess（伺服器檔案）',
	];

	/** 模組代稱 => 對應的設定分組。 */
	public const MODULE_GROUPS = [
		'sitemap'     => 'sitemap',
		'local-seo'   => 'local_seo',
		'image-seo'   => 'images',
		'llms-txt'    => 'llms_txt',
		'woocommerce' => 'woocommerce',
	];

	/* ───────────── 分組 ───────────── */

	/**
	 * 分組：代稱 => [label, option（titles／general／sitemap）, module（要開的 Rank Math 模組，空＝不用）, note]。
	 * 1.8.0：label 會列在核准單的「分組」，照畫面語言翻譯；note 與各欄位的 label、choices 只由 rankmath-settings-get 回給 AI
	 * （核准單上的欄位用設定的鍵），不翻。
	 *
	 * @return array<string, array{label: string, option: string, module: string, note: string}>
	 */
	public static function groups(): array {
		return [
			'general_meta'    => self::g( __( '全站預設：robots、進階 robots、分隔符號（%sep%）、標題大寫、預設分享圖、X 卡片類型', 'ys-mcp' ), 'titles' ),
			'homepage'        => self::g( __( '首頁（「最新文章」首頁）的標題、描述、robots、Facebook 分享', 'ys-mcp' ), 'titles', '', '只用在「設定 → 閱讀」選「最新文章」的首頁；首頁是靜態頁面時改那一頁的 SEO（rankmath-post-seo-update）。' ),
			'archives'        => self::g( __( '作者彙整、日期彙整、搜尋結果、404 頁的標題、描述、robots', 'ys-mcp' ), 'titles' ),
			'post_types'      => self::g( __( '文章類型模板（每個類型：標題、描述、彙整頁、預設結構化資料、robots、主要分類…）', 'ys-mcp' ), 'titles', '', '鍵是 pt_{類型}_…；給 post_type 只看一個類型。' ),
			'taxonomies'      => self::g( __( '分類法模板（每個分類法：標題、描述、robots、SEO 欄位開關）', 'ys-mcp' ), 'titles', '', '鍵是 tax_{分類法}_…；給 taxonomy 只看一個分類法。' ),
			'knowledge_graph' => self::g( __( '知識圖譜：個人或組織、網站名稱、替代名稱、名稱、Logo、網址', 'ys-mcp' ), 'titles' ),
			'local_seo'       => self::g( __( '在地商家：描述、Email、電話、地址、商家類型、營業時間、電話清單、價位、其他資訊、關於／聯絡頁、座標', 'ys-mcp' ), 'titles', 'local-seo' ),
			'social'          => self::g( __( '社群帳號：Facebook 粉絲專頁、作者、App ID、X 帳號、其他個人檔案', 'ys-mcp' ), 'titles' ),
			'breadcrumbs'     => self::g( __( '麵包屑', 'ys-mcp' ), 'general' ),
			'links'           => self::g( __( '連結：去掉分類前綴、附件轉址、外部連結 nofollow 與新視窗', 'ys-mcp' ), 'general' ),
			'images'          => self::g( __( '圖片 SEO：自動補 alt、title', 'ys-mcp' ), 'general', 'image-seo' ),
			'webmaster'       => self::g( __( '網站驗證碼：Google、Bing、Baidu、Yandex、Pinterest、Norton、自訂 meta', 'ys-mcp' ), 'general' ),
			'robots_txt'      => self::g( __( 'robots.txt 內容（Rank Math 產生的虛擬 robots.txt）', 'ys-mcp' ), 'general', '', '網站根目錄有實體 robots.txt、網站設成不讓搜尋引擎索引、或站上禁止編輯檔案時，Rank Math 不套用也不給改。' ),
			'llms_txt'        => self::g( __( 'llms.txt：收哪些文章類型與分類法、每類幾筆、摘要、額外內容', 'ys-mcp' ), 'general', 'llms-txt' ),
			'sitemap'         => self::g( __( '網站地圖：每頁筆數、圖片、排除、HTML 網站地圖、作者、各文章類型與分類法', 'ys-mcp' ), 'sitemap', 'sitemap' ),
			'woocommerce'     => self::g( __( 'WooCommerce SEO：網址去掉 product／product-category、generator、商店頁結構化資料、品牌分類法', 'ys-mcp' ), 'general', 'woocommerce' ),
			'others'          => self::g( __( '其他：無頭模式（headless）、前台 SEO 分數徽章、RSS 前後文字', 'ys-mcp' ), 'general' ),
		];
	}

	/**
	 * 一個分組的規格；不存在回 null。
	 *
	 * @param string $group 分組。
	 * @return array{label: string, option: string, module: string, note: string}|null
	 */
	public static function group( string $group ): ?array {
		$all = self::groups();
		return $all[ $group ] ?? null;
	}

	/**
	 * 分組。
	 *
	 * @param string $label  說明。
	 * @param string $option 設定類型。
	 * @param string $module 要開的模組。
	 * @param string $note   補充。
	 * @return array{label: string, option: string, module: string, note: string}
	 */
	private static function g( string $label, string $option, string $module = '', string $note = '' ): array {
		return [
			'label'  => $label,
			'option' => $option,
			'module' => $module,
			'note'   => $note,
		];
	}

	/* ───────────── 欄位 ───────────── */

	/**
	 * 一個分組的白名單鍵（依站上的文章類型與分類法展開）：鍵 => 規格。
	 * 規格：label（中文說明）、kind（欄位種類，見 RM_TYPE）、選填 max（字數上限）、soft（建議字數）、vars（可用 Rank Math 變數）、
	 * choices（值 => 說明）、default（Rank Math 的預設）、min／max_int（數字範圍）、own_site（網址只能是本站）、rm（覆寫 Rank Math 欄位類型）、
	 * required（不能空）、note（補充）。
	 *
	 * @param string $group 分組。
	 * @return array<string, array<string, mixed>>
	 */
	public static function keys( string $group ): array {
		switch ( $group ) {
			case 'general_meta':
				return self::general_meta();
			case 'homepage':
				return self::homepage();
			case 'archives':
				return self::archives();
			case 'post_types':
				return self::post_type_keys();
			case 'taxonomies':
				return self::taxonomy_keys();
			case 'knowledge_graph':
				return self::knowledge_graph();
			case 'local_seo':
				return self::local_seo();
			case 'social':
				return self::social();
			case 'breadcrumbs':
				return self::breadcrumbs();
			case 'links':
				return self::links();
			case 'images':
				return self::images();
			case 'webmaster':
				return self::webmaster();
			case 'robots_txt':
				return [
					'robots_txt_content' => [
						'label' => 'robots.txt 內容（空字串＝交給 WordPress 預設）',
						'kind'  => 'robots_txt',
						'max'   => self::ROBOTS_TXT_MAX,
						'note'  => '一行一個指令（User-agent、Disallow、Allow、Sitemap…）；Rank Math 只在前台、網站公開時套用。',
					],
				];
			case 'llms_txt':
				return self::llms();
			case 'sitemap':
				return self::sitemap();
			case 'woocommerce':
				return self::woocommerce();
			case 'others':
				return self::others();
		}
		return [];
	}

	/** robots.txt 內容上限（位元組）。 */
	public const ROBOTS_TXT_MAX = 20000;

	/** llms.txt 額外內容上限（字）。 */
	public const LLMS_EXTRA_MAX = 20000;

	/**
	 * 這個鍵在哪個分組（找不到回空字串）。
	 *
	 * @param string $key 鍵。
	 */
	public static function group_of( string $key ): string {
		foreach ( array_keys( self::groups() ) as $group ) {
			if ( isset( self::keys( $group )[ $key ] ) ) {
				return $group;
			}
		}
		return '';
	}

	/**
	 * 這個鍵是不是刻意排除的；是就回原因，不是回空字串。
	 *
	 * @param string $key 鍵。
	 */
	public static function excluded_reason( string $key ): string {
		if ( isset( self::EXCLUDED[ $key ] ) ) {
			return self::EXCLUDED[ $key ];
		}
		foreach ( self::EXCLUDED_PREFIXES as $prefix => $why ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return $why;
			}
		}
		return '';
	}

	/**
	 * 某個鍵在 option 裡實際存的鍵（圖片另存 {鍵}_id）。
	 *
	 * @param string               $key 鍵。
	 * @param array<string, mixed> $def 規格。
	 * @return string[]
	 */
	public static function raw_keys( string $key, array $def ): array {
		return 'image' === $def['kind'] ? [ $key, $key . '_id' ] : [ $key ];
	}

	/**
	 * 讀 option 原值（陣列；不經 Rank Math 的正規化）。
	 *
	 * @param string $type titles／general／sitemap。
	 * @return array<string, mixed>
	 */
	public static function raw( string $type ): array {
		$value = get_option( self::OPTIONS[ $type ] ?? '', [] );
		return is_array( $value ) ? $value : [];
	}

	/**
	 * 分組的 hash：白名單內每個鍵在 option 裡的原值（沒有＝null）。
	 *
	 * @param array<string, array<string, mixed>> $keys 白名單鍵。
	 * @param array<string, mixed>                $raw  option 原值。
	 */
	public static function hash( array $keys, array $raw ): string {
		$pick = [];
		foreach ( $keys as $key => $def ) {
			foreach ( self::raw_keys( $key, $def ) as $rk ) {
				$pick[ $rk ] = array_key_exists( $rk, $raw ) ? $raw[ $rk ] : null;
			}
		}
		return md5( (string) wp_json_encode( $pick ) );
	}

	/**
	 * 給人看、給 AI 用的值（從 option 原值正規化；沒存過的用預設）。
	 *
	 * @param string               $key 鍵。
	 * @param array<string, mixed> $def 規格。
	 * @param array<string, mixed> $raw option 原值。
	 * @return mixed
	 */
	public static function display( string $key, array $def, array $raw ) {
		$set = array_key_exists( $key, $raw );
		$v   = $set ? $raw[ $key ] : ( $def['default'] ?? null );
		switch ( $def['kind'] ) {
			case 'bool':
				return null === $v ? null : self::to_bool( $v );
			case 'image':
				return [
					'url'      => is_string( $raw[ $key ] ?? null ) ? $raw[ $key ] : '',
					'media_id' => is_numeric( $raw[ $key . '_id' ] ?? null ) ? (int) $raw[ $key . '_id' ] : 0,
				];
			case 'int':
			case 'page':
				return is_numeric( $v ) ? (int) $v : ( null === $v ? null : 0 );
			case 'robots':
			case 'list':
				return is_array( $v ) ? array_values( array_map( 'strval', $v ) ) : ( null === $v ? null : [] );
			case 'adv_robots':
				return is_array( $v ) ? self::adv_display( $v ) : null;
			case 'enum':
				return is_scalar( $v ) ? (string) $v : null;
			case 'address':
			case 'hours':
			case 'phones':
			case 'org_info':
				return is_array( $v ) ? $v : null;
		}
		return is_scalar( $v ) ? (string) $v : null;
	}

	/**
	 * 進階 robots 的顯示：三個鍵都列，沒開的是 false。
	 *
	 * @param array<string, mixed> $v 原值。
	 * @return array<string, mixed>
	 */
	public static function adv_display( array $v ): array {
		$out = [];
		foreach ( array_keys( self::ADV_DEFAULT ) as $k ) {
			$x = $v[ $k ] ?? false;
			if ( 'max-image-preview' === $k ) {
				$out[ $k ] = is_string( $x ) && '' !== $x ? $x : false;
			} else {
				$out[ $k ] = is_numeric( $x ) ? (int) $x : false;
			}
		}
		return $out;
	}

	/**
	 * Rank Math 的開關值轉成布林（Helper::normalize_data 的規則：on／true／'1' 是開）。
	 *
	 * @param mixed $v 原值。
	 */
	public static function to_bool( $v ): bool {
		if ( is_bool( $v ) ) {
			return $v;
		}
		if ( is_int( $v ) ) {
			return 0 !== $v;
		}
		return in_array( strtolower( trim( (string) $v ) ), [ 'on', 'true', '1', 'yes' ], true );
	}

	/**
	 * 用 Rank Math 自己的清理（React 設定頁存檔的 Sanitize_Settings::sanitize_field）；Rank Math 沒有這個類別時用同樣規則的備援。
	 *
	 * @param string               $key   鍵。
	 * @param array<string, mixed> $def   規格。
	 * @param mixed                $value 值。
	 * @return mixed
	 */
	public static function rm_sanitize( string $key, array $def, $value ) {
		$type = (string) ( $def['rm'] ?? ( self::RM_TYPE[ $def['kind'] ] ?? 'text' ) );
		if ( class_exists( '\RankMath\Admin\Sanitize_Settings' ) && method_exists( '\RankMath\Admin\Sanitize_Settings', 'sanitize_field' ) ) {
			return \RankMath\Admin\Sanitize_Settings::sanitize_field( $value, $type, $key );
		}
		switch ( $type ) {
			case 'toggle':
				return $value ? 'on' : 'off';
			case 'textarea':
				return is_array( $value ) ? array_map( 'wp_kses_post', $value ) : wp_kses_post( (string) $value );
			case 'checkboxlist':
				return is_array( $value ) ? array_map( 'sanitize_text_field', $value ) : [];
			case 'file':
				return esc_url_raw( (string) $value );
			case 'component':
			case 'group':
			case 'repeatableGroup':
				return map_deep( $value, static fn( $x ) => is_string( $x ) ? sanitize_text_field( $x ) : $x );
		}
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	/* ───────────── 站上的類型與選項 ───────────── */

	/**
	 * Rank Math 認得的文章類型（Helper::get_accessible_post_types()）：名稱 => 物件。
	 *
	 * @return array<string, \WP_Post_Type>
	 */
	public static function post_types(): array {
		$names = class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'get_accessible_post_types' )
			? (array) \RankMath\Helper::get_accessible_post_types()
			: array_filter( get_post_types( [ 'public' => true ] ), 'is_post_type_viewable' );
		$out   = [];
		foreach ( $names as $name ) {
			$obj = get_post_type_object( (string) $name );
			if ( $obj instanceof \WP_Post_Type ) {
				$out[ $obj->name ] = $obj;
			}
		}
		return $out;
	}

	/**
	 * Rank Math 認得的分類法（Helper::get_accessible_taxonomies()）：名稱 => 物件。
	 *
	 * @return array<string, \WP_Taxonomy>
	 */
	public static function taxonomies(): array {
		$list = class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'get_accessible_taxonomies' )
			? (array) \RankMath\Helper::get_accessible_taxonomies()
			: get_taxonomies( [ 'public' => true ], 'objects' );
		$out  = [];
		foreach ( $list as $obj ) {
			if ( $obj instanceof \WP_Taxonomy ) {
				$out[ $obj->name ] = $obj;
			}
		}
		return $out;
	}

	/**
	 * 文章類型可選的主要分類法（Helper::get_object_taxonomies( $post_type )：off＋分類法）。
	 *
	 * @param string $post_type 類型。
	 * @return array<string, string>
	 */
	private static function object_taxonomies( string $post_type, bool $filter = true ): array {
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'get_object_taxonomies' ) ) {
			$list = \RankMath\Helper::get_object_taxonomies( $post_type, 'choices', $filter );
			return is_array( $list ) ? array_map( 'strval', $list ) : [];
		}
		$tax = get_object_taxonomies( $post_type, 'objects' );
		return [] === $tax ? [] : [ 'off' => '無' ] + wp_list_pluck( $tax, 'label', 'name' );
	}

	/**
	 * 預設結構化資料類型的選項（Helper::choices_rich_snippet_types( none, post_type )；不叫 get_review_posts()，它會寫暫存）。
	 *
	 * @param string $post_type 類型。
	 * @return array<string, string>
	 */
	private static function snippet_choices( string $post_type ): array {
		if ( ( class_exists( 'WooCommerce' ) && 'product' === $post_type ) || ( class_exists( 'Easy_Digital_Downloads' ) && 'download' === $post_type ) ) {
			return [
				'off'     => '無',
				'product' => 'Product',
			];
		}
		$types = [
			'off'        => '無',
			'article'    => 'Article',
			'book'       => 'Book',
			'course'     => 'Course',
			'event'      => 'Event',
			'jobposting' => 'Job Posting',
			'music'      => 'Music',
			'product'    => 'Product',
			'recipe'     => 'Recipe',
			'restaurant' => 'Restaurant',
			'video'      => 'Video',
			'person'     => 'Person',
			'service'    => 'Service',
			'software'   => 'Software Application',
		];
		$types = apply_filters( 'rank_math/settings/snippet/types', $types, $post_type );
		return is_array( $types ) ? array_map( 'strval', $types ) : [];
	}

	/**
	 * 商家類型（Helper::choices_business_types( true )）。
	 *
	 * @return array<string, string>
	 */
	private static function business_types(): array {
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'choices_business_types' ) ) {
			$list = \RankMath\Helper::choices_business_types( true );
			if ( is_array( $list ) ) {
				// 子類型的名稱前面有 &mdash;（縮排用），拿掉。
				return array_map( static fn( $v ) => trim( (string) preg_replace( '/^[\s\x{2014}\x{2013}-]+/u', '', html_entity_decode( wp_strip_all_tags( (string) $v ), ENT_QUOTES, 'UTF-8' ) ) ), $list );
			}
		}
		return [
			'off'          => '無',
			'Organization' => 'Organization',
			'LocalBusiness' => 'Local Business',
		];
	}

	/**
	 * 電話類型（Helper::choices_phone_types()）。
	 *
	 * @return array<string, string>
	 */
	private static function phone_types(): array {
		return [
			'customer support'    => '客服',
			'technical support'   => '技術支援',
			'billing support'     => '帳務',
			'bill payment'        => '繳費',
			'sales'               => '業務',
			'reservations'        => '訂位、預約',
			'credit card support' => '信用卡',
			'emergency'           => '緊急',
			'baggage tracking'    => '行李查詢',
			'roadside assistance' => '道路救援',
			'package tracking'    => '包裹查詢',
		];
	}

	/**
	 * 組織的其他資訊（Helper::choices_additional_organization_info()）。
	 *
	 * @return array<string, string>
	 */
	public static function org_info_types(): array {
		return [
			'legalName'            => '公司登記名稱',
			'foundingDate'         => '成立日期',
			'iso6523Code'          => 'ISO 6523 代碼',
			'duns'                 => 'DUNS',
			'leiCode'              => 'LEI 代碼',
			'naics'                => 'NAICS 代碼',
			'globalLocationNumber' => 'GLN',
			'vatID'                => '營業稅號（VAT ID）',
			'taxID'                => '統一編號／稅號',
			'numberOfEmployees'    => '員工人數',
		];
	}

	/**
	 * 電話類型的公開版（驗證用）。
	 *
	 * @return array<string, string>
	 */
	public static function phone_type_choices(): array {
		return self::phone_types();
	}

	/** 營業日。 */
	public const DAYS = [ 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' ];

	/** 地址的欄位（local_address 的 group）。 */
	public const ADDRESS_FIELDS = [ 'streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry' ];

	/**
	 * 角色（Helper::get_roles()）。
	 *
	 * @return array<string, string>
	 */
	private static function roles(): array {
		return array_map( 'strval', wp_roles()->get_names() );
	}

	/* ───────────── 各分組 ───────────── */

	/**
	 * 可用 Rank Math 變數的模板文字。
	 *
	 * @param string $label   說明。
	 * @param int    $max     上限。
	 * @param int    $soft    建議。
	 * @param string $default 預設。
	 * @return array<string, mixed>
	 */
	private static function tpl( string $label, int $max, int $soft, string $default = '' ): array {
		$out = [
			'label' => $label,
			'kind'  => 'text',
			'max'   => $max,
			'soft'  => $soft,
			'vars'  => true,
		];
		if ( '' !== $default ) {
			$out['default'] = $default;
		}
		return $out;
	}

	/**
	 * 布林。
	 *
	 * @param string    $label   說明。
	 * @param bool|null $default 預設。
	 * @return array<string, mixed>
	 */
	private static function b( string $label, ?bool $default = null ): array {
		$out = [
			'label' => $label,
			'kind'  => 'bool',
		];
		if ( null !== $default ) {
			$out['default'] = $default;
		}
		return $out;
	}

	/**
	 * 選項。
	 *
	 * @param string                $label   說明。
	 * @param array<string, string> $choices 選項。
	 * @param string                $default 預設。
	 * @return array<string, mixed>
	 */
	private static function e( string $label, array $choices, string $default = '' ): array {
		$out = [
			'label'   => $label,
			'kind'    => 'enum',
			'choices' => $choices,
		];
		if ( '' !== $default ) {
			$out['default'] = $default;
		}
		return $out;
	}

	/**
	 * robots 與進階 robots。
	 *
	 * @param string $robots_key robots 的鍵。
	 * @param string $adv_key    進階 robots 的鍵。
	 * @param string $what       說明。
	 * @return array<string, array<string, mixed>>
	 */
	private static function robots_pair( string $robots_key, string $adv_key, string $what ): array {
		return [
			$robots_key => [
				'label'   => $what . '的 robots（index、noindex、nofollow、noarchive、noimageindex、nosnippet）',
				'kind'    => 'robots',
				'default' => [ 'index' ],
			],
			$adv_key    => [
				'label'   => $what . '的進階 robots（max-snippet、max-video-preview、max-image-preview）',
				'kind'    => 'adv_robots',
				'default' => self::ADV_DEFAULT,
			],
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function general_meta(): array {
		$out = self::robots_pair( 'robots_global', 'advanced_robots_global', '全站預設（文章、分類等沒有自訂時）' );
		$out['noindex_empty_taxonomies'] = self::b( '沒有文章的分類、標籤彙整頁自動 noindex', true );
		$out['title_separator']          = [
			'label'   => '分隔符號（標題模板裡的 %sep%）：-、&ndash;、&mdash;、&raquo;、|、&bull; 或自訂 1～3 個字',
			'kind'    => 'separator',
			'default' => '-',
		];
		if ( ! current_theme_supports( 'title-tag' ) ) {
			$out['rewrite_title'] = self::b( '改寫頁面標題（佈景主題不支援 title-tag 時才有這個設定）', false );
		}
		$out['capitalize_titles'] = self::b( '標題每個英文字首字大寫', false );
		$out['open_graph_image']  = [
			'label' => '預設分享圖片（文章沒有精選圖片或分享圖時，Facebook 等分享用這張；建議 1200×630）',
			'kind'  => 'image',
		];
		$out['twitter_card_type'] = self::e(
			'X（Twitter）卡片類型預設',
			[
				'summary_large_image' => '大圖卡片',
				'summary_card'        => '小圖卡片',
			],
			'summary_large_image'
		);
		return $out;
	}

	/** @return array<string, array<string, mixed>> */
	private static function homepage(): array {
		$out = [
			'homepage_title'       => self::tpl( '首頁標題模板', 120, 60, '%sitename% %page% %sep% %sitedesc%' ),
			'homepage_description' => self::tpl( '首頁描述模板', 320, 160 ),
			'homepage_custom_robots' => self::b( '首頁用自己的 robots（關＝用全站預設）', false ),
		];
		$out += self::robots_pair( 'homepage_robots', 'homepage_advanced_robots', '首頁（自訂 robots 開著時）' );
		$out['homepage_facebook_title']       = [ 'label' => '首頁 Facebook 分享標題', 'kind' => 'text', 'max' => 200 ];
		$out['homepage_facebook_description'] = [ 'label' => '首頁 Facebook 分享描述', 'kind' => 'text', 'max' => 500, 'rm' => 'textarea' ];
		$out['homepage_facebook_image']       = [ 'label' => '首頁 Facebook 分享圖片', 'kind' => 'image' ];
		return $out;
	}

	/** @return array<string, array<string, mixed>> */
	private static function archives(): array {
		$out = [
			'disable_author_archives'       => self::b( '停用作者彙整頁（停用後作者頁轉到首頁）', false ),
			'url_author_base'               => [
				'label'    => '作者彙整網址前綴（預設 author，例 /author/名字/）',
				'kind'     => 'slug',
				'default'  => 'author',
				'required' => true,
			],
			'author_custom_robots'          => self::b( '作者彙整頁用自己的 robots（關＝用全站預設）', true ),
		];
		$out += self::robots_pair( 'author_robots', 'author_advanced_robots', '作者彙整頁（自訂 robots 開著時）' );
		$out['author_archive_title']          = self::tpl( '作者彙整頁標題模板', 120, 60, '%name% %sep% %sitename% %page%' );
		$out['author_archive_description']    = self::tpl( '作者彙整頁描述模板', 320, 160 );
		$out['author_slack_enhanced_sharing'] = self::b( '作者頁分享到 Slack 時多顯示資訊', true );
		$out['author_add_meta_box']           = self::b( '使用者個人資料頁顯示 Rank Math SEO 欄位', true );
		$out['disable_date_archives']         = self::b( '停用日期彙整頁（停用後轉到首頁）', true );
		$out['date_archive_title']            = self::tpl( '日期彙整頁標題模板', 120, 60, '%date% %page% %sep% %sitename%' );
		$out['date_archive_description']      = self::tpl( '日期彙整頁描述模板', 320, 160 );
		$out['date_archive_robots']           = [
			'label' => '日期彙整頁的 robots',
			'kind'  => 'robots',
		];
		$out['date_advanced_robots']          = [
			'label'   => '日期彙整頁的進階 robots',
			'kind'    => 'adv_robots',
			'default' => self::ADV_DEFAULT,
		];
		$out['404_title']                     = self::tpl( '404 頁標題模板', 120, 60, 'Page Not Found %sep% %sitename%' );
		$out['search_title']                  = self::tpl( '搜尋結果頁標題模板', 120, 60, '%search_query% %page% %sep% %sitename%' );
		$out['noindex_search']                = self::b( '搜尋結果頁 noindex', true );
		$out['noindex_archive_subpages']      = self::b( '彙整頁的第 2 頁之後 noindex', false );
		$out['noindex_paginated_pages']       = self::b( '分頁的單篇（第 2 頁之後）noindex', false );
		$out['noindex_password_protected']    = self::b( '密碼保護的文章與頁面 noindex', false );
		return $out;
	}

	/**
	 * 文章類型模板（照 includes/settings/titles/post-types.php 的條件展開）。
	 *
	 * @param string $only 只要這個類型（空＝全部）。
	 * @return array<string, array<string, mixed>>
	 */
	public static function post_type_keys( string $only = '' ): array {
		$out = [];
		foreach ( self::post_types() as $pt => $obj ) {
			if ( '' !== $only && $only !== $pt ) {
				continue;
			}
			$p        = 'pt_' . $pt . '_';
			$name     = 'attachment' === $pt ? '附件（媒體）' : (string) ( $obj->labels->singular_name ?? $pt );
			$name     = $name . '（' . $pt . '）';
			$is_story = defined( 'WEBSTORIES_VERSION' ) && 'web-story' === $pt;

			$out[ $p . 'title' ] = self::tpl( $name . '：單篇標題模板', 120, 60, '%title% %page% %sep% %sitename%' );
			if ( ! $is_story ) {
				$out[ $p . 'description' ] = self::tpl( $name . '：單篇描述模板', 320, 160, '%excerpt%' );
			}
			if ( $obj->has_archive ) {
				$out[ $p . 'archive_title' ]       = self::tpl( $name . '：類型彙整頁標題模板', 120, 60, '%title% %page% %sep% %sitename%' );
				$out[ $p . 'archive_description' ] = self::tpl( $name . '：類型彙整頁描述模板', 320, 160 );
			}
			$out[ $p . 'default_rich_snippet' ] = self::e( $name . '：預設結構化資料類型（off＝無）', self::snippet_choices( $pt ) );
			$out[ $p . 'default_snippet_name' ] = self::tpl( $name . '：結構化資料的標題', 200, 0, '%seo_title%' );
			if ( ! $is_story ) {
				$out[ $p . 'default_snippet_desc' ] = self::tpl( $name . '：結構化資料的描述', 500, 0, '%seo_description%' );
			}
			$out[ $p . 'default_article_type' ] = self::e(
				$name . '：文章類型（預設結構化資料是 article 時）',
				[
					'Article'     => 'Article',
					'BlogPosting' => 'Blog Post',
					'NewsArticle' => 'News Article',
				]
			);
			$out[ $p . 'custom_robots' ] = self::b( $name . '：用這個類型自己的 robots（關＝用全站預設）' );
			$out += self::robots_pair( $p . 'robots', $p . 'advanced_robots', $name . '（自訂 robots 開著時）' );
			if ( 'attachment' !== $pt && ! $is_story ) {
				$out[ $p . 'link_suggestions' ] = self::b( $name . '：編輯時顯示內部連結建議', true );
				$out[ $p . 'ls_use_fk' ]        = self::e(
					$name . '：連結建議的文字',
					[
						'titles'         => '文章標題',
						'focus_keywords' => '焦點關鍵字',
					],
					'titles'
				);
			}
			$tax = self::object_taxonomies( $pt );
			if ( [] !== $tax ) {
				$out[ $p . 'primary_taxonomy' ] = self::e( $name . '：主要分類用哪個分類法（也是麵包屑用的分類法；off＝不用）', $tax );
			}
			if ( $obj->has_archive ) {
				$out[ $p . 'facebook_image' ] = [
					'label' => $name . '：類型彙整頁的分享圖片',
					'kind'  => 'image',
				];
			}
			$bulk = [
				'0'        => '關',
				'editing'  => '可編輯',
				'readonly' => '只讀',
			];
			if ( 'attachment' === $pt ) {
				$out[ $p . 'bulk_editing' ] = self::e( $name . '：列表頁的大量編輯欄', $bulk, 'editing' );
			} else {
				$out[ $p . 'slack_enhanced_sharing' ] = self::b( $name . '：分享到 Slack 時多顯示資訊' );
				if ( ! $is_story ) {
					$out[ $p . 'add_meta_box' ]   = self::b( $name . '：編輯畫面顯示 Rank Math SEO 欄位', true );
					$out[ $p . 'bulk_editing' ]   = self::e( $name . '：列表頁的大量編輯欄', $bulk, 'editing' );
					$out[ $p . 'analyze_fields' ] = [
						'label' => $name . '：SEO 分析要一起看的自訂欄位名稱（一行一個）',
						'kind'  => 'lines',
						'max'   => 2000,
					];
				}
			}
		}
		return $out;
	}

	/**
	 * 分類法模板（照 includes/settings/titles/taxonomies.php）。
	 *
	 * @param string $only 只要這個分類法（空＝全部）。
	 * @return array<string, array<string, mixed>>
	 */
	public static function taxonomy_keys( string $only = '' ): array {
		$out = [];
		foreach ( self::taxonomies() as $tax => $obj ) {
			if ( '' !== $only && $only !== $tax ) {
				continue;
			}
			$p    = 'tax_' . $tax . '_';
			$name = (string) ( $obj->labels->singular_name ?? $tax ) . '（' . $tax . '）';
			$out[ $p . 'title' ]         = self::tpl( $name . '：彙整頁標題模板', 120, 60, '%term% Archives %page% %sep% %sitename%' );
			$out[ $p . 'description' ]   = self::tpl( $name . '：彙整頁描述模板', 320, 160, '%term_description%' );
			$out[ $p . 'custom_robots' ] = self::b( $name . '：用這個分類法自己的 robots（關＝用全站預設）' );
			$out += self::robots_pair( $p . 'robots', $p . 'advanced_robots', $name . '（自訂 robots 開著時）' );
			$out[ $p . 'slack_enhanced_sharing' ] = self::b( $name . '：分享到 Slack 時多顯示資訊', true );
			if ( 'post_format' !== $tax ) {
				$out[ $p . 'add_meta_box' ]              = self::b( $name . '：編輯分類項目時顯示 Rank Math SEO 欄位（關掉後分類項目的 SEO 工具也不能用）' );
				$out[ 'remove_' . $tax . '_snippet_data' ] = self::b( $name . '：彙整頁不輸出結構化資料' );
			}
		}
		return $out;
	}

	/** @return array<string, array<string, mixed>> */
	private static function knowledge_graph(): array {
		return [
			'knowledgegraph_type'    => self::e(
				'網站代表個人或組織',
				[
					'person'  => '個人',
					'company' => '組織',
				],
				'person'
			),
			'website_name'           => [ 'label' => '網站名稱（搜尋結果顯示的網站名）', 'kind' => 'text', 'max' => 200 ],
			'website_alternate_name' => [ 'label' => '網站替代名稱（縮寫或簡稱）', 'kind' => 'text', 'max' => 200 ],
			'knowledgegraph_name'    => [ 'label' => '個人或組織名稱', 'kind' => 'text', 'max' => 200 ],
			'knowledgegraph_logo'    => [ 'label' => 'Logo（建議至少 112×112 的方形圖）', 'kind' => 'image' ],
			'url'                    => [ 'label' => '個人或組織的網址', 'kind' => 'url' ],
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function local_seo(): array {
		return [
			'organization_description' => [ 'label' => '組織描述（組織時用）', 'kind' => 'text', 'max' => 2000, 'rm' => 'textarea' ],
			'email'                    => [ 'label' => 'Email', 'kind' => 'email' ],
			'phone'                    => [ 'label' => '電話（個人時用）', 'kind' => 'phone' ],
			'local_address'            => [ 'label' => '地址 {streetAddress 街道, addressLocality 城市, addressRegion 縣市／地區, postalCode 郵遞區號, addressCountry 國家}', 'kind' => 'address' ],
			'local_address_format'     => [ 'label' => '地址顯示格式（聯絡資訊短碼用；{address} {locality} {region} {postalcode} {country}）', 'kind' => 'lines', 'max' => 500 ],
			'local_business_type'      => self::e( '商家類型（schema.org 類型，例 Organization、LocalBusiness、Restaurant）', self::business_types() ),
			'opening_hours_format'     => self::b( '營業時間用 12 小時制（關＝24 小時制；聯絡資訊短碼用）', false ),
			'opening_hours'            => [ 'label' => '營業時間 [{day: Monday～Sunday, time: "09:00-17:00"}]', 'kind' => 'hours' ],
			'phone_numbers'            => [ 'label' => '電話清單 [{type: 類型, number: 號碼}]', 'kind' => 'phones', 'choices' => self::phone_types() ],
			'price_range'              => [ 'label' => '價位（例 $$、NT$300-800）', 'kind' => 'text', 'max' => 50 ],
			'additional_info'          => [ 'label' => '其他組織資訊 [{type: 類型, value: 值}]', 'kind' => 'org_info', 'choices' => self::org_info_types() ],
			'local_seo_about_page'     => [ 'label' => '「關於我們」頁面 ID（0＝不設）', 'kind' => 'page' ],
			'local_seo_contact_page'   => [ 'label' => '「聯絡我們」頁面 ID（0＝不設）', 'kind' => 'page' ],
			'geo'                      => [ 'label' => '座標「緯度, 經度」（例 25.0330, 121.5654）', 'kind' => 'geo' ],
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function social(): array {
		return [
			'social_url_facebook'        => [ 'label' => 'Facebook 粉絲專頁網址', 'kind' => 'url' ],
			'facebook_author_urls'       => [ 'label' => 'Facebook 作者個人檔案網址（文章的 article:author）', 'kind' => 'url' ],
			'facebook_admin_id'          => [ 'label' => 'Facebook 管理員 ID（數字，多個用逗號分隔）', 'kind' => 'digits' ],
			'facebook_app_id'            => [ 'label' => 'Facebook App ID（數字）', 'kind' => 'digits' ],
			'twitter_author_names'       => [ 'label' => 'X（Twitter）帳號（不含 @ 也可以）', 'kind' => 'username' ],
			'social_additional_profiles' => [ 'label' => '其他社群個人檔案網址（結構化資料的 sameAs；一行一個或陣列）', 'kind' => 'url_lines' ],
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function breadcrumbs(): array {
		$out = [
			'breadcrumbs'                     => self::b( '開啟麵包屑（佈景主題要放 rank_math_the_breadcrumbs() 或 [rank_math_breadcrumb] 才會顯示）', false ),
			'breadcrumbs_separator'           => [ 'label' => '麵包屑分隔符號', 'kind' => 'separator', 'default' => '-' ],
			'breadcrumbs_home'                => self::b( '顯示首頁連結', true ),
			'breadcrumbs_home_label'          => [ 'label' => '首頁連結文字', 'kind' => 'text', 'max' => 100, 'default' => 'Home' ],
			'breadcrumbs_home_link'           => [ 'label' => '首頁連結網址（本站網址）', 'kind' => 'url', 'own_site' => true ],
			'breadcrumbs_prefix'              => [ 'label' => '麵包屑最前面的文字', 'kind' => 'text', 'max' => 100 ],
			'breadcrumbs_archive_format'      => [ 'label' => '彙整頁格式（%s＝彙整名稱）', 'kind' => 'text', 'max' => 100, 'default' => 'Archives for %s' ],
			'breadcrumbs_search_format'       => [ 'label' => '搜尋結果格式（%s＝搜尋字）', 'kind' => 'text', 'max' => 100, 'default' => 'Results for %s' ],
			'breadcrumbs_404_label'           => [ 'label' => '404 頁的文字', 'kind' => 'text', 'max' => 100, 'default' => '404 Error: page not found' ],
			'breadcrumbs_remove_post_title'   => self::b( '單篇不顯示文章標題', false ),
			'breadcrumbs_ancestor_categories' => self::b( '顯示上層分類', false ),
			'breadcrumbs_hide_taxonomy_name'  => self::b( '分類彙整頁不顯示分類法名稱', false ),
		];
		if ( 'page' === get_option( 'show_on_front' ) && 0 < (int) get_option( 'page_for_posts' ) ) {
			$out['breadcrumbs_blog_page'] = self::b( '單篇顯示「文章頁」（首頁是靜態頁面、另設文章頁時才有）', false );
		}
		return $out;
	}

	/** @return array<string, array<string, mixed>> */
	private static function links(): array {
		return [
			'strip_category_base'         => self::b( '分類網址去掉 /category/（改變分類網址；Rank Math 會把舊網址 301 到新網址）', false ),
			'attachment_redirect_urls'    => self::b( '附件頁轉到所屬文章', true ),
			'attachment_redirect_default' => [ 'label' => '沒有所屬文章的附件轉到這個網址（本站網址；空字串＝不轉）', 'kind' => 'url', 'own_site' => true ],
			'nofollow_external_links'     => self::b( '外部連結自動加 nofollow', false ),
			'nofollow_image_links'        => self::b( '圖片連結自動加 nofollow', false ),
			'nofollow_domains'            => [ 'label' => '只對這些網域加 nofollow（一行一個；空＝全部外部網域）', 'kind' => 'domain_lines' ],
			'nofollow_exclude_domains'    => [ 'label' => '這些網域不加 nofollow（一行一個）', 'kind' => 'domain_lines' ],
			'new_window_external_links'   => self::b( '外部連結在新視窗開', true ),
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function images(): array {
		return [
			'add_img_alt'      => self::b( '沒有 alt 的圖片自動補 alt', false ),
			'img_alt_format'   => self::tpl( '自動 alt 的格式（例 %filename%、%title%）', 200, 0, ' %filename%' ),
			'add_img_title'    => self::b( '沒有 title 的圖片自動補 title', false ),
			'img_title_format' => self::tpl( '自動 title 的格式', 200, 0, '%title% %count(title)%' ),
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function webmaster(): array {
		$out = [];
		foreach (
			[
				'google_verify'    => 'Google Search Console',
				'bing_verify'      => 'Bing 網站管理員',
				'baidu_verify'     => 'Baidu',
				'yandex_verify'    => 'Yandex',
				'pinterest_verify' => 'Pinterest',
				'norton_verify'    => 'Norton Safe Web',
			] as $key => $what
		) {
			$out[ $key ] = [
				'label' => $what . ' 驗證碼（只給 content 的值；貼整段 <meta> 也可以，會取出 content；空字串＝清掉）',
				'kind'  => 'verify',
			];
		}
		$out['custom_webmaster_tags'] = [
			'label' => '自訂驗證 meta（只收 <meta name="…" content="…">，一行一個）',
			'kind'  => 'meta_tags',
			'max'   => 5000,
		];
		return $out;
	}

	/** @return array<string, array<string, mixed>> */
	private static function llms(): array {
		$pts = [];
		foreach ( self::post_types() as $pt => $obj ) {
			if ( 'attachment' !== $pt ) {
				$pts[ $pt ] = (string) $obj->label;
			}
		}
		$tax = [];
		foreach ( self::taxonomies() as $name => $obj ) {
			$tax[ $name ] = (string) $obj->label;
		}
		return [
			'llms_post_types'    => [ 'label' => 'llms.txt 收哪些文章類型', 'kind' => 'list', 'choices' => $pts ],
			'llms_taxonomies'    => [ 'label' => 'llms.txt 收哪些分類法', 'kind' => 'list', 'choices' => $tax ],
			'llms_limit'         => [ 'label' => '每個類型最多幾筆（1～1000）', 'kind' => 'int', 'min' => 1, 'max_int' => 1000, 'default' => 50 ],
			'llms_summary'       => self::tpl( '網站摘要（llms.txt 標題下面的引言；可用變數）', 1000, 0 ),
			'llms_extra_content' => [ 'label' => '額外內容（接在 llms.txt 最後；純文字或 Markdown）', 'kind' => 'html', 'max' => self::LLMS_EXTRA_MAX ],
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function sitemap(): array {
		$out = [
			'items_per_page'                => [ 'label' => '每個網站地圖檔幾筆（1～50000）', 'kind' => 'int', 'min' => 1, 'max_int' => 50000, 'default' => 200 ],
			'include_images'                => self::b( '網站地圖列出圖片', true ),
			'include_featured_image'        => self::b( '網站地圖列出精選圖片', false ),
			'exclude_posts'                 => [ 'label' => '排除的文章 ID（逗號分隔或陣列）', 'kind' => 'id_list' ],
			'exclude_terms'                 => [ 'label' => '排除的分類項目 ID（逗號分隔或陣列）', 'kind' => 'id_list' ],
			'html_sitemap'                  => self::b( '開啟 HTML 網站地圖', false ),
			'html_sitemap_display'          => self::e(
				'HTML 網站地圖顯示方式',
				[
					'shortcode' => '短碼 [rank_math_html_sitemap]',
					'page'      => '指定頁面',
				],
				'shortcode'
			),
			'html_sitemap_page'             => [ 'label' => 'HTML 網站地圖頁面 ID（顯示方式是指定頁面時；0＝不設）', 'kind' => 'page' ],
			'html_sitemap_sort'             => self::e(
				'HTML 網站地圖排序',
				[
					'published'    => '發布日期',
					'modified'     => '修改日期',
					'alphabetical' => '字母順序',
					'post_id'      => '文章 ID',
				],
				'published'
			),
			'html_sitemap_show_dates'       => self::b( 'HTML 網站地圖顯示日期', true ),
			'html_sitemap_seo_titles'       => self::e(
				'HTML 網站地圖用哪個標題',
				[
					'titles'     => '文章標題',
					'seo_titles' => 'SEO 標題',
				],
				'titles'
			),
			'authors_sitemap'               => self::b( '作者網站地圖', true ),
			'authors_html_sitemap'          => self::b( 'HTML 網站地圖列出作者', true ),
			'include_authors_without_posts' => self::b( '沒有文章的作者也列出', false ),
			'exclude_roles'                 => [ 'label' => '作者網站地圖排除的角色', 'kind' => 'list', 'choices' => self::roles() ],
			'exclude_users'                 => [ 'label' => '作者網站地圖排除的使用者 ID（逗號分隔或陣列）', 'kind' => 'id_list' ],
		];
		foreach ( self::post_types() as $pt => $obj ) {
			$name = (string) $obj->label . '（' . $pt . '）';
			$out[ 'pt_' . $pt . '_sitemap' ]      = self::b( $name . '：列入網站地圖', 'attachment' !== $pt );
			$out[ 'pt_' . $pt . '_html_sitemap' ] = self::b( $name . '：列入 HTML 網站地圖', 'attachment' !== $pt );
			if ( 'attachment' !== $pt ) {
				$out[ 'pt_' . $pt . '_image_customfields' ] = [
					'label' => $name . '：網站地圖另外抓圖片的自訂欄位名稱（一行一個）',
					'kind'  => 'lines',
					'max'   => 2000,
				];
			}
		}
		foreach ( self::taxonomies() as $tax => $obj ) {
			$name = (string) $obj->label . '（' . $tax . '）';
			$out[ 'tax_' . $tax . '_sitemap' ]       = self::b( $name . '：列入網站地圖', 'category' === $tax );
			$out[ 'tax_' . $tax . '_html_sitemap' ]  = self::b( $name . '：列入 HTML 網站地圖', 'category' === $tax );
			$out[ 'tax_' . $tax . '_include_empty' ] = self::b( $name . '：沒有文章的項目也列出', false );
		}
		return $out;
	}

	/** @return array<string, array<string, mixed>> */
	private static function woocommerce(): array {
		$out = [
			'wc_remove_product_base'          => self::b( '商品網址去掉 /product/（改變商品網址）', false ),
			'wc_remove_category_base'         => self::b( '商品分類網址去掉 /product-category/（改變分類網址）', false ),
			'wc_remove_category_parent_slugs' => self::b( '商品分類網址去掉上層分類（改變分類網址）', false ),
			'wc_remove_generator'             => self::b( '拿掉 WooCommerce 的 generator meta', true ),
			'remove_shop_snippet_data'        => self::b( '商店頁不輸出結構化資料', true ),
		];
		$brand = self::object_taxonomies( 'product', false );
		if ( [] !== $brand ) {
			$out['product_brand'] = self::e( '商品品牌用哪個分類法（結構化資料與 Open Graph；off＝不用）', $brand );
		}
		return $out;
	}

	/** @return array<string, array<string, mixed>> */
	private static function others(): array {
		$pts = [];
		foreach ( self::post_types() as $pt => $obj ) {
			$pts[ $pt ] = (string) $obj->label;
		}
		return [
			'headless_support'              => self::b( '無頭模式支援（給前後端分離的網站用 Rank Math 的 REST 端點取 head）', false ),
			'frontend_seo_score'            => self::b( '前台顯示 SEO 分數徽章', false ),
			'frontend_seo_score_post_types' => [ 'label' => '哪些文章類型顯示 SEO 分數徽章', 'kind' => 'list', 'choices' => $pts ],
			'frontend_seo_score_template'   => self::e(
				'SEO 分數徽章樣式',
				[
					'circle' => '圓形',
					'square' => '方形',
				],
				'circle'
			),
			'frontend_seo_score_position'   => self::e(
				'SEO 分數徽章位置',
				[
					'bottom' => '內容下方',
					'top'    => '內容上方',
					'both'   => '上下都放',
					'custom' => '自己放短碼',
				],
				'top'
			),
			'support_rank_math'             => self::b( '徽章附 Rank Math 連結', true ),
			'rss_before_content'            => [ 'label' => 'RSS 每篇內容前面加的文字（可用 %AUTHORLINK% %POSTLINK% %BLOGLINK% %BLOGDESCLINK%）', 'kind' => 'html', 'max' => 2000 ],
			'rss_after_content'             => [ 'label' => 'RSS 每篇內容後面加的文字', 'kind' => 'html', 'max' => 2000 ],
		];
	}
}
