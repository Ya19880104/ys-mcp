<?php
/**
 * YS MCP 建的自訂器草稿（customize_changeset）的存取（1.1.0）
 *
 * 格式照核心 WP_Customize_Manager::save_changeset_post()：post_type customize_changeset、post_name＝UUID、
 * post_content＝JSON，theme_mod 的鍵寫成「主題::設定 ID」、其他設定用原本的 ID，每筆 {value, type, user_id, date_modified_gmt}。
 * 寫入照核心用 manager 的 preserve_insert_changeset_post_content 保住內容（kses 等 content_save_pre 過濾會弄壞 JSON）。
 * 草稿一律是 draft（人在「外觀 → 自訂」打開時也會載入最新的一份草稿、可以在那裡發布）。
 * 本外掛另外記一個 post meta（_ys_mcp_changeset）：種類（theme／widgets）、主題、每個鍵建立草稿時的舊值雜湊、建立的代理。
 * 這些工具只處理有這個標記的草稿；別人在自訂器存的草稿不碰。
 * changeset_revision＝post_content 的 sha256：更新、發布、丟棄都要帶，草稿被人在自訂器改過就拒收。
 *
 * @package YangSheep\MCP\Tools\Customizer
 */

namespace YangSheep\MCP\Tools\Customizer;

use YangSheep\MCP\Auth\YSRequestContext;

defined( 'ABSPATH' ) || exit;

final class YSChangesetStore {

	/** 本外掛的標記（post meta）。 */
	public const META = '_ys_mcp_changeset';

	/** 種類：主題設定（Blocksy）。 */
	public const KIND_THEME = 'theme';

	/** 種類：小工具。 */
	public const KIND_WIDGETS = 'widgets';

	/**
	 * theme_mod 在草稿裡的鍵。
	 *
	 * @param string $setting_id 設定 ID。
	 */
	public static function theme_key( string $setting_id ): string {
		return get_stylesheet() . '::' . $setting_id;
	}

	/**
	 * 草稿的 revision。
	 *
	 * @param \WP_Post $post changeset。
	 */
	public static function revision( \WP_Post $post ): string {
		return hash( 'sha256', (string) $post->post_content );
	}

	/**
	 * 找本外掛建的草稿。
	 *
	 * @param string $uuid UUID。
	 * @return array{post: \WP_Post, data: array<string, mixed>, meta: array<string, mixed>}|\WP_Error
	 */
	public static function find( string $uuid ) {
		global $wpdb;
		if ( ! wp_is_uuid( $uuid ) ) {
			return new \WP_Error( 'ys_mcp_changeset_missing', 'changeset_uuid 格式不對（要是草稿工具回的 UUID）。' );
		}
		$id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'customize_changeset' AND post_name = %s ORDER BY ID DESC LIMIT 1", $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return new \WP_Error( 'ys_mcp_changeset_missing', '找不到草稿 ' . $uuid . '（可能已經發布、丟棄或刪除；用 blocksy-changeset-get 看現有的草稿）。' );
		}
		$meta = get_post_meta( $id, self::META, true );
		if ( ! is_array( $meta ) || ! in_array( $meta['kind'] ?? '', [ self::KIND_THEME, self::KIND_WIDGETS ], true ) ) {
			return new \WP_Error( 'ys_mcp_changeset_foreign', '草稿 ' . $uuid . ' 不是 YS MCP 建的，這些工具不處理（請到「外觀 → 自訂」處理）。' );
		}
		$data = json_decode( (string) $post->post_content, true );
		if ( ! is_array( $data ) ) {
			$data = [];
		}
		return [
			'post' => $post,
			'data' => $data,
			'meta' => $meta,
		];
	}

	/**
	 * 草稿現在可不可以改、發布或丟棄：要是 draft、changeset_revision 對得上、沒有別人正在自訂器編輯。
	 *
	 * @param array{post: \WP_Post} $found    find() 的結果。
	 * @param string                $revision 帶來的 changeset_revision。
	 * @return true|\WP_Error
	 */
	public static function check_editable( array $found, string $revision ) {
		$post = $found['post'];
		if ( 'draft' !== $post->post_status ) {
			return new \WP_Error( 'ys_mcp_changeset_closed', '草稿 ' . $post->post_name . ' 的狀態是 ' . $post->post_status . '（已經發布或丟棄），不能再改、發布或丟棄。' );
		}
		if ( ! hash_equals( self::revision( $post ), $revision ) ) {
			return new \WP_Error( 'ys_mcp_revision_stale', '草稿 ' . $post->post_name . ' 已經被改過（changeset_revision 對不上），請先用 blocksy-changeset-get 重讀。' );
		}
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		$lock = wp_check_post_lock( $post->ID );
		if ( $lock ) {
			$user = get_userdata( (int) $lock );
			return new \WP_Error( 'ys_mcp_changeset_locked', '有人（' . ( $user instanceof \WP_User ? $user->display_name : '#' . (int) $lock ) . '）正在「外觀 → 自訂」編輯這份草稿，先不要改；請他存好或關掉之後再試。' );
		}
		return true;
	}

	/**
	 * 寫草稿（新建或更新），寫法照核心：暫時拿掉 kses 與 target=_blank 的過濾（會弄壞 JSON），再用 manager 的
	 * preserve_insert_changeset_post_content 保住內容。
	 *
	 * @param \WP_Customize_Manager $manager  manager。
	 * @param \WP_Post|null         $existing 既有草稿（null＝新建）。
	 * @param array<string, mixed>  $data     整份草稿內容。
	 * @param array<string, mixed>  $meta     本外掛的標記。
	 * @return \WP_Post|\WP_Error
	 */
	public static function save( \WP_Customize_Manager $manager, ?\WP_Post $existing, array $data, array $meta ) {
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		if ( ! is_string( $json ) ) {
			return new \WP_Error( 'ys_mcp_changeset_encode', '草稿內容無法轉成 JSON，沒有存。' );
		}
		$post = [ 'post_content' => $json ];
		if ( $existing instanceof \WP_Post ) {
			$post['ID'] = (int) $existing->ID;
		} else {
			$post['post_type']   = 'customize_changeset';
			$post['post_status'] = 'draft';
			$post['post_name']   = wp_generate_uuid4();
			$post['post_title']  = 'YS MCP ' . ( self::KIND_WIDGETS === ( $meta['kind'] ?? '' ) ? '小工具' : '主題設定' ) . '草稿';
			$post['post_author'] = get_current_user_id();
		}
		$keep = [ $manager, 'preserve_insert_changeset_post_content' ];
		add_filter( 'wp_insert_post_data', $keep, 5, 3 );
		try {
			$id = $existing instanceof \WP_Post ? wp_update_post( wp_slash( $post ), true ) : wp_insert_post( wp_slash( $post ), true );
		} finally {
			remove_filter( 'wp_insert_post_data', $keep, 5 );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$meta['agent_id']   = YSRequestContext::agent_id();
		$meta['user_id']    = get_current_user_id();
		$meta['stylesheet'] = get_stylesheet();
		$meta['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		update_post_meta( (int) $id, self::META, wp_slash( $meta ) );
		clean_post_cache( (int) $id );
		$saved = get_post( (int) $id );
		if ( ! $saved instanceof \WP_Post || ! is_array( json_decode( (string) $saved->post_content, true ) ) ) {
			return new \WP_Error( 'ys_mcp_changeset_encode', '草稿存進去之後讀回來不是合法的 JSON（可能被其他外掛的過濾改掉），請到「外觀 → 自訂」確認。' );
		}
		return $saved;
	}

	/**
	 * 一筆草稿內容。
	 *
	 * @param mixed  $value 值。
	 * @param string $type  設定的 type（theme_mod、option）。
	 * @return array<string, mixed>
	 */
	public static function entry( $value, string $type ): array {
		return [
			'value'             => $value,
			'type'              => $type,
			'user_id'           => get_current_user_id(),
			'date_modified_gmt' => gmdate( 'Y-m-d H:i:s' ),
		];
	}

	/**
	 * 本外掛建、還沒發布的草稿（新到舊）。
	 *
	 * @param int $limit 筆數。
	 * @return \WP_Post[]
	 */
	public static function drafts( int $limit = 20 ): array {
		$posts = get_posts(
			[
				'post_type'        => 'customize_changeset',
				'post_status'      => 'draft',
				'meta_key'         => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'numberposts'      => max( 1, min( 50, $limit ) ),
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'suppress_filters' => true,
			]
		);
		return array_values( array_filter( (array) $posts, static fn( $p ): bool => $p instanceof \WP_Post ) );
	}

	/**
	 * 預覽網址：自訂器（看得到每個設定的控制項）與前台（直接看頁面）。
	 *
	 * @param string $uuid UUID。
	 * @return array{preview_url: string, front_preview_url: string}
	 */
	public static function preview_urls( string $uuid ): array {
		return [
			'preview_url'       => admin_url( 'customize.php?changeset_uuid=' . rawurlencode( $uuid ) ),
			'front_preview_url' => add_query_arg( 'customize_changeset_uuid', rawurlencode( $uuid ), home_url( '/' ) ),
		];
	}
}
