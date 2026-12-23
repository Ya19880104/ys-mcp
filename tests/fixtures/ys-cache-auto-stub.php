<?php
/**
 * 測試替身：有設定介面的 YS CACHE（0.2.x：settings()、purge()、purgePage()）。
 *
 * 只在 selftest-149 的行程裡、站上沒有載入 YS CACHE 時 require；不要放進 mu-plugins。
 *
 * @package YangSheep\MCP\Tests
 */

namespace YangSheep\Cache;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\YSCache', false ) ) {
	/**
	 * YS CACHE 替身。
	 */
	final class YSCache {

		/** @var bool 後台的「自動清除」。 */
		public static bool $auto = true;

		/**
		 * 設定。
		 *
		 * @param bool $fresh 重讀。
		 * @return array<string, mixed>
		 */
		public static function settings( bool $fresh = false ): array {
			unset( $fresh );
			return [ 'auto_purge' => self::$auto ];
		}

		/**
		 * 清除。
		 *
		 * @param string $scope local、cdn 或 all。
		 * @return array<int, array<string, mixed>>
		 */
		public static function purge( string $scope ): array {
			$rows = [ [ 'layer' => 'YS CACHE', 'status' => 'ok', 'message' => '已清除 HTML 快取。', 'http' => 0 ] ];
			if ( 'local' !== $scope ) { // 真的 YS CACHE：cdn 與 all 都先清本機 HTML，再清 CDN。
				$rows[] = [ 'layer' => 'CDN', 'status' => 'skipped', 'message' => '目前未啟用任何 CDN 清除整合。', 'http' => 0 ];
			}
			return $rows;
		}

		/**
		 * 清一頁。
		 *
		 * @param string $url 網址。
		 * @return array<int, array<string, mixed>>
		 */
		public static function purgePage( string $url ): array {
			unset( $url );
			return [ [ 'layer' => 'YS CACHE', 'status' => 'ok', 'message' => '', 'http' => 0 ] ];
		}
	}
}
