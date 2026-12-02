# SKILLS 規格（0.3.0-beta.1；0.4.0-beta.1 補共用層的入門 skill 與 initialize 提示）

SKILLS 是寫給 AI 的說明檔。站方、外掛或主題作者把 Markdown（`.md`）和區塊範例（`.json`）放進指定資料夾，
YS MCP 就會：

- 在 AI 連線（MCP `initialize`）時列出整站通用的說明名稱與一句話說明；
- 提供 `skills-list`、`skill-get` 兩個唯讀工具，讓 AI 查清單、讀全文；
- 在區塊、GreenShift、Blocksy 相關工具的回應附上 `related_skills`（相關的說明名稱）；
- 讓 `module-block-example` 在站上沒有實例時，先給 `.json` 的區塊範例。

YS MCP 只讀這些檔案，不執行任何東西，也不提供編輯；後台「MCP 系統設定 → SKILLS」分頁只顯示。

## 1. 三層來源與優先順序

| 層 | 位置 | 說明 |
|----|------|------|
| 站台（site） | `wp-content/ys-mcp-skills/` | 站方自己寫的說明。多站網路的子站另外讀 `wp-content/ys-mcp-skills/sites/<站台 ID>/`，優先於根資料夾。 |
| 模組（module） | 每個啟用中的外掛、主題（子主題與父主題）根目錄的 `ys-mcp-skills/` | 外掛或主題作者隨程式附的說明。和自建模組偵測無關：產品型外掛也讀，只當文件。 |
| 共用（shared） | YS MCP 內附的 `guides/*.md` | YS MCP 的操作指引（只收目前可用的工具包的指引）。 |

- 同名時 **站台 ＞ 模組 ＞ 共用**。被蓋掉的版本仍列在 `skills-list`，標 `shadowed: true`，`shadowed_by` 是蓋過它的檔案。
  要讀被別層蓋掉的版本，`skill-get` 加 `layer`。
- 同一層同名：子站資料夾優先於根資料夾；模組層依子主題、父主題、外掛資料夾名排序；同一個資料夾裡依路徑排序。
  排前面的採用，其他標 shadowed，並在錯誤清單列 `duplicate_name`（上層有同名、這一層整層都被蓋掉時也照列，訊息指向這一層自己排第一的版本）。同一層裡被蓋掉的版本 `skill-get` 讀不到（加 `layer` 給的是那一層排第一的版本），請改名或刪掉重複的檔。
- 模組層不讀：單檔外掛、mu-plugins、YS MCP 自己。
- 站台層的 `sites/` 是保留資料夾，根資料夾掃描不會把它當子資料夾讀。

## 2. Markdown（.md）

檔案開頭是 YAML 前言（`---` 開頭、`---` 結尾），之後是本文：

```markdown
---
name: hero-guide
description: 首頁主視覺區塊怎麼組：照片版與影片版的差別、文字長度上限。
applies_to:
  blocks: [ys-acme/hero, ys-acme/*]
  post_types: [page]
  packs: [module]
order: 10
---

# 首頁主視覺

照片版用 `kind: photo`……
```

| 鍵 | 必填 | 格式 |
|----|------|------|
| `name` | 是 | `^[a-z0-9-]{1,64}$`（小寫英數與連字號）。AI 用這個名稱讀全文。 |
| `description` | 是 | 一行、300 字以內。initialize 與 skills-list 只顯示這一句，寫清楚「什麼時候該讀」。 |
| `applies_to` | 否 | 物件，底下四個陣列：`blocks`（區塊名，可用 `命名空間/*` 代表整個命名空間；core 區塊寫 `core/paragraph`）、`post_types`（內容類型）、`abilities`（ability 名稱，目前只顯示在清單）、`packs`（YS MCP 工具包代稱：`core`、`module`、`greenshift`、`blocksy`、`elementor`、`rankmath`…）。每項最多 50 個。單一值可以不寫成陣列。 |
| `order` | 否 | 整數（-999999～999999），同一層裡小的排前面；沒寫排最後。 |

- 沒寫 `applies_to`（或全部空的）＝整站通用：initialize 會列出來。
- 只認上面四個鍵，其他鍵忽略。
- 缺必填、格式錯、YAML 寫錯：整個檔不採用，列在錯誤清單（`skills-list` 的 `errors`、後台 SKILLS 分頁）。

### 支援的 YAML

YS MCP 自帶極簡的 YAML 解析器（不執行任何東西），只支援：

- `鍵: 值`；值可以不加引號，或用單引號、雙引號（雙引號支援 `\" \\ \/ \n \t \r \uXXXX`）。
- 行尾註解 `# …`（引號裡的 `#` 不算）；整行註解。
- 陣列：流式 `[a, 'b']`，或區塊式 `- a`（可以和上層鍵同縮排）。
- 物件最多兩層（`applies_to:` 底下一層）。
- `~`、`null` 是空值；其他值一律是字串（`order` 由驗證轉整數）。

不支援（會報錯）：tab 縮排、重複的鍵、錨點與參照（`&`、`*`）、標籤（`!`）、多行字串（`|`、`>`）、流式物件（`{…}`）、
沒加引號的值裡有「`: `」、超過兩層、前言超過 100 行或 8 KB。

## 3. 區塊範例（.json）

單一物件或物件陣列（一個檔最多 50 個）：

```json
[
  {
    "title": "主視覺：照片版",
    "description": "左文右圖，標題 20 字內。",
    "block": "ys-acme/hero",
    "kind": "photo",
    "markup": "<!-- wp:ys-acme/hero {\"kind\":\"photo\",\"title\":\"標題\"} /-->"
  }
]
```

| 鍵 | 必填 | 格式 |
|----|------|------|
| `title` | 是 | 1～200 字。 |
| `block` | 是 | 區塊名（`命名空間/名稱`）。 |
| `markup` | 是 | 完整的區塊標記，64 KB 以內，裡面一定要有這個區塊（`<!-- wp:名稱`，core 區塊用短名）。 |
| `description` | 否 | 1000 字以內。 |
| `kind` | 否 | 版型值（60 字以內）。沒寫時用 markup 裡這個區塊的版型屬性值（`kind`、`variant`、`layout`…）。 |

壞的範例逐個列錯、略過；好的照收。

`module-block-example` 怎麼用：

- 站上沒有這個區塊（或指定版型）的實例時，先給這些範例（`skill_examples`，`source: skill`），再給模組 `ys_mcp_module_profile` 的
  `examples`（`source: profile`），再給模組範本檔與 block.json 的 `example`。
- 站上已有實例時，只補站上沒用過的版型（`missing_on_site`）。
- 不是自建模組的區塊（例如產品型外掛的區塊）：只要有 skill 範例，也回這些範例（不掃站上實例）。

### 3.1 範例當子欄位定義（0.4.0-beta.3）

核心區塊工具核模組區塊陣列屬性的子欄位、物件屬性的子鍵時（見 `module-contract.md`「陣列屬性的子欄位」），SKILLS 的範例也是定義來源：

- `.json` 範例：`markup` 裡有這個區塊就算，不只 `block` 是它的範例。巢狀的子區塊一樣算（例 `block` 是外層輪播、`markup` 裡的每張投影片）。
  範例的 `kind` 只套在 `block` 就是這個區塊的範例；巢狀的子區塊照它自己標記裡的版型屬性（沒寫用 block.json 的預設）。
- `.md`（站台層與模組層、採用中的版本；共用層的指引不算）：本文裡 code fence（```` ``` ```` 或 `~~~` 包起來、有關起來的）內的區塊標記，
  依據寫「SKILLS 的 .md 標記」。最多讀 60 個檔、收 300 段。
- **反例請在 fence 的資訊字串標出來**：``` 後面那段含 `wrong`、`bad`、`invalid`、`dont`、`don't`、`avoid`（英文要是獨立的字，不分大小寫）
  或「錯」「不要」「禁止」「反例」時，這段不算定義。fence 前後的說明文字不看（例：「不要用圖文版只放底圖」後面接的正例照樣算）。

````markdown
照這樣寫：

```
<!-- wp:ys-acme/hero-slide {"buttons":[{"label":"了解更多","url":"/products/"}]} /-->
```

不要這樣寫：

```html wrong
<!-- wp:ys-acme/hero-slide {"buttons":[{"label":"了解更多","color":"orange"}]} /-->
```
````

- block.json 的 `items.properties`（物件屬性是 `properties`）有寫時以它為準，範例裡多寫的欄位不算。

## 4. 資料夾規則與安全

- 每個 skills 資料夾只往下讀**一層**子資料夾；更深的列 `too_deep`、不讀。
- 只收 `.md`、`.json`；其他副檔名列 `unsupported_type`（`index.php` 不算錯）。`.` 開頭的隱藏檔不看。
- 每個資料夾最多 **50 個檔**、單檔 **200 KB**、合計 **1 MB**；全部資料夾合計 8 MB。超過的列 `too_many_files`、`too_large`、
  `folder_total_exceeded`、`total_exceeded`。
- 符號連結（檔案、子資料夾、skills 資料夾本身）一律不跟隨，列 `symlink`；檔案的實際位置必須在 skills 資料夾裡。
- skills 資料夾到它的起算點之間每一段也不准是符號連結（站台層從 `wp-content` 起算、模組層從外掛或主題資料夾、共用層從 YS MCP 資料夾）：例如 `wp-content/ys-mcp-skills/sites` 是連結時，子站資料夾整個不讀，列 `symlink`。
- 讀檔時開檔讀完再核一次：實際位置在 skills 資料夾裡、從資料夾到檔案沒有連結、開的就是那個位置的檔（比對 inode，平台不提供時略過）。檢查完、讀檔前被換成連結的一律拒收。
- 檔名像金鑰、密碼、憑證（含 secret、credential、password、api-key、token、key、auth、env…）不讀，列 `sensitive_name`。
- 所有文字去掉 Unicode 私用區字元（U+E000～U+F8FF），description、本文、範例都經過金鑰遮蔽（Bearer、JWT、私鑰、`api_key=…`、長的十六進位或 base64 字串、
  卡號樣式數字換成 `[遮蔽]`）。遮蔽是防呆，不是保證：**不要把密碼或金鑰寫進 skills**。有 `skill-get` 授權的 AI 都讀得到這些檔案。

## 5. 工具

兩個工具都在 core 包、唯讀（能力只要 `read`），包含在「唯讀」與所有含核心唯讀工具的預設組合；照樣走授權、存取政策、稽核。

### skills-list

| 參數 | 說明 |
|------|------|
| `block` | 只列 `applies_to.blocks` 對得上的（支援 `命名空間/*`）。 |
| `post_type` | 只列 `applies_to.post_types` 含這個類型的。 |
| `pack` | 只列 `applies_to.packs` 含這個工具包的。 |
| `layer` | `site`、`module`、`shared`。 |

同時給多個條件＝都要符合；有給 `block`、`post_type`、`pack` 時，整站通用（沒寫 applies_to）的不會列出。
回傳 `skills`（`name`、`description`、`layer`、`source`、`applies_to`、`shadowed`、`shadowed_by`、`order`、`module`）、
`examples`（範例清單，不含標記）、`errors`（`code`、`message`、`source`、`layer`）。`source` 一律是相對路徑。

### skill-get

| 參數 | 說明 |
|------|------|
| `name` | 必填。 |
| `layer` | 選填；不給讀採用中的版本，給了讀那一層的版本（可讀被別層蓋掉的；那一層有採用中的就給採用中的，整層都被蓋掉時照根資料夾順序、再依路徑給那一層排第一的，不看 `order`）。 |

回傳 `name`、`description`、`layer`、`source`、`applies_to`、`shadowed`、`size`（位元組）、`content`（本文；共用層是整份指引）。
本文每次重新讀檔，所以改了檔案立刻生效。

## 6. initialize 與 related_skills

- **共用層的入門 skill（0.4.0-beta.1）**：`guides/` 內附四份有 YAML 前言（`name`、`description`、`applies_to`）的 skill，跟其他共用層指引一樣可以被站台層、模組層的同名檔覆蓋：

  | name | 何時提供 | applies_to | 內容 |
  |------|----------|------------|------|
  | `wordpress-basics` | 一律 | `post_types` | WordPress 入門：文章與頁面、狀態、修訂、區塊、分類、媒體、選單與導覽、範本、小工具、固定網址、首頁、自訂文章類型、常見陷阱，附 YS MCP 工具。範本與樣式層級兩節改寫自 WordPress/agent-skills 的 `wp-block-themes`。 |
  | `wp-block-markup` | 一律 | `blocks: [core/*]` | 區塊標記參考：前面是 YS MCP 的說明，後面照收 WordPress/agent-skills 的 `block-markup-reference.md` 原文。 |
  | `wp-block-style` | 一律 | `blocks: [core/*]` | 用主題的 preset、常見錯誤、無障礙：節錄翻譯 WordPress/agent-skills 的 `design-with-tokens.md`、`anti-patterns.md`（拿掉主題開發用的程式碼與翻譯字串）。 |
  | `woocommerce-basics` | WooCommerce 工具包啟用時 | `packs`、`post_types`、`abilities` | WooCommerce 入門：商品類型、變體、價格、庫存、訂單狀態、退款、金流、優惠券、運送與稅，YS MCP 工具與 WooCommerce 10.9 官方 abilities 的對照。 |

  官方內容在檔內標來源（repo、路徑、12 字短 commit、GPL-2.0-or-later、Copyright），完整 commit 寫在 README 的第三方授權段（skill 檔裡不寫 32 字以上的十六進位，`skill-get` 會把它當秘密遮掉）。
  prompts、resources、`guide-get` 給的是拿掉前言的本文（`YSGuideRepository::strip_front_matter()`）。
  因為 `applies_to.blocks` 是 `core/*`，`wp-block-markup`、`wp-block-style` 會出現在用到核心區塊的 `related_skills` 裡。
- **initialize 的入門提示（0.4.0-beta.1）**：`instructions` 在「先讀 site-overview」那句後面接 `YSGuideRepository::starter_text()` 的提示，跟代理有沒有 `skill-get` 授權無關：
  - 一律提示不熟 WordPress 先讀 `wordpress-basics`。
  - WooCommerce 工具包啟用、YS CART 工具包沒啟用時，提示動商品、訂單、優惠券前先讀 `woocommerce-basics`。
  - YS CART 工具包啟用時不提示 `woocommerce-basics`，改提示「商店是 YS CART（不是 WooCommerce）：先讀 yscart 指引，不要套用 WooCommerce 的觀念、工具與資料表」。
  - 代理有 `skill-get` 授權時建議用 `ys-mcp__skill-get` 讀（拿到站方可能改寫過的版本），沒有時建議用 prompts、resources 或 `ys-mcp__guide-get`。
- **initialize 的站方說明**：代理有 `skill-get` 授權時，`instructions` 後面附「站方提供的說明，先用 skill-get 讀全文」，列出站台層與模組層
  整站通用 skills 的 `name：description`（最多 20 條、每條 150 字、整段 3000 字以內），另註明有幾條只適用特定區塊或工具包。共用層不列（入門 skill 由上一條的提示帶到，AI 另有 site-overview 指引）。
- **related_skills**：代理有 `skill-get` 授權時，下列工具成功的回應附 `related_skills`（名稱陣列，最多 10 個）：
  `module-block-example`、`blocks-get`、`block-update`、`block-insert`、GreenShift 的唯讀工具、Blocksy 的唯讀工具。
  條件是 skill 沒被蓋掉，且 `applies_to.packs` 含這個工具的工具包，或 `applies_to.blocks` 對得上這次用到的區塊
  （`module-block-example` 的區塊、輸入 markup 裡的區塊、`blocks-get` 回傳的區塊樹、`block-update` 改的區塊）。

## 7. 快取

- 索引（不含本文）存 YS MCP 的快取表 `{prefix}ys_mcp_cache`（鍵 `skills_index_<雜湊>`，值是 JSON），12 小時；鍵含站台、YS MCP 版本、主題、啟用外掛清單與各資料夾位置。不放 wp_options、不用 transient。
- 檔案指紋（每個資料夾與一層子資料夾的路徑、修改時間、大小，最多 2000 列）只在 `skills-list`、`skill-get`、initialize、
  `module-block-example` 用 skill 範例、後台 SKILLS 分頁時比對，不同就重建。`related_skills` 只讀快取。
- 解除安裝（開了「刪除資料」）會連快取表一起刪；skills 檔案是站方的，不刪。
