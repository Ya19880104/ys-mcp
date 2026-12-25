# YS MCP：YS CACHE 設定

網站啟用 YS CACHE 時才有這組工具。用來看 YS CACHE 的全部設定，以及改其中可以改的。清快取不在這裡，用 `ys-mcp__cache-purge`（清一頁）或 `ys-mcp__cache-flush`（清整站）。

## 工具

| 工具 | 用途 | 核准 |
|------|------|------|
| `ys-mcp__yscache-settings-get` | 照後台分頁列出每一格：名稱、現值、選項、上下限、這一格是什麼、能不能改；`page_cache` 是頁面快取現在由誰負責，`blocked_by` 有值表示別的快取在做、YS CACHE 沒有作用。`tab` 可以只看一個分頁 | 不用 |
| `ys-mcp__yscache-settings-update` | 改設定：`changes` 放要改的格子，`expected` 放讀到的現值 | 永遠要網站管理員核准 |

## 怎麼改

1. 先讀 `yscache-settings-get`，用 `label`（後台看到的名稱）跟使用者確認要改哪一格。
2. `changes` 只放要改的格子，`expected` 把讀到的 `value` 原樣放進去。沒有要改的不要放。
3. 核准後重送。回傳的 `readback` 是存下來的值；有 `warnings` 就照實告訴使用者（例如有幾行沒有存）。

例：「購物車有商品的顧客也看快取」「/news/ 那區只要存 5 分鐘」

```json
{
  "changes": { "serve_cart_visitors": true, "ttl_paths": "/news/* 300" },
  "expected": { "serve_cart_visitors": false, "ttl_paths": "" }
}
```

- 開關給 `true`／`false`，選項給 `value` 不是 `label`，時間是秒。
- 多行的格子（路徑、Cookie、參數、別名網域）要給**改完後的全部內容**。只給新的那一行，原本的會不見。
- 路徑（`exclude_paths`、`public_cf7_paths`、`ttl_paths`）一行一條，以 `/` 或 `*` 開頭，例如 `/members/*`。不要寫網域、`?`、`#`、空白，也不要用頓號、逗號、分號把兩條寫在同一行。只有 `*` 代表任意文字，不能用正規式（`(.*)`、`[a-z]+`、`^`、`$`）。寫錯的一頁都對不到，會員頁照樣被快取，所以會擋下來；訊息裡有正確寫法就照用，沒有就請使用者確認是哪一頁。標題裡有全形「／」「＊」或以「，」結尾的，網址裡也會有（`/上衣／外套/`），照網址抄，不要換成半形。這樣抄還是被擋的，請使用者貼網址列複製出來、編碼過的網址（`/%E9%97%9C…/`）。原本就在的行不檢查。
- Cookie 名稱、參數名稱一行一個，不能有空白、逗號、分號或等號（`vip_=1` 要寫 `vip_`）。Cookie 名稱不能寫中文，最多 128 個字：請使用者照瀏覽器開發者工具看到的填，中文多半是 `%E6…` 這種。User-Agent 可以有空白與 `;`，要寫兩個請分成兩行。
- 參數名稱只收英文、數字與 `_ . - [ ]`（`cache_query_params` 只收小寫英文、數字與 `_ -`），最多 64 個字，不寫 `?`。不能用 `*`，要一個一個寫；`utm_` 開頭的 YS CACHE 本來就會忽略，不用加。
- `ttl_paths` 每行「路徑 秒數」，只能比整站的時效短。
- 多行的格子不能有「<」或看不見的字元（Tab）。YS CACHE 會把「<」跟後面的每一行一起刪掉。
- 開核准單之前會用 YS CACHE 自己的程式試算。存下來會不一樣的（例如 `preload_exclude` 少了開頭的 `/`）直接說是第幾行，照訊息改。
- CDN 每一格的名稱帶那一層的識別碼（`providers.cdn[1-3f9a2c].scope`），每次都從 `yscache-settings-get` 抄，不要自己組。

## 不能改的（請使用者到後台做，把 `page_url` 給他）

- 金鑰、編號、帳號 Email、控制面板網址，以及刪掉金鑰。金鑰只看得到填了沒有，其他只看得到後 4 碼。不要把看到的 •••• 送回來。
- 「我已確認…」的勾選：代表有人實際確認過，不能代勾。
- 勾過「我已確認…」的 CDN 層，傳遞範圍放大、縮小都不能改：換了範圍，那次確認就不算數。
- 改由 YS CLOUD、Nginx、LiteSpeed 負責頁面快取，新增、移除 CDN 層與換順序。
- `note` 寫「由 wp-config.php 設定」的 YS CLOUD 連線資料，要改那個檔案。
- `other` 分頁是 YS MCP 不認得的格子（YS CACHE 新版多出來的）：開關與數字看得到值，文字只說填了沒有。改別的格子時，YS CACHE 可能會把這幾格清掉；核准單會提醒「存完這幾格的內容會不見」，還要用的話請使用者先不要核准。
- 改了會連帶清掉上面這些的，也會擋下來。
- 單篇的「不要快取這個頁面」在那一篇的編輯畫面；也可以把路徑加進 `exclude_paths`。

## 改之前先告訴使用者

- 大部分的設定存好後會清整站的頁面快取，重新產生之前網站可能暫時變慢。只改預載、離峰整理、「永遠清除這些頁面」的不會清。
- 關掉「公開內容變更後自動清除快取」：改商品、價格、文章之後，網站上不會自動更新。
- 延後執行 JavaScript（包括只改要延後的清單）、壓縮 JavaScript：可能影響購物車與結帳。存好後請使用者實際走一次加入購物車到結帳。
- 排除 User-Agent 寫 `Mozilla`、`Chrome` 這種每個瀏覽器都有的字，或排除 Cookie 寫 `*`、`_ga`：幾乎所有訪客都看不到快取，網站會變慢。User-Agent 那一格不能用 `*`。

## 常見回覆與處理

| 回覆 | 怎麼做 |
|------|--------|
| `ys_mcp_yscache_unreadable` | 這次讀不到設定，什麼都沒有改。先用 `yscache-settings-get` 再讀一次，讀得到再改；不要拿之前讀到的值硬送。 |
| `ys_mcp_yscache_changed`、`…_layer_changed` | 讀取之後有人改過。重讀，跟使用者確認後再送。 |
| `ys_mcp_yscache_bad_value`、`…_not_kept` | 值不合。照訊息改，不要換個寫法硬送。 |
| `ys_mcp_yscache_side_effect` | 訊息說「這樣改會一起清掉」：請使用者到後台改。說「原本存的內容 YS CACHE 會改寫」：請使用者先到後台按一次儲存，或把那一格一起放進 `changes`。 |
| `ys_mcp_yscache_unknown_field` | 這個網站的 YS CACHE 沒有這一格（版本不同，格子不一樣）。照 `yscache-settings-get` 回的 `name` 送。 |
| `ys_mcp_yscache_blocked`、`…_refused` | YS CACHE 不收，訊息就是原因（例如別的快取外掛在做頁面快取）。告訴使用者。 |
| `ys_mcp_yscache_uncertain` | 送出去了但沒有等到結果，或送完重讀不到設定。先重讀看現在的值，不要直接重送。 |
| `ys_mcp_yscache_update_needed` | YS CACHE 太舊，只能看。請使用者先更新。 |
