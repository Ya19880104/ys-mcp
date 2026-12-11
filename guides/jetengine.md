# YS MCP：JetEngine 工具包

網站裝了 JetEngine 並啟用時才有這組工具。用來讀寫 JetEngine 的**資料**：內容類型（CCT）的資料列、選項頁的值、關聯（Relations）的連結，以及文章、分類項目、使用者上的 meta box 欄位（走欄位層工具）。Query Builder 的查詢與 Listing 文件只能列出來看。

**不提供**改結構：建立或修改文章類型、分類法、meta box、內容類型、選項頁、關聯、查詢的設定，都請使用者在 JetEngine 後台操作。

## 工具

| 工具 | 風險 | 核准 | 用途 |
|------|------|------|------|
| `ys-mcp__jetengine-cct-list` | 唯讀 | 不用 | 有哪些內容類型、欄位定義（型別、必填、寫入格式、能不能寫） |
| `ys-mcp__jetengine-cct-items-list` | 唯讀 | 不用 | 讀某個內容類型的資料（分頁、搜尋、指定 ID），每筆附 `hash` |
| `ys-mcp__jetengine-cct-item-save` | 寫入 | 預設要核准；清空原本有值的欄位、repeater 項目變少時一律要管理員核准 | 新增或修改一筆內容類型資料 |
| `ys-mcp__jetengine-cct-item-delete` | 破壞性 | 一律要管理員核准 | 刪除一筆內容類型資料（不能復原） |
| `ys-mcp__jetengine-options-pages-list` | 唯讀 | 不用 | 有哪些選項頁、欄位定義 |
| `ys-mcp__jetengine-options-get` | 唯讀 | 不用 | 讀選項頁目前的值與 `hash` |
| `ys-mcp__jetengine-options-update` | 寫入 | 預設要核准；清空、repeater 變少時一律要管理員核准 | 改選項頁的值 |
| `ys-mcp__jetengine-relations-list` | 唯讀 | 不用 | 有哪些關聯（ID、名稱、父子物件類型、一對一／一對多／多對多、連結數） |
| `ys-mcp__jetengine-relation-get` | 唯讀 | 不用 | 某個物件在某個關聯裡的子（或父），附 `hash` |
| `ys-mcp__jetengine-relation-update` | 寫入 | 預設要核准；有移除或取代連結時一律要管理員核准 | 加、刪關聯的連結 |
| `ys-mcp__jetengine-queries-list` | 唯讀 | 不用 | Query Builder 的查詢（要管理員帳號） |
| `ys-mcp__jetengine-listings-list` | 唯讀 | 不用 | Listing 文件：ID、名稱、狀態、用哪個編輯器做的（elementor、blocks、bricks、twig）、資料來源 |

- 內容類型的工具照 JetEngine 的內容類型權限（設定裡的能力），選項頁照選項頁的能力；關聯、Listing 要能編輯文章（`edit_posts`）。
- 寫入工具第一次呼叫會回核准單號（`approval_required`）。請使用者到後台核准，核准後用**完全相同的參數**加 `_ys_approval_id` 再呼叫一次。參數改了就要重新開單。
- 寫入前的預覽會列每個改動（「原本 → 之後」、加入、移除）；送出前可以先給使用者看。

## meta box 欄位（文章、分類項目、使用者）

JetEngine 文章類型、分類法自己帶的欄位，以及 Meta Boxes 頁建的 meta box，都交給欄位層工具讀寫（`fields-schema`、`fields-get`、`fields-update`，欄位的 `provider` 是 `jetengine`；跟別的來源撞名時名稱前面加 `jet:`）。

- 哪些欄位算在這個物件上：照 meta box 套用的文章類型（`allowed_post_type`）、分類法（`allowed_tax`）或使用者，再照 meta box 的顯示條件判斷：
  - 「指定文章」「排除文章」看物件 ID；新物件（ID 0）時「指定文章」的 meta box 不算。
  - 「使用者角色」條件：編輯使用者時看被編輯的使用者，其他看綁定帳號的角色（跟後台一樣，換一個帳號看到的欄位可能不同）。
  - 「文章有分類詞」看文章目前的分類詞；新物件先算成立。所以**先設好分類，再寫這類 meta box 的欄位**。
- 讀到的格式就是寫入收的格式，讀了可以原樣送回：
  - 開關 `true`／`false`；checkbox 給選中的 key 陣列；select 給 key（多選給陣列）；radio 給 key。
  - 日期 `YYYY-MM-DD`、日期時間 `YYYY-MM-DDTHH:MM`、時間 `HH:MM`。設成存時間戳的日期欄位，JetEngine 照網站時區存成時間戳，讀寫一樣用日期字串。
  - 圖片給附件 ID；存法是網址或 `{id, url}` 的欄位讀到 `{id, url}`，可以原樣送回。圖庫給附件 ID 陣列。新圖先用 `media-sideload` 或 `media-upload` 上傳拿 ID。附件要是圖片。
  - 文章欄位給文章 ID（多選給陣列）。
  - repeater 給物件陣列，**整份取代**，陣列順序就是存的順序。
  - `null` 或空字串＝清空（JetEngine 存空字串；checkbox 存成都沒選）。
- 一般文字欄位經 JetEngine 的 `wp_kses_post` 過濾，`&` 會存成 `&amp;`（前台顯示一樣），預覽會提醒；wysiwyg 會自動補段落標籤。
- 只能讀（`writable: false`，`readonly_reason` 寫原因）：repeater 設成子欄位分開存、JetEngine 用自己方式存的欄位（例：進階日期）、名稱像密碼金鑰的欄位（含 repeater 子欄位）、地圖這類不支援的欄位類型。請使用者到後台改。
- 用欄位工具寫入不會觸發後台儲存時的附帶動作（例：地圖模組把地址轉成座標）；用到這類功能的欄位，請使用者到後台按一次更新。

## 內容類型（CCT）

1. `jetengine-cct-list` 帶 `cct` 看欄位定義：哪些必填、每個欄位的寫入格式（`input`）、`writable`。
2. 新增：`jetengine-cct-item-save` 不給 `item_id`：
   ```json
   {
     "cct": "news",
     "status": "publish",
     "fields": { "title": "標題", "date": "2026-12-01", "link": "https://example.com/news/1", "img": 1205 }
   }
   ```
   沒給的欄位存空值；`status` 預設 `publish`，先不公開用 `draft`。
3. 修改：帶 `item_id` 與 `expected_hash`（`jetengine-cct-items-list` 回的那筆 `hash`），`fields` 只放要改的欄位。JetEngine 存的時候會把這筆沒送的欄位也重跑一次過濾（跟後台按儲存一樣），改完以回傳的 `item` 為準。
4. 刪除：`jetengine-cct-item-delete` 帶 `cct`、`item_id`、`expected_hash`。不能復原；有對應單篇文章的內容類型會一起刪。

## 選項頁

1. `jetengine-options-get` 帶 `page`，記下 `hash`。repeater 的值是以 `item-0`、`item-1`… 為鍵的物件，`media` 列每張圖的位置、附件 ID 與網址。
2. `jetengine-options-update`：
   ```json
   {
     "page": "site-settings",
     "expected_hash": "<options-get 回的 hash>",
     "values": {
       "slides": [
         { "image": 1201, "link": "https://example.com/sale" },
         { "image": 1188, "link": "/shop/" }
       ]
     }
   }
   ```
   repeater 整份取代：只送一項，就只剩那一項。`values` 沒給的欄位不會動。
3. 選項頁存的 option 受 YS MCP 的 option 保護（網站核心、WooCommerce、`ys_` 開頭的設定）時，那些欄位 `writable: false`。

## 關聯（Relations）

1. `jetengine-relations-list` 看關聯 ID、父子物件類型（`posts::文章類型`、`terms::分類法`、`mix::users`、`cct::內容類型`）與類型（`one_to_one`、`one_to_many`、`many_to_many`）。
2. `jetengine-relation-get`：`relation`、`object_id`、`side`（`children`＝object_id 是父，列它的子；`parents`＝object_id 是子，列它的父）。回傳 `items` 與 `hash`。使用者只回 ID，不回姓名。
3. `jetengine-relation-update`：
   ```json
   {
     "relation": 12,
     "add": [ { "parent_id": 101, "child_id": 205 } ],
     "remove": [ { "parent_id": 101, "child_id": 198 } ],
     "expected_hash": "<relation-get 回的 hash>",
     "hash_for": { "object_id": 101, "side": "children" }
   }
   ```
   - 兩邊物件都要存在、類型對，而且綁定帳號能編輯；不合格只回「不能用」。
   - 一對一時父物件原本的子、一對一或一對多時子物件原本的父，會被新連結**取代**（舊連結移除）。會取代時要帶 `allow_replace: true`，不然會回 `ys_mcp_jet_relation_replace` 列出會被拿掉的連結。
   - 移除或取代的連結，它們的關聯 meta 也會一起刪（不能復原）。這組工具不讀寫關聯 meta。
   - 已經有的連結、本來就沒有的連結不算錯，結果會分開列。
   - 寫完讀回；跟預期不一樣時會把這次改動還原，回 `ys_mcp_jet_relation_failed`。

## Query Builder 與 Listing

- `jetengine-queries-list`：查詢的 ID、名稱、類型與哪些頁面用到；改查詢請到 JetEngine 後台。
- `jetengine-listings-list`：可以用 `builder`、`source`、`search` 篩選。Elementor 做的 Listing 文件可以用 Elementor 工具包的工具讀寫內容（文章類型 `jet-engine`）。

## 欄位標記與錯誤

| 標記 | 意思 |
|---|---|
| `writable: false` | 不能用工具寫，看 `blocked_reason`、`note` 或 `readonly_reason`。 |
| `pii: true` | 個資（Email、電話、地址、姓名…）。預設遮成 `[ys-mcp-masked: N chars]`；帶 `include_pii: true` 才回原值，要網站管理員帳號，原值會送到 AI 服務，沒有需要不要帶。 |
| `secret: true` | 名稱像密碼、金鑰、權杖。讀取一律遮蔽，不能寫。 |
| `readable: false` | 網站用 filter `ys_mcp_jetengine_readable_fields` 限制的欄位：讀取不回、也不能寫。 |

- 遮蔽過的值不要原樣寫回去。
- 一般文字欄位（text、textarea、選項值）不收 `<`，也不能是 `javascript:` 這類網址。要排版的內容放 wysiwyg 欄位：可以有一般 HTML，但新加的 `script`、`iframe`、`on` 開頭的屬性、`javascript:` 網址會被拒收；原本就有的只警告。所有存字串的欄位（text、textarea、wysiwyg、repeater 子欄位、可自訂值的選項）都不收會讀資料的短代碼（`[jet_engine …]`、`[acf …]`…，回 `ys_mcp_data_shortcode`，規則見 `core.md`）：選項頁、CCT 的值會被動態欄位原樣輸出，前台照樣執行；原本就有、沒改的照收並警告。
- `ys_mcp_jet_stale`：資料在你讀之後被改過。重新讀一次，跟使用者確認後用新的 `hash` 再送。
- `ys_mcp_jet_invalid_fields`：欄位值不對，訊息逐欄寫出哪裡錯。照訊息改好再送。
- `ys_mcp_jet_readback_mismatch`：存完讀回的值跟預期不一樣（多半是別的外掛在儲存時改了資料），已經改回寫入前的值；把訊息告訴使用者，不要一直重送。
