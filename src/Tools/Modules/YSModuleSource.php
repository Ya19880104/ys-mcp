<?php
/**
 * 自建模組：原始碼掃描、識別字與前綴推斷（設計稿 §2.1）
 *
 * 識別字（小寫、- 換 _）：代稱、Text Domain、常數前綴（define('ACME_VERSION' → acme）、類別前綴（Acme_Admin 出現兩次以上 → acme；
 * 常數與類別前綴都要對得上代稱或 Text Domain，見 prefix_matches_identity()；產品型外掛的封鎖識別字例外，常數前綴全收）、
 * 區塊命名空間（ys-acme → ys_acme）、原始碼 option／資料表字面值的第一段（要同時出現在代稱、Text Domain、名稱或命名空間裡）。
 * 停用字與 3 字元以下不收（太廣，會吃到別人的 option 與資料表）。佈景的 theme- 前綴拿掉。
 *
 * owns_name()：名稱是識別字本身或「識別字＋_」開頭 → 回前綴長度（多個吻合取最長），否則 0。transient 一律不算。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

defined( 'ABSPATH' ) || exit;

final class YSModuleSource {

	/** 太廣的識別字。 */
	private const STOP = [
		'ys', 'wp', 'wc', 'woocommerce', 'wordpress', 'plugin', 'plugins', 'theme', 'themes', 'admin', 'site', 'sites', 'core',
		'custom', 'block', 'blocks', 'the', 'class', 'app', 'api', 'rest', 'inc', 'includes', 'src', 'lib', 'main', 'my', 'acf',
		'cpt', 'page', 'post', 'posts', 'user', 'users', 'option', 'options', 'setting', 'settings', 'default', 'widget', 'widgets',
		'home', 'show', 'blog', 'template', 'stylesheet', 'upload', 'cron', 'rewrite', 'active', 'auto', 'db', 'yangsheep_design',
		'blocksy', 'greenshift', 'elementor', 'astra', 'kadence', 'generatepress', 'twentytwentyfive', 'twentytwentyfour',
		'jetpack', 'rank_math', 'yoast', 'gspb', 'ys_cart', 'ys_ec', 'ys_mcp', 'ys_hub', 'ys_admin_menu', 'fluentform', 'fluent',
	];

	/** 掃描時略過的資料夾。 */
	public const SKIP_DIRS = [ 'vendor', 'node_modules', '.git', '.github', 'tests', 'test', 'languages', 'dist-tests' ];

	/** 原始碼合併上限。 */
	private const MAX_SOURCE = 8388608;

	/**
	 * 識別字。
	 *
	 * @param array<string, mixed> $module slug、text_domain、name、namespaces、stop（額外停用字，例：父主題名）、
	 *                                     all_constant_prefixes（true＝常數前綴不對代稱，產品型外掛的封鎖識別字用）。
	 * @param string               $source 原始碼。
	 * @return string[]
	 */
	public static function tokens( array $module, string $source ): array {
		$stop  = array_map( [ self::class, 'normalize' ], array_map( 'strval', (array) ( $module['stop'] ?? [] ) ) );
		$slug  = (string) ( $module['slug'] ?? '' );
		$slug  = 0 === strpos( $slug, 'theme-' ) ? substr( $slug, 6 ) : $slug;
		$cands = [ $slug, (string) ( $module['text_domain'] ?? '' ) ];
		foreach ( (array) ( $module['namespaces'] ?? [] ) as $ns ) {
			$cands[] = (string) $ns;
		}
		// 常數前綴：define( 'FOO_BAR_VERSION' …)，而且要對得上代稱或 Text Domain（fin；比照類別前綴：
		// 內含的第三方函式庫，例如 define( 'STRIPE_VERSION' )，不能讓模組認領 stripe_* 的設定、資料表與 REST namespace）。
		// 產品型外掛的封鎖識別字（YSModuleOptionGuard::product_tokens()）帶 all_constant_prefixes 全收：封鎖面寧寬勿窄。
		$all_constants = ! empty( $module['all_constant_prefixes'] );
		foreach ( self::constant_prefixes( $source ) as $prefix ) {
			if ( $all_constants || self::prefix_matches_identity( $prefix, [ $slug, (string) ( $module['text_domain'] ?? '' ) ] ) ) {
				$cands[] = $prefix;
			}
		}
		// 類別前綴：class Foo_Bar（同一個前綴出現兩次以上），而且要對得上代稱或 Text Domain
		// （內含的第三方函式庫，例如 class Stripe_Client，不能讓模組認領 stripe_* 的設定與資料表）。
		if ( preg_match_all( '/\bclass\s+([A-Za-z][A-Za-z0-9]*)_[A-Za-z0-9_]+/', $source, $m ) ) {
			foreach ( array_count_values( $m[1] ) as $prefix => $count ) {
				if ( $count >= 2 && self::prefix_matches_identity( (string) $prefix, [ $slug, (string) ( $module['text_domain'] ?? '' ) ] ) ) {
					$cands[] = (string) $prefix;
				}
			}
		}
		// 字面值的第一段：要同時出現在代稱、Text Domain、名稱或命名空間裡（確認是自己的，不是讀別人的）。
		$identity = self::normalize( $slug . ' ' . ( $module['text_domain'] ?? '' ) . ' ' . ( $module['name'] ?? '' ) . ' ' . implode( ' ', (array) ( $module['namespaces'] ?? [] ) ) );
		foreach ( array_merge( self::option_literals( $source ), self::table_literals( $source ) ) as $literal ) {
			$first = (string) strtok( self::normalize( $literal ), '_' );
			if ( strlen( $first ) >= 3 && false !== strpos( $identity, $first ) ) {
				$cands[] = $first;
			}
		}
		$out = [];
		foreach ( $cands as $cand ) {
			$token = self::normalize( (string) $cand );
			if ( strlen( $token ) < 3 || in_array( $token, self::STOP, true ) || in_array( $token, $stop, true ) || ! preg_match( '/^[a-z][a-z0-9_]*$/', $token ) ) {
				continue;
			}
			$out[ $token ] = true;
		}
		$out = array_keys( $out );
		sort( $out );
		return $out;
	}

	/**
	 * 原始碼裡 define( 'FOO_BAR_VERSION' …) 這類常數的前綴（正規化成小寫底線、去重，不做任何過濾）。
	 * 認領用（tokens()）要再對代稱或 Text Domain；封鎖用（產品型外掛的識別字）全收，封鎖面寧寬勿窄。
	 *
	 * @param string $source 原始碼。
	 * @return string[]
	 */
	public static function constant_prefixes( string $source ): array {
		if ( ! preg_match_all( "/define\\(\\s*['\"]([A-Z][A-Z0-9_]*?)_(?:VERSION|PATH|URL|FILE|DIR|PLUGIN_FILE|PLUGIN_DIR|PLUGIN_URL|BASENAME|SLUG|DB_VERSION)['\"]/", $source, $m ) ) {
			return [];
		}
		$out = [];
		foreach ( $m[1] as $prefix ) {
			$out[ self::normalize( (string) $prefix ) ] = true;
		}
		unset( $out[''] );
		return array_keys( $out );
	}

	/** 自己定義的識別字前綴最多留幾個。 */
	public const MAX_IDENTIFIER_PREFIXES = 4000;

	/** 自己定義的識別字前綴最多幾段（底線分段）。 */
	public const IDENTIFIER_SEGMENTS = 4;

	/**
	 * 模組自己定義的識別字前綴（sec030，註冊點核對宣告的前綴用）：原始碼裡 define() 的常數名、class／interface／trait／enum 名
	 * （駝峰另外拆成底線寫法）、函式名（行首的 function，不含帶 public／private… 修飾的方法），正規化成小寫底線後，
	 * 取前 1～4 段的組合（ys_pb_version → ys_pb、ys_pb_version；ys 太短不收）。
	 * 只收定義，不收字面值（讀別人的 option 不算自己的）。至少 4 字、最多 4000 個（段數少的優先）。
	 *
	 * @param string $source 原始碼。
	 * @return string[]
	 */
	public static function identifier_prefixes( string $source ): array {
		$names = [];
		if ( preg_match_all( '/\bdefine\(\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]/', $source, $m ) ) {
			$names = array_merge( $names, $m[1] );
		}
		if ( preg_match_all( '/\b(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)\s*(?:extends\b|implements\b|\{|:|$)/m', $source, $m ) ) {
			foreach ( $m[1] as $class ) {
				$names[] = $class;
				$names[] = (string) preg_replace( [ '/([A-Z]+)([A-Z][a-z])/', '/([a-z0-9])([A-Z])/' ], '$1_$2', $class );
			}
		}
		if ( preg_match_all( '/^[ \t]*function\s+&?\s*([A-Za-z_][A-Za-z0-9_]*)\s*\(/m', $source, $m ) ) {
			$names = array_merge( $names, $m[1] );
		}
		$by_depth = [];
		foreach ( array_unique( $names ) as $name ) {
			$parts = array_values( array_filter( explode( '_', self::normalize( (string) $name ) ), 'strlen' ) );
			$count = min( count( $parts ), self::IDENTIFIER_SEGMENTS );
			for ( $i = 1; $i <= $count; $i++ ) {
				$prefix = implode( '_', array_slice( $parts, 0, $i ) );
				if ( strlen( $prefix ) >= 4 && 1 === preg_match( '/^[a-z][a-z0-9_]*$/', $prefix ) ) {
					$by_depth[ $i ][ $prefix ] = true;
				}
			}
		}
		ksort( $by_depth );
		$out = [];
		foreach ( $by_depth as $set ) {
			foreach ( array_keys( $set ) as $prefix ) {
				$out[ (string) $prefix ] = true;
				if ( count( $out ) >= self::MAX_IDENTIFIER_PREFIXES ) {
					break 2;
				}
			}
		}
		$out = array_keys( $out );
		sort( $out );
		return $out;
	}

	/**
	 * 前綴對不對得上代稱或 Text Domain（正規化後比）：完全相同、是開頭的整段（acme 對 acme-forms）、
	 * 去掉底線後相同（AcmeForms 對 acme-forms）；代稱是 ys- 開頭時也拿去掉 ys_ 的部分比。
	 *
	 * @param string   $prefix     類別前綴。
	 * @param string[] $identities 代稱、Text Domain。
	 */
	public static function prefix_matches_identity( string $prefix, array $identities ): bool {
		$p = self::normalize( $prefix );
		if ( '' === $p ) {
			return false;
		}
		foreach ( $identities as $identity ) {
			$id = self::normalize( (string) $identity );
			if ( '' === $id ) {
				continue;
			}
			$forms = [ $id ];
			if ( 0 === strpos( $id, 'ys_' ) && strlen( $id ) > 3 ) {
				$forms[] = substr( $id, 3 );
			}
			foreach ( $forms as $form ) {
				if ( $p === $form || 0 === strpos( $form, $p . '_' ) || str_replace( '_', '', $form ) === $p ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * 名稱是不是屬於這組識別字：回前綴長度（識別字＋_），完全等於識別字回識別字長度；不屬於回 0。
	 *
	 * @param string   $name   option 或資料表名（不含 $wpdb->prefix）。
	 * @param string[] $tokens 識別字。
	 */
	public static function owns_name( string $name, array $tokens ): int {
		$name = strtolower( $name );
		if ( '' === $name || 0 === strpos( $name, '_transient' ) || 0 === strpos( $name, '_site_transient' ) ) {
			return 0;
		}
		$best = 0;
		foreach ( $tokens as $token ) {
			$token = (string) $token;
			if ( '' === $token ) {
				continue;
			}
			if ( $name === $token && strlen( $token ) > $best ) {
				$best = strlen( $token );
			} elseif ( 0 === strpos( $name, $token . '_' ) && strlen( $token ) + 1 > $best ) {
				$best = strlen( $token ) + 1;
			}
		}
		return $best;
	}

	/**
	 * 原始碼裡的 option 名稱字面值（get／update／add／delete_option、register_setting）。結尾是 _ 的是動態名稱的前綴。
	 *
	 * @param string $source 原始碼。
	 * @return string[]
	 */
	public static function option_literals( string $source ): array {
		$out = [];
		if ( preg_match_all( "/\\b(?:get|update|add|delete)_(?:site_)?option\\(\\s*['\"]([A-Za-z0-9_\\-\\.:]{3,191})['\"]/", $source, $m ) ) {
			$out = array_merge( $out, $m[1] );
		}
		if ( preg_match_all( "/\\bregister_setting\\(\\s*['\"][^'\"]*['\"]\\s*,\\s*['\"]([A-Za-z0-9_\\-]{3,191})['\"]/", $source, $m ) ) {
			$out = array_merge( $out, $m[1] );
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * register_setting 的 option 名稱：字面值，加上第二個參數寫成常數的（0.2.0-beta.3）——
	 * self::OPTION、static::OPTION、Foo::OPTION、\Ns\Foo::OPTION、define 或檔案層級 const 的全域常數，
	 * 從模組原始碼裡的 const／define 字面值還原（setting_constants()）。還原出來的名稱只是候選：
	 * YSModuleRegistry::scan_options() 只收真的用 register_setting 註冊過的（get_registered_settings()）。
	 *
	 * @param string $source 原始碼。
	 * @return string[]
	 */
	public static function setting_literals( string $source ): array {
		$out = [];
		if ( preg_match_all( "/\\bregister_setting\\(\\s*['\"][^'\"]*['\"]\\s*,\\s*['\"]([A-Za-z0-9_\\-]{3,191})['\"]/", $source, $m ) ) {
			$out = $m[1];
		}
		foreach ( self::setting_constants( $source ) as $name ) {
			$out[] = $name;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * register_setting 第二個參數是常數時，從原始碼還原的名稱（同檔同類別優先；找不到就用原始碼裡同名常數的所有字面值）。
	 * 原始碼是多個檔案合併的（source_text()），以 `<?php` 切回一個個檔案，每個檔案裡記下 class／interface／trait／enum 的位置，
	 * const 歸給它前面最近的那個類別（前面沒有類別＝檔案層級常數）。
	 *
	 * @param string $source 原始碼。
	 * @return string[]
	 */
	public static function setting_constants( string $source ): array {
		if ( false === stripos( $source, 'register_setting' ) ) {
			return [];
		}
		$name_re  = '[A-Za-z0-9_\-]{3,191}';
		$classes  = []; // 類別短名 => 常數名 => 值[]。
		$globals  = []; // 全域常數名 => 值[]（define、檔案層級 const）。
		$by_name  = []; // 常數名 => 值[]（不管在哪）。
		$calls    = []; // [ 擁有者類別短名, 類別參照（self／static／parent／類別名／空＝全域）, 常數名 ]。
		$add      = static function ( array &$map, string $key, string $const, string $value ): void {
			$map[ $key ][ $const ][ $value ] = true;
		};
		foreach ( preg_split( '/<\?php\b/', $source ) ?: [] as $segment ) {
			if ( '' === trim( $segment ) ) {
				continue;
			}
			$decls = [];
			if ( preg_match_all( '/\b(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/', $segment, $dm, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $dm[1] as $hit ) {
					$decls[] = [ (int) $hit[1], (string) $hit[0] ];
				}
			}
			$owner_at = static function ( int $offset ) use ( $decls ): string {
				$owner = '';
				foreach ( $decls as [ $at, $name ] ) {
					if ( $at > $offset ) {
						break;
					}
					$owner = $name;
				}
				return $owner;
			};
			// const NAME = 'value';（可帶型別：const string NAME = 'value'）
			if ( preg_match_all( '/\bconst\s+(?:[A-Za-z_\\\\?|]+\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*([\'"])(' . $name_re . ')\2\s*[;,]/', $segment, $cm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $cm as $hit ) {
					$const = (string) $hit[1][0];
					$value = (string) $hit[3][0];
					$owner = $owner_at( (int) $hit[0][1] );
					$by_name[ $const ][ $value ] = true;
					if ( '' === $owner ) {
						$globals[ $const ][ $value ] = true;
					} else {
						$add( $classes, $owner, $const, $value );
					}
				}
			}
			// define( 'NAME', 'value' )
			if ( preg_match_all( '/\bdefine\(\s*([\'"])([A-Za-z_][A-Za-z0-9_]*)\1\s*,\s*([\'"])(' . $name_re . ')\3\s*\)/', $segment, $gm, PREG_SET_ORDER ) ) {
				foreach ( $gm as $hit ) {
					$globals[ (string) $hit[2] ][ (string) $hit[4] ] = true;
					$by_name[ (string) $hit[2] ][ (string) $hit[4] ]  = true;
				}
			}
			// register_setting( 群組, Foo::NAME | self::NAME | static::NAME | NAME …
			if ( preg_match_all( '/\bregister_setting\(\s*[^,()]+?\s*,\s*(?:(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)::([A-Za-z_][A-Za-z0-9_]*)|([A-Z_][A-Z0-9_]*))\s*[,)]/', $segment, $rm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $rm as $hit ) {
					$ref     = isset( $hit[1] ) && -1 !== $hit[1][1] ? (string) $hit[1][0] : '';
					$const   = '' !== $ref ? (string) $hit[2][0] : (string) ( $hit[3][0] ?? '' );
					$calls[] = [ $owner_at( (int) $hit[0][1] ), $ref, $const ];
				}
			}
		}
		$out = [];
		foreach ( $calls as [ $owner, $ref, $const ] ) {
			if ( '' === $const ) {
				continue;
			}
			$found = [];
			$lower = strtolower( $ref );
			if ( 'self' === $lower || 'static' === $lower ) {
				$found = $classes[ $owner ][ $const ] ?? [];
			} elseif ( '' === $ref ) {
				$found = $globals[ $const ] ?? [];
			} elseif ( 'parent' !== $lower ) {
				$short = (string) substr( (string) strrchr( '\\' . $ref, '\\' ), 1 );
				$found = $classes[ $short ][ $const ] ?? [];
			}
			if ( [] === $found ) {
				$found = $by_name[ $const ] ?? []; // 退路：原始碼裡同名常數的所有字面值（再由 get_registered_settings() 過濾）。
			}
			foreach ( array_keys( $found ) as $value ) {
				$out[ (string) $value ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * 原始碼裡的資料表名字面值（$wpdb->prefix . 'x'、{$wpdb->prefix}x）。結尾是 _ 的是前綴。
	 *
	 * @param string $source 原始碼。
	 * @return string[]
	 */
	public static function table_literals( string $source ): array {
		$out = [];
		if ( preg_match_all( "/\\\$wpdb->(?:base_)?prefix\\s*\\.\\s*['\"]([A-Za-z0-9_]{2,64})['\"]/", $source, $m ) ) {
			$out = array_merge( $out, $m[1] );
		}
		if ( preg_match_all( '/\{\$wpdb->(?:base_)?prefix\}([A-Za-z0-9_]{2,64})/', $source, $m ) ) {
			$out = array_merge( $out, $m[1] );
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * 後台頁的字面參數（沒有快照時的退路）：add_menu_page( 標題, 選單名, 能力, 代稱 …)。
	 *
	 * @param string $source 原始碼。
	 * @return array<int, array<string, string>>
	 */
	public static function admin_page_literals( string $source ): array {
		$out = [];
		if ( ! preg_match_all( '/\badd_(menu|submenu|options|theme|management|users|dashboard|posts|pages|media|comments|plugins)_page\s*\(([^;]{0,400})\)\s*;/', $source, $m, PREG_SET_ORDER ) ) {
			return [];
		}
		foreach ( $m as $hit ) {
			$args = self::split_args( $hit[2] );
			$sub  = 'submenu' === $hit[1];
			$out[] = array_filter(
				[
					'function' => 'add_' . $hit[1] . '_page',
					'parent'   => $sub ? self::literal( $args[0] ?? '' ) : '',
					'title'    => self::literal( $args[ $sub ? 1 : 0 ] ?? '' ),
					'menu'     => self::literal( $args[ $sub ? 2 : 1 ] ?? '' ),
					'slug'     => self::literal( $args[ $sub ? 4 : 3 ] ?? '' ),
				],
				static fn( $v ) => '' !== $v
			);
		}
		return array_values( array_filter( $out, static fn( $row ) => isset( $row['title'] ) || isset( $row['slug'] ) ) );
	}

	/**
	 * 模組資料夾裡的 PHP 原始碼（合併，上限 8 MB；單檔 1 MB 以上略過）。
	 *
	 * @param string $dir  資料夾（單檔模組空字串）。
	 * @param string $file 主檔。
	 */
	public static function source_text( string $dir, string $file ): string {
		if ( '' === $dir ) {
			return is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		$text = '';
		foreach ( self::walk( $dir, 6, [ 'assets', 'build', 'node_modules' ] ) as $abs ) {
			if ( '.php' !== substr( $abs, -4 ) || filesize( $abs ) > 1048576 ) {
				continue;
			}
			$text .= (string) file_get_contents( $abs ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( strlen( $text ) > self::MAX_SOURCE ) {
				break;
			}
		}
		return $text;
	}

	/** 檔案指紋最多看幾個檔案。 */
	public const FINGERPRINT_MAX_FILES = 2000;

	/** 檔案指紋的資料夾深度（和 source_text() 一樣）。 */
	public const FINGERPRINT_DEPTH = 6;

	/**
	 * 模組資料夾的檔案指紋（0.2.0-beta.3，靜態掃描快取的新鮮度檢查用）：.php 與 block.json 的「相對路徑:修改時間:大小」排序後取 md5。
	 * 範圍和靜態掃描一致：.php 深度 6（另略過 assets、build）、block.json 深度 5；一律略過 SKIP_DIRS（vendor、node_modules…）、
	 * 隱藏資料夾、符號連結；最多 2000 個檔案。
	 * 同版本更新、主檔沒動時，改了 includes 裡的檔案、加檔或刪檔都會換指紋。單檔模組（$dir 空字串）只看主檔。
	 *
	 * @param string $dir  資料夾（單檔模組空字串）。
	 * @param string $file 主檔。
	 */
	public static function fingerprint( string $dir, string $file ): string {
		clearstatcache(); // 同一個程序（WP-CLI、排程）裡檔案剛改過時，不拿舊的 stat 快取。
		if ( '' === $dir ) {
			return is_file( $file ) ? md5( basename( $file ) . ':' . (int) filemtime( $file ) . ':' . (int) filesize( $file ) ) : '';
		}
		$rows = [];
		// 和 source_text()（.php，略過 assets、build、node_modules）與 block.json 掃描（深度 5、含 build/）同一組範圍。
		$sets = [
			[ self::walk( $dir, self::FINGERPRINT_DEPTH, [ 'assets', 'build', 'node_modules' ] ), static fn( string $p ): bool => '.php' === substr( $p, -4 ) ],
			[ self::walk( $dir, 5, [] ), static fn( string $p ): bool => 'block.json' === basename( $p ) ],
		];
		foreach ( $sets as [ $files, $wanted ] ) {
			foreach ( $files as $abs ) {
				if ( ! $wanted( $abs ) ) {
					continue;
				}
				$rows[ $abs ] = substr( $abs, strlen( $dir ) ) . ':' . (int) @filemtime( $abs ) . ':' . (int) @filesize( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 掃描中被刪的檔案當 0。
				if ( count( $rows ) >= self::FINGERPRINT_MAX_FILES ) {
					break 2;
				}
			}
		}
		$rows = array_values( $rows );
		sort( $rows );
		return md5( count( $rows ) . "\n" . implode( "\n", $rows ) );
	}

	/**
	 * 列出資料夾裡的檔案（略過 SKIP_DIRS、$skip、隱藏資料夾、符號連結；最多 3000 個）。
	 *
	 * @param string   $dir   資料夾。
	 * @param int      $depth 深度。
	 * @param string[] $skip  另外略過的資料夾名。
	 * @return string[]
	 */
	public static function walk( string $dir, int $depth, array $skip ): array {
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
				if ( $depth > 1 && '.' !== $item[0] && ! in_array( strtolower( $item ), array_merge( self::SKIP_DIRS, $skip ), true ) ) {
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
	 * 是不是太廣的識別字（STOP；註冊點核對前綴用，0.3.0-beta.1）。
	 *
	 * @param string $token 識別字。
	 */
	public static function is_stop( string $token ): bool {
		return in_array( self::normalize( $token ), self::STOP, true );
	}

	/**
	 * 正規化成識別字形式：小寫、- 與空白換 _、去掉其他字元。
	 *
	 * @param string $text 文字。
	 */
	public static function normalize( string $text ): string {
		$text = strtolower( trim( $text ) );
		$text = (string) preg_replace( '/[\s\-]+/', '_', $text );
		return (string) preg_replace( '/[^a-z0-9_]/', '', $text );
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 粗略切參數（不處理巢狀括號裡的逗號以外的情況；只拿字面值，失敗就是空字串）。
	 *
	 * @param string $args 參數原始碼。
	 * @return string[]
	 */
	private static function split_args( string $args ): array {
		$out   = [];
		$depth = 0;
		$buf   = '';
		$quote = '';
		$len   = strlen( $args );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $args[ $i ];
			if ( '' !== $quote ) {
				$buf .= $ch;
				if ( '\\' === $ch && $i + 1 < $len ) {
					$buf .= $args[ ++$i ];
					continue;
				}
				if ( $ch === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( "'" === $ch || '"' === $ch ) {
				$quote = $ch;
				$buf  .= $ch;
				continue;
			}
			if ( '(' === $ch || '[' === $ch ) {
				++$depth;
			} elseif ( ')' === $ch || ']' === $ch ) {
				--$depth;
			} elseif ( ',' === $ch && 0 === $depth ) {
				$out[] = trim( $buf );
				$buf   = '';
				continue;
			}
			$buf .= $ch;
		}
		$out[] = trim( $buf );
		return $out;
	}

	/**
	 * 一個參數如果整個是字串字面值就回內容；部分字面（'acme-' . $slug）回「acme-*」；其他回空字串。
	 *
	 * @param string $arg 參數原始碼。
	 */
	private static function literal( string $arg ): string {
		$arg = trim( $arg );
		if ( preg_match( '/^([\'"])(.*)\1$/s', $arg, $m ) && false === strpos( $m[2], $m[1] ) ) {
			return mb_substr( stripslashes( $m[2] ), 0, 120 );
		}
		if ( preg_match( '/^([\'"])([^\'"]{1,80})\1\s*\./', $arg, $m ) ) {
			return $m[2] . '*';
		}
		return '';
	}
}
