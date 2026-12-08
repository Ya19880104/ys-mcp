# Rank Math 全站設定與模組

## 工具

| 工具 | 用途 | 注意 |
|---|---|---|
| `ys-mcp__rankmath-settings-get` | 分組讀 Rank Math 全站設定 | 不給 `group` 回分組清單；給 `group` 回每個鍵的說明、型別、目前值、可選值與 `hash`。 |
| `ys-mcp__rankmath-settings-update` | 改一個分組的設定 | 帶同一組的 `hash`；一次最多 40 個鍵；一律要網站管理員核准。 |
| `ys-mcp__rankmath-modules-list` | 列出 Rank Math 模組與開關狀態 | `mcp_toggleable=false` 的模組只能到 Rank Math 後台自己開關。 |
| `ys-mcp__rankmath-module-toggle` | 開或關一個模組 | 帶 `modules-list` 的 `hash`；一律要核准。 |

文章、分類項目自己的 SEO 用 `rankmath-post-seo-*`、`rankmath-term-seo-*`（見 `rankmath` 指引）；這裡是整站的預設與模板。

## 分組

| group | 內容 | 權限 |
|---|---|---|
| `general_meta` | 全站 robots、進階 robots、分隔符號（`%sep%`）、標題大寫、預設分享圖、X 卡片類型 | rank_math_titles |
| `homepage` | 「最新文章」首頁的標題、描述、robots、Facebook 分享 | rank_math_titles |
| `archives` | 作者、日期彙整，搜尋結果頁、404 頁 | rank_math_titles |
| `post_types` | 每個文章類型的模板（`pt_{類型}_…`），可給 `post_type` 只看一個 | rank_math_titles |
| `taxonomies` | 每個分類法的模板（`tax_{分類法}_…`），可給 `taxonomy` | rank_math_titles |
| `knowledge_graph` | 個人或組織、網站名稱、Logo、網址 | rank_math_titles |
| `local_seo` | 在地商家：地址、電話、營業時間、座標…（要開 local-seo 模組） | rank_math_titles |
| `social` | Facebook 粉絲專頁、App ID、X 帳號、其他社群網址 | rank_math_titles |
| `breadcrumbs` | 麵包屑 | rank_math_general |
| `links` | 分類網址去掉 /category/、附件轉址、外部連結 nofollow 與新視窗 | rank_math_general |
| `images` | 自動補圖片 alt、title（要開 image-seo） | rank_math_general |
| `webmaster` | Google、Bing 等網站驗證碼 | rank_math_general |
| `robots_txt` | robots.txt 內容（只有超級管理員） | rank_math_general |
| `llms_txt` | llms.txt（要開 llms-txt） | rank_math_general |
| `sitemap` | 網站地圖（要開 sitemap） | rank_math_sitemap |
| `woocommerce` | 商品網址、WooCommerce 結構化資料（要開 woocommerce 模組且有裝 WooCommerce） | rank_math_general |
| `others` | 無頭模式、前台 SEO 分數徽章、RSS 前後文字 | rank_math_general |

API 金鑰與密碼（Facebook App Secret、Google Maps API 金鑰、IndexNow 金鑰）、Google／Rank Math 帳號連線、Content AI、遙測、.htaccess、轉址與 404 監控模組的設定**不在白名單**，讀不到也改不了。

## 流程

1. `rankmath-settings-get {"group":"homepage"}`：看 `settings` 裡每個鍵的 `type`、`value`、`choices`，`types` 說明各型別怎麼給值；記下 `hash`。`writable=false` 時看 `not_writable_reason`（例如模組沒開、網站根目錄有實體 robots.txt）。
2. `rankmath-settings-update`：只送要改的鍵。

```json
{
  "group": "homepage",
  "settings": {
    "homepage_title": "%sitename% %sep% 手作甜點",
    "homepage_description": "每天現烤的手作甜點，台北門市與宅配。",
    "homepage_robots": ["index"]
  },
  "expected_hash": "（get 回的 hash）"
}
```

3. 回傳 `approval_required` 時，請使用者到 YS MCP 後台核准（核准單列出每個鍵「前 → 後」），核准後帶 `_ys_approval_id` 再呼叫一次。
4. 成功後回傳 `before`、`after` 與新的 `hash`；要再改同一組用新的 `hash`。

## 型別怎麼給值

- `bool`：`true`／`false`。
- `enum`：`choices` 的鍵（例 `"twitter_card_type": "summary_large_image"`）。
- `text`：純文字，標題、描述模板保留變數（`%title%`、`%sep%`、`%sitename%`、`%excerpt%`…）。HTML 標籤會被拿掉、換行變空白（Rank Math 的規則）。
- `robots`：`["index"]` 或 `["noindex","nofollow"]`；follow 是預設不用寫。**noindex 會讓頁面從搜尋引擎消失。**
- `adv_robots`：只給要改的子鍵，例 `{"max-image-preview": "large"}`；`false`＝不輸出那一項。
- `image`：媒體庫圖片 ID（整數）；`0`＝清掉。
- `url`：完整網址；`breadcrumbs_home_link`、`attachment_redirect_default` 只能本站。
- `id_list`：`[12, 34]`；`[]`＝清掉。
- `address`：`{"streetAddress":"…","addressLocality":"台北市","addressRegion":"…","postalCode":"100","addressCountry":"TW"}`（整個取代）。
- `hours`：`[{"day":"Monday","time":"09:00-18:00"}]`；`phones`：`[{"type":"customer support","number":"+886 2 1234 5678"}]`。

## 注意

- **首頁是靜態頁面時**（設定 → 閱讀選「靜態頁面」），`homepage` 這組不會出現在前台首頁；改那一頁自己的 SEO（`rankmath-post-seo-update`）。
- 改網址結構的鍵（`strip_category_base`、`url_author_base`、`disable_author_archives`、`wc_remove_product_base`、`wc_remove_category_base`…）會照 Rank Math 的做法排程重建網址規則（`flush_scheduled=true`），舊網址的收錄可能受影響，先跟使用者確認。
- `robots_txt`：網站根目錄有實體 robots.txt、網站設成不讓搜尋引擎索引、或站上禁止編輯檔案時，Rank Math 不會套用，工具也會拒絕。內容會檢查格式（每行「欄位: 值」、Sitemap 要完整網址），`User-agent: *` 加 `Disallow: /` 會擋掉整個網站。
- 模組沒開的分組（`local_seo`、`images`、`llms_txt`、`sitemap`、`woocommerce`）讀得到但改不了，先用 `rankmath-module-toggle` 開模組。

## 模組

```json
{ "module": "llms-txt", "enabled": true, "expected_hash": "（modules-list 回的 hash）" }
```

- 開模組照 Rank Math 自己的流程（會建模組的資料表；sitemap、llms-txt 會重建網址規則）。
- role-manager（會改權限）、analytics、content-ai、ai-visibility、seo-analysis（要外部帳號）、database-tools 與內部模組不能由 YS MCP 開關。
- 開 instant-indexing 後，Rank Math 會在文章發布、更新時自動通知外部搜尋引擎（IndexNow），先跟使用者確認。
- 關 sitemap 網站地圖會消失；關 redirections 所有轉址停止生效；關 rich-snippet 結構化資料停止輸出。

## 常見回覆

| 代碼 | 意思 | 怎麼辦 |
|---|---|---|
| `ys_mcp_rm_content_changed` | hash 過期 | 重新 `settings-get`（或 `modules-list`）拿新的 hash。 |
| `ys_mcp_rm_set_unknown_key` | 這組沒有這個鍵 | 看 `settings-get` 回的鍵。 |
| `ys_mcp_rm_set_wrong_group` | 鍵在別的分組 | 改用訊息裡的 group 與那一組的 hash。 |
| `ys_mcp_rm_set_excluded_key` | 不開放的鍵（金鑰、外部帳號…） | 不能用 YS MCP 改。 |
| `ys_mcp_rm_set_bad_value` | 值的型別或範圍不對 | 照訊息與 `types` 修正。 |
| `ys_mcp_rm_set_not_writable` | 這組現在不能寫 | 照訊息處理（開模組、刪實體 robots.txt…）。 |
| `ys_mcp_rm_set_nothing` | 值跟目前一樣 | 不用改。 |
| `ys_mcp_rm_module_blocked` | 這個模組不能由 YS MCP 開關 | 請使用者到 Rank Math 後台操作。 |
