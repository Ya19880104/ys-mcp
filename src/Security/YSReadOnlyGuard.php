<?php
/**
 * 唯讀防護：在一段程式執行期間擋掉所有寫入資料庫的 SQL
 *
 * 用在「核准前驗證」與「核准單預覽」：這兩段只該讀資料，工具包的回呼（或它呼叫的 WooCommerce、Elementor 等）
 * 若意外寫入（例如 HPOS 讀取時同步、外掛在讀取時寫 transient），一律擋下：wpdb 的 query filter 回空字串時
 * wpdb::query() 直接回 false、不送出。被擋的次數會回報給呼叫端（寫稽核用），不中斷流程。
 *
 * 放行：SELECT、SHOW、DESCRIBE／DESC、EXPLAIN、SET（工作階段變數）、交易控制（START TRANSACTION、BEGIN、COMMIT、
 * ROLLBACK、SAVEPOINT、RELEASE）。SELECT … INTO OUTFILE／DUMPFILE 會寫檔，照樣擋。
 *
 * 可巢狀（深度計數），例外也一定會拿掉 filter。
 *
 * @package YangSheep\MCP\Security
 */

namespace YangSheep\MCP\Security;

defined( 'ABSPATH' ) || exit;

final class YSReadOnlyGuard {

	/** @var int 巢狀深度（>0 時擋寫入）。 */
	private static int $depth = 0;

	/** @var int 這一輪被擋的寫入數。 */
	private static int $blocked = 0;

	/** @var string[] 被擋的語句開頭（最多 5 筆，除錯用，不含值）。 */
	private static array $samples = [];

	/**
	 * 在唯讀防護下執行。
	 *
	 * @param callable $fn   要執行的程式。
	 * @param mixed    ...$args 參數。
	 * @return array{result: mixed, blocked: int, samples: string[]}
	 * @throws \Throwable 回呼丟的例外照樣往外丟（filter 已拿掉）。
	 */
	public static function run( callable $fn, ...$args ): array {
		if ( 0 === self::$depth ) {
			self::$blocked = 0;
			self::$samples = [];
			add_filter( 'query', [ self::class, 'filter_query' ], PHP_INT_MAX );
		}
		++self::$depth;
		try {
			$result = $fn( ...$args );
		} finally {
			--self::$depth;
			if ( 0 === self::$depth ) {
				remove_filter( 'query', [ self::class, 'filter_query' ], PHP_INT_MAX );
			}
		}
		return [
			'result'  => $result,
			'blocked' => self::$blocked,
			'samples' => self::$samples,
		];
	}

	/** 目前是否在唯讀防護裡。 */
	public static function active(): bool {
		return self::$depth > 0;
	}

	/**
	 * wpdb 的 query filter：防護期間不是唯讀的語句換成空字串（wpdb 不送出、回 false）。
	 *
	 * @param mixed $query SQL。
	 * @return mixed
	 */
	public static function filter_query( $query ) {
		if ( self::$depth <= 0 || ! is_string( $query ) || self::is_read_query( $query ) ) {
			return $query;
		}
		++self::$blocked;
		if ( count( self::$samples ) < 5 ) {
			self::$samples[] = strtoupper( (string) strtok( ltrim( self::strip_leading_comments( $query ), " \t\r\n(" ), " \t\r\n" ) );
		}
		return '';
	}

	/**
	 * 這句 SQL 是不是唯讀（純函式，方便測試）。
	 *
	 * @param string $query SQL。
	 */
	public static function is_read_query( string $query ): bool {
		$sql = ltrim( self::strip_leading_comments( $query ), " \t\r\n(" );
		if ( 1 !== preg_match( '/^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|SET|START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE)\b/i', $sql, $m ) ) {
			return false;
		}
		if ( 0 === strcasecmp( 'SELECT', $m[1] ) && 1 === preg_match( '/\bINTO\s+(OUTFILE|DUMPFILE)\b/i', $sql ) ) {
			return false;
		}
		return true;
	}

	/**
	 * 去掉開頭的 SQL 註解（/* … *\/ 與 -- 、#）。
	 *
	 * @param string $query SQL。
	 */
	private static function strip_leading_comments( string $query ): string {
		$sql = ltrim( $query );
		for ( $i = 0; $i < 20; $i++ ) {
			if ( 0 === strpos( $sql, '/*' ) ) {
				$end = strpos( $sql, '*/' );
				if ( false === $end ) {
					return '';
				}
				$sql = ltrim( substr( $sql, $end + 2 ) );
				continue;
			}
			if ( 0 === strpos( $sql, '--' ) || 0 === strpos( $sql, '#' ) ) {
				$end = strpos( $sql, "\n" );
				if ( false === $end ) {
					return '';
				}
				$sql = ltrim( substr( $sql, $end + 1 ) );
				continue;
			}
			break;
		}
		return $sql;
	}
}
