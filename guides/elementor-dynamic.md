# YS MCP：Elementor 動態標籤（文章欄位、ACF、JetEngine）

動態標籤讓元件的文字、連結、圖片跟著資料變，例如標題顯示「這篇文章的標題」、價格顯示 ACF 欄位、按鈕連到文章網址。
標籤由 Elementor Pro、JetEngine 這類外掛提供；站上沒裝的話 `elementor-dynamic-tags-list` 會是空的。

**不要自己寫 `settings.__dynamic__`**（那是 Elementor 存的原始字串，直接寫會被拒收，回 `[dynamic_tag_rejected]`）。
改送結構化的 `dynamic`，伺服器檢查標籤、設定與欄位後才組成字串寫進去。

## 開工順序

1. `ys-mcp__elementor-dynamic-tags-list`：看站上能綁哪些標籤（`items`）、不開放的標籤與原因（`denied`）。
2. `ys-mcp__elementor-dynamic-tags-list` 帶 `tag`（例 `acf-text`）：看這個標籤有哪些設定、選項、哪些欄位可以選（`choices`）。
3. `ys-mcp__elementor-widget-schema`：看元件哪些控制項能綁（有 `dynamic` 的才可以），`dynamic` 列出它接受的標籤分類。
   標籤的 `categories` 要跟控制項的 `dynamic` 有交集，例：標題文字收 `text`，連結收 `url`，圖片收 `image`。
4. `ys-mcp__elementor-element-set-content` 帶 `dynamic` 寫入（一樣要帶 `post_id`、`expected_hash`、`expected_modified`）。
5. 要確認時用 `ys-mcp__elementor-element-get`：回傳的 `dynamic` 是解析過的綁定 `{ 控制項: { tag, settings } }`。

## 寫法

```json
{
  "post_id": 123,
  "element_id": "a1b2c3d",
  "dynamic": {
    "title": { "tag": "post-title" },
    "link": { "tag": "post-url" }
  },
  "expected_hash": "…",
  "expected_modified": "…"
}
```

- `dynamic` 的鍵是控制項名稱，值是 `{ "tag": 標籤名稱, "settings": { … } }`；`settings` 不給就用標籤預設。
- 給 `null` 是移除：`{ "title": null }`，前台改回顯示控制項原本的固定值。沒綁的控制項給 `null` 會回 `dynamic_not_set`。
- 同一個控制項不能同時出現在 `settings` 和 `dynamic`（回 `dynamic_conflict`）。綁著標籤時改固定值，前台還是顯示標籤的值，回傳會提醒。
- 重送同樣的綁定不會變動（標籤 ID 沿用）。
- 一次最多 20 個綁定。
- `element-insert`、`page-write`：在元素物件上放 `dynamic` 鍵，格式一樣，例 `{ "elType": "widget", "widgetType": "heading", "settings": { "title": "預設標題" }, "dynamic": { "title": { "tag": "post-title" } } }`。
- `page-write` 時頁面上原本就有的 `settings.__dynamic__` 原樣帶回會保留；新的一律用 `dynamic` 鍵。
- Elementor 4 原子元件（`e-` 開頭）和 repeater 裡的欄位不支援。

## 欄位怎麼填

| 標籤 | 設定 | 填法 |
|------|------|------|
| ACF 系列（`acf-text`、`acf-image`、`acf-url`…，Elementor Pro） | `key` | `"field_key:欄位名稱"`，例 `"field_6123abc:price"`；從 `dynamic-tags-list` 帶 `tag` 的 `choices` 挑，只列這個標籤支援的欄位類型 |
| `jet-post-custom-field` | `meta_field` | JetEngine meta box 的欄位名稱，例 `"price"` |
| `jet-post-custom-image` | `img_field` | 媒體類欄位名稱，或 `"post_thumbnail"`（精選圖片） |
| `jet-post-custom-gallery` | `gallery_field` | 圖庫欄位名稱 |
| `jet-term-field`、`jet-term-image` | `meta_field` | 分類的 meta 鍵 |
| `post-custom-field`（Elementor Pro） | `key` | 文章的 meta 鍵（站上要真的有這個鍵） |
| `jet-options-page`、`jet-options-image`、`jet-options-gallery` | `option_field` | JetEngine 選項頁的欄位，`"選項頁代稱::欄位名稱"`，從 `choices` 挑 |
| `jet-repeater-field-data` | `context`、`repeater_field`、`repeater_subfield` | `context` 是 `repeater_item`（listing 目前這一項，不用填 `repeater_field`）、`repeater_field` 或 `nth_repeater_item`（要填 `repeater_field`，從 `choices` 挑，巢狀的寫 `外層.內層`）；`repeater_subfield` 填子欄位名稱 |

- 欄位一定要存在，不存在回 `dynamic_field_not_found`；欄位類型不合（例：圖片標籤選了文字欄位）回 `dynamic_setting_invalid`。
- 名稱看起來是密碼、金鑰、token 或個資（Email、電話、地址…）的欄位一律不開放（回 `dynamic_field_denied`）；ACF、JetEngine、meta 鍵、repeater 子欄位都是同一個標準。
- 自己填的 meta 鍵（`post-custom-field` 的 `key`、分類標籤的 `meta_field`）：底線開頭的私有鍵也不開放。
- JetEngine 只開放文章類型與分類的 meta box 欄位與 repeater；使用者 meta box 的欄位是個資，不開放。ACF 欄位群組的位置規則是使用者（使用者表單、角色）的也不開放。
- repeater 子欄位要真的存在：指定了 `repeater_field` 的，要是那個 repeater 的子欄位；`repeater_item` 的，要是站上某個開放的 repeater 的子欄位（或 `_index`、`_item_ID`）。
- 選項頁的欄位（JetEngine 選項頁、ACF 的 `options:`）：綁定的帳號要有那個選項頁要求的權限（跟 `jetengine-options-get` 一樣），沒有回 `dynamic_field_denied`，`choices` 也不列。
- 其他設定（`before`、`after`、`fallback`、日期格式、選單）照 `dynamic-tags-list` 的型別給（`before`／`after` 會跟欄位的值直接接起來：`before` 不能以 `[` 或 `[` 加短代碼名稱的開頭結尾，`after` 不能以短代碼名稱或名稱的結尾幾個字加屬性開頭，例 `ngine component=…]`；三個都不能以 `jet_engine component=…`、`acf field=…` 這類名稱加屬性開頭；拿掉標籤、反斜線、實體換回之後的樣子也看，例 `<i></i>ngine component=…]`，回 `ys_mcp_data_shortcode`）：選單要在 `options` 裡、開關給 `"yes"` 或 `""`、圖片給媒體庫附件 `{ "id": 附件ID }`、連結照一般連結的規則。
- 用搜尋選單選文章的設定（例 WooCommerce 標籤的 `product_id`）不支援，不給就用目前的文章或商品。

## JetEngine listing 範本

JetEngine 的 Listing Grid 每一格是一份 listing 範本（文章類型 `jet-engine`），可以用這個工具包編：

1. 在頁面上找到 Listing Grid 元件（`jet-listing-grid`），`element-get` 看它的 `settings.lisitng_id`（JetEngine 原本的拼法），就是範本的文章 ID。
2. 用那個 ID 當 `post_id` 走一樣的流程：`page-read`、`element-set-content`、`element-insert`…
3. 範本裡的動態標籤讀的是「目前這一格」的文章（或分類）。JetEngine 自己的元件 `jet-listing-dynamic-field`、`jet-listing-dynamic-image`、`jet-listing-dynamic-link` 也可以用，控制項用 `widget-schema` 查。

範本改了，所有用這個範本的 Listing Grid 都會跟著變；改之前跟使用者確認。

## 會自己取資料的元件

JetEngine 的 `jet-listing-dynamic-field`、`-dynamic-image`、`-dynamic-link`、`-dynamic-terms`、`-dynamic-meta`、`-dynamic-repeater`、`jet-listing-grid`（含 Calendar、Maps Listing），以及 Elementor Pro 的 `post-info`，不靠動態標籤，自己在設定裡選資料來源。新增或改這些設定時，伺服器照動態標籤同一套規則檢查：

| 設定 | 開放的 | 不開放的 |
|------|--------|----------|
| Dynamic Field 的 `dynamic_field_source` | `object`、`meta`、`options_page`、`repeater_field`、`acf_field_groups` | `query_var`（網址參數）、`relations_hierarchy`、其他 |
| 物件欄位 `dynamic_field_post_object`（來源 object 時的 `dynamic_field_post_meta_custom` 也一樣） | 文章與分類欄位（`post_title`、`post_excerpt`、`name`…）、選單裡 WooCommerce 的 `get_` 讀值方法 | 使用者、留言欄位；自填任意名稱 |
| JetEngine 欄位（`dynamic_field_post_meta`、圖片或連結來源選的欄位） | 文章類型、分類 meta box 的欄位，類型要合（圖片只收媒體欄位） | 使用者 meta box 的欄位 |
| 自填 meta 鍵（`…_custom`、Listing Grid 的 `meta_query_key`、`meta_key`…） | 站上真的有的一般 meta 鍵 | 底線開頭的私有鍵、像秘密或個資的鍵 |
| 圖片與連結來源 | 精選圖片、文章連結、檔案連結、選項頁、ACF、WooCommerce 商品圖與加入購物車 | `user_avatar`、`delete_post_link` |
| `object_context` | `default_object`、`wp_object`、`parent_object` | 目前登入者、被查看的使用者、文章作者這類情境 |
| `filter_callback` | 日期、數字、ID 轉標題或連結、選項值轉標籤這類 JetEngine 內建轉換（錯誤訊息會列出全部） | `do_shortcode`、`wp_oembed_get`、`jet_engine_icon_html`、讀使用者資料的、外掛或主題加的自訂函式 |
| 會跑巨集或短代碼的文字（`dynamic_field_format`、repeater 格式、`query_args`、`link_label`、查詢值、`not_found_message`、Calendar 的 `start_year_select`／`end_year_select`、Multi-day Calendar 的 `event_content` 與 `dynamic_badge_*` 顏色、Maps Listing 的 `custom_center`、`marker_icon_color_dynamic`、`marker_label_custom_output`、`multiple_markers[].field_value`…） | 一般文字、`%s`（欄位格式、`marker_label_custom_output` 是 sprintf 格式：先 sprintf 再換巨集，`%` 只收 `%s`、`%1$s`、`%%`，照字面的 % 寫 `%%`；不能直接寫巨集，`%current_id%` 的 `%c` 會被 sprintf 當成轉換，巨集要寫成 `%%title%%`）；巨集只收 `%current_id%`、`%title%`、`%current_terms%`、`%queried_term%`、`%current_date%` 這類目前物件的 ID、標題、分類、日期 | 已註冊的短代碼（`[jet-engine` 寫法、加反斜線的寫法也算）、拼得出短代碼名稱的寫法（`[` 後面的名稱夾了 HTML 標籤、`%`、反斜線，例 `[jet<x></x>_engine …]`、`[jet%title% …]`、`[%s …]`；照字面顯示 `[` 請寫 `&#x5B;` 或在 `[` 後面空一格）、巨集或 `%s` 的值補上 `[` 與名稱一部分就拼得成被擋短代碼的寫法（例 `%title%ngine component=…]`、欄位格式 `%%title%%jet_engine …]%s`；巨集後面緊接的字也可能被當成名稱的一部分，例 `%title%e`，巨集與文字之間空一格就好）、兩個巨集（或巨集與 `%s`）緊接或中間只有空白（例 `%%title%%%%title%%%s`、`%title% %current_id%`，中間請加別的字）、sprintf 的其他轉換（`%c`、`%d`、`%5s`、`%'[11s`…）、其他巨集（`%current_user_meta%`、`%query_var%`、`%current_meta%`、`%option_value%`…）、巨集後面的 `{…}` 設定（藏在參數後面的也算，例 `%current_id\|[x%y]%{…}`） |
| Listing Grid 的 `lisitng_id`、`custom_query_id` | 已發布、沒有密碼的 listing 範本（或綁定帳號能編輯的），來源是文章、分類（或它們的 repeater），列的文章類型、分類法要公開；文章、分類、WooCommerce 商品類型的 Query Builder 查詢 | 使用者、留言、SQL、CCT 的 listing 或查詢；草稿、私密、有密碼又不能編輯的範本；列不公開類型或分類法的 listing；列選項頁 repeater 但帳號沒有選項頁權限的 listing |
| WooCommerce 商品查詢（`wc-product-query`，Listing Grid 與動態標籤的 `query_id` 都一樣） | 狀態只選 `publish`、可見度選 `visible`、`catalog` 或 `search`；Specific 只篩商品特性（`featured`、`virtual`…） | 沒選狀態（WooCommerce 會連草稿、私密一起查）、可見度空白或 `hidden`、動態參數改狀態或可見度 |
| Listing Grid 的文章狀態、文章類型 | `publish`（附件 `inherit`）；公開的文章類型 | 草稿、私密、`any`；不公開的類型 |
| Listing Grid 的插入項目（Listing Injections，`injection_items`） | `item` 跟 `lisitng_id` 同一套；依項目 meta 值的 `meta_key` 跟自填 meta 鍵同一套，`meta_key_val` 跟會跑巨集與短代碼的文字同一套；`static_item_context` 跟 `object_context` 同一套；`tax` 要公開 | 不公開或來源不合規的範本、私有或像個資的 meta 鍵、值寫短代碼或不開放的巨集、使用者類情境 |
| Listing Grid 的其他 | `hide_widget_if` 空白或 `empty_query`（照原值比：要小寫、前後不能有空白） | 使用者查詢（`users_…`）、`jet_cct_query`、`meta_query_request_val`（網址參數當查詢值）、其他 `hide_widget_if`（例 `EMPTY_QUERY`、` empty_query `） |
| Maps Listing 的欄位 | 地址欄位（`address_field`、`lat_lng_address_field`，用 `+` 分開的每一個）、標記圖片與標記文字的欄位（`marker_image_field…`、`marker_label_field…`）、條件標記的 `field_name…`：JetEngine 文章或分類 meta box 的欄位，或站上有的一般 meta 鍵；`marker_label_type` 只收 `post_title`、`meta_field`、`static_text`；`marker_label_format_cb` 跟 `filter_callback` 同一份；條件標記的 `apply_type` 只收 `meta_field`、`post_term`、`has_dynamic_color` | 私有鍵、像秘密或個資的鍵（地址欄位名稱像地址照收，值只拿去標位置）；`user_data_to_get` 改成預設值 `display_name` 以外的 |
| Dynamic Terms 的 `from_tax`、Post Info 的分類項目 | 公開的分類法 | 不公開的分類法 |

- 型別要對：選單、文字、開關類的設定給文字（或數字、`"yes"`），不能給陣列或物件；`post_status`、`custom_post_types` 這類多選給文字陣列；`posts_query` 這類 repeater 給物件陣列。型別不對回 `datasource_invalid`。
- 選項頁的欄位、`repeater_field` 來源的子欄位、ACF 欄位，跟動態標籤同一套（權限、使用者群組、子欄位存在）。
- 頁面上原本就有的設定照原樣帶回會保留：元件的資料來源設定整組跟頁面上同一種元件的某一組一模一樣就放行。只要改了其中一個（含開關），整組重新檢查，不合規的舊設定要一起改掉或清空。
- `element-insert` 插入的是新元素，沒有「原本就有的」可以比，整組都照規則檢查。
- 任何元件的文字設定（例 `text-editor` 的 `editor`、`shortcode` 元件的 `shortcode`）都不能寫會讀資料的短代碼：`[jet_engine]`、`[jet_engine_data]`、`[jet_engine_condition]`、`[acf]`、`[elementor-element]`，以及未發布範本的 `[elementor-template]`（回 `ys_mcp_data_shortcode`，規則見 `core.md`）。頁面上原本就有、沒動到的照收，回應附警告。
- `repeater_field` 來源（目前 repeater 項目）的子欄位名稱，跟使用者 meta box、ACF 使用者群組或帳號不能讀的選項頁 repeater 的子欄位同名時不開放（看不出列的是哪個 repeater）。
- 已知限制：會跑巨集或短代碼的文字裡，巨集（例 `%title%`）換成的是站上既有的資料。MCP 寫入的標題、摘要、欄位、選項都會先擋會讀資料的短代碼（含沒有閉合的開頭），但站上原本就有、或其他帳號在後台寫的資料不在檢查範圍；那種資料含短代碼時，JetEngine 換完巨集照樣會執行。
- 需要的資料來源不在開放範圍時，請使用者在 Elementor 編輯器自己設定。
- JetEngine 的 Gutenberg 區塊（`jet-engine/dynamic-field`、`jet-engine/listing-grid`…）不能透過文章、區塊工具寫入（`ys_mcp_data_shortcode`）：MCP 不檢查區塊屬性。要顯示 JetEngine 欄位請用 Elementor 的 JetEngine 元件或動態標籤（照上面的規則）。

### listing 範本的頁面設定（Elementor 官方 `update-page-settings`）

用 Elementor 官方的 `update-page-settings` 改 listing 範本（文章類型 `jet-engine`）的頁面設定時，本外掛在送出前檢查這次有改的鍵（原本就有的照收）：

- 來源（`listing_source`、`listing_post_type`、`listing_tax`、`_query_id`、`repeater_*`）跟 Listing Grid 的 `lisitng_id` 同一套。
- 「整個項目可點」的連結：`listing_link_source` 跟 Dynamic Link 的連結來源同一套（另外開放 `object_prop`、`jet_popup`）；`listing_link_object_prop` 只收文章與分類欄位；`listing_link_option`、`acf_field_key` 跟選項頁、ACF 欄位同一套；`listing_link_custom_url`、`listing_link_url_anchor` 不能有短代碼與不開放的巨集，`listing_link_query_args` 不能有不開放的巨集。
- 任何文件的頁面設定都不能改 `__dynamic__`（動態標籤請請使用者在編輯器設定）。
- `post-meta-update`、`rest-request` 不能直接寫 `_elementor_` 開頭的 meta（`ys_mcp_meta_builder_owned`）。

## 不開放的標籤

`dynamic-tags-list` 的 `denied` 列出站上不開放的標籤與原因，大致是：

- 執行程式或短碼：`shortcode`、`jet-dynamic-function`、`jet-macros`。
- 把網址參數或送出的資料印在頁面上：`request-arg`。
- 登入者或作者的個資：`user-info`、`user-profile-picture`、`author-info`、`author-meta`、`jet-user-custom-field`…；作者、留言群組整個不開放。
- 名稱含 shortcode、php、function、macro、request、user、login、menu 這類字的標籤，以及其他外掛自己群組的標籤。
- 上面這些標籤的子類別（別的外掛繼承它、換個名稱註冊）一樣不開放，原因會寫「繼承不開放的標籤」。

有些設定不管在哪個標籤都不開放或只開放部分選項（`dynamic-tags-list` 帶 `tag` 會標 `denied` 或只列開放的選項）：

- `custom_object_prop`（自填物件屬性：JetEngine 找不到同名屬性時會直接呼叫物件上同名的方法）、`custom_key`（任意 meta 鍵）：不開放。`jet-object-property`、`jet-object-property-image` 這一族的 `object_prop` 只能選文章與分類的欄位、選單裡 WooCommerce 的 `get_` 讀值方法。
- `object_context`：只收 `default_object`、`wp_object`、`parent_object`。
- JetEngine 關聯標籤的 `rel_object_from`、`rel_parent_from`、`rel_child_from` 只收目前物件（`current_object`、`wp_object`）；`rel_*_var`（網址參數、物件變數）不開放。
- `query_id`（Query Builder 查詢）跟 Listing Grid 同一套；`query_property`、CCT 的 `content_type_field` 名稱像秘密或個資的不開放。

需要的資料不在開放範圍時，請使用者在 Elementor 編輯器自己設定，不要想辦法繞過。

## 常見錯誤

| 代碼 | 意思 | 怎麼做 |
|------|------|--------|
| `dynamic_tag_unknown` | 站上沒有這個標籤 | 用 `dynamic-tags-list` 查名稱 |
| `dynamic_tag_denied`、`dynamic_group_denied` | 標籤不開放 | 換開放的標籤，或請使用者在編輯器設定 |
| `dynamic_not_supported` | 控制項不能綁動態標籤（或是原子元件） | 回應會列出這個元件可以綁的控制項 |
| `dynamic_category_mismatch` | 標籤分類跟控制項不合（例：把文字標籤套在連結） | 換分類相符的標籤 |
| `dynamic_setting_unknown` | 標籤沒有這個設定 | 回應會列出可以給的設定 |
| `dynamic_setting_denied` | 這個設定不開放 | 改用說明裡建議的設定 |
| `dynamic_setting_invalid` | 值不對（不在選項裡、型別不合、欄位類型不合） | 照 `dynamic-tags-list` 帶 `tag` 的說明給 |
| `dynamic_setting_unsupported` | 這種設定 MCP 不收（例：搜尋選單） | 不給，用預設 |
| `dynamic_field_required` | 要指定欄位 | 填 `key`／`meta_field` 這類欄位設定 |
| `dynamic_field_not_found`、`dynamic_field_denied` | 欄位不存在，或是私有、秘密、個資欄位 | 從 `choices` 挑；個資欄位不開放 |
| `dynamic_not_set` | 要移除的控制項本來就沒綁 | 不用移除 |
| `dynamic_conflict` | 同一個控制項同時在 `settings` 與 `dynamic` | 只送一個 |
| `dynamic_invalid` | `dynamic` 格式不對 | 照「寫法」 |
| `datasource_denied` | 會自己取資料的元件用了不開放的來源、callback、巨集、短代碼、情境或查詢 | 照「會自己取資料的元件」換開放的；做不到請使用者在編輯器設定 |
| `datasource_field_not_found`、`datasource_field_denied` | 欄位或 meta 鍵不存在、是私有鍵，或像秘密、個資 | 從 `widget-schema` 的選單挑；個資欄位不開放 |
| `datasource_not_found`、`datasource_invalid` | listing 範本、查詢、分類法、文章類型不存在，或欄位類型不合 | 先查站上有的再填 |
| `ys_mcp_data_shortcode` | 文字裡有會讀資料的短代碼（`[jet_engine]`、`[jet_engine_data]`、`[acf]`…） | 拿掉；要顯示欄位用動態標籤或 JetEngine 元件 |
| `ys_mcp_meta_builder_owned` | 用 meta 工具直接寫 `_elementor_` 開頭的資料 | 用 elementor 工具或官方 `update-page-settings` |
| `verify_failed` | 存檔後讀回對不上，已還原 | 重新 `page-read` 確認；可能有外掛在存檔時改掉了，請使用者在編輯器處理 |
