<?php
/**
 * Blocksy Pro（Companion 付費版）偵測（1.1.0）
 *
 * 沒有 Pro 時不註冊任何 Pro 專屬工具、說明裡也不承諾 Pro 功能。有 Pro 時，既有的工具能改的範圍：
 * 每一個既有頁首／頁尾版本（sections[]，Pro 可以有多個）的白名單元件與擺放；不支援新增或刪除版本、
 * 顯示條件（conditions）、內容區塊（content blocks）、彈出視窗。
 *
 * @package YangSheep\MCP\Tools\Blocksy
 */

namespace YangSheep\MCP\Tools\Blocksy;

defined( 'ABSPATH' ) || exit;

final class YSBlocksyPro {

	/**
	 * 偵測結果：Companion 有沒有裝、方案、Pro 功能能不能用；Pro 能用時附支援與不支援的範圍。
	 *
	 * @return array<string, mixed>
	 */
	public static function info(): array {
		$companion = function_exists( 'blocksy_companion_get_capabilities' ) || function_exists( 'blc_get_capabilities' );
		$plan      = $companion ? 'free' : '';
		$premium   = false;
		try {
			$caps = null;
			if ( function_exists( 'blocksy_companion_get_capabilities' ) ) {
				$caps = blocksy_companion_get_capabilities();
			} elseif ( function_exists( 'blc_get_capabilities' ) ) {
				$caps = blc_get_capabilities();
			}
			if ( is_object( $caps ) && method_exists( $caps, 'get_plan' ) ) {
				$plan = (string) $caps->get_plan();
			}
			if ( function_exists( 'blocksy_companion_can_use_premium_code' ) ) {
				$premium = (bool) blocksy_companion_can_use_premium_code();
			} elseif ( function_exists( 'blc_can_use_premium_code' ) ) {
				$premium = (bool) blc_can_use_premium_code();
			}
		} catch ( \Throwable $e ) {
			$premium = false;
		}
		$active = $premium && '' !== $plan && 'free' !== $plan;
		$out    = [
			'companion' => $companion,
			'plan'      => '' === $plan ? null : $plan,
			'active'    => $active,
		];
		if ( $active ) {
			$out['supported']     = [
				'每一個既有頁首、頁尾版本（header_placements／footer_placements 的 sections[]）的白名單元件設定與擺放',
			];
			$out['not_supported'] = [
				'新增、刪除或改名頁首頁尾版本',
				'顯示條件（conditions）',
				'內容區塊（content blocks）、彈出視窗',
			];
		}
		return $out;
	}
}
