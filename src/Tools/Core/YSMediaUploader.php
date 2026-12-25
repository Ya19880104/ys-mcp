<?php
/**
 * 媒體上傳：base64 內容與從網址下載（v0.2）
 *
 * 類型：只收 WordPress 允許的類型（get_allowed_mime_types）並依檔案內容判斷（wp_check_filetype_and_ext），
 * 圖片再用 wp_get_image_mime 確認；另外一律拒收網頁與程式類（html、js、xml…，就算帳號有 unfiltered_html）；
 * 內容含 <?php 一律拒收（<?= 在文字檔整份檢查；二進位檔只查前 64 KB，而且後面要接得上程式碼：二進位資料隨機出現這三個位元組的機率不低）。
 * SVG 預設拒收；設定打開時先過 YSSvgSanitizer。
 * 大小上限：設定 media_max_mb 與伺服器 wp_max_upload_size() 取小的。
 *
 * 從網址下載（防 SSRF，設計稿 §3）：只收 http／https、埠 80／443；拒雲端 metadata 主機名、單一標籤主機名、
 * 不像公開網域的主機（0x7f000001、2130706433）；DNS 解析（dns_get_record＋gethostbyname 聯集）任一位址落在私有、保留、
 * loopback、link-local、CGNAT、多播、benchmark、IPv6 非全域就拒收；本站自己的主機例外。
 * 不讓 HTTP 函式庫自己跟轉址，手動跟最多 3 次、每一跳重新驗證。
 * DNS rebinding（v0.2 int2）：用 CURLOPT_RESOLVE 把主機釘在剛驗過的位址，下載完再用 cURL 回報的實際連線位址（primary_ip）核對：
 * 要在剛驗過的位址裡、而且不是內網。HTTP 連線不是走 cURL（鎖不了位址、也看不到實際位址）或網站設了對外代理（WP_PROXY_HOST）時
 * 一律不下載（fail closed）。本站自己的主機例外（不鎖、不核對）。
 * 串流寫暫存檔、limit_response_size，超過上限就拒收並刪暫存檔。
 * fields.require_image=true（YS CART 商品圖用）：只收圖片類型。網址沒有副檔名時依圖片內容補副檔名。
 * 判斷邏輯參考 miniOrange Secure MCP Server 1.5.9 的 Media_Uploader（MIT 授權）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Database\YSSettings;

defined( 'ABSPATH' ) || exit;

final class YSMediaUploader {

	/** 下載逾時秒數。 */
	public const FETCH_TIMEOUT = 20;

	/** 最多跟幾次轉址。 */
	public const MAX_REDIRECTS = 3;

	/** 可以連的埠。 */
	public const ALLOWED_PORTS = [ 80, 443 ];

	/** 雲端 metadata 主機名（除了位址也用名稱擋）。 */
	public const BLOCKED_HOSTS = [ 'metadata.google.internal', 'metadata.goog', 'metadata', 'instance-data', '169.254.169.254', 'localhost' ];

	/** 不准連的 IPv4 範圍 [網段, 前綴長度]。 */
	public const BLOCKED_V4 = [
		[ '0.0.0.0', 8 ],
		[ '10.0.0.0', 8 ],
		[ '100.64.0.0', 10 ],
		[ '127.0.0.0', 8 ],
		[ '169.254.0.0', 16 ],
		[ '172.16.0.0', 12 ],
		[ '192.0.0.0', 24 ],
		[ '192.0.2.0', 24 ],
		[ '192.168.0.0', 16 ],
		[ '198.18.0.0', 15 ],
		[ '198.51.100.0', 24 ],
		[ '203.0.113.0', 24 ],
		[ '224.0.0.0', 4 ],
		[ '240.0.0.0', 4 ],
	];

	/**
	 * 2000::/3 裡仍然不能連的 IPv6 區段：文件用（2001:db8::/32、3fff::/20）、Teredo（2001::/32）與 6to4（2002::/16，
	 * 內嵌 IPv4，可繞到內網）、benchmark（2001:2::/48）、ORCHID（2001:10::/28、2001:20::/28）。
	 */
	public const BLOCKED_V6 = [
		[ '2001:db8::', 32 ],
		[ '3fff::', 20 ],
		[ '2001::', 32 ],
		[ '2002::', 16 ],
		[ '2001:2::', 48 ],
		[ '2001:10::', 28 ],
		[ '2001:20::', 28 ],
	];

	/** 就算 WordPress 允許也不收的副檔名（網頁、程式、可執行）。 */
	public const BLOCKED_EXTENSIONS = [ 'htm', 'html', 'shtml', 'xhtml', 'xht', 'js', 'mjs', 'cjs', 'xml', 'xsl', 'xslt', 'svgz', 'swf', 'exe', 'phar', 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phps', 'cgi', 'pl', 'py', 'sh', 'asp', 'aspx', 'jsp', 'htaccess' ];

	/** <?= 在二進位檔只檢查前幾個位元組。 */
	private const SHORT_TAG_SCAN_BYTES = 65536;

	/**
	 * 二進位檔裡的 <?= 後面要接 8 個以上看得懂的字才算程式（1.6.0）：圖片、試算表的壓縮資料平均每 256 個檔就有一個在前 64 KB
	 * 剛好出現這三個位元組，之前會被誤認成 PHP 而拒收；能用的程式碼最短也超過這個長度。
	 */
	private const SHORT_TAG_CODE = '/<\?=[\t\r\n\x20-\x7e]{8}/';

	/**
	 * 這次上傳的大小上限（位元組）。
	 */
	public static function max_bytes(): int {
		$setting = (int) YSSettings::get( 'media_max_mb' ) * 1048576;
		$server  = (int) wp_max_upload_size();
		if ( $server <= 0 ) {
			return $setting;
		}
		return max( 1, min( $setting, $server ) );
	}

	/**
	 * 從 base64 內容上傳。
	 *
	 * @param string               $data     base64（可帶 data:…;base64, 開頭）。
	 * @param string               $filename 檔名（含副檔名）。
	 * @param array<string, mixed> $fields   標題、alt、說明、描述、附加到哪篇。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function from_base64( string $data, string $filename, array $fields ) {
		$data = trim( $data );
		if ( preg_match( '#^data:[a-z0-9.+/-]*(;[a-z0-9=.+-]+)*;base64,#i', $data, $m ) ) {
			$data = substr( $data, strlen( $m[0] ) );
		}
		$data  = (string) preg_replace( '/\s+/', '', $data );
		$bytes = base64_decode( $data, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 使用者上傳的檔案內容
		if ( false === $bytes || '' === $bytes ) {
			return new \WP_Error( 'ys_mcp_bad_base64', '檔案內容不是有效的 base64。' );
		}
		$max = self::max_bytes();
		if ( strlen( $bytes ) > $max ) {
			return self::too_large( strlen( $bytes ), $max );
		}
		self::load_helpers();
		$tmp = wp_tempnam( $filename );
		if ( ! $tmp ) {
			return new \WP_Error( 'ys_mcp_temp_failed', '無法建立暫存檔。' );
		}
		if ( false === file_put_contents( $tmp, $bytes ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- 本機暫存檔
			wp_delete_file( $tmp );
			return new \WP_Error( 'ys_mcp_temp_failed', '無法寫入暫存檔。' );
		}
		return self::sideload( $tmp, $filename, $fields );
	}

	/**
	 * 從網址下載。
	 *
	 * @param string               $url      網址。
	 * @param string               $filename 檔名（空字串＝從網址取）。
	 * @param array<string, mixed> $fields   標題、alt、說明、描述、附加到哪篇。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function from_url( string $url, string $filename, array $fields ) {
		$fetched = self::fetch( $url );
		if ( is_wp_error( $fetched ) ) {
			return $fetched;
		}
		if ( '' === $filename ) {
			$filename = self::filename_from_url( $fetched['url'] );
		}
		if ( '' === (string) pathinfo( $filename, PATHINFO_EXTENSION ) ) {
			// 網址沒有副檔名（例 /image?id=3）：圖片依內容補副檔名；不是圖片就照舊由 check_file 拒收。
			$ext = self::image_extension( $fetched['path'] );
			if ( '' !== $ext ) {
				$filename .= '.' . $ext;
			}
		}
		$result = self::sideload( $fetched['path'], $filename, $fields );
		if ( is_array( $result ) ) {
			$result['source_url'] = $fetched['url'];
		}
		return $result;
	}

	/* ───────────── SSRF ───────────── */

	/**
	 * 這個網址能不能連。回傳解析出來的位址（本站主機回空陣列＋own=true）。
	 *
	 * @param string $url 網址。
	 * @return array{host: string, port: int, ips: string[], own: bool}|\WP_Error
	 */
	public static function validate_url( string $url ) {
		if ( strlen( $url ) > 2048 ) {
			return new \WP_Error( 'ys_mcp_bad_url', '網址太長。' );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return new \WP_Error( 'ys_mcp_bad_url', '不是完整的網址。' );
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( '' !== $scheme && ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return new \WP_Error( 'ys_mcp_bad_scheme', '只能從 http 或 https 下載，不收「' . mb_substr( $scheme, 0, 20 ) . '」。' );
		}
		if ( '' === $scheme || empty( $parts['host'] ) ) {
			return new \WP_Error( 'ys_mcp_bad_url', '不是完整的網址（要有 https:// 與主機）。' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new \WP_Error( 'ys_mcp_bad_url', '網址不能帶帳號密碼。' );
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		if ( ! in_array( $port, self::ALLOWED_PORTS, true ) ) {
			return new \WP_Error( 'ys_mcp_bad_port', '只能從標準網頁埠（80、443）下載，不收埠 ' . $port . '。' );
		}
		// 主機頭尾有點（example.com.）：解析時當成同一個主機，但 curl 用原字串連線，CURLOPT_RESOLVE 釘的位址對不上，
		// 會另外查一次 DNS（DNS rebinding 可以換成內網位址）。一律拒絕，不做正規化。
		$raw_host = (string) $parts['host'];
		if ( '' !== $raw_host && '[' !== $raw_host[0] && ( '.' === substr( $raw_host, -1 ) || '.' === $raw_host[0] ) ) {
			return new \WP_Error( 'ys_mcp_bad_url', '網址的主機名稱不能以「.」開頭或結尾（' . mb_substr( $raw_host, 0, 100 ) . '）。' );
		}
		$host = strtolower( trim( $raw_host, '.[]' ) );
		if ( in_array( $host, self::BLOCKED_HOSTS, true ) ) {
			return self::internal_error( $host );
		}
		if ( ! filter_var( $host, FILTER_VALIDATE_IP ) && ! self::is_plausible_public_hostname( $host ) ) {
			return self::internal_error( $host );
		}
		$home_host = strtolower( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) );
		if ( '' !== $home_host && $host === $home_host ) {
			return [
				'host' => $host,
				'port' => $port,
				'ips'  => [],
				'own'  => true,
			];
		}
		if ( false === wp_http_validate_url( $url ) ) {
			return self::internal_error( $host );
		}
		$ips = self::resolve( $host );
		if ( [] === $ips ) {
			return new \WP_Error( 'ys_mcp_dns_failed', '查不到主機 ' . $host . ' 的位址。' );
		}
		foreach ( $ips as $ip ) {
			if ( self::is_blocked_ip( $ip ) ) {
				return self::internal_error( $host );
			}
		}
		return [
			'host' => $host,
			'port' => $port,
			'ips'  => array_values( $ips ),
			'own'  => false,
		];
	}

	/**
	 * 主機名稱像不像公開網域：有點、每段只含 [a-z0-9_-]、最後一段是字母（或 xn--）。
	 *
	 * @param string $host 小寫主機。
	 */
	public static function is_plausible_public_hostname( string $host ): bool {
		if ( '' === $host || false === strpos( $host, '.' ) ) {
			return false;
		}
		$labels = explode( '.', $host );
		foreach ( $labels as $label ) {
			if ( '' === $label || ! preg_match( '/^[a-z0-9_-]+$/', $label ) ) {
				return false;
			}
		}
		$tld = (string) end( $labels );
		if ( 0 === strpos( $tld, 'xn--' ) ) {
			return true;
		}
		if ( in_array( $tld, [ 'local', 'localhost', 'internal', 'lan', 'home', 'corp', 'intranet', 'localdomain' ], true ) ) {
			return false;
		}
		return (bool) preg_match( '/^[a-z]{2,}$/', $tld );
	}

	/**
	 * 位址是不是不准連的。
	 *
	 * @param string $ip 位址。
	 */
	public static function is_blocked_ip( string $ip ): bool {
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$long = ip2long( $ip );
			if ( false === $long ) {
				return true;
			}
			foreach ( self::BLOCKED_V4 as $range ) {
				$mask = -1 << ( 32 - $range[1] );
				if ( ( $long & $mask ) === ( ip2long( $range[0] ) & $mask ) ) {
					return true;
				}
			}
			return false;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$lower = strtolower( $ip );
			// IPv4 對映（::ffff:a.b.c.d）與 NAT64（64:ff9b::a.b.c.d）照 IPv4 判斷。
			if ( preg_match( '/^(?:::ffff:|64:ff9b::)(\d+\.\d+\.\d+\.\d+)$/', $lower, $m ) ) {
				return self::is_blocked_ip( $m[1] );
			}
			$public = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
			if ( false === $public ) {
				return true;
			}
			// 只收全域單播 2000::/3，再扣掉上面列的區段。
			$bin = inet_pton( $ip );
			if ( false === $bin || 0x20 !== ( ord( $bin[0] ) & 0xE0 ) ) {
				return true;
			}
			foreach ( self::BLOCKED_V6 as $range ) {
				if ( self::v6_in_prefix( $bin, (string) inet_pton( $range[0] ), $range[1] ) ) {
					return true;
				}
			}
			return false;
		}
		return true;
	}

	/**
	 * IPv6 位址（16 bytes）是否在前綴內。
	 *
	 * @param string $bin    位址。
	 * @param string $prefix 前綴位址。
	 * @param int    $bits   前綴長度。
	 */
	private static function v6_in_prefix( string $bin, string $prefix, int $bits ): bool {
		if ( 16 !== strlen( $bin ) || 16 !== strlen( $prefix ) ) {
			return false;
		}
		$bytes = intdiv( $bits, 8 );
		if ( substr( $bin, 0, $bytes ) !== substr( $prefix, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $bin[ $bytes ] ) & $mask ) === ( ord( $prefix[ $bytes ] ) & $mask );
	}

	/**
	 * 主機解析出來的全部位址（兩種解析的聯集）。
	 *
	 * @param string $host 主機或位址。
	 * @return string[]
	 */
	private static function resolve( string $host ): array {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return [ $host ];
		}
		$found   = [];
		$records = @dns_get_record( $host, DNS_A | DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 解析不到是正常輸入
		if ( is_array( $records ) ) {
			foreach ( $records as $record ) {
				if ( ! empty( $record['ip'] ) ) {
					$found[] = (string) $record['ip'];
				}
				if ( ! empty( $record['ipv6'] ) ) {
					$found[] = (string) $record['ipv6'];
				}
			}
		}
		$ip = gethostbyname( $host );
		if ( $ip && $ip !== $host ) {
			$found[] = $ip;
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * CURLOPT_RESOLVE 的一筆：主機:埠:位址（IPv6 加方括號）。
	 *
	 * @param string $host 主機。
	 * @param int    $port 埠。
	 * @param string $ip   位址。
	 */
	public static function pin_entry( string $host, int $port, string $ip ): string {
		return $host . ':' . $port . ':' . ( false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip );
	}

	/**
	 * 要鎖定的位址：有 IPv4 先用 IPv4（不少主機沒有 IPv6 對外連線），否則第一個。
	 *
	 * @param string[] $ips 檢查過的位址（不可為空）。
	 */
	private static function preferred_ip( array $ips ): string {
		foreach ( $ips as $ip ) {
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				return (string) $ip;
			}
		}
		return (string) reset( $ips );
	}

	/**
	 * 實際連線的位址可不可以：是有效位址、不是內網或保留位址、而且在檢查時解析出的位址裡（IPv6 寫法不同也認得）。
	 *
	 * @param string   $connected 實際連線位址（cURL 的 primary_ip）。
	 * @param string[] $allowed   檢查時解析出的位址。
	 */
	public static function connected_ip_ok( string $connected, array $allowed ): bool {
		$connected = trim( $connected, " \t[]" );
		if ( '' === $connected || false === filter_var( $connected, FILTER_VALIDATE_IP ) || self::is_blocked_ip( $connected ) ) {
			return false;
		}
		$bin = inet_pton( $connected );
		foreach ( $allowed as $ip ) {
			$ip = trim( (string) $ip, " \t[]" );
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) && inet_pton( $ip ) === $bin ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 下載到暫存檔：手動跟轉址、每一跳重新驗證、cURL 釘位址並在下載後核對實際連線位址、串流＋大小上限。
	 *
	 * @param string $url 網址。
	 * @return array{path: string, url: string}|\WP_Error
	 */
	public static function fetch( string $url ) {
		self::load_helpers();
		$max = self::max_bytes();
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$check = self::validate_url( $url );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			if ( ! $check['own'] && class_exists( '\WP_HTTP_Proxy' ) ) {
				$proxy = new \WP_HTTP_Proxy();
				if ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
					return new \WP_Error( 'ys_mcp_fetch_unverified', '這個網站的對外連線走代理伺服器（WP_PROXY_HOST），看不到實際連到的位址，為了安全不從網址下載；請改用 media-upload（base64）上傳。' );
				}
			}
			$tmp = wp_tempnam( self::filename_from_url( $url ) );
			if ( ! $tmp ) {
				return new \WP_Error( 'ys_mcp_temp_failed', '無法建立暫存檔。' );
			}
			// 每一跳都重新鎖定與核對：$curl＝這次請求有沒有走 cURL；$connected＝cURL 回報的實際連線位址。
			$curl      = false;
			$connected = null;
			$pin       = null;
			$observe   = null;
			if ( ! $check['own'] ) {
				$entry   = filter_var( $check['host'], FILTER_VALIDATE_IP ) ? '' : self::pin_entry( $check['host'], $check['port'], self::preferred_ip( $check['ips'] ) );
				$pin     = static function ( $handle ) use ( $entry, &$curl ): void {
					$curl = true;
					if ( '' !== $entry && defined( 'CURLOPT_RESOLVE' ) ) {
						curl_setopt( $handle, CURLOPT_RESOLVE, [ $entry ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- 防 DNS rebinding
					}
				};
				$observe = static function ( $headers = null, $info = null ) use ( &$connected ): void {
					unset( $headers );
					if ( is_array( $info ) && isset( $info['primary_ip'] ) ) {
						$connected = (string) $info['primary_ip'];
					}
				};
				add_action( 'http_api_curl', $pin, 99 );
				add_action( 'requests-curl.after_request', $observe, 99, 2 );
			}
			$response = wp_safe_remote_get(
				$url,
				[
					'timeout'             => self::FETCH_TIMEOUT,
					'redirection'         => 0,
					'stream'              => true,
					'filename'            => $tmp,
					'limit_response_size' => $max + 1,
					'reject_unsafe_urls'  => true,
					'user-agent'          => 'YS-MCP-Media/' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '0' ),
				]
			);
			if ( null !== $pin ) {
				remove_action( 'http_api_curl', $pin, 99 );
				remove_action( 'requests-curl.after_request', $observe, 99 );
			}
			if ( is_wp_error( $response ) ) {
				wp_delete_file( $tmp );
				return new \WP_Error( 'ys_mcp_fetch_failed', '下載失敗：' . $response->get_error_message() );
			}
			if ( ! $check['own'] ) {
				if ( ! $curl || null === $connected ) {
					wp_delete_file( $tmp );
					return new \WP_Error( 'ys_mcp_fetch_unverified', '這台伺服器的對外連線沒有走 cURL（或沒有回報實際連線位址），核對不到連到的是不是剛檢查過的公開位址，為了安全不從網址下載；請改用 media-upload（base64）上傳。' );
				}
				if ( ! self::connected_ip_ok( $connected, $check['ips'] ) ) {
					wp_delete_file( $tmp );
					return new \WP_Error( 'ys_mcp_fetch_ip_mismatch', '不能從「' . mb_substr( $check['host'], 0, 100 ) . '」下載：實際連線的位址和檢查時不同或不是公開位址（可能是 DNS rebinding），已停止並刪掉下載內容。' );
				}
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) {
				wp_delete_file( $tmp );
				$location = (string) wp_remote_retrieve_header( $response, 'location' );
				if ( '' === $location ) {
					return new \WP_Error( 'ys_mcp_fetch_failed', '網址回了轉址（HTTP ' . $code . '）但沒有給新位置。' );
				}
				$url = \WP_Http::make_absolute_url( $location, $url );
				continue;
			}
			if ( $code < 200 || $code > 299 ) {
				wp_delete_file( $tmp );
				return new \WP_Error( 'ys_mcp_fetch_failed', '網址回了 HTTP ' . $code . '，不是檔案。' );
			}
			clearstatcache( true, $tmp );
			$size = (int) filesize( $tmp );
			if ( $size > $max ) {
				wp_delete_file( $tmp );
				return self::too_large( $size, $max );
			}
			if ( 0 === $size ) {
				wp_delete_file( $tmp );
				return new \WP_Error( 'ys_mcp_fetch_empty', '網址沒有回任何內容。' );
			}
			return [
				'path' => $tmp,
				'url'  => $url,
			];
		}
		return new \WP_Error( 'ys_mcp_too_many_redirects', '轉址超過 ' . self::MAX_REDIRECTS . ' 次，已停止。' );
	}

	/* ───────────── 收進媒體庫 ───────────── */

	/**
	 * 佔住檔名（1.4.9）：WordPress 先挑一個還沒有的檔名、再把檔案寫進去，兩個請求同時上傳同名的檔案會挑到同一個、後寫的蓋掉先寫的
	 * （兩個附件變成同一張圖）。挑好的當下就用「不存在才建立」的方式建一個空檔；已經被別人建走就再挑一次。只管接下來的一次上傳。
	 *
	 * @return callable(): string 上傳完呼叫：拿掉 filter，回佔住的路徑（沒佔到回空字串）。
	 */
	private static function claim_name(): callable {
		$path  = '';
		$tries = 0;
		$pick  = static function ( $name, $ext = '', $dir = '' ) use ( &$path, &$tries ) {
			$want = rtrim( (string) $dir, '/' ) . '/' . $name;
			if ( '' !== $path || '' === (string) $dir || wp_is_stream( $want ) ) {
				return $name;
			}
			$handle = @fopen( $want, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 要「不存在才建立」。
			if ( false !== $handle ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$path = $want;
				return $name;
			}
			if ( ! file_exists( $want ) || ++$tries > 50 ) {
				return $name; // 資料夾不能寫之類的：交給 WordPress 回錯誤。
			}
			return wp_unique_filename( (string) $dir, (string) $name ); // 剛被別的請求用掉：再挑一個（會再進到這裡）。
		};
		add_filter( 'wp_unique_filename', $pick, PHP_INT_MAX, 3 );
		return static function () use ( $pick, &$path ): string {
			remove_filter( 'wp_unique_filename', $pick, PHP_INT_MAX );
			return $path;
		};
	}

	/**
	 * 檢查暫存檔、移進媒體庫、建附件。暫存檔一律在這裡處理掉（成功被搬走、失敗就刪）。
	 *
	 * @param string               $tmp      暫存檔。
	 * @param string               $filename 檔名。
	 * @param array<string, mixed> $fields   欄位。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function sideload( string $tmp, string $filename, array $fields ) {
		self::load_helpers();
		$checked = self::check_file( $tmp, $filename );
		if ( ! is_wp_error( $checked ) && ! empty( $fields['require_image'] ) && 0 !== strpos( $checked['type'], 'image/' ) ) {
			$checked = new \WP_Error( 'ys_mcp_not_image', '這裡只收圖片，「' . $checked['filename'] . '」是 ' . $checked['type'] . '。' );
		}
		if ( is_wp_error( $checked ) ) {
			wp_delete_file( $tmp );
			return $checked;
		}
		$warnings = $checked['warnings'];
		$file     = [
			'name'     => $checked['filename'],
			'tmp_name' => $tmp,
			'size'     => (int) filesize( $tmp ),
			'error'    => 0,
		];
		$svg      = 'image/svg+xml' === $checked['type'];
		$mimes    = static function ( $types ) {
			$types        = is_array( $types ) ? $types : [];
			$types['svg'] = 'image/svg+xml';
			return $types;
		};
		if ( $svg ) {
			add_filter( 'upload_mimes', $mimes, 99 );
		}
		$claim = self::claim_name();
		$moved = wp_handle_sideload(
			$file,
			[
				'test_form' => false,
				'test_type' => ! $svg, // SVG 已由淨化器確認是 SVG（WordPress 的類型判斷不認 SVG）。
			]
		);
		$claimed = $claim();
		if ( $svg ) {
			remove_filter( 'upload_mimes', $mimes, 99 );
		}
		if ( ! is_array( $moved ) || isset( $moved['error'] ) ) {
			wp_delete_file( $tmp );
			if ( '' !== $claimed && is_file( $claimed ) && 0 === (int) filesize( $claimed ) ) {
				wp_delete_file( $claimed ); // 佔了檔名、檔案卻沒搬成：空檔不留。
			}
			return new \WP_Error( 'ys_mcp_upload_failed', '上傳失敗：' . ( is_array( $moved ) ? (string) ( $moved['error'] ?? '' ) : '' ) );
		}
		$parent     = (int) ( $fields['post_id'] ?? 0 );
		$title      = trim( (string) ( $fields['title'] ?? '' ) );
		$attachment = [
			'post_mime_type' => $svg ? 'image/svg+xml' : (string) $moved['type'],
			'post_title'     => '' !== $title ? $title : sanitize_text_field( pathinfo( $checked['filename'], PATHINFO_FILENAME ) ),
			'post_content'   => (string) ( $fields['description'] ?? '' ),
			'post_excerpt'   => (string) ( $fields['caption'] ?? '' ),
			'post_status'    => 'inherit',
			'post_author'    => get_current_user_id(),
		];
		$id = wp_insert_attachment( wp_slash( $attachment ), (string) $moved['file'], $parent, true );
		if ( is_wp_error( $id ) || ! $id ) {
			wp_delete_file( (string) $moved['file'] );
			return new \WP_Error( 'ys_mcp_upload_failed', '建立媒體失敗' . ( is_wp_error( $id ) ? '：' . $id->get_error_message() : '。' ) );
		}
		$id   = (int) $id;
		$meta = wp_generate_attachment_metadata( $id, (string) $moved['file'] );
		if ( is_array( $meta ) ) {
			wp_update_attachment_metadata( $id, $meta );
		}
		if ( isset( $fields['alt'] ) && '' !== (string) $fields['alt'] ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( (string) $fields['alt'] ) ) ); // 0.3.0-beta.10：update_post_meta 會拿掉反斜線。
		}
		return YSMediaWriteTools::media_data( $id ) + [
			'message'  => '已上傳媒體 #' . $id . '（' . $checked['filename'] . '）。',
			'warnings' => $warnings,
		];
	}

	/**
	 * 檔案類型與內容檢查（不搬檔）。
	 *
	 * @param string $tmp      暫存檔。
	 * @param string $filename 檔名。
	 * @return array{filename: string, type: string, warnings: string[]}|\WP_Error
	 */
	public static function check_file( string $tmp, string $filename ) {
		$filename = sanitize_file_name( wp_basename( $filename ) );
		$ext      = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );
		if ( '' === $ext ) {
			return new \WP_Error( 'ys_mcp_no_extension', '檔名要有副檔名（例如 photo.jpg）。' );
		}
		$parts = explode( '.', strtolower( $filename ) );
		array_shift( $parts );
		foreach ( $parts as $part ) {
			if ( in_array( $part, self::BLOCKED_EXTENSIONS, true ) ) {
				return new \WP_Error( 'ys_mcp_type_blocked', '不收這種檔案（.' . $part . '）：網頁、程式與可執行檔不能用 YS MCP 上傳。' );
			}
		}
		$max  = self::max_bytes();
		$size = (int) filesize( $tmp );
		if ( $size > $max ) {
			return self::too_large( $size, $max );
		}
		if ( 0 === $size ) {
			return new \WP_Error( 'ys_mcp_empty_file', '檔案是空的。' );
		}
		$content_check = self::php_check( $tmp, 0 === strpos( (string) wp_check_filetype( $filename )['type'], 'text/' ) || 'svg' === $ext );
		if ( is_wp_error( $content_check ) ) {
			return $content_check;
		}

		if ( 'svg' === $ext ) {
			if ( ! (int) YSSettings::get( 'media_allow_svg' ) ) {
				return new \WP_Error( 'ys_mcp_svg_disabled', 'SVG 預設拒收（可以夾帶程式碼）。要收請管理員到 YS MCP 設定頁打開「允許 AI 上傳 SVG」（會先淨化）。' );
			}
			$clean = YSSvgSanitizer::clean_file( $tmp );
			if ( is_wp_error( $clean ) ) {
				return $clean;
			}
			return [
				'filename' => $filename,
				'type'     => 'image/svg+xml',
				'warnings' => [] !== $clean['removed'] ? [ 'SVG 淨化時拿掉了：' . implode( '、', array_slice( $clean['removed'], 0, 20 ) ) ] : [],
			];
		}

		$check = wp_check_filetype_and_ext( $tmp, $filename );
		$type  = (string) ( $check['type'] ?? '' );
		if ( '' === $type || empty( $check['ext'] ) ) {
			return new \WP_Error( 'ys_mcp_type_not_allowed', '這個網站不允許上傳這種檔案，或副檔名和檔案內容不符（.' . $ext . '）。' );
		}
		if ( ! empty( $check['proper_filename'] ) ) {
			$filename = (string) $check['proper_filename'];
		}
		if ( ! in_array( $type, get_allowed_mime_types(), true ) ) {
			return new \WP_Error( 'ys_mcp_type_not_allowed', '這個網站不允許上傳 ' . $type . '。' );
		}
		if ( 0 === strpos( $type, 'image/' ) ) {
			$real = wp_get_image_mime( $tmp );
			if ( ! $real || $real !== $type ) {
				return new \WP_Error( 'ys_mcp_not_image', '檔案內容不是有效的圖片（' . $type . '）。' );
			}
		}
		return [
			'filename' => $filename,
			'type'     => $type,
			'warnings' => [],
		];
	}

	/**
	 * 內容含 PHP 標記就拒收。
	 *
	 * @param string $tmp  檔案。
	 * @param bool   $text 是否文字檔（<?= 整份查）。
	 * @return true|\WP_Error
	 */
	private static function php_check( string $tmp, bool $text ) {
		$handle = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- 本機暫存檔
		if ( ! $handle ) {
			return new \WP_Error( 'ys_mcp_temp_failed', '讀不到暫存檔。' );
		}
		$offset = 0;
		$tail   = '';
		$found  = false;
		while ( ! feof( $handle ) ) {
			$chunk = (string) fread( $handle, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$data  = $tail . $chunk;
			if ( false !== stripos( $data, '<?php' ) ) {
				$found = true;
				break;
			}
			if ( $text ? false !== strpos( $data, '<?=' ) : ( $offset < self::SHORT_TAG_SCAN_BYTES && 1 === preg_match( self::SHORT_TAG_CODE, substr( $data, 0, self::SHORT_TAG_SCAN_BYTES - $offset + strlen( $tail ) ) ) ) ) {
				$found = true;
				break;
			}
			$offset += strlen( $chunk );
			$tail    = substr( $data, -16 );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $found ? new \WP_Error( 'ys_mcp_php_in_file', '檔案內容含 PHP 程式標記（<?php 或 <?=），已拒收。' ) : true;
	}

	/**
	 * 依圖片內容判斷的副檔名（不是 WordPress 認得的圖片回空字串）。
	 *
	 * @param string $path 檔案。
	 */
	private static function image_extension( string $path ): string {
		$mime = function_exists( 'wp_get_image_mime' ) ? (string) wp_get_image_mime( $path ) : '';
		if ( '' === $mime ) {
			return '';
		}
		$ext = function_exists( 'wp_get_default_extension_for_mime_type' ) ? (string) wp_get_default_extension_for_mime_type( $mime ) : '';
		return preg_match( '/^[a-z0-9]{2,5}$/', $ext ) ? $ext : '';
	}

	/**
	 * 從網址取檔名。
	 *
	 * @param string $url 網址。
	 */
	public static function filename_from_url( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$name = sanitize_file_name( wp_basename( rawurldecode( $path ) ) );
		return '' !== $name ? $name : 'download';
	}

	/** 載入只有後台才有的上傳函式（REST 請求時沒有）。 */
	public static function load_helpers(): void {
		if ( ! function_exists( 'wp_handle_sideload' ) || ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
	}

	/**
	 * 太大的錯誤。
	 *
	 * @param int $actual 實際大小。
	 * @param int $max    上限。
	 */
	private static function too_large( int $actual, int $max ): \WP_Error {
		return new \WP_Error( 'ys_mcp_file_too_large', '檔案超過上限（' . size_format( max( 0, $actual ) ) . '，上限 ' . size_format( $max ) . '；設定頁可調整，另受伺服器上傳上限限制）。' );
	}

	/**
	 * 不准連的錯誤（不透露那個位址有沒有東西在聽）。
	 *
	 * @param string $host 主機。
	 */
	private static function internal_error( string $host ): \WP_Error {
		return new \WP_Error( 'ys_mcp_address_not_permitted', '不能從「' . mb_substr( $host, 0, 100 ) . '」下載：只收公開網路上的網址，網站不能被拿來連內部網路的服務。' );
	}
}
