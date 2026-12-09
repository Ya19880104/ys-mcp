<?php
/**
 * posts-import：主圖與內文圖片下載（1.4.0）
 *
 * 下載一律走核心的 YSMediaUploader::from_url()（同 media-sideload 的 SSRF 安全抓取：只收 http／https、埠 80／443、
 * 擋內網與保留位址、DNS 釘位址與連線後核對、轉址每一跳重驗、大小與類型檢查），這裡只多做：
 * - 只收圖片（require_image）；
 * - 同一個網址只下載一次：這一批的快取，加上附件的 _ys_mcp_source_url（之前的批次下載過就沿用，續跑不會重複下載）；
 * - 時間預算：每張圖下載前看剩多少時間，用完就回 ys_mcp_import_time_budget（呼叫端把這一列還原、標成未處理）；
 *   下載期間用 http_request_args 把逾時壓在剩下的時間內（最少 3 秒）；
 * - 內文：找出 ‹img src› 的外部網址（不是本站），每列最多 MAX_CONTENT_IMAGES 張，下載後把內文裡同一個網址
 *  （含 &amp; 寫法與區塊屬性 JSON 的寫法，例 core/cover 的 url）換成本站網址，換過的 ‹img› 拿掉 srcset、sizes（指向外站的其他尺寸）。
 *   內文圖下載失敗或被擋：保留原網址、回警告（文章照樣寫入）；主圖失敗由呼叫端當成這一列失敗。
 * - 某一列失敗還原：刪掉這一列新下載的附件（forget）；成功：附加到文章（attach，只動沒有上層的附件）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

defined( 'ABSPATH' ) || exit;

final class YSPostImportMedia {

	/** 每列最多下載幾張內文圖。 */
	public const MAX_CONTENT_IMAGES = 10;

	/** 附件上記下載來源網址的 meta。 */
	public const SOURCE_META = '_ys_mcp_source_url';

	/** 時間預算用完的錯誤碼。 */
	public const BUDGET_CODE = 'ys_mcp_import_time_budget';

	/** 下載逾時的下限（秒）。 */
	private const MIN_TIMEOUT = 3;

	/** @var array<string, int> 這一批：網址 => 附件 ID。 */
	private static array $cache = [];

	/** @var float 這一批的截止時間（microtime；0＝不限）。 */
	private static float $deadline = 0.0;

	/**
	 * 開始一批。
	 *
	 * @param float $deadline 截止時間（microtime( true ) 的值；0＝不限）。
	 */
	public static function reset( float $deadline ): void {
		self::$cache    = [];
		self::$deadline = $deadline;
	}

	/** 剩下幾秒（不限時回 PHP_FLOAT_MAX）。 */
	public static function remaining(): float {
		return self::$deadline > 0 ? self::$deadline - microtime( true ) : PHP_FLOAT_MAX;
	}

	/**
	 * 網址的靜態檢查（核准前驗證用；不查 DNS，完整檢查在下載時由 YSMediaUploader 做）：
	 * http／https、埠 80／443、不帶帳號密碼、主機像公開網域或是公開位址。沒問題回空字串。
	 *
	 * @param string $url 網址。
	 */
	public static function static_url_error( string $url ): string {
		$url = trim( $url );
		if ( strlen( $url ) > 2048 ) {
			return '網址太長。';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '不是完整的網址（要有 https:// 與主機）。';
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return '只能從 http 或 https 下載。';
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '網址不能帶帳號密碼。';
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		if ( ! in_array( $port, YSMediaUploader::ALLOWED_PORTS, true ) ) {
			return '只能從標準網頁埠（80、443）下載。';
		}
		$host = strtolower( trim( (string) $parts['host'], '[]' ) );
		if ( self::is_own_host( $host ) ) {
			return '';
		}
		if ( in_array( $host, YSMediaUploader::BLOCKED_HOSTS, true ) ) {
			return '只收公開網路上的網址（內部網路與雲端 metadata 位址一律拒絕）。';
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return YSMediaUploader::is_blocked_ip( $host ) ? '只收公開網路上的網址（內部網路與保留位址一律拒絕）。' : '';
		}
		return YSMediaUploader::is_plausible_public_hostname( $host ) ? '' : '只收公開網路上的網址（「' . mb_substr( $host, 0, 60 ) . '」不像公開網域）。';
	}

	/**
	 * 主機是不是本站（home 或 siteurl 的主機）。
	 *
	 * @param string $host 小寫主機。
	 */
	public static function is_own_host( string $host ): bool {
		foreach ( [ home_url( '/' ), site_url( '/' ) ] as $own ) {
			if ( '' !== $host && strtolower( (string) wp_parse_url( $own, PHP_URL_HOST ) ) === $host ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 內文裡要下載的外部圖片（只讀）：‹img src› 是 http(s)（或 // 開頭）而且不是本站的，去重；前 MAX_CONTENT_IMAGES 張。
	 *
	 * @param string $content 內文。
	 * @return array{urls: string[], extra: string[]} urls＝要下載的（原樣字串）；extra＝超過上限沒下載的。
	 */
	public static function content_images( string $content ): array {
		$found = [];
		if ( '' === $content || false === stripos( $content, '<img' ) || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return [ 'urls' => [], 'extra' => [] ];
		}
		$p = new \WP_HTML_Tag_Processor( $content );
		while ( $p->next_tag( 'img' ) ) {
			$src = $p->get_attribute( 'src' );
			if ( ! is_string( $src ) ) {
				continue;
			}
			$src = trim( $src );
			if ( ! self::is_external( $src ) ) {
				continue;
			}
			$found[ $src ] = true;
		}
		$all = array_keys( $found );
		return [
			'urls'  => array_slice( $all, 0, self::MAX_CONTENT_IMAGES ),
			'extra' => array_slice( $all, self::MAX_CONTENT_IMAGES ),
		];
	}

	/**
	 * 是不是要下載的外部網址（http、https、// 開頭，主機不是本站）。
	 *
	 * @param string $src 網址。
	 */
	private static function is_external( string $src ): bool {
		if ( 0 === strpos( $src, '//' ) ) {
			$src = 'https:' . $src;
		}
		if ( ! preg_match( '#^https?://#i', $src ) ) {
			return false;
		}
		$host = strtolower( trim( (string) wp_parse_url( $src, PHP_URL_HOST ), '[]' ) );
		return '' !== $host && ! self::is_own_host( $host );
	}

	/**
	 * 取得一張圖：這一批下載過、或之前的批次下載過（_ys_mcp_source_url）就沿用，否則下載。
	 *
	 * @param string               $url     網址（// 開頭當 https）。
	 * @param array<string, mixed> $fields  alt、title（只用在新下載的）。
	 * @param int[]                $created 這一列新下載的附件（傳參考，會加進去）。
	 * @return array{id: int, url: string, reused: bool}|\WP_Error
	 */
	public static function obtain( string $url, array $fields, array &$created ) {
		$fetch_url = 0 === strpos( $url, '//' ) ? 'https:' . $url : $url;
		if ( isset( self::$cache[ $url ] ) && wp_attachment_is_image( self::$cache[ $url ] ) ) {
			return [
				'id'     => self::$cache[ $url ],
				'url'    => (string) wp_get_attachment_url( self::$cache[ $url ] ),
				'reused' => true,
			];
		}
		$previous = self::find_by_source( $url );
		if ( $previous > 0 ) {
			self::$cache[ $url ] = $previous;
			return [
				'id'     => $previous,
				'url'    => (string) wp_get_attachment_url( $previous ),
				'reused' => true,
			];
		}
		$left = self::remaining();
		if ( $left <= 0 ) {
			return new \WP_Error( self::BUDGET_CODE, '時間預算用完，沒有下載 ' . mb_substr( $url, 0, 200 ) . '。' );
		}
		$cap = static function ( $args ) use ( $left ) {
			if ( is_array( $args ) && $left < PHP_FLOAT_MAX ) {
				$args['timeout'] = (int) max( self::MIN_TIMEOUT, min( (float) ( $args['timeout'] ?? YSMediaUploader::FETCH_TIMEOUT ), ceil( $left ) ) );
			}
			return $args;
		};
		add_filter( 'http_request_args', $cap, PHP_INT_MAX );
		try {
			$result = YSMediaUploader::from_url(
				$fetch_url,
				'',
				[
					'require_image' => true,
					'alt'           => isset( $fields['alt'] ) && is_scalar( $fields['alt'] ) ? (string) $fields['alt'] : '',
					'title'         => isset( $fields['title'] ) && is_scalar( $fields['title'] ) ? (string) $fields['title'] : '',
				]
			);
		} finally {
			remove_filter( 'http_request_args', $cap, PHP_INT_MAX );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$id = (int) ( $result['id'] ?? 0 );
		if ( $id <= 0 ) {
			return new \WP_Error( 'ys_mcp_upload_failed', '下載後沒有建立媒體：' . mb_substr( $url, 0, 200 ) );
		}
		update_post_meta( $id, self::SOURCE_META, wp_slash( $url ) );
		self::$cache[ $url ] = $id;
		$created[]           = $id;
		return [
			'id'     => $id,
			'url'    => (string) wp_get_attachment_url( $id ),
			'reused' => false,
		];
	}

	/**
	 * 之前下載過同一個網址的圖片附件（_ys_mcp_source_url）；沒有回 0。
	 *
	 * @param string $url 網址。
	 */
	public static function find_by_source( string $url ): int {
		global $wpdb;
		$id = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type = 'attachment' ORDER BY m.post_id DESC LIMIT 1",
				self::SOURCE_META,
				$url
			)
		);
		return $id > 0 && wp_attachment_is_image( $id ) ? $id : 0;
	}

	/**
	 * 下載內文圖片並換網址。時間預算用完回 WP_Error（呼叫端還原這一列）；單張失敗只回警告、保留原網址。
	 *
	 * @param string   $content  內文。
	 * @param int[]    $created  這一列新下載的附件（傳參考）。
	 * @param string[] $warnings 警告（傳參考）。
	 * @return array{content: string, downloaded: int, reused: int, failed: int}|\WP_Error
	 */
	public static function localize_content( string $content, array &$created, array &$warnings ) {
		$plan = self::content_images( $content );
		$map  = [];
		$out  = [
			'content'    => $content,
			'downloaded' => 0,
			'reused'     => 0,
			'failed'     => 0,
		];
		foreach ( $plan['urls'] as $url ) {
			$static = self::static_url_error( 0 === strpos( $url, '//' ) ? 'https:' . $url : $url );
			if ( '' !== $static ) {
				++$out['failed'];
				$warnings[] = 'content_image_skipped：' . mb_substr( $url, 0, 200 ) . ' 沒有下載（' . $static . '），內文保留原網址。';
				continue;
			}
			$got = self::obtain( $url, [], $created );
			if ( is_wp_error( $got ) ) {
				if ( self::BUDGET_CODE === $got->get_error_code() ) {
					return $got;
				}
				++$out['failed'];
				$warnings[] = 'content_image_failed：' . mb_substr( $url, 0, 200 ) . ' 下載失敗（' . $got->get_error_code() . '：' . $got->get_error_message() . '），內文保留原網址。';
				continue;
			}
			$got['reused'] ? ++$out['reused'] : ++$out['downloaded'];
			$map[ $url ] = $got['url'];
		}
		if ( [] !== $plan['extra'] ) {
			$warnings[] = 'content_images_limit：內文有 ' . ( count( $plan['urls'] ) + count( $plan['extra'] ) ) . ' 張外部圖片，每列只下載前 ' . self::MAX_CONTENT_IMAGES . ' 張；其餘保留原網址（' . implode( '、', array_map( static fn( $u ) => mb_substr( $u, 0, 120 ), array_slice( $plan['extra'], 0, 5 ) ) ) . ( count( $plan['extra'] ) > 5 ? '…' : '' ) . '）。';
		}
		if ( [] === $map ) {
			return $out;
		}
		$out['content'] = self::replace_urls( $content, $map );
		return $out;
	}

	/**
	 * 把內文裡的舊網址換成新網址（原樣、&amp; 寫法、區塊屬性 JSON 寫法），換過的 ‹img› 拿掉 srcset、sizes。
	 *
	 * @param string                $content 內文。
	 * @param array<string, string> $map     舊網址 => 新網址。
	 */
	public static function replace_urls( string $content, array $map ): string {
		$pairs = [];
		foreach ( $map as $old => $new ) {
			$pairs[ $old ] = $new;
			$amp_old       = str_replace( '&', '&amp;', $old );
			if ( $amp_old !== $old ) {
				$pairs[ $amp_old ] = str_replace( '&', '&amp;', $new );
			}
			foreach ( [ false, true ] as $escape_slash ) {
				foreach ( [ false, true ] as $hex_amp ) {
					$json_old = self::json_form( $old, $escape_slash, $hex_amp );
					if ( $json_old !== $old ) {
						$pairs[ $json_old ] = self::json_form( $new, $escape_slash, $hex_amp );
					}
				}
			}
		}
		// 長的先換（避免短網址是長網址的前段時換壞）。
		uksort( $pairs, static fn( $a, $b ) => strlen( (string) $b ) <=> strlen( (string) $a ) );
		$content = strtr( $content, $pairs );
		$local   = array_flip( array_values( $map ) );
		$p       = new \WP_HTML_Tag_Processor( $content );
		$changed = false;
		while ( $p->next_tag( 'img' ) ) {
			$src = $p->get_attribute( 'src' );
			if ( is_string( $src ) && isset( $local[ trim( $src ) ] ) ) {
				foreach ( [ 'srcset', 'sizes' ] as $attr ) {
					if ( null !== $p->get_attribute( $attr ) ) {
						$p->remove_attribute( $attr );
						$changed = true;
					}
				}
			}
		}
		return $changed ? $p->get_updated_html() : $content;
	}

	/**
	 * 網址在區塊屬性 JSON 裡的寫法。
	 *
	 * serialize_block_attributes 把 & 寫成 Unicode 跳脫、斜線不跳脫；手寫或其他工具產生的 JSON
	 * 可能斜線寫成反斜線加斜線、& 保留原樣，四種組合都換。
	 *
	 * @param string $url          網址。
	 * @param bool   $escape_slash 斜線前面加反斜線。
	 * @param bool   $hex_amp      & 寫成 Unicode 跳脫。
	 */
	private static function json_form( string $url, bool $escape_slash, bool $hex_amp ): string {
		if ( $hex_amp ) {
			$url = str_replace( '&', '\\u0026', $url );
		}
		return $escape_slash ? str_replace( '/', '\\/', $url ) : $url;
	}

	/**
	 * 列失敗還原：刪掉這一列新下載的附件、從快取拿掉。
	 *
	 * @param int[] $created 這一列新下載的附件。
	 */
	public static function forget( array $created ): void {
		foreach ( $created as $id ) {
			foreach ( self::$cache as $url => $cached ) {
				if ( $cached === (int) $id ) {
					unset( self::$cache[ $url ] );
				}
			}
			if ( 'attachment' === get_post_type( (int) $id ) ) {
				wp_delete_attachment( (int) $id, true );
			}
		}
	}

	/**
	 * 這一列新下載的附件附加到文章（只動還沒有上層的）。
	 *
	 * @param int[] $created 附件。
	 * @param int   $post_id 文章。
	 */
	public static function attach( array $created, int $post_id ): void {
		foreach ( array_unique( array_map( 'intval', $created ) ) as $id ) {
			$att = get_post( $id );
			if ( $att instanceof \WP_Post && 'attachment' === $att->post_type && 0 === (int) $att->post_parent ) {
				wp_update_post(
					[
						'ID'          => $id,
						'post_parent' => $post_id,
					]
				);
			}
		}
	}
}
