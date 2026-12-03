# Changelog

## 1.1.0（未發布）

### UpdraftPlus 備份

- 新工具包 `updraftplus`（UpdraftPlus 啟用時才註冊）：`updraftplus-status`（唯讀：最近的備份、遠端儲存類型、排程、正在跑的備份）、`updraftplus-backup-db`（寫入，預設要核准：觸發一次只備份資料庫，遠端上傳照網站設定，可選 `nocloud`，回傳工作 ID）、`updraftplus-job-status`（唯讀：查工作進度與結果）。不提供還原、刪除備份、改 UpdraftPlus 設定。回傳不含備份檔名、目錄路徑與遠端儲存的帳號金鑰。
- 「OAuth 與進階設定」新增「執行破壞性操作前，先用 UpdraftPlus 備份資料庫」（UpdraftPlus 啟用時預設打開）、不重複備份的分鐘數（預設 10）、備份逾時（預設 30 分鐘）；沒有 UpdraftPlus 時顯示「未安裝」與安裝說明。設定存在 `ys_mcp_settings`。
- 要核准的破壞性工具（含永遠要核准的工具）：核准單預覽寫「核准後會先備份資料庫（UpdraftPlus），完成後才執行。」；人核准時開始備份（時間內有成功的資料庫備份就引用；UpdraftPlus 自己已經有含資料庫的備份在跑就等那一個，不另外備份），備份在 WP-Cron 的行程裡跑；AI 重送時備份完成才消耗核准單並執行，稽核紀錄寫備份的工作 ID；還在跑回 `approval_backup_running`（核准單不消耗；請求裡最多等 20 秒，filter `ys_mcp_pre_backup_wait_seconds` 可調 0～25）；失敗或逾時回 `approval_backup_failed`、不執行，核准單標失敗並寫原因，可以按「重試備份」或用 `wp ys-mcp approval retry-backup <id>`。沒有 UpdraftPlus 時破壞性工具的核准單寫「這是破壞性操作，建議先備份資料庫。」。
- 消耗核准單的條件包含備份狀態（備份還沒好或失敗的單消耗不了），重送時讀核准單走主庫（讀寫分離的 drop-in 有提供時）。
- 執行時再確認一次備份：引用來的備份要在引用時間內（從執行當下往回算，0＝一律重新備份），為這張單新做的備份在引用時間或 60 分鐘（取長的）內；超過就重新備份。UpdraftPlus 在資料庫備好之前被停用，這次備份算失敗並寫原因。
- 排隊等網站排程開始的寬限時間等於備份逾時（至少 5 分鐘）。網站關掉 WP-Cron（`DISABLE_WP_CRON`）時，設定卡提醒主機系統排程的間隔要短於這個時間。
- 風險：執行前備份會算進 UpdraftPlus 的資料庫保留份數（預設 2 份），做幾次就會把較舊的好備份輪替掉。設定卡顯示目前的份數，少於 3 份時警告並建議調高。不使用 UpdraftPlus 的「只能手動刪除」（`always_keep`）：那樣的備份在還沒到保留份數前照樣算進份數，擋不住輪替，而且永遠不會自動刪，會一直累積。執行前備份的設定預設維持開啟。
- 升級前就已建立、升級後才核准的破壞性核准單，不會先備份。
- initialize 指引：UpdraftPlus 啟用時提醒做大量或破壞性修改前可以先叫 `updraftplus-backup-db`。
- 工具定義新增 `default_approval`（剛授權時預設要核准，管理員可以改成自動）。
- 資料表版本 9：approvals 加 `backup_state`、`backup_job`、`backup_note`、`backup_at`。UpdraftPlus 工作紀錄存在快取表（7 天）。
- 新指引 `guides/updraftplus.md`。

### 頁面快取：單頁或整站清除

- 寫入類工具成功後的自動清除改成分單頁與整站：只改到文章時只清那幾頁（文章現在的網址、改之前的網址，加上首頁、所屬分類（含上層分類）與標籤的彙整頁、文章類型彙整頁、feed；TranslatePress 加各語言的網址），草稿等不公開的文章不清頁面快取；改了 option、選單、分類、主題或小工具，或一次改超過 20 篇、網址超過 100 個時清整站。
- YS CACHE：單頁用 `YSCache::purgePage()`，整站用 `YSCache::purge( 'cdn' )`（本機 HTML＋CDN）。之前不管改什麼都是 `purge( 'local' )`：清整個本機 HTML 快取、不清 CDN。沒有 `purgePage()` 的舊版照舊退回 `purge( 'local' )`。單頁清除時 YS CACHE 回報某一層只能整站清除（例如 YS CLOUD），自動清改清整站。
- LiteSpeed Cache、WP Rocket、W3 Total Cache、WP Super Cache：單頁時除了原本的單篇函式，另外用各自的網址函式清改之前的網址與各語言的網址。SiteGround Optimizer 單頁時改成只清那幾個網址，沒有網址（例如只改了草稿）時不清（之前一律清整站）。
- 新工具 `cache-purge`（core，寫入，要 `manage_options`，剛授權時自動，只在「全部」組合）：`scope=page` 加 `url` 或 `post_id` 清一頁，`scope=site` 清整站；回傳每一層的結果（`layer`、`status`、`message`）。只收本站網址，別站網址、帶查詢字串或錨點的網址、不公開的文章在執行前就拒收（`ys_mcp_cache_url_foreign`、`ys_mcp_cache_url_invalid`、`ys_mcp_cache_post_not_public`）。
- `cache-flush` 的說明改寫：物件快取加整站頁面快取；只清頁面快取用 `cache-purge`。
- `ys_mcp_purge_cache` 多一個參數：逐頁清的網址（清整站時是空陣列）。新 filter `ys_mcp_purge_urls`：逐頁清之前補同一篇文章的其他網址。
- 稽核紀錄的成功訊息寫清了哪些快取（單頁幾個網址或整站），清整站時附原因。
- 指引 `guides/core.md` 的維護段寫單頁與整站清除。

## 1.0.0（2026-12-02）

第一個正式版。1.0.0 以前的測試版不公開。

下面列 1.0.0 的功能，細節與設定方式見 `README.md`。

### 連線

- 站內 MCP 端點 `/wp-json/ys-mcp/v1/mcp`：Streamable HTTP（只收 POST）、JSON-RPC 2.0，協定 2025-11-25、2025-06-18。
- OAuth 2.1：授權伺服器與受保護資源的探索文件、動態註冊（可在設定頁關閉、可限制回呼主機）、PKCE（只收 S256）、同意頁、refresh token；scope 是 `mcp`、`offline_access`。claude.ai、ChatGPT、Codex 用這個方式連線。
- Codex（桌面版 App、Codex CLI）：建立連線可選 Codex；連線說明的 Codex 分頁給 `codex mcp add`、`codex mcp login` 的指令與 `config.toml` 的寫法。要用金鑰時，金鑰放在環境變數、`config.toml` 寫 `bearer_token_env_var`，金鑰本身不寫進設定檔。
- 代理金鑰（`ysmcp_` 開頭，只在建立或重新產生時顯示一次）：放在 `Authorization: Bearer` 或 `X-YS-MCP-Key` 標頭，給 Claude Code、Cursor 等客戶端用；可設到期日與 IP 白名單，可停用、重新產生、撤銷。不接受登入 cookie 與 Application Password。

### 授權與管理

- 後台「YS 工具箱 → MCP 系統設定」（站長用）、頂層選單「連線 AI 助理」（存取政策允許的人自己建立與管理連線）、「YS 工具箱 → MCP 主控台」（全站連線、帳號、使用紀錄、核准單的總表；檢視與管理兩級存取）。
- 存取政策：哪些角色、哪些人可以用 MCP 與各自的權限上限。核准規則：本人可以核准，或只有管理員能核准。專用帳號精靈：替 AI 建最小權限的帳號。
- 工具預設全部不授權，逐一勾選；每個工具有風險等級（讀取、寫入、破壞性）與模式（自動、要核准），破壞性預設要核准，部分工具永遠要核准。核准單先驗證輸入、附人看的預覽，只能用一次、會過期。
- REST 路由授權：沒有專屬工具的外掛 REST API 用 `rest-routes-list`、`rest-request` 呼叫，依「方法類別＋路由前綴」授權，封鎖清單只能再加。
- 稽核紀錄：每次工具呼叫、OAuth 授權與權杖事件、代理的建立與管理動作都寫一筆，秘密先遮蔽；MCP 主控台的使用紀錄可匯出 CSV。
- 代理改綁其他帳號、綁定帳號改密碼或被刪除時，名下代理的金鑰作廢（OAuth 權杖與核准單的處理見 README「授權概念」）。

### 工具包

- core（文章、頁面、區塊逐塊編輯、媒體、分類、選單、留言、使用者、網站設定、外掛與主題、維護、受控 REST 通道、SKILLS）、module（自建模組）、ys-components（舊版元件，唯讀）。
- 依賴外掛啟用時才註冊：yscart（YS CART 3.0 以上）、ysmenu（YS MENU）、woocommerce、elementor、greenshift、rankmath、multilingual（TranslatePress）、content（有外掛宣告結構化內容模型時）、blocksy（Blocksy 主題）。
- WordPress 核心與 WooCommerce 的官方 abilities 照第三方 ability 列出，一樣逐一授權、受存取政策限制、寫稽核；`mcp-adapter/` 命名空間封鎖；`meta.mcp.public = false` 的不列；最上層 `oneOf`／`anyOf`／`allOf` 的 inputSchema 列給客戶端時攤平。

### 寫入內容的安全規則

- MCP 寫進前台會輸出的內容時，不安全的 HTML（事件屬性、`<script>`、`<iframe>`、`javascript:` 這類網址等）一律拒收，錯誤碼 `ys_mcp_unsafe_html`，不看綁定帳號有沒有 `unfiltered_html`。改既有內容時跟原值比，原本就有、這次沒改的只警告。
- 「允許有 unfiltered_html 的帳號經 MCP 寫入原始 HTML」（`allow_raw_html`）預設關閉；打開後也一定要核准。
- 工具錯誤用同一個格式回：`isError: true`，`structuredContent` 帶 `code`、`message`、`details`、`approval_id`。
- 擋不到的情況與已知限制見 README 的「寫入內容的安全規則」與「已知限制」。

### 自建模組

- 註冊點 `ys_mcp_register`：模組宣告名稱、前綴、文章類型、結構化內容模型、可讀與可改的設定、可讀的資料表、自己的工具、樣式類別（`style_classes`）與類別前綴（`class_prefixes`）；每一項核對是不是模組自己的，不通過只拒收那一項。後台「MCP 系統設定 → 模組註冊」列出結果。
- 沒註冊的模組照偵測規則判斷；側寫區塊、短代碼、文章類型、設定、資料表、REST 路由與後台頁。
- 區塊屬性檢查：模組區塊沒宣告的屬性、陣列屬性沒宣告的子欄位、物件屬性沒宣告的子鍵拒收；外層區塊範例裡巢狀子區塊的子欄位也算定義。`className` 用模組保留前綴、又不是模組宣告的類別時拒收（GreenShift 區塊的 `className` 與 `dynamicGClasses` 也一樣）；用到模組前台 CSS 的類別時給警告。
- 模組設定的葉節點修改（永遠要核准、樂觀鎖、讀回）；模組資料表的結構與唯讀查詢（個資欄位預設遮蔽）。

### SKILLS

- 站方、外掛或主題用 Markdown 與 `.json` 區塊範例寫給 AI 的說明，三層來源（站台、模組、共用）；`skills-list`、`skill-get`，相關工具的回應附 `related_skills`。
- 內附入門 skill：`wordpress-basics`、`wp-block-markup`、`wp-block-style`、`woocommerce-basics`（後者在 WooCommerce 工具包啟用時才提供）。

### 結構化內容

- 外掛宣告的「存在 post meta 的區塊」模型：`content-models-list`、`content-get`、`content-update`、`content-restore`；寫前備份、同一篇同時只有一個寫入、寫入後讀回比對與渲染檢查。

### GreenShift

- 頁面、全域類別、舊式全域類別與模組宣告的樣式類別（唯讀）、調色盤、區塊驗證；建草稿、改區塊、local CSS。整頁替換與全域類別要核准，`class-upsert` 一併同步 GreenShift 的 `greenshift_global_classes`。用模組保留前綴開頭的類別，即使是站上原本就有的 GreenShift 全域類別，新內容也拒收。

### 資料存放、WP-CLI、解除安裝

- 本外掛自己的資料放自訂表 `{prefix}ys_mcp_*`（設定、代理、授權、核准單、稽核、OAuth、寫前備份、快取），wp_options 裡沒有本外掛的列。
- WP-CLI：`wp ys-mcp agent`、`grant`、`approval`、`audit`、`tools`、`routes`、`route-grant`。
- 解除安裝一律清掉排程；設定頁打開「刪除外掛時一併刪除所有資料」時另外刪掉全部資料表、舊版留下的 ys_mcp_ option 與 transient、預覽連結的文章 meta。

### 授權

- GPL-2.0-or-later，全文見 `LICENSE`。`guides/` 裡收錄或參考的第三方內容與授權見 README 的「第三方授權」。
