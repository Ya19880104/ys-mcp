<?php
/**
 * JetEngine 工具包：Listing 文件清單（只讀）。
 *
 * Listing 文件是文章類型 jet-engine（JetEngine 的 jet_engine()->post_type->slug()）的文章：
 * - _listing_data：資料來源設定（source、post_type、tax、repeater_*…）。
 * - _listing_type：用哪個編輯器做的（elementor、blocks、bricks、twig）；沒有這個 meta 時照 JetEngine 的
 *   Jet_Engine_Listings_Data::get_listing_type() 判斷（沒有 Elementor 或內容有 wp:jet-engine 區塊＝blocks，否則 elementor）。
 *   JetEngine 那條路會順手寫回 meta，這裡只讀、不寫。
 * - _entry_type：listing（或沒有）＝listing item；其他（例 component）不列。
 *
 * @package YangSheep\MCP\Tools\JetEngine
 */

namespace YangSheep\MCP\Tools\JetEngine;

defined( 'ABSPATH' ) || exit;

/**
 * Listing 工具。
 */
final class YSJetListingTools {

	/** 最多掃幾篇 listing 文件。 */
	private const MAX_SCAN = 2000;

	/** _listing_data 最多列幾個鍵。 */
	private const MAX_DATA_KEYS = 12;

	/**
	 * 權限：要能編輯文章（Listing 文件在 JetEngine 後台也是編輯者可以看的範本）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function permission( $input = null ) {
		unset( $input );
		if ( ! YSJetEnv::jet_loaded() ) {
			return new \WP_Error( 'ys_mcp_jet_inactive', 'JetEngine 沒有啟用，Listing 工具不能用。' );
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error( 'ys_mcp_jet_forbidden', '綁定的 WordPress 帳號沒有編輯文章的權限（edit_posts），不能讀 Listing 清單。' );
		}
		return true;
	}

	/**
	 * Listing 文件的文章類型。
	 */
	public static function post_type(): string {
		$type = YSJetEnv::jet_loaded() && is_object( jet_engine()->post_type ?? null ) && method_exists( jet_engine()->post_type, 'slug' )
			? (string) jet_engine()->post_type->slug()
			: '';
		return '' !== $type ? $type : 'jet-engine';
	}

	/**
	 * 列出 Listing 文件。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_listings( $input = null ) {
		$input    = is_array( $input ) ? $input : [];
		$builder  = isset( $input['builder'] ) ? (string) $input['builder'] : '';
		$source   = isset( $input['source'] ) ? (string) $input['source'] : '';
		$search   = isset( $input['search'] ) ? trim( (string) $input['search'] ) : '';
		$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
		$per_page = min( 100, max( 1, (int) ( $input['per_page'] ?? 50 ) ) );
		$args     = [
			'post_type'              => self::post_type(),
			'post_status'            => [ 'publish', 'draft', 'pending', 'private', 'future' ],
			'posts_per_page'         => self::MAX_SCAN + 1,
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'suppress_filters'       => true,
			'update_post_term_cache' => false,
			'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'OR',
				[
					'key'     => '_entry_type',
					'compare' => 'NOT EXISTS',
				],
				[
					'key'   => '_entry_type',
					'value' => 'listing',
				],
			],
		];
		if ( '' !== $search ) {
			$args['s']              = $search;
			$args['search_columns'] = [ 'post_title' ];
		}
		$ids       = array_map( 'intval', (array) get_posts( $args ) );
		$truncated = count( $ids ) > self::MAX_SCAN;
		$ids       = array_slice( $ids, 0, self::MAX_SCAN );
		$items     = [];
		foreach ( $ids as $id ) {
			$item = self::describe( $id );
			if ( null === $item ) {
				continue;
			}
			if ( '' !== $builder && $builder !== $item['builder'] ) {
				continue;
			}
			if ( '' !== $source && $source !== $item['source'] ) {
				continue;
			}
			$items[] = $item;
		}
		$total = count( $items );
		$out   = [
			'post_type' => self::post_type(),
			'total'     => $total,
			'page'      => $page,
			'per_page'  => $per_page,
			'has_more'  => $page * $per_page < $total,
			'listings'  => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ),
			'note'      => 'builder＝elementor 的 listing 文件可以用 Elementor 工具包的工具讀改（文章 ID 就是這裡的 id）；blocks 的用區塊工具；建立、刪除 listing 或改資料來源請到 JetEngine 後台。',
		];
		if ( $truncated ) {
			$out['truncated'] = sprintf( '只掃了最新的 %d 篇 listing 文件。', self::MAX_SCAN );
		}
		return $out;
	}

	/**
	 * 一篇 listing 文件的摘要。
	 *
	 * @param int $id 文章 ID。
	 * @return array<string, mixed>|null
	 */
	private static function describe( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post || self::post_type() !== $post->post_type ) {
			return null;
		}
		$data   = get_post_meta( $id, '_listing_data', true );
		$data   = is_array( $data ) ? $data : [];
		$config = [];
		foreach ( $data as $key => $value ) {
			if ( count( $config ) >= self::MAX_DATA_KEYS ) {
				break;
			}
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/', $key ) || ! is_scalar( $value ) || '' === (string) $value ) {
				continue;
			}
			$config[ $key ] = YSJetFields::cut( (string) $value, 100 );
		}
		$source = isset( $config['source'] ) ? (string) $config['source'] : '';
		if ( '' === $source ) {
			$settings = get_post_meta( $id, '_elementor_page_settings', true );
			$source   = is_array( $settings ) && isset( $settings['listing_source'] ) && is_scalar( $settings['listing_source'] ) ? (string) $settings['listing_source'] : '';
		}
		return [
			'id'           => $id,
			'title'        => YSJetFields::cut( wp_strip_all_tags( (string) $post->post_title ), 200 ),
			'status'       => (string) $post->post_status,
			'builder'      => self::builder( $post ),
			'source'       => $source,
			'listing_data' => (object) $config,
			'modified_gmt' => (string) $post->post_modified_gmt,
		];
	}

	/**
	 * 用哪個編輯器做的（只讀版的 Jet_Engine_Listings_Data::get_listing_type()）。
	 *
	 * @param \WP_Post $post 文章。
	 */
	private static function builder( \WP_Post $post ): string {
		$type = get_post_meta( $post->ID, '_listing_type', true );
		if ( is_string( $type ) && '' !== $type ) {
			return YSJetFields::cut( $type, 40 );
		}
		$has_elementor = method_exists( jet_engine(), 'has_elementor' ) ? (bool) jet_engine()->has_elementor() : defined( 'ELEMENTOR_VERSION' );
		if ( ! $has_elementor || false !== strrpos( (string) $post->post_content, 'wp:jet-engine' ) ) {
			return 'blocks';
		}
		return 'elementor';
	}
}
