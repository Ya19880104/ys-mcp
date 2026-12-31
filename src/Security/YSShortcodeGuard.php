<?php
/**
 * 會讀資料的短代碼（1.4.0）
 *
 * 內容裡直接寫短代碼，可以繞過 Elementor／JetEngine 工具的資料來源規則（前台渲染時執行，不經過任何元件檢查）：
 * - [jet_engine component="meta_field" post_id="123" field="_billing_phone"]：讀任意文章的任意 meta；component="option" 讀選項頁。
 * - [jet_engine_data …]：整個 JetEngine Dynamic Field 由屬性決定（來源、meta 鍵、object_context="current_user"、filter callback）。
 * - [jet_engine_condition …]：拿任意 meta 或使用者資料當條件，內容顯示與否就洩漏了資料。
 * - [acf field="…" post_id="…"]：讀任意文章、選項頁（post_id="option"）或使用者（post_id="user_1"）的 ACF 欄位。
 * - [elementor-element k data]：直接輸出一份 Elementor 元素資料，跳過所有元件規則。
 * - [elementor-template id]：輸出任意 Elementor 文章，不看文章狀態（Elementor 只擋密碼保護）；只收已發布（沒有密碼）、
 *   或綁定帳號能編輯的。
 * - JetEngine 日曆會把 [jet-engine …] 換回 [jet_engine …] 再執行，所以連字號寫法（jet-engine、jet-engine_data…）一樣算。
 * - Elementor 的動態標籤字串 [elementor-tag … settings="（網址編碼的 JSON）"]：解開 settings 再掃（Elementor Pro 的
 *   Shortcode 動態標籤會執行裡面的短代碼）。
 *
 * 新出現的一律拒收（ys_mcp_data_shortcode；不看 unfiltered_html、不吃「允許原始 HTML」、不能核准）；
 * 舊內容本來就有的（同一把鍵、數量沒有變多）照收並警告，規則同 YSHtmlGuard 的新舊比對。
 * 寫入工具經 YSHtmlGuard::check_document()／check_value() 自動套用；Elementor 寫入工具用元素指紋
 * （YSElementorRules::literal_fingerprints() 的 shortcode: 指紋），YS CART 商品描述另外呼叫 check_document()。
 * 1.4.0 複審：兩層括號 [[jet_engine …]] 不算跳脫（Elementor 文字編輯器先執行一次短代碼，輸出進 the_content 又執行一次），
 * 照字面顯示要寫十六進位 &#x5B;（十進位 &#91; 出現在短代碼輸出裡會被 WordPress 換回 [）；存檔前會被過濾或解析時會換掉的（wp_kses_post、拿掉標籤、%xx、反斜線、&#91;、\x5b）內容，換完的樣子也看；
 * 沒有閉合的開頭（「標題 [jet_engine」）也算（JetEngine 巨集換成站上資料後可以補成完整的短代碼）。
 * 1.4.0 第四次審查：結尾單獨一個 [、開頭就是名稱（「jet_engine component=option …]」）也算：動態標籤的 before／after、巨集會把 [ 與名稱分兩段接起來。
 * 1.4.0 第五次審查：開頭與 before／after 邊界的檢查也看過濾後的樣子（同 filtered_views()）；JetEngine 的 Gutenberg 區塊（jet-engine/…）新出現的也拒收
 *   （區塊屬性直接決定讀什麼，MCP 不檢查區塊屬性；請用 Elementor 或 JetEngine 工具）。
 * 1.4.0 複審 D3：靜態檢查（上面這些，照正則模擬 WordPress）之後，最後再加一道實際執行偵測（probe_diff()）：會跑短代碼的文字用 WordPress 真的
 *   do_shortcode 跑最多三輪（每輪前後另外套 wp_kses_post、stripcslashes、解實體），被拒的短代碼在 pre_do_shortcode_tag 最前面攔下、記下、不執行；
 *   攔到的跟寫入前的值同樣跑出來的比，多出來的拒收（存完讀回的還原）。一次檢查的總時間與文字大小有上限，超過的保守拒收（內容沒變的照收）。
 *
 * @package YangSheep\MCP\Security
 */

namespace YangSheep\MCP\Security;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;

defined( 'ABSPATH' ) || exit;

final class YSShortcodeGuard {

	/** 錯誤碼。 */
	public const CODE = 'ys_mcp_data_shortcode';

	/** 加更多短代碼的 filter（只能加，不能拿掉內建的）：回 [ 名稱 => 原因 ] 或 [ 名稱, … ]。 */
	public const FILTER = 'ys_mcp_data_shortcodes';

	/** 一律不收的短代碼 => 原因。 */
	private const DENIED = [
		'jet_engine'           => '依參數讀任意文章的 meta（component="meta_field" 的 post_id、field）或 JetEngine 選項頁（component="option"）',
		'jet_engine_data'      => '整個 JetEngine Dynamic Field 由屬性決定（來源、meta 鍵、object_context="current_user" 這類情境、filter callback）',
		'jet_engine_condition' => '拿任意 meta 或使用者資料當顯示條件，內容出不出現就洩漏了資料',
		'acf'                  => '依參數讀任意文章、選項頁（post_id="option"）或使用者（post_id="user_1"）的 ACF 欄位',
		'elementor-element'    => '直接輸出一份 Elementor 元素資料，跳過所有元件規則',
	];

	/** filter 加的、沒寫原因的短代碼用這句（1.8.0：$names 存原文，寫進說明時才照目前語言翻，見 why()）。 */
	private const FILTER_WHY = '網站設定為會讀資料的短代碼（ys_mcp_data_shortcodes）';

	/** JetEngine 日曆換回來的連字號寫法，接在原因後面。 */
	private const ALIAS_WHY = '（JetEngine 日曆會把 [jet-engine 換回 [jet_engine 執行）';

	/** 有條件開放：id 要是已發布（沒有密碼）的文章，或綁定帳號能編輯它。 */
	private const TEMPLATE = 'elementor-template';

	/** 不擋，但它的 settings（網址編碼的 JSON）裡可能藏短代碼：解開再掃。 */
	private const TAG = 'elementor-tag';

	/** 1.4.0 第五次審查：JetEngine 的 Gutenberg 區塊名稱開頭（一律不收新的）。 */
	private const JET_BLOCKS = 'jet-engine/';

	/** 1.4.0 第六次審查 B1：網址的帳號密碼段或主機有方括號（發現的名稱）。 */
	private const URL_TAG = 'url:authority';

	/** 1.4.0 第七次審查 X1：esc_url 留下的字元以外都刪掉（formatting.php esc_url() 同一組）。 */
	private const ESC_URL_DROP = '|[^a-z0-9\-~+_.?#=!&;,/:%@$\|*\'()\[\]\x80-\xff]|i';

	/** 1.4.0 補審 B：Interactivity API 的 data-wp-context（發現的名稱）。 */
	private const CONTEXT_TAG = 'html:data-wp-context';

	/** 1.4.0 補審 B：一段 HTML 最多看幾個標籤的屬性。 */
	private const MAX_TAGS = 50000;

	/** 1.4.0 複審 D：kses 切標籤的寫法（同 wp_kses_split）與 kses_view() 最多記幾個不會被改的標籤。 */
	private const KSES_TOKEN      = '%<!--.*?(?:-->|$)|<[^>]*(?:>|$)|>%s';
	private const KSES_STABLE_MAX = 20000;

	/**
	 * 1.4.0 複審 D：edge_views() 固定點最多幾輪、最多幾個樣子（不含一定會算的固定那幾種）。
	 * 1.4.0 複審 D1：用完了還有沒展開的樣子時，那些樣子另外做保守檢查（suspicious()），可疑的整段拒收，不放行。
	 */
	private const VIEW_ROUNDS = 3;
	private const VIEW_MAX    = 40;

	/** 遞迴上限。 */
	private const MAX_DEPTH = 24;

	/** 一份內容最多記幾個發現（超過時加一個整份內容的發現：內容沒變才算舊的）。 */
	private const MAX_FINDINGS = 200;

	/** 錯誤訊息最多列幾個。 */
	private const MAX_LIST = 5;

	/** 這次掃描的短代碼名稱 => 原因（scan 開頭算一次）。 */
	private static array $names = [];

	/** @var array<string, true> 1.4.0 複審 D：整段 kses 不會改的文字裡出現過的標籤（kses_view 用；同一個請求裡有效）。 */
	private static $kses_stable = [];

	/** @var array{0: string, 1: array<string, string>, 2: bool}|null edge_views() 上一次的文字、結果、有沒有可疑的沒展開樣子。 */
	private static ?array $views_memo = null;

	/** @var array<string, array<string, int>|null> 1.4.0 複審 D2 S3：保守檢查的結果（文字與名稱的 md5 => 每個名稱的次數；null＝正則出錯或不收斂），同一個請求裡有效。 */
	private static array $norm_memo = [];

	/** 1.4.0 複審 D2 S2：算過濾後的樣子時有沒有正則出錯（wrap、other_tags、unescape_brackets 失敗時設；edge_views 每次重算前清掉）。 */
	private static bool $regex_failed = false;

	/** 1.4.0 複審 D2 S2：保守檢查數被拿掉的片段時有沒有正則出錯（normalize_once 每一種組合開始時清掉、每一趟結束時看）。 */
	private static bool $norm_failed = false;

	/** 1.4.0 複審 D2：保守檢查最多幾趟、最多記幾筆結果。 */
	private const NORM_PASSES   = 64;
	private const NORM_MEMO_MAX = 32;

	/** 1.4.0 複審 D2 S1：保守檢查拿掉標籤的兩種切法。kses：< 到第一個 >（中間不能再有 <；沒有 > 就到結尾）；strip_tags：引號裡的 <、> 不算（引號沒有關就到結尾）。 */
	private const KSES_TAG  = '/<[^<>]*+(?:>|\z)/';
	private const STRIP_TAG = '/<(?:[^<>"\']++|"[^"]*+(?:"|\z)|\'[^\']*+(?:\'|\z))*+(?:>|\z)/';

	/** 標籤裡有引號包住 <、> 或沒關的引號（這時兩種切法結果不同，兩種都要算）。 */
	private const QUOTE_TAG = '/<(?:[^<>"\']++|"[^"<>]*+"|\'[^\'<>]*+\')*+["\']/';

	/** 1.4.0 複審 D2 S4：WP_Error 另外存還原結果與原因的鍵（combine() 合併用；不是錯誤碼，get_error_data() 拿不到，不會回給 AI）。 */
	private const OUTCOME_KEY = 'ys_mcp_recheck_outcome';

	/**
	 * 1.4.0 複審 D3：實際執行偵測一段文字最多跑幾輪 do_shortcode（輸出不變就停）、最多跑幾次（每輪前另外套幾種轉換，組合數有上限；
	 * 用完當有發現，保守）。
	 */
	private const PROBE_ROUNDS   = 3;
	private const PROBE_MAX_RUNS = 64;

	/** 1.4.0 複審 D3：一次檢查（check_document、check_value、recheck_stored…）靜態檢查加實際執行偵測的總時間上限（秒）。 */
	private const BUDGET_SECONDS = 5.0;

	/** 調整總時間上限的 filter（秒，大於 0）。 */
	public const BUDGET_FILTER = 'ys_mcp_shortcode_check_seconds';

	/** 1.4.0 複審 D3：一段文字送進實際執行偵測的大小上限（位元組；超過的當有發現，請拆小）。 */
	private const PROBE_MAX_BYTES = 2097152;

	/** 調整大小上限的 filter（位元組，大於 0）。 */
	public const BYTES_FILTER = 'ys_mcp_shortcode_probe_bytes';

	/** 1.4.0 複審 D3：實際執行偵測裡其他短代碼的輸出最多記幾個（同一個短代碼、同樣的屬性與內容不重跑）。 */
	private const PROBE_CACHE_MAX = 4096;

	/** 1.4.0 複審 D3：這次檢查的截止時間（microtime；null＝不在檢查裡）。 */
	private static ?float $deadline = null;

	/** 這次檢查的時間上限（秒，訊息用）。 */
	private static float $budget = self::BUDGET_SECONDS;

	/** 這次檢查已經超過時間上限。 */
	private static bool $over_budget = false;

	/** 巢狀的檢查層數（最外層開始計時）。 */
	private static int $entry_depth = 0;

	/**
	 * 1.4.0 複審 D3：進行中的實際執行偵測：攔到的（指紋 => 次數）、指紋的說明、其他短代碼的輸出、綁定帳號 ID。
	 *
	 * @var array{hits: array<string, int>, info: array<string, array{0: string, 1: string, 2: string}>, cache: array<string, array{0: string, 1: array<string, int>}>, user: int}|null
	 */
	private static ?array $probe = null;

	/** @var array<string, array> 1.4.0 複審 D3：同一個請求裡字串的實際執行偵測結果（probe_leaf()）。 */
	private static array $probe_memo = [];

	/** probe_memo 最多記幾筆（滿了清掉重記）。 */
	private const PROBE_MEMO_MAX = 512;

	/* ───────────── 檢查（YSHtmlGuard 與寫入工具用） ───────────── */

	/**
	 * 整篇內容：跟舊內容比，新出現的拒收、舊的只警告。
	 *
	 * @param string $content 要寫的內容。
	 * @param string $old     資料庫裡的舊內容（新建時空字串）。
	 * @param string $field   訊息裡的欄位名。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_document( string $content, string $old, string $field ) {
		return self::budgeted(
			static function () use ( $content, $old, $field ) {
				$new   = self::scan_document( $content );
				$split = [
					'fresh'  => [],
					'legacy' => [],
				];
				if ( [] !== $new ) {
					// 跟舊內容一字不差：全部是舊的（不用再掃一次）。
					$split = $content === $old ? [
						'fresh'  => [],
						'legacy' => $new,
					] : YSHtmlGuard::diff( $new, '' === $old ? [] : self::scan_document( $old ) );
				}
				// 1.4.0 複審 D3：最後一道，實際執行偵測（跟舊內容同樣跑出來的比）。
				$probe = self::probe_diff( [ [ '', '', $content ] ], '' === $old ? [] : [ [ [ '', '', $old ] ] ], null );
				$fresh = array_merge( $split['fresh'], $probe['fresh'] );
				$old_f = array_merge( $split['legacy'], $probe['legacy'] );
				return [] === $fresh && [] === $old_f ? [] : self::decide( $fresh, $old_f, $field );
			}
		);
	}

	/**
	 * 任意值（設定、meta、option、工具參數…）：每個字串遞迴檢查；跟舊值比，新出現的拒收、舊的只警告。
	 *
	 * @param mixed  $value 要寫的值。
	 * @param mixed  $old   舊值（沒有時 null）。
	 * @param string $field 訊息裡的欄位名。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_value( $value, $old, string $field ) {
		return self::budgeted(
			static function () use ( $value, $old, $field ) {
				$new   = self::scan_value( $value );
				$split = [
					'fresh'  => [],
					'legacy' => [],
				];
				if ( [] !== $new ) {
					$split = YSHtmlGuard::diff( $new, null === $old ? [] : self::scan_value( $old ) );
				}
				// 1.4.0 複審 D3：最後一道，實際執行偵測（每個字串照路徑跟舊值同一個路徑的比）。
				$keyed = static fn( array $leaves ): array => array_map( static fn( array $leaf ): array => [ $leaf[0], $leaf[0], $leaf[1], $leaf[2] ], $leaves );
				$probe = self::probe_diff( $keyed( self::leaves( $value ) ), null === $old ? [] : [ $keyed( self::leaves( $old ) ) ], null );
				$fresh = array_merge( $split['fresh'], $probe['fresh'] );
				$old_f = array_merge( $split['legacy'], $probe['legacy'] );
				return [] === $fresh && [] === $old_f ? [] : self::decide( $fresh, $old_f, $field );
			}
		);
	}

	/**
	 * 1.4.0 第六次審查 B1：網址欄位。給清理（esc_url_raw、sanitize_url）之後、真正要存的值：清理只把路徑之後的 [ ] 換成 %5B %5D，
	 * 帳號密碼段與主機照原樣保留（例 https://[jet_engine component=meta_field …]@example.com/，屬性之間用 U+00A0），
	 * 這種 href 放進頁面內容會被 do_shortcode 執行。看會讀資料的短代碼，也直接擋帳號密碼段或主機有方括號的網址（IPv6 位址 [::1] 照收）；
	 * 跟目前存的值比，舊的照收並警告。後者在共用的掃描（scan_url_authority）裡：已經對清理後的值跑 check_value、check_fields、
	 * check_document 的寫入點（內容模型、Rank Math 全站設定、翻譯、Elementor 元素指紋）也一起擋。
	 *
	 * @param string $clean 清理後的網址。
	 * @param string $old   目前存的網址（沒有時空字串）。
	 * @param string $path  訊息裡的欄位名。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_url( string $clean, string $old, string $path ) {
		return self::check_value( $clean, '' === $old ? null : $old, $path );
	}

	/**
	 * 1.4.0 第五次審查 F1：寫入工具的一組字串欄位（欄位名 => 要寫的值）跟目前存的值比，新的拒收、舊的照收並警告。
	 * 給沒有走 YSHtmlGuard 的寫入點用（Rank Math 標題描述、匯入的屬性與分類名稱、圖片替代文字、使用者姓名、選單名稱…）：
	 * 這些值會被巨集、動態標籤、動態欄位原樣接進會執行短代碼的地方。
	 *
	 * @param array<string, mixed>   $new   欄位 => 要寫的值。
	 * @param callable(string): mixed $old   欄位 => 目前存的值（沒有回 null）。
	 * @param string                 $field 訊息裡的欄位名。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_fields( array $new, callable $old, string $field ) {
		$olds = [];
		foreach ( array_keys( $new ) as $key ) {
			$was = $old( (string) $key );
			if ( null !== $was ) {
				$olds[ $key ] = $was;
			}
		}
		return self::check_value( $new, [] === $olds ? null : $olds, $field );
	}

	/**
	 * 存完讀回再檢查不過時回給 AI 的錯誤：還原結果放最前面，原因接在後面。
	 * 回給 AI 的訊息會被截在 500 字（YSErrorSanitizer），短代碼說明本身就接近 500 字，接在後面的還原結果會被截掉；
	 * 「沒有換回」「換回失敗」是 AI 最需要知道的，所以放前面。
	 *
	 * @param \WP_Error $error   recheck_stored() 的錯誤。
	 * @param string    $outcome 還原結果（空字串時原樣回）。
	 */
	public static function with_outcome( \WP_Error $error, string $outcome ): \WP_Error {
		$outcome = trim( $outcome );
		if ( '' === $outcome ) {
			return $error;
		}
		$out = new \WP_Error( $error->get_error_code(), '存完讀回發現新的會讀資料的短代碼，' . $outcome . '原因：' . $error->get_error_message(), $error->get_error_data() );
		$out->add_data(
			[
				'outcome' => $outcome,
				'reason'  => $error->get_error_message(),
			],
			self::OUTCOME_KEY
		);
		return $out;
	}

	/**
	 * 1.4.0 複審 D2 S4：同一次寫入有好幾份資料（例：批次上架的描述與頁籤）各自存完讀回再檢查、各自還原時，合成一個錯誤：
	 * 還原結果全部放最前面（照順序），原因接在後面，details 合在一起（最多 20 筆）。只有一個時原樣回。
	 *
	 * @param \WP_Error ...$errors recheck_stored() 或 with_outcome() 的錯誤。
	 */
	public static function combine( \WP_Error ...$errors ): \WP_Error {
		if ( 1 === count( $errors ) ) {
			return $errors[0];
		}
		$outcomes = [];
		$reasons  = [];
		$details  = [];
		foreach ( $errors as $error ) {
			$part = $error->get_error_data( self::OUTCOME_KEY );
			if ( is_array( $part ) ) {
				$outcomes[] = (string) $part['outcome'];
				$reasons[]  = (string) $part['reason'];
			} else {
				$reasons[] = $error->get_error_message();
			}
			$data = $error->get_error_data();
			foreach ( is_array( $data ) && is_array( $data['details'] ?? null ) ? $data['details'] : [] as $one ) {
				$details[] = $one;
			}
		}
		$merged = new \WP_Error( self::CODE, implode( '；', $reasons ), [ 'details' => array_slice( $details, 0, 20 ) ] );
		return [] === $outcomes ? $merged : self::with_outcome( $merged, implode( '', $outcomes ) );
	}

	/**
	 * 1.4.0 複審 D2 L7：recheck_stored() 的分組：路徑上有這些鍵的發現算「不會執行短代碼」的欄位（text），其他算會執行的（run）。
	 * 舊短代碼在標題、摘要這類不會執行的欄位，搬到內容（會執行）不算照收過。
	 *
	 * @param string[] $text_keys 不會執行短代碼的欄位鍵（例 post_title、post_excerpt）。
	 * @return callable(string): string
	 */
	public static function run_groups( array $text_keys ): callable {
		return static function ( string $path ) use ( $text_keys ): string {
			foreach ( preg_split( '/[\/|]/', $path ) ?: [] as $segment ) {
				if ( in_array( $segment, $text_keys, true ) ) {
					return 'text';
				}
			}
			return 'run';
		};
	}

	/**
	 * 1.4.0 複審 D：存完讀回實際存進資料庫的值，再檢查一次（共用）。存檔時第三方會再過濾——綁定帳號沒有 unfiltered_html 時
	 * Elementor 的 kses_post_deep、文章的 kses、JetEngine 欄位的清理、Blocksy 設定的清理、其他外掛的存檔 filter——過濾後才拼出來的
	 * 短代碼，寫入前看送出的值不一定看得到（過濾的組合會變，看過濾後樣子的檢查追不完）；這裡看的是實際存的值，以後新的變形也擋得到。
	 * 基準：寫入前的資料庫值，加上寫入前已經檢查過、照收的那份（例：複製含舊短代碼的元素，舊的照收並警告）；同一個發現取兩邊比較多的
	 * 數量，多出來的算新的。存的就是送出的那份時不用再看。有新的回 WP_Error（ys_mcp_data_shortcode），呼叫端還原，訊息後面自己補怎麼還原的。
	 * 1.4.0 複審 D1：比的是短代碼本身（名稱＋原文的指紋 sig），不分位置、不分是原文還是哪一種過濾後的樣子找到的：
	 * 存檔可能搬動位置（Elementor 把元素的文字寫進文章內容），寫入前已經檢查過的那份裡有同一個短代碼就算照收過。
	 *
	 * 1.4.0 複審 D2 L7：$group 給了就分組比（run_groups()：會執行短代碼的欄位一組、不會執行的一組）：舊短代碼只在標題、摘要這類
	 * 不會執行的欄位，存完出現在內容（會執行）就算新的。
	 *
	 * @param mixed                         $stored   存完讀回的值。
	 * @param mixed                         $before   寫入前的資料庫值（新建時 null）。
	 * @param mixed                         $intended 送出、寫入前已經檢查過的值（沒有時 null）。
	 * 1.4.0 複審 D3：三邊（存下的、寫入前的、送出的）都有、一字不差的字串（同一組）先拿掉不看（三邊數量一樣，比較結果不變）：
	 * 內容沒變的舊內容不花時間，也不會因為超過時間上限被當成可疑。剩下的靜態檢查之後再跑實際執行偵測（probe_diff()，$target 是
	 * 偵測時的 global $post），攔到的會讀資料的短代碼比寫入前與送出的多就算新的。
	 *
	 * @param string                        $field    訊息裡的欄位名。
	 * @param (callable(string): string)|null $group  發現的路徑 => 組名（null＝不分組）。
	 * @param \WP_Post|null                 $target   1.4.0 複審 D3：實際執行偵測時的 global $post（存的是哪一篇；沒有 null）。
	 */
	public static function recheck_stored( $stored, $before, $intended, string $field, ?callable $group = null, ?\WP_Post $target = null ): ?\WP_Error {
		if ( $stored === $intended ) {
			return null;
		}
		return self::budgeted(
			static function () use ( $stored, $before, $intended, $field, $group, $target ): ?\WP_Error {
				return self::recheck_body( $stored, $before, $intended, $field, $group, $target );
			}
		);
	}

	/**
	 * recheck_stored() 的本體（在時間上限裡跑）。
	 *
	 * @param mixed                           $stored   存完讀回的值。
	 * @param mixed                           $before   寫入前的資料庫值。
	 * @param mixed                           $intended 送出的值。
	 * @param string                          $field    欄位名。
	 * @param (callable(string): string)|null $group    分組。
	 * @param \WP_Post|null                   $target   偵測時的 global $post。
	 */
	private static function recheck_body( $stored, $before, $intended, string $field, ?callable $group, ?\WP_Post $target ): ?\WP_Error {
		$grp              = static fn( string $path ): string => null === $group ? '' : (string) $group( $path );
		[ $left, $bases ] = self::cancel(
			self::leaves( $stored ),
			[ null === $before ? null : self::leaves( $before ), null === $intended ? null : self::leaves( $intended ) ],
			$grp
		);
		if ( [] === $left ) {
			return null;
		}
		$found = self::scan_leaves( $left );
		$key   = static fn( array $f ): string => $grp( (string) $f['path'] ) . "\n" . $f['sig'];
		$pool  = [];
		foreach ( $bases as $side ) {
			$count = [];
			foreach ( null === $side ? [] : self::scan_leaves( $side ) as $f ) {
				$count[ $key( $f ) ] = ( $count[ $key( $f ) ] ?? 0 ) + 1;
			}
			foreach ( $count as $sig => $n ) {
				$pool[ $sig ] = max( $pool[ $sig ] ?? 0, $n );
			}
		}
		$fresh = [];
		foreach ( $found as $f ) {
			if ( ( $pool[ $key( $f ) ] ?? 0 ) > 0 ) {
				--$pool[ $key( $f ) ];
				continue;
			}
			$fresh[] = $f;
		}
		// 1.4.0 複審 D3：最後一道，實際執行偵測（同一組的鍵；寫入前與送出的取多的）。不會執行短代碼的那一組（run_groups() 的 text：
		// 標題、摘要…）照舊只有靜態檢查。
		$keyed = static fn( array $leaves ): array => array_values(
			array_filter(
				array_map( static fn( array $leaf ): array => [ $grp( $leaf[0] ), $leaf[0], $leaf[1], $leaf[2] ], $leaves ),
				static fn( array $item ): bool => 'text' !== $item[0]
			)
		);
		$probe = self::probe_diff(
			$keyed( $left ),
			array_map( static fn( $side ) => null === $side ? null : $keyed( $side ), $bases ),
			$target
		);
		$fresh = array_merge( $fresh, $probe['fresh'] );
		if ( [] === $fresh ) {
			return null;
		}
		$details = [];
		foreach ( array_slice( $fresh, 0, 20 ) as $f ) {
			$details[] = [
				'kind'      => 'shortcode',
				'field'     => $field,
				'shortcode' => $f['tag'],
				'message'   => mb_substr( self::describe_one( $f ), 0, 200 ),
			] + ( '' !== $f['path'] ? [ 'path' => mb_substr( $f['path'], 0, 120 ) ] : [] );
		}
		return new \WP_Error(
			self::CODE,
			$field . '：存檔時經過 WordPress、Elementor 或其他外掛的過濾（例如綁定帳號沒有 unfiltered_html，拿掉了某些標籤），實際存下的值出現了送出時沒有的會讀資料的短代碼：'
				. self::listing( $fresh ) . '。' . self::rule(),
			[ 'details' => $details ]
		);
	}

	/**
	 * 一份內容裡的發現（原文、拿掉區塊註解後、區塊屬性）。
	 *
	 * @param string $content 內容。
	 * @return array<int, array<string, string>>
	 */
	public static function scan_document( string $content ): array {
		return self::budgeted(
			static function () use ( $content ): array {
				$out = [];
				self::begin();
				self::scan_string( $content, '', 0, $out );
				return self::capped( $out, $content );
			}
		);
	}

	/**
	 * 任意值裡的發現（鍵：路徑＋短代碼；sig：只看短代碼，Elementor 指紋用）。
	 *
	 * @param mixed $value 值。
	 * @return array<int, array<string, string>>
	 */
	public static function scan_value( $value ): array {
		return self::budgeted(
			static function () use ( $value ): array {
				$out = [];
				self::begin();
				self::scan_tree( $value, '', 0, $out );
				return self::capped( $out, $value );
			}
		);
	}

	/**
	 * 1.4.0 複審 D3：在同一個時間上限裡跑（給一次寫入要呼叫好幾次檢查的地方用；已經在檢查裡時沿用外層的上限）。
	 * 上限照 BUDGET_FILTER（預設 5 秒）；超過時靜態檢查與實際執行偵測都把還沒看完的字串當成有發現（內容沒變才算舊的）。
	 *
	 * @param callable $fn 要跑的。
	 * @return mixed $fn 的回傳值。
	 */
	public static function with_budget( callable $fn ) {
		return self::budgeted( $fn );
	}

	/* ───────────── 時間上限（1.4.0 複審 D3） ───────────── */

	/**
	 * 最外層的檢查開始計時，巢狀的沿用；結束時清掉。
	 *
	 * @param callable $fn 要跑的。
	 * @return mixed
	 */
	private static function budgeted( callable $fn ) {
		$outer = 0 === self::$entry_depth;
		if ( $outer ) {
			$seconds           = apply_filters( self::BUDGET_FILTER, self::BUDGET_SECONDS );
			self::$budget      = is_numeric( $seconds ) && (float) $seconds > 0 ? (float) $seconds : self::BUDGET_SECONDS;
			self::$deadline    = microtime( true ) + self::$budget;
			self::$over_budget = false;
		}
		++self::$entry_depth;
		try {
			return $fn();
		} finally {
			--self::$entry_depth;
			if ( $outer ) {
				self::$deadline = null;
			}
		}
	}

	/** 這次檢查超過時間上限了沒（超過後一直是 true，直到下一次檢查開始）。 */
	private static function out_of_time(): bool {
		if ( self::$over_budget ) {
			return true;
		}
		if ( null !== self::$deadline && microtime( true ) > self::$deadline ) {
			self::$over_budget = true;
		}
		return self::$over_budget;
	}

	/**
	 * 超過時間上限時，還沒看完的字串的發現（鍵含整段文字：這段沒變才算舊的）。
	 *
	 * @param string $text 字串。
	 * @param string $path 鍵路徑。
	 * @param string $view 掃法。
	 * @return array<string, string>
	 */
	private static function budget_finding( string $text, string $path, string $view = 'budget' ): array {
		return self::finding( '?', sprintf( /* translators: %s: 秒數 */ __( '檢查超過時間上限（%s 秒）：內容太大，或標籤、實體、反斜線、包裝短代碼的組合太多，沒辦法確認；請把內容拆小，分幾次寫入', 'ys-mcp' ), self::$budget ), $text, $path, $view );
	}

	/* ───────────── 逐字串比（1.4.0 複審 D3） ───────────── */

	/**
	 * 值裡的每個字串（路徑同 scan_tree：數字索引寫 #）：[ 路徑, 字串, 太深, 深度 ]；太深的那層記成一筆（字串是它的 JSON 的 md5）。
	 *
	 * @param mixed $value 值。
	 * @return array<int, array{0: string, 1: string, 2: bool, 3: int}>
	 */
	private static function leaves( $value ): array {
		$out = [];
		self::collect_leaves( $value, '', 0, $out );
		return $out;
	}

	/**
	 * leaves() 的遞迴。
	 *
	 * @param mixed                                                 $value 值。
	 * @param string                                                $path  路徑。
	 * @param int                                                   $depth 深度。
	 * @param array<int, array{0: string, 1: string, 2: bool, 3: int}> $out   結果。
	 */
	private static function collect_leaves( $value, string $path, int $depth, array &$out ): void {
		if ( $depth > self::MAX_DEPTH ) {
			$out[] = [ $path, md5( (string) wp_json_encode( $value ) ), true, $depth ];
			return;
		}
		if ( is_string( $value ) ) {
			$out[] = [ $path, $value, false, $depth ];
			return;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return;
		}
		foreach ( $value as $key => $item ) {
			self::collect_leaves( $item, $path . '/' . ( is_int( $key ) ? '#' : (string) $key ), $depth + 1, $out );
		}
	}

	/**
	 * 一串字串的靜態發現（同 scan_value 對這些字串的結果）。
	 *
	 * @param array<int, array{0: string, 1: string, 2: bool, 3: int}> $leaves leaves()。
	 * @return array<int, array<string, string>>
	 */
	private static function scan_leaves( array $leaves ): array {
		$out = [];
		self::begin();
		foreach ( $leaves as [ $path, $text, $deep, $depth ] ) {
			if ( count( $out ) >= self::MAX_FINDINGS ) {
				break;
			}
			if ( $deep ) {
				$out[] = self::finding( '?', __( '太深，沒辦法逐一檢查', 'ys-mcp' ), $text, $path, 'd' );
				continue;
			}
			self::scan_string( $text, $path, $depth, $out );
		}
		return self::capped( $out, array_column( $leaves, 1 ) );
	}

	/**
	 * 新的一邊與每一個基準（null＝沒有這個基準）都有、同一組又一字不差的字串，拿掉同樣的份數（每邊數量一樣多，新的減基準取多的結果不變）。
	 *
	 * @param array<int, array>                       $new   leaves()（或 probe_diff 的項目：第一個是鍵、第三個是字串時另外給 $group）。
	 * @param array<int, array<int, array>|null>      $bases 基準。
	 * @param callable(string): string                $group 路徑 => 組名。
	 * @param bool                                    $item  項目是 probe_diff 的格式（[ 鍵, 路徑, 字串, 太深 ]）。
	 * @return array{0: array<int, array>, 1: array<int, array<int, array>|null>}
	 */
	private static function cancel( array $new, array $bases, callable $group, bool $item = false ): array {
		$live = array_filter( $bases, static fn( $side ): bool => null !== $side );
		if ( [] === $live || [] === $new ) {
			return [ $new, $bases ];
		}
		$key   = static fn( array $one ): string => $item
			? $one[0] . "\0" . ( empty( $one[3] ) ? 's' : 'd' ) . md5( $one[2] )
			: $group( $one[0] ) . "\0" . ( $one[2] ? 'd' : 's' ) . md5( $one[1] );
		$tally = static function ( array $list ) use ( $key ): array {
			$count = [];
			foreach ( $list as $one ) {
				$count[ $key( $one ) ] = ( $count[ $key( $one ) ] ?? 0 ) + 1;
			}
			return $count;
		};
		$drop = $tally( $new );
		foreach ( $live as $side ) {
			$have = $tally( $side );
			foreach ( $drop as $k => $n ) {
				$drop[ $k ] = min( $n, $have[ $k ] ?? 0 );
			}
		}
		$drop = array_filter( $drop );
		if ( [] === $drop ) {
			return [ $new, $bases ];
		}
		$strip = static function ( array $list ) use ( $drop, $key ): array {
			$left = $drop;
			$out  = [];
			foreach ( $list as $one ) {
				$k = $key( $one );
				if ( ( $left[ $k ] ?? 0 ) > 0 ) {
					--$left[ $k ];
					continue;
				}
				$out[] = $one;
			}
			return $out;
		};
		return [ $strip( $new ), array_map( static fn( $side ) => null === $side ? null : $strip( $side ), $bases ) ];
	}

	/**
	 * 不開放的短代碼名稱 => 原因（含 filter 加的、JetEngine 日曆會換回來的連字號寫法；不含有條件開放的 elementor-template）。
	 * 原因是原文（每次檢查都會建這份清單，不在這裡翻譯）；要顯示用 why()。
	 *
	 * @return array<string, string>
	 */
	public static function denied(): array {
		$list  = self::DENIED;
		$extra = apply_filters( self::FILTER, [] );
		foreach ( is_array( $extra ) ? $extra : [] as $tag => $why ) {
			if ( is_int( $tag ) ) {
				$tag = $why;
				$why = '';
			}
			if ( ! is_string( $tag ) || 1 !== preg_match( '/^[^<>&\/\[\]\x00-\x20=]{1,64}$/', $tag ) || isset( $list[ $tag ] ) ) {
				continue;
			}
			$list[ $tag ] = is_string( $why ) && '' !== $why ? $why : self::FILTER_WHY;
		}
		// JetEngine 日曆（decode_engine_shortcode）把 [jet-engine 換回 [jet_engine 再執行：jet-engine、jet-engine_data… 一樣不收。
		foreach ( $list as $tag => $why ) {
			if ( 0 === strpos( $tag, 'jet_engine' ) ) {
				$alias = 'jet-engine' . substr( $tag, 10 );
				if ( ! isset( $list[ $alias ] ) ) {
					$list[ $alias ] = $why . self::ALIAS_WHY;
				}
			}
		}
		return $list;
	}

	/**
	 * 給 AI 看的規則說明（錯誤訊息後半段；Elementor 的錯誤也用）。
	 */
	public static function rule(): string {
		return __( 'MCP 寫入不收會依參數讀資料的短代碼（jet_engine、jet_engine_data、jet_engine_condition、acf、elementor-element，與不公開文章的 elementor-template；不看 unfiltered_html、不能核准）：它們在前台執行時直接讀任意文章、選項頁或使用者的資料，繞過 Elementor／JetEngine 工具的資料來源規則。要顯示欄位請用 Elementor 動態標籤或 JetEngine 元件（elementor-dynamic 指引）；要照字面顯示短代碼，開頭的 [ 請寫成十六進位實體 &#x5B;（例：&#x5B;jet_engine …]；只限文字，HTML 屬性的值會解開實體再檢查）。十進位 &#91;、兩層括號 [[…]] 都不算跳脫：短代碼輸出裡的 &#91; 會被 WordPress 換回 [、[[x]] 會變成 [x]，Elementor 文字編輯器執行一次、頁面輸出又執行一次就生效；用 HTML 標籤、%xx、反斜線（\\x5b）把名稱拆開也一樣不收（檢查看存檔、解析後的樣子）；沒有閉合的開頭（例「標題 [jet_engine」「標題 [jet_e」）、結尾單獨一個 [（例「標題 [」）、開頭就是名稱（例「jet_engine component=option …]」）也不收：JetEngine 巨集、Elementor 動態標籤的 before／after 會把這段文字跟別的文字接起來，接上就是完整的短代碼。', 'ys-mcp' );
	}

	/**
	 * 被拒短代碼的原因，照目前語言（1.8.0）。filter 自己寫的原因照原文。
	 *
	 * @param string $tag  名稱。
	 * @param string $else 不在清單裡（elementor-template）時用的說明。
	 */
	private static function why( string $tag, string $else ): string {
		$raw = self::$names[ $tag ] ?? null;
		if ( null === $raw ) {
			return $else;
		}
		$base = 0 === strpos( $tag, 'jet-engine' ) ? 'jet_engine' . substr( $tag, 10 ) : '';
		if ( isset( self::$names[ $base ] ) && self::$names[ $base ] . self::ALIAS_WHY === $raw ) {
			return sprintf( /* translators: %s: 原因 */ __( '%s（JetEngine 日曆會把 [jet-engine 換回 [jet_engine 執行）', 'ys-mcp' ), self::why( $base, $else ) );
		}
		if ( self::FILTER_WHY === $raw ) {
			return __( '網站設定為會讀資料的短代碼（ys_mcp_data_shortcodes）', 'ys-mcp' );
		}
		return ( self::DENIED[ $tag ] ?? null ) === $raw ? self::denied_labels()[ $tag ] : $raw;
	}

	/**
	 * DENIED 的原因，照目前語言（1.8.0）。
	 *
	 * @return array<string, string>
	 */
	private static function denied_labels(): array {
		return [
			'jet_engine'           => __( '依參數讀任意文章的 meta（component="meta_field" 的 post_id、field）或 JetEngine 選項頁（component="option"）', 'ys-mcp' ),
			'jet_engine_data'      => __( '整個 JetEngine Dynamic Field 由屬性決定（來源、meta 鍵、object_context="current_user" 這類情境、filter callback）', 'ys-mcp' ),
			'jet_engine_condition' => __( '拿任意 meta 或使用者資料當顯示條件，內容出不出現就洩漏了資料', 'ys-mcp' ),
			'acf'                  => __( '依參數讀任意文章、選項頁（post_id="option"）或使用者（post_id="user_1"）的 ACF 欄位', 'ys-mcp' ),
			'elementor-element'    => __( '直接輸出一份 Elementor 元素資料，跳過所有元件規則', 'ys-mcp' ),
		];
	}

	/** JetEngine 區塊的原因。 */
	private static function jet_block_why(): string {
		return __( 'JetEngine 的 Gutenberg 區塊照區塊屬性直接讀欄位、listing 範本、使用者資料，MCP 不檢查區塊屬性；要顯示動態資料請用 Elementor 工具（elementor-dynamic 指引的資料來源規則）或 JetEngine 工具（選項頁、CCT、listing 範本）', 'ys-mcp' );
	}

	/** 網址的帳號密碼段或主機有方括號的原因。 */
	private static function url_why(): string {
		return __( 'esc_url、esc_url_raw 只把路徑之後的 [ ] 換成 %5B %5D，帳號密碼段與主機的方括號原樣保留（U+00A0 也留著，短代碼解析當空白），core/navigation-link 輸出前還會把 %5B %5D 解回 [ ]；這種網址放進導覽、社群連結、按鈕連結，頁面內容輸出時 href 裡的短代碼會被執行', 'ys-mcp' );
	}

	/** data-wp-context 的原因。 */
	private static function context_why(): string {
		return __( 'Interactivity API 的 data-wp-context 是 JSON 資料：互動區塊（accordion、tabs、query…）輸出時解開實體與 JSON，經 data-wp-text、data-wp-bind 寫進頁面，接著執行短代碼；MCP 不收新的（頁面上原本就有、沒改的照收）', 'ys-mcp' );
	}

	/**
	 * 一個發現的說明（錯誤、警告、Elementor 用）。
	 *
	 * @param array<string, string> $f 發現。
	 */
	public static function describe_one( array $f ): string {
		if ( 0 === strpos( $f['tag'], 'wp:' ) ) {
			return sprintf( /* translators: 1: 區塊 2: 原因 */ __( '區塊 <!-- %1$s -->（%2$s）', 'ys-mcp' ), $f['tag'], $f['why'] );
		}
		if ( self::URL_TAG === $f['tag'] ) {
			return sprintf( /* translators: 1: 網址的那一段 2: 原因 */ __( '網址的帳號密碼段或主機有方括號或 %%5B %%5D「%1$s」（%2$s）', 'ys-mcp' ), $f['text'], $f['why'] );
		}
		if ( self::CONTEXT_TAG === $f['tag'] ) {
			return sprintf( /* translators: 1: 屬性 2: 原因 */ __( 'HTML 屬性 %1$s（%2$s）', 'ys-mcp' ), $f['text'], $f['why'] );
		}
		return sprintf( /* translators: 1: 短代碼 2: 原因 3: 原文 */ __( '%1$s（%2$s）：%3$s', 'ys-mcp' ), '' === $f['tag'] ? __( '單獨的 [', 'ys-mcp' ) : '[' . $f['tag'] . ']', $f['why'], $f['text'] );
	}

	/* ───────────── 掃描 ───────────── */

	/** 這次要找的短代碼名稱。 */
	private static function begin(): void {
		self::$names = self::denied();
	}

	/**
	 * 值（陣列、物件、字串）遞迴。
	 *
	 * @param mixed                             $value 值。
	 * @param string                            $path  鍵路徑。
	 * @param int                               $depth 深度。
	 * @param array<int, array<string, string>> $out   發現。
	 */
	private static function scan_tree( $value, string $path, int $depth, array &$out ): void {
		if ( count( $out ) >= self::MAX_FINDINGS ) {
			return;
		}
		if ( $depth > self::MAX_DEPTH ) {
			$out[] = self::finding( '?', __( '太深，沒辦法逐一檢查', 'ys-mcp' ), md5( (string) wp_json_encode( $value ) ), $path, 'd' );
			return;
		}
		if ( is_string( $value ) ) {
			self::scan_string( $value, $path, $depth, $out );
			return;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return;
		}
		foreach ( $value as $key => $item ) {
			// 數字索引不算進路徑：清單裡的項目換了順序，舊的照樣算舊的。
			self::scan_tree( $item, $path . '/' . ( is_int( $key ) ? '#' : (string) $key ), $depth + 1, $out );
		}
	}

	/**
	 * 一個字串：原文；有區塊註解時再看拿掉註解後與區塊屬性；像 JSON 時解開一層再看。
	 *
	 * @param string                            $text  字串。
	 * @param string                            $path  鍵路徑。
	 * @param int                               $depth 深度。
	 * @param array<int, array<string, string>> $out   發現。
	 */
	private static function scan_string( string $text, string $path, int $depth, array &$out ): void {
		// 1.4.0 複審 D3：超過時間上限：這段整段當一個發現（這段沒變才算舊的）；看到一半超過的也補一個。
		if ( self::out_of_time() ) {
			$out[] = self::budget_finding( $text, $path );
			return;
		}
		try {
			self::scan_string_body( $text, $path, $depth, $out );
		} finally {
			if ( self::out_of_time() ) {
				$out[] = self::budget_finding( $text, $path );
			}
		}
	}

	/**
	 * scan_string() 的本體。
	 *
	 * @param string                            $text  字串。
	 * @param string                            $path  鍵路徑。
	 * @param int                               $depth 深度。
	 * @param array<int, array<string, string>> $out   發現。
	 */
	private static function scan_string_body( string $text, string $path, int $depth, array &$out ): void {
		$start = count( $out );
		// 1.4.0 第四次審查 A：開頭就是名稱的（沒有 [）也要看，放在「沒有 [ 就不用看」前面。
		self::scan_lead( $text, $path, $out );
		// 1.4.0 複審 D1：過濾的組合多到固定點展開不完，沒展開的樣子又可疑：整段當一個發現（這段沒變才算舊的），不放行。
		if ( self::views_overflow( $text ) ) {
			$out[] = self::finding( '?', sprintf( /* translators: 1: 輪數 2: 幾種 */ __( '存檔與輸出時的過濾、拆包裝組合太多（超過 %1$s 輪或 %2$s 種），保守檢查（標籤、註解、script／style、%%xx、反斜線、十進位實體、包裝短代碼反覆拿掉）之後，[ 後面接著會讀資料的短代碼名稱比逐一展開的樣子多，或檢查時正則出錯', 'ys-mcp' ), self::VIEW_ROUNDS, self::VIEW_MAX ), $text, $path, 'v' );
		}
		// 1.4.0 第五次審查：JetEngine 的 Gutenberg 區塊（屬性裡不一定有 [），也放在前面。
		if ( false !== strpos( $text, 'wp:' . self::JET_BLOCKS ) ) {
			self::scan_jet_blocks( $text, $path, $out );
		}
		// 1.4.0 第六次審查 B1：整串是網址、帳號密碼段或主機有方括號（清理後還留著，見 check_url）。
		// 1.4.0 第七次審查 X2：%5B、%5D 也算（core/navigation-link 輸出前會整串 rawurldecode）。
		// 1.4.0 補審 C：解開 HTML 實體後才有的也算（JetEngine 的網址設定先 html_entity_decode 再 esc_url_raw）。
		$decoded = false !== strpos( $text, '&' ) ? html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $text;
		$marks   = self::has_marks( $text ) || ( $decoded !== $text && self::has_marks( $decoded ) );
		if ( self::has_marks( $text ) ) {
			self::scan_url_authority( $text, $path, 'url', true, $out );
		}
		// 沒有 [ 也沒有 JSON 跳脫的 [（區塊屬性解開後會變成 [）就不用看。
		// 1.4.0 複審：實體（&#91;）與反斜線跳脫（\x5b、\133）也會變回 [，有這兩種的也要看。
		$plain = false === strpos( $text, '[' ) && false === stripos( $text, '\\u005b' ) && false === strpos( $text, '&#' ) && false === strpos( $text, '\\' );
		if ( ! $plain ) {
			self::scan_text( $text, $path, 'o', $depth, $out );
			// 1.4.0 複審 D3 B-3：名稱、方括號或實體被其他已註冊的短代碼（包裝）切開（各個包裝回傳的不一樣，拆包裝的樣子拼不出）。
			self::scan_wrapper_splits( $text, $path, 'o', $out );
			// 1.4.0 複審 C：先檢查後過濾——存檔或輸出前被過濾掉的東西可以把名稱拆開（[jet<x></x>_engine …] 過 wp_kses_post 就是
			// [jet_engine …]）；過濾後的幾種樣子也看。
			// 1.4.0 複審 D：過濾後的樣子找到的，跟這個字串已經找到的（原文、前面幾種樣子）同一個短代碼就不重複記，
			// 鍵也不分是哪一種樣子找到的（都記成 f）：舊內容裡的短代碼不會因為新內容多了一種樣子（例如多了一個標籤、反斜線、
			// 包裝短代碼，樣子的組合跟著變）而被當成新的。
			foreach ( self::filtered_views( $text ) as $filtered ) {
				$tmp = [];
				self::scan_text( $filtered, $path, 'f', $depth, $tmp );
				self::scan_wrapper_splits( $filtered, $path, 'f', $tmp );
				$out = array_merge( $out, self::fresh_only( $tmp, array_slice( $out, $start ) ) );
			}
		}
		// 1.4.0 第七次審查 X1、X2：存原值、輸出時才 esc_url 的網址（區塊的 url 屬性、Elementor 連結、Blocksy 網址鍵、區塊綁定的 meta）。
		if ( $marks ) {
			self::scan_output_url( $text, $decoded, $path, $depth, $start, $out );
		}
		// 1.4.0 補審 B：HTML 的屬性逐個取解開實體後的值再看（含 JSON），新的 data-wp-context 不收。
		if ( $depth < self::MAX_DEPTH && false !== strpos( $text, '<' ) && 1 === preg_match( '/&|\\\\|data-wp-context/i', $text ) && class_exists( '\WP_HTML_Tag_Processor' ) ) {
			self::scan_html_attrs( $text, $path, $depth, $start, $out );
		}
		// 1.4.0 第七次審查 X2：只有 %5B、%5D 的（區塊屬性裡的 url 沒有 [）也要拆區塊屬性、解 JSON 再看。
		if ( $plain && ! $marks ) {
			return;
		}
		if ( false !== strpos( $text, '<!--' ) ) {
			$segments = [];
			$strip    = YSGsBlockText::strip_delimiters( $text, $segments );
			if ( is_string( $strip ) && $strip !== $text ) {
				self::scan_text( $strip, $path, 's', $depth, $out );
			}
			$openers = is_wp_error( $strip ) ? [] : YSGsBlockText::openers( $text );
			foreach ( is_array( $openers ) ? $openers : [] as $opener ) {
				if ( is_array( $opener['attrs'] ?? null ) && [] !== $opener['attrs'] ) {
					self::scan_tree( $opener['attrs'], $path . '|wp:' . (string) $opener['name'], $depth + 1, $out );
				}
			}
		}
		$trim = ltrim( $text );
		if ( '' !== $trim && in_array( $trim[0], [ '{', '[', '"' ], true ) ) {
			$decoded = json_decode( $trim, true );
			if ( is_array( $decoded ) ) {
				self::scan_tree( $decoded, $path . '|json', $depth + 1, $out );
			} elseif ( is_string( $decoded ) && $decoded !== $text ) {
				self::scan_string( $decoded, $path . '|json', $depth + 1, $out );
			}
		}
	}

	/**
	 * 1.4.0 複審 C：文字存檔或輸出前會被過濾成的樣子（跟原文、彼此不同的才回；掃法代號 => 文字）：
	 * - k：wp_kses_post（沒有 unfiltered_html 的綁定帳號存文章內容；YS CART 描述、頁籤、WooCommerce 描述存檔前）。
	 * - t：strip_tags（標題、摘要存檔的 kses 只留很少的標籤；拿掉全部標籤涵蓋它）。
	 * - x：sanitize_textarea_field（純文字欄位：拿掉標籤、%xx 編碼，例如 YS CART 短描述）。
	 * - u：拿掉反斜線（meta、選項存檔前 wp_unslash）。
	 * - e：實體換回括號（&#91;、&#093;…）：WordPress do_shortcode 結尾的 unescape_invalid_shortcodes() 把 &#91;／&#93; 換回 [／]。
	 *   原文裡的 &#91; 執行前會先被改成 &#091;（不換回），但短代碼輸出裡的會換回（例 [caption caption="\x26#91;jet_engine …"]），
	 *   Elementor 文字編輯器先跑一次 do_shortcode，頁面輸出再跑一次就執行；原文直接寫的也一起擋（求保守）。
	 * - c：stripcslashes（短代碼屬性解析會做：caption="\x5bjet_engine …\x5d" 經 [caption] 原樣輸出就是 [jet_engine …]）。
	 * - ce、ke、kc、kce：上面幾種串起來（過 wp_kses_post 之後再換實體、再拿掉跳脫）。
	 * 原文沒有 <、%、&、反斜線、控制字元時這幾種都跟原文一樣，不用算。十六進位實體（&#x5B;）WordPress 不會換回，是照字面顯示的寫法。
	 *
	 * @param string $text 文字。
	 * @return array<string, string>
	 */
	private static function filtered_views( string $text ): array {
		$out = [];
		foreach ( self::edge_views( $text ) as $view => $one ) {
			if ( 'o' !== $view && false !== strpos( $one, '[' ) ) {
				$out[ $view ] = $one;
			}
		}
		return $out;
	}

	/**
	 * 1.4.0 第五次審查低 4：原文（o）加上 filtered_views() 那幾種過濾後的樣子（wp_kses_post、strip_tags、sanitize_textarea_field、
	 * 拿掉反斜線、stripcslashes、實體換回括號，與串起來的），跟原文、彼此相同的不重複列；不要求含「[」。
	 * 開頭是名稱（scan_lead）、動態標籤 before／after 的邊界（edge_problem）也看這一組：
	 * 「\jet_engine component=…]」拿掉反斜線、「<b></b>acf field=…]」拿掉標籤之後才是名稱開頭。
	 * 1.4.0 補審 D：站上註冊的其他短代碼（不是被拒的）換成它包住的內容（w）、換成空字串（w0）之後的樣子：核心 [caption] 沒有 caption／width
	 * 時原樣回傳包住的內容，「[jet[caption]_engine …][/caption]」第一輪跑完就是 [jet_engine …]，Elementor 文字編輯器跑一輪、
	 * 頁面輸出再跑一輪就執行；回空字串的（例 id 不存在的 [elementor-template]）一樣能把名稱的兩段接起來。
	 * 1.4.0 複審 D：這些步驟可以接著發生（存檔的 kses 拿掉標籤之後，包裝短代碼才露出來、才拆得開），所以做成有上限的固定點：
	 * 每個新樣子都再套一次每一步（拆包裝時重新找這個樣子裡的短代碼名稱），直到不再出現新的樣子，最多 VIEW_ROUNDS 輪、VIEW_MAX 個。
	 * 代號是步驟依序接起來（例 kw＝先 wp_kses_post 再拆包裝），跟以前的 ke、kc、kce 同一套寫法。
	 *
	 * @param string $text 文字。
	 * @return array<string, string>
	 */
	private static function edge_views( string $text ): array {
		// scan_string() 對同一段文字先 scan_lead() 再 filtered_views()：記住上一次的結果，wp_kses_post 不用跑兩次。
		if ( null !== self::$views_memo && self::$views_memo[0] === $text ) {
			return self::$views_memo[1];
		}
		// 1.4.0 複審 D3：超過時間上限就不再展開（呼叫端 scan_string 補一個整段的發現）；沒展開完的不記住。
		if ( self::out_of_time() ) {
			return [ 'o' => $text ];
		}
		self::$regex_failed = false;
		$out  = [ 'o' => $text ];
		$seen = [ $text => true ];
		// 1.4.0 複審 D1：先一定算以前固定的那幾種（k、t、x、u、e、c、ce、ke、kc、kce）與拆包裝（w、z），不佔固定點的額度：
		// 以前固定點的額度被 k、t、x、u 的子樣子用完時直接停，kce 這種三步的就算不到（舊版固定清單一定算）。
		$frontier = [ [ '', $text ] ];
		foreach ( self::fixed_views( $text ) as $chain => $one ) {
			if ( ! isset( $seen[ $one ] ) ) {
				$seen[ $one ]  = true;
				$out[ $chain ] = $one;
				$frontier[]    = [ $chain, $one ];
			}
		}
		// 固定點：每個樣子再套每一步，直到不再出現新的樣子；最多 VIEW_ROUNDS 輪、另外 VIEW_MAX 個。
		// 輪數用完後多看一輪（只看會不會再出現新的樣子，不加進去）；額度用完時剩下的樣子不再展開。這兩種都記成「沒展開的樣子」。
		$added = 0;
		$left  = [];
		for ( $round = 0; [] !== $frontier; $round++ ) {
			$probe = $round >= self::VIEW_ROUNDS;
			$next  = [];
			foreach ( $frontier as [ $chain, $one ] ) {
				if ( $added >= self::VIEW_MAX ) {
					$left[] = $one;
					continue;
				}
				if ( self::out_of_time() ) {
					break 2;
				}
				foreach ( self::view_steps( $one, $chain ) as $step => $result ) {
					if ( isset( $seen[ $result ] ) ) {
						continue;
					}
					$seen[ $result ] = true;
					if ( $probe || $added >= self::VIEW_MAX ) {
						$left[] = $result;
						continue;
					}
					++$added;
					$name = isset( $out[ $chain . $step ] ) ? $chain . $step . '#' . $added : $chain . $step;
					$out[ $name ] = $result;
					$next[]       = [ $chain . $step, $result ];
				}
			}
			if ( $probe ) {
				break;
			}
			$frontier = $next;
		}
		// 1.4.0 複審 D2 S2：算樣子時正則出錯（樣子少算了）也算可疑，不管額度有沒有用完。
		$over = self::$regex_failed;
		if ( ! $over && [] !== $left ) {
			$over = self::suspicious( $text, self::name_counts( $out ) );
		}
		if ( self::out_of_time() ) {
			return $out;
		}
		self::$views_memo = [ $text, $out, $over ];
		return $out;
	}

	/**
	 * 1.4.0 複審 D1、D2：已經展開的樣子裡，每個會讀資料的短代碼名稱最多出現幾次（count_names() 同一把尺；這些已經逐一檢查過，
	 * 舊內容本來就有的短代碼也在這裡，保守檢查只看比這更多的）。
	 *
	 * @param array<string, string> $views 已經展開的樣子。
	 * @return array<string, int>
	 */
	private static function name_counts( array $views ): array {
		$counts = [];
		foreach ( $views as $one ) {
			foreach ( self::count_names( $one ) as $name => $n ) {
				$counts[ $name ] = max( $counts[ $name ] ?? 0, $n );
			}
		}
		return $counts;
	}

	/** 1.4.0 複審 D2 S1：保守檢查數的名稱（被拒的名稱，加上有條件開放的 elementor-template）。 */
	private static function guard_names(): array {
		static $src = null, $names = [];
		if ( $src !== self::$names ) {
			$src   = self::$names;
			$names = array_values( array_unique( array_merge( array_map( 'strval', array_keys( self::$names ) ), [ self::TEMPLATE ] ) ) );
		}
		return $names;
	}

	/**
	 * 1.4.0 複審 D2 B1：保守檢查兩邊共用的尺。每個名稱：[ 後面接名稱的次數（前綴就算，不看名稱後面接什麼：
	 * 後面接的實體、%xx、控制字元被拿掉之後還是同一個），字串開頭就是名稱加屬性（lead_name）再算一次。
	 *
	 * @param string $text 文字。
	 * @return array<string, int>
	 */
	private static function count_names( string $text ): array {
		$names = self::guard_names();
		$out   = [];
		if ( false !== strpos( $text, '[' ) ) {
			foreach ( $names as $name ) {
				$n = substr_count( $text, '[' . $name );
				if ( $n > 0 ) {
					$out[ $name ] = $n;
				}
			}
		}
		$lead = self::lead_name( ltrim( $text ), $names );
		if ( null !== $lead ) {
			$out[ $lead ] = ( $out[ $lead ] ?? 0 ) + 1;
		}
		return $out;
	}

	/**
	 * 1.4.0 複審 D2 B1：保守檢查拿掉一段（$whole 換成 $left）時，被拿掉的名稱照樣算進 $kept（[ 加名稱的次數差）。
	 * 片段裡的名稱可能被反斜線、控制字元、%xx、十進位實體隔開（別的過濾先拿掉它們才拼得起來，例如 kses 先拿掉控制字元再看標籤），
	 * 所以片段也用 fragment_forms() 那幾種洗過的樣子各數一次，取最多。
	 *
	 * @param string             $whole 整段。
	 * @param string             $left  換成的文字。
	 * @param array<string, int> $kept  被拿掉的名稱次數（就地加）。
	 */
	private static function count_removed( string $whole, string $left, array &$kept ): void {
		if ( false === strpos( $whole, '[' ) && false === strpos( $whole, '\\' ) && false === strpos( $whole, '&#' ) && false === stripos( $whole, '%5b' ) ) {
			return;
		}
		$wholes = self::fragment_forms( $whole );
		$lefts  = self::fragment_forms( $left );
		foreach ( self::guard_names() as $name ) {
			$n = 0;
			foreach ( $wholes as $i => $one ) {
				$n = max( $n, substr_count( $one, '[' . $name ) - substr_count( $lefts[ $i ], '[' . $name ) );
			}
			if ( $n > 0 ) {
				$kept[ $name ] = ( $kept[ $name ] ?? 0 ) + $n;
			}
		}
	}

	/**
	 * 1.4.0 複審 D2 B1：被拿掉的片段數名稱時用的幾種樣子（固定四個，順序固定）：原樣；十進位實體與跳脫換括號、拿掉控制字元之後，
	 * 再 %5b／%5d 換括號、刪其他 %xx、拿掉全部反斜線；同上但最後改 stripcslashes；同上但 %xx 全部刪掉。正則出錯記在 $norm_failed。
	 *
	 * @param string $text 片段。
	 * @return string[]
	 */
	private static function fragment_forms( string $text ): array {
		if ( '' === $text ) {
			return array_fill( 0, 12, '' );
		}
		// 1.4.0 複審 D3 B-1：片段先拿掉控制字元、註解的開頭結尾與標籤（kses 的切法、strip_tags 的切法各一種）再洗一次：
		// 樣子那邊 kses 會把註解裡的標籤拿掉（「<!-- [jet<x>_enginex -->」變成「[jet_enginex」，數到名稱開頭），這邊也要數到，兩邊才同一把尺。
		$forms = self::fragment_base( $text );
		$bare  = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text );
		foreach ( [ self::KSES_TAG, self::STRIP_TAG ] as $regex ) {
			$strip = null === $bare ? null : preg_replace( [ '/<!--|-->/', $regex ], '', $bare );
			if ( null === $strip ) {
				self::$norm_failed = true;
				$strip             = $text;
			}
			$forms = array_merge( $forms, self::fragment_base( $strip ) );
		}
		return $forms;
	}

	/**
	 * fragment_forms() 的四種洗法（原樣；換括號、拿掉控制字元、%5b 換括號刪其他 %xx、拿掉反斜線；同上但 stripcslashes；同上但 %xx 全刪）。
	 *
	 * @param string $text 片段。
	 * @return string[]
	 */
	private static function fragment_base( string $text ): array {
		if ( '' === $text ) {
			return [ '', '', '', '' ];
		}
		$base = preg_replace( [ '/&#0*91;|\\\\+(?:x5b|0*133|u005b)/i', '/&#0*93;|\\\\+(?:x5d|0*135|u005d)/i', '/[\x00-\x08\x0B\x0C\x0E-\x1F]/' ], [ '[', ']', '' ], $text );
		$pct  = null === $base ? null : preg_replace( [ '/%5b/i', '/%5d/i', '/%[0-9a-f]{2}/i' ], [ '[', ']', '' ], $base );
		$cut  = null === $base ? null : preg_replace( '/%[0-9a-f]{2}/i', '', $base );
		$cs   = null === $pct ? null : preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', stripcslashes( $pct ) );
		if ( null === $pct || null === $cut || null === $cs ) {
			self::$norm_failed = true;
			return [ $text, $text, $text, $text ];
		}
		return [ $text, str_replace( '\\', '', $pct ), $cs, str_replace( '\\', '', $cut ) ];
	}

	/**
	 * 1.4.0 複審 D1：以前固定算的那幾種樣子（k、t、x、u、e、c、ce、ke、kc、kce，有其他已註冊的短代碼時加 w、z），寫法跟 1.4.0 補審 D 一樣
	 * （k 直接跑 wp_kses_post，不用 kses_view() 的省時判斷）。跟原文一樣的不回。
	 *
	 * @param string $text 文字。
	 * @return array<string, string>
	 */
	private static function fixed_views( string $text ): array {
		$views = [];
		if ( 1 === preg_match( '/[<>%&\\\\\x00-\x08\x0B\x0C\x0E-\x1F]/', $text ) ) {
			$kses  = (string) wp_kses_post( $text );
			$slash = stripcslashes( $text );
			$kc    = stripcslashes( $kses );
			$views = [
				'k'   => $kses,
				't'   => strip_tags( $text ), // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- 要的是單純拿掉標籤（不 trim、不拿掉 script 內容）。
				'x'   => sanitize_textarea_field( $text ),
				'u'   => stripslashes( $text ),
				'e'   => self::unescape_brackets( $text ),
				'c'   => $slash,
				'ce'  => self::unescape_brackets( $slash ),
				'ke'  => self::unescape_brackets( $kses ),
				'kc'  => $kc,
				'kce' => self::unescape_brackets( $kc ),
			];
		}
		$others = self::other_tags( $text );
		if ( [] !== $others ) {
			$views += self::wrap_views( $text, $others );
		}
		return array_filter( $views, static fn( string $one ): bool => $one !== $text );
	}

	/**
	 * 1.4.0 複審 D3 B-2：拆包裝的樣子，每一輪各一個（w、w2、w3：換成包住的內容；z、z2、z3：換成空字串）。
	 *
	 * @param string   $text   文字。
	 * @param string[] $others 第一輪的其他已註冊短代碼。
	 * @return array<string, string>
	 */
	private static function wrap_views( string $text, array $others ): array {
		$out = [];
		foreach ( [ 'w' => true, 'z' => false ] as $step => $keep ) {
			foreach ( self::unwrap_rounds( $text, $others, $keep ) as $i => $one ) {
				$out[ 0 === $i ? $step : $step . ( $i + 1 ) ] = $one;
			}
		}
		return $out;
	}

	/**
	 * 1.4.0 複審 D1：edge_views() 的固定點用完輪數或額度時，還有沒展開、又可疑的樣子（這段文字要整段拒收）。
	 *
	 * @param string $text 文字。
	 */
	private static function views_overflow( string $text ): bool {
		self::edge_views( $text );
		return null !== self::$views_memo && self::$views_memo[0] === $text && ! empty( self::$views_memo[2] );
	}

	/**
	 * 1.4.0 複審 D1、D2：edge_views() 用完輪數或額度時的保守檢查（可疑的整段拒收）。
	 * 對原文（不是個別沒展開的樣子：原文反覆拿到底，涵蓋從它展開出來的樣子）把過濾與拆包裝會拿掉的東西反覆拿掉直到不再變，
	 * 會讀資料的短代碼名稱（含 elementor-template）比已經展開的樣子多就算可疑。
	 * 1.4.0 複審 D2 B1：同一把尺——兩邊都用 count_names() 數，而且拿掉的片段（標籤與它的屬性、註解、script／style、包裝短代碼的
	 * 屬性或整段）裡的名稱照樣算（count_removed()）：舊內容放在標籤屬性、註解、包裝短代碼裡的舊短代碼不會因為被拿掉，
	 * 讓出名額給只在深層樣子才拼得出的同名新短代碼。
	 * 1.4.0 複審 D2 S1：每一趟的步驟涵蓋 view_steps()，有分歧的步驟兩種都算（只算這段文字用得到的組合，normalize_once() 回報）：
	 * - 標籤：kses 的切法（KSES_TAG）或 strip_tags 的切法（STRIP_TAG，引號裡的 > 不算結尾）；
	 * - script、style：只拿掉標籤，或連內容整段拿掉（sanitize_textarea_field 的 wp_strip_all_tags）；
	 * - %xx：%5b、%5d 換成括號再刪其他的，或全部刪掉（sanitize_textarea_field）；
	 * - 反斜線：全部拿掉，或 stripcslashes；
	 * - 其他已註冊的短代碼：wrap() 換成包住的內容，或整段（自閉合與包夾）拿掉；排在每一趟的最後，或最前面（標籤、註解裡的包裝短代碼先拆）。
	 * 十進位實體 &#91;、&#93; 換成括號；十六進位實體（&#x5B;）不換也不刪（S7：WordPress 不會換回，是 rule() 教 AI 照字面顯示的寫法）。
	 * S2：任何一步正則出錯、NORM_PASSES 趟還不收斂都算可疑。S3：結果依文字的 md5 記住。
	 *
	 * @param string             $text  原文。
	 * @param array<string, int> $known 已經展開的樣子（name_counts()）。
	 */
	private static function suspicious( string $text, array $known ): bool {
		$counts = self::normalized_counts( $text );
		if ( null === $counts ) {
			return true;
		}
		foreach ( $counts as $name => $n ) {
			if ( $n > ( $known[ $name ] ?? 0 ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 1.4.0 複審 D2：保守檢查每個名稱最多幾次（各種組合取最多）；正則出錯或不收斂回 null。
	 *
	 * @param string $text 原文。
	 * @return array<string, int>|null
	 */
	private static function normalized_counts( string $text ): ?array {
		$memo = md5( $text ) . md5( implode( "\n", self::guard_names() ) );
		if ( array_key_exists( $memo, self::$norm_memo ) ) {
			return self::$norm_memo[ $memo ];
		}
		$dims  = [];
		$done  = [];
		$todo  = [ [] ];
		$total = [];
		while ( [] !== $todo ) {
			// 1.4.0 複審 D3：超過時間上限算可疑（不記住）。
			if ( self::out_of_time() ) {
				return null;
			}
			$alt = array_shift( $todo );
			ksort( $alt );
			$id = implode( ',', array_keys( $alt ) );
			if ( isset( $done[ $id ] ) ) {
				continue;
			}
			$done[ $id ] = true;
			$touched     = [];
			$counts      = self::normalize_once( $text, $alt, $touched );
			if ( null === $counts ) {
				$total = null;
				break;
			}
			foreach ( $counts as $name => $n ) {
				$total[ $name ] = max( $total[ $name ] ?? 0, $n );
			}
			// 這一種跑到的分歧步驟有新的：所有分歧步驟的組合重新排（跑過的跳過）。
			if ( [] !== array_diff_key( $touched, $dims ) ) {
				$dims += $touched;
				$todo  = [ [] ];
				foreach ( array_keys( $dims ) as $dim ) {
					foreach ( $todo as $one ) {
						$todo[] = $one + [ $dim => true ];
					}
				}
			}
		}
		if ( self::out_of_time() ) {
			return null;
		}
		if ( count( self::$norm_memo ) >= self::NORM_MEMO_MAX ) {
			self::$norm_memo = [];
		}
		self::$norm_memo[ $memo ] = $total;
		return $total;
	}

	/**
	 * 1.4.0 複審 D2：保守檢查的一種組合：反覆拿到不再變，回每個名稱的次數（剩下的加上被拿掉的）；正則出錯或不收斂回 null。
	 * 每一趟依序：（wrapfirst 時先拆包裝）實體與跳脫換括號 → %xx → 控制字元 → 註解、script／style、標籤 → 反斜線 → （拆包裝）。
	 * $touched 帶回這段文字在哪些分歧步驟上兩種做法可能不同（strip、block、pct、cslash、drop、wrapfirst）。
	 *
	 * @param string              $text    原文。
	 * @param array<string, true> $alt     這一種要用另一種做法的分歧步驟。
	 * @param array<string, true> $touched 用得到的分歧步驟（就地加）。
	 * @return array<string, int>|null
	 */
	private static function normalize_once( string $text, array $alt, array &$touched ): ?array {
		$kept              = [];
		$one               = $text;
		self::$norm_failed = false;
		for ( $pass = 0; $pass < self::NORM_PASSES; $pass++ ) {
			if ( self::out_of_time() ) {
				return null;
			}
			$prev = $one;
			// 拆包裝要不要排在每一趟的最前面（標籤、註解裡的包裝短代碼先拆開，再拿掉標籤；真的過濾可能先 w 後 t）。
			if ( isset( $alt['wrapfirst'] ) ) {
				$one = self::norm_wrap( $one, $alt, $kept, $touched );
				if ( null === $one ) {
					return null;
				}
			}
			// 十進位實體、反斜線跳脫換成括號（十六進位實體不換）。
			if ( false !== strpos( $one, '&#' ) || false !== strpos( $one, '\\' ) ) {
				$one = preg_replace( [ '/&#0*91;|\\\\+(?:x5b|0*133|u005b)/i', '/&#0*93;|\\\\+(?:x5d|0*135|u005d)/i' ], [ '[', ']' ], $one );
				if ( null === $one ) {
					return null;
				}
			}
			if ( false !== strpos( $one, '%' ) ) {
				$pct = preg_match( '/%5[bd]/i', $one );
				if ( false === $pct ) {
					return null;
				}
				if ( 1 === $pct ) {
					$touched['pct'] = true;
					$one            = isset( $alt['pct'] ) ? $one : preg_replace( [ '/%5b/i', '/%5d/i' ], [ '[', ']' ], $one );
				}
				$one = null === $one ? null : preg_replace( '/%[0-9a-f]{2}/i', '', $one );
				if ( null === $one ) {
					return null;
				}
			}
			// 控制字元排在標籤前面（wp_kses 先 wp_kses_no_null 再切標籤：標籤屬性裡被控制字元隔開的名稱會先接起來）。
			$one = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $one );
			if ( null === $one ) {
				return null;
			}
			if ( false !== strpos( $one, '<' ) ) {
				// 標籤、註解裡有包裝短代碼時，先拆或後拆結果不同：兩種順序都算。
				if ( ! isset( $alt['wrapfirst'] ) && false !== strpos( $one, '[' ) ) {
					self::$regex_failed = false;
					if ( [] !== self::other_tags( $one ) ) {
						$touched['wrapfirst'] = true;
					}
					if ( self::$regex_failed ) {
						return null;
					}
				}
				$one = self::drop_counted( '/<!--.*?(?:-->|\z)/s', $one, $kept );
				if ( null !== $one && 1 === preg_match( '/<\s*(?:script|style)/i', $one ) ) {
					$touched['block'] = true;
					if ( isset( $alt['block'] ) ) {
						$one = self::drop_counted( '@<(script|style)[^>]*?>.*?</\1>@si', $one, $kept );
					}
				}
				$quote = null === $one ? false : preg_match( self::QUOTE_TAG, $one );
				if ( false === $quote ) {
					return null;
				}
				if ( 1 === $quote ) {
					$touched['strip'] = true;
				}
				$one = self::drop_counted( isset( $alt['strip'] ) ? self::STRIP_TAG : self::KSES_TAG, $one, $kept );
				if ( null === $one ) {
					return null;
				}
			}
			if ( false !== strpos( $one, '\\' ) ) {
				$touched['cslash'] = true;
				$one               = isset( $alt['cslash'] ) ? stripcslashes( $one ) : str_replace( '\\', '', $one );
				// stripcslashes 可能換出控制字元（\0、\x01…）。
				$one = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $one );
				if ( null === $one ) {
					return null;
				}
			}
			if ( ! isset( $alt['wrapfirst'] ) ) {
				$one = self::norm_wrap( $one, $alt, $kept, $touched );
				if ( null === $one ) {
					return null;
				}
			}
			if ( self::$norm_failed ) {
				return null;
			}
			if ( $one === $prev ) {
				$counts = self::count_names( $one );
				foreach ( $kept as $name => $n ) {
					$counts[ $name ] = ( $counts[ $name ] ?? 0 ) + $n;
				}
				return $counts;
			}
		}
		return null;
	}

	/**
	 * 1.4.0 複審 D2：保守檢查的拆包裝一步（其他已註冊的短代碼換成包住的內容，或 drop 時整段拿掉）。正則出錯回 null。
	 *
	 * @param string              $one     文字。
	 * @param array<string, true> $alt     這一種要用另一種做法的分歧步驟。
	 * @param array<string, int>  $kept    被拿掉的名稱次數（就地加）。
	 * @param array<string, true> $touched 用得到的分歧步驟（就地加）。
	 */
	private static function norm_wrap( string $one, array $alt, array &$kept, array &$touched ): ?string {
		self::$regex_failed = false;
		$others             = self::other_tags( $one );
		if ( self::$regex_failed ) {
			return null;
		}
		if ( [] === $others ) {
			return $one;
		}
		$next = self::wrap( $one, $others, ! isset( $alt['drop'] ), $kept );
		if ( null !== $next && $next !== $one ) {
			$touched['drop'] = true;
		}
		return $next;
	}

	/**
	 * 1.4.0 複審 D2 B1：整段拿掉符合的片段，片段裡的名稱算進 $kept。正則出錯回 null。
	 *
	 * @param string             $regex 正則。
	 * @param string             $text  文字。
	 * @param array<string, int> $kept  被拿掉的名稱次數（就地加）。
	 */
	private static function drop_counted( string $regex, string $text, array &$kept ): ?string {
		return preg_replace_callback(
			$regex,
			static function ( array $m ) use ( &$kept ): string {
				self::count_removed( $m[0], '', $kept );
				return '';
			},
			$text
		);
	}

	/**
	 * edge_views() 的一步：一段文字套每一種過濾或拆包裝之後的樣子（跟這段文字一樣的不回）。只算可能有變化的
	 * （沒有 <、>、%、&、反斜線、控制字元不用過濾，沒有反斜線不用拿跳脫、沒有 &# 不用換實體、沒有其他已註冊的短代碼不用拆包裝），
	 * 同一步不連續套兩次。
	 * - k：wp_kses_post；t：strip_tags；x：sanitize_textarea_field；u：stripslashes；c：stripcslashes；e：&#91;／&#93; 換回括號；
	 * - w：其他已註冊短代碼換成包住的內容；z：換成空字串（以前叫 w0）。
	 *
	 * @param string $text 文字。
	 * @param string $from 這段文字是哪幾步來的（同一步不連續套）。
	 * @return array<string, string>
	 */
	private static function view_steps( string $text, string $from ): array {
		$last   = '' === $from ? '' : substr( $from, -1 );
		$steps  = [];
		$filter = 1 === preg_match( '/[<>%&\\\\\x00-\x08\x0B\x0C\x0E-\x1F]/', $text );
		if ( $filter && 'k' !== $last ) {
			$steps['k'] = static fn( string $s ): string => self::kses_view( $s );
		}
		if ( $filter && 't' !== $last ) {
			$steps['t'] = static fn( string $s ): string => strip_tags( $s ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- 要的是單純拿掉標籤（不 trim、不拿掉 script 內容）。
		}
		if ( $filter && 'x' !== $last ) {
			$steps['x'] = static fn( string $s ): string => sanitize_textarea_field( $s );
		}
		if ( false !== strpos( $text, '\\' ) ) {
			if ( 'u' !== $last ) {
				$steps['u'] = static fn( string $s ): string => stripslashes( $s );
			}
			if ( 'c' !== $last ) {
				$steps['c'] = static fn( string $s ): string => stripcslashes( $s );
			}
		}
		if ( false !== strpos( $text, '&#' ) && 'e' !== $last ) {
			$steps['e'] = static fn( string $s ): string => self::unescape_brackets( $s );
		}
		$out = [];
		foreach ( $steps as $step => $fn ) {
			$result = $fn( $text );
			if ( $result !== $text ) {
				$out[ $step ] = $result;
			}
		}
		// 1.4.0 複審 D3 B-2：拆包裝每一輪各算一個樣子（每一輪照當下的文字重找名稱）。
		$others = self::other_tags( $text );
		if ( [] !== $others ) {
			foreach ( self::wrap_views( $text, $others ) as $step => $result ) {
				if ( $result !== $text ) {
					$out[ $step ] = $result;
				}
			}
		}
		return $out;
	}

	/**
	 * 1.4.0 複審 D：固定點裡的 wp_kses_post。kses 逐個標籤（含 HTML 註解、區塊註解、單獨的 >）處理：一段文字的每個標籤都在之前
	 * 整段 kses 不會改的文字裡出現過（記在 $kses_stable），又沒有 kses 會整段刪的東西（控制字元、\0、&{…}）時，kses 對它只會換實體寫法
	 * （不刪字、不產生方括號），直接當作沒變、不再跑（大內容每次 kses 約 0.1 秒，固定點裡會跑很多次）。
	 * pre_kses 只有核心的 wp_pre_kses_less_than、wp_pre_kses_block_attributes 時才這樣省；有其他外掛的就每次都跑。
	 *
	 * @param string $text 文字。
	 */
	private static function kses_view( string $text ): string {
		$tokens = null;
		if ( self::kses_core_only() && 1 !== preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F]|\\\\+0|&\s*\{/', $text ) && false !== preg_match_all( self::KSES_TOKEN, $text, $m ) ) {
			$tokens = array_keys( array_flip( $m[0] ) );
			if ( [] === array_diff_key( array_flip( $tokens ), self::$kses_stable ) ) {
				return $text;
			}
		}
		$out = (string) wp_kses_post( $text );
		if ( $out === $text && null !== $tokens && count( self::$kses_stable ) < self::KSES_STABLE_MAX ) {
			self::$kses_stable += array_fill_keys( $tokens, true );
		}
		return $out;
	}

	/** pre_kses 只有核心的兩個 callback（kses_view 才能逐個標籤省）。 */
	private static function kses_core_only(): bool {
		global $wp_filter;
		if ( ! isset( $wp_filter['pre_kses'] ) || ! $wp_filter['pre_kses'] instanceof \WP_Hook ) {
			return true;
		}
		foreach ( $wp_filter['pre_kses']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( ! is_string( $callback['function'] ?? null ) || ! in_array( $callback['function'], [ 'wp_pre_kses_less_than', 'wp_pre_kses_block_attributes' ], true ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * 1.4.0 補審 D：文字裡出現、站上有註冊、又不是被拒的短代碼名稱（照 do_shortcode 取名稱的寫法）。
	 *
	 * @param string $text 文字。
	 * @return string[]
	 */
	private static function other_tags( string $text ): array {
		global $shortcode_tags;
		if ( false === strpos( $text, '[' ) || false === strpos( $text, ']' ) || ! is_array( $shortcode_tags ) || [] === $shortcode_tags ) {
			return [];
		}
		$found = preg_match_all( '@\[([^<>&/\[\]\x00-\x20=]++)@', $text, $m );
		if ( false === $found ) {
			self::$regex_failed = true;
		}
		if ( 1 > (int) $found ) {
			return [];
		}
		$tags = array_intersect( array_keys( $shortcode_tags ), $m[1] );
		return array_values( array_diff( $tags, array_keys( self::$names ) ) );
	}

	/**
	 * 1.4.0 補審 D：把這些短代碼換成包住的內容（$keep）或空字串，最多換三輪（換完可能又拼出別的）。[[x]] 照 WordPress 換成 [x]，
	 * 只有一邊多的括號照 WordPress 留著（1.4.0 複審 D2，見 wrap()）。
	 *
	 * @param string   $text 文字。
	 * @param string[] $tags 短代碼名稱。
	 * @param bool     $keep 換成包住的內容（false＝空字串）。
	 */
	private static function unwrap( string $text, array $tags, bool $keep ): string {
		$rounds = self::unwrap_rounds( $text, $tags, $keep );
		return [] === $rounds ? $text : (string) end( $rounds );
	}

	/**
	 * 1.4.0 複審 D3 B-2：拆包裝每一輪的結果（跟前一輪不同的才有；每一輪照當下的文字重找名稱，同 WordPress 每次 do_shortcode）。
	 * 每一輪的結果各自當一個樣子：中間那一輪拼出的被拒短代碼，在 WordPress 是那一次 do_shortcode 就執行，下一輪拆包裝可能把它吞掉。
	 *
	 * @param string   $text 文字。
	 * @param string[] $tags 第一輪的短代碼名稱。
	 * @param bool     $keep 換成包住的內容（false＝空字串）。
	 * @return string[]
	 */
	private static function unwrap_rounds( string $text, array $tags, bool $keep ): array {
		$kept   = null;
		$rounds = [];
		$out    = self::wrap( $text, $tags, $keep, $kept, $rounds );
		if ( null === $out ) {
			self::$regex_failed = true; // 1.4.0 複審 D2 S2：拆不開（正則出錯）時這個樣子少算了，edge_views 當可疑。
			return [];
		}
		return $rounds;
	}

	/**
	 * 1.4.0 複審 D2：unwrap() 的本體，照 get_shortcode_regex()＋do_shortcode_tag() 的結果，最多換三輪（換完可能又拼出別的）：
	 * - [[x]] 換成 [x]；只有一邊多一個括號時，do_shortcode_tag() 把那個括號留在輸出前後（$m[1]、$m[6]），這裡也留（「[[包裝]名稱…]」
	 *   拆完是「[名稱…]」）。
	 * - 包夾的內容到這個名稱下一個 [/名稱] 為止；自閉合（/]）沒有內容。
	 * - S3：不用一條正則找開頭加結尾（get_shortcode_regex 每個開頭都往後找結尾，沒有結尾的開頭多又長時是開頭數×長度）：
	 *   開頭用一條正則找（屬性段佔有式），結尾位置事先依名稱列好、照順序往後走，整段是線性的。
	 * - B1：$kept 不是 null 時，被拿掉的部分（屬性、整段）裡的名稱算進去（保守檢查用）。
	 * - 1.4.0 複審 D3 B-2：第二輪起照當下的文字重找名稱（other_tags；WordPress 每次 do_shortcode 都重找，第一輪拆完留下的「[包裝"…」
	 *   下一次 WordPress 不認得是包裝，不能再拆）；每一輪的結果記在 $rounds。
	 * 正則出錯回 null。
	 *
	 * @param string                  $text   文字。
	 * @param string[]                $tags   第一輪的短代碼名稱。
	 * @param bool                    $keep   換成包住的內容（false＝空字串）。
	 * @param array<string, int>|null $kept   被拿掉的名稱次數（就地加；null＝不數）。
	 * @param string[]|null           $rounds 每一輪的結果（跟前一輪不同的才記）。
	 */
	private static function wrap( string $text, array $tags, bool $keep, ?array &$kept, ?array &$rounds = null ): ?string {
		for ( $i = 0; $i < 3; $i++ ) {
			if ( $i > 0 ) {
				$failed             = self::$regex_failed;
				self::$regex_failed = false;
				$tags               = self::other_tags( $text );
				$broken             = self::$regex_failed;
				self::$regex_failed = $failed || $broken;
				if ( $broken ) {
					return null;
				}
			}
			if ( [] === $tags ) {
				break;
			}
			$names = implode( '|', array_map( static fn( string $tag ): string => preg_quote( $tag, '/' ), $tags ) );
			$open  = '/\[(\[?)(' . $names . ')(?![\w-])[^\]\/]*+(?:\/(?!\])[^\]\/]*+)*+(\/?)\]/';
			$found = preg_match_all( $open, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
			if ( false === $found ) {
				return null;
			}
			if ( 0 === $found ) {
				break;
			}
			// 每個名稱的 [/名稱] 位置（由前到後），與目前走到第幾個。
			$closers = [];
			$at      = [];
			foreach ( $tags as $tag ) {
				$needle = '[/' . $tag . ']';
				$list   = [];
				for ( $pos = strpos( $text, $needle ); false !== $pos; $pos = strpos( $text, $needle, $pos + 1 ) ) {
					$list[] = $pos;
				}
				$closers[ $tag ] = $list;
				$at[ $tag ]      = 0;
			}
			$out    = '';
			$cursor = 0;
			$len    = strlen( $text );
			foreach ( $m as $one ) {
				$start = $one[0][1];
				if ( $start < $cursor ) {
					continue; // 在前一個包夾的內容裡（這一輪不拆，下一輪拆）。
				}
				$tag  = $one[2][0];
				$end  = $start + strlen( $one[0][0] );
				$body = '';
				if ( '/' !== $one[3][0] ) {
					$list = $closers[ $tag ];
					$k    = $at[ $tag ];
					while ( isset( $list[ $k ] ) && $list[ $k ] < $end ) {
						++$k;
					}
					$at[ $tag ] = $k;
					if ( isset( $list[ $k ] ) ) {
						$body = substr( $text, $end, $list[ $k ] - $end );
						$end  = $list[ $k ] + strlen( $tag ) + 3;
					}
				}
				$lb = $one[1][0];
				$rb = $end < $len && ']' === $text[ $end ] ? ']' : '';
				if ( '' !== $rb ) {
					++$end;
				}
				$whole = substr( $text, $start, $end - $start );
				$rep   = '[' === $lb && ']' === $rb ? substr( $whole, 1, -1 ) : $lb . ( $keep ? $body : '' ) . $rb;
				if ( null !== $kept ) {
					self::count_removed( $whole, $rep, $kept );
				}
				$out   .= substr( $text, $cursor, $start - $cursor ) . $rep;
				$cursor = $end;
			}
			$next = $out . substr( $text, $cursor );
			if ( $next === $text ) {
				break;
			}
			$text = $next;
			if ( null !== $rounds ) {
				$rounds[] = $text;
			}
		}
		return $text;
	}

	/**
	 * 十進位實體 &#91;、&#93;（可以多寫幾個 0）換回 [、]（WordPress unescape_invalid_shortcodes() 換的是 &#91;／&#93;，多換前導 0 的寫法求保守）。
	 * 1.4.0 複審 D2 S2：正則出錯時原樣回（以前回空字串），記成正則出錯。
	 *
	 * @param string $text 文字。
	 */
	public static function unescape_brackets( string $text ): string {
		if ( false === strpos( $text, '&#' ) ) {
			return $text;
		}
		$out = preg_replace( [ '/&#0*91;/', '/&#0*93;/' ], [ '[', ']' ], $text );
		if ( null === $out ) {
			self::$regex_failed = true;
			return $text;
		}
		return $out;
	}

	/**
	 * 一段文字裡的短代碼（照 WordPress 的短代碼正則；包起來的內容再掃）。
	 *
	 * @param string                            $text  文字。
	 * @param string                            $path  鍵路徑。
	 * @param string                            $view  掃法（o＝原文、s＝拿掉區塊註解後）。
	 * @param int                               $depth 深度。
	 * @param array<int, array<string, string>> $out   發現。
	 */
	private static function scan_text( string $text, string $path, string $view, int $depth, array &$out ): void {
		if ( false === strpos( $text, '[' ) || count( $out ) >= self::MAX_FINDINGS ) {
			return;
		}
		if ( $depth > self::MAX_DEPTH ) {
			$out[] = self::finding( '?', __( '短代碼包太多層，沒辦法逐一檢查', 'ys-mcp' ), $text, $path, $view );
			return;
		}
		// 1.4.0 複審：第一輪只用被拒的名稱對全文。以前 elementor-tag、elementor-template 跟被拒的名稱放在同一個正則裡，
		// 「[elementor-tag [jet_engine …]」整段被對成 elementor-tag（被拒的短代碼變成它的屬性）；網站沒註冊 elementor-tag 時，
		// WordPress 跳過它、照樣執行裡面的 [jet_engine …]。分開對，任何包裝都吞不掉。
		$found = preg_match_all( '/' . get_shortcode_regex( array_keys( self::$names ) ) . '/', $text, $m, PREG_SET_ORDER );
		if ( false === $found ) {
			// 正則跑不完（很長的內容）：當作有發現，鍵含整段文字（沒變才算舊的）。
			$out[] = self::finding( '?', __( '內容太大，沒辦法檢查短代碼', 'ys-mcp' ), $text, $path, $view );
			return;
		}
		foreach ( $m as $one ) {
			// 1.4.0 複審 A：[[tag]] 不再當跳脫。Elementor 文字編輯器先 do_shortcode 一次把 [[x]] 變 [x]，輸出再進 the_content
			// （priority 11 的 do_shortcode）就執行；舊內容本來就有的照指紋照收。照字面顯示請寫 &#x5B;。
			$tag   = (string) $one[2];
			$out[] = self::finding( $tag, self::why( $tag, __( '會讀資料', 'ys-mcp' ) ), $one[0], $path, $view );
			if ( isset( $one[5] ) && '' !== $one[5] ) {
				self::scan_text( (string) $one[5], $path, $view, $depth + 1, $out );
			}
		}
		// 第二輪：elementor-template（id 要公開或能編輯）、elementor-tag（解開 settings）；屬性與包起來的內容再掃一次（巢狀的包裝）。
		$found = preg_match_all( '/' . get_shortcode_regex( [ self::TEMPLATE, self::TAG ] ) . '/', $text, $m, PREG_SET_ORDER );
		if ( false === $found ) {
			$out[] = self::finding( '?', __( '內容太大，沒辦法檢查短代碼', 'ys-mcp' ), $text, $path, $view );
			return;
		}
		foreach ( $m as $one ) {
			$tag  = (string) $one[2];
			$atts = shortcode_parse_atts( (string) $one[3] );
			$atts = is_array( $atts ) ? $atts : [];
			if ( self::TAG === $tag ) {
				$settings = isset( $atts['settings'] ) && is_string( $atts['settings'] ) ? json_decode( urldecode( $atts['settings'] ), true ) : null;
				if ( is_array( $settings ) ) {
					self::scan_tree( $settings, $path . '|elementor-tag', $depth + 1, $out );
				}
			} else {
				$why = self::template_problem( $atts );
				if ( null !== $why ) {
					$out[] = self::finding( $tag, $why, $one[0], $path, $view );
				}
			}
			foreach ( [ 3, 5 ] as $part ) {
				if ( isset( $one[ $part ] ) && false !== strpos( (string) $one[ $part ], '[' ) ) {
					self::scan_text( (string) $one[ $part ], $path, $view, $depth + 1, $out );
				}
			}
		}
		self::scan_openers( $text, $path, $view, $out );
	}

	/**
	 * 1.4.0 複審：沒有閉合的開頭（「標題 [jet_engine」「前綴 [acf」）也算。JetEngine 會跑短代碼的欄位先把巨集換成站上的資料再執行：
	 * 文章標題是「[jet_engine」時，「%title% component=option …]」換完就是完整的短代碼。名稱後面接的不是英數字、底線、連字號
	 * （空白、]、/、引號、字串結尾…，跟 WordPress 短代碼正則一樣）就算開頭。
	 * 後面還有 ] 的開頭都已經被上面的短代碼正則整段對到（屬性可以是 ] 以外的任何字），這裡只看最後一個 ] 之後的部分。
	 *
	 * @param string                            $text 文字。
	 * @param string                            $path 鍵路徑。
	 * @param string                            $view 掃法。
	 * @param array<int, array<string, string>> $out  發現。
	 */
	private static function scan_openers( string $text, string $path, string $view, array &$out ): void {
		$end  = strrpos( $text, ']' );
		$tail = false === $end ? $text : substr( $text, $end + 1 );
		if ( false === strpos( $tail, '[' ) ) {
			return;
		}
		$names = array_merge( array_keys( self::$names ), [ self::TEMPLATE ] );
		$alt   = implode( '|', array_map( static fn( string $n ): string => preg_quote( $n, '/' ), $names ) );
		if ( preg_match_all( '/\[(' . $alt . ')(?![\w-])/', $tail, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $one ) {
				$tag   = (string) $one[1];
				$why   = self::why( $tag, __( '輸出任意 Elementor 文章，判斷不了 id', 'ys-mcp' ) );
				$out[] = self::finding( $tag, sprintf( /* translators: %s: 原因 */ __( '%s；這是沒有閉合的開頭，後面接上的文字（例如 JetEngine 把巨集換成這段文字）就能補成完整的短代碼', 'ys-mcp' ), $why ), $one[0], $path, $view, true );
			}
		}
		// 1.4.0 複審：字串最後是「[」加某個被拒名稱的開頭幾個字（「[jet_e」「[ac」；至少一個名稱字元）：
		// 巨集換成這段文字，後面接上「ngine component=option …]」就拼成完整的短代碼。
		// 1.4.0 第四次審查小 3：逐字比名稱（filter 加的名稱可以有 .、: 這類字元），不限 [\w-]。
		$prefix = (string) substr( $tail, (int) strrpos( $tail, '[' ) + 1 );
		if ( '' !== $prefix ) {
			foreach ( $names as $tag ) {
				if ( $prefix !== $tag && 0 === strpos( $tag, $prefix ) ) {
					$why   = sprintf( /* translators: 1: 短代碼名稱 2: 原因 */ __( '短代碼名稱只寫了開頭（可以補成 [%1$s]：%2$s）；接上後面的文字（例如 JetEngine 把巨集換成這段文字）就是完整的短代碼', 'ys-mcp' ), $tag, self::why( $tag, __( '輸出任意 Elementor 文章', 'ys-mcp' ) ) );
					$out[] = self::finding( $tag, $why, '[' . $prefix, $path, $view, true );
					break;
				}
			}
		}
		// 1.4.0 第四次審查 A：去掉結尾空白後以單獨的「[」結尾（「x [」「jet_engine … ] [」）：後面接上以名稱開頭的文字
		// （動態標籤的 after、巨集換成的標題、下一個欄位）就是完整的短代碼。任何欄位都擋，誤擋可以接受（照字面寫 &#x5B;）。
		if ( '[' === substr( rtrim( $tail ), -1 ) ) {
			$out[] = self::finding( '', __( '結尾單獨一個 [：後面接上以短代碼名稱開頭的文字（例如動態標籤的 after、JetEngine 巨集換成的標題）就是完整的短代碼；照字面顯示 [ 請寫 &#x5B;', 'ys-mcp' ), '[', $path, $view, true );
		}
	}

	/**
	 * 1.4.0 複審 D3 B-3：被拒的名稱、方括號、實體或反斜線跳脫，被其他已註冊的短代碼（包裝）從中間切開：
	 * - 「[」加被拒名稱（含 elementor-template）的開頭幾個字，後面緊接包裝短代碼的開頭或結尾（例「[名稱前段[包裝 …]…[/包裝]名稱後段 …]」）；
	 * - 單獨的「[」後面緊接包裝的結尾（「[包裝][[/包裝]名稱…」：包裝回傳內容「[」，接上後面的名稱）；
	 * - 「&」「&#」加數字的開頭、反斜線加跳脫的開頭，後面緊接包裝短代碼的開頭或結尾（包裝拿掉後接成 &#91;、\x5b，換回 [）。
	 * 同一次 do_shortcode 裡各個包裝回傳的不一樣（找不到附件的 gallery、playlist 回空字串，沒有說明的 caption 回包住的內容），
	 * 拆包裝的樣子（全部留內容或全部丟掉）拼不出這種混合；一般內容不會這樣寫，直接當發現（保守；同一段原樣送回算舊的）。
	 * 其他切法（例「[」緊接包裝的開頭：跟跳脫寫法 [[包裝]] 分不開，不在這裡擋）由最後的實際執行偵測（probe_diff()）擋。
	 *
	 * @param string                            $text 文字。
	 * @param string                            $path 鍵路徑。
	 * @param string                            $view 掃法。
	 * @param array<int, array<string, string>> $out  發現。
	 */
	private static function scan_wrapper_splits( string $text, string $path, string $view, array &$out ): void {
		if ( false === strpos( $text, '[' ) ) {
			return;
		}
		$failed = self::$regex_failed;
		$others = self::other_tags( $text );
		self::$regex_failed = $failed;
		if ( [] === $others ) {
			return;
		}
		$prefix = [];
		foreach ( self::guard_names() as $name ) {
			for ( $k = strlen( $name ); $k >= 1; $k-- ) {
				$prefix[ (string) substr( $name, 0, $k ) ] = $name;
			}
		}
		$heads = array_map( 'strval', array_keys( $prefix ) );
		usort( $heads, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$quote = static fn( array $list ): string => implode( '|', array_map( static fn( string $one ): string => preg_quote( $one, '/' ), $list ) );
		$alts  = '(?:' . $quote( $others ) . ')(?![\w-])';
		$wraps = '\[\/?' . $alts;
		$regex = '/\[(' . $quote( $heads ) . ')' . $wraps . '|\[\[\/' . $alts . '|(?:&(?:#[xX]?[0-9a-fA-F]*)?|\\\\(?:[xX][0-9a-fA-F]?|u[0-9a-fA-F]{0,3}|[0-7]{1,2})?)' . $wraps . '/';
		$found = preg_match_all( $regex, $text, $m, PREG_SET_ORDER );
		if ( false === $found ) {
			$out[] = self::finding( '?', __( '內容太大，沒辦法檢查被包裝短代碼切開的名稱', 'ys-mcp' ), $text, $path, $view );
			return;
		}
		foreach ( $m as $one ) {
			$head  = isset( $one[1] ) ? (string) $one[1] : '';
			$tag   = '' !== $head ? (string) ( $prefix[ $head ] ?? '?' ) : '?';
			$why   = '' !== $head
				? sprintf( /* translators: %1$s: 短代碼名稱 */ __( '短代碼名稱 %1$s 被其他已註冊的短代碼（包裝）從中間切開：各個包裝執行後回傳的不一樣（找不到附件的 gallery 回空字串、caption 回包住的內容），接起來就是完整的 [%1$s]', 'ys-mcp' ), $tag )
				: __( '「&」、實體或反斜線跳脫被其他已註冊的短代碼（包裝）從中間切開：包裝執行後接成 &#91;、\x5b，再換回 [，就能拼出會讀資料的短代碼', 'ys-mcp' );
			$out[] = self::finding( $tag, $why, $one[0], $path, $view );
		}
	}

	/**
	 * 1.4.0 第五次審查：JetEngine 的 Gutenberg 區塊（jet-engine/dynamic-field、listing-grid、listing-calendar、maps-listing…）
	 * 照區塊屬性直接讀欄位、listing 範本、使用者資料；MCP 不檢查區塊屬性（Elementor 元件才有 YSElementorDataSources 的資料來源規則），
	 * 新出現的一律拒收。指紋是區塊名稱加屬性：舊內容本來就有、屬性沒改的照收並警告。區塊註解解析不了的，交給 YSHtmlGuard（結構錯誤另外擋）。
	 *
	 * @param string                            $text 字串。
	 * @param string                            $path 鍵路徑。
	 * @param array<int, array<string, string>> $out  發現。
	 */
	private static function scan_jet_blocks( string $text, string $path, array &$out ): void {
		$openers = YSGsBlockText::openers( $text );
		if ( is_wp_error( $openers ) ) {
			$out[] = self::finding( 'wp:' . self::JET_BLOCKS . '?', sprintf( /* translators: %s: 原因 */ __( '%s（區塊註解解析不了，判斷不了是哪些區塊）', 'ys-mcp' ), self::jet_block_why() ), $text, $path, 'w' );
			return;
		}
		foreach ( $openers as $opener ) {
			$block = (string) ( $opener['name'] ?? '' );
			if ( 0 === strpos( $block, self::JET_BLOCKS ) ) {
				$out[] = self::finding( 'wp:' . $block, self::jet_block_why(), $block . ' ' . (string) wp_json_encode( $opener['attrs'] ?? null ), $path, 'w' );
			}
		}
	}

	/**
	 * 1.4.0 第六次審查 B1：整串是網址（scheme:// 或 // 開頭）而且帳號密碼段或主機（// 之後到第一個 / ? # 或換行之前）有 [ 或 ]：
	 * esc_url_raw 不會把這一段的方括號編碼，短代碼可以藏在這裡。空白、tab 不當結尾：esc_url_raw 把空白換成 %20、刪掉 tab 與控制字元，
	 * 「https://a b[x]」清理後主機就是「a%20b[x]」（給還沒清理、存檔時才清理的值用）。沒有 scheme 的 // 開頭只看到空白為止、// 後面不能緊接空白
	 * （程式碼註解「// 說明 [x]」不算網址）。IPv6 位址（[ ] 裡只有 0-9a-f : .，而且有 :）照收；裡面的字一樣會被一般的短代碼檢查看到。
	 * 指紋看那一段的原文（同一個網址原樣送回算舊的）。
	 * 1.4.0 第七次審查 X2：這一段有 %5B、%5D（不分大小寫）也擋（core/navigation-link 輸出前會整串 rawurldecode 成 [ ]）。
	 *
	 * @param string                            $text   字串。
	 * @param string                            $path   鍵路徑。
	 * @param string                            $view   掃法（url＝原文；q、r、h 見 scan_output_url）。
	 * @param bool                              $spaced 這一段有空白（%20）也算：原文給 true；esc_url 的樣子給 false
	 *                                                  （空白換成了 %20、換行刪掉，一般文字「// 說明\nvar a = [1];」會像網址，網址的這一段不會有空白）。
	 * @param array<int, array<string, string>> $out    發現。
	 */
	private static function scan_url_authority( string $text, string $path, string $view, bool $spaced, array &$out ): void {
		if ( 1 !== preg_match( '#^\s*(?|[a-z][a-z0-9+.\-]*://([^/?\#\r\n]*)|//(?!\s)([^/?\#\s]*))#i', $text, $m ) ) {
			return;
		}
		$authority = $m[1];
		if ( ! $spaced && false !== stripos( $authority, '%20' ) ) {
			return;
		}
		// 1.4.0 第七次審查 X2：%5B、%5D（不分大小寫）一律擋：core/navigation-link 輸出前會整串 rawurldecode。
		if ( 1 === preg_match( '/%5[bd]/i', $authority ) ) {
			$out[] = self::finding( self::URL_TAG, self::url_why(), $authority, $path, $view );
			return;
		}
		if ( false === strpbrk( $authority, '[]' ) || 1 === preg_match( '/^(?:[^\[\]@]*@)?\[(?=[0-9a-f.]*:)[0-9a-f:.]+\](?::\d*)?$/i', $authority ) ) {
			return;
		}
		$out[] = self::finding( self::URL_TAG, self::url_why(), $authority, $path, $view );
	}

	/**
	 * 1.4.0 第七次審查 X1、X2：存原值、輸出時才 esc_url 的網址在 href 裡的樣子再看一次（名稱掃描與帳號密碼段、主機）：
	 * - q：esc_url 的字元過濾與替換——空白換成 %20，刪掉 " < > \ ^ ` { } 、其他空白字元與控制字元，反覆刪 %0d %0a（mailto: 除外），;// 換成 ://
	 *   （formatting.php esc_url()）。原值用這些字元拆開名稱或 scheme://（「https:^//[jet^_engine=1 …]@…」），輸出後才拼起來。
	 * - r：先 rawurldecode 再 q（core/navigation-link 的 block_core_navigation_link_maybe_urldecode 整串解碼後才 esc_url）。
	 * 名稱掃描看 esc_url 真正輸出的樣子（esc_url_output：沒有 scheme 的補 http://、帳號密碼段與主機之後的 [ ] 換成 %5B %5D），
	 * 所以路徑裡的（含 %5B 解碼後的）不算；對任何字串都看（過濾後才拼出被拒名稱的一般文字幾乎不會有）。帳號密碼段與主機只對整串
	 * 沒有空白、換行的值看（網址是一個詞；程式碼註解「// 說明\nvar a = [1];」刪掉換行後會像網址），也不補 http://（「[公告]今天休息」
	 * 補了就像主機有方括號）。跟原文那幾種樣子已經找到的一樣（刪掉同一組字元與空白後相同）的不重複記，網址的發現一串只記一個：
	 * 舊內容裡的短代碼不會因為多看幾種樣子而變多、塞滿上限。
	 *
	 * @param string                            $text  字串。
	 * @param string                            $path  鍵路徑。
	 * @param int                               $depth 深度。
	 * @param int                               $start 這個字串的發現從 $out 的第幾個開始。
	 * @param array<int, array<string, string>> $out   發現。
	 */
	private static function scan_output_url( string $text, string $decoded, string $path, int $depth, int $start, array &$out ): void {
		$views = [ 'q' => self::esc_url_view( $text ) ];
		if ( false !== strpos( $text, '%' ) ) {
			$views['r'] = self::esc_url_view( rawurldecode( $text ) );
		}
		// 1.4.0 補審 C：JetEngine 的網址設定（Dynamic Link 的 added_to_store_url、Maps Listing 的標記圖片）先 html_entity_decode 再 esc_url_raw：
		// 解開後像網址的（有 scheme 或 // 開頭）也看。一般文字照字面寫的 &#x5B; 不會被解開，不看（不然「&#x5B;jet_engine …]」這種照字面顯示的寫法也被擋）。
		if ( $decoded !== $text ) {
			$one = self::esc_url_view( $decoded );
			if ( 1 === preg_match( '#^(?:[a-z][a-z0-9+.\-]*:|//)#i', $one ) ) {
				$views['h'] = $one;
			}
		}
		$seen = [ $text => true ];
		foreach ( $views as $view => $one ) {
			if ( isset( $seen[ $one ] ) ) {
				continue;
			}
			$seen[ $one ] = true;
			$url          = [] !== array_filter( array_slice( $out, $start ), static fn( array $f ): bool => self::URL_TAG === $f['tag'] );
			$tmp          = [];
			if ( ! $url ) {
				self::scan_url_authority( $one, $path, $view, false, $tmp );
			}
			// 1.4.0 補審 A：esc_url 顯示用（display）與存檔用（db）兩種輸出都看。
			foreach ( self::esc_url_outputs( $one ) as $shown ) {
				$found = [];
				self::scan_text( $shown, $path, $view, $depth, $found );
				$tmp = array_merge( $tmp, self::fresh_only( $found, $tmp ) );
			}
			$out = array_merge( $out, self::fresh_only( $tmp, array_slice( $out, $start ) ) );
		}
	}

	/**
	 * 字串有沒有 [、]、%5B、%5D。
	 *
	 * @param string $text 字串。
	 */
	private static function has_marks( string $text ): bool {
		return false !== strpbrk( $text, '[]' ) || false !== stripos( $text, '%5b' ) || false !== stripos( $text, '%5d' );
	}

	/**
	 * 1.4.0 第七次審查 X1：$found 裡跟 $have 已經有的（刪掉 esc_url 會刪的字元與空白後相同，loose）不一樣的；照數量比（多出來的算新的）。
	 * 多看幾種樣子時不重複記：舊內容裡的短代碼不會因為多看幾種樣子而變多、塞滿上限。
	 *
	 * @param array<int, array<string, string>> $found 這次找到的。
	 * @param array<int, array<string, string>> $have  已經有的。
	 * @return array<int, array<string, string>>
	 */
	private static function fresh_only( array $found, array $have ): array {
		$count = [];
		foreach ( $have as $f ) {
			$count[ $f['loose'] ] = ( $count[ $f['loose'] ] ?? 0 ) + 1;
		}
		$out = [];
		foreach ( $found as $f ) {
			if ( ( $count[ $f['loose'] ] ?? 0 ) > 0 ) {
				--$count[ $f['loose'] ];
				continue;
			}
			$out[] = $f;
		}
		return $out;
	}

	/**
	 * 1.4.0 補審 B：HTML 每個標籤的每個屬性，取 WP_HTML_Tag_Processor 解開實體後的值（HTML5 具名實體、十六進位實體都會解開）再整串看
	 * （值像 JSON 時 scan_string 會再解一層，\u005b 也會變回 [）。Interactivity API 的 data-wp-context 在互動區塊輸出時就是這樣解開、
	 * 經 data-wp-text／data-wp-bind 寫進頁面，再被 do_shortcode 執行；所以屬性裡照字面寫的 &#x5B;jet_engine 也擋。
	 * 新出現的 data-wp-context 一律不收（核心區塊都是輸出時才加，存在內容裡的只有外掛或手寫的）。跟原文已經找到的一樣的不重複記。
	 *
	 * @param string                            $text  HTML。
	 * @param string                            $path  鍵路徑。
	 * @param int                               $depth 深度。
	 * @param int                               $start 這個字串的發現從 $out 的第幾個開始。
	 * @param array<int, array<string, string>> $out   發現。
	 */
	private static function scan_html_attrs( string $text, string $path, int $depth, int $start, array &$out ): void {
		$p    = new \WP_HTML_Tag_Processor( $text );
		$tmp  = [];
		$tags = 0;
		while ( $p->next_tag( [ 'tag_closers' => 'skip' ] ) ) {
			if ( ++$tags > self::MAX_TAGS ) {
				$tmp[] = self::finding( '?', __( 'HTML 標籤太多，沒辦法逐一檢查屬性', 'ys-mcp' ), $text, $path, 'a' );
				break;
			}
			foreach ( (array) $p->get_attribute_names_with_prefix( '' ) as $name ) {
				$value = $p->get_attribute( (string) $name );
				if ( 1 === preg_match( '/^data-wp-context(?:-|$)/', (string) $name ) ) {
					$tmp[] = self::finding( self::CONTEXT_TAG, self::context_why(), $name . '=' . ( is_string( $value ) ? $value : '' ), $path, 'a' );
				}
				// 解開後有方括號、反斜線（JSON 的 \u005b）、%5B %5D，或像 JSON 的才看（一般網址、文字不用再看一次）。
				if ( ! is_string( $value ) || '' === $value || 1 !== preg_match( '/[\[\]\\\\]|%5[bd]|^\s*[{"]/i', $value ) ) {
					continue;
				}
				self::scan_string( $value, $path, $depth + 1, $tmp );
			}
		}
		$out = array_merge( $out, self::fresh_only( $tmp, array_slice( $out, $start ) ) );
	}

	/**
	 * esc_url() 的字元過濾與替換：空白換成 %20、刪掉其他字元、反覆刪 %0d %0a（mailto: 除外）、;// 換成 ://
	 * （不補 http://、不換 & 與引號、不編碼方括號、不核 scheme；這幾步在 esc_url_output）。
	 *
	 * @param string $url 字串。
	 */
	private static function esc_url_view( string $url ): string {
		$url = (string) preg_replace( self::ESC_URL_DROP, '', str_replace( ' ', '%20', ltrim( $url ) ) );
		if ( 0 !== stripos( $url, 'mailto:' ) ) {
			do {
				$before = $url;
				$url    = str_ireplace( [ '%0d', '%0a' ], '', $url );
			} while ( $before !== $url );
		}
		return str_replace( ';//', '://', $url );
	}

	/**
	 * esc_url() 接著做的：沒有 scheme、也不是 / # ? 開頭的補 http://，再把帳號密碼段與主機之後的 [ ] 換成 %5B %5D
	 * （照 esc_url 用 wp_parse_url 拼回前段；解析不了時整串都換）。給名稱掃描看 href 真正的樣子。
	 * 補 http:// 的條件比 esc_url（整串沒有冒號才補）寬：core/social-link 在開頭看不出 scheme 時就先補 https://
	 * （「[jet^_engine=1 … post_id=1:2]@…」中間有冒號 esc_url 不補，social-link 會補）；補了帳號密碼段與主機的方括號才留著，比較保守。
	 * 1.4.0 補審 A：回兩種輸出——存檔用（esc_url_raw，db）與顯示用（esc_url，display：先把 & 換成 &#038;、' 換成 &#039; 再拆前段，
	 * 插進去的 # 會讓前段變短；前段在後面又出現時 WordPress 的 str_replace 會讓整段方括號都不編碼）。
	 *
	 * @param string $url esc_url_view() 之後的字串。
	 * @return string[]
	 */
	private static function esc_url_outputs( string $url ): array {
		if ( '' === $url || false === strpbrk( $url, '[]' ) ) {
			return [ $url ];
		}
		if ( 1 !== preg_match( '/^[a-z][a-z0-9+.\-]*:/i', $url ) && ! in_array( $url[0], [ '/', '#', '?' ], true ) && 1 !== preg_match( '/^[a-z0-9-]+?\.php/i', $url ) ) {
			$url = 'http://' . $url;
		}
		$display = str_replace( [ '&amp;', "'" ], [ '&#038;', '&#039;' ], wp_kses_normalize_entities( $url ) );
		$out     = [ self::encode_brackets( $url ) ];
		if ( $display !== $url ) {
			$out[] = self::encode_brackets( $display );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * esc_url() 的方括號編碼（照 formatting.php：wp_parse_url 拼回前段，str_replace 拿掉前段後剩下的換成 %5B %5D，再 str_replace 換回去）。
	 * 前段在整串出現兩次以上時當作整段沒有編碼（保守：WordPress 的 str_replace 會把每一個前段都拿掉，剩下的對不回原字串就整段不換）。
	 *
	 * @param string $url 字串。
	 */
	private static function encode_brackets( string $url ): string {
		$parsed = wp_parse_url( $url );
		$parsed = is_array( $parsed ) ? $parsed : [];
		$front  = isset( $parsed['scheme'] ) ? $parsed['scheme'] . '://' : ( '/' === $url[0] ? '//' : '' );
		$front .= (string) ( $parsed['user'] ?? '' ) . ( isset( $parsed['pass'] ) ? ':' . $parsed['pass'] : '' );
		$front .= isset( $parsed['user'] ) || isset( $parsed['pass'] ) ? '@' : '';
		$front .= (string) ( $parsed['host'] ?? '' ) . ( isset( $parsed['port'] ) ? ':' . $parsed['port'] : '' );
		if ( '' !== $front && substr_count( $url, $front ) >= 2 ) {
			return $url;
		}
		$dirty = '' === $front ? $url : str_replace( $front, '', $url );
		return '' === $dirty ? $url : str_replace( $dirty, str_replace( [ '[', ']' ], [ '%5B', '%5D' ], $dirty ), $url );
	}

	/**
	 * 1.4.0 第四次審查 A：字串開頭（去掉前面的空白；有 HTML 標籤時也看拿掉標籤後的）是被拒的名稱，後面接著不是名稱字元的字
	 * （「jet_engine component=option …]」「<p>acf field=… post_id=option]」）：前面接上「[」（動態標籤的 before、
	 * 結尾是 [ 的另一段文字、巨集的值）就是完整的短代碼。整串就只是名稱（例：文章類型 jet-engine）不算：屬性要從別處來，那些地方另外擋。
	 * 內建的名稱後面還要有「=」才算（屬性是 名稱=值）：jet_engine、acf、elementor-template… 沒有屬性什麼都不讀，
	 * 這樣 ACF 區塊的 "name":"acf/testimonial"、REST 命名空間 jet-engine/v2、「acf 教學」不會被擋；filter 加的名稱不知道用法，一律算。
	 * 指紋只看名稱（後面的字改了，舊內容本來就有的照樣算舊的）。
	 *
	 * @param string                            $text 字串。
	 * @param string                            $path 鍵路徑。
	 * @param array<int, array<string, string>> $out  發現。
	 */
	private static function scan_lead( string $text, string $path, array &$out ): void {
		$names = array_merge( array_keys( self::$names ), [ self::TEMPLATE ] );
		// 1.4.0 第五次審查低 4：跟 filtered_views() 同一組樣子（以前只看原文與 strip_tags）。
		foreach ( self::edge_views( $text ) as $one ) {
			$tag = self::lead_name( ltrim( $one ), $names );
			if ( null !== $tag ) {
				$why   = sprintf( /* translators: %s: 原因 */ __( '%s；字串開頭就是短代碼名稱，前面接上「[」（例如動態標籤的 before、結尾是 [ 的另一段文字）就是完整的短代碼', 'ys-mcp' ), self::why( $tag, __( '輸出任意 Elementor 文章，判斷不了 id', 'ys-mcp' ) ) );
				$out[] = self::finding( $tag, $why, $tag . ' …', $path, 'b', true );
				return;
			}
		}
	}

	/**
	 * 字串開頭是哪個名稱（後面要還有字、而且不是名稱字元；跟 WordPress 短代碼正則一樣看 [\w-]）。
	 *
	 * @param string   $text  字串。
	 * @param string[] $names 名稱。
	 */
	private static function lead_name( string $text, array $names ): ?string {
		foreach ( $names as $tag ) {
			$len = strlen( $tag );
			if ( strlen( $text ) > $len && 0 === strncmp( $text, $tag, $len ) && 1 !== preg_match( '/^[\w-]/', substr( $text, $len, 1 ) )
				&& self::carries_atts( $tag, (string) substr( $text, $len ) ) ) {
				return $tag;
			}
		}
		return null;
	}

	/**
	 * 名稱後面這段能不能讓短代碼讀到資料：內建的名稱要有屬性（有「=」）；filter 加的名稱不知道用法，一律算。
	 *
	 * @param string $tag  名稱。
	 * @param string $rest 名稱後面的字。
	 */
	private static function carries_atts( string $tag, string $rest ): bool {
		$builtin = isset( self::DENIED[ $tag ] ) || self::TEMPLATE === $tag
			|| ( 0 === strpos( $tag, 'jet-engine' ) && isset( self::DENIED[ 'jet_engine' . substr( $tag, 10 ) ] ) );
		return ! $builtin || false !== strpos( $rest, '=' );
	}

	/**
	 * 1.4.0 第四次審查 A：動態標籤的 before／after 跟綁定欄位的值接起來（before＋值＋after）會不會拼成被拒的短代碼：
	 * before 去掉結尾空白後以「[」結尾、或以「[」加名稱（或名稱的開頭幾個字）結尾；after 以名稱或名稱的結尾幾個字開頭
	 * （後面接的不是名稱字元、內建名稱後面還有「=」，例「ngine component=option …]」配上值結尾的「[jet_e」）。值是站上資料，看不到，只看兩邊。
	 * 可以回 null，不行回原因。
	 *
	 * @param string $before before。
	 * @param string $after  after。
	 */
	public static function edge_problem( string $before, string $after ): ?string {
		return self::budgeted(
			static function () use ( $before, $after ): ?string {
				$why = self::edge_body( $before, $after );
				// 1.4.0 複審 D3：超過時間上限（樣子沒看完）不收。
				return null === $why && self::out_of_time() ? 'before／after 太長或組合太多，檢查超過時間上限，沒辦法確認。請改成單純的短文字' : $why;
			}
		);
	}

	/**
	 * edge_problem() 的本體。
	 *
	 * @param string $before before。
	 * @param string $after  after。
	 */
	private static function edge_body( string $before, string $after ): ?string {
		self::begin();
		$names = array_merge( array_keys( self::$names ), [ self::TEMPLATE ] );
		// 1.4.0 複審 D1：過濾組合多到展開不完、沒展開的樣子又可疑的，不收。
		foreach ( [ 'before' => $before, 'after' => $after ] as $side => $one ) {
			if ( '' !== $one && self::views_overflow( $one ) ) {
				return $side . ' 的標籤、實體、反斜線、包裝短代碼組合太多，沒辦法逐一檢查過濾後的樣子，拿掉這些之後含會讀資料的短代碼名稱。請改成單純的文字';
			}
		}
		// 1.4.0 第五次審查低 4：before、after 都看 filtered_views() 同一組樣子（拿掉標籤、反斜線、實體換回括號之後的邊界）。
		foreach ( '' !== $before ? self::edge_views( $before ) : [] as $one ) {
			if ( '[' === substr( rtrim( $one ), -1 ) ) {
				return 'before 以「[」結尾（含拿掉標籤、反斜線或實體換回之後）：接上綁定欄位的值（例如以 jet_engine 開頭的標題）就是完整的短代碼。照字面顯示 [ 請寫 &#x5B;';
			}
			$open = strrpos( $one, '[' );
			$rest = false === $open ? '' : (string) substr( $one, $open + 1 );
			foreach ( '' !== $rest ? $names : [] as $tag ) {
				if ( 0 === strpos( $tag, $rest ) ) {
					return 'before 以「[' . $rest . '」結尾（短代碼 [' . $tag . ' 的開頭）：接上綁定欄位的值就可能是完整的短代碼。照字面顯示 [ 請寫 &#x5B;';
				}
			}
		}
		foreach ( '' !== $after ? self::edge_views( $after ) : [] as $one ) {
			foreach ( $names as $tag ) {
				for ( $k = strlen( $tag ); $k >= 1; $k-- ) {
					$suffix = substr( $tag, -$k );
					if ( 0 === strncmp( $one, $suffix, $k ) && 1 !== preg_match( '/^[\w-]/', (string) substr( $one, $k, 1 ) ) && self::carries_atts( $tag, (string) substr( $one, $k ) ) ) {
						return 'after 以「' . $suffix . '」開頭（短代碼名稱 ' . $tag . ' 的結尾；含拿掉標籤、反斜線之後）：綁定欄位的值結尾是「[' . substr( $tag, 0, strlen( $tag ) - $k ) . '」時就接成 [' . $tag . '。after 開頭請加空格或別的字';
					}
				}
			}
		}
		return null;
	}

	/**
	 * elementor-template：id 要是已發布、沒有密碼的文章，或綁定帳號能編輯它；可以回 null，不行回原因。
	 *
	 * @param array<string, string> $atts 屬性。
	 * @param int|null              $user 1.4.0 複審 D3：看哪個帳號能不能編輯（null＝目前的帳號；實際執行偵測時目前的帳號是訪客，傳綁定帳號）。
	 */
	private static function template_problem( array $atts, ?int $user = null ): ?string {
		$raw = trim( (string) ( $atts['id'] ?? '' ) );
		if ( '' === $raw ) {
			return null; // 沒有 id 不輸出任何東西。
		}
		if ( ! ctype_digit( $raw ) || (int) $raw <= 0 ) {
			return sprintf( /* translators: %s: 寫的 id */ __( '輸出任意 Elementor 文章；id「%s」不是正整數，判斷不了是哪一篇', 'ys-mcp' ), mb_substr( $raw, 0, 20 ) );
		}
		$post = get_post( (int) $raw );
		if ( ! $post instanceof \WP_Post ) {
			return sprintf( /* translators: %s: 文章 ID */ __( '輸出任意 Elementor 文章；找不到 #%s', 'ys-mcp' ), $raw );
		}
		$can = null === $user ? current_user_can( 'edit_post', $post->ID ) : ( $user > 0 && user_can( $user, 'edit_post', $post->ID ) );
		if ( ( 'publish' === $post->post_status && '' === (string) $post->post_password ) || $can ) {
			return null;
		}
		return sprintf( '' !== (string) $post->post_password ? /* translators: 1: 文章 ID 2: 文章狀態 */ __( '輸出任意 Elementor 文章（不看文章狀態）；#%1$s 不是公開的已發布文章（狀態 %2$s、有密碼），綁定帳號也不能編輯它', 'ys-mcp' ) : /* translators: 1: 文章 ID 2: 文章狀態 */ __( '輸出任意 Elementor 文章（不看文章狀態）；#%1$s 不是公開的已發布文章（狀態 %2$s），綁定帳號也不能編輯它', 'ys-mcp' ), $post->ID, $post->post_status );
	}

	/**
	 * 一個發現。
	 *
	 * @param string $tag  短代碼名稱（? ＝沒辦法檢查）。
	 * @param string $why  原因。
	 * @param string $text 短代碼原文（鍵用；說明截短）。
	 * @param string $path 鍵路徑。
	 * @param string $view 掃法。
	 * @param bool   $open 1.4.0 複審：沒有閉合的開頭（「[acf」這種指紋不分內容都一樣；Elementor 的指紋要照數量比，見 YSElementorRules）。
	 * @return array<string, string>
	 */
	private static function finding( string $tag, string $why, string $text, string $path, string $view, bool $open = false ): array {
		$norm = (string) preg_replace( '/\s+/u', ' ', trim( $text ) );
		$sig  = $tag . '|' . md5( $norm );
		return [
			'kind'  => 'shortcode',
			'tag'   => $tag,
			'why'   => $why,
			'text'  => mb_substr( $norm, 0, 120 ) . ( mb_strlen( $norm ) > 120 ? '…' : '' ),
			'path'  => ltrim( $path, '/' ),
			'sig'   => $sig,
			'key'   => $view . '|' . $path . '|' . $sig,
			'open'  => $open ? '1' : '',
			// 1.4.0 第七次審查 X1：刪掉 esc_url 會刪的字元與空白後的指紋（scan_output_url 拿來判斷是不是原文那幾種樣子已經找到的；
			// 換行在 esc_url 是刪掉、空白是換成 %20，原文裡都是空白，所以空白也不算）。
			'loose' => $tag . '|' . md5( str_ireplace( [ '%20', '&#038;', '&#039;', '&amp;' ], [ '', '&', "'", '&' ], self::esc_url_view( $norm ) ) ),
		];
	}

	/**
	 * 發現超過上限：留前面的，再加一個整份內容的發現（內容沒變才算舊的；不加的話舊內容塞滿上限，新加的會被截掉而漏擋）。
	 *
	 * @param array<int, array<string, string>> $out   發現。
	 * @param mixed                             $whole 整份內容。
	 * @return array<int, array<string, string>>
	 */
	private static function capped( array $out, $whole ): array {
		if ( count( $out ) < self::MAX_FINDINGS ) {
			return $out;
		}
		$out   = array_slice( $out, 0, self::MAX_FINDINGS );
		$out[] = self::finding( '?', sprintf( /* translators: %s: 上限幾個 */ __( '會讀資料的短代碼超過 %s 個，沒辦法逐一跟舊內容比對', 'ys-mcp' ), self::MAX_FINDINGS ), is_string( $whole ) ? $whole : (string) wp_json_encode( $whole ), '', 'cap' );
		return $out;
	}

	/* ───────────── 實際執行偵測（1.4.0 複審 D3） ───────────── */

	/**
	 * 1.4.0 複審 D3：最後一道。靜態檢查用正則模擬 WordPress（拆包裝、過濾、實體…），模擬跟 WordPress 實際的行為總有對不上的地方
	 * （好幾次 do_shortcode 之間名稱重找、各個包裝回傳的不一樣、輸出裡的 &#91; 換回 […）；這裡直接用 WordPress 的 do_shortcode 跑：
	 * - 每段會跑短代碼的文字（有 [，或解實體、stripcslashes 之後有 [）最多跑 PROBE_ROUNDS 輪（輸出不變就停）；第一輪之前與每兩輪之間，
	 *   另外分別套 wp_kses_post、stripcslashes、解實體（十六進位的 &#x5B;、&#x5D; 不解：那是 rule() 教的照字面寫法），組合最多 PROBE_MAX_RUNS 次。
	 * - 被拒的短代碼（含 ys_mcp_data_shortcodes 加的、jet-engine 連字號寫法，與判斷不過的 elementor-template）在 pre_do_shortcode_tag
	 *   最前面（PHP_INT_MIN）攔下：記下名稱與屬性、內容的指紋，回傳空字串（不執行）；最後面（PHP_INT_MAX）再擋一次。站上沒註冊的被拒名稱
	 *   偵測期間暫時註冊成空的（外掛之後啟用也算），結束拿掉。公開的 elementor-template 也不執行（不輸出別篇的內容）。
	 * - 其他短代碼照常執行（等同匿名訪客看這一頁：目前帳號換成 0、global $post 換成存的那一篇），輸出用 ob 收掉；同樣的短代碼不重跑。
	 *   執行時丟例外：記成一個發現（名稱與屬性的指紋，舊內容同一個照收）；整段 do_shortcode 出錯、正則出錯：這段當有發現。
	 * - 每個指紋取各條路徑（輪與轉換的組合）裡最多的次數，同一把尺跑寫入前的值（各基準取多的）；多出來的算新的，其他是舊的。
	 * 跟舊值同一個鍵、一字不差的字串不跑（數量一樣，比較結果不變）。文字超過大小上限、時間上限、組合上限：新的那一邊算有發現（請拆小）。
	 *
	 * @param array<int, array>             $new    [ 鍵, 路徑, 文字, 太深 ]。
	 * @param array<int, array<int, array>|null> $bases 基準（同格式；null＝沒有）。
	 * @param \WP_Post|null                 $target 偵測時的 global $post。
	 * @return array{fresh: array<int, array<string, string>>, legacy: array<int, array<string, string>>}
	 */
	private static function probe_diff( array $new, array $bases, ?\WP_Post $target ): array {
		$none = [
			'fresh'  => [],
			'legacy' => [],
		];
		$pick = static fn( array $list ): array => array_values( array_filter( $list, static fn( array $one ): bool => empty( $one[3] ) && self::probe_wanted( (string) $one[2] ) ) );
		$new  = $pick( $new );
		if ( [] === $new ) {
			return $none;
		}
		$bases            = array_map( static fn( $side ) => null === $side ? null : $pick( $side ), $bases );
		[ $new, $bases ]  = self::cancel( $new, $bases, static fn( string $key ): string => $key, true );
		if ( [] === $new ) {
			return $none;
		}
		self::begin();
		return self::probing(
			$target,
			static function () use ( $new, $bases, $target ): array {
				$counts = [];
				$where  = [];
				$fps    = [];
				$infos  = [];
				$fresh  = [];
				foreach ( $new as [ $key, $path, $text ] ) {
					[ $got, $why, $info ] = self::probe_leaf( $text, $target );
					if ( null === $got ) {
						$fresh[] = self::finding( '?', $why, $text, $path, 'p' );
						continue;
					}
					foreach ( $got as $fp => $n ) {
						$k            = md5( $key ) . '|' . $fp;
						$counts[ $k ] = ( $counts[ $k ] ?? 0 ) + $n;
						$where[ $k ]  = $where[ $k ] ?? $path;
						$fps[ $k ]    = $fp;
						$infos[ $fp ] = $info[ $fp ] ?? [ '?', __( '會讀資料', 'ys-mcp' ), $fp ];
					}
				}
				$pool = [];
				foreach ( $bases as $side ) {
					$count = [];
					foreach ( null === $side ? [] : $side as [ $key, , $text ] ) {
						// 基準那邊沒辦法完成的算 0（新的那邊照樣比，多出來的算新的）。
						[ $got ] = self::probe_leaf( $text, $target );
						foreach ( null === $got ? [] : $got as $fp => $n ) {
							$k           = md5( $key ) . '|' . $fp;
							$count[ $k ] = ( $count[ $k ] ?? 0 ) + $n;
						}
					}
					foreach ( $count as $k => $n ) {
						$pool[ $k ] = max( $pool[ $k ] ?? 0, $n );
					}
				}
				$legacy = [];
				foreach ( $counts as $k => $n ) {
					$info = $infos[ $fps[ $k ] ];
					$f    = self::finding( $info[0], $info[1], $info[2], $where[ $k ], 'p' );
					// 先算多出來的數量再截上限（新 201、舊 200 時要有 1 個新的，不能先截到 200 再比）。
					$new_n = max( 0, $n - ( $pool[ $k ] ?? 0 ) );
					for ( $i = 0; $i < min( $n - $new_n, self::MAX_FINDINGS ); $i++ ) {
						$legacy[] = $f;
					}
					for ( $i = 0; $i < min( $new_n, self::MAX_FINDINGS ); $i++ ) {
						$fresh[] = $f;
					}
				}
				return [
					'fresh'  => $fresh,
					'legacy' => $legacy,
				];
			}
		);
	}

	/**
	 * 1.4.0 複審 D3：值裡每個字串的實際執行偵測結果，一個攔到的（或沒辦法完成的字串）一個發現（路徑同 scan_value；sig 前面加 p:，
	 * 跟靜態檢查的發現分開數）。給 Elementor 的元素指紋用（YSElementorRules::literal_fingerprints：寫入前頁面上的指紋算舊的、新的拒收）。
	 * 同一個請求裡同樣的文字不重跑（頁面寫入時同一份設定會算好幾次指紋）。
	 *
	 * @param mixed         $value  值。
	 * @param \WP_Post|null $target 偵測時的 global $post。
	 * @return array<int, array<string, string>>
	 */
	public static function probe_value( $value, ?\WP_Post $target = null ): array {
		$leaves = array_values( array_filter( self::leaves( $value ), static fn( array $leaf ): bool => ! $leaf[2] && self::probe_wanted( $leaf[1] ) ) );
		if ( [] === $leaves ) {
			return [];
		}
		return self::budgeted(
			static function () use ( $leaves, $target ): array {
				self::begin();
				return self::probing(
					$target,
					static function () use ( $leaves, $target ): array {
						$out = [];
						foreach ( $leaves as [ $path, $text ] ) {
							[ $got, $why, $info ] = self::probe_leaf( $text, $target );
							$found                = null === $got ? [ self::finding( '?', $why, $text, $path, 'p' ) ] : [];
							foreach ( null === $got ? [] : $got as $fp => $n ) {
								$one = $info[ $fp ] ?? [ '?', __( '會讀資料', 'ys-mcp' ), $fp ];
								$f   = self::finding( $one[0], $one[1], $one[2], $path, 'p' );
								for ( $i = 0; $i < min( $n, self::MAX_FINDINGS ); $i++ ) {
									$found[] = $f;
								}
							}
							foreach ( $found as $f ) {
								$f['sig'] = 'p:' . $f['sig'];
								$out[]    = $f;
							}
							if ( count( $out ) >= self::MAX_FINDINGS ) {
								break;
							}
						}
						return self::capped( $out, array_column( $leaves, 1 ) );
					}
				);
			}
		);
	}

	/**
	 * 一個字串的實際執行偵測（在 probing() 裡呼叫）：[ 指紋 => 次數, '', 指紋的說明 ]；沒辦法完成回 [ null, 原因, [] ]。
	 * 同一個請求裡同樣的文字、目標文章、被拒名稱、已註冊的短代碼記住結果（頁面寫入時同一份設定會算好幾次）；超過時間上限的不記。
	 *
	 * @param string        $text   文字。
	 * @param \WP_Post|null $target 偵測時的 global $post。
	 * @return array{0: array<string, int>|null, 1: string, 2: array<string, array{0: string, 1: string, 2: string}>}
	 */
	private static function probe_leaf( string $text, ?\WP_Post $target ): array {
		global $shortcode_tags;
		$limit = apply_filters( self::BYTES_FILTER, self::PROBE_MAX_BYTES );
		$limit = is_numeric( $limit ) && (int) $limit > 0 ? (int) $limit : self::PROBE_MAX_BYTES;
		if ( strlen( $text ) > $limit ) {
			return [ null, sprintf( /* translators: %s: 位元組數 */ __( '文字超過實際執行偵測的大小上限（%s 位元組），沒辦法確認；請把內容拆小，分幾次寫入', 'ys-mcp' ), $limit ), [] ];
		}
		$memo = md5( $text ) . '|' . ( null === $target ? 0 : (int) $target->ID ) . '|' . md5( implode( "\n", self::guard_names() ) )
			. '|' . md5( implode( "\n", array_keys( is_array( $shortcode_tags ) ? $shortcode_tags : [] ) ) );
		if ( isset( self::$probe_memo[ $memo ] ) ) {
			return self::$probe_memo[ $memo ];
		}
		[ $got, $fail ] = self::probe_text( $text );
		$info           = [];
		foreach ( null === $got ? [] : array_keys( $got ) as $fp ) {
			$info[ $fp ] = self::$probe['info'][ $fp ] ?? [ '?', __( '會讀資料', 'ys-mcp' ), $fp ];
		}
		$result = [ $got, null === $got ? self::probe_fail_why( $fail ) : '', $info ];
		if ( 'budget' !== $fail ) {
			if ( count( self::$probe_memo ) >= self::PROBE_MEMO_MAX ) {
				self::$probe_memo = [];
			}
			self::$probe_memo[ $memo ] = $result;
		}
		return $result;
	}

	/**
	 * 這段文字要不要跑實際執行偵測：有 [，或 stripcslashes、解實體之後有 [（do_shortcode 沒有 [ 什麼都不做）。
	 *
	 * @param string $text 文字。
	 */
	private static function probe_wanted( string $text ): bool {
		if ( false !== strpos( $text, '[' ) ) {
			return true;
		}
		if ( false !== strpos( $text, '\\' ) && false !== strpos( stripcslashes( $text ), '[' ) ) {
			return true;
		}
		return false !== strpos( $text, '&' ) && false !== strpos( self::probe_decode( $text ), '[' );
	}

	/**
	 * 偵測沒辦法完成時的原因。
	 *
	 * @param string $fail budget、runs、error。
	 */
	private static function probe_fail_why( string $fail ): string {
		if ( 'budget' === $fail ) {
			return sprintf( /* translators: %s: 秒數 */ __( '檢查超過時間上限（%s 秒），實際執行偵測沒有跑完，沒辦法確認；請把內容拆小，分幾次寫入', 'ys-mcp' ), self::$budget );
		}
		if ( 'runs' === $fail ) {
			return sprintf( /* translators: %s: 次數 */ __( '實際執行偵測的輪數與轉換組合超過上限（%s 次），沒辦法確認；請把內容拆小，或少用跳脫、實體與巢狀的短代碼', 'ys-mcp' ), self::PROBE_MAX_RUNS );
		}
		return __( '實際執行偵測時 do_shortcode 出錯（例外或正則錯誤），沒辦法確認這段會執行哪些短代碼', 'ys-mcp' );
	}

	/**
	 * 偵測期間的環境：目前帳號換成訪客（0）、global $post 換成 $target、ob 收掉直接輸出的、第三方的警告不輸出、
	 * pre_do_shortcode_tag 前後各掛一個（只在偵測期間有作用）、沒註冊的被拒名稱暫時註冊成空的。try／finally 一定全部還原。
	 * 已經在偵測裡（第三方短代碼又呼叫到檢查）時直接跑，沿用外層的環境。
	 *
	 * @param \WP_Post|null $target 偵測時的 global $post。
	 * @param callable      $fn     要跑的。
	 * @return mixed
	 */
	private static function probing( ?\WP_Post $target, callable $fn ) {
		if ( null !== self::$probe ) {
			return $fn();
		}
		$user    = wp_get_current_user();
		$had     = array_key_exists( 'post', $GLOBALS );
		$prev    = $had ? $GLOBALS['post'] : null;
		$level   = ob_get_level();
		$stack   = $GLOBALS['wp_current_filter'] ?? []; // 例外穿過 apply_filters 時 WordPress 不會把 hook 名稱拿掉，結束時照原樣還原。
		$added   = [];
		$handled = false;
		$first   = static fn( $out, $tag, $attr = '', $m = [] ) => self::probe_pre( $out, (string) $tag, $attr, is_array( $m ) ? $m : [], true );
		$last    = static fn( $out, $tag, $attr = '', $m = [] ) => self::probe_pre( $out, (string) $tag, $attr, is_array( $m ) ? $m : [], false );
		self::$probe = [
			'hits'  => [],
			'info'  => [],
			'cache' => [],
			'user'  => (int) $user->ID,
		];
		try {
			wp_set_current_user( 0 );
			$GLOBALS['post'] = $target; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 偵測期間模擬看這一篇，finally 還原。
			set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- 第三方短代碼的警告不進回應；finally 還原。
				static fn( int $no ): bool => 0 !== ( $no & ( E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED ) )
			);
			$handled = true;
			ob_start();
			add_filter( 'pre_do_shortcode_tag', $first, PHP_INT_MIN, 4 );
			add_filter( 'pre_do_shortcode_tag', $last, PHP_INT_MAX, 4 );
			foreach ( array_merge( array_keys( self::$names ), [ self::TEMPLATE ] ) as $tag ) {
				if ( ! shortcode_exists( (string) $tag ) && 1 !== preg_match( '@[<>&/\[\]\x00-\x20=]@', (string) $tag ) ) {
					add_shortcode( (string) $tag, '__return_empty_string' );
					$added[] = (string) $tag;
				}
			}
			return $fn();
		} finally {
			while ( ob_get_level() > $level && ob_end_clean() ) {
				continue;
			}
			remove_filter( 'pre_do_shortcode_tag', $first, PHP_INT_MIN );
			remove_filter( 'pre_do_shortcode_tag', $last, PHP_INT_MAX );
			foreach ( $added as $tag ) {
				remove_shortcode( $tag );
			}
			if ( $handled ) {
				restore_error_handler();
			}
			if ( $had ) {
				$GLOBALS['post'] = $prev; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 還原。
			} else {
				unset( $GLOBALS['post'] );
			}
			$GLOBALS['wp_current_filter'] = $stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 還原。
			wp_set_current_user( (int) $user->ID );
			$GLOBALS['current_user'] = $user; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 還原成原本的物件。
			self::$probe = null;
		}
	}

	/**
	 * pre_do_shortcode_tag（偵測期間）：被拒的與 elementor-template 一律不執行（$first 時判斷並記下；照 do_shortcode_tag 留下只有一邊多的方括號）；
	 * 其他短代碼在最後面（$first＝false）由 probe_call() 執行（別的外掛已經給了輸出的照用）。
	 *
	 * @param mixed                $out   前面的 filter 給的（false＝照常執行）。
	 * @param string               $tag   名稱。
	 * @param mixed                $attr  屬性。
	 * @param array<int, mixed>    $m     do_shortcode_tag 的比對結果。
	 * @param bool                 $first 最前面那一個。
	 * @return mixed
	 */
	private static function probe_pre( $out, string $tag, $attr, array $m, bool $first ) {
		if ( null === self::$probe ) {
			return $out;
		}
		if ( isset( self::$names[ $tag ] ) || self::TEMPLATE === $tag ) {
			if ( $first ) {
				$why = isset( self::$names[ $tag ] ) ? self::why( $tag, '' ) : self::template_problem( is_array( $attr ) ? $attr : [], (int) self::$probe['user'] );
				if ( null !== $why ) {
					self::probe_hit(
						$tag . '|' . md5( (string) wp_json_encode( [ $attr, $m[5] ?? null ] ) ),
						$tag,
						sprintf( /* translators: %s: 原因 */ __( '%s（實際執行偵測：照 WordPress 執行短代碼時會被執行）', 'ys-mcp' ), $why ),
						(string) ( $m[0] ?? '[' . $tag . ']' )
					);
				}
			}
			return (string) ( $m[1] ?? '' ) . (string) ( $m[6] ?? '' );
		}
		if ( $first || false !== $out ) {
			return $out;
		}
		return self::probe_call( $tag, $attr, $m );
	}

	/**
	 * 偵測期間執行一個其他的短代碼（同 do_shortcode_tag：$m[1]＋輸出＋$m[6]，再套 do_shortcode_tag filter）。同樣的名稱、屬性、內容
	 * 不重跑（用記下的輸出，裡面攔到的照樣算）；丟例外記成一個發現、輸出當空字串。
	 *
	 * @param string            $tag  名稱。
	 * @param mixed             $attr 屬性。
	 * @param array<int, mixed> $m    比對結果。
	 */
	private static function probe_call( string $tag, $attr, array $m ): string {
		global $shortcode_tags;
		$content = isset( $m[5] ) ? (string) $m[5] : null;
		$key     = $tag . "\0" . (string) ( $m[3] ?? '' ) . "\0" . ( null === $content ? "\1" : $content );
		if ( isset( self::$probe['cache'][ $key ] ) ) {
			[ $inner, $delta ]     = self::$probe['cache'][ $key ];
			self::$probe['hits'] = self::count_add( self::$probe['hits'], $delta );
		} else {
			$before = self::$probe['hits'];
			$stack  = $GLOBALS['wp_current_filter'] ?? [];
			try {
				$inner = call_user_func( $shortcode_tags[ $tag ], $attr, $content, $tag );
			} catch ( \Throwable $e ) {
				$GLOBALS['wp_current_filter'] = $stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 例外穿過裡面的 apply_filters 時留下的 hook 名稱拿掉。
				$inner = '';
				self::probe_hit(
					'!' . $tag . '|' . md5( (string) wp_json_encode( [ $attr, $content ] ) ),
					'?',
					sprintf( /* translators: 1: 短代碼名稱 2: 錯誤類型 */ __( '實際執行偵測時短代碼 [%1$s] 出錯（%2$s），沒辦法確認它的輸出會接出什麼', 'ys-mcp' ), $tag, get_class( $e ) ),
					(string) ( $m[0] ?? '[' . $tag . ']' )
				);
			}
			$inner = is_scalar( $inner ) ? (string) $inner : '';
			$delta = self::count_sub( self::$probe['hits'], $before );
			if ( count( self::$probe['cache'] ) < self::PROBE_CACHE_MAX ) {
				self::$probe['cache'][ $key ] = [ $inner, $delta ];
			}
		}
		$output = (string) ( $m[1] ?? '' ) . $inner . (string) ( $m[6] ?? '' );
		return (string) apply_filters( 'do_shortcode_tag', $output, $tag, $attr, $m );
	}

	/**
	 * 記下一個攔到的（指紋 => 次數；第一次記說明）。
	 *
	 * @param string $fp   指紋。
	 * @param string $tag  名稱（? ＝出錯）。
	 * @param string $why  原因。
	 * @param string $text 短代碼原文。
	 */
	private static function probe_hit( string $fp, string $tag, string $why, string $text ): void {
		self::$probe['hits'][ $fp ] = ( self::$probe['hits'][ $fp ] ?? 0 ) + 1;
		if ( ! isset( self::$probe['info'][ $fp ] ) ) {
			self::$probe['info'][ $fp ] = [ $tag, $why, $text ];
		}
	}

	/**
	 * 一段文字的實際執行偵測：每個指紋在各條路徑裡最多攔到幾次。回 [ 指紋 => 次數, '' ]，沒辦法完成回 [ null, 原因 ]（budget、runs、error）。
	 *
	 * @param string $text 文字。
	 * @return array{0: array<string, int>|null, 1: string}
	 */
	private static function probe_text( string $text ): array {
		$frontier = [ [ $text, [] ] ];
		$best     = [];
		$runs     = 0;
		for ( $round = 0; $round < self::PROBE_ROUNDS && [] !== $frontier; $round++ ) {
			// 這一輪要跑的：上一輪的輸出（第一輪是原文），加上各自套轉換的樣子；一樣的合併（次數取多的）。
			$states = [];
			$at     = [];
			foreach ( $frontier as [ $one, $acc ] ) {
				foreach ( self::probe_variants( $one ) as $variant ) {
					$hash = md5( $variant );
					if ( isset( $at[ $hash ] ) ) {
						$states[ $at[ $hash ] ][1] = self::count_max( $states[ $at[ $hash ] ][1], $acc );
						continue;
					}
					$at[ $hash ] = count( $states );
					$states[]    = [ $variant, $acc ];
				}
			}
			$next = [];
			$at   = [];
			foreach ( $states as [ $one, $acc ] ) {
				// 沒有站上註冊的短代碼名稱（含偵測期間暫時註冊的被拒名稱）：do_shortcode 什麼都不做（同它自己開頭的判斷），不用跑。
				if ( ! self::probe_has_tags( $one ) ) {
					$best = self::count_max( $best, $acc );
					continue;
				}
				if ( self::out_of_time() ) {
					return [ null, 'budget' ];
				}
				if ( ++$runs > self::PROBE_MAX_RUNS ) {
					return [ null, 'runs' ];
				}
				$ran = self::probe_once( $one );
				if ( null === $ran ) {
					return [ null, 'error' ];
				}
				$acc = self::count_add( $acc, $ran[1] );
				if ( $ran[0] === $one ) {
					$best = self::count_max( $best, $acc );
					continue;
				}
				$hash = md5( $ran[0] );
				if ( isset( $at[ $hash ] ) ) {
					$next[ $at[ $hash ] ][1] = self::count_max( $next[ $at[ $hash ] ][1], $acc );
					continue;
				}
				$at[ $hash ] = count( $next );
				$next[]      = [ $ran[0], $acc ];
			}
			$frontier = $next;
		}
		foreach ( $frontier as [ , $acc ] ) {
			$best = self::count_max( $best, $acc );
		}
		return [ $best, '' ];
	}

	/**
	 * 跑一次 do_shortcode，回 [ 輸出, 這次攔到的 ]；丟例外、正則出錯回 null。
	 *
	 * @param string $text 文字。
	 * @return array{0: string, 1: array<string, int>}|null
	 */
	private static function probe_once( string $text ): ?array {
		$saved               = self::$probe['hits']; // 第三方短代碼又叫到檢查（巢狀）時，外層記到一半的不能被清掉。
		self::$probe['hits'] = [];
		preg_match( '/^/', '' ); // 清掉前一個正則的錯誤狀態。
		$stack = $GLOBALS['wp_current_filter'] ?? [];
		try {
			$out = do_shortcode( $text );
		} catch ( \Throwable $e ) {
			$GLOBALS['wp_current_filter'] = $stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- 同上。
			return null;
		} finally {
			$hits                = self::$probe['hits'];
			self::$probe['hits'] = $saved;
		}
		if ( ! is_string( $out ) || PREG_NO_ERROR !== preg_last_error() ) {
			return null;
		}
		return [ $out, $hits ];
	}

	/**
	 * 一段文字跑 do_shortcode 之前的幾種樣子：原樣、wp_kses_post（有 [ 和標籤、實體、控制字元時）、stripcslashes（有反斜線時）、
	 * 解實體（有 & 時；十六進位的 &#x5B;、&#x5D; 不解）。跟原樣一樣或沒有 [ 的不算。
	 *
	 * @param string $text 文字。
	 * @return string[]
	 */
	private static function probe_variants( string $text ): array {
		$out = [ $text ];
		$add = static function ( string $one ) use ( &$out ): void {
			if ( false !== strpos( $one, '[' ) && ! in_array( $one, $out, true ) ) {
				$out[] = $one;
			}
		};
		// wp_kses_post 只會刪字（標籤、控制字元、\0）、不會產生 [（十進位實體補成 &#091;，WordPress 不換回）：只有「[」加名稱的字元後面
		// 緊接它會刪的東西時，才可能接出新的名稱（大內容每次 kses 約 0.1～0.3 秒）。pre_kses 有其他外掛的 callback 時一律跑。
		if ( false !== strpos( $text, '[' ) && ( ! self::kses_core_only() || 1 === preg_match( '/\[[^<>&\/\[\]\x00-\x20=]*+[<>\x00-\x08\x0B\x0C\x0E-\x1F\\\\]/', $text ) ) ) {
			$add( self::kses_view( $text ) );
		}
		if ( false !== strpos( $text, '\\' ) ) {
			$add( stripcslashes( $text ) );
		}
		if ( false !== strpos( $text, '&' ) ) {
			$add( self::probe_decode( $text ) );
		}
		return $out;
	}

	/**
	 * 文字裡有沒有站上註冊的短代碼名稱（照 do_shortcode 取名稱的寫法；正則出錯算有，讓 do_shortcode 自己出錯）。
	 *
	 * @param string $text 文字。
	 */
	private static function probe_has_tags( string $text ): bool {
		global $shortcode_tags;
		if ( false === strpos( $text, '[' ) || ! is_array( $shortcode_tags ) || [] === $shortcode_tags ) {
			return false;
		}
		$found = preg_match_all( '@\[([^<>&/\[\]\x00-\x20=]++)@', $text, $m );
		if ( false === $found ) {
			return true;
		}
		return $found > 0 && [] !== array_intersect_key( $shortcode_tags, array_flip( $m[1] ) );
	}

	/**
	 * 解 HTML 實體（html_entity_decode），十六進位的 &#x5B;、&#x5D;（rule() 教的照字面寫法，WordPress 不會換回）留著。
	 *
	 * @param string $text 文字。
	 */
	private static function probe_decode( string $text ): string {
		$parts = preg_split( '/(&#[xX]0*5[bBdD];)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		foreach ( $parts as $i => $part ) {
			if ( 0 === $i % 2 && '' !== $part ) {
				$parts[ $i ] = html_entity_decode( $part, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return implode( '', $parts );
	}

	/**
	 * 次數相加。
	 *
	 * @param array<string, int> $a 次數。
	 * @param array<string, int> $b 次數。
	 * @return array<string, int>
	 */
	private static function count_add( array $a, array $b ): array {
		foreach ( $b as $k => $n ) {
			$a[ $k ] = ( $a[ $k ] ?? 0 ) + $n;
		}
		return $a;
	}

	/**
	 * 每個鍵取多的。
	 *
	 * @param array<string, int> $a 次數。
	 * @param array<string, int> $b 次數。
	 * @return array<string, int>
	 */
	private static function count_max( array $a, array $b ): array {
		foreach ( $b as $k => $n ) {
			$a[ $k ] = max( $a[ $k ] ?? 0, $n );
		}
		return $a;
	}

	/**
	 * $a 比 $b 多的部分。
	 *
	 * @param array<string, int> $a 次數。
	 * @param array<string, int> $b 次數。
	 * @return array<string, int>
	 */
	private static function count_sub( array $a, array $b ): array {
		$out = [];
		foreach ( $a as $k => $n ) {
			if ( $n > ( $b[ $k ] ?? 0 ) ) {
				$out[ $k ] = $n - ( $b[ $k ] ?? 0 );
			}
		}
		return $out;
	}

	/* ───────────── 判斷 ───────────── */

	/**
	 * 新的拒收、舊的只警告。
	 *
	 * @param array<int, array<string, string>> $fresh  新的發現。
	 * @param array<int, array<string, string>> $legacy 舊內容就有的發現。
	 * @param string                            $field  欄位名。
	 * @return string[]|\WP_Error
	 */
	private static function decide( array $fresh, array $legacy, string $field ) {
		$warnings = [];
		if ( [] !== $legacy ) {
			$only_url   = [] === array_filter( $legacy, static fn( array $f ): bool => self::URL_TAG !== $f['tag'] );
			$only_ctx   = [] === array_filter( $legacy, static fn( array $f ): bool => self::CONTEXT_TAG !== $f['tag'] );
			$format     = $only_url
				? /* translators: 1: 欄位 2: 清單 */ __( '%1$s：既有網址的帳號密碼段或主機有方括號（沒有變動，這次照收、沒有拿掉）：%2$s。', 'ys-mcp' )
				: ( $only_ctx
					? /* translators: 1: 欄位 2: 清單 */ __( '%1$s：既有內容有 Interactivity API 的 data-wp-context（沒有變動，這次照收、沒有拿掉）：%2$s。', 'ys-mcp' )
					: /* translators: 1: 欄位 2: 清單 */ __( '%1$s：既有內容含會讀資料的短代碼（沒有變動，這次照收、沒有拿掉）：%2$s。', 'ys-mcp' ) );
			$warnings[] = sprintf( $format, $field, self::listing( $legacy ) );
		}
		if ( [] === $fresh ) {
			return $warnings;
		}
		$details = [];
		$listed  = [];
		foreach ( $fresh as $f ) {
			// 同一個短代碼在原文與過濾後的樣子都找得到時只列一次。
			if ( count( $details ) >= 20 ) {
				break;
			}
			if ( isset( $listed[ $f['sig'] . '|' . $f['path'] ] ) ) {
				continue;
			}
			$listed[ $f['sig'] . '|' . $f['path'] ] = true;
			$item = [
				'kind'      => 'shortcode',
				'field'     => $field,
				'shortcode' => $f['tag'],
				'message'   => mb_substr( self::describe_one( $f ), 0, 200 ),
			];
			if ( '' !== $f['path'] ) {
				$item['path'] = mb_substr( $f['path'], 0, 120 );
			}
			$details[] = $item;
		}
		$blocks  = [] !== array_filter( $fresh, static fn( array $f ): bool => 0 === strpos( $f['tag'], 'wp:' ) );
		$urls    = [] !== array_filter( $fresh, static fn( array $f ): bool => self::URL_TAG === $f['tag'] );
		$context = [] !== array_filter( $fresh, static fn( array $f ): bool => self::CONTEXT_TAG === $f['tag'] );
		if ( $blocks ) {
			/* translators: 1: 欄位 2: 清單 */
			$format = __( '%1$s 有會讀資料的短代碼或 JetEngine 區塊，沒有寫入：%2$s。', 'ys-mcp' );
		} elseif ( $urls ) {
			/* translators: 1: 欄位 2: 清單 */
			$format = __( '%1$s 有會讀資料的短代碼或帳號密碼段、主機有方括號的網址，沒有寫入：%2$s。', 'ys-mcp' );
		} else {
			$format = $context
				? /* translators: 1: 欄位 2: 清單 */ __( '%1$s 有會讀資料的短代碼或 Interactivity API 的 data-wp-context，沒有寫入：%2$s。', 'ys-mcp' )
				: /* translators: 1: 欄位 2: 清單 */ __( '%1$s 有會讀資料的短代碼，沒有寫入：%2$s。', 'ys-mcp' );
		}
		return new \WP_Error(
			self::CODE,
			YSAdminUi::sentences(
				[
					sprintf( $format, $field, self::listing( $fresh ) ),
					self::rule(),
					$blocks ? __( 'JetEngine 的 Gutenberg 區塊（jet-engine/…）也不收新的：請用 Elementor 工具或 JetEngine 工具；頁面上原本就有、沒改屬性的照收。', 'ys-mcp' ) : '',
					$urls ? __( '網址的帳號密碼段與主機不能有 [ ]、%5B、%5D（IPv6 位址除外），用 esc_url 會刪的字元（" ^ { } ` 換行）拆開也一樣：esc_url 只會把路徑之後的方括號換成 %5B %5D。', 'ys-mcp' ) : '',
					$context ? __( 'HTML 屬性 data-wp-context（Interactivity API 的資料）不收新的：核心區塊都是輸出時才加，不用寫進內容；HTML 屬性的值會解開實體（含 &#x5B;）再檢查。', 'ys-mcp' ) : '',
				]
			),
			[ 'details' => $details ]
		);
	}

	/**
	 * 發現串成一行（同一個短代碼只列一次）。
	 *
	 * @param array<int, array<string, string>> $findings 發現。
	 */
	private static function listing( array $findings ): string {
		$seen = [];
		foreach ( $findings as $f ) {
			$seen[ $f['sig'] ] = self::describe_one( $f );
		}
		$list = array_values( $seen );
		$text = implode( __( '；', 'ys-mcp' ), array_slice( $list, 0, self::MAX_LIST ) );
		return count( $list ) > self::MAX_LIST ? sprintf( /* translators: 1: 清單 2: 總數 */ __( '%1$s…（共 %2$s 個）', 'ys-mcp' ), $text, count( $list ) ) : $text;
	}
}
