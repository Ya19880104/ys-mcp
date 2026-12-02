<?php
/**
 * ys-components：找出站上啟用中的 YS 自家元件外掛，以及它們註冊的區塊、短代碼、內容類型、分類、版型（規格 §8.2）
 *
 * 不寫死任何站：候選＝啟用中、資料夾（或 mu-plugins 檔名）以 ys- 開頭的外掛，扣掉產品型外掛（可用 filter 調整）。
 * 歸屬判定：
 * - 區塊：掃外掛資料夾裡的 block.json（深度 ≤ 4），對到已註冊的區塊；沒有 block.json 的，以「命名空間與同外掛其他區塊相同」歸屬。
 * - 短代碼：callback 用 Reflection 取檔名，看落在哪個外掛資料夾。
 * - 內容類型、分類：在外掛的 PHP 原始碼裡找名稱字面值（且該外掛有呼叫 register_post_type／register_taxonomy）；
 *   找不到再用「名稱前綴＝區塊命名空間」判斷。
 *   （規格原寫 registered_post_type＋debug_backtrace，要在外掛主檔提早掛 hook；改成讀原始碼，一般請求零成本，主檔不用動。）
 * - 版型：有 filePath 看路徑；沒有的看名稱前綴。
 * 掃描結果依外掛版本快取在快取表 YSCacheStore（component_scan_*，12 小時；0.3.0-beta.1 前是 transient）。
 *
 * @package YangSheep\MCP\Tools\YSComponents
 */

namespace YangSheep\MCP\Tools\YSComponents;

use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Security\YSSecretMasker;

defined( 'ABSPATH' ) || exit;

final class YSComponentRegistry {

	/** 掃描結果在快取表（YSCacheStore）的鍵前綴。 */
	public const CACHE_PREFIX = 'component_scan_';

	/** 快取時間（12 小時）。 */
	public const CACHE_TTL = 43200;

	/** 預設排除（產品型外掛，有自己的工具包或不屬於站台元件）；* 結尾＝前綴。 */
	private const DEFAULT_EXCLUDED = [
		'ys-cart',
		'ys-cart-*',
		'ys-admin-menu',
		'ys-mcp',
		'ys-translatepress-addons',
		'ys-aitranslate-via-translatepress',
		'ys-paynow-shipping',
		'ys-helcim-*',
		'ys-shopline-*',
		'yangsheep-*',
	];

	/** 掃描時略過的資料夾。 */
	private const SKIP_DIRS = [ 'vendor', 'node_modules', '.git', '.github', 'tests', 'languages' ];

	/** 可讀的文件副檔名。 */
	private const DOC_EXT = [ 'md', 'txt', 'json' ];

	/** 單檔上限。 */
	public const DOC_MAX_BYTES = 204800;

	/** @var array<string, array<string, mixed>>|null 本次請求的外掛清單快取。 */
	private static ?array $plugins = null;

	/**
	 * 候選外掛（含被排除的，excluded 寫原因）。
	 *
	 * @return array<string, array<string, mixed>> slug => {slug, name, version, text_domain, file, dir, mu, excluded}
	 */
	public static function candidates(): array {
		$out    = [];
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		foreach ( array_unique( $active ) as $basename ) {
			$basename = (string) $basename;
			$parts    = explode( '/', $basename );
			$slug     = 1 === count( $parts ) ? preg_replace( '/\.php$/', '', $parts[0] ) : $parts[0];
			if ( 0 !== stripos( (string) $slug, 'ys-' ) && 0 !== stripos( (string) $slug, 'yangsheep-' ) ) {
				continue;
			}
			$file = WP_PLUGIN_DIR . '/' . $basename;
			if ( ! is_file( $file ) ) {
				continue;
			}
			$out[ strtolower( (string) $slug ) ] = self::describe( strtolower( (string) $slug ), $file, 1 === count( $parts ) ? '' : WP_PLUGIN_DIR . '/' . $parts[0], false );
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			foreach ( (array) glob( WPMU_PLUGIN_DIR . '/*.php' ) as $file ) {
				$slug = strtolower( basename( (string) $file, '.php' ) );
				if ( 0 === strpos( $slug, 'ys-' ) && ! isset( $out[ $slug ] ) ) {
					$out[ $slug ] = self::describe( $slug, (string) $file, '', true );
				}
			}
		}
		/**
		 * 調整 ys-components 的候選外掛（可加、可移除、可改 excluded）。
		 *
		 * @param array<string, array<string, mixed>> $out slug => 資訊；excluded 非空字串＝排除（字串是原因）。
		 */
		$filtered = apply_filters( 'ys_mcp_component_plugins', $out );
		return is_array( $filtered ) ? $filtered : $out;
	}

	/**
	 * 列入的外掛（排除後），附各類元件。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function plugins(): array {
		if ( null !== self::$plugins ) {
			return self::$plugins;
		}
		$out = [];
		foreach ( self::candidates() as $slug => $info ) {
			if ( ! is_array( $info ) || '' !== (string) ( $info['excluded'] ?? '' ) ) {
				continue;
			}
			$out[ $slug ] = $info + self::scan( $info );
		}
		self::$plugins = $out;
		return $out;
	}

	/**
	 * 一個外掛的掃描快取鍵：外掛代稱、版本、主檔與已註冊類型的簽章（任一個變了就換鍵）。
	 *
	 * @param array<string, mixed> $info 外掛資訊（slug、version、file）。
	 */
	public static function cache_key( array $info ): string {
		return self::CACHE_PREFIX . md5( ( $info['slug'] ?? '' ) . '|' . ( $info['version'] ?? '' ) . '|' . ( $info['file'] ?? '' ) . '|' . self::registry_signature() );
	}

	/**
	 * 一個外掛的元件（區塊、短代碼、內容類型、分類、版型）。
	 *
	 * @param array<string, mixed> $info 外掛資訊。
	 * @return array<string, mixed>
	 */
	private static function scan( array $info ): array {
		$cache_key = self::cache_key( $info );
		$cached    = YSCacheStore::get( $cache_key );
		if ( is_array( $cached ) && isset( $cached['block_files'], $cached['types'], $cached['taxonomies'] ) ) {
			$static = $cached;
		} else {
			$static = [
				'block_files' => self::block_json_files( $info ),
				'types'       => [],
				'taxonomies'  => [],
			];
			$source = self::source_text( $info );
			$custom = self::custom_types();
			if ( false !== stripos( $source, 'register_post_type' ) ) {
				foreach ( $custom['types'] as $type ) {
					if ( self::has_literal( $source, $type ) ) {
						$static['types'][] = $type;
					}
				}
			}
			if ( false !== stripos( $source, 'register_taxonomy' ) ) {
				foreach ( $custom['taxonomies'] as $tax ) {
					if ( self::has_literal( $source, $tax ) ) {
						$static['taxonomies'][] = $tax;
					}
				}
			}
			YSCacheStore::set( $cache_key, $static, self::CACHE_TTL );
		}

		// 區塊：block.json 對到的＋同命名空間的。
		$registered = \WP_Block_Type_Registry::get_instance()->get_all_registered();
		$blocks     = [];
		$namespaces = [];
		foreach ( $static['block_files'] as $name => $rel ) {
			if ( isset( $registered[ $name ] ) ) {
				$blocks[ $name ]                           = $rel;
				$namespaces[ strtok( (string) $name, '/' ) ] = true;
			}
		}
		foreach ( array_keys( $registered ) as $name ) {
			if ( ! isset( $blocks[ $name ] ) && isset( $namespaces[ strtok( (string) $name, '/' ) ] ) ) {
				$blocks[ $name ] = '';
			}
		}
		ksort( $blocks );
		$namespaces = array_keys( $namespaces );

		// 名稱前綴退路（例 ys-lc → ys_lc_）。
		$prefixes = array_map( static fn( $ns ) => str_replace( '-', '_', $ns ) . '_', $namespaces );
		$custom   = self::custom_types();
		$types    = $static['types'];
		$taxes    = $static['taxonomies'];
		foreach ( $prefixes as $prefix ) {
			foreach ( $custom['types'] as $type ) {
				if ( 0 === strpos( $type, $prefix ) && ! in_array( $type, $types, true ) ) {
					$types[] = $type;
				}
			}
			foreach ( $custom['taxonomies'] as $tax ) {
				if ( 0 === strpos( $tax, $prefix ) && ! in_array( $tax, $taxes, true ) ) {
					$taxes[] = $tax;
				}
			}
		}
		$types = array_values( array_filter( $types, 'post_type_exists' ) );
		$taxes = array_values( array_filter( $taxes, 'taxonomy_exists' ) );

		return [
			'blocks'           => $blocks,
			'block_namespaces' => $namespaces,
			'shortcodes'       => self::shortcodes_of( $info ),
			'post_types'       => $types,
			'taxonomies'       => $taxes,
			'patterns'         => self::patterns_of( $info, $namespaces ),
		];
	}

	/**
	 * 某外掛的短代碼：tag => {callback, file}。
	 *
	 * @param array<string, mixed> $info 外掛資訊。
	 * @return array<string, array<string, mixed>>
	 */
	private static function shortcodes_of( array $info ): array {
		global $shortcode_tags;
		$out = [];
		foreach ( (array) $shortcode_tags as $tag => $callback ) {
			$ref = self::reflect( $callback );
			if ( null === $ref ) {
				continue;
			}
			$file = (string) $ref->getFileName();
			if ( self::file_belongs( $file, $info ) ) {
				$out[ (string) $tag ] = [
					'callback'   => self::callback_label( $callback, $ref ),
					'file'       => self::relative( $file, $info ),
					'attributes' => self::shortcode_atts( $ref ),
				];
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 某外掛的版型：name => 相對路徑或空字串。
	 *
	 * @param array<string, mixed> $info       外掛資訊。
	 * @param string[]             $namespaces 區塊命名空間。
	 * @return array<string, string>
	 */
	private static function patterns_of( array $info, array $namespaces ): array {
		if ( ! class_exists( '\WP_Block_Patterns_Registry' ) ) {
			return [];
		}
		$prefixes = array_merge( $namespaces, [ (string) $info['slug'] ] );
		$out      = [];
		foreach ( \WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			$name = (string) ( $pattern['name'] ?? '' );
			$path = (string) ( $pattern['filePath'] ?? '' );
			if ( '' !== $path ? self::file_belongs( $path, $info ) : self::name_has_prefix( $name, $prefixes ) ) {
				$out[ $name ] = '' !== $path ? self::relative( $path, $info ) : '';
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 區塊屬於哪個外掛（slug），不屬於任何自家外掛回空字串。
	 *
	 * @param string $block 區塊名。
	 */
	public static function plugin_of_block( string $block ): string {
		foreach ( self::plugins() as $slug => $info ) {
			if ( array_key_exists( $block, $info['blocks'] ) ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * 區塊的 block.json 內容（找不到回 null）。
	 *
	 * @param string $block 區塊名。
	 * @return array<string, mixed>|null
	 */
	public static function block_json( string $block ): ?array {
		$slug = self::plugin_of_block( $block );
		if ( '' === $slug ) {
			return null;
		}
		$info = self::plugins()[ $slug ];
		$rel  = (string) $info['blocks'][ $block ];
		if ( '' === $rel || '' === (string) $info['dir'] ) {
			return null;
		}
		$path = self::safe_doc_path( (string) $info['dir'], $rel );
		if ( is_wp_error( $path ) ) {
			return null;
		}
		$json = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 讀本機外掛檔。
		return is_array( $json ) ? $json : null;
	}

	/**
	 * 外掛內文件的安全路徑：只准 .md／.txt／.json、不准 ..、不准絕對路徑、json 檔名不能像秘密、realpath 必須在外掛資料夾內、單檔 ≤ 200 KB。
	 *
	 * @param string $plugin_dir 外掛資料夾。
	 * @param string $rel        相對路徑。
	 * @return string|\WP_Error 絕對路徑。
	 */
	public static function safe_doc_path( string $plugin_dir, string $rel ) {
		$rel = str_replace( '\\', '/', trim( $rel ) );
		if ( '' === $rel || false !== strpos( $rel, "\0" ) || 0 === strpos( $rel, '/' ) || preg_match( '#^[a-z]:#i', $rel ) || preg_match( '#(^|/)\.\.(/|$)#', $rel ) || preg_match( '#(^|/)\.#', $rel ) ) {
			return new \WP_Error( 'ys_mcp_comp_bad_path', '路徑不合法（不能用絕對路徑、..、隱藏檔）。' );
		}
		$ext = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, self::DOC_EXT, true ) ) {
			return new \WP_Error( 'ys_mcp_comp_bad_ext', '只能讀 .md、.txt、.json。' );
		}
		if ( ( 'json' === $ext && preg_match( '/secret|key|credential|token|auth|password|passwd/i', basename( $rel ) ) ) || self::is_sensitive_doc_name( $rel ) ) {
			return new \WP_Error( 'ys_mcp_comp_sensitive', '這個檔名看起來像金鑰、密碼或憑證，不讀。' );
		}
		$base = realpath( $plugin_dir );
		$real = realpath( rtrim( $plugin_dir, '/\\' ) . '/' . $rel );
		if ( false === $base || false === $real || ! is_file( $real ) ) {
			return new \WP_Error( 'ys_mcp_comp_not_found', '找不到這個檔案。' );
		}
		$base = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/';
		if ( 0 !== strpos( str_replace( '\\', '/', $real ), $base ) ) {
			return new \WP_Error( 'ys_mcp_comp_bad_path', '檔案不在這個外掛的資料夾內。' );
		}
		if ( filesize( $real ) > self::DOC_MAX_BYTES ) {
			return new \WP_Error( 'ys_mcp_comp_too_large', '檔案超過 200 KB。' );
		}
		return $real;
	}

	/**
	 * 文件檔名（.md／.txt／.json 都適用）像不像放秘密的：檔名含 secret、credential、password、passwd、api key、private key、
	 * htpasswd、id_rsa，或以 -／_／. 切開後有一段是 token(s)、key(s)、apikey(s)、auth、env、dotenv、wp-config。
	 *
	 * @param string $rel 相對路徑。
	 */
	public static function is_sensitive_doc_name( string $rel ): bool {
		$name = strtolower( (string) pathinfo( str_replace( '\\', '/', $rel ), PATHINFO_FILENAME ) );
		if ( 1 === preg_match( '/secret|credential|passw|api[_-]?key|private[_-]?key|htpasswd|id_rsa|id_ed25519/', $name ) ) {
			return true;
		}
		$segments = preg_split( '/[-_.\s]+/', $name ) ?: [];
		return [] !== array_intersect( $segments, [ 'token', 'tokens', 'key', 'keys', 'apikey', 'apikeys', 'auth', 'env', 'dotenv', 'wpconfig' ] )
			|| false !== strpos( $name, 'wp-config' );
	}

	/**
	 * 讀外掛文件給 AI：去掉私用區字元、遮蔽內容裡的秘密（金鑰、權杖、私鑰、password: 之類）。
	 *
	 * @param string $abs safe_doc_path 回的絕對路徑。
	 */
	public static function read_doc( string $abs ): string {
		return YSSecretMasker::mask_text( self::strip_pua( (string) file_get_contents( $abs ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 讀本機外掛檔。
	}

	/**
	 * 外掛裡可讀的文件清單（深度 ≤ 4）。
	 *
	 * @param array<string, mixed> $info 外掛資訊。
	 * @return array{files: array<int, array<string, mixed>>, other_files: int}
	 */
	public static function doc_tree( array $info ): array {
		$dir = (string) $info['dir'];
		if ( '' === $dir ) {
			return [
				'files'       => [],
				'other_files' => 1,
			];
		}
		$files = [];
		$other = 0;
		foreach ( self::walk( $dir, 4, [ 'assets', 'images', 'img', 'fonts', 'build' ] ) as $abs ) {
			$rel = self::relative( $abs, $info );
			if ( is_wp_error( self::safe_doc_path( $dir, $rel ) ) ) {
				++$other;
				continue;
			}
			$files[] = [
				'path'  => $rel,
				'bytes' => (int) filesize( $abs ),
			];
		}
		return [
			'files'       => $files,
			'other_files' => $other,
		];
	}

	/**
	 * README 的段落裡提到某字串的（上限 4 KB）。
	 *
	 * @param array<string, mixed> $info   外掛資訊。
	 * @param string               $needle 要找的字。
	 */
	public static function readme_excerpt( array $info, string $needle ): string {
		$dir = (string) $info['dir'];
		if ( '' === $dir ) {
			return '';
		}
		$out = '';
		foreach ( [ 'README.md', 'readme.md', 'readme.txt', 'docs/README.md', 'DEVELOPMENT.md' ] as $rel ) {
			$path = self::safe_doc_path( $dir, $rel );
			if ( is_wp_error( $path ) ) {
				continue;
			}
			foreach ( preg_split( '/\n\s*\n/', self::read_doc( $path ) ) ?: [] as $para ) {
				if ( false !== stripos( $para, $needle ) ) {
					$out .= trim( $para ) . "\n\n";
					if ( strlen( $out ) > 4096 ) {
						return mb_strcut( $out, 0, 4096 );
					}
				}
			}
		}
		return trim( $out );
	}

	/**
	 * 去掉 Unicode 私用區字元（模組編輯模式用的記號）。
	 *
	 * @param string $text 文字。
	 */
	public static function strip_pua( string $text ): string {
		return (string) preg_replace( '/[\x{E000}-\x{F8FF}]/u', '', $text );
	}

	/**
	 * 檔案是不是在外掛裡（mu 單檔外掛只比對檔案本身）。
	 *
	 * @param string               $file 檔案。
	 * @param array<string, mixed> $info 外掛資訊。
	 */
	public static function file_belongs( string $file, array $info ): bool {
		if ( '' === $file ) {
			return false;
		}
		$file = str_replace( '\\', '/', (string) ( realpath( $file ) ?: $file ) );
		$dir  = (string) $info['dir'];
		if ( '' === $dir ) {
			return str_replace( '\\', '/', (string) ( realpath( (string) $info['file'] ) ?: $info['file'] ) ) === $file;
		}
		$dir = rtrim( str_replace( '\\', '/', (string) ( realpath( $dir ) ?: $dir ) ), '/' ) . '/';
		return 0 === strpos( $file, $dir );
	}

	/**
	 * 相對於外掛資料夾的路徑（不回完整路徑）。
	 *
	 * @param string               $file 檔案。
	 * @param array<string, mixed> $info 外掛資訊。
	 */
	public static function relative( string $file, array $info ): string {
		$file = str_replace( '\\', '/', (string) ( realpath( $file ) ?: $file ) );
		$dir  = (string) $info['dir'];
		if ( '' === $dir ) {
			return basename( $file );
		}
		$dir = rtrim( str_replace( '\\', '/', (string) ( realpath( $dir ) ?: $dir ) ), '/' ) . '/';
		return 0 === strpos( $file, $dir ) ? substr( $file, strlen( $dir ) ) : basename( $file );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 外掛基本資料與排除原因。
	 *
	 * @param string $slug 代稱。
	 * @param string $file 主檔。
	 * @param string $dir  資料夾（單檔外掛空字串）。
	 * @param bool   $mu   是否 mu-plugin。
	 * @return array<string, mixed>
	 */
	private static function describe( string $slug, string $file, string $dir, bool $mu ): array {
		$data     = get_file_data(
			$file,
			[
				'name'        => 'Plugin Name',
				'version'     => 'Version',
				'text_domain' => 'Text Domain',
			]
		);
		$excluded = '';
		foreach ( self::DEFAULT_EXCLUDED as $rule ) {
			$hit = '*' === substr( $rule, -1 ) ? 0 === strpos( $slug, substr( $rule, 0, -1 ) ) : $slug === $rule;
			if ( $hit ) {
				$excluded = '產品型外掛（有自己的工具包或不屬於站台元件）';
				break;
			}
		}
		return [
			'slug'        => $slug,
			'name'        => '' !== (string) $data['name'] ? (string) $data['name'] : $slug,
			'version'     => (string) $data['version'],
			'text_domain' => (string) $data['text_domain'],
			'file'        => $file,
			'dir'         => $dir,
			'mu'          => $mu,
			'excluded'    => $excluded,
		];
	}

	/**
	 * 外掛資料夾裡的 block.json：區塊名 => 相對路徑。
	 *
	 * @param array<string, mixed> $info 外掛資訊。
	 * @return array<string, string>
	 */
	private static function block_json_files( array $info ): array {
		$dir = (string) $info['dir'];
		if ( '' === $dir ) {
			return [];
		}
		$out = [];
		foreach ( self::walk( $dir, 4, [] ) as $abs ) {
			if ( 'block.json' !== basename( $abs ) || filesize( $abs ) > self::DOC_MAX_BYTES ) {
				continue;
			}
			$json = json_decode( (string) file_get_contents( $abs ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$name = is_array( $json ) && isset( $json['name'] ) && is_string( $json['name'] ) ? $json['name'] : '';
			$rel  = self::relative( $abs, $info );
			// 同名時偏好 build/ 裡的（編譯後的才是實際註冊的）。
			if ( '' !== $name && ( ! isset( $out[ $name ] ) || 0 === strpos( $rel, 'build/' ) ) ) {
				$out[ $name ] = $rel;
			}
		}
		return $out;
	}

	/**
	 * 外掛 PHP 原始碼（合併，上限 8 MB）。
	 *
	 * @param array<string, mixed> $info 外掛資訊。
	 */
	private static function source_text( array $info ): string {
		$dir = (string) $info['dir'];
		if ( '' === $dir ) {
			return (string) file_get_contents( (string) $info['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		$text = '';
		foreach ( self::walk( $dir, 6, [ 'assets', 'build', 'templates' ] ) as $abs ) {
			if ( '.php' !== substr( $abs, -4 ) || filesize( $abs ) > 1048576 ) {
				continue;
			}
			$text .= (string) file_get_contents( $abs ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( strlen( $text ) > 8388608 ) {
				break;
			}
		}
		return $text;
	}

	/**
	 * 列出資料夾裡的檔案（略過 SKIP_DIRS 與 $skip）。
	 *
	 * @param string   $dir   資料夾。
	 * @param int      $depth 深度。
	 * @param string[] $skip  另外略過的資料夾名。
	 * @return string[]
	 */
	private static function walk( string $dir, int $depth, array $skip ): array {
		$out   = [];
		$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到就當空。
		if ( false === $items ) {
			return [];
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_link( $path ) ) {
				continue;
			}
			if ( is_dir( $path ) ) {
				if ( $depth > 1 && ! in_array( strtolower( $item ), array_merge( self::SKIP_DIRS, $skip ), true ) && '.' !== $item[0] ) {
					foreach ( self::walk( $path, $depth - 1, $skip ) as $sub ) {
						$out[] = $sub;
					}
				}
			} elseif ( is_file( $path ) ) {
				$out[] = $path;
			}
			if ( count( $out ) > 3000 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * 非內建的內容類型與分類。
	 *
	 * @return array{types: string[], taxonomies: string[]}
	 */
	private static function custom_types(): array {
		return [
			'types'      => array_values( get_post_types( [ '_builtin' => false ], 'names' ) ),
			'taxonomies' => array_values( get_taxonomies( [ '_builtin' => false ], 'names' ) ),
		];
	}

	/** 目前註冊的類型、分類簽章（換了就重掃）。 */
	private static function registry_signature(): string {
		$c = self::custom_types();
		return md5( implode( ',', $c['types'] ) . '|' . implode( ',', $c['taxonomies'] ) );
	}

	/**
	 * 原始碼裡有沒有 'name' 或 "name" 字面值。
	 *
	 * @param string $source 原始碼。
	 * @param string $name   名稱。
	 */
	private static function has_literal( string $source, string $name ): bool {
		return false !== strpos( $source, "'" . $name . "'" ) || false !== strpos( $source, '"' . $name . '"' );
	}

	/**
	 * 名稱是否以某個前綴加 / 或 - 開頭。
	 *
	 * @param string   $name     名稱。
	 * @param string[] $prefixes 前綴。
	 */
	private static function name_has_prefix( string $name, array $prefixes ): bool {
		foreach ( $prefixes as $prefix ) {
			if ( '' !== $prefix && ( 0 === strpos( $name, $prefix . '/' ) || 0 === strpos( $name, $prefix . '-' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * callback 的 Reflection。
	 *
	 * @param mixed $callback callback。
	 * @return \ReflectionFunctionAbstract|null
	 */
	private static function reflect( $callback ): ?\ReflectionFunctionAbstract {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				return new \ReflectionMethod( $callback[0], (string) $callback[1] );
			}
			if ( is_string( $callback ) || $callback instanceof \Closure ) {
				return new \ReflectionFunction( $callback );
			}
			if ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				return new \ReflectionMethod( $callback, '__invoke' );
			}
		} catch ( \ReflectionException $e ) {
			return null;
		}
		return null;
	}

	/**
	 * callback 的顯示名稱。
	 *
	 * @param mixed                       $callback callback。
	 * @param \ReflectionFunctionAbstract $ref      Reflection。
	 */
	private static function callback_label( $callback, \ReflectionFunctionAbstract $ref ): string {
		if ( $ref instanceof \ReflectionMethod ) {
			return $ref->getDeclaringClass()->getName() . '::' . $ref->getName();
		}
		if ( $callback instanceof \Closure || 0 === strpos( $ref->getName(), '{closure' ) ) {
			return '匿名函式（' . basename( (string) $ref->getFileName() ) . ':' . (int) $ref->getStartLine() . '）';
		}
		return $ref->getName();
	}

	/**
	 * 盡力而為：callback 原始碼裡 shortcode_atts( [ 'a' => …, ] 的鍵。
	 *
	 * @param \ReflectionFunctionAbstract $ref Reflection。
	 * @return string[]|null
	 */
	private static function shortcode_atts( \ReflectionFunctionAbstract $ref ): ?array {
		$file = (string) $ref->getFileName();
		if ( '' === $file || ! is_readable( $file ) ) {
			return null;
		}
		$lines = file( $file );
		if ( false === $lines ) {
			return null;
		}
		$code = implode( '', array_slice( $lines, max( 0, (int) $ref->getStartLine() - 1 ), (int) $ref->getEndLine() - (int) $ref->getStartLine() + 1 ) );
		if ( ! preg_match( '/shortcode_atts\s*\(\s*(?:array\s*\(|\[)(.*?)(?:\)|\])\s*,/s', $code, $m ) ) {
			return null;
		}
		preg_match_all( '/[\'"]([a-zA-Z0-9_-]+)[\'"]\s*=>/', $m[1], $keys );
		return [] === $keys[1] ? null : array_values( array_unique( $keys[1] ) );
	}
}
