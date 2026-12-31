<?php
/**
 * 改 YS CACHE 設定的核准單：哪幾格、從什麼改成什麼、存下去會發生什麼
 *
 * 名稱與選項用後台畫面上的說法，不寫代號。會發生什麼：快取會不會清掉、會不會變慢，加上每一格自己的提醒（YSCacheCatalog）。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Tools\YSCart\YSCartSettingsFields;

defined( 'ABSPATH' ) || exit;

final class YSCacheCard {

	/** 改的格子在這個數量以內，才附上每一格的說明。 */
	private const MAX_HINTS = 3;

	/**
	 * 核准單的內容。
	 *
	 * @param array<string, mixed> $plan YSCachePlan::make() 的結果。
	 * @return array{summary: string, rows: array<int, array<string, string>>, warnings: string[], notes: string[]}
	 */
	public static function build( array $plan ): array {
		$rows  = [];
		$hints = [];
		foreach ( $plan['changes'] as $name => $new ) {
			$m       = $plan['fields'][ $name ];
			$rows[]  = [
				'label' => $m['label'],
				'value' => self::change( $m, $new ),
				'tone'  => 'warning',
			];
			$hints[] = sprintf( /* translators: 1: 名稱 2: 內容 */ __( '%1$s：%2$s', 'ys-mcp' ), $m['label'], YSCacheTexts::of( $m['hint'] ) );
		}
		$labels             = array_column( $rows, 'label' );
		[ $clears, $notes ] = self::clearing( $plan );
		$lost = array_filter( $plan['also'], static fn( array $m ): bool => $m['lost'] );
		$else = array_diff_key( $plan['also'], $lost );
		if ( [] !== $lost ) {
			$clears[] = sprintf( /* translators: %s: 幾格的名稱 */ __( '存完這幾格的內容會不見：%s。這幾格是 YS MCP 不認得的，或這一版 YS CACHE 沒有的，不是這次要改的；還要用的話請先不要核准。', 'ys-mcp' ), YSCacheChecks::listed( $lost ) );
		}
		if ( [] !== $else ) {
			$notes[] = sprintf( /* translators: %s: 幾格的名稱 */ __( '存的時候 YS CACHE 會自己補上、換掉或拿掉這幾格，不是這次要改的：%s。', 'ys-mcp' ), YSCacheChecks::listed( $else ) );
		}
		$first = implode( __( '、', 'ys-mcp' ), array_slice( $labels, 0, 4 ) );
		return [
			'summary'  => count( $labels ) > 4
				? sprintf( /* translators: 1: 前幾項的名稱 2: 一共幾項 */ __( '修改 YS CACHE 設定：%1$s 等 %2$d 項', 'ys-mcp' ), $first, count( $labels ) )
				: sprintf( /* translators: %s: 設定的名稱 */ __( '修改 YS CACHE 設定：%s', 'ys-mcp' ), $first ),
			'rows'     => $rows,
			'warnings' => array_merge( self::effects( $plan ), $clears ),
			'notes'    => array_merge( $notes, count( $hints ) <= self::MAX_HINTS ? $hints : [] ),
		];
	}

	/**
	 * 一格的前後。
	 *
	 * @param array<string, mixed> $m   這一格（現在的）。
	 * @param mixed                $new 新的值。
	 */
	private static function change( array $m, $new ): string {
		if ( 'textarea' !== $m['kind'] ) {
			return self::text( $m, $m['value'] ) . ' → ' . self::text( $m, $new );
		}
		if ( '' === $m['value'] ) {
			return __( '（空白）', 'ys-mcp' ) . ' →' . self::block( YSCacheInput::lines( $new ), ' ' );
		}
		if ( '' === $new ) {
			$old = YSCacheInput::lines( $m['value'] );
			return implode( "\n", $old ) . ( count( $old ) > 1 ? "\n" : ' ' ) . '→ ' . __( '（空白）', 'ys-mcp' );
		}
		[ $less, $more ] = YSCacheChecks::line_changes( $m['value'], $new );
		$out             = array_filter(
			[
				[] === $more ? '' : sprintf( /* translators: %s: 多出的內容 */ __( '多出：%s', 'ys-mcp' ), self::block( $more ) ),
				[] === $less ? '' : sprintf( /* translators: %s: 少掉的內容 */ __( '少掉：%s', 'ys-mcp' ), self::block( $less ) ),
			]
		);
		return [] === $out ? __( '只換了順序。', 'ys-mcp' ) : implode( "\n", $out );
	}

	/**
	 * 幾行內容：一行的接著寫，兩行以上從下一行開始、一行一條。
	 *
	 * @param string[] $lines 幾行。
	 * @param string   $space 只有一行時前面隔什麼。
	 */
	private static function block( array $lines, string $space = '' ): string {
		return ( count( $lines ) > 1 ? "\n" : $space ) . implode( "\n", $lines );
	}

	/**
	 * 一個值寫成看得懂的一句：開關寫開／關、選項寫中文、數字加單位、多行的每行加「」。
	 *
	 * @param array<string, mixed> $m     這一格。
	 * @param mixed                $value 值。
	 */
	public static function text( array $m, $value ): string {
		if ( 'textarea' === $m['kind'] && '' !== $value ) {
			return YSCacheInput::quoted( YSCacheInput::lines( (string) $value ), 20 );
		}
		$text = YSCartSettingsFields::text( $m, $value );
		if ( 'number' === $m['kind'] ) {
			$time = '秒' === $m['unit'] ? YSCacheFields::duration( $value ) : '';
			$text = self::with_unit( $text, $m['unit'] );
			$text = '' !== $time ? sprintf( /* translators: 1: 秒數 2: 換算成幾小時幾分鐘 */ __( '%1$s（%2$s）', 'ys-mcp' ), $text, $time ) : $text;
		}
		return '' === $text ? __( '（空白）', 'ys-mcp' ) : $text;
	}

	/**
	 * 數字加單位（1.8.0：清單裡的單位是中文，在這裡換成目前畫面的語言）。
	 *
	 * @param string $text 數字。
	 * @param string $unit 清單的 unit。
	 */
	private static function with_unit( string $text, string $unit ): string {
		$known = [
			'秒' => /* translators: %s: 數字 */ __( '%s 秒', 'ys-mcp' ),
			'頁' => YSAdminUi::pick( /* translators: %s: 數字 */ __( '%s 頁|每分鐘', 'ys-mcp' ) ),
			'點' => /* translators: %s: 幾點（0～23） */ __( '%s 點', 'ys-mcp' ),
		];
		return isset( $known[ $unit ] ) ? sprintf( $known[ $unit ], $text ) : $text . ' ' . $unit;
	}

	/**
	 * 存下去會不會清快取：[ 提醒, 說明 ]。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @return array{0: string[], 1: string[]}
	 */
	private static function clearing( array $plan ): array {
		$settings = $plan['site']['settings'];
		$owner    = YSCacheEnv::page_cache( $settings );
		$blocked  = isset( $owner['blocked_by'] ) ? [ sprintf( /* translators: %s: YS CACHE 自己的說明 */ __( '現在網站的頁面快取不是 YS CACHE 在做：%s', 'ys-mcp' ), $owner['blocked_by'] ) ] : [];
		$clears   = array_filter( array_intersect_key( $plan['fields'], $plan['changes'] ), static fn( array $m ): bool => ! $m['keep'] );
		if ( [] === $clears ) {
			return [ [], array_merge( [ __( '存好的頁面快取會留著，不會清掉。', 'ys-mcp' ) ], $blocked ) ];
		}
		if ( 'off' === $owner['managed_by'] ) {
			return [ [], $blocked ];
		}
		$outer = array_filter( array_keys( $clears ), static fn( $name ): bool => ! empty( YSCacheCatalog::def( (string) $name )['outer'] ) );
		$auto  = $plan['changes']['auto_purge'] ?? ! empty( $settings['auto_purge'] );
		$also  = self::has_outer_cache( $settings ) && ( [] !== $outer || 'ys-cache' !== $owner['managed_by'] );
		$say   = [
			$also && $auto
				? __( '存好後，整站的頁面快取會清掉，伺服器與 CDN 的快取也會一起清。重新產生之前，網站可能暫時變慢。', 'ys-mcp' )
				: __( '存好後，整站的頁面快取會清掉。重新產生之前，網站可能暫時變慢。', 'ys-mcp' ),
		];
		if ( $also && ! $auto ) {
			$say[] = __( '「自動清除」是關的，所以伺服器與 CDN 的快取不會跟著清；要馬上生效，存好後要另外清。', 'ys-mcp' );
		}
		return [ $say, $blocked ];
	}

	/**
	 * 有沒有會跟著自動清的伺服器或 CDN 快取。
	 *
	 * @param array<string, mixed> $settings 設定。
	 */
	private static function has_outer_cache( array $settings ): bool {
		foreach ( [ 'enhance', 'nginx', 'litespeed' ] as $server ) {
			if ( ! empty( $settings['providers'][ $server ]['enabled'] ) ) {
				return true;
			}
		}
		foreach ( YSCacheFields::cdn( $settings ) as $layer ) {
			if ( ! empty( $layer['enabled'] ) && 'off' !== ( $layer['auto_purge'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 每一格自己的提醒：打開、關掉、選了某一個、多出幾行、少掉幾行。
	 *
	 * @param array<string, mixed> $plan 計畫。
	 * @return string[]
	 */
	private static function effects( array $plan ): array {
		$ttl     = $plan['fields']['ttl_seconds'];
		$seconds = $plan['changes']['ttl_seconds'] ?? $ttl['value'];
		$longest = YSCacheFields::duration( $seconds );
		$out     = [];
		foreach ( $plan['changes'] as $name => $new ) {
			$m    = $plan['fields'][ $name ];
			$def  = (array) YSCacheCatalog::def( (string) $name );
			$less = [];
			if ( is_bool( $new ) ) {
				$say = [ $def[ $new ? 'on' : 'off' ] ?? '' ];
			} elseif ( 'textarea' === $m['kind'] ) {
				[ $less, $more ] = YSCacheChecks::line_changes( $m['value'], $new );
				$say             = array_merge( [ [] === $more ? '' : ( $def['more'] ?? '' ), [] === $less ? '' : ( $def['less'] ?? '' ) ], self::watched( $def['watch'] ?? [], $more ) );
			} else {
				$say = [ $def['to'][ $new ] ?? '' ];
			}
			$lines = YSCacheInput::quoted( $less );
			foreach ( array_unique( array_filter( $say ) ) as $text ) {
				$text  = strtr( YSCacheTexts::of( $text ), [
					'{ttl}'  => '' !== $longest ? $longest : self::text( $ttl, $seconds ),
					'{less}' => $lines,
				] );
				$out[] = sprintf( /* translators: 1: 哪一格 2: 提醒 */ __( '「%1$s」：%2$s', 'ys-mcp' ), $m['label'], $text );
			}
		}
		return $out;
	}

	/**
	 * 多出的行裡，有沒有要特別提醒的寫法。
	 *
	 * @param array<string, string> $watch 寫法（正規式）=> 提醒。
	 * @param string[]              $more  多出的行。
	 * @return string[]
	 */
	private static function watched( array $watch, array $more ): array {
		$out = [];
		foreach ( $watch as $pattern => $text ) {
			$hits  = (array) preg_grep( $pattern, $more );
			$out[] = [] === $hits ? '' : sprintf( /* translators: 1: 提醒 2: 哪幾行 */ __( '%1$s：%2$s', 'ys-mcp' ), YSCacheTexts::of( $text ), YSCacheInput::quoted( $hits ) );
		}
		return $out;
	}
}
