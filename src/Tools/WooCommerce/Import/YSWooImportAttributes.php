<?php
/**
 * 商品匯入：屬性（attributes）、預設屬性（default_attributes）、變體的屬性值。
 *
 * attributes 每筆 { name, options, visible, variation, global }：
 * - 全域屬性：name 是 pa_ 開頭的分類法（例 pa_color），或 global: true 加屬性名稱／代稱（例「顏色」）；
 *   options 是選項名稱或代稱（也收 id），找不到的選項 create_missing_terms=true 才在這個屬性裡新增。
 *   不會新增全域屬性本身（那是全站的結構，請先到 商品 → 屬性 建立）。
 * - 自訂屬性：其他名稱；options 是文字（不能有 |，WooCommerce 用 | 分隔）。
 * - 給了 attributes 就整份取代商品的屬性（跟 WooCommerce 後台一樣）；variation 沒給時，被變體用到的屬性自動設成 true。
 * 變體的 attributes 是 { 屬性名稱: 值 }，值要是該屬性的選項之一（比對不分大小寫，全域屬性也收代稱）；空字串＝任何。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

defined( 'ABSPATH' ) || exit;

final class YSWooImportAttributes {

	public const MAX_ATTRIBUTES = 50;
	public const MAX_OPTIONS    = 100;

	/**
	 * 規劃（唯讀）。
	 *
	 * @param array<int, mixed> $attrs    attributes。
	 * @param bool              $create   可以新增選項。
	 * @param string[]          $errors   （傳址）。
	 * @param string[]          $creates  （傳址）要新增的選項（顯示用）。
	 * @return array<int, array<string, mixed>> 每筆：key、taxonomy、name、options（原始字串）、norms（可比對的值 => 顯示）、visible、variation、variation_set。
	 */
	public static function plan( array $attrs, bool $create, array &$errors, array &$creates ): array {
		if ( count( $attrs ) > self::MAX_ATTRIBUTES ) {
			$errors[] = sprintf( /* translators: %s: 上限 */ __( 'attributes 最多 %s 個。', 'ys-mcp' ), self::MAX_ATTRIBUTES );
			return [];
		}
		$list = [];
		$seen = [];
		foreach ( array_values( $attrs ) as $i => $a ) {
			$label = "attributes[{$i}]";
			if ( ! is_array( $a ) || ! is_string( $a['name'] ?? null ) || '' === trim( (string) $a['name'] ) ) {
				$errors[] = sprintf( /* translators: %s: 位置 */ __( '%s：要有 name。', 'ys-mcp' ), $label );
				continue;
			}
			$name    = trim( wp_strip_all_tags( (string) $a['name'] ) );
			$options = is_array( $a['options'] ?? null ) ? array_values( $a['options'] ) : null;
			// 1.4.0 第五次審查 F1：屬性名稱與選項也不收會讀資料的短代碼（存進 _product_attributes、規格的 attribute_*，會被動態欄位原樣輸出）。
			$sc = \YangSheep\MCP\Security\YSShortcodeGuard::check_value(
				[
					'name'    => $name,
					'options' => is_array( $options ) ? array_map( static fn( $o ) => is_scalar( $o ) ? sanitize_text_field( (string) $o ) : '', $options ) : [],
				],
				null,
				$label
			);
			if ( is_wp_error( $sc ) ) {
				$errors[] = $sc->get_error_message();
				continue;
			}
			if ( null === $options || [] === $options || count( $options ) > self::MAX_OPTIONS ) {
				$errors[] = sprintf( /* translators: 1: 位置 2: 欄位 3: 上限 */ __( '%1$s（%2$s）：options 要是 1～%3$s 個選項。', 'ys-mcp' ), $label, $name, self::MAX_OPTIONS );
				continue;
			}
			$taxonomy = self::global_taxonomy( $name, $a['global'] ?? null );
			if ( is_wp_error( $taxonomy ) ) {
				$errors[] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), $label, $taxonomy->get_error_message() );
				continue;
			}
			$key = '' !== $taxonomy ? $taxonomy : sanitize_title( $name );
			if ( '' === $key || mb_strlen( $name ) > 200 ) {
				$errors[] = sprintf( /* translators: %s: 位置 */ __( '%s：屬性名稱不能用（清理後是空的或超過 200 字）。', 'ys-mcp' ), $label );
				continue;
			}
			if ( isset( $seen[ $key ] ) ) {
				$errors[] = sprintf( /* translators: 1: 位置 2: 欄位 */ __( '%1$s：屬性 %2$s 重複。', 'ys-mcp' ), $label, $name );
				continue;
			}
			$seen[ $key ] = true;
			$item         = [
				'key'           => $key,
				'taxonomy'      => $taxonomy,
				'name'          => '' !== $taxonomy ? self::taxonomy_label( $taxonomy ) : $name,
				'options'       => [],
				'norms'         => [],
				'visible'       => array_key_exists( 'visible', $a ) ? (bool) YSWooImportProps::to_bool( $a['visible'] ) : true,
				'variation'     => array_key_exists( 'variation', $a ) ? (bool) YSWooImportProps::to_bool( $a['variation'] ) : false,
				'variation_set' => array_key_exists( 'variation', $a ),
			];
			if ( '' !== $taxonomy ) {
				$raw = [];
				foreach ( $options as $o ) {
					$raw[] = is_int( $o ) ? $o : ( is_scalar( $o ) ? trim( (string) $o ) : '' );
				}
				$planned = YSWooImportTerms::plan( $taxonomy, $raw, $create );
				foreach ( $planned['errors'] as $e ) {
					$errors[] = sprintf( /* translators: 1: 位置 2: 名稱 3: 原因 */ __( '%1$s（%2$s）：%3$s', 'ys-mcp' ), $label, $item['name'], $e );
				}
				foreach ( $planned['create'] as $c ) {
					$creates[] = sprintf( __( '%1$s：%2$s', 'ys-mcp' ), $item['name'], $c );
				}
				foreach ( $planned['ids'] as $tid ) {
					$tname                                = YSWooImportTerms::name( $taxonomy, $tid );
					$item['norms'][ YSWooImportTerms::norm( $tname ) ] = $tname;
					$item['norms'][ YSWooImportTerms::slug( $taxonomy, $tid ) ] = $tname;
				}
				foreach ( $planned['create'] as $c ) {
					$item['norms'][ YSWooImportTerms::norm( $c ) ]  = $c;
					$item['norms'][ sanitize_title( $c ) ]          = $c;
				}
				$item['options'] = $raw;
			} else {
				foreach ( $options as $o ) {
					$text = is_scalar( $o ) ? sanitize_text_field( (string) $o ) : '';
					if ( '' === $text || false !== strpos( $text, '|' ) || mb_strlen( $text ) > 200 ) {
						$errors[] = sprintf( /* translators: 1: 位置 2: 欄位 */ __( '%1$s（%2$s）：選項要是文字、不能有 |、最多 200 字。', 'ys-mcp' ), $label, $name );
						continue;
					}
					$item['options'][]                         = $text;
					$item['norms'][ YSWooImportTerms::norm( $text ) ] = $text;
				}
			}
			$list[] = $item;
		}
		return $list;
	}

	/**
	 * 既有商品的屬性，轉成 plan() 的格式（變體驗證用）。
	 *
	 * @param \WC_Product $product 商品。
	 * @return array<int, array<string, mixed>>
	 */
	public static function from_product( \WC_Product $product ): array {
		$list = [];
		foreach ( $product->get_attributes( 'edit' ) as $key => $attr ) {
			if ( ! $attr instanceof \WC_Product_Attribute ) {
				continue;
			}
			$item = [
				'key'           => (string) $key,
				'taxonomy'      => $attr->is_taxonomy() ? $attr->get_name() : '',
				'name'          => $attr->is_taxonomy() ? self::taxonomy_label( $attr->get_name() ) : $attr->get_name(),
				'options'       => [],
				'norms'         => [],
				'visible'       => $attr->get_visible(),
				'variation'     => $attr->get_variation(),
				'variation_set' => true,
				'existing'      => true,
			];
			foreach ( $attr->get_options() as $o ) {
				if ( $attr->is_taxonomy() ) {
					$tname = YSWooImportTerms::name( $item['taxonomy'], (int) $o );
					if ( '' === $tname ) {
						continue;
					}
					$item['options'][]                                    = (int) $o;
					$item['norms'][ YSWooImportTerms::norm( $tname ) ]     = $tname;
					$item['norms'][ YSWooImportTerms::slug( $item['taxonomy'], (int) $o ) ] = $tname;
				} else {
					$item['options'][]                                 = (string) $o;
					$item['norms'][ YSWooImportTerms::norm( (string) $o ) ] = (string) $o;
				}
			}
			$list[] = $item;
		}
		return $list;
	}

	/**
	 * 用名稱找屬性（key、分類法、顯示名稱都算，不分大小寫）。
	 *
	 * @param array<int, array<string, mixed>> $list 屬性。
	 * @param string                           $name 名稱。
	 */
	public static function find( array $list, string $name ): ?int {
		$norm = YSWooImportTerms::norm( $name );
		$slug = sanitize_title( $name );
		foreach ( $list as $i => $item ) {
			if ( $item['key'] === $name || $item['key'] === $slug || YSWooImportTerms::norm( (string) $item['name'] ) === $norm || ( '' !== $item['taxonomy'] && ( $item['taxonomy'] === 'pa_' . $slug ) ) ) {
				return $i;
			}
		}
		return null;
	}

	/**
	 * 變體（或預設屬性）的屬性值：{ 名稱: 值 } 轉成 { key: 選項（顯示名稱） }。
	 *
	 * @param mixed                            $map       值。
	 * @param array<int, array<string, mixed>> $list      屬性。
	 * @param string                           $label     訊息前綴。
	 * @param bool                             $allow_any 空字串＝任何（變體可以，預設屬性不行）。
	 * @param string[]                         $errors    （傳址）。
	 * @return array<string, string> key => 選項顯示名稱（''＝任何）。
	 */
	public static function values( $map, array $list, string $label, bool $allow_any, array &$errors ): array {
		if ( ! is_array( $map ) ) {
			$errors[] = sprintf( /* translators: %s: 位置 */ __( '%s 要是 { 屬性名稱: 值 }。', 'ys-mcp' ), $label );
			return [];
		}
		$out = [];
		foreach ( $map as $name => $value ) {
			$i = self::find( $list, (string) $name );
			if ( null === $i ) {
				$errors[] = sprintf( /* translators: 1: 位置 2: 名稱 3: 清單 */ __( '%1$s：商品沒有屬性「%2$s」（屬性：%3$s）。', 'ys-mcp' ), $label, mb_substr( (string) $name, 0, 60 ), implode( __( '、', 'ys-mcp' ), array_map( static fn( array $a ): string => (string) $a['name'], $list ) ) );
				continue;
			}
			$item  = $list[ $i ];
			$value = is_scalar( $value ) ? trim( (string) $value ) : '';
			if ( '' === $value ) {
				if ( ! $allow_any ) {
					$errors[] = sprintf( /* translators: 1: 位置 2: 名稱 */ __( '%1$s：%2$s 要給值。', 'ys-mcp' ), $label, $item['name'] );
					continue;
				}
				$out[ $item['key'] ] = '';
				continue;
			}
			$hit = $item['norms'][ YSWooImportTerms::norm( $value ) ] ?? ( $item['norms'][ $value ] ?? null );
			if ( null === $hit ) {
				$errors[] = sprintf( /* translators: 1: 位置 2: 名稱 3: 內容 4: 清單 */ __( '%1$s：%2$s 沒有選項「%3$s」（選項：%4$s）。', 'ys-mcp' ), $label, $item['name'], mb_substr( $value, 0, 60 ), implode( __( '、', 'ys-mcp' ), array_slice( array_values( array_unique( $item['norms'] ) ), 0, 20 ) ) );
				continue;
			}
			$out[ $item['key'] ] = $hit;
		}
		return $out;
	}

	/**
	 * 寫入時：解析並新增選項，組成 WC_Product_Attribute。
	 *
	 * @param array<int, array<string, mixed>> $list    plan() 的結果。
	 * @param bool                             $create  可以新增選項。
	 * @param array<string, int[]>             $created （傳址）分類法 => 這次新增的 term id。
	 * @return array{objects: array<string, \WC_Product_Attribute>, maps: array<string, array<string, string>>}|\WP_Error
	 *         maps：key => { 選項顯示名稱的正規化 => 變體要存的值（全域＝代稱、自訂＝文字） }。
	 */
	public static function build( array $list, bool $create, array &$created ) {
		$objects = [];
		$maps    = [];
		foreach ( $list as $pos => $item ) {
			$attr = new \WC_Product_Attribute();
			$attr->set_position( $pos );
			$attr->set_visible( (bool) $item['visible'] );
			$attr->set_variation( (bool) $item['variation'] );
			$map = [];
			if ( '' !== $item['taxonomy'] ) {
				$made = [];
				$ids  = ! empty( $item['existing'] ) ? array_map( 'intval', $item['options'] ) : YSWooImportTerms::resolve_for_write( $item['taxonomy'], $item['options'], $create, $made );
				$created[ $item['taxonomy'] ] = array_merge( $created[ $item['taxonomy'] ] ?? [], $made );
				if ( is_wp_error( $ids ) ) {
					return new \WP_Error( 'ys_mcp_import_attribute', '屬性 ' . $item['name'] . '：' . $ids->get_error_message() );
				}
				$attr->set_id( (int) wc_attribute_taxonomy_id_by_name( $item['taxonomy'] ) );
				$attr->set_name( $item['taxonomy'] );
				$attr->set_options( $ids );
				foreach ( $ids as $tid ) {
					$slug = YSWooImportTerms::slug( $item['taxonomy'], (int) $tid );
					$map[ YSWooImportTerms::norm( YSWooImportTerms::name( $item['taxonomy'], (int) $tid ) ) ] = $slug;
					$map[ YSWooImportTerms::norm( $slug ) ] = $slug;
				}
			} else {
				$attr->set_id( 0 );
				$attr->set_name( (string) $item['name'] );
				$attr->set_options( array_map( 'strval', $item['options'] ) );
				foreach ( $item['options'] as $o ) {
					$map[ YSWooImportTerms::norm( (string) $o ) ] = (string) $o;
				}
			}
			$objects[ $item['key'] ] = $attr;
			$maps[ $item['key'] ]    = $map;
		}
		return [
			'objects' => $objects,
			'maps'    => $maps,
		];
	}

	/**
	 * 變體值轉成要存的值（全域屬性＝代稱、自訂＝文字）。
	 *
	 * @param array<string, string>                $values values() 的結果。
	 * @param array<string, array<string, string>> $maps   build() 的 maps。
	 * @return array<string, string>|\WP_Error
	 */
	public static function stored( array $values, array $maps ) {
		$out = [];
		foreach ( $values as $key => $shown ) {
			if ( '' === $shown ) {
				$out[ $key ] = '';
				continue;
			}
			$hit = $maps[ $key ][ YSWooImportTerms::norm( $shown ) ] ?? ( $maps[ $key ][ sanitize_title( $shown ) ] ?? null );
			if ( null === $hit ) {
				return new \WP_Error( 'ys_mcp_import_variation_attr', '變體的屬性值「' . $shown . '」對不到商品屬性 ' . $key . ' 的選項。' );
			}
			$out[ $key ] = $hit;
		}
		return $out;
	}

	/**
	 * 全域屬性的分類法：pa_ 開頭（要存在），或 global: true 用名稱／代稱找；其他＝自訂（''）。
	 *
	 * @param string $name   名稱。
	 * @param mixed  $global global 參數。
	 * @return string|\WP_Error
	 */
	private static function global_taxonomy( string $name, $global ) {
		if ( 0 === strpos( $name, 'pa_' ) ) {
			if ( ! taxonomy_exists( $name ) ) {
				return new \WP_Error( 'ys_mcp_import_attribute', sprintf( /* translators: %s: 欄位 */ __( '站上沒有全域屬性 %s（不會自動建立，請先到 商品 → 屬性 新增）。', 'ys-mcp' ), $name ) );
			}
			return $name;
		}
		if ( true !== YSWooImportProps::to_bool( $global ) ) {
			return '';
		}
		$norm = YSWooImportTerms::norm( $name );
		$slug = wc_sanitize_taxonomy_name( $name );
		foreach ( function_exists( 'wc_get_attribute_taxonomies' ) ? wc_get_attribute_taxonomies() : [] as $tax ) {
			if ( YSWooImportTerms::norm( (string) $tax->attribute_label ) === $norm || (string) $tax->attribute_name === $slug ) {
				$taxonomy = wc_attribute_taxonomy_name( (string) $tax->attribute_name );
				if ( taxonomy_exists( $taxonomy ) ) {
					return $taxonomy;
				}
			}
		}
		return new \WP_Error( 'ys_mcp_import_attribute', sprintf( /* translators: %s: 欄位 */ __( '站上沒有全域屬性「%s」（不會自動建立；請先到 商品 → 屬性 新增，或拿掉 global 當自訂屬性）。', 'ys-mcp' ), $name ) );
	}

	/**
	 * 全域屬性的顯示名稱。
	 *
	 * @param string $taxonomy 分類法。
	 */
	public static function taxonomy_label( string $taxonomy ): string {
		return function_exists( 'wc_attribute_label' ) ? (string) wc_attribute_label( $taxonomy ) : $taxonomy;
	}
}
