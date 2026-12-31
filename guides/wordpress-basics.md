---
name: wordpress-basics
description: 給不熟 WordPress 的 AI：文章與頁面、狀態、修訂、區塊、分類與標籤、媒體庫、選單與導覽、範本、小工具、固定網址、首頁設定、自訂文章類型與常見陷阱，各附 YS MCP 工具。
applies_to:
  post_types: [post, page, attachment, wp_block, wp_template, wp_template_part, wp_navigation]
---
# WordPress 入門（給 AI）

> 這份是 YS MCP 內附的共用層 skill（`wordpress-basics`）。站方可以在 `wp-content/ys-mcp-skills/` 放同名檔覆蓋；用 `skill-get` 讀到的是採用中的版本。
> 下面的工具名省略前綴 `ys-mcp__`（例 `posts-list` 實際是 `ys-mcp__posts-list`）。工具能不能用看這個代理的授權：tools/list 沒列出的工具就是沒授權，請使用者找網站管理員。
> 「範本與範本元件」「樣式層級與 theme.json」兩節改寫自 WordPress/agent-skills（github.com/WordPress/agent-skills，`skills/wp-block-themes`，commit `32ea909f7d01`，GPL-2.0-or-later，Copyright (C) 2026 WordPress Contributors），其餘是 YS MCP 自寫。

## 先記住

1. **先讀再改**：改之前先用 `post-get`、`blocks-get` 讀目前的內容，在讀到的內容上改；不要憑記憶整篇重寫。
2. **已發佈的東西訪客馬上看得到**：改已發佈（publish）的文章、頁面、選單、首頁設定前，先跟使用者確認。大改可以先 `post-duplicate` 複製成草稿改好，再請使用者決定。
3. **刪除先進垃圾桶**：`post-trash` 之後可以 `post-restore` 還原；WordPress 預設 30 天後自動清空垃圾桶。永久刪除（`post-delete`）救不回來。
4. **不寫 inline style、不放 script**：樣式用區塊屬性和主題（theme.json）的設計變數，見 `wp-block-style`；`<script>`、`onclick` 這類事件屬性、`javascript:` 網址一律被拒收，不要換寫法繞過。
5. **只送要改的欄位**：`post-update` 沒送的欄位不會動；送空字串等於清空那個欄位。
6. **商品、訂單、優惠券不是文章**：文章工具不開放交易資料。WooCommerce 看 `woocommerce-basics`，YS CART 看 `yscart` 指引。
7. **不確定就問**：使用者的要求可能有兩種做法（例「改首頁」是改首頁那篇頁面的內容，還是改「首頁顯示哪一頁」的設定），先問清楚再動手。

## 文章（post）與頁面（page）

| | 文章 post | 頁面 page |
|---|---|---|
| 用途 | 依時間排序的內容：最新消息、部落格 | 固定內容：關於我們、聯絡我們、服務介紹 |
| 分類、標籤 | 有（`category`、`post_tag`） | 預設沒有 |
| 階層 | 沒有 | 有上層頁面（`parent`），網址會帶上層的 slug |
| 出現在哪裡 | 文章列表頁、分類頁、RSS | 放進選單或連結才看得到 |
| 版面 | 主題的單篇範本 | 可以另選頁面範本（`post-templates-list`） |

- 工具：`posts-list`（`post_type=post` 或 `page`；`status=any` 不含垃圾桶）、`post-get`（`content` 是原始區塊標記）、`post-create`（預設建草稿）、`post-update`、`post-duplicate`。
- **自訂文章類型**（custom post type，CPT）：外掛或主題另外註冊的內容類型，例如作品集、活動、常見問題。先用 `post-types-list` 看這個網站有哪些類型、支援哪些欄位與分類法，再用同一組文章工具（`post_type` 給類型代稱）。
- 文章工具不開放的類型：附件（用媒體工具）、範本與導覽（見下）、同步區塊 `wp_block`（預設不開放）、交易資料（商品、訂單、優惠券、訂閱，以及 YS CART 的資料）。

## 狀態（post_status）

| 狀態 | 代稱 | 意思 | 怎麼做 |
|---|---|---|---|
| 草稿 | `draft` | 只有後台看得到 | `post-create` 預設就是草稿 |
| 待審 | `pending` | 寫好了等編輯審核（投稿者只能送到這一步） | `post-update` 的 `status=pending` |
| 已發佈 | `publish` | 公開，訪客看得到 | `status=publish` |
| 排程 | `future` | 到指定時間自動發佈 | `post-schedule`（`date` 用網站時區 `YYYY-MM-DD HH:MM:SS`，必須是未來） |
| 私密 | `private` | 只有登入、而且有權限看私密內容的帳號（通常是編輯、管理員）看得到 | `status=private` |
| 垃圾桶 | `trash` | 已刪除、還能還原 | `post-trash`、`post-restore` |

- 草稿、待審、排程的內容要給沒登入的人看：`preview-link-create` 產生有期限的免登入預覽網址。
- 已發佈、排程、私密的內容改回草稿，YS MCP 一律要管理員核准。
- 排程靠 WordPress 的排程機制（WP-Cron）發佈；網站很久沒有人造訪時可能晚一點才發。

## 修訂（revision）

- 每次儲存文章或頁面，WordPress 會留一份修訂版本；`post-update` 改內容前也會先存一份。
- `revisions-list` 列修訂、`revision-compare` 比較差異（可以和 `current` 目前內容比）、`revision-restore` 還原（還原前會先存目前內容，還原錯了還能再還原回來）。
- 改壞了先找修訂還原，不要憑記憶重寫。網站可能限制修訂數量，不一定每一版都留著。

## 區塊（block）

- 內容是 HTML 加上區塊註解（block markup）：`<!-- wp:paragraph --><p>文字</p><!-- /wp:paragraph -->`。完整寫法與範例見 `wp-block-markup`。
- 註解裡的核心區塊省略 `core/`（寫 `wp:heading`）；工具參數、`block-types-list`、skill 的 applies_to 用完整名稱 `core/heading`。

| 區塊 | 用途 |
|---|---|
| `core/paragraph` | 段落 |
| `core/heading` | 標題。頁面標題已經是 h1，內文從 h2 開始、依序往下，不跳級 |
| `core/image` | 圖片（用媒體庫的圖，見下） |
| `core/list` | 清單 |
| `core/group` | 容器：把一段區塊包起來，設背景、間距、排版方式 |
| `core/columns`、`core/column` | 多欄；`core/column` 只能放在 `core/columns` 裡 |
| `core/buttons`、`core/button` | 按鈕；`core/button` 只能放在 `core/buttons` 裡 |
| `core/cover` | 背景圖或色塊上疊文字（橫幅） |
| `core/media-text` | 圖文左右並排 |
| `core/embed` | 嵌入 YouTube 等外部內容：給網址就好，不要寫 `<iframe>` |
| `core/query` | 自動列出文章（最新消息這類會變動的清單） |
| `core/spacer`、`core/separator` | 間距、分隔線 |
| `core/html` | 自訂 HTML：一樣要過不安全 HTML 檢查；其他區塊做得到就不要用它 |

- 改一個區塊不要整篇重寫：`blocks-get` 讀區塊樹（每塊有 `path`）→ `block-update` 改、`block-insert` 加、`block-move` 移、`block-delete` 刪。每次寫入帶剛讀到的 `expected_hash`。
- 屬性名稱與型別先查 `block-types-list`（`name=core/heading` 這樣給）。
- 外掛的區塊（例 `greenshift-blocks/*`、`woocommerce/*`）有自己的規則；工具回應附的 `related_skills` 和對應的指引先讀。
- 顏色、字級、間距用主題的 preset（`"backgroundColor":"primary"`、`"fontSize":"large"`），不要寫死色碼或寫 inline style，見 `wp-block-style`。

## 分類（category）與標籤（tag）

- 分類 `category`：有階層（可以有子分類），每篇文章至少屬於一個；沒指定時歸到預設分類（常叫「未分類」，預設分類不能刪）。
- 標籤 `post_tag`：沒有階層的自由關鍵字。
- 兩者都是分類法（taxonomy），分類法裡的每一項叫 term。商品分類 `product_cat`、商品標籤 `product_tag` 是另一套，跟文章的分類不相通。
- 工具：`terms-list`（`taxonomy=category` 或 `post_tag`）、`terms-assign`（`mode=replace`、`append`、`remove`；標籤可以直接給名稱，沒有就建立）、`term-create`、`term-update`、`term-delete`（要核准）。`post-create` 的 `categories`、`tags` 給 ID。
- 不要每篇文章都開新分類：先 `terms-list` 看現有的，沒有合適的再問使用者。

## 媒體庫（Media Library）與精選圖片

- 圖片和檔案都放在媒體庫，每個檔案是一篇附件（`attachment`），有自己的 ID。
- 放圖片的步驟：`media-list` 找現有的 → 沒有就 `media-upload`（base64，小檔）或 `media-sideload`（從公開網址下載）→ 拿到 ID 與網址 → 插 `core/image`（屬性 `"id":ID`、img 加 `class="wp-image-ID"`）。
- 不要直接引用外站圖片網址或佔位圖服務：外站會換、會擋、會變慢。
- 替代文字（alt）要說明圖片內容；純裝飾的圖才留空。`media-update` 可以改 alt、標題、說明、描述。
- 精選圖片（featured image）是文章列表、分享卡片用的代表圖：`post-featured-image-set`（`media_id=0` 是移除）。
- `media-delete` 會刪掉檔案與所有尺寸，用到它的頁面會破圖；刪之前先 `media-get` 看被誰用。

## 選單（menu）與導覽（navigation）

- 傳統選單（classic menu）：傳統主題用，掛在主題的選單位置（menu location）。工具：`menus-list`、`menu-get`、`menu-create`、`menu-item-add`、`menu-item-update`、`menu-items-reorder`、`menu-item-delete`、`menu-location-set`。
- 導覽（Navigation，文章類型 `wp_navigation`）：區塊主題用，頁首的 `core/navigation` 區塊用 `ref` 指向一篇 `wp_navigation`。工具：`navigations-list`、`navigation-get`、`navigation-create`、`navigation-update`、`navigation-link-add`。
- 先用 `themes-list` 看目前主題的 `block_theme`：`true` 通常改導覽，`false` 改傳統選單。改錯種類，前台不會變。
- 選單是全站共用的，改了每一頁都會變；先跟使用者確認。

## 範本（template）與範本元件（template part）

- 區塊主題（block theme）的版面由範本組成。範本 `wp_template` 決定一種頁面的整頁版面（`index`、`single`、`page`、`archive`、`home`、`front-page`、`404`、`search` 等）；範本元件 `wp_template_part`（也叫範本組件）是共用片段，例如 `header` 頁首、`footer` 頁尾，在範本裡用 `core/template-part` 引用。
- 主題檔案裡的範本是預設值；在網站編輯器（Site Editor）改過，就存成資料庫裡的一篇 `wp_template` 或 `wp_template_part`，蓋過主題檔案。「清除自訂」會回到主題檔案的版本。
- YS MCP 的文章工具不開放範本。要改請用 `rest-request` 呼叫 `/wp/v2/templates`、`/wp/v2/template-parts`（管理員要先在這個代理的「REST 路由授權」授權這些路由）。範本 ID 長這樣：`主題代稱//slug`（例 `twentytwentyfive//single`）。
- 範本一改，全站同一種頁面都會變。只想改一頁就改那一頁的內容，或用 `post-update` 的 `template` 換頁面範本，不要改範本。
- 傳統主題（`block_theme` 是 `false`）沒有這種範本，版面寫在主題的程式檔裡，YS MCP 不改主題檔案。

## 樣式層級與 theme.json

- 區塊主題的全站設計寫在主題的 `theme.json`：`settings` 決定編輯器提供哪些選項（調色盤、字級、間距級距），`styles` 決定預設外觀。
- 套用順序：WordPress 預設 → 主題的 theme.json → 子主題 → 使用者自訂（網站編輯器的全站樣式，存在資料庫）。後面的蓋前面的，所以使用者在網站編輯器改過樣式後，主題 theme.json 的預設看起來像沒作用。
- 樣式改了沒變時先查：是不是改到沒啟用的主題、有沒有使用者自訂蓋過、preset 的 slug 有沒有寫錯（見 `wp-block-style`）。
- 使用者選過樣式變化（style variation）後，選擇存在資料庫；主題檔案改了，使用者看到的不一定跟著變。
- 這個網站有哪些設計變數：有授權時用 `rest-request` 讀 `GET /wp/v2/global-styles/themes/<主題代稱>`（看 `settings.color.palette`、`settings.typography.fontSizes`、`settings.spacing.spacingSizes`），或用 `blocks-get` 看現有頁面用了哪些 slug。

## 小工具（widget）

- 傳統主題的側欄、頁尾欄位叫小工具區域（sidebar、widget area），裡面放小工具（widget）。WordPress 5.8 起小工具區域也用區塊編輯（有的網站用外掛改回舊版小工具）。
- 區塊主題沒有小工具：同樣的東西放在範本元件裡（例如 `footer`）。
- 用 `widgets-list` 讀、`widgets-changeset-draft` 建草稿；`rest-request` 的 `/wp/v2/sidebars`、`/wp/v2/widgets` 只能讀。先讀，發布前跟使用者確認。

## slug 與固定網址（permalink）

- slug 是網址裡代表這篇的那一段（例 `/about-us/` 的 `about-us`）。用小寫英文、數字、連字號；中文 slug 會被編碼成很長的 `%E4%B8%AD…`，建議改成英文。
- 同一層不能有重複的 slug，WordPress 會自動在後面加 `-2`。
- 固定網址結構在「設定 → 固定網址」（`site-settings-get` 讀得到）。改結構會讓全站舊網址失效，不要自己改。
- 改文章（post）的 slug：WordPress 會記下舊 slug，舊網址自動轉到新網址。改頁面（page）這類有階層的類型的 slug **不會轉址**，舊連結會 404；改之前先跟使用者確認，必要時請他們加轉址。
- 新的自訂文章類型或分類法網址出現 404：`permalinks-flush` 重建網址規則。

## 首頁與文章頁

- 「設定 → 閱讀」決定首頁顯示什麼：`show_on_front=posts`（最新文章）或 `page`（指定一篇頁面當首頁，`page_on_front`）；選 `page` 時可以另外指定文章列表頁 `page_for_posts`。
- 工具：`site-settings-get` 讀；`site-front-page-update` 改首頁與文章頁；`site-reading-update` 改每頁篇數等閱讀設定。首頁是全站門面，先跟使用者確認。
- 區塊主題另外有範本：有 `front-page` 範本時，首頁一律用它；`home` 範本用在文章列表頁。設定改了前台沒變，先看範本。

## WordPress 官方 abilities

- WordPress 6.9 起有 Abilities API。YS MCP 會把 WordPress 核心與其他外掛註冊的 abilities 也列成工具，授權頁裡 WordPress 核心的放在「WordPress 官方能力」群組。工具名是 ability 名稱把 `/` 換成 `__`，例如 `core/get-site-info` 是 `core__get-site-info`。
- 目前核心提供唯讀的 `core/get-site-info`（網站名稱、網址、語系、版本）、`core/get-user-info`（目前綁定的帳號）、`core/get-environment-info`（PHP、資料庫、WordPress 版本）。
- 第三方 ability 一樣要管理員授權，寫入一樣過不安全 HTML 與網址檢查、照模式要核准。YS MCP 不提供「代跑任何 ability」的工具（例如官方 MCP Adapter 的 `mcp-adapter/execute-ability`）。

## 常見陷阱

1. **整篇重寫**：只改一段卻用 `post-update` 送整篇 `content`，容易弄丟別人剛改的內容或外掛區塊的設定。改一段用區塊工具。
2. **標題跳級、多個 h1**：內文從 h2 開始，h2 → h3 → h4 依序往下。
3. **圖片用外站網址**：先放進媒體庫再插圖，alt 要寫。
4. **改錯選單種類**：區塊主題改傳統選單、傳統主題改導覽，前台都不會變。
5. **改頁面 slug 不知道會 404**：頁面不會自動轉址。
6. **為了一頁改範本**：範本影響全站同類頁面。
7. **寫死色碼、寫 inline style**：換主題或改配色時會壞，也可能被拒收；用 preset。
8. **把商品、訂單當文章**：用商店的工具（`woocommerce-basics` 或 `yscart` 指引）。
9. **繞過檢查**：被拒收時照錯誤訊息拿掉那段再送，不要換一種寫法繞過去。

## 其他指引

- `core`：核心工具的完整參數與規則。
- `wp-block-markup`：區塊標記寫法與常用核心區塊範例。
- `wp-block-style`：用主題的設計變數、常見錯誤與無障礙。
- `rest`：`rest-request` 的授權與限制。
- 有 WooCommerce 的網站：`woocommerce-basics`、`woocommerce`；有 YS CART 的網站：`yscart`。
