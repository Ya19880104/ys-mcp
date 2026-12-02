<?php
/**
 * 自建模組註冊點：檔案與文章類型的歸屬（0.3.0-beta.1 模組註冊）
 *
 * - owner_of_file()：檔案在哪個外掛（資料夾或單檔）、mu-plugin（根目錄單檔或子資料夾）或目前佈景（子主題）裡。
 *   註冊點用它判斷「是誰在註冊」（呼叫 $registrar->module() 的檔案），不信任模組自己報的名字。
 *   父主題（template）不算：子主題才是站台模組。
 * - record_post_type()：registered_post_type 時記下呼叫 register_post_type 的檔案，post_type_owner() 用它判斷文章類型是誰註冊的。
 *   YS MCP 主檔載入時就掛上，之後（init）註冊的類型都記得到；記不到的（太早註冊或核心類型）一律當成「看不出歸屬」，只會更嚴。
 * - relative()：給後台與工具看的相對路徑（plugins/…、mu-plugins/…、themes/…），不露主機絕對路徑。
 * - 身分（sec030）：代稱可能撞名（外掛資料夾 foo、單檔外掛 foo.php、mu-plugin foo.php 或 mu-plugins/foo、子主題），
 *   比對歸屬一律用完整身分 id：plugin:<代稱>/（資料夾）、plugin:<代稱>.php（單檔）、mu:<代稱>（mu 根目錄單檔與同名子資料夾
 *   視為同一個：常見的 loader 寫法）、theme:<stylesheet>。
 * - 符號連結（sec030）：外掛資料夾是符號連結時，PHP 回報的檔名是真實路徑；用核心的 $wp_plugin_paths（啟用中的外掛才有）
 *   把真實路徑對回外掛資料夾（跟 plugin_basename() 同一套）。last030：mu-plugins 根目錄裡的符號連結（子資料夾或 .php 檔）
 *   與目前佈景資料夾的符號連結也對回去（核心沒有登錄這兩種的真實路徑，這裡自己看 realpath）。
 * - 大小寫（last030）：身分 id 一律小寫；站上有只差大小寫的資料夾或檔名時 identities_of() 列出各變體 → 註冊點當撞名拒收。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

defined( 'ABSPATH' ) || exit;

final class YSModuleOwnership {

	/** @var array<string, string> 文章類型 => 呼叫 register_post_type 的檔案（同一請求內）。 */
	private static array $post_type_files = [];

	/**
	 * registered_post_type：記下呼叫 register_post_type 的檔案（核心類型略過）。
	 *
	 * @param string $post_type 類型。
	 * @param mixed  $object    WP_Post_Type。
	 */
	public static function record_post_type( $post_type, $object = null ): void {
		if ( ! is_string( $post_type ) || '' === $post_type || ( $object instanceof \WP_Post_Type && $object->_builtin ) ) {
			return;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- 只取呼叫位置的檔名判斷歸屬，不輸出。
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 ) as $frame ) {
			if ( 'register_post_type' === ( $frame['function'] ?? '' ) && ! isset( $frame['class'] ) && isset( $frame['file'] ) ) {
				self::$post_type_files[ $post_type ] = (string) $frame['file'];
				return;
			}
		}
	}

	/**
	 * 文章類型是哪個外掛、mu-plugin 或佈景註冊的（完整身分；看不出來回 null）。
	 *
	 * @param string $post_type 類型。
	 * @return array{slug: string, kind: string, dir: string, id: string}|null
	 */
	public static function post_type_owner( string $post_type ): ?array {
		$file = self::$post_type_files[ $post_type ] ?? '';
		if ( '' === $file ) {
			return null;
		}
		return self::owner_of_file( $file );
	}

	/**
	 * 檔案的擁有者。
	 *
	 * @param string $file 檔案（可以不存在：只比路徑）。
	 * @return array{slug: string, kind: string, dir: string, id: string}|null 認不出來回 null。
	 */
	public static function owner_of_file( string $file ): ?array {
		if ( '' === $file ) {
			return null;
		}
		foreach ( self::forms( $file ) as $path ) {
			$hit = self::match( $path );
			if ( null !== $hit ) {
				return $hit;
			}
		}
		return null;
	}

	/**
	 * 完整身分 id（見檔頭）。
	 *
	 * @param string $kind plugin／mu／theme。
	 * @param string $slug 代稱（佈景是 theme-<stylesheet>）。
	 * @param string $dir  資料夾（外掛單檔、mu 根目錄單檔是空字串）。
	 */
	public static function identity( string $kind, string $slug, string $dir ): string {
		$slug = strtolower( $slug );
		switch ( $kind ) {
			case 'mu':
				return 'mu:' . $slug;
			case 'theme':
				return 'theme:' . ( 0 === strpos( $slug, 'theme-' ) ? substr( $slug, 6 ) : $slug );
			default:
				return 'plugin:' . $slug . ( '' === $dir ? '.php' : '/' );
		}
	}

	/**
	 * 站上同一個代稱的所有身分：外掛目錄與 mu-plugins 根目錄的 .php 檔與資料夾（不管有沒有外掛標頭：
	 * 沒標頭的資料夾一樣可能被別的檔案載入、呼叫註冊點）、外掛清單 get_plugins()、目前佈景。
	 * 註冊點收件時用：呼叫者的身分跟這裡任何一個不同 → 代稱撞名，整筆拒收（sec030）。
	 * 只差大小寫的資料夾或檔名（Foo/ 與 foo/，last030）：身分 id 是小寫（同一個），分不清是誰 → 每個變體列成保留原本大小寫的
	 * 不同身分（plugin:Foo/、plugin:foo/），收件時一定跟呼叫者的小寫 id 不同 → 撞名整筆拒收（兩邊都拒）。
	 *
	 * @param string $slug 代稱。
	 * @return string[] 身分 id。
	 */
	public static function identities_of( string $slug ): array {
		$slug  = strtolower( $slug );
		$names = []; // 身分 id => 站上實際的名稱（保留大小寫）=> 種類與資料夾。
		$note  = static function ( string $kind, string $name, string $dir ) use ( &$names ): void {
			$names[ self::identity( $kind, $name, $dir ) ][ $name ] = [ $kind, $dir ];
		};
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( (array) get_plugins() ) as $basename ) {
			$parts = explode( '/', (string) $basename );
			$name  = 1 === count( $parts ) ? (string) preg_replace( '/\.php$/i', '', $parts[0] ) : $parts[0];
			if ( strtolower( $name ) === $slug ) {
				$note( 'plugin', $name, 1 === count( $parts ) ? '' : $parts[0] );
			}
		}
		foreach ( [ 'plugin' => defined( 'WP_PLUGIN_DIR' ) ? (string) WP_PLUGIN_DIR : '', 'mu' => defined( 'WPMU_PLUGIN_DIR' ) ? (string) WPMU_PLUGIN_DIR : '' ] as $kind => $root ) {
			if ( '' === $root || ! is_dir( $root ) ) {
				continue;
			}
			foreach ( (array) @scandir( $root ) as $item ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到就當空。
				$item = (string) $item;
				if ( '' === $item || '.' === $item[0] ) {
					continue;
				}
				$is_php = 1 === preg_match( '/\.php$/i', $item ) && is_file( $root . '/' . $item );
				$name   = $is_php ? (string) preg_replace( '/\.php$/i', '', $item ) : $item;
				if ( strtolower( $name ) !== $slug || ( ! $is_php && ! is_dir( $root . '/' . $item ) ) ) {
					continue;
				}
				$note( $kind, $name, $is_php ? '' : $root . '/' . $item );
			}
		}
		$stylesheet = function_exists( 'get_stylesheet' ) ? (string) get_stylesheet() : '';
		if ( '' !== $stylesheet && 'theme-' . strtolower( $stylesheet ) === $slug ) {
			$note( 'theme', 'theme-' . $stylesheet, '' );
		}
		$out = [];
		foreach ( $names as $id => $variants ) {
			if ( count( $variants ) < 2 ) {
				$out[] = (string) $id;
				continue;
			}
			foreach ( $variants as $name => [ $kind, $dir ] ) {
				$out[] = self::cased_identity( (string) $kind, (string) $name, (string) $dir );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * 保留大小寫的身分寫法（只用來列出只差大小寫的撞名變體，last030）。
	 *
	 * @param string $kind plugin／mu／theme。
	 * @param string $name 站上實際的名稱（佈景是 theme-<stylesheet>）。
	 * @param string $dir  資料夾（單檔是空字串）。
	 */
	private static function cased_identity( string $kind, string $name, string $dir ): string {
		switch ( $kind ) {
			case 'mu':
				return 'mu:' . $name;
			case 'theme':
				return 'theme:' . ( 0 === stripos( $name, 'theme-' ) ? substr( $name, 6 ) : $name );
			default:
				return 'plugin:' . $name . ( '' === $dir ? '.php' : '/' );
		}
	}

	/**
	 * 給人看的相對路徑（plugins/<…>、mu-plugins/<…>、themes/<…>）；不在這三處的只留檔名。
	 *
	 * @param string $file 檔案。
	 */
	public static function relative( string $file ): string {
		if ( '' === $file ) {
			return '';
		}
		foreach ( self::forms( $file ) as $path ) {
			foreach ( self::bases() as $label => $base ) {
				foreach ( $base as $root ) {
					if ( 0 === strpos( $path, $root ) ) {
						return $label . '/' . substr( $path, strlen( $root ) );
					}
				}
			}
		}
		return basename( self::slashes( $file ) );
	}

	/**
	 * 把文字裡的主機絕對路徑換掉（sec030：例外訊息、錯誤紀錄會帶檔名，後台不露主機路徑）。
	 * 外掛、mu-plugins、佈景底下的換成 relative() 的寫法；其他在 ABSPATH 或 WP_CONTENT_DIR 底下的換成「…/檔名」；
	 * WordPress 以外的絕對路徑（站台帳號家目錄、/tmp、Windows 磁碟路徑…，至少兩段）也換成「…/檔名」。
	 * last030：file: 網址（file:///…、file://主機/…、file:///C:/…）先拿掉 file: 再照一般路徑處理；
	 * UNC 網路路徑（\\server\share\…，反斜線換成斜線後是 //server/share/…）也換成「…/檔名」。
	 * 代價：訊息裡像 /wp/v2/posts 這種兩段以上、前面不是字母數字的斜線路徑也會變成「…/posts」；
	 * 協定相對網址（//cdn.example.com/a/b.js，前面不是冒號）也會變成「…/b.js」。https:// 這類網址前面是冒號，不會中。
	 *
	 * @param string $text 文字。
	 */
	public static function scrub_paths( string $text ): string {
		if ( '' === $text ) {
			return '';
		}
		$text = str_replace( '\\', '/', $text );
		// file:///abs → /abs；file://host/share → //host/share（UNC）；file:/abs → /abs。
		$text = (string) preg_replace_callback(
			'#\bfile:(/{1,3})#i',
			static fn( array $m ): string => 2 === strlen( (string) $m[1] ) ? '//' : '/',
			$text
		);
		return self::scrub_other_paths( self::scrub_wp_paths( $text ) );
	}

	/**
	 * WordPress 底下（外掛、mu-plugins、佈景、WP_CONTENT_DIR、ABSPATH 與它們的真實路徑）的絕對路徑換成相對寫法。
	 *
	 * @param string $text 文字。
	 */
	private static function scrub_wp_paths( string $text ): string {
		$roots = [];
		foreach ( self::bases() as $base ) {
			foreach ( $base as $root ) {
				$roots[] = rtrim( $root, '/' );
			}
		}
		foreach ( self::mapped_roots() as $real => $unused ) {
			$roots[] = rtrim( (string) $real, '/' );
		}
		foreach ( [ defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : '', defined( 'ABSPATH' ) ? (string) ABSPATH : '' ] as $root ) {
			if ( '' === $root ) {
				continue;
			}
			$roots[] = rtrim( self::slashes( $root ), '/' );
			$real    = realpath( $root );
			if ( is_string( $real ) && '' !== $real ) {
				$roots[] = rtrim( self::slashes( $real ), '/' );
			}
		}
		$roots = array_values( array_unique( array_filter( $roots, static fn( $r ) => strlen( (string) $r ) > 1 ) ) );
		if ( [] === $roots ) {
			return $text;
		}
		usort( $roots, static fn( $a, $b ) => strlen( (string) $b ) <=> strlen( (string) $a ) );
		$text    = str_replace( '\\', '/', $text );
		$pattern = '#(?:' . implode( '|', array_map( static fn( $r ) => preg_quote( (string) $r, '#' ), $roots ) ) . ')(?:/[^\s\'"<>()\[\]{},;]*)?#';
		$out     = preg_replace_callback(
			$pattern,
			static function ( array $m ): string {
				$path = rtrim( (string) $m[0], '.:' );
				$tail = substr( (string) $m[0], strlen( $path ) );
				$rel  = self::relative( $path );
				return ( $rel === basename( $path ) ? '…/' . $rel : $rel ) . $tail;
			},
			$text
		);
		return is_string( $out ) ? $out : $text;
	}

	/**
	 * 剩下的絕對路徑（WordPress 以外）換成「…/檔名」：Unix 的 /a/b…（前面不是字母數字、點、冒號、斜線，網址的路徑不會中）
	 * 與 Windows 的 C:/a…、UNC 的 //server/share/…（反斜線已在 scrub_paths() 換成斜線）。
	 *
	 * @param string $text 文字。
	 */
	private static function scrub_other_paths( string $text ): string {
		$seg  = '[^\s\'"<>()\[\]{},;/]';
		$swap = static function ( array $m ): string {
			$path = rtrim( (string) $m[0], '.:' );
			$tail = substr( (string) $m[0], strlen( $path ) );
			$base = basename( rtrim( $path, '/' ) );
			return '…/' . $base . $tail;
		};
		// UNC（//server/share/…，last030）：前面不是字母數字、點、冒號、斜線（https:// 不會中）。
		$out = preg_replace_callback( '#(?<![\w.:/~-])//' . $seg . '+/(?:' . $seg . '+/)*' . $seg . '*#u', $swap, $text );
		$out = is_string( $out ) ? $out : $text;
		$end = preg_replace_callback( '#(?<![\w.:/~-])(?:[A-Za-z]:)?/(?:' . $seg . '+/)+' . $seg . '*#u', $swap, $out );
		return is_string( $end ) ? $end : $out;
	}

	/** 清請求內的類型紀錄（自我測試用）。 */
	public static function forget_post_type( string $post_type ): void {
		unset( self::$post_type_files[ $post_type ] );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 一個檔案要比對的寫法：符號連結對回的外掛路徑（優先）、原寫法、realpath。
	 *
	 * @param string $file 檔案。
	 * @return string[]
	 */
	private static function forms( string $file ): array {
		$plain = self::slashes( $file );
		$real  = realpath( $file );
		$real  = is_string( $real ) && '' !== $real ? self::slashes( $real ) : '';
		$forms = [];
		foreach ( array_filter( [ $plain, $real ] ) as $path ) {
			foreach ( self::mapped_roots() as $realdir => $dir ) {
				// 資料夾對資料夾（路徑在底下）或檔案對檔案（mu-plugins 根目錄的 .php 是符號連結，last030）。
				if ( $path === $realdir || 0 === strpos( $path, $realdir . '/' ) ) {
					$forms[] = $dir . substr( $path, strlen( $realdir ) );
					break;
				}
			}
		}
		$forms[] = $plain;
		if ( '' !== $real ) {
			$forms[] = $real;
		}
		return array_values( array_unique( $forms ) );
	}

	/**
	 * 真實路徑 => 站上的寫法（長的優先，跟 plugin_basename() 一樣 arsort）：
	 * - 核心 $wp_plugin_paths（外掛資料夾 => 真實路徑，wp_register_plugin_realpath() 登錄的，啟用中的外掛才有）反過來；
	 * - mu-plugins 根目錄裡的符號連結（子資料夾或 .php 檔，last030；核心不登錄 mu-plugin 的真實路徑）；
	 * - 目前佈景（子主題）資料夾是符號連結時（last030）。
	 * mu-plugins 與佈景的部分同一請求內記住（reset() 清）。
	 *
	 * @return array<string, string>
	 */
	private static function mapped_roots(): array {
		global $wp_plugin_paths;
		$out = [];
		if ( is_array( $wp_plugin_paths ) ) {
			foreach ( $wp_plugin_paths as $dir => $realdir ) {
				$dir     = rtrim( self::slashes( (string) $dir ), '/' );
				$realdir = rtrim( self::slashes( (string) $realdir ), '/' );
				if ( '' !== $dir && '' !== $realdir && $dir !== $realdir ) {
					$out[ $realdir ] = $dir;
				}
			}
		}
		$out += self::linked_roots();
		uksort( $out, static fn( $a, $b ) => strlen( (string) $b ) <=> strlen( (string) $a ) );
		return $out;
	}

	/** @var array<string, array<string, string>> mu-plugins 與佈景的符號連結對應（鍵＝mu-plugins 路徑與佈景資料夾）。 */
	private static array $linked = [];

	/**
	 * mu-plugins 根目錄與目前佈景資料夾的符號連結：真實路徑 => 站上的寫法（last030）。
	 *
	 * @return array<string, string>
	 */
	private static function linked_roots(): array {
		$mu    = defined( 'WPMU_PLUGIN_DIR' ) ? rtrim( self::slashes( (string) WPMU_PLUGIN_DIR ), '/' ) : '';
		$theme = function_exists( 'get_stylesheet_directory' ) && function_exists( 'get_stylesheet' ) && '' !== (string) get_stylesheet() ? rtrim( self::slashes( (string) get_stylesheet_directory() ), '/' ) : '';
		$key   = $mu . '|' . $theme;
		if ( isset( self::$linked[ $key ] ) ) {
			return self::$linked[ $key ];
		}
		$out = [];
		if ( '' !== $mu && is_dir( $mu ) ) {
			foreach ( (array) @scandir( $mu ) as $item ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到就當空。
				$item = (string) $item;
				if ( '' === $item || '.' === $item[0] || ! is_link( $mu . '/' . $item ) ) {
					continue;
				}
				$real = realpath( $mu . '/' . $item );
				$real = is_string( $real ) && '' !== $real ? rtrim( self::slashes( $real ), '/' ) : '';
				if ( '' !== $real && $real !== $mu . '/' . $item ) {
					$out[ $real ] = $mu . '/' . $item;
				}
			}
		}
		if ( '' !== $theme && is_dir( $theme ) ) {
			$real = realpath( $theme );
			$real = is_string( $real ) && '' !== $real ? rtrim( self::slashes( $real ), '/' ) : '';
			if ( '' !== $real && $real !== $theme ) {
				$out[ $real ] = $theme;
			}
		}
		if ( count( self::$linked ) > 8 ) {
			self::$linked = [];
		}
		self::$linked[ $key ] = $out;
		return $out;
	}

	/** 清請求內記住的符號連結對應（YSModuleRegistrations::reset() 與自我測試用）。 */
	public static function reset(): void {
		self::$linked = [];
	}

	/**
	 * 一個路徑屬於誰。
	 *
	 * @param string $path 正規化過的路徑。
	 * @return array{slug: string, kind: string, dir: string, id: string}|null
	 */
	private static function match( string $path ): ?array {
		$bases = self::bases();
		foreach ( [ 'mu-plugins' => 'mu', 'plugins' => 'plugin' ] as $label => $kind ) {
			foreach ( $bases[ $label ] as $root ) {
				if ( 0 !== strpos( $path, $root ) ) {
					continue;
				}
				$rest  = substr( $path, strlen( $root ) );
				$first = (string) strtok( $rest, '/' );
				if ( '' === $first ) {
					return null;
				}
				$is_file = false === strpos( $rest, '/' );
				$slug    = strtolower( $is_file ? (string) preg_replace( '/\.php$/i', '', $first ) : $first );
				if ( '' === $slug ) {
					return null;
				}
				$dir = $is_file ? '' : rtrim( $root, '/' ) . '/' . $first;
				return [
					'slug' => $slug,
					'kind' => $kind,
					'dir'  => $dir,
					'id'   => self::identity( $kind, $slug, $dir ),
				];
			}
		}
		$stylesheet = function_exists( 'get_stylesheet' ) ? (string) get_stylesheet() : '';
		foreach ( $bases['themes'] as $root ) {
			// 只認目前佈景（子主題）自己的資料夾；父主題與其他佈景不算模組。
			$own = '' !== $stylesheet ? $root . $stylesheet . '/' : '';
			if ( '' !== $own && 0 === strpos( $path, $own ) ) {
				$slug = 'theme-' . strtolower( $stylesheet );
				return [
					'slug' => $slug,
					'kind' => 'theme',
					'dir'  => rtrim( $own, '/' ),
					'id'   => self::identity( 'theme', $slug, rtrim( $own, '/' ) ),
				];
			}
		}
		return null;
	}

	/**
	 * 三種位置的根目錄（每個都附 realpath 的寫法；結尾有 /）。
	 *
	 * @return array{plugins: string[], mu-plugins: string[], themes: string[]}
	 */
	private static function bases(): array {
		$roots = [
			'plugins'    => defined( 'WP_PLUGIN_DIR' ) ? (string) WP_PLUGIN_DIR : '',
			'mu-plugins' => defined( 'WPMU_PLUGIN_DIR' ) ? (string) WPMU_PLUGIN_DIR : '',
			'themes'     => function_exists( 'get_theme_root' ) ? (string) get_theme_root() : '',
		];
		$out   = [];
		foreach ( $roots as $label => $root ) {
			$out[ $label ] = [];
			if ( '' === $root ) {
				continue;
			}
			$out[ $label ][] = rtrim( self::slashes( $root ), '/' ) . '/';
			$real            = realpath( $root );
			if ( is_string( $real ) && '' !== $real ) {
				$out[ $label ][] = rtrim( self::slashes( $real ), '/' ) . '/';
			}
			$out[ $label ] = array_values( array_unique( $out[ $label ] ) );
		}
		return $out;
	}

	/**
	 * 反斜線換成斜線。
	 *
	 * @param string $path 路徑。
	 */
	private static function slashes( string $path ): string {
		return str_replace( '\\', '/', $path );
	}
}
