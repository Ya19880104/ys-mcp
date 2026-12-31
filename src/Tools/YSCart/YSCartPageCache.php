<?php
/**
 * YS CART 工具寫入後要清哪些頁面（1.4.7）
 *
 * YS CART 的商品、優惠、分類與設定存在它自己的資料表，不是 WordPress 文章；大多又是經後台表單在另一個程序裡寫入
 * （YSCartAdminSession），YSCachePurger 的 hook 看不到。所以各工具寫成功後在這裡標記，工具結束時由 YSCachePurger::end() 一次清：
 * - 上架的商品改了內容、價格、規格、上下架：首頁、商店頁、分類頁都看得到，清整站。
 * - 庫存在有貨與賣完之間切換：列表上的「已售完」跟著變，清整站；其他庫存變化與這件商品的頁籤只清商品自己的頁。
 *   訂單丟垃圾桶當場補回的庫存也算，見 with_order_stock()。
 * - 隱藏的商品不在列表上、有連結的人才看得到：只清商品自己的頁。草稿、私人、垃圾桶裡的沒有人看得到，不清。
 * - 商品已經存了一部分才失敗：工具在回錯誤之前先標記，YSCachePurger::end() 照樣清。
 * - 送出了、但沒有拿到結果（結果待確認）：照工具改的東西清，見 unsure()（1.4.8）。
 * - 設定、優惠活動、分類、品牌、物流、全站頁籤：清整站。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Tools\YSCachePurger;

defined( 'ABSPATH' ) || exit;

final class YSCartPageCache {

	/** YS CART 公開商品目錄的版本：在同一個程序裡改商品時 YS CART 會跟著換（草稿也換）。要清哪些頁由這裡決定，不看它。 */
	private const CATALOG_OPTION = 'ys_ec_product_sitemap_generation';

	/**
	 * 商品改了（內容、價格、規格、上下架、丟垃圾桶）：上架的清整站，隱藏的清它自己的頁，其他狀態不清。
	 *
	 * @param int         $id  商品 ID。
	 * @param object|null $was 改之前的商品列（下架、丟垃圾桶、改網址代稱要給：之前的網址也要清；沒給就只看現在的）。
	 */
	public static function product( int $id, ?object $was = null ): void {
		YSCachePurger::settle_option( self::CATALOG_OPTION );
		$seen = [];
		foreach ( array_filter( [ $was, YSCartProductTools::fresh_product( $id ) ] ) as $row ) {
			if ( self::is_visible( $row ) ) {
				$seen[ (string) $row->status ][] = $row;
			}
		}
		if ( isset( $seen['publish'] ) ) {
			self::site( __( '商品|清快取', 'ys-mcp' ) );
			return;
		}
		foreach ( array_merge( [], ...array_values( $seen ) ) as $row ) {
			self::pages( $row );
		}
	}

	/**
	 * 庫存改了：有貨與賣完之間切換時跟改商品一樣（列表上的「已售完」也要變），其他只清商品自己的頁。
	 *
	 * @param int      $id     商品 ID。
	 * @param int|null $before 改之前還能賣幾件（YSCartProductTools::available()；null＝不管庫存）。
	 * @param int|null $after  改之後還能賣幾件。
	 */
	public static function stock( int $id, ?int $before, ?int $after ): void {
		$sells = static fn( ?int $n ): bool => null === $n || $n > 0;
		$sells( $before ) !== $sells( $after ) ? self::product( $id ) : self::product_page( $id );
	}

	/**
	 * 改訂單時 YS CART 可能當場補回庫存（還沒取消的訂單丟垃圾桶，會先取消再補），hook 看不到：
	 * 比對訂單裡每件商品改之前後還能賣幾件，有變的才清。明細看不出來、但商品目錄的版本換了，清整站。
	 * 改狀態成取消時，YS CART 把補庫存排進訂單的狀態事件佇列、由它每分鐘的排程補：那時這次寫入已經結束，這裡看不到。
	 *
	 * @param int      $order_id 訂單 ID。
	 * @param callable $write    改訂單。
	 * @return mixed 改訂單的結果。
	 */
	public static function with_order_stock( int $order_id, callable $write ) {
		$items   = self::order_items( $order_id );
		$left    = static fn(): array => array_map( static fn( array $i ): ?int => YSCartProductTools::available( $i[0], $i[1] ), $items );
		$before  = $left();
		$catalog = self::catalog_version();
		try {
			return $write();
		} finally {
			$moved = false;
			foreach ( $left() as $key => $now ) {
				if ( $now !== $before[ $key ] ) {
					$moved = true;
					self::stock( $items[ $key ][0], $before[ $key ], $now );
				}
			}
			if ( ! $moved && self::catalog_version() !== $catalog ) {
				self::site( '庫存' );
			}
		}
	}

	/**
	 * 訂單裡的商品與規格。
	 *
	 * @param int $order_id 訂單 ID。
	 * @return array<int, array{0: int, 1: int}> [商品 ID, 規格 ID（沒有是 0）]。
	 */
	private static function order_items( int $order_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 唯讀
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT product_id, COALESCE( variant_id, 0 ) AS variant_id FROM {$wpdb->prefix}ys_ec_order_items WHERE order_id = %d", $order_id ) );
		return array_map( static fn( object $r ): array => [ (int) $r->product_id, (int) $r->variant_id ], (array) $rows );
	}

	/** 商品目錄現在的版本：直接讀資料表，別的程序剛換的也看得到。 */
	private static function catalog_version(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::CATALOG_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- 唯讀
	}

	/**
	 * 只影響商品頁自己的變更（庫存、這件商品的頁籤）：清商品自己的頁；沒有人看得到的商品不清。
	 *
	 * @param int $id 商品 ID。
	 */
	public static function product_page( int $id ): void {
		YSCachePurger::settle_option( self::CATALOG_OPTION );
		$row = YSCartProductTools::fresh_product( $id );
		if ( $row && self::is_visible( $row ) ) {
			self::pages( $row );
		}
	}

	/**
	 * 清商品自己的頁；查不到網址才清整站。
	 *
	 * @param object $row 商品列。
	 */
	private static function pages( object $row ): void {
		$urls = self::product_urls( $row );
		if ( [] === $urls ) {
			self::site( __( '商品|清快取', 'ys-mcp' ) );
		}
		foreach ( $urls as $url ) {
			YSCachePurger::on_url( $url );
		}
	}

	/**
	 * 顯示這個商品的網址：YS CART 連過去的那個，加上友善網址 /<前綴>/<slug>/。
	 * slug 有中文時 YS CART 連到商店頁加 ?product=，但友善網址照樣打得開（例如從別的系統搬來的舊連結），兩個都要清。
	 *
	 * @param object $row 商品列。
	 * @return string[]
	 */
	public static function product_urls( object $row ): array {
		$urls    = [ self::product_url( $row ) ];
		$routing = '\YangSheep\Ecommerce\Bootstrap\YSShopRoutingBootstrap';
		$slug    = sanitize_title( (string) ( $row->slug ?? '' ) );
		if ( '' !== $slug && is_callable( [ $routing, 'route_base' ] ) ) {
			try {
				$urls[] = home_url( '/' . $routing::route_base() . '/' . $slug . '/' );
			} catch ( \Throwable $e ) {
				unset( $e ); // 讀不到前綴就只清 YS CART 給的網址。
			}
		}
		return array_values( array_unique( array_filter( $urls ) ) );
	}

	/**
	 * 這個商品有沒有人看得到：打得開商品頁的狀態（跟 YS CART 可以購買的狀態一樣：上架、隱藏）。
	 *
	 * @param object $row 商品列。
	 */
	public static function is_visible( object $row ): bool {
		$model = '\YangSheep\Ecommerce\Models\YSProduct';
		$open  = is_callable( [ $model, 'purchasable_statuses' ] ) ? (array) $model::purchasable_statuses() : [ 'publish', 'hidden' ];
		return in_array( (string) ( $row->status ?? '' ), $open, true );
	}

	/**
	 * YS CART 工具回「結果待確認」（送出了、沒有拿到結果）時，照這個工具改的東西標記要清哪些頁（1.4.8）：
	 * - 訂單、會員、發票：公開頁面上看不到，不清（當場補回的庫存由 with_order_stock() 標記）。
	 * - 新增、複製的商品是草稿，新增的優惠一律停用，還原、永久刪除的商品本來在垃圾桶：沒有人看得到，不清。
	 * - 改既有商品的內容、價格、庫存、規格：照 product()；頁籤只在商品自己的頁上。隱藏的商品改網址代稱：改之前的網址已經不知道了，照整站算。
	 *   改上下架、丟垃圾桶看不出原本是不是上架，照整站算。
	 * - 批次上架：每一列自己標記過了（YSCartImportRunner::run_row()），什麼都沒標記就是沒有人看得到的商品，不清。
	 * - 從檔案匯入、取消匯入工作（1.6.0）：這次呼叫只建立或停掉背景工作，沒有改商品，不清；背景寫每一件時自己標記。
	 *
	 * @param string $ability ability 名稱。
	 * @param mixed  $input   這次的輸入。
	 * @return bool 是不是處理好了；false＝不是這裡認得的（設定、優惠、分類、全站頁籤、別的工具），由呼叫端清整站。
	 */
	public static function unsure( string $ability, $input ): bool {
		if ( in_array( $ability, [ 'ys-mcp/yscart-products-import', 'ys-mcp/yscart-products-import-file', 'ys-mcp/yscart-import-job-cancel', 'ys-mcp/yscart-promotion-create' ], true ) ) {
			return true;
		}
		if ( 1 !== preg_match( '#^ys-mcp/yscart-(order|customer|invoice|product)-([a-z-]+)$#', $ability, $m ) ) {
			return false;
		}
		if ( 'product' !== $m[1] || in_array( $m[2], [ 'create', 'duplicate', 'restore', 'delete' ], true ) ) {
			return true;
		}
		$input = is_array( $input ) ? $input : [];
		$id    = (int) ( $input['product_id'] ?? 0 );
		$row   = in_array( $m[2], [ 'status-update', 'trash' ], true ) ? null : YSCartProductTools::fresh_product( $id );
		if ( ! $row ) {
			return false;
		}
		if ( 'tabs-update' === $m[2] ) {
			self::product_page( $id );
		} elseif ( self::is_visible( $row ) && ( isset( $input['slug'] ) || isset( $input['fields']['slug'] ) ) ) {
			self::site( __( '商品|清快取', 'ys-mcp' ) );
		} else {
			self::product( $id );
		}
		return true;
	}

	/**
	 * 每一頁都可能看得到的變更（設定、優惠活動、分類、品牌、物流、全站頁籤）：清整站。
	 *
	 * @param string $what 改了什麼（寫在稽核；目前的語言，可以帶「|」註記）。
	 */
	public static function site( string $what ): void {
		YSCachePurger::on_site_wide( 'YS CART ' . YSAdminUi::pick( $what ) );
	}

	/**
	 * 商品頁的網址（YS CART 的頁面設定算出來的）；算不出來回空字串。
	 *
	 * @param object $row 商品列。
	 */
	public static function product_url( object $row ): string {
		$resolver = '\YangSheep\Ecommerce\Services\Setup\YSPageResolver';
		try {
			return class_exists( $resolver ) && method_exists( $resolver, 'product_url' ) ? (string) $resolver::product_url( (string) ( $row->slug ?? '' ) ) : '';
		} catch ( \Throwable $e ) {
			unset( $e );
			return '';
		}
	}
}
