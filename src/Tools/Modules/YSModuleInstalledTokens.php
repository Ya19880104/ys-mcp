<?php
/**
 * 自建模組註冊點：已安裝外掛與 mu-plugin 主檔定義的識別字（sec030）
 *
 * 註冊點核對前綴時當成「別人的識別字」：外掛的代稱、Text Domain 跟它實際用的前綴常常不一樣
 * （wordpress-seo 用 wpseo_、wpforms-lite 用 wpforms_），只看代稱擋不住模組宣告別人的前綴。
 * 這裡讀每個已安裝外掛（get_plugins()，含停用）與 mu-plugins 根目錄 .php 的主檔開頭，取：
 * - define( 'FOO_VERSION' …) 這類常數前綴（YSModuleSource::constant_prefixes，不套代稱比對：擋人的寧寬勿窄）；
 * - class Foo_Bar 的第一段（4 字以上）。
 * 停用字（YSModuleSource::is_stop）不收。結果存快取表（鍵含每個主檔的「路徑:修改時間:大小」，換檔就重算），
 * 註冊收集中不寫快取。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Database\YSCacheStore;

defined( 'ABSPATH' ) || exit;

final class YSModuleInstalledTokens {

	/** 快取表的鍵。 */
	public const CACHE_KEY = 'module_installed_tokens';

	/** 快取時間。 */
	private const CACHE_TTL = DAY_IN_SECONDS;

	/** 每個主檔讀多少位元組。 */
	private const HEAD_BYTES = 262144;

	/** @var array<string, array{slug: string, label: string, tokens: string[]}>|null 同一請求內。 */
	private static ?array $memo = null;

	/**
	 * 身分 id => 代稱、說明、識別字。
	 *
	 * @return array<string, array{slug: string, label: string, tokens: string[]}>
	 */
	public static function all(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}
		$files = self::main_files();
		$sig   = [];
		foreach ( $files as $id => $row ) {
			foreach ( $row['files'] as $file ) {
				$sig[] = $id . ':' . basename( $file ) . ':' . (int) @filemtime( $file ) . ':' . (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到當 0。
			}
		}
		$sig    = md5( implode( '|', $sig ) );
		$cached = YSCacheStore::get( self::CACHE_KEY );
		if ( is_array( $cached ) && ( $cached['sig'] ?? '' ) === $sig && is_array( $cached['rows'] ?? null ) ) {
			self::$memo = $cached['rows'];
			return self::$memo;
		}
		$rows = [];
		foreach ( $files as $id => $row ) {
			$tokens = [];
			foreach ( $row['files'] as $file ) {
				$head   = is_file( $file ) && is_readable( $file ) ? (string) file_get_contents( $file, false, null, 0, self::HEAD_BYTES ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 讀本機外掛主檔開頭
				$tokens = array_merge( $tokens, self::tokens( $head ) );
			}
			$tokens = array_values( array_unique( $tokens ) );
			sort( $tokens );
			$rows[ $id ] = [
				'slug'   => $row['slug'],
				'label'  => $row['label'],
				'tokens' => $tokens,
			];
		}
		if ( ! YSModuleRegistrations::collecting() ) {
			YSCacheStore::set(
				self::CACHE_KEY,
				[
					'sig'  => $sig,
					'rows' => $rows,
				],
				self::CACHE_TTL
			);
			self::$memo = $rows;
		}
		return $rows;
	}

	/**
	 * 一個主檔開頭的識別字（純函式，方便測試）。
	 *
	 * @param string $head 主檔開頭。
	 * @return string[]
	 */
	public static function tokens( string $head ): array {
		$out = [];
		foreach ( YSModuleSource::constant_prefixes( $head ) as $prefix ) {
			$out[ (string) $prefix ] = true;
		}
		if ( preg_match_all( '/\b(?:class|interface|trait)\s+([A-Za-z][A-Za-z0-9]*)_[A-Za-z0-9_]+/', $head, $m ) ) {
			foreach ( $m[1] as $first ) {
				$first = YSModuleSource::normalize( (string) $first );
				if ( strlen( $first ) >= 4 ) {
					$out[ $first ] = true;
				}
			}
		}
		$tokens = [];
		foreach ( array_keys( $out ) as $token ) {
			$token = (string) $token;
			if ( strlen( $token ) >= 3 && 1 === preg_match( '/^[a-z][a-z0-9_]*$/', $token ) && ! YSModuleSource::is_stop( $token ) ) {
				$tokens[] = $token;
			}
		}
		sort( $tokens );
		return $tokens;
	}

	/** 清請求內的結果。 */
	public static function reset(): void {
		self::$memo = null;
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 已安裝外掛（含停用）與 mu-plugins 根目錄 .php 的主檔：身分 id => 代稱、說明、檔案。
	 *
	 * @return array<string, array{slug: string, label: string, files: string[]}>
	 */
	private static function main_files(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = [];
		foreach ( (array) get_plugins() as $basename => $data ) {
			$basename = (string) $basename;
			if ( false !== strpos( $basename, '..' ) ) {
				continue;
			}
			$parts = explode( '/', $basename );
			$slug  = strtolower( 1 === count( $parts ) ? (string) preg_replace( '/\.php$/i', '', $parts[0] ) : $parts[0] );
			$id    = YSModuleOwnership::identity( 'plugin', $slug, 1 === count( $parts ) ? '' : $parts[0] );
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = [
					'slug'  => $slug,
					'label' => $slug,
					'files' => [],
				];
			}
			$out[ $id ]['files'][] = WP_PLUGIN_DIR . '/' . $basename; // 同一個資料夾有兩個主檔：兩個都讀。
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			foreach ( (array) glob( WPMU_PLUGIN_DIR . '/*.php' ) as $file ) {
				$slug = strtolower( basename( (string) $file, '.php' ) );
				$id   = YSModuleOwnership::identity( 'mu', $slug, '' );
				if ( ! isset( $out[ $id ] ) ) {
					$out[ $id ] = [
						'slug'  => $slug,
						'label' => 'mu-plugin ' . $slug,
						'files' => [ (string) $file ],
					];
				}
			}
		}
		ksort( $out );
		return $out;
	}
}
