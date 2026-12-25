<?php
/**
 * jetengine 工具包（1.4.0）：JetEngine 啟用時才註冊
 *
 * - CCT（Custom Content Types 模組開著才有）：jetengine-cct-list、jetengine-cct-items-list（讀）、
 *   jetengine-cct-item-save（寫入，預設要核准；清空欄位或 repeater 變少升級為破壞性）、jetengine-cct-item-delete（破壞性，一律核准）。
 * - 選項頁：jetengine-options-pages-list、jetengine-options-get（讀）、jetengine-options-update（寫入，預設要核准）。
 * - Query Builder：jetengine-queries-list（讀）。
 * - Relations：jetengine-relations-list、jetengine-relation-get（讀）、jetengine-relation-update（寫入，預設要核准；移除或取代連結升級為破壞性）。
 * - Listing：jetengine-listings-list（讀；Elementor 做的 listing 文件交給 Elementor 工具包編）。
 * - meta box 欄位：YSJetMetaProvider 掛在 filter ys_mcp_field_providers（文章、分類詞、使用者的 meta box 欄位交給欄位層讀寫）。
 *
 * @package YangSheep\MCP\Tools\JetEngine
 */

namespace YangSheep\MCP\Tools\JetEngine;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSJetEnginePack extends YSAbstractPack {

	/** fields／values 裡每個值可以是任何 JSON 型別（實際檢查照 JetEngine 的欄位定義做）。 */
	private const ANY = [ 'type' => [ 'string', 'number', 'integer', 'boolean', 'array', 'object', 'null' ] ];

	/** CCT 代稱。 */
	private const CCT_SLUG = [
		'type'        => 'string',
		'pattern'     => '^[a-z0-9_-]{1,64}$',
		'description' => '內容類型代稱（slug），用 jetengine-cct-list 查。',
	];

	/** 選項頁代稱。 */
	private const PAGE_SLUG = [
		'type'        => 'string',
		'pattern'     => '^[a-z0-9_-]{1,100}$',
		'description' => '選項頁代稱（slug），用 jetengine-options-pages-list 查。',
	];

	/** CCT 的樂觀鎖（舊的寫法，可以跟 expected_hash 並用）。 */
	private const EXPECTED_MODIFIED = [
		'type'        => 'string',
		'pattern'     => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$',
		'description' => 'jetengine-cct-items-list 回的這筆 cct_modified（樂觀鎖的舊寫法；cct_modified 是空的資料改用 expected_hash）。',
	];

	/** CCT 的樂觀鎖（整列內容的 hash，建議用）。 */
	private const EXPECTED_HASH = [
		'type'        => 'string',
		'pattern'     => '^[a-f0-9]{32}$',
		'description' => 'jetengine-cct-items-list 回的這筆 hash，原樣帶上（樂觀鎖，建議用這個；這筆任何欄位被改過就會拒絕）。',
	];

	/** 關聯 ID。 */
	private const RELATION_ID = [
		'type'        => 'integer',
		'minimum'     => 1,
		'maximum'     => 999999999,
		'description' => '關聯 ID，用 jetengine-relations-list 查。',
	];

	/**
	 * 主檔在 plugins_loaded 呼叫：JetEngine 有載入才把 meta box 欄位提供者掛上欄位層。
	 * 不依賴工具包建構（YSPackRegistry::packs() 是要用時才建），任何時候呼叫 YSFieldRegistry::providers() 都看得到 jetengine。
	 * priority 5：內建工具包的提供者排在第三方（預設 priority 10）前面，撞名時先來的留原名。
	 */
	public static function boot(): void {
		if ( YSJetEnv::jet_loaded() ) {
			add_filter( 'ys_mcp_field_providers', [ self::class, 'field_providers' ], 5 );
		}
	}

	/**
	 * filter ys_mcp_field_providers：加上 JetEngine meta box 欄位提供者（同一個 id 只加一次）。
	 *
	 * @param mixed $providers 其他提供者。
	 * @return array<int|string, mixed>
	 */
	public static function field_providers( $providers ): array {
		$providers = is_array( $providers ) ? $providers : [];
		if ( ! YSJetEnv::jet_loaded() ) {
			return $providers;
		}
		foreach ( $providers as $provider ) {
			if ( $provider instanceof YSJetMetaProvider ) {
				return $providers;
			}
		}
		$providers[] = new YSJetMetaProvider();
		return $providers;
	}

	public function slug(): string {
		return 'jetengine';
	}

	public function label(): string {
		return 'JetEngine';
	}

	public function description(): string {
		return 'JetEngine：內容類型（CCT）資料的讀寫刪、選項頁的讀寫、關聯（Relations）的讀與加刪連結、Query Builder 與 Listing 文件的清單。meta box 欄位由欄位層（fields 工具）讀寫。不提供改 JetEngine 結構（新增文章類型、欄位、查詢）——那些請到 JetEngine 後台。';
	}

	public function dependency(): bool {
		return YSJetEnv::jet_loaded();
	}

	public function guides(): array {
		return [ 'jetengine' ];
	}

	public function guide_meta(): array {
		return [
			'jetengine' => [ 'JetEngine', 'CCT、選項頁、關聯、meta box 欄位的讀寫格式與核准流程；Query Builder、Listing 只讀。' ],
		];
	}

	public function categories(): array {
		return [
			'ys-mcp-jetengine-cct'       => 'JetEngine／內容類型（CCT）',
			'ys-mcp-jetengine-options'   => 'JetEngine／選項頁',
			'ys-mcp-jetengine-relations' => 'JetEngine／關聯',
		];
	}

	public function abilities(): array {
		$defs = [];
		if ( 'inactive' !== YSJetEnv::cct_state() ) {
			$defs += self::cct_abilities();
		}
		$defs += self::options_abilities();
		$defs += self::relation_abilities();
		$defs += self::other_abilities();
		return $defs;
	}

	/**
	 * 4 個 CCT 工具（CCT 模組關著時不提供；模組狀態還不知道時照常提供，呼叫時權限檢查回清楚的錯誤）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function cct_abilities(): array {
		$cct = YSJetCctTools::class;
		return [
			'cct-list'        => [
				'label'        => '列出 JetEngine 內容類型（CCT）',
				'description'  => '列出這個帳號能管理的 JetEngine 內容類型（Custom Content Type）：代稱、名稱、筆數、欄位定義（名稱、類型、必填、選項、寫入格式）。每個欄位另標 writable（false＝不能用工具寫，看 blocked_reason 或 note）、pii（個資，讀取預設遮蔽）、secret（名稱像密碼或金鑰，一律遮蔽、不能寫）、readable（false＝網站不給讀也不給寫）。用 jetengine-cct-item-save 寫入前先看這裡的欄位定義。給 cct 只列那一個。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'read',
				'category'     => 'ys-mcp-jetengine-cct',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'cct' => self::CCT_SLUG ],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ $cct, 'list_types' ],
				'permission'   => [ $cct, 'list_permission' ],
			],
			'cct-items-list'  => [
				'label'        => '讀 JetEngine 內容類型的資料',
				'description'  => '分頁讀 JetEngine 內容類型的資料。每筆回 _ID、cct_status、cct_author_id（只有 ID）、cct_created、cct_modified、hash、fields（欄位值；repeater 是以 item-0、item-1… 為鍵的物件）、media（圖片欄位的附件 ID、網址、縮圖網址）。修改或刪除某筆時，把它的 hash 原樣當 expected_hash 帶上。個資欄位（jetengine-cct-list 標 pii 的：Email、電話、地址、姓名…）預設遮成 [ys-mcp-masked: N chars]；帶 include_pii:true 才回原值（要網站管理員帳號），原值會送到 AI 服務，沒有需要就不要帶。名稱像密碼或金鑰的欄位一律遮蔽；網站限制的欄位不回。search 在讀得到的文字欄位找關鍵字（個資欄位要 include_pii 才搜；有 search 時 total 是 null，看 has_more 翻頁）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'read',
				'category'     => 'ys-mcp-jetengine-cct',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'cct'         => self::CCT_SLUG,
						'page'        => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100000 ],
						'per_page'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => YSJetCctTools::PER_PAGE_MAX, 'description' => '每頁幾筆，預設 20。' ],
						'search'      => [ 'type' => 'string', 'maxLength' => 100 ],
						'status'      => [ 'type' => 'string', 'enum' => [ 'any', 'publish', 'draft' ], 'description' => '預設 any。' ],
						'ids'         => [
							'type'     => 'array',
							'items'    => [ 'type' => 'integer', 'minimum' => 1 ],
							'maxItems' => 100,
						],
						'orderby'     => [ 'type' => 'string', 'enum' => YSJetCctTools::ORDERBY ],
						'order'       => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ] ],
						'include_pii' => [ 'type' => 'boolean', 'description' => 'true＝個資欄位回原值（要網站管理員帳號；原值會送到 AI 服務）。預設 false＝遮蔽。' ],
					],
					'required'             => [ 'cct' ],
					'additionalProperties' => false,
				],
				'execute'      => [ $cct, 'items' ],
				'permission'   => [ $cct, 'item_permission' ],
			],
			'cct-item-save'   => [
				'label'            => '新增或修改 JetEngine 內容類型的一筆資料',
				'description'      => '新增或修改 JetEngine 內容類型的一筆資料（走 JetEngine 自己的儲存流程與 hook）。新增：不給 item_id；fields 給欄位值（沒給的欄位存空值，必填的一定要給）；status 預設 publish。修改：給 item_id 與 expected_hash（jetengine-cct-items-list 回的 hash；也收舊的 expected_modified，兩個都給就兩個都要對），fields 只給要改的欄位。值的格式照 jetengine-cct-list 的欄位定義：圖片給媒體庫附件 ID（新圖先用 media-sideload 或 media-upload 上傳拿 ID）；checkbox 給選中的 key 陣列；select、radio 給選項 key；repeater 給物件陣列、整份取代（也收 {"item-0":…,"item-1":…}，順序照 item 後面的數字，數字重複會拒收）；switcher 給 true／false；日期 YYYY-MM-DD。一般文字欄位不收 <（要排版用 wysiwyg 欄位）；wysiwyg 的不安全 HTML（on* 屬性、script、iframe、javascript: 網址）跟其他 YS MCP 寫入工具一樣拒收。writable 為 false 的欄位（秘密、網站限制、類型不支援）會被拒收。預設要管理員核准：第一次呼叫回核准單號，核准後用完全相同的參數加 _ys_approval_id 再呼叫；把原本有值的欄位清空、repeater 項目變少，會當成破壞性操作，一定要管理員核准。JetEngine 儲存時會把這筆沒送的欄位也重跑一次過濾。回傳寫完讀回的資料（含新的 hash）。',
				'risk'             => YSAbilityPolicy::RISK_WRITE,
				'capability'       => 'read',
				'default_approval' => true,
				'idempotent'       => false,
				'category'         => 'ys-mcp-jetengine-cct',
				'input_schema'     => [
					'type'                 => 'object',
					'properties'           => [
						'cct'               => self::CCT_SLUG,
						'item_id'           => [ 'type' => 'integer', 'minimum' => 1, 'description' => '要修改的那筆 _ID；不給＝新增。' ],
						'expected_hash'     => self::EXPECTED_HASH,
						'expected_modified' => self::EXPECTED_MODIFIED,
						'status'            => [ 'type' => 'string', 'enum' => [ 'publish', 'draft' ], 'description' => 'publish＝發布、draft＝草稿。新增預設 publish，修改不給＝不變。' ],
						'fields'            => [
							'type'                 => 'object',
							'maxProperties'        => 100,
							'additionalProperties' => self::ANY,
							'description'          => '欄位名 => 值。',
						],
					],
					'required'             => [ 'cct' ],
					'additionalProperties' => false,
				],
				'execute'          => [ $cct, 'save' ],
				'permission'       => [ $cct, 'item_permission' ],
				'validate'         => [ $cct, 'validate_save' ],
				'preview'          => [ $cct, 'preview_save' ],
				'risk_when'        => [ $cct, 'risk_when_save' ],
				'risk_reason'      => '會清空原本有內容的欄位，或讓清單變少',
			],
			'cct-item-delete' => [
				'label'           => '刪除 JetEngine 內容類型的一筆資料',
				'description'     => '刪除 JetEngine 內容類型的一筆資料（走 JetEngine 自己的刪除；不能復原，有對應單篇文章的會一起刪）。要帶 expected_hash（jetengine-cct-items-list 回的 hash；也收舊的 expected_modified，至少帶一個，兩個都給就兩個都要對）。一律要管理員核准：第一次呼叫回核准單號，核准後用完全相同的參數加 _ys_approval_id 再呼叫。',
				'risk'            => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'      => 'read',
				'always_approval' => true,
				'idempotent'      => true,
				'category'        => 'ys-mcp-jetengine-cct',
				'input_schema'    => [
					'type'                 => 'object',
					'properties'           => [
						'cct'               => self::CCT_SLUG,
						'item_id'           => [ 'type' => 'integer', 'minimum' => 1 ],
						'expected_hash'     => self::EXPECTED_HASH,
						'expected_modified' => self::EXPECTED_MODIFIED,
					],
					'required'             => [ 'cct', 'item_id' ],
					'additionalProperties' => false,
				],
				'execute'         => [ $cct, 'delete' ],
				'permission'      => [ $cct, 'item_permission' ],
				'validate'        => [ $cct, 'validate_delete' ],
				'preview'         => [ $cct, 'preview_delete' ],
			],
		];
	}

	/**
	 * 3 個選項頁工具。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function options_abilities(): array {
		$opt = YSJetOptionsTools::class;
		return [
			'options-pages-list' => [
				'label'        => '列出 JetEngine 選項頁',
				'description'  => '列出這個帳號能管理的 JetEngine 選項頁（Options Page）：代稱、名稱、需要的能力、儲存方式、存放的 option 名稱、欄位定義（名稱、類型、選項、寫入格式；repeater 附子欄位）。每個欄位另標 writable（false＝不能用工具寫，blocked_reason 說原因：存放的 option 受保護，例如網站核心、WooCommerce、ys_ 開頭的設定；名稱像密碼或金鑰；網站限制讀取）、secret（讀取時遮蔽）、readable。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'read',
				'category'     => 'ys-mcp-jetengine-options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ $opt, 'pages_list' ],
				'permission'   => [ $opt, 'pages_permission' ],
			],
			'options-get'        => [
				'label'        => '讀 JetEngine 選項頁的值',
				'description'  => '讀一個 JetEngine 選項頁目前的值。回 values（欄位名 => 值；repeater 是以 item-0、item-1… 為鍵的物件，圖片欄位存附件 ID；名稱像密碼或金鑰的欄位遮成 [ys-mcp-masked: N chars]，網站限制的欄位不回）、media（每張圖的附件 ID、網址、縮圖網址與位置，例 gallery.item-0.image）、hash（修改用的樂觀鎖，jetengine-options-update 要原樣帶上）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'read',
				'category'     => 'ys-mcp-jetengine-options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'page' => self::PAGE_SLUG ],
					'required'             => [ 'page' ],
					'additionalProperties' => false,
				],
				'execute'      => [ $opt, 'get' ],
				'permission'   => [ $opt, 'page_permission' ],
			],
			'options-update'     => [
				'label'            => '修改 JetEngine 選項頁',
				'description'      => '修改 JetEngine 選項頁的欄位（走 JetEngine 自己的儲存與過濾，沒給的欄位不動）。values 只給要改的欄位；repeater 給物件陣列、整份取代：要保留的項目也要一起給，陣列順序就是前台順序；每個物件放子欄位（例 {"image": 附件ID, "link": "https://…"}）；也收 {"item-0":…,"item-1":…}，順序照 item 後面的數字，數字重複（item-1 和 item-01）會拒收。圖片給媒體庫附件 ID（新圖先用 media-sideload 或 media-upload 上傳）。expected_hash 給 jetengine-options-get 回的 hash。一般文字欄位不收 <；文字欄位會經 JetEngine 的 wp_kses_post 過濾（& 會存成 &amp;）。jetengine-options-pages-list 標 writable:false 的欄位（存放的 option 受保護、名稱像秘密、網站限制）會被拒收。預設要管理員核准：第一次呼叫回核准單號，核准後用完全相同的參數加 _ys_approval_id 再呼叫；repeater 項目變少、原本有值的欄位被清空，會當成破壞性操作，即使授權設成自動也一定要管理員核准。回傳讀回的新值與新的 hash。',
				'risk'             => YSAbilityPolicy::RISK_WRITE,
				'changes_options'  => true,
				'capability'       => 'read',
				'default_approval' => true,
				'idempotent'       => false,
				'category'         => 'ys-mcp-jetengine-options',
				'input_schema'     => [
					'type'                 => 'object',
					'properties'           => [
						'page'          => self::PAGE_SLUG,
						'expected_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{32}$', 'description' => 'jetengine-options-get 回的 hash（樂觀鎖）。' ],
						'values'        => [
							'type'                 => 'object',
							'minProperties'        => 1,
							'maxProperties'        => 50,
							'additionalProperties' => self::ANY,
							'description'          => '欄位名 => 新值。',
						],
					],
					'required'             => [ 'page', 'expected_hash', 'values' ],
					'additionalProperties' => false,
				],
				'execute'          => [ $opt, 'update' ],
				'permission'       => [ $opt, 'page_permission' ],
				'validate'         => [ $opt, 'validate_update' ],
				'preview'          => [ $opt, 'preview_update' ],
				'risk_when'        => [ $opt, 'risk_when_update' ],
				'risk_reason'      => '會清空原本有內容的欄位，或讓清單變少',
			],
		];
	}

	/**
	 * 3 個關聯工具。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function relation_abilities(): array {
		$rel  = YSJetRelationTools::class;
		$pair = [
			'type'                 => 'object',
			'properties'           => [
				'parent_id' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX, 'description' => '父物件 ID（文章、分類詞、使用者 ID，或 CCT 的 _ID）。' ],
				'child_id'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX, 'description' => '子物件 ID。' ],
			],
			'required'             => [ 'parent_id', 'child_id' ],
			'additionalProperties' => false,
		];
		return [
			'relations-list'  => [
				'label'        => '列出 JetEngine 關聯',
				'description'  => '列出 JetEngine 的關聯（Relations）：ID、名稱、父物件與子物件的類型（例 posts::post、terms::category、mix::users、cct::代稱）、關係（one_to_one、one_to_many、many_to_many）、是否有關聯 meta 欄位、目前連結數。用 jetengine-relation-get 讀某個物件的子／父，用 jetengine-relation-update 加或刪連結。只列網站上有效的關聯（舊版 legacy 關聯不列）。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'category'     => 'ys-mcp-jetengine-relations',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ $rel, 'list_relations' ],
				'permission'   => [ $rel, 'list_permission' ],
			],
			'relation-get'    => [
				'label'        => '讀 JetEngine 關聯的子或父',
				'description'  => '讀某個物件在一個關聯裡的子物件（side=children，object_id 是父）或父物件（side=parents，object_id 是子）。每筆回 ID、類型、標題（文章標題、分類詞名稱；使用者只回 ID，不回姓名）、狀態。要對這個物件有編輯權限（同 JetEngine 後台的關聯控制項）。回 hash：jetengine-relation-update 可以帶 expected_hash 防止讀完之後被別人改過。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'category'     => 'ys-mcp-jetengine-relations',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'relation'  => self::RELATION_ID,
						'object_id' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX ],
						'side'      => [ 'type' => 'string', 'enum' => [ 'children', 'parents' ], 'description' => 'children＝object_id 是父，列它的子；parents＝object_id 是子，列它的父。' ],
						'page'      => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100000 ],
						'per_page'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => '每頁幾筆，預設 50。' ],
					],
					'required'             => [ 'relation', 'object_id', 'side' ],
					'additionalProperties' => false,
				],
				'execute'      => [ $rel, 'get_related' ],
				'permission'   => [ $rel, 'get_permission' ],
			],
			'relation-update' => [
				'label'            => '加或刪 JetEngine 關聯的連結',
				'description'      => '在一個 JetEngine 關聯裡加（add）或刪（remove）父子連結（走 JetEngine 自己的 Relation::update()／delete_rows() 與 hook）。add 已經存在的連結不會重複；remove 不存在的連結不會出錯（回覆會寫）。關係是一對一或一對多時，加一條連結可能取代既有的連結（例：一對多的子物件只能有一個父，加新的父會拿掉舊的）：這種情況要帶 allow_replace:true，否則拒絕並列出會被取代的連結。要對兩邊的物件都有編輯權限。可以帶 expected_hash（jetengine-relation-get 回的，對應 hash_for 那個物件與 side）防止讀完之後被改過。預設要管理員核准：第一次呼叫回核准單號，核准後用完全相同的參數加 _ys_approval_id 再呼叫；有移除或取代連結（連同那組連結的關聯 meta）時算破壞性操作，一定要管理員核准。回傳讀回的結果。',
				'risk'             => YSAbilityPolicy::RISK_WRITE,
				'capability'       => 'edit_posts',
				'default_approval' => true,
				'idempotent'       => true,
				'category'         => 'ys-mcp-jetengine-relations',
				'input_schema'     => [
					'type'                 => 'object',
					'properties'           => [
						'relation'      => self::RELATION_ID,
						'add'           => [ 'type' => 'array', 'items' => $pair, 'maxItems' => 50 ],
						'remove'        => [ 'type' => 'array', 'items' => $pair, 'maxItems' => 50 ],
						'allow_replace' => [ 'type' => 'boolean', 'description' => 'true＝同意一對一／一對多關係裡被新連結取代的舊連結被拿掉。' ],
						'expected_hash' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{32}$', 'description' => 'jetengine-relation-get 回的 hash（選填樂觀鎖）；要同時帶 hash_for。' ],
						'hash_for'      => [
							'type'                 => 'object',
							'properties'           => [
								'object_id' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => PHP_INT_MAX ],
								'side'      => [ 'type' => 'string', 'enum' => [ 'children', 'parents' ] ],
							],
							'required'             => [ 'object_id', 'side' ],
							'additionalProperties' => false,
							'description'          => 'expected_hash 是哪一次 jetengine-relation-get 的（object_id 與 side）。',
						],
					],
					'required'             => [ 'relation' ],
					'additionalProperties' => false,
				],
				'execute'          => [ $rel, 'update' ],
				'permission'       => [ $rel, 'update_permission' ],
				'validate'         => [ $rel, 'validate_update' ],
				'preview'          => [ $rel, 'preview_update' ],
				'risk_when'        => [ $rel, 'risk_when_update' ],
				'risk_reason'      => '會拿掉原本的關聯，或換成別的',
			],
		];
	}

	/**
	 * Query Builder 與 Listing（只讀）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function other_abilities(): array {
		return [
			'queries-list'  => [
				'label'        => '列出 JetEngine Query Builder 的查詢',
				'description'  => '列出 JetEngine Query Builder 的查詢：ID、名稱、類型、主要條件摘要，以及哪些頁面或列表範本用到它（used_by，盡力掃描，可能不完整）。只讀；要改查詢請到 JetEngine 後台。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'query_type'    => [ 'type' => 'string', 'pattern' => '^[a-z0-9_-]{1,40}$', 'description' => '只列這個類型（例 posts、terms、users、custom-content-type、sql）。' ],
						'include_usage' => [ 'type' => 'boolean', 'description' => '要不要掃描使用位置，預設 true。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSJetQueriesTools::class, 'list_queries' ],
				'permission'   => [ YSJetQueriesTools::class, 'permission' ],
			],
			'listings-list' => [
				'label'        => '列出 JetEngine Listing 文件',
				'description'  => '列出 JetEngine 的 Listing 文件（listing item 範本，文章類型 jet-engine）：ID、名稱、狀態、資料來源（posts、terms、users、repeater、query、CCT…與對應的文章類型或分類法）、用哪個編輯器做的（elementor、blocks、bricks、twig），最後修改時間。Elementor 做的 listing 用 Elementor 工具包的工具讀改（文章 ID 就是這裡的 ID）。只讀；建立或刪除 listing 請到 JetEngine 後台。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'builder'  => [ 'type' => 'string', 'enum' => [ 'elementor', 'blocks', 'bricks', 'twig' ], 'description' => '只列這個編輯器做的。' ],
						'source'   => [ 'type' => 'string', 'pattern' => '^[a-z0-9_-]{1,40}$', 'description' => '只列這個資料來源（例 posts、terms、users）。' ],
						'search'   => [ 'type' => 'string', 'maxLength' => 100, 'description' => '名稱關鍵字。' ],
						'page'     => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100000 ],
						'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => '每頁幾筆，預設 50。' ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSJetListingTools::class, 'list_listings' ],
				'permission'   => [ YSJetListingTools::class, 'permission' ],
			],
		];
	}
}
