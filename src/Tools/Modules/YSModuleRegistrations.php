<?php
/**
 * 自建模組註冊點 ys_mcp_register（0.3.0-beta.1 模組註冊）
 *
 * 站台個別開發的元件模組（不是 YS CART、YS MENU、YS CACHE 這類有內建工具包的產品）用這個註冊點明確告訴 YS MCP
 * 自己有哪些東西可以給 AI 用，不用靠偵測去猜：
 *
 *     add_action( 'ys_mcp_register', function ( $registrar ) {
 *         $registrar->module( 'my-module', [ 'contract' => 1, 'name' => '我的模組', 'post_types' => [ 'my_case' ], … ] );
 *     } );
 *
 * 時機：wp_loaded 之後第一次需要模組資訊（模組偵測、內容模型、工具歸屬）時收集一次，每個回呼各自包 try/catch
 * （一個模組出錯不影響別的）。之後同一個請求不再收（把 $registrar 存起來晚點再呼叫會被拒收）。
 *
 * 規則（細節見 docs/module-contract.md）：
 * - 身分看呼叫位置的檔案（YSModuleOwnership），代稱要等於那個外掛資料夾、mu-plugin 或子主題；內建產品（BUILTIN）不收；
 *   同一個代稱只收第一次；contract 必填整數，目前支援 1。
 * - 宣告不等於授權：代理一樣要逐項授權，寫入一樣照核准規則；宣告只會讓規則更嚴，不會更鬆。
 * - 歸屬核對：只能宣告自己註冊的文章類型、自己前綴的 option 與資料表與 meta、自己命名空間而且執行回呼在自己資料夾的 ability。
 * - 封鎖清單解不開：YSOptionGuard、交易類型、核心表、YS MCP 的表、別的外掛的前綴；產品型外掛（PRODUCTS、內嵌 Hub Client）
 *   註冊後會出現在模組清單，但設定照樣不能改、資料表照樣不能查、REST 寫入照樣擋（跟模組白名單同一套）。
 * - 宣告錯誤（型別不對、不是自己的、重複）只拒收那一項並記原因（後台「模組註冊」分頁看得到），不影響 YS MCP 與別的模組。
 * - 有註冊的模組：option 與資料表只看宣告（沒宣告＝沒有）；ability 只看認領的；文件類說明同鍵以註冊為準；
 *   open_post_types 只看註冊的 post_types；內容模型同代稱、同類型＋meta 以註冊為準。
 * - 樣式類別（0.3.0-beta.4，style_classes）：模組自己 CSS 裡的設計類別，GreenShift 工具當成可用的類別（列出、驗證時算已知、
 *   class-upsert 不准建同名的全域類別）。類別名要用自己的前綴（底線換成連字號）開頭。
 * - 類別前綴（0.3.0-beta.5，class_prefixes）：前台類別不是身分前綴開頭的模組（例 acme-hero）宣告自己的類別前綴，
 *   通過核對（不是保留或工具類前綴、別的模組沒用、自己的 .css 有、站上別的外掛與佈景的 .css 沒有）之後 style_classes 可以用。
 * - 保留前綴（0.3.0-beta.6，reserved_prefixes()）：有宣告 class_prefixes 或 style_classes 的模組，可以當 style_classes 開頭的前綴
 *   （採用的類別前綴、身分前綴與 prefixes 推出來的樣式前綴）都保留給模組：GreenShift 的本頁 local 類別與全域類別不准用這些開頭，
 *   markup-validate 對沒宣告的這種類別提醒「由模組自己輸出，不要手寫」。
 *
 * - 永不開放的表（1.7.0，closed_tables）：任何情況都查不到，註冊失效、模組停用或移除之後也一樣；同時列在 tables 的以不開放為準。
 *   契約版本沒有動：舊的註冊沒有這個鍵照常採用，舊版 YS MCP 看到只當成不認得的鍵。
 *
 * 結果只放在請求記憶體，不寫資料庫（樣式類別的 .css 檢查、類別前綴的 .css 掃描結果另外快取在 YSCacheStore）。
 * 例外（1.7.0）：核對過的前綴、永不開放的表與工具的核准等級記在 YSModuleMemory，內容變了才寫；註冊失效時靠它不開放資料表與設定、
 * 讓「永遠要核准」的工具照樣永遠要核准。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Security\YSOptionGuard;
use YangSheep\MCP\Security\YSSecretMasker;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSComponents\YSComponentRegistry;

defined( 'ABSPATH' ) || exit;

final class YSModuleRegistrations {

	/** 註冊點（action）名稱。 */
	public const ACTION = 'ys_mcp_register';

	/** 目前支援的契約版本。 */
	public const CONTRACT = 1;

	/** 內建產品：有自己的工具包，不走註冊點（* 結尾＝前綴）。 */
	public const BUILTIN = [
		'ys-mcp',
		'ys-cart',
		'ys-cart-*',
		'ys-admin-menu',
		'ys-admin-cache',
		'ys-plugin-hub',
		'ys-plugin-hub-client',
		'ys-plugin-products',
	];

	/** 認得的鍵。 */
	public const KEYS = [
		'contract',
		'name',
		'description',
		'prefixes',
		'post_types',
		'content_models',
		'options',
		'tables',
		'abilities',
		'summary',
		'docs',
		'block_docs',
		'examples',
		'operations',
		'option_docs',
		'table_docs',
		'style_classes',
		'class_prefixes',
		'fields', // 1.4.0：欄位層（YangSheep\MCP\Fields\YSModuleFieldDecl）。
		'closed_tables', // 1.7.0：永不開放的表。
	];

	/** 說明類的鍵（跟 ys_mcp_module_profile 同格式）。 */
	public const DOC_KEYS = [ 'summary', 'docs', 'block_docs', 'examples', 'operations', 'option_docs', 'table_docs' ];

	/** ability 的核准宣告。 */
	public const APPROVALS = [ 'always', 'approval', 'auto' ];

	/** 各項上限。 */
	public const LIMITS = [
		'prefixes'        => 10,
		'post_types'      => 20,
		'content_models'  => 20,
		'options'         => 100,
		'tables'          => 30,
		'closed_tables'   => 100,
		'abilities'       => 100,
		'style_classes'   => 300,
		'style_modifiers' => 20,
		'class_prefixes'  => 5,
	];

	/** 樣式類別名的格式（0.3.0-beta.4）：小寫英數、底線與連字號，字母開頭，1～81 字（BEM 的 --、__ 可以用）。 */
	public const STYLE_CLASS_PATTERN = '/^[a-z][a-z0-9_-]{0,80}$/';

	/** 樣式類別不能用的開頭：GreenShift（gs-、gs_、gspb、gsbp-）、WordPress 核心與區塊（wp-、has-、is-、align）、Blocksy（ct-）。 */
	public const STYLE_RESERVED = [ 'gs-', 'gs_', 'gspb', 'gsbp-', 'wp-', 'has-', 'is-', 'align', 'ct-' ];

	/** 樣式類別宣告收的欄位。 */
	public const STYLE_FIELDS = [ 'description', 'group', 'parent', 'modifiers', 'example' ];

	/** 樣式類別的文字上限（字數）。 */
	private const STYLE_TEXT = [
		'description' => 500,
		'group'       => 40,
		'example'     => 2000,
	];

	/** 樣式類別 .css 檢查在快取表（YSCacheStore）的鍵前綴（後面接代稱與簽章）。 */
	public const STYLE_CSS_CACHE = 'module_style_css:';

	/** 樣式類別 .css 檢查的快取時間（12 小時；模組版本、主檔修改時間或宣告的類別變了就換鍵）。 */
	private const STYLE_CSS_TTL = 43200;

	/** 樣式類別 .css 檢查的上限：檔案數、單檔大小、合計大小、資料夾深度。 */
	private const STYLE_CSS_MAX_FILES = 200;
	private const STYLE_CSS_MAX_FILE  = 2097152;
	private const STYLE_CSS_MAX_TOTAL = 8388608;
	private const STYLE_CSS_DEPTH     = 6;

	/**
	 * 模組前台 .css 類別選擇器掃描在快取表（YSCacheStore）的鍵前綴（0.3.0-beta.9；後面接代稱與簽章，TTL 同 STYLE_CSS_TTL）。
	 * 0.4.0-beta.1 改 v2：值從「類別名清單」改成「類別名 => 第一個出現的檔案（相對模組資料夾）」，換前綴，舊格式的列放著到期。
	 */
	public const FRONT_CSS_CACHE = 'module_front_css_v2:';

	/** 類別前綴的格式（0.3.0-beta.5）：小寫英數、字母開頭、2～31 字，最後接一個連字號（單段，中間不能有連字號；例 acme-）。 */
	public const CLASS_PREFIX_PATTERN = '/^[a-z][a-z0-9]{1,30}-$/';

	/**
	 * 類別前綴不能用的工具類與框架前綴（0.3.0-beta.5；比對去掉結尾連字號後完全相同）：說明 => 前綴。
	 * 一個字母的（m-、p-、d-、g-、w-、h-、z-）格式本來就不收，不列。
	 */
	public const CLASS_PREFIX_UTILITY = [
		'Bootstrap／Tailwind 的間距工具類（margin、padding、gap）'        => [ 'mt', 'mb', 'ml', 'mr', 'ms', 'me', 'mx', 'my', 'pt', 'pb', 'pl', 'pr', 'ps', 'pe', 'px', 'py', 'gx', 'gy', 'gap', 'space' ],
		'Bootstrap／Tailwind 的版面工具類（格線、flex、定位、顯示）'       => [ 'col', 'cols', 'row', 'rows', 'container', 'flex', 'grid', 'order', 'offset', 'float', 'position', 'top', 'bottom', 'start', 'end', 'left', 'right', 'inset', 'translate', 'justify', 'items', 'content', 'self', 'place', 'basis', 'grow', 'shrink', 'columns', 'vstack', 'hstack', 'ratio', 'aspect', 'sticky', 'fixed', 'overflow', 'visible', 'invisible', 'hidden', 'block', 'inline', 'object', 'box', 'clearfix', 'vr' ],
		'Bootstrap／Tailwind 的尺寸工具類'                               => [ 'mw', 'mh', 'vw', 'vh', 'min', 'max', 'size' ],
		'Bootstrap／Tailwind 的文字工具類'                               => [ 'text', 'fs', 'fw', 'fst', 'lh', 'font', 'leading', 'tracking', 'lead', 'display', 'small', 'mark', 'truncate', 'whitespace', 'break', 'indent', 'decoration', 'underline' ],
		'Bootstrap／Tailwind 的顏色、邊框、陰影與效果工具類'               => [ 'bg', 'border', 'rounded', 'shadow', 'opacity', 'ring', 'outline', 'fill', 'stroke', 'from', 'via', 'to', 'divide', 'accent', 'caret', 'blur', 'brightness', 'contrast', 'grayscale', 'hue', 'invert', 'saturate', 'sepia', 'backdrop', 'drop', 'mix', 'transform', 'rotate', 'scale', 'skew', 'origin', 'transition', 'duration', 'ease', 'delay', 'animate', 'cursor', 'select', 'pointer', 'touch', 'snap', 'scroll', 'will', 'sr', 'not', 'group', 'peer', 'dark', 'link', 'focus', 'visually', 'stretched', 'user' ],
		'Bootstrap 的元件類別'                                           => [ 'btn', 'nav', 'navbar', 'card', 'alert', 'badge', 'modal', 'dropdown', 'carousel', 'accordion', 'breadcrumb', 'pagination', 'progress', 'spinner', 'toast', 'tooltip', 'popover', 'form', 'input', 'table', 'list', 'img', 'figure', 'placeholder', 'offcanvas', 'collapse', 'close' ],
		'圖示字型（Font Awesome、Bootstrap Icons、Dashicons、Elementor…）' => [ 'fa', 'fas', 'far', 'fab', 'fal', 'fad', 'fat', 'fass', 'fasr', 'fasl', 'icon', 'icons', 'bi', 'ion', 'mdi', 'dashicons', 'eicon', 'glyphicon', 'material' ],
		'WordPress 核心與佈景慣用的類別'                                  => [ 'menu', 'page', 'post', 'widget', 'site', 'entry', 'screen', 'sub', 'current', 'comment', 'comments', 'search', 'custom', 'logo', 'admin', 'login' ],
		'GreenShift 全域類別（1.7.2 以前 AI 建的都用 ys-）'              => [ 'ys' ],
	];

	/** 類別前綴 .css 掃描在快取表（YSCacheStore）的鍵前綴（後面接代稱與簽章）。 */
	public const CLASS_PREFIX_CACHE = 'module_class_prefix:';

	/** 類別前綴掃描其他外掛、mu-plugins、佈景的上限：檔案數、合計大小（單檔與深度同 STYLE_CSS_*）。 */
	private const CLASS_PREFIX_OTHER_MAX_FILES = 1500;
	private const CLASS_PREFIX_OTHER_MAX_TOTAL = 33554432;

	/** 撞用時每個前綴記幾筆（誰、哪個檔、哪個類別）。 */
	private const CLASS_PREFIX_HITS = 5;

	/** 錯誤紀錄上限。 */
	private const MAX_ERRORS = 200;

	/** 前綴最短長度。 */
	private const MIN_PREFIX = 4;

	/** 錯誤代碼的說明（後台用）。 */
	public const ERROR_LABELS = [
		'owner_unknown'        => '看不出是誰在註冊',
		'builtin'              => '內建產品不走註冊點',
		'slug_mismatch'        => '代稱不是自己的',
		'duplicate'            => '重複註冊',
		'contract_missing'     => '沒寫契約版本',
		'contract_unsupported' => '契約版本不支援',
		'unknown_key'          => '不認得的鍵',
		'exception'            => '模組的註冊程式執行時出錯',
		'late'                 => '收集結束後才註冊',
		'slug_collision'       => '代稱跟站上別的外掛、mu-plugin 或佈景撞名',
		'inactive_copy'        => '提醒：站上有同一外掛的停用副本（註冊照收）',
		'truncated'            => '提醒：文字超過上限，只收前段（註冊照收）',
		'css_missing'          => '提醒：宣告的樣式類別在模組的 .css 檔裡找不到（註冊照收）',
	];

	/**
	 * 1.8.0：註冊問題的顯示文字（目前畫面的語言）。
	 *
	 * @return array<string, string>
	 */
	public static function error_labels(): array {
		return [
			'owner_unknown'        => __( '看不出是誰在註冊', 'ys-mcp' ),
			'builtin'              => __( '內建產品不走註冊點', 'ys-mcp' ),
			'slug_mismatch'        => __( '代稱不是自己的', 'ys-mcp' ),
			'duplicate'            => __( '重複註冊', 'ys-mcp' ),
			'contract_missing'     => __( '沒寫契約版本', 'ys-mcp' ),
			'contract_unsupported' => __( '契約版本不支援', 'ys-mcp' ),
			'unknown_key'          => __( '不認得的鍵', 'ys-mcp' ),
			'exception'            => __( '模組的註冊程式執行時出錯', 'ys-mcp' ),
			'late'                 => __( '收集結束後才註冊', 'ys-mcp' ),
			'slug_collision'       => __( '代稱跟站上別的外掛、mu-plugin 或佈景撞名', 'ys-mcp' ),
			'inactive_copy'        => __( '提醒：站上有同一外掛的停用副本（註冊照收）', 'ys-mcp' ),
			'truncated'            => __( '提醒：文字超過上限，只收前段（註冊照收）', 'ys-mcp' ),
			'css_missing'          => __( '提醒：宣告的樣式類別在模組的 .css 檔裡找不到（註冊照收）', 'ys-mcp' ),
		];
	}

	/** 只是提醒、不算註冊問題的代碼（後台「註冊問題」的數字不算它們；last030 停用副本、0.3.0-beta.2 文字截斷、0.3.0-beta.4 樣式類別找不到 CSS）。 */
	public const NOTICE_CODES = [ 'inactive_copy', 'truncated', 'css_missing' ];

	/** @var bool 這個請求收集過了。 */
	private static bool $collected = false;

	/** @var bool 正在收集（回呼執行中）。 */
	private static bool $collecting = false;

	/** @var array<string, array<string, mixed>> 收下的註冊（第一關）：代稱 => slug、kind、dir、file、source、contract、name、args。 */
	private static array $calls = [];

	/** @var array<int, array<string, string>> 錯誤：slug、code、message、source。 */
	private static array $errors = [];

	/** @var array<string, array<string, mixed>> 驗證過的結果（第二關）。 */
	private static array $validated = [];

	/** @var array<string, bool> 正在驗證的模組（防遞迴）。 */
	private static array $validating = [];

	/** @var array<string, array<string, mixed>> 樣式類別 .css 檢查結果（快取鍵 => 結果；同一請求內）。 */
	private static array $style_css = [];

	/** @var array<string, array<string, mixed>> 類別前綴 .css 掃描結果（快取鍵 => 結果；同一請求內，0.3.0-beta.5）。 */
	private static array $class_prefix_scan = [];

	/** @var array<string, string[]> 類別前綴掃描走過的資料夾（「資料夾|深度」=> 檔案；同一請求內，0.3.0-beta.5）。 */
	private static array $class_prefix_walk = [];

	/** @var bool 類別前綴的快取要不要比對檔案指紋（後台「模組註冊」分頁打開；0.3.0-beta.5）。 */
	private static bool $verify_class_prefixes = false;

	/** @var array<string, array{slug: string, module: string, file: string}>|null 模組前台 .css 的類別 => 模組與檔案（同一請求內，0.3.0-beta.9；0.4.0-beta.1 加檔案）。 */
	private static ?array $front_css_classes = null;

	/* ───────────── 收集 ───────────── */

	/**
	 * 收集註冊（wp_loaded 之後、同一個請求只跑一次）。每個回呼各自 try/catch。
	 */
	public static function collect(): void {
		if ( self::$collected || self::$collecting || ! did_action( 'wp_loaded' ) ) {
			return;
		}
		self::$collected  = true;
		self::$collecting = true;
		$registrar        = new YSModuleRegistrar(
			static function ( string $file, int $line, string $slug, array $args ): bool {
				if ( ! self::$collecting ) {
					$owner = YSModuleOwnership::owner_of_file( $file );
					self::error( null !== $owner ? $owner['slug'] : self::safe_slug( $slug ), 'late', __( 'YS MCP 收集註冊之後才呼叫 module()（請在 ys_mcp_register 的回呼裡直接呼叫）', 'ys-mcp' ), YSModuleOwnership::relative( $file ) );
					return false;
				}
				return self::receive( $file, $line, $slug, $args );
			}
		);
		global $wp_filter, $wp_actions, $wp_current_filter;
		$wp_actions[ self::ACTION ] = (int) ( $wp_actions[ self::ACTION ] ?? 0 ) + 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 讓 did_action( 'ys_mcp_register' ) 照常回報。
		$wp_current_filter[]        = self::ACTION; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 讓回呼裡的 doing_action() 照常回報。
		try {
			$hook = $wp_filter[ self::ACTION ] ?? null;
			if ( $hook instanceof \WP_Hook ) {
				$callbacks = $hook->callbacks;
				ksort( $callbacks, SORT_NUMERIC );
				foreach ( $callbacks as $list ) {
					foreach ( (array) $list as $callback ) {
						$function = $callback['function'] ?? null;
						if ( ! is_callable( $function ) ) {
							continue;
						}
						try {
							call_user_func_array( $function, (int) ( $callback['accepted_args'] ?? 1 ) > 0 ? [ $registrar ] : [] );
						} catch ( \Throwable $e ) {
							$file  = self::callback_file( $function );
							$owner = '' !== $file ? YSModuleOwnership::owner_of_file( $file ) : null;
							// 訊息先換掉主機絕對路徑再截長度（sec030；error() 也會再換一次）。
							self::error( null !== $owner ? $owner['slug'] : '', 'exception', sprintf( /* translators: 1: 錯誤類型 2: 錯誤訊息 */ __( '%1$s：%2$s', 'ys-mcp' ), get_class( $e ), mb_substr( YSModuleOwnership::scrub_paths( wp_strip_all_tags( $e->getMessage() ) ), 0, 300 ) ), '' !== $file ? YSModuleOwnership::relative( $file ) : '' );
						}
					}
				}
			}
		} finally {
			array_pop( $wp_current_filter );
			self::$collecting = false;
			// 回呼裡可能問過模組資訊（例：呼叫 wp_has_ability() 觸發 Abilities API 初始化 → 內容模型 → 模組清單），
			// 那時收下的註冊還不完整：清掉 wp_loaded 那組快取，下次用到時照完整的註冊重算（sec030）。
			self::reset_caches();
		}
	}

	/**
	 * 註冊收集中（回呼執行中）：這段時間算出的模組清單、內容模型、類型判斷、靜態掃描都不完整，不可以快取（sec030）。
	 */
	public static function collecting(): bool {
		return self::$collecting;
	}

	/**
	 * 清模組相關的請求快取（wp_loaded 與收集結束時用）：模組偵測與靜態掃描、文章類型判斷、內容模型、註冊點的驗證結果。
	 * 只清已經載入的類別（沒載入＝之前沒算過）。
	 */
	public static function reset_caches(): void {
		if ( class_exists( YSModuleRegistry::class, false ) ) {
			YSModuleRegistry::reset();
		} elseif ( class_exists( YSModuleDetector::class, false ) ) {
			YSModuleDetector::reset();
		}
		self::reset();
		if ( class_exists( YSPostTools::class, false ) ) {
			YSPostTools::reset_type_cache();
		}
		if ( class_exists( \YangSheep\MCP\Tools\Content\YSContentModels::class, false ) ) {
			\YangSheep\MCP\Tools\Content\YSContentModels::reset();
		}
		if ( class_exists( YSModuleInstalledTokens::class, false ) ) {
			YSModuleInstalledTokens::reset();
		}
	}

	/**
	 * 清請求內的結果。
	 *
	 * @param bool $all true＝連收下的註冊與錯誤一起清（下一次會重新收集；自我測試用）。
	 */
	public static function reset( bool $all = false ): void {
		self::$validated         = [];
		self::$validating        = [];
		self::$style_css         = [];
		self::$class_prefix_scan = [];
		self::$class_prefix_walk = [];
		self::$front_css_classes = null;
		YSModuleOwnership::reset(); // mu-plugins、佈景的符號連結對應（last030）重新看。
		YSModuleMemory::reset();
		if ( $all ) {
			self::$calls     = [];
			self::$errors    = [];
			self::$collected = false;
		}
	}

	/**
	 * 類別前綴的快取要不要比對檔案指紋（0.3.0-beta.5）：打開時讀到快取先重算 .css 檔的指紋（只看路徑、修改時間、大小，不讀內容），
	 * 不一樣就重掃。後台「模組註冊」分頁載入時打開（admin_data()），其他時候只看簽章。切換時清掉這個請求的核對結果，下次用到重驗。
	 *
	 * @param bool $on 打開或關閉。
	 * @return bool 切換前的狀態。
	 */
	public static function verify_class_prefixes( bool $on = true ): bool {
		$before = self::$verify_class_prefixes;
		if ( $on !== $before ) {
			self::$verify_class_prefixes = $on;
			self::$validated             = [];
			self::$class_prefix_scan     = [];
			self::$class_prefix_walk     = [];
		}
		return $before;
	}

	/**
	 * 代稱是不是內建產品（不走註冊點）。
	 *
	 * @param string $slug 代稱。
	 */
	public static function is_builtin( string $slug ): bool {
		$slug = strtolower( $slug );
		foreach ( self::BUILTIN as $rule ) {
			if ( '*' === substr( $rule, -1 ) ? 0 === strpos( $slug, substr( $rule, 0, -1 ) ) : $slug === $rule ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 收下的註冊（第一關，給模組偵測用）：代稱 => slug、id（完整身分）、kind、dir、file、name、text_domain、version。
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function registered(): array {
		self::collect();
		$out = [];
		foreach ( self::$calls as $slug => $call ) {
			$out[ $slug ] = [
				'slug'        => (string) $slug,
				'id'          => (string) $call['id'],
				'kind'        => (string) $call['kind'],
				'dir'         => (string) $call['dir'],
				'file'        => (string) $call['file'],
				'name'        => (string) $call['name'],
				'text_domain' => (string) $call['text_domain'],
				'version'     => (string) $call['version'],
			];
		}
		return $out;
	}

	/**
	 * 有沒有收下這個模組的註冊。
	 *
	 * @param string $slug 代稱。
	 */
	public static function is_registered( string $slug ): bool {
		self::collect();
		return isset( self::$calls[ strtolower( $slug ) ] );
	}

	/**
	 * 有註冊而且在模組清單裡（沒被黑名單或 ys_mcp_modules 排除）。
	 *
	 * @param string $slug 代稱。
	 */
	public static function is_active( string $slug ): bool {
		$slug = strtolower( $slug );
		if ( ! self::is_registered( $slug ) ) {
			return false;
		}
		$info = YSModuleDetector::modules()[ $slug ] ?? null;
		// 模組清單裡的同代稱項目要是同一個身分（sec030；ys_mcp_modules 塞進同名的別人不算）。
		return is_array( $info ) && YSModuleDetector::identity_of( $info, $slug ) === (string) self::$calls[ $slug ]['id'];
	}

	/**
	 * 驗證過的註冊（第二關，第一次用到才驗）。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, mixed>|null 沒註冊回 null。
	 */
	public static function module( string $slug ): ?array {
		$slug = strtolower( $slug );
		self::collect();
		if ( ! isset( self::$calls[ $slug ] ) ) {
			return null;
		}
		if ( isset( self::$validated[ $slug ] ) ) {
			return self::$validated[ $slug ];
		}
		if ( isset( self::$validating[ $slug ] ) ) {
			return self::pending( self::$calls[ $slug ] ); // 驗證中又被問到：先回最嚴的空結果。
		}
		self::$validating[ $slug ] = true;
		try {
			$result = self::validate( self::$calls[ $slug ] );
		} catch ( \Throwable $e ) {
			$result               = self::pending( self::$calls[ $slug ] );
			$result['status']     = 'error';
			$result['rejected'][] = [
				'section' => 'module',
				'item'    => '*',
				'reason'  => sprintf( /* translators: %s: 錯誤類型 */ __( '驗證時發生例外（%s），整個註冊不採用', 'ys-mcp' ), get_class( $e ) ),
			];
		} finally {
			unset( self::$validating[ $slug ] );
		}
		// Abilities API 初始化進行中（YS MCP 註冊自己的工具時就會問到內容模型）：排在後面的外掛還沒註冊 ability，
		// 這時的結果只當下用、不快取，init 結束後第一次問到再重驗（ability 認領才不會整個請求都失敗）。
		// 註冊收集中（sec030）：後面的模組還沒註冊，前綴衝突與模組清單都不完整，也不快取。
		if ( ! self::abilities_initializing() && ! self::$collecting ) {
			self::$validated[ $slug ] = $result;
			if ( 'error' !== $result['status'] ) {
				// 1.7.0：記下來，之後註冊失效時還知道哪些表是它的、哪些永不開放、哪些工具永遠要核准。
				YSModuleMemory::remember( (string) self::$calls[ $slug ]['id'], $slug, $result['name'], self::own_prefixes( self::$calls[ $slug ] ), $result['closed_tables'], self::strict_claims( self::$calls[ $slug ] ) );
			}
		}
		return $result;
	}

	/**
	 * 原始宣告裡核准等級是 always 或 approval 的工具（1.7.0；YSModuleMemory 記的）。
	 * 跟 ability_approval() 一樣不看認領有沒有通過核對：這兩個等級只會更嚴。
	 *
	 * @param array<string, mixed> $call 收件紀錄。
	 * @return array<string, string> 工具 => 等級。
	 */
	private static function strict_claims( array $call ): array {
		$out = [];
		foreach ( is_array( $call['args']['abilities'] ?? null ) ? $call['args']['abilities'] : [] as $name => $claim ) {
			$level = is_array( $claim ) ? ( $claim['approval'] ?? '' ) : '';
			if ( in_array( $level, [ 'always', 'approval' ], true ) && ! YSAbilityPolicy::is_own( (string) $name ) ) {
				$out[ (string) $name ] = $level;
			}
		}
		return $out;
	}

	/**
	 * Abilities API 的類別或 ability 註冊是否正在進行（這時 ability 清單還不完整）。
	 */
	private static function abilities_initializing(): bool {
		return doing_action( 'wp_abilities_api_init' ) || doing_action( 'wp_abilities_api_categories_init' );
	}

	/**
	 * 錯誤紀錄（收件時就拒收的註冊、回呼例外、不認得的鍵）。
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function errors(): array {
		self::collect();
		return self::$errors;
	}

	/* ───────────── 給各工具的存取點 ───────────── */

	/**
	 * 註冊模組的 option（只列宣告而且存在的）：名稱 => bytes、autoload、registered、schema、writable、reason、description、declared。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, array<string, mixed>>
	 */
	public static function options_of( string $slug ): array {
		$mod = self::module( $slug );
		if ( null === $mod || [] === $mod['options'] ) {
			return [];
		}
		global $wpdb;
		$names = array_keys( $mod['options'] );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes, autoload FROM {$wpdb->options} WHERE option_name IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')', $names ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 只有佔位符。
		$registered = function_exists( 'get_registered_settings' ) ? get_registered_settings() : [];
		$out        = [];
		foreach ( $rows as $row ) {
			$name = (string) $row['option_name'];
			if ( ! isset( $mod['options'][ $name ] ) ) {
				continue; // 資料庫定序不分大小寫：只認宣告的寫法。
			}
			$decl         = $mod['options'][ $name ];
			$out[ $name ] = array_filter(
				[
					'bytes'       => (int) $row['bytes'],
					'autoload'    => (string) $row['autoload'],
					'registered'  => isset( $registered[ $name ] ),
					'schema'      => $decl['schema'],
					'writable'    => (bool) $decl['writable'],
					'reason'      => '' !== (string) $decl['reason'] ? (string) $decl['reason'] : null,
					'description' => '' !== (string) $decl['description'] ? (string) $decl['description'] : null,
					'declared'    => true,
				],
				static fn( $v ) => null !== $v
			);
		}
		ksort( $out );
		return $out;
	}

	/**
	 * 註冊模組的資料表（全名）。
	 *
	 * @param string $slug 代稱。
	 * @return string[]
	 */
	public static function tables_of( string $slug ): array {
		$mod = self::module( $slug );
		if ( null === $mod ) {
			return [];
		}
		$out = array_keys( $mod['tables'] );
		sort( $out );
		return $out;
	}

	/**
	 * 一張註冊的資料表的宣告。
	 *
	 * @param string $slug  代稱。
	 * @param string $table 全名。
	 * @return array{name: string, columns: string[]|null, pii: string[], description: string}|null
	 */
	public static function table( string $slug, string $table ): ?array {
		$mod = self::module( $slug );
		return null !== $mod && isset( $mod['tables'][ $table ] ) ? $mod['tables'][ $table ] : null;
	}

	/**
	 * 把註冊的說明併進 ys_mcp_module_profile 的結果：說明類同鍵以註冊為準；open_post_types 只看註冊的 post_types；
	 * readonly_options 保留 filter 的（只會更嚴）。
	 *
	 * @param string               $slug  代稱。
	 * @param array<string, mixed> $extra filter 的結果（已清理）。
	 * @return array<string, mixed>
	 */
	public static function merge_extra( string $slug, array $extra ): array {
		if ( ! self::is_active( $slug ) ) {
			return $extra;
		}
		$mod = self::module( $slug );
		if ( null === $mod ) {
			return $extra;
		}
		foreach ( (array) $mod['extra'] as $key => $value ) {
			if ( in_array( $key, self::DOC_KEYS, true ) && '' !== $value && [] !== $value ) {
				$extra[ $key ] = $value;
			}
		}
		$extra['open_post_types'] = array_values( (array) $mod['post_types'] );
		return $extra;
	}

	/**
	 * 註冊的內容模型（給 YSContentModels::all()；只收在模組清單裡的模組）：模型代稱 => 宣告（post_types 已核過、帶 module、source）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function content_models(): array {
		self::collect();
		$out = [];
		foreach ( array_keys( self::$calls ) as $slug ) {
			if ( ! self::is_active( (string) $slug ) ) {
				continue;
			}
			$mod = self::module( (string) $slug );
			foreach ( (array) ( $mod['content_models'] ?? [] ) as $model => $decl ) {
				if ( ! isset( $out[ $model ] ) ) {
					$out[ $model ] = $decl;
				}
			}
		}
		return $out;
	}

	/**
	 * 模組宣告的樣式類別（0.3.0-beta.4；GreenShift 工具用）。模組依註冊順序、同一模組依類別名排序；同名先註冊的優先
	 * （核對時後來的已經拒收）。
	 *
	 * @param bool $all false＝只算在模組清單裡的模組（列出、驗證時算已知）；true＝收下的註冊都算（class-upsert 撞名保護：
	 *                  模組被黑名單或 ys_mcp_modules 排除時，它的 CSS 照樣在前台）。
	 * @return array<string, array<string, mixed>> 類別名 => module（代稱）、module_name、description、group、parent、modifiers、
	 *                                             example、css_missing（模組資料夾的 .css 檔裡找不到這個類別名）。
	 */
	public static function style_classes( bool $all = false ): array {
		self::collect();
		$out = [];
		foreach ( array_keys( self::$calls ) as $slug ) {
			$slug = (string) $slug;
			if ( ! $all && ! self::is_active( $slug ) ) {
				continue;
			}
			$mod     = self::module( $slug );
			$classes = is_array( $mod['style_classes'] ?? null ) ? $mod['style_classes'] : [];
			if ( [] === $classes ) {
				continue;
			}
			$missing = array_fill_keys( array_map( 'strval', (array) ( $mod['style_css']['missing'] ?? [] ) ), true );
			ksort( $classes, SORT_STRING );
			foreach ( $classes as $name => $decl ) {
				$name = (string) $name;
				if ( isset( $out[ $name ] ) ) {
					continue;
				}
				$out[ $name ] = [
					'module'      => $slug,
					'module_name' => (string) $mod['name'],
					'description' => (string) $decl['description'],
					'group'       => (string) $decl['group'],
					'parent'      => (string) $decl['parent'],
					'modifiers'   => array_values( array_map( 'strval', (array) $decl['modifiers'] ) ),
					'example'     => (string) $decl['example'],
					'css_missing' => isset( $missing[ $name ] ),
				];
			}
		}
		return $out;
	}

	/**
	 * 模組的保留前綴（0.3.0-beta.6；GreenShift 工具用）。有宣告 class_prefixes 或 style_classes（非空陣列）的模組，
	 * 「可以當 style_classes 開頭的前綴」都保留給它：採用的類別前綴（class_prefixes 通過核對的），以及樣式前綴
	 * （身分前綴與通過核對的 prefixes 底線換成連字號、後面接連字號，例 ys-acme-、acme-）。這些開頭的類別由模組自己輸出：
	 * 本頁 local 類別與全域類別不准用，markup-validate 對沒宣告的這種類別提醒不要手寫。
	 * 收下的註冊都算（模組被黑名單或 ys_mcp_modules 排除時，它的 CSS 照樣在前台；同 style_classes( true )），active 標它在不在模組清單。
	 * 模組依註冊順序；每個模組先列類別前綴（宣告順序），再列樣式前綴。
	 *
	 * @return array<string, array{module: string, module_name: string, prefixes: string[], active: bool}> 代稱 => 保留前綴。
	 */
	public static function reserved_prefixes(): array {
		self::collect();
		$out = [];
		foreach ( self::$calls as $slug => $call ) {
			$slug = (string) $slug;
			if ( ! self::declares_styles( $call ) ) {
				continue;
			}
			$mod = self::module( $slug );
			if ( null === $mod ) {
				continue;
			}
			$prefixes = array_values(
				array_unique(
					array_merge(
						array_map( 'strval', array_keys( (array) ( $mod['class_prefixes'] ?? [] ) ) ),
						self::style_prefixes( array_map( 'strval', (array) ( $mod['prefixes'] ?? [] ) ) )
					)
				)
			);
			if ( [] === $prefixes ) {
				continue;
			}
			$out[ $slug ] = [
				'module'      => $slug,
				'module_name' => (string) $mod['name'],
				'prefixes'    => $prefixes,
				'active'      => self::is_active( $slug ),
			];
		}
		return $out;
	}

	/**
	 * 這筆註冊有沒有宣告樣式（0.3.0-beta.6）：class_prefixes 或 style_classes 是非空陣列（宣告了但全部拒收也算）。
	 *
	 * @param array<string, mixed> $call 收下的註冊。
	 */
	private static function declares_styles( array $call ): bool {
		foreach ( [ 'class_prefixes', 'style_classes' ] as $key ) {
			$value = $call['args'][ $key ] ?? null;
			if ( is_array( $value ) && [] !== $value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 模組宣告的類別名與修飾類別名 => 代稱（0.3.0-beta.4；GreenShift 驗證時當已知類別、class-upsert 撞名保護用）。
	 *
	 * @param bool $all 同 style_classes()。
	 * @return array<string, string>
	 */
	public static function style_class_names( bool $all = false ): array {
		$out = [];
		foreach ( self::style_classes( $all ) as $name => $decl ) {
			$out += [ (string) $name => (string) $decl['module'] ];
			foreach ( (array) $decl['modifiers'] as $modifier ) {
				$out += [ (string) $modifier => (string) $decl['module'] ];
			}
		}
		return $out;
	}

	/**
	 * 認領這個 ability 的模組（在模組清單裡、宣告通過核對的；沒有回空字串）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function module_of_ability( string $name ): string {
		if ( '' === $name || YSAbilityPolicy::is_own( $name ) ) {
			return '';
		}
		self::collect();
		foreach ( self::$calls as $slug => $call ) {
			$claims = $call['args']['abilities'] ?? null;
			if ( ! is_array( $claims ) || ! array_key_exists( $name, $claims ) || ! self::is_active( (string) $slug ) ) {
				continue;
			}
			$mod = self::module( (string) $slug );
			if ( isset( $mod['abilities'][ $name ] ) ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * 模組宣告的核准等級：always（永遠要核准）、approval（剛授權時預設要核准）、auto（不加嚴）、空字串（沒宣告）。
	 *
	 * sec030：只看「收下的註冊」，不看模組清單（黑名單排除、ys_mcp_modules 拿掉的模組，宣告的 always 照樣有效）。
	 * 認領核對通過的照宣告；核對沒過、但原始宣告是 always 或 approval 的照樣採用（只會更嚴；auto 要核對通過才算）。
	 * 多個註冊都講到同一個 ability 時取最嚴的。YS MCP 自己的工具不看註冊。
	 * 1.7.0：註冊沒有生效的模組照上一次成功的宣告；不知道宣告了什麼的，它自己的非唯讀工具當成 always（YSModuleMemory::tool_approval()）。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function ability_approval( string $name ): string {
		if ( '' === $name || YSAbilityPolicy::is_own( $name ) ) {
			return '';
		}
		self::collect();
		$rank = [
			''         => 0,
			'auto'     => 1,
			'approval' => 2,
			'always'   => 3,
		];
		$best = '';
		foreach ( self::$calls as $slug => $call ) {
			$claims = $call['args']['abilities'] ?? null;
			if ( ! is_array( $claims ) || ! array_key_exists( $name, $claims ) ) {
				continue;
			}
			$raw   = is_array( $claims[ $name ] ) ? ( $claims[ $name ]['approval'] ?? '' ) : '';
			$found = in_array( $raw, [ 'always', 'approval' ], true ) ? (string) $raw : '';
			$mod   = self::module( (string) $slug );
			$valid = (string) ( $mod['abilities'][ $name ]['approval'] ?? '' );
			if ( $rank[ $valid ] ?? 0 ) {
				$found = ( $rank[ $valid ] ?? 0 ) > ( $rank[ $found ] ?? 0 ) ? $valid : $found;
			}
			if ( ( $rank[ $found ] ?? 0 ) > ( $rank[ $best ] ?? 0 ) ) {
				$best = $found;
			}
		}
		$kept = 'always' === $best ? '' : YSModuleMemory::tool_approval( $name );
		return ( $rank[ $kept ] ?? 0 ) > ( $rank[ $best ] ?? 0 ) ? $kept : $best;
	}

	/**
	 * 模組宣告「永遠要核准」。
	 *
	 * @param string $name ability 名稱。
	 */
	public static function always_approval( string $name ): bool {
		return 'always' === self::ability_approval( $name );
	}

	/**
	 * 修改路徑在不在註冊的 schema 裡（每一段都要是 properties 列出的鍵；陣列要有 items）。
	 *
	 * @param array<string, mixed>   $schema schema（type=object）。
	 * @param array<int, int|string> $path   路徑。
	 */
	public static function path_allowed( array $schema, array $path ): bool {
		if ( [] === $path ) {
			return false;
		}
		$node = $schema;
		foreach ( $path as $segment ) {
			$type = $node['type'] ?? null;
			$type = is_array( $type ) ? $type : [ $type ];
			if ( in_array( 'object', $type, true ) ) {
				$props = $node['properties'] ?? null;
				$key   = is_int( $segment ) || is_string( $segment ) ? (string) $segment : null;
				if ( null === $key || ! is_array( $props ) || ! isset( $props[ $key ] ) || ! is_array( $props[ $key ] ) ) {
					return false;
				}
				$node = $props[ $key ];
			} elseif ( in_array( 'array', $type, true ) ) {
				if ( ! is_int( $segment ) && ! ( is_string( $segment ) && ctype_digit( $segment ) ) ) {
					return false;
				}
				$node = is_array( $node['items'] ?? null ) ? $node['items'] : null;
				if ( null === $node ) {
					return false;
				}
			} else {
				return false;
			}
		}
		return true;
	}

	/**
	 * 後台「模組註冊」分頁的資料（只放相對路徑，不放 callable）。
	 *
	 * @return array<string, mixed>
	 */
	public static function admin_data(): array {
		self::collect();
		// 類別前綴（0.3.0-beta.5）：這一頁是模組開發者改完 CSS 回來確認的地方，快取要比對檔案指紋（改過就重掃）。
		$verified = self::verify_class_prefixes( true );
		try {
			return self::admin_rows();
		} finally {
			self::verify_class_prefixes( $verified );
		}
	}

	/**
	 * admin_data() 的內容。
	 *
	 * @return array<string, mixed>
	 */
	private static function admin_rows(): array {
		$modules  = [];
		$reserved = self::reserved_prefixes(); // 0.3.0-beta.7：明細的「保留前綴」列。
		foreach ( array_keys( self::$calls ) as $slug ) {
			$mod = self::module( (string) $slug );
			if ( null === $mod ) {
				continue;
			}
			$models = [];
			foreach ( (array) $mod['content_models'] as $model => $decl ) {
				$models[ (string) $model ] = [
					'label'      => mb_substr( is_scalar( $decl['label'] ?? null ) ? (string) $decl['label'] : (string) $model, 0, 80 ),
					'meta_key'   => (string) ( $decl['meta_key'] ?? '' ),
					'post_types' => array_values( (array) ( $decl['post_types'] ?? [] ) ),
				];
			}
			$options = [];
			foreach ( (array) $mod['options'] as $name => $decl ) {
				$options[ (string) $name ] = [
					'writable'    => (bool) $decl['writable'],
					'keys'        => is_array( $decl['schema']['properties'] ?? null ) ? array_map( 'strval', array_keys( $decl['schema']['properties'] ) ) : [],
					'description' => (string) $decl['description'],
				];
			}
			$missing = array_fill_keys( array_map( 'strval', (array) ( $mod['style_css']['missing'] ?? [] ) ), true );
			$styles  = [];
			foreach ( (array) $mod['style_classes'] as $name => $decl ) {
				$styles[ (string) $name ] = [
					'group'       => (string) $decl['group'],
					'description' => (string) $decl['description'],
					'parent'      => (string) $decl['parent'],
					'modifiers'   => array_values( array_map( 'strval', (array) $decl['modifiers'] ) ),
					'css_missing' => isset( $missing[ (string) $name ] ),
				];
			}
			ksort( $styles, SORT_STRING );
			$modules[ (string) $slug ] = [
				'slug'           => (string) $slug,
				'name'           => (string) $mod['name'],
				'description'    => (string) $mod['description'],
				'kind'           => (string) $mod['kind'],
				'source'         => (string) $mod['source'],
				'contract'       => (int) $mod['contract'],
				'status'         => (string) $mod['status'],
				'product'        => (string) $mod['product'],
				'prefixes'       => array_values( (array) $mod['prefixes'] ),
				'post_types'     => array_values( (array) $mod['post_types'] ),
				'content_models' => $models,
				'options'        => $options,
				'tables'         => (array) $mod['tables'],
				'closed_tables'  => (array) $mod['closed_tables'],
				'abilities'      => (array) $mod['abilities'],
				'style_classes'  => $styles,
				'style_css'      => (array) $mod['style_css'],
				'class_prefixes' => (array) ( $mod['class_prefixes'] ?? [] ),
				'reserved'       => array_values( array_map( 'strval', (array) ( $reserved[ (string) $slug ]['prefixes'] ?? [] ) ) ),
				'docs'           => array_values( array_intersect( self::DOC_KEYS, array_keys( array_filter( (array) $mod['extra'], static fn( $v ) => '' !== $v && [] !== $v ) ) ) ),
				'rejected'       => array_values( (array) $mod['rejected'] ),
			];
		}
		return [
			'action'    => self::ACTION,
			'contract'  => self::CONTRACT,
			'collected' => self::$collected,
			'modules'   => $modules,
			'lost'      => YSModuleMemory::admin_rows(), // 1.7.0：註冊沒有生效的模組。
			'errors'    => self::$errors,
		];
	}

	/* ───────────── 第一關：收件 ───────────── */

	/**
	 * 收一筆註冊：身分、內建、重複、契約。
	 *
	 * @param string               $file 呼叫 module() 的檔案。
	 * @param int                  $line 行號。
	 * @param string               $slug 代稱。
	 * @param array<string, mixed> $args 宣告。
	 */
	private static function receive( string $file, int $line, string $slug, array $args ): bool {
		$given  = strtolower( trim( $slug ) );
		$owner  = YSModuleOwnership::owner_of_file( $file );
		$source = YSModuleOwnership::relative( $file ) . ( $line > 0 ? ':' . $line : '' );
		if ( null === $owner ) {
			self::error( self::safe_slug( $given ), 'owner_unknown', __( '呼叫位置不在外掛、mu-plugins 或目前佈景（子主題）裡，看不出是誰在註冊', 'ys-mcp' ), $source );
			return false;
		}
		$who = $owner['slug'];
		if ( self::is_builtin( $who ) ) {
			self::error( $who, 'builtin', __( 'YS CART、YS MENU、YS CACHE、YS MCP、Hub 等內建產品有自己的工具包，不走註冊點', 'ys-mcp' ), $source );
			return false;
		}
		if ( $given !== $who ) {
			self::error( $who, 'slug_mismatch', sprintf( /* translators: 1: 寫的代稱 2: 呼叫位置的代稱 */ __( '代稱「%1$s」不是呼叫位置的「%2$s」（只能註冊自己）', 'ys-mcp' ), self::safe_slug( $given ), $who ), $source );
			return false;
		}
		// 代稱撞名（sec030）：站上有同代稱但身分不同的外掛資料夾、單檔外掛、mu-plugin 或佈景 → 分不清是誰，整筆拒收。
		$others = array_values( array_diff( YSModuleOwnership::identities_of( $who ), [ $owner['id'] ] ) );
		if ( [] !== $others ) {
			self::error( $who, 'slug_collision', sprintf( /* translators: 1: 代稱 2: 身分清單 */ __( '代稱「%1$s」同時是 %2$s（站上有同名的外掛、mu-plugin 或佈景），分不清是誰在註冊；請改資料夾或檔名讓代稱不重複', 'ys-mcp' ), $who, implode( __( '、', 'ys-mcp' ), array_merge( [ $owner['id'] ], $others ) ) ), $source );
			return false;
		}
		if ( isset( self::$calls[ $who ] ) ) {
			self::error( $who, 'duplicate', __( '同一個模組註冊了兩次，只收第一次', 'ys-mcp' ), $source );
			return false;
		}
		$contract = $args['contract'] ?? null;
		if ( ! is_int( $contract ) ) {
			self::error( $who, 'contract_missing', sprintf( /* translators: %s: 契約版本 */ __( 'contract 要寫整數（目前支援 %s）', 'ys-mcp' ), self::CONTRACT ), $source );
			return false;
		}
		if ( $contract < 1 || $contract > self::CONTRACT ) {
			self::error( $who, 'contract_unsupported', sprintf( /* translators: 1: 寫的版本 2: 支援到的版本 */ __( '契約版本 %1$s 不支援（這版 YS MCP 支援到 %2$s）', 'ys-mcp' ), $contract, self::CONTRACT ), $source );
			return false;
		}
		foreach ( array_keys( $args ) as $key ) {
			if ( ! in_array( $key, self::KEYS, true ) ) {
				self::error( $who, 'unknown_key', sprintf( /* translators: %s: 鍵 */ __( '不認得的鍵「%s」（沒有採用）', 'ys-mcp' ), mb_substr( (string) $key, 0, 40 ) ), $source );
			}
		}
		[ $main, $head ]     = self::main_file( $owner, $file );
		self::note_cut( $who, $source, 'name', $args['name'] ?? '', 100 );
		self::$calls[ $who ] = [
			'slug'        => $who,
			'id'          => $owner['id'],
			'kind'        => $owner['kind'],
			'dir'         => $owner['dir'],
			'file'        => $main,
			'source'      => $source,
			'contract'    => $contract,
			'name'        => self::text( $args['name'] ?? '', 100 ) ?: ( '' !== $head['name'] ? $head['name'] : $who ),
			'text_domain' => $head['text_domain'],
			'version'     => $head['version'],
			'args'        => $args,
		];
		self::$validated = []; // 新的註冊會影響前綴衝突的判斷。
		return true;
	}

	/**
	 * 模組主檔與標頭：外掛資料夾找啟用中的主檔（找不到用呼叫檔）；單檔外掛、mu-plugin 用呼叫檔；佈景用 style.css。
	 *
	 * @param array{slug: string, kind: string, dir: string} $owner 擁有者。
	 * @param string                                         $file  呼叫檔。
	 * @return array{0: string, 1: array{name: string, text_domain: string, version: string}}
	 */
	private static function main_file( array $owner, string $file ): array {
		$main = $file;
		if ( 'plugin' === $owner['kind'] && '' !== $owner['dir'] ) {
			$active = (array) get_option( 'active_plugins', [] );
			if ( is_multisite() ) {
				$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
			}
			foreach ( $active as $basename ) {
				$basename = (string) $basename;
				if ( 0 === strpos( strtolower( $basename ), $owner['slug'] . '/' ) && false === strpos( $basename, '..' ) && is_file( WP_PLUGIN_DIR . '/' . $basename ) ) {
					$main = WP_PLUGIN_DIR . '/' . $basename;
					break;
				}
			}
		} elseif ( 'theme' === $owner['kind'] ) {
			$main = $owner['dir'] . '/style.css';
		}
		$head = [
			'name'        => '',
			'text_domain' => '',
			'version'     => '',
		];
		if ( is_file( $main ) && is_readable( $main ) ) {
			$data = get_file_data(
				$main,
				[
					'name'        => 'theme' === $owner['kind'] ? 'Theme Name' : 'Plugin Name',
					'text_domain' => 'Text Domain',
					'version'     => 'Version',
				]
			);
			foreach ( $head as $key => $unused ) {
				$head[ $key ] = mb_substr( trim( wp_strip_all_tags( (string) ( $data[ $key ] ?? '' ) ) ), 0, 100 );
			}
		}
		return [ $main, $head ];
	}

	/* ───────────── 第二關：逐項核對 ───────────── */

	/**
	 * 驗證一筆註冊。
	 *
	 * @param array<string, mixed> $call 收下的註冊。
	 * @return array<string, mixed>
	 */
	private static function validate( array $call ): array {
		$slug     = (string) $call['slug'];
		$args     = (array) $call['args'];
		$rejected = [];
		$reject   = static function ( string $section, string $item, string $reason ) use ( &$rejected ): void {
			if ( count( $rejected ) < 300 ) {
				$rejected[] = [
					'section' => $section,
					'item'    => mb_substr( $item, 0, 120 ),
					'reason'  => $reason,
				];
			}
		};
		$id      = (string) $call['id'];
		$product = YSModuleOptionGuard::is_product_module( $slug ) ? self::product_code( $slug ) : '';
		$foreign = self::foreign_tokens( $call );
		$prefix  = self::prefixes( $call, $foreign, $reject );
		$own     = static fn( string $name ): string => self::ownership( $name, $prefix, $foreign );
		// 文字超過上限：照樣截斷，另外在「註冊問題」記一筆提醒（0.3.0-beta.2，不算錯誤）。
		$source = (string) $call['source'];
		$cut    = static function ( string $field, $value, int $max ) use ( $slug, $source ): void {
			self::note_cut( $slug, $source, $field, $value, $max );
		};

		$cut( 'description', $args['description'] ?? '', 500 );
		$result = self::pending( $call );
		$result['status']         = self::is_active( $slug ) ? 'active' : 'inactive';
		$result['product']        = $product;
		$result['description']    = self::text( $args['description'] ?? '', 500 );
		$result['prefixes']       = $prefix;
		$result['post_types']     = self::check_post_types( $id, $args['post_types'] ?? [], $reject );
		$result['content_models'] = self::check_models( $slug, $id, (string) $call['name'], $args['content_models'] ?? [], $own, $reject, $cut );
		$result['options']        = self::check_options( $args['options'] ?? [], $product, $own, $reject, $cut );
		$result['closed_tables']  = self::check_closed_tables( $args['closed_tables'] ?? [], self::own_prefixes( $call ), $reject );
		$tables                   = $args['tables'] ?? [];
		foreach ( is_array( $tables ) ? array_keys( $tables ) : [] as $name ) {
			$hit = array_intersect( self::table_names( (string) $name ), $result['closed_tables'] );
			if ( [] !== $hit ) {
				unset( $tables[ $name ] );
				$reject( 'tables', (string) reset( $hit ), __( '也列在 closed_tables（永不開放的表），以不開放為準', 'ys-mcp' ) );
			}
		}
		$result['tables']         = self::check_tables( $tables, $product, $own, $reject, $cut );
		$result['abilities']      = self::check_abilities( $id, $args['abilities'] ?? [], $own, $reject );
		if ( array_key_exists( 'class_prefixes', $args ) ) {
			$result['class_prefixes'] = self::check_class_prefixes( $call, self::style_prefixes( $prefix ), $args['class_prefixes'], $reject );
		}
		if ( array_key_exists( 'style_classes', $args ) ) {
			$result['style_classes'] = self::check_style_classes( self::style_prefixes( $prefix ), $args['style_classes'], $own, self::style_names_before( $slug ), $reject, $cut, array_keys( $result['class_prefixes'] ) );
			$result['style_css']     = self::style_css( $call, $result['style_classes'] );
		}
		if ( array_key_exists( 'fields', $args ) ) {
			$result['fields'] = \YangSheep\MCP\Fields\YSModuleFieldDecl::check( $slug, $id, $args['fields'], self::other_fields( $slug ), $reject );
		}
		$result['extra']          = self::check_docs( $args, $reject, $slug, $source );
		$result['rejected']       = $rejected;
		return $result;
	}

	/**
	 * 其他模組的原始 fields 宣告（1.4.0；同一個 meta 鍵兩個模組宣告時兩邊都拒收）。
	 *
	 * @param string $slug 自己的代稱。
	 * @return array<string, mixed> 代稱 => 原始宣告。
	 */
	private static function other_fields( string $slug ): array {
		$out = [];
		foreach ( self::$calls as $other => $call ) {
			if ( (string) $other !== $slug && is_array( $call['args']['fields'] ?? null ) ) {
				$out[ (string) $other ] = $call['args']['fields'];
			}
		}
		return $out;
	}

	/**
	 * 還沒驗證（或驗證失敗）時的最嚴結果：什麼都沒有。
	 *
	 * @param array<string, mixed> $call 收下的註冊。
	 * @return array<string, mixed>
	 */
	private static function pending( array $call ): array {
		return [
			'slug'           => (string) $call['slug'],
			'name'           => (string) $call['name'],
			'description'    => '',
			'kind'           => (string) $call['kind'],
			'source'         => (string) $call['source'],
			'contract'       => (int) $call['contract'],
			'status'         => 'pending',
			'product'        => '',
			'prefixes'       => [],
			'post_types'     => [],
			'content_models' => [],
			'options'        => [],
			'tables'         => [],
			'closed_tables'  => self::raw_closed_tables( $call['args']['closed_tables'] ?? [] ), // 1.7.0：核對不了也先當成不開放。
			'abilities'      => [],
			'class_prefixes' => [],
			'style_classes'  => [],
			'style_css'      => [
				'checked' => false,
				'missing' => [],
				'files'   => 0,
				'partial' => false,
			],
			'fields'         => [],
			'extra'          => [],
			'rejected'       => [],
		];
	}

	/**
	 * 產品型的原因代碼（YSModuleDetector::PRODUCT_CODES 之一）。
	 *
	 * @param string $slug 代稱。
	 */
	private static function product_code( string $slug ): string {
		$info = YSModuleDetector::candidates()[ $slug ] ?? null;
		$code = is_array( $info ) ? (string) ( $info['product'] ?? '' ) : '';
		return '' !== $code ? $code : 'product';
	}

	/**
	 * 別人的識別字（識別字 => 歸屬說明）：產品型外掛（含停用）、已安裝外掛的代稱與 Text Domain、已安裝外掛與 mu-plugin
	 * 主檔定義的常數前綴與類別前綴（sec030，YSModuleInstalledTokens）、常見第三方前綴（YSModuleCoreNames::THIRD_PARTY）、
	 * 目前佈景、偵測到的其他模組、其他註冊（代稱與宣告的前綴，不管有沒有通過核對：兩邊宣告同一個前綴就兩邊都拒收）。
	 * 跳過自己一律比完整身分（sec030；同代稱的別人不跳過）。
	 * 停用中的同一外掛副本（last030，inactive_copy()：主檔識別字與 Text Domain 跟自己完全相同，例 ys-product-builder-old）：
	 * 它的主檔識別字與 Text Domain 不算別人的（資料夾代稱照算），記一筆提醒 inactive_copy。
	 *
	 * @param array<string, mixed> $call 收下的註冊（slug、id、text_domain、source）。
	 * @return array<string, string>
	 */
	private static function foreign_tokens( array $call ): array {
		$slug = (string) $call['slug'];
		$id   = (string) $call['id'];
		$out  = [];
		$add  = static function ( string $raw, string $label, int $min = 3 ) use ( &$out ): void {
			$token = YSModuleSource::normalize( $raw );
			if ( strlen( $token ) >= $min && ! isset( $out[ $token ] ) ) {
				$out[ $token ] = $label;
			}
		};
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins   = (array) get_plugins();
		$installed = YSModuleInstalledTokens::all();
		$copies    = self::inactive_copies( $call, $plugins, $installed );
		// 產品型外掛的識別字以外掛資料夾代稱為鍵：自己是同代稱、同身分的外掛才跳過。
		$own_ids = [];
		foreach ( array_keys( $plugins ) as $basename ) {
			$parts = explode( '/', (string) $basename );
			$name  = strtolower( 1 === count( $parts ) ? (string) preg_replace( '/\.php$/', '', $parts[0] ) : $parts[0] );
			if ( YSModuleOwnership::identity( 'plugin', $name, 1 === count( $parts ) ? '' : $parts[0] ) === $id ) {
				$own_ids[ $name ] = true;
			}
		}
		foreach ( YSModuleOptionGuard::product_tokens_by_plugin() as $plugin => $tokens ) {
			if ( isset( $own_ids[ (string) $plugin ] ) ) {
				continue;
			}
			foreach ( $tokens as $token ) {
				$add( (string) $token, sprintf( /* translators: %s: 外掛代稱 */ __( '%s（產品型外掛）', 'ys-mcp' ), $plugin ) );
			}
		}
		foreach ( $plugins as $basename => $data ) {
			$parts  = explode( '/', (string) $basename );
			$plugin = strtolower( 1 === count( $parts ) ? (string) preg_replace( '/\.php$/', '', $parts[0] ) : $parts[0] );
			$pid    = YSModuleOwnership::identity( 'plugin', $plugin, 1 === count( $parts ) ? '' : $parts[0] );
			if ( $pid === $id ) {
				continue;
			}
			$add( $plugin, $plugin );
			if ( ! isset( $copies[ $pid ] ) ) {
				$add( (string) ( is_array( $data ) ? ( $data['TextDomain'] ?? '' ) : '' ), $plugin );
			}
		}
		foreach ( $installed as $other_id => $row ) {
			if ( (string) $other_id === $id || isset( $copies[ (string) $other_id ] ) ) {
				continue;
			}
			foreach ( (array) ( $row['tokens'] ?? [] ) as $token ) {
				$add( (string) $token, sprintf( /* translators: %s: 外掛 */ __( '%s（主檔的識別字）', 'ys-mcp' ), (string) ( $row['label'] ?? $other_id ) ) );
			}
		}
		foreach ( YSModuleCoreNames::THIRD_PARTY as $token ) {
			$add( $token, __( '常見第三方外掛', 'ys-mcp' ), 2 );
		}
		foreach ( array_unique( [ (string) get_stylesheet(), (string) get_template() ] ) as $theme ) {
			if ( '' !== $theme && YSModuleOwnership::identity( 'theme', 'theme-' . $theme, '' ) !== $id ) {
				$add( $theme, sprintf( /* translators: %s: 佈景代稱 */ __( '佈景 %s', 'ys-mcp' ), $theme ) );
			}
		}
		foreach ( YSModuleDetector::modules() as $other => $info ) {
			$other = (string) $other;
			if ( is_array( $info ) && YSModuleDetector::identity_of( $info, $other ) === $id ) {
				continue;
			}
			$add( 0 === strpos( $other, 'theme-' ) ? substr( $other, 6 ) : $other, $other );
			foreach ( YSModuleRegistry::tokens_of( $other ) as $token ) {
				$add( (string) $token, $other );
			}
		}
		foreach ( self::$calls as $other => $call ) {
			if ( $other === $slug ) {
				continue;
			}
			$add( 0 === strpos( (string) $other, 'theme-' ) ? substr( (string) $other, 6 ) : (string) $other, sprintf( /* translators: %s: 模組代稱 */ __( '%s（註冊）', 'ys-mcp' ), $other ) );
			foreach ( is_array( $call['args']['prefixes'] ?? null ) ? $call['args']['prefixes'] : [] as $raw ) {
				if ( is_string( $raw ) ) {
					$add( $raw, sprintf( /* translators: %s: 模組代稱 */ __( '%s（註冊）', 'ys-mcp' ), $other ) );
				}
			}
		}
		return $out;
	}

	/**
	 * 停用中的同一外掛副本（last030）：外掛清單裡跟自己不同身分、停用中、主檔識別字與 Text Domain 跟自己完全相同的外掛。
	 * 找到的記一筆提醒 inactive_copy（同一請求不重複記）。自己不是外掛（mu-plugin、佈景）或自己的主檔沒有識別字時不找。
	 *
	 * @param array<string, mixed>                                              $call      收下的註冊。
	 * @param array<string, mixed>                                              $plugins   get_plugins()。
	 * @param array<string, array{slug: string, label: string, tokens: string[]}> $installed YSModuleInstalledTokens::all()。
	 * @return array<string, true> 副本的身分 id。
	 */
	private static function inactive_copies( array $call, array $plugins, array $installed ): array {
		$id = (string) $call['id'];
		if ( 'plugin' !== (string) $call['kind'] || ! isset( $installed[ $id ] ) ) {
			return [];
		}
		$own = [
			'tokens'      => (array) ( $installed[ $id ]['tokens'] ?? [] ),
			'text_domain' => (string) $call['text_domain'],
		];
		$out = [];
		foreach ( $plugins as $basename => $data ) {
			$parts = explode( '/', (string) $basename );
			$name  = strtolower( 1 === count( $parts ) ? (string) preg_replace( '/\.php$/i', '', $parts[0] ) : $parts[0] );
			$pid   = YSModuleOwnership::identity( 'plugin', $name, 1 === count( $parts ) ? '' : $parts[0] );
			if ( $pid === $id || isset( $out[ $pid ] ) || ! isset( $installed[ $pid ] ) ) {
				continue;
			}
			$other = [
				'tokens'      => (array) ( $installed[ $pid ]['tokens'] ?? [] ),
				'text_domain' => (string) ( is_array( $data ) ? ( $data['TextDomain'] ?? '' ) : '' ),
				'active'      => is_plugin_active( (string) $basename ) || ( is_multisite() && is_plugin_active_for_network( (string) $basename ) ),
			];
			if ( self::inactive_copy( $own, $other ) ) {
				$out[ $pid ] = true;
				self::error(
					(string) $call['slug'],
					'inactive_copy',
					sprintf( /* translators: %s: 外掛代稱 */ __( '停用中的外掛 %s 跟這個模組的主檔識別字與 Text Domain 完全相同（看起來是舊版或備份的副本），它的識別字沒有當成別人的；不用了請刪掉，啟用它之前也要先停用其中一個', 'ys-mcp' ), $name ),
					(string) $call['source'],
					true
				);
			}
		}
		return $out;
	}

	/**
	 * 是不是停用中的同一外掛副本（純函式，方便測試；last030）：停用中、主檔識別字非空而且跟自己完全相同（不管順序）、
	 * Text Domain 相同（不分大小寫，兩邊都空也算相同）。
	 *
	 * @param array{tokens: string[], text_domain: string}               $own   自己。
	 * @param array{tokens: string[], text_domain: string, active: bool} $other 另一個已安裝外掛。
	 */
	public static function inactive_copy( array $own, array $other ): bool {
		if ( ! empty( $other['active'] ) ) {
			return false;
		}
		$mine   = array_values( array_unique( array_map( 'strval', (array) ( $own['tokens'] ?? [] ) ) ) );
		$theirs = array_values( array_unique( array_map( 'strval', (array) ( $other['tokens'] ?? [] ) ) ) );
		sort( $mine );
		sort( $theirs );
		return [] !== $mine && $mine === $theirs
			&& strtolower( trim( (string) ( $own['text_domain'] ?? '' ) ) ) === strtolower( trim( (string) ( $other['text_domain'] ?? '' ) ) );
	}

	/**
	 * 前綴：身分前綴（代稱、Text Domain）加宣告的，逐一核對。
	 *
	 * @param array<string, mixed>  $call    收下的註冊。
	 * @param array<string, string> $foreign 別人的識別字。
	 * @param callable              $reject  記拒收。
	 * @return string[]
	 */
	private static function prefixes( array $call, array $foreign, callable $reject ): array {
		$slug  = (string) $call['slug'];
		$cands = [];
		foreach ( [ 0 === strpos( $slug, 'theme-' ) ? substr( $slug, 6 ) : $slug, (string) $call['text_domain'] ] as $identity ) {
			if ( '' !== $identity ) {
				$cands[] = [ $identity, true ];
			}
		}
		$declared = $call['args']['prefixes'] ?? [];
		if ( ! is_array( $declared ) ) {
			$reject( 'prefixes', '*', __( '要是字串陣列，沒有採用', 'ys-mcp' ) );
			$declared = [];
		}
		$count = 0;
		foreach ( $declared as $raw ) {
			if ( ! is_string( $raw ) ) {
				$reject( 'prefixes', is_scalar( $raw ) ? (string) $raw : gettype( $raw ), __( '要是字串', 'ys-mcp' ) );
				continue;
			}
			if ( ++$count > self::LIMITS['prefixes'] ) {
				$reject( 'prefixes', $raw, sprintf( /* translators: %s: 上限幾個 */ __( '超過 %s 個，沒有採用', 'ys-mcp' ), self::LIMITS['prefixes'] ) );
				continue;
			}
			$cands[] = [ $raw, false ];
		}
		$out   = [];
		$seen  = [];
		$mine  = null;
		foreach ( $cands as [ $raw, $identity ] ) {
			$token = YSModuleSource::normalize( (string) $raw );
			$item  = '' !== $token ? $token : (string) $raw;
			// 收下或拒收過的同一個前綴不再核一次（tail030）：代稱與 Text Domain 正規化後相同、又被拒收時只記一筆。
			$key = '' !== $token ? $token : "\0" . $item;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$why = self::prefix_problem( $token, $foreign );
			if ( '' !== $why ) {
				$reject( 'prefixes', $item, sprintf( $identity ? /* translators: %s: 原因 */ __( '身分前綴%s', 'ys-mcp' ) : /* translators: %s: 原因 */ __( '前綴%s', 'ys-mcp' ), $why ) );
				continue;
			}
			// 宣告的前綴（不是代稱、Text Domain）要是模組原始碼自己定義的識別字（sec030）：define 的常數、類別、函式名稱
			// 的前 1～4 段（YS_PB_VERSION → ys_pb）。不然任何模組都能宣告別人或核心的前綴（wpseo、nav_menu…）。
			if ( ! $identity ) {
				if ( null === $mine ) {
					$mine = array_fill_keys( YSModuleRegistry::identifiers_of( (string) $call['slug'], (string) $call['dir'], (string) $call['file'] ), true );
				}
				if ( ! isset( $mine[ $token ] ) ) {
					$reject( 'prefixes', $item, sprintf( /* translators: %s: 段數 */ __( '前綴不是這個模組原始碼自己定義的識別字（define 的常數、類別、函式名稱，取前 1～%s 段；例：YS_PB_VERSION → ys_pb）', 'ys-mcp' ), YSModuleSource::IDENTIFIER_SEGMENTS ) );
					continue;
				}
			}
			$out[ $token ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * 一個前綴有什麼問題（空字串＝可以用）。
	 *
	 * @param string                $token   正規化過的前綴。
	 * @param array<string, string> $foreign 別人的識別字。
	 */
	private static function prefix_problem( string $token, array $foreign ): string {
		if ( strlen( $token ) < self::MIN_PREFIX || strlen( $token ) > 64 || ! preg_match( '/^[a-z][a-z0-9_]*$/', $token ) ) {
			return sprintf( /* translators: %s: 最少幾個字 */ __( '要 %s～64 字、小寫英數與底線、字母開頭', 'ys-mcp' ), self::MIN_PREFIX );
		}
		if ( YSModuleSource::is_stop( $token ) || 'yangsheep' === $token ) {
			return __( '太廣（通用字或別的產品的名稱）', 'ys-mcp' );
		}
		if ( YSOptionGuard::is_write_blocked( $token . '_x', true ) ) {
			return __( '在 YS MCP 保護清單裡（核心、金流物流、YS MCP／Hub／YS CART／YS MENU…），註冊也解不開', 'ys-mcp' );
		}
		$core = YSModuleCoreNames::prefix_problem( $token );
		if ( '' !== $core ) {
			return sprintf( /* translators: %s: 原因 */ __( '%s，註冊也解不開', 'ys-mcp' ), $core );
		}
		foreach ( $foreign as $other => $label ) {
			$other = (string) $other;
			if ( $token === $other || 0 === strpos( $token, $other . '_' ) ) {
				return sprintf( /* translators: 1: 外掛或模組 2: 識別字 */ __( '跟「%1$s」的識別字 %2$s 重疊', 'ys-mcp' ), $label, $other );
			}
		}
		return '';
	}

	/**
	 * 名稱是不是自己的（空字串＝是）：要符合自己的前綴，而且別人的識別字沒有更長（更具體）的符合。
	 *
	 * @param string                $name     名稱（小寫；meta 去掉開頭底線；ability 用命名空間）。
	 * @param string[]              $prefixes 自己的前綴。
	 * @param array<string, string> $foreign  別人的識別字。
	 */
	private static function ownership( string $name, array $prefixes, array $foreign ): string {
		$name = strtolower( $name );
		$own  = YSModuleSource::owns_name( $name, $prefixes );
		if ( 0 === $own ) {
			return [] === $prefixes ? __( '這個模組沒有可用的前綴（見 prefixes 的拒收原因）', 'ys-mcp' ) : sprintf( /* translators: %s: 前綴清單 */ __( '不是這個模組的前綴（%s）開頭', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_map( static fn( $p ) => $p . '_', $prefixes ) ) );
		}
		$best = 0;
		$who  = '';
		foreach ( $foreign as $token => $label ) {
			$len = YSModuleSource::owns_name( $name, [ (string) $token ] );
			if ( $len > $best ) {
				$best = $len;
				$who  = $label;
			}
		}
		return $best >= $own ? sprintf( /* translators: %s: 外掛或模組 */ __( '名稱也符合「%s」的識別字，歸屬不明確', 'ys-mcp' ), $who ) : '';
	}

	/**
	 * 文章類型：要是自己註冊的（比完整身分，sec030）、不公開、不是交易類型。
	 *
	 * @param string   $id     自己的完整身分。
	 * @param mixed    $raw    宣告。
	 * @param callable $reject 記拒收。
	 * @return string[]
	 */
	private static function check_post_types( string $id, $raw, callable $reject ): array {
		if ( ! is_array( $raw ) ) {
			$reject( 'post_types', '*', __( '要是文章類型名稱的陣列，沒有採用', 'ys-mcp' ) );
			return [];
		}
		$out = [];
		foreach ( array_values( $raw ) as $i => $type ) {
			$item = is_scalar( $type ) ? (string) $type : gettype( $type );
			if ( ! is_string( $type ) || ! preg_match( '/^[a-z0-9_\-]{1,20}$/', $type ) ) {
				$reject( 'post_types', '' !== $item ? $item : '#' . $i, __( '要是文章類型名稱（小寫英數、底線、連字號，1～20 字）', 'ys-mcp' ) );
				continue;
			}
			if ( count( $out ) >= self::LIMITS['post_types'] ) {
				$reject( 'post_types', $type, sprintf( /* translators: %s: 上限幾個 */ __( '超過 %s 個，沒有採用', 'ys-mcp' ), self::LIMITS['post_types'] ) );
				continue;
			}
			$object = get_post_type_object( $type );
			if ( ! $object instanceof \WP_Post_Type ) {
				$reject( 'post_types', $type, __( '沒有註冊這個文章類型', 'ys-mcp' ) );
				continue;
			}
			if ( YSPostTools::is_transaction_type( $type ) ) {
				$reject( 'post_types', $type, __( '交易類型（訂單、優惠券、訂閱或 YS CART），註冊也解不開', 'ys-mcp' ) );
				continue;
			}
			$owner = YSModuleOwnership::post_type_owner( $type );
			if ( null === $owner || $owner['id'] !== $id ) {
				$reject( 'post_types', $type, null === $owner ? __( '看不出是誰註冊的（要在 init 用 register_post_type 註冊）', 'ys-mcp' ) : sprintf( /* translators: %s: 外掛或佈景的識別 */ __( '是「%s」註冊的，不是這個模組的', 'ys-mcp' ), $owner['id'] ) );
				continue;
			}
			if ( $object->public || $object->publicly_queryable ) {
				$reject( 'post_types', $type, __( '公開的類型本來就開放給文章工具，不用宣告', 'ys-mcp' ) );
				continue;
			}
			$out[ $type ] = $type;
		}
		return array_values( $out );
	}

	/**
	 * 內容模型：meta_key 要用自己的前綴；文章類型要是自己註冊的或 post、page；同代稱先註冊的優先。
	 * 格式（format、keys、schema…）由 YSContentModels::normalize() 照舊清理。
	 *
	 * @param string   $slug   代稱。
	 * @param string   $id     自己的完整身分（文章類型歸屬比這個，sec030）。
	 * @param string   $name   模組名稱（當成模型的 source）。
	 * @param mixed    $raw    宣告。
	 * @param callable $own    名稱歸屬核對。
	 * @param callable $reject 記拒收。
	 * @param callable|null $cut 記文字截斷的提醒（欄位、值、上限）；不給＝只截斷不記。
	 * @return array<string, array<string, mixed>>
	 */
	private static function check_models( string $slug, string $id, string $name, $raw, callable $own, callable $reject, ?callable $cut = null ): array {
		$cut = $cut ?? static function (): void {};
		if ( ! is_array( $raw ) ) {
			$reject( 'content_models', '*', __( '要是陣列：模型代稱 => 宣告，沒有採用', 'ys-mcp' ) );
			return [];
		}
		$earlier = [];
		foreach ( self::$calls as $other => $call ) {
			if ( $other === $slug ) {
				break;
			}
			foreach ( array_keys( is_array( $call['args']['content_models'] ?? null ) ? $call['args']['content_models'] : [] ) as $model ) {
				$earlier[ (string) $model ] = (string) $other;
			}
		}
		$out = [];
		foreach ( $raw as $model => $decl ) {
			$model = (string) $model;
			if ( ! preg_match( '/^[a-z0-9][a-z0-9_\-]{0,39}$/', $model ) ) {
				$reject( 'content_models', $model, __( '模型代稱只收小寫英數、底線與連字號（1～40 字）', 'ys-mcp' ) );
				continue;
			}
			if ( ! is_array( $decl ) ) {
				$reject( 'content_models', $model, __( '宣告要是陣列', 'ys-mcp' ) );
				continue;
			}
			if ( count( $out ) >= self::LIMITS['content_models'] ) {
				$reject( 'content_models', $model, sprintf( /* translators: %s: 上限幾個 */ __( '超過 %s 個，沒有採用', 'ys-mcp' ), self::LIMITS['content_models'] ) );
				continue;
			}
			if ( isset( $earlier[ $model ] ) ) {
				$reject( 'content_models', $model, sprintf( /* translators: %s: 模組代稱 */ __( '模型代稱已經由「%s」註冊', 'ys-mcp' ), $earlier[ $model ] ) );
				continue;
			}
			$meta = is_string( $decl['meta_key'] ?? null ) ? trim( (string) $decl['meta_key'] ) : '';
			if ( '' === $meta ) {
				$reject( 'content_models', $model, __( '要寫 meta_key', 'ys-mcp' ) );
				continue;
			}
			$why = $own( ltrim( $meta, '_' ) );
			if ( '' !== $why ) {
				$reject( 'content_models', $model, sprintf( /* translators: 1: 鍵 2: 原因 */ __( 'meta_key「%1$s」%2$s', 'ys-mcp' ), mb_substr( $meta, 0, 80 ), $why ) );
				continue;
			}
			$types = [];
			foreach ( (array) ( $decl['post_types'] ?? [] ) as $type ) {
				if ( ! is_string( $type ) || '' === $type ) {
					$reject( 'content_models', $model . '.?', __( '文章類型要是字串', 'ys-mcp' ) );
					continue;
				}
				$owner = YSModuleOwnership::post_type_owner( $type );
				if ( in_array( $type, [ 'post', 'page' ], true ) || ( null !== $owner && $owner['id'] === $id ) ) {
					$types[ $type ] = $type;
				} else {
					$reject( 'content_models', $model . '.' . mb_substr( $type, 0, 40 ), null === $owner ? __( '只能用自己註冊的文章類型或 post、page（看不出這個類型是誰註冊的）', 'ys-mcp' ) : sprintf( /* translators: %s: 外掛或佈景的識別 */ __( '只能用自己註冊的文章類型或 post、page（這是「%s」的）', 'ys-mcp' ), $owner['id'] ) );
				}
			}
			if ( [] === $types ) {
				$reject( 'content_models', $model, __( '沒有可以用的文章類型', 'ys-mcp' ) );
				continue;
			}
			$decl['post_types'] = array_values( $types );
			$decl['source']     = $name;
			$decl['module']     = $slug;
			$out[ $model ]      = $decl;
			// YSContentModels 清理時會截斷的文字（上限同 YSContentModels::normalize()、types()）；callable 的 schema 要用到時才呼叫，這裡不看。
			$cut( 'content_models.' . $model . '.label', is_scalar( $decl['label'] ?? null ) ? (string) $decl['label'] : '', 80 );
			$cut( 'content_models.' . $model . '.description', is_scalar( $decl['description'] ?? null ) ? (string) $decl['description'] : '', 1000 );
			foreach ( (array) ( $decl['labels'] ?? [] ) as $type => $hint ) {
				$cut( 'content_models.' . $model . '.labels.' . $type, is_scalar( $hint ) ? (string) $hint : '', 1000 );
			}
			if ( is_array( $decl['schema'] ?? null ) ) {
				foreach ( $decl['schema'] as $type => $def ) {
					$cut( 'content_models.' . $model . '.schema.' . $type . '.label', is_array( $def ) && is_scalar( $def['label'] ?? null ) ? (string) $def['label'] : '', 80 );
					$cut( 'content_models.' . $model . '.schema.' . $type . '.description', is_array( $def ) && is_scalar( $def['description'] ?? null ) ? (string) $def['description'] : '', 500 );
				}
			}
		}
		return $out;
	}

	/**
	 * option：自己前綴、不在保護清單；可改的要附 type=object 的 schema；秘密名稱、產品型外掛降為唯讀。
	 *
	 * @param mixed    $raw     宣告。
	 * @param string   $product 產品型代碼（空＝不是）。
	 * @param callable $own     名稱歸屬核對。
	 * @param callable $reject  記拒收。
	 * @param callable|null $cut 記文字截斷的提醒；不給＝只截斷不記。
	 * @return array<string, array{writable: bool, schema: array<string, mixed>|null, description: string, reason: string}>
	 */
	private static function check_options( $raw, string $product, callable $own, callable $reject, ?callable $cut = null ): array {
		$cut = $cut ?? static function (): void {};
		if ( ! is_array( $raw ) ) {
			$reject( 'options', '*', __( '要是陣列：option 名稱 => 宣告（writable、schema、description），沒有採用', 'ys-mcp' ) );
			return [];
		}
		$out = [];
		foreach ( $raw as $name => $decl ) {
			$name = (string) $name;
			if ( ! preg_match( '/^[A-Za-z0-9_\-\.:]{1,191}$/', $name ) ) {
				$reject( 'options', $name, __( 'option 名稱格式不對', 'ys-mcp' ) );
				continue;
			}
			if ( ! is_array( $decl ) ) {
				$reject( 'options', $name, __( '宣告要是陣列（writable、schema、description）', 'ys-mcp' ) );
				continue;
			}
			if ( count( $out ) >= self::LIMITS['options'] ) {
				$reject( 'options', $name, sprintf( /* translators: %s: 上限幾個 */ __( '超過 %s 個，沒有採用', 'ys-mcp' ), self::LIMITS['options'] ) );
				continue;
			}
			$why = $own( $name );
			if ( '' !== $why ) {
				$reject( 'options', $name, $why );
				continue;
			}
			if ( YSOptionGuard::is_write_blocked( $name, true ) ) {
				$reject( 'options', $name, __( '在 YS MCP 保護清單裡（核心、金流物流、YS MCP／Hub／YS CART／YS MENU…），註冊也解不開', 'ys-mcp' ) );
				continue;
			}
			if ( YSModuleCoreNames::is_core_option( $name ) ) {
				$reject( 'options', $name, __( 'WordPress 核心的 option，註冊也解不開', 'ys-mcp' ) );
				continue;
			}
			$schema = null;
			if ( array_key_exists( 'schema', $decl ) ) {
				if ( is_array( $decl['schema'] ) && 'object' === ( $decl['schema']['type'] ?? null ) && is_array( $decl['schema']['properties'] ?? null ) && [] !== $decl['schema']['properties'] ) {
					$schema = $decl['schema'];
				} else {
					$reject( 'options', $name, __( 'schema 要是 type=object、properties 列出鍵的 JSON Schema（沒有採用）', 'ys-mcp' ) );
				}
			}
			$writable = true === ( $decl['writable'] ?? false );
			$reason   = '';
			if ( $writable && '' !== $product ) {
				$writable = false;
				$reason   = __( '產品型外掛的設定一律不能用 MCP 修改', 'ys-mcp' );
			} elseif ( $writable && ( YSSecretMasker::is_secret_option( $name ) || YSSecretMasker::is_secret_name( $name ) ) ) {
				$writable = false;
				$reason   = __( '名稱像密碼、金鑰或 token', 'ys-mcp' );
			} elseif ( $writable && null === $schema ) {
				$writable = false;
				$reason   = __( '可改的設定要附 schema（type=object，properties 列出可以改的鍵）', 'ys-mcp' );
			}
			if ( '' !== $reason ) {
				$reject( 'options', $name, sprintf( /* translators: %s: 原因 */ __( '%s，降為唯讀', 'ys-mcp' ), $reason ) );
			}
			$cut( 'options.' . $name . '.description', $decl['description'] ?? '', 500 );
			$out[ $name ] = [
				'writable'    => $writable,
				'schema'      => $schema,
				'description' => self::text( $decl['description'] ?? '', 500 ),
				'reason'      => $writable ? '' : ( '' !== $reason ? $reason : __( '模組宣告為唯讀', 'ys-mcp' ) ),
			];
		}
		return $out;
	}

	/**
	 * 資料表：自己前綴、存在、不是核心表或 YS MCP 的表；欄位白名單與個資欄位要是真的欄位。產品型外掛的表不開放。
	 *
	 * @param mixed    $raw     宣告。
	 * @param string   $product 產品型代碼。
	 * @param callable $own     名稱歸屬核對。
	 * @param callable $reject  記拒收。
	 * @param callable|null $cut 記文字截斷的提醒；不給＝只截斷不記。
	 * @return array<string, array{name: string, columns: string[]|null, pii: string[], description: string}>
	 */
	private static function check_tables( $raw, string $product, callable $own, callable $reject, ?callable $cut = null ): array {
		global $wpdb;
		$cut = $cut ?? static function (): void {};
		if ( ! is_array( $raw ) ) {
			$reject( 'tables', '*', __( '要是陣列：資料表名（不含資料表前綴）=> 宣告（columns、pii、description），沒有採用', 'ys-mcp' ) );
			return [];
		}
		$prefix = strtolower( $wpdb->prefix );
		$core   = array_map( 'strtolower', array_values( $wpdb->tables( 'all', false ) ) );
		$out    = [];
		foreach ( $raw as $name => $decl ) {
			$name = strtolower( (string) $name );
			$bare = '' !== $prefix && 0 === strpos( $name, $prefix ) && strlen( $name ) > strlen( $prefix ) ? substr( $name, strlen( $prefix ) ) : $name;
			if ( ! preg_match( '/^[a-z0-9_]{1,64}$/', $bare ) ) {
				$reject( 'tables', $name, __( '資料表名只收小寫英數與底線', 'ys-mcp' ) );
				continue;
			}
			if ( ! is_array( $decl ) ) {
				$reject( 'tables', $bare, __( '宣告要是陣列（columns、pii、description）', 'ys-mcp' ) );
				continue;
			}
			if ( '' !== $product ) {
				$reject( 'tables', $bare, __( '產品型外掛的資料表不開放查詢（跟設定、REST 寫入一致）', 'ys-mcp' ) );
				continue;
			}
			if ( count( $out ) >= self::LIMITS['tables'] ) {
				$reject( 'tables', $bare, sprintf( /* translators: %s: 上限幾個 */ __( '超過 %s 個，沒有採用', 'ys-mcp' ), self::LIMITS['tables'] ) );
				continue;
			}
			if ( in_array( $bare, $core, true ) || ( is_multisite() && preg_match( '/^\d+_/', $bare ) ) ) {
				$reject( 'tables', $bare, __( 'WordPress 核心資料表，註冊也解不開', 'ys-mcp' ) );
				continue;
			}
			if ( 0 === strpos( $bare, 'ys_mcp_' ) ) {
				$reject( 'tables', $bare, __( 'YS MCP 自己的資料表，註冊也解不開', 'ys-mcp' ) );
				continue;
			}
			$why = $own( $bare );
			if ( '' !== $why ) {
				$reject( 'tables', $bare, $why );
				continue;
			}
			$full = $wpdb->prefix . $bare;
			// lower_case_table_names=1＋前綴有大寫時 SHOW TABLES 回小寫：比對不分大小寫，鍵仍用前綴＋表名（tail030）。
			if ( ! YSModuleTableQuery::safe_identifier( $full ) || ! YSTableMaker::same_table_name( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $full ) ) ), $full ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$reject( 'tables', $bare, __( '資料表不存在', 'ys-mcp' ) );
				continue;
			}
			$actual = array_map( 'strval', (array) $wpdb->get_col( 'SHOW COLUMNS FROM `' . $full . '`' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- 表名已驗過格式而且存在。
			$columns = null;
			if ( array_key_exists( 'columns', $decl ) ) {
				$columns = [];
				foreach ( is_array( $decl['columns'] ) ? $decl['columns'] : [] as $column ) {
					if ( is_string( $column ) && in_array( $column, $actual, true ) ) {
						$columns[ $column ] = $column;
					} else {
						$reject( 'tables', $bare . '.' . ( is_scalar( $column ) ? mb_substr( (string) $column, 0, 64 ) : '?' ), __( '欄位不存在（白名單只收真的欄位）', 'ys-mcp' ) );
					}
				}
				// 照資料表的欄位順序。
				$columns = array_values( array_intersect( $actual, $columns ) );
				if ( [] === $columns ) {
					$reject( 'tables', $bare, __( '欄位白名單沒有任何存在的欄位，整張表不採用', 'ys-mcp' ) );
					continue;
				}
			}
			$visible = null === $columns ? $actual : $columns;
			$pii     = [];
			foreach ( is_array( $decl['pii'] ?? null ) ? $decl['pii'] : [] as $column ) {
				if ( is_string( $column ) && in_array( $column, $visible, true ) ) {
					$pii[ $column ] = $column;
				} else {
					$reject( 'tables', $bare . '.pii.' . ( is_scalar( $column ) ? mb_substr( (string) $column, 0, 64 ) : '?' ), __( '個資欄位要是看得到的欄位', 'ys-mcp' ) );
				}
			}
			$cut( 'tables.' . $bare . '.description', $decl['description'] ?? '', 500 );
			$out[ $full ] = [
				'name'        => $bare,
				'columns'     => $columns,
				'pii'         => array_values( $pii ),
				'description' => self::text( $decl['description'] ?? '', 500 ),
			];
		}
		return $out;
	}

	/**
	 * 自己的前綴，不看別人有沒有撞（1.7.0；永不開放的表與 YSModuleMemory 用）。別的外掛裝了又移除時不會變；只用來擋，不用來開放。
	 *
	 * @param array<string, mixed> $call 收下的註冊。
	 * @return string[]
	 */
	private static function own_prefixes( array $call ): array {
		return self::prefixes( $call, [], static function (): void {} );
	}

	/**
	 * 一個宣告的表名可能是哪一張（小寫）：照寫的，或去掉資料表前綴的。兩種都看：網站的資料表前綴剛好跟模組前綴開頭一樣時
	 * （例：前綴 ys_、表名 ys_bk_slots），直接去掉會變成別張表。
	 *
	 * @param string $name 宣告的名稱。
	 * @return string[]
	 */
	private static function table_names( string $name ): array {
		$name = strtolower( trim( $name ) );
		return array_values( array_unique( array_filter( [ $name, YSModuleMemory::bare( $name ) ], static fn( string $one ): bool => 1 === preg_match( '/^[a-z0-9_]{1,64}$/', $one ) ) ) );
	}

	/**
	 * 永不開放的表的宣告拆成名稱（1.7.0）：字串陣列，也收「名稱 => 說明」。
	 *
	 * @param mixed $raw 宣告。
	 * @return array<int, mixed>
	 */
	private static function closed_table_items( $raw ): array {
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $key => $value ) {
			$out[] = is_string( $key ) ? $key : $value;
		}
		return $out;
	}

	/**
	 * 還沒核對（或核對失敗）時的永不開放清單：格式對的全部算（只會更嚴，1.7.0）。
	 *
	 * @param mixed $raw 宣告。
	 * @return string[]
	 */
	private static function raw_closed_tables( $raw ): array {
		$out = [];
		foreach ( array_slice( self::closed_table_items( $raw ), 0, self::LIMITS['closed_tables'] ) as $name ) {
			$out = array_merge( $out, is_string( $name ) ? self::table_names( $name ) : [] );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * 永不開放的表（1.7.0）：要是自己的前綴。表還不存在、產品型模組、前綴跟別人撞到的都收：只會更嚴。
	 *
	 * @param mixed    $raw      宣告。
	 * @param string[] $prefixes own_prefixes() 的結果。
	 * @param callable $reject   記拒收。
	 * @return string[] 表名（小寫、不含資料表前綴）。
	 */
	private static function check_closed_tables( $raw, array $prefixes, callable $reject ): array {
		if ( ! is_array( $raw ) ) {
			$reject( 'closed_tables', '*', __( '要是資料表名的陣列，沒有採用', 'ys-mcp' ) );
			return [];
		}
		$out = [];
		foreach ( self::closed_table_items( $raw ) as $name ) {
			$names = is_string( $name ) ? self::table_names( $name ) : [];
			$mine  = array_filter( $names, static fn( string $one ): bool => YSModuleSource::owns_name( $one, $prefixes ) > 0 );
			if ( [] === $names ) {
				$reject( 'closed_tables', is_string( $name ) ? $name : gettype( $name ), __( '資料表名只收英數與底線', 'ys-mcp' ) );
			} elseif ( [] === $mine ) {
				$reject( 'closed_tables', $name, [] === $prefixes ? __( '這個模組沒有可用的前綴', 'ys-mcp' ) : sprintf( /* translators: %s: 前綴清單 */ __( '不是這個模組的前綴（%s）開頭；只能宣告自己的表', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), array_map( static fn( string $p ): string => $p . '_', $prefixes ) ) ) );
			} elseif ( count( $out ) >= self::LIMITS['closed_tables'] ) {
				$reject( 'closed_tables', $name, sprintf( /* translators: %s: 上限幾個 */ __( '超過 %s 個，沒有採用', 'ys-mcp' ), self::LIMITS['closed_tables'] ) );
			} else {
				$out[] = (string) reset( $mine );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * ability：自己的命名空間、已註冊、執行回呼在自己的資料夾（比完整身分，sec030）；核准只能加嚴（破壞性的不能宣告 auto）。
	 *
	 * @param string   $id     自己的完整身分。
	 * @param mixed    $raw    宣告。
	 * @param callable $own    名稱歸屬核對。
	 * @param callable $reject 記拒收。
	 * @return array<string, array{approval: string, risk: string}>
	 */
	private static function check_abilities( string $id, $raw, callable $own, callable $reject ): array {
		if ( ! is_array( $raw ) ) {
			$reject( 'abilities', '*', __( '要是陣列：ability 名稱 => 宣告（approval），沒有採用', 'ys-mcp' ) );
			return [];
		}
		$out = [];
		foreach ( $raw as $name => $decl ) {
			$name = (string) $name;
			if ( ! preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $name ) ) {
				$reject( 'abilities', $name, __( 'ability 名稱要是「命名空間/名稱」（小寫英數與連字號）', 'ys-mcp' ) );
				continue;
			}
			if ( YSAbilityPolicy::is_own( $name ) ) {
				$reject( 'abilities', $name, __( 'YS MCP 自己的工具，註冊也解不開', 'ys-mcp' ) );
				continue;
			}
			if ( ! is_array( $decl ) ) {
				$reject( 'abilities', $name, __( '宣告要是陣列（approval）', 'ys-mcp' ) );
				continue;
			}
			if ( count( $out ) >= self::LIMITS['abilities'] ) {
				$reject( 'abilities', $name, sprintf( /* translators: %s: 上限幾個 */ __( '超過 %s 個，沒有採用', 'ys-mcp' ), self::LIMITS['abilities'] ) );
				continue;
			}
			$why = $own( YSModuleSource::normalize( (string) strtok( $name, '/' ) ) );
			if ( '' !== $why ) {
				$reject( 'abilities', $name, sprintf( /* translators: %s: 原因 */ __( '命名空間%s', 'ys-mcp' ), $why ) );
				continue;
			}
			$ability = function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
			if ( ! $ability instanceof \WP_Ability ) {
				$reject( 'abilities', $name, __( '還沒有註冊（請在 wp_abilities_api_init 用 wp_register_ability 註冊）', 'ys-mcp' ) );
				continue;
			}
			$file  = self::callback_file( self::execute_callback( $ability ) );
			$owner = '' !== $file ? YSModuleOwnership::owner_of_file( $file ) : null;
			if ( null === $owner || $owner['id'] !== $id ) {
				$reject( 'abilities', $name, null !== $owner ? sprintf( /* translators: %s: 外掛或佈景的識別 */ __( '執行回呼不在這個模組的資料夾裡（在「%s」）', 'ys-mcp' ), $owner['id'] ) : __( '執行回呼不在這個模組的資料夾裡', 'ys-mcp' ) );
				continue;
			}
			$risk     = YSAbilityPolicy::risk( $ability );
			$approval = $decl['approval'] ?? '';
			if ( '' !== $approval && ! in_array( $approval, self::APPROVALS, true ) ) {
				$reject( 'abilities', $name, __( 'approval 只能是 always、approval 或 auto（沒有採用）', 'ys-mcp' ) );
				$approval = '';
			} elseif ( 'auto' === $approval && YSAbilityPolicy::RISK_DESTRUCTIVE === $risk ) {
				$reject( 'abilities', $name, __( '破壞性的工具不能宣告免核准（auto），照樣預設要核准', 'ys-mcp' ) );
				$approval = '';
			}
			$out[ $name ] = [
				'approval' => (string) $approval,
				'risk'     => $risk,
			];
		}
		return $out;
	}

	/**
	 * 樣式類別用的前綴（0.3.0-beta.4）：採用的前綴（身分前綴與通過核對的 prefixes）把底線換成連字號、後面接連字號
	 * （ys_acme → ys-acme-、acme → acme-）。
	 *
	 * @param string[] $prefixes 採用的前綴（正規化過）。
	 * @return string[]
	 */
	private static function style_prefixes( array $prefixes ): array {
		$out = [];
		foreach ( $prefixes as $prefix ) {
			$out[ str_replace( '_', '-', (string) $prefix ) . '-' ] = true;
		}
		return array_keys( $out );
	}

	/**
	 * 比這個模組先註冊的模組採用的樣式類別名與修飾類別名 => 代稱（同名時先註冊的優先）。
	 * 只算通過核對的（先註冊的模組驗證時只看更早的模組，不會互相遞迴）：別人宣告了不是它自己的名稱，拒收之後也佔不到這個名稱。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, string>
	 */
	private static function style_names_before( string $slug ): array {
		$out = [];
		foreach ( self::$calls as $other => $call ) {
			$other = (string) $other;
			if ( $other === $slug ) {
				break;
			}
			if ( ! is_array( $call['args']['style_classes'] ?? null ) ) {
				continue;
			}
			$mod = self::module( $other );
			foreach ( is_array( $mod ) ? (array) $mod['style_classes'] : [] as $name => $decl ) {
				$out += [ (string) $name => $other ];
				foreach ( (array) ( $decl['modifiers'] ?? [] ) as $modifier ) {
					$out += [ (string) $modifier => $other ];
				}
			}
		}
		return $out;
	}

	/**
	 * 一個樣式類別名（或修飾類別名、parent）有什麼問題（空字串＝可以用）：格式、保留的開頭、自己的前綴、別人的識別字沒有更具體的符合、
	 * 先註冊的模組沒有宣告過。
	 *
	 * 0.3.0-beta.5：也可以用採用的類別前綴（class_prefixes）開頭；這種名稱不再跑識別字歸屬核對（類別前綴已經核對過
	 * 站上別的外掛與佈景的 .css 沒有在用）。
	 *
	 * @param string                $name           類別名。
	 * @param string[]              $prefixes       樣式類別用的前綴（style_prefixes()）。
	 * @param callable              $own            名稱歸屬核對（ownership()，傳底線寫法）。
	 * @param array<string, string> $taken          先註冊的模組宣告過的類別名 => 代稱。
	 * @param string[]              $class_prefixes 採用的類別前綴（check_class_prefixes() 的鍵）。
	 */
	private static function style_name_problem( string $name, array $prefixes, callable $own, array $taken, array $class_prefixes = [] ): string {
		if ( ! preg_match( self::STYLE_CLASS_PATTERN, $name ) ) {
			return __( '格式不對（小寫英數、底線與連字號，字母開頭，1～81 字；BEM 的 -- 與 __ 可以用）', 'ys-mcp' );
		}
		foreach ( self::STYLE_RESERVED as $reserved ) {
			if ( 0 === strpos( $name, $reserved ) ) {
				return sprintf( /* translators: %s: 開頭 */ __( '用了保留的開頭「%s」（GreenShift、WordPress 或主題自己的類別），註冊也解不開', 'ys-mcp' ), $reserved );
			}
		}
		$starts = static function ( array $list ) use ( $name ): bool {
			foreach ( $list as $prefix ) {
				if ( 0 === strpos( $name, (string) $prefix ) && strlen( $name ) > strlen( (string) $prefix ) ) {
					return true;
				}
			}
			return false;
		};
		$by_class = $starts( $class_prefixes );
		if ( ! $by_class && ! $starts( $prefixes ) ) {
			$all = array_values( array_unique( array_merge( $prefixes, $class_prefixes ) ) );
			return [] === $all ? __( '這個模組沒有可用的前綴（見 prefixes 的拒收原因）', 'ys-mcp' ) : sprintf( /* translators: %s: 前綴清單 */ __( '不是這個模組的前綴（%s）開頭', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), $all ) );
		}
		if ( ! $by_class ) {
			$why = (string) $own( str_replace( '-', '_', $name ) );
			if ( '' !== $why ) {
				return $why;
			}
		}
		if ( isset( $taken[ $name ] ) ) {
			return sprintf( /* translators: %s: 模組代稱 */ __( '已經由「%s」宣告（先註冊的模組優先）', 'ys-mcp' ), $taken[ $name ] );
		}
		return '';
	}

	/**
	 * 樣式類別（0.3.0-beta.4）：類別名 => { description（必填）, group, parent, modifiers, example }。
	 * 類別名、modifiers、parent 都要用自己的前綴（底線換成連字號）或採用的類別前綴（0.3.0-beta.5）開頭、不能用保留的開頭、
	 * 不能是先註冊的模組宣告過的；最多 300 個類別、每個最多 20 個修飾類別。宣告錯的欄位只拒收那一欄（description 錯整個類別拒收）。
	 *
	 * @param string[]              $prefixes       樣式類別用的前綴。
	 * @param mixed                 $raw            宣告。
	 * @param callable              $own            名稱歸屬核對。
	 * @param array<string, string> $taken          先註冊的模組宣告過的類別名 => 代稱。
	 * @param callable              $reject         記拒收。
	 * @param callable|null         $cut            記文字截斷的提醒；不給＝只截斷不記。
	 * @param string[]              $class_prefixes 採用的類別前綴（0.3.0-beta.5；不給＝沒有）。
	 * @return array<string, array{description: string, group: string, parent: string, modifiers: string[], example: string}>
	 */
	private static function check_style_classes( array $prefixes, $raw, callable $own, array $taken, callable $reject, ?callable $cut = null, array $class_prefixes = [] ): array {
		$cut = $cut ?? static function (): void {};
		if ( ! is_array( $raw ) ) {
			$reject( 'style_classes', '*', __( '要是陣列：類別名 => 宣告（description 必填；group、parent、modifiers、example 選填），沒有採用', 'ys-mcp' ) );
			return [];
		}
		$out = [];
		foreach ( $raw as $name => $decl ) {
			$name = (string) $name;
			if ( ! preg_match( self::STYLE_CLASS_PATTERN, $name ) ) {
				$reject( 'style_classes', $name, __( '類別名格式不對（小寫英數、底線與連字號，字母開頭，1～81 字；BEM 的 -- 與 __ 可以用）', 'ys-mcp' ) );
				continue;
			}
			if ( ! is_array( $decl ) ) {
				$reject( 'style_classes', $name, __( '宣告要是陣列（description 必填；group、parent、modifiers、example 選填）', 'ys-mcp' ) );
				continue;
			}
			if ( count( $out ) >= self::LIMITS['style_classes'] ) {
				$reject( 'style_classes', $name, sprintf( /* translators: %s: 上限幾個 */ __( '超過 %s 個，沒有採用', 'ys-mcp' ), self::LIMITS['style_classes'] ) );
				continue;
			}
			$why = self::style_name_problem( $name, $prefixes, $own, $taken, $class_prefixes );
			if ( '' !== $why ) {
				$reject( 'style_classes', $name, $why );
				continue;
			}
			$description = self::text( $decl['description'] ?? '', self::STYLE_TEXT['description'] );
			if ( '' === $description ) {
				$reject( 'style_classes', $name, __( '要寫 description（純文字：這個類別是什麼、用在哪裡）', 'ys-mcp' ) );
				continue;
			}
			$cut( 'style_classes.' . $name . '.description', $decl['description'], self::STYLE_TEXT['description'] );
			$item = [
				'description' => $description,
				'group'       => '',
				'parent'      => '',
				'modifiers'   => [],
				'example'     => '',
			];
			foreach ( array_keys( $decl ) as $field ) {
				if ( ! in_array( $field, self::STYLE_FIELDS, true ) ) {
					$reject( 'style_classes', $name . '.' . mb_substr( (string) $field, 0, 40 ), sprintf( /* translators: %s: 欄位清單 */ __( '不認得的欄位（只收 %s；樣式寫在模組自己的 CSS），沒有採用', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), self::STYLE_FIELDS ) ) );
				}
			}
			$group = $decl['group'] ?? null;
			if ( null !== $group && '' !== $group ) {
				if ( is_string( $group ) ) {
					// 純文字的分組名（例 card、title、卡片、標題）：去掉 HTML、私用區字元與多餘空白，超過 40 字截斷並提醒。
					$group = trim( (string) preg_replace( '/\s+/u', ' ', YSComponentRegistry::strip_pua( wp_strip_all_tags( $group ) ) ) );
					$cut( 'style_classes.' . $name . '.group', $group, self::STYLE_TEXT['group'] );
					$item['group'] = self::text( $group, self::STYLE_TEXT['group'] );
				} else {
					$reject( 'style_classes', $name . '.group', sprintf( /* translators: %s: 字數 */ __( 'group 要是字串（純文字的分組名，例 card、title、卡片；最多 %s 字），這一欄沒有採用', 'ys-mcp' ), self::STYLE_TEXT['group'] ) );
				}
			}
			$parent = $decl['parent'] ?? null;
			if ( null !== $parent && '' !== $parent ) {
				$problem = ! is_string( $parent ) || $parent === $name ? '' : self::style_name_problem( $parent, $prefixes, $own, [], $class_prefixes );
				if ( ! is_string( $parent ) ) {
					$reject( 'style_classes', $name . '.parent', __( 'parent要是類別名字串，這一欄沒有採用', 'ys-mcp' ) );
				} elseif ( $parent === $name ) {
					$reject( 'style_classes', $name . '.parent', sprintf( /* translators: %s: 類別名 */ __( 'parent「%s」不能是自己，這一欄沒有採用', 'ys-mcp' ), mb_substr( $parent, 0, 80 ) ) );
				} elseif ( '' !== $problem ) {
					$reject( 'style_classes', $name . '.parent', sprintf( /* translators: 1: 類別名 2: 原因 */ __( 'parent「%1$s」%2$s，這一欄沒有採用', 'ys-mcp' ), mb_substr( $parent, 0, 80 ), $problem ) );
				} else {
					$item['parent'] = $parent;
				}
			}
			if ( array_key_exists( 'modifiers', $decl ) && null !== $decl['modifiers'] ) {
				if ( ! is_array( $decl['modifiers'] ) ) {
					$reject( 'style_classes', $name . '.modifiers', __( '要是修飾類別名的字串陣列，這一欄沒有採用', 'ys-mcp' ) );
				} else {
					foreach ( array_values( $decl['modifiers'] ) as $i => $modifier ) {
						if ( ! is_string( $modifier ) ) {
							$reject( 'style_classes', $name . '.modifiers.' . $i, __( '修飾類別要是字串', 'ys-mcp' ) );
							continue;
						}
						if ( $modifier === $name ) {
							$reject( 'style_classes', $name . '.modifiers.' . mb_substr( $modifier, 0, 80 ), __( '修飾類別跟類別本身同名', 'ys-mcp' ) );
							continue;
						}
						if ( in_array( $modifier, $item['modifiers'], true ) ) {
							continue; // 同一個列了兩次：只收一次。
						}
						if ( count( $item['modifiers'] ) >= self::LIMITS['style_modifiers'] ) {
							$reject( 'style_classes', $name . '.modifiers.' . mb_substr( $modifier, 0, 80 ), sprintf( /* translators: %s: 上限幾個 */ __( '每個類別最多 %s 個修飾類別，沒有採用', 'ys-mcp' ), self::LIMITS['style_modifiers'] ) );
							continue;
						}
						$problem = self::style_name_problem( $modifier, $prefixes, $own, $taken, $class_prefixes );
						if ( '' !== $problem ) {
							$reject( 'style_classes', $name . '.modifiers.' . mb_substr( $modifier, 0, 80 ), sprintf( /* translators: %s: 原因 */ __( '修飾類別%s', 'ys-mcp' ), $problem ) );
							continue;
						}
						$item['modifiers'][] = $modifier;
					}
				}
			}
			$example = $decl['example'] ?? null;
			if ( null !== $example && '' !== $example ) {
				if ( is_string( $example ) ) {
					$example = YSComponentRegistry::strip_pua( $example );
					$cut( 'style_classes.' . $name . '.example', $example, self::STYLE_TEXT['example'] );
					$item['example'] = self::text( $example, self::STYLE_TEXT['example'] );
				} else {
					$reject( 'style_classes', $name . '.example', __( '要是字串（一段區塊標記範例），這一欄沒有採用', 'ys-mcp' ) );
				}
			}
			$out[ $name ] = $item;
		}
		return $out;
	}

	/**
	 * 樣式類別的 .css 檢查（0.3.0-beta.4）：宣告的類別名與修飾類別名有沒有出現在模組資料夾裡任一個 .css 檔（.名稱 後面不接名稱字元）。
	 * 找不到的在「註冊問題」記一筆提醒 css_missing（不算錯誤、不拒收）。結果快取在 YSCacheStore 12 小時（鍵含模組身分、版本、
	 * 主檔修改時間與宣告的名稱），同一請求內也記住；不是每個請求都掃。單檔模組（沒有資料夾）不檢查。
	 *
	 * @param array<string, mixed>                $call    收下的註冊。
	 * @param array<string, array<string, mixed>> $classes 採用的樣式類別。
	 * @return array{checked: bool, missing: string[], files: int, partial: bool}
	 */
	private static function style_css( array $call, array $classes ): array {
		$none = [
			'checked' => false,
			'missing' => [],
			'files'   => 0,
			'partial' => false,
		];
		$dir = (string) $call['dir'];
		if ( [] === $classes || '' === $dir || ! is_dir( $dir ) ) {
			return $none;
		}
		$names = [];
		foreach ( $classes as $name => $decl ) {
			$names[ (string) $name ] = true;
			foreach ( (array) $decl['modifiers'] as $modifier ) {
				$names[ (string) $modifier ] = true;
			}
		}
		$names = array_keys( $names );
		sort( $names, SORT_STRING );
		$file  = (string) $call['file'];
		$mtime = is_file( $file ) ? (int) @filemtime( $file ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到當 0。
		$key   = self::STYLE_CSS_CACHE . substr( (string) preg_replace( '/[^a-z0-9_.\-]/', '', (string) $call['slug'] ), 0, 80 ) . ':'
			. md5( (string) $call['id'] . '|' . $dir . '|' . (string) $call['version'] . '|' . $mtime . '|' . implode( ',', $names ) );
		if ( isset( self::$style_css[ $key ] ) ) {
			$result = self::$style_css[ $key ];
		} else {
			$cached = YSCacheStore::get( $key );
			if ( is_array( $cached ) && is_array( $cached['missing'] ?? null ) && true === ( $cached['checked'] ?? null ) ) {
				$result = [
					'checked' => true,
					'missing' => array_values( array_map( 'strval', $cached['missing'] ) ),
					'files'   => (int) ( $cached['files'] ?? 0 ),
					'partial' => ! empty( $cached['partial'] ),
				];
			} else {
				$result = self::scan_style_css( $dir, $names );
				YSCacheStore::set( $key, $result, self::STYLE_CSS_TTL );
			}
			self::$style_css[ $key ] = $result;
		}
		if ( [] !== $result['missing'] ) {
			$list = array_slice( $result['missing'], 0, 20 );
			self::error(
				(string) $call['slug'],
				'css_missing',
				sprintf(
					$result['partial']
						? /* translators: 1: 個數 2: 類別名清單 3: 檔案數 */ __( 'style_classes 有 %1$s 個類別名在模組資料夾的 .css 檔裡找不到：%2$s（看了 %3$s 個 .css 檔；檔案太多或太大，沒有全部看完）。樣式寫在別的地方（PHP 輸出、主題、外部 CSS）可以不管；不然請確認類別名有沒有打錯。註冊照收。', 'ys-mcp' )
						: /* translators: 1: 個數 2: 類別名清單 3: 檔案數 */ __( 'style_classes 有 %1$s 個類別名在模組資料夾的 .css 檔裡找不到：%2$s（看了 %3$s 個 .css 檔）。樣式寫在別的地方（PHP 輸出、主題、外部 CSS）可以不管；不然請確認類別名有沒有打錯。註冊照收。', 'ys-mcp' ),
					count( $result['missing'] ),
					implode( __( '、', 'ys-mcp' ), $list ) . ( count( $result['missing'] ) > count( $list ) ? '…' : '' ),
					(int) $result['files']
				),
				(string) $call['source'],
				true
			);
		}
		return $result;
	}

	/**
	 * 掃模組資料夾的 .css 檔（略過 vendor、node_modules、tests、隱藏資料夾與符號連結；最多 200 檔、6 層、單檔 2 MB、合計 8 MB）。
	 *
	 * @param string   $dir   模組資料夾。
	 * @param string[] $names 要找的類別名。
	 * @return array{checked: bool, missing: string[], files: int, partial: bool}
	 */
	private static function scan_style_css( string $dir, array $names ): array {
		$files = array_values( array_filter( YSModuleSource::walk( $dir, self::STYLE_CSS_DEPTH, [] ), static fn( string $path ): bool => '.css' === strtolower( substr( $path, -4 ) ) ) );
		sort( $files, SORT_STRING );
		$partial = count( $files ) > self::STYLE_CSS_MAX_FILES;
		$found   = [];
		$total   = 0;
		$read    = 0;
		foreach ( array_slice( $files, 0, self::STYLE_CSS_MAX_FILES ) as $path ) {
			$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到當 0。
			if ( $size > self::STYLE_CSS_MAX_FILE || $total + $size > self::STYLE_CSS_MAX_TOTAL ) {
				$partial = true;
				continue;
			}
			$css = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 本機檔案；讀不到算沒看完。
			if ( ! is_string( $css ) ) {
				$partial = true;
				continue;
			}
			$total += strlen( $css );
			++$read;
			if ( preg_match_all( '/\.(-?[A-Za-z_][A-Za-z0-9_-]*)/', $css, $m ) ) {
				foreach ( $m[1] as $token ) {
					$found[ $token ] = true;
				}
			}
		}
		return [
			'checked' => true,
			'missing' => array_values( array_filter( $names, static fn( string $name ): bool => ! isset( $found[ $name ] ) ) ),
			'files'   => $read,
			'partial' => $partial,
		];
	}

	/* ───────────── 類別前綴（0.3.0-beta.5，class_prefixes） ───────────── */

	/**
	 * 一個類別前綴本身有什麼問題（空字串＝可以用；純函式，不看檔案與別的模組）：格式、保留開頭（STYLE_RESERVED）、
	 * 工具類與框架前綴（CLASS_PREFIX_UTILITY）、跟這個模組自己的樣式前綴相同。
	 *
	 * @param string   $value          宣告的類別前綴。
	 * @param string[] $style_prefixes 這個模組的樣式前綴（身分前綴與宣告的前綴推出來的，例 ys-acme-）。
	 */
	public static function class_prefix_problem( string $value, array $style_prefixes = [] ): string {
		if ( ! preg_match( self::CLASS_PREFIX_PATTERN, $value ) ) {
			return __( '格式不對（小寫英數、字母開頭、2～31 字，最後接一個連字號，中間不能再有連字號；例 acme-）', 'ys-mcp' );
		}
		foreach ( self::STYLE_RESERVED as $reserved ) {
			if ( 0 === strpos( $value, $reserved ) ) {
				return sprintf( /* translators: %s: 開頭 */ __( '用了保留的開頭「%s」（GreenShift、WordPress 或主題自己的類別），註冊也解不開', 'ys-mcp' ), $reserved );
			}
		}
		$token = substr( $value, 0, -1 );
		foreach ( self::CLASS_PREFIX_UTILITY as $label => $tokens ) {
			if ( in_array( $token, $tokens, true ) ) {
				// 英數開頭的說明前面空一格（照原文判斷）。
				return sprintf(
					preg_match( '/^[A-Za-z]/', (string) $label )
						? /* translators: 1: 前綴 2: 誰在用 3: 建議的前綴 */ __( '「%1$s」是 %2$s的前綴，站上的主題或外掛很可能也在用，分不出是不是模組的設計類別，註冊也解不開；請改用模組自己的前綴（身分前綴或 prefixes 推出來的，例 %3$s）', 'ys-mcp' )
						: /* translators: 1: 前綴 2: 誰在用 3: 建議的前綴 */ __( '「%1$s」是%2$s的前綴，站上的主題或外掛很可能也在用，分不出是不是模組的設計類別，註冊也解不開；請改用模組自己的前綴（身分前綴或 prefixes 推出來的，例 %3$s）', 'ys-mcp' ),
					$value,
					self::class_prefix_utility_labels()[ $label ],
					'ys' === $token ? 'ys-acme-' : 'ys-' . $token . '-'
				);
			}
		}
		if ( in_array( $value, $style_prefixes, true ) ) {
			return __( '已經是這個模組的樣式前綴（身分前綴或 prefixes 推出來的），不用另外宣告', 'ys-mcp' );
		}
		return '';
	}

	/**
	 * CLASS_PREFIX_UTILITY 的說明，照目前語言（1.8.0）：原文 => 顯示文字。
	 *
	 * @return array<string, string>
	 */
	private static function class_prefix_utility_labels(): array {
		return [
			'Bootstrap／Tailwind 的間距工具類（margin、padding、gap）' => __( 'Bootstrap／Tailwind 的間距工具類（margin、padding、gap）', 'ys-mcp' ),
			'Bootstrap／Tailwind 的版面工具類（格線、flex、定位、顯示）' => __( 'Bootstrap／Tailwind 的版面工具類（格線、flex、定位、顯示）', 'ys-mcp' ),
			'Bootstrap／Tailwind 的尺寸工具類' => __( 'Bootstrap／Tailwind 的尺寸工具類', 'ys-mcp' ),
			'Bootstrap／Tailwind 的文字工具類' => __( 'Bootstrap／Tailwind 的文字工具類', 'ys-mcp' ),
			'Bootstrap／Tailwind 的顏色、邊框、陰影與效果工具類' => __( 'Bootstrap／Tailwind 的顏色、邊框、陰影與效果工具類', 'ys-mcp' ),
			'Bootstrap 的元件類別' => __( 'Bootstrap 的元件類別', 'ys-mcp' ),
			'圖示字型（Font Awesome、Bootstrap Icons、Dashicons、Elementor…）' => __( '圖示字型（Font Awesome、Bootstrap Icons、Dashicons、Elementor…）', 'ys-mcp' ),
			'WordPress 核心與佈景慣用的類別' => __( 'WordPress 核心與佈景慣用的類別', 'ys-mcp' ),
			'GreenShift 全域類別（1.7.2 以前 AI 建的都用 ys-）' => __( 'GreenShift 全域類別（1.7.2 以前 AI 建的都用 ys-）', 'ys-mcp' ),
		];
	}

	/**
	 * 類別前綴（0.3.0-beta.5）：字串陣列（最多 5 個；重複只算一次），逐一核對，全部通過才採用：
	 * 1 本身（class_prefix_problem()）；
	 * 2 別的模組：先註冊的模組採用的類別前綴、其他註冊的樣式前綴（代稱、Text Domain 與宣告的 prefixes 推出來的；prefixes 是
	 *   0.3.0-beta.6 加的），兩邊互為開頭就算重疊；
	 * 3 模組自己資料夾的 .css 至少有一個用這個前綴的類別選擇器（.前綴xxx）；單檔模組沒有資料夾，不收；
	 * 4 站上其他啟用中的外掛、mu-plugins、目前佈景與父佈景的 .css 沒有用這個前綴的類別選擇器（撞到寫明是誰、哪個檔、哪個類別）。
	 * 3、4 的掃描結果快取在 YSCacheStore（class_prefix_scan()）。
	 *
	 * @param array<string, mixed> $call           收下的註冊。
	 * @param string[]             $style_prefixes 這個模組的樣式前綴（style_prefixes()）。
	 * @param mixed                $raw            宣告。
	 * @param callable             $reject         記拒收。
	 * @return array<string, array{classes: int, sample: string[], partial: bool}> 採用的類別前綴 => 自己 .css 裡用這個前綴的類別數、
	 *                                                                             前幾個例子、別人的 .css 有沒有沒看完的。
	 */
	private static function check_class_prefixes( array $call, array $style_prefixes, $raw, callable $reject ): array {
		if ( ! is_array( $raw ) ) {
			$reject( 'class_prefixes', '*', __( '要是字串陣列（例 [ \'acme-\' ]），沒有採用', 'ys-mcp' ) );
			return [];
		}
		$cands = [];
		$seen  = [];
		foreach ( array_values( $raw ) as $i => $value ) {
			if ( ! is_string( $value ) ) {
				$reject( 'class_prefixes', is_scalar( $value ) ? (string) $value : '#' . $i, __( '要是字串', 'ys-mcp' ) );
				continue;
			}
			if ( isset( $seen[ $value ] ) ) {
				continue; // 同一個列了兩次：只算一次。
			}
			$seen[ $value ] = true;
			if ( count( $seen ) > self::LIMITS['class_prefixes'] ) {
				$reject( 'class_prefixes', mb_substr( $value, 0, 80 ), sprintf( /* translators: %s: 上限幾個 */ __( '超過 %s 個，沒有採用', 'ys-mcp' ), self::LIMITS['class_prefixes'] ) );
				continue;
			}
			$why = self::class_prefix_problem( $value, $style_prefixes );
			if ( '' !== $why ) {
				$reject( 'class_prefixes', mb_substr( $value, 0, 80 ), $why );
				continue;
			}
			$cands[] = $value;
		}
		if ( [] === $cands ) {
			return [];
		}
		$dir     = (string) $call['dir'];
		$scan    = '' !== $dir && is_dir( $dir ) ? self::class_prefix_scan( $call, $cands ) : null;
		$before  = self::class_prefixes_before( (string) $call['slug'] );
		$styles  = self::other_style_prefixes( (string) $call['slug'] );
		$overlap = static fn( string $a, string $b ): bool => 0 === strpos( $a, $b ) || 0 === strpos( $b, $a );
		$out     = [];
		foreach ( $cands as $value ) {
			foreach ( $before as $taken => $who ) {
				if ( $overlap( $value, (string) $taken ) ) {
					$reject( 'class_prefixes', $value, $value === (string) $taken ? sprintf( /* translators: %s: 模組代稱 */ __( '已經由模組「%s」宣告（先註冊的模組優先）', 'ys-mcp' ), $who ) : sprintf( /* translators: 1: 模組代稱 2: 前綴 */ __( '跟模組「%1$s」宣告的類別前綴 %2$s 重疊（先註冊的模組優先）', 'ys-mcp' ), $who, $taken ) );
					continue 2;
				}
			}
			foreach ( $styles as $taken => [ $who, $from ] ) {
				if ( $overlap( $value, (string) $taken ) ) {
					$reject( 'class_prefixes', $value, sprintf( 'prefixes' === $from ? /* translators: 1: 模組代稱 2: 前綴 */ __( '跟模組「%1$s」的樣式前綴 %2$s 重疊（它宣告的 prefixes 推出來的，它的樣式類別用這個開頭）', 'ys-mcp' ) : /* translators: 1: 模組代稱 2: 前綴 */ __( '跟模組「%1$s」的樣式前綴 %2$s 重疊（它的樣式類別用這個開頭）', 'ys-mcp' ), $who, $taken ) );
					continue 2;
				}
			}
			if ( null === $scan ) {
				$reject( 'class_prefixes', $value, __( '這個模組是單檔（沒有自己的資料夾），看不到它的 .css 檔，沒辦法確認這個前綴是它的', 'ys-mcp' ) );
				continue;
			}
			$own = $scan['own'][ $value ] ?? null;
			if ( ! is_array( $own ) || (int) ( $own['count'] ?? 0 ) < 1 ) {
				$reject(
					'class_prefixes',
					$value,
					sprintf(
						! empty( $scan['own_partial'] )
							? /* translators: 1: 前綴 2: 檔案數 */ __( '模組資料夾的 .css 檔裡找不到用這個前綴的類別選擇器（.%1$s…；看了 %2$s 個 .css 檔，檔案太多或太大，沒有全部看完；註解、字串、url() 裡的不算）', 'ys-mcp' )
							: /* translators: 1: 前綴 2: 檔案數 */ __( '模組資料夾的 .css 檔裡找不到用這個前綴的類別選擇器（.%1$s…；看了 %2$s 個 .css 檔；註解、字串、url() 裡的不算）', 'ys-mcp' ),
						$value,
						(int) ( $scan['own_files'] ?? 0 )
					)
				);
				continue;
			}
			$hits = array_values( (array) ( $scan['others'][ $value ] ?? [] ) );
			if ( [] !== $hits ) {
				$reject(
					'class_prefixes',
					$value,
					sprintf(
						/* translators: %s: 撞到的地方 */
						__( '站上其他啟用中的外掛、mu-plugin 或佈景的 .css 也用這個前綴：%s。分不清是誰的樣式，拒收；請改用模組自己的前綴（身分前綴或 prefixes 推出來的）', 'ys-mcp' ),
						self::class_prefix_hit_text( $hits, (int) ( $scan['other_roots'][ $value ] ?? count( $hits ) ) )
					)
				);
				continue;
			}
			$out[ $value ] = [
				'classes' => (int) $own['count'],
				'sample'  => array_values( array_map( 'strval', (array) ( $own['sample'] ?? [] ) ) ),
				'partial' => ! empty( $scan['other_partial'] ),
			];
		}
		return $out;
	}

	/**
	 * 撞用的說明：前 3 個「誰（檔案 的 .類別）」，超過時補總數。
	 *
	 * @param array<int, array{who: string, file: string, class: string}> $hits  撞到的地方（每個外掛或佈景一筆）。
	 * @param int                                                         $roots 撞到的外掛、mu-plugin、佈景總數。
	 */
	private static function class_prefix_hit_text( array $hits, int $roots ): string {
		$parts = [];
		foreach ( array_slice( $hits, 0, 3 ) as $hit ) {
			$parts[] = sprintf( /* translators: 1: 外掛或佈景 2: 檔案 3: 類別名 */ __( '%1$s（%2$s 的 .%3$s）', 'ys-mcp' ), self::class_prefix_root_label( (string) ( $hit['who'] ?? '' ) ), (string) ( $hit['file'] ?? '' ), (string) ( $hit['class'] ?? '' ) );
		}
		$text = implode( __( '、', 'ys-mcp' ), $parts );
		return $roots > count( $parts ) ? sprintf( /* translators: 1: 清單 2: 總數 */ __( '%1$s…共 %2$s 個外掛或佈景', 'ys-mcp' ), $text, $roots ) : $text;
	}

	/**
	 * class_prefix_roots() 的 label 照目前語言的寫法（1.8.0）。label 會進掃描的簽章與快取，一律存原文，顯示時才經過這裡。
	 *
	 * @param string $label 原文（外掛 X、佈景 X、父佈景 X、mu-plugins 根目錄）。
	 */
	private static function class_prefix_root_label( string $label ): string {
		if ( 'mu-plugins 根目錄' === $label ) {
			return __( 'mu-plugins 根目錄', 'ys-mcp' );
		}
		[ $kind, $name ] = explode( ' ', $label, 2 ) + [ '', '' ];
		switch ( $kind ) {
			case '外掛':
				return sprintf( /* translators: %s: 外掛代稱 */ __( '外掛 %s', 'ys-mcp' ), $name );
			case '佈景':
				return sprintf( /* translators: %s: 佈景代稱 */ __( '佈景 %s', 'ys-mcp' ), $name );
			case '父佈景':
				return sprintf( /* translators: %s: 佈景代稱 */ __( '父佈景 %s', 'ys-mcp' ), $name );
		}
		return $label;
	}

	/**
	 * 比這個模組先註冊的模組採用的類別前綴 => 代稱（只算通過核對的；先註冊的優先）。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, string>
	 */
	private static function class_prefixes_before( string $slug ): array {
		$out = [];
		foreach ( self::$calls as $other => $call ) {
			$other = (string) $other;
			if ( $other === $slug ) {
				break;
			}
			if ( ! is_array( $call['args']['class_prefixes'] ?? null ) ) {
				continue;
			}
			$mod = self::module( $other );
			foreach ( is_array( $mod ) ? array_keys( (array) ( $mod['class_prefixes'] ?? [] ) ) : [] as $prefix ) {
				$out += [ (string) $prefix => $other ];
			}
		}
		return $out;
	}

	/**
	 * 其他註冊（不管先後）的樣式前綴 => [ 代稱, 來源 ]：代稱（佈景去掉 theme-）與 Text Domain（來源 identity），
	 * 以及宣告的 prefixes（0.3.0-beta.6，來源 prefixes；跟 foreign_tokens() 一樣看宣告、不管有沒有通過核對，
	 * 格式像前綴的才算：4～64 字、小寫英數與底線、字母開頭），正規化後底線換成連字號、後面接連字號。
	 * 看宣告而不看核對結果：核對別人的 prefixes 要先驗證別人的註冊，互相問會遞迴。
	 *
	 * @param string $slug 代稱。
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function other_style_prefixes( string $slug ): array {
		$out = [];
		foreach ( self::$calls as $other => $call ) {
			$other = (string) $other;
			if ( $other === $slug ) {
				continue;
			}
			foreach ( [ 0 === strpos( $other, 'theme-' ) ? substr( $other, 6 ) : $other, (string) ( $call['text_domain'] ?? '' ) ] as $identity ) {
				$token = YSModuleSource::normalize( (string) $identity );
				if ( '' !== $token ) {
					$out += [ str_replace( '_', '-', $token ) . '-' => [ $other, 'identity' ] ];
				}
			}
			foreach ( is_array( $call['args']['prefixes'] ?? null ) ? $call['args']['prefixes'] : [] as $raw ) {
				$token = is_string( $raw ) ? YSModuleSource::normalize( $raw ) : '';
				if ( strlen( $token ) >= self::MIN_PREFIX && strlen( $token ) <= 64 && preg_match( '/^[a-z][a-z0-9_]*$/', $token ) ) {
					$out += [ str_replace( '_', '-', $token ) . '-' => [ $other, 'prefixes' ] ];
				}
			}
		}
		return $out;
	}

	/**
	 * 類別前綴的 .css 掃描結果（快取）。鍵（簽章）：模組身分、資料夾、版本、主檔修改時間、要掃的前綴，加上每個掃描根的戳記
	 * （外掛 basename、版本、主檔修改時間；mu-plugins 與子資料夾的修改時間；佈景 style.css 的修改時間），每個請求只 stat 這些，不走資料夾。
	 * 值另外存檔案指紋（每個 .css 的相對路徑、修改時間、大小）：verify_class_prefixes() 打開時讀到快取先重算指紋，不一樣就重掃。
	 * 快取 12 小時；同一請求內也記住。
	 *
	 * @param array<string, mixed> $call     收下的註冊。
	 * @param string[]             $prefixes 要掃的類別前綴。
	 * @return array<string, mixed> scan_class_prefixes() 的結果。
	 */
	private static function class_prefix_scan( array $call, array $prefixes ): array {
		sort( $prefixes, SORT_STRING );
		$roots = self::class_prefix_roots( $call );
		$file  = (string) $call['file'];
		$mtime = is_file( $file ) ? (int) @filemtime( $file ) : 0; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到當 0。
		$key   = self::CLASS_PREFIX_CACHE . substr( (string) preg_replace( '/[^a-z0-9_.\-]/', '', (string) $call['slug'] ), 0, 80 ) . ':'
			. md5( implode( '|', [ (string) $call['id'], (string) $call['dir'], (string) $call['version'], (string) $mtime, implode( ',', $prefixes ), (string) $roots['signature'] ] ) );
		if ( isset( self::$class_prefix_scan[ $key ] ) ) {
			return self::$class_prefix_scan[ $key ];
		}
		$cached = YSCacheStore::get( $key );
		if ( is_array( $cached ) && true === ( $cached['checked'] ?? null ) && is_string( $cached['fingerprint'] ?? null ) && is_array( $cached['own'] ?? null ) && is_array( $cached['others'] ?? null ) ) {
			if ( ! self::$verify_class_prefixes || self::class_prefix_files( $roots )['fingerprint'] === $cached['fingerprint'] ) {
				self::$class_prefix_scan[ $key ] = $cached;
				return $cached;
			}
		}
		$result = self::scan_class_prefixes( $roots, $prefixes );
		YSCacheStore::set( $key, $result, self::STYLE_CSS_TTL );
		self::$class_prefix_scan[ $key ] = $result;
		return $result;
	}

	/**
	 * 類別前綴要掃的地方：自己的資料夾；其他啟用中的資料夾型外掛（含網路啟用；單檔外掛沒有自己的資料夾，不看）、
	 * mu-plugins 根目錄（只看那一層的 .css）與每個子資料夾、目前佈景與父佈景。自己（比真實路徑）不算別人。
	 *
	 * @param array<string, mixed> $call 收下的註冊。
	 * @return array{own: string, others: array<int, array{label: string, dir: string, depth: int}>, signature: string}
	 */
	private static function class_prefix_roots( array $call ): array {
		$norm     = static fn( string $path ): string => rtrim( str_replace( '\\', '/', $path ), '/' );
		$real     = static function ( string $path ) use ( $norm ): string {
			$real = realpath( $path );
			return is_string( $real ) && '' !== $real ? $norm( $real ) : $norm( $path );
		};
		$stamp    = static fn( string $path ): string => file_exists( $path ) ? (string) (int) @filemtime( $path ) : '0'; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到當 0。
		$own      = '' !== (string) $call['dir'] && is_dir( (string) $call['dir'] ) ? $norm( (string) $call['dir'] ) : '';
		$own_real = '' !== $own ? $real( $own ) : '';
		$others   = [];
		$sig      = [];
		$seen     = [];
		$add      = static function ( string $label, string $dir, int $depth, string $mark ) use ( &$others, &$sig, &$seen, $own_real, $real, $norm ): void {
			$dir = $norm( $dir );
			if ( '' === $dir || ! is_dir( $dir ) ) {
				return;
			}
			$id = $real( $dir ) . '|' . $depth;
			if ( $real( $dir ) === $own_real || isset( $seen[ $id ] ) ) {
				return;
			}
			$seen[ $id ] = true;
			$others[]    = [
				'label' => $label,
				'dir'   => $dir,
				'depth' => $depth,
			];
			$sig[]       = $label . '|' . $dir . '|' . $depth . '|' . $mark;
		};
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = (array) get_plugins();
		$active  = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}
		$active = array_values( array_unique( array_map( 'strval', $active ) ) );
		sort( $active, SORT_STRING );
		$plugin_root = $norm( (string) WP_PLUGIN_DIR );
		foreach ( $active as $basename ) {
			$parts = explode( '/', $basename );
			if ( 2 !== count( $parts ) || '' === $parts[0] || false !== strpos( $basename, '..' ) ) {
				continue;
			}
			$version = is_array( $plugins[ $basename ] ?? null ) ? (string) ( $plugins[ $basename ]['Version'] ?? '' ) : '';
			$add( '外掛 ' . $parts[0], $plugin_root . '/' . $parts[0], self::STYLE_CSS_DEPTH, $version . ':' . $stamp( $plugin_root . '/' . $basename ) );
		}
		$mu = defined( 'WPMU_PLUGIN_DIR' ) ? $norm( (string) WPMU_PLUGIN_DIR ) : '';
		if ( '' !== $mu && is_dir( $mu ) ) {
			$add( 'mu-plugins 根目錄', $mu, 1, $stamp( $mu ) );
			$items = @scandir( $mu ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到就當空。
			foreach ( is_array( $items ) ? $items : [] as $item ) {
				$item = (string) $item;
				if ( '' !== $item && '.' !== $item[0] && is_dir( $mu . '/' . $item ) ) {
					$add( 'mu-plugin ' . $item, $mu . '/' . $item, self::STYLE_CSS_DEPTH, $stamp( $mu . '/' . $item ) );
				}
			}
		}
		$stylesheet = (string) get_stylesheet();
		$template   = (string) get_template();
		if ( '' !== $stylesheet ) {
			$dir = (string) get_stylesheet_directory();
			$add( '佈景 ' . $stylesheet, $dir, self::STYLE_CSS_DEPTH, $stamp( $dir . '/style.css' ) );
		}
		if ( '' !== $template && $template !== $stylesheet ) {
			$dir = (string) get_template_directory();
			$add( '父佈景 ' . $template, $dir, self::STYLE_CSS_DEPTH, $stamp( $dir . '/style.css' ) );
		}
		return [
			'own'       => $own,
			'others'    => $others,
			'signature' => md5( implode( "\n", $sig ) ),
		];
	}

	/**
	 * 掃描根裡的 .css 檔與檔案指紋（只 stat，不讀內容）：略過 YSModuleSource::SKIP_DIRS（vendor、node_modules、tests…）、
	 * 隱藏資料夾與符號連結；指紋是每個檔「哪個根:相對路徑:修改時間:大小」排序後的 md5。
	 *
	 * @param array{own: string, others: array<int, array{label: string, dir: string, depth: int}>, signature: string} $roots 掃描根。
	 * @return array{own: string[], others: array<int, array{0: int, 1: string}>, fingerprint: string, own_partial: bool, other_partial: bool}
	 */
	private static function class_prefix_files( array $roots ): array {
		clearstatcache(); // 同一個程序（WP-CLI、自我測試）裡檔案剛改過時，不拿舊的 stat 快取。
		$is_css = static fn( string $path ): bool => '.css' === strtolower( substr( $path, -4 ) );
		$line   = static fn( string $label, string $dir, string $path ): string => $label . ':' . substr( $path, strlen( $dir ) ) . ':' . (int) @filemtime( $path ) . ':' . (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 掃描中被刪的檔案當 0。
		$walk   = static function ( string $dir, int $depth ): array {
			// 同一請求裡每個資料夾只走一次（幾個模組都宣告類別前綴時，別人的掃描根相同）；reset()、verify_class_prefixes() 切換時清掉。
			$key = $dir . '|' . $depth;
			if ( ! isset( self::$class_prefix_walk[ $key ] ) ) {
				self::$class_prefix_walk[ $key ] = YSModuleSource::walk( $dir, $depth, [] );
			}
			return self::$class_prefix_walk[ $key ];
		};
		$rows   = [];
		$own    = [];
		$out    = [
			'own_partial'   => false,
			'other_partial' => false,
		];
		if ( '' !== (string) $roots['own'] ) {
			$all                = $walk( (string) $roots['own'], self::STYLE_CSS_DEPTH );
			$out['own_partial'] = count( $all ) > 3000;
			$own                = array_values( array_filter( $all, $is_css ) );
			sort( $own, SORT_STRING );
			foreach ( $own as $path ) {
				$rows[] = $line( '自己', (string) $roots['own'], $path );
			}
		}
		$others = [];
		foreach ( (array) $roots['others'] as $i => $root ) {
			$all = $walk( (string) $root['dir'], (int) $root['depth'] );
			if ( count( $all ) > 3000 ) {
				$out['other_partial'] = true;
			}
			$files = array_values( array_filter( $all, $is_css ) );
			sort( $files, SORT_STRING );
			foreach ( $files as $path ) {
				$others[] = [ (int) $i, $path ];
				$rows[]   = $line( (string) $root['label'], (string) $root['dir'], $path );
			}
		}
		return $out + [
			'own'         => $own,
			'others'      => $others,
			'fingerprint' => md5( count( $rows ) . "\n" . implode( "\n", $rows ) ),
		];
	}

	/**
	 * 掃 .css 找類別前綴：自己最多 200 檔、合計 8 MB；別人合計最多 1500 檔、32 MB；單檔 2 MB、6 層（STYLE_CSS_*）。
	 * 超過的不讀，標 own_partial／other_partial。指紋在讀檔之前算（讀的過程中檔案又改了，下次比對就會重掃）。
	 *
	 * @param array{own: string, others: array<int, array{label: string, dir: string, depth: int}>, signature: string} $roots    掃描根。
	 * @param string[]                                                                                                  $prefixes 類別前綴。
	 * @return array<string, mixed> checked、fingerprint、own（前綴 => count、sample）、own_files、own_partial、
	 *                              others（前綴 => [ who、file、class ]，每個外掛或佈景一筆、最多 5 筆）、other_roots（前綴 => 撞到幾個）、
	 *                              other_files、other_partial、roots（看了幾個外掛、mu-plugin、佈景）。
	 */
	private static function scan_class_prefixes( array $roots, array $prefixes ): array {
		$files = self::class_prefix_files( $roots );
		$read  = static function ( string $path, int &$total, int $max_total ): ?string {
			$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到當 0。
			if ( $size > self::STYLE_CSS_MAX_FILE || $total + $size > $max_total ) {
				return null;
			}
			$css = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 本機檔案；讀不到算沒看完。
			if ( ! is_string( $css ) ) {
				return null;
			}
			$total += strlen( $css );
			return $css;
		};

		$own         = [];
		$own_files   = 0;
		$own_partial = $files['own_partial'] || count( $files['own'] ) > self::STYLE_CSS_MAX_FILES;
		$total       = 0;
		foreach ( array_slice( $files['own'], 0, self::STYLE_CSS_MAX_FILES ) as $path ) {
			$css = $read( (string) $path, $total, self::STYLE_CSS_MAX_TOTAL );
			if ( null === $css ) {
				$own_partial = true;
				continue;
			}
			++$own_files;
			foreach ( self::css_prefixed_classes( $css, $prefixes ) as $prefix => $names ) {
				foreach ( $names as $name ) {
					$own[ $prefix ][ $name ] = true;
				}
			}
		}

		$others        = [];
		$hit_roots     = [];
		$other_files   = 0;
		$other_partial = $files['other_partial'] || count( $files['others'] ) > self::CLASS_PREFIX_OTHER_MAX_FILES;
		$total         = 0;
		foreach ( array_slice( $files['others'], 0, self::CLASS_PREFIX_OTHER_MAX_FILES ) as [ $i, $path ] ) {
			$css = $read( (string) $path, $total, self::CLASS_PREFIX_OTHER_MAX_TOTAL );
			if ( null === $css ) {
				$other_partial = true;
				continue;
			}
			++$other_files;
			$root = $roots['others'][ $i ];
			foreach ( self::css_prefixed_classes( $css, $prefixes ) as $prefix => $names ) {
				if ( isset( $hit_roots[ $prefix ][ $i ] ) ) {
					continue;
				}
				$hit_roots[ $prefix ][ $i ] = true;
				if ( count( $others[ $prefix ] ?? [] ) < self::CLASS_PREFIX_HITS ) {
					$others[ $prefix ][] = [
						'who'   => (string) $root['label'],
						'file'  => ltrim( substr( (string) $path, strlen( (string) $root['dir'] ) ), '/' ),
						'class' => (string) $names[0],
					];
				}
			}
		}

		$own_out = [];
		foreach ( $own as $prefix => $set ) {
			$names = array_map( 'strval', array_keys( $set ) );
			sort( $names, SORT_STRING );
			$own_out[ (string) $prefix ] = [
				'count'  => count( $names ),
				'sample' => array_slice( $names, 0, 5 ),
			];
		}
		return [
			'checked'       => true,
			'fingerprint'   => $files['fingerprint'],
			'own'           => $own_out,
			'own_files'     => $own_files,
			'own_partial'   => $own_partial,
			'others'        => $others,
			'other_roots'   => array_map( 'count', $hit_roots ),
			'other_files'   => $other_files,
			'other_partial' => $other_partial,
			'roots'         => count( (array) $roots['others'] ),
		];
	}

	/**
	 * 一段 CSS 裡用這些前綴的類別選擇器（純函式，0.3.0-beta.5）：先拿掉註解、字串與 url(…)，只看 { 前面的選擇器段，
	 * 找「.前綴xxx」（前綴後面至少一個名稱字元）。大小寫照原樣比（類別名分大小寫）。
	 *
	 * @param string   $css      CSS。
	 * @param string[] $prefixes 類別前綴（單段，互不為開頭）。
	 * @return array<string, string[]> 前綴 => 類別名（不含開頭的點，去重）。
	 */
	public static function css_prefixed_classes( string $css, array $prefixes ): array {
		$prefixes = array_values( array_filter( array_map( 'strval', $prefixes ), static fn( string $p ): bool => '' !== $p ) );
		$any      = false;
		foreach ( $prefixes as $prefix ) {
			if ( false !== strpos( $css, '.' . $prefix ) ) {
				$any = true;
				break;
			}
		}
		if ( ! $any ) {
			return [];
		}
		$strip = static function ( string $pattern, string $with, string $text ): string {
			$out = preg_replace( $pattern, $with, $text );
			return is_string( $out ) ? $out : $text; // 正規式失敗（太長）就照原樣，寧可多算。
		};
		$css   = $strip( '#/\*.*?\*/#s', ' ', $css );
		$css   = $strip( '/url\(\s*(?:"[^"]*+"|\'[^\']*+\'|[^)]*+)\)/i', 'url()', $css );
		$css   = $strip( '/"(?:[^"\\\\\n]++|\\\\.)*+"|\'(?:[^\'\\\\\n]++|\\\\.)*+\'/s', '""', $css );
		$parts = preg_split( '/([{}])/', $css, -1, PREG_SPLIT_DELIM_CAPTURE );
		$sel   = '';
		$count = is_array( $parts ) ? count( $parts ) : 0;
		for ( $i = 0; $i + 1 < $count; $i += 2 ) {
			if ( '{' === $parts[ $i + 1 ] ) {
				$sel .= $parts[ $i ] . "\n";
			}
		}
		$alt = implode( '|', array_map( static fn( string $p ): string => preg_quote( $p, '/' ), $prefixes ) );
		if ( '' === $sel || ! preg_match_all( '/\.((?:' . $alt . ')[A-Za-z0-9_-]+)/', $sel, $m ) ) {
			return [];
		}
		$out = [];
		foreach ( $m[1] as $name ) {
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( (string) $name, $prefix ) ) {
					$out[ $prefix ][ (string) $name ] = true;
					break;
				}
			}
		}
		return array_map( static fn( array $set ): array => array_map( 'strval', array_keys( $set ) ), $out );
	}

	/**
	 * CSS 裡選擇器用到的類別名（0.3.0-beta.9；拿掉註解、字串、url() 之後，只看 { 前面的選擇器；純函式）。
	 *
	 * @param string $css CSS。
	 * @return string[] 類別名（不含開頭的點，去重）。
	 */
	public static function css_selector_classes( string $css ): array {
		if ( false === strpos( $css, '.' ) ) {
			return [];
		}
		$strip = static function ( string $pattern, string $with, string $text ): string {
			$out = preg_replace( $pattern, $with, $text );
			return is_string( $out ) ? $out : $text;
		};
		$css   = $strip( '#/\*.*?\*/#s', ' ', $css );
		$css   = $strip( '/url\(\s*(?:"[^"]*+"|\'[^\']*+\'|[^)]*+)\)/i', 'url()', $css );
		$css   = $strip( '/"(?:[^"\\\\\n]++|\\\\.)*+"|\'(?:[^\'\\\\\n]++|\\\\.)*+\'/s', '""', $css );
		$parts = preg_split( '/([{}])/', $css, -1, PREG_SPLIT_DELIM_CAPTURE );
		$sel   = '';
		$count = is_array( $parts ) ? count( $parts ) : 0;
		for ( $i = 0; $i + 1 < $count; $i += 2 ) {
			if ( '{' === $parts[ $i + 1 ] && false === strpos( ltrim( (string) $parts[ $i ] ), '@' ) ) {
				$sel .= $parts[ $i ] . "\n";
			}
		}
		if ( '' === $sel || ! preg_match_all( '/\.(-?[A-Za-z_][A-Za-z0-9_-]*)/', $sel, $m ) ) {
			return [];
		}
		return array_values( array_unique( array_map( 'strval', $m[1] ) ) );
	}

	/**
	 * 偵測到的模組（YSModuleDetector::modules()）前台 .css 裡的類別選擇器 => 模組顯示名稱（0.3.0-beta.9，
	 * greenshift-local-css-set 等寫 local 類別時，名字撞到模組的前台類別要警告）。內容同 front_css_class_sources()。
	 *
	 * @return array<string, string>
	 */
	public static function front_css_classes(): array {
		return array_map( static fn( array $src ): string => $src['module'], self::front_css_class_sources() );
	}

	/**
	 * 模組前台 .css 裡的類別選擇器 => 哪個模組（代稱、顯示名稱）、第一個出現的檔案（相對模組資料夾）（0.4.0-beta.1；
	 * greenshift-class-upsert 撞名拒收 class_in_module_css 要說出撞到哪個檔，local 類別的警告也用這份）。
	 * 看偵測到的模組，加上收下註冊、但被黑名單排除的模組（它的 CSS 照樣在前台；同 style_class_names( true )）。
	 * 每個模組的掃描結果快取在 YSCacheStore 12 小時（鍵含代稱、資料夾、版本、主檔修改時間），同一請求內也記住；
	 * 每個模組最多 200 個 .css 檔、6 層、單檔 2 MB、合計 8 MB（同 style_css），最多看 30 個模組、每個模組記 5000 個類別。
	 * 單檔模組（沒有自己的資料夾）不看。
	 *
	 * @return array<string, array{slug: string, module: string, file: string}>
	 */
	public static function front_css_class_sources(): array {
		if ( null !== self::$front_css_classes ) {
			return self::$front_css_classes;
		}
		$modules = YSModuleDetector::modules();
		foreach ( YSModuleDetector::candidates() as $slug => $info ) {
			if ( ! isset( $modules[ $slug ] ) && is_array( $info ) && self::is_registered( (string) $slug ) ) {
				$modules[ $slug ] = $info;
			}
		}
		$out = [];
		$n   = 0;
		foreach ( $modules as $slug => $info ) {
			if ( ++$n > 30 ) {
				break;
			}
			$dir = rtrim( str_replace( '\\', '/', (string) ( $info['dir'] ?? '' ) ), '/' );
			if ( '' === $dir || ! is_dir( $dir ) ) {
				continue; // 單檔外掛、mu-plugins 的單檔：沒有自己的資料夾（上一層是整個 plugins 資料夾），不掃。
			}
			$mtime = (int) ( $info['mtime'] ?? 0 );
			$key   = self::FRONT_CSS_CACHE . substr( (string) preg_replace( '/[^a-z0-9_.\-]/', '', (string) $slug ), 0, 80 ) . ':' . md5( $dir . '|' . (string) ( $info['version'] ?? '' ) . '|' . $mtime );
			$files = YSCacheStore::get( $key );
			if ( ! is_array( $files ) ) {
				$files = self::scan_front_css( $dir );
				YSCacheStore::set( $key, $files, self::STYLE_CSS_TTL );
			}
			$label = YSModuleDetector::display_name( (array) $info );
			foreach ( $files as $name => $rel ) {
				$out += [
					(string) $name => [
						'slug'   => (string) $slug,
						'module' => '' !== $label ? $label : (string) $slug,
						'file'   => (string) $rel,
					],
				];
			}
		}
		self::$front_css_classes = $out;
		return $out;
	}

	/**
	 * 掃一個模組資料夾的 .css 檔，回類別選擇器 => 第一個出現的檔案（相對模組資料夾；front_css_class_sources() 用；上限同 scan_style_css）。
	 *
	 * @param string $dir 模組資料夾（/ 分隔、沒有結尾斜線）。
	 * @return array<string, string>
	 */
	private static function scan_front_css( string $dir ): array {
		$files = array_values( array_filter( YSModuleSource::walk( $dir, self::STYLE_CSS_DEPTH, [] ), static fn( string $path ): bool => '.css' === strtolower( substr( $path, -4 ) ) ) );
		sort( $files, SORT_STRING );
		$found = [];
		$total = 0;
		foreach ( array_slice( $files, 0, self::STYLE_CSS_MAX_FILES ) as $path ) {
			$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 讀不到當 0。
			if ( $size > self::STYLE_CSS_MAX_FILE || $total + $size > self::STYLE_CSS_MAX_TOTAL ) {
				continue;
			}
			$css = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- 本機檔案。
			if ( ! is_string( $css ) ) {
				continue;
			}
			$total += strlen( $css );
			$norm   = str_replace( '\\', '/', $path );
			$rel    = 0 === strpos( $norm, $dir . '/' ) ? substr( $norm, strlen( $dir ) + 1 ) : basename( $norm );
			foreach ( self::css_selector_classes( $css ) as $name ) {
				if ( ! isset( $found[ $name ] ) ) {
					$found[ $name ] = $rel;
				}
				if ( count( $found ) >= 5000 ) {
					break 2;
				}
			}
		}
		$out = [];
		foreach ( $found as $name => $rel ) {
			$out[ (string) $name ] = (string) $rel;
		}
		return $out;
	}

	/**
	 * 說明類（summary、docs、block_docs、examples、operations、option_docs、table_docs）：型別核對後交給 YSModuleRegistry::clean_extra()。
	 *
	 * 超過上限被截斷的文字、超過個數被略過的項目，在「註冊問題」記提醒（0.3.0-beta.2）。
	 *
	 * @param array<string, mixed> $args   宣告。
	 * @param callable             $reject 記拒收。
	 * @param string               $slug   代稱（空＝只截斷不記）。
	 * @param string               $source 註冊位置（相對路徑）。
	 * @return array<string, mixed>
	 */
	private static function check_docs( array $args, callable $reject, string $slug = '', string $source = '' ): array {
		$ok = [];
		foreach ( self::DOC_KEYS as $key ) {
			if ( ! array_key_exists( $key, $args ) ) {
				continue;
			}
			$value = $args[ $key ];
			switch ( $key ) {
				case 'block_docs':
					$good = is_array( $value ) && [] === array_filter( $value, static fn( $v ) => ! is_string( $v ) );
					$hint = __( '要是「區塊名 => 說明文字」（沒有採用）', 'ys-mcp' );
					break;
				case 'examples':
				case 'operations':
					$good = is_array( $value ) && [] === array_filter( $value, static fn( $v ) => ! is_array( $v ) );
					$hint = __( '要是陣列的陣列（沒有採用）', 'ys-mcp' );
					break;
				default:
					$good = is_string( $value );
					$hint = __( '要是字串（沒有採用）', 'ys-mcp' );
			}
			if ( ! $good ) {
				$reject( 'docs', $key, $hint );
				continue;
			}
			$ok[ $key ] = $value;
		}
		$cuts  = [];
		$clean = YSModuleRegistry::clean_extra( $ok, $cuts );
		if ( '' === $slug ) {
			return $clean;
		}
		foreach ( $cuts as $row ) {
			self::error( $slug, 'truncated', self::cut_message( (string) $row['field'], (int) $row['length'], (int) $row['max'], ! empty( $row['items'] ) ), $source, true );
		}
		return $clean;
	}

	/* ───────────── 內部工具 ───────────── */

	/**
	 * 記一筆錯誤。
	 *
	 * @param string $slug    代稱（看不出來可以空）。
	 * @param string $code    代碼。
	 * @param string $message 說明。
	 * @param string $source  相對路徑。
	 * @param bool   $once    同樣的代稱、代碼、說明已經記過就不再記（驗證可能重跑的提醒用）。
	 */
	private static function error( string $slug, string $code, string $message, string $source, bool $once = false ): void {
		if ( count( self::$errors ) >= self::MAX_ERRORS ) {
			return;
		}
		// 後台「模組註冊」分頁會顯示：主機絕對路徑一律換成相對寫法（sec030；例外訊息常帶檔名）。
		$row = [
			'slug'    => $slug,
			'code'    => $code,
			'message' => YSModuleOwnership::scrub_paths( $message ),
			'source'  => YSModuleOwnership::scrub_paths( $source ),
		];
		if ( $once && in_array( $row, self::$errors, true ) ) {
			return;
		}
		self::$errors[] = $row;
	}

	/**
	 * 給錯誤紀錄用的代稱（只留安全字元）。
	 *
	 * @param string $slug 代稱。
	 */
	private static function safe_slug( string $slug ): string {
		return mb_substr( (string) preg_replace( '/[^a-z0-9._\-]/', '', strtolower( $slug ) ), 0, 100 );
	}

	/**
	 * 純文字（去頭尾空白、截長度）。不拿掉角括號：說明裡的 <slug>、<post_id> 這類預留位置要原樣給 AI（0.3.0-beta.2）；
	 * 存的是純文字，後台輸出一律 esc_html，工具回應是 JSON 字串，不會被當成 HTML 執行。
	 *
	 * @param mixed $value 值。
	 * @param int   $max   上限。
	 */
	private static function text( $value, int $max ): string {
		return is_string( $value ) ? mb_substr( trim( $value ), 0, $max ) : '';
	}

	/**
	 * 字串超過上限時在「註冊問題」記一筆提醒 truncated（不算錯誤；同樣的提醒同一請求只記一次）。長度照 text() 算（去頭尾空白後）。
	 *
	 * @param string $slug   代稱。
	 * @param string $source 註冊位置（相對路徑）。
	 * @param string $field  欄位（例 description、options.<名稱>.description）。
	 * @param mixed  $value  宣告的值（不是字串就不管）。
	 * @param int    $max    上限（字數）。
	 */
	private static function note_cut( string $slug, string $source, string $field, $value, int $max ): void {
		if ( ! is_string( $value ) ) {
			return;
		}
		$length = mb_strlen( trim( $value ) );
		if ( $length > $max ) {
			self::error( $slug, 'truncated', self::cut_message( $field, $length, $max, false ), $source, true );
		}
	}

	/**
	 * 截斷提醒的說明。
	 *
	 * @param string $field  欄位。
	 * @param int    $length 宣告的長度（字數或個數）。
	 * @param int    $max    上限。
	 * @param bool   $items  true＝個數超過（多的沒收）；false＝字數超過（只收前段）。
	 */
	private static function cut_message( string $field, int $length, int $max, bool $items ): string {
		$field = mb_substr( $field, 0, 160 );
		return $items
			? sprintf( /* translators: 1: 欄位 2: 個數 3: 上限 */ __( '%1$s 有 %2$s 個，超過上限 %3$s 個，只收前 %3$s 個', 'ys-mcp' ), $field, $length, $max )
			: sprintf( /* translators: 1: 欄位 2: 字數 3: 上限 */ __( '%1$s 有 %2$s 字，超過上限 %3$s 字，只收前 %3$s 字（請縮短；長的說明可以寫成模組根目錄 ys-mcp-skills/ 裡的檔案）', 'ys-mcp' ), $field, $length, $max );
	}

	/**
	 * WP_Ability 的執行回呼（protected 屬性）。
	 *
	 * @param \WP_Ability $ability ability。
	 * @return mixed
	 */
	public static function execute_callback( \WP_Ability $ability ) {
		try {
			$prop = new \ReflectionProperty( \WP_Ability::class, 'execute_callback' );
			if ( PHP_VERSION_ID < 80100 ) {
				$prop->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
			}
			return $prop->getValue( $ability );
		} catch ( \ReflectionException $e ) {
			return null;
		}
	}

	/**
	 * callback 定義所在的檔案（找不到回空字串）。
	 *
	 * @param mixed $callback callback。
	 */
	public static function callback_file( $callback ): string {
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
}
