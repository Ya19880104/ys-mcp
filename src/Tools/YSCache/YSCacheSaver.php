<?php
/**
 * 真的存：像使用者在 YS CACHE 設定頁按「儲存」一樣
 *
 * 開設定頁拿它的 nonce → 重讀現值再檢查一次 → 送到 YS CACHE 自己的存檔動作 → 重讀，看存下來的跟要存的一不一樣。
 * YS CACHE 的檢查、清快取、wp-config.php 的處理全部照常，不直接寫它的資料表。只送一次；沒拿到回應就說結果要確認，不重送。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

use YangSheep\MCP\Tools\YSCart\YSCartAdminSession;

defined( 'ABSPATH' ) || exit;

final class YSCacheSaver {

	/** 結果不明時的下一步。 */
	private const UNSURE = '結果要確認：請先重讀 yscache-settings-get 看現在的值，不要直接重送。';

	/**
	 * 用綁定帳號的身分存。
	 *
	 * @param array<string, mixed> $input 工具的輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function save( array $input ) {
		$out = YSCartAdminSession::with(
			static fn( YSCartAdminSession $s ) => self::run( [ $s, 'get_follow' ], [ $s, 'post' ], static fn() => YSCacheEnv::site( true ), $input )
		);
		return is_wp_error( $out ) && 0 === strpos( (string) $out->get_error_code(), 'ys_mcp_yscart_' ) ? self::unreachable( str_replace( 'YS CART', 'YS CACHE', $out->get_error_message() ) ) : $out;
	}

	/**
	 * 存的步驟（開頁、送出、讀設定由外面給，測試時可以換掉）。
	 *
	 * @param callable             $get   function( string $url )：開後台頁，回 { code, body, location } 或 WP_Error。
	 * @param callable             $post  function( string $url, array $pairs, string $referer )：送出，回傳同上。
	 * @param callable             $site  function(): array|\WP_Error：重讀 YSCacheEnv::site()。
	 * @param array<string, mixed> $input 工具的輸入。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function run( callable $get, callable $post, callable $site, array $input ) {
		$page  = YSCacheEnv::page_url();
		$nonce = self::nonce( $get( $page ) );
		if ( is_wp_error( $nonce ) ) {
			return $nonce;
		}
		$plan = YSCachePlan::make( $site(), $input ); // 開頁花了時間，用剛讀到的設定再檢查一次，整組也用最新的。
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$reply = self::verdict(
			$post(
				admin_url( 'admin-ajax.php' ),
				[
					[ 'action', 'ys_cache_save' ],
					[ 'nonce', $nonce ],
					[ 'settings', (string) wp_json_encode( $plan['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ],
				],
				$page
			)
		);
		if ( is_wp_error( $reply ) ) {
			return $reply;
		}
		$after = $site();
		if ( is_wp_error( $after ) ) {
			return new \WP_Error( 'ys_mcp_yscache_uncertain', '內容已經送到 YS CACHE，但送完重讀設定時資料庫查詢失敗，不知道存成什麼。' . self::UNSURE );
		}
		return self::result( $plan, YSCacheFields::all( $after ), $reply );
	}

	/**
	 * 從設定頁拿 YS CACHE 的 nonce。
	 *
	 * @param mixed $res 開頁的回應。
	 * @return string|\WP_Error
	 */
	private static function nonce( $res ) {
		if ( is_wp_error( $res ) ) {
			return self::unreachable( '網站連不到自己的後台（loopback 請求失敗），請網站管理員到「工具 → 網站健康狀態」檢查「回送要求」。' );
		}
		if ( YSCartAdminSession::to_login( $res ) ) {
			return self::unreachable( '被轉回登入頁，可能有安全外掛限制登入或擋了網站連自己。' );
		}
		if ( 200 !== (int) $res['code'] ) {
			return self::unreachable( 'YS CACHE 設定頁打不開（HTTP ' . (int) $res['code'] . '）。綁定的帳號要是網站管理員，而且沒有外掛擋住這一頁。' );
		}
		if ( 1 !== preg_match( '/<[^<]*\bid="ys-cache-admin"[^<]*\bdata-nonce="([\w-]+)"/', (string) $res['body'], $hit ) ) {
			return self::update_needed();
		}
		return $hit[1];
	}

	/**
	 * 看懂存檔的回應。
	 *
	 * @param mixed $res 送出的回應。
	 * @return array<string, mixed>|\WP_Error 存好了回 YS CACHE 給的內容（message、results…）。
	 */
	private static function verdict( $res ) {
		if ( is_wp_error( $res ) ) {
			return 'ys_mcp_yscart_uncertain' === $res->get_error_code()
				? new \WP_Error( 'ys_mcp_yscache_uncertain', '內容已經送到 YS CACHE，但沒有等到回應，不知道有沒有存好。' . self::UNSURE )
				: self::unreachable( '網站連不到自己的後台（loopback 請求失敗），請網站管理員到「工具 → 網站健康狀態」檢查「回送要求」。' );
		}
		$code = (int) $res['code'];
		$body = trim( (string) $res['body'] );
		$at   = strpos( $body, '{"success":' ); // 前面可能有別的外掛印的 PHP 訊息。
		$json = false === $at ? null : json_decode( substr( $body, $at ), true );
		if ( is_array( $json ) && true === $json['success'] ) {
			return (array) ( $json['data'] ?? [] );
		}
		if ( is_array( $json ) && false === $json['success'] ) {
			$why = trim( (string) ( $json['data']['message'] ?? '' ) );
			return new \WP_Error( 'ys_mcp_yscache_refused', 'YS CACHE 沒有存：' . ( '' !== $why ? $why : 'HTTP ' . $code ) . ( $code >= 500 ? '（可能只存了一部分，請重讀 yscache-settings-get 確認現在的值。）' : '（設定沒有改。）' ) );
		}
		if ( '0' === $body ) {
			return self::update_needed();
		}
		if ( '-1' === $body || in_array( $code, [ 401, 403 ], true ) || YSCartAdminSession::to_login( $res ) ) {
			return self::unreachable( '後台沒有接受這次的登入身分，可能有安全外掛擋住。' );
		}
		return new \WP_Error( 'ys_mcp_yscache_uncertain', 'YS CACHE 沒有回傳存檔結果（HTTP ' . $code . '），不知道有沒有存好。' . self::UNSURE );
	}

	/**
	 * 後台進不去：沒有送出，或送了但沒有被接受。
	 *
	 * @param string $why 原因。
	 */
	private static function unreachable( string $why ): \WP_Error {
		return new \WP_Error( 'ys_mcp_yscache_unreachable', '沒辦法用 YS CACHE 後台存檔，設定沒有改。' . $why );
	}

	/** 這一版 YS CACHE 沒有存檔動作。 */
	private static function update_needed(): \WP_Error {
		return new \WP_Error( 'ys_mcp_yscache_update_needed', '這一版 YS CACHE 沒有 YS MCP 用的存檔方式，設定沒有改。請先更新 YS CACHE；要現在改，請使用者到後台：' . YSCacheEnv::page_url() );
	}

	/**
	 * 存好之後：存下的值、跟要存的差在哪裡、有沒有別的東西也變了。
	 *
	 * @param array<string, mixed>                $plan  計畫。
	 * @param array<string, array<string, mixed>> $after 重讀的每一格。
	 * @param array<string, mixed>                $reply YS CACHE 的回應內容。
	 * @return array<string, mixed>
	 */
	private static function result( array $plan, array $after, array $reply ): array {
		$rows     = [];
		$warnings = [];
		$updated  = false;
		foreach ( $plan['changes'] as $name => $wanted ) {
			$m = $after[ $name ] ?? null;
			if ( null === $m ) {
				$warnings[] = "存完之後找不到「{$plan['fields'][ $name ]['label']}」這一格，請到後台確認。";
				continue;
			}
			$rows[]   = YSCacheFields::row( $m );
			$updated  = $updated || ! YSCacheInput::same( $m, $plan['fields'][ $name ]['value'], $m['value'] );
			$warnings = array_merge( $warnings, self::stored_differently( $m, $wanted ) );
		}
		$others = array_diff_key( YSCacheFields::differences( $plan['fields'], $after, array_keys( $plan['changes'] ) ), $plan['also'] );
		if ( [] !== $others ) {
			$warnings[] = '沒有要改的設定也變了：' . YSCacheChecks::listed( $others ) . '。可能同時有人在後台改，請跟使用者確認。';
		}
		foreach ( (array) ( $reply['results'] ?? [] ) as $one ) {
			if ( 'error' === ( $one['status'] ?? '' ) ) {
				$warnings[] = '設定存好了，但清快取沒有成功（' . ( $one['layer'] ?? '' ) . '）：' . ( $one['message'] ?? '' );
			}
		}
		$out = [
			'updated'  => $updated,
			'message'  => trim( (string) ( $reply['message'] ?? '' ) ),
			'readback' => $rows,
		];
		return [] === $warnings ? $out : $out + [ 'warnings' => $warnings ];
	}

	/**
	 * 存下的值跟要存的不一樣時怎麼說。
	 *
	 * @param array<string, mixed> $m      重讀的這一格。
	 * @param mixed                $wanted 要存的。
	 * @return string[]
	 */
	private static function stored_differently( array $m, $wanted ): array {
		if ( YSCacheInput::same( $m, $wanted, $m['value'] ) ) {
			return [];
		}
		if ( 'textarea' !== $m['kind'] ) {
			return [ "「{$m['label']}」要存的是 " . YSCacheCard::text( $m, $wanted ) . '，YS CACHE 存成 ' . YSCacheCard::text( $m, $m['value'] ) . '。請告訴使用者。' ];
		}
		[ $lost, $other ] = YSCacheChecks::line_changes( (string) $wanted, (string) $m['value'] );
		if ( [] === $lost ) {
			return [];
		}
		$lines = YSCacheInput::quoted( $lost, 10 );
		if ( '' === (string) $m['value'] ) {
			return [ "「{$m['label']}」存下來是空白，這幾行沒有存：{$lines}。通常是格式不對。" ];
		}
		return [ "「{$m['label']}」這幾行沒有存成原來的寫法：{$lines}。" . ( [] === $other ? '其他行存好了，這幾行沒有存。' : '存下來的是：' . YSCacheInput::quoted( $other, 10 ) . '。' ) ];
	}
}
