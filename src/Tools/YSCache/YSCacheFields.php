<?php
/**
 * 把 YS CACHE 的設定攤成一格一格：讀取、檢查、核准單、存完重讀都看這一份
 *
 * - 有哪些格以網站為準：網站有、清單沒有的照列（只能看）；清單有、這一版沒有的不列。
 * - 金鑰不放值，編號、帳號、網址只放後 4 碼；要比對有沒有變時看 mark（不可還原的雜湊，不輸出）。
 * - CDN 每一格的名稱帶那一層的識別碼：providers.cdn[2-3f9a2c].scope。層的順序、供應商、網域或編號變了，名稱就對不上，不會改到別層。
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;

defined( 'ABSPATH' ) || exit;

final class YSCacheFields {

	private const UNKNOWN = 'YS MCP 不認得這一格，只能看。要改請使用者到後台。';

	/**
	 * 全部的格子。
	 *
	 * @param array<string, mixed> $site YSCacheEnv::site()。
	 * @return array<string, array<string, mixed>> 名稱 => { name, tab, label, kind, hint, value 或 filled, … }
	 */
	public static function all( array $site ): array {
		$known = [];
		$rest  = [];
		foreach ( self::values( $site ) as $name => $one ) {
			$name = (string) $name;
			$key  = YSCacheCatalog::key( $name );
			if ( isset( YSCacheCatalog::FIELDS[ $key ] ) ) {
				$known[ $key ][ $name ] = self::field( $name, $one, null !== $site['locked'] );
			} else {
				$rest[ $name ] = self::unknown( $name, $one['value'] );
			}
		}
		$out = [];
		foreach ( array_intersect_key( array_replace( YSCacheCatalog::FIELDS, $known ), $known ) as $same_key ) { // 照清單（畫面）的順序。
			$out += $same_key;
		}
		return $out + $rest;
	}

	/**
	 * 每一格的原始值（只在這個類別裡流動，不外傳）。
	 *
	 * @param array<string, mixed> $site YSCacheEnv::site()。
	 * @return array<string, array{value: mixed, part?: string, config?: bool, layer?: array<string, mixed>, at?: int}>
	 */
	private static function values( array $site ): array {
		$settings  = $site['settings'];
		$providers = (array) ( $settings['providers'] ?? [] );
		$shape     = (array) ( $site['shape'] ?? [] );
		$out       = [];
		foreach ( array_diff_key( $settings, array_flip( [ 'providers', 'assets' ] ) ) as $key => $value ) {
			// 還是舊的設定結構時（沒有 ttl_seconds），舊的格子就是它現在的設定，照列。
			$inner = isset( $settings['ttl_seconds'] ) && in_array( $key, YSCacheCatalog::INTERNAL, true );
			if ( ! $inner && ! self::gone( $site, (string) $key ) ) {
				$out[ $key ] = [ 'value' => $value ];
			}
		}
		$skip = (array) ( $settings['preload_skip'] ?? [] );
		foreach ( (array) ( $site['targets'] ?? [] ) as $key => $label ) {
			$out[ 'preload_types.' . $key ] = [
				'value' => ! in_array( (string) $key, $skip, true ),
				'part'  => (string) $label,
			];
		}
		$out += self::group( 'assets.', (array) ( $settings['assets'] ?? [] ), null === ( $site['assets'] ?? null ) ? null : array_fill_keys( $site['assets'], null ) );
		foreach ( array_unique( array_merge( array_keys( $shape ), array_keys( $providers ) ) ) as $part ) {
			$value = $providers[ $part ] ?? ( $shape[ $part ] ?? null );
			if ( 'cdn' === $part || 'alias_hosts' === $part ) {
				continue;
			}
			$known = isset( $site['shape'] ) ? (array) ( $shape[ $part ] ?? [] ) : null; // 這一版沒有這一組，跟「不知道有沒有」不一樣。
			$out  += is_array( $value ) ? self::group( 'providers.' . $part . '.', (array) ( $providers[ $part ] ?? [] ), $known ) : [ 'providers.' . $part => [ 'value' => $value ] ];
		}
		foreach ( (array) ( $site['in_config'] ?? [] ) as $key => $set ) {
			if ( isset( $out[ 'providers.enhance.' . $key ] ) ) {
				$out[ 'providers.enhance.' . $key ]['config'] = $set;
			}
		}
		if ( isset( $shape['alias_hosts'] ) || isset( $providers['alias_hosts'] ) ) {
			$hosts                        = $providers['alias_hosts'] ?? [];
			$out['providers.alias_hosts'] = [ 'value' => is_array( $hosts ) ? implode( "\n", array_filter( $hosts, 'is_string' ) ) : (string) $hosts ];
		}
		return isset( $shape['cdn'] ) || isset( $providers['cdn'] ) ? $out + self::layers( self::cdn( $settings ), $shape['cdn'][0] ?? null ) : $out;
	}

	/**
	 * 認得、但這一版 YS CACHE 沒有的最外層格子：從新版換回舊版時會留在設定裡。
	 *
	 * @param array<string, mixed> $site YSCacheEnv::site()。
	 * @param string               $key  名稱。
	 */
	private static function gone( array $site, string $key ): bool {
		return isset( $site['tops'] ) && ! in_array( $key, $site['tops'], true ) && null !== YSCacheCatalog::def( $key );
	}

	/**
	 * 留在設定裡、這一版沒有、而且改過的最外層格子。它們不列、也不能改，但存檔時 YS CACHE 會清掉，核准單要先說。
	 *
	 * 跟新版的預設值一樣的不說：再更新回新版時還是同一個值。清單沒寫預設值的，有內容就說。
	 *
	 * @param array<string, mixed> $site YSCacheEnv::site()。
	 * @return array<string, array{name: string, label: string, lost: bool}>
	 */
	public static function leftover( array $site ): array {
		$out = [];
		foreach ( $site['settings'] as $key => $value ) {
			if ( ! is_scalar( $value ) || '' === $value || ! self::gone( $site, (string) $key ) ) {
				continue;
			}
			$def = (array) YSCacheCatalog::def( (string) $key );
			if ( (string) $value !== (string) ( $def['base'] ?? '' ) ) {
				$out[ $key ] = [
					'name'  => (string) $key,
					'label' => YSCacheEnv::term( [ $def['id'], $def['label'] ] ),
					'lost'  => true,
				];
			}
		}
		return $out;
	}

	/**
	 * 一組裡的每一格：認得的要這一版有，不認得的照列。
	 *
	 * @param string                    $prefix 名稱的開頭。
	 * @param array<string, mixed>      $stored 存著的值。
	 * @param array<string, mixed>|null $shape  這一版有哪些格 => 沒存過時的值；null＝不知道，以存著的為準。
	 * @return array<string, array{value: mixed}>
	 */
	private static function group( string $prefix, array $stored, ?array $shape ): array {
		$out = [];
		foreach ( $stored + (array) $shape as $key => $value ) {
			$name = $prefix . $key;
			if ( in_array( YSCacheCatalog::key( $name ), YSCacheCatalog::INTERNAL, true ) || ( null !== YSCacheCatalog::def( $name ) && null !== $shape && ! array_key_exists( $key, $shape ) ) ) {
				continue;
			}
			$out[ $name ] = [ 'value' => $value ];
		}
		return $out;
	}

	/**
	 * CDN 每一層。
	 *
	 * @param array<int, array<string, mixed>> $layers 各層。
	 * @param array<string, mixed>|null        $shape  這一版一層有哪些格。
	 * @return array<string, array{value: mixed, layer?: array<string, mixed>, at?: int}>
	 */
	private static function layers( array $layers, ?array $shape ): array {
		$out = [ 'providers.cdn' => [ 'value' => array_map( [ self::class, 'layer_title' ], $layers ) ] ];
		foreach ( $layers as $i => $layer ) {
			$prefix = 'providers.cdn[' . self::layer_id( $i, $layer ) . '].';
			$cells  = self::group( $prefix, self::layer_values( $layer ), null === $shape ? null : $shape + [ 'auth_type' => '' ] );
			foreach ( $cells as $name => $cell ) {
				if ( self::layer_has( (string) ( YSCacheCatalog::def( $name )['for'] ?? '' ), (string) ( $layer['provider'] ?? '' ) ) ) {
					$out[ $name ] = $cell + [
						'layer' => $layer,
						'at'    => $i + 1,
					];
				}
			}
		}
		return $out;
	}

	/**
	 * 這一層有沒有這種格子（跟後台畫面一樣）。
	 *
	 * @param string $only     api（不是 CNAME）、cloudflare；空字串＝都有。
	 * @param string $provider 這一層的供應商。
	 */
	private static function layer_has( string $only, string $provider ): bool {
		return '' === $only || ( 'api' === $only && 'cname' !== $provider ) || $only === $provider;
	}

	/**
	 * 一層的值：舊資料沒有傳遞範圍時照 YS CACHE 的算法補；驗證方式看有沒有帳號 Email。
	 *
	 * @param array<string, mixed> $layer 這一層。
	 * @return array<string, mixed>
	 */
	private static function layer_values( array $layer ): array {
		return [
			'scope'      => YSCacheEnv::call( 'YSCacheProviders::scope', [ $layer ], $layer['scope'] ?? 'all' ),
			'auto_purge' => YSCacheEnv::call( 'YSCacheProviders::autoPurgePolicy', [ $layer ], $layer['auto_purge'] ?? 'inherit' ),
			'auth_type'  => self::auth_type( $layer ),
		] + $layer;
	}

	/**
	 * 這一層用哪一種金鑰：有帳號 Email 的是 Global API Key（YS CACHE 只存 Email，不存種類）。
	 *
	 * @param array<string, mixed> $layer 這一層。
	 */
	public static function auth_type( array $layer ): string {
		return '' === (string) ( $layer['auth_email'] ?? '' ) ? 'token' : 'global_key';
	}

	/**
	 * CDN 各層。
	 *
	 * @param array<string, mixed> $settings 設定。
	 * @return array<int, array<string, mixed>>
	 */
	public static function cdn( array $settings ): array {
		return array_values( array_filter( (array) ( $settings['providers']['cdn'] ?? [] ), 'is_array' ) );
	}

	/**
	 * 一層的識別碼：第幾層－供應商、網域、編號的短雜湊。
	 *
	 * @param int                  $i     從 0 起。
	 * @param array<string, mixed> $layer 這一層。
	 */
	private static function layer_id( int $i, array $layer ): string {
		return ( $i + 1 ) . '-' . substr( wp_hash( implode( '|', [ $layer['provider'] ?? '', $layer['hostname'] ?? '', $layer['zone_id'] ?? '' ] ) ), 0, 6 );
	}

	/**
	 * 一層叫什麼：供應商，有網域的加網域。
	 *
	 * @param array<string, mixed> $layer 這一層。
	 */
	private static function layer_title( array $layer ): string {
		$name = YSCacheCatalog::FIELDS[ YSCacheCatalog::LAYER . 'provider' ]['names'][ $layer['provider'] ?? '' ][1] ?? (string) ( $layer['provider'] ?? '' );
		return $name . ( '' !== (string) ( $layer['hostname'] ?? '' ) ? __( '，', 'ys-mcp' ) . $layer['hostname'] : '' );
	}

	/**
	 * 認得的一格。
	 *
	 * @param string                                                                                    $name   名稱。
	 * @param array{value: mixed, part?: string, config?: bool, layer?: array<string, mixed>, at?: int} $one    values() 的一筆。
	 * @param bool                                                                                      $locked 這一版 YS CACHE 不能改。
	 * @return array<string, mixed>
	 */
	private static function field( string $name, array $one, bool $locked ): array {
		$def   = (array) YSCacheCatalog::def( $name );
		$label = YSCacheEnv::term( [ $def['id'], $def['label'] ] );
		$m     = [
			'name'  => $name,
			'tab'   => $def['tab'],
			'label' => $label,
			'kind'  => $def['kind'],
			'hint'  => $def['hint'],
			'keep'  => self::keeps( $name ),
		] + array_intersect_key( $def, array_flip( [ 'why', 'unit', 'step' ] ) );
		if ( isset( $one['part'] ) ) {
			$m['label'] = sprintf( /* translators: 1: 名稱 2: 哪一類頁面 */ __( '%1$s：%2$s', 'ys-mcp' ), $label, $one['part'] );
		} elseif ( isset( $def['under'] ) ) {
			$m['label'] = sprintf( /* translators: 1: 後台分頁 2: 名稱 */ __( '%1$s：%2$s', 'ys-mcp' ), YSCacheEnv::term( YSCacheCatalog::TABS[ $def['tab'] ] ), $label );
		}
		if ( isset( $one['layer'] ) ) {
			$layer      = $one['layer'];
			$key        = 'global_key' === self::auth_type( $layer ) ? 'cloudflare-global' : (string) ( $layer['provider'] ?? '' );
			$label      = isset( $def['secret'], YSCacheCatalog::KEY_LABELS[ $key ] ) ? YSCacheEnv::term( YSCacheCatalog::KEY_LABELS[ $key ] ) : $label;
			$m['label'] = sprintf( /* translators: 1: 第幾層 2: 哪一家、哪個網域 3: 名稱 */ __( 'CDN 第 %1$d 層（%2$s）：%3$s', 'ys-mcp' ), $one['at'], self::layer_title( $layer ), $label );
		}
		if ( isset( $one['config'] ) ) {
			return [
				'filled' => $one['config'],
				'note'   => $one['config'] ? '由 wp-config.php 設定。' : 'YS CLOUD 的連線由 wp-config.php 設定，那裡沒有寫這一項。',
				'why'    => 'YS CLOUD 的連線寫在 wp-config.php，要改請使用者改那個檔案。',
			] + $m + self::hidden( $one['value'], false, false );
		}
		if ( isset( $def['secret'] ) || isset( $def['credential'] ) ) {
			return $m + self::hidden( $one['value'], isset( $def['credential'] ), self::has_key( $name, $one ) );
		}
		foreach ( [ 'min', 'max' ] as $end ) {
			if ( isset( $def[ $end ] ) ) {
				$m[ $end ] = YSCacheEnv::constant( $def['from'][ $end ] ?? '#', $def[ $end ] );
			}
		}
		if ( isset( $def['names'] ) ) {
			$m['names'] = self::names( $name, $def['names'], $one );
		}
		$m['value'] = self::typed( $def['kind'], $one['value'] );
		if ( '秒' === ( $def['unit'] ?? '' ) && self::duration( $m['value'] ) !== '' ) {
			$m['note'] = '現在是 ' . self::duration( $m['value'] ) . '。';
		}
		if ( isset( $def['once'] ) && ! $m['value'] ) {
			$m['why'] = $def['once'];
		}
		if ( isset( $def['fixed'] ) && ! empty( $one['layer']['html_cache_verified'] ) ) {
			$m['why'] = $def['fixed'];
		}
		return $locked ? $m + [ 'why' => '這一版 YS CACHE 太舊，要先更新才能改。' ] : $m;
	}

	/**
	 * 選項的名稱；現值不在清單裡時（新版多的選項）照原樣放進去。
	 *
	 * @param string                                       $name  名稱。
	 * @param array<string, array{0: string, 1: string}>   $names 選項。
	 * @param array{value: mixed, layer?: array<string, mixed>} $one values() 的一筆。
	 * @return array<string, string>
	 */
	private static function names( string $name, array $names, array $one ): array {
		if ( 'cname' === ( $one['layer']['provider'] ?? '' ) && 'scope' === substr( $name, -5 ) ) {
			$names = array_intersect_key( $names, array_flip( [ 'code', 'static' ] ) ); // CNAME 只送檔案，不送頁面。
		}
		$out = array_map( [ YSCacheEnv::class, 'term' ], $names );
		$now = is_scalar( $one['value'] ) ? (string) $one['value'] : '';
		return '' === $now || isset( $out[ $now ] ) ? $out : $out + [ $now => $now ];
	}

	/**
	 * 值的型別照格子的種類。
	 *
	 * @param string $kind  種類。
	 * @param mixed  $value 存著的值。
	 * @return mixed
	 */
	private static function typed( string $kind, $value ) {
		if ( 'checkbox' === $kind ) {
			return ! empty( $value );
		}
		if ( 'textarea' === $kind && is_array( $value ) ) {
			return implode( "\n", array_filter( $value, 'is_string' ) );
		}
		return 'number' === $kind || 'list' === $kind ? $value : ( is_scalar( $value ) ? (string) $value : '' );
	}

	/**
	 * 金鑰與編號：填了沒有、後 4 碼（只有編號），加上比對用的雜湊。
	 *
	 * @param mixed $value  存著的值。
	 * @param bool  $tail   要不要顯示後 4 碼。
	 * @param bool  $filled 值以外的地方有沒有（寫在 wp-config.php 的金鑰）。
	 * @return array<string, mixed>
	 */
	private static function hidden( $value, bool $tail, bool $filled ): array {
		$text = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
		$out  = [
			'filled' => '' !== $text || $filled,
			'mark'   => wp_hash( $text ),
		];
		return $tail && '' !== $text ? $out + [ 'value' => YSCartFormOps::mask_tail( $text ) ] : $out;
	}

	/**
	 * CDN 層的金鑰不在設定裡、但 YS CACHE 說有（從別的外掛匯入，或寫在 wp-config.php）。
	 *
	 * @param string                                             $name 名稱。
	 * @param array{value: mixed, layer?: array<string, mixed>}  $one  values() 的一筆。
	 */
	private static function has_key( string $name, array $one ): bool {
		return isset( $one['layer'] ) && 'token' === substr( $name, -5 ) && true === YSCacheEnv::call( 'YSCacheProviders::cdnHasCredential', [ $one['layer'] ], false );
	}

	/**
	 * 不認得的一格：照列、只能看。只有開關與數字給值；文字看不出是不是金鑰、Email 或網址，一律只說填了沒有。
	 *
	 * @param string $name  名稱。
	 * @param mixed  $value 值。
	 * @return array<string, mixed>
	 */
	private static function unknown( string $name, $value ): array {
		$key = (string) preg_replace( '/^.*\./', '', $name );
		$m   = [
			'name'  => $name,
			'tab'   => YSCacheCatalog::OTHER_TAB,
			'label' => $name,
			'kind'  => is_bool( $value ) ? 'checkbox' : ( is_array( $value ) ? 'list' : ( is_int( $value ) || is_float( $value ) ? 'number' : 'text' ) ),
			'hint'  => '',
			'keep'  => self::keeps( $name ),
			'why'   => self::UNKNOWN,
		];
		$open = is_bool( $value ) || ( 'number' === $m['kind'] && 1 !== preg_match( '/_id$/', $key ) && ! YSSecretMasker::is_secret_name( $key ) );
		return $m + ( $open ? [
			'value' => $value,
			'mark'  => wp_hash( (string) wp_json_encode( $value ) ),
		] : self::hidden( [] === $value || null === $value ? '' : $value, false, false ) );
	}

	/**
	 * 只改這一格時，存好的頁面快取會不會留著（YS CACHE 有寫就照它的）。
	 *
	 * @param string $name 名稱。
	 */
	private static function keeps( string $name ): bool {
		$keys = YSCacheEnv::constant( 'YSCache::KEEP_CACHE_KEYS' );
		$top  = 0 === strpos( $name, 'preload_types.' ) ? 'preload_skip' : $name;
		return is_array( $keys ) ? in_array( $top, $keys, true ) : YSCacheCatalog::keeps_pages( $name );
	}

	/**
	 * 秒數寫成看得懂的時間（純函式）；不到一分鐘或不是整數分鐘、小時的回空字串。
	 *
	 * @param mixed $seconds 秒數。
	 */
	public static function duration( $seconds ): string {
		if ( ! is_int( $seconds ) || $seconds < 60 || 0 !== $seconds % 60 ) {
			return '';
		}
		$hours   = intdiv( $seconds, 3600 );
		$minutes = intdiv( $seconds % 3600, 60 );
		return trim( ( $hours > 0 ? sprintf( /* translators: %d: 幾小時 */ __( '%d 小時', 'ys-mcp' ), $hours ) : '' ) . ' ' . ( $minutes > 0 ? sprintf( /* translators: %d: 幾分鐘 */ __( '%d 分鐘', 'ys-mcp' ), $minutes ) : '' ) );
	}

	/**
	 * 給 AI 看的一格。
	 *
	 * @param array<string, mixed> $m all() 的一筆。
	 * @return array<string, mixed>
	 */
	public static function row( array $m ): array {
		$out = array_intersect_key( $m, array_flip( [ 'name', 'label', 'kind', 'value', 'filled', 'min', 'max', 'step', 'unit', 'hint', 'note' ] ) );
		foreach ( (array) ( $m['names'] ?? [] ) as $value => $label ) {
			$out['choices'][] = [
				'value' => (string) $value,
				'label' => $label,
			];
		}
		$out['writable'] = ! isset( $m['why'] );
		return isset( $m['why'] ) ? $out + [ 'why_not' => $m['why'] ] : $out;
	}

	/**
	 * 一個分頁的全部格子（給 AI 看）。
	 *
	 * @param array<string, array<string, mixed>> $fields all()。
	 * @param string                              $tab    分頁。
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( array $fields, string $tab ): array {
		return array_values( array_map( [ self::class, 'row' ], array_filter( $fields, static fn( array $m ): bool => $m['tab'] === $tab ) ) );
	}

	/**
	 * 兩次讀到的設定，除了 $except 以外還有哪些格不一樣。
	 *
	 * @param array<string, array<string, mixed>> $before 改之前。
	 * @param array<string, array<string, mixed>> $after  改之後。
	 * @param string[]                            $except 本來就要改的。
	 * @return array<string, array<string, mixed>> 名稱 => 改之前的那一格（改之前沒有的用改之後的）。
	 */
	public static function differences( array $before, array $after, array $except ): array {
		$out = [];
		foreach ( array_diff_key( $before + $after, array_flip( $except ) ) as $name => $m ) {
			$a = $before[ $name ] ?? null;
			$b = $after[ $name ] ?? null;
			if ( null === $a || null === $b || ( isset( $a['mark'] ) ? $a['mark'] !== ( $b['mark'] ?? '' ) : ! self::unchanged( $a, $b ) ) ) {
				$out[ $name ] = $m;
			}
		}
		return $out;
	}

	/**
	 * 一般的格子有沒有變（清單逐項比）。
	 *
	 * @param array<string, mixed> $a 改之前。
	 * @param array<string, mixed> $b 改之後。
	 */
	private static function unchanged( array $a, array $b ): bool {
		return is_array( $a['value'] ) ? $a['value'] === ( $b['value'] ?? null ) : YSCacheInput::same( $a, $a['value'], $b['value'] ?? null );
	}
}
