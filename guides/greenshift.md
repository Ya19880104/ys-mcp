# GreenShift 操作指引（YS 站）

> 整合 YANGSHEEP 的 GreenShift 全域類別做法與 GreenShift 官方區塊語法，改寫給 MCP 工具用。兩者衝突時以 YS 做法為準：不用 Style Manager 區塊、逐區塊樣式、CSSRender、customJs，也不用應用程式密碼連 REST。
> 「區塊語法」「寫 CSS 的規則」兩節參考 GreenShift 作者 WPsoul 公開的 greenlight-vibe skill（MIT），用自己的話寫成中文重點；來源與授權見外掛 README 的「第三方授權」。

## 先記住四件事

1. **先查現有類別**：動手前一定先呼叫 `ys-mcp__greenshift-classes-list`（必要時 `ys-mcp__greenshift-class-get`），用站上已有的類別組頁：全域類別，加上模組宣告的類別（`source: module`，見下面「模組宣告的類別」）。
2. **能用全域類別就不寫 local**：只有「這一頁才有」的東西（這頁的背景圖、某張圖的比例）才寫成本頁 local 類別。
3. **不寫 inline style**：不准 `style="..."`，不准在區塊 JSON 放 `styleAttributes`／`inlineCssStyles`／`CSSRender`／`style`，不准 `<style>`、`<script>`、`onclick` 這類事件屬性。工具會直接拒收。
4. **顏色用調色盤**：寫成 `var(--wp--preset--color--palette-color-N, var(--theme-palette-color-N, #hex))`。不知道 N 就先呼叫 `ys-mcp__greenshift-palette-get`，它會給你可直接貼的字串。舊寫法 `var(--theme-palette-color-N, var(--paletteColorN, #hex))` 也接受，但新寫的請用上面那種。

## 這站的樣式分三層

| 要改的東西 | 改哪裡 | 工具 |
|---|---|---|
| 全站共用的元件樣子（標題、卡片、hero） | 全域類別 | `greenshift-class-upsert`（破壞性，預設要核准，管理員可以改自動） |
| 只有這一頁的微調 | 本頁 local 類別 | `greenshift-local-css-set` |
| 全站換色 | Blocksy 調色盤 | 不開放，請使用者到「外觀 › 自訂」改 |
| 模組自帶的設計類別（例 `acme-*`） | 模組自己的 CSS 檔 | 不開放改；直接用，樣子不對請使用者找模組開發者 |

判斷：全站都要變 → 全域；只有這頁 → local；只是換色 → 請使用者改調色盤。

## 模組宣告的類別

有些站的自建模組（外掛或主題）把自己前台 CSS 裡的設計類別用 `ys_mcp_register` 宣告給 YS MCP。這些類別：

- 在 `classes-list` 列成 `source: module`、`readonly: true`，附 `module`（哪個模組）、`description`（用途）、`group`（分組）、`parent`（要放在哪個外層類別裡）、`modifiers`（可以加的修飾類別）、`example`（一段標記範例）。**不附 CSS 值**：樣式在模組的 CSS 檔裡，前台本來就載入。
- 只想看模組的類別用 `source: "module"`（或 `module: "<代稱>"` 只看一個模組）；只看全域類別用 `source: "global"`。預設都列（全域在前、接著舊式全域類別、模組類別在後），給 `prefix` 時三種都篩，不給就全部列。
- `markup-validate` 與寫入工具把它們（含修飾類別）當已知類別，不報 `unknown_class`，`dynamicGClasses` 也不會補它們（它們不是 GreenShift 的類別）。
- 名稱不一定是模組代稱開頭：有的模組另外宣告了自己的類別前綴（例模組 ys-acme 宣告 `acme-`，類別是 `acme-hero`、`acme-card`）。看 `module` 欄判斷是哪個模組的，不要因為開頭不像模組名就當成別人的或自己重做。
- `classes-list` 每頁預設 20 筆、最多 100 筆（`per_page`）；`has_more` 是 `true` 時用 `page` 往下翻，或用 `module`、`search` 縮小範圍。
- **保留前綴**：宣告了類別的模組，它的類別開頭（例 `acme-`、`ys-acme-`）保留給模組，這些開頭的類別由模組自己輸出。`site-info` 與 `classes-list` 的 `reserved_prefixes` 列出哪個模組保留哪些開頭（`active: false` 的模組不在模組清單，但 CSS 照樣在前台，一樣保留）。保留前綴開頭的類別：
  - 只用 `classes-list` 列出的（`source: module`）。沒列出的寫進任何區塊（GreenShift 區塊也一樣）的 `className` 或 `dynamicGClasses`，寫入工具拒收 `ys_mcp_block_attrs_invalid`（`rule: module_reserved_prefix`），`markup-validate` 回同一個錯誤（`ok: false`）。
  - **全域類別裡有同名的也不行**：站上可能有更早建的、用保留前綴開頭的 GreenShift 全域類別（`source: global_legacy` 或 `global`，`conflicts_with_module: true`，例 `acme-` 開頭的舊類別）。它們不是模組宣告的類別，新內容一樣拒收；頁面上原本就有、這次沒改的只警告。
  - 不能拿來當本頁 local 類別名（`local_name_is_module_prefix`），也不能用 `class-upsert` 建或改（`class_is_module_prefix`）。本頁樣式另取本頁前綴，例 `pg-hero`。

怎麼用：

1. 建頁或改頁前先 `classes-list`，看有沒有 `source: module` 的類別；模組有的就優先用模組的，全域類別補其他部分。
2. 照 `parent` 組：類別寫了 `parent` 就放在那個外層類別的區塊裡（例 `acme-card` 放在 `acme-cards` 裡）；`example` 有標記範例時照它的結構寫。
3. 變化用 `modifiers`：同一個區塊的 `className` 同時放類別本身和修飾類別（例 `acme-cards acme-cards--three`），不要另寫 CSS 做同樣的變化。
4. **不要用 local CSS 或全域類別重做模組已經有的樣子**，也不要用 `local-css-set` 改模組類別的樣式；`class-upsert` 不准建跟模組類別同名的全域類別（`class_is_module`），local 類別也不能同名（`local_name_is_module`）。模組的類別不夠用時，告訴使用者缺什麼，請模組開發者加；只有這一頁的微調才用自己前綴的 local 類別。
   模組沒宣告、但它前台 `.css` 裡有的類別，local 類別取同名時回警告 `local_name_in_module_css`（「這是模組 X 的前台類別，改了會影響它的區塊樣式」）：照樣會存，但通常代表取錯名字，請換本頁前綴。
   全域類別取這種名字（例如模組 CSS 裡的 `ys-sec`）`class-upsert` 一律拒收 `class_in_module_css`（說明寫撞到哪個模組、哪個 `.css` 檔），因為全站生效、會蓋掉模組自己的樣式：直接在 `className` 引用模組的類別，要全站樣式就另取不在模組 CSS 裡的名稱。

## 舊式全域類別（source: global_legacy）

GreenShift 全域設定裡不是 `class-upsert` 管的條目——使用者在 GreenShift 介面或早期建置自己做的（不是 `ys-` 開頭、也不是經 `class-upsert` 新增的），或沒有 `value`、只有 CSS——`classes-list` 列成 `source: global_legacy`：

- `readonly: true`，附 `names`（`value` 加 CSS 裡每條規則的主類別；沒有 `value` 的條目 `value` 是 `null`）、`label`、`tag`、`css_length`、`selectors`；`include_css: true` 時附 CSS。預設就會列（給 `prefix`、`search`、`tag` 時照套）；`source: "global_legacy"` 只列它們，`source: "global"` 不列。
- 名稱是模組宣告的類別，或用模組的保留前綴開頭時，標 `conflicts_with_module: true`、`conflicts`（`reason` 是 `module_class` 或 `reserved_prefix`，附模組與前綴）與 `warning`。
- `site-info` 回 `legacy_class_count`、`legacy_conflict_count`、`legacy_conflicts`，和 `legacy_note`：「有舊式全域類別，會在含 GreenShift 區塊的頁面輸出」。GreenShift 預設把每個全域類別條目的 CSS 都輸出在前台（不看有沒有頁面用到）；撞名的會跟模組自己的 CSS 互相覆蓋，例如頁尾突然變白。
- 你要做的：**不要改、不要刪**（要改回 `class_readonly`，工具也不提供刪除）；有 `value`、沒撞到模組的可以在 `className` 引用，那是使用者自己的樣式，優先沿用。撞到模組的（`conflicts_with_module`）不要再引用（用了保留前綴、又不是模組宣告的，寫入工具拒收 `module_reserved_prefix`）。有 `conflicts_with_module` 時告訴使用者是哪幾個、撞到哪個模組，請站長到 GreenShift 的全域類別設定確認後移除。要不同的樣子就照「需要新樣式」另建新類別。

## 全域類別撞到模組（source: global）

`class-upsert` 管的全域類別也可能撞到模組（例如模組後來才裝、或模組改了宣告）：名稱或 CSS 裡的類別是模組宣告的類別，或用了模組的保留前綴開頭。

- `classes-list` 的 `source: global` 列跟舊式一樣附 `conflicts_with_module`（沒撞是 `false`）、`conflicts`（`reason` 是 `module_class` 或 `reserved_prefix`），撞到時有 `warning`。
- `site-info` 回 `global_conflict_count`、`global_conflicts`（前 20 個）、`global_conflict_note`（沒撞名時是空字串）。
- 名稱本身撞到的，`class-upsert` 不能改它（`class_is_module`、`class_is_module_prefix`）：告訴使用者是哪幾個、撞到哪個模組，請站長到 GreenShift 的全域類別設定確認後移除。只有 CSS 裡的規則撞到的，可以用 `class-upsert` 把那些規則拿掉（核准單照常）。新內容不要引用撞名的類別。

## GreenShift 自己的類別清單（greenshift_global_classes）

GreenShift 的編輯器與前台只讀 `gspb_global_settings` 的 `global_classes`；另外有一份 `greenshift_global_classes`，是 GreenShift 設定頁存檔時整份寫進去的，只有 GreenShift 自己的 abilities（`greenshift/get-custom-classes`、`add-custom-classes`）讀寫。

- `class-upsert` 寫好主設定之後跟著改這份：照 GreenShift 的合併法，依 `value` 換掉同名的那一筆（有好幾筆時換最後一筆），沒有就補在最後；只在這份裡的條目不動。回應的 `global_classes_copy`：`synced`（已一致）、`absent`（這站沒有這份，不建立）、`changed`（寫入時剛好被別人改了，這份沒同步，附警告）、`unreadable`（格式無法辨識，不寫，附警告）。核准單預覽有一列說明這份會不會跟著改。
- 這份沒同步不影響前台與編輯器；`changed` 時之後再 upsert 一次同一個類別會補上。

## 標準流程

### 建新頁
1. `greenshift-site-info`（看斷點、類別數、驗證模式）→ `greenshift-classes-list`（找可用類別）。
2. 照下面的區塊語法寫 markup，`className` 只放類別名。
3. `greenshift-markup-validate` 自查（沒有錯誤才寫）。它回的 `normalized_markup` 是工具實際會存的樣子。
4. `greenshift-page-create` 存成草稿，把 `preview_url` 給使用者看。發佈由使用者決定。
   `page-create`、`page-write`、`block-update` 在 GreenShift 的規則之後，還會跟 `block-insert` 一樣核每個區塊的屬性（模組區塊自創的屬性、陣列子欄位、物件子鍵拒收 `ys_mcp_block_attrs_invalid`）；`block-update` 只核換上去的那個區塊。

### 改既有頁
1. `greenshift-page-read` 拿到 `content_hash`、`css_hash`（必要時 `format=raw` 讀原文、`block_path` 只讀一段）。
2. 小改（文字、圖、加一張卡）→ `greenshift-block-update`，只送那一個區塊（用 `block_id` 或 `block_path` 指定），其他內容一個字元都不動。
3. 大改 → `greenshift-page-write`（整頁替換，破壞性操作；新內容區塊數不到原本一半時要 `allow_shrink: true`）。修改前的內容會存成修訂版本。
4. 回報 `content_changed` 時：重讀，在新內容上重做，不要用舊內容硬蓋。
5. 寫入會觸發其他外掛的存檔動作（例如自動翻譯，可能花費 API 費用），改已發佈頁面前先跟使用者確認。

### 需要新樣式
1. 先確認現有類別真的不夠（`classes-list` 用 `search` 找相近的）。
2. 只有這頁要 → `greenshift-local-css-set`；類別名用頁面前綴（例 `pg-about-hero`），不要跟全域類別、模組類別同名，也不要用模組的保留前綴（`reserved_prefixes`）開頭。要先在區塊的 `className` 加上它才會生效。
3. 全站要 → `greenshift-class-upsert`，類別名照下面「全域類別怎麼命名」；修改前先用 `class-get` 看會影響幾頁，在給使用者的說明裡講清楚。新增時 `expected_class_hash` 填 `"new"`，修改時填 `class-get` 的 `hash`；`expected_option_hash` 填 `classes-list` 的 `hash`。
4. `class-upsert` 是破壞性工具，新授權預設要核准（管理員可以改成自動）：要核准時第一次呼叫會回核准單號，核准後（誰能核准照網站的核准規則，本人可能在「我的核准單」就能核准）用**完全相同的參數**加上 `_ys_approval_id` 再呼叫一次。授權是自動時直接寫入，寫入前先跟使用者確認；它沒有快照可以還原，改錯了要照 `class-get` 讀到的舊 CSS 再改回去。

## 全域類別怎麼命名

名稱由你決定，不用問使用者；一個站只用一套。

1. **先看站上怎麼取**：`site-info` 的 `class_prefixes` 列出現有類別的開頭。已經有一套（使用者做的，或以前 AI 建的，例如 `ys-`）就沿用同一個開頭和寫法，不要另起一套。
2. **新的站自己定一個站台前綴**：從網站或品牌名稱取 2～8 個英文字母（例：網站叫 Lumo Studio → `lumo-`），之後整站都用它。
3. **格式**：`前綴-元件`、`前綴-元件-部位`，變化用兩個連字號。

| 用途 | 例 |
|---|---|
| 區段與容器 | `lumo-hero`、`lumo-section`、`lumo-container` |
| 元件與它的部位 | `lumo-card`、`lumo-card-title`、`lumo-card-img` |
| 元件的變化（跟本體一起寫：`lumo-card lumo-card--dark`） | `lumo-card--dark`、`lumo-btn--outline` |
| 文字層級 | `lumo-h2`、`lumo-text`、`lumo-lead` |

4. **寫用途，不寫長相**：`lumo-price` 可以；`lumo-blue-text`、`lumo-left20` 不要，改了顏色或位置名稱就錯了。
5. **不要用流水號或頁面名稱**（`lumo-card2`、`lumo-about-title`）：只有一頁用的寫成本頁 local 類別。
6. 只用小寫英數與連字號、至少兩段、最多 60 字。太通用的開頭（`card-`、`btn-`、`text-`、`page-`）和 WordPress、佈景、GreenShift 自己的開頭（`wp-`、`is-`、`has-`、`ct-`、`gs-`、`gsbp-`）會拒收 `class_name`。
7. 站上可以指定前綴：`site-info` 的 `upsert_prefixes` 不是空的時候，只能用列出的開頭。

## 區塊語法（greenshift-blocks/element）

```
<!-- wp:greenshift-blocks/element {"id":"gsbp-a1b2c3d","localId":"gsbp-a1b2c3d","tag":"h2","type":"text","textContent":"標題文字","className":"lumo-h2","metadata":{"name":"區段標題"}} -->
<h2 class="lumo-h2">標題文字</h2>
<!-- /wp:greenshift-blocks/element -->
```

- `id` 與 `localId` 同值，格式 `gsbp-` 加 7 碼英數，每個區塊不同。
- `type`：`inner`＝容器（有子區塊）；`text`＝只有文字（`textContent` 要與 HTML 內文字相同，文字內只准 `<strong>`、`<em>`）；`no`＝沒有內容（img、分隔線）。
- 同時有文字和子區塊時用 `inner`，文字另包一個 `span` 子區塊。
- `tag`：省略＝div；常用 section、h1–h6、p、a、span、img、svg、button。按鈕用 a，表單才用 button（type 放 `formAttributes`）。
- `className`：JSON 與 HTML 的 class 要一致。只放類別名；**`dynamicGClasses` 不用自己寫**，工具會依 className 補上（全域類別照站上定義、local 類別照本頁定義）。你自己帶的會被換掉。
- 全幅區段：JSON 加 `"align":"full"`，HTML class 加 `alignfull`。
- `metadata.name`：給邏輯區段取中文名字，方便使用者在編輯器找。不要寫 HTML 註解，WordPress 會拿掉。
- 圖片：用真的 `<img>`（tag img、type no、src、alt、originalWidth／originalHeight，HTML 加 width／height、loading="lazy"）。不要用背景圖 div 假裝圖片，使用者會換不了圖。
- 連結：`href`、`linkNewWindow`（target=_blank＋rel=noopener）、`linkNoFollow`。
- 其他 HTML 屬性：`dynamicAttributes` `[{"name":"aria-label","value":"..."}]`。不能用 style 或 on* 事件屬性。
- SVG 圖示：tag svg，`icon.icon.svg` 裡的 `<` `>` `"` 要寫成 `\u003c` `\u003e` `\u0022`，HTML 裡的 svg 拿掉 xmlns。綁定帳號沒有「不過濾 HTML」權限時 svg 可能被拿掉（回 `kses_stripped`），改用圖片。
- JSON 裡的 `--` 要寫成 `\u002d\u002d`（例 `var(\u002d\u002dtheme-palette-color-2)`）；工具存檔時也會自動轉。
- 可以放這站已註冊的 `ys-*` 自家區塊與 `core/*` 區塊（自家區塊的寫法用 `ys-components` 工具包查）；`core/html` 要綁定帳號有「不過濾 HTML」權限。

## 一個區段的骨架

外層全幅區段 → 內層置中容器（站上通常是 92vw、max-width 1280px 的類別）→ 內容。
實際類別名以 `classes-list` 為準；常見分組：hero、麵包屑、左圖右文／右圖左文、卡片列、FAQ、深底 CTA、字級（h2／h3／內文）、按鈕、圖示。
先找「區段」類別，再找它底下的「內容容器」「卡片」「標題」類別，照它們原本的父子關係組。

## 寫 CSS 的規則（local 與全域都一樣）

- 選擇器只能以 `.類別名` 開頭（全域類別可用 `body .lumo-x:is(h1,h2,h3,h4,h5,h6)` 提高權重）；不准 `:root`、`html`、`body{}`、`*`，也不准 `@import`、`expression(`、`javascript:`，以及 `<` 後面接英文字母、`/`、`!`、`?`（`</style>`、`<!--`）；媒體查詢的 `(width < 600px)` 可以。
- `css` 裡只能有規則與 `@media`；`@keyframes` 等其他寫法放 `extra_css`，用 `{CURRENT}` 代表這個類別。
- 斷點用 `site-info` 回報的值；寫 991.98／767.98／575.98 也會在前台被 GreenShift 換成站上的斷點。
- 容器寬：92vw＋max-width:1280px（或照站上既有容器類別）。
- 有 h1–h6、p 就要設上下外距；清單要清掉左內距。自訂字級時一起給行高。
- 不要讓區塊的可見性依賴 JS（不要初始 opacity:0 等 JS 顯示）；進場動畫用 CSS @keyframes（放 `extra_css`）。
- 尺寸可優先用站上變數：`var(--wp--preset--spacing--50, 1.5rem)`、`var(--wp--preset--font-size--l, 1.55rem)`、`var(--wp--custom--border-radius--medium, 15px)`、`var(--wp--preset--shadow--soft)` 等（帶 fallback）。
- 子元素樣式寫成子選擇器（例 `.lumo-x li`），不要另開一個全域類別。清單連結色掛在 li 上（`.lumo-x li a`、`.lumo-x li:hover a`）。全域類別的子選擇器放在 `selectors`（`value` 以空白或 `:` 開頭，`css` 寫完整規則）。
- 工具會把 CSS 轉成 GreenShift 編輯器看得懂的設定（使用者之後在編輯器存檔才不會掉樣式）；轉不過去的寫法會放進 `customCSS_Extra` 保底。

## 不要做

- 不要用 GreenShift 的 Style Manager 區塊、逐區塊 styleAttributes、CSSRender、customJs。
- 不要在 core/html 放 `<style>` 或 `<script>`。
- 不要改調色盤、GreenShift 全域設定（變數、字型）、自訂 JS。
- 不要刪全域類別或改名（工具也不提供）；要改名就新增一個新類別再改頁面。站台級 CSS 可能引用舊名，`class-get` 的 `external_refs` 會列出。
- 不要動 `gs_*`、`active`（GreenShift 元件功能類別）、`gsbp-*`（區塊雜湊）、`ct-*`、`wp-*`、`alignfull` 這類類別的定義。
- 不要寫 Unicode 私用區字元（U+E000–U+F8FF）。
- 動態迴圈、圖表 v0.1 不支援，請使用者在編輯器做。
- 不要改外掛或主題檔案。

## 常見回覆與處理

| 回覆 | 意思 | 你要做的 |
|---|---|---|
| `content_changed` | 你讀過之後頁面（或全域類別）被改了 | 重新 `page-read`（或 `classes-list`／`class-get`），在新內容上重做 |
| `post_locked` | 有人正在編輯器開著這頁 | 告訴使用者，等對方存檔離開 |
| `inline_style_rejected` | 你寫了 `style=` 或 styleAttributes 之類 | 改用類別；需要新樣式走 `local-css-set` |
| `script_rejected`／`style_tag_rejected` | 有 script、事件屬性或 `<style>` | 拿掉 |
| `unknown_class`（警告） | className 有沒定義的類別（不是全域類別、本頁 local 類別，也不是模組宣告的類別或修飾類別） | 改用 `classes-list` 裡的（`source` 是 `global` 或 `module`），或先用 `local_css`／`local-css-set` 定義 |
| `class_name` | 全域類別名不合命名法則（太通用、只有一段、用了 WordPress 或佈景的開頭） | 照訊息換名稱，見「全域類別怎麼命名」 |
| `class_readonly` | 要改或同名新增的，是站上原本就有的類別 | 直接在 `className` 引用；要不同的樣子另取新名稱，或請使用者在編輯器改 |
| `class_is_module` | 要建或改的全域類別跟模組宣告的類別同名 | 直接用模組的類別；真的要全站樣式就換一個新名字 |
| `local_name_is_module` | local 類別跟模組宣告的類別同名 | 換成頁面前綴的名字（例 `pg-about-hero`），不要蓋模組的樣式 |
| `local_name_is_module_prefix` | local 類別名用了模組的保留前綴開頭（訊息寫明是哪個模組） | 換成訊息建議的本頁名稱（例 `acme-hero` → `pg-hero`）；要模組的樣子就用 `classes-list` 的 `source: module` 類別 |
| `local_name_in_module_css`（警告） | local 類別名是偵測到的模組前台 CSS 裡用的類別（模組沒宣告成樣式類別，但它的 `.css` 有這個選擇器） | 這是模組 X 的前台類別，改了會影響它的區塊樣式；只想改本頁就換本頁名稱（例 `pg-<原名>`），真的要改模組的樣子先問使用者 |
| `ys_mcp_unsafe_html` | 寫了不安全的 HTML（事件屬性、script、iframe、`javascript:` 網址…；訊息寫位置與屬性） | 拿掉那段，不要換寫法繞過；嵌入影片用 `core/embed` |
| `class_is_module_prefix` | 要建或改的全域類別用了模組的保留前綴開頭 | 要模組的樣子就直接用模組的類別；真的要全站樣式就換一個不是保留前綴的名字 |
| `class_in_module_css` | 要建或改的全域類別是模組前台 `.css` 裡的類別選擇器（模組沒宣告成樣式類別；訊息寫模組與檔案） | 直接在 `className` 用模組的類別；真的要全站樣式就換一個不在模組 CSS 裡的名字 |
| `unknown_class` 寫「保留前綴」（警告） | className 有模組保留前綴開頭、但模組沒宣告的類別（同時會有下一列的錯誤） | 拿掉它，改用 `classes-list` 的 `source: module` 類別；不要用 local CSS 或全域類別補 |
| `module_reserved_prefix`（`ys_mcp_block_attrs_invalid` 的 `rule`；`markup-validate` 的錯誤 `code`） | 區塊（GreenShift 區塊也一樣）的 `className` 或 `dynamicGClasses` 用了模組保留前綴開頭、但不是模組宣告的類別；站上有同名的 GreenShift 全域類別也一樣（訊息會寫「是 GreenShift 全域類別」）。舊內容原本就有、這次沒改的只警告 | 拿掉它，改用 `classes-list` 的 `source: module` 類別或模組區塊；本頁樣式改用 `pg-` 開頭的 local 類別 |
| `module_front_class`（警告） | GreenShift 以外的區塊 `className` 用了模組前台 `.css` 裡的類別（不在保留前綴底下、模組沒宣告成樣式類別） | 這是模組 render 輸出的類別，手寫可能撞樣式；要模組的樣子用模組區塊（照 `module-block-example`），自訂樣式另取類別名 |
| `hardcoded_color`（警告） | 顏色寫死 | 換成 `palette-get` 給的三層字串 |
| `class_unused`（警告） | local 類別存了但沒有區塊用 | 在區塊 `className` 加上它 |
| `shrink_blocked` | 整頁替換會刪掉大半區塊 | 確認真的要刪，再加 `allow_shrink: true` |
| `kses_stripped` | WordPress 存檔時改掉了部分內容（常見 svg），工具已還原 | 換成圖片或請管理員處理 |
| 核准單號 | 這次呼叫要核准（授權設要核准，或破壞性工具） | 告訴使用者單號和回傳訊息寫的核准地方（「我的核准單」或「MCP 主控台 → 核准單」），核准後用相同參數加 `_ys_approval_id` 重送 |
