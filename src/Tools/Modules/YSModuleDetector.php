<?php
/**
 * 自建模組：偵測（設計稿 §1）
 *
 * 候選：啟用中的外掛（含網路啟用）、mu-plugins 根目錄的 PHP、目前佈景。
 * classify() 是純函式（方便測試）：回偵測原因與排除原因；candidates() 收集站上資料後呼叫它。
 *
 * 原因：
 * - prefix：代稱以 ys-／ys_ 開頭（佈景看 stylesheet）。
 * - author：Author 或 Author URI 含 yangsheep（不分大小寫），或等於設定「模組作者」裡的名字。
 * - own_domain：不是 WordPress.org 的外掛（wporg !== true），而且 Author URI、Plugin URI、Update URI 的主機是本站、
 *   yangsheep.com.tw／yangsheep.art，或設定「自家網域」（含子網域；只比主機，不比字串片段）。
 * - child_theme：目前佈景是子主題。
 * - allowlist：設定「模組白名單」。
 * 排除：YS MCP 本身（白名單也不行）、黑名單、產品型外掛（內建清單、內嵌 YS Plugin Hub Client、Update URI 指向自家網域、
 * 在 Hub 已知清單）；白名單可以蓋過產品排除，但 product 標記保留，設定、REST 寫入、資料表查詢照樣擋（YSModuleOptionGuard::is_product_module）。
 * 註冊（0.3.0-beta.1）：用 ys_mcp_register 註冊的模組直接採用（原因 registered，merge_registered()），跟白名單一樣蓋過產品排除、
 * product 標記保留；YS MCP 本身與黑名單照樣排除。沒註冊的照舊偵測。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Database\YSSettings;

defined( 'ABSPATH' ) || exit;

final class YSModuleDetector {

	/**
	 * 產品型外掛（有自己的工具包或從 Hub／GitHub 發佈，不是站台模組）；* 結尾＝前綴。
	 * YANGSHEEP 的 ys-*、yangsheep-* 外掛裡內嵌 Hub Client 或從 GitHub 發佈的全部列入，加 ys-paynow-payment（PayNow 金流）。
	 * 清單以外的產品靠通用規則：Update URI 指向自家網域（hub_update）、在 Hub 已知清單（hub_known）、內嵌 Hub Client（hub_client）。
	 */
	public const PRODUCTS = [
		'ys-cart',
		'ys-cart-*',
		'ys-admin-menu',
		'ys-admin-cache',
		'ys-plugin-hub',
		'ys-plugin-hub-client',
		'ys-plugin-products',
		'ys-mcp',
		'ys-translatepress-addons',
		'ys-aitranslate-via-translatepress',
		'ys-paynow-*',
		'ys-payuni-*',
		'ys-helcim-*',
		'ys-shopline-*',
		'ys-fluentcart-*',
		'ys-enhance-*',
		'ys-chat-widgets',
		'ys-editor-scope-wrapper',
		'ys-loco-ai-gemini',
		'ys-product-builder',
		'ys-raq-addons',
		'ys-starter-plugin',
		'ys-webp-tools',
		'yangsheep-*',
	];

	/** Hub Client 的更新快取（site transient；鍵＝Hub 認得的外掛代稱）。 */
	public const HUB_CACHE_KEY = 'ys_hub_update_data';

	/** 內建的自家網域。 */
	public const OWN_HOSTS = [ 'yangsheep.com.tw', 'yangsheep.art' ];

	/** 內建的自家作者名（Author 完全相同才算，不分大小寫；自家外掛實際用的寫法：YANGSHEEP DESIGN、YANGSHEEP／YangSheep）。 */
	public const DEFAULT_AUTHORS = [ 'YANGSHEEP DESIGN', 'YANGSHEEP' ];

	/** 內嵌 Hub Client 的位置（有它＝從 Hub 發佈的產品）。 */
	public const HUB_CLIENT_DIR = 'vendor/yangsheep/ys-plugin-hub-client';

	/** 排除原因的說明。 */
	public const EXCLUDED_LABELS = [
		'self'       => 'YS MCP 本身',
		'blocklist'  => '在設定的模組黑名單裡',
		'product'    => '產品型外掛（有自己的工具包或不屬於站台模組）',
		'hub_client' => '內嵌 YS Plugin Hub Client（從 Hub 發佈的產品）',
		'hub_update' => 'Update URI 指向 YANGSHEEP 自家網域（從 Hub 更新的產品）',
		'hub_known'  => '在 YS Plugin Hub 的已知外掛清單裡（從 Hub 發佈的產品）',
	];

	/** 產品型的排除原因（白名單可以蓋過排除，但 product 標記保留：設定、REST 寫入、資料表查詢照樣擋）。 */
	public const PRODUCT_CODES = [ 'product', 'hub_client', 'hub_update', 'hub_known' ];

	/** 偵測原因的說明。 */
	public const REASON_LABELS = [
		'prefix'      => '代稱以 ys- 開頭',
		'author'      => '作者是 YANGSHEEP DESIGN（或設定的模組作者），或作者網址是自家網域',
		'own_domain'  => '不是 WordPress.org 的外掛，網址指向本站或自家網域',
		'child_theme' => '目前佈景是子主題',
		'allowlist'   => '在設定的模組白名單裡',
		'registered'  => '模組自己用 ys_mcp_register 註冊',
	];

	/** @var array<string, array<string, mixed>>|null 本次請求的候選快取。 */
	private static ?array $candidates = null;

	/** @var string[]|null 本次請求的 Hub 已知清單快取。 */
	private static ?array $hub_known = null;

	/**
	 * 判斷一個外掛或佈景（純函式）。
	 *
	 * @param string               $slug    代稱（外掛資料夾名或單檔名；佈景 theme-<stylesheet>）。
	 * @param array<string, mixed> $headers name、author、author_uri、plugin_uri、update_uri、text_domain。
	 * @param array<string, mixed> $ctx     kind（plugin／mu／theme）、wporg（true／false／null）、own_hosts、authors、allowlist、
	 *                                      blocklist、has_hub_client、hub_known（代稱在 Hub 已知清單）、is_child_theme。
	 * @return array{reasons: string[], excluded: string, product: string} product＝產品型的原因（PRODUCT_CODES 之一，空＝不是產品），
	 *                                                                    跟白名單無關：白名單只蓋過 excluded。
	 */
	public static function classify( string $slug, array $headers, array $ctx ): array {
		$slug      = strtolower( $slug );
		$kind      = (string) ( $ctx['kind'] ?? 'plugin' );
		$bare      = 'theme' === $kind && 0 === strpos( $slug, 'theme-' ) ? substr( $slug, 6 ) : $slug;
		$allowlist = array_map( 'strtolower', array_map( 'strval', (array) ( $ctx['allowlist'] ?? [] ) ) );
		$blocklist = array_map( 'strtolower', array_map( 'strval', (array) ( $ctx['blocklist'] ?? [] ) ) );
		$reasons   = [];

		if ( 0 === strpos( $bare, 'ys-' ) || 0 === strpos( $bare, 'ys_' ) ) {
			$reasons[] = 'prefix';
		}
		if ( self::author_matches( (string) ( $headers['author'] ?? '' ), (string) ( $headers['author_uri'] ?? '' ), (array) ( $ctx['authors'] ?? [] ), array_map( 'strval', (array) ( $ctx['own_hosts'] ?? [] ) ) ) ) {
			$reasons[] = 'author';
		}
		if ( true !== ( $ctx['wporg'] ?? null ) ) {
			$own = array_map( 'strval', (array) ( $ctx['own_hosts'] ?? [] ) );
			foreach ( [ 'author_uri', 'plugin_uri', 'update_uri' ] as $key ) {
				if ( self::host_is_own( (string) ( $headers[ $key ] ?? '' ), $own ) ) {
					$reasons[] = 'own_domain';
					break;
				}
			}
		}
		if ( 'theme' === $kind && ! empty( $ctx['is_child_theme'] ) ) {
			$reasons[] = 'child_theme';
		}
		$allowed = in_array( $slug, $allowlist, true ) || ( $bare !== $slug && in_array( $bare, $allowlist, true ) );
		if ( $allowed ) {
			$reasons[] = 'allowlist';
		}

		// 產品型（跟白名單無關）：內建清單 → 內嵌 Hub Client → Update URI 指向自家網域 → Hub 已知清單。佈景不套（子主題是站台模組）。
		$product = '';
		if ( 'theme' !== $kind ) {
			if ( self::is_product( $slug ) ) {
				$product = 'product';
			} elseif ( ! empty( $ctx['has_hub_client'] ) ) {
				$product = 'hub_client';
			} elseif ( self::host_is_own( (string) ( $headers['update_uri'] ?? '' ), self::OWN_HOSTS ) ) {
				$product = 'hub_update';
			} elseif ( ! empty( $ctx['hub_known'] ) ) {
				$product = 'hub_known';
			}
		}

		$excluded = '';
		if ( 'ys-mcp' === $slug ) {
			$excluded = 'self';
		} elseif ( in_array( $slug, $blocklist, true ) || ( $bare !== $slug && in_array( $bare, $blocklist, true ) ) ) {
			$excluded = 'blocklist';
		} elseif ( ! $allowed && '' !== $product ) {
			$excluded = $product;
		}
		return [
			'reasons'  => $reasons,
			'excluded' => $excluded,
			'product'  => $product,
		];
	}

	/**
	 * Hub 已知清單（純函式）：Hub Client 更新快取的鍵（Hub 認得、會發更新的外掛代稱）。只收合規的字串鍵。
	 *
	 * @param mixed $cached get_site_transient( HUB_CACHE_KEY ) 的值。
	 * @return string[]
	 */
	public static function hub_known_from( $cached ): array {
		if ( ! is_array( $cached ) ) {
			return [];
		}
		$out = [];
		foreach ( array_keys( $cached ) as $key ) {
			if ( is_string( $key ) && 1 === preg_match( '/^[a-z0-9][a-z0-9._-]{0,190}$/i', $key ) ) {
				$out[ strtolower( $key ) ] = true;
			}
		}
		$out = array_keys( $out );
		sort( $out );
		return $out;
	}

	/**
	 * 這個站的 Hub 已知清單（任何一個內嵌 Hub Client 的外掛寫的快取；沒有快取＝空）。
	 *
	 * @return string[]
	 */
	public static function hub_known_slugs(): array {
		if ( null === self::$hub_known ) {
			self::$hub_known = self::hub_known_from( get_site_transient( self::HUB_CACHE_KEY ) );
		}
		return self::$hub_known;
	}

	/**
	 * 代稱在不在內建產品清單。
	 *
	 * @param string $slug 代稱。
	 */
	public static function is_product( string $slug ): bool {
		foreach ( self::PRODUCTS as $rule ) {
			$hit = '*' === substr( $rule, -1 ) ? 0 === strpos( $slug, substr( $rule, 0, -1 ) ) : $slug === $rule;
			if ( $hit ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 網址的主機是不是自家網域（等於或是子網域）。
	 *
	 * @param string   $url  網址（可以只有主機）。
	 * @param string[] $own  自家主機。
	 */
	public static function host_is_own( string $url, array $own ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return false;
		}
		$host = wp_parse_url( false === strpos( $url, '//' ) ? 'https://' . $url : $url, PHP_URL_HOST );
		$host = is_string( $host ) ? strtolower( rtrim( $host, '.' ) ) : '';
		if ( '' === $host ) {
			return false;
		}
		foreach ( $own as $candidate ) {
			$candidate = strtolower( trim( (string) $candidate, ". \t\n\r" ) );
			if ( '' === $candidate ) {
				continue;
			}
			if ( $host === $candidate || substr( $host, -strlen( '.' . $candidate ) ) === '.' . $candidate ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 作者是不是自家：Author 和作者清單（預設 DEFAULT_AUTHORS 加設定的模組作者）完全相同（不分大小寫、前後空白），
	 * 或 Author URI 的主機是自家網域（等於或子網域）。不做模糊比對（「Not YangSheep Fan Club」、網址路徑含 yangsheep 都不算）。
	 *
	 * @param string   $author     Author。
	 * @param string   $author_uri Author URI。
	 * @param string[] $authors    設定的模組作者。
	 * @param string[] $own_hosts  自家主機（本站、OWN_HOSTS、設定的網域）。
	 */
	public static function author_matches( string $author, string $author_uri, array $authors, array $own_hosts = [] ): bool {
		$plain = strtolower( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $author ) ) ) );
		if ( '' !== $plain ) {
			foreach ( array_merge( self::DEFAULT_AUTHORS, $authors ) as $name ) {
				$name = strtolower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $name ) ) );
				if ( '' !== $name && $name === $plain ) {
					return true;
				}
			}
		}
		return [] !== $own_hosts && self::host_is_own( $author_uri, $own_hosts );
	}

	/**
	 * 設定（清單型的四個設定拆成陣列）。
	 *
	 * @return array{allowlist: string[], blocklist: string[], domains: string[], authors: string[]}
	 */
	public static function settings(): array {
		$split = static function ( $raw ): array {
			$out = [];
			foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) ?: [] as $line ) {
				$line = trim( (string) $line );
				if ( '' !== $line ) {
					$out[] = $line;
				}
			}
			return $out;
		};
		return [
			'allowlist' => array_map( 'strtolower', $split( YSSettings::get( 'module_allowlist' ) ) ),
			'blocklist' => array_map( 'strtolower', $split( YSSettings::get( 'module_blocklist' ) ) ),
			'domains'   => array_map( 'strtolower', $split( YSSettings::get( 'module_domains' ) ) ),
			'authors'   => $split( YSSettings::get( 'module_authors' ) ),
		];
	}

	/**
	 * 站上的候選（含被排除的與不是模組的；reasons 空＝不是模組）。
	 *
	 * @return array<string, array<string, mixed>> slug => {slug, kind, name, version, author, text_domain, file, dir, reasons, excluded, product, update_uri, stop}
	 */
	public static function candidates(): array {
		if ( null !== self::$candidates ) {
			return self::$candidates;
		}
		$settings  = self::settings();
		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$own_hosts = array_values( array_unique( array_merge( is_string( $site_host ) && '' !== $site_host ? [ strtolower( $site_host ) ] : [], self::OWN_HOSTS, $settings['domains'] ) ) );
		$base_ctx  = [
			'own_hosts' => $own_hosts,
			'authors'   => $settings['authors'],
			'allowlist' => $settings['allowlist'],
			'blocklist' => $settings['blocklist'],
		];
		$wporg     = self::wporg_map();
		$hub_known = self::hub_known_slugs();
		$out       = [];

		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		foreach ( array_unique( array_map( 'strval', $active ) ) as $basename ) {
			$file = WP_PLUGIN_DIR . '/' . $basename;
			if ( ! is_file( $file ) || false !== strpos( $basename, '..' ) ) {
				continue;
			}
			$parts = explode( '/', $basename );
			$slug  = strtolower( 1 === count( $parts ) ? (string) preg_replace( '/\.php$/', '', $parts[0] ) : $parts[0] );
			$dir   = 1 === count( $parts ) ? '' : WP_PLUGIN_DIR . '/' . $parts[0];
			$head  = self::plugin_headers( $file );
			$known = $wporg[ $basename ] ?? null;
			if ( '' !== $head['update_uri'] ) {
				$known = self::host_is_own( $head['update_uri'], [ 'wordpress.org', 'w.org' ] );
			}
			$ctx          = [
				'kind'           => 'plugin',
				'wporg'          => $known,
				'has_hub_client' => '' !== $dir && is_dir( $dir . '/' . self::HUB_CLIENT_DIR ),
				'hub_known'      => in_array( $slug, $hub_known, true ),
			] + $base_ctx;
			$out[ $slug ] = self::entry( $slug, 'plugin', $head, $file, $dir, $ctx, [] );
		}

		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			foreach ( (array) glob( WPMU_PLUGIN_DIR . '/*.php' ) as $file ) {
				$file = (string) $file;
				$slug = strtolower( basename( $file, '.php' ) );
				$head = self::plugin_headers( $file );
				if ( isset( $out[ $slug ] ) || '' === $head['name'] ) {
					continue;
				}
				$ctx          = [
					'kind'           => 'mu',
					'wporg'          => false,
					'has_hub_client' => false,
					'hub_known'      => in_array( $slug, $hub_known, true ),
				] + $base_ctx;
				$out[ $slug ] = self::entry( $slug, 'mu', $head, $file, '', $ctx, [] );
			}
		}

		$theme = wp_get_theme();
		if ( $theme->exists() ) {
			$stylesheet = (string) $theme->get_stylesheet();
			$slug       = 'theme-' . strtolower( $stylesheet );
			$parent     = $theme->parent();
			$head       = [
				'name'        => (string) $theme->get( 'Name' ),
				'version'     => (string) $theme->get( 'Version' ),
				'author'      => wp_strip_all_tags( (string) $theme->get( 'Author' ) ),
				'author_uri'  => (string) $theme->get( 'AuthorURI' ),
				'plugin_uri'  => (string) $theme->get( 'ThemeURI' ),
				'update_uri'  => (string) $theme->get( 'UpdateURI' ),
				'text_domain' => (string) $theme->get( 'TextDomain' ),
			];
			$stop       = [];
			if ( $parent instanceof \WP_Theme ) {
				$stop = [ (string) $parent->get_stylesheet(), (string) $parent->get( 'TextDomain' ), (string) $parent->get( 'Name' ) ];
				if ( strtolower( $head['text_domain'] ) === strtolower( (string) $parent->get( 'TextDomain' ) ) ) {
					$head['text_domain'] = '';
				}
			}
			$ctx          = [
				'kind'           => 'theme',
				'wporg'          => null,
				'has_hub_client' => false,
				'is_child_theme' => $parent instanceof \WP_Theme,
			] + $base_ctx;
			$out[ $slug ] = self::entry( $slug, 'theme', $head, (string) $theme->get_stylesheet_directory() . '/style.css', (string) $theme->get_stylesheet_directory(), $ctx, $stop );
		}

		// 註冊點（0.3.0-beta.1）：有註冊的模組直接採用（不用猜、產品排除拿掉但 product 標記保留）；黑名單與下面的 filter 照樣能排除。
		$out = self::merge_registered( $out, YSModuleRegistrations::registered(), $settings['blocklist'] );

		/**
		 * 調整自建模組清單（可加、可移除、可改 excluded／reasons）。最後一關。
		 *
		 * @param array<string, array<string, mixed>> $out slug => 資訊；reasons 空或 excluded 非空＝不算模組。
		 */
		$filtered = apply_filters( 'ys_mcp_modules', $out );
		$out      = is_array( $filtered ) ? $filtered : $out;
		if ( isset( $out['ys-mcp'] ) ) {
			$out['ys-mcp']['excluded'] = 'self';
		}
		// 註冊收集中（sec030）：收下的註冊還不完整，結果只當下用、不快取（收集結束會清快取重算）。
		if ( ! YSModuleRegistrations::collecting() ) {
			self::$candidates = $out;
		}
		return $out;
	}

	/**
	 * 偵測到的模組（有原因、沒被排除）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function modules(): array {
		return array_filter(
			self::candidates(),
			static fn( $info ): bool => is_array( $info ) && [] !== (array) ( $info['reasons'] ?? [] ) && '' === (string) ( $info['excluded'] ?? '' ) && '' !== (string) ( $info['file'] ?? '' )
		);
	}

	/**
	 * 把註冊點收下的模組併進候選（純函式，方便測試；0.3.0-beta.1）。
	 *
	 * - 已經在候選裡：原因加 registered；產品型的排除（PRODUCT_CODES）拿掉，product 標記保留
	 *   （設定、資料表查詢、REST 寫入照樣當產品擋，跟模組白名單同一套）；YS MCP 本身與黑名單照樣排除。
	 * - 不在候選裡（沒啟用清單的 mu-plugin 子資料夾、被別的外掛載入的檔案…）：補一筆，只有 registered 一個原因；
	 *   在內建產品清單或內嵌 Hub Client 的照樣標產品；在黑名單的照樣排除。
	 * - 同代稱但身分不同（sec030：外掛資料夾、單檔外掛、mu-plugin、佈景撞名；YSModuleOwnership::identity）：不合併也不補，
	 *   候選照舊（註冊點收件時就會以 slug_collision 拒收，這裡是第二道）。
	 *
	 * @param array<string, array<string, mixed>>  $out        候選。
	 * @param array<string, array<string, string>> $registered YSModuleRegistrations::registered()。
	 * @param string[]                             $blocklist  模組黑名單。
	 * @return array<string, array<string, mixed>>
	 */
	public static function merge_registered( array $out, array $registered, array $blocklist ): array {
		$blocklist = array_map( 'strtolower', array_map( 'strval', $blocklist ) );
		foreach ( $registered as $slug => $reg ) {
			$slug = strtolower( (string) $slug );
			if ( 'ys-mcp' === $slug || ! is_array( $reg ) ) {
				continue;
			}
			if ( isset( $out[ $slug ] ) && is_array( $out[ $slug ] ) ) {
				if ( self::identity_of( $out[ $slug ], $slug ) !== self::identity_of( $reg, $slug ) ) {
					continue;
				}
				$entry   = $out[ $slug ];
				$reasons = array_values( (array) ( $entry['reasons'] ?? [] ) );
				if ( ! in_array( 'registered', $reasons, true ) ) {
					$reasons[] = 'registered';
				}
				$entry['reasons'] = $reasons;
				// 顯示名稱用註冊的 name；name（外掛標頭）保留，識別字推斷照舊用它。
				if ( '' !== (string) ( $reg['name'] ?? '' ) ) {
					$entry['display_name'] = (string) $reg['name'];
				}
				$excluded         = (string) ( $entry['excluded'] ?? '' );
				if ( in_array( $excluded, self::PRODUCT_CODES, true ) ) {
					$entry['product']  = '' !== (string) ( $entry['product'] ?? '' ) ? (string) $entry['product'] : $excluded;
					$entry['excluded'] = '';
				}
				if ( '' === (string) ( $entry['file'] ?? '' ) ) {
					$entry['file'] = (string) ( $reg['file'] ?? '' );
				}
				$out[ $slug ] = $entry;
				continue;
			}
			$dir     = (string) ( $reg['dir'] ?? '' );
			$file    = (string) ( $reg['file'] ?? '' );
			$product = '';
			if ( self::is_product( $slug ) ) {
				$product = 'product';
			} elseif ( '' !== $dir && is_dir( $dir . '/' . self::HUB_CLIENT_DIR ) ) {
				$product = 'hub_client';
			}
			$out[ $slug ] = [
				'slug'        => $slug,
				'kind'        => (string) ( $reg['kind'] ?? 'plugin' ),
				'name'        => '' !== (string) ( $reg['name'] ?? '' ) ? (string) $reg['name'] : $slug,
				'version'     => (string) ( $reg['version'] ?? '' ),
				'author'      => '',
				'text_domain' => (string) ( $reg['text_domain'] ?? '' ),
				'file'        => $file,
				'dir'         => $dir,
				'mtime'       => '' !== $file && is_file( $file ) ? (int) filemtime( $file ) : 0,
				'reasons'     => [ 'registered' ],
				'excluded'    => in_array( $slug, $blocklist, true ) ? 'blocklist' : '',
				'product'     => $product,
				'update_uri'  => '',
				'stop'        => [],
			];
		}
		return $out;
	}

	/**
	 * 模組的顯示名稱：有註冊 name 的用註冊的（後台、module-list、授權頁分組），否則用外掛標頭的名稱。
	 *
	 * @param array<string, mixed> $info 模組基本資料（modules() 的一筆）。
	 */
	public static function display_name( array $info ): string {
		$name = (string) ( $info['display_name'] ?? '' );
		return '' !== $name ? $name : (string) ( $info['name'] ?? '' );
	}

	/**
	 * 候選或註冊的完整身分（sec030；有 id 用 id，沒有用 kind、代稱、dir 算）。
	 *
	 * @param array<string, mixed> $info 候選或 registered() 的一筆。
	 * @param string               $slug 代稱。
	 */
	public static function identity_of( array $info, string $slug ): string {
		$id = (string) ( $info['id'] ?? '' );
		return '' !== $id ? $id : YSModuleOwnership::identity( (string) ( $info['kind'] ?? 'plugin' ), $slug, (string) ( $info['dir'] ?? '' ) );
	}

	/** 清同一請求內的快取（註冊點的驗證結果也清：它看模組清單判斷前綴衝突與產品型）。 */
	public static function reset(): void {
		self::$candidates = null;
		self::$hub_known  = null;
		YSModuleRegistrations::reset();
	}

	/* ───────────── 內部 ───────────── */

	/**
	 * 一筆候選。
	 *
	 * @param string               $slug 代稱。
	 * @param string               $kind plugin／mu／theme。
	 * @param array<string, string> $head 標頭。
	 * @param string               $file 主檔。
	 * @param string               $dir  資料夾。
	 * @param array<string, mixed> $ctx  classify 的情境。
	 * @param string[]             $stop 額外停用字（父主題）。
	 * @return array<string, mixed>
	 */
	private static function entry( string $slug, string $kind, array $head, string $file, string $dir, array $ctx, array $stop ): array {
		$result = self::classify( $slug, $head, $ctx );
		return [
			'slug'        => $slug,
			'kind'        => $kind,
			'name'        => '' !== $head['name'] ? $head['name'] : $slug,
			'version'     => $head['version'],
			'author'      => $head['author'],
			'text_domain' => $head['text_domain'],
			'file'        => $file,
			'dir'         => $dir,
			'mtime'       => is_file( $file ) ? (int) filemtime( $file ) : 0,
			'reasons'     => $result['reasons'],
			'excluded'    => $result['excluded'],
			'product'     => $result['product'],
			'update_uri'  => (string) ( $head['update_uri'] ?? '' ),
			'stop'        => array_values( array_filter( array_map( 'strval', $stop ) ) ),
		];
	}

	/**
	 * 外掛標頭。
	 *
	 * @param string $file 主檔。
	 * @return array<string, string>
	 */
	private static function plugin_headers( string $file ): array {
		$data = get_file_data(
			$file,
			[
				'name'        => 'Plugin Name',
				'version'     => 'Version',
				'author'      => 'Author',
				'author_uri'  => 'Author URI',
				'plugin_uri'  => 'Plugin URI',
				'update_uri'  => 'Update URI',
				'text_domain' => 'Text Domain',
			]
		);
		$out  = [];
		foreach ( $data as $key => $value ) {
			$out[ (string) $key ] = trim( wp_strip_all_tags( (string) $value ) );
		}
		return $out;
	}

	/**
	 * update_plugins 暫存：外掛 basename => 是不是 WordPress.org 的外掛（id 以 w.org/ 開頭）。暫存裡沒有的不列（未知）。
	 *
	 * @return array<string, bool>
	 */
	private static function wporg_map(): array {
		$transient = get_site_transient( 'update_plugins' );
		$out       = [];
		if ( ! is_object( $transient ) ) {
			return $out;
		}
		foreach ( [ 'response', 'no_update' ] as $bucket ) {
			foreach ( (array) ( $transient->$bucket ?? [] ) as $basename => $item ) {
				$id                          = is_object( $item ) ? (string) ( $item->id ?? '' ) : ( is_array( $item ) ? (string) ( $item['id'] ?? '' ) : '' );
				$out[ (string) $basename ] = 0 === strpos( $id, 'w.org/' );
			}
		}
		// 暫存的 checked 有、但兩個桶都沒有的＝WordPress.org 查不到（不是 .org 的外掛）。
		foreach ( array_keys( (array) ( $transient->checked ?? [] ) ) as $basename ) {
			if ( ! isset( $out[ (string) $basename ] ) ) {
				$out[ (string) $basename ] = false;
			}
		}
		return $out;
	}
}
