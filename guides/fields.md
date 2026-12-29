# YS MCP：自訂欄位（欄位層）

文章、頁面、自訂類型、商品與變體、分類項目、使用者、ACF PRO 選項頁上的自訂欄位，用同一組工具讀寫：
`fields-schema`（有哪些欄位）、`fields-get`（讀值與 hash）、`fields-update`（改）。工具名稱一律是 `ys-mcp__<工具>`。

欄位的來源（`provider`）：

| 來源 | 什麼欄位 | 備註 |
|------|----------|------|
| `meta` | 用 `register_meta` 註冊、`show_in_rest` 開著的 meta | 照註冊的 schema 驗證；逐鍵權限照 WordPress（`auth_callback`）。 |
| `module:<代稱>` | 自建模組在 `ys_mcp_register` 宣告的 `fields` | 模組可以宣告「輸入欄位」與計算（compute），見下面「模組的計算」。 |
| `acf` | ACF 欄位群組裡、位置規則對得上這個物件的欄位 | 依欄位 key 寫入；格式見下面「值的格式」。 |
| 其他 | 其他工具包加的（例 JetEngine） | 看各工具包的指引。 |
| `site` | 別的外掛自己寫、沒有註冊的 meta，網站管理員在後台「MCP 系統設定 → 自訂欄位」開放的（1.6.0） | 只讀或可讀可改、`label`、型別由管理員設，見下面「管理員開放的欄位」。 |

同一個 meta 鍵被幾個來源認領時只列一個：模組宣告 > ACF（與其他外掛）> 已註冊 meta > 管理員開放的。名稱相同但存在不同地方時，先列的用原名，後面的加前綴（`acf:`、`jet:`、`<模組代稱>:`、`site:`）；**寫入請照 `fields-schema` 回的 `name`**，前綴也要帶。

## 物件

| `object_type` | `subtype` | `object_id` |
|---------------|-----------|-------------|
| `post` | 文章類型（`post`、`page`、`product`、`product_variation`、開放的自訂類型）；有 `object_id` 可省略 | 文章 ID |
| `term` | 分類法（例 `category`、`product_cat`）；有 `object_id` 可省略 | 分類項目 ID |
| `user` | 留空 | 使用者 ID |
| `option` | ACF PRO 選項頁的 post_id（通常是 `options`） | 不用 |

- 交易資料（訂單、退款、優惠券、訂閱、YS CART 的類型）不開放。垃圾桶裡的文章先用 `post-restore` 還原。
- 選項頁：先用 `fields-schema`（`object_type=option`、不帶 `subtype`）看有哪些（要 ACF PRO；綁定帳號要有那頁的權限）。

## 流程

1. `fields-schema`：看這個物件有哪些欄位、`type`、`options`、`schema`、`writable`（不能寫的附 `readonly_reason`）、`pii`、`secret`。
   **ACF 依位置規則判斷，一定要給 `object_id`**（例：只套某個分類的文章的欄位群組，不給 ID 看不到）。
2. `fields-get`：讀目前的值，拿 `hash`。`names` 可以只讀幾個（`hash` 一樣是整個物件的）。
3. `fields-update`：`values` 給 `{ 名稱: 新值 }`，**只送要改的**；`expected_hash` 帶第 2 步的 `hash`。
   - 讀取之後有人改過 → `content_changed`（`ys_mcp_fields_content_changed`），什麼都沒寫：重新 `fields-get`，確認現在的值再改。
   - 先全部驗證，有一個不過就整批不寫，錯誤逐欄列在 `data.errors`（`name`、`code`、`message`），照訊息改了重送。
     ACF 欄位另外跑 ACF 自己的驗證（跟後台存檔一樣：必填、欄位設定、網站加的驗證規則），不過的 `code` 是 `ys_mcp_fields_invalid`，訊息照 ACF 或網站寫的。
   - 寫到一半失敗（其他外掛擋下、資料庫錯誤）會把已寫的還原，回 `ys_mcp_fields_write_failed`。
   - 成功時回 `before`、`after`（寫完讀回的值）、新的 `hash`；讀回跟送出的不同（外掛改寫）會附 `warnings`。

## 核准與風險

- **已上線的物件一律要核准**：已發佈、私密、排程的文章（變體看上層商品）、已存在的分類項目與使用者、選項頁。誰能核准照網站的核准規則（角色設成本人核准的可以自己核准，其他由網站管理員核准）。草稿、待審的文章授權是自動就直接寫。
- **清空欄位是破壞性操作**：把有值的欄位改成 `null`、`""` 或 `[]`；清單類（repeater、flexible、相簿、多選、checkbox、多篇文章／分類／使用者、陣列型的 meta）項目變少；`group` 或 repeater／flexible 的列裡送了的子欄位（含巢狀）從有值變成空、子清單變少、flexible 同一位置換了版型而原本那列有值；整個換掉的物件值（ACF 連結、物件型 meta、模組的 json）原本有值的鍵沒送（遮蔽中的個資子欄位也算有值）。風險升成破壞性：不管授權怎麼設都要核准，而且只有網站管理員能核准（草稿也一樣）。
- 核准單的預覽列出每個欄位「前 → 後」，清空的列紅色，會改商品價格的另外列出；個資與秘密欄位的前後值在核准單上也遮蔽。
- 讀取之後商品的價格、特價日期、重量、尺寸被改過，`hash` 也會不同（回 `content_changed`）。
- 開了核准單就照核准流程：等核准後，帶 `_ys_approval_id` 用同樣的參數重送。

## 值的格式

| `type` | 給什麼 | 備註 |
|--------|--------|------|
| `text`、`textarea`、`wysiwyg`、`email`、`url`、`color` | 字串 | `wysiwyg` 照「不安全 HTML」規則檢查（見指引 `core`）。`url` 要是 `http(s)://`、`/` 開頭、`mailto:` 或 `tel:`（ACF 的網址欄位照 ACF 規則，要有 `://`）；`color` 是 `#RRGGBB` 或 `rgba(…)`。 |
| `number` | 數字 | 看 `schema` 的 `minimum`、`maximum`。 |
| `boolean` | `true`／`false` | |
| `select`、`radio` | 一個選項值（`options` 的鍵，不是標籤） | |
| `multiselect`、`checkbox` | 選項值的陣列 | 整組換掉。 |
| `date` | `YYYY-MM-DD` | ACF 存的 `Ymd` 由工具轉換。 |
| `datetime` | `YYYY-MM-DD HH:MM:SS`（網站時區） | 秒可省略。 |
| `time` | `HH:MM:SS` | 秒可省略。 |
| `image`、`file` | 媒體庫附件 ID | `image` 要是圖片；先用媒體工具上傳。要是你讀得到的附件（附在別人私密文章上的不行）。 |
| `gallery` | 圖片附件 ID 的陣列 | 整組換掉。 |
| `post`、`posts` | 文章 ID／ID 陣列 | 要符合欄位限定的文章類型；不能連交易資料；要是你讀得到的（別人的私密或草稿不行）。 |
| `term`、`terms` | 分類項目 ID／ID 陣列 | 要是欄位指定的分類法。描述寫「也會改文章的分類」的（ACF 的 save_terms），寫入時文章的分類也換成這個值；寫入失敗會連分類一起還原。 |
| `user`、`users` | 使用者 ID／ID 陣列 | 要符合欄位限定的角色。 |
| `group` | `{ 子欄位名稱: 值 }` | **只寫有送的子欄位**，其他不動。 |
| `repeater` | 列的陣列，每列 `{ 子欄位名稱: 值 }` | **列照位置對應**：送比原本少的列，多的列會被刪掉；每列**沒送的子欄位保留同一位置原本的值**（新增的列沒送就是空的），要清空就送 `null`；必填的子欄位每列都要送。刪中間的列或調換順序時，每列請送完整的子欄位（不然會留著同一位置舊列的值）。要加一列請先 `fields-get` 拿全部的列再加。 |
| `flexible` | 列的陣列，每列帶 `acf_fc_layout`（版型名稱，見 `options`） | 跟 `repeater` 一樣照位置對應；同一位置版型沒變時沒送的子欄位保留原值，**換了版型的列，原本那列的值會清掉**。 |
| `json` | 照 `schema`（例 ACF 的連結 `{ url, title?, target? }`、地圖 `{ lat, lng, address?, zoom? }`） | 還不支援寫入的類型也標 `json`、`writable: false`，看 `readonly_reason`。 |

- `null`＝清空（刪掉這個欄位的值）；必填欄位（`required: true`）不能清空。
- **秘密欄位一律遮蔽**（例 ACF 密碼欄位、名稱像金鑰或 token 的），值是 `[ys-mcp-masked: N chars]`。**個資欄位**（電話、地址、Email、病史、飲食禁忌、用藥狀況…，`pii: true`；商品的過敏原標示、飲食建議、用藥提醒不算）沒有 `include_pii` 時也遮蔽；`include_pii` 要 manage_options。遮蔽字串不能寫回（`ys_mcp_masked_value`），要改就給真正的新值，不改就不要送。
- 使用者的模組欄位（例會員等級）要綁定帳號能編輯其他使用者（`edit_users`）才能改；本人改自己的只限模組開放的欄位，其他的 `writable: false`，看 `readonly_reason`。
- **ACF 雙向關聯**（描述寫「ACF 雙向關聯」的文章、分類、使用者欄位）：寫入時 ACF 也會改對方物件的反向欄位，所以**這次加入和移除的每個對方，你都要能編輯**（文章要能編輯那篇、使用者要能編輯那個人、分類項目要能指派也能編輯），不然回 `ys_mcp_fields_invalid`。對方的反向欄位跟著一起還原。group、repeater、flexible 裡面有雙向關聯的，整個欄位只能讀（請在後台編輯）。
- ACF 的 clone、icon picker、message 這類欄位只能讀或不列。WordPress、WooCommerce、Rank Math、Elementor、YS MCP 自己的內部 meta（`_wp_*`、`_price`、`_sku`、`rank_math_*`、`_elementor_*`…）不能用欄位工具改：價格用 woocommerce 工具，SEO 用 rankmath 工具。

## 管理員開放的欄位

來源是 `site` 的欄位，`name` 就是 meta 鍵，`label` 是管理員取的名稱。

- 值照上面「值的格式」給，存回去時換成網站原本的存法：是／否照 `yes`／`no`、`1`／`0` 這類原本的寫法，日期照原本的格式（例 `20261231`）。
- `writable: false` 時看 `readonly_reason`：管理員只開放讀取，或現有的值是陣列、整包資料、同一個欄位有好幾筆。存程式碼（CSS、JavaScript、PHP）的欄位只會開放讀取。
- 整個網站的這個欄位都是文字、只有你要改的那一件存的是陣列時，那一件也只能讀。
- 不能寫成陣列、JSON、序列化資料或金鑰，會回 `ys_mcp_fields_invalid`。
- 使用者的欄位要綁定帳號能編輯其他使用者（`edit_users`）才能讀和改，本人看自己的也一樣；沒有這個權限時 `fields-schema` 不會列出來。
- `_` 開頭的欄位，寫它的外掛有規定誰能改時照它的規定，權限不夠會列成 `writable: false`。
- 陣列和 JSON 裡的電話、Email 沒有鍵名也會遮蔽，要看原值帶 `include_pii`。
- 找不到要用的欄位時，請網站管理員到「MCP 系統設定 → 自訂欄位」開放；你不能自己開。密碼、金鑰、登入驗證與付款資料、商品變體的 `attribute_*`，以及 WordPress、WooCommerce、Rank Math、Elementor 內部用的欄位不能開放。

## 模組的計算

模組宣告的欄位群組可以有：

- **輸入欄位**（`storage.kind` 是 `input`）：只給計算用、不存，`fields-get` 沒有值。例：給美金原價，模組算出台幣售價。
- **計算欄位**（`writable: false`、`readonly_reason` 寫「由模組的計算產生」）：不能直接寫，改同組的其他欄位或輸入，模組會重算。
- **compute**：同一組只要送了任何一個欄位或輸入就重算整組（描述會註明「送這組任何欄位都會重算」）。算出的值會蓋過你送的同名值；模組拒絕時回 `ys_mcp_fields_compute`，訊息是模組寫的原因。WooCommerce 批次匯入時，這一列自己給的價格跟算出的不一樣要照哪一邊，由 `on_price_conflict` 決定（見 `woocommerce-import`）。
- **props**：模組可以順便改 WooCommerce 商品的 `regular_price`、`sale_price`、`date_on_sale_from`、`date_on_sale_to`、`weight`、`length`、`width`、`height`。預覽會列「商品 regular_price 前 → 後」；欄位寫完才改商品，商品存不進去時欄位也還原（`ys_mcp_fields_props_failed`）。props 只能用在商品與變體。

## 新物件

`fields-update` 要已經存在的物件。新文章請先用 `post-create`（或商品工具）建立，再用新 ID 寫欄位；商品價格由模組計算的，也是先建商品再寫欄位。

## 和其他工具的分工

- `post-meta-get`／`post-meta-update` 仍可用（只管已註冊的 meta）；ACF、模組宣告、管理員開放的欄位請用本指引的工具。
- 有內容模型的類型（`content-models-list`）照內容模型的工具（`content-get`、`content-update`）寫；欄位層不取代它。
- Rank Math 的 SEO 欄位、Elementor 的資料、WooCommerce 的價格庫存請用各自的工具包。
