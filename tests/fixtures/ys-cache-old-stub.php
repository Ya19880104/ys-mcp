<?php
/**
 * 測試替身：舊版 YS CACHE（沒有 purgePage() 的介面，例如 0.1.0）。
 *
 * 只在 selftest-110c 的行程裡、站上沒有載入 YS CACHE 時 require；不要放進 mu-plugins。
 * 照舊版的行為：purge( 'local' ) 只清本機 HTML；purge( 'cdn' ) 只清 CDN（沒設定 CDN 時回一筆 skipped），不清本機；purge( 'all' ) 兩者都清。
 * 每次呼叫的 scope 依序記在 YSCache::$calls。
 *
 * @package YangSheep\MCP\Tests
 */

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\YSCache', false ) ) {
	/**
	 * 舊版 YS CACHE 替身。
	 */
	final class YSCache {

		/** @var string[] 呼叫過的 scope（依序）。 */
		public static array $calls = [];

		/**
		 * 清除。
		 *
		 * @param string $scope local、cdn 或 all。
		 * @return array<int, array<string, mixed>>
		 */
		public static function purge( string $scope ): array {
			self::$calls[] = $scope;
			$results       = [];
			if ( in_array( $scope, [ 'local', 'all' ], true ) ) {
				$results[] = [ 'layer' => 'YS CACHE', 'status' => 'ok', 'message' => 'HTML cache cleared.', 'http' => 0 ];
			}
			if ( 'local' !== $scope ) {
				$results[] = [ 'layer' => 'CDN', 'status' => 'skipped', 'message' => 'No CDN purge integrations are enabled.', 'http' => 0 ];
			}
			return $results;
		}
	}
}
