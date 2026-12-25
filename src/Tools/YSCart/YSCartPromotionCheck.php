<?php
/**
 * 送核准前就能擋的（1.6.0）：表單上沒有的欄位、後台不能改的、選項不在清單上的、這個類型用不到的、不是數字的、日期看不懂的、少了一定要給的
 *
 * 只看 AI 上次讀到的（YSCartFormMemo），還沒有開後台；執行時照當下的表單再擋一次（values() 與 YSCartFormOps::apply()）。
 * 數字大小這裡不看，跟以前一樣由 YS CART 決定。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionCheck {

	/** 要從清單上選的欄位。 */
	private const CHOICES = [ 'select', 'radio', 'checkbox_group', 'select_multiple' ];

	/** YS CART 後台的商品選單最多列幾個（照名稱排序的前幾個，搜尋也只找這幾個）。 */
	private const LISTED = 500;

	/**
	 * 有一項不行就回那一項（純函式，除了問 YS CART 的判斷）；都可以回 null。
	 *
	 * @param string               $kind    種類。
	 * @param array<string, mixed> $changes 要送出的欄位。
	 * @param array<string, mixed> $was     原來的值（建立時沒有）。
	 * @param array<string, mixed> $memo    YSCartFormMemo::recall()。
	 */
	public static function error( string $kind, array $changes, array $was, array $memo ): ?\WP_Error {
		foreach ( $changes as $name => $value ) {
			$name = (string) $name;
			$m    = $memo['fields'][ $name ] ?? YSCartSettingsFields::find( $memo['new'], $name );
			if ( null === $m ) {
				return new \WP_Error( 'ys_mcp_yscart_field_missing', "後台表單上沒有「{$name}」這個欄位，沒有送出。先用 yscart-admin-form-get 看有哪些欄位。" );
			}
			if ( isset( $m['why'] ) ) {
				$own = null !== YSCartSettingsMap::write_error( YSCartPromotionMap::PREFIX . $kind, $name );
				return new \WP_Error( $own ? 'ys_mcp_yscart_field_not_allowed' : 'ys_mcp_yscart_field_disabled', "「{$m['label']}」不能改：{$m['why']}這次沒有送出。" );
			}
			$why = in_array( $m['kind'], self::CHOICES, true ) ? YSCartFieldLimits::error( $m, $value, $was[ $name ] ?? null ) : null;
			if ( null !== $why ) {
				return self::not_listed( $kind, $name, $m, $value, $memo ) ?? new \WP_Error( 'ys_mcp_yscart_bad_choice', $why . '選項是照上次讀到的表單；剛新增的，先用 yscart-admin-form-get 重讀一次再送。這次沒有送出。' );
			}
		}
		return self::values( $kind, $changes, $was, $memo['fields'], $memo['new'] );
	}

	/**
	 * 值本身行不行：這個類型用不用得到、是不是數字、日期看不看得懂、有沒有少了一定要給的。執行時也用當下的表單看一次。
	 *
	 * @param string                              $kind    種類。
	 * @param array<string, mixed>                $changes 要送出的欄位。
	 * @param array<string, mixed>                $was     原來的值（建立時沒有）。
	 * @param array<string, array<string, mixed>> $fields  表單上的欄位說明。
	 * @param array<string, array<string, mixed>> $new     新增一列時的欄位說明。
	 */
	public static function values( string $kind, array $changes, array $was, array $fields, array $new ): ?\WP_Error {
		return YSCartPromotionUse::error( $kind, $changes, $was, $fields, $new ) ?? YSCartPromotionValues::error( $kind, $changes, $was, $fields, $new );
	}

	/**
	 * 商品選單滿了（後台只列前 500 個），要選的不在裡面：在後台一樣選不到，重讀也不會出現，不能叫 AI 重讀。
	 * 不是這種情形回 null；讀過表單之後才上架、現在選單列得到的也是（重讀就有）。
	 *
	 * @param string               $kind  種類。
	 * @param string               $name  欄位名。
	 * @param array<string, mixed> $m     欄位說明。
	 * @param mixed                $value 要選的。
	 * @param array<string, mixed> $memo  YSCartFormMemo::recall()。
	 */
	private static function not_listed( string $kind, string $name, array $m, $value, array $memo ): ?\WP_Error {
		$names = (array) $m['names'];
		if ( count( $names ) < self::LISTED || 'product' !== YSCartPromotionMap::format( $kind, $name, static fn() => null ) ) {
			return null;
		}
		$ids   = array_values( array_filter( array_map( [ YSCartForm::class, 'scalar' ], (array) $value ), static fn( string $id ): bool => ! isset( $names[ $id ] ) ) );
		$found = YSCartIdNames::of( 'product', $ids );
		$none  = null === $found ? [] : array_filter( $ids, static fn( string $id ): bool => ! isset( $found[ $id ] ) );
		if ( [] !== $none ) {
			return new \WP_Error( 'ys_mcp_yscart_bad_choice', "「{$m['label']}」找不到商品 #" . implode( '、#', $none ) . '，請先用 yscart-products-list 查商品編號。這次沒有送出。' );
		}
		$menu = (array) YSCartIdNames::product_menu( self::LISTED );
		$ids  = array_filter( $ids, static fn( string $id ): bool => ! isset( $menu[ $id ] ) );
		if ( [] === $ids ) {
			return null;
		}
		$other = str_replace( [ 'product_ids', 'products' ], [ 'category_ids', 'categories' ], $name ); // 同一張表單上選分類的那一格。
		$label = $memo['fields'][ $other ]['label'] ?? '';
		$goods = implode( '、', array_map( static fn( string $id ): string => ( $found[ $id ] ?? '' ) . ( isset( $found[ $id ] ) ? "（#{$id}）" : "#{$id}" ), $ids ) );
		$how   = '' !== $label ? "請問使用者要不要改用「{$label}」（{$other}）選它所在的分類，或改選清單上有的商品。" : '請改選清單上有的商品。';
		return new \WP_Error( 'ys_mcp_yscart_bad_choice', "「{$m['label']}」的選單裡沒有{$goods}。YS CART 後台這一格只列上架與隱藏的商品裡、照名稱排在前 " . self::LISTED . ' 個的，搜尋也只找這 ' . self::LISTED . " 個，所以在後台一樣選不到，重讀也不會出現。{$how}這次沒有送出。" );
	}
}
