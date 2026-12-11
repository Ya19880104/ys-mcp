<?php
/**
 * 商品描述的讀回比對（1.4.0）：看資料庫存的描述，不看後台表單顯示的值
 *
 * 後台編輯頁的描述是 wp_editor：顯示的值依編輯器模式（是否轉義、wpautop）可能和存進去的不同，拿表單值比會誤報
 * 「讀回不同」。這裡改讀 YS CART 存的商品描述來比：只差寫法（屬性順序、自閉合、實體寫法）或只差 wpautop 的段落
 * （拿掉／加回 <p>、換行）都算一致；真的被拿掉或改了（例如 YS CART 存檔時 wp_kses_post 拿掉不收的標籤、有人同時改了）照報。
 *
 * 送出的那一邊不先過 wp_kses_post：先過的話被 YS CART 過濾掉的內容就看不出來了（只差寫法的部分 YSHtmlEquivalence 已經當一致）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Security\YSHtmlEquivalence;

defined( 'ABSPATH' ) || exit;

final class YSCartDescriptionReadback {

	/** 表單上的描述欄位名。 */
	public const FIELD = 'description';

	/**
	 * 用資料庫的描述改寫讀回結果裡 description 的部分（這次沒送描述就原樣回）。
	 *
	 * @param array<string, mixed>|null $readback   YSCartFormOps::readback 的結果（沒讀回是 null）。
	 * @param int                       $product_id 商品 ID。
	 * @param array<string, mixed>      $sent       這次送出的表單欄位。
	 * @return array<string, mixed>|null
	 */
	public static function apply( ?array $readback, int $product_id, array $sent ): ?array {
		if ( null === $readback || ! array_key_exists( self::FIELD, $sent ) || ! is_scalar( $sent[ self::FIELD ] ) ) {
			return $readback;
		}
		$product = YSCartProductTools::fresh_product( $product_id );
		if ( null === $product ) {
			return $readback; // 讀不到商品：維持表單比對的結果，不放寬。
		}
		$stored  = (string) ( $product->description ?? '' );
		$differs = array_values( array_filter( (array) ( $readback['differs'] ?? [] ), static fn( $d ): bool => self::FIELD !== $d ) );
		if ( ! self::same( (string) $sent[ self::FIELD ], $stored ) ) {
			$differs[] = self::FIELD;
		}
		$readback['stored']                = (array) ( $readback['stored'] ?? [] );
		$readback['stored'][ self::FIELD ] = $stored;
		$readback['differs']               = $differs;
		$readback['verified']              = [] === $differs;
		return $readback;
	}

	/**
	 * 送出的描述和存的是否一致（只差寫法或只差 wpautop 的段落都算）。
	 *
	 * @param string $sent   送出的描述。
	 * @param string $stored 資料庫的描述。
	 */
	public static function same( string $sent, string $stored ): bool {
		if ( YSHtmlEquivalence::same( $sent, $stored ) ) {
			return true;
		}
		return YSHtmlEquivalence::same( wpautop( $sent ), wpautop( $stored ) );
	}
}
