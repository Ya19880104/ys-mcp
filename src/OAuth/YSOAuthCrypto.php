<?php
/**
 * OAuth 權杖、授權碼、client_id 的產生與雜湊，PKCE（S256）驗證
 *
 * - 權杖與授權碼：前綴 + 32 bytes 亂數的 base64url（43 碼，256 bits）。前綴讓 MCP 端點一眼分得出
 *   代理金鑰（ysmcp_ + 十六進位）與 OAuth access token（ysat_），也方便秘密掃描工具辨認。
 * - 資料庫只存 sha256；比對一律 hash_equals()。明文只出現在發給客戶端的那一次回應裡。
 * - PKCE 只接受 S256（OAuth 2.1）；verifier 照 RFC 7636：43～128 個 [A-Za-z0-9-._~]。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

defined( 'ABSPATH' ) || exit;

final class YSOAuthCrypto {

	/** access token 前綴。 */
	public const ACCESS_PREFIX = 'ysat_';

	/** refresh token 前綴。 */
	public const REFRESH_PREFIX = 'ysrt_';

	/** 授權碼前綴。 */
	public const CODE_PREFIX = 'ysac_';

	/** client_id 前綴（公開識別碼，不是秘密）。 */
	public const CLIENT_PREFIX = 'ysmcpc_';

	/**
	 * 產生一個權杖或授權碼（明文）。
	 *
	 * @param string $prefix 前綴（本類別的常數）。
	 */
	public static function generate( string $prefix ): string {
		return $prefix . self::base64url( random_bytes( 32 ) );
	}

	/** 產生 client_id（16 bytes 亂數）。 */
	public static function client_id(): string {
		return self::CLIENT_PREFIX . self::base64url( random_bytes( 16 ) );
	}

	/** 權杖鏈（同一次授權發出的所有權杖）的識別碼。 */
	public static function family_id(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * 格式檢查（不碰資料庫）。
	 *
	 * @param string $value  權杖。
	 * @param string $prefix 預期的前綴。
	 */
	public static function looks_like( string $value, string $prefix ): bool {
		return 1 === preg_match( '/^' . preg_quote( $prefix, '/' ) . '[A-Za-z0-9_-]{43}$/', $value );
	}

	/**
	 * client_id 格式檢查。
	 *
	 * @param string $value client_id。
	 */
	public static function looks_like_client_id( string $value ): bool {
		return 1 === preg_match( '/^' . preg_quote( self::CLIENT_PREFIX, '/' ) . '[A-Za-z0-9_-]{22}$/', $value );
	}

	/**
	 * sha256（十六進位 64 碼）。
	 *
	 * @param string $secret 明文。
	 */
	public static function hash( string $secret ): string {
		return hash( 'sha256', $secret );
	}

	/**
	 * 定時比對。
	 *
	 * @param string $secret      明文。
	 * @param string $stored_hash 資料庫裡的雜湊。
	 */
	public static function matches( string $secret, string $stored_hash ): bool {
		return 64 === strlen( $stored_hash ) && hash_equals( $stored_hash, self::hash( $secret ) );
	}

	/**
	 * PKCE S256：BASE64URL(SHA256(verifier))。
	 *
	 * @param string $verifier code_verifier。
	 */
	public static function pkce_s256( string $verifier ): string {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * code_challenge 格式（S256 一定是 43 碼 base64url、沒有補位的 =）。
	 *
	 * @param string $challenge code_challenge。
	 */
	public static function valid_challenge( string $challenge ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $challenge );
	}

	/**
	 * code_verifier 格式（RFC 7636 §4.1）。
	 *
	 * @param string $verifier code_verifier。
	 */
	public static function valid_verifier( string $verifier ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier );
	}

	/**
	 * 驗證 verifier 與當初的 challenge。
	 *
	 * @param string $verifier  token 端收到的 code_verifier。
	 * @param string $challenge 授權碼存的 code_challenge。
	 */
	public static function verify_pkce( string $verifier, string $challenge ): bool {
		if ( ! self::valid_verifier( $verifier ) || ! self::valid_challenge( $challenge ) ) {
			return false;
		}
		return hash_equals( $challenge, self::pkce_s256( $verifier ) );
	}

	/**
	 * base64url（不補 =）。
	 *
	 * @param string $data 二進位資料。
	 */
	public static function base64url( string $data ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- 亂數編碼，不是混淆
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
