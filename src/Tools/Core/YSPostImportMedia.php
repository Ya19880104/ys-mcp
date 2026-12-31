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
 * - 內文：找出 ‹img src› 的外部網址（不是本站），每列最多 MAX_CONTENT_IMAGES 張，下載後只換「值整個等於這個網址」的地方：
 *   HTML 屬性 src、href、srcset 裡的候選網址（屬性值先解碼，&amp;、&#038; 寫法都對得到），以及區塊屬性 JSON 裡的字串值
 *  （逐個字串 JSON 解碼後比對，&、-- 寫成 Unicode 跳脫、斜線前加反斜線的寫法都對得到；例 core/cover 的 url）。不做整篇的子字串替換（內文文字、
 *   較長網址的前段不會被換）。換過 src 的 ‹img› 拿掉 srcset、sizes（指向外站的其他尺寸）。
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
			return __( '網址太長。', 'ys-mcp' );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return __( '不是完整的網址（要有 https:// 與主機）。', 'ys-mcp' );
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return __( '只能從 http 或 https 下載。', 'ys-mcp' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return __( '網址不能帶帳號密碼。', 'ys-mcp' );
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		if ( ! in_array( $port, YSMediaUploader::ALLOWED_PORTS, true ) ) {
			return __( '只能從標準網頁埠（80、443）下載。', 'ys-mcp' );
		}
		$host = strtolower( trim( (string) $parts['host'], '[]' ) );
		if ( self::is_own_host( $host ) ) {
			return '';
		}
		if ( in_array( $host, YSMediaUploader::BLOCKED_HOSTS, true ) ) {
			return __( '只收公開網路上的網址（內部網路與雲端 metadata 位址一律拒絕）。', 'ys-mcp' );
		}
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return YSMediaUploader::is_blocked_ip( $host ) ? __( '只收公開網路上的網址（內部網路與保留位址一律拒絕）。', 'ys-mcp' ) : '';
		}
		return YSMediaUploader::is_plausible_public_hostname( $host ) ? '' : sprintf( /* translators: %s: 主機 */ __( '只收公開網路上的網址（「%s」不像公開網域）。', 'ys-mcp' ), mb_substr( $host, 0, 60 ) );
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
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND BINARY m.meta_key = %s AND m.meta_value = %s AND p.post_type = 'attachment' ORDER BY m.post_id DESC LIMIT 50",
				self::SOURCE_META,
				self::SOURCE_META,
				$url
			)
		);
		// 資料庫的定序不分大小寫、全形與重音的變形也算相等：meta key 用 BINARY 比對，網址（路徑分大小寫）逐字核對，新的優先。
		foreach ( (array) $rows as $row ) {
			$id = isset( $row->post_id ) ? (int) $row->post_id : 0;
			if ( $id > 0 && $url === (string) ( $row->meta_value ?? '' ) && wp_attachment_is_image( $id ) ) {
				return $id;
			}
		}
		return 0;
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

	/** 區塊開頭註解（同 WP_Block_Parser 的寫法）：第 1 組＝屬性 JSON（含結尾空白）。 */
	private const BLOCK_OPENER = '#<!--\s+wp:(?:[a-z][a-z0-9_-]*/)?[a-z][a-z0-9_-]*\s+({(?:(?:[^}]+|}+(?=})|(?!}\s+/?-->).)*+)?}\s+)/?-->#s';

	/** JSON 字串字面值。 */
	private const JSON_STRING = '/"(?:[^"\\\\]|\\\\.)*"/s';

	/**
	 * 把內文裡的舊網址換成新網址：只換「值整個等於舊網址」的 HTML 屬性（src、href、srcset 的候選網址）與區塊屬性 JSON 字串值；
	 * 換過 src 的 ‹img› 拿掉 srcset、sizes。
	 *
	 * @param string                $content 內文。
	 * @param array<string, string> $map     舊網址（解碼後的原樣）=> 新網址。
	 */
	public static function replace_urls( string $content, array $map ): string {
		$map = array_filter(
			$map,
			static fn( $new, $old ): bool => '' !== (string) $old && is_string( $new ) && '' !== $new,
			ARRAY_FILTER_USE_BOTH
		);
		if ( [] === $map || '' === $content ) {
			return $content;
		}
		return self::replace_in_tags( self::replace_in_block_attrs( $content, $map ), $map );
	}

	/**
	 * HTML 屬性：src、href 整個值相等才換；srcset 逐個候選網址比；換過 src 的 ‹img› 拿掉 srcset、sizes。
	 *
	 * @param string                $content 內文。
	 * @param array<string, string> $map     舊 => 新。
	 */
	private static function replace_in_tags( string $content, array $map ): string {
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) || false === strpos( $content, '<' ) ) {
			return $content;
		}
		$p       = new \WP_HTML_Tag_Processor( $content );
		$changed = false;
		while ( $p->next_tag() ) {
			$src_done = false;
			foreach ( [ 'src', 'href' ] as $attr ) {
				$value = $p->get_attribute( $attr );
				if ( is_string( $value ) && isset( $map[ trim( $value ) ] ) ) {
					$p->set_attribute( $attr, $map[ trim( $value ) ] );
					$changed  = true;
					$src_done = $src_done || 'src' === $attr;
				}
			}
			if ( $src_done && 'IMG' === $p->get_tag() ) {
				foreach ( [ 'srcset', 'sizes' ] as $attr ) {
					if ( null !== $p->get_attribute( $attr ) ) {
						$p->remove_attribute( $attr );
					}
				}
				continue;
			}
			$srcset = $p->get_attribute( 'srcset' );
			if ( is_string( $srcset ) && '' !== trim( $srcset ) ) {
				$new = self::replace_in_srcset( $srcset, $map );
				if ( $new !== $srcset ) {
					$p->set_attribute( 'srcset', $new );
					$changed = true;
				}
			}
		}
		return $changed ? $p->get_updated_html() : $content;
	}

	/**
	 * srcset 的候選網址（「網址 描述」以逗號分隔）整個相等才換；沒有換到就原樣回傳。
	 *
	 * @param string                $srcset 屬性值（已解碼）。
	 * @param array<string, string> $map    舊 => 新。
	 */
	private static function replace_in_srcset( string $srcset, array $map ): string {
		$items = explode( ',', $srcset );
		$hit   = false;
		foreach ( $items as $n => $item ) {
			$parts = preg_split( '/\s+/', trim( $item ), 2 );
			$url   = is_array( $parts ) ? (string) ( $parts[0] ?? '' ) : '';
			if ( '' !== $url && isset( $map[ $url ] ) ) {
				$items[ $n ] = $map[ $url ] . ( isset( $parts[1] ) && '' !== $parts[1] ? ' ' . $parts[1] : '' );
				$hit         = true;
			} else {
				$items[ $n ] = trim( $item );
			}
		}
		return $hit ? implode( ', ', $items ) : $srcset;
	}

	/**
	 * 區塊屬性 JSON：逐個字串字面值 JSON 解碼，整個等於舊網址才換；新值照 serialize_block_attributes 的跳脫寫法，
	 * 原本斜線有跳脫的照樣跳脫。
	 *
	 * @param string                $content 內文。
	 * @param array<string, string> $map     舊 => 新。
	 */
	private static function replace_in_block_attrs( string $content, array $map ): string {
		if ( false === strpos( $content, '<!-- wp:' ) ) {
			return $content;
		}
		$out = preg_replace_callback(
			self::BLOCK_OPENER,
			static function ( array $m ) use ( $map ): string {
				$attrs = $m[1];
				$fixed = preg_replace_callback(
					self::JSON_STRING,
					static function ( array $s ) use ( $map ): string {
						$value = json_decode( $s[0] );
						if ( ! is_string( $value ) || ! isset( $map[ $value ] ) ) {
							return $s[0];
						}
						return self::json_string( $map[ $value ], false !== strpos( $s[0], '\\/' ) );
					},
					$attrs
				);
				return is_string( $fixed ) && $fixed !== $attrs ? str_replace( $attrs, $fixed, $m[0] ) : $m[0];
			},
			$content
		);
		return is_string( $out ) ? $out : $content;
	}

	/**
	 * 一個字串在區塊屬性 JSON 裡的寫法（同 serialize_block_attributes：斜線不跳脫，-- < > & 寫成 Unicode 跳脫）。
	 *
	 * @param string $value        字串。
	 * @param bool   $escape_slash 斜線前面加反斜線（原本的寫法有跳脫時）。
	 */
	private static function json_string( string $value, bool $escape_slash ): string {
		$bs   = '\\';
		$json = (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$json = strtr(
			$json,
			[
				'--' => $bs . 'u002d' . $bs . 'u002d',
				'<'  => $bs . 'u003c',
				'>'  => $bs . 'u003e',
				'&'  => $bs . 'u0026',
			]
		);
		return $escape_slash ? str_replace( '/', $bs . '/', $json ) : $json;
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
