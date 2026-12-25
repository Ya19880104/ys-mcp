<?php
/**
 * 要送給 YS CACHE 的內容
 *
 * 最外層沒送的格子 YS CACHE 會保留，所以只送要改的。整組的（assets、providers、preload_types）送了就是整組，沒寫到的會關掉或清空，
 * 所以把現在的整組照抄，只換要改的那幾格。金鑰一律送空字串（＝保留原本的），也不送「刪掉金鑰」。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

defined( 'ABSPATH' ) || exit;

final class YSCacheGroups {

	/**
	 * 組要送的內容。
	 *
	 * @param array<string, mixed> $site    YSCacheEnv::site()（送出前剛讀到的）。
	 * @param array<string, mixed> $changes 要改的格子 => 整理好的值。
	 * @return array<string, mixed>
	 */
	public static function payload( array $site, array $changes ): array {
		$settings = $site['settings'];
		$out      = [];
		foreach ( $changes as $name => $value ) {
			$name = (string) $name;
			$path = explode( '.', $name );
			if ( 'preload_types' === $path[0] ) {
				$out['preload_types']            ??= self::preload( $site );
				$out['preload_types'][ $path[1] ] = $value;
			} elseif ( 'assets' === $path[0] ) {
				$out['assets']            ??= (array) ( $settings['assets'] ?? [] );
				$out['assets'][ $path[1] ] = $value;
			} elseif ( 'providers' === $path[0] ) {
				$out['providers'] = self::with_provider( $out['providers'] ?? self::providers( $settings ), $path, $value );
			} else {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	/**
	 * 對照用：同樣送那幾組，但什麼都沒改。拿它試算，就知道哪些變化是 YS CACHE 每次儲存都會做的。
	 *
	 * @param array<string, mixed> $site    YSCacheEnv::site()。
	 * @param array<string, mixed> $payload payload() 的結果。
	 * @return array<string, mixed>
	 */
	public static function unchanged( array $site, array $payload ): array {
		return array_intersect_key(
			[
				'preload_types' => self::preload( $site ),
				'assets'        => (array) ( $site['settings']['assets'] ?? [] ),
				'providers'     => self::providers( $site['settings'] ),
			],
			$payload
		);
	}

	/**
	 * 預載分類：這個網站有的每一類，現在有沒有預載（一定是 true／false，YS CACHE 只認 true）。
	 *
	 * @param array<string, mixed> $site YSCacheEnv::site()。
	 * @return array<string, bool>
	 */
	private static function preload( array $site ): array {
		$skip = (array) ( $site['settings']['preload_skip'] ?? [] );
		$out  = [];
		foreach ( array_keys( (array) $site['targets'] ) as $key ) {
			$out[ (string) $key ] = ! in_array( (string) $key, $skip, true );
		}
		return $out;
	}

	/**
	 * 現在的 providers 整組，金鑰換成空字串。
	 *
	 * @param array<string, mixed> $settings 設定。
	 * @return array<string, mixed>
	 */
	private static function providers( array $settings ): array {
		$out = (array) ( $settings['providers'] ?? [] );
		if ( isset( $out['enhance'] ) ) {
			$out['enhance'] = [ 'token' => '' ] + (array) $out['enhance'];
		}
		$out['cdn'] = array_map(
			static fn( array $layer ): array => [
				'token'     => '',
				'auth_type' => YSCacheFields::auth_type( $layer ), // 沒有這一格，YS CACHE 會把 Global API Key 的帳號 Email 清掉或留錯。
			] + $layer,
			YSCacheFields::cdn( $settings )
		);
		return $out;
	}

	/**
	 * 換掉 providers 裡的一格。
	 *
	 * @param array<string, mixed> $providers 整組。
	 * @param string[]             $path      名稱用 . 拆開（providers、cdn[2-3f9a2c]、scope）。
	 * @param mixed                $value     值。
	 * @return array<string, mixed>
	 */
	private static function with_provider( array $providers, array $path, $value ): array {
		if ( 'alias_hosts' === $path[1] ) {
			$providers['alias_hosts'] = YSCacheInput::lines( (string) $value );
		} elseif ( 1 === preg_match( '/^cdn\[(\d+)-/', $path[1], $hit ) ) {
			$providers['cdn'][ (int) $hit[1] - 1 ][ $path[2] ] = $value;
		} else {
			$providers[ $path[1] ][ $path[2] ] = $value;
		}
		return $providers;
	}

	/**
	 * 試算：這份內容送出去之後，設定會變成什麼。用 YS CACHE 存檔時的整理程式算整份，不寫任何東西；
	 * 它拿掉的格子不能補回來，核准單才說得出哪幾格會不見。這一版叫不到時只算得出整組的。
	 *
	 * @param array<string, mixed> $settings 現在的設定。
	 * @param array<string, mixed> $payload  payload() 的結果。
	 * @return array<string, mixed>|null 沒有 YS CACHE 的整理程式可以算時是 null。
	 */
	public static function trial( array $settings, array $payload ): ?array {
		$whole = YSCacheEnv::inside( 'sanitize', [ $payload, $settings ] );
		return isset( $whole['ttl_seconds'], $whole['providers'], $whole['assets'] ) ? $whole : self::trial_parts( $settings, $payload );
	}

	/**
	 * 只算整組的（assets、providers、預載）；其他的當成照存。
	 *
	 * @param array<string, mixed> $settings 現在的設定。
	 * @param array<string, mixed> $payload  payload() 的結果。
	 * @return array<string, mixed>|null 沒有 YS CACHE 的整理程式可以算時是 null。
	 */
	public static function trial_parts( array $settings, array $payload ): ?array {
		$after = array_replace( $settings, array_diff_key( $payload, array_flip( [ 'preload_types', 'assets', 'providers' ] ) ) );
		foreach (
			[
				'assets'    => 'YSCacheAssetOptimization::sanitize',
				'providers' => 'YSCacheProviders::sanitize',
			] as $key => $method
		) {
			if ( isset( $payload[ $key ] ) ) {
				$after[ $key ] = YSCacheEnv::call( $method, 'assets' === $key ? [ $payload[ $key ] ] : [ $payload[ $key ], (array) ( $settings[ $key ] ?? [] ) ] );
				if ( ! is_array( $after[ $key ] ) ) {
					return null;
				}
			}
		}
		if ( isset( $payload['preload_exclude'] ) ) {
			$rules                    = YSCacheEnv::call( 'YSCache::preloadRuleList', [ $payload['preload_exclude'] ] );
			$after['preload_exclude'] = is_array( $rules['rules'] ?? null ) ? implode( "\n", $rules['rules'] ) : $payload['preload_exclude'];
		}
		if ( isset( $payload['preload_types'] ) ) {
			$after['preload_skip'] = array_values( array_merge( array_diff( (array) ( $settings['preload_skip'] ?? [] ), array_keys( $payload['preload_types'] ) ), array_keys( array_filter( $payload['preload_types'], static fn( $on ): bool => true !== $on ) ) ) );
		}
		return $after;
	}
}
