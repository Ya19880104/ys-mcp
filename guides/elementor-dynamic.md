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

- 欄位一定要存在，不存在回 `dynamic_field_not_found`；欄位類型不合（例：圖片標籤選了文字欄位）回 `dynamic_setting_invalid`。
- 名稱看起來是密碼、金鑰、token 的欄位一律不開放（回 `dynamic_field_denied`）。
- 自己填的 meta 鍵（`post-custom-field` 的 `key`、分類標籤的 `meta_field`）：底線開頭的私有鍵、看起來是個資（Email、電話、地址…）的鍵也不開放。
- JetEngine 只開放文章類型與分類的 meta box 欄位；使用者 meta box 的欄位是個資，不開放。
- 其他設定（`before`、`after`、`fallback`、日期格式、選單）照 `dynamic-tags-list` 的型別給：選單要在 `options` 裡、開關給 `"yes"` 或 `""`、圖片給媒體庫附件 `{ "id": 附件ID }`、連結照一般連結的規則。
- 用搜尋選單選文章的設定（例 WooCommerce 標籤的 `product_id`）不支援，不給就用目前的文章或商品。

## JetEngine listing 範本

JetEngine 的 Listing Grid 每一格是一份 listing 範本（文章類型 `jet-engine`），可以用這個工具包編：

1. 在頁面上找到 Listing Grid 元件（`jet-listing-grid`），`element-get` 看它的 `settings.lisitng_id`（JetEngine 原本的拼法），就是範本的文章 ID。
2. 用那個 ID 當 `post_id` 走一樣的流程：`page-read`、`element-set-content`、`element-insert`…
3. 範本裡的動態標籤讀的是「目前這一格」的文章（或分類）。JetEngine 自己的元件 `jet-listing-dynamic-field`、`jet-listing-dynamic-image`、`jet-listing-dynamic-link` 也可以用，控制項用 `widget-schema` 查。

範本改了，所有用這個範本的 Listing Grid 都會跟著變；改之前跟使用者確認。

## 不開放的標籤

`dynamic-tags-list` 的 `denied` 列出站上不開放的標籤與原因，大致是：

- 執行程式或短碼：`shortcode`、`jet-dynamic-function`、`jet-macros`。
- 把網址參數或送出的資料印在頁面上：`request-arg`。
- 登入者或作者的個資：`user-info`、`user-profile-picture`、`author-info`、`author-meta`、`jet-user-custom-field`…；作者、留言群組整個不開放。
- 可以填任意 meta 鍵的設定：`archive-meta`、`post-custom-field` 的 `custom_key`、`jet-object-property` 的 `custom_object_prop`（`jet-object-property` 只能選文章與分類的欄位）。
- 名稱含 shortcode、php、function、macro、request、user、login、menu 這類字的標籤，以及其他外掛自己群組的標籤。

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
| `verify_failed` | 存檔後讀回對不上，已還原 | 重新 `page-read` 確認；可能有外掛在存檔時改掉了，請使用者在編輯器處理 |
