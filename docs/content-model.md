# 結構化內容模型（YS MCP 0.3.0-beta.1）

給「把頁面內容存成 post meta 裡一串區塊」的建構器用（例：ys-product-builder 的 `_ys_pb_blocks`）。外掛用 PHP 宣告內容模型，YS MCP 就提供 content 工具包：AI 讀得到區塊與欄位定義，改的時候只收宣告過的欄位，寫前備份、讀回比對、需要時開核准單。

宣告只能用 PHP，不能透過指引或其他設定檔。兩種寫法：

- **註冊點（建議）**：在 `ys_mcp_register` 的 `content_models` 鍵宣告（見 `module-contract.md` §0）。內容跟下面的 filter 寫法完全一樣，另外會核對歸屬：`post_types` 要是自己註冊的類型或 `post`／`page`，`meta_key` 去掉開頭底線後要落在模組自己的前綴底下；不符的模型整個拒收、列在後台「模組註冊」分頁。模組停用時模型跟著消失。
- **filter（相容）**：`ys_mcp_content_models`，用法如下。同一個代稱、或同一個文章類型加同一個 meta，註冊點宣告的優先，filter 的那份不採用。

## 宣告

```php
add_filter( 'ys_mcp_content_models', function ( $models ) {
	$models['my-builder'] = [
		'label'          => '我的建構器',
		'description'    => '產品頁的區塊。',
		'post_types'     => [ 'my_product' ],
		'meta_key'       => '_my_blocks',
		'format'         => 'json',            // 或 'php-serialized'
		'keys'           => [ 'id' => 'uid', 'type' => 'type', 'data' => 'data', 'style' => 'style' ],
		'schema'         => [
			'hero' => [
				'label'  => 'Hero',
				'fields' => [
					'title' => [ 'type' => 'text', 'max' => 120 ],
					'body'  => 'richtext',
					'image' => 'image_id',
					'link'  => 'url',
					'items' => [ 'type' => 'list', 'max' => 8, 'items' => [ 'type' => 'object', 'fields' => [ 'label' => 'text', 'url' => 'url' ] ] ],
				],
			],
		],
		'style_schema'   => [ 'bg_color' => [ 'type' => 'text', 'pattern' => '/^#[0-9a-f]{6}$/i' ] ],
		'defaults'       => fn( string $type ) => 'hero' === $type ? [ 'data' => [ 'title' => '' ], 'style' => [] ] : [],
		'sanitize'       => fn( array $items, int $post_id ) => My_Builder::sanitize( $items ),
		'save'           => fn( int $post_id, array $items ) => My_Builder::save( $post_id, $items ),
		'render_preview' => fn( int $post_id, array $items ) => My_Builder::render( $post_id ),
	];
	return $models;
} );
```

| 鍵 | 必填 | 說明 |
|----|:---:|------|
| 陣列的鍵 | 是 | 模型代稱：小寫英數、底線、連字號，40 字內 |
| `post_types` | 是 | 文章類型。交易類型（訂單、優惠券、訂閱、YS CART）、不公開的類型（`public` 與 `publicly_queryable` 都是 false）、結構性核心類型（attachment、revision、wp_template…）、沒註冊的類型一律不收，列在 `content-models-list` 的 `blocked_post_types` |
| `meta_key` | 是 | 區塊存放的 post meta。不能是 `_wp_`、`_edit_`、`_ys_mcp_`、`ys_mcp_` 開頭或 `_thumbnail_id` |
| `format` | 是 | `json`（meta_value 是 JSON 字串）或 `php-serialized`（WordPress 存陣列的樣子）。寫回時格式照原樣，不會互換 |
| `keys` | 否 | 每個區塊的鍵名：`id`（持久 ID；空字串＝沒有）、`type`、`data`、`style`（空字串＝區塊沒有樣式）。預設 `id=''`、`type`、`data`、`style` |
| `schema` | 是 | 型別 => `{label, description, fields, style, insertable}`；可以是陣列或回傳陣列的 callable（第一次用到才呼叫）。`insertable=false`＝舊型別，只能改不能新增 |
| `style_schema` | 否 | 每個型別都能用的樣式欄位（型別自己的 `style` 再合併上去）；陣列或 callable |
| `defaults` | 否 | 新增區塊的預設值：`callable(string $type): {data, style}`，或 `[型別 => {data, style}]` |
| `sanitize` | 否 | `callable(array $items, int $post_id): array`，清理整份區塊。沒給就由 YS MCP 依 schema 清理改到的欄位 |
| `save` | 否 | `callable(int $post_id, array $items): true｜WP_Error`。沒給就用 `update_post_meta`（值先 `wp_slash`） |
| `render_preview` | 否 | `callable(int $post_id, array $items): string｜WP_Error`，寫入後跑一次。拋例外＝前台會壞，YS MCP 寫回原內容；回 WP_Error 只當警示 |
| `extras` | 否 | `callable(int $post_id): array`，content-get 唯讀附帶的資料（例：卡片欄位） |
| `id_generator` | 否 | `callable(): string`，新區塊的持久 ID（有 `keys.id` 才用）；沒給用 `b` 加 9 碼小寫英數 |
| `json_flags` | 否 | 固定 JSON 編碼旗標；沒給就照原值的寫法推（中文與斜線有沒有跳脫、有沒有縮排） |
| `labels` | 否 | 型別 => 給 AI 的補充說明（`content-models-list` 的 `hint`） |
| `label`、`description`、`source` | 否 | 顯示用 |

同一個文章類型加同一個 meta 只認第一個宣告的模型。一個類型可以有多個模型（不同 meta），這時工具要帶 `model`。

### 欄位定義

字串＝只給型別（`'title' => 'text'`）。陣列可用 `type`、`label`、`description`、`max`、`min`、`options`、`pattern`、`items`、`fields`、`values`、`key_pattern`。

| type | 收什麼 | 依 schema 清理（模型沒有 sanitize 時） |
|------|--------|------|
| `text` | 字串或數字；`max` 字數（預設 2000）、`pattern`（PCRE，含分隔符號；空字串不檢查） | `sanitize_text_field` |
| `richtext` | 字串；`max`（預設 50000） | `wp_kses_post` |
| `url` | 空字串、`/` 開頭的站內路徑、`#`、`?`、http(s)、mailto、tel | `esc_url_raw` |
| `image_id` | 非負整數；大於 0 時要是媒體庫的附件 | `absint` |
| `int` | 整數或整數字串；`min`、`max` | 轉整數並夾在範圍內 |
| `bool` | true、false、0、1、`'0'`、`'1'` | 轉布林 |
| `select` | `options` 裡的值（字串或整數） | 原樣 |
| `list` | 清單（JSON 陣列）；`max` 筆數（預設 100）；`items` 是每一筆的定義 | 逐筆清理 |
| `object` | 物件；`fields` 是子欄位，沒列的子鍵拒收 | 逐鍵清理 |
| `map` | 鍵是動態的物件；`key_pattern`（預設 `/^[a-z0-9_]{1,64}$/`）、`values` 是值的定義 | 逐值清理 |

不認得的 type 當 `text`。巢狀最多 6 層。

## 工具

| 工具 | 風險 | 權限 | 說明 |
|------|------|------|------|
| `content-models-list` | 讀 | `edit_posts` | 模型、型別、欄位定義（`compact=true` 只列欄位名） |
| `content-get` | 讀 | 這篇的 `edit_post`（跟 `post-get` 一樣） | 區塊（`index`、`uid`、`type`、`label`、`text_preview`、`data`、`style`）、`content_hash`、最近 5 份備份、唯讀附帶資料 |
| `content-update` | 寫 | 這篇的 `edit_post` | `post_id`、`expected_hash`、`ops`（最多 50 個） |
| `content-restore` | 寫 | 這篇的 `edit_post` | `post_id`、`expected_hash`、`backup_id`（必填，content-get 的 `backups` 列出可用的）；一律要核准 |

只有在至少一個模型有可用的文章類型時才註冊。預設組合：「唯讀」含 list、get；「內容編輯」「全部」含四個工具；「SEO」「商店管理」不含寫入。

### uid

模型有持久 ID 鍵就用它；沒有（或空白、重複）時依區塊內容推導：`h` 加 `md5(serialize(區塊))` 前 10 碼，相同內容依出現順序加 `-2`、`-3`。同一次呼叫裡新增的區塊（推導 uid 或新的持久 ID）一律避開這次出現過的 uid（含被刪的），跟被刪的區塊內容一模一樣也不會接手它的 uid。推導的 uid 在同一個 `content_hash` 底下是穩定的；區塊改過 uid 就變，寫入成功後用回傳的 `uids`。

### ops

依序套用；`uid` 一律指這次呼叫開始時就在的區塊（同一次新增的區塊不能被後面的操作引用；被前面刪掉的回「已刪除」，`ys_mcp_content_uid_not_found`）。

- `update`：`uid`＋`data` 及／或 `style`。給的鍵整個取代、`null`＝刪掉這個鍵；`object`、`map` 欄位再往下合併一層；`list` 要整份給。沒宣告的欄位、型別不符一律拒收。
- 任何操作給的值（`data`、`style`，含清單與巢狀物件裡）含遮蔽字串（`[ys-mcp-masked…]`，讀取時遮掉的秘密）一律拒收，回 `ys_mcp_masked_value`（核准前驗證就擋）。
- `insert`：`type`＋`data`／`style`（先套 `defaults`），位置用 `position`（0 起）、`after_uid`、`before_uid` 擇一，都不給＝最後。`insertable=false` 的型別不能新增。
- `move`：`uid`＋`position`（移動後的位置）、`after_uid` 或 `before_uid`。
- `delete`：`uid`。

### 寫入流程

1. 找文章與模型；交易類型與不公開類型一律當找不到；垃圾桶裡的不改。
2. 拿這篇這個模型的寫入鎖（見下）；3～8 都在鎖裡做。
3. 鎖裡重新讀：`expected_hash` 要等於目前 meta 原始字串的 md5（沒有這個 meta 時是 `md5('')`）。同一篇同一個 meta 有多列時拒絕。
4. 套用 ops，再清理（模型的 `sanitize`，或依 schema）。清理後塊數或型別順序變了＝會弄丟內容，不寫入。欄位被清理改掉、或沒動的區塊被連帶改到，列成警示。
5. 跟目前內容一樣就不寫（核准前驗證也直接回 `ys_mcp_content_unchanged`，不開沒有意義的核准單）。
6. 寫前備份（見下）；存不進去就不寫。
7. 寫入（`save` 或 `update_post_meta`），再從資料庫讀回比對；不符回 `ys_mcp_content_readback_mismatch`。有 `render_preview` 時跑渲染檢查；拋例外回 `ys_mcp_content_render_failed`。這兩種失敗都有條件寫回（見下）。
8. 成功才清舊備份、清這篇的頁面快取。回新的 `content_hash`、`uids`、`backup_id`、清理警示，已發佈的附 `view_url`，其他狀態附 `preview_url`（要登入；公開預覽用 `preview-link-create`）。

寫入鎖：`content-update`、`content-restore` 執行時用 MySQL／MariaDB 的 `GET_LOCK` 鎖這篇這個模型（鎖名 `ys_mcp_content_<站台雜湊>_<blog>_<post_id>_<model>`，站台雜湊取資料庫名與資料表前綴，同一台資料庫伺服器上的其他站不會互卡；超過 64 字改用 `ys_mcp_content_` 加整串的 md5），最多等 5 秒；拿不到回 `ys_mcp_content_busy`、不寫入（`GET_LOCK` 沒有回應時回 `ys_mcp_content_lock_failed`）。做完不管成功失敗都在 `finally` 放掉。同一個請求裡巢狀寫同一篇（例如模型的 `save` 回呼又呼叫 `content-update`）直接回 busy。這把鎖只協調經 YS MCP 的寫入；後台存檔不拿這把鎖，由下面的有條件寫回保護。

有條件寫回：讀回不符或渲染出錯時，目前的內容還是這次寫進去的那份才寫回原字串並丟掉這次的備份；目前已經是寫入前的樣子就只丟掉備份；都不是（寫入之後又被別人改過，例如後台存檔）就不蓋掉別人的修改、留著這次的備份，錯誤訊息附備份編號（可用 `content-restore` 指定它還原）。

編輯鎖：別人正在後台開著這篇時執行階段回 `ys_mcp_post_locked`（核准前的驗證與預覽不看鎖）。

### 核准

- `content-update`：文章不是草稿、待審（已發佈、排程、私密）時任何改動都要核准；ops 有 `delete` 時一律要核准。授權設「自動」也一樣（`approval_when`）。
- core 的 `post-update`：已發佈、排程、私密的文章改狀態（例如改回草稿）也一律要核准，避免「改回草稿（自動）→ 用 `content-update` 改草稿（自動）→ 再發佈（自動）」繞過上一條。
- `content-restore`：一律要核准；一定要給 `backup_id`（沒給時核准前驗證就回 `ys_mcp_content_backup_required`、不開單）。核准單只綁定輸入，不給 `backup_id` 時「最新的一份」在核准後可能換成別份，所以不接受。
- 核准單預覽：對象、模型、每個操作一列（更新列出每個欄位的改前 → 改後，每側截 160 字；刪除列紅色、附被刪區塊的內容摘要）、塊數變化；警示列出已發佈、清理會改到的地方。
- 核准單的雜湊包含 `expected_hash`：核准後內容被改過，重送會回 `content_changed`，要重新讀取、重新申請。

### 備份與還原

- 存在 YS MCP 自己的資料表 `{prefix}ys_mcp_backups`（資料表版本 7），**不放 wp_options**。不用修訂版本：WordPress 的修訂版本不含 post meta，有些類型（例如 `ys_product`）也沒開修訂版本。
- 每列：文章、模型、meta 名稱、寫入前的 meta_value 原始字串（`raw_value`）、原本有沒有這個 meta、代理、帳號、工具、時間、還原時間。
- 每篇每個模型留最新 20 份，超過 90 天的刪掉；只在寫入成功之後清（寫入失敗時原有的備份一份都不少），`content-restore` 清的時候不刪正在還原的那份；單份超過 4 MB 不存（也就不寫入）。文章刪掉後它的備份留到 90 天。
- `content-restore` 先把目前的內容另存一份，再寫回備份的原始字串：沒有 `save` 的模型經 `update_post_meta` 寫，讀回跟原字串不同時直接寫回原字串（逐位元組相同，回 `byte_identical`）；有 `save` 的模型經 `save` 寫、讀回比內容；備份當時沒有這個 meta 時＝刪掉 meta。還原也跑渲染檢查。
- 解除安裝且勾「刪除所有資料」時一起刪掉。

### 格式保持

- JSON：中文、斜線的跳脫方式與縮排照原值；空物件 `{}` 保留成物件（本來有鍵、改到變空的物件也存成 `{}`）。
- PHP 序列化：交給 `update_post_meta` 序列化（值先 `wp_slash`，反斜線不會被吃掉）；解碼不允許物件，存的資料有 PHP 物件時拒絕。
- 格式不符（宣告 json 卻存了序列化，或反過來）一律拒絕，不轉換。

## ys-product-builder（1.32.0 起自己註冊）

0.3.0-beta.1 起 YS MCP 不再內附 ys-product-builder 的轉接器（原本的 `src/Tools/Content/Adapters/YSProductBuilderAdapter.php` 已刪）。ys-product-builder 1.32.0 自己用註冊點宣告模型（外掛的 `includes/Integrations/YSMcpModule.php`），YS MCP 沒裝時那段程式不會執行。裝的是 1.31.0 以前的版本時，這個站沒有 `ys-product-builder` 內容模型（content 工具包不註冊），要升到 1.32.0。

- 模型代稱 `ys-product-builder`，文章類型 `ys_product`，meta `_ys_pb_blocks`，`php-serialized`，每塊 `{type, data, style}`，不存 id（builder.js 的 uid 存檔時就丟了）。

| 部分 | 做法（外掛 1.32.0） |
|------|------|
| 型別、名稱、說明、欄位名 | 外掛的 `BuilderMetabox::block_schema()` |
| 欄位型別、上限、選項 | 外掛的 `YSMcpModule` 依 `sanitize_blocks`、`sanitize_nested` 與 builder.js 寫成；另補 builder.js 有、block_schema 沒列的欄位（imgtext 系列的 `buttons`） |
| `style_schema` | 外掛 `BuilderMetabox` 的樣式白名單常數（`sanitize_blocks` 用的同一份） |
| `defaults` | 外掛的 `YSMcpModule` 依 builder.js 的 defaultData、defaultStyle 寫成，要跟 builder.js 同步 |
| `sanitize` | 外掛的 `BuilderMetabox::sanitize_blocks()` |
| `save` | 外掛的 `BuilderMetabox::store_blocks()`：確認是 `ys_product` 後 `update_post_meta`，值先 `wp_slash`（反斜線不會被吃掉） |
| `render_preview` | 外掛的 `Frontend\BlockRenderer::render_all()` |
| `extras` | 唯讀附帶 `CardMetabox::FIELDS` 的 `_ys_card_*` 與系列設定（`_ys_is_series`、`_ys_parent_series`、`_ys_series_cat`），content 工具不改這些 |

注意：

- `sanitize_blocks` 會丟掉不認得的區塊型別與樣式鍵，任何一次寫入都對整篇套用（跟後台按儲存一樣）。渲染器有讀、但清理會丟掉的樣式鍵（`overlay_color`、`overlay_opacity`、`bg_overlay_gradient`、`bg_overlay_angle`）不能經 MCP 設定；已經存在的會在下一次寫入時被拿掉，核准單與回傳會列成「沒有要改，但模型的清理會連帶改到」的警示。這篇有外掛不認得的型別時，清理會少掉區塊，YS MCP 拒絕寫入。
- `imgtext`（舊型別）只能改、不能新增。
- 寫入不更新文章的 `post_modified`（外掛的 REST 存檔也不更新）。

## 限制

- 唯讀守門只擋經過 `$wpdb` 的寫入；模型的 `sanitize`、`defaults`、`schema` 回呼在核准前的驗證與預覽裡也會被呼叫，請不要在裡面寫資料。
- JSON 裡鍵是 `"0"`、`"1"` 這種連續數字的物件，解碼後跟清單分不出來，寫回會變成 JSON 陣列。
- 沒有持久 ID 的模型，兩個 AI 同時改不同區塊時，後到的會因為 `expected_hash` 不符被擋，要重新讀取。
