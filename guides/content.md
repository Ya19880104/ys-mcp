# 結構化內容操作指引

有些建構器把頁面內容存成 post meta 裡的一串區塊（例：ys-product-builder 的產品頁存在 `_ys_pb_blocks`），不在 `post_content`。這類內容用 `content-*` 工具改，不要用 `post-update`、`block-*` 或 `meta-*` 工具硬寫。

## 流程

1. `content-models-list`：看有哪些模型、套在哪些文章類型、有哪些區塊型別。要改某個型別前，用 `type` 參數看它的完整欄位定義（型別、上限、選項）。`compact=true` 只列欄位名。
2. `content-get`（`post_id`）：讀這篇的區塊。記下 `content_hash` 與要改的區塊 `uid`。區塊很多時先用 `summary=true` 看摘要，再用 `uids` 只讀要改的幾塊。
3. `content-update`：`post_id`、`expected_hash`（＝上一步的 `content_hash`）、`ops`。
4. 看回傳：`warnings` 有沒有內容被清理改掉；用 `view_url`（已發佈）或 `preview_url`（草稿，要登入）給使用者確認。要給沒登入的人看草稿，用 `preview-link-create`。
5. 改錯了：`content-get` 的 `backups` 列出寫前備份，`content-restore`（`backup_id` 與 `expected_hash` 都必填：`backup_id` 從 `backups` 挑，第一筆是最新的；`expected_hash` 是同一次 `content-get` 的 `content_hash`）還原。還原一律要核准，還原前會先把目前的內容再存一份。

## ops 寫法

```json
{
  "post_id": 123,
  "expected_hash": "（content-get 的 content_hash）",
  "ops": [
    { "op": "update", "uid": "h1a2b3c4d5e", "data": { "title": "新標題" } },
    { "op": "update", "uid": "h1a2b3c4d5e", "style": { "bg_color": "#F3F0EA" } },
    { "op": "insert", "type": "faq", "after_uid": "h9f8e7d6c5b", "data": { "head_title": "常見問題", "items": [ { "q": "問題", "a": "<p>答案</p>" } ] } },
    { "op": "move", "uid": "h0a1b2c3d4e", "position": 0 },
    { "op": "delete", "uid": "h5e6f7a8b9c" }
  ]
}
```

- `update`：只給要改的欄位。給 `null`＝刪掉那個欄位。物件型欄位（例如 `cols`、`el`）只合併你給的子鍵；清單型欄位（例如 `items`、`buttons`）要給整份新清單：先從 `content-get` 拿原本的清單，改好再整份送回。
- `insert`：沒給的欄位用模型的預設值。位置用 `position`（0 起）、`after_uid`、`before_uid` 其中一個，都不給＝放最後。標示 `insertable: false` 的舊型別不能新增。
- `move`：`position` 是移動後的位置。
- 一次最多 50 個操作，依序套用；`uid` 指的是這次呼叫開始時就在的區塊，同一次新增的區塊不能被後面的操作引用。
- 欄位只收 schema 宣告過的；沒宣告的欄位、型別不對、超過上限、選項以外的值、不存在的媒體 ID 一律整批拒收，什麼都不會寫。

## uid 會變

`persistent_ids: false` 的模型（例如 ys-product-builder）不存區塊 ID，uid 是依區塊內容推導的。改過的區塊 uid 會變：寫入成功後用回傳的 `uids`，或重新 `content-get`，不要沿用舊的 uid。

## 核准

- 已發佈（或排程、私密）的文章：任何改動都要核准。
- 有 `delete` 的：一律要核准。
- `content-restore`：一律要核准，一定要給 `backup_id` 與 `expected_hash`。
- 用 `post-update` 把已發佈（或排程、私密）的文章改狀態（例如改回草稿）也要核准。
- 回「需要核准」時把單號告訴使用者；核准後用完全相同的參數再呼叫一次，加上 `_ys_approval_id`。
- 等核准期間內容被別人改過，重送會回 `content_changed`：重新 `content-get`，在新內容上重做。

## 常見錯誤

| 錯誤 | 怎麼辦 |
|------|--------|
| `content_changed` | 內容在你讀取之後被改過，重新 `content-get` |
| `ys_mcp_content_undeclared_field` | 欄位名打錯或這個型別沒有這個欄位，看 `content-models-list` 的 schema |
| `ys_mcp_content_type_error`、`too_long`、`out_of_range`、`bad_image` | 值的型別、長度、範圍或媒體 ID 不對 |
| `ys_mcp_content_uid_not_found` | uid 過期（區塊改過）或被同一次前面的操作刪掉了（已刪除），重新 `content-get` |
| `ys_mcp_content_busy` | 同一篇正在被另一個請求寫入，稍等再重新 `content-get`、在新內容上重做 |
| `ys_mcp_masked_value` | 值裡有遮蔽字串（`[ys-mcp-masked…]`），那不是真正的值；給實際內容或不要改那個欄位 |
| `ys_mcp_content_backup_required` | `content-restore` 要給 `backup_id`（`content-get` 的 `backups`） |
| `ys_mcp_content_model_required` | 這個類型有多個模型，帶 `model` |
| `ys_mcp_content_unchanged` | 改完跟現在一樣，不用寫 |
| `ys_mcp_content_sanitize_dropped` | 這篇有模型不認得的區塊，清理會弄丟內容，YS MCP 不寫；請使用者到後台檢查 |
| `ys_mcp_post_locked` | 有人正在後台編輯這篇，等對方存檔離開 |
| `ys_mcp_content_render_failed` | 寫入後前台渲染出錯，通常已寫回原本的內容；訊息說內容已被別人改過、沒有寫回時，把備份編號告訴使用者，請他確認後再決定要不要 `content-restore` |

## ys-product-builder 的提醒

- Hero 系列（hero-split、hero-gallery、hero-full、hero-wide）的 `title` 可以用 `<br>`、`<strong>`、`<em>`、`<span class>`、`<sup>`、`<sub>`、`<wbr>`；其他標題欄位是純文字。`subtitle`、`desc`、`head_desc`、`content`、`outro`、FAQ 的 `a` 可以用一般段落 HTML。
- 顏色用 `#RRGGBB`；尺寸寫數字＋單位（`84px`、`2rem`）。
- `el` 是元素層樣式，鍵是欄位名（例：`head_title`；卡片第 1 個圖示是 `items__0__icon`）。
- 外掛的清理會丟掉它不認得的樣式鍵：`warnings` 出現「沒有要改，但模型的清理會連帶改到」時，請告訴使用者那些舊設定會被拿掉（在後台按儲存也會這樣）。
- 商品卡片欄位（`extras.values.card`）與系列設定（`extras.values.series`）只能看，要改請使用者到後台。
