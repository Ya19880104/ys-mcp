<?php
/**
 * redirect_uri 規則（動態註冊時檢查，授權時再與登錄值逐字比對）
 *
 * - 只收 https；本機回呼（localhost、127.0.0.1、[::1]）可以用 http，給 Claude Code 這類在使用者電腦上
 *   開小伺服器接回呼的客戶端。
 * - 不收：自訂 scheme（cursor://、vscode:// 等）、帶 #fragment、帶帳密（user:pass@）、空白與控制字元、
 *   超過 512 字、沒有主機。scheme 必須是小寫（登錄值要能逐字比對）。
 * - 信任主機（sec1）：TRUSTED_HOSTS 以外的回呼主機，同意頁顯示紅色警告、要勾「我確認信任這個網站」才能送出。
 *   設定「允許的回呼主機」（oauth_redirect_hosts）有填時，清單以外的主機註冊與授權都拒絕；空白＝不限制（仍警告）。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

defined( 'ABSPATH' ) || exit;

final class YSRedirectUriPolicy {

	/** 每個 redirect_uri 最長幾個字元。 */
	public const MAX_LENGTH = 512;

	/** 每個客戶端最多登錄幾個 redirect_uri。 */
	public const MAX_COUNT = 5;

	/** 可以用 http 的本機主機。 */
	private const LOOPBACK_HOSTS = [ 'localhost', '127.0.0.1', '[::1]' ];

	/** 不用額外確認的回呼主機（完全相同才算；子網域、前後綴相似的都不算）。 */
	public const TRUSTED_HOSTS = [ 'claude.ai', 'chatgpt.com', 'chat.openai.com', 'localhost', '127.0.0.1', '[::1]' ];

	/**
	 * 這個 redirect_uri 能不能登錄。
	 *
	 * @param string $uri redirect_uri。
	 */
	public static function is_allowed( string $uri ): bool {
		if ( '' === $uri || strlen( $uri ) > self::MAX_LENGTH ) {
			return false;
		}
		// 空白、控制字元、反斜線、角括號、引號一律不收（避免被瀏覽器或 wp_redirect 改寫成別的網址）。
		if ( preg_match( '/[\s\x00-\x1f\x7f\\\\<>"\'`]/', $uri ) ) {
			return false;
		}
		if ( ! preg_match( '#^(https?)://([^/?\#]+)([^\#]*)$#', $uri, $m ) ) {
			return false; // 只收小寫 http／https、要有主機、不能有 #fragment。
		}
		$scheme    = $m[1];
		$authority = $m[2];
		if ( false !== strpos( $authority, '@' ) ) {
			return false; // 帶帳密。
		}
		$host = strtolower( (string) preg_replace( '/:\d{1,5}$/', '', $authority ) );
		if ( '' === $host ) {
			return false;
		}
		if ( '[' === $host[0] ) {
			// IPv6 位址要合法。
			if ( ! preg_match( '/^\[([0-9a-f:.]+)\]$/', $host, $v6 ) || false === filter_var( $v6[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return false;
			}
		} elseif ( ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			return false;
		}
		if ( preg_match( '/:(\d+)$/', $authority, $port ) && ( (int) $port[1] < 1 || (int) $port[1] > 65535 ) ) {
			return false;
		}
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' === $scheme ) {
			return true;
		}
		return in_array( $host, self::LOOPBACK_HOSTS, true );
	}

	/**
	 * redirect_uri 的主機（小寫，IPv6 含中括號，不含埠）；解析失敗回空字串。
	 *
	 * @param string $uri redirect_uri。
	 */
	public static function host_of( string $uri ): string {
		$host = strtolower( (string) wp_parse_url( $uri, PHP_URL_HOST ) );
		if ( '' !== $host && '[' !== $host[0] && false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$host = '[' . $host . ']';
		}
		return $host;
	}

	/**
	 * 回呼主機是不是內建信任的（claude.ai、ChatGPT、本機）。
	 *
	 * @param string $uri redirect_uri。
	 */
	public static function is_trusted( string $uri ): bool {
		return in_array( self::host_of( $uri ), self::TRUSTED_HOSTS, true );
	}

	/**
	 * 回呼主機在不在「允許的回呼主機」清單裡。清單空白＝不限制。
	 * 項目是完整主機（claude.ai）或 *.網域（只比對子網域，不含網域本身）；不比對埠。
	 *
	 * @param string $uri  redirect_uri。
	 * @param string $list 清單（設定值；一行一個）。
	 */
	public static function host_allowed( string $uri, string $list ): bool {
		$entries = self::parse_host_list( $list );
		if ( [] === $entries ) {
			return true;
		}
		$host = self::host_of( $uri );
		if ( '' === $host ) {
			return false;
		}
		foreach ( $entries as $entry ) {
			if ( 0 === strpos( $entry, '*.' ) ) {
				$suffix = substr( $entry, 1 );
				if ( strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix ) {
					return true;
				}
			} elseif ( $host === $entry ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 把使用者輸入的主機清單整理成合法項目（換行或逗號分隔；可以貼整個網址，只取主機）。
	 *
	 * @param string $raw 輸入。
	 * @return string[]
	 */
	public static function parse_host_list( string $raw ): array {
		$out = [];
		foreach ( preg_split( '/[\r\n,]+/', $raw ) ?: [] as $item ) {
			$item = strtolower( trim( (string) $item ) );
			if ( '' === $item ) {
				continue;
			}
			if ( false !== strpos( $item, '://' ) ) {
				$item = self::host_of( $item );
			} else {
				$item = (string) preg_replace( '#/.*$#', '', $item );
				if ( false !== filter_var( $item, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
					$item = '[' . $item . ']';
				}
				$item = (string) preg_replace( '/(?<=[a-z0-9\]]):\d{1,5}$/', '', $item );
			}
			if ( preg_match( '/^\[([0-9a-f:.]+)\]$/', $item, $v6 ) ) {
				if ( false === filter_var( $v6[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
					continue;
				}
			} elseif ( ! preg_match( '/^(\*\.)?[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $item ) ) {
				continue;
			}
			$out[] = $item;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * 本機回呼（同意頁提醒用）。
	 *
	 * @param string $uri redirect_uri。
	 */
	public static function is_loopback( string $uri ): bool {
		$host = strtolower( (string) wp_parse_url( $uri, PHP_URL_HOST ) );
		return in_array( $host, [ 'localhost', '127.0.0.1', '[::1]', '::1' ], true );
	}

	/**
	 * 給同意頁看的主機（含埠）。
	 *
	 * @param string $uri redirect_uri。
	 */
	public static function display_host( string $uri ): string {
		$parts = wp_parse_url( $uri );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		return strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}
}
