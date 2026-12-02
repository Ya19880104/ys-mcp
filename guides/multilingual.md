# 多語（TranslatePress）操作指引

## 先記住五件事

1. 先呼叫 `multilingual-languages-list`：有哪些語言、預設語言是哪個、哪些模組開著、AI 供應商是誰、有沒有會自動計費的設定（看 `warnings`）。
2. 語言代碼大小寫要完全一致（`zh_TW`、`en_US`、`ja`），不要自己轉小寫。
3. TranslatePress 的「字串」是從頁面抽出的片段，同一段文字在多頁共用同一筆；改一筆會影響所有用到它的頁面（看 `shared_by_posts`）。
4. 寫入一律帶「目前值」（`expected_translated`、`expected_mode`／`expected_list`、`expected`），不符就不寫，請重讀後再決定。
5. AI 翻譯會花 API 費用：先估價、告訴使用者、再送核准；一次一頁一語言。

## TranslatePress 的字串從哪來

- 只有在有人用某個語言瀏覽頁面時，TranslatePress 才會把那頁的文字抓進資料庫。
- 新頁、或剛改過原文的頁面，`multilingual-post-strings-get` 會回 `discovered: false` 或少字串 → 先 `multilingual-post-discover`。
- `post-discover` 只支援已發佈的頁面；TranslatePress 自動翻譯開著時會拒絕（瀏覽會觸發 TranslatePress 的計費翻譯）。
- 外掛與主題的介面文字（按鈕、表單標籤）不在這些工具的範圍。

## 人工改譯文

1. `multilingual-post-strings-get`（`post_id`、`language`，可加 `status: [0]` 只看未翻譯）。
2. 準備譯文；保留原文裡的 HTML 標籤與換行。
3. `multilingual-translations-update`：每筆帶 `original_id`、`translated`、`expected_translated`（剛讀到的 `translated`，未翻譯填空字串）。
   - 使用者確認過的譯文才帶 `reviewed: true`（寫成「人工審過」）；你自己翻的不要帶（寫成「機器翻譯」）。
   - `translated` 空字串＝清掉譯文。
4. 回覆有 `warning`（共用字串）或 `skipped_conflicts`（別人剛改過）時，告訴使用者。

## AI 翻一整頁

1. `multilingual-ai-translate-estimate`（`post_id`、`language`）：回傳要翻幾筆（`strings`）、幾個字元、供應商與模型。不花錢。
2. 把筆數、字元數、供應商告訴使用者，等使用者同意。
3. `multilingual-ai-translate-post`：參數和估價相同，加 `expected_strings`（估價的 `strings`）。這個工具一律要網站管理員核准：第一次呼叫會回核准單號，請使用者到後台核准，核准後用完全相同的參數加 `_ys_approval_id` 再呼叫一次。
4. 執行時字串數超過核准時的 110% 會停下（`estimate_exceeded`）：重新估價、送新的核准。
5. 預設只翻未翻譯（`only_status: [0]`）；人工審過的字串永遠不會被 AI 覆寫。AI 譯文都標成「機器翻譯」，請提醒使用者校對。
6. 不想動到也用在其他頁面的字串，帶 `include_shared: false`。

## 隱藏某頁的某語言版本

1. `multilingual-post-visibility-get`：看 `mode`、`list`、各語言 `hidden`，以及 `expected`。
2. `multilingual-post-visibility-set`：
   - `inherit`：跟隨內容類型的設定。
   - `all`：所有語言都顯示（蓋過類型設定）。
   - `exclude` + `list`：在列出的語言隱藏。
   - `include` + `list`：只在列出的語言顯示。
   - 帶 `expected_mode`、`expected_list`（從 get 的 `expected` 複製）。
3. 被隱藏的語言版本：列表不出現，直接開網址會被重導（通常 302）。可以隨時改回。
4. 有人正在編輯器編輯這篇時會拒絕（`post_locked`）：請使用者關掉編輯畫面再試。

## 整個內容類型的語言規則（要核准）

- `multilingual-type-rules-set` 會讓整批內容在某語言消失（例如所有文章在英文版不見），對 SEO 影響大，預設要管理員核准。
- 先用 `multilingual-languages-list` 的 `content_types` 取得目前值，放進 `expected`（只放要改的項目）。
- 全站的重導方式（301／302／404、導到上層）只能在後台改。

## slug（網址代稱）

- `multilingual-slug-get` 讀各語言的 slug 與完整網址（只有 slug 翻譯功能開著時才有這個工具）。
- 這一版沒有改 slug 的工具：請使用者在文章編輯畫面的「翻譯 slug」欄位改，並提醒舊網址會失效。

## 改了原文之後

TranslatePress 以原文比對譯文。用其他工具改了頁面內容（GreenShift、Elementor、商品描述）之後，改過的段落會變回「未翻譯」：

1. `multilingual-post-discover` 重新偵測。
2. `multilingual-post-strings-get` 加 `status: [0]` 檢查還沒翻的字串。

## 常見回覆與處理

| 代碼 | 意思 | 怎麼做 |
|---|---|---|
| `not_discovered` | 這頁還沒被偵測過 | 先 `multilingual-post-discover` |
| `dictionary_table_missing` | 這個語言的翻譯資料表還沒建 | 請使用者到「設定 → TranslatePress」按一次儲存 |
| `language_not_published` | 語言代碼不在清單或大小寫不對 | 用 `languages-list` 回傳的代碼 |
| `translation_conflict`（`skipped_conflicts`） | 目前譯文和你帶的不同 | 重讀後再決定，不要直接蓋掉 |
| `visibility_conflict`、`type_rules_conflict` | 設定剛被改過 | 重讀後再送 |
| `tp_auto_translation_on` | TranslatePress 自動翻譯開著 | 請使用者先關，或改用 AI 翻譯工具（有估價與核准） |
| `estimate_exceeded` | 字串比核准時多 | 重新估價、送新的核准 |
| `approval_pending`（核准單號） | 等管理員核准 | 告訴使用者到後台核准，核准後原參數加 `_ys_approval_id` 重送 |
| `post_locked` | 有人正在編輯這篇 | 請對方離開編輯畫面再試 |

## 不要做

- 不要自己猜 `original_id`；一律從 `post-strings-get` 或 `strings-search` 取得。
- 不要一次送整站；AI 翻譯一次一頁一語言。
- 不要把「機器翻譯」說成「已審過」。
- 不要在使用者沒同意前呼叫 `multilingual-ai-translate-post`。
