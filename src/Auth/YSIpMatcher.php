<?php
/**
 * IP 白名單比對（IPv4／IPv6、單一位址或 CIDR）
 *
 * 用戶端 IP 只看 REMOTE_ADDR，不信 X-Forwarded-For（可偽造）。站台在反向代理或 CDN 後面時，
 * 可以用 filter ys_mcp_client_ip 換成可信的來源（站台自己的程式負責驗證）。
 *
 * @package YangSheep\MCP\Auth
 */

namespace YangSheep\MCP\Auth;

defined( 'ABSPATH' ) || exit;

final class YSIpMatcher {

	/** 目前請求的用戶端 IP（驗證過格式；無效時空字串）。 */
	public static function client_ip(): string {
		$raw = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * 換成可信的用戶端 IP（例如站台在 Cloudflare 後面時）。預設只用 REMOTE_ADDR。
		 *
		 * @param string $raw REMOTE_ADDR。
		 */
		$ip = (string) apply_filters( 'ys_mcp_client_ip', $raw );
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * IP 是否在白名單內；白名單是空的＝不限制。
	 *
	 * @param string $ip        用戶端 IP。
	 * @param string $allowlist 白名單（換行、逗號或空白分隔）。
	 */
	public static function allowed( string $ip, string $allowlist ): bool {
		$entries = self::entries( $allowlist, true );
		if ( '' === trim( $allowlist ) ) {
			return true;
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		foreach ( $entries as $entry ) {
			if ( self::matches( $ip, $entry ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 清理使用者輸入：只留有效的位址或 CIDR，一行一個。
	 *
	 * @param string $raw 輸入。
	 */
	public static function normalize( string $raw ): string {
		return implode( "\n", self::entries( $raw, false ) );
	}

	/**
	 * 拆成項目。
	 *
	 * @param string $raw       輸入。
	 * @param bool   $keep_bad  保留無效項目（比對時無效項目不會命中任何 IP）。
	 * @return string[]
	 */
	private static function entries( string $raw, bool $keep_bad ): array {
		$out = [];
		foreach ( preg_split( '/[\s,]+/', $raw ) ?: [] as $item ) {
			$item = trim( (string) $item );
			if ( '' === $item ) {
				continue;
			}
			if ( $keep_bad || self::is_valid_entry( $item ) ) {
				$out[] = $item;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * 單一項目格式是否有效。
	 *
	 * @param string $entry 位址或 CIDR。
	 */
	public static function is_valid_entry( string $entry ): bool {
		if ( false !== strpos( $entry, '/' ) ) {
			[ $net, $bits ] = explode( '/', $entry, 2 );
			if ( false === filter_var( $net, FILTER_VALIDATE_IP ) || ! ctype_digit( $bits ) ) {
				return false;
			}
			$max = false !== strpos( $net, ':' ) ? 128 : 32;
			return (int) $bits >= 0 && (int) $bits <= $max;
		}
		return false !== filter_var( $entry, FILTER_VALIDATE_IP );
	}

	/**
	 * IP 是否符合一個項目。
	 *
	 * @param string $ip    用戶端 IP。
	 * @param string $entry 位址或 CIDR。
	 */
	private static function matches( string $ip, string $entry ): bool {
		if ( ! self::is_valid_entry( $entry ) ) {
			return false;
		}
		$ip_bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 已驗證格式
		if ( false === $ip_bin ) {
			return false;
		}
		if ( false === strpos( $entry, '/' ) ) {
			$entry_bin = @inet_pton( $entry ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false !== $entry_bin && hash_equals( $entry_bin, $ip_bin );
		}
		[ $net, $bits ] = explode( '/', $entry, 2 );
		$net_bin        = @inet_pton( $net ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $net_bin || strlen( $net_bin ) !== strlen( $ip_bin ) ) {
			return false; // IPv4 與 IPv6 不互相比
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		$rest  = $bits % 8;
		if ( $bytes > 0 && substr( $ip_bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
			return false;
		}
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $net_bin[ $bytes ] ) & $mask );
	}
}
