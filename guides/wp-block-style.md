---
name: wp-block-style
description: 區塊樣式用主題的設計變數（preset）：顏色、字級、字型、間距、陰影的寫法，設計意圖對照區塊屬性，常見錯誤（寫死色碼、inline style、沒關好的區塊、外站佔位圖）與無障礙檢查。
applies_to:
  blocks: [core/*]
---
# 區塊樣式：用主題的設計變數

> 這份是 YS MCP 內附的共用層 skill（`wp-block-style`）。站方可以在 `wp-content/ys-mcp-skills/` 放同名檔覆蓋（例如寫上這個網站自己的配色規則）。
> 來源：WordPress/agent-skills（github.com/WordPress/agent-skills），commit `32ea909f7d01`，GPL-2.0-or-later，Copyright (C) 2026 WordPress Contributors。節錄翻譯自 `skills/wp-patterns/references/design-with-tokens.md`、`skills/wp-patterns/references/anti-patterns.md`，「slug 會被插入連字號」一節出自 `skills/wp-block-themes/references/theme-json.md`。
> YS MCP 的修改：拿掉給主題開發者的程式碼、翻譯字串與跳脫的部分（YS MCP 寫的是資料庫裡的內容，不是主題檔案）；按鈕文字範例改成純文字；佔位圖改成用媒體庫；加上 YS MCP 的工具與這個網站的查法。JSON 範例照原文。

## 原則

所有視覺設計只用三種方式表達：

1. **preset slug**：用名稱引用主題 theme.json 定義的值（優先）。
2. **style 屬性**：區塊 JSON 裡的自訂值（沒有合適的 preset 時才用）。
3. **區塊巢狀**：用容器區塊（`core/group`、`core/columns`）排版與組合。

不用 inline `<style>`、不用不是區塊產生的自訂 CSS class、不在區塊外面放任意 HTML。YS MCP 本來就不收 `<style>`、`<script>`。

GreenShift、Elementor、Blocksy 這類頁面建構器或主題有自己的樣式做法，用它們的區塊時照各自的指引（`greenshift`、`elementor`、`blocksy`）。

## 先查這個網站有哪些 preset

- slug 由主題決定。下面表格是 WordPress 6.7 起預設主題常見的 slug，**不一定存在於這個網站**；slug 寫錯不會報錯，只是沒有效果。
- 查法：
  - `blocks-get` 看現有頁面用了哪些 `backgroundColor`、`textColor`、`fontSize`、間距值，跟著用。
  - 有授權時用 `rest-request` 讀 `GET /wp/v2/global-styles/themes/<主題代稱>`，看 `settings.color.palette`、`settings.typography.fontSizes`、`settings.typography.fontFamilies`、`settings.spacing.spacingSizes`。
  - Blocksy 主題的調色盤 slug 是 `palette-color-1` 到 `palette-color-8`（有 greenshift 工具包時可用 `palette-get` 看色碼）。

## preset 對照

### 顏色（WordPress 6.7 起預設主題常見的 slug）

| slug | 常見用途 | 設計角色 |
|---|---|---|
| `base` | 背景 | 頁面、區段背景 |
| `contrast` | 在 base 上的文字 | 主要文字、深色區段 |
| `primary` | 品牌強調色 | 行動按鈕、連結、重點 |
| `secondary` | 輔助強調色 | 標籤、次要按鈕 |
| `tertiary` | 淡背景 | 卡片、交錯的區段 |

寫法：

```json
{"backgroundColor":"tertiary","textColor":"contrast"}
```

### 字級

| slug | CSS 變數 | 常見用途 |
|---|---|---|
| `small` | `--wp--preset--font-size--small` | 圖說、附註 |
| `medium` | `--wp--preset--font-size--medium` | 內文強調 |
| `large` | `--wp--preset--font-size--large` | 副標、導言 |
| `x-large` | `--wp--preset--font-size--x-large` | 區段標題 |
| `xx-large` | `--wp--preset--font-size--xx-large` | 主視覺大標 |

寫法：在 heading、paragraph 區塊加 `{"fontSize":"xx-large"}`。真的需要流動字級時才寫在 style 屬性：

```json
{"style":{"typography":{"fontSize":"clamp(2rem, 4vw, 4.5rem)"}}}
```

### 字型

常見 slug：`"fontFamily":"heading"`（標題字型）、`"fontFamily":"body"`（內文字型）、`"fontFamily":"system-sans-serif"`、`"fontFamily":"monospace"`。

### 間距

預設間距 preset 用數字 slug `20` 到 `80`：

| slug | CSS 變數 | 大小 |
|---|---|---|
| `20` | `--wp--preset--spacing--20` | 很小 |
| `30` | `--wp--preset--spacing--30` | 小 |
| `40` | `--wp--preset--spacing--40` | 中（預設） |
| `50` | `--wp--preset--spacing--50` | 大 |
| `60` | `--wp--preset--spacing--60` | 很大 |
| `70` | `--wp--preset--spacing--70` | 2 倍大 |
| `80` | `--wp--preset--spacing--80` | 3 倍大 |

在 style 屬性裡引用 preset 寫 `"var:preset|spacing|50"`（不是 CSS 的 `var()`）。

### 屬性與 class 的對應

用 preset slug（不是 style 屬性）時，區塊會帶上這些 class，HTML 要一致：

- `"backgroundColor":"primary"` → `has-primary-background-color has-background`
- `"textColor":"contrast"` → `has-contrast-color has-text-color`
- `"fontSize":"large"` → `has-large-font-size`
- `"fontFamily":"heading"` → `has-heading-font-family`

## slug 會被插入連字號

WordPress 產生 CSS 變數前，會在 slug 的數字與字母交界、大小寫交界插入連字號：slug `3xl` 的變數是 `--wp--preset--font-size--3-xl`，`cardShadow` 是 `--wp--custom--card-shadow`。手寫 `var(--wp--preset--font-size--3xl)` 會找不到值、默默改用第二個參數的備用值。區塊屬性填 theme.json 裡的 slug 本身；只有直接寫 CSS 變數名稱時才要用插了連字號的形式。

## 設計意圖 → 區塊屬性

| 設計意圖 | 區塊屬性 |
|---|---|
| 主視覺大標 | `wp:heading` 加 `{"level":1,"fontSize":"xx-large","fontFamily":"heading"}`（內文的標題從 h2 開始，h1 只在真的是頁面主標時用） |
| 淡色副標 | `wp:paragraph` 加 `{"fontSize":"medium","textColor":"secondary"}` |
| 區段背景 | 外層 `wp:group` 加 `{"backgroundColor":"tertiary"}` |
| 深色區段 | `wp:group` 加 `{"backgroundColor":"contrast","textColor":"base"}` |
| 有內距的卡片 | `wp:group` 加 `{"style":{"spacing":{"padding":{"top":"var:preset|spacing|50",...}}}}` |
| 左側強調線 | `{"style":{"border":{"left":{"width":"4px","color":"var:preset|color|primary"}}}}` |
| 圓角 | `wp:group` 或 `wp:image` 加 `{"style":{"border":{"radius":"12px"}}}` |
| 主要行動按鈕 | `wp:button` 加 `{"backgroundColor":"primary","textColor":"base"}` |
| 外框按鈕 | `wp:button` 加 `{"className":"is-style-outline"}` |
| 置中的滿版區段 | `wp:group` 加 `{"layout":{"type":"constrained"},"align":"full"}` |

## 版面與節奏

- **字級層次**：先想好層次再寫標記。主標 `xx-large` 加標題字型、區段標題 `x-large`、導言 `large`、內文 `medium` 或預設、圖說 `small` 加 `secondary` 色。
- **顏色節奏**：一頁有多個區段時背景要有變化（淺色 `base`、深色 `contrast` 反白、強調 `primary` 或 `tertiary`），不要每段都同一個背景。
- **垂直節奏**：區段的上下內距用一致的 preset，例如：

  ```json
  {"style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60"}}}}
  ```

  區段裡的 `blockGap`：相關的項目靠近用 `20`、一般 `40`、要留白用 `60`。
- **水平組合**：不要每次都三等分欄；可以用 `66.66%` 加 `33.33%` 的不對稱欄，或 group 的 grid 排版（`columnCount`）。
- **分量感**：大內距讓區段顯得重要；深底淺字吸引目光；用邊線而不是厚重的方塊做層次；區段之間的 spacer 用 preset 間距，不寫任意的像素值。

## 漸層、陰影、雙色調

- 漸層 preset：`{"gradient":"vivid-cyan-blue-to-vivid-purple"}`；自訂漸層才寫在 style：`{"style":{"color":{"gradient":"linear-gradient(135deg,#1a1a2e 0%,#16213e 100%)"}}}`。
- 陰影 preset（WordPress 6.7 起）：`{"shadow":"var:preset|shadow|natural"}`，常見 `natural`、`deep`、`sharp`、`outlined`、`crisp`。
- 圖片、cover 的雙色調：`{"style":{"color":{"duotone":"var:preset|duotone|dark-grayscale"}}}`，或自訂 `{"style":{"color":{"duotone":["#000000","#ffffff"]}}}`。

## 常見錯誤

### inline style 與自訂 CSS

```html
<!-- 錯：inline <style> 標籤（YS MCP 也不收） -->
<style>.my-custom-hero { background: linear-gradient(...); }</style>

<!-- 錯：不是區塊產生的自訂 class -->
<div class="my-custom-card">

<!-- 對：用區塊屬性 -->
<!-- wp:group {"style":{"color":{"gradient":"linear-gradient(...)"}}} -->
```

### 寫死色碼

```json
// 錯：有 preset 可用卻寫死色碼
{"style":{"color":{"background":"#000000","text":"#ffffff"}}}

// 對：用主題的 preset，換配色時跟著變
{"backgroundColor":"contrast","textColor":"base"}
```

只有找不到合適的 preset、而設計真的需要特定顏色時才寫死。

### 動態清單寫死

「最新三篇文章」這類會變動的清單不要手寫成固定的標題與連結，用 `core/query` 區塊：

```html
<!-- wp:query {"query":{"perPage":3,"postType":"post"}} -->
```

### 區塊沒關好、巢狀交錯

```html
<!-- 錯：少了結尾註解 -->
<!-- wp:group -->
<div class="wp-block-group">
  <!-- wp:heading -->
  <h2>Title</h2>
  <!-- /wp:heading -->
<!-- 少了 /wp:group -->

<!-- 錯：巢狀交錯 -->
<!-- wp:group -->
  <!-- wp:columns -->
<!-- /wp:group -->
  <!-- /wp:columns -->
```

YS MCP 會整筆拒收沒關好的區塊（`ys_mcp_markup_invalid`）。

### 外站佔位圖

不要用 `https://via.placeholder.com/800x400` 這類外站佔位圖，也不要直接引用外站圖片。先把圖片放進媒體庫（`media-upload`、`media-sideload`），用媒體庫的 ID 與網址（見 `wp-block-markup`）。還沒有圖時先問使用者要用哪張。

## 無障礙

- **替代文字**：說明資訊的圖片要有描述內容的 alt，例如 `{"alt":"團隊成員圍著白板討論"}`；純裝飾的圖（背景、分隔）才留空。
- **標題不跳級**：頁面標題已經是 h1，內容從 h2 開始，h2 → h3 → h4 依序往下，不要從 h2 跳到 h5。
- **顏色對比**：深底配淺字（`{"backgroundColor":"contrast","textColor":"base"}`）通常安全；自訂配色要符合 WCAG 2.1 AA：內文 4.5:1，大字 3:1。
- **按鈕文字說清楚要做什麼**（YS MCP 修改：原文範例是主題程式裡的翻譯函式，這裡改成純文字）：

  ```html
  <!-- 錯：看不出按了會怎樣 -->
  <a class="wp-block-button__link wp-element-button">點這裡</a>
  <a class="wp-block-button__link wp-element-button">更多</a>

  <!-- 對：寫出動作或目的地 -->
  <a class="wp-block-button__link wp-element-button">查看服務項目</a>
  <a class="wp-block-button__link wp-element-button">下載年度報告</a>
  ```

- **裝飾元素不要被讀出來**：spacer 區塊 WordPress 會自動加 `aria-hidden="true"`；自己做的裝飾分隔也要讓螢幕閱讀器略過。

## 設計品質檢查

- 不制式：至少有三個有意識的設計選擇。
- 版面有變化：不要每次都三等分欄、全部對稱。
- 顏色有節奏：區段背景交錯或有變化。
- 字體有對比：標題和內文在大小、字型或粗細上明顯不同。
- 間距有用意：內距、間隔依情境不同，不是每處都一樣。
- 內容有意義：示意文字貼近實際用途，按鈕描述動作。
- 結構清楚：比較表、時間軸、價目表、選單這類內容，標籤不靠位置也看得懂。
- 收斂但有特色：正式風格也要有清楚的層次或一個強調；活潑風格不要只靠同一種顏色或重複的漸層。

## 寫入前檢查

- [ ] 每個 `<!-- wp:區塊 -->` 都有對應的 `<!-- /wp:區塊 -->`（或自己結尾 `/-->`）。
- [ ] 區塊註解裡的 JSON 合法（沒有結尾逗號、字串用雙引號）。
- [ ] 屬性和 HTML 的 class 對得上（見 `wp-block-markup`）。
- [ ] 用的 preset slug 這個網站真的有。
- [ ] 沒有 `<style>`、`<script>`、自訂 CSS class。
- [ ] 圖片來自媒體庫；說明資訊的圖有 alt，裝飾圖刻意留空。
- [ ] 標題依序不跳級。
- [ ] 按鈕、連結文字寫出動作，不用「點這裡」「更多」。
