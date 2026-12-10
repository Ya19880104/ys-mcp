# YS MCP：受控 REST 通道

其他外掛提供的功能如果沒有專屬工具，可以透過 `ys-mcp__rest-request` 呼叫網站的 REST API（站內呼叫，身分是代理綁定的 WordPress 帳號，路由自己的權限檢查照常）。

## 先看能叫什麼

1. `ys-mcp__rest-routes-list`：列出這個代理被授權的路由（方法類別、路由樣板、模式）。沒有任何授權時，請網站管理員到後台「YS 工具箱 → MCP 系統設定 → 全站連線」點進這個代理，在「REST 路由授權」卡片授權需要的路由。
2. `ys-mcp__rest-routes-list route=/wp/v2/posts/{id}`：看某條路由各方法的參數（型別、必填、說明、可選值）。

## 呼叫

`ys-mcp__rest-request`：

- `method`：GET、POST、PUT、PATCH、DELETE。
- `path`：實際路徑，`/` 開頭、不含 `/wp-json` 和查詢字串，例 `/wp/v2/posts/12`。
- `params`：GET／DELETE 當查詢參數，其他當 JSON 本文。
- `fields`：只取需要的欄位（等於 `_fields`），例 `id,title,status`。

授權單位是「方法類別＋路由前綴」：GET＝讀、POST／PUT／PATCH＝寫、DELETE＝刪除。授權 `/wp/v2/posts` 也涵蓋 `/wp/v2/posts/{id}`。
模式照管理員的設定：自動就直接執行；要核准就回核准單，核准後用完全相同的參數加 `_ys_approval_id` 再呼叫。DELETE 預設要核准。

## 回應

- 回傳 `status`、`data`，集合會附 `total`、`total_pages`。
- 集合沒給 `per_page` 時一次只回 10 筆。
- 超過 100 KB 會截短（清單只回前面幾筆並附 `notice`；單筆太大會回錯），請用 `fields` 或較小的 `per_page`。
- 密碼、金鑰、token 類的值會被遮蔽成 `[ys-mcp-masked: N chars]`；不要把遮蔽字串送回去。

## 永遠不能叫的路由

- YS MCP 自己、Abilities API、其他 MCP 伺服器、批次請求（`/batch`）、oEmbed、`/wp/v2/settings`（用 site-* 工具）、登入權杖（JWT）、應用程式密碼、自動儲存。
- `/wp/v2/plugins`、`/wp/v2/themes`、`/wp/v2/users`、`/wp/v2/font-collections` 只能 GET（帳號、外掛、主題的變更請用對應的工具，要核准）。
- `/wp/v2/widgets`、`/wp/v2/sidebars` 只能 GET：小工具的新增、修改、移動、刪除請用 `widgets-list` 讀、`widgets-changeset-draft` 建草稿（區塊內容跑完整的區塊檢查），有 Blocksy 的站再用 `blocksy-changeset-publish` 發布（依授權設定，預設自動；發布前存快照，可以用 `blocksy-restore` 還原）。
- YS 自家外掛的 REST（YS CART 與 add-on、YS MENU、YS Hub，以及其他 `ys-` 開頭、不是這個站自建模組的 namespace，例如 WooCommerce 那邊的 YS 金流物流外掛）只能 GET；要改請用 yscart 等專屬工具，或請使用者到該外掛後台。自建模組（`module-list` 列得到的）的 REST 照授權走。
- 路徑含 install、activate、blueprint、refund、capture、charge、payout、void、invoice、credit、subscri、shipment、commission、point、payment、checkout、password、token、secret、api-key、credential 的路由不能用寫入方法。

## 原則

- 有專屬工具的事（文章、區塊、媒體、選單、使用者、設定）先用專屬工具：它們有讀回比對、核准預覽、交易資料排除；REST 通道沒有這些保護。
- 先 GET 讀，再決定要不要寫；寫入前跟使用者確認對象。
