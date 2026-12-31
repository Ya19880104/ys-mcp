<?php
/**
 * 後台：模組註冊（0.3.0-beta.1）
 *
 * 列出用 ys_mcp_register 註冊的模組、各自宣告了什麼、哪些項目被拒收與原因、收件時就不收的註冊；附操作說明（怎麼註冊、完整範例、
 * 每個鍵的意思、安全規則）。資料來自 YSModuleRegistrations::admin_data()（只有相對路徑）。只顯示、不能編輯，唯一的動作是把註冊沒有
 * 生效的模組改回自動偵測、清掉它留著的限制（1.7.0，YSAdminAjax::module_release()；沒有這種模組時不出現）。
 *
 * @package YangSheep\MCP
 *
 * @var array<string, mixed> $ys_mcp
 */

use YangSheep\MCP\Admin\YSAdminUi;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\YSAbilityPolicy;

defined( 'ABSPATH' ) || exit;

if ( ! empty( $ys_mcp['failed'] ) ) : ?>
	<div class="ys-admin-note ys-admin-note--error"><p><?php esc_html_e( '讀取模組註冊時發生錯誤，詳細原因寫在 PHP 錯誤記錄。', 'ys-mcp' ); ?></p></div>
	<?php
	return;
endif;

$ys_mcp_modules  = (array) ( $ys_mcp['modules'] ?? [] );
$ys_mcp_errors   = (array) ( $ys_mcp['errors'] ?? [] );
$ys_mcp_lost     = (array) ( $ys_mcp['lost'] ?? [] ); // 1.7.0：YSModuleMemory::admin_rows()。
$ys_mcp_away     = array_column( array_filter( $ys_mcp_lost, static fn( array $r ): bool => $r['here'] ), 'slug' ); // 後台收得到、AI 連線沒有收到的：不算採用中。
// 提醒（停用副本 inactive_copy，last030；文字截斷 truncated，0.3.0-beta.2；找不到 CSS 的樣式類別 css_missing，0.3.0-beta.4）跟錯誤列在同一張表，但不算進「註冊問題」的數字。
$ys_mcp_err_n    = count( array_filter( $ys_mcp_errors, static fn( array $e ): bool => ! in_array( (string) ( $e['code'] ?? '' ), YSModuleRegistrations::NOTICE_CODES, true ) ) );
$ys_mcp_active   = count( array_filter( $ys_mcp_modules, static fn( array $m, $slug ): bool => 'active' === $m['status'] && ! in_array( (string) $slug, $ys_mcp_away, true ), ARRAY_FILTER_USE_BOTH ) );
$ys_mcp_rejected = array_sum( array_map( static fn( array $m ): int => count( (array) $m['rejected'] ), $ys_mcp_modules ) );
$ys_mcp_sections = [
	'module'            => __( '整個註冊', 'ys-mcp' ),
	'prefixes'          => __( '前綴', 'ys-mcp' ),
	'post_types'        => __( '文章類型', 'ys-mcp' ),
	'content_models'    => YSAdminUi::pick( __( '內容模型|宣告', 'ys-mcp' ) ),
	'options'           => __( '設定（option）', 'ys-mcp' ),
	'tables'            => __( '資料表', 'ys-mcp' ),
	'closed_tables'     => __( '永不開放的表', 'ys-mcp' ),
	'abilities'         => __( '工具（ability）', 'ys-mcp' ),
	'class_prefixes'    => __( '類別前綴', 'ys-mcp' ),
	'style_classes'     => __( '樣式類別', 'ys-mcp' ),
	'reserved_prefixes' => __( '保留前綴', 'ys-mcp' ),
	'docs'              => __( '說明', 'ys-mcp' ),
];
$ys_mcp_approval = [
	'always'   => __( '永遠要核准', 'ys-mcp' ),
	'approval' => __( '剛授權時預設要核准', 'ys-mcp' ),
	'auto'     => __( '不加嚴（照風險）', 'ys-mcp' ),
	''         => __( '照風險', 'ys-mcp' ),
];
// 好幾段用分號接成一格（空的略過）。
$ys_mcp_join     = static fn( array $parts ): string => implode( __( '；', 'ys-mcp' ), array_filter( array_map( 'strval', $parts ), static fn( string $s ): bool => '' !== $s ) );
$ys_mcp_status   = [
	'active'   => [ 'ysca-badge--success', __( '採用中', 'ys-mcp' ) ],
	'inactive' => [ 'ysca-badge--neutral', __( '沒在模組清單', 'ys-mcp' ) ],
	'pending'  => [ 'ysca-badge--warning', __( '還沒核對', 'ys-mcp' ) ],
	'error'    => [ 'ysca-badge--warning', __( '核對失敗', 'ys-mcp' ) ],
];
// 範例程式碼的原文；下面 strtr() 換掉中文的部分（中文畫面就是原文）。
$ys_mcp_example  = <<<'YSMCPEXAMPLE'
<?php
/**
 * 放在模組外掛裡（例如 includes/Integrations/YSMcpModule.php），從主檔或 Plugin 類別掛上：
 *     add_action( 'ys_mcp_register', [ YSMcpModule::class, 'register' ] );
 * 沒裝 YS MCP 時這個 action 不會被觸發，這段程式不會執行。
 */
final class YSMcpModule {

	public static function register( $registrar ): void {
		$registrar->module(
			'ys-booking',                       // 一定要等於外掛資料夾名（子主題是 theme-<stylesheet>）
			[
				'contract'    => 1,                // 必填，目前支援 1
				'name'        => '線上預約',
				'description' => '門市預約與時段管理。',
				'prefixes'    => [ 'ys_bk' ],      // 選填：除了代稱（ys_booking）以外的前綴
				'post_types'  => [ 'ys_bk_case' ], // 自己註冊的不公開類型，開放給文章工具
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
				'options'     => [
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
					'ys_bk_api_key' => [ 'writable' => false ],
				],
				'tables'      => [
					'ys_bk_slots' => [
						'columns'     => [ 'id', 'slot_date', 'capacity', 'booked', 'contact_name' ],
						'pii'         => [ 'contact_name' ],
						'description' => '每天的時段與名額',
					],
				],
				'closed_tables' => [ 'ys_bk_health_notes' ], // 選填：任何情況都不給 AI 查的表
				'abilities'   => [
					'ys-booking/slot-list'   => [],
					'ys-booking/slot-update' => [ 'approval' => 'approval' ],
					'ys-booking/slot-delete' => [ 'approval' => 'always' ],
				],
				'class_prefixes' => [ 'bk-' ],     // 選填：前台類別不是用身分前綴（ys-bk-、ys-booking-）開頭時，宣告自己的類別前綴
				'style_classes' => [               // 模組 CSS 裡的設計類別：GreenShift 工具當成可用的類別（樣式還是在模組自己的 CSS）
					'ys-bk-cards' => [
						'description' => '卡片列外層（三欄、手機一欄）。',
						'group'       => 'card',
						'modifiers'   => [ 'ys-bk-cards--two' ],
					],
					'ys-bk-card'  => [
						'description' => '一張預約卡片；放在 ys-bk-cards 裡。',
						'group'       => 'card',
						'parent'      => 'ys-bk-cards',
						'example'     => '<div class="ys-bk-cards"><div class="ys-bk-card">…</div></div>',
					],
					'bk-badge'    => [               // 用上面 class_prefixes 宣告的 bk-
						'description' => '時段名額的小標籤。',
						'group'       => 'badge',
					],
				],
				'summary'     => '預約模組：時段、名額與預約頁版面。',
				'docs'        => "# 線上預約\n改名額請用 ys-booking__slot-update。",
			]
		);
	}
}
YSMCPEXAMPLE;
$ys_mcp_example  = strtr(
	$ys_mcp_example,
	[
		'放在模組外掛裡（例如 includes/Integrations/YSMcpModule.php），從主檔或 Plugin 類別掛上：' => __( '放在模組外掛裡（例如 includes/Integrations/YSMcpModule.php），從主檔或 Plugin 類別掛上：', 'ys-mcp' ),
		'沒裝 YS MCP 時這個 action 不會被觸發，這段程式不會執行。' => __( '沒裝 YS MCP 時這個 action 不會被觸發，這段程式不會執行。', 'ys-mcp' ),
		'一定要等於外掛資料夾名（子主題是 theme-<stylesheet>）' => __( '一定要等於外掛資料夾名（子主題是 theme-<stylesheet>）', 'ys-mcp' ),
		'必填，目前支援 1' => __( '必填，目前支援 1', 'ys-mcp' ),
		'線上預約' => __( '線上預約', 'ys-mcp' ),
		'門市預約與時段管理。' => __( '門市預約與時段管理。', 'ys-mcp' ),
		'選填：除了代稱（ys_booking）以外的前綴' => __( '選填：除了代稱（ys_booking）以外的前綴', 'ys-mcp' ),
		'自己註冊的不公開類型，開放給文章工具' => __( '自己註冊的不公開類型，開放給文章工具', 'ys-mcp' ),
		'預約頁版面' => __( '預約頁版面', 'ys-mcp' ),
		'公告' => __( '公告', 'ys-mcp' ),
		'預約規則' => __( '預約規則', 'ys-mcp' ),
		'每天的時段與名額' => __( '每天的時段與名額', 'ys-mcp' ),
		'選填：任何情況都不給 AI 查的表' => __( '選填：任何情況都不給 AI 查的表', 'ys-mcp' ),
		'選填：前台類別不是用身分前綴（ys-bk-、ys-booking-）開頭時，宣告自己的類別前綴' => __( '選填：前台類別不是用身分前綴（ys-bk-、ys-booking-）開頭時，宣告自己的類別前綴', 'ys-mcp' ),
		'模組 CSS 裡的設計類別：GreenShift 工具當成可用的類別（樣式還是在模組自己的 CSS）' => __( '模組 CSS 裡的設計類別：GreenShift 工具當成可用的類別（樣式還是在模組自己的 CSS）', 'ys-mcp' ),
		'卡片列外層（三欄、手機一欄）。' => __( '卡片列外層（三欄、手機一欄）。', 'ys-mcp' ),
		'一張預約卡片；放在 ys-bk-cards 裡。' => __( '一張預約卡片；放在 ys-bk-cards 裡。', 'ys-mcp' ),
		'用上面 class_prefixes 宣告的 bk-' => __( '用上面 class_prefixes 宣告的 bk-', 'ys-mcp' ),
		'時段名額的小標籤。' => __( '時段名額的小標籤。', 'ys-mcp' ),
		'預約模組：時段、名額與預約頁版面。' => __( '預約模組：時段、名額與預約頁版面。', 'ys-mcp' ),
		'# 線上預約\n改名額請用 ys-booking__slot-update。' => __( '# 線上預約\n改名額請用 ys-booking__slot-update。', 'ys-mcp' ),
	]
);
$ys_mcp_keys = [
	[ 'contract', __( '整數（必填）', 'ys-mcp' ), __( '契約版本，目前支援 1。沒寫或寫字串整筆不收。', 'ys-mcp' ) ],
	[ __( 'name、description', 'ys-mcp' ), __( '字串', 'ys-mcp' ), __( '後台與 module-list 顯示的名稱與說明（name 上限 100 字、description 500 字；超過只收前段，「註冊問題」會提醒）。純文字，<slug> 這類角括號原樣保留。', 'ys-mcp' ) ],
	[ 'prefixes', __( '字串陣列', 'ys-mcp' ), __( '除了身分前綴（代稱與 Text Domain，正規化成小寫底線）以外，模組還用哪些前綴（最多 10 個、4～64 字）。太廣的字（ys、wp、woocommerce…）、保護清單、別的外掛或模組已經用的前綴一律拒收；兩個模組宣告同一個前綴，兩邊都拒收。', 'ys-mcp' ) ],
	[ 'post_types', __( '字串陣列', 'ys-mcp' ), __( '開放給文章工具的不公開類型。要是這個模組自己用 register_post_type 註冊的、public 與 publicly_queryable 都是 false、不是交易類型。公開的類型本來就開放，不用宣告。', 'ys-mcp' ) ],
	[ 'content_models', __( '模型代稱 => 宣告', 'ys-mcp' ), __( '結構化內容模型，格式同 ys_mcp_content_models（見 docs/content-model.md）。meta_key（去掉開頭底線）要用自己的前綴；post_types 只能是自己註冊的類型或 post、page。', 'ys-mcp' ) ],
	[ 'options', __( 'option 名稱 => { writable, schema, description }', 'ys-mcp' ), __( 'module-options-get 只列這裡宣告而且存在的設定。可改（writable=true）的要附 type=object 的 schema，module-option-patch 只能改 properties 列出的鍵；名稱像金鑰、密碼、token 的，或模組是產品型外掛時，一律降為唯讀。', 'ys-mcp' ) ],
	[ 'tables', __( '資料表名（不含資料表前綴）=> { columns, pii, description }', 'ys-mcp' ), __( 'module-table-describe／query 只查這裡宣告而且存在的表。columns 是欄位白名單（不寫＝全部欄位）；pii 是要當個資遮蔽的欄位（跟自動判斷的一起遮，只加不減）。核心表、YS MCP 的表、產品型外掛的表不收。', 'ys-mcp' ) ],
	[ 'closed_tables', __( '字串陣列（資料表名，不含資料表前綴）', 'ys-mcp' ), __( '永不開放的表（最多 100 張）：任何情況都不給 AI 查，模組停用、移除或註冊出錯之後也一樣，別的模組也查不到。要用自己的前綴開頭，表還沒建立也可以先寫；同一張也寫在 tables 時，以不開放為準。放健康資料、身分證件這類內容的表，請寫在這裡，不要只是不寫進 tables。', 'ys-mcp' ) ],
	[ 'abilities', __( 'ability 名稱 => { approval }', 'ys-mcp' ), __( '認領自己的工具（仍用 wp_register_ability 註冊），授權頁歸在模組名下。命名空間要是自己的前綴、執行回呼要在自己的資料夾。approval：always＝永遠要核准、approval＝剛授權時預設要核准、auto＝不加嚴；破壞性的工具不能宣告 auto。', 'ys-mcp' ) ],
	[ 'style_classes', __( '類別名 => { description, group, parent, modifiers, example }', 'ys-mcp' ), __( '模組前台 CSS 裡的設計類別（最多 300 個）：GreenShift 工具列成可用類別（classes-list 的 source=module，不附 CSS）、驗證時不報 unknown_class、class-upsert 不准建同名的全域類別。類別名與 modifiers、parent 要用自己的前綴開頭（底線換成連字號，例 ys_bk → ys-bk-），不能用 gs-、gspb、wp-、has-、is-、align 這類保留開頭，也不能是別的模組宣告過的；description 必填（500 字），group 是純文字的分組名（card、title、卡片…，40 字），parent 是要搭配的外層類別，modifiers 是修飾類別（每個最多 20 個），example 是一段標記範例（2000 字）。模組資料夾的 .css 檔裡找不到的名稱會在「註冊問題」提醒（不拒收）。', 'ys-mcp' ) ],
	[ 'class_prefixes', __( '字串陣列', 'ys-mcp' ), __( '前台類別不是用身分前綴開頭時（例 acme-hero），宣告自己的類別前綴（最多 5 個）。格式是小寫英數、字母開頭、2～31 字再接一個連字號（例 acme-，中間不能再有連字號）。全部通過才採用：不是保留開頭（gs-、wp-、is-、ct-…）；不是常見工具類或框架的前綴（Bootstrap、Tailwind 的 mt-、col-、text-、btn-，Font Awesome 的 fa-，WordPress 的 menu-、page-，YANGSHEEP 全域類別的 ys-…，完整清單見 docs/module-contract.md）；沒有被別的模組宣告（先註冊的優先），也不跟別的模組的身分前綴重疊；模組資料夾的 .css 檔裡至少有一個 .前綴xxx 類別選擇器；站上其他啟用中的外掛、mu-plugins、目前佈景與父佈景的 .css 都沒有用這個前綴（撞到會寫明是誰）。通過後 style_classes 的類別名、modifiers、parent 可以用這個前綴開頭。掃描結果快取 12 小時，這一頁載入時會比對 .css 檔有沒有改過。', 'ys-mcp' ) ],
	[ __( 'class_prefixes、style_classes', 'ys-mcp' ), __( '保留前綴（不用另外寫）', 'ys-mcp' ), __( '宣告 class_prefixes 或 style_classes 即保留前綴：採用的類別前綴，加上樣式前綴（身分前綴與 prefixes 的底線換成連字號、後面接連字號，例 ys_bk → ys-bk-）。這些開頭的類別由模組自己輸出：GreenShift 的本頁 local 類別與 class-upsert 不准用，markup-validate 對沒宣告的這種類別提醒不要手寫，GreenShift 設定裡用到這些開頭的舊式全域類別會標 conflicts_with_module。模組不在模組清單時照樣保留。上面每個模組的明細有「保留前綴」一列。', 'ys-mcp' ) ],
	[ __( 'summary、docs、option_docs、table_docs', 'ys-mcp' ), __( '字串', 'ys-mcp' ), __( '給 AI 看的說明，同 ys_mcp_module_profile（上限 summary 2000 字、docs 20000 字、option_docs 與 table_docs 各 4000 字；超過只收前段，「註冊問題」會提醒）。外掛或主題根目錄的 ys-mcp-skills/ 資料夾照樣自動讀。', 'ys-mcp' ) ],
	[ __( 'block_docs、examples、operations', 'ys-mcp' ), __( '陣列', 'ys-mcp' ), __( '同 ys_mcp_module_profile 的格式（區塊說明、範例、操作提示）。', 'ys-mcp' ) ],
];
?>
<div class="ysca-kpi-grid ys-mcp-kpis">
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '註冊的模組', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( count( $ys_mcp_modules ) ) ); ?></div></div>
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '採用中', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( $ys_mcp_active ) ); ?></div></div>
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '被拒收的項目', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( $ys_mcp_rejected ) ); ?></div></div>
	<div class="ysca-kpi-card"><div class="ysca-kpi-card__label"><?php esc_html_e( '註冊問題', 'ys-mcp' ); ?></div><div class="ysca-kpi-card__value"><?php echo esc_html( number_format_i18n( $ys_mcp_err_n ) ); ?></div></div>
</div>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '模組註冊是什麼', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '站台個別開發的元件模組，用註冊點明確告訴 YS MCP 自己有哪些東西可以給 AI 用，不用靠偵測去猜。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<div class="ys-admin-note ys-admin-note--info">
			<ul class="ys-mcp-notes">
				<li><?php echo YSAdminUi::html( sprintf( /* translators: 1: action 名稱 2: 契約版本 */ __( '註冊點是 PHP 的 action <code>%1$s</code>（同一個 PHP 程序裡呼叫，不是網路 API）；目前的契約版本是 %2$s。', 'ys-mcp' ), esc_html( (string) ( $ys_mcp['action'] ?? YSModuleRegistrations::ACTION ) ), esc_html( (string) (int) ( $ys_mcp['contract'] ?? YSModuleRegistrations::CONTRACT ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
				<li><?php esc_html_e( 'YS CART、YS MENU、YS CACHE、YS MCP、YS Plugin Hub 是內建的，有自己的工具包，不走註冊點。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '宣告不等於授權：代理一樣要在「全站連線」或「連線 AI 助理」逐項授權，寫入一樣照核准規則。宣告只會讓規則更嚴，不會更鬆。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '沒註冊的模組照舊自動偵測（ys- 開頭、作者 YANGSHEEP、自家網域、子主題、白名單）。舊的 filter（ys_mcp_module_profile、ys_mcp_content_models、ys_mcp_open_post_types）照樣能用；兩邊宣告同一件事時以註冊為準。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '成功註冊過的模組，之後註冊出錯或沒有執行時，模組工具先不能讀寫它的設定、查它的資料表，不會退回自動偵測，宣告過永遠要核准的工具照樣永遠要核准；這一頁會多一張表列出原因，修好就恢復。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '這一頁不能編輯宣告；要改請改模組外掛裡的註冊程式。', 'ys-mcp' ); ?></li>
			</ul>
		</div>
	</div>
</section>

<?php if ( [] !== $ys_mcp_lost ) : // 1.7.0 ?>
<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '註冊沒有生效的模組', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '這些模組要註冊或曾經註冊成功，但現在沒有生效，所以模組工具先不能讀寫它的設定、查它的資料表。請模組的開發者照原因修好，修好就自動恢復；確定以後都不註冊了，再改回自動偵測。改回自動偵測之後，永不開放的表與永遠要核准的工具還是照舊；確定不需要了，再按「清掉保留的限制」。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<div class="ys-admin-table-frame">
			<table class="ysca-table ys-admin-table--compact">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( '模組', 'ys-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( '原因', 'ys-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( '保留的限制', 'ys-mcp' ); ?></th>
						<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '狀態', 'ys-mcp' ); ?></th>
						<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '操作', 'ys-mcp' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $ys_mcp_lost as $ys_mcp_id => $ys_mcp_row ) : ?>
					<?php
					// 每一種限制：[ 名稱, 內容… ]；內容有兩個以上時一個一行。
					$ys_mcp_kept = array_filter(
						[
							[ __( '永不開放的表：', 'ys-mcp' ), ...array_values( $ys_mcp_row['closed'] ) ],
							[ __( '永遠要核准的工具：', 'ys-mcp' ), ...array_values( $ys_mcp_row['always'] ) ],
							$ys_mcp_row['vague'] ? [ __( '永遠要核准的工具：', 'ys-mcp' ), __( '它自己的非唯讀工具全部（沒有紀錄，不知道它宣告了什麼）', 'ys-mcp' ) ] : [],
						],
						static fn( array $one ): bool => count( $one ) > 1
					);
					$ys_mcp_ask  = $ys_mcp_row['released']
						? sprintf(
							[] === $ys_mcp_row['always']
								? /* translators: %s: 模組名稱 */ __( '清掉「%s」保留的限制？清掉以後，永不開放的表會照名稱自動歸給模組，有權限的代理就查得到。', 'ys-mcp' )
								: ( [] === $ys_mcp_row['closed']
									? /* translators: %s: 模組名稱 */ __( '清掉「%s」保留的限制？清掉以後，永遠要核准的工具改照一般的核准規則。', 'ys-mcp' )
									: /* translators: %s: 模組名稱 */ __( '清掉「%s」保留的限制？清掉以後，永不開放的表會照名稱自動歸給模組，有權限的代理就查得到；永遠要核准的工具改照一般的核准規則。', 'ys-mcp' ) ),
							$ys_mcp_row['name']
						)
						: YSAdminUi::sentences(
							[
								sprintf(
									[] === $ys_mcp_row['closed']
										? /* translators: %s: 模組名稱 */ __( '把「%s」改回自動偵測？改了以後，名稱用它前綴開頭的設定與資料表，有權限的代理都查得到；模組宣告過的個資欄位、唯讀設定不再套用，只看名稱自動判斷。', 'ys-mcp' )
										: /* translators: %s: 模組名稱 */ __( '把「%s」改回自動偵測？改了以後，名稱用它前綴開頭的設定與資料表，有權限的代理都查得到（永不開放的表除外）；模組宣告過的個資欄位、唯讀設定不再套用，只看名稱自動判斷。', 'ys-mcp' ),
									$ys_mcp_row['name']
								),
								$ys_mcp_row['vague'] ? __( '它的工具改照一般的核准規則。', 'ys-mcp' ) : __( '宣告過永遠要核准的工具照樣永遠要核准。', 'ys-mcp' ),
							]
						);
					?>
					<tr>
						<td><strong><?php echo esc_html( $ys_mcp_row['name'] ); ?></strong><code><?php echo esc_html( $ys_mcp_row['slug'] ); ?></code></td>
						<td><?php echo esc_html( $ys_mcp_row['why'] ); ?></td>
						<td>
							<?php foreach ( [] === $ys_mcp_kept ? [ [ '—' ] ] : $ys_mcp_kept as $ys_mcp_line ) : ?>
								<div><?php echo count( $ys_mcp_line ) > 2 ? implode( '<br>', array_map( 'esc_html', $ys_mcp_line ) ) : esc_html( YSAdminUi::sentences( $ys_mcp_line ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 每段已 esc_html ?></div>
							<?php endforeach; ?>
						</td>
						<td class="ys-mcp-nowrap"><?php echo esc_html( $ys_mcp_row['released'] ? __( '已改回自動偵測', 'ys-mcp' ) : __( '先不開放', 'ys-mcp' ) ); ?></td>
						<td>
							<?php if ( '' !== $ys_mcp_row['step'] ) : ?>
							<div class="ys-admin-actions">
								<button type="button" class="ysca-btn ysca-btn--sm" data-ys-mcp-action="ys_mcp_module_release" data-module="<?php echo esc_attr( (string) $ys_mcp_id ); ?>" data-step="<?php echo esc_attr( $ys_mcp_row['step'] ); ?>" data-confirm="<?php echo esc_attr( $ys_mcp_ask ); ?>"><?php echo esc_html( 'clear' === $ys_mcp_row['step'] ? __( '清掉保留的限制', 'ys-mcp' ) : __( '改回自動偵測', 'ys-mcp' ) ); ?></button>
								<span class="ys-mcp-status" data-ys-mcp-status role="status" aria-live="polite"></span>
							</div>
							<?php else : ?>—<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>
</section>
<?php endif; ?>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '已註冊的模組', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '每次載入這一頁都重新收集與核對；被拒收的項目不會給 AI 用。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<?php if ( [] === $ys_mcp_modules ) : ?>
			<p class="ysca-field__hint"><?php echo esc_html( [] === $ys_mcp_lost ? __( '目前沒有模組用註冊點註冊。照下面的「操作說明」在模組外掛裡加上註冊程式就會出現在這裡。', 'ys-mcp' ) : __( '現在沒有模組註冊成功；註冊沒有生效的列在上面那張表。', 'ys-mcp' ) ); ?></p>
		<?php endif; ?>
		<?php foreach ( $ys_mcp_modules as $ys_mcp_slug => $ys_mcp_mod ) : ?>
			<?php
			$ys_mcp_gone  = 'active' === $ys_mcp_mod['status'] && in_array( (string) $ys_mcp_slug, $ys_mcp_away, true );
			$ys_mcp_badge = $ys_mcp_gone ? [ 'ysca-badge--warning', __( 'AI 連線沒有收到', 'ys-mcp' ) ] : ( $ys_mcp_status[ $ys_mcp_mod['status'] ] ?? [ 'ysca-badge--neutral', (string) $ys_mcp_mod['status'] ] );
			$ys_mcp_rows  = [];
			if ( [] !== (array) $ys_mcp_mod['prefixes'] ) {
				$ys_mcp_rows[] = [ 'prefixes', implode( __( '、', 'ys-mcp' ), array_map( static fn( $p ) => $p . '_', (array) $ys_mcp_mod['prefixes'] ) ), __( '名稱用這些開頭的 option、資料表、meta、ability 命名空間才算這個模組的', 'ys-mcp' ) ];
			}
			foreach ( (array) $ys_mcp_mod['post_types'] as $ys_mcp_type ) {
				$ys_mcp_rows[] = [ 'post_types', (string) $ys_mcp_type, __( '開放給文章工具（仍要授權文章工具）', 'ys-mcp' ) ];
			}
			foreach ( (array) $ys_mcp_mod['content_models'] as $ys_mcp_model => $ys_mcp_decl ) {
				$ys_mcp_rows[] = [ 'content_models', (string) $ys_mcp_model, sprintf( /* translators: 1: 名稱 2: meta key 3: 文章類型 */ __( '%1$s：meta %2$s；類型 %3$s', 'ys-mcp' ), $ys_mcp_decl['label'], $ys_mcp_decl['meta_key'], implode( __( '、', 'ys-mcp' ), (array) $ys_mcp_decl['post_types'] ) ) ];
			}
			foreach ( (array) $ys_mcp_mod['options'] as $ys_mcp_name => $ys_mcp_decl ) {
				$ys_mcp_rows[] = [ 'options', (string) $ys_mcp_name, $ys_mcp_join( [ $ys_mcp_decl['writable'] ? sprintf( /* translators: %s: 能改的鍵 */ __( '可改（只能改：%s）', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), (array) $ys_mcp_decl['keys'] ) ) : __( '唯讀', 'ys-mcp' ), $ys_mcp_decl['description'] ] ) ];
			}
			foreach ( (array) $ys_mcp_mod['tables'] as $ys_mcp_name => $ys_mcp_decl ) {
				$ys_mcp_rows[] = [ 'tables', (string) $ys_mcp_name, $ys_mcp_join( [ sprintf( /* translators: %s: 欄位清單 */ __( '欄位：%s', 'ys-mcp' ), null === $ys_mcp_decl['columns'] ? __( '全部', 'ys-mcp' ) : implode( __( '、', 'ys-mcp' ), (array) $ys_mcp_decl['columns'] ) ), [] !== (array) $ys_mcp_decl['pii'] ? sprintf( /* translators: %s: 欄位清單 */ __( '個資：%s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), (array) $ys_mcp_decl['pii'] ) ) : '', $ys_mcp_decl['description'] ] ) ];
			}
			if ( [] !== (array) $ys_mcp_mod['closed_tables'] ) {
				$ys_mcp_rows[] = [ 'closed_tables', implode( __( '、', 'ys-mcp' ), (array) $ys_mcp_mod['closed_tables'] ), __( '任何情況都不給 AI 查；模組停用、移除或註冊出錯之後也一樣', 'ys-mcp' ) ];
			}
			foreach ( (array) $ys_mcp_mod['abilities'] as $ys_mcp_name => $ys_mcp_decl ) {
				$ys_mcp_rows[] = [ 'abilities', (string) $ys_mcp_name, $ys_mcp_join( [ YSAbilityPolicy::risk_label( (string) $ys_mcp_decl['risk'] ), $ys_mcp_approval[ $ys_mcp_decl['approval'] ] ?? $ys_mcp_decl['approval'] ] ) ];
			}
			foreach ( (array) ( $ys_mcp_mod['class_prefixes'] ?? [] ) as $ys_mcp_name => $ys_mcp_decl ) {
				$ys_mcp_sample = array_map( 'strval', (array) ( $ys_mcp_decl['sample'] ?? [] ) );
				$ys_mcp_rows[] = [
					'class_prefixes',
					(string) $ys_mcp_name,
					$ys_mcp_join(
						[
							[] === $ys_mcp_sample
								? sprintf( /* translators: %s: 數量 */ __( '通過：模組的 .css 有 %s 個這個開頭的類別', 'ys-mcp' ), number_format_i18n( (int) ( $ys_mcp_decl['classes'] ?? 0 ) ) )
								: sprintf( /* translators: 1: 數量 2: 類別名的例子 */ __( '通過：模組的 .css 有 %1$s 個這個開頭的類別（例 %2$s）', 'ys-mcp' ), number_format_i18n( (int) ( $ys_mcp_decl['classes'] ?? 0 ) ), implode( __( '、', 'ys-mcp' ), $ys_mcp_sample ) ),
							empty( $ys_mcp_decl['partial'] )
								? __( '站上其他啟用中的外掛、mu-plugins 與佈景的 .css 沒有用到', 'ys-mcp' )
								: __( '站上其他啟用中的外掛、mu-plugins 與佈景的 .css 沒有用到（有些檔案太多或太大，沒有全部看完）', 'ys-mcp' ),
							__( 'style_classes 可以用這個開頭', 'ys-mcp' ),
						]
					),
				];
			}
			foreach ( (array) ( $ys_mcp_mod['style_classes'] ?? [] ) as $ys_mcp_name => $ys_mcp_decl ) {
				$ys_mcp_more = array_filter(
					[
						'' !== (string) $ys_mcp_decl['parent'] ? sprintf( /* translators: %s: 類別名 */ __( '外層 %s', 'ys-mcp' ), $ys_mcp_decl['parent'] ) : '',
						[] !== (array) $ys_mcp_decl['modifiers'] ? sprintf( /* translators: %s: 類別名清單 */ __( '修飾 %s', 'ys-mcp' ), implode( __( '、', 'ys-mcp' ), (array) $ys_mcp_decl['modifiers'] ) ) : '',
						! empty( $ys_mcp_decl['css_missing'] ) ? __( '模組的 .css 檔裡找不到這個類別名', 'ys-mcp' ) : '',
					]
				);
				// 後面還接外層、修飾時，說明結尾的句號拿掉（不出現「。；」）。
				$ys_mcp_desc   = [] === $ys_mcp_more ? (string) $ys_mcp_decl['description'] : (string) preg_replace( '/[。．.]+$/u', '', (string) $ys_mcp_decl['description'] );
				$ys_mcp_rows[] = [
					'style_classes',
					(string) $ys_mcp_name,
					'' !== (string) $ys_mcp_decl['group']
						? sprintf( /* translators: 1: 分組名 2: 說明 */ __( '群組 %1$s：%2$s', 'ys-mcp' ), $ys_mcp_decl['group'], implode( __( '；', 'ys-mcp' ), array_merge( [ $ys_mcp_desc ], $ys_mcp_more ) ) )
						: implode( __( '；', 'ys-mcp' ), array_merge( [ $ys_mcp_desc ], $ys_mcp_more ) ),
				];
			}
			// 0.3.0-beta.7：保留前綴（宣告了 class_prefixes 或 style_classes 就有；YSModuleRegistrations::reserved_prefixes()）。
			if ( [] !== (array) ( $ys_mcp_mod['reserved'] ?? [] ) ) {
				$ys_mcp_rows[] = [
					'reserved_prefixes',
					implode( __( '、', 'ys-mcp' ), (array) $ys_mcp_mod['reserved'] ),
					$ys_mcp_join(
						[
							__( '這些開頭的類別由模組自己輸出：GreenShift 的本頁 local 類別與 class-upsert 不准用這些開頭（local_name_is_module_prefix、class_is_module_prefix），舊式全域類別用到會標 conflicts_with_module', 'ys-mcp' ),
							'active' !== $ys_mcp_mod['status'] ? __( '模組不在模組清單時照樣保留（它的 CSS 照樣在前台）', 'ys-mcp' ) : '',
						]
					),
				];
			}
			if ( [] !== (array) $ys_mcp_mod['docs'] ) {
				$ys_mcp_rows[] = [ 'docs', implode( __( '、', 'ys-mcp' ), (array) $ys_mcp_mod['docs'] ), __( '給 AI 的說明（module-profile、site-modules 指引）', 'ys-mcp' ) ];
			}
			?>
			<details class="ys-mcp-fold" <?php echo $ys_mcp_gone || 'active' !== $ys_mcp_mod['status'] || [] !== (array) $ys_mcp_mod['rejected'] ? 'open' : ''; ?>>
				<summary>
					<strong><?php echo esc_html( (string) $ys_mcp_mod['name'] ); ?></strong>
					<code><?php echo esc_html( (string) $ys_mcp_slug ); ?></code>
					<span class="ysca-badge <?php echo esc_attr( $ys_mcp_badge[0] ); ?>"><?php echo esc_html( $ys_mcp_badge[1] ); ?></span>
					<?php if ( '' !== (string) $ys_mcp_mod['product'] ) : ?>
						<span class="ysca-badge ysca-badge--info"><?php esc_html_e( '產品型', 'ys-mcp' ); ?></span>
					<?php endif; ?>
					<?php if ( [] !== (array) $ys_mcp_mod['rejected'] ) : ?>
						<span class="ysca-badge ysca-badge--warning"><?php echo esc_html( sprintf( /* translators: %s: 數量 */ __( '拒收 %s 項', 'ys-mcp' ), number_format_i18n( count( (array) $ys_mcp_mod['rejected'] ) ) ) ); ?></span>
					<?php endif; ?>
				</summary>
				<ul class="ys-mcp-notes">
					<li><?php echo esc_html( sprintf( /* translators: 1: 檔案位置 2: 種類（外掛、佈景…） 3: 契約版本 */ __( '來源：%1$s（%2$s，契約 %3$s）', 'ys-mcp' ), (string) $ys_mcp_mod['source'], 'theme' === $ys_mcp_mod['kind'] ? __( '佈景', 'ys-mcp' ) : ( 'mu' === $ys_mcp_mod['kind'] ? 'mu-plugin' : YSAdminUi::pick( __( '外掛|種類', 'ys-mcp' ) ) ), (string) (int) $ys_mcp_mod['contract'] ) ); ?></li>
					<?php if ( '' !== (string) $ys_mcp_mod['description'] ) : ?>
						<li><?php echo esc_html( (string) $ys_mcp_mod['description'] ); ?></li>
					<?php endif; ?>
					<?php if ( $ys_mcp_gone ) : ?>
						<li><?php esc_html_e( '後台收得到它的註冊，AI 連線時沒有收到：原因與處理看上面「註冊沒有生效的模組」。', 'ys-mcp' ); ?></li>
					<?php endif; ?>
					<?php if ( 'inactive' === $ys_mcp_mod['status'] ) : ?>
						<li><?php esc_html_e( '這個模組在模組黑名單裡，或被 ys_mcp_modules filter 排除：宣告都不採用；它的資料表也不會改算到別的模組。', 'ys-mcp' ); ?></li>
					<?php endif; ?>
					<?php if ( '' !== (string) $ys_mcp_mod['product'] ) : ?>
						<li><?php esc_html_e( '產品型外掛（內建產品清單或內嵌 Hub Client）：出現在模組清單，但設定一律唯讀、資料表不開放查詢、REST 寫入照樣擋。', 'ys-mcp' ); ?></li>
					<?php endif; ?>
				</ul>
				<div class="ys-admin-table-frame">
					<table class="ysca-table ys-admin-table--compact ys-mcp-reg-table">
						<thead>
							<tr>
								<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '項目', 'ys-mcp' ); ?></th>
								<th scope="col"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></th>
								<th scope="col"><?php esc_html_e( '採用的內容', 'ys-mcp' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php if ( [] === $ys_mcp_rows ) : ?>
							<tr><td colspan="3"><span class="ysca-field__hint"><?php esc_html_e( '沒有採用任何宣告。', 'ys-mcp' ); ?></span></td></tr>
						<?php endif; ?>
						<?php foreach ( $ys_mcp_rows as $ys_mcp_row ) : ?>
							<tr>
								<td><?php echo esc_html( $ys_mcp_sections[ $ys_mcp_row[0] ] ?? $ys_mcp_row[0] ); ?></td>
								<td><code><?php echo esc_html( $ys_mcp_row[1] ); ?></code></td>
								<td><?php echo esc_html( $ys_mcp_row[2] ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php if ( [] !== (array) $ys_mcp_mod['rejected'] ) : ?>
					<div class="ys-admin-table-frame">
						<table class="ysca-table ys-admin-table--compact ys-mcp-reg-table">
							<thead>
								<tr>
									<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '被拒收的項目', 'ys-mcp' ); ?></th>
									<th scope="col"><?php esc_html_e( '名稱', 'ys-mcp' ); ?></th>
									<th scope="col"><?php esc_html_e( '原因', 'ys-mcp' ); ?></th>
								</tr>
							</thead>
							<tbody>
							<?php foreach ( (array) $ys_mcp_mod['rejected'] as $ys_mcp_row ) : ?>
								<tr>
									<td><?php echo esc_html( $ys_mcp_sections[ $ys_mcp_row['section'] ] ?? (string) $ys_mcp_row['section'] ); ?></td>
									<td><code><?php echo esc_html( (string) $ys_mcp_row['item'] ); ?></code></td>
									<td><?php echo esc_html( (string) $ys_mcp_row['reason'] ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</details>
		<?php endforeach; ?>
	</div>
</section>

<section class="ysca-card">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '註冊問題', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '整筆沒收下的註冊（看不出是誰、代稱不是自己的、內建產品、重複、契約不對、代稱撞名）、註冊程式執行時出錯、不認得的鍵；站上有同一外掛的停用副本、說明文字超過上限被截斷（truncated）、宣告的樣式類別在模組的 .css 檔裡找不到（css_missing）時也在這裡提醒（不算進數字，註冊照收）。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body">
		<?php if ( [] === $ys_mcp_errors ) : ?>
			<div class="ys-admin-note ys-admin-note--success"><p><?php esc_html_e( '沒有問題。', 'ys-mcp' ); ?></p></div>
		<?php else : ?>
			<div class="ys-admin-table-frame">
				<table class="ysca-table ys-admin-table--compact">
					<thead>
						<tr>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '模組', 'ys-mcp' ); ?></th>
							<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '問題', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '說明', 'ys-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( '位置', 'ys-mcp' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $ys_mcp_errors as $ys_mcp_error ) : ?>
						<tr>
							<td><code><?php echo esc_html( '' !== (string) $ys_mcp_error['slug'] ? (string) $ys_mcp_error['slug'] : '—' ); ?></code></td>
							<td><?php echo esc_html( YSModuleRegistrations::error_labels()[ $ys_mcp_error['code'] ] ?? __( '其他問題', 'ys-mcp' ) ); ?><br><small><code><?php echo esc_html( (string) $ys_mcp_error['code'] ); ?></code></small></td>
							<td><?php echo esc_html( (string) $ys_mcp_error['message'] ); ?></td>
							<td><code class="ys-mcp-code-path"><?php echo implode( '/<wbr>', array_map( 'esc_html', explode( '/', '' !== (string) $ys_mcp_error['source'] ? (string) $ys_mcp_error['source'] : '—' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 每段已 esc_html，只在 / 後面放 <wbr> ?></code></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</div>
</section>

<section class="ysca-card" id="ys-mcp-register-guide">
	<div class="ysca-card__head"><div><h3 class="ysca-card__title"><?php esc_html_e( '操作說明：從自己的外掛註冊', 'ys-mcp' ); ?></h3><p class="ysca-card__sub"><?php esc_html_e( '內部開發的模組外掛照這幾步接上 YS MCP；完整規格在 YS MCP 外掛的 docs/module-contract.md。', 'ys-mcp' ); ?></p></div></div>
	<div class="ysca-card__body ys-admin-stack">
		<ol class="ys-mcp-notes ys-mcp-notes--steps">
			<li><?php echo YSAdminUi::html( __( '在模組外掛裡寫一個註冊類別（YS 前綴、PSR-4），在主檔或 Plugin 類別掛 <code>add_action( \'ys_mcp_register\', … )</code>。沒裝 YS MCP 時這個 action 不會觸發，不用另外判斷。每個請求都要掛，不要包在 <code>is_admin()</code> 這類條件裡：AI 連線時不是後台頁面，沒掛上就等於沒註冊，模組工具會先不能讀寫它的設定、查它的資料表。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
			<li><?php echo YSAdminUi::html( __( '回呼裡呼叫一次 <code>$registrar-&gt;module( \'外掛資料夾名\', [ \'contract\' =&gt; 1, … ] )</code>。代稱一定要等於外掛資料夾名（mu-plugin 是檔名或子資料夾名、子主題是 theme-&lt;stylesheet&gt;）：YS MCP 看呼叫的檔案在哪裡判斷是誰，不信任自報的名字。', 'ys-mcp' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- html() 已過 wp_kses ?></li>
			<li><?php esc_html_e( '只宣告自己的東西：自己 register_post_type 的類型、自己前綴的 option、資料表與 meta、自己命名空間的 ability（仍用 wp_register_ability 註冊）。', 'ys-mcp' ); ?></li>
			<li><?php esc_html_e( '重新整理這一頁，確認「採用中」，被拒收的項目照原因修正。', 'ys-mcp' ); ?></li>
			<li><?php esc_html_e( '到「全站連線」或「連線 AI 助理」把模組的工具授權給代理（宣告不會自動授權）。', 'ys-mcp' ); ?></li>
			<li><?php esc_html_e( '代理綁的不是管理員帳號時，到「存取政策」把模組的工具加進那個角色（或使用者）的權限上限：新加入的角色上限預設是「唯讀」，模組的寫入工具不在任何預設組合裡（只有「全部」或逐一勾選才涵蓋）；沒加的話呼叫會回「超出這個連線綁定帳號的權限上限」。', 'ys-mcp' ); ?></li>
		</ol>
		<p class="ysca-field__hint"><?php esc_html_e( '完整範例（模組代稱 ys-booking；照自己的外掛改名稱）：', 'ys-mcp' ); ?></p>
		<pre class="ys-mcp-pre"><?php echo esc_html( $ys_mcp_example ); ?></pre>
		<div class="ys-admin-table-frame">
			<table class="ysca-table ys-admin-table--compact ys-mcp-key-table">
				<thead>
					<tr>
						<th scope="col" class="ys-mcp-nowrap"><?php esc_html_e( '鍵', 'ys-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( '型別', 'ys-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( '意思與規則', 'ys-mcp' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $ys_mcp_keys as $ys_mcp_key ) : ?>
					<tr>
						<td><code class="ys-mcp-code-wrap"><?php echo esc_html( $ys_mcp_key[0] ); ?></code></td>
						<td><?php echo esc_html( $ys_mcp_key[1] ); ?></td>
						<td><?php echo esc_html( $ys_mcp_key[2] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<div class="ys-admin-note ys-admin-note--warning">
			<p><strong><?php esc_html_e( '安全規則', 'ys-mcp' ); ?></strong></p>
			<ul class="ys-mcp-notes">
				<li><?php esc_html_e( '宣告不等於授權：代理要逐項授權；寫入照核准規則；module-option-patch 永遠要核准。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '只能更嚴：破壞性工具不能宣告免核准；名稱像金鑰的設定不能宣告可改；個資欄位只加不減；可改的設定只能改 schema 列出的鍵。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '歸屬核對：宣告別人的文章類型、option、資料表、meta 或 ability 一律拒收，記在上面的「被拒收的項目」。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '封鎖清單解不開：核心設定與資料表、金流物流設定、YS MCP／Hub／YS CART／YS MENU 的設定、交易類型（訂單、優惠券、訂閱）、YS MCP 自己的表與工具；產品型外掛的設定、資料表與 REST 寫入。', 'ys-mcp' ); ?></li>
				<li><?php esc_html_e( '宣告錯誤（型別不對、不是自己的、重複）只拒收那一項，不影響 YS MCP 與其他模組；註冊程式執行時出錯也一樣，記在「註冊問題」。', 'ys-mcp' ); ?></li>
			</ul>
		</div>
	</div>
</section>
