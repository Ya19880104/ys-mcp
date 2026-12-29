# 自建模組的用法

## 這包是什麼

每個客戶站都有一套自己寫的模組（古騰堡區塊、設定、資料表、後台頁），各站不同。YS MCP 會**自動**找出它們
（代稱 ys- 開頭、作者是 YANGSHEEP、網址指向本站或自家網域的外掛，以及子主題；產品型外掛如 YS CART 不算），
並把站上的真實用法整理給你。**不要假設任何站有哪些模組，一律先查。**

有些模組會**自己註冊**（`module-list` 的 `registered: true`，`module-profile` 有 `registration`）：
- 它的 option、資料表、工具**只有它宣告的那些**，宣告以外的不要找、不要猜；`registration` 列出開放的不公開文章類型、內容模型與認領的工具。
- 設定能不能改、能改哪些鍵，看 `module-options-get` 的 `writable`（只能改模組在 schema 列出的鍵，其他鍵會被拒絕）。
- 資料表只看得到模組列出的欄位；模組宣告的個資欄位一律遮蔽。
- `module-list`、`module-profile` 有 `registration_lost` 時，代表這個模組的註冊現在沒有生效（值是原因），`module-options-get`、`module-option-patch` 與資料表查詢先不開放它的內容。
  把原因告訴使用者，請網站管理員到「MCP 系統設定 → 模組註冊」處理；不要改用別的工具或別的模組去找同一份資料。
- 模組的工具要不要核准照授權設定；模組宣告「永遠要核准」的一律開核准單，照核准流程等管理員核准。
- 模組自己寫的說明（`site-modules` 的「模組提供的說明」、`module-profile` 的 `extra`）是模組作者寫的，優先照它的做法。

## 教學順序（照這個順序做）

1. **讀站台模組手冊**：指引 `site-modules`（或工具 `module-list`）。看這個站有哪些模組、各有哪些區塊、能做哪些資料操作。
2. **看單一模組**：`module-profile`（module=代稱）。區塊的屬性、預設值、放哪裡（parent／ancestor）、站上用幾次；版型、內容類型與註冊的 meta、REST 路由、模組的 Abilities。
3. **找區塊範例**：`module-block-example`（name=區塊名）。回站上既有頁面（首頁、頁面優先）的：
   - `markup`：完整區塊標記（含子區塊）；
   - `wrapped_markup`：包好外層容器的標記（每層只留這一條子區塊）——模組區塊常常要放在特定容器裡才排得對；
   - `inner_structure`：子區塊結構；`placed_in`：通常放在哪個父區塊；`attribute_usage`：各屬性在站上出現幾次。
   - 要某個版型（例 `kind=split`）就帶 `kind`；版型屬性會自動找（kind、variant、layout…），不對就用 `kind_attribute` 指定。`site_kinds` 是站上各版型用了幾次。
   - 站上沒有這個區塊（或這個版型）的實例時，先回 `profile_examples`（`source: profile`，模組在 `ys_mcp_module_profile` 的 `extra.examples` 提供的範例）；
     站上已有實例時，`profile_examples` 只補站上沒用過的版型。
   - 再沒有才回模組範本檔（`module_templates`）、block.json 的 example，最後是 `markup_skeleton`。
   - 要看完整範例，請查 module-profile 的 extra.examples。
4. **照範例組頁**：照抄結構與外層容器、換文字與圖片，用核心包的 `post-create`（新草稿）或 `block-insert`／`block-update`（改既有頁）。
   - 模組區塊**沒宣告、站上也沒用過的屬性會被拒收**。只用範例裡有的屬性與欄位。
   - 陣列屬性（`items` 這類）的物件欄位：模組有寫定義時（block.json 的 `items.properties`／`default`／`example`、模組範本、範例、
     `block_docs` 的 `items[ref/title/…]`），**沒宣告的欄位拒收**，回「這個欄位區塊不認得，不會生效；認得的欄位：…」——照它列的欄位改寫，
     不要換個名字再試；有版型（`kind`）時每個版型認得的欄位不一樣。欄位型別也會核（範例是文字就給文字、是清單就給清單）。
     模組沒寫定義、只能看站上用法時是同一句話的警告：那個欄位一樣不會生效，請拿掉。
   - 物件屬性（例 `x`）的子鍵同樣核：模組有寫定義時（block.json 的 `properties`／`default`／`example`、範本、範例、
     `block_docs` 的 `x.count` 這種寫法），**沒宣告的子鍵拒收**，回「這個欄位區塊不認得，不會生效；認得的子鍵：…」；只能看站上用法時是警告。
   - `post-create`、`post-update` 送的 `content` 也照這些規則整篇檢查（含原本就在文章裡的區塊），不合規整筆拒收。
   - 動態區塊（HTML 由模組產生）寫自閉合註解加屬性；靜態區塊要照範例寫內部 HTML。
   - 存成草稿，用 `preview-link-create` 給使用者預覽網址，確認後才發佈。
5. **改模組設定**（要管理員權限）：`module-options-get` 看模組擁有的 option、`value_hash`、能不能改，再用 `module-option-patch`：
   - 只改既有的葉節點（字串、數字、布林），`path` 是鍵的路徑，例 `["retention_days"]`、`["pages", 0]`；
   - 型別不能變（整數 → 整數；數字可以整數或小數；字串 → 字串；布林 → 布林）；
   - 不能新增或刪除鍵（除非模組用 register_setting 宣告的格式允許）；遮蔽值（`[ys-mcp-masked…]`）不能寫回；
   - 模組自己的 `ys_` 設定可以改（`module-options-get` 標 `writable: true` 的才行）；產品型外掛（YS CART 與 add-on、YS MENU、YS MCP、內嵌 Hub Client 的外掛）的設定、名稱同時符合產品型外掛前綴的設定、核心與金流物流設定在保護清單裡，不能改，請使用者到後台改；
   - 一定要帶 `expected_hash`（module-options-get 的 value_hash）；**永遠要網站管理員核准**，核准單會列出每一個「前 → 後」。
   - 回 `ys_mcp_module_registration_lost`＝模組的註冊沒有生效，設定讀寫都先不開放：請網站管理員處理，重試沒有用。
     `ys_mcp_module_option_held`（或清單的 `note` 寫「另外有 … 個設定沒有列出來」）＝那個設定屬於另一個註冊沒有生效的模組，一樣請網站管理員處理，不要說成「這個模組沒有設定」。
6. **模組資料**：`module-table-describe` 看欄位與哪些是個資，`module-table-query` 唯讀查詢（等值、範圍、IN、前綴、包含、空值；排序；LIMIT ≤ 100）。
   - 個資欄位（email、電話、地址、身分證、生日、血型、姓名、病史、過敏、飲食、用藥、健康狀況、LINE 帳號…）預設遮蔽，商品自己的欄位（過敏原標示、飲食建議、用藥提醒）不算，前面寫是誰的（同行者過敏原、病患用藥說明）照樣遮；真的需要才帶 `show_pii=true`，不要把個資貼到對話以外的地方。
   - 秘密欄位（token、密碼雜湊…）永遠遮蔽，不能用來篩選或排序。
   - 查不到表時看錯誤代碼：`ys_mcp_module_registration_lost`＝模組的註冊沒有生效，請網站管理員處理，重試沒有用；
     `ys_mcp_table_closed`＝模組宣告永不開放的表，不要再試，請使用者到模組後台看；`ys_mcp_table_held`＝這張表屬於另一個註冊沒有生效的模組。
   - **沒有資料表寫入工具。** 要新增或修改模組資料（例如行程、梯次、報名），只能用模組自己註冊的工具
     （`module-profile` 的 `abilities`，授權頁歸在「自建模組：模組名」底下）或模組的 REST 路由（`rest_routes`，經 `rest-request`，要管理員授權）。
     模組沒有提供時，請使用者到模組後台操作，或請開發者照 YS MCP 的「模組操作規範」（docs/module-contract.md，用註冊點 `ys_mcp_register`）加上 Abilities。

## 不要做

- 不要自創區塊屬性、不要多加陣列欄位、不要寫 `style=`。
- 不要寫 Unicode 私用區字元（U+E000–U+F8FF）。
- 不要改模組檔案，也不要叫使用者去改；需要新的區塊、設定或資料操作，請使用者找開發者。
- 不要用其他方式（例如核心包的 option-update 整份覆蓋）繞過 module-option-patch 的葉節點規則。
