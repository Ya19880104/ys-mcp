<?php
/**
 * OAuth 相關網址：MCP 資源網址（audience）、issuer、各端點、探索文件
 *
 * 一律從 get_option( 'home' ) 組，不用 rest_url()／home_url()：多語系外掛（TranslatePress、Polylang、WPML）
 * 會依語言改寫那兩個函式的結果，同意頁、token 端與 MCP 端點就會對不上 audience。
 * 網站是 http、但這次請求是 https（反向代理終結 TLS）時改用 https。
 *
 * audience 比對（RFC 8707）忽略 http／https、主機大小寫與結尾斜線，其餘必須完全相同。
 *
 * @package YangSheep\MCP\OAuth
 */

namespace YangSheep\MCP\OAuth;

defined( 'ABSPATH' ) || exit;

final class YSOAuthUrls {

	/** 本伺服器發的基本 scope（每張權杖都有）。 */
	public const SCOPE = 'mcp';

	/**
	 * 客戶端要求時才加發的 scope（0.4.0-beta.1）：表示要 refresh token、長期保持連線（OpenID Connect §11）。
	 * 只列在授權伺服器中繼資料，不列在受保護資源中繼資料（MCP 規格 2026-07-28 版 SEP-2207）。
	 * 本伺服器原本就一律發 refresh token；這個 scope 不放大任何權限，只讓要它的客戶端（Claude、ChatGPT）看得到並拿到。
	 */
	public const OFFLINE_SCOPE = 'offline_access';

	/** MCP 路由（含命名空間）。 */
	private const MCP_ROUTE = '/ys-mcp/v1/mcp';

	/** 網站首頁網址（沒有結尾斜線）。 */
	private static function home(): string {
		$home = untrailingslashit( (string) get_option( 'home' ) );
		if ( 0 === strpos( $home, 'http://' ) && is_ssl() ) {
			$home = 'https://' . substr( $home, 7 );
		}
		return $home;
	}

	/** 是否用漂亮網址（/wp-json/…）。 */
	private static function pretty(): bool {
		return '' !== (string) get_option( 'permalink_structure' );
	}

	/**
	 * REST 路由的網址。
	 *
	 * @param string $route 含命名空間的路由（/ys-mcp/v1/…）。
	 */
	public static function rest( string $route ): string {
		$route = '/' . ltrim( $route, '/' );
		return self::pretty()
			? self::home() . '/' . rest_get_url_prefix() . $route
			: self::home() . '/index.php?rest_route=' . $route;
	}

	/** MCP 端點網址＝OAuth 的 resource（audience）。 */
	public static function resource_url(): string {
		return self::rest( self::MCP_ROUTE );
	}

	/** issuer（RFC 8414）：網站首頁。 */
	public static function issuer(): string {
		return self::home();
	}

	/** 授權端點（admin-post.php：用登入 cookie，REST 路由沒有 nonce 會被當成訪客）。 */
	public static function authorize_url(): string {
		return add_query_arg( 'action', YSAuthorizeEndpoint::ACTION, admin_url( 'admin-post.php' ) );
	}

	/** token 端點。 */
	public static function token_url(): string {
		return self::rest( '/ys-mcp/v1/oauth/token' );
	}

	/** 動態註冊端點。 */
	public static function register_url(): string {
		return self::rest( '/ys-mcp/v1/oauth/register' );
	}

	/**
	 * 401 的 WWW-Authenticate 要給的受保護資源中繼資料網址（RFC 9728）。
	 * 漂亮網址時用路徑版（/.well-known/oauth-protected-resource/wp-json/ys-mcp/v1/mcp）；
	 * 沒有漂亮網址時主機不一定把 /.well-known/ 交給 WordPress，改給 REST 備援。
	 */
	public static function protected_resource_metadata_url(): string {
		if ( ! self::pretty() ) {
			return self::rest( '/ys-mcp/v1/oauth/protected-resource' );
		}
		return self::home() . '/.well-known/oauth-protected-resource/' . rest_get_url_prefix() . self::MCP_ROUTE;
	}

	/**
	 * 去掉 scheme、結尾斜線，主機轉小寫（比對用）。
	 *
	 * @param string $url 網址。
	 */
	private static function comparable( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || preg_match( '/[\s\x00-\x1f]/', $url ) ) {
			return '';
		}
		if ( ! preg_match( '#^https?://([^/?\#]+)(.*)$#i', $url, $m ) ) {
			return '';
		}
		return strtolower( $m[1] ) . untrailingslashit( $m[2] );
	}

	/**
	 * 兩個 resource 是否相同（忽略 http／https、主機大小寫、結尾斜線）。
	 *
	 * @param string $a 網址。
	 * @param string $b 網址。
	 */
	public static function same_resource( string $a, string $b ): bool {
		$ca = self::comparable( $a );
		$cb = self::comparable( $b );
		return '' !== $ca && '' !== $cb && hash_equals( $ca, $cb );
	}

	/**
	 * 客戶端送來的 resource 是不是本站的 MCP 端點（漂亮網址與 ?rest_route= 兩種寫法都接受）。
	 *
	 * @param string $candidate 客戶端送來的 resource。
	 */
	public static function accepted_resource( string $candidate ): bool {
		$forms = [
			self::resource_url(),
			self::home() . '/index.php?rest_route=' . self::MCP_ROUTE,
			self::home() . '/?rest_route=' . self::MCP_ROUTE,
		];
		foreach ( $forms as $form ) {
			if ( self::same_resource( $candidate, $form ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 要求的 scope 收斂成本伺服器發的 scope：一律有 mcp；有要求 offline_access 才加上；其他不認得的拿掉，空的給 mcp。
	 * 權限另由代理的授權與帳號能力決定，scope 不放大任何權限。
	 *
	 * @param string $requested 客戶端要求的 scope（空白分隔）。
	 */
	public static function normalize_scope( string $requested ): string {
		$asked = preg_split( '/\s+/', trim( $requested ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $asked ) && in_array( self::OFFLINE_SCOPE, $asked, true )
			? self::SCOPE . ' ' . self::OFFLINE_SCOPE
			: self::SCOPE;
	}
}
