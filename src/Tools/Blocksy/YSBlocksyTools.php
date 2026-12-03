<?php
/**
 * blocksy 工具包的唯讀工具（0.2.0-beta.3）
 *
 * 鍵名已在 DEV 的 Blocksy 2.1.52 原始碼核對：
 * - 頁首建構器：theme_mod header_placements = {current_section, sections: [{id, items: [{id, values}], desktop: [列], mobile: [列]}]}，
 *   列 = {id: top-row／middle-row／bottom-row／offcanvas, placements: [{id: start／middle／end…, items: [元件 id]}]}；頁尾 footer_placements 同構。
 * - 選單元件（menu、menu-secondary、menu-tertiary、mobile-menu）的 values：menu（blocksy_location＝用選單位置；否則是選單 ID 或代稱）、
 *   dropdownMenuWidth（預設 200）、dropdown_items_type（simple）、dropdown_animation（type-1）、dropdownTopOffset（0）、
 *   dropdownItemsSpacing（13）、dropdown_interaction（hover）、dropdown_click_interaction、header_menu_type（type-1）、
 *   menu_indicator_effect、stretch_menu、dropdown_horizontal_offset。
 *   選單位置：menu → menu_1、menu-secondary → menu_2、mobile-menu → menu_mobile（inc/init.php、各元件 view.php）；menu-tertiary → menu_3（有註冊才用）。
 * - colorPalette（color1…colorN）、maxSiteWidth（預設 1290）、narrowContainerWidth（750）、wideOffset（130）、contentAreaSpacing；
 *   各頁型 {prefix}_content_style（boxed／wide，預設 wide）、{prefix}_structure、{prefix}_content_area_spacing；
 *   prefix 例：single_blog_post、single_page、blog、categories、search、author、{自訂類型}_single、{自訂類型}_archive。
 * - 單篇設定：post meta blocksy_post_meta_options（陣列）。
 *
 * @package YangSheep\MCP\Tools\Blocksy
 */

namespace YangSheep\MCP\Tools\Blocksy;

use YangSheep\MCP\Security\YSCanonicalJson;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Customizer\YSAppearanceState;
use YangSheep\MCP\Tools\Customizer\YSCustomizerContext;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSBlocksyTools {

	/** section 可用值。 */
	public const SECTIONS = [ 'header', 'footer', 'colors', 'layout', 'content' ];

	/** keys 最多幾個。 */
	public const MAX_KEYS = 30;

	/** 整份輸出的上限（位元組，JSON）。 */
	public const OUTPUT_MAX = 61440;

	/** 單一 theme_mod 原值的上限（位元組，JSON）。 */
	public const VALUE_MAX = 16384;

	/** 1.1.0：只用 keys 讀時整份輸出的上限（白名單設定要回完整原值給草稿用）。 */
	public const KEYS_OUTPUT_MAX = 262144;

	/** 頁首選單元件（基底 id）=> 選單位置。 */
	public const MENU_LOCATIONS = [
		'menu'           => 'menu_1',
		'menu-secondary' => 'menu_2',
		'menu-tertiary'  => 'menu_3',
		'mobile-menu'    => 'menu_mobile',
	];

	/** 選單元件的下拉相關設定與 Blocksy 預設值（null＝Blocksy 沒有單一預設或視情況）。 */
	public const MENU_DEFAULTS = [
		'dropdownMenuWidth'          => 200,
		'dropdown_items_type'        => 'simple',
		'dropdown_animation'         => 'type-1',
		'dropdownTopOffset'          => 0,
		'dropdownItemsSpacing'       => 13,
		'dropdown_interaction'       => 'hover',
		'dropdown_click_interaction' => null,
		'header_menu_type'           => 'type-1',
		'menu_indicator_effect'      => null,
		'stretch_menu'               => null,
		'dropdown_horizontal_offset' => null,
	];

	/** 版面設定與預設。 */
	public const LAYOUT_DEFAULTS = [
		'maxSiteWidth'         => 1290,
		'narrowContainerWidth' => 750,
		'wideOffset'           => 130,
		'contentAreaSpacing'   => null,
	];

	/** 一定列出的頁型 prefix（沒設也列，標示預設）。 */
	public const BASE_PREFIXES = [ 'single_blog_post', 'single_page' ];

	/* ───────────── 權限 ───────────── */

	/**
	 * settings-get：edit_theme_options（主題設定是外觀管理者的範圍）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read_settings( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'edit_theme_options', '讀取 Blocksy 主題設定' );
	}

	/**
	 * post-options-get：read_post（逐篇），而且不是交易類型或不公開的自訂類型。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read_post( $input = null ) {
		$post = self::resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'read_post', (int) $post->ID, '讀取這篇的 Blocksy 版面設定' );
	}

	/* ───────────── 工具 ───────────── */

	/**
	 * blocksy-settings-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function settings_get( $input = null ) {
		$input   = is_array( $input ) ? $input : [];
		$section = isset( $input['section'] ) && is_string( $input['section'] ) ? $input['section'] : '';
		if ( '' !== $section && ! in_array( $section, self::SECTIONS, true ) ) {
			return new \WP_Error( 'ys_mcp_blocksy_section', 'section 只能是 ' . implode( '、', self::SECTIONS ) . '。' );
		}
		$keys = self::clean_keys( $input['keys'] ?? null );
		if ( is_wp_error( $keys ) ) {
			return $keys;
		}
		$out = [
			'theme'   => [
				'template'   => get_template(),
				'stylesheet' => get_stylesheet(),
				'version'    => (string) wp_get_theme( get_template() )->get( 'Version' ),
			],
		];
		if ( [] !== $keys ) {
			$out['keys'] = self::raw_keys( $keys );
		}
		if ( [] === $keys || '' !== $section ) {
			$sections = '' !== $section ? [ $section ] : self::SECTIONS;
			foreach ( $sections as $name ) {
				$out[ $name ] = self::section( $name );
			}
		}
		$out['revision'] = YSAppearanceState::theme_revision();
		$out['note']     = '判斷下拉選單對齊或翻轉時，看 dropdown 寬度與選單層數（header.items[].dropdown.dropdownMenuWidth 與 menu.depth）。'
			. 'source=theme_mod 是站上存的值、default 是 Blocksy 的預設（沒存）。要改：用 keys 讀要改的設定原值（例 ["header_placements"]），'
			. '只改要改的地方，整份送 blocksy-changeset-draft（based_on_revision 帶這裡的 revision）建草稿，給人看預覽後再發布；流程見 guide blocksy。';
		return self::cap_output( $out, [] !== $keys && '' === $section ? self::KEYS_OUTPUT_MAX : self::OUTPUT_MAX );
	}

	/**
	 * blocksy-post-options-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function post_options_get( $input = null ) {
		$post = self::resolve_post( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$keys = self::clean_keys( is_array( $input ) ? ( $input['keys'] ?? null ) : null );
		if ( is_wp_error( $keys ) ) {
			return $keys;
		}
		$raw     = get_post_meta( (int) $post->ID, 'blocksy_post_meta_options', true );
		$options = is_array( $raw ) ? $raw : [];
		$missing = [];
		if ( [] !== $keys ) {
			$picked = [];
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $options ) ) {
					$picked[ $key ] = $options[ $key ];
				} else {
					$missing[] = $key;
				}
			}
			$options = $picked;
		}
		$options = YSSecretMasker::mask( 'blocksy_post_meta_options', $options );
		$out     = [
			'post'        => [
				'id'     => (int) $post->ID,
				'type'   => $post->post_type,
				'status' => $post->post_status,
				'title'  => get_the_title( $post ),
			],
			'has_options' => is_array( $raw ) && [] !== $raw,
			'option_keys' => is_array( $raw ) ? array_slice( array_map( 'strval', array_keys( $raw ) ), 0, 200 ) : [],
			'options'     => (object) self::trim_value( $options, 0 ),
			'missing'     => $missing,
			'revision'    => YSCanonicalJson::hash( is_array( $raw ) ? $raw : [] ),
			'note'        => is_array( $raw ) && [] !== $raw
				? '沒列在這裡的欄位照主題的全站設定（blocksy-settings-get section=content）；值是 default 的欄位也是照全站設定。要改用 blocksy-post-options-update（based_on_revision 帶這裡的 revision）。'
				: '這篇沒有 Blocksy 單篇設定，全部照主題的全站設定（blocksy-settings-get section=content）。',
		];
		return self::cap_output( $out );
	}

	/* ───────────── 各段 ───────────── */

	/**
	 * 一段的摘要。
	 *
	 * @param string $name section。
	 * @return array<string, mixed>
	 */
	public static function section( string $name ): array {
		switch ( $name ) {
			case 'header':
				return self::builder( 'header_placements' );
			case 'footer':
				return self::builder( 'footer_placements' );
			case 'colors':
				$palette = get_theme_mod( 'colorPalette' );
				return [
					'source'  => is_array( $palette ) ? 'theme_mod' : 'default',
					'palette' => is_array( $palette ) ? self::trim_value( YSSecretMasker::mask( 'colorPalette', $palette ), 0 ) : null,
				];
			case 'layout':
				$out = [];
				foreach ( self::LAYOUT_DEFAULTS as $key => $default ) {
					$out[ $key ] = self::with_default( $key, $default );
				}
				return $out;
			case 'content':
				return self::content();
		}
		return [];
	}

	/**
	 * 頁首／頁尾建構器：每個 section（版本）各列的元件，選單元件附選單與下拉設定。
	 *
	 * @param string $mod header_placements 或 footer_placements。
	 * @return array<string, mixed>
	 */
	private static function builder( string $mod ): array {
		$raw = get_theme_mod( $mod );
		if ( ! is_array( $raw ) || ! is_array( $raw['sections'] ?? null ) ) {
			return [
				'source' => 'default',
				'note'   => '沒有存過（用 Blocksy 的預設' . ( 'header_placements' === $mod ? '頁首' : '頁尾' ) . '）。',
			];
		}
		$sections = [];
		foreach ( array_slice( $raw['sections'], 0, 12 ) as $section ) {
			if ( ! is_array( $section ) ) {
				continue;
			}
			$entry = [
				'id'   => (string) ( $section['id'] ?? '' ),
				'rows' => [],
			];
			foreach ( [ 'desktop', 'mobile' ] as $device ) {
				foreach ( (array) ( $section[ $device ] ?? [] ) as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$cells = [];
					foreach ( (array) ( $row['placements'] ?? [] ) as $placement ) {
						$items = array_values( array_filter( array_map( 'strval', (array) ( $placement['items'] ?? [] ) ), 'strlen' ) );
						if ( [] !== $items ) {
							$cells[ (string) ( $placement['id'] ?? '' ) ] = $items;
						}
					}
					if ( [] !== $cells ) {
						$entry['rows'][ $device ][ (string) ( $row['id'] ?? '' ) ] = $cells;
					}
				}
			}
			// 擺在列上的元件 id（placed：存過設定、但已經從列上拿掉的元件，Blocksy 仍會留著設定）。
			$placed = [];
			foreach ( $entry['rows'] as $rows ) {
				foreach ( $rows as $cells ) {
					foreach ( $cells as $ids ) {
						foreach ( $ids as $placed_id ) {
							$placed[ $placed_id ] = true;
						}
					}
				}
			}
			$items = [];
			$seen  = [];
			foreach ( array_slice( (array) ( $section['items'] ?? [] ), 0, 60 ) as $item ) {
				if ( is_array( $item ) && isset( $item['id'] ) ) {
					$item_id          = (string) $item['id'];
					$seen[ $item_id ] = true;
					$items[]          = [ 'placed' => isset( $placed[ $item_id ] ) ] + self::item( $item_id, is_array( $item['values'] ?? null ) ? $item['values'] : [] );
				}
			}
			// 擺上了、但從沒改過設定的選單元件（Blocksy 不會存 items）：一樣回選單綁定與下拉預設值。
			foreach ( array_keys( $placed ) as $placed_id ) {
				$placed_id = (string) $placed_id;
				if ( ! isset( $seen[ $placed_id ] ) && isset( self::MENU_LOCATIONS[ (string) strtok( $placed_id, ':' ) ] ) ) {
					$items[] = [
						'placed'       => true,
						'values_saved' => false,
					] + self::item( $placed_id, [] );
				}
			}
			$entry['items'] = $items;
			$sections[]     = $entry;
		}
		return [
			'source'          => 'theme_mod',
			'current_section' => (string) ( $raw['current_section'] ?? '' ),
			'sections'        => $sections,
		];
	}

	/**
	 * 一個建構器元件：選單元件附選單資訊與下拉設定；其他元件只列設定鍵與遮蔽、截斷後的值。
	 *
	 * @param string               $id     元件 id（可能是「menu:複本代號」）。
	 * @param array<string, mixed> $values 設定。
	 * @return array<string, mixed>
	 */
	public static function item( string $id, array $values ): array {
		$base = (string) strtok( $id, ':' );
		$out  = [ 'id' => $id ];
		if ( isset( self::MENU_LOCATIONS[ $base ] ) ) {
			$dropdown = [];
			foreach ( self::MENU_DEFAULTS as $key => $default ) {
				if ( array_key_exists( $key, $values ) ) {
					$dropdown[ $key ] = [
						'value'  => self::trim_value( YSSecretMasker::mask( $key, $values[ $key ] ), 0 ),
						'source' => 'theme_mod',
					];
				} elseif ( null !== $default && 'mobile-menu' !== $base ) {
					$dropdown[ $key ] = [
						'value'  => $default,
						'source' => 'default',
					];
				}
			}
			$out['menu']     = self::menu_info( $base, $id, $values['menu'] ?? 'blocksy_location' );
			$out['dropdown'] = $dropdown;
		}
		$out['value_keys'] = array_slice( array_map( 'strval', array_keys( $values ) ), 0, 80 );
		if ( ! isset( self::MENU_LOCATIONS[ $base ] ) ) {
			$out['values'] = (object) self::trim_value( YSSecretMasker::mask_value( $values ), 0 );
		}
		return $out;
	}

	/**
	 * 選單元件綁的選單：位置或指定選單，加上層數與項目數。
	 *
	 * @param string $base  元件基底 id。
	 * @param string $id    元件 id。
	 * @param mixed  $value values.menu。
	 * @return array<string, mixed>
	 */
	public static function menu_info( string $base, string $id, $value ): array {
		$value    = is_scalar( $value ) ? (string) $value : 'blocksy_location';
		$location = null;
		$menu     = null;
		if ( 'blocksy_location' === $value || '' === $value ) {
			$location   = self::MENU_LOCATIONS[ $base ] ?? '';
			$registered = get_registered_nav_menus();
			if ( $id !== $base || ! isset( $registered[ $location ] ) ) {
				return [
					'binding'  => 'location',
					'location' => '' !== $location ? $location : null,
					'note'     => $id !== $base ? '複本元件用位置時，Blocksy 以元件設定為準；請用 keys=["header_placements"] 看原值。' : '這個選單位置沒有註冊。',
				];
			}
			$locations = get_nav_menu_locations();
			$menu      = isset( $locations[ $location ] ) ? wp_get_nav_menu_object( (int) $locations[ $location ] ) : null;
		} else {
			$menu = wp_get_nav_menu_object( ctype_digit( $value ) ? (int) $value : $value );
		}
		$out = [
			'binding'  => null !== $location ? 'location' : 'menu',
			'location' => $location,
		];
		if ( ! $menu instanceof \WP_Term ) {
			$out['menu'] = null;
			$out['note'] = null !== $location ? '這個位置沒有指定選單（前台不會顯示選單或顯示備援）。' : '指定的選單不存在。';
			return $out;
		}
		$stats       = self::menu_stats( (int) $menu->term_id );
		$out['menu'] = [
			'id'   => (int) $menu->term_id,
			'name' => $menu->name,
		] + $stats;
		return $out;
	}

	/**
	 * 選單的層數與項目數。
	 *
	 * @param int $menu_id 選單 ID。
	 * @return array{items: int, top_level: int, with_children: int, depth: int}
	 */
	public static function menu_stats( int $menu_id ): array {
		$items = wp_get_nav_menu_items( $menu_id, [ 'update_post_term_cache' => false ] );
		$items = is_array( $items ) ? $items : [];
		$parent = [];
		foreach ( $items as $item ) {
			$parent[ (int) $item->ID ] = (int) $item->menu_item_parent;
		}
		return self::depth_from_parents( $parent );
	}

	/**
	 * 由「項目 => 上層項目」算層數（1＝沒有子選單）、頂層數、有子項目的數量。
	 *
	 * @param array<int, int> $parent 項目 ID => 上層項目 ID（0＝頂層）。
	 * @return array{items: int, top_level: int, with_children: int, depth: int}
	 */
	public static function depth_from_parents( array $parent ): array {
		$depth = 0;
		$has   = [];
		foreach ( $parent as $id => $up ) {
			$level = 1;
			$seen  = [ $id => true ];
			while ( $up > 0 && isset( $parent[ $up ] ) && ! isset( $seen[ $up ] ) && $level < 20 ) {
				$seen[ $up ] = true;
				++$level;
				$up = $parent[ $up ];
			}
			$depth = max( $depth, $level );
			if ( $parent[ $id ] > 0 ) {
				$has[ $parent[ $id ] ] = true;
			}
		}
		return [
			'items'         => count( $parent ),
			'top_level'     => count( array_filter( $parent, static fn( int $up ): bool => 0 === $up ) ),
			'with_children' => count( $has ),
			'depth'         => $depth,
		];
	}

	/**
	 * 內容樣式：站上存過的 {prefix}_content_style／_structure／_content_area_spacing，加上文章、頁面兩個基本頁型。
	 *
	 * @return array<string, mixed>
	 */
	private static function content(): array {
		$mods   = get_theme_mods();
		$mods   = is_array( $mods ) ? $mods : [];
		$fields = [ 'content_style', 'structure', 'content_area_spacing' ];
		$out    = [];
		foreach ( self::BASE_PREFIXES as $prefix ) {
			$out[ $prefix ] = [];
		}
		foreach ( array_keys( $mods ) as $key ) {
			// {prefix}_hero_structure 這類是頁型底下的主視覺設定，不是頁型（0.2.0-beta.4 修：之前被拆成 single_blog_post_hero 頁型）。
			if ( preg_match( '/^([a-z0-9_\-]{1,60})_(content_style|structure|content_area_spacing)$/', (string) $key, $m ) && ! self::is_sub_element_prefix( $m[1] ) && count( $out ) < 60 ) {
				$out[ $m[1] ] = $out[ $m[1] ] ?? [];
			}
		}
		foreach ( array_keys( $out ) as $prefix ) {
			foreach ( $fields as $field ) {
				$key = $prefix . '_' . $field;
				if ( array_key_exists( $key, $mods ) ) {
					$out[ $prefix ][ $field ] = [
						'value'  => self::trim_value( YSSecretMasker::mask( $key, $mods[ $key ] ), 0 ),
						'source' => 'theme_mod',
					];
				} elseif ( 'content_style' === $field ) {
					$out[ $prefix ][ $field ] = [
						'value'  => 'wide',
						'source' => 'default',
					];
				}
			}
		}
		return [
			'pages' => $out,
			'note'  => 'content_style：boxed＝內容放在卡片框裡、wide＝不加框（可能是 {"desktop":…,"tablet":…,"mobile":…} 分裝置）。structure：type-1～type-4（側欄位置或窄版／一般寬度）。content_area_spacing：none／top／bottom／both（內容區上下間距）。單篇另有設定時以 blocksy-post-options-get 為準。',
		];
	}

	/**
	 * 頁型底下的子元件前綴（主視覺 hero 等），不是頁型。
	 *
	 * @param string $prefix 前綴。
	 */
	public static function is_sub_element_prefix( string $prefix ): bool {
		return 1 === preg_match( '/(^|_)hero(_|$)/', $prefix );
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 讀 theme_mod，沒存時給預設。
	 *
	 * @param string $key     theme_mod。
	 * @param mixed  $default 預設（null＝沒有單一預設）。
	 * @return array{value: mixed, source: string}
	 */
	private static function with_default( string $key, $default ): array {
		$mods = get_theme_mods();
		if ( is_array( $mods ) && array_key_exists( $key, $mods ) ) {
			return [
				'value'  => self::trim_value( YSSecretMasker::mask( $key, $mods[ $key ] ), 0 ),
				'source' => 'theme_mod',
			];
		}
		return [
			'value'  => $default,
			'source' => 'default',
		];
	}

	/**
	 * keys 讀原值（遮蔽、單值過大截斷）。
	 *
	 * @param string[] $keys theme_mod 名稱。
	 * @return array<string, mixed>
	 */
	private static function raw_keys( array $keys ): array {
		$mods = get_theme_mods();
		$mods = is_array( $mods ) ? $mods : [];
		$out  = [];
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $mods ) ) {
				$out[ $key ] = [ 'exists' => false ];
				// 1.1.0：能用草稿改的設定沒存過時，附 Blocksy 註冊的預設值（草稿照這份改）。
				if ( '' !== YSBlocksyWhitelist::classify( $key ) ) {
					$manager = YSCustomizerContext::manager();
					$setting = $manager instanceof \WP_Customize_Manager ? $manager->get_setting( $key ) : null;
					if ( $setting instanceof \WP_Customize_Setting ) {
						$out[ $key ]['default'] = YSSecretMasker::mask( $key, $setting->default );
						$out[ $key ]['note']    = '站上沒存過，這是 Blocksy 的預設值；要改就照這份改，整份送 blocksy-changeset-draft。';
					}
				}
				continue;
			}
			$value = YSSecretMasker::mask( $key, $mods[ $key ] );
			$json  = (string) wp_json_encode( $value );
			// 1.1.0：能用草稿改的設定（白名單）要回完整原值，草稿才能照原值改（上限放寬到 KEYS_OUTPUT_MAX）。
			if ( strlen( $json ) > ( '' !== YSBlocksyWhitelist::classify( $key ) ? self::KEYS_OUTPUT_MAX : self::VALUE_MAX ) ) {
				$out[ $key ] = [
					'exists'    => true,
					'truncated' => true,
					'bytes'     => strlen( $json ),
					'top_keys'  => is_array( $value ) ? array_slice( array_map( 'strval', array_keys( $value ) ), 0, 80 ) : [],
					'value'     => self::trim_value( $value, 0 ),
				];
				continue;
			}
			$out[ $key ] = [
				'exists' => true,
				'value'  => $value,
			];
		}
		return $out;
	}

	/**
	 * keys 檢查：字串、合法字元、最多 MAX_KEYS 個。
	 *
	 * @param mixed $keys 輸入。
	 * @return string[]|\WP_Error
	 */
	public static function clean_keys( $keys ) {
		if ( null === $keys ) {
			return [];
		}
		if ( ! is_array( $keys ) || count( $keys ) > self::MAX_KEYS ) {
			return new \WP_Error( 'ys_mcp_blocksy_keys', 'keys 要是字串陣列，最多 ' . self::MAX_KEYS . ' 個。' );
		}
		$out = [];
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z0-9_\-:]{1,80}$/', $key ) ) {
				return new \WP_Error( 'ys_mcp_blocksy_keys', 'keys 只能有英數、底線、連字號、冒號（每個 80 字內）。' );
			}
			$out[ $key ] = $key;
		}
		return array_values( $out );
	}

	/**
	 * 截斷值：字串 300 字、每層最多 60 個、深度 5。
	 *
	 * @param mixed $value 值。
	 * @param int   $depth 深度。
	 * @return mixed
	 */
	public static function trim_value( $value, int $depth ) {
		if ( is_string( $value ) ) {
			return mb_strlen( $value ) > 300 ? mb_substr( $value, 0, 300 ) . '…' : $value;
		}
		if ( ! is_array( $value ) ) {
			return is_object( $value ) ? '(物件)' : $value;
		}
		if ( $depth >= 5 ) {
			return '(' . count( $value ) . ' 項，太深省略)';
		}
		$out = [];
		$n   = 0;
		foreach ( $value as $k => $v ) {
			if ( ++$n > 60 ) {
				$out['…'] = '還有 ' . ( count( $value ) - 60 ) . ' 項省略';
				break;
			}
			$out[ $k ] = self::trim_value( $v, $depth + 1 );
		}
		return $out;
	}

	/**
	 * 整份輸出上限：超過時把大的段落換成提示（用 section 或 keys 縮小範圍）。
	 *
	 * @param array<string, mixed> $out 輸出。
	 * @return array<string, mixed>
	 */
	public static function cap_output( array $out, int $max = self::OUTPUT_MAX ): array {
		$json = (string) wp_json_encode( $out );
		if ( strlen( $json ) <= $max ) {
			return $out;
		}
		$sizes = [];
		foreach ( $out as $key => $part ) {
			$sizes[ $key ] = strlen( (string) wp_json_encode( $part ) );
		}
		arsort( $sizes );
		$total = strlen( $json );
		foreach ( $sizes as $key => $size ) {
			if ( $total <= $max || in_array( $key, [ 'theme', 'note', 'post', 'revision' ], true ) ) {
				continue;
			}
			$out[ $key ] = [
				'truncated' => true,
				'bytes'     => $size,
				'hint'      => '這段太大（' . $size . ' bytes），整份上限 ' . $max . ' bytes；請用 section 只讀這一段，或用 keys 指定要的鍵。',
			];
			$total      -= $size;
		}
		$out['output_truncated'] = true;
		return $out;
	}

	/**
	 * 取文章：存在、不是結構性類型、不是交易類型或不公開的自訂類型。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Post|\WP_Error
	 */
	public static function resolve_post( $input ) {
		$id   = YSPermission::int_arg( $input, 'post_id' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || in_array( $post->post_type, [ 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request' ], true ) || YSPostTools::is_restricted_type( $post->post_type ) ) {
			return new \WP_Error( 'ys_mcp_blocksy_not_a_post', '找不到 #' . $id . '（Blocksy 單篇設定只讀文章、頁面與公開的自訂類型）。' );
		}
		return $post;
	}
}
