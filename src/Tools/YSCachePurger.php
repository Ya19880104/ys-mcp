<?php
/**
 * 寫入後清快取
 *
 * 工具執行期間記下被改到的文章與「全站性」變更（option、選單、分類），成功後：
 * - 清 WordPress 物件快取裡的文章；
 * - 叫有安裝的頁面快取清掉：YS CACHE（只清本機 HTML，不呼叫遠端 CDN）、LiteSpeed Cache、WP Rocket、
 *   W3 Total Cache、WP Super Cache、SiteGround Optimizer。沒裝就不呼叫。
 * 其他快取外掛可以掛 ys_mcp_purge_cache。
 *
 * @package YangSheep\MCP\Tools
 */

namespace YangSheep\MCP\Tools;

defined( 'ABSPATH' ) || exit;

final class YSCachePurger {

	/** @var int[] 改到的文章。 */
	private static array $posts = [];

	/** 有全站性的變更。 */
	private static bool $site_wide = false;

	/** 正在記錄中。 */
	private static bool $tracking = false;

	/** 開始記錄。 */
	public static function begin(): void {
		self::$posts     = [];
		self::$site_wide = false;
		self::$tracking  = true;
		add_action( 'save_post', [ self::class, 'on_post' ], 99 );
		add_action( 'deleted_post', [ self::class, 'on_post' ], 99 );
		add_action( 'trashed_post', [ self::class, 'on_post' ], 99 );
		add_action( 'untrashed_post', [ self::class, 'on_post' ], 99 );
		add_action( 'updated_option', [ self::class, 'on_option' ], 99 );
		add_action( 'added_option', [ self::class, 'on_option' ], 99 );
		add_action( 'deleted_option', [ self::class, 'on_option' ], 99 );
		add_action( 'wp_update_nav_menu', [ self::class, 'on_site_wide' ], 99 );
		add_action( 'edited_term', [ self::class, 'on_site_wide' ], 99 );
		add_action( 'delete_term', [ self::class, 'on_site_wide' ], 99 );
		// v0.2：新分類、選單項目、刪選單、換主題、文章分類指派、留言變動。
		add_action( 'created_term', [ self::class, 'on_site_wide' ], 99 );
		add_action( 'wp_update_nav_menu_item', [ self::class, 'on_site_wide' ], 99 );
		add_action( 'wp_delete_nav_menu', [ self::class, 'on_site_wide' ], 99 );
		add_action( 'switch_theme', [ self::class, 'on_site_wide' ], 99 );
		add_action( 'set_object_terms', [ self::class, 'on_post' ], 99 );
		add_action( 'wp_set_comment_status', [ self::class, 'on_comment' ], 99 );
		add_action( 'comment_post', [ self::class, 'on_comment' ], 99 );
		add_action( 'deleted_comment', [ self::class, 'on_comment' ], 99 );
	}

	/**
	 * 結束記錄；成功時清快取。回傳清了哪些快取。
	 *
	 * @param bool $succeeded 工具是否成功。
	 * @return string[]
	 */
	public static function end( bool $succeeded ): array {
		remove_action( 'save_post', [ self::class, 'on_post' ], 99 );
		remove_action( 'deleted_post', [ self::class, 'on_post' ], 99 );
		remove_action( 'trashed_post', [ self::class, 'on_post' ], 99 );
		remove_action( 'untrashed_post', [ self::class, 'on_post' ], 99 );
		remove_action( 'updated_option', [ self::class, 'on_option' ], 99 );
		remove_action( 'added_option', [ self::class, 'on_option' ], 99 );
		remove_action( 'deleted_option', [ self::class, 'on_option' ], 99 );
		remove_action( 'wp_update_nav_menu', [ self::class, 'on_site_wide' ], 99 );
		remove_action( 'edited_term', [ self::class, 'on_site_wide' ], 99 );
		remove_action( 'delete_term', [ self::class, 'on_site_wide' ], 99 );
		remove_action( 'created_term', [ self::class, 'on_site_wide' ], 99 );
		remove_action( 'wp_update_nav_menu_item', [ self::class, 'on_site_wide' ], 99 );
		remove_action( 'wp_delete_nav_menu', [ self::class, 'on_site_wide' ], 99 );
		remove_action( 'switch_theme', [ self::class, 'on_site_wide' ], 99 );
		remove_action( 'set_object_terms', [ self::class, 'on_post' ], 99 );
		remove_action( 'wp_set_comment_status', [ self::class, 'on_comment' ], 99 );
		remove_action( 'comment_post', [ self::class, 'on_comment' ], 99 );
		remove_action( 'deleted_comment', [ self::class, 'on_comment' ], 99 );
		self::$tracking = false;

		if ( ! $succeeded || ( ! self::$site_wide && [] === self::$posts ) ) {
			return [];
		}
		return self::purge( array_values( array_unique( self::$posts ) ), self::$site_wide );
	}

	/**
	 * 文章變更。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function on_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id > 0 && ! wp_is_post_revision( $post_id ) ) {
			self::$posts[] = $post_id;
		}
	}

	/**
	 * option 變更：暫存與 cron 之類的內部 option 不算。
	 *
	 * @param string $option option 名稱。
	 */
	public static function on_option( $option ): void {
		$option = (string) $option;
		foreach ( [ '_transient', '_site_transient', 'cron', 'ys_mcp_', 'rewrite_rules' ] as $quiet ) {
			if ( 0 === strpos( $option, $quiet ) ) {
				return;
			}
		}
		self::$site_wide = true;
	}

	/**
	 * 留言變更：清留言所屬文章的快取（刪除後查不到文章就算了）。
	 *
	 * @param int|string $comment_id 留言 ID。
	 */
	public static function on_comment( $comment_id ): void {
		$comment = get_comment( (int) $comment_id );
		if ( $comment instanceof \WP_Comment && (int) $comment->comment_post_ID > 0 ) {
			self::$posts[] = (int) $comment->comment_post_ID;
		}
	}

	/** 選單、分類等全站性變更。 */
	public static function on_site_wide(): void {
		self::$site_wide = true;
	}

	/**
	 * 清快取。
	 *
	 * @param int[] $post_ids  文章。
	 * @param bool  $site_wide 全站。
	 * @return string[] 清了哪些。
	 */
	public static function purge( array $post_ids, bool $site_wide ): array {
		$done = [];
		foreach ( $post_ids as $id ) {
			clean_post_cache( $id );
		}

		// YS CACHE（本機 HTML 快取；只清本機，不打 CDN）。
		if ( class_exists( '\YangSheep\Cache\YSCache' ) && method_exists( '\YangSheep\Cache\YSCache', 'purge' ) ) {
			try {
				\YangSheep\Cache\YSCache::purge( 'local' );
				$done[] = 'YS CACHE';
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		// LiteSpeed Cache。
		if ( defined( 'LSCWP_V' ) || has_action( 'litespeed_purge_all' ) ) {
			if ( $site_wide ) {
				do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed 的 hook
			} else {
				foreach ( $post_ids as $id ) {
					do_action( 'litespeed_purge_post', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				}
			}
			$done[] = 'LiteSpeed Cache';
		}

		// WP Rocket。
		if ( $site_wide && function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$done[] = 'WP Rocket';
		} elseif ( function_exists( 'rocket_clean_post' ) ) {
			foreach ( $post_ids as $id ) {
				rocket_clean_post( $id );
			}
			$done[] = 'WP Rocket';
		}

		// W3 Total Cache。
		if ( $site_wide && function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$done[] = 'W3 Total Cache';
		} elseif ( function_exists( 'w3tc_flush_post' ) ) {
			foreach ( $post_ids as $id ) {
				w3tc_flush_post( $id );
			}
			$done[] = 'W3 Total Cache';
		}

		// WP Super Cache。
		if ( $site_wide && function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			$done[] = 'WP Super Cache';
		} elseif ( function_exists( 'wp_cache_post_change' ) ) {
			foreach ( $post_ids as $id ) {
				wp_cache_post_change( $id );
			}
			$done[] = 'WP Super Cache';
		}

		// SiteGround Optimizer。
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
			$done[] = 'SiteGround Optimizer';
		}

		/**
		 * 其他快取外掛在這裡清。
		 *
		 * @param int[] $post_ids  改到的文章。
		 * @param bool  $site_wide 是否有全站性變更。
		 */
		do_action( 'ys_mcp_purge_cache', $post_ids, $site_wide );

		return $done;
	}
}
