<?php
/**
 * core 工具包
 *
 * 0.1：網站概況、指引、文章／頁面（列、讀、建、改、移到垃圾桶）、分類標籤、媒體、設定讀寫、清快取。
 * 0.2（W1）：WordPress 核心全支援——內容生命週期與 meta、媒體上傳、任何區塊的逐塊編輯、選單與 Navigation、
 * 留言、使用者、網站設定、外掛與主題、維護、受控 REST 通道。新工具的定義放在各自的類別（definitions()），
 * 這裡只合併；子類別讓後台授權頁分組。
 * 0.3.0-beta.1：SKILLS 的 skills-list、skill-get（定義在 Tools\Skills\YSSkillTools，放在 core 預設類別）。
 * 每個工具的 permission 都做逐物件檢查；execute 只做該做的事，預設值在 execute 裡自己補（Abilities API 不會套 schema default）。
 *
 * @package YangSheep\MCP\Tools\Core
 */

namespace YangSheep\MCP\Tools\Core;

use YangSheep\MCP\Tools\Skills\YSSkillTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;
use YangSheep\MCP\Tools\YSPermission;

defined( 'ABSPATH' ) || exit;

final class YSCorePack extends YSAbstractPack {

	public function slug(): string {
		return 'core';
	}

	public function label(): string {
		return '核心';
	}

	public function description(): string {
		return 'WordPress 核心：網站概況、文章與頁面（含區塊逐塊編輯、修訂、預覽連結）、分類標籤、媒體上傳、看試算表（Excel、CSV）、選單、留言、使用者、網站設定、外掛與主題、維護、受控 REST 通道。';
	}

	public function dependency(): bool {
		return true;
	}

	public function guides(): array {
		return [ 'site-overview', 'core', 'rest', 'fields', 'posts-import' ];
	}

	/**
	 * 1.4.0：工具包自己的指引標題與說明（site-overview、core、rest 是內建，在 YSGuideRepository）。
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function guide_meta(): array {
		return [
			'fields'       => [ '自訂欄位（欄位層）', 'fields-schema、fields-get、fields-update 的用法：已註冊的 meta、ACF、模組宣告的欄位（含計算與商品價格）、JetEngine、網站管理員開放的其他外掛欄位，名稱、值的格式、樂觀鎖、核准規則。' ],
			'posts-import' => [ '文章批次匯入', '用 posts-import 取代 WP All Import 匯文章：列的格式、比對與重送、分類路徑、圖片下載、Rank Math、自訂欄位、核准與時間預算，附 WP All Import 欄位對照。' ],
		];
	}

	/**
	 * 子類別（後台授權頁分組；v0.2）。
	 *
	 * @return array<string, string>
	 */
	public function categories(): array {
		return [
			'ys-mcp-core-media'    => '核心／媒體',
			'ys-mcp-core-blocks'   => '核心／區塊',
			'ys-mcp-core-menus'    => '核心／選單',
			'ys-mcp-core-comments' => '核心／留言',
			'ys-mcp-core-users'    => '核心／使用者',
			'ys-mcp-core-site'     => '核心／網站設定、外掛主題、維護',
			'ys-mcp-core-rest'     => '核心／受控 REST 通道',
			'ys-mcp-core-appearance' => '核心／小工具（改全站外觀）',
		];
	}

	/**
	 * 0.1 的工具加上 0.2 各類別的工具。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function abilities(): array {
		return array_merge(
			$this->base_abilities(),
			YSPostLifecycleTools::definitions(),
			YSPostMetaTools::definitions(),
			YSTermWriteTools::definitions(),
			YSPreviewLinks::definitions(),
			YSMediaWriteTools::definitions(),
			YSBlockTools::definitions(),
			YSMenuTools::definitions(),
			YSNavigationTools::definitions(),
			YSCommentTools::definitions(),
			YSUserTools::definitions(),
			YSSettingsTools::definitions(),
			YSExtensionTools::definitions(),
			YSMaintenanceTools::definitions(),
			YSRestTools::definitions(),
			YSSkillTools::definitions(), // 0.3.0-beta.1：SKILLS（skills-list、skill-get）
			YSWidgetTools::definitions(), // 1.1.0：小工具（widgets-list、widgets-changeset-draft）
			YSFieldTools::definitions(), // 1.4.0：欄位層（fields-schema、fields-get、fields-update）
			YSPostImportTools::definitions(), // 1.4.0：文章批次匯入（posts-import-preview、posts-import）
			YSSpreadsheetTools::definitions() // 1.6.0：看 .xlsx、CSV 的內容（spreadsheet-read）
		);
	}

	/**
	 * 0.1 的 12 個工具（名稱不改）。
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function base_abilities(): array {
		$post_id = [
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => '文章或頁面 ID。',
		];
		$paging  = [
			'per_page' => [
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => 50,
				'default'     => 20,
				'description' => '每頁筆數（1～50）。',
			],
			'page'     => [
				'type'        => 'integer',
				'minimum'     => 1,
				'default'     => 1,
				'description' => '頁碼（1 起）。',
			],
		];
		$post_fields = [
			'title'          => [ 'type' => 'string', 'description' => '標題。' ],
			'content'        => [ 'type' => 'string', 'description' => '內文（區塊編輯器格式的 HTML）。有區塊標記時跟 block-insert 一樣逐區塊檢查屬性，不合規整筆拒收；post-update 跟資料庫逐塊比，只擋新增或改動的區塊（沒變的舊區塊不合規只警告）。不安全的 HTML（on* 事件屬性、script、iframe、javascript: 網址…）一律拒收（ys_mcp_unsafe_html），舊內容原本就有的只警告。' ],
			'excerpt'        => [ 'type' => 'string', 'description' => '摘要。' ],
			'slug'           => [ 'type' => 'string', 'description' => '網址代稱。' ],
			'parent'         => [ 'type' => 'integer', 'minimum' => 0, 'description' => '上層頁面 ID（只有階層式類型，例如頁面）。' ],
			'menu_order'     => [ 'type' => 'integer', 'description' => '排序。' ],
			'date'           => [ 'type' => 'string', 'description' => '發佈時間（網站時區 YYYY-MM-DD HH:MM:SS）；狀態 future 時必填。' ],
			'categories'     => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => '文章分類（category）ID 清單（整份取代）。類型沒有 category 時空陣列當沒給；其他分類法請用 terms-assign。' ],
			'tags'           => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'description' => '文章標籤（post_tag）ID 清單（整份取代；先用 terms-list 找 ID）。類型沒有 post_tag 時空陣列當沒給。' ],
			'featured_media' => [ 'type' => 'integer', 'minimum' => 0, 'description' => '精選圖片的媒體 ID；0＝移除。' ],
			'template'       => [ 'type' => 'string', 'description' => '頁面範本檔名或代稱（空字串＝預設範本）。' ],
		];

		return [
			'site-overview' => [
				'label'        => '網站概況',
				'description'  => '回傳網站名稱、網址、WordPress 版本、主題、可用的工具包，以及這個連線（代理）可以用的工具與是否需要核准。開始操作前先呼叫一次。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'read',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSSiteTools::class, 'overview' ],
				'permission'   => static fn() => YSPermission::cap( 'read', '讀取網站概況' ),
			],
			'guide-get'     => [
				'label'        => '讀取操作指引',
				'description'  => '讀取給 AI 的操作指引（markdown）。site-overview 是總覽、core 是核心工具的用法。不支援 MCP prompts／resources 的客戶端用這個讀。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'read',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'name' => [
							'type'        => 'string',
							'description' => '指引名稱，例：site-overview、core。',
						],
					],
					'required'             => [ 'name' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSSiteTools::class, 'guide' ],
				'permission'   => static fn() => YSPermission::cap( 'read', '讀取指引' ),
			],
			'posts-list'    => [
				'label'        => '列出文章或頁面',
				'description'  => '依類型、狀態、關鍵字列出文章或頁面（只列綁定帳號可以編輯的）。回傳 ID、標題、狀態、日期、作者、網址。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'post_type' => [ 'type' => 'string', 'default' => 'post', 'description' => '文章類型（post、page 或其他可在後台編輯的類型）。' ],
							'status'    => [ 'type' => 'string', 'enum' => [ 'any', 'publish', 'draft', 'pending', 'private', 'future', 'trash' ], 'default' => 'any', 'description' => '狀態；any＝垃圾桶以外全部。' ],
							'search'    => [ 'type' => 'string', 'description' => '關鍵字。' ],
							'orderby'   => [ 'type' => 'string', 'enum' => [ 'date', 'modified', 'title', 'menu_order', 'ID' ], 'default' => 'date' ],
							'order'     => [ 'type' => 'string', 'enum' => [ 'asc', 'desc' ], 'default' => 'desc' ],
						],
						$paging
					),
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSPostTools::class, 'list_posts' ],
				'permission'   => [ YSPostTools::class, 'can_list' ],
			],
			'post-get'      => [
				'label'        => '讀取文章或頁面',
				'description'  => '讀取一篇文章或頁面的完整內容（原始區塊 HTML）、狀態、分類標籤、精選圖片、範本。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'post_id'         => $post_id,
						'include_content' => [ 'type' => 'boolean', 'default' => true, 'description' => 'false＝不回傳內文（省流量）。' ],
					],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSPostTools::class, 'get_post' ],
				'permission'   => [ YSPostTools::class, 'can_edit' ],
			],
			'post-create'   => [
				'label'        => '建立文章或頁面',
				'description'  => '建立一篇文章或頁面，預設存成草稿（status=draft）。要直接發佈需要綁定帳號有發佈權限。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => false,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'post_type' => [ 'type' => 'string', 'default' => 'post', 'description' => '文章類型（post、page…）。' ],
							'status'    => [ 'type' => 'string', 'enum' => [ 'draft', 'pending', 'private', 'publish', 'future' ], 'default' => 'draft', 'description' => '狀態，預設草稿。' ],
						],
						$post_fields
					),
					'required'             => [ 'title' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSPostTools::class, 'create_post' ],
				'permission'   => [ YSPostTools::class, 'can_create' ],
				'validate'     => [ YSPostTools::class, 'validate_create' ],
			],
			'post-update'   => [
				'label'        => '修改文章或頁面',
				'description'  => '只修改有送來的欄位，其他欄位不動；修改前的內容會保留在修訂版本裡。不能用來移到垃圾桶（用 post-trash）。已發佈、排程或私密的文章改狀態（例如改回草稿）一律要核准。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'post_id' => $post_id,
							'status'  => [ 'type' => 'string', 'enum' => [ 'draft', 'pending', 'private', 'publish', 'future' ], 'description' => '新狀態。' ],
						],
						$post_fields
					),
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'       => [ YSPostTools::class, 'update_post' ],
				'permission'    => [ YSPostTools::class, 'can_update' ],
				'approval_when' => [ YSPostTools::class, 'update_approval_when' ],
				'validate'      => [ YSPostTools::class, 'validate_update' ],
			],
			'post-trash'    => [
				'label'        => '把文章或頁面移到垃圾桶',
				'description'  => '把一篇文章或頁面移到垃圾桶（可從後台還原）。網站關閉垃圾桶時不執行（否則會變成永久刪除）。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'delete_posts',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [ 'post_id' => $post_id ],
					'required'             => [ 'post_id' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSPostTools::class, 'trash_post' ],
				'permission'   => [ YSPostTools::class, 'can_delete' ],
				'validate'     => [ YSPostTools::class, 'validate_trash' ],
				'preview'      => [ YSPostLifecycleTools::class, 'preview_trash' ],
			],
			'terms-list'    => [
				'label'        => '列出分類或標籤',
				'description'  => '列出某個分類法（category、post_tag、自訂分類法…）的項目，回傳 ID、名稱、代稱、上層、文章數。給不開放的分類法時，錯誤訊息會列出可用的分類法。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'taxonomy'   => [ 'type' => 'string', 'default' => 'category', 'description' => '分類法，例：category、post_tag。' ],
						'search'     => [ 'type' => 'string', 'description' => '關鍵字。' ],
						'parent'     => [ 'type' => 'integer', 'minimum' => 0, 'description' => '只列這個上層底下的（階層式分類法）。' ],
						'hide_empty' => [ 'type' => 'boolean', 'default' => false ],
						'per_page'   => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50 ],
						'page'       => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
					],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSTermTools::class, 'list_terms' ],
				'permission'   => [ YSTermTools::class, 'can_list' ],
			],
			'media-list'    => [
				'label'        => '列出媒體',
				'description'  => '列出媒體庫的檔案，回傳 ID、標題、網址、類型、替代文字、尺寸。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'upload_files',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => array_merge(
						[
							'search'    => [ 'type' => 'string', 'description' => '關鍵字。' ],
							'mime_type' => [ 'type' => 'string', 'description' => '例：image、image/png、application/pdf。' ],
						],
						$paging
					),
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSMediaTools::class, 'list_media' ],
				'permission'   => static fn() => YSPermission::cap( 'upload_files', '讀取媒體庫' ),
			],
			'option-get'    => [
				'label'        => '讀取網站設定（option）',
				'description'  => '讀取一個 WordPress option。密碼、金鑰、token 之類的值會被遮蔽成 [ys-mcp-masked: N chars]；遮蔽字串不能寫回去。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'manage_options',
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'name' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 191, 'description' => 'option 名稱。' ],
					],
					'required'             => [ 'name' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSOptionTools::class, 'get_option' ],
				'permission'   => static fn() => YSPermission::cap( 'manage_options', '讀取網站設定' ),
			],
			'option-update' => [
				'label'        => '修改網站設定（option）',
				'description'  => '修改一個 WordPress option，每次都要網站管理員核准。網站網址、管理員信箱、註冊與預設角色、外掛與主題啟用、角色、排程、密鑰、暫存、小工具、主題設定、固定網址規則、WooCommerce、金流與物流、所有 YS 外掛的設定都不能用這個改。值裡面有遮蔽字串、或改到密碼／金鑰欄位會被拒絕；綁定帳號沒有 unfiltered_html 時，值裡不能有會被過濾的 HTML。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'changes_options' => true,
				'capability'   => 'manage_options',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'name'  => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 191, 'description' => 'option 名稱。' ],
						'value' => [ 'type' => [ 'string', 'number', 'integer', 'boolean', 'array', 'object', 'null' ], 'description' => '新值（字串、數字、布林、陣列或物件）。' ],
					],
					'required'             => [ 'name', 'value' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSOptionTools::class, 'update_option' ],
				'permission'   => static fn() => YSPermission::cap( 'manage_options', '修改網站設定' ),
				'validate'     => [ YSOptionTools::class, 'can_update' ],
			],
			'cache-flush'   => [
				'label'        => '清除快取',
				'description'  => '清除 WordPress 物件快取，並整站清除已安裝的頁面快取（YS CACHE 本機 HTML 與 CDN、LiteSpeed、WP Rocket、W3TC、WP Super Cache、SiteGround、FlyingPress、Cache Enabler、WP Fastest Cache、Breeze、Nginx Helper）。只要清頁面快取時用 cache-purge（可以只清一頁）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'manage_options',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [],
					'additionalProperties' => false,
					'default'              => [],
				],
				'execute'      => [ YSSiteTools::class, 'flush_cache' ],
				'permission'   => static fn() => YSPermission::cap( 'manage_options', '清除快取' ),
			],
			'cache-purge'   => [
				'label'        => '清除頁面快取（單頁或整站）',
				'description'  => '清除頁面快取。scope=page 只清一頁：給 url（本站頁面的完整網址，不能有 ? 查詢字串或 # 錨點）或 post_id（已公開的文章或頁面，多語網站會一併清各語言的網址）其中一個。scope=site 清整站的頁面快取（含 CDN）；整站清除會讓所有頁面重新生成，訪客接下來開頁面會比較慢，只在改了全站共用的東西、或單頁清不掉時用。支援 YS CACHE、LiteSpeed Cache、WP Rocket、W3 Total Cache、WP Super Cache、SiteGround Optimizer、FlyingPress、Cache Enabler、WP Fastest Cache、Breeze、Nginx Helper；回傳每一層的結果。寫入類工具成功後已經會自動清改到的頁面（含首頁、分類、作者與日期彙整、文章頁、商店頁；改到導覽、範本、頁首頁尾時清整站），通常不用另外叫；自訂文章類型用一般頁面加區塊或短代碼列出時，發佈後用 scope=page 清那一頁。不清物件快取（要清請用 cache-flush）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'manage_options',
				'idempotent'   => true,
				'input_schema' => [
					'type'                 => 'object',
					'properties'           => [
						'scope'   => [ 'type' => 'string', 'enum' => [ 'page', 'site' ], 'description' => 'page＝清一頁（url 或 post_id 二選一）；site＝清整站。' ],
						'url'     => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 2048, 'description' => '本站頁面的完整網址（scope=page）。' ],
						'post_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => '已公開的文章或頁面 ID（scope=page）。' ],
					],
					'required'             => [ 'scope' ],
					'additionalProperties' => false,
				],
				'execute'      => [ YSSiteTools::class, 'purge_cache' ],
				'permission'   => static fn() => YSPermission::cap( 'manage_options', '清除頁面快取' ),
				'validate'     => [ YSSiteTools::class, 'can_purge_cache' ],
			],
		];
	}
}
