<?php
/**
 * greenshift 工具包（規格 §1）
 *
 * 唯讀：site-info、classes-list、class-get、palette-get、page-read、markup-validate、local-css-audit。
 * 寫入：page-create（只建草稿）、block-update、local-css-set；破壞性：page-write（整頁）、class-upsert（全站；1.4.0 起不在「永遠要核准」，
 * 新授權預設要核准，管理員可以改自動，本人依核准規則可以核准自己的單）。
 * 寫入一律拒收 inline style、<style>、<script>、事件屬性；CSS 拒收 <、@import、expression() 等（規格 §1.3）。
 *
 * @package YangSheep\MCP\Tools\GreenShift
 */

namespace YangSheep\MCP\Tools\GreenShift;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSGreenShiftPack extends YSAbstractPack {

	public function slug(): string {
		return 'greenshift';
	}

	public function label(): string {
		return 'GreenShift';
	}

	public function description(): string {
		return 'GreenShift 區塊頁面：查全域類別與調色盤、讀頁面區塊、驗證、建草稿、改區塊、寫本頁 local 類別、整頁替換、新增或修改全域類別。';
	}

	public function dependency(): bool {
		return YSGsEnvironment::available();
	}

	public function guides(): array {
		return [ 'greenshift' ];
	}

	public function abilities(): array {
		$empty      = [
			'type'                 => 'object',
			'properties'           => [],
			'additionalProperties' => false,
			'default'              => [],
		];
		$post_id    = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '頁面或文章 ID。',
		];
		$hash       = [
			'type'        => 'string',
			'description' => 'greenshift-page-read 回傳的 content_hash（樂觀鎖：讀取後被改過就拒絕寫入）。',
		];
		$css_hash   = [
			'type'        => 'string',
			'description' => 'greenshift-page-read 回傳的 css_hash（本頁 local CSS 的樂觀鎖）。',
		];
		$markup     = [
			'type'        => 'string',
			'description' => '區塊標記（<!-- wp:greenshift-blocks/element {...} --> …）。只寫 className 引用類別；dynamicGClasses 由伺服器補，不用自己寫。不能有 style=、<style>、<script>、on* 屬性。',
		];
		$local_item = [
			'type'                 => 'object',
			'properties'           => [
				'name'      => [
					'type'        => 'string',
					'description' => 'local 類別名（^[a-z][a-z0-9-]{2,40}$，建議以頁面代稱開頭，例 pg-about-hero；不可與全域類別、模組類別同名，不可用模組的保留前綴（site-info 的 reserved_prefixes）開頭）。',
				],
				'css'       => [
					'type'        => 'string',
					'description' => '只准以 .name 開頭的規則，可含 @media (max-width:…)。顏色用調色盤三層變數。',
				],
				'extra_css' => [
					'type'        => 'string',
					'description' => '選填：@keyframes 等無法對應屬性的 CSS，用 {CURRENT} 代表這個類別。',
				],
				'tag'       => [
					'type'        => 'string',
					'description' => '選填：主要用在哪個標籤（例 section、h2）。',
				],
				'remove'    => [
					'type'        => 'boolean',
					'description' => 'true＝刪掉這個 local 類別（不用給 css）。',
				],
			],
			'required'             => [ 'name' ],
			'additionalProperties' => false,
		];

		return [
			'site-info'       => [
				'label'        => 'GreenShift 環境',
				'description'  => '開工前先呼叫：GreenShift 版本、local CSS 輸出方式、斷點、全域類別數量（依前綴；撞到模組類別或保留前綴的 global_conflict_count、global_conflicts 與 global_conflict_note）、舊式全域類別（legacy_class_count、撞到模組的 legacy_conflicts 與 legacy_note：不是 class-upsert 管的條目，GreenShift 照樣輸出）、模組宣告的樣式類別數量與來源模組、模組的保留前綴（reserved_prefixes：這些開頭的類別由模組自己輸出，不要手寫或另外定義；寫入時 className、dynamicGClasses 用了這些開頭、又不是模組宣告的類別一律拒收，GreenShift 全域類別有同名的也一樣）、主題、調色盤來源、驗證模式、全域類別的命名法則（class_naming）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $empty,
				'execute'      => [ YSGsReadTools::class, 'site_info' ],
				'permission'   => [ YSGsReadTools::class, 'can_read' ],
			],
			'classes-list'    => [
				'label'        => '列出可用類別',
				'description'  => '寫任何區塊前先查：列出 GreenShift 全域類別（source=global；標籤、重點樣式摘要；撞到模組類別或保留前綴的標 conflicts_with_module 與 warning）、舊式全域類別（source=global_legacy、readonly：站上原本就有、不是 AI 建的，GreenShift 照樣輸出，沒撞到模組的可以引用、不能改；撞到模組類別或保留前綴的標 conflicts_with_module 與 warning）與模組用 ys_mcp_register 宣告的樣式類別（source=module、readonly：說明、群組、parent 外層類別、modifiers 修飾類別、範例；樣式在模組自己的 CSS，不附 CSS、不能用 class-upsert 改），以及各模組的保留前綴（reserved_prefixes：這些開頭的類別只能用 source=module 列出的，全域類別裡有同名的也不行）。回傳的 hash 是 greenshift-class-upsert 的 expected_option_hash。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'source'      => [ 'type' => 'string', 'enum' => [ 'all', 'global', 'global_legacy', 'module' ], 'description' => 'all（預設，全域類別在前、舊式全域類別其次、模組類別在後）、global（只列 class-upsert 管的全域類別）、global_legacy（只列舊式全域類別）或 module（只列模組類別）。' ],
						'module'      => [ 'type' => 'string', 'description' => '只列這個模組代稱宣告的類別（不列全域類別與舊式全域類別）。' ],
						'prefix'      => [ 'type' => 'string', 'description' => '只列這個開頭的類別（舊式全域類別比對 names）；不給＝全部。' ],
						'search'      => [ 'type' => 'string', 'description' => '關鍵字：全域類別比對名稱與 CSS；舊式全域類別比對 names、label 與 CSS；模組類別比對名稱、說明、群組、parent、modifiers。' ],
						'tag'         => [ 'type' => 'string', 'description' => '只列這個標籤的全域類別（例 h2；給了就不列模組類別）。' ],
						'include_css' => [ 'type' => 'boolean', 'description' => '是否附全域類別的完整 CSS（預設 false；模組類別一律不附）。' ],
						'page'        => [ 'type' => 'integer', 'minimum' => 1, 'description' => '頁碼（1 起）。' ],
						'per_page'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => YSGsReadTools::CLASSES_PER_PAGE_MAX, 'description' => '每頁筆數（預設 ' . YSGsReadTools::CLASSES_PER_PAGE . '，最多 ' . YSGsReadTools::CLASSES_PER_PAGE_MAX . '）。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSGsReadTools::class, 'classes_list' ],
				'permission'   => [ YSGsReadTools::class, 'can_read' ],
			],
			'class-get'       => [
				'label'        => '讀取全域類別',
				'description'  => '改全域類別前先看：完整定義、這一筆的 hash（class-upsert 的 expected_class_hash）、哪些頁面在用、站台級 CSS 有沒有引用。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'value'       => [ 'type' => 'string', 'description' => '類別名（例 lumo-card）。' ],
						'with_usage'  => [ 'type' => 'boolean', 'description' => '是否查使用處（預設 true）。' ],
						'usage_limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => '使用處最多列幾筆（預設 50）。' ],
					],
					'required'             => [ 'value' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSGsReadTools::class, 'class_get' ],
				'permission'   => [ YSGsReadTools::class, 'can_read' ],
			],
			'palette-get'     => [
				'label'        => '讀取調色盤',
				'description'  => '回傳 Blocksy 調色盤每一格的色碼與可直接貼進 CSS 的三層變數字串（var(--wp--preset--color--palette-color-N, var(--theme-palette-color-N, #hex))）。這是設定值。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $empty,
				'execute'      => [ YSGsReadTools::class, 'palette_get' ],
				'permission'   => [ YSGsReadTools::class, 'can_read' ],
			],
			'page-read'       => [
				'label'        => '讀取 GreenShift 頁面',
				'description'  => '改頁面前先讀：區塊樹（路徑、id、標籤、類別分 global／local／module（模組宣告的類別）／unknown、文字摘要）、本頁 local CSS、寫入要用的 content_hash 與 css_hash、是否有人正在編輯。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'    => $post_id,
						'format'     => [ 'type' => 'string', 'enum' => [ 'tree', 'raw', 'both' ], 'description' => 'tree（預設）、raw（原始標記）或 both。' ],
						'max_text'   => [ 'type' => 'integer', 'minimum' => 20, 'maximum' => 2000, 'description' => '每段文字摘要最多幾字（預設 120）。' ],
						'block_path' => [ 'type' => 'string', 'description' => '只讀這個路徑的子樹（例 0.2）。' ],
					],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSGsReadTools::class, 'page_read' ],
				'permission'   => [ YSGsReadTools::class, 'can_edit_post' ],
			],
			'markup-validate' => [
				'label'        => '驗證區塊與 CSS',
				'description'  => '不寫入，只檢查：區塊標記、local CSS、全域類別 CSS 是否會被寫入工具拒收，並回傳伺服器補完 dynamicGClasses 後的標記。驗過就能寫。類別用了模組保留前綴、又不是模組宣告的（module_reserved_prefix）是錯誤；這裡沒有舊內容可比，全部當新寫的。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'markup'     => $markup,
						'local_css'  => [ 'type' => 'array', 'items' => $local_item, 'maxItems' => 20 ],
						'global_css' => [
							'type'                 => 'object',
							'properties'           => [
								'value' => [ 'type' => 'string' ],
								'css'   => [ 'type' => 'string' ],
							],
							'additionalProperties' => false,
						],
						'post_id'    => [ 'type' => 'integer', 'minimum' => 1, 'description' => '選填：把這頁已定義的 local 類別算進「已定義」。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSGsReadTools::class, 'markup_validate' ],
				'permission'   => [ YSGsReadTools::class, 'can_validate' ],
			],
			'local-css-audit' => [
				'label'        => '檢查本頁 local CSS',
				'description'  => '找出「現在看起來正常、在編輯器一存檔就會掉樣式」的地方：meta 有但區塊沒有的 local 類別、區塊有但 meta 沒有的、同名不同內容的、用到 Classic 全域類別的、沒定義的類別。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'post_id' => $post_id ],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSGsReadTools::class, 'local_css_audit' ],
				'permission'   => [ YSGsReadTools::class, 'can_edit_post' ],
			],
			'page-create'     => [
				'label'        => '建立 GreenShift 草稿頁',
				'description'  => '用既有類別組一個新頁，固定存成草稿（發佈由使用者決定）。可同時送本頁 local 類別。回傳預覽網址與之後寫入要用的 content_hash、css_hash。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'title'     => [ 'type' => 'string', 'description' => '標題。' ],
						'post_type' => [ 'type' => 'string', 'description' => 'page（預設）、post 或公開的自訂類型。' ],
						'markup'    => $markup,
						'local_css' => [ 'type' => 'array', 'items' => $local_item, 'maxItems' => 20 ],
						'template'  => [ 'type' => 'string', 'description' => '選填：頁面範本檔名。' ],
						'parent'    => [ 'type' => 'integer', 'minimum' => 1, 'description' => '選填：上層頁面 ID。' ],
					],
					'required'             => [ 'title', 'markup' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSGsWriteTools::class, 'page_create' ],
				'permission'   => [ YSGsWriteTools::class, 'can_create' ],
			],
			'block-update'    => [
				'label'        => '修改一個區塊',
				'description'  => '只換頁面中的一個區塊（含子區塊），其他內容一個字元都不動。用 block_id（區塊 id／localId）或 block_path 指定；markup 最外層必須是單一區塊。會觸發其他外掛的存檔動作（例如自動翻譯）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'       => $post_id,
						'block_id'      => [ 'type' => 'string', 'description' => '區塊的 id 或 localId。' ],
						'block_path'    => [ 'type' => 'string', 'description' => '沒有 id 的區塊用路徑（page-read 的 path，例 0.2.1）。' ],
						'markup'        => $markup,
						'expected_hash' => $hash,
					],
					'required'             => [ 'post_id', 'markup', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSGsWriteTools::class, 'block_update' ],
				'permission'   => [ YSGsReadTools::class, 'can_edit_post' ],
			],
			'local-css-set'   => [
				'label'        => '設定本頁 local 類別',
				'description'  => '新增、修改或刪除本頁專屬的 local 類別（背景圖、某張圖比例、一次性間距）。會同時更新本頁 CSS 與使用它的區塊的 dynamicGClasses，兩者一起成功或一起還原。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'           => $post_id,
						'classes'           => [ 'type' => 'array', 'items' => $local_item, 'minItems' => 1, 'maxItems' => 20 ],
						'expected_hash'     => $hash,
						'expected_css_hash' => $css_hash,
					],
					'required'             => [ 'post_id', 'classes', 'expected_hash', 'expected_css_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSGsWriteTools::class, 'local_css_set' ],
				'permission'   => [ YSGsReadTools::class, 'can_edit_post' ],
			],
			'page-write'      => [
				'label'        => '整頁替換 GreenShift 內容',
				'description'  => '整頁重組（大改版）；小改請用 greenshift-block-update。已發佈頁面立即生效，修改前的內容存成修訂版。新內容區塊數不到原本一半時要 allow_shrink: true。會觸發其他外掛的存檔動作（例如自動翻譯）。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'           => $post_id,
						'markup'            => $markup,
						'local_css'         => [ 'type' => 'array', 'items' => $local_item, 'maxItems' => 20 ],
						'expected_hash'     => $hash,
						'expected_css_hash' => $css_hash,
						'allow_shrink'      => [ 'type' => 'boolean', 'description' => '新內容區塊數不到原本一半時必須 true。' ],
					],
					'required'             => [ 'post_id', 'markup', 'expected_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSGsWriteTools::class, 'page_write' ],
				'permission'   => [ YSGsReadTools::class, 'can_edit_post' ],
				'validate'     => [ YSGsWriteTools::class, 'validate_page_write' ],
				'preview'      => [ YSGsWriteTools::class, 'preview_page_write' ],
			],
			'class-upsert'    => [
				'label'        => '新增或修改全域類別',
				'description'  => '新增或修改 GreenShift 全域類別，全站所有用到它的頁面立即生效。名稱照站上既有的命名自己決定（命名法則見 site-info 的 class_naming：站台前綴-元件-部位，例 lumo-card-title；太通用的開頭例 card-、btn- 不收），不能跟站上原本就有的類別或模組宣告的樣式類別（classes-list 的 source=module，含 modifiers）同名，也不能用模組的保留前綴（reserved_prefixes）開頭，也不能是模組前台 .css 裡的類別選擇器（class_in_module_css，例如模組 CSS 裡的 ys-sec：全站生效會蓋掉模組的樣式）。新增時 expected_class_hash 填 "new"；修改時填 greenshift-class-get 的 hash。不提供刪除與改名（改名＝新增一個再改頁面）。GreenShift 自己的類別清單 greenshift_global_classes 存在時一併依 value 換掉或補上（回應 global_classes_copy）。',
				// 1.4.0：不在「永遠要核准」（站主自己維護全站外觀）。寫入前沒有可以還原的快照、也沒有還原工具（只有核准單預覽看得到改之前的 CSS，
				// 讀回失敗才自動換回），所以維持破壞性：新授權預設要核准，管理員可以改自動，本人依核准規則可以核准自己的單。
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_theme_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'value'                => [ 'type' => 'string', 'description' => '類別名（例 lumo-card-note）。' ],
						'css'                  => [ 'type' => 'string', 'description' => '主規則（只准 .value 開頭，可含 :hover 與 @media (max-width:…)）。' ],
						'selectors'            => [
							'type'  => 'array',
							'items' => [
								'type'                 => 'object',
								'properties'           => [
									'value' => [ 'type' => 'string', 'description' => '子選擇器，以空白（後代，例 " li"）或 : 開頭。' ],
									'css'   => [ 'type' => 'string', 'description' => '完整規則（.value 加子選擇器開頭）。' ],
								],
								'required'             => [ 'value', 'css' ],
								'additionalProperties' => false,
							],
							'maxItems' => 20,
						],
						'extra_css'            => [ 'type' => 'string', 'description' => '選填：@keyframes 等，用 {CURRENT} 代表這個類別。' ],
						'tag'                  => [ 'type' => 'string', 'description' => '選填：主要用在哪個標籤（預設 div）。' ],
						'expected_class_hash'  => [ 'type' => 'string', 'description' => '新增填 "new"；修改填 greenshift-class-get 的 hash。' ],
						'expected_option_hash' => [ 'type' => 'string', 'description' => 'greenshift-classes-list 回傳的 hash。' ],
					],
					'required'             => [ 'value', 'css', 'expected_class_hash', 'expected_option_hash' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSGsWriteTools::class, 'class_upsert' ],
				'permission'   => [ YSGsWriteTools::class, 'can_upsert' ],
				'validate'     => [ YSGsWriteTools::class, 'validate_class_upsert' ],
				'preview'      => [ YSGsWriteTools::class, 'preview_class_upsert' ],
			],
		];
	}
}
