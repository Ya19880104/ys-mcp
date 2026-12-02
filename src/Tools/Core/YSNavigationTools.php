<?php
/**
 * core：區塊主題的導覽（wp_navigation，v0.2）
 *
 * 區塊主題的頁首選單是 core/navigation 區塊參照的 wp_navigation 文章。能力 edit_theme_options（wp_navigation 的能力也對應到它）。
 * 改內容走 YSContentWriter（expected_hash、寫前修訂版、讀回比對、不符還原）；導覽連結網址同傳統選單的規則（YSMenuTools::clean_url）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSNavigationTools {

	/**
	 * 工具定義。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		$nav_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => 'Navigation ID（navigations-list）。',
		];
		$hash   = [
			'type'        => 'string',
			'minLength'   => 32,
			'maxLength'   => 32,
			'description' => 'navigation-get 回傳的 content_hash。',
		];
		$cat    = 'ys-mcp-core-menus';
		$perm   = static fn() => YSPermission::cap( 'edit_theme_options', '管理導覽' );
		return [
			'navigations-list'    => [
				'label'        => '列出導覽（區塊主題）',
				'description'  => '列出區塊主題的 Navigation（wp_navigation）：ID、標題、狀態、項目數。頁首用哪一個要看範本或範本組件裡 core/navigation 的 ref。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ self::class, 'list_navigations' ],
				'permission'   => $perm,
			],
			'navigation-get'      => [
				'label'        => '讀取導覽',
				'description'  => '讀一個 Navigation 的區塊樹（路徑、連結文字與網址）與 content_hash。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'navigation_id' => $nav_id ],
					'required'             => [ 'navigation_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'get_navigation' ],
				'permission'   => [ self::class, 'can_edit' ],
			],
			'navigation-create'   => [
				'label'        => '建立導覽',
				'description'  => '建立一個新的 Navigation（標題＋區塊標記，例如多個 core/navigation-link）。建好後要在範本的 core/navigation 區塊設 ref 才會顯示。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'title'  => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
						'markup' => [ 'type' => 'string', 'description' => '區塊標記（選填，空＝空導覽）。' ],
					],
					'required'             => [ 'title' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'create' ],
				'permission'   => $perm,
			],
			'navigation-update'   => [
				'label'        => '修改導覽',
				'description'  => '整份換掉 Navigation 的區塊標記（要帶 expected_hash），或只改標題。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'navigation_id' => $nav_id,
						'expected_hash' => $hash,
						'markup'        => [ 'type' => 'string' ],
						'title'         => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
					],
					'required'             => [ 'navigation_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'update' ],
				'permission'   => [ self::class, 'can_edit' ],
			],
			'navigation-link-add' => [
				'label'        => '新增導覽連結',
				'description'  => '在 Navigation 加一個 core/navigation-link（放最後；parent_path 給子選單（core/navigation-submenu）的路徑就放進子選單）。網址規則同傳統選單。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_theme_options',
				'category'     => $cat,
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'navigation_id' => $nav_id,
						'expected_hash' => $hash,
						'label'         => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ],
						'url'           => [ 'type' => 'string', 'maxLength' => 2000, 'description' => '網址（給 post_id 時可不給）。' ],
						'post_id'       => [ 'type' => 'integer', 'minimum' => 1, 'description' => '指向站內某篇內容（選填）。' ],
						'parent_path'   => [ 'type' => 'string', 'pattern' => '^([0-9]+(\\.[0-9]+)*)?$', 'description' => '子選單的路徑（選填）。' ],
						'new_tab'       => [ 'type' => 'boolean', 'default' => false ],
					],
					'required'             => [ 'navigation_id', 'expected_hash', 'label' ],
					'additionalProperties' => false,
				],
				'execute'      => [ self::class, 'add_link' ],
				'permission'   => [ self::class, 'can_edit' ],
			],
		];
	}

	/**
	 * 取 Navigation。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Post|\WP_Error
	 */
	private static function resolve( $input ) {
		$id   = YSPermission::int_arg( $input, 'navigation_id' );
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || 'wp_navigation' !== $post->post_type || 'auto-draft' === $post->post_status ) {
			return new \WP_Error( 'ys_mcp_navigation_not_found', '找不到 Navigation #' . $id . '（用 navigations-list 查）。' );
		}
		return $post;
	}

	/**
	 * 權限：edit_theme_options＋這個 Navigation 的 edit_post。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_edit( $input = null ) {
		$check = YSPermission::cap( 'edit_theme_options', '管理導覽' );
		if ( true !== $check ) {
			return $check;
		}
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return YSPermission::object_cap( 'edit_post', $post->ID, '修改這個導覽' );
	}

	/**
	 * navigations-list。
	 *
	 * @return array<string, mixed>
	 */
	public static function list_navigations(): array {
		$items = [];
		foreach (
			get_posts(
				[
					'post_type'      => 'wp_navigation',
					'post_status'    => [ 'publish', 'draft' ],
					'posts_per_page' => 100,
					'orderby'        => 'date',
					'order'          => 'DESC',
				]
			) as $post
		) {
			$tree    = YSGsBlockText::tokenize( (string) $post->post_content );
			$items[] = [
				'id'           => $post->ID,
				'title'        => $post->post_title,
				'status'       => $post->post_status,
				'blocks'       => is_array( $tree ) ? YSGsBlockText::count( $tree ) : null,
				'modified'     => $post->post_modified,
				'content_hash' => md5( (string) $post->post_content ),
			];
		}
		return [
			'block_theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(),
			'items'       => $items,
		];
	}

	/**
	 * navigation-get。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_navigation( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$tree = YSBlockTools::export_tree( (string) $post->post_content, 500 );
		if ( is_wp_error( $tree ) ) {
			return new \WP_Error( 'ys_mcp_blocks_unparsable', '這個導覽的區塊結構解析失敗：' . $tree->get_error_message() );
		}
		return [
			'id'           => $post->ID,
			'title'        => $post->post_title,
			'status'       => $post->post_status,
			'content_hash' => md5( (string) $post->post_content ),
			'markup'       => (string) $post->post_content,
		] + $tree;
	}

	/**
	 * navigation-create。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create( $input = null ) {
		$title    = trim( YSPostTools::str_arg( $input, 'title' ) );
		$markup   = trim( YSPostTools::str_arg( $input, 'markup' ) );
		// 0.3.0-beta.9：標題跑不安全 HTML 檢查（建立時 WordPress 不過濾管理員的標題）。
		$warnings = \YangSheep\MCP\Security\YSHtmlGuard::check_document( $title, '', 'title' );
		if ( is_wp_error( $warnings ) ) {
			return $warnings;
		}
		if ( '' !== $markup ) {
			$check = YSBlockTools::check_new_markup( $markup );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$warnings = array_merge( $warnings, $check['warnings'] );
		}
		$id = wp_insert_post(
			wp_slash(
				[
					'post_type'    => 'wp_navigation',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => $markup,
					'post_author'  => get_current_user_id(),
				]
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$stored = YSContentWriter::stored_content( (int) $id );
		if ( ! YSContentWriter::readback_matches( $markup, $stored ) ) {
			wp_delete_post( (int) $id, true );
			return YSContentWriter::kses_error( $markup, $stored );
		}
		return [
			'message'       => '已建立 Navigation #' . (int) $id . '「' . $title . '」。要顯示在頁首，請在範本或範本組件的 core/navigation 區塊設 "ref":' . (int) $id . '。',
			'navigation_id' => (int) $id,
			'content_hash'  => md5( $stored ),
			'warnings'      => $warnings,
		];
	}

	/**
	 * navigation-update。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$input     = is_array( $input ) ? $input : [];
		$has_title = array_key_exists( 'title', $input );
		$has_mark  = array_key_exists( 'markup', $input );
		if ( ! $has_title && ! $has_mark ) {
			return new \WP_Error( 'ys_mcp_nothing_to_update', '要給 markup 或 title。' );
		}
		$result   = [];
		$warnings = [];
		// 0.3.0-beta.9：標題先檢查（改 markup 之前，才不會改了一半）：不安全的 HTML 拒收，不靠 sanitize_text_field 偷偷拿掉。
		if ( $has_title ) {
			$warnings = \YangSheep\MCP\Security\YSHtmlGuard::check_document( (string) $input['title'], (string) $post->post_title, 'title' );
			if ( is_wp_error( $warnings ) ) {
				return $warnings;
			}
		}
		if ( $has_mark ) {
			$ok = YSContentWriter::check_writable( $post, (string) ( $input['expected_hash'] ?? '' ), true );
			if ( true !== $ok ) {
				return $ok;
			}
			$markup = trim( (string) $input['markup'] );
			if ( '' !== $markup ) {
				// 0.3.0-beta.9：跟原本的導覽內容比，只擋新增或改動的部分。
				$check = YSBlockTools::check_new_markup( $markup, (string) $post->post_content );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				$warnings = array_merge( $warnings, $check['warnings'] );
			}
			$result = YSContentWriter::commit( $post, $markup );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		if ( $has_title ) {
			// 0.3.0-beta.10：wp_update_post 會拿掉反斜線，先 wp_slash（同 navigation-create）。
			$done = wp_update_post(
				wp_slash(
					[
						'ID'         => $post->ID,
						'post_title' => sanitize_text_field( (string) $input['title'] ),
					]
				),
				true
			);
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		return [
			'message'       => '已修改 Navigation #' . $post->ID . '。',
			'navigation_id' => $post->ID,
			'content_hash'  => md5( YSContentWriter::stored_content( $post->ID ) ),
			'warnings'      => $warnings,
		] + $result;
	}

	/**
	 * navigation-link-add。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function add_link( $input = null ) {
		$post = self::resolve( $input );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$input = is_array( $input ) ? $input : [];
		$ok    = YSContentWriter::check_writable( $post, (string) ( $input['expected_hash'] ?? '' ), true );
		if ( true !== $ok ) {
			return $ok;
		}
		$attrs = [ 'label' => (string) $input['label'] ];
		$pid   = (int) ( $input['post_id'] ?? 0 );
		if ( $pid > 0 ) {
			$target = get_post( $pid );
			if ( ! $target instanceof \WP_Post || ! is_post_type_viewable( $target->post_type ) || YSPostTools::is_restricted_type( $target->post_type ) || ! current_user_can( 'read_post', $target->ID ) ) {
				return new \WP_Error( 'ys_mcp_menu_object', '找不到可以放進導覽的內容 #' . $pid . '。' );
			}
			$attrs['type'] = $target->post_type;
			$attrs['id']   = $target->ID;
			$attrs['url']  = (string) get_permalink( $target );
			$attrs['kind'] = 'post-type';
		} else {
			$url = YSMenuTools::clean_url( (string) ( $input['url'] ?? '' ) );
			if ( is_wp_error( $url ) ) {
				return $url;
			}
			$attrs['url']  = $url;
			$attrs['kind'] = 'custom';
		}
		if ( ! empty( $input['new_tab'] ) ) {
			$attrs['opensInNewTab'] = true;
		}
		$content = (string) $post->post_content;
		$tree    = YSGsBlockText::tokenize( $content );
		if ( is_wp_error( $tree ) ) {
			return new \WP_Error( 'ys_mcp_blocks_unparsable', '這個導覽的區塊結構解析失敗：' . $tree->get_error_message() );
		}
		$parent_path = trim( (string) ( $input['parent_path'] ?? '' ) );
		$block       = '<!-- wp:navigation-link ' . serialize_block_attributes( $attrs ) . ' /-->';
		if ( '' === $parent_path ) {
			$offset = [] === $tree ? strlen( rtrim( $content ) ) : (int) $tree[ count( $tree ) - 1 ]['end'];
		} else {
			$parent = YSGsBlockText::find( $tree, '', $parent_path );
			if ( null === $parent || 'core/navigation-submenu' !== $parent['name'] ) {
				return new \WP_Error( 'ys_mcp_block_not_found', 'parent_path ' . mb_substr( $parent_path, 0, 40 ) . ' 不是子選單（core/navigation-submenu）。' );
			}
			$offset = [] === $parent['children'] ? (int) $parent['closer_start'] : (int) $parent['children'][ count( $parent['children'] ) - 1 ]['end'];
		}
		$new_content = substr( $content, 0, $offset ) . ( '' === trim( substr( $content, 0, $offset ) ) ? '' : "\n" ) . $block . "\n" . substr( $content, $offset );
		$after       = YSGsBlockText::tokenize( $new_content );
		if ( is_wp_error( $after ) || YSGsBlockText::count( $after ) !== YSGsBlockText::count( $tree ) + 1 ) {
			return new \WP_Error( 'ys_mcp_block_count_mismatch', '加入後的區塊結構對不上，已中止，內容沒有改。' );
		}
		// 0.3.0-beta.9：label 存在區塊屬性裡（YSHtmlGuard；整篇跟原內容比，原本就有的只警告）。
		$unsafe = \YangSheep\MCP\Security\YSHtmlGuard::check_document( $new_content, $content, 'label' );
		if ( is_wp_error( $unsafe ) ) {
			return $unsafe;
		}
		$result = YSContentWriter::commit( $post, $new_content );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return [
			'message'       => '已在 Navigation #' . $post->ID . ' 加入連結「' . $attrs['label'] . '」→ ' . $attrs['url'] . '。',
			'navigation_id' => $post->ID,
		] + $result + ( [] !== $unsafe ? [ 'warnings' => $unsafe ] : [] );
	}
}
