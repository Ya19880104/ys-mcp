# YS MCP

**繁體中文** | [English](README.en.md) | [日本語](README.ja.md)

站內 MCP 伺服器：讓 Claude、ChatGPT、Claude Code、Codex（桌面版 App、Codex CLI）、Cursor 等 AI 客戶端用 OAuth 2.1 或「代理金鑰」操作 WordPress 網站。預設什麼都不開，管理員逐一授權工具；破壞性操作要核准；每次工具呼叫都寫稽核紀錄。

- 版本：1.8.0（變更見 `CHANGELOG.md`）
- 需求：WordPress 6.9 以上（Abilities API）、PHP 8.0 以上；MySQL 5.7.5 或 MariaDB 10.0.2 以上（InnoDB、utf8mb4；商品匯入在同一條資料庫連線同時拿多把 `GET_LOCK` 具名鎖，更舊的版本拿新鎖會放掉前一把，匯入會偵測到並停下那一列）
- 語言：繁體中文、英文、日文（1.8.0）。後台、授權頁與核准單照每個人在 WordPress 個人資料選的語言，中日文以外的語言顯示英文；工具說明與操作指引給 AI 的只有中文與英文，照網站語言選用。工具執行時回給 AI 的訊息、WP-CLI 與錯誤紀錄是繁體中文
- 網站要能從外部以 https 連到（claude.ai、ChatGPT 是從它們的伺服器連過來）

## 安裝

1. 後台「外掛 → 安裝外掛 → 上傳外掛」，選 `ys-mcp.zip`（根目錄是 `ys-mcp/`），安裝後啟用。
2. 後台出現「YS 工具箱 → MCP 系統設定」（站長用：總覽、存取政策、核准規則、全站連線、快速建立、稽核紀錄、OAuth 與進階設定、主控台存取）、頂層選單「連線 AI 助理」（被存取政策允許的人自己用：我的連線、連線說明、我的核准單、我的使用紀錄；能在主控台核准的人沒有「我的核准單」）與頂層選單「MCP 主控台」（全站總表：總覽、全部連線、帳號、使用紀錄、核准單；預設只有網站管理員，其他人在「主控台存取」指定；核准單統一在這裡核准；兩個選單預設排在「控制台」後面，有待核准的單時選單旁顯示數字）。
3. 在「存取政策」決定哪些角色、哪些人可以用 MCP 與各自的權限上限（預設只有管理員、上限全部）。
4. 站長要快速開一個給自己用：「快速建立 → 最高權限 MCP」；其他人在「連線 AI 助理 → 我的連線」自己建立、勾工具，再照下一節連線。

打包：在外掛 repo 執行 `python bin/build-zip.py`，從 git 取已提交的檔案、依 `.distignore` 排除 tests、bin、composer 等開發檔，輸出 `build/ys-mcp.zip`；打包後再檢查一次開發檔不在、主檔與 `docs/module-contract.md` 在。

## 連線

MCP 端點：`https://你的網站/wp-json/ys-mcp/v1/mcp`（Streamable HTTP，只收 POST，JSON-RPC 2.0，協定 2025-11-25／2025-06-18）。

### claude.ai、ChatGPT（OAuth，不用貼金鑰）

1. 先在「連線 AI 助理 → 我的連線」建立一個連線（綁你自己的帳號），勾好工具。
2. claude.ai：「設定 → 連接器 → 新增自訂連接器」，網址貼 MCP 端點，按「連線」。
   ChatGPT：「設定 → 應用程式與連接器 → 進階設定」打開開發者模式，建立連接器，網址貼 MCP 端點，驗證選 OAuth。
3. 畫面會跳到本站：登入、選連線、按「允許連線」。不在存取政策裡的帳號不能授權。

授權伺服器中繼資料的 `scopes_supported` 是 `mcp`、`offline_access`（受保護資源中繼資料只有 `mcp`）。客戶端要求 `offline_access` 時權杖的 scope 是 `mcp offline_access`，否則是 `mcp`；兩種都發 refresh token，scope 不改變能用的工具。

連上的客戶端列在代理頁的「OAuth 連線」，可逐條或全部撤銷。設定頁可關閉「允許 AI 客戶端自動登記」（動態註冊）與限制回呼主機。防火牆或安全外掛擋匿名請求時，除了 MCP 端點，也要放行 `/.well-known/oauth-protected-resource`、`/.well-known/oauth-authorization-server` 與 `/wp-json/ys-mcp/v1/oauth/`。

### Codex（桌面版 App、Codex CLI；OAuth）

Codex 桌面版 App 與 Codex CLI 共用同一個設定檔：Windows 是 `%USERPROFILE%\.codex\config.toml`，macOS／Linux 是 `~/.codex/config.toml`。

1. 在「連線 AI 助理 → 我的連線」建立連線，選「Codex（桌面版 App、Codex CLI）」（不產生金鑰）。
2. 加上這個網站：終端機執行 `codex mcp add <伺服器名稱> --url "https://你的網站/wp-json/ys-mcp/v1/mcp"`，或在 `config.toml` 加：

   ```toml
   [mcp_servers.<伺服器名稱>]
   url = "https://你的網站/wp-json/ys-mcp/v1/mcp"
   ```

3. 執行 `codex mcp login <伺服器名稱>`：Codex 自動登記客戶端（動態註冊，名稱「Codex」）、開瀏覽器到本站授權頁；選連線、按「允許連線」後，授權結果交回 Codex 在本機開的 `http://127.0.0.1:<埠>/callback`。設定頁有填「允許的回呼主機」時要包含 `127.0.0.1`。桌面版 App 改完設定要重開。

也可以用金鑰：在連線按「產生金鑰」，把金鑰放進環境變數（Windows `setx`、macOS／Linux `export`），`config.toml` 的這一段加 `bearer_token_env_var = "<環境變數名稱>"`（或 `codex mcp add … --bearer-token-env-var <環境變數名稱>`），金鑰本身不寫進設定檔；設好後 App 要重開。「連線說明」分頁的 Codex 頁有這個網站的完整指令（伺服器名稱與環境變數名稱已帶好）。

### Claude Code（代理金鑰）

建立代理時會顯示一次金鑰（`ysmcp_` 開頭，只顯示這一次），然後：

```bash
claude mcp add --transport http ys-mcp "https://你的網站/wp-json/ys-mcp/v1/mcp" --header "Authorization: Bearer <金鑰>"
```

網址一律加雙引號：沒有固定網址的站，端點是 `https://你的網站/?rest_route=/ys-mcp/v1/mcp`，zsh 會把沒加引號的 `?` 當萬用字元而報錯。後台「連線說明」給的指令已經加好引號。

金鑰也可以放在 `X-YS-MCP-Key` 標頭。不接受登入 cookie 與 Application Password。金鑰可設到期日與 IP 白名單，可停用、重新產生、撤銷。

## 建議設定

- **允許的回呼主機**（設定頁）：只連 claude.ai、ChatGPT 的話，填這兩行（也用 Codex 的話，再加一行 `127.0.0.1`：Codex 登入時在你電腦的 `127.0.0.1` 接回呼）：

  ```
  claude.ai
  chatgpt.com
  ```

  填了之後，清單以外的主機不能註冊、也不能授權。空白＝不限制（同意頁對不認得的主機仍會紅色警告）。這一欄與「允許 AI 客戶端自動登記」只有完整權限的管理員（多站是超級管理員）能改。
- **媒體上傳**（設定頁）：檔案大小上限（MB，預設 10，另受伺服器上傳上限限制）；「允許 AI 上傳 SVG」預設關閉，打開後每個 SVG 先淨化。
- **寫入內容的 HTML**（設定頁）：「允許有 unfiltered_html 的帳號經 MCP 寫入原始 HTML」預設關閉，建議維持關閉。規則見下面「寫入內容的安全規則」。只有完整權限的管理員（多站是超級管理員）能改。
- **自建模組**（設定頁「自建模組」卡片）：偵測規則見下面「自建模組」一節。偵測不到時把外掛資料夾名（或 `theme-<佈景資料夾>`）填進「一定要算」；誤判時填進「一定不算」；自家網域、作者名不是 YANGSHEEP 時填「自家網域」「作者名」。
- **交易資料走專用工具包**：core 的文章工具不碰訂單、退款、優惠券、商品、變體、訂閱與 YS CART 的資料類型；要讓 AI 處理這些，授權 woocommerce 或 yscart 工具包（有樂觀鎖、核准與寄信提示）。自家外掛的資料類型也想排除時，用 filter `ys_mcp_core_excluded_post_types` 加上去。
- **不公開的自訂類型預設關閉**：外掛註冊的文章類型 `public` 與 `publicly_queryable` 都是 false 時（表單、名單、追蹤事件這類常含個資的資料），所有讀文章的路徑都看不到：文章清單、讀取、搜尋、修訂版本、meta、REST 通道的 `/wp/v2/<類型>`（GET 也擋）、留言、選單與 Navigation 連結、頁面建構器、SEO、翻譯、Blocksy、模組與元件的使用統計、媒體的「用在哪裡」（只留類型不給標題）。`post-types-list` 會列出被關掉的類型（`closed_private_types`）。例外：WordPress 核心類型照原本的規則、工具包本來就在用的內部類型（Elementor 4 的 `elementor_component`）。要開放：模組用註冊點 `ys_mcp_register` 宣告 `post_types`（只收模組自己註冊的類型）、filter `ys_mcp_open_post_types`（回類型名稱陣列），或模組在 `ys_mcp_module_profile` 宣告 `open_post_types`；交易類型開放不了。

## 授權概念

- **代理**：一個 AI 客戶端的身分（個人頁叫「連線」）。綁定一個 WordPress 帳號，AI 能做的事＝代理勾選的工具 ∩ 綁定帳號的權限上限 ∩ 綁定帳號本身的權限。
- **存取政策**：哪些角色、哪些使用者可以用 MCP，各自的權限上限（預設組合：唯讀、內容編輯、SEO、商店管理、全部，或逐一勾工具；一個人符合多筆時取聯集）。不在政策裡的人看不到「連線 AI 助理」選單、直接開網址回 403、不能 OAuth 授權，綁給他的代理一個工具都不能用（tools/list 看不到、tools/call 回拒絕，稽核記 `policy_user_denied`）；工具超出上限時稽核記 `policy_tool_denied`。拿掉政策立即生效，代理與授權保留。`ys_mcp_connect` 能力由 `user_has_cap` 動態給，不寫進角色資料。
- **核准規則**：每個角色「本人可以核准自己的 AI 送來的單」「只有管理員能核准」或「不用核准（直接執行）」（1.4.0）；預設管理員自己核准、其他角色只有管理員能核准（升級不改既有設定）。一個人有多個角色時取最寬的：不用核准 ＞ 自己核准 ＞ 只有管理員能核准。只有管理員能核准的人，個人頁的破壞性工具鎖在要核准。
  - 不用核准（直接執行）：這個帳號的 AI 呼叫直接執行、不開核准單，授權設「要核准」的、破壞性工具、條件核准、`rest-request` 的路由核准都一樣；稽核紀錄照寫，訊息開頭標「依核准規則不用核准」。例外照樣開單：「永遠要核准」的工具（含 filter、meta `ys_always_approval`、模組宣告的）與依輸入判成破壞性的呼叫（`ys_risk_when`），只限網站管理員核准，因為這些可能動到金額或清掉資料、做了還原不了；寫入原始 HTML 的呼叫照樣開單（本人可以核准）。破壞性操作要先備份資料庫時（見「破壞性操作前先備份」），系統代為核准一張單（核准者記本人）、備份完成才執行。
  - 後台儲存核准規則時值只收 `self`、`admin`、`none`，不認得的整批不存；設定表裡讀到不認得的值一律當 `admin`。
- **專用帳號**：「快速建立 → 專用帳號精靈」替 AI 建帳號：角色 `ys_mcp_assistant`（只有 read），依權限範圍把最小能力加在帳號本身；`manage_options`、`edit_users`、`promote_users`、`unfiltered_html`、`install_plugins`、`edit_plugins`、`edit_files` 等一律不給。帳號不能登入、不能重設密碼、沒有應用程式密碼，信箱是不能收信的 `@ys-mcp-assistant.invalid`。快速建立與精靈可以在「OAuth 與進階設定」關掉。
- **綁定規則**：操作者要能 `edit_user` 對方、對方是超級管理員時操作者也要是、對方有的能力操作者都要有，才能把代理綁給他；管理既有代理（改設定、改授權、停用、撤銷、刪除、撤銷 OAuth、核准或拒絕它的核准單）也是同一套規則。WP-CLI 帶 `--user` 時照那個帳號檢查，沒帶視為主機管理者。
- **授權**：預設為空，逐一勾選。每個工具有風險等級（讀取、寫入、破壞性），模式是「自動」或「要核准」；破壞性預設要核准。
- **核准**：要核准的呼叫會先驗證輸入（不合法直接回錯誤、不開單），通過才開核准單，回給 AI 單號（核准規則是「不用核准」的帳號例外，見上面）。網站管理員在「MCP 主控台 → 核准單」看摘要、點開看預覽表格與完整參數後核准或拒絕；AI 用完全相同的參數加 `_ys_approval_id` 重送才會執行，每張單只能用一次、會過期。參數裡有被遮蔽的值時核准頁標紅「內容有遮蔽」；會寄給顧客的工具（例如給顧客的訂單筆記）有遮蔽值時直接拒絕、不開單。
- **REST 路由授權**：給 `rest-request` 工具用（呼叫沒有專屬工具的外掛 REST API）。授權單位是「方法類別＋路由前綴」：GET＝讀、POST＝寫（含 PUT、PATCH）、DELETE＝刪除；授權 `/wp/v2/posts` 也涵蓋 `/wp/v2/posts/{id}`，最長的前綴優先。預設全部不授權；DELETE 預設要核准。在代理頁的「REST 路由授權」卡片依 namespace 分組、可搜尋，或用 `wp ys-mcp route-grant`。YS MCP 自己、Abilities API、其他 MCP 伺服器、`/batch`、oEmbed、`/wp/v2/settings`、JWT、應用程式密碼、自動儲存永遠不能授權；YS CART 的 API 金鑰、站台鎖、後台再驗證身分、匯出與下載（匯出入、背景匯出、會員／訂單／訂閱匯出、報表 CSV 匯出、多溫層支援匯出）、主機資訊、Webhook 外送紀錄、選單權限、顧客與訂閱的卡片路由也永遠不能授權（連 GET）；`/wp/v2/users`、`plugins`、`themes`、`font-collections`、`widgets`、`sidebars` 只能 GET（小工具的寫入改用 `widgets-changeset-draft`，1.1.0 起）；路徑含 install、activate、refund、payment、checkout、password、token、secret 等字的路由不能用寫入方法。filter `ys_mcp_rest_route_blocked` 只能再加封鎖。
- **稽核**：每次工具呼叫寫一筆（秘密先遮蔽），OAuth 授權與權杖事件也寫；代理的建立、改設定、授權、重新產生金鑰、停用／啟用、撤銷、刪除（後台、連線 AI 助理、WP-CLI、MCP 主控台）各寫一筆，記操作者、不記金鑰（`agent_*`）；在 MCP 主控台核准、拒絕核准單也各寫一筆（`agent_approval_approved`、`agent_approval_rejected`，帶核准單號）；保留天數可設。
- **全站連線**（「MCP 系統設定 → 全站連線」）：全站的代理可依狀態、搜尋、綁定帳號篩選，每頁 30 筆；勾選後可批次停用、啟用、撤銷、刪除（每個照單一操作的規則與綁定規則逐一處理、各寫稽核紀錄，一次最多 200 個），另有「刪除全部已撤銷」。
- **MCP 主控台**（側欄頂層「MCP 主控台」，在「連線 AI 助理」下面；有待核准的單時選單旁顯示數字）：全站連線、綁定帳號、使用紀錄（可匯出 CSV，只有畫面上的欄位、不含參數）、核准單的總表。存取分兩級，在「MCP 系統設定 → 主控台存取」勾角色或搜尋加人（存在 `ys_mcp_settings` 的 `console_access`，多站每站各自一份；只有 `manage_options` 能改）：
  - 檢視：只能看。
  - 管理：另外可以停用、啟用、撤銷連線，核准、拒絕核准單。
  - 網站管理員一律是管理，規則和系統設定相同。其他管理級只能動「涵蓋」得到的帳號（對方的能力自己都有）；網站管理員、WP-CLI 或系統停用的連線不能重新啟用；「永遠要核准」的工具不能核准；自己的單照自己角色的核准規則。
  - 刪除連線、重新產生金鑰、改授權只在系統設定、只有 `manage_options`。
  - 畫面不顯示金鑰、金鑰前綴、雜湊、OAuth 權杖。非管理員看不到權限比自己高的帳號的參數與核准單內容。
  - 能力 `ys_mcp_console_view`、`ys_mcp_console_manage` 由 `user_has_cap` 動態給。帳號被刪除，或多站被移出這個子站時，從這個站的主控台存取設定拿掉。
  - 「全部連線」的可用工具和連線詳情同一個算法：權限上限內的授權數／還在的工具裡的授權數；授權了但工具已經不在的另寫「已不存在」。
- **改綁、改密碼、停用、刪帳號**：代理改綁其他帳號時金鑰作廢、核准單關閉、OAuth 權杖撤銷；帳號改密碼時他的 OAuth 權杖撤銷、名下代理的金鑰作廢（登入時 WordPress 重算密碼雜湊不算改密碼）；停用或撤銷代理時核准單關閉；綁定帳號被刪除或移出本站時，名下代理停用、金鑰作廢、核准單關閉。

### 永遠要核准

這些工具不能改成自動（filter `ys_mcp_always_approval_abilities` 只能再加）：

- `ys-mcp/option-update`、`ys-mcp/module-option-patch`
- `ys-mcp/blocksy-restore`（從快照整份或部分換回主題設定與小工具）
- `ys-mcp/multilingual-ai-translate-post`
- `ys-mcp/woocommerce-order-status-update`
- `ys-mcp/woocommerce-order-refund-create`
- WooCommerce 官方：`woocommerce/order-update-status`（比照 `ys-mcp/woocommerce-order-status-update`）
- Elementor 官方（1.2.0）：`elementor/publish-document`、`elementor/manage-revisions`、`elementor/manage-classes`、`elementor/manage-global-variable`、`elementor/manage-default-styles`、`elementor/manage-component`、`elementor/manage-experiments`、`elementor/clear-cache`、`elementor/upload-media`、`elementor/request-media-upload`、`elementor/enable-agent-ready`、`elementor/create-preview-link`（不用登入就能看的預覽連結）、`elementor/get-system-info`（主機與外掛資訊）、`elementor/reorder-classes`（改全域類別的優先順序）、`elementor/manage-site-parts`、`elementor/manage-form-submissions`（Elementor 標唯讀、說明卻寫會刪除或覆寫，見下面「Elementor 官方 abilities」）。這些只有網站管理員能核准
- 帳號：`ys-mcp/user-create`、`ys-mcp/user-role-update`、`ys-mcp/user-password-reset-send`
- 外掛與主題：`ys-mcp/plugin-activate`、`ys-mcp/plugin-deactivate`、`ys-mcp/plugin-update`、`ys-mcp/theme-activate`、`ys-mcp/theme-update`
- 排程事件：`ys-mcp/cron-event-run`
- YS CART：`ys-mcp/yscart-order-status-update`、`ys-mcp/yscart-product-delete`、`ys-mcp/yscart-settings-update`、`ys-mcp/yscart-addon-write`、`ys-mcp/yscart-promotion-set-active`、`ys-mcp/yscart-global-tabs-update`、`ys-mcp/yscart-custom-shipping-update`（另外 12 個 yscart 工具在定義裡標 `always_approval`，合計 19 個：商品垃圾桶與規格、分類與品牌刪除、活動修改與刪除、會員生日與等級、建物流單、訂單垃圾桶與刪除、補開發票）
- JetEngine（1.4.0）：`ys-mcp/jetengine-cct-item-delete`（定義裡標 `always_approval`）。另外依輸入一定要核准、而且只限網站管理員核准的（`ys_risk_when` 升成破壞性）：WooCommerce 檔案匯入正式執行、商品匯入或批次改狀態會上架或改到已上架商品、YS CART 批次上架改既有商品的價格或規格、欄位清空或項目變少
- YS CACHE（1.6.0）：`ys-mcp/yscache-settings-update`（定義裡標 `always_approval`）
- 預留給之後的工具：`users-delete`、`user-delete`、`users-set-role`、`site-url-update`、`posts-bulk-delete`、`posts-bulk-trash`、`terms-bulk-delete`、`media-bulk-delete`、`comments-bulk-delete`（都在 `ys-mcp/` 底下）

ability 的 meta 帶 `ys_always_approval: true` 也算。

1.4.0 起 `ys-mcp/blocksy-changeset-publish` 與 `ys-mcp/greenshift-class-upsert` 不在這個清單（站主自己維護全站外觀）：`blocksy-changeset-publish` 改成寫入、新授權預設自動（發布前存快照、發布後逐鍵讀回、可以用 `blocksy-restore` 還原）；`greenshift-class-upsert` 沒有快照與還原工具，維持破壞性、新授權預設要核准，管理員可以改自動，本人依核准規則可以核准自己的單。管理員要的話兩支都可以在授權裡設成要核准，或用 filter 加回這個清單。

### 破壞性操作前先備份（UpdraftPlus，1.1.0）

「OAuth 與進階設定」的「執行破壞性操作前，先用 UpdraftPlus 備份資料庫」打開（UpdraftPlus 啟用時預設打開；設定存在 `ys_mcp_settings`）時，要核准的破壞性工具（含永遠要核准的工具）：

- 建單時核准單預覽第一列寫「核准後會先備份資料庫（UpdraftPlus），完成後才執行。」。沒有 UpdraftPlus 時破壞性工具的核准單改寫「建議核准前先備份資料庫。」（改設定的工具不寫，1.5.0：核准單上有原來的值，再改回去就好），設定頁顯示「未安裝」並說明可以安裝。
- 「永遠要核准、但不是破壞性的操作，也先備份」（1.7.0，設定鍵 `updraft_pre_backup_always`，預設打開）關掉後，「永遠要核准」但不是破壞性的操作核准了就執行，已經開好、還沒執行的單也一樣；破壞性的規則不變。
- 人按核准時（MCP 主控台、我的核准單、WP-CLI 都一樣）就開始：設定的分鐘數內（預設 10，0～1440，0＝每次都備份）已經有成功的資料庫備份就引用那一次（核准單寫明引用哪一次）；有本外掛派的備份正在跑就等它；UpdraftPlus 自己有含資料庫的備份正在跑（排程或別人按的）就追蹤那一個、不再疊一個；都沒有才派一次只備份資料庫的工作（遠端上傳照 UpdraftPlus 設定）。同一時間只有一個請求能決定派工（資料庫鎖），拿不到鎖的不派工，下次重送再開始。
- 備份在 WP-Cron 的行程裡跑，不佔請求：UpdraftPlus 的備份在呼叫它的行程裡跑完、中途不能中止、出錯時會結束行程，大的資料庫要好幾分鐘，放在 MCP 請求裡會讓 AI 客戶端逾時。排隊等網站排程開始最多等「備份逾時」的時間（至少 5 分鐘）；網站關掉 WP-Cron 時，設定卡提醒主機系統排程的間隔要短於這個時間。
- AI 帶核准單號重送時，消耗核准單之前先看備份（讀寫分離時讀主庫）：好了就執行，稽核紀錄寫備份的工作 ID；還在跑就在請求裡最多等 20 秒（filter `ys_mcp_pre_backup_wait_seconds`，0～25），還沒好回 `approval_backup_running`、核准單不消耗；失敗或逾時（預設 30 分鐘，5～240）回 `approval_backup_failed`、不執行，核准單列表標「備份失敗」寫原因，按「重試備份」（或 `wp ys-mcp approval retry-backup <id>`）重新開始。消耗核准單的條件本身也包含備份狀態：先讀到「待核准」、讀完人才按核准的重送一樣回 `approval_backup_running`，不會沒備份就執行。
- 執行時再看一次備份還算不算數：引用來的備份要在引用時間內（從執行當下往回算；0＝一律重新備份），為這張單新做的備份在引用時間或 60 分鐘（取長的）內。超過就重新備份一次。設定在等待中被關掉時不再等，稽核記「設定已關閉」。
- UpdraftPlus 在資料庫備好之前被停用，這次備份算失敗並寫原因；已經備好的照樣算數。
- 授權設成自動、不用核准的破壞性工具不會先備份。升級到 1.1.0 之前就建立、升級後才核准的破壞性核准單，也不會先備份。
- 1.4.0：核准規則是「不用核准（直接執行）」的帳號，本來要核准的破壞性操作照樣先備份：第一次呼叫由系統代為核准一張單（核准者記本人，預覽寫「依核准規則不用核准：系統已代為核准，先備份資料庫（UpdraftPlus），完成後才執行。」），接著照上面的流程等備份；20 秒內好就直接執行，還沒好回 `approval_backup_running` 與核准單號，AI 用相同參數加 `_ys_approval_id` 重送。
- 執行前備份會算進 UpdraftPlus 的資料庫保留份數（預設 2 份），會把較舊的好備份輪替掉；設定卡顯示目前的份數，少於 3 份時警告。不使用 UpdraftPlus 的「只能手動刪除」（`always_keep`）：那樣的備份在還沒到保留份數前照樣算進份數，擋不住輪替，而且永遠不會自動刪，會一直累積。

工具包 `updraftplus`（UpdraftPlus 啟用時才註冊，三個工具都要 `manage_options`）：`updraftplus-status`（唯讀）、`updraftplus-backup-db`（寫入，預設要核准，可以改成自動）、`updraftplus-job-status`（唯讀）。不提供還原、刪除備份、改 UpdraftPlus 設定。回傳不含備份檔名、目錄路徑與遠端儲存的帳號金鑰；每個備份用 `ud-` 開頭的工作 ID（UpdraftPlus nonce 的 HMAC，推不回檔名）。

### 單一入口模式（1.2.0）

「MCP 系統設定」的「單一入口模式」（設定鍵 `single_entry`，存在 `ys_mcp_settings`，預設 0）打開時，AI 只能經 YS MCP 使用網站的能力。擋掉的 REST 端點（回 403，代碼 `ys_mcp_single_entry`）：

- 其他 MCP 伺服器：路徑有一段剛好是 `mcp`（例 Elementor 的 `/elementor/mcp`、MCP Adapter 的 `/mcp/mcp-adapter-default-server`）；YS MCP 自己的 `/ys-mcp/…` 不擋。
- MCP 代理：路徑段 `mcp-proxy`、`mcp-media-upload`（例 `/elementor/v1/mcp-proxy`）。
- Abilities API 的執行端點 `/wp-abilities/v1/abilities/<名稱>/run`；清單與單一 ability 的說明照常可讀。

做法：`rest_pre_dispatch` 看請求路徑、`rest_dispatch_request` 再看實際分派到的路由樣板（大小寫、多餘斜線繞不過去）；路徑先做字串判斷，不符合的請求不讀設定。站內用 `rest_do_request` 呼叫這些端點也一樣擋。不靠關掉 Elementor 的 MCP 開關（關了 ability 就不註冊，YS MCP 也拿不到）；Elementor 的 MCP 設定端點（`/elementor-mcp-composer/…/mcp-settings`）不擋。

打開後可能不能用：Elementor 編輯器裡的 Angie 與其他瀏覽器 AI 助理、`elementor/request-media-upload` 給的上傳網址（改用 `elementor/upload-media` 帶 `source_url`，或 YS MCP 的媒體工具）、其他直接呼叫 `/run` 的外掛。WP-CLI 在主機上跑的 MCP（STDIO）不經 REST，不受影響。

看路徑段是盡力判斷：路徑有一段剛好是 `mcp` 的一般路由也會被擋（例代稱剛好是 `mcp` 的範本 `/wp/v2/templates/<佈景>//mcp`），路徑裡沒有 `mcp` 段的 MCP 伺服器擋不到（例 `/ai/v1/streamable-mcp`）。要完全只經 YS MCP，請停用或關掉其他 MCP 外掛的端點。

### 寫入內容的安全規則

AI 讀到的網頁、文件、留言可能藏著指示（prompt injection），誘導它把腳本寫進網站。所以 MCP 寫進前台會輸出的內容時，不安全的 HTML 一律拒收、不偷偷清掉，**不看綁定帳號有沒有 `unfiltered_html`**（管理員帳號也一樣）。錯誤碼 `ys_mcp_unsafe_html`，訊息寫欄位、區塊路徑與名稱、標籤或屬性。

- **拒收**：任何 `on` 開頭的屬性（`onclick`、`onerror`…）；`<script>`、`<iframe>`（嵌入影片請用 `core/embed` 區塊）、`<frame>`、`<frameset>`、`<object>`、`<embed>`、`<applet>`、`<base>`、`<noscript>`、`<portal>`、`<fencedframe>`；`<meta http-equiv>`；`<form action>`、`formaction` 送到外站（本站、相對網址、mailto 照收）；任何屬性值是 `javascript:`、`vbscript:`、`data:text/html`、`data:application/xhtml+xml`（大小寫、空白、換行、實體編碼 `&#x6A;` 都先還原再比，`srcset` 這類清單逐段看）；`srcdoc`；SVG 的 `<set>`／`<animate>` 改 `href`；沒關好的標籤；`<style>`、`<textarea>`、`<title>` 這類元素裡藏的標籤。
- **區塊屬性與 JSON**：區塊註解裡的 JSON 屬性逐個字串看：值是上面那些網址、含 HTML 的照 HTML 規則掃、字串本身是 JSON 的解開再看、原樣放進屬性會逃出引號的；`{ "name": "onclick", "value": … }` 這種成對寫法與鍵名是事件名的也擋。HTML 屬性值是 JSON 的（例如 Interactivity API 的 `data-wp-context`）一樣解開看。`core/html` 區塊一樣檢查。太深（超過 24 層）或超過 300 處沒辦法逐一檢查時，內容有變就整份拒收；會讀資料的短代碼的 HTML 屬性檢查一份內容最多看 50,000 個標籤，超過的內容有變就整份拒收（`ys_mcp_data_shortcode`，寧可多擋）。
- **照收**：一般排版標籤、`style` 屬性、`<style>`（GreenShift 的 CSS 另有規則）、`<link>`（網址照樣核 scheme）、`data:image/…`、`<template>`（內容照樣掃）。
- **會讀資料的短代碼（1.4.0）**：`[jet_engine]`（含 `[jet-engine]`）、`[jet_engine_data]`、`[jet_engine_condition]`、ACF 的 `[acf]`、Elementor 的 `[elementor-element]` 不能透過 MCP 寫進任何內容（錯誤碼 `ys_mcp_data_shortcode`）：它們在前台執行時會依參數直接讀任意文章的 meta、網站選項或使用者資料，繞過動態欄位的開放規則。要顯示欄位請用 Elementor 動態標籤或 JetEngine 元件。`[elementor-template]` 只收已發布、沒有密碼的範本，或綁定帳號能編輯的。照字面顯示請寫十六進位 `&#x5B;`（十進位 `&#91;`、兩層括號 `[[…]]` 都不算跳脫，一樣擋；例外：HTML 屬性的值會先解開實體再檢查，屬性裡的 `&#x5B;`、`&lsqb;` 不算跳脫，JetEngine Dynamic Link 的 `added_to_store_url`、Maps Listing 的標記圖片與叢集圖片網址也先解開實體再清理，這幾個設定裡用實體寫的方括號一樣擋；沒有 scheme 的相對網址 JetEngine 先補 `/` 再清理，`/` 開頭的值補完變成 `//` 開頭的協定相對網址，帳號密碼段的方括號不會被編碼，補完的樣子也看）；Interactivity API 的 `data-wp-context` 屬性不收新的（輸出時會解開實體與 JSON、經 `data-wp-text`／`data-wp-bind` 寫進頁面再執行短代碼；核心區塊都是輸出時才加，不用寫進內容；原本就有、沒改的照收並警告；第三方區塊把 `data-wp-context` 存在內容裡的，改到那個屬性的值會被擋，要改請在編輯器裡改）；用 HTML 標籤、`%xx`、反斜線（例 `\x5b`）拆開名稱的也擋；包在 `[elementor-tag …]`、`[elementor-template …]` 屬性裡的也擋；沒有閉合的開頭（例：標題「新品 [jet_engine」，或結尾只寫名稱開頭幾個字的「[jet_e」）也擋，純文字標題、meta、選項都一樣；結尾單獨一個 `[`（例：標題「價格 [」）、開頭就是名稱加屬性（例：標題「jet_engine component=option …]」）也擋：JetEngine 巨集、Elementor 動態標籤的 before／欄位值／after 會把兩段文字接起來，`[` 與名稱分兩段寫，接上就是完整的短代碼（字串中間單獨的 `[`、只有名稱沒有 `=` 的寫法，例 `acf/testimonial`，照收）；Elementor 動態標籤的 `before` 不能以 `[` 或 `[` 加名稱開頭結尾，`after` 不能以名稱或名稱結尾幾個字加屬性開頭；JetEngine 會跑巨集的欄位，兩個巨集（或巨集與 `%s`）緊接或中間只有空白的也擋（例 `%title% %current_id%`，中間加別的字即可）；欄位格式這類 sprintf 格式的 `%` 只收 `%s`、`%1$s`（`%n$s`）、`%%`（照字面的 %），巨集要寫成 `%%title%%`（原文 `%title%` 會被 sprintf 當成轉換），其他轉換（`%c`、`%d`、`%'[11s`…）不收；外掛用 filter 加的名稱照實際字元比對（可以有 `.`、`:`）；JetEngine 會跑巨集與短代碼的欄位，巨集或 `%s` 的值補上 `[` 與名稱一部分就拼得成的寫法也擋（例 `%title%ngine …]`；巨集後面緊接文字的可能誤擋，例 `%title%e`，空一格即可）；已知限制：JetEngine 巨集換成的值、Elementor 動態標籤取到的值都是站上既有資料，不是透過 MCP 寫入的資料不在檢查範圍；網址：存檔前會清理的（選單自訂網址、`navigation-link-add` 的網址、商品匯入的 `external_url`、canonical）看清理（`esc_url_raw`）後要存的值；照原字串存、輸出時才 `esc_url` 的（文章與導覽內容裡 `core/navigation-link`、`core/navigation-submenu`、`core/social-link` 等區塊的 `url` 屬性，Elementor 的連結（含 repeater 裡的），Blocksy 的網址設定，區塊綁定讀的 meta）另外照輸出時的樣子再看一次：`esc_url` 會刪掉 `"`、`<`、`>`、`\`、`^`、反引號、`{`、`}`、換行與控制字元，反覆刪 `%0d`、`%0a`，把 `;//` 換成 `://`，用這些字元拆開名稱或 `scheme://` 的也擋（一般文字刪掉這些字元後才拼出名稱的也會擋，例 `[jet"_engine`）；顯示用的 `&` → `&#038;`、`'` → `&#039;` 轉換後的樣子也看，前段（scheme、帳號密碼段、主機）在網址後面又出現一次的，當作路徑的方括號也不會被編碼；`core/navigation-link` 輸出前可能整串 `rawurldecode`，解碼後的樣子也看。帳號密碼段或主機有 `[`、`]`、`%5B`、`%5D`（不分大小寫）的網址一律擋（`esc_url` 只把路徑之後的方括號換成 `%5B`、`%5D`，帳號密碼段與主機原樣保留；IPv6 位址、路徑與查詢字串裡的 `%5B` 照收）；JetEngine 的 Gutenberg 區塊（`jet-engine/` 開頭）經文章、區塊工具寫入時不收新的，請改用 Elementor 或 JetEngine 工具；WordPress 核心與其他已註冊的短代碼（例：沒有 caption、width 的 `[caption]` 原樣回傳包住的內容）換成包住的內容、換成空字串之後拼出來的也擋（例 `[jet[caption]_engine …][/caption]`）；這些過濾與拆包裝會接著發生（存檔的 kses 拿掉標籤之後包裝短代碼才露出來），所以每一種過濾後的樣子都再套一次每一種過濾與拆包裝，直到不再出現新的樣子（最多 3 輪、40 種）；另外，Elementor 元素資料、文章的內容標題摘要、JetEngine CCT 資料、Blocksy 自訂器發布，存完會讀回實際存進資料庫的值再檢查一次（跟寫入前的值與送出的值比），存檔時被過濾後才拼出來的就還原並回 `ys_mcp_data_shortcode`（新建的文章整篇刪掉；Elementor 存檔順手寫進文章內容的純文字也換回、這次存檔產生的修訂版本刪掉）；已知限制：會跑兩次短代碼的地方，第三方短代碼第一輪輸出別的內容、oEmbed 產生的內容檢查不到；Elementor 頁面上原本就有的短代碼綁元素與設定位置，搬到別的元素或設定都算新的（`element-duplicate` 同一頁一字不改的複本照收並警告）；網站原本就有的照收並警告。外掛可用 filter `ys_mcp_data_shortcodes` 再加（不能拿掉內建的）。
- **Elementor 頁面資料**：`_elementor_` 開頭的 meta 只能用 elementor 工具或 Elementor 官方 `update-page-settings` 改，`post-meta-update`、`rest-request` 不能寫（`ys_mcp_meta_builder_owned`）。
- **沒改的舊內容只警告**：改既有內容時，跟資料庫裡的原值比；原本就有的不安全 HTML（例如管理員自己放的追蹤碼）回警告「既有內容含不安全 HTML」、照樣寫入；這次新寫或改動的部分一律拒收。舊的不能拿來偽裝：同一個元素改了別的屬性、`<object>`／`<noscript>` 或送到外站的表單裡換了內容、屬性 JSON 的舊值搬到別的屬性、沒關好的標籤前面多塞東西，都算新的。只改元素裡的文字、不動屬性照收。
- **套用的工具**：`post-create`／`post-update`（內容、標題、摘要）、`post-duplicate` 的新標題（原文就有的只警告）、區塊工具（`block-insert`、`block-update`、`block-delete`、`block-move`、`block-duplicate`）、Navigation（含標題）與選單項目、GreenShift 頁面（含標題）與區塊寫入、媒體的標題／說明／描述／alt、WooCommerce 商品的名稱與描述、訂單筆記、YS CART 的商品（描述、短描述、其他欄位、規格）、紀錄、設定頁與 add-on 寫入、Elementor 的設定、多語系譯文（含 AI 翻譯；原文就有的照收）、留言回覆、分類項目的名稱與描述、`content-update`、`option-update`、`module-option-patch`、網站設定、文章 meta、Rank Math schema、`rest-request`（文章類路由的內容與標題跟原值比；其他路由的參數一律檢查，小工具的 `form_data`、`instance.encoded` 解開再查）。
- **原始 HTML 開關**：設定頁「允許有 unfiltered_html 的帳號經 MCP 寫入原始 HTML」（設定鍵 `allow_raw_html`，存在外掛自己的設定表，預設 0）打開、而且綁定帳號有 `unfiltered_html` 時，`post-create`、`post-update`、`block-insert`、`block-update` 才收不安全的 HTML，**而且一定要核准**（授權設自動也一樣）；核准單最上面用紅色列出這次要寫入的不安全 HTML，執行時只放行核准單列到的（核准後資料庫變了、多出來的照樣拒收）。其他工具不受這個開關影響。
- **解析與比對的細節**：
  - `svg`／`math` 裡的 `<![CDATA[`（瀏覽器當文字到 `]]>`，HTML 規則當假註解到第一個 `>`）兩種結尾不同時拒收；`<style>`、`<title>`、`<textarea>`、`<xmp>` 裡有沒關好的 `<!--`、`<![CDATA[` 或標籤時拒收（在 `svg`／`math` 裡它們會被當 HTML 解析；`select` 裡也一律擋）。CSS 的 `width < 600px`、舊網站關好的 `<style><!-- … --></style>` 照收。
  - 區塊註解解析失敗（例如超長的屬性 JSON 讓正則碰到回溯上限）或區塊註解有 `\x0B`（各版本 WordPress 判斷不同）時，整份拒收（跟舊內容一模一樣才只警告），不會當成「沒有發現」。
  - `javascript:` 這類網址只看網址屬性（`href`、`src`、`action`、`srcset`…，加上名稱含 href／src／url／link 的自訂屬性）與 JSON 的網址鍵；`alt`、`title`、`label`、`caption`、`description`、`text` 這類顯示文字的鍵與屬性不看（`alt="JavaScript: 入門"` 照收）。JSON 的鍵用最後一個字判斷，不在文字清單裡的鍵（含自訂鍵）一律當網址看；`{ "name": "href", "value": … }` 成對寫法用 `name` 判斷（GreenShift 的 `dynamicAttributes`）。
  - 引號逃脫模擬只算「`on` 接已知事件名、而且有 `=值`」：`Don't miss our online store`、`Women's Only` 這類一般英文照收。
  - 兩層字串化的 JSON（字串解開還是 JSON 字串）再解一層；設定值裡同時有 `<!--` 與 `wp:` 的字串當整篇區塊內容檢查（小工具的 `instance.raw.content`）；小工具的 `instance.encoded` 跟 WordPress 一樣用寬鬆的 base64 解。
  - 舊內容的比對：屬性只換順序算同一個元素；同一個發現在新內容出現的次數比舊內容多就算新的；`<template>`、`<noscript>` 這類容器裡的舊內容搬到外面算新的。
  - 存檔會拿掉反斜線的地方（`o\nerror` 拿掉反斜線就是 `onerror`）：分類項目的名稱與描述、媒體 alt、Navigation 標題先 `wp_slash()`，存進去的就是檢查過的樣子；WooCommerce 商品名稱與描述、訂單筆記用 `YSHtmlGuard::check_stored()`（原樣與拿掉反斜線後都查）。
  - `rest-request`：`params` 裡的參數跟路徑裡的同名參數（例如 `id`）不同時拒收 `ys_mcp_rest_param_conflict`（WordPress 會用 `params` 的值，實際改到的對象跟路徑不同）。
  - 清洗之後再查一次：GreenShift 頁面寫入與 local CSS（正規化後的整頁）、多語系譯文（`trp_sanitize_string()` 或 `wp_kses_post()` 之後）、`content-update`（模型的 `sanitize` 之後）。
  - 補查的寫入路徑：`revision-restore`（修訂版的標題、內文、摘要跟目前的比，只擋修訂版裡有、目前沒有的）、`terms-assign` 用名稱新建的項目、YS CART 的訂單追蹤號與物流商、收件資料、備註、規格修改（`update[]`）；第三方外掛的非唯讀 ability，整份輸入嚴格檢查（沒有舊值可比，送回原本就有的也擋）。
- **命名空間、屬性名稱與錯誤格式**：
  - 不生效的容器看命名空間：舊內容在 `<template>`、`<noscript>` 裡（不生效、只警告）的東西，搬到 `svg`／`math` 裡的 `<template>`、`<noscript>`（那是普通的外來元素，裡面的 `<img>` 會生效），或帶 `shadowrootmode`／`shadowroot` 的 `<template>`（宣告式 shadow DOM），都算新的。命名空間照 WordPress 的 `WP_HTML_Processor`（照 HTML 規格建樹：`svg` 裡的 `<p>` 會跳出 `svg`、`foreignObject`、`mi`、`annotation-xml` 是整合點）。同一類寫法：舊內容 `<style>` 裡的東西搬到 `svg` 的 `<style>`（在那裡會被當成標記）也算新的。
  - `data-*` 與自訂屬性（名稱有 `-` 或 `:`）改成排除法：最後一個字是顯示文字（`title`、`label`、`text`、`name`、`caption`、`alt`、`desc`、`description`、`placeholder`、`content`、`tooltip`…）才不看，其他的值是 `javascript:` 這類網址就擋（`data-redirect`、`data-go`…）。`aria-*`、`alt`、`title` 照舊不看。GreenShift 的 `data-aos`、`data-gspbactions`（JSON 裡的 `link` 照看），以及模組常用、值不是網址的 `data-*` 照收。
  - 事件名補 `interest`、`loseinterest`（與 MDN 列的 `composition*`、`gamepad*` 等）；`{ "name": …, "value": … }` 成對寫法的 `name`（或 `attribute`、`attr`）只要是 `on` 接英文字母就擋（`key`、`prop` 與清單照舊只認已知事件名）。
  - 最上層有沒配對的區塊結尾註解（例 `<!-- /wp:x -->` 前面沒有開頭）：WordPress 的區塊解析器從那裡起原樣輸出，後面的區塊註解變成一般 HTML 註解，檢查器看不到前台的樣子，整份拒收（跟超大區塊註解、`\x0B` 一樣，舊內容一模一樣才只警告）。結尾註解同時寫成 `/-->`（`<!-- /wp:x {…} /-->`）照 WordPress 當成自己關起來的區塊，屬性照樣檢查。
  - 區塊註解解析不了（太大、`\x0B`、沒配對的結尾註解）的錯誤，`post-create`／`post-update`、區塊工具、GreenShift 寫入都回 `ys_mcp_unsafe_html`，`details` 的 `kind` 是 `blockparse`（`reason` 是 `block_parse_failed`、`block_parse_ambiguous`、`block_parse_stray_closer`），訊息是「區塊註解太大或格式異常，無法安全解析（原因）」，不帶 PHP 內部的錯誤字串。開關不平衡（有開頭沒結尾）照舊是 `ys_mcp_markup_invalid`（GreenShift 是 `ys_mcp_gs_validation` 的 `block_unbalanced`）。
  - 文章 meta（`post-meta-update` 每個欄位的值）、`option-update` 的值、網站設定（每個 option 的值）最外層不管鍵名都看危險網址（區塊綁定會把 meta 值直接放進 `core/button` 的連結）；更裡層的鍵照舊用顯示文字排除。
  - `rest-request` 改範本：`/wp/v2/templates/{theme}//{slug}`、`/wp/v2/template-parts/…` 的舊值用 `get_block_template()` 讀到的範本內容；文章類路由只認路由的 `id` 參數；找不到或其他路由一律嚴格比對（舊值當空的）。
  - `content-restore` 跟目前的內容比：備份裡有、目前沒有的不安全 HTML 拒收（核准前驗證、預覽、執行都一樣），目前就有的只警告。
  - GreenShift 的區塊驗證拿掉註解不用正則；HTML 檢查的正則跑不完時回 `markup_too_complex`。
  - `greenshift-local-css-set`、`class-upsert`：`<` 只擋後面接英文字母、`/`、`!`、`?` 的（`</style>`、`<!--`、`<script`、`<?php`），媒體查詢的 `width < 600px`、`<=`、`<600px` 照收；錯誤訊息寫出找到的那段（角括號換成 ‹›）。
  - 錯誤的 `code` 只會是 `^[a-z0-9_]{1,64}$`，不符的（含空字串）一律換成 `ys_mcp_error`。
  - 整篇內容的發現依位置對回所在的區塊：`details` 都帶 `block_path`、`block`（`core/html` 裡的 CDATA、沒關好的標籤也有）；拿掉區塊註解後才看得到的，標開頭所在的區塊並註明「可能跟後面的區塊接起來」。
- **跟原值比、只看文字的欄位**：
  - `block-update` 的區塊屬性（`attrs_mode=merge` 與 `replace`）跟區塊原本的屬性比，只擋這次新加或改值的部分：
    - 某個屬性整個值跟原本一樣：不合規（沒宣告、型別不對、子鍵或項目欄位不認得）只警告。
    - 物件值（例 `x`）：子鍵與值都跟原本一樣的（含區塊沒宣告的殘留子鍵）只警告；新加的子鍵、值有改的子鍵照擋。例：原本是 `{"category":"news","core":"a"}`、區塊只宣告 `x.category`，原樣送回照收，警告列出殘留的 `x.core`。
    - 陣列項目：先整項比（跟原本某一項完全一樣就只警告，跟位置無關，所以只換順序也照收）；其他項目有 `uid`（或 `id`）時找同一個 `uid` 的舊項目，沒有時找同一個位置的，逐欄位比，值一樣的欄位只警告。
    - 警告寫出殘留的鍵（例 `x.core`、`items.0.price`）與清法：`attrs_mode=merge` 用點路徑設成 `null`（例 `{"x.core": null}`），或 `attrs_mode=replace` 送不含它的完整屬性。
    - `post-update` 整篇內容的逐塊比對（比整個區塊）、`block-update` 的 `markup` 模式不變。
  - 最外層不管鍵名都看危險網址（同上面的文章 meta、option）補到其他寫入路徑；更裡層照舊用顯示文字排除。下面這些欄位確定是前台跳脫輸出的文字、不會放進網址，不看網址（HTML、事件屬性、逃出引號照查）：
    - `content-update`、`content-restore`：每個項目的欄位值（項目 → `data` → 欄位）；模型宣告成 `text`／`richtext`（或這兩種的 `list`）、而且欄位名是顯示文字的不看（ys-product-builder 的 `heading` 用 `esc_html()`、`hero_title` 用 `wp_kses()` 只留 `br`、`strong`、`em` 這類）。宣告成 `url` 的欄位不管名稱都看。
    - `rest-request`：每個參數與 `params.meta` 的每個值。媒體的 `alt_text`、留言的 `author_name`、`content`，選單項目的 `attr_title`、`description` 不看。分類項目的 `name`、`description` 照看（WordPress 7.1 的 `core/term-data` 綁定會把名稱放進 `core/button` 的連結）。
    - Elementor 設定：每個設定值；控制項型別是 `text`、`textarea`、`wysiwyg`、而且設定名是顯示文字的不看。
    - Rank Math schema、第三方外掛的非唯讀 ability 的輸入：每個值都看，沒有例外。
    - YS CART：紀錄（建立與修改）、add-on 寫入的 `name`、`title`、`description`、`short_description`、`campaign_name`、`rule_name`、`label`、`seo_*`、`og_*` 不看；商品的 `title`、`short_description`、`seo_*`、`og_*` 不看；規格的屬性名稱、屬性值、規格的屬性對照值不看。設定頁、訂單收件資料、追蹤號、規格修改的欄位每個都看。
  - 網站標題、標語、規格值、規格的屬性對照值是顯示文字：「JavaScript: 入門書」照收（屬性值的鍵 `values`、以屬性名當鍵的值都算顯示文字）。
- **YS CART 商品頁籤與自訂物流**：
  - 商品頁籤（`yscart-global-tabs-update`、`yscart-product-tabs-update`）的內容跟原值比（全站頁籤比同一個頁籤；單件商品自己的頁籤先找標題與內容完全相同的、再照位置；覆寫比這件商品原本的覆寫），只擋新寫或改動的。之後再照 YS CART 的頁籤規則比一次（新的 `<style>`、`<link>`、`<form>` 這類回 `ys_mcp_yscart_html_rejected`，原本就有的只警告），再過 `wp_kses_post()`。
  - 頁籤標題、自訂物流（`yscart-custom-shipping-update`）的名稱與說明是前台跳脫輸出的文字，不看網址（HTML、事件屬性、逃出引號照查），也跟原值比。
- **擋不到的**：短代碼與動態區塊在前台算出來的 HTML、前端框架的指令屬性（Alpine `x-init`、htmx `hx-on`…）、CSS 蓋版或外部樣式表、外部連結與追蹤像素、`data:image/svg+xml` 圖片、`core/embed` 的嵌入（WordPress 會放進沙盒 iframe）。這些靠核准與審稿。另外還有這些限制：
  - 斷詞用 `WP_HTML_Tag_Processor`（HTML 規則）；命名空間與不生效容器另用 `WP_HTML_Processor` 判斷（內容有 `svg`、`math`、`template`、`noscript`、`object`、`applet` 而且有發現時才跑，600 KB 約多 1 秒）。`WP_HTML_Processor` 不支援的結構（表格裡的 foster parenting、跨段落的格式標籤重建，例 `<p><b><i>x</p>`）之後的發現沒辦法確定在哪裡，改用整份內容比對：內容有改，原本只警告的舊發現也會變成拒收（寧可多擋）。WordPress 太舊、沒有 `WP_HTML_Processor::get_namespace()` 時一樣。其他解析差異（例如新版瀏覽器的可自訂 `select`）擋不到。
  - 宣告式 shadow DOM 掛不掛得上，只記宿主元素的標籤、同一個宿主裡第幾個、mode 對不對；自訂元素的定義（例如 `attachShadow` 被停用）不知道。
  - `<style>` 裡寫標籤樣子的文字會被當成藏標籤擋，少量誤擋：`content:"<b"`、`/* <br> */`、`content:"<?"`（在 `svg`／`math` 裡它們會被當成標記，HTML 裡其實不會）。請改用 `\3c`（CSS 跳脫）或拿掉。
  - 區塊屬性 JSON、HTML 屬性與各工具裡層的 JSON 鍵，網址判斷靠「顯示文字的鍵名清單」：模組把文字鍵（例如 `title`、`data-title`）原樣輸出成連結網址時，那個鍵的 `javascript:` 不會擋。沒有改成「值是 `javascript:` 開頭就擋」：「JavaScript: 入門書」這種書名、課名會被擋；只擋看起來像程式碼的又能繞過（`javascript:name` 照樣是會執行的網址）。
  - 最外層一律看網址的地方，顯示文字也會被擋：第三方 ability 的輸入、分類項目的名稱與描述（`rest-request`、`term-create`／`term-update`、`terms-assign` 用名稱新建）、YS CART 設定頁與訂單收件資料，值是「JavaScript: …」開頭的文字會被當成網址拒收。
  - `block-update` 的陣列項目沒有 `uid`／`id` 時照位置對應：同一次又改內容又換位置（或在前面插入項目），殘留欄位會跟別的舊項目比，可能被當成新的擋下。請帶 `uid`，或分兩次改。
  - `post-duplicate` 複製內文時不跟目前的內容比（原文本來就在站上）。
  - 第三方 ability 只檢查輸入，不知道它把參數寫到哪裡、會不會轉換。
  - 會讀資料的短代碼只看透過 MCP 寫進去的值：核心 `core/rss`、`core/latest-comments` 這類輸出外部網站或其他人（訪客留言）資料的區塊，輸出的內容不在範圍。

### 錯誤回應

`tools/call` 的錯誤（輸入驗證、權限、不安全 HTML、待核准、執行失敗）都經同一個出口（`YSProtocol::tool_error()`），格式固定：

- `isError: true`；`content[0]` 是給 AI 看的訊息（跟以前一樣）；`content[1]` 是精簡 JSON `{"code": …, "details": […], "approval_id": …}`（不重複訊息，給只讀文字的客戶端）。
- `structuredContent`：`{"code": "ys_mcp_unsafe_html", "message": "…", "details": [ … ], "approval_id": 12}`。`code` 只會是小寫英數與底線、最多 64 字（其他外掛或 REST 回來的錯誤碼不符時換成 `ys_mcp_error`）。`details`、`approval_id` 沒有就不帶。待核准是 `approval_required`（新開的單）或 `approval_open`（同樣的請求已經有核准單，在等核准或已經核准）。
- `details` 每項是物件，最多 20 項；鍵只會是小寫英數與底線、值只會是字串、數字或布林（字串拿掉 HTML 與主機路徑、截到 200 字、遮蔽秘密）。常見的：
  - 不安全 HTML：`{"kind": "on|url|tag|blockparse|…", "field": "content", "message": "…", "attribute": "onerror", "block_path": "0.1", "block": "core/paragraph"}`（區塊註解解析不了時另帶 `reason`）。這次擋下的全部是危險網址（`kind` 都是 `url`）時，訊息寫「不安全的網址」（例「url 有不安全的網址，沒有寫入：…」），其他情況照舊寫「不安全的 HTML」；錯誤碼一律是 `ys_mcp_unsafe_html`。
  - 區塊檢查：`{"kind": "block_json|block_attrs|greenshift|markup", "field": "content", "block_path": "2", "block": "…", "message": "…", "rule": "…"}`
  - `rest-request` 參數衝突：`{"kind": "param_conflict", "field": "params.id", "message": "…"}`
- 本外掛的 `tools/list` 沒有宣告 `outputSchema`，錯誤帶 `structuredContent` 符合 MCP 2025-11-25；成功的回應照舊。

## 工具包與依賴外掛

| 工具包 | 依賴 | 工具數 | 內容 |
|--------|------|-------:|------|
| core | 無（永遠註冊） | 101 | 網站概況、指引、站方說明（SKILLS）；自訂欄位（`fields-schema`／`-get`／`-update`：已註冊 meta、ACF、JetEngine meta box、模組宣告的欄位，1.4.0；網站管理員開放的其他外掛欄位，1.6.0）；文章批次匯入（`posts-import-preview`、`posts-import`：分類、主圖與內文圖片下載、Rank Math、自訂欄位，1.4.0）；文章與頁面（含自訂類型、複製、排程、垃圾桶、永久刪除、精選圖片、meta、修訂版本、預覽連結）；區塊逐塊編輯（樂觀鎖）；媒體上傳（base64、公開網址）與管理；看試算表（`spreadsheet-read`：媒體庫或網址的 `.xlsx`、CSV，1.6.0）；分類標籤；傳統選單與 Navigation；小工具（`widgets-list`、`widgets-changeset-draft`：只建自訂器草稿，區塊內容跑完整的區塊檢查；授權分組「改全站外觀」）；留言；使用者（建立與改角色永遠要核准、防提權）；網站設定；外掛與主題（啟用、停用、更新永遠要核准，不能安裝）；維護（物件快取、頁面快取單頁或整站清除、transient、排程、除錯記錄）；受控 REST 通道 |
| module | 無（永遠註冊） | 9 | 自建模組自動學習：偵測、側寫、區塊真實範例、文件（唯讀）；模組設定的讀取與葉節點修改（永遠要核准）；模組資料表的結構與唯讀查詢（個資預設遮蔽）。沒有資料表寫入工具 |
| ys-components | 無（永遠註冊，全部唯讀） | 8 | （舊版，已由 module 取代，保留給 0.1 的授權相容）站上 ys-* 外掛的區塊、短代碼、文章類型、樣板與檔案 |
| yscart | YS CART 3.0 以上 | 最多 68 | 後台能做的都能做、動錢的不做：商品（含多規格、批次上架 `yscart-products-import`（每列可帶頁籤，1.4.0）、用檔案匯入 `yscart-products-import-file`（`.xlsx` 或 CSV，背景執行，最多 5,000 件，1.6.0）、庫存原子加減、上下架、複製、垃圾桶、永久刪除；金額位數照商店幣別）、分類、品牌；訂單狀態、備註、追蹤號、帳單收件資料、建物流單、補開發票；會員生日與等級；優惠券、折扣、加價購、購物金活動與規則、會員等級；後台每一個設定頁（1.5.0：供應商總開關、金流與物流設置、各家設定、發票、通知信、頁面對應、限制規則、Webhook、社群登入、附加外掛…；金鑰、密碼只看得到填了沒有，商店代號、匯款帳號只看得到後 4 碼，都不能改）；商品頁籤（全站與單一商品，YS CART 3.0.2 起）；自訂物流；API 金鑰中繼資料（唯讀，不能建立、輪替、看 secret；YS CART 有這個功能時）；add-on 白名單動作；報表、日誌、寄信紀錄、訂閱（唯讀）。YS CART 版本沒有對應功能、或內容權限、智慧搜尋 add-on 不在時少對應工具 |
| ysmenu | YS MENU（API v1） | 3 | 狀態、設定、權限檢查（全部唯讀） |
| yscache | YS CACHE（0.2.0 起可以改；更舊的只能看） | 2 | 後台設定頁的全部設定（`yscache-settings-get`，唯讀：名稱、現值、選項、上下限、頁面快取由誰負責）與修改（`yscache-settings-update`，永遠要核准）。金鑰、編號、人工確認的勾選、由伺服器接管頁面快取、新增或移除 CDN 層不能改，要到後台做。清快取在 core 的 `cache-purge`、`cache-flush` |
| woocommerce | WooCommerce | 22 | 商品、訂單、備註、優惠券、銷售報表；改價、訂單狀態、退款紀錄（不呼叫金流）要核准；批次上架與匯入（1.4.0）：`woocommerce-products-import-preview`／`-import`（列資料，最多 50 列）、`-import-file`（`.xlsx`（1.6.0）或 CSV，背景分段）、`import-job-get`／`-cancel`、`products-bulk-status`；上架或改已上架商品只限網站管理員核准 |
| elementor | Elementor | 13 | 頁面與元素讀取、改內容與樣式、插入、移動、複製；刪元素與整頁替換要核准。動態標籤（`dynamic` 參數與 `elementor-dynamic-tags-list`：文章欄位、ACF、JetEngine；會執行程式或讀網址參數、使用者資料的標籤與資料來源不開放，1.4.0）；JetEngine listing 範本可編。給 V3 頁面用（V4 原子元件頁面用 Elementor 官方能力，見下面）；頁面有比正式版新的待發布內容時寫入工具拒絕（`elementor_pending_draft`，1.2.0） |
| jetengine | JetEngine | 8～12 | 自訂內容類型（CCT 模組開著才有：列表、項目列表、存、刪（永遠核准））、選項頁讀寫、關聯查詢與連結、Query Builder 與 listing 範本列表；寫入預設要核准；meta box 欄位接到 core 的欄位工具（1.4.0） |
| greenshift | GreenShift | 12 | 頁面、全域類別、舊式全域類別與模組宣告的樣式類別（唯讀；全域與舊式全域類別撞到模組的都標 `conflicts_with_module`）、調色盤、區塊驗證；建草稿、改區塊、local CSS（類別名撞到偵測到的模組前台 `.css` 裡的類別時警告）；整頁替換與全域類別是破壞性、預設要核准（全域類別 1.4.0 起不在永遠要核准，可以改自動；1.7.2 起名稱由 AI 照命名法則決定，要限定開頭用 filter `ys_mcp_greenshift_class_prefixes`；`class-upsert` 一併同步 GreenShift 的 `greenshift_global_classes`） |
| rankmath | Rank Math | 13～24 | 文章 SEO 讀寫（含麵包屑標題、基石內容、主要分類、唯讀 SEO 分數）、索引設定（破壞性）；分類項目 SEO 讀寫（Rank Math 有 SEO 欄位的分類法都可以，含自訂分類法；改 robots、advanced_robots 或 canonical 一律核准）；作者頁 SEO 讀寫（`author-seo-get`、`author-seo-update`）；社群分享讀寫（`social-get`、`social-update`，文章、分類項目、作者頁）；schema 讀寫與刪除（`post-schema-delete` 一律核准）要 Schema 模組開著；全站設定（`settings-get`、`settings-update`，白名單、不回金鑰，寫入一律核准）與模組開關（`modules-list`、`module-toggle`，一律核准）；轉址（`redirects-list`／`-get`／`-create`／`-update`／`-delete`）、404 紀錄（`404-list`、`404-delete`）、IndexNow（`indexnow-submit`，一律核准）在對應模組開著時才有 |
| multilingual | TranslatePress（部分工具要 ys-translatepress-addons） | 5～11 | 字串讀寫、偵測；add-on 開著時另有顯示規則、slug、AI 翻譯（永遠要核准） |
| content | 有外掛宣告結構化內容模型（例：ys-product-builder 1.32.0 以上） | 4 | 區塊存在 post meta 的建構器：`content-models-list`、`content-get`（唯讀）、`content-update`（ops：update、insert、move、delete；已發佈或有 delete 要核准）、`content-restore`（一律要核准）；寫前備份、讀回比對、渲染檢查 |
| updraftplus | UpdraftPlus（免費版即可） | 3 | 最近的備份與遠端儲存類型（唯讀）、觸發只備份資料庫（預設要核准，回傳工作 ID，在背景跑）、查備份進度（唯讀）；不提供還原、刪除備份、改設定。破壞性操作核准後先備份見「破壞性操作前先備份」 |
| blocksy | Blocksy 主題（或子主題）啟用中 | 8 | 讀取：`blocksy-settings-get` 讀主題設定（頁首選單綁定與層數、下拉寬度與互動、調色盤、容器寬度、內容樣式；要 `edit_theme_options`）、`blocksy-post-options-get` 讀單篇版面設定（要 `read_post`），都回 `revision`；輸出遮蔽秘密、上限約 60 KB。寫入（1.1.0，授權分組「改全站外觀」，要 `edit_theme_options`）：只走 WordPress 自訂器草稿，`blocksy-changeset-draft`（白名單：頁首頁尾建構器的元件與擺放、黏住與透明頁首、調色盤、字型、容器寬度、各頁型版面；帶 `based_on_revision`）、`blocksy-changeset-get`、`blocksy-changeset-discard`、`blocksy-changeset-publish`（1.4.0 起是寫入，依授權設定，預設自動；發布前存快照、發布後逐鍵讀回）、`blocksy-restore`（一定要核准；預設只換回那次改到的鍵，`full` 才整份換回）、`blocksy-post-options-update`（單篇設定白名單鍵）。小工具草稿的發布也用這裡的工具 |

工具數是定義數（core 含 SKILLS 的兩個；「最多」與範圍＝依 add-on 或模組開關而定）。站上實際註冊的工具用 `wp ys-mcp tools` 列出。

### 預設組合補充

- rankmath 工具包都在「SEO」組合裡，唯讀的那幾支另在「唯讀」；只有 `rankmath-module-toggle`（開關 Rank Math 模組）算網站管理，只在「全部」組合。
- `blocksy-settings-get`、`blocksy-post-options-get`、`blocksy-changeset-get`、`widgets-list`：「唯讀」組合（所有唯讀工具都在裡面）。Blocksy 的寫入工具與 `widgets-changeset-draft` 算網站管理，只在「全部」組合。
- `updraftplus-status`、`updraftplus-job-status`：「唯讀」組合；`updraftplus-backup-db` 只在「全部」（網站管理類）。授權頁在「YS MCP：UpdraftPlus 備份」分組。
- `cache-purge`（1.1.0）：跟 `cache-flush` 一樣只在「全部」（網站管理類），要 `manage_options`，剛授權時是自動（不用核准）。

依賴外掛沒啟用時，該工具包不註冊，授權也不會出現在 tools/list。第三方外掛註冊的 ability 也會出現在授權清單（預設不授權；沒有 annotations 的視為破壞性。1.2.0 起 `elementor/` 的 ability 如果 `meta.mcp.type` 是 `resource`、又沒寫 `readonly`／`destructive`，算讀取：MCP 的資源是唯讀的，Elementor 4.4.2 的 7 支資源都沒有輸入參數、只回資料。這個宣告是提供者自己寫的、會把風險放鬆，所以只認核對過的 `elementor/`，其他命名空間沒寫 annotations 的資源照舊當破壞性，要當讀取請提供者寫 `readonly: true`）。ability 宣告 `meta.mcp.public = false`（或 `meta.mcp` 不是陣列）的不列、不能授權、已存的授權也叫不到，照官方 MCP Adapter 的規則；沒寫 `meta.mcp.public` 的照舊可以授權（不看頂層 `meta.public`）。

### WordPress、WooCommerce 與 Elementor 官方 abilities

YS MCP 不內建官方的 MCP Adapter 伺服器、不開第二個 MCP 端點；WordPress 核心（`core/*`）與 WooCommerce 10.9 起內建的商品、訂單 abilities（`woocommerce/*`）照第三方 ability 的方式列出，一樣要逐一授權、受存取政策與綁定帳號權限限制、寫入過不安全 HTML 與網址檢查、照模式核准、寫稽核。MCP 工具名是 ability 名稱把 `/` 換成 `__`（例 `woocommerce__products-query`）。

- **分組**：授權頁與個人頁把 `core/` 開頭的放在「WordPress 官方能力」（`ys-official:wordpress`）、`woocommerce/` 開頭的放在「WooCommerce 官方能力」（`ys-official:woocommerce`）、`elementor/` 開頭的放在「Elementor 官方能力」（`ys-official:elementor`，1.2.0；跟本外掛的「YS MCP：Elementor」工具包分開），排在本外掛與自建模組後面、其他第三方前面。授權頁的說明只顯示前三行（最多 200 字），長的按「看完整說明」在捲動框裡看全文；給 AI 的 tools/list 說明不截。
- **預設組合**：唯讀的（`readonly` annotation）照舊在每個組合；`woocommerce/` 命名空間或類別是 `woocommerce` 的寫入與破壞性 ability 算商店類，在「商店管理」組合。
- **預設模式**：照 annotations（`readonly`＝讀取、`destructive: false`＝寫入、`destructive: true` 或沒寫＝破壞性，破壞性預設要核准）。另外：
  - `woocommerce/order-update-status` 永遠要核准（見上面「永遠要核准」）。
  - 條件核准（ability 沒有自己宣告 `ys_approval_when` 時套用，只會更嚴）：`woocommerce/order-add-note` 的 `customer_note` 為真（照 WooCommerce 的 `(bool)` 轉型，字串 `"false"` 也算）、`woocommerce/product-create` 沒帶 `status`（WooCommerce 預設直接上架）或 `status` 不是 `draft`／`pending`／`private`、`woocommerce/product-update` 有 `regular_price`／`sale_price` 或 `status` 改成 `draft`／`pending`／`private` 以外、`woocommerce/product-delete` 的 `force` 為真。工具說明會寫出條件。
- **Elementor 官方 abilities（Elementor 4.4 起打開它的 MCP 時註冊，1.2.0）**：
  - 永遠要核准、只有網站管理員能核准的 16 支：`publish-document`、`manage-revisions`、`manage-classes`、`manage-global-variable`、`manage-default-styles`、`manage-component`、`manage-experiments`、`clear-cache`、`upload-media`、`request-media-upload`、`enable-agent-ready`、`create-preview-link`、`get-system-info`、`reorder-classes`（改全域類別的優先順序＝全站樣式）、`manage-site-parts`、`manage-form-submissions`。
  - annotations 跟說明對不上的照說明調嚴：Elementor 4.4.2 把 `manage-site-parts`（說明寫能 create、update、delete 頁首頁尾等全站區塊）與 `manage-form-submissions`（說明寫能 `trash`、`update_values` 覆寫表單送出資料）標成 `readonly: true`，YS MCP 當成破壞性（`RISK_OVERRIDES`，只升不降），工具說明寫出原因。沒裝 Elementor Pro 時 `manage-site-parts` 只回升級說明，照樣要核准。
  - 依輸入升級成破壞性、一定要核准（授權設自動也一樣，核准單記破壞性）：`elementor/manage-elements` 的 operations 有 `delete`、`elementor/build-composition` 的 `mode` 是 `replace_children`，以及所有帶文章 ID 的 Elementor 官方寫入工具（`post_id`、`source_post_id`、`operations[].post_id`、`revision_id`、`component_id`／`component_ids`；例 `update-page-settings`、`manage-site-parts`、`manage-revisions`、`manage-component`）的目標是全站區塊（文章類型 `elementor_library`〔頁首、頁尾、單篇與彙整範本、彈出視窗、Kit…〕、`elementor_component`、`e-floating-buttons`、`e_global_class`、`e_default_style`；修訂版與自動儲存先對回原文；filter `ys_mcp_elementor_site_part_post_types` 只能再加）。唯讀工具（例 `get-page-structure`）不升級。一般的 update、move、duplicate、`append` 照授權設定。工具說明會寫出條件。
  - 依輸入升級成破壞性的單只有網站管理員能核准（在「MCP 主控台 → 核准單」，或有主機權限的人用 WP-CLI），跟「永遠要核准」一樣：不是網站管理員的人在「我的核准單」或主控台都不能核准，本來就是破壞性的工具（例 `update-page-settings` 改頁首）也一樣。核准單預覽最前面的紅色警示寫出原因（例「operations 第 2 項是 delete（刪除元素）」「post_id 的目標 #12 是全站區塊（Elementor 範本庫（header））」），列表標「要注意」，AI 收到的訊息也寫原因。開單時不算、重送時才算破壞性的單（例：開單後目標變成全站區塊），不是網站管理員核准的就拒絕（`approval_invalid`，核准單不消耗），也不沿用，要重新開單。
  - 整數 ID 參數（schema 是 `integer` 或 `integer` 陣列、參數名是 `id`、`…_id`、`…_ids`，含 `operations[]` 裡的）只收正整數或純數字字串（例 `12`、`"12"`），非唯讀工具才檢查：WordPress 的 schema 驗證放行 `"12.0"`、`12.0`、`" 12"`、`"+12"`、`"1.2e1"`，Elementor 執行時用 `(int)`／`absint()` 轉成 12（`-12` 用 `absint()` 也是 12），YS MCP 的全站區塊判斷與 `edit_post` 預檢就對不上它實際改的那篇。不合的回 `invalid_input`，不開核准單、不執行。
  - 帶文章 ID 的寫入（`post_id`、`source_post_id`、`operations[].post_id`）先查綁定帳號對那篇的 `edit_post`：沒有或文章不存在就拒絕（`forbidden`），不開核准單、不執行。Elementor 自己的權限檢查只看 `edit_posts`，逐篇的檢查在執行裡面。
  - `publish-document` 會把綁定帳號的自動儲存（待發布內容）整份搬回正式版，不比時間。自動儲存比正式版舊（正式版之後又被改過）時拒絕（`elementor_stale_autosave`），開單前與核准後重送時都檢查，請使用者到 Elementor 編輯器自己處理。
  - 結果頂層 `status` 是 `error`（Elementor 把整批失敗包在成功的結果裡）時回錯誤（isError，代碼 `tool_reported_error`，訊息列出失敗的項目），稽核記失敗；`partial_error` 照舊算成功，稽核註明部分失敗。只看 `elementor/`：其他提供者的 `status` 可能是資料本身，要套用的用 filter `ys_mcp_status_error_namespaces` 加命名空間（以 `/` 結尾，只能加）。
  - Elementor 的官方工具改已發布的頁面時先存成待發布內容（自動儲存修訂版），要 `elementor/publish-document` 才上線。這時 YS 的 `ys-mcp/elementor-*` 寫入工具拒絕這一頁（`elementor_pending_draft`），請 AI 先發布或請使用者在編輯器捨棄，避免之後發布時把 YS 的改動蓋掉。待發布內容是別人留下的時候，綁定帳號發布不到也捨棄不了，訊息改成請使用者聯絡那個人到編輯器處理。
  - 指引：V4（原子元件）頁面用官方工具、V3 頁面用 YS 工具，同一頁不要混用（`elementor` 指引）。
- **依輸入升級風險（給工具作者，1.2.0）**：ability 的 meta 可宣告 `ys_risk_when`（callable，參數是輸入，回 `read`／`write`／`destructive`，null 或空字串＝不改）。只會升不會降，在唯讀守門裡執行、丟例外當破壞性；判成破壞性就一定要核准，而且只有網站管理員能核准（1.6.0：核准單上的原因用 meta `ys_risk_reason`，一句給網站管理員看的白話，例「會改到已上架的商品」；沒宣告寫「這次改的內容影響比較大」）。內建規則（上面的 Elementor 官方工具）也適用時兩邊都跑、取較嚴的。本外掛的 `rest-request` 由動態政策決定，不套這個。
- **封鎖 `mcp-adapter/`**：官方 MCP Adapter 的 `mcp-adapter/execute-ability` 能執行任何已註冊的 ability，等於繞過逐工具的授權與核准，所以整個 `mcp-adapter/` 命名空間不列、不能授權、不在任何預設組合（含「全部」），已存的授權也叫不到（呼叫回 `not_granted`，訊息說明是封鎖）。filter `ys_mcp_blocked_abilities`（完整名稱或以 `/` 結尾的命名空間）只能再加封鎖，本外掛自己的工具不受影響。`wp ys-mcp grant set` 遇到封鎖的 ability 跟後台一樣不存，並印出原因（1.2.0）。
- **inputSchema 攤平**：最上層用 `oneOf`／`anyOf`／`allOf` 的 schema（例 WooCommerce 的 `product-create`、`product-update` 依 `product_type_alias` 分組），列給客戶端時攤平成一個物件：參數取聯集、`enum` 合併、必填取所有分組共同的（`allOf` 取聯集），每個分組都禁止額外參數時才禁止；工具說明補一句「參數依類型有不同組合」。執行時照 ability 原本的 schema 驗證。
- 實測（WooCommerce 10.9.1）：`products-query`、`orders-query` 唯讀；`order-add-note`、`product-create` 寫入；`order-update-status`、`product-delete`、`product-update` 破壞性。WooCommerce 10.9 以前沒有這些 ability。

### 管理員開放的自訂欄位

別的外掛自己寫、沒有註冊的自訂欄位，AI 預設看不到。網站管理員在「MCP 系統設定 → 自訂欄位」選內容類型（文章類型、商品與變體、分類、使用者），看最近 300 件實際有哪些欄位，把要用的開成「只讀」或「可讀可改」、取名稱、選型別（1.6.0）：

- 開放後用同一組欄位工具與批次匯入的 `fields` 讀寫；關掉後立刻看不到。寫入照網站原本的存法（是／否、日期格式）。
- 現有的值是陣列、整包資料、同一件有好幾筆，或存的是程式碼（CSS、JavaScript、PHP）的只能開只讀。密碼、金鑰、登入驗證與付款資料、交易資料、商品變體的 `attribute_*`，以及 WordPress、WooCommerce、Rank Math、Elementor、YS MCP 內部用的欄位不能開。
- 只有 `manage_options` 能改清單；清單存在 `ys_mcp_settings` 的 `open_fields`，每次變更寫一筆稽核（`open_fields_changed`）。
- 使用者的欄位，讀和改都要綁定帳號有 `edit_users`。`_` 開頭的欄位，寫它的外掛在 `register_meta` 給了 `auth_callback` 時照它的規定；沒給的照管理員開放的。

### 受控 REST 通道

沒有專屬工具的外掛 REST API，用 core 的 `rest-routes-list`（列出可授權的路由）與 `rest-request`（以綁定帳號身分在站內呼叫）處理：

- 要另外做「REST 路由授權」（見上面授權概念）；沒授權的路由一律拒絕。工具授權本身一律存「自動」，風險與要不要核准看路由授權（DELETE 預設要核准）。
- 回應照樣遮蔽秘密、截短過長內容；YS MCP 自己、Abilities API、其他 MCP 伺服器、`/batch`、`/wp/v2/settings` 等永遠不能授權。1.2.0 起路徑有任何一段等於 `mcp` 或以 `mcp-` 開頭的（例 `/elementor/mcp`、`/elementor/v1/mcp-proxy`、`/elementor/v1/mcp-media-upload`）全部方法都封鎖：這類是其他 MCP 端點或 MCP 代理，一條路由就能執行任一能力，會繞過逐工具的授權與核准。授權頁不能勾，已存的授權呼叫時拒絕（`ys_mcp_rest_blocked`）。這是看路徑的盡力判斷：路徑有 `mcp` 段或 `mcp-` 開頭段的一般路由也會被擋（例代稱是 `mcp-landing` 的範本 `/wp/v2/templates/<佈景>//mcp-landing`），路徑裡沒有這種段的 MCP 伺服器擋不到（例 `/ai/v1/streamable-mcp`），授權 REST 路由前請自己確認那條路由是什麼。
- 沒有讀回比對與人看的核准預覽；有專屬工具的事（文章、區塊、WooCommerce、YS CART…）請用專屬工具。指引：`rest`。

### 自建模組

- **註冊點 `ys_mcp_register`（自建模組請用這個）**：外掛、mu-plugin 或子主題在 action `ys_mcp_register` 裡呼叫 `$registrar->module( '<自己的代稱>', [ 'contract' => 1, ... ] )`，自己宣告 `name`、`description`、`prefixes`、`post_types`（開放自己的不公開類型）、`content_models`（同 `ys_mcp_content_models` 的格式）、`options`（可讀的設定與可改的鍵 schema）、`tables`（可讀的表、欄位白名單、個資欄位）、`closed_tables`（1.7.0，永不開放的表，任何情況都查不到）、`abilities`（認領自己的工具，可宣告預設要核准或永遠要核准）、`style_classes`（自己前台 CSS 裡的設計類別，GreenShift 工具列成可用類別、驗證時不報 `unknown_class`、全域類別不准同名）、`class_prefixes`（前台類別不是身分前綴開頭時宣告自己的類別前綴，例 `acme-`，最多 5 個；不能是保留開頭或 Bootstrap、Tailwind、Font Awesome 這類工具類前綴，別的模組沒用、自己的 `.css` 有、站上其他啟用中的外掛與佈景的 `.css` 沒有才採用，之後 `style_classes` 可以用這個開頭；掃描結果存快取表）與說明（`summary`、`docs`、`block_docs`、`examples`…）。宣告了 `class_prefixes` 或 `style_classes` 的模組，它可以用的類別開頭（採用的類別前綴，與身分前綴、宣告的前綴換成連字號，例 `acme-`、`ys-acme-`）就是保留前綴：GreenShift 的本頁 local 類別與 `class-upsert` 拒收這些開頭，`markup-validate` 對沒宣告的這種類別提醒由模組自己輸出、不要手寫，`site-info`、`classes-list` 列 `reserved_prefixes`；被排除的模組照樣保留。
  - 身分看呼叫的檔案、不信自報；每一項都核對是不是自己的（前綴、自己註冊的類型、自己資料夾裡的 callback），不通過只拒收那一項、記原因。宣告不等於授權，代理照樣要逐項授權；宣告只會讓規則更嚴。YS CART、YS MENU、YS CACHE、YS MCP、Hub 是內建產品不收；封鎖清單（核心與金流設定、交易類型、YS MCP 自己的設定與表）解不開。
  - 身分比完整 id（外掛資料夾、單檔外掛、mu-plugin、佈景）：站上有同代稱的別的外掛、mu-plugin 或佈景時整筆不收（`slug_collision`；只差大小寫的資料夾也算）；符號連結裝的外掛用核心的 `$wp_plugin_paths` 對回外掛資料夾，mu-plugin 與佈景的符號連結也對得回。同一外掛的停用副本（主檔識別字與 Text Domain 完全相同）不算別人的，後台記一筆提醒 `inactive_copy`。補的前綴要是模組自己原始碼定義的常數、類別、函式名稱開頭，不能蓋到 WordPress 核心 option 或落在別的外掛（含已安裝外掛主檔定義的常數與類別前綴、常見第三方前綴）底下；宣告的 option 不能是核心 option。`approval: always`／`approval` 只看收下的註冊，模組被排除在模組清單外、或認領核對沒過時照樣有效（只會更嚴）。
  - 有註冊的模組不再靠偵測猜（不會因為是產品清單或內嵌 Hub Client 被排除，但產品型外掛的設定照樣唯讀、表不開放）；option、資料表、工具只看宣告；跟舊 filter 同鍵時以註冊為準。沒註冊的模組照下面的偵測規則。
  - 1.7.0 起，成功註冊過的模組之後註冊沒有生效（回呼拋出例外、沒有掛上、代稱寫錯、撞名、契約版本不支援）時，模組專用的設定工具（`module-options-get`、`module-option-patch`）與資料表查詢不開放它的內容，不會退回自動偵測；它前綴的設定與表也不會算到前綴比較短的別的模組。通用的 `option-get` 另外授權，不受影響（密碼、金鑰照樣遮）。宣告過永遠要核准的工具照樣永遠要核准；不知道宣告了什麼的，它自己的非唯讀工具一律永遠要核准。修好就恢復；確定不再註冊時，網站管理員在「模組註冊」按「改回自動偵測」（永不開放的表、永遠要核准的工具還留著，要另外清）。前綴、永不開放的表與工具的核准等級記在設定表 `module_memory`，內容變了才寫。
  - 1.7.0 起，只在後台頁面掛註冊的模組，後台收得到、AI 連線收不到：AI 連線時會記下來，「模組註冊」列出「AI 連線時沒有註冊到」與處理方法；AI 連線收到之後自動消失。
  - 後台「MCP 系統設定 → 模組註冊」列出已註冊的模組、每一項採用或拒收的原因、註冊問題，以及操作說明（範例程式、鍵、安全規則）。完整規格：`docs/module-contract.md` 第 0 節。
- **偵測**：啟用中的外掛、mu-plugins、目前的佈景符合任一條就算模組：代稱是 `ys-` 開頭、作者是 YANGSHEEP（或設定頁的「作者名」）、不是 WordPress.org 外掛而且外掛／作者／更新網址的主機是本站或自家網域（yangsheep.com.tw、yangsheep.art，可在設定加）、目前佈景是子佈景、設定頁「一定要算」。排除：YS MCP 自己（一定要算也不行）、設定頁「一定不算」、YS 產品型外掛（YS CART 系列、YS MENU、金流物流與翻譯外掛等內建清單，以及內嵌 YS Plugin Hub Client 的外掛；「一定要算」可以蓋過）。filter `ys_mcp_modules` 可再調。
- **側寫**：區塊（block.json、站上用了幾次、放在哪個父區塊）、pattern、短代碼、文章類型與 meta、分類、REST 路由、Abilities、option（名稱前綴與 register_setting；名稱寫成常數 `self::OPTION`、`Foo::OPTION` 時從模組原始碼的 `const OPTION = '…'` 換成字串）、資料表（名稱前綴）、後台頁（管理員進過一次後台後用快照，否則掃原始碼）。靜態部分快取 12 小時（快取表 `ys_mcp_cache`），外掛版本或啟用清單改變就失效；`module-*` 工具呼叫時另外比對模組資料夾的檔案指紋（PHP 與 block.json 的路徑、修改時間、大小；略過 vendor、node_modules，最多 2000 檔、6 層），同版本改了檔案也會重掃。option 與資料表每次即時查。
- **給 AI 的指引**：`modules`（教學順序）與 `site-modules`（這個站的模組手冊，即時產生；option、資料表、後台頁只給有 manage_options 的帳號看）。
- **initialize 的模組清單**：代理有 `module-*` 工具的授權時，initialize 的 `instructions` 列出站上的模組名稱與區塊命名空間（例 `ys-acme/*`，取自 block.json、已註冊的區塊），最多 10 個，並提示寫內容時優先用這些元件、先用 `module-profile`／`module-block-example` 看範例。
- **GreenShift 全域類別撞模組 CSS**：`greenshift-class-upsert` 的類別名稱是模組前台 `.css` 裡的類別選擇器時拒收（`class_in_module_css`，寫出模組與檔案；偵測到的模組與已註冊但被排除的模組都看），`markup-validate` 也回這個代碼。
- **區塊**：`module-block-example` 回站上真實用法（首頁、頁面優先，含外層容器），可用 `kind`（與 `kind_attribute`）只看某個版型；站上沒有這個區塊（或版型）的實例時，先給模組在 `ys_mcp_module_profile` 的 `extra.examples` 提供的範例（`profile_examples`，`source: profile`），再依序給模組自己的範本檔（template 陣列，空物件 `{}` 保留成物件）、block.json 的 example、屬性骨架。core 的區塊工具對模組區塊加嚴：沒宣告、站上也沒用過的屬性直接拒收；陣列屬性的子欄位有定義時（block.json 的 `items.properties`／`default`／`example`、模組範本、範例、`block_docs` 的 `items[欄位/…]`），沒宣告的子欄位也拒收、子欄位型別照定義核（見 `docs/module-contract.md`）；物件屬性（例 `x`）的子鍵同樣核，`block_docs` 寫成 `x.count`。`post-create`／`post-update` 的 `content`、GreenShift 的頁面寫入、媒體與商品描述、`rest-request` 寫文章內容時，有區塊註解就跑同一套檢查。改既有內容時只擋這次新增或改動的部分：整篇內容跟資料庫逐塊比，沒變的區塊（名稱、屬性、自己的 HTML 都相同）不合規只警告；`block-update` 的 `attrs_mode=merge` 只擋這次送來的鍵，沿用的舊鍵不合規只警告並列出鍵名，要清掉用 `attrs_mode=replace` 或把鍵設成 `null`（物件子鍵用點路徑 `"x.category": null`）。
- **設定**：`module-option-patch` 只改既有的葉節點、型別不能變、不能新增或刪除鍵（register_setting 的 schema 允許才可以）、遮蔽值不能寫回、帶 `expected_hash` 樂觀鎖，永遠要核准，執行後讀回。
  - 模組自己的 `ys_` 開頭設定（例如模組 ys-acme 的 `ys_acme_company`）可以改：名稱要對得到這個模組的識別字，而且不會被已安裝的產品型外掛（YS CART 與 add-on、YS MENU、YS MCP、內嵌 Hub Client 的外掛等，含停用中的）認走；兩邊都對得到時當產品設定拒收。
  - 產品型外掛的設定一律不能改；`ys_mcp_`、`ys_hub_`、`ys_ec_`、`ys_cart_`、`ys_admin_menu_`、`ys_provider_`、`ys_capability_`、`ys_methods_` 與核心、金流、暫存類照 option 封鎖清單擋。
  - core 的 `option-update` 照舊不能改任何 `ys_*`。
- **資料**：`module-table-describe`、`module-table-query` 只讀、欄位白名單、全程 prepare、LIMIT 上限 100；欄名或註解像個資的（姓名、email、電話、地址、身分證、病史、過敏、飲食、用藥、健康狀況、LINE 帳號…；商品自己的過敏原標示、飲食建議、用藥提醒不算）預設遮蔽，`show_pii=true` 要 manage_options；秘密欄位永遠遮蔽、不能當條件。個資表、鍵值表與秘密遮蔽的判斷看整張表、整列（白名單外或沒選的文字欄位也拿來判斷，不輸出）；鍵值表的鍵欄位由欄名與表結構決定（`setting_key`、`option_name`…），鍵是秘密名稱的那一列值欄位一律遮蔽，不看值長得像什麼。**改資料要靠模組自己提供的 Abilities 或 REST**，規範與完整範例見 `docs/module-contract.md`；模組的 ability 在代理頁歸在「自建模組：模組名稱（代稱）」群組下。
- filter `ys_mcp_module_profile`（相容做法）：模組補說明、範例、操作清單、`readonly_options`（只能更嚴）、`open_post_types`（開放模組自己的不公開類型給文章工具）。有註冊的模組：說明同鍵以註冊為準，`open_post_types` 改看註冊的 `post_types`。

### SKILLS：用檔案寫給 AI 的說明

站方、外掛或主題作者把 Markdown（YAML 前言寫 `name`、`description`，選填 `applies_to`、`order`）與 `.json` 區塊範例放進資料夾，
AI 連線時就看得到整站通用的說明清單，需要時用 `skill-get` 讀全文。三層來源，同名時 站台 ＞ 模組 ＞ 共用（被蓋掉的標 `shadowed`）：
站台層 `wp-content/ys-mcp-skills/`（多站子站另讀 `sites/<站台 ID>/`）、模組層（每個啟用中的外掛與主題根目錄的 `ys-mcp-skills/`，產品型外掛也讀）、
共用層（YS MCP 內附的指引）。只讀檔、不執行，一層子資料夾、每個資料夾 50 檔／單檔 200 KB／合計 1 MB，符號連結不跟隨，去私用區字元、遮蔽像金鑰的字串。
後台「MCP 系統設定 → SKILLS」唯讀列出三層、被蓋掉的版本與檔案錯誤。完整規格：`docs/skills-spec.md`；模組作者看 `docs/module-contract.md` 第 8 節。

| 工具 | 風險 | 用途 |
|------|------|------|
| `skills-list` | 唯讀（`read`） | 列出 skills（`name`、`description`、`layer`、`source`、`applies_to`、`shadowed`），可用 `block`、`post_type`、`pack`、`layer` 篩選；另附 `.json` 範例清單與檔案錯誤 |
| `skill-get` | 唯讀（`read`） | 依 `name` 讀全文；給 `layer` 可讀被別層蓋掉的版本。回 `content`、`source`、`layer`、`size` |

- 兩個工具在 core 包，包含在「唯讀」與所有預設組合，照樣走授權、存取政策、稽核。
- 代理有 `skill-get` 授權時：initialize 的 `instructions` 附整站通用 skills 的 `name：description`（最多 20 條、3000 字內）；
  `module-block-example`、`blocks-get`、`block-update`、`block-insert`、GreenShift 與 Blocksy 的唯讀工具的回應附 `related_skills`（`applies_to.blocks` 或 `packs` 對得上的名稱）。
- `module-block-example`：站上沒有實例時先給 `.json` 範例（`skill_examples`，`source: skill`），再給 profile 範例；不是自建模組的區塊有 skill 範例也回。
- **內附的入門 skill**：共用層多四份有 YAML 前言的 skill，站台層、模組層的同名檔可以覆蓋：
  - `wordpress-basics`（WordPress 入門，一律提供）、`wp-block-markup`（區塊標記參考）、`wp-block-style`（用主題的 preset、常見錯誤、無障礙）；後兩份 `applies_to.blocks` 是 `core/*`，用到核心區塊時會出現在 `related_skills`。
  - `woocommerce-basics`（WooCommerce 入門，WooCommerce 工具包啟用時才提供），附 YS MCP 工具與 WooCommerce 官方 abilities 的對照。
  - initialize 的 `instructions` 一律提示先讀 `wordpress-basics`；有 WooCommerce 工具包、沒有 YS CART 工具包時另提示 `woocommerce-basics`；有 YS CART 工具包時改提示先讀 `yscart` 指引、不要套用 WooCommerce 的觀念。代理有 `skill-get` 授權時建議用 `skill-get` 讀（拿到站方改寫過的版本），沒有時用 prompts、resources 或 `guide-get`。
  - prompts、resources、`guide-get` 給的是拿掉前言的本文。來源與授權見「第三方授權」。
- 索引快取 12 小時（快取表 `ys_mcp_cache`），`skills-list`、`skill-get`、initialize、後台分頁時比對檔案指紋，改了檔就重建。

### 結構化內容

給「把頁面內容存成 post meta 裡一串區塊」的建構器用。外掛用註冊點 `ys_mcp_register` 的 `content_models`（建議）或 filter `ys_mcp_content_models` 以 PHP 宣告模型（文章類型、meta、格式 json 或 php-serialized、區塊鍵名、欄位 schema、預設值，選填自己的清理、存檔、渲染檢查），content 工具包才註冊。完整契約見 `docs/content-model.md`，給 AI 的指引是 `content`。

| 工具 | 風險 | 權限 | 預設組合 |
|------|------|------|----------|
| `content-models-list` | 讀 | `edit_posts` | 唯讀、內容編輯、全部 |
| `content-get` | 讀 | 這篇的 `edit_post`（跟 `post-get` 一樣） | 唯讀、內容編輯、全部 |
| `content-update` | 寫 | 這篇的 `edit_post` | 內容編輯、全部 |
| `content-restore` | 寫 | 這篇的 `edit_post` | 內容編輯、全部 |

- **改法**：`content-get` 回每個區塊的 `uid` 與整份的 `content_hash`；`content-update` 帶 `expected_hash` 與 `ops`（update 逐欄合併、insert 帶預設值與位置、move、delete）。只收 schema 宣告過的欄位，型別、長度、範圍、選項、媒體 ID 都驗證；一個不對整批不寫。
- **核准**：已發佈、排程、私密的文章任何改動，或 ops 有 delete，一律要核准（授權設自動也一樣）；`content-restore` 一律要核准、一定要指定 `backup_id`；core 的 `post-update` 把已發佈、排程、私密的文章改狀態（例如改回草稿）也要核准。核准單逐個操作列出改前 → 改後（長欄位截短）、刪除的區塊內容與清理警示。
- **安全網**：寫前把 meta 原始字串存進 `{prefix}ys_mcp_backups`（每篇每個模型留 20 份、最多 90 天，寫入成功後才清舊的，不放 wp_options）；同一篇同時只有一個寫入（資料庫 `GET_LOCK`，等 5 秒拿不到回 `ys_mcp_content_busy`）；寫入後讀回比對、跑模型的渲染檢查，不符或出錯時，內容還是這次寫的才寫回原字串，已被別人改過就不蓋掉、回錯並附備份編號。值含遮蔽字串一律拒收。格式照原樣（JSON 的跳脫與縮排、空物件 `{}`；PHP 序列化不會變 JSON）。
- **不開放**：交易類型、不公開的自訂類型、結構性核心類型（附件、修訂版本、範本…）不能當模型。
- **ys-product-builder**：YS MCP 不內附轉接器；ys-product-builder 1.32.0 起自己用註冊點宣告 `ys_product` 的 `_ys_pb_blocks`（清理、存檔、渲染用外掛自己的方法）。1.31.0 以前的版本沒有這個模型，要升級。

### 給工具作者：驗證與預覽

- ability 的 meta 可宣告 `ys_validate`（callable，參數是輸入，回 true 或 WP_Error）：開核准單前呼叫，不合法就不開單。執行時請自己再檢查一次。
- filter `ys_mcp_approval_preview`（`$preview, $ability_name, $input, $ability`）回 `['summary' => '…', 'rows' => [['label' => '…', 'value' => '…', 'tone' => 'normal|warning|danger']], 'warnings' => ['…'], 'notes' => ['…']]`，顯示在核准頁（warnings 是要先看的後果，notes 是灰字說明）；自家工具用 meta `ys_preview`。
- ability 的 meta 可宣告 `ys_risk_when`（1.2.0）：依輸入升級風險，見上面「依輸入升級風險」。
- 驗證與預覽都在唯讀守門裡執行：經過 `$wpdb` 的寫入查詢會被擋下並註記；失敗或丟例外不影響開單。

## 已知限制

- WordPress 裝在子目錄時，根目錄的 `/.well-known/…` 不經過 WordPress，要在主機另外轉送；客戶端也可以讀 401 標頭裡的 `resource_metadata`（指向子目錄下的網址）。
- 網站在 CDN 或反向代理後面時，IP 白名單與動態註冊限流看到的是代理的 IP，要用 filter `ys_mcp_client_ip` 換成可信的來源 IP（由站台自己驗證）。
- OAuth 只收 https 與本機 http 的回呼網址；自訂 scheme（例如 `cursor://`）的客戶端請用代理金鑰。
- ysmenu 工具包只有唯讀工具。
- 破壞性操作前先備份（UpdraftPlus）：只有要核准的單會先備份，授權設成自動的破壞性工具不會；升級到 1.1.0 前就建立、升級後才核准的單也不會；引用時間內的變動不在被引用的那份備份裡；備份靠 WP-Cron 開始，網站關掉 WP-Cron 又沒有系統排程時，排隊超過備份逾時（至少 5 分鐘）就算失敗；每次備份都算進 UpdraftPlus 的資料庫保留份數，較舊的好備份會被輪替掉；逾時只是不執行，UpdraftPlus 那邊的備份可能還在繼續跑。
- 唯讀守門只擋經過 `$wpdb` 的寫入；寫檔、外部 API、外部物件快取不在範圍內。
- 有外部物件快取時，1.0.0 以前的測試版留下的 transient（`ys_mcp_mod_*`、`ys_mcp_skills_*`、`ys_mcp_comp_*`）只在物件快取裡，升級與解除安裝都列舉不到，要等它自己過期（最長 12 小時，新版不會再讀）。
- 資料表版本改存設定表後，每個請求多一個設定表的主鍵查詢（原本是自動載入的 option，不用查）。
- 快取表單筆值上限 8 MB（JSON），超過就不快取、每次重算；資料庫的 `max_allowed_packet` 比這個小時，寫入語句超過 1 MB 才讀一次 `@@max_allowed_packet`，超過（扣 64 KB 餘裕）就不寫、同鍵的舊值刪掉；寫入失敗也刪舊值，不會留著過時的值。
- 資料庫 `GET_LOCK`（結構化內容寫入鎖、AI 翻譯鎖）要在主庫上拿：裝了 HyperDB／LudicrousDB 這類讀寫分離的 drop-in 時，拿鎖與放鎖前呼叫 `send_reads_to_primaries()`（新版 LudicrousDB）或 `send_reads_to_masters()`（HyperDB、舊版 LudicrousDB），那個請求之後的讀取也都走主庫。兩個方法都沒有的讀寫分離 drop-in 不支援（鎖可能拿在讀庫上、擋不住同時寫入）。
- `media-upload` 收 base64，受 MCP 請求大小限制（約 1 MB），大檔請用 `media-sideload`（公開網址）。
- 讀 `.xlsx`（1.6.0）要 PHP 有 XMLReader 與 zip 擴充，沒有時請另存成 CSV。公式不重算，用檔案裡存好的結果；放在檔案裡的圖片讀不到。一格最多 50,000 字，20 秒內讀不完的檔案要分成幾份。`spreadsheet-read` 用前 50 列的欄名、以及整格是 Email 或手機號碼來判斷要遮的內容，沒有欄名、名稱很特別或夾在一段文字裡的擋不到。
- `media-sideload` 與 yscart 的圖片網址要 WordPress 用 cURL 傳輸、而且沒設 HTTP 代理（要鎖定與核對實際連線的 IP 防 DNS rebinding）；不符合時一律拒收，請改用 base64 或媒體庫 ID。
- YS CART 的供應商總開關關著時，YS CART 不產生它的設定頁，`yscart-settings-get` 回 `ys_mcp_yscart_provider_disabled`；先用 `providers`（電子發票是 `invoice_providers`）打開，1.5.0 起可以經 MCP 做。
- YS CART 3.0.1～3.0.3 的後台訂單備註沒存進資料庫；`yscart-order-note-add` 讀回失敗時照實回報，要等 YS CART 修正。
- Elementor 官方能力（1.2.0）：`elementor/publish-document` 發布的是綁定帳號自己的自動儲存（Elementor 的做法，不看時間新舊；比正式版舊的 YS MCP 拒發，`elementor_stale_autosave`），別人留下的待發布內容要那個人自己發布或捨棄；Elementor 的 MCP 沒有捨棄待發布內容的工具，要請使用者在編輯器處理。單一入口模式打開後，`request-media-upload` 給的上傳網址不能用。
- 其他 MCP 端點的封鎖（受控 REST 通道的「路徑段 `mcp`／`mcp-` 開頭」、單一入口模式）是看路徑的盡力判斷：路徑有 `mcp` 段的一般路由也會被擋（例代稱剛好是 `mcp` 或 `mcp-` 開頭的範本），路徑裡沒有這種段的 MCP 伺服器擋不到（例 `/ai/v1/streamable-mcp`、`/acme/v1/agent`）。要完全只經 YS MCP，請停用或關掉其他 MCP 外掛的端點。
- REST 通道只有路由授權、封鎖清單、遮蔽與截短，沒有專屬工具的讀回比對與核准預覽；有專屬工具的事請用專屬工具。
- `plugin-update`、`theme-update` 需要網站能直接寫檔（filesystem method 是 direct）；要 FTP 帳密的主機不支援。
- 自建模組：設定名稱同時對得到模組與產品型外掛的識別字時（例如模組設定的開頭剛好跟站上某個產品型外掛的識別字相同），`module-option-patch` 當產品設定拒收，只能到模組後台改。
- 自建模組：後台頁清單要管理員進過一次後台才有完整快照；沒有快照時掃原始碼，動態組出的頁面代稱列不出來。
- 自建模組：個資欄位用欄名判斷，欄名取得很怪的個資擋不到（有個資欄位的表，JSON／序列化的格子整格遮蔽）。
- 自建模組：資料表有名稱不是英數與底線的文字欄位（中文、空白、連字號…，白名單外的也算）時，整張表不能查（`ys_mcp_table_odd_column`）；要開放請改欄名或提供模組自己的 ability。
- 自建模組：前綴核對的「自己原始碼定義的識別字」只略過 `vendor`、`node_modules` 這類資料夾；複製在別的資料夾（例 `lib/`）的第三方函式庫，常數與類別名稱也算模組自己的。函式庫請放 `vendor/`。
- 自建模組：錯誤紀錄的路徑遮蔽是字串比對，協定相對網址（`//cdn.example.com/a/b`）也會被換成 `…/b`；鍵值表的鍵只抓前 65 字、開頭有空白又超過 64 字時，同列值欄位一律遮蔽（看不到全文，保守處理）。
- 存完讀回再檢查會讀資料的短代碼，不過時會還原（1.4.0）。還原的限制如下：
  - 存檔時其他外掛已經做的事（通知、同步、計數）換不回來，文章的修改時間（`post_modified`）也留著。
  - 文章的條件寫入只比對標題、內容、摘要；檢查期間別人只改了其他欄位時，那些欄位一樣會換回。
  - YS CART 商品與頁籤、Blocksy、JetEngine CCT 的還原是先讀再寫（讀到的跟存完讀回的不同就不蓋）。中間被改的空檔很短，但沒有資料庫層的條件寫入。
  - 文章列與 Elementor 元素資料的條件寫入用 `BINARY` 比對（欄位的定序不分大小寫，別人只改了大小寫也算改過）。
  - `revision-restore` 一起寫回的 meta（核心的 revisioned meta、Elementor 與 ACF 存在修訂版的欄位）跟文章列一起檢查、一起換回；換回 meta 的條件是資料庫裡還是這次寫進去的列。每個鍵在一個交易裡換（讀列時 `FOR UPDATE`），逐列用 `meta_id` 加 `BINARY` 值條件刪除再寫回；資料表不支援交易時，刪不到的（被改過）就把已經刪的照原值寫回、不換（`meta_id` 會變）。值是 `NULL` 的列照 `NULL` 寫回。
  - 換回狀態或日期時會重排排程發佈（還原後是排程的照還原後的日期再排）。
  - 全站頁籤這次刪掉的列沒辦法復原（YS CART 不能用原來的 id 加回去）。
  - YS CART 商品修改時，描述、短描述以外的欄位與圖片照存，訊息會列出這些欄位。
  - `post-create` 先存草稿、檢查通過才發佈；其他外掛看到的狀態轉換是草稿改成發佈，不是新建就發佈。JetEngine CCT 對應的單篇文章由 JetEngine 直接用要求的狀態建立，沒有先存草稿。
  - 請求中途結束（逾時、致命錯誤）時，只有文章、媒體與 Elementor 頁面（含 `revision-restore` 寫回的 meta）會在 shutdown 還原，YS CART、Blocksy、JetEngine CCT 不會。shutdown 的條件是資料庫裡還是這個請求寫進去的值（寫入時記下的標題、內容、摘要與元素資料；文章從 `wp_insert_post_data`、媒體從 `wp_insert_attachment_data` 記），之後又被別人改過、或沒有記到寫入就不動。程序被直接結束、shutdown 沒跑到時也不會還原。
  - 存完讀回再檢查分兩組比：會執行短代碼的欄位（內容、描述、頁籤內容、Elementor 元素）一組，不會執行的（標題、摘要、短描述、頁籤標題）一組；舊短代碼從不會執行的欄位搬到會執行的欄位算新的。
- 短代碼檢查的固定點有上限：3 輪、40 種樣子。
  - 用完時，或算樣子時正則出錯，改用保守檢查。保守檢查對原文不照過濾的順序反覆拿到不再變，最多 64 趟：標籤（kses 與 `strip_tags` 兩種切法）、註解、`script`／`style`（只拿掉標籤或連內容）、`%xx`（`%5b`／`%5d` 換成括號或全部刪掉）、反斜線（拿掉或 `stripcslashes`）、控制字元、其他已註冊的短代碼（換成包住的內容或整段拿掉；排在每一趟的最後或最前面），十進位實體 `&#91;`／`&#93;` 換成括號。控制字元排在標籤之前（kses 的順序）。有分歧的步驟兩種都算、取多的。十六進位實體 `&#x5B;` 不換也不刪（照字面顯示的寫法）。
  - 兩邊用同一把尺：已經展開的樣子與保守檢查都數「`[` 加名稱」（前綴就算）與開頭就是名稱，名稱含 `elementor-template`；保守檢查拿掉的片段（標籤屬性、註解、包裝短代碼）裡的名稱照樣算，片段也先拿掉反斜線、控制字元、`%xx`、換實體再數一次。保守檢查數到的比已經展開的樣子多就整段拒收。64 趟還沒拿完、或正則出錯也整段拒收。
  - 拆其他已註冊的短代碼照 WordPress 的結果：只有一邊多一個方括號（`[[包裝]…` 或 `…[/包裝]]`）時，那個括號留在輸出裡（`do_shortcode_tag()` 的寫法）。包夾的結尾位置事先列好，沒有結尾的開頭不往後找。
  - 保守檢查是近似，只涵蓋上面列的步驟；kses 對屬性值的改寫、核心以外的 pre_kses 外掛做的事不在裡面。
  - 保守檢查寧可多擋：內容很複雜、用完了額度，又有只靠保守檢查才拼得出的名稱（包括實際上不會發生的步驟組合）時會誤擋。遇到時請把那段拆開寫。
- 固定點裡的 kses 有省時捷徑：一段文字的每個標籤都出現在之前整段 kses 不會改的文字裡，而且只有核心的 pre_kses 時，就直接當作 kses 不會改。跟真的 kses 只差在實體的寫法，不會多出或少掉方括號與名稱。以前固定算的那幾種樣子一定用真的 kses。
- 短代碼檢查最後一道是實際執行偵測（1.4.0）：上面的靜態檢查之後，會跑短代碼的文字用 WordPress 真的 `do_shortcode` 跑最多 3 輪（輸出不變就停），每輪之前另外套 `wp_kses_post`、`stripcslashes`、解 HTML 實體（十六進位 `&#x5B;`／`&#x5D;` 不解），組合最多 64 次。被拒的短代碼（含 `ys_mcp_data_shortcodes` 加的、`jet-engine` 連字號寫法、判斷不過的 `elementor-template`）在 `pre_do_shortcode_tag` 最前面攔下、不執行，攔到的跟寫入前的值同樣跑出來的比，多出來的拒收（存完讀回的還原）。寫入前檢查、存完讀回再檢查、Elementor 元素指紋都有這一道。
  - **第三方短代碼在偵測裡會真的執行**：等同匿名訪客看這一頁（偵測期間目前帳號換成 0、`global $post` 換成存的那一篇，寫入前檢查時是 `null`），核心的 `gallery`、`playlist`、`audio`、`video`、`caption`、`embed` 照常跑；直接輸出的用 output buffer 收掉，警告不輸出，結束一定還原帳號、`$post`、filter 與 buffer。短代碼本身在顯示時就有寫入副作用（例如計數、記錄、寄信、建立工作階段）的外掛，偵測時也會發生一次；公開的 `elementor-template` 在偵測裡不輸出內容。站上有這種短代碼時請留意。
  - 偵測時短代碼丟例外、`do_shortcode` 出錯或正則出錯：那一段當有發現（新的拒收；內容一字不差的舊內容照收）。站上沒註冊的被拒名稱，偵測期間暫時註冊成空的（外掛之後才啟用也擋），結束拿掉。
  - 時間與大小上限：一次檢查（靜態檢查加實際執行偵測）最多 5 秒（filter `ys_mcp_shortcode_check_seconds`，秒），一段文字最多 2 MB 送進偵測（filter `ys_mcp_shortcode_probe_bytes`，位元組）。超過時，寫入前檢查保守拒收（請把內容拆小，分幾次寫入），存完讀回再檢查當有發現並還原；跟舊內容一字不差的字串不檢查、照收。一次 `do_shortcode` 跑到一半不能中斷：大量沒有結尾的包裝短代碼（例如上萬個沒有 `[/caption]` 的 `[caption …]`）會讓 WordPress 的 `do_shortcode` 本身跑好幾秒（前台顯示這頁也一樣慢），檢查可能超過上限被拒收。
  - 存完讀回再檢查時，不會執行短代碼的那一組欄位（標題、摘要、短描述、頁籤標題）照舊只有靜態檢查；寫入前檢查分不出欄位會不會執行短代碼，有 `[` 的字串都跑。
  - 偵測只看 `do_shortcode` 這條路：短代碼以外的輸出管線（例如外掛自己解析文字、在 `the_content` 以外的地方組字串）不在裡面；YS CART 描述前台不跑短代碼，也照樣跑這道（多擋不少擋）。
  - 偵測的新舊比對以指紋計數為準、不分位置與轉換路徑：頁面上本來就有同一個被拒短代碼（例如管理員寫的教學段落），而且只在轉換後才會執行時，新內容裡同一個短代碼可能被當成舊的照收（只警告）。經 MCP 新寫入的一定先經過檢查，所以只有站上原本就有的內容會這樣。
  - 偵測會在寫入前、舊內容、存完讀回各跑一次（Elementor 另算元素前後指紋），顯示時就有副作用的第三方短代碼可能發生不只一次；會直接結束程式、轉址、送 header 或 cookie 的短代碼，在存完讀回時可能讓這次寫入被當成中途結束（文章類由 shutdown 換回，YS CART 不會）。偵測時是 REST 情境，沒有主查詢、也不在 `the_content` 裡，跟真的前台不完全相同。
- 送出沒有正常完成、事後用 SKU 或名稱找到的 YS CART 商品（不一定是這次建立的），再檢查不過時不整筆刪掉，只清空描述與短描述（狀態不動），請到後台核對。
- 結構化內容：寫入只改 post meta，不更新文章的修改時間；沒有持久 ID 的模型（ys-product-builder）uid 依內容推導，改過就變。ys-product-builder 的清理會丟掉它不認得的樣式鍵（例如渲染器有讀的 `overlay_color`），任何一次寫入都會連帶拿掉，核准單與回傳列成警示。

## WP-CLI

```bash
wp ys-mcp agent create --name="Claude Code" --bind-user=editor01 [--expires=2026-12-31] [--ip=203.0.113.0/24] [--porcelain]
wp ys-mcp agent list | update <id> | enable <id> | disable <id> | rotate <id> | revoke <id> | delete <id>
wp ys-mcp grant set <agent> <ability>... [--mode=auto|approval] | grant set <agent> --pack=core   # --pack 也收類別：core-blocks 或 ys-mcp-core-blocks
wp ys-mcp grant remove <agent> <ability>... | grant list <agent>
wp ys-mcp approval list [--status=pending] | approve <id> | reject <id> [--note=…] | retry-backup <id>
wp ys-mcp audit list [--agent=<id>] [--result=denied] [--limit=20]
wp ys-mcp tools
wp ys-mcp routes [--namespace=/wp/v2] [--search=posts] [--agent=<id>]
wp ys-mcp route-grant set <agent> <GET|POST|DELETE> <路由前綴> [--mode=auto|approval] | route-grant remove <agent> <GET|POST|DELETE> <路由前綴> | route-grant list <agent>
```

## 解除安裝

一律清掉每日排程。設定頁打開「刪除外掛時一併刪除所有資料」時，另外刪除全部資料表（含快取表 `ys_mcp_cache` 與存資料表版本的設定表）、舊版留下還沒被升級刪掉的 `ys_mcp_` 開頭 option、transient 與 site transient、有外部物件快取時快取表那一層（群組 `ys_mcp` 整批失效）、預覽連結的文章 meta `_ys_mcp_preview_tokens`（多站逐站清）。skills 檔案是站方的、上傳的媒體是網站內容，都不刪。資料表清單在 `YSUninstallCleaner::TABLES`（和 `YSTableMaker::TABLES` 同一組，自我測試會比對）。

## 第三方授權

`guides/` 裡有三份 skill 收錄或改寫自 WordPress 與 WooCommerce 官方的 agent skills，兩者都是 GPL-2.0-or-later（與本外掛相同）。只挑跟「操作網站」有關的內容，外掛開發、區塊開發、靜態分析這類開發用內容沒有收：

| 檔案 | 來源 | 收法 |
|------|------|------|
| `guides/wp-block-markup.md` | WordPress/agent-skills `skills/wp-patterns/references/block-markup-reference.md` | 原文照收（英文，未修改），前面加 YS MCP 的中文說明 |
| `guides/wp-block-style.md` | WordPress/agent-skills `skills/wp-patterns/references/design-with-tokens.md`、`skills/wp-patterns/references/anti-patterns.md`、`skills/wp-block-themes/references/theme-json.md`（slug 正規化一段） | 節錄翻譯；拿掉主題開發用的程式碼、翻譯字串與跳脫，按鈕文字範例改純文字，佔位圖改媒體庫 |
| `guides/wordpress-basics.md` 的「範本與範本元件」「樣式層級與 theme.json」兩節 | WordPress/agent-skills `skills/wp-block-themes`（`SKILL.md`、`references/templates-and-parts.md`、`references/debugging.md`、`references/theme-json.md`） | 改寫成操作網站的說明 |
| `guides/woocommerce-basics.md` 的「WooCommerce 官方 abilities」一節 | woocommerce/agent-skills `skills/abilities-api-implement/references/paginated-output-envelope.md`、`wc-1009-dependency.md`、`woo-extension-primitives.md` | 參考清單回傳慣例、10.9 的載入條件與類別慣例，用自己的話寫 |

- **Agent Skills for WordPress**：https://github.com/WordPress/agent-skills ，commit `32ea909f7d01be2e08fee6aff6ae449a42b9b34f`（2026-11-25）。Copyright (C) 2026 WordPress Contributors。GPL-2.0-or-later。
- **Agent Skills for WooCommerce**：https://github.com/woocommerce/agent-skills ，commit `89cc969d2273ac9eb668c48b7284f77e0862bb21`（2026-08-25）。Copyright (C) 2026 WooCommerce Contributors。GPL-2.0-or-later。

skill 檔裡只寫 12 字的短 commit（`skill-get` 會把 32 字以上的十六進位當秘密遮掉），完整 commit 以這裡為準。`wordpress-basics`、`woocommerce-basics` 其餘內容與 `woocommerce` 等指引是 YS MCP 自寫。

`guides/greenshift.md` 的「區塊語法（greenshift-blocks/element）」「寫 CSS 的規則」兩節，參考 GreenShift 作者公開的 greenlight-vibe skill（`skills/greenlight-vibe/SKILL.md` 的 HTML 規則、`instructions/core-structure.md`、`attributes.md`、`variables.md`），用自己的話寫成中文重點，沒有照抄原文；其餘內容是 YS MCP 自寫。

- **greenlight-vibe**：https://github.com/wpsoul/greenlight-vibe ，commit `9ee807bad47c13fd4a85d8e82abd7fe833a22303`（2026-07-16）。作者 WPsoul。MIT（上游 README 的 License 段與 `.claude-plugin/plugin.json` 的 `license`；上游沒有另附 LICENSE 檔）。MIT 與 GPL-2.0-or-later 相容。

## 授權

GPL-2.0-or-later，全文見 `LICENSE`。Copyright (C) 2026 YANGSHEEP DESIGN。

## 架構

| 目錄 | 內容 |
|------|------|
| `src/Server/` | 端點、JSON-RPC 分派、工具清單、工具呼叫（權限 → 開單前驗證 → 核准 → 執行）、輸出防護 |
| `src/Auth/` | 金鑰格式與雜湊、驗證（金鑰與 OAuth 權杖共用入口）、IP 白名單 |
| `src/OAuth/` + `templates/oauth/` | OAuth 2.1：探索文件、動態註冊、同意頁、token、資料存取、稽核、清理 |
| `src/Agents/` | 代理與授權的資料存取、綁定與管理規則 |
| `src/Approvals/` | 核准單（條件式 UPDATE 一次性消耗）、人看的預覽 |
| `src/Audit/` | 稽核紀錄與每日清理 |
| `src/Security/` | 秘密遮蔽、option 寫入封鎖清單、錯誤訊息清理、canonical JSON 雜湊、唯讀守門、寫入內容的不安全 HTML 檢查（`YSHtmlGuard`） |
| `src/Tools/` | 工具包基底與註冊、風險與模式規則、清快取；各工具包一個子目錄（`Core/`、`Modules/`、`YSCart/`…） |
| `src/Guides/` + `guides/` | 給 AI 的指引（prompts、resources、guide-get） |
| `src/Admin/` + `templates/admin/` | 後台「YS 工具箱 → MCP 系統設定」，寫入一律 admin-ajax（nonce＋manage_options） |
| `src/Admin/YSConnect*` + `templates/connect/` | 頂層選單「連線 AI 助理」，寫入一律 admin-ajax（nonce＋ys_mcp_connect＋只能動自己的） |
| `src/Admin/YSConsole*` + `templates/console/` + `templates/admin/console-access.php` | 側欄頂層「MCP 主控台」（`YSConsolePage`：選單、分頁資料、CSV）與它的 admin-ajax（`YSConsoleAjax`：nonce＋主控台等級＋涵蓋規則）；系統設定的「主控台存取」分頁。使用紀錄與核准單沿用 `templates/admin/audit.php`、`approvals.php`（`ctx` 是 `console`） |
| `src/Policy/` | 存取政策、權限範圍與預設組合、核准規則、舊版設定的政策遷移、MCP 主控台的存取等級與動作規則（`YSConsoleAccess`） |
| `src/Cli/` | `wp ys-mcp …` |
| `src/Database/` | 資料表建立與升級、設定、快取表（`YSCacheStore`）、舊版 wp_options 列的升級清理、解除安裝清理 |
| `docs/module-contract.md` | 自建模組的註冊點 `ys_mcp_register` 與提供 Abilities／REST 給 AI 的規範（跟著打包） |
| `src/Tools/Skills/` + `docs/skills-spec.md` | SKILLS：YAML 前言最小解析、資料夾掃描與路徑防護、三層覆蓋與快取、`skills-list`／`skill-get`、related_skills、`.json` 區塊範例；規格跟著打包 |
| `src/Tools/Content/` + `docs/content-model.md` | 結構化內容模型的契約、工具、寫前備份；規範跟著打包 |

資料表（`{prefix}ys_mcp_*`）：settings、agents、grants、approvals、audit、clients、codes、tokens、backups、cache（資料表版本 4：grants 加 `resource_type`，工具授權與 REST 路由授權共用一張表；版本 7：backups 存結構化內容的寫前備份；版本 8：cache 快取表、版本號改存設定表；版本 9：approvals 加執行前備份的 `backup_state`、`backup_job`、`backup_note`、`backup_at`；版本 10：jobs 匯入的背景工作，1.4.0）。

### 資料存放

本外掛自己的資料一律放自訂表 `{prefix}ys_mcp_*`（多站時每個子站用自己的 `$wpdb->prefix`），**wp_options 裡沒有本外掛的列**（沒有例外）。

| 資料 | 放哪裡 |
|------|--------|
| 設定、存取政策、核准規則、MCP 主控台存取（`console_access`）、開放的自訂欄位（`open_fields`） | `ys_mcp_settings`（值是 JSON） |
| 資料表版本 | `ys_mcp_settings` 的 `_db_version` 列（不在設定預設值裡，設定頁與 `YSSettings::set()` 碰不到）。表還沒建時讀不到這一列＝要建表；表被刪或還原成舊備份時下一次載入會自己重建。同表的 `_tables_checked_at` 列記上次檢查表在不在的時間：超過一天就查一次，只刪了某張表（例如快取表）也會補建 |
| 代理、授權、核准單、稽核、OAuth、結構化內容的寫前備份 | 各自的表（agents、grants、approvals、audit、clients、codes、tokens、backups） |
| 自建模組靜態掃描（`module_scan_<簽章>`，12 小時）、模組後台頁快照（`module_admin_pages`，不過期，啟用清單變了或超過一天重拍）、SKILLS 索引（`skills_index_<雜湊>`，12 小時）、工具元件掃描（`component_scan_<雜湊>`，12 小時）、模組前台 `.css` 的類別選擇器（`module_front_css:<代稱>:<簽章>`，12 小時）、UpdraftPlus 備份工作紀錄（`updraft_job:<工作 ID>`，7 天，1.1.0） | `ys_mcp_cache`（`YSCacheStore`）：鍵（主鍵，小寫英數與 `_:.-`，191 字內）、值（longtext，JSON，不用 PHP 序列化）、到期時間（UTC，NULL＝不過期，有索引）、寫入時間。過期的讀到當沒有並順手刪；每日清理再整批刪過期的列 |
| 商品匯入的背景工作（工作紀錄、進度、每段結果；完成 7 天或建立 30 天後由每日清理刪，1.4.0） | `ys_mcp_jobs` |
| 匯入的執行鎖（整批、單列、圖片，1.4.0） | 不存：資料庫 `GET_LOCK`（同一條連線拿多把，要 MySQL 5.7.5／MariaDB 10.0.2 以上） |
| 匯入寫到一半的標記（1.4.0） | 商品的 post meta `_ys_mcp_import_partial`（帶工作、行號、時間與簽章）、文章的 `_ys_mcp_post_import_partial`；中斷後下一次匯入把核對通過的半成品移到垃圾桶，不永久刪除。`_ys_mcp_` 開頭的 meta 不能經受控 REST 通道寫入 |
| AI 翻譯一頁的執行鎖 | 不存：資料庫 `GET_LOCK`（鎖名含站台雜湊，請求結束或中斷時資料庫自己放掉） |
| 預覽連結權杖 | 文章的 post meta `_ys_mcp_preview_tokens`（跟著文章） |

- 外部物件快取（Redis、Memcached）：`ys_mcp_cache` 前面多一層 `wp_cache`（群組 `ys_mcp`），讀過一次就走物件快取；資料表是準，寫入先寫表、刪除兩邊都刪、整批刪除時換群組的 last_changed。沒有外部物件快取時不加這層。
- 升級到資料表版本 8 時刪掉舊版留在 wp_options 的 `ys_mcp_mod_*`、`ys_mcp_skills_*`、`ys_mcp_comp_*` transient（含 `_transient_timeout_` 列）、`ys_mcp_ml_ai_lock_*`、`ys_mcp_module_admin_pages`、`ys_mcp_db_version`（`YSLegacyStorageMigration`）。快取與快照不搬，用到時重建（快照在管理員下一次載入後台時重拍）；刪不掉就不寫新版本，下次載入再試。

### 重要做法

- **公開網址下載**（`Core/YSMediaUploader`，core 與 yscart 共用）：網址只收 http／https、80／443 埠；主機解析後每個位址都要是公開位址；每一跳用 `http_api_curl` 把主機釘在檢查過的 IP（`CURLOPT_RESOLVE`，IPv4 優先），`requests-curl.after_request` 取 cURL 的 `primary_ip` 再核對；轉址自己跟（最多 3 跳）、每跳重驗；代理或非 cURL 傳輸一律拒收。下載後依內容判斷類型、拒程式與網頁檔，SVG 先淨化。
- **區塊編輯**（`Core/YSBlockTools`）：讀樹時給每個區塊路徑與 `expected_hash`，寫入前比對、屬性依區塊 schema 驗證，存檔後讀回比對；重新序列化時空物件 `{}` 保持物件。
- **YS CART 寫入**（`YSCart/`）：YS CART 後台的寫入多在後台頁私有 handler 裡，MCP 不重寫守門，改成「像店家在瀏覽器裡按儲存」：替綁定帳號建 300 秒的登入工作階段 → loopback 開後台頁 → 照瀏覽器規則解析表單（`YSCartForm`）→ 只改指定欄位、其他照頁面現值送回 → 跟轉址讀提示 → 銷毀工作階段（`YSCartAdminSession`、`YSCartAdmin`）。YS CART 3.0.5 起的操作結果是藏起來的 `data-ysca-operation-feedback` 標記，頁面上另印不帶框的一行（`ysca-notice-line`：紅字是錯誤，提醒與說明是同一種灰字，看不出差別），所以有沒有改到一律以讀回為準，YS CART 說的話只當原因附上（`YSCartFormOps::refused()`、`settled()`，1.4.8）：設定頁會只擋下其中一欄、其他照存，紅字與「設定已儲存」同時出現，這時回成功、沒改到的欄位寫在 `warnings`。頁面有 YS CART 的外框（`#ysca-admin`）時只收外框裡面的提示，WordPress 與別的外掛印在外面的不算。送出後逾時、斷線、伺服器回 5xx，或導到的頁面連不上、又沒辦法讀回確認，都回 `ys_mcp_yscart_uncertain`（YS CART 用 `wp_die()` 停下來、寫明沒有儲存的照它的話回 `ys_mcp_yscart_admin_die`）；`YSCartAdminSession::never_sent()` 確定沒有送出去的才回 `ys_mcp_yscart_loopback_failed`。有後台 REST 的功能走站內 `rest_do_request`（`YSCartRest`）。核准前的驗證與預覽不能開工作階段，只用站內讀取與 AI 帶來的 `expected` 值；執行時用表單現值再比對一次，不符就拒絕。訂單有沒有收到錢用 YS CART 自己的判斷（`YSOrderRefundEligibility::money_held()`、`YSDeferredCollection`；貨到付款與門市自取付款完成才算收到），已收款的不能直接取消、能不能移到垃圾桶（`YSOrderTrashService::admin_trash_plan()`）都在開核准單之前檢查（1.4.9）。工作階段帶 `ys_mcp_loopback` 標記，1.4.9 起另外帶 `ys_mcp_agent_id`、`ys_mcp_agent_name`（純文字，輸出時要跳脫），其他外掛的操作紀錄可以用它辨認是哪一個 AI 代理。庫存用 YS CART 與結帳同一組原子 SQL 加減。網站要能 loopback 連自己。
- **YS CART 設定**（`YSCart/YSCartSettings*`，1.5.0）：
  - `YSCartSettingsMap` 是區塊總表：在哪一頁、哪一張表單、哪些欄位不開放與原因；欄位本身不列名，以後台印出來的表單為準。`YSCartSettingsLocator` 找頁面與一頁裡有哪幾筆，`YSCartSettingsFields` 整理欄位的名稱、限制與選項，`YSCartFieldLimits` 做送出前的檢查，`YSCartSettingsForm` 送出與讀回比對，`YSCartSettingsCard` 與 `YSCartSettingsImpact` 組核准單。
  - 按「儲存」時不是送出表單、由網頁程式呼叫 API 的頁（分潤、進階搜尋、限制規則、AI 設置、聊天按鈕），在 `YSCartAppForms` 各有一個類別把資料整理成同樣的欄位。一家一個開關的供應商與通知信在 `YSCartProviderTools`、`YSCartEmailTools`，按開關的規則共用 `YSCartToggles`。
  - 核准前的驗證與預覽不能開後台工作階段，看不到表單，所以 `settings-get` 會把欄位的名稱與限制記在 `ys_mcp_cache` 表（`YSCartFormMemo`；金鑰與帳號不記），`settings-update` 照它檢查；沒有讀過就先要求讀一次。
- **自建模組**（`Modules/`）：`YSModuleRegistrations` 收 `ys_mcp_register` 的註冊並逐項核對歸屬（`YSModuleRegistrar` 是交給模組的物件、`YSModuleOwnership` 由檔案位置判斷歸屬並記下文章類型是誰註冊的）；`YSModuleDetector` 判斷哪些是模組（有註冊的直接採用）；`YSModuleSource` 掃原始碼取識別字、前綴與檔案；`YSModuleRegistry` 組側寫（靜態部分快取 12 小時，簽章含版本、主檔修改時間、偵測結果與設定）；`YSModuleOptionGuard` 決定模組設定能不能改；`YSModuleOptionPatch` 做葉節點修改與 HMAC 雜湊；`YSModuleTableQuery` 組 prepare 過的唯讀查詢。
- **核准與預覽**：破壞性或永遠要核准的工具都有 `ys_validate` 與 `ys_preview`，在唯讀守門（`YSReadOnlyGuard`）裡執行；核准單存完整輸入的雜湊，AI 用同一組參數加 `_ys_approval_id` 重送才執行。
- **頁面快取**（`YSCachePurger`，1.1.0 起單頁或整站）：工具執行期間記下改到的文章與全站性變更（option、選單、分類、主題、小工具），結束時清。
  - 1.4.7 起工具回錯誤、但途中已經改到東西時也清（只有順帶寫的 option 不算），稽核訊息寫出錯誤與清了哪些快取。錯誤碼以 `_uncertain` 結尾（結果待確認，例如 YS CART 後台送出後逾時）時，不知道寫了什麼，清整站；1.4.8 起 YS CART 的工具照改的東西清（`YSCartPageCache::unsure()`：訂單、會員、發票、草稿商品與新增的優惠不清，改既有商品照它的狀態，頁籤只清那個商品的頁，改上下架與其他工具清整站），途中記到別的東西（例如先上傳的圖片）也照樣清。
  - 1.4.6 起也聽文章欄位的變更（`added_post_meta`、`updated_post_meta`、`deleted_post_meta`），精選圖片、`post-meta-update`、ACF 與已註冊的欄位都記得到；編輯鎖、`_ys_mcp_` 這類內部欄位與草稿的欄位不算。只在寫入工具執行期間記，訪客瀏覽時寫的欄位不會觸發。附件（`attachment_updated`、`delete_attachment`）和商品變體改清所屬的文章，附件另外清用它當精選圖片的文章。`fields-update` 改分類或使用者的欄位時清整站。
  - 導覽、範本、同步樣式、頁首頁尾、表單這類印在每一頁上、沒有自己網址的共用版面（`GLOBAL_POST_TYPES`，跟 YS CACHE 同一份清單），改到就清整站；網站可以用 `ys_mcp_global_post_types` 增減。
  - 1.4.7 起 option 變更怎麼算看是哪一類工具（`YSAbilityPolicy::option_scope()` 決定，交給 `YSCachePurger::begin()`）：
    - 直接改設定的工具（工具定義寫 `changes_options`，meta `ys_changes_options`：`option-update`、`site-*-update`、`jetengine-options-update`、`module-option-patch`）：改到任何 option 都清整站。
    - 本外掛其他的寫入工具：只有每一頁都會用到的設定才算（`GLOBAL_OPTIONS`：網站名稱與標誌、首頁、固定網址、佈景主題與 `theme_mods_*`、小工具、日期與語言、購物車與結帳頁、GreenShift 全域類別、YS CART 商品目錄的版本）。別的外掛在文章存檔、媒體上傳時順帶寫的 option 不算。網站可以用 `ys_mcp_global_options` 增減，結尾的 `*` 代表開頭相同就算，只放 `'*'` 就是每個都算。
    - 第三方 ability、`cron-event-run`，以及 `rest-request` 的設定路由（`/wp/v2/settings`）與外掛路由：不知道會改什麼，這次沒有改到公開的內容（公開的文章與頁面、`on_url()` 標記的頁面；草稿與媒體檔不算）時每個都算，有改到就照上一條。`rest-request` 的其他 `/wp/v2/` 路由照上一條。
    - ability 可以在 meta 宣告 `ys_changes_options`：`true` 照直接改設定的工具，`false` 照上面第二條（寫到的 option 都是順帶的）。
    - 暫存（transient）、`cron`、`rewrite_rules`、`ys_mcp_*` 都不算。
  - 1.4.7 起清整站的原因寫出是哪個設定（最多列 3 個名稱）、選單、分類項目（附分類法）、佈景主題、外觀自訂或外掛啟用停用更新；同時改到共用版面時（例如改網站標題，Elementor 會更新它的樣式套件）兩個都寫，設定在前。
  - 寫在外掛自己的資料表、上面的 hook 看不到的，由工具自己標記（1.4.7 補齊）：YS CART 走 `YSCartPageCache`（上架的商品改了清整站；庫存與單一商品的頁籤只清商品自己的頁，有貨與賣完之間切換才清整站；隱藏的商品只清它自己的頁；草稿不清。中文代稱的商品頁是商店頁加 `?product=`，單頁清除只收沒有查詢字串的網址，所以清商店頁那一頁，YS CACHE 會連同帶查詢字串的副本一起清）、TranslatePress 譯文清用到那段文字的文章（查不到用在哪篇、或同時是選單上的字就清整站）、多語顯示規則與 Rank Math 的分類／作者／設定／轉址清整站、JetEngine 關聯清兩邊的頁面（都沒有自己的頁面就清整站）、JetEngine 自訂內容類型清整站（`on_plugin_table()`：YS CACHE 0.2.0-beta.12 起自己會偵測外掛資料表，有它就不重複清；它只看有 `edit_posts` 的帳號，其他帳號改的照樣由 YS MCP 清，1.4.8）。
  - YS CART 把還沒取消的訂單移到垃圾桶時，會先取消、當場補回庫存，hook 看不到：`YSCartPageCache::with_order_stock()` 比對訂單裡每件商品改之前後還能賣幾件，有變的照庫存的規則清（1.4.7）。改狀態成取消時，YS CART 把補庫存排進訂單的狀態事件佇列、由它每分鐘的排程補，不在這次寫入裡，不會跟著清；要馬上更新商品頁，等庫存補回後用 `cache-purge` 清那一頁。
  - 背景工作不經過工具呼叫：WooCommerce 批次上架的圖片下載用 `YSCachePurger::track()` 包起來，掛好圖就清那個商品頁；YS CACHE 0.2.0-beta.12 起自己會接到，不重複清（1.4.7）。
  - 只改到文章：逐頁清。網址是文章現在的網址，加上改之前的網址（更新、移到垃圾桶、永久刪除前記下），以及會列出這篇文章的頁面（`related_urls()`：首頁、所屬公開分類法項目的彙整頁與上層分類、文章類型彙整頁、feed；一般文章再加文章頁（`page_for_posts`）、作者與日期彙整，商品再加 WooCommerce 商店頁；改之前公開的也記改之前的分類）；TranslatePress 加各語言的網址；其他多語外掛可以掛 `ys_mcp_purge_urls` 補。只收本站網址（沒開固定網址時帶 `?` 的彙整頁不清）。草稿等不公開的文章沒有網址要清。`cache-purge` 的 `post_id` 單頁只清那一頁。
  - 全站性變更、一次改超過 20 篇、或網址超過 100 個：清整站。
  - YS CACHE：逐頁用 `YSCache::purgePage()`（本機 HTML 與 CDN 的那一頁）；整站用 `YSCache::purge( 'cdn' )`（本機 HTML＋CDN，不重設 OPcache）；舊版沒有 `purgePage()` 時逐頁退回 `purge( 'local' )`，整站先 `purge( 'local' )` 再 `purge( 'cdn' )`（舊版的 `cdn` 只清 CDN，不清本機 HTML）。逐頁清時 YS CACHE 回報某一層只能整站清除（例如 YS CLOUD），自動清會改清整站；`cache-purge` 手動單頁不會自己升級，回 `hint` 給 AI。
  - 1.4.9 起網站把 YS CACHE 的「自動清除」關掉時（`YSCache::settings()['auto_purge']` 是 false），寫入後不替它清，結果列一筆 `skipped`，稽核訊息寫「沒有清快取」；`cache-purge`、`cache-flush` 照清。沒有這個設定的版本當成開著。其他快取外掛照清。
  - LiteSpeed Cache、WP Rocket、W3 Total Cache、WP Super Cache、SiteGround Optimizer：逐頁用各自的單頁或單篇函式，整站用整站函式。
  - 1.4.6 起：FlyingPress（逐頁 `Purge::purge_urls()`，整站 `Purge::purge_pages()` 只清 HTML 頁面）、Cache Enabler、WP Fastest Cache（有網址照網址清，沒有照文章清）、Breeze（只能照文章清）、Nginx Helper（設定裡沒開啟清除時不清，結果記 `skipped`）。
  - 自訂文章類型沒有彙整頁、而是用一般頁面加區塊或短代碼列出時，YS MCP 不知道是哪一頁：發佈後用 `cache-purge` 清那一頁。
  - 其他快取外掛掛 `ys_mcp_purge_cache`（參數：文章 ID、是否整站、逐頁的網址；第三個參數 1.1.0 起才有）。清除本身改到的 option 不算變更，不會再清一次。
  - `cache-purge` 的網址規則（跟 YS CACHE 的單頁清除一樣）：主機與連接埠要是本站的（沒寫連接埠當成本站的、協定換成本站的），不收帳號密碼、`?` 查詢字串、`#` 錨點、`.` 與 `..` 段、編碼過的斜線與不完整的 `%` 編碼；`post_id` 要是已公開的文章。核准前驗證就擋，不會執行。

## 測試（開發用，不在打包裡）

- `tests/selftest*.php`：在 WordPress 裡跑（`wp eval-file`），純邏輯加自建自清的資料庫測項。`selftest-p3b` 要 WooCommerce 與 Elementor；`selftest-int2` 的模組設定實測要站上有含 `ys_` 陣列設定的自建模組；`selftest-content` 第 10 段要裝 ys-product-builder 1.32.0；`selftest-register` 在 `wp-content/plugins/` 建兩個暫時的測試外掛資料夾（`ysmcp03-regfx-*`），跑完刪掉；`selftest-store` 測資料存放（快取表、版本列、升級刪舊 wp_options 列、AI 翻譯鎖、解除安裝的表清單），會暫時拿掉設定表的版本列再跑升級；`selftest-console` 測 MCP 主控台（存取等級、設定儲存、管理動作規則、稽核、畫面與 CSV 不洩漏金鑰與參數），建 `ysmcp03-con-` 開頭的帳號與代理，結束時刪掉並還原設定。`selftest-110b` 測 UpdraftPlus 整合（沒裝 UpdraftPlus 時跳過實際備份的測項）；`selftest-110c` 測頁面快取的單頁與整站清除和 `cache-purge`，站上有 YS CACHE（有 `purgePage()` 的版本）時多跑第 7 段，用 YS CACHE 的全站與單頁世代值判斷清了哪些頁。`selftest-150` 測 YS CART 的設定工具（欄位、範圍、核准單、送出與讀回）；網站上有 YS CART 時多跑三段：把每一個設定頁讀一遍，確認回傳裡沒有存著的金鑰；改一個設定並改回來；建三條停用的限制規則（`ysmcp03`），照核准的流程改與刪，再刪掉。`selftest-150-orders` 測 YS CART 訂單改狀態、移到垃圾桶、永久刪除會被擋的情況，照網站上的 YS CART 版本判斷，自建的訂單（`YSMCP03150…`）做完刪掉。
- `tests/w2-fixture.php`：yscart 實測的測試資料建立（setup、buyer）、前後快照（snapshot）、照標記清理（teardown）。
- `tests/dev-smoke*.sh`：對測試站的端到端實測（curl＋ssh wp-cli），自建自清。站台網址、SSH 主機、管理員 ID 等用環境變數給（沒給就印出說明後結束，見各腳本開頭）。
