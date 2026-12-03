<?php
/**
 * 寫入後清快取，以及 cache-purge 工具的單頁、整站清除
 *
 * 工具執行期間記下被改到的文章與「全站性」變更（option、選單、分類、主題、小工具等），成功後：
 * - 清 WordPress 物件快取裡的文章；
 * - 只改到文章時逐頁清（1.1.0）：每篇文章的網址（改網址、移到垃圾桶、刪除前的舊網址也算），加上會列出這篇文章的頁面
 *   （related_urls()：首頁、所屬分類與標籤等公開分類法的彙整頁與上層分類、文章類型彙整頁、feed；改之前公開的也記改之前的），
 *   多語網站再加上各語言的網址，全部經 own_url() 只留本站網址。
 *   YS CACHE 用 YSCache::purgePage()（本機 HTML 與 CDN 的那一頁）；改到超過 PAGE_LIMIT 篇、網址超過 URL_LIMIT 個，
 *   或 YS CACHE 回報某一層（例如 YS CLOUD）只能整站清除時，改清整站。cache-purge 工具的 post_id 單頁只清那一頁（post_urls()）。
 * - 有全站性變更時清整站：YS CACHE 用 YSCache::purge( 'cdn' )（本機 HTML＋CDN；不重設 OPcache，所以不用 'all'）。
 * - 舊版 YS CACHE 沒有 purgePage()：逐頁退回 YSCache::purge( 'local' )（只清本機、整站）；
 *   清整站先 purge( 'local' ) 再 purge( 'cdn' )（舊版的 cdn 只清 CDN，不清本機 HTML）。
 * - LiteSpeed Cache、WP Rocket、W3 Total Cache、WP Super Cache、SiteGround Optimizer 照各自的單篇或整站函式清。沒裝就不呼叫。
 * 其他快取外掛可以掛 ys_mcp_purge_cache；多語外掛的其他網址可以用 ys_mcp_purge_urls 補。
 *
 * 每一層的結果（快取、層、狀態 ok／skipped／error、說明）記在 report() 的 results，cache-purge 工具原樣回給 AI。
 *
 * @package YangSheep\MCP\Tools
 */

namespace YangSheep\MCP\Tools;

use YangSheep\MCP\Tools\Multilingual\YSMultilingualEnv;

defined( 'ABSPATH' ) || exit;

final class YSCachePurger {

	/** 一次逐頁清最多幾篇文章，超過就清整站。 */
	public const PAGE_LIMIT = 20;

	/** 一次逐頁清最多幾個網址（含相關網址與各語言），超過就清整站。 */
	public const URL_LIMIT = 100;

	/** YS CACHE 的類別。 */
	private const YS_CACHE = '\YangSheep\Cache\YSCache';

	/** @var int[] 改到的文章。 */
	private static array $posts = [];

	/** @var string[] 改之前的網址（改網址、移到垃圾桶、刪除前記下）。 */
	private static array $before = [];

	/** 有全站性的變更。 */
	private static bool $site_wide = false;

	/** 正在記錄中。 */
	private static bool $tracking = false;

	/** 正在清快取（清除本身寫的 option 不算變更）。 */
	private static bool $purging = false;

	/** @var array<string, mixed> 上一次 end() 的清除結果。 */
	private static array $last = [];

	/** 文章變更的 hook（→ on_post）。 */
	private const POST_HOOKS = [ 'save_post', 'deleted_post', 'trashed_post', 'untrashed_post', 'set_object_terms' ];

	/** 改之前要先記網址的 hook（→ on_post_before）。 */
	private const BEFORE_HOOKS = [ 'pre_post_update', 'wp_trash_post', 'before_delete_post' ];

	/** option 變更的 hook（→ on_option）。 */
	private const OPTION_HOOKS = [ 'updated_option', 'added_option', 'deleted_option' ];

	/** 全站性變更的 hook（→ on_site_wide）。 */
	private const SITE_HOOKS = [ 'wp_update_nav_menu', 'edited_term', 'delete_term', 'created_term', 'wp_update_nav_menu_item', 'wp_delete_nav_menu', 'switch_theme' ];

	/** 留言變更的 hook（→ on_comment）。 */
	private const COMMENT_HOOKS = [ 'wp_set_comment_status', 'comment_post', 'deleted_comment' ];

	/** 開始記錄。 */
	public static function begin(): void {
		self::$posts     = [];
		self::$before    = [];
		self::$site_wide = false;
		self::$tracking  = true;
		self::$last      = [];
		self::hooks( 'add_action' );
	}

	/**
	 * 結束記錄；成功時清快取。回傳清了哪些快取（給稽核訊息；完整結果用 last()）。
	 *
	 * @param bool $succeeded 工具是否成功。
	 * @return string[]
	 */
	public static function end( bool $succeeded ): array {
		self::hooks( 'remove_action' );
		self::$tracking = false;

		if ( ! $succeeded || ( ! self::$site_wide && [] === self::$posts && [] === self::$before ) ) {
			return [];
		}
		self::$last = self::report( array_values( array_unique( self::$posts ) ), self::$site_wide, self::$before );
		return self::$last['caches'];
	}

	/**
	 * 上一次 end() 的清除結果（沒有清就是空陣列）。
	 *
	 * @return array<string, mixed>
	 */
	public static function last(): array {
		return self::$last;
	}

	/**
	 * 文章變更。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function on_post( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! self::$purging && $post_id > 0 && ! wp_is_post_revision( $post_id ) ) {
			self::$posts[] = $post_id;
		}
	}

	/**
	 * 文章改之前（更新、移到垃圾桶、永久刪除）：公開的文章先記下目前的網址與相關網址（改之前的分類、標籤），
	 * 改完網址變了、不公開了或換了分類，也清得到舊的那幾頁。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function on_post_before( $post_id ): void {
		$post_id = (int) $post_id;
		if ( self::$purging || $post_id <= 0 || wp_is_post_revision( $post_id ) || count( self::$before ) > self::URL_LIMIT ) {
			return;
		}
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post && str_ends_with( (string) $post->post_name, '__trashed' ) && 'trash' !== $post->post_status ) {
			// 移到垃圾桶時 wp_insert_post 先把 post_name 加上 __trashed 才觸發 pre_post_update：用原本的 slug 算舊網址。
			$post            = clone $post;
			$post->post_name = substr( (string) $post->post_name, 0, -strlen( '__trashed' ) );
		}
		$url = $post instanceof \WP_Post ? self::permalink( $post ) : '';
		if ( '' !== $url ) {
			self::$before   = array_merge( self::$before, [ $url ], self::related_urls( $post ) );
			self::$before   = array_values( array_unique( self::$before ) );
		}
	}

	/**
	 * option 變更：暫存與 cron 之類的內部 option 不算。
	 *
	 * @param string $option option 名稱。
	 */
	public static function on_option( $option ): void {
		if ( self::$purging ) {
			return;
		}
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
		if ( self::$purging ) {
			return;
		}
		$comment = get_comment( (int) $comment_id );
		if ( $comment instanceof \WP_Comment && (int) $comment->comment_post_ID > 0 ) {
			self::$posts[] = (int) $comment->comment_post_ID;
		}
	}

	/** 選單、分類、主題、小工具等全站性變更。 */
	public static function on_site_wide(): void {
		if ( ! self::$purging ) {
			self::$site_wide = true;
		}
	}

	/**
	 * 清快取（舊介面：cache-flush 與第三方呼叫）。回傳清了哪些快取。
	 *
	 * @param int[] $post_ids  文章。
	 * @param bool  $site_wide 全站。
	 * @return string[]
	 */
	public static function purge( array $post_ids, bool $site_wide ): array {
		return self::report( $post_ids, $site_wide )['caches'];
	}

	/**
	 * 清快取並回傳每一層的結果。
	 * 只有文章變更時逐頁清；全站性變更、文章或網址太多、YS CACHE 說某一層只能整站清時清整站。
	 *
	 * @param int[]    $post_ids   改到的文章。
	 * @param bool     $site_wide  有全站性變更。
	 * @param string[] $extra_urls 另外要清的網址（例如改之前的舊網址）。
	 * @return array{scope: string, reason: string, urls: string[], results: array<int, array<string, string>>, caches: string[]}
	 */
	public static function report( array $post_ids, bool $site_wide, array $extra_urls = [] ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		foreach ( $post_ids as $id ) {
			clean_post_cache( $id );
		}
		$reason = $site_wide ? '有全站性的變更（設定、選單、分類、主題或版面）' : '';
		$urls   = [];
		if ( ! $site_wide && count( $post_ids ) > self::PAGE_LIMIT ) {
			$site_wide = true;
			$reason    = '改到 ' . count( $post_ids ) . ' 篇，超過 ' . self::PAGE_LIMIT . ' 篇改清整站';
		}
		if ( ! $site_wide ) {
			$urls = $extra_urls;
			foreach ( $post_ids as $id ) {
				$url = self::permalink( $id );
				if ( '' !== $url ) {
					$urls[] = $url;
					$urls   = array_merge( $urls, self::related_urls( $id ) );
				}
			}
			$urls = self::with_languages( $urls, $post_ids );
			if ( count( $urls ) > self::URL_LIMIT ) {
				$site_wide = true;
				$reason    = count( $urls ) . ' 個網址，超過 ' . self::URL_LIMIT . ' 個改清整站';
				$urls      = [];
			}
		}
		if ( $site_wide ) {
			return self::run( 'site', [], $post_ids, $reason, true );
		}
		return self::run( 'page', $urls, $post_ids, '', true );
	}

	/**
	 * cache-purge 工具：清一頁（給網址）或整站。網址要先經 own_url() 驗證。
	 *
	 * @param string   $scope    page 或 site。
	 * @param string[] $urls     要清的網址（page）。
	 * @param int[]    $post_ids 對應的文章（page，給其他快取外掛用；沒有就空陣列）。
	 * @return array{scope: string, reason: string, urls: string[], results: array<int, array<string, string>>, caches: string[]}
	 */
	public static function manual( string $scope, array $urls, array $post_ids ): array {
		foreach ( $post_ids as $id ) {
			clean_post_cache( (int) $id );
		}
		return 'site' === $scope ? self::run( 'site', [], [], '手動清整站', false ) : self::run( 'page', $urls, $post_ids, '', false );
	}

	/**
	 * 一篇文章公開時的網址（含各語言），不公開或找不到回空陣列。
	 *
	 * @param int $post_id 文章 ID。
	 * @return string[]
	 */
	public static function post_urls( int $post_id ): array {
		$url = self::permalink( $post_id );
		return '' === $url ? [] : self::with_languages( [ $url ], [ $post_id ] );
	}

	/**
	 * 一篇公開文章被列出的頁面（只改文章時跟文章一起清）：首頁、所屬的公開分類法項目的彙整頁（含上層分類）、
	 * 文章類型彙整頁、feed（一般文章＝網站 feed；有彙整頁的自訂類型＝那個類型的 feed）。
	 * 不公開的文章回空陣列。回傳的是原始網址，呼叫端再經 own_url() 只留本站的（例如沒開固定網址時帶 ? 的彙整頁會被丟掉）。
	 *
	 * @param int|\WP_Post $post 文章 ID 或文章物件（改之前的狀態可以傳物件）。
	 * @return string[]
	 */
	public static function related_urls( $post ): array {
		$post = get_post( $post );
		if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
			return [];
		}
		$urls = [ home_url( '/' ) ];
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( ! $taxonomy instanceof \WP_Taxonomy || ! $taxonomy->public || ! $taxonomy->publicly_queryable ) {
				continue;
			}
			$terms = get_the_terms( $post, $taxonomy->name );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$ids = array_merge( [ (int) $term->term_id ], $taxonomy->hierarchical ? array_map( 'intval', get_ancestors( (int) $term->term_id, $taxonomy->name, 'taxonomy' ) ) : [] );
				foreach ( $ids as $term_id ) {
					$link = get_term_link( $term_id, $taxonomy->name );
					if ( is_string( $link ) ) {
						$urls[] = $link;
					}
				}
			}
		}
		$archive = get_post_type_archive_link( $post->post_type );
		if ( is_string( $archive ) ) {
			$urls[] = $archive;
		}
		$feed = 'post' === $post->post_type ? get_feed_link() : ( is_string( $archive ) ? get_post_type_archive_feed_link( $post->post_type ) : false );
		if ( is_string( $feed ) ) {
			$urls[] = $feed;
		}
		return array_values( array_unique( $urls ) );
	}

	/**
	 * 本站的網址才收：主機與連接埠相同、在網站路徑底下、沒有帳號密碼、查詢字串、錨點、. 與 .. 段、編碼過的斜線。
	 * 通過回正規化的網址（協定換成本站的），不通過回 WP_Error（說明原因）。
	 *
	 * @param string $url 網址。
	 * @return string|\WP_Error
	 */
	public static function own_url( string $url ) {
		$url  = trim( $url );
		$site = wp_parse_url( home_url( '/' ) );
		$home = is_array( $site ) ? (string) ( $site['host'] ?? '' ) : '';
		if ( '' === $url || strlen( $url ) > 2048 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return new \WP_Error( 'ys_mcp_cache_url_invalid', '網址格式不對（空白、太長或有控制字元）。' );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( (string) $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
			return new \WP_Error( 'ys_mcp_cache_url_invalid', '要給完整的網址（http:// 或 https:// 開頭）。' );
		}
		if ( '' === $home || 0 !== strcasecmp( (string) $parts['host'], $home ) ) {
			return new \WP_Error( 'ys_mcp_cache_url_foreign', '只能清本站（' . $home . '）的網址，其他網站的網址不收。' );
		}
		$scheme    = strtolower( (string) ( $site['scheme'] ?? 'https' ) );
		$default   = 'https' === $scheme ? 443 : 80;
		$site_port = (int) ( $site['port'] ?? $default );
		// 沒寫連接埠就當成本站的（http:// 開頭的本站網址照收，協定換成本站的）；有寫就要跟本站一樣。
		if ( isset( $parts['port'] ) && (int) $parts['port'] !== $site_port ) {
			return new \WP_Error( 'ys_mcp_cache_url_foreign', '只能清本站（' . $home . '）的網址，連接埠不同。' );
		}
		if ( array_intersect( [ 'user', 'pass', 'query', 'fragment' ], array_keys( $parts ) ) ) {
			return new \WP_Error( 'ys_mcp_cache_url_invalid', '網址不能有帳號密碼、? 查詢字串或 # 錨點；頁面快取只存沒有查詢字串的網址。' );
		}
		$path     = (string) ( $parts['path'] ?? '/' );
		$path     = '' === $path ? '/' : $path;
		$decoded  = rawurldecode( $path );
		$base     = rtrim( rawurldecode( (string) ( $site['path'] ?? '/' ) ), '/' );
		$in_scope = $decoded === $base || 0 === strpos( $decoded, $base . '/' );
		// 規則跟 YS CACHE 的單頁清除一樣：編碼過的斜線、反斜線、% 本身與不完整的 % 編碼不收。
		if ( 0 !== strpos( $path, '/' ) || false !== strpos( $path, '//' ) || preg_match( '~%(?:2f|5c|25)|%(?![0-9a-f]{2})~i', $path )
			|| preg_match( '~[\x00-\x20\x7f?#\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $decoded ) || ! $in_scope ) {
			return new \WP_Error( 'ys_mcp_cache_url_invalid', '網址的路徑不對（要在本站的路徑底下，不能有 . 或 .. 段、編碼過的斜線或不完整的 % 編碼）。' );
		}
		$authority = $scheme . '://' . $home . ( isset( $site['port'] ) && (int) $site['port'] !== $default ? ':' . (int) $site['port'] : '' );
		return $authority . $path;
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 掛上或拿掉記錄用的 hook。
	 *
	 * @param string $fn add_action 或 remove_action。
	 */
	private static function hooks( string $fn ): void {
		foreach ( self::POST_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_post' ], 99 );
		}
		foreach ( self::BEFORE_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_post_before' ], 1 );
		}
		foreach ( self::OPTION_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_option' ], 99 );
		}
		foreach ( self::SITE_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_site_wide' ], 99 );
		}
		foreach ( self::COMMENT_HOOKS as $hook ) {
			$fn( $hook, [ self::class, 'on_comment' ], 99 );
		}
	}

	/**
	 * 公開文章目前的網址；不公開（草稿、私密、不公開的類型）或找不到回空字串。
	 *
	 * @param int|\WP_Post $post_id 文章 ID 或文章物件。
	 */
	private static function permalink( $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! is_post_publicly_viewable( $post ) ) {
			return '';
		}
		$url = get_permalink( $post );
		return is_string( $url ) && '' !== $url ? $url : '';
	}

	/**
	 * 加上各語言的網址（TranslatePress：同一篇文章各語言一個網址），再交給 ys_mcp_purge_urls。只留本站的、去重。
	 *
	 * @param string[] $urls     網址。
	 * @param int[]    $post_ids 文章。
	 * @return string[]
	 */
	private static function with_languages( array $urls, array $post_ids ): array {
		$all = $urls;
		if ( [] !== $urls && class_exists( YSMultilingualEnv::class ) && YSMultilingualEnv::tp_available() ) {
			$default = YSMultilingualEnv::default_language();
			foreach ( YSMultilingualEnv::published_languages() as $language ) {
				if ( $language === $default ) {
					continue;
				}
				foreach ( $urls as $url ) {
					$all[] = YSMultilingualEnv::url_for_language( $language, $url );
				}
			}
		}
		/**
		 * 逐頁清除前，補上同一篇文章的其他網址（例如其他多語外掛的語言網址）。只收本站的網址。
		 *
		 * @param string[] $all      網址。
		 * @param int[]    $post_ids 改到的文章。
		 */
		$all = (array) apply_filters( 'ys_mcp_purge_urls', $all, $post_ids );
		$out = [];
		foreach ( $all as $url ) {
			$own = is_string( $url ) ? self::own_url( $url ) : null;
			if ( is_string( $own ) ) {
				$out[ $own ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * 實際清除。
	 *
	 * @param string   $scope    page 或 site。
	 * @param string[] $urls     page 的網址。
	 * @param int[]    $post_ids 文章（其他快取外掛逐篇清用）。
	 * @param string   $reason   清整站的原因。
	 * @param bool     $auto     寫入後自動清（YS CACHE 某一層只能整站清時自動改清整站）；手動不改，回報給 AI。
	 * @return array{scope: string, reason: string, urls: string[], results: array<int, array<string, string>>, caches: string[]}
	 */
	private static function run( string $scope, array $urls, array $post_ids, string $reason, bool $auto ): array {
		self::$purging = true;
		try {
			$results = [];
			$caches  = [];

			// YS CACHE。
			if ( class_exists( self::YS_CACHE ) && method_exists( self::YS_CACHE, 'purge' ) ) {
				$ys = 'site' === $scope ? self::ys_cache_site() : self::ys_cache_pages( $urls );
				if ( 'page' === $scope && $auto && $ys['site_only'] ) {
					// 例如 YS CLOUD 只能整站清除：跟 YS CACHE 自己的規則一樣，內容變更改清整站。
					$scope  = 'site';
					$reason = $ys['site_only'];
					$ys     = self::ys_cache_site();
				}
				$results = array_merge( $results, $ys['results'] );
				if ( [] !== $ys['results'] ) {
					$caches[] = 'YS CACHE' . self::scope_label( $scope, count( $urls ), $ys['fallback'] );
				}
			}

			// 其他頁面快取外掛（各自的單篇或整站函式）。
			foreach ( self::third_party( $scope, $urls, $post_ids ) as $row ) {
				$results[] = $row;
				$caches[]  = $row['cache'] . ( 'site' === $scope ? '（整站）' : '（單頁）' );
			}

			/**
			 * 其他快取外掛在這裡清。
			 *
			 * @param int[] $post_ids  改到的文章（手動清整站時是空陣列）。
			 * @param bool  $site_wide 是否清整站。
			 * @param string[] $urls   逐頁清的網址（1.1.0；清整站時是空陣列）。
			 */
			do_action( 'ys_mcp_purge_cache', $post_ids, 'site' === $scope, 'site' === $scope ? [] : $urls );
		} finally {
			self::$purging = false;
		}
		return [
			'scope'   => $scope,
			'reason'  => $reason,
			'urls'    => 'site' === $scope ? [] : array_values( $urls ),
			'results' => $results,
			'caches'  => array_values( array_unique( $caches ) ),
		];
	}

	/**
	 * YS CACHE 逐頁清。沒有 purgePage() 的舊版退回清本機整站。
	 *
	 * @param string[] $urls 網址。
	 * @return array{results: array<int, array<string, string>>, site_only: string, fallback: bool}
	 */
	private static function ys_cache_pages( array $urls ): array {
		$class = self::YS_CACHE;
		if ( [] === $urls ) {
			return [ 'results' => [], 'site_only' => '', 'fallback' => false ];
		}
		if ( ! method_exists( $class, 'purgePage' ) ) {
			return [ 'results' => self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'local' ) ), '' ), 'site_only' => '', 'fallback' => true ];
		}
		$results   = [];
		$site_only = '';
		foreach ( $urls as $url ) {
			$rows = self::rows( 'YS CACHE', self::call( static fn() => $class::purgePage( $url ) ), $url );
			foreach ( $rows as $row ) {
				// YS CACHE 本機那層以外的錯誤（例如 YS CLOUD「只能整站清除」）：這一層沒辦法逐頁清。
				if ( 'error' === $row['status'] && 'YS CACHE' !== $row['layer'] && '' === $site_only ) {
					$site_only = '「' . $row['layer'] . '」只能整站清除，改清整站';
				}
			}
			$results = array_merge( $results, $rows );
		}
		return [ 'results' => $results, 'site_only' => $site_only, 'fallback' => false ];
	}

	/**
	 * YS CACHE 清整站：本機 HTML＋CDN（purge('cdn')）；不認得 cdn（沒有結果）時退回 local。
	 * 舊版（沒有 purgePage()）的 purge('cdn') 只清 CDN、不清本機 HTML：先 purge('local') 再 purge('cdn')，
	 * 跟新版一樣先清本機，CDN 清完回源時才不會又拿到舊的本機 HTML。
	 *
	 * @return array{results: array<int, array<string, string>>, site_only: string, fallback: bool}
	 */
	private static function ys_cache_site(): array {
		$class = self::YS_CACHE;
		if ( ! method_exists( $class, 'purgePage' ) ) {
			$local = self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'local' ) ), '' );
			$cdn   = self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'cdn' ) ), '' );
			return [ 'results' => array_merge( $local, $cdn ), 'site_only' => '', 'fallback' => [] === $cdn ];
		}
		$rows     = self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'cdn' ) ), '' );
		$fallback = false;
		if ( [] === $rows ) {
			$rows     = self::rows( 'YS CACHE', self::call( static fn() => $class::purge( 'local' ) ), '' );
			$fallback = true;
		}
		return [ 'results' => $rows, 'site_only' => '', 'fallback' => $fallback ];
	}

	/**
	 * 呼叫 YS CACHE，例外當成一筆錯誤。
	 *
	 * @param callable $fn 呼叫。
	 * @return array<int, mixed>
	 */
	private static function call( callable $fn ): array {
		try {
			$out = $fn();
			return is_array( $out ) ? $out : [];
		} catch ( \Throwable $e ) {
			error_log( 'YS MCP：YS CACHE 清除拋出例外 ' . get_class( $e ) . '：' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return [ [ 'layer' => 'YS CACHE', 'status' => 'error', 'message' => 'YS CACHE 清除時發生錯誤。' ] ];
		}
	}

	/**
	 * YS CACHE 回傳的結果整理成固定欄位（快取、層、狀態、說明、網址）。
	 *
	 * @param string            $cache 快取名稱。
	 * @param array<int, mixed> $raw   YS CACHE 的結果。
	 * @param string            $url   網址（整站時空字串）。
	 * @return array<int, array<string, string>>
	 */
	private static function rows( string $cache, array $raw, string $url ): array {
		$out = [];
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$status = (string) ( $row['status'] ?? '' );
			$item   = [
				'cache'   => $cache,
				'layer'   => sanitize_text_field( (string) ( $row['layer'] ?? $cache ) ),
				'status'  => in_array( $status, [ 'ok', 'skipped', 'error' ], true ) ? $status : 'ok',
				'message' => sanitize_text_field( (string) ( $row['message'] ?? '' ) ),
			];
			if ( '' !== $url ) {
				$item['url'] = $url;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * 其他頁面快取外掛。逐頁時有網址的用網址函式，沒有就用文章函式；整站用整站函式。
	 *
	 * @param string   $scope    page 或 site。
	 * @param string[] $urls     網址。
	 * @param int[]    $post_ids 文章。
	 * @return array<int, array<string, string>>
	 */
	private static function third_party( string $scope, array $urls, array $post_ids ): array {
		$site = 'site' === $scope;
		$out  = [];
		$ok   = static function ( string $cache, string $message ) use ( &$out ): void {
			$out[] = [ 'cache' => $cache, 'layer' => $cache, 'status' => 'ok', 'message' => $message ];
		};
		$page_msg = '已要求清除這' . ( count( $urls ) > 1 || count( $post_ids ) > 1 ? '幾' : '' ) . '頁。';

		// LiteSpeed Cache。
		if ( defined( 'LSCWP_V' ) || has_action( 'litespeed_purge_all' ) ) {
			if ( $site ) {
				do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed 的 hook
			} else {
				foreach ( $post_ids as $id ) {
					do_action( 'litespeed_purge_post', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				}
				foreach ( $urls as $url ) {
					do_action( 'litespeed_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				}
			}
			$ok( 'LiteSpeed Cache', $site ? '已要求清除整站。' : $page_msg );
		}

		// WP Rocket。
		if ( $site && function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
			$ok( 'WP Rocket', '已要求清除整站。' );
		} elseif ( ! $site && ( function_exists( 'rocket_clean_post' ) || function_exists( 'rocket_clean_files' ) ) ) {
			foreach ( $post_ids as $id ) {
				if ( function_exists( 'rocket_clean_post' ) ) {
					rocket_clean_post( $id );
				}
			}
			if ( [] !== $urls && function_exists( 'rocket_clean_files' ) ) {
				rocket_clean_files( $urls );
			}
			$ok( 'WP Rocket', $page_msg );
		}

		// W3 Total Cache。
		if ( $site && function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
			$ok( 'W3 Total Cache', '已要求清除整站。' );
		} elseif ( ! $site && ( function_exists( 'w3tc_flush_post' ) || function_exists( 'w3tc_flush_url' ) ) ) {
			foreach ( $post_ids as $id ) {
				if ( function_exists( 'w3tc_flush_post' ) ) {
					w3tc_flush_post( $id );
				}
			}
			foreach ( $urls as $url ) {
				if ( function_exists( 'w3tc_flush_url' ) ) {
					w3tc_flush_url( $url );
				}
			}
			$ok( 'W3 Total Cache', $page_msg );
		}

		// WP Super Cache。
		if ( $site && function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
			$ok( 'WP Super Cache', '已要求清除整站。' );
		} elseif ( ! $site && ( function_exists( 'wp_cache_post_change' ) || function_exists( 'wpsc_delete_url_cache' ) ) ) {
			foreach ( $post_ids as $id ) {
				if ( function_exists( 'wp_cache_post_change' ) ) {
					wp_cache_post_change( $id );
				}
			}
			foreach ( $urls as $url ) {
				if ( function_exists( 'wpsc_delete_url_cache' ) ) {
					wpsc_delete_url_cache( $url );
				}
			}
			$ok( 'WP Super Cache', $page_msg );
		}

		// SiteGround Optimizer（給網址只清那一頁，不給清整站；逐頁卻沒有網址時，例如只改了草稿，不清）。
		if ( function_exists( 'sg_cachepress_purge_cache' ) && ( $site || [] !== $urls ) ) {
			if ( $site ) {
				sg_cachepress_purge_cache();
				$ok( 'SiteGround Optimizer', '已要求清除整站。' );
			} else {
				foreach ( $urls as $url ) {
					sg_cachepress_purge_cache( $url );
				}
				$ok( 'SiteGround Optimizer', $page_msg );
			}
		}

		return $out;
	}

	/**
	 * 稽核訊息用的範圍說明。
	 *
	 * @param string $scope    page 或 site。
	 * @param int    $urls     網址數。
	 * @param bool   $fallback YS CACHE 舊版退回本機整站。
	 */
	private static function scope_label( string $scope, int $urls, bool $fallback ): string {
		if ( $fallback ) {
			return '（本機整站）';
		}
		return 'site' === $scope ? '（整站）' : '（單頁 ' . $urls . ' 個網址）';
	}
}
