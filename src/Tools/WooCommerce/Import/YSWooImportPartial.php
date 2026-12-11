<?php
/**
 * 商品匯入：寫到一半的商品標記與清理（審查 4；發版前審查 W1）。
 *
 * 寫一列時（YSWooImportWriter），新建的商品與變體在第一次存檔就帶簽過的標記（stamp()：YSImportPartialMark，
 * 工作＋行號＋建立時間＋簽章，建立時間同時設成物件的 date_created），存檔之後在工作紀錄認領（claim()：這一列新建的物件與
 * 最後一次存檔的時間）；整列寫成功拿掉標記與認領（unmark()），失敗時整列退回（release()）。
 * 背景工作用自己的工作紀錄；同步匯入有要新建的物件時另建一筆 sync 工作紀錄（sync_job()），結束時沒有留下認領就刪掉（finish_sync()）。
 * 程序在寫到一半時被砍掉（逾時、記憶體不足），標記與認領就留著：下次匯入執行前（同步匯入開始、背景工作每段開始、每日清理）
 * clean() 核對（YSImportPartialMark::verify()：簽章、工作與認領、建立時間、之後沒被改過）通過的才移到垃圾桶（不永久刪除）；
 * 沒通過的只拿掉標記、商品留著（從外面塞的標記、中斷之後被人接手編輯的商品都不會被刪）。
 * 寫的時候拿著資料庫具名鎖 part_<代號雜湊>（程序結束連線一斷鎖就放掉）：clean() 只處理鎖沒人拿的那一列，
 * 處理前自己先拿鎖，不會動到剛寫完或正在寫的商品。
 * 規劃（YSWooImportPlanner）比對時只把能清的（cleanable()）當成不存在。
 *
 * @package YangSheep\MCP\Tools\WooCommerce\Import
 */

namespace YangSheep\MCP\Tools\WooCommerce\Import;

use YangSheep\MCP\Import\YSImportImageJob;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Import\YSImportLock;
use YangSheep\MCP\Import\YSImportPartialMark;

defined( 'ABSPATH' ) || exit;

final class YSWooImportPartial {

	/** 標記的 meta key（解除安裝時先把有效的半成品移到垃圾桶再清：YSImportUninstall）。 */
	public const META = YSImportPartialMark::META;

	/** 一次最多看幾個標記。 */
	private const MAX_CLEAN = 200;

	/** 寫的時候等鎖最多幾秒。 */
	private const LOCK_WAIT = 5.0;

	/**
	 * 一列的代號（鎖名與認領用）。
	 *
	 * @param string $job_id 工作 id。
	 * @param int    $line   行號（同步匯入是列索引）。
	 */
	public static function job_tag( string $job_id, int $line ): string {
		return YSImportPartialMark::tag( $job_id, $line );
	}

	/**
	 * 同步匯入用的工作紀錄（只記寫到一半的商品；建立就標完成，每日清理照完成 7 天刪）。
	 *
	 * @return string 工作 id；寫不進資料庫回空字串。
	 */
	public static function sync_job(): string {
		$id = YSImportJobs::create( YSImportJobs::TYPE_SYNC, [ 'note' => '同步匯入：記錄寫到一半的商品，匯入結束就刪。' ] );
		if ( '' !== $id ) {
			YSImportJobs::mark_finished( $id, YSImportJobs::STATUS_DONE );
		}
		return $id;
	}

	/**
	 * 同步匯入結束：沒有留下認領（每一列都寫完或退回了）就刪掉工作紀錄。
	 *
	 * @param string $job_id sync_job() 的工作 id。
	 */
	public static function finish_sync( string $job_id ): void {
		global $wpdb;
		if ( '' === $job_id ) {
			return;
		}
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSImportJobs::table() . " WHERE job_id = %s AND part LIKE 'm%%'", $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名固定
		if ( 0 === $left ) {
			YSImportJobs::delete( $job_id );
		}
	}

	/**
	 * 寫這一列前拿鎖。
	 *
	 * @param string $tag 代號。
	 * @return string 鎖的代號；拿不到回空字串。
	 */
	public static function begin( string $tag ): string {
		return YSImportLock::wait( self::lock_name( $tag ), 0, self::LOCK_WAIT );
	}

	/**
	 * 寫完（不論成敗）放鎖。
	 *
	 * @param string $tag   代號。
	 * @param string $token begin() 的代號。
	 */
	public static function end( string $tag, string $token ): void {
		YSImportLock::release( self::lock_name( $tag ), $token );
	}

	/**
	 * 新建的物件第一次存檔前：建立時間設成現在、帶簽過的標記。
	 *
	 * @param \WC_Product $object 還沒存檔的商品或變體。
	 * @param string      $tag    代號（job_tag()）。
	 */
	public static function stamp( \WC_Product $object, string $tag ): void {
		$parsed = self::parse_tag( $tag );
		if ( null === $parsed ) {
			return;
		}
		$now = time();
		$object->set_date_created( $now );
		$object->update_meta_data( self::META, YSImportPartialMark::make( $parsed[0], $parsed[1], $now ) );
	}

	/**
	 * 存檔之後認領：這一列新建的物件與最後一次存檔的時間（寫在工作紀錄，只有伺服器端寫得到）。
	 *
	 * @param string $tag 代號。
	 * @param int[]  $ids 這一列到目前為止新建的商品與變體。
	 * @return bool 寫進去了（寫不進去要停下來）。
	 */
	public static function claim( string $tag, array $ids ): bool {
		$parsed = self::parse_tag( $tag );
		if ( null === $parsed ) {
			return false;
		}
		return YSImportJobs::set_part(
			$parsed[0],
			YSImportPartialMark::claim_part( $parsed[1] ),
			[
				'ids' => array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ),
				'at'  => time(),
			]
		);
	}

	/**
	 * 物件有沒有帶標記（不管有效與否；直接查資料表）。
	 *
	 * @param int $id 商品或變體。
	 */
	public static function marked( int $id ): bool {
		return '' !== YSImportPartialMark::value_of( $id );
	}

	/**
	 * 物件是不是能清的半成品（標記有效、工作認領、之後沒被改過；不看鎖）。
	 *
	 * @param int $id 商品或變體。
	 */
	public static function cleanable( int $id ): bool {
		return self::marked( $id ) && '' === YSImportPartialMark::verify( $id );
	}

	/**
	 * 寫成功：拿掉標記與認領。
	 *
	 * @param string $tag 代號。
	 * @param int[]  $ids 商品與這一列新建的變體。
	 */
	public static function unmark( string $tag, array $ids ): void {
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( $id > 0 ) {
				YSImportPartialMark::remove( $id );
			}
		}
		self::release( $tag );
	}

	/**
	 * 拿掉這一列的認領（寫成功或整列退回之後）。
	 *
	 * @param string $tag 代號。
	 */
	public static function release( string $tag ): void {
		$parsed = self::parse_tag( $tag );
		if ( null !== $parsed ) {
			YSImportJobs::delete_part( $parsed[0], YSImportPartialMark::claim_part( $parsed[1] ) );
		}
	}

	/**
	 * 清掉中斷留下的半成品：帶標記、這一列的鎖沒人拿的。核對通過的移到垃圾桶，沒通過的只拿掉標記。
	 *
	 * @param string $only_job 只看這個工作的（空字串＝全部）。
	 * @return array{trashed: array<string, int[]>, kept: array<string, int[]>} 代號 => 物件（kept＝核對沒過、留著的）。
	 */
	public static function clean( string $only_job = '' ): array {
		global $wpdb;
		$out  = [
			'trashed' => [],
			'kept'    => [],
		];
		// 只認正式鍵名（BINARY：變形鍵名的 meta 不是標記；前一個條件讓 meta_key 索引用得上）。
		$sql  = "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND BINARY meta_key = %s";
		$args = [ self::META, self::META ];
		if ( '' !== $only_job ) {
			$sql   .= ' AND meta_value LIKE %s';
			$args[] = $wpdb->esc_like( YSImportPartialMark::VERSION . '|' . $only_job . '|' ) . '%';
		}
		$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY meta_id LIMIT %d', array_merge( $args, [ self::MAX_CLEAN ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$by   = [];
		foreach ( (array) $rows as $r ) {
			$id     = (int) $r['post_id'];
			$parsed = YSImportPartialMark::parse( (string) $r['meta_value'] );
			if ( null === $parsed ) {
				// 格式或簽章不對（從外面塞的、舊版的）：只拿掉標記，商品不動。
				YSImportPartialMark::remove( $id );
				$out['kept']['?'][] = $id;
				continue;
			}
			$by[ YSImportPartialMark::tag( $parsed['job'], $parsed['line'] ) ][] = $id;
		}
		foreach ( $by as $tag => $ids ) {
			$tag   = (string) $tag;
			$token = YSImportLock::acquire( self::lock_name( $tag ) );
			if ( '' === $token ) {
				continue; // 正在寫。
			}
			try {
				$parsed = (array) self::parse_tag( $tag );
				$claim  = YSImportPartialMark::read_part( (string) $parsed[0], YSImportPartialMark::claim_part( (int) $parsed[1] ) );
				$ids    = array_values( array_unique( array_merge( $ids, is_array( $claim ) ? array_map( 'intval', (array) ( $claim['ids'] ?? [] ) ) : [] ) ) );
				// 商品先、變體後（商品移到垃圾桶會連變體一起；先移變體的話同步父商品會改到它的修改時間）。
				usort( $ids, static fn( int $a, int $b ): int => ( 'product_variation' === get_post_type( $a ) ) <=> ( 'product_variation' === get_post_type( $b ) ) );
				foreach ( $ids as $id ) {
					if ( ! self::marked( $id ) ) {
						continue; // 已經處理過（隨商品移走的變體、寫完的那一方先拿掉標記才放鎖）。
					}
					$why = YSImportPartialMark::verify( $id );
					if ( '' === $why ) {
						$moved = YSImportPartialMark::trash( $id );
						foreach ( $moved as $mid ) {
							YSImportPartialMark::remove( $mid );
						}
						if ( [] !== $moved ) {
							$out['trashed'][ $tag ] = array_merge( $out['trashed'][ $tag ] ?? [], $moved );
							continue;
						}
						$why = '不能移到垃圾桶（站台關掉了垃圾桶）';
					}
					YSImportPartialMark::remove( $id );
					$out['kept'][ $tag ][] = $id;
					YSImportImageJob::log( '匯入半成品標記沒通過核對，只拿掉標記、商品留著（#' . $id . '，' . $tag . '）：' . $why );
				}
				self::release( $tag );
				// 結果記在工作紀錄（x<行號>），背景工作接續時照實告訴使用者清了哪些（W4）。
				if ( ( isset( $out['trashed'][ $tag ] ) || isset( $out['kept'][ $tag ] ) ) && null !== YSImportJobs::get( (string) $parsed[0] ) ) {
					YSImportJobs::set_part(
						(string) $parsed[0],
						self::outcome_part( (int) $parsed[1] ),
						[
							'trashed' => $out['trashed'][ $tag ] ?? [],
							'kept'    => $out['kept'][ $tag ] ?? [],
						]
					);
				}
			} finally {
				YSImportLock::release( self::lock_name( $tag ), $token );
			}
			if ( isset( $out['trashed'][ $tag ] ) ) {
				YSImportImageJob::log( '匯入中斷留下的半成品移到垃圾桶（' . $tag . '）：#' . implode( '、#', $out['trashed'][ $tag ] ) );
			}
		}
		return $out;
	}

	/**
	 * clean() 處理一列的結果存在工作紀錄的哪個附屬資料。
	 *
	 * @param int $line 行號。
	 */
	public static function outcome_part( int $line ): string {
		return 'x' . max( 0, $line );
	}

	/**
	 * 代號拆成工作與行號。
	 *
	 * @param string $tag 代號。
	 * @return array{0: string, 1: int}|null
	 */
	private static function parse_tag( string $tag ): ?array {
		if ( ! preg_match( '/^job:((?:img|imp)_[a-z0-9]{12}):(0|[1-9][0-9]{0,8})$/', $tag, $m ) ) {
			return null;
		}
		return [ (string) $m[1], (int) $m[2] ];
	}

	/**
	 * 代號的鎖名。
	 *
	 * @param string $tag 代號。
	 */
	private static function lock_name( string $tag ): string {
		return 'part_' . md5( $tag );
	}
}
