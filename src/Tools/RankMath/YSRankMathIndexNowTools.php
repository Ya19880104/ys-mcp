<?php
/**
 * rankmath：即時索引（Rank Math 的 Instant Indexing 模組，IndexNow，1.3.0）
 *
 * 工具：rankmath-indexnow-submit（寫；一律要網站管理員核准）。只在 Rank Math 的 Instant Indexing 模組開著時註冊。
 * 由 YSRankMathRedirectTools::definitions() 帶入（同一份 W3 工具）。
 *
 * 送出一律用 Rank Math 自己的程式（與 Rank Math 1.0.283 原始碼核對）：\RankMath\Instant_Indexing\Api::get()->submit( $urls, true )，
 * 跟 Rank Math 後台「Submit URLs」一樣送到 IndexNow，送完 Rank Math 會記在它自己的送出紀錄（rank_math_indexnow_log）。
 * 只收本站網址（主機、連接埠一樣，在網站路徑底下）、一次最多 100 筆。
 * 金鑰：只檢查有沒有設定，金鑰本身與金鑰檔網址（keyLocation）一律不出現在輸出、預覽或錯誤訊息裡。
 * 權限：Rank Math 的 rank_math_general（同 Rank Math 即時索引 REST 的 has_cap( 'general' )）。
 *
 * @package YangSheep\MCP\Tools\RankMath
 */

namespace YangSheep\MCP\Tools\RankMath;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSRankMathIndexNowTools {

	/** 一次最多送幾個網址。 */
	public const MAX_URLS = 100;

	/** 網址長度上限。 */
	private const MAX_URL = 2000;

	/** Rank Math 即時索引的權限。 */
	private const CAP = 'rank_math_general';

	/* ───────────── 定義 ───────────── */

	/**
	 * 即時索引工具（模組沒開回空陣列）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definitions(): array {
		if ( ! YSRankMathPack::module_active( 'instant-indexing' ) ) {
			return [];
		}
		return [
			'indexnow-submit' => [
				'label'           => '送出即時索引（IndexNow）',
				'description'     => '用 Rank Math 的即時索引（IndexNow）通知 Bing、Yandex 等搜尋引擎「這些網址有更新」，請它們盡快來抓。只收本站網址（https://本站/…），一次最多 ' . self::MAX_URLS . ' 個（重複的會合併）。一律要網站管理員核准。送出後 Rank Math 會記在它的送出紀錄裡。Google 不吃 IndexNow；noindex 的頁面送了也不會被收錄（回應會提醒）。',
				'risk'            => YSAbilityPolicy::RISK_WRITE,
				'capability'      => self::CAP,
				'always_approval' => true,
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'urls' => [
							'type'        => 'array',
							'items'       => [ 'type' => 'string', 'maxLength' => self::MAX_URL ],
							'minItems'    => 1,
							'maxItems'    => self::MAX_URLS,
							'description' => '本站的完整網址（https:// 開頭）。',
						],
					],
					'required'             => [ 'urls' ],
					'additionalProperties' => false,
				],
				'execute'         => [ self::class, 'submit' ],
				'permission'      => [ self::class, 'can_submit' ],
				'validate'        => [ self::class, 'validate_submit' ],
				'preview'         => [ self::class, 'preview_submit' ],
			],
		];
	}

	/**
	 * rank_math_general。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function can_submit( $input = null ) {
		unset( $input );
		return YSPermission::cap( self::CAP, '用 Rank Math 送出即時索引' );
	}

	/* ───────────── 送出 ───────────── */

	/**
	 * 核准前驗證。
	 *
	 * @param mixed $input 輸入。
	 * @return true|\WP_Error
	 */
	public static function validate_submit( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		return is_wp_error( $plan ) ? $plan : true;
	}

	/**
	 * 核准單預覽：要送的每個網址。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>
	 */
	public static function preview_submit( $input = null ): array {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return [
				'summary'  => __( '送出即時索引（輸入有誤，執行時會被拒絕）', 'ys-mcp' ),
				'rows'     => [],
				'warnings' => [ $plan->get_error_message() ],
			];
		}
		$rows = [];
		foreach ( $plan['urls'] as $i => $url ) {
			if ( $i >= 59 ) {
				$rows[] = [
					'label' => '…',
					'value' => sprintf( /* translators: %s: 幾個 */ __( '另外 %s 個網址', 'ys-mcp' ), count( $plan['urls'] ) - 59 ),
				];
				break;
			}
			$rows[] = [
				'label' => sprintf( /* translators: %s: 第幾個 */ __( '網址 %s', 'ys-mcp' ), $i + 1 ),
				'value' => $url,
				'tone'  => isset( $plan['noindex'][ $url ] ) ? 'warning' : 'normal',
			];
		}
		return [
			'summary'  => sprintf( /* translators: %s: 幾個 */ __( '用 Rank Math 的 IndexNow 送出 %s 個網址給搜尋引擎', 'ys-mcp' ), count( $plan['urls'] ) ),
			'rows'     => $rows,
			'warnings' => array_merge( [ __( '送出後無法撤回；同一批網址短時間內重複送，搜尋引擎可能回 429（太頻繁）。', 'ys-mcp' ) ], $plan['warn'] ),
		];
	}

	/**
	 * rankmath-indexnow-submit。
	 *
	 * @param mixed $input 輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function submit( $input = null ) {
		$plan = self::plan( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$api = \RankMath\Instant_Indexing\Api::get();
		$ok  = (bool) $api->submit( $plan['urls'], true );
		$out = [
			'success'       => $ok,
			'response_code' => (int) $api->get_response_code(),
			'submitted'     => count( $plan['urls'] ),
			'urls'          => $plan['urls'],
			'warnings'      => $plan['warn'],
		];
		if ( ! $ok ) {
			$error = self::redact( (string) $api->get_error(), $api );
			return new \WP_Error(
				'ys_mcp_rm_indexnow_failed',
				'IndexNow 沒有收下（' . ( $out['response_code'] > 0 ? 'HTTP ' . $out['response_code'] : '連線失敗' ) . ( '' !== $error ? '：' . $error : '' ) . '）。403＝金鑰驗證失敗（金鑰檔讀不到）、422＝網址不屬於這個網站、429＝送太頻繁。Rank Math 已把這次記在它的送出紀錄裡。',
				[ 'response_code' => $out['response_code'] ]
			);
		}
		$out['message'] = '已用 IndexNow 送出 ' . $out['submitted'] . ' 個網址（HTTP ' . $out['response_code'] . '）。搜尋引擎什麼時候來抓由它們決定。';
		return $out;
	}

	/**
	 * 檢查網址與金鑰（只讀）。
	 *
	 * @param array<string, mixed> $input 輸入。
	 * @return array{urls: string[], warn: string[], noindex: array<string, bool>}|\WP_Error
	 */
	private static function plan( array $input ) {
		if ( ! class_exists( '\RankMath\Instant_Indexing\Api' ) ) {
			return new \WP_Error( 'ys_mcp_rm_indexnow_unavailable', '這個版本的 Rank Math 沒有即時索引的程式。' );
		}
		if ( ! YSRankMathPack::module_active( 'instant-indexing' ) ) {
			return new \WP_Error( 'ys_mcp_rm_module_off', 'Rank Math 的 Instant Indexing（即時索引）模組沒有開。' );
		}
		$raw = $input['urls'] ?? null;
		if ( ! is_array( $raw ) || [] === $raw ) {
			return new \WP_Error( 'ys_mcp_rm_indexnow_urls', 'urls 要是至少一個網址的陣列。' );
		}
		if ( count( $raw ) > self::MAX_URLS ) {
			return new \WP_Error( 'ys_mcp_rm_indexnow_urls', '一次最多送 ' . self::MAX_URLS . ' 個網址。' );
		}
		$urls = [];
		foreach ( array_values( $raw ) as $i => $item ) {
			$url = is_string( $item ) ? self::own_url( $item ) : null;
			if ( null === $url ) {
				return new \WP_Error( 'ys_mcp_rm_indexnow_foreign', '第 ' . ( $i + 1 ) . ' 個網址「' . ( is_string( $item ) ? mb_substr( $item, 0, 120 ) : '' ) . '」不是本站的完整網址（要 https:// 開頭、主機與本站相同、在網站路徑底下，不能帶帳號密碼）。IndexNow 只能送自己網站的網址。' );
			}
			$urls[ $url ] = true;
		}
		$urls = array_keys( $urls );
		if ( '' === (string) \RankMath\Instant_Indexing\Api::get()->get_key() ) {
			return new \WP_Error( 'ys_mcp_rm_indexnow_no_key', 'Rank Math 的 IndexNow 金鑰還沒設定。請到 Rank Math → 一般設定 → Instant Indexing 產生金鑰（API Key），再重試。' );
		}
		$warn    = [];
		$noindex = [];
		if ( class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'is_post_indexable' ) ) {
			foreach ( $urls as $url ) {
				$post_id = url_to_postid( $url );
				if ( $post_id > 0 && ! \RankMath\Helper::is_post_indexable( $post_id ) ) {
					$noindex[ $url ] = true;
				}
			}
		}
		if ( [] !== $noindex ) {
			$warn[] = sprintf(
				count( $noindex ) > 10
					/* translators: 1: 網址清單 2: 幾個 */
					? __( 'noindex：%1$s 等 %2$s 個 在 Rank Math 設成不讓搜尋引擎收錄，送了也不會被收。', 'ys-mcp' )
					/* translators: %1$s: 網址清單 */
					: __( 'noindex：%1$s 在 Rank Math 設成不讓搜尋引擎收錄，送了也不會被收。', 'ys-mcp' ),
				implode( __( '、', 'ys-mcp' ), array_slice( array_keys( $noindex ), 0, 10 ) ),
				count( $noindex )
			);
		}
		return [
			'urls'    => $urls,
			'warn'    => $warn,
			'noindex' => $noindex,
		];
	}

	/**
	 * 本站網址（正規化：scheme 用網站的、去掉 #）；不是本站回 null。
	 *
	 * @param string $raw 輸入。
	 */
	private static function own_url( string $raw ): ?string {
		$url = trim( $raw );
		if ( '' === $url || strlen( $url ) > self::MAX_URL || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) || ! preg_match( '#^https?://#i', $url ) ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || ! is_array( $home ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		if ( strtolower( (string) ( $parts['host'] ?? '' ) ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return null;
		}
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : null;
		$mine = isset( $home['port'] ) ? (int) $home['port'] : null;
		if ( $port !== $mine && ! ( null === $mine && $port === ( 'https' === strtolower( (string) $parts['scheme'] ) ? 443 : 80 ) ) ) {
			return null;
		}
		$path = (string) ( $parts['path'] ?? '/' );
		$base = rtrim( (string) ( $home['path'] ?? '' ), '/' );
		if ( '' !== $base && $path !== $base && 0 !== strpos( $path, $base . '/' ) ) {
			return null;
		}
		$clean = (string) ( $home['scheme'] ?? 'https' ) . '://' . (string) $home['host'] . ( null !== $mine ? ':' . $mine : '' ) . ( '' === $path ? '/' : $path ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		$clean = esc_url_raw( $clean, [ 'http', 'https' ] );
		return '' === $clean ? null : $clean;
	}

	/**
	 * 錯誤訊息裡如果出現金鑰或金鑰檔網址，換成 ***（IndexNow 的回應理論上不會帶，保險起見）。
	 *
	 * @param string                               $text 訊息。
	 * @param \RankMath\Instant_Indexing\Api $api  Rank Math 的 API。
	 */
	private static function redact( string $text, $api ): string {
		$key = (string) $api->get_key();
		if ( '' !== $key ) {
			$text = str_replace( [ (string) $api->get_key_location( 'ys_mcp_redact' ), $key ], '***', $text );
		}
		return mb_substr( wp_strip_all_tags( $text ), 0, 300 );
	}
}
