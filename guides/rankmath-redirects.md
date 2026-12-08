# Rank Math 轉址、404 監控、即時索引指引

這些工具只在 Rank Math 對應的模組開著時出現：Redirections（轉址）、404 Monitor（404 監控）、Instant Indexing（即時索引）。

## 工具

| 工具 | 用途 | 核准 |
|---|---|---|
| `ys-mcp__rankmath-redirects-list` | 列出轉址（分頁、`search`、`status`：any／active／inactive／trashed） | 不用 |
| `ys-mcp__rankmath-redirects-get` | 讀一筆，拿 `hash` | 不用 |
| `ys-mcp__rankmath-redirects-create` | 新增轉址 | regex 來源、來源會比對到首頁（含首頁帶查詢字串）、`contains`／`start`／`end` 來源不到 4 個字、目標是首頁或外部網站：要 |
| `ys-mcp__rankmath-redirects-update` | 修改轉址（帶 `expected_hash`） | 改完的結果符合上面任一條：要 |
| `ys-mcp__rankmath-redirects-delete` | 刪除轉址（預設進垃圾桶） | 一律要 |
| `ys-mcp__rankmath-404-list` | 列出 404 紀錄（預設依次數由多到少） | 不用 |
| `ys-mcp__rankmath-404-delete` | 刪 404 紀錄（`ids` 或 `all: true`） | `all: true` 要 |
| `ys-mcp__rankmath-indexnow-submit` | 用 IndexNow 通知搜尋引擎網址有更新 | 一律要 |

## 新增轉址

```json
{
  "sources": [ { "pattern": "/old-page", "comparison": "exact" } ],
  "url_to": "/new-page/",
  "header_code": 301
}
```

- `sources` 可以多個，符合任何一個就轉。
- `pattern` 寫本站路徑或本站完整網址都可以，工具會自動去掉網域、網站子目錄與前後斜線。不能寫別的網站。
- `comparison`：
  - `exact`（預設）：整個網址相同。`ignore_case: true` 不分大小寫。
  - `contains`：網址裡有這段文字。
  - `start`：網址開頭是這段文字。
  - `end`：網址結尾是這段文字。
  - `regex`：正規表示式，一律要核准。
- `contains`、`start`、`end` 的文字不到 4 個字（不算前後斜線）會比對到大量網址，要核准；請寫得具體一點，例 `start` 用 `/old-blog/` 而不是 `/b`。
- `contains`、`start`、`end` 不能有 `&`、`<`、`>`、`"`、`'` 與反引號，有的話改用 regex。
- `url_to`：`/` 開頭的本站路徑，或 `https://` 開頭的完整網址。外部網站的回應會標 `target_type: "external"`，而且要核准。
- `header_code`：
  - `301`：永久搬家，SEO 權重會轉過去，換網址時用這個。
  - `302`、`307`：暫時轉走。
  - `410`：已刪除、不會回來。
  - `451`：因法律原因不提供。
  - `410`、`451` 不轉址，不要給 `url_to`。
- `status`：`active`（預設）或 `inactive`（先建起來不生效）。

### regex 寫法

- 只寫規則本身，不要加 `/…/` 這類分隔符號。
- 比對的對象是去掉網域與前後斜線的路徑，例 `blog/2024/hello`。查詢字串另外處理，請不要寫進 regex。
- 不能含 `@`，要比對 `@` 請寫 `\x40`。
- 不能用 `<`、`>`，也不能用具名群組 `(?<name>…)`：Rank Math 存檔時會把它們當成 HTML 去掉。要比對 `<`、`>` 請寫 `\x3c`、`\x3e`。
- 要不分大小寫，在開頭加 `(?i)`。
- 括號抓到的字可以帶進目標，寫 `$1`、`$2`，例：

```json
{
  "sources": [ { "pattern": "^blog/(\\d+)/(.+)$", "comparison": "regex" } ],
  "url_to": "/news/$2/"
}
```

- 範圍寫太寬，會把不該轉的網址也轉走。Rank Math 每個前台請求都會拿 regex 比對一次。
- 太容易拖慢網站的寫法會被拒絕，例 `(a+)+` 這種巢狀重複。

### 會被拒絕的情況

- 目標本身又符合這筆的來源，會無限轉址（轉址迴圈）。
- 目標已經被另一筆轉回這筆的來源（兩段迴圈）。
- 同一個來源已經有別筆轉址了：改用 `redirects-update` 改那一筆。
- 首頁當 exact 來源：要換首頁請改 WordPress「設定 → 閱讀」。

### 警告

`warnings` 裡的這些要轉告使用者：

- `soft_404`：目標是首頁。Google 會把大量轉到首頁的網址當成「軟 404」，比較好的做法是轉到內容最接近的頁面；真的沒有替代頁就用 `410`。
- `redirect_chain`：目標本身又被轉走，訪客會被轉兩次，建議直接指到最後的網址。
- `source_is_live`：來源目前是已發布的頁面，轉址生效後訪客看不到它。
- `external_target`：目標是外部網站。
- `no_regex`：目標有 `$1`，但沒有 regex 來源。

## 修改與刪除

- 先 `redirects-get`（或 `redirects-list`）拿 `hash`，`redirects-update` 帶 `expected_hash`，只送要改的欄位。
- `sources` 是整組換掉，不是追加。
- 改成 `410`／`451` 會清掉目標；從 `410` 改回 `301` 要一起給 `url_to`。
- `redirects-delete` 預設移到 Rank Math 的垃圾桶：立刻停止轉址，30 天後 Rank Math 自動清掉。
- 30 天內可以救回來：用 `redirects-update` 把 `status` 改 `active`，記得帶 `redirects-get` 拿到的新 `hash`。
- `permanent: true` 是永久刪除，無法復原。

## 從 404 紀錄建轉址

1. `404-list` 看哪些網址常被打到，`hits` 是次數。
   - `search` 只能搜網址裡的一段文字，例 `old-page`，不能含 `/`。
   - 每筆的 `redirection` 不是 null，就是已經有轉址了，不用再建。
2. 找內容最接近的新頁面，用 `redirects-create` 帶 `from_404_id` 與 `url_to`，不給 `sources`：

```json
{ "from_404_id": 123, "url_to": "/new-page/", "header_code": 301 }
```

3. Rank Math 不會因為建了轉址就刪掉那筆 404 紀錄，要清掉用 `404-delete` 帶 `ids`。
4. 沒有合適頁面的舊網址，不要一律轉到首頁（會變軟 404）：
   - 已經不存在、不會回來的：建 `410`。
   - 其餘的就讓它維持 404。

`404-delete` 的 `all: true` 會清空全部 404 紀錄，要核准；只刪紀錄，不影響網站與轉址。

## 即時索引（IndexNow）

```json
{ "urls": [ "https://本站/new-page/", "https://本站/updated-post/" ] }
```

- 只收本站的完整網址，一次最多 100 個，重複的會合併。一律要核准。
- 用的是 Rank Math 自己的送出程式，送完會記在 Rank Math 的送出紀錄。
- Google 不吃 IndexNow；Bing、Yandex 等會收。
- `noindex` 的頁面送了也不會被收錄，回應會提醒。
- 同一批網址不要短時間內重複送，可能回 `429`（太頻繁）。
- 金鑰沒設定時會被拒絕：請使用者到 Rank Math → 一般設定 → Instant Indexing 產生金鑰。

## 常見回覆

| 回覆 | 意思 | 你要做的 |
|---|---|---|
| `ys_mcp_rm_table_missing` | Rank Math 的資料表不存在 | 請管理員到 Rank Math → 儀表板 → 模組，把該模組關掉再打開 |
| `ys_mcp_rm_redirect_duplicate` | 這個來源已經有轉址 | 用 `redirects-update` 改那一筆 |
| `ys_mcp_rm_redirect_loop` | 會無限轉址 | 換目標或改來源 |
| `ys_mcp_rm_regex_invalid` | regex 語法錯、含 `@`、`<`、`>` 或太慢 | 照上面的寫法改 |
| `ys_mcp_rm_content_changed` | 讀過之後被改了 | 重新 `redirects-get` 拿新的 `hash` |
| `ys_mcp_rm_readback_failed` | 存進去後讀回不一致，已還原 | 告訴使用者，可能有其他外掛改寫轉址 |
| `ys_mcp_rm_404_search` | 404 搜尋含 `/` | 改搜網址裡的一段文字 |
| `ys_mcp_rm_indexnow_failed` | IndexNow 沒收下 | 403＝金鑰驗證失敗、422＝網址不屬於這個網站、429＝太頻繁 |
| 核准單號 | 要管理員核准 | 告訴使用者單號，核准後用相同參數加 `_ys_approval_id` 重送 |
