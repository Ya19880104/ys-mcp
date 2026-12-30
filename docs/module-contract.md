# 自建模組的操作規範（給模組開發者）

YS MCP 讓 AI 讀得到、看得懂站上的自建模組（區塊、短代碼、文章類型、REST、option、資料表、後台頁），
也能用模組區塊組頁、經核准改模組設定的葉節點。**但 YS MCP 沒有任何資料表寫入工具**：
模組自己的資料（行程、梯次、名單…）要讓 AI 改，請模組自己提供操作入口。這份文件說明怎麼讓 YS MCP 認得你的模組、怎麼提供操作入口。

YS MCP 認得模組的方式有兩種，**內部開發的模組請用第一種**：

1. **註冊點 `ys_mcp_register`**（0.3.0-beta.1，見第 0 節）：模組自己宣告文章類型、內容模型、option、資料表、ability 與說明，
   YS MCP 逐項核對歸屬後採用，不用靠偵測去猜。
2. **自動偵測＋filter**（相容做法，見第 5 節）：沒註冊的模組照舊依代稱 `ys-` 開頭、作者 YANGSHEEP、自家網域、子主題、
   模組白名單偵測，用 `ys_mcp_module_profile`、`ys_mcp_content_models`、`ys_mcp_open_post_types` 補說明。

YS CART、YS MENU、YS CACHE、YS MCP、YS Plugin Hub 是內建產品，有自己的工具包，不走註冊點（註冊會被拒收）。

讓 AI 改模組資料的操作入口有兩種，建議第一種：

1. **Abilities API**（WordPress 6.9 起）：`wp_register_ability()` 註冊操作。YS MCP 會把它歸在模組名下，管理員在 YS MCP 代理頁的
   「自建模組：模組名稱（代稱）」群組裡逐一授權；AI 用 MCP 工具名 `<命名空間>__<動作>` 呼叫。
2. **REST 路由**：管理員在代理頁「REST 路由授權」授權方法＋路由前綴，AI 用 `rest-request` 呼叫。沒有專屬工具的讀回比對與核准預覽。

## 0. 註冊點 `ys_mcp_register`（0.3.0-beta.1）

### 0.1 怎麼註冊

```php
<?php
// ys-booking/includes/Integrations/YSMcpModule.php（從主檔或 Plugin 類別掛上）：
//     add_action( 'ys_mcp_register', [ YSMcpModule::class, 'register' ] );
// 沒裝 YS MCP 時這個 action 不會被觸發，這段程式不會執行，不用另外判斷。

final class YSMcpModule {

	public static function register( $registrar ): void {
		$registrar->module(
			'ys-booking',                        // 要等於外掛資料夾名
			[
				'contract'       => 1,              // 必填
				'name'           => '線上預約',
				'description'    => '門市預約與時段管理。',
				'prefixes'       => [ 'ys_bk' ],    // 選填：代稱（ys_booking）以外的前綴
				'post_types'     => [ 'ys_bk_case' ],
				'content_models' => [
					'ys-booking-layout' => [
						'label'      => '預約頁版面',
						'post_types' => [ 'page' ],
						'meta_key'   => '_ys_bk_blocks',
						'format'     => 'json',
						'keys'       => [ 'id' => 'uid', 'type' => 'type', 'data' => 'data' ],
						'schema'     => [ 'notice' => [ 'label' => '公告', 'fields' => [ 'text' => [ 'type' => 'text', 'max' => 200 ] ] ] ],
					],
				],
				'options'        => [
					'ys_bk_settings' => [
						'writable'    => true,
						'description' => '預約規則',
						'schema'      => [
							'type'       => 'object',
							'properties' => [
								'days_ahead' => [ 'type' => 'integer' ],
								'notice'     => [ 'type' => 'string' ],
							],
						],
					],
					'ys_bk_api_key'  => [ 'writable' => false ],
				],
				'tables'         => [
					'ys_bk_slots' => [
						'columns'     => [ 'id', 'slot_date', 'capacity', 'booked', 'contact_name' ],
						'pii'         => [ 'contact_name' ],
						'description' => '每天的時段與名額',
					],
				],
				'closed_tables'  => [ 'ys_bk_health_notes' ], // 1.7.0，選填：任何情況都不給 AI 查的表
				'abilities'      => [
					'ys-booking/slot-list'   => [],
					'ys-booking/slot-update' => [ 'approval' => 'approval' ],
					'ys-booking/slot-delete' => [ 'approval' => 'always' ],
				],
				'class_prefixes' => [ 'bk-' ],       // 0.3.0-beta.5：前台類別不是身分前綴（ys-booking-、ys-bk-）開頭時，宣告自己的類別前綴
				// 0.3.0-beta.6：宣告了 class_prefixes 或 style_classes，bk-、ys-booking-、ys-bk- 就保留給這個模組（見 0.3「保留前綴」）
				'style_classes'  => [                // 0.3.0-beta.4：模組前台 CSS 裡的設計類別（樣式寫在模組自己的 .css）
					'ys-bk-cards' => [
						'description' => '預約方案卡片的外框（格線排列）',
						'group'       => 'card',
						'modifiers'   => [ 'ys-bk-cards--two', 'ys-bk-cards--three' ],
					],
					'ys-bk-card'  => [
						'description' => '一張方案卡片',
						'group'       => 'card',
						'parent'      => 'ys-bk-cards',
						'example'     => '<!-- wp:greenshift-blocks/element {"tag":"div","className":"ys-bk-card"} --><div class="ys-bk-card">…</div><!-- /wp:greenshift-blocks/element -->',
					],
					'bk-badge'    => [               // 用上面 class_prefixes 宣告的 bk-（模組 .css 裡要有 .bk-…）
						'description' => '方案卡片角落的標籤',
						'group'       => 'card',
						'modifiers'   => [ 'bk-badge--hot' ],
					],
				],
				'summary'        => '預約模組：時段、名額與預約頁版面。',
				'docs'           => "# 線上預約\n改名額請用 ys-booking__slot-update。",
			]
		);
	}
}
```

`$registrar->module()` 回 `true`＝收下（收下不代表每一項都採用，被拒收的項目與原因在後台「MCP 系統設定 → 模組註冊」）；
`false`＝整筆不收（原因在同一頁的「註冊問題」）。`$registrar->contract()` 回 YS MCP 支援的契約版本。

### 0.2 鍵

| 鍵 | 型別 | 意思與規則 |
|---|---|---|
| `contract` | 整數（必填） | 契約版本，目前支援 `1`。沒寫、寫字串或寫更新的版本，整筆不收。 |
| `name`、`description` | 字串 | 後台、`module-list`、`module-profile` 顯示的名稱與說明（上限 100、500 字；超過只收前段，見下面「文字上限」）。 |
| `prefixes` | 字串陣列 | 代稱與 Text Domain（正規化成小寫底線，例 `ys-booking` → `ys_booking`）是身分前綴，自動算；這裡補其他前綴（最多 10 個、4～64 字、字母開頭）。補的前綴要是**自己原始碼定義的識別字**的開頭 1～4 段（見 0.3「前綴」）：例 `define( 'YS_BK_VERSION', … )` → `ys_bk`。 |
| `post_types` | 字串陣列 | 開放給 YS MCP 文章工具的不公開類型（最多 20 個）。取代 `ys_mcp_module_profile` 的 `open_post_types`。 |
| `content_models` | 模型代稱 => 宣告 | 結構化內容模型，宣告格式同 `ys_mcp_content_models`（見 `docs/content-model.md`）；最多 20 個。 |
| `options` | option 名稱 => `{ writable, schema, description }` | `module-options-get` 只列這裡宣告而且存在的設定；可改的才給 `module-option-patch` 改（最多 100 個）。 |
| `tables` | 資料表名（不含資料表前綴）=> `{ columns, pii, description }` | `module-table-describe`／`module-table-query` 只查這裡宣告的表；`columns` 是欄位白名單（不寫＝全部）、`pii` 是要當個資遮蔽的欄位（最多 30 張）。 |
| `closed_tables` | 資料表名的字串陣列（不含資料表前綴） | 1.7.0。永不開放的表：任何情況都不給 AI 查，模組停用、移除、註冊出錯之後也一樣，別的模組也查不到（最多 100 張，見 0.3「註冊沒有生效」）。要用自己的前綴開頭；表還沒建立也收。同一張也寫在 `tables` 時以不開放為準，記在「被拒收的項目」。 |
| `abilities` | ability 名稱 => `{ approval }` | 認領自己用 `wp_register_ability` 註冊的工具（最多 100 個）；`approval`：`always`、`approval`、`auto`。 |
| `style_classes` | 類別名 => `{ description, group, parent, modifiers, example }` | 0.3.0-beta.4。模組前台 CSS 裡的設計類別（最多 300 個），GreenShift 工具當成可用類別：`classes-list` 列成 `source: module`（唯讀、不附 CSS 值）、`markup-validate` 與寫入工具不報 `unknown_class`、`class-upsert` 不准建同名的全域類別。類別名格式 `^[a-z][a-z0-9_-]{0,80}$`（BEM 的 `--`、`__` 可以用）。`description` 必填（純文字 500 字）；`group` 選填（純文字分組名，例 `card`、`title`、`卡片`，40 字）；`parent` 選填（要搭配的外層類別名）；`modifiers` 選填（修飾類別名的陣列，每個類別最多 20 個）；`example` 選填（一段區塊標記範例，2000 字）。其他欄位不收（樣式寫在模組自己的 CSS）。類別名、`parent`、`modifiers` 可以用自己的樣式前綴或通過核對的 `class_prefixes` 開頭（0.3.0-beta.5）。宣告了（非空陣列）就保留自己的前綴（0.3.0-beta.6，見 0.3「保留前綴」）。 |
| `class_prefixes` | 字串陣列 | 0.3.0-beta.5。前台類別不是身分前綴開頭的模組（例 `acme-hero`、`bk-badge`）宣告自己的類別前綴，最多 5 個，格式 `^[a-z][a-z0-9]{1,30}-$`（小寫英數、字母開頭、2～31 字，最後接一個連字號，中間不能再有連字號；例 `acme-`）。要過 0.3「類別前綴」的四項核對才採用；採用後 `style_classes` 的類別名與 `modifiers` 可以用這個開頭。宣告了（非空陣列）就保留自己的前綴，不帶 `style_classes` 也一樣（0.3.0-beta.6，見 0.3「保留前綴」）。 |
| `fields` | 群組代稱 => 宣告 | 1.4.0。開放給欄位層工具（`fields-schema`／`fields-get`／`fields-update`）的自訂欄位，可附「輸入欄位」與計算（`compute`），最多 20 組。格式與規則見 0.6。 |
| `summary`、`docs`、`option_docs`、`table_docs` | 字串 | 給 AI 的說明，同 `ys_mcp_module_profile`（上限 2000、20000、4000、4000 字）。 |
| `block_docs`、`examples`、`operations` | 陣列 | 同 `ys_mcp_module_profile` 的格式（`block_docs` 最多 100 個、每個 8000 字；`examples` 最多 20 個，`title` 200、`description` 1000、`markup` 20000 字；`operations` 最多 40 個，`ability`／`route` 191、`description` 2000 字）。 |

不認得的鍵不採用，記在「註冊問題」（`unknown_key`），其他鍵照收。外掛或主題根目錄的 `ys-mcp-skills/` 照樣自動讀（第 8 節）。

**文字上限**（0.3.0-beta.2）：字串超過上限照樣只收前段、陣列超過個數只收前面幾個，另外在後台「註冊問題」表記一筆提醒 `truncated`
（寫出是哪個欄位、原本多長、上限多少；不算錯誤、註冊照收、同一請求不重複記）。會記的欄位：`name`（100）、`description`（500）、
`options.<名稱>.description`、`tables.<表名>.description`（各 500）、內容模型的 `label`（80）、`description`（1000）、`labels.<類型>`（1000）、
陣列 schema 每個類型的 `label`（80）與 `description`（500）、`style_classes.<類別名>.description`（500）、`.group`（40）、`.example`（2000），
以及上表的說明類鍵。長的說明請寫成 `ys-mcp-skills/` 裡的檔案（第 8 節）。

**純文字、角括號照收**（0.3.0-beta.2）：`name`、`description`、`options`／`tables` 的 `description` 與說明類鍵存的是純文字，不拿掉
`<…>`：說明裡的 `<slug>`、`<post_id>` 這類預留位置原樣給 AI（0.3.0-beta.1 的 `name`、`description`、`options`／`tables` 的 `description`
會被當 HTML 標籤拿掉）。後台輸出一律跳脫、工具回應是 JSON 字串，寫 `<script>` 也只會當文字顯示、不會執行。

### 0.3 規則

**時機**：YS MCP 在 `wp_loaded` 之後、第一次需要模組資訊時（模組偵測、內容模型、工具歸屬）收集一次，同一個請求不再收。
每個回呼各自包 try/catch，拋出例外只記錄、不影響別的模組；例外訊息裡的主機絕對路徑換成相對路徑（`plugins/…`、`mu-plugins/…`、
`themes/…`，其他在 WordPress 底下或 WordPress 以外的絕對路徑、`file:///…` 與 `file://主機/…`、UNC 路徑（`\\server\share\…`、`//server/share/…`）
換成 `…/檔名`）再記。收集時 `did_action( 'ys_mcp_register' )`、`doing_action()` 照常回報。
把 `$registrar` 存起來、收集結束後才呼叫 `module()` 會被拒收（`late`）。
回呼裡問到模組資訊（例：呼叫 `wp_has_ability()` 觸發 Abilities API 初始化）時，那時算出的模組清單、內容模型、文章類型判斷與核對結果
只當下用、不快取（後面的模組還沒註冊）；收集結束時清掉，下次用到照完整的註冊重算。

**身分**：YS MCP 看呼叫 `module()` 的檔案在哪裡判斷是誰在註冊，不信任自報：

- 外掛資料夾 → 代稱＝資料夾名；單檔外掛 → 檔名去掉 `.php`；
- mu-plugins 根目錄的檔案 → 檔名；mu-plugins 子資料夾 → 子資料夾名；
- 目前佈景（子主題）的資料夾 → `theme-<stylesheet>`；父主題與其他位置看不出歸屬，不收（`owner_unknown`）。
- 外掛資料夾是符號連結時，PHP 回報的檔名是真實路徑；YS MCP 用核心的 `$wp_plugin_paths`（啟用中的外掛才有）對回外掛資料夾。
  mu-plugins 根目錄裡的符號連結（檔案或子資料夾）與目前佈景資料夾也一樣對回（YS MCP 自己看連結指向哪裡，每個請求看一次）。

每個身分有完整 id：`plugin:<資料夾>/`、`plugin:<檔名>.php`（單檔外掛）、`mu:<代稱>`（mu-plugins 根目錄檔案與同名子資料夾算同一個）、
`theme:<stylesheet>`。核對歸屬（文章類型、ability 回呼、模組清單）一律比完整 id，不只比代稱。

代稱要等於判斷出來的代稱（`slug_mismatch`）；內建產品（`ys-mcp`、`ys-cart`、`ys-cart-*`、`ys-admin-menu`、`ys-admin-cache`、
`ys-plugin-hub`、`ys-plugin-hub-client`、`ys-plugin-products`）不收（`builtin`）；站上有同代稱、但身分不同的外掛資料夾、單檔外掛、
mu-plugin 或佈景（不管有沒有外掛標頭）時分不清是誰，整筆不收（`slug_collision`，請改資料夾或檔名）；同一個代稱只收第一次（`duplicate`）。
身分 id 是小寫；大小寫敏感的檔案系統上有只差大小寫的資料夾或檔案（例 `My-Plugin` 與 `my-plugin`）時，每個變體算不同身分、一樣是撞名，兩邊都不收。

**宣告不等於授權**：代理一樣要在「全站連線」或「連線 AI 助理」逐項授權；寫入一樣照核准規則；`module-option-patch` 永遠要核准。

**存取政策的權限上限**：代理綁的帳號還要過「存取政策」的權限上限（角色或個人設定）。新加入的角色與使用者，上限預設是「唯讀」；
模組的 ability 對 YS MCP 是第三方工具，只讀的（`annotations.readonly: true`）算在「唯讀」裡，寫入的不在唯讀、內容編輯、SEO、
商店管理任何一個預設組合裡（除非用 `ys_mcp_tool_family` filter 歸類），只有「全部」或逐一勾選才涵蓋。要讓編輯等非管理員帳號用
模組的寫入工具，管理員要到「YS 工具箱 → MCP 系統設定 → 存取政策」按該角色的「編輯上限」，手動勾選那幾支工具；沒加的話代理在
`tools/list` 看不到，直接呼叫回「超出這個連線綁定帳號的權限上限」（稽核拒絕碼 `policy_tool_denied`）。管理員角色的預設上限是「全部」。

**歸屬核對**（不通過的那一項拒收，記原因）：

| 項目 | 條件 |
|---|---|
| 前綴 | 代稱與 Text Domain 以外的前綴，要是這個模組自己原始碼（YS MCP 靜態掃描讀的檔案）定義的識別字開頭 1～4 段、4 字以上：`define()` 的常數名、`class`／`interface`／`trait`／`enum` 名稱（另把駝峰拆成底線）、行首的 `function` 名稱；讀別人的 option 字串、類別方法名不算。另外不能太廣（`ys`、`wp`、`woocommerce`、`ys_mcp`、`ys_cart`… 等通用字）、不能落在 YS MCP 的 option 保護清單裡、不能等於或蓋到 WordPress 核心 option（例 `nav_menu` 會蓋到 `nav_menu_options`、`sticky` 會蓋到 `sticky_posts`）、不能落在核心 option 家族（`widget_`、`theme_mods_`、`recovery_`、`permalink_`…，`YSModuleCoreNames`）、不能等於或落在別人的識別字底下（產品型外掛的識別字、已安裝外掛的代稱與 Text Domain、已安裝外掛與 mu-plugin 主檔定義的常數前綴與類別名第一段、常見第三方前綴（`wpseo`、`wpforms`、`gf`、`actionscheduler`、`wc`…）、目前佈景、其他偵測到的模組、其他註冊的代稱與宣告的前綴）。兩個模組宣告同一個前綴，兩邊都拒收。同一外掛的停用副本（停用中、主檔定義的常數與類別前綴跟自己完全相同、Text Domain 相同，例 `ys-product-builder-old` 放著舊版）的主檔識別字與 Text Domain 不算別人的（資料夾代稱照算），後台「註冊問題」表記一筆提醒 `inactive_copy`（不算錯誤、註冊照收；用不到請刪掉副本，啟用副本前先停用其中一個）。 |
| 名稱歸屬 | option、資料表、meta（去掉開頭底線）、ability 命名空間要用自己的前綴開頭，而且別人的識別字沒有更長（更具體）的符合。 |
| `post_types` | 要是這個模組自己用 `register_post_type` 註冊的（YS MCP 在 `registered_post_type` 時記下呼叫的檔案）、`public` 與 `publicly_queryable` 都是 false、不是交易類型。公開的類型本來就開放，宣告會被拒收。 |
| `content_models` | meta_key 要是自己的前綴；`post_types` 只能是自己註冊的類型或 `post`、`page`（別人的逐一拒收，一個都不剩就整個模型拒收）；模型代稱已經由先註冊的模組用掉就拒收。格式照 `YSContentModels::normalize()` 清理。 |
| `options` | 名稱格式、自己的前綴、不是 WordPress 核心 option（完整名稱或核心家族底下）、不在 YS MCP 保護清單（整個拒收，連讀都不行）。`writable: true` 要附 `type: object`、有 `properties` 的 schema；沒附、名稱像金鑰／密碼／token、或模組是產品型外掛時，降為唯讀並記原因。 |
| `tables` | 自己的前綴、資料表存在、不是 WordPress 核心表、不是 `ys_mcp_` 開頭；`columns`、`pii` 只收真的欄位；產品型外掛的表不收。 |
| `abilities` | 名稱格式 `命名空間/名稱`、不是 `ys-mcp/`、命名空間是自己的前綴、已經註冊、`execute_callback` 定義在自己的資料夾裡。 |
| `style_classes` | 類別名、`modifiers`、`parent` 都要用自己的前綴開頭：身分前綴與宣告的前綴，底線換成連字號、後面接 `-`（例 `ys_bk` → `ys-bk-`、`acme` → `acme-`），而且別人的識別字沒有更長的符合；或用通過核對的 `class_prefixes` 開頭（0.3.0-beta.5；這種名稱不再比識別字，類別前綴核對時已經看過站上別的外掛與佈景的 `.css`）；不能用保留開頭 `gs-`、`gs_`、`gspb`、`gsbp-`（GreenShift）、`wp-`、`has-`、`is-`、`align`（WordPress）、`ct-`（Blocksy）；不能是先註冊的模組宣告過的類別或修飾類別（先註冊的優先）。不通過的類別整個拒收；`group`、`parent`、`modifiers` 裡錯的、`example` 型別錯的只拒收那一欄或那一個。另外看模組資料夾裡的 `.css` 檔（略過 `vendor`、`node_modules`、`tests`、隱藏資料夾與符號連結；最多 200 檔、6 層、單檔 2 MB、合計 8 MB）有沒有出現 `.類別名`：找不到的在「註冊問題」記一筆提醒 `css_missing`（不算錯誤、照收；樣式寫在 PHP 輸出或主題裡可以不管）。檢查結果存在快取表 12 小時，模組版本、主檔修改時間或宣告的類別變了就重看，不是每個請求都掃。 |
| `class_prefixes` | 0.3.0-beta.5。每個前綴依序核對，有一項不過就拒收那一個（原因寫在後台「模組註冊」明細），其他照收：<br>1 **本身**：格式（見 0.2）；不能用保留開頭（同 `style_classes`：`gs-`、`gs_`、`gspb`、`gsbp-`、`wp-`、`has-`、`is-`、`align`、`ct-`）；不能是工具類或框架前綴（下面「工具類前綴排除清單」）；跟自己的樣式前綴相同（例 `ys-bk-`）不用宣告、拒收。<br>2 **別的模組沒用**：先註冊的模組已經採用的類別前綴（先註冊的優先；只算通過核對的）、其他註冊的樣式前綴（代稱與 Text Domain 推出來的，例 `ys-booking-`；0.3.0-beta.6 起也算它宣告的 `prefixes` 推出來的，例宣告 `acme` → `acme-`），兩邊互為開頭就算重疊（例 `ys-` 是 `ys-booking-` 的開頭）。<br>3 **自己的 `.css` 有**：模組資料夾的 `.css` 檔至少有一個 `.前綴xxx` 類別選擇器（前綴後面至少一個名稱字元）。註解、字串、`url(…)` 與屬性值（`{…}` 裡的宣告）不算；略過 `vendor`、`node_modules`、`tests`、`test`、`languages`、`dist-tests`、隱藏資料夾與符號連結；最多 200 檔、6 層、單檔 2 MB、合計 8 MB。單檔模組沒有自己的資料夾，不收。<br>4 **站上別人的 `.css` 沒有**：其他啟用中的資料夾型外掛（含網路啟用；單檔外掛沒有資料夾，不看）、mu-plugins 根目錄（只看那一層）與每個子資料夾、目前佈景與父佈景的 `.css`，有用到 `.前綴xxx` 就拒收，原因寫明是誰、哪個檔、哪個類別（例「外掛 foo（assets/app.css 的 .acme-hero）」，最多列 3 個，多的補總數）。略過的資料夾同 3；別人合計最多 1500 檔、32 MB，單檔 2 MB、6 層；每個外掛或佈景最多走 3000 個檔。沒看完（超過上限）時照收，後台明細註明「有些檔案太多或太大，沒有全部看完」。<br>**快取**：3、4 的掃描結果存在快取表 `ys_mcp_cache` 的 `module_class_prefix:<代稱>:<雜湊>` 12 小時（`YSCacheStore`，不新增 `wp_options` 列），同一請求內另外記在記憶體。鍵（簽章）含模組身分、資料夾、版本、主檔修改時間、要掃的前綴，以及每個掃描根的戳記（啟用中外掛的 basename、版本、主檔修改時間；mu-plugins 與子資料夾的修改時間；佈景 `style.css` 的修改時間）：一般請求只比這些（stat 幾十個檔，不走資料夾），外掛啟用、停用、更新或佈景換了就重掃。值另外存檔案指紋（每個 `.css` 的相對路徑、修改時間、大小）：後台「模組註冊」分頁載入時重算指紋（只 stat、不讀內容），不一樣就重掃——只改了 `.css`、版本沒變時，打開這一頁就會更新。 |
| 說明類 | 型別要對（字串或陣列），再照 `ys_mcp_module_profile` 的規則截長度（超過記提醒 `truncated`，見 0.2「文字上限」）、去私用區字元。 |
| `fields` | 1.4.0。`compute` 回呼要定義在這個模組自己的資料夾裡（跟 `abilities` 的 `execute_callback` 同一套身分核對），不是的整組拒收；meta 鍵不能是受保護的鍵、不能像秘密；兩個模組宣告同一個鍵兩邊都拒收。完整規則見 0.6。 |

**工具類前綴排除清單**（`class_prefixes`，0.3.0-beta.5，`YSModuleRegistrations::CLASS_PREFIX_UTILITY`）：前綴去掉結尾的 `-` 後**完全等於**下面任何一個就拒收
（`mtx-`、`cols2-` 不算；一個字母的 `m-`、`p-`、`d-` 格式本來就不收）。這些是 CSS 框架、圖示字型、WordPress 與佈景大量使用的開頭，
站上的主題或外掛很可能也在用，YS MCP 分不出 `.mt-3` 是模組的設計類別還是 Bootstrap 的間距工具類，註冊也解不開：

| 類別 | 前綴（去掉 `-`） |
|---|---|
| Bootstrap／Tailwind 的間距工具類（margin、padding、gap） | `mt` `mb` `ml` `mr` `ms` `me` `mx` `my` `pt` `pb` `pl` `pr` `ps` `pe` `px` `py` `gx` `gy` `gap` `space` |
| Bootstrap／Tailwind 的版面工具類（格線、flex、定位、顯示） | `col` `cols` `row` `rows` `container` `flex` `grid` `order` `offset` `float` `position` `top` `bottom` `start` `end` `left` `right` `inset` `translate` `justify` `items` `content` `self` `place` `basis` `grow` `shrink` `columns` `vstack` `hstack` `ratio` `aspect` `sticky` `fixed` `overflow` `visible` `invisible` `hidden` `block` `inline` `object` `box` `clearfix` `vr` |
| Bootstrap／Tailwind 的尺寸工具類 | `mw` `mh` `vw` `vh` `min` `max` `size` |
| Bootstrap／Tailwind 的文字工具類 | `text` `fs` `fw` `fst` `lh` `font` `leading` `tracking` `lead` `display` `small` `mark` `truncate` `whitespace` `break` `indent` `decoration` `underline` |
| Bootstrap／Tailwind 的顏色、邊框、陰影與效果工具類 | `bg` `border` `rounded` `shadow` `opacity` `ring` `outline` `fill` `stroke` `from` `via` `to` `divide` `accent` `caret` `blur` `brightness` `contrast` `grayscale` `hue` `invert` `saturate` `sepia` `backdrop` `drop` `mix` `transform` `rotate` `scale` `skew` `origin` `transition` `duration` `ease` `delay` `animate` `cursor` `select` `pointer` `touch` `snap` `scroll` `will` `sr` `not` `group` `peer` `dark` `link` `focus` `visually` `stretched` `user` |
| Bootstrap 的元件類別 | `btn` `nav` `navbar` `card` `alert` `badge` `modal` `dropdown` `carousel` `accordion` `breadcrumb` `pagination` `progress` `spinner` `toast` `tooltip` `popover` `form` `input` `table` `list` `img` `figure` `placeholder` `offcanvas` `collapse` `close` |
| 圖示字型（Font Awesome、Bootstrap Icons、Dashicons、Elementor…） | `fa` `fas` `far` `fab` `fal` `fad` `fat` `fass` `fasr` `fasl` `icon` `icons` `bi` `ion` `mdi` `dashicons` `eicon` `glyphicon` `material` |
| WordPress 核心與佈景慣用的類別 | `menu` `page` `post` `widget` `site` `entry` `screen` `sub` `current` `comment` `comments` `search` `custom` `logo` `admin` `login` |
| GreenShift 全域類別（1.7.2 以前 AI 建的全站類別都用 `ys-`，現在照舊能改） | `ys` |

例：模組 ys-acme 的前台類別是 `acme-`（`acme-hero`…），宣告 `'class_prefixes' => [ 'acme-' ]`，過了四項核對就能把這些類別寫進 `style_classes`。
宣告 `mt-` 會被擋下，這是預期行為：`mt-` 是 Bootstrap 的上邊距工具類（`mt-0`～`mt-5`、`mt-auto`），Tailwind 也用同一個開頭，
站上任何載入 Bootstrap 或 Tailwind 的主題、外掛都會有 `.mt-3` 這類類別，就算當下的 `.css` 掃不到，換主題或裝一個外掛就會撞；
AI 也會把 `mt-3` 當成間距工具類來用。請改用模組自己的前綴（例 `ys-acme-`，或在 `prefixes` 宣告自己原始碼的識別字後用它推出來的 `xxx-`），
類別名改成那個開頭。

**保留前綴：宣告前綴即保留**（0.3.0-beta.6，`YSModuleRegistrations::reserved_prefixes()`）：收下的註冊裡 `class_prefixes` 或 `style_classes`
是非空陣列（宣告了但全部被拒收也算），這個模組「可以當 `style_classes` 開頭的前綴」就保留給它：

- 採用的 `class_prefixes`（通過核對的；例 `acme-`）；
- 樣式前綴：身分前綴與通過核對的 `prefixes` 底線換成連字號、後面接 `-`（例 `ys-acme-`、`acme-`、`ys-booking-`）。

拒收的 `class_prefixes`、拒收的 `prefixes` 不保留（模組自己也不能用）。兩個條件都沒有的模組（只宣告 `prefixes`、`options`…）不保留任何前綴。
保留的意思是「這個開頭的類別由模組自己輸出」，GreenShift 工具不讓 AI 手寫或另外定義：

| 地方 | 效果 |
|---|---|
| 本頁 local 類別（`greenshift-local-css-set`、寫入工具的 `local_css`、`markup-validate` 的 `local_css`） | 名稱用保留前綴開頭拒收，錯誤碼 `local_name_is_module_prefix`；訊息寫明是哪個模組（名稱與代稱）的哪個前綴，並建議本頁名稱（把前綴換成 `pg-`，`pg-` 也被保留時用 `page-`；例 `acme-hero` → `pg-hero`）。`remove: true`（刪掉舊頁面留下的這種類別）不擋。名稱跟模組宣告的類別同名時照 0.3.0-beta.4 回 `local_name_is_module`。 |
| `greenshift-class-upsert` | 名稱用保留前綴開頭拒收，錯誤碼 `ys_mcp_gs_class_is_module_prefix`（訊息開頭 `class_is_module_prefix：`，寫明模組名稱與前綴），在送核准之前就擋；新增與修改都擋（站上已經有、保留前綴開頭的全域類別從此不能用 upsert 改）。跟模組宣告的類別同名時照 0.3.0-beta.4 回 `ys_mcp_gs_class_is_module`。`markup-validate` 的 `global_css` 同樣回 `class_is_module_prefix` 錯誤。 |
| `greenshift-markup-validate` 與寫入工具的標記驗證（GreenShift 驗證器） | `className` 裡沒定義、用保留前綴開頭的類別，`unknown_class` 的訊息改成「`前綴` 是模組「名稱（代稱）」的保留前綴，由模組自己輸出，不要手寫」，並指向 `classes-list` 的 `source=module` 與本頁前綴；代碼與嚴重度不變（預設警告，`unknown_class=error` 時一樣拒收）。宣告在 `style_classes` 的類別照 0.3.0-beta.4 算已知類別、不報。0.4.0-beta.4 起保留前綴另有下一列的規則（拒收），GreenShift 區塊也套；`markup-validate` 也跑那條規則（見下一列）。 |
| 寫入時的保留前綴規則（`block-insert`、`block-update`、選單（Navigation）工具的標記、`check_content()`：`post-create`／`post-update`、GreenShift 的 `page-create`／`page-write`／`block-update`、媒體說明、商品描述、`rest-request`；`greenshift-markup-validate` 也跑） | 0.4.0-beta.3 起一般區塊、0.4.0-beta.4 起 `greenshift-blocks/*` 也套（核心、模組、第三方、GreenShift，沒註冊的也算）。會輸出成 class 的屬性切成類別：一般區塊是 `className`；GreenShift 區塊是 `className` 加 `dynamicGClasses` 每一項的 `value`（`type` 是 `data` 的那項是 data 屬性名，不算；`customClassName`、`dynamicGClass` 等其他屬性不看）。用了保留前綴開頭的：模組有宣告 `style_classes` 時只收宣告的類別與修飾類別，其他拒收；模組沒宣告 `style_classes`、或模組不在模組清單（被黑名單或 `ys_mcp_modules` 排除）時一律拒收。模組前台 `.css` 有這個類別不是放行的理由，只是訊息會寫「在模組的 `檔案`，是區塊 render 自己輸出的類別，不要手寫」；GreenShift 全域類別（`gspb_global_settings` 的 `global_classes`，`source=global` 或 `global_legacy`）或本頁 local 類別有同名的也不是放行的理由（0.3.0-beta.6 起 `class-upsert`、local CSS 已經不能建保留前綴開頭的類別，站上剩下的是更早建的舊全域類別或在 GreenShift 介面手動建的），訊息會寫「是 GreenShift 全域類別 … 全域類別裡有它不代表能用」。錯誤碼 `ys_mcp_block_attrs_invalid`，`data.details` 那一項的 `rule` 是 `module_reserved_prefix`；訊息寫模組名稱與代稱、前綴、類別與屬性（`className`、`dynamicGClasses`），一般區塊指到 `module-get` 的 `registration.style_classes`、`module-profile`、`module-block-example`，GreenShift 區塊指到 `greenshift-classes-list source=module` 與本頁 `pg-` local 類別。只擋這次新增或改動的：舊內容（同一篇的資料庫版本、`block-update` 被換掉的舊區塊）原本就有的類別當多重集合抵掉（鍵是區塊名＋類別，同一區塊的 `className` 與 `dynamicGClasses` 同名只算一個；簽章沒變的區塊先抵），抵得到的只警告；刪掉區塊不擋。`block-update` 的 `attributes` 跟區塊原本的 `className`、`dynamicGClasses` 比；merge 沿用沒送的鍵照「沿用的舊鍵」警告。`markup-validate` 沒有舊內容可比，全部當新的，錯誤項 `code` 與 `rule` 都是 `module_reserved_prefix`（附 `classes`），有錯誤時不給 `normalized_markup`。`block-pattern-insert`（主題或外掛的 pattern）照舊不驗屬性。 |
| 模組前台 CSS 的類別（警告） | 0.4.0-beta.4。GreenShift 以外的區塊，`className` 的類別不在任何保留前綴底下、但出現在模組前台 `.css`（`YSModuleRegistrations::front_css_class_sources()`：偵測到的模組，加上收下註冊、但被排除的模組）、又不是那個模組宣告的 `style_classes`：只警告、不拒收。警告寫模組名稱與代稱、檔案、「這是模組 render 輸出的類別」、手寫可能撞到模組的樣式、要用請照 `module-block-example`。WordPress、主題、GreenShift 自己的類別不看（`wp-`、`is-`、`has-`、`ct-`、`gs_`、`gsbp-` 開頭，`alignleft`／`alignright`／`aligncenter`／`alignwide`／`alignfull`）。舊內容原本就有的（同上一列的多重集合）不再警告。`markup-validate` 的警告代碼 `module_front_class`（附 `classes`）。GreenShift 區塊不套（沒定義的類別由 GreenShift 驗證器報 `unknown_class`）。 |
| `greenshift-site-info` | `reserved_prefixes`：`[ { module, module_name, prefixes, active } ]`，加 `reserved_note` 說明。 |
| `greenshift-classes-list` | 頂層 `reserved_prefixes`（同上；不分頁、不受 `source`、`module`、`tag` 篩選影響），`note` 附同一段說明。 |

同一個前綴有兩個模組保留時算先註冊的；類別名同時符合幾個保留前綴時取最長的。被模組黑名單或 `ys_mcp_modules` 排除的模組照樣保留
（`active: false`；比照 0.3.0-beta.4 `class-upsert` 的撞名保護，它的 CSS 照樣在前台載入）。保留前綴每個請求從收下的註冊現算，不寫資料庫。

例：模組 ys-acme 的前台類別都是 `acme-`、由區塊在執行時輸出，宣告 `'class_prefixes' => [ 'acme-' ]`、不帶 `style_classes`，通過核對後 `acme-` 就保留：
AI 不能在 GreenShift 內容裡建 `acme-hero` 這種本頁 local 類別或全域類別；手寫在任何區塊（含 GreenShift 區塊）的 `className` 或
`dynamicGClasses` 時，寫入工具拒收（0.4.0-beta.4 起 GreenShift 區塊也拒收；`markup-validate` 回 `module_reserved_prefix` 錯誤）。
同時保留的還有 `ys-acme-`（代稱推出來的樣式前綴）。

**封鎖清單解不開**：核心設定與資料表、金流物流設定、YS MCP／Hub／YS CART／YS MENU 的設定（`YSOptionGuard`，含
`ys_mcp_blocked_options` 加的）、交易類型（訂單、退款、優惠券、訂閱、YS CART 類型）、YS MCP 自己的表與工具。

**產品型外掛**（在 YS MCP 的產品清單、內嵌 YS Plugin Hub Client、Update URI 指向自家網域或在 Hub 已知清單）註冊後會出現在模組清單、
文章類型、內容模型、ability 與說明照常採用；但設定一律唯讀、資料表不開放查詢、REST 寫入照樣擋（跟模組白名單同一套）。

**只能更嚴**：

- 破壞性的 ability（`annotations.destructive: true` 或沒寫 annotations）不能宣告 `approval: auto`（拒收這個宣告，照樣預設要核准）。
- `approval: always` → 永遠要核准（授權存「自動」也一樣要核准）；`approval: approval` → 剛授權時預設「要核准」，管理員可以改。
  這兩個宣告只看收下的註冊、不看模組清單：模組被黑名單或 `ys_mcp_modules` 排除時照樣有效；認領核對沒過（例：宣告了別人的工具）
  但宣告是 `always` 或 `approval` 的也照樣採用（只會更嚴；`auto` 要核對通過才算）。多個註冊講到同一個工具時取最嚴的。
- 宣告的個資欄位跟自動判斷的一起遮蔽，只加不減；白名單外的個資欄位一樣讓整張表算個資表。
- 自動判斷只看欄名與欄位註解，存顧客資料的欄位請自己列在 `pii`：「過敏原標示」「飲食說明」「用藥提醒」「素食」「葷素」這類名稱常是商品欄位，
  不會自動當成個資；「過敏史」「飲食禁忌」「用藥狀況」「健康狀況」「是否懷孕」「旅客葷素」會。
  商品常用的那幾個字前面寫了是誰的（「同行者過敏原」「病患用藥說明」`patient_medication_plan`）、或是在問的（「有無過敏原」「特殊飲食說明」）也會。
- 個資表、鍵值表（有鍵類欄位與值類欄位）的判斷看整張表，不看白名單：白名單把鍵欄位藏起來時，值欄位照樣只能用 `is_null`、`not_null` 篩選、不能排序。
- 秘密遮蔽看整列：鍵值表的鍵欄位看欄名與表結構決定（欄名是 `…key`、`…name`、`option`、`setting`、`field`、`param`、`k`，不是 `api_key`
  這類秘密欄位，型別是文字、enum 或 set），不看格子內容。鍵欄位的值像秘密名稱（例 `setting_key` 是 `api_key`）時，同列的值類欄位
  （`…value`、`val`、`v`，不論型別）與其他文字欄位遮蔽，值長得像名稱也照遮；鍵欄位本身不遮。白名單外或這次沒選的文字欄位也拿來判斷
  （查詢另外抓前 65 字，輸出前拿掉）；只抓到前 65 字、開頭有空白、到結尾都是識別字形狀的鍵（名稱尾段可能被截掉）保守當成秘密名稱。
- 可改的設定只能改 schema `properties` 列出的鍵（陣列要有 `items`），其他路徑一律拒絕（`ys_mcp_module_option_schema_path`）。

**註冊沒有生效時，模組的設定工具與資料表不開放**（1.7.0）：回呼拋出例外、這次沒有掛上、代稱寫錯、撞名、契約版本不支援、太晚才註冊時，這個請求就當它沒註冊。
以前會退回自動偵測：前綴相同的設定與表全部可以查，宣告的個資欄位不遮、唯讀的設定可以改、工具的核准等級不套用。現在成功註冊過的模組遇到這些情況，
`module-options-get`、`module-option-patch`、`module-table-describe`、`module-table-query` 都不開放它的內容：

- 成功註冊時，YS MCP 把模組的前綴、`closed_tables` 與工具的核准等級記在自己的設定表（內容變了才寫；1.7.0 裝好之後，第一次 AI 連線就會記）；之後註冊沒有生效，就照這份紀錄擋。
  從來沒有成功過、但這次看得出它要註冊只是出錯的，也一樣不開放。從來沒有用過註冊點的模組照舊自動偵測。
- 它前綴的設定與表也不會改算到前綴比較短的別的模組（清單的 `note` 會寫有幾個、是哪個模組的）。前綴一樣長時看那是誰的本名（代稱，也就是資料夾名）：
  註冊沒有生效的模組代稱就是那個前綴的，照樣擋——同一外掛的另一份（換了資料夾名、舊版）、Text Domain 寫它的附加外掛，都不會接手它的設定與表；
  只是 Text Domain 或 `prefixes` 寫到的不擋：附加外掛停用，母外掛自己的設定與表照樣查得到。
  資料夾名跟設定、資料表的前綴不同的外掛（前綴只寫在 Text Domain 或 `prefixes`）沒有這層保護：改用沒有註冊的另一份時擋不住，資料夾名請跟前綴一致。
- 擋的是模組專用的工具。通用的 `option-get` 是另外授權的工具，只要知道設定名稱就讀得到任何設定，註冊正常或沒有生效都一樣（密碼、金鑰照樣遮）；
  不想讓 AI 看到的內容不要放在設定裡，或不要授權 `option-get`。
- **工具的核准等級照上一次成功的宣告**：`always` 的照樣永遠要核准（限網站管理員，授權存「自動」也一樣），`approval` 的照樣預設要核准，沒宣告的照風險。
  不知道宣告了什麼時（從來沒有成功過、只看得出它要註冊），它自己的非唯讀工具一律永遠要核准：執行回呼在它的檔案裡，或命名空間等於它的代稱，
  就算它自己的；`readonly` 的工具不變。
- 註冊修好就自動恢復。確定以後都不註冊了，網站管理員在「MCP 系統設定 → 模組註冊」按「改回自動偵測」：設定與資料表照名稱
  自動歸給模組，宣告過的唯讀與個資欄位不再套用；`closed_tables` 的表仍然不開放，宣告過 `always` 的工具也仍然永遠要核准，要再按一次「清掉保留的限制」才解除。
  之後 AI 連線又收到它的註冊，就恢復照註冊的宣告。
- `closed_tables` 與工具的核准等級以最近一次成功的宣告為準：從宣告裡拿掉某張表或某個工具，下一次成功註冊後就不再保留。
- **每個請求都要掛 `ys_mcp_register`，而且宣告的內容要一致**：不要包在 `is_admin()`、某個頁面或某個使用者的條件裡。AI 連線時不是後台頁面，
  沒掛上就等於沒註冊，模組的設定工具與資料表會不開放。這時後台那一頁有掛上、AI 連線沒有：YS MCP 會在 AI 連線時記下來，後台「模組註冊」列出
  「AI 連線時沒有註冊到」與最近一次的時間（也可以在那裡改回自動偵測）；改好之後，下一次 AI 連線收到註冊就自動消失。AI 那邊看到的原因在錯誤訊息與
  `module-profile` 的 `registration_lost`。
- 契約版本沒有動（還是 `1`）：沒有 `closed_tables` 的註冊照常採用；1.7.0 以前的 YS MCP 看到這個鍵只記一筆 `unknown_key`，其他宣告照收。
- 註冊沒有生效時，宣告的文章類型、內容模型、欄位、樣式類別一樣不採用。

**宣告錯誤不壞**：型別不對、不是自己的、重複、超過上限，只拒收那一項；整筆註冊的問題記在「註冊問題」。YS MCP 和其他模組照常運作。

### 0.4 註冊後各工具怎麼用

| 地方 | 有註冊的模組 |
|---|---|
| 模組清單（`module-list`、`site-modules`） | 直接採用，原因「模組自己用 ys_mcp_register 註冊」，標 `registered: true`；在模組黑名單或被 `ys_mcp_modules` 排除時不採用（後台標「沒在模組清單」）。 |
| `module-profile` | 附 `registration`：契約、來源（相對路徑）、前綴、文章類型、內容模型、認領的工具；管理員另外看得到 option、資料表與被拒收的項目。 |
| `module-options-get`／`module-option-patch` | 只列宣告而且存在的 option（附 `description`、`declared: true`）；`writable: false` 的改不了（`ys_mcp_module_option_readonly`）。1.7.0 起註冊沒有生效時讀寫都不開放（`ys_mcp_module_registration_lost`）；名稱屬於另一個註冊沒有生效的模組時回 `ys_mcp_module_option_held`。 |
| `module-table-describe`／`module-table-query` | 只查宣告的表；白名單外的欄位看不到、不能篩選排序，白名單外欄位的索引不列。1.7.0 起不開放時說清楚原因：`ys_mcp_module_registration_lost`（這個模組的註冊沒有生效）、`ys_mcp_table_closed`（宣告永不開放的表）、`ys_mcp_table_held`（名稱屬於另一個註冊沒有生效的模組）。 |
| 文章工具、REST 通道 | 宣告的 `post_types` 開放；`ys_mcp_module_profile` 的 `open_post_types` 對這個模組不再採用。 |
| 內容模型 | 註冊的模型排在 `ys_mcp_content_models` 前面：同代稱以註冊為準（filter 的不收）、同類型＋meta 由註冊先占；模型帶 `module`。 |
| 授權頁、`module-profile` 的 abilities | 只列認領而且通過核對的工具，歸在「自建模組：模組名稱（代稱）」；預設模式照 `approval` 宣告。 |
| GreenShift 工具 | 0.3.0-beta.4。`classes-list` 附宣告的樣式類別（`source: module`、`module`、`readonly: true`，加 `description`、`group`、`parent`、`modifiers`、`example`；不附 CSS 值），`source=module`／`global` 只列一種、`module=<代稱>` 只列一個模組；`markup-validate` 與寫入工具的標記驗證把類別名與修飾類別當已知類別；`class-upsert` 不准建同名的全域類別（`class_is_module`）、頁面 local CSS 的類別也不能同名（`local_name_is_module`）；`site-info` 列樣式類別數與來源模組；`page-read` 的類別標 `kind: module`。模組沒在模組清單（黑名單或被 `ys_mcp_modules` 排除）時不列、不算已知，`class-upsert` 的撞名檢查照算（它的 CSS 照樣在前台）。用 `class_prefixes` 開頭的類別（0.3.0-beta.5）跟其他樣式類別一樣列出與驗證。保留前綴（0.3.0-beta.6）：`site-info`、`classes-list` 列 `reserved_prefixes`，local 類別、`class-upsert` 拒收這些開頭，`markup-validate` 對沒宣告的這種類別提醒不要手寫；0.4.0-beta.4 起寫入工具與 `markup-validate` 對區塊 `className`、`dynamicGClasses` 裡沒宣告的這種類別拒收（見 0.3「保留前綴」）。 |
| `module-profile` 的 `registration` | 附 `style_classes`（類別名清單）；`class_prefixes`（0.3.0-beta.6）：`{ adopted: [前綴…], rejected: [ { prefix, reason }… ] }`，`rejected` 只有管理員看得到（原因可能寫到別的外掛的檔名，同 `rejected`）；沒採用也沒拒收任何類別前綴時不列。 |
| 後台「模組註冊」明細 | 0.3.0-beta.5。「類別前綴」列出採用的前綴（模組 `.css` 裡有幾個這個開頭的類別、前幾個例子、別人的 `.css` 有沒有全部看完），被拒收的列在「被拒收的項目」並寫原因（撞用時寫明是誰、哪個檔、哪個類別）。0.3.0-beta.7：「保留前綴」一列列出這個模組保留的前綴（`reserved_prefixes()`，見 0.3「保留前綴」）；鍵說明表註明「宣告 class_prefixes 或 style_classes 即保留前綴」。 |
| GreenShift 舊式全域類別 | 0.3.0-beta.7。`gspb_global_settings['global_classes']` 裡不是 `class-upsert` 管的條目（不是 `ys-` 開頭、也不是經 `class-upsert` 新增的，或沒有 `value`、只有 CSS），`classes-list` 列成 `source: global_legacy`（唯讀，附 `names`：`value` 加 CSS 裡每條規則的主類別）；名稱是模組宣告的類別（`reason: module_class`）或用模組的保留前綴開頭（`reason: reserved_prefix`）時標 `conflicts_with_module: true`、`conflicts` 與 `warning`。`site-info` 加 `legacy_class_count`、`legacy_conflict_count`、`legacy_conflicts`、`legacy_note`（「有舊式全域類別，會在含 GreenShift 區塊的頁面輸出」）。工具不改也不刪這些條目。 |
| 說明 | 註冊的 `summary`、`docs`… 跟 `ys_mcp_module_profile` 同鍵時以註冊為準，註冊沒給的鍵照收 filter 的；`readonly_options` 照收 filter 的（只會更嚴）。 |
| 欄位層工具 | 1.4.0。`fields` 宣告的欄位出現在 `fields-schema`（`provider: module:<代稱>`），用 `fields-get`／`fields-update` 讀寫；模組不在模組清單（黑名單或被 `ys_mcp_modules` 排除）時不列。見 0.6。 |

沒註冊的模組一切照舊（自動偵測、前綴推斷 option 與資料表、命名空間推斷 ability）。

### 0.5 已知限制

- **欄名特殊的表不能查**：資料表任何文字、enum、set 欄位（白名單外的也算，秘密遮蔽要整列判斷）的名稱不是英數與底線
  （中文、空白、連字號…）時，整張表不能用 `module-table-describe`／`module-table-query`（`ys_mcp_table_odd_column`）。
  白名單把那個欄位藏起來也一樣（fail closed）；要開放請把欄位改名，或提供自己的 ability。
- **附帶的函式庫算自己的識別字**：「自己原始碼定義的識別字」取自 YS MCP 靜態掃描讀的檔案，只略過 `vendor`、`node_modules`、`tests`
  這類資料夾。模組把第三方函式庫複製在別的資料夾（例 `lib/`、`includes/libs/`）時，函式庫的常數與類別名稱也算模組自己的，
  可以拿來宣告前綴（例 `parsedown`）；只有已安裝外掛主檔、常見第三方前綴與其他模組的識別字擋得到。請把函式庫放在 `vendor/`，
  也不要宣告函式庫的前綴。
- **錯誤紀錄的路徑遮蔽是字串比對**：協定相對網址（`//cdn.example.com/a/b`）會被當成 UNC 路徑換成 `…/b`；網址的路徑（`https://…`）不動。
- **鍵值表多遮**：鍵欄位只抓前 65 字、開頭有空白、長度超過 64 字的列，不管全文是不是秘密名稱，同列值欄位都會遮。
- **類別前綴只看磁碟上的 `.css` 檔**（0.3.0-beta.5）：PHP 輸出的 `<style>`、行內樣式、`.scss`／`.less` 原始檔、CDN 載入的樣式、
  存在資料庫或 `uploads` 的 CSS（例 GreenShift 全域類別、佈景的「額外 CSS」、頁面建構器產生的檔）都不看，自己的 `.css` 沒有也不收；
  停用中的外掛與沒在用的佈景不看（啟用或換佈景後簽章改變，下次用到會重掃，那時撞到就拒收）。別人的檔案太多或太大、沒有全部看完時照收，
  後台明細註明。
- **類別前綴的 `.css` 改了不會馬上重看**（0.3.0-beta.5）：一般請求只比簽章（版本、主檔修改時間、掃描根的戳記），只改了 `.css`
  時要打開後台「模組註冊」分頁（會比對檔案指紋、不同就重掃），或等 12 小時快取過期。
- **保留前綴只比開頭字串**（0.3.0-beta.6）：名稱用保留前綴開頭就算，不管是不是模組真的會輸出的類別；站上本來就有、用這個開頭的
  全域類別也不能再用 `class-upsert` 改（還是會列在 `classes-list`、頁面照樣能用），頁面上本來就有的這種 local 類別只能刪、不能重設。
  區塊 `className`（GreenShift 區塊另有 `dynamicGClasses`）裡手寫的這種類別，其他區塊 0.4.0-beta.3 起、GreenShift 區塊 0.4.0-beta.4 起拒收
  （見上表；站上舊的 GreenShift 全域類別有同名的也拒收，舊內容沒改的只警告）。擋不到不經 YS MCP 的編輯。
- **模組前台 CSS 類別的警告只看磁碟上的 `.css`**（0.4.0-beta.4）：同「類別前綴只看磁碟上的 `.css` 檔」，每個模組最多記 5000 個類別、
  最多看 30 個模組；PHP 輸出的樣式、資料庫裡的 CSS 不看。只是警告，不擋。
- **子欄位定義只看宣告與範例**（0.3.0-beta.7）：區塊的 PHP 渲染或編輯器 JS 讀了別的子欄位、但 block.json、範本、範例、`block_docs`
  都沒寫的，寫進去會被拒收；請把它寫進 `items.properties` 或 `block_docs`。物件屬性的子鍵（0.3.0-beta.8）也一樣：PHP 渲染讀了、
  但 `properties`、範本、範例、`block_docs` 的 `x.子鍵` 都沒寫的會被拒收；只看第一層子鍵。
- **舊式全域類別只比名稱**（0.3.0-beta.7）：`conflicts_with_module` 看 `value` 與 CSS 每條規則的第一個類別，不看選擇器後段
  （`.foo .acme-card` 不算撞 `acme-`）；沒有類別的規則（`body{…}`、`p{…}`）照樣會輸出、會影響全站，但不標撞名。
- **重疊核對看別人宣告的 `prefixes`、不看核對結果**（0.3.0-beta.6）：別的模組宣告、但自己核對沒過的 `prefixes`（格式像前綴的：
  4～64 字、小寫英數與底線、字母開頭），一樣會讓重疊的 `class_prefixes` 被拒收；要核對別人的 `prefixes` 得先驗證別人的註冊，互相問會遞迴。
- **`fields` 的計算會跑好幾次**（1.4.0）：核准前驗證、核准單預覽、風險判斷、真正寫入前各算一次，前三次在唯讀防護裡跑（寫資料庫會被擋）。
  `compute` 要是純計算：不寫資料、不打外部 API、不依賴時間或亂數，同樣的輸入給同樣的結果。
- **`fields` 只支援單一值的 meta**（1.4.0）：宣告的型別不含 `repeater`、`group`、`flexible`；要存結構化資料請用 `json` 型別配 `schema`。
  後台「模組註冊」明細目前只列 `fields` 被拒收的項目，採用的欄位請用 `fields-schema` 看。

### 0.6 自訂欄位 `fields`（1.4.0）

宣告格式（群組代稱 `^[a-z0-9_-]{1,60}$`，最多 20 組）：

```php
'fields' => [
	'<群組代稱>' => [
		'label'       => '後台與 AI 看到的群組名稱',
		'object_type' => 'post',                 // post、term、user
		'subtypes'    => [ 'product' ],          // post：文章類型；term：分類法；user：不要給
		'fields'      => [                       // meta 鍵 => 欄位（最多 100 個）
			'<meta 鍵>' => [
				'type'        => 'number',       // 見下面「型別」
				'label'       => '名稱',
				'description' => '給 AI 的說明（500 字）',
				'schema'      => [ 'type' => 'number', 'minimum' => 0 ], // 選填，沒給照型別產生
				'options'     => [ '值' => '標籤' ], // select、multiselect、checkbox、radio 必填
				'required'    => false,          // true＝不能清空
				'writable'    => true,           // false＝只由 compute 寫（計算欄位）
				'pii'         => false,          // true＝個資，沒有 include_pii 時遮蔽（名稱像電話、地址、Email 的也會自動判斷）
			],
		],
		'input'       => [                       // 選填：只給 compute 用、不存（最多 50 個；要有 compute）
			'<名稱>' => [ 'type' => 'number', 'label' => '…', 'schema' => [ … ] ],
		],
		'compute'     => 'my_module_compute',    // 選填：callable
		'self_editable' => false,                // 選填，只有 user：true＝本人可以改自己的這組欄位（預設要 edit_users）
	],
],
```

**型別**：`text`、`textarea`、`wysiwyg`、`number`、`boolean`、`select`、`multiselect`、`checkbox`、`radio`、`date`、`datetime`、`time`、`color`、`url`、`email`、`image`、`gallery`、`file`、`post`、`posts`、`term`、`terms`、`user`、`users`、`json`。
`schema` 要是有 `type` 的 JSON schema（不超過 5000 字）；寫入時照它用 `rest_validate_value_from_schema` 驗證、`rest_sanitize_value_from_schema` 清理。
值存在物件的 meta（`update_metadata`，單一值；`null`＝刪除）。指向其他物件的型別寫入前會檢查目標：`post`、`posts` 要是存在、綁定帳號讀得到（`read_post`，別人的私密或草稿不行）、不是附件或交易資料的文章；`image`、`gallery`、`file` 要是讀得到的媒體庫附件（`image`、`gallery` 要是圖片）；`term`、`terms`、`user`、`users` 要存在。`input` 的名稱是 `^[a-z][a-z0-9_]{0,59}$`，不能跟同組的 meta 鍵同名。

**核對**（不通過的那一項拒收，原因在後台「模組註冊」的被拒收項目，`section` 是 `fields`、`item` 是 `群組`、`群組.鍵`、`群組.input.名稱`、`群組.compute`、`群組.subtypes` 或 `群組.self_editable`）：

| 項目 | 條件 |
|---|---|
| `object_type`、`subtypes` | `object_type` 只能是 `post`、`term`、`user`。`subtypes` 要存在；文章類型不能是交易類型（訂單、退款、優惠券、訂閱、YS CART 類型），不合的逐一拒收，一個都不剩整組拒收；`user` 不能給 `subtypes`。 |
| 歸屬 | `compute` 回呼定義的檔案要在這個模組的資料夾裡（身分 id 跟註冊的模組相同，見 0.3「身分」）；不是的整組拒收（`compute 回呼不在這個模組的資料夾裡`），不會只收欄位不收計算。 |
| meta 鍵 | 格式 `^[A-Za-z_][A-Za-z0-9_-]{0,99}$`；**不能是受保護的鍵**：`_wp_`、`_edit_`、`_ys_mcp_`、`ys_mcp_`、`_rank_math_`、`rank_math_`、`_elementor_`、`_wc_`、`_woocommerce_`、`_transient_`、`_site_transient_`、`_oembed_`、`_menu_item_` 開頭，WooCommerce 的 `_price`、`_regular_price`、`_sale_price`、`_sku`、`_stock`、`_stock_status`、`_manage_stock`、`total_sales` 等內部鍵，使用者的 `*capabilities`、`*user_level`（價格請用 `compute` 回 `props`）；**不能像秘密**（名稱含 password、secret、token、api_key…）。meta 鍵不用是模組自己的前綴：模組常常是把站上既有的欄位開放給 AI。 |
| 撞鍵 | **兩個模組宣告同一個鍵**（同一種物件、`subtypes` 有重疊；`user` 一律算重疊）：兩邊都拒收，請協調由一個模組宣告。同一個模組的兩個群組宣告同一個鍵：後面的拒收。 |
| 欄位宣告 | `type` 要在上面的清單；`select`、`multiselect`、`checkbox`、`radio` 要給 `options`；`schema` 格式不對拒收。群組裡一個可用的欄位都沒有就整組拒收。 |
| `input` | 沒有 `compute` 時拒收（欄位照收）；名稱格式不對、跟 meta 鍵同名拒收。 |
| `self_editable` | 只有 `object_type` 是 `user` 的群組能用，值要是 `true` 或 `false`；不合的只拒收這一項（`群組.self_editable`），群組照常採用、本人不能改。 |

**優先順序**：同一個 meta 鍵也是 ACF 欄位或已註冊 meta 時，欄位層只列模組宣告的那個（模組 > ACF 與其他外掛 > 已註冊 meta > 網站管理員在後台開放的欄位）。
名稱相同但存在不同地方時，先列的用原名、後面的加前綴（模組的前綴是 `<代稱>:`）。

**權限**：宣告就是「這些鍵可以給 AI 寫」，不再看 `edit_post_meta` 這類逐鍵權限；物件層照常（`edit_post`、`edit_term`、`edit_user`）。
**使用者欄位另外要 `edit_users`**（能編輯其他使用者的人，通常是網站管理員）：WordPress 的 `edit_user` 對本人永遠成立，不另外擋的話，作者、訂閱者綁的 AI 就能改自己的會員等級、點數、審核狀態這類欄位。
只有本人改了也沒關係的欄位（暱稱、偏好設定…）才宣告 `'self_editable' => true`，**會員等級、權限、點數、餘額、審核結果這類欄位千萬不要開**；要分開的話拆成兩個群組。
寫入照 `fields-update` 的核准規則（已上線的物件要核准；清空欄位、清單項目變少算破壞性）。代理一樣要被授權 `fields-update`。

**compute**：

```php
/**
 * @param array $values 這組這次送來的值（欄位與輸入，照 schema 清理過；null＝要清空）。沒送的不在裡面。
 * @param array $ctx    object_id（int）、object_type、subtype、group（群組代稱）、
 *                      existing（這組每個 meta 鍵目前的值，沒有的是 null）。
 *                      WooCommerce 批次匯入時另外有（1.4.9）：row_props（這一列自己給的 props，驗證過的字串）、
 *                      price_from（使用者選的 on_price_conflict：'row' 照這一列、'computed' 照算出的、'' 沒選）。
 * @return array|WP_Error { meta?: { 鍵: 值 }, props?: { 屬性: 值 } }；WP_Error＝拒絕這次修改（訊息原樣給 AI）。
 */
function my_module_compute( array $values, array $ctx );
```

- 同一組只要送了任何一個欄位或輸入就呼叫一次；沒送到這組就不呼叫。
- 回傳只能有 `meta`、`props` 兩個鍵，其他鍵或不是陣列 → 整筆拒收（`ys_mcp_fields_compute`）。
- `meta`：只能是這組宣告的鍵（沒宣告的 → 拒收），照該鍵的 `schema` 驗證；蓋過 AI 送的同名值。`writable: false` 的鍵只能由這裡寫。
- `props`：只能用在 WooCommerce 商品與變體（`subtypes` 是 `product`、`product_variation`），只開放 `regular_price`、`sale_price`、
  `date_on_sale_from`、`date_on_sale_to`、`weight`、`length`、`width`、`height`；數字要 0 以上（字串或數字），日期 `YYYY-MM-DD`，空字串＝清空。
  欄位寫完才用 `WC_Product::set_props()`＋`save()` 套到商品，讀回不一致或存不進去時商品改回原值、欄位也還原。
- 拋出例外或回 `WP_Error` → 整筆不寫，錯誤碼 `ys_mcp_fields_compute`。
- 計算會跑好幾次（見 0.5），要是純計算。
- 批次匯入時，這一列自己給了價格、`props` 算出的又不一樣：沒選 `on_price_conflict` 那一列不合格；選 `row` 時原價、特價與特價期間都不套 `props`（`price_from` 是 `row`，模組可以看 `row_props`，讓自己存的結果欄跟這一列的價格一致）；選 `computed` 時照 `props`（1.4.9）。

**範例：代購定價**（模組 `acme-proxy-pricing`，放在 `plugins/acme-proxy-pricing/`）：AI 給美金原價，模組依匯率算台幣售價，順便改商品原價。

```php
add_action(
	'ys_mcp_register',
	static function ( $registrar ) {
		$registrar->module(
			'acme-proxy-pricing',
			[
				'contract' => 1,
				'name'     => '代購定價',
				'fields'   => [
					'pricing' => [
						'label'       => '代購定價',
						'object_type' => 'post',
						'subtypes'    => [ 'product' ],
						'fields'      => [
							'pp_usd_amount' => [ 'type' => 'number', 'label' => '美金原價', 'schema' => [ 'type' => 'number', 'minimum' => 0 ] ],
							'pp_rate'       => [ 'type' => 'number', 'label' => '匯率', 'schema' => [ 'type' => 'number', 'minimum' => 1, 'maximum' => 100 ] ],
							'pp_twd_price'  => [ 'type' => 'number', 'label' => '台幣售價', 'writable' => false, 'description' => '由美金原價 × 匯率算出（無條件進位）' ],
						],
						'input'       => [
							'usd' => [ 'type' => 'number', 'label' => '美金（只算、不另外存）', 'schema' => [ 'type' => 'number', 'minimum' => 0 ] ],
						],
						'compute'     => 'acme_pp_compute',
					],
				],
			]
		);
	}
);

function acme_pp_compute( array $values, array $ctx ) {
	$usd  = $values['usd'] ?? $values['pp_usd_amount'] ?? $ctx['existing']['pp_usd_amount'] ?? null;
	$rate = $values['pp_rate'] ?? $ctx['existing']['pp_rate'] ?? 32;
	if ( null === $usd || '' === $usd ) {
		return new WP_Error( 'acme_pp_no_usd', '請先給美金原價（usd 或 pp_usd_amount）。' );
	}
	$twd = (int) ceil( (float) $usd * (float) $rate );
	return [
		'meta'  => [ 'pp_usd_amount' => (float) $usd, 'pp_twd_price' => $twd ],
		'props' => [ 'regular_price' => (string) $twd ],
	];
}
```

AI 的流程：`fields-get`（`object_type=post`、`object_id=<商品 ID>`）拿 `hash` → `fields-update` 送 `{ "usd": 25 }` 與 `expected_hash`。
預覽列出 `pp_usd_amount`、`pp_twd_price` 的「前 → 後」與「商品 regular_price 前 → 後」；已發佈的商品要管理員核准，草稿直接寫。
送 `{ "pp_twd_price": 900 }` 會被拒（計算欄位只能讀）。

## 1. Ability 怎麼被歸到模組

用註冊點的模組：只看 `abilities` 認領而且通過核對的（第 0.3 節）。

沒註冊的模組：ability 名稱的命名空間（`/` 前面那段）要是模組的代稱、Text Domain 或識別字之一，例如外掛資料夾 `demo-tours`、
Text Domain `demo-tours` → `demo-tours/departure-status-update`。對不上的 ability 照樣出現在授權清單，只是歸在它自己的分類下、標「第三方」。

## 2. YS MCP 怎麼看你的 ability

| 項目 | YS MCP 的處理 |
|---|---|
| 風險 | 只看 `meta.annotations`：`readonly: true` → 讀取；`destructive: true` → 破壞性；`destructive: false` → 寫入；**沒寫 → 當成破壞性**。`meta.ys_risk` 不採信。 |
| 模式 | 破壞性預設「要核准」，其他預設「自動」；管理員可在代理頁改。`meta.ys_always_approval: true` 或註冊時 `approval: always` → 永遠要核准、不能改成自動；註冊時 `approval: approval` → 預設「要核准」。 |
| tools/list | 只列管理員授權給這個代理的。宣告了 `meta.ys_capability`，綁定帳號還要有這個能力才列出。 |
| 執行 | WordPress 先跑 `permission_callback`（帶實際輸入）、驗 `input_schema`，再跑 `execute_callback`。 |
| 開核准單前 | 有 `meta.ys_validate`（`callable( $input ): true|WP_Error`）就先驗，不合法直接回錯誤、不開單。在唯讀守門裡跑，經 `$wpdb` 的寫入會被擋。 |
| 核准頁預覽 | 有 `meta.ys_preview`（`callable( $input ): array|WP_Error|null`）就顯示：`['summary' => '…', 'rows' => [['label' => '…', 'value' => '…', 'tone' => 'normal|warning|danger']], 'warnings' => ['…']]`。同樣在唯讀守門裡跑。 |
| 會給顧客看的內容 | `meta.ys_customer_facing: true` → 輸入裡有遮蔽值（`••••`）就拒絕、不開單。 |
| 清頁面快取 | 寫入後 YS MCP 會清頁面快取：改到公開的文章就清那幾頁，這時別的外掛順帶寫的設定（option）不算；沒有改到公開的文章（只改設定、草稿或媒體檔）時，改到任何設定都清整站（1.4.7）。`meta.ys_changes_options` 可以明講：`true`＝每次改到設定都清整站，`false`＝這個 ability 寫的設定都是順帶的，只有每一頁都會用到的設定（網站名稱、首頁、佈景主題這一類）才清整站。寫在模組自己的資料表時 YS MCP 看不到，要在 `execute_callback` 裡自己標記：`\YangSheep\MCP\Tools\YSCachePurger::on_post( $post_id )`（清那篇）、`on_url( $url )`（清本站的那一頁）、`on_site_wide( '改了什麼' )`（清整站，說明寫進稽核）；回錯誤前已經寫了東西也要先標記。 |
| 回傳 | 秘密欄位會被遮蔽；回傳請只放 AI 需要的欄位，不要整列含個資的資料。 |

## 3. 規範

- **`input_schema` 要嚴**：`type: object`、`additionalProperties: false`、`required`、`enum`、`minimum`／`maximum`、`maxLength`。
  id 用 integer；狀態、類型用 enum；不要收「任意 SQL 片段」「欄位名」這類輸入。
- **`output_schema`** 寫清楚回什麼；寫入類回「寫完讀回的值」，讓 AI 可以核對。
- **`permission_callback` 逐物件檢查**：能力之外，還要檢查這筆資料是不是這個帳號能動的（例如梯次屬於他管的行程）。
- **`execute_callback` 走模組自己的服務層**：和後台按鈕用同一個函式、同一套驗證與 hook（寄信、記錄、快取清除）。不要在 ability 裡另寫 SQL。
- **金流、退款、扣款、寄大量信、刪除資料**：設 `destructive: true`，再加 `ys_always_approval: true`；有實際金流動作的不要做成 ability。
- **樂觀鎖**：修改類建議收 `expected_updated_at`（或版本號），和目前值不同就拒絕，避免核准到執行之間被別人改過還照寫。
- **冪等**：同樣輸入重送結果相同的，標 `idempotent: true`。
- 錯誤用 `WP_Error`，訊息寫給人看（繁體中文），不要帶內部路徑、SQL 或秘密。

## 4. 完整範例

```php
<?php
/**
 * demo-tours：讓 AI 經 YS MCP 改梯次狀態（範例）。
 */

add_action(
	'wp_abilities_api_categories_init',
	static function () {
		wp_register_ability_category(
			'demo-tours',
			[
				'label'       => '行程與梯次',
				'description' => 'demo-tours 模組的行程、梯次操作。',
			]
		);
	}
);

add_action(
	'wp_abilities_api_init',
	static function () {
		$statuses = [ 'open', 'full', 'closed', 'cancelled' ];

		wp_register_ability(
			'demo-tours/departure-get',
			[
				'label'               => '讀一個梯次',
				'description'         => '讀梯次的日期、名額、已報名人數與狀態（不含報名者個資）。',
				'category'            => 'demo-tours',
				'input_schema'        => [
					'type'                 => 'object',
					'properties'           => [
						'departure_id' => [ 'type' => 'integer', 'minimum' => 1 ],
					],
					'required'             => [ 'departure_id' ],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'id'         => [ 'type' => 'integer' ],
						'tour_id'    => [ 'type' => 'integer' ],
						'start_date' => [ 'type' => 'string' ],
						'capacity'   => [ 'type' => 'integer' ],
						'booked'     => [ 'type' => 'integer' ],
						'status'     => [ 'type' => 'string', 'enum' => $statuses ],
						'updated_at' => [ 'type' => 'string' ],
					],
				],
				'permission_callback' => static fn() => current_user_can( 'edit_posts' ),
				'execute_callback'    => static function ( array $input ) {
					$departure = Demo_Tours_Departures::find( (int) $input['departure_id'] );
					return $departure ? $departure->to_public_array() : new WP_Error( 'not_found', '找不到這個梯次。' );
				},
				'meta'                => [
					'annotations'   => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
					'ys_capability' => 'edit_posts',
					'show_in_rest'  => true,
				],
			]
		);

		wp_register_ability(
			'demo-tours/departure-status-update',
			[
				'label'               => '改梯次狀態',
				'description'         => '把梯次改成開放報名、額滿、截止或取消。取消會通知已報名的旅客，所以一定要管理員核准。',
				'category'            => 'demo-tours',
				'input_schema'        => [
					'type'                 => 'object',
					'properties'           => [
						'departure_id'        => [ 'type' => 'integer', 'minimum' => 1 ],
						'status'              => [ 'type' => 'string', 'enum' => $statuses ],
						'expected_updated_at' => [ 'type' => 'string', 'maxLength' => 32, 'description' => 'departure-get 回的 updated_at（樂觀鎖）' ],
						'reason'              => [ 'type' => 'string', 'maxLength' => 200 ],
					],
					'required'             => [ 'departure_id', 'status', 'expected_updated_at' ],
					'additionalProperties' => false,
				],
				'output_schema'       => [
					'type'       => 'object',
					'properties' => [
						'id'         => [ 'type' => 'integer' ],
						'status'     => [ 'type' => 'string' ],
						'updated_at' => [ 'type' => 'string' ],
					],
				],
				// 逐物件：這個梯次的行程要是這個帳號能編輯的。
				'permission_callback' => static function ( $input ) {
					$departure = Demo_Tours_Departures::find( (int) ( $input['departure_id'] ?? 0 ) );
					return $departure && current_user_can( 'demo_tours_manage', $departure->tour_id );
				},
				'execute_callback'    => static function ( array $input ) {
					// 和後台「改狀態」按鈕同一個服務層：同樣的檢查、通知、記錄與快取清除。
					$result = Demo_Tours_Departures::change_status(
						(int) $input['departure_id'],
						(string) $input['status'],
						[
							'expected_updated_at' => (string) $input['expected_updated_at'],
							'reason'              => (string) ( $input['reason'] ?? '' ),
							'source'              => 'ys-mcp',
						]
					);
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$fresh = Demo_Tours_Departures::find( (int) $input['departure_id'] ); // 讀回
					return [ 'id' => $fresh->id, 'status' => $fresh->status, 'updated_at' => $fresh->updated_at ];
				},
				'meta'                => [
					'annotations'        => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ],
					'ys_capability'      => 'edit_posts',
					'ys_always_approval' => true,
					// 開核准單前：狀態轉換合不合法、樂觀鎖對不對（只讀，不要寫）。
					'ys_validate'        => static function ( $input ) {
						return Demo_Tours_Departures::can_change_status( (int) $input['departure_id'], (string) $input['status'], (string) $input['expected_updated_at'] );
					},
					// 核准頁給人看的預覽（只讀）。
					'ys_preview'         => static function ( $input ) {
						$departure = Demo_Tours_Departures::find( (int) $input['departure_id'] );
						if ( ! $departure ) {
							return null;
						}
						return [
							'summary'  => sprintf( '梯次 #%d（%s）狀態：%s → %s', $departure->id, $departure->start_date, $departure->status, $input['status'] ),
							'rows'     => [
								[ 'label' => '已報名', 'value' => (string) $departure->booked, 'tone' => 'normal' ],
								[ 'label' => '原因', 'value' => (string) ( $input['reason'] ?? '' ), 'tone' => 'normal' ],
							],
							'warnings' => 'cancelled' === $input['status'] && $departure->booked > 0 ? [ '取消會通知已報名的旅客。' ] : [],
						];
					},
				],
			]
		);
	}
);
```

## 5. 給 AI 的說明（相容做法：filter）

用註冊點的模組直接在 `module()` 帶 `summary`、`docs` 這些鍵（第 0.2 節）。不想寫程式的話，用檔案寫說明更簡單：見第 8 節「用檔案寫 SKILLS」（0.3.0-beta.1）。

沒註冊的模組（或要相容舊版 YS MCP）可以用 filter `ys_mcp_module_profile` 補說明，出現在 `module-profile` 與站台模組手冊（`site-modules`）裡。
有註冊的模組也照樣吃這個 filter，但同鍵以註冊為準，`open_post_types` 只看註冊的 `post_types`：

```php
add_filter(
	'ys_mcp_module_profile',
	static function ( array $extra, string $slug ) {
		if ( 'demo-tours' !== $slug ) {
			return $extra;
		}
		$extra['summary']          = '行程與梯次管理。行程在 demo_tours 表，梯次在 demo_departures 表。';
		$extra['operations']       = [
			[ 'ability' => 'demo-tours/departure-status-update', 'description' => '改梯次狀態（取消會通知旅客，要核准）' ],
		];
		$extra['block_docs']       = [ 'demo-tours/departures' => '梯次列表區塊：tourId 留空＝全部行程。' ];
		$extra['readonly_options'] = [ 'demo_tours_payment' ]; // 這些 option 不准用 module-option-patch 改（只能更嚴）
		return $extra;
	},
	10,
	2
);
```

可用的鍵：`summary`、`docs`（Markdown）、`block_docs`（區塊名 => 說明）、`examples`（`[{title, description, markup}]`）、
`operations`（`[{ability|route, description}]`）、`option_docs`、`table_docs`、`readonly_options`、`open_post_types`。YS MCP 只收這些鍵，會截長度、去掉私用區字元。

- `examples`：`markup` 是完整的區塊標記。站上還沒有某個區塊（或某個版型，例如 `kind`、`variant`、`layout` 屬性的某個值）的實例時，
  `module-block-example` 會從這裡找含這個區塊（與版型）的範例回給 AI，標示 `source: profile`（0.2.0-beta.3）。每個版型至少給一個範例最好用。
- `block_docs` 寫陣列屬性的子欄位（0.3.0-beta.7）：用 `屬性[欄位/欄位/…]` 的寫法（例 `items[ref/title/text/media/url/linkText]`，
  分隔可以是 `/`、`,`、`、`、`|` 或空白），核心區塊工具就照它核子欄位（見下方「陣列屬性的子欄位」）。區塊有版型屬性時，
  以 `- 版型：` 開頭的那一行寫的是那個版型的欄位（例 `- picks：指定卡片：items[ref/title/text]`），其他行不分版型；
  前面接英數或 `.` 的不算（`x.items[…]` 是物件屬性 `x` 的鍵）。
- `block_docs` 寫物件屬性的子鍵（0.3.0-beta.8）：用 `屬性.子鍵` 的寫法（例 `x.count`、`x.layout`，子鍵是英數、`_`、`-`，前面接英數、`.` 或 `-` 的不算），
  版型行的規則同上（例 `- picks：指定卡片：items[ref/title]、x.count、x.layout`）。見下方「物件屬性的子鍵」。
- `open_post_types`（0.2.0-beta.3）：模組自己註冊、但 `public` 與 `publicly_queryable` 都是 false 的文章類型，YS MCP 的文章工具
  （清單、讀取、搜尋、修訂版本、meta、REST 通道的 `/wp/v2/<類型>`、頁面建構器與 SEO 工具）預設一律看不到，以免讀到表單、名單這類個資。
  要讓 AI 讀寫，把類型名稱放進這個陣列（最多 20 個）；站台也可以用 filter `ys_mcp_open_post_types` 開放。訂單、優惠券等交易類型開放不了。

**陣列屬性的子欄位**（0.3.0-beta.7，`YSModuleBlockRules::item_check()`）：核心區塊工具（`block-insert`、`block-update`；
`block-pattern-insert` 插的是主題或外掛提供的 pattern，照舊不驗屬性）寫進模組區塊（`module-list` 列得到的模組的區塊）時，`type` 是 `array` 的屬性逐項核對。子欄位的定義取下面的聯集：

| 來源 | 怎麼算 |
|---|---|
| block.json 的 `items` | `items.type` 是項目的形狀（`object`、`array`、字串類）；`items.properties` 的鍵是子欄位，有 `type`／`enum` 的照它核型別（`rich-text` 當 `string`）。不分版型。 |
| block.json 的 `default` | 預設值裡物件項目的鍵。不分版型。 |
| block.json 的 `example.attributes` | 範例裡這個屬性的物件項目的鍵，算範例那個版型的。 |
| 同模組各區塊 block.json 的 `example.innerBlocks`（0.4.0-beta.3） | 裡面這個區塊的實例（遞迴，最多 10 層），照實例自己的版型；依據一樣寫「block.json 的 example」。例：`hero-slider` 的範例裡的 `hero-slide`。 |
| 模組的範本 `.json`（模組資料夾裡 `block.json` 以外的 `.json`，`[名稱, 屬性, 子區塊]` 範本） | 同上，照範本寫的版型。每個區塊看前 400 個實例（0.3.0-beta.8；原本找到 20 個就停，元件庫後面版型的子欄位被當成沒宣告）。 |
| 註冊或 `ys_mcp_module_profile` 的 `examples`、SKILLS 的 `.json` 範例 | 標記裡這個區塊的實例（巢狀的子區塊也算）。SKILLS 範例：0.4.0-beta.3 起標記裡有這個區塊的都算（原本只看 `block` 是它的範例，外層範例裡的子區塊拿不到定義）；標記沒寫版型屬性時用範例的 `kind`，只套在 `block` 就是這個區塊的範例。 |
| SKILLS `.md` 的 code fence（0.4.0-beta.3，依據寫「SKILLS 的 .md 標記」） | 站台層與模組層採用中的 `.md` 本文裡，code fence 內的區塊標記（巢狀的也算）。fence 的資訊字串標了反例（`wrong`、`bad`、`invalid`、`dont`、`don't`、`avoid`、「錯」「不要」「禁止」「反例」）的不算，見 `skills-spec.md` 3.1。 |
| `block_docs` 的 `屬性[欄位/…]` | 見上一段。 |

- **schema 優先**（0.4.0-beta.3）：block.json 有 `items.properties` 時，認得的欄位只有它寫的，範例、預設值、範本裡多寫的不算，依據只寫
  「block.json 的 items.properties」（欄位的形狀照舊參考範例）。物件屬性的 `properties` 同樣（`additionalProperties` 開著時照舊不擋）。
- 站上已有的內容不當定義（0.3.0-beta.7 起就是這樣）：之前寫壞的內容不能變成依據；只在上面全部都沒有定義時，照站上用法給警告。
- 宣告過的頂層屬性（例模組 ys-acme 每個區塊都有的 `acmeDesign`，`type: object`、預設空物件）不會被當成自創屬性；它的子鍵照上面的規則。

- 區塊有版型屬性（`default_kind_attribute()`：`kind`、`variant`、`layout`…）時照版型分開：寫的版型自己有宣告就用「不分版型的＋那個版型的」，
  沒有就用「不分版型的＋全部版型的聯集」。
- **有定義時，沒宣告的子欄位拒收**（錯誤碼 `ys_mcp_block_attrs_invalid`），站上已有內容用過也一樣（之前寫壞的內容不能變成依據）。訊息：
  `wp:ys-acme/sec 的 items（kind=picks） 項目有區塊沒有宣告的欄位：price。這個欄位區塊不認得，不會生效；認得的欄位：ref、title、text、media、url、linkText（依據：block_docs）。`
- 型別：`items.properties` 寫了型別的照型別核；其他欄位照範例的形狀核——文字或數字、清單（`[…]`）、物件（`{…}`）三種，空陣列兩邊都算，
  `null` 一律照收；文字與數字不分（範例常把數字寫成字串）。項目本身的形狀也核（範例都是物件，卻給一段字串 → 拒收）。
- 只知道項目形狀、沒有欄位定義時只核形狀。**只能從站上用法推**（上面都沒有，站上已有內容用過）時維持警告，訊息同一句「這個欄位區塊不認得，不會生效」，
  註明是照站上內容判斷的，並列出認得的欄位；站上也沒用過就不管。
- `type` 是 `object` 的屬性（例 `x`）的子鍵見下一段。

**物件屬性的子鍵**（0.3.0-beta.8，`YSModuleBlockRules::object_check()`）：同一批工具寫進模組區塊時，`type` 含 `object`、值是物件的屬性核第一層子鍵
（例 `ys-acme/sec` 的 `x`）。來源與版型規則同上表，只有兩處不同：block.json 看屬性自己的 `properties`（有 `type`／`enum` 的照它核型別；
`additionalProperties` 是 `true` 或 schema 時不擋沒宣告的子鍵，有宣告的照樣核型別），`block_docs` 看 `屬性.子鍵`（例 `x.count`）。
`default`、`example`、範本、範例裡這個屬性的值（物件）的鍵都算宣告。

- **有定義時，沒宣告的子鍵拒收**（`ys_mcp_block_attrs_invalid`），站上用過也一樣。訊息：
  `wp:ys-acme/sec 的 x（kind=picks） 有區塊沒有宣告的子鍵：price。這個欄位區塊不認得，不會生效；認得的子鍵：count、layout（依據：block_docs）。請照 module-block-get 與 module-block-example 的寫法，不要自創子鍵。`
- 子鍵型別：`properties` 有型別的照型別核（位置寫成 `x.count`）；其他照範例、預設值或範本的形狀核（同陣列子欄位）。
- 值是非空清單（`[…]`）而 `type` 不含 `array` 時拒收（應該是物件）；空陣列照收（WordPress 存檔時會把 `{}` 存成 `[]`）。
- **只能從站上用法推**時給警告（不拒收）：`wp:ys-acme/sec 的 x 有站上沒用過的子鍵：…。這個欄位區塊不認得，不會生效（這個區塊沒有宣告子鍵，是照站上已有的內容判斷的）；認得的子鍵：…。`
  站上也沒用過就不管。只看第一層子鍵（`x.style.color` 的 `color` 不核）。
- 同一套檢查也用在 `post-create`／`post-update` 的 `content`、GreenShift 的頁面寫入、媒體描述、商品描述與 `rest-request`（0.3.0-beta.8，見 guide core）。
- **只擋這次新增或改動的部分**（0.3.0-beta.9）：改既有內容時跟資料庫逐塊比，完全沒變的區塊（區塊名、屬性、自己的 HTML 都相同）不合規只警告；
  `block-update` 的 `attrs_mode=merge` 只擋這次送來的鍵，沿用的舊鍵（例早期留下、渲染用不到的 `x.category`、`lead`）不合規只警告並列出鍵名。
  要清掉：`attrs_mode=replace`，或把鍵設成 `null`，物件子鍵用點路徑（`{"x.category": null}`）。模組更新後改了屬性定義時，舊頁面照樣改得動。
  0.3.0-beta.12 起送來的值也跟區塊原本的屬性比（`merge`、`replace` 都是）：整個值沒變、物件裡子鍵與值都沒變的子鍵（例送回原樣的
  `{"category":"news","core":"a"}`，`core` 是殘留子鍵）、陣列裡跟原本一樣的項目或欄位，不合規只警告並列出殘留的鍵（`x.core`、`items.0.price`）；
  新加的子鍵、值有改的子鍵照擋。陣列項目先整項比（跟位置無關），其他有 `uid`（或 `id`）照 `uid`、沒有照位置找原本的項目，再逐欄位比。
- **不安全的 HTML**（0.3.0-beta.9，`YSHtmlGuard`）：模組區塊的屬性 JSON 逐字串檢查：值是 `javascript:`、`vbscript:`、`data:text/html` 網址、
  字串裡有事件屬性或 `<script>` 這類標籤、原樣放進 HTML 屬性會逃出引號、`{ "name": "onclick", "value": … }` 這種成對寫法，一律拒收（`ys_mcp_unsafe_html`）。
  模組的 render 要自己 escape（`esc_url()`、`esc_attr()`、`wp_kses_post()`），這層檢查只擋 AI 寫進去的，不保護模組自己輸出的 HTML；
  屬性值是 base64 或網址編碼、render 時才解開的寫法，YS MCP 看不出來，模組不要這樣存可執行的內容。
- **前台 CSS 的類別**（0.3.0-beta.9）：模組資料夾裡 `.css` 的類別選擇器會被掃（快取 12 小時、跟著版本與主檔修改時間換），
  GreenShift 的本頁 local 類別取同名時警告 `local_name_in_module_css`。要讓 AI 直接用的類別請宣告 `style_classes`。

沒註冊的模組的設定（option）：名稱用模組自己的前綴（例如 `ys_demo_`，YS MCP 依代稱、Text Domain、常數前綴判斷歸屬），`module-option-patch` 才改得到。
（有註冊的模組只看 `options` 宣告，見第 0 節。）
`ys_` 開頭也可以，但前綴不要和產品型外掛重疊（例如 YS CART 多溫層用 `ys_mt_`、內容權限用 `ys_ca_`）：同一個前綴也屬於已安裝的產品型外掛時，
YS MCP 判定歸屬不明確，一律不准改。金鑰、密碼、權杖類的欄位名稱會被遮蔽且不能改；不想讓 AI 改的整個 option 放進 `readonly_options`。

`register_setting( 群組, 名稱 )` 的名稱：**直接寫字串最可靠**（`register_setting( 'demo', 'ys_demo_settings' )`）。
也支援寫常數（0.2.0-beta.3）：`self::OPTION`、`static::OPTION`、`Foo::OPTION`、`\Ns\Foo::OPTION` 或全域常數，YS MCP 會在模組原始碼裡找
`const OPTION = 'ys_demo_settings';`（或 `define( 'OPTION', '…' )`）換成字串；常數的值要是字串常值，用變數、函式或字串串接組出來的找不到。
找不到時那個設定不會被當成模組的設定（`module-options-get` 看不到、`module-option-patch` 改不了）。

YS MCP 掃原始碼的結果快取 12 小時。外掛版本或主檔修改時間沒變、只改了其他 PHP 檔時，`module-*` 工具呼叫時會比對模組資料夾的檔案指紋
（PHP 與 block.json 的路徑、修改時間、大小；略過 vendor、node_modules，最多 2000 檔、6 層），不同就重掃。

## 6. 改用 REST 路由時

- 路由放在模組自己的命名空間（例如 `demo-tours/v1`），`permission_callback` 一樣要逐物件檢查。
- 路徑不要含 install、activate、refund、payment、checkout、password、token、secret 這類字：YS MCP 會拒絕用寫入方法呼叫。
- GET 讀、POST／PUT／PATCH 寫、DELETE 刪；DELETE 預設要核准。回應裡的秘密欄位會被遮蔽、過長會截短。
- REST 沒有 annotations、預覽與開單前驗證，要「核准頁看得懂」的操作請用 ability。

## 7. 不要做的事

- 不要註冊「執行任意 SQL」「寫任意資料表」「寫任意 option」這種泛用 ability。
- 不要把 `permission_callback` 寫成 `__return_true`。
- 不要在 ability 名稱用 `ys-mcp/` 命名空間（那是 YS MCP 自己的，不會被當成模組的 ability）。
- 不要在註冊點宣告別的外掛的東西（文章類型、option、資料表、meta、ability）：會被拒收；要讓 AI 用別的外掛的功能，請那個外掛自己註冊。

## 8. 用檔案寫 SKILLS（0.3.0-beta.1）

在外掛（或主題）根目錄建 `ys-mcp-skills/`，放 Markdown 說明與 `.json` 區塊範例，YS MCP 就會讀（啟用中的外掛與主題都讀，
和模組偵測無關，產品型外掛也可以用）。不用寫任何 PHP，也不會被執行。完整規格見 `docs/skills-spec.md`。

```
demo-tours/
├── demo-tours.php
└── ys-mcp-skills/
    ├── departures.md          # 一份說明＝一個 skill
    ├── booking-rules.md
    └── examples/
        └── departures.json    # 區塊範例（最多一層子資料夾）
```

`departures.md`：

```markdown
---
name: demo-tours-departures
description: 梯次列表區塊怎麼放：tourId 留空＝全部行程，取消的梯次不顯示。
applies_to:
  blocks: [demo-tours/departures]
  post_types: [page]
order: 10
---

# 梯次列表區塊

- 放在頁面主欄，外層用 core/group（constrained）。
- `tourId` 留空列全部行程；指定行程時填行程的文章 ID。
- 狀態是「已取消」的梯次不會出現，不必在內容裡另外說明。
```

`booking-rules.md`（沒寫 `applies_to`＝整站通用，AI 連線時就會看到這一句 description）：

```markdown
---
name: demo-tours-booking-rules
description: 改梯次狀態前一定要讀：取消會寄信通知旅客，只能用 demo-tours/departure-status-update 改。
---

# 改梯次的規矩
……
```

`examples/departures.json`（`module-block-example` 在站上還沒有實例時會先給這些範例，標 `source: skill`）：

```json
[
  {
    "title": "全部行程的梯次列表",
    "description": "放在行程總覽頁。",
    "block": "demo-tours/departures",
    "markup": "<!-- wp:demo-tours/departures {\"tourId\":0} /-->"
  }
]
```

規則重點：

- `name` 小寫英數與連字號（1～64 字），建議用模組代稱開頭以免和別人撞名；`description` 一行、300 字內，寫「什麼時候該讀」。
- 同名時站方的 `wp-content/ys-mcp-skills/` 蓋過模組的版本（站方可以覆寫你的說明），模組的又蓋過 YS MCP 內附的指引。
- 一層子資料夾、每個資料夾 50 檔、單檔 200 KB、合計 1 MB；符號連結不跟隨；檔名不要含 secret、password、token、key 這類字（會被當成敏感檔不讀）。
- 不要放密碼或金鑰：有 `skill-get` 授權的 AI 都讀得到（像金鑰的字串會遮蔽，但只是防呆）。
- 寫錯的檔不會被採用，錯誤列在後台「MCP 系統設定 → SKILLS」與 `skills-list` 的 `errors`。
