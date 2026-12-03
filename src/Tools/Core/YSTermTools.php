<?php
/**
 * core：分類與標籤（唯讀）
 *
 * 只開放「後台看得到、且掛在開放內容類型上」的分類法。商品不開放給文章工具，但商品分類（product_cat 等）
 * 仍可在這裡只讀列出（woocommerce 工具包改商品分類時要先查 ID），見 YSPostTools::taxonomy_source_types()。
 * 1.1.0：terms-list 另外收 show_in_rest 或 public 的分類法（readable_taxonomies()，掛在不公開類型上的自訂分類法要明確 show_in_rest=true
 * 才讀得到；ys_mcp_core_taxonomies 拿掉的不加回來；最後套 ys_mcp_readable_taxonomies）；寫入不放寬。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSTermTools {

	/** 結構性分類法：讀寫都不收。 */
	private const STRUCTURAL = [ 'nav_menu', 'wp_theme', 'wp_template_part_area', 'link_category' ];

	/**
	 * 開放的分類法（寫入與一般讀取）。
	 *
	 * @return string[]
	 */
	public static function allowed_taxonomies(): array {
		/**
		 * core 工具包開放的分類法。
		 *
		 * @param string[] $taxonomies 分類法。
		 */
		return self::clean( (array) apply_filters( 'ys_mcp_core_taxonomies', self::base_taxonomies() ) );
	}

	/**
	 * 掛在開放類型上、後台看得到的分類法（還沒套 filter）。
	 *
	 * @return string[]
	 */
	private static function base_taxonomies(): array {
		$out = [];
		foreach ( get_object_taxonomies( YSPostTools::taxonomy_source_types(), 'objects' ) as $tax ) {
			if ( $tax instanceof \WP_Taxonomy && $tax->show_ui && ! in_array( $tax->name, self::STRUCTURAL, true ) ) {
				$out[] = $tax->name;
			}
		}
		return $out;
	}

	/**
	 * 只留存在、不是結構性的分類法名稱。
	 *
	 * @param array<int|string, mixed> $list 分類法。
	 * @return string[]
	 */
	private static function clean( array $list ): array {
		return array_values( array_filter( array_unique( $list ), static fn( $t ) => is_string( $t ) && taxonomy_exists( $t ) && ! in_array( $t, self::STRUCTURAL, true ) ) );
	}

	/**
	 * 1.1.0：terms-list（只讀）能讀的分類法。
	 * 自訂分類法常掛在不公開的自訂類型上（例：模組的「案例」類型 public=false，分類法 show_in_rest=true 給區塊編輯器用），
	 * 掛的類型不開放時 allowed_taxonomies() 收不到，AI 讀不到分類項目的 ID。只放寬讀：寫入（YSTermWriteTools、Rank Math 分類工具）
	 * 照舊用 allowed_taxonomies()。
	 * - 候選：base_taxonomies() 加上 show_in_rest 或 public 的分類法；但掛的類型全都不公開（或沒掛類型）時，要明確設
	 *   show_in_rest=true 才收（register_taxonomy 的 public 預設就是 true，不算有意公開）。
	 * - 結構性分類法（選單、主題、範本區、連結分類）一律不收；只掛在交易類型（訂單、退款、優惠券、訂閱）上的分類法也不收。
	 * - 候選整份先交給 ys_mcp_core_taxonomies（站方在那裡拿掉的分類法，讀取也不會被加回來），最後再交給 ys_mcp_readable_taxonomies。
	 *
	 * @return string[]
	 */
	public static function readable_taxonomies(): array {
		$candidates = self::base_taxonomies();
		foreach ( get_taxonomies( [], 'objects' ) as $tax ) {
			if ( ! $tax instanceof \WP_Taxonomy || in_array( $tax->name, $candidates, true ) || in_array( $tax->name, self::STRUCTURAL, true ) ) {
				continue;
			}
			$types = array_map( 'strval', (array) $tax->object_type );
			if ( [] !== $types && [] === array_filter( $types, static fn( string $type ): bool => ! YSPostTools::is_transaction_type( $type ) ) ) {
				continue;
			}
			$open = array_filter( $types, static fn( string $type ): bool => ! YSPostTools::is_restricted_type( $type ) );
			if ( [] === $open ? empty( $tax->show_in_rest ) : ( ! $tax->show_in_rest && ! $tax->public ) ) {
				continue;
			}
			$candidates[] = $tax->name;
		}
		/** 這個 filter 的說明見 allowed_taxonomies()。 */
		$out = (array) apply_filters( 'ys_mcp_core_taxonomies', array_values( array_unique( $candidates ) ) );
		/**
		 * terms-list（只讀）能讀的分類法，最後套用（可以再收窄）。
		 *
		 * @param string[] $taxonomies 分類法。
		 */
		return self::clean( (array) apply_filters( 'ys_mcp_readable_taxonomies', self::clean( $out ) ) );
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
		$tax  = in_array( $name, self::readable_taxonomies(), true ) ? get_taxonomy( $name ) : false;
		if ( ! $tax instanceof \WP_Taxonomy ) {
			return new \WP_Error( 'ys_mcp_taxonomy_not_allowed', '這個分類法不存在或不開放給 YS MCP：' . mb_substr( $name, 0, 40 ) . '。可用的：' . implode( '、', self::readable_taxonomies() ) . '。' );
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
