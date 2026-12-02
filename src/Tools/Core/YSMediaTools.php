<?php
/**
 * core：媒體（唯讀）
 *
 * 不能編輯別人檔案的帳號只列自己上傳的。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSMediaTools {

	/**
	 * media-list。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function list_media( $input = null ): array {
		$per_page = max( 1, min( 50, YSPermission::int_arg( $input, 'per_page' ) ?: 20 ) );
		$page     = max( 1, YSPermission::int_arg( $input, 'page' ) ?: 1 );
		$args     = [
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'posts_per_page'         => $per_page,
			'paged'                  => $page,
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'update_post_term_cache' => false,
		];
		if ( is_array( $input ) && isset( $input['search'] ) && is_string( $input['search'] ) && '' !== $input['search'] ) {
			$args['s'] = mb_substr( $input['search'], 0, 200 );
		}
		if ( is_array( $input ) && isset( $input['mime_type'] ) && is_string( $input['mime_type'] ) && preg_match( '#^[a-z0-9.+\-]+(/[a-z0-9.+\-]+)?$#i', $input['mime_type'] ) ) {
			$args['post_mime_type'] = strtolower( $input['mime_type'] );
		}
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			$args['author'] = get_current_user_id();
		}

		$query = new \WP_Query( $args );
		$items = [];
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$meta    = wp_get_attachment_metadata( $post->ID );
			$items[] = [
				'id'        => $post->ID,
				'title'     => $post->post_title,
				'url'       => (string) wp_get_attachment_url( $post->ID ),
				'mime_type' => $post->post_mime_type,
				'alt'       => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
				'width'     => is_array( $meta ) && isset( $meta['width'] ) ? (int) $meta['width'] : null,
				'height'    => is_array( $meta ) && isset( $meta['height'] ) ? (int) $meta['height'] : null,
				'date'      => $post->post_date,
			];
		}
		return [
			'page'        => $page,
			'per_page'    => $per_page,
			'total'       => (int) $query->found_posts,
			'total_pages' => (int) $query->max_num_pages,
			'items'       => $items,
		];
	}
}
