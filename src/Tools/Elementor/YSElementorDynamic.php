<?php
/**
 * elementor 工具包：動態標籤（1.4.0 受控開放）
 *
 * 為什麼原本一律擋：__dynamic__ 存的是 [elementor-tag id="…" name="…" settings="urlencode(json)"] 字串，前台渲染時 Elementor 依名稱建標籤、
 * 照 settings 取值輸出。AI 直接寫原始字串的話，伺服器看不到它要用哪個標籤、讀哪個欄位：可以放短碼標籤跑任意短碼、放 request-arg
 * 把網址參數印到頁面上、讀任意 meta 鍵（含底線開頭的私有鍵與使用者個資）。所以 YSElementorRules::new_literals 擋新的 __dynamic__。
 *
 * 受控開放：AI 改送結構化的 dynamic 參數 { 控制項: { tag, settings } | null }，這裡檢查後由伺服器組字串（格式同 Elementor 的 Manager::tag_to_text）：
 * - 標籤要在站上註冊、屬開放的群組（ALLOWED_GROUPS），不在拒絕清單（DENIED_TAGS、名稱規則 DENIED_PATTERN、filter 只能加不能減）；
 *   不開放的標籤的子類別（類別 is_a，例：別的外掛繼承短碼標籤、換個名稱註冊在開放群組）一樣不開放（tag_denied_reason）；
 * - 控制項要在元素的內容分頁、支援動態（控制項型別預設的 dynamic 合併控制項自己的，active 為真），標籤分類跟控制項分類有交集
 *  （Elementor 編輯器也只讓分類相符的標籤套上去；前台渲染不檢查，所以這裡要檢查）；
 * - settings 只收標籤宣告的資料控制項，值照型別檢查（選單要在選項裡、媒體要是媒體庫附件、文字過 HTML 規則），拒絕的設定與選項另列；
 *   設定規則看「設定鍵」不看標籤名稱（KEY_DENIED、KEY_ALLOW：任何標籤有 custom_object_prop 一律拒收、object_context 一律套情境白名單…），
 *   標籤名稱的規則（DENIED_SETTINGS、欄位設定）子類別沿用父類別的（rule_name）；jet-object-property 一族（類別 is_a）的 object_prop
 *   跟 JetEngine 資料元件同一套（YSElementorDataSources::object_prop_ok）：JetEngine 找不到同名屬性時會直接呼叫物件上同名的方法；
 * - ACF、JetEngine、文章與分類 meta 欄位要真的存在、不是使用者資料、選項頁要有權限（YSElementorDynamicFields、YSElementorFieldAccess）。
 * 移除給 null。頁面上原本就有的 __dynamic__ 照舊原樣保留（page-write 的指紋規則不變），AI 直接寫原始 __dynamic__ 照舊拒收。
 * 只支援傳統元件最上層的控制項：Elementor 4 原子元件的動態格式不同、repeater 裡的欄位沒有獨立的控制項名稱，都不支援。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Security\YSHtmlGuard;

defined( 'ABSPATH' ) || exit;

final class YSElementorDynamic {

	/** Elementor 存動態標籤的設定鍵。 */
	public const KEY = '__dynamic__';

	/**
	 * 開放的標籤群組（Elementor、Elementor Pro、JetEngine 的群組代號）。
	 * 不開放：author（作者資料，可選 Email 與任意使用者 meta）、comments、jet_engine_action，以及其他外掛自己的群組（看不到它們做什麼）。
	 */
	public const ALLOWED_GROUPS = [ 'post', 'archive', 'site', 'media', 'action', 'acf', 'jet_engine', 'woocommerce' ];

	/** 不開放的標籤與原因（在開放的群組裡也一樣擋）。 */
	public const DENIED_TAGS = [
		'shortcode'                     => '執行任意短碼：短碼可以跑任何外掛的功能、輸出任意 HTML。',
		'request-arg'                   => '把網址參數、表單送出的值或查詢變數原樣印在頁面上，可以被拿來放假內容或做反射攻擊。',
		'user-info'                     => '顯示目前登入者的帳號資料（Email、姓名…），是個資。',
		'user-profile-picture'          => '顯示目前登入者的頭像，是個資。',
		'author-info'                   => '可以選作者的 Email 等個資。',
		'author-meta'                   => '可以讀作者任意的使用者 meta（含個資與私有鍵）。',
		'archive-meta'                  => '可以填任意 meta 鍵（含底線開頭的私有鍵與作者的使用者 meta）。',
		'jet-dynamic-function'          => '執行站上登錄的函式做跨文章查詢與計算，等於自訂 PHP。',
		'jet-macros'                    => 'JetEngine 巨集可以讀網址參數、使用者 meta，也能執行短碼。',
		'jet-user-custom-field'         => '讀使用者 meta，是個資。',
		'jet-user-custom-image'         => '讀使用者 meta 裡的圖片，是個資。',
		'jet-profile-page-url'          => '會員中心（登入、個人頁）的網址，跟登入流程有關。',
		'jet-form-builder-record-field' => '讀表單送出紀錄（訪客填的資料）。',
		'jet-gateway-message'           => '讀金流回傳的請求內容。',
		'jet-asynch-listing-api-data'   => '讀外部 REST API 回來的資料，內容不在站上控制。',
	];

	/**
	 * 名稱規則：沒列在 DENIED_TAGS、但名稱看起來是執行程式、讀請求或登入者資料、選單、登入相關的標籤（其他外掛加進開放群組的也算）。
	 */
	private const DENIED_PATTERN = '/(shortcode|php|eval|function|macro|request|query-?var|cookie|session|login|logout|password|menu|user|data-store|rest-api|gateway|form-builder)/i';

	/** 標籤裡不開放的設定與原因（照標籤名稱；子類別沿用，見 rule_name）。 */
	public const DENIED_SETTINGS = [
		'post-custom-field'   => [ 'custom_key' => '可以填任意 meta 鍵；請用 key 填文章 meta 鍵（伺服器會檢查鍵存在、不是私有鍵）。' ],
		'jet-object-property' => [ 'custom_object_prop' => '可以讀物件的任意屬性（例如使用者物件的密碼雜湊、Email）；請用 object_prop 選。' ],
	];

	/** 任何標籤都不開放的設定（照設定鍵，不看標籤名稱）與原因。 */
	private const KEY_DENIED = [
		'custom_object_prop' => '自填物件屬性：JetEngine 找不到同名屬性時會直接呼叫物件上同名的方法（例：刪除商品、拿掉使用者權限），也能讀使用者物件的密碼雜湊、Email；請用 object_prop 選。',
		'custom_key'         => '可以填任意 meta 鍵；請用 key 填文章 meta 鍵（伺服器會檢查鍵存在、不是私有鍵）。',
		'rel_object_var'     => '關聯的物件 ID 從網址參數或物件變數拿：可以讀任何物件（含使用者）的關聯；只開放目前物件。',
		'rel_parent_var'     => '關聯的上層物件 ID 從網址參數或物件變數拿：可以讀任何物件（含使用者）的關聯；只開放目前物件。',
		'rel_child_var'      => '關聯的下層物件 ID 從網址參數或物件變數拿：可以讀任何物件（含使用者）的關聯；只開放目前物件。',
	];

	/** 任何標籤的這些設定都只開放部分選項（照設定鍵）=> [ 選項, 原因 ]。 */
	private const KEY_ALLOW = [
		'object_context'  => [ YSElementorDataSources::CONTEXTS, '只開放目前物件的情境；「目前登入者」「被查看的使用者」「文章作者」這類情境會讀到個資。' ],
		'rel_object_from' => [ [ 'current_object', 'wp_object' ], '關聯只開放目前物件；目前登入者、被查看的使用者、網址參數、物件變數會讀到使用者或任意物件的關聯。' ],
		'rel_parent_from' => [ [ 'current_object', 'wp_object' ], '關聯只開放目前物件；目前登入者、被查看的使用者、網址參數、物件變數會讀到使用者或任意物件的關聯。' ],
		'rel_child_from'  => [ [ 'current_object', 'wp_object' ], '關聯只開放目前物件；目前登入者、被查看的使用者、網址參數、物件變數會讀到使用者或任意物件的關聯。' ],
	];

	/** jet-object-property 一族 object_prop 的原因。 */
	private const OBJECT_PROP_WHY = '只開放文章與分類的欄位、WooCommerce 商品的讀值方法（get_ 開頭等）；使用者與留言的欄位（Email、IP…）是個資，JetEngine 找不到同名屬性時會直接呼叫物件上同名的方法。';

	/** 名稱像秘密或個資就不開放的文字設定（照設定鍵）：Query Builder 計算的屬性、CCT 欄位。 */
	private const KEY_NAMES = [ 'query_property', 'content_type_field', 'rel_meta_key' ];

	/** JetEngine 物件屬性標籤的類別（子類別 jet-object-property-image 等一樣套 object_prop 規則）。 */
	private const OBJECT_PROPERTY_CLASS = 'Jet_Engine_Object_Property_Tag';

	/** @var array{key: string, list: array<string, array{class: string, why: string}>} 不開放的標籤類別（每個請求算一次）。 */
	private static array $denied_cache = [
		'key'  => '',
		'list' => [],
	];

	/** 一次最多綁或移除幾個控制項。 */
	public const MAX_BINDINGS = 20;

	/** 一個元素最多幾個動態標籤。 */
	public const MAX_PER_ELEMENT = 50;

	/** 標籤設定的文字最長幾個字。 */
	public const MAX_TEXT = 1000;

	/** 標籤設定可以用的控制項型別；其他型別（例 query 搜尋選單）回 dynamic_setting_unsupported。 */
	private const SETTING_TYPES = [ 'text', 'textarea', 'select', 'select2', 'choose', 'switcher', 'number', 'date_time', 'media', 'gallery', 'url' ];

	/* ───────────── 標籤查詢 ───────────── */

	/**
	 * Elementor 的標籤管理器（沒有 Elementor 時 null）。
	 *
	 * @return object|null
	 */
	private static function manager() {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->dynamic_tags ) ) {
			return null;
		}
		return \Elementor\Plugin::$instance->dynamic_tags;
	}

	/**
	 * 站上註冊的標籤（name => 標籤物件）。先讓 Elementor 註冊文件類型：JetEngine 在 elementor/documents/register 才掛上它的標籤，
	 * MCP 的 REST 請求裡可能還沒觸發；標籤管理器註冊過一次就不會再收新的。
	 *
	 * @return array<string, object>
	 */
	public static function tags(): array {
		$manager = self::manager();
		if ( null === $manager ) {
			return [];
		}
		try {
			if ( ! did_action( 'elementor/documents/register' ) && isset( \Elementor\Plugin::$instance->documents ) ) {
				\Elementor\Plugin::$instance->documents->get_document_types();
			}
			$tags = $manager->get_tags();
		} catch ( \Throwable $e ) {
			return [];
		}
		$out = [];
		foreach ( (array) $tags as $name => $info ) {
			if ( is_array( $info ) && isset( $info['instance'] ) && is_object( $info['instance'] ) ) {
				$out[ (string) $name ] = $info['instance'];
			}
		}
		return $out;
	}

	/**
	 * 一個標籤物件（沒有回 null）。
	 *
	 * @param string $name 標籤名稱。
	 * @return object|null
	 */
	public static function tag( string $name ) {
		$tags = self::tags();
		return $tags[ $name ] ?? null;
	}

	/**
	 * 標籤的群組。
	 *
	 * @param object $tag 標籤。
	 */
	public static function group_of( $tag ): string {
		return is_object( $tag ) && method_exists( $tag, 'get_group' ) ? (string) $tag->get_group() : '';
	}

	/** Elementor Pro ACF 標籤的共同父類別（別的外掛繼承它們、換到別的群組註冊，一樣讀 ACF 欄位）。 */
	private const ACF_TAG_CLASSES = [
		'ElementorPro\\Modules\\DynamicTags\\ACF\\Tags\\Base_ACF_Tag',
		'ElementorPro\\Modules\\DynamicTags\\ACF\\Tags\\Base_ACF_Rendered_Tag',
	];

	/**
	 * 欄位規則用的群組：ACF 標籤（群組是 acf，或是 Elementor Pro ACF 標籤的子類別）回 acf，其他照標籤自己的群組。
	 * 1.4.0 審查 E7：子類別換到別的群組註冊時，key 一樣要照 ACF 欄位檢查（使用者群組、選項頁權限）。
	 *
	 * @param object $tag 標籤。
	 */
	public static function field_group( $tag ): string {
		if ( is_object( $tag ) ) {
			foreach ( self::ACF_TAG_CLASSES as $class ) {
				if ( is_a( $tag, $class ) ) {
					return 'acf';
				}
			}
		}
		return self::group_of( $tag );
	}

	/**
	 * 標籤的分類（text、url、image、media、gallery、number、color、datetime、post_meta…）。
	 *
	 * @param object $tag 標籤。
	 * @return string[]
	 */
	public static function categories_of( $tag ): array {
		return is_object( $tag ) && method_exists( $tag, 'get_categories' ) ? array_values( array_map( 'strval', (array) $tag->get_categories() ) ) : [];
	}

	/**
	 * 標籤的標題。
	 *
	 * @param object $tag 標籤。
	 */
	public static function title_of( $tag ): string {
		return is_object( $tag ) && method_exists( $tag, 'get_title' ) ? wp_strip_all_tags( (string) $tag->get_title() ) : '';
	}

	/**
	 * 標籤群組的標題（group => 標題）。
	 *
	 * @return array<string, string>
	 */
	public static function group_titles(): array {
		$manager = self::manager();
		if ( null === $manager || ! method_exists( $manager, 'get_config' ) ) {
			return [];
		}
		try {
			$config = $manager->get_config();
		} catch ( \Throwable $e ) {
			return [];
		}
		$out = [];
		foreach ( (array) ( $config['groups'] ?? [] ) as $name => $group ) {
			$out[ (string) $name ] = is_array( $group ) ? wp_strip_all_tags( (string) ( $group['title'] ?? $name ) ) : (string) $name;
		}
		return $out;
	}

	/**
	 * 標籤的資料控制項（name => 定義；不含 section、raw_html 這類只有畫面的）。
	 *
	 * @param object $tag 標籤。
	 * @return array<string, array<string, mixed>>
	 */
	public static function tag_controls( $tag ): array {
		$out = [];
		foreach ( YSElementorRules::controls( $tag ) as $name => $control ) {
			if ( is_array( $control ) && ! in_array( (string) ( $control['type'] ?? '' ), YSElementorRules::UI_CONTROL_TYPES, true ) ) {
				$out[ (string) $name ] = $control;
			}
		}
		return $out;
	}

	/* ───────────── 開放政策 ───────────── */

	/**
	 * 拒絕清單：內建的加上 filter 加的（filter 只能加，不能拿掉內建的）。
	 *
	 * @return array<string, string> 標籤名稱 => 原因。
	 */
	public static function denied_tags(): array {
		/**
		 * 再擋一些動態標籤（只能加；內建的拿不掉）。
		 *
		 * @param array<string, string> $extra 標籤名稱 => 原因（預設空陣列）。
		 */
		$extra = apply_filters( 'ys_mcp_elementor_dynamic_denied_tags', [] );
		$out   = self::DENIED_TAGS;
		foreach ( is_array( $extra ) ? $extra : [] as $name => $why ) {
			if ( is_string( $name ) && '' !== $name && ! isset( $out[ $name ] ) ) {
				$out[ $name ] = is_string( $why ) && '' !== trim( $why ) ? $why : '網站管理員設定不開放。';
			}
		}
		return $out;
	}

	/**
	 * 這個標籤能不能用；能用回空字串，不能用回原因。
	 *
	 * @param string $name  標籤名稱。
	 * @param string $group 標籤群組。
	 */
	public static function denied_reason( string $name, string $group ): string {
		$denied = self::denied_tags();
		if ( isset( $denied[ $name ] ) ) {
			return $denied[ $name ];
		}
		if ( 1 === preg_match( self::DENIED_PATTERN, $name, $m ) ) {
			return '名稱含「' . $m[1] . '」：這類標籤（執行程式、讀網址參數或登入者資料、選單、登入相關）一律不開放。';
		}
		if ( ! in_array( $group, self::ALLOWED_GROUPS, true ) ) {
			return '群組「' . $group . '」不開放（只開放 ' . implode( '、', self::ALLOWED_GROUPS ) . '）。';
		}
		return '';
	}

	/**
	 * 這個標籤物件能不能用；能用回空字串，不能用回原因。名稱、群組之外，不開放的標籤的子類別（或同一個類別換名稱註冊）也不開放。
	 *
	 * @param string $name 標籤名稱。
	 * @param object $tag  標籤物件。
	 */
	public static function tag_denied_reason( string $name, $tag ): string {
		$why = self::denied_reason( $name, self::group_of( $tag ) );
		if ( '' !== $why || ! is_object( $tag ) ) {
			return $why;
		}
		foreach ( self::denied_instances() as $other => $info ) {
			if ( $other !== $name && is_a( $tag, $info['class'] ) ) {
				return '繼承不開放的標籤「' . $other . '」（' . $info['why'] . '）：子類別一樣不開放。';
			}
		}
		return '';
	}

	/**
	 * 站上註冊、不開放的標籤（名稱 => { class, why }）；標籤清單與拒絕清單沒變就沿用上次算的。
	 *
	 * @return array<string, array{class: string, why: string}>
	 */
	private static function denied_instances(): array {
		$tags   = self::tags();
		$denied = self::denied_tags();
		$key    = md5( implode( ',', array_keys( $tags ) ) . '|' . implode( ',', array_keys( $denied ) ) );
		if ( self::$denied_cache['key'] !== $key ) {
			$list = [];
			foreach ( $tags as $name => $tag ) {
				$why = self::denied_reason( (string) $name, self::group_of( $tag ) );
				if ( '' !== $why ) {
					$list[ (string) $name ] = [
						'class' => get_class( $tag ),
						'why'   => $why,
					];
				}
			}
			self::$denied_cache = [
				'key'  => $key,
				'list' => $list,
			];
		}
		return self::$denied_cache['list'];
	}

	/**
	 * 規則用的標籤名稱：自己有規則（DENIED_SETTINGS、欄位設定）用自己的；沒有的話用站上註冊、它是其子類別的標籤裡最接近的那個
	 *（例：別的外掛繼承 jet-post-custom-field、換名稱註冊，一樣要檢查 meta_field）。
	 *
	 * @param string $name 標籤名稱。
	 * @param object $tag  標籤物件。
	 */
	public static function rule_name( string $name, $tag ): string {
		if ( self::has_rules( $name ) || ! is_object( $tag ) ) {
			return $name;
		}
		$best       = $name;
		$best_class = '';
		foreach ( self::tags() as $other => $instance ) {
			$other = (string) $other;
			if ( $other === $name || ! self::has_rules( $other ) || ! is_a( $tag, get_class( $instance ) ) ) {
				continue;
			}
			// 一條繼承鏈上有好幾個帶規則的祖先時，取最接近的（類別是其他候選的子類別）。
			if ( '' === $best_class || is_subclass_of( $instance, $best_class ) ) {
				$best       = $other;
				$best_class = get_class( $instance );
			}
		}
		return $best;
	}

	/**
	 * 標籤名稱有沒有自己的規則。
	 *
	 * @param string $name 標籤名稱。
	 */
	private static function has_rules( string $name ): bool {
		return isset( self::DENIED_SETTINGS[ $name ] ) || YSElementorDynamicFields::has_field_controls( $name );
	}

	/**
	 * 是 JetEngine 物件屬性標籤一族（jet-object-property 與它的子類別）。
	 *
	 * @param string      $name 標籤名稱。
	 * @param object|null $tag  標籤物件。
	 */
	private static function is_object_property( string $name, $tag ): bool {
		if ( is_object( $tag ) && class_exists( self::OBJECT_PROPERTY_CLASS, false ) ) {
			return is_a( $tag, self::OBJECT_PROPERTY_CLASS );
		}
		return in_array( $name, [ 'jet-object-property', 'jet-object-property-image' ], true );
	}

	/**
	 * 標籤裡不開放的設定（設定名稱 => 原因）：設定鍵的規則（任何標籤）加上標籤名稱的規則（子類別沿用父類別）。
	 *
	 * @param string      $tag_name 標籤名稱。
	 * @param object|null $tag      標籤物件（給了才看子類別）。
	 * @return array<string, string>
	 */
	public static function denied_settings( string $tag_name, $tag = null ): array {
		$rule = null === $tag ? $tag_name : self::rule_name( $tag_name, $tag );
		return ( self::DENIED_SETTINGS[ $rule ] ?? [] ) + ( self::DENIED_SETTINGS[ $tag_name ] ?? [] ) + self::KEY_DENIED;
	}

	/**
	 * 標籤設定的這種控制項型別 MCP 收不收（不收的不給就用預設）。
	 *
	 * @param string $type 控制項型別。
	 */
	public static function setting_supported( string $type ): bool {
		return in_array( $type, self::SETTING_TYPES, true );
	}

	/**
	 * 只開放的選項（沒有限制回 null）：設定鍵的規則（KEY_ALLOW），加上 jet-object-property 一族的 object_prop
	 *（標籤自己選單裡通過 YSElementorDataSources::object_prop_ok 的）。
	 *
	 * @param string      $tag_name 標籤名稱。
	 * @param string      $setting  設定名稱。
	 * @param object|null $tag      標籤物件。
	 * @return string[]|null
	 */
	public static function option_allow( string $tag_name, string $setting, $tag = null ): ?array {
		if ( isset( self::KEY_ALLOW[ $setting ] ) ) {
			return self::KEY_ALLOW[ $setting ][0];
		}
		if ( 'object_prop' === $setting && self::is_object_property( $tag_name, $tag ) ) {
			$control = is_object( $tag ) ? ( self::tag_controls( $tag )['object_prop'] ?? [] ) : [];
			$out     = [];
			foreach ( array_keys( YSElementorDynamicFields::flatten_options( is_array( $control ) ? $control : [] ) ) as $value ) {
				if ( YSElementorDataSources::object_prop_ok( (string) $value, true ) ) {
					$out[] = (string) $value;
				}
			}
			return is_object( $tag ) ? $out : YSElementorDataSources::OBJECT_PROPS;
		}
		return null;
	}

	/**
	 * 只開放部分選項的原因。
	 *
	 * @param string $setting 設定名稱。
	 */
	private static function allow_why( string $setting ): string {
		return self::KEY_ALLOW[ $setting ][1] ?? self::OBJECT_PROP_WHY;
	}

	/* ───────────── 控制項 ───────────── */

	/**
	 * 控制項的動態設定：控制項型別預設的 dynamic（例 url 是 { categories: [url], property: url }）合併控制項自己宣告的
	 *（例 { active: true }），跟 Elementor 的 Controls_Stack::parse_dynamic_settings 同一個算法。
	 *
	 * @param array<string, mixed> $control 控制項定義。
	 * @return array<string, mixed>
	 */
	public static function control_dynamic( array $control ): array {
		$base = [];
		if ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->controls_manager ) ) {
			$object = \Elementor\Plugin::$instance->controls_manager->get_control( (string) ( $control['type'] ?? '' ) );
			if ( is_object( $object ) && method_exists( $object, 'get_settings' ) && ! ( $object instanceof \Elementor\Control_Repeater ) ) {
				$base = $object->get_settings( 'dynamic' );
				$base = is_array( $base ) ? $base : [];
			}
		}
		$own = is_array( $control['dynamic'] ?? null ) ? $control['dynamic'] : [];
		return array_merge( $base, $own );
	}

	/**
	 * 控制項支援動態時回它接受的標籤分類，不支援回空陣列。
	 *
	 * @param array<string, mixed> $control 控制項定義。
	 * @return string[]
	 */
	public static function control_categories( array $control ): array {
		if ( 'repeater' === ( $control['type'] ?? '' ) ) {
			return [];
		}
		$dynamic = self::control_dynamic( $control );
		if ( empty( $dynamic['active'] ) ) {
			return [];
		}
		return array_values( array_map( 'strval', (array) ( $dynamic['categories'] ?? [] ) ) );
	}

	/* ───────────── 組字串與解析 ───────────── */

	/**
	 * 組 __dynamic__ 的值（格式同 Elementor 的 Manager::tag_to_text）。
	 *
	 * @param string               $id       標籤 ID。
	 * @param string               $name     標籤名稱。
	 * @param array<string, mixed> $settings 設定。
	 */
	public static function to_text( string $id, string $name, array $settings ): string {
		return sprintf( '[%1$s id="%2$s" name="%3$s" settings="%4$s"]', 'elementor-tag', $id, $name, rawurlencode( (string) wp_json_encode( $settings, JSON_FORCE_OBJECT ) ) );
	}

	/**
	 * 解析一個 __dynamic__ 值（單一標籤）；看不懂回 null。用 Elementor 自己的解析器，跟前台一致。
	 *
	 * @param mixed $text 值。
	 * @return array{id: string, name: string, settings: array<string, mixed>}|null
	 */
	public static function parse( $text ): ?array {
		$manager = self::manager();
		if ( ! is_string( $text ) || '' === $text || null === $manager ) {
			return null;
		}
		try {
			$data = $manager->tag_text_to_tag_data( $text );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! is_array( $data ) || ! is_string( $data['name'] ?? null ) || '' === $data['name'] ) {
			return null;
		}
		return [
			'id'       => (string) ( $data['id'] ?? '' ),
			'name'     => $data['name'],
			'settings' => is_array( $data['settings'] ?? null ) ? $data['settings'] : [],
		];
	}

	/**
	 * 給 AI 看的 __dynamic__：{ 控制項: { tag, settings } }；解析不了的回 { raw: true }。
	 *
	 * @param mixed $value 元素設定裡的 __dynamic__。
	 * @return array<string, array<string, mixed>>
	 */
	public static function describe( $value ): array {
		$out = [];
		foreach ( is_array( $value ) ? $value : [] as $control => $text ) {
			if ( ! is_string( $text ) || '' === $text ) {
				continue;
			}
			$tag                      = self::parse( $text );
			$out[ (string) $control ] = null === $tag ? [ 'raw' => true ] : [
				'tag'      => $tag['name'],
				'settings' => $tag['settings'],
			];
		}
		return $out;
	}

	/* ───────────── 檢查與套用 ───────────── */

	/**
	 * 檢查一個綁定並組好字串。
	 *
	 * @param string               $control_name 控制項名稱。
	 * @param array<string, mixed> $control      控制項定義。
	 * @param mixed                $spec         { tag, settings }。
	 * @return array{text: string, tag: string, settings: array<string, mixed>}|\WP_Error
	 */
	public static function build( string $control_name, array $control, $spec ) {
		$where = '「' . $control_name . '」';
		if ( ! is_array( $spec ) || ! is_string( $spec['tag'] ?? null ) || '' === trim( $spec['tag'] ) ) {
			return new \WP_Error( 'dynamic_invalid', $where . '的 dynamic 要是 { "tag": 標籤名稱, "settings": { … } }，或 null（移除）。' );
		}
		$extra = array_diff( array_keys( $spec ), [ 'tag', 'settings' ] );
		if ( [] !== $extra ) {
			return new \WP_Error( 'dynamic_invalid', $where . '的 dynamic 只收 tag 與 settings，不收 ' . implode( '、', array_map( 'strval', $extra ) ) . '。' );
		}
		$name = trim( $spec['tag'] );
		$tag  = 1 === preg_match( '/^[A-Za-z0-9_-]{1,100}$/', $name ) ? self::tag( $name ) : null;
		if ( null === $tag ) {
			return new \WP_Error( 'dynamic_tag_unknown', $where . '：這個網站沒有動態標籤「' . $name . '」（提供它的外掛可能沒啟用）；用 elementor-dynamic-tags-list 查可用的標籤。' );
		}
		$group = self::group_of( $tag );
		$why   = self::tag_denied_reason( $name, $tag );
		if ( '' !== $why ) {
			$code = in_array( $group, self::ALLOWED_GROUPS, true ) || isset( self::denied_tags()[ $name ] ) || 1 === preg_match( self::DENIED_PATTERN, $name ) ? 'dynamic_tag_denied' : 'dynamic_group_denied';
			return new \WP_Error( $code, $where . '：動態標籤「' . $name . '」不開放給 AI 使用：' . $why );
		}
		$accepts = self::control_categories( $control );
		if ( [] === $accepts ) {
			return new \WP_Error( 'dynamic_not_supported', $where . '這個控制項不支援動態標籤（widget-schema 裡有 dynamic 的控制項才可以）。' );
		}
		$cats = self::categories_of( $tag );
		if ( [] === array_intersect( $cats, $accepts ) ) {
			return new \WP_Error( 'dynamic_category_mismatch', $where . '接受的標籤分類是 ' . implode( '、', $accepts ) . '，「' . $name . '」是 ' . implode( '、', $cats ) . '，不能套在這裡。' );
		}
		$settings = self::clean_settings( $name, $tag, $spec['settings'] ?? [], $control_name );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}
		$text = self::to_text( YSElementorTree::new_id(), $name, $settings );
		// 用 Elementor 自己的解析器讀回來，要跟送出的一樣（避免字串格式在前台被讀成別的東西）。
		$back = self::parse( $text );
		if ( null === $back || $back['name'] !== $name || ! self::same_settings( $back['settings'], $settings ) ) {
			return new \WP_Error( 'dynamic_invalid', $where . '的標籤設定組不成 Elementor 讀得懂的格式，沒有寫入。' );
		}
		return [
			'text'     => $text,
			'tag'      => $name,
			'settings' => $settings,
		];
	}

	/**
	 * 兩份標籤設定一樣（最外層一律當物件比，空設定 [] 與 {} 視為相同）。
	 *
	 * @param array<string, mixed> $a 設定。
	 * @param array<string, mixed> $b 設定。
	 */
	public static function same_settings( array $a, array $b ): bool {
		return wp_json_encode( (object) $a ) === wp_json_encode( (object) $b );
	}

	/**
	 * 標籤設定：只收標籤宣告的資料控制項，值照型別檢查。
	 *
	 * @param string $name         標籤名稱。
	 * @param object $tag          標籤。
	 * @param mixed  $in           送來的 settings。
	 * @param string $control_name 綁在哪個控制項（訊息用）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function clean_settings( string $name, $tag, $in, string $control_name ) {
		$where = '「' . $control_name . '」';
		if ( ! is_array( $in ) ) {
			return new \WP_Error( 'dynamic_setting_invalid', $where . '的 settings 要是物件。' );
		}
		$controls = self::tag_controls( $tag );
		$rule     = self::rule_name( $name, $tag );
		$denied   = self::denied_settings( $name, $tag );
		$fields   = YSElementorDynamicFields::field_controls( $rule, self::field_group( $tag ) );
		$out      = [];
		foreach ( $in as $key => $value ) {
			$key = (string) $key;
			if ( isset( $denied[ $key ] ) ) {
				return new \WP_Error( 'dynamic_setting_denied', $where . '：標籤「' . $name . '」的設定「' . $key . '」不開放：' . $denied[ $key ] );
			}
			$control = $controls[ $key ] ?? null;
			if ( null === $control ) {
				$allowed = array_values( array_diff( array_keys( $controls ), array_keys( $denied ) ) );
				return new \WP_Error( 'dynamic_setting_unknown', $where . '：標籤「' . $name . '」沒有設定「' . $key . '」。' . ( [] !== $allowed ? '可以給的：' . implode( '、', $allowed ) . '。' : '這個標籤不用設定。' ) );
			}
			if ( null === $value ) {
				continue; // 沒給＝用預設。
			}
			if ( isset( $fields[ $key ] ) ) {
				$clean = YSElementorDynamicFields::validate( $fields[ $key ], $name, $key, $control, $value, $where );
			} else {
				$clean = self::setting_value( $name, $key, $control, $value, $where, $tag );
			}
			if ( ! is_wp_error( $clean ) ) {
				$clean = self::key_rule( $name, $tag, $key, $clean, $where );
			}
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			$out[ $key ] = $clean;
		}
		foreach ( $fields as $key => $kind ) {
			if ( ! isset( $out[ $key ] ) && YSElementorDynamicFields::required( $rule, $key, $kind, $out ) ) {
				return new \WP_Error( 'dynamic_field_required', $where . '：標籤「' . $name . '」要指定欄位（settings.' . $key . '）；可選的欄位用 elementor-dynamic-tags-list 帶 tag 查。' );
			}
		}
		$cross = YSElementorDynamicFields::finish( $rule, $out, $name, $where );
		if ( null !== $cross ) {
			return $cross;
		}
		// 整份設定再跑一次 HTML 規則（任何深度、不分鍵名都看危險網址：before／after／fallback 會原樣印在頁面上）。
		$unsafe = YSHtmlGuard::check_value( $out, null, 'dynamic.' . $control_name . '.settings', false, 1 );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		// 1.4.0 第四次審查 A：before＋欄位的值＋after 原樣接起來印在頁面上（再經過 do_shortcode）：「[」與名稱分在兩段也會拼成短代碼。
		// 上面的檢查已經擋 before／after／fallback 本身（結尾單獨的 [、開頭是名稱）；這裡再看跟值接起來的邊界（after 以名稱的結尾幾個字開頭）。
		$edge = \YangSheep\MCP\Security\YSShortcodeGuard::edge_problem(
			is_string( $out['before'] ?? null ) ? $out['before'] : '',
			is_string( $out['after'] ?? null ) ? $out['after'] : ''
		);
		if ( null !== $edge ) {
			return new \WP_Error( \YangSheep\MCP\Security\YSShortcodeGuard::CODE, $where . '：標籤「' . $name . '」的 ' . $edge . '。' . \YangSheep\MCP\Security\YSShortcodeGuard::rule() );
		}
		return $out;
	}

	/**
	 * 一個一般設定的值（不是欄位控制項）。
	 *
	 * @param string               $name    標籤名稱。
	 * @param string               $key     設定名稱。
	 * @param array<string, mixed> $control 設定的控制項定義。
	 * @param mixed                $value   值。
	 * @param string               $where   訊息開頭。
	 * @param object|null          $tag     標籤物件。
	 * @return mixed|\WP_Error
	 */
	private static function setting_value( string $name, string $key, array $control, $value, string $where, $tag = null ) {
		$type = (string) ( $control['type'] ?? '' );
		$at   = $where . '：標籤「' . $name . '」的設定「' . $key . '」';
		if ( ! in_array( $type, self::SETTING_TYPES, true ) ) {
			return new \WP_Error( 'dynamic_setting_unsupported', $at . '是「' . $type . '」控制項（例如用搜尋選單選文章），MCP 不支援；不給就用預設（通常是目前的文章或商品）。' );
		}
		switch ( $type ) {
			case 'text':
			case 'textarea':
				if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
					return new \WP_Error( 'dynamic_setting_invalid', $at . '要是文字。' );
				}
				$value = (string) $value;
				if ( mb_strlen( $value ) > self::MAX_TEXT ) {
					return new \WP_Error( 'dynamic_setting_invalid', $at . '最多 ' . self::MAX_TEXT . ' 個字。' );
				}
				$bad = YSElementorRules::html_violation( $value );
				if ( null !== $bad ) {
					return new \WP_Error( 'unsafe_html', $at . $bad . '。' );
				}
				return $value;
			case 'select':
			case 'select2':
			case 'choose':
				return self::option_value( $name, $key, $control, $value, $at, $tag );
			case 'switcher':
				if ( true === $value || 'yes' === $value ) {
					return 'yes';
				}
				if ( false === $value || '' === $value ) {
					return '';
				}
				return new \WP_Error( 'dynamic_setting_invalid', $at . '是開關，要給 "yes" 或 ""（true／false 也可以）。' );
			case 'number':
				if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( $value ) ) ) {
					return new \WP_Error( 'dynamic_setting_invalid', $at . '要是數字。' );
				}
				return is_string( $value ) ? $value + 0 : $value;
			case 'date_time':
				if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $value ) ) {
					return new \WP_Error( 'dynamic_setting_invalid', $at . '的日期格式要是 YYYY-MM-DD 或 YYYY-MM-DD HH:MM。' );
				}
				return $value;
			case 'media':
				$media = YSElementorWriteTools::media_value( $value, $name . '.' . $key );
				return is_wp_error( $media ) ? $media : [
					'id'  => $media['id'],
					'url' => $media['url'],
				];
			case 'gallery':
				if ( ! is_array( $value ) || count( $value ) > 50 ) {
					return new \WP_Error( 'dynamic_setting_invalid', $at . '要是媒體庫附件陣列 [ { "id": 附件ID }, … ]（最多 50 個）。' );
				}
				$items = [];
				foreach ( $value as $one ) {
					$media = YSElementorWriteTools::media_value( $one, $name . '.' . $key );
					if ( is_wp_error( $media ) ) {
						return $media;
					}
					$items[] = [
						'id'  => $media['id'],
						'url' => $media['url'],
					];
				}
				return $items;
			case 'url':
				return YSElementorWriteTools::url_value( $value, $name . '.' . $key );
		}
		return new \WP_Error( 'dynamic_setting_unsupported', $at . '的型別不支援。' );
	}

	/**
	 * 選單的值：要在選項裡（multiple 的給陣列），option_allow 有限制時只能選開放的。
	 *
	 * @param string               $name    標籤名稱。
	 * @param string               $key     設定名稱。
	 * @param array<string, mixed> $control 控制項定義。
	 * @param mixed                $value   值。
	 * @param string               $at      訊息開頭。
	 * @param object|null          $tag     標籤物件。
	 * @return string|string[]|\WP_Error
	 */
	private static function option_value( string $name, string $key, array $control, $value, string $at, $tag = null ) {
		$options  = YSElementorDynamicFields::flatten_options( $control );
		$multiple = ! empty( $control['multiple'] );
		$values   = $multiple && is_array( $value ) ? array_values( $value ) : [ $value ];
		$allow    = self::option_allow( $name, $key, $tag );
		$out      = [];
		foreach ( $values as $one ) {
			if ( ! is_string( $one ) && ! is_int( $one ) ) {
				return new \WP_Error( 'dynamic_setting_invalid', $at . ( $multiple ? '要是選項值的陣列。' : '要是一個選項值（文字）。' ) );
			}
			$one = (string) $one;
			if ( null !== $allow && ! in_array( $one, $allow, true ) ) {
				return new \WP_Error( 'dynamic_setting_invalid', $at . ( [] !== $allow ? '只能選 ' . implode( '、', array_slice( $allow, 0, 40 ) ) : '沒有開放的選項' ) . '（' . self::allow_why( $key ) . '）' );
			}
			if ( ! array_key_exists( $one, $options ) ) {
				return new \WP_Error( 'dynamic_setting_invalid', $at . '沒有選項「' . $one . '」。' . ( [] !== $options ? '可選：' . implode( '、', array_slice( array_map( 'strval', array_keys( $options ) ), 0, 30 ) ) . '。' : '目前沒有可選的值。' ) );
			}
			$out[] = $one;
		}
		return $multiple ? $out : $out[0];
	}

	/**
	 * 照設定鍵的規則（不管控制項型別、不管標籤名稱，選單之外的型別也套）：
	 * - KEY_ALLOW 的鍵、jet-object-property 一族的 object_prop：值要在開放的選項裡；
	 * - query_id：Query Builder 查詢跟 Listing Grid 同一套（YSElementorDataSources::query_problems）；
	 * - KEY_NAMES 的鍵：名稱不像秘密或個資。
	 *
	 * @param string      $name  標籤名稱。
	 * @param object|null $tag   標籤物件。
	 * @param string      $key   設定名稱。
	 * @param mixed       $value 檢查過的值。
	 * @param string      $where 訊息開頭。
	 * @return mixed|\WP_Error
	 */
	private static function key_rule( string $name, $tag, string $key, $value, string $where ) {
		$at    = $where . '：標籤「' . $name . '」的設定「' . $key . '」';
		$allow = self::option_allow( $name, $key, $tag );
		if ( null !== $allow ) {
			foreach ( is_array( $value ) ? $value : [ $value ] as $one ) {
				if ( ! is_scalar( $one ) || ! in_array( (string) $one, $allow, true ) ) {
					return new \WP_Error( 'dynamic_setting_invalid', $at . ( [] !== $allow ? '只能選 ' . implode( '、', array_slice( $allow, 0, 40 ) ) : '沒有開放的選項' ) . '（' . self::allow_why( $key ) . '）' );
				}
			}
		}
		if ( 'query_id' === $key && is_scalar( $value ) && '' !== (string) $value ) {
			$bad = YSElementorDataSources::query_problems( (string) $value );
			if ( [] !== $bad ) {
				return new \WP_Error( 'datasource_denied' === $bad[0][0] ? 'dynamic_setting_denied' : 'dynamic_setting_invalid', $at . '：' . $bad[0][1] );
			}
		}
		if ( in_array( $key, self::KEY_NAMES, true ) && is_string( $value ) && YSElementorDynamicFields::secret_or_pii( (string) preg_replace( '/^.*(?:__|::)/', '', $value ) ) ) {
			return new \WP_Error( 'dynamic_field_denied', $at . '：「' . $value . '」看起來是秘密或個資，不開放顯示在頁面上。' );
		}
		return $value;
	}

	/**
	 * 把 dynamic 參數套到一個元素：每個控制項檢查、組字串，null 就拿掉；回新的元素與摘要。
	 * 同一個控制項原本就綁同一個標籤、同樣設定時沿用原本的字串（標籤 ID 不變，重送不會變動）。
	 *
	 * @param array<string, mixed>                $node     元素。
	 * @param mixed                               $dynamic  { 控制項: { tag, settings } | null }。
	 * @param array<string, array<string, mixed>> $controls 可以綁的控制項（內容分頁的控制項，YSElementorWriteTools::content_keys）。
	 * @return array{node: array<string, mixed>, summary: array<string, mixed>}|\WP_Error
	 */
	public static function apply( array $node, $dynamic, array $controls ) {
		$id = (string) ( $node['id'] ?? '' );
		if ( ! is_array( $dynamic ) || [] === $dynamic ) {
			return new \WP_Error( 'dynamic_invalid', 'dynamic 要是物件 { 控制項名稱: { "tag": …, "settings": { … } } 或 null }。' );
		}
		if ( count( $dynamic ) > self::MAX_BINDINGS ) {
			return new \WP_Error( 'dynamic_invalid', '一個元素一次最多綁或移除 ' . self::MAX_BINDINGS . ' 個動態標籤。' );
		}
		$type = YSElementorRules::type_of( $node );
		if ( null === $type || YSElementorRules::is_atomic( $type ) ) {
			return new \WP_Error( 'dynamic_not_supported', '元素 ' . $id . ( null === $type ? ' 的類型這個網站沒有註冊' : ' 是 Elementor 4 原子元件（動態格式不同）' ) . '，不能用 dynamic。' );
		}
		$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
		$current  = isset( $settings[ self::KEY ] ) && is_array( $settings[ self::KEY ] ) ? $settings[ self::KEY ] : [];
		$summary  = [];
		foreach ( $dynamic as $control_name => $spec ) {
			$control_name = (string) $control_name;
			$control      = $controls[ $control_name ] ?? null;
			if ( null === $spec ) {
				if ( ! isset( $current[ $control_name ] ) ) {
					return new \WP_Error( 'dynamic_not_set', '元素 ' . $id . ' 的「' . $control_name . '」沒有綁動態標籤，沒有東西可以移除。' );
				}
				unset( $current[ $control_name ] );
				$summary[ $control_name ] = null;
				continue;
			}
			if ( ! is_array( $control ) || [] === self::control_categories( $control ) ) {
				$usable = array_keys( array_filter( $controls, static fn( $c ): bool => is_array( $c ) && [] !== self::control_categories( $c ) ) );
				return new \WP_Error( 'dynamic_not_supported', '元素 ' . $id . ' 的「' . $control_name . '」不是內容分頁裡支援動態標籤的控制項。' . ( [] !== $usable ? '可以綁的：' . implode( '、', array_slice( $usable, 0, 30 ) ) . '。' : '這個元素沒有可以綁動態標籤的控制項。' ) );
			}
			$built = self::build( $control_name, $control, $spec );
			if ( is_wp_error( $built ) ) {
				return new \WP_Error( $built->get_error_code(), '元素 ' . $id . ' ' . $built->get_error_message(), $built->get_error_data() );
			}
			$old = self::parse( $current[ $control_name ] ?? null );
			if ( null !== $old && $old['name'] === $built['tag'] && self::same_settings( $old['settings'], $built['settings'] ) ) {
				$built['text'] = (string) $current[ $control_name ];
			}
			$current[ $control_name ] = $built['text'];
			$summary[ $control_name ] = [
				'tag'      => $built['tag'],
				'settings' => (object) $built['settings'],
			];
		}
		if ( count( $current ) > self::MAX_PER_ELEMENT ) {
			return new \WP_Error( 'dynamic_invalid', '一個元素最多 ' . self::MAX_PER_ELEMENT . ' 個動態標籤。' );
		}
		if ( [] === $current ) {
			unset( $settings[ self::KEY ] );
		} else {
			$settings[ self::KEY ] = $current;
		}
		$node['settings'] = $settings;
		return [
			'node'    => $node,
			'summary' => $summary,
		];
	}

	/**
	 * insert 與 page-write：元素樹裡每個帶 dynamic 的元素展開成 settings.__dynamic__（拿掉 dynamic 鍵）。
	 * 回展開後的樹與 { 元素 ID: 摘要 }；元素 ID 要先補好（insert 由伺服器重給、page-write 由 fill_ids 補）。
	 *
	 * @param array<int, mixed> $nodes 元素清單。
	 * @param int               $depth 深度（防無限遞迴）。
	 * @return array{nodes: array<int, mixed>, summary: array<string, array<string, mixed>>}|\WP_Error
	 */
	public static function expand( array $nodes, int $depth = 0 ) {
		$summary = [];
		if ( $depth > YSElementorRules::MAX_DEPTH ) {
			return [
				'nodes'   => $nodes,
				'summary' => [],
			];
		}
		foreach ( $nodes as $i => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( array_key_exists( 'dynamic', $node ) ) {
				$spec = $node['dynamic'];
				unset( $node['dynamic'] );
				$done = self::apply( $node, $spec, YSElementorWriteTools::content_keys( YSElementorRules::type_of( $node ) ) );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				$node                                   = $done['node'];
				$summary[ (string) ( $node['id'] ?? '' ) ] = $done['summary'];
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$sub = self::expand( $node['elements'], $depth + 1 );
				if ( is_wp_error( $sub ) ) {
					return $sub;
				}
				$node['elements'] = $sub['nodes'];
				$summary          = $summary + $sub['summary'];
			}
			$nodes[ $i ] = $node;
		}
		return [
			'nodes'   => $nodes,
			'summary' => $summary,
		];
	}

	/**
	 * 存檔後讀回：每個綁定與移除都要照送出的存進去。回對不上的「元素 ID.控制項」清單（空陣列＝都對）。
	 *
	 * @param array<int, mixed>                          $tree    讀回的樹。
	 * @param array<string, array<string, string|null>> $expect  { 元素 ID: { 控制項: 字串（null＝要拿掉） } }。
	 * @return string[]
	 */
	public static function mismatches( array $tree, array $expect ): array {
		$bad = [];
		foreach ( $expect as $id => $controls ) {
			$path = YSElementorTree::resolve_one( $tree, (string) $id );
			$node = is_array( $path ) ? YSElementorTree::node_at( $tree, $path ) : null;
			$have = is_array( $node ) && is_array( $node['settings'][ self::KEY ] ?? null ) ? $node['settings'][ self::KEY ] : [];
			foreach ( $controls as $control => $text ) {
				if ( ( $have[ $control ] ?? null ) !== $text ) {
					$bad[] = $id . '.' . $control;
				}
			}
		}
		return $bad;
	}

	/**
	 * 摘要轉成讀回要比對的值：{ 元素 ID: { 控制項: 字串或 null } }（從套用後的節點取字串）。
	 *
	 * @param array<int, mixed>                    $tree    套用後要存的樹。
	 * @param array<string, array<string, mixed>> $summary { 元素 ID: { 控制項: 摘要或 null } }。
	 * @return array<string, array<string, string|null>>
	 */
	public static function expectations( array $tree, array $summary ): array {
		$out = [];
		foreach ( $summary as $id => $controls ) {
			$path = YSElementorTree::resolve_one( $tree, (string) $id );
			$node = is_array( $path ) ? YSElementorTree::node_at( $tree, $path ) : null;
			$have = is_array( $node ) && is_array( $node['settings'][ self::KEY ] ?? null ) ? $node['settings'][ self::KEY ] : [];
			foreach ( $controls as $control => $one ) {
				$out[ (string) $id ][ (string) $control ] = null === $one ? null : ( isset( $have[ $control ] ) ? (string) $have[ $control ] : '' );
			}
		}
		return $out;
	}

	/**
	 * 要寫的元素（含子元素）上所有動態標籤的讀回期望 { 元素 ID: { 控制項: 字串 } }，加上這次移除的（null）。
	 * 只算站上註冊得到的標籤：外掛停用後留下的標籤 Elementor 存檔時本來就會丟掉，不當成錯誤（跟 1.4.0 之前一樣）。
	 * 原本就有、原樣帶回的綁定也一起比對：存檔時被其他外掛拿掉的話一樣還原，不會默默弄丟。
	 *
	 * @param array<int, mixed>                    $nodes   要寫的元素（套用後）。
	 * @param array<string, array<string, mixed>> $summary 這次的摘要 { 元素 ID: { 控制項: 摘要或 null } }。
	 * @return array<string, array<string, string|null>>
	 */
	public static function expect_all( array $nodes, array $summary = [] ): array {
		$out   = self::expectations( $nodes, $summary );
		$tags  = self::tags();
		$stack = array_values( $nodes );
		$seen  = 0;
		while ( [] !== $stack && $seen < 20000 ) {
			$node = array_pop( $stack );
			++$seen;
			if ( ! is_array( $node ) ) {
				continue;
			}
			$id = (string) ( $node['id'] ?? '' );
			foreach ( is_array( $node['settings'][ self::KEY ] ?? null ) ? $node['settings'][ self::KEY ] : [] as $control => $text ) {
				$tag = is_string( $text ) ? self::parse( $text ) : null;
				if ( '' !== $id && null !== $tag && isset( $tags[ $tag['name'] ] ) && ! array_key_exists( (string) $control, $out[ $id ] ?? [] ) ) {
					$out[ $id ][ (string) $control ] = $text;
				}
			}
			foreach ( is_array( $node['elements'] ?? null ) ? $node['elements'] : [] as $child ) {
				$stack[] = $child;
			}
		}
		return $out;
	}

	/**
	 * 核准單預覽用的一行：「控制項 → 標籤（設定…）」或「控制項：移除動態標籤」。
	 *
	 * @param string $control 控制項。
	 * @param mixed  $one     摘要（null＝移除）。
	 */
	public static function preview_line( string $control, $one ): string {
		if ( null === $one ) {
			return sprintf( /* translators: %s: 控制項 */ __( '%s：移除動態標籤（改回控制項原本的值）', 'ys-mcp' ), $control );
		}
		$settings = (array) ( $one['settings'] ?? [] );
		return sprintf( /* translators: 1: 控制項 2: 標籤 */ __( '%1$s → 動態標籤 %2$s', 'ys-mcp' ), $control, (string) ( $one['tag'] ?? '' ) . ( [] !== $settings ? ' ' . (string) wp_json_encode( $settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '' ) );
	}
}
