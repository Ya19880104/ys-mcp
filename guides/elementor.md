# YS MCP：Elementor 工具包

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
| `ys-mcp__elementor-element-set-content` | 改文字、連結、圖片、選項 | 寫 |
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
- 寫死的色碼、字型預設拒收（`literal_color_rejected`、`literal_font_rejected`）。需要新顏色或字型，請使用者到 Elementor「網站設定 → 全站顏色／全站字型」新增，再用 `kit-get` 拿 id。
- 用 `element-insert` 或 `page-write` 寫新元素時，顏色字型也要寫成 Kit 參照：在 `settings.__globals__` 放 `"title_color": "globals/colors?id=primary"`、`"typography_typography": "globals/typography?id=secondary"`。
- Elementor 4 的原子元件（`widgets-list` 的 `is_atomic: true`）樣式存在 styles／classes，這個工具包不改它的樣式。

## 什麼時候用哪個

- 改字、換連結或圖片：`element-set-content`，`settings` 只送要改的控制項（`widget-schema` content 分頁查得到的才收）。
- 改顏色、字型、間距：`element-set-style`。
- 加一個區塊：`element-insert`。
- 整頁重做才用 `page-write`（要核准）。新樹比原本少一半以上會被拒，確認使用者真的要大幅刪減後才加 `allow_shrink=true`。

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
| 「新的樹只有…少了一半以上」 | 整頁替換會刪掉一半以上的元素 | 跟使用者確認後才加 `allow_shrink=true` |
| 「已還原」 | 存檔後讀回不對，已自動還原 | 重新 `page-read` 確認，必要時請使用者在編輯器處理 |
| 「已送出核准單 #N」 | 刪除、整頁替換要核准 | 請使用者到後台「連線 AI 助理 → 我的核准單」核准（只有管理員能核准的帳號，由管理員在「YS 工具箱 → MCP 系統設定 → 核准佇列」核准），用完全相同的參數加 `_ys_approval_id` 再呼叫 |

## 不要做

- 改 Kit（全站顏色、字型、版寬）：這個工具包不提供，請使用者在 Elementor「網站設定」改。
- 寫自訂 CSS（`custom_css`）、自訂屬性、HTML 元件放 `<script>`／`<style>`。
- 跨頁搬元素：先在目標頁 `element-insert`，確認後再刪原頁的。
- 有翻譯外掛時，改原文會讓既有譯文對不上；改之前提醒使用者。
