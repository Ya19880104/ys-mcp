<?php
/**
 * core：分類與標籤的寫入（建立、修改、刪除、指定給文章；v0.2）
 *
 * 只開放「掛在開放類型上」的分類法（YSPostTools::allowed_post_types()）：商品分類等交易相關的分類法只能用 terms-list 讀。
 * 能力照 WordPress 的分類法能力：manage_terms（建立）、edit_term／delete_term（逐項）、assign_terms（指定）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSTermWriteTools {

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$taxonomy = [
			'type'        => 'string',
			'description' => '分類法（category、post_tag 或掛在開放類型上的自訂分類法）。',
		];
		$term_id  = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '項目 ID（terms-list）。',
		];
		return [
			'terms-assign' => [
				'label'        => '指定分類或標籤給文章',
				'description'  => '把某個分類法的項目指定給一篇內容。mode=replace（整份取代，預設）、append（加上）、remove（拿掉）。terms 給 ID；非階層式分類法（例如標籤）也可以給名稱，不存在時會新建。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'  => [ 'type' => 'integer', 'minimum' => 1, 'description' => '文章或頁面 ID。' ],
						'taxonomy' => $taxonomy,
						'terms'    => [
							'type'     => 'array',
							'items'    => [ 'type' => [ 'integer', 'string' ] ],
							'maxItems' => 100,
						],
						'mode'     => [ 'type' => 'string', 'enum' => [ 'replace', 'append', 'remove' ], 'default' => 'replace' ],
					],
					'required'             => [ 'post_id', 'taxonomy', 'terms' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'assign' ],
				'permission'   => [ self::class, 'can_assign' ],
			],
			'term-create'  => [
				'label'        => '建立分類或標籤',
				'description'  => '在某個分類法建立新項目（名稱、代稱、上層、描述）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'taxonomy'    => $taxonomy,
						'name'        => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
						'slug'        => [ 'type' => 'string', 'maxLength' => 200 ],
						'parent'      => [ 'type' => 'integer', 'minimum' => 0, 'description' => '上層項目 ID（只有階層式分類法）。' ],
						'description' => [ 'type' => 'string', 'maxLength' => 5000 ],
					],
					'required'             => [ 'taxonomy', 'name' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'create' ],
				'permission'   => [ self::class, 'can_create' ],
			],
			'term-update'  => [
				'label'        => '修改分類或標籤',
				'description'  => '修改項目的名稱、代稱、上層、描述（只改有送來的欄位）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'taxonomy'    => $taxonomy,
						'term_id'     => $term_id,
						'name'        => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
						'slug'        => [ 'type' => 'string', 'maxLength' => 200 ],
						'parent'      => [ 'type' => 'integer', 'minimum' => 0 ],
						'description' => [ 'type' => 'string', 'maxLength' => 5000 ],
					],
					'required'             => [ 'taxonomy', 'term_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update' ],
				'permission'   => [ self::class, 'can_edit' ],
			],
			'term-delete'  => [
				'label'        => '刪除分類或標籤',
				'description'  => '刪除一個項目（文章不會被刪，只是不再屬於它；子項目改掛到上一層）。預設分類不能刪。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'taxonomy' => $taxonomy,
						'term_id'  => $term_id,
					],
					'required'             => [ 'taxonomy', 'term_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'delete' ],
				'permission'   => [ self::class, 'can_delete' ],
				'validate'     => [ self::class, 'validate_delete' ],
				'preview'      => [ self::class, 'preview_delete' ],
			],
		];
	}

	/**
	 * 可以寫的分類法：掛在開放類型上、有後台介面、不是結構性分類法。
	 *
	 * @return string[]
	 */
	public static function writable_taxonomies(): array {
		$out = [];
		foreach ( get_object_taxonomies( YSPostTools::allowed_post_types(), 'objects' ) as $tax ) {
			if ( $tax instanceof \WP_Taxonomy && $tax->show_ui && ! in_array( $tax->name, [ 'nav_menu', 'wp_theme', 'wp_template_part_area', 'link_category', 'wp_pattern_category' ], true ) ) {
				$out[] = $tax->name;
			}
		}
		return array_values( array_intersect( $out, YSTermTools::allowed_taxonomies() ) );
	}

	/**
	 * 取可寫的分類法物件。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Taxonomy|\WP_Error
	 */
	public static function taxonomy( $input ) {
		$name = YSPostTools::str_arg( $input, 'taxonomy' );
		$tax  = in_array( $name, self::writable_taxonomies(), true ) ? get_taxonomy( $name ) : false;
		if ( ! $tax instanceof \WP_Taxonomy ) {
			return new \WP_Error( 'ys_mcp_taxonomy_not_allowed', '這個分類法不存在或不能用 YS MCP 寫入：' . mb_substr( $name, 0, 40 ) . '。可寫的：' . implode( '、', self::writable_taxonomies() ) . '。' );
		}
		return $tax;
	}

	/**
	 * 取項目（要屬於這個分類法）。
	 *
	 * @param mixed        $input 輸入。
	 * @param \WP_Taxonomy $tax   分類法。
	 * @return \WP_Term|\WP_Error
	 */
	private static function term( $input, \WP_Taxonomy $tax ) {
		$id   = YSPermission::int_arg( $input, 'term_id' );
		$term = $id > 0 ? get_term( $id, $tax->name ) : null;
		if ( ! $term instanceof \WP_Term ) {
			return new \WP_Error( 'ys_mcp_term_not_found', $tax->labels->singular_name . ' #' . $id . ' 不存在（先用 terms-list 找 ID）。' );
		}
		return $term;
	}

	/* ───────────── 權限 ───────────── */

	/**
	 * terms-assign：edit_post＋assign_terms，而且這個分類法掛在這篇的類型上。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_assign( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		$check = YSPermission::object_cap( 'edit_post', $post->ID, '編輯這篇內容' );
		if ( true !== $check ) {
			return $check;
		}
		$check = YSPermission::cap( $tax->cap->assign_terms, '指定' . $tax->labels->name );
		if ( true !== $check ) {
			return $check;
		}
		// 用名稱新建項目時還要 manage_terms（在 assign 裡遇到才檢查）。
		return true;
	}

	/**
	 * term-create：manage_terms。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_create( $input = null ) {
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		return YSPermission::cap( $tax->cap->manage_terms, '建立' . $tax->labels->name );
	}

	/**
	 * term-update：edit_term。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit( $input = null ) {
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		$term = self::term( $input, $tax );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		return YSPermission::object_cap( 'edit_term', $term->term_id, '修改' . $tax->labels->singular_name );
	}

	/**
	 * term-delete：delete_term。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_delete( $input = null ) {
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		$term = self::term( $input, $tax );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		return YSPermission::object_cap( 'delete_term', $term->term_id, '刪除' . $tax->labels->singular_name );
	}

	/* ───────────── 執行 ───────────── */

	/**
	 * terms-assign。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function assign( $input = null ) {
		$post = YSPostTools::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		if ( ! is_object_in_taxonomy( $post->post_type, $tax->name ) ) {
			return new \WP_Error( 'ys_mcp_taxonomy_not_supported', $post->post_type . ' 沒有使用分類法 ' . $tax->name . '。' );
		}
		$mode  = YSPostTools::str_arg( $input, 'mode', 'replace' );
		$terms = is_array( $input ) && is_array( $input['terms'] ?? null ) ? $input['terms'] : [];
		$ids   = [];
		$new   = [];
		foreach ( $terms as $item ) {
			if ( is_int( $item ) || ( is_string( $item ) && ctype_digit( $item ) ) ) {
				$term = get_term( (int) $item, $tax->name );
				if ( ! $term instanceof \WP_Term ) {
					return new \WP_Error( 'ys_mcp_term_not_found', $tax->labels->singular_name . ' #' . (int) $item . ' 不存在。' );
				}
				$ids[] = (int) $term->term_id;
				continue;
			}
			$name = trim( (string) $item );
			if ( '' === $name ) {
				continue;
			}
			if ( $tax->hierarchical ) {
				return new \WP_Error( 'ys_mcp_term_by_id', $tax->labels->name . ' 是階層式的，請給 ID（用 terms-list 或 term-create）。' );
			}
			$found = get_term_by( 'name', $name, $tax->name );
			if ( $found instanceof \WP_Term ) {
				$ids[] = (int) $found->term_id;
				continue;
			}
			if ( 'remove' === $mode ) {
				continue;
			}
			if ( ! current_user_can( $tax->cap->manage_terms ) ) {
				return YSPermission::deny( $tax->cap->manage_terms, '新建' . $tax->labels->singular_name . '「' . mb_substr( $name, 0, 40 ) . '」' );
			}
			// 0.3.0-beta.10：用名稱新建的項目也跑不安全 HTML 檢查（同 term-create）；wp_insert_term 會拿掉反斜線，先加回去（存進去的就是送來的樣子）。
			$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_document( mb_substr( $name, 0, 200 ), '', 'terms' );
			if ( is_wp_error( $unsafe ) ) {
				return $unsafe;
			}
			// 0.3.0-beta.12：名稱也看危險網址（同 rest-request 的分類項目）：core/term-data 綁定會把名稱放進 core/button 的 url。
			$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_value( mb_substr( $name, 0, 200 ), null, 'terms', false, 0 );
			if ( is_wp_error( $unsafe ) ) {
				return $unsafe;
			}
			$made = wp_insert_term( wp_slash( mb_substr( $name, 0, 200 ) ), $tax->name );
			if ( is_wp_error( $made ) ) {
				return $made;
			}
			$ids[] = (int) $made['term_id'];
			$new[] = $name;
		}
		$ids = array_values( array_unique( $ids ) );
		if ( 'remove' === $mode ) {
			$result = wp_remove_object_terms( $post->ID, $ids, $tax->name );
		} else {
			$result = wp_set_object_terms( $post->ID, $ids, $tax->name, 'append' === $mode );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$now = wp_get_object_terms( $post->ID, $tax->name, [ 'fields' => 'id=>name' ] );
		return [
			'message'  => '已更新 #' . $post->ID . ' 的' . $tax->labels->name . '（' . $mode . '）' . ( [] !== $new ? '，新建：' . implode( '、', $new ) : '' ) . '。',
			'post_id'  => $post->ID,
			'taxonomy' => $tax->name,
			'terms'    => is_wp_error( $now ) ? [] : array_map(
				static fn( $id, $name ) => [
					'id'   => (int) $id,
					'name' => (string) $name,
				],
				array_keys( $now ),
				array_values( $now )
			),
		];
	}

	/**
	 * term-create。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create( $input = null ) {
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		$args = self::term_args( $input, $tax, 0 );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		$name = trim( YSPostTools::str_arg( $input, 'name' ) );
		// 0.3.0-beta.10：wp_insert_term 會對名稱與描述 wp_unslash（`o\nerror` 會變成 onerror），先 wp_slash：存進去的就是檢查過的樣子。
		$made = wp_insert_term( wp_slash( $name ), $tax->name, wp_slash( $args ) );
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$term = get_term( (int) $made['term_id'], $tax->name );
		return [
			'message' => '已建立' . $tax->labels->singular_name . ' #' . (int) $made['term_id'] . '「' . $name . '」。',
			'term'    => $term instanceof \WP_Term ? self::term_data( $term ) : [ 'id' => (int) $made['term_id'] ],
		];
	}

	/**
	 * term-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		$term = self::term( $input, $tax );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		$args = self::term_args( $input, $tax, $term->term_id );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		if ( is_array( $input ) && array_key_exists( 'name', $input ) ) {
			$args['name'] = trim( (string) $input['name'] );
		}
		if ( [] === $args ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '沒有要修改的欄位（name、slug、parent、description）。' );
		}
		// 0.3.0-beta.10：wp_update_term 會 wp_unslash 名稱與描述，先 wp_slash（同 term-create）。
		$done = wp_update_term( $term->term_id, $tax->name, wp_slash( $args ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$fresh = get_term( $term->term_id, $tax->name );
		return [
			'message' => '已修改' . $tax->labels->singular_name . ' #' . $term->term_id . '：' . implode( '、', array_keys( $args ) ) . '。',
			'term'    => $fresh instanceof \WP_Term ? self::term_data( $fresh ) : null,
		];
	}

	/**
	 * term-delete 的核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_delete( $input = null ) {
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		$term = self::term( $input, $tax );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		$default = 'category' === $tax->name ? (int) get_option( 'default_category' ) : (int) get_option( 'default_term_' . $tax->name );
		if ( $default > 0 && $default === (int) $term->term_id ) {
			return new \WP_Error( 'ys_mcp_default_term', '「' . $term->name . '」是預設的' . $tax->labels->singular_name . '，不能刪除（先到後台換掉預設）。' );
		}
		return true;
	}

	/**
	 * term-delete 的核准單預覽。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function preview_delete( $input = null ) {
		$checked = self::validate_delete( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$tax      = self::taxonomy( $input );
		$term     = self::term( $input, $tax );
		$children = get_terms(
			[
				'taxonomy'   => $tax->name,
				'parent'     => $term->term_id,
				'hide_empty' => false,
				'fields'     => 'names',
				'number'     => 20,
			]
		);
		$rows     = [
			[ 'label' => __( '刪除', 'ys-mcp' ), 'value' => sprintf( /* translators: 1: 分類法名稱 2: 編號 3: 名稱 4: 代稱 */ __( '%1$s #%2$s「%3$s」（%4$s）', 'ys-mcp' ), $tax->labels->singular_name, $term->term_id, $term->name, $term->slug ), 'tone' => 'danger' ],
			[ 'label' => __( '使用中的內容', 'ys-mcp' ), 'value' => sprintf( /* translators: %s: 篇數 */ __( '%s 篇（內容不會刪，只是不再屬於它）', 'ys-mcp' ), (int) $term->count ), 'tone' => $term->count > 0 ? 'warning' : 'normal' ],
		];
		if ( is_array( $children ) && [] !== $children ) {
			$rows[] = [ 'label' => __( '子項目（改掛上一層）', 'ys-mcp' ), 'value' => implode( __( '、', 'ys-mcp' ), $children ), 'tone' => 'warning' ];
		}
		return [
			'summary'  => sprintf( /* translators: 1: 分類法名稱 2: 名稱 3: 篇數 */ __( '刪除%1$s「%2$s」（%3$s 篇使用中）', 'ys-mcp' ), $tax->labels->singular_name, mb_substr( $term->name, 0, 60 ), (int) $term->count ),
			'rows'     => $rows,
			'warnings' => [],
		];
	}

	/**
	 * term-delete。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function delete( $input = null ) {
		$checked = self::validate_delete( $input );
		if ( true !== $checked ) {
			return $checked;
		}
		$tax    = self::taxonomy( $input );
		$term   = self::term( $input, $tax );
		$result = wp_delete_term( $term->term_id, $tax->name );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( true !== $result ) {
			return new \WP_Error( 'ys_mcp_term_delete_failed', '無法刪除「' . $term->name . '」。' );
		}
		return [
			'message' => '已刪除' . $tax->labels->singular_name . ' #' . $term->term_id . '「' . $term->name . '」。',
			'term_id' => (int) $term->term_id,
			'deleted' => true,
		];
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 建立／修改共用的欄位（slug、parent、description）。
	 *
	 * @param mixed        $input   輸入。
	 * @param \WP_Taxonomy $tax     分類法。
	 * @param int          $self_id 修改時自己的 ID（建立時 0）。
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function term_args( $input, \WP_Taxonomy $tax, int $self_id ) {
		$input = is_array( $input ) ? $input : [];
		$args  = [];
		// 0.3.0-beta.9：名稱與描述的不安全 HTML 一律拒收（YSHtmlGuard；分類描述前台原樣輸出 HTML）；改既有項目時跟原值比。
		$old = $self_id > 0 ? get_term( $self_id, $tax->name ) : null;
		foreach ( [ 'name', 'description' ] as $key ) {
			if ( array_key_exists( $key, $input ) && is_scalar( $input[ $key ] ) ) {
				$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_document( (string) $input[ $key ], $old instanceof \WP_Term ? (string) $old->$key : '', $key );
				if ( is_wp_error( $unsafe ) ) {
					return $unsafe;
				}
				// 0.3.0-beta.12：名稱、描述也看危險網址（同 rest-request 的分類項目）：core/term-data 綁定會把它們放進 core/button 的 url。
				$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_value( (string) $input[ $key ], $old instanceof \WP_Term ? (string) $old->$key : null, $key, false, 0 );
				if ( is_wp_error( $unsafe ) ) {
					return $unsafe;
				}
			}
		}
		if ( array_key_exists( 'slug', $input ) ) {
			$args['slug'] = sanitize_title( (string) $input['slug'] );
		}
		if ( array_key_exists( 'description', $input ) ) {
			$args['description'] = (string) $input['description'];
		}
		if ( array_key_exists( 'parent', $input ) ) {
			$parent = (int) $input['parent'];
			if ( $parent > 0 ) {
				if ( ! $tax->hierarchical ) {
					return new \WP_Error( 'ys_mcp_bad_parent', $tax->labels->name . ' 不是階層式的，不能設上層。' );
				}
				$p = get_term( $parent, $tax->name );
				if ( ! $p instanceof \WP_Term || $parent === $self_id || ( $self_id > 0 && in_array( $self_id, get_ancestors( $parent, $tax->name, 'taxonomy' ), true ) ) ) {
					return new \WP_Error( 'ys_mcp_bad_parent', '上層 #' . $parent . ' 不存在，或是自己／自己的子項目。' );
				}
			}
			$args['parent'] = $parent;
		}
		return $args;
	}

	/**
	 * 項目資料。
	 *
	 * @param \WP_Term $term 項目。
	 * @return array<string, mixed>
	 */
	private static function term_data( \WP_Term $term ): array {
		$link = get_term_link( $term );
		return [
			'id'          => (int) $term->term_id,
			'taxonomy'    => $term->taxonomy,
			'name'        => $term->name,
			'slug'        => $term->slug,
			'parent'      => (int) $term->parent,
			'description' => $term->description,
			'count'       => (int) $term->count,
			'link'        => is_wp_error( $link ) ? '' : (string) $link,
		];
	}
}
