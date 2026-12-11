# YS MCP：Elementor 工具包

## 先決定用哪一組工具

網站裝了 Elementor 4.4 以上並打開它的 MCP 時，工具清單會有兩組：

- **V3 頁面**（舊式 Section／Column，或 container 加一般元件）：用本指引的 `ys-mcp__elementor-*`。
- **V4 頁面**（原子元件，元素類型 `e-` 開頭，例：`e-heading`、`e-flexbox`）：用 Elementor 官方的 `elementor__*`（見下面「Elementor 官方工具」）。
- **同一頁不要混用兩組工具。** 先用 `ys-mcp__elementor-page-read`（或官方的 `elementor__get-page-structure`）看元素類型再決定。
## 開工順序

1. `ys-mcp__elementor-kit-get`：看這站有哪些全站顏色與字型（Kit）。
2. `ys-mcp__elementor-page-read`：讀頁面元素樹摘要，記下 `lock.expected_hash` 與 `lock.expected_modified`。
3. 需要細節時：`ys-mcp__elementor-element-get`（單一元素完整設定）、`ys-mcp__elementor-widget-schema`（元件有哪些控制項）、`ys-mcp__elementor-widgets-list`（有哪些元件）。
4. 寫入：每個寫入工具都要帶 `post_id`、`expected_hash`、`expected_modified`。寫入成功會回新的 `hash` 與 `modified_gmt`，**下一次寫入要帶新的值**。

`page-read` 回 `is_elementor:false` 表示這頁不是用 Elementor 編輯的：不要擅自轉換，請使用者決定。

## 工具一覽

| 工具 | 用途 | 風險 |
|------|------|------|
| `ys-mcp__elementor-page-read` | 元素樹摘要與鎖值 | 讀 |
| `ys-mcp__elementor-element-get` | 單一元素完整設定 | 讀 |
| `ys-mcp__elementor-widgets-list` | 可用元件與版面元素 | 讀 |
| `ys-mcp__elementor-widget-schema` | 元件的控制項 | 讀 |
| `ys-mcp__elementor-kit-get` | 全站顏色與字型 | 讀 |
| `ys-mcp__elementor-dynamic-tags-list` | 可以綁的動態標籤、標籤設定與可選欄位 | 讀 |
| `ys-mcp__elementor-element-set-content` | 改文字、連結、圖片、選項；綁或移除動態標籤 | 寫 |
| `ys-mcp__elementor-element-set-style` | 改顏色、字型（只能用 Kit）、間距 | 寫 |
| `ys-mcp__elementor-element-insert` | 插入新元素 | 寫 |
| `ys-mcp__elementor-element-move` | 同一頁內移動元素 | 寫 |
| `ys-mcp__elementor-element-duplicate` | 複製元素 | 寫 |
| `ys-mcp__elementor-element-delete` | 刪除元素 | 要核准 |
| `ys-mcp__elementor-page-write` | 整頁替換 | 要核准 |

每次寫入前會自動保留一份修訂版本（回傳 `revision_before`），使用者可以在後台這頁的「修訂版本」還原。

## 樣式原則

- **顏色、字型一律用 Kit 的 id**，不要寫死色碼或字型名稱。這樣使用者改全站色時，頁面會跟著變。
- `element-set-style`：
  - `colors`：`{ "title_color": "primary" }`。顏色控制項名稱因元件而異（`title_color`、`text_color`、`button_text_color`…），用 `widget-schema` 加 `tab=style` 查，`kit_global` 為 true 的才能用 Kit 色。
  - `typography`：`{ "typography": "secondary" }`。鍵是字型群組前綴（`widget-schema` 裡群組名稱去掉 `_typography`）。套用 Kit 字型時會一併拿掉這個群組原本寫死的字型設定。
  - `spacing`：`{ "_padding": { "unit": "px", "top": "20", "right": "20", "bottom": "20", "left": "20", "isLinked": true } }`。單位只能是 px、em、rem、%、vw、vh。
  - `device`：`tablet`、`mobile` 會改對應裝置的控制項（自動加 `_tablet`、`_mobile`）；Kit 字型不分裝置。
- 寫死的色碼、字型預設拒收（`literal_color_rejected`、`literal_font_rejected`）。需要新顏色或字型，請使用者到 Elementor「網站設定 → 全站顏色／全站字型」新增，再用 `kit-get` 拿 id。管理員允許寫死色碼時（`allow_literal`），也只收 `#hex`、`rgb()`、`rgba()`、`hsl()`、`hsla()` 的數值寫法。
- 用 `element-insert` 或 `page-write` 寫新元素時，顏色字型也要寫成 Kit 參照：在 `settings.__globals__` 放 `"title_color": "globals/colors?id=primary"`、`"typography_typography": "globals/typography?id=secondary"`。
- Elementor 4 的原子元件（`widgets-list` 的 `is_atomic: true`）樣式存在 styles／classes，這個工具包不改它的樣式。

## 什麼時候用哪個

- 改字、換連結或圖片：`element-set-content`，`settings` 只送要改的控制項（`widget-schema` content 分頁查得到的才收）。
- 改顏色、字型、間距：`element-set-style`。
- 加一個區塊：`element-insert`。
- 整頁重做才用 `page-write`（要核准）。新樹比原本少一半以上會被拒，確認使用者真的要大幅刪減後才加 `allow_shrink=true`。
- 文字、連結、圖片要跟著文章欄位、ACF 或 JetEngine 欄位變：用動態標籤，詳見指引 `elementor-dynamic`（`element-set-content` 的 `dynamic` 參數；不要自己寫 `__dynamic__`）。

## 元素結構

- 一個元素：`{ "elType": "widget", "widgetType": "heading", "settings": { … }, "elements": [] }`。
- 版面元素：`container`（新式）可以放元件或 container；舊式是 `section > column > 元件`。**同一頁不要混用**，照頁面既有結構。
- 元件不能放在頂層，要放進 container（或 column）。
- `element-insert` 的 id 一律由伺服器重新產生；`page-write` 沿用原有 id 可保留元素，沒給的由伺服器補。
- 巢狀最多 64 層；`element-insert`、`element-duplicate` 一次最多 200 個元素。

## 圖片與連結

- 圖片控制項要給媒體庫附件 `{ "id": 附件ID }`，網址由伺服器補。先用 core 的 `media-list` 找附件；不收外部網址。
- 連結只收 `http(s)`、`mailto:`、`tel:`、站內路徑、`#錨點`，格式 `{ "url": "…", "is_external": false, "nofollow": false }`。

## 常見回覆與處理

錯誤回覆是一段說明文字（說原因與下一步）；元素檢查沒過時，每一行開頭的 `[代碼]` 指出哪個元素、哪個問題。常見的：

| 回覆說 | 意思 | 怎麼做 |
|--------|------|--------|
| 「這頁在你讀取之後被改過了」 | hash 或修改時間不同 | 重新 `page-read`，在最新版本上改 |
| 「正在編輯器開著這頁」／「有還沒存的變更」 | 有人在 Elementor 編輯器編輯 | 請使用者先存檔或離開編輯器，再重新 `page-read` |
| 「這頁不是用 Elementor 編輯的」 | 不是 Elementor 頁面 | 不要轉換，請使用者決定 |
| 「不收寫死的色碼」、`[literal_color_rejected]`、`[literal_font_rejected]` | 寫死了色碼或字型 | 改用 Kit id；沒有合適的請使用者到「網站設定」新增 |
| 「Kit 沒有顏色／字型…」 | id 不存在 | 用 `kit-get` 回傳的 id |
| 「不是這個元素…的控制項」 | 不能改這個控制項 | 用 `widget-schema` 查（內容用 content 分頁、樣式用 style） |
| `[widget_at_root]`、`[bad_parent]` | 元素放錯位置 | 照「元素結構」調整上層 |
| `[unsafe_html]`、`[forbidden_setting]` | 有 script、style、事件屬性，或自訂 CSS、自訂屬性 | 拿掉；這些不開放 |
| `[masked_value]` | 把讀到的遮蔽字串寫回 | 不要送那個欄位（沒送就不會改） |
| `[ys_mcp_data_shortcode]` | 設定裡有會讀資料的短代碼（`[jet_engine]`、`[acf]`…）；頁面上原本就有的，搬到別的元素或設定也算新的 | 拿掉；要顯示欄位用動態標籤。原本就有的留在原元素、原設定照收（`element-duplicate` 整個複製照收並警告） |
| `[dynamic_tag_rejected]` | 直接寫了新的 `__dynamic__` 字串 | 改用 `dynamic`（`element-set-content` 參數，或 insert／page-write 元素物件上的 `dynamic` 鍵）；原本就有的 `__dynamic__` 原樣帶回會保留 |
| `dynamic_*` 開頭的錯誤 | 動態標籤沒過檢查（標籤不開放、控制項不支援、欄位不存在…） | 看指引 `elementor-dynamic` 的錯誤表 |
| `datasource_*` 開頭的錯誤 | JetEngine Dynamic Field／Image／Link、Listing Grid 這類自己取資料的元件，資料來源設定沒過檢查（來源、callback、巨集、查詢不開放，欄位不存在…） | 看指引 `elementor-dynamic` 的「會自己取資料的元件」；原本就有的設定原樣帶回會保留 |
| 「新的樹只有…少了一半以上」 | 整頁替換會刪掉一半以上的元素 | 跟使用者確認後才加 `allow_shrink=true` |
| 「已還原」 | 存檔後讀回不對，已自動還原 | 重新 `page-read` 確認，必要時請使用者在編輯器處理 |
| 「這頁有比正式版新的待發布內容」 | 有官方工具或編輯器留下、還沒發布的改動，現在改正式版會被之後的發布蓋掉 | 要保留就用 `elementor__publish-document` 發布（要核准），不要的話請使用者在 Elementor 編輯器捨棄未發布的變更；處理完再 `page-read` |
| 「這份待發布內容是 某某（使用者 #N）留下的」 | 別人留下的待發布內容：`publish-document` 只發布綁定帳號自己的，綁定帳號也捨棄不了 | 請使用者聯絡那個人，請他到 Elementor 編輯器打開這頁發布或捨棄；處理完再 `page-read` |
| 「已送出核准單 #N」 | 刪除、整頁替換要核准 | 請使用者到後台「連線 AI 助理 → 我的核准單」核准（只有管理員能核准的帳號，由管理員在「YS 工具箱 → MCP 系統設定 → 核准佇列」核准），用完全相同的參數加 `_ys_approval_id` 再呼叫 |

## Elementor 官方工具（V4 頁面）

Elementor 4.4 起打開它的 MCP 時，官方能力會以 `elementor__<名稱>` 出現在工具清單（授權頁的「Elementor 官方能力」群組；跟「YS MCP：Elementor」分開）。經 YS MCP 呼叫時照樣有逐工具授權、核准與稽核。

- **先讀資源**：`elementor__list-resources` 列出資源，再用 `elementor__read-resource` 帶 `uri` 讀。開工前建議讀這 7 份：`elementor://global-classes`（全域類別）、`elementor://global-variables`（全域變數）、`elementor://interactions/schema`、`elementor://dynamic-tags`、`elementor://variables/tools/manage-global-variable-guide`、`elementor://style/best-practices`、`elementor://wordpress/best-practices`。這些是唯讀的，不用核准。
- **讀結構**：`elementor__get-page-structure`（`post_id`）、`elementor__list-widget-schemas`、`elementor__get-widget-schemas`。
- **改頁面**：`elementor__build-composition`（加一段結構）、`elementor__manage-elements`（update／move／duplicate／delete）。
- **已發布的頁面改完要發布**：官方工具改已發布（或私密）的頁面時，改動先存成待發布內容，前台還是舊的；要用 `elementor__publish-document` 發布。發布一律要網站管理員在「YS 工具箱 → MCP 系統設定 → 核准佇列」核准（「我的核准單」不能核准）。待發布內容還在的時候，YS 的 `ys-mcp__elementor-*` 寫入工具會拒絕這一頁。
- **預覽**：`elementor__create-preview-link` 產生的連結不用登入就能看、5 分鐘後失效；給使用者看完就好，不要貼到公開的地方。這個工具一律要網站管理員核准。

要核准的情況（經 YS MCP 呼叫時）：

| 情況 | 處理 |
|------|------|
| `manage-elements` 的 operations 有 `delete` | 破壞性，一定要核准，而且只有網站管理員能在核准佇列核准（「我的核准單」不能核准） |
| `build-composition` 用 `mode: replace_children` | 破壞性（會先刪掉 parent_id 底下原有的元素），只有網站管理員能在核准佇列核准 |
| 寫入工具（例 `update-page-settings`、`manage-elements`、`build-composition`、`manage-revisions`、`manage-component`）指到的文章是全站區塊（範本庫的頁首、頁尾、單篇與彙整範本、彈出視窗、Kit，元件、浮動按鈕；修訂版看它的原文） | 破壞性，只有網站管理員能在核准佇列核准 |
| `publish-document`、`manage-revisions`、`manage-classes`、`manage-global-variable`、`manage-default-styles`、`manage-component`、`manage-experiments`、`clear-cache`、`upload-media`、`request-media-upload`、`enable-agent-ready`、`create-preview-link`、`get-system-info`、`reorder-classes`、`manage-site-parts`、`manage-form-submissions` | 一律要核准，而且只有網站管理員能在核准佇列核准。`manage-site-parts`（改頁首頁尾等全站區塊）、`manage-form-submissions`（會把表單資料移到垃圾桶、覆寫欄位值）Elementor 標唯讀，YS MCP 照說明當破壞性 |
| 一般的 `manage-elements` update／move／duplicate、`build-composition` 用 `append` | 照授權設定（設自動就直接執行） |

- 文章 ID 這類參數（`post_id`、`component_id`、`revision_id`、`operations[].post_id`…）一律用正整數（例 `12` 或 `"12"`）。`"12.0"`、`" 12"`、`"+12"`、`1.2e1`、`0`、負數都回 `invalid_input`，不會開核准單：Elementor 會把它們轉成別的數字，YS MCP 判斷不了要改的是哪一篇。
- 帶 `post_id` 的寫入：綁定的帳號不能編輯那一篇（或文章不存在）時直接拒絕，不會開核准單。
- `publish-document` 回 `elementor_stale_autosave`：綁定帳號的待發布內容比正式版舊（正式版之後又被改過），發布會把較新的改動蓋掉，所以沒有執行、也沒有開核准單（核准後重送也會再檢查）。請使用者到 Elementor 編輯器打開這頁，確認要留哪個版本後自己發布或捨棄；不要重送。
- 回「只有網站管理員能核准」時，請使用者請網站管理員到「YS 工具箱 → MCP 系統設定 → 核准佇列」核准；「我的核准單」不能核准這種單。
- 工具回 `status: error`（整批都沒套用）時，YS MCP 回錯誤，不要當成已經成功；`partial_error` 是部分成功，照回傳的 results 看哪些沒套用。
- 網站開了 YS MCP 的「單一入口模式」時，Elementor 的 `/elementor/mcp`、`mcp-proxy`、`mcp-media-upload` 端點與 `/wp-abilities/…/run` 都停用，只能經 YS MCP 用這些工具；`request-media-upload` 給的上傳網址也就不能用，圖片改用 `upload-media` 帶 `source_url`，或 YS MCP 的媒體工具。

## 不要做

- 改 Kit（全站顏色、字型、版寬）：這個工具包不提供，請使用者在 Elementor「網站設定」改。
- 寫自訂 CSS（`custom_css`）、自訂屬性、HTML 元件放 `<script>`／`<style>`。
- 跨頁搬元素：先在目標頁 `element-insert`，確認後再刪原頁的。
- 有翻譯外掛時，改原文會讓既有譯文對不上；改之前提醒使用者。
