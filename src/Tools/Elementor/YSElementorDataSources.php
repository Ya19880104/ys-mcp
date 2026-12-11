<?php
/**
 * elementor 工具包：會自己取資料的元件的「資料來源」設定（1.4.0）
 *
 * JetEngine 的 Dynamic Field／Image／Link／Terms／Meta／Repeater 與 Listing Grid（含 Calendar、Maps Listing）不用動態標籤，
 * 自己在設定裡選資料來源；Elementor 也不檢查選單的值是不是選項之一。所以 AI 新增或改這些設定時，套用跟動態標籤（YSElementorDynamic）同一套規則：
 * - 來源只准目前物件（文章、分類、WooCommerce 商品）的欄位與 JetEngine／ACF 選項頁；網址參數、使用者欄位與「目前登入者」這類情境、
 *   任意 option、關聯的其他文章、Query Builder 查詢不開放。
 * - 自填的 meta 鍵：不是私有鍵（底線開頭）、不像秘密或個資、站上真的有（YSElementorDynamicFields::meta_key_in，跟標籤同一套）。
 * - 物件欄位：只收文章、分類欄位與 WooCommerce 商品的讀值方法。JetEngine 找不到同名屬性時會直接呼叫物件上同名的方法（data.php get_prop），
 *   自填任意名稱等於呼叫任意方法（例：商品的 delete）。
 * - filter callback：只開放 CALLBACKS 列的 JetEngine 內建轉換（原因寫在旁邊）；do_shortcode、外站嵌入、讀使用者資料的、自訂函式拒收。
 * - 會跑 JetEngine 巨集或短代碼的文字（欄位格式、repeater 格式、連結的 query 參數、查詢值、找不到時的訊息）：巨集只開放 MACROS 列的、
 *   不能帶 {…} 設定（可以把情境換成目前登入者）；已註冊的短代碼不開放（會被執行）。
 * - Listing Grid：listing 範本與 Query Builder 查詢只收文章、分類（或其 repeater）的；文章狀態只收公開的；文章類型要是公開的；
 *   listing 範本自己列的文章類型、分類法也要公開，列選項頁 repeater 的要綁定帳號有那個選項頁的能力；
 *   使用者查詢、CCT 查詢、網址參數當查詢值、自訂「隱藏元件」函式（JetEngine 會直接 call_user_func）不開放。
 * - 型別先檢查（shapes）：KEYS／GRID_KEYS 列的設定該是純量的給了陣列或物件一律拒收（datasource_invalid）——檢查讀到的是空字串，
 *   JetEngine 卻照原值用（例 hide_widget_if 給 [類別, 方法] 會被 call_user_func）；清單型（LIST_KEYS）收純量陣列，repeater 型（ROW_KEYS）逐項看。
 * - JetEngine 選項頁、ACF options: 欄位：綁定帳號要有那個選項頁的能力（跟 jetengine-options-get 一樣，YSElementorFieldAccess）；
 *   ACF 欄位不能在使用者群組（位置規則 user_form、user_role）；名稱像秘密或個資的跟 meta 鍵同一個標準（YSElementorDynamicFields::secret_or_pii）。
 * - 「目前 repeater 項目」的子欄位：要是站上開放的 repeater 的子欄位（YSElementorRepeaterFields，跟 jet-repeater-field-data 標籤同一套）。
 * - Elementor Pro 的 Post Info：分類項目只收公開的分類法。Pro 其他直接輸出欄位值的元件（作者資訊、商品資料…）只輸出固定的公開欄位，
 *   WooCommerce 的 wc-single-elements 自己核對函式白名單，不用另外管；Posts／Loop 的查詢照指示不管。
 * - JetEngine 的 jet-listing-woo-data 自己核對 hook 與函式白名單，不用另外管。
 * 頁面上原本就有的設定照指紋原樣保留（跟 __dynamic__ 同一套，指紋放在 YSElementorRules::literal_fingerprints 同一份清單）：
 * 一個元件的資料來源設定（KEYS 列的鍵）整組跟頁面上同一種元件的某一組一模一樣就放行；有任何一個改了，整組照規則重新檢查
 * （改了來源，原本沒在用的舊設定也會生效，所以一起檢查；不合規的舊設定要一起改掉或清空）。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Tools\Core\YSPostTools;

defined( 'ABSPATH' ) || exit;

final class YSElementorDataSources {

	/** 指紋前綴。 */
	public const FP = 'source:';

	/** Listing Grid 一族：Calendar、Multi-day Calendar、Maps Listing 都是 Listing Grid 的子類，查詢設定一樣。 */
	private const GRID = [ 'jet-listing-grid', 'jet-listing-calendar', 'jet-listing-multiday-calendar', 'jet-engine-maps-listing' ];

	/**
	 * Listing Grid 一族的資料來源設定。
	 * 1.4.0 審查 E2：加上 Calendar（年份選單會跑巨集）、Multi-day Calendar（事件內容與動態顏色會跑巨集與短代碼）、
	 * Maps Listing（地址欄位、標記圖片欄位、標記文字的來源與 callback、條件標記）自己的設定。
	 */
	private const GRID_KEYS = [
		'lisitng_id', 'post_status', 'use_custom_post_types', 'custom_post_types', 'custom_query', 'custom_query_id', 'posts_query',
		'terms_object_ids', 'terms_include', 'terms_exclude', 'terms_parent', 'terms_child_of', 'terms_meta_query',
		'users_role__in', 'users_role__not_in', 'users_include', 'users_exclude', 'users_search_query', 'users_search_columns', 'users_meta_query',
		'jet_cct_query', 'hide_widget_if', 'not_found_message', 'group_by_key', 'end_date_key',
		'start_year_select', 'end_year_select',
		'event_content', 'use_dynamic_styles', 'dynamic_badge_color', 'dynamic_badge_bg_color', 'dynamic_badge_border_color', 'dynamic_badge_dot_color',
		'address_field', 'add_lat_lng', 'lat_lng_address_field', 'custom_center', 'marker_type', 'marker_image_field', 'marker_image_field_custom',
		'marker_icon_color_dynamic', 'marker_label_type', 'marker_label_field', 'marker_label_field_custom', 'marker_label_text', 'marker_label_format_cb',
		'user_data_to_get', 'marker_label_custom', 'marker_label_custom_output', 'multiple_marker_types', 'multiple_markers',
		// 1.4.0 第四次審查：JetEngine Listing Injections（插入別的 listing 範本；條件可以讀目前項目的 meta、值會跑巨集與短代碼）。
		'inject_alternative_items', 'injection_items',
		// 1.4.0 補審 C：Maps Listing 的標記圖片網址（JetEngine 先 html_entity_decode 再 esc_url_raw，見 entity_url）。
		'marker_image', 'user_location_marker_image',
		// 1.4.0 複審 C：地圖叢集的自訂圖片（leaflet；每列 cluster_image 一樣先解開實體再清理）。
		'marker_cluster_images',
	];

	/** 其他元件的資料來源設定（簽名只看這些鍵；開關也算，打開會讓下層設定生效）。 */
	private const KEYS = [
		'jet-listing-dynamic-field'    => [ 'dynamic_field_source', 'dynamic_field_post_object', 'dynamic_field_post_meta', 'dynamic_field_post_meta_custom', 'dynamic_field_option', 'acf_field_key', 'dynamic_field_var_name', 'dynamic_field_filter', 'filter_callback', 'filter_callbacks', 'dynamic_field_custom', 'dynamic_field_format', 'field_fallback', 'object_context', 'user_data_to_get' ],
		'jet-listing-dynamic-image'   => [ 'dynamic_image_source', 'dynamic_field_option', 'acf_field_key', 'dynamic_image_source_custom', 'linked_image', 'image_link_source', 'image_link_option', 'acf_link_field_key', 'image_link_source_custom', 'object_context' ],
		'jet-listing-dynamic-link'     => [ 'dynamic_link_source', 'dynamic_link_option', 'acf_field_key', 'dynamic_link_source_custom', 'link_label', 'add_query_args', 'query_args', 'url_anchor', 'object_context', 'added_to_store_url' ],
		'jet-listing-dynamic-terms'    => [ 'from_tax', 'object_context' ],
		'jet-listing-dynamic-meta'     => [ 'meta_items' ],
		'jet-listing-dynamic-repeater' => [ 'dynamic_field_source', 'dynamic_field_option', 'acf_field_key', 'je_query_id', 'dynamic_field_format', 'nested_templates', 'object_context' ],
		'post-info'                    => [ 'icon_list' ],
	];

	/** 目前物件的情境（動態標籤的 object_context 也用這份；使用者類情境會讀到個資，CCT 不支援）。 */
	public const CONTEXTS = [ 'default_object', 'wp_object', 'parent_object' ];

	/** 物件欄位：文章與分類（動態標籤 jet-object-property 一族也用這份）。 */
	public const OBJECT_PROPS = [ 'post_id', 'post_title', 'post_name', 'post_type', 'post_date', 'post_modified', 'post_content', 'post_excerpt', 'post_status', 'term_id', 'name', 'slug', 'description', 'count', 'parent' ];

	/** 字串清單（多選）的設定；GRID_KEYS／KEYS 裡沒列在這裡、ROW_KEYS、ANY_KEYS 的一律要是純量（文字、數字、開關）。 */
	private const LIST_KEYS = [ 'post_status', 'custom_post_types' ];

	/** 1.4.0 補審 C：媒體設定（{ url, id, … } 或網址字串）。 */
	private const MEDIA_KEYS = [ 'marker_image', 'user_location_marker_image' ];

	/**
	 * repeater 設定 => { 會檢查的子設定: s（純量）或 l（字串清單） }：值要是物件陣列，子設定照型別。
	 * 型別不對時，檢查拿到的是空字串（看起來沒填），JetEngine 卻照原值用（例：hide_widget_if 給陣列會被 call_user_func），所以先擋型別。
	 */
	private const ROW_KEYS = [
		'posts_query'      => [
			'posts_status'            => 'l',
			'meta_key'                => 's',
			'meta_query_key'          => 's',
			'tax_query_taxonomy_meta' => 's',
			'tax_query_terms_meta'    => 's',
			'meta_query_request_val'  => 's',
			'meta_query_val'          => 's',
			'tax_query_terms'         => 's',
			'posts_in'                => 's',
			'posts_not_in'            => 's',
			'posts_parent'            => 's',
			'posts_author_id'         => 's',
			'search_query'            => 's',
			'date_query_after'        => 's',
			'date_query_before'       => 's',
		],
		'terms_meta_query' => [
			'meta_query_key' => 's',
			'meta_query_val' => 's',
		],
		'filter_callbacks' => [
			'filter_callback'  => 's',
			'user_data_to_get' => 's',
		],
		'meta_items'       => [ 'type' => 's' ],
		// 1.4.0 審查 E2：Maps Listing 的條件標記（每列讀一個 meta 跟值比；值、動態顏色會跑巨集與短代碼）。
		'multiple_markers' => [
			'apply_type'                => 's',
			'field_name'                => 's',
			'field_name_custom'         => 's',
			'field_value'               => 's',
			'tax_name'                  => 's',
			'term_name'                 => 's',
			'marker_icon_color_dynamic' => 's',
			'marker_image'              => 'm',
		],
		'nested_templates' => [ 'template' => 's' ],
		// 1.4.0 複審 C：地圖叢集的自訂圖片（cluster_image 是媒體物件或網址，見 entity_url）。
		'marker_cluster_images' => [
			'cluster_image' => 'm',
			'cluster_width' => 's',
		],
		// 1.4.0 第四次審查：Listing Injections 的每一列（item＝插入的 listing 範本 ID）。
		'injection_items'  => [
			'item'                => 's',
			'item_condition_type' => 's',
			'meta_key'            => 's',
			'meta_key_compare'    => 's',
			'meta_key_val'        => 's',
			'tax'                 => 's',
			'terms'               => 's',
			'post_type'           => 's',
			'static_item'         => 's',
			'static_item_context' => 's',
		],
		'icon_list'        => [
			'type'     => 's',
			'taxonomy' => 'l',
		],
	];

	/** 整個不開放的設定（不是空的就拒收，不用看型別）。 */
	private const ANY_KEYS = [ 'users_role__in', 'users_role__not_in', 'users_include', 'users_exclude', 'users_search_query', 'users_search_columns', 'users_meta_query', 'jet_cct_query' ];

	/** 清單最多幾個值。 */
	private const MAX_LIST = 200;

	/** WooCommerce 商品的讀值方法（JetEngine 的 WooCommerce 群組；還要在元件自己的選單裡）。 */
	private const WC_PROP = '/^(get_[a-z0-9_]+|wc_get_product_(category|tag)_list|wc_attr::[a-z0-9_\-]+)$/';

	/** Dynamic Field 開放的來源 => 說明。 */
	private const FIELD_SOURCES = [
		'object'           => '目前物件的欄位（文章、分類、WooCommerce 商品）',
		'meta'             => '目前物件的 meta 欄位',
		'options_page'     => 'JetEngine 選項頁的欄位',
		'repeater_field'   => '目前 repeater 項目的子欄位（repeater listing 裡）',
		'acf_field_groups' => 'ACF 欄位',
	];

	/** 不開放的來源 => 原因（沒列到、也不在開放清單的一律不開放）。 */
	private const DENIED_SOURCES = [
		'query_var'           => '網址參數（query var、$_REQUEST）會直接印到頁面上',
		'relations_hierarchy' => '讀關聯的上上層／下下層文章，不是目前物件的欄位',
		'user_avatar'         => '使用者頭像是使用者資料',
		'delete_post_link'    => '這是刪除這篇文章的連結',
		'je_query'            => 'Query Builder 查詢可以是使用者、留言或 SQL 查詢',
	];

	/** Dynamic Image 固定開放的來源（get_image＝WooCommerce 商品圖，要在選單裡；JetEngine 媒體欄位另外查）。 */
	private const IMAGE_SOURCES = [ 'post_thumbnail', 'options_page', 'acf_field_groups', 'get_image' ];

	/** 連結來源（Dynamic Link、Dynamic Image 的連結）固定開放的（WooCommerce 的要在選單裡；JetEngine 一般欄位另外查）。 */
	private const LINK_SOURCES = [ '_permalink', '_file', 'options_page', 'acf_field_groups', 'get_permalink', 'add_to_cart', 'remove_from_cart' ];

	/** 1.4.0 審查 E10：listing 範本連結來源固定開放的（Dynamic Link 的那些，加上物件欄位與 JetPopup 彈窗；其他要是 JetEngine 文章類型或分類的 meta box 欄位）。 */
	private const LISTING_LINK_SOURCES = [ ...self::LINK_SOURCES, 'object_prop', 'jet_popup' ];

	/**
	 * filter callback 白名單 => 原因：JetEngine 內建、只把欄位值換個格式（日期、數字、ID 轉標題或連結、選項值轉標籤），
	 * 輸出的 HTML 是 WordPress／JetEngine 固定產生的，不執行程式、不讀使用者資料。
	 */
	public const CALLBACKS = [
		'jet_engine_date'                      => '日期格式化',
		'date'                                 => '日期格式化',
		'date_i18n'                            => '日期格式化（在地化）',
		'human_time_diff'                      => '相對時間（幾天前）',
		'number_format'                        => '數字格式化',
		'zeroise'                              => '數字補零',
		'jet_engine_proportional'              => '數字比例換算',
		'get_the_title'                        => '文章 ID 轉標題',
		'jet_engine_render_post_titles'        => '多個文章 ID 轉標題',
		'get_permalink'                        => '文章 ID 轉網址',
		'jet_get_pretty_post_link'             => '文章 ID 轉連結',
		'jet_get_term_name'                    => '分類 ID 轉名稱',
		'get_term_link'                        => '分類 ID 轉網址',
		'jet_get_pretty_term_link'             => '分類 ID 轉連結',
		'jet_engine_post_thumbnail'            => '文章 ID 轉特色圖片',
		'wp_get_attachment_image'              => '媒體 ID 轉圖片',
		'jet_engine_url_scheme'                => '加 tel:／mailto: 等連結前綴',
		'make_clickable'                       => '文字裡的網址轉連結',
		'wpautop'                              => '換行轉段落',
		'jet_engine_render_multiselect'        => '多選值轉文字',
		'jet_engine_render_checkbox_values'    => '勾選值轉文字',
		'jet_engine_render_acf_checkbox_values' => 'ACF 勾選值轉文字',
		'jet_engine_render_field_option_label' => '選項值轉標籤',
		'jet_engine_render_checklist'          => '勾選值轉清單',
		'jet_engine_render_switcher'           => '開關值轉文字',
		'jet_engine_render_field_values_count' => '計算值的個數',
		'jet_engine_label_by_glossary'         => '用詞彙表把值轉標籤',
		'jet_engine_get_child'                 => '取陣列裡的子值',
		'jet_related_posts_list'               => '關聯文章清單（標題＋連結）',
		'jet_related_items_list'               => '關聯項目清單（標題＋連結）',
	];

	/** 不開放的 callback => 原因（沒列在 CALLBACKS 的一律不開放，例如外掛或主題用 filter 加的自訂函式）。 */
	private const DENIED_CALLBACKS = [
		'do_shortcode'                   => '會執行任意短代碼',
		'wp_oembed_get'                  => '會向外站抓內容、輸出外站的 HTML',
		'jet_engine_icon_html'           => '會把欄位值當圖示輸出 HTML（可以是 SVG）',
		'jet_engine_acf_gallery_wp'      => '會經由短代碼輸出',
		'jet_engine_get_user_data_by_id' => '會讀使用者資料',
	];

	/** JetEngine 巨集白名單 => 原因（只取目前物件的 ID、標題、分類、日期）。 */
	public const MACROS = [
		'current_id'         => '目前物件的 ID',
		'object_id'          => '目前物件的 ID',
		'title'              => '目前物件的標題',
		'current_terms'      => '目前文章的分類 ID',
		'current_categories' => '目前文章的分類 ID',
		'current_tags'       => '目前文章的標籤 ID',
		'queried_term'       => '目前分類頁的分類 ID',
		'author_id'          => '目前文章作者的 ID（數字）',
		'current_date'       => '今天的日期',
		'today'              => '今天（時間戳）',
		'str_to_time'        => '日期字串轉時間戳',
	];

	/** Dynamic Meta 的項目：目前文章的日期、作者顯示名稱（文章頁本來就公開的署名）、留言數。 */
	private const META_ITEMS = [ 'date', 'author', 'comments' ];

	/** 文章狀態只收公開的（附件是 inherit）。 */
	private const STATUSES = [ 'publish', 'inherit' ];

	/** listing 範本的來源（query 要再看查詢類型；repeater 是目前物件或選項頁的 repeater 欄位）。 */
	private const LISTING_SOURCES = [ 'posts', 'terms', 'query', 'repeater' ];

	/** Query Builder 查詢類型（文章、分類、目前的主查詢、WooCommerce 商品）。 */
	private const QUERY_TYPES = [ 'posts', 'terms', 'current-wp-query', 'wc-product-query' ];

	/**
	 * 「什麼時候隱藏元件」：空白或查詢沒結果。其他值 JetEngine 會當函式名稱直接呼叫（PHP 函式名稱不分大小寫）。
	 * 1.4.0 審查 E9：照原值比（不去空白、分大小寫）：JetEngine 用原值判斷。
	 */
	private const HIDE_IF = [ '', 'empty_query' ];

	/** 1.4.0 審查 E2：Maps Listing 標記文字的來源（其他類型由外掛用 filter 加，例：CCT 欄位）。 */
	private const MARKER_LABEL_TYPES = [ 'post_title', 'meta_field', 'static_text' ];

	/** 1.4.0 審查 E2：Maps Listing 條件標記的判斷方式。 */
	private const MARKER_APPLY_TYPES = [ 'meta_field', 'post_term', 'has_dynamic_color' ];

	/** 1.4.0 審查 E3：WooCommerce 商品查詢的可見度（hidden＝隱藏商品；空白＝全部，含隱藏的）。 */
	private const WC_VISIBILITY = [ 'visible', 'catalog', 'search' ];

	/** 1.4.0 審查 E3：WooCommerce 商品查詢「Specific」可以篩的特性（其他鍵會直接蓋掉查詢參數，例 status、visibility）。 */
	private const WC_FEATURES = [ 'virtual', 'downloadable', 'featured', 'sold_individually', 'manage_stock', 'reviews_allowed' ];

	/** 一次回傳的錯誤上限（每個元件）。 */
	private const MAX_ERRORS = 20;

	/* ───────────── 指紋與守門 ───────────── */

	/**
	 * 這個元件類型有沒有資料來源設定要管。
	 *
	 * @param string $widget 元件類型。
	 */
	public static function governs( string $widget ): bool {
		return in_array( $widget, self::GRID, true ) || isset( self::KEYS[ $widget ] );
	}

	/**
	 * 一串元素裡資料來源設定的指紋（page-write、set-content 用來判斷哪些是原本就有的）。
	 *
	 * @param array<int, mixed> $nodes 元素清單。
	 * @return array<string, array{id: string, key: string}>
	 */
	public static function fingerprints( array $nodes ): array {
		$out = [];
		YSElementorTree::walk(
			$nodes,
			static function ( array $node ) use ( &$out ): void {
				$widget = self::widget_of( $node );
				if ( '' === $widget ) {
					return;
				}
				$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
				$out[ self::signature( $widget, $settings ) ] = [
					'id'  => (string) ( $node['id'] ?? '' ),
					'key' => '（資料來源）',
				];
			}
		);
		return $out;
	}

	/**
	 * 要寫的元素裡，資料來源設定跟原本不一樣、又不合規則的；回錯誤清單（{ id, path, code, message }）。
	 *
	 * @param array<int, mixed>                             $nodes   要寫的元素。
	 * @param array<string, array{id: string, key: string}> $allowed 原本就有的指紋（literal_fingerprints 的結果）。
	 * @return array<int, array<string, mixed>>
	 */
	public static function violations( array $nodes, array $allowed ): array {
		$errors = [];
		YSElementorTree::walk(
			$nodes,
			static function ( array $node ) use ( &$errors, $allowed ): void {
				$widget = self::widget_of( $node );
				if ( '' === $widget ) {
					return;
				}
				$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
				if ( isset( $allowed[ self::signature( $widget, $settings ) ] ) ) {
					return; // 跟頁面上原本的一模一樣：原樣保留。
				}
				$errors = array_merge( $errors, self::check( $widget, $settings, (string) ( $node['id'] ?? '' ) ) );
			}
		);
		return $errors;
	}

	/**
	 * 檢查一個元件的資料來源設定（不看指紋）。
	 *
	 * @param string               $widget   元件類型。
	 * @param array<string, mixed> $settings 設定。
	 * @param string               $id       元素 ID（訊息用）。
	 * @return array<int, array<string, mixed>>
	 */
	public static function check( string $widget, array $settings, string $id = '' ): array {
		$v = new YSElementorDataSourceCheck( $widget, $settings, $id, self::controls( $widget ) );
		self::shapes( $v, $widget );
		if ( in_array( $widget, self::GRID, true ) ) {
			self::grid( $v );
		} else {
			switch ( $widget ) {
				case 'jet-listing-dynamic-field':
					self::field( $v );
					break;
				case 'jet-listing-dynamic-image':
					self::image( $v );
					break;
				case 'jet-listing-dynamic-link':
					self::link( $v );
					break;
				case 'jet-listing-dynamic-terms':
					self::taxonomy( $v, 'from_tax', $v->text( 'from_tax' ) );
					self::context( $v );
					break;
				case 'jet-listing-dynamic-meta':
					foreach ( $v->items( 'meta_items' ) as $i => $item ) {
						$type = YSElementorDataSourceCheck::str( $item['type'] ?? '' );
						if ( '' !== $type && ! in_array( $type, self::META_ITEMS, true ) ) {
							$v->add( "meta_items[{$i}].type", 'datasource_denied', '項目類型「' . $type . '」不開放；只收 ' . implode( '、', self::META_ITEMS ) . '（目前文章的日期、作者顯示名稱、留言數）。' );
						}
					}
					break;
				case 'jet-listing-dynamic-repeater':
					self::repeater( $v );
					break;
				case 'post-info':
					foreach ( $v->items( 'icon_list' ) as $i => $item ) {
						foreach ( YSElementorDataSourceCheck::strs( $item['taxonomy'] ?? '' ) as $tax ) {
							self::taxonomy( $v, "icon_list[{$i}].taxonomy", $tax );
						}
					}
					break;
			}
		}
		return array_slice( $v->errors(), 0, self::MAX_ERRORS );
	}

	/**
	 * 型別檢查：資料來源設定該是純量的不是純量、該是清單的不是字串清單、repeater 不是物件陣列（子設定照 ROW_KEYS）就拒收。
	 *
	 * @param YSElementorDataSourceCheck $v      檢查器。
	 * @param string                     $widget 元件類型。
	 */
	private static function shapes( YSElementorDataSourceCheck $v, string $widget ): void {
		$keys = in_array( $widget, self::GRID, true ) ? self::GRID_KEYS : ( self::KEYS[ $widget ] ?? [] );
		foreach ( $keys as $key ) {
			$value = $v->get( $key );
			if ( null === $value || in_array( $key, self::ANY_KEYS, true ) ) {
				continue;
			}
			if ( ! isset( self::ROW_KEYS[ $key ] ) ) {
				self::shape( $v, $key, $value, in_array( $key, self::LIST_KEYS, true ) ? 'l' : ( in_array( $key, self::MEDIA_KEYS, true ) ? 'm' : 's' ) );
				continue;
			}
			if ( is_scalar( $value ) && '' === trim( (string) $value ) ) {
				continue;
			}
			if ( ! is_array( $value ) || count( $value ) > self::MAX_LIST ) {
				$v->add( $key, 'datasource_invalid', '「' . $key . '」型別不對：要是 repeater 項目（物件）的陣列，最多 ' . self::MAX_LIST . ' 個。' );
				continue;
			}
			foreach ( array_values( $value ) as $i => $row ) {
				if ( ! is_array( $row ) ) {
					$v->add( "{$key}[{$i}]", 'datasource_invalid', '「' . $key . '」第 ' . $i . ' 個項目型別不對：要是物件。' );
					continue;
				}
				foreach ( self::ROW_KEYS[ $key ] as $sub => $shape ) {
					if ( isset( $row[ $sub ] ) ) {
						self::shape( $v, "{$key}[{$i}].{$sub}", $row[ $sub ], $shape );
					}
				}
			}
		}
	}

	/**
	 * 一個值的型別：s＝純量，l＝純量或純量陣列。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param mixed                      $value 值。
	 * @param string                     $shape s 或 l。
	 */
	private static function shape( YSElementorDataSourceCheck $v, string $path, $value, string $shape ): void {
		if ( is_scalar( $value ) ) {
			return;
		}
		if ( 'l' === $shape && is_array( $value ) && count( $value ) <= self::MAX_LIST && [] === array_filter( $value, static fn( $one ): bool => ! is_scalar( $one ) ) ) {
			return;
		}
		// 媒體：{ url, id, alt, source, size } 這種一層、值都是純量（或 null）的物件。
		if ( 'm' === $shape && is_array( $value ) && count( $value ) <= 20 && [] === array_filter( $value, static fn( $one ): bool => null !== $one && ! is_scalar( $one ) ) ) {
			return;
		}
		$v->add( $path, 'datasource_invalid', '「' . $path . '」型別不對：' . ( 'l' === $shape ? '要是文字或文字陣列（最多 ' . self::MAX_LIST . ' 個）' : ( 'm' === $shape ? '要是網址文字或媒體物件（{ url, id }，值都是文字或數字）' : '要是文字、數字或開關值，不能是陣列或物件' ) ) . '（型別不對時 JetEngine 會照原值使用，檢查看不到）。' );
	}

	/**
	 * 物件欄位能不能用（Dynamic Field 的物件來源、jet-object-property 一族的標籤共用）：文章與分類欄位（OBJECT_PROPS），
	 * 或 WooCommerce 商品的讀值方法（get_ 開頭等，還要在元件／標籤自己的選單裡）；名稱像秘密或個資的不行。
	 * JetEngine 找不到同名屬性時會直接呼叫物件上同名的方法（data.php get_prop），所以不能收任意名稱。
	 *
	 * @param string $value      物件欄位。
	 * @param bool   $in_options 在元件／標籤自己的選單裡。
	 */
	public static function object_prop_ok( string $value, bool $in_options ): bool {
		$wc = 1 === preg_match( self::WC_PROP, $value ) && $in_options;
		return ( in_array( $value, self::OBJECT_PROPS, true ) || $wc ) && ! YSElementorDynamicFields::secret_or_pii( $value );
	}

	/**
	 * Query Builder 查詢的問題（listing 範本、Listing Grid、動態標籤的 query_id 共用）：站上要有、類型要是文章或分類、
	 * 查詢裡的文章類型與分類法要公開、文章狀態只收公開的。回 [ [ 代碼, 說明 ], … ]（datasource_not_found／datasource_denied），沒問題回空陣列。
	 *
	 * @param string $value 查詢 ID。
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function query_problems( string $value ): array {
		$query = null;
		if ( '' !== $value && class_exists( '\Jet_Engine\Query_Builder\Manager' ) ) {
			try {
				$query = \Jet_Engine\Query_Builder\Manager::instance()->get_query_by_id( $value );
			} catch ( \Throwable $e ) {
				$query = null;
			}
		}
		if ( ! is_object( $query ) ) {
			return [ [ 'datasource_not_found', '找不到 JetEngine Query Builder 查詢「' . $value . '」。' ] ];
		}
		$type = method_exists( $query, 'get_query_type' ) ? (string) $query->get_query_type() : (string) ( $query->query_type ?? '' );
		if ( ! in_array( $type, self::QUERY_TYPES, true ) ) {
			return [ [ 'datasource_denied', 'Query Builder 查詢「' . $value . '」的類型是 ' . $type . '，不開放；只收 ' . implode( '、', self::QUERY_TYPES ) . '（使用者、留言、SQL、CCT 查詢會列出使用者資料或任意資料表）。' ] ];
		}
		$args = is_array( $query->query ?? null ) ? $query->query : [];
		$out  = [];
		if ( 'posts' === $type ) {
			foreach ( YSElementorDataSourceCheck::strs( $args['post_type'] ?? [] ) as $post_type ) {
				$bad = self::post_type_problem( $post_type );
				if ( null !== $bad ) {
					$out[] = [ $bad[0], 'Query Builder 查詢「' . $value . '」：' . $bad[1] ];
				}
			}
			$status = array_diff( YSElementorDataSourceCheck::strs( $args['post_status'] ?? [] ), self::STATUSES );
			if ( [] !== $status ) {
				$out[] = [ 'datasource_denied', 'Query Builder 查詢「' . $value . '」查的文章狀態有「' . implode( '、', $status ) . '」，不開放（草稿、私密、any 會把不公開的文章列在頁面上）；只收 ' . implode( '、', self::STATUSES ) . '。' ];
			}
		} elseif ( 'terms' === $type ) {
			foreach ( YSElementorDataSourceCheck::strs( $args['taxonomy'] ?? [] ) as $tax ) {
				$bad = self::taxonomy_problem( $tax );
				if ( null !== $bad ) {
					$out[] = [ $bad[0], 'Query Builder 查詢「' . $value . '」：' . $bad[1] ];
				}
			}
		} elseif ( 'wc-product-query' === $type ) {
			$out = self::wc_query_problems( $value, $args, is_array( $query->dynamic_query ?? null ) ? $query->dynamic_query : [] );
		}
		return $out;
	}

	/**
	 * 1.4.0 審查 E3：WooCommerce 商品查詢（WC_Product_Query）：狀態要明寫而且只有 publish（沒寫時 WooCommerce 預設會查草稿、待審、私密），
	 * 可見度要明寫而且不是 hidden（空白＝全部，含隱藏商品）；「Specific」只能篩商品特性（它會把任意鍵直接蓋進查詢參數），
	 * 動態參數（巨集）不能改狀態與可見度。
	 *
	 * @param string               $value   查詢 ID（訊息用）。
	 * @param array<string, mixed> $args    查詢參數。
	 * @param array<string, mixed> $dynamic 動態參數。
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function wc_query_problems( string $value, array $args, array $dynamic ): array {
		$out    = [];
		$at     = 'Query Builder 查詢「' . $value . '」（WooCommerce 商品）';
		$status = YSElementorDataSourceCheck::strs( $args['status'] ?? [] );
		$extra  = array_diff( $status, [ 'publish' ] );
		if ( [] === $status || [] !== $extra ) {
			$out[] = [ 'datasource_denied', $at . '的商品狀態' . ( [] === $status ? '沒有指定（WooCommerce 預設會查草稿、待審、私密的商品）' : '有「' . implode( '、', $extra ) . '」' ) . '，不開放；請在查詢的 Status 只選 publish。' ];
		}
		$visibility = YSElementorDataSourceCheck::str( $args['visibility'] ?? '' );
		if ( ! in_array( $visibility, self::WC_VISIBILITY, true ) ) {
			$out[] = [ 'datasource_denied', $at . '的可見度是「' . ( '' === $visibility ? '（空白＝全部，含隱藏商品）' : $visibility ) . '」，不開放；請選 ' . implode( '、', self::WC_VISIBILITY ) . '（hidden 是隱藏商品）。' ];
		}
		foreach ( is_array( $args['specific_query'] ?? null ) ? $args['specific_query'] : [] as $row ) {
			$feature = is_array( $row ) ? YSElementorDataSourceCheck::str( $row['feature'] ?? '' ) : '';
			if ( ! is_array( $row ) || ( '' !== $feature && ! in_array( $feature, self::WC_FEATURES, true ) ) ) {
				$out[] = [ 'datasource_denied', $at . '的 Specific 篩選「' . $feature . '」不開放（它會直接蓋掉查詢參數）；只收 ' . implode( '、', self::WC_FEATURES ) . '。' ];
				break;
			}
		}
		foreach ( [ 'status', 'visibility', 'post_status', 'specific_query' ] as $key ) {
			if ( ! YSElementorDataSourceCheck::blank( $dynamic[ $key ] ?? null ) ) {
				$out[] = [ 'datasource_denied', $at . '的動態參數改了「' . $key . '」，不開放（狀態與可見度要固定）。' ];
			}
		}
		return $out;
	}

	/**
	 * 文章類型的問題（不存在、不公開）；沒問題回 null。
	 *
	 * @param string $type 文章類型。
	 * @return array{0: string, 1: string}|null
	 */
	private static function post_type_problem( string $type ): ?array {
		if ( ! post_type_exists( $type ) ) {
			return [ 'datasource_not_found', '站上沒有文章類型「' . $type . '」。' ];
		}
		if ( ! is_post_type_viewable( $type ) || YSPostTools::is_restricted_type( $type ) ) {
			return [ 'datasource_denied', '文章類型「' . $type . '」不公開（交易、內部或前台看不到的類型），不開放列在頁面上。' ];
		}
		return null;
	}

	/**
	 * 分類法的問題（不存在、不公開）；沒問題回 null。
	 *
	 * @param string $tax 分類法。
	 * @return array{0: string, 1: string}|null
	 */
	private static function taxonomy_problem( string $tax ): ?array {
		if ( ! taxonomy_exists( $tax ) ) {
			return [ 'datasource_not_found', '站上沒有分類法「' . $tax . '」。' ];
		}
		if ( ! is_taxonomy_viewable( $tax ) ) {
			return [ 'datasource_denied', '分類法「' . $tax . '」不公開，不開放列在頁面上。' ];
		}
		return null;
	}

	/**
	 * 把欄位規則的錯誤（dynamic_ 開頭的代碼）換成資料來源的代碼加到檢查器。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param \WP_Error                  $error 錯誤。
	 */
	private static function add_error( YSElementorDataSourceCheck $v, string $path, \WP_Error $error ): void {
		$map = [
			'dynamic_field_not_found' => 'datasource_field_not_found',
			'dynamic_field_denied'    => 'datasource_field_denied',
		];
		$v->add( $path, $map[ $error->get_error_code() ] ?? 'datasource_invalid', $error->get_error_message() );
	}

	/**
	 * 元件類型（不是要管的元件回空字串）。
	 *
	 * @param array<string, mixed> $node 元素。
	 */
	private static function widget_of( array $node ): string {
		if ( 'widget' !== ( $node['elType'] ?? '' ) || ! is_string( $node['widgetType'] ?? null ) ) {
			return '';
		}
		return self::governs( $node['widgetType'] ) ? $node['widgetType'] : '';
	}

	/**
	 * 資料來源設定的簽名：元件類型＋KEYS 列的鍵（照鍵名排序）。
	 *
	 * @param string               $widget   元件類型。
	 * @param array<string, mixed> $settings 設定。
	 */
	private static function signature( string $widget, array $settings ): string {
		$keys   = in_array( $widget, self::GRID, true ) ? self::GRID_KEYS : ( self::KEYS[ $widget ] ?? [] );
		$subset = array_intersect_key( $settings, array_flip( $keys ) );
		ksort( $subset );
		return self::FP . md5( $widget . '|' . (string) wp_json_encode( $subset ) );
	}

	/**
	 * 元件的控制項（沒註冊時空陣列；選單的選項從這裡拿）。
	 *
	 * @param string $widget 元件類型。
	 * @return array<string, mixed>
	 */
	private static function controls( string $widget ): array {
		$type = YSElementorRules::widget_type( $widget );
		return $type ? YSElementorRules::controls( $type ) : [];
	}

	/* ───────────── 各元件 ───────────── */

	/**
	 * JetEngine Dynamic Field。
	 *
	 * @param YSElementorDataSourceCheck $v 檢查器。
	 */
	private static function field( YSElementorDataSourceCheck $v ): void {
		$source = $v->text( 'dynamic_field_source', 'object' );
		if ( ! isset( self::FIELD_SOURCES[ $source ] ) ) {
			$v->add( 'dynamic_field_source', 'datasource_denied', '來源「' . $source . '」不開放（' . ( self::DENIED_SOURCES[ $source ] ?? '不在開放清單' ) . '）；可用：' . self::describe( self::FIELD_SOURCES ) . '。' );
		}
		$object = $v->text( 'dynamic_field_post_object' );
		if ( '' !== $object ) {
			self::object_prop( $v, 'dynamic_field_post_object', $object );
		}
		$meta = $v->text( 'dynamic_field_post_meta' );
		if ( '' !== $meta ) {
			self::jet_field( $v, 'dynamic_field_post_meta', $meta, null );
		}
		$custom = $v->text( 'dynamic_field_post_meta_custom' );
		if ( '' !== $custom ) {
			if ( 'object' === $source ) {
				self::object_prop( $v, 'dynamic_field_post_meta_custom', $custom );
			} elseif ( 'repeater_field' === $source ) {
				self::sub_field( $v, 'dynamic_field_post_meta_custom', $custom );
			} else {
				self::meta_key( $v, 'dynamic_field_post_meta_custom', $custom, [ 'post', 'term' ] );
			}
		}
		self::choice( $v, 'dynamic_field_option', 'JetEngine 選項頁的欄位（格式「選項頁::欄位」）', 'jet' );
		self::choice( $v, 'acf_field_key', 'ACF 欄位', 'acf' );
		if ( '' !== $v->text( 'dynamic_field_var_name' ) ) {
			$v->add( 'dynamic_field_var_name', 'datasource_denied', '網址參數（query var）不開放：會直接印到頁面上。請拿掉這個設定或清空。' );
		}
		self::callback( $v, 'filter_callback', $v->text( 'filter_callback' ) );
		self::user_data( $v, 'user_data_to_get', $v->get( 'user_data_to_get' ) );
		foreach ( $v->items( 'filter_callbacks' ) as $i => $item ) {
			self::callback( $v, "filter_callbacks[{$i}].filter_callback", YSElementorDataSourceCheck::str( $item['filter_callback'] ?? '' ) );
			self::user_data( $v, "filter_callbacks[{$i}].user_data_to_get", $item['user_data_to_get'] ?? null );
		}
		self::text_rule( $v, 'dynamic_field_format', $v->text( 'dynamic_field_format' ), true, true, true ); // 1.4.0 第三次審查：先 sprintf 再換巨集。
		self::text_rule( $v, 'field_fallback', $v->text( 'field_fallback' ), false, true );
		self::context( $v );
	}

	/**
	 * JetEngine Dynamic Image。
	 *
	 * @param YSElementorDataSourceCheck $v 檢查器。
	 */
	private static function image( YSElementorDataSourceCheck $v ): void {
		$source = $v->text( 'dynamic_image_source', 'post_thumbnail' );
		if ( isset( self::DENIED_SOURCES[ $source ] ) ) {
			$v->add( 'dynamic_image_source', 'datasource_denied', '來源「' . $source . '」不開放（' . self::DENIED_SOURCES[ $source ] . '）。' );
		} elseif ( ! in_array( $source, self::IMAGE_SOURCES, true ) || ( 'get_image' === $source && ! $v->in_options( 'dynamic_image_source', $source ) ) ) {
			self::jet_field( $v, 'dynamic_image_source', $source, null );
		}
		self::choice( $v, 'dynamic_field_option', 'JetEngine 選項頁的媒體欄位', 'jet' );
		self::choice( $v, 'acf_field_key', 'ACF 圖片欄位', 'acf' );
		$custom = $v->text( 'dynamic_image_source_custom' );
		if ( '' !== $custom ) {
			self::meta_key( $v, 'dynamic_image_source_custom', $custom, [ 'post', 'term' ] );
		}
		self::link_source( $v, 'image_link_source', 'image_link_option', 'acf_link_field_key', 'image_link_source_custom' );
		self::context( $v );
	}

	/**
	 * JetEngine Dynamic Link。
	 *
	 * @param YSElementorDataSourceCheck $v 檢查器。
	 */
	private static function link( YSElementorDataSourceCheck $v ): void {
		self::link_source( $v, 'dynamic_link_source', 'dynamic_link_option', 'acf_field_key', 'dynamic_link_source_custom' );
		self::text_rule( $v, 'link_label', $v->text( 'link_label' ), true, false );
		self::text_rule( $v, 'query_args', $v->text( 'query_args' ), true, false );
		self::text_rule( $v, 'url_anchor', $v->text( 'url_anchor' ), true, false );
		self::entity_url( $v, 'added_to_store_url', $v->get( 'added_to_store_url' ) );
		self::context( $v );
	}

	/**
	 * 1.4.0 補審 C：JetEngine 先 html_entity_decode（ENT_QUOTES | ENT_HTML5）再 esc_url_raw 的網址設定（Dynamic Link 的 added_to_store_url：
	 * url-shemes-manager.php sanitize_attribute_url；Maps Listing 的標記圖片：render.php sanitize_marker_image_url）：
	 * 實體寫的方括號（&#x5B;、&lsqb;）解開後才出現在帳號密碼段或主機，esc_url_raw 不編碼，輸出後被當短代碼執行。
	 * 解開實體後的樣子跑一次短代碼檢查（含帳號密碼段與主機）；這兩個設定裡照字面寫的 &#x5B; 不算跳脫。
	 * 1.4.0 複審 C：沒有 scheme 的（相對網址）JetEngine 先補「/」再 esc_url_raw、清完再拿掉「/」；值本身是「/」開頭時補完變成「//」
	 * 開頭的協定相對網址，「//[…]@主機/」的帳號密碼段方括號 esc_url 不編碼。補「/」後的樣子與實際 esc_url_raw 清完的值也一起看。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param mixed                      $value 值（網址文字或媒體物件）。
	 */
	private static function entity_url( YSElementorDataSourceCheck $v, string $path, $value ): void {
		$url = is_array( $value ) ? ( $value['url'] ?? '' ) : $value;
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return;
		}
		$decoded = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$views   = [ $decoded ];
		if ( 1 !== preg_match( '/^[a-z][a-z0-9+.-]*:/i', $decoded ) ) {
			$clean   = (string) esc_url_raw( '/' . $decoded, wp_allowed_protocols() );
			$views[] = '/' . $decoded;
			$views[] = 0 === strpos( $clean, '/' ) ? (string) substr( $clean, 1 ) : $clean;
		}
		$found = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( array_values( array_unique( $views ) ), null, $path );
		if ( is_wp_error( $found ) ) {
			$v->add( $path, \YangSheep\MCP\Security\YSShortcodeGuard::CODE, '網址解開 HTML 實體後有會讀資料的短代碼，或帳號密碼段、主機有方括號（JetEngine 先解開實體再清理網址，&#x5B; 這類實體會變回 [；這個設定不能用實體跳脫）：' . mb_substr( $found->get_error_message(), 0, 300 ) );
		}
	}

	/**
	 * 連結來源（Dynamic Link、Dynamic Image 的連結）與它的選項頁、ACF、自填 meta 鍵。
	 *
	 * @param YSElementorDataSourceCheck $v      檢查器。
	 * @param string                     $key    來源設定。
	 * @param string                     $option 選項頁欄位設定。
	 * @param string                     $acf    ACF 欄位設定。
	 * @param string                     $custom 自填 meta 鍵設定。
	 */
	private static function link_source( YSElementorDataSourceCheck $v, string $key, string $option, string $acf, string $custom ): void {
		$source = $v->text( $key, '_permalink' );
		if ( isset( self::DENIED_SOURCES[ $source ] ) ) {
			$v->add( $key, 'datasource_denied', '連結來源「' . $source . '」不開放（' . self::DENIED_SOURCES[ $source ] . '）。' );
		} elseif ( ! in_array( $source, self::LINK_SOURCES, true ) || ( 0 !== strpos( $source, '_' ) && ! in_array( $source, [ 'options_page', 'acf_field_groups' ], true ) && ! $v->in_options( $key, $source ) ) ) {
			self::jet_field( $v, $key, $source, null );
		}
		self::choice( $v, $option, 'JetEngine 選項頁的欄位', 'jet' );
		self::choice( $v, $acf, 'ACF 欄位', 'acf' );
		$value = $v->text( $custom );
		if ( '' !== $value ) {
			self::meta_key( $v, $custom, $value, [ 'post', 'term' ] );
		}
	}

	/**
	 * JetEngine Dynamic Repeater。
	 *
	 * @param YSElementorDataSourceCheck $v 檢查器。
	 */
	private static function repeater( YSElementorDataSourceCheck $v ): void {
		$source = $v->text( 'dynamic_field_source' );
		if ( '' !== $source && ! in_array( $source, [ 'options_page', 'acf_field_groups' ], true ) ) {
			if ( isset( self::DENIED_SOURCES[ $source ] ) ) {
				$v->add( 'dynamic_field_source', 'datasource_denied', '來源「' . $source . '」不開放（' . self::DENIED_SOURCES[ $source ] . '）；可用：JetEngine 文章／分類的 repeater 欄位、options_page、acf_field_groups。' );
			} else {
				self::jet_field( $v, 'dynamic_field_source', $source, 'repeater' );
			}
		}
		self::choice( $v, 'dynamic_field_option', 'JetEngine 選項頁的 repeater 欄位', 'jet' );
		self::choice( $v, 'acf_field_key', 'ACF repeater 欄位', 'acf' );
		if ( '' !== $v->text( 'je_query_id' ) ) {
			$v->add( 'je_query_id', 'datasource_denied', 'Query Builder 查詢不開放（可以是使用者、留言或 SQL 查詢）。請拿掉這個設定或清空。' );
		}
		self::text_rule( $v, 'dynamic_field_format', $v->text( 'dynamic_field_format' ), true, true, true ); // 1.4.0 第三次審查：先 sprintf 再換巨集。
		foreach ( $v->items( 'nested_templates' ) as $i => $item ) {
			self::text_rule( $v, "nested_templates[{$i}].template", YSElementorDataSourceCheck::str( $item['template'] ?? '' ), true, true );
		}
		self::context( $v );
	}

	/**
	 * Listing Grid（含 Calendar、Maps Listing）。
	 *
	 * @param YSElementorDataSourceCheck $v 檢查器。
	 */
	private static function grid( YSElementorDataSourceCheck $v ): void {
		$listing = $v->text( 'lisitng_id' );
		if ( '' !== $listing ) {
			self::listing( $v, $listing );
		}
		self::injections( $v );
		self::statuses( $v, 'post_status', $v->get( 'post_status' ) );
		foreach ( YSElementorDataSourceCheck::strs( $v->get( 'custom_post_types' ) ) as $type ) {
			$bad = self::post_type_problem( $type );
			if ( null !== $bad ) {
				$v->add( 'custom_post_types', $bad[0], $bad[1] );
			}
		}
		foreach ( YSElementorDataSourceCheck::strs( $v->get( 'custom_query_id' ) ) as $query ) {
			self::query( $v, 'custom_query_id', $query );
		}
		foreach ( $v->items( 'posts_query' ) as $i => $item ) {
			$at = "posts_query[{$i}]";
			self::statuses( $v, $at . '.posts_status', $item['posts_status'] ?? '' );
			foreach ( [ 'meta_key', 'meta_query_key', 'tax_query_taxonomy_meta', 'tax_query_terms_meta' ] as $key ) {
				$value = YSElementorDataSourceCheck::str( $item[ $key ] ?? '' );
				if ( '' !== $value ) {
					self::meta_key( $v, $at . '.' . $key, $value, [ 'post' ] );
				}
			}
			if ( '' !== YSElementorDataSourceCheck::str( $item['meta_query_request_val'] ?? '' ) ) {
				$v->add( $at . '.meta_query_request_val', 'datasource_denied', '用網址參數當查詢值不開放。請拿掉這個設定或清空。' );
			}
			foreach ( [ 'meta_query_val', 'tax_query_terms', 'posts_in', 'posts_not_in', 'posts_parent', 'posts_author_id', 'search_query', 'date_query_after', 'date_query_before' ] as $key ) {
				self::text_rule( $v, $at . '.' . $key, YSElementorDataSourceCheck::str( $item[ $key ] ?? '' ), true, false );
			}
		}
		foreach ( [ 'terms_object_ids', 'terms_include', 'terms_exclude', 'terms_parent', 'terms_child_of' ] as $key ) {
			self::text_rule( $v, $key, $v->text( $key ), true, false );
		}
		foreach ( $v->items( 'terms_meta_query' ) as $i => $item ) {
			$value = YSElementorDataSourceCheck::str( $item['meta_query_key'] ?? '' );
			if ( '' !== $value ) {
				self::meta_key( $v, "terms_meta_query[{$i}].meta_query_key", $value, [ 'term' ] );
			}
			self::text_rule( $v, "terms_meta_query[{$i}].meta_query_val", YSElementorDataSourceCheck::str( $item['meta_query_val'] ?? '' ), true, false );
		}
		foreach ( [ 'users_role__in', 'users_role__not_in', 'users_include', 'users_exclude', 'users_search_query', 'users_search_columns', 'users_meta_query' ] as $key ) {
			if ( ! YSElementorDataSourceCheck::blank( $v->get( $key ) ) ) {
				$v->add( $key, 'datasource_denied', '使用者查詢不開放（會列出使用者資料）。請拿掉這個設定或清空。' );
			}
		}
		if ( ! YSElementorDataSourceCheck::blank( $v->get( 'jet_cct_query' ) ) ) {
			$v->add( 'jet_cct_query', 'datasource_denied', 'JetEngine CCT 查詢不開放（自訂資料表，不是文章或分類）。請拿掉這個設定或清空。' );
		}
		// 1.4.0 審查 E9：照原值比（不去空白、分大小寫）：JetEngine 拿原值判斷、呼叫（PHP 函式名稱不分大小寫，PHPINFO 一樣叫得到）。
		$hide = $v->get( 'hide_widget_if' );
		if ( null !== $hide && is_scalar( $hide ) && ! in_array( (string) $hide, self::HIDE_IF, true ) ) {
			$v->add( 'hide_widget_if', 'datasource_denied', '「' . mb_substr( (string) $hide, 0, 60 ) . '」不開放：JetEngine 會把它當函式名稱直接呼叫。只收空白或 empty_query（查詢沒結果時隱藏；小寫、前後不能有空白）。' );
		}
		self::text_rule( $v, 'not_found_message', $v->text( 'not_found_message' ), false, true );
		foreach ( [ 'group_by_key', 'end_date_key' ] as $key ) {
			$value = $v->text( $key );
			if ( '' !== $value ) {
				self::meta_key( $v, $key, $value, [ 'post' ] );
			}
		}
		self::calendar_and_map( $v );
	}

	/**
	 * 1.4.0 審查 E2：Calendar、Multi-day Calendar、Maps Listing 自己會讀資料、跑巨集或短代碼、呼叫 callback 的設定
	 * （JetEngine calendar renders、maps-listings render.php；別的元件沒有這些鍵，空的不檢查）。
	 *
	 * @param YSElementorDataSourceCheck $v 檢查器。
	 */
	private static function calendar_and_map( YSElementorDataSourceCheck $v ): void {
		// Calendar：年份選單的起訖年跑巨集。
		foreach ( [ 'start_year_select', 'end_year_select' ] as $key ) {
			self::text_rule( $v, $key, $v->text( $key ), true, false );
		}
		// Multi-day Calendar：事件內容（wp_kses_post 後跑巨集、把 [jet-engine 換回 [jet_engine、拿掉反斜線再跑短代碼）、動態顏色（同）。
		foreach ( [ 'event_content', 'dynamic_badge_color', 'dynamic_badge_bg_color', 'dynamic_badge_border_color', 'dynamic_badge_dot_color' ] as $key ) {
			self::text_rule( $v, $key, $v->text( $key ), true, true );
		}
		// Maps Listing：地址欄位（每個 + 分開的欄位讀 meta、地理編碼後把位置放在地圖上）。
		foreach ( [ 'address_field', 'lat_lng_address_field' ] as $key ) {
			foreach ( array_filter( array_map( 'trim', explode( '+', $v->text( $key ) ) ) ) as $field ) {
				self::address_field( $v, $key, $field );
			}
		}
		self::text_rule( $v, 'custom_center', $v->text( 'custom_center' ), true, false );
		// 標記圖片（dynamic_image：讀 meta 當圖片）。
		$image = $v->text( 'marker_image_field' );
		if ( '' !== $image ) {
			self::jet_field( $v, 'marker_image_field', $image, null );
		}
		$custom = $v->text( 'marker_image_field_custom' );
		if ( '' !== $custom ) {
			self::meta_key( $v, 'marker_image_field_custom', $custom, [ 'post', 'term' ] );
		}
		// 動態圖示顏色（拿掉反斜線後跑短代碼與巨集）。
		self::text_rule( $v, 'marker_icon_color_dynamic', $v->text( 'marker_icon_color_dynamic' ), true, true );
		// 標記文字：來源、meta 欄位、callback、自訂輸出（跑短代碼）。
		$label = $v->text( 'marker_label_type' );
		if ( '' !== $label && ! in_array( $label, self::MARKER_LABEL_TYPES, true ) ) {
			$v->add( 'marker_label_type', 'datasource_denied', '標記文字來源「' . $label . '」不開放；只收 ' . implode( '、', self::MARKER_LABEL_TYPES ) . '（其他類型由外掛加，例如 CCT 欄位）。' );
		}
		$field = $v->text( 'marker_label_field' );
		if ( '' !== $field ) {
			self::jet_field( $v, 'marker_label_field', $field, null );
		}
		$custom = $v->text( 'marker_label_field_custom' );
		if ( '' !== $custom ) {
			self::meta_key( $v, 'marker_label_field_custom', $custom, [ 'post', 'term' ] );
		}
		self::callback( $v, 'marker_label_format_cb', $v->text( 'marker_label_format_cb' ) );
		self::user_data( $v, 'user_data_to_get', $v->get( 'user_data_to_get' ) );
		self::text_rule( $v, 'marker_label_custom_output', $v->text( 'marker_label_custom_output' ), false, true, true ); // 自訂輸出是 printf 格式（%s＝欄位值）。
		// 條件標記：每列讀一個 meta 跟值比（值跑巨集與短代碼）、分類、動態顏色。
		foreach ( $v->items( 'multiple_markers' ) as $i => $item ) {
			$at    = "multiple_markers[{$i}]";
			$apply = YSElementorDataSourceCheck::str( $item['apply_type'] ?? '' );
			if ( '' !== $apply && ! in_array( $apply, self::MARKER_APPLY_TYPES, true ) ) {
				$v->add( $at . '.apply_type', 'datasource_denied', '條件「' . $apply . '」不開放；只收 ' . implode( '、', self::MARKER_APPLY_TYPES ) . '。' );
			}
			$name = YSElementorDataSourceCheck::str( $item['field_name'] ?? '' );
			if ( '' !== $name ) {
				self::jet_field( $v, $at . '.field_name', $name, null );
			}
			$name = YSElementorDataSourceCheck::str( $item['field_name_custom'] ?? '' );
			if ( '' !== $name ) {
				self::meta_key( $v, $at . '.field_name_custom', $name, [ 'post', 'term' ] );
			}
			self::text_rule( $v, $at . '.field_value', YSElementorDataSourceCheck::str( $item['field_value'] ?? '' ), true, true );
			self::taxonomy( $v, $at . '.tax_name', YSElementorDataSourceCheck::str( $item['tax_name'] ?? '' ) );
			self::text_rule( $v, $at . '.marker_icon_color_dynamic', YSElementorDataSourceCheck::str( $item['marker_icon_color_dynamic'] ?? '' ), true, true );
			self::entity_url( $v, $at . '.marker_image', $item['marker_image'] ?? null );
		}
		// 1.4.0 補審 C：標記圖片網址（解開實體後再清理）。
		foreach ( self::MEDIA_KEYS as $key ) {
			self::entity_url( $v, $key, $v->get( $key ) );
		}
		// 1.4.0 複審 C：地圖叢集的自訂圖片（render.php 一樣經 sanitize_marker_image_url）。
		foreach ( $v->items( 'marker_cluster_images' ) as $i => $item ) {
			self::entity_url( $v, "marker_cluster_images[{$i}].cluster_image", $item['cluster_image'] ?? null );
		}
	}

	/**
	 * Maps Listing 的地址欄位：JetEngine 文章類型或分類的 meta box 欄位，或站上有的 meta 鍵（不是私有鍵、不像秘密）。
	 * 名稱像個資（address）照收：值不印在頁面上，只拿去地理編碼、在地圖上標出已經檢查過的公開文章的位置。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param string                     $field 欄位。
	 */
	private static function address_field( YSElementorDataSourceCheck $v, string $path, string $field ): void {
		if ( isset( YSElementorDynamicFields::jet_fields()[ $field ] ) ) {
			if ( \YangSheep\MCP\Security\YSSecretMasker::is_secret_name( $field ) ) {
				$v->add( $path, 'datasource_field_denied', '「' . $field . '」看起來是秘密，不開放。' );
			}
			return;
		}
		$ok = YSElementorDynamicFields::meta_key_in( [ 'post', 'term' ], $field, '地址欄位', true );
		if ( is_wp_error( $ok ) ) {
			self::add_error( $v, $path, $ok );
		}
	}

	/**
	 * 「要讀的使用者資料」（jet_engine_get_user_data_by_id 這個 callback 的參數；那個 callback 不開放）：空白或 JetEngine 的預設值
	 * display_name 照收（編輯器存檔會帶預設值，而且只有那個 callback 會用到），其他值拒收。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param mixed                      $value 值。
	 */
	private static function user_data( YSElementorDataSourceCheck $v, string $path, $value ): void {
		if ( ! YSElementorDataSourceCheck::blank( $value ) && 'display_name' !== $value ) {
			$v->add( $path, 'datasource_denied', '「要讀的使用者資料」不開放改（只給 jet_engine_get_user_data_by_id 用，那個 callback 會讀使用者資料，不開放）。請拿掉這個設定、清空，或用預設值 display_name。' );
		}
	}

	/* ───────────── 規則 ───────────── */

	/**
	 * 物件欄位：文章、分類欄位，或元件選單裡的 WooCommerce 商品讀值方法。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param string                     $value 值。
	 */
	private static function object_prop( YSElementorDataSourceCheck $v, string $path, string $value ): void {
		if ( self::object_prop_ok( $value, $v->in_options( 'dynamic_field_post_object', $value ) ) ) {
			return;
		}
		$v->add( $path, 'datasource_denied', '物件欄位「' . $value . '」不開放；只收文章與分類欄位（' . implode( '、', self::OBJECT_PROPS ) . '）與 WooCommerce 商品的讀值方法（元件選單裡 get_ 開頭的）。使用者與留言的欄位是個資；JetEngine 找不到同名屬性時會直接呼叫物件上同名的方法，所以不能自填任意名稱。' );
	}

	/**
	 * JetEngine meta box 欄位：文章類型或分類的、在元件選單裡；type 指定時欄位類型要對。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param string                     $value 值。
	 * @param string|null                $type  要的欄位類型（null＝不限）。
	 */
	private static function jet_field( YSElementorDataSourceCheck $v, string $path, string $value, ?string $type ): void {
		$fields = YSElementorDynamicFields::jet_fields();
		if ( ! isset( $fields[ $value ] ) ) {
			$v->add( $path, 'datasource_field_not_found', 'JetEngine 的文章類型與分類 meta box 沒有欄位「' . $value . '」，也不是開放的來源（使用者 meta box 的欄位是個資，不開放）。' );
			return;
		}
		if ( YSElementorDynamicFields::secret_or_pii( $value ) ) {
			$v->add( $path, 'datasource_field_denied', '「' . $value . '」看起來是秘密或個資，不開放顯示在頁面上。' );
			return;
		}
		if ( null !== $type && $type !== $fields[ $value ]['type'] ) {
			$v->add( $path, 'datasource_invalid', '欄位「' . $value . '」是 ' . $fields[ $value ]['type'] . '，這裡要 ' . $type . ' 欄位。' );
			return;
		}
		if ( $v->has_options( $path ) && ! $v->in_options( $path, $value ) ) {
			$v->add( $path, 'datasource_invalid', '欄位「' . $value . '」的類型不能用在這裡（例：圖片只收媒體欄位）。' );
		}
	}

	/**
	 * 自填的 meta 鍵（跟動態標籤同一套：不是私有鍵、不像秘密或個資、站上真的有）。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param string                     $value 值。
	 * @param string[]                   $types post、term。
	 */
	private static function meta_key( YSElementorDataSourceCheck $v, string $path, string $value, array $types ): void {
		$ok = YSElementorDynamicFields::meta_key_in( $types, $value, 'meta 鍵' );
		if ( is_wp_error( $ok ) ) {
			self::add_error( $v, $path, $ok );
		}
	}

	/**
	 * 目前 repeater 項目的子欄位名稱：格式、不像秘密或個資、站上開放的 repeater 真的有這個子欄位（YSElementorRepeaterFields，跟標籤同一套）。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param string                     $value 值。
	 */
	private static function sub_field( YSElementorDataSourceCheck $v, string $path, string $value ): void {
		$ok = YSElementorRepeaterFields::sub( $value, null );
		if ( is_wp_error( $ok ) ) {
			self::add_error( $v, $path, $ok );
		}
	}

	/**
	 * 選單（選項頁欄位、ACF 欄位）：名稱不像秘密或個資、值要在元件自己的選單裡，
	 * 而且跟動態標籤同一套權限：JetEngine 選項頁要有它的能力；ACF 欄位不能在使用者群組、ACF 選項頁要有它的能力（YSElementorFieldAccess）。
	 *
	 * @param YSElementorDataSourceCheck $v    檢查器。
	 * @param string                     $key  設定。
	 * @param string                     $what 選單是什麼（訊息用）。
	 * @param string                     $kind jet（JetEngine 選項頁）或 acf。
	 */
	private static function choice( YSElementorDataSourceCheck $v, string $key, string $what, string $kind ): void {
		$value = $v->text( $key );
		if ( '' === $value ) {
			return;
		}
		$name = (string) preg_replace( '/^.*(?:::|:)/', '', $value );
		if ( YSElementorDynamicFields::secret_or_pii( $name ) ) {
			$v->add( $key, 'datasource_field_denied', '「' . $value . '」看起來是秘密或個資，不開放顯示在頁面上。' );
			return;
		}
		if ( ! $v->in_options( $key, $value ) ) {
			$v->add( $key, 'datasource_field_not_found', '「' . $value . '」不是站上的' . $what . '（要是元件選單裡的值；用 widget-schema 查）。' );
			return;
		}
		$ok = 'acf' === $kind ? YSElementorFieldAccess::acf( $value ) : YSElementorFieldAccess::jet_option( $value );
		if ( is_wp_error( $ok ) ) {
			self::add_error( $v, $key, $ok );
		}
	}

	/**
	 * filter callback：白名單。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param string                     $value 值。
	 */
	private static function callback( YSElementorDataSourceCheck $v, string $path, string $value ): void {
		if ( '' === $value || isset( self::CALLBACKS[ $value ] ) ) {
			return;
		}
		$v->add( $path, 'datasource_denied', 'callback「' . $value . '」不開放（' . ( self::DENIED_CALLBACKS[ $value ] ?? '不是開放的 JetEngine 內建轉換（外掛或主題加的自訂函式一律不開放）' ) . '）；可用：' . implode( '、', array_keys( self::CALLBACKS ) ) . '。' );
	}

	/**
	 * 目前物件的情境。
	 *
	 * @param YSElementorDataSourceCheck $v 檢查器。
	 */
	private static function context( YSElementorDataSourceCheck $v ): void {
		$value = $v->text( 'object_context' );
		if ( '' !== $value && ! in_array( $value, self::CONTEXTS, true ) ) {
			$v->add( 'object_context', 'datasource_denied', '情境「' . $value . '」不開放；只收 ' . implode( '、', self::CONTEXTS ) . '（目前登入者、被查看的使用者、文章作者這類情境會讀到使用者資料）。' );
		}
	}

	/**
	 * 分類法：站上有、而且是公開的。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param string                     $value 值。
	 */
	private static function taxonomy( YSElementorDataSourceCheck $v, string $path, string $value ): void {
		if ( '' === $value ) {
			return;
		}
		$bad = self::taxonomy_problem( $value );
		if ( null !== $bad ) {
			$v->add( $path, $bad[0], $bad[1] );
		}
	}

	/**
	 * 文章狀態：只收公開的。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param mixed                      $value 值（字串或陣列）。
	 */
	private static function statuses( YSElementorDataSourceCheck $v, string $path, $value ): void {
		$bad = array_diff( YSElementorDataSourceCheck::strs( $value ), self::STATUSES );
		if ( [] !== $bad ) {
			$v->add( $path, 'datasource_denied', '文章狀態「' . implode( '、', $bad ) . '」不開放（草稿、私密、any 會把不公開的文章列在頁面上）；只收 ' . implode( '、', self::STATUSES ) . '。' );
		}
	}

	/**
	 * listing 範本：JetEngine 的 listing（jet-engine 文章類型）、來源是文章或分類（query 的話查詢要合規），
	 * 而且列的文章類型、分類法要公開（跟 custom_post_types 同一套）；repeater 來源是選項頁的，綁定帳號要有選項頁的能力。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $value 範本 ID。
	 */
	private static function listing( YSElementorDataSourceCheck $v, string $value, string $path = 'lisitng_id' ): void {
		$post = ctype_digit( $value ) ? get_post( (int) $value ) : null;
		if ( ! $post instanceof \WP_Post || 'jet-engine' !== $post->post_type || in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) ) {
			$v->add( $path, 'datasource_not_found', '找不到 listing 範本 #' . $value . '（要是 JetEngine 的 listing，文章類型 jet-engine）。' );
			return;
		}
		// 1.4.0 審查 E4：JetEngine 輸出 listing 範本不看文章狀態；範本要已發布（沒有密碼），或綁定帳號能編輯它（草稿、私密範本的內容會出現在頁面上）。
		if ( ! ( 'publish' === $post->post_status && '' === (string) $post->post_password ) && ! current_user_can( 'edit_post', $post->ID ) ) {
			$v->add( $path, 'datasource_denied', 'listing 範本 #' . $post->ID . ' 不是公開的已發布範本（狀態 ' . $post->post_status . ( '' !== (string) $post->post_password ? '、有密碼' : '' ) . '），綁定帳號也不能編輯它：JetEngine 輸出範本不看狀態，範本內容會出現在頁面上。請用已發布的 listing 範本。' );
			return;
		}
		$page = get_post_meta( $post->ID, '_elementor_page_settings', true );
		$data = get_post_meta( $post->ID, '_listing_data', true );
		self::listing_source( $v, $path, 'listing 範本 #' . $post->ID . ' ', is_array( $page ) ? $page : [], is_array( $data ) ? $data : [] );
	}

	/**
	 * 1.4.0 第四次審查：JetEngine Listing Injections（listing-injections.php get_injected_item()）：
	 * - item：插入的 listing 範本 ID（set_listing 直接輸出，不看狀態）→ 跟 lisitng_id 同一套（公開或能編輯、來源合規）。
	 * - meta_key：「依項目 meta 值」條件讀目前項目的任意 meta（文章 get_meta、分類 get_term_meta）跟值比，插不插入就洩漏了值
	 *   → 跟查詢的 meta 鍵同一套（不是私有鍵、不像秘密或個資、站上有）。
	 * - meta_key_val：先 do_macros 再 do_shortcode → 巨集白名單、短代碼與拼接檢查。
	 * - static_item_context：靜態項目換成的物件（目前登入者、被查看的使用者…）→ 跟 object_context 同一套。
	 * - tax：分類法要公開。
	 *
	 * @param YSElementorDataSourceCheck $v 檢查器。
	 */
	private static function injections( YSElementorDataSourceCheck $v ): void {
		foreach ( $v->items( 'injection_items' ) as $i => $item ) {
			$at   = "injection_items[{$i}]";
			$tpl  = YSElementorDataSourceCheck::str( $item['item'] ?? '' );
			$key  = YSElementorDataSourceCheck::str( $item['meta_key'] ?? '' );
			$ctx  = YSElementorDataSourceCheck::str( $item['static_item_context'] ?? '' );
			$tax  = YSElementorDataSourceCheck::str( $item['tax'] ?? '' );
			if ( '' !== $tpl ) {
				self::listing( $v, $tpl, $at . '.item' );
			}
			if ( '' !== $key ) {
				self::meta_key( $v, $at . '.meta_key', $key, [ 'post', 'term' ] );
			}
			self::text_rule( $v, $at . '.meta_key_val', YSElementorDataSourceCheck::str( $item['meta_key_val'] ?? '' ), true, true );
			if ( '' !== $ctx && ! in_array( $ctx, self::CONTEXTS, true ) ) {
				$v->add( $at . '.static_item_context', 'datasource_denied', '靜態項目的情境「' . $ctx . '」不開放；只收 ' . implode( '、', self::CONTEXTS ) . '（目前登入者、被查看的使用者、文章作者這類情境會讀到使用者資料）。' );
			}
			self::taxonomy( $v, $at . '.tax', $tax );
		}
	}

	/**
	 * listing 範本的來源設定（Listing Grid 的 lisitng_id、listing 範本頁面設定共用）：來源是文章或分類（query 的話查詢要合規），
	 * 列的文章類型、分類法要公開；repeater 來源的欄位不像秘密或個資、選項頁的要有選項頁的能力。
	 *
	 * @param YSElementorDataSourceCheck $v    檢查器。
	 * @param string                     $path 錯誤掛在哪個設定。
	 * @param string                     $at   訊息開頭。
	 * @param array<string, mixed>       $page 範本的頁面設定（_elementor_page_settings）。
	 * @param array<string, mixed>       $data 範本的 _listing_data（頁面設定沒有時用它）。
	 */
	private static function listing_source( YSElementorDataSourceCheck $v, string $path, string $at, array $page, array $data ): void {
		$pick   = static fn( string $a, string $b ): string => '' !== YSElementorDataSourceCheck::str( $page[ $a ] ?? '' ) ? YSElementorDataSourceCheck::str( $page[ $a ] ) : YSElementorDataSourceCheck::str( $data[ $b ] ?? '' );
		$source = $pick( 'listing_source', 'source' );
		$source = '' !== $source ? $source : 'posts';
		if ( ! in_array( $source, self::LISTING_SOURCES, true ) ) {
			$v->add( $path, 'datasource_denied', $at . '的來源是「' . $source . '」，不開放（使用者、留言、CCT 這類來源會列出使用者資料或自訂資料表）；只收文章、分類的 listing。' );
			return;
		}
		if ( 'query' === $source ) {
			foreach ( self::query_problems( YSElementorDataSourceCheck::str( $page['_query_id'] ?? '' ) ) as $bad ) {
				$v->add( $path, $bad[0], $at . $bad[1] );
			}
			return;
		}
		if ( 'terms' === $source ) {
			$tax = $pick( 'listing_tax', 'tax' );
			$bad = '' !== $tax ? self::taxonomy_problem( $tax ) : null;
			if ( null !== $bad ) {
				$v->add( $path, $bad[0], $at . '列的' . $bad[1] );
			}
			return;
		}
		$type = $pick( 'listing_post_type', 'post_type' );
		$bad  = '' !== $type ? self::post_type_problem( $type ) : null;
		if ( null !== $bad ) {
			$v->add( $path, $bad[0], $at . '列的' . $bad[1] );
		}
		if ( 'repeater' === $source ) {
			$field = YSElementorDataSourceCheck::str( $page['repeater_field'] ?? '' ) . YSElementorDataSourceCheck::str( $page['repeater_option'] ?? '' );
			if ( YSElementorDynamicFields::secret_or_pii( (string) preg_replace( '/^.*::/', '', $field ) ) ) {
				$v->add( $path, 'datasource_field_denied', $at . '列的 repeater 欄位「' . $field . '」看起來是秘密或個資。' );
			}
			$option = YSElementorDataSourceCheck::str( $page['repeater_option'] ?? '' );
			if ( 'jet_engine_options' === YSElementorDataSourceCheck::str( $page['repeater_source'] ?? '' ) && '' !== $option ) {
				$ok = YSElementorFieldAccess::jet_option( $option );
				if ( is_wp_error( $ok ) ) {
					self::add_error( $v, $path, new \WP_Error( $ok->get_error_code(), $at . '列的選項頁 repeater：' . $ok->get_error_message() ) );
				}
			}
		}
	}

	/* ───────────── listing 範本的頁面設定（1.4.0 審查 E10） ───────────── */

	/** listing 範本頁面設定（_elementor_page_settings）裡決定列什麼資料的鍵。 */
	private const LISTING_SOURCE_KEYS = [ 'listing_source', 'listing_post_type', 'listing_tax', '_query_id', 'repeater_source', 'repeater_field', 'repeater_option' ];

	/**
	 * listing 範本頁面設定裡的「整個項目可點」連結（JetEngine frontend add_listing_link_to_content：自訂網址與錨點跑短代碼與巨集，
	 * query 參數跑巨集，連結來源可以是任意 meta、選項頁、物件欄位、ACF 欄位）。
	 */
	private const LISTING_LINK_KEYS = [
		'listing_link', 'listing_link_source', 'listing_link_object_prop', 'listing_link_option', 'acf_field_key', 'listing_link_custom_url',
		'listing_link_url_anchor', 'listing_link_add_query_args', 'listing_link_query_args', 'listing_link_prefix', 'listing_link_aria_label',
		'listing_link_rel_attr', 'listing_link_open_in_new',
	];

	/**
	 * Elementor 官方 update-page-settings 改 JetEngine listing 範本的頁面設定時的檢查（YSElementorListingSettings 呼叫）：
	 * 只看這次有改的鍵（跟資料庫裡的比），用合併後的設定判斷：來源鍵同 Listing Grid 的 lisitng_id 規則、連結鍵同 Dynamic Link 的規則；
	 * 這些鍵要是純量（頁面設定的 __dynamic__ 由 YSElementorListingSettings 另外擋）。回錯誤清單（{ id, path, code, message }），沒問題回空陣列。
	 *
	 * @param \WP_Post             $post     listing 範本。
	 * @param array<string, mixed> $settings 這次要寫的頁面設定（部分；Elementor 會合併進原本的）。
	 * @return array<int, array<string, mixed>>
	 */
	public static function listing_settings_errors( \WP_Post $post, array $settings ): array {
		$old     = get_post_meta( $post->ID, '_elementor_page_settings', true );
		$old     = is_array( $old ) ? $old : [];
		$changed = [];
		foreach ( $settings as $key => $value ) {
			if ( ! array_key_exists( $key, $old ) || $old[ $key ] !== $value ) {
				$changed[ (string) $key ] = true;
			}
		}
		$merged = array_merge( $old, $settings );
		$v      = new YSElementorDataSourceCheck( 'listing 範本 #' . $post->ID . ' 的頁面設定', $merged, '', [] );
		foreach ( array_merge( self::LISTING_SOURCE_KEYS, self::LISTING_LINK_KEYS ) as $key ) {
			if ( isset( $changed[ $key ] ) && null !== ( $merged[ $key ] ?? null ) ) {
				self::shape( $v, $key, $merged[ $key ], 's' );
			}
		}
		if ( [] !== array_intersect_key( $changed, array_flip( self::LISTING_SOURCE_KEYS ) ) ) {
			$data = get_post_meta( $post->ID, '_listing_data', true );
			self::listing_source( $v, 'listing_source', '這個 listing 範本', $merged, is_array( $data ) ? $data : [] );
		}
		if ( [] !== array_intersect_key( $changed, array_flip( self::LISTING_LINK_KEYS ) ) ) {
			self::listing_link( $v );
		}
		return array_slice( $v->errors(), 0, self::MAX_ERRORS );
	}

	/**
	 * listing 範本的連結設定（合併後的頁面設定）。
	 *
	 * @param YSElementorDataSourceCheck $v 檢查器。
	 */
	private static function listing_link( YSElementorDataSourceCheck $v ): void {
		$source = $v->text( 'listing_link_source', '_permalink' );
		if ( isset( self::DENIED_SOURCES[ $source ] ) ) {
			$v->add( 'listing_link_source', 'datasource_denied', '連結來源「' . $source . '」不開放（' . self::DENIED_SOURCES[ $source ] . '）。' );
		} elseif ( ! in_array( $source, self::LISTING_LINK_SOURCES, true ) ) {
			self::jet_field( $v, 'listing_link_source', $source, null );
		}
		$prop = $v->text( 'listing_link_object_prop' );
		if ( 'object_prop' === $source && '' !== $prop && ! self::object_prop_ok( $prop, false ) ) {
			$v->add( 'listing_link_object_prop', 'datasource_denied', '物件欄位「' . $prop . '」不開放；只收文章與分類欄位（' . implode( '、', self::OBJECT_PROPS ) . '）。' );
		}
		$option = $v->text( 'listing_link_option' );
		if ( 'options_page' === $source && '' !== $option ) {
			$ok = YSElementorDynamicFields::secret_or_pii( (string) preg_replace( '/^.*(?:::|:)/', '', $option ) )
				? new \WP_Error( 'dynamic_field_denied', '「' . $option . '」看起來是秘密或個資，不開放顯示在頁面上。' )
				: YSElementorFieldAccess::jet_option( $option );
			if ( is_wp_error( $ok ) ) {
				self::add_error( $v, 'listing_link_option', $ok );
			}
		}
		$acf = $v->text( 'acf_field_key' );
		if ( 'acf_field_groups' === $source && '' !== $acf ) {
			$ok = YSElementorFieldAccess::acf( $acf );
			if ( is_wp_error( $ok ) ) {
				self::add_error( $v, 'acf_field_key', $ok );
			}
		}
		self::text_rule( $v, 'listing_link_custom_url', $v->text( 'listing_link_custom_url' ), true, true );
		self::text_rule( $v, 'listing_link_url_anchor', $v->text( 'listing_link_url_anchor' ), true, true );
		self::text_rule( $v, 'listing_link_query_args', $v->text( 'listing_link_query_args' ), true, false );
	}

	/**
	 * Query Builder 查詢（query_problems 的結果加到檢查器）。
	 *
	 * @param YSElementorDataSourceCheck $v     檢查器。
	 * @param string                     $path  設定。
	 * @param string                     $value 查詢 ID。
	 */
	private static function query( YSElementorDataSourceCheck $v, string $path, string $value ): void {
		foreach ( self::query_problems( $value ) as $bad ) {
			$v->add( $path, $bad[0], $bad[1] );
		}
	}

	/**
	 * 會跑 JetEngine 巨集或短代碼的文字。
	 *
	 * @param YSElementorDataSourceCheck $v          檢查器。
	 * @param string                     $path       設定。
	 * @param string                     $text       文字。
	 * @param bool                       $macros     會跑巨集。
	 * @param bool                       $shortcodes 會跑短代碼。
	 */
	private static function text_rule( YSElementorDataSourceCheck $v, string $path, string $text, bool $macros, bool $shortcodes, bool $sprintf = false ): void {
		if ( '' === $text ) {
			return;
		}
		// 1.4.0 審查 E2：JetEngine 有些地方先拿掉反斜線（地圖的動態顏色、找不到時的訊息）、或把 [jet-engine 換回 [jet_engine
		// （Multi-day Calendar）再執行；換回來之後的樣子也要看。
		// 1.4.0 複審 B：Multi-day Calendar 的事件內容先過 wp_kses_post 再換巨集、執行短代碼；過濾後的樣子也要看。
		$texts = self::decoded_variants( $text );
		if ( $sprintf ) {
			// 1.4.0 第四次審查 B：sprintf 的其他轉換（%'[11s 用 [ 補齊寬度、%c 把數字變成字元…）可以產生 [ 與名稱，只收 %%、%s、%n$s。
			// 1.4.0 第五次審查 F2：原文直接寫的巨集（%title%）也不收，巨集要寫 %%title%%。
			$bad = self::sprintf_problem( $text );
			if ( null !== $bad ) {
				$v->add( $path, 'datasource_denied', '這是 sprintf 格式（先 sprintf 再換巨集），% 只收 %s、%1$s（%n$s）、%%（照字面的 %）；「' . $bad . '」不開放：sprintf 會把它當轉換（例如 %current_id% 的 %c 會把數字變成任意字元、%\'[11s 會用 [ 補齊寬度），可以拼出短代碼。要用巨集請寫成 %%title%%（sprintf 換成 %title% 再換巨集）。' );
			}
			// 1.4.0 第三次審查：欄位格式先 sprintf（%% 變 %）再換巨集：「%%title%%」換完就是 %title%。
			foreach ( $texts as $one ) {
				$texts[] = str_replace( '%%', '%', $one );
			}
			$texts = array_values( array_unique( $texts ) );
		}
		if ( $shortcodes ) {
			$hit = null;
			foreach ( $texts as $one ) {
				$tag = self::shortcode_in( $one );
				if ( null !== $tag ) {
					$hit = '有短代碼 [' . $tag . ']：這段文字會被執行短代碼，不開放。';
					break;
				}
			}
			$spliced = null === $hit ? self::spliced_shortcode( $text, $texts, $sprintf ) : null;
			if ( null !== $spliced ) {
				$hit = '短代碼名稱可以拼出來（' . $spliced . '）：這段文字會先拿掉 HTML 標籤與反斜線、把巨集（與欄位值 %s）換成值，再執行短代碼，'
					. '名稱夾了標籤、%、反斜線，或巨集的值可以補上 [ 與名稱的一部分，就可能拼成會讀資料的短代碼，不開放。'
					. '要照字面顯示 [ 請寫成 &#x5B;，或在 [ 後面空一格；巨集與緊接的文字之間請空一格。';
			}
			if ( null !== $hit ) {
				$v->add( $path, 'datasource_denied', $hit );
			}
		}
		if ( ! $macros || false === strpos( $text, '%' ) ) {
			return;
		}
		$names = self::macro_names();
		if ( [] === $names ) {
			return;
		}
		$seen = [];
		foreach ( $texts as $one ) {
			foreach ( self::macro_uses( $one ) as $use ) {
				[ $name, $config ] = $use;
				if ( ! isset( $names[ $name ] ) ) {
					continue; // 不是 JetEngine 巨集（例 %s），照字面。
				}
				$msg = ! isset( self::MACROS[ $name ] )
					? 'JetEngine 巨集 %' . $name . '% 不開放（會讀使用者資料、任意 meta 或 option、網址參數，或執行短代碼）；可用：' . implode( '、', array_map( static fn( string $n ): string => '%' . $n . '%', array_keys( self::MACROS ) ) ) . '。'
					: ( '' !== $config ? 'JetEngine 巨集 %' . $name . '% 後面的 {…} 設定不開放（可以把情境換成目前登入者、加 filter）。' : '' );
				if ( '' !== $msg && ! isset( $seen[ $msg ] ) ) {
					$seen[ $msg ] = true;
					$v->add( $path, 'datasource_denied', $msg );
				}
			}
		}
	}

	/**
	 * 文字照 JetEngine 執行前的轉換換回來的幾種樣子（原文、拿掉反斜線、[jet-engine 換回 [jet_engine、兩種都做）。
	 * $strip＝false 時不加 strip_tags 的樣子（JetEngine 這些欄位實際只過 wp_kses_post；巨集相鄰的判斷用，免得 <br> 被當成不存在）。
	 * 1.4.0 複審 B：每一種再加 wp_kses_post 後（Multi-day Calendar 的事件內容）與 strip_tags 後的樣子：
	 * 「[jet<x></x>_engine …]」「<x>[</x>jet_engine …]」「%current_user<x></x>_meta%」過濾完才是短代碼或巨集。
	 * 1.4.0 第三次審查：do_shortcode 結尾把 &#91;／&#93; 換回 [／]（頁面輸出再跑一次短代碼就執行），換回來的樣子也看。
	 *
	 * @param string $text 文字。
	 * @return string[]
	 */
	private static function decoded_variants( string $text, bool $strip = true ): array {
		$out = [];
		foreach ( array_unique( [ $text, \YangSheep\MCP\Security\YSShortcodeGuard::unescape_brackets( $text ) ] ) as $source ) {
			$engine = str_replace( [ '[jet-engine', '[/jet-engine]' ], [ '[jet_engine', '[/jet_engine]' ], $source );
			$base   = array_values( array_unique( [ $source, stripslashes( $source ), $engine, stripslashes( $engine ) ] ) );
			foreach ( $base as $one ) {
				$out[] = $one;
				if ( 1 === preg_match( '/[<\x00-\x08\x0B\x0C\x0E-\x1F]/', $one ) ) {
					$kses  = (string) wp_kses_post( $one );
					$out[] = $kses;
					$out[] = \YangSheep\MCP\Security\YSShortcodeGuard::unescape_brackets( $kses );
					if ( $strip ) {
						$out[] = strip_tags( $one ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- 要的是單純拿掉標籤（不 trim、不拿掉 script 內容）。
					}
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * 1.4.0 複審 B：會跑短代碼的文字裡，拼得出短代碼名稱的寫法（給訊息用的片段；沒有回 null）。
	 * - 原文（含拿掉反斜線、[jet-engine 換回的樣子）[ 後面的名稱區段（到空白、[、] 為止）夾了 <、%、反斜線或控制字元：
	 *   JetEngine 先 wp_kses_post（拿掉標籤、控制字元）、換巨集、拿掉反斜線再 do_shortcode，
	 *   「[jet<x></x>_engine …]」「[jet%title% …]」「[%s …]」都拼得成短代碼（名稱看巨集的值或欄位值）。
	 * - 1.4.0 第三次審查（取代複審 B 的前綴規則）：照欄位的處理順序正規化（有 sprintf 的先 %% 變 %、%s／%1$s 當萬用字元），
	 *   再把每個 JetEngine 巨集換成萬用字元 W（W 可以是任何字串，含 [）；「[」＋被拒的短代碼名稱 N 拼得出來就拒收
	 *   （見 can_splice()；至少要有一個字來自欄位裡的文字，整段都由一個 W 產生的是站上資料本身的問題，見指引的已知限制）。
	 *   例：「%%title%%jet_engine component=option …]%s」（sprintf 後 %title% 補上 [）、「%title%ngine …]」配標題「[jet_e」。
	 *   誤擋可以接受（例「%title%e」：標題「[jet_engin」接上 e）。
	 * - 1.4.0 第四次審查 A：兩個萬用字元緊接（中間沒有字或只有空白，例「%%title%%%%title%%%s」「%title% %current_id%」）直接拒收：
	 *   兩份站上資料（或巨集與欄位值）可以一份給「x [」、一份給「jet_engine component=…]」，接起來就是短代碼，字面裡看不到。
	 *   只有一個萬用字元的（「%s」「%title%」，JetEngine 的預設值）照收：整段都是同一份站上資料，屬於指引的已知限制。
	 *   這條看 wp_kses_post 後的樣子，不看 strip_tags 的（JetEngine 不會把 <br> 拿掉）。
	 *
	 * @param string   $text    原文。
	 * @param string[] $texts   decoded_variants() 的結果（有 sprintf 的含 %% 換成 % 的樣子）。
	 * @param bool     $sprintf 這個欄位會先 sprintf（%s 換成欄位值）。
	 */
	private static function spliced_shortcode( string $text, array $texts, bool $sprintf ): ?string {
		foreach ( $texts as $one ) {
			if ( false !== strpos( $one, '[' ) && 1 === preg_match( '/\[([^\s\[\]]*[<%\\\\\x00-\x08\x0B\x0C\x0E-\x1F][^\s\[\]]*)/', $one, $m ) ) {
				return '[' . mb_substr( $m[1], 0, 60 );
			}
		}
		if ( false === strpos( $text, '%' ) ) {
			return null;
		}
		$wild   = "\x01";
		$macros = self::macro_names();
		$denied = array_map( 'strval', array_keys( \YangSheep\MCP\Security\YSShortcodeGuard::denied() ) );
		$plain  = array_flip( self::decoded_variants( $text, false ) );
		foreach ( $texts as $one ) {
			$adjacent = isset( $plain[ $one ] );
			if ( $sprintf ) {
				// sprintf：%% 變 %、%s／%n$s 換成欄位值（萬用）；照字串由左到右一次換，跟 sprintf 一樣。
				$one = (string) preg_replace_callback( '/%%|%(?:[1-9]\d*\$)?s/', static fn( array $m ): string => '%%' === $m[0] ? '%' : $wild, $one );
			}
			// JetEngine do_macros 自己的正則；站上註冊的巨集才會被換掉（JetEngine 不在時全部當巨集）。
			$marked = preg_replace_callback(
				'/%([a-z_-]+)(\|(?:\[.*?\]|[a-zA-Z0-9_\-\,\.\+\:\/\s\(\)|\[\]\'\"=\{\}&\p{Sc}]+))?%(\{.*?\})?/u',
				static fn( array $m ): string => [] === $macros || isset( $macros[ $m[1] ] ) ? $wild : $m[0],
				$one
			);
			if ( ! is_string( $marked ) ) {
				return '文字不是有效的 UTF-8，判斷不了巨集換完的樣子';
			}
			if ( false === strpos( $marked, $wild ) ) {
				continue;
			}
			if ( $adjacent && 1 === preg_match( '/\x01\s*\x01/', $marked ) ) {
				return '兩個巨集（或巨集與欄位值 %s）緊接在一起、中間沒有字或只有空白：' . mb_substr( str_replace( $wild, '%…%', $marked ), 0, 60 )
					. '（兩份站上資料可以一份給「x [」、一份給「jet_engine component=…]」，接起來就是短代碼；中間請加別的字）';
			}
			$segs = (array) preg_split( '/\x01+/', $marked );
			foreach ( $denied as $name ) {
				if ( self::can_splice( '[' . $name, $segs ) ) {
					return '巨集或欄位值換完可以拼成 [' . $name . '：' . mb_substr( str_replace( $wild, '%…%', $marked ), 0, 60 );
				}
			}
		}
		return null;
	}

	/**
	 * 1.4.0 第四次審查 B：sprintf 欄位裡 %%、%s、%n$s 以外的 % 轉換（從那個 % 起的一小段；沒有回 null）。
	 * 1.4.0 第五次審查 F2：原文直接寫的巨集也不收：sprintf 先跑，「%current_id%」的「%c」是轉換（把數字變成字元），而且巨集的結尾 %
	 * 會變成下一個轉換的開頭（「%current_id%1$'[1.0s」的「%1$'[1.0s」用 [ 補寬度、精度 0 拿掉值，輸出單獨一個 [）。
	 * 巨集要寫成 %%title%%（sprintf 換成 %title% 再換巨集；換完的巨集照白名單另外檢查）。
	 *
	 * @param string $text 原文。
	 */
	private static function sprintf_problem( string $text ): ?string {
		if ( false === strpos( $text, '%' ) ) {
			return null;
		}
		foreach ( self::decoded_variants( $text, false ) as $one ) {
			for ( $i = strpos( $one, '%' ); false !== $i; $i = strpos( $one, '%', $i ) ) {
				if ( 1 === preg_match( '/\G(?:%%|%(?:[1-9]\d*\$)?s)/', $one, $m, 0, $i ) ) {
					$i += strlen( $m[0] );
					continue;
				}
				return mb_substr( (string) substr( $one, $i ), 0, 8 );
			}
		}
		return null;
	}

	/**
	 * 1.4.0 第三次審查：文字（被萬用字元 W 隔開的字面片段 segs；相鄰兩段之間至少一個 W）能不能產生含 target 的字串，
	 * 而且 target 至少有一個字來自字面。target 的每個字依序對上：字面片段裡連續的字，或 W 產生的任意字（含 [）；
	 * 從字面跳到下一段要經過 W（片段結尾後面才有 W）。
	 *
	 * @param string   $target 要找的字（「[」＋短代碼名稱）。
	 * @param string[] $segs   字面片段。
	 */
	private static function can_splice( string $target, array $segs ): bool {
		$n    = strlen( $target );
		$last = count( $segs ) - 1;
		$memo = [];
		$walk = static function ( int $i, int $p, int $k, bool $lit ) use ( &$walk, &$memo, $target, $segs, $n, $last ): bool {
			if ( $k === $n ) {
				return $lit;
			}
			$key = $i . ':' . $p . ':' . $k . ':' . ( $lit ? 1 : 0 );
			if ( isset( $memo[ $key ] ) ) {
				return false; // 走過了（走得通的話早就回 true）。
			}
			$memo[ $key ] = true;
			$seg          = (string) $segs[ $i ];
			if ( $p < strlen( $seg ) ) {
				return $seg[ $p ] === $target[ $k ] && $walk( $i, $p + 1, $k + 1, true );
			}
			if ( $i >= $last ) {
				return false; // 文字結束了，後面沒有 W。
			}
			// 片段結尾後面是 W：產生 target[k..k2)，再從下一段開頭接著對；或剩下的全部由 W 產生。
			for ( $k2 = $k; $k2 <= $n; $k2++ ) {
				if ( $k2 === $n ? $lit : $walk( $i + 1, 0, $k2, $lit ) ) {
					return true;
				}
			}
			return false;
		};
		for ( $i = 0; $i <= $last; $i++ ) {
			$seg = (string) $segs[ $i ];
			// target 從這一段的某個字開始。
			for ( $p = 0, $len = strlen( $seg ); $p < $len; $p++ ) {
				if ( $seg[ $p ] === $target[0] && $walk( $i, $p, 0, false ) ) {
					return true;
				}
			}
			// target 的前面一截（至少「[」）由這一段前面的 W 產生，接著從這一段開頭對。
			if ( $i > 0 ) {
				for ( $k0 = 1; $k0 < $n; $k0++ ) {
					if ( $walk( $i, 0, $k0, false ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * 文字裡每個可能的巨集（名稱、後面的 {…} 設定）。每個 % 都當開頭看一次（前瞻、可重疊）：欄位格式先把 %s 換成值再跑巨集，
	 * 「%s%current_user_id%」換完就是一個巨集。
	 * 1.4.0 審查 E5：除了簡化的寫法，也用 JetEngine do_macros 自己的正則（參數可以是 [ … ]、裡面可以有 %），
	 * 「%current_id|[x%y]%{"context":"current_user"}」這種把 {…} 設定藏在參數後面的寫法也找得到。
	 *
	 * @param string $text 文字。
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function macro_uses( string $text ): array {
		$patterns = [
			'/%(?=([a-z_-]+)(\|[^%]*)?%(\{[^}]*\})?)/u',
			'/%(?=([a-z_-]+)(\|(?:\[.*?\]|[a-zA-Z0-9_\-\,\.\+\:\/\s\(\)|\[\]\'\"=\{\}&\p{Sc}]+))?%(\{.*?\})?)/u',
		];
		$out = [];
		foreach ( $patterns as $pattern ) {
			if ( ! preg_match_all( $pattern, $text, $m, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $m as $one ) {
				$out[] = [ (string) $one[1], (string) ( $one[3] ?? '' ) ];
			}
		}
		return $out;
	}

	/**
	 * 文字裡第一個已註冊的短代碼名稱（沒有回 null）。
	 *
	 * @param string $text 文字。
	 */
	private static function shortcode_in( string $text ): ?string {
		global $shortcode_tags;
		if ( false === strpos( $text, '[' ) || empty( $shortcode_tags ) ) {
			return null;
		}
		return 1 === preg_match( '/' . get_shortcode_regex() . '/', $text, $m ) ? (string) $m[2] : null;
	}

	/**
	 * 站上註冊的 JetEngine 巨集名稱（名稱 => true）。
	 *
	 * @return array<string, bool>
	 */
	private static function macro_names(): array {
		if ( ! function_exists( 'jet_engine' ) ) {
			return [];
		}
		$listings = jet_engine()->listings ?? null;
		$macros   = is_object( $listings ) ? ( $listings->macros ?? null ) : null;
		if ( ! is_object( $macros ) || ! method_exists( $macros, 'get_all' ) ) {
			return [];
		}
		try {
			$all = (array) $macros->get_all();
		} catch ( \Throwable $e ) {
			return [];
		}
		return array_fill_keys( array_map( 'strval', array_keys( $all ) ), true );
	}

	/**
	 * 「值（說明）」串成一行。
	 *
	 * @param array<string, string> $list 值 => 說明。
	 */
	private static function describe( array $list ): string {
		$out = [];
		foreach ( $list as $value => $why ) {
			$out[] = $value . '（' . $why . '）';
		}
		return implode( '、', $out );
	}
}
