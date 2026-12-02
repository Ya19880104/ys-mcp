<?php
/**
 * elementor 工具包：全站樣式（Kit）的顏色與字型
 *
 * DEV 實測（Elementor 4.4.1）：kits_manager->get_active_kit()->get_settings() 有 system_colors、custom_colors
 * （每筆 _id、title、color）、system_typography、custom_typography（每筆 _id、title、typography_*）；Kit 沒存過時回預設的
 * primary／secondary／text／accent。元素引用 Kit 的方式：settings.__globals__[控制項] = 'globals/colors?id=…'、
 * __globals__[群組前綴_typography] = 'globals/typography?id=…'（控制項定義上有 global 鍵的才能用）。
 * 前台輸出 CSS 變數 --e-global-color-{id}、--e-global-typography-{id}-font-family 等。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

defined( 'ABSPATH' ) || exit;

final class YSElementorKit {

	/**
	 * 目前啟用的 Kit 文件。
	 *
	 * @return object|null
	 */
	private static function kit() {
		if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->kits_manager ) ) {
			return null;
		}
		$kit = \Elementor\Plugin::$instance->kits_manager->get_active_kit();
		return is_object( $kit ) && method_exists( $kit, 'get_settings' ) ? $kit : null;
	}

	/**
	 * Kit 的顏色、字型、版寬。
	 *
	 * @return array<string, mixed>
	 */
	public static function data(): array {
		$kit = self::kit();
		if ( ! $kit ) {
			return [
				'kit_id'     => 0,
				'colors'     => [],
				'typography' => [],
			];
		}
		$settings = (array) $kit->get_settings();
		$colors   = [];
		foreach ( [ 'system_colors' => true, 'custom_colors' => false ] as $key => $system ) {
			foreach ( (array) ( $settings[ $key ] ?? [] ) as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['_id'] ) ) {
					continue;
				}
				$colors[] = [
					'id'      => (string) $row['_id'],
					'title'   => (string) ( $row['title'] ?? '' ),
					'hex'     => (string) ( $row['color'] ?? '' ),
					'css_var' => '--e-global-color-' . $row['_id'],
					'system'  => $system,
				];
			}
		}
		$typography = [];
		foreach ( [ 'system_typography' => true, 'custom_typography' => false ] as $key => $system ) {
			foreach ( (array) ( $settings[ $key ] ?? [] ) as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['_id'] ) ) {
					continue;
				}
				$size         = $row['typography_font_size'] ?? null;
				$typography[] = [
					'id'          => (string) $row['_id'],
					'title'       => (string) ( $row['title'] ?? '' ),
					'font_family' => (string) ( $row['typography_font_family'] ?? '' ),
					'font_weight' => (string) ( $row['typography_font_weight'] ?? '' ),
					'font_size'   => is_array( $size ) && isset( $size['size'] ) && '' !== (string) $size['size'] ? $size['size'] . ( $size['unit'] ?? 'px' ) : '',
					'css_var'     => '--e-global-typography-' . $row['_id'] . '-font-family',
					'system'      => $system,
				];
			}
		}
		$width = $settings['container_width'] ?? null;
		return [
			'kit_id'          => method_exists( $kit, 'get_id' ) ? (int) $kit->get_id() : 0,
			'colors'          => $colors,
			'typography'      => $typography,
			'container_width' => is_array( $width ) && isset( $width['size'] ) && '' !== (string) $width['size'] ? $width['size'] . ( $width['unit'] ?? 'px' ) : '1140px（預設）',
		];
	}

	/**
	 * Kit 顏色 ID 清單。
	 *
	 * @return string[]
	 */
	public static function color_ids(): array {
		return array_column( self::data()['colors'], 'id' );
	}

	/**
	 * Kit 字型 ID 清單。
	 *
	 * @return string[]
	 */
	public static function typography_ids(): array {
		return array_column( self::data()['typography'], 'id' );
	}
}
