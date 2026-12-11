<?php
/**
 * 匯入寫到一半的商品標記（post meta _ys_mcp_import_partial）：格式、簽章、核對、移到垃圾桶。
 *
 * 只用 WordPress 核心函式與直接查資料表（解除安裝時外掛沒有載入也要能用：YSImportUninstall 直接 require 這支）。
 *
 * 標記值：ysp1|<工作 id>|<行號>|<建立時間（Unix 秒）>|<簽章>，簽章＝wp_hash( 'ys_mcp_import_partial|工作|行號|建立時間' )
 *（HMAC，金鑰是站台的 salt：從外面塞進來的值算不出簽章，改了任何一段也對不上）。
 * 寫入的程序另外在工作紀錄記「認領」：jobs 表的附屬資料 m<行號>＝{ids: 這一列新建的商品與變體, at: 最後一次存檔的時間}
 *（拿著這一列的鎖、存檔之後才寫；只有伺服器端寫得到）。
 *
 * verify() 回空字串（能清）要全部成立：
 * 1. 標記格式與簽章對；
 * 2. 工作紀錄存在，認領紀錄列了這個物件（抄別的半成品的有效標記到別的商品也不算）；
 * 3. 物件是商品或變體，建立時間（post_date_gmt）＝標記的建立時間；
 * 4. 修改時間（post_modified_gmt）不晚於認領紀錄的最後存檔時間＋SLACK 秒（中斷之後有人在後台或 REST 改過就不算半成品）。
 * 能清的只移到垃圾桶（trash()），不永久刪除。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

final class YSImportPartialMark {

	/** 標記的 meta key。 */
	public const META = '_ys_mcp_import_partial';

	/** 標記格式版本。 */
	public const VERSION = 'ysp1';

	/** 最後一次存檔之後還容許的修改時間差（秒；秒數進位、程序之間的時間差）。 */
	public const SLACK = 60;

	/** 工作 id 格式（同 YSImportJobs::ID_PATTERN；這支不能用自動載入）。 */
	public const JOB_PATTERN = '/^(img|imp)_[a-z0-9]{12}$/';

	/** 工作表短名（同 YSImportJobs::TABLE）。 */
	public const JOBS_TABLE = 'jobs';

	/**
	 * 做一個標記。
	 *
	 * @param string $job     工作 id。
	 * @param int    $line    行號（背景工作是檔案的行號、同步匯入是列索引）。
	 * @param int    $created 建立時間（Unix 秒，等於物件的 date_created）。
	 */
	public static function make( string $job, int $line, int $created ): string {
		return self::VERSION . '|' . $job . '|' . $line . '|' . $created . '|' . self::sign( $job, $line, $created );
	}

	/**
	 * 解標記（格式或簽章不對回 null）。
	 *
	 * @param string $value 標記值。
	 * @return array{job: string, line: int, created: int}|null
	 */
	public static function parse( string $value ): ?array {
		if ( strlen( $value ) > 120 || ! preg_match( '/^' . self::VERSION . '\|((?:img|imp)_[a-z0-9]{12})\|(0|[1-9][0-9]{0,8})\|([1-9][0-9]{8,10})\|([a-f0-9]{32,64})$/', $value, $m ) ) {
			return null;
		}
		$job     = (string) $m[1];
		$line    = (int) $m[2];
		$created = (int) $m[3];
		if ( ! hash_equals( self::sign( $job, $line, $created ), (string) $m[4] ) ) {
			return null;
		}
		return [
			'job'     => $job,
			'line'    => $line,
			'created' => $created,
		];
	}

	/**
	 * 一列的標記代號（鎖名、分組用）。
	 *
	 * @param string $job  工作 id。
	 * @param int    $line 行號。
	 */
	public static function tag( string $job, int $line ): string {
		return 'job:' . $job . ':' . $line;
	}

	/**
	 * 認領紀錄的附屬資料名稱。
	 *
	 * @param int $line 行號。
	 */
	public static function claim_part( int $line ): string {
		return 'm' . max( 0, $line );
	}

	/**
	 * 物件現在的標記（直接查資料表，不看快取）；沒有回空字串。
	 * 只認正式鍵名（BINARY：資料庫比對 meta_key 不分大小寫、全形半形與重音，從外面寫進來的變形鍵名不算標記）。
	 *
	 * @param int $id 物件。
	 */
	public static function value_of( int $id ): string {
		global $wpdb;
		if ( $id <= 0 ) {
			return '';
		}
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_key = %s ORDER BY meta_id LIMIT 1", $id, self::META, self::META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * 核對一個物件能不能當成中斷留下的半成品清掉。
	 *
	 * @param int $id 物件。
	 * @return string 空字串＝能清；否則是不能清的原因。
	 */
	public static function verify( int $id ): string {
		$mark = self::parse( self::value_of( $id ) );
		if ( null === $mark ) {
			return '標記格式或簽章不對';
		}
		$claim = self::read_part( $mark['job'], self::claim_part( $mark['line'] ) );
		if ( null === self::read_part( $mark['job'], '' ) ) {
			return '工作紀錄不在';
		}
		if ( ! is_array( $claim ) || ! in_array( $id, array_map( 'intval', (array) ( $claim['ids'] ?? [] ) ), true ) ) {
			return '工作沒有認領這個物件';
		}
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
			return '不是商品或變體';
		}
		if ( 'trash' === $post->post_status ) {
			return '已經在垃圾桶';
		}
		$created = self::gmt( (string) $post->post_date_gmt, (string) $post->post_date );
		if ( $created !== $mark['created'] ) {
			return '建立時間跟標記不同';
		}
		$modified = self::gmt( (string) $post->post_modified_gmt, (string) $post->post_modified );
		if ( $modified > (int) ( $claim['at'] ?? 0 ) + self::SLACK ) {
			return '中斷之後被改過';
		}
		return '';
	}

	/**
	 * 移到垃圾桶（商品連同變體；變體移走後同步父商品）。不永久刪除。
	 *
	 * @param int $id 商品或變體。
	 * @return int[] 移到垃圾桶的物件。
	 */
	public static function trash( int $id ): array {
		$post = get_post( $id );
		// 站台關掉垃圾桶（EMPTY_TRASH_DAYS＝0）時 wp_trash_post() 會直接永久刪除：不動，留給人處理。
		if ( ! $post instanceof \WP_Post || ( defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ) ) {
			return [];
		}
		$done = [];
		if ( 'product' === $post->post_type ) {
			$children = get_children(
				[
					'post_parent' => $id,
					'post_type'   => 'product_variation',
					'fields'      => 'ids',
					'post_status' => 'any',
				]
			);
			foreach ( (array) $children as $cid ) {
				if ( 'trash' !== get_post_status( (int) $cid ) && wp_trash_post( (int) $cid ) ) {
					$done[] = (int) $cid;
				}
			}
		}
		if ( 'trash' !== $post->post_status && wp_trash_post( $id ) ) {
			$done[] = $id;
		}
		// 變體加在既有商品下面（父商品沒有標記）：移走後同步父商品的價格與庫存狀態。
		if ( 'product_variation' === $post->post_type && (int) $post->post_parent > 0 && class_exists( '\WC_Product_Variable' ) && 'product' === get_post_type( (int) $post->post_parent ) && '' === self::value_of( (int) $post->post_parent ) ) {
			\WC_Product_Variable::sync( (int) $post->post_parent );
		}
		return $done;
	}

	/**
	 * 拿掉物件的標記（直接刪資料表、清快取）。只刪正式鍵名那一筆（BINARY），變形鍵名的 meta 不動。
	 *
	 * @param int $id 物件。
	 */
	public static function remove( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND BINARY meta_key = %s", $id, self::META, self::META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $id, 'post_meta' );
		if ( class_exists( '\WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'object_' . $id );
		}
	}

	/**
	 * 讀工作表的一列（JSON）；表不在、沒有這列回 null。
	 *
	 * @param string $job  工作 id。
	 * @param string $part 附屬資料（空字串＝工作紀錄）。
	 * @return mixed
	 */
	public static function read_part( string $job, string $part ) {
		global $wpdb;
		if ( ! preg_match( self::JOB_PATTERN, $job ) ) {
			return null;
		}
		$table = $wpdb->prefix . 'ys_mcp_' . self::JOBS_TABLE;
		$prev  = $wpdb->suppress_errors( true );
		$v     = $wpdb->get_var( $wpdb->prepare( "SELECT part_value FROM {$table} WHERE job_id = %s AND part = %s", $job, $part ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		$wpdb->suppress_errors( $prev );
		return is_string( $v ) ? json_decode( $v, true ) : null;
	}

	/**
	 * 簽章。
	 *
	 * @param string $job     工作 id。
	 * @param int    $line    行號。
	 * @param int    $created 建立時間。
	 */
	private static function sign( string $job, int $line, int $created ): string {
		return wp_hash( 'ys_mcp_import_partial|' . $job . '|' . $line . '|' . $created );
	}

	/**
	 * 文章時間欄位轉 Unix 秒（GMT 欄位是 0000-00-00 時用當地時間換算）。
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
