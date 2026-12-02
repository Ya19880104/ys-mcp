---
name: woocommerce-basics
description: 給不熟 WooCommerce 的 AI：商品類型、規格與變體、價格與特價、庫存與 SKU、商品分類、訂單狀態、退款、金流、優惠券、運送與稅，以及 YS MCP 工具與 WooCommerce 官方 abilities 的對照與常見陷阱。
applies_to:
  packs: [woocommerce]
  post_types: [product, product_variation, shop_order, shop_coupon]
  abilities: [woocommerce/products-query, woocommerce/orders-query, woocommerce/product-create, woocommerce/product-update, woocommerce/product-delete, woocommerce/order-update-status, woocommerce/order-add-note]
---
# WooCommerce 入門（給 AI）

> 這份是 YS MCP 內附的共用層 skill（`woocommerce-basics`），只在網站有 WooCommerce 時提供。站方可以在 `wp-content/ys-mcp-skills/` 放同名檔覆蓋。
> 工具的完整參數與規則見 `woocommerce` 指引；這份講觀念、各概念對應的工具，以及什麼時候用哪個。
> **網站的商店如果是 YS CART（工具名 `ys-mcp__yscart-*`），它不是 WooCommerce：不要用這份，改讀 `yscart` 指引。**
> 「WooCommerce 官方 abilities」一節的清單回傳慣例、10.9 的載入條件與類別慣例參考 woocommerce/agent-skills（github.com/woocommerce/agent-skills，`skills/abilities-api-implement/references/`，commit `89cc969d2273`，GPL-2.0-or-later，Copyright (C) 2026 WooCommerce Contributors）；abilities 清單、參數與 YS MCP 的預設模式是在 WooCommerce 10.9.1 實測的結果。其餘是 YS MCP 自寫。

## 先記住

1. **金額一律是字串**，不含幣別符號與千分位：`"1200"`、`"99.50"`。幣別、小數位數、含不含稅照網站設定，不要自己換算。
2. **記退款不等於退錢**：YS MCP 只在 WooCommerce 記一筆退款，不會叫金流把錢退給顧客。
3. **改訂單狀態會寄信、動庫存**，寄出的信收不回；所以一律要管理員核准。
4. **可變商品的價格、庫存在變體上**，不在父商品上。
5. **商品、訂單、優惠券不是文章**：不要用 `posts-list`、`post-update` 這些文章工具，用下面列的商店工具。
6. 先讀再改：讀到的 `date_modified`、目前狀態、目前已退金額要帶回去當鎖值，別人在中間改過就會被擋下來。

## 商品類型

| 類型 | 代稱 | 說明 | 官方 abilities 的 `product_type_alias` |
|---|---|---|---|
| 簡單商品 | `simple` | 一個價格、一份庫存。可以勾「虛擬」（不用運送）、「可下載」（買完給下載檔） | `physical`（要運送）、`virtual`（不運送、不下載）、`digital`（虛擬或可下載） |
| 可變商品 | `variable` | 有規格可選（顏色、尺寸）的商品；每個組合是一個變體 | 沒有（官方 abilities 不能建立或修改可變商品與變體） |
| 群組商品 | `grouped` | 把幾個獨立商品放在同一頁一起賣，本身沒有價格 | `grouped`（`grouped_products` 給子商品 ID） |
| 外部商品 | `external` | 按鈕連到外站購買（聯盟行銷），本站不結帳 | `affiliate`（`external_url`、`button_text`） |

- `ys-mcp__woocommerce-products-list` 可以依類型、分類、庫存狀態、SKU 篩選；`ys-mcp__woocommerce-product-get` 讀一個商品（可變商品附變體摘要）。

## 規格（attribute）與變體（variation）

- 規格是商品的選項，例如顏色、尺寸。可以是全站共用的規格（分類法，名稱是 `pa_` 開頭，例 `pa_color`），也可以是單一商品自訂的規格。
- 可變商品把「用於變體」的規格組合起來，每個組合是一個變體（文章類型 `product_variation`），各有自己的價格、庫存、SKU、圖片。
- 父商品（parent）的價格是從變體算出來的區間（例 NT$300～500），不能直接改。`ys-mcp__woocommerce-product-price-update` 給父商品 ID 會被拒絕，要給變體 ID（`product-get` 的變體摘要裡有）。
- 庫存可以在每個變體上管理，也可以在父商品統一管理，看商品的設定。

## 價格與特價

- 原價 `regular_price`、特價 `sale_price`；特價可以設期間（開始、結束日期）。實際賣價由 WooCommerce 依兩者算出。
- 特價要低於原價；`sale_price` 給空字串是取消特價。
- 工具：`ys-mcp__woocommerce-product-price-update`（要核准）。
- 改價會影響正在購物車和結帳中的顧客（結帳時用新價格計算），也可能跟促銷外掛的規則疊加；改之前跟使用者確認範圍。

## 庫存與 SKU

- SKU（貨號）是每個商品或變體唯一的代碼，重複會被拒絕。
- 開了「管理庫存」（`manage_stock`）才有庫存數量；沒開只有庫存狀態：`instock`（有貨）、`outofstock`（缺貨）、`onbackorder`（可預訂）。
- 訂單變成處理中（processing）、完成（completed）、保留（on-hold）時 WooCommerce 會扣庫存；取消（cancelled）或改回等待付款（pending）時回補。
- 改數量用 `ys-mcp__woocommerce-product-stock-update` 的 `increase`、`decrease`（不會跟同時結帳的顧客搶）；`set` 是直接覆蓋，要帶 `expected_quantity`。

## 商品分類與商品標籤

- 商品分類 `product_cat`、商品標籤 `product_tag` 是商品專用的分類法，跟文章的分類（`category`）、標籤（`post_tag`）是兩套、不相通。
- 用 `ys-mcp__terms-list`（`taxonomy=product_cat` 或 `product_tag`）查 ID；`ys-mcp__woocommerce-product-update` 的分類、標籤是「整份取代」，要把保留的也一起送。YS MCP 的分類工具對商品分類只讀，新增分類請使用者到後台。

## 訂單狀態

| 狀態 | 代稱 | 意思 |
|---|---|---|
| 等待付款 | `pending` | 訂單建立了、還沒付款 |
| 處理中 | `processing` | 已付款，等出貨（虛擬、可下載的訂單可能直接完成） |
| 保留 | `on-hold` | 等確認付款，例如銀行轉帳、要人工對帳的付款方式 |
| 完成 | `completed` | 已出貨、已交付 |
| 已取消 | `cancelled` | 店家或顧客取消；未付款的訂單逾時也會被自動取消 |
| 已退款 | `refunded` | 退款累計到全額時自動變成這個 |
| 失敗 | `failed` | 付款失敗或被拒 |

- 一般流程：`pending` → `processing` → `completed`；要人工確認付款的：`pending` → `on-hold` → `processing` → `completed`。
- 網站還可能有外掛加的自訂狀態（例如物流狀態）；`ys-mcp__woocommerce-order-get` 的 `next_statuses`、官方 `orders-query` 的狀態選項會列出這個網站實際有的。
- 改狀態的連帶影響：寄信（處理中、完成、保留、已退款會寄給顧客；取消、失敗會通知店家，有的版本也會寄給顧客，看信件設定）、扣或回補庫存、會員與訂閱權限、外部串接（物流、發票）。
- 工具：`ys-mcp__woocommerce-order-status-update`（永遠要核准）。改之前先 `ys-mcp__woocommerce-order-get`，把目前狀態放進 `expected_status`，並把這次轉換會寄哪些信告訴使用者。

## 退款

- 退款有兩件事：在 WooCommerce 記一筆退款（訂單上看得到、報表會扣掉），以及真的把錢退給顧客（金流退款）。
- `ys-mcp__woocommerce-order-refund-create` **只記錄、不退錢**，不呼叫金流的退款 API。回覆使用者一定要說：「已記錄退款，錢還沒退；請到金流後台，或在 WooCommerce 訂單頁用金流的退款功能把錢退給顧客。」
- 要帶 `expected_status` 與 `expected_refunded_total`，避免重複退款；退到全額時訂單自動變成 `refunded`，可能寄信給顧客。永遠要核准。
- WooCommerce 官方 abilities（10.9.1）沒有退款的 ability。

## 金流（payment gateway）

- 顧客付款走金流外掛（信用卡、ATM 轉帳、超商代碼、行動支付等）。付款結果由金流通知網站，網站再改訂單狀態。
- 不要為了「看起來已付款」把 `pending` 手動改成 `processing`：錢可能根本沒收到。先請使用者到金流後台確認。
- YS MCP 不改金流設定、不呼叫金流 API。

## 優惠券（coupon）

- 折扣類型：`percent`（百分比）、`fixed_cart`（整筆訂單折固定金額）、`fixed_product`（每件商品折固定金額）。
- 可以設最低消費、使用次數上限、每人次數、指定商品或分類、到期日、可不可以跟其他優惠併用。
- 工具：`ys-mcp__woocommerce-coupons-list`、`ys-mcp__woocommerce-coupon-get`、`ys-mcp__woocommerce-coupon-upsert`（要核准；新增的優惠券立刻能用）。新增前先查代碼有沒有重複。不提供刪除。
- WooCommerce 官方 abilities（10.9.1）沒有優惠券的 ability。

## 運送與稅

- 運送：依地址分成運送區域（shipping zone），每個區域設運送方式（固定運費、免運、自取等）；商品可以設運送類別（shipping class）調整運費。虛擬商品不需要運送。
- 稅：稅率依地址與稅務類別（tax class）計算；價格含不含稅看設定。
- YS MCP 沒有改運送、稅務設定的工具，這些請使用者到 WooCommerce 的設定頁處理。回答運費、稅金問題時以網站實際設定為準，不要猜。

## 購物車與結帳

- 購物車跟著顧客的瀏覽工作階段；結帳時重新計算價格、庫存、優惠券、運費。改價、改庫存、停用優惠券都會影響正在結帳的顧客。
- YS MCP 不代顧客下單，也不碰購物車。

## YS MCP 工具一覽（WooCommerce 工具包）

| 要做的事 | 工具 | 模式 |
|---|---|---|
| 列、讀商品 | `ys-mcp__woocommerce-products-list`、`ys-mcp__woocommerce-product-get` | 讀 |
| 改商品名稱、描述、分類、標籤 | `ys-mcp__woocommerce-product-update` | 寫 |
| 改庫存數量 | `ys-mcp__woocommerce-product-stock-update` | 寫 |
| 改價、特價 | `ys-mcp__woocommerce-product-price-update` | 要核准 |
| 列、讀訂單（個資預設遮蔽） | `ys-mcp__woocommerce-orders-list`、`ys-mcp__woocommerce-order-get` | 讀 |
| 加內部筆記（顧客看不到） | `ys-mcp__woocommerce-order-note-add` | 寫 |
| 加給顧客的筆記（會寄信） | `ys-mcp__woocommerce-order-customer-note-add` | 要核准 |
| 改訂單狀態 | `ys-mcp__woocommerce-order-status-update` | 永遠要核准 |
| 記一筆退款（不退錢） | `ys-mcp__woocommerce-order-refund-create` | 永遠要核准 |
| 優惠券 | `ys-mcp__woocommerce-coupons-list`、`ys-mcp__woocommerce-coupon-get`、`ys-mcp__woocommerce-coupon-upsert` | 讀／要核准 |
| 銷售摘要 | `ys-mcp__woocommerce-reports-sales` | 讀 |

## WooCommerce 官方 abilities（10.9 起）

WooCommerce 10.9 起內建商品與訂單的 abilities（10.9 以前沒有，網站只有上面的 YS MCP 工具）。YS MCP 把它們列在授權頁的「WooCommerce 官方能力」群組，跟其他工具一樣要管理員授權；MCP 工具名是把 `/` 換成 `__`（例 `woocommerce__products-query`）。

| ability | 用途 | YS MCP 預設模式 |
|---|---|---|
| `woocommerce/products-query` | 查商品：`id`、`search`、`sku`、`status`、`product_type_alias`、`stock_status`，分頁 | 唯讀，自動 |
| `woocommerce/orders-query` | 查訂單：`id`、`status`、`customer_id`、`billing_email`、日期區間，分頁；可含品項 | 唯讀，自動 |
| `woocommerce/order-add-note` | 加訂單備註 | 寫入，自動；`customer_note=true`（寄給顧客）時要核准 |
| `woocommerce/product-create` | 建商品（physical、virtual、digital、affiliate、grouped） | 寫入，自動；**沒帶 `status` 時 WooCommerce 會直接上架**，所以沒帶 `status`、或 `status` 不是 `draft`／`pending`／`private` 時要核准；要免核准先建草稿，請明確帶 `status: "draft"` |
| `woocommerce/product-update` | 改商品 | 破壞性，預設每次要核准（管理員改成自動時，改價或上架仍要核准） |
| `woocommerce/product-delete` | 刪商品：預設移到垃圾桶，`force=true` 永久刪除 | 破壞性，預設每次要核准（改成自動時，`force=true` 仍要核准） |
| `woocommerce/order-update-status` | 改訂單狀態 | 破壞性，永遠要核准 |

- 授權頁的預設組合：「唯讀」（以及每個組合）含兩個查詢；「商店」另外含其餘五個寫入與破壞性的，模式照上表。
- **兩邊都做得到的事，優先用 `ys-mcp__woocommerce-*`**：它們有讀後鎖值（`expected_status`、`date_modified`）、個資遮蔽、狀態轉換會寄哪些信的說明。官方 abilities 用在 YS MCP 工具沒有的事：建立商品、刪除商品、改 SKU 或上下架狀態。
- `orders-query` 照 WooCommerce 的格式回傳，可能含顧客姓名、Email、地址；YS MCP 只遮金鑰、權杖這類秘密，不遮個資。只需要狀態或金額時用 `ys-mcp__woocommerce-orders-list`。
- `product-create`、`product-update` 的參數依 `product_type_alias` 分成幾組；YS MCP 列出的 inputSchema 是所有可能參數的合集，送出時伺服器照原本的規則檢查，組合不對會回錯誤。例如：庫存欄位（`manage_stock`、`stock_quantity`、`stock_status`）只有 `physical`、`virtual`、`digital` 能用；`affiliate` 有價格、沒有庫存欄位，另外用 `external_url`、`button_text`；`grouped` 沒有價格，用 `grouped_products`；`product-update` 不帶 `product_type_alias` 時只能改名稱、SKU、描述、短描述、狀態。
- 描述可以有安全的 HTML；YS MCP 一樣檢查不安全的 HTML 與網址（`javascript:` 這類會被拒收）。
- 照 WooCommerce 官方的慣例，清單類 ability 回傳 `{<集合名>: [...], total_pages, page, per_page}`，用 `page`、`per_page` 翻頁，`page` 到 `total_pages` 就沒有下一頁（以實際回傳為準）。
- 其他 WooCommerce 擴充外掛照官方慣例用自己的命名空間、類別 `woocommerce`；YS MCP 把這些也算進商店類，模式照 annotations 判斷。
- WooCommerce 自己舊的 MCP 端點（`/wp-json/woocommerce/mcp`，已棄用）不是 YS MCP，不要透過 `rest-request` 去叫它。

## 常見陷阱

1. **改父商品的價格**：可變商品要改變體，父商品會被拒絕。
2. **金額寫成數字或加符號**：用字串，不加 `NT$`、不加千分位。
3. **以為記了退款就退錢了**：一定要告訴使用者錢還沒退。
4. **手動把未付款訂單改成處理中**：先確認金流真的收到錢。
5. **改狀態沒想到會寄信、動庫存**：先 `order-get` 看 `next_statuses`，告訴使用者再送。
6. **把商品當文章、商品分類當文章分類**：商品用商店工具，分類用 `product_cat`。
7. **用 `set` 覆蓋庫存**：會蓋掉同時間顧客下單扣掉的數量，改用 `increase`、`decrease`。
8. **想下架就刪除商品**：永久刪除後舊訂單的品項還在、但連不到商品；要下架請改成草稿或私密。
9. **直接改正在結帳的商品價格或優惠券**：會影響正在結帳的顧客，先跟使用者確認時機。

## 其他指引

- `woocommerce`：YS MCP WooCommerce 工具的完整參數、核准流程、常見錯誤回覆。
- `wordpress-basics`：文章、頁面、區塊、媒體、分類等 WordPress 基本觀念。
- `yscart`：網站用 YS CART 時看這份（YS CART 不是 WooCommerce）。
