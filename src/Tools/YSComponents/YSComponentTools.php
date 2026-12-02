<?php
/**
 * ys-components：八個唯讀工具（規格 §8.4）
 *
 * 使用處一律用 $wpdb 直查（不用 WP_Query：多語外掛的 pre_get_posts 會依語言排除文章）；
 * 預設只看已發佈，其他狀態要綁定帳號對該篇有 edit_post。輸出前去掉 Unicode 私用區字元。
 *
 * @package YangSheep\MCP\Tools\YSComponents
 */

namespace YangSheep\MCP\Tools\YSComponents;

use YangSheep\MCP\Tools\GreenShift\YSGsJson;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSComponentTools {

	/** 視為「版型切換」的字串屬性名。 */
	private const KIND_LIKE = [ 'kind', 'variant', 'layout', 'type', 'style' ];

	/** 使用處最多掃幾篇。 */
	private const USAGE_POST_LIMIT = 500;

	/* ───────────── 權限 ───────────── */

	/**
	 * edit_posts。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'edit_posts', '查看站上的自家元件' );
	}

	/**
	 * manage_options（讀外掛檔案）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_read_files( $input = null ) {
		unset( $input );
		return YSPermission::cap( 'manage_options', '讀取外掛裡的說明文件' );
	}

	/* ───────────── 工具 ───────────── */

	/**
	 * ys-components-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_plugins( $input = null ): array {
		unset( $input );
		$plugins  = YSComponentRegistry::plugins();
		$out      = [];
		$excluded = [];
		$empty    = [];
		foreach ( YSComponentRegistry::candidates() as $slug => $info ) {
			if ( ! is_array( $info ) ) {
				continue;
			}
			if ( '' !== (string) ( $info['excluded'] ?? '' ) ) {
				$excluded[] = [
					'slug'   => (string) $slug,
					'name'   => (string) ( $info['name'] ?? $slug ),
					'reason' => (string) $info['excluded'],
				];
				continue;
			}
			$p     = $plugins[ $slug ] ?? null;
			$count = null === $p ? 0 : count( $p['blocks'] ) + count( $p['shortcodes'] ) + count( $p['post_types'] ) + count( $p['taxonomies'] ) + count( $p['patterns'] );
			if ( 0 === $count ) {
				$empty[] = (string) $slug;
				continue;
			}
			$docs  = YSComponentRegistry::doc_tree( $p );
			$out[] = [
				'slug'             => (string) $slug,
				'name'             => (string) $p['name'],
				'version'          => (string) $p['version'],
				'text_domain'      => (string) $p['text_domain'],
				'block_namespaces' => $p['block_namespaces'],
				'counts'           => [
					'blocks'     => count( $p['blocks'] ),
					'shortcodes' => count( $p['shortcodes'] ),
					'post_types' => count( $p['post_types'] ),
					'taxonomies' => count( $p['taxonomies'] ),
					'patterns'   => count( $p['patterns'] ),
				],
				'has_docs'         => [] !== $docs['files'],
			];
		}
		return [
			'plugins'                   => $out,
			'excluded'                  => $excluded,
			'without_components'        => $empty,
			'note'                      => [] === $out ? '這站沒有啟用中的自家元件外掛。' : '組頁流程：ys-components-blocks-list → ys-components-block-get → ys-components-block-usages → 照站上寫法組區塊 → 用頁面寫入工具存成草稿。',
		];
	}

	/**
	 * ys-components-blocks-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function blocks_list( $input = null ): array {
		$input    = is_array( $input ) ? $input : [];
		$plugin   = strtolower( (string) ( $input['plugin'] ?? '' ) );
		$search   = (string) ( $input['search'] ?? '' );
		$per_page = max( 1, min( 100, (int) ( $input['per_page'] ?? 50 ) ) );
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$registry = \WP_Block_Type_Registry::get_instance();
		$items    = [];
		foreach ( YSComponentRegistry::plugins() as $slug => $p ) {
			if ( '' !== $plugin && $plugin !== $slug ) {
				continue;
			}
			foreach ( array_keys( $p['blocks'] ) as $name ) {
				$type = $registry->get_registered( $name );
				if ( ! $type instanceof \WP_Block_Type ) {
					continue;
				}
				if ( '' !== $search && false === stripos( $name . ' ' . $type->title . ' ' . $type->description, $search ) ) {
					continue;
				}
				$items[] = [
					'name'            => $name,
					'title'           => (string) $type->title,
					'description'     => (string) $type->description,
					'category'        => (string) $type->category,
					'plugin'          => (string) $slug,
					'dynamic'         => $type->is_dynamic(),
					'has_example'     => ! empty( $type->example ),
					'parent'          => $type->parent,
					'ancestor'        => $type->ancestor,
					'attribute_names' => array_keys( (array) $type->attributes ),
				];
			}
		}
		return [
			'total'    => count( $items ),
			'page'     => $page,
			'has_more' => count( $items ) > $page * $per_page,
			'items'    => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ),
		];
	}

	/**
	 * ys-components-block-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function block_get( $input = null ) {
		$name = is_array( $input ) ? (string) ( $input['name'] ?? '' ) : '';
		$slug = YSComponentRegistry::plugin_of_block( $name );
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( '' === $slug || ! $type instanceof \WP_Block_Type ) {
			return new \WP_Error( 'ys_mcp_comp_block_not_found', '站上的自家外掛沒有區塊 ' . mb_substr( $name, 0, 80 ) . '；先用 ys-components-blocks-list 查。' );
		}
		$info = YSComponentRegistry::plugins()[ $slug ];
		$json = YSComponentRegistry::block_json( $name );
		$def  = null !== $json ? $json : [
			'name'        => $name,
			'title'       => $type->title,
			'description' => $type->description,
			'category'    => $type->category,
			'attributes'  => $type->attributes,
			'supports'    => $type->supports,
			'example'     => $type->example,
			'parent'      => $type->parent,
			'ancestor'    => $type->ancestor,
		];
		/**
		 * 自家元件的使用說明（Markdown），給 AI 組頁用。例如 ys-acme/sec 的各種 kind 與各自要的欄位。
		 *
		 * @param string $docs   說明（預設空字串）。
		 * @param string $name   區塊名稱。
		 * @param string $plugin 外掛代稱。
		 */
		$docs        = (string) apply_filters( 'ys_mcp_component_docs', '', $name, $slug );
		$docs_source = '' !== $docs ? 'filter' : 'readme';
		if ( '' === $docs ) {
			$docs = YSComponentRegistry::readme_excerpt( $info, $name );
			if ( '' === $docs ) {
				$docs_source = 'none';
			}
		}
		$kind_attrs = self::kind_like_attributes( (array) $type->attributes );
		$usage      = [] !== $kind_attrs ? self::scan_usage( $name, 'publish' ) : null;
		$kind_like  = [];
		foreach ( $kind_attrs as $attr ) {
			$kind_like[ $attr ] = self::value_counts( (array) ( $usage['blocks'] ?? [] ), $attr );
		}
		return [
			'name'            => $name,
			'plugin'          => $slug,
			'source'          => null !== $json ? 'block.json' : 'registry',
			'dynamic'         => $type->is_dynamic(),
			'definition'      => $def,
			'markup_skeleton' => self::skeleton( $type ),
			'docs'            => YSComponentRegistry::strip_pua( $docs ),
			'docs_source'     => $docs_source,
			'kind_like'       => (object) $kind_like,
			'note'            => $type->is_dynamic() ? '動態區塊：HTML 由外掛產生，只要寫自閉合區塊註解加屬性。' : '靜態區塊：存檔內容含內部 HTML，請照 ys-components-block-usages 的真實寫法。',
		];
	}

	/**
	 * ys-components-block-usages。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function block_usages( $input = null ) {
		$input = is_array( $input ) ? $input : [];
		$name  = (string) ( $input['name'] ?? '' );
		$type  = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( '' === YSComponentRegistry::plugin_of_block( $name ) || ! $type instanceof \WP_Block_Type ) {
			return new \WP_Error( 'ys_mcp_comp_block_not_found', '站上的自家外掛沒有區塊 ' . mb_substr( $name, 0, 80 ) . '。' );
		}
		$status  = (string) ( $input['post_status'] ?? 'publish' );
		$status  = in_array( $status, [ 'publish', 'any' ], true ) ? $status : 'publish';
		$samples = max( 1, min( 5, (int) ( $input['samples_per_group'] ?? 2 ) ) );
		$group   = (string) ( $input['group_by'] ?? '' );
		if ( '' === $group ) {
			$kind  = self::kind_like_attributes( (array) $type->attributes );
			$group = $kind[0] ?? '';
		}
		$usage  = self::scan_usage( $name, $status );
		$groups = [];
		foreach ( $usage['blocks'] as $hit ) {
			$value = '' !== $group ? self::attr_key( $hit['attrs'][ $group ] ?? null ) : '(全部)';
			if ( ! isset( $groups[ $value ] ) ) {
				$groups[ $value ] = [
					'value'   => $value,
					'count'   => 0,
					'samples' => [],
				];
			}
			++$groups[ $value ]['count'];
			if ( count( $groups[ $value ]['samples'] ) < $samples ) {
				$groups[ $value ]['samples'][] = [
					'post_id' => $hit['post_id'],
					'title'   => $hit['title'],
					'markup'  => mb_strcut( YSComponentRegistry::strip_pua( $hit['markup'] ), 0, 3072 ),
				];
			}
		}
		uasort( $groups, static fn( $a, $b ) => $b['count'] <=> $a['count'] );
		return [
			'name'        => $name,
			'group_by'    => $group,
			'post_status' => $status,
			'total_posts' => $usage['posts'],
			'total_uses'  => count( $usage['blocks'] ),
			'truncated'   => $usage['truncated'],
			'groups'      => array_values( $groups ),
		];
	}

	/**
	 * ys-components-shortcodes-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function shortcodes_list( $input = null ): array {
		global $wpdb;
		$plugin = strtolower( is_array( $input ) ? (string) ( $input['plugin'] ?? '' ) : '' );
		$items  = [];
		foreach ( YSComponentRegistry::plugins() as $slug => $p ) {
			if ( '' !== $plugin && $plugin !== $slug ) {
				continue;
			}
			foreach ( $p['shortcodes'] as $tag => $sc ) {
				$used    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_content LIKE %s", '%' . $wpdb->esc_like( '[' . $tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$items[] = [
					'tag'        => (string) $tag,
					'plugin'     => (string) $slug,
					'callback'   => $sc['callback'],
					'file'       => $sc['file'],
					'attributes' => $sc['attributes'],
					'used_posts' => $used,
				];
			}
		}
		return [
			'total' => count( $items ),
			'items' => $items,
			'note'  => '短代碼放進 core/shortcode 區塊：<!-- wp:shortcode -->[tag attr="…"]<!-- /wp:shortcode -->。attributes 是從原始碼找出的，找不到時為 null。',
		];
	}

	/**
	 * ys-components-post-types-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function post_types_list( $input = null ): array {
		$plugin = strtolower( is_array( $input ) ? (string) ( $input['plugin'] ?? '' ) : '' );
		$types  = [];
		$taxes  = [];
		foreach ( YSComponentRegistry::plugins() as $slug => $p ) {
			if ( '' !== $plugin && $plugin !== $slug ) {
				continue;
			}
			foreach ( $p['post_types'] as $name ) {
				$obj = get_post_type_object( $name );
				if ( ! $obj instanceof \WP_Post_Type ) {
					continue;
				}
				$counts  = wp_count_posts( $name );
				$types[] = [
					'name'         => $name,
					'plugin'       => (string) $slug,
					'label'        => (string) $obj->label,
					'public'       => (bool) $obj->public,
					'show_in_rest' => (bool) $obj->show_in_rest,
					'hierarchical' => (bool) $obj->hierarchical,
					'supports'     => array_keys( (array) get_all_post_type_supports( $name ) ),
					'has_archive'  => $obj->has_archive,
					'rewrite'      => is_array( $obj->rewrite ) ? ( $obj->rewrite['slug'] ?? null ) : $obj->rewrite,
					'counts'       => [
						'publish' => (int) ( $counts->publish ?? 0 ),
						'draft'   => (int) ( $counts->draft ?? 0 ),
						'private' => (int) ( $counts->private ?? 0 ),
					],
					'taxonomies'   => array_values( get_object_taxonomies( $name, 'names' ) ),
				];
			}
			foreach ( $p['taxonomies'] as $name ) {
				$obj = get_taxonomy( $name );
				if ( ! $obj instanceof \WP_Taxonomy ) {
					continue;
				}
				$count   = wp_count_terms( [ 'taxonomy' => $name, 'hide_empty' => false ] );
				$taxes[] = [
					'name'         => $name,
					'plugin'       => (string) $slug,
					'label'        => (string) $obj->label,
					'hierarchical' => (bool) $obj->hierarchical,
					'public'       => (bool) $obj->public,
					'show_in_rest' => (bool) $obj->show_in_rest,
					'object_type'  => array_values( (array) $obj->object_type ),
					'term_count'   => is_wp_error( $count ) ? 0 : (int) $count,
				];
			}
		}
		return [
			'post_types' => $types,
			'taxonomies' => $taxes,
			'note'       => '新增或修改這些內容用核心包的文章工具（post-create、post-update）；show_in_rest=false 的類型也能用（直接走 PHP API）。',
		];
	}

	/**
	 * ys-components-patterns-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function patterns_list( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$plugin = strtolower( (string) ( $input['plugin'] ?? '' ) );
		$only   = (string) ( $input['name'] ?? '' );
		$reg    = class_exists( '\WP_Block_Patterns_Registry' ) ? \WP_Block_Patterns_Registry::get_instance() : null;
		$items  = [];
		foreach ( YSComponentRegistry::plugins() as $slug => $p ) {
			if ( '' !== $plugin && $plugin !== $slug ) {
				continue;
			}
			foreach ( array_keys( $p['patterns'] ) as $name ) {
				if ( '' !== $only && $only !== $name ) {
					continue;
				}
				$pattern = null !== $reg ? $reg->get_registered( $name ) : null;
				if ( ! is_array( $pattern ) ) {
					continue;
				}
				$item = [
					'name'           => $name,
					'plugin'         => (string) $slug,
					'title'          => (string) ( $pattern['title'] ?? '' ),
					'description'    => (string) ( $pattern['description'] ?? '' ),
					'categories'     => (array) ( $pattern['categories'] ?? [] ),
					'block_types'    => (array) ( $pattern['blockTypes'] ?? [] ),
					'viewport_width' => isset( $pattern['viewportWidth'] ) ? (int) $pattern['viewportWidth'] : null,
				];
				if ( '' !== $only ) {
					$content         = YSComponentRegistry::strip_pua( (string) ( $pattern['content'] ?? '' ) );
					$item['content'] = mb_strcut( $content, 0, 30720 );
					$item['truncated'] = strlen( $content ) > 30720;
				}
				$items[] = $item;
			}
		}
		if ( '' !== $only && [] === $items ) {
			return new \WP_Error( 'ys_mcp_comp_pattern_not_found', '自家外掛沒有版型 ' . mb_substr( $only, 0, 80 ) . '。' );
		}
		return [
			'total' => count( $items ),
			'items' => $items,
		];
	}

	/**
	 * ys-components-plugin-files：檔案樹或單一文件。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function plugin_files( $input = null ) {
		$input  = is_array( $input ) ? $input : [];
		$plugin = strtolower( (string) ( $input['plugin'] ?? '' ) );
		$info   = YSComponentRegistry::plugins()[ $plugin ] ?? null;
		if ( null === $info ) {
			return new \WP_Error( 'ys_mcp_comp_plugin_not_found', '沒有這個自家元件外掛：' . mb_substr( $plugin, 0, 60 ) . '（用 ys-components-list 查代稱；產品型外掛不開放）。' );
		}
		$path = (string) ( $input['path'] ?? '' );
		if ( '' === $path ) {
			$tree = YSComponentRegistry::doc_tree( $info );
			return [
				'plugin'      => $plugin,
				'files'       => $tree['files'],
				'other_files' => $tree['other_files'],
				'note'        => '只能讀 .md、.txt、.json（不含像金鑰的檔名），單檔 200 KB 以內。不要修改外掛檔案。',
			];
		}
		if ( '' === (string) $info['dir'] ) {
			return new \WP_Error( 'ys_mcp_comp_bad_path', '這是單檔外掛，沒有說明文件可讀。' );
		}
		$abs = YSComponentRegistry::safe_doc_path( (string) $info['dir'], $path );
		if ( is_wp_error( $abs ) ) {
			return $abs;
		}
		return [
			'plugin'  => $plugin,
			'path'    => YSComponentRegistry::relative( $abs, $info ),
			'content' => YSComponentRegistry::read_doc( $abs ), // 內容裡的秘密遮蔽
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 找區塊在站上的使用處。
	 *
	 * @param string $name   區塊名。
	 * @param string $status publish 或 any（any 只算綁定帳號能編輯的）。
	 * @return array{posts: int, truncated: bool, blocks: array<int, array<string, mixed>>}
	 */
	private static function scan_usage( string $name, string $status ): array {
		global $wpdb;
		$like   = '%' . $wpdb->esc_like( '<!-- wp:' . $name . ' ' ) . '%';
		$where  = 'publish' === $status ? "post_status = 'publish'" : "post_status NOT IN ('trash','auto-draft','inherit')";
		// 交易類型與不公開的類型（可能是表單個資）不算使用處（0.2.0-beta.3）。
		[ $not_in, $types ] = \YangSheep\MCP\Tools\Core\YSPostTools::restricted_types_sql();
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_content, post_status FROM {$wpdb->posts} WHERE {$where} AND post_type NOT IN ('revision','customize_changeset'){$not_in} AND post_content LIKE %s ORDER BY ID LIMIT %d", array_merge( $types, [ $like, self::USAGE_POST_LIMIT + 1 ] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where 是固定字串，$not_in 只有佔位符。
		$rows   = (array) $rows;
		$trunc  = count( $rows ) > self::USAGE_POST_LIMIT;
		$rows   = array_slice( $rows, 0, self::USAGE_POST_LIMIT );
		$blocks = [];
		$posts  = 0;
		foreach ( $rows as $row ) {
			if ( \YangSheep\MCP\Tools\Core\YSPostTools::is_restricted_type( (string) $row->post_type ) ) {
				continue;
			}
			if ( 'publish' !== $row->post_status && ! current_user_can( 'edit_post', (int) $row->ID ) ) {
				continue;
			}
			// parse_blocks 會把屬性裡的 {} 變成 []；依原文還原後再序列化，回給 AI 的範例才不會教它把物件寫成陣列。
			$content = (string) $row->post_content;
			$found   = self::find_blocks( YSGsJson::restore_blocks( parse_blocks( $content ), $content ), $name );
			if ( [] === $found ) {
				continue;
			}
			++$posts;
			foreach ( $found as $block ) {
				$blocks[] = [
					'post_id' => (int) $row->ID,
					'title'   => (string) $row->post_title,
					'attrs'   => (array) $block['attrs'],
					'markup'  => serialize_block( $block ),
				];
			}
		}
		return [
			'posts'     => $posts,
			'truncated' => $trunc,
			'blocks'    => $blocks,
		];
	}

	/**
	 * 遞迴找區塊。
	 *
	 * @param array<int, array<string, mixed>> $blocks 區塊。
	 * @param string                           $name   名稱。
	 * @return array<int, array<string, mixed>>
	 */
	private static function find_blocks( array $blocks, string $name ): array {
		$out = [];
		foreach ( $blocks as $block ) {
			if ( ( $block['blockName'] ?? '' ) === $name ) {
				$out[] = $block;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				foreach ( self::find_blocks( $block['innerBlocks'], $name ) as $inner ) {
					$out[] = $inner;
				}
			}
		}
		return $out;
	}

	/**
	 * 版型切換類的字串屬性。
	 *
	 * @param array<string, mixed> $attributes 屬性定義。
	 * @return string[]
	 */
	private static function kind_like_attributes( array $attributes ): array {
		$out = [];
		foreach ( self::KIND_LIKE as $key ) {
			if ( isset( $attributes[ $key ] ) && 'string' === ( $attributes[ $key ]['type'] ?? '' ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * 某屬性的值與次數。
	 *
	 * @param array<int, array<string, mixed>> $blocks 使用處。
	 * @param string                           $attr   屬性。
	 * @return array<string, int>
	 */
	private static function value_counts( array $blocks, string $attr ): array {
		$out = [];
		foreach ( $blocks as $hit ) {
			$key         = self::attr_key( $hit['attrs'][ $attr ] ?? null );
			$out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
		}
		arsort( $out );
		return $out;
	}

	/**
	 * 屬性值當分組鍵。
	 *
	 * @param mixed $value 值。
	 */
	private static function attr_key( $value ): string {
		if ( null === $value ) {
			return '(預設)';
		}
		return is_scalar( $value ) ? mb_substr( (string) $value, 0, 60 ) : '(複合值)';
	}

	/**
	 * 區塊註解骨架：example 的屬性，沒有就用有預設值的屬性。
	 *
	 * @param \WP_Block_Type $type 區塊。
	 */
	private static function skeleton( \WP_Block_Type $type ): string {
		$attrs = [];
		if ( is_array( $type->example ) && isset( $type->example['attributes'] ) && is_array( $type->example['attributes'] ) ) {
			$attrs = $type->example['attributes'];
		} else {
			foreach ( (array) $type->attributes as $key => $def ) {
				if ( is_array( $def ) && array_key_exists( 'default', $def ) && 'lock' !== $key ) {
					$attrs[ $key ] = $def['default'];
				}
			}
		}
		// block.json 是用 json_decode( …, true ) 讀的，type=object 的預設值 {} 會變成 []；照屬性定義換回物件。
		foreach ( $attrs as $key => $value ) {
			$def = $type->attributes[ $key ] ?? null;
			if ( is_array( $def ) && 'object' === ( $def['type'] ?? null ) && is_array( $value ) && ( [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) ) ) {
				$attrs[ $key ] = (object) $value;
			}
		}
		$json = [] === $attrs ? '' : ' ' . serialize_block_attributes( $attrs );
		if ( $type->is_dynamic() ) {
			return '<!-- wp:' . $type->name . $json . ' /-->';
		}
		return '<!-- wp:' . $type->name . $json . ' -->' . "\n" . '（內部 HTML，照 ys-components-block-usages 的寫法）' . "\n" . '<!-- /wp:' . $type->name . ' -->';
	}
}
