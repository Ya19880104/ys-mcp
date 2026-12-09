<?php
/**
 * 匯入用的跨程序鎖：options 表一列 `ys_mcp_import_lock_<名稱>`，值是「到期時間|代號」。
 *
 * 用 INSERT IGNORE 搶（同名的列已經在就搶不到；add_option 用 ON DUPLICATE KEY UPDATE，不能當鎖）；
 * 過期的鎖先比對原值再刪（不會刪到別人剛拿到的）。放鎖、續租都比對代號，只動自己拿到的那把。
 * 不可重入：同一個程序再拿同一把也拿不到（避免同一個請求裡兩段流程互相蓋掉）。
 * 用途：背景圖片下載與寫商品圖片之間（img_<物件 id>）、同一個檔案匯入工作只有一個程序在跑（run_<工作 id>）。
 *
 * @package YangSheep\MCP\Import
 */

namespace YangSheep\MCP\Import;

defined( 'ABSPATH' ) || exit;

final class YSImportLock {

	/** option 名稱前綴。 */
	public const PREFIX = 'ys_mcp_import_lock_';

	/**
	 * 搶鎖。
	 *
	 * @param string $name 鎖的名稱（英數、底線）。
	 * @param int    $ttl  幾秒後過期（程序當掉時別人等這麼久就能接手）。
	 * @return string 代號；沒搶到回空字串。
	 */
	public static function acquire( string $name, int $ttl ): string {
		global $wpdb;
		$option  = self::option( $name );
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( is_string( $current ) && self::expired( $current ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $option, $current ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$token = strtolower( wp_generate_password( 20, false, false ) );
		$ok    = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $option, self::value( $ttl, $token ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::forget_cache( $option );
		return 1 === (int) $ok ? $token : '';
	}

	/**
	 * 搶鎖，搶不到就等（每 0.2 秒試一次）。
	 *
	 * @param string $name 鎖的名稱。
	 * @param int    $ttl  幾秒後過期。
	 * @param float  $wait 最多等幾秒。
	 * @return string 代號；等不到回空字串。
	 */
	public static function wait( string $name, int $ttl, float $wait ): string {
		$until = microtime( true ) + max( 0.0, $wait );
		do {
			$token = self::acquire( $name, $ttl );
			if ( '' !== $token ) {
				return $token;
			}
			usleep( 200000 );
		} while ( microtime( true ) < $until );
		return '';
	}

	/**
	 * 續租（還拿著才續）。
	 *
	 * @param string $name  鎖的名稱。
	 * @param string $token 代號。
	 * @param int    $ttl   從現在起幾秒後過期。
	 */
	public static function refresh( string $name, string $token, int $ttl ): bool {
		global $wpdb;
		if ( '' === $token ) {
			return false;
		}
		$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value LIKE %s", self::value( $ttl, $token ), self::option( $name ), '%|' . $wpdb->esc_like( $token ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::forget_cache( self::option( $name ) );
		return false !== $ok;
	}

	/**
	 * 放鎖（只放自己拿到的）。
	 *
	 * @param string $name  鎖的名稱。
	 * @param string $token 代號。
	 */
	public static function release( string $name, string $token ): void {
		global $wpdb;
		if ( '' === $token ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", self::option( $name ), '%|' . $wpdb->esc_like( $token ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::forget_cache( self::option( $name ) );
	}

	/**
	 * 現在有沒有人拿著（沒過期）。
	 *
	 * @param string $name 鎖的名稱。
	 */
	public static function held( string $name ): bool {
		global $wpdb;
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::option( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_string( $current ) && ! self::expired( $current );
	}

	/**
	 * option 名稱。
	 *
	 * @param string $name 鎖的名稱。
	 */
	private static function option( string $name ): string {
		return self::PREFIX . substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $name ) ), 0, 150 );
	}

	/**
	 * 存的值。
	 *
	 * @param int    $ttl   秒數。
	 * @param string $token 代號。
	 */
	private static function value( int $ttl, string $token ): string {
		return ( time() + max( 1, $ttl ) ) . '|' . $token;
	}

	/**
	 * 過期了沒（格式不對也當過期）。
	 *
	 * @param string $value 存的值。
	 */
	private static function expired( string $value ): bool {
		$until = (int) strtok( $value, '|' );
		return $until <= time();
	}

	/**
	 * 直接改了資料表：清掉 WordPress 的 option 快取，避免別處用 get_option 讀到舊的。
	 *
	 * @param string $option option 名稱。
	 */
	private static function forget_cache( string $option ): void {
		wp_cache_delete( $option, 'options' );
		$not = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not ) && isset( $not[ $option ] ) ) {
			unset( $not[ $option ] );
			wp_cache_set( 'notoptions', $not, 'options' );
		}
	}
}
