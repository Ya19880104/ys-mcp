<?php
/**
 * YS CACHE 設定的說明（純資料）：每一格在後台哪個分頁、叫什麼、有哪些選項、改了會怎樣、能不能改
 *
 * 網站上有哪些格、現值與上下限以 YS CACHE 為準（YSCacheEnv、YSCacheFields）；這裡補 YS CACHE 沒有提供的說明。
 * 名稱與選項寫 [ 英文原文, 中文 ]：先用英文原文向 YS CACHE 自己的翻譯要（跟後台畫面同一句），要不到才用這裡的中文。
 *
 * 每一格的項目：
 * - tab、kind（checkbox、number、select、textarea、text、password、list）、label、hint（這一格是什麼）；
 *   under 名稱單獨看不懂或跟別頁重複，前面要加分頁名稱（「排除：路徑」）
 * - names 選項；min、max、step、unit 數字的範圍與單位；from 上下限在 YS CACHE 的哪個常數（讀得到就用它的）
 * - why 不能改的原因（沒有＝可以改）；secret 金鑰；credential 編號、帳號、網址（只看得到後 4 碼）
 * - keep 存檔後頁面快取留著；outer 「自動清除」開著時伺服器與 CDN 也一起清
 * - on、off、to、more、less 打開、關掉、改成某個選項、多出幾行、少掉幾行時核准單要提醒的話；watch 多出的行符合這個寫法（正規式）時要提醒的話
 * - for 只有某些 CDN 層才有（api＝不是 CNAME；cloudflare）；once 只能關、不能再打開的開關，關著時不能改的原因；
 *   fixed 這一層勾過「我已確認…」時不能改的原因
 * - auto YS CACHE 每次儲存都會照當時的環境自己重新決定的；那樣變的不算這次動到
 * - base 舊版沒有的格子，新版的預設值（空的、關著的不用寫）；換回舊版時用來看留下的有沒有改過
 *
 * @package YangSheep\MCP\Tools\YSCache
 */

namespace YangSheep\MCP\Tools\YSCache;

defined( 'ABSPATH' ) || exit;

final class YSCacheCatalog {

	/** CDN 每一層的格子的開頭；後面的 [] 在網站上是 [第幾層-識別碼]。 */
	public const LAYER = 'providers.cdn[].';

	/** 預載分類：有哪些照這個網站。 */
	public const PRELOAD = 'preload_types.*';

	/** 不認得的格子放這一頁。 */
	public const OTHER_TAB = 'other';

	/** 後台分頁（順序照畫面）。 */
	public const TABS = [
		'html'       => [ 'HTML cache', 'HTML 快取' ],
		'exclusions' => [ 'Exclusions', '排除' ],
		'opcache'    => [ 'OPcache and Redis', 'OPcache 與 Redis' ],
		'css'        => [ '', 'CSS' ],
		'javascript' => [ '', 'JavaScript' ],
		'detection'  => [ 'Automatic detection', '自動偵測' ],
		'cdn'        => [ 'CDN layers', 'CDN 層' ],
		'ys-cloud'   => [ 'YS CLOUD Integration', 'YS CLOUD 整合' ],
		'nginx'      => [ 'Nginx Cache (Beta)', 'Nginx 快取（Beta）' ],
		'litespeed'  => [ 'LiteSpeed Cache (Beta)', 'LiteSpeed Cache（Beta）' ],
	];

	/** 頁面快取由誰負責。 */
	public const OWNERS = [
		'ys-cloud'  => [ 'YS CLOUD manages the HTML cache.', 'HTML 快取由 YS CLOUD 管理。' ],
		'nginx'     => [ 'Nginx manages the HTML cache.', 'HTML 快取由 Nginx 管理。' ],
		'litespeed' => [ 'LiteSpeed Cache manages the HTML cache.', 'HTML 快取由 LiteSpeed Cache 管理。' ],
		'ys-cache'  => [ 'YS CACHE manages the HTML cache.', '目前使用 YS CACHE 的 HTML 快取設定。' ],
		'off'       => [ 'HTML caching is disabled.', 'HTML 快取已停用。' ],
	];

	/** CDN 層金鑰的名稱照供應商不同。 */
	public const KEY_LABELS = [
		'cloudflare'        => [ 'Cloudflare API Token', 'Cloudflare API Token' ],
		'cloudflare-global' => [ 'Cloudflare Global API Key', 'Cloudflare Global API Key' ],
		'bunny'             => [ 'Bunny account API key', 'Bunny 帳戶 API 金鑰' ],
		'gcore'             => [ 'Gcore API token', 'Gcore API Token' ],
	];

	/** 自動整理的時機。 */
	private const MODES = [
		'full'   => [ 'When it is full (recommended)', '滿了才清（建議）' ],
		'daily'  => [ 'Every day', '每天' ],
		'weekly' => [ 'Every week', '每週' ],
		'off'    => [ 'Never', '關閉' ],
	];

	private const WHY_SECRET   = '金鑰請使用者自己到後台填。';
	private const WHY_ID       = '編號、帳號與網址請使用者自己到後台填（改了要重新輸入金鑰）。';
	private const WHY_LAYER    = '換掉時 YS CACHE 會把這一層存好的金鑰清掉，請使用者到後台改。';
	private const WHY_VERIFIED = '這一格代表「有人實際確認過」，請使用者確認後自己到後台勾。';
	private const WHY_SERVER   = '改由伺服器負責頁面快取之前，要先有人確認主機的排除規則，請使用者到後台開關。';
	private const WHY_KEY_GONE = '刪掉存好的金鑰請使用者自己到後台做。';

	private const TEST_CART = '存好後請實際走一次：加入購物車、購物車、結帳。';
	private const JS_DEFER  = '換了延後執行的程式，可能讓購物車、結帳、付款按鈕或選單失效。' . self::TEST_CART;
	private const FORM_ONLY = '只能放公開的簡單表單。有付款、驗證碼，或會自動帶入個人資料的表單不能放。';
	private const TOO_WIDE  = '這樣幾乎所有訪客都看不到快取，網站會變慢';
	private const STALE_CDN = '內容變更時不會清這一層，訪客可能看到 CDN 上的舊內容。';

	/** 每一格。 */
	public const FIELDS = [
		'enabled'                          => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '使用 YS CACHE 時，啟用訪客 HTML 快取',
			'id'    => 'Enable guest HTML caching when using YS CACHE',
			'hint'  => '頁面快取的總開關。開著時訪客看到的是存好的頁面，不用每次重新產生。',
			'outer' => true,
			'off'   => '關掉後，訪客每次開頁面都要重新產生，網站會變慢，主機負擔也會變重。',
		],
		'ttl_seconds'                      => [
			'tab'   => 'html',
			'kind'  => 'number',
			'label' => '快取時效',
			'id'    => 'Cache lifetime',
			'hint'  => '一頁最多存幾秒。最長 12 小時：頁面裡給訪客用的安全代碼，再久就會過期。',
			'min'   => 1,
			'max'   => 43200,
			'from'  => [ 'max' => 'Database\YSCacheSettingsRepo::MAX_TTL_SECONDS' ],
			'step'  => 1,
			'unit'  => '秒',
			'outer' => true,
		],
		'ttl_unit'                         => [
			'tab'   => 'html',
			'kind'  => 'select',
			'label' => '時間單位',
			'id'    => 'Time unit',
			'hint'  => '快取時效在後台畫面上用什麼單位顯示，不影響秒數。',
			'names' => [
				's'   => [ '', 'S（秒）' ],
				'min' => [ '', 'MIN（分鐘）' ],
				'hr'  => [ '', 'HR（小時）' ],
				'day' => [ '', 'DAY（天）' ],
			],
		],
		'early'                            => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '在 WordPress 載入前送出快取頁面',
			'id'    => 'Serve cached pages before WordPress loads',
			'hint'  => '最快的送法，不用等 WordPress 載入。需要 HTTPS，以及 wp-config.php 的 WP_CACHE。',
			'outer' => true,
			'on'    => '打開時，YS CACHE 可能會在 wp-config.php 打開 WP_CACHE。',
			'off'   => '關掉後，快取頁要等 WordPress 載入才送出，會比較慢。',
		],
		'serve_cart_visitors'              => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '對購物車內有商品的顧客也送出快取頁面',
			'id'    => 'Serve cached pages to shoppers with items in the cart',
			'hint'  => '購物車裡有商品的顧客也看快取頁。購物車、結帳、帳戶頁一律不快取，跟這一格無關。',
			'outer' => true,
			'on'    => '佈景主題如果在商品頁、分類頁顯示跟購物車有關的價格或訊息，打開後顧客可能看到不對的內容。存好後請加一件商品，再逛幾頁確認。',
		],
		'serve_ys_cart_visitors'           => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '對 YS CART 購物車內有商品的訪客也送出快取頁面',
			'id'    => 'Serve cached pages to YS CART shoppers with items in the cart',
			'hint'  => 'YS CART 的購物車裡有商品的顧客也看快取頁。需要 YS CART 3.0.7 以上，版本不夠時打開也沒有作用。購物車、結帳、帳戶頁一律不快取，跟這一格無關。',
			'outer' => true,
			'on'    => '需要 YS CART 3.0.7 以上才有作用。佈景主題或別的外掛如果在其他頁面顯示跟購物車有關的價格或訊息，打開後顧客可能看到不對的內容。存好後請加一件商品，再逛幾頁確認。',
		],
		'share_devices'                    => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '電腦與手機共用同一份頁面',
			'id'    => 'Use one copy of each page for computers and phones',
			'hint'  => '每一頁只產生、只存一份，省主機資源。',
			'outer' => true,
			'on'    => '打開後手機看到的是電腦版產生的那一份。手機和電腦內容不同的網站（例如手機另有一套選單）不能開。存好後請用手機看一次。',
		],
		'cache_search'                     => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '搜尋結果也快取',
			'id'    => 'Cache search results too',
			'hint'  => '每個搜尋字詞各存一份，最多一小時。剛上架的內容，最多要一小時才會出現在存過的搜尋結果裡。',
		],
		'preload'                          => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '預載公開頁面（桌機與手機）',
			'id'    => 'Preload public pages (desktop and phone)',
			'hint'  => '清除快取之後，在背景先把公開頁面重新產生好。',
			'keep'  => true,
			'off'   => '關掉後，每次清除快取，每一頁的第一位訪客要等頁面重新產生。',
		],
		'preload_pages'                    => [
			'tab'   => 'html',
			'kind'  => 'number',
			'label' => '每分鐘頁數',
			'id'    => 'Pages per minute',
			'hint'  => '預載每分鐘最多產生幾頁。主機忙的時候調低。',
			'min'   => 1,
			'max'   => 500,
			'from'  => [ 'max' => 'YSCachePreload::MAX_RUN_PAGES' ],
			'step'  => 1,
			'unit'  => '頁',
			'keep'  => true,
		],
		'preload_delay'                    => [
			'tab'   => 'html',
			'kind'  => 'number',
			'label' => '請求間隔（秒）',
			'id'    => 'Seconds between requests',
			'hint'  => '預載時，每產生一頁停幾秒。主機忙的時候調高。',
			'min'   => 0,
			'max'   => 10,
			'from'  => [ 'max' => 'YSCachePreload::MAX_DELAY' ],
			'step'  => 0.1,
			'unit'  => '秒',
			'keep'  => true,
		],
		self::PRELOAD                      => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '預載這些頁面',
			'id'    => 'Preload these pages',
			'hint'  => '要不要先產生這一類頁面。關掉只是不主動產生，訪客打開時照樣快取。',
			'keep'  => true,
		],
		'preload_exclude'                  => [
			'tab'   => 'html',
			'kind'  => 'textarea',
			'label' => '不預載這些頁面',
			'id'    => 'Do not preload these pages',
			'hint'  => '每行一條路徑，* 代表任意文字，例如 /author/*。符合的頁面不預載，訪客打開時照樣快取。',
			'keep'  => true,
		],
		'prefetch'                         => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '滑鼠停留時預先抓取連結',
			'id'    => 'Prefetch links on hover',
			'hint'  => '滑鼠停在連結上時先抓那一頁，點下去幾乎馬上打開。',
		],
		'ignore_params'                    => [
			'tab'   => 'html',
			'kind'  => 'textarea',
			'label' => '額外忽略的查詢參數',
			'id'    => 'Additional ignored query parameters',
			'hint'  => '每行一個參數名稱（英文、數字、_ . - [ ]，不能用 *）。網址帶這些參數時仍送同一份快取（utm_、fbclid 這類已經內建）。',
			'outer' => true,
			'more'  => '加進來的參數，WordPress 會讀不到。優惠碼、推薦人、幣別這類連結用到的參數不能放。',
		],
		'cache_query_params'               => [
			'tab'   => 'html',
			'kind'  => 'textarea',
			'label' => '另外快取的查詢參數',
			'id'    => 'Query parameters cached separately',
			'hint'  => '每行一個參數名稱（小寫英文、數字、_、-）。依參數的值各存一份。',
			'outer' => true,
		],
		'auto_purge'                       => [
			'tab'   => 'html',
			'kind'  => 'checkbox',
			'label' => '公開內容變更後自動清除快取',
			'id'    => 'Purge caches when published content changes',
			'hint'  => '商品、文章等公開內容改了之後，自動清掉相關的頁面。',
			'off'   => '關掉後，改商品、價格、庫存或文章，網站上的頁面不會自動更新。訪客會看到舊的內容，直到快取過期（最長 {ttl}）或有人手動清除。',
		],
		'always_purge'                     => [
			'tab'   => 'html',
			'kind'  => 'textarea',
			'label' => '永遠清除這些頁面',
			'id'    => 'Always purge these pages',
			'hint'  => '每行一個本站路徑，最多 50 行，不能用 *。公開內容有變更時，這些頁面都一起清。',
			'keep'  => true,
		],
		'exclude_paths'                    => [
			'tab'   => 'exclusions',
			'under' => true,
			'kind'  => 'textarea',
			'label' => '路徑',
			'id'    => 'Paths',
			'hint'  => '每行一條路徑，* 代表任意文字，例如 /members/*。符合的頁面完全不快取。',
			'outer' => true,
			'less'  => '拿掉的路徑會開始被快取：{less}。會員、訂單這類每個人看到不同內容的頁面不能拿掉。',
		],
		'exclude_cookies'                  => [
			'tab'   => 'exclusions',
			'under' => true,
			'kind'  => 'textarea',
			'label' => 'Cookie',
			'id'    => '',
			'hint'  => '每行一個 Cookie 名稱的開頭。帶著符合的 Cookie 的訪客不看快取。',
			'outer' => true,
			'less'  => '帶著這些 Cookie 的訪客會開始看到快取頁：{less}。',
			'watch' => [ '/^(?:.{0,2}|_ga)\**$/Diu' => self::TOO_WIDE ],
		],
		'exclude_agents'                   => [
			'tab'   => 'exclusions',
			'under' => true,
			'kind'  => 'textarea',
			'label' => 'User-Agent',
			'id'    => '',
			'hint'  => '每行一段瀏覽器識別文字，不能用 *。識別文字裡有這一段的訪客不看快取。',
			'outer' => true,
			'less'  => '這些瀏覽器的訪客會開始看到快取頁：{less}。',
			'watch' => [
				'/^(?:[^*]{1,2}|(?:mozilla|applewebkit|safari|chrome|gecko)(?:\/[\d.]*)?)$/Diu' => self::TOO_WIDE,
				'/\*/' => '這一格不能用 *，有 * 的行對不到任何瀏覽器，等於沒寫',
				'/;/' => '有 ; 的行整行當成一段文字比，不會拆成兩個；要寫兩個請分成兩行',
			],
		],
		'ttl_paths'                        => [
			'tab'   => 'exclusions',
			'kind'  => 'textarea',
			'label' => '依路徑縮短 HTML 快取時效',
			'id'    => 'Shorter HTML lifetime by path',
			'hint'  => '每行「路徑 秒數」，例如 /news/* 300 是這一區只存 5 分鐘。只能比整站的時效短，不能延長。',
			'outer' => true,
		],
		'public_cf7_paths'                 => [
			'tab'   => 'exclusions',
			'kind'  => 'textarea',
			'label' => '公開表單路徑（Beta）',
			'id'    => 'Public form paths (Beta)',
			'hint'  => '每行一條路徑。這些頁面的 Contact Form 7 表單每位訪客各自產生，頁面其他部分照樣快取，最多 5 分鐘。',
			'outer' => true,
			'more'  => self::FORM_ONLY,
		],
		'public_form_fragments'            => [
			'tab'   => 'exclusions',
			'kind'  => 'checkbox',
			'label' => '在這些路徑為每位訪客重新產生支援的 WPForms Lite、Fluent Forms 與 JetFormBuilder 表單',
			'id'    => 'Also render supported WPForms Lite, Fluent Forms and JetFormBuilder forms per visitor on these paths',
			'hint'  => '「公開表單路徑」也支援這三種外掛的簡單表單。',
			'outer' => true,
			'on'    => self::FORM_ONLY,
		],
		'upkeep_hour'                      => [
			'tab'   => 'opcache',
			'kind'  => 'number',
			'label' => '離峰時段開始時間',
			'id'    => 'Quiet hours start at',
			'hint'  => 'OPcache 與物件快取從幾點（網站時區）起的三小時內整理，一天最多一次。',
			'min'   => 0,
			'max'   => 23,
			'step'  => 1,
			'unit'  => '點',
			'keep'  => true,
			'base'  => 5,
		],
		'opcache_upkeep'                   => [
			'tab'   => 'opcache',
			'kind'  => 'select',
			'label' => '自動重設 OPcache',
			'id'    => 'Reset OPcache automatically',
			'hint'  => '什麼時候重設 PHP 的程式碼快取。重設後的頭幾個請求會比較慢。',
			'names' => self::MODES,
			'keep'  => true,
			'base'  => 'full',
		],
		'providers.opcache.enabled'        => [
			'tab'   => 'opcache',
			'kind'  => 'checkbox',
			'label' => '清除整站時重設 OPcache',
			'id'    => '',
			'hint'  => '清整站的頁面快取時，一起重設 PHP 的程式碼快取。',
			'auto'  => true,
			'why'   => '這是舊版 YS CACHE 的開關，請使用者到後台改。更新 YS CACHE 之後就沒有這一格，改用「自動重設 OPcache」。',
		],
		'object_upkeep'                    => [
			'tab'   => 'opcache',
			'kind'  => 'select',
			'label' => '自動清理物件快取',
			'id'    => 'Clean the object cache automatically',
			'hint'  => '什麼時候清物件快取（Redis）。清完到重新填滿之前會比較慢；網站沒有物件快取時沒有作用。',
			'names' => self::MODES,
			'keep'  => true,
			'base'  => 'full',
		],
		'object_limit_mb'                  => [
			'tab'   => 'opcache',
			'kind'  => 'number',
			'label' => '多大算滿（MB）',
			'id'    => 'Size that counts as full (MB)',
			'hint'  => 'Redis 自己沒有設上限時，用超過幾 MB 算滿。有設上限時以上限的九成算滿，不看這一格。',
			'min'   => 32,
			'max'   => 65536,
			'from'  => [
				'min' => 'YSCacheUpkeep::MIN_LIMIT_MB',
				'max' => 'YSCacheUpkeep::MAX_LIMIT_MB',
			],
			'step'  => 1,
			'unit'  => 'MB',
			'keep'  => true,
			'base'  => 256,
		],
		'assets.css_minify'                => [
			'tab'   => 'css',
			'kind'  => 'checkbox',
			'label' => '壓縮 CSS',
			'id'    => 'Minify CSS',
			'hint'  => '縮小本站的 CSS 檔。',
			'on'    => '壓縮 CSS 偶爾會讓版面跑掉。存好後請看一次首頁與商品頁。',
		],
		'assets.css_excludes'              => [
			'tab'   => 'css',
			'kind'  => 'textarea',
			'label' => 'CSS 排除',
			'id'    => 'CSS exclusions',
			'hint'  => '每行一個樣式代號或路徑，路徑可以用 *。符合的不壓縮。',
		],
		'assets.js_minify'                 => [
			'tab'   => 'javascript',
			'kind'  => 'checkbox',
			'label' => '壓縮 JavaScript',
			'id'    => 'Minify JavaScript',
			'hint'  => '縮小本站的 JavaScript 檔。',
			'on'    => '壓縮 JavaScript 可能影響購物車與結帳。' . self::TEST_CART,
		],
		'assets.js_defer'                  => [
			'tab'   => 'javascript',
			'kind'  => 'checkbox',
			'label' => '延後執行 JavaScript',
			'id'    => 'Defer JavaScript',
			'hint'  => '讓「要延後執行的指令碼識別代碼」列出的程式等頁面排好才執行。那一格空白時沒有作用。',
			'on'    => '延後執行 JavaScript 可能讓購物車、結帳、付款按鈕或選單失效。' . self::TEST_CART,
		],
		'assets.js_defer_include'          => [
			'tab'   => 'javascript',
			'kind'  => 'textarea',
			'label' => '要延後執行的指令碼識別代碼',
			'id'    => 'Script handles to defer',
			'hint'  => '每行一個 WordPress 程式代號，不能用 *。只有列出的才延後。',
			'more'  => self::JS_DEFER,
			'less'  => self::JS_DEFER,
		],
		'assets.js_excludes'               => [
			'tab'   => 'javascript',
			'kind'  => 'textarea',
			'label' => 'JavaScript 排除',
			'id'    => 'JavaScript exclusions',
			'hint'  => '每行一個程式代號或路徑，路徑可以用 *。壓縮與延後都不處理。',
			'less'  => '拿掉的程式會開始被壓縮或延後執行：{less}。' . self::TEST_CART,
		],
		'auto_detect'                      => [
			'tab'   => 'detection',
			'kind'  => 'checkbox',
			'label' => '自動偵測相容的伺服器整合',
			'id'    => 'Detect compatible server integrations',
			'hint'  => '自動偵測主機提供的伺服器快取。',
		],
		'providers.alias_hosts'            => [
			'tab'   => 'cdn',
			'kind'  => 'textarea',
			'label' => '網站別名網域',
			'id'    => 'Website alias hostnames',
			'hint'  => '每行一個網域：打開是同一個網站的其他網域。清除快取時一起清。',
			'outer' => true,
		],
		'providers.cdn'                    => [
			'tab'   => 'cdn',
			'kind'  => 'list',
			'label' => 'CDN 層',
			'id'    => 'CDN layers',
			'hint'  => '由網站往外的順序，最多 5 層。',
			'why'   => '新增、移除 CDN 層與換順序要填金鑰與編號，請使用者到後台做。',
		],
		self::LAYER . 'provider'           => [
			'tab'   => 'cdn',
			'kind'  => 'select',
			'label' => '供應商',
			'id'    => 'Provider',
			'hint'  => 'CNAME 只改寫檔案網址，不能清除。',
			'names' => [
				'cloudflare' => [ '', 'Cloudflare' ],
				'gcore'      => [ '', 'Gcore' ],
				'bunny'      => [ '', 'Bunny CDN' ],
				'cname'      => [ '', 'CNAME' ],
			],
			'why'   => self::WHY_LAYER,
		],
		self::LAYER . 'scope'              => [
			'tab'   => 'cdn',
			'kind'  => 'select',
			'label' => 'CDN 傳遞範圍',
			'id'    => 'CDN delivery scope',
			'hint'  => '這一層負責送哪些檔案。',
			'names' => [
				'all'       => [ 'Entire site', '全站' ],
				'html'      => [ 'HTML only', '僅 HTML' ],
				'code'      => [ 'JavaScript and CSS', 'JavaScript、CSS' ],
				'static'    => [ 'Static assets (JavaScript, CSS, images, and more)', 'JavaScript、CSS、圖片等靜態資源' ],
				'html_code' => [ 'HTML, JavaScript, and CSS', 'HTML、JavaScript、CSS' ],
			],
			'outer' => true,
			'fixed' => '這一層勾過「我已確認…」。換了傳遞範圍，那次確認就不算數，要重新確認過再勾。',
		],
		self::LAYER . 'hostname'           => [
			'tab'   => 'cdn',
			'kind'  => 'text',
			'label' => '主機名稱',
			'id'    => 'Hostname',
			'hint'  => 'CDN 的網域。',
			'why'   => self::WHY_LAYER,
		],
		self::LAYER . 'zone_id'            => [
			'tab'        => 'cdn',
			'kind'       => 'text',
			'label'      => '區域／資源 ID',
			'id'         => 'Zone / Resource ID',
			'hint'       => '這一層在 CDN 商那邊的編號。',
			'credential' => true,
			'for'        => 'api',
			'why'        => self::WHY_ID,
		],
		self::LAYER . 'auth_type'          => [
			'tab'   => 'cdn',
			'kind'  => 'select',
			'label' => 'Cloudflare 驗證方式',
			'id'    => 'Cloudflare credential type',
			'hint'  => '金鑰是哪一種。',
			'names' => [
				'token'      => [ 'API Token (recommended, no email)', 'API Token（建議，不需 Email）' ],
				'global_key' => [ 'Global API Key (needs the account email)', 'Global API Key（需要帳號 Email）' ],
			],
			'for'   => 'cloudflare',
			'why'   => self::WHY_LAYER,
		],
		self::LAYER . 'token'              => [
			'tab'    => 'cdn',
			'kind'   => 'password',
			'label'  => 'API 權杖或金鑰',
			'id'     => '',
			'hint'   => '清除這一層用的金鑰。',
			'secret' => true,
			'for'    => 'api',
			'why'    => self::WHY_SECRET,
		],
		self::LAYER . 'auth_email'         => [
			'tab'        => 'cdn',
			'kind'       => 'text',
			'label'      => 'Cloudflare 帳號 Email',
			'id'         => 'Cloudflare account email',
			'hint'       => '用 Global API Key 時才要填。',
			'credential' => true,
			'for'        => 'cloudflare',
			'why'        => self::WHY_ID,
		],
		self::LAYER . 'auto_purge'         => [
			'tab'   => 'cdn',
			'kind'  => 'select',
			'label' => '自動清除方式',
			'id'    => 'Automatic purge policy',
			'hint'  => '內容變更時，這一層要不要跟著自動清。',
			'names' => [
				'inherit' => [ 'Follow site settings', '依全站設定' ],
				'off'     => [ 'Manual only', '僅手動清除' ],
			],
			'for'   => 'api',
			'outer' => true,
			'to'    => [ 'off' => '改成僅手動清除後，' . self::STALE_CDN ],
		],
		self::LAYER . 'enabled'            => [
			'tab'   => 'cdn',
			'kind'  => 'checkbox',
			'label' => '啟用 API 清除',
			'id'    => 'Enable API purging',
			'hint'  => '允許 YS CACHE 呼叫這家 CDN 的 API 清除快取。',
			'for'   => 'api',
			'outer' => true,
			'off'   => '關掉後，' . self::STALE_CDN,
		],
		self::LAYER . 'html_cache_verified' => [
			'tab'   => 'cdn',
			'kind'  => 'checkbox',
			'label' => '我已確認 CDN 會對有狀態的請求套用快取排除。',
			'id'    => 'I verified the CDN bypass rules for stateful requests.',
			'hint'  => '勾了才會讓 CDN 存頁面。',
			'for'   => 'api',
			'why'   => self::WHY_VERIFIED,
		],
		self::LAYER . 'rewrite_urls'       => [
			'tab'   => 'cdn',
			'kind'  => 'checkbox',
			'label' => '將公開資源網址改寫至此 CDN 主機名稱',
			'id'    => 'Rewrite public asset URLs to this CDN hostname',
			'hint'  => '把本站公開檔案的網址換成這一層的主機名稱。',
			'outer' => true,
			'on'    => '請先確認這個主機名稱已經能送出檔案，不然圖片與樣式會載不到。存好後請看一次首頁。',
		],
		self::LAYER . 'rewrite_images'     => [
			'tab'   => 'cdn',
			'kind'  => 'checkbox',
			'label' => '保留既有媒體庫圖片改寫',
			'id'    => 'Keep legacy Media Library image rewriting',
			'hint'  => '舊版留下的圖片網址改寫，只有原本就開著的網站才用得到。',
			'once'  => '這是舊版留下的設定，關著就不能再打開，後台也沒有這一格。',
			'outer' => true,
			'off'   => '關掉後就沒辦法再打開，後台也不會再有這一格。',
		],
		self::LAYER . 'purge_entire_zone'  => [
			'tab'   => 'cdn',
			'kind'  => 'checkbox',
			'label' => '清除整個 Cloudflare Zone',
			'id'    => 'Purge the entire Cloudflare zone',
			'hint'  => '清整站快取時，把整個 Cloudflare 區域一次清掉。傳遞範圍是全站時才有作用。',
			'for'   => 'cloudflare',
			'outer' => true,
			'on'    => '清整站快取時，同一個 Cloudflare 區域裡其他網站的快取也會一起清掉。',
		],
		'providers.enhance.enabled'        => [
			'tab'   => 'ys-cloud',
			'kind'  => 'checkbox',
			'label' => '啟用 YS CLOUD 伺服器快取清除',
			'id'    => 'Enable YS CLOUD server cache purging',
			'hint'  => '允許 YS CACHE 清 YS CLOUD 主機的伺服器快取。',
			'off'   => '關掉後，內容變更時不會清 YS CLOUD 主機的快取，訪客可能看到舊的內容。',
		],
		'providers.enhance.url'            => [
			'tab'        => 'ys-cloud',
			'kind'       => 'text',
			'label'      => 'YS CLOUD 控制面板網址',
			'id'         => 'YS CLOUD control panel URL',
			'hint'       => 'YS CLOUD 的連線資料。',
			'credential' => true,
			'why'        => self::WHY_ID,
		],
		'providers.enhance.domain_id'      => [
			'tab'        => 'ys-cloud',
			'kind'       => 'text',
			'label'      => '網域 ID',
			'id'         => 'Domain ID',
			'hint'       => 'YS CLOUD 的連線資料。',
			'credential' => true,
			'why'        => self::WHY_ID,
		],
		'providers.enhance.org_id'         => [
			'tab'        => 'ys-cloud',
			'kind'       => 'text',
			'label'      => 'Organisation ID（選填）',
			'id'         => 'Organization ID (optional)',
			'hint'       => 'YS CLOUD 的連線資料，可以不填。',
			'credential' => true,
			'why'        => self::WHY_ID,
		],
		'providers.enhance.token'          => [
			'tab'    => 'ys-cloud',
			'kind'   => 'password',
			'label'  => 'YS CLOUD API 權杖',
			'id'     => 'YS CLOUD API token',
			'hint'   => '清 YS CLOUD 主機快取用的金鑰。',
			'secret' => true,
			'why'    => self::WHY_SECRET,
		],
		'providers.enhance.delegate_html'  => [
			'tab'   => 'ys-cloud',
			'kind'  => 'checkbox',
			'label' => '使用 YS CLOUD 管理 HTML 快取',
			'id'    => 'Use YS CLOUD for HTML caching',
			'hint'  => '頁面改由 YS CLOUD 主機快取，YS CACHE 自己不再存頁面。',
			'why'   => self::WHY_SERVER,
		],
		'providers.enhance.rules_verified' => [
			'tab'   => 'ys-cloud',
			'under' => true,
			'kind'  => 'checkbox',
			'label' => '我已確認伺服器會對有狀態的請求繞過快取。',
			'id'    => 'I verified that the server bypasses the cache for stateful requests.',
			'hint'  => '登入、購物車、表單這類請求，主機要直接交給 WordPress。',
			'why'   => self::WHY_VERIFIED,
		],
		'providers.nginx.enabled'          => [
			'tab'   => 'nginx',
			'kind'  => 'checkbox',
			'label' => '使用 Nginx 管理 HTML 快取與來源站清除',
			'id'    => 'Use Nginx Cache for HTML and origin purges',
			'hint'  => '頁面改由主機的 Nginx 快取，YS CACHE 自己不再存頁面。',
			'why'   => self::WHY_SERVER,
		],
		'providers.nginx.rules_verified'   => [
			'tab'   => 'nginx',
			'under' => true,
			'kind'  => 'checkbox',
			'label' => '我已確認伺服器會對有狀態的請求繞過快取。',
			'id'    => 'I verified that the server bypasses the cache for stateful requests.',
			'hint'  => '登入、購物車、表單這類請求，主機要直接交給 WordPress。',
			'why'   => self::WHY_VERIFIED,
		],
		'providers.litespeed.enabled'      => [
			'tab'   => 'litespeed',
			'kind'  => 'checkbox',
			'label' => '使用 LiteSpeed Cache 管理 HTML 快取及來源層清除',
			'id'    => 'Use LiteSpeed Cache for HTML and origin purges',
			'hint'  => '頁面改由主機的 LiteSpeed 快取，YS CACHE 自己不再存頁面。',
			'why'   => self::WHY_SERVER,
		],
		'providers.litespeed.rules_verified' => [
			'tab'   => 'litespeed',
			'under' => true,
			'kind'  => 'checkbox',
			'label' => '我已確認伺服器會對有狀態的請求繞過快取。',
			'id'    => 'I verified that the server bypasses the cache for stateful requests.',
			'hint'  => '登入、購物車、表單這類請求，主機要直接交給 WordPress。',
			'why'   => self::WHY_VERIFIED,
		],
	];

	/** 後台有、但不列也不收的：[ 分頁, 原因 ]。 */
	public const CLOSED = [
		self::LAYER . 'clear_token'     => [ 'cdn', self::WHY_KEY_GONE ],
		'providers.enhance.clear_token' => [ 'ys-cloud', self::WHY_KEY_GONE ],
		'ys_cache_never_cache'          => [ 'exclusions', '「不要快取這個頁面」是單篇內容的設定，請使用者到那一篇的編輯畫面勾。也可以把那一頁的路徑加進「路徑」（exclude_paths）。' ],
	];

	/** 存在設定裡、但不是後台的格子：內部紀錄、舊版留下的。 */
	public const INTERNAL = [ 'preload_skip', 'early_paths', 'early_pixel_shell', 'guest_template', 'resume', 'rocket_migration_id', 'ttl', self::LAYER . 'role', self::LAYER . 'token_constant', 'providers.enhance.auto_purge' ];

	/**
	 * 一格的說明（純函式）；不認得回 null。
	 *
	 * @param string $name 名稱（網站上的 providers.cdn[2-3f9a2c].scope、preload_types.home 也可以）。
	 * @return array<string, mixed>|null
	 */
	public static function def( string $name ): ?array {
		return self::FIELDS[ self::key( $name ) ] ?? null;
	}

	/**
	 * 網站上的名稱 → 這張清單的名稱（純函式）。
	 *
	 * @param string $name 名稱。
	 */
	public static function key( string $name ): string {
		$name = (string) preg_replace( '/^providers\.cdn\[[^\[\]]*\]\./', self::LAYER, $name );
		return 1 === preg_match( '/^preload_types\.\w+$/', $name ) ? self::PRELOAD : $name;
	}

	/**
	 * 歸類（純函式）：w 可以改、r 只能看、x 不開放、空字串＝不認得。
	 *
	 * @param string $name 名稱。
	 */
	public static function classify( string $name ): string {
		if ( isset( self::CLOSED[ self::key( $name ) ] ) ) {
			return 'x';
		}
		$def = self::def( $name );
		return null === $def ? '' : ( isset( $def['why'] ) ? 'r' : 'w' );
	}

	/**
	 * 只改這一格時，已經存好的頁面快取會不會留著（純函式）。
	 *
	 * @param string $name 名稱。
	 */
	public static function keeps_pages( string $name ): bool {
		return true === ( self::def( $name )['keep'] ?? false );
	}

	/**
	 * 全部向 YS CACHE 要翻譯的句子（純函式）：英文原文 => 自己的中文。
	 *
	 * @return array<string, string>
	 */
	public static function terms(): array {
		$pairs = array_merge( array_values( self::TABS ), array_values( self::OWNERS ), array_values( self::KEY_LABELS ) );
		foreach ( self::FIELDS as $def ) {
			$pairs[] = [ $def['id'], $def['label'] ];
			$pairs   = array_merge( $pairs, array_values( $def['names'] ?? [] ) );
		}
		$out = [];
		foreach ( $pairs as [ $id, $own ] ) {
			if ( '' !== $id ) {
				$out[ $id ] = $own;
			}
		}
		return $out;
	}
}
