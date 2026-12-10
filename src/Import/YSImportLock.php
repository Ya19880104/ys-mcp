<?php
/**
 * 匯入用的跨程序鎖：資料庫具名鎖（GET_LOCK，YSDbLock），不寫任何資料表。
 *
 * 鎖跟著資料庫連線：程序結束（包括被主機砍掉）連線一斷，鎖就自動放掉，不用到期時間。
 * 鎖名帶資料庫名稱與資料表前綴的雜湊（GET_LOCK 是整台資料庫伺服器共用的，同主機的別的站、多站的別的子站不會撞名），
 * 長度固定 35 字（上限 64）。
 * 不可重入：同一個程序再拿同一把也拿不到（MySQL 的 GET_LOCK 同一條連線可以重複拿，這裡用程序內的表擋掉，
 * 避免同一個請求裡兩段流程互相蓋掉）。放鎖比對代號，只放自己拿到的那把。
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
	 * 資料庫裡的鎖名：前綴＋（資料庫名稱、資料表前綴、名稱）的雜湊前 24 碼。
	 *
	 * @param string $name 鎖的名稱。
	 */
	public static function lock_name( string $name ): string {
		global $wpdb;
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
		$lock = self::lock_name( $name );
		if ( isset( self::$held[ $lock ] ) ) {
			return ''; // 不可重入。
		}
		if ( '1' !== YSDbLock::get( $lock, $timeout ) ) {
			return '';
		}
		$token               = strtolower( wp_generate_password( 20, false, false ) );
		self::$held[ $lock ] = $token;
		return $token;
	}
}
