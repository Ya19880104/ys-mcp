# YS MCP：核心工具包

核心工具包涵蓋 WordPress 本身的功能：文章與頁面（含自訂類型）、區塊、媒體、分類標籤、選單、留言、使用者、網站設定、外掛與主題、維護，以及受控的 REST 通道（另見指引 `rest`）。
工具名稱一律是 `ys-mcp__<工具>`。每個工具能不能用＝管理員有沒有授權這個代理 ∩ 綁定帳號有沒有對應權限。

## 文章與頁面

| 工具 | 用途 | 注意 |
|------|------|------|
| `posts-list` | 列出文章或頁面 | `post_type` 預設 post；頁面用 `page`。`status=any` 不含垃圾桶。只列綁定帳號能編輯的。 |
| `post-get` | 讀一篇完整內容 | `content` 是原始區塊 HTML（`<!-- wp:paragraph -->…`）。 |
| `post-create` | 建立 | 預設草稿。`categories`、`tags` 用 ID（先用 terms-list 找），只有文章類型有 `category`／`post_tag` 時能用；其他類型（例自訂類型的專屬分類法）請建立後用 `terms-assign`，送空陣列當作沒送。`content` 的區塊照 `block-insert` 檢查（見「內容格式」）。 |
| `post-update` | 修改 | **只送要改的欄位**；改前自動存修訂版。範本（`template`，可用的看 post-templates-list）、上層頁面（`parent`）、時間（`date`）也用這個改。已發佈、排程、私密的文章改狀態（例如改回草稿）一律要核准。有送 `content` 時跟資料庫逐塊比，只擋新增或改動的區塊（見「內容格式」）。 |
| `post-types-list` | 可用的內容類型 | 支援項目、分類法、可寫的 meta 與 schema。 |
| `post-templates-list` | 可用的頁面範本 | 含區塊主題的自訂範本。 |
| `post-duplicate` | 複製成草稿 | 內容、摘要、分類、meta、精選圖片、範本、上層頁面一起複製。 |
| `post-schedule` | 排程發佈 | `date` 用網站時區 `YYYY-MM-DD HH:MM:SS`，必須是未來；已發佈的不收。 |
| `post-trash` | 移到垃圾桶 | 預設要核准。 |
| `post-restore` | 從垃圾桶還原 | 預設回草稿；`status=previous` 回原本狀態。 |
| `post-delete` | 永久刪除 | 只收垃圾桶裡的；預設要核准。附加的媒體不會刪。 |
| `post-featured-image-set` | 設定或移除精選圖片 | `media_id=0`＝移除。 |
| `post-meta-get`／`post-meta-update` | 自訂欄位 | 只能寫「已註冊、show_in_rest」的 key，依 schema 驗證；沒註冊的只能讀（秘密遮蔽）。`null`＝刪除。 |
| `fields-schema`／`fields-get`／`fields-update` | 自訂欄位（欄位層） | 已註冊 meta、ACF、模組宣告、網站管理員開放的欄位一起讀寫，文章、分類項目、使用者、ACF 選項頁都可以；要帶 `fields-get` 的 hash。用法見指引 `fields`。 |
| `revisions-list`／`revision-compare`／`revision-restore` | 修訂版本 | compare 可用 `current` 和目前內容比；restore 前會先存目前內容。 |
| `preview-link-create`／`preview-link-revoke` | 免登入預覽網址 | 草稿、待審、排程才需要；1～168 小時（預設 48），每篇最多 5 條，搜尋引擎不收錄。 |
| `posts-import-preview`／`posts-import` | 批次匯入文章（取代 WP All Import） | 一次最多 20 列：分類路徑、主圖與內文圖片下載、自訂欄位、Rank Math 一起寫；用 import_key 比對，重送安全。先讀指引 `posts-import`。 |

文章工具不開放交易資料：WooCommerce 的訂單、退款、優惠券、商品、變體、訂閱，以及 YS CART 的資料類型。商品、訂單請用 woocommerce 或 yscart 工具包。

### 內容格式

- 內容是 HTML 加上區塊註解：`<!-- wp:paragraph --><p>文字</p><!-- /wp:paragraph -->`。
- **不安全的 HTML 一律拒收**（`ys_mcp_unsafe_html`，不管綁定帳號有沒有「不過濾 HTML」權限）：`on` 開頭的事件屬性（`onclick`、`onerror`…）、`<script>`、`<iframe>`、`<object>`、`<embed>`、`<base>`、`<noscript>`、`<meta http-equiv>`、送到外站的表單（`<form action>`、`formaction`）、`srcdoc`，以及任何屬性值是 `javascript:`、`vbscript:`、`data:text/html` 網址（寫成大小寫混雜、夾空白或實體編碼 `&#x6A;` 也一樣）。區塊註解裡的屬性 JSON 也查（含 `core/html`）。
  - 嵌入影片或外部內容用 `core/embed` 區塊（給網址就好），不要寫 `<iframe>`；按鈕、連結用一般的 `href` 網址，互動效果交給區塊或模組本身。
  - 錯誤訊息寫欄位、位置（`path`）、區塊名、標籤或屬性。照訊息拿掉那段再送，**不要**換一種寫法繞過去。
  - 內容裡原本就有、這次沒動到的不安全 HTML（例如管理員放的追蹤碼）只回警告「既有內容含不安全 HTML」、照樣寫入，不用處理；只有你新寫或改動的部分會被擋。改了那個元素的其他屬性、把舊值搬到別的屬性、在舊的 `<noscript>`／`<object>`／外站表單裡換內容，都算改動。
  - HTML 屬性值或字串裡的 JSON（例如 `data-wp-context`）、標題、選單、譯文、商品名稱與規格、訂單筆記、YS CART 的紀錄與設定也一樣檢查。
  - 管理員在設定頁打開「允許有 unfiltered_html 的帳號經 MCP 寫入原始 HTML」時，`post-create`、`post-update`、`block-insert`、`block-update` 才收，而且每次都要管理員核准（會開核准單，照核准單的流程重送）。使用者沒明確要求時不要寫。
- 綁定帳號沒有「不過濾 HTML」權限時，其他 WordPress 不允許的標籤也會被拿掉；區塊工具會在存檔後讀回比對，被拿掉就還原並回錯。
- `post-create`、`post-update` 的 `content` 有區塊註解時，跟 `block-insert` 一樣逐區塊檢查屬性：型別、模組區塊沒宣告的屬性、陣列子欄位、物件子鍵，有 GreenShift 區塊時加 GreenShift 的規則（`inlineCssStyles`、`style` 等拒收）。有一個不合規就整筆拒收、沒有寫入，訊息寫欄位、位置（`blocks-get` 的 `path`，例 `1`、`0.2`）、區塊名、哪個屬性與怎麼改；有警告時回應附 `warnings`。沒有區塊註解的純 HTML 照收。
- `post-update` 有送 `content` 才檢查，而且跟資料庫裡的內容逐塊比：完全沒變的區塊（名稱、屬性、自己的 HTML 都一樣）不合規只回警告、照樣寫入；新增或改動的區塊照規則擋。警告列出的舊區塊要清的話，用 `block-update` 修那個區塊（`attributes` 給 `null` 刪掉不認得的鍵）。只改標題、狀態等其他欄位時不要帶 `content`。
- 區塊註解要成對（`<!-- wp:名稱 -->…<!-- /wp:名稱 -->` 或 `<!-- wp:名稱 /-->`），沒關的會整筆拒收（`ys_mcp_markup_invalid`）。前面沒有開頭的結尾註解、超大的區塊註解、區塊註解裡的 `\x0B` 會讓 WordPress 從那裡起原樣輸出，拒收（`ys_mcp_unsafe_html`，`details` 的 `kind` 是 `blockparse`）。區塊外的一般文字照收。
- 同一套檢查也用在 `media-update`、`media-upload`、`media-sideload` 的 `description`、WooCommerce `product-update` 的 `description`／`short_description`、`rest-request` 寫入文章類路由的 `content`（附件是 `description`），以及 GreenShift 的 `page-create`、`page-write`、`block-update`。
- 不安全 HTML 的檢查範圍更大：文章的標題與摘要、媒體的標題與說明、選單項目、Navigation、留言回覆、分類項目的名稱與描述、`option-update`、`module-option-patch`、網站設定、文章 meta、`content-update`、Rank Math schema、`rest-request` 的所有寫入參數。
- **會讀資料的短代碼一律拒收**（`ys_mcp_data_shortcode`）：這些短代碼照參數讀任意文章的 meta、網站選項或使用者資料，或輸出任意範本，放進內容等於把那些資料印在頁面上。
  - 擋的有：`[jet_engine]`（也擋 `[jet-engine]` 寫法）、`[jet_engine_data]`、`[jet_engine_condition]`、ACF 的 `[acf]`、Elementor 的 `[elementor-element]`；Elementor Pro 的 `[elementor-template id="…"]` 只收已發布、沒有密碼的範本（或綁定帳號能編輯的）；`[elementor-tag]` 會解開裡面的設定再看。外掛可以用 filter `ys_mcp_data_shortcodes` 再加（只能加，不能拿掉內建的）。
  - 範圍跟不安全 HTML 一樣：文章、頁面、區塊屬性、GreenShift、Elementor 元件設定（例 text-editor、shortcode 元件）、WooCommerce 與 YS CART 的商品描述、選項、meta、JetEngine 選項頁與 CCT 的欄位、`rest-request` 的參數，以及第三方工具的輸入；Rank Math 的標題、描述、關鍵字、麵包屑標題、社群分享、全站設定的文字，posts-import／products-import 的 SKU、屬性名稱與選項、要新建的分類名稱、圖片替代文字與標題、`rank_math`，退款原因、優惠券代碼、新使用者姓名、選單名稱、Blocksy 設定的字串與網址、YS CART 的修改原因、訂單改狀態附帶的備註也一樣。網址：存檔前會清理的（選單自訂網址、navigation-link-add 的網址、商品匯入的 external_url、canonical）看清理後要存的值；照原字串存、輸出時才 `esc_url` 的（`core/navigation-link`、`core/navigation-submenu`、`core/social-link` 等區塊的 `url` 屬性，Elementor 連結，Blocksy 網址設定，區塊綁定讀的 meta）另外照輸出的樣子再看一次：`esc_url` 會刪掉 `"`、`<>`、`\`、`^`、反引號、`{}`、換行，刪 `%0d`、`%0a`，`;//` 換成 `://`，用這些字元拆開名稱或 `https://` 的也不收；`core/navigation-link` 輸出前可能整串 `rawurldecode`，解碼後的也看。帳號密碼段或主機有 `[`、`]`、`%5B`、`%5D` 的網址一律不收（例 `https://[…]@example.com/`、`https://%5B…%5D@example.com/`：`esc_url` 只把路徑之後的方括號換成 `%5B`、`%5D`，前面的原樣留著，放進頁面就會被當短代碼執行；IPv6 位址、路徑與查詢字串裡的 `%5B` 照收）。區塊註解裡的屬性 JSON、字串裡的 JSON 也查。
  - JetEngine 的 Gutenberg 區塊（`<!-- wp:jet-engine/dynamic-field … -->`、`jet-engine/listing-grid` 等所有 `jet-engine/` 開頭的區塊）也不收新的（同一個錯誤碼）：區塊屬性直接決定讀哪個欄位、哪個 listing 範本、哪個使用者，MCP 不檢查區塊屬性。要顯示動態資料請用 Elementor 工具（`elementor-dynamic` 指引的資料來源規則）或 JetEngine 工具。頁面上原本就有、屬性沒改的照收並警告。
  - 錯誤的 `details` 寫哪個短代碼、為什麼、在哪個位置。要顯示欄位值，請用各編輯器的動態欄位功能（例如 Elementor 的動態標籤、JetEngine 的 Dynamic Field 元件），不要寫短代碼。要顯示短代碼的字面，開頭的 `[` 寫成十六進位實體 `&#x5B;`（例：`&#x5B;jet_engine]`；只限文字，HTML 屬性的值會先解開實體再檢查，屬性裡寫實體一樣擋）。不要寫 Interactivity API 的 `data-wp-context` 屬性（核心區塊輸出時會自己加），新的不收。十進位 `&#91;` 與兩層括號 `[[jet_engine]]` 都不算跳脫，一樣擋：短代碼輸出裡的 `&#91;` 會被 WordPress 換回 `[`、`[[jet_engine]]` 會變成 `[jet_engine]`，Elementor 文字編輯器執行一次、頁面輸出又執行一次就生效。用 HTML 標籤、`%xx`、反斜線跳脫（例 `[jet<x></x>_engine]`、`\x5bjet_engine`）把名稱拆開也擋：檢查看的是存檔過濾、解析後的樣子。沒有閉合的開頭（例：標題寫「新品 [jet_engine」、「前綴 [acf」，或結尾只寫名稱開頭幾個字的「[jet_e」）、結尾單獨一個 `[`（例「價格 [」）、開頭就是名稱加屬性（例「jet_engine component=option …]」「acf field=…]」；`acf/testimonial`、「acf 教學」這種沒有 `=` 的不算）也擋，純文字的標題、摘要、meta、選項都一樣：JetEngine 會把巨集（例 `%title%`）換成這段文字、Elementor 動態標籤會把 before／欄位值／after 接起來，`[` 與名稱分兩段寫，接上就是完整的短代碼。這些開頭、結尾也看拿掉反斜線、拿掉標籤、實體換回之後的樣子（例「\jet_engine component=…]」）。整串只有名稱（例文章類型 `jet-engine`）照收；字串中間單獨的 `[`（例「價格 [ 元」）照收。
  - 原本就有、這次沒動到的照收，只回警告「既有內容含會讀資料的短代碼」；新寫或改動的才擋。
- Elementor 自己的資料（`_elementor_` 開頭的 meta，例 `_elementor_data`、`_elementor_page_settings`）不能用 `post-meta-update` 或 `rest-request` 的 `meta`／`meta_data` 直接寫（`ys_mcp_meta_builder_owned`）：直接寫會跳過 Elementor 工具的元件、資料來源與短代碼檢查。元素請用 elementor 工具，頁面設定請用 Elementor 官方的 update-page-settings，或請使用者在 Elementor 編輯器修改。
## 區塊（任何區塊，逐塊編輯）

改一個區塊不要整篇重寫：

1. `blocks-get`：讀區塊樹。每個區塊有 `path`（例 `0.2.1`＝最外層第 1 個的第 3 個子區塊的第 2 個子區塊）、名稱、attributes、自己的 HTML，還有整篇的 `content_hash`。
2. 改：`block-update`（`attributes` 合併或取代、`null` 刪掉某個屬性；`inner_html` 只給沒有子區塊的；或 `markup` 整塊換掉）、`block-insert`（`parent_path`＋`index`，或 `after_path`）、`block-move`、`block-duplicate`、`block-delete`（預設要核准）、`block-pattern-insert`。
   - `block-update` 的 `attrs_mode=merge`（預設）只檢查這次送來的鍵；沿用的舊鍵不合規只回警告、列出鍵名。要清掉：`attrs_mode=replace` 整份換掉，或把那個鍵設成 `null`（例 `{"lead": null}`）；物件裡的子鍵用點路徑（例 `{"x.category": null}`，只收 `null`）。`merge` 時不要送 `{"x": {"category": null}}` 這種物件裡的 `null`（會被拒收，請改點路徑）。
   - 送來的值裡跟區塊原本一樣的部分（整個值、物件裡沒改的子鍵、陣列裡沒改的項目或欄位）不合規也只回警告，警告列出殘留的鍵（例 `x.core`、`items.0.price`）；新加或改了值的子鍵照樣拒收。所以讀回整個物件、只改其中一個子鍵再送回去可以；殘留的鍵要清掉就照警告用點路徑設成 `null`。陣列項目請保留 `uid`（沒有 `uid` 時照位置比，同一次又改內容又換位置可能被擋）。
   - `block-move` 的 `parent_path`、`index`、`after_path` 都以**移動前**的區塊樹為準（例：最外層有 0、1、2 三個區塊，把 0 移到最後要給 `index: 3`，不是 2）。回應的 `path` 是原本的位置，`new_path` 是移動後的位置，接著改它請用 `new_path`。
3. 每次寫入都要帶 `expected_hash`（剛讀到的 `content_hash`）；別人在中間改過就會被拒絕，重讀再改。成功會回新的 `content_hash`，連續修改用新的值。

- 屬性先查 `block-types-list name=<區塊>` 的 schema；型別不對會拒收。schema 標 `source` 的屬性取自 HTML，寫在註解裡不會生效，要改 HTML。
- 插圖片：先用 `media-upload` 或 `media-sideload` 拿到媒體 ID 與網址，再插 `<!-- wp:image {"id":ID,"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="網址" alt="…" class="wp-image-ID"/></figure><!-- /wp:image -->`。
- GreenShift 區塊（`greenshift-blocks/*`）要守 greenshift 工具包的規則（不寫 inline style、script、事件屬性），複雜的改動請用 greenshift 工具。
  GreenShift 啟用時，它的屬性（`id`、`localId`、`tag`、`type`…大多在編輯器端定義）交給 GreenShift 的規則檢查，不會再出現「沒有宣告屬性」的警告；
  伺服器端有宣告的屬性照樣核型別。
- 自建模組區塊的陣列屬性（`items` 這類）只能用模組宣告的欄位，物件屬性（例 `x`）只能用模組宣告的子鍵（`block_docs` 寫成 `x.count`），多出來的拒收（「這個欄位區塊不認得，不會生效」，見 guide modules）。
- 有 parent／ancestor 限制的區塊（例：`core/column` 只能放在 `core/columns` 裡）放錯位置會被拒收。

## 媒體

| 工具 | 用途 | 注意 |
|------|------|------|
| `media-list`／`media-get` | 列、讀 | get 會列出被哪些文章當精選圖片。 |
| `media-upload` | 上傳 base64 | `filename`（含副檔名）＋`data`。MCP 請求上限約 1 MB，大檔用 sideload。 |
| `media-sideload` | 從公開網址下載 | 只收 http／https；內部網路位址一律拒絕；實際連線位址和檢查時不同（DNS rebinding）會拒收。回 `ys_mcp_fetch_unverified` 時（伺服器不是 cURL 或走代理，看不到實際連到的位址），改用 `media-upload`。 |
| `media-update` | 改 alt、標題、說明、描述 | 只改送來的欄位。 |
| `media-delete` | 永久刪除檔案與所有尺寸 | 預設要核准；預覽列出用到它的文章。 |
| `spreadsheet-read` | 看 `.xlsx` 或 CSV 的內容 | 給 `attachment_id` 或 `url`。回工作表清單（`rows` 是 null 表示沒有數，不是空的）、欄名、一段一段的列、總列數、`file_hash`。見下面。 |

只收網站允許的檔案類型，依檔案內容判斷；網頁、程式類（html、js、php…）一律不收；SVG 要管理員在設定頁打開才收，收了會淨化。

### 看試算表（`spreadsheet-read`）

- 使用者給 Excel 或 CSV 檔時，先用它看欄名與前幾列，再決定要匯入到哪裡、欄位怎麼對。只讀，不會改檔案。
- `.xlsx` 有好幾張工作表時用 `sheet` 指定；沒給就用第一張看得到的，並在 `notes` 說用了哪一張。舊的 `.xls`、`.ods`、`.numbers` 與有密碼的檔案不能讀，訊息會說怎麼另存。
- 欄名在第幾列會自動找（標題、更新日期這種只有一兩格的列會跳過），找錯時用 `header_row` 指定 Excel 左邊的列號。CSV 沒給就是第 1 列。
- 一次最多 200 列（`limit`，預設 50）。`has_more` 是 true 時，把 `next_row` 放進 `from_row` 接著讀。空白的格子不列出來。
- 值跟使用者自己打的一樣：價格不含幣別與千分位、日期是 `YYYY-MM-DD`（有時間時 `YYYY-MM-DD HH:MM`）、百分比是 `15%`、格式設成補 0 的編號有補 0。存的比畫面上長時給存的值。
- **`notes` 要告訴使用者**：錯誤值、公式沒有存結果的格子是空白；檔案裡的圖片讀不到；條碼超過 15 位時 Excel 已經把後面變成 0；隱藏的列也讀進來了；合併儲存格只有第一格有內容。
- 遮蔽：前 50 列裡有一格是個資的名稱（姓名、電話、地址、Email…）時，那一欄從那裡以下都遮，`header_row` 指錯列也一樣；其他地方整格是 Email 或手機號碼的那一格也遮。欄名在 `masked`，需要看時加 `include_pii: true`（要網站管理員帳號）。
- 名稱是密碼、金鑰的欄，以及同一列右邊那一格（「名稱｜值」直排的表）也遮，加 `include_pii` 也不顯示。名稱很特別、或寫在一段文字裡的判斷不出來，**看到像密碼的內容不要複述**。
- 商品那一列（貨號有內容，或售價、庫存是數字）的分類、品名、規格、品牌叫「手機」「密碼」不會被當成名稱；「密碼」右邊那一格看得出是貨號、價格或規格才顯示。沒有貨號、售價、庫存欄的表看不出是不是商品，還是會遮，需要時用 `include_pii: true` 看；匯入不受影響。
- 一格最多 50,000 字；檔案太大或太複雜（20 秒內讀不完）會請使用者分成幾份。

## 分類與標籤

- `terms-list`：`taxonomy` 預設 `category`，標籤用 `post_tag`。自訂分類法只要有開放 REST（`show_in_rest`）或公開，就算掛在不公開的類型上也讀得到（只能讀，用來查 ID）；給不開放的分類法時，錯誤訊息會列出可用的分類法。
- `terms-assign`：`mode=replace|append|remove`；標籤這類非階層分類可以直接給名稱（沒有就建立）。
- `term-create`／`term-update`／`term-delete`（預設要核准；預設分類不能刪）。商品分類只能讀。寫入只收掛在開放類型上、後台看得到的分類法（比 `terms-list` 嚴）。

## 小工具（改全站外觀）

- `widgets-list`（讀取）：每個小工具區（含停用區 `wp_inactive_widgets`）裡的小工具，依顯示順序。區塊小工具（`block-編號`）附完整的區塊內容；回 `revision`。`sidebar` 只看一個區，`widget_ids` 只讀指定的小工具。
- `widgets-changeset-draft`（寫入）：用 WordPress 自訂器草稿改小工具（前台不變）。`ops` 依序執行 `add`、`update`、`move`、`delete`；`based_on_revision` 帶 `widgets-list` 的 `revision`。回傳預覽網址與逐鍵差異。
- 區塊內容跑跟 `block-update` 一樣的檢查，而且更嚴：只收區塊標記、區塊外不能有文字；新增或改動的區塊不能用沒註冊的區塊、沒宣告的屬性、行內樣式。
- 發布：有 Blocksy 的站用 `blocksy-changeset-publish`（依授權設定，預設自動；發布前存快照、可以用 `blocksy-restore` 還原；發布前先請使用者看過預覽）；這時自訂器裡不能發布或存 YS MCP 的草稿，打開 `preview_url` 只能看。沒有 Blocksy 的站沒有發布工具，請使用者打開 `preview_url`（外觀 → 自訂）確認後按「發布」。
- 草稿從建立起放超過 7 天會被每日清理自動丟棄。「外觀 → 自訂」沒帶草稿網址時不會自動載入 YS MCP 的草稿。
- `rest-request` 不能寫 `/wp/v2/widgets`、`/wp/v2/sidebars`（讀可以）。
- 要 `edit_theme_options`；授權頁分在「改全站外觀」組，預設不授權。有 Blocksy 的站，完整流程與範例見 `guide-get`（`blocksy`）。

## 選單

- 傳統選單：`menus-list`、`menu-get`、`menu-create`、`menu-item-add`（`type=custom|post_type|taxonomy`）、`menu-item-update`（只改送來的欄位）、`menu-items-reorder`、`menu-item-delete`、`menu-location-set`、`menu-delete`。
- 區塊主題的導覽（Navigation）：`navigations-list`、`navigation-get`、`navigation-create`、`navigation-update`（整份 markup，帶 `expected_hash`）、`navigation-link-add`。
- 主題用的是哪一種：`menus-list` 會列出主題的選單位置；區塊主題（themes-list 的 `block_theme`）通常用 Navigation。

## 留言

`comments-list`、`comment-get`（email 預設遮蔽）、`comment-moderate`（approve／unapprove／spam／unspam／trash／untrash）、`comment-reply`（以綁定帳號公開回覆）、`comment-delete`（只收垃圾留言或垃圾桶裡的，預設要核准）。

## 使用者

- `users-list`、`user-get`：email 預設遮蔽，非必要不要用 `show_pii`。
- `user-create`、`user-role-update`、`user-password-reset-send`：**永遠要管理員核准**。只能指派能力不超過綁定帳號、而且沒有網站管理能力的角色（subscriber、contributor、author、editor 這類）；不能改自己、超級管理員或有網站管理能力的帳號。不會回傳密碼。沒有刪除使用者的工具。

## 網站設定

- `site-settings-get`：一次讀標題、標語、時區、日期格式、首頁設定、每頁篇數、搜尋引擎可見度、固定網址結構。
- 有型別的修改工具（直接執行、不用核准）：`site-identity-update`、`site-timezone-update`（`Asia/Taipei` 或 `UTC+8`）、`site-date-format-update`、`site-front-page-update`、`site-reading-update`、`permalinks-flush`。
- `site-search-visibility-update`：叫搜尋引擎不要索引整站，預設要核准。
- 其他 option：`option-get`／`option-update`（永遠要核准；網站網址、管理員信箱、註冊與角色、外掛主題啟用、排程、密鑰、YS 系列外掛設定等都不能改）。

## 外掛與主題

- `plugins-list`、`themes-list`、`updates-check`（向 WordPress.org 檢查新版）。
- `plugin-activate`、`plugin-deactivate`、`plugin-update`、`theme-activate`、`theme-update`：**永遠要管理員核准**。只處理已安裝的；不能安裝、刪除，也不能停用或更新 YS MCP 本身。

## 維護

- 寫入類工具會自動清頁面快取（回錯誤、但途中已經改到東西時也會清，稽核訊息看得到）：只改到文章時只清那幾頁，加上會列出那篇文章的頁面（首頁、所屬分類與標籤的彙整頁、文章類型彙整頁、feed；改網址、移到垃圾桶前的舊網址也算；多語網站含各語言的網址）；改了每一頁都會用到的設定、選單、分類、主題或版面，或一次改超過 20 篇、網址超過 100 個時清整站。改文章、傳圖片時別的外掛順帶寫的設定不算。用 `rest-request` 寫外掛自己的資料時看不到改了哪些頁，寫完用 `cache-purge` 清那一頁。稽核訊息會寫清了哪些快取；清整站時寫出原因（是哪個設定的名稱、選單還是分類項目）。網站把 YS CACHE 的「自動清除」關掉時，寫入後不替它清（稽核訊息寫「沒有清快取」）；要讓訪客馬上看到新內容，用 `cache-purge` 清。
- `cache-purge`：只清頁面快取。`scope=page` 加 `url`（本站網址，不能有 `?`、`#`）或 `post_id`（已公開的），只清那一頁；`scope=site` 清整站。整站清除會讓所有頁面重新生成，訪客接下來開頁面會比較慢，只在單頁清不掉或改了全站共用的東西時用。使用者說「某一頁改了看不到」先用單頁。回傳的 `results` 每一層一列（`layer`、`status`：ok／skipped／error、`message`）；有 `hint` 時照著做（例如某一層只能整站清除）。
- `cache-flush`：物件快取加整站的頁面快取一起清。使用者說「改了看不到」、單頁清除也沒用時再用。
- `transients-clear`：`scope=expired`（預設）或 `all`（鎖、限流、權杖、金流相關的會跳過）。
- `cron-events-list`、`cron-event-run`（永遠要核准；金流、訂單、訂閱、YS CART、背景佇列的事件不准跑）。
- `debug-log-tail`：讀除錯記錄尾段（秘密、email、伺服器路徑已遮蔽），排查錯誤用。

## 站方說明（SKILLS）

- 站方、外掛或主題作者寫給你的說明檔。連線時 instructions 列出的整站通用說明，動手前先用 `skill-get`（`name`）讀全文。
- `skills-list`：用 `block`、`post_type`、`pack`、`layer` 找相關的說明；組某個區塊、改某類內容前先查一次。
- 工具回應裡的 `related_skills` 是和這次區塊或工具包相關的說明名稱，沒讀過就先讀。
- 同名時站台 ＞ 模組 ＞ 共用；`shadowed: true` 的是被蓋掉的版本，照採用中的版本做。說明和使用者的要求衝突時，先問使用者。
