# Changelog

## 1.5.0（2026-12-25）

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.9。

### YS CART：後台每一個設定頁都能讀、能改

之前金流、物流、發票與商店設定只開放逐欄審過的欄位，測試或正式環境、開立方式、課稅別、供應商總開關、訂閱、安全、進階、多溫層都要到後台改，通知信、頁面對應、Webhook 這些頁沒有工具。現在 `yscart-settings-sections` 的一個區塊就是一個後台設定頁，頁面上看得到的一般欄位都能改，一律要管理員核准。欄位以後台那一版的表單為準，YS CART 之後加欄位不用等 YS MCP 更新。

- 新增的區塊：
  - 供應商總開關：`providers`（金流、物流）、`invoice_providers`（電子發票）。打開後回它的設定區塊，再看還缺哪些欄位。
  - 金流與物流：`linepay`、`tappay`、`tappay_payment`、`firstbank_twpay`、`tcat`、`quickbuy`、`quickbuy_logistics`、`shipping_pickup`（門市自取）；`payment_setup`、`shipping_enabled` 可以改順序。
  - 電子發票：`amego`、`smilepay`、`donate_codes`（捐贈碼，可以新增）。
  - 通知信：`email_switches`（每一封寄不寄）、`email_template`（主旨與內文，附可以用的變數）。
  - `page_settings`（頁面對應）、`restriction_rules`（限制規則）、`webhook`、`social_login`、`social_login_provider`、`ai_settings`。
  - `credit_rules`（購物金規則，可以新增）、`member_tier_settings`、`combo_settings`、`design_theme`（前台配色）、`admin_theme`（後台選單外觀）。
  - 商店設定的安全、進階、訂閱、多溫層、註冊系統、美安分頁。
  - 附加外掛：`affiliate`、`affiliate_tier`、`smart_search`、`chat_widgets`、`preorder_custom`、`mt_layer`、`mt_webhook`、`flavor_catalog`、`flavor_picker`、`flavor_product`、`flavor_daily`、`watermark`、`audiobook_player`。
- `yscart-settings-get` 每個欄位回名稱、說明、選項、限制、能不能改與原因，另外回還沒填的欄位（`not_filled`）、要拿去金流後台登記的網址（`callback_urls`）、後台網址（`page_url`）。有很多筆的區塊不帶 `item` 會列出有哪些。
- `yscart-settings-update` 可以新增一列、刪掉一列（`remove_rows`）、新增一筆（`item: "new"`）、改順序。**改之前要先用 `settings-get` 讀過那個區塊**，沒讀過會回 `ys_mcp_yscart_read_first`。
- 一列一列的清單（限制規則、自取地點…）與捐贈碼，後台用第幾筆當編號。核准單會記著那一列當時的內容，執行時不一樣（前面刪掉一列、換了順序）就不送出，要重讀再送。購物金階梯的門檻、上限、類型整組一起比。
- 核准單寫的是後台看得到的名稱與選項，不是欄位代號；從前後值看不出來的後果另外寫一句，例如關閉一家金流後結帳頁會少掉它的付款方式、有幾筆訂閱用它自動扣款。數字範圍、格式與選項照後台表單檢查，不合的在開核准單之前就說明。有的欄位要另一欄選了某個值 YS CART 才會存（例如購物金的階梯上限），讀取時就寫出來，沒有一起改的也先說明；單獨改會被 YS CART 改回去、或配到別筆的也是，例如選「限定期間」沒有填日期、換掉生日券範本沒有給天數。
- 改設定的核准單不再寫「這是破壞性操作，建議先備份資料庫」：原來的值都在單上，再改回去就好。裝了 UpdraftPlus、開了執行前備份的網站照樣先備份。
- 照舊不能改：金鑰、密碼（只看得到填了沒有）；商店代號、帳號、銀行轉帳的帳戶（只看得到後 4 碼）；權限設置、API 金鑰的建立與撤銷、外掛授權、安裝精靈、多溫層啟用精靈；清除、重設、立即發放這類一次性的動作。
- 白牌設置拿掉頭像開關，YS CART 3.0.6 已經沒有這個設定。

### YS CART 訂單：跟著 3.0.6 的新規則

YS CART 3.0.6 起，牽涉款項的動作要店家自己在後台勾選確認。YS MCP 不代勾，一定會被擋的在開核准單之前就說明原因與去哪裡處理。YS CART 3.0.5.1 以前的網站照原本的規則。

- 改狀態多三種不開核准單的回覆：
  - `ys_mcp_yscart_shop_confirm`：要店家自己確認。顧客回報過轉帳的訂單要取消、收過錢的「訂單異常」要改回待付款、金流收過錢卻沒有入帳到這張訂單的要取消。
  - `ys_mcp_yscart_payment_pending`：有一筆付款還沒有結果。改成付款失敗、逾時不收；改成已取消時，3.0.6 起 YS CART 會先向金流查一次，核准單會寫出來。
  - `ys_mcp_yscart_status_refused`：YS CART 不准這樣改，例如訂閱的續約訂單不能用改狀態標記成已付款。
- 送出後 YS CART 才說要店家勾選的（查不到金流的結果、款項剛有變動），改狀態、移到垃圾桶、永久刪除都回同一個 `ys_mcp_yscart_shop_confirm`，之前回「被 YS CART 拒絕」。
- 永久刪除：垃圾桶裡的訂單還有款項要店家確認、或繳費代碼還沒到期的，開核准單之前就說明。
- 移到垃圾桶、永久刪除沒有做成時，回覆另外寫訂單現在的狀態（YS CART 可能已經先改成已取消）與能不能再送一次。
- 修正：取消等候付款的 PayUni ATM、超商代碼訂單，核准單寫「取消後若顧客付款，訂單不會自動恢復」。YS CART 3.0.5 起其實會自動恢復訂單，現在照網站上的版本寫。
- 「訂單異常」改成取消、付款失敗、逾時，3.0.6 起會補回庫存；出貨過的訂單不會。核准單照版本與訂單寫。
- 給店家的「新訂單」信，3.0.6 起一張訂單只寄一次、改回待付款不寄，核准單跟著改。
- 「訂單異常」而沒有還沒退的錢，3.0.6 起可以移到垃圾桶。

### YS CART 狀態

- `yscart-status` 的 `addons` 列出裝了的每一支附加外掛：有沒有啟用、版本、能不能更新、對應哪些設定區塊與工具。之前只列啟用中的。
- 新增 `license`（授權有沒有效、什麼時候到期，不回授權碼）與 `todos: true`（一併讀後台首頁的待處理事項）。

### 修正

- 修正：用 `yscart-product-update` 改商品的其他欄位時，描述裡寫成文字的標籤與空白符號（`&lt;b&gt;`、`&nbsp;`）會被換成真的標籤與字元。現在照原樣送回。其他有編輯器的欄位一樣。
- 修正：YS CART 把拒絕的原因寫在欄位旁邊時，之前只回「請修正標示的欄位」，現在帶回每一欄的原因。
- 修正：同一個帳號的好幾個請求同時讀 YS CART 後台頁時，WordPress 的登入紀錄會互相蓋掉，有的會被轉回登入頁；綁定的是一般管理員帳號時，那個人剛登入的也可能被登出。現在排隊改。
- 修正：購物金階梯、生日券這種有好幾筆的清單，之前只讀到最後一筆、只寫第一筆。現在整份讀、整份改。
- 修正：折扣活動的階梯規則、加價購活動的商品，後台用第幾列當編號。用 `yscart-promotion-update` 改其中一列，核准之後前面的列被刪掉、那一格的值又剛好一樣時，會改到別列；改的是最後一列時，會多出一列。現在那一列的內容跟讀的時候不同、或已經不在，就不送；改這種欄位之前要先用 `yscart-admin-form-get` 讀過那一筆，每改過一次也要重讀。
- 修正：清單的第一個選項在後台是鎖住的，整個清單就不能改。
- 修正：`yscart-admin-form-get`（讀後台表單）與 `yscart-customer-credit-ledger`（顧客購物金紀錄）給了不存在的編號，之前回一張空白表單、餘額 0，現在回 `ys_mcp_yscart_not_found`。資料庫讀不到時，這支和 `yscart-customer-get`（會員資料）都回 `ys_mcp_yscart_uncertain`，不會說成餘額 0 或找不到會員。
- 修正：`payment_setup` 會回一個隱藏欄位 `ys_ec_gateway_scope`，現在不回。
- 補齊電子發票、金流、物流、AI 服務的金鑰與外掛授權碼的遮蔽。
- YS CART 的工具收到遮蔽字樣（`[ys-mcp-masked…]`）回 `ys_mcp_masked_value`，不會把它寫進商品、訂單或設定。
- PayNow 物流的帳號、速買配的 Grvc、美安的代號照帳號的規則處理，只看得到後 4 碼；分潤主的收款帳號只看得到有沒有設定。都不能改。
- 「ERP／POS API 金鑰」改稱「API 金鑰」，跟 YS CART 3.0.6 一致。

### 給開發者

- 核准單的預覽（`ys_preview` 與篩選器 `ys_mcp_approval_preview`）多收一個 `notes`：表格下面的灰字說明，最多 10 則，不算警示。
- 工具定義多一個選填的 `reversible`（ability 的 meta `ys_reversible`）：改前的值都寫在核准單上、改得回去的工具，沒有 UpdraftPlus 時核准單不寫「建議先備份資料庫」。

## 1.4.9（2026-12-23）

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.8。

### WooCommerce 批次匯入：別的匯入外掛在用的 CSV 可以直接匯

- 新增 `on_price_conflict`：商品的自訂欄位會算出價格（例如代購定價）、檔案裡也有原價與特價時，之前兩邊只差 1 元也是整列不合格，沒有辦法放行。現在可以選 `row`（照檔案給的）或 `computed`（照算出的）；沒選時照舊擋下，訊息列出兩邊各是多少。選了哪一邊會寫在核准單上；試算會寫出幾列的價格不一樣，寫入後的結果也會在那幾列附說明（`notes`）。
- 選 `row`、又只更新自訂欄位時（`update_fields: ["fields"]`），售價完全不動，檔案裡有沒有價格都一樣。之前算出的價格一定會改到售價。選 `row`、那一列的原價與特價都空白時，照算出的寫。
- 修正：狀態欄寫中文或英文標籤（已發佈、草稿、待審、私人、Published…）時，之前整列不合格，現在認得。
- 修正：數字、價格、日期欄寫 `null` 時，之前是錯誤，現在當空白；數字、日期、時間類的自訂欄位（含 ACF、JetEngine）也一樣，文字類的照字面。
- 修正：焦點關鍵字超過 5 個時，之前整列不合格，有 Rank Math PRO 的網站也一樣。現在照網站的上限（PRO 是 100 個）；從檔案匯入的，超過上限也照檔案存、附警告。文章匯入與其他 Rank Math 工具也改照網站的上限。
- 圖片：直接送的列（`products-import`）給本站媒體庫的網址時，用原來的附件，不再下載一份（CSV 原本就這樣）。網址沒有檔名時（例如圖片主機的 `…/public`），英數標題會當檔名，之前都存成 `public.jpg`。
- 自建模組的 `compute` 回呼，批次匯入時多收到 `row_props` 與 `price_from`（見 `docs/module-contract.md`）。

### 網站關掉 YS CACHE 的「自動清除」

- 之前 AI 改完內容仍會替它清快取。現在照網站的設定不清，稽核訊息寫「沒有清快取」；使用者要 AI 清的 `cache-purge`、`cache-flush` 照清。

### YS CART 訂單

- 修正：貨到付款（含超商取貨付款）與門市自取付款的訂單還沒收到錢時，查詢與核准單之前寫「已付款，處理中」。現在寫「貨到付款，取貨時付款」，並說明 `paid_at` 是訂單成立的時間，不是收款時間。
- 修正：這種訂單改成取消時，核准單之前寫 YS CART 會擋下來，實際上可以取消。現在寫還沒收到錢、不用退款。
- 已收款的訂單改成取消、付款失敗、逾時，開核准單之前就拒絕（`ys_mcp_yscart_paid_order`）。之前會開單，核准之後才被 YS CART 擋下。
- 已取消、付款失敗、逾時的訂單，庫存已經歸還、YS CART 不讓改回的，開核准單之前就拒絕（`ys_mcp_yscart_stock_returned`）。
- 有付款紀錄、YS CART 又算不出還留著款項的訂單要改成取消時，核准單提醒先到金流後台核對。
- 修正：核准單上「會執行」的項目照訂單現在的狀態、照網站上那一版 YS CART 自己的判斷寫。已出貨的訂單取消後庫存不會自動補回；「訂單異常」直接改成取消，庫存不會補回；推薦獎勵只有改成取消才收回；取消時會自動作廢發票的也會寫；從「已取消」「訂單異常」改成付款後的狀態，購物金回饋、會員等級等會再執行，也會列出來。之前一律寫會回補庫存。改成已出貨時「處理延後的託運標籤」那一句拿掉，YS CART 不會做這件事。
- 修正：貨到付款的訂單改成處理中，YS CART 寄的是「貨到付款訂單成立」，核准單之前寫付款完成。
- 修正：`yscart-order-trash` 之前寫可以在後台還原。YS CART 的垃圾桶不能還原，現在寫清楚；會先取消的訂單，核准單列出取消時會做的事；YS CART 不收的（例如已收款、取消後的付款監控還沒結束），開核准單之前就說明原因（`ys_mcp_yscart_trash_refused`）。
- `yscart-order-delete`：不在垃圾桶裡的訂單，開核准單之前就拒絕（`ys_mcp_yscart_not_in_trash`）。

### 其他

- 修正：兩個請求在同一刻上傳同名的檔案（或背景下載同名的圖片）時，後寫的會蓋掉先寫的，兩個附件變成同一個檔案。現在挑好檔名就先佔住，被用掉就換一個。
- 替 AI 送出 YS CART 後台表單用的登入工作階段，寫上是哪一個 AI 代理（`ys_mcp_agent_id`、`ys_mcp_agent_name`），其他外掛的操作紀錄可以用來辨認；另外接了篩選器 `ys_admin_menu_history_origin`，回傳代理名稱。
- 內附的 YS 後台共用樣式更新到 1.1.2：說明文字裡的長網址在窄螢幕會換行，頁面不再被撐寬。

## 1.4.8（2026-12-23）

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.7。

### YS CART 說的原因照實帶回

- 修正：YS CART 3.0.5 起，多數「沒有改到」的原因只在後台頁面上印一行灰字，之前讀不到，工具只回「沒有儲存」。現在讀得到，錯誤訊息會附上 YS CART 說的原因，例如「這張訂單已經有物流單，收件資料不能再改」。
- 修正：`yscart-order-customer-update` 只改到一部分時（帳單存了、收件資料不准改），之前回成功，`changed` 還列出全部欄位。現在 `changed` 只列真的改到的欄位，沒改到的欄位與原因寫在 `warnings`；全部沒改到就回錯誤。
- `yscart-settings-update`、優惠、分類與品牌的修改也以讀回的結果為準：要改的欄位都還是原來的值才回被拒。設定頁只擋下其中一欄、其他照存時（例如統一編號不合規則），回成功，沒改到的欄位與原因寫在 `warnings`；存成別的值的欄位（YS CART 去空白、取整數，或 Logo 不是圖片而存成 0）也列在 `warnings`，現在的值在 `readback.stored`。
- 修正：優惠、分類、品牌已經啟用、停用或刪除，只是頁面上另外有錯誤訊息時，之前回被拒；現在回成功，那句話放在 `warnings`。
- 修正：訂單狀態改好了，但 YS CART 另外說有事要處理時（例如訂單已取消，物流單沒有跟著取消），那句話之前只在 `notices`，現在也寫進 `warnings`。
- 修正：訂單改好狀態後，YS CART 又自動改成別的狀態時（例如開了「純數位訂單付款後自動完成」），之前回沒有改到；現在回成功，`status` 是現在的狀態，`warnings` 寫明原因。
- 修正：別的外掛在後台頁面上印的錯誤通知，之前可能被當成 YS CART 拒絕；找不到表單時，錯誤訊息也可能附上 WordPress 的更新通知。現在只看 YS CART 自己說的話。
- 修正：YS CART 停下來並寫明沒有儲存時（例如「活動欄位格式錯誤，未儲存。」），之前說成後台回錯誤（HTTP 500），現在照它的話回。
- 修正：電話、郵遞區號、統一編號只差開頭的 0 或 + 時，之前算成一樣，補上去沒有存到也回成功。
- 修正：訂單備註有 HTML 標籤時，YS CART 存的是去掉標籤的內容，工具卻回「備註沒有加上」。

### 送出之後沒有拿到結果

- 修正：內容送出後等 60 秒沒有回應或連線中斷，之前回「網站連不到自己的後台」，看起來像沒有送出去，重送可能多建一筆。現在回結果待確認（`ys_mcp_yscart_uncertain`），寫明先讀回再決定要不要再送。伺服器回 5xx，或處理完導到的頁面連不上、又沒辦法讀回確認時也一樣。真的沒連上才回 `ys_mcp_yscart_loopback_failed`。
- 批次上架遇到這種情況，那一列標成 `uncertain`（之前標成 `failed`）；新增的列寫出去哪裡找有沒有剛建立的商品。
- 結果待確認時，頁面快取照這次改的東西清（之前逾時與 5xx 不清、其他清整站）：訂單、會員、發票、草稿商品與新增的優惠（一律先停用）不清；隱藏的商品與商品頁籤只清那個商品的頁；上架的商品、改上下架、設定、修改優惠、分類、品牌與全站頁籤清整站。
- 修正：一次啟用或停用多筆優惠，或一次刪除多筆優惠、分類、品牌，只做完一部分時，寫出哪幾筆已經處理好、哪幾筆沒有，並且清快取。
- 修正：寫入之後讀不到資料表時（訂單、商品、優惠、分類、品牌）回結果待確認，不再說沒有改到，也不再當成已經刪除。庫存加減好、只是讀不到現在的數量時，`stock_qty` 回 null（之前回 -1，意思是不管理庫存），`warnings` 寫明不要再送一次。

### 規格的價格

- 修正：新增規格沒有給價格時（`yscart-product-create`、`yscart-product-variants-update`、批次上架），之前會存成 0 元。現在用商品的價格；商品也沒有價格，或只給了比商品價格高的特價時不送出，並說要補 `price`。真的要 0 元請寫明 0。
- 修正：把既有規格的價格改成空白，之前也會存成 0 元，現在不收。

### 清快取

- 修正：商品描述或頁籤存好後檢查不過、換回原本的內容時，網址代稱是中文的商品頁沒有真的清到，訊息卻寫已清。
- 修正：JetEngine 的關聯寫入後檢查不過、還原也失敗而回錯誤時，兩邊的頁面沒有清。
- 修正：綁定的帳號沒有編輯文章的權限時，改 JetEngine 自訂內容類型後沒有清快取（YS CACHE 不會偵測這種帳號的寫入）。

## 1.4.7（2026-12-23）

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.6。

### 寫入後清快取：別的外掛順帶寫的設定不再讓整站重新生成

- 修正：更新文章、上傳或修改媒體時，別的外掛常會順帶寫自己的設定（計數、紀錄、快取版本），之前每一個都算成網站設定變更，每次都清整站。現在改內容的工具只清那幾頁，只有每一頁都會用到的設定被改到才清整站：網站名稱與標誌、首頁、固定網址、佈景主題與外觀、小工具、日期格式、語言、購物車與結帳頁、GreenShift 全域類別、YS CART 商品目錄的版本。網站可以用 `ys_mcp_global_options` 篩選器增減這份清單，只放 `'*'` 就回到每個設定都算。
- 直接改設定的工具（`option-update`、`site-identity-update` 這類網站設定、`jetengine-options-update`、`module-option-patch`）照舊改到任何設定都清整站。
- 第三方外掛的工具、`cron-event-run`，以及 `rest-request` 的設定路由與外掛路由，YS MCP 不知道會改什麼：沒有改到公開的文章時，改到任何設定都清整站（例如上傳圖片再存進設定）；同時改到公開的文章就只清那幾頁。`rest-request` 的 WordPress 文章、媒體、分類路由照改內容的工具處理。第三方可以在 ability 的 meta 宣告 `ys_changes_options`：`true` 照直接改設定的工具處理；`false` 代表寫到的設定都是順帶的，只有每一頁都會用到的設定才算。
- 清整站時，稽核訊息寫出是什麼造成的：設定的名稱（最多列 3 個，更多寫總數）、選單、分類項目（附分類法）、共用版面的類型、佈景主題、外觀自訂、外掛啟用停用或更新。
- 印在每一頁上的共用版面多兩種：`wpcode`（WPCode 的程式碼片段）、`pys_event`（PixelYourSite 的事件），改到就清整站。
- 修正：有些工具寫在外掛自己的資料表，記不到變更，之前寫完沒有清快取，例如 YS CART 的商品上下架、改庫存、丟垃圾桶與品牌。現在由工具自己標記要清哪些頁：YS CART 的商品、分類、品牌、優惠、設定、自訂物流、頁籤與批次上架，TranslatePress 的譯文（同時是選單上的字就清整站）與多語顯示規則，JetEngine 的關聯與自訂內容類型（站上的 YS CACHE 會自己偵測這類資料表時，自訂內容類型由它清），`rankmath-social-update` 改分類或作者的社群設定。
- YS CART 商品要清哪些頁看狀態：上架的商品改了清整站；庫存與單一商品的頁籤只清那個商品頁（網址帶 `?product=` 的清它所在的那一頁，YS CACHE 會一起清掉帶查詢字串的副本），庫存在有貨與賣完之間切換時，列表上的「已售完」也要跟著變，才清整站；隱藏的商品只清它自己的頁，改了網址代稱連舊的網址也清；草稿不清（之前草稿改價格、改描述也會清整站）。
- 修正：`yscart-order-trash` 把還沒取消的訂單移到垃圾桶時，YS CART 會先取消、當場補回庫存，之前商品頁與列表上的「已售完」不會跟著更新。現在照上一條庫存的規則清。`yscart-order-status-update` 取消訂單時，庫存是稍後由 YS CART 每分鐘的排程補回，不在這次寫入裡，不會跟著清；要馬上更新商品頁，等庫存補回後用 `cache-purge` 清那一頁。
- 修正：工具回錯誤、但途中已經改到東西時（例如商品的其他欄位存了、只有描述被換回，或批次上架的一列只存了一部分），之前不清快取，頁面會停在舊的內容。現在照樣清，稽核訊息寫出錯誤與清了哪些快取。還有兩種情況不會清，要用 `cache-purge` 補：YS CART 的後台表單送出後逾時或伺服器出錯、沒有收到結果；第三方外掛的工具、`cron-event-run`、`rest-request` 只改到設定就回錯誤。
- 修正：WooCommerce 批次上架的圖片在背景下載，掛到商品之後沒有清商品頁。現在會清（站上的 YS CACHE 會自己偵測商品變更時，由它清）。

## 1.4.6（2026-12-22）

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.5。

### 寫入後清快取補齊

- 修正：只改欄位的工具寫入後沒有清快取。`post-featured-image-set`、只給 `featured_media` 的 `post-update`、`post-meta-update`、`fields-update`（ACF 與已註冊的欄位）、`media-update`、WooCommerce 只改庫存的寫入，都不會觸發文章儲存，之前快取外掛不知道要清。現在寫入工具執行期間也記文章欄位的變更（編輯鎖這類內部欄位和草稿的欄位不算），附件和商品變體改清所屬的文章，附件另外清用它當精選圖片的文章。`fields-update` 改分類或使用者的欄位時清整站。
- 修正：改導覽、範本、範本組件、同步樣式、全域樣式、頁面產生器的頁首頁尾、表單這類印在每一頁上、沒有自己網址的共用版面時，之前什麼都沒清，現在清整站。清單跟 YS CACHE 的一樣，網站可以用 `ys_mcp_global_post_types` 篩選器增減。
- 逐頁清除多清幾種會列出這篇文章的頁面：一般文章加文章頁（用靜態首頁、文章列表放在另一頁的網站）、作者彙整、年／月／日彙整；商品加 WooCommerce 商店頁。
- 新支援 FlyingPress、Cache Enabler、WP Fastest Cache、Breeze、Nginx Helper：寫入後逐頁或整站清，`cache-purge`、`cache-flush` 也會清。FlyingPress 整站只清 HTML 頁面；Breeze 只能照文章清；Nginx Helper 在它的設定裡沒開啟清除時不清，結果記成略過。
- `cache-purge` 的說明補上：自訂文章類型用一般頁面加區塊或短代碼列出時，發佈後用 `scope=page` 清那一頁。

## 1.4.5（2026-12-20）

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.4。

- 修正：「連線 AI 助理」1.4.3 起的預設位置 2.1 會跟別的外掛的選單撞號（例如快取管理也用 2.1）。WordPress 撞號時會把後登記的往後挪，連線 AI 助理就跑到 MCP 主控台和別的選單後面。現在兩個選單改用 2.01、2.02，排在「控制台」後面、其他外掛常用的 2.1、2.2 前面，沒用 YS Admin Menu 存過順序的站會是控制台、連線 AI 助理、MCP 主控台。

## 1.4.4（2026-12-20）

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.3。

- `yscart-email-logs-list`：YS CART 3.0.6 起寄信紀錄的日期篩選照網站時區的當天算，這一版的 `created_at` 也跟著改用網站時區寫出（用 YS CART 附的時間戳換算）。資料庫時區跟網站時區不同時，篩選的日期和列出來的時間不會再差一個時差。YS CART 3.0.5 以前照舊輸出原本存的時間。

## 1.4.3（2026-12-19）

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.2。

### 核准統一在 MCP 主控台

- 「MCP 系統設定」拿掉「核准佇列」分頁，核准單統一在「MCP 主控台 → 核准單」核准、拒絕。舊的核准佇列網址會轉到主控台的核准單。
- 網站管理員和主控台「管理」級的人，「連線 AI 助理」不再有「我的核准單」，舊網址轉到主控台。開不了主控台核准的人照舊在「我的核准單」核准自己的單。
- 修正：網站管理員在「我的核准單」看自己的單時，限網站管理員核准的單只顯示「這張單一律由網站管理員核准」、沒有核准按鈕。現在網站管理員在哪一頁都能核准任何單，這句提示只顯示給不是網站管理員的人。
- AI 收到的「需要核准」訊息、工具說明與核准單提醒，改成寫實際能核准的地方：能進主控台核准的人寫「MCP 主控台 → 核准單」，其他人寫「連線 AI 助理 → 我的核准單」。

### 選單位置

- 「連線 AI 助理」「MCP 主控台」的預設位置改到 WordPress「控制台」後面的第 2、3 位。用 YS Admin Menu 存過選單順序的站，照 YS Admin Menu 的排法。

## 1.4.2（2026-12-19）

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.1。

- 「MCP 主控台」從「YS 工具箱」底下移出，改成側欄頂層選單，放在「連線 AI 助理」下面。網站管理員和被指定的人看到的位置一樣。
- 有待核准的單時，「MCP 主控台」選單旁顯示待核准數（和主控台「核准單」分頁的數字相同）。

## 1.4.1（2026-12-16）

### 配合 YS CART 3.0.5

不用改資料表（資料表版本仍是 10），可以直接降回 1.4.0。

- `yscart-product-update` 開始或停止管理庫存時，YS CART 3.0.5 起如果開表單後庫存被訂單或別人改過，YS CART 會保留現在的庫存、其他欄位照存。工具不再當成失敗，改回 `stock`（`applied: false`、要的庫存、現在的庫存、下一步），`changed` 不列庫存，讀回也不把庫存算成不一致；AI 不會自動重送。
- 認得 YS CART 3.0.5 的錯誤樣式（不帶框的紅字段落），也認得「…時資料庫沒有正常回覆」這類說法：這種情況一律回 `uncertain`（送出了、還沒讀回結果），先讀回核對，不再當成被拒絕。修正前，購物金活動、加價購、會員等級、折扣活動等新增遇到這句時會回「被拒絕」，AI 可能再建立一次。
- 後台紀錄新增（品牌、購物金活動、優惠券、會員等級等）找「這次建立的是哪一筆」改得更保守：先看 YS CART 導回的網址、再看重畫的表單；都沒有時，資料表裡最新的一筆只當線索，名稱相符才說「可能是這次建立的」，不帶編號、不給修改提示，避免指到別人同時建立的那一筆。
- 沒拿到存檔結果時，照事實寫送了什麼、讀回看到什麼與下一步；全站頁籤與商品頁籤先讀回再判斷。批次上架停在半路的列標 `uncertain`，錯誤開頭寫有幾列可能已寫入。
- 錯誤訊息改寫成具體說明發生了什麼與下一步（OAuth 權杖換發、核准單建立、媒體下載等），不再只說「請稍後再試」。

### 其他

- 後台「連線說明」ChatGPT 分頁的三張說明圖重新裁切：只留視窗本身（不再夾到旁邊被切半的畫面），並用橘框加步驟編號標出每一步要填、要按的地方；圖說補一句編號的意思。
- 核准佇列：有「要注意」標示的單，工具附的提醒直接列在摘要下面（最多三則，超過的在「查看內容」裡），不用先展開才看得到。
- `wp ys-mcp agent delete` 碰到啟用中的代理時，錯誤訊息附上撤銷與停用的指令（`wp ys-mcp agent revoke <id>`、`wp ys-mcp agent disable <id>`）。

## 1.4.0（2026-12-11）

### 批次上架與匯入、自訂欄位、JetEngine、ACF、Elementor 動態標籤

升級影響：新增資料表 `ys_mcp_jobs`（資料表版本 10，放商品匯入的背景工作）；既有連線的 Blocksy 發布授權改成自動（見下）。降回 1.3.0 不會刪這張表，可以直接降（Blocksy 發布在 1.3.0 照舊一律要核准）。

**WooCommerce 批次上架（取代匯入外掛）**

- 新工具 `woocommerce-products-import-preview`、`woocommerce-products-import`：一次最多 50 列，簡單、可變、外部商品；規格與屬性、分類路徑（「父 > 子」，可自動建）、品牌、標籤、相關商品、圖片網址（背景下載）、庫存、運送、Rank Math、自訂欄位一起寫。用 ID、SKU、GTIN 或匯入鍵比對既有商品，`on_existing` 決定更新或略過，`update_fields` 只改指定的欄位群組（取代「匯出→改價→匯回」）。只建草稿自動執行；會上架或改到已上架商品要網站管理員核准。
- 新工具 `woocommerce-products-import-file`：WooCommerce 匯出格式、`meta:`／`tax:` 欄的 CSV、或自訂欄位對應；先 `dry_run` 看前幾列解析結果與總列數，正式執行一律核准，背景分段跑；中斷的工作會接續，新建到一半的商品核對標記後移到垃圾桶（不永久刪除）。資料庫要 MySQL 5.7.5／MariaDB 10.0.2 以上。`woocommerce-import-job-get`、`woocommerce-import-job-cancel` 查進度、取消。
- 新工具 `woocommerce-products-bulk-status`：最多 200 個商品改狀態（上架、草稿、待審、私人、垃圾桶）；會上架或動到已上架的商品時要網站管理員核准。

**文章批次匯入**

- 新工具 `posts-import-preview`、`posts-import`：任何可寫的文章類型，一次最多 20 篇；分類與標籤、主圖網址、內文外部圖片下載進媒體庫並換網址、Rank Math、自訂欄位。用 ID、網址代稱或匯入鍵比對，可安全重送；圖片下載有時間預算，沒做完的列下次再送。全是草稿自動執行；發佈、排程或改到已上線文章要核准；清空自訂欄位或項目變少只限網站管理員核准。核准後比對結果變了（例如同代稱的文章被建立）整批不執行、請重新預覽。中斷時新建到一半的文章，下一次匯入移到垃圾桶。

**YS CART 批次上架**

- 新工具 `yscart-products-import-preview`、`yscart-products-import`：一次最多 20 件，含規格、庫存、圖片與商品頁籤（新增商品可直接帶頁籤）；用 ID 或 SKU 比對。上架、改已上架商品要核准；改價格或規格只限網站管理員核准。

**自訂欄位（欄位層）**

- 新工具 `fields-schema`、`fields-get`、`fields-update`：文章、商品、分類、使用者、選項頁的自訂欄位，來源包含已註冊的 meta、ACF、JetEngine meta box，以及外掛用 `ys_mcp_register` 的 `fields` 宣告的欄位（可宣告計算規則，例如由輸入算出售價）。草稿自動執行；已上線的物件要核准；清空欄位或項目變少只限網站管理員核准。模組契約更新到 0.6。

**JetEngine**

- 新的 JetEngine 工具包（JetEngine 啟用時才有）：自訂內容類型（CCT）的列表、讀、存、刪；選項頁讀寫；關聯的查詢與連結；Query Builder 與 listing 範本列表。寫入預設要核准，刪除永遠要核准。

**Elementor 動態標籤**

- `element-set-content`、`element-insert`、`page-write` 可以用 `dynamic` 綁定動態標籤（文章欄位、ACF、JetEngine）；伺服器檢查標籤、控制項、設定與欄位後才寫入，原始 `__dynamic__` 字串仍不接受。會執行程式、讀網址參數或使用者資料的標籤與設定不開放。
- 新工具 `elementor-dynamic-tags-list`：列出可用標籤、設定與可選欄位。
- JetEngine 的 listing 範本可以用 Elementor 工具編輯；Dynamic Field 等會自己取資料的元件，資料來源照同一套規則檢查。

**安全性**

- 寫入內容不再收會讀資料的短代碼（`ys_mcp_data_shortcode`）：`[jet_engine]`（含 `[jet-engine]`）、`[jet_engine_data]`、`[jet_engine_condition]`、ACF 的 `[acf]`、Elementor 的 `[elementor-element]`；`[elementor-template]` 只收已發布、沒有密碼的範本，或綁定帳號能編輯的。適用文章、區塊、GreenShift、Elementor 元件設定、WooCommerce 與 YS CART 商品描述、選項、meta、`rest-request` 與第三方工具的輸入。舊內容本來就有的照收並警告（Elementor 元件裡沒有閉合的開頭照元素與數量比，變多就擋）；照字面顯示請寫十六進位 `&#x5B;`（十進位 `&#91;` 在短代碼輸出裡會被 WordPress 換回 `[`，兩層括號 `[[…]]` 也不算跳脫，Elementor 文字編輯器會再執行一次）；用 HTML 標籤、`%xx`、反斜線（`\x5b`、`\133`）把名稱拆開的也擋（看存檔過濾、解析後的樣子）；包在 `[elementor-tag …]`、`[elementor-template …]` 屬性裡的也擋；JetEngine 會跑短代碼的欄位，`[` 後面名稱夾了標籤、`%`、反斜線的也擋，巨集或 `%s` 的值補上 `[` 與名稱一部分拼得成的也擋（例 `%%title%%jet_engine …]%s`、`%title%ngine …]`）；沒有閉合的開頭（例：標題「新品 [jet_engine」、結尾「[jet_e」）也擋，純文字標題、meta、選項都一樣；已知限制：JetEngine 巨集換成的是站上既有資料，不是透過 MCP 寫入的資料不在檢查範圍；會跑兩次短代碼的地方，第一輪由其他短代碼或 oEmbed 產生的內容檢查不到；外掛可用 `ys_mcp_data_shortcodes` 再加。
- 短代碼檢查補上分兩段寫的拼接：結尾單獨一個 `[`、開頭就是名稱加屬性（例：標題「jet_engine component=option …]」）都擋，純文字標題、meta、選項一樣；Elementor 動態標籤的 `before`、`after`、`fallback` 照同一套檢查，`before` 以 `[` 或 `[` 加名稱開頭結尾、`after` 以名稱或名稱結尾幾個字加屬性開頭的拒收（`ys_mcp_data_shortcode`）。舊內容本來就有、沒有變動的照收並警告。
- JetEngine 會跑巨集的欄位：兩個巨集（或巨集與 `%s`）緊接或中間只有空白的拒收；Dynamic Field 欄位格式、Maps Listing 標記自訂輸出這類 sprintf 格式的 `%` 只收 `%s`、`%n$s`、`%%`（巨集要寫成 `%%title%%`，原文 `%title%` 會被 sprintf 當成轉換），`%c`、`%d`、`%'[11s` 這類轉換拒收（`datasource_denied`）。
- Listing Grid 的 Listing Injections（`injection_items`）納入資料來源規則：插入的範本跟 `lisitng_id` 同一套、依 meta 值的鍵跟自填 meta 鍵同一套、比對值跟會跑巨集與短代碼的文字同一套、靜態項目情境跟 `object_context` 同一套、分類法要公開。
- `ys_mcp_data_shortcodes` filter 加的名稱照實際字元比對（可以有 `.`、`:` 這類字元）。
- JetEngine 選項頁、CCT 的文字欄位（text、textarea 與所有字串型欄位，含 repeater 子欄位）也檢查會讀資料的短代碼（`ys_mcp_data_shortcode`），本來就有的照收並警告。
- 開頭就是短代碼名稱、before／after 接成短代碼的檢查，也看拿掉標籤、反斜線、實體之後的樣子。
- JetEngine 的 Gutenberg 區塊（`jet-engine/` 開頭）經文章、區塊工具寫入時一律不收新的，請改用 Elementor 或 JetEngine 工具；本來就有、屬性沒改的照收並警告。
- Rank Math 的 SEO 欄位與全站設定、文章與商品匯入的文字欄位（SKU、屬性、新分類名稱、圖片替代文字、`rank_math`）、退款原因、優惠券代碼、新使用者姓名、選單名稱、Blocksy 設定字串、YS CART 修改原因、UpdraftPlus 備份標籤、訂單改狀態附帶的備註，也檢查會讀資料的短代碼。存檔前會清理的網址（選單自訂網址、`navigation-link-add` 的網址、商品匯入的 `external_url`、canonical）看清理後要存的值；照原字串存、輸出時才 `esc_url` 的網址（區塊的 `url` 屬性、Elementor 連結、Blocksy 網址設定、區塊綁定讀的 meta）另外照 `esc_url` 輸出的樣子（刪掉 `"`、`<>`、`\`、`^`、反引號、`{}`、換行與控制字元，刪 `%0d`、`%0a`，`;//` 換成 `://`）與 `rawurldecode` 後的樣子（`core/navigation-link` 輸出前會解碼）再看一次。帳號密碼段或主機有 `[`、`]`、`%5B`、`%5D` 的網址一律擋（`esc_url` 只把路徑之後的方括號換成 `%5B`、`%5D`，帳號密碼段與主機原樣保留；IPv6 位址照收）。
- 短代碼檢查再補：`esc_url` 顯示用的 `&` → `&#038;`、`'` → `&#039;` 轉換後的網址也看（前段在網址後面又出現一次時方括號不會被編碼）；HTML 屬性的值解開實體（十六進位、HTML5 具名實體、JSON 的 `\u005b`）後再檢查，Interactivity API 的 `data-wp-context` 不收新的（原本就有的照收並警告）；JetEngine Dynamic Link 的 `added_to_store_url`、Maps Listing 的標記圖片網址解開實體後再檢查；核心 `[caption]` 這類會原樣回傳包住內容的短代碼拆開名稱的寫法也擋；`blocksy-restore` 的快照值也檢查（目前沒有、只在快照裡的拒收）。
- Elementor：`element-set-style` 在管理員允許寫死色碼時也照樣檢查短代碼與資料來源設定，寫死的顏色只收合法的 CSS 顏色（`#hex`、`rgb()`、`rgba()`、`hsl()`、`hsla()` 的數值寫法）；頁面上原本就有的短代碼綁元素與設定位置，搬到別的元素或設定都算新的（`ys_mcp_data_shortcode`）；`element-duplicate` 同一頁一字不改的複本照收並警告。
- 寫入點補查會讀資料的短代碼：優惠券代碼看 `set_code` 再解一次實體後實際存的值（`&amp;#x5B;` 兩次解開就是 `[`）；`revision-restore` 一起寫回的修訂版 meta（ACF、Elementor 存在修訂版的欄位）有、目前沒有的拒收；`block-pattern-insert` 主題或外掛提供的 pattern 不看不安全 HTML，但新的會讀資料的短代碼拒收；`post-duplicate` 複製的自訂欄位以原文為準，原文就有的照收並警告。
- 短代碼檢查改成有上限的固定點：每一種過濾後的樣子（kses、拿掉標籤、拿掉反斜線、實體換回括號）都再套一次每一種過濾，並重新找裡面已註冊的包裝短代碼拆開，直到不再出現新的樣子（最多 3 輪、40 種）；名稱中間同時插 kses 會刪的標籤與無屬性的 `[caption]`、或包裝短代碼自己的名稱也用標籤拆開的寫法都擋（`ys_mcp_data_shortcode`）。過濾後的樣子找到、原文就有的同一個短代碼不重複記，舊內容多了一種樣子也不會被當成新的。
- 存完讀回再檢查：Elementor 元素資料、文章的內容標題摘要（`post-create`、`post-update`、區塊工具）、JetEngine CCT 資料、Blocksy 自訂器發布，存完讀回實際存進資料庫的值再檢查一次會讀資料的短代碼（跟寫入前的值與送出的值比），存檔時被過濾（例如綁定帳號沒有 `unfiltered_html`）後才拼出來的就還原並回 `ys_mcp_data_shortcode`；新建的文章整篇刪掉，Elementor 存檔順手寫進文章內容的純文字也換回、這次存檔產生的修訂版本刪掉。
- 短代碼檢查的固定點：以前固定算的那幾種樣子（kses、拿掉標籤、`sanitize_textarea_field`、拿掉反斜線、`stripcslashes`、實體換回括號、它們的兩步與三步組合，以及拆包裝）一定先算，不佔固定點的額度（以前額度被前面的樣子用完時，三步組合的寫法會放行）。額度（40 種）或輪數（3 輪）用完、或算樣子時正則出錯，改用保守檢查：對原文把過濾會拿掉的東西（兩種切法的標籤、註解、`script`／`style`、`%xx`、反斜線、控制字元、十進位實體、其他已註冊的短代碼）反覆拿到不再變，有分歧的步驟兩種都算；兩邊用同一把尺數名稱（`[` 加名稱與開頭就是名稱，含 `elementor-template`），拿掉的片段裡的名稱照樣算（片段也先拿掉反斜線、控制字元、`%xx`、換實體再數一次），控制字元排在標籤之前（kses 的順序），包裝短代碼在標籤、註解裡時先拆與後拆兩種都算，數到的比已經展開的樣子多、64 趟拿不完或正則出錯就整段拒收（`ys_mcp_data_shortcode`，名稱顯示為「?」）。十六進位實體 `&#x5B;` 不當括號（照字面顯示的寫法照收）。拆包裝改成線性掃描（開頭一條正則、結尾位置事先列好），大內容有很多沒有結尾的開頭時不會每個開頭都掃到底；只有一邊多一個方括號時照 WordPress 把那個括號留在輸出裡（以前拆掉，`[[包裝]名稱…]` 拆完少了開頭的 `[`）。
- 存完讀回再檢查補齊：`revision-restore`、`media-update`（標題、說明、描述）、JetEngine CCT 對應的單篇文章、YS CART 的描述與短描述（`yscart-product-content-update`、`yscart-product-create`、`yscart-product-update`、`yscart-products-import`）、商品頁籤與全站頁籤（`yscart-product-tabs-update`、`yscart-global-tabs-update`）。Elementor 存檔寫進文章內容的純文字（Elementor 會刪 `class="…"`、`div`、`span` 標籤）也檢查。Blocksy 發布讀回跟草稿對不上時，也先檢查會讀資料的短代碼並還原。
- 存完讀回再檢查不過時的還原：修改的文章照寫入前的整列換回（標題、內容、摘要、狀態、網址代稱、日期、上層、排序、密碼、範本）。換回的條件是資料庫裡還是這次存的值，存完之後又被改過就不動，訊息寫明。換回後讀回核對，對不上的欄位列在訊息裡。新建的整篇刪掉，刪不掉就改成草稿並清空。只刪這次存檔產生的修訂版本：比寫入前最新的新、作者是綁定帳號、不是自動儲存、內容是這次存的；Elementor 另外要元素資料是這次存的。還原後主動清頁面快取：文章清那一篇，Blocksy 清整站，YS CART 清商品頁。`post-create` 要發佈、排程或設成私人的，先存草稿，檢查通過才改成要求的狀態。寫入後、檢查完之前請求中途結束時，文章、媒體與 Elementor 頁面在 shutdown 照快照還原，條件是資料庫裡還是這個請求寫進去的值（寫入時記下的標題、內容、摘要與元素資料），之後又被改過或沒有記到寫入就不動。換回 SQL 失敗與「存完之後又被改過」分開寫；換回狀態或日期後重排排程發佈。`revision-restore` 一起寫回的 meta 跟文章列一起檢查、一起條件換回。批次上架修改時描述與頁籤兩個都檢查、都換回；YS CART 回報結果不確定時也先讀回再檢查。存完讀回再檢查分「會執行短代碼」與「不會執行」兩組比，舊短代碼從標題、摘要搬到內容算新的。JetEngine CCT 改回原值前先讀，存完之後又被改過就不蓋。`post-create` 的分類、標籤、精選圖片在改成公開之前就設好。
- 短代碼檢查最後加一道實際執行偵測：靜態檢查之後，會跑短代碼的文字用 WordPress 的 `do_shortcode` 實際跑最多 3 輪（每輪之前另外套 `wp_kses_post`、`stripcslashes`、解 HTML 實體），被拒的短代碼在 `pre_do_shortcode_tag` 最前面攔下、不執行；攔到的比寫入前的值同樣跑出來的多就拒收（`ys_mcp_data_shortcode`），存完讀回再檢查時還原。寫入前檢查、存完讀回再檢查（不會執行短代碼的標題、摘要那一組除外）、Elementor 元素指紋都有。偵測期間目前帳號是訪客、`global $post` 是存的那一篇，直接輸出的收掉，結束一定還原；短代碼丟例外、`do_shortcode` 或正則出錯時那一段當有發現。一次檢查最多 5 秒（`ys_mcp_shortcode_check_seconds`）、一段文字最多 2 MB 送進偵測（`ys_mcp_shortcode_probe_bytes`），超過時寫入前拒收、存完讀回的還原；跟舊內容一字不差的照收。靜態檢查也補：拆包裝每一輪照當下的文字重找名稱，每一輪的結果各算一個樣子（以前三輪共用第一輪的名稱，第二次 `do_shortcode` 才接出的會被吞掉）；保守檢查數被拿掉的片段時也先拿掉註解記號與標籤再數（以前註解裡被 kses 接起來的名稱只在樣子那邊算到）；被拒名稱的開頭幾個字、單獨的 `[`、`&#`、反斜線跳脫，後面緊接其他已註冊的短代碼（包裝）的開頭或結尾的，直接擋。
- 存完讀回再檢查的還原補齊：媒體存檔（`wp_insert_attachment_data`）也記下這個請求寫進去的值，shutdown 照條件還原；文章列與 Elementor 元素資料的條件寫入用 `BINARY` 比對（定序不分大小寫時別人只改大小寫會被蓋掉）；`revision-restore` 換回 meta 改成逐鍵交易、逐列條件刪除，`NULL` 的值照 `NULL` 寫回（以前變成空字串）。
- JetEngine 相對網址：`added_to_store_url`、Maps Listing 的標記圖片也看補 `/` 再清理後的樣子（`/` 開頭的值會變成 `//` 協定相對網址，帳號密碼段的方括號不編碼）；地圖叢集圖片（`marker_cluster_images[].cluster_image`）一樣解開實體再檢查。HTML 屬性檢查的標籤上限從 5,000 提高到 50,000。
- `post-meta-update`、`rest-request` 不能直接寫 `_elementor_` 開頭的 meta（`ys_mcp_meta_builder_owned`），也不能寫 `_ys_mcp_` 開頭的 meta。
- JetEngine Calendar、Multi-day Calendar、Maps Listing 自己的設定納入資料來源規則；Query Builder 的 WooCommerce 商品查詢只收已發布、可見的商品；Listing Grid 的範本要已發布或綁定帳號能編輯；Elementor 官方 `update-page-settings` 寫 JetEngine listing 範本設定前照同一套規則檢查。
- YS CART 寫入停在半路（YS CART 回「商品已儲存，但…還不確定」、子項目沒存好、提交結果待確認，或送出後連線中斷）不再當成被拒絕：先讀回再檢查會讀資料的短代碼，再回 `ys_mcp_yscart_uncertain`，說明哪些已存、請先重讀不要直接重送；批次上架這種列標 `uncertain`。送出後用 SKU 或名稱找到的新商品不一定是這次建立的，再檢查不過時只清空描述與短描述、不整筆刪掉。存完讀回再檢查不過時，還原結果放在錯誤訊息最前面，沒有換回時寫明是哪個欄位。

**站主自己維護全站外觀**

- `blocksy-changeset-publish` 不再是「永遠要核准」，風險改成寫入：新授權預設自動，可以在授權表改成要核准。發布前照樣存整份主題設定與受影響小工具的快照，發布後逐鍵讀回，站上已被改過的鍵拒收；要復原用 `blocksy-restore`（仍然一律要核准）。
- 升級時，已經在用的連線裡 `blocksy-changeset-publish` 的授權由「要核准」改成「自動」（只改這一支，只在從 1.4.0 以前的版本升上來時跑一次）；稽核紀錄寫一筆系統紀錄。要核准的話可以在授權表改回。改回之後，降回 1.3.0 再升回 1.4.0 也不會再被改成自動（新裝 1.4.0 的站同樣）。
- `greenshift-class-upsert` 不再是「永遠要核准」，維持破壞性：新授權預設要核准，管理員可以改成自動；核准規則是「自己核准」的帳號可以核准自己的單。

**核准規則加「不用核准（直接執行）」**

- 「核准規則」每個角色多一個選項「不用核准（直接執行）」。帳號有多個角色時取最寬的一個（不用核准 > 自己核准 > 只有管理員）。預設規則不變。
- 規則是「不用核准」的帳號，AI 的呼叫不建核准單、直接執行，包含授權設成要核准的工具、破壞性工具與條件核准；稽核紀錄標「依核准規則不用核准」。
- 例外照樣建核准單：「永遠要核准」的工具與依輸入判成破壞性的呼叫（可能動到金額或清掉資料），只有網站管理員能核准；寫入原始 HTML 仍要核准，本人可以核准。
- 開了執行前備份（UpdraftPlus）時，要先備份的呼叫由系統代為核准，備份完成才執行。
- 工具判斷這一次要不要核准時出錯，一律開核准單、當成破壞性操作，只限網站管理員核准（任何核准規則都一樣）。
- 系統依「不用核准」代為核准的單，在核准規則改掉後失效、不會執行。
- 系統代為核准的單不能拿來執行依輸入升級成破壞性的呼叫，一律要網站管理員在核准佇列親自核准；系統代為核准失敗時，核准單恢復成一般的待核准單，管理員親自核准後照常可用；代核標記沒有寫進去的單，系統不會代為核准。
- 核准規則頁：角色選「不用核准」時提醒「帳號有多個角色時取最寬」。

**修正（1.0.0 起就有）**

- YS CART：用後台商品編輯表單送出的工具（改商品、改價、庫存、上下架、商品頁籤…）會把這次沒改的多行欄位（描述、短描述等）讀成純文字再送回，原本的 HTML 標籤被拿掉。現在照瀏覽器的規則讀原始內容。描述的讀回改跟資料庫比，只差寫法或 `<p>` 包裝不算不同。

**其他**

- 新增操作指引：自訂欄位、文章匯入、WooCommerce 匯入、JetEngine、Elementor 動態標籤。
- 解除安裝時把寫到一半的匯入商品移到垃圾桶、清掉背景工作與排程；有開清除資料時一併清掉匯入鍵與圖片來源的 meta。
- ACF repeater／flexible：每列沒送的子欄位保留原值；ACF 雙向關聯要能編輯對方物件，失敗時對方一起還原。
- YS CART 描述與商品頁籤：HTML 只差寫法（屬性順序、自閉合斜線、引號、實體寫法）時，不再警告「被安全過濾調整過」。

## 1.3.0（2026-12-08）

### Rank Math：補齊 SEO 功能

升級影響：沒有資料表變更，可以直接降回 1.2.5。

**文章、分類項目、作者頁**

- 分類項目的 SEO 與社群分享工具改成支援 Rank Math 會顯示 SEO 欄位的所有分類法，包含自訂文章類型的自訂分類法（之前只限文章分類、標籤這類預設清單）。
- 主要分類（`primary_terms`）可選的分類法改成跟 Rank Math 編輯畫面一樣；`used_by_rank_math` 照 Rank Math「主要分類法」設定判斷。部分文章類型可選的分類法變多，升級前拿到的 `hash` 會失效一次，重新讀即可。
- 分類項目可以改 `advanced_robots`（max-snippet、max-video-preview、max-image-preview），改了要核准。
- 新工具 `rankmath-author-seo-get`、`rankmath-author-seo-update`：作者彙整頁的 SEO 標題、描述、焦點關鍵字、robots、advanced_robots、canonical、麵包屑標題；改 robots、advanced_robots、canonical 要核准。Rank Math 作者彙整關著時只能讀。社群分享工具多了 `user_id`（作者頁）。
- `rankmath-post-seo-get` 多回唯讀的 SEO 分數（`seo_score`，沒算過是 null）。

**結構化資料**

- `rankmath-post-schema-update` 新增時可選的類型擴到 Rank Math 免費版的全部模板；缺必填欄位會警告。HowTo、FAQ 區塊在 Rank Math 裡是內容裡的區塊，請用區塊工具。
- 新工具 `rankmath-post-schema-delete`：刪一篇的某一筆結構化資料，一律核准。

**全站設定與模組**

- 新工具 `rankmath-settings-get`、`rankmath-settings-update`：分組讀寫 Rank Math 設定（首頁、各文章類型與分類法的模板、彙整頁、分隔符號、知識圖譜、在地商家、社群帳號與預設分享圖、麵包屑、連結、圖片 SEO、網站驗證碼、robots.txt、llms.txt、網站地圖、WooCommerce 等）。只收白名單內的鍵、逐鍵驗證；API 金鑰、帳號連線、.htaccess 相關設定不讀也不寫。寫入一律核准，核准單列出每個鍵的前後值。
- 新工具 `rankmath-modules-list`、`rankmath-module-toggle`：列出與開關 Rank Math 模組，開關一律核准、照 Rank Math 自己的流程（會建資料表）。權限管理、Analytics、Content AI、SEO 分析、資料庫工具這類會動權限或要外部帳號的模組只列出、不能由 MCP 開關。`module-toggle` 只在「全部」組合。

**轉址、404、即時索引**

- 新工具 `rankmath-redirects-list`、`-get`、`-create`、`-update`、`-delete`（Redirections 模組開著才有）：多個來源、比對方式（完全相符、包含、開頭、結尾、正規表示式）、301／302／307／410／451、啟用或停用；透過 Rank Math 自己的程式寫入。目標等於來源會拒絕；正規表示式來源、會比對到首頁（含首頁帶查詢字串）、包含／開頭／結尾比對的字不到 4 個（範圍很廣）、轉到首頁或外部網站的要核准；刪除一律核准。正規表示式會先檢查語法與會不會拖慢網站。
- 新工具 `rankmath-404-list`、`rankmath-404-delete`（404 Monitor 模組開著才有）：清空全部要核准。建立轉址可以帶 `from_404_id`，直接把某筆 404 轉走。
- 新工具 `rankmath-indexnow-submit`（Instant Indexing 模組開著才有）：送本站網址給 IndexNow，最多 100 筆，一律核准；輸出不含 IndexNow 金鑰。

**其他**

- 新增操作指引「Rank Math 全站設定」與「Rank Math 轉址與 404」。
- 清 Rank Math 暫存時，PHP 8.1 以上不再呼叫已棄用的 `setAccessible`。
- 欄位名稱、設定鍵與資料表照 Rank Math 1.0.283 原始碼核對。Rank Math Pro 專屬的欄位（新聞與影片網站地圖、多地點在地商家、Pro 的結構化資料類型）這版還沒有。
## 1.2.5（2026-12-08）

### Rank Math：社群分享、麵包屑標題、主要分類

- 新工具 `rankmath-social-get`、`rankmath-social-update`：讀寫文章或分類項目的 Facebook 標題、描述、圖片，X（Twitter）是否沿用 Facebook、X 自己的標題、描述、圖片，文章另有 X 卡片類型（summary、summary_large_image）。圖片給媒體庫 ID（網址與 ID 一起寫，跟 Rank Math 編輯畫面存的一樣）；沒設的欄位標出前台改用什麼。改要 Rank Math「On-Page Social Settings」權限，不用核准。
- `rankmath-post-seo-get`／`rankmath-post-seo-update` 多三個欄位：麵包屑標題（`breadcrumb_title`）、基石內容（`pillar_content`）、主要分類（`primary_terms`，每個階層式分類法一個，例如文章分類、商品分類；只能選這篇已經掛的項目，0＝清除）。
- `rankmath-term-seo-get`／`rankmath-term-seo-update` 多麵包屑標題（`breadcrumb_title`）。
- 因為讀取多了欄位，升級前拿到的 `hash` 會失效，重新讀一次即可。
- 欄位名稱與格式照 Rank Math 1.0.283 原始碼核對。
## 1.2.4（2026-12-08）

### 內附的外掛中心用戶端（YS Plugin Hub client）

- 從 2.0.7 升到 2.0.10：後台頂層選單統一叫「YS 工具箱」，同一個站上混裝不同版本的用戶端時也會收斂成同一個名稱；外掛中心頁尾與署名的跳脫修正。
- YS MCP 本身的功能、工具與核准規則不變。


## 1.2.3（2026-12-07）

### 核准單展開區塊的版面

- 「查看內容」展開的區塊改成一個淺底色的框，跟列表區隔。
- 裡面一律一般文字與字級：拿掉帶色、左邊有粗線的說明框（「注意」、預覽失敗、內容不完整、內容有遮蔽），改成一般文字；預覽表格拿掉紅底、黃底與紅字的列；摘要不再用粗黑字。列表那列的「要注意」「內容不完整」「內容有遮蔽」標示與頁首提示照舊。
- 小標題（注意、完整參數）與預覽表格的欄名改成跟列表表頭同一種灰色小字。
- 摘要、預覽表格、完整參數左邊對齊、同寬，填滿整個框；拿掉 1.2.2 多加的「#單號 的內容」標題（跟列表那列重複）。


## 1.2.2（2026-12-07）

### 全站連線（MCP 系統設定）

- 「全站的代理」加篩選與分頁：狀態按鈕（全部、啟用中、已到期、停用、已撤銷，各帶數量）、搜尋（名稱、說明、帳號）、綁定帳號；每頁 30 筆。原本一次列出全部代理。
- 加批次操作：每列可勾選（表頭勾這一頁全部），對勾選的代理批次停用、啟用、撤銷或刪除；另有「刪除全部已撤銷」一次清掉全站已撤銷的代理。每個代理照單一操作的規則逐一處理（權限比你高的帳號的代理不動、啟用中的不能直接刪除、已撤銷的不能再啟用），各自寫稽核紀錄；沒處理的列出名稱與原因。一次最多 200 個。
- 工具數只替這一頁的代理算、OAuth 連線數一次查完（原本每個代理各查兩次）。

### 核准單

- 「查看內容」展開後，預覽表格與完整參數改放在該列下面、橫跨整張表的一列。原本塞在內容欄裡，內容長時把表格撐寬，狀態與動作欄被擠出外框。系統設定的核准佇列、MCP 主控台的核准單、個人的「我的核准單」都適用。

## 1.2.1（2026-12-06）

### Blocksy 自訂器草稿

- 修正：Blocksy 2.1.61 起，`blocksy-changeset-draft` 對所有能改的設定（例如 `maxSiteWidth`、`colorPalette`、`rootTypography`）都回 `ys_mcp_blocksy_not_allowed`「這個站的 Blocksy 沒有註冊這個主題設定」，草稿建不起來（`blocksy-settings-get` 照常，但沒存過的設定不附 Blocksy 的預設值）。原因：Blocksy 2.1.61 把 `blocksy_sanitize_builder_value` 從 `inc/customizer/validator.php` 移到每次都載入的 `inc/helpers.php`，YS MCP 看到這個函式存在就以為 Blocksy 的自訂器程式已經載過，沒有載入 `inc/customizer/init.php`，Blocksy 的設定都沒有註冊。
- 判斷「Blocksy 的自訂器程式載過沒有」改看判斷用的函式定義在哪個檔（`blocksy_sanitize_builder_value` 在 `inc/customizer/validator.php`、`blocksy_get_frontend_selector_for_prefix` 在 `inc/customizer/sync.php`），不只看函式存不存在；函式定義在別的檔不算載過。`widgets-changeset-draft`、`blocksy-changeset-publish`、`blocksy-restore` 用同一個自訂器環境，一併適用。

## 1.2.0（2026-12-06）

### Elementor 官方能力（Elementor 4.4 起打開它的 MCP 時註冊）

- 授權頁新增「Elementor 官方能力」分組（`ys-official:elementor`），跟本外掛的「YS MCP：Elementor」工具包分開。
- 永遠要核准、只有網站管理員能在核准佇列核准：`publish-document`、`manage-revisions`、`manage-classes`、`manage-global-variable`、`manage-default-styles`、`manage-component`、`manage-experiments`、`clear-cache`、`upload-media`、`request-media-upload`、`enable-agent-ready`、`create-preview-link`、`get-system-info`、`reorder-classes`（改全域類別的優先順序）、`manage-site-parts`、`manage-form-submissions`（都在 `elementor/` 底下）。
- `manage-site-parts`、`manage-form-submissions` 在 Elementor 4.4.2 標 `readonly: true`，說明卻寫會刪除全站區塊、把表單資料移到垃圾桶或覆寫欄位值；照說明當破壞性（只升不降），工具說明寫出原因。
- 依輸入升級成破壞性、一定要核准（授權設自動也一樣）：`manage-elements` 的 operations 有 `delete`、`build-composition` 用 `mode: replace_children`，以及帶文章 ID 的非唯讀官方工具（`post_id`、`source_post_id`、`operations[].post_id`、`revision_id`、`component_id`／`component_ids`；例 `update-page-settings`）指到全站區塊（`elementor_library` 的頁首頁尾與範本、元件、浮動按鈕、全域類別、預設樣式；修訂版先對回原文）。工具說明寫出條件，核准單記破壞性。
- 依輸入升級成破壞性的單只有網站管理員能在核准佇列（或有主機權限的人用 WP-CLI）核准：「我的核准單」、MCP 主控台與核准列表的核准一律擋下並指向核准佇列。核准單預覽最前面的警示寫出原因（例「operations 第 2 項是 delete」「post_id 的目標 #12 是全站區塊」），AI 收到的訊息也寫原因。開單時不算、重送時才算破壞性的單，不是網站管理員核准的拒絕（`approval_invalid`）並開新單。
- 非唯讀官方工具的整數 ID 參數只收正整數或純數字字串：`"12.0"`、`12.0`、`" 12"`、`"+12"`、`"1.2e1"`、`0`、負數回 `invalid_input`，不開核准單、不執行（WordPress 的 schema 驗證會放行這些值，Elementor 再轉成別的數字）。
- 帶 `post_id`、`source_post_id` 或 `operations[].post_id` 的寫入先查 `edit_post`，沒有或文章不存在就拒絕，不開核准單。
- `publish-document`：綁定帳號的自動儲存比正式版舊時拒絕（`elementor_stale_autosave`），開單前與核准後重送都檢查，訊息請使用者到 Elementor 編輯器處理。
- 結果頂層 `status: error` 回錯誤（`tool_reported_error`；結果是物件也看），稽核記失敗；`partial_error` 算成功並在稽核註明。只套用 `elementor/`，filter `ys_mcp_status_error_namespaces` 可以加其他命名空間。
- `elementor/` 底下沒寫 annotations、`meta.mcp.type` 是 `resource` 的 ability 算讀取（Elementor 的 7 支資源），不再當破壞性。其他命名空間照舊當破壞性（資源宣告是提供者自己寫的，只認核對過的 Elementor）。

### 依輸入升級風險

- ability 的 meta 可以宣告 `ys_risk_when`（callable，回 `read`／`write`／`destructive`），只升不降，唯讀守門裡執行，丟例外當破壞性；判成破壞性的單只有網站管理員能核准。內建規則也適用的官方 ability 兩邊都跑、取較嚴的。

### YS 的 Elementor 工具

- 頁面有比正式版新的待發布內容（自動儲存修訂版）時，寫入工具拒絕（`elementor_pending_draft`），訊息請 AI 先用 `elementor/publish-document` 發布或請使用者在編輯器捨棄；待發布內容是別人留下的時候，改成請使用者聯絡那個人到編輯器發布或捨棄。

### 封鎖其他 MCP 端點

- 受控 REST 通道：路徑有任何一段等於 `mcp` 或以 `mcp-` 開頭的路由，全部方法都封鎖（其他 MCP 端點、MCP 代理會繞過逐工具的授權與核准）。授權頁不能勾，已存的授權呼叫時拒絕。
- `wp ys-mcp grant set` 遇到封鎖的 ability（`mcp-adapter/`、`meta.mcp.public=false`、filter 加的）不存，並印出原因。

### 單一入口模式（設定，預設關）

- 打開後擋掉其他 MCP 伺服器的端點（路徑段 `mcp`，YS MCP 自己除外）、`mcp-proxy`、`mcp-media-upload` 與 `/wp-abilities/v1/abilities/…/run`，回 403 `ys_mcp_single_entry`。Elementor 的 MCP 設定端點不擋，也不用關 Elementor 的 MCP 開關。
- 路徑段的封鎖（這裡與受控 REST 通道）是盡力判斷：路徑有 `mcp` 段的一般路由也會被擋，沒有 `mcp` 段的 MCP 伺服器擋不到；README 寫明。
- 設定頁警告：Elementor 編輯器裡的 Angie 與瀏覽器 AI 助理可能不能用。

### 授權頁

- 工具說明只顯示前三行（最多 200 字），長的可以展開看全文（沿用既有的 `ys-mcp-preview` 樣式；全文放在最高 320px 的捲動框，近三萬字的說明展開後也不會把整列撐長）。tools/list 給 AI 的說明不截。

### 指引與文件

- `elementor` 指引：V4 頁面用官方工具、V3 頁面用 YS 工具，同一頁不要混用；官方工具改已發布的頁面後要 `publish-document`（要核准）；用 `read-resource` 讀 7 份資源；預覽連結不用登入、5 分鐘失效。
- `site-overview` 指引加 Elementor 兩組工具的說明。README 同步。
- `elementor` 指引：ID 參數用正整數、`elementor_stale_autosave`、別人留下的待發布內容、只有網站管理員能核准的單怎麼處理；要核准的表補上 `reorder-classes`、`manage-site-parts`、`manage-form-submissions` 與指到全站區塊的寫入工具。

## 1.1.0（2026-12-04）

### Blocksy 主題設定：用自訂器草稿修改（blocksy 工具包）

- 新工具都要 `edit_theme_options`，授權分組「Blocksy／頁首頁尾、調色盤與草稿發布（改全站外觀）」，只在「全部」組合（唯讀的另在「唯讀」組合）。
- `blocksy-changeset-draft`（寫入）：建立或更新 WordPress 自訂器草稿（customize_changeset），不直接寫 `theme_mods`。`settings` 是「設定 ID → 新的完整值」，一次最多 20 個。
  - 只收白名單內的設定。
  - 每個值先過白名單規則，再跑 Blocksy 註冊的 validate／sanitize。
  - 任何一個不合法就整批拒收，錯誤訊息寫明鍵與路徑。
  - 一定要帶 `based_on_revision`，設定讀了之後被改過就拒收（`ys_mcp_revision_stale`）。
  - 回傳預覽網址（自訂器、前台）與逐鍵差異。
  - 更新草稿是條件式寫入（內容的 sha256 還是讀到的 `changeset_revision` 才寫），檢查之後、寫入之前被改過也回 `ys_mcp_revision_stale`，不蓋掉別人的內容。
- `blocksy-changeset-get`（讀取）：列出未發布的草稿、可以還原的快照、目前的 revision、Blocksy Pro 偵測結果；或看單一份草稿（含站上已被改過的鍵）。
  - 草稿附 `status`、建立者與最後更新者（`created_by`、`updated_by`：代理與帳號）、`created_at`、`age_days`、`expires_at`。
  - 回傳的時間（`updated_at`、`created_at`、`expires_at`、快照的 `created_at`、`restored_at`）都是站台時間。
  - 快照附 `changed`（那次改到的鍵）、`changed_since`（之後被改過的鍵）、`after_recorded`。
- `blocksy-changeset-discard`（寫入）：把草稿移到垃圾桶。
- `blocksy-changeset-publish`（破壞性，永遠要核准）：發布主題設定或小工具草稿。
  - 發布前先鎖住草稿（`draft` → `pending`，條件是內容還是核准的那份），鎖不到回 `ys_mcp_revision_stale`。
  - 鎖住之後把整份 `theme_mods_<主題>` 與受影響的小工具選項存進寫前備份表。
  - 核心開始存設定前記下實際要發布的內容；跟核准的不同就自動換回快照，回 `ys_mcp_publish_mismatch`。
  - 發布中途拋出例外回 `ys_mcp_publish_failed`；站上沒變時草稿放回 `draft`。這兩個錯誤與讀回不符（`ys_mcp_publish_readback`）的 `details` 都有 `{"kind":"backup","backup_id":N}`，訊息寫了快照編號。
  - 發布後在快照補記每個鍵發布後的雜湊與這次改到的鍵（同一列，資料表不升級）。
  - 發布後逐鍵讀回比對，再清快取。
  - 清快取時先清掉 Blocksy 在同一個請求裡快取的 `theme_mods`，再讓 Blocksy 重產動態樣式檔（`uploads/blocksy/css/global.css`），調色盤等樣式發布後就生效。
  - 草稿建立之後站上被改過的鍵會拒收。
  - 核准單列出草稿的建立者、建立時間與到期時間；小工具的新舊內容附完整長度與 sha256。
- `blocksy-restore`（破壞性，永遠要核准）：從快照還原，還原前再存一份目前的快照，還原後讀回比對，並照新的值重產動態樣式檔。
  - 預設只換回那次發布改到的鍵，之後被別人改的其他鍵保留；核准單用紅色列標出發布之後被改過的鍵。
  - `full: true` 才把選項整份換回去。快照沒有記下發布後的狀態時不帶 `full` 回 `ys_mcp_restore_needs_full`。
  - 回傳 `mode`、`restored_keys`、`kept_changes`、`overwritten_changes`。
- 自訂器：
  - 最新的未發布草稿是 YS MCP 的時，「外觀 → 自訂」開一份新的草稿，不自動接上它（`customize_changeset_branching`）；別人的草稿照 WordPress 原本的行為。
  - Blocksy 啟用時，自訂器對 YS MCP 的草稿一律拒收發布、排程、存草稿與自動存檔（`ys_mcp_pending_draft`）；從 `preview_url` 打開時顯示「這是 YS MCP 待核准草稿，請用 MCP 核准發布」，「發布」按鈕停用。
  - YS MCP 用的自訂器 manager 帶自己的新 UUID；請求網址帶了 `customize_changeset_uuid`（全域自訂器綁著別的草稿）時不借用它，回 `ys_mcp_customizer_unavailable`；發布中途出錯後也把 manager 的草稿綁定改回來。
- 每日清理丟棄從建立起放超過 7 天的 YS MCP 草稿（`draft` 或發布中斷的 `pending`，只動有本外掛標記的）。
- 草稿回傳的提示：確認外觀請用 `preview_url`（後台自訂器）；`front_preview_url`（前台、不用登入）上 Blocksy 有些元件少了樣式。
- `blocksy-post-options-update`（寫入）：改單篇的 Blocksy 版面設定（`blocksy_post_meta_options`），只收 14 個白名單鍵與它們的可用值，要帶 `based_on_revision`，回傳改之前的值。
- 白名單：
  - `header_placements`、`footer_placements`：只開放白名單元件（logo、各選單、按鈕、搜尋、購物車、會員、社群、文字、版權、語言切換、offcanvas、trigger、小工具區）的設定與擺放，以及黏住頁首、透明頁首、頁首背景。
  - `colorPalette`、`rootTypography` 與 `h1Typography`～`h6Typography`、`maxSiteWidth`、`narrowContainerWidth`、`wideOffset`。
  - 各頁型的 `_structure`、`_content_style`、`_content_area_spacing`、`_has_sidebar`、`_sidebar_position`。
  - 不能改建構器的結構（版本、列、格子）；第三方元件與列不開放；顯示條件、彈出視窗、內容區塊不開放。
- 值的規則：
  - 文字或 HTML 元件內容跑不安全 HTML 規則。
  - 選單只能綁選單位置或站上存在的選單。
  - 顏色只收色碼、`rgb()`／`hsl()`、CSS 變數與 `transparent`。
  - 網址跑危險網址檢查。
  - 圖片要是站上存在的附件。
- `blocksy-settings-get`、`blocksy-post-options-get` 回 `revision`。`blocksy-settings-get` 用 `keys` 讀能改的設定時回完整原值（上限 256 KB），沒存過的附 Blocksy 預設值。
- Blocksy Pro：只偵測（Blocksy Companion 的方案），沒有 Pro 專屬工具。有 Pro 時 `blocksy` 指引附支援範圍。
- `guides/blocksy.md` 改寫：先讀、看懂結構、小步修改、給人預覽、核准發布、還原，附頁首、頁尾、調色盤、小工具範例。

### 小工具（core 工具包）

- `widgets-list`（讀取）：每個小工具區（含停用區）的小工具；區塊小工具附完整區塊內容，回 `revision`。
- `widgets-changeset-draft`（寫入）：用自訂器草稿新增、修改、移動、刪除（移到停用區）小工具，不直接寫 `widget_*`、`sidebars_widgets`。
  - 要帶 `based_on_revision`。
  - 區塊內容跑跟 `block-update` 一樣的檢查（不安全 HTML、屬性型別、模組區塊沒宣告的屬性、模組保留前綴的 className）。
  - 另外只收區塊標記、區塊外不能有文字；新增或改動的區塊不能用沒註冊的區塊、沒宣告的屬性（核心區塊也一樣）、行內樣式（`ys_mcp_widget_block_rules`）。
  - 舊式小工具只能移動或刪除。
- 發布、查看、丟棄、還原用 blocksy 工具包的工具；沒有 Blocksy 的站沒有發布工具，要人在自訂器按發布。
- 授權分組「核心／小工具（改全站外觀）」，只在「全部」組合（`widgets-list` 另在「唯讀」組合）。

### 變更

- 送出核准單時回給 AI 的訊息照實際能核准的人寫：本人可以核准時指向「連線 AI 助理 → 我的核准單」；「永遠要核准」的工具或核准規則是「只有管理員能核准」時，只指向「YS 工具箱 → MCP 系統設定 → 核准佇列」。之前一律先寫「我的核准單」，永遠要核准的工具在那裡按核准會被拒（`ys_mcp_self_approve_denied`）。開頭改成「這個操作需要核准」。
- `rest-request`：`/wp/v2/widgets`、`/wp/v2/sidebars` 只准 GET，寫入回 `ys_mcp_rest_blocked`，訊息指向小工具工具。原本這兩條路由的寫入只檢查不安全 HTML：模組保留前綴的 className、區塊沒宣告的屬性、屬性型別錯、不存在的區塊、行內 style 都會照收。
- `terms-list`：也收 `show_in_rest` 或 `public` 的分類法，掛在不公開類型上的自訂分類法讀得到；掛的類型全都不公開時要明確設 `show_in_rest=true` 才收（`public` 的預設值不算）。結構性分類法（`nav_menu`、`wp_theme`、`wp_template_part_area`、`link_category`）與只掛在交易類型上的分類法不收。`ys_mcp_core_taxonomies` 拿掉的分類法讀取也不加回來；新的 `ys_mcp_readable_taxonomies` 最後套用，可以再收窄。`term-create`、`term-update`、`term-delete`、`terms-assign` 與 Rank Math 的分類工具照舊只收原本的分類法。
- `guides/core.md`、`guides/rest.md` 補小工具與 REST 限制。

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
- YS CACHE：單頁用 `YSCache::purgePage()`，整站用 `YSCache::purge( 'cdn' )`（本機 HTML＋CDN）。之前不管改什麼都是 `purge( 'local' )`：清整個本機 HTML 快取、不清 CDN。沒有 `purgePage()` 的舊版：單頁照舊退回 `purge( 'local' )`；整站先 `purge( 'local' )` 再 `purge( 'cdn' )`（舊版的 `cdn` 只清 CDN，不清本機 HTML）。單頁清除時 YS CACHE 回報某一層只能整站清除（例如 YS CLOUD），自動清改清整站。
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
