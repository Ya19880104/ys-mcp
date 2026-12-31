# YS 自家元件操作指引（舊版，已由「自建模組」取代）

## 先看這裡

v0.2 起，**自建模組工具包（`module-*`）取代這包**：它會自動找出這個站自己寫的所有模組（不只 ys- 開頭的外掛，還有作者是 YANGSHEEP、網址指向自家網域的外掛與子主題），
並且能讀模組設定、經核准改設定、唯讀查模組資料表。請改讀指引 `modules` 與 `site-modules`（這個站的模組手冊），工具用：

| 舊工具（這包） | 新工具（自建模組包） |
|---|---|
| `ys-components-list` | `module-list` |
| `ys-components-blocks-list`、`post-types-list`、`shortcodes-list`、`patterns-list` | `module-profile`（sections 選段） |
| `ys-components-block-get` | `module-block-get` |
| `ys-components-block-usages` | `module-block-example`（多了外層容器、子區塊結構、屬性出現率） |
| `ys-components-plugin-files` | `module-files` |

這包保留給 0.1 的授權相容，全部唯讀；只有 ys- 開頭的外掛。下面是舊工具的用法。

## 組頁流程（舊工具）

1. `ys-components-list`：這站有哪些自家外掛、各有多少元件。
2. `ys-components-blocks-list`：有哪些區塊、哪些是動態區塊、能放在哪些區塊裡。
3. 對要用的區塊呼叫 `ys-components-block-get`：看屬性定義（block.json）、`markup_skeleton`、外掛提供的說明（`docs`）、版型屬性在站上用過的值（`kind_like`）。
4. `ys-components-block-usages`：看站上真實寫法（依版型分組，每組附範例）。
5. **照抄結構、換內容**，用頁面寫入工具存成草稿，把預覽網址給使用者看。
6. 自建模組的區塊（module-list 列得到的）在 `block-insert`／`block-update` 會加嚴：沒宣告、站上也沒用過的屬性拒收；
   陣列屬性裡模組沒宣告的欄位、物件屬性（例 `x`）裡沒宣告的子鍵拒收（「這個欄位區塊不認得，不會生效」，見 guide modules）；
   `post-create`、`post-update` 的 `content` 也一樣整篇檢查。

## 區塊語法

- 動態區塊（HTML 由外掛產生）寫自閉合註解加屬性就好，不用寫內部 HTML：
  `<!-- wp:ys-acme/sec {"kind":"…","title":"…","items":[{…}]} /-->`
- 有內層區塊的：`<!-- wp:ns/x {…} -->…內層區塊…<!-- /wp:ns/x -->`
- JSON 規則：雙引號；`--` 寫成 `\u002d\u002d`；`<`、`>` 寫成 `\u003c`、`\u003e`；中文可以直接寫。
- 陣列屬性（items、points、paras 之類）照用例的物件欄位寫，物件屬性（x 之類）照用例的子鍵寫，**不要多加欄位、子鍵，不要自創屬性**。
- 同一外掛可能有不同時期的寫法；以 block.json 與站上實際用例為準。

## 一個區塊多種版型

有些區塊用一個屬性（例 `kind`、`variant`、`layout`）切換很多種版型，block.json 不會列出有哪些值。先看 `block-get` 的 `docs` 與 `kind_like`，**選站上已經用過的值最保險**；每種版型要的欄位照 `block-usages` 該組的範例。

## 短代碼

用 `core/shortcode` 區塊包起來：`<!-- wp:shortcode -->[tag attr="…"]<!-- /wp:shortcode -->`。屬性以 `ys-components-shortcodes-list` 回的為準（它是從原始碼找的，找不到時是 null，就看外掛說明或問使用者）。

## 自訂內容類型

新增或修改這些內容（例 最新消息、知識文章、FAQ）用核心包的文章工具；`show_in_rest` 是 false 的類型也能用。分類項目用核心包的分類工具。

## 外掛說明文件

`ys-components-plugin-files`（要管理員權限）可列出、讀取外掛裡的 .md、.txt、.json 說明。只能讀，不能改。

## 不要做

- 不要寫 Unicode 私用區字元（U+E000–U+F8FF；有些外掛的編輯模式會在文字前後加這種記號，從編輯器複製來的內容要先去掉）。
- 不要寫 `style=`、自創屬性。
- **不要改外掛檔案**，也不要叫使用者去改；需要新的區塊或版型，請使用者找開發者。
