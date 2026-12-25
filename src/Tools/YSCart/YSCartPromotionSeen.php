<?php
/**
 * 核准單上的內容靠哪幾欄才成立，執行時還是一樣的嗎（1.6.0）
 *
 * 要改的欄位有 expected 可以比、一列一列的有 YSCartRowMarks；但「折扣值 $10 → $20」還靠沒有要改的「折扣類型是固定金額」，
 * 「折扣類型 固定金額 → 百分比」則會讓原本的 50 變成 50%。開核准單之後有人在後台改了那一欄，照送出去就不是店家核准的內容。
 * 所以開單時把那幾欄的值記在核准單上（YSApprovalPreview::STATE_KEY 的 seen，不顯示），送出前跟當下的後台表單比，不同就不送。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionSeen {

	/**
	 * 要記的（純函式）：核准單寫到、但沒有要改的欄位；決定數字是什麼意思的那幾欄；給了日期時的排程模式，改了排程模式時的起訖日期；
	 * 改了折扣方式時的折扣上限（空白時單上沒有寫，別人加了就會少折）。
	 * expected 已經有的不用重複。
	 *
	 * @param string                              $kind     種類。
	 * @param array<string, mixed>                $changes  要送出的欄位。
	 * @param array<string, mixed>                $expected AI 給的現值。
	 * @param array<string, array<string, mixed>> $fields   表單上的欄位說明。
	 * @param string[]                            $shown    核准單寫到、但沒有要改的欄位。
	 * @return array<string, mixed> 欄位名 => 讀到的值。
	 */
	public static function of( string $kind, array $changes, array $expected, array $fields, array $shown ): array {
		$need = $shown;
		foreach ( array_merge( array_map( 'strval', array_keys( $changes ) ), $shown ) as $name ) {
			$need = array_merge( $need, YSCartPromotionMap::depends( $kind, $name ), in_array( $name, YSCartPromotionSchedule::DATES, true ) ? [ YSCartPromotionSchedule::MODE ] : [], YSCartPromotionSchedule::HIDDEN === $name ? YSCartPromotionSchedule::DATES : [], in_array( $name, [ 'discount_type', 'discount_method' ], true ) ? [ 'max_discount' ] : [] );
		}
		$keep = array_diff_key( array_intersect_key( $fields, array_flip( $need ) ), $expected );
		return array_map( static fn( array $m ) => $m['value'] ?? null, $keep );
	}

	/**
	 * 執行時要比的：正在執行的核准單記的那一份；不是經核准執行的（沒有核准單）是空的。
	 *
	 * @return array<string, mixed>
	 */
	public static function approved(): array {
		return (array) ( YSCartRowMarks::state()['seen'] ?? [] );
	}

	/**
	 * 記的那幾欄，跟當下的表單一樣嗎（純函式）；一樣回 null。
	 *
	 * @param array<string, mixed>                $seen approved() 的結果。
	 * @param array<string, array<string, mixed>> $meta 當下表單的欄位說明。
	 */
	public static function error( array $seen, array $meta ): ?\WP_Error {
		foreach ( $seen as $name => $was ) {
			$m   = $meta[ $name ] ?? [];
			$now = $m['value'] ?? null;
			if ( YSCartForm::same_value( $was, $now ) ) {
				continue;
			}
			$say = static function ( $value ) use ( $m ): string {
				$text = YSCartSettingsFields::text( $m, $value );
				return '' === $text ? '（空白）' : "「{$text}」";
			};
			return new \WP_Error( 'ys_mcp_yscart_content_changed', '核准單上的內容是照「' . ( $m['label'] ?? $name ) . '」是' . $say( $was ) . '寫的，後台現在是' . $say( $now ) . '，所以沒有送出。請用 yscart-admin-form-get 重讀一次，再照現在的內容重新送核准。' );
		}
		return null;
	}
}
