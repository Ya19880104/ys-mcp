<?php
/**
 * 內容變更時讓 Rank Math 更新網站地圖（1.6.0）
 *
 * Rank Math 只在後台頁面與 WP-Cron 才監看文章、分類、作者的變更（includes/modules/sitemap/class-sitemap.php）。
 * AI 連線走 REST，兩個都不是：發布的頁面不會進網站地圖，要等下次有人在後台存檔。
 * 工具執行前把 Rank Math 自己的監看打開，規則（哪些類型、哪些分類、草稿與加密的文章不算）與後台存檔完全一樣，
 * 由 Rank Math 在 shutdown 一次清掉，同一次請求每個類型只清一次。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

defined( 'ABSPATH' ) || exit;

final class YSRankMathSitemapWatch {

	/** Rank Math 監看內容變更的類別。 */
	private const WATCHER = 'RankMath\Sitemap\Cache_Watcher';

	/** 打開監看；沒裝 Rank Math、網站地圖沒開，或已經在監看就不做。 */
	public static function start(): void {
		if ( ! class_exists( 'RankMath' ) || ! YSRankMathPack::module_active( 'sitemap' ) || ! class_exists( self::WATCHER ) ) {
			return;
		}
		if ( ! method_exists( self::WATCHER, 'clear_queued' ) || ! method_exists( self::WATCHER, 'invalidate' ) || false !== has_action( 'shutdown', [ self::WATCHER, 'clear_queued' ] ) ) {
			return;
		}
		$watcher = self::WATCHER;
		new $watcher();
		add_action( 'before_delete_post', [ self::class, 'on_delete' ], 10, 2 );
	}

	/**
	 * 直接永久刪除已發布的內容：不會經過「存檔」，Rank Math 自己接不到。
	 *
	 * @param int      $post_id 文章 ID。
	 * @param \WP_Post $post    文章。
	 */
	public static function on_delete( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
			call_user_func( [ self::WATCHER, 'invalidate' ], $post->post_type );
		}
	}
}
