<?php
/**
 * 商品匯入：每列（與每個變體）的 fields——接欄位層（YSFieldRegistry）。
 *
 * 規劃：YSFieldRegistry::prepare( 'post', product|product_variation, 物件 ID（新的給 0）, fields )；錯誤算這一列的錯誤。
 * 模組宣告的 compute 回傳的 props（例 regular_price）只收 PROPS 列的幾個，照一般欄位的規則驗證後套到商品上；
 * 跟這一列自己給的同一個欄位值不同 → 錯誤（請擇一）。
 * 寫入：商品存好（有 ID）之後 commit；commit 前用 snapshot() 拍快照，之後任何一步失敗用 restore() 退回。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Fields\YSFieldRegistry;

defined( 'ABSPATH' ) || exit;

final class YSWooImportFields {

	/** compute 可以回傳的商品屬性 => 對應的列欄位（驗證用）。 */
	public const PROPS = [
		'regular_price'     => 'regular_price',
		'sale_price'        => 'sale_price',
		'date_on_sale_from' => 'sale_from',
		'date_on_sale_to'   => 'sale_to',
		'weight'            => 'weight',
		'length'            => 'length',
		'width'             => 'width',
		'height'            => 'height',
		'manage_stock'      => 'manage_stock',
		'stock_quantity'    => 'stock_quantity',
		'stock_status'      => 'stock_status',
		'tax_status'        => 'tax_status',
		'tax_class'         => 'tax_class',
	];

	/** 欄位層在不在（F 線的類別）。 */
	public static function available(): bool {
		return class_exists( YSFieldRegistry::class );
	}

	/**
	 * 規劃（唯讀）。
	 *
	 * @param string               $subtype   product 或 product_variation。
	 * @param int                  $object_id 物件（0＝新的）。
	 * @param array<string, mixed> $values    fields。
	 * @param string               $label     訊息前綴。
	 * @return array{prep: array<string, mixed>|null, props: array<string, mixed>, errors: string[], warnings: string[], before: array<string, mixed>, after: array<string, mixed>}
	 */
	public static function plan( string $subtype, int $object_id, array $values, string $label ): array {
		$out = [
			'prep'     => null,
			'props'    => [],
			'errors'   => [],
			'warnings' => [],
			'before'   => [],
			'after'    => [],
		];
		if ( [] === $values ) {
			return $out;
		}
		if ( ! self::available() ) {
			$out['errors'][] = $label . '：這個版本沒有欄位層，不能寫 fields。';
			return $out;
		}
		$prep = YSFieldRegistry::prepare( 'post', $subtype, $object_id, $values, [] );
		foreach ( (array) ( $prep['errors'] ?? [] ) as $e ) {
			$name            = is_array( $e ) ? (string) ( $e['name'] ?? '' ) : '';
			$msg             = is_array( $e ) ? (string) ( $e['message'] ?? '' ) : (string) $e;
			$out['errors'][] = $label . ( '' !== $name ? '.' . $name : '' ) . '：' . $msg;
		}
		foreach ( (array) ( $prep['warnings'] ?? [] ) as $w ) {
			$out['warnings'][] = $label . '：' . (string) $w;
		}
		$out['before'] = (array) ( $prep['before'] ?? [] );
		$out['after']  = (array) ( $prep['after'] ?? [] );
		// compute 的 props：只收白名單，照一般欄位規則驗證。
		$raw = [];
		foreach ( (array) ( $prep['props'] ?? [] ) as $prop => $value ) {
			$prop = (string) $prop;
			if ( ! isset( self::PROPS[ $prop ] ) ) {
				$out['errors'][] = $label . '：欄位的 compute 回傳了不能套到商品的屬性 ' . mb_substr( $prop, 0, 40 ) . '（可用：' . implode( '、', array_keys( self::PROPS ) ) . '）。';
				continue;
			}
			$raw[ $prop ] = $value;
		}
		if ( [] !== $raw ) {
			$row = [];
			foreach ( $raw as $prop => $value ) {
				if ( in_array( $prop, [ 'length', 'width', 'height' ], true ) ) {
					$row['dimensions'][ $prop ] = $value;
					continue;
				}
				$row[ self::PROPS[ $prop ] ] = is_float( $value ) ? (string) $value : $value;
			}
			$errors   = [];
			$warnings = [];
			$props    = self::validate_props( $row, $errors, $warnings );
			foreach ( $errors as $e ) {
				$out['errors'][] = $label . '（compute 的結果）：' . $e;
			}
			$out['props'] = $props;
		}
		if ( [] === $out['errors'] ) {
			$out['prep'] = $prep;
		}
		return $out;
	}

	/**
	 * compute 的 props 照變體的規則驗證（變體與商品共用的那幾個欄位）。
	 *
	 * @param array<string, mixed> $row      列格式。
	 * @param string[]             $errors   （傳址）。
	 * @param string[]             $warnings （傳址）。
	 * @return array<string, mixed>
	 */
	private static function validate_props( array $row, array &$errors, array &$warnings ): array {
		$e     = [];
		$props = YSWooImportProps::variation( array_diff_key( $row, [ 'tax_status' => true ] ), null, 'props', $e, $warnings );
		if ( array_key_exists( 'tax_status', $row ) ) {
			if ( ! in_array( $row['tax_status'], YSWooImportProps::TAX_STATUS, true ) ) {
				$e[] = 'props.tax_status 只能是 ' . implode( '、', YSWooImportProps::TAX_STATUS ) . '。';
			} else {
				$props['tax_status'] = (string) $row['tax_status'];
			}
		}
		// 變體規則裡的「sale_price 要搭配 regular_price」在 compute 只回特價時不適用（原價在商品上），這裡拿掉那條，合併後由呼叫端再查。
		$errors = array_merge( $errors, array_values( array_filter( $e, static fn( string $m ): bool => false === strpos( $m, '沒有原價時不能只有特價' ) ) ) );
		return $props;
	}

	/**
	 * 合併 compute 的 props 到這一列的 props（同一個屬性兩邊值不同＝錯誤）。
	 *
	 * @param array<string, mixed> $props    這一列的。
	 * @param array<string, mixed> $computed compute 的。
	 * @param string               $label    訊息前綴。
	 * @param string[]             $errors   （傳址）。
	 * @return array<string, mixed>
	 */
	public static function merge_props( array $props, array $computed, string $label, array &$errors ): array {
		foreach ( $computed as $prop => $value ) {
			if ( array_key_exists( $prop, $props ) && (string) $props[ $prop ] !== (string) $value ) {
				$errors[] = $label . '：' . $prop . ' 同時由這一列（' . (string) $props[ $prop ] . '）與欄位的 compute（' . (string) $value . '）給了不同的值，請擇一。';
				continue;
			}
			$props[ $prop ] = $value;
		}
		return $props;
	}

	/**
	 * 寫入前的快照。
	 *
	 * @param string               $subtype   類型。
	 * @param int                  $object_id 物件。
	 * @param array<string, mixed> $prep      plan() 的 prep。
	 * @return array<string, mixed>
	 */
	public static function snapshot( string $subtype, int $object_id, array $prep ): array {
		return YSFieldRegistry::snapshot( 'post', $subtype, $object_id, $prep );
	}

	/**
	 * 寫入。
	 *
	 * @param string               $subtype   類型。
	 * @param int                  $object_id 物件。
	 * @param array<string, mixed> $prep      plan() 的 prep。
	 * @return true|\WP_Error
	 */
	public static function commit( string $subtype, int $object_id, array $prep ) {
		return YSFieldRegistry::commit( 'post', $subtype, $object_id, $prep );
	}

	/**
	 * 還原。
	 *
	 * @param string               $subtype   類型。
	 * @param int                  $object_id 物件。
	 * @param array<string, mixed> $snapshot  snapshot() 的結果。
	 * @return true|\WP_Error
	 */
	public static function restore( string $subtype, int $object_id, array $snapshot ) {
		return YSFieldRegistry::restore( 'post', $subtype, $object_id, $snapshot );
	}
}
