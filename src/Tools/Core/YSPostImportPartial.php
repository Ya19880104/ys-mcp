<?php
/**
 * posts-import：寫到一半的新文章標記、認領、核對與清理（1.4.0；比照商品匯入的 YSImportPartialMark／YSWooImportPartial）。
 *
 * 標記（post meta _ys_mcp_post_import_partial，新建文章時跟文章同一次 wp_insert_post 寫入）：
 *   ysq1|<工作 id>|<列索引>|<文章類型>|<簽章>，簽章＝wp_hash( 'ys_mcp_post_import_partial|工作|列|類型' )
 *  （HMAC，金鑰是站台的 salt：從外面塞進來的值算不出簽章，改了任何一段也對不上）。
 * 認領（只有伺服器端寫得到）：這一批的工作紀錄（YSImportJobs，sync 類型；第一次要新建文章時才建）的附屬資料
 *   q<列索引>＝{id, type, created, at}：文章建立之後寫，作者、自訂欄位寫完再更新（created＝文章的建立時間，at＝最後一次改文章的時間）。
 * 整列寫完拿掉標記與認領；某列失敗還原時文章刪掉、認領拿掉；整批結束沒有留下認領就刪掉工作紀錄。
 *
 * verify()（能當成中斷留下的半成品）要全部成立：
 * 1. 標記的 meta key 完全相同（BINARY 比對；資料庫定序會把全形、重音的變形當成同一個鍵）、格式與簽章對；
 * 2. 工作紀錄存在，認領的就是這一篇（ID、類型都對；抄別篇的有效標記到別的文章也不算）；
 * 3. 文章類型＝標記的類型，而且是 posts-import 能寫的類型（商品、訂單這類交易資料一律不是）；不在垃圾桶；
 * 4. 建立時間＝認領記的建立時間；修改時間不晚於認領記的最後修改時間＋SLACK 秒（中斷之後有人改過就不算）。
 * 規劃（YSPostImportPlan）只把「核對通過、而且不是上線狀態」的文章當成不存在。
 * 下一次 posts-import 拿到匯入鎖後 clean( 這次匯入的類型 )：核對通過、不是上線狀態的移到垃圾桶（不永久刪除；網站關掉垃圾桶時不動）；
 * 其他（核對沒過、已經上線）只拿掉標記，文章不動。只有 posts-import 會寫標記與認領，而且整批都拿著匯入鎖。
 * 解除安裝時標記一律清（YSImportUninstall::RUNTIME_META），文章不動。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Import\YSImportJobs;

defined( 'ABSPATH' ) || exit;

final class YSPostImportPartial {

	/** 標記的 meta key。 */
	public const META = '_ys_mcp_post_import_partial';

	/** 標記格式版本。 */
	public const VERSION = 'ysq1';

	/** 最後一次改文章之後還容許的修改時間差（秒；秒數進位、程序之間的時間差）。 */
	public const SLACK = 60;

	/** 一次最多清幾篇。 */
	private const MAX_CLEAN = 100;

	/**
	 * 這一批的工作紀錄（第一次要新建文章時才建；建立就標完成，每日清理照完成 7 天刪）。
	 *
	 * @return string 工作 id；寫不進資料庫回空字串。
	 */
	public static function start(): string {
		$id = YSImportJobs::create(
			YSImportJobs::TYPE_SYNC,
			[
				'source' => 'posts-import',
				'note'   => '文章批次匯入：記錄寫到一半的文章，匯入結束就刪。',
			]
		);
		if ( '' !== $id ) {
			YSImportJobs::mark_finished( $id, YSImportJobs::STATUS_DONE );
		}
		return $id;
	}

	/**
	 * 做一個標記。
	 *
	 * @param string $job   工作 id。
	 * @param int    $index 列索引。
	 * @param string $type  文章類型。
	 */
	public static function make( string $job, int $index, string $type ): string {
		return self::VERSION . '|' . $job . '|' . $index . '|' . $type . '|' . self::sign( $job, $index, $type );
	}

	/**
	 * 解標記（格式或簽章不對回 null）。
	 *
	 * @param string $value 標記值。
	 * @return array{job: string, index: int, type: string}|null
	 */
	public static function parse( string $value ): ?array {
		if ( strlen( $value ) > 160 || ! preg_match( '/^' . self::VERSION . '\|((?:img|imp)_[a-z0-9]{12})\|(0|[1-9][0-9]{0,4})\|([a-z0-9_\-]{1,20})\|([a-f0-9]{32,64})$/', $value, $m ) ) {
			return null;
		}
		$job   = (string) $m[1];
		$index = (int) $m[2];
		$type  = (string) $m[3];
		if ( ! hash_equals( self::sign( $job, $index, $type ), (string) $m[4] ) ) {
			return null;
		}
		return [
			'job'   => $job,
			'index' => $index,
			'type'  => $type,
		];
	}

	/**
	 * 認領（文章建立之後；作者、自訂欄位寫完再呼叫一次更新時間）：記下文章、類型、建立時間、最後修改時間。
	 *
	 * @param string $job     工作 id。
	 * @param int    $index   列索引。
	 * @param int    $post_id 文章 ID。
	 * @return bool 寫進去了（寫不進去這一列要停下來）。
	 */
	public static function claim( string $job, int $index, int $post_id ): bool {
		$row = self::row( $post_id );
		if ( null === $row ) {
			return false;
		}
		return YSImportJobs::set_part(
			$job,
			self::part( $index ),
			[
				'id'      => $post_id,
				'type'    => (string) $row->post_type,
				'created' => self::gmt( (string) $row->post_date_gmt, (string) $row->post_date ),
				'at'      => max( time(), self::gmt( (string) $row->post_modified_gmt, (string) $row->post_modified ) ),
			]
		);
	}

	/**
	 * 整列寫完：拿掉標記與認領。
	 *
	 * @param string $job     工作 id。
	 * @param int    $index   列索引。
	 * @param int    $post_id 文章 ID。
	 */
	public static function done( string $job, int $index, int $post_id ): void {
		self::remove( $post_id );
		self::release( $job, $index );
	}

	/**
	 * 拿掉一列的認領（寫完、或整列還原把文章刪掉之後）。
	 *
	 * @param string $job   工作 id。
	 * @param int    $index 列索引。
	 */
	public static function release( string $job, int $index ): void {
		if ( '' !== $job ) {
			YSImportJobs::delete_part( $job, self::part( $index ) );
		}
	}

	/**
	 * 整批結束：沒有留下認領（每一列都寫完或還原了）就刪掉工作紀錄。
	 *
	 * @param string $job 工作 id。
	 */
	public static function finish( string $job ): void {
		global $wpdb;
		if ( '' === $job || ! YSImportJobs::valid_id( $job ) ) {
			return;
		}
		$left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSImportJobs::table() . " WHERE job_id = %s AND part LIKE 'q%%'", $job ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名固定
		if ( 0 === $left ) {
			YSImportJobs::delete( $job );
		}
	}

	/**
	 * 文章現在的標記（只認完全相同的 meta key；直接查資料表，不看快取）；沒有回空字串。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function value_of( int $post_id ): string {
		global $wpdb;
		if ( $post_id <= 0 ) {
			return '';
		}
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_key = %s ORDER BY meta_id LIMIT 1", $post_id, self::META, self::META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_query_meta_key
	}

	/**
	 * 核對一篇文章能不能當成中斷留下的半成品。
	 *
	 * @param int $post_id 文章 ID。
	 * @return string 空字串＝能；否則是不能的原因。
	 */
	public static function verify( int $post_id ): string {
		$mark = self::parse( self::value_of( $post_id ) );
		if ( null === $mark ) {
			return '標記格式或簽章不對';
		}
		if ( null === YSImportJobs::get( $mark['job'] ) ) {
			return '工作紀錄不在';
		}
		$claim = YSImportJobs::part( $mark['job'], self::part( $mark['index'] ) );
		if ( ! is_array( $claim ) || (int) ( $claim['id'] ?? 0 ) !== $post_id || (string) ( $claim['type'] ?? '' ) !== $mark['type'] ) {
			return '工作沒有認領這一篇';
		}
		$row = self::row( $post_id );
		if ( null === $row ) {
			return '文章不在';
		}
		if ( (string) $row->post_type !== $mark['type'] || ! in_array( (string) $row->post_type, YSPostTools::allowed_post_types(), true ) ) {
			return '文章類型不對';
		}
		if ( 'trash' === (string) $row->post_status ) {
			return '已經在垃圾桶';
		}
		if ( self::gmt( (string) $row->post_date_gmt, (string) $row->post_date ) !== (int) ( $claim['created'] ?? -1 ) ) {
			return '建立時間跟認領的不同';
		}
		if ( self::gmt( (string) $row->post_modified_gmt, (string) $row->post_modified ) > (int) ( $claim['at'] ?? 0 ) + self::SLACK ) {
			return '中斷之後被改過';
		}
		return '';
	}

	/**
	 * 是不是中斷留下的半成品（核對通過，而且不是上線狀態；規劃把它當成不存在）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function is_partial( int $post_id ): bool {
		if ( '' === self::value_of( $post_id ) || '' !== self::verify( $post_id ) ) {
			return false;
		}
		$row = self::row( $post_id );
		return null !== $row && ! in_array( (string) $row->post_status, YSPostImportPlan::LIVE, true );
	}

	/**
	 * 清掉中斷留下的半成品（呼叫端要拿著 posts-import 的匯入鎖），只看這次匯入的文章類型：
	 * 核對通過、不是上線狀態的移到垃圾桶；其他只拿掉標記，文章不動。
	 *
	 * @param string[] $types 這次匯入的文章類型。
	 * @return array{trashed: int[], kept: int[]}
	 */
	public static function clean( array $types ): array {
		global $wpdb;
		$out   = [
			'trashed' => [],
			'kept'    => [],
		];
		$types = array_values( array_unique( array_filter( array_map( 'strval', $types ) ) ) );
		if ( [] === $types ) {
			return $out;
		}
		$in  = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND BINARY m.meta_key = %s AND p.post_type IN ( {$in} ) ORDER BY m.post_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( [ self::META, self::META ], $types, [ self::MAX_CLEAN ] )
			)
		);
		$jobs = [];
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$mark  = self::parse( self::value_of( $id ) );
			$why   = self::verify( $id );
			$row   = self::row( $id );
			$trash = '' === $why && null !== $row && ! in_array( (string) $row->post_status, YSPostImportPlan::LIVE, true );
			// 網站關掉垃圾桶（EMPTY_TRASH_DAYS＝0）時 wp_trash_post 會直接永久刪除：不動，只拿掉標記。
			if ( $trash && EMPTY_TRASH_DAYS && wp_trash_post( $id ) ) {
				$out['trashed'][] = $id;
			} else {
				$out['kept'][] = $id;
			}
			self::remove( $id );
			// 認領只在認領的就是這一篇時拿掉（抄來的標記不動別篇的認領）。
			if ( null !== $mark ) {
				$claim = YSImportJobs::part( $mark['job'], self::part( $mark['index'] ) );
				if ( is_array( $claim ) && (int) ( $claim['id'] ?? 0 ) === $id ) {
					self::release( $mark['job'], $mark['index'] );
					$jobs[ $mark['job'] ] = true;
				}
			}
		}
		foreach ( array_keys( $jobs ) as $job ) {
			self::finish( (string) $job );
		}
		return $out;
	}

	/**
	 * 拿掉文章的標記（只刪完全相同的 meta key；清快取）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	public static function remove( int $post_id ): void {
		global $wpdb;
		if ( $post_id <= 0 ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_key = %s", $post_id, self::META, self::META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery.slow_query_meta_key
		wp_cache_delete( $post_id, 'post_meta' );
	}

	/**
	 * 認領的附屬資料名稱。
	 *
	 * @param int $index 列索引。
	 */
	private static function part( int $index ): string {
		return 'q' . max( 0, $index );
	}

	/**
	 * 文章的資料列（直接查資料表，不看快取）。
	 *
	 * @param int $post_id 文章 ID。
	 */
	private static function row( int $post_id ): ?object {
		global $wpdb;
		if ( $post_id <= 0 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_type, post_status, post_date, post_date_gmt, post_modified, post_modified_gmt FROM {$wpdb->posts} WHERE ID = %d", $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_object( $row ) ? $row : null;
	}

	/**
	 * 簽章。
	 *
	 * @param string $job   工作 id。
	 * @param int    $index 列索引。
	 * @param string $type  文章類型。
	 */
	private static function sign( string $job, int $index, string $type ): string {
		return wp_hash( 'ys_mcp_post_import_partial|' . $job . '|' . $index . '|' . $type );
	}

	/**
	 * 文章時間欄位轉 Unix 秒（GMT 欄位是 0000-00-00 時用當地時間換算；草稿的日期常是這樣）。
	 *
	 * @param string $gmt   GMT 欄位。
	 * @param string $local 當地時間欄位。
	 */
	private static function gmt( string $gmt, string $local ): int {
		if ( '' !== $gmt && '0000-00-00 00:00:00' !== $gmt ) {
			return (int) strtotime( $gmt . ' UTC' );
		}
		return (int) strtotime( get_gmt_from_date( $local ) . ' UTC' );
	}
}
