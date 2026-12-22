<?php
/**
 * 自建模組工具包（v0.2 W3，設計稿 §3）：自動找出這個站自己寫的模組並學會怎麼用
 *
 * 永遠註冊（只要 YS MCP 開著）；站上沒有模組時各工具回空清單。
 * 九個工具只有 module-option-patch 寫入（永遠要核准）；沒有任何資料表寫入工具——資料改動只走模組自己註冊的
 * Abilities（授權頁歸在模組名下）或 REST 路由（W1 受控通道）。
 *
 * @package YangSheep\MCP\Tools\Modules
 */

namespace YangSheep\MCP\Tools\Modules;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSModulesPack extends YSAbstractPack {

	public function slug(): string {
		return 'module';
	}

	public function label(): string {
		return '自建模組';
	}

	public function description(): string {
		return '自動找出這個站自己寫的模組（區塊、設定、資料表、後台頁），照站上的真實寫法組頁、經核准改模組設定、唯讀查模組資料。';
	}

	public function dependency(): bool {
		return true;
	}

	public function guides(): array {
		return [ 'modules', 'site-modules' ];
	}

	public function guide_meta(): array {
		return [
			'modules'      => [ '自建模組的用法', '怎麼用這個站自己寫的模組：先讀站台模組手冊、找區塊範例、照範例組頁、設定走核准、資料只走模組自己的工具。' ],
			'site-modules' => [ '這個站的模組手冊', '即時產生：這個站偵測到的自建模組、各自的區塊、版型、內容類型、資料操作（管理員另外看得到設定、資料表、後台頁）。' ],
		];
	}

	public function dynamic_guide( string $slug ): ?string {
		return 'site-modules' === $slug ? YSModuleGuide::render() : null;
	}

	public function categories(): array {
		return [
			'ys-mcp-module-settings' => '自建模組：設定',
			'ys-mcp-module-data'     => '自建模組：資料（唯讀）',
		];
	}

	public function abilities(): array {
		$module = [
			'type'        => 'string',
			'description' => '模組代稱（module-list 的 slug）。',
			'maxLength'   => 120,
		];
		$tool   = static function ( string $label, string $description, array $properties, array $required, $execute, string $capability, array $more = [] ): array {
			$schema = [
				'type'                 => 'object',
				'properties'           => [] === $properties ? new \stdClass() : $properties,
				'additionalProperties' => false,
			];
			if ( [] !== $required ) {
				$schema['required'] = $required;
			} else {
				$schema['default'] = [];
			}
			return $more + [
				'label'        => $label,
				'description'  => $description,
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => $capability,
				'input_schema' => $schema,
				// module-* 工具呼叫時才比對模組檔案指紋（0.2.0-beta.3）：同版本更新也讀得到新的 option、設定與區塊。
				'execute'      => static function ( $input = null ) use ( $execute ) {
					YSModuleRegistry::verify_sources();
					return call_user_func( $execute, $input );
				},
				'permission'   => 'manage_options' === $capability ? [ YSModuleTools::class, 'can_manage' ] : [ YSModuleTools::class, 'can_read' ],
			];
		};
		$scalar = [ 'string', 'number', 'integer', 'boolean', 'null' ];

		return [
			'list'           => $tool(
				'列出這個站的自建模組',
				'先呼叫：自動偵測到的自建模組（ys- 外掛、作者 YANGSHEEP、自家網域、子主題）、偵測原因、各有多少區塊／版型／內容類型／資料操作（管理員另外看到設定、資料表、後台頁數）。每個站不一樣。refresh=true 重建快取。',
				[ 'refresh' => [ 'type' => 'boolean', 'description' => '強制重建偵測快取（剛裝新模組或改版時）。' ] ],
				[],
				[ YSModuleTools::class, 'list_modules' ],
				'edit_posts'
			),
			'profile'        => $tool(
				'讀取模組側寫',
				'一個模組的完整側寫：區塊（屬性、預設值、放哪裡、站上用幾次）、版型、短代碼、內容類型與註冊的 meta、REST 路由與授權、模組的 Abilities、文件；管理員另外看到 option、資料表、後台頁。sections 可只取部分。',
				[
					'module'   => $module,
					'sections' => [
						'type'        => 'array',
						'items'       => [ 'type' => 'string', 'enum' => YSModuleTools::SECTIONS ],
						'maxItems'    => 12,
						'description' => '只取這些段落（預設全部）。',
					],
				],
				[ 'module' ],
				[ YSModuleTools::class, 'profile' ],
				'edit_posts'
			),
			'block-get'      => $tool(
				'讀取模組區塊定義',
				'一個模組區塊：block.json 全文、區塊註解骨架、站上已用過的屬性鍵、模組提供的說明（或 README 相關段落）、版型類屬性（kind、variant…）在站上用過的值。',
				[ 'name' => [ 'type' => 'string', 'description' => '區塊名（例 ys-acme/page-hero）。', 'maxLength' => 191 ] ],
				[ 'name' ],
				[ YSModuleTools::class, 'block_get' ],
				'edit_posts'
			),
			'block-example'  => $tool(
				'模組區塊在站上的真實寫法',
				'從站上既有頁面找這個區塊的真實用法（首頁、頁面優先）：完整標記（含子區塊）、包好外層容器的標記、子區塊結構、放在哪個父區塊、各屬性出現次數。組頁時照抄結構、換內容。kind 只看某個版型（版型屬性預設自動判斷，或用 kind_attribute 指定）。站上沒有這個區塊（＋版型）的實例時，先給 ys-mcp-skills/ 的 .json 範例（skill_examples，source=skill），再給模組 ys_mcp_module_profile 的 extra.examples（profile_examples，source=profile），再給模組範本檔與 block.json 的 example。不是自建模組的區塊只要有 skill 範例也回。',
				[
					'name'           => [ 'type' => 'string', 'description' => '區塊名。', 'maxLength' => 191 ],
					'kind'           => [ 'type' => 'string', 'description' => '只找這個版型值的實例（例 split）。', 'maxLength' => 60 ],
					'kind_attribute' => [ 'type' => 'string', 'description' => '版型屬性名（預設自動找 kind、variant、layout…）。', 'maxLength' => 64 ],
					'limit'       => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'description' => '最多幾個範例（預設 3）。' ],
					'post_status' => [ 'type' => 'string', 'enum' => [ 'publish', 'any' ], 'description' => 'publish（預設）或 any（只算你能編輯的）。' ],
					'wrap_depth'  => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 4, 'description' => 'wrapped_markup 包幾層外層容器（預設 2）。' ],
				],
				[ 'name' ],
				[ YSModuleTools::class, 'block_example' ],
				'edit_posts'
			),
			'files'          => $tool(
				'讀取模組說明文件',
				'列出或讀取模組裡的說明文件（只限 .md、.txt、.json，200 KB 內，不含像金鑰的檔名）。不提供修改。',
				[
					'module' => $module,
					'path'   => [ 'type' => 'string', 'description' => '相對路徑（例 README.md）；不給就回檔案清單。', 'maxLength' => 255 ],
				],
				[ 'module' ],
				[ YSModuleTools::class, 'files' ],
				'manage_options'
			),
			'options-get'    => $tool(
				'讀取模組設定',
				'模組擁有的 option（依前綴推斷或 register_setting）：大小、型別、可不可以改、模組註冊的格式、value_hash（改設定時要帶）；值裡的秘密遮蔽，大的值要帶 option 才回。',
				[
					'module' => $module,
					'option' => [ 'type' => 'string', 'description' => '只讀這一個（回完整值，上限 256 KB）。', 'maxLength' => 191 ],
				],
				[ 'module' ],
				[ YSModuleOptionTools::class, 'get' ],
				'manage_options',
				[ 'category' => 'ys-mcp-module-settings' ]
			),
			'option-patch'   => $tool(
				'修改模組設定（只改葉節點）',
				'改模組 option 裡既有的葉節點（字串、數字、布林）：path 是鍵的路徑（例 ["retention_days"]、["pages", 0]）。型別不能變；新增或刪除鍵只有模組用 register_setting 宣告的格式允許時才行；遮蔽值不能寫回；模組自己的 ys_ 設定可以改，產品型外掛（YS CART 與 add-on、YS MENU、YS MCP、Hub Client）與核心、金流物流的設定在保護清單裡不能改。要帶 module-options-get 的 value_hash 當 expected_hash。永遠要網站管理員核准，核准單列出每一個「前 → 後」。',
				[
					'module'        => $module,
					'option'        => [ 'type' => 'string', 'maxLength' => 191 ],
					'expected_hash' => [ 'type' => 'string', 'maxLength' => 64, 'description' => 'module-options-get 的 value_hash。' ],
					'changes'       => [
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => YSModuleOptionPatch::MAX_CHANGES,
						'items'    => [
							'type'                 => 'object',
							'properties'           => [
								'path'   => [
									'type'     => 'array',
									'minItems' => 1,
									'maxItems' => YSModuleOptionPatch::MAX_DEPTH,
									'items'    => [ 'type' => [ 'string', 'integer' ] ],
								],
								'value'  => [ 'type' => $scalar ],
								'delete' => [ 'type' => 'boolean' ],
							],
							'required'             => [ 'path' ],
							'additionalProperties' => false,
						],
					],
				],
				[ 'module', 'option', 'expected_hash', 'changes' ],
				[ YSModuleOptionTools::class, 'patch' ],
				'manage_options',
				[
					'category'        => 'ys-mcp-module-settings',
					'risk'            => YSAbilityPolicy::RISK_WRITE,
					'changes_options' => true,
					'always_approval' => true,
					'idempotent'      => true,
					'validate'        => [ YSModuleOptionTools::class, 'validate' ],
					'preview'         => [ YSModuleOptionTools::class, 'preview' ],
				]
			),
			'table-describe' => $tool(
				'讀取模組資料表結構',
				'模組自有資料表的欄位、索引、筆數，與哪些欄位是個資（預設遮蔽）或秘密（永遠遮蔽）。',
				[
					'module' => $module,
					'table'  => [ 'type' => 'string', 'description' => '表名（全名或去掉資料表前綴）。', 'maxLength' => 64 ],
				],
				[ 'module', 'table' ],
				[ YSModuleTableTools::class, 'describe' ],
				'manage_options',
				[ 'category' => 'ys-mcp-module-data' ]
			),
			'table-query'    => $tool(
				'查詢模組資料表（唯讀）',
				'唯讀查模組自有資料表：條件（eq、ne、gt、gte、lt、lte、between、in、is_null、not_null、starts_with、contains，最多 10 個，AND）、排序（最多 3 欄）、LIMIT ≤ 100。長文字、JSON、二進位欄位只能用 is_null／not_null，不能排序；有個資欄位的表，文字欄位要 show_pii=true 才能篩選或排序。個資欄位預設遮蔽，show_pii=true 才顯示；秘密欄位永遠遮蔽。沒有寫入：要改資料請用模組自己的工具或 REST 路由。',
				[
					'module'   => $module,
					'table'    => [ 'type' => 'string', 'maxLength' => 64 ],
					'columns'  => [
						'type'     => 'array',
						'items'    => [ 'type' => 'string', 'maxLength' => 64 ],
						'maxItems' => 80,
					],
					'where'    => [
						'type'     => 'array',
						'maxItems' => YSModuleTableQuery::MAX_CONDITIONS,
						'items'    => [
							'type'                 => 'object',
							'properties'           => [
								'column' => [ 'type' => 'string', 'maxLength' => 64 ],
								'op'     => [ 'type' => 'string', 'enum' => [ 'eq', 'ne', 'gt', 'gte', 'lt', 'lte', 'between', 'in', 'is_null', 'not_null', 'starts_with', 'contains' ] ],
								'value'  => [ 'type' => $scalar ],
								'values' => [
									'type'     => 'array',
									'items'    => [ 'type' => [ 'string', 'number', 'integer' ] ],
									'maxItems' => YSModuleTableQuery::MAX_IN,
								],
							],
							'required'             => [ 'column', 'op' ],
							'additionalProperties' => false,
						],
					],
					'order_by' => [
						'type'     => 'array',
						'maxItems' => YSModuleTableQuery::MAX_ORDER,
						'items'    => [
							'type'                 => 'object',
							'properties'           => [
								'column'    => [ 'type' => 'string', 'maxLength' => 64 ],
								'direction' => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ] ],
							],
							'required'             => [ 'column' ],
							'additionalProperties' => false,
						],
					],
					'limit'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => YSModuleTableQuery::MAX_LIMIT ],
					'offset'   => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => YSModuleTableQuery::MAX_OFFSET ],
					'show_pii' => [ 'type' => 'boolean', 'description' => '顯示個資欄位（預設 false）。' ],
				],
				[ 'module', 'table' ],
				[ YSModuleTableTools::class, 'query' ],
				'manage_options',
				[ 'category' => 'ys-mcp-module-data' ]
			),
		];
	}
}
