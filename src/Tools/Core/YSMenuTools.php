<?php
/**
 * core：傳統選單（nav_menu）與選單位置（v0.2）
 *
 * 能力一律 edit_theme_options（後台「外觀 → 選單」同一個能力）。
 * menu-item-update 與 menu-items-reorder 會把項目原本的欄位全部帶回去：wp_update_nav_menu_item() 沒給的欄位會被清空。
 * 網址只收 http、https、mailto、tel、站內相對路徑與 #錨點（javascript:、data: 之類一律拒收）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSMenuTools {

	/** 一個選單最多幾個項目（reorder 一次處理的上限）。 */
	private const MAX_ITEMS = 500;

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$menu_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '選單 ID（menus-list）。',
		];
		$item_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '選單項目 ID（menu-get）。',
		];
		$fields  = [
			'title'       => [ 'type' => 'string', 'maxLength' => 300, 'description' => '顯示文字（post_type／taxonomy 類可留空＝用原標題）。' ],
			'url'         => [ 'type' => 'string', 'maxLength' => 2000, 'description' => '網址（custom 類用；http、https、mailto、tel、/相對路徑、#錨點）。' ],
			'parent_id'   => [ 'type' => 'integer', 'minimum' => 0, 'description' => '上層項目 ID（0＝最上層）。' ],
			'target'      => [ 'type' => 'string', 'enum' => [ '', '_blank' ], 'description' => '_blank＝開新分頁。' ],
			'classes'     => [ 'type' => 'string', 'maxLength' => 300, 'description' => 'CSS 類別（空白分隔）。' ],
			'attr_title'  => [ 'type' => 'string', 'maxLength' => 300, 'description' => 'title 屬性。' ],
			'description' => [ 'type' => 'string', 'maxLength' => 2000 ],
		];
		$cat     = 'ys-mcp-core-menus';
		$perm    = static fn() => YSPermission::cap( 'edit_theme_options', '管理選單' );
		return [
			'menus-list'         => [
				'label'        => '列出選單',
				'description'  => '列出傳統選單（ID、名稱、項目數）、主題的選單位置與目前指派。區塊主題的導覽在 navigations-list。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_menus' ],
				'permission'   => $perm,
			],
			'menu-get'           => [
				'label'        => '讀取選單項目',
				'description'  => '讀一個選單的項目樹：ID、文字、網址、類型（custom／post_type／taxonomy）、指向的內容、上層、順序。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'menu_id' => $menu_id ],
					'required'             => [ 'menu_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get_menu' ],
				'permission'   => $perm,
			],
			'menu-create'        => [
				'label'        => '建立選單',
				'description'  => '建立一個新的傳統選單，可同時指派到一個選單位置（location，用 menus-list 看有哪些）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'name'     => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
						'location' => [ 'type' => 'string', 'description' => '選單位置代稱（選填）。' ],
					],
					'required'             => [ 'name' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'create_menu' ],
				'permission'   => $perm,
			],
			'menu-item-add'      => [
				'label'        => '新增選單項目',
				'description'  => '在選單加一個項目：type=custom（自訂網址）、post_type（指向某篇內容，object＝類型、object_id＝ID）、taxonomy（指向分類，object＝分類法、object_id＝項目 ID）。position 不給＝放最後。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'menu_id'   => $menu_id,
							'type'      => [ 'type' => 'string', 'enum' => [ 'custom', 'post_type', 'taxonomy' ], 'default' => 'custom' ],
							'object'    => [ 'type' => 'string', 'description' => 'post_type：內容類型（page、post…）；taxonomy：分類法（category…）。' ],
							'object_id' => [ 'type' => 'integer', 'minimum' => 1 ],
							'position'  => [ 'type' => 'integer', 'minimum' => 1, 'description' => '順序（1 起）。' ],
						],
						$fields
					),
					'required'             => [ 'menu_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'add_item' ],
				'permission'   => $perm,
			],
			'menu-item-update'   => [
				'label'        => '修改選單項目',
				'description'  => '只改有送來的欄位（文字、網址、上層、開新分頁、類別、描述），其他欄位照原值保留。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge( [ 'item_id' => $item_id ], $fields ),
					'required'             => [ 'item_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update_item' ],
				'permission'   => $perm,
			],
			'menu-items-reorder' => [
				'label'        => '重新排序選單項目',
				'description'  => '給選單「全部」項目的新順序（陣列順序就是顯示順序），每項可同時指定上層（parent_id，0＝最上層；上層要在同一個選單裡）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'menu_id' => $menu_id,
						'items'   => [
							'type'     => 'array',
							'maxItems' => self::MAX_ITEMS,
							'items'    => [
								'type'                 => 'object',
								'properties'           => [
									'id'        => [ 'type' => 'integer', 'minimum' => 1 ],
									'parent_id' => [ 'type' => 'integer', 'minimum' => 0 ],
								],
								'required'             => [ 'id' ],
								'additionalProperties' => false,
							],
						],
					],
					'required'             => [ 'menu_id', 'items' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'reorder' ],
				'permission'   => $perm,
			],
			'menu-item-delete'   => [
				'label'        => '刪除選單項目',
				'description'  => '刪除一個選單項目；它的子項目改掛到它的上層（不會一起刪）。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'item_id' => $item_id ],
					'required'             => [ 'item_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'delete_item' ],
				'permission'   => $perm,
				'validate'     => [ self::class, 'validate_item' ],
				'preview'      => [ self::class, 'preview_delete_item' ],
			],
			'menu-location-set'  => [
				'label'        => '指派選單位置',
				'description'  => '把選單指派到主題的選單位置（menu_id=0＝取消指派）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'location' => [ 'type' => 'string', 'minLength' => 1 ],
						'menu_id'  => [ 'type' => 'integer', 'minimum' => 0 ],
					],
					'required'             => [ 'location', 'menu_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'set_location' ],
				'permission'   => $perm,
			],
			'menu-delete'        => [
				'label'        => '刪除選單',
				'description'  => '刪除整個選單與它的全部項目（指向的內容不受影響）。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'menu_id' => $menu_id ],
					'required'             => [ 'menu_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'delete_menu' ],
				'permission'   => $perm,
				'validate'     => [ self::class, 'validate_menu' ],
				'preview'      => [ self::class, 'preview_delete_menu' ],
			],
		];
	}

	/* ───────────── 共用 ───────────── */

	/**
	 * 取選單。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Term|\WP_Error
	 */
	private static function menu( $input ) {
		$id   = YSPermission::int_arg( $input, 'menu_id' );
		$menu = $id > 0 ? wp_get_nav_menu_object( $id ) : false;
		if ( ! $menu instanceof \WP_Term ) {
			return new \WP_Error( 'ys_mcp_menu_not_found', '找不到選單 #' . $id . '（用 menus-list 查）。' );
		}
		return $menu;
	}

	/**
	 * 取選單項目與它所屬的選單。
	 *
	 * @param int $item_id 項目 ID。
	 * @return array{item: object, menu_id: int}|\WP_Error
	 */
	private static function item( int $item_id ) {
		$post = $item_id > 0 ? get_post( $item_id ) : null;
		if ( ! $post instanceof \WP_Post || 'nav_menu_item' !== $post->post_type ) {
			return new \WP_Error( 'ys_mcp_menu_item_not_found', '找不到選單項目 #' . $item_id . '。' );
		}
		$menus = wp_get_object_terms( $post->ID, 'nav_menu', [ 'fields' => 'ids' ] );
		if ( is_wp_error( $menus ) || [] === $menus ) {
			return new \WP_Error( 'ys_mcp_menu_item_not_found', '選單項目 #' . $item_id . ' 不屬於任何選單。' );
		}
		return [
			'item'    => wp_setup_nav_menu_item( $post ),
			'menu_id' => (int) $menus[0],
		];
	}

	/**
	 * 項目原本的欄位（給 wp_update_nav_menu_item 的完整參數）。
	 *
	 * @param object $item wp_setup_nav_menu_item 的結果。
	 * @return array<string, mixed>
	 */
	private static function item_args( $item ): array {
		return [
			'menu-item-db-id'       => (int) $item->ID,
			'menu-item-object-id'   => (int) $item->object_id,
			'menu-item-object'      => (string) $item->object,
			'menu-item-parent-id'   => (int) $item->menu_item_parent,
			'menu-item-position'    => (int) $item->menu_order,
			'menu-item-type'        => (string) $item->type,
			'menu-item-title'       => (string) $item->post_title,
			'menu-item-url'         => (string) $item->url,
			'menu-item-description' => (string) $item->description,
			'menu-item-attr-title'  => (string) $item->attr_title,
			'menu-item-target'      => (string) $item->target,
			'menu-item-classes'     => implode( ' ', array_filter( (array) $item->classes ) ),
			'menu-item-xfn'         => (string) $item->xfn,
			'menu-item-status'      => 'publish',
		];
	}

	/**
	 * 項目資料。
	 *
	 * @param object $item wp_setup_nav_menu_item 的結果。
	 * @return array<string, mixed>
	 */
	private static function item_data( $item ): array {
		return [
			'id'          => (int) $item->ID,
			'title'       => (string) $item->title,
			'url'         => (string) $item->url,
			'type'        => (string) $item->type,
			'object'      => (string) $item->object,
			'object_id'   => (int) $item->object_id,
			'parent_id'   => (int) $item->menu_item_parent,
			'position'    => (int) $item->menu_order,
			'target'      => (string) $item->target,
			'classes'     => implode( ' ', array_filter( (array) $item->classes ) ),
			'description' => (string) $item->description,
			'invalid'     => ! empty( $item->_invalid ),
		];
	}

	/**
	 * 選單網址檢查（menu-item-add、menu-item-update、導覽區塊的連結共用）。
	 * 1.4.0 第六次審查 B1：清理後的網址再過 YSShortcodeGuard::check_url（esc_url_raw 不會編碼帳號密碼段與主機的方括號，
	 * Elementor 導覽選單放在頁面內容裡時，href 裡的短代碼會被執行）；跟目前的網址比，原樣送回的照收。
	 *
	 * @param string        $url      網址。
	 * @param string        $old      目前的網址（新增時空字串）。
	 * @param string[]|null $warnings （傳址）原樣送回的既有網址照收時的警告。
	 * @return string|\WP_Error 清理過的網址。
	 */
	public static function clean_url( string $url, string $old = '', ?array &$warnings = null ) {
		$url = trim( $url );
		if ( '' === $url ) {
			return new \WP_Error( 'ys_mcp_menu_url', '要給網址。' );
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $url ) ) {
			return new \WP_Error( 'ys_mcp_menu_url', '網址裡有控制字元。' );
		}
		if ( '#' === $url[0] || ( '/' === $url[0] && '//' !== substr( $url, 0, 2 ) ) ) {
			$clean = esc_url_raw( $url );
		} else {
			$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			if ( ! in_array( $scheme, [ 'http', 'https', 'mailto', 'tel' ], true ) ) {
				return new \WP_Error( 'ys_mcp_menu_url', '選單網址只收 http、https、mailto、tel、/站內路徑或 #錨點。' );
			}
			$clean = esc_url_raw( $url, [ 'http', 'https', 'mailto', 'tel' ] );
			if ( '' === $clean ) {
				return new \WP_Error( 'ys_mcp_menu_url', '網址格式不對。' );
			}
		}
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_url( $clean, $old, 'url' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		$warnings = $sc;
		return $clean;
	}

	/* ───────────── 讀 ───────────── */

	/**
	 * menus-list。
	 *
	 * @return array<string, mixed>
	 */
	public static function list_menus(): array {
		$assigned  = get_nav_menu_locations();
		$locations = [];
		foreach ( get_registered_nav_menus() as $slug => $label ) {
			$locations[] = [
				'location' => (string) $slug,
				'label'    => (string) $label,
				'menu_id'  => (int) ( $assigned[ $slug ] ?? 0 ),
			];
		}
		$menus = [];
		foreach ( wp_get_nav_menus() as $menu ) {
			$menus[] = [
				'id'        => (int) $menu->term_id,
				'name'      => $menu->name,
				'slug'      => $menu->slug,
				'count'     => (int) $menu->count,
				'locations' => array_keys( array_filter( $assigned, static fn( $id ) => (int) $id === (int) $menu->term_id ) ),
			];
		}
		return [
			'menus'       => $menus,
			'locations'   => $locations,
			'block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			'note'        => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ? '這是區塊主題：頁首導覽通常是 Navigation 區塊（navigations-list），不是這裡的傳統選單。' : '',
		];
	}

	/**
	 * menu-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_menu( $input = null ) {
		$menu = self::menu( $input );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		$items = wp_get_nav_menu_items( $menu->term_id, [ 'post_status' => 'publish,draft' ] );
		$flat  = [];
		foreach ( is_array( $items ) ? $items : [] as $item ) {
			$flat[] = self::item_data( $item );
		}
		return [
			'id'        => (int) $menu->term_id,
			'name'      => $menu->name,
			'locations' => array_keys( array_filter( get_nav_menu_locations(), static fn( $id ) => (int) $id === (int) $menu->term_id ) ),
			'count'     => count( $flat ),
			'items'     => $flat,
		];
	}

	/* ───────────── 寫 ───────────── */

	/**
	 * menu-create。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_menu( $input = null ) {
		$name     = trim( YSPostTools::str_arg( $input, 'name' ) );
		$location = YSPostTools::str_arg( $input, 'location' );
		if ( '' !== $location && ! array_key_exists( $location, get_registered_nav_menus() ) ) {
			return new \WP_Error( 'ys_mcp_menu_location', '主題沒有這個選單位置：' . mb_substr( $location, 0, 60 ) . '（用 menus-list 查）。' );
		}
		// 1.4.0 第五次審查 F1：選單名稱也不收會讀資料的短代碼（選單名稱會出現在導覽區塊、小工具標題）。
		$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $name, null, 'name' );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
		$id = wp_create_nav_menu( $name );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( '' !== $location ) {
			$assigned              = get_nav_menu_locations();
			$assigned[ $location ] = (int) $id;
			set_theme_mod( 'nav_menu_locations', $assigned );
		}
		return [
			'message'  => '已建立選單 #' . (int) $id . '「' . $name . '」' . ( '' !== $location ? '，指派到 ' . $location : '' ) . '。',
			'menu_id'  => (int) $id,
			'location' => $location,
		];
	}

	/**
	 * menu-item-add。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function add_item( $input = null ) {
		$menu = self::menu( $input );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		$input = is_array( $input ) ? $input : [];
		$type  = (string) ( $input['type'] ?? 'custom' );
		$args  = [
			'menu-item-type'        => $type,
			'menu-item-title'       => (string) ( $input['title'] ?? '' ),
			'menu-item-status'      => 'publish',
			'menu-item-parent-id'   => (int) ( $input['parent_id'] ?? 0 ),
			'menu-item-position'    => (int) ( $input['position'] ?? 0 ),
			'menu-item-target'      => (string) ( $input['target'] ?? '' ),
			'menu-item-classes'     => sanitize_text_field( (string) ( $input['classes'] ?? '' ) ),
			'menu-item-attr-title'  => (string) ( $input['attr_title'] ?? '' ),
			'menu-item-description' => (string) ( $input['description'] ?? '' ),
		];
		$check = self::fill_target( $args, $input, $type );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$parent = self::check_parent( (int) $args['menu-item-parent-id'], (int) $menu->term_id, 0 );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$unsafe = self::html_check( $input, null );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$id = wp_update_nav_menu_item( (int) $menu->term_id, 0, wp_slash( $args ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$item = wp_setup_nav_menu_item( get_post( (int) $id ) );
		return [
			'message' => '已在選單 #' . $menu->term_id . ' 加入項目 #' . (int) $id . '「' . $item->title . '」。',
			'item'    => self::item_data( $item ),
		] + ( [] !== $unsafe ? [ 'warnings' => $unsafe ] : [] );
	}

	/**
	 * 選單項目的文字欄位（title、attr_title、description）的不安全 HTML 檢查（0.3.0-beta.9，YSHtmlGuard；
	 * 選單標題前台原樣輸出 HTML）。只看這次送來的欄位；改既有項目時跟原值比，原本就有的只警告。
	 *
	 * @param array<string, mixed>       $input 輸入。
	 * @param array<string, string>|null $old   原值（新增時 null）。
	 * @return string[]|\WP_Error 警告。
	 */
	private static function html_check( array $input, ?array $old ) {
		$fields = [];
		$olds   = [];
		foreach ( [ 'title', 'attr_title', 'description' ] as $key ) {
			if ( array_key_exists( $key, $input ) && is_scalar( $input[ $key ] ) ) {
				$fields[ $key ] = (string) $input[ $key ];
				$olds[ $key ]   = (string) ( $old[ $key ] ?? '' );
			}
		}
		return [] === $fields ? [] : YSHtmlGuard::check_value( $fields, null === $old ? null : $olds, '選單項目' );
	}

	/**
	 * menu-item-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_item( $input = null ) {
		$found = self::item( YSPermission::int_arg( $input, 'item_id' ) );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$input    = is_array( $input ) ? $input : [];
		$args     = self::item_args( $found['item'] );
		$url_warn = [];
		$map      = [
			'title'       => 'menu-item-title',
			'target'      => 'menu-item-target',
			'attr_title'  => 'menu-item-attr-title',
			'description' => 'menu-item-description',
		];
		foreach ( $map as $key => $field ) {
			if ( array_key_exists( $key, $input ) ) {
				$args[ $field ] = (string) $input[ $key ];
			}
		}
		if ( array_key_exists( 'classes', $input ) ) {
			$args['menu-item-classes'] = sanitize_text_field( (string) $input['classes'] );
		}
		if ( array_key_exists( 'url', $input ) ) {
			if ( 'custom' !== $args['menu-item-type'] ) {
				return new \WP_Error( 'ys_mcp_menu_url_type', '只有自訂網址（custom）項目能改網址；指向內容的項目網址跟著內容走。' );
			}
			$url = self::clean_url( (string) $input['url'], (string) ( $args['menu-item-url'] ?? '' ), $url_warn );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			$args['menu-item-url'] = $url;
		}
		if ( array_key_exists( 'parent_id', $input ) ) {
			$parent = self::check_parent( (int) $input['parent_id'], $found['menu_id'], (int) $found['item']->ID );
			if ( is_wp_error( $parent ) ) {
				return $parent;
			}
			$args['menu-item-parent-id'] = (int) $input['parent_id'];
		}
		$changed = array_values( array_diff( array_keys( $input ), [ 'item_id' ] ) );
		if ( [] === $changed ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '沒有要修改的欄位。' );
		}
		$unsafe = self::html_check(
			$input,
			[
				'title'       => (string) $found['item']->post_title,
				'attr_title'  => (string) $found['item']->attr_title,
				'description' => (string) $found['item']->description,
			]
		);
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$unsafe = array_values( array_unique( array_merge( (array) $unsafe, (array) $url_warn ) ) );
		$id     = wp_update_nav_menu_item( $found['menu_id'], (int) $found['item']->ID, wp_slash( $args ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$item = wp_setup_nav_menu_item( get_post( (int) $found['item']->ID ) );
		return [
			'message' => '已修改選單項目 #' . (int) $item->ID . '：' . implode( '、', $changed ) . '。',
			'item'    => self::item_data( $item ),
		] + ( [] !== $unsafe ? [ 'warnings' => $unsafe ] : [] );
	}

	/**
	 * menu-items-reorder。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function reorder( $input = null ) {
		$menu = self::menu( $input );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		$items = wp_get_nav_menu_items( $menu->term_id, [ 'post_status' => 'publish,draft' ] );
		$by_id = [];
		foreach ( is_array( $items ) ? $items : [] as $item ) {
			$by_id[ (int) $item->ID ] = $item;
		}
		$order = is_array( $input ) && is_array( $input['items'] ?? null ) ? $input['items'] : [];
		$ids   = array_map( static fn( $row ) => (int) ( $row['id'] ?? 0 ), $order );
		if ( count( $ids ) !== count( array_unique( $ids ) ) ) {
			return new \WP_Error( 'ys_mcp_menu_reorder', 'items 裡有重複的 ID。' );
		}
		$missing = array_diff( array_keys( $by_id ), $ids );
		$extra   = array_diff( $ids, array_keys( $by_id ) );
		if ( [] !== $missing || [] !== $extra ) {
			return new \WP_Error( 'ys_mcp_menu_reorder', 'items 要剛好是這個選單的全部項目' . ( [] !== $missing ? '（少了 ' . implode( '、', $missing ) . '）' : '' ) . ( [] !== $extra ? '（不屬於這個選單：' . implode( '、', $extra ) . '）' : '' ) . '。' );
		}
		$parents = [];
		foreach ( $order as $row ) {
			$id             = (int) $row['id'];
			$parents[ $id ] = array_key_exists( 'parent_id', $row ) ? (int) $row['parent_id'] : (int) $by_id[ $id ]->menu_item_parent;
			if ( $parents[ $id ] === $id || ( $parents[ $id ] > 0 && ! isset( $by_id[ $parents[ $id ] ] ) ) ) {
				return new \WP_Error( 'ys_mcp_menu_reorder', '項目 #' . $id . ' 的上層 #' . $parents[ $id ] . ' 不在這個選單裡（或是自己）。' );
			}
		}
		// 不能有循環。
		foreach ( array_keys( $parents ) as $id ) {
			$seen = [];
			$cur  = $id;
			while ( $cur > 0 ) {
				if ( isset( $seen[ $cur ] ) ) {
					return new \WP_Error( 'ys_mcp_menu_reorder', '上層關係形成循環（含項目 #' . $id . '）。' );
				}
				$seen[ $cur ] = true;
				$cur          = $parents[ $cur ] ?? 0;
			}
		}
		$position = 0;
		foreach ( $order as $row ) {
			$id   = (int) $row['id'];
			$args = self::item_args( $by_id[ $id ] );
			++$position;
			$args['menu-item-position']  = $position;
			$args['menu-item-parent-id'] = $parents[ $id ];
			$done                        = wp_update_nav_menu_item( (int) $menu->term_id, $id, wp_slash( $args ) );
			if ( is_wp_error( $done ) ) {
				return new \WP_Error( $done->get_error_code(), '排序到項目 #' . $id . ' 時失敗（前面的已經改了）：' . $done->get_error_message() );
			}
		}
		return [
			'message' => '已重新排序選單 #' . $menu->term_id . ' 的 ' . $position . ' 個項目。',
			'menu'    => self::get_menu( [ 'menu_id' => $menu->term_id ] ),
		];
	}

	/**
	 * menu-item-delete 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_item( $input = null ) {
		$found = self::item( YSPermission::int_arg( $input, 'item_id' ) );
		return is_wp_error( $found ) ? $found : true;
	}

	/**
	 * menu-item-delete 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete_item( $input = null ) {
		$found = self::item( YSPermission::int_arg( $input, 'item_id' ) );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$item     = $found['item'];
		$menu     = wp_get_nav_menu_object( $found['menu_id'] );
		$children = self::children( (int) $item->ID );
		return [
			'summary'  => sprintf( /* translators: %s: 名稱 */ __( '刪除選單項目「%s」', 'ys-mcp' ), mb_substr( (string) $item->title, 0, 60 ) ),
			'rows'     => [
				[ 'label' => __( '選單', 'ys-mcp' ), 'value' => $menu instanceof \WP_Term ? sprintf( /* translators: 1: 編號 2: 名稱 */ __( '#%1$s「%2$s」', 'ys-mcp' ), $found['menu_id'], $menu->name ) : '#' . $found['menu_id'] ],
				[ 'label' => __( '刪除的項目', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 名稱 3: 網址 */ __( '#%1$s「%2$s」→ %3$s', 'ys-mcp' ), (int) $item->ID, $item->title, $item->url ), 'tone' => 'danger' ],
				[ 'label' => __( '子項目', 'ys-mcp' ), 'value' => [] === $children ? __( '（無）', 'ys-mcp' ) : sprintf( /* translators: %s: 數量 */ __( '%s 個，改掛到上一層', 'ys-mcp' ), count( $children ) ), 'tone' => [] === $children ? 'normal' : 'warning' ],
			],
			'warnings' => [],
		];
	}

	/**
	 * menu-item-delete。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete_item( $input = null ) {
		$found = self::item( YSPermission::int_arg( $input, 'item_id' ) );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$item   = $found['item'];
		$parent = (int) $item->menu_item_parent;
		$moved  = 0;
		foreach ( self::children( (int) $item->ID ) as $child_id ) {
			update_post_meta( $child_id, '_menu_item_menu_item_parent', (string) $parent );
			++$moved;
		}
		$done = wp_delete_post( (int) $item->ID, true );
		if ( ! $done ) {
			return new \WP_Error( 'ys_mcp_menu_item_delete_failed', '無法刪除選單項目 #' . (int) $item->ID . '。' );
		}
		do_action( 'wp_update_nav_menu', $found['menu_id'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress 核心 hook（讓快取外掛清選單快取）
		return [
			'message' => '已刪除選單項目 #' . (int) $item->ID . '「' . $item->title . '」' . ( $moved > 0 ? '，' . $moved . ' 個子項目改掛到上一層' : '' ) . '。',
			'item_id' => (int) $item->ID,
			'deleted' => true,
		];
	}

	/**
	 * menu-location-set。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function set_location( $input = null ) {
		$location = YSPostTools::str_arg( $input, 'location' );
		if ( ! array_key_exists( $location, get_registered_nav_menus() ) ) {
			return new \WP_Error( 'ys_mcp_menu_location', '主題沒有這個選單位置：' . mb_substr( $location, 0, 60 ) . '（用 menus-list 查）。' );
		}
		$menu_id = YSPermission::int_arg( $input, 'menu_id' );
		if ( $menu_id > 0 && ! wp_get_nav_menu_object( $menu_id ) ) {
			return new \WP_Error( 'ys_mcp_menu_not_found', '找不到選單 #' . $menu_id . '。' );
		}
		$assigned = get_nav_menu_locations();
		if ( $menu_id > 0 ) {
			$assigned[ $location ] = $menu_id;
		} else {
			unset( $assigned[ $location ] );
		}
		set_theme_mod( 'nav_menu_locations', $assigned );
		return [
			'message'  => $menu_id > 0 ? '已把選單 #' . $menu_id . ' 指派到 ' . $location . '。' : '已取消 ' . $location . ' 的選單指派。',
			'location' => $location,
			'menu_id'  => $menu_id,
		];
	}

	/**
	 * menu-delete 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_menu( $input = null ) {
		$menu = self::menu( $input );
		return is_wp_error( $menu ) ? $menu : true;
	}

	/**
	 * menu-delete 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete_menu( $input = null ) {
		$menu = self::menu( $input );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		$locations = array_keys( array_filter( get_nav_menu_locations(), static fn( $id ) => (int) $id === (int) $menu->term_id ) );
		return [
			'summary'  => sprintf( /* translators: 1: 名稱 2: 數量 */ __( '刪除選單「%1$s」（%2$s 個項目）', 'ys-mcp' ), mb_substr( $menu->name, 0, 60 ), (int) $menu->count ),
			'rows'     => [
				[ 'label' => __( '刪除的選單', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 編號 2: 名稱 */ __( '#%1$s「%2$s」', 'ys-mcp' ), $menu->term_id, $menu->name ), 'tone' => 'danger' ],
				[ 'label' => __( '一起刪除的項目', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 數量 */ __( '%s 個', 'ys-mcp' ), (int) $menu->count ) ],
				[ 'label' => __( '目前指派的位置', 'ys-mcp' ), 'value' => [] === $locations ? __( '（無）', 'ys-mcp' ) : implode( __( '、', 'ys-mcp' ), $locations ), 'tone' => [] === $locations ? 'normal' : 'warning' ],
			],
			'warnings' => [] === $locations ? [] : [ __( '這個選單正顯示在網站上，刪掉後那些位置會變成空的。', 'ys-mcp' ) ],
		];
	}

	/**
	 * menu-delete。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete_menu( $input = null ) {
		$menu = self::menu( $input );
		if ( is_wp_error( $menu ) ) {
			return $menu;
		}
		$done = wp_delete_nav_menu( $menu->term_id );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		if ( ! $done ) {
			return new \WP_Error( 'ys_mcp_menu_delete_failed', '無法刪除選單 #' . $menu->term_id . '。' );
		}
		return [
			'message' => '已刪除選單 #' . $menu->term_id . '「' . $menu->name . '」。',
			'menu_id' => (int) $menu->term_id,
			'deleted' => true,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 新項目指向的目標（custom 網址、post_type、taxonomy）。
	 *
	 * @param array<string, mixed> $args  wp_update_nav_menu_item 參數（會被補上）。
	 * @param array<string, mixed> $input 輸入。
	 * @param string               $type  類型。
	 * @return true|\WP_Error
	 */
	private static function fill_target( array &$args, array $input, string $type ) {
		if ( 'custom' === $type ) {
			$url = self::clean_url( (string) ( $input['url'] ?? '' ) );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			if ( '' === trim( (string) $args['menu-item-title'] ) ) {
				return new \WP_Error( 'ys_mcp_menu_title', '自訂網址項目要給 title。' );
			}
			$args['menu-item-url'] = $url;
			return true;
		}
		$object    = (string) ( $input['object'] ?? '' );
		$object_id = (int) ( $input['object_id'] ?? 0 );
		if ( 'post_type' === $type ) {
			$post = $object_id > 0 ? get_post( $object_id ) : null;
			if ( ! $post instanceof \WP_Post || ( '' !== $object && $post->post_type !== $object ) || ! is_post_type_viewable( $post->post_type ) || YSPostTools::is_restricted_type( $post->post_type ) || ! current_user_can( 'read_post', $post->ID ) ) {
				return new \WP_Error( 'ys_mcp_menu_object', '找不到可以放進選單的內容 #' . $object_id . '（要是前台看得到的類型）。' );
			}
			$args['menu-item-object']    = $post->post_type;
			$args['menu-item-object-id'] = $post->ID;
			return true;
		}
		$tax  = get_taxonomy( $object );
		$term = $tax instanceof \WP_Taxonomy && $object_id > 0 ? get_term( $object_id, $object ) : null;
		if ( ! $term instanceof \WP_Term || ! $tax->public ) {
			return new \WP_Error( 'ys_mcp_menu_object', '找不到分類 ' . mb_substr( $object, 0, 40 ) . ' #' . $object_id . '（object 要給分類法，例 category）。' );
		}
		$args['menu-item-object']    = $object;
		$args['menu-item-object-id'] = (int) $term->term_id;
		return true;
	}

	/**
	 * 上層項目要在同一個選單、不能是自己或自己的子孫。
	 *
	 * @param int $parent_id 上層 ID。
	 * @param int $menu_id   選單 ID。
	 * @param int $self_id   自己（新增時 0）。
	 * @return true|\WP_Error
	 */
	private static function check_parent( int $parent_id, int $menu_id, int $self_id ) {
		if ( 0 === $parent_id ) {
			return true;
		}
		$found = self::item( $parent_id );
		if ( is_wp_error( $found ) || $found['menu_id'] !== $menu_id ) {
			return new \WP_Error( 'ys_mcp_menu_parent', '上層項目 #' . $parent_id . ' 不在這個選單裡。' );
		}
		$cur  = $parent_id;
		$seen = [];
		while ( $cur > 0 && ! isset( $seen[ $cur ] ) ) {
			if ( $cur === $self_id ) {
				return new \WP_Error( 'ys_mcp_menu_parent', '上層不能是自己或自己的子項目。' );
			}
			$seen[ $cur ] = true;
			$cur          = (int) get_post_meta( $cur, '_menu_item_menu_item_parent', true );
		}
		return true;
	}

	/**
	 * 直接子項目 ID。
	 *
	 * @param int $item_id 項目 ID。
	 * @return int[]
	 */
	private static function children( int $item_id ): array {
		$ids = get_posts(
			[
				'post_type'      => 'nav_menu_item',
				'post_status'    => 'any',
				'posts_per_page' => self::MAX_ITEMS,
				'fields'         => 'ids',
				'meta_key'       => '_menu_item_menu_item_parent', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => (string) $item_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		return array_map( 'intval', $ids );
	}
}
