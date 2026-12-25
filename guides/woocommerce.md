# YS MCP：WooCommerce 工具包

> 不熟 WooCommerce 的觀念（商品類型、變體、訂單狀態、退款、優惠券、運送與稅）先讀 `woocommerce-basics`。
> 一次建立或更新很多商品、從 CSV 檔匯入、批次改上下架：讀 `woocommerce-import`。
> WooCommerce 10.9 起另有官方的 abilities（`woocommerce/products-query`、`woocommerce/product-create` 等），授權後列在「WooCommerce 官方能力」群組；什麼時候用哪一個見 `woocommerce-basics`。這份只講 YS MCP 自己的 WooCommerce 工具。

## 能做與不能做

- 能做：查商品、訂單、優惠券、銷售摘要；改商品文案、庫存、價格；**批次建立或更新商品、從 CSV 檔匯入、批次改上下架或移到垃圾桶**（見 `woocommerce-import`）；加訂單筆記；改訂單狀態；在訂單記一筆退款；新增或修改優惠券。
- 不能做：永久刪除商品、訂單、優惠券；**真的把錢退給顧客**；改付款、運送、稅務設定；改既有商品的類型。
- 這些事請使用者到 WooCommerce 後台處理。例外：網站是 WooCommerce 10.9 以上、管理員也授權了官方 abilities 時，建立或刪除商品、改 SKU 與上下架可以用官方的 `woocommerce/product-create`、`woocommerce/product-delete`、`woocommerce/product-update`（見 `woocommerce-basics`）。退款的錢一樣不能經 MCP 退。

## 工具一覽

| 工具 | 用途 | 風險 |
|------|------|------|
| `ys-mcp__woocommerce-products-list` | 列商品（關鍵字、狀態、類型、分類、庫存狀態、SKU） | 讀 |
| `ys-mcp__woocommerce-product-get` | 讀一個商品（含變體摘要、`date_modified`） | 讀 |
| `ys-mcp__woocommerce-orders-list` | 列訂單（狀態、顧客、日期、關鍵字），個資已遮蔽 | 讀 |
| `ys-mcp__woocommerce-order-get` | 讀一筆訂單（品項、退款、可轉換的下一個狀態） | 讀 |
| `ys-mcp__woocommerce-order-notes-list` | 列訂單筆記 | 讀 |
| `ys-mcp__woocommerce-coupons-list` | 列優惠券 | 讀 |
| `ys-mcp__woocommerce-coupon-get` | 讀一張優惠券 | 讀 |
| `ys-mcp__woocommerce-reports-sales` | 期間銷售摘要（最長 366 天） | 讀 |
| `ys-mcp__woocommerce-product-update` | 改名稱、描述、短描述、分類、標籤 | 寫 |
| `ys-mcp__woocommerce-product-stock-update` | 改庫存數量 | 寫 |
| `ys-mcp__woocommerce-order-note-add` | 加內部筆記（顧客看不到） | 寫 |
| `ys-mcp__woocommerce-product-price-update` | 改原價、特價、特價期間 | 要核准 |
| `ys-mcp__woocommerce-order-customer-note-add` | 加給顧客的筆記（會寄信） | 要核准 |
| `ys-mcp__woocommerce-order-status-update` | 改訂單狀態 | 永遠要核准 |
| `ys-mcp__woocommerce-order-refund-create` | 記一筆退款（不退錢） | 永遠要核准 |
| `ys-mcp__woocommerce-coupon-upsert` | 新增或修改優惠券 | 要核准 |
| `ys-mcp__woocommerce-products-import-preview` | 批次匯入前先看結果（最多 100 列） | 讀 |
| `ys-mcp__woocommerce-products-import` | 批次建立或更新商品（最多 50 列） | 寫；會上架或改到已上架的商品算破壞性，要網站管理員核准 |
| `ys-mcp__woocommerce-products-import-file` | 從 Excel（`.xlsx`）或 CSV 檔匯入（背景執行） | 正式執行永遠要網站管理員核准（dry_run 不用） |
| `ys-mcp__woocommerce-import-job-get` | 查匯入背景工作的進度與每列結果 | 讀 |
| `ys-mcp__woocommerce-import-job-cancel` | 取消匯入背景工作 | 寫 |
| `ys-mcp__woocommerce-products-bulk-status` | 最多 200 個商品改上下架或移到垃圾桶 | 要核准；上架、私人或動到已上架的商品只有網站管理員能核准 |

## 查詢

- 清單先用篩選縮小範圍，每頁最多 100 筆；回傳的 `has_more` 為 true 才翻下一頁。
- 顧客個資預設遮蔽（姓名留姓、Email 只留網域、電話留後 3 碼）。
- `order-get` 加 `include_pii=true` 才回完整帳單、運送地址與顧客備註。**個資會送到 AI 服務**，只在使用者明確需要（例如要核對寄送地址）時才用。
- 金額一律是字串（例 `"1200"`、`"99.50"`），幣別與稅依網站設定，不要自己換算。

## 商品

- 改文案：`product-update`，只送要改的欄位；要帶 `product-get` 回傳的 `date_modified`。分類、標籤 ID 是「整份取代」，用 core 的 `terms-list`（`taxonomy=product_cat`／`product_tag`）找。
- 描述可以有 HTML，但不能有 `<script>`、`<style>`、`on*` 事件屬性、`javascript:` 網址。
- 庫存：`product-stock-update` 優先用 `increase`／`decrease`（不會跟同時結帳的顧客搶）。`set` 是覆蓋，要帶 `expected_quantity`（目前數量）。只能改有開「管理庫存」的商品或變體。
- 價格：`product-price-update`（要核准）。可變商品要改變體，父商品會被拒絕。特價要低於原價；`sale_price` 給空字串＝取消特價。

## 訂單

- 改狀態前先 `order-get`：拿目前狀態，放進 `expected_status`；看 `next_statuses` 裡這個轉換會寄出哪些信、是不是高風險（例如已取消改回處理中）。把這些告訴使用者，再送出。
- 不能改成「已退款」（用退款工具）、垃圾桶或草稿。
- 改狀態會觸發寄信、扣或回補庫存、訂閱與會員權限、外部串接。永遠要網站管理員核准。
- 內部筆記（`order-note-add`）顧客看不到、不寄信，內容前面會自動加 `[AI]`；給顧客的筆記（`order-customer-note-add`）照原文給顧客看，會寄信給顧客、寄出收不回，要核准。

## 退款

- `order-refund-create` **只在 WooCommerce 記一筆退款，不會退錢**，不呼叫金流的退款 API。回覆使用者時一定要說清楚：「已記錄退款，錢還沒退；請到金流後台（或 WooCommerce 訂單頁用金流退款）把錢退給顧客」。
- 要帶 `expected_status` 與 `expected_refunded_total`（`order-get` 的 `total_refunded`），避免重複退款。
- `line_items` 選填：品項 ID 用 `order-get` 的 `items[].item_id`；給了的話各品項金額加總要等於 `amount`。要退回庫存時加 `restock_items=true`，而且每個品項要給 `qty`。
- 退到全額時 WooCommerce 會自動把訂單改成「已退款」，可能寄信給顧客。
- 永遠要網站管理員核准。

## 優惠券

- 新增前先 `coupons-list` 用 `search` 查代碼是否已存在；代碼重複會被拒絕。
- 新增要 `code`、`amount`（`discount_type` 預設 `fixed_cart`；`percent` 不能超過 100）。新增的優惠券立即可用。
- 修改要帶 `coupon_id` 與 `coupon-get` 的 `date_modified`，只送要改的欄位。
- 不提供刪除。

## 核准

- 標「要核准」的工具第一次呼叫會回「已送出核准單 #N」。請告訴使用者到 WordPress 後台「連線 AI 助理 → 我的核准單」核准（只有管理員能核准的帳號，由網站管理員在「MCP 主控台 → 核准單」核准），核准後用**完全相同的參數**再呼叫一次並加上 `_ys_approval_id: N`。
- 參數有任何不同（包括鎖值）都會被當成新的請求、重新開單。

## 常見回覆與處理

錯誤回覆是一段說明文字（說原因與下一步），照說明做即可。常見的：

| 回覆說 | 意思 | 怎麼做 |
|--------|------|--------|
| 「資料在你讀取之後被改過了」 | 商品或優惠券在你讀取後被改過 | 重新 `product-get`／`coupon-get`，在最新內容上改 |
| 「訂單目前狀態是…不是你帶的 expected_status」 | 狀態已經變了 | 重新 `order-get`，告訴使用者目前狀態再決定 |
| 「目前已退…跟你帶的 expected_refunded_total 不一樣」 | 可能已有人退過款 | 重新 `order-get` 確認，不要直接重送 |
| 「庫存在你讀取之後變了」 | 庫存跟 `expected_quantity` 不同 | 改用 `increase`／`decrease`，或重新讀取 |
| 「不能用這個工具把訂單改成…」 | 目標狀態不允許 | 退款用退款工具；垃圾桶、草稿請使用者到後台 |
| 「沒有權限…（需要 …）」 | 綁定帳號權限不夠 | 告訴使用者需要哪個權限，請管理員調整 |
| 「已送出核准單 #N」 | 需要核准 | 照上面「核准」的步驟 |
