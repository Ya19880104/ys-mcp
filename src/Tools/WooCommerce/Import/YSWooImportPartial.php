<?php
/**
 * 商品匯入：寫到一半的商品標記與清理（審查 4）。
 *
 * 寫一列時（YSWooImportWriter），新建的商品與變體在第一次存檔前就帶 meta _ys_mcp_import_partial＝這一列的標記
 *（背景工作「job:<工作>:<行號>」、同步匯入「sync:<輸入雜湊>:<列索引>」），整列寫成功才拿掉；失敗時整列退回會刪掉它們。
 * 程序在寫到一半時被砍掉（逾時、記憶體不足），標記就留在商品上：下次匯入執行前（同步匯入開始、背景工作每段開始、每日清理）
 * clean() 把它們刪掉。
 * 寫的時候拿著資料庫具名鎖 part_<標記雜湊>（程序結束連線一斷鎖就放掉）：clean() 只刪鎖沒人拿的；
 * 刪之前自己先拿鎖、再直接查一次標記還在（寫完的那一方先拿掉標記才放鎖），不會刪到剛寫完或正在寫的商品。
 * 規劃（YSWooImportPlanner）比對時把帶標記的商品當成不存在（SKU 重複檢查也一樣），預覽不會把半成品當成要更新的商品。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Import\YSImportImageJob;
use YangSheep\MCP\Import\YSImportLock;

defined( 'ABSPATH' ) || exit;

final class YSWooImportPartial {

	/** 標記的 meta key（解除安裝時一律清：YSImportUninstall::RUNTIME_META）。 */
	public const META = '_ys_mcp_import_partial';

	/** 一次最多清幾個物件。 */
	private const MAX_CLEAN = 200;

	/** 寫的時候等鎖最多幾秒。 */
	private const LOCK_WAIT = 5.0;

	/**
	 * 背景工作一列的標記。
	 *
	 * @param string $job_id 工作 id。
	 * @param int    $line   檔案行號。
	 */
	public static function job_tag( string $job_id, int $line ): string {
		return 'job:' . $job_id . ':' . $line;
	}

	/**
	 * 同步匯入一列的標記。
	 *
	 * @param string $input_hash 輸入的雜湊。
	 * @param int    $index      列索引。
	 */
	public static function sync_tag( string $input_hash, int $index ): string {
		return 'sync:' . substr( $input_hash, 0, 16 ) . ':' . $index;
	}

	/**
	 * 寫這一列前拿鎖。
	 *
	 * @param string $tag 標記。
	 * @return string 鎖的代號；拿不到回空字串。
	 */
	public static function begin( string $tag ): string {
		return YSImportLock::wait( self::lock_name( $tag ), 0, self::LOCK_WAIT );
	}

	/**
	 * 寫完（不論成敗）放鎖。
	 *
	 * @param string $tag   標記。
	 * @param string $token begin() 的代號。
	 */
	public static function end( string $tag, string $token ): void {
		YSImportLock::release( self::lock_name( $tag ), $token );
	}

	/**
	 * 物件有沒有帶標記（直接查資料表，不看快取）。
	 *
	 * @param int $id 商品或變體。
	 */
	public static function marked( int $id ): bool {
		return '' !== self::tag_of( $id );
	}

	/**
	 * 物件帶的標記（直接查資料表）；沒有回空字串。
	 *
	 * @param int $id 商品或變體。
	 */
	public static function tag_of( int $id ): string {
		global $wpdb;
		if ( $id <= 0 ) {
			return '';
		}
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1", $id, self::META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 寫成功：拿掉標記。
	 *
	 * @param int[] $ids 商品與這一列新建的變體。
	 */
	public static function unmark( array $ids ): void {
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id > 0 ) {
				delete_post_meta( $id, self::META );
				// WooCommerce 物件的 meta 另有快取（object_<id> 群組），一起作廢。
				if ( class_exists( '\WC_Cache_Helper' ) ) {
					\WC_Cache_Helper::invalidate_cache_group( 'object_' . $id );
				}
			}
		}
	}

	/**
	 * 清掉中斷留下的半成品：帶標記、而且標記的鎖沒人拿的商品與變體。
	 *
	 * @param string $only 只清這個標記（空字串＝全部）。
	 * @return int 刪掉幾個物件。
	 */
	public static function clean( string $only = '' ): int {
		global $wpdb;
		$sql  = "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s";
		$args = [ self::META ];
		if ( '' !== $only ) {
			$sql   .= ' AND meta_value = %s';
			$args[] = $only;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY meta_id LIMIT %d', array_merge( $args, [ self::MAX_CLEAN ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$by   = [];
		foreach ( (array) $rows as $r ) {
			$by[ (string) $r['meta_value'] ][] = (int) $r['post_id'];
		}
		$deleted = 0;
		foreach ( $by as $tag => $ids ) {
			$token = YSImportLock::acquire( self::lock_name( (string) $tag ) );
			if ( '' === $token ) {
				continue; // 正在寫。
			}
			try {
				foreach ( $ids as $id ) {
					// 拿到鎖之後再查一次：寫完的那一方先拿掉標記才放鎖。
					if ( self::tag_of( $id ) !== (string) $tag ) {
						continue;
					}
					$deleted += self::delete_object( $id );
				}
			} finally {
				YSImportLock::release( self::lock_name( (string) $tag ), $token );
			}
			YSImportImageJob::log( '清掉匯入中斷留下的半成品（' . $tag . '）：#' . implode( '、#', $ids ) );
		}
		return $deleted;
	}

	/**
	 * 刪一個半成品（商品連同變體；變體刪完同步父商品的價格）。
	 *
	 * @param int $id 商品或變體。
	 * @return int 刪掉幾個。
	 */
	private static function delete_object( int $id ): int {
		$type = get_post_type( $id );
		if ( 'product_variation' === $type ) {
			$parent = (int) wp_get_post_parent_id( $id );
			wp_delete_post( $id, true );
			if ( $parent > 0 && 'product' === get_post_type( $parent ) && ! self::marked( $parent ) ) {
				\WC_Product_Variable::sync( $parent );
				YSImportImageJob::flush( $parent );
			}
			return 1;
		}
		if ( 'product' !== $type ) {
			delete_post_meta( $id, self::META );
			return 0;
		}
		$n = 0;
		foreach ( get_children( [ 'post_parent' => $id, 'post_type' => 'product_variation', 'fields' => 'ids', 'post_status' => 'any' ] ) as $cid ) {
			wp_delete_post( (int) $cid, true );
			++$n;
		}
		$product = wc_get_product( $id );
		if ( $product instanceof \WC_Product ) {
			$product->delete( true );
		}
		if ( null !== get_post( $id ) ) {
			wp_delete_post( $id, true );
		}
		return $n + 1;
	}

	/**
	 * 標記的鎖名。
	 *
	 * @param string $tag 標記。
	 */
	private static function lock_name( string $tag ): string {
		return 'part_' . md5( $tag );
	}
}
