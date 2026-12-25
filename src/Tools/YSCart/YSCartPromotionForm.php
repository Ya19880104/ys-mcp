<?php
/**
 * 優惠的編輯表單（1.6.0）：每一欄在後台叫什麼、有哪些選項；一列一列的寫成「第 2 條規則「滿 $1,000」的折扣值」
 *
 * 讀法跟設定頁同一套（YSCartSettingsForm::parts()），這裡只補優惠表單自己的：列沒有名稱（用門檻、件數、商品名稱組）、
 * 排程模式的選項名稱後面黏著說明、同名的好幾個勾選框其實是一個開關。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

defined( 'ABSPATH' ) || exit;

final class YSCartPromotionForm {

	/** 一列的名稱最多幾個字。 */
	private const MAX_NAME = 30;

	/**
	 * 表單上的欄位、新增一列時的欄位。
	 *
	 * @param YSCartForm $form 表單。
	 * @param string     $kind 種類。
	 * @return array{meta: array<string, array<string, mixed>>, new: array<string, array<string, mixed>>, rows: array<string, string>} 跟 YSCartSettingsForm::parts() 一樣。
	 */
	public static function parts( YSCartForm $form, string $kind ): array {
		$out  = YSCartSettingsForm::parts( $form, YSCartPromotionMap::PREFIX . $kind );
		$rule = YSCartPromotionMap::rule( $kind );
		foreach ( $out['meta'] as $name => $m ) {
			$out['meta'][ $name ] = self::tidy( $rule, (string) $name, $m );
		}
		foreach ( self::rows( $out['meta'] ) as $row => $cells ) {
			[ $base, $index ] = explode( '[', rtrim( (string) $row, ']' ) );
			$title            = self::row_title( $base, (int) $index, self::row_name( $base, array_column( $cells, 'value', 'cell' ), array_column( $cells, null, 'cell' ) ) );
			foreach ( $cells as $name => $m ) {
				$out['meta'][ $name ]['label'] = $title . '的' . self::cell_label( $form, (string) $name );
			}
		}
		$sample = $form->sample();
		foreach ( $out['new'] as $re => $m ) {
			$out['new'][ $re ] = [ 'label' => self::cell_label( $sample, $m['name'] ) ] + self::tidy( $rule, $m['name'], $m );
		}
		return $out;
	}

	/**
	 * 一列一列的欄位，照列分開（純函式）。
	 *
	 * @param array<string, array<string, mixed>> $meta 欄位說明。
	 * @return array<string, array<string, array<string, mixed>>> 列的前綴（rules[0]）=> [ 欄位名 => 欄位說明，多一個 cell（[threshold_amount]） ]。
	 */
	public static function rows( array $meta ): array {
		$out = [];
		foreach ( $meta as $name => $m ) {
			if ( 1 === preg_match( YSCartPromotionMap::CELL, (string) $name, $hit ) ) {
				$out[ "{$hit[1]}[{$hit[2]}]" ][ $name ] = [ 'cell' => $hit[3] ] + $m;
			}
		}
		return $out;
	}

	/**
	 * 一列的稱呼：第 2 條規則「滿 $1,000」；新的一列：新增一條規則「滿 $3,000」（純函式）。
	 *
	 * @param string   $base  列的前綴。
	 * @param int|null $index 第幾列（從 0 起）；null＝新的一列。
	 * @param string   $name  這一列的名稱。
	 */
	public static function row_title( string $base, ?int $index, string $name ): string {
		[ $one, $new ] = YSCartPromotionMap::ROWS[ $base ];
		return ( null === $index ? $new : sprintf( $one, $index + 1 ) ) . ( '' !== $name ? "「{$name}」" : '' );
	}

	/**
	 * 一列的名稱：規則用門檻、買幾送幾用件數、第 N 件用第幾件、紅配綠用分類與商品、加價購用商品；看不出來回空字串。
	 *
	 * @param string                              $base   列的前綴。
	 * @param array<string, mixed>                $values 那一列的值（[threshold_amount] => 1000）。
	 * @param array<string, array<string, mixed>> $cells  那一列的欄位說明。
	 */
	public static function row_name( string $base, array $values, array $cells ): string {
		$get  = static fn( string $cell ): string => YSCartForm::scalar( is_array( $values[ $cell ] ?? null ) ? '' : ( $values[ $cell ] ?? '' ) );
		$name = '';
		if ( 'rules' === $base ) {
			$name = (float) $get( '[threshold_amount]' ) > 0 ? '滿 ' . YSCartPromotionText::money( $get( '[threshold_amount]' ) ) : ( (int) $get( '[threshold_qty]' ) > 0 ? '滿 ' . $get( '[threshold_qty]' ) . ' 件' : '' );
		} elseif ( 'bxgy_rules' === $base ) {
			$name = (int) $get( '[threshold_qty]' ) > 0 && (int) $get( '[gift_qty]' ) > 0 ? '買 ' . $get( '[threshold_qty]' ) . ' 送 ' . $get( '[gift_qty]' ) : '';
		} elseif ( 'nth_tiers' === $base ) {
			$name = (int) $get( '[nth]' ) > 0 ? '第 ' . $get( '[nth]' ) . ' 件' : '';
		} elseif ( 'cross_groups' === $base ) {
			$all = [];
			foreach ( [ '[category_ids][]', '[product_ids][]' ] as $cell ) {
				$all = array_merge( $all, [] === (array) ( $values[ $cell ] ?? [] ) ? [] : [ YSCartSettingsFields::text( $cells[ $cell ] ?? [], (array) $values[ $cell ] ) ] );
			}
			$name = implode( '、', $all );
		} elseif ( 'addon_items' === $base && (int) $get( '[product_id]' ) > 0 ) {
			$id   = $get( '[product_id]' );
			$size = $get( '[variant_id]' );
			$size = (int) $size > 0 ? (string) ( YSCartIdNames::of( 'variant', [ $size ] )[ $size ] ?? '' ) : '';
			$name = (string) ( YSCartIdNames::of( 'product', [ $id ] )[ $id ] ?? '#' . $id ) . ( '' !== $size ? "（{$size}）" : '' );
		}
		return mb_strlen( $name ) > self::MAX_NAME ? mb_substr( $name, 0, self::MAX_NAME ) . '…' : $name;
	}

	/**
	 * 欄位說明整理成優惠要的樣子（純函式）。
	 *
	 * @param array<string, mixed> $rule YSCartPromotionMap::rule()。
	 * @param string               $name 欄位名。
	 * @param array<string, mixed> $m    欄位說明。
	 * @return array<string, mixed>
	 */
	private static function tidy( array $rule, string $name, array $m ): array {
		if ( 'radio' === $m['kind'] ) {
			$m['names'] = array_map( static fn( string $label ): string => (string) preg_replace( '/\s.*$|[：:]\s*$/us', '', trim( $label ) ), $m['names'] );
		}
		if ( 'checkbox_group' === $m['kind'] && '[]' !== substr( $name, -2 ) && 1 === count( $m['names'] ) ) {
			$m = [ 'kind' => 'checkbox', 'value' => [] !== (array) $m['value'], 'names' => [] ] + $m;
		}
		if ( isset( $rule['names'][ $name ] ) ) {
			$m = [ 'kind' => 'select', 'names' => $rule['names'][ $name ] ] + $m;
		}
		if ( in_array( $name, (array) ( $rule['opens'] ?? [] ), true ) ) {
			unset( $m['why'] ); // 改了類型就會打開；現在用不用得到由 YSCartPromotionUse 說。
		}
		return $m;
	}

	/**
	 * 列裡那一格叫什麼（後台寫在格子上的字）。
	 *
	 * @param YSCartForm $form 表單。
	 * @param string     $name 欄位名。
	 */
	private static function cell_label( YSCartForm $form, string $name ): string {
		$title = YSCartPromotionMap::cell_title( $name );
		if ( '' !== $title ) {
			return $title;
		}
		$field = (array) $form->field( $name );
		$own   = (string) ( $field['label'] ?? '' );
		$above = (string) ( $form->describe( $name )['title'] ?? '' );
		$title = (string) preg_replace( '/^[\s*＊]+|[\s*＊:：]+$/u', '', 'checkbox_group' === ( $field['kind'] ?? '' ) || '' === $own ? $above : $own );
		return '' !== $title ? $title : $name;
	}
}
