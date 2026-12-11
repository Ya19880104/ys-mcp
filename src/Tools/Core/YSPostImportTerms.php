<?php
/**
 * posts-import：分類法項目的解析與新建（1.4.0）
 *
 * 每列的 taxonomies 是 { 分類法: [ 項目, … ] }，項目可以是：
 * - 整數（或純數字字串）：項目 ID，要屬於這個分類法；
 * - 字串：名稱（先比名稱、再比代稱，不分大小寫）；階層式分類法可以寫路徑「父 > 子 > 孫」，從最上層一段一段往下找。
 * 找不到的項目：create_missing_terms=true 時新建（要 manage_terms），否則是錯誤。
 *
 * 能寫的分類法同 terms-assign（YSTermWriteTools::writable_taxonomies()：掛在開放類型上、有後台介面、不是結構性分類法），
 * 而且要掛在這列的文章類型上。新建的名稱跟 terms-assign 用名稱新建一樣跑不安全 HTML 與危險網址檢查。
 *
 * 規劃（plan_taxonomy）只讀；新建在執行時（ensure）做，同一批裡同一條路徑只建一次（快取），
 * 某一列失敗還原時刪掉這一列新建的項目（forget）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Security\YSHtmlGuard;

defined( 'ABSPATH' ) || exit;

final class YSPostImportTerms {

	/** 路徑分隔字元。 */
	public const SEPARATOR = '>';

	/** 一條路徑最多幾層。 */
	public const MAX_DEPTH = 10;

	/** 名稱最長幾個字。 */
	public const MAX_NAME = 200;

	/**
	 * 這一批執行時新建的項目：快取鍵（分類法|上層 ID|小寫名稱）=> 項目 ID。
	 *
	 * @var array<string, int>
	 */
	private static array $created = [];

	/** 開始一批（清快取）。 */
	public static function reset(): void {
		self::$created = [];
	}

	/**
	 * 規劃一個分類法的項目（只讀）。
	 *
	 * @param string            $post_type 文章類型。
	 * @param string            $taxonomy  分類法。
	 * @param array<int, mixed> $items     項目。
	 * @param bool              $create    找不到時要不要新建。
	 * @return array{taxonomy: string, items: array<int, array<string, mixed>>, creates: int, errors: string[]}
	 */
	public static function plan_taxonomy( string $post_type, string $taxonomy, array $items, bool $create ): array {
		$out = [
			'taxonomy' => $taxonomy,
			'items'    => [],
			'creates'  => 0,
			'errors'   => [],
		];
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax instanceof \WP_Taxonomy || ! in_array( $taxonomy, YSTermWriteTools::writable_taxonomies(), true ) ) {
			$out['errors'][] = '分類法「' . mb_substr( $taxonomy, 0, 40 ) . '」不存在或不能用 YS MCP 寫入。可寫的：' . implode( '、', YSTermWriteTools::writable_taxonomies() ) . '。';
			return $out;
		}
		if ( ! is_object_in_taxonomy( $post_type, $taxonomy ) ) {
			$out['errors'][] = $post_type . ' 沒有使用分類法 ' . $taxonomy . '。';
			return $out;
		}
		if ( count( $items ) > 100 ) {
			$out['errors'][] = $taxonomy . ' 一列最多 100 個項目。';
			return $out;
		}
		foreach ( array_values( $items ) as $item ) {
			$one = self::plan_item( $tax, $item, $create );
			if ( isset( $one['error'] ) ) {
				$out['errors'][] = $one['error'];
				continue;
			}
			$out['items'][] = $one;
			$out['creates'] += count( $one['create'] );
		}
		return $out;
	}

	/**
	 * 規劃一個項目：已存在回 term_id；要新建的列在 create（從哪一層開始、哪些名稱）。
	 *
	 * @param \WP_Taxonomy $tax    分類法。
	 * @param mixed        $item   項目。
	 * @param bool         $create 找不到時要不要新建。
	 * @return array<string, mixed> { label, term_id, parent, create: string[] } 或 { error }
	 */
	private static function plan_item( \WP_Taxonomy $tax, $item, bool $create ): array {
		if ( is_int( $item ) || ( is_string( $item ) && ctype_digit( trim( $item ) ) ) ) {
			$id   = (int) $item;
			$term = $id > 0 ? get_term( $id, $tax->name ) : null;
			if ( ! $term instanceof \WP_Term ) {
				return [ 'error' => $tax->labels->singular_name . ' #' . $id . ' 不存在（' . $tax->name . '）。' ];
			}
			return [
				'label'   => self::path_label( $term ),
				'term_id' => (int) $term->term_id,
				'parent'  => (int) $term->parent,
				'create'  => [],
			];
		}
		if ( ! is_string( $item ) ) {
			return [ 'error' => $tax->name . ' 的項目要是 ID（整數）或名稱字串。' ];
		}
		$segments = self::segments( $item, $tax->hierarchical );
		if ( is_string( $segments ) ) {
			return [ 'error' => $segments ];
		}
		$parent = 0;
		foreach ( $segments as $i => $name ) {
			$term = self::find( $tax->name, $name, $parent, $tax->hierarchical );
			if ( null === $term ) {
				$rest = array_slice( $segments, $i );
				if ( ! $create ) {
					return [ 'error' => $tax->name . ' 找不到「' . implode( ' > ', array_slice( $segments, 0, $i + 1 ) ) . '」（要自動新建請帶 create_missing_terms: true；或先用 terms-list 找 ID）。' ];
				}
				foreach ( $rest as $new ) {
					$bad = self::name_error( $new );
					if ( '' !== $bad ) {
						return [ 'error' => $tax->name . ' 的新項目「' . mb_substr( $new, 0, 40 ) . '」' . $bad ];
					}
				}
				return [
					'label'   => implode( ' > ', $segments ),
					'term_id' => 0,
					'parent'  => $parent,
					'create'  => $rest,
				];
			}
			$parent = (int) $term->term_id;
		}
		return [
			'label'   => implode( ' > ', $segments ),
			'term_id' => $parent,
			'parent'  => 0,
			'create'  => [],
		];
	}

	/**
	 * 字串拆成路徑段（非階層式分類法不拆、不收「>」）。
	 *
	 * @param string $raw          字串。
	 * @param bool   $hierarchical 階層式。
	 * @return string[]|string 段落或錯誤訊息。
	 */
	public static function segments( string $raw, bool $hierarchical ) {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '項目名稱是空的。';
		}
		if ( ! $hierarchical ) {
			if ( false !== strpos( $raw, self::SEPARATOR ) ) {
				return '「' . mb_substr( $raw, 0, 40 ) . '」：這個分類法不是階層式的，不能用「父 > 子」路徑（標籤直接給名稱）。';
			}
			return [ $raw ];
		}
		$parts = array_map( 'trim', explode( self::SEPARATOR, $raw ) );
		if ( in_array( '', $parts, true ) ) {
			return '路徑「' . mb_substr( $raw, 0, 60 ) . '」有空的一段（寫法：父 > 子）。';
		}
		if ( count( $parts ) > self::MAX_DEPTH ) {
			return '路徑「' . mb_substr( $raw, 0, 60 ) . '」超過 ' . self::MAX_DEPTH . ' 層。';
		}
		return $parts;
	}

	/**
	 * 在某個上層底下找名稱或代稱相符的項目（不分大小寫；非階層式不看上層）。
	 *
	 * @param string $taxonomy     分類法。
	 * @param string $name         名稱。
	 * @param int    $parent       上層 ID。
	 * @param bool   $hierarchical 階層式。
	 */
	public static function find( string $taxonomy, string $name, int $parent, bool $hierarchical ): ?\WP_Term {
		$key = $taxonomy . '|' . ( $hierarchical ? $parent : 0 ) . '|' . mb_strtolower( $name );
		if ( isset( self::$created[ $key ] ) ) {
			$made = get_term( self::$created[ $key ], $taxonomy );
			if ( $made instanceof \WP_Term ) {
				return $made;
			}
		}
		$args = [
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => 20,
		];
		if ( $hierarchical ) {
			$args['parent'] = $parent;
		}
		foreach ( [ 'name', 'slug' ] as $field ) {
			$query          = $args;
			$query[ $field ] = 'slug' === $field ? sanitize_title( $name ) : $name;
			$terms          = get_terms( $query );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				$hit = 'slug' === $field ? $term->slug === sanitize_title( $name ) : 0 === strcasecmp( html_entity_decode( $term->name, ENT_QUOTES ), $name );
				if ( $hit ) {
					return $term;
				}
			}
		}
		return null;
	}

	/**
	 * 新項目名稱的檢查（同 terms-assign 用名稱新建：不安全 HTML、危險網址、長度）；沒問題回空字串。
	 *
	 * @param string $name 名稱。
	 */
	public static function name_error( string $name ): string {
		if ( mb_strlen( $name ) > self::MAX_NAME ) {
			return '超過 ' . self::MAX_NAME . ' 字。';
		}
		$unsafe = YSHtmlGuard::check_document( $name, '', 'taxonomies' );
		if ( is_wp_error( $unsafe ) ) {
			return '不能用：' . $unsafe->get_error_message();
		}
		$unsafe = YSHtmlGuard::check_value( $name, null, 'taxonomies', false, 0 );
		if ( is_wp_error( $unsafe ) ) {
			return '不能用：' . $unsafe->get_error_message();
		}
		return '';
	}

	/**
	 * 執行時：把規劃的項目變成 ID（缺的新建）。回傳 ID 清單與這次新建的項目。
	 *
	 * @param array{taxonomy: string, items: array<int, array<string, mixed>>} $plan 規劃。
	 * @return array{ids: int[], map: array<string, int>, created: array<int, array{taxonomy: string, term_id: int, label: string}>}|\WP_Error
	 *         map＝正規化路徑（YSPostImportPlan::norm_label）=> 項目 ID（主要分類用）。
	 */
	public static function ensure( array $plan ) {
		$tax = get_taxonomy( $plan['taxonomy'] );
		if ( ! $tax instanceof \WP_Taxonomy ) {
			return new \WP_Error( 'ys_mcp_taxonomy_not_allowed', '分類法 ' . $plan['taxonomy'] . ' 不存在。' );
		}
		$ids     = [];
		$map     = [];
		$created = [];
		foreach ( $plan['items'] as $item ) {
			if ( [] === $item['create'] ) {
				$ids[] = (int) $item['term_id'];
				$map[ YSPostImportPlan::norm_label( (string) $item['label'] ) ] = (int) $item['term_id'];
				continue;
			}
			if ( ! current_user_can( $tax->cap->manage_terms ) ) {
				self::forget( $created );
				return new \WP_Error( 'ys_mcp_forbidden', '綁定的 WordPress 帳號沒有權限新建' . $tax->labels->singular_name . '（需要 ' . $tax->cap->manage_terms . '）。' );
			}
			$parent = (int) $item['parent'];
			foreach ( $item['create'] as $name ) {
				$found = self::find( $tax->name, $name, $parent, $tax->hierarchical );
				if ( null !== $found ) {
					$parent = (int) $found->term_id;
					continue;
				}
				$bad = self::name_error( $name );
				if ( '' !== $bad ) {
					self::forget( $created );
					return new \WP_Error( 'ys_mcp_unsafe_html', $tax->name . ' 的新項目「' . mb_substr( $name, 0, 40 ) . '」' . $bad );
				}
				// wp_insert_term 會 wp_unslash 名稱（同 term-create，先加回去）。
				$made = wp_insert_term( wp_slash( $name ), $tax->name, $tax->hierarchical ? [ 'parent' => $parent ] : [] );
				if ( is_wp_error( $made ) ) {
					self::forget( $created );
					return new \WP_Error( 'ys_mcp_term_create_failed', '新建' . $tax->labels->singular_name . '「' . mb_substr( $name, 0, 40 ) . '」失敗：' . $made->get_error_message() );
				}
				$key    = $tax->name . '|' . ( $tax->hierarchical ? $parent : 0 ) . '|' . mb_strtolower( $name );
				$parent = (int) $made['term_id'];
				self::$created[ $key ] = $parent;
				$created[] = [
					'taxonomy' => $tax->name,
					'term_id'  => $parent,
					'label'    => $name,
				];
			}
			$ids[] = $parent;
			$map[ YSPostImportPlan::norm_label( (string) $item['label'] ) ] = $parent;
		}
		return [
			'ids'     => array_values( array_unique( array_filter( $ids ) ) ),
			'map'     => $map,
			'created' => $created,
		];
	}

	/**
	 * 列失敗還原：刪掉這一列新建的項目（由深到淺），並從快取拿掉。
	 *
	 * @param array<int, array{taxonomy: string, term_id: int}> $created 這一列新建的。
	 */
	public static function forget( array $created ): void {
		foreach ( array_reverse( $created ) as $made ) {
			wp_delete_term( (int) $made['term_id'], (string) $made['taxonomy'] );
			foreach ( self::$created as $key => $id ) {
				if ( $id === (int) $made['term_id'] ) {
					unset( self::$created[ $key ] );
				}
			}
		}
	}

	/**
	 * 項目的完整路徑（父 > 子）。
	 *
	 * @param \WP_Term $term 項目。
	 */
	public static function path_label( \WP_Term $term ): string {
		$names = [ $term->name ];
		foreach ( get_ancestors( (int) $term->term_id, $term->taxonomy, 'taxonomy' ) as $id ) {
			$p = get_term( (int) $id, $term->taxonomy );
			if ( $p instanceof \WP_Term ) {
				array_unshift( $names, $p->name );
			}
		}
		return implode( ' > ', $names );
	}
}
