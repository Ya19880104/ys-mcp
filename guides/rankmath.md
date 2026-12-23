# Rank Math SEO 操作指引

## 工具

| 工具 | 用途 | 注意 |
|---|---|---|
| `ys-mcp__rankmath-post-seo-get` | 讀一篇的 SEO 設定 | 每個欄位標 `source`：`meta`＝這篇自訂、`template`＝全站模板、`default`＝預設。回傳的 `hash` 是寫入要用的鎖值。`seo_score` 是 Rank Math 的 SEO 分數（唯讀）。 |
| `ys-mcp__rankmath-post-seo-update` | 改標題、描述、焦點關鍵字、麵包屑標題、基石內容、主要分類 | 只送要改的欄位；`reset` 清掉欄位回到全站模板或預設。 |
| `ys-mcp__rankmath-post-indexing-update` | 改 robots、canonical | 破壞性操作，執行前先跟使用者確認。 |
| `ys-mcp__rankmath-post-schema-get` | 讀結構化資料 | Rank Math 的 Schema 模組開著才有。`blocks` 列出內容裡的 FAQ、HowTo 區塊。 |
| `ys-mcp__rankmath-post-schema-update` | 改或新增結構化資料 | 同上。 |
| `ys-mcp__rankmath-post-schema-delete` | 刪一筆結構化資料 | 同上；破壞性，永遠要核准。 |
| `ys-mcp__rankmath-term-seo-get` | 讀一個分類項目（分類、標籤、商品分類、自訂分類法…）的 SEO 設定 | 給 `taxonomy` 與 `term_id`（用 `terms-list` 找）。`source` 的 `template` 是分類法模板。 |
| `ys-mcp__rankmath-term-seo-update` | 改分類項目的標題、描述、焦點關鍵字、麵包屑標題、robots、進階 robots、canonical | 帶 `term-seo-get` 的 `hash`；改 robots、進階 robots 或 canonical 一律要核准。 |
| `ys-mcp__rankmath-author-seo-get` | 讀一位作者的作者彙整頁 SEO 設定 | 給 `user_id`（用 `users-list` 找）。 |
| `ys-mcp__rankmath-author-seo-update` | 改作者彙整頁的標題、描述、焦點關鍵字、麵包屑標題、robots、進階 robots、canonical | 帶 `author-seo-get` 的 `hash`；改 robots、進階 robots 或 canonical 一律要核准。 |
| `ys-mcp__rankmath-social-get` | 讀社群分享設定（Facebook、X） | 給 `post_id`、`taxonomy`＋`term_id`（分類項目）或 `user_id`（作者頁），擇一。 |
| `ys-mcp__rankmath-social-update` | 改 Facebook、X 的標題、描述、圖片 | 帶 `social-get` 的 `hash`；要 Rank Math「On-Page Social Settings」權限。 |

## 分類項目（分類彙整頁）

- 可以處理的分類法：Rank Math 會在編輯畫面顯示 SEO 欄位的分類法（前台看得到的分類法，扣掉 Rank Math →「Titles & Meta」裡那個分類法的「Add SEO Controls」關掉的、被排除的），加上一直以來可用的分類、標籤、商品分類等前台公開的分類法。自訂文章類型的自訂分類法只要 Rank Math 有顯示 SEO 欄位就能改。不存在、前台不公開或不開放的分類法會回 `taxonomy_not_allowed`，訊息列出可用的分類法。
- `term-seo-get` 的 `rank_math_metabox: false` 表示 Rank Math 後台沒有顯示這個分類法的 SEO 欄位；寫進去的值前台照樣會用，只是編輯畫面看不到。
- 標題、描述、焦點關鍵字的規則與文章相同（變數寫法、長度、純文字）。
- `robots` 只收 `index`、`noindex`、`follow`、`nofollow`、`noarchive`、`noimageindex`、`nosnippet`，不能同時有相反的值；要回到分類法模板或全站設定用 `reset: ["robots"]`。
- `advanced_robots`（進階 robots）格式同文章：`{"max-snippet": 160, "max-video-preview": -1, "max-image-preview": "large"}`，只送要設的鍵；`-1`＝不限，`max-snippet: 0`＝不顯示摘要；`max-image-preview` 只能是 `none`、`standard`、`large`。要回到分類法模板或全站設定用 `reset: ["advanced_robots"]`。robots 有 `noindex` 或 `nosnippet` 時 Rank Math 不輸出進階 robots（工具會回 `advanced_robots` 警告）。
- `canonical_url` 只能是本站網址；要清掉用 `reset: ["canonical_url"]`。
- 改 robots、進階 robots 或 canonical 要 Rank Math「On-Page Advanced Settings」權限，而且一律開核准單（核准單列出每個欄位的「前 → 後」）。

## 作者彙整頁

- `author-seo-get` 給 `user_id`，回作者彙整頁的標題、描述、焦點關鍵字、麵包屑標題、robots、進階 robots、canonical；`source` 的 `template` 是 Rank Math「Titles & Meta → Authors」的作者彙整設定。不回 Email 等個資。
- 欄位規則與分類項目相同（長度、純文字、robots 與進階 robots 的寫法、`reset`）；canonical 沒設＝作者頁網址，麵包屑標題沒設＝顯示名稱。
- 要能編輯那位使用者（WordPress 的 edit_user），再加 Rank Math 權限：改標題、描述、焦點關鍵字、麵包屑標題要「On-Page General Settings」；改 robots、進階 robots、canonical 要「On-Page Advanced Settings」，而且一律開核准單。
- **Rank Math 的作者彙整關著時（Titles & Meta → Authors → Author Archives 停用）：讀可以，寫會被拒絕**（`author_archive_disabled`）。Rank Math 這時會把作者頁轉到首頁、也不顯示作者的 SEO 欄位，寫了前台用不到。`author-seo-get` 的 `author_archive.enabled` 與 `note` 會說明現況；要改請使用者先在 Rank Math 打開作者彙整。
- 作者的 SEO 欄位關著（Titles & Meta → Authors → Add SEO Controls）也會拒絕寫入（`author_metabox_off`），Rank Math 自己也不收。
- 這位使用者沒有已發布的文章時，WordPress 的作者彙整頁是 404：設定照樣可以寫，但前台要等有文章才看得到（`notes`、`no_posts` 警告會提醒）。
- 改 robots 或 canonical 後會清掉 Rank Math 作者 sitemap 的快取。

## 流程

1. 先 `post-seo-get`：看哪些欄位用模板、哪些已自訂，`rendered` 是展開變數後實際會出現在搜尋結果的文字。
2. 寫標題與描述：優先保留變數寫法（例 `%title% %sep% %sitename%`）。想回到全站模板用 `reset: ["title"]`，**不要把展開後的文字寫回去**——寫成固定文字後，之後改網站名稱或模板，這篇不會跟著變（工具會回 `frozen_template` 警告）。
3. 長度建議：標題 50–60 字元、描述 120–160 字元（中文約各一半）；上限是標題 120、描述 320 字。焦點關鍵字最多幾個照網站的 Rank Math（只有免費版是 5 個，PRO 是 100 個；超過會被擋下並說出上限），第一個是主關鍵字。
4. 只接受純文字：HTML 標籤會被拿掉，換行會變成空白。

## 社群分享（Facebook、X）

- 沒設的欄位前台會自動用別的：分享標題用 SEO 標題、分享描述用 SEO 描述、分享圖片用精選圖片（分類項目用全站預設分享圖）。只有想跟搜尋結果不一樣時才需要設。
- 圖片給媒體庫的圖片 ID（`media-list` 找）；建議 1200×630，太小會回 `small_image` 警告。
- X 預設沿用 Facebook 的標題、描述與圖片（`twitter_use_facebook` 沒設＝沿用）。要 X 用自己的值，一起送 `twitter_use_facebook: false`；只改 X 欄位而沒關掉沿用，工具會警告前台不會用。
- 卡片類型（`twitter_card_type`）只有文章有：`summary_large_image`＝大圖、`summary`＝小圖。
- 作者頁（`user_id`）：Facebook 的標題、描述、圖片前台會用。但作者頁的「X 是否沿用 Facebook」Rank Math 不看這位使用者的設定（讀的是頁面上文章的設定，通常是沿用），所以 X 自己的標題、描述、圖片前台多半不會用（工具會回 `author_page` 警告）。Rank Math 作者彙整關著時不能改作者頁的分享設定。
- 改完的分享內容，Facebook、LINE 這類平台有快取，可能要過一陣子或用平台的除錯工具重抓才會看到。

## 麵包屑標題、基石內容、主要分類

- `breadcrumb_title`：麵包屑上顯示的名稱，沒設＝文章標題（分類項目＝項目名稱）。標題很長時可以設短一點。
- `pillar_content: true`：標為基石內容，Rank Math 的內部連結建議會優先推薦這篇。
- `primary_terms`：一篇掛了好幾個分類時，指定哪一個是主要的，例 `{"category": 12}`、商品 `{"product_cat": 30}`。只能選這篇已經掛的項目（先用 `terms-assign` 掛上）；`0` 清除。`post-seo-get` 的 `primary_terms` 會列出每個可選的分類法目前的主要項目、這篇掛了哪些、Rank Math 麵包屑與網址用不用這個分類法（`used_by_rank_math`）。網址含分類（例 `/%category%/%postname%/`）時，換主要分類會改網址。
- 可選的分類法照 Rank Math 編輯畫面：這個文章類型的階層式分類法（自訂文章類型的自訂分類法也算），加上 Rank Math →「Titles & Meta」→ 該文章類型的「Primary Taxonomy」設定的那個。`used_by_rank_math` 只有「Primary Taxonomy」設定的那個是 true；設成「None」時全部是 false（Rank Math 不用主要分類）。

## SEO 分數

- `post-seo-get` 的 `seo_score` 是 Rank Math 編輯畫面算出來的 SEO 分數（0–100）；沒算過是 `null`。
- 唯讀：分數是在 Rank Math 編輯畫面儲存時算的，用 MCP 改標題、描述、內容不會重算；要新分數請使用者在編輯畫面打開這篇再儲存。分數只是參考，不要為了分數改寫真實內容。

## 結構化資料

- 改既有條目：給 `meta_id`，`data` 裡的欄位覆蓋原值；`metadata` 只能改 `title`、`isPrimary`；不能改 `@type`。
- 新增內建類型：不給 `meta_id`，給 `type`。可用的類型照 Rank Math 免費版的結構化資料模板：
  - 文章：`Article`、`BlogPosting`、`NewsArticle`
  - 活動：`Event`，以及子類型 `BusinessEvent`、`ChildrensEvent`、`ComedyEvent`、`DanceEvent`、`DeliveryEvent`、`EducationEvent`、`ExhibitionEvent`、`Festival`、`FoodEvent`、`LiteraryEvent`、`MusicEvent`、`PublicationEvent`、`SaleEvent`、`ScreeningEvent`、`SocialEvent`、`SportsEvent`、`TheaterEvent`、`VisualArtsEvent`
  - 其他：`Book`、`Course`、`JobPosting`、`MusicGroup`、`MusicAlbum`、`Person`、`Product`、`Recipe`、`Restaurant`、`Service`、`SoftwareApplication`、`VideoObject`
  - 舊版就有的：`FAQPage`、`LocalBusiness`
- 新增時少了 Rank Math 模板標成必填的欄位（例 Book 的 `name`、`url`，Event 的 `name`、`startDate`，JobPosting 的 `title`）會回 `missing_fields` 警告；照樣寫入，但搜尋引擎可能不認。欄位可以用 Rank Math 變數（例 `%seo_title%`、`%date(Y-m-d)%`）。
- 不收自訂 JSON-LD；商品（WooCommerce、EDD）的結構化資料由 Rank Math 從商品資料自動產生，不用新增。
- 同一篇只能有一個主要（`isPrimary`）條目；要換主要的，先把原本那筆改成 false。
- FAQ 的問答要與頁面上真的內容一致（`mainEntity` 是陣列，每筆 `{"@type":"Question","name":"問題","acceptedAnswer":{"@type":"Answer","text":"回答"}}`）。
- 這篇沒有自訂條目時，前台用的是 Rank Math 全站設定的預設類型；新增一筆會改變輸出。

### FAQ、HowTo 區塊

Rank Math 免費版的 HowTo（與 FAQ 區塊）不是結構化資料條目，而是內容裡的區塊：區塊屬性會產生 JSON-LD。`post-schema-update` 給 `type: "HowTo"` 會回 `schema_block_type` 並請你改用區塊。`post-schema-get` 的 `blocks` 列出內容裡的這兩種區塊與會輸出幾題／幾步。

- 用 `block-insert` 插入（先 `blocks-get` 拿 `content_hash`）；改內容用 `block-update`。
- 只有最上層，或放在 `core/group`、`core/columns`、`core/column` 裡的區塊才會輸出 JSON-LD；放在其他容器裡 Rank Math 不會輸出。
- FAQ 區塊：屬性 `questions` 每題 `{"id","title","content","visible"}`；有問題、有回答、`visible: true` 的才輸出。區塊 HTML 要跟屬性一致：

```html
<!-- wp:rank-math/faq-block {"questions":[{"id":"faq-q-1","title":"問題","content":"回答","visible":true}]} -->
<div class="wp-block-rank-math-faq-block"><div class="rank-math-faq-item"><h3 class="rank-math-question">問題</h3><div class="rank-math-answer">回答</div></div></div>
<!-- /wp:rank-math/faq-block -->
```

- HowTo 區塊：屬性 `steps` 每步 `{"id","title","content","visible"}`，另可給 `description`；`visible: true` 的才輸出：

```html
<!-- wp:rank-math/howto-block {"description":"說明","steps":[{"id":"howto-step-1","title":"步驟一","content":"先做這個","visible":true}]} -->
<div class="wp-block-rank-math-howto-block"><div class="rank-math-howto-step"><h3 class="rank-math-howto-title">步驟一</h3><div class="rank-math-howto-content">先做這個</div></div></div>
<!-- /wp:rank-math/howto-block -->
```

- 一篇已經有 FAQ 區塊時，不要再新增 `FAQPage` 條目，同一篇會出現兩份 FAQ。

### 刪除一筆

- `post-schema-delete` 給 `post-schema-get` 的 `meta_id` 與 `hash`；只刪這篇的那一筆，其他筆不動；別篇的 `meta_id` 會回 `schema_not_found`。
- 破壞性操作，永遠開核准單（列出要刪的類型、標題與欄位）；刪了不能復原。
- 照 Rank Math 後台的刪法：同時清掉那筆的 shortcut，並把這篇的 `rank_math_rich_snippet` 設成 `off`。刪光後前台**不會**回到全站預設類型；要再輸出就新增一筆。刪掉主要的那筆會回 `isPrimary` 警告，刪掉最後一筆會回 `no_schema` 警告。
- 內容裡的 FAQ、HowTo 區塊不是用這支刪，用區塊工具。

## 索引與 canonical

- `robots`：`index`／`noindex`、`follow`／`nofollow`，可加 `noarchive`、`noimageindex`、`nosnippet`；`[]` 回到全站設定。
- `noindex` 會讓頁面從搜尋引擎消失，恢復要等重新收錄。不要對首頁、商品頁、主要服務頁設 `noindex`；首頁會直接被拒絕。
- `canonical_url` 只能是本站網址；空字串＝清除。指向別頁會把這頁的排名轉過去。
- 綁定帳號要有 Rank Math「On-Page Advanced Settings」權限（編輯通常沒有）。

## 多語站

Rank Math 存的是原文；各語言的 SEO 文字在翻譯外掛的字典裡，改原文不會自動改譯文。

## 常見回覆與處理

| 回覆 | 意思 | 你要做的 |
|---|---|---|
| `content_changed` | 讀過之後被改了（或 `expected_hash` 不對） | 重新呼叫對應的讀取工具（`post-seo-get`、`post-schema-get`、`term-seo-get`、`author-seo-get`、`social-get`）拿新的 `hash` |
| `taxonomy_not_allowed` | 分類法不存在、前台不公開或不開放 | 照訊息列出的可用分類法改；Rank Math 沒顯示 SEO 欄位的分類法請使用者先在 Rank Math 打開 |
| `author_archive_disabled` | Rank Math 作者彙整關著 | 讀可以；要改請使用者先在 Rank Math 打開作者彙整 |
| `author_metabox_off` | Rank Math 作者 SEO 欄位關著 | 請使用者在 Rank Math 打開「Add SEO Controls」 |
| `user_not_found` | 找不到這位使用者 | 用 `users-list` 找 ID |
| `schema_type` | 不支援這個新增類型 | 照「結構化資料」列的類型；要改既有的給 `meta_id` |
| `schema_block_type` | HowTo 是區塊不是條目 | 用 `block-insert` 插 HowTo 區塊 |
| `schema_not_found` | 這篇沒有這個 `meta_id` | 重新 `post-schema-get` |
| `missing_fields`（警告） | 少了 Rank Math 模板的必填欄位 | 補上欄位 |
| `readback_failed` | 寫入後讀回不一致，已還原 | 可能有其他外掛改寫，告訴使用者 |
| `frozen_template`（警告） | 送來的值等於模板展開結果 | 改用 `reset` |
| `too_long`（警告） | 超過建議長度 | 縮短 |
| `not_writable_status` | 文章狀態不能改（例 垃圾桶） | 告訴使用者 |
| `not_a_post` | 不是 WordPress 文章（例 YS CART 商品不是文章時） | 這類內容不適用 |
| 核准單號 | 要管理員核准 | 告訴使用者單號，核准後用相同參數加 `_ys_approval_id` 重送 |
