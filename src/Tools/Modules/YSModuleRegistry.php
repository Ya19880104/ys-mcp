<?php
/**
 * 自建模組：站台側寫（設計稿 §2）
 *
 * - 靜態部分（識別字、block.json 路徑、原始碼字面值、CPT／分類的原始碼歸屬）存快取表 YSCacheStore 的 module_scan_<簽章>（12 小時；0.3.0-beta.1 前是 transient）。
 *   簽章＝YS MCP 版本、WP 版本、啟用清單、各模組版本與主檔修改時間、佈景、模組設定、已註冊類型與分類名單。
 *   外掛版本或啟用清單改變就換簽章（等於失效）；module-list 帶 refresh=true 強制重建。
 *   module-* 工具呼叫時另外比對模組資料夾的檔案指紋（.php 與 block.json 的路徑、修改時間、大小；0.2.0-beta.3），
 *   同版本更新、主檔沒動也會重掃；其他地方不走資料夾（verify_sources()）。
 * - 註冊表類的歸屬（區塊、pattern、短代碼、CPT、REST、Abilities）同一請求內算一次。
 * - option 與資料表名單每次即時查（新 option 不會等快取）；後台頁讀管理員載入後台時拍的快照（快取表 module_admin_pages，不過期；沒有就退回原始碼掃描）。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\I18n\YSI18n;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSComponents\YSComponentRegistry;

defined( 'ABSPATH' ) || exit;

final class YSModuleRegistry {

	/** 靜態掃描在快取表（YSCacheStore）的鍵前綴（後面接簽章）。 */
	public const CACHE_PREFIX = 'module_scan_';

	/** 快取時間（12 小時）。 */
	public const CACHE_TTL = 43200;

	/** 後台頁快照在快取表的鍵（不過期，啟用清單變了或超過一天由 snapshot_admin_pages() 重拍）。 */
	public const SNAPSHOT_KEY = 'module_admin_pages';

	/** 後台頁快照的格式（2＝owners 以完整身分 id 為鍵，last030；舊格式當作沒有快照、下次載入後台重拍）。 */
	public const SNAPSHOT_FORMAT = 2;

	/** 每個模組最多列幾個 option。 */
	private const MAX_OPTIONS = 300;

	/** 使用處最多掃幾篇。 */
	public const USAGE_POST_LIMIT = 500;

	/** 靜態掃描格式版本（改了格式或識別字規則就換簽章；2＝fin 常數前綴要對得上代稱或 Text Domain；3＝register_setting 常數寫法、檔案指紋；
	 *  4＝sec030 自己定義的識別字前綴 identifiers）。 */
	private const SCAN_VERSION = 4;

	/** initialize 最多列幾個模組（0.4.0-beta.1，module_hint()）。 */
	public const INIT_MODULES_MAX = 10;

	/** filter ys_mcp_module_profile 收的鍵與長度上限。 */
	private const EXTRA_KEYS = [
		'summary'          => 2000,
		'docs'             => 20000,
		'block_docs'       => 8000,
		'examples'         => 20000,
		'operations'       => 2000,
		'option_docs'      => 4000,
		'table_docs'       => 4000,
		'readonly_options' => 191,
		'open_post_types'  => 20,
	];

	/** @var string|null 本次請求的簽章。 */
	private static ?string $signature = null;

	/** @var array<string, array<string, mixed>>|null 靜態掃描結果。 */
	private static ?array $static = null;

	/** @var array<string, array<string, mixed>>|null 側寫。 */
	private static ?array $profiles = null;

	/** @var array<string, array<string, array<string, mixed>>>|null slug => option 名 => 資訊。 */
	private static ?array $options = null;

	/** @var array<string, array<string, string>> slug => 照前綴是它的、但先不開放的 option 名 => 是哪個註冊沒有生效的模組的（1.7.0；跟 $options 一起算）。 */
	private static array $held_options = [];

	/** @var array<string, string[]>|null slug => 資料表全名。 */
	private static ?array $tables = null;

	/** @var array<string, array{attrs: array<string, array<string, bool>>, objects: array<string, array<string, bool>>}> 區塊名 => 站上用過的屬性鍵、陣列項目的欄位、物件屬性的子鍵。 */
	private static array $used_keys = [];

	/** @var array<string, array<string, mixed>> slug => 模組補充說明（filter）。 */
	private static array $extras = [];

	/** @var array<string, string> REST namespace 第一段（小寫）=> 歸屬：product／module／空（同一請求內）。 */
	private static array $rest_owned = [];

	/** @var bool 讀靜態掃描快取時要不要比對模組資料夾的檔案指紋（module-* 工具呼叫時才開，見 verify_sources()）。 */
	private static bool $verify_sources = false;

	/** @var array<string, string>|null slug => 檔案指紋（同一請求內）。 */
	private static ?array $fingerprints = null;

	/** @var array<string, string[]> 不在模組清單裡的模組，現掃的識別字前綴（資料夾|主檔 => 前綴；同一請求內）。 */
	private static array $identifiers = [];

	/* ───────────── 模組與簽章 ───────────── */

	/**
	 * 偵測到的模組的基本資料（代稱 => 資訊）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function modules(): array {
		return YSModuleDetector::modules();
	}

	/** 目前的簽章。 */
	public static function signature(): string {
		if ( null !== self::$signature ) {
			return self::$signature;
		}
		global $wp_version;
		$parts = [ self::SCAN_VERSION, defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '', (string) $wp_version, get_stylesheet(), get_template() ];
		foreach ( YSModuleDetector::candidates() as $slug => $info ) {
			$parts[] = $slug . ':' . ( $info['version'] ?? '' ) . ':' . ( $info['mtime'] ?? 0 ) . ':' . implode( '+', (array) ( $info['reasons'] ?? [] ) ) . ':' . ( $info['excluded'] ?? '' );
		}
		$parts[]   = wp_json_encode( YSModuleDetector::settings() );
		$parts[]   = implode( ',', get_post_types( [ '_builtin' => false ], 'names' ) );
		$parts[]   = implode( ',', get_taxonomies( [ '_builtin' => false ], 'names' ) );
		$signature = md5( implode( '|', $parts ) );
		// 註冊收集中（sec030）：模組清單還不完整，簽章不快取。
		if ( ! YSModuleRegistrations::collecting() ) {
			self::$signature = $signature;
		}
		return $signature;
	}

	/** 清同一請求內的快取（不刪快取表的值）。 */
	public static function reset(): void {
		self::$signature  = null;
		self::$static     = null;
		self::$profiles   = null;
		self::$options    = null;
		self::$tables     = null;
		self::$used_keys  = [];
		self::$extras       = [];
		self::$rest_owned   = [];
		self::$fingerprints = null;
		self::$identifiers  = [];
		YSModuleDetector::reset();
		YSModuleBlockRules::reset(); // 0.3.0-beta.7：陣列屬性子欄位定義的同請求快取。
	}

	/**
	 * module-* 工具呼叫時打開（0.2.0-beta.3）：之後讀靜態掃描快取要先比對模組資料夾的檔案指紋（YSModuleSource::fingerprint()），
	 * 不一樣就重掃。同版本更新、主檔沒動時，option、register_setting、區塊不用等 12 小時。
	 * 其他地方（tools/list 的分組、REST 通道判斷歸屬、區塊驗證）不走資料夾，照舊只看簽章。這個請求已經讀過快取時，清掉讓它重讀。
	 *
	 * @param bool $on 打開或關閉（自我測試用）。
	 */
	public static function verify_sources( bool $on = true ): void {
		if ( $on === self::$verify_sources ) {
			return;
		}
		self::$verify_sources = $on;
		self::$static         = null;
		self::$profiles       = null;
		self::$options        = null;
		self::$tables         = null;
		self::$used_keys      = [];
		self::$fingerprints   = null;
	}

	/**
	 * 每個模組資料夾的檔案指紋（同一請求內算一次）。
	 *
	 * @return array<string, string>
	 */
	public static function fingerprints(): array {
		if ( null !== self::$fingerprints ) {
			return self::$fingerprints;
		}
		$out = [];
		foreach ( self::modules() as $slug => $info ) {
			$out[ (string) $slug ] = YSModuleSource::fingerprint( (string) ( $info['dir'] ?? '' ), (string) ( $info['file'] ?? '' ) );
		}
		ksort( $out );
		self::$fingerprints = $out;
		return $out;
	}

	/** 只清 REST namespace 歸屬快取（YSRestRoutes::reset() 用）。 */
	public static function reset_rest_owned(): void {
		self::$rest_owned = [];
	}

	/**
	 * REST namespace 的第一段是不是 W3 偵測到的自建模組的（YSRestRoutes 判斷 ys- 開頭的 namespace 能不能寫入時用）。
	 * 和 routes_of() 同一套歸屬：第一段正規化後是某個模組的識別字、區塊命名空間或代稱；或這個第一段底下每條路由的
	 * 每個 handler，回呼檔案都在偵測到的模組裡（WordPress 自動加的 namespace 索引路由不算）。
	 * 不經過 profiles()：側寫會回頭呼叫 YSRestRoutes::blocked()，會遞迴。判斷不了一律回 false（只會更嚴）。
	 * 模組白名單放進來的產品型外掛（YSModuleOptionGuard::is_product_module）不算自建模組（fix3），先判產品：名稱同時對得上兩邊時當產品。
	 *
	 * @param string $first namespace 第一段（例：ys-acme）。
	 */
	public static function owns_rest_namespace( string $first ): bool {
		return 'module' === self::rest_namespace_owner( $first );
	}

	/**
	 * REST namespace 第一段屬於「模組白名單蓋過產品排除」的產品型外掛（fix3）：寫入一律封鎖（YSRestRoutes::blocked），
	 * 跟設定（YSModuleOptionGuard）、資料表查詢（YSModuleTableTools）一致。
	 *
	 * @param string $first namespace 第一段。
	 */
	public static function product_owns_rest_namespace( string $first ): bool {
		return 'product' === self::rest_namespace_owner( $first );
	}

	/**
	 * namespace 第一段的歸屬：'product'＝產品型模組（白名單放進來的產品，先判，只會更嚴）、'module'＝自建模組、''＝都不是或判斷不了。
	 *
	 * @param string $first namespace 第一段。
	 */
	private static function rest_namespace_owner( string $first ): string {
		$first = strtolower( trim( $first, '/' ) );
		if ( '' === $first ) {
			return '';
		}
		if ( isset( self::$rest_owned[ $first ] ) ) {
			return self::$rest_owned[ $first ];
		}
		$owner = '';
		try {
			$products = [];
			$plain    = [];
			foreach ( self::modules() as $slug => $info ) {
				if ( YSModuleOptionGuard::is_product_module( (string) $slug ) ) {
					$products[ $slug ] = $info;
				} else {
					$plain[ $slug ] = $info;
				}
			}
			if ( [] !== $products && self::namespace_owned_by( $first, $products ) ) {
				$owner = 'product';
			} elseif ( [] !== $plain && self::namespace_owned_by( $first, $plain ) ) {
				$owner = 'module';
			}
		} catch ( \Throwable $e ) {
			$owner = '';
		}
		self::$rest_owned[ $first ] = $owner;
		return $owner;
	}

	/**
	 * 這些模組裡有沒有哪個擁有這個 namespace 第一段：名稱對得上（識別字、區塊命名空間、代稱），或底下每條路由的每個 handler 都在這些模組裡。
	 *
	 * @param string                              $first   namespace 第一段（小寫）。
	 * @param array<string, array<string, mixed>> $modules 模組。
	 */
	private static function namespace_owned_by( string $first, array $modules ): bool {
		$static = self::static_scan();
		$norm   = YSModuleSource::normalize( $first );
		foreach ( $modules as $slug => $info ) {
			$scan  = $static[ $slug ] ?? self::scan_module( $info );
			$names = array_merge(
				(array) $scan['tokens'],
				array_map( [ YSModuleSource::class, 'normalize' ], (array) $scan['namespaces'] ),
				[ YSModuleSource::normalize( (string) $info['slug'] ) ]
			);
			if ( '' !== $norm && in_array( $norm, $names, true ) ) {
				return true;
			}
		}
		return self::namespace_handlers_in_modules( $first, $modules );
	}

	/** 強制重建：刪掉目前簽章的快取並清請求快取。 */
	public static function refresh(): void {
		YSCacheStore::delete( self::CACHE_PREFIX . self::signature() );
		self::reset();
	}

	/** 快取狀態（module-list 用）：cold＝沒有快取、stale＝有快取但模組檔案改過（這次會重掃）、cached。 */
	public static function cache_state(): string {
		$cached = YSCacheStore::get( self::CACHE_PREFIX . self::signature() );
		if ( ! is_array( $cached ) ) {
			return 'cold';
		}
		if ( self::$verify_sources && ( $cached['fingerprints'] ?? null ) !== self::fingerprints() ) {
			return 'stale';
		}
		return 'cached';
	}

	/* ───────────── 側寫 ───────────── */

	/**
	 * 全部模組的側寫（option、資料表、後台頁另外查）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function profiles(): array {
		if ( null !== self::$profiles ) {
			return self::$profiles;
		}
		$static = self::static_scan();
		$out    = [];
		foreach ( self::modules() as $slug => $info ) {
			$scan         = $static[ $slug ] ?? self::scan_module( $info );
			$out[ $slug ] = self::build_profile( $info, $scan );
		}
		self::$profiles = $out;
		return $out;
	}

	/**
	 * 一個模組的側寫。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, mixed>|null
	 */
	public static function profile( string $slug ): ?array {
		return self::profiles()[ strtolower( $slug ) ] ?? null;
	}

	/**
	 * initialize 用的模組摘要（0.4.0-beta.1）：代稱、名稱、區塊命名空間（block.json 掃到、而且這個請求有註冊區塊的）。
	 * 只讀模組清單與靜態掃描快取，不建完整側寫（側寫要走 pattern、REST、文件資料夾；initialize 每個連線都會跑）。
	 * 排序：有註冊（ys_mcp_register，在模組清單裡）的在前，再來有區塊的，最後照名稱。
	 * 沒有區塊、也沒註冊的子主題不列（0.4.0-beta.2）。
	 *
	 * @return array<int, array{slug: string, name: string, namespaces: string[], registered: bool}>
	 */
	public static function summaries(): array {
		$static   = self::static_scan();
		$block_ns = [];
		foreach ( array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() ) as $block ) {
			$pos = strpos( (string) $block, '/' );
			if ( false !== $pos ) {
				$block_ns[ substr( (string) $block, 0, $pos ) ] = true;
			}
		}
		$out = [];
		foreach ( self::modules() as $slug => $info ) {
			$ns = [];
			foreach ( (array) ( $static[ $slug ]['namespaces'] ?? [] ) as $n ) {
				$n = (string) $n;
				if ( 'core' !== $n && isset( $block_ns[ $n ] ) ) {
					$ns[ $n ] = true;
				}
			}
			$registered = YSModuleRegistrations::is_active( (string) $slug );
			// 0.4.0-beta.2：子主題沒有區塊也沒註冊時不列（它只是樣式外殼，列成「自建模組」反而誤導 AI）；module-list 照舊列。
			if ( 'theme' === (string) ( $info['kind'] ?? '' ) && [] === $ns && ! $registered ) {
				continue;
			}
			$name  = self::hint_name( YSComponentRegistry::strip_pua( YSModuleDetector::display_name( (array) $info ) ) );
			$out[] = [
				'slug'       => (string) $slug,
				'name'       => '' !== $name ? $name : (string) $slug,
				'namespaces' => array_keys( $ns ),
				'registered' => $registered,
			];
		}
		usort(
			$out,
			static fn( array $a, array $b ): int => [ $a['registered'] ? 0 : 1, [] !== $a['namespaces'] ? 0 : 1, $a['name'], $a['slug'] ]
				<=> [ $b['registered'] ? 0 : 1, [] !== $b['namespaces'] ? 0 : 1, $b['name'], $b['slug'] ]
		);
		return $out;
	}

	/**
	 * initialize 的模組提示（純函式，0.4.0-beta.1）：最多 INIT_MODULES_MAX 個模組的名稱與區塊命名空間（ns/*），
	 * 超過的寫「另有 N 個」；沒有模組回空字串。
	 *
	 * @param array<int, array<string, mixed>> $modules summaries() 的結果（slug、name、namespaces）。
	 */
	public static function module_hint( array $modules ): string {
		$modules = array_values( array_filter( $modules, 'is_array' ) );
		if ( [] === $modules ) {
			return '';
		}
		$parts = [];
		foreach ( array_slice( $modules, 0, self::INIT_MODULES_MAX ) as $m ) {
			$name = self::hint_name( (string) ( $m['name'] ?? '' ) );
			$name = '' !== $name ? $name : self::hint_name( (string) ( $m['slug'] ?? '' ) );
			$ns   = [];
			foreach ( array_slice( (array) ( $m['namespaces'] ?? [] ), 0, 5 ) as $n ) {
				if ( is_string( $n ) && 1 === preg_match( '/^[a-z0-9-]{1,64}$/', $n ) ) {
					$ns[] = $n . '/*';
				}
			}
			$parts[] = [] !== $ns
				? sprintf( YSI18n::ai( '「%1$s」（區塊 %2$s）' ), $name, implode( YSI18n::ai( '、' ), $ns ) )
				: sprintf( YSI18n::ai( '「%s」' ), $name );
		}
		$more = count( $modules ) - count( $parts );
		$list = implode( YSI18n::ai( '、' ), $parts );
		return YSI18n::ai_sentences(
			[
				$more > 0
					? sprintf( YSI18n::ai( '這個網站有自建模組：%1$s；另有 %2$s 個（用 ys-mcp__module-list 看全部）。' ), $list, $more )
					: sprintf( YSI18n::ai( '這個網站有自建模組：%s。' ), $list ),
				YSI18n::ai( '寫內容時優先用這些元件，先用 module-profile／module-block-example 看範例（工具 ys-mcp__module-profile、ys-mcp__module-block-example），照站上的寫法組區塊。' ),
			]
		);
	}

	/**
	 * initialize 的「沒授權模組工具」提示（純函式，0.4.0-beta.2）：只講有幾個模組、怎麼補授權，不列名稱與區塊。
	 * 站上有模組、但這條連線看不到 module-* 工具時用，讓 AI 能告訴使用者去哪裡補勾。
	 *
	 * @param int $count 模組數（summaries() 的筆數）。
	 */
	public static function missing_grant_hint( int $count ): string {
		if ( $count <= 0 ) {
			return '';
		}
		return YSI18n::ai_sentences(
			[
				sprintf( YSI18n::ai( '這個網站有 %s 個自建模組（網站自己的元件），但這條連線沒有授權「自建模組」那組工具，看不到元件的寫法。' ), $count ),
				YSI18n::ai( '要照網站元件組頁，請網站管理員到後台「我的連線」編輯這條連線，勾「自建模組」那組（列出、側寫、區塊範例都是唯讀）。' ),
			]
		);
	}

	/**
	 * 提示裡的模組名稱：去標籤、空白與換行併成一個空白、最多 60 字。
	 *
	 * @param string $name 名稱。
	 */
	private static function hint_name( string $name ): string {
		return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $name ) ) ), 0, 60 );
	}

	/**
	 * 模組的基本資料（給檔案工具用：dir、file）。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, mixed>|null
	 */
	public static function info( string $slug ): ?array {
		return self::modules()[ strtolower( $slug ) ] ?? null;
	}

	/**
	 * 區塊屬於哪個模組（不是模組區塊回空字串）。
	 *
	 * @param string $name 區塊名。
	 */
	public static function module_of_block( string $name ): string {
		foreach ( self::profiles() as $slug => $profile ) {
			if ( isset( $profile['blocks'][ $name ] ) ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * 是不是模組區塊。
	 *
	 * @param string $name 區塊名。
	 */
	public static function is_module_block( string $name ): bool {
		return '' !== $name && '' !== self::module_of_block( $name );
	}

	/**
	 * 第三方 ability 屬於哪個模組（命名空間是模組的識別字、代稱或 Text Domain；本外掛的不算）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function module_of_ability( string $name ): string {
		if ( YSAbilityPolicy::is_own( $name ) || false === strpos( $name, '/' ) ) {
			return '';
		}
		// 註冊點（0.3.0-beta.1）：認領的優先；有註冊的模組只算認領的（不用命名空間猜）。
		$claimed = YSModuleRegistrations::module_of_ability( $name );
		if ( '' !== $claimed ) {
			return $claimed;
		}
		$ns     = YSModuleSource::normalize( (string) strtok( $name, '/' ) );
		$static = self::static_scan();
		foreach ( self::modules() as $slug => $info ) {
			if ( YSModuleRegistrations::is_registered( (string) $slug ) ) {
				continue;
			}
			$names = array_merge( (array) ( $static[ $slug ]['tokens'] ?? [] ), [ YSModuleSource::normalize( (string) $slug ), YSModuleSource::normalize( (string) ( $info['text_domain'] ?? '' ) ) ] );
			if ( '' !== $ns && in_array( $ns, $names, true ) ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * 模組擁有的 option（即時查）：名稱 => {bytes, autoload, registered, writable, reason}。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, array<string, mixed>>
	 */
	public static function options_of( string $slug ): array {
		// 註冊點（0.3.0-beta.1）：有註冊的模組只看宣告的 option（沒宣告＝沒有）。
		if ( YSModuleRegistrations::is_active( $slug ) ) {
			return YSModuleRegistrations::options_of( $slug );
		}
		// 1.7.0：註冊沒有生效的模組不退回自動偵測：沒宣告過的、宣告唯讀的分不出來（跟 tables_of() 一樣）。
		if ( '' !== YSModuleMemory::lost( $slug ) ) {
			return [];
		}
		if ( null === self::$options ) {
			self::$options = self::scan_options();
		}
		return self::$options[ strtolower( $slug ) ] ?? [];
	}

	/**
	 * 照前綴算到這個模組、但屬於註冊沒有生效的別的模組，所以沒有列在 options_of() 裡的 option（1.7.0）。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, string> 名稱 => 是哪個模組的（顯示名稱）。
	 */
	public static function held_options_of( string $slug ): array {
		if ( YSModuleRegistrations::is_active( $slug ) ) {
			return [];
		}
		self::options_of( $slug ); // 掃過才知道。
		return self::$held_options[ strtolower( $slug ) ] ?? [];
	}

	/**
	 * 名稱符合這個模組的識別字多長（0＝不符合；1.7.0）。
	 *
	 * @param string $slug 代稱。
	 * @param string $name 資料表名（不含 $wpdb->prefix）。
	 */
	public static function owns_length( string $slug, string $name ): int {
		return YSModuleSource::owns_name( $name, (array) ( self::static_scan()[ strtolower( $slug ) ]['tokens'] ?? [] ) );
	}

	/**
	 * 模組擁有的資料表（全名，含 $wpdb->prefix；即時查）。永不開放的表、註冊沒有生效的模組的表都不在裡面（1.7.0）。
	 *
	 * @param string $slug 代稱。
	 * @return string[]
	 */
	public static function tables_of( string $slug ): array {
		// 註冊點（0.3.0-beta.1）：有註冊的模組只看宣告的資料表。
		if ( YSModuleRegistrations::is_active( $slug ) ) {
			return YSModuleMemory::without_closed( YSModuleRegistrations::tables_of( $slug ) );
		}
		// 1.7.0：註冊沒有生效的模組不退回自動偵測（YSModuleMemory）。
		if ( '' !== YSModuleMemory::lost( $slug ) ) {
			return [];
		}
		if ( null === self::$tables ) {
			self::$tables = self::scan_tables();
		}
		return YSModuleMemory::without_closed( self::$tables[ strtolower( $slug ) ] ?? [] );
	}

	/**
	 * 模組的後台頁：快照優先，沒有就是原始碼掃描。
	 *
	 * @param string $slug 代稱。
	 * @return array{source: string, captured_at: string, pages: array<int, array<string, string>>}
	 */
	public static function admin_pages_of( string $slug ): array {
		$slug     = strtolower( $slug );
		$snapshot = YSCacheStore::get( self::SNAPSHOT_KEY );
		if ( is_array( $snapshot ) && self::SNAPSHOT_FORMAT === (int) ( $snapshot['v'] ?? 0 ) && isset( $snapshot['owners'] ) && is_array( $snapshot['owners'] ) && (string) ( $snapshot['active'] ?? '' ) === self::active_hash() ) {
			// 快照以完整身分為鍵（last030）：代稱撞名（mu-plugin 與外掛資料夾同名）時不會把別人的頁算進來。
			$info = YSModuleDetector::modules()[ $slug ] ?? ( YSModuleDetector::candidates()[ $slug ] ?? null );
			$id   = is_array( $info ) ? YSModuleDetector::identity_of( $info, $slug ) : '';
			return [
				'source'      => 'snapshot',
				'captured_at' => (string) ( $snapshot['time'] ?? '' ),
				'pages'       => '' !== $id ? array_values( (array) ( $snapshot['owners'][ $id ] ?? [] ) ) : [],
			];
		}
		$static = self::static_scan();
		return [
			'source'      => 'source',
			'captured_at' => '',
			'pages'       => array_values( (array) ( $static[ $slug ]['admin_literals'] ?? [] ) ),
		];
	}

	/**
	 * 模組的補充說明（filter ys_mcp_module_profile；只收認得的鍵、截長度、去私用區字元）。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, mixed>
	 */
	public static function extra( string $slug ): array {
		$slug = strtolower( $slug );
		if ( isset( self::$extras[ $slug ] ) ) {
			return self::$extras[ $slug ];
		}
		$info = self::info( $slug );
		if ( null === $info ) {
			return [];
		}
		/**
		 * 自建模組補充自己的說明、範例、操作與唯讀設定。
		 *
		 * @param array<string, mixed> $extra  補充（預設空陣列）。可用鍵：summary、docs、block_docs、examples、operations、
		 *                                     option_docs、table_docs、readonly_options、open_post_types（0.2.0-beta.3）。
		 * @param string               $slug   模組代稱。
		 * @param array<string, mixed> $module 模組基本資料。
		 */
		$raw                   = apply_filters( 'ys_mcp_module_profile', [], $slug, $info );
		// 註冊點（0.3.0-beta.1）：說明類同鍵以註冊為準，open_post_types 只看註冊的 post_types。
		self::$extras[ $slug ] = YSModuleRegistrations::merge_extra( $slug, self::clean_extra( is_array( $raw ) ? $raw : [] ) );
		return self::$extras[ $slug ];
	}

	/**
	 * 模組的識別字（靜態掃描；註冊點核對前綴衝突用，0.3.0-beta.1）。
	 *
	 * @param string $slug 代稱。
	 * @return string[]
	 */
	public static function tokens_of( string $slug ): array {
		$slug = strtolower( $slug );
		if ( ! isset( self::modules()[ $slug ] ) ) {
			return [];
		}
		return array_values( array_map( 'strval', (array) ( self::static_scan()[ $slug ]['tokens'] ?? [] ) ) );
	}

	/**
	 * 模組自己定義的識別字前綴（sec030；YSModuleSource::identifier_prefixes）。在模組清單裡的用靜態掃描（有快取），
	 * 不在的（黑名單排除…）用資料夾與主檔現掃（同一請求內記住）。
	 *
	 * @param string $slug 代稱。
	 * @param string $dir  資料夾（單檔模組空字串）。
	 * @param string $file 主檔。
	 * @return string[]
	 */
	public static function identifiers_of( string $slug, string $dir, string $file ): array {
		$slug = strtolower( $slug );
		$info = self::modules()[ $slug ] ?? null;
		if ( is_array( $info ) && (string) ( $info['dir'] ?? '' ) === $dir && in_array( 'registered', (array) ( $info['reasons'] ?? [] ), true ) ) {
			$scan = self::static_scan()[ $slug ] ?? null;
			if ( is_array( $scan ) && isset( $scan['identifiers'] ) && is_array( $scan['identifiers'] ) ) {
				return array_values( array_map( 'strval', $scan['identifiers'] ) );
			}
		}
		$key = $dir . '|' . $file;
		if ( ! isset( self::$identifiers[ $key ] ) ) {
			self::$identifiers[ $key ] = YSModuleSource::identifier_prefixes( YSModuleSource::source_text( $dir, $file ) );
		}
		return self::$identifiers[ $key ];
	}

	/**
	 * 區塊在站上已經用過的屬性鍵（任何狀態，不含垃圾桶與自動草稿；同一請求內快取）。
	 *
	 * @param string $name 區塊名。
	 * @return string[]
	 */
	public static function used_attr_keys( string $name ): array {
		return array_keys( self::used_shape( $name )['attrs'] );
	}

	/**
	 * 站上這個區塊的某個陣列屬性裡，物件項目用過的欄位名。
	 *
	 * @param string $name 區塊名。
	 * @param string $attr 屬性。
	 * @return string[]
	 */
	public static function used_item_keys( string $name, string $attr ): array {
		return array_keys( (array) ( self::used_shape( $name )['attrs'][ $attr ] ?? [] ) );
	}

	/**
	 * 站上這個區塊的某個物件屬性用過的子鍵（0.3.0-beta.8；只看值是物件的實例的第一層鍵）。
	 *
	 * @param string $name 區塊名。
	 * @param string $attr 屬性。
	 * @return string[]
	 */
	public static function used_object_keys( string $name, string $attr ): array {
		return array_keys( (array) ( self::used_shape( $name )['objects'][ $attr ] ?? [] ) );
	}

	/**
	 * 站上用法的形狀（同一請求內快取）：attrs＝屬性鍵 => 陣列屬性裡物件項目的欄位名；
	 * objects＝屬性鍵 => 值是物件時的子鍵（0.3.0-beta.8）。
	 *
	 * @param string $name 區塊名。
	 * @return array{attrs: array<string, array<string, bool>>, objects: array<string, array<string, bool>>}
	 */
	private static function used_shape( string $name ): array {
		if ( isset( self::$used_keys[ $name ] ) ) {
			return self::$used_keys[ $name ];
		}
		$shape   = [];
		$objects = [];
		foreach ( self::scan_usage( $name, 'all' )['blocks'] as $hit ) {
			foreach ( (array) $hit['block']['attrs'] as $key => $value ) {
				$key           = (string) $key;
				$shape[ $key ] = $shape[ $key ] ?? [];
				if ( is_object( $value ) || ( is_array( $value ) && [] !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) ) {
					foreach ( array_keys( (array) $value ) as $field ) {
						$objects[ $key ][ (string) $field ] = true;
					}
				}
				if ( is_array( $value ) ) {
					foreach ( $value as $item ) {
						if ( is_array( $item ) || is_object( $item ) ) {
							foreach ( array_keys( (array) $item ) as $field ) {
								$shape[ $key ][ (string) $field ] = true;
							}
						}
					}
				}
			}
		}
		self::$used_keys[ $name ] = [
			'attrs'   => $shape,
			'objects' => $objects,
		];
		return self::$used_keys[ $name ];
	}

	/**
	 * 找區塊在站上的使用處（$wpdb 直查：多語外掛的 pre_get_posts 會依語言排除文章）。
	 * publish：只看已發佈；any：綁定帳號能編輯的任何狀態；all：不檢查權限（只給內部統計用，不回內容給呼叫者）。
	 *
	 * @param string $name   區塊名。
	 * @param string $status publish／any／all。
	 * @return array{posts: int, truncated: bool, blocks: array<int, array<string, mixed>>}
	 */
	public static function scan_usage( string $name, string $status ): array {
		global $wpdb;
		$like  = '%' . $wpdb->esc_like( '<!-- wp:' . $name . ' ' ) . '%';
		$where = 'publish' === $status ? "post_status = 'publish'" : "post_status NOT IN ('trash','auto-draft','inherit')";
		// 交易類型與不公開的類型（可能是表單個資）不算使用處（0.2.0-beta.3）。
		[ $not_in, $types ] = \YangSheep\MCP\Tools\Core\YSPostTools::restricted_types_sql();
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts} WHERE {$where} AND post_type NOT IN ('revision','customize_changeset'){$not_in} AND post_content LIKE %s ORDER BY (post_type = 'page') DESC, ID LIMIT %d", array_merge( $types, [ $like, self::USAGE_POST_LIMIT + 1 ] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where 是固定字串，$not_in 只有佔位符。
		$trunc = count( $rows ) > self::USAGE_POST_LIMIT;
		$rows  = array_slice( $rows, 0, self::USAGE_POST_LIMIT );
		$out   = [];
		$posts = 0;
		foreach ( $rows as $row ) {
			if ( \YangSheep\MCP\Tools\Core\YSPostTools::is_restricted_type( (string) $row->post_type ) ) {
				continue;
			}
			if ( 'any' === $status && 'publish' !== $row->post_status && ! current_user_can( 'edit_post', (int) $row->ID ) ) {
				continue;
			}
			$content = (string) $row->post_content;
			$tree    = \YangSheep\MCP\Tools\GreenShift\YSGsJson::restore_blocks( parse_blocks( $content ), $content );
			$found   = [];
			self::find_blocks( $tree, $name, [], $found );
			if ( [] === $found ) {
				continue;
			}
			++$posts;
			foreach ( $found as $hit ) {
				$out[] = [
					'post_id'   => (int) $row->ID,
					'title'     => (string) $row->post_title,
					'post_type' => (string) $row->post_type,
					'status'    => (string) $row->post_status,
					'block'     => $hit['block'],
					'ancestors' => $hit['ancestors'],
				];
			}
		}
		return [
			'posts'     => $posts,
			'truncated' => $trunc,
			'blocks'    => $out,
		];
	}

	/**
	 * 一個模組各區塊在站上（已發佈）用了幾次（一次查詢）。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, int>
	 */
	public static function block_usage_counts( string $slug ): array {
		$profile = self::profile( $slug );
		if ( null === $profile || [] === $profile['blocks'] ) {
			return [];
		}
		global $wpdb;
		$counts = array_fill_keys( array_keys( $profile['blocks'] ), 0 );
		$likes  = [];
		$args   = [];
		foreach ( (array) $profile['namespaces'] as $ns ) {
			$likes[] = 'post_content LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( '<!-- wp:' . $ns . '/' ) . '%';
		}
		if ( [] === $likes ) {
			return $counts;
		}
		$args[]             = self::USAGE_POST_LIMIT;
		[ $not_in, $types ] = \YangSheep\MCP\Tools\Core\YSPostTools::restricted_types_sql();
		$rows               = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ('revision','customize_changeset'){$not_in} AND (" . implode( ' OR ', $likes ) . ') LIMIT %d', array_merge( $types, $args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 只有佔位符。
		foreach ( $rows as $content ) {
			if ( preg_match_all( '/<!--\s+wp:([a-z0-9-]+\/[a-z0-9-]+)[\s\/]/', (string) $content, $m ) ) {
				foreach ( $m[1] as $block ) {
					if ( isset( $counts[ $block ] ) ) {
						++$counts[ $block ];
					}
				}
			}
		}
		return $counts;
	}

	/* ───────────── 後台頁快照 ───────────── */

	/**
	 * admin_menu（PHP_INT_MAX）：管理員載入後台時拍下各外掛／佈景的後台頁（選單 hook 的回呼檔案在哪個外掛資料夾）。
	 * 啟用清單沒變、內容一樣、未滿一天就不寫；存快取表（不過期）。
	 * 歸屬用 YSModuleOwnership::owner_of_file()（last030；符號連結對回、比完整身分），owners 以身分 id 為鍵（SNAPSHOT_FORMAT 2）。
	 */
	public static function snapshot_admin_pages(): void {
		if ( ! current_user_can( 'manage_options' ) || wp_doing_ajax() ) {
			return;
		}
		$active   = self::active_hash();
		$existing = YSCacheStore::get( self::SNAPSHOT_KEY );
		$current  = is_array( $existing ) && self::SNAPSHOT_FORMAT === (int) ( $existing['v'] ?? 0 );
		if ( $current && ( $existing['active'] ?? '' ) === $active && (int) ( $existing['ts'] ?? 0 ) > time() - DAY_IN_SECONDS ) {
			return;
		}
		global $menu, $submenu;
		$owners = [];
		$add    = static function ( string $page, string $parent, string $title, string $cap ) use ( &$owners ): void {
			$hook = get_plugin_page_hookname( $page, $parent );
			foreach ( self::hook_files( $hook ) as $file ) {
				// 歸屬跟註冊點同一套（last030）：符號連結對回外掛／mu-plugins／佈景，鍵是完整身分 id。
				$owner = YSModuleOwnership::owner_of_file( $file );
				if ( null === $owner ) {
					continue;
				}
				$owners[ $owner['id'] ][ $parent . '>' . $page ] = array_filter(
					[
						'title'      => mb_substr( trim( wp_strip_all_tags( $title ) ), 0, 120 ),
						'slug'       => mb_substr( $page, 0, 191 ),
						'parent'     => mb_substr( $parent, 0, 191 ),
						'capability' => mb_substr( $cap, 0, 60 ),
						'url'        => false !== strpos( $page, '.php' ) ? $page : 'admin.php?page=' . $page,
					],
					static fn( $v ) => '' !== $v
				);
				break;
			}
		};
		foreach ( (array) $menu as $item ) {
			if ( is_array( $item ) && isset( $item[2] ) && '' !== (string) $item[2] ) {
				$add( (string) $item[2], '', (string) ( $item[0] ?? '' ), (string) ( $item[1] ?? '' ) );
			}
		}
		foreach ( (array) $submenu as $parent => $items ) {
			foreach ( (array) $items as $item ) {
				if ( is_array( $item ) && isset( $item[2] ) && '' !== (string) $item[2] ) {
					$add( (string) $item[2], (string) $parent, (string) ( $item[0] ?? '' ), (string) ( $item[1] ?? '' ) );
				}
			}
		}
		foreach ( $owners as $owner => $pages ) {
			$owners[ $owner ] = array_slice( array_values( $pages ), 0, 60 );
		}
		$value = [
			'v'      => self::SNAPSHOT_FORMAT,
			'active' => $active,
			'ts'     => time(),
			'time'   => gmdate( 'c' ),
			'owners' => $owners,
		];
		if ( ! $current || ( $existing['owners'] ?? null ) !== $owners || ( $existing['active'] ?? '' ) !== $active || (int) ( $existing['ts'] ?? 0 ) <= time() - DAY_IN_SECONDS ) {
			YSCacheStore::set( self::SNAPSHOT_KEY, $value );
		}
	}

	/* ───────────── 內部：靜態掃描 ───────────── */

	/**
	 * 靜態掃描（快取表 YSCacheStore，值存 JSON：掃描結果只有字串、數字與陣列）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function static_scan(): array {
		if ( null !== self::$static ) {
			return self::$static;
		}
		$key    = self::CACHE_PREFIX . self::signature();
		$cached = YSCacheStore::get( $key );
		// module-* 工具呼叫時另外比對檔案指紋（verify_sources()）；其他時候只看簽章，不走資料夾。
		if ( is_array( $cached ) && isset( $cached['modules'] ) && is_array( $cached['modules'] )
			&& ( ! self::$verify_sources || ( $cached['fingerprints'] ?? null ) === self::fingerprints() ) ) {
			self::$static = $cached['modules'];
			return self::$static;
		}
		$out = [];
		foreach ( self::modules() as $slug => $info ) {
			$out[ $slug ] = self::scan_module( $info );
		}
		// 註冊收集中（sec030）：模組清單還不完整，掃描結果只當下用，不寫快取表也不記在記憶體。
		if ( YSModuleRegistrations::collecting() ) {
			return $out;
		}
		// 指紋只在 module-* 工具呼叫時算（不走資料夾的請求存 null，下一次 module-* 呼叫比對不上會重掃一次）。
		YSCacheStore::set(
			$key,
			[
				'modules'      => $out,
				'fingerprints' => self::$verify_sources ? self::fingerprints() : null,
			],
			self::CACHE_TTL
		);
		self::$static = $out;
		return $out;
	}

	/**
	 * 掃一個模組的原始碼與 block.json。
	 *
	 * @param array<string, mixed> $info 模組基本資料。
	 * @return array<string, mixed>
	 */
	private static function scan_module( array $info ): array {
		$dir         = (string) $info['dir'];
		$block_files = self::block_json_files( $info );
		$namespaces  = [];
		foreach ( array_keys( $block_files ) as $name ) {
			$namespaces[ (string) strtok( (string) $name, '/' ) ] = true;
		}
		$source = YSModuleSource::source_text( $dir, (string) $info['file'] );
		$tokens = YSModuleSource::tokens(
			[
				'slug'        => (string) $info['slug'],
				'text_domain' => (string) $info['text_domain'],
				'name'        => (string) $info['name'],
				'namespaces'  => array_keys( $namespaces ),
				'stop'        => (array) ( $info['stop'] ?? [] ),
			],
			$source
		);
		$types = [];
		$taxes = [];
		if ( false !== stripos( $source, 'register_post_type' ) ) {
			foreach ( get_post_types( [ '_builtin' => false ], 'names' ) as $type ) {
				if ( self::has_literal( $source, (string) $type ) ) {
					$types[] = (string) $type;
				}
			}
		}
		if ( false !== stripos( $source, 'register_taxonomy' ) ) {
			foreach ( get_taxonomies( [ '_builtin' => false ], 'names' ) as $tax ) {
				if ( self::has_literal( $source, (string) $tax ) ) {
					$taxes[] = (string) $tax;
				}
			}
		}
		return [
			'tokens'           => $tokens,
			'block_files'      => $block_files,
			'namespaces'       => array_keys( $namespaces ),
			'option_literals'  => array_slice( YSModuleSource::option_literals( $source ), 0, 400 ),
			'setting_literals' => array_slice( YSModuleSource::setting_literals( $source ), 0, 200 ),
			'table_literals'   => array_slice( YSModuleSource::table_literals( $source ), 0, 200 ),
			'admin_literals'   => array_slice( YSModuleSource::admin_page_literals( $source ), 0, 60 ),
			'post_types'       => $types,
			'taxonomies'       => $taxes,
			// sec030：只有用註冊點的模組需要（核對宣告的前綴），其他模組不存，快取表不變大（簽章含 reasons，註冊後會重掃）。
			'identifiers'      => in_array( 'registered', (array) ( $info['reasons'] ?? [] ), true ) ? YSModuleSource::identifier_prefixes( $source ) : [],
		];
	}

	/**
	 * 模組資料夾裡的 block.json：區塊名 => 相對路徑（深度 ≤ 5，同名偏好 build/）。
	 *
	 * @param array<string, mixed> $info 模組基本資料。
	 * @return array<string, string>
	 */
	private static function block_json_files( array $info ): array {
		$dir = (string) $info['dir'];
		if ( '' === $dir ) {
			return [];
		}
		$out = [];
		foreach ( YSModuleSource::walk( $dir, 5, [] ) as $abs ) {
			if ( 'block.json' !== basename( $abs ) || filesize( $abs ) > YSComponentRegistry::DOC_MAX_BYTES ) {
				continue;
			}
			$json = json_decode( (string) file_get_contents( $abs ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$name = is_array( $json ) && isset( $json['name'] ) && is_string( $json['name'] ) ? $json['name'] : '';
			$rel  = YSComponentRegistry::relative( $abs, $info );
			if ( '' !== $name && ( ! isset( $out[ $name ] ) || 0 === strpos( $rel, 'build/' ) ) ) {
				$out[ $name ] = $rel;
			}
		}
		ksort( $out );
		return $out;
	}

	/* ───────────── 內部：側寫組裝 ───────────── */

	/**
	 * 組一個模組的側寫（註冊表類的歸屬即時算）。
	 *
	 * @param array<string, mixed> $info 模組基本資料。
	 * @param array<string, mixed> $scan 靜態掃描。
	 * @return array<string, mixed>
	 */
	private static function build_profile( array $info, array $scan ): array {
		$registered = \WP_Block_Type_Registry::get_instance()->get_all_registered();
		$blocks     = [];
		$namespaces = array_fill_keys( (array) $scan['namespaces'], true );
		foreach ( (array) $scan['block_files'] as $name => $rel ) {
			if ( isset( $registered[ $name ] ) ) {
				$blocks[ $name ] = (string) $rel;
			}
		}
		foreach ( $registered as $name => $type ) {
			if ( isset( $blocks[ $name ] ) ) {
				continue;
			}
			$ns = (string) strtok( (string) $name, '/' );
			if ( isset( $namespaces[ $ns ] ) && 'core' !== $ns ) {
				$blocks[ $name ] = '';
				continue;
			}
			$file = self::callback_file( $type->render_callback ?? null );
			if ( '' !== $file && YSComponentRegistry::file_belongs( $file, $info ) ) {
				$blocks[ $name ]   = '';
				$namespaces[ $ns ] = true;
			}
		}
		ksort( $blocks );
		$block_info = [];
		foreach ( $blocks as $name => $rel ) {
			$block_info[ $name ] = self::block_summary( $registered[ $name ], $rel );
		}
		$tokens = (array) $scan['tokens'];
		return [
			'slug'        => (string) $info['slug'],
			'kind'        => (string) $info['kind'],
			'name'        => YSComponentRegistry::strip_pua( YSModuleDetector::display_name( $info ) ), // 註冊點：有註冊 name 的顯示註冊的。
			'version'     => (string) $info['version'],
			'author'      => (string) $info['author'],
			'text_domain' => (string) $info['text_domain'],
			'reasons'     => array_values( (array) $info['reasons'] ),
			'tokens'      => $tokens,
			'prefixes'    => array_map( static fn( $t ) => $t . '_', $tokens ),
			'namespaces'  => array_keys( $namespaces ),
			'blocks'      => $block_info,
			'patterns'    => self::patterns_of( $info, array_keys( $namespaces ) ),
			'shortcodes'  => self::shortcodes_of( $info ),
			'post_types'  => self::post_types_of( (array) $scan['post_types'], $tokens ),
			'taxonomies'  => self::taxonomies_of( (array) $scan['taxonomies'], $tokens ),
			'rest_routes' => self::routes_of( $info, $tokens, array_keys( $namespaces ) ),
			'abilities'   => self::abilities_of( (string) $info['slug'], $tokens, (string) $info['text_domain'] ),
			'docs'        => '' !== (string) $info['dir'] ? array_slice( array_values( array_filter( YSComponentRegistry::doc_tree( $info )['files'], static fn( $f ) => 'block.json' !== basename( (string) $f['path'] ) ) ), 0, 40 ) : [],
		];
	}

	/**
	 * 區塊摘要。
	 *
	 * @param \WP_Block_Type $type 區塊。
	 * @param string         $rel  block.json 相對路徑（沒有＝空字串）。
	 * @return array<string, mixed>
	 */
	private static function block_summary( \WP_Block_Type $type, string $rel ): array {
		$attrs = [];
		foreach ( (array) $type->attributes as $key => $def ) {
			if ( ! is_array( $def ) || 'lock' === $key || 'metadata' === $key || 'className' === $key || 'style' === $key ) {
				continue;
			}
			$attrs[ (string) $key ] = array_filter(
				[
					'type'    => $def['type'] ?? null,
					'default' => array_key_exists( 'default', $def ) && ( is_scalar( $def['default'] ) || ( is_array( $def['default'] ) && strlen( (string) wp_json_encode( $def['default'] ) ) <= 300 ) ) ? $def['default'] : null,
					'enum'    => isset( $def['enum'] ) && is_array( $def['enum'] ) ? array_slice( $def['enum'], 0, 30 ) : null,
					'source'  => $def['source'] ?? null,
				],
				static fn( $v ) => null !== $v
			);
		}
		$supports = [];
		foreach ( (array) $type->supports as $key => $value ) {
			if ( false !== $value ) {
				$supports[] = (string) $key;
			}
		}
		return array_filter(
			[
				'title'          => YSComponentRegistry::strip_pua( (string) $type->title ),
				'description'    => mb_substr( YSComponentRegistry::strip_pua( wp_strip_all_tags( (string) $type->description ) ), 0, 300 ),
				'category'       => (string) $type->category,
				'dynamic'        => $type->is_dynamic(),
				'attributes'     => $attrs,
				'supports'       => $supports,
				'parent'         => is_array( $type->parent ) ? $type->parent : null,
				'ancestor'       => is_array( $type->ancestor ) ? $type->ancestor : null,
				'allowed_blocks' => isset( $type->allowed_blocks ) && is_array( $type->allowed_blocks ) ? $type->allowed_blocks : null,
				'has_example'    => is_array( $type->example ),
				'block_json'     => $rel,
			],
			static fn( $v ) => null !== $v && '' !== $v
		);
	}

	/**
	 * 模組的版型：名稱 => 相對路徑或空字串。
	 *
	 * @param array<string, mixed> $info       模組。
	 * @param string[]             $namespaces 區塊命名空間。
	 * @return array<string, array<string, string>>
	 */
	private static function patterns_of( array $info, array $namespaces ): array {
		if ( ! class_exists( '\WP_Block_Patterns_Registry' ) ) {
			return [];
		}
		$prefixes = array_merge( $namespaces, [ (string) $info['slug'], 'theme-' === substr( (string) $info['slug'], 0, 6 ) ? substr( (string) $info['slug'], 6 ) : '' ] );
		$out      = [];
		foreach ( \WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			$name = (string) ( $pattern['name'] ?? '' );
			$path = (string) ( $pattern['filePath'] ?? '' );
			$hit  = '' !== $path ? YSComponentRegistry::file_belongs( $path, $info ) : false;
			if ( ! $hit ) {
				foreach ( array_filter( $prefixes ) as $prefix ) {
					if ( 0 === strpos( $name, $prefix . '/' ) || 0 === strpos( $name, $prefix . '-' ) ) {
						$hit = true;
						break;
					}
				}
			}
			if ( $hit ) {
				$out[ $name ] = [
					'title' => YSComponentRegistry::strip_pua( (string) ( $pattern['title'] ?? '' ) ),
					'file'  => '' !== $path ? YSComponentRegistry::relative( $path, $info ) : '',
				];
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 模組的短代碼（callback 的檔案在模組裡）。
	 *
	 * @param array<string, mixed> $info 模組。
	 * @return array<string, string> tag => 相對檔名。
	 */
	private static function shortcodes_of( array $info ): array {
		global $shortcode_tags;
		$out = [];
		foreach ( (array) $shortcode_tags as $tag => $callback ) {
			$file = self::callback_file( $callback );
			if ( '' !== $file && YSComponentRegistry::file_belongs( $file, $info ) ) {
				$out[ (string) $tag ] = YSComponentRegistry::relative( $file, $info );
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 模組的內容類型：原始碼字面值，退路是名稱屬於識別字；附已註冊的 meta。
	 *
	 * @param string[] $literal 原始碼找到的。
	 * @param string[] $tokens  識別字。
	 * @return array<string, array<string, mixed>>
	 */
	private static function post_types_of( array $literal, array $tokens ): array {
		$out = [];
		foreach ( get_post_types( [ '_builtin' => false ], 'objects' ) as $name => $object ) {
			$name = (string) $name;
			if ( ! in_array( $name, $literal, true ) && 0 === YSModuleSource::owns_name( $name, $tokens ) ) {
				continue;
			}
			$meta = [];
			foreach ( get_registered_meta_keys( 'post', $name ) as $key => $args ) {
				if ( count( $meta ) >= 60 ) {
					break;
				}
				$meta[ (string) $key ] = array_filter(
					[
						'type'         => $args['type'] ?? null,
						'single'       => ! empty( $args['single'] ),
						'show_in_rest' => ! empty( $args['show_in_rest'] ),
						'description'  => isset( $args['description'] ) && '' !== $args['description'] ? mb_substr( (string) $args['description'], 0, 200 ) : null,
					],
					static fn( $v ) => null !== $v
				);
			}
			$out[ $name ] = [
				'label'        => (string) $object->label,
				'public'       => (bool) $object->public,
				'show_in_rest' => (bool) $object->show_in_rest,
				'rest_base'    => $object->show_in_rest ? (string) ( $object->rest_base ?: $name ) : '',
				'supports'     => array_keys( (array) get_all_post_type_supports( $name ) ),
				'taxonomies'   => array_values( get_object_taxonomies( $name ) ),
				'count'        => (int) array_sum( (array) wp_count_posts( $name ) ),
				'meta'         => $meta,
			];
			// 不公開的類型（0.2.0-beta.3）：文章工具與 REST 通道預設不開放；要開放請在 ys_mcp_module_profile 宣告 open_post_types。
			if ( \YangSheep\MCP\Tools\Core\YSPostTools::is_hidden_type( $name ) ) {
				$out[ $name ]['closed_to_tools'] = true;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 模組的分類。
	 *
	 * @param string[] $literal 原始碼找到的。
	 * @param string[] $tokens  識別字。
	 * @return array<string, array<string, mixed>>
	 */
	private static function taxonomies_of( array $literal, array $tokens ): array {
		$out = [];
		foreach ( get_taxonomies( [ '_builtin' => false ], 'objects' ) as $name => $object ) {
			$name = (string) $name;
			if ( ! in_array( $name, $literal, true ) && 0 === YSModuleSource::owns_name( $name, $tokens ) ) {
				continue;
			}
			$terms        = wp_count_terms(
				[
					'taxonomy'   => $name,
					'hide_empty' => false,
				]
			);
			$out[ $name ] = [
				'label'        => (string) $object->label,
				'object_types' => array_values( (array) $object->object_type ),
				'show_in_rest' => (bool) $object->show_in_rest,
				'terms'        => is_wp_error( $terms ) ? 0 : (int) $terms,
			];
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 模組的 REST 路由：handler 回呼檔案在模組裡，或 namespace 第一段屬於識別字／區塊命名空間。附這個代理的授權。
	 *
	 * @param array<string, mixed> $info       模組。
	 * @param string[]             $tokens     識別字。
	 * @param string[]             $namespaces 區塊命名空間。
	 * @return array<int, array<string, mixed>>
	 */
	private static function routes_of( array $info, array $tokens, array $namespaces ): array {
		if ( ! function_exists( 'rest_get_server' ) ) {
			return [];
		}
		$server = rest_get_server();
		$routes = $server->get_routes();
		$grants = YSRequestContext::route_grants();
		$names  = array_merge( $tokens, array_map( [ YSModuleSource::class, 'normalize' ], $namespaces ), [ YSModuleSource::normalize( (string) $info['slug'] ) ] );
		$out    = [];
		foreach ( \YangSheep\MCP\Tools\Core\YSRestRoutes::table() as $entry ) {
			$ns_first = YSModuleSource::normalize( (string) strtok( ltrim( (string) $entry['namespace'], '/' ), '/' ) );
			$hit      = '' !== $ns_first && in_array( $ns_first, $names, true );
			if ( ! $hit ) {
				foreach ( (array) ( $routes[ $entry['pattern'] ] ?? [] ) as $handler ) {
					$file = self::callback_file( $handler['callback'] ?? null );
					if ( '' !== $file && YSComponentRegistry::file_belongs( $file, $info ) ) {
						$hit = true;
						break;
					}
				}
			}
			if ( ! $hit ) {
				continue;
			}
			$access = [];
			foreach ( \YangSheep\MCP\Tools\Core\YSRestRoutes::CATEGORIES as $category ) {
				$has = false;
				foreach ( $entry['methods'] as $method ) {
					if ( \YangSheep\MCP\Tools\Core\YSRestRoutes::category( $method ) === $category ) {
						$has = true;
						break;
					}
				}
				if ( ! $has ) {
					continue;
				}
				$blocked             = \YangSheep\MCP\Tools\Core\YSRestRoutes::blocked( $entry['template'], $category );
				$match               = \YangSheep\MCP\Tools\Core\YSRestRoutes::match_grant( $grants, $category, $entry['template'] );
				$access[ $category ] = '' !== $blocked ? 'blocked' : ( null === $match ? 'not_granted' : (string) $match[1] );
			}
			$out[] = [
				'route'   => (string) $entry['template'],
				'methods' => array_values( (array) $entry['methods'] ),
				'access'  => $access,
			];
			if ( count( $out ) >= 80 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * namespace 第一段底下的每條路由、每個 handler，回呼檔案是不是都在偵測到的模組裡（至少要有一個 handler）。
	 * WordPress 替每個 namespace 自動加的索引路由（WP_REST_Server::get_namespace_index）不算。
	 *
	 * @param string                              $first   namespace 第一段（小寫）。
	 * @param array<string, array<string, mixed>> $modules 偵測到的模組。
	 */
	private static function namespace_handlers_in_modules( string $first, array $modules ): bool {
		if ( ! function_exists( 'rest_get_server' ) ) {
			return false;
		}
		$routes = rest_get_server()->get_routes();
		$seen   = false;
		foreach ( \YangSheep\MCP\Tools\Core\YSRestRoutes::table() as $entry ) {
			$ns       = '' !== (string) $entry['namespace'] ? (string) $entry['namespace'] : (string) $entry['template'];
			$ns_first = strtolower( (string) strtok( ltrim( $ns, '/' ), '/' ) );
			if ( $ns_first !== $first ) {
				continue;
			}
			foreach ( (array) ( $routes[ $entry['pattern'] ] ?? [] ) as $handler ) {
				$callback = $handler['callback'] ?? null;
				if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) && $callback[0] instanceof \WP_REST_Server && 'get_namespace_index' === $callback[1] ) {
					continue;
				}
				$file = self::callback_file( $callback );
				$in   = false;
				if ( '' !== $file ) {
					foreach ( $modules as $info ) {
						if ( YSComponentRegistry::file_belongs( $file, $info ) ) {
							$in = true;
							break;
						}
					}
				}
				if ( ! $in ) {
					return false;
				}
				$seen = true;
			}
		}
		return $seen;
	}

	/**
	 * 模組的 Abilities（命名空間屬於識別字、代稱或 Text Domain）：風險、這個代理有沒有授權、MCP 工具名。
	 *
	 * @param string   $slug        代稱。
	 * @param string[] $tokens      識別字。
	 * @param string   $text_domain Text Domain。
	 * @return array<int, array<string, mixed>>
	 */
	private static function abilities_of( string $slug, array $tokens, string $text_domain ): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return [];
		}
		$names  = array_merge( $tokens, [ YSModuleSource::normalize( $slug ), YSModuleSource::normalize( $text_domain ) ] );
		$grants = YSRequestContext::grants();
		$out    = [];
		// 註冊點（0.3.0-beta.1）：有註冊的模組只列認領的 ability。
		$claimed = YSModuleRegistrations::is_active( $slug ) ? (array) ( YSModuleRegistrations::module( $slug )['abilities'] ?? [] ) : null;
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( YSAbilityPolicy::is_own( $name ) || false === strpos( $name, '/' ) ) {
				continue;
			}
			if ( null !== $claimed ) {
				if ( ! isset( $claimed[ $name ] ) ) {
					continue;
				}
			} else {
				$ns = YSModuleSource::normalize( (string) strtok( $name, '/' ) );
				if ( '' === $ns || ! in_array( $ns, $names, true ) ) {
					continue;
				}
			}
			$row = [
				'name'        => $name,
				'tool'        => YSAbilityPolicy::tool_name( $name ),
				'label'       => (string) $ability->get_label(),
				'description' => mb_substr( (string) $ability->get_description(), 0, 300 ),
				'risk'        => YSAbilityPolicy::risk( $ability ),
				'granted'     => array_key_exists( $name, $grants ) ? (string) $grants[ $name ] : '',
			];
			if ( null !== $claimed && '' !== (string) ( $claimed[ $name ]['approval'] ?? '' ) ) {
				$row['approval'] = (string) $claimed[ $name ]['approval'];
			}
			$out[] = $row;
		}
		return $out;
	}

	/* ───────────── 內部：option 與資料表 ───────────── */

	/**
	 * 全部模組擁有的 option（一次查詢；多個模組都吻合時歸最長前綴的）。
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private static function scan_options(): array {
		global $wpdb;
		$static = self::static_scan();
		$tokens = [];
		foreach ( self::modules() as $slug => $info ) {
			foreach ( (array) ( $static[ $slug ]['tokens'] ?? [] ) as $token ) {
				$tokens[ (string) $token ] = true;
			}
		}
		$out                = array_fill_keys( array_keys( self::modules() ), [] );
		self::$held_options = [];
		if ( [] === $out ) {
			return [];
		}
		$rows = [];
		if ( [] !== $tokens ) {
			$where = [];
			$args  = [];
			foreach ( array_keys( $tokens ) as $token ) {
				$where[] = '(option_name = %s OR option_name LIKE %s)';
				$args[]  = $token;
				$args[]  = $wpdb->esc_like( $token . '_' ) . '%';
			}
			$args[] = 3000;
			$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes, autoload FROM {$wpdb->options} WHERE " . implode( ' OR ', $where ) . ' ORDER BY option_name LIMIT %d', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 只有佔位符。
		}
		$registered = function_exists( 'get_registered_settings' ) ? get_registered_settings() : [];
		foreach ( $rows as $row ) {
			$name  = (string) $row['option_name'];
			$owner = self::best_owner( $name, $static );
			if ( '' === $owner || 0 === strpos( $name, 'ys_mcp_' ) || count( $out[ $owner ] ) >= self::MAX_OPTIONS ) {
				continue;
			}
			$held = self::held_by_other( $owner, $name );
			if ( '' !== $held ) {
				self::$held_options[ $owner ][ $name ] = $held;
				continue;
			}
			$out[ $owner ][ $name ] = self::option_row( $name, (int) $row['bytes'], (string) $row['autoload'], $registered[ $name ] ?? null, $owner );
		}
		// register_setting 註冊、名稱出現在模組原始碼 register_setting 裡的，也算（不管前綴）。
		foreach ( self::modules() as $slug => $info ) {
			foreach ( (array) ( $static[ $slug ]['setting_literals'] ?? [] ) as $name ) {
				if ( isset( $out[ $slug ][ $name ] ) || ! isset( $registered[ $name ] ) || 0 === strpos( (string) $name, 'ys_mcp_' ) ) {
					continue;
				}
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT LENGTH(option_value) AS bytes, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! is_array( $row ) ) {
					continue;
				}
				$held = self::held_by_other( (string) $slug, (string) $name );
				if ( '' !== $held ) {
					self::$held_options[ $slug ][ (string) $name ] = $held;
				} else {
					$out[ $slug ][ (string) $name ] = self::option_row( (string) $name, (int) $row['bytes'], (string) $row['autoload'], $registered[ $name ], (string) $slug );
				}
			}
			ksort( $out[ $slug ] );
		}
		return $out;
	}

	/**
	 * 一筆 option 的資訊。
	 *
	 * @param string     $name       名稱。
	 * @param int        $bytes      大小。
	 * @param string     $autoload   autoload。
	 * @param array|null $registered register_setting 的參數。
	 * @param string     $owner      所屬模組代稱（自建模組自己的 ys_* 設定放行，見 YSModuleOptionGuard）。
	 * @return array<string, mixed>
	 */
	private static function option_row( string $name, int $bytes, string $autoload, ?array $registered, string $owner ): array {
		$reason = YSModuleOptionGuard::blocked_reason( $name, $owner );
		if ( '' !== $reason ) {
			$reason = 'YS MCP 保護清單：' . $reason;
		} elseif ( \YangSheep\MCP\Security\YSSecretMasker::is_secret_option( $name ) || \YangSheep\MCP\Security\YSSecretMasker::is_secret_name( $name ) ) {
			$reason = '名稱像密碼、金鑰或 token';
		}
		$schema = null;
		if ( is_array( $registered ) ) {
			$rest   = $registered['show_in_rest'] ?? false;
			$schema = is_array( $rest ) && is_array( $rest['schema'] ?? null ) ? $rest['schema'] : null;
			if ( null === $schema && isset( $registered['type'] ) ) {
				$schema = [ 'type' => (string) $registered['type'] ];
			}
		}
		return array_filter(
			[
				'bytes'      => $bytes,
				'autoload'   => $autoload,
				'registered' => is_array( $registered ),
				'schema'     => $schema,
				'writable'   => '' === $reason,
				'reason'     => '' !== $reason ? $reason : null,
			],
			static fn( $v ) => null !== $v
		);
	}

	/**
	 * 全部模組的資料表（SHOW TABLES 一次；排除核心表與 ys_mcp_*；歸最長前綴）。
	 *
	 * @return array<string, string[]>
	 */
	private static function scan_tables(): array {
		global $wpdb;
		$static = self::static_scan();
		$out    = array_fill_keys( array_keys( self::modules() ), [] );
		if ( [] === $out ) {
			return [];
		}
		$prefix = $wpdb->prefix;
		$core   = array_map( 'strtolower', array_values( $wpdb->tables( 'all', false ) ) );
		$names  = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $names as $full ) {
			$full = (string) $full;
			$rest = strtolower( substr( $full, strlen( $prefix ) ) );
			if ( '' === $rest || in_array( $rest, $core, true ) || 0 === strpos( $rest, 'ys_mcp_' ) || ( is_multisite() && preg_match( '/^\d+_/', $rest ) ) || ! preg_match( '/^[A-Za-z0-9_]{1,64}$/', $full ) ) {
				continue;
			}
			$owner = self::best_owner( $rest, $static );
			if ( '' !== $owner && '' === self::held_by_other( $owner, $rest ) ) {
				$out[ $owner ][] = $full;
			}
		}
		foreach ( $out as $slug => $list ) {
			sort( $list );
			$out[ $slug ] = $list;
		}
		return $out;
	}

	/**
	 * 這個名稱是不是註冊沒有生效的模組的（1.7.0）：它的設定與資料表不改算到前綴比較短的別的模組。
	 *
	 * @param string $owner 照前綴算到的模組。
	 * @param string $name  設定名，或不含資料表前綴的表名。
	 * @return string 那個模組的顯示名稱；空字串＝不是。
	 */
	private static function held_by_other( string $owner, string $name ): string {
		return YSModuleMemory::held_by( strtolower( $name ), self::owns_length( $owner, $name ) );
	}

	/**
	 * 名稱歸哪個模組（最長前綴；一樣長時照代稱排序取第一個）。
	 *
	 * @param string                              $name   名稱。
	 * @param array<string, array<string, mixed>> $static 靜態掃描。
	 */
	private static function best_owner( string $name, array $static ): string {
		$best  = '';
		$score = 0;
		$slugs = array_keys( self::modules() );
		sort( $slugs );
		foreach ( $slugs as $slug ) {
			$len = YSModuleSource::owns_name( $name, (array) ( $static[ $slug ]['tokens'] ?? [] ) );
			if ( $len > $score ) {
				$score = $len;
				$best  = (string) $slug;
			}
		}
		return $best;
	}

	/* ───────────── 內部：工具 ───────────── */

	/**
	 * 遞迴找區塊，記下祖先鏈（最外層在前）。
	 *
	 * @param array<int, array<string, mixed>> $blocks    區塊。
	 * @param string                           $name      名稱。
	 * @param array<int, array<string, mixed>> $ancestors 祖先。
	 * @param array<int, array<string, mixed>> $found     結果。
	 */
	private static function find_blocks( array $blocks, string $name, array $ancestors, array &$found ): void {
		foreach ( $blocks as $block ) {
			if ( ( $block['blockName'] ?? '' ) === $name ) {
				$found[] = [
					'block'     => $block,
					'ancestors' => $ancestors,
				];
			}
			if ( ! empty( $block['innerBlocks'] ) && count( $found ) < 2000 ) {
				$chain   = $ancestors;
				$chain[] = $block;
				self::find_blocks( $block['innerBlocks'], $name, $chain, $found );
			}
		}
	}

	/**
	 * callback 定義所在的檔案（找不到回空字串）。
	 *
	 * @param mixed $callback callback。
	 */
	private static function callback_file( $callback ): string {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && 2 === count( $callback ) && ( is_object( $callback[0] ) || is_string( $callback[0] ) ) ) {
				$ref = new \ReflectionMethod( $callback[0], (string) $callback[1] );
			} elseif ( $callback instanceof \Closure || ( is_string( $callback ) && function_exists( $callback ) ) ) {
				$ref = new \ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$ref = new \ReflectionMethod( $callback, '__invoke' );
			} else {
				return '';
			}
			return (string) $ref->getFileName();
		} catch ( \ReflectionException $e ) {
			return '';
		}
	}

	/**
	 * 一個 hook 上所有回呼的檔案。
	 *
	 * @param string $hook hook 名稱。
	 * @return string[]
	 */
	private static function hook_files( string $hook ): array {
		global $wp_filter;
		if ( '' === $hook || ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof \WP_Hook ) {
			return [];
		}
		$out = [];
		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( (array) $callbacks as $callback ) {
				$file = self::callback_file( $callback['function'] ?? null );
				if ( '' !== $file ) {
					$out[] = $file;
				}
			}
		}
		return $out;
	}

	/** 啟用清單＋佈景＋YS MCP 版本的雜湊（後台頁快照用）。 */
	private static function active_hash(): string {
		$active = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		sort( $active );
		return md5( wp_json_encode( $active ) . '|' . get_stylesheet() . '|' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '' ) );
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
	 * 整理 filter 給的補充（註冊點的說明類也用這個清理，0.3.0-beta.1 起公開）。
	 *
	 * 文字不拿掉角括號（說明裡的 <slug> 這類預留位置原樣保留；輸出時各自跳脫）。
	 * $cut 收到被截斷的地方（0.3.0-beta.2，註冊點拿來在「註冊問題」記提醒）：
	 * 每列 { field, length, max, items }，items=true 是個數超過上限、多的沒收。
	 *
	 * @param array<string, mixed>                   $raw 原始。
	 * @param array<int, array<string, mixed>>|null $cut 被截斷的地方（輸出）。
	 * @return array<string, mixed>
	 */
	public static function clean_extra( array $raw, ?array &$cut = null ): array {
		$out   = [];
		$cut   = [];
		$text  = static function ( $v, int $max, string $field ) use ( &$cut ): string {
			$s = YSComponentRegistry::strip_pua( is_scalar( $v ) ? (string) $v : '' );
			$n = mb_strlen( $s );
			if ( $n > $max ) {
				$cut[] = [ 'field' => $field, 'length' => $n, 'max' => $max, 'items' => false ];
			}
			return mb_substr( $s, 0, $max );
		};
		$slice = static function ( $v, int $max, string $field, bool $keep_keys = false ) use ( &$cut ): array {
			$list = $keep_keys ? (array) $v : array_values( (array) $v );
			if ( count( $list ) > $max ) {
				$cut[] = [ 'field' => $field, 'length' => count( $list ), 'max' => $max, 'items' => true ];
			}
			return array_slice( $list, 0, $max, $keep_keys );
		};
		foreach ( self::EXTRA_KEYS as $key => $max ) {
			if ( ! isset( $raw[ $key ] ) ) {
				continue;
			}
			$value = $raw[ $key ];
			switch ( $key ) {
				case 'summary':
				case 'docs':
				case 'option_docs':
				case 'table_docs':
					$out[ $key ] = $text( $value, $max, $key );
					break;
				case 'block_docs':
					$out[ $key ] = [];
					foreach ( $slice( $value, 100, $key, true ) as $block => $doc ) {
						$out[ $key ][ (string) $block ] = $text( $doc, $max, $key . '.' . $block );
					}
					break;
				case 'examples':
					$out[ $key ] = [];
					foreach ( $slice( $value, 20, $key ) as $i => $example ) {
						$example       = (array) $example;
						$out[ $key ][] = [
							'title'       => $text( $example['title'] ?? '', 200, $key . '.' . $i . '.title' ),
							'description' => $text( $example['description'] ?? '', 1000, $key . '.' . $i . '.description' ),
							'markup'      => $text( $example['markup'] ?? '', $max, $key . '.' . $i . '.markup' ),
						];
					}
					break;
				case 'operations':
					$out[ $key ] = [];
					foreach ( $slice( $value, 40, $key ) as $i => $op ) {
						$op            = (array) $op;
						$out[ $key ][] = array_filter(
							[
								'ability'     => $text( $op['ability'] ?? '', 191, $key . '.' . $i . '.ability' ),
								'route'       => $text( $op['route'] ?? '', 191, $key . '.' . $i . '.route' ),
								'description' => $text( $op['description'] ?? '', $max, $key . '.' . $i . '.description' ),
							]
						);
					}
					break;
				case 'readonly_options':
					$out[ $key ] = [];
					foreach ( $slice( $value, 200, $key ) as $name ) {
						if ( is_string( $name ) && preg_match( '/^[A-Za-z0-9_\-\.:]{1,191}$/', $name ) ) {
							$out[ $key ][] = $name;
						}
					}
					break;
				case 'open_post_types':
					// 模組明確開放自己不公開的文章類型給文章工具（0.2.0-beta.3；YSPostTools::opened_types()）。
					$out[ $key ] = [];
					foreach ( $slice( $value, 20, $key ) as $name ) {
						if ( is_string( $name ) && preg_match( '/^[a-z0-9_\-]{1,20}$/', $name ) ) {
							$out[ $key ][] = $name;
						}
					}
					break;
			}
		}
		return $out;
	}
}
