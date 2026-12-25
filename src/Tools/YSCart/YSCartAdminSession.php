<?php
/**
 * YS CART 後台的「瀏覽器」：以綁定帳號的身分，用 loopback HTTP 開後台頁、送後台表單
 *
 * 為什麼這樣做（v0.2 W2 設計稿 §2）：YS CART 後台大部分的寫入（商品、優惠券、折扣、設定、訂單詳情頁的動作）
 * 都寫在後台頁面的私有 handler 裡，讀 $_POST、驗 nonce、做一長串守門、寫完轉址或印提示。YS MCP 不改 YS CART，
 * 也不自己重寫那些守門（一定會漂移），所以直接「像店家在瀏覽器裡按儲存」：GET 表單頁 → 改欄位 → POST 同一張表單。
 * YS CART 自己的驗證、鎖、hook、修訂紀錄、add-on 的欄位全部照常生效。
 *
 * 身分：替目前使用者（MCP 綁定的帳號）建一個只活幾分鐘的登入工作階段（WP_Session_Tokens），產生 auth／logged_in
 * cookie 帶在 loopback 請求上；用完一定 destroy。不觸發登入 hook、不改密碼、不回傳任何 cookie 或頁面原文給 AI。
 * 工作階段帶迴路標記（attach_session_information），專用帳號的登入防護（YSAssistantAccount）只放過這種 cookie。
 * 表單的 nonce 來自 GET 回來的頁面（同一個工作階段），所以 YS CART 的 nonce 檢查照常生效。
 * 工作階段中途不見了（別的請求同時在改這個帳號的登入紀錄，見 YSAssistantAccount::change_sessions()）：開頁面被轉回登入頁時
 * 重建一次再開（1.5.0）；送出表單、按下動作連結不重送。
 *
 * 限制：
 * - 網站要能 loopback 連自己（WordPress 網站健康檢查也要這個）。連不到時寫入工具回清楚的錯誤，不改用其他路徑。
 * - 建工作階段會寫 usermeta，不能在唯讀守門（核准前驗證、預覽）裡用；那兩段只用站內讀取。
 * - 憑證預設要驗（filter ys_mcp_yscart_loopback_sslverify 可關，例如本機開發站的自簽憑證）。
 *
 * @package YangSheep\MCP\Tools\YSCart
 */

namespace YangSheep\MCP\Tools\YSCart;

use YangSheep\MCP\Security\YSReadOnlyGuard;

defined( 'ABSPATH' ) || exit;

final class YSCartAdminSession {

	/** 工作階段存活秒數（只夠做完一次工具呼叫）。 */
	private const TTL = 300;

	/** 單一 loopback 請求的逾時秒數。 */
	private const TIMEOUT = 60;

	/** 回應本文上限（後台頁很大，但超過這個就不是正常頁面）。 */
	private const MAX_BODY = 8388608;

	private int $user_id;

	private string $token;

	/** @var array<string, string> */
	private array $cookies;

	private bool $closed = false;

	/** @var bool 這個物件已經重建過一次工作階段。 */
	private bool $renewed = false;

	/**
	 * @param int                   $user_id 使用者。
	 * @param string                $token   工作階段權杖。
	 * @param array<string, string> $cookies cookie。
	 */
	private function __construct( int $user_id, string $token, array $cookies ) {
		$this->user_id = $user_id;
		$this->token   = $token;
		$this->cookies = $cookies;
	}

	/**
	 * 替目前使用者開一個短期工作階段。
	 *
	 * @return self|\WP_Error
	 */
	public static function open() {
		if ( YSReadOnlyGuard::active() ) {
			return new \WP_Error( 'ys_mcp_yscart_guarded', '核准前驗證與預覽只能讀資料，不能開 YS CART 後台。' );
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! class_exists( '\WP_Session_Tokens' ) ) {
			return new \WP_Error( 'ys_mcp_yscart_no_user', '沒有綁定的登入身分，無法操作 YS CART 後台。' );
		}
		$login = self::login( $user_id );
		return is_wp_error( $login ) ? $login : new self( $user_id, $login['token'], $login['cookies'] );
	}

	/**
	 * 建工作階段與 cookie。
	 *
	 * @param int $user_id 使用者。
	 * @return array{token:string, cookies:array<string, string>}|\WP_Error
	 */
	private static function login( int $user_id ) {
		$expiration = time() + self::TTL;
		// 工作階段帶迴路標記（YSAssistantAccount::LOOPBACK_MARK）：綁專用帳號時，只有這種 cookie 能通過登入防護。
		$token = \YangSheep\MCP\Agents\YSAssistantAccount::create_loopback_session( $user_id, $expiration );
		if ( ! is_string( $token ) || '' === $token ) {
			return new \WP_Error( 'ys_mcp_yscart_session_failed', '無法建立 YS CART 後台的工作階段。' );
		}
		$secure = 'https' === wp_parse_url( admin_url(), PHP_URL_SCHEME );
		return [
			'token'   => $token,
			'cookies' => [
				( $secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE ) => wp_generate_auth_cookie( $user_id, $expiration, $secure ? 'secure_auth' : 'auth', $token ),
				LOGGED_IN_COOKIE                                => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token ),
			],
		];
	}

	/** 工作階段不見了就重建（1.5.0；一個物件最多一次）。回有沒有重建。 */
	private function renew(): bool {
		if ( $this->renewed || $this->closed ) {
			return false;
		}
		$this->renewed = true;
		$login         = self::login( $this->user_id );
		if ( is_wp_error( $login ) ) {
			return false;
		}
		\YangSheep\MCP\Agents\YSAssistantAccount::destroy_loopback_session( $this->user_id, $this->token );
		$this->token   = $login['token'];
		$this->cookies = $login['cookies'];
		return true;
	}

	/**
	 * 這個回應是不是被轉回登入頁（純函式）。
	 *
	 * @param array{code:int, location:string} $res 回應。
	 */
	public static function to_login( array $res ): bool {
		$loc = (string) $res['location'];
		return $res['code'] >= 300 && $res['code'] < 400 && ( false !== strpos( $loc, 'wp-login.php' ) || false !== strpos( $loc, 'reauth=1' )
			|| ( '' !== $loc && ! self::is_own_admin_url( $loc ) && false !== strpos( $loc, 'redirect_to=' ) ) );
	}

	/**
	 * 開工作階段、執行、一定關閉。
	 *
	 * @param callable $fn function( YSCartAdminSession $session ): mixed。
	 * @return mixed|\WP_Error
	 */
	public static function with( callable $fn ) {
		$session = self::open();
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		try {
			return $fn( $session );
		} finally {
			$session->close();
		}
	}

	/** 銷毀工作階段（cookie 立刻失效）。 */
	public function close(): void {
		if ( $this->closed ) {
			return;
		}
		$this->closed = true;
		try {
			\YangSheep\MCP\Agents\YSAssistantAccount::destroy_loopback_session( $this->user_id, $this->token );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		$this->cookies = [];
	}

	/** 物件被回收時保險再關一次。 */
	public function __destruct() {
		$this->close();
	}

	/**
	 * 後台網址（只收 admin.php?… 這類相對路徑）。
	 *
	 * @param string $path 例：admin.php?page=ys-ec-coupons&action=edit&id=3。
	 */
	public static function admin_url( string $path ): string {
		return admin_url( ltrim( $path, '/' ) );
	}

	/**
	 * GET 一個後台網址。
	 *
	 * @param string $url 完整網址（必須是本站後台）。
	 * @return array{code:int, body:string, location:string}|\WP_Error
	 */
	public function get( string $url ) {
		return $this->request( 'GET', $url, null, '' );
	}

	/**
	 * POST 表單（application/x-www-form-urlencoded；欄位依序、可重複）。
	 *
	 * @param string                           $url     送出網址（必須是本站後台）。
	 * @param array<int, array{0:string,1:string}> $pairs  欄位。
	 * @param string                           $referer 表單頁網址。
	 * @return array{code:int, body:string, location:string}|\WP_Error
	 */
	public function post( string $url, array $pairs, string $referer ) {
		$parts = [];
		foreach ( $pairs as $pair ) {
			$parts[] = rawurlencode( (string) $pair[0] ) . '=' . rawurlencode( (string) $pair[1] );
		}
		return $this->request( 'POST', $url, implode( '&', $parts ), $referer, true );
	}

	/**
	 * 按下後台的動作連結（複製、刪除、還原：GET，但會寫入；1.4.8）。
	 *
	 * @param string $url 完整網址（必須是本站後台）。
	 * @return array{code:int, body:string, location:string}|\WP_Error
	 */
	public function press( string $url ) {
		return $this->request( 'GET', $url, null, '', true );
	}

	/**
	 * GET 後台頁；遇到轉址就跟過去（同站後台，最多三次）。被轉回登入頁時重建工作階段再開一次（1.5.0），還是一樣就把那個回應
	 * 原樣交回去，由 YSCartAdmin::access_problem() 說明。
	 *
	 * @param string $url 網址。
	 * @return array{code:int, body:string, location:string, final_url:string}|\WP_Error
	 */
	public function get_follow( string $url ) {
		$next = $url;
		for ( $i = 0; ; $i++ ) {
			$res = $this->get( $next );
			if ( ! is_wp_error( $res ) && self::to_login( $res ) && $this->renew() ) {
				$res = $this->get( $next );
			}
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$res['final_url'] = $next;
			if ( $i >= 3 || $res['code'] < 300 || $res['code'] >= 400 || '' === $res['location'] || self::to_login( $res ) ) {
				return $res;
			}
			$next = $res['location'];
		}
	}

	/**
	 * 這個網址是不是本站後台（防止把 cookie 送到別的主機）。
	 *
	 * @param string $url 網址。
	 */
	public static function is_own_admin_url( string $url ): bool {
		$admin = wp_parse_url( admin_url() );
		$want  = wp_parse_url( $url );
		if ( ! is_array( $admin ) || ! is_array( $want ) ) {
			return false;
		}
		$same_host   = strtolower( (string) ( $admin['host'] ?? '' ) ) === strtolower( (string) ( $want['host'] ?? '' ) );
		$same_scheme = strtolower( (string) ( $admin['scheme'] ?? '' ) ) === strtolower( (string) ( $want['scheme'] ?? '' ) );
		$same_port   = (int) ( $admin['port'] ?? 0 ) === (int) ( $want['port'] ?? 0 );
		$path        = (string) ( $want['path'] ?? '' );
		$admin_path  = rtrim( (string) ( $admin['path'] ?? '' ), '/' ) . '/';
		return $same_host && $same_scheme && $same_port && 0 === strpos( $path, $admin_path ) && false === strpos( $path, '..' );
	}

	/**
	 * 這個網址是不是本站 YS CART 後台 REST（有些後台表單直接 POST 到 /wp-json/ys-ecommerce-headless/v1/admin/…）。
	 *
	 * @param string $url 網址。
	 */
	public static function is_own_admin_rest_url( string $url ): bool {
		$base = wp_parse_url( rest_url( YSCartRest::ADMIN_NS . '/admin/' ) );
		$want = wp_parse_url( $url );
		if ( ! is_array( $base ) || ! is_array( $want ) ) {
			return false;
		}
		$same = strtolower( (string) ( $base['host'] ?? '' ) ) === strtolower( (string) ( $want['host'] ?? '' ) )
			&& strtolower( (string) ( $base['scheme'] ?? '' ) ) === strtolower( (string) ( $want['scheme'] ?? '' ) )
			&& (int) ( $base['port'] ?? 0 ) === (int) ( $want['port'] ?? 0 );
		if ( ! $same || false !== strpos( (string) ( $want['path'] ?? '' ) . (string) ( $want['query'] ?? '' ), '..' ) ) {
			return false;
		}
		if ( isset( $base['query'] ) ) { // 沒有固定網址時是 ?rest_route=/…
			parse_str( (string) $base['query'], $bq );
			parse_str( (string) ( $want['query'] ?? '' ), $wq );
			return (string) ( $base['path'] ?? '' ) === (string) ( $want['path'] ?? '' ) && 0 === strpos( (string) ( $wq['rest_route'] ?? '' ), (string) ( $bq['rest_route'] ?? '#ys-none#' ) );
		}
		return 0 === strpos( (string) ( $want['path'] ?? '' ), (string) ( $base['path'] ?? '#ys-none#' ) );
	}

	/**
	 * 請求失敗時，內容是不是根本沒有送出去（純函式，1.4.8）：網址解析、連線、憑證或加密交握失敗，或 WordPress 不准連線。
	 * 其他的（等回應逾時、連線中斷、看不懂的錯誤）都當成可能已經送到。有 cURL 錯誤碼就照錯誤碼：訊息裡的「timed out」不可靠
	 * （例：55、56 是送出或接收途中斷線，後面也可能接 Connection timed out）；只有 28（逾時）要看是停在哪一段。
	 *
	 * @param \WP_Error $error wp_remote_request() 的錯誤。
	 */
	public static function never_sent( \WP_Error $error ): bool {
		if ( in_array( $error->get_error_code(), [ 'http_request_not_executed', 'http_failure' ], true ) ) {
			return true;
		}
		$text = $error->get_error_message();
		if ( 1 === preg_match( '/cURL error (\d+)/i', $text, $m ) && 28 !== (int) $m[1] ) {
			return in_array( (int) $m[1], [ 1, 3, 4, 5, 6, 7, 35, 51, 53, 54, 58, 59, 60, 66, 77, 82, 83, 90, 91 ], true );
		}
		return 1 === preg_match( '/Failed to connect|Could ?n[o\']t (?:connect|resolve)|Connection refused|(?:Connection|Resolving|connect\(\)) timed out|(?:SSL )?connection timeout/i', $text );
	}

	/**
	 * 送出 loopback 請求。
	 *
	 * @param string      $method  GET／POST。
	 * @param string      $url     網址。
	 * @param string|null $body    本文。
	 * @param string      $referer Referer。
	 * @param bool        $writes  這個請求會不會寫入（送出表單、按下動作連結）。
	 * @return array{code:int, body:string, location:string}|\WP_Error
	 */
	private function request( string $method, string $url, ?string $body, string $referer, bool $writes = false ) {
		if ( $this->closed ) {
			return new \WP_Error( 'ys_mcp_yscart_session_closed', 'YS CART 後台的工作階段已經結束。' );
		}
		if ( ! self::is_own_admin_url( $url ) && ! ( 'POST' === $method && self::is_own_admin_rest_url( $url ) ) ) {
			return new \WP_Error( 'ys_mcp_yscart_bad_url', '只能開本站的後台網址。' );
		}
		$headers = [
			'Cache-Control' => 'no-cache',
			'Accept'        => 'text/html',
		];
		if ( '' !== $referer && self::is_own_admin_url( $referer ) ) {
			$headers['Referer'] = $referer;
		}
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/x-www-form-urlencoded';
		}
		/**
		 * loopback 連自己的後台時要不要驗憑證（預設要）。本機自簽憑證的開發站可以關。
		 *
		 * @param bool $verify 是否驗證。
		 */
		$verify = (bool) apply_filters( 'ys_mcp_yscart_loopback_sslverify', true );
		$args   = [
			'method'              => $method,
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'headers'             => $headers,
			'cookies'             => $this->cookies,
			'sslverify'           => $verify,
			'user-agent'          => 'YS-MCP-YSCart/0.2 (loopback; WordPress)',
			'limit_response_size' => self::MAX_BODY,
			'reject_unsafe_urls'  => false,
		];
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			if ( $writes && ! self::never_sent( $res ) ) {
				// 1.4.8：連上了、內容送出去了，只是沒等到回應：不能說「連不到」，YS CART 可能已經寫入。
				return new \WP_Error(
					'ys_mcp_yscart_uncertain',
					'這次的內容已經送到 YS CART 後台，但等了 ' . self::TIMEOUT . ' 秒沒有收到回應，或連線中斷，不知道有沒有存好。YS CART 可能還在處理，請等一兩分鐘再確認。' . YSCartAdmin::SENT_NEXT
				);
			}
			return new \WP_Error(
				'ys_mcp_yscart_loopback_failed',
				'網站連不到自己的後台（loopback 請求失敗），YS CART 後台寫入工具無法使用。請網站管理員到「工具 → 網站健康狀態」檢查「回送要求」。'
			);
		}
		$location = (string) wp_remote_retrieve_header( $res, 'location' );
		if ( '' !== $location && 0 !== strpos( $location, 'http' ) ) {
			if ( 0 === strpos( $location, '/' ) ) {
				$base     = wp_parse_url( admin_url() );
				$port     = isset( $base['port'] ) ? ':' . (int) $base['port'] : '';
				$location = (string) ( $base['scheme'] ?? 'https' ) . '://' . (string) ( $base['host'] ?? '' ) . $port . $location;
			} else {
				$location = admin_url( $location );
			}
		}
		return [
			'code'     => (int) wp_remote_retrieve_response_code( $res ),
			'body'     => (string) wp_remote_retrieve_body( $res ),
			'location' => $location,
		];
	}
}
