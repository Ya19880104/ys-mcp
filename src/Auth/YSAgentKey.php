<?php
/**
 * 代理金鑰：產生、雜湊、比對、從標頭取出
 *
 * 格式 ysmcp_ + 48 個小寫十六進位字元（24 bytes 亂數，192 bits）。
 * 資料庫只存 sha256（key_hash）；比對一律用 hash_equals()。明文只在建立／重新產生的那一次回應裡出現。
 *
 * @package YangSheep\MCP\Auth
 */

namespace YangSheep\MCP\Auth;

defined( 'ABSPATH' ) || exit;

final class YSAgentKey {

	/** 金鑰前綴。 */
	public const PREFIX = 'ysmcp_';

	/** 後台顯示用的前幾碼長度（含前綴）。 */
	public const DISPLAY_PREFIX_LENGTH = 12;

	/** 產生一把新金鑰（明文）。 */
	public static function generate(): string {
		return self::PREFIX . bin2hex( random_bytes( 24 ) );
	}

	/**
	 * 格式檢查（不碰資料庫）。
	 *
	 * @param string $key 金鑰。
	 */
	public static function looks_valid( string $key ): bool {
		return 1 === preg_match( '/^ysmcp_[a-f0-9]{48}$/', $key );
	}

	/**
	 * sha256 雜湊。
	 *
	 * @param string $key 金鑰明文。
	 */
	public static function hash( string $key ): string {
		return hash( 'sha256', $key );
	}

	/**
	 * 定時比對。
	 *
	 * @param string $key         金鑰明文。
	 * @param string $stored_hash 資料庫裡的雜湊。
	 */
	public static function matches( string $key, string $stored_hash ): bool {
		if ( 64 !== strlen( $stored_hash ) ) {
			return false;
		}
		return hash_equals( $stored_hash, self::hash( $key ) );
	}

	/**
	 * 後台辨認用的前綴（例：ysmcp_1a2b3c）。
	 *
	 * @param string $key 金鑰明文。
	 */
	public static function display_prefix( string $key ): string {
		return substr( $key, 0, self::DISPLAY_PREFIX_LENGTH );
	}

	/**
	 * 從 Authorization 標頭取出 Bearer 金鑰；不是 Bearer、格式不對都回空字串。
	 * Basic（應用程式密碼）、cookie 一律不接受。
	 *
	 * @param string $header Authorization 標頭值。
	 */
	public static function from_authorization_header( string $header ): string {
		$header = trim( $header );
		if ( ! preg_match( '/^Bearer\s+(\S+)$/i', $header, $m ) ) {
			return '';
		}
		$key = $m[1];
		return self::looks_valid( $key ) ? $key : '';
	}
}
