<?php
/**
 * elementor 工具包：元素樹的純操作（找、讀、插、刪、搬、產生 ID、摘要）
 *
 * 樹＝_elementor_data 解碼後的陣列：每個元素 { id, elType, widgetType?, settings, elements, isInner? }。
 * 「路徑」是從頂層開始的索引陣列，例 [0, 2] ＝第 1 個頂層元素的第 3 個子元素。
 * 這裡只處理陣列，不碰資料庫，方便自我測試。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

defined( 'ABSPATH' ) || exit;

final class YSElementorTree {

	/** 摘要裡抓文字的設定鍵（依序）。 */
	private const TEXT_KEYS = [ 'title', 'editor', 'text', 'description_text', 'title_text', 'caption', 'testimonial_content', 'alert_title', 'paragraph', 'html', 'button_text', 'tab_title' ];

	/** 產生一個 8 碼小寫 hex 的元素 ID（Elementor 的格式）。 */
	public static function new_id(): string {
		return bin2hex( random_bytes( 4 ) );
	}

	/**
	 * 走訪每個元素：callback( array $node, int[] $path )。
	 *
	 * @param array<int, mixed> $nodes 元素清單。
	 * @param callable          $fn    callback。
	 * @param int[]             $path  目前路徑。
	 */
	public static function walk( array $nodes, callable $fn, array $path = [] ): void {
		foreach ( array_values( $nodes ) as $i => $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$here = array_merge( $path, [ $i ] );
			$fn( $node, $here );
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				self::walk( $node['elements'], $fn, $here );
			}
		}
	}

	/**
	 * 找出 ID 符合的所有路徑。
	 *
	 * @param array<int, mixed> $tree 樹。
	 * @param string            $id   元素 ID。
	 * @return array<int, int[]>
	 */
	public static function locate( array $tree, string $id ): array {
		$found = [];
		self::walk(
			$tree,
			static function ( array $node, array $path ) use ( $id, &$found ): void {
				if ( isset( $node['id'] ) && (string) $node['id'] === $id ) {
					$found[] = $path;
				}
			}
		);
		return $found;
	}

	/**
	 * ID 對應到唯一一條路徑；找不到或重複都回 WP_Error。
	 *
	 * @param array<int, mixed> $tree 樹。
	 * @param string            $id   元素 ID。
	 * @return int[]|\WP_Error
	 */
	public static function resolve_one( array $tree, string $id ) {
		$id = trim( $id );
		if ( '' === $id ) {
			return new \WP_Error( 'missing_element_id', '缺少 element_id：請先用 page-read 取得元素 ID。' );
		}
		$found = self::locate( $tree, $id );
		if ( [] === $found ) {
			return new \WP_Error( 'element_not_found', '這頁沒有 ID 為「' . $id . '」的元素。請重新 page-read（版面重做過 ID 會變）。' );
		}
		if ( count( $found ) > 1 ) {
			return new \WP_Error( 'element_id_ambiguous', 'ID「' . $id . '」在這頁出現 ' . count( $found ) . ' 次，無法判斷要改哪一個。請使用者在 Elementor 編輯器重新存檔一次（會重給 ID）。' );
		}
		return $found[0];
	}

	/**
	 * 讀某條路徑上的元素。
	 *
	 * @param array<int, mixed> $tree 樹。
	 * @param int[]             $path 路徑。
	 * @return array<string, mixed>|null
	 */
	public static function node_at( array $tree, array $path ): ?array {
		$nodes = $tree;
		$node  = null;
		foreach ( $path as $index ) {
			$nodes = array_values( $nodes );
			if ( ! isset( $nodes[ (int) $index ] ) || ! is_array( $nodes[ (int) $index ] ) ) {
				return null;
			}
			$node  = $nodes[ (int) $index ];
			$nodes = isset( $node['elements'] ) && is_array( $node['elements'] ) ? $node['elements'] : [];
		}
		return $node;
	}

	/**
	 * 對某條路徑上的元素套用修改（傳參考）。
	 *
	 * @param array<int, mixed> $tree   樹（會被修改）。
	 * @param int[]             $path   路徑。
	 * @param callable          $mutate function( array &$node ): true|\WP_Error。
	 * @return true|\WP_Error
	 */
	public static function apply_at( array &$tree, array $path, callable $mutate ) {
		if ( [] === $path ) {
			return new \WP_Error( 'invalid_path', '內部錯誤：路徑是空的。' );
		}
		$tree  = array_values( $tree );
		$index = (int) array_shift( $path );
		if ( ! isset( $tree[ $index ] ) || ! is_array( $tree[ $index ] ) ) {
			return new \WP_Error( 'invalid_path', '內部錯誤：路徑已經對不上。' );
		}
		if ( [] === $path ) {
			return $mutate( $tree[ $index ] );
		}
		if ( ! isset( $tree[ $index ]['elements'] ) || ! is_array( $tree[ $index ]['elements'] ) ) {
			return new \WP_Error( 'invalid_path', '內部錯誤：路徑走進沒有子元素的元素。' );
		}
		return self::apply_at( $tree[ $index ]['elements'], $path, $mutate );
	}

	/**
	 * 拿掉某條路徑上的元素並回傳它；路徑不存在回 null。
	 *
	 * @param array<int, mixed> $tree 樹（會被修改）。
	 * @param int[]             $path 路徑。
	 * @return array<string, mixed>|null
	 */
	public static function remove_at( array &$tree, array $path ): ?array {
		if ( [] === $path ) {
			return null;
		}
		$last    = (int) array_pop( $path );
		$removed = null;
		$take    = static function ( array &$children ) use ( $last, &$removed ): void {
			$children = array_values( $children );
			if ( isset( $children[ $last ] ) && is_array( $children[ $last ] ) ) {
				$removed = $children[ $last ];
				array_splice( $children, $last, 1 );
			}
		};
		if ( [] === $path ) {
			$take( $tree );
			return $removed;
		}
		$result = self::apply_at(
			$tree,
			$path,
			static function ( array &$parent ) use ( $take ) {
				$children = isset( $parent['elements'] ) && is_array( $parent['elements'] ) ? $parent['elements'] : [];
				$take( $children );
				$parent['elements'] = $children;
				return true;
			}
		);
		return true === $result ? $removed : null;
	}

	/**
	 * 把元素插到某個上層（[]＝頂層）的第 position 個位置（超過就放最後）。
	 *
	 * @param array<int, mixed>    $tree        樹（會被修改）。
	 * @param int[]                $parent_path 上層路徑；[]＝頂層。
	 * @param int                  $position    位置（0 起）。
	 * @param array<string, mixed> $node        元素。
	 * @return true|\WP_Error
	 */
	public static function insert_at( array &$tree, array $parent_path, int $position, array $node ) {
		$put = static function ( array &$children ) use ( $position, $node ): void {
			$children = array_values( $children );
			$position = max( 0, min( $position, count( $children ) ) );
			array_splice( $children, $position, 0, [ $node ] );
		};
		if ( [] === $parent_path ) {
			$put( $tree );
			return true;
		}
		return self::apply_at(
			$tree,
			$parent_path,
			static function ( array &$parent ) use ( $put ) {
				$children = isset( $parent['elements'] ) && is_array( $parent['elements'] ) ? $parent['elements'] : [];
				$put( $children );
				$parent['elements'] = $children;
				return true;
			}
		);
	}

	/**
	 * a 是不是 b 的祖先（a 是 b 的嚴格前綴）。
	 *
	 * @param int[] $a 路徑。
	 * @param int[] $b 路徑。
	 */
	public static function is_ancestor_path( array $a, array $b ): bool {
		return count( $a ) < count( $b ) && array_slice( $b, 0, count( $a ) ) === $a;
	}

	/**
	 * 元素總數。
	 *
	 * @param array<int, mixed> $nodes 元素清單。
	 */
	public static function count_nodes( array $nodes ): int {
		$count = 0;
		self::walk(
			$nodes,
			static function () use ( &$count ): void {
				++$count;
			}
		);
		return $count;
	}

	/**
	 * 最深層數（頂層＝1）。
	 *
	 * @param array<int, mixed> $nodes 元素清單。
	 */
	public static function max_depth( array $nodes ): int {
		$max = 0;
		self::walk(
			$nodes,
			static function ( array $node, array $path ) use ( &$max ): void {
				$max = max( $max, count( $path ) );
			}
		);
		return $max;
	}

	/**
	 * 樹裡所有 ID（ID => true）。
	 *
	 * @param array<int, mixed> $nodes 元素清單。
	 * @return array<string, bool>
	 */
	public static function collect_ids( array $nodes ): array {
		$ids = [];
		self::walk(
			$nodes,
			static function ( array $node ) use ( &$ids ): void {
				if ( isset( $node['id'] ) && is_scalar( $node['id'] ) && '' !== (string) $node['id'] ) {
					$ids[ (string) $node['id'] ] = true;
				}
			}
		);
		return $ids;
	}

	/**
	 * 整棵子樹重給 ID（不跟 used 重複），並把新 ID 加進 used。
	 *
	 * @param array<string, mixed> $node 元素。
	 * @param array<string, bool>  $used 已用的 ID（會被修改）。
	 * @return array<string, mixed>
	 */
	public static function regen_ids( array $node, array &$used ): array {
		do {
			$id = self::new_id();
		} while ( isset( $used[ $id ] ) );
		$used[ $id ] = true;
		$node['id']  = $id;
		if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
			$children = [];
			foreach ( array_values( $node['elements'] ) as $child ) {
				$children[] = is_array( $child ) ? self::regen_ids( $child, $used ) : $child;
			}
			$node['elements'] = $children;
		} else {
			$node['elements'] = [];
		}
		if ( ! isset( $node['settings'] ) || ! is_array( $node['settings'] ) ) {
			$node['settings'] = [];
		}
		return $node;
	}

	/**
	 * 一個元素的文字摘要（去標籤、壓空白、截斷）。
	 *
	 * @param array<string, mixed> $node 元素。
	 * @param int                  $max  最多字數。
	 */
	public static function text_of( array $node, int $max ): string {
		$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
		foreach ( self::TEXT_KEYS as $key ) {
			$value = $settings[ $key ] ?? null;
			if ( is_array( $value ) && isset( $value['value'] ) ) { // 原子元件：{ $$type, value }
				$value = $value['value'];
				if ( is_array( $value ) && isset( $value['content'] ) ) {
					$value = $value['content'];
				}
			}
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
				return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max ) . '…' : $text;
			}
		}
		return '';
	}

	/**
	 * 樹的摘要（page-read 用）。
	 *
	 * @param array<int, mixed> $nodes    元素清單。
	 * @param int               $depth    最多展開幾層。
	 * @param int               $max_text 文字摘要長度。
	 * @param int               $level    目前層（1 起）。
	 * @return array<int, array<string, mixed>>
	 */
	public static function summarize( array $nodes, int $depth, int $max_text, int $level = 1 ): array {
		$out = [];
		foreach ( array_values( $nodes ) as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : [];
			$children = isset( $node['elements'] ) && is_array( $node['elements'] ) ? $node['elements'] : [];
			$entry    = [
				'id'             => (string) ( $node['id'] ?? '' ),
				'elType'         => (string) ( $node['elType'] ?? '' ),
				'children'       => count( $children ),
				'has_globals'    => ! empty( $settings['__globals__'] ),
				'literal_colors' => YSElementorRules::count_literal_colors( $settings ),
			];
			if ( isset( $node['widgetType'] ) ) {
				$entry['widgetType'] = (string) $node['widgetType'];
			}
			$text = self::text_of( $node, $max_text );
			if ( '' !== $text ) {
				$entry['text'] = $text;
			}
			if ( [] !== $children ) {
				if ( $level < $depth ) {
					$entry['elements'] = self::summarize( $children, $depth, $max_text, $level + 1 );
				} else {
					$entry['elements_truncated'] = true;
				}
			}
			$out[] = $entry;
		}
		return $out;
	}
}
