<?php
/**
 * YS MCP 自己的快取（自訂資料表 {prefix}ys_mcp_cache，0.3.0-beta.1 起取代 transient 與 wp_options）
 *
 * 存的是可以重建的東西：自建模組的靜態掃描、模組後台頁快照、SKILLS 索引、工具元件掃描。不存設定、不存秘密。
 * 1.1.0 起也存 UpdraftPlus 備份工作的紀錄（updraft_job:<工作 ID>，7 天；YSUpdraftJobs），裡面的 UpdraftPlus nonce 只在伺服器端用。
 * - 值一律存 JSON（不用 PHP 序列化）：讀回時物件會變成關聯陣列，所以只放純量與陣列；null 不存（讀不到也是 null）。
 *   JSON 編碼時不合法的 UTF-8 位元組換成 U+FFFD（不讓整筆存不進去）、非 ASCII 跳脫成 \uXXXX（存的是純 ASCII）。
 *   單筆超過 MAX_BYTES、或寫入語句超過資料庫的 max_allowed_packet（扣 64 KB）不存；寫入失敗也一樣：同鍵的舊值一併刪掉（sec030）。
 * - TTL：秒數；0＝不過期（expires_at 是 NULL）。到期的讀到當沒有，順手刪掉（只刪那一筆過期的值，同時被重寫的新值不受影響）；
 *   每日清理（YSAuditCleanup）再整批清掉過期的列。
 * - 鍵：小寫英數與 _ : . -，最長 191 字（主鍵；定序不分大小寫、比較會忽略結尾空白，所以只收這些字元）。
 * - 寫入用 INSERT … ON DUPLICATE KEY UPDATE（MySQL、MariaDB 都支援），同鍵同時寫時後寫的蓋掉先寫的，不會出現兩列。
 * - 資料表還沒建好（升級失敗、權限不足）時：讀一律當沒有、寫一律回 false，錯誤不印出來；呼叫端照樣會重算，只是沒有快取。
 * - 外部物件快取（Redis、Memcached 這類 wp_using_ext_object_cache()）：前面多一層 wp_cache（群組 ys_mcp），
 *   transient 原本在這種站只放物件快取、不碰資料庫，這樣效能不退步。資料表仍是準：寫入先寫表再寫快取，刪除兩邊都刪，
 *   delete_prefix() 換群組的 last_changed（舊的快取鍵整批失效）；快取裡也記到期時間，讀到過期的不用。
 *   沒有外部物件快取時不加這層（呼叫端本來就在同一個請求裡記住結果，再存一份只是多佔記憶體）。
 *
 * @package YangSheep\MCP\Database
 */

namespace YangSheep\MCP\Database;

defined( 'ABSPATH' ) || exit;

final class YSCacheStore {

	/** wp_cache 群組。 */
	public const GROUP = 'ys_mcp';

	/** 鍵的格式。 */
	public const KEY_PATTERN = '/^[a-z0-9_:.\-]{1,191}$/';

	/** 單筆值（JSON）的絕對上限：8 MB。超過不存。實際上限另外看資料庫的 max_allowed_packet（max_statement_bytes()）。 */
	public const MAX_BYTES = 8388608;

	/**
	 * sec030：寫入語句（prepare 後整句）不能超過 max_allowed_packet，不然整句被資料庫拒收。
	 * 上限＝@@max_allowed_packet 扣 64 KB（語句其他部分與協定標頭）；讀不到時用 1 MB（MySQL 5.5 的預設值，最保守）。
	 * 語句 1 MB 以下不查（任何版本的預設值都放得下），超過才查一次 @@max_allowed_packet（同一請求記住）。
	 * 選這個做法而不是固定 2 MB：MySQL 8 預設 64 MB、MariaDB 10.2 起 16 MB，大站的靜態掃描超過 2 MB 時還是存得下；
	 * MySQL 5.7 預設 4 MB 時也不會送出超過的語句。
	 */
	public const PACKET_MARGIN = 65536;

	/** 讀不到 max_allowed_packet 時的語句上限，也是不必查的門檻：1 MB。 */
	public const PACKET_FALLBACK = 1048576;

	/** @var int|null 這個請求讀到的 max_allowed_packet（0＝讀不到）。 */
	private static ?int $packet = null;

	/**
	 * JSON 編碼旗標：斜線不跳脫、1.0 保持浮點數、壞的 UTF-8 換成 U+FFFD。
	 * 非 ASCII 字元故意跳脫成 \uXXXX：存進去的整串是純 ASCII，utf8（3 位元組）的舊資料表也存得下表情符號，
	 * wpdb 對純 ASCII 的查詢也不用逐字檢查字元集（大筆的掃描結果寫入比較快）。
	 */
	private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE;

	/** purge_expired() 一輪最多刪幾列、最多跑幾輪。 */
	private const PURGE_BATCH  = 5000;
	private const PURGE_ROUNDS = 20;

	/** 完整表名。 */
	public static function table(): string {
		return YSTableMaker::table( 'cache' );
	}

	/**
	 * 鍵合不合格式。
	 *
	 * @param string $key 鍵。
	 */
	public static function valid_key( string $key ): bool {
		return 1 === preg_match( self::KEY_PATTERN, $key );
	}

	/**
	 * 讀一筆。沒有、過期、資料表不在、JSON 壞掉都回 null（過期與壞掉的順手刪）。
	 *
	 * @param string $key 鍵。
	 * @return mixed|null
	 */
	public static function get( string $key ) {
		if ( ! self::valid_key( $key ) ) {
			return null;
		}
		$now = time();

		if ( self::use_object_cache() ) {
			$found  = false;
			$cached = wp_cache_get( self::object_key( $key ), self::GROUP, false, $found );
			if ( $found && is_array( $cached ) && array_key_exists( 'v', $cached ) && isset( $cached['e'] ) ) {
				$exp = (int) $cached['e'];
				if ( 0 === $exp || $exp > $now ) {
					return $cached['v'];
				}
			}
		}

		global $wpdb;
		$table = self::table();
		$prev = $wpdb->suppress_errors( true );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT cache_value, expires_at FROM {$table} WHERE cache_key = %s", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定（前綴＋常數）
		$wpdb->suppress_errors( $prev );
		if ( ! is_array( $row ) ) {
			return null;
		}

		$expires = null === $row['expires_at'] ? 0 : self::to_timestamp( (string) $row['expires_at'] );
		if ( 0 !== $expires && $expires <= $now ) {
			self::delete_row_if( $key, (string) $row['expires_at'] );
			return null;
		}

		$raw   = (string) $row['cache_value'];
		$value = json_decode( $raw, true );
		if ( null === $value ) {
			// JSON 壞掉（或存了 null）：當沒有，刪掉這一筆，下次重算。
			self::delete_row_if( $key, null === $row['expires_at'] ? null : (string) $row['expires_at'] );
			return null;
		}

		if ( self::use_object_cache() ) {
			// wp_cache_add：別的請求剛寫進新值時不蓋掉它。
			wp_cache_add( self::object_key( $key ), [ 'v' => $value, 'e' => $expires ], self::GROUP, 0 === $expires ? 0 : max( 1, $expires - $now ) );
		}
		return $value;
	}

	/**
	 * 寫一筆（有就覆蓋）。
	 *
	 * @param string $key   鍵。
	 * @param mixed  $value 純量或陣列（不能是 null；物件會照 JSON 規則變成陣列）。
	 * @param int    $ttl   秒數；0＝不過期；負數不收。
	 * @return bool 有沒有寫進資料表。
	 */
	public static function set( string $key, $value, int $ttl = 0 ): bool {
		if ( ! self::valid_key( $key ) || null === $value || $ttl < 0 ) {
			return false;
		}
		$json = wp_json_encode( $value, self::JSON_FLAGS );
		if ( ! is_string( $json ) || 'null' === $json ) {
			return false;
		}
		if ( strlen( $json ) > self::MAX_BYTES ) {
			self::delete( $key ); // 存不下新值時，舊值也不留（不給過時的結果）。
			return false;
		}

		global $wpdb;
		$now     = time();
		$table   = self::table();
		$expires = $ttl > 0 ? gmdate( 'Y-m-d H:i:s', $now + $ttl ) : null;
		$created = gmdate( 'Y-m-d H:i:s', $now );
		// expires_at 為 NULL 時直接寫 NULL（prepare 不收 null）。VALUES() 和 WordPress 核心 add_option 的寫法相同，MySQL、MariaDB 都支援。
		$sql = null === $expires
			? $wpdb->prepare( "INSERT INTO {$table} (cache_key, cache_value, expires_at, created_at) VALUES (%s, %s, NULL, %s) ON DUPLICATE KEY UPDATE cache_value = VALUES(cache_value), expires_at = VALUES(expires_at), created_at = VALUES(created_at)", $key, $json, $created ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
			: $wpdb->prepare( "INSERT INTO {$table} (cache_key, cache_value, expires_at, created_at) VALUES (%s, %s, %s, %s) ON DUPLICATE KEY UPDATE cache_value = VALUES(cache_value), expires_at = VALUES(expires_at), created_at = VALUES(created_at)", $key, $json, $expires, $created ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		// sec030：整句超過資料庫收得下的大小（max_allowed_packet）就不送，跟太大的值一樣處理：舊值也刪掉。
		if ( ! is_string( $sql ) || ( strlen( $sql ) > self::PACKET_FALLBACK && strlen( $sql ) > self::max_statement_bytes() ) ) {
			self::delete( $key );
			return false;
		}
		$prev = $wpdb->suppress_errors( true );
		$ok = false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 上面已 prepare
		$wpdb->suppress_errors( $prev );

		if ( ! $ok ) {
			// sec030：寫入失敗時同鍵的舊值不留（不然下次讀到的是過時的結果，例如舊的模組掃描）；delete() 也清物件快取。
			self::delete( $key );
			return false;
		}
		if ( self::use_object_cache() ) {
			// 存進物件快取的是解碼後的值（和從資料表讀到的一樣），呼叫端不會因為有沒有物件快取而拿到不同的東西。
			wp_cache_set( self::object_key( $key ), [ 'v' => json_decode( $json, true ), 'e' => null === $expires ? 0 : $now + $ttl ], self::GROUP, $ttl );
		}
		return true;
	}

	/**
	 * 寫入語句的大小上限（bytes；見 PACKET_MARGIN 的說明）。
	 */
	public static function max_statement_bytes(): int {
		if ( null === self::$packet ) {
			global $wpdb;
			$prev         = $wpdb->suppress_errors( true );
			$raw          = $wpdb->get_var( 'SELECT @@max_allowed_packet' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->suppress_errors( $prev );
			self::$packet = is_numeric( $raw ) && (int) $raw > 0 ? (int) $raw : 0;
		}
		if ( self::$packet >= 2 * self::PACKET_MARGIN ) {
			return self::$packet - self::PACKET_MARGIN;
		}
		return self::$packet > 0 ? intdiv( self::$packet, 2 ) : self::PACKET_FALLBACK;
	}

	/** 清這個請求記住的 max_allowed_packet（自我測試用）。 */
	public static function reset_packet(): void {
		self::$packet = null;
	}

	/**
	 * 刪一筆。
	 *
	 * @param string $key 鍵。
	 * @return bool 查詢有沒有成功（本來就沒有也算成功）。
	 */
	public static function delete( string $key ): bool {
		if ( ! self::valid_key( $key ) ) {
			return false;
		}
		if ( self::use_object_cache() ) {
			wp_cache_delete( self::object_key( $key ), self::GROUP );
		}
		global $wpdb;
		$prev = $wpdb->suppress_errors( true );
		$ok = false !== $wpdb->delete( self::table(), [ 'cache_key' => $key ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $prev );
		return $ok;
	}

	/**
	 * 刪掉某個前綴開頭的所有鍵（前綴照字面比對，_ 不是萬用字元）。
	 *
	 * @param string $prefix 前綴（同鍵的格式；不能是空字串）。
	 * @return int 刪掉的列數（失敗回 0）。
	 */
	public static function delete_prefix( string $prefix ): int {
		if ( ! self::valid_key( $prefix ) ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$prev = $wpdb->suppress_errors( true );
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE cache_key LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		$wpdb->suppress_errors( $prev );
		self::invalidate_object_cache();
		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * 清掉已過期的列（每日清理呼叫；一輪 5000 列、最多 20 輪，沒清完明天繼續）。
	 *
	 * @return int 刪掉的列數。
	 */
	public static function purge_expired(): int {
		global $wpdb;
		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$total = 0;
		for ( $i = 0; $i < self::PURGE_ROUNDS; $i++ ) {
			$prev = $wpdb->suppress_errors( true );
			$n = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at IS NOT NULL AND expires_at <= %s LIMIT %d", $now, self::PURGE_BATCH ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
			$wpdb->suppress_errors( $prev );
			if ( false === $n ) {
				break;
			}
			$total += (int) $n;
			if ( (int) $n < self::PURGE_BATCH ) {
				break;
			}
		}
		// 物件快取裡的值帶著自己的到期時間，讀到過期的不會用，不用另外清。
		return $total;
	}

	/** 讓物件快取裡這個群組的所有值失效（換 last_changed）。沒有外部物件快取時不做事。 */
	public static function invalidate_object_cache(): void {
		if ( self::use_object_cache() ) {
			wp_cache_set_last_changed( self::GROUP );
		}
	}

	/** 要不要在資料表前面加 wp_cache 一層（只有外部物件快取時）。沒有物件快取外掛時 wp_using_ext_object_cache() 可能回 null。 */
	private static function use_object_cache(): bool {
		return (bool) wp_using_ext_object_cache();
	}

	/**
	 * 物件快取的鍵：鍵的 md5（有些物件快取限制鍵長）＋群組的 last_changed（delete_prefix 時整批失效）。
	 *
	 * @param string $key 鍵。
	 */
	private static function object_key( string $key ): string {
		return md5( $key ) . ':' . wp_cache_get_last_changed( self::GROUP );
	}

	/**
	 * 刪一筆，但只在它的到期時間還是讀到的那個值時（讀到過期之後，別的請求已經寫了新值就不刪）。
	 *
	 * @param string      $key     鍵。
	 * @param string|null $expires 讀到的 expires_at（null＝不過期的那筆）。
	 */
	private static function delete_row_if( string $key, ?string $expires ): void {
		global $wpdb;
		$table = self::table();
		$prev = $wpdb->suppress_errors( true );
		if ( null === $expires ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE cache_key = %s AND expires_at IS NULL", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		} else {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE cache_key = %s AND expires_at = %s", $key, $expires ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名固定
		}
		$wpdb->suppress_errors( $prev );
		if ( self::use_object_cache() ) {
			wp_cache_delete( self::object_key( $key ), self::GROUP );
		}
	}

	/**
	 * UTC 的 DATETIME 字串轉時間戳記（解析不了當作已過期）。
	 *
	 * @param string $datetime Y-m-d H:i:s（UTC）。
	 */
	private static function to_timestamp( string $datetime ): int {
		$ts = strtotime( $datetime . ' UTC' );
		return false === $ts ? 1 : (int) $ts;
	}
}
