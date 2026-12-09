<?php
/**
 * 商品匯入：分類、標籤、品牌、運送類別、全域屬性詞的解析與（選擇性）建立。
 *
 * 分類與品牌收 term id 或「父 > 子」路徑：先找現有的——路徑從最後一段往上比對父層，前面的段可以省略（「鞋」「男裝 > 鞋」都行），
 * 比對到剛好一個才算；對到多個 → 錯誤並列候選（完整路徑）。名稱比對不分大小寫、HTML 實體先解開（WordPress 把 & 存成 &amp;）。
 * 找不到時：create_missing_terms=true 才建立，這時把路徑當成從最上層開始的完整路徑，沿路找現有的父層、建出缺的那幾層；
 * 沒開就是錯誤（列出名稱相近的候選）。標籤收 id 或名稱（沒有階層）。
 * 整個分類法一次讀進記憶體（同一個請求只讀一次；有人新增或改了詞就重讀），不逐筆查資料庫。
 * 解析（plan）只讀不寫；建立（resolve_for_write）在寫商品時做，建出來的 id 記在 $created 裡（失敗時呼叫端可以刪掉沒用到的）。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

defined( 'ABSPATH' ) || exit;

final class YSWooImportTerms {

	public const CAT      = 'product_cat';
	public const TAG      = 'product_tag';
	public const BRAND    = 'product_brand';
	public const SHIPPING = 'product_shipping_class';

	/** 路徑最多幾層。 */
	public const MAX_DEPTH = 8;

	/** 名稱最長幾字。 */
	public const MAX_NAME = 200;

	/** @var array<string, array{terms: array<int, array{id:int, name:string, slug:string, norm:string, parent:int}>, by_norm: array<string, int[]>, by_slug: array<string, int>, changed: string}> */
	private static array $index = [];

	/**
	 * 分類法的中文名稱（訊息用）。
	 *
	 * @param string $taxonomy 分類法。
	 */
	public static function label( string $taxonomy ): string {
		$map = [
			self::CAT      => '分類',
			self::TAG      => '標籤',
			self::BRAND    => '品牌',
			self::SHIPPING => '運送類別',
		];
		if ( isset( $map[ $taxonomy ] ) ) {
			return $map[ $taxonomy ];
		}
		return 0 === strpos( $taxonomy, 'pa_' ) ? '屬性 ' . $taxonomy . ' 的選項' : $taxonomy;
	}

	/**
	 * 清掉記憶體索引。
	 *
	 * @param string $taxonomy 分類法；空字串＝全部。
	 */
	public static function forget( string $taxonomy = '' ): void {
		if ( '' === $taxonomy ) {
			self::$index = [];
			return;
		}
		unset( self::$index[ $taxonomy ] );
	}

	/**
	 * 名稱正規化：解 HTML 實體、合併空白、小寫。
	 *
	 * @param string $name 名稱。
	 */
	public static function norm( string $name ): string {
		$name = html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
	}

	/**
	 * 分類法的索引。
	 *
	 * @param string $taxonomy 分類法。
	 * @return array{terms: array<int, array{id:int, name:string, slug:string, norm:string, parent:int}>, by_norm: array<string, int[]>, by_slug: array<string, int>, changed: string}
	 */
	private static function index( string $taxonomy ): array {
		$changed = function_exists( 'wp_cache_get_last_changed' ) ? (string) wp_cache_get_last_changed( 'terms' ) : '';
		if ( isset( self::$index[ $taxonomy ] ) && self::$index[ $taxonomy ]['changed'] === $changed ) {
			return self::$index[ $taxonomy ];
		}
		$terms   = [];
		$by_norm = [];
		$by_slug = [];
		$rows    = taxonomy_exists( $taxonomy ) ? get_terms(
			[
				'taxonomy'               => $taxonomy,
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
				'orderby'                => 'term_id',
			]
		) : [];
		foreach ( is_array( $rows ) ? $rows : [] as $t ) {
			if ( ! $t instanceof \WP_Term ) {
				continue;
			}
			$name                    = html_entity_decode( (string) $t->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$norm                    = self::norm( $name );
			$terms[ $t->term_id ]    = [
				'id'     => (int) $t->term_id,
				'name'   => $name,
				'slug'   => (string) $t->slug,
				'norm'   => $norm,
				'parent' => (int) $t->parent,
			];
			$by_norm[ $norm ][]      = (int) $t->term_id;
			$by_slug[ (string) $t->slug ] = (int) $t->term_id;
		}
		self::$index[ $taxonomy ] = [
			'terms'   => $terms,
			'by_norm' => $by_norm,
			'by_slug' => $by_slug,
			'changed' => $changed,
		];
		return self::$index[ $taxonomy ];
	}

	/**
	 * 詞的完整路徑（「父 > 子」）。
	 *
	 * @param string $taxonomy 分類法。
	 * @param int    $id       term id。
	 */
	public static function path( string $taxonomy, int $id ): string {
		$terms = self::index( $taxonomy )['terms'];
		$names = [];
		$seen  = [];
		while ( $id > 0 && isset( $terms[ $id ] ) && ! isset( $seen[ $id ] ) && count( $names ) < 20 ) {
			$seen[ $id ] = true;
			array_unshift( $names, $terms[ $id ]['name'] );
			$id = $terms[ $id ]['parent'];
		}
		return implode( ' > ', $names );
	}

	/**
	 * 拆路徑（全形＞也算）：每段去頭尾空白，空的段丟掉。
	 *
	 * @param string $path 路徑。
	 * @return string[]
	 */
	public static function segments( string $path ): array {
		$parts = explode( '>', str_replace( '＞', '>', $path ) );
		$out   = [];
		foreach ( $parts as $p ) {
			$p = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $p ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			if ( '' !== $p ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * 解析一組值（唯讀）。
	 *
	 * @param string            $taxonomy 分類法。
	 * @param array<int, mixed> $values   id（整數）或路徑／名稱（字串）。
	 * @param bool              $create   找不到時規劃建立。
	 * @return array{ids: int[], create: string[], errors: string[]} create＝要建立的路徑（顯示用）。
	 */
	public static function plan( string $taxonomy, array $values, bool $create ): array {
		$label = self::label( $taxonomy );
		$out   = [
			'ids'    => [],
			'create' => [],
			'errors' => [],
		];
		if ( ! taxonomy_exists( $taxonomy ) ) {
			$out['errors'][] = "站上沒有{$label}分類法（{$taxonomy}）。";
			return $out;
		}
		foreach ( $values as $value ) {
			$found = self::find( $taxonomy, $value );
			if ( is_int( $found ) ) {
				$out['ids'][] = $found;
				continue;
			}
			if ( 'not_found' === $found->get_error_code() && $create && is_string( $value ) ) {
				$walk = self::walk( $taxonomy, (string) $value );
				if ( is_wp_error( $walk ) ) {
					$out['errors'][] = $walk->get_error_message();
					continue;
				}
				$out['create'][] = implode( ' > ', array_merge( '' !== $walk['parent_path'] ? [ $walk['parent_path'] ] : [], $walk['missing'] ) );
				continue;
			}
			$out['errors'][] = $found->get_error_message();
		}
		$out['ids']    = array_values( array_unique( $out['ids'] ) );
		$out['create'] = array_values( array_unique( $out['create'] ) );
		return $out;
	}

	/**
	 * 寫入時解析並建立缺的詞。
	 *
	 * @param string            $taxonomy 分類法。
	 * @param array<int, mixed> $values   值。
	 * @param bool              $create   可以建立。
	 * @param int[]             $created  （傳址）這次建立的 term id。
	 * @return int[]|\WP_Error
	 */
	public static function resolve_for_write( string $taxonomy, array $values, bool $create, array &$created ) {
		$ids = [];
		foreach ( $values as $value ) {
			$found = self::find( $taxonomy, $value );
			if ( is_int( $found ) ) {
				$ids[] = $found;
				continue;
			}
			if ( 'not_found' !== $found->get_error_code() || ! $create || ! is_string( $value ) ) {
				return $found;
			}
			$made = self::create_path( $taxonomy, (string) $value, $created );
			if ( is_wp_error( $made ) ) {
				return $made;
			}
			$ids[] = $made;
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * 找現有的一個詞。
	 *
	 * @param string $taxonomy 分類法。
	 * @param mixed  $value    id 或路徑／名稱。
	 * @return int|\WP_Error 錯誤碼 not_found／ambiguous／bad_value。
	 */
	public static function find( string $taxonomy, $value ) {
		$label = self::label( $taxonomy );
		$index = self::index( $taxonomy );
		if ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^id:(\d+)$/', trim( $value ), $m ) ) ) {
			$id = is_int( $value ) ? $value : (int) $m[1];
			if ( isset( $index['terms'][ $id ] ) ) {
				return $id;
			}
			return new \WP_Error( 'bad_value', "找不到{$label} id {$id}。" );
		}
		if ( ! is_string( $value ) ) {
			return new \WP_Error( 'bad_value', "{$label}要是 id 或名稱。" );
		}
		$segments = self::segments( $value );
		if ( [] === $segments ) {
			return new \WP_Error( 'bad_value', "{$label}是空的。" );
		}
		if ( count( $segments ) > self::MAX_DEPTH ) {
			return new \WP_Error( 'bad_value', "{$label}路徑太深（最多 " . self::MAX_DEPTH . ' 層）。' );
		}
		foreach ( $segments as $seg ) {
			if ( mb_strlen( $seg ) > self::MAX_NAME ) {
				return new \WP_Error( 'bad_value', "{$label}名稱「" . mb_substr( $seg, 0, 30 ) . '…」超過 ' . self::MAX_NAME . ' 字。' );
			}
		}
		$hierarchical = is_taxonomy_hierarchical( $taxonomy );
		if ( ! $hierarchical && count( $segments ) > 1 ) {
			return new \WP_Error( 'bad_value', "{$label}沒有階層，不能用「>」路徑：{$value}。" );
		}
		$norms = array_map( [ self::class, 'norm' ], $segments );
		$last  = (string) end( $norms );
		$same  = $index['by_norm'][ $last ] ?? [];
		// 只有一段、而且剛好是某個詞的代稱（slug）也算（匯出檔常見）。
		if ( [] === $same && 1 === count( $segments ) && isset( $index['by_slug'][ sanitize_title( $segments[0] ) ] ) && $segments[0] === sanitize_title( $segments[0] ) ) {
			return $index['by_slug'][ $segments[0] ];
		}
		$hits = [];
		foreach ( $same as $id ) {
			if ( self::ancestors_match( $index['terms'], $id, array_slice( $norms, 0, -1 ) ) ) {
				$hits[] = $id;
			}
		}
		if ( 1 === count( $hits ) ) {
			return $hits[0];
		}
		if ( count( $hits ) > 1 ) {
			$candidates = array_map( fn( int $id ): string => self::path( $taxonomy, $id ) . "（id {$id}）", array_slice( $hits, 0, 10 ) );
			return new \WP_Error( 'ambiguous', "{$label}「{$value}」對到 " . count( $hits ) . ' 個，請寫完整的「父 > 子」路徑或改用 id：' . implode( '；', $candidates ) );
		}
		$candidates = array_map( fn( int $id ): string => self::path( $taxonomy, $id ) . "（id {$id}）", array_slice( $same, 0, 10 ) );
		$kind       = '同名但路徑不同的有';
		if ( [] === $candidates ) {
			$kind = '名稱相近的有';
			foreach ( $index['terms'] as $id => $t ) {
				if ( '' !== $last && false !== mb_strpos( $t['norm'], $last ) ) {
					$candidates[] = self::path( $taxonomy, $id ) . "（id {$id}）";
					if ( count( $candidates ) >= 10 ) {
						break;
					}
				}
			}
		}
		return new \WP_Error( 'not_found', "找不到{$label}「{$value}」（要自動建立請帶 create_missing_terms: true）。" . ( [] !== $candidates ? $kind . '：' . implode( '；', $candidates ) : '' ) );
	}

	/**
	 * 把路徑當成從最上層開始的完整路徑：沿路找現有的層，回傳最後一個現有的父層與缺的段（唯讀）。
	 *
	 * @param string $taxonomy 分類法。
	 * @param string $value    路徑。
	 * @return array{parent: int, parent_path: string, missing: string[]}|\WP_Error
	 */
	private static function walk( string $taxonomy, string $value ) {
		$label    = self::label( $taxonomy );
		$index    = self::index( $taxonomy );
		$segments = self::segments( $value );
		$parent   = 0;
		$i        = 0;
		for ( ; $i < count( $segments ); $i++ ) {
			$norm = self::norm( $segments[ $i ] );
			$kids = array_values( array_filter( $index['by_norm'][ $norm ] ?? [], static fn( int $id ): bool => $index['terms'][ $id ]['parent'] === $parent ) );
			if ( [] === $kids ) {
				break;
			}
			if ( count( $kids ) > 1 ) {
				return new \WP_Error( 'ambiguous', "{$label}「" . implode( ' > ', array_slice( $segments, 0, $i + 1 ) ) . '」有不只一個，請改用 id。' );
			}
			$parent = $kids[0];
		}
		$missing = array_slice( $segments, $i );
		if ( [] === $missing ) {
			return new \WP_Error( 'ambiguous', "{$label}「{$value}」已經存在，但比對不到唯一的一個，請改用 id。" );
		}
		return [
			'parent'      => $parent,
			'parent_path' => $parent > 0 ? self::path( $taxonomy, $parent ) : '',
			'missing'     => $missing,
		];
	}

	/**
	 * 建立缺的層。
	 *
	 * @param string $taxonomy 分類法。
	 * @param string $value    路徑。
	 * @param int[]  $created  （傳址）建立的 id。
	 * @return int|\WP_Error 最後一層的 id。
	 */
	private static function create_path( string $taxonomy, string $value, array &$created ) {
		$walk = self::walk( $taxonomy, $value );
		if ( is_wp_error( $walk ) ) {
			return $walk;
		}
		$parent = $walk['parent'];
		foreach ( $walk['missing'] as $name ) {
			$args = is_taxonomy_hierarchical( $taxonomy ) ? [ 'parent' => $parent ] : [];
			$made = wp_insert_term( $name, $taxonomy, $args );
			if ( is_wp_error( $made ) ) {
				$existing = $made->get_error_data( 'term_exists' );
				if ( is_numeric( $existing ) ) {
					$parent = (int) $existing;
					continue;
				}
				return new \WP_Error( 'create_failed', self::label( $taxonomy ) . "「{$name}」建立失敗：" . $made->get_error_message() );
			}
			$parent    = (int) $made['term_id'];
			$created[] = $parent;
		}
		self::forget( $taxonomy );
		return $parent;
	}

	/**
	 * 刪掉這次建立、但沒有任何東西用到的詞（失敗還原用；由子到父刪）。
	 *
	 * @param string $taxonomy 分類法。
	 * @param int[]  $ids      建立的 id。
	 */
	public static function delete_unused( string $taxonomy, array $ids ): void {
		foreach ( array_reverse( $ids ) as $id ) {
			clean_term_cache( (int) $id, $taxonomy );
			$term = get_term( (int) $id, $taxonomy );
			if ( ! $term instanceof \WP_Term || (int) $term->count > 0 ) {
				continue;
			}
			$children = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'parent'     => (int) $id,
					'hide_empty' => false,
					'fields'     => 'ids',
				]
			);
			if ( is_array( $children ) && [] !== $children ) {
				continue;
			}
			wp_delete_term( (int) $id, $taxonomy );
		}
		self::forget( $taxonomy );
	}

	/**
	 * 詞的上層依序符合路徑前面幾段（由近到遠比）。
	 *
	 * @param array<int, array{id:int, name:string, slug:string, norm:string, parent:int}> $terms    索引。
	 * @param int                                                                         $id       詞。
	 * @param string[]                                                                    $segments 前面幾段（正規化過）。
	 */
	private static function ancestors_match( array $terms, int $id, array $segments ): bool {
		$parent = $terms[ $id ]['parent'] ?? 0;
		for ( $i = count( $segments ) - 1; $i >= 0; $i-- ) {
			if ( $parent <= 0 || ! isset( $terms[ $parent ] ) || $terms[ $parent ]['norm'] !== $segments[ $i ] ) {
				return false;
			}
			$parent = $terms[ $parent ]['parent'];
		}
		return true;
	}

	/**
	 * 運送類別：id、代稱或名稱（不建立）。
	 *
	 * @param mixed $value 值。
	 * @return int|\WP_Error 0＝清除。
	 */
	public static function shipping_class( $value ) {
		if ( '' === $value || 0 === $value ) {
			return 0;
		}
		$index = self::index( self::SHIPPING );
		if ( is_int( $value ) ) {
			return isset( $index['terms'][ $value ] ) ? $value : new \WP_Error( 'bad_value', "找不到運送類別 id {$value}。" );
		}
		$value = trim( (string) $value );
		if ( isset( $index['by_slug'][ $value ] ) ) {
			return $index['by_slug'][ $value ];
		}
		$hits = $index['by_norm'][ self::norm( $value ) ] ?? [];
		if ( 1 === count( $hits ) ) {
			return $hits[0];
		}
		return new \WP_Error( 'bad_value', "找不到運送類別「{$value}」（不會自動建立，請先到 WooCommerce → 設定 → 運送 → 類別新增）。" );
	}

	/**
	 * 詞的代稱（全域屬性的變體值存代稱）。
	 *
	 * @param string $taxonomy 分類法。
	 * @param int    $id       id。
	 */
	public static function slug( string $taxonomy, int $id ): string {
		return (string) ( self::index( $taxonomy )['terms'][ $id ]['slug'] ?? '' );
	}

	/**
	 * 詞的名稱。
	 *
	 * @param string $taxonomy 分類法。
	 * @param int    $id       id。
	 */
	public static function name( string $taxonomy, int $id ): string {
		return (string) ( self::index( $taxonomy )['terms'][ $id ]['name'] ?? '' );
	}

	/**
	 * 用代稱找 id（全域屬性選項：變體存的是代稱）。
	 *
	 * @param string $taxonomy 分類法。
	 * @param string $slug     代稱。
	 */
	public static function id_by_slug( string $taxonomy, string $slug ): int {
		return (int) ( self::index( $taxonomy )['by_slug'][ $slug ] ?? 0 );
	}
}
