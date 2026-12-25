<?php
/**
 * 匯入用的跨程序鎖：資料庫具名鎖（GET_LOCK，YSDbLock），不寫任何資料表。
 *
 * 鎖跟著資料庫連線：程序結束（包括被主機砍掉）連線一斷，鎖就自動放掉，不用到期時間。
 * 鎖名帶資料庫名稱與資料表前綴的雜湊（GET_LOCK 是整台資料庫伺服器共用的，同主機的別的站、多站的別的子站不會撞名），
 * 長度固定 35 字（上限 64）。
 * 不可重入：同一個程序再拿同一把也拿不到（MySQL 的 GET_LOCK 同一條連線可以重複拿，這裡用程序內的表擋掉，
 * 避免同一個請求裡兩段流程互相蓋掉）。放鎖比對代號，只放自己拿到的那把。
 * 同一個程序會同時拿好幾把（run_ 與 part_、img_）：每次拿到都核對這把與之前拿著的每一把都還是這條連線的（IS_USED_LOCK＝CONNECTION_ID）；
 * MySQL 5.7.5／MariaDB 10.0.2 以前同一條連線再 GET_LOCK 會放掉前一把，偵測到就不給新鎖（nesting_broken()，README 寫明版本需求）；
 * 前面的鎖拿不回來或拿不全時全部放掉、當成沒拿著（last_failure()＝FAIL_LOST，呼叫端用 refresh() 確認工作的鎖還在）。
 * 用途：背景圖片下載與寫商品圖片之間（img_<物件 id>）、同一個檔案匯入工作只有一個程序在跑（run_<工作 id>）。
 * acquire()、wait() 的 $ttl 參數保留給呼叫端（舊版用來算到期時間），現在不用。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

use YangSheep\MCP\Database\YSDbLock;

defined( 'ABSPATH' ) || exit;

final class YSImportLock {

	/** 鎖名前綴。 */
	public const PREFIX = 'ys_mcp_imp_';

	/** @var array<string, string> 這個程序拿著的鎖：鎖名 => 代號。 */
	private static array $held = [];

	/** last_failure()：舊版資料庫，前面拿著的鎖拿回來了（只是新鎖不給）。 */
	public const FAIL_NESTING = 'nesting';

	/** last_failure()：舊版資料庫，前面拿著的鎖拿不回來或拿不全，已經全部放掉。 */
	public const FAIL_LOST = 'lost';

	/** @var bool 碰過「拿新鎖放掉舊鎖」的舊版資料庫。 */
	private static bool $broken = false;

	/** @var string 最近一次拿鎖沒拿到的特殊原因（FAIL_*；空字串＝一般情況：別人拿著或等不到）。 */
	private static string $last = '';

	/**
	 * 搶鎖（不等）。
	 *
	 * @param string $name 鎖的名稱（英數、底線）。
	 * @param int    $ttl  不用（保留參數）。
	 * @return string 代號；沒搶到回空字串。
	 */
	public static function acquire( string $name, int $ttl = 0 ): string {
		unset( $ttl );
		return self::take( $name, 0 );
	}

	/**
	 * 搶鎖，搶不到就等。
	 *
	 * @param string $name 鎖的名稱。
	 * @param int    $ttl  不用（保留參數）。
	 * @param float  $wait 最多等幾秒（無條件進位成整數秒）。
	 * @return string 代號；等不到回空字串。
	 */
	public static function wait( string $name, int $ttl, float $wait ): string {
		unset( $ttl );
		return self::take( $name, (int) ceil( max( 0.0, $wait ) ) );
	}

	/**
	 * 續租：資料庫鎖沒有到期時間，只確認還拿著。
	 *
	 * @param string $name  鎖的名稱。
	 * @param string $token 代號。
	 * @param int    $ttl   不用（保留參數）。
	 */
	public static function refresh( string $name, string $token, int $ttl = 0 ): bool {
		unset( $ttl );
		return '' !== $token && ( self::$held[ self::lock_name( $name ) ] ?? '' ) === $token;
	}

	/**
	 * 放鎖（只放自己拿到的）。
	 *
	 * @param string $name  鎖的名稱。
	 * @param string $token 代號。
	 */
	public static function release( string $name, string $token ): void {
		$lock = self::lock_name( $name );
		if ( '' === $token || ( self::$held[ $lock ] ?? '' ) !== $token ) {
			return;
		}
		unset( self::$held[ $lock ] );
		YSDbLock::release( $lock );
	}

	/**
	 * 現在有沒有人拿著（任何程序，包括自己）。
	 *
	 * @param string $name 鎖的名稱。
	 */
	public static function held( string $name ): bool {
		global $wpdb;
		$lock = self::lock_name( $name );
		if ( isset( self::$held[ $lock ] ) ) {
			return true;
		}
		YSDbLock::route_to_primary();
		$who = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $who && '' !== (string) $who;
	}

	/**
	 * 資料庫裡的鎖名：前綴＋（資料庫名稱、資料表前綴、名稱）的雜湊前 24 碼。已經是完整鎖名的（ys_mcp_ 開頭，跟別的工具共用的鎖）照用。
	 *
	 * @param string $name 鎖的名稱。
	 */
	public static function lock_name( string $name ): string {
		global $wpdb;
		if ( 0 === strpos( $name, 'ys_mcp_' ) ) {
			return $name;
		}
		$db = defined( 'DB_NAME' ) ? (string) DB_NAME : '';
		return self::PREFIX . substr( md5( $db . '|' . $wpdb->prefix . '|' . strtolower( $name ) ), 0, 24 );
	}

	/**
	 * 拿鎖。
	 *
	 * @param string $name    鎖的名稱。
	 * @param int    $timeout 最多等幾秒。
	 * @return string 代號；沒拿到回空字串。
	 */
	private static function take( string $name, int $timeout ): string {
		self::$last = '';
		$lock       = self::lock_name( $name );
		if ( isset( self::$held[ $lock ] ) ) {
			return ''; // 不可重入。
		}
		if ( '1' !== YSDbLock::get( $lock, $timeout ) ) {
			return '';
		}
		// 拿到之後核對：這把與之前拿著的每一把都還是這條連線的（W2）。MySQL 5.7.5／MariaDB 10.0.2 以前，同一條連線再 GET_LOCK
		// 會放掉前一把（同一個程序同時拿 run_ 與 part_、img_ 時前一把就沒了）：偵測到就不給新鎖、把前面的拿回來。
		$old = array_keys( self::$held );
		if ( ! self::all_mine( array_merge( $old, [ $lock ] ) ) ) {
			YSDbLock::release( $lock );
			if ( ! self::$broken ) {
				self::$broken = true;
				error_log( 'YS MCP：資料庫在同一條連線拿第二把具名鎖時放掉了前一把（要 MySQL 5.7.5 或 MariaDB 10.0.2 以上），匯入不拿新鎖、這一步不做。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			// 拿回來不等（放掉的瞬間被別人拿走就是拿不回來）；舊版資料庫每拿回一把又會放掉前一把，所以最後整批再核對一次。
			$back = true;
			foreach ( $old as $prev ) {
				if ( '1' !== YSDbLock::get( $prev, 0 ) ) {
					$back = false;
				}
			}
			if ( $back && ( [] === $old || self::all_mine( $old ) ) ) {
				self::$last = self::FAIL_NESTING;
				return '';
			}
			// 拿不回來或拿不全：先前拿著的全部放掉、當成沒拿著（呼叫端用 refresh() 看得出來，last_failure() 說原因），這一步不做。
			foreach ( $old as $prev ) {
				YSDbLock::release( $prev );
			}
			self::$held = [];
			self::$last = self::FAIL_LOST;
			error_log( 'YS MCP：拿新的具名鎖時資料庫放掉了先前拿著的鎖，而且拿不回來（' . count( $old ) . ' 把），已經全部放掉；這一步不做。' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return '';
		}
		$token               = strtolower( wp_generate_password( 20, false, false ) );
		self::$held[ $lock ] = $token;
		return $token;
	}

	/**
	 * 這個程序有沒有碰過「拿新鎖放掉舊鎖」的舊版資料庫（呼叫端用來給清楚的錯誤訊息）。
	 */
	public static function nesting_broken(): bool {
		return self::$broken;
	}

	/**
	 * 最近一次 acquire()／wait() 沒拿到的特殊原因：FAIL_NESTING（舊版資料庫，前面的鎖還拿著）、
	 * FAIL_LOST（舊版資料庫，前面的鎖拿不回來或拿不全，已經全部放掉）；空字串＝一般情況或拿到了。
	 */
	public static function last_failure(): string {
		return self::$last;
	}

	/** 測具用：清掉 nesting_broken()、last_failure() 的紀錄。 */
	public static function reset_nesting(): void {
		self::$broken = false;
		self::$last   = '';
	}

	/**
	 * 這幾把鎖都是這條連線拿著的（IS_USED_LOCK＝CONNECTION_ID，一個查詢）。
	 *
	 * @param string[] $locks 資料庫裡的鎖名。
	 */
	private static function all_mine( array $locks ): bool {
		global $wpdb;
		$locks = array_values( array_unique( $locks ) );
		$cols  = implode( ', ', array_fill( 0, count( $locks ), 'IS_USED_LOCK(%s)' ) );
		YSDbLock::route_to_primary();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT CONNECTION_ID(), {$cols}", $locks ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 欄位是固定的 IS_USED_LOCK(%s)
		if ( ! is_array( $row ) || count( $row ) !== count( $locks ) + 1 ) {
			return false;
		}
		$me = (string) $row[0];
		foreach ( array_slice( $row, 1 ) as $who ) {
			if ( (string) $who !== $me ) {
				return false;
			}
		}
		return true;
	}
}
