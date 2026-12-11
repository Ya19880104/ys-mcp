<?php
/**
 * elementor 工具包（規格 §2）
 *
 * 13 個工具：讀 6、寫 5、破壞性 2（element-delete、page-write）。
 * 1.4.0：動態標籤受控開放（YSElementorDynamic）：dynamic-tags-list 列標籤，set-content 的 dynamic 參數、insert／page-write 元素上的 dynamic 鍵
 * 由伺服器檢查後組成 __dynamic__；JetEngine 的 listing 文件（jet-engine 文章類型）可以用這些工具編。
 * capability：本核心的格式是 capability（列 tools/list 前的一般能力，這包都是 edit_posts）＋permission（逐頁：edit_post＋
 * Elementor 編輯權）；規格 §0.3 的 meta.ys_cap 以核心實作為準。
 * 寫入：一律經 Elementor Document::save（只傳 elements），寫前存修訂版、寫後讀回比對、失敗還原、重產 CSS。
 *
 * @package YangSheep\MCP\Tools\Elementor
 */

namespace YangSheep\MCP\Tools\Elementor;

use YangSheep\MCP\Tools\YSAbilityPolicy;
use YangSheep\MCP\Tools\YSAbstractPack;

defined( 'ABSPATH' ) || exit;

final class YSElementorPack extends YSAbstractPack {

	public function slug(): string {
		return 'elementor';
	}

	public function label(): string {
		return 'Elementor';
	}

	public function description(): string {
		return 'Elementor：讀頁面元素樹、改文字與連結圖片、綁動態標籤（文章、ACF、JetEngine 欄位）、用 Kit 全站色與字型改樣式、插入／移動／複製／刪除元素、整頁替換（含 JetEngine listing 範本）。';
	}

	public function dependency(): bool {
		return class_exists( '\Elementor\Plugin' ) && defined( 'ELEMENTOR_VERSION' );
	}

	public function guides(): array {
		return [ 'elementor', 'elementor-dynamic' ];
	}

	public function guide_meta(): array {
		return [
			'elementor-dynamic' => [ 'Elementor 動態標籤（ACF、JetEngine、文章欄位）', '怎麼把元件的文字、連結、圖片綁到文章欄位、ACF 或 JetEngine 欄位；JetEngine listing 範本怎麼編；哪些標籤不開放、常見錯誤怎麼處理。' ],
		];
	}

	public function abilities(): array {
		$post_id    = [ 'type' => 'integer', 'minimum' => 1, 'description' => '頁面或文章 ID。' ];
		$element_id = [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => '元素 ID（page-read 的 tree 裡的 id）。' ];
		$hash       = [ 'type' => 'string', 'pattern' => '^[0-9a-f]{32}$', 'description' => '樂觀鎖：page-read 回傳的 lock.expected_hash，原樣帶回。' ];
		$modified   = [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 40, 'description' => '樂觀鎖：page-read 回傳的 lock.expected_modified（post_modified_gmt），原樣帶回。' ];
		$position   = [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 10000, 'description' => '放在上層的第幾個位置（0 起；不給或超過＝放最後）。' ];
		$element    = [ 'type' => 'object', 'description' => '元素物件 { elType, widgetType?, settings, elements }。' ];
		$object     = static fn( array $props, array $required = [] ): array => array_filter(
			[
				'type'                 => 'object',
				'properties'           => $props,
				'required'             => $required,
				'additionalProperties' => false,
			],
			static fn( $v ): bool => [] !== $v
		) + [ 'additionalProperties' => false ];
		$lock       = [
			'expected_hash'     => $hash,
			'expected_modified' => $modified,
		];
		$write      = static fn( array $props, array $required = [] ): array => $object(
			[ 'post_id' => $post_id ] + $props + $lock,
			array_merge( [ 'post_id' ], $required, [ 'expected_hash', 'expected_modified' ] )
		);
		$edit       = [ YSElementorPermission::class, 'edit' ];
		$general    = static fn() => YSElementorPermission::general();
		// 1.4.0：動態標籤綁定 { 控制項: { tag, settings } | null }（null＝移除）。
		$binding    = [
			'type'                 => [ 'object', 'null' ],
			'properties'           => [
				'tag'      => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'pattern' => '^[A-Za-z0-9_-]+$', 'description' => '標籤名稱（elementor-dynamic-tags-list 的 name），例 post-title、acf-text、jet-post-custom-field。' ],
				'settings' => [ 'type' => 'object', 'maxProperties' => 20, 'description' => '標籤的設定 { 設定名稱: 值 }（elementor-dynamic-tags-list 帶 tag 查）；ACF 欄位寫 { "key": "field_key:欄位名稱" }，JetEngine 寫 { "meta_field": "欄位名稱" }。' ],
			],
			'required'             => [ 'tag' ],
			'additionalProperties' => false,
		];
		$dynamic    = [
			'type'                 => 'object',
			'minProperties'        => 1,
			'maxProperties'        => YSElementorDynamic::MAX_BINDINGS,
			'additionalProperties' => $binding,
			'description'          => '綁動態標籤 { 控制項名稱: { "tag": …, "settings": { … } } }，給 null＝移除這個控制項的動態標籤。控制項要支援動態（widget-schema 有 dynamic 的），伺服器檢查標籤、設定與欄位後才寫。',
		];

		return [
			/* ───────────── 讀取 ───────────── */
			'page-read'              => [
				'label'        => '讀取 Elementor 頁面',
				'description'  => '讀一頁的 Elementor 元素樹摘要（每個元素的 id、類型、子元素數、文字摘要、有沒有用 Kit、寫死的色碼數）與寫入要帶的鎖（lock.expected_hash、lock.expected_modified）。不是 Elementor 頁面時回 is_elementor=false，不要擅自轉換。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $object(
					[
						'post_id'  => $post_id,
						'depth'    => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'default' => 4, 'description' => '摘要展開幾層（1～12）。' ],
						'max_text' => [ 'type' => 'integer', 'minimum' => 10, 'maximum' => 500, 'default' => 80, 'description' => '每個元素的文字摘要最多幾個字。' ],
					],
					[ 'post_id' ]
				),
				'execute'      => [ YSElementorReadTools::class, 'page_read' ],
				'permission'   => $edit,
			],
			'element-get'            => [
				'label'        => '讀取 Elementor 元素',
				'description'  => '讀一個元素的完整設定（settings、__globals__ Kit 參照、dynamic 綁的動態標籤、子元素 id）。表單收件 Email、webhook 等欄位已遮蔽，遮蔽字串不能寫回。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $object(
					[
						'post_id'    => $post_id,
						'element_id' => $element_id,
					],
					[ 'post_id', 'element_id' ]
				),
				'execute'      => [ YSElementorReadTools::class, 'element_get' ],
				'permission'   => $edit,
			],
			'widgets-list'           => [
				'label'        => '列出 Elementor 元件',
				'description'  => '列出站上可用的 Elementor 元件與版面元素（名稱、標題、分類、來源 core／pro／第三方、是不是 Elementor 4 原子元件）。插入元素前先查名稱。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $object(
					[
						'search'   => [ 'type' => 'string', 'maxLength' => 100, 'description' => '關鍵字（名稱或標題）。' ],
						'category' => [ 'type' => 'string', 'maxLength' => 100, 'description' => '元件分類，例 basic、general、pro-elements。' ],
						'page'     => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
						'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => YSElementorArgs::MAX_PER_PAGE, 'default' => YSElementorArgs::DEFAULT_PER_PAGE ],
					]
				) + [ 'default' => [] ],
				'execute'      => [ YSElementorReadTools::class, 'widgets_list' ],
				'permission'   => $general,
			],
			'widget-schema'          => [
				'label'        => '讀取 Elementor 元件的控制項',
				'description'  => '一個元件（或 container、section 等版面元素）的控制項：名稱、類型、選項、預設值、能不能用 Kit 全站色或字型（kit_global）、有沒有裝置版本、能不能綁動態標籤（dynamic：接受的標籤分類）。set-content 只收 content 分頁的控制項；set-style 的顏色、字型群組、間距名稱也從這裡查。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $object(
					[
						'widget' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => '元件名稱（widgets-list 的 name），例 heading、button、container。' ],
						'tab'    => [ 'type' => 'string', 'enum' => [ 'content', 'style', 'advanced', 'all' ], 'default' => 'content' ],
					],
					[ 'widget' ]
				),
				'execute'      => [ YSElementorReadTools::class, 'widget_schema' ],
				'permission'   => $general,
			],
			'kit-get'                => [
				'label'        => '讀取 Elementor 全站樣式（Kit）',
				'description'  => '全站顏色與字型（Kit）：每個的 id、名稱、色碼或字型、CSS 變數，以及版面寬度。改樣式只能用這裡的 id；需要新顏色或字型請使用者到 Elementor「網站設定」新增，這個工具包不改 Kit。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $object( [] ) + [ 'default' => [] ],
				'execute'      => static fn() => YSElementorReadTools::kit_get(),
				'permission'   => $general,
			],
			'dynamic-tags-list'      => [
				'label'        => '列出 Elementor 動態標籤',
				'description'  => '列出站上可以綁的 Elementor 動態標籤（文章、網站、ACF、JetEngine、WooCommerce…）：名稱、群組、分類（text、url、image…）、設定欄位；不開放的標籤列在 denied 並附原因。帶 tag 看一個標籤的設定（選項、預設值）與可選的欄位（ACF 寫成 field_key:欄位名稱、JetEngine 寫欄位名稱）。綁定用 element-set-content 的 dynamic。',
				'risk'         => YSAbilityPolicy::RISK_READ,
				'capability'   => 'edit_posts',
				'input_schema' => $object(
					[
						'tag'            => [ 'type' => 'string', 'maxLength' => 100, 'pattern' => '^[A-Za-z0-9_-]*$', 'description' => '只看一個標籤的明細（設定與可選欄位），例 acf-text。' ],
						'group'          => [ 'type' => 'string', 'maxLength' => 64, 'pattern' => '^[A-Za-z0-9_-]*$', 'description' => '只列一個群組，例 post、site、acf、jet_engine、woocommerce。' ],
						'search'         => [ 'type' => 'string', 'maxLength' => 100, 'description' => '關鍵字（名稱或標題）。' ],
						'include_denied' => [ 'type' => 'boolean', 'default' => false, 'description' => '不開放的標籤也列在 items（附原因）。' ],
						'page'           => [ 'type' => 'integer', 'minimum' => 1, 'default' => 1 ],
						'per_page'       => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => YSElementorArgs::MAX_PER_PAGE, 'default' => YSElementorArgs::DEFAULT_PER_PAGE ],
					]
				) + [ 'default' => [] ],
				'execute'      => [ YSElementorReadTools::class, 'dynamic_tags_list' ],
				'permission'   => $general,
			],

			/* ───────────── 寫入 ───────────── */
			'element-set-content'    => [
				'label'        => '改 Elementor 元素內容',
				'description'  => '改一個元素「內容」分頁的設定（文字、連結、圖片、選項），或用 dynamic 把控制項綁到動態標籤（文章標題、ACF、JetEngine 欄位…；null＝移除）。settings 只收 widget-schema 查得到的 content 控制項；圖片要給媒體庫附件 { "id": 附件ID }，不收外部網址；連結只收 http(s)／mailto／tel／站內路徑。dynamic 的標籤與設定用 elementor-dynamic-tags-list 查。JetEngine Dynamic Field／Image／Link、Listing Grid 這類自己取資料的元件，資料來源設定照動態標籤同一套規則檢查（指引 elementor-dynamic）。顏色與字型請用 element-set-style。寫前存修訂版、寫後讀回比對。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => $write(
					[
						'element_id' => $element_id,
						'settings'   => [ 'type' => 'object', 'minProperties' => 1, 'maxProperties' => 50, 'description' => '要改的控制項 { 控制項名稱: 值 }，沒列的不動。settings 與 dynamic 至少給一個。' ],
						'dynamic'    => $dynamic,
					],
					[ 'element_id' ]
				),
				'execute'      => [ YSElementorWriteTools::class, 'set_content' ],
				'permission'   => $edit,
				'validate'     => [ YSElementorWriteTools::class, 'validate_set_content' ],
				'preview'      => [ YSElementorWriteTools::class, 'preview_set_content' ],
				'idempotent'   => true,
			],
			'element-set-style'      => [
				'label'        => '改 Elementor 元素樣式',
				'description'  => '改一個元素的顏色、字型、間距。顏色只收 Kit 色 id（例 { "title_color": "primary" }），字型只收 Kit 字型 id（例 { "typography": "secondary" }，鍵是字型群組前綴），都寫成 Kit 參照、改 Kit 會跟著變；寫死的色碼預設拒收。間距直接給值（單位 px／em／rem／%／vw／vh）。device 選 tablet／mobile 時改對應裝置的控制項。Elementor 4 原子元件不支援。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => $write(
					[
						'element_id'    => $element_id,
						'colors'        => [
							'type'                 => 'object',
							'maxProperties'        => 30,
							'additionalProperties' => [ 'type' => 'string', 'maxLength' => 64 ],
							'description'          => '{ 顏色控制項名稱: Kit 色 id }。',
						],
						'typography'    => [
							'type'                 => 'object',
							'maxProperties'        => 10,
							'additionalProperties' => [ 'type' => 'string', 'maxLength' => 64 ],
							'description'          => '{ 字型群組前綴: Kit 字型 id }，例 { "typography": "primary" }。',
						],
						'spacing'       => [
							'type'                 => 'object',
							'maxProperties'        => 10,
							'additionalProperties' => [
								'type'                 => 'object',
								'properties'           => [
									'unit'     => [ 'type' => 'string', 'enum' => [ 'px', 'em', 'rem', '%', 'vw', 'vh' ] ],
									'top'      => [ 'type' => [ 'string', 'number' ] ],
									'right'    => [ 'type' => [ 'string', 'number' ] ],
									'bottom'   => [ 'type' => [ 'string', 'number' ] ],
									'left'     => [ 'type' => [ 'string', 'number' ] ],
									'isLinked' => [ 'type' => 'boolean' ],
								],
								'additionalProperties' => false,
							],
							'description'          => '{ 間距控制項名稱（例 _padding、_margin）: { unit, top, right, bottom, left, isLinked } }。',
						],
						'device'        => [ 'type' => 'string', 'enum' => [ 'desktop', 'tablet', 'mobile' ], 'default' => 'desktop' ],
						'allow_literal' => [ 'type' => 'boolean', 'default' => false, 'description' => '寫死色碼；只有管理員開了允許才生效，否則仍拒收。' ],
					],
					[ 'element_id' ]
				),
				'execute'      => [ YSElementorWriteTools::class, 'set_style' ],
				'permission'   => $edit,
				'idempotent'   => true,
			],
			'element-insert'         => [
				'label'        => '插入 Elementor 元素',
				'description'  => '在某個上層元素（parent_id；不給＝頂層，頂層只能放 container 或 section）裡插入新元素，可含子元素（一次最多 200 個）。id 由伺服器重新產生。container 與舊式 section／column 不能混放；元件不能放頂層；顏色字型請用 __globals__ 參照 Kit，不要寫死。要綁動態標籤在元素物件放 dynamic 鍵（格式同 element-set-content 的 dynamic），不要寫 __dynamic__。JetEngine 資料元件與 Listing Grid 的資料來源設定照同一套規則檢查（指引 elementor-dynamic）。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => $write(
					[
						'parent_id' => [ 'type' => 'string', 'maxLength' => 64, 'description' => '上層元素 ID；不給或空字串＝頂層。' ],
						'position'  => $position,
						'element'   => $element,
					],
					[ 'element' ]
				),
				'execute'      => [ YSElementorWriteTools::class, 'insert' ],
				'permission'   => $edit,
				'idempotent'   => false,
			],
			'element-move'           => [
				'label'        => '移動 Elementor 元素',
				'description'  => '把元素搬到同一頁的另一個上層元素（to_parent_id；不給＝頂層）的某個位置。不能跨頁、不能搬進自己的子元素。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => $write(
					[
						'element_id'   => $element_id,
						'to_parent_id' => [ 'type' => 'string', 'maxLength' => 64, 'description' => '新的上層元素 ID；不給或空字串＝頂層。' ],
						'position'     => $position,
					],
					[ 'element_id' ]
				),
				'execute'      => [ YSElementorWriteTools::class, 'move' ],
				'permission'   => $edit,
				'idempotent'   => false,
			],
			'element-duplicate'      => [
				'label'        => '複製 Elementor 元素',
				'description'  => '複製一個元素（含子元素，最多 200 個），放在原元素後面，新元素重給 id。',
				'risk'         => YSAbilityPolicy::RISK_WRITE,
				'capability'   => 'edit_posts',
				'input_schema' => $write( [ 'element_id' => $element_id ], [ 'element_id' ] ),
				'execute'      => [ YSElementorWriteTools::class, 'duplicate' ],
				'permission'   => $edit,
				'idempotent'   => false,
			],

			/* ───────────── 破壞性 ───────────── */
			'element-delete'         => [
				'label'        => '刪除 Elementor 元素',
				'description'  => '刪除一個元素與它所有子元素。要人工核准；寫前存修訂版，回傳被刪的元素數與文字摘要，可從修訂版本還原。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_posts',
				'input_schema' => $write( [ 'element_id' => $element_id ], [ 'element_id' ] ),
				'execute'      => [ YSElementorWriteTools::class, 'delete' ],
				'permission'   => $edit,
				'validate'     => [ YSElementorWriteTools::class, 'validate_delete' ],
				'preview'      => [ YSElementorWriteTools::class, 'preview_delete' ],
				'idempotent'   => false,
			],
			'page-write'             => [
				'label'        => '整頁替換 Elementor 內容',
				'description'  => '用完整元素樹替換整頁（要人工核准）。只在整頁重做時用，小改請用 set-content／set-style／insert。沿用原本的 id 可保留；沒給 id 的由伺服器補。原本的 settings.__dynamic__ 與 JetEngine 資料元件、Listing Grid 的資料來源設定原樣帶回會保留，新的動態標籤在元素物件放 dynamic 鍵（格式同 element-set-content），改了的資料來源設定照指引 elementor-dynamic 的規則檢查。新樹比原本少一半以上要加 allow_shrink=true（先跟使用者確認）。寫前存修訂版、失敗還原。',
				'risk'         => YSAbilityPolicy::RISK_DESTRUCTIVE,
				'capability'   => 'edit_posts',
				'input_schema' => $write(
					[
						'elements'     => [
							'type'     => 'array',
							'items'    => $element,
							'maxItems' => 500,
						],
						'allow_shrink' => [ 'type' => 'boolean', 'default' => false, 'description' => '允許新樹比原本少一半以上（先跟使用者確認）。' ],
					],
					[ 'elements' ]
				),
				'execute'      => [ YSElementorWriteTools::class, 'page_write' ],
				'permission'   => $edit,
				'validate'     => [ YSElementorWriteTools::class, 'validate_page_write' ],
				'preview'      => [ YSElementorWriteTools::class, 'preview_page_write' ],
				'idempotent'   => true,
			],
		];
	}
}
