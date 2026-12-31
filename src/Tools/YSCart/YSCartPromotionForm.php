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
			$title            = self::row_title( $base, (int) $index, self::row_name( $base, array_column( $cells, 'value', 'cell' ), array_column( $cells, null, 'cell' ), true ), true );
			foreach ( $cells as $name => $m ) {
				$out['meta'][ $name ]['label'] = $title . '的' . self::cell_label( $form, (string) $name ); // 記中文原文；核准單上的由 shown() 換語言。
			}
		}
		$sample = $form->sample();
		foreach ( $out['new'] as $re => $m ) {
			$out['new'][ $re ] = [ 'label' => self::cell_label( $sample, $m['name'] ) ] + self::tidy( $rule, $m['name'], $m );
		}
		return $out;
	}

	/**
	 * 核准單上的欄位名稱（1.8.0）：parts() 記的是中文原文，我們自己取的名稱（第 1 條規則「滿 $500」的…）換成目前畫面的語言；後台表單上讀來的照原樣。
	 *
	 * @param string               $kind 種類。
	 * @param array<string, mixed> $memo { fields, new }。
	 * @return array<string, mixed>
	 */
	public static function shown( string $kind, array $memo ): array {
		foreach ( array_keys( array_intersect_key( $memo['fields'], (array) ( YSCartPromotionMap::rule( $kind )['titles'] ?? [] ) ) ) as $name ) {
			$memo['fields'][ $name ]['label'] = YSCartPromotionTexts::of( (string) $memo['fields'][ $name ]['label'] );
		}
		foreach ( self::rows( $memo['fields'] ) as $row => $cells ) {
			[ $base, $index ] = explode( '[', rtrim( (string) $row, ']' ) );
			$values           = array_column( $cells, 'value', 'cell' );
			$about            = array_column( $cells, null, 'cell' );
			$plain            = self::row_title( $base, (int) $index, self::row_name( $base, $values, $about, true ), true ) . '的';
			$title            = self::row_title( $base, (int) $index, self::row_name( $base, $values, $about ) );
			foreach ( $cells as $name => $m ) {
				if ( 0 === strpos( (string) $m['label'], $plain ) ) {
					$memo['fields'][ $name ]['label'] = sprintf( /* translators: 1: 哪一列 2: 欄位名稱 */ __( '%1$s的%2$s', 'ys-mcp' ), $title, self::shown_cell( (string) $name, substr( (string) $m['label'], strlen( $plain ) ) ) );
				}
			}
		}
		foreach ( (array) $memo['new'] as $re => $m ) {
			$memo['new'][ $re ]['label'] = self::shown_cell( (string) $m['name'], (string) $m['label'] );
		}
		return $memo;
	}

	/**
	 * 列裡那一格在核准單上的名稱：我們自己取的才換語言。
	 *
	 * @param string $name  欄位名。
	 * @param string $label 名稱。
	 */
	private static function shown_cell( string $name, string $label ): string {
		return '' !== YSCartPromotionMap::cell_title( $name ) ? YSCartPromotionTexts::of( $label ) : $label;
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
	 * @param bool     $plain 1.8.0：true＝一律用中文原文（記下來、之後要拿來比對的）。
	 */
	public static function row_title( string $base, ?int $index, string $name, bool $plain = false ): string {
		[ $one, $new ] = ( $plain ? YSCartPromotionMap::ROWS : YSCartPromotionMap::row_labels() )[ $base ];
		$title         = null === $index ? $new : sprintf( $one, $index + 1 );
		return '' === $name ? $title : sprintf( $plain ? '%1$s「%2$s」' : /* translators: 1: 第幾列 2: 那一列的名稱 */ __( '%1$s「%2$s」', 'ys-mcp' ), $title, $name );
	}

	/**
	 * 一列的名稱：規則用門檻、買幾送幾用件數、第 N 件用第幾件、紅配綠用分類與商品、加價購用商品；看不出來回空字串。
	 *
	 * @param string                              $base   列的前綴。
	 * @param array<string, mixed>                $values 那一列的值（[threshold_amount] => 1000）。
	 * @param array<string, array<string, mixed>> $cells  那一列的欄位說明。
	 * @param bool                                $plain  1.8.0：true＝一律用中文原文（記下來、之後要拿來比對的）。
	 */
	public static function row_name( string $base, array $values, array $cells, bool $plain = false ): string {
		$say  = $plain ? [ '滿 %s', '滿 %s 件', '買 %1$s 送 %2$s', '第 %s 件', '%1$s（%2$s）', '、' ] : [
			/* translators: %s: 金額 */ __( '滿 %s', 'ys-mcp' ),
			/* translators: %s: 幾件 */ __( '滿 %s 件', 'ys-mcp' ),
			/* translators: 1: 買幾件 2: 送幾件 */ __( '買 %1$s 送 %2$s', 'ys-mcp' ),
			/* translators: %s: 第幾件 */ __( '第 %s 件', 'ys-mcp' ),
			/* translators: 1: 商品 2: 規格 */ __( '%1$s（%2$s）', 'ys-mcp' ),
			__( '、', 'ys-mcp' ),
		];
		$get  = static fn( string $cell ): string => YSCartForm::scalar( is_array( $values[ $cell ] ?? null ) ? '' : ( $values[ $cell ] ?? '' ) );
		$name = '';
		if ( 'rules' === $base ) {
			$name = (float) $get( '[threshold_amount]' ) > 0 ? sprintf( $say[0], YSCartPromotionText::money( $get( '[threshold_amount]' ) ) ) : ( (int) $get( '[threshold_qty]' ) > 0 ? sprintf( $say[1], $get( '[threshold_qty]' ) ) : '' );
		} elseif ( 'bxgy_rules' === $base ) {
			$name = (int) $get( '[threshold_qty]' ) > 0 && (int) $get( '[gift_qty]' ) > 0 ? sprintf( $say[2], $get( '[threshold_qty]' ), $get( '[gift_qty]' ) ) : '';
		} elseif ( 'nth_tiers' === $base ) {
			$name = (int) $get( '[nth]' ) > 0 ? sprintf( $say[3], $get( '[nth]' ) ) : '';
		} elseif ( 'cross_groups' === $base ) {
			$all = [];
			foreach ( [ '[category_ids][]', '[product_ids][]' ] as $cell ) {
				$all = array_merge( $all, [] === (array) ( $values[ $cell ] ?? [] ) ? [] : [ YSCartSettingsFields::text( $cells[ $cell ] ?? [], (array) $values[ $cell ], $plain ) ] );
			}
			$name = implode( $say[5], $all );
		} elseif ( 'addon_items' === $base && (int) $get( '[product_id]' ) > 0 ) {
			$id   = $get( '[product_id]' );
			$size = $get( '[variant_id]' );
			$size = (int) $size > 0 ? (string) ( YSCartIdNames::of( 'variant', [ $size ] )[ $size ] ?? '' ) : '';
			$name = (string) ( YSCartIdNames::of( 'product', [ $id ] )[ $id ] ?? '#' . $id );
			$name = '' !== $size ? sprintf( $say[4], $name, $size ) : $name;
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
