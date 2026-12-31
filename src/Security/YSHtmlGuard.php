<?php
/**
 * MCP 寫入內容的不安全 HTML 檢查（0.3.0-beta.9）
 *
 * 不管綁定的帳號有沒有 unfiltered_html，經 MCP 寫進前台內容的 HTML 一律拒收（不是偷偷拿掉）：
 * - 任何 on* 事件屬性；
 * - ‹script›、‹iframe›、‹frame›、‹frameset›、‹object›、‹embed›、‹applet›、‹base›、‹noscript›、‹portal›、‹fencedframe›；
 * - ‹meta http-equiv›；送到外站的 ‹form action›、formaction；SVG 的 ‹set›／‹animate› 改寫 href；
 * - 任何屬性值是 javascript:／vbscript:／livescript:／mocha:／data:text/html／data:application/xhtml+xml 網址
 *   （照 HTML 規格解碼實體、拿掉 tab 與換行、去掉開頭的控制字元與空白、不分大小寫）；
 * - srcdoc（內容另外當 HTML 掃）；沒關好的標籤或註解（會把後面頁面的 HTML 吃進來；屬性值、srcdoc 裡的也算）；
 * - ‹style›、‹textarea›、‹title›、‹xmp›、‹noembed›、‹noframes› 裡有標籤（‹字母 或 ‹/）
 *   （在 svg／math 裡這些元素的內容會被當成 HTML，檢查器看到的跟瀏覽器不一樣，mXSS）。
 * 區塊註解的屬性 JSON、HTML 屬性值裡的 JSON（例如 Interactivity API 的 data-wp-context）、字串裡的 JSON：每個字串值（遞迴）
 * 檢查網址的 scheme、含 ‹ 的當 HTML 掃、含引號的模擬「原樣放進 HTML 屬性」看會不會逃出來（逃出來後沒關好也算）；
 * 鍵名是已知的事件屬性（onclick…）、{name: 'onclick', value: …} 或 ['onclick', …] 這種成對寫法也算。
 * 太深（超過 24 層）或發現太多（超過 300 處）沒辦法逐一檢查時，記一個「沒辦法檢查」的發現（內容有變就拒收）。
 *
 * 掃描用 WordPress 的 HTML API（WP_HTML_Tag_Processor，照 HTML 規格斷詞與解碼）；整篇掃兩份：原文、拿掉區塊註解後
 * （do_blocks 之後瀏覽器看到的）。
 *
 * 只擋這次新增或改動的部分：跟資料庫的舊內容比，每個發現有一把跟位置無關的鍵，舊內容就有的（同一把鍵、數量沒有變多）
 * 只警告「既有內容含不安全 HTML」，新的才拒收。鍵要包含所有會改變效果的東西，舊的發現才不能被拿來偽裝：
 * 事件屬性、危險網址、JSON 裡的發現算進整個元素的屬性（改了同一個元素的其他屬性就算新的）；一律不收的容器標籤
 * （‹object›、‹noscript›…）與送到外站的 ‹form› 算進從開頭到結尾之間的所有內容；屬性 JSON 的發現算進屬性路徑
 * （舊值搬到別的屬性就算新的）；沒關好的標籤算進從那個標籤開頭到文件結尾的整段。只改元素的文字、不動屬性照收（刻意的取捨）。
 *
 * 允許原始 HTML（ys_mcp_settings 的 allow_raw_html，預設關、只有完整權限的管理員能改）：打開而且帳號有 unfiltered_html 時，
 * post-create、post-update、block-insert、block-update 新寫的不安全 HTML 才收，而且一定要核准：
 * YSToolCaller 在核准前驗證時把發現記成待核准（pending），強制開核准單、核准預覽加紅色列，發現的鍵存進核准單；
 * 核准後重送、消耗了核准單才在執行時放行，而且只放行核准單裡有的發現（核准後資料庫變了、多出來的照樣拒收）。
 * 其他工具與不經 MCP 流程直接執行時一律拒收。
 *
 * 0.3.0-beta.10（第二次獨立審查）：
 * - svg／math 裡的 ‹![CDATA[›：WordPress 的 HTML API 一律用 HTML 規則斷詞，CDATA 變成到第一個 › 為止的假註解，瀏覽器在
 *   svg／math 裡卻讀到 ]]›（中間的屬性值在瀏覽器裡變成標籤）。不是 CDATA_LOOKALIKE（兩邊在同一個位置結束）的一律記發現。
 * - ‹style› 這類元素裡的 ‹!-- 、‹![CDATA[ 、‹! 、‹? 也算（在 svg 裡註解會吃掉 ‹/style›）；在元素裡就關好的註解與 CDATA 不算
 *   （舊式 ‹style›‹!-- … --›‹/style›、Illustrator 匯出的 ‹![CDATA[ … ]]›）。‹textarea›、‹title› 的內容是解碼過的，不做這個放寬。
 * - 區塊註解的正則跑不完（pcre.backtrack_limit）或不明確（\x0B）：記一個「沒辦法解析區塊註解」的發現（鍵含整份內容的雜湊），
 *   不再當作沒有區塊。
 * - 字串裡有區塊標記（‹!-- wp:）時整份當內容掃（小工具 instance.raw.content 這類）。
 * - 「原樣放進 HTML 屬性」的模擬只算真的事件屬性（on＋已知事件名，而且有值）：Don't miss our online store 這種英文不再擋。
 *   真的 HTML 照舊：任何 on 開頭的屬性都算。
 * - 危險網址：HTML 只看網址類屬性（href、src、action…、名稱含 href／src／url／uri／link 的自訂屬性），alt="JavaScript: 入門" 不擋；
 *   JSON 只跳過純文字的鍵（alt、title、label、caption、description、content、text、name…；最後一個字是這些的也算，例 buttonText），
 *   其他鍵照舊都看（模組區塊、Interactivity API 的綁定、meta 與 option 名稱都可能把任何鍵變成連結）；成對寫法看 name；
 *   HTML 屬性裡的 JSON（data-wp-context）每個字串都看；最外層的單一值看欄位名。
 * - 字串是 JSON 字串（"…" 包起來、再跳脫一層）時先解開一層再查。
 * - 比對新舊時三種掃法（原文 o、拿掉區塊註解 s、區塊屬性 b）分開算數量，同一個發現在兩種掃法各出現一次不會變成兩份額度。
 * - ‹template›、‹noscript›、‹object›、‹applet› 裡的發現鍵加 in|：從這些不生效的地方搬出來就算新的。
 * - 元素的簽名先把屬性照名稱排序（只換屬性順序不算改）。
 * - 錯誤帶 data.details（每個發現的種類、欄位、區塊路徑與名稱、屬性），YSToolCaller 放進 structuredContent。
 *
 * 1.4.0：check_document()、check_value() 也檢查會讀資料的短代碼（YSShortcodeGuard：jet_engine、jet_engine_data、acf…，
 * 錯誤碼 ys_mcp_data_shortcode，新舊比對同一套），所以所有經這兩個方法的寫入（文章、區塊、GreenShift、YS CART、WooCommerce、
 * meta、option、選單、第三方 ability 的參數…）都會套到。
 *
 * @package YangSheep\MCP\Security
 */

namespace YangSheep\MCP\Security;

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;

defined( 'ABSPATH' ) || exit;

final class YSHtmlGuard {

	/** 錯誤碼。 */
	public const CODE = 'ys_mcp_unsafe_html';

	/** 設定鍵（ys_mcp_settings）。 */
	public const SETTING = 'allow_raw_html';

	/** 一律不收的標籤 => 說明（標籤名大寫，WP_HTML_Tag_Processor::get_tag() 的寫法）。 */
	private const BLOCKED_TAGS = [
		'SCRIPT'      => '‹script›',
		'IFRAME'      => '‹iframe›（要嵌入影片或外部內容請用 core/embed 區塊）',
		'FRAME'       => '‹frame›',
		'FRAMESET'    => '‹frameset›',
		'OBJECT'      => '‹object›',
		'EMBED'       => '‹embed›',
		'APPLET'      => '‹applet›',
		'BASE'        => '‹base›（會改掉整頁相對網址的基準）',
		'NOSCRIPT'    => '‹noscript›（瀏覽器開著 JS 時內容的解析方式跟檢查器不同）',
		'PORTAL'      => '‹portal›',
		'FENCEDFRAME' => '‹fencedframe›',
	];

	/** 內容不當標籤解析的元素（在 svg／math 裡會當 HTML；裡面有標籤就算一個發現）。 */
	private const RAWTEXT = [ 'STYLE', 'XMP', 'NOEMBED', 'NOFRAMES', 'TEXTAREA', 'TITLE' ];

	/** WP_HTML_Tag_Processor 把結尾一起吃掉、內容當文字的元素（內容算進鍵）。 */
	private const TEXT_TAGS = [ 'SCRIPT', 'IFRAME', 'STYLE', 'XMP', 'NOEMBED', 'NOFRAMES', 'TEXTAREA', 'TITLE' ];

	/** 一律不收、而且有內容的容器標籤：從開頭到結尾之間的所有 token 算進鍵（舊的 ‹object› 裡換了內容就算新的）。 */
	private const CONTAINERS = [ 'OBJECT', 'APPLET', 'FRAMESET', 'NOSCRIPT', 'PORTAL', 'FENCEDFRAME' ];

	/** 值是清單（逗號、分號或空白分開）的屬性，每一段都看網址 scheme。 */
	private const LIST_ATTRS = [ 'values', 'to', 'from', 'by', 'srcset', 'imagesrcset', 'ping' ];

	/**
	 * 0.3.0-beta.10：值是網址的屬性（只有這些、與名稱符合 URL_ATTR_NAME 的才看危險網址；alt、title 這類文字屬性不看）。
	 * HTML（a、area、link、base、form、button、input、img、video、audio、source、track、object、embed、iframe、blockquote、q、del、ins、
	 * body、table、html、head、command、applet）、SVG（a、use、image、feImage、script、animate、set）、MathML 的 href、xml:base。
	 */
	private const URL_ATTRS = [ 'href', 'src', 'action', 'formaction', 'xlink:href', 'xml:base', 'data', 'poster', 'srcset', 'imagesrcset', 'values', 'to', 'from', 'by', 'background', 'cite', 'longdesc', 'usemap', 'codebase', 'classid', 'archive', 'profile', 'icon', 'manifest', 'ping', 'lowsrc', 'dynsrc' ];

	/** 0.3.0-beta.10：名稱含這些字的自訂屬性也當網址看（data-href、data-src、data-url…，延遲載入與前台腳本會搬進 href／src）。 */
	private const URL_ATTR_NAME = '/(?:href|src|url|uri|link|action|poster|background)/';

	/**
	 * 0.3.0-beta.10：JSON 裡值是純文字的鍵（最後一個字，例 buttonText 的 text、image_alt 的 alt）：這些鍵的值不看危險網址
	 * （「JavaScript: 入門」這種標題、替代文字不擋）。其他鍵照舊都看。
	 */
	private const TEXT_KEYS = [ 'alt', 'title', 'label', 'caption', 'description', 'desc', 'excerpt', 'content', 'text', 'name', 'heading', 'headline', 'subheading', 'subtitle', 'tagline', 'placeholder', 'summary', 'message', 'note', 'notes', 'tooltip', 'quote' ];

	/**
	 * 0.3.0-beta.10：裡面的元素不生效的容器（‹template› 的內容、開著 JS 時的 ‹noscript›、‹object›／‹applet› 的備用內容）。
	 * 0.3.0-beta.11：只有 HTML 命名空間的才算（svg／math 裡的 ‹template›、‹noscript› 是普通的外來元素，裡面的 ‹img› 會跳出去生效）；
	 * 帶 shadowrootmode／shadowroot 的 ‹template› 是宣告式 shadow DOM，內容會生效（見 contexts()）。
	 */
	private const INERT = [ 'TEMPLATE', 'NOSCRIPT', 'OBJECT', 'APPLET' ];

	/**
	 * 已知的事件名稱（不含 on）：區塊屬性 JSON 的鍵名、成對寫法、「原樣放進 HTML 屬性」的模擬用；真的 HTML 屬性一律看 on 開頭。
	 * 0.3.0-beta.10：補齊 HTML 規格（全域、window、document）、SVG（begin／end／repeat、zoom）、指標、觸控、手勢、全螢幕、
	 * 動畫與轉場、Firefox（afterscriptexecute…）、WebKit（webkit*）、IE 舊事件（propertychange、filterchange…）、裝置方向等。
	 * 0.3.0-beta.11：補 interest、loseinterest（interest invokers）；對照 WHATWG 的事件處理屬性表（2026-11-29）全部都有，
	 * 再補 MDN Element／Window 列的 composition*、gamepad*、vrdisplay*（舊 WebVR）、snapchanged／snapchanging（Chrome 舊名）、webkitvisibilitychange。
	 */
	private const EVENTS = 'abort|activate|afterprint|afterscriptexecute|afterupdate|animationcancel|animationend|animationiteration|animationstart|appinstalled|auxclick|beforeactivate|beforecopy|beforecut|beforedeactivate|beforeeditfocus|beforeinput|beforeinstallprompt|beforematch|beforepaste|beforeprint|beforescriptexecute|beforetoggle|beforeunload|beforeupdate|beforexrselect|begin|blur|bounce|cancel|canplay|canplaythrough|cellchange|change|click|close|command|compositionend|compositionstart|compositionupdate|contentvisibilityautostatechange|contextlost|contextmenu|contextrestored|controlselect|copy|cuechange|cut|dataavailable|datasetchanged|datasetcomplete|dblclick|deactivate|devicemotion|deviceorientation|deviceorientationabsolute|drag|dragend|dragenter|dragexit|dragleave|dragover|dragstart|drop|durationchange|emptied|encrypted|end|ended|enterpictureinpicture|error|errorupdate|filterchange|finish|focus|focusin|focusout|formdata|freeze|fullscreenchange|fullscreenerror|gamepadconnected|gamepaddisconnected|gesturechange|gestureend|gesturestart|gotpointercapture|hashchange|help|input|interest|invalid|keydown|keypress|keyup|languagechange|layoutcomplete|leavepictureinpicture|load|loadeddata|loadedmetadata|loadend|loadstart|losecapture|loseinterest|lostpointercapture|message|messageerror|mousedown|mouseenter|mouseleave|mousemove|mouseout|mouseover|mouseup|mousewheel|move|moveend|movestart|mozfullscreenchange|mozfullscreenerror|mozpointerlockchange|mozpointerlockerror|offline|online|orientationchange|pagehide|pagereveal|pageshow|pageswap|paste|pause|play|playing|pointercancel|pointerdown|pointerenter|pointerleave|pointerlockchange|pointerlockerror|pointermove|pointerout|pointerover|pointerrawupdate|pointerup|popstate|prerenderingchange|progress|propertychange|ratechange|readystatechange|rejectionhandled|repeat|reset|resize|resizeend|resizestart|resume|rowenter|rowexit|rowsdelete|rowsinserted|scroll|scrollend|scrollsnapchange|scrollsnapchanging|search|securitypolicyviolation|seeked|seeking|select|selectionchange|selectstart|show|slotchange|snapchanged|snapchanging|stalled|start|stop|storage|submit|suspend|timeupdate|toggle|touchcancel|touchend|touchmove|touchstart|transitioncancel|transitionend|transitionrun|transitionstart|unhandledrejection|unload|visibilitychange|volumechange|vrdisplayactivate|vrdisplayconnect|vrdisplaydeactivate|vrdisplaydisconnect|vrdisplaypresentchange|waiting|waitingforkey|webkitanimationend|webkitanimationiteration|webkitanimationstart|webkitbeginfullscreen|webkitcurrentplaybacktargetiswirelesschanged|webkitendfullscreen|webkitfullscreenchange|webkitfullscreenerror|webkitkeyadded|webkitkeyerror|webkitkeymessage|webkitmouseforcechanged|webkitmouseforcedown|webkitmouseforceup|webkitmouseforcewillbegin|webkitneedkey|webkitplaybacktargetavailabilitychanged|webkitpresentationmodechanged|webkittransitionend|webkitvisibilitychange|webkitwillrevealbottom|wheel|zoom';

	/** 0.3.0-beta.10：錯誤的 data.details 最多幾項。 */
	private const MAX_DETAILS = 20;

	/** 屬性值裡的 HTML 再掃幾層（srcdoc、rawtext 元素裡的內容）。 */
	private const MAX_DEPTH = 3;

	/** 一份內容最多記幾個發現（超過就不再往下記，已經夠拒收了）。 */
	private const MAX_FINDINGS = 300;

	/** 屬性 JSON 最多看幾層。 */
	private const MAX_VALUE_DEPTH = 24;

	/** 0.3.0-beta.11：check_value() 這次的 url_depth（這一層含以上的值不管鍵名都看危險網址；-1＝不用）。 */
	private static int $url_depth = -1;

	/**
	 * 0.3.0-beta.12：check_value() 這次的純文字路徑（從根算起的鍵，'*'＝任何鍵）：符合的字串不看危險網址（url_depth 以內也一樣）。
	 *
	 * @var array<int, string[]>
	 */
	private static array $text_paths = [];

	/** @var string[] 0.3.0-beta.12：scan_value() 目前走到的鍵（從根算起；有純文字路徑時才記）。 */
	private static array $key_path = [];

	/** 目前階段：''＝不在 MCP 流程裡、validate＝核准前（驗證、核准條件、預覽）、execute＝執行。 */
	private static string $phase = '';

	/** 這次執行有沒有消耗核准單（而且核准前有待核准的原始 HTML）。 */
	private static bool $approved = false;

	/** @var array<string, bool> 消耗的核准單裡記的發現的鍵（執行時只放行這些）。 */
	private static array $approved_keys = [];

	/** @var array<string, string> 核准前記下的原始 HTML（鍵＝發現的鍵）。 */
	private static array $pending = [];

	/** @var array<int, string>|null 本站主機（同一請求內記住）。 */
	private static ?array $own_hosts = null;

	/* ───────────── MCP 流程（YSToolCaller） ───────────── */

	/** tools/call 開始：進入核准前階段、清掉上一次的狀態。 */
	public static function begin_validate(): void {
		self::$phase         = 'validate';
		self::$approved      = false;
		self::$approved_keys = [];
		self::$pending       = [];
	}

	/**
	 * 要執行了。
	 *
	 * @param bool     $approved 這次有沒有消耗核准單。
	 * @param string[] $keys     核准單裡記的發現的鍵（YSApprovalPreview::raw_html_keys；執行時只放行這些）。
	 */
	public static function begin_execute( bool $approved, array $keys = [] ): void {
		self::$phase         = 'execute';
		self::$approved      = $approved && [] !== self::$pending;
		self::$approved_keys = self::$approved ? array_fill_keys( array_map( 'strval', $keys ), true ) : [];
	}

	/** tools/call 結束。 */
	public static function end(): void {
		self::$phase         = '';
		self::$approved      = false;
		self::$approved_keys = [];
		self::$pending       = [];
	}

	/**
	 * 核准前記下、要管理員核准的原始 HTML（給 YSToolCaller 強制核准、YSApprovalPreview 加紅色列）。
	 *
	 * @return string[]
	 */
	public static function pending(): array {
		return array_values( self::$pending );
	}

	/**
	 * 核准前記下的發現的鍵（存進核准單，執行時只放行這些）。
	 *
	 * @return string[]
	 */
	public static function pending_keys(): array {
		return array_map( 'strval', array_keys( self::$pending ) );
	}

	/** 允許原始 HTML 開關打開、而且目前帳號有 unfiltered_html。 */
	public static function raw_enabled(): bool {
		return 1 === (int) YSSettings::get( self::SETTING ) && current_user_can( 'unfiltered_html' );
	}

	/* ───────────── 檢查（寫入工具用） ───────────── */

	/**
	 * 整篇內容（post_content、說明、描述）：跟舊內容比，新的不安全 HTML 拒收、舊的只警告。
	 *
	 * @param string $content 要寫的內容。
	 * @param string $old     資料庫裡的舊內容（新建時空字串）。
	 * @param string $field   訊息裡的欄位名。
	 * @param bool   $raw_ok  這個工具接受「允許原始 HTML」（post-create／post-update／block-insert／block-update）。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_document( string $content, string $old, string $field, bool $raw_ok = false ) {
		// 1.4.0：會讀資料的短代碼（YSShortcodeGuard；jet_engine、acf…）：新出現的拒收（不吃允許原始 HTML、不能核准），舊的只警告。
		$data = YSShortcodeGuard::check_document( $content, $old, $field );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$new = self::scan_document( $content );
		if ( [] === $new ) {
			return $data;
		}
		$split = self::diff( $new, '' === $old ? [] : self::scan_document( $old ) );
		$html  = self::decide( self::locate( $content, $split['fresh'] ), self::locate( $content, $split['legacy'] ), $field, $raw_ok );
		return is_wp_error( $html ) ? $html : array_values( array_merge( $data, $html ) );
	}

	/**
	 * 0.3.0-beta.10：寫進去時可能被拿掉反斜線的欄位（WooCommerce 的商品名稱與描述經 wp_update_post、訂單備註經 wp_insert_comment；
	 * 存法依儲存方式而定，例如 HPOS 訂單表不拿）：原樣與 wp_unslash() 之後都查（`o\nerror` 拿掉反斜線就是 onerror）。
	 * 舊值是資料庫裡存的樣子，兩次都跟它比。
	 *
	 * @param string $content 要寫的內容（呼叫端收到的原樣）。
	 * @param string $old     資料庫裡的舊內容。
	 * @param string $field   欄位名。
	 * @param bool   $raw_ok  同 check_document()。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_stored( string $content, string $old, string $field, bool $raw_ok = false ) {
		$warnings = self::check_document( $content, $old, $field, $raw_ok );
		if ( is_wp_error( $warnings ) ) {
			return $warnings;
		}
		$unslashed = wp_unslash( $content );
		if ( is_string( $unslashed ) && $unslashed !== $content ) {
			$more = self::check_document( $unslashed, $old, sprintf( /* translators: %s: 欄位 */ __( '%s（拿掉反斜線後）', 'ys-mcp' ), $field ), $raw_ok );
			if ( is_wp_error( $more ) ) {
				return $more;
			}
			$warnings = array_values( array_unique( array_merge( $warnings, $more ) ) );
		}
		return $warnings;
	}

	/**
	 * 任意值（設定、模型資料、選單欄位…）：每個字串遞迴檢查；跟舊值比，新的拒收、舊的只警告。
	 *
	 * @param mixed  $value     要寫的值。
	 * @param mixed  $old       舊值（沒有時給 null）。
	 * @param string $field     訊息裡的欄位名（也是路徑開頭）。
	 * @param bool   $raw_ok    同 check_document()。
	 * @param int    $url_depth 0.3.0-beta.11：這一層（含）以上的字串不管鍵名都看危險網址（-1＝不用）。meta 給 1（{鍵: 值} 的每個值）、
	 *                          option 給 0（整個值）：區塊綁定（core/post-meta）會把 meta 值直接放進 core/button 的 url、core/image 的 src，
	 *                          鍵名叫 button_text 也一樣；更裡層的鍵照舊用純文字鍵排除。
	 * @param array<int, array<int, string|int>> $text_paths 0.3.0-beta.12：確定是純文字、不會放進網址的欄位（從根算起的鍵路徑，'*'＝任何鍵；
	 *                          例 [ [ 'title' ], [ 'attributes', '*', 'values', '*' ] ]）。符合的字串不看危險網址（url_depth 以內也一樣），
	 *                          HTML、事件屬性、逃出引號照查。呼叫端要寫明為什麼是純文字（前台怎麼跳脫輸出）。
	 * @param bool   $shortcodes 1.4.0：也檢查會讀資料的短代碼（YSShortcodeGuard，同一個舊值比對）。Elementor 元素設定給 false：
	 *                          那邊的舊值是整頁的元素指紋（YSElementorRules::literal_fingerprints），由 Elementor 寫入工具自己比。
	 * @return string[]|\WP_Error 警告。
	 */
	public static function check_value( $value, $old, string $field, bool $raw_ok = false, int $url_depth = -1, array $text_paths = [], bool $shortcodes = true ) {
		$data = $shortcodes ? YSShortcodeGuard::check_value( $value, $old, $field ) : [];
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		// 0.3.0-beta.10：最外層的單一值用欄位名當鍵（tagline、title 這類文字欄位不看危險網址；value、data、params 這類照看）。
		self::$url_depth  = $url_depth;
		self::$text_paths = [];
		foreach ( $text_paths as $pattern ) {
			if ( is_array( $pattern ) && [] !== $pattern ) {
				self::$text_paths[] = array_map( 'strval', array_values( $pattern ) );
			}
		}
		self::$key_path = [];
		try {
			$new = self::scan_value( $value, $field, 0, '', $url_depth >= 0 ? null : $field );
			if ( [] === $new ) {
				return $data;
			}
			self::$key_path = [];
			$prev           = null === $old ? [] : self::scan_value( $old, $field, 0, '', $url_depth >= 0 ? null : $field );
		} finally {
			self::$url_depth  = -1;
			self::$text_paths = [];
			self::$key_path   = [];
		}
		$split = self::diff( $new, $prev );
		$html  = self::decide( $split['fresh'], $split['legacy'], $field, $raw_ok );
		return is_wp_error( $html ) ? $html : array_values( array_merge( $data, $html ) );
	}

	/**
	 * 一個網址欄位（選單項目的 url…）：只看 scheme。
	 *
	 * @param string $url   網址。
	 * @param string $field 欄位名。
	 * @return true|\WP_Error
	 */
	public static function check_url( string $url, string $field ) {
		$bad = '' !== $url ? self::bad_url( self::decode( $url ) ) : '';
		if ( '' === $bad && '' !== $url ) {
			$bad = self::bad_url( $url );
		}
		if ( '' === $bad ) {
			return true;
		}
		return new \WP_Error(
			self::CODE,
			sprintf( /* translators: 1: 欄位 2: 網址的 scheme */ __( '%1$s 有不安全的網址，沒有寫入：%1$s 是 %2$s 網址。MCP 寫入一律不收 javascript:／vbscript:／data:text/html 網址。', 'ys-mcp' ), $field, $bad ),
			[
				'details' => [
					[
						'kind'    => 'url',
						'field'   => $field,
						'message' => sprintf( /* translators: 1: 位置 2: 網址的 scheme */ __( '%1$s 是 %2$s 網址', 'ys-mcp' ), $field, $bad ),
					],
				],
			]
		);
	}

	/**
	 * 0.3.0-beta.11：區塊註解解析不了（YSGsBlockText::is_parse_error()：區塊註解太大、有 \x0B、最上層有沒配對的結尾註解）時的錯誤，
	 * 所有寫入路徑（post-create／update、block-insert／update、GreenShift 寫入）都回這個：ys_mcp_unsafe_html，details kind=blockparse。
	 * WordPress 前台從解析不了的地方起原樣輸出，我們檢查不到那段實際輸出的樣子，所以算不安全、不分新舊一律拒收。
	 *
	 * @param \WP_Error $error tokenize() 的錯誤。
	 * @param string    $field 欄位名。
	 */
	public static function blockparse_error( \WP_Error $error, string $field ): \WP_Error {
		$message = $error->get_error_message();
		return new \WP_Error(
			self::CODE,
			$field . ' 的' . $message . '請拿掉沒配對的結尾註解、垂直定位字元，或把太大的區塊拆小再寫入。',
			[
				'details' => [
					[
						'kind'    => 'blockparse',
						'field'   => $field,
						'reason'  => $error->get_error_code(),
						'message' => mb_substr( $message, 0, 200 ),
					],
				],
			]
		);
	}

	/* ───────────── 掃描 ───────────── */

	/**
	 * 整篇內容的發現：原文與拿掉區塊註解後各掃一次 HTML，加上每個區塊註解的屬性 JSON。
	 *
	 * @param string $content 內容。
	 * @return array<int, array{kind: string, key: string, what: string, attr: string, where: string}>
	 */
	public static function scan_document( string $content ): array {
		if ( '' === trim( $content ) ) {
			return [];
		}
		// 0.3.0-beta.10：三種掃法的發現鍵各加前綴（o＝原文、s＝拿掉區塊註解後、b＝區塊屬性），比對新舊時各自算數量：
		// 同一個發現在原文與拿掉註解後各出現一次，不會讓新內容多一份「舊的」額度（例如在其中一種掃法裡藏起來的複本）。
		$out      = self::view( self::scan_html( $content ), 'o' );
		$segments = [];
		$strip    = YSGsBlockText::strip_delimiters( $content, $segments );
		$openers  = is_wp_error( $strip ) ? $strip : YSGsBlockText::openers( $content );
		if ( is_wp_error( $openers ) ) {
			// 0.3.0-beta.10：區塊註解的正則跑不完（例如 520 KB 的 `} ` 重複超過 pcre.backtrack_limit）或不明確（\x0B）：
			// 沒辦法得到前台看到的樣子（WordPress 的解析器失敗時照樣拿掉前面的註解），記一個發現；鍵含整份內容的雜湊（內容沒變才算舊的）。
			// 0.3.0-beta.11：最上層沒配對的結尾註解也算；種類改叫 blockparse，訊息不帶 PHP 內部的錯誤字串。
			$why   = $openers->get_error_data();
			$why   = is_array( $why ) && isset( $why['reason'] ) ? (string) $why['reason'] : '';
			$out[] = self::finding( 'blockparse', 'blockparse|' . md5( $content ), '' !== $why ? sprintf( /* translators: %s: 原因 */ __( '區塊註解太大或格式異常，無法安全解析（%s），檢查不到前台實際輸出的內容', 'ys-mcp' ), self::snippet( $why, 80 ) ) : __( '區塊註解太大或格式異常，無法安全解析，檢查不到前台實際輸出的內容', 'ys-mcp' ) );
			return self::capped( $out, 'doc', $content );
		}
		if ( $strip !== $content ) {
			// 0.3.0-beta.11：位置換回原文（locate() 依位置找所在的區塊）。
			foreach ( self::view( self::scan_html( $strip ), 's' ) as $f ) {
				if ( $f['at'] >= 0 ) {
					$f['at'] = YSGsBlockText::original_offset( $segments, (int) $f['at'] );
				}
				$out[] = $f;
			}
		}
		foreach ( $openers as $opener ) {
			if ( is_array( $opener['attrs'] ) && [] !== $opener['attrs'] ) {
				foreach ( self::view( self::scan_value( $opener['attrs'], 'wp:' . $opener['name'] . ' 的屬性', 0, $opener['name'] ), 'b' ) as $f ) {
					$f['at'] = (int) $opener['offset']; // 0.3.0-beta.11：區塊屬性的發現算這個區塊的。
					$out[]   = $f;
				}
			}
			if ( count( $out ) >= self::MAX_FINDINGS ) {
				break;
			}
		}
		return self::capped( $out, 'doc', $content );
	}

	/**
	 * 發現的鍵加上掃法前綴（o、s、b；locate() 比對時拿掉）。
	 *
	 * @param array<int, array<string, string>> $findings 發現。
	 * @param string                            $view     前綴。
	 * @return array<int, array<string, string>>
	 */
	private static function view( array $findings, string $view ): array {
		foreach ( $findings as $i => $f ) {
			$findings[ $i ]['key'] = $view . '|' . $f['key'];
		}
		return $findings;
	}

	/**
	 * 發現超過上限：留前面的，再加一個「太多、沒辦法逐一比對」的發現（鍵含整份內容的雜湊：內容沒變才算舊的）。
	 * 不加的話，舊內容塞滿上限個發現，新加的就會被截掉而漏擋。
	 *
	 * @param array<int, array<string, string>> $out   發現。
	 * @param string                            $scope 範圍（鍵用）。
	 * @param mixed                             $whole 整份內容（字串或陣列）。
	 * @return array<int, array<string, string>>
	 */
	private static function capped( array $out, string $scope, $whole ): array {
		if ( count( $out ) < self::MAX_FINDINGS ) {
			return $out;
		}
		// 裡層（巢狀掃描）已經加過的上限發現一定留著，不被截掉。
		$caps   = array_values( array_filter( $out, static fn( array $f ): bool => 'cap' === $f['kind'] ) );
		$rest   = array_slice( array_values( array_filter( $out, static fn( array $f ): bool => 'cap' !== $f['kind'] ) ), 0, self::MAX_FINDINGS );
		$caps[] = self::finding( 'cap', 'cap|' . $scope . '|' . md5( is_string( $whole ) ? $whole : (string) wp_json_encode( $whole ) ), sprintf( /* translators: %s: 上限幾處 */ __( '不安全的 HTML 超過 %s 處，沒辦法逐一跟舊內容比對（內容有變就整份拒收；請先清掉這些不安全的 HTML）', 'ys-mcp' ), self::MAX_FINDINGS ) );
		return array_merge( $rest, $caps );
	}

	/**
	 * 一段 HTML 的發現。
	 *
	 * 0.3.0-beta.9（審查後）：鍵要含所有會改變效果的東西（見類別說明）；屬性值裡的 JSON 也查；沒關好的標籤每一層都算
	 * （屬性值、srcdoc 裡的也會吃掉後面的 HTML）。
	 *
	 * @param string $html  HTML。
	 * @param int    $depth 第幾層（屬性值、srcdoc 裡的內容再掃）。
	 * @param bool   $sim   0.3.0-beta.10：模擬「字串原樣放進 HTML 屬性」（scan_value 用）：只算真的事件屬性（on＋已知事件名、有值），
	 *                      一般英文（Don't miss our online store）逃出引號後多出來的 online、only 不算。
	 * @return array<int, array{kind: string, key: string, what: string, attr: string, where: string}>
	 */
	public static function scan_html( string $html, int $depth = 0, bool $sim = false ): array {
		if ( '' === $html || false === strpos( $html, '<' ) ) {
			return [];
		}
		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return self::scan_html_fallback( $html );
		}
		$out  = [];
		$open = []; // 還沒遇到結尾的容器標籤：每個 token 都記進它們的雜湊（CONTAINERS、送到外站的 ‹form›）。
		$p    = new \WP_HTML_Tag_Processor( $html );
		// 0.3.0-beta.11：每個發現記 token 的位置（at）與種類（tok），掃完再依位置加命名空間與不生效容器的前綴（contextualize()）。
		$where = self::token_reader( $p );
		while ( $p->next_token() ) {
			$type   = (string) $p->get_token_type();
			$is_tag = '#tag' === $type;
			$closer = $is_tag && $p->is_tag_closer();
			$tag    = $is_tag ? (string) $p->get_tag() : '';
			$attrs  = [];
			if ( $is_tag && ! $closer ) {
				foreach ( (array) ( $p->get_attribute_names_with_prefix( '' ) ?? [] ) as $name ) {
					$value                    = $p->get_attribute( (string) $name );
					$attrs[ (string) $name ] = is_string( $value ) ? $value : '';
				}
			}
			// 0.3.0-beta.10：簽名與容器雜湊用照名稱排序的屬性（只換屬性順序不算改）。
			$sorted = $attrs;
			ksort( $sorted, SORT_STRING );
			$text = ! $is_tag || in_array( $tag, self::TEXT_TAGS, true ) ? (string) $p->get_modifiable_text() : '';
			if ( [] !== $open ) {
				$token = $type . "\0" . ( $closer ? '/' : '' ) . $tag . "\0" . (string) wp_json_encode( $sorted ) . "\0" . $text . "\n";
				foreach ( $open as $o ) {
					hash_update( $o['ctx'], $token );
				}
				if ( $closer ) {
					for ( $i = count( $open ) - 1; $i >= 0; --$i ) {
						if ( $open[ $i ]['tag'] === $tag ) {
							$out[] = self::close_container( $open[ $i ] );
							array_splice( $open, $i, 1 );
							break;
						}
					}
				}
			}
			$mark = count( $out ); // 這個 token 新加的發現從這裡開始（結尾補上位置）。
			if ( '#comment' === $type || '#cdata-section' === $type ) {
				// 0.3.0-beta.10：‹![CDATA[ 在 HTML 規則下是到第一個 › 為止的假註解，在瀏覽器的 svg／math 裡卻到 ]]› 才結束。
				// 兩邊在同一個位置結束（CDATA_LOOKALIKE：中間沒有 ›）才一樣；其他（‹![CDATA[›‹a title="]]›‹img onerror›"› 這種）
				// 中間的屬性值在瀏覽器裡會變成標籤。鍵含從這裡到文件結尾的雜湊（後面的內容決定效果）。
				// 0.3.0-beta.11：在 HTML 裡（假註解）還是 svg／math 裡（真的 CDATA）由 contextualize() 加前綴分開。
				if ( '#cdata-section' === $type || self::cdata_mismatch( $p ) ) {
					$tail  = substr( $html, self::private_offset( $p, 'token_starts_at', $html ) );
					$out[] = self::finding( 'tag', 'cdata|' . md5( $tail ), sprintf( /* translators: %s: 片段 */ __( '‹![CDATA[ 的結尾跟 HTML 規則看到的不同（%s）：在 svg／math 裡瀏覽器看到的跟檢查器不一樣', 'ys-mcp' ), self::snippet( $tail, 40 ) ) );
					self::mark( $out, $mark, $where, '#comment' );
				}
				continue;
			}
			if ( ! $is_tag || $closer ) {
				continue;
			}
			$label = '‹' . strtolower( $tag ) . '›';
			// 元素的簽名：標籤、全部屬性、文字類元素的內容。事件屬性、危險網址、JSON 裡的發現都算進這個（舊的事件屬性
			// 不能換個 href、data-* 拿來用）。
			$sig = md5( $tag . "\0" . (string) wp_json_encode( $sorted ) . "\0" . $text );
			if ( isset( self::BLOCKED_TAGS[ $tag ] ) ) {
				$f = self::finding( 'tag', 'tag|' . $tag . '|' . $sig, self::blocked_label( $tag ) );
				if ( in_array( $tag, self::CONTAINERS, true ) ) {
					$f['at']  = $where();
					$f['tok'] = $tag;
					$open[]   = [
						'tag' => $tag,
						'f'   => $f,
						'ctx' => hash_init( 'md5' ),
					];
				} else {
					$out[] = $f;
				}
			}
			if ( 'META' === $tag && array_key_exists( 'http-equiv', $attrs ) ) {
				$out[] = self::finding( 'tag', 'meta|' . $sig, sprintf( /* translators: %s: http-equiv 的值 */ __( '‹meta http-equiv=%s›（會轉址或改頁面標頭）', 'ys-mcp' ), self::snippet( $attrs['http-equiv'], 20 ) ) );
			}
			if ( ( 'SET' === $tag || 'ANIMATE' === $tag ) && in_array( strtolower( trim( $attrs['attributename'] ?? '' ) ), [ 'href', 'xlink:href' ], true ) ) {
				$out[] = self::finding( 'tag', 'anim|' . $sig, sprintf( /* translators: %s: 標籤 */ __( '%s 改寫連結（attributeName=href）', 'ys-mcp' ), $label ) );
			}
			if ( 'FORM' === $tag && isset( $attrs['action'] ) && self::off_site( $attrs['action'] ) ) {
				// 送到外站的表單：裡面的欄位也算進鍵（舊的電子報表單裡換成密碼欄位就算新的）。
				$f        = self::finding( 'attr', 'form|' . $sig, sprintf( /* translators: %s: 網址 */ __( '‹form› 送到外站（action=%s）', 'ys-mcp' ), self::snippet( $attrs['action'], 40 ) ), 'action' );
				$f['at']  = $where();
				$f['tok'] = $tag;
				$open[]   = [
					'tag' => $tag,
					'f'   => $f,
					'ctx' => hash_init( 'md5' ),
				];
			}
			if ( in_array( $tag, self::RAWTEXT, true ) && self::rawtext_markup( $text, 'TEXTAREA' === $tag || 'TITLE' === $tag ) ) {
				$out[] = self::finding( 'tag', 'raw|' . $sig, sprintf( /* translators: 1: 標籤 2: 片段 */ __( '%1$s 裡有標籤、註解或 CDATA（%2$s）：在 svg／math 裡會被當成 HTML，瀏覽器看到的跟檢查器不一樣', 'ys-mcp' ), $label, self::snippet( $text, 40 ) ) );
			}
			foreach ( $attrs as $name => $value ) {
				$name = (string) $name;
				// 真的 HTML：任何 on 開頭的屬性都算。模擬（逃出引號）：只算已知事件、而且有值（英文單字 online、only 不算）。
				$event = $sim
					? 1 === preg_match( '/^on(?:' . self::EVENTS . ')$/', $name ) && '' !== trim( $value )
					: 1 === preg_match( '/^on[a-z]/', $name );
				if ( $event ) {
					$out[] = self::finding( 'on', 'on|' . $name . '|' . $sig, sprintf( /* translators: 1: 標籤 2: 屬性名 */ __( '%1$s 的事件屬性 %2$s', 'ys-mcp' ), $label, self::snippet( $name, 30 ) ), $name );
				}
				if ( 'formaction' === $name && self::off_site( $value ) ) {
					$out[] = self::finding( 'attr', 'formaction|' . $sig, sprintf( /* translators: 1: 標籤 2: 網址 */ __( '%1$s 的 formaction 送到外站（%2$s）', 'ys-mcp' ), $label, self::snippet( $value, 40 ) ), $name );
				}
				// 0.3.0-beta.10：只看網址類屬性（alt="JavaScript: 入門" 這種文字不擋）。
				// 0.3.0-beta.11：data-* 與自訂屬性改成排除法（url_attr()）。
				$bad = self::url_attr( $name ) ? self::bad_url( $value ) : '';
				if ( '' === $bad && in_array( $name, self::LIST_ATTRS, true ) ) {
					foreach ( (array) preg_split( '/[;,\s]+/', $value ) as $part ) {
						$bad = self::bad_url( (string) $part );
						if ( '' !== $bad ) {
							break;
						}
					}
				}
				if ( '' !== $bad ) {
					$out[] = self::finding( 'url', 'url|' . $name . '|' . $sig, sprintf( /* translators: 1: 標籤 2: 屬性名 3: 網址的 scheme */ __( '%1$s 的 %2$s 是 %3$s 網址', 'ys-mcp' ), $label, self::snippet( $name, 30 ), $bad ), $name );
				}
				if ( 'srcdoc' === $name ) {
					$out[] = self::finding( 'attr', 'srcdoc|' . $sig, sprintf( /* translators: %s: 標籤 */ __( '%s 的 srcdoc（內嵌整頁 HTML）', 'ys-mcp' ), $label ), $name );
					if ( $depth < self::MAX_DEPTH ) {
						$out = array_merge( $out, self::nested( $value, $depth, $label, 'srcdoc|' . $sig ) );
					}
				}
				// 屬性值是 JSON（Interactivity API 的 data-wp-context、元件的設定）：裡面的網址、HTML、事件屬性也查
				// （scope attr：前台的綁定可以把任何鍵變成 href，每個字串都看網址）。
				$json = self::json_of( $value );
				if ( null !== $json ) {
					foreach ( self::scan_value( $json, $label . ' 的 ' . self::snippet( $name, 30 ) . '（JSON）', 1, 'attr' ) as $f ) {
						$f['key'] = 'json|' . $name . '|' . $sig . '|' . $f['key'];
						$out[]    = $f;
					}
				}
			}
			self::mark( $out, $mark, $where, $tag );
			if ( count( $out ) >= self::MAX_FINDINGS ) {
				return self::capped( self::contextualize( $html, $out ), 'html', $html );
			}
		}
		foreach ( $open as $o ) {
			$out[] = self::close_container( $o ); // 沒有結尾：雜湊含到文件結尾。
		}
		if ( $p->paused_at_incomplete_token() ) {
			$at    = self::incomplete_at( $p, $html );
			$tail  = substr( $html, $at );
			$f     = self::finding( 'open', 'open|' . md5( $tail ), sprintf( /* translators: %s: 片段 */ __( '沒關好的標籤或註解（%s），會把後面頁面的 HTML 吃進來', 'ys-mcp' ), self::snippet( $tail, 40 ) ) );
			$f['at']  = $at;
			$f['tok'] = '#open';
			$out[]    = $f;
		}
		return self::capped( self::contextualize( $html, $out ), 'html', $html );
	}

	/**
	 * 0.3.0-beta.11：讀目前 token 在 HTML 裡的開頭位置（WP_HTML_Tag_Processor 的私有屬性 token_starts_at；讀不到回 -1＝不知道位置，
	 * contextualize() 當成「沒辦法確定」）。
	 *
	 * @param \WP_HTML_Tag_Processor $p 處理器。
	 * @return \Closure(): int
	 */
	private static function token_reader( \WP_HTML_Tag_Processor $p ): \Closure {
		try {
			$read = \Closure::bind(
				function (): int {
					return property_exists( $this, 'token_starts_at' ) && is_int( $this->token_starts_at ) ? $this->token_starts_at : -1;
				},
				$p,
				\WP_HTML_Tag_Processor::class
			);
		} catch ( \Throwable $e ) {
			$read = null;
		}
		return $read instanceof \Closure ? $read : static fn(): int => -1;
	}

	/**
	 * 0.3.0-beta.11：這個 token 新加的發現（從 $from 起、還沒有位置的）補上 token 的位置與種類。
	 * 屬性值、srcdoc、JSON 裡再掃出來的發現也算這個元素的（它們的位置是在屬性值裡，前台的效果看這個元素在哪裡）。
	 *
	 * @param array<int, array<string, mixed>> $out   發現（傳參考）。
	 * @param int                              $from  這個 token 開始前的發現數。
	 * @param \Closure                         $where token_reader()。
	 * @param string                           $tok   標籤名（大寫）或 #comment。
	 */
	private static function mark( array &$out, int $from, \Closure $where, string $tok ): void {
		$count = count( $out );
		if ( $from >= $count ) {
			return;
		}
		$at = $where();
		for ( $i = $from; $i < $count; $i++ ) {
			$out[ $i ]['at']  = $at;
			$out[ $i ]['tok'] = $tok;
			$out[ $i ]['ctx'] = ''; // 屬性值裡再掃出來的：裡面那層的前綴已經在鍵裡，這個元素所在的位置再加一層。
		}
	}

	/**
	 * 0.3.0-beta.11：依位置給發現的鍵加上前綴，讓「在哪個命名空間、是不是在不生效的容器裡」也算進鍵（從不生效的地方搬到生效的地方算新的）：
	 * - in|：祖先有 HTML 命名空間的 ‹template›（沒有宣告式 shadow DOM）、‹noscript›、‹object›、‹applet›；
	 * - fx|：元素（或註解所在的元素）不在 HTML 命名空間（svg、math 裡；‹style›、‹title› 的內容在這裡會被當成標記，CDATA 是真的 CDATA）；
	 * - sr|宿主|第幾個|mode|：在有 shadowrootmode／shadowroot 的 ‹template› 裡（會不會變成 shadow root 要看宿主元素、宿主前面有沒有
	 *   別的、mode 對不對；這三樣都記進鍵，換了就算新的，結構不變只改別處照舊）；
	 * - un|＋整份雜湊：WordPress 的 HTML 解析器不支援這段之前的結構（foster parenting 之類）或對不到位置，沒辦法確定（內容有變就算新的）。
	 * 命名空間照 WP_HTML_Processor（照 HTML 規格的樹建構：svg 裡的 ‹p› 跳出 svg、‹/div› 關掉 svg、foreignObject 與 mi 這類整合點）。
	 * 內容沒有 svg、math、template、noscript、object、applet 時不跑解析器（不會有前綴）。
	 *
	 * @param string                           $html HTML。
	 * @param array<int, array<string, mixed>> $out  發現。
	 * @return array<int, array<string, mixed>>
	 */
	private static function contextualize( string $html, array $out ): array {
		$need = false;
		foreach ( $out as $f ) {
			if ( (int) ( $f['at'] ?? -1 ) >= 0 && '' === (string) ( $f['ctx'] ?? '' ) ) {
				$need = true;
				break;
			}
		}
		if ( ! $need || 0 === preg_match( '/<(?:svg|math|template|noscript|object|applet)\b/i', $html ) ) {
			return $out;
		}
		$map = self::contexts( $html );
		foreach ( $out as $i => $f ) {
			$at = (int) ( $f['at'] ?? -1 );
			if ( $at < 0 || '' !== (string) ( $f['ctx'] ?? '' ) ) {
				continue;
			}
			$tok = (string) ( $f['tok'] ?? '' );
			if ( '#open' === $tok ) {
				$ctx = ''; // 沒關好的標籤：不管在哪個命名空間都會吃掉後面的內容，鍵已經含到結尾的雜湊。
			} elseif ( isset( $map[ $at ] ) && strtoupper( $map[ $at ][1] ) === strtoupper( $tok ) ) {
				$ctx = $map[ $at ][0];
			} else {
				$ctx = 'un|' . md5( $html ) . '|';
			}
			$out[ $i ]['ctx'] = '' === $ctx ? '-' : $ctx; // 「-」＝看過、沒有前綴（外層再掃時不重算）。
			if ( '' !== $ctx ) {
				$out[ $i ]['key'] = $ctx . $f['key'];
			}
			if ( 0 === strpos( $ctx, 'un|' ) ) {
				$out[ $i ]['what'] = sprintf( /* translators: %s: 說明 */ __( '%s（這段前面有 WordPress HTML 解析器不支援的結構，沒辦法確定前台怎麼解析，內容有變就當新的）', 'ys-mcp' ), $out[ $i ]['what'] );
			}
		}
		return $out;
	}

	/**
	 * 0.3.0-beta.11：用 WP_HTML_Processor 走一次，記每個開頭標籤與註解的前綴（位置 => [前綴, 標籤名或 #comment]）。
	 * 解析器不支援（bail）之後的 token 不在表裡（contextualize() 當 un|）。
	 *
	 * @param string $html HTML。
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function contexts( string $html ): array {
		if ( ! class_exists( '\WP_HTML_Processor' ) || ! method_exists( '\WP_HTML_Processor', 'get_namespace' ) ) {
			return [];
		}
		$map = [];
		try {
			$p = \WP_HTML_Processor::create_fragment( $html );
			if ( ! $p instanceof \WP_HTML_Processor ) {
				return [];
			}
			$read   = self::token_reader( $p );
			$levels = []; // 深度（從 0 起）=> [命名空間, 子樹前綴, 標籤名, 宣告式 shadow DOM 的 template 數]；HTML、BODY 兩層不在裡面（當 HTML、沒有前綴）。
			$roots  = 0;  // 最上層（宿主是放內容的元素，不知道是什麼）的宣告式 shadow DOM template 數。
			while ( $p->next_token() ) {
				$depth = (int) $p->get_current_depth();
				$type  = (string) $p->get_token_type();
				$at    = $read();
				if ( '#tag' === $type && $p->is_tag_closer() ) {
					while ( [] !== $levels && array_key_last( $levels ) >= $depth ) {
						array_pop( $levels );
					}
					continue;
				}
				while ( [] !== $levels && array_key_last( $levels ) >= $depth - 1 ) {
					array_pop( $levels );
				}
				$parent = $levels[ $depth - 2 ] ?? [ 'html', '', '#root', 0 ];
				if ( '#tag' === $type ) {
					$ns  = (string) $p->get_namespace();
					$tag = (string) $p->get_tag();
					$sub = $parent[1];
					if ( 'html' === $ns && 'TEMPLATE' === $tag && ( null !== $p->get_attribute( 'shadowrootmode' ) || null !== $p->get_attribute( 'shadowroot' ) ) ) {
						// 宣告式 shadow DOM：掛不掛得上要看宿主（div、p、section、自訂元素可以；li、a、td 不行）、宿主已經有幾個、mode 對不對
						// （不對就是一般的 template）。前綴記這三樣：一樣的結構（只改別的地方）鍵不變；換宿主、換順序、改 mode 都算新的。
						$ord = isset( $levels[ $depth - 2 ] ) ? (int) $levels[ $depth - 2 ][3] : $roots;
						if ( isset( $levels[ $depth - 2 ] ) ) {
							++$levels[ $depth - 2 ][3];
						} else {
							++$roots;
						}
						$mode = $p->get_attribute( 'shadowrootmode' );
						$name = null !== $mode ? 'shadowrootmode' : 'shadowroot';
						$mode = null !== $mode ? $mode : $p->get_attribute( 'shadowroot' );
						$mode = is_string( $mode ) ? strtolower( $mode ) : '';
						$sub .= 'sr|' . strtolower( (string) $parent[2] ) . '|' . $ord . '|' . $name . '=' . ( in_array( $mode, [ 'open', 'closed' ], true ) ? $mode : '?' ) . '|';
					} elseif ( 'html' === $ns && in_array( $tag, self::INERT, true ) && false === strpos( $sub, 'in|' ) ) {
						$sub = 'in|' . $sub;
					}
					$levels[ $depth - 1 ] = [ $ns, $sub, $tag, 0 ];
					if ( $at >= 0 ) {
						$map[ $at ] = [ $parent[1] . ( 'html' !== $ns ? 'fx|' : '' ), $tag ];
					}
				} elseif ( in_array( $type, [ '#comment', '#cdata-section', '#funky-comment', '#presumptuous-tag' ], true ) && $at >= 0 ) {
					$map[ $at ] = [ $parent[1] . ( 'html' !== $parent[0] ? 'fx|' : '' ), '#comment' ];
				}
			}
		} catch ( \Throwable $e ) {
			return $map;
		}
		return $map;
	}

	/**
	 * 0.3.0-beta.10：這個註解是不是 ‹![CDATA[ 開頭、但結尾跟瀏覽器在 svg／math 裡看到的不同。
	 * WP_HTML_Tag_Processor：‹![CDATA[x]]›（中間沒有 ›）是 COMMENT_AS_CDATA_LOOKALIKE、文字是 x；其他 ‹![ 開頭的是到第一個 › 為止的
	 * 假註解、文字從 [ 開始。沒有 get_comment_type（WordPress 6.5 以前）時一律當不同。
	 *
	 * @param \WP_HTML_Tag_Processor $p 停在註解上的處理器。
	 */
	private static function cdata_mismatch( \WP_HTML_Tag_Processor $p ): bool {
		$text = (string) $p->get_modifiable_text();
		$type = method_exists( $p, 'get_comment_type' ) ? $p->get_comment_type() : null;
		if ( defined( '\WP_HTML_Tag_Processor::COMMENT_AS_CDATA_LOOKALIKE' ) && \WP_HTML_Tag_Processor::COMMENT_AS_CDATA_LOOKALIKE === $type ) {
			return false;
		}
		return 0 === stripos( $text, '[CDATA[' ) || ( null === $type && false !== stripos( $text, 'CDATA[' ) );
	}

	/**
	 * 0.3.0-beta.10：‹style› 這類元素的內容在瀏覽器的 svg／math 裡會被當成標記：裡面有標籤（‹字母、‹/）、沒關好的註解或 CDATA、
	 * ‹!、‹? 就回 true。在元素裡就關好的 ‹!-- … --› 與 ‹![CDATA[ … ]]› 跳過（照 HTML 斷詞規則：註解在 --› 、--!› 結束，
	 * ‹!--› 與 ‹!---› 是空註解），「width ‹ 600px」這種不算。
	 * ‹textarea›、‹title› 的內容 WP_HTML_Tag_Processor 已經解碼（&lt; 變成 ‹），解碼前的註解範圍不知道，不跳過任何東西。
	 *
	 * @param string $text    元素的內容。
	 * @param bool   $decoded 內容是不是解碼過的（RCDATA）。
	 */
	private static function rawtext_markup( string $text, bool $decoded ): bool {
		if ( false === strpos( $text, '<' ) ) {
			return false;
		}
		if ( $decoded ) {
			return 1 === preg_match( '#<[a-z/!?]#i', $text );
		}
		$at = 0;
		while ( false !== ( $lt = strpos( $text, '<', $at ) ) ) {
			if ( 0 === substr_compare( $text, '<!--', $lt, 4 ) ) {
				if ( ! preg_match( '/\G<!--(?:-?>|[\s\S]*?--!?>)/', $text, $m, 0, $lt ) ) {
					return true; // 沒關的註解：在 svg 裡會吃掉後面的 ‹/style›。
				}
				$at = $lt + strlen( $m[0] );
				continue;
			}
			if ( 0 === substr_compare( $text, '<![CDATA[', $lt, 9 ) ) {
				$end = strpos( $text, ']]>', $lt + 9 );
				if ( false === $end ) {
					return true;
				}
				$at = $end + 3;
				continue;
			}
			if ( preg_match( '#\G<[a-z/!?]#i', $text, $m, 0, $lt ) ) {
				return true;
			}
			$at = $lt + 1;
		}
		return false;
	}

	/**
	 * 0.3.0-beta.10：屬性是不是網址（URL_ATTRS、名稱含 href／src／url／uri／link／action／poster／background）。
	 *
	 * @param string $name 屬性名（小寫）。
	 */
	private static function url_attr( string $name ): bool {
		if ( in_array( $name, self::URL_ATTRS, true ) || 1 === preg_match( self::URL_ATTR_NAME, $name ) ) {
			return true;
		}
		// 0.3.0-beta.11：data-* 與自訂屬性（名稱有 - 或 :，例如自訂元素的 redirect-to）改成排除法：前台腳本可能把任何 data-* 當連結
		// （data-redirect、data-go…），只有最後一個字是純文字（title、label、text、name、caption、alt、desc、description、placeholder…，
		// 同 JSON 的 TEXT_KEYS）才不看。aria-*、xmlns*、alt、title 這類標準文字屬性照舊不看。值不是危險網址就不會中（data-aos="fade-up" 照收）。
		if ( 0 === strpos( $name, 'aria-' ) || 0 === strpos( $name, 'xmlns' ) ) {
			return false;
		}
		if ( 0 === strpos( $name, 'data-' ) || false !== strpbrk( $name, '-:' ) ) {
			return self::url_key( $name );
		}
		return false;
	}

	/**
	 * 0.3.0-beta.10：JSON 鍵的值要不要看危險網址：不知道鍵（null）一律看；鍵的最後一個字是純文字欄位（TEXT_KEYS）不看。
	 *
	 * @param string|null $key 鍵。
	 */
	private static function url_key( ?string $key ): bool {
		if ( null === $key || '' === $key ) {
			return true;
		}
		$words = preg_split( '/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $key, -1, PREG_SPLIT_NO_EMPTY );
		$last  = is_array( $words ) && [] !== $words ? strtolower( (string) end( $words ) ) : strtolower( $key );
		return ! in_array( $last, self::TEXT_KEYS, true );
	}

	/**
	 * 0.3.0-beta.12：鍵名是不是純文字欄位（最後一個字在 TEXT_KEYS；同 JSON 值的排除法）。給呼叫端組 check_value() 的純文字路徑用。
	 *
	 * @param string $key 鍵。
	 */
	public static function text_key( string $key ): bool {
		return '' !== $key && ! self::url_key( $key );
	}

	/** 0.3.0-beta.12：scan_value() 目前的鍵路徑符不符合 check_value() 給的純文字路徑。 */
	private static function on_text_path(): bool {
		$n = count( self::$key_path );
		foreach ( self::$text_paths as $pattern ) {
			if ( count( $pattern ) !== $n ) {
				continue;
			}
			$hit = true;
			foreach ( $pattern as $i => $part ) {
				if ( '*' !== $part && $part !== self::$key_path[ $i ] ) {
					$hit = false;
					break;
				}
			}
			if ( $hit ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * 容器標籤的發現：鍵加上開頭到結尾之間所有 token 的雜湊。
	 *
	 * @param array{tag: string, f: array<string, string>, ctx: \HashContext} $o 容器。
	 * @return array<string, string>
	 */
	private static function close_container( array $o ): array {
		$f         = $o['f'];
		$f['key'] .= '|' . hash_final( $o['ctx'] );
		return $f;
	}

	/**
	 * 沒關好的 token 從哪裡開始（WP_HTML_Tag_Processor 停在沒關好的 token 時，bytes_already_parsed 退回那個 token 的開頭；
	 * 這是私有屬性，WordPress 改名或拿掉時退回 0＝整份都算進鍵，寧可多擋）。
	 *
	 * @param \WP_HTML_Tag_Processor $p    處理器（已停在沒關好的 token）。
	 * @param string                 $html HTML。
	 */
	private static function incomplete_at( \WP_HTML_Tag_Processor $p, string $html ): int {
		return self::private_offset( $p, 'bytes_already_parsed', $html );
	}

	/**
	 * WP_HTML_Tag_Processor 的私有位置（bytes_already_parsed、token_starts_at），要指在 ‹ 上才算；讀不到（WordPress 改名或拿掉）
	 * 回 0＝整份都算進鍵，寧可多擋。
	 *
	 * @param \WP_HTML_Tag_Processor $p    處理器。
	 * @param string                 $prop 屬性名。
	 * @param string                 $html HTML。
	 */
	private static function private_offset( \WP_HTML_Tag_Processor $p, string $prop, string $html ): int {
		try {
			$read = \Closure::bind(
				function () use ( $prop ) {
					return property_exists( $this, $prop ) ? $this->$prop : null;
				},
				$p,
				\WP_HTML_Tag_Processor::class
			);
			$at   = null !== $read ? $read() : null;
		} catch ( \Throwable $e ) {
			$at = null;
		}
		return is_int( $at ) && $at > 0 && $at < strlen( $html ) && '<' === $html[ $at ] ? $at : 0;
	}

	/**
	 * 字串是 JSON 物件或陣列時解出來；不是回 null。
	 *
	 * @param string $value 字串。
	 * @return array<mixed>|null
	 */
	private static function json_of( string $value ): ?array {
		$trim = ltrim( $value );
		if ( '' === $trim || ( '{' !== $trim[0] && '[' !== $trim[0] ) ) {
			return null;
		}
		$json = json_decode( $trim, true );
		return is_array( $json ) && [] !== $json ? $json : null;
	}

	/**
	 * 0.3.0-beta.10：字串本身是 JSON 字串字面值（"…" 包起來、裡面再跳脫一層，例如重複 json_encode 的設定）時解出一層；不是回 null。
	 *
	 * @param string $value 字串。
	 */
	private static function json_string_of( string $value ): ?string {
		$trim = trim( $value );
		if ( strlen( $trim ) < 2 || '"' !== $trim[0] || '"' !== substr( $trim, -1 ) ) {
			return null;
		}
		$inner = json_decode( $trim );
		return is_string( $inner ) && '' !== $inner && $inner !== $value ? $inner : null;
	}

	/**
	 * 0.3.0-beta.10：物件成對寫法的名稱（{name: 'href', value: …}，GreenShift 的 dynamicAttributes、Elementor 的屬性）；不是回空字串。
	 * 兩個元素的清單（['title', '…']）不算：清單也可能是一串網址，名稱只會讓檢查變鬆，不冒這個險。
	 *
	 * @param array<mixed> $value 值。
	 */
	private static function pair_name( array $value ): string {
		foreach ( [ 'name', 'attribute', 'attr', 'key', 'prop' ] as $k ) {
			if ( isset( $value[ $k ] ) && is_string( $value[ $k ] ) && ( array_key_exists( 'value', $value ) || array_key_exists( 'val', $value ) ) ) {
				return strtolower( trim( $value[ $k ] ) );
			}
		}
		return '';
	}

	/**
	 * 屬性 JSON、設定值這類任意值的發現（遞迴；字串值看網址 scheme、HTML、放進屬性會不會逃出引號）。
	 *
	 * @param mixed       $value 值。
	 * @param string      $path  路徑（訊息用）。
	 * @param int         $depth 第幾層。
	 * @param string      $scope 鍵的範圍（區塊名；同一個值放在不同區塊算不同的發現）。attr＝HTML 屬性裡的 JSON（每個字串都看網址）。
	 * @param string|null $key   0.3.0-beta.10：這個值的鍵（清單項目沿用上一層的鍵、成對寫法用 name；null＝不知道，一律看網址）。
	 * @return array<int, array{kind: string, key: string, what: string, attr: string, where: string}>
	 */
	public static function scan_value( $value, string $path = '', int $depth = 0, string $scope = '', ?string $key = null ): array {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( is_array( $value ) ) {
			if ( $depth > self::MAX_VALUE_DEPTH ) {
				// 太深：不往下看，但不能當作沒事（深處的 javascript: 會漏）。鍵含整段的雜湊：沒變才算舊的。
				return [ self::finding( 'deep', 'deep|' . $scope . '|' . $path . '|' . md5( (string) wp_json_encode( $value ) ), sprintf( /* translators: 1: 位置 2: 上限幾層 */ __( '%1$s 太深（超過 %2$s 層），沒辦法檢查', 'ys-mcp' ), self::path_label( $path ), self::MAX_VALUE_DEPTH ) ) ];
			}
			if ( self::$url_depth >= 0 && $depth <= self::$url_depth ) {
				// 0.3.0-beta.11：check_value() 的 url_depth 以內：清單項目（非 single 的 meta）不沿用上一層的鍵，一律看網址。
				$key = null;
			}
			$out  = [];
			$pair = self::event_pair( $value );
			if ( '' !== $pair ) {
				$out[] = self::finding( 'on', 'pair|' . $scope . '|' . $path . '|' . $pair . '|' . md5( (string) wp_json_encode( $value ) ), sprintf( /* translators: 1: 位置 2: 屬性名 */ __( '%1$s 設了事件屬性 %2$s', 'ys-mcp' ), self::path_label( $path ), $pair ), $pair );
			}
			// 0.3.0-beta.10：物件成對寫法（{name: 'href', value: …}）的值用 name 當鍵（name 是 title 時值不看網址；兩個元素的清單不算）。
			$named = self::pair_name( $value );
			// 0.3.0-beta.12：有純文字路徑時記下走到的鍵（從根算起）。
			$track = [] !== self::$text_paths;
			foreach ( $value as $k => $sub ) {
				$at = ( '' === $path ? '' : $path . ( 0 === $depth && false !== strpos( $path, ' ' ) ? ' ' : '.' ) ) . $k;
				if ( is_string( $k ) && is_string( $sub ) && '' !== trim( $sub ) && preg_match( '/^on(?:' . self::EVENTS . ')$/i', $k ) ) {
					$out[] = self::finding( 'on', 'evkey|' . $scope . '|' . $at . '|' . md5( $sub ), sprintf( /* translators: %s: 位置 */ __( '%s 是事件屬性', 'ys-mcp' ), self::path_label( $at ) ), strtolower( $k ) );
				}
				$sub_key = is_string( $k ) ? $k : $key;
				if ( '' !== $named && is_string( $k ) && in_array( $k, [ 'value', 'val' ], true ) ) {
					$sub_key = $named;
				}
				if ( $track ) {
					self::$key_path[] = (string) $k;
				}
				$out = array_merge( $out, self::scan_value( $sub, $at, $depth + 1, $scope, $sub_key ) );
				if ( $track ) {
					array_pop( self::$key_path );
				}
				if ( count( $out ) >= self::MAX_FINDINGS ) {
					break;
				}
			}
			return self::capped( $out, 'value|' . $scope . '|' . $path, $value );
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return [];
		}
		// 鍵都含路徑：舊值搬到別的屬性（例如從沒在用的 note 搬到會輸出成 href 的 url）就算新的。
		$out = [];
		if ( self::$url_depth >= 0 && $depth <= self::$url_depth ) {
			// 0.3.0-beta.11：check_value() 的 url_depth 以內（meta 的值、option 的值）不管鍵名都看危險網址：
			// 區塊綁定會把 meta 值直接放進 core/button 的 url。
			$key = null;
		}
		// 0.3.0-beta.10：純文字鍵（alt、title、buttonText…）的值不看網址；HTML 屬性裡的 JSON（scope attr）每個字串都看。
		// 0.3.0-beta.12：check_value() 給的純文字路徑（呼叫端核過前台是跳脫輸出的文字、不會放進網址）不看網址，url_depth 以內也一樣。
		$text = '' === $scope && [] !== self::$text_paths && self::on_text_path();
		$look = 'attr' === $scope || ( ! $text && self::url_key( $key ) );
		$bad  = $look ? self::bad_url( $value ) : '';
		if ( '' === $bad && false !== strpos( $value, '&' ) && $look ) {
			$bad = self::bad_url( self::decode( $value ) );
		}
		if ( '' !== $bad ) {
			$out[] = self::finding( 'url', 'vurl|' . $scope . '|' . $path . '|' . md5( $value ), sprintf( /* translators: 1: 位置 2: 網址的 scheme */ __( '%1$s 是 %2$s 網址', 'ys-mcp' ), self::path_label( $path ), $bad ) );
		}
		if ( false !== strpos( $value, '<' ) ) {
			// 0.3.0-beta.10：字串裡有區塊標記（小工具 instance.raw.content、REST 參數裡的整篇內容）：整份當內容掃
			// （拿掉區塊註解後的樣子、區塊屬性 JSON 也看）。
			$doc  = false !== strpos( $value, '<!--' ) && false !== strpos( $value, 'wp:' );
			$keep = self::$url_depth;
			// 字串裡的區塊屬性照區塊自己的規則看（url_depth 只管 check_value 那一層）。
			// 0.3.0-beta.12：純文字路徑也只管 check_value 那一層（字串裡的區塊屬性、HTML 屬性不套）。
			$keep_paths = self::$text_paths;
			$keep_keys  = self::$key_path;
			self::$url_depth  = -1;
			self::$text_paths = [];
			self::$key_path   = [];
			try {
				$found = $doc ? self::scan_document( $value ) : self::scan_html( $value );
			} finally {
				self::$url_depth  = $keep;
				self::$text_paths = $keep_paths;
				self::$key_path   = $keep_keys;
			}
			foreach ( $found as $f ) {
				$f['key']  = 'v|' . $scope . '|' . $path . '|' . $f['key'];
				$f['what'] = sprintf( /* translators: 1: 位置 2: 說明 */ __( '%1$s 的 HTML：%2$s', 'ys-mcp' ), self::path_label( $path ), $f['what'] );
				$out[]     = self::reset_at( $f );
			}
		}
		// 字串本身是 JSON（設定值、屬性裡再包一層 JSON）：解開再查一次。
		$json = $depth < self::MAX_VALUE_DEPTH ? self::json_of( $value ) : null;
		if ( null !== $json ) {
			$out = array_merge( $out, self::scan_value( $json, $path . '（JSON）', $depth + 1, $scope, $key ) );
		}
		// 0.3.0-beta.10：字串是 JSON 字串（"{\"url\":…}" 這種再包一層引號的）：解開一層再查。
		$literal = $depth < self::MAX_VALUE_DEPTH ? self::json_string_of( $value ) : null;
		if ( null !== $literal ) {
			$out = array_merge( $out, self::scan_value( $literal, $path . '（JSON 字串）', $depth + 1, $scope, $key ) );
		}
		// 原樣放進 HTML 屬性（沒有跳脫）時會不會逃出引號、多出事件屬性或危險網址，或逃出來後留下沒關好的屬性
		// （例 x" onmouseover=alert(1) y=：放進頁面後 y 的值會吃到後面的 HTML 才結束，onmouseover 照樣生效）。
		// 0.3.0-beta.10：模擬只算真的事件屬性（scan_html 的 sim）。
		foreach ( [ '"', "'" ] as $quote ) {
			if ( false === strpos( $value, $quote ) ) {
				continue;
			}
			foreach ( self::scan_html( '<i data-ys=' . $quote . $value . $quote . '>', 1, true ) as $f ) {
				if ( 'data-ys' === $f['attr'] || ! in_array( $f['kind'], [ 'on', 'url', 'open' ], true ) ) {
					continue;
				}
				$what  = 'open' === $f['kind'] ? __( '逃出來後留下沒關好的屬性，會吃掉後面的 HTML', 'ys-mcp' ) : $f['what'];
				$out[] = self::finding( $f['kind'], 'brk|' . $scope . '|' . $path . '|' . $quote . '|' . $f['key'], sprintf( /* translators: 1: 位置 2: 說明 */ __( '%1$s 原樣放進 HTML 屬性會逃出引號：%2$s', 'ys-mcp' ), self::path_label( $path ), $what ), $f['attr'] );
			}
		}
		return $out;
	}

	/* ───────────── 比對與決定 ───────────── */

	/**
	 * 新舊發現比對（多重集合：同一把鍵，舊的有幾個就抵掉幾個）。
	 *
	 * @param array<int, array<string, string>> $new 新內容的發現。
	 * @param array<int, array<string, string>> $old 舊內容的發現。
	 * @return array{fresh: array<int, array<string, string>>, legacy: array<int, array<string, string>>}
	 */
	public static function diff( array $new, array $old ): array {
		$pool = [];
		foreach ( $old as $f ) {
			$pool[ $f['key'] ] = ( $pool[ $f['key'] ] ?? 0 ) + 1;
		}
		$fresh  = [];
		$legacy = [];
		foreach ( $new as $f ) {
			if ( ( $pool[ $f['key'] ] ?? 0 ) > 0 ) {
				--$pool[ $f['key'] ];
				$legacy[] = $f;
			} else {
				$fresh[] = $f;
			}
		}
		return [
			'fresh'  => $fresh,
			'legacy' => $legacy,
		];
	}

	/**
	 * 新的拒收（或在允許原始 HTML 時要求核准）、舊的只警告。
	 *
	 * @param array<int, array<string, string>> $fresh  新的發現。
	 * @param array<int, array<string, string>> $legacy 舊內容就有的發現。
	 * @param string                            $field  欄位名。
	 * @param bool                              $raw_ok 這個工具接受允許原始 HTML。
	 * @return string[]|\WP_Error 警告。
	 */
	private static function decide( array $fresh, array $legacy, string $field, bool $raw_ok ) {
		$warnings = [];
		if ( [] !== $legacy ) {
			$warnings[] = sprintf( /* translators: 1: 欄位 2: 清單 */ __( '%1$s：既有內容含不安全 HTML（沒有變動，這次照收、沒有清掉）：%2$s。', 'ys-mcp' ), $field, self::describe( $legacy, 4 ) );
		}
		if ( [] === $fresh ) {
			return $warnings;
		}
		$items = self::describe( $fresh, 4 );
		$label = self::unsafe_label( $fresh ); // 0.4.0-beta.1：只有危險網址時說「不安全的網址」。
		if ( $raw_ok && self::raw_enabled() ) {
			if ( 'execute' === self::$phase && self::$approved ) {
				// 只放行核准單裡記的發現：核准後資料庫的舊內容變了（原本算舊的變成新的）、或核准單是別的理由開的，多出來的照樣拒收。
				$extra = array_values( array_filter( $fresh, static fn( array $f ): bool => ! isset( self::$approved_keys[ $f['key'] ] ) ) );
				if ( [] !== $extra ) {
					return new \WP_Error( self::CODE, sprintf( /* translators: 1: 欄位 2: 不安全的 HTML 或網址 3: 清單 */ __( '%1$s 有核准單沒有列到的%2$s，沒有寫入：%3$s。核准之後內容或資料庫變了，請不帶 _ys_approval_id 重送、重新開核准單。', 'ys-mcp' ), $field, self::unsafe_label( $extra ), self::describe( $extra, 4 ) ), [ 'details' => self::details( $extra, $field ) ] );
				}
				$warnings[] = sprintf( /* translators: 1: 欄位 2: 清單 */ __( '%1$s：已核准寫入原始 HTML：%2$s。', 'ys-mcp' ), $field, $items );
				return $warnings;
			}
			if ( 'validate' === self::$phase ) {
				foreach ( $fresh as $f ) {
					self::$pending[ $f['key'] ] = sprintf( /* translators: 1: 欄位 2: 說明 */ __( '%1$s：%2$s', 'ys-mcp' ), $field, self::one( $f ) );
				}
				$warnings[] = sprintf( /* translators: 1: 欄位 2: 清單 */ __( '%1$s：含不安全的 HTML（允許原始 HTML 已開，這次一定要管理員核准）：%2$s。', 'ys-mcp' ), $field, $items );
				return $warnings;
			}
			return new \WP_Error( self::CODE, sprintf( /* translators: 1: 欄位 2: 不安全的 HTML 或網址 3: 清單 */ __( '%1$s 有%2$s：%3$s。允許原始 HTML 已開，但這種寫入一定要經過 MCP 的核准流程，沒有寫入。', 'ys-mcp' ), $field, $label, $items ), [ 'details' => self::details( $fresh, $field ) ] );
		}
		$hint = $raw_ok && current_user_can( 'unfiltered_html' )
			? __( '真的要放（例如管理員自己的追蹤碼），請管理員到「MCP 系統設定」打開「允許有 unfiltered_html 的帳號經 MCP 寫入原始 HTML」，打開後每次都要核准。', 'ys-mcp' )
			: '';
		$rule = self::only_urls( $fresh )
			? __( 'MCP 寫入一律不收 javascript:／vbscript:／data:text/html 網址（大小寫混雜、夾空白、實體編碼都算；不看 unfiltered_html）；連結請用 https:／http:、站內相對路徑、mailto:、tel:。', 'ys-mcp' )
			: __( 'MCP 寫入不收 on* 事件屬性、‹script›、‹iframe›、‹object›、‹embed›、‹base›、‹meta http-equiv›、送到外站的 ‹form›，與 javascript:／vbscript:／data:text/html 網址（不看 unfiltered_html）；嵌入影片請用 core/embed。', 'ys-mcp' );
		return new \WP_Error(
			self::CODE,
			YSAdminUi::sentences( [ sprintf( /* translators: 1: 欄位 2: 不安全的 HTML 或網址 3: 清單 */ __( '%1$s 有%2$s，沒有寫入：%3$s。', 'ys-mcp' ), $field, $label, $items ), $rule, $hint ] ),
			[ 'details' => self::details( $fresh, $field ) ]
		);
	}

	/**
	 * 0.4.0-beta.1：錯誤訊息的開頭用語：發現全部是危險網址（kind=url）時是「不安全的網址」，其他（含沒有發現）是「不安全的 HTML」。
	 * 錯誤碼一律維持 ys_mcp_unsafe_html。
	 *
	 * @param array<int, array<string, mixed>> $findings 發現。
	 */
	public static function unsafe_label( array $findings ): string {
		return self::only_urls( $findings ) ? __( '不安全的網址', 'ys-mcp' ) : __( '不安全的 HTML', 'ys-mcp' );
	}

	/**
	 * 發現全部是危險網址（kind=url）；沒有發現回 false。
	 *
	 * @param array<int, array<string, mixed>> $findings 發現。
	 */
	private static function only_urls( array $findings ): bool {
		foreach ( $findings as $f ) {
			if ( 'url' !== (string) ( $f['kind'] ?? '' ) ) {
				return false;
			}
		}
		return [] !== $findings;
	}

	/**
	 * 補上發現在哪個區塊（路徑與名稱）：逐區塊掃自己的 HTML 與屬性，同一把鍵就是它；找不到＝區塊外，或由幾個區塊接起來才形成。
	 *
	 * @param string                            $content  內容。
	 * @param array<int, array<string, string>> $findings 發現。
	 * @return array<int, array<string, string>>
	 */
	private static function locate( string $content, array $findings ): array {
		if ( [] === $findings || false === strpos( $content, '<!--' ) ) {
			return $findings;
		}
		$tree = YSGsBlockText::tokenize( $content );
		if ( is_wp_error( $tree ) || [] === $tree ) {
			return $findings;
		}
		// 0.3.0-beta.11：依發現在原文的位置找所在的最內層區塊（以前逐區塊重掃、比對鍵；CDATA、沒關好的標籤這類鍵含到結尾雜湊的
		// 對不上，都變成「不在單一區塊裡」）。只有拿掉區塊註解後才看得到的（可能由幾個區塊接起來），標開頭所在的區塊並註明。
		$raw = [];
		foreach ( $findings as $f ) {
			if ( 0 === strpos( (string) $f['key'], 'o|' ) ) {
				$raw[ substr( (string) $f['key'], 2 ) ] = true;
			}
		}
		foreach ( $findings as $i => $f ) {
			$at = (int) ( $f['at'] ?? -1 );
			if ( $at < 0 ) {
				continue;
			}
			$node = YSGsBlockText::node_at( $tree, $at );
			if ( null === $node ) {
				$findings[ $i ]['where'] = __( '（區塊外）', 'ys-mcp' );
				continue;
			}
			$joined                  = 0 === strpos( (string) $f['key'], 's|' ) && ! isset( $raw[ substr( (string) $f['key'], 2 ) ] );
			$findings[ $i ]['where'] = (string) $node['path'] . ' wp:' . (string) $node['name'] . ( $joined ? __( '（拿掉區塊註解後才看得到，可能跟後面的區塊接起來）', 'ys-mcp' ) : '' );
			$findings[ $i ]['path']  = (string) $node['path'];
			$findings[ $i ]['block'] = (string) $node['name'];
		}
		return $findings;
	}

	/* ───────────── 小工具 ───────────── */

	/**
	 * 一個發現。
	 *
	 * @param string $kind 種類（tag、on、url、attr、open）。
	 * @param string $key  跟位置無關的鍵（比對新舊用）。
	 * @param string $what 說明（不含 ‹›以外的角括號：錯誤訊息會去標籤）。
	 * @param string $attr 屬性名（有的話）。
	 * @return array{kind: string, key: string, what: string, attr: string, where: string, path: string, block: string}
	 */
	private static function finding( string $kind, string $key, string $what, string $attr = '' ): array {
		return [
			'kind'  => $kind,
			'key'   => $key,
			'what'  => $what,
			'attr'  => $attr,
			'where' => '',
			'path'  => '', // 0.3.0-beta.10：區塊路徑（locate() 補；錯誤的 data.details 用）。
			'block' => '', // 0.3.0-beta.10：區塊名稱。
			'at'    => -1, // 0.3.0-beta.11：在掃的字串裡的位置（scan_html 補；scan_document 換成原文位置給 locate()）。
			'tok'   => '', // 0.3.0-beta.11：發現所在的 token（標籤名、#comment；contextualize() 核對用）。
			'ctx'   => '', // 0.3.0-beta.11：contextualize() 加過的前綴（「-」＝看過、沒有前綴）。
		];
	}

	/**
	 * 0.3.0-beta.10：錯誤的 data.details（YSToolCaller 放進 structuredContent）：每個發現一項，最多 MAX_DETAILS 項。
	 * 只放種類、欄位、區塊路徑與名稱、屬性名、說明（說明是 describe() 同一段文字，已經把角括號換成 ‹›、截短）。
	 *
	 * @param array<int, array<string, string>> $findings 發現。
	 * @param string                            $field    欄位名。
	 * @return array<int, array<string, string>>
	 */
	private static function details( array $findings, string $field ): array {
		$out  = [];
		$seen = [];
		foreach ( $findings as $f ) {
			$item = [
				'kind'    => (string) $f['kind'],
				'field'   => $field,
				'message' => mb_substr( self::one( $f ), 0, 200 ),
			];
			if ( '' !== (string) ( $f['path'] ?? '' ) ) {
				$item['block_path'] = (string) $f['path'];
				$item['block']      = (string) ( $f['block'] ?? '' );
			}
			if ( '' !== (string) $f['attr'] ) {
				$item['attribute'] = mb_substr( (string) $f['attr'], 0, 60 );
			}
			$sig = md5( (string) wp_json_encode( $item ) );
			if ( isset( $seen[ $sig ] ) ) {
				continue;
			}
			$seen[ $sig ] = true;
			$out[]        = $item;
			if ( count( $out ) >= self::MAX_DETAILS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * BLOCKED_TAGS 的說明（1.8.0：有中文的翻成目前語言）。
	 *
	 * @param string $tag 標籤名（大寫）。
	 */
	private static function blocked_label( string $tag ): string {
		switch ( $tag ) {
			case 'IFRAME':
				return __( '‹iframe›（要嵌入影片或外部內容請用 core/embed 區塊）', 'ys-mcp' );
			case 'BASE':
				return __( '‹base›（會改掉整頁相對網址的基準）', 'ys-mcp' );
			case 'NOSCRIPT':
				return __( '‹noscript›（瀏覽器開著 JS 時內容的解析方式跟檢查器不同）', 'ys-mcp' );
		}
		return self::BLOCKED_TAGS[ $tag ];
	}

	/**
	 * 位置（scan_value() 的 $path）給人看的寫法（1.8.0）：把程式接上的那幾個字翻成目前語言。
	 * $path 本身是發現的鍵的一部分（跟舊內容、核准單比對），一律維持原文，只有寫進說明時才經過這裡。
	 *
	 * @param string $path 位置。
	 */
	private static function path_label( string $path ): string {
		$path = (string) preg_replace_callback( '/^(wp:\S+) 的屬性/', static fn( array $m ): string => sprintf( /* translators: %s: 區塊名稱 */ __( '%s 的屬性', 'ys-mcp' ), $m[1] ), $path );
		$path = (string) preg_replace_callback( '/^(‹[\w.-]+›) 的 (.+?)（JSON）/', static fn( array $m ): string => sprintf( /* translators: 1: 標籤 2: 屬性名 */ __( '%1$s 的 %2$s（JSON）', 'ys-mcp' ), $m[1], $m[2] ), $path );
		return str_replace( [ '（JSON 字串）', '（JSON）' ], [ __( '（JSON 字串）', 'ys-mcp' ), __( '（JSON）', 'ys-mcp' ) ], $path );
	}

	/**
	 * srcdoc 裡的 HTML 再掃一次（沒關好的標籤也算）。
	 *
	 * @param string $html   內容。
	 * @param int    $depth  目前層數。
	 * @param string $label  標籤（說明用）。
	 * @param string $key    鍵前綴。
	 * @return array<int, array<string, string>>
	 */
	private static function nested( string $html, int $depth, string $label, string $key ): array {
		$out = [];
		foreach ( self::scan_html( $html, $depth + 1 ) as $f ) {
			$f['key']  = $key . '|' . $f['key'];
			$f['what'] = sprintf( /* translators: 1: 標籤 2: 裡面的說明 */ __( '%1$s 的 srcdoc 裡：%2$s', 'ys-mcp' ), $label, $f['what'] );
			$out[]     = self::reset_at( $f );
		}
		return $out;
	}

	/**
	 * 0.3.0-beta.11：從別的字串（屬性值、JSON 字串）掃出來的發現：位置換成「不知道」，由外層補成那個元素或區塊的位置。
	 *
	 * @param array<string, mixed> $f 發現。
	 * @return array<string, mixed>
	 */
	private static function reset_at( array $f ): array {
		$f['at']  = -1;
		$f['tok'] = '';
		$f['ctx'] = '';
		return $f;
	}

	/**
	 * 危險的網址 scheme（照瀏覽器的網址解析：拿掉 tab 與換行、去掉開頭的控制字元與空白、不分大小寫）；沒有回空字串。
	 * 呼叫端給的值要已經解碼過實體（WP_HTML_Tag_Processor::get_attribute 會解）。
	 *
	 * @param string $value 值。
	 */
	public static function bad_url( string $value ): string {
		if ( '' === $value || false === strpos( $value, ':' ) ) {
			return '';
		}
		$s = strtolower( ltrim( str_replace( [ "\t", "\n", "\r" ], '', $value ), "\x00..\x20" ) );
		if ( preg_match( '/^(javascript|vbscript|livescript|mocha):/', $s, $m ) ) {
			return $m[1] . ':';
		}
		if ( preg_match( '#^data:\s*(text/html|application/xhtml\+xml)#', $s, $m ) ) {
			return 'data:' . $m[1];
		}
		return '';
	}

	/**
	 * 表單送出的地方是不是外站（相對網址、本站、非 http(s) 的 scheme 都不算；危險 scheme 另外由 bad_url 擋）。
	 *
	 * @param string $url 網址（已解碼）。
	 */
	private static function off_site( string $url ): bool {
		// 照瀏覽器的網址解析：拿掉 tab 與換行、去掉前後的控制字元與空白（trim() 不會拿掉 \x01 這類，&#1;https://外站 會漏）。
		$s = strtolower( trim( str_replace( [ "\t", "\n", "\r", '\\' ], [ '', '', '', '/' ], $url ), "\x00..\x20" ) );
		if ( '' === $s || ( 0 !== strpos( $s, '//' ) && ! preg_match( '#^[a-z][a-z0-9+.\-]*:#', $s ) ) ) {
			return false;
		}
		if ( ! preg_match( '#^(https?:)?//#', $s ) ) {
			return 1 === preg_match( '#^https?:#', $s ); // https:example.com 這種寫法當外站。
		}
		$host = (string) wp_parse_url( ( 0 === strpos( $s, '//' ) ? 'https:' : '' ) . $s, PHP_URL_HOST );
		return '' === $host || ! in_array( self::bare_host( $host ), self::own_hosts(), true );
	}

	/**
	 * 本站主機（home_url、site_url；去掉 www.）。
	 *
	 * @return string[]
	 */
	private static function own_hosts(): array {
		if ( null === self::$own_hosts ) {
			$hosts = [];
			foreach ( [ home_url(), site_url() ] as $url ) {
				$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
				if ( '' !== $host ) {
					$hosts[] = self::bare_host( $host );
				}
			}
			self::$own_hosts = array_values( array_unique( $hosts ) );
		}
		return self::$own_hosts;
	}

	/**
	 * 主機去掉 www. 與結尾的點。
	 *
	 * @param string $host 主機。
	 */
	private static function bare_host( string $host ): string {
		$host = rtrim( strtolower( $host ), '.' );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * {name: 'onclick', value: …} 或 ['onclick', '…'] 這種成對寫的事件屬性；沒有回空字串。
	 *
	 * @param array<mixed> $value 值。
	 */
	private static function event_pair( array $value ): string {
		$event = '/^\s*on(?:' . self::EVENTS . ')\s*$/i';
		foreach ( [ 'name', 'attribute', 'attr', 'key', 'prop' ] as $k ) {
			if ( ! isset( $value[ $k ] ) || ! is_string( $value[ $k ] ) || ( ! array_key_exists( 'value', $value ) && ! array_key_exists( 'val', $value ) ) ) {
				continue;
			}
			$name = strtolower( trim( $value[ $k ] ) );
			// 0.3.0-beta.11：name／attribute／attr 明寫的是屬性名（GreenShift 的 dynamicAttributes），on＋字母就算（新事件不必等清單）；
			// 只限一個字（one size、on_sale 這種有空白或底線的不是屬性名）。key、prop 是一般的鍵值配對，照舊只認已知事件。
			if ( in_array( $k, [ 'name', 'attribute', 'attr' ], true ) ? 1 === preg_match( '/^on[a-z]+$/', $name ) : 1 === preg_match( $event, $value[ $k ] ) ) {
				return $name;
			}
		}
		if ( 2 === count( $value ) && YSCanonicalJson::is_list( $value ) && is_string( $value[0] )&& is_scalar( $value[1] ) && preg_match( $event, $value[0] ) ) {
			return strtolower( trim( $value[0] ) );
		}
		return '';
	}

	/**
	 * 照 HTML 規格解碼屬性值裡的實體（WP_HTML_Decoder，WordPress 6.6 起；沒有時用 html_entity_decode）。
	 *
	 * @param string $value 值。
	 */
	private static function decode( string $value ): string {
		if ( false === strpos( $value, '&' ) ) {
			return $value;
		}
		if ( class_exists( '\WP_HTML_Decoder' ) ) {
			return \WP_HTML_Decoder::decode_attribute( $value );
		}
		return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * 列出發現（最多 $max 個，重複的只列一次）。
	 *
	 * @param array<int, array<string, string>> $findings 發現。
	 * @param int                               $max      最多幾個。
	 */
	private static function describe( array $findings, int $max ): string {
		$lines = [];
		foreach ( $findings as $f ) {
			$lines[ self::one( $f ) ] = true;
		}
		$lines = array_keys( $lines );
		$shown = array_slice( $lines, 0, $max );
		return implode( __( '；', 'ys-mcp' ), $shown ) . ( count( $lines ) > $max ? sprintf( /* translators: %s: 總共幾處 */ __( '…共 %s 處', 'ys-mcp' ), count( $lines ) ) : '' );
	}

	/**
	 * 一個發現的說明（位置＋內容）。
	 *
	 * @param array<string, string> $f 發現。
	 */
	private static function one( array $f ): string {
		return ( '' !== $f['where'] ? $f['where'] . ' ' : '' ) . $f['what'];
	}

	/**
	 * 訊息裡引用的一小段（角括號換成 ‹ ›：錯誤訊息會去標籤；控制字元拿掉）。
	 *
	 * @param string $text 文字。
	 * @param int    $max  最多幾個字。
	 */
	private static function snippet( string $text, int $max ): string {
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text );
		$cut  = mb_substr( $text, 0, $max );
		return str_replace( [ '<', '>' ], [ '‹', '›' ], $cut ) . ( mb_strlen( $text ) > $max ? '…' : '' );
	}

	/**
	 * 沒有 HTML API 時的退路（WordPress 6.2 以前；YS MCP 需要 6.9，正常不會走到）：正則，寧可多擋。
	 *
	 * @param string $html HTML。
	 * @return array<int, array<string, string>>
	 */
	private static function scan_html_fallback( string $html ): array {
		$out  = [];
		$flat = html_entity_decode( (string) preg_replace( '/[\t\n\r]/', '', $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( preg_match( '/<\s*\/?\s*(script|iframe|frame|frameset|object|embed|applet|base|noscript|portal|fencedframe)\b/i', $flat, $m ) ) {
			$out[] = self::finding( 'tag', 'tag|' . strtoupper( $m[1] ) . '|' . md5( $html ), '‹' . strtolower( $m[1] ) . '›' );
		}
		if ( preg_match( '/<[^>]*[\s\/"\']on[a-z]+\s*=/i', $flat ) ) {
			$out[] = self::finding( 'on', 'on|' . md5( $html ), __( 'on* 事件屬性', 'ys-mcp' ) );
		}
		if ( preg_match( '/(javascript|vbscript)\s*:|data:\s*text\/html/i', $flat ) ) {
			$out[] = self::finding( 'url', 'url|' . md5( $html ), __( 'javascript:／vbscript:／data:text/html 網址', 'ys-mcp' ) );
		}
		return $out;
	}
}
