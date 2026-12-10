# Blocksy 主題設定與小工具

改 Blocksy 的頁首、頁尾、調色盤、字型、容器寬度、各頁型版面，以及小工具，一律照這個順序：

1. **先讀**：`blocksy-settings-get`（小工具用 `widgets-list`）。先用 `section` 看摘要、找出要改的設定，再用 `keys` 拿那個設定的完整原值與 `revision`。
2. **看懂結構**：頁首頁尾是一整個建構器設定（`header_placements`、`footer_placements`），元件、列、格子都在裡面；先確定要動的是哪個版本、哪個元件、哪一格。
3. **小步修改**：一次只改一件事。拿讀到的完整原值，只改要改的地方，整個值送回草稿工具，`based_on_revision` 帶讀取回的 `revision`。
4. **給人預覽**：草稿不會改到前台。請使用者打開回傳的 `preview_url`（後台自訂器）確認外觀；`front_preview_url`（前台）只適合看文字與顏色。
5. **確認後發布**：使用者看過預覽、說可以之後，用 `blocksy-changeset-publish` 發布，全站立即生效；發布前會自動存快照。要不要核准依授權設定：新授權預設自動，管理員可以改成要核准（要核准時會回核准單號）。
6. **有問題就還原**：`blocksy-restore` 從快照換回去（一定要網站管理員核准）。預設只換回那次發布改到的鍵，之後別人改的其他鍵保留。

能改的範圍是白名單，不在白名單的設定一律拒收；需要改白名單外的設定時，請使用者到「外觀 → 自訂」自己改。

## 工具

| 工具 | 風險 | 用途 |
|---|---|---|
| `ys-mcp__blocksy-settings-get` | 讀取 | 讀 Blocksy 的主題設定。`section`：`header`、`footer`、`colors`、`layout`、`content`；不給回全部摘要。`keys` 讀指定設定的完整原值（能改的設定沒存過時附 Blocksy 預設值）。回 `revision`。 |
| `ys-mcp__blocksy-post-options-get` | 讀取 | 讀單篇的 Blocksy 版面設定（`post_id`），回 `revision`。 |
| `ys-mcp__blocksy-changeset-draft` | 寫入 | 建立或更新主題設定草稿（不改前台）。`settings` 是「設定 ID → 新的完整值」，一次最多 20 個；`null` 是從草稿拿掉這個鍵。 |
| `ys-mcp__widgets-list` | 讀取 | 列出每個小工具區裡的小工具；區塊小工具附完整區塊內容。回 `revision`。 |
| `ys-mcp__widgets-changeset-draft` | 寫入 | 建立或更新小工具草稿：`add`、`update`、`move`、`delete`。 |
| `ys-mcp__blocksy-changeset-get` | 讀取 | 不給 `changeset_uuid`：列出 YS MCP 建的未發布草稿（含狀態、建立者、放了幾天）、可以還原的快照（`backups[]`）、目前的 revision、Blocksy Pro 偵測結果。給 `changeset_uuid`：那份草稿的內容、預覽網址、已經過期的鍵（`stale`）、建立者與到期時間。 |
| `ys-mcp__blocksy-changeset-discard` | 寫入 | 丟棄未發布的草稿（站上不變）。 |
| `ys-mcp__blocksy-changeset-publish` | 寫入（依授權設定，預設自動） | 發布草稿（主題設定或小工具），全站立即生效。發布前鎖住草稿、存快照；確認實際發布的就是要發布的那份，發布後逐鍵讀回比對，並清快取。可以用 `blocksy-restore` 從快照還原。 |
| `ys-mcp__blocksy-restore` | 破壞性，一定要核准 | 從快照還原主題設定與小工具：預設只換回那次發布改到的鍵，`full: true` 才整份換回；還原前會再存一份目前的快照。 |
| `ys-mcp__blocksy-post-options-update` | 寫入 | 改單篇的 Blocksy 版面設定（白名單鍵），直接生效、不經草稿。 |

這些工具都要 `edit_theme_options`，授權頁分在「改全站外觀」組，預設不授權。

## 草稿、預覽、發布、還原

- **草稿**：`blocksy-changeset-draft` 回 `changeset_uuid`、`changeset_revision`、`preview_url`、`front_preview_url`、`settings`（逐鍵差異：路徑、舊值、新值）、`warnings`。
  - 要在同一份草稿上繼續改，帶 `changeset_uuid` 與最新的 `changeset_revision`。草稿被別人改過，`changeset_revision` 就對不上，會拒收（`ys_mcp_revision_stale`）。檢查與寫入之間被改過也一樣拒收，不會蓋掉別人的內容。
  - 草稿裡每個鍵都記下了建草稿當下站上的值。之後站上又被改過，那些鍵會列在 `blocksy-changeset-get` 的 `stale`，發布也會拒收；請丟棄後重讀、重建。
  - 草稿從建立起放超過 7 天會被每日清理自動丟棄。`blocksy-changeset-get` 的 `created_at`、`age_days`、`expires_at` 是建立時間、放了幾天、什麼時候丟棄；`created_by`、`updated_by` 是建立與最後更新的代理和帳號。回傳的時間都是站台時間。
- **預覽**：`preview_url` 是後台自訂器，要登入；確認外觀以這個為準。`front_preview_url` 不用登入就能看，網址裡的草稿 UUID 就是鑰匙，只給要審的人。
  - `front_preview_url` 看得到文字、顏色、元件擺放與小工具內容。Blocksy 有些元件的樣式只在自訂器裡補上，例如社群圖示的大小，所以這個網址上的版面可能跑掉，不能拿來確認外觀。
  - 從 `preview_url` 打開時，自訂器上方會顯示「這是 YS MCP 的外觀草稿，請用 MCP 發布」，「發布」按鈕停用；在自訂器裡改了設定也存不進這份草稿（伺服器回 `ys_mcp_pending_draft`）。要改內容請用草稿工具，發布一律用 `blocksy-changeset-publish`。
  - 管理員自己打開「外觀 → 自訂」（網址沒帶草稿）時，不會自動載入 YS MCP 的草稿，看到的是站上現在的設定。
- **發布**：`blocksy-changeset-publish` 帶 `changeset_uuid` 與 `changeset_revision`。發布前先請使用者看過預覽、確認可以發布。
  - 要不要核准依授權設定（新授權預設自動，直接發布）。1.4.0 之前發布是「永遠要核准」，現在站主可以自己維護全站外觀；還原（`blocksy-restore`）照樣永遠要網站管理員核准。
  - 授權設成要核准時，第一次呼叫會回「核准單 #N」，核准單逐個設定列出改了什麼，也列出草稿的建立者與建立時間；小工具的內容在畫面上會截斷，另附完整長度與 sha256，可以跟 `blocksy-changeset-get` 回的全文核對。誰能核准照網站的核准規則（本人在「連線 AI 助理 → 我的核准單」，或網站管理員在「YS 工具箱 → MCP 系統設定 → 核准佇列」）。核准後用**完全相同的參數**加上 `_ys_approval_id: N` 再呼叫一次。
  - 發布時先把草稿鎖住（狀態變成 `pending`），鎖住之後草稿工具改不到；鎖的條件是內容還是 `changeset_revision` 那份，之後草稿被改過就鎖不到、回 `ys_mcp_revision_stale`。
  - 回傳的 `backup_id` 是發布前的快照，`readback: "ok"` 表示逐鍵讀回與草稿一致。
  - 實際發布的內容跟要發布的那份不同（發布途中還有路徑改了草稿），會自動換回發布前的快照，回 `ys_mcp_publish_mismatch`；發布中途出錯回 `ys_mcp_publish_failed`。兩者的錯誤訊息都寫了快照編號，`details` 裡有 `{"kind":"backup","backup_id":N}`。站上沒變時草稿放回 `draft`，可以重新發布或丟棄。
- **還原**：`blocksy-restore` 帶 `backup_id` 與 `based_on_revision`，兩者都從 `blocksy-changeset-get` 的 `backups[]` 拿（`based_on_revision` 是 `restore_revision`）。
  - 預設只換回那次發布改到的鍵（`backups[].changed`）；發布之後被別人改過的鍵列在 `backups[].changed_since`，核准單用紅色列標出來：不是那次改的就保留，是那次改的就會換回快照的值。
  - `full: true` 才把快照裡的選項整份換回去，快照之後的其他改動也會被蓋掉。快照沒有記下發布後的狀態時（`after_recorded: false`）只能用 `full: true`，不帶會回 `ys_mcp_restore_needs_full`。
  - 回傳 `mode`（`partial` 或 `full`）、`restored_keys`、`kept_changes`（保留的別人的改動）、`overwritten_changes`（被蓋掉的）。`pre_restore_backup_id` 是還原前的快照，還原錯了可以再用它換回來。

## 能改的範圍（白名單）

| 設定 ID | 內容 |
|---|---|
| `header_placements` | 頁首建構器：白名單元件的設定（`items[].values`）、擺在哪一格、順序、放上或拿掉；版本設定（`settings`）只開放黏住頁首（`has_sticky_header`、`sticky_rows`、`sticky_effect`…）、透明頁首（`has_transparent_header`、`transparent_behaviour`）與頁首背景。 |
| `footer_placements` | 頁尾建構器：同上（頁尾的格子是 `rows[].columns`）。 |
| `colorPalette` | 調色盤（`color1`…`colorN` 的 `color`）。 |
| `rootTypography`、`h1Typography`～`h6Typography` | 字型。 |
| `maxSiteWidth`、`narrowContainerWidth`、`wideOffset` | 容器寬度。 |
| `{頁型}_structure`、`{頁型}_content_style`、`{頁型}_content_area_spacing`、`{頁型}_has_sidebar`、`{頁型}_sidebar_position` | 各頁型的內容樣式與側欄（例 `single_blog_post_content_style`、`single_page_structure`）。 |

- 開放的元件：`logo`、`offcanvas-logo`、`menu`、`menu-secondary`、`menu-tertiary`、`mobile-menu`、`button`、`search`、`cart`、`account`、`socials`、`text`、`copyright`、`language-switcher`、`offcanvas`、`trigger`、`widget-area-1`～`widget-area-6`。已經存在的複本（例 `button:2`）可以改設定；不能新增複本。
- 不開放：列本身（`top-row`、`middle-row`…）、第三方外掛的元件、新增或刪除頁首頁尾版本、列與格子的數量、顯示條件（`*_conditions`）、彈出視窗、內容區塊、Blocksy 內部用的 `__` 開頭鍵。不開放的元件在格子裡的順序也不能變。
- 新放上去的元件要是這個站的 Blocksy 有註冊的（沒啟用的擴充不能放）。

### 值的規則

- 文字或 HTML 元件的內容（`text` 的 `header_text`、`copyright` 的 `copyright_text`）跑不安全 HTML 規則：不能有 `<script>`、事件屬性（`onerror`…）、`javascript:` 網址等。原本就有的只警告。
- 選單元件的 `menu`：只能是 `blocksy_location`（照選單位置）或站上存在的選單（ID 或代稱）。
- 顏色：`#色碼`、`rgb()`／`rgba()`／`hsl()`、調色盤變數 `var(--theme-palette-color-N)`、`transparent`。頁面上優先用調色盤變數，不要寫死色碼。
- 網址（鍵名以 url、link、href 結尾）：`http(s)://`、站內路徑、`#`、`mailto:`、`tel:`，另外跑危險網址檢查。圖片（`attachment_id`）要是站上存在的圖片。
- 其他字串只收 CSS 值會用到的字元。
- 白名單通過後，還要通過 Blocksy 自己的檢查；Blocksy 改了值會列在 `warnings`。
- 不合法時整批拒收，錯誤訊息寫明哪個鍵、哪個路徑、哪裡不對，草稿完全沒有存。

## 範例：改頁首按鈕文字、加社群元件

1. `blocksy-settings-get`，`{"section": "header"}`：看 `current_section` 用的是哪個版本、`button` 擺在哪一格。
2. `blocksy-settings-get`，`{"keys": ["header_placements"]}`：拿完整原值與 `revision`。
3. 在原值裡改：
   - 按鈕文字：`sections[版本].items` 裡 `id` 是 `button` 的那筆，改 `values.header_button_text`（沒有這筆就加 `{"id": "button", "values": {"header_button_text": "立即預約"}}`）。
   - 加社群元件：在 `sections[版本].desktop` 的 `middle-row` → `placements` 的 `end` 格，`items` 清單最後加 `"socials"`。
4. `blocksy-changeset-draft`：

```json
{
  "based_on_revision": "<步驟 2 的 revision>",
  "settings": { "header_placements": { "...": "步驟 3 改好的完整值" } }
}
```

5. 請使用者打開 `preview_url`（後台自訂器）看；確認後 `blocksy-changeset-publish`（授權設成要核准時，核准後重送）。

## 範例：改頁尾版權文字

1. `blocksy-settings-get`，`{"keys": ["footer_placements"]}`。
2. 頁尾的 `items` 是物件（`{"copyright": {"id": "copyright", "values": {…}}}`），改 `values.copyright_text`，例 `<p>© 2026 ys-acme</p>`。版權元件要在 `rows` 某一格的 `columns` 裡才會顯示。
3. 草稿 → 預覽 → 確認後發布，同上。

## 範例：改調色盤

1. `blocksy-settings-get`，`{"keys": ["colorPalette"]}`。
2. 只改要改的那一色，例 `color1.color` 改成 `#1e6fd9`，其他照原值送回：

```json
{
  "based_on_revision": "<revision>",
  "settings": { "colorPalette": { "color1": { "color": "#1e6fd9" }, "color2": { "color": "#7f715c" } } }
}
```

調色盤會影響全站用到 `var(--theme-palette-color-N)` 的地方，預覽時請使用者多看幾頁。

## 小工具

- `widgets-list` 列出每個小工具區（含停用區 `wp_inactive_widgets`）；`sidebar` 只看一個區、`widget_ids` 只讀指定的小工具。區塊小工具（`block-編號`）附完整的 `content`；舊式小工具只附標題與設定鍵，這版只能移動或刪除。
- `widgets-changeset-draft` 的 `ops` 依序執行：
  - `add`：在 `sidebar` 的 `position`（不給放最後）新增區塊小工具，`content` 是區塊標記；
  - `update`：改區塊小工具 `widget_id` 的 `content`；
  - `move`：把 `widget_id` 移到 `sidebar` 的 `position`；
  - `delete`：從小工具區拿掉（移到停用區，設定還在，可以移回來）。
- 區塊內容跑跟 `block-update` 一樣的檢查（不安全 HTML、屬性型別、模組區塊沒宣告的屬性、模組保留前綴的 className），而且更嚴：只收區塊標記、區塊外不能有文字；新增或改動的區塊不能用沒註冊的區塊、沒宣告的屬性（核心區塊也一樣）、行內樣式（`style` 屬性、`<style>`、區塊的 `style` 設定）。要改顏色、間距，用調色盤或主題設定。
- 發布、查看、丟棄、還原跟主題設定共用：`blocksy-changeset-publish`、`blocksy-changeset-get`、`blocksy-changeset-discard`、`blocksy-restore`。
- `rest-request` 不能寫 `/wp/v2/widgets`、`/wp/v2/sidebars`（讀可以）：一律用上面的小工具工具。

範例：在 `sidebar-1` 最後加一段文字。

```json
{
  "based_on_revision": "<widgets-list 的 revision>",
  "ops": [
    { "op": "add", "sidebar": "sidebar-1", "content": "<!-- wp:paragraph --><p>ys-acme 營業時間：週一至週五 9:00–18:00</p><!-- /wp:paragraph -->" }
  ]
}
```

## 單篇版面設定

`blocksy-post-options-update` 只改這些鍵：`page_structure_type`、`content_style_source`、`content_style`、`vertical_spacing_source`、`content_area_spacing`、`has_hero_section`、`disable_featured_image`、`disable_share_box`、`disable_post_tags`、`disable_author_box`、`disable_posts_navigation`、`disable_related_posts`、`disable_header`、`disable_footer`。`based_on_revision` 帶 `blocksy-post-options-get` 的 `revision`。直接生效、沒有快照；回傳的 `previous` 是改之前的值，要改回去照它再送一次（`null` 是拿掉、回到全站設定）。

## 讀取：頁首選單與下拉

- `header.sections[]` 是各個頁首版本（`current_section` 是目前用的），`rows.desktop`／`rows.mobile` 是每一列（top-row、middle-row、bottom-row、offcanvas）各區塊（start、middle、end…）放了哪些元件。
- 選單元件（`menu`、`menu-secondary`、`menu-tertiary`、`mobile-menu`）附：
  - `menu`：綁的是選單位置（`binding: location`，例 `menu_1`）還是指定選單；選單名稱、項目數、頂層數、有子選單的項目數、**層數**（`depth`，1＝沒有子選單）；
  - `dropdown`：下拉寬度 `dropdownMenuWidth`（預設 200）、項目樣式、動畫、上方偏移、項目間距、互動方式（hover／click）、選單樣式等，`source: default` 是沒存過、用 Blocksy 預設值。
- 每個元件有 `placed`：`false` 是存過設定、但現在沒有擺在列上（前台不顯示），判斷版面時略過。`values_saved: false` 是擺上了但從沒改過設定（全部用預設值）。
- **判斷下拉選單對齊或翻轉時，看 dropdown 寬度與選單層數。** 層數越多、寬度越大，越靠近畫面右邊的子選單越容易超出視窗而往左翻；只有一層下拉時通常不會翻。

## 讀取：顏色、寬度、內容樣式

- `colors.palette`：調色盤（color1…colorN）。頁面上用 `var(--theme-palette-color-N)` 引用，不要寫死色碼。
- `layout`：`maxSiteWidth`（容器最大寬度，預設 1290）、`narrowContainerWidth`（窄版，預設 750）、`wideOffset`（寬版外擴，預設 130）、`contentAreaSpacing`（內容區上下間距）。
- `content.pages`：各頁型（`single_blog_post`＝文章、`single_page`＝頁面、`{類型}_single`、`blog`、`categories`…）的
  `content_style`（`boxed`＝內容放在卡片框裡、`wide`＝不加框；可能分裝置）、`structure`（側欄與寬度）、`content_area_spacing`（none／top／bottom／both）。
- 單篇另有設定時（`blocksy-post-options-get` 的 `options`），以單篇為準。

## 輸出太大時

整份輸出上限約 60 KB，超過的段落會換成 `truncated` 提示；改用 `section` 只讀一段，或 `keys` 指定鍵。能用草稿改的設定（`header_placements`、`footer_placements` 等）用 `keys` 讀時回完整原值（上限 256 KB）；其他單一原值超過 16 KB 會截斷。秘密欄位會被遮蔽。

## 常見錯誤

| 錯誤碼 | 原因 | 怎麼做 |
|---|---|---|
| `ys_mcp_revision_stale` | 讀了之後設定又被改過（或草稿裡的鍵在站上被改過） | 重讀（`blocksy-settings-get` 或 `widgets-list`），照新的值重做；草稿過期就丟棄重建 |
| `ys_mcp_blocksy_not_allowed` | 設定或元件不在白名單 | 改用白名單內的設定；白名單外的請使用者到「外觀 → 自訂」改 |
| `ys_mcp_blocksy_invalid_value` | 值不合法（顏色、選單、網址、結構） | 照錯誤訊息的路徑改 |
| `ys_mcp_unsafe_html` | 文字或 HTML 內容有不安全的 HTML | 拿掉 script、事件屬性、危險網址 |
| `ys_mcp_widget_block_rules` | 小工具內容違反小工具的規則（區塊外的文字、沒註冊的區塊、沒宣告的屬性、行內樣式） | 只用區塊標記與已註冊區塊宣告過的屬性 |
| `ys_mcp_block_attrs_invalid` | 區塊屬性型別錯、模組區塊沒宣告的屬性、模組保留前綴的 className | 照錯誤訊息改 |
| `ys_mcp_changeset_closed` | 草稿已經發布、丟棄，或正在發布（`pending`） | 用 `blocksy-changeset-get` 看狀態；`pending` 是發布中或發布中斷，等它結束或 7 天後自動丟棄，另建新草稿 |
| `ys_mcp_publish_mismatch` | 實際發布的內容跟要發布的那份不同，已自動換回發布前的快照 | 重讀、重建草稿再發布；`details` 裡有快照編號 |
| `ys_mcp_publish_failed` | 發布中途出錯 | 看訊息：站上沒變時草稿已放回 `draft`，可以重新發布；有變就用訊息裡的快照編號還原 |
| `ys_mcp_restore_needs_full` | 快照沒有記下發布後的狀態，分不出哪些鍵是那次改的 | 確定要整份換回才帶 `full: true` 重送 |
| `ys_mcp_customizer_unavailable` | 這個請求的自訂器正在預覽一份草稿（網址帶了 `customize_changeset_uuid`） | 拿掉那些網址參數再呼叫 |
| 「核准單 #N」 | 還原一定要網站管理員核准；發布在授權設成要核准時才要 | 請使用者核准（還原要轉告網站管理員），核准後用相同參數加 `_ys_approval_id` 重送 |

自訂器裡按「發布」或存檔時，伺服器對 YS MCP 的草稿一律回 `ys_mcp_pending_draft`（這是給在自訂器操作的人看的，MCP 工具不會收到）。
