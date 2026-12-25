# YS MCP：文章批次匯入（posts-import）

用 `posts-import` 一次匯入最多 20 篇文章或自訂類型的內容，取代 WP All Import 匯文章。標題、內文、摘要、代稱、狀態、日期、作者、分類、主圖、內文圖片、自訂欄位、Rank Math 在同一列一起寫。

## 流程

1. 把來源資料（試算表、CSV、舊站匯出）整理成 `rows`，每列一篇。每列都給 `import_key`（來源的唯一編號，例：原站文章 ID、原網址）。
2. 先呼叫 `posts-import-preview`（參數跟 `posts-import` 一樣，不寫入）：看每列是新建、更新還是略過，分類哪些會新建，要下載哪些圖，有沒有錯誤，整批要不要核准。
3. 有錯誤先改：**任何一列驗證不過，整批都不執行**（也不開核准單）。錯誤訊息開頭是「第 N 列：」。
4. 呼叫 `posts-import`。全部是草稿、待審就照授權直接執行；有列要發佈、排程、私密，或改到已上線的文章，這一批要管理員核准（核准後用同樣參數加 `_ys_approval_id` 重送）。
5. 看結果的 `status`：
   - `ok`：全部完成。
   - `partial`：有列失敗（`results[].status=failed`，看 `error`），或時間預算用完（`complete=false`、`next_index`）。
6. 時間預算用完時，把 `rows` 從 `next_index` 起的列再送一次（同樣的 `match_by`、`on_existing`）。已建好的列用 `import_key` 會對到，不會重複建立。

一次超過 20 篇就分批，每批 20 列。整個請求最多 1 MB，內文很長時減少每批的列數。

## 選項

| 參數 | 預設 | 說明 |
|------|------|------|
| `match_by` | `import_key` | 怎麼找既有文章：`import_key`（存在 meta `_ys_mcp_import_key`；**同一個類型裡唯一**，垃圾桶裡的不算，大小寫有分）、`slug`（同類型的網址代稱）、`id`（只能改既有的）。 |
| `on_existing` | `skip` | 找到既有文章時：`skip` 略過；`update` 只改這一列有給的欄位，沒給的不動。 |
| `create_missing_terms` | `false` | `true`＝找不到的分類、標籤自動新建（要有管理分類的權限）。 |
| `time_budget_seconds` | `20` | 這次最多花幾秒（2～40）。主要花在下載圖片。主機的 PHP 執行時間有上限時，再壓到上限減 15 秒以內。 |

`import_key` 用沒有給 `post_type` 的列時當成 `post` 找；匯入頁面或自訂類型要一起給 `post_type`。同一批裡同一個類型的 `import_key` 只能出現一次。

比對到的文章目前帳號不能編輯（例：作者帳號比對到別人的文章）時，不管 `skip` 還是 `update`，那一列都是錯誤「比對到的文章找不到或沒有權限」，不會回那一篇的 ID、標題、狀態或連結。

## 列的格式

| 欄位 | 說明 |
|------|------|
| `post_type` | `post`（預設）、`page` 或開放的自訂類型。 |
| `import_key` | 來源的唯一編號。`match_by=import_key` 時必填；用其他比對方式時也可以給（會存起來，之後可以改用 import_key 比對）。 |
| `id` | `match_by=id` 時要改的文章 ID。 |
| `title` | 標題，新建必填。 |
| `slug` | 網址代稱；`match_by=slug` 時必填。 |
| `content` | 內文：區塊編輯器 HTML 或一般 HTML。檢查同 `post-create`：不安全的 HTML（script、on* 事件屬性、javascript: 網址…）拒收。 |
| `download_content_images` | `true`＝把內文裡外部網站的 `<img>` 下載到媒體庫並換成本站網址。 |
| `excerpt` | 摘要。 |
| `status` | `draft`（新建預設）、`pending`、`publish`、`future`、`private`。更新沒給＝不變。 |
| `date` | 發佈時間，網站時區 `YYYY-MM-DD HH:MM:SS`；`future` 必填。 |
| `author` | 使用者 ID；有「列出使用者」權限（`list_users`，通常是管理員）的帳號也可以給登入帳號或 Email。設成別人要有「編輯別人的文章」權限；作者本身要能編輯這個類型。沒給＝新建用綁定帳號、更新不變。 |
| `taxonomies` | `{分類法: [項目…]}`，見下節。 |
| `featured_image` | 主圖：`{ "url": "https://…" }` 下載，或 `{ "attachment_id": 123 }`（`0`＝移除）；可加 `alt`、`title`。 |
| `fields` | 自訂欄位 `{欄位名: 值}`（ACF、JetEngine、已註冊的 meta、網站管理員開放的欄位）。欄位名與格式先用 `fields-schema` 查。 |
| `rank_math` | Rank Math SEO，見下節。 |
| `expected_hash` | 選填：`posts-import-preview` 回的 `hash`。預覽之後文章被別人改過就拒絕這一批。 |

## 分類（taxonomies）

- 項目可以是 ID、名稱，或階層式分類法的路徑 `"父 > 子 > 孫"`（例 `"新聞 > 國際"`）。名稱比對不分大小寫，也認代稱。
- 給了的分類法**整份取代**；`[]` 清空；沒給的分類法不動。
- 找不到的項目：`create_missing_terms: true` 時新建（路徑缺哪幾層就建哪幾層），否則是錯誤。
- 標籤（`post_tag`）不是階層式，直接給名稱，不能用 `>`。
- 分類法要掛在這一列的類型上；可寫的分類法同 `terms-assign`。

## 圖片

- 下載走跟 `media-sideload` 一樣的安全檢查：只收 http／https、標準埠，內部網路、保留位址、雲端 metadata 位址一律擋；只收圖片；大小有上限。
- 同一個網址只下載一次：同一批裡重複的網址沿用；之前的批次下載過的（附件記了來源網址）也沿用，重送不會重複下載。
- **主圖**下載失敗，這一列算失敗（整列還原）。
- **內文圖片**每列最多 10 張（不同網址）；下載失敗或被擋的保留原網址、回警告，文章照樣寫入。換過網址的 `<img>` 會拿掉 `srcset`、`sizes`（原本指向外站的其他尺寸）。本站的圖片不動。
- 換網址只換「整個值就是那張圖的網址」的地方：`src`、`href`、`srcset` 裡的網址，以及區塊設定（例 Cover 區塊的背景圖網址）。內文文字裡提到的網址、比它長的其他網址不會被改。
- 新下載的圖片會附加到這篇文章。

## Rank Math（rank_math）

Rank Math 有啟用才寫；沒啟用回警告、其他欄位照常匯入。寫入用 Rank Math 工具包同一套檢查（長度、純文字、讀回核對）。**空字串、空陣列＝這一欄不改**（匯入資料常有空欄位）。要清掉 Rank Math 欄位請用 `rankmath-post-seo-update` 的 `reset`。

| 欄位 | 說明 |
|------|------|
| `title`、`description` | SEO 標題（≤120 字）、描述（≤320 字），可用 `%title%`、`%sep%`、`%sitename%`。 |
| `focus_keyword` | 逗號分隔的字串或陣列，第一個是主關鍵字。最多幾個照網站的 Rank Math（只有免費版是 5 個，PRO 是 100 個）。 |
| `primary_terms` | 主要分類 `{分類法: ID 或路徑}`，要在這一列的 `taxonomies` 裡（或更新時已經掛在這篇）。 |
| `pillar_content` | 基石內容。 |
| `robots`、`canonical_url` | 例 `["noindex","follow"]`；canonical 只能是本站網址。noindex 會讓這篇從搜尋引擎消失（預覽有警告）。 |
| `facebook_*`、`twitter_*` | 社群分享標題、描述、圖片（媒體 ID）、X 卡片類型。 |

權限：標題描述類要 Rank Math 的「一般設定」權限，robots／canonical 要「進階」，社群要「社群」權限。

## 核准

- 要核准：任何一列（略過的不算）寫成 `publish`、`future`、`private`，或改到目前是發佈、排程、私密的文章。
- 不用核准（照授權）：全部是新建草稿、待審，或只改草稿、待審的文章。
- 內文有「允許原始 HTML」範圍內的原始 HTML 時一律要核准（同 `post-create`）。
- 核准單每列寫明狀態、標題、分類、主圖、Rank Math、自訂欄位的「舊值 → 新值」。
- 破壞性操作（一定要核准、只有網站管理員能核准，草稿也一樣）：任何一列的 `fields` 會清空既有文章原本有值的欄位，或讓清單類欄位（repeater、彈性內容、相簿、關聯、多選、陣列型 meta）項目變少。判斷跟 `fields-update` 同一套；預覽工具每列的 `clears_fields` 會列出這些欄位。Rank Math（包括 robots 改成 `noindex`）不算破壞性。
- 核准綁的是比對結果：核准單記下每列當時是新建、略過還是更新哪一篇（含那篇的修改時間），更新的列另外記下這一列會動到的現值（作者、分類、主圖、Rank Math、匯入鍵、自訂欄位）和會清空的欄位。核准之後比對結果或這些現值變了（例：核准「slug x 新建並發佈」後，先建了一篇 slug x 的文章再重送；要更新的那篇在核准後被改過；只改了自訂欄位的值；核准時不會清空、現在會清空或縮短某個欄位），整批中止、什麼都不寫，回 `ys_mcp_import_approval_changed`。先用 `posts-import-preview` 重新預覽，再送一次（會開新的核准單）。
- 建議：先全部匯成草稿檢查，再一次發佈（用 `on_existing: update`、只給 `import_key` 和 `status: publish`）。
- 要發佈、排程、私密的列：先存成草稿，分類、主圖、Rank Math、自訂欄位都寫完，最後才改成那個狀態（發佈時通知、社群自動貼文這類外掛看到的是完整的文章）。更新已上線的文章時沿用原狀態寫入，狀態有改的話也是最後才改。

## 失敗與還原

- 驗證錯誤（任何一列）：整批不執行，什麼都沒寫。
- 執行時某一列失敗（例：主圖下載失敗、寫入被其他外掛擋下）：這一列還原——新建的整篇刪掉；更新的放回原本的標題、內文、狀態、分類、主圖、Rank Math、自訂欄位；這一列新下載的圖片與新建的分類刪掉。其他列照常。
- 每一列都失敗時整個呼叫回錯誤（都已還原）。
- 時間用完：正在處理的那一列還原、標「未處理」，它和後面的列等下一次呼叫。
- 同一個網站一次只跑一批 `posts-import`；另一批在跑時回 `ys_mcp_import_busy`，等幾秒再送。
- 拿到匯入鎖之後會重新檢查一次；跟檢查、核准時看到的不一樣（例：等鎖的時候另一個請求剛建了同一篇、某篇被改成已發佈），整批中止、什麼都不寫，回 `ys_mcp_import_changed`。先重新預覽再送。
- 程序中途被中斷（逾時、記憶體不足）：新建的文章在建立當下就帶著匯入鍵和「寫到一半」的標記，這一批也記下是哪一篇、建立與最後修改的時間；整列寫完才拿掉。重送時，標記核對得過（網站簽過的標記、這一批記的就是這一篇、中斷之後沒有人改過）的那篇當成不存在，拿到匯入鎖後先移到垃圾桶（不會永久刪除；網站關掉垃圾桶時不動），這一列重新建立，不會重複、也不會把半成品當成已存在而略過；回傳的 `cleaned_partial` 列出移到垃圾桶的文章。只清這次匯入的文章類型。核對不過的標記（不是匯入寫的、中斷之後被改過、記錄已經過期）和已經改成發佈、排程、私密之後才中斷的，只拿掉標記，文章不動，照一般已存在的文章處理。

## WP All Import 欄位對照

| WP All Import | posts-import |
|---------------|--------------|
| Unique Identifier（唯一識別） | `import_key`（`match_by: import_key`） |
| Title | `title` |
| Content | `content` |
| Excerpt | `excerpt` |
| Post Status | `status` |
| Post Dates | `date` |
| Slug | `slug` |
| Author | `author` |
| Taxonomies, Categories, Tags（含「父 > 子」階層） | `taxonomies`（`create_missing_terms` 對應「找不到時新建」） |
| Images → Featured image（下載） | `featured_image.url`（`alt` 對應 Alt Text） |
| Images → 下載內文裡的圖片 | `download_content_images: true` |
| Custom Fields | `fields` |
| `rank_math_focus_keyword` 等 Rank Math 自訂欄位 | `rank_math.focus_keyword`、`rank_math.title`、`rank_math.description`… |
| Record Matching → Update existing / Skip | `on_existing: update` / `skip` |
| Choose which data to update（只更新部分欄位） | `on_existing: update` 時只送要改的欄位 |

WP All Import 的「刪除來源檔裡沒有的文章」不提供；要刪請用 `post-trash`。

## 範例

```json
{
  "match_by": "import_key",
  "on_existing": "skip",
  "create_missing_terms": true,
  "rows": [
    {
      "import_key": "source-1024",
      "title": "第一篇文章",
      "content": "<!-- wp:paragraph --><p>內文…</p><!-- /wp:paragraph --><!-- wp:image --><figure class=\"wp-block-image\"><img src=\"https://example.com/a.jpg\" alt=\"\"/></figure><!-- /wp:image -->",
      "download_content_images": true,
      "status": "draft",
      "taxonomies": { "category": ["新聞 > 國際"], "post_tag": ["AI", "WordPress"] },
      "featured_image": { "url": "https://example.com/cover.jpg", "alt": "封面" },
      "rank_math": { "focus_keyword": "AI 新聞, 國際新聞", "title": "%title% %sep% %sitename%", "primary_terms": { "category": "新聞 > 國際" } }
    }
  ]
}
```

結果的 `results[]` 每列有 `status`（`created`、`updated`、`skipped`、`failed`、`not_processed`）、`post_id`、`link`、`warnings`、失敗時的 `error`，以及下載圖片的統計。
