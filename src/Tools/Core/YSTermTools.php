<?php
/**
 * core：分類與標籤（唯讀）
 *
 * 只開放「後台看得到、且掛在開放內容類型上」的分類法。商品不開放給文章工具，但商品分類（product_cat 等）
 * 仍可在這裡只讀列出（woocommerce 工具包改商品分類時要先查 ID），見 YSPostTools::taxonomy_source_types()。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSTermTools {

	/**
	 * 開放的分類法。
	 *
	 * @return string[]
	 */
	public static function allowed_taxonomies(): array {
		$out = [];
		foreach ( get_object_taxonomies( YSPostTools::taxonomy_source_types(), 'objects' ) as $tax ) {
			if ( $tax instanceof \WP_Taxonomy && $tax->show_ui && 'nav_menu' !== $tax->name && 'wp_theme' !== $tax->name && 'wp_template_part_area' !== $tax->name ) {
				$out[] = $tax->name;
			}
		}
		/**
		 * core 工具包開放的分類法。
		 *
		 * @param string[] $taxonomies 分類法。
		 */
		$out = (array) apply_filters( 'ys_mcp_core_taxonomies', $out );
		return array_values( array_filter( array_unique( $out ), static fn( $t ) => is_string( $t ) && taxonomy_exists( $t ) && ! in_array( $t, [ 'nav_menu', 'wp_theme', 'wp_template_part_area', 'link_category' ], true ) ) );
	}

	/**
	 * terms-list 權限：分類法開放、能 assign_terms（列出來是為了指定給文章）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_list( $input = null ) {
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		return YSPermission::cap( $tax->cap->assign_terms, '讀取' . $tax->labels->name );
	}

	/**
	 * 取分類法物件。
	 *
	 * @param mixed $input 輸入。
	 * @return \WP_Taxonomy|\WP_Error
	 */
	private static function taxonomy( $input ) {
		$name = is_array( $input ) && isset( $input['taxonomy'] ) && is_string( $input['taxonomy'] ) ? $input['taxonomy'] : 'category';
		$tax  = in_array( $name, self::allowed_taxonomies(), true ) ? get_taxonomy( $name ) : false;
		if ( ! $tax instanceof \WP_Taxonomy ) {
			return new \WP_Error( 'ys_mcp_taxonomy_not_allowed', '這個分類法不存在或不開放給 YS MCP：' . mb_substr( $name, 0, 40 ) . '。可用的：' . implode( '、', self::allowed_taxonomies() ) . '。' );
		}
		return $tax;
	}

	/**
	 * terms-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_terms( $input = null ) {
		$tax = self::taxonomy( $input );
		if ( is_wp_error( $tax ) ) {
			return $tax;
		}
		$per_page = max( 1, min( 100, YSPermission::int_arg( $input, 'per_page' ) ?: 50 ) );
		$page     = max( 1, YSPermission::int_arg( $input, 'page' ) ?: 1 );
		$args     = [
			'taxonomy'   => $tax->name,
			'hide_empty' => is_array( $input ) && ! empty( $input['hide_empty'] ),
			'number'     => $per_page,
			'offset'     => ( $page - 1 ) * $per_page,
			'orderby'    => 'name',
			'order'      => 'ASC',
		];
		if ( is_array( $input ) && isset( $input['search'] ) && is_string( $input['search'] ) && '' !== $input['search'] ) {
			$args['search'] = mb_substr( $input['search'], 0, 200 );
		}
		if ( is_array( $input ) && array_key_exists( 'parent', $input ) && $tax->hierarchical ) {
			$args['parent'] = max( 0, (int) $input['parent'] );
		}
		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		$count_args = $args;
		unset( $count_args['number'], $count_args['offset'] );
		$total = (int) wp_count_terms( $count_args );

		$items = [];
		foreach ( $terms as $term ) {
			$items[] = [
				'id'     => (int) $term->term_id,
				'name'   => $term->name,
				'slug'   => $term->slug,
				'parent' => (int) $term->parent,
				'count'  => (int) $term->count,
			];
		}
		return [
			'taxonomy' => $tax->name,
			'page'     => $page,
			'per_page' => $per_page,
			'total'    => $total,
			'items'    => $items,
		];
	}
}
