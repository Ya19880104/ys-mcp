<?php
/**
 * JetEngine 工具包：核准單預覽（YS MCP 的 ys_preview 格式）。
 *
 * 格式：['summary' => '…', 'rows' => [['label' => '…', 'value' => '…', 'tone' => 'normal|warning|danger']], 'warnings' => ['…']]。
 * 每個欄位一列「前 → 後」；repeater 每一項一列（圖片附縮圖網址，管理員核准時看得到換成哪張圖）。
 *
 * @package YangSheep\MCP
 */

namespace YangSheep\MCP\Tools\JetEngine;

defined( 'ABSPATH' ) || exit;

/**
 * 預覽組裝。
 */
final class YSJetPreview {

	/** 最多幾列（YS MCP 上限 60）。 */
	public const MAX_ROWS = 60;

	/** 最多幾條警示（YS MCP 上限 20）。 */
	public const MAX_WARNINGS = 20;

	/**
	 * 一個欄位的預覽列。
	 *
	 * @param array<string, mixed> $field    欄位。
	 * @param mixed                $before   原本的值（新增時不看）。
	 * @param mixed                $after    寫入後預期存的值。
	 * @param bool                 $create   是不是新增。
	 * @param array<int, string>   $warnings 警示（repeater 整份取代會加一條）。
	 * @return array<int, array<string, string>>
	 */
	public static function field_rows( array $field, $before, $after, bool $create, array &$warnings ): array {
		$label = YSJetFields::title( $field ) . '（' . (string) ( $field['name'] ?? '' ) . '）';
		if ( 'repeater' === (string) ( $field['type'] ?? '' ) ) {
			return self::repeater_rows( $field, $label, $before, $after, $create, $warnings );
		}
		if ( $create ) {
			return [ self::row( $label, YSJetFields::display( $field, $after ) ) ];
		}
		if ( YSJetFields::same( $before, $after ) ) {
			return [ self::row( $label, '（不變）' . YSJetFields::display( $field, $after ) ) ];
		}
		$tone = YSJetFields::is_empty( $after ) && ! YSJetFields::is_empty( $before ) ? 'warning' : 'normal';
		return [ self::row( $label, YSJetFields::display( $field, $before ) . ' → ' . YSJetFields::display( $field, $after ), $tone ) ];
	}

	/**
	 * repeater：每一項一列（照位置比前後）。
	 *
	 * @param array<string, mixed> $field    repeater 欄位。
	 * @param string               $label    欄位標籤。
	 * @param mixed                $before   原本的值。
	 * @param mixed                $after    寫入後的值。
	 * @param bool                 $create   是不是新增。
	 * @param array<int, string>   $warnings 警示。
	 * @return array<int, array<string, string>>
	 */
	private static function repeater_rows( array $field, string $label, $before, $after, bool $create, array &$warnings ): array {
		$old = ! $create && is_array( $before ) ? array_values( $before ) : [];
		$new = is_array( $after ) ? array_values( $after ) : [];
		if ( ! $create ) {
			$warnings[] = sprintf( '「%s」會整份取代：原本 %d 項 → 改成 %d 項，順序照新給的；沒列在新值裡的項目會刪掉。', YSJetFields::title( $field ), count( $old ), count( $new ) );
		}
		$count = max( count( $old ), count( $new ) );
		if ( 0 === $count ) {
			return [ self::row( $label, '（空）' ) ];
		}
		// 有改的項目（刪除、新增、改過）照位置先列；沒改的合併成最後一列。
		$rows = [];
		$same = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$at = $label . ' 第 ' . ( $i + 1 ) . ' 項';
			if ( ! array_key_exists( $i, $new ) ) {
				$rows[] = self::row( $at, '刪除：' . YSJetFields::display_item( $field, $old[ $i ] ), 'danger' );
			} elseif ( $create ) {
				$rows[] = self::row( $at, YSJetFields::display_item( $field, $new[ $i ] ) );
			} elseif ( ! array_key_exists( $i, $old ) ) {
				$rows[] = self::row( $at, '新增：' . YSJetFields::display_item( $field, $new[ $i ] ) );
			} elseif ( YSJetFields::same( $old[ $i ], $new[ $i ] ) ) {
				$same[] = $i + 1;
			} else {
				$rows[] = self::row( $at, YSJetFields::display_item( $field, $old[ $i ] ) . ' → ' . YSJetFields::display_item( $field, $new[ $i ] ) );
			}
		}
		if ( [] !== $same ) {
			$rows[] = self::row( $label . ' 其他項', sprintf( '%d 項沒變（第 %s 項）', count( $same ), implode( '、', array_slice( $same, 0, 30 ) ) . ( count( $same ) > 30 ? '…' : '' ) ) );
		}
		return $rows;
	}

	/**
	 * 多個欄位的預覽列：有改的欄位照順序先列，沒改的欄位合併成最後一列「N 個欄位沒變」。
	 *
	 * @param array<int, array{field: array<string, mixed>, before: mixed, after: mixed}> $entries  欄位、原本的值、寫入後的值。
	 * @param bool                                                                     $create   是不是新增。
	 * @param array<int, string>                                                       $warnings 警示。
	 * @return array<int, array<string, string>>
	 */
	public static function fields_rows( array $entries, bool $create, array &$warnings ): array {
		$rows = [];
		$same = [];
		foreach ( $entries as $entry ) {
			$field = $entry['field'];
			if ( ! $create && YSJetFields::same( $entry['before'], $entry['after'] ) ) {
				$same[] = YSJetFields::title( $field ) . '（' . (string) ( $field['name'] ?? '' ) . '）';
				continue;
			}
			$rows = array_merge( $rows, self::field_rows( $field, $entry['before'], $entry['after'], $create, $warnings ) );
		}
		if ( [] !== $same ) {
			$rows[] = self::row( '沒變的欄位', sprintf( '%d 個欄位沒變：%s', count( $same ), implode( '、', $same ) ) );
		}
		return $rows;
	}

	/**
	 * 一列。
	 *
	 * @param string $label 標籤。
	 * @param string $value 內容。
	 * @param string $tone  normal、warning、danger。
	 * @return array<string, string>
	 */
	public static function row( string $label, string $value, string $tone = 'normal' ): array {
		return [
			'label' => YSJetFields::cut( $label, 80 ),
			'value' => YSJetFields::cut( $value, 4000 ),
			'tone'  => in_array( $tone, [ 'normal', 'warning', 'danger' ], true ) ? $tone : 'normal',
		];
	}

	/**
	 * 組成 YS MCP 的預覽格式（超過上限的列收成一列說明）。
	 *
	 * @param string                            $summary  摘要。
	 * @param array<int, array<string, string>> $rows     列。
	 * @param array<int, string>                $warnings 警示。
	 * @return array<string, mixed>
	 */
	public static function build( string $summary, array $rows, array $warnings ): array {
		if ( count( $rows ) > self::MAX_ROWS ) {
			$hidden = count( $rows ) - ( self::MAX_ROWS - 1 );
			$rows   = array_slice( $rows, 0, self::MAX_ROWS - 1 );
			$rows[] = self::row( '……', sprintf( '還有 %d 列沒列出（預覽最多 %d 列）。', $hidden, self::MAX_ROWS ), 'warning' );
		}
		$list = [];
		foreach ( $warnings as $warning ) {
			$text = YSJetFields::cut( (string) $warning, 300 );
			if ( '' !== $text && ! in_array( $text, $list, true ) ) {
				$list[] = $text;
			}
		}
		return [
			'summary'  => YSJetFields::cut( $summary, 200 ),
			'rows'     => array_values( $rows ),
			'warnings' => array_slice( $list, 0, self::MAX_WARNINGS ),
		];
	}
}
