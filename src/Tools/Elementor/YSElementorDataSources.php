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

	/** Listing Grid 一族的資料來源設定。 */
	private const GRID_KEYS = [
		'lisitng_id', 'post_status', 'use_custom_post_types', 'custom_post_types', 'custom_query', 'custom_query_id', 'posts_query',
		'terms_object_ids', 'terms_include', 'terms_exclude', 'terms_parent', 'terms_child_of', 'terms_meta_query',
		'users_role__in', 'users_role__not_in', 'users_include', 'users_exclude', 'users_search_query', 'users_search_columns', 'users_meta_query',
		'jet_cct_query', 'hide_widget_if', 'not_found_message', 'group_by_key', 'end_date_key',
	];

	/** 其他元件的資料來源設定（簽名只看這些鍵；開關也算，打開會讓下層設定生效）。 */
	private const KEYS = [
		'jet-listing-dynamic-field'    => [ 'dynamic_field_source', 'dynamic_field_post_object', 'dynamic_field_post_meta', 'dynamic_field_post_meta_custom', 'dynamic_field_option', 'acf_field_key', 'dynamic_field_var_name', 'dynamic_field_filter', 'filter_callback', 'filter_callbacks', 'dynamic_field_custom', 'dynamic_field_format', 'field_fallback', 'object_context' ],
		'jet-listing-dynamic-image'    => [ 'dynamic_image_source', 'dynamic_field_option', 'acf_field_key', 'dynamic_image_source_custom', 'linked_image', 'image_link_source', 'image_link_option', 'acf_link_field_key', 'image_link_source_custom', 'object_context' ],
		'jet-listing-dynamic-link'     => [ 'dynamic_link_source', 'dynamic_link_option', 'acf_field_key', 'dynamic_link_source_custom', 'link_label', 'add_query_args', 'query_args', 'url_anchor', 'object_context' ],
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
		'filter_callbacks' => [ 'filter_callback' => 's' ],
		'meta_items'       => [ 'type' => 's' ],
		'nested_templates' => [ 'template' => 's' ],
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

	/** 「什麼時候隱藏元件」：空白或查詢沒結果。其他值 JetEngine 會當函式名稱直接呼叫。 */
	private const HIDE_IF = [ '', 'empty_query' ];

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
				self::shape( $v, $key, $value, in_array( $key, self::LIST_KEYS, true ) ? 'l' : 's' );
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
		$v->add( $path, 'datasource_invalid', '「' . $path . '」型別不對：' . ( 'l' === $shape ? '要是文字或文字陣列（最多 ' . self::MAX_LIST . ' 個）' : '要是文字、數字或開關值，不能是陣列或物件' ) . '（型別不對時 JetEngine 會照原值使用，檢查看不到）。' );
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
		foreach ( $v->items( 'filter_callbacks' ) as $i => $item ) {
			self::callback( $v, "filter_callbacks[{$i}].filter_callback", YSElementorDataSourceCheck::str( $item['filter_callback'] ?? '' ) );
		}
		self::text_rule( $v, 'dynamic_field_format', $v->text( 'dynamic_field_format' ), true, true );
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
		self::context( $v );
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
		self::text_rule( $v, 'dynamic_field_format', $v->text( 'dynamic_field_format' ), true, true );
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
		$hide = $v->text( 'hide_widget_if' );
		if ( ! in_array( $hide, self::HIDE_IF, true ) ) {
			$v->add( 'hide_widget_if', 'datasource_denied', '「' . $hide . '」不開放：JetEngine 會把它當函式名稱直接呼叫。只收空白或 empty_query（查詢沒結果時隱藏）。' );
		}
		self::text_rule( $v, 'not_found_message', $v->text( 'not_found_message' ), false, true );
		foreach ( [ 'group_by_key', 'end_date_key' ] as $key ) {
			$value = $v->text( $key );
			if ( '' !== $value ) {
				self::meta_key( $v, $key, $value, [ 'post' ] );
			}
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
	private static function listing( YSElementorDataSourceCheck $v, string $value ): void {
		$post = ctype_digit( $value ) ? get_post( (int) $value ) : null;
		if ( ! $post instanceof \WP_Post || 'jet-engine' !== $post->post_type || in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) ) {
			$v->add( 'lisitng_id', 'datasource_not_found', '找不到 listing 範本 #' . $value . '（要是 JetEngine 的 listing，文章類型 jet-engine）。' );
			return;
		}
		$page   = get_post_meta( $post->ID, '_elementor_page_settings', true );
		$page   = is_array( $page ) ? $page : [];
		$data   = get_post_meta( $post->ID, '_listing_data', true );
		$data   = is_array( $data ) ? $data : [];
		$pick   = static fn( string $a, string $b ): string => '' !== YSElementorDataSourceCheck::str( $page[ $a ] ?? '' ) ? YSElementorDataSourceCheck::str( $page[ $a ] ) : YSElementorDataSourceCheck::str( $data[ $b ] ?? '' );
		$source = $pick( 'listing_source', 'source' );
		$source = '' !== $source ? $source : 'posts';
		$at     = 'listing 範本 #' . $post->ID . ' ';
		if ( ! in_array( $source, self::LISTING_SOURCES, true ) ) {
			$v->add( 'lisitng_id', 'datasource_denied', $at . '的來源是「' . $source . '」，不開放（使用者、留言、CCT 這類來源會列出使用者資料或自訂資料表）；只收文章、分類的 listing。' );
			return;
		}
		if ( 'query' === $source ) {
			foreach ( self::query_problems( YSElementorDataSourceCheck::str( $page['_query_id'] ?? '' ) ) as $bad ) {
				$v->add( 'lisitng_id', $bad[0], $at . $bad[1] );
			}
			return;
		}
		if ( 'terms' === $source ) {
			$tax = $pick( 'listing_tax', 'tax' );
			$bad = '' !== $tax ? self::taxonomy_problem( $tax ) : null;
			if ( null !== $bad ) {
				$v->add( 'lisitng_id', $bad[0], $at . '列的' . $bad[1] );
			}
			return;
		}
		$type = $pick( 'listing_post_type', 'post_type' );
		$bad  = '' !== $type ? self::post_type_problem( $type ) : null;
		if ( null !== $bad ) {
			$v->add( 'lisitng_id', $bad[0], $at . '列的' . $bad[1] );
		}
		if ( 'repeater' === $source ) {
			$field = YSElementorDataSourceCheck::str( $page['repeater_field'] ?? '' ) . YSElementorDataSourceCheck::str( $page['repeater_option'] ?? '' );
			if ( YSElementorDynamicFields::secret_or_pii( (string) preg_replace( '/^.*::/', '', $field ) ) ) {
				$v->add( 'lisitng_id', 'datasource_field_denied', $at . '列的 repeater 欄位「' . $field . '」看起來是秘密或個資。' );
			}
			$option = YSElementorDataSourceCheck::str( $page['repeater_option'] ?? '' );
			if ( 'jet_engine_options' === YSElementorDataSourceCheck::str( $page['repeater_source'] ?? '' ) && '' !== $option ) {
				$ok = YSElementorFieldAccess::jet_option( $option );
				if ( is_wp_error( $ok ) ) {
					self::add_error( $v, 'lisitng_id', new \WP_Error( $ok->get_error_code(), $at . '列的選項頁 repeater：' . $ok->get_error_message() ) );
				}
			}
		}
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
	private static function text_rule( YSElementorDataSourceCheck $v, string $path, string $text, bool $macros, bool $shortcodes ): void {
		if ( '' === $text ) {
			return;
		}
		if ( $shortcodes ) {
			$tag = self::shortcode_in( $text );
			if ( null !== $tag ) {
				$v->add( $path, 'datasource_denied', '有短代碼 [' . $tag . ']：這段文字會被執行短代碼，不開放。' );
			}
		}
		if ( ! $macros || false === strpos( $text, '%' ) ) {
			return;
		}
		$names = self::macro_names();
		// 每個 % 都當開頭看一次（前瞻、可重疊）：欄位格式先把 %s 換成值再跑巨集，「%s%current_user_id%」換完就是一個巨集。
		if ( [] === $names || ! preg_match_all( '/%(?=([a-z_-]+)(\|[^%]*)?%(\{[^}]*\})?)/u', $text, $m, PREG_SET_ORDER ) ) {
			return;
		}
		foreach ( $m as $one ) {
			if ( ! isset( $names[ $one[1] ] ) ) {
				continue; // 不是 JetEngine 巨集（例 %s），照字面。
			}
			if ( ! isset( self::MACROS[ $one[1] ] ) ) {
				$v->add( $path, 'datasource_denied', 'JetEngine 巨集 %' . $one[1] . '% 不開放（會讀使用者資料、任意 meta 或 option、網址參數，或執行短代碼）；可用：' . implode( '、', array_map( static fn( string $n ): string => '%' . $n . '%', array_keys( self::MACROS ) ) ) . '。' );
			} elseif ( isset( $one[3] ) && '' !== $one[3] ) {
				$v->add( $path, 'datasource_denied', 'JetEngine 巨集後面的 {…} 設定不開放（可以把情境換成目前登入者、加 filter）。' );
			}
		}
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
