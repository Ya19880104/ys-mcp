<?php
/**
 * 這個網站的 YS CACHE：裝了沒有、這一版能不能改、現在的設定、誰負責頁面快取
 *
 * 能不能改看它有沒有需要的東西（存檔動作、整組設定的整理程式、用秒數存的快取時效），不看版本號。
 * 只讀 YS CACHE 自己的公開方法，不查它的資料表。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

use YangSheep\MCP\Database\YSQueryErrors;
use YangSheep\MCP\I18n\YSI18n;

defined( 'ABSPATH' ) || exit;

final class YSCacheEnv {

	/** YS CACHE 的命名空間。 */
	private const SPACE = '\\YangSheep\\Cache\\';

	/** YS CACHE 自己的設定頁。 */
	private const PAGE = 'admin.php?page=ys-cache';

	/** YS CLOUD 的連線資料；寫在 wp-config.php 時叫 YS_CACHE_ENHANCE_URL、…_TOKEN。 */
	private const CLOUD = [ 'url', 'domain_id', 'org_id', 'token' ];

	/** 有沒有裝 YS CACHE。 */
	public static function available(): bool {
		return class_exists( self::SPACE . 'YSCache' ) && method_exists( self::SPACE . 'YSCache', 'settings' );
	}

	/** 版本；讀不到回空字串。 */
	private static function version(): string {
		return defined( 'YS_CACHE_VERSION' ) ? (string) constant( 'YS_CACHE_VERSION' ) : '';
	}

	/**
	 * 叫 YS CACHE 的公開方法；沒有這個方法或它出錯時回 $else（換版本不能讓工具出錯）。
	 *
	 * @param string            $method 類別::方法。
	 * @param array<int, mixed> $args   參數。
	 * @param mixed             $else   叫不到時的回傳值。
	 * @return mixed
	 */
	public static function call( string $method, array $args = [], $else = null ) {
		$callable = self::SPACE . $method;
		if ( ! is_callable( $callable ) ) {
			return $else;
		}
		try {
			return call_user_func_array( $callable, $args );
		} catch ( \Throwable $e ) {
			unset( $e );
			return $else;
		}
	}

	/**
	 * 借用 YSCache 沒有公開的方法來算（不寫任何東西的才能用）；沒有這個方法或它出錯時回 null。
	 *
	 * 它存檔前的整理程式 sanitize() 沒有公開，但只有它算得出「送出去之後會存成什麼」。
	 *
	 * @param string            $method 方法。
	 * @param array<int, mixed> $args   參數。
	 * @return mixed
	 */
	public static function inside( string $method, array $args ) {
		$class = ltrim( self::SPACE, '\\' ) . 'YSCache';
		if ( ! method_exists( $class, $method ) ) {
			return null;
		}
		try {
			return \Closure::bind( static fn() => $class::$method( ...$args ), null, $class )();
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}
	}

	/**
	 * YS CACHE 的常數；沒有回 $else。
	 *
	 * @param string $name 類別::常數。
	 * @param mixed  $else 沒有時的回傳值。
	 * @return mixed
	 */
	public static function constant( string $name, $else = null ) {
		return defined( self::SPACE . $name ) ? constant( self::SPACE . $name ) : $else;
	}

	/**
	 * 這個網站現在的樣子。
	 *
	 * - settings 現在的設定；tops 最外層這一版有哪些格（不知道是 null）；shape providers 這一版有哪些格（不知道是 null）；assets 這一版有哪些壓縮的格；targets 預載分類 => 名稱
	 * - connected YS CLOUD 連線資料齊不齊；in_config 連線寫在 wp-config.php 時，每一項有沒有寫（不是寫在那裡是 null）
	 * - locked 不能改的原因（能改是 null）
	 *
	 * 資料庫這次查不到時，YS CACHE 會回預設值、不會報錯。拿預設值當現值送回去，CDN 層與權杖就沒了，所以一定要回錯誤。
	 *
	 * @param bool $fresh 要不要重讀資料表。
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function site( bool $fresh = false ) {
		[ $settings, $failed ] = YSQueryErrors::watch(
			static function () use ( $fresh ): ?array {
				$before = YSQueryErrors::reachable( 'ys_cache_settings' );
				if ( is_callable( [ self::SPACE . 'YSCache', 'knownSettings' ] ) && null === self::call( 'YSCache::knownSettings' ) ) {
					return null; // 0.2.0-beta.20 起，讀不到會回 null。
				}
				$read = (array) self::call( 'YSCache::settings', [ $fresh ], [] );
				return $before && YSQueryErrors::reachable( 'ys_cache_settings' ) ? $read : null;
			}
		);
		if ( $failed || null === $settings ) {
			return new \WP_Error( 'ys_mcp_yscache_unreadable', '這次讀不到 YS CACHE 的設定（資料庫查詢失敗），沒有改任何東西。請再用 yscache-settings-get 讀一次，讀得到再改。' );
		}
		$tops     = self::call( 'Database\\YSCacheSettingsRepo::defaults' );
		$shape    = self::call( 'YSCacheProviders::sanitize', [ [ 'cdn' => [ [ 'provider' => 'cloudflare', 'enabled' => true ] ] ], [] ] );
		$assets   = self::call( 'YSCacheAssetOptimization::sanitize', [ [] ] );
		$targets  = self::call( 'YSCachePreload::targets' );
		return [
			'version'   => self::version(),
			'settings'  => $settings,
			'tops'      => is_array( $tops ) ? array_keys( $tops ) : null,
			'shape'     => is_array( $shape ) ? $shape : null,
			'assets'    => is_array( $assets ) ? array_keys( $assets ) : null,
			'targets'   => is_array( $targets ) ? $targets : null,
			'connected' => null !== self::call( 'YSCacheProviders::enhanceConnection', [ (array) ( $settings['providers']['enhance'] ?? [] ) ] ),
			'in_config' => defined( 'YS_CACHE_ENHANCE_TOKEN' ) ? array_map( static fn( string $key ): bool => defined( 'YS_CACHE_ENHANCE_' . strtoupper( $key ) ), array_combine( self::CLOUD, self::CLOUD ) ) : null,
			'locked'    => self::locked( $settings, is_array( $shape ) && is_array( $assets ) ),
		];
	}

	/**
	 * 這一版為什麼不能改；能改回 null。
	 *
	 * @param array<string, mixed> $settings 設定。
	 * @param bool                 $groups   整組的設定（供應商、壓縮）有沒有整理程式。
	 */
	private static function locked( array $settings, bool $groups ): ?string {
		if ( $groups && isset( $settings['ttl_seconds'] ) && method_exists( self::SPACE . 'Admin\\YSCacheAdmin', 'save' ) ) {
			return null;
		}
		$version = self::version();
		return '這個網站的 YS CACHE' . ( '' !== $version ? '（' . $version . '）' : '' ) . '太舊，YS MCP 只能看它的設定，不能改。請先更新 YS CACHE；要現在改，請使用者到後台的 YS CACHE 設定頁：' . self::page_url();
	}

	/**
	 * YS CACHE 畫面上的說法：先用它自己的翻譯，沒有才用我們的。
	 *
	 * 1.8.0：中文以外的網站，YS CACHE 沒有那個語言的翻譯時畫面上就是英文原文，跟著用原文。
	 *
	 * @param array{0: string, 1: string} $term [ 英文原文, 中文 ]；原文是空字串＝畫面上就是這樣寫。
	 */
	public static function term( array $term ): string {
		$text = '' === $term[0] ? '' : (string) translate( $term[0], 'ys-cache' ); // phpcs:ignore WordPress.WP.I18n -- 讀 YS CACHE 自己的翻譯。
		if ( '' === $text ) {
			return YSCacheTexts::of( $term[1] );
		}
		return $text === $term[0] && 'zh' === YSI18n::current() ? $term[1] : $text;
	}

	/**
	 * 設定頁網址。
	 *
	 * @param string $tab 分頁；空字串＝整頁。
	 */
	public static function page_url( string $tab = '' ): string {
		return admin_url( self::PAGE ) . ( isset( YSCacheCatalog::TABS[ $tab ] ) ? '#ys-cache-panel-' . $tab : '' );
	}

	/**
	 * 頁面快取由誰負責、有沒有被別的快取擋住。
	 *
	 * @param array<string, mixed> $settings 設定。
	 * @return array{managed_by: string, label: string, blocked_by?: string}
	 */
	public static function page_cache( array $settings ): array {
		$servers = (array) ( $settings['providers'] ?? [] );
		if ( ! empty( $servers['enhance']['enabled'] ) && ! empty( $servers['enhance']['delegate_html'] ) ) {
			$owner = 'ys-cloud';
		} elseif ( ! empty( $servers['nginx']['enabled'] ) ) {
			$owner = 'nginx';
		} elseif ( ! empty( $servers['litespeed']['enabled'] ) ) {
			$owner = 'litespeed';
		} else {
			$owner = ! empty( $settings['enabled'] ) ? 'ys-cache' : 'off';
		}
		$out     = [
			'managed_by' => $owner,
			'label'      => self::term( YSCacheCatalog::OWNERS[ $owner ] ),
		];
		$blocked = self::blocked_by( $settings );
		return '' === $blocked ? $out : $out + [ 'blocked_by' => $blocked ];
	}

	/**
	 * 別的頁面快取讓 YS CACHE 讓開時，YS CACHE 自己的說明；沒有回空字串。
	 *
	 * @param array<string, mixed> $settings 設定。
	 */
	public static function blocked_by( array $settings ): string {
		$blocking = self::call( 'YSCache::blockingCache', [ $settings ], '' );
		return is_string( $blocking ) && '' !== $blocking ? (string) self::call( 'YSCache::blockingNotice', [ $blocking ], $blocking ) : '';
	}
}
