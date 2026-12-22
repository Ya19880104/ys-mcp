<?php
/**
 * YS MCP 1.4.6 自我測試：寫入後清快取補齊（只改欄位的工具、共用版面、相關頁面、更多快取外掛）。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-146.php --user=<管理員>
 * 涵蓋：
 * 1 只改文章欄位：公開文章改欄位＝單頁（含那篇的網址）；編輯鎖、_ys_mcp_ 開頭的欄位不算；草稿改欄位不清；工具回錯誤、但欄位已經改了照樣清（1.4.7），什麼都沒改到不清。
 * 2 真的工具：post-meta-update、post-featured-image-set、media-update 只改替代文字（清附件所屬的文章與用它當精選圖片的文章）。
 * 3 共用版面：navigation-create、wp_block 新增＝整站（附原因）；刪除導覽＝整站；report() 收到導覽＝整站；
 *   不公開的一般自訂類型不清；ys_mcp_global_post_types 加的類型＝整站。
 * 4 相關頁面：一般文章加作者與年／月／日彙整；靜態首頁的網站加文章頁（page_for_posts）；頁面不加作者與日期；商品加商店頁（有 WooCommerce 時）。
 * 5 fields-update 的 commit：分類欄位、使用者欄位＝整站；文章欄位＝單頁。
 * 6 WooCommerce 只改庫存的 hook（woocommerce_product_set_stock、*_set_stock_status）記到那個商品。
 * 7 其他快取外掛（站上沒有時換成測試替身，只在這個測試行程裡，所以放在最後）：FlyingPress、Cache Enabler、WP Fastest Cache、Breeze、
 *   Nginx Helper 的整站與單頁呼叫；只有網址沒有文章時 Breeze 不叫；逐頁沒有網址時 FlyingPress 不叫；Nginx Helper 沒開清除時記 skipped、
 *   不算進已清的快取；cache-purge 只有 skipped 時說「沒有清任何東西」。
 * V 版本 1.4.6、CHANGELOG、README、工具說明寫到 FlyingPress 等新支援的快取外掛。
 * 自建資料一律 ysmcp03-146 前綴，結束時讀回前綴再刪。每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Fields\YSFieldRegistry;
use YangSheep\MCP\Tools\Core\YSMediaWriteTools;
use YangSheep\MCP\Tools\Core\YSNavigationTools;
use YangSheep\MCP\Tools\Core\YSPostLifecycleTools;
use YangSheep\MCP\Tools\Core\YSPostMetaTools;
use YangSheep\MCP\Tools\Core\YSSiteTools;
use YangSheep\MCP\Tools\YSCachePurger;

global $wpdb;

$t_fail  = 0;
$t_pass  = 0;
$t_skip  = 0;
$t_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$t_fail, &$t_pass ): void {
	if ( $ok ) {
		++$t_pass;
		echo "PASS  {$label}\n";
	} else {
		++$t_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1500 ) . ')' : '' ) . "\n";
	}
};
$t_try = static function ( string $label, callable $fn ) use ( $t_check ): void {
	try {
		$r = $fn();
		$t_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$t_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$t_skipped = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$t_json = static fn( $v ): string => (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );
$t_read = static fn( string $rel ): string => is_readable( YS_MCP_PLUGIN_DIR . $rel ) ? (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

$t_admin = get_current_user_id();
if ( ! user_can( $t_admin, 'manage_options' ) ) {
	echo "FAIL  要用管理員跑（--user）\n";
	exit( 1 );
}

$t_tag   = 'ysmcp03-146';
$t_posts = [];
$t_terms = [];
$t_caps  = [];
add_action(
	'ys_mcp_purge_cache',
	static function ( $ids, $site, $urls = [] ) use ( &$t_caps ): void {
		$t_caps[] = [ 'ids' => array_map( 'intval', (array) $ids ), 'site' => (bool) $site, 'urls' => array_values( (array) $urls ) ];
	},
	10,
	3
);

/**
 * 在 begin()／end() 之間執行（跟 YSToolCaller 對寫入工具做的一樣），回傳 [工具結果, end() 的快取清單, last(), ys_mcp_purge_cache 收到的參數]。
 */
$t_run = static function ( callable $fn, bool $force_fail = false ) use ( &$t_caps ): array {
	$t_caps = [];
	YSCachePurger::begin();
	$out = null;
	try {
		$out = $fn();
	} finally {
		$caches = YSCachePurger::end( ! $force_fail && ! is_wp_error( $out ) );
	}
	return [ $out, $caches, YSCachePurger::last(), $t_caps[0] ?? null ];
};
$t_own = static function ( string $url ): string {
	$own = YSCachePurger::own_url( $url );
	return is_string( $own ) ? $own : '';
};

register_post_meta( 'post', 'ysmcp03_146_note', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] );
register_term_meta( 'category', 'ysmcp03_146_tmeta', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] );
register_meta( 'user', 'ysmcp03_146_umeta', [ 'type' => 'string', 'single' => true, 'show_in_rest' => true ] );
register_post_type( 'ysmcp03_146_lay', [ 'public' => false, 'label' => 'ysmcp03 146 layout' ] );

try {
	/* ───── 測試資料 ───── */
	$t_new = static function ( array $arr ) use ( &$t_posts, $t_tag, $t_admin ): int {
		$id = wp_insert_post( array_merge( [ 'post_title' => $t_tag . ' ' . wp_generate_password( 6, false ), 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => $t_admin ], $arr ), true );
		if ( is_wp_error( $id ) ) {
			throw new \RuntimeException( '建文章失敗：' . $id->get_error_message() );
		}
		$t_posts[] = (int) $id;
		return (int) $id;
	};
	$t_pub   = $t_new( [ 'post_name' => $t_tag . '-pub' ] );
	$t_pub2  = $t_new( [ 'post_name' => $t_tag . '-pub2' ] );
	$t_draft = $t_new( [ 'post_name' => $t_tag . '-draft', 'post_status' => 'draft' ] );
	$t_page  = $t_new( [ 'post_name' => $t_tag . '-page', 'post_type' => 'page' ] );
	$t_blog  = $t_new( [ 'post_name' => $t_tag . '-blog', 'post_type' => 'page' ] );
	$t_att   = wp_insert_attachment( [ 'post_title' => $t_tag . ' 圖', 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'post_parent' => $t_pub ], false, $t_pub, true );
	if ( is_wp_error( $t_att ) || (int) $t_att <= 0 ) {
		throw new \RuntimeException( '建附件失敗' );
	}
	$t_att     = (int) $t_att;
	$t_posts[] = $t_att;
	update_attached_file( $t_att, 'ysmcp03-146/ysmcp03-146.png' ); // 只要副檔名是圖片，精選圖片工具才收（檔案不用存在）。
	update_post_meta( $t_pub2, '_thumbnail_id', $t_att ); // 第二篇用它當精選圖片（在記錄之外設）。
	$t_link_pub  = $t_own( (string) get_permalink( $t_pub ) );
	$t_link_pub2 = $t_own( (string) get_permalink( $t_pub2 ) );
	$cat         = wp_insert_term( $t_tag . '-cat', 'category', [ 'slug' => $t_tag . '-cat' ] );
	if ( is_wp_error( $cat ) ) {
		throw new \RuntimeException( '建分類失敗：' . $cat->get_error_message() );
	}
	$t_cat     = (int) $cat['term_id'];
	$t_terms[] = $t_cat;

	/* ───── 1 只改文章欄位 ───── */
	$t_try(
		'[1] 公開文章只改欄位＝單頁，網址含那篇',
		static function () use ( $t_run, $t_pub, $t_link_pub, $t_json ) {
			[ , $caches, $last, $cap ] = $t_run( static fn() => update_post_meta( $t_pub, 'ysmcp03_146_raw', 'v1' ) );
			return ( is_array( $cap ) && false === $cap['site'] && in_array( $t_pub, $cap['ids'], true ) && in_array( $t_link_pub, $cap['urls'], true ) && 'page' === ( $last['scope'] ?? '' ) ) ? true : $t_json( [ $caches, $last, $cap ] );
		}
	);
	$t_try(
		'[1] 刪除欄位也算',
		static function () use ( $t_run, $t_pub, $t_json ) {
			[ , , , $cap ] = $t_run( static fn() => delete_post_meta( $t_pub, 'ysmcp03_146_raw' ) );
			return is_array( $cap ) && in_array( $t_pub, $cap['ids'], true ) ? true : $t_json( $cap );
		}
	);
	$t_try(
		'[1] 編輯鎖、_ys_mcp_ 開頭、_wp_old_slug 不算（沒有清）',
		static function () use ( $t_run, $t_pub, $t_json ) {
			[ , $caches, $last, $cap ] = $t_run(
				static function () use ( $t_pub ) {
					update_post_meta( $t_pub, '_edit_lock', time() . ':1' );
					update_post_meta( $t_pub, '_ys_mcp_146_note', 'x' );
					add_post_meta( $t_pub, '_wp_old_slug', 'ysmcp03-146-old' );
					delete_post_meta( $t_pub, '_ys_mcp_146_note' );
					delete_post_meta( $t_pub, '_wp_old_slug', 'ysmcp03-146-old' );
					return true;
				}
			);
			return [] === $caches && [] === $last && null === $cap ? true : $t_json( [ $caches, $last, $cap ] );
		}
	);
	$t_try(
		'[1] 草稿改欄位不清',
		static function () use ( $t_run, $t_draft, $t_json ) {
			[ , $caches, , $cap ] = $t_run( static fn() => update_post_meta( $t_draft, 'ysmcp03_146_raw', 'v' ) );
			return [] === $caches && null === $cap ? true : $t_json( [ $caches, $cap ] );
		}
	);
	$t_try(
		'[1] 工具回錯誤：欄位已經改了照樣清那一頁（1.4.7），什麼都沒改到不清',
		static function () use ( $t_run, $t_pub, $t_json ) {
			[ , , , $cap ]         = $t_run( static fn() => update_post_meta( $t_pub, 'ysmcp03_146_raw', 'v2' ), true );
			[ , $caches, , $cap2 ] = $t_run( static fn() => true, true );
			return is_array( $cap ) && false === $cap['site'] && [ $t_pub ] === $cap['ids'] && [] === $caches && null === $cap2 ? true : $t_json( [ $cap, $caches, $cap2 ] );
		}
	);
	$t_try(
		'[1] 記錄結束後改欄位不會記進下一次',
		static function () use ( $t_run, $t_pub, $t_json ) {
			update_post_meta( $t_pub, 'ysmcp03_146_raw', 'outside' );
			[ , $caches, , $cap ] = $t_run( static fn() => true );
			return [] === $caches && null === $cap ? true : $t_json( [ $caches, $cap ] );
		}
	);

	/* ───── 2 真的工具 ───── */
	$t_try(
		'[2] post-meta-update：清那一篇',
		static function () use ( $t_run, $t_pub, $t_link_pub, $t_json ) {
			[ $out, , , $cap ] = $t_run( static fn() => YSPostMetaTools::update_meta( [ 'post_id' => $t_pub, 'meta' => [ 'ysmcp03_146_note' => 'ysmcp03 146 註記' ] ] ) );
			return ! is_wp_error( $out ) && is_array( $cap ) && in_array( $t_link_pub, $cap['urls'], true ) && 'ysmcp03 146 註記' === get_post_meta( $t_pub, 'ysmcp03_146_note', true ) ? true : $t_json( [ is_wp_error( $out ) ? $out->get_error_message() : $out, $cap ] );
		}
	);
	$t_try(
		'[2] post-featured-image-set 設定與移除：清那一篇',
		static function () use ( $t_run, $t_pub, $t_att, $t_link_pub, $t_json ) {
			[ $out, , , $cap ] = $t_run( static fn() => YSPostLifecycleTools::set_featured( [ 'post_id' => $t_pub, 'media_id' => $t_att ] ) );
			$ok1               = ! is_wp_error( $out ) && is_array( $cap ) && in_array( $t_link_pub, $cap['urls'], true ) && $t_att === (int) get_post_thumbnail_id( $t_pub );
			[ $out2, , , $cap2 ] = $t_run( static fn() => YSPostLifecycleTools::set_featured( [ 'post_id' => $t_pub, 'media_id' => 0 ] ) );
			$ok2                 = ! is_wp_error( $out2 ) && is_array( $cap2 ) && in_array( $t_link_pub, $cap2['urls'], true ) && 0 === (int) get_post_thumbnail_id( $t_pub );
			return $ok1 && $ok2 ? true : $t_json( [ is_wp_error( $out ) ? $out->get_error_message() : $out, $cap, is_wp_error( $out2 ) ? $out2->get_error_message() : $out2, $cap2 ] );
		}
	);
	$t_try(
		'[2] media-update 只改替代文字：清附件所屬的文章與用它當精選圖片的文章',
		static function () use ( $t_run, $t_att, $t_pub, $t_pub2, $t_link_pub, $t_link_pub2, $t_json ) {
			[ $out, , , $cap ] = $t_run( static fn() => YSMediaWriteTools::update( [ 'media_id' => $t_att, 'alt' => 'ysmcp03 146 替代文字' ] ) );
			return ! is_wp_error( $out ) && is_array( $cap ) && in_array( $t_pub, $cap['ids'], true ) && in_array( $t_pub2, $cap['ids'], true )
				&& in_array( $t_link_pub, $cap['urls'], true ) && in_array( $t_link_pub2, $cap['urls'], true ) ? true : $t_json( [ is_wp_error( $out ) ? $out->get_error_message() : $out, $cap ] );
		}
	);
	$t_try(
		'[2] media-update 改標題（attachment_updated）也清所屬的文章',
		static function () use ( $t_run, $t_att, $t_pub, $t_tag, $t_json ) {
			[ $out, , , $cap ] = $t_run( static fn() => YSMediaWriteTools::update( [ 'media_id' => $t_att, 'title' => $t_tag . ' 圖 2' ] ) );
			return ! is_wp_error( $out ) && is_array( $cap ) && in_array( $t_pub, $cap['ids'], true ) ? true : $t_json( [ is_wp_error( $out ) ? $out->get_error_message() : $out, $cap ] );
		}
	);

	/* ───── 3 共用版面 ───── */
	$t_nav = 0;
	$t_try(
		'[3] navigation-create＝整站，原因寫共用版面',
		static function () use ( $t_run, $t_tag, &$t_nav, &$t_posts, $t_json ) {
			[ $out, , $last, $cap ] = $t_run( static fn() => YSNavigationTools::create( [ 'title' => $t_tag . ' nav' ] ) );
			$t_nav                  = is_array( $out ) ? (int) ( $out['id'] ?? $out['navigation_id'] ?? 0 ) : 0;
			if ( $t_nav <= 0 ) {
				$found = get_posts( [ 'post_type' => 'wp_navigation', 'post_status' => 'any', 'title' => $t_tag . ' nav', 'fields' => 'ids', 'numberposts' => 1 ] );
				$t_nav = (int) ( $found[0] ?? 0 );
			}
			if ( $t_nav > 0 ) {
				$t_posts[] = $t_nav;
			}
			return ! is_wp_error( $out ) && $t_nav > 0 && is_array( $cap ) && true === $cap['site'] && 'site' === ( $last['scope'] ?? '' ) && false !== strpos( (string) ( $last['reason'] ?? '' ), '共用版面' ) ? true : $t_json( [ is_wp_error( $out ) ? $out->get_error_message() : $out, $last, $cap ] );
		}
	);
	$t_try(
		'[3] report() 收到導覽的 ID＝整站',
		static function () use ( &$t_nav, $t_json ) {
			$r = YSCachePurger::report( [ $t_nav ], false );
			return 'site' === $r['scope'] && false !== strpos( $r['reason'], 'wp_navigation' ) ? true : $t_json( $r );
		}
	);
	$t_try(
		'[3] 新增同步樣式（wp_block）＝整站',
		static function () use ( $t_run, $t_tag, &$t_posts, $t_json ) {
			[ $id, , , $cap ] = $t_run( static fn() => wp_insert_post( [ 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => $t_tag . ' block', 'post_content' => '<!-- wp:paragraph --><p>ysmcp03</p><!-- /wp:paragraph -->' ], true ) );
			if ( is_int( $id ) && $id > 0 ) {
				$t_posts[] = $id;
			}
			return is_int( $id ) && $id > 0 && is_array( $cap ) && true === $cap['site'] ? true : $t_json( [ $id, $cap ] );
		}
	);
	$t_try(
		'[3] 刪除導覽＝整站（刪除後查不到類型，刪之前就記）',
		static function () use ( $t_run, &$t_nav, $t_json ) {
			[ $out, , , $cap ] = $t_run( static fn() => wp_delete_post( $t_nav, true ) );
			return $out instanceof \WP_Post && is_array( $cap ) && true === $cap['site'] && null === get_post( $t_nav ) ? true : $t_json( [ $out, $cap ] );
		}
	);
	$t_lay = $t_new( [ 'post_type' => 'ysmcp03_146_lay', 'post_name' => $t_tag . '-lay' ] );
	$t_try(
		'[3] 不公開的一般自訂類型改欄位不清',
		static function () use ( $t_run, $t_lay, $t_json ) {
			[ , $caches, , $cap ] = $t_run( static fn() => update_post_meta( $t_lay, 'ysmcp03_146_raw', 'v' ) );
			return [] === $caches && null === $cap ? true : $t_json( [ $caches, $cap ] );
		}
	);
	$t_try(
		'[3] ys_mcp_global_post_types 加進去的類型＝整站',
		static function () use ( $t_run, $t_lay, $t_json ) {
			$add = static fn( array $types ): array => array_merge( $types, [ 'ysmcp03_146_lay' ] );
			add_filter( 'ys_mcp_global_post_types', $add );
			try {
				[ , , , $cap ] = $t_run( static fn() => update_post_meta( $t_lay, 'ysmcp03_146_raw', 'v2' ) );
			} finally {
				remove_filter( 'ys_mcp_global_post_types', $add );
			}
			return is_array( $cap ) && true === $cap['site'] ? true : $t_json( $cap );
		}
	);

	/* ───── 4 相關頁面 ───── */
	$t_try(
		'[4] 一般文章加作者與年／月／日彙整',
		static function () use ( $t_pub, $t_own, $t_json ) {
			$post = get_post( $t_pub );
			$rel  = array_map( $t_own, YSCachePurger::related_urls( $t_pub ) );
			$time = strtotime( (string) $post->post_date );
			$y    = (int) gmdate( 'Y', $time );
			$m    = (int) gmdate( 'm', $time );
			$want = array_filter( array_map( $t_own, [ get_author_posts_url( (int) $post->post_author ), get_year_link( $y ), get_month_link( $y, $m ), get_day_link( $y, $m, (int) gmdate( 'd', $time ) ) ] ) );
			if ( count( $want ) < 4 ) {
				return '這個站沒開固定網址，作者與日期彙整帶 ?，own_url 不收：' . $t_json( $want );
			}
			return [] === array_diff( $want, $rel ) ? true : $t_json( [ 'want' => $want, 'got' => $rel ] );
		}
	);
	$t_try(
		'[4] 靜態首頁的網站加文章頁（page_for_posts）；沒有設定時不加',
		static function () use ( $t_pub, $t_blog, $t_own, $t_json ) {
			$blog   = $t_own( (string) get_permalink( $t_blog ) );
			$before = in_array( $blog, array_map( $t_own, YSCachePurger::related_urls( $t_pub ) ), true );
			$front  = static fn() => 'page';
			$posts  = static fn() => $t_blog;
			add_filter( 'pre_option_show_on_front', $front );
			add_filter( 'pre_option_page_for_posts', $posts );
			try {
				$after = in_array( $blog, array_map( $t_own, YSCachePurger::related_urls( $t_pub ) ), true );
			} finally {
				remove_filter( 'pre_option_show_on_front', $front );
				remove_filter( 'pre_option_page_for_posts', $posts );
			}
			$was_page = 'page' === get_option( 'show_on_front' ) && $t_blog === (int) get_option( 'page_for_posts' );
			return ( $was_page || ! $before ) && $after ? true : $t_json( [ 'before' => $before, 'after' => $after, 'blog' => $blog ] );
		}
	);
	$t_try(
		'[4] 頁面不加作者與日期彙整',
		static function () use ( $t_page, $t_own, $t_json ) {
			$post = get_post( $t_page );
			$rel  = array_map( $t_own, YSCachePurger::related_urls( $t_page ) );
			$bad  = array_filter( array_map( $t_own, [ get_author_posts_url( (int) $post->post_author ), get_year_link( (int) gmdate( 'Y', strtotime( (string) $post->post_date ) ) ) ] ) );
			return [] === array_intersect( $bad, $rel ) ? true : $t_json( $rel );
		}
	);
	if ( function_exists( 'wc_get_page_id' ) && (int) wc_get_page_id( 'shop' ) > 0 && post_type_exists( 'product' ) ) {
		$t_prod = $t_new( [ 'post_type' => 'product', 'post_name' => $t_tag . '-prod' ] );
		$t_try(
			'[4] 商品加商店頁',
			static function () use ( $t_prod, $t_own, $t_json ) {
				$shop = $t_own( (string) get_permalink( (int) wc_get_page_id( 'shop' ) ) );
				$rel  = array_map( $t_own, YSCachePurger::related_urls( $t_prod ) );
				return in_array( $shop, $rel, true ) ? true : $t_json( [ $shop, $rel ] );
			}
		);
	} else {
		$t_skipped( '[4] 商品加商店頁', '站上沒有 WooCommerce 或沒有商店頁' );
	}

	/* ───── 5 fields-update 的 commit ───── */
	$t_try(
		'[5] 分類欄位＝整站',
		static function () use ( $t_run, $t_cat, $t_json ) {
			$p                 = YSFieldRegistry::prepare( 'term', 'category', $t_cat, [ 'ysmcp03_146_tmeta' => 'ysmcp03 146 分類' ] );
			[ $out, , , $cap ] = $t_run( static fn() => YSFieldRegistry::commit( 'term', 'category', $t_cat, $p ) );
			return true === $out && is_array( $cap ) && true === $cap['site'] && 'ysmcp03 146 分類' === get_term_meta( $t_cat, 'ysmcp03_146_tmeta', true ) ? true : $t_json( [ $p['errors'] ?? null, $out, $cap ] );
		}
	);
	$t_try(
		'[5] 使用者欄位＝整站',
		static function () use ( $t_run, $t_admin, $t_json ) {
			$p                 = YSFieldRegistry::prepare( 'user', '', $t_admin, [ 'ysmcp03_146_umeta' => 'ysmcp03 146 使用者' ] );
			[ $out, , , $cap ] = $t_run( static fn() => YSFieldRegistry::commit( 'user', '', $t_admin, $p ) );
			return true === $out && is_array( $cap ) && true === $cap['site'] ? true : $t_json( [ $p['errors'] ?? null, $out, $cap ] );
		}
	);
	$t_try(
		'[5] 文章欄位＝單頁',
		static function () use ( $t_run, $t_pub, $t_link_pub, $t_json ) {
			$p                 = YSFieldRegistry::prepare( 'post', 'post', $t_pub, [ 'ysmcp03_146_note' => 'ysmcp03 146 欄位' ] );
			[ $out, , , $cap ] = $t_run( static fn() => YSFieldRegistry::commit( 'post', 'post', $t_pub, $p ) );
			return true === $out && is_array( $cap ) && false === $cap['site'] && in_array( $t_link_pub, $cap['urls'], true ) ? true : $t_json( [ $p['errors'] ?? null, $out, $cap ] );
		}
	);

	/* ───── 6 WooCommerce 庫存 hook ───── */
	$t_try(
		'[6] woocommerce_product_set_stock（給商品物件）與 *_set_stock_status（給 ID）記到那個商品',
		static function () use ( $t_run, $t_pub, $t_pub2, $t_json ) {
			$obj               = new class( $t_pub ) {
				private int $id;
				public function __construct( int $id ) {
					$this->id = $id;
				}
				public function get_id(): int {
					return $this->id;
				}
			};
			[ , , , $cap ]     = $t_run(
				static function () use ( $obj, $t_pub2 ) {
					do_action( 'woocommerce_product_set_stock', $obj ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					do_action( 'woocommerce_product_set_stock_status', $t_pub2, 'instock', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
					return true;
				}
			);
			return is_array( $cap ) && in_array( $t_pub, $cap['ids'], true ) && in_array( $t_pub2, $cap['ids'], true ) ? true : $t_json( $cap );
		}
	);

	/* ───── 7 其他快取外掛（測試替身） ───── */
	$have = [
		'FlyingPress'      => class_exists( '\FlyingPress\Purge' ),
		'Cache Enabler'    => class_exists( 'Cache_Enabler' ),
		'WP Fastest Cache' => function_exists( 'wpfc_clear_all_cache' ),
		'Breeze'           => class_exists( 'Breeze_PurgeCache' ),
		'Nginx Helper'     => isset( $GLOBALS['nginx_purger'] ),
	];
	if ( in_array( true, $have, true ) ) {
		$t_skipped( '[7] 其他快取外掛', '站上已經裝了：' . implode( '、', array_keys( array_filter( $have ) ) ) . '，不換測試替身' );
	} else {
		$GLOBALS['ysmcp03_146_calls'] = [];
		// phpcs:disable Squiz.PHP.Eval.Discouraged -- 只在這個測試行程裡定義的替身
		eval( 'namespace FlyingPress; class Purge { public static function purge_urls( $u ) { $GLOBALS["ysmcp03_146_calls"][] = [ "fp_urls", array_values( (array) $u ) ]; } public static function purge_pages() { $GLOBALS["ysmcp03_146_calls"][] = [ "fp_pages" ]; } }' );
		eval( 'class Cache_Enabler {} class Breeze_PurgeCache {}' );
		eval( 'function wpfc_clear_all_cache( $m = false ) { $GLOBALS["ysmcp03_146_calls"][] = [ "wpfc_all" ]; } function wpfc_clear_cache_by_url( $u = false ) { $GLOBALS["ysmcp03_146_calls"][] = [ "wpfc_url", $u ]; } function wpfc_clear_post_cache_by_id( $id = false ) { $GLOBALS["ysmcp03_146_calls"][] = [ "wpfc_post", (int) $id ]; }' );
		// phpcs:enable
		$rec = static function ( string $name ) {
			return static function ( $arg = null ) use ( $name ): void {
				$GLOBALS['ysmcp03_146_calls'][] = [ $name, $arg ];
			};
		};
		add_action( 'cache_enabler_clear_site_cache', $rec( 'ce_site' ) );
		add_action( 'cache_enabler_clear_page_cache_by_url', $rec( 'ce_url' ) );
		add_action( 'cache_enabler_clear_page_cache_by_post', $rec( 'ce_post' ) );
		add_action( 'breeze_clear_all_cache', $rec( 'br_all' ) );
		add_action( 'purge_post_cache', $rec( 'br_post' ) );
		$GLOBALS['nginx_purger']       = new class() {
			public function purge_all(): void {
				$GLOBALS['ysmcp03_146_calls'][] = [ 'ng_all' ];
			}
			public function purge_url( $url, $feed = true ): void {
				unset( $feed );
				$GLOBALS['ysmcp03_146_calls'][] = [ 'ng_url', $url ];
			}
		};
		$GLOBALS['nginx_helper_admin'] = (object) [ 'options' => [ 'enable_purge' => 1 ] ];
		$t_names = static fn(): array => array_map( static fn( array $c ): string => $c[0], $GLOBALS['ysmcp03_146_calls'] );

		$t_try(
			'[7] 整站：五個外掛各叫整站函式一次，結果都是 ok',
			static function () use ( $t_names, $t_json ) {
				$GLOBALS['ysmcp03_146_calls'] = [];
				$r                            = YSCachePurger::manual( 'site', [], [] );
				$names                        = $t_names();
				sort( $names );
				$want = [ 'br_all', 'ce_site', 'fp_pages', 'ng_all', 'wpfc_all' ];
				$got  = array_column( array_filter( $r['results'], static fn( array $x ): bool => in_array( $x['cache'], [ 'FlyingPress', 'Cache Enabler', 'WP Fastest Cache', 'Breeze', 'Nginx Helper' ], true ) && 'ok' === $x['status'] ), 'cache' );
				return $want === $names && 5 === count( $got ) && in_array( 'FlyingPress（整站）', $r['caches'], true ) ? true : $t_json( [ $names, $r ] );
			}
		);
		$t_try(
			'[7] 單頁（有網址有文章）：FlyingPress、Cache Enabler、WP Fastest Cache、Nginx Helper 照網址清，Breeze 照文章清',
			static function () use ( $t_names, $t_pub, $t_link_pub, $t_json ) {
				$GLOBALS['ysmcp03_146_calls'] = [];
				$urls                         = [ $t_link_pub, home_url( '/' ) ];
				YSCachePurger::manual( 'page', $urls, [ $t_pub ] );
				$c   = $GLOBALS['ysmcp03_146_calls'];
				$fp  = array_values( array_filter( $c, static fn( array $x ): bool => 'fp_urls' === $x[0] ) );
				$cnt = array_count_values( $t_names() );
				return 1 === count( $fp ) && $urls === $fp[0][1] && 2 === ( $cnt['ce_url'] ?? 0 ) && ! isset( $cnt['ce_post'] ) && 2 === ( $cnt['wpfc_url'] ?? 0 ) && ! isset( $cnt['wpfc_post'] )
					&& 1 === ( $cnt['br_post'] ?? 0 ) && 2 === ( $cnt['ng_url'] ?? 0 ) && ! isset( $cnt['fp_pages'] ) && ! isset( $cnt['ng_all'] ) ? true : $t_json( $c );
			}
		);
		$t_try(
			'[7] 單頁只有網址沒有文章：Breeze 不叫',
			static function () use ( $t_names, $t_json ) {
				$GLOBALS['ysmcp03_146_calls'] = [];
				$r                            = YSCachePurger::manual( 'page', [ home_url( '/' ) ], [] );
				return ! in_array( 'br_post', $t_names(), true ) && ! in_array( 'Breeze', array_column( $r['results'], 'cache' ), true ) ? true : $t_json( [ $t_names(), $r ] );
			}
		);
		$t_try(
			'[7] 逐頁沒有網址只有文章（草稿）：FlyingPress、Nginx Helper 不叫，Cache Enabler、WP Fastest Cache 照文章清',
			static function () use ( $t_names, $t_draft, $t_json ) {
				$GLOBALS['ysmcp03_146_calls'] = [];
				YSCachePurger::manual( 'page', [], [ $t_draft ] );
				$cnt = array_count_values( $t_names() );
				return ! isset( $cnt['fp_urls'] ) && ! isset( $cnt['ng_url'] ) && 1 === ( $cnt['ce_post'] ?? 0 ) && 1 === ( $cnt['wpfc_post'] ?? 0 ) ? true : $t_json( $GLOBALS['ysmcp03_146_calls'] );
			}
		);
		$t_try(
			'[7] 寫入後自動清也叫得到 FlyingPress（只改欄位）',
			static function () use ( $t_run, $t_pub, $t_link_pub, $t_json ) {
				$GLOBALS['ysmcp03_146_calls'] = [];
				[ , $caches ]                 = $t_run( static fn() => update_post_meta( $t_pub, 'ysmcp03_146_raw', 'fp' ) );
				$fp                           = array_values( array_filter( $GLOBALS['ysmcp03_146_calls'], static fn( array $x ): bool => 'fp_urls' === $x[0] ) );
				return 1 === count( $fp ) && in_array( $t_link_pub, $fp[0][1], true ) && in_array( 'FlyingPress（單頁）', $caches, true ) ? true : $t_json( [ $caches, $GLOBALS['ysmcp03_146_calls'] ] );
			}
		);
		$t_try(
			'[7] Nginx Helper 沒開清除：不叫、記 skipped、不算進已清的快取',
			static function () use ( $t_names, $t_json ) {
				$GLOBALS['nginx_helper_admin'] = (object) [ 'options' => [ 'enable_purge' => 0 ] ];
				$GLOBALS['ysmcp03_146_calls']  = [];
				try {
					$r = YSCachePurger::manual( 'site', [], [] );
				} finally {
					$GLOBALS['nginx_helper_admin'] = (object) [ 'options' => [ 'enable_purge' => 1 ] ];
				}
				$row = array_values( array_filter( $r['results'], static fn( array $x ): bool => 'Nginx Helper' === $x['cache'] ) );
				return ! in_array( 'ng_all', $t_names(), true ) && 1 === count( $row ) && 'skipped' === $row[0]['status'] && ! in_array( 'Nginx Helper（整站）', $r['caches'], true ) ? true : $t_json( $r );
			}
		);
		$t_try(
			'[7] cache-purge 只有 skipped 的結果時說「沒有清任何東西」',
			static function () use ( $t_read ) {
				// DEV 有 YS CACHE，結果一定有 ok 的那一層，組不出只有 skipped 的情況：核對訊息分支在。
				$src = $t_read( 'src/Tools/Core/YSSiteTools.php' );
				return false !== strpos( $src, "if ( [] === \$report['caches'] ) {" ) && false !== strpos( $src, "'沒有清任何東西：'" ) ? true : '找不到只有 skipped 時的訊息分支';
			}
		);
		$t_try(
			'[7] cache-purge 工具整站：回報 FlyingPress 等新外掛',
			static function () use ( $t_json ) {
				$GLOBALS['ysmcp03_146_calls'] = [];
				$r                            = YSSiteTools::purge_cache( [ 'scope' => 'site' ] );
				return is_array( $r ) && in_array( 'FlyingPress（整站）', (array) ( $r['cleared'] ?? [] ), true ) && in_array( 'Breeze（整站）', (array) ( $r['cleared'] ?? [] ), true ) ? true : $t_json( $r );
			}
		);
	}

	/* ───── V 版本與文件 ───── */
	$t_check( '[V] 版本 1.4.6 以上', version_compare( YS_MCP_VERSION, '1.4.6', '>=' ), YS_MCP_VERSION );
	$t_check( '[V] CHANGELOG 有 1.4.6', false !== strpos( $t_read( 'CHANGELOG.md' ), '## 1.4.6' ) );
	$t_check( '[V] README 寫到 FlyingPress 與 ys_mcp_global_post_types', false !== strpos( $t_read( 'README.md' ), 'FlyingPress' ) && false !== strpos( $t_read( 'README.md' ), 'ys_mcp_global_post_types' ) );
	$pack = $t_read( 'src/Tools/Core/YSCorePack.php' );
	$site = $t_read( 'src/Tools/Core/YSSiteTools.php' );
	$t_check( '[V] cache-purge、cache-flush 的說明與「沒有偵測到」都列出新外掛', 2 <= substr_count( $pack, 'FlyingPress' ) && false !== strpos( $site, 'SiteGround Optimizer、FlyingPress、Cache Enabler、WP Fastest Cache、Breeze、Nginx Helper' ) );
} catch ( \Throwable $e ) {
	$t_check( '例外：' . get_class( $e ) . '：' . $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine(), false );
} finally {
	foreach ( array_reverse( $t_posts ) as $id ) {
		$p = get_post( $id );
		if ( $p instanceof \WP_Post && 0 === strpos( (string) $p->post_title, $t_tag ) ) {
			if ( 'attachment' === $p->post_type ) {
				wp_delete_attachment( $id, true );
			} else {
				wp_delete_post( $id, true );
			}
		}
	}
	foreach ( $t_terms as $tid ) {
		$term = get_term( $tid, 'category' );
		if ( $term instanceof \WP_Term && 0 === strpos( (string) $term->slug, $t_tag ) ) {
			wp_delete_term( $tid, 'category' );
		}
	}
	delete_user_meta( $t_admin, 'ysmcp03_146_umeta' );
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$t_check( '[清] 自建的文章、附件、導覽都刪了', 0 === $left, (string) $left );
}

echo "\n{$t_pass} PASS / {$t_fail} FAIL / {$t_skip} SKIP\n";
exit( $t_fail > 0 ? 1 : 0 );
