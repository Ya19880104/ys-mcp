<?php
/**
 * 區塊屬性 JSON 的型別還原（空物件 {} 不能變成 []）
 *
 * WordPress 解析區塊註解用 json_decode( …, true )：{} 與 [] 都變成空陣列，{"0":"a"} 變成清單 ["a"]，
 * 重新序列化時就寫成 []、["a"]。GreenShift 的部分屬性（metadata、樣式物件）在編輯器裡要是物件，
 * 變成陣列會讓編輯器壞掉或存檔時又改回去。
 *
 * 做法：讀取、修改一律照舊用陣列（PHP 端 $attrs['x']['y'] 才不會碰到物件）；只在寫回 JSON 前，
 * 依原始 JSON（用 json_decode( …, false ) 解成物件版當樣板）把「原本是物件、現在是空陣列或清單」的地方換回物件。
 * 樣板裡沒有的新鍵照原樣（新寫的值本來就由呼叫端決定）。
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

defined( 'ABSPATH' ) || exit;

final class YSGsJson {

	/** 最多還原幾層（再深就照原樣）。 */
	private const MAX_DEPTH = 64;

	/**
	 * 原始屬性 JSON → 樣板（物件版）；空字串或解不開回 null。
	 *
	 * @param string $raw 區塊註解裡的 JSON。
	 * @return object|null
	 */
	public static function template( string $raw ): ?object {
		if ( '' === trim( $raw ) ) {
			return null;
		}
		$decoded = json_decode( $raw, false );
		return is_object( $decoded ) ? $decoded : null;
	}

	/**
	 * 還原頂層屬性：回傳仍是陣列（serialize_block_attributes／serialize_blocks 要的格式），只有裡面的值會變成物件。
	 *
	 * @param array<string, mixed> $attrs 屬性（陣列版）。
	 * @param string               $raw   原始 JSON。
	 * @return array<string, mixed>
	 */
	public static function restore_attrs( array $attrs, string $raw ): array {
		$template = self::template( $raw );
		if ( null === $template ) {
			return $attrs;
		}
		$vars = get_object_vars( $template );
		foreach ( $attrs as $key => $value ) {
			if ( array_key_exists( $key, $vars ) ) {
				$attrs[ $key ] = self::restore( $value, $vars[ $key ], 1 );
			}
		}
		return $attrs;
	}

	/**
	 * 把 parse_blocks( $content ) 的結果依原文還原型別（{} 保持物件）。原文切不出區塊結構時原樣回傳。
	 * 給「讀出區塊、再 serialize_block 回給 AI 當範例或寫回去」的地方用（例：ys-components 的使用範例）。
	 *
	 * @param array<int, array<string, mixed>> $blocks  parse_blocks 結構。
	 * @param string                           $content 原文。
	 * @return array<int, array<string, mixed>>
	 */
	public static function restore_blocks( array $blocks, string $content ): array {
		$nodes = YSGsBlockText::tokenize( $content );
		return is_array( $nodes ) ? self::restore_tree( $blocks, $nodes ) : $blocks;
	}

	/**
	 * 依 tokenize 的節點（有原始 JSON）把 parse_blocks 結構裡的屬性還原型別。兩邊依序對應（跳過沒有名稱的 HTML 片段），
	 * 名稱對不上就停止還原（只會少還原，不會套錯）。
	 *
	 * @param array<int, array<string, mixed>> $blocks parse_blocks 結構。
	 * @param array<int, array<string, mixed>> $nodes  YSGsBlockText::tokenize 的節點。
	 * @return array<int, array<string, mixed>>
	 */
	public static function restore_tree( array $blocks, array $nodes ): array {
		$i = 0;
		foreach ( $blocks as $k => $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			$node = $nodes[ $i ] ?? null;
			++$i;
			if ( null === $node || $node['name'] !== $block['blockName'] ) {
				return $blocks;
			}
			if ( ! empty( $node['json_ok'] ) && '' !== (string) $node['attrs_raw'] && is_array( $block['attrs'] ?? null ) ) {
				$blocks[ $k ]['attrs'] = self::restore_attrs( $block['attrs'], (string) $node['attrs_raw'] );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $k ]['innerBlocks'] = self::restore_tree( $block['innerBlocks'], (array) $node['children'] );
			}
		}
		return $blocks;
	}

	/**
	 * 依樣板還原一個值。
	 *
	 * @param mixed $value    值（陣列版）。
	 * @param mixed $template 樣板（物件版的同一個位置；沒有就是 null）。
	 * @param int   $depth    深度。
	 * @return mixed
	 */
	public static function restore( $value, $template, int $depth = 0 ) {
		if ( ! is_array( $value ) || $depth > self::MAX_DEPTH ) {
			return $value;
		}
		if ( $template instanceof \stdClass ) {
			$vars = get_object_vars( $template );
			$out  = [];
			foreach ( $value as $key => $item ) {
				$out[ $key ] = self::restore( $item, array_key_exists( $key, $vars ) ? $vars[ $key ] : null, $depth + 1 );
			}
			// 原本是物件：空的或鍵剛好是 0、1、2…（json_encode 會寫成清單）就換回物件。
			if ( [] === $out || array_keys( $out ) === range( 0, count( $out ) - 1 ) ) {
				return (object) $out;
			}
			return $out;
		}
		if ( is_array( $template ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::restore( $item, $template[ $key ] ?? null, $depth + 1 );
			}
		}
		return $value;
	}
}
