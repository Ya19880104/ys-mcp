<?php
/**
 * JetEngine 工具包：Query Builder 工具——列查詢與使用位置（只讀）。
 *
 * 查詢清單走 JetEngine 的 Query Builder 資料層（Manager::instance()->data->get_items()，同後台列表）；
 * 設定只回白名單裡的主要條件（不回原始 SQL、不回整包設定）。
 * 使用位置是盡力掃描：Elementor 與區塊編輯器裡的 custom_query_id、JetEngine 列表範本設定的 _query_id，可能不完整。
 * 權限同 JetEngine 後台的 Query Builder：manage_options。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Tools\JetEngine;

defined( 'ABSPATH' ) || exit;

/**
 * Query Builder 工具。
 */
final class YSJetQueriesTools {

	/** 摘要只回這些條件。 */
	private const SUMMARY_KEYS = [
		'post_type',
		'post_status',
		'posts_per_page',
		'number',
		'limit',
		'per_page',
		'offset',
		'orderby',
		'order',
		'taxonomy',
		'hide_empty',
		'role',
		'status',
		'content_type',
		'cct_type',
		'table',
		'source',
		'include',
		'exclude',
		'post__in',
		'post__not_in',
		'author',
		'meta_key',
		'parent',
		'type',
	];

	/** 每個查詢最多列幾個使用位置。 */
	private const MAX_USED_BY = 10;

	/** 查詢多於這個數量就不掃使用位置（請用 query_type 縮小）。 */
	private const MAX_SCAN_QUERIES = 30;

	/**
	 * 權限：manage_options（同 JetEngine 後台 Query Builder 與它的 REST）。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function permission( $input = null ) {
		$manager = YSJetEnv::query_manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new \WP_Error( 'ys_mcp_jet_forbidden', '綁定的 WordPress 帳號沒有 JetEngine Query Builder 的權限（要 manage_options，同 JetEngine 後台）。' );
	}

	/**
	 * 列查詢。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function list_queries( $input = null ) {
		$manager = YSJetEnv::query_manager();
		if ( is_wp_error( $manager ) ) {
			return $manager;
		}
		$input  = is_array( $input ) ? $input : [];
		$filter = (string) ( $input['query_type'] ?? '' );
		$usage  = ! array_key_exists( 'include_usage', $input ) || (bool) $input['include_usage'];
		$out    = [];
		foreach ( (array) $manager->data->get_items() as $row ) {
			$row = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
			$one = self::describe( $row );
			if ( '' !== $filter && $filter !== $one['query_type'] ) {
				continue;
			}
			$out[] = $one;
		}
		$scanned = $usage && count( $out ) <= self::MAX_SCAN_QUERIES;
		if ( $scanned ) {
			foreach ( $out as $i => $one ) {
				$out[ $i ]['used_by'] = self::used_by( (int) $one['id'] );
			}
		}
		$note = $scanned
			? 'used_by 是盡力掃描（Elementor、區塊編輯器的 custom_query_id、JetEngine 列表範本的 _query_id），可能不完整。改查詢請到 JetEngine 後台。'
			: ( $usage ? sprintf( '查詢超過 %d 個，沒有掃描使用位置；用 query_type 縮小範圍再查。', self::MAX_SCAN_QUERIES ) : '沒有掃描使用位置（include_usage=false）。' );
		return [
			'queries'       => $out,
			'total'         => count( $out ),
			'usage_scanned' => $scanned,
			'note'          => $note,
		];
	}

	/**
	 * 一個查詢的說明（設定只取白名單）。
	 *
	 * @param array<string, mixed> $row Query Builder 存的一列。
	 * @return array<string, mixed>
	 */
	private static function describe( array $row ): array {
		$args   = jet_engine_safe_unserialize_array( $row['args'] ?? '', 'query_builder_register_args' );
		$labels = jet_engine_safe_unserialize_array( $row['labels'] ?? '', 'query_builder_register_labels' );
		$type   = isset( $args['query_type'] ) && is_string( $args['query_type'] ) ? $args['query_type'] : '';
		$query  = '' !== $type && is_array( $args[ $type ] ?? null ) ? $args[ $type ] : [];
		$sum    = [];
		foreach ( self::SUMMARY_KEYS as $key ) {
			if ( array_key_exists( $key, $query ) && ! YSJetFields::is_empty( $query[ $key ] ) ) {
				$sum[ $key ] = self::brief( $query[ $key ] );
			}
		}
		if ( ! empty( $query['tax_query'] ) && is_array( $query['tax_query'] ) ) {
			$tax = [];
			foreach ( array_slice( array_values( array_filter( $query['tax_query'], 'is_array' ) ), 0, 5 ) as $clause ) {
				$tax[] = [
					'taxonomy' => self::brief( $clause['taxonomy'] ?? '' ),
					'field'    => self::brief( $clause['field'] ?? '' ),
					'terms'    => self::brief( $clause['terms'] ?? '' ),
					'operator' => self::brief( $clause['operator'] ?? '' ),
				];
			}
			$sum['tax_query'] = $tax;
		}
		if ( ! empty( $query['meta_query'] ) && is_array( $query['meta_query'] ) ) {
			$sum['meta_query_count'] = count( array_filter( $query['meta_query'], 'is_array' ) );
		}
		$description = isset( $args['description'] ) && is_string( $args['description'] ) ? $args['description'] : '';
		return [
			'id'          => (int) ( $row['id'] ?? 0 ),
			'name'        => isset( $labels['name'] ) && is_string( $labels['name'] ) ? $labels['name'] : '',
			'query_id'    => isset( $args['query_id'] ) && is_scalar( $args['query_id'] ) ? (string) $args['query_id'] : '',
			'query_type'  => $type,
			'description' => YSJetFields::cut( wp_strip_all_tags( $description ), 300 ),
			'summary'     => $sum,
			'dynamic'     => '' !== $type && ! empty( $args[ '__dynamic_' . $type ] ),
			'used_by'     => [],
		];
	}

	/**
	 * 設定值的精簡顯示：純量轉字串，純量陣列最多 20 個，其他轉 JSON 截斷。
	 *
	 * @param mixed $value 值。
	 * @return string|array<int, string>
	 */
	private static function brief( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( is_scalar( $value ) || null === $value ) {
			return YSJetFields::cut( (string) $value, 200 );
		}
		if ( is_array( $value ) && [] === array_filter( $value, static fn( $v ): bool => ! is_scalar( $v ) ) ) {
			return array_map( static fn( $v ): string => YSJetFields::cut( (string) $v, 100 ), array_slice( array_values( $value ), 0, 20 ) );
		}
		return YSJetFields::cut( (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 300 );
	}

	/**
	 * 哪些文章用到這個查詢（盡力掃描）。
	 *
	 * @param int $id 查詢 ID。
	 * @return array<int, array<string, mixed>>
	 */
	private static function used_by( int $id ): array {
		global $wpdb;
		if ( $id <= 0 ) {
			return [];
		}
		$quoted  = '%' . $wpdb->esc_like( '"custom_query_id":"' . $id . '"' ) . '%';
		$numeric = '%' . $wpdb->esc_like( '"custom_query_id":' . $id . ',' ) . '%';
		$closing = '%' . $wpdb->esc_like( '"custom_query_id":' . $id . '}' ) . '%';
		$ser_str = '%' . $wpdb->esc_like( 's:9:"_query_id";s:' . strlen( (string) $id ) . ':"' . $id . '";' ) . '%';
		$ser_int = '%' . $wpdb->esc_like( 's:9:"_query_id";i:' . $id . ';' ) . '%';
		$limit   = self::MAX_USED_BY + 1;
		$skip    = "p.post_type <> 'revision' AND p.post_status NOT IN ('trash','auto-draft','inherit')";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$from_meta = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID, p.post_title, p.post_type, pm.meta_key FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key IN ('_elementor_data','_elementor_page_settings','_listing_data') AND {$skip}
				AND ( pm.meta_value LIKE %s OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s )
				LIMIT %d",
				$quoted,
				$numeric,
				$closing,
				$ser_str,
				$ser_int,
				$limit
			),
			ARRAY_A
		);
		$from_content = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_type FROM {$wpdb->posts} p WHERE {$skip} AND ( p.post_content LIKE %s OR p.post_content LIKE %s OR p.post_content LIKE %s ) LIMIT %d",
				$quoted,
				$numeric,
				$closing,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = [];
		foreach ( $from_meta as $hit ) {
			$via                       = '_elementor_data' === $hit['meta_key'] ? 'elementor' : 'listing';
			$out[ (int) $hit['ID'] ] ??= self::hit( $hit, $via );
		}
		foreach ( $from_content as $hit ) {
			$out[ (int) $hit['ID'] ] ??= self::hit( $hit, 'block' );
		}
		return array_slice( array_values( $out ), 0, self::MAX_USED_BY );
	}

	/**
	 * 一個使用位置。
	 *
	 * @param array<string, mixed> $hit 查詢結果的一列。
	 * @param string               $via elementor、listing、block。
	 * @return array<string, mixed>
	 */
	private static function hit( array $hit, string $via ): array {
		return [
			'post_id'   => (int) $hit['ID'],
			'title'     => YSJetFields::cut( (string) $hit['post_title'], 120 ),
			'post_type' => (string) $hit['post_type'],
			'via'       => $via,
		];
	}
}
