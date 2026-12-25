# YS MCP：WooCommerce 批次上架與匯入

> 取代 WooCommerce 內建 CSV 匯入、WebToffee、WP All Import。商品觀念（類型、變體、價格、庫存）先讀 `woocommerce-basics`；單一商品的小改用 `woocommerce` 的工具。

## 選哪個工具

| 情況 | 工具 |
|------|------|
| AI 手上有資料（對話、網頁、表格內容），一批 50 個以內 | `woocommerce-products-import-preview` → `woocommerce-products-import` |
| 使用者有 CSV 檔（WooCommerce 匯出、WebToffee 匯出、自己的表格），可以到 5000 列 | `woocommerce-products-import-file`（先 `dry_run`）→ `woocommerce-import-job-get` |
| 只改上下架或移到垃圾桶 | `woocommerce-products-bulk-status`（最多 200 個） |

超過 50 個商品又沒有檔案：分批送，每批 50 列（可變商品的變體合計一批最多 300 個）。

## 列格式（rows 的每一列＝一個商品）

- 基本：`type`（simple、variable、external、grouped；新增時預設 simple，既有商品不能改類型）、`name`、`slug`、`status`（新增預設 draft）、`catalog_visibility`、`featured`、`description`、`short_description`、`purchase_note`、`menu_order`、`reviews_allowed`。
- 識別：`sku`、`global_unique_id`（GTIN／EAN／UPC／ISBN）、`import_key`（自訂匯入鍵，例：來源網址）、`id`。
- 價格：`regular_price`、`sale_price`（金額字串，例 `"1200"`）、`sale_from`、`sale_to`（`YYYY-MM-DD`；開始＝當天 00:00、結束＝當天 23:59:59）、`tax_status`、`tax_class`。
- 庫存：`manage_stock`、`stock_quantity`（要 `manage_stock: true`）、`stock_status`、`backorders`、`low_stock_amount`、`sold_individually`。
- 運送：`weight`、`dimensions { length, width, height }`、`shipping_class`（代稱或名稱，不會自動新增）、`virtual`、`downloadable`。
- 分類：`categories`、`tags`、`brands`：term id 或名稱，分類可以寫路徑 `"服飾 > 上衣"`。找不到預設是錯誤（會列出名稱相近的）；`create_missing_terms: true` 才自動新增（路徑缺的層一起建）。整份取代。
- 屬性：`attributes: [ { name, options, visible, variation, global } ]`。全域屬性用 `pa_` 開頭的代稱（例 `pa_color`）或給 `global: true`；全域屬性本身不會自動建立（請先在後台 商品 → 屬性 新增），選項可以用 `create_missing_terms` 新增。
- 變體（可變商品）：`variations: [ { attributes: { 顏色: "紅" }, sku, regular_price, stock_quantity, image, enabled, fields… } ]`。既有變體依 id → sku → 屬性組合對應；對不到的新增；**沒列到的既有變體不動**（不會刪）。`default_attributes` 設預設選項。
- 關聯：`upsell_skus`、`cross_sell_skus`、`grouped_skus`（組合商品的子商品）：SKU 或 `id:商品ID`；可以指到同一批後面才建的 SKU。
- 外部商品：`external_url`、`button_text`。
- 圖片：`images: [ { url | attachment_id, alt, title } ]`，第一張是主圖；變體用 `image`。網址在背景下載（同一個網址下載過就重用）；已上架商品的舊圖會留到新圖下載完才換。
- 自訂欄位：`fields { 名稱: 值 }`（欄位層：已註冊的 meta、模組宣告、ACF、JetEngine）。名稱用 `fields-schema`（`object_type=post`、`subtype=product`；變體用 `product_variation`）查。模組宣告的 compute 算出的價格會一起套到商品上；這一列自己也給了價格、而且跟算出的不一樣時，照 `on_price_conflict` 處理（見下面）。
- SEO：`rank_math { title, description, focus_keywords, robots, advanced_robots, canonical_url, primary_category, breadcrumb_title, pillar_content, facebook_*, twitter_*, rich_snippet, schema }`（規則同 `rankmath`；Rank Math 沒啟用時略過並警告）。
  - `rich_snippet`：Rank Math 的 Schema 類型舊欄（`off`、`product`、`article`…，照網站上 Rank Math 的選項）。
  - `schema`：Rank Math 的結構化資料，`{ "WooCommerceProduct": { "@type": "WooCommerceProduct", "metadata": { … }, … } }` 或 schema 物件的陣列；每個要有 `@type` 與 `metadata`（Rank Math 匯出的格式）。照 Rank Math 的存法清理後存成 `rank_math_schema_<類型>`，同類型既有的整個換掉；類型給 `null` 刪掉那個類型，整個 `schema: null` 刪掉這個商品所有 Rank Math schema。核准單逐個類型列出前 → 後。需要 Rank Math 的「Schema」編輯權限。

## 比對與只更新部分欄位

- `match_by`：`sku`（預設）、`id`、`global_unique_id`、`import_key`。比對值是空的列一律新增（重複匯入會建出重複商品，所以盡量給 SKU 或 import_key）。
- `on_existing`：`update`（預設）或 `skip`（只新增、不動既有的）。`on_missing`：`create`（預設）或 `skip`（只更新既有的）。
- `update_fields`：更新既有商品時只改這些欄位群（新增的商品不受影響）：`content`、`status`、`identifiers`、`price`、`inventory`、`shipping`、`taxonomies`、`attributes`、`variations`、`linked`、`external`、`images`、`fields`、`rank_math`。變體上的欄位照同一張表分群。
- `on_price_conflict`：這一列給了原價、特價，模組的計算也算出價格，兩邊不一樣時照哪一邊（數值相同、只是寫法不同的 `1740` 與 `1740.00` 不算不一樣）：
  - `error`（預設）：那一列不合格，訊息列出兩邊各是多少。
  - `row`：照這一列（檔案）給的，算出的價格不套；自訂欄位照存。原價與特價都空白的列等於沒給價格，照算出的寫。`update_fields` 沒有 `price` 時，售價完全不動（這一列有沒有給價格都一樣）。
  - `computed`：照算出的，那一列附註原本給的是多少。
  - 看不出要照哪一邊就先問使用者。使用者拿原本用別的外掛匯入的檔案來、要照檔案上的價格賣，用 `row`。選了 `row` 或 `computed`，核准單會寫出來。
- 選填樂觀鎖：列裡帶 `expected_modified`（`product-get` 的 `date_modified`），商品之後被改過就不寫那一列。

## 核准

- `products-import`：任何一列會變成上架（publish、private）或改到已上架（含排程）的商品 → 這一批算破壞性操作，要核准，而且**只有網站管理員能核准**（不是網站管理員的人在「連線 AI 助理 → 我的核准單」按核准會被拒，請他轉告網站管理員到「MCP 主控台 → 核准單」核准）；只建或改草稿、待審 → 直接執行。
- 要核准時（或管理員把授權設成要核准）**有任何一列不合格就不開單**：先用 preview 修到沒有錯誤。不用核准時，不合格的列回錯誤、其他列照寫。
- 核准單綁的不只是參數，也記下預覽時每列的比對結果（新增或更新、更新哪個商品與變體、那時的修改時間）。核准後執行時重新比對，哪一列對不上（商品在核准後被改過、刪掉，或有別的商品用了同一個 SKU）那一列就不寫、回「核准之後這一列比對到的商品變了…請重新預覽並送核准」，其他列照寫。
- 每列各自成敗：一列寫到一半失敗會整列退回（只退回這一列真的改過的欄位：商品、變體、分類、欄位、SEO 回到原樣，新建的刪掉；同時間顧客下單扣的庫存不會被蓋回去），不影響其他列。程序在寫一列時被中斷（逾時、記憶體不足），新建到一半的商品帶著簽過的標記、工作也記下它；下次匯入前核對（標記、工作、建立時間都對，而且之後沒被人改過）通過的移到**垃圾桶**（不會永久刪除），沒通過的只拿掉標記、商品留著；改到一半的既有商品不會自動退回，結果會標失敗並請你檢查那個商品。
- `products-import-file` 的正式執行一律要核准，而且只有網站管理員能核准（`dry_run` 不用）。背景執行時同樣逐列比對核准時的結果，對不上的列標失敗不寫。
- `products-bulk-status`：改成上架（publish）、私人（private），或任何一個商品原本是上架、私人、排程 → 一定要核准，而且只有網站管理員能核准（授權設成自動也一樣，不能用「先建草稿、再批次上架」繞過）；只在草稿、待審、垃圾桶之間改 → 照授權設定（預設要核准）。

## CSV 檔匯入

1. 檔案放進媒體庫（`attachment_id`）或給網址（`url`，只收公開網址）。編碼預設自動判斷（UTF-8，不是就當 Big5）。
   - 最簡單的做法：請使用者在後台「媒體 → 新增媒體檔案」上傳 CSV，你用 `media-list`（`search` 給檔名，或 `mime_type: "text/csv"`）找到 ID。你手上就有檔案內容、而且小於約 750 KB 時，也可以用 `media-upload` 送。
   - 媒體庫的檔案有公開網址。檔案裡有成本、進價這類資料時，匯入完成後提醒使用者到媒體庫把 CSV 刪掉。
2. `dry_run: true`：回 `total_rows`（變體併進父商品之後的商品數）、`file_hash`、認得與略過的欄、整個檔案的預估（建立／更新／略過）、前 20 列的解析結果與前 → 後。**先把略過的欄與錯誤告訴使用者。**
3. 正式執行：同樣的參數拿掉 `dry_run`，加 `expected_rows` 與 `file_hash` → 核准 → 回 `job_id`，在背景分段執行。前 20 列以外的列在執行時才逐列驗證，不合格的略過並記在結果裡。
4. `woocommerce-import-job-get`：`status`（queued、running、done、cancelled、failed）、`progress`、圖片下載進度與失敗原因、每列結果。結果用 `cursor` 分頁，預設只列有錯誤或警告的列（`only: all` 列全部）；`next_cursor` 是 null 就到底了。圖片全部下載完工作才是 done（寫完、圖片也都處理完但狀態還沒變的，會顯示「收尾中」，由背景工作改成 done）。
5. 要停：`woocommerce-import-job-cancel`（已寫好的商品留著）。

- 每列結果與錯誤訊息的「第 N 行」是檔案裡的實體行號（儲存格裡有換行時，一筆資料會佔好幾行，算的是那筆資料開始的那一行），用文字編輯器打開就對得上。
- 背景工作記著建立它的 AI 助理：那個助理被撤銷、停用或過期，工作在下一段開始時自動取消，結果裡寫原因。
- 工作紀錄存在 YS MCP 自己的資料表（不放 WordPress 選項表），完成 7 天後清掉。

空白儲存格預設＝不改（`empty_cells: clear` 才清掉）；數字、價格、日期欄寫 `null` 也當空白。狀態欄收代碼（`publish`）與中英文標籤（`已發佈`、`草稿`、`待審`、`私人`、`Published`…）。可下載檔案的欄不支援。

檔案裡有 ID 欄用 `match_by: "id"`，有 SKU 用 `sku`。**兩個都沒有的列每次匯入都會新增一個商品**，同一個檔案不要匯入第二次。

焦點關鍵字比網站的上限多時（只有 Rank Math 免費版是 5 個，PRO 是 100 個），從檔案來的照檔案存、附警告；你直接送的列（`products-import`）超過上限會被擋下。

### format: woocommerce（WooCommerce 內建匯出）

欄名英文或網站語系的翻譯都認得。`Type`（`variation` 列用 `Parent` 掛到父商品：`id:123` 或父商品 SKU）、`Published`（1 上架、0 草稿、-1 私人）、`In stock?`、`Stock`（空白＝不管理庫存）、`Categories`（逗號分隔，`父 > 子`，名稱裡的逗號寫 `\,`）、`Images`（逗號分隔網址；本站媒體庫的網址直接用原附件）、`Attribute N name／value(s)／visible／global／default`、`Upsells`、`Cross-sells`、`Grouped products`、`Brands`、`Meta: 欄位`。

### format: webtoffee（WebToffee 匯出）

`post_title`、`post_status`、`post_content`、`post_excerpt`、`sku`、`regular_price`、`stock`…；`tax:product_cat`／`tax:product_tag`／`tax:product_brand`（`|` 分隔，`父 > 子`）、`tax:product_type`（`variation` 列用 `parent_sku` 或 `post_parent` 掛到父商品）、`tax:product_visibility`；`attribute:pa_color`（選項 `|` 分隔）、`attribute_data:pa_color`（`位置|顯示|用於變體`）、`attribute_default:`；變體的 `meta:attribute_pa_color`；`images`（`網址 ! alt : 文字 ! title : 文字 | 下一張`；本站媒體庫的網址直接用原附件；網址沒有檔名時，例如圖片主機的 `…/public`，英數標題會當檔名）；`meta:欄位`。

### format: custom（自己的表格）

`mapping: { "欄名": "列格式欄位" }`，例：

```json
{ "format": "custom", "list_separator": "|", "match_by": "sku",
  "mapping": { "商品編號": "sku", "品名": "name", "售價": "regular_price", "分類": "categories",
               "圖片": "images", "原幣價格": "fields.source_price", "SEO標題": "rank_math.title",
               "顏色": "attribute.顏色", "父商品": "parent", "備註": "skip" } }
```

有 `parent`（父商品 SKU 或 `id:ID`）的列是變體，`attribute.名稱` 在變體列是值、在商品列是選項清單。

### meta 欄的去向（woocommerce 與 webtoffee 格式）

- `rank_math_*` → `rank_math`：`rank_math_rich_snippet` → `rich_snippet`，`rank_math_schema_<類型>`（例 `rank_math_schema_WooCommerceProduct`，儲存格是 Rank Math 匯出的 PHP 序列化或 JSON）→ `schema.<類型>`，驗證型別後照 Rank Math 的存法寫入（Rank Math 自己算的分數、OG 圖、`rank_math_shortcode_schema_*` 等略過）。
- 欄位層認得的 → `fields`：用欄位實際存的 meta key 比對（`fields-schema` 每個欄位的 `storage`），不是用欄位名稱，換成欄位名稱寫入。
- ACF 依商品分類或類型才出現的欄位群組：新商品看不到，逐列照這個商品（與這一列預計的分類、類型）再比對一次。
- `_ys_mcp_import_key` → `import_key`。
- 其他略過並警告：要匯入請先把它註冊成 `show_in_rest` 的 meta，或在模組、ACF、JetEngine 宣告。

## 匯出 → 改價 → 匯回（價格更新範本）

1. 使用者在後台用 WooCommerce 匯出（或 WebToffee）只勾 ID、SKU、價格欄，改好價格存成 CSV。
2. `products-import-file`：`match_by: "sku"`（或 `id`）、`on_missing: "skip"`、`update_fields: ["price"]`、`dry_run: true` → 看前 → 後與預估。
3. 正式執行（改到已上架的商品，要核准）→ `import-job-get` 查結果。

不用檔案的話，AI 直接用 `products-import` 一次 50 列：`rows: [ { sku, regular_price, sale_price } ]` ＋ `update_fields: ["price"]`、`on_missing: "skip"`。

## 對照 WebToffee／WP All Import

| 那邊的設定 | 這裡 |
|------------|------|
| 用 ID／SKU 比對既有商品 | `match_by: id`／`sku` |
| 找到就略過（只新增） | `on_existing: skip` |
| 只更新、不新增 | `on_missing: skip` |
| Choose which data to update | `update_fields` |
| Unique identifier（WP All Import） | `import_key` ＋ `match_by: import_key` |
| 自動建立分類 | `create_missing_terms: true` |
| 下載圖片 | `images[].url`（背景下載） |
| 自訂欄位／ACF | `fields` |
| 價格照檔案寫，不管自訂欄位算出多少 | `on_price_conflict: "row"` |
| Rank Math 欄位 | `rank_math`（CSV 的 `meta:rank_math_*` 自動轉） |
| 排程匯入、Cron | 不提供：每次由 AI 或使用者觸發 |

## 常見回覆與處理

| 回覆說 | 怎麼做 |
|--------|--------|
| 「有 N 列不合格，這批要核准，所以整批不開單」 | 照 `details.rows` 修正，或拿掉那幾列再送 |
| 「核准之後這一列比對到的商品變了…」 | 商品在核准後被改過：重新預覽、把新的前 → 後給使用者看，再送核准 |
| 「上次處理這一列時程序中斷…」 | 那一列處理到一半被中斷：訊息會列出移到垃圾桶的半成品（沒列就是沒有留下寫到哪一步的紀錄）；更新的請用 `product-get` 檢查那個商品，再單獨重送那一列 |
| 「fields：這一列給的跟自訂欄位算出的不一樣…」 | 問使用者要照檔案的價格還是照計算的價格，加 `on_price_conflict: "row"` 或 `"computed"` 重送。不要自己改檔案裡的價格去湊 |
| 「找不到分類…（名稱相近：…）」 | 改成正確名稱，或加 `create_missing_terms: true`（先問使用者） |
| 「站上沒有全域屬性…」 | 請使用者先在後台新增屬性，或拿掉 `global` 當自訂屬性 |
| 「…已經被商品 #N 用了」 | SKU、GTIN、import_key 重複：換一個或改用比對更新 |
| 「file_hash 對不上」／「expected_rows 是…」 | 檔案換過了：重新 `dry_run` |
| 「找不到這個匯入工作」 | 工作過期（完成 7 天後清掉）或不是這個帳號建立的 |
