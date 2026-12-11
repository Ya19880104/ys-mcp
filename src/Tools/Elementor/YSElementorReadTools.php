<?php
/**
 * elementor 工具包：讀取（頁面樹、單一元素、元件清單、控制項定義、Kit）
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSElementorReadTools {

	/** 讀單一元素時要遮蔽的設定鍵（表單收件 Email、webhook、第三方整合金鑰）。 */
	private const MASK_KEY = '/(email|webhook|recaptcha|mailchimp|getresponse|activecampaign|convertkit|mailerlite|drip|discord|slack)/i';

	/** widget-schema 一次最多回的控制項數。 */
	private const MAX_CONTROLS = 400;

	/**
	 * 取整數參數並夾在範圍內。
	 *
	 * @param mixed  $input   輸入。
	 * @param string $key     鍵。
	 * @param int    $default 預設值。
	 * @param int    $min     最小。
	 * @param int    $max     最大。
	 */
	private static function int_in( $input, string $key, int $default, int $min, int $max ): int {
		$value = is_array( $input ) && isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? (int) $input[ $key ] : $default;
		return max( $min, min( $max, $value ) );
	}

	/**
	 * page-read。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function page_read( $input = null ) {
		$doc = YSElementorDocument::load( $input );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$post     = $doc['post'];
		$settings = get_post_meta( $post->ID, '_elementor_page_settings', true );
		$holder   = YSElementorDocument::locked_by( $post->ID );
		return [
			'post'               => [
				'id'           => (int) $post->ID,
				'title'        => get_the_title( $post ),
				'type'         => $post->post_type,
				'status'       => $post->post_status,
				'template'     => (string) get_post_meta( $post->ID, '_wp_page_template', true ),
				'modified_gmt' => $doc['modified'],
				'view_url'     => (string) get_permalink( $post->ID ),
			],
			'is_elementor'       => $doc['is_elementor'],
			'hash'               => $doc['hash'],
			'locked_by'          => $holder > 0 ? $holder : null,
			'element_count'      => YSElementorTree::count_nodes( $doc['tree'] ),
			'tree'               => YSElementorTree::summarize( $doc['tree'], self::int_in( $input, 'depth', 4, 1, 12 ), self::int_in( $input, 'max_text', 80, 10, 500 ) ),
			'page_settings_keys' => is_array( $settings ) ? array_keys( $settings ) : [],
			'lock'               => [
				'expected_hash'     => $doc['hash'],
				'expected_modified' => $doc['modified'],
			],
		];
	}

	/**
	 * 遮蔽元素設定裡的收件 Email、webhook 等。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 深度。
	 * @return mixed
	 */
	private static function mask_settings( $value, int $depth = 0 ) {
		if ( ! is_array( $value ) || $depth > 16 ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && 1 === preg_match( self::MASK_KEY, $key ) && is_string( $item ) && '' !== $item ) {
				$value[ $key ] = YSSecretMasker::mask_string( $item );
			} elseif ( is_array( $item ) ) {
				$value[ $key ] = self::mask_settings( $item, $depth + 1 );
			}
		}
		return $value;
	}

	/**
	 * element-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function element_get( $input = null ) {
		$doc = YSElementorDocument::load( $input );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		$path = YSElementorTree::resolve_one( $doc['tree'], is_array( $input ) && is_scalar( $input['element_id'] ?? null ) ? (string) $input['element_id'] : '' );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$node     = (array) YSElementorTree::node_at( $doc['tree'], $path );
		$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
		$globals  = isset( $settings['__globals__'] ) && is_array( $settings['__globals__'] ) ? $settings['__globals__'] : [];
		unset( $settings['__globals__'] );
		$children = [];
		foreach ( (array) ( $node['elements'] ?? [] ) as $child ) {
			if ( is_array( $child ) && isset( $child['id'] ) ) {
				$children[] = (string) $child['id'];
			}
		}
		$type = YSElementorRules::type_of( $node );
		$out  = [
			'post_id'     => (int) $doc['post']->ID,
			'id'          => (string) ( $node['id'] ?? '' ),
			'elType'      => (string) ( $node['elType'] ?? '' ),
			'is_atomic'   => YSElementorRules::is_atomic( $type ),
			'path'        => $path,
			'settings'    => self::mask_settings( $settings ),
			'__globals__' => $globals,
			// 1.4.0：綁的動態標籤（解析過；原始字串還在 settings.__dynamic__，page-write 原樣帶回就會保留）。
			'dynamic'     => (object) YSElementorDynamic::describe( $settings[ YSElementorDynamic::KEY ] ?? [] ),
			'children'    => $children,
			'hash'        => $doc['hash'],
			'modified_gmt' => $doc['modified'],
		];
		if ( isset( $node['widgetType'] ) ) {
			$out['widgetType'] = (string) $node['widgetType'];
		}
		if ( isset( $node['styles'] ) ) {
			$out['styles'] = $node['styles'];
		}
		return $out;
	}

	/**
	 * 類型的來源（core／pro／wordpress／third-party）。
	 *
	 * @param string $name 名稱。
	 * @param object $type 類型物件。
	 */
	private static function source( string $name, $type ): string {
		$class = get_class( $type );
		if ( 0 === strpos( $name, 'wp-widget-' ) ) {
			return 'wordpress';
		}
		if ( 0 === strpos( $class, 'ElementorPro\\' ) ) {
			return 'pro';
		}
		return 0 === strpos( $class, 'Elementor\\' ) ? 'core' : 'third-party';
	}

	/**
	 * widgets-list：元件與版面元素。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function widgets_list( $input = null ): array {
		[ $page, $per_page ] = YSElementorArgs::paging( $input );
		$search              = strtolower( YSElementorArgs::str( $input, 'search' ) );
		$category            = YSElementorArgs::str( $input, 'category' );
		$rows                = [];
		$plugin              = \Elementor\Plugin::$instance;
		foreach ( $plugin->elements_manager->get_element_types() as $name => $type ) {
			$rows[] = [ (string) $name, $type, 'element' ];
		}
		foreach ( $plugin->widgets_manager->get_widget_types() as $name => $type ) {
			$rows[] = [ (string) $name, $type, 'widget' ];
		}
		$items = [];
		foreach ( $rows as [ $name, $type, $kind ] ) {
			$title      = method_exists( $type, 'get_title' ) ? (string) $type->get_title() : $name;
			$categories = method_exists( $type, 'get_categories' ) ? array_values( array_map( 'strval', (array) $type->get_categories() ) ) : [];
			if ( '' !== $search && false === strpos( strtolower( $name . ' ' . $title ), $search ) ) {
				continue;
			}
			if ( '' !== $category && ! in_array( $category, $categories, true ) ) {
				continue;
			}
			$items[] = [
				'name'          => $name,
				'kind'          => $kind,
				'title'         => $title,
				'categories'    => $categories,
				'is_atomic'     => YSElementorRules::is_atomic( $type ),
				'is_nested'     => YSElementorRules::is_nested_widget( $type ),
				'source'        => self::source( $name, $type ),
			];
		}
		usort( $items, static fn( array $a, array $b ): int => [ $a['kind'], $a['name'] ] <=> [ $b['kind'], $b['name'] ] );
		return YSElementorArgs::page_out( array_slice( $items, ( $page - 1 ) * $per_page, $per_page ), count( $items ), $page, $per_page );
	}

	/**
	 * widget-schema：控制項定義（傳統元件）或屬性定義（Elementor 4 原子元件）。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function widget_schema( $input = null ) {
		$name = YSElementorArgs::str( $input, 'widget' );
		$type = '' !== $name ? ( YSElementorRules::widget_type( $name ) ?? YSElementorRules::element_type( $name ) ) : null;
		if ( ! $type ) {
			return new \WP_Error( 'unknown_widget_type', '這個網站沒有元件或元素「' . $name . '」；用 widgets-list 查。' );
		}
		$tab = YSElementorArgs::str( $input, 'tab', 'content' );
		$tab = in_array( $tab, [ 'content', 'style', 'advanced', 'all' ], true ) ? $tab : 'content';

		if ( YSElementorRules::is_atomic( $type ) ) {
			$props = [];
			foreach ( (array) $type::get_props_schema() as $key => $prop ) {
				$json          = $prop instanceof \JsonSerializable ? wp_json_encode( $prop ) : '';
				$props[ $key ] = $json ? json_decode( (string) $json, true ) : [ 'class' => get_class( $prop ) ];
			}
			return [
				'name'      => $name,
				'is_atomic' => true,
				'note'      => 'Elementor 4 原子元件：settings 每個值都要包成 {"$$type": …, "value": …}，型別看 props。樣式在 styles 與 classes，v0.1 不提供 element-set-style。',
				'props'     => $props,
			];
		}

		$partial = class_exists( '\Elementor\Core\Frontend\Performance' ) && \Elementor\Core\Frontend\Performance::should_optimize_controls();
		$out     = [];
		foreach ( YSElementorRules::controls( $type ) as $control_name => $control ) {
			$ctl_type = (string) ( $control['type'] ?? '' );
			if ( in_array( $ctl_type, YSElementorRules::UI_CONTROL_TYPES, true ) ) {
				continue;
			}
			$ctl_tab = (string) ( $control['tab'] ?? 'content' );
			if ( 'all' !== $tab && $ctl_tab !== $tab ) {
				continue;
			}
			$entry = [
				'name'  => (string) $control_name,
				'type'  => $ctl_type,
				'label' => wp_strip_all_tags( (string) ( $control['label'] ?? '' ) ),
				'tab'   => $ctl_tab,
			];
			if ( isset( $control['options'] ) && is_array( $control['options'] ) ) {
				$entry['options'] = array_slice( array_map( static fn( $o ) => is_array( $o ) ? wp_strip_all_tags( (string) ( $o['title'] ?? '' ) ) : wp_strip_all_tags( (string) $o ), $control['options'] ), 0, 50, true );
			}
			if ( array_key_exists( 'default', $control ) && '' !== $control['default'] && [] !== $control['default'] ) {
				$entry['default'] = $control['default'];
			}
			if ( isset( $control['global'] ) ) {
				$entry['kit_global'] = true; // 可以用 __globals__ 引用 Kit。
			}
			if ( isset( $control['responsive'] ) ) {
				$entry['responsive'] = true;
			}
			// 1.4.0：可以綁動態標籤（element-set-content 的 dynamic），接受的標籤分類；只標 set-content 收的內容控制項（YSElementorWriteTools::content_keys 的範圍）。
			$dynamic = 'content' === $ctl_tab && ! in_array( $ctl_type, [ 'color', 'font', 'popover_toggle' ], true ) ? YSElementorDynamic::control_categories( $control ) : [];
			if ( [] !== $dynamic ) {
				$entry['dynamic'] = $dynamic;
			}
			if ( isset( $control['groupType'] ) ) {
				$entry['group'] = [
					'type'   => (string) $control['groupType'],
					'prefix' => (string) ( $control['groupPrefix'] ?? '' ),
				];
			}
			if ( isset( $control['size_units'] ) && is_array( $control['size_units'] ) ) {
				$entry['size_units'] = array_values( $control['size_units'] );
			}
			if ( 'repeater' === $ctl_type && isset( $control['fields'] ) && is_array( $control['fields'] ) ) {
				$entry['fields'] = array_values(
					array_map(
						static fn( $f ): array => [
							'name' => (string) ( $f['name'] ?? '' ),
							'type' => (string) ( $f['type'] ?? '' ),
						],
						array_filter( $control['fields'], static fn( $f ): bool => is_array( $f ) && ! in_array( (string) ( $f['type'] ?? '' ), YSElementorRules::UI_CONTROL_TYPES, true ) )
					)
				);
			}
			$out[] = $entry;
			if ( count( $out ) >= self::MAX_CONTROLS ) {
				break;
			}
		}
		return [
			'name'             => $name,
			'is_atomic'        => false,
			'tab'              => $tab,
			'controls'         => $out,
			'truncated'        => count( $out ) >= self::MAX_CONTROLS,
			'controls_partial' => $partial,
		];
	}

	/** dynamic-tags-list：怎麼用（給 AI）。 */
	private const DYNAMIC_USAGE = '綁標籤用 element-set-content 的 dynamic：{ "控制項": { "tag": "標籤名稱", "settings": { … } } }（insert／page-write 在元素物件上放 dynamic 鍵），移除給 null。'
		. '控制項要支援動態（widget-schema 有 dynamic 的），標籤的 categories 要跟控制項的 dynamic 有交集。帶 tag 參數看一個標籤的設定與可選欄位。';

	/**
	 * dynamic-tags-list：站上可用的動態標籤；帶 tag 時回那個標籤的設定欄位與可選的欄位值。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function dynamic_tags_list( $input = null ) {
		$tags = YSElementorDynamic::tags();
		$name = YSElementorArgs::str( $input, 'tag' );
		if ( '' !== $name ) {
			return self::dynamic_tag_detail( $name, $tags[ $name ] ?? null );
		}
		[ $page, $per_page ] = YSElementorArgs::paging( $input );
		$search              = strtolower( YSElementorArgs::str( $input, 'search' ) );
		$group               = YSElementorArgs::str( $input, 'group' );
		$with_denied         = YSElementorArgs::bool( $input, 'include_denied' );
		$titles              = YSElementorDynamic::group_titles();
		$items               = [];
		$denied              = [];
		$groups              = [];
		foreach ( $tags as $tag_name => $tag ) {
			$g   = YSElementorDynamic::group_of( $tag );
			$why = YSElementorDynamic::tag_denied_reason( (string) $tag_name, $tag );
			if ( ! isset( $groups[ $g ] ) ) {
				$groups[ $g ] = [
					'name'    => $g,
					'title'   => $titles[ $g ] ?? $g,
					'allowed' => in_array( $g, YSElementorDynamic::ALLOWED_GROUPS, true ),
					'tags'    => 0,
				];
			}
			++$groups[ $g ]['tags'];
			if ( '' !== $why ) {
				$denied[] = [
					'name'   => $tag_name,
					'group'  => $g,
					'reason' => $why,
				];
				if ( ! $with_denied ) {
					continue;
				}
			}
			$title = YSElementorDynamic::title_of( $tag );
			if ( ( '' !== $group && $g !== $group ) || ( '' !== $search && false === strpos( strtolower( $tag_name . ' ' . $title ), $search ) ) ) {
				continue;
			}
			$fields = YSElementorDynamicFields::field_controls( YSElementorDynamic::rule_name( (string) $tag_name, $tag ), YSElementorDynamic::field_group( $tag ) );
			$item   = [
				'name'       => $tag_name,
				'title'      => $title,
				'group'      => $g,
				'categories' => YSElementorDynamic::categories_of( $tag ),
				'settings'   => array_values( array_diff( array_keys( YSElementorDynamic::tag_controls( $tag ) ), array_keys( YSElementorDynamic::denied_settings( (string) $tag_name, $tag ) ) ) ),
				'allowed'    => '' === $why,
			];
			if ( [] !== $fields ) {
				$item['field_settings'] = $fields; // 指到欄位的設定（帶 tag 查可選的值）。
			}
			if ( '' !== $why ) {
				$item['reason'] = $why;
			}
			$items[] = $item;
		}
		usort( $items, static fn( array $a, array $b ): int => [ $a['group'], $a['name'] ] <=> [ $b['group'], $b['name'] ] );
		$out           = YSElementorArgs::page_out( array_slice( $items, ( $page - 1 ) * $per_page, $per_page ), count( $items ), $page, $per_page );
		$out['groups'] = array_values( $groups );
		$out['denied'] = $with_denied ? [] : $denied;
		$out['usage']  = self::DYNAMIC_USAGE;
		return $out;
	}

	/**
	 * 一個動態標籤的明細：設定欄位（型別、選項、預設值、條件）、欄位設定可選的值、不開放的設定。
	 *
	 * @param string      $name 標籤名稱。
	 * @param object|null $tag  標籤物件。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function dynamic_tag_detail( string $name, $tag ) {
		if ( ! is_object( $tag ) ) {
			return new \WP_Error( 'dynamic_tag_unknown', '這個網站沒有動態標籤「' . $name . '」；不帶 tag 呼叫看全部。' );
		}
		$group    = YSElementorDynamic::group_of( $tag );
		$why      = YSElementorDynamic::tag_denied_reason( $name, $tag );
		$rule     = YSElementorDynamic::rule_name( $name, $tag );
		$fields   = YSElementorDynamicFields::field_controls( $rule, YSElementorDynamic::field_group( $tag ) );
		$denied   = YSElementorDynamic::denied_settings( $name, $tag );
		$settings = [];
		foreach ( YSElementorDynamic::tag_controls( $tag ) as $key => $control ) {
			$type  = (string) ( $control['type'] ?? '' );
			$entry = [
				'name'  => $key,
				'type'  => $type,
				'label' => wp_strip_all_tags( (string) ( $control['label'] ?? '' ) ),
			];
			if ( isset( $denied[ $key ] ) ) {
				$entry['denied'] = $denied[ $key ];
				$settings[]      = $entry;
				continue;
			}
			if ( array_key_exists( 'default', $control ) && '' !== $control['default'] && [] !== $control['default'] && null !== $control['default'] ) {
				$entry['default'] = $control['default'];
			}
			if ( isset( $fields[ $key ] ) ) {
				$entry['field'] = $fields[ $key ];
				if ( YSElementorDynamicFields::required( $rule, $key, $fields[ $key ], [] ) ) {
					$entry['required'] = true;
				}
				$entry += YSElementorDynamicFields::choices( $fields[ $key ], $name, $control );
			} elseif ( in_array( $type, [ 'select', 'select2', 'choose' ], true ) ) {
				$options = YSElementorDynamicFields::flatten_options( $control );
				$allow   = YSElementorDynamic::option_allow( $name, $key, $tag );
				if ( null !== $allow ) {
					$options = array_intersect_key( $options, array_flip( $allow ) );
				}
				$entry['options'] = (object) array_slice( $options, 0, 100, true );
				if ( count( $options ) > 100 ) {
					$entry['options_truncated'] = true;
				}
				if ( ! empty( $control['multiple'] ) ) {
					$entry['multiple'] = true;
				}
			}
			if ( ! YSElementorDynamic::setting_supported( $type ) ) {
				$entry['unsupported'] = 'MCP 不收這種設定（' . $type . '）；不給就用預設。';
			}
			if ( ! empty( $control['condition'] ) && is_array( $control['condition'] ) ) {
				$entry['condition'] = $control['condition'];
			}
			$settings[] = $entry;
		}
		$out = [
			'name'       => $name,
			'title'      => YSElementorDynamic::title_of( $tag ),
			'group'      => $group,
			'categories' => YSElementorDynamic::categories_of( $tag ),
			'allowed'    => '' === $why,
			'settings'   => $settings,
			'usage'      => self::DYNAMIC_USAGE,
		];
		if ( '' !== $why ) {
			$out['reason'] = $why;
		}
		return $out;
	}

	/**
	 * kit-get。
	 *
	 * @return array<string, mixed>
	 */
	public static function kit_get(): array {
		$data          = YSElementorKit::data();
		$data['usage'] = '顏色用 element-set-style 的 colors（{ 控制項: Kit 色 id }），字型用 typography（{ 群組前綴: Kit 字型 id }）。要新增全站色或字型，請使用者到 Elementor「網站設定」加，不要寫死色碼。';
		return $data;
	}
}
