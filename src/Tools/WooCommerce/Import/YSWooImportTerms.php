<?php
/**
 * 商品匯入：分類、標籤、品牌、運送類別、全域屬性詞的解析與（選擇性）建立。
 *
 * 分類與品牌收 term id 或「父 > 子」路徑：先找現有的——路徑從最後一段往上比對父層，前面的段可以省略（「鞋」「男裝 > 鞋」都行），
 * 比對到剛好一個才算；對到多個 → 錯誤並列候選（完整路徑）。名稱比對不分大小寫、HTML 實體先解開（WordPress 把 & 存成 &amp;）。
 * 找不到時：create_missing_terms=true 才建立，這時把路徑當成從最上層開始的完整路徑，沿路找現有的父層、建出缺的那幾層；
 * 沒開就是錯誤（列出名稱相近的候選）。標籤收 id 或名稱（沒有階層）。
 * 整個分類法一次讀進記憶體（同一個請求只讀一次），不逐筆查資料庫。之後只跟著這個分類法自己的 created_term、edited_term、
 * delete_term 補上、改掉或拿掉那一個詞（存商品時其他分類法的詞有變動也不重讀；審查 6）；背景工作每段開始呼叫 forget()
 * 重讀一次（別的程序可能改過）。
 * 解析（plan）只讀不寫；建立（resolve_for_write）在寫商品時做，建出來的 id 記在 $created 裡，也直接補進索引
 *（失敗時呼叫端用 delete_unused() 刪掉：只刪這一列自己建的、而且 term_relationships 裡沒有任何物件掛著、也沒有子層的）。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Admin\YSAdminUi;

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

	/** @var array<string, array{terms: array<int, array{id:int, name:string, slug:string, norm:string, parent:int}>, by_norm: array<string, int[]>, by_slug: array<string, int>}> */
	private static array $index = [];

	/** @var bool 詞的 hook 掛了沒。 */
	private static bool $hooked = false;

	/**
	 * 分類法的名稱（訊息用；接在句子裡，英文小寫）。
	 *
	 * @param string $taxonomy 分類法。
	 */
	public static function label( string $taxonomy ): string {
		$map = [
			self::CAT      => YSAdminUi::pick( __( '分類|句子裡', 'ys-mcp' ) ),
			self::TAG      => YSAdminUi::pick( __( '標籤|句子裡', 'ys-mcp' ) ),
			self::BRAND    => YSAdminUi::pick( __( '品牌|句子裡', 'ys-mcp' ) ),
			self::SHIPPING => YSAdminUi::pick( __( '運送類別|句子裡', 'ys-mcp' ) ),
		];
		if ( isset( $map[ $taxonomy ] ) ) {
			return $map[ $taxonomy ];
		}
		return 0 === strpos( $taxonomy, 'pa_' ) ? sprintf( /* translators: %s: 屬性的分類法 */ __( '屬性 %s 的選項', 'ys-mcp' ), $taxonomy ) : $taxonomy;
	}

	/**
	 * 清掉記憶體索引（下次用到時重讀；背景工作每段開始呼叫）。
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
	 * 分類法的索引（第一次用到時整個讀進來，之後跟著詞的 hook 更新）。
	 *
	 * @param string $taxonomy 分類法。
	 * @return array{terms: array<int, array{id:int, name:string, slug:string, norm:string, parent:int}>, by_norm: array<string, int[]>, by_slug: array<string, int>}
	 */
	private static function index( string $taxonomy ): array {
		self::hook();
		if ( isset( self::$index[ $taxonomy ] ) ) {
			return self::$index[ $taxonomy ];
		}
		self::$index[ $taxonomy ] = [
			'terms'   => [],
			'by_norm' => [],
			'by_slug' => [],
		];
		$rows = taxonomy_exists( $taxonomy ) ? get_terms(
			[
				'taxonomy'               => $taxonomy,
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
				'orderby'                => 'term_id',
			]
		) : [];
		foreach ( is_array( $rows ) ? $rows : [] as $t ) {
			if ( $t instanceof \WP_Term ) {
				self::put_term( $taxonomy, $t );
			}
		}
		return self::$index[ $taxonomy ];
	}

	/** 掛詞的 hook（一次）：已經讀進來的分類法只補、改、拿掉那一個詞。 */
	private static function hook(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'created_term', [ self::class, 'on_term_saved' ], 10, 3 );
		add_action( 'edited_term', [ self::class, 'on_term_saved' ], 10, 3 );
		add_action( 'delete_term', [ self::class, 'on_term_deleted' ], 10, 3 );
	}

	/**
	 * hook：詞新增或修改了（只處理已經讀進來的分類法）。
	 *
	 * @param int    $term_id  term id。
	 * @param int    $tt_id    term_taxonomy id。
	 * @param string $taxonomy 分類法。
	 */
	public static function on_term_saved( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		unset( $tt_id );
		$taxonomy = (string) $taxonomy;
		if ( ! isset( self::$index[ $taxonomy ] ) ) {
			return;
		}
		$term = get_term( (int) $term_id, $taxonomy );
		if ( $term instanceof \WP_Term ) {
			self::put_term( $taxonomy, $term );
		}
	}

	/**
	 * hook：詞刪掉了。
	 *
	 * @param int    $term_id  term id。
	 * @param int    $tt_id    term_taxonomy id。
	 * @param string $taxonomy 分類法。
	 */
	public static function on_term_deleted( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		unset( $tt_id );
		$taxonomy = (string) $taxonomy;
		if ( isset( self::$index[ $taxonomy ] ) ) {
			self::drop_term( $taxonomy, (int) $term_id );
		}
	}

	/**
	 * 把一個詞放進索引（已經有就先拿掉舊的名稱與代稱對照）。
	 *
	 * @param string   $taxonomy 分類法。
	 * @param \WP_Term $t        詞。
	 */
	private static function put_term( string $taxonomy, \WP_Term $t ): void {
		$id = (int) $t->term_id;
		self::drop_term( $taxonomy, $id );
		$name = html_entity_decode( (string) $t->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$norm = self::norm( $name );
		self::$index[ $taxonomy ]['terms'][ $id ]                     = [
			'id'     => $id,
			'name'   => $name,
			'slug'   => (string) $t->slug,
			'norm'   => $norm,
			'parent' => (int) $t->parent,
		];
		self::$index[ $taxonomy ]['by_norm'][ $norm ][]               = $id;
		self::$index[ $taxonomy ]['by_slug'][ (string) $t->slug ]     = $id;
	}

	/**
	 * 從索引拿掉一個詞。
	 *
	 * @param string $taxonomy 分類法。
	 * @param int    $id       term id。
	 */
	private static function drop_term( string $taxonomy, int $id ): void {
		$old = self::$index[ $taxonomy ]['terms'][ $id ] ?? null;
		if ( null === $old ) {
			return;
		}
		unset( self::$index[ $taxonomy ]['terms'][ $id ] );
		$left = array_values( array_diff( self::$index[ $taxonomy ]['by_norm'][ $old['norm'] ] ?? [], [ $id ] ) );
		if ( [] === $left ) {
			unset( self::$index[ $taxonomy ]['by_norm'][ $old['norm'] ] );
		} else {
			self::$index[ $taxonomy ]['by_norm'][ $old['norm'] ] = $left;
		}
		if ( ( self::$index[ $taxonomy ]['by_slug'][ $old['slug'] ] ?? 0 ) === $id ) {
			unset( self::$index[ $taxonomy ]['by_slug'][ $old['slug'] ] );
		}
	}

	/**
	 * 測具用：這個分類法現在有沒有讀進記憶體。
	 *
	 * @param string $taxonomy 分類法。
	 */
	public static function loaded( string $taxonomy ): bool {
		return isset( self::$index[ $taxonomy ] );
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
			$out['errors'][] = sprintf( /* translators: 1: 位置 2: 內容 */ __( '站上沒有%1$s分類法（%2$s）。', 'ys-mcp' ), $label, $taxonomy );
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
				// 1.4.0 第五次審查 F1：要新建的名稱也不收會讀資料的短代碼（分類名稱會被巨集、動態標籤接進會執行短代碼的地方）。
				$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $walk['missing'], null, $label );
				if ( is_wp_error( $sc ) ) {
					$out['errors'][] = $sc->get_error_message();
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
			return new \WP_Error( 'bad_value', sprintf( /* translators: 1: 位置 2: ID */ __( '找不到%1$s id %2$s。', 'ys-mcp' ), $label, $id ) );
		}
		if ( ! is_string( $value ) ) {
			return new \WP_Error( 'bad_value', sprintf( /* translators: %s: 位置 */ __( '%s要是 id 或名稱。', 'ys-mcp' ), $label ) );
		}
		$segments = self::segments( $value );
		if ( [] === $segments ) {
			return new \WP_Error( 'bad_value', sprintf( /* translators: %s: 位置 */ __( '%s是空的。', 'ys-mcp' ), $label ) );
		}
		if ( count( $segments ) > self::MAX_DEPTH ) {
			return new \WP_Error( 'bad_value', sprintf( /* translators: 1: 位置 2: 上限 */ __( '%1$s路徑太深（最多 %2$s 層）。', 'ys-mcp' ), $label, self::MAX_DEPTH ) );
		}
		foreach ( $segments as $seg ) {
			if ( mb_strlen( $seg ) > self::MAX_NAME ) {
				return new \WP_Error( 'bad_value', sprintf( /* translators: 1: 位置 2: 內容 3: 上限 */ __( '%1$s名稱「%2$s…」超過 %3$s 字。', 'ys-mcp' ), $label, mb_substr( $seg, 0, 30 ), self::MAX_NAME ) );
			}
		}
		$hierarchical = is_taxonomy_hierarchical( $taxonomy );
		if ( ! $hierarchical && count( $segments ) > 1 ) {
			return new \WP_Error( 'bad_value', sprintf( /* translators: 1: 位置 2: 內容 */ __( '%1$s沒有階層，不能用「>」路徑：%2$s。', 'ys-mcp' ), $label, $value ) );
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
			$candidates = array_map( fn( int $id ): string => sprintf( /* translators: 1: 內容 2: ID */ __( '%1$s（id %2$s）', 'ys-mcp' ), self::path( $taxonomy, $id ), $id ), array_slice( $hits, 0, 10 ) );
			return new \WP_Error( 'ambiguous', sprintf( /* translators: 1: 位置 2: 內容 3: 數量 4: 清單 */ __( '%1$s「%2$s」對到 %3$s 個，請寫完整的「父 > 子」路徑或改用 id：%4$s', 'ys-mcp' ), $label, $value, count( $hits ), implode( __( '；', 'ys-mcp' ), $candidates ) ) );
		}
		$candidates = array_map( fn( int $id ): string => sprintf( /* translators: 1: 內容 2: ID */ __( '%1$s（id %2$s）', 'ys-mcp' ), self::path( $taxonomy, $id ), $id ), array_slice( $same, 0, 10 ) );
		$kind       = __( '同名但路徑不同的有', 'ys-mcp' );
		if ( [] === $candidates ) {
			$kind = __( '名稱相近的有', 'ys-mcp' );
			foreach ( $index['terms'] as $id => $t ) {
				if ( '' !== $last && false !== mb_strpos( $t['norm'], $last ) ) {
					$candidates[] = sprintf( /* translators: 1: 內容 2: ID */ __( '%1$s（id %2$s）', 'ys-mcp' ), self::path( $taxonomy, $id ), $id );
					if ( count( $candidates ) >= 10 ) {
						break;
					}
				}
			}
		}
		return new \WP_Error( 'not_found', [] !== $candidates ? sprintf( /* translators: 1: 位置 2: 內容 3: 內容 4: 清單 */ __( '找不到%1$s「%2$s」（要自動建立請帶 create_missing_terms: true）。%3$s：%4$s', 'ys-mcp' ), $label, $value, $kind, implode( __( '；', 'ys-mcp' ), $candidates ) ) : sprintf( /* translators: 1: 位置 2: 內容 */ __( '找不到%1$s「%2$s」（要自動建立請帶 create_missing_terms: true）。', 'ys-mcp' ), $label, $value ) );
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
				return new \WP_Error( 'ambiguous', sprintf( /* translators: 1: 位置 2: 清單 */ __( '%1$s「%2$s」有不只一個，請改用 id。', 'ys-mcp' ), $label, implode( ' > ', array_slice( $segments, 0, $i + 1 ) ) ) );
			}
			$parent = $kids[0];
		}
		$missing = array_slice( $segments, $i );
		if ( [] === $missing ) {
			return new \WP_Error( 'ambiguous', sprintf( /* translators: 1: 位置 2: 內容 */ __( '%1$s「%2$s」已經存在，但比對不到唯一的一個，請改用 id。', 'ys-mcp' ), $label, $value ) );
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
		$sc     = \YangSheep\MCP\Security\YSShortcodeGuard::check_value( $walk['missing'], null, self::label( $taxonomy ) );
		if ( is_wp_error( $sc ) ) {
			return $sc;
		}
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
			// 建出來的詞直接補進索引（created_term hook 也會補；這裡再補一次，hook 被拿掉時也對）。
			$term = get_term( $parent, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				self::put_term( $taxonomy, $term );
			}
		}
		return $parent;
	}

	/**
	 * 刪掉這一列自己建立、但沒有任何物件掛著的詞（失敗還原用；由子到父刪）。
	 * 「有沒有物件掛著」直接查 term_relationships（count 欄位只算已發布的、而且可能還沒更新；審查 13），有子層的也不刪。
	 *
	 * @param string $taxonomy 分類法。
	 * @param int[]  $ids      這一列建立的 id。
	 */
	public static function delete_unused( string $taxonomy, array $ids ): void {
		global $wpdb;
		foreach ( array_reverse( $ids ) as $id ) {
			$tt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND taxonomy = %s", (int) $id, $taxonomy ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $tt <= 0 ) {
				continue;
			}
			$used = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = %d", $tt ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$kids = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE parent = %d AND taxonomy = %s", (int) $id, $taxonomy ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $used > 0 || $kids > 0 ) {
				continue;
			}
			wp_delete_term( (int) $id, $taxonomy );
			if ( isset( self::$index[ $taxonomy ] ) ) {
				self::drop_term( $taxonomy, (int) $id );
			}
		}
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
			return isset( $index['terms'][ $value ] ) ? $value : new \WP_Error( 'bad_value', sprintf( /* translators: %s: 內容 */ __( '找不到運送類別 id %s。', 'ys-mcp' ), $value ) );
		}
		$value = trim( (string) $value );
		if ( isset( $index['by_slug'][ $value ] ) ) {
			return $index['by_slug'][ $value ];
		}
		$hits = $index['by_norm'][ self::norm( $value ) ] ?? [];
		if ( 1 === count( $hits ) ) {
			return $hits[0];
		}
		return new \WP_Error( 'bad_value', sprintf( /* translators: %s: 內容 */ __( '找不到運送類別「%s」（不會自動建立，請先到 WooCommerce → 設定 → 運送 → 類別新增）。', 'ys-mcp' ), $value ) );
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
