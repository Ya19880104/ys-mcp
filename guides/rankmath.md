# Rank Math SEO 操作指引

## 工具

| 工具 | 用途 | 注意 |
|---|---|---|
| `ys-mcp__rankmath-post-seo-get` | 讀一篇的 SEO 設定 | 每個欄位標 `source`：`meta`＝這篇自訂、`template`＝全站模板、`default`＝預設。回傳的 `hash` 是寫入要用的鎖值。 |
| `ys-mcp__rankmath-post-seo-update` | 改標題、描述、焦點關鍵字 | 只送要改的欄位；`reset` 清掉欄位回到全站模板。 |
| `ys-mcp__rankmath-post-indexing-update` | 改 robots、canonical | 破壞性操作，執行前先跟使用者確認。 |
| `ys-mcp__rankmath-post-schema-get` | 讀結構化資料 | Rank Math 的 Schema 模組開著才有。 |
| `ys-mcp__rankmath-post-schema-update` | 改結構化資料 | 同上。 |
| `ys-mcp__rankmath-term-seo-get` | 讀一個分類項目（分類、標籤、商品分類…）的 SEO 設定 | 給 `taxonomy` 與 `term_id`（用 `terms-list` 找）。`source` 的 `template` 是分類法模板。 |
| `ys-mcp__rankmath-term-seo-update` | 改分類項目的標題、描述、焦點關鍵字、robots、canonical | 帶 `term-seo-get` 的 `hash`；改 robots 或 canonical 一律要核准。 |

## 分類項目（分類彙整頁）

- 只處理前台公開的分類法；後台看不到、前台沒有彙整頁的分類法會被拒絕。
- 標題、描述、焦點關鍵字的規則與文章相同（變數寫法、長度、純文字）。
- `robots` 只收 `index`、`noindex`、`follow`、`nofollow`、`noarchive`、`noimageindex`、`nosnippet`，不能同時有相反的值；要回到分類法模板或全站設定用 `reset: ["robots"]`。
- `canonical_url` 只能是本站網址；要清掉用 `reset: ["canonical_url"]`。
- 改 robots 或 canonical 要 Rank Math「On-Page Advanced Settings」權限，而且一律開核准單（核准單列出每個欄位的「前 → 後」）。

## 流程

1. 先 `post-seo-get`：看哪些欄位用模板、哪些已自訂，`rendered` 是展開變數後實際會出現在搜尋結果的文字。
2. 寫標題與描述：優先保留變數寫法（例 `%title% %sep% %sitename%`）。想回到全站模板用 `reset: ["title"]`，**不要把展開後的文字寫回去**——寫成固定文字後，之後改網站名稱或模板，這篇不會跟著變（工具會回 `frozen_template` 警告）。
3. 長度建議：標題 50–60 字元、描述 120–160 字元（中文約各一半）；上限是標題 120、描述 320 字。焦點關鍵字最多 5 個，第一個是主關鍵字。
4. 只接受純文字：HTML 標籤會被拿掉，換行會變成空白。

## 結構化資料

- 只改既有條目（給 `meta_id`，`data` 裡的欄位覆蓋原值；`metadata` 只能改 `title`、`isPrimary`；不能改 `@type`），或新增內建類型（不給 `meta_id`，給 `type`：Article、FAQPage、Product、LocalBusiness、Service、Event）。不收自訂 JSON-LD。
- 同一篇只能有一個主要（`isPrimary`）條目；要換主要的，先把原本那筆改成 false。
- FAQ 的問答要與頁面上真的內容一致（`mainEntity` 是陣列，每筆 `{"@type":"Question","name":"問題","acceptedAnswer":{"@type":"Answer","text":"回答"}}`）。
- 這篇沒有自訂條目時，前台用的是 Rank Math 全站設定的預設類型；新增一筆會改變輸出。

## 索引與 canonical

- `robots`：`index`／`noindex`、`follow`／`nofollow`，可加 `noarchive`、`noimageindex`、`nosnippet`；`[]` 回到全站設定。
- `noindex` 會讓頁面從搜尋引擎消失，恢復要等重新收錄。不要對首頁、商品頁、主要服務頁設 `noindex`；首頁會直接被拒絕。
- `canonical_url` 只能是本站網址；空字串＝清除。指向別頁會把這頁的排名轉過去。
- 綁定帳號要有 Rank Math「On-Page Advanced Settings」權限（編輯通常沒有）。

## 多語站

Rank Math 存的是原文；各語言的 SEO 文字在翻譯外掛的字典裡，改原文不會自動改譯文。

## 常見回覆與處理

| 回覆 | 意思 | 你要做的 |
|---|---|---|
| `content_changed` | 讀過之後被改了（或 `expected_hash` 不對） | 重新 `post-seo-get`／`post-schema-get` 拿新的 `hash` |
| `frozen_template`（警告） | 送來的值等於模板展開結果 | 改用 `reset` |
| `too_long`（警告） | 超過建議長度 | 縮短 |
| `not_writable_status` | 文章狀態不能改（例 垃圾桶） | 告訴使用者 |
| `not_a_post` | 不是 WordPress 文章（例 YS CART 商品不是文章時） | 這類內容不適用 |
| 核准單號 | 要管理員核准 | 告訴使用者單號，核准後用相同參數加 `_ys_approval_id` 重送 |
