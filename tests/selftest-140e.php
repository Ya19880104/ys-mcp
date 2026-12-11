<?php
/**
 * YS MCP 1.4.0 自我測試：Elementor 動態標籤受控開放（ACF、JetEngine），JetEngine listing 範本。
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-140e.php --user=<管理員>
 * 需要 Elementor、Elementor Pro（文章、ACF 標籤）、ACF、JetEngine；少了哪個，那幾項記 SKIP。
 * 涵蓋（編號＝測項分組）：
 * 1 註冊：elementor 工具包 13 支、dynamic-tags-list 是讀取、set-content 的 dynamic 參數嚴格、有驗證與預覽、指引 elementor-dynamic。
 * 2 開放政策（單元）：拒絕清單與原因、名稱規則、群組、filter 只能加；組字串用 Elementor 自己的解析器讀得回來；控制項動態分類。
 * 3 elementor-dynamic-tags-list：清單、拒絕清單、群組篩選、標籤明細（ACF、JetEngine 可選欄位只列合用的、使用者欄位不列、拒絕的設定）。
 * 4 element-set-content 綁 ACF、JetEngine、文章標籤：存進去的 __dynamic__ 讀回、用 Elementor 前台渲染出欄位值。
 * 5 重送不變（標籤 ID 沿用）、element-get 的 dynamic、widget-schema 的 dynamic。
 * 6 每一種拒絕（代碼）都沒有寫入：原始 __dynamic__、不存在的標籤、拒絕的標籤與群組、控制項不支援、分類不合、設定不存在或不開放、
 *   選項不開放、不支援的設定型別、ACF／JetEngine／meta 欄位不存在或是私有、秘密、個資、HTML 規則、長度、衝突、移除沒綁的、格式、上限、原子元件。
 * 7 移除（null）、綁著標籤時改固定值會提醒、舊鎖拒絕。
 * 8 存檔被其他外掛改掉（讀回對不上）→ 還原成改之前、回 verify_failed（set-content、insert、page-write）。
 * 9 核准流程：授權設「要核准」時開單、預覽列出動態標籤、核准後重送寫入。
 * 10 權限：沒登入不能列標籤；投稿者不能改別人的頁。
 * 11 element-insert、page-write 元素上的 dynamic 鍵；page-write 保留原本的 __dynamic__；page-write 預覽列出動態標籤。
 * 12 JetEngine listing 範本（jet-engine 文章類型）：模擬不公開時 elementor 工具包可以編、文章工具照舊不開放；Jet 元件與 Listing Grid 可以放；範本渲染出目前物件的欄位。
 * 13 會自己取資料的元件（JetEngine Dynamic Field／Image／Link／Terms／Meta／Repeater、Listing Grid 一族、Pro 的 Post Info）的資料來源設定：
 *   每一條拒絕（代碼與設定路徑）、開放的寫法通過；頁面上原本就有的照指紋原樣保留（set-content 改別的設定、page-write 原樣帶回），
 *   改了資料來源就整組重新檢查、沒有寫入；insert 新元件照檢查；管理員允許寫死樣式時，原始 __dynamic__ 與資料來源照樣拒收；
 *   驗證階段（開核准單前）就擋；widgets-list、dynamic-tags-list 的 per_page 預設值跟 schema 一樣。
 * 14 子類別與設定鍵：jet-object-property-image 的 custom_object_prop、object_context、object_prop；不開放的標籤的子類別換名稱註冊也擋；
 *   關聯標籤的 rel_*_from／rel_*_var、Query Builder 計算的屬性；jet-repeater-field-data（使用者 repeater、子欄位存在、秘密與個資）；
 *   ACF 使用者群組與個資欄位；JetEngine 選項頁要綁定帳號有它的能力；資料來源設定的型別（該是純量的給陣列）；listing 範本列的類型與分類法要公開。
 *   每條拒絕都用 MCP 工具送、確認沒有寫入（舊版會寫進去）。
 * 15 發版前最後審查：會讀資料的短代碼（jet_engine、jet_engine_data、acf、未發布的 elementor-template…；Elementor 元件、文章內容、區塊屬性、
 *   舊內容照收並警告、跳脫寫法照收）、Elementor meta 不能用 meta 工具寫；Calendar／Multi-day Calendar／Maps Listing 自己的設定；
 *   WooCommerce 商品查詢的狀態與可見度；草稿 listing 範本；巨集後面藏 {…} 設定；關聯 meta 欄位名稱像個資；repeater 子欄位跟使用者 repeater 同名；
 *   ACF 標籤子類別換群組；ACF 使用者群組的 user_role 位置；hide_widget_if 大小寫與前後空白；官方 update-page-settings 改 listing 範本的頁面設定。
 * 16～19 第二到第五次審查：Elementor 元件邊界、sprintf 格式欄位、過濾後的開頭與 before／after、JetEngine 的 Gutenberg 區塊。
 * 20 第五次審查 F1：Rank Math（文章、分類項目、作者、社群分享、全站設定、canonical）、posts-import 與 products-import 的文字欄位、
 *   退款原因、優惠券代碼、新使用者姓名、YS CART 改生日原因、選單名稱與網址、Blocksy 字串鍵：會讀資料的短代碼擋下、舊的照收並警告。
 * 21 第六次審查 B1：網址的帳號密碼段、主機藏短代碼（esc_url_raw 不編碼這一段，屬性用 U+00A0 隔開）：YSShortcodeGuard::check_url、
 *   選單自訂網址（新增、修改）、products-import 的 external_url、Elementor 連結擋下，舊的照收並警告；S1 訂單改狀態的備註。
 * 22 第七次審查 X1、X2：存原值、輸出時才 esc_url 的網址（esc_url 會刪的字元拆開名稱與 scheme://、;// 換成 ://、%0a 刪掉）、
 *   core/navigation-link 輸出前 rawurldecode（帳號密碼段的 %5B %5D %C2%A0）：區塊的 url 屬性、Elementor 連結、Blocksy 網址鍵、
 *   navigation-create、navigation-link-add 擋下；一般文字、程式碼註解、路徑與查詢字串的 %5B 照收。
 * 23 短代碼過濾器補審：A esc_url 顯示用的 &→&#038; 讓前段變短、前段重複出現時方括號不編碼；B HTML 屬性解開實體（Interactivity API
 *   data-wp-context）、新的 data-wp-context 不收；C JetEngine 先解實體再清理的網址（added_to_store_url、標記圖片）；D 核心 [caption]
 *   回傳包住的內容把名稱接起來；E element-set-style 一律過守門、寫死顏色只收合法 CSS、短代碼指紋綁元素與設定路徑（element-duplicate
 *   同頁一字不改的複本照收並警告）；blocksy-restore 快照裡新的短代碼不收；寫入點普查：優惠券代碼看 set_code 再解一次實體後的值、
 *   revision-restore 寫回的修訂版 meta、block-pattern-insert（主題／外掛 pattern）擋新的短代碼，post-duplicate 複製的 meta 照收並警告。
 * 自建的東西一律帶 ysmcp03-140e／ysmcp03_140e 前綴：頁面、listing 範本、附件、投稿者帳號、代理（含核准單與稽核）、
 * 只在這個程序註冊的 ACF 本機欄位群組、JetEngine meta box 欄位與選項頁、Elementor 標籤、短代碼、不公開的分類法與文章類型（不寫資料庫；結尾拿掉）。外部 HTTP 一律擋。
 * WP-CLI 下 Elementor 會省略控制項的選項（前台最佳化）；測具在開頭關掉，跟 MCP 端點（REST 請求）一樣看得到選項，結尾還原。
 * 結束時讀回比對：文章總數、使用者總數、wp_options 名稱跟測前一樣，沒有留下 ysmcp03-140e 的文章、帳號、代理、meta。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（還沒實作）新類別不存在時，該項以例外記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Security\YSShortcodeGuard;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Core\YSPostMetaTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\Elementor\YSElementorArgs;
use YangSheep\MCP\Tools\Elementor\YSElementorDataSources;
use YangSheep\MCP\Tools\Elementor\YSElementorDynamic;
use YangSheep\MCP\Tools\Elementor\YSElementorDynamicFields;
use YangSheep\MCP\Tools\Elementor\YSElementorFieldAccess;
use YangSheep\MCP\Tools\Elementor\YSElementorListingSettings;
use YangSheep\MCP\Tools\Elementor\YSElementorPack;
use YangSheep\MCP\Tools\Elementor\YSElementorRepeaterFields;
use YangSheep\MCP\Tools\Elementor\YSElementorPermission;
use YangSheep\MCP\Tools\Elementor\YSElementorReadTools;
use YangSheep\MCP\Tools\Elementor\YSElementorRules;
use YangSheep\MCP\Tools\Elementor\YSElementorTree;
use YangSheep\MCP\Tools\Elementor\YSElementorWriteTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;

$e_fail  = 0;
$e_pass  = 0;
$e_skip  = 0;
$e_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$e_fail, &$e_pass ): void {
	if ( $ok ) {
		++$e_pass;
		echo "PASS  {$label}\n";
	} else {
		++$e_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 1200 ) . ')' : '' ) . "\n";
	}
};
$e_skipped = static function ( string $label, string $why ) use ( &$e_skip ): void {
	++$e_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$e_try = static function ( string $label, callable $fn ) use ( $e_check, $e_skipped ): void {
	try {
		$r = $fn();
		if ( is_array( $r ) && isset( $r['skip'] ) ) {
			$e_skipped( $label, (string) $r['skip'] );
			return;
		}
		$e_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$e_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$e_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR );

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$e_admin = get_current_user_id();
$e_agent = 0;
$e_posts = [];
$e_list  = 0; // [12] 建的 listing 範本（[13] 也用）。
$e_users = [];
$e_page  = 0;
$e_list  = 0;
$e_att   = 0;
$e_sub_tag = null; // [14] 只在這個程序註冊的子類別標籤（結尾拿掉）。
$e_acf_sub = null; // [15] 只在這個程序註冊的 ACF 標籤子類別（換到 post 群組；結尾拿掉）。

// 測前：上次沒清乾淨就停。
foreach ( YSAgentRepository::all() as $e_row ) {
	if ( 0 === strpos( (string) $e_row['name'], 'ysmcp03-140e' ) ) {
		echo "FAIL  已經有名稱 ysmcp03-140e 開頭的代理（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
		exit( 1 );
	}
}
$e_left_sql  = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( 'ysmcp03-140e' ) . '%' ); // phpcs:ignore WordPress.DB
$e_meta_sql  = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( 'ysmcp03_140e' ) . '%', $wpdb->esc_like( '_ysmcp03_140e' ) . '%' ); // phpcs:ignore WordPress.DB
$e_user_sql  = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( 'ysmcp03-140e' ) . '%' ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $e_left_sql ) > 0 || (int) $wpdb->get_var( $e_meta_sql ) > 0 || (int) $wpdb->get_var( $e_user_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有 ysmcp03-140e 的文章、meta 或帳號（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$e_opt_sql     = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$e_opt_names   = (array) $wpdb->get_col( $e_opt_sql ); // phpcs:ignore WordPress.DB
$e_posts_all   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
$e_users_all   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ); // phpcs:ignore WordPress.DB
$e_block_http  = static fn() => new \WP_Error( 'ysmcp03_140e_no_http', '測具不打外網' );
add_filter( 'pre_http_request', $e_block_http, PHP_INT_MAX );

// 環境。
$e_has_el   = class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->dynamic_tags );
$e_has_tag  = static fn( string $name ): bool => class_exists( YSElementorDynamic::class ) && null !== YSElementorDynamic::tag( $name );
$e_has_acf  = function_exists( 'acf_add_local_field_group' ) && function_exists( 'acf_get_field' );
$e_has_jet  = function_exists( 'jet_engine' ) && isset( jet_engine()->meta_boxes ) && is_object( jet_engine()->meta_boxes );
$e_jet_keep = null;

// 模擬 MCP 端點（REST 請求）：WP-CLI 下 Elementor 會省略控制項的 options（Performance::should_optimize_controls），
// REST 請求不會。在任何控制項初始化之前關掉（只在這個程序；結尾還原）。
$e_perf_keep = null;
$e_perf_prop = null;
if ( class_exists( '\Elementor\Core\Frontend\Performance' ) ) {
	try {
		$e_perf_prop = new \ReflectionProperty( '\Elementor\Core\Frontend\Performance', 'is_frontend' );
		$e_perf_prop->setAccessible( true );
		$e_perf_keep = [ $e_perf_prop->getValue() ];
		$e_perf_prop->setValue( null, false );
	} catch ( \Throwable $e ) {
		$e_perf_prop = null;
		unset( $e );
	}
}

// ACF 本機欄位群組、JetEngine meta box 欄位：在任何標籤的控制項初始化之前註冊（標籤的選項在第一次讀控制項時算好）。只在這個程序、不寫資料庫。
if ( $e_has_acf ) {
	acf_add_local_field_group(
		[
			'key'      => 'group_ysmcp03_140e',
			'title'    => 'ysmcp03-140e 群組',
			'fields'   => [
				[
					'key'   => 'field_ysmcp03_140e_text',
					'label' => 'ysmcp03 文字',
					'name'  => 'ysmcp03_140e_text',
					'type'  => 'text',
				],
				[
					'key'           => 'field_ysmcp03_140e_img',
					'label'         => 'ysmcp03 圖片',
					'name'          => 'ysmcp03_140e_img',
					'type'          => 'image',
					'return_format' => 'id',
				],
			],
			'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ] ] ],
		]
	);
}
if ( $e_has_jet ) {
	$e_mb       = jet_engine()->meta_boxes;
	$e_ctx_prop = new \ReflectionProperty( get_class( $e_mb ), '_fields_by_context' );
	$e_ctx_prop->setAccessible( true );
	$e_jet_keep = [ $e_mb->meta_fields, $e_ctx_prop->getValue( $e_mb ) ];
	$e_mb->store_fields(
		'page',
		[
			[
				'name'        => 'ysmcp03_140e_jet',
				'title'       => 'ysmcp03 Jet 文字',
				'type'        => 'text',
				'object_type' => 'field',
			],
			[
				'name'        => 'ysmcp03_140e_jimg',
				'title'       => 'ysmcp03 Jet 圖片',
				'type'        => 'media',
				'object_type' => 'field',
			],
		],
		'post_type'
	);
	// 14 用：文章的 repeater（含巢狀、像個資的子欄位）、使用者 meta box 的 repeater（不開放）。
	$e_mb->store_fields(
		'page',
		[
			[
				'name'            => 'ysmcp03_140e_rep',
				'title'           => 'ysmcp03 Jet repeater',
				'type'            => 'repeater',
				'object_type'     => 'field',
				'repeater-fields' => [
					[
						'name'  => 'ysmcp03_140e_sub',
						'title' => 'ysmcp03 子欄位',
						'type'  => 'text',
					],
					[
						'name'  => 'ysmcp03_140e_remail',
						'title' => 'ysmcp03 子欄位信箱',
						'type'  => 'text',
					],
					// 15 用：跟使用者 repeater 的子欄位同名。
					[
						'name'  => 'ysmcp03_140e_both',
						'title' => 'ysmcp03 同名子欄位',
						'type'  => 'text',
					],
					[
						'name'            => 'ysmcp03_140e_inner',
						'title'           => 'ysmcp03 內層 repeater',
						'type'            => 'repeater',
						'repeater-fields' => [
							[
								'name'  => 'ysmcp03_140e_deep',
								'title' => 'ysmcp03 內層子欄位',
								'type'  => 'text',
							],
						],
					],
				],
			],
		],
		'post_type'
	);
	$e_mb->store_fields(
		'user',
		[
			[
				'name'            => 'ysmcp03_140e_urep',
				'title'           => 'ysmcp03 使用者 repeater',
				'type'            => 'repeater',
				'object_type'     => 'field',
				'repeater-fields' => [
					[
						'name'  => 'ysmcp03_140e_usub',
						'title' => 'ysmcp03 使用者子欄位',
						'type'  => 'text',
					],
					[
						'name'  => 'ysmcp03_140e_both',
						'title' => 'ysmcp03 使用者同名子欄位',
						'type'  => 'text',
					],
				],
			],
		],
		'user'
	);
}
// 14 用：ACF 使用者群組的欄位、像個資的欄位（本機欄位群組，不寫資料庫；結尾拿掉）。
if ( $e_has_acf ) {
	acf_add_local_field_group(
		[
			'key'      => 'group_ysmcp03_140e_user',
			'title'    => 'ysmcp03-140e 使用者群組',
			'fields'   => [
				[
					'key'   => 'field_ysmcp03_140e_ubio',
					'label' => 'ysmcp03 使用者簡介',
					'name'  => 'ysmcp03_140e_ubio',
					'type'  => 'text',
				],
			],
			'location' => [ [ [ 'param' => 'user_form', 'operator' => '==', 'value' => 'all' ] ] ],
		]
	);
	acf_add_local_field_group(
		[
			'key'      => 'group_ysmcp03_140e_more',
			'title'    => 'ysmcp03-140e 群組二',
			'fields'   => [
				[
					'key'   => 'field_ysmcp03_140e_phone',
					'label' => 'ysmcp03 電話',
					'name'  => 'ysmcp03_140e_phone',
					'type'  => 'text',
				],
			],
			'location' => [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => 'page' ] ] ],
		]
	);
	// 15 用：位置規則是 user_role（使用者角色）的群組，也是使用者資料。
	acf_add_local_field_group(
		[
			'key'      => 'group_ysmcp03_140e_role',
			'title'    => 'ysmcp03-140e 角色群組',
			'fields'   => [
				[
					'key'   => 'field_ysmcp03_140e_rbio',
					'label' => 'ysmcp03 角色簡介',
					'name'  => 'ysmcp03_140e_rbio',
					'type'  => 'text',
				],
			],
			'location' => [ [ [ 'param' => 'user_role', 'operator' => '==', 'value' => 'all' ] ] ],
		]
	);
}
// 14 用：JetEngine 選項頁（綁定帳號沒有它要的能力 ysmcp03_140e_cap）：只放進這個程序的選項頁清單（不寫資料庫；結尾還原清單）。
$e_op_keep = null;
$e_op_mgr  = function_exists( 'jet_engine' ) && isset( jet_engine()->options_pages ) && is_object( jet_engine()->options_pages ) && is_array( jet_engine()->options_pages->registered_pages ?? null ) ? jet_engine()->options_pages : null;
if ( null !== $e_op_mgr ) {
	$e_op_keep = [ $e_op_mgr->registered_pages, $e_op_mgr->options_list ];
	try {
		if ( ! class_exists( 'Jet_Engine_Options_Page_Factory' ) && method_exists( $e_op_mgr, 'component_path' ) ) {
			require_once $e_op_mgr->component_path( 'options-page.php' );
		}
		$e_op_mgr->register_new_options_page(
			[
				'slug'       => 'ysmcp03-140e-op',
				'capability' => 'ysmcp03_140e_cap',
				'labels'     => [
					'name'      => 'ysmcp03-140e 選項頁',
					'menu_name' => 'ysmcp03-140e 選項頁',
				],
				'parent'     => '',
				'position'   => null,
				'icon'       => '',
				'fields'     => [
					[
						'name'        => 'ysmcp03_140e_opt',
						'title'       => 'ysmcp03 選項',
						'type'        => 'text',
						'object_type' => 'field',
					],
				],
			]
		);
		$e_op_obj = $e_op_mgr->registered_pages['ysmcp03-140e-op'] ?? null;
		if ( is_object( $e_op_obj ) ) {
			remove_action( 'admin_menu', [ $e_op_obj, 'register_menu_page' ], 99 );
		}
	} catch ( \Throwable $e ) {
		$e_op_mgr->registered_pages = $e_op_keep[0];
		$e_op_mgr->options_list     = $e_op_keep[1];
		$e_op_mgr                   = null;
		unset( $e );
	}
}
// 13 用：只在這個程序註冊的短代碼、不公開的分類法與文章類型（不寫資料庫；結尾拿掉）。
add_shortcode( 'ysmcp03_140e_sc', static fn(): string => 'ysmcp03 短代碼輸出' );
register_taxonomy( 'ysmcp03_140e_tax', 'post', [ 'public' => false, 'publicly_queryable' => false, 'show_ui' => false, 'rewrite' => false ] );
register_post_type( 'ysmcp03_140e_hidden', [ 'public' => false, 'rewrite' => false ] );

$e_call = static function ( string $action, array $args ): array {
	$res  = YSToolCaller::call( 140, [ 'name' => YSAbilityPolicy::tool_name( 'ys-mcp/elementor-' . $action ), 'arguments' => $args ] );
	$r    = (array) ( $res['result'] ?? [] );
	$text = (string) ( $r['content'][0]['text'] ?? '' );
	$data = json_decode( $text, true );
	return [
		'error'       => true === ( $r['isError'] ?? null ),
		'code'        => (string) ( $r['structuredContent']['code'] ?? '' ),
		'text'        => $text,
		'approval_id' => (int) ( $r['structuredContent']['approval_id'] ?? 0 ),
		'data'        => is_array( $data ) ? $data : [],
	];
};
$e_tree = static function ( int $id ): array {
	wp_cache_delete( $id, 'post_meta' );
	$tree = json_decode( (string) get_post_meta( $id, '_elementor_data', true ), true );
	return is_array( $tree ) ? $tree : [];
};
$e_raw  = static function ( int $id ): string {
	wp_cache_delete( $id, 'post_meta' );
	return (string) get_post_meta( $id, '_elementor_data', true );
};
$e_lock = static function ( int $id ) use ( $e_raw ): array {
	clean_post_cache( $id );
	$p = get_post( $id );
	return [
		'expected_hash'     => md5( $e_raw( $id ) ),
		'expected_modified' => $p instanceof \WP_Post ? (string) $p->post_modified_gmt : '',
	];
};
$e_node = static function ( int $id, string $eid ) use ( $e_tree ): array {
	$tree = $e_tree( $id );
	$path = YSElementorTree::resolve_one( $tree, $eid );
	return is_array( $path ) ? (array) YSElementorTree::node_at( $tree, $path ) : [];
};
$e_dyn  = static fn( int $id, string $eid ): array => (array) ( $e_node( $id, $eid )['settings']['__dynamic__'] ?? [] );
// 把一頁用 Elementor 前台渲染（模擬瀏覽這一頁：主查詢、全域 $post、JetEngine 目前物件）。
$e_render = static function ( int $id, ?\WP_Post $current = null ): string {
	global $wp_query, $wp_the_query, $post;
	$keep = [ $wp_query, $wp_the_query, $post ];
	$p    = get_post( $id );
	$obj  = $current ?? $p;
	$q    = new \WP_Query();
	// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- 測試渲染時模擬主查詢，結束還原
	$q->queried_object    = $obj;
	$q->queried_object_id = (int) $obj->ID;
	$q->is_page           = 'page' === $obj->post_type;
	$q->is_single         = ! $q->is_page;
	$q->is_singular       = true;
	$q->posts             = [ $obj ];
	$q->post              = $obj;
	$q->post_count        = 1;
	$q->found_posts       = 1;
	$wp_query             = $q;
	$wp_the_query         = $q;
	$post                 = $obj;
	setup_postdata( $obj );
	$jet = function_exists( 'jet_engine' ) && isset( jet_engine()->listings ) && isset( jet_engine()->listings->data ) ? jet_engine()->listings->data : null;
	if ( $jet ) {
		$jet->reset_current_object();
		$jet->set_current_object( $obj );
	}
	try {
		$html = (string) \Elementor\Plugin::$instance->frontend->get_builder_content( $id, false );
	} finally {
		if ( $jet ) {
			$jet->reset_current_object();
		}
		[ $wp_query, $wp_the_query, $post ] = $keep;
		if ( $post instanceof \WP_Post ) {
			setup_postdata( $post );
		}
	}
	// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
	return $html;
};
$e_new_post = static function ( array $args ) use ( &$e_posts ): int {
	$id = wp_insert_post( $args + [ 'post_status' => 'draft', 'post_type' => 'page' ], true );
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試文章失敗：' . $id->get_error_message() );
	}
	$e_posts[] = (int) $id;
	return (int) $id;
};
$e_count_approvals = static function ( int $agent ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $agent ) ); // phpcs:ignore WordPress.DB
};
// 核准：直接改狀態（不觸發核准後的動作，例：執行前備份），跟 selftest-120 一樣。
$e_approve = static function ( int $id ) use ( $wpdb, $e_admin ): void {
	$wpdb->update( YSTableMaker::table( 'approvals' ), [ 'status' => 'approved', 'decided_at' => gmdate( 'Y-m-d H:i:s' ), 'decided_by' => $e_admin, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
};
$e_tools = [ 'dynamic-tags-list', 'page-read', 'element-get', 'widget-schema', 'element-set-content', 'element-insert', 'page-write' ];
$e_use   = static function ( array $levels ) use ( &$e_agent ): void {
	YSGrantRepository::replace( $e_agent, $levels, YSGrantRepository::SET_BY_ADMIN );
	YSRequestContext::set( YSAgentRepository::find( $e_agent ), '127.0.0.1' );
};
$e_all   = static function ( string $level ) use ( $e_tools ): array {
	$out = [];
	foreach ( $e_tools as $tool ) {
		$out[ 'ys-mcp/elementor-' . $tool ] = $level;
	}
	return $out;
};
$e_has = static fn( array $tags ): bool => [] === array_filter( $tags, static fn( string $t ): bool => ! YSElementorDynamic::tag( $t ) );

$e_acf_text = 'field_ysmcp03_140e_text:ysmcp03_140e_text';
$e_acf_img  = 'field_ysmcp03_140e_img:ysmcp03_140e_img';

try {
	if ( ! $e_has_el ) {
		throw new \RuntimeException( '站上沒有 Elementor，這個測具要在有 Elementor 的站跑' );
	}
	$e_made = YSAgentRepository::create( [ 'name' => 'ysmcp03-140e-agent', 'user_id' => $e_admin ], $e_admin );
	if ( is_wp_error( $e_made ) ) {
		throw new \RuntimeException( '建立測試代理失敗：' . $e_made->get_error_message() );
	}
	$e_agent = (int) $e_made[0];
	$e_use( $e_all( 'auto' ) );

	// 測試頁：container（沒有 container 就用 section > column）裡放標題、按鈕、圖片、內文，另一個標題帶「原本就有的」動態標籤。
	$e_att  = (int) wp_insert_attachment(
		[
			'post_title'     => 'ysmcp03-140e 圖',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'guid'           => home_url( '/wp-content/uploads/ysmcp03-140e.png' ),
		],
		false,
		0,
		true
	);
	if ( $e_att <= 0 ) {
		throw new \RuntimeException( '建立測試附件失敗' );
	}
	$e_posts[] = $e_att;
	$e_page    = $e_new_post( [ 'post_title' => 'ysmcp03-140e 動態頁' ] );
	$e_old_tag = '[elementor-tag id="a1b2c3d" name="post-title" settings="%7B%7D"]';
	$e_widgets = [
		[ 'id' => 'e140h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 靜態一' ], 'elements' => [] ],
		[ 'id' => 'e140h2', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 靜態二' ], 'elements' => [] ],
		[ 'id' => 'e140h3', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 靜態三' ], 'elements' => [] ],
		[ 'id' => 'e140b1', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [ 'text' => 'ysmcp03 按鈕', 'link' => [ 'url' => 'https://example.com/', 'is_external' => '', 'nofollow' => '' ] ], 'elements' => [] ],
		[ 'id' => 'e140i1', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => [], 'elements' => [] ],
		[ 'id' => 'e140t1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>ysmcp03 內文</p>' ], 'elements' => [] ],
		[ 'id' => 'e140h4', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 既有', '__dynamic__' => [ 'title' => $e_old_tag ] ], 'elements' => [] ],
	];
	$e_container = YSElementorRules::element_type( 'container' ) ? 'container' : 'section';
	$e_data      = 'container' === $e_container
		? [ [ 'id' => 'e140c1', 'elType' => 'container', 'settings' => [], 'elements' => $e_widgets ] ]
		: [ [ 'id' => 'e140c1', 'elType' => 'section', 'settings' => [], 'elements' => [ [ 'id' => 'e140k1', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => $e_widgets ] ] ] ];
	update_post_meta( $e_page, '_elementor_edit_mode', 'builder' );
	update_post_meta( $e_page, '_elementor_template_type', 'wp-page' );
	update_post_meta( $e_page, '_elementor_data', wp_slash( (string) wp_json_encode( $e_data ) ) );
	update_post_meta( $e_page, 'ysmcp03_140e_text', 'ysmcp03 ACF 值' );
	update_post_meta( $e_page, '_ysmcp03_140e_text', 'field_ysmcp03_140e_text' );
	update_post_meta( $e_page, 'ysmcp03_140e_img', (string) $e_att );
	update_post_meta( $e_page, '_ysmcp03_140e_img', 'field_ysmcp03_140e_img' );
	update_post_meta( $e_page, 'ysmcp03_140e_jet', 'ysmcp03 Jet 值' );
	update_post_meta( $e_page, 'ysmcp03_140e_plain', 'ysmcp03 一般 meta' );
	update_post_meta( $e_page, 'ysmcp03_140e_address', 'ysmcp03 地址' ); // 15 用：Maps Listing 的地址欄位（名稱像個資）。
	clean_post_cache( $e_page );

	// ═══════════════ 1. 註冊 ═══════════════
	$e_try(
		'[1] elementor 工具包 13 支；dynamic-tags-list 是讀取（edit_posts、嚴格 schema）；set-content 只有 element_id 必填、dynamic 參數嚴格（tag 樣式、null 可移除、最多 20 個、只收 tag 與 settings）、有驗證與預覽',
		static function () use ( $e_json ) {
			$defs = ( new YSElementorPack() )->abilities();
			$list = $defs['dynamic-tags-list'] ?? [];
			$set  = $defs['element-set-content'] ?? [];
			$dyn  = $set['input_schema']['properties']['dynamic'] ?? [];
			$bind = $dyn['additionalProperties'] ?? [];
			$ok   = 13 === count( $defs )
				&& YSAbilityPolicy::RISK_READ === ( $list['risk'] ?? '' ) && 'edit_posts' === ( $list['capability'] ?? '' )
				&& false === ( $list['input_schema']['additionalProperties'] ?? null ) && is_callable( $list['execute'] ?? null )
				&& [ 'post_id', 'element_id', 'expected_hash', 'expected_modified' ] === ( $set['input_schema']['required'] ?? [] )
				&& 'object' === ( $dyn['type'] ?? '' ) && YSElementorDynamic::MAX_BINDINGS === ( $dyn['maxProperties'] ?? 0 ) && 1 === ( $dyn['minProperties'] ?? 0 )
				&& [ 'object', 'null' ] === ( $bind['type'] ?? [] ) && false === ( $bind['additionalProperties'] ?? null ) && [ 'tag' ] === ( $bind['required'] ?? [] )
				&& '^[A-Za-z0-9_-]+$' === ( $bind['properties']['tag']['pattern'] ?? '' )
				&& is_callable( $set['validate'] ?? null ) && is_callable( $set['preview'] ?? null );
			return $ok ? true : $e_json( [ count( $defs ), $list['risk'] ?? null, $set['input_schema']['required'] ?? null, $dyn, isset( $set['validate'], $set['preview'] ) ] );
		}
	);
	$e_try(
		'[1] 指引 elementor-dynamic 已列入（有標題說明）、檔案存在且寫到工具、dynamic 寫法、JetEngine listing、拒絕原因與錯誤代碼；elementor 指引有新工具與 dynamic_tag_rejected 的處理',
		static function () {
			$pack  = new YSElementorPack();
			$file  = YS_MCP_PLUGIN_DIR . 'guides/elementor-dynamic.md';
			$text  = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$main  = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'guides/elementor.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$miss  = [];
			foreach ( [ 'ys-mcp__elementor-dynamic-tags-list', 'element-set-content', '"dynamic"', 'null', 'field_key:欄位名稱', 'meta_field', 'jet-engine', 'lisitng_id', 'shortcode', 'request-arg', 'dynamic_tag_denied', 'dynamic_field_not_found', 'dynamic_category_mismatch', 'verify_failed', '__dynamic__' ] as $w ) {
				if ( false === strpos( $text, $w ) ) {
					$miss[] = 'dynamic:' . $w;
				}
			}
			foreach ( [ 'ys-mcp__elementor-dynamic-tags-list', 'dynamic_tag_rejected', 'elementor-dynamic' ] as $w ) {
				if ( false === strpos( $main, $w ) ) {
					$miss[] = 'elementor:' . $w;
				}
			}
			$meta = $pack->guide_meta()['elementor-dynamic'] ?? [];
			$ok   = in_array( 'elementor-dynamic', $pack->guides(), true ) && in_array( 'elementor', $pack->guides(), true ) && 2 === count( (array) $meta ) && [] === $miss;
			return $ok ? true : implode( '、', $miss ) . ' meta=' . wp_json_encode( $meta );
		}
	);
	$e_try(
		'[1] ability ys-mcp/elementor-dynamic-tags-list 已註冊',
		static function () {
			if ( ! function_exists( 'wp_get_ability' ) ) {
				return [ 'skip' => '沒有 Abilities API' ];
			}
			return wp_get_ability( 'ys-mcp/elementor-dynamic-tags-list' ) instanceof \WP_Ability ? true : '沒有註冊（elementor 工具包沒啟用？）';
		}
	);

	// ═══════════════ 2. 開放政策（單元） ═══════════════
	$e_try(
		'[2] 拒絕清單與原因：短碼、網址參數、登入者與作者個資、JetEngine 函式與巨集、使用者欄位；文章、ACF、JetEngine 文章欄位開放；名稱規則擋沒列到的危險名稱；群組只開放清單裡的',
		static function () use ( $e_json ) {
			$got = [
				'shortcode'      => YSElementorDynamic::denied_reason( 'shortcode', 'site' ),
				'request-arg'    => YSElementorDynamic::denied_reason( 'request-arg', 'site' ),
				'user-info'      => YSElementorDynamic::denied_reason( 'user-info', 'site' ),
				'author-info'    => YSElementorDynamic::denied_reason( 'author-info', 'author' ),
				'jet-macros'     => YSElementorDynamic::denied_reason( 'jet-macros', 'jet_engine' ),
				'jet-dyn-fn'     => YSElementorDynamic::denied_reason( 'jet-dynamic-function', 'jet_engine' ),
				'jet-user'       => YSElementorDynamic::denied_reason( 'jet-user-custom-field', 'jet_engine' ),
				'name-php'       => YSElementorDynamic::denied_reason( 'ysmcp03-run-php', 'post' ),
				'name-session'   => YSElementorDynamic::denied_reason( 'ysmcp03-session-value', 'site' ),
				'name-menu'      => YSElementorDynamic::denied_reason( 'ysmcp03-nav-menu', 'site' ),
				'group-comments' => YSElementorDynamic::denied_reason( 'comments-number', 'comments' ),
				'group-other'    => YSElementorDynamic::denied_reason( 'ysmcp03-plain', 'ysmcp03_group' ),
			];
			$open = [
				'post-title'            => YSElementorDynamic::denied_reason( 'post-title', 'post' ),
				'acf-text'              => YSElementorDynamic::denied_reason( 'acf-text', 'acf' ),
				'jet-post-custom-field' => YSElementorDynamic::denied_reason( 'jet-post-custom-field', 'jet_engine' ),
				'site-title'            => YSElementorDynamic::denied_reason( 'site-title', 'site' ),
				'woocommerce'           => YSElementorDynamic::denied_reason( 'woocommerce-product-price-tag', 'woocommerce' ),
			];
			$ok = [] === array_filter( $got, static fn( string $why ): bool => '' === $why ) && [] === array_filter( $open, static fn( string $why ): bool => '' !== $why )
				&& false !== strpos( $got['shortcode'], '短碼' ) && false !== strpos( $got['group-comments'], 'comments' ) && false !== strpos( $got['name-php'], 'php' );
			return $ok ? true : $e_json( [ $got, $open ] );
		}
	);
	$e_try(
		'[2] filter ys_mcp_elementor_dynamic_denied_tags 只能加不能減：加 post-title 就擋、原因照給；回空陣列也拿不掉內建的 shortcode',
		static function () use ( $e_json ) {
			$add = static fn() => [ 'post-title' => 'ysmcp03 測試擋' ];
			$del = static fn() => [];
			add_filter( 'ys_mcp_elementor_dynamic_denied_tags', $add );
			$a = YSElementorDynamic::denied_reason( 'post-title', 'post' );
			remove_filter( 'ys_mcp_elementor_dynamic_denied_tags', $add );
			add_filter( 'ys_mcp_elementor_dynamic_denied_tags', $del );
			$b = YSElementorDynamic::denied_reason( 'shortcode', 'site' );
			remove_filter( 'ys_mcp_elementor_dynamic_denied_tags', $del );
			$c = YSElementorDynamic::denied_reason( 'post-title', 'post' );
			return 'ysmcp03 測試擋' === $a && '' !== $b && '' === $c ? true : $e_json( [ $a, $b, $c ] );
		}
	);
	$e_try(
		'[2] 組字串：設定裡的引號、右中括號、空白、中文、+、% 都編碼；Elementor 自己的解析器（tag_text_to_tag_data）與前台的標籤比對規則都讀得回一樣的值',
		static function () use ( $e_json ) {
			$settings = [
				'before'   => 'ysmcp03 "引號"] 與 + 號 %20 ',
				'after'    => '中文',
				'fallback' => '',
			];
			$text  = YSElementorDynamic::to_text( 'abc1234', 'post-title', $settings );
			$back  = YSElementorDynamic::parse( $text );
			$inner = substr( $text, 0, -1 );
			preg_match_all( '/\[elementor-tag.+?(?=\])\]/', $text, $m ); // Elementor 前台 parse_tags_text 的比對規則。
			$ok = is_array( $back ) && 'post-title' === $back['name'] && 'abc1234' === $back['id'] && $settings === $back['settings']
				&& false === strpos( $inner, ']' ) && 1 === substr_count( $text, '"]' ) && [ $text ] === ( $m[0] ?? [] )
				&& YSElementorDynamic::same_settings( [], [] ) && null === YSElementorDynamic::parse( 'ysmcp03 不是標籤' );
			return $ok ? true : $e_json( [ $text, $back, $m ] );
		}
	);
	$e_try(
		'[2] 控制項的動態分類：heading 的 title 收 text、header_size 不支援；button 的 link 收 url；image 的 image 收 image；repeater 一律不支援',
		static function () use ( $e_json ) {
			$h   = YSElementorRules::controls( YSElementorRules::widget_type( 'heading' ) );
			$b   = YSElementorRules::controls( YSElementorRules::widget_type( 'button' ) );
			$i   = YSElementorRules::controls( YSElementorRules::widget_type( 'image' ) );
			$got = [
				'title'       => YSElementorDynamic::control_categories( $h['title'] ?? [] ),
				'header_size' => YSElementorDynamic::control_categories( $h['header_size'] ?? [] ),
				'link'        => YSElementorDynamic::control_categories( $b['link'] ?? [] ),
				'image'       => YSElementorDynamic::control_categories( $i['image'] ?? [] ),
				'repeater'    => YSElementorDynamic::control_categories( [ 'type' => 'repeater', 'dynamic' => [ 'active' => true, 'categories' => [ 'text' ] ] ] ),
			];
			$ok = in_array( 'text', $got['title'], true ) && [] === $got['header_size'] && in_array( 'url', $got['link'], true ) && in_array( 'image', $got['image'], true ) && [] === $got['repeater'];
			return $ok ? true : $e_json( $got );
		}
	);
	$e_try(
		'[2] 原子元件、超過 20 個綁定、格式不對（多了 tag／settings 以外的鍵、settings 不是物件、tag 不是字串）→ dynamic_not_supported／dynamic_invalid',
		static function () use ( $e_json ) {
			$heading  = [ 'id' => 'x1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [], 'elements' => [] ];
			$controls = YSElementorWriteTools::content_keys( YSElementorRules::widget_type( 'heading' ) );
			$many     = [];
			for ( $i = 0; $i < 21; $i++ ) {
				$many[ 'c' . $i ] = [ 'tag' => 'post-title' ];
			}
			$got = [
				'many'  => YSElementorDynamic::apply( $heading, $many, $controls ),
				'extra' => YSElementorDynamic::apply( $heading, [ 'title' => [ 'tag' => 'post-title', 'ysmcp03' => 1 ] ], $controls ),
				'nset'  => YSElementorDynamic::apply( $heading, [ 'title' => [ 'tag' => 'post-title', 'settings' => 'x' ] ], $controls ),
				'ntag'  => YSElementorDynamic::apply( $heading, [ 'title' => [ 'tag' => 5 ] ], $controls ),
				'empty' => YSElementorDynamic::apply( $heading, [], $controls ),
			];
			$codes = array_map( static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok', $got );
			$want  = [
				'many'  => 'dynamic_invalid',
				'extra' => 'dynamic_invalid',
				'nset'  => 'dynamic_setting_invalid',
				'ntag'  => 'dynamic_invalid',
				'empty' => 'dynamic_invalid',
			];
			if ( ! YSElementorDynamic::tag( 'post-title' ) ) {
				unset( $want['extra'], $want['nset'], $codes['extra'], $codes['nset'] );
			}
			$atomic = null;
			foreach ( [ 'e-heading', 'e-paragraph', 'e-button' ] as $w ) {
				$type = YSElementorRules::widget_type( $w );
				if ( $type && YSElementorRules::is_atomic( $type ) ) {
					$atomic = YSElementorDynamic::apply( [ 'id' => 'x2', 'elType' => 'widget', 'widgetType' => $w, 'settings' => [], 'elements' => [] ], [ 'title' => [ 'tag' => 'post-title' ] ], YSElementorWriteTools::content_keys( $type ) );
					break;
				}
			}
			$ok = $want === $codes && ( null === $atomic || ( is_wp_error( $atomic ) && 'dynamic_not_supported' === $atomic->get_error_code() ) );
			return $ok ? true : $e_json( [ $codes, $atomic ] );
		}
	);

	// ═══════════════ 3. 列標籤 ═══════════════
	$e_try(
		'[3] dynamic-tags-list：items 都是開放的（沒有拒絕清單裡的）、denied 列出站上被擋的標籤與原因（有 shortcode 就在裡面）、groups 標開放與否、附用法',
		static function () use ( $e_call, $e_json ) {
			$r      = $e_call( 'dynamic-tags-list', [ 'per_page' => 100 ] );
			$d      = $r['data'];
			$names  = array_column( (array) ( $d['items'] ?? [] ), 'name' );
			$denied = array_column( (array) ( $d['denied'] ?? [] ), 'reason', 'name' );
			$bad    = array_values( array_intersect( $names, array_keys( YSElementorDynamic::DENIED_TAGS ) ) );
			$closed = array_values( array_filter( (array) ( $d['items'] ?? [] ), static fn( $i ): bool => true !== ( $i['allowed'] ?? null ) ) );
			$ok     = ! $r['error'] && [] !== $names && [] === $bad && [] === $closed && [] !== (array) ( $d['groups'] ?? [] )
				&& ( ! YSElementorDynamic::tag( 'shortcode' ) || ( isset( $denied['shortcode'] ) && '' !== $denied['shortcode'] ) )
				&& false !== strpos( (string) ( $d['usage'] ?? '' ), 'element-set-content' );
			return $ok ? true : $e_json( [ $r['code'], $r['text'] ] );
		}
	);
	$e_try(
		'[3] dynamic-tags-list 篩選：group=acf 只回 ACF 群組；search 比對名稱；include_denied 把拒絕的放進 items（allowed=false 附原因）',
		static function () use ( $e_call, $e_json ) {
			$a  = $e_call( 'dynamic-tags-list', [ 'group' => 'acf' ] );
			$s  = $e_call( 'dynamic-tags-list', [ 'search' => 'title' ] );
			$i  = $e_call( 'dynamic-tags-list', [ 'include_denied' => true, 'per_page' => 100 ] );
			$ag = array_unique( array_column( (array) ( $a['data']['items'] ?? [] ), 'group' ) );
			$sn = array_values( array_filter( (array) ( $s['data']['items'] ?? [] ), static fn( $x ): bool => false === stripos( (string) ( $x['name'] ?? '' ) . ' ' . (string) ( $x['title'] ?? '' ), 'title' ) ) );
			$in = [];
			foreach ( (array) ( $i['data']['items'] ?? [] ) as $item ) {
				$in[ $item['name'] ] = $item;
			}
			$sh = YSElementorDynamic::tag( 'shortcode' ) ? ( $in['shortcode'] ?? [] ) : [ 'allowed' => false, 'reason' => 'x' ];
			$ok = ! $a['error'] && ( [] === $ag || [ 'acf' ] === array_values( $ag ) )
				&& ! $s['error'] && [] !== (array) ( $s['data']['items'] ?? [] ) && [] === $sn
				&& ! $i['error'] && false === ( $sh['allowed'] ?? null ) && '' !== (string) ( $sh['reason'] ?? '' );
			return $ok ? true : $e_json( [ $ag, $sn, $sh, $a['code'], $s['code'], $i['code'] ] );
		}
	);
	$e_try(
		'[3] 標籤明細 acf-text：key 是欄位設定（必填），choices 有 field_key:欄位名稱的文字欄位、沒有圖片欄位；acf-image 相反',
		static function () use ( $e_call, $e_json, $e_has_acf, $e_acf_text, $e_acf_img ) {
			if ( ! $e_has_acf || ! YSElementorDynamic::tag( 'acf-text' ) || ! YSElementorDynamic::tag( 'acf-image' ) ) {
				return [ 'skip' => '沒有 ACF 或 Elementor Pro 的 ACF 標籤' ];
			}
			$t    = $e_call( 'dynamic-tags-list', [ 'tag' => 'acf-text' ] );
			$m    = $e_call( 'dynamic-tags-list', [ 'tag' => 'acf-image' ] );
			$key  = static function ( array $d ): array {
				foreach ( (array) ( $d['settings'] ?? [] ) as $s ) {
					if ( 'key' === ( $s['name'] ?? '' ) ) {
						return $s;
					}
				}
				return [];
			};
			$tk   = $key( $t['data'] );
			$mk   = $key( $m['data'] );
			$tv   = array_column( (array) ( $tk['choices'] ?? [] ), 'value' );
			$mv   = array_column( (array) ( $mk['choices'] ?? [] ), 'value' );
			$ok   = ! $t['error'] && 'acf' === ( $tk['field'] ?? '' ) && true === ( $tk['required'] ?? null ) && in_array( $e_acf_text, $tv, true ) && ! in_array( $e_acf_img, $tv, true )
				&& ! $m['error'] && in_array( $e_acf_img, $mv, true ) && ! in_array( $e_acf_text, $mv, true ) && true === ( $t['data']['allowed'] ?? null );
			return $ok ? true : $e_json( [ $tk, $mk ] );
		}
	);
	$e_try(
		'[3] 標籤明細 jet-post-custom-field：meta_field 的 choices 有 JetEngine 文章欄位、沒有使用者欄位（first_name）；jet-post-custom-image 的 img_field 只列媒體欄位與精選圖片',
		static function () use ( $e_call, $e_json, $e_has_jet ) {
			if ( ! $e_has_jet || ! YSElementorDynamic::tag( 'jet-post-custom-field' ) ) {
				return [ 'skip' => '沒有 JetEngine 的文章欄位標籤' ];
			}
			$f   = $e_call( 'dynamic-tags-list', [ 'tag' => 'jet-post-custom-field' ] );
			$i   = $e_call( 'dynamic-tags-list', [ 'tag' => 'jet-post-custom-image' ] );
			$get = static function ( array $d, string $name ): array {
				foreach ( (array) ( $d['settings'] ?? [] ) as $s ) {
					if ( $name === ( $s['name'] ?? '' ) ) {
						return array_column( (array) ( $s['choices'] ?? [] ), 'value' );
					}
				}
				return [ 'ysmcp03-not-found' ];
			};
			$fv  = $get( $f['data'], 'meta_field' );
			$iv  = $i['error'] ? [] : $get( $i['data'], 'img_field' );
			$ok  = ! $f['error'] && in_array( 'ysmcp03_140e_jet', $fv, true ) && ! in_array( 'first_name', $fv, true ) && ! in_array( 'description', $fv, true )
				&& ( $i['error'] || ( in_array( 'ysmcp03_140e_jimg', $iv, true ) && ! in_array( 'ysmcp03_140e_jet', $iv, true ) ) );
			return $ok ? true : $e_json( [ $fv, $iv, $f['code'] ] );
		}
	);
	$e_try(
		'[3] 標籤明細：post-custom-field 的 custom_key、jet-object-property 的 custom_object_prop 標 denied；jet-object-property 的 object_prop 只列文章與分類欄位；shortcode 明細 allowed=false；不存在的標籤 dynamic_tag_unknown',
		static function () use ( $e_call, $e_json ) {
			$find = static function ( array $d, string $name ): array {
				foreach ( (array) ( $d['settings'] ?? [] ) as $s ) {
					if ( $name === ( $s['name'] ?? '' ) ) {
						return $s;
					}
				}
				return [];
			};
			$out = [];
			$ok  = true;
			if ( YSElementorDynamic::tag( 'post-custom-field' ) ) {
				$p          = $e_call( 'dynamic-tags-list', [ 'tag' => 'post-custom-field' ] );
				$out['pcf'] = $find( $p['data'], 'custom_key' );
				$ok         = $ok && '' !== (string) ( $out['pcf']['denied'] ?? '' );
			}
			if ( YSElementorDynamic::tag( 'jet-object-property' ) ) {
				$j          = $e_call( 'dynamic-tags-list', [ 'tag' => 'jet-object-property' ] );
				$out['jop'] = [ $find( $j['data'], 'custom_object_prop' ), array_keys( (array) ( $find( $j['data'], 'object_prop' )['options'] ?? [] ) ) ];
				// 1.4.0 定案：跟 JetEngine 資料元件同一套（YSElementorDataSources::object_prop_ok）：文章與分類欄位，加上選單裡的 WooCommerce 商品讀值方法。
				$ok         = $ok && '' !== (string) ( $out['jop'][0]['denied'] ?? '' ) && [] === array_filter( $out['jop'][1], static fn( $p ): bool => ! YSElementorDataSources::object_prop_ok( (string) $p, true ) )
					&& [] === array_diff( $out['jop'][1], array_merge( YSElementorDataSources::OBJECT_PROPS, array_filter( $out['jop'][1], static fn( $p ): bool => 1 === preg_match( '/^(get_[a-z0-9_]+|wc_get_product_(category|tag)_list|wc_attr::[a-z0-9_\-]+)$/', (string) $p ) ) ) );
			}
			if ( YSElementorDynamic::tag( 'shortcode' ) ) {
				$s         = $e_call( 'dynamic-tags-list', [ 'tag' => 'shortcode' ] );
				$out['sc'] = [ $s['data']['allowed'] ?? null, $s['data']['reason'] ?? '' ];
				$ok        = $ok && false === $out['sc'][0] && '' !== $out['sc'][1];
			}
			$u          = $e_call( 'dynamic-tags-list', [ 'tag' => 'ysmcp03-nope' ] );
			$out['unk'] = $u['code'];
			$ok         = $ok && $u['error'] && 'dynamic_tag_unknown' === $u['code'];
			return $ok ? true : $e_json( $out );
		}
	);

	// ═══════════════ 4. set-content 綁定、讀回、渲染 ═══════════════
	$e_pro = $e_has( [ 'post-title', 'post-url', 'post-custom-field' ] );
	$e_try(
		'[4] set-content 綁 ACF 文字（acf-text）到標題：成功、回傳 dynamic 摘要；存進去的 __dynamic__ 是一個 acf-text 標籤、key 照送的',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_has_acf, $e_acf_text ) {
			if ( ! $e_has_acf || ! YSElementorDynamic::tag( 'acf-text' ) ) {
				return [ 'skip' => '沒有 ACF 或 Elementor Pro 的 ACF 標籤' ];
			}
			$r    = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h1', 'dynamic' => [ 'title' => [ 'tag' => 'acf-text', 'settings' => [ 'key' => $e_acf_text ] ] ] ] + $e_lock( $e_page ) );
			$dyn  = $e_dyn( $e_page, 'e140h1' );
			$back = YSElementorDynamic::parse( $dyn['title'] ?? null );
			$ok   = ! $r['error'] && 'acf-text' === ( $r['data']['dynamic']['title']['tag'] ?? '' ) && is_array( $back ) && 'acf-text' === $back['name'] && [ 'key' => $e_acf_text ] === $back['settings']
				&& [ 'title' ] === array_keys( $dyn );
			return $ok ? true : $e_json( [ $r['code'], $r['text'], $dyn ] );
		}
	);
	$e_try(
		'[4] set-content 綁 JetEngine 文章欄位（jet-post-custom-field）到標題：存進去讀得回',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_has_jet ) {
			if ( ! $e_has_jet || ! YSElementorDynamic::tag( 'jet-post-custom-field' ) ) {
				return [ 'skip' => '沒有 JetEngine 的文章欄位標籤' ];
			}
			$r    = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h2', 'dynamic' => [ 'title' => [ 'tag' => 'jet-post-custom-field', 'settings' => [ 'meta_field' => 'ysmcp03_140e_jet' ] ] ] ] + $e_lock( $e_page ) );
			$back = YSElementorDynamic::parse( $e_dyn( $e_page, 'e140h2' )['title'] ?? null );
			$ok   = ! $r['error'] && is_array( $back ) && 'jet-post-custom-field' === $back['name'] && [ 'meta_field' => 'ysmcp03_140e_jet' ] === $back['settings'];
			return $ok ? true : $e_json( [ $r['code'], $r['text'], $back ] );
		}
	);
	$e_try(
		'[4] set-content 綁文章標題（post-title，before 前綴）、按鈕連結（post-url）與按鈕文字（post-custom-field 的 key）一次兩個；圖片綁 acf-image（fallback 給媒體庫附件，伺服器補網址）',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_pro, $e_att, $e_has_acf, $e_acf_img ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$a  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'before' => 'ysmcp03前:' ] ] ] ] + $e_lock( $e_page ) );
			$b  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140b1', 'dynamic' => [ 'link' => [ 'tag' => 'post-url' ], 'text' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => 'ysmcp03_140e_plain' ] ] ] ] + $e_lock( $e_page ) );
			$c  = $e_has_acf && YSElementorDynamic::tag( 'acf-image' ) ? $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140i1', 'dynamic' => [ 'image' => [ 'tag' => 'acf-image', 'settings' => [ 'key' => $e_acf_img, 'fallback' => [ 'id' => $e_att ] ] ] ] ] + $e_lock( $e_page ) ) : null;
			$h3 = YSElementorDynamic::parse( $e_dyn( $e_page, 'e140h3' )['title'] ?? null );
			$bd = $e_dyn( $e_page, 'e140b1' );
			$bl = YSElementorDynamic::parse( $bd['link'] ?? null );
			$bt = YSElementorDynamic::parse( $bd['text'] ?? null );
			$im = null === $c ? null : YSElementorDynamic::parse( $e_dyn( $e_page, 'e140i1' )['image'] ?? null );
			$ok = ! $a['error'] && ! $b['error'] && 'post-title' === ( $h3['name'] ?? '' ) && 'ysmcp03前:' === ( $h3['settings']['before'] ?? '' )
				&& 'post-url' === ( $bl['name'] ?? '' ) && 'post-custom-field' === ( $bt['name'] ?? '' ) && 'ysmcp03_140e_plain' === ( $bt['settings']['key'] ?? '' )
				&& 2 === count( (array) ( $b['data']['dynamic'] ?? [] ) )
				&& ( null === $c || ( ! $c['error'] && 'acf-image' === ( $im['name'] ?? '' ) && $e_att === ( $im['settings']['fallback']['id'] ?? 0 ) && (string) wp_get_attachment_url( $e_att ) === ( $im['settings']['fallback']['url'] ?? '' ) ) );
			return $ok ? true : $e_json( [ $a['code'], $a['text'], $b['code'], $b['text'], $c, $h3, $bl, $bt, $im ] );
		}
	);
	$e_try(
		'[4] 前台渲染（Elementor get_builder_content）：標題顯示 ACF 值、JetEngine 值、「前綴＋頁面標題」，按鈕顯示一般 meta、連到這頁網址；靜態文字被標籤取代；原本就有的標籤照常顯示頁面標題',
		static function () use ( $e_render, $e_page, $e_pro, $e_has_acf, $e_has_jet, $e_json ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$html  = $e_render( $e_page );
			$title = get_the_title( $e_page );
			$want  = [
				'pre'   => 'ysmcp03前:' . $title,
				'plain' => 'ysmcp03 一般 meta',
				'url'   => esc_url( (string) get_permalink( $e_page ) ),
			];
			if ( $e_has_acf && YSElementorDynamic::tag( 'acf-text' ) ) {
				$want['acf'] = 'ysmcp03 ACF 值';
			}
			if ( $e_has_jet && YSElementorDynamic::tag( 'jet-post-custom-field' ) ) {
				$want['jet'] = 'ysmcp03 Jet 值';
			}
			$miss = array_keys( array_filter( $want, static fn( string $w ): bool => false === strpos( $html, $w ) ) );
			$gone = array_values( array_filter( [ 'ysmcp03 靜態一', 'ysmcp03 靜態二', 'ysmcp03 靜態三', 'ysmcp03 按鈕', 'ysmcp03 既有' ], static fn( string $w ): bool => false !== strpos( $html, $w ) ) );
			if ( ! ( $e_has_acf && YSElementorDynamic::tag( 'acf-text' ) ) ) {
				$gone = array_values( array_diff( $gone, [ 'ysmcp03 靜態一' ] ) );
			}
			if ( ! ( $e_has_jet && YSElementorDynamic::tag( 'jet-post-custom-field' ) ) ) {
				$gone = array_values( array_diff( $gone, [ 'ysmcp03 靜態二' ] ) );
			}
			$ok = '' !== $html && [] === $miss && [] === $gone && substr_count( $html, $title ) >= 2;
			return $ok ? true : $e_json( [ $miss, $gone, mb_substr( wp_strip_all_tags( $html ), 0, 600 ) ] );
		}
	);

	// ═══════════════ 5. 重送、element-get、widget-schema ═══════════════
	$e_try(
		'[5] 同樣的綁定重送：成功、__dynamic__ 字串完全一樣（標籤 ID 沿用）',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_dyn( $e_page, 'e140h3' )['title'] ?? '';
			$r      = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'before' => 'ysmcp03前:' ] ] ] ] + $e_lock( $e_page ) );
			$after  = $e_dyn( $e_page, 'e140h3' )['title'] ?? '';
			return ! $r['error'] && '' !== $before && $before === $after ? true : $e_json( [ $r['code'], $r['text'], $before, $after ] );
		}
	);
	$e_try(
		'[5] element-get 回 dynamic：{ title: { tag, settings } }，settings.__dynamic__ 原始字串也在；沒綁的元素 dynamic 是空物件',
		static function () use ( $e_call, $e_json, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$a  = $e_call( 'element-get', [ 'post_id' => $e_page, 'element_id' => 'e140h3' ] );
			$b  = $e_call( 'element-get', [ 'post_id' => $e_page, 'element_id' => 'e140t1' ] );
			$ok = ! $a['error'] && 'post-title' === ( $a['data']['dynamic']['title']['tag'] ?? '' ) && 'ysmcp03前:' === ( $a['data']['dynamic']['title']['settings']['before'] ?? '' )
				&& is_string( $a['data']['settings']['__dynamic__']['title'] ?? null )
				&& ! $b['error'] && false !== strpos( $b['text'], '"dynamic":{}' );
			return $ok ? true : $e_json( [ $a['data']['dynamic'] ?? null, $a['code'], $b['code'], mb_substr( $b['text'], 0, 300 ) ] );
		}
	);
	$e_try(
		'[5] widget-schema：heading 的 title 標 dynamic（含 text），header_size 沒有；樣式分頁的控制項不標 dynamic',
		static function () use ( $e_call, $e_json ) {
			$c   = $e_call( 'widget-schema', [ 'widget' => 'heading' ] );
			$s   = $e_call( 'widget-schema', [ 'widget' => 'heading', 'tab' => 'style' ] );
			$by  = array_column( (array) ( $c['data']['controls'] ?? [] ), null, 'name' );
			$sty = array_filter( (array) ( $s['data']['controls'] ?? [] ), static fn( $x ): bool => isset( $x['dynamic'] ) );
			$ok  = ! $c['error'] && in_array( 'text', (array) ( $by['title']['dynamic'] ?? [] ), true ) && ! isset( $by['header_size']['dynamic'] ) && ! $s['error'] && [] === $sty;
			return $ok ? true : $e_json( [ $by['title'] ?? null, $by['header_size'] ?? null, array_column( $sty, 'name' ) ] );
		}
	);

	// ═══════════════ 6. 拒絕 ═══════════════
	$e_hash6  = md5( $e_raw( $e_page ) );
	$e_cases  = [
		[ '直接寫 settings.__dynamic__', 'e140t1', [ 'settings' => [ '__dynamic__' => [ 'editor' => '[elementor-tag id="x" name="post-title" settings="%7B%7D"]' ] ] ], [ 'unknown_control' ], [] ],
		[ '不存在的標籤', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'ysmcp03-nope' ] ] ], [ 'dynamic_tag_unknown' ], [] ],
		[ '短碼標籤 shortcode', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'shortcode', 'settings' => [ 'shortcode' => '[ysmcp03]' ] ] ] ], [ 'dynamic_tag_denied' ], [ 'shortcode' ] ],
		[ '網址參數 request-arg', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'request-arg' ] ] ], [ 'dynamic_tag_denied' ], [ 'request-arg' ] ],
		[ '登入者資料 user-info', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'user-info' ] ] ], [ 'dynamic_tag_denied' ], [ 'user-info' ] ],
		[ '作者群組 author-name', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'author-name' ] ] ], [ 'dynamic_group_denied' ], [ 'author-name' ] ],
		[ 'JetEngine 巨集 jet-macros', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-macros' ] ] ], [ 'dynamic_tag_denied' ], [ 'jet-macros' ] ],
		[ '不支援動態的控制項 header_size', 'e140h1', [ 'dynamic' => [ 'header_size' => [ 'tag' => 'post-title' ] ] ], [ 'dynamic_not_supported' ], [ 'post-title' ] ],
		[ '不存在的控制項', 'e140h1', [ 'dynamic' => [ 'ysmcp03_nope' => [ 'tag' => 'post-title' ] ] ], [ 'dynamic_not_supported' ], [ 'post-title' ] ],
		[ '分類不合：文字標籤套連結', 'e140b1', [ 'dynamic' => [ 'link' => [ 'tag' => 'post-title' ] ] ], [ 'dynamic_category_mismatch' ], [ 'post-title' ] ],
		[ '分類不合：網址標籤套標題', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-url' ] ] ], [ 'dynamic_category_mismatch' ], [ 'post-url' ] ],
		[ '標籤沒有的設定', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'ysmcp03' => 'x' ] ] ] ], [ 'dynamic_setting_unknown' ], [ 'post-title' ] ],
		[ '不開放的設定 custom_key', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'custom_key' => 'ysmcp03_140e_plain' ] ] ] ], [ 'dynamic_setting_denied' ], [ 'post-custom-field' ] ],
		[ '不開放的設定 custom_object_prop', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-object-property', 'settings' => [ 'custom_object_prop' => 'user_pass' ] ] ] ], [ 'dynamic_setting_denied' ], [ 'jet-object-property' ] ],
		[ '只開放部分選項：object_prop=user_email', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-object-property', 'settings' => [ 'object_prop' => 'user_email' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'jet-object-property' ] ],
		[ '只開放部分選項：object_context=current_user', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-object-property', 'settings' => [ 'object_context' => 'current_user' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'jet-object-property' ] ],
		[ '選單不在選項裡', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-date', 'settings' => [ 'type' => 'ysmcp03' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'post-date' ] ],
		[ '不支援的設定型別（搜尋選單）', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'woocommerce-product-title-tag', 'settings' => [ 'product_id' => 1 ] ] ] ], [ 'dynamic_setting_unsupported' ], [ 'woocommerce-product-title-tag' ] ],
		[ 'ACF 欄位不存在', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'acf-text', 'settings' => [ 'key' => 'field_ysmcp03_nope:x' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'acf-text' ] ],
		[ 'ACF key 格式不對', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'acf-text', 'settings' => [ 'key' => 'ysmcp03_140e_text' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'acf-text' ] ],
		[ 'ACF 欄位名稱對不上', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'acf-text', 'settings' => [ 'key' => 'field_ysmcp03_140e_text:wrong' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'acf-text' ] ],
		[ 'ACF 欄位類型不合（圖片標籤選文字欄位）', 'e140i1', [ 'dynamic' => [ 'image' => [ 'tag' => 'acf-image', 'settings' => [ 'key' => $e_acf_text ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'acf-image' ] ],
		[ 'ACF 沒給欄位', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'acf-text' ] ] ], [ 'dynamic_field_required' ], [ 'acf-text' ] ],
		[ 'JetEngine 欄位不存在', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-post-custom-field', 'settings' => [ 'meta_field' => 'ysmcp03_nope' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'jet-post-custom-field' ] ],
		[ 'JetEngine 使用者欄位 first_name', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-post-custom-field', 'settings' => [ 'meta_field' => 'first_name' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'jet-post-custom-field' ] ],
		[ 'JetEngine 欄位類型不合（圖片標籤選文字欄位）', 'e140i1', [ 'dynamic' => [ 'image' => [ 'tag' => 'jet-post-custom-image', 'settings' => [ 'img_field' => 'ysmcp03_140e_jet' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'jet-post-custom-image' ] ],
		[ 'JetEngine 圖片情境 current_user', 'e140i1', [ 'dynamic' => [ 'image' => [ 'tag' => 'jet-post-custom-image', 'settings' => [ 'img_field' => 'ysmcp03_140e_jimg', 'object_context' => 'current_user' ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'jet-post-custom-image' ] ],
		[ 'JetEngine 沒給欄位', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'jet-post-custom-field' ] ] ], [ 'dynamic_field_required' ], [ 'jet-post-custom-field' ] ],
		[ 'meta 鍵：私有鍵（底線開頭）', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => '_ysmcp03_140e_text' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'post-custom-field' ] ],
		[ 'meta 鍵：個資（email）', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => 'ysmcp03_140e_email' ] ] ] ], [ 'dynamic_field_denied' ], [ 'post-custom-field' ] ],
		[ 'meta 鍵：秘密（api_key）', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => 'ysmcp03_140e_api_key' ] ] ] ], [ 'dynamic_field_denied' ], [ 'post-custom-field' ] ],
		[ 'meta 鍵：站上沒有', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field', 'settings' => [ 'key' => 'ysmcp03_140e_missing' ] ] ] ], [ 'dynamic_field_not_found' ], [ 'post-custom-field' ] ],
		[ 'meta 鍵：沒給', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-custom-field' ] ] ], [ 'dynamic_field_required' ], [ 'post-custom-field' ] ],
		[ 'HTML 規則：<script>', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'before' => '<script>alert(1)</script>' ] ] ] ], [ 'unsafe_html', 'ys_mcp_unsafe_html' ], [ 'post-title' ] ],
		[ 'HTML 規則：javascript: 網址', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'fallback' => 'javascript:alert(1)' ] ] ] ], [ 'unsafe_html', 'ys_mcp_unsafe_html' ], [ 'post-title' ] ],
		[ '文字太長', 'e140t1', [ 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'before' => str_repeat( 'a', 1001 ) ] ] ] ], [ 'dynamic_setting_invalid' ], [ 'post-title' ] ],
		[ '同一個控制項同時在 settings 與 dynamic', 'e140t1', [ 'settings' => [ 'editor' => '<p>x</p>' ], 'dynamic' => [ 'editor' => [ 'tag' => 'post-title' ] ] ], [ 'dynamic_conflict' ], [ 'post-title' ] ],
		[ '移除沒綁的控制項', 'e140t1', [ 'dynamic' => [ 'editor' => null ] ], [ 'dynamic_not_set' ], [] ],
		[ 'fallback 媒體不是附件', 'e140i1', [ 'dynamic' => [ 'image' => [ 'tag' => 'acf-image', 'settings' => [ 'key' => $e_acf_img, 'fallback' => [ 'id' => 999999999 ] ] ] ] ], [ 'bad_media' ], [ 'acf-image' ] ],
		[ 'settings 跟 dynamic 都沒給', 'e140t1', [], [ 'ys_mcp_nothing_to_update', 'invalid_input', 'ys_mcp_invalid_input', 'ability_invalid_input' ], [] ],
	];
	foreach ( $e_cases as [ $e_label, $e_eid, $e_args, $e_codes, $e_need ] ) {
		$e_try(
			'[6] 拒絕：' . $e_label . ' → ' . implode( '／', $e_codes ),
			static function () use ( $e_call, $e_json, $e_lock, $e_page, $e_eid, $e_args, $e_codes, $e_need, $e_has, $e_has_acf, $e_has_jet ) {
				if ( [] !== $e_need && ! $e_has( $e_need ) ) {
					return [ 'skip' => '站上沒有標籤 ' . implode( '、', $e_need ) ];
				}
				if ( ( in_array( 'acf-text', $e_need, true ) || in_array( 'acf-image', $e_need, true ) ) && ! $e_has_acf ) {
					return [ 'skip' => '沒有 ACF' ];
				}
				if ( [] !== preg_grep( '/^jet-/', $e_need ) && ! $e_has_jet ) {
					return [ 'skip' => '沒有 JetEngine' ];
				}
				$before = md5( (string) get_post_meta( $e_page, '_elementor_data', true ) );
				$r      = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => $e_eid ] + $e_args + $e_lock( $e_page ) );
				wp_cache_delete( $e_page, 'post_meta' );
				$after = md5( (string) get_post_meta( $e_page, '_elementor_data', true ) );
				$ok    = $r['error'] && in_array( $r['code'], $e_codes, true ) && $before === $after && '' !== $r['text'];
				return $ok ? true : $e_json( [ $r['code'], mb_substr( $r['text'], 0, 400 ), $before === $after ] );
			}
		);
	}
	$e_try(
		'[6] 拒絕：filter 加擋的標籤（post-title）→ dynamic_tag_denied，訊息帶站方給的原因',
		static function () use ( $e_call, $e_json, $e_lock, $e_page ) {
			if ( ! YSElementorDynamic::tag( 'post-title' ) ) {
				return [ 'skip' => '沒有 post-title' ];
			}
			$add = static fn() => [ 'post-title' => 'ysmcp03 站方擋' ];
			add_filter( 'ys_mcp_elementor_dynamic_denied_tags', $add );
			try {
				$r = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title' ] ] ] + $e_lock( $e_page ) );
			} finally {
				remove_filter( 'ys_mcp_elementor_dynamic_denied_tags', $add );
			}
			return $r['error'] && 'dynamic_tag_denied' === $r['code'] && false !== strpos( $r['text'], 'ysmcp03 站方擋' ) ? true : $e_json( [ $r['code'], $r['text'] ] );
		}
	);
	$e_try(
		'[6] 格式不對（binding 多了鍵）在 schema 就擋、超過 20 個綁定在 schema 就擋；核准前驗證（validate_set_content）也擋 dynamic_invalid',
		static function () use ( $e_call, $e_json, $e_lock, $e_page ) {
			$many = [];
			for ( $i = 0; $i < 21; $i++ ) {
				$many[ 'c' . $i ] = [ 'tag' => 'post-title' ];
			}
			$a  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'ysmcp03' => 1 ] ] ] + $e_lock( $e_page ) );
			$b  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => $many ] + $e_lock( $e_page ) );
			$c  = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post title' ] ] ] + $e_lock( $e_page ) );
			$v  = YSElementorWriteTools::validate_set_content( [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'ysmcp03' => 1 ] ] ] + $e_lock( $e_page ) );
			$ok = $a['error'] && $b['error'] && $c['error'] && is_wp_error( $v ) && 'dynamic_invalid' === $v->get_error_code();
			return $ok ? true : $e_json( [ $a['code'], $b['code'], $c['code'], $v ] );
		}
	);
	$e_try(
		'[6] 拒絕的請求都沒有寫入（頁面的 _elementor_data 跟拒絕測項開始前一樣）、沒有開核准單',
		static function () use ( $e_raw, $e_page, $e_hash6, $e_count_approvals, $e_agent ) {
			return md5( $e_raw( $e_page ) ) === $e_hash6 && 0 === $e_count_approvals( $e_agent ) ? true : 'hash 或核准單數不對';
		}
	);

	// ═══════════════ 7. 移除、固定值提醒、舊鎖 ═══════════════
	$e_try(
		'[7] 綁著標籤時改固定值：成功但提醒「綁著動態標籤」；__dynamic__ 不動',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_dyn( $e_page, 'e140h3' );
			$r      = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'settings' => [ 'title' => 'ysmcp03 靜態三改' ] ] + $e_lock( $e_page ) );
			$warn   = implode( ' ', (array) ( $r['data']['warnings'] ?? [] ) );
			$ok     = ! $r['error'] && false !== strpos( $warn, '綁著動態標籤' ) && $before === $e_dyn( $e_page, 'e140h3' );
			return $ok ? true : $e_json( [ $r['code'], $warn ] );
		}
	);
	$e_try(
		'[7] 移除（null）：h3 的 title 拿掉，元素沒有別的綁定時整個 __dynamic__ 鍵拿掉；回傳摘要是 null；前台改回顯示固定值',
		static function () use ( $e_call, $e_json, $e_lock, $e_node, $e_page, $e_pro, $e_render ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$r    = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => null ] ] + $e_lock( $e_page ) );
			$node = $e_node( $e_page, 'e140h3' );
			$html = $e_render( $e_page );
			$ok   = ! $r['error'] && array_key_exists( 'title', (array) ( $r['data']['dynamic'] ?? [] ) ) && null === $r['data']['dynamic']['title']
				&& ! array_key_exists( '__dynamic__', (array) ( $node['settings'] ?? [] ) ) && 'ysmcp03 靜態三改' === ( $node['settings']['title'] ?? '' )
				&& false !== strpos( $html, 'ysmcp03 靜態三改' ) && false === strpos( $html, 'ysmcp03前:' );
			return $ok ? true : $e_json( [ $r['code'], $r['text'], $node['settings'] ?? null ] );
		}
	);
	$e_try(
		'[7] 移除其中一個：按鈕拿掉 link，text 還在',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$r   = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140b1', 'dynamic' => [ 'link' => null ] ] + $e_lock( $e_page ) );
			$dyn = $e_dyn( $e_page, 'e140b1' );
			return ! $r['error'] && [ 'text' ] === array_keys( $dyn ) ? true : $e_json( [ $r['code'], $dyn ] );
		}
	);
	$e_try(
		'[7] 舊的鎖（上一版的 hash）→ content_changed，沒有寫入',
		static function () use ( $e_call, $e_json, $e_lock, $e_raw, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$old    = $e_lock( $e_page );
			$r1     = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => [ 'tag' => 'post-title' ] ] ] + $old );
			$before = $e_raw( $e_page );
			$r2     = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140h3', 'dynamic' => [ 'title' => null ] ] + $old );
			$ok     = ! $r1['error'] && $r2['error'] && 'content_changed' === $r2['code'] && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( [ $r1['code'], $r2['code'] ] );
		}
	);

	// ═══════════════ 8. 存檔被改掉 → 還原 ═══════════════
	// 模擬其他外掛在 Elementor 存檔時把 __dynamic__ 拿掉（只對這兩份測試文件）。
	$e_strip = static function ( $data, $document ) use ( &$e_page, &$e_list ) {
		$walk = static function ( array $els ) use ( &$walk ): array {
			foreach ( $els as $i => $el ) {
				if ( is_array( $el ) ) {
					unset( $el['settings']['__dynamic__'] );
					if ( isset( $el['elements'] ) && is_array( $el['elements'] ) ) {
						$el['elements'] = $walk( $el['elements'] );
					}
					$els[ $i ] = $el;
				}
			}
			return $els;
		};
		$id = is_object( $document ) && method_exists( $document, 'get_main_id' ) ? (int) $document->get_main_id() : 0;
		if ( in_array( $id, [ $e_page, $e_list ], true ) && isset( $data['elements'] ) && is_array( $data['elements'] ) ) {
			$data['elements'] = $walk( $data['elements'] );
		}
		return $data;
	};
	$e_try(
		'[8] set-content：存檔被改掉、讀回對不上 → verify_failed，_elementor_data 還原成改之前',
		static function () use ( $e_call, $e_json, $e_lock, $e_raw, $e_page, $e_strip, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_raw( $e_page );
			add_filter( 'elementor/document/save/data', $e_strip, 10, 2 );
			try {
				$r = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title' ] ] ] + $e_lock( $e_page ) );
			} finally {
				remove_filter( 'elementor/document/save/data', $e_strip, 10 );
			}
			$ok = $r['error'] && 'verify_failed' === $r['code'] && false !== strpos( $r['text'], '還原' ) && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( [ $r['code'], $r['text'] ] );
		}
	);
	$e_try(
		'[8] element-insert：同樣情況 → verify_failed，頁面還原、沒有多出元素',
		static function () use ( $e_call, $e_json, $e_lock, $e_raw, $e_page, $e_strip, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_raw( $e_page );
			add_filter( 'elementor/document/save/data', $e_strip, 10, 2 );
			try {
				$r = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 插入' ], 'dynamic' => [ 'title' => [ 'tag' => 'post-title' ] ] ] ] + $e_lock( $e_page ) );
			} finally {
				remove_filter( 'elementor/document/save/data', $e_strip, 10 );
			}
			$ok = $r['error'] && 'verify_failed' === $r['code'] && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( [ $r['code'], $r['text'] ] );
		}
	);

	// ═══════════════ 9. 核准流程 ═══════════════
	$e_try(
		'[9] 授權設「要核准」：set-content 帶 dynamic 開核准單、預覽列出「動態：editor」與標籤；核准後原樣重送就寫入',
		static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_page, $e_use, $e_all, $e_approve, $e_count_approvals, $e_agent, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$e_use( [ 'ys-mcp/elementor-element-set-content' => 'approval' ] + $e_all( 'auto' ) );
			try {
				$args = [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => [ 'after' => ' ysmcp03後' ] ] ] ] + $e_lock( $e_page );
				$a    = $e_call( 'element-set-content', $args );
				$id   = $a['approval_id'];
				$row  = $id > 0 ? YSApprovalRepository::find( $id ) : null;
				$prev = is_array( $row ) ? YSApprovalPreview::decode( (string) ( $row['human_preview'] ?? '' ) ) : null;
				$rows = wp_json_encode( $prev, JSON_UNESCAPED_UNICODE );
				$mid  = $e_dyn( $e_page, 'e140t1' );
				if ( $id > 0 ) {
					$e_approve( $id );
				}
				$b   = $e_call( 'element-set-content', $args + [ YSToolCatalog::APPROVAL_ARG => $id ] );
				$got = YSElementorDynamic::parse( $e_dyn( $e_page, 'e140t1' )['editor'] ?? null );
			} finally {
				$e_use( $e_all( 'auto' ) );
			}
			$ok = $a['error'] && 'approval_required' === $a['code'] && $id > 0 && [] === $mid
				&& false !== strpos( (string) $rows, '動態：editor' ) && false !== strpos( (string) $rows, 'post-title' )
				&& ! $b['error'] && 'post-title' === ( $got['name'] ?? '' ) && ' ysmcp03後' === ( $got['settings']['after'] ?? '' ) && 1 === $e_count_approvals( $e_agent );
			return $ok ? true : $e_json( [ $a['code'], $id, $rows, $b['code'], $b['text'], $got ] );
		}
	);
	$e_try(
		'[9] 核准前驗證：dynamic 有錯時不開核准單，直接回錯誤代碼',
		static function () use ( $e_call, $e_json, $e_lock, $e_page, $e_use, $e_all, $e_count_approvals, $e_agent ) {
			$e_use( [ 'ys-mcp/elementor-element-set-content' => 'approval' ] + $e_all( 'auto' ) );
			try {
				$before = $e_count_approvals( $e_agent );
				$r      = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140t1', 'dynamic' => [ 'editor' => [ 'tag' => 'ysmcp03-nope' ] ] ] + $e_lock( $e_page ) );
				$after  = $e_count_approvals( $e_agent );
			} finally {
				$e_use( $e_all( 'auto' ) );
			}
			return $r['error'] && 'dynamic_tag_unknown' === $r['code'] && $before === $after ? true : $e_json( [ $r['code'], $before, $after ] );
		}
	);

	// ═══════════════ 10. 權限 ═══════════════
	$e_try(
		'[10] 沒登入（使用者 0）不能列標籤；投稿者（ysmcp03-140e-contrib）可以列標籤，但不能用 set-content 改別人的頁',
		static function () use ( $e_json, $e_page, $e_admin, &$e_users ) {
			$uid = wp_insert_user(
				[
					'user_login' => 'ysmcp03-140e-contrib',
					'user_pass'  => wp_generate_password( 24 ),
					'user_email' => 'ysmcp03-140e-contrib@example.invalid',
					'role'       => 'contributor',
				]
			);
			if ( is_wp_error( $uid ) ) {
				return '建立投稿者失敗：' . $uid->get_error_message();
			}
			$e_users[] = (int) $uid;
			try {
				wp_set_current_user( 0 );
				$anon = YSElementorPermission::general();
				wp_set_current_user( (int) $uid );
				$gen  = YSElementorPermission::general();
				$edit = YSElementorPermission::edit( [ 'post_id' => $e_page ] );
			} finally {
				wp_set_current_user( $e_admin );
			}
			$ok = is_wp_error( $anon ) && true === $gen && is_wp_error( $edit );
			return $ok ? true : $e_json( [ $anon, $gen, $edit ] );
		}
	);

	// ═══════════════ 11. insert、page-write ═══════════════
	$e_try(
		'[11] element-insert 元素上的 dynamic：伺服器組字串、元素上不留 dynamic 鍵、回 dynamic 摘要（以新元素 ID 為鍵）',
		static function () use ( $e_call, $e_json, $e_lock, $e_node, $e_page, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$r    = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 插入' ], 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'before' => 'ysmcp03插:' ] ] ] ] ] + $e_lock( $e_page ) );
			$id   = (string) ( $r['data']['element_id'] ?? '' );
			$node = '' !== $id ? $e_node( $e_page, $id ) : [];
			$back = YSElementorDynamic::parse( $node['settings']['__dynamic__']['title'] ?? null );
			$ok   = ! $r['error'] && 'post-title' === ( $back['name'] ?? '' ) && 'ysmcp03插:' === ( $back['settings']['before'] ?? '' ) && ! array_key_exists( 'dynamic', $node )
				&& 'post-title' === ( $r['data']['dynamic'][ $id ]['title']['tag'] ?? '' );
			return $ok ? true : $e_json( [ $r['code'], $r['text'], $node ] );
		}
	);
	$e_try(
		'[11] element-insert：元素直接寫新的 __dynamic__ → dynamic_tag_rejected；dynamic 有錯（短碼）→ 對應代碼；都沒有寫入',
		static function () use ( $e_call, $e_json, $e_lock, $e_raw, $e_page ) {
			$before = $e_raw( $e_page );
			$a      = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'x', '__dynamic__' => [ 'title' => '[elementor-tag id="x1" name="post-title" settings="%7B%7D"]' ] ] ] ] + $e_lock( $e_page ) );
			$b      = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'x' ], 'dynamic' => [ 'title' => [ 'tag' => 'ysmcp03-nope' ] ] ] ] + $e_lock( $e_page ) );
			$ok     = $a['error'] && 'dynamic_tag_rejected' === $a['code'] && $b['error'] && 'dynamic_tag_unknown' === $b['code'] && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( [ $a['code'], $a['text'], $b['code'] ] );
		}
	);
	$e_try(
		'[11] page-write：預覽有「動態標籤」列；執行後原本就有的 __dynamic__（e140h4）原樣保留、新元素的 dynamic 鍵組成 __dynamic__',
		static function () use ( $e_call, $e_json, $e_lock, $e_tree, $e_node, $e_page, $e_old_tag, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$tree   = $e_tree( $e_page );
			$tree[] = [
				'id'       => 'e140c9',
				'elType'   => $tree[0]['elType'],
				'settings' => [],
				'elements' => 'container' === $tree[0]['elType']
					? [ [ 'id' => 'e140h9', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 整頁' ], 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'after' => ' ysmcp03整' ] ] ], 'elements' => [] ] ]
					: [ [ 'id' => 'e140k9', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => [ [ 'id' => 'e140h9', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 整頁' ], 'dynamic' => [ 'title' => [ 'tag' => 'post-title', 'settings' => [ 'after' => ' ysmcp03整' ] ] ], 'elements' => [] ] ] ] ],
			];
			$args    = [ 'post_id' => $e_page, 'elements' => $tree ] + $e_lock( $e_page );
			$preview = YSElementorWriteTools::preview_page_write( $args );
			$rows    = is_array( $preview ) ? wp_json_encode( $preview['rows'] ?? [], JSON_UNESCAPED_UNICODE ) : '';
			$r       = YSElementorWriteTools::page_write( $args );
			$h4      = $e_node( $e_page, 'e140h4' );
			$h9      = $e_node( $e_page, 'e140h9' );
			$back    = YSElementorDynamic::parse( $h9['settings']['__dynamic__']['title'] ?? null );
			$ok      = false !== strpos( (string) $rows, '動態標籤' ) && false !== strpos( (string) $rows, 'e140h9.title' )
				&& is_array( $r ) && $e_old_tag === ( $h4['settings']['__dynamic__']['title'] ?? '' )
				&& 'post-title' === ( $back['name'] ?? '' ) && ' ysmcp03整' === ( $back['settings']['after'] ?? '' ) && ! array_key_exists( 'dynamic', $h9 )
				&& isset( $r['dynamic']['e140h9']['title'] );
			return $ok ? true : $e_json( [ $rows, is_wp_error( $r ) ? $r : array_keys( (array) $r ), $h4['settings'] ?? null, $h9 ] );
		}
	);
	$e_try(
		'[11] page-write 經 MCP（授權設「要核准」）：開核准單；dynamic 有錯時核准前驗證就擋、不開單',
		static function () use ( $e_call, $e_json, $e_lock, $e_tree, $e_page, $e_count_approvals, $e_agent, $e_use, $e_all ) {
			$e_use( [ 'ys-mcp/elementor-page-write' => 'approval' ] + $e_all( 'auto' ) );
			$tree = $e_tree( $e_page );
			$bad  = $tree;
			$path = YSElementorTree::resolve_one( $bad, 'e140h1' );
			if ( ! is_array( $path ) ) {
				return '找不到 e140h1';
			}
			YSElementorTree::apply_at(
				$bad,
				$path,
				static function ( array &$node ) {
					$node['dynamic'] = [ 'title' => [ 'tag' => 'ysmcp03-nope' ] ];
					return true;
				}
			);
			$before = $e_count_approvals( $e_agent );
			$a      = $e_call( 'page-write', [ 'post_id' => $e_page, 'elements' => $bad ] + $e_lock( $e_page ) );
			$mid    = $e_count_approvals( $e_agent );
			$b      = $e_call( 'page-write', [ 'post_id' => $e_page, 'elements' => $tree ] + $e_lock( $e_page ) );
			$after  = $e_count_approvals( $e_agent );
			$e_use( $e_all( 'auto' ) );
			$ok = $a['error'] && 'dynamic_tag_unknown' === $a['code'] && $mid === $before && $b['error'] && 'approval_required' === $b['code'] && $after === $mid + 1;
			return $ok ? true : $e_json( [ $a['code'], $b['code'], $before, $mid, $after ] );
		}
	);
	$e_try(
		'[11] page-write：頁面上有外掛停用後留下的標籤（站上沒註冊）原樣帶回 → 照常寫入（Elementor 丟掉它不算讀回對不上）',
		static function () use ( $e_json, $e_lock, $e_tree, $e_raw, $e_page ) {
			$tree = $e_tree( $e_page );
			$path = YSElementorTree::resolve_one( $tree, 'e140t1' );
			if ( ! is_array( $path ) ) {
				return '找不到 e140t1';
			}
			YSElementorTree::apply_at(
				$tree,
				$path,
				static function ( array &$node ) {
					$node['settings']['__dynamic__']['editor'] = '[elementor-tag id="b2c3d4e" name="ysmcp03-gone" settings="%7B%7D"]';
					return true;
				}
			);
			update_post_meta( $e_page, '_elementor_data', wp_slash( (string) wp_json_encode( $tree ) ) );
			clean_post_cache( $e_page );
			$r = YSElementorWriteTools::page_write( [ 'post_id' => $e_page, 'elements' => $tree ] + $e_lock( $e_page ) );
			return is_array( $r ) && ! is_wp_error( $r ) ? true : $e_json( $r );
		}
	);
	$e_try(
		'[11] page-write：存檔時原本就有的動態標籤被其他外掛拿掉 → verify_failed，還原（不會默默弄丟）',
		static function () use ( $e_json, $e_lock, $e_tree, $e_raw, $e_page, $e_strip, $e_pro ) {
			if ( ! $e_pro ) {
				return [ 'skip' => '沒有 Elementor Pro 的文章標籤' ];
			}
			$before = $e_raw( $e_page );
			$tree   = $e_tree( $e_page );
			add_filter( 'elementor/document/save/data', $e_strip, 10, 2 );
			try {
				$r = YSElementorWriteTools::page_write( [ 'post_id' => $e_page, 'elements' => $tree ] + $e_lock( $e_page ) );
			} finally {
				remove_filter( 'elementor/document/save/data', $e_strip, 10 );
			}
			$ok = is_wp_error( $r ) && 'verify_failed' === $r->get_error_code() && $before === $e_raw( $e_page );
			return $ok ? true : $e_json( $r );
		}
	);

	// ═══════════════ 12. JetEngine listing 範本 ═══════════════
	$e_jet_type = post_type_exists( 'jet-engine' ) ? get_post_type_object( 'jet-engine' ) : null;
	if ( $e_has_jet && $e_jet_type instanceof \WP_Post_Type ) {
		$e_list = $e_new_post(
			[
				'post_title' => 'ysmcp03-140e listing',
				'post_type'  => 'jet-engine',
				'post_status' => 'publish',
			]
		);
		update_post_meta( $e_list, '_elementor_edit_mode', 'builder' );
		update_post_meta( $e_list, '_elementor_template_type', 'jet-listing-items' );
		update_post_meta( $e_list, '_listing_type', 'elementor' );
		update_post_meta( $e_list, '_listing_data', [ 'source' => 'posts', 'post_type' => 'page', 'tax' => '' ] );
		update_post_meta(
			$e_list,
			'_elementor_data',
			wp_slash(
				(string) wp_json_encode(
					[
						[
							'id'       => 'e140lc',
							'elType'   => 'container' === $e_container ? 'container' : 'section',
							'settings' => [],
							'elements' => 'container' === $e_container
								? [ [ 'id' => 'e140lh', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 範本標題' ], 'elements' => [] ] ]
								: [ [ 'id' => 'e140lk', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => [ [ 'id' => 'e140lh', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 範本標題' ], 'elements' => [] ] ] ] ],
						],
					]
				)
			)
		);
		clean_post_cache( $e_list );
		// 模擬 MCP 請求：JetEngine 註冊 jet-engine 時使用者還沒認出來 → public、publicly_queryable 都是 false。
		$e_jet_keep_flags              = [ $e_jet_type->public, $e_jet_type->publicly_queryable ];
		$e_jet_type->public             = false;
		$e_jet_type->publicly_queryable = false;
		$e_hidden_cache                 = new \ReflectionProperty( YSPostTools::class, 'hidden_cache' );
		$e_hidden_cache->setAccessible( true );
		$e_hidden_cache->setValue( null, null );
		try {
			$e_try(
				'[12] 不公開的 jet-engine：文章工具與其他工具包照舊不開放（is_restricted_type、allowed_post_types）；elementor 工具包可以（restricted_type=false）；交易類型照擋',
				static function () use ( $e_json ) {
					$got = [
						'restricted' => YSPostTools::is_restricted_type( 'jet-engine' ),
						'allowed'    => in_array( 'jet-engine', YSPostTools::allowed_post_types(), true ),
						'elementor'  => YSElementorPermission::restricted_type( 'jet-engine' ),
						'order'      => YSElementorPermission::restricted_type( 'shop_order' ),
						'page'       => YSElementorPermission::restricted_type( 'page' ),
					];
					return true === $got['restricted'] && false === $got['allowed'] && false === $got['elementor'] && true === $got['order'] && false === $got['page'] ? true : $e_json( $got );
				}
			);
			$e_try(
				'[12] listing 範本：page-read 讀得到、set-content 綁 JetEngine 欄位成功（存進去讀得回）',
				static function () use ( $e_call, $e_json, $e_lock, $e_dyn, $e_list ) {
					$a    = $e_call( 'page-read', [ 'post_id' => $e_list ] );
					$b    = $e_call( 'element-set-content', [ 'post_id' => $e_list, 'element_id' => 'e140lh', 'dynamic' => [ 'title' => [ 'tag' => 'jet-post-custom-field', 'settings' => [ 'meta_field' => 'ysmcp03_140e_jet' ] ] ] ] + $e_lock( $e_list ) );
					$back = YSElementorDynamic::parse( $e_dyn( $e_list, 'e140lh' )['title'] ?? null );
					$ok   = ! $a['error'] && 'jet-engine' === ( $a['data']['post']['type'] ?? '' ) && ! $b['error'] && 'jet-post-custom-field' === ( $back['name'] ?? '' );
					return $ok ? true : $e_json( [ $a['code'], $a['text'], $b['code'], $b['text'] ] );
				}
			);
			$e_try(
				'[12] listing 範本：放 JetEngine 的 Dynamic Field、Dynamic Image、Dynamic Link 元件（既有元件規則檢查通過、存得進去）',
				static function () use ( $e_call, $e_json, $e_lock, $e_node, $e_list ) {
					$out = [];
					foreach ( [ 'jet-listing-dynamic-field', 'jet-listing-dynamic-image', 'jet-listing-dynamic-link' ] as $w ) {
						if ( ! YSElementorRules::widget_type( $w ) ) {
							$out[ $w ] = 'skip';
							continue;
						}
						$r         = $e_call( 'element-insert', [ 'post_id' => $e_list, 'parent_id' => [] !== $e_node( $e_list, 'e140lk' ) ? 'e140lk' : 'e140lc', 'element' => [ 'elType' => 'widget', 'widgetType' => $w, 'settings' => [] ] ] + $e_lock( $e_list ) );
						$out[ $w ] = $r['error'] ? $r['code'] . '：' . mb_substr( $r['text'], 0, 200 ) : 'ok';
					}
					$bad = array_filter( $out, static fn( $v ): bool => 'ok' !== $v && 'skip' !== $v );
					if ( [] === array_filter( $out, static fn( $v ): bool => 'ok' === $v ) ) {
						return [ 'skip' => '站上沒有 JetEngine 的 listing 元件' ];
					}
					return [] === $bad ? true : $e_json( $out );
				}
			);
			$e_try(
				'[12] 頁面上放 Listing Grid（jet-listing-grid，lisitng_id 指到範本）：既有元件規則檢查通過、存得進去',
				static function () use ( $e_call, $e_json, $e_lock, $e_node, $e_page, $e_list ) {
					if ( ! YSElementorRules::widget_type( 'jet-listing-grid' ) ) {
						return [ 'skip' => '沒有 jet-listing-grid' ];
					}
					$r    = $e_call( 'element-insert', [ 'post_id' => $e_page, 'parent_id' => [] !== $e_node( $e_page, 'e140k1' ) ? 'e140k1' : 'e140c1', 'element' => [ 'elType' => 'widget', 'widgetType' => 'jet-listing-grid', 'settings' => [ 'lisitng_id' => (string) $e_list, 'posts_num' => 1 ] ] ] + $e_lock( $e_page ) );
					$node = $r['error'] ? [] : $e_node( $e_page, (string) ( $r['data']['element_id'] ?? '' ) );
					return ! $r['error'] && (string) $e_list === (string) ( $node['settings']['lisitng_id'] ?? '' ) ? true : $e_json( [ $r['code'], $r['text'] ] );
				}
			);
			$e_try(
				'[12] listing 範本渲染：目前物件是測試頁時，綁 JetEngine 欄位的標題顯示那一頁的欄位值',
				static function () use ( $e_render, $e_json, $e_list, $e_page ) {
					$html = $e_render( $e_list, get_post( $e_page ) );
					return false !== strpos( $html, 'ysmcp03 Jet 值' ) && false === strpos( $html, 'ysmcp03 範本標題' ) ? true : $e_json( mb_substr( wp_strip_all_tags( $html ), 0, 400 ) );
				}
			);
		} finally {
			[ $e_jet_type->public, $e_jet_type->publicly_queryable ] = $e_jet_keep_flags;
			$e_hidden_cache->setValue( null, null );
		}
	} else {
		$e_skipped( '[12] JetEngine listing 範本', '站上沒有 JetEngine 或 jet-engine 文章類型' );
	}

	// ═══════════════ 13. 會自己取資料的元件的資料來源設定 ═══════════════
	$e_try(
		'[13] widgets-list、dynamic-tags-list 沒給 per_page 時，程式用的預設值跟 schema 的 default 一樣',
		static function () use ( $e_json ) {
			$defs = ( new YSElementorPack() )->abilities();
			$got  = [
				'schema_widgets' => $defs['widgets-list']['input_schema']['properties']['per_page']['default'] ?? null,
				'schema_tags'    => $defs['dynamic-tags-list']['input_schema']['properties']['per_page']['default'] ?? null,
				'code_widgets'   => YSElementorReadTools::widgets_list( [] )['per_page'] ?? null,
				'code_tags'      => ( static function () {
					$r = YSElementorReadTools::dynamic_tags_list( [] );
					return is_array( $r ) ? ( $r['per_page'] ?? null ) : null;
				} )(),
				'max'            => $defs['widgets-list']['input_schema']['properties']['per_page']['maximum'] ?? null,
			];
			$ok = YSElementorArgs::DEFAULT_PER_PAGE === $got['schema_widgets'] && $got['schema_widgets'] === $got['code_widgets']
				&& $got['schema_tags'] === $got['code_tags'] && $got['schema_widgets'] === $got['schema_tags'] && YSElementorArgs::MAX_PER_PAGE === $got['max'];
			return $ok ? true : $e_json( $got );
		}
	);
	$e_jet_widgets = YSElementorRules::widget_type( 'jet-listing-dynamic-field' ) && YSElementorRules::widget_type( 'jet-listing-grid' ) && post_type_exists( 'jet-engine' ) && $e_list > 0;
	if ( ! $e_jet_widgets ) {
		$e_skipped( '[13] 資料來源設定', '站上沒有 JetEngine 的 Dynamic Field／Listing Grid，或 [12] 沒建 listing 範本' );
	} else {
		$e_use( $e_all( 'auto' ) );
		$e_ulist = $e_new_post( [ 'post_title' => 'ysmcp03-140e listing 使用者', 'post_type' => 'jet-engine', 'post_status' => 'publish' ] );
		update_post_meta( $e_ulist, '_elementor_page_settings', [ 'listing_source' => 'users' ] );
		$e_wf = 'jet-listing-dynamic-field';
		$e_wi = 'jet-listing-dynamic-image';
		$e_wl = 'jet-listing-dynamic-link';
		$e_wt = 'jet-listing-dynamic-terms';
		$e_wm = 'jet-listing-dynamic-meta';
		$e_wr = 'jet-listing-dynamic-repeater';
		$e_wg = 'jet-listing-grid';
		$e_wp = 'post-info';
		$e_fmt = static fn( string $f ): array => [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => $f ];
		$e_cb  = static fn( string $c ): array => [ 'dynamic_field_filter' => 'yes', 'filter_callback' => $c ];
		$e_pq  = static fn( array $item ): array => [ 'posts_query' => [ $item + [ '_id' => 'q1' ] ] ];
		// [ 說明, 元件, 設定, 代碼, 設定路徑 ]
		$e_deny = [
			[ 'Dynamic Field 來源 query_var（網址參數）', $e_wf, [ 'dynamic_field_source' => 'query_var' ], 'datasource_denied', 'dynamic_field_source' ],
			[ 'Dynamic Field 來源 relations_hierarchy（別的文章）', $e_wf, [ 'dynamic_field_source' => 'relations_hierarchy' ], 'datasource_denied', 'dynamic_field_source' ],
			[ 'Dynamic Field 來源不在開放清單', $e_wf, [ 'dynamic_field_source' => 'ysmcp03_src' ], 'datasource_denied', 'dynamic_field_source' ],
			[ 'Dynamic Field 物件欄位 user_email（使用者欄位）', $e_wf, [ 'dynamic_field_post_object' => 'user_email' ], 'datasource_denied', 'dynamic_field_post_object' ],
			[ 'Dynamic Field 物件欄位 comment_author_IP（留言欄位）', $e_wf, [ 'dynamic_field_post_object' => 'comment_author_IP' ], 'datasource_denied', 'dynamic_field_post_object' ],
			[ 'Dynamic Field 來源 object 自填任意名稱 delete（會呼叫物件方法）', $e_wf, [ 'dynamic_field_source' => 'object', 'dynamic_field_post_meta_custom' => 'delete' ], 'datasource_denied', 'dynamic_field_post_meta_custom' ],
			[ 'Dynamic Field 自填底線開頭的私有 meta 鍵', $e_wf, [ 'dynamic_field_source' => 'meta', 'dynamic_field_post_meta_custom' => '_ysmcp03_140e_text' ], 'datasource_field_not_found', 'dynamic_field_post_meta_custom' ],
			[ 'Dynamic Field 自填站上沒有的 meta 鍵', $e_wf, [ 'dynamic_field_source' => 'meta', 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_nope' ], 'datasource_field_not_found', 'dynamic_field_post_meta_custom' ],
			[ 'Dynamic Field 自填像個資的 meta 鍵', $e_wf, [ 'dynamic_field_source' => 'meta', 'dynamic_field_post_meta_custom' => 'ysmcp03_phone' ], 'datasource_field_denied', 'dynamic_field_post_meta_custom' ],
			[ 'Dynamic Field 自填像秘密的 meta 鍵', $e_wf, [ 'dynamic_field_source' => 'meta', 'dynamic_field_post_meta_custom' => 'ysmcp03_api_key' ], 'datasource_field_denied', 'dynamic_field_post_meta_custom' ],
			[ 'Dynamic Field JetEngine 欄位不是文章或分類的（使用者 meta box）', $e_wf, [ 'dynamic_field_source' => 'meta', 'dynamic_field_post_meta' => 'first_name' ], 'datasource_field_not_found', 'dynamic_field_post_meta' ],
			[ 'Dynamic Field 選項頁欄位不在選單', $e_wf, [ 'dynamic_field_source' => 'options_page', 'dynamic_field_option' => 'ysmcp03::nope' ], 'datasource_field_not_found', 'dynamic_field_option' ],
			[ 'Dynamic Field ACF 欄位不在選單', $e_wf, [ 'dynamic_field_source' => 'acf_field_groups', 'acf_field_key' => 'ysmcp03_nope' ], 'datasource_field_not_found', 'acf_field_key' ],
			[ 'Dynamic Field 網址參數名稱', $e_wf, [ 'dynamic_field_var_name' => 'ysmcp03_q' ], 'datasource_denied', 'dynamic_field_var_name' ],
			[ 'Dynamic Field callback do_shortcode', $e_wf, $e_cb( 'do_shortcode' ), 'datasource_denied', 'filter_callback' ],
			[ 'Dynamic Field callback wp_oembed_get（外站內容）', $e_wf, $e_cb( 'wp_oembed_get' ), 'datasource_denied', 'filter_callback' ],
			[ 'Dynamic Field callback 讀使用者資料', $e_wf, $e_cb( 'jet_engine_get_user_data_by_id' ), 'datasource_denied', 'filter_callback' ],
			[ 'Dynamic Field callback 輸出圖示 HTML', $e_wf, $e_cb( 'jet_engine_icon_html' ), 'datasource_denied', 'filter_callback' ],
			[ 'Dynamic Field callback 自訂函式', $e_wf, $e_cb( 'ysmcp03_custom_fn' ), 'datasource_denied', 'filter_callback' ],
			[ 'Dynamic Field 多個 callback 裡有 do_shortcode', $e_wf, [ 'filter_callbacks' => [ [ 'filter_callback' => 'date' ], [ 'filter_callback' => 'do_shortcode' ] ] ], 'datasource_denied', 'filter_callbacks[1].filter_callback' ],
			[ 'Dynamic Field 格式巨集 %current_user_meta%', $e_wf, $e_fmt( '<b>%current_user_meta|nickname%</b>' ), 'datasource_denied', 'dynamic_field_format' ],
			[ 'Dynamic Field 格式巨集 %query_var%', $e_wf, $e_fmt( '%s %query_var|ysmcp03%' ), 'datasource_denied', 'dynamic_field_format' ],
			[ 'Dynamic Field 格式 %s 緊接巨集（換完值就是巨集）', $e_wf, $e_fmt( '%s%current_user_id%' ), 'datasource_denied', 'dynamic_field_format' ],
			[ 'Dynamic Field 格式巨集帶 {…} 設定（換情境）', $e_wf, $e_fmt( '%s %title%{"context":"current_user"}' ), 'datasource_denied', 'dynamic_field_format' ],
			[ 'Dynamic Field 格式有短代碼', $e_wf, $e_fmt( '%s [ysmcp03_140e_sc]' ), 'datasource_denied', 'dynamic_field_format' ],
			[ 'Dynamic Field 找不到值時的文字有短代碼', $e_wf, [ 'field_fallback' => '[ysmcp03_140e_sc]' ], 'datasource_denied', 'field_fallback' ],
			[ 'Dynamic Field 情境 current_user', $e_wf, [ 'object_context' => 'current_user' ], 'datasource_denied', 'object_context' ],
			[ 'Dynamic Field 情境 queried_user', $e_wf, [ 'object_context' => 'queried_user' ], 'datasource_denied', 'object_context' ],
			[ 'Dynamic Image 來源 user_avatar', $e_wi, [ 'dynamic_image_source' => 'user_avatar' ], 'datasource_denied', 'dynamic_image_source' ],
			[ 'Dynamic Image 來源是使用者 meta box 欄位', $e_wi, [ 'dynamic_image_source' => 'first_name' ], 'datasource_field_not_found', 'dynamic_image_source' ],
			[ 'Dynamic Image 來源是文字欄位（不是媒體）', $e_wi, [ 'dynamic_image_source' => 'ysmcp03_140e_jet' ], 'datasource_invalid', 'dynamic_image_source' ],
			[ 'Dynamic Image 自填私有 meta 鍵', $e_wi, [ 'dynamic_image_source_custom' => '_thumbnail_id' ], 'datasource_field_not_found', 'dynamic_image_source_custom' ],
			[ 'Dynamic Image 連結 delete_post_link', $e_wi, [ 'linked_image' => 'yes', 'image_link_source' => 'delete_post_link' ], 'datasource_denied', 'image_link_source' ],
			[ 'Dynamic Image 連結自填像秘密的鍵', $e_wi, [ 'linked_image' => 'yes', 'image_link_source_custom' => 'ysmcp03_secret_token' ], 'datasource_field_denied', 'image_link_source_custom' ],
			[ 'Dynamic Image 情境 current_post_author', $e_wi, [ 'object_context' => 'current_post_author' ], 'datasource_denied', 'object_context' ],
			[ 'Dynamic Link 來源 delete_post_link', $e_wl, [ 'dynamic_link_source' => 'delete_post_link' ], 'datasource_denied', 'dynamic_link_source' ],
			[ 'Dynamic Link query 參數巨集 %current_user_id%', $e_wl, [ 'add_query_args' => 'yes', 'query_args' => 'u=%current_user_id%' ], 'datasource_denied', 'query_args' ],
			[ 'Dynamic Link 文字巨集 %option_value%（任意 option）', $e_wl, [ 'link_label' => '%option_value|admin_email%' ], 'datasource_denied', 'link_label' ],
			[ 'Dynamic Link 錨點巨集 %query_var%', $e_wl, [ 'url_anchor' => '%query_var|a%' ], 'datasource_denied', 'url_anchor' ],
			[ 'Dynamic Link 自填站上沒有的 meta 鍵', $e_wl, [ 'dynamic_link_source_custom' => 'ysmcp03_140e_nope' ], 'datasource_field_not_found', 'dynamic_link_source_custom' ],
			[ 'Dynamic Terms 不公開的分類法', $e_wt, [ 'from_tax' => 'ysmcp03_140e_tax' ], 'datasource_denied', 'from_tax' ],
			[ 'Dynamic Terms 站上沒有的分類法', $e_wt, [ 'from_tax' => 'ysmcp03_nope' ], 'datasource_not_found', 'from_tax' ],
			[ 'Dynamic Meta 項目類型不在清單', $e_wm, [ 'meta_items' => [ [ '_id' => 'm1', 'type' => 'ysmcp03_x' ] ] ], 'datasource_denied', 'meta_items[0].type' ],
			[ 'Dynamic Repeater 來源 je_query（Query Builder）', $e_wr, [ 'dynamic_field_source' => 'je_query' ], 'datasource_denied', 'dynamic_field_source' ],
			[ 'Dynamic Repeater 來源不是 repeater 欄位', $e_wr, [ 'dynamic_field_source' => 'ysmcp03_140e_jet' ], 'datasource_invalid', 'dynamic_field_source' ],
			[ 'Dynamic Repeater Query Builder 查詢 ID', $e_wr, [ 'je_query_id' => '1' ], 'datasource_denied', 'je_query_id' ],
			[ 'Dynamic Repeater 格式有短代碼', $e_wr, [ 'dynamic_field_format' => '<span>[ysmcp03_140e_sc]</span>' ], 'datasource_denied', 'dynamic_field_format' ],
			[ 'Dynamic Repeater 巢狀範本巨集 %current_meta%', $e_wr, [ 'nested_templates' => [ [ '_id' => 'n1', 'template' => '%current_meta|ysmcp03%' ] ] ], 'datasource_denied', 'nested_templates[0].template' ],
			[ 'Listing Grid 範本不是 listing（一般頁面）', $e_wg, [ 'lisitng_id' => (string) $e_page ], 'datasource_not_found', 'lisitng_id' ],
			[ 'Listing Grid 範本來源是使用者', $e_wg, [ 'lisitng_id' => (string) $e_ulist ], 'datasource_denied', 'lisitng_id' ],
			[ 'Listing Grid 文章狀態 private', $e_wg, [ 'post_status' => [ 'publish', 'private' ] ], 'datasource_denied', 'post_status' ],
			[ 'Listing Grid 站上沒有的文章類型', $e_wg, [ 'use_custom_post_types' => 'yes', 'custom_post_types' => [ 'ysmcp03_nope' ] ], 'datasource_not_found', 'custom_post_types' ],
			[ 'Listing Grid 不公開的文章類型', $e_wg, [ 'use_custom_post_types' => 'yes', 'custom_post_types' => [ 'ysmcp03_140e_hidden' ] ], 'datasource_denied', 'custom_post_types' ],
			[ 'Listing Grid 站上沒有的 Query Builder 查詢', $e_wg, [ 'custom_query' => 'yes', 'custom_query_id' => '999999' ], 'datasource_not_found', 'custom_query_id' ],
			[ 'Listing Grid meta 查詢用私有鍵', $e_wg, $e_pq( [ 'type' => 'meta_query', 'meta_query_key' => '_edit_lock' ] ), 'datasource_field_not_found', 'posts_query[0].meta_query_key' ],
			[ 'Listing Grid 網址參數當查詢值', $e_wg, $e_pq( [ 'type' => 'meta_query', 'meta_query_key' => 'ysmcp03_140e_plain', 'meta_query_request_val' => 'ysmcp03_r' ] ), 'datasource_denied', 'posts_query[0].meta_query_request_val' ],
			[ 'Listing Grid 查詢值巨集 %current_user_id%', $e_wg, $e_pq( [ 'type' => 'meta_query', 'meta_query_key' => 'ysmcp03_140e_plain', 'meta_query_val' => '%current_user_id%' ] ), 'datasource_denied', 'posts_query[0].meta_query_val' ],
			[ 'Listing Grid 查詢項目文章狀態 draft', $e_wg, $e_pq( [ 'type' => 'posts_params', 'posts_status' => 'draft' ] ), 'datasource_denied', 'posts_query[0].posts_status' ],
			[ 'Listing Grid 依站上沒有的 meta 鍵排序', $e_wg, $e_pq( [ 'type' => 'order_offset', 'order_by' => 'meta_value', 'meta_key' => 'ysmcp03_140e_nope' ] ), 'datasource_field_not_found', 'posts_query[0].meta_key' ],
			[ 'Listing Grid 分類查詢從私有 meta 取分類', $e_wg, $e_pq( [ 'type' => 'tax_query', 'tax_query_terms_meta' => '_ysmcp03_140e_text' ] ), 'datasource_field_not_found', 'posts_query[0].tax_query_terms_meta' ],
			[ 'Listing Grid 分類 meta 查詢站上沒有的鍵', $e_wg, [ 'terms_meta_query' => [ [ '_id' => 't1', 'meta_query_key' => 'ysmcp03_140e_nope' ] ] ], 'datasource_field_not_found', 'terms_meta_query[0].meta_query_key' ],
			[ 'Listing Grid 分類 include 巨集 %query_var%', $e_wg, [ 'terms_include' => '%query_var|t%' ], 'datasource_denied', 'terms_include' ],
			[ 'Listing Grid 使用者角色查詢', $e_wg, [ 'users_role__in' => [ 'administrator' ] ], 'datasource_denied', 'users_role__in' ],
			[ 'Listing Grid 使用者搜尋', $e_wg, [ 'users_search_query' => 'ysmcp03' ], 'datasource_denied', 'users_search_query' ],
			[ 'Listing Grid 使用者 meta 查詢', $e_wg, [ 'users_meta_query' => [ [ '_id' => 'u1', 'meta_query_key' => 'ysmcp03' ] ] ], 'datasource_denied', 'users_meta_query' ],
			[ 'Listing Grid CCT 查詢', $e_wg, [ 'jet_cct_query' => '{"ysmcp03":1}' ], 'datasource_denied', 'jet_cct_query' ],
			[ 'Listing Grid 隱藏元件的條件填函式名稱', $e_wg, [ 'hide_widget_if' => 'wp_delete_post' ], 'datasource_denied', 'hide_widget_if' ],
			[ 'Listing Grid 找不到時的訊息有短代碼', $e_wg, [ 'not_found_message' => '[ysmcp03_140e_sc]' ], 'datasource_denied', 'not_found_message' ],
			[ 'Listing Calendar 依私有 meta 分組', 'jet-listing-calendar', [ 'group_by_key' => '_ysmcp03_140e_text' ], 'datasource_field_not_found', 'group_by_key' ],
			[ 'Pro Post Info 不公開的分類法', $e_wp, [ 'icon_list' => [ [ '_id' => 'p1', 'type' => 'terms', 'taxonomy' => 'ysmcp03_140e_tax' ] ] ], 'datasource_denied', 'icon_list[0].taxonomy' ],
		];
		foreach ( $e_deny as [ $e_label, $e_w, $e_s, $e_code, $e_path ] ) {
			$e_try(
				'[13] 拒絕：' . $e_label . ' → ' . $e_code . '（' . $e_path . '）',
				static function () use ( $e_json, $e_w, $e_s, $e_code, $e_path ) {
					$errors = YSElementorDataSources::check( $e_w, $e_s, 'u1' );
					$first  = $errors[0] ?? [];
					return [] !== $errors && $e_code === ( $first['code'] ?? '' ) && $e_path === ( $first['path'] ?? '' ) && 'u1' === ( $first['id'] ?? '' ) && '' !== (string) ( $first['message'] ?? '' ) ? true : $e_json( $errors );
				}
			);
		}
		$e_open = [
			[ 'Dynamic Field 預設（目前物件的標題）', $e_wf, [] ],
			[ 'Dynamic Field meta＋JetEngine 文章欄位', $e_wf, [ 'dynamic_field_source' => 'meta', 'dynamic_field_post_meta' => 'ysmcp03_140e_jet' ] ],
			[ 'Dynamic Field meta＋自填站上有的一般 meta 鍵', $e_wf, [ 'dynamic_field_source' => 'meta', 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_plain' ] ],
			[ 'Dynamic Field object＋文章欄位（選單與自填）', $e_wf, [ 'dynamic_field_source' => 'object', 'dynamic_field_post_object' => 'post_excerpt', 'dynamic_field_post_meta_custom' => 'post_title' ] ],
			[ 'Dynamic Field callback date、格式只有 %s 與白名單巨集、情境 parent_object', $e_wf, $e_cb( 'date' ) + $e_fmt( '<b>%s</b> #%%current_id%% 50%% off' ) /* 第四次審查 B：sprintf 欄位照字面的 % 要寫 %%（「% o」是八進位轉換） */ + [ 'object_context' => 'parent_object' ] ],
			[ 'Dynamic Image JetEngine 媒體欄位＋文章連結', $e_wi, [ 'dynamic_image_source' => 'ysmcp03_140e_jimg', 'linked_image' => 'yes', 'image_link_source' => '_permalink' ] ],
			[ 'Dynamic Link query 參數用 %current_id%', $e_wl, [ 'add_query_args' => 'yes', 'query_args' => '_post_id=%current_id%', 'link_label' => 'ysmcp03 看更多' ] ],
			[ 'Dynamic Terms 公開分類法', $e_wt, [ 'from_tax' => 'category' ] ],
			[ 'Dynamic Meta 日期、作者、留言數', $e_wm, [ 'meta_items' => [ [ 'type' => 'date' ], [ 'type' => 'author' ], [ 'type' => 'comments' ] ] ] ],
			[ 'Listing Grid listing 範本、公開狀態與類型、站上有的 meta 查詢、查詢沒結果時隱藏、空的使用者設定', $e_wg, [ 'lisitng_id' => (string) $e_list, 'post_status' => [ 'publish' ], 'use_custom_post_types' => 'yes', 'custom_post_types' => [ 'page' ], 'posts_query' => [ [ '_id' => 'a1', 'type' => 'meta_query', 'meta_query_key' => 'ysmcp03_140e_plain', 'meta_query_val' => 'ysmcp03' ] ], 'hide_widget_if' => 'empty_query', 'users_role__in' => [], 'users_meta_query' => [] ] ],
			[ 'Pro Post Info 公開分類法', $e_wp, [ 'icon_list' => [ [ 'type' => 'terms', 'taxonomy' => 'category' ] ] ] ],
		];
		$e_try(
			'[13] 開放的寫法都通過（預設、文章欄位、JetEngine 文章欄位與媒體欄位、站上有的 meta 鍵、白名單 callback 與巨集、公開分類法、listing 範本、公開狀態與類型）',
			static function () use ( $e_json, $e_open ) {
				$bad = [];
				foreach ( $e_open as [ $label, $w, $s ] ) {
					$errors = YSElementorDataSources::check( $w, $s, 'u2' );
					if ( [] !== $errors ) {
						$bad[ $label ] = $errors;
					}
				}
				return [] === $bad ? true : $e_json( $bad );
			}
		);
		$e_try(
			'[13] callback 白名單每個都有原因、不含 do_shortcode／wp_oembed_get／讀使用者的；巨集白名單不含讀使用者、meta、option、網址參數、短代碼的',
			static function () use ( $e_json ) {
				$cb  = YSElementorDataSources::CALLBACKS;
				$mac = YSElementorDataSources::MACROS;
				$ok  = [] === array_filter( $cb, static fn( string $why ): bool => '' === $why ) && [] === array_intersect( array_keys( $cb ), [ 'do_shortcode', 'wp_oembed_get', 'jet_engine_get_user_data_by_id', 'jet_engine_icon_html' ] )
					&& [] === array_intersect( array_keys( $mac ), [ 'current_user_id', 'current_user_meta', 'current_meta', 'current_meta_string', 'option_value', 'query_var', 'shortcode_result', 'queried_user_id' ] );
				return $ok ? true : $e_json( [ array_keys( $cb ), array_keys( $mac ) ] );
			}
		);

		// 頁面上原本就有的（管理員自己在編輯器設的，含不合規則的舊設定）。
		$e_dsp     = $e_new_post( [ 'post_title' => 'ysmcp03-140e 資料來源頁' ] );
		$e_ds_old1 = [ 'dynamic_field_source' => 'query_var', 'dynamic_field_var_name' => 'ysmcp03_q' ];
		$e_ds_kids = [
			[ 'id' => 'e140s1', 'elType' => 'widget', 'widgetType' => $e_wf, 'settings' => $e_ds_old1, 'elements' => [] ],
			[ 'id' => 'e140s2', 'elType' => 'widget', 'widgetType' => $e_wf, 'settings' => $e_cb( 'do_shortcode' ) + [ 'dynamic_field_source' => 'meta', 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_plain' ], 'elements' => [] ],
			[ 'id' => 'e140s3', 'elType' => 'widget', 'widgetType' => $e_wf, 'settings' => [ 'dynamic_field_source' => 'meta', 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_plain' ], 'elements' => [] ],
			[ 'id' => 'e140s4', 'elType' => 'widget', 'widgetType' => $e_wg, 'settings' => [ 'lisitng_id' => (string) $e_list ] + $e_pq( [ 'type' => 'meta_query', 'meta_query_key' => 'ysmcp03_140e_plain', 'meta_query_request_val' => 'ysmcp03_r' ] ), 'elements' => [] ],
		];
		if ( YSElementorRules::widget_type( $e_wp ) ) {
			$e_ds_kids[] = [ 'id' => 'e140s5', 'elType' => 'widget', 'widgetType' => $e_wp, 'settings' => [ 'icon_list' => [ [ '_id' => 'p1', 'type' => 'terms', 'taxonomy' => 'ysmcp03_140e_tax' ] ] ], 'elements' => [] ];
		}
		$e_ds_data = 'container' === $e_container
			? [ [ 'id' => 'e140s0', 'elType' => 'container', 'settings' => [], 'elements' => $e_ds_kids ] ]
			: [ [ 'id' => 'e140s0', 'elType' => 'section', 'settings' => [], 'elements' => [ [ 'id' => 'e140sk', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => $e_ds_kids ] ] ] ];
		update_post_meta( $e_dsp, '_elementor_edit_mode', 'builder' );
		update_post_meta( $e_dsp, '_elementor_template_type', 'wp-page' );
		update_post_meta( $e_dsp, '_elementor_data', wp_slash( (string) wp_json_encode( $e_ds_data ) ) );
		clean_post_cache( $e_dsp );
		$e_ds_parent = 'container' === $e_container ? 'e140s0' : 'e140sk';
		$e_set       = static fn( string $eid, array $settings ): array => $e_call( 'element-set-content', [ 'post_id' => $e_dsp, 'element_id' => $eid, 'settings' => $settings ] + $e_lock( $e_dsp ) );

		$e_try(
			'[13] 原樣保留：set-content 只改 Dynamic Field 的標籤（field_tag），原本的 query_var 來源與參數名稱照留、寫入成功',
			static function () use ( $e_set, $e_node, $e_json, $e_dsp ) {
				$r = $e_set( 'e140s1', [ 'field_tag' => 'h3' ] );
				$s = (array) ( $e_node( $e_dsp, 'e140s1' )['settings'] ?? [] );
				return ! $r['error'] && 'h3' === ( $s['field_tag'] ?? '' ) && 'query_var' === ( $s['dynamic_field_source'] ?? '' ) && 'ysmcp03_q' === ( $s['dynamic_field_var_name'] ?? '' ) ? true : $e_json( [ $r['code'], $r['text'], $s ] );
			}
		);
		$e_try(
			'[13] set-content 改網址參數名稱 → datasource_denied，頁面沒動',
			static function () use ( $e_set, $e_raw, $e_json, $e_dsp ) {
				$before = $e_raw( $e_dsp );
				$r      = $e_set( 'e140s1', [ 'dynamic_field_var_name' => 'ysmcp03_other' ] );
				return $r['error'] && 'datasource_denied' === $r['code'] && false !== strpos( $r['text'], 'dynamic_field_var_name' ) && $before === $e_raw( $e_dsp ) ? true : $e_json( [ $r['code'], $r['text'] ] );
			}
		);
		$e_try(
			'[13] 原樣保留：set-content 只改標籤，原本的 do_shortcode callback 照留；改 callback 成 wp_oembed_get → datasource_denied、頁面沒動',
			static function () use ( $e_set, $e_raw, $e_node, $e_json, $e_dsp ) {
				$a      = $e_set( 'e140s2', [ 'field_tag' => 'h4' ] );
				$keep   = 'do_shortcode' === ( $e_node( $e_dsp, 'e140s2' )['settings']['filter_callback'] ?? '' );
				$before = $e_raw( $e_dsp );
				$b      = $e_set( 'e140s2', [ 'filter_callback' => 'wp_oembed_get' ] );
				return ! $a['error'] && $keep && $b['error'] && 'datasource_denied' === $b['code'] && $before === $e_raw( $e_dsp ) ? true : $e_json( [ $a['code'], $a['text'], $keep, $b['code'], $b['text'] ] );
			}
		);
		$e_try(
			'[13] 改了資料來源就整組重新檢查：只把 meta 鍵改成合法的，原本的 do_shortcode 也會被擋（datasource_denied、頁面沒動）；連 callback 一起換成 date 才寫得進去',
			static function () use ( $e_set, $e_raw, $e_node, $e_json, $e_dsp ) {
				$before = $e_raw( $e_dsp );
				$a      = $e_set( 'e140s2', [ 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_jet' ] );
				$same   = $before === $e_raw( $e_dsp );
				$b      = $e_set( 'e140s2', [ 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_jet', 'filter_callback' => 'date' ] );
				$s      = (array) ( $e_node( $e_dsp, 'e140s2' )['settings'] ?? [] );
				return $a['error'] && 'datasource_denied' === $a['code'] && false !== strpos( $a['text'], 'do_shortcode' ) && $same && ! $b['error'] && 'date' === ( $s['filter_callback'] ?? '' ) && 'ysmcp03_140e_jet' === ( $s['dynamic_field_post_meta_custom'] ?? '' )
					? true : $e_json( [ $a['code'], $a['text'], $same, $b['code'], $b['text'] ] );
			}
		);
		$e_try(
			'[13] set-content 改成站上有的一般 meta 鍵 → 寫入、讀得回；改成私有鍵 → datasource_field_not_found、頁面沒動',
			static function () use ( $e_set, $e_raw, $e_node, $e_json, $e_dsp ) {
				$a      = $e_set( 'e140s3', [ 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_jet' ] );
				$got    = $e_node( $e_dsp, 'e140s3' )['settings']['dynamic_field_post_meta_custom'] ?? '';
				$before = $e_raw( $e_dsp );
				$b      = $e_set( 'e140s3', [ 'dynamic_field_post_meta_custom' => '_ysmcp03_140e_text' ] );
				return ! $a['error'] && 'ysmcp03_140e_jet' === $got && $b['error'] && 'datasource_field_not_found' === $b['code'] && $before === $e_raw( $e_dsp ) ? true : $e_json( [ $a['code'], $a['text'], $got, $b['code'], $b['text'] ] );
			}
		);
		$e_try(
			'[13] 驗證階段（開核准單前）就擋：validate_set_content 回 datasource_denied',
			static function () use ( $e_json, $e_lock, $e_dsp ) {
				$r = YSElementorWriteTools::validate_set_content( [ 'post_id' => $e_dsp, 'element_id' => 'e140s3', 'settings' => [ 'dynamic_field_source' => 'query_var' ] ] + $e_lock( $e_dsp ) );
				return is_wp_error( $r ) && 'datasource_denied' === $r->get_error_code() ? true : $e_json( $r );
			}
		);
		$e_try(
			'[13] insert 新的 Dynamic Field（query_var）、Listing Grid（使用者角色查詢）、跟舊元件一模一樣的設定 → 都 datasource_denied（insert 沒有原本的可比），頁面沒動',
			static function () use ( $e_call, $e_lock, $e_raw, $e_json, $e_dsp, $e_ds_parent, $e_wf, $e_wg, $e_list, $e_ds_old1 ) {
				$before = $e_raw( $e_dsp );
				$out    = [];
				foreach (
					[
						'query_var' => [ $e_wf, [ 'dynamic_field_source' => 'query_var', 'dynamic_field_var_name' => 'ysmcp03_q2' ] ],
						'users'     => [ $e_wg, [ 'lisitng_id' => (string) $e_list, 'users_role__in' => [ 'administrator' ] ] ],
						'clone'     => [ $e_wf, $e_ds_old1 ],
					] as $k => [ $w, $s ]
				) {
					$r         = $e_call( 'element-insert', [ 'post_id' => $e_dsp, 'parent_id' => $e_ds_parent, 'element' => [ 'elType' => 'widget', 'widgetType' => $w, 'settings' => $s ] ] + $e_lock( $e_dsp ) );
					$out[ $k ] = $r['error'] ? $r['code'] : 'written';
				}
				return [ 'query_var' => 'datasource_denied', 'users' => 'datasource_denied', 'clone' => 'datasource_denied' ] === $out && $before === $e_raw( $e_dsp ) ? true : $e_json( $out );
			}
		);
		$e_try(
			'[13] 原樣保留：page-write 把整頁原樣帶回（含 query_var、do_shortcode 時代的舊設定、使用網址參數的 Listing Grid、不公開分類法的 Post Info）→ 寫入成功、舊設定都在',
			static function () use ( $e_tree, $e_lock, $e_node, $e_json, $e_dsp ) {
				$r  = YSElementorWriteTools::page_write( [ 'post_id' => $e_dsp, 'elements' => $e_tree( $e_dsp ) ] + $e_lock( $e_dsp ) );
				$s1 = (array) ( $e_node( $e_dsp, 'e140s1' )['settings'] ?? [] );
				$s4 = (array) ( $e_node( $e_dsp, 'e140s4' )['settings'] ?? [] );
				$ok = is_array( $r ) && ! is_wp_error( $r ) && 'query_var' === ( $s1['dynamic_field_source'] ?? '' ) && 'ysmcp03_r' === ( $s4['posts_query'][0]['meta_query_request_val'] ?? '' );
				return $ok ? true : $e_json( [ $r, $s1, $s4 ] );
			}
		);
		$e_try(
			'[13] page-write 在舊的 Listing Grid 加上使用者搜尋 → datasource_denied、頁面沒動',
			static function () use ( $e_tree, $e_lock, $e_raw, $e_json, $e_dsp ) {
				$before = $e_raw( $e_dsp );
				$tree   = $e_tree( $e_dsp );
				$path   = YSElementorTree::resolve_one( $tree, 'e140s4' );
				if ( ! is_array( $path ) ) {
					return '找不到 e140s4';
				}
				YSElementorTree::apply_at(
					$tree,
					$path,
					static function ( array &$node ) {
						$node['settings']['users_search_query'] = 'ysmcp03';
						return true;
					}
				);
				$r = YSElementorWriteTools::page_write( [ 'post_id' => $e_dsp, 'elements' => $tree ] + $e_lock( $e_dsp ) );
				return is_wp_error( $r ) && 'datasource_denied' === $r->get_error_code() && false !== strpos( $r->get_error_message(), 'users_search_query' ) && $before === $e_raw( $e_dsp ) ? true : $e_json( $r );
			}
		);
		$e_try(
			'[13] page-write 新元素的資料來源設定跟頁面上某個同類元件一模一樣 → 放行（跟 __dynamic__ 同一套指紋，等同複製）；不一樣就檢查',
			static function () use ( $e_tree, $e_lock, $e_node, $e_json, $e_dsp, $e_ds_parent, $e_wf, $e_ds_old1 ) {
				$tree = $e_tree( $e_dsp );
				$old  = (array) ( $e_node( $e_dsp, 'e140s1' )['settings'] ?? [] );
				$path = YSElementorTree::resolve_one( $tree, $e_ds_parent );
				if ( ! is_array( $path ) ) {
					return '找不到上層';
				}
				$bad = $tree;
				YSElementorTree::apply_at(
					$tree,
					$path,
					static function ( array &$node ) use ( $e_wf, $old ) {
						$node['elements'][] = [ 'id' => 'e140s9', 'elType' => 'widget', 'widgetType' => $e_wf, 'settings' => $old, 'elements' => [] ];
						return true;
					}
				);
				YSElementorTree::apply_at(
					$bad,
					$path,
					static function ( array &$node ) use ( $e_wf, $e_ds_old1 ) {
						$node['elements'][] = [ 'id' => 'e140s8', 'elType' => 'widget', 'widgetType' => $e_wf, 'settings' => [ 'dynamic_field_var_name' => 'ysmcp03_new' ] + $e_ds_old1, 'elements' => [] ];
						return true;
					}
				);
				$b = YSElementorWriteTools::page_write( [ 'post_id' => $e_dsp, 'elements' => $bad ] + $e_lock( $e_dsp ) );
				$a = YSElementorWriteTools::page_write( [ 'post_id' => $e_dsp, 'elements' => $tree ] + $e_lock( $e_dsp ) );
				$s = (array) ( $e_node( $e_dsp, 'e140s9' )['settings'] ?? [] );
				return is_wp_error( $b ) && 'datasource_denied' === $b->get_error_code() && is_array( $a ) && ! is_wp_error( $a ) && 'query_var' === ( $s['dynamic_field_source'] ?? '' ) ? true : $e_json( [ $b, $a ] );
			}
		);
		$e_try(
			'[13] 管理員允許寫死樣式（ys_mcp_elementor_allow_literal）時：寫死的顏色照寫（轉成警告），原始 __dynamic__ 與不開放的資料來源照樣拒收',
			static function () use ( $e_call, $e_lock, $e_raw, $e_json, $e_dsp, $e_ds_parent, $e_wf ) {
				add_filter( 'ys_mcp_elementor_allow_literal', '__return_true' );
				try {
					$before = $e_raw( $e_dsp );
					$raw    = $e_call( 'element-insert', [ 'post_id' => $e_dsp, 'parent_id' => $e_ds_parent, 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 原始', '__dynamic__' => [ 'title' => '[elementor-tag id="c3d4e5f" name="post-title" settings="%7B%7D"]' ] ] ] ] + $e_lock( $e_dsp ) );
					$src    = $e_call( 'element-insert', [ 'post_id' => $e_dsp, 'parent_id' => $e_ds_parent, 'element' => [ 'elType' => 'widget', 'widgetType' => $e_wf, 'settings' => [ 'dynamic_field_source' => 'query_var' ] ] ] + $e_lock( $e_dsp ) );
					$same   = $before === $e_raw( $e_dsp );
					$color  = $e_call( 'element-insert', [ 'post_id' => $e_dsp, 'parent_id' => $e_ds_parent, 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 寫死顏色', 'title_color' => '#123456' ] ] ] + $e_lock( $e_dsp ) );
				} finally {
					remove_filter( 'ys_mcp_elementor_allow_literal', '__return_true' );
				}
				$ok = $raw['error'] && 'dynamic_tag_rejected' === $raw['code'] && $src['error'] && 'datasource_denied' === $src['code'] && $same && ! $color['error'];
				return $ok ? true : $e_json( [ $raw['code'], $src['code'], $same, $color['code'], $color['text'] ] );
			}
		);
	}

	// ═══════════════ 14. 子類別與設定鍵、型別、repeater、ACF 使用者群組、選項頁權限、listing 範本公開 ═══════════════
	$e_use( $e_all( 'auto' ) );
	$e14p    = $e_new_post( [ 'post_title' => 'ysmcp03-140e 規則頁' ] );
	$e14kids = [
		[ 'id' => 'e14h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 十四' ], 'elements' => [] ],
		[ 'id' => 'e14i1', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => [], 'elements' => [] ],
	];
	update_post_meta( $e14p, '_elementor_edit_mode', 'builder' );
	update_post_meta( $e14p, '_elementor_template_type', 'wp-page' );
	update_post_meta(
		$e14p,
		'_elementor_data',
		wp_slash(
			(string) wp_json_encode(
				'container' === $e_container
					? [ [ 'id' => 'e14c0', 'elType' => 'container', 'settings' => [], 'elements' => $e14kids ] ]
					: [ [ 'id' => 'e14c0', 'elType' => 'section', 'settings' => [], 'elements' => [ [ 'id' => 'e14ck', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => $e14kids ] ] ] ]
			)
		)
	);
	clean_post_cache( $e14p );
	$e14parent = 'container' === $e_container ? 'e14c0' : 'e14ck';
	$e14bind   = static fn( string $eid, string $control, string $tag, array $settings ): array => $e_call( 'element-set-content', [ 'post_id' => $e14p, 'element_id' => $eid, 'dynamic' => [ $control => [ 'tag' => $tag, 'settings' => $settings ] ] ] + $e_lock( $e14p ) );
	// 拒絕：回指定代碼、頁面一個位元組都沒動；失敗時印出存進去的 __dynamic__（舊版會寫進去的證據）。
	$e14reject = static function ( string $eid, string $control, string $tag, array $settings, array $codes ) use ( $e14bind, $e_raw, $e_dyn, $e_json, $e14p ) {
		$before = $e_raw( $e14p );
		$r      = $e14bind( $eid, $control, $tag, $settings );
		$same   = $before === $e_raw( $e14p );
		return $r['error'] && in_array( $r['code'], $codes, true ) && $same ? true : $e_json(
			[
				'written' => ! $same,
				'code'    => $r['code'],
				'text'    => mb_substr( $r['text'], 0, 300 ),
				'stored'  => $e_dyn( $e14p, $eid ),
			]
		);
	};
	$e14accept = static function ( string $eid, string $control, string $tag, array $settings ) use ( $e14bind, $e_dyn, $e_json, $e14p ) {
		$r    = $e14bind( $eid, $control, $tag, $settings );
		$back = YSElementorDynamic::parse( $e_dyn( $e14p, $eid )[ $control ] ?? null );
		return ! $r['error'] && null !== $back && $tag === $back['name'] ? true : $e_json( [ $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
	};
	$e14opt = static function ( string $tag, string $key ): array {
		$t = YSElementorDynamic::tag( $tag );
		$c = $t ? ( YSElementorDynamic::tag_controls( $t )[ $key ] ?? [] ) : [];
		return array_map( 'strval', array_keys( YSElementorDynamicFields::flatten_options( is_array( $c ) ? $c : [] ) ) );
	};

	// 子類別：jet-object-property-image 繼承 jet-object-property（JetEngine data.php 找不到屬性時會直接呼叫同名方法）。
	$e_try(
		'[14] 子類別 jet-object-property-image 的 custom_object_prop=delete（會呼叫物件的 delete 方法）→ dynamic_setting_denied、沒有寫入',
		static function () use ( $e14reject, $e_has_tag ) {
			if ( ! $e_has_tag( 'jet-object-property-image' ) ) {
				return [ 'skip' => '站上沒有 jet-object-property-image' ];
			}
			return $e14reject( 'e14i1', 'image', 'jet-object-property-image', [ 'custom_object_prop' => 'delete' ], [ 'dynamic_setting_denied' ] );
		}
	);
	$e_try(
		'[14] 子類別 jet-object-property-image 的 object_context=current_user（目前登入者）→ dynamic_setting_invalid、沒有寫入',
		static function () use ( $e14reject, $e_has_tag ) {
			if ( ! $e_has_tag( 'jet-object-property-image' ) ) {
				return [ 'skip' => '站上沒有 jet-object-property-image' ];
			}
			return $e14reject( 'e14i1', 'image', 'jet-object-property-image', [ 'object_context' => 'current_user' ], [ 'dynamic_setting_invalid' ] );
		}
	);
	$e_try(
		'[14] 子類別 jet-object-property-image 的 object_prop 選單裡不在白名單的（不是文章、分類欄位或 get_ 開頭的商品讀值方法）→ dynamic_setting_invalid、沒有寫入',
		static function () use ( $e14reject, $e_has_tag, $e14opt ) {
			if ( ! $e_has_tag( 'jet-object-property-image' ) ) {
				return [ 'skip' => '站上沒有 jet-object-property-image' ];
			}
			$pick = '';
			foreach ( $e14opt( 'jet-object-property-image', 'object_prop' ) as $p ) {
				if ( '' !== $p && ! YSElementorDataSources::object_prop_ok( $p, true ) ) {
					$pick = $p;
					break;
				}
			}
			if ( '' === $pick ) {
				return [ 'skip' => '這個站 jet-object-property-image 的選單裡沒有白名單外的屬性' ];
			}
			return $e14reject( 'e14i1', 'image', 'jet-object-property-image', [ 'object_prop' => $pick ], [ 'dynamic_setting_invalid' ] );
		}
	);
	$e_try(
		'[14] 標籤明細 jet-object-property-image：custom_object_prop 標 denied、object_context 只列目前物件情境、object_prop 只列白名單',
		static function () use ( $e_call, $e_json, $e_has_tag ) {
			if ( ! $e_has_tag( 'jet-object-property-image' ) ) {
				return [ 'skip' => '站上沒有 jet-object-property-image' ];
			}
			$d   = $e_call( 'dynamic-tags-list', [ 'tag' => 'jet-object-property-image' ] );
			$get = [];
			foreach ( (array) ( $d['data']['settings'] ?? [] ) as $s ) {
				$get[ (string) ( $s['name'] ?? '' ) ] = $s;
			}
			$ctx  = array_keys( (array) ( $get['object_context']['options'] ?? [] ) );
			$prop = array_keys( (array) ( $get['object_prop']['options'] ?? [] ) );
			$ok   = ! $d['error'] && '' !== (string) ( $get['custom_object_prop']['denied'] ?? '' ) && [] === array_diff( $ctx, YSElementorDataSources::CONTEXTS )
				&& [] === array_filter( $prop, static fn( $p ): bool => ! YSElementorDataSources::object_prop_ok( (string) $p, true ) );
			return $ok ? true : $e_json( [ $d['code'], $get['custom_object_prop'] ?? null, $ctx, $prop ] );
		}
	);
	$e_try(
		'[14] 設定鍵規則不看標籤名稱：任何標籤的 custom_object_prop、custom_key、rel_*_var 都不開放；object_context 只收目前物件情境、rel_*_from 只收目前物件',
		static function () use ( $e_json ) {
			$denied = YSElementorDynamic::denied_settings( 'ysmcp03-any' );
			$got    = [
				'denied' => array_values( array_intersect( [ 'custom_object_prop', 'custom_key', 'rel_object_var', 'rel_parent_var', 'rel_child_var' ], array_keys( $denied ) ) ),
				'ctx'    => YSElementorDynamic::option_allow( 'ysmcp03-any', 'object_context' ),
				'from'   => YSElementorDynamic::option_allow( 'ysmcp03-any', 'rel_object_from' ),
			];
			return 5 === count( $got['denied'] ) && YSElementorDataSources::CONTEXTS === $got['ctx'] && [ 'current_object', 'wp_object' ] === $got['from'] ? true : $e_json( $got );
		}
	);
	$e_try(
		'[14] 不開放的標籤的子類別（繼承 Pro 短碼標籤、換名稱註冊在開放群組）→ dynamic_tag_denied、沒有寫入；dynamic-tags-list 列為不開放、原因寫繼承',
		static function () use ( $e14reject, $e_call, $e_json, &$e_sub_tag ) {
			if ( ! class_exists( '\ElementorPro\Modules\DynamicTags\Tags\Shortcode' ) ) {
				return [ 'skip' => '沒有 Elementor Pro 的短碼標籤可以繼承' ];
			}
			// 只在這個程序存在的匿名子類別（換名稱，群組沿用 Pro 短碼標籤的開放群組）。
			$e_sub_tag = new class() extends \ElementorPro\Modules\DynamicTags\Tags\Shortcode {
				/** 標籤名稱。 */
				public function get_name() {
					return 'ysmcp03-140e-sub';
				}
			};
			\Elementor\Plugin::$instance->dynamic_tags->register( $e_sub_tag );
			$r    = $e14reject( 'e14h1', 'title', 'ysmcp03-140e-sub', [ 'shortcode' => 'ysmcp03' ], [ 'dynamic_tag_denied' ] );
			$list = $e_call( 'dynamic-tags-list', [ 'tag' => 'ysmcp03-140e-sub' ] );
			$why  = (string) ( $list['data']['reason'] ?? '' );
			return true === $r && false === ( $list['data']['allowed'] ?? null ) && false !== strpos( $why, 'shortcode' ) ? true : $e_json( [ $r, $list['data']['allowed'] ?? null, $why ] );
		}
	);
	$e_try(
		'[14] 站上原本開放的標籤不會因為繼承規則變成不開放（只有測具註冊的子類別被擋）',
		static function () use ( $e_json ) {
			$newly = [];
			foreach ( YSElementorDynamic::tags() as $name => $tag ) {
				if ( '' === YSElementorDynamic::denied_reason( (string) $name, YSElementorDynamic::group_of( $tag ) ) && '' !== YSElementorDynamic::tag_denied_reason( (string) $name, $tag ) ) {
					$newly[] = (string) $name;
				}
			}
			return [] === array_diff( $newly, [ 'ysmcp03-140e-sub' ] ) ? true : $e_json( $newly );
		}
	);
	$e_try(
		'[14] Query Builder 計算標籤的屬性像秘密（post_password）→ dynamic_field_denied、沒有寫入',
		static function () use ( $e14reject, $e_has_tag ) {
			if ( ! $e_has_tag( 'jet-query-calculations' ) ) {
				return [ 'skip' => '站上沒有 jet-query-calculations' ];
			}
			return $e14reject( 'e14h1', 'title', 'jet-query-calculations', [ 'query_property' => 'post_password' ], [ 'dynamic_field_denied' ] );
		}
	);
	$e_try(
		'[14] JetEngine 關聯標籤：rel_object_from=current_user（目前登入者的關聯）→ dynamic_setting_invalid；rel_object_var（網址參數、物件變數）→ dynamic_setting_denied；都沒有寫入',
		static function () use ( $e14reject, $e_has_tag, $e_json ) {
			$name = $e_has_tag( 'jet-engine-related-items-count' ) ? 'jet-engine-related-items-count' : ( $e_has_tag( 'jet-engine-related-items' ) ? 'jet-engine-related-items' : '' );
			if ( '' === $name ) {
				return [ 'skip' => '站上沒有 JetEngine 關聯標籤（沒有啟用關聯）' ];
			}
			$a = $e14reject( 'e14h1', 'title', $name, [ 'rel_object_from' => 'current_user' ], [ 'dynamic_setting_invalid' ] );
			$b = $e14reject( 'e14h1', 'title', $name, [ 'rel_object_var' => 'ysmcp03_id' ], [ 'dynamic_setting_denied' ] );
			return true === $a && true === $b ? true : $e_json( [ $name, $a, $b ] );
		}
	);

	// jet-repeater-field-data：repeater 不能是使用者 meta box 的、子欄位要存在、不像個資。
	$e_rep = $e_has_jet && $e_has_tag( 'jet-repeater-field-data' );
	foreach (
		[
			[ '使用者 meta box 的 repeater', [ 'context' => 'repeater_field', 'repeater_field' => 'ysmcp03_140e_urep', 'repeater_subfield' => 'ysmcp03_140e_usub' ], [ 'dynamic_field_not_found', 'dynamic_field_denied' ] ],
			[ '子欄位像個資（信箱）', [ 'context' => 'repeater_field', 'repeater_field' => 'ysmcp03_140e_rep', 'repeater_subfield' => 'ysmcp03_140e_remail' ], [ 'dynamic_field_denied' ] ],
			[ 'repeater 沒有這個子欄位', [ 'context' => 'repeater_field', 'repeater_field' => 'ysmcp03_140e_rep', 'repeater_subfield' => 'ysmcp03_140e_nope' ], [ 'dynamic_field_not_found' ] ],
			[ '目前 repeater 項目、子欄位像秘密', [ 'context' => 'repeater_item', 'repeater_subfield' => 'ysmcp03_api_key' ], [ 'dynamic_field_denied' ] ],
			[ '目前 repeater 項目、站上開放的 repeater 都沒有這個子欄位', [ 'context' => 'repeater_item', 'repeater_subfield' => 'ysmcp03_140e_nope' ], [ 'dynamic_field_not_found' ] ],
			[ '目前 repeater 項目、子欄位只在使用者 repeater 裡', [ 'context' => 'repeater_item', 'repeater_subfield' => 'ysmcp03_140e_usub' ], [ 'dynamic_field_not_found' ] ],
			[ 'context 是 repeater_field 卻沒給 repeater_field', [ 'context' => 'repeater_field', 'repeater_subfield' => 'ysmcp03_140e_sub' ], [ 'dynamic_field_required' ] ],
		] as [ $e_l, $e_s, $e_codes ]
	) {
		$e_try(
			'[14] jet-repeater-field-data 拒絕：' . $e_l . ' → ' . implode( '／', $e_codes ) . '、沒有寫入',
			static function () use ( $e14reject, $e_rep, $e_s, $e_codes ) {
				return $e_rep ? $e14reject( 'e14h1', 'title', 'jet-repeater-field-data', $e_s, $e_codes ) : [ 'skip' => '沒有 JetEngine 或 jet-repeater-field-data' ];
			}
		);
	}
	$e_try(
		'[14] jet-repeater-field-data 開放：文章 repeater 的子欄位、目前 repeater 項目的已知子欄位（含巢狀的）與 _index；巢狀路徑（選單有時）',
		static function () use ( $e14accept, $e_rep, $e14opt, $e_json ) {
			if ( ! $e_rep ) {
				return [ 'skip' => '沒有 JetEngine 或 jet-repeater-field-data' ];
			}
			$out = [
				'field' => $e14accept( 'e14h1', 'title', 'jet-repeater-field-data', [ 'context' => 'repeater_field', 'repeater_field' => 'ysmcp03_140e_rep', 'repeater_subfield' => 'ysmcp03_140e_sub' ] ),
				'item'  => $e14accept( 'e14h1', 'title', 'jet-repeater-field-data', [ 'context' => 'repeater_item', 'repeater_subfield' => 'ysmcp03_140e_deep' ] ),
				'index' => $e14accept( 'e14h1', 'title', 'jet-repeater-field-data', [ 'context' => 'repeater_item', 'repeater_subfield' => '_index' ] ),
			];
			if ( in_array( 'ysmcp03_140e_rep.ysmcp03_140e_inner', $e14opt( 'jet-repeater-field-data', 'repeater_field' ), true ) ) {
				$out['nested'] = $e14accept( 'e14h1', 'title', 'jet-repeater-field-data', [ 'context' => 'nth_repeater_item', 'repeater_field' => 'ysmcp03_140e_rep.ysmcp03_140e_inner', 'repeater_subfield' => 'ysmcp03_140e_deep' ] );
			}
			return [] === array_filter( $out, static fn( $v ): bool => true !== $v ) ? true : $e_json( $out );
		}
	);
	$e_try(
		'[14] Dynamic Field 的「目前 repeater 項目」來源：子欄位要存在（跟標籤同一套）；已知的子欄位通過',
		static function () use ( $e_json, $e_has_jet ) {
			if ( ! $e_has_jet || ! YSElementorRules::widget_type( 'jet-listing-dynamic-field' ) ) {
				return [ 'skip' => '沒有 JetEngine Dynamic Field' ];
			}
			$bad = YSElementorDataSources::check( 'jet-listing-dynamic-field', [ 'dynamic_field_source' => 'repeater_field', 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_nope' ], 'r1' );
			$ok  = YSElementorDataSources::check( 'jet-listing-dynamic-field', [ 'dynamic_field_source' => 'repeater_field', 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_sub' ], 'r2' );
			return 'datasource_field_not_found' === ( $bad[0]['code'] ?? '' ) && [] === $ok ? true : $e_json( [ $bad, $ok ] );
		}
	);

	// ACF：使用者群組的欄位、像個資的欄位，標籤與 JetEngine 元件同一套。
	$e_try(
		'[14] ACF 使用者群組（位置規則 user_form）的欄位綁 acf-text → dynamic_field_denied、沒有寫入',
		static function () use ( $e14reject, $e_has_acf, $e_has_tag ) {
			if ( ! $e_has_acf || ! $e_has_tag( 'acf-text' ) ) {
				return [ 'skip' => '沒有 ACF 或 Elementor Pro 的 ACF 標籤' ];
			}
			return $e14reject( 'e14h1', 'title', 'acf-text', [ 'key' => 'field_ysmcp03_140e_ubio:ysmcp03_140e_ubio' ], [ 'dynamic_field_denied' ] );
		}
	);
	$e_try(
		'[14] ACF 欄位名稱像個資（phone）綁 acf-text → dynamic_field_denied、沒有寫入（跟 meta 鍵同一個標準）',
		static function () use ( $e14reject, $e_has_acf, $e_has_tag ) {
			if ( ! $e_has_acf || ! $e_has_tag( 'acf-text' ) ) {
				return [ 'skip' => '沒有 ACF 或 Elementor Pro 的 ACF 標籤' ];
			}
			return $e14reject( 'e14h1', 'title', 'acf-text', [ 'key' => 'field_ysmcp03_140e_phone:ysmcp03_140e_phone' ], [ 'dynamic_field_denied' ] );
		}
	);
	$e_try(
		'[14] 標籤明細 acf-text 的 choices 不列使用者群組與像個資的欄位；JetEngine Dynamic Field 選使用者群組的 ACF 欄位 → datasource_field_denied（選單沒有時 not_found）',
		static function () use ( $e_call, $e_json, $e_has_acf, $e_has_tag ) {
			if ( ! $e_has_acf || ! $e_has_tag( 'acf-text' ) ) {
				return [ 'skip' => '沒有 ACF 或 Elementor Pro 的 ACF 標籤' ];
			}
			$d  = $e_call( 'dynamic-tags-list', [ 'tag' => 'acf-text' ] );
			$cv = [];
			foreach ( (array) ( $d['data']['settings'] ?? [] ) as $s ) {
				if ( 'key' === ( $s['name'] ?? '' ) ) {
					$cv = array_column( (array) ( $s['choices'] ?? [] ), 'value' );
				}
			}
			$list_ok = ! in_array( 'field_ysmcp03_140e_ubio:ysmcp03_140e_ubio', $cv, true ) && ! in_array( 'field_ysmcp03_140e_phone:ysmcp03_140e_phone', $cv, true ) && in_array( 'field_ysmcp03_140e_text:ysmcp03_140e_text', $cv, true );
			$jet     = [];
			if ( YSElementorRules::widget_type( 'jet-listing-dynamic-field' ) ) {
				$jet = YSElementorDataSources::check( 'jet-listing-dynamic-field', [ 'dynamic_field_source' => 'acf_field_groups', 'acf_field_key' => 'field_ysmcp03_140e_ubio::ysmcp03_140e_ubio' ], 'a1' );
			}
			$jet_ok = ! YSElementorRules::widget_type( 'jet-listing-dynamic-field' ) || in_array( $jet[0]['code'] ?? '', [ 'datasource_field_denied', 'datasource_field_not_found' ], true );
			return $list_ok && $jet_ok ? true : $e_json( [ $cv, $jet ] );
		}
	);

	// 選項頁：綁定帳號沒有選項頁要的能力（ysmcp03_140e_cap）就不能綁。
	$e_jop = null !== $e_op_mgr && $e_has_tag( 'jet-options-page' ) && in_array( 'ysmcp03-140e-op::ysmcp03_140e_opt', $e14opt( 'jet-options-page', 'option_field' ), true );
	$e_try(
		'[14] JetEngine 選項頁欄位：綁定帳號沒有選項頁的能力 → jet-options-page dynamic_field_denied、沒有寫入；給了能力就寫得進去',
		static function () use ( $e14reject, $e14accept, $e_jop, $e_json ) {
			if ( ! $e_jop ) {
				return [ 'skip' => '沒有 JetEngine 選項頁或 jet-options-page 標籤' ];
			}
			$no    = $e14reject( 'e14h1', 'title', 'jet-options-page', [ 'option_field' => 'ysmcp03-140e-op::ysmcp03_140e_opt' ], [ 'dynamic_field_denied' ] );
			$grant = static function ( array $all ): array {
				$all['ysmcp03_140e_cap'] = true;
				return $all;
			};
			add_filter( 'user_has_cap', $grant );
			try {
				$yes = $e14accept( 'e14h1', 'title', 'jet-options-page', [ 'option_field' => 'ysmcp03-140e-op::ysmcp03_140e_opt' ] );
			} finally {
				remove_filter( 'user_has_cap', $grant );
			}
			return true === $no && true === $yes ? true : $e_json( [ $no, $yes ] );
		}
	);
	$e_try(
		'[14] JetEngine 選項頁欄位：Dynamic Field 的 dynamic_field_option 沒權限 → datasource_field_denied；dynamic-tags-list 不列沒權限的選項頁欄位',
		static function () use ( $e_call, $e_json, $e_jop ) {
			if ( ! $e_jop || ! YSElementorRules::widget_type( 'jet-listing-dynamic-field' ) ) {
				return [ 'skip' => '沒有 JetEngine 選項頁或 Dynamic Field' ];
			}
			$e  = YSElementorDataSources::check( 'jet-listing-dynamic-field', [ 'dynamic_field_source' => 'options_page', 'dynamic_field_option' => 'ysmcp03-140e-op::ysmcp03_140e_opt' ], 'o1' );
			$d  = $e_call( 'dynamic-tags-list', [ 'tag' => 'jet-options-page' ] );
			$cv = [];
			foreach ( (array) ( $d['data']['settings'] ?? [] ) as $s ) {
				if ( 'option_field' === ( $s['name'] ?? '' ) ) {
					$cv = array_column( (array) ( $s['choices'] ?? [] ), 'value' );
				}
			}
			return 'datasource_field_denied' === ( $e[0]['code'] ?? '' ) && ! in_array( 'ysmcp03-140e-op::ysmcp03_140e_opt', $cv, true ) ? true : $e_json( [ $e, $cv ] );
		}
	);
	$e_try(
		'[14] ACF 選項頁欄位（options:）沒權限 → 拒收',
		static function () {
			return [ 'skip' => function_exists( 'acf_add_options_page' ) ? '這個測具沒有註冊 ACF 選項頁（測試站是 ACF PRO 時再補）' : '測試站的 ACF 沒有選項頁（要 ACF PRO）；規則由 YSElementorFieldAccess::acf_options 檢查' ];
		}
	);

	// 型別：該是純量的資料來源設定給陣列（檢查拿到空字串，JetEngine 照原值用）。
	if ( YSElementorRules::widget_type( 'jet-listing-grid' ) && YSElementorRules::widget_type( 'jet-listing-dynamic-field' ) ) {
		foreach (
			[
				[ 'Listing Grid hide_widget_if 給陣列（JetEngine 會 call_user_func）', 'jet-listing-grid', [ 'hide_widget_if' => [ 'ysmcp03_140e_cls', 'run' ] ], 'hide_widget_if' ],
				[ 'Listing Grid custom_query_id 給陣列', 'jet-listing-grid', [ 'custom_query' => 'yes', 'custom_query_id' => [ '1' ] ], 'custom_query_id' ],
				[ 'Listing Grid lisitng_id 給陣列', 'jet-listing-grid', [ 'lisitng_id' => [ '1' ] ], 'lisitng_id' ],
				[ 'Listing Grid posts_query 給字串', 'jet-listing-grid', [ 'posts_query' => 'ysmcp03' ], 'posts_query' ],
				[ 'Listing Grid posts_query 項目不是物件', 'jet-listing-grid', [ 'posts_query' => [ 'ysmcp03' ] ], 'posts_query[0]' ],
				[ 'Listing Grid posts_query 網址參數值給陣列', 'jet-listing-grid', [ 'posts_query' => [ [ '_id' => 'q1', 'type' => 'meta_query', 'meta_query_request_val' => [ 'ysmcp03_r' ] ] ] ], 'posts_query[0].meta_query_request_val' ],
				[ 'Dynamic Field dynamic_field_post_object 給陣列', 'jet-listing-dynamic-field', [ 'dynamic_field_post_object' => [ 'user_email' ] ], 'dynamic_field_post_object' ],
				[ 'Dynamic Field dynamic_field_post_meta_custom 給陣列', 'jet-listing-dynamic-field', [ 'dynamic_field_source' => 'object', 'dynamic_field_post_meta_custom' => [ 'delete' ] ], 'dynamic_field_post_meta_custom' ],
				[ 'Dynamic Field filter_callback 給陣列', 'jet-listing-dynamic-field', [ 'dynamic_field_filter' => 'yes', 'filter_callback' => [ 'do_shortcode' ] ], 'filter_callback' ],
				[ 'Dynamic Link dynamic_link_source 給陣列', 'jet-listing-dynamic-link', [ 'dynamic_link_source' => [ 'delete_post_link' ] ], 'dynamic_link_source' ],
			] as [ $e_l, $e_w, $e_s, $e_path ]
		) {
			$e_try(
				'[14] 型別：' . $e_l . ' → datasource_invalid（' . $e_path . '）',
				static function () use ( $e_json, $e_w, $e_s, $e_path ) {
					$errors = YSElementorDataSources::check( $e_w, $e_s, 't1' );
					$hit    = array_values( array_filter( $errors, static fn( array $x ): bool => 'datasource_invalid' === ( $x['code'] ?? '' ) && $e_path === ( $x['path'] ?? '' ) ) );
					return [] !== $hit ? true : $e_json( $errors );
				}
			);
		}
		$e_try(
			'[14] 型別：清單型（post_status、custom_post_types、Post Info 分類法）給字串陣列照樣通過',
			static function () use ( $e_json ) {
				$a = YSElementorDataSources::check( 'jet-listing-grid', [ 'post_status' => [ 'publish' ], 'use_custom_post_types' => 'yes', 'custom_post_types' => [ 'page', 'post' ] ], 't2' );
				$b = YSElementorRules::widget_type( 'post-info' ) ? YSElementorDataSources::check( 'post-info', [ 'icon_list' => [ [ '_id' => 'p1', 'type' => 'terms', 'taxonomy' => [ 'category' ] ] ] ], 't3' ) : [];
				return [] === $a && [] === $b ? true : $e_json( [ $a, $b ] );
			}
		);
		$e_try(
			'[14] insert Listing Grid、hide_widget_if 給陣列 → datasource_invalid、頁面沒動（舊版會寫進去，前台 JetEngine 會 call_user_func）',
			static function () use ( $e_call, $e_lock, $e_raw, $e_json, $e14p, $e14parent, $e_list ) {
				$before = $e_raw( $e14p );
				$s      = [ 'hide_widget_if' => [ 'ysmcp03_140e_cls', 'run' ] ] + ( $e_list > 0 ? [ 'lisitng_id' => (string) $e_list ] : [] );
				$r      = $e_call( 'element-insert', [ 'post_id' => $e14p, 'parent_id' => $e14parent, 'element' => [ 'elType' => 'widget', 'widgetType' => 'jet-listing-grid', 'settings' => $s ] ] + $e_lock( $e14p ) );
				$same   = $before === $e_raw( $e14p );
				return $r['error'] && 'datasource_invalid' === $r['code'] && $same ? true : $e_json( [ 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
			}
		);
	} else {
		$e_skipped( '[14] 型別檢查', '站上沒有 JetEngine 的 Listing Grid／Dynamic Field' );
	}

	// listing 範本列的文章類型、分類法要公開（跟 custom_post_types 同一套）；選項頁 repeater 要有權限。
	if ( YSElementorRules::widget_type( 'jet-listing-grid' ) && post_type_exists( 'jet-engine' ) ) {
		$e_lhid = $e_new_post( [ 'post_title' => 'ysmcp03-140e listing 不公開類型', 'post_type' => 'jet-engine', 'post_status' => 'publish' ] );
		update_post_meta( $e_lhid, '_elementor_page_settings', [ 'listing_source' => 'posts', 'listing_post_type' => 'ysmcp03_140e_hidden' ] );
		$e_ltax = $e_new_post( [ 'post_title' => 'ysmcp03-140e listing 不公開分類法', 'post_type' => 'jet-engine', 'post_status' => 'publish' ] );
		update_post_meta( $e_ltax, '_elementor_page_settings', [ 'listing_source' => 'terms', 'listing_tax' => 'ysmcp03_140e_tax' ] );
		$e_ldat = $e_new_post( [ 'post_title' => 'ysmcp03-140e listing 舊格式不公開類型', 'post_type' => 'jet-engine', 'post_status' => 'publish' ] );
		update_post_meta( $e_ldat, '_listing_data', [ 'source' => 'posts', 'post_type' => 'ysmcp03_140e_hidden', 'tax' => '' ] );
		$e_lops = $e_new_post( [ 'post_title' => 'ysmcp03-140e listing 選項頁 repeater', 'post_type' => 'jet-engine', 'post_status' => 'publish' ] );
		update_post_meta( $e_lops, '_elementor_page_settings', [ 'listing_source' => 'repeater', 'listing_post_type' => 'page', 'repeater_source' => 'jet_engine_options', 'repeater_option' => 'ysmcp03-140e-op::ysmcp03_140e_opt' ] );
		foreach (
			[
				[ '列不公開的文章類型', $e_lhid, 'datasource_denied' ],
				[ '列不公開的分類法', $e_ltax, 'datasource_denied' ],
				[ '列不公開的文章類型（舊格式 _listing_data）', $e_ldat, 'datasource_denied' ],
				[ '列沒權限的選項頁 repeater', $e_lops, 'datasource_field_denied' ],
			] as [ $e_l, $e_lid, $e_code ]
		) {
			$e_try(
				'[14] Listing Grid 的 listing 範本' . $e_l . ' → ' . $e_code . '（lisitng_id）',
				static function () use ( $e_json, $e_lid, $e_code, $e_op_mgr ) {
					if ( 'datasource_field_denied' === $e_code && null === $e_op_mgr ) {
						return [ 'skip' => '沒有 JetEngine 選項頁' ];
					}
					$errors = YSElementorDataSources::check( 'jet-listing-grid', [ 'lisitng_id' => (string) $e_lid ], 'l1' );
					return $e_code === ( $errors[0]['code'] ?? '' ) && 'lisitng_id' === ( $errors[0]['path'] ?? '' ) ? true : $e_json( $errors );
				}
			);
		}
		$e_try(
			'[14] insert Listing Grid 用列不公開文章類型的 listing 範本 → datasource_denied、頁面沒動（舊版會寫進去）；列公開類型的範本照樣通過',
			static function () use ( $e_call, $e_lock, $e_raw, $e_json, $e14p, $e14parent, $e_lhid, $e_list ) {
				$before = $e_raw( $e14p );
				$r      = $e_call( 'element-insert', [ 'post_id' => $e14p, 'parent_id' => $e14parent, 'element' => [ 'elType' => 'widget', 'widgetType' => 'jet-listing-grid', 'settings' => [ 'lisitng_id' => (string) $e_lhid ] ] ] + $e_lock( $e14p ) );
				$same   = $before === $e_raw( $e14p );
				$open   = $e_list > 0 ? YSElementorDataSources::check( 'jet-listing-grid', [ 'lisitng_id' => (string) $e_list ], 'l2' ) : [];
				return $r['error'] && 'datasource_denied' === $r['code'] && $same && [] === $open ? true : $e_json( [ 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ), $open ] );
			}
		);
	} else {
		$e_skipped( '[14] listing 範本公開', '站上沒有 JetEngine 的 Listing Grid' );
	}

	// ═══════════════ 15. 發版前最後審查：會讀資料的短代碼、Calendar／Maps、商品查詢、草稿範本、巨集設定、關聯 meta、repeater 同名、ACF 子類別與 user_role、頁面設定 ═══════════════
	$e_use( $e_all( 'auto' ) );
	// 讓綁定帳號（管理員）不能編輯某一篇（模擬權限較低的帳號；只影響那一篇）。
	$e15deny = static function ( int $pid ): \Closure {
		return static function ( $caps, $cap, $user_id, $args ) use ( $pid ) {
			return in_array( $cap, [ 'edit_post', 'edit_page' ], true ) && $pid === (int) ( $args[0] ?? 0 ) ? [ 'do_not_allow' ] : $caps;
		};
	};
	$e15draft = $e_new_post( [ 'post_title' => 'ysmcp03-140e 草稿範本' ] );
	$e15pub   = $e_new_post( [ 'post_title' => 'ysmcp03-140e 已發布範本', 'post_status' => 'publish' ] );
	$e15bad   = [
		'jet_engine meta_field'    => '<p>[jet_engine component="meta_field" post_id="1" field="ysmcp03_x"]</p>',
		'jet_engine option'        => '<p>[jet_engine component="option" field="ysmcp03-140e-op::ysmcp03_140e_opt"]</p>',
		'jet_engine_data'          => '<p>[jet_engine_data dynamic_field_source="object" object_context="current_user" dynamic_field_post_object="user_email"]</p>',
		'jet_engine_condition'     => '<p>[jet_engine_condition jedv_field="ysmcp03_x"]ysmcp03[/jet_engine_condition]</p>',
		'acf option'               => '<p>[acf field="ysmcp03_x" post_id="option"]</p>',
		'elementor-element'        => '<p>[elementor-element k="ysmcp03" data="e30="]</p>',
		'[jet-engine 連字號'        => '<p>[jet-engine component="meta_field" post_id="1" field="ysmcp03_x"]</p>',
		'區塊屬性 JSON 跳脫 [' => '<!-- wp:ysmcp03/x {"text":"[acf field="ysmcp03_x" post_id="user_1"]"} /-->',
		'elementor-tag 網址編碼'    => '<p>[elementor-tag id="a1" name="shortcode" settings="' . rawurlencode( '{"shortcode":"[jet_engine component=\"meta_field\" post_id=\"1\" field=\"ysmcp03_x\"]"}' ) . '"]</p>',
	];
	$e_try(
		'[15] E1 共用內容檢查（YSHtmlGuard::check_document：文章、區塊、GreenShift、YS CART 描述共用）：jet_engine（meta_field、option）、jet_engine_data、jet_engine_condition、acf、elementor-element、[jet-engine 連字號、區塊屬性 JSON 跳脫、elementor-tag 網址編碼 → ys_mcp_data_shortcode',
		static function () use ( $e_json, $e15bad ) {
			$miss = [];
			foreach ( $e15bad as $label => $html ) {
				$r = YSHtmlGuard::check_document( $html, '', 'content', true );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() ) {
					$miss[ $label ] = is_wp_error( $r ) ? $r->get_error_code() : $r;
				}
			}
			return [] === $miss ? true : $e_json( $miss );
		}
	);
	$e_try(
		'[15] E1 照收：實體寫法 &#x5B;jet_engine …]、已發布的 elementor-template、別的短代碼；舊內容本來就有的照收並警告，再加新的就拒收；網站用 ys_mcp_data_shortcodes 加的也擋',
		static function () use ( $e_json, $e15pub ) {
			$old = '<p>舊的 [acf field="ysmcp03_x" post_id="option"]</p>';
			$out = [
				'escaped' => YSHtmlGuard::check_document( '<p>&#x5B;jet_engine component="meta_field" post_id="1" field="ysmcp03_x"]</p>', '', 'content' ),
				'tpl'     => YSHtmlGuard::check_document( '<p>[elementor-template id="' . $e15pub . '"]</p>', '', 'content' ),
				'other'   => YSHtmlGuard::check_document( '<p>[ysmcp03_140e_sc] [gallery ids="1,2"]</p>', '', 'content' ),
				'legacy'  => YSHtmlGuard::check_document( $old . '<p>ysmcp03 新段落</p>', $old, 'content' ),
				'more'    => YSHtmlGuard::check_document( $old . '<p>[jet_engine_data dynamic_field_source="meta"]</p>', $old, 'content' ),
			];
			$add = static fn(): array => [ 'ysmcp03_140e_sc' => 'ysmcp03 測試' ];
			add_filter( YSShortcodeGuard::FILTER, $add );
			try {
				$out['filter'] = YSHtmlGuard::check_document( '<p>[ysmcp03_140e_sc]</p>', '', 'content' );
			} finally {
				remove_filter( YSShortcodeGuard::FILTER, $add );
			}
			$legacy = is_array( $out['legacy'] ) ? implode( ' ', $out['legacy'] ) : '';
			$ok     = [] === $out['escaped'] && [] === $out['tpl'] && [] === $out['other'] && false !== strpos( $legacy, '既有內容含會讀資料的短代碼' )
				&& is_wp_error( $out['more'] ) && YSShortcodeGuard::CODE === $out['more']->get_error_code()
				&& is_wp_error( $out['filter'] ) && YSShortcodeGuard::CODE === $out['filter']->get_error_code();
			return $ok ? true : $e_json( array_map( static fn( $x ) => is_wp_error( $x ) ? $x->get_error_code() : $x, $out ) );
		}
	);
	$e_try(
		'[15] E1 elementor-template：草稿而且綁定帳號不能編輯 → ys_mcp_data_shortcode；能編輯（管理員）照收；id 不是數字 → 拒收',
		static function () use ( $e_json, $e15draft, $e15deny ) {
			$html = '<p>[elementor-template id="' . $e15draft . '"]</p>';
			$can  = YSHtmlGuard::check_document( $html, '', 'content' );
			$deny = $e15deny( $e15draft );
			add_filter( 'map_meta_cap', $deny, 10, 4 );
			try {
				$cannot = YSHtmlGuard::check_document( $html, '', 'content' );
			} finally {
				remove_filter( 'map_meta_cap', $deny, 10 );
			}
			$nan = YSHtmlGuard::check_document( '<p>[elementor-template id="ysmcp03"]</p>', '', 'content' );
			return [] === $can && is_wp_error( $cannot ) && YSShortcodeGuard::CODE === $cannot->get_error_code() && is_wp_error( $nan )
				? true : $e_json( [ $can, is_wp_error( $cannot ) ? $cannot->get_error_code() : $cannot, is_wp_error( $nan ) ? $nan->get_error_code() : $nan ] );
		}
	);
	$e_try(
		'[15] E1 post-create：內容（短代碼區塊）寫 [jet_engine component="meta_field" post_id field] → ys_mcp_data_shortcode、沒有建立文章（舊版會建立）',
		static function () use ( $e_json, &$e_posts, $wpdb ) {
			$title = 'ysmcp03-140e 短代碼文章';
			$r     = YSPostTools::create_post( [ 'post_type' => 'page', 'title' => $title, 'content' => "<!-- wp:shortcode -->\n[jet_engine component=\"meta_field\" post_id=\"1\" field=\"ysmcp03_x\"]\n<!-- /wp:shortcode -->" ] );
			$made  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", $title ) ) ); // phpcs:ignore WordPress.DB
			foreach ( $made as $id ) {
				$e_posts[] = $id; // 舊版建立了也要清掉。
			}
			return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && [] === $made ? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'created', $made ] );
		}
	);
	$e15old    = "<!-- wp:paragraph -->\n<p>舊的 [acf field=\"ysmcp03_x\" post_id=\"option\"]</p>\n<!-- /wp:paragraph -->";
	$e15legacy = $e_new_post( [ 'post_title' => 'ysmcp03-140e 舊短代碼文章', 'post_content' => $e15old ] );
	$e_try(
		'[15] E1 post-update：內容本來就有的照收並警告（加別的段落）；再加新的 jet_engine_data → ys_mcp_data_shortcode、內容沒動',
		static function () use ( $e_json, $e15legacy, $e15old ) {
			$para = "<!-- wp:paragraph -->\n<p>ysmcp03 新段落</p>\n<!-- /wp:paragraph -->";
			$a    = YSPostTools::update_post( [ 'post_id' => $e15legacy, 'content' => $e15old . "\n\n" . $para ] );
			clean_post_cache( $e15legacy );
			$mid  = (string) get_post_field( 'post_content', $e15legacy );
			$bad  = "<!-- wp:paragraph -->\n<p>[jet_engine_data dynamic_field_source=\"object\" object_context=\"current_user\" dynamic_field_post_object=\"user_email\"]</p>\n<!-- /wp:paragraph -->";
			$b    = YSPostTools::update_post( [ 'post_id' => $e15legacy, 'content' => $mid . "\n\n" . $bad ] );
			clean_post_cache( $e15legacy );
			$end  = (string) get_post_field( 'post_content', $e15legacy );
			$warn = is_array( $a ) ? implode( ' ', (array) ( $a['warnings'] ?? [] ) ) : '';
			return is_array( $a ) && false !== strpos( $warn, '既有內容含會讀資料的短代碼' ) && false !== strpos( $mid, 'ysmcp03 新段落' )
				&& is_wp_error( $b ) && YSShortcodeGuard::CODE === $b->get_error_code() && $end === $mid
				? true : $e_json( [ is_wp_error( $a ) ? $a->get_error_code() . '：' . $a->get_error_message() : $warn, is_wp_error( $b ) ? $b->get_error_code() : 'written', $end === $mid ] );
		}
	);
	$e_try(
		'[15] E1／E10 post-meta-update 寫 Elementor 自己的 meta（_elementor_page_settings、大小寫與前後空白變化）→ ys_mcp_meta_builder_owned、沒有寫入；rest-request 的參數任何深度、不分大小寫都找得到',
		static function () use ( $e_json, $e_page ) {
			wp_cache_delete( $e_page, 'post_meta' );
			$before = get_post_meta( $e_page, '_elementor_page_settings', true );
			$a      = YSPostMetaTools::update_meta( [ 'post_id' => $e_page, 'meta' => [ '_elementor_page_settings' => [ 'ysmcp03' => '[ysmcp03_140e_sc]' ] ] ] );
			$b      = YSPostMetaTools::update_meta( [ 'post_id' => $e_page, 'meta' => [ ' _Elementor_Data' => '[]' ] ] );
			wp_cache_delete( $e_page, 'post_meta' );
			$after = get_post_meta( $e_page, '_elementor_page_settings', true );
			$rest  = YSRestTools::internal_meta( [ 'requests' => [ [ 'body' => [ 'meta' => [ '_Elementor_Page_Settings' => [] ] ] ] ] ], 0, '_elementor_' );
			$none  = YSRestTools::internal_meta( [ 'meta' => [ 'ysmcp03_x' => '1' ] ], 0, '_elementor_' );
			return is_wp_error( $a ) && 'ys_mcp_meta_builder_owned' === $a->get_error_code() && is_wp_error( $b ) && 'ys_mcp_meta_builder_owned' === $b->get_error_code()
				&& $before === $after && '_Elementor_Page_Settings' === $rest && '' === $none
				? true : $e_json( [ is_wp_error( $a ) ? $a->get_error_code() : $a, is_wp_error( $b ) ? $b->get_error_code() : $b, $before === $after, $rest, $none ] );
		}
	);

	// E1：Elementor 元件的設定（任何元件、任何字串）。MCP 工具送，確認沒有寫入。屬性不加引號（避開文字設定的引號規則，只看短代碼規則）。
	$e15ins = static function ( array $element ) use ( $e_call, $e_lock, $e_raw, $e14p, $e14parent ): array {
		$before = $e_raw( $e14p );
		$r      = $e_call( 'element-insert', [ 'post_id' => $e14p, 'parent_id' => $e14parent, 'element' => $element ] + $e_lock( $e14p ) );
		return [ $r, $before === $e_raw( $e14p ) ];
	};
	$e15w = static fn( string $type, array $settings ): array => [ 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings ];
	foreach (
		[
			[ '文字編輯器 editor 寫 jet_engine_data（目前登入者的 Email）', 'text-editor', [ 'editor' => '<p>[jet_engine_data dynamic_field_source=object object_context=current_user dynamic_field_post_object=user_email]</p>' ] ],
			[ '文字編輯器 editor 寫連字號 [jet-engine component=option]', 'text-editor', [ 'editor' => '<p>[jet-engine component=option field=ysmcp03-140e-op::ysmcp03_140e_opt]</p>' ] ],
			[ '短代碼元件 shortcode 寫 acf post_id=option', 'shortcode', [ 'shortcode' => '[acf field=ysmcp03_x post_id=option]' ] ],
			[ '按鈕文字寫 jet_engine meta_field', 'button', [ 'text' => '[jet_engine component=meta_field post_id=1 field=ysmcp03_x]' ] ],
		] as [ $e_l, $e_type, $e_s ]
	) {
		$e_try(
			'[15] E1 element-insert ' . $e_l . ' → ys_mcp_data_shortcode、頁面沒動（舊版會寫進去）',
			static function () use ( $e15ins, $e15w, $e_type, $e_s, $e_json ) {
				if ( ! YSElementorRules::widget_type( $e_type ) ) {
					return [ 'skip' => '站上沒有元件 ' . $e_type ];
				}
				[ $r, $same ] = $e15ins( $e15w( $e_type, $e_s ) );
				return $r['error'] && YSShortcodeGuard::CODE === $r['code'] && $same ? true : $e_json( [ 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
			}
		);
	}
	$e_try(
		'[15] E1 element-set-content 標題寫 [jet_engine component=meta_field …] → ys_mcp_data_shortcode、頁面沒動；elementor-template 指向綁定帳號不能編輯的草稿也擋',
		static function () use ( $e_call, $e_lock, $e_raw, $e_json, $e14p, $e15draft, $e15deny ) {
			$before = $e_raw( $e14p );
			$a      = $e_call( 'element-set-content', [ 'post_id' => $e14p, 'element_id' => 'e14h1', 'settings' => [ 'title' => 'ysmcp03 [jet_engine component=meta_field post_id=1 field=ysmcp03_x]' ] ] + $e_lock( $e14p ) );
			$deny   = $e15deny( $e15draft );
			add_filter( 'map_meta_cap', $deny, 10, 4 );
			try {
				$b = $e_call( 'element-set-content', [ 'post_id' => $e14p, 'element_id' => 'e14h1', 'settings' => [ 'title' => 'ysmcp03 [elementor-template id=' . $e15draft . ']' ] ] + $e_lock( $e14p ) );
			} finally {
				remove_filter( 'map_meta_cap', $deny, 10 );
			}
			$same = $before === $e_raw( $e14p );
			return $a['error'] && YSShortcodeGuard::CODE === $a['code'] && $b['error'] && YSShortcodeGuard::CODE === $b['code'] && $same
				? true : $e_json( [ 'written' => ! $same, $a['code'], mb_substr( $a['text'], 0, 200 ), $b['code'], mb_substr( $b['text'], 0, 200 ) ] );
		}
	);
	$e_try(
		'[15] E1 element-insert 實體寫法 &#x5B;jet_engine …]（前台照字面顯示 [）照收、寫入',
		static function () use ( $e15ins, $e15w, $e_json ) {
			[ $r, $same ] = $e15ins( $e15w( 'text-editor', [ 'editor' => '<p>寫法範例：&#x5B;jet_engine component=meta_field field=ysmcp03_x]</p>' ] ) );
			return ! $r['error'] && ! $same ? true : $e_json( [ $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
		}
	);
	// 頁面上原本就有的（管理員自己在編輯器放的）。
	$e15p    = $e_new_post( [ 'post_title' => 'ysmcp03-140e 舊短代碼頁' ] );
	$e15kids = [
		[ 'id' => 'e15h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 十五' ], 'elements' => [] ],
		[ 'id' => 'e15t1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>[jet_engine component=meta_field post_id=1 field=ysmcp03_x]</p>' ], 'elements' => [] ],
	];
	update_post_meta( $e15p, '_elementor_edit_mode', 'builder' );
	update_post_meta( $e15p, '_elementor_template_type', 'wp-page' );
	update_post_meta(
		$e15p,
		'_elementor_data',
		wp_slash(
			(string) wp_json_encode(
				'container' === $e_container
					? [ [ 'id' => 'e15c0', 'elType' => 'container', 'settings' => [], 'elements' => $e15kids ] ]
					: [ [ 'id' => 'e15c0', 'elType' => 'section', 'settings' => [], 'elements' => [ [ 'id' => 'e15ck', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => $e15kids ] ] ] ]
			)
		)
	);
	clean_post_cache( $e15p );
	$e_try(
		'[15] E1 頁面上原本就有的短代碼：set-content 同一個元素加別的段落照寫、回警告、短代碼留著；再加 acf → ys_mcp_data_shortcode、沒有寫入',
		static function () use ( $e_call, $e_lock, $e_raw, $e_node, $e_json, $e15p ) {
			$keep = (string) ( $e_node( $e15p, 'e15t1' )['settings']['editor'] ?? '' );
			$a    = $e_call( 'element-set-content', [ 'post_id' => $e15p, 'element_id' => 'e15t1', 'settings' => [ 'editor' => $keep . '<p>ysmcp03 新段落</p>' ] ] + $e_lock( $e15p ) );
			$warn = implode( ' ', (array) ( $a['data']['warnings'] ?? [] ) );
			$mid  = (string) ( $e_node( $e15p, 'e15t1' )['settings']['editor'] ?? '' );
			$raw  = $e_raw( $e15p );
			$b    = $e_call( 'element-set-content', [ 'post_id' => $e15p, 'element_id' => 'e15t1', 'settings' => [ 'editor' => $mid . '<p>[acf field=ysmcp03_x post_id=option]</p>' ] ] + $e_lock( $e15p ) );
			$same = $raw === $e_raw( $e15p );
			return ! $a['error'] && false !== strpos( $warn, '既有內容含會讀資料的短代碼' ) && false !== strpos( $mid, '[jet_engine component=meta_field' ) && false !== strpos( $mid, 'ysmcp03 新段落' )
				&& $b['error'] && YSShortcodeGuard::CODE === $b['code'] && $same
				? true : $e_json( [ $a['code'], mb_substr( $a['text'], 0, 200 ), $warn, $mid, $b['code'], $same ] );
		}
	);

	// E2：Calendar、Multi-day Calendar、Maps Listing 自己的設定。[ 說明, 元件, 設定, 代碼, 設定路徑 ]
	$e15mc  = 'jet-listing-multiday-calendar';
	$e15cal = 'jet-listing-calendar';
	$e15map = 'jet-engine-maps-listing';
	$e15wf  = 'jet-listing-dynamic-field';
	$e15wg  = 'jet-listing-grid';
	$e15deny_list = [
		[ 'Multi-day Calendar 事件內容巨集 %option_value%（讀任意 option）', $e15mc, [ 'event_content' => '<b>%option_value|admin_email%</b>' ], 'datasource_denied', 'event_content' ],
		[ 'Multi-day Calendar 事件內容短代碼', $e15mc, [ 'event_content' => '<p>[ysmcp03_140e_sc]</p>' ], 'datasource_denied', 'event_content' ],
		[ 'Multi-day Calendar 事件內容連字號 [jet-engine …]（日曆換回 [jet_engine 再執行）', $e15mc, [ 'event_content' => '[jet-engine component="meta_field" post_id="1" field="ysmcp03_x"]' ], 'datasource_denied', 'event_content' ],
		[ 'Multi-day Calendar 動態顏色短代碼', $e15mc, [ 'use_dynamic_styles' => 'yes', 'dynamic_badge_color' => '[ysmcp03_140e_sc]' ], 'datasource_denied', 'dynamic_badge_color' ],
		[ 'Multi-day Calendar 動態底色巨集 %current_meta%', $e15mc, [ 'use_dynamic_styles' => 'yes', 'dynamic_badge_bg_color' => '%current_meta|ysmcp03_x%' ], 'datasource_denied', 'dynamic_badge_bg_color' ],
		[ 'Calendar 起始年巨集 %current_user_id%', $e15cal, [ 'start_year_select' => '%current_user_id%' ], 'datasource_denied', 'start_year_select' ],
		[ 'Maps Listing 標記文字來源不在清單', $e15map, [ 'marker_type' => 'text', 'marker_label_type' => 'ysmcp03_x' ], 'datasource_denied', 'marker_label_type' ],
		[ 'Maps Listing 標記文字自填私有 meta 鍵', $e15map, [ 'marker_label_type' => 'meta_field', 'marker_label_field_custom' => '_ysmcp03_140e_text' ], 'datasource_field_not_found', 'marker_label_field_custom' ],
		[ 'Maps Listing 標記文字自填像個資的 meta 鍵', $e15map, [ 'marker_label_type' => 'meta_field', 'marker_label_field_custom' => 'ysmcp03_phone' ], 'datasource_field_denied', 'marker_label_field_custom' ],
		[ 'Maps Listing 標記文字 callback do_shortcode', $e15map, [ 'marker_label_type' => 'meta_field', 'marker_label_format_cb' => 'do_shortcode' ], 'datasource_denied', 'marker_label_format_cb' ],
		[ 'Maps Listing 要讀的使用者資料 user_email', $e15map, [ 'user_data_to_get' => 'user_email' ], 'datasource_denied', 'user_data_to_get' ],
		[ 'Maps Listing 標記自訂輸出有短代碼', $e15map, [ 'marker_label_custom' => 'yes', 'marker_label_custom_output' => '<b>%s</b> [ysmcp03_140e_sc]' ], 'datasource_denied', 'marker_label_custom_output' ],
		[ 'Maps Listing 條件標記自填像秘密的 meta 鍵', $e15map, [ 'multiple_marker_types' => 'yes', 'multiple_markers' => [ [ '_id' => 'm1', 'apply_type' => 'meta_field', 'field_name_custom' => 'ysmcp03_api_key' ] ] ], 'datasource_field_denied', 'multiple_markers[0].field_name_custom' ],
		[ 'Maps Listing 條件標記的值有短代碼', $e15map, [ 'multiple_marker_types' => 'yes', 'multiple_markers' => [ [ '_id' => 'm1', 'apply_type' => 'meta_field', 'field_value' => '[ysmcp03_140e_sc]' ] ] ], 'datasource_denied', 'multiple_markers[0].field_value' ],
		[ 'Maps Listing 條件標記的判斷方式不在清單', $e15map, [ 'multiple_marker_types' => 'yes', 'multiple_markers' => [ [ '_id' => 'm1', 'apply_type' => 'ysmcp03_x' ] ] ], 'datasource_denied', 'multiple_markers[0].apply_type' ],
		[ 'Maps Listing 動態圖示顏色巨集 %current_user_meta%', $e15map, [ 'marker_icon_color_dynamic' => '%current_user_meta|ysmcp03_x%' ], 'datasource_denied', 'marker_icon_color_dynamic' ],
		[ 'Maps Listing 地址欄位有像秘密的', $e15map, [ 'address_field' => 'ysmcp03_140e_plain+ysmcp03_api_key' ], 'datasource_field_denied', 'address_field' ],
		[ 'Maps Listing 地圖中心巨集 %query_var%', $e15map, [ 'custom_center' => '%query_var|ysmcp03%' ], 'datasource_denied', 'custom_center' ],
		[ 'Maps Listing 標記圖片自填私有 meta 鍵', $e15map, [ 'marker_type' => 'dynamic_image', 'marker_image_field_custom' => '_ysmcp03_140e_img' ], 'datasource_field_not_found', 'marker_image_field_custom' ],
		[ 'Listing Grid 找不到時的訊息拿掉反斜線後是短代碼', $e15wg, [ 'not_found_message' => '[ysmcp03\_140e_sc]' ], 'datasource_denied', 'not_found_message' ],
		[ 'E5 Dynamic Field 格式巨集參數後面藏 {…} 設定（%current_id|[x%y]%{…}）', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%s %current_id|[x%y]%{"context":"current_user"}' ], 'datasource_denied', 'dynamic_field_format' ],
		[ 'Dynamic Field 要讀的使用者資料 user_pass', $e15wf, [ 'user_data_to_get' => 'user_pass' ], 'datasource_denied', 'user_data_to_get' ],
		[ 'Dynamic Field 多個 callback 的使用者資料 user_email', $e15wf, [ 'dynamic_field_filter' => 'yes', 'filter_callbacks' => [ [ 'filter_callback' => 'date', 'user_data_to_get' => 'user_email' ] ] ], 'datasource_denied', 'filter_callbacks[0].user_data_to_get' ],
		[ 'hide_widget_if 大寫 EMPTY_QUERY', $e15wg, [ 'hide_widget_if' => 'EMPTY_QUERY' ], 'datasource_denied', 'hide_widget_if' ],
		[ 'hide_widget_if 前後空白「 empty_query 」', $e15wg, [ 'hide_widget_if' => ' empty_query ' ], 'datasource_denied', 'hide_widget_if' ],
		[ 'hide_widget_if 函式名稱大小寫混寫 Phpinfo', $e15wg, [ 'hide_widget_if' => 'Phpinfo' ], 'datasource_denied', 'hide_widget_if' ],
	];
	foreach ( $e15deny_list as [ $e_l, $e_w, $e_s, $e_code, $e_path ] ) {
		$e_try(
			'[15] 資料來源拒絕：' . $e_l . ' → ' . $e_code . '（' . $e_path . '）',
			static function () use ( $e_json, $e_w, $e_s, $e_code, $e_path, $e_has_jet ) {
				if ( ! $e_has_jet ) {
					return [ 'skip' => '站上沒有 JetEngine' ];
				}
				$errors = YSElementorDataSources::check( $e_w, $e_s, 'f1' );
				return $e_code === ( $errors[0]['code'] ?? '' ) && $e_path === ( $errors[0]['path'] ?? '' ) && 'f1' === ( $errors[0]['id'] ?? '' ) ? true : $e_json( $errors );
			}
		);
	}
	$e_try(
		'[15] 資料來源開放：Multi-day Calendar 事件內容只有 HTML 與白名單巨集、Calendar 起始年數字、Maps Listing 地址欄位（一般 meta、名稱像個資的地址）、標記文字文章標題、callback date、使用者資料預設 display_name、條件標記一般 meta；hide_widget_if＝empty_query',
		static function () use ( $e_json, $e_has_jet, $e15mc, $e15cal, $e15map, $e15wf, $e15wg ) {
			if ( ! $e_has_jet ) {
				return [ 'skip' => '站上沒有 JetEngine' ];
			}
			$open = [
				'mc'   => YSElementorDataSources::check( $e15mc, [ 'event_content' => '<b>%title%</b> #%current_id%', 'use_dynamic_styles' => 'yes', 'dynamic_badge_color' => '#ff0000' ], 'o1' ),
				'cal'  => YSElementorDataSources::check( $e15cal, [ 'start_year_select' => '2020', 'end_year_select' => '2030' ], 'o2' ),
				'map'  => YSElementorDataSources::check(
					$e15map,
					[
						'address_field'          => 'ysmcp03_140e_plain',
						'marker_label_type'      => 'post_title',
						'marker_label_format_cb' => 'date',
						'user_data_to_get'       => 'display_name',
						'multiple_marker_types'  => 'yes',
						'multiple_markers'       => [ [ '_id' => 'm1', 'apply_type' => 'meta_field', 'field_name_custom' => 'ysmcp03_140e_plain', 'field_value' => 'ysmcp03' ] ],
					],
					'o3'
				),
				'addr' => YSElementorDataSources::check( $e15map, [ 'address_field' => 'ysmcp03_140e_address', 'add_lat_lng' => 'yes', 'lat_lng_address_field' => 'ysmcp03_140e_plain' ], 'o4' ),
				'wf'   => YSElementorDataSources::check( $e15wf, [ 'user_data_to_get' => 'display_name' ], 'o5' ),
				'hide' => YSElementorDataSources::check( $e15wg, [ 'hide_widget_if' => 'empty_query' ], 'o6' ),
			];
			return [] === array_filter( $open ) ? true : $e_json( array_filter( $open ) );
		}
	);
	$e_try(
		'[15] E2 簽名含 Maps Listing 的新設定：頁面上原本的照原樣保留；改了自訂輸出（有短代碼）就重新檢查 → datasource_denied（舊版簽名沒有這個鍵，會當成原本的放行）',
		static function () use ( $e_json, $e15map ) {
			$old = [ [ 'id' => 'm15a', 'elType' => 'widget', 'widgetType' => $e15map, 'settings' => [ 'marker_label_custom' => 'yes', 'marker_label_custom_output' => '[ysmcp03_140e_sc]' ], 'elements' => [] ] ];
			$new = $old;
			$new[0]['settings']['marker_label_custom_output'] = '<b>[ysmcp03_140e_sc]</b>';
			$allowed = YSElementorDataSources::fingerprints( $old );
			$same    = YSElementorDataSources::violations( $old, $allowed );
			$changed = YSElementorDataSources::violations( $new, $allowed );
			return [] === $same && 'datasource_denied' === ( $changed[0]['code'] ?? '' ) && 'marker_label_custom_output' === ( $changed[0]['path'] ?? '' ) ? true : $e_json( [ $same, $changed ] );
		}
	);
	foreach (
		[
			[ $e15mc, [ 'event_content' => '<p>[ysmcp03_140e_sc]</p>' ], 'Multi-day Calendar 事件內容寫短代碼' ],
			[ $e15map, [ 'marker_label_custom' => 'yes', 'marker_label_custom_output' => '<b>[ysmcp03_140e_sc]</b>' ], 'Maps Listing 標記自訂輸出寫短代碼' ],
		] as [ $e_w, $e_s, $e_l ]
	) {
		$e_try(
			'[15] E2 element-insert ' . $e_l . ' → datasource_denied、頁面沒動（舊版會寫進去）',
			static function () use ( $e15ins, $e15w, $e_json, $e_w, $e_s, $e_list ) {
				if ( ! YSElementorRules::widget_type( $e_w ) ) {
					return [ 'skip' => '站上沒有元件 ' . $e_w . '（JetEngine 模組沒開）' ];
				}
				[ $r, $same ] = $e15ins( $e15w( $e_w, $e_s + ( $e_list > 0 ? [ 'lisitng_id' => (string) $e_list ] : [] ) ) );
				return $r['error'] && 'datasource_denied' === $r['code'] && $same ? true : $e_json( [ 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
			}
		);
	}

	// E3：Query Builder 的 WooCommerce 商品查詢（只放進這個程序的查詢清單，不寫資料庫；結尾拿掉）。
	$e_qb  = class_exists( '\Jet_Engine\Query_Builder\Manager' ) ? \Jet_Engine\Query_Builder\Manager::instance() : null;
	$e15q  = static function ( array $query, array $dynamic = [] ) {
		return new class( $query, $dynamic ) {
			/** @var int */
			public $id = 999140;
			/** @var string */
			public $query_type = 'wc-product-query';
			/** @var string */
			public $query_id = '';
			/** @var array */
			public $query;
			/** @var array */
			public $dynamic_query;
			/**
			 * 建構。
			 *
			 * @param array $query   查詢參數。
			 * @param array $dynamic 動態參數。
			 */
			public function __construct( array $query, array $dynamic ) {
				$this->query         = $query;
				$this->dynamic_query = $dynamic;
			}
			/** 查詢類型。 */
			public function get_query_type() {
				return $this->query_type;
			}
			/**
			 * 別的地方（例：Query Builder 的選單）呼叫到的其他方法：回 null，不讓測具中斷。
			 *
			 * @param string $name 方法。
			 * @param array  $args 參數。
			 */
			public function __call( $name, $args ) {
				unset( $name, $args );
				return null;
			}
		};
	};
	$e15with = static function ( $query, callable $fn ) use ( $e_qb ) {
		$had  = isset( $e_qb->queries[999140] );
		$keep = $had ? $e_qb->queries[999140] : null;
		$e_qb->queries[999140] = $query;
		try {
			return $fn();
		} finally {
			if ( $had ) {
				$e_qb->queries[999140] = $keep;
			} else {
				unset( $e_qb->queries[999140] );
			}
		}
	};
	$e15qb_ok = is_object( $e_qb ) && is_array( $e_qb->queries ?? null );
	$e_try(
		'[15] E3 WooCommerce 商品查詢：狀態沒指定、有草稿、可見度 hidden 或空白、Specific 蓋 status、動態參數改狀態 → datasource_denied；只查 publish、可見度 catalog、Specific 篩 featured 通過',
		static function () use ( $e15qb_ok, $e15q, $e15with, $e_json ) {
			if ( ! $e15qb_ok ) {
				return [ 'skip' => '站上沒有 JetEngine Query Builder' ];
			}
			$cases = [
				'no-status' => [ [ 'visibility' => 'visible' ], [] ],
				'draft'     => [ [ 'status' => [ 'publish', 'draft' ], 'visibility' => 'visible' ], [] ],
				'hidden'    => [ [ 'status' => [ 'publish' ], 'visibility' => 'hidden' ], [] ],
				'all-vis'   => [ [ 'status' => [ 'publish' ], 'visibility' => '' ], [] ],
				'specific'  => [ [ 'status' => [ 'publish' ], 'visibility' => 'visible', 'specific_query' => [ [ 'feature' => 'status', 'status' => 'draft' ] ] ], [] ],
				'dynamic'   => [ [ 'status' => [ 'publish' ], 'visibility' => 'visible' ], [ 'status' => '%query_var|ysmcp03%' ] ],
			];
			$bad = [];
			foreach ( $cases as $k => [ $q, $d ] ) {
				$got = $e15with( $e15q( $q, $d ), static fn(): array => YSElementorDataSources::query_problems( '999140' ) );
				if ( 'datasource_denied' !== ( $got[0][0] ?? '' ) ) {
					$bad[ $k ] = $got;
				}
			}
			$ok = $e15with( $e15q( [ 'status' => [ 'publish' ], 'visibility' => 'catalog', 'specific_query' => [ [ 'feature' => 'featured', 'status' => '1' ] ] ] ), static fn(): array => YSElementorDataSources::query_problems( '999140' ) );
			return [] === $bad && [] === $ok ? true : $e_json( [ $bad, $ok ] );
		}
	);
	$e_try(
		'[15] E3 Listing Grid 的 custom_query_id、jet-query-count 標籤的 query_id 指向可見度 hidden 的商品查詢 → datasource_denied／dynamic_setting_denied；insert Listing Grid 也擋、頁面沒動',
		static function () use ( $e15qb_ok, $e15q, $e15with, $e15ins, $e15w, $e_json ) {
			if ( ! $e15qb_ok || ! YSElementorRules::widget_type( 'jet-listing-grid' ) ) {
				return [ 'skip' => '站上沒有 JetEngine Query Builder 或 Listing Grid' ];
			}
			$hidden = $e15q( [ 'status' => [ 'publish' ], 'visibility' => 'hidden' ] );
			$grid   = $e15with( $hidden, static fn(): array => YSElementorDataSources::check( 'jet-listing-grid', [ 'custom_query' => 'yes', 'custom_query_id' => '999140' ], 'q1' ) );
			$rule   = new \ReflectionMethod( YSElementorDynamic::class, 'key_rule' );
			$tag    = $e15with( $hidden, static fn() => $rule->invoke( null, 'jet-query-count', null, 'query_id', '999140', 'ysmcp03' ) );
			[ $r, $same ] = $e15with( $hidden, static fn(): array => $e15ins( $e15w( 'jet-listing-grid', [ 'custom_query' => 'yes', 'custom_query_id' => '999140' ] ) ) );
			return 'datasource_denied' === ( $grid[0]['code'] ?? '' ) && 'custom_query_id' === ( $grid[0]['path'] ?? '' ) && is_wp_error( $tag ) && 'dynamic_setting_denied' === $tag->get_error_code()
				&& $r['error'] && 'datasource_denied' === $r['code'] && $same
				? true : $e_json( [ $grid, is_wp_error( $tag ) ? $tag->get_error_code() : $tag, 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
		}
	);

	// E4：listing 範本是草稿（JetEngine 輸出範本不看狀態）。
	$e15dl = 0;
	$e15ll = 0;
	if ( $e_list > 0 ) {
		$e15dl = $e_new_post( [ 'post_title' => 'ysmcp03-140e listing 草稿', 'post_type' => 'jet-engine', 'post_status' => 'draft' ] );
		update_post_meta( $e15dl, '_elementor_page_settings', [ 'listing_source' => 'posts', 'listing_post_type' => 'page' ] );
		// E10 用：頁面設定原本就有不合規則的連結（管理員自己在編輯器設的）。
		$e15ll = $e_new_post( [ 'post_title' => 'ysmcp03-140e listing 舊連結', 'post_type' => 'jet-engine', 'post_status' => 'publish' ] );
		update_post_meta( $e15ll, '_elementor_page_settings', [ 'listing_source' => 'posts', 'listing_post_type' => 'page', 'listing_link' => 'yes', 'listing_link_custom_url' => '[ysmcp03_140e_sc]' ] );
	}
	$e_try(
		'[15] E4 Listing Grid 用草稿 listing 範本：綁定帳號不能編輯它 → datasource_denied（lisitng_id）；能編輯（管理員）照收；insert 也擋、頁面沒動',
		static function () use ( $e15dl, $e15deny, $e15ins, $e15w, $e_json ) {
			if ( $e15dl <= 0 || ! YSElementorRules::widget_type( 'jet-listing-grid' ) ) {
				return [ 'skip' => '站上沒有 JetEngine 的 listing 範本或 Listing Grid' ];
			}
			$can  = YSElementorDataSources::check( 'jet-listing-grid', [ 'lisitng_id' => (string) $e15dl ], 'l1' );
			$deny = $e15deny( $e15dl );
			add_filter( 'map_meta_cap', $deny, 10, 4 );
			try {
				$cannot       = YSElementorDataSources::check( 'jet-listing-grid', [ 'lisitng_id' => (string) $e15dl ], 'l2' );
				[ $r, $same ] = $e15ins( $e15w( 'jet-listing-grid', [ 'lisitng_id' => (string) $e15dl ] ) );
			} finally {
				remove_filter( 'map_meta_cap', $deny, 10 );
			}
			return [] === $can && 'datasource_denied' === ( $cannot[0]['code'] ?? '' ) && 'lisitng_id' === ( $cannot[0]['path'] ?? '' ) && $r['error'] && 'datasource_denied' === $r['code'] && $same
				? true : $e_json( [ $can, $cannot, 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
		}
	);

	// E6、E7、E8、ACF user_role。
	$e_try(
		'[15] E6 「目前 repeater 項目」的子欄位跟使用者 repeater 的子欄位同名 → jet-repeater-field-data dynamic_field_denied、沒有寫入；Dynamic Field 的 repeater 來源 → datasource_field_denied；只在文章 repeater 的照收',
		static function () use ( $e14reject, $e_has_jet, $e_has_tag, $e_json ) {
			if ( ! $e_has_jet ) {
				return [ 'skip' => '站上沒有 JetEngine' ];
			}
			$closed = YSElementorRepeaterFields::closed_subs();
			$tag    = $e_has_tag( 'jet-repeater-field-data' ) ? $e14reject( 'e14h1', 'title', 'jet-repeater-field-data', [ 'context' => 'repeater_item', 'repeater_subfield' => 'ysmcp03_140e_both' ], [ 'dynamic_field_denied' ] ) : true;
			$wf     = YSElementorRules::widget_type( 'jet-listing-dynamic-field' )
				? YSElementorDataSources::check( 'jet-listing-dynamic-field', [ 'dynamic_field_source' => 'repeater_field', 'dynamic_field_post_meta_custom' => 'ysmcp03_140e_both' ], 'r3' )
				: [ [ 'code' => 'datasource_field_denied' ] ];
			return isset( $closed['ysmcp03_140e_both'], $closed['ysmcp03_140e_usub'] ) && ! isset( $closed['ysmcp03_140e_sub'] ) && true === $tag && 'datasource_field_denied' === ( $wf[0]['code'] ?? '' )
				? true : $e_json( [ array_keys( $closed ), $tag, $wf ] );
		}
	);
	$e_try(
		'[15] E7 Elementor Pro ACF 標籤的子類別換到 post 群組註冊：欄位規則照 ACF（field_group＝acf）；綁使用者群組的欄位 → dynamic_field_denied、沒有寫入',
		static function () use ( $e14reject, $e_has_acf, $e_json, &$e_acf_sub ) {
			if ( ! $e_has_acf || ! class_exists( '\ElementorPro\Modules\DynamicTags\ACF\Tags\ACF_Text' ) ) {
				return [ 'skip' => '沒有 ACF 或 Elementor Pro 的 ACF 標籤' ];
			}
			// 只在這個程序存在的匿名子類別（換名稱、換到 post 群組）。
			$e_acf_sub = new class() extends \ElementorPro\Modules\DynamicTags\ACF\Tags\ACF_Text {
				/** 標籤名稱。 */
				public function get_name() {
					return 'ysmcp03-140e-acfsub';
				}
				/** 標籤群組。 */
				public function get_group() {
					return 'post';
				}
			};
			\Elementor\Plugin::$instance->dynamic_tags->register( $e_acf_sub );
			$tag = YSElementorDynamic::tag( 'ysmcp03-140e-acfsub' );
			$grp = null !== $tag ? YSElementorDynamic::field_group( $tag ) : '';
			$r   = $e14reject( 'e14h1', 'title', 'ysmcp03-140e-acfsub', [ 'key' => 'field_ysmcp03_140e_ubio:ysmcp03_140e_ubio' ], [ 'dynamic_field_denied' ] );
			return 'acf' === $grp && 'post' === YSElementorDynamic::group_of( $tag ) && true === $r ? true : $e_json( [ $grp, $r ] );
		}
	);
	$e_try(
		'[15] E8 JetEngine 關聯 meta 標籤的 rel_meta_key（關聯 ID::欄位）名稱像個資或秘密 → dynamic_field_denied；一般名稱照收（設定鍵規則）',
		static function () use ( $e_json ) {
			$rule = new \ReflectionMethod( YSElementorDynamic::class, 'key_rule' );
			$pii  = $rule->invoke( null, 'jet-engine-related-item-meta', null, 'rel_meta_key', '12::ysmcp03_phone', 'ysmcp03' );
			$sec  = $rule->invoke( null, 'jet-engine-related-item-meta', null, 'rel_meta_key', '12::ysmcp03_api_key', 'ysmcp03' );
			$ok   = $rule->invoke( null, 'jet-engine-related-item-meta', null, 'rel_meta_key', '12::ysmcp03_note', 'ysmcp03' );
			return is_wp_error( $pii ) && 'dynamic_field_denied' === $pii->get_error_code() && is_wp_error( $sec ) && 'dynamic_field_denied' === $sec->get_error_code() && '12::ysmcp03_note' === $ok
				? true : $e_json( [ is_wp_error( $pii ) ? $pii->get_error_code() : $pii, is_wp_error( $sec ) ? $sec->get_error_code() : $sec, $ok ] );
		}
	);
	$e_try(
		'[15] ACF 位置規則 user_role（使用者角色）的群組也算使用者群組：acf_user_group 為真、acf() 拒絕；綁 acf-text → dynamic_field_denied、沒有寫入',
		static function () use ( $e14reject, $e_has_acf, $e_has_tag, $e_json ) {
			if ( ! $e_has_acf || ! function_exists( 'acf_get_field_group' ) ) {
				return [ 'skip' => '沒有 ACF' ];
			}
			$group = acf_get_field_group( 'group_ysmcp03_140e_role' );
			$user  = is_array( $group ) && YSElementorFieldAccess::acf_user_group( $group );
			$acf   = YSElementorFieldAccess::acf( 'field_ysmcp03_140e_rbio:ysmcp03_140e_rbio' );
			$bind  = $e_has_tag( 'acf-text' ) ? $e14reject( 'e14h1', 'title', 'acf-text', [ 'key' => 'field_ysmcp03_140e_rbio:ysmcp03_140e_rbio' ], [ 'dynamic_field_denied' ] ) : true;
			return $user && is_wp_error( $acf ) && true === $bind ? true : $e_json( [ $user, is_wp_error( $acf ) ? $acf->get_error_code() : $acf, $bind ] );
		}
	);

	// E10：Elementor 官方 update-page-settings 寫 listing 範本的頁面設定。
	$e_try(
		'[15] E10 官方 update-page-settings 的驗證：listing 範本的連結網址或錨點寫短代碼（含 [jet-engine）、巨集、query 參數 %current_user_id%、來源改 users、物件欄位 user_email、型別不對、任何文件改頁面設定的 __dynamic__ → WP_Error；合規的連結設定、沒動到的舊設定照收',
		static function () use ( $e_json, $e_list, $e_page, $e15ll ) {
			if ( $e_list <= 0 || $e15ll <= 0 ) {
				return [ 'skip' => '站上沒有 JetEngine 的 listing 範本' ];
			}
			$v   = static fn( int $id, array $s ) => YSElementorListingSettings::validate( [ 'post_id' => $id, 'settings' => $s ] );
			$bad = [
				'url-shortcode' => $v( $e_list, [ 'listing_link' => 'yes', 'listing_link_source' => '_permalink', 'listing_link_custom_url' => 'https://example.com/?x=[ysmcp03_140e_sc]' ] ),
				'url-alias'     => $v( $e_list, [ 'listing_link_custom_url' => '[jet-engine component="option" field="ysmcp03-140e-op::ysmcp03_140e_opt"]' ] ),
				'anchor-macro'  => $v( $e_list, [ 'listing_link_url_anchor' => '%current_user_meta|nickname%' ] ),
				'args-macro'    => $v( $e_list, [ 'listing_link_add_query_args' => 'yes', 'listing_link_query_args' => 'u=%current_user_id%' ] ),
				'source-users'  => $v( $e_list, [ 'listing_source' => 'users' ] ),
				'link-object'   => $v( $e_list, [ 'listing_link_source' => 'object_prop', 'listing_link_object_prop' => 'user_email' ] ),
				'shape'         => $v( $e_list, [ 'listing_link_custom_url' => [ 'ysmcp03' ] ] ),
				'dynamic'       => $v( $e_page, [ '__dynamic__' => [ 'post_title' => '[elementor-tag id="a1" name="post-title" settings="%7B%7D"]' ] ] ),
			];
			$miss = array_keys( array_filter( $bad, static fn( $r ): bool => ! is_wp_error( $r ) ) );
			$ok   = [
				'link'     => $v( $e_list, [ 'listing_link' => 'yes', 'listing_link_source' => '_permalink', 'listing_link_add_query_args' => 'yes', 'listing_link_query_args' => '_post_id=%current_id%' ] ),
				'legacy'   => $v( $e15ll, [ 'ysmcp03_note' => 'ysmcp03' ] ),
				'same-dyn' => $v( $e_page, [ 'ysmcp03_note' => 'ysmcp03' ] ),
			];
			$not = array_keys( array_filter( $ok, static fn( $r ): bool => true !== $r ) );
			return [] === $miss && [] === $not ? true : $e_json( [ 'passed' => $miss, 'rejected' => array_map( static fn( $r ) => is_wp_error( $r ) ? $r->get_error_message() : $r, array_intersect_key( $ok, array_flip( $not ) ) ) ] );
		}
	);
	$e_try(
		'[15] E10 Elementor 官方 ability elementor/update-page-settings 掛上核准前驗證（meta.ys_validate＝YSElementorListingSettings::validate）',
		static function () use ( $e_json ) {
			if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( YSElementorListingSettings::ABILITY ) ) {
				return [ 'skip' => '站上沒有 Elementor 官方 ability ' . YSElementorListingSettings::ABILITY ];
			}
			$ability = wp_get_ability( YSElementorListingSettings::ABILITY );
			$cb      = $ability instanceof \WP_Ability ? YSAbilityPolicy::validator( $ability ) : null;
			return [ YSElementorListingSettings::class, 'validate' ] === $cb ? true : $e_json( $cb );
		}
	);
	$e_try(
		'[15] E10 wp_register_ability_args 已掛上：elementor/update-page-settings 的 meta 加 ys_validate（其他 meta 照留）、別的 ability 不動；原本宣告的驗證保留而且先跑（擋了就不往下）',
		static function () use ( $e_json ) {
			$hooked = false !== has_filter( 'wp_register_ability_args', [ YSElementorListingSettings::class, 'ability_args' ] );
			$other  = YSElementorListingSettings::ability_args( [ 'meta' => [ 'ysmcp03' => 1 ] ], 'ysmcp03/other' );
			$prev   = static fn( $input ) => is_array( $input ) && isset( $input['ysmcp03_prev'] ) ? new \WP_Error( 'ysmcp03_prev', 'ysmcp03' ) : true;
			$args   = YSElementorListingSettings::ability_args( [ 'label' => 'ysmcp03', 'meta' => [ 'ysmcp03' => 1, 'ys_validate' => $prev ] ], YSElementorListingSettings::ABILITY );
			$slot   = new \ReflectionProperty( YSElementorListingSettings::class, 'previous' );
			try {
				$first = YSElementorListingSettings::validate( [ 'ysmcp03_prev' => 1 ] );
				$pass  = YSElementorListingSettings::validate( [ 'post_id' => 0 ] );
			} finally {
				$slot->setValue( null, null ); // 只在這個程序；還原成沒有原本的驗證。
			}
			$ok = $hooked && [ 'meta' => [ 'ysmcp03' => 1 ] ] === $other && [ YSElementorListingSettings::class, 'validate' ] === ( $args['meta']['ys_validate'] ?? null ) && 1 === ( $args['meta']['ysmcp03'] ?? null )
				&& is_wp_error( $first ) && 'ysmcp03_prev' === $first->get_error_code() && true === $pass;
			return $ok ? true : $e_json( [ $hooked, $other, $args['meta'] ?? null, is_wp_error( $first ) ? $first->get_error_code() : $first, $pass ] );
		}
	);

	// ═══════════════ 16. 複審：[[…]] 跳脫、拼出來的短代碼名稱、先檢查後過濾 ═══════════════
	$e_use( $e_all( 'auto' ) );
	$e16je = 'component="meta_field" post_id="1" field="_billing_phone"';
	// A：[[x]] 不再豁免（Elementor 文字編輯器先 do_shortcode 一次把 [[x]] 變 [x]，輸出進 the_content 再跑一次就執行）。
	$e_try(
		'[16] A 示範：文字編輯器裡的 [[ysmcp03_140e_sc]]，Elementor 輸出後變成 [ysmcp03_140e_sc]，再跑一次 do_shortcode（the_content 的 priority 11）就執行',
		static function () use ( $e_new_post, $e_render, $e_container, $e_json ) {
			$pid  = $e_new_post( [ 'post_title' => 'ysmcp03-140e 跳脫示範', 'post_status' => 'publish' ] );
			$kids = [ [ 'id' => 'e16t1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>[[ysmcp03_140e_sc]]</p>' ], 'elements' => [] ] ];
			update_post_meta( $pid, '_elementor_edit_mode', 'builder' );
			update_post_meta( $pid, '_elementor_template_type', 'wp-page' );
			update_post_meta(
				$pid,
				'_elementor_data',
				wp_slash(
					(string) wp_json_encode(
						'container' === $e_container
							? [ [ 'id' => 'e16c0', 'elType' => 'container', 'settings' => [], 'elements' => $kids ] ]
							: [ [ 'id' => 'e16c0', 'elType' => 'section', 'settings' => [], 'elements' => [ [ 'id' => 'e16ck', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => $kids ] ] ] ]
					)
				)
			);
			clean_post_cache( $pid );
			$html  = $e_render( $pid );
			$twice = do_shortcode( $html );
			return false !== strpos( $html, '[ysmcp03_140e_sc]' ) && false === strpos( $html, '[[ysmcp03_140e_sc]]' ) && false !== strpos( $twice, 'ysmcp03 短代碼輸出' )
				? true : $e_json( [ mb_substr( wp_strip_all_tags( $html ), 0, 200 ), mb_substr( wp_strip_all_tags( $twice ), 0, 200 ) ] );
		}
	);
	$e_try(
		'[16] A 共用檢查：[[jet_engine ' . $e16je . ']] → ys_mcp_data_shortcode（訊息提示照字面顯示用 &#x5B;）；&#x5B;jet_engine …] 照收',
		static function () use ( $e_json, $e16je ) {
			$a = YSHtmlGuard::check_document( '<p>[[jet_engine ' . $e16je . ']]</p>', '', 'content' );
			$b = YSHtmlGuard::check_document( '<p>[[acf field="ysmcp03_x" post_id="option"]]</p>', '', 'content' );
			$c = YSHtmlGuard::check_document( '<p>&#x5B;jet_engine ' . $e16je . ']</p>', '', 'content' );
			return is_wp_error( $a ) && YSShortcodeGuard::CODE === $a->get_error_code() && false !== strpos( $a->get_error_message(), '&#x5B;' ) && is_wp_error( $b ) && [] === $c
				? true : $e_json( [ is_wp_error( $a ) ? $a->get_error_code() : $a, is_wp_error( $b ) ? $b->get_error_code() : $b, $c ] );
		}
	);
	$e_try(
		'[16] A element-insert 文字編輯器寫 [[jet_engine component=meta_field post_id=1 field=_billing_phone]] → ys_mcp_data_shortcode、頁面沒動（舊版會寫進去）',
		static function () use ( $e15ins, $e15w, $e_json ) {
			[ $r, $same ] = $e15ins( $e15w( 'text-editor', [ 'editor' => '<p>[[jet_engine component=meta_field post_id=1 field=_billing_phone]]</p>' ] ) );
			return $r['error'] && YSShortcodeGuard::CODE === $r['code'] && $same ? true : $e_json( [ 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
		}
	);

	// B：會跑巨集或短代碼的 JetEngine 欄位，用 HTML 標籤（wp_kses_post 會拿掉）或巨集（換成值）拼出短代碼名稱。[ 說明, 元件, 設定, 設定路徑 ]
	foreach (
		[
			[ 'Multi-day Calendar event_content＝[jet<x></x>_engine …]（wp_kses_post 拿掉 <x></x> 再 do_shortcode）', $e15mc, [ 'event_content' => '[jet<x></x>_engine component=meta_field post_id=1 field=_billing_phone]' ], 'event_content' ],
			[ 'Multi-day Calendar event_content＝[jet%title% …]（巨集換完拼成名稱）', $e15mc, [ 'event_content' => '[jet%title% component=meta_field post_id=1 field=_billing_phone]' ], 'event_content' ],
			[ 'Multi-day Calendar event_content＝<x>[</x>jet_engine …]', $e15mc, [ 'event_content' => '<x>[</x>jet_engine component=meta_field post_id=1 field=_billing_phone]' ], 'event_content' ],
			[ 'Multi-day Calendar event_content 巨集名稱用標籤隔開 %current_user<x></x>_meta%', $e15mc, [ 'event_content' => '<b>%current_user<x></x>_meta|nickname%</b>' ], 'event_content' ],
			[ 'Multi-day Calendar dynamic_badge_color＝[jet<x></x>_engine component=option …]', $e15mc, [ 'use_dynamic_styles' => 'yes', 'dynamic_badge_color' => '[jet<x></x>_engine component=option field=ysmcp03]' ], 'dynamic_badge_color' ],
			[ 'Multi-day Calendar dynamic_badge_bg_color＝[jet%title% …]', $e15mc, [ 'use_dynamic_styles' => 'yes', 'dynamic_badge_bg_color' => '[jet%title% component=option field=ysmcp03]' ], 'dynamic_badge_bg_color' ],
			[ 'Maps Listing marker_label_custom_output＝[jet<x></x>_engine …]', $e15map, [ 'marker_label_custom' => 'yes', 'marker_label_custom_output' => '[jet<x></x>_engine component=meta_field post_id=1 field=_billing_phone]' ], 'marker_label_custom_output' ],
			[ 'Dynamic Field 格式 [%s …]（欄位值當短代碼名稱）', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '<b>[%s component=meta_field post_id=1 field=_billing_phone]</b>' ], 'dynamic_field_format' ],
		] as [ $e_l, $e_w, $e_s, $e_path ]
	) {
		$e_try(
			'[16] B 拼出短代碼：' . $e_l . ' → datasource_denied（' . $e_path . '）',
			static function () use ( $e_json, $e_w, $e_s, $e_path, $e_has_jet ) {
				if ( ! $e_has_jet ) {
					return [ 'skip' => '站上沒有 JetEngine' ];
				}
				$errors = YSElementorDataSources::check( $e_w, $e_s, 'g1' );
				return 'datasource_denied' === ( $errors[0]['code'] ?? '' ) && $e_path === ( $errors[0]['path'] ?? '' ) ? true : $e_json( $errors );
			}
		);
	}
	$e_try(
		'[16] B 照收：event_content 一般的 [文字]、白名單巨集、HTML；listing 範本頁面設定的連結網址寫 [jet<x></x>_engine …] → WP_Error',
		static function () use ( $e_json, $e_has_jet, $e15mc, $e_list ) {
			if ( ! $e_has_jet ) {
				return [ 'skip' => '站上沒有 JetEngine' ];
			}
			$open = YSElementorDataSources::check( $e15mc, [ 'event_content' => '<p>[注意] <b>%title%</b> #%current_id%</p>' ], 'g2' );
			$link = $e_list > 0 ? YSElementorListingSettings::validate( [ 'post_id' => $e_list, 'settings' => [ 'listing_link' => 'yes', 'listing_link_custom_url' => '[jet<x></x>_engine component=option field=ysmcp03]' ] ] ) : new \WP_Error( 'skip', '' );
			return [] === $open && is_wp_error( $link ) ? true : $e_json( [ $open, $link ] );
		}
	);

	// C：先檢查後過濾（存檔時 wp_kses_post、標題摘要的 kses、純文字欄位拿掉標籤與 %xx、meta 拿掉反斜線）。
	$e_try(
		'[16] C 共用檢查看過濾後的樣子：[jet<x></x>_engine …]（wp_kses_post）、[jet<span></span>_engine …]（拿掉標籤）、[jet%5F_engine …]（sanitize_textarea_field 拿掉 %xx）、[jet\_engine …]（拿掉反斜線）→ ys_mcp_data_shortcode',
		static function () use ( $e_json, $e16je ) {
			$miss = [];
			foreach (
				[
					'kses'     => '<p>[jet<x></x>_engine ' . $e16je . ']</p>',
					'tags'     => '[jet<span></span>_engine ' . $e16je . ']',
					'octet'    => '[jet%5F_engine ' . $e16je . ']',
					'slash'    => '[jet\_engine ' . $e16je . ']',
					'acf-kses' => '<p>[ac<x></x>f field="ysmcp03_x" post_id="option"]</p>',
				] as $label => $html
			) {
				$r = YSHtmlGuard::check_document( $html, '', 'content' );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() ) {
					$miss[ $label ] = is_wp_error( $r ) ? $r->get_error_code() : $r;
				}
			}
			$plain = YSHtmlGuard::check_document( '<p><b>一般</b> 50% <span>[注意]</span></p>', '', 'content' );
			return [] === $miss && [] === $plain ? true : $e_json( [ $miss, $plain ] );
		}
	);
	$e_try(
		'[16] C post-create（模擬沒有 unfiltered_html：存檔過 kses）內容寫 [jet<x></x>_engine …] → ys_mcp_data_shortcode、沒有建立（舊版存進去就是 [jet_engine …]）',
		static function () use ( $e_json, &$e_posts, $wpdb, $e16je ) {
			$title = 'ysmcp03-140e kses 文章';
			$had   = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
			if ( ! $had ) {
				kses_init_filters(); // 跟沒有 unfiltered_html 的帳號一樣：存檔前過 kses。
			}
			try {
				$r = YSPostTools::create_post( [ 'post_type' => 'page', 'title' => $title, 'content' => "<!-- wp:paragraph -->\n<p>[jet<x></x>_engine " . $e16je . "]</p>\n<!-- /wp:paragraph -->" ] );
			} finally {
				if ( ! $had ) {
					kses_remove_filters();
				}
			}
			$made   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", $title ) ) ); // phpcs:ignore WordPress.DB
			$stored = '';
			foreach ( $made as $id ) {
				$e_posts[] = $id; // 舊版建立了也要清掉。
				$stored    = (string) get_post_field( 'post_content', $id );
			}
			return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && [] === $made ? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'created', $made, '存進去的內容' => $stored ] );
		}
	);
	$e_try(
		'[16] C post-update 標題寫 [jet<span></span>_engine …]（標題存檔的 kses 會拿掉 span）→ ys_mcp_data_shortcode、標題沒動',
		static function () use ( $e_json, $e15legacy ) {
			$before = (string) get_post_field( 'post_title', $e15legacy );
			// 標題保留測試前綴：舊版會寫進去，結尾清理照前綴找得到。
			$r      = YSPostTools::update_post( [ 'post_id' => $e15legacy, 'title' => 'ysmcp03-140e [jet<span></span>_engine component=meta_field post_id=1 field=_billing_phone]' ] );
			clean_post_cache( $e15legacy );
			return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && get_post_field( 'post_title', $e15legacy ) === $before ? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'written', get_post_field( 'post_title', $e15legacy ) ] );
		}
	);
	$e_try(
		'[16] C element-insert 文字編輯器寫 [jet<x></x>_engine component=meta_field …] → ys_mcp_data_shortcode、頁面沒動（舊版會寫進去）',
		static function () use ( $e15ins, $e15w, $e_json ) {
			[ $r, $same ] = $e15ins( $e15w( 'text-editor', [ 'editor' => '<p>[jet<x></x>_engine component=meta_field post_id=1 field=_billing_phone]</p>' ] ) );
			return $r['error'] && YSShortcodeGuard::CODE === $r['code'] && $same ? true : $e_json( [ 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
		}
	);

	// 沒有閉合的開頭：JetEngine 會跑短代碼的欄位把 %title% 換成「[jet_engine」再接上「 component=option …]」就是完整的短代碼。
	$e_try(
		'[16] 沒閉合的開頭 共用檢查：標題「ysmcp03 [jet_engine」、「前綴 [acf」、meta「x [jet-engine_data」、選項「[elementor-element」、「[jet_engine\"」→ ys_mcp_data_shortcode；[acfx、[jet_engine_note（別的名稱）、&#x5B;acf 照收；舊值本來就有的開頭照收並警告，再多一個就擋',
		static function () use ( $e_json ) {
			$deny = [
				'title-jet' => YSHtmlGuard::check_document( 'ysmcp03 [jet_engine', '', 'title' ),
				'title-acf' => YSHtmlGuard::check_document( '前綴 [acf', '', 'title' ),
				'meta'      => YSHtmlGuard::check_value( [ 'ysmcp03_note' => 'x [jet-engine_data' ], null, 'meta', false, 1 ),
				'option'    => YSHtmlGuard::check_value( '[elementor-element', null, 'option', false, 0 ),
				'quote'     => YSHtmlGuard::check_document( '說明 [jet_engine"', '', 'title' ),
				'after'     => YSHtmlGuard::check_document( '[注意] 前綴 [acf', '', 'title' ),
				'more'      => YSHtmlGuard::check_document( '舊 [acf 又一個 [acf', '舊 [acf', 'title' ),
			];
			$miss = array_keys( array_filter( $deny, static fn( $r ): bool => ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() ) );
			$open = [
				'other'   => YSHtmlGuard::check_document( '說明 [acfx 與 [jet_engine_note', '', 'title' ),
				'literal' => YSHtmlGuard::check_document( '說明 &#x5B;acf', '', 'title' ),
			];
			$legacy = YSHtmlGuard::check_document( '新標題 [acf', '舊標題 [acf', 'title' );
			$ok     = [] === $miss && [] === $open['other'] && [] === $open['literal'] && is_array( $legacy ) && false !== strpos( implode( ' ', $legacy ), '既有內容含會讀資料的短代碼' );
			return $ok ? true : $e_json( [ 'passed' => $miss, 'open' => $open, 'legacy' => is_wp_error( $legacy ) ? $legacy->get_error_code() : $legacy ] );
		}
	);
	$e_try(
		'[16] 沒閉合的開頭 post-create 標題「ysmcp03-140e 前綴 [acf」→ ys_mcp_data_shortcode、沒有建立',
		static function () use ( $e_json, &$e_posts, $wpdb ) {
			$title = 'ysmcp03-140e 前綴 [acf';
			$r     = YSPostTools::create_post( [ 'post_type' => 'page', 'title' => $title, 'content' => '<!-- wp:paragraph --><p>ysmcp03</p><!-- /wp:paragraph -->' ] );
			$made  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", $title ) ) ); // phpcs:ignore WordPress.DB
			foreach ( $made as $id ) {
				$e_posts[] = $id; // 舊版建立了也要清掉。
			}
			return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && [] === $made ? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'created', $made ] );
		}
	);
	$e_try(
		'[16] 沒閉合的開頭 post-update 標題「ysmcp03-140e [jet_engine」→ ys_mcp_data_shortcode、標題沒動',
		static function () use ( $e_json, $e15legacy ) {
			$before = (string) get_post_field( 'post_title', $e15legacy );
			$r      = YSPostTools::update_post( [ 'post_id' => $e15legacy, 'title' => 'ysmcp03-140e [jet_engine' ] );
			clean_post_cache( $e15legacy );
			return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && get_post_field( 'post_title', $e15legacy ) === $before ? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'written', get_post_field( 'post_title', $e15legacy ) ] );
		}
	);
	$e_try(
		'[16] 沒閉合的開頭 post-meta-update 一般 meta（show_in_rest）寫「x [jet_engine」→ ys_mcp_data_shortcode、沒寫入',
		static function () use ( $e_json, $e15legacy ) {
			$key = 'ysmcp03_140e_note';
			register_post_meta( 'page', $key, [ 'show_in_rest' => true, 'single' => true, 'type' => 'string' ] );
			try {
				$r = YSPostMetaTools::update_meta( [ 'post_id' => $e15legacy, 'meta' => [ $key => 'x [jet_engine' ] ] );
			} finally {
				unregister_post_meta( 'page', $key );
			}
			$stored = get_post_meta( $e15legacy, $key, true );
			return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && '' === $stored ? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'written', $stored ] );
		}
	);
	$e_try(
		'[16] 沒閉合的開頭 element-insert 標題元件 title「ysmcp03 [acf」→ ys_mcp_data_shortcode、頁面沒動',
		static function () use ( $e15ins, $e15w, $e_json ) {
			[ $r, $same ] = $e15ins( $e15w( 'heading', [ 'title' => 'ysmcp03 [acf' ] ) );
			return $r['error'] && YSShortcodeGuard::CODE === $r['code'] && $same ? true : $e_json( [ 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
		}
	);

	// ═══════════════ 17. 第三次審查：實體與跳脫還原、包裝吞掉、巨集拼短代碼、結尾只寫名稱開頭、Elementor 開頭指紋數量 ═══════════════
	$e_use( $e_all( 'auto' ) );
	// 建一個 Elementor 頁面（直接寫 meta，當作管理員在編輯器做的）；回 [ 文章 ID, 放元件的父元素 ID ]。
	$e17write = static function ( int $pid, array $kids ) use ( $e_container ): void {
		update_post_meta( $pid, '_elementor_edit_mode', 'builder' );
		update_post_meta( $pid, '_elementor_template_type', 'wp-page' );
		update_post_meta(
			$pid,
			'_elementor_data',
			wp_slash(
				(string) wp_json_encode(
					'container' === $e_container
						? [ [ 'id' => 'e17c0', 'elType' => 'container', 'settings' => [], 'elements' => $kids ] ]
						: [ [ 'id' => 'e17c0', 'elType' => 'section', 'settings' => [], 'elements' => [ [ 'id' => 'e17ck', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => $kids ] ] ] ]
				)
			)
		);
		clean_post_cache( $pid );
	};
	$e17page = static function ( string $title, array $kids ) use ( $e_new_post, $e_container, $e17write ): array {
		$pid = $e_new_post( [ 'post_title' => $title, 'post_status' => 'publish' ] );
		$e17write( $pid, $kids );
		return [ $pid, 'container' === $e_container ? 'e17c0' : 'e17ck' ];
	};
	$e17opt = 'component="option" option_name="ysmcp03_140e_none"';
	$e_try(
		'[17] 示範（前台渲染）：Elementor 文字編輯器「[caption caption=\x5bjet_engine component=meta_field …\x5d]」「[caption caption=\x26#91;jet_engine …\x26#93;]」第一輪輸出 [jet_engine …]（後者是 do_shortcode 結尾把輸出裡的 &#91; 換回 [），the_content 第二輪 do_shortcode 就印出 meta 值',
		static function () use ( $e17page, $e17write, $e_render, $e_json ) {
			[ $pid ] = $e17page( 'ysmcp03-140e 跳脫示範', [] );
			update_post_meta( $pid, 'ysmcp03_140e_front', '前台 A 值 ysmcp03' );
			update_post_meta( $pid, 'ysmcp03_140e_front2', '前台 B 值 ysmcp03' );
			$e17write(
				$pid,
				[
					[ 'id' => 'e17t2', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>[caption width="1" caption="\x5bjet_engine component=meta_field post_id=' . $pid . ' field=ysmcp03_140e_front\x5d"]x[/caption]</p>' ], 'elements' => [] ],
					[ 'id' => 'e17t3', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>[caption width="1" caption="\x26#91;jet_engine component=meta_field post_id=' . $pid . ' field=ysmcp03_140e_front2\x26#93;"]y[/caption]</p>' ], 'elements' => [] ],
				]
			);
			$html  = $e_render( $pid );
			$twice = do_shortcode( $html ); // the_content 的 priority 11。
			$ok    = false === strpos( $html, '前台 A 值' ) && false === strpos( $html, '前台 B 值' ) && false !== strpos( $twice, '前台 A 值 ysmcp03' ) && false !== strpos( $twice, '前台 B 值 ysmcp03' );
			return $ok ? true : $e_json( [ 'first' => mb_substr( wp_strip_all_tags( $html ), 0, 300 ), 'second' => mb_substr( wp_strip_all_tags( $twice ), 0, 300 ) ] );
		}
	);
	$e_try(
		'[17] 1 共用檢查：[caption]x[/caption] &#91;jet_engine …]、&#091;acf …&#093;、caption="\x5bjet_engine …\x5d"、caption="\133acf …\135"、caption="\x26#91;jet_engine …"、<p>&#91;jet<x></x>_engine …]（kses 後再換實體）→ ys_mcp_data_shortcode；十六進位 &#x5B;jet_engine …]、&#x5b;acf] 照收',
		static function () use ( $e_json, $e17opt ) {
			$deny = [
				'entity'  => '<p>[caption]x[/caption] &#91;jet_engine ' . $e17opt . ']</p>',
				'zeros'   => '<p>&#091;acf field="ysmcp03_x" post_id="option"&#093;</p>',
				'hex-esc' => '[caption width="1" caption="\x5bjet_engine component=option option_name=ysmcp03_140e_none\x5d"]x[/caption]',
				'octal'   => '[caption width="1" caption="\133acf field=ysmcp03_x post_id=option\135"]x[/caption]',
				'amp-esc' => '[caption width="1" caption="\x26#91;jet_engine component=option option_name=ysmcp03_140e_none\x26#93;"]x[/caption]',
				'kses'    => '<p>&#91;jet<x></x>_engine ' . $e17opt . ']</p>',
			];
			$miss = [];
			foreach ( $deny as $label => $html ) {
				$r = YSHtmlGuard::check_document( $html, '', 'content' );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() ) {
					$miss[ $label ] = is_wp_error( $r ) ? $r->get_error_code() : $r;
				}
			}
			$open = [
				YSHtmlGuard::check_document( '<p>寫法：&#x5B;jet_engine ' . $e17opt . ']</p>', '', 'content' ),
				YSHtmlGuard::check_document( '<p>[caption]x[/caption] &#x5b;acf]</p>', '', 'content' ),
			];
			return [] === $miss && [ [], [] ] === $open ? true : $e_json( [ $miss, $open ] );
		}
	);
	$e_try(
		'[17] 1 element-insert 文字編輯器「[caption]x[/caption] &#91;jet_engine component=option …]」→ ys_mcp_data_shortcode、頁面沒動（舊版會寫進去）',
		static function () use ( $e15ins, $e15w, $e_json, $e17opt ) {
			[ $r, $same ] = $e15ins( $e15w( 'text-editor', [ 'editor' => '<p>[caption]x[/caption] &#91;jet_engine ' . $e17opt . ']</p>' ] ) );
			return $r['error'] && YSShortcodeGuard::CODE === $r['code'] && $same ? true : $e_json( [ 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
		}
	);
	$e_try(
		'[17] 1 element-insert 文字編輯器「[caption width=1 caption=\x5bjet_engine component=option …\x5d]x[/caption]」→ ys_mcp_data_shortcode、頁面沒動（舊版會寫進去）',
		static function () use ( $e15ins, $e15w, $e_json ) {
			[ $r, $same ] = $e15ins( $e15w( 'text-editor', [ 'editor' => '<p>[caption width="1" caption="\x5bjet_engine component=option option_name=ysmcp03_140e_none\x5d"]x[/caption]</p>' ] ) );
			return $r['error'] && YSShortcodeGuard::CODE === $r['code'] && $same ? true : $e_json( [ 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 300 ) ] );
		}
	);
	// 2：elementor-tag／elementor-template 的屬性吞掉被拒的短代碼。
	$e_try(
		'[17] 2 共用檢查：[elementor-tag [jet_engine component=option …]、[elementor-tag [acf …]、[elementor-template id=（已發布） [acf …]、[elementor-tag x="[jet_engine"] → ys_mcp_data_shortcode；一般 elementor-tag 照收',
		static function () use ( $e_json, $e17opt, $e15pub ) {
			$deny = [
				'tag-jet'  => '[elementor-tag [jet_engine ' . $e17opt . ']',
				'tag-acf'  => '[elementor-tag [acf field="ysmcp03_x" post_id="option"]',
				'tpl-acf'  => '[elementor-template id="' . $e15pub . '" [acf field="ysmcp03_x" post_id="option"]',
				'tag-open' => '[elementor-tag x="[jet_engine"] 之後',
			];
			$miss = [];
			foreach ( $deny as $label => $html ) {
				$r = YSHtmlGuard::check_document( $html, '', 'content' );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() ) {
					$miss[ $label ] = is_wp_error( $r ) ? $r->get_error_code() : $r;
				}
			}
			$open = YSHtmlGuard::check_document( '[elementor-tag id="a1" name="post-title" settings="%7B%7D"]', '', 'content' );
			return [] === $miss && [] === $open ? true : $e_json( [ $miss, $open ] );
		}
	);
	$e_try(
		'[17] 2 post-create 內容「[elementor-tag [jet_engine component=option …]」「[elementor-tag [acf …]」→ ys_mcp_data_shortcode、都沒有建立',
		static function () use ( $e_json, &$e_posts, $wpdb, $e17opt ) {
			$out = [];
			foreach ( [ 'jet' => '[elementor-tag [jet_engine ' . $e17opt . ']', 'acf' => '[elementor-tag [acf field="ysmcp03_x" post_id="option"]' ] as $label => $body ) {
				$title = 'ysmcp03-140e 包裝 ' . $label;
				$r     = YSPostTools::create_post( [ 'post_type' => 'page', 'title' => $title, 'content' => "<!-- wp:shortcode -->\n" . $body . "\n<!-- /wp:shortcode -->" ] );
				$made  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", $title ) ) ); // phpcs:ignore WordPress.DB
				foreach ( $made as $id ) {
					$e_posts[] = $id; // 舊版建立了也要清掉。
				}
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() || [] !== $made ) {
					$out[ $label ] = [ is_wp_error( $r ) ? $r->get_error_code() : 'created', $made ];
				}
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	// 3：巨集拼短代碼（JetEngine 會跑巨集＋短代碼的欄位）。[ 說明, 元件, 設定, 設定路徑 ]
	foreach (
		[
			[ 'Dynamic Field 格式 %%title%%jet_engine component=option …]%s（sprintf 把 %% 變 %，%title% 的值補上 [）', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%%title%%jet_engine ' . $e17opt . ']%s' ], 'dynamic_field_format' ],
			[ 'Multi-day Calendar event_content＝%title%ngine component=option …]（標題「[jet_e」補上開頭）', $e15mc, [ 'event_content' => '%title%ngine ' . $e17opt . ']' ], 'event_content' ],
			[ 'Multi-day Calendar dynamic_badge_color＝%title%cf field=… post_id=option]（標題「[a」）', $e15mc, [ 'use_dynamic_styles' => 'yes', 'dynamic_badge_color' => '%title%cf field="ysmcp03_x" post_id="option"]' ], 'dynamic_badge_color' ],
			[ 'Multi-day Calendar event_content＝<b>%title%_engine …]</b>（標題「[jet」接上 _engine）', $e15mc, [ 'event_content' => '<b>%title%_engine ' . $e17opt . ']</b>' ], 'event_content' ],
			[ 'Multi-day Calendar event_content＝[注意]&#91;jet_engine …]（do_shortcode 結尾把 &#91; 換回 [，輸出再跑一次）', $e15mc, [ 'event_content' => '[注意]&#91;jet_engine ' . $e17opt . ']' ], 'event_content' ],
			[ '誤擋可以接受：event_content＝%title%e（標題「[jet_engin」接上 e）', $e15mc, [ 'event_content' => '%title%e' ], 'event_content' ],
		] as [ $e_l, $e_w, $e_s, $e_path ]
	) {
		$e_try(
			'[17] 3 巨集拼短代碼：' . $e_l . ' → datasource_denied（' . $e_path . '）',
			static function () use ( $e_json, $e_w, $e_s, $e_path, $e_has_jet ) {
				if ( ! $e_has_jet ) {
					return [ 'skip' => '站上沒有 JetEngine' ];
				}
				$errors = YSElementorDataSources::check( $e_w, $e_s, 'h1' );
				return 'datasource_denied' === ( $errors[0]['code'] ?? '' ) && $e_path === ( $errors[0]['path'] ?? '' ) ? true : $e_json( $errors );
			}
		);
	}
	$e_try(
		'[17] 3 照收：event_content「<b>%title%</b> 第 %current_id% 號」、「%title% engine」、Dynamic Field 格式「<b>%s</b>（%%title%%）」、「%s km」',
		static function () use ( $e_json, $e_has_jet, $e15mc, $e15wf ) {
			if ( ! $e_has_jet ) {
				return [ 'skip' => '站上沒有 JetEngine' ];
			}
			$open = [
				YSElementorDataSources::check( $e15mc, [ 'event_content' => '<b>%title%</b> 第 %current_id% 號' ], 'h2' ),
				YSElementorDataSources::check( $e15mc, [ 'event_content' => '%title% engine' ], 'h3' ),
				YSElementorDataSources::check( $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '<b>%s</b>（%%title%%）' ], 'h4' ), // 第五次審查 F2：sprintf 欄位的巨集要寫 %%title%%。
				YSElementorDataSources::check( $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%s km' ], 'h5' ),
			];
			return [ [], [], [], [] ] === $open ? true : $e_json( $open );
		}
	);
	// 結尾只寫名稱開頭幾個字（「[jet_e」）：AI 做不出這種標題給 %title% 補。
	$e_try(
		'[17] 3 結尾只寫名稱開頭：標題「[jet_e」「新品 [ac」「x [elementor-ele」（第四次審查起結尾只有「[」的也擋）→ ys_mcp_data_shortcode；「[x」「[jet_e]」「中間 [ 元」照收',
		static function () use ( $e_json ) {
			$deny = [ '[jet_e', '新品 [ac', 'x [elementor-ele', '價格 [' ];
			$miss = [];
			foreach ( $deny as $title ) {
				$r = YSHtmlGuard::check_document( $title, '', 'title' );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() ) {
					$miss[ $title ] = is_wp_error( $r ) ? $r->get_error_code() : $r;
				}
			}
			$open = [ YSHtmlGuard::check_document( '價格 [ 元', '', 'title' ), YSHtmlGuard::check_document( '價格 [x', '', 'title' ), YSHtmlGuard::check_document( '[jet_e] 字面', '', 'title' ) ];
			return [] === $miss && [ [], [], [] ] === $open ? true : $e_json( [ $miss, $open ] );
		}
	);
	$e_try(
		'[17] 3 post-update 標題「ysmcp03-140e [jet_e」→ ys_mcp_data_shortcode、標題沒動',
		static function () use ( $e_json, $e15legacy ) {
			$before = (string) get_post_field( 'post_title', $e15legacy );
			$r      = YSPostTools::update_post( [ 'post_id' => $e15legacy, 'title' => 'ysmcp03-140e [jet_e' ] );
			clean_post_cache( $e15legacy );
			return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && get_post_field( 'post_title', $e15legacy ) === $before ? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'written', get_post_field( 'post_title', $e15legacy ) ] );
		}
	);
	// 小：Elementor 指紋——頁面上有舊的沒閉合開頭時，新的同類開頭不能不限數量。
	$e_try(
		'[17] Elementor 開頭指紋照數量：標題元件原本「ysmcp03 [acf」→ 改其他字照收並警告；同一個設定變兩個「[acf」→ 拒收；新插的元件寫「[acf」→ 拒收；頁面都沒動',
		static function () use ( $e17page, $e_call, $e_lock, $e_raw, $e_node, $e_json ) {
			[ $pid, $parent ] = $e17page( 'ysmcp03-140e 開頭指紋', [ [ 'id' => 'e17h1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03 [acf' ], 'elements' => [] ] ] );
			$a     = $e_call( 'element-set-content', [ 'post_id' => $pid, 'element_id' => 'e17h1', 'settings' => [ 'title' => 'ysmcp03 新 [acf' ] ] + $e_lock( $pid ) );
			$warn  = implode( ' ', (array) ( $a['data']['warnings'] ?? [] ) );
			$title = (string) ( $e_node( $pid, 'e17h1' )['settings']['title'] ?? '' );
			$raw   = $e_raw( $pid );
			$b     = $e_call( 'element-set-content', [ 'post_id' => $pid, 'element_id' => 'e17h1', 'settings' => [ 'title' => 'ysmcp03 [acf 與 [acf' ] ] + $e_lock( $pid ) );
			$c     = $e_call( 'element-insert', [ 'post_id' => $pid, 'parent_id' => $parent, 'element' => [ 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => '再一個 [acf' ] ] ] + $e_lock( $pid ) );
			$same  = $raw === $e_raw( $pid );
			$ok    = ! $a['error'] && 'ysmcp03 新 [acf' === $title && false !== strpos( $warn, '既有內容含會讀資料的短代碼' )
				&& $b['error'] && YSShortcodeGuard::CODE === $b['code'] && $c['error'] && YSShortcodeGuard::CODE === $c['code'] && $same;
			return $ok ? true : $e_json( [ $a['code'], mb_substr( $a['text'], 0, 200 ), $title, $b['code'], $c['code'], $same ] );
		}
	);

	// ═══════════════ 18. 第四次審查：[ 與名稱分兩段、巨集相鄰、sprintf 轉換、filter 名稱的字元、Listing Injections ═══════════════
	// 直接改標題（不經過 MCP、不留修訂版），示範與還原用。
	$e18title = static function ( int $pid, string $title ) use ( $wpdb ): void {
		$wpdb->update( $wpdb->posts, [ 'post_title' => $title ], [ 'ID' => $pid ] ); // phpcs:ignore WordPress.DB
		clean_post_cache( $pid );
	};
	$e18has  = null !== YSElementorDynamic::tag( 'post-title' );
	$e18text = static fn( string $id, array $settings ): array => [ 'id' => $id, 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '', '__dynamic__' => [ 'editor' => YSElementorDynamic::to_text( $id . 'd', 'post-title', $settings ) ] ], 'elements' => [] ];
	$e_try(
		'[18] 示範（前台渲染）：文字編輯器綁 post-title、before＝「[」，文章標題「jet_engine component=meta_field …]」→ 前台接起來執行、印出 meta 值；反方向（標題「x [」、after＝「jet_engine …]」）一樣',
		static function () use ( $e17page, $e17write, $e18title, $e18text, $e18has, $e_render, $e_json ) {
			if ( ! $e18has ) {
				return [ 'skip' => '站上沒有 Elementor 的 post-title 動態標籤' ];
			}
			$out = [];
			foreach ( [ 'before' => '前台 C 值 ysmcp03', 'after' => '前台 D 值 ysmcp03' ] as $side => $value ) {
				[ $pid ] = $e17page( 'ysmcp03-140e 分兩段 ' . $side, [] );
				update_post_meta( $pid, 'ysmcp03_140e_front', $value );
				$code = 'jet_engine component=meta_field post_id=' . $pid . ' field=ysmcp03_140e_front]';
				$e17write( $pid, [ $e18text( 'e18t' . $side, 'before' === $side ? [ 'before' => '[' ] : [ 'after' => $code ] ) ] );
				$e18title( $pid, 'before' === $side ? $code : 'ysmcp03-140e x [' );
				try {
					$html = $e_render( $pid );
				} finally {
					$e18title( $pid, 'ysmcp03-140e 分兩段 ' . $side ); // 清理只刪標題有前綴的，先改回來。
				}
				$out[ $side ] = false !== strpos( $html . do_shortcode( $html ), $value ) ? true : mb_substr( wp_strip_all_tags( $html ), 0, 200 );
			}
			return [ 'before' => true, 'after' => true ] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[18] A1 element-set-content 動態標籤 post-title：before「[」「x [ 」、after「jet_engine component=option …]」「ngine component=option …]」「cf field=… post_id=option]」、fallback「jet_engine …]」→ ys_mcp_data_shortcode、頁面沒動（舊版 before「[」會寫進去）；before「價格：」、after「（含稅）」「engines 說明」「e 元」照寫',
		static function () use ( $e17page, $e18has, $e_call, $e_lock, $e_raw, $e_json, $e17opt ) {
			if ( ! $e18has ) {
				return [ 'skip' => '站上沒有 Elementor 的 post-title 動態標籤' ];
			}
			[ $pid ] = $e17page( 'ysmcp03-140e 動態標籤邊界', [ [ 'id' => 'e18w1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>ysmcp03</p>' ], 'elements' => [] ] ] );
			$set     = static fn( array $s ): array => $e_call( 'element-set-content', [ 'post_id' => $pid, 'element_id' => 'e18w1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => $s ] ] ] + $e_lock( $pid ) );
			$bad     = [];
			foreach (
				[
					[ 'before' => '[' ],
					[ 'before' => 'x [ ' ],
					[ 'after' => 'jet_engine ' . $e17opt . ']' ],
					[ 'after' => 'ngine ' . $e17opt . ']' ],
					[ 'after' => 'cf field="ysmcp03_x" post_id="option"]' ],
					[ 'fallback' => 'jet_engine ' . $e17opt . ']' ],
				] as $s
			) {
				$raw = $e_raw( $pid );
				$r   = $set( $s );
				if ( ! $r['error'] || YSShortcodeGuard::CODE !== $r['code'] || $raw !== $e_raw( $pid ) ) {
					$bad[] = [ $s, $r['code'], $raw === $e_raw( $pid ) ];
				}
			}
			foreach ( [ [ 'before' => '價格：' ], [ 'after' => '（含稅）' ], [ 'after' => 'engines 說明' ], [ 'after' => 'e 元' ] ] as $s ) {
				$r = $set( $s );
				if ( $r['error'] ) {
					$bad[] = [ $s, $r['code'], mb_substr( $r['text'], 0, 200 ) ];
				}
			}
			return [] === $bad ? true : $e_json( $bad );
		}
	);
	$e_try(
		'[18] A1／A2 post-update 標題「jet_engine component=option …]」「ysmcp03-140e x [」「jet_engine component=meta_field … ] [」→ ys_mcp_data_shortcode、標題沒動（舊版寫得進去）',
		static function () use ( $e_json, $e15legacy, $e18title, $e17opt ) {
			$before = (string) get_post_field( 'post_title', $e15legacy );
			$bad    = [];
			foreach ( [ 'jet_engine ' . $e17opt . ']', 'ysmcp03-140e x [', 'jet_engine component=meta_field post_id=1 field=ysmcp03_x] [' ] as $title ) {
				$r = YSPostTools::update_post( [ 'post_id' => $e15legacy, 'title' => $title ] );
				clean_post_cache( $e15legacy );
				$now = (string) get_post_field( 'post_title', $e15legacy );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() || $now !== $before ) {
					$bad[] = [ $title, is_wp_error( $r ) ? $r->get_error_code() : 'written', $now ];
					$e18title( $e15legacy, $before ); // 舊版寫進去了：還原。
				}
			}
			return [] === $bad ? true : $e_json( $bad );
		}
	);
	$e_try(
		'[18] A 共用檢查：開頭是名稱（「  jet_engine …]」「<p>acf field=…]</p>」「jet-engine_data x]」、meta 值「acf …]」）、結尾單獨一個 [（「x [ 」「<p>說明 [</p>」）→ ys_mcp_data_shortcode；「ACF 教學」「acf 教學」「acf/testimonial」「jet_engine_note 說明」「acfx y」「jet-engine」「acf」「價格 [ 元」、ACF 區塊（屬性 name＝acf/testimonial）照收',
		static function () use ( $e_json, $e17opt ) {
			$deny = [
				'lead-space' => [ '  jet_engine ' . $e17opt . ']', 'title' ],
				'lead-tag'   => [ '<p>acf field="ysmcp03_x" post_id="option"]</p>', 'content' ],
				'lead-alias' => [ 'jet-engine_data source=x]', 'title' ],
				'tail-space' => [ 'x [ ', 'title' ],
				'tail-tag'   => [ '<p>說明 [</p>', 'content' ],
			];
			$miss = [];
			foreach ( $deny as $label => [ $text, $field ] ) {
				$r = YSHtmlGuard::check_document( $text, '', $field );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() ) {
					$miss[ $label ] = is_wp_error( $r ) ? $r->get_error_code() : $r;
				}
			}
			$meta = YSHtmlGuard::check_value( [ 'note' => 'acf field=ysmcp03_x post_id=option]' ], null, 'meta' );
			if ( ! is_wp_error( $meta ) || YSShortcodeGuard::CODE !== $meta->get_error_code() ) {
				$miss['meta'] = is_wp_error( $meta ) ? $meta->get_error_code() : $meta;
			}
			$open = [];
			foreach ( [ 'ACF 教學', 'acf 教學', 'acf/testimonial', 'jet_engine_note 說明', 'acfx y', 'jet-engine', 'acf', '價格 [ 元' ] as $text ) {
				$r = YSHtmlGuard::check_document( $text, '', 'title' );
				if ( [] !== $r ) {
					$open[ $text ] = is_wp_error( $r ) ? $r->get_error_code() : $r;
				}
			}
			$block = YSShortcodeGuard::check_document( '<!-- wp:acf/testimonial {"name":"acf/testimonial","data":{"quote":"ysmcp03"},"mode":"preview"} /-->', '', 'content' );
			if ( [] !== $block ) {
				$open['acf-block'] = is_wp_error( $block ) ? $block->get_error_code() : $block;
			}
			return [] === $miss && [] === $open ? true : $e_json( [ $miss, $open ] );
		}
	);
	// A2 與 (c)：巨集（或欄位值）相鄰。[ 說明, 元件, 設定, 設定路徑 ]
	foreach (
		[
			[ 'Dynamic Field 格式 %%title%%%%title%%%s（正規化後全是萬用字元）', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%%title%%%%title%%%s' ], 'dynamic_field_format' ],
			[ 'Dynamic Field 格式 %%title%% %s（中間只有空白）', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%%title%% %s' ], 'dynamic_field_format' ],
			[ 'Multi-day Calendar event_content＝%title% %current_id%', $e15mc, [ 'event_content' => '%title% %current_id%' ], 'event_content' ],
			// B：sprintf 欄位的其他轉換。
			[ 'Dynamic Field 格式 %\'[11sjet_engine component=option …]（用 [ 補齊寬度）', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%\'[11sjet_engine ' . $e17opt . ']' ], 'dynamic_field_format' ],
			[ 'Dynamic Field 格式 %c%s', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%c%s' ], 'dynamic_field_format' ],
			[ 'Dynamic Field 格式 %d %s', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%d %s' ], 'dynamic_field_format' ],
			[ 'Dynamic Field 格式 %5s', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%5s' ], 'dynamic_field_format' ],
			[ 'Dynamic Field 格式 %05.1f 與 %s', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%05.1f 與 %s' ], 'dynamic_field_format' ],
			[ 'Maps Listing 標記自訂輸出 %c', $e15map, [ 'marker_label_custom' => 'yes', 'marker_label_custom_output' => '%c' ], 'marker_label_custom_output' ],
		] as [ $e_l, $e_w, $e_s, $e_path ]
	) {
		$e_try(
			'[18] ' . $e_l . ' → datasource_denied（' . $e_path . '）',
			static function () use ( $e_json, $e_w, $e_s, $e_path, $e_has_jet ) {
				if ( ! $e_has_jet ) {
					return [ 'skip' => '站上沒有 JetEngine' ];
				}
				$errors = YSElementorDataSources::check( $e_w, $e_s, 'h18' );
				return 'datasource_denied' === ( $errors[0]['code'] ?? '' ) && $e_path === ( $errors[0]['path'] ?? '' ) ? true : $e_json( $errors );
			}
		);
	}
	$e_try(
		'[18] 照收：event_content「%title%」（預設值）、「%title%<br>%current_date%」；Dynamic Field 格式「%s」「%1$s 公里」「%2$s」「50%% %s」「<b>%s</b>（%%title%%）」；Maps 標記「%s km」（「%title%：%s」第五次審查起拒收，見 [19]）',
		static function () use ( $e_json, $e_has_jet, $e15mc, $e15wf, $e15map ) {
			if ( ! $e_has_jet ) {
				return [ 'skip' => '站上沒有 JetEngine' ];
			}
			$open = [];
			foreach ( [ '%title%', '%title%<br>%current_date%' ] as $s ) {
				$open[ 'mc ' . $s ] = YSElementorDataSources::check( $e15mc, [ 'event_content' => $s ], 'h18' );
			}
			foreach ( [ '%s', '%1$s 公里', '%2$s', '50%% %s', '<b>%s</b>（%%title%%）' ] as $s ) {
				$open[ 'wf ' . $s ] = YSElementorDataSources::check( $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => $s ], 'h18' );
			}
			$open['map'] = YSElementorDataSources::check( $e15map, [ 'marker_label_custom' => 'yes', 'marker_label_custom_output' => '%s km' ], 'h18' );
			return [] === array_filter( $open ) ? true : $e_json( array_filter( $open ) );
		}
	);
	$e_try(
		'[18] 小 3：filter 加的名稱「ysmcp03.x:y」：標題結尾「[ysmcp03.x」、開頭「ysmcp03.x:y a=1]」→ ys_mcp_data_shortcode（舊版只認 [\w-]）；「[ysmcp03.z」照收',
		static function () use ( $e_json ) {
			$add = static fn( $list ): array => array_merge( (array) $list, [ 'ysmcp03.x:y' ] );
			add_filter( YSShortcodeGuard::FILTER, $add );
			try {
				$a = YSHtmlGuard::check_document( 'ysmcp03 [ysmcp03.x', '', 'title' );
				$b = YSHtmlGuard::check_document( 'ysmcp03.x:y a=1]', '', 'title' );
				$c = YSHtmlGuard::check_document( 'ysmcp03 [ysmcp03.z', '', 'title' );
			} finally {
				remove_filter( YSShortcodeGuard::FILTER, $add );
			}
			$ok = is_wp_error( $a ) && YSShortcodeGuard::CODE === $a->get_error_code() && is_wp_error( $b ) && YSShortcodeGuard::CODE === $b->get_error_code() && [] === $c;
			return $ok ? true : $e_json( [ is_wp_error( $a ) ? $a->get_error_code() : $a, is_wp_error( $b ) ? $b->get_error_code() : $b, $c ] );
		}
	);
	// 4：JetEngine Listing Injections（插入的範本、依項目 meta 值的條件、靜態項目的情境）。
	$e18lh = post_type_exists( 'jet-engine' ) ? $e_new_post( [ 'post_title' => 'ysmcp03-140e 注入 不公開類型', 'post_type' => 'jet-engine', 'post_status' => 'publish' ] ) : 0;
	if ( $e18lh > 0 ) {
		update_post_meta( $e18lh, '_elementor_page_settings', [ 'listing_source' => 'posts', 'listing_post_type' => 'ysmcp03_140e_hidden' ] );
	}
	foreach (
		[
			[ '插入的範本列不公開的文章類型', [ 'item' => '__LH__' ], 'datasource_denied', 'item' ],
			[ '插入的範本不存在', [ 'item' => '999999999' ], 'datasource_not_found', 'item' ],
			[ '依 meta 值：鍵像個資 billing_phone', [ 'item' => '__LIST__', 'item_condition_type' => 'item_meta', 'meta_key' => 'billing_phone', 'meta_key_val' => '1' ], 'datasource_field_denied', 'meta_key' ],
			[ '依 meta 值：私有鍵 _edit_lock', [ 'item' => '__LIST__', 'item_condition_type' => 'item_meta', 'meta_key' => '_edit_lock', 'meta_key_val' => '1' ], 'datasource_field_not_found', 'meta_key' ],
			[ '依 meta 值：值寫短代碼', [ 'item' => '__LIST__', 'item_condition_type' => 'item_meta', 'meta_key' => 'ysmcp03_140e_plain', 'meta_key_val' => '[jet_engine component=option option_name=ysmcp03_140e_none]' ], 'datasource_denied', 'meta_key_val' ],
			[ '依 meta 值：值寫不開放的巨集', [ 'item' => '__LIST__', 'item_condition_type' => 'item_meta', 'meta_key' => 'ysmcp03_140e_plain', 'meta_key_val' => '%current_user_meta|billing_phone%' ], 'datasource_denied', 'meta_key_val' ],
			[ '靜態項目情境 current_user', [ 'item' => '__LIST__', 'static_item' => 'yes', 'static_item_context' => 'current_user' ], 'datasource_denied', 'static_item_context' ],
		] as [ $e_l, $e_row, $e_code, $e_key ]
	) {
		$e_try(
			'[18] 4 Listing Injections：' . $e_l . ' → ' . $e_code . '（injection_items[0].' . $e_key . '）',
			static function () use ( $e_json, $e_has_jet, $e_list, $e18lh, $e_row, $e_code, $e_key ) {
				if ( ! $e_has_jet || $e_list <= 0 || $e18lh <= 0 ) {
					return [ 'skip' => '站上沒有 JetEngine listing' ];
				}
				$row    = str_replace( [ '__LH__', '__LIST__' ], [ (string) $e18lh, (string) $e_list ], $e_row );
				$errors = YSElementorDataSources::check( 'jet-listing-grid', [ 'lisitng_id' => (string) $e_list, 'inject_alternative_items' => 'yes', 'injection_items' => [ $row ] ], 'li18' );
				return $e_code === ( $errors[0]['code'] ?? '' ) && 'injection_items[0].' . $e_key === ( $errors[0]['path'] ?? '' ) ? true : $e_json( $errors );
			}
		);
	}
	$e_try(
		'[18] 4 Listing Injections 照收：插入公開範本、依 meta 值（站上有的一般鍵、值 %current_id%）、依分類、靜態項目情境 default_object',
		static function () use ( $e_json, $e_has_jet, $e_list ) {
			if ( ! $e_has_jet || $e_list <= 0 ) {
				return [ 'skip' => '站上沒有 JetEngine listing' ];
			}
			$rows   = [
				[ 'item' => (string) $e_list, 'item_condition_type' => 'item_meta', 'meta_key' => 'ysmcp03_140e_plain', 'meta_key_compare' => '=', 'meta_key_val' => '%current_id%' ],
				[ 'item' => (string) $e_list, 'item_condition_type' => 'has_terms', 'tax' => 'category', 'terms' => '1' ],
				[ 'item' => (string) $e_list, 'static_item' => 'yes', 'static_item_context' => 'default_object' ],
			];
			$errors = YSElementorDataSources::check( 'jet-listing-grid', [ 'lisitng_id' => (string) $e_list, 'inject_alternative_items' => 'yes', 'injection_items' => $rows ], 'li18' );
			return [] === $errors ? true : $e_json( $errors );
		}
	);
	// ─── 19：第五次審查（F2 sprintf 欄位不收原文巨集、低 4 開頭與邊界看過濾後的樣子、JetEngine Gutenberg 區塊）───
	// F2：sprintf 欄位（Dynamic Field 格式、Maps 標記自訂輸出）原文只收 %%、%s、%n$s；巨集要寫 %%title%%。[ 說明, 元件, 設定, 設定路徑 ]
	foreach (
		[
			[ 'Dynamic Field 格式 %title%：%s（原文巨集）', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%title%：%s' ], 'dynamic_field_format' ],
			[ 'Dynamic Field 格式 <b>%s</b>（%title%）', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '<b>%s</b>（%title%）' ], 'dynamic_field_format' ],
			[ 'Dynamic Field 格式 %current_id%1$\'[1.0sjet_engine component=option …]%1$s（%c 轉換、巨集結尾的 % 接成 %1$\'[1.0s 輸出 [）', $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => '%current_id%1$\'[1.0sjet_engine component=option page=ysmcp03_140e_p field=ysmcp03_140e_f]%1$s' ], 'dynamic_field_format' ],
			[ 'Maps Listing 標記自訂輸出 %current_id% km %s', $e15map, [ 'marker_label_custom' => 'yes', 'marker_label_custom_output' => '%current_id% km %s' ], 'marker_label_custom_output' ],
		] as [ $e_l, $e_w, $e_s, $e_path ]
	) {
		$e_try(
			'[19] F2 ' . $e_l . ' → datasource_denied（' . $e_path . '）',
			static function () use ( $e_json, $e_w, $e_s, $e_path, $e_has_jet ) {
				if ( ! $e_has_jet ) {
					return [ 'skip' => '站上沒有 JetEngine' ];
				}
				$errors = YSElementorDataSources::check( $e_w, $e_s, 'h19' );
				return 'datasource_denied' === ( $errors[0]['code'] ?? '' ) && $e_path === ( $errors[0]['path'] ?? '' ) ? true : $e_json( $errors );
			}
		);
	}
	$e_try(
		'[19] F2 照收：Dynamic Field 格式「<b>%s</b>（%%title%%）」「%%current_id%% 號：%s」「%1$s 公里」；Maps 標記「%s km」',
		static function () use ( $e_json, $e_has_jet, $e15wf, $e15map ) {
			if ( ! $e_has_jet ) {
				return [ 'skip' => '站上沒有 JetEngine' ];
			}
			$open = [];
			foreach ( [ '<b>%s</b>（%%title%%）', '%%current_id%% 號：%s', '%1$s 公里' ] as $s ) {
				$open[ $s ] = YSElementorDataSources::check( $e15wf, [ 'dynamic_field_custom' => 'yes', 'dynamic_field_format' => $s ], 'h19' );
			}
			$open['map'] = YSElementorDataSources::check( $e15map, [ 'marker_label_custom' => 'yes', 'marker_label_custom_output' => '%s km' ], 'h19' );
			return [] === array_filter( $open ) ? true : $e_json( array_filter( $open ) );
		}
	);
	// 低 4：開頭是名稱、after 的邊界，也看拿掉反斜線、stripcslashes、拿掉標籤之後的樣子（跟 filtered_views() 同一組）。
	$e_try(
		'[19] 低 4 開頭是名稱（過濾後）：標題「\\jet_engine component=option …]」「\\x6aet_engine component=option …]」、meta「\\acf field=… post_id=option]」→ ys_mcp_data_shortcode（舊版只看原文與拿掉標籤）',
		static function () use ( $e_json, $e17opt ) {
			$miss = [];
			foreach ( [ '\\jet_engine ' . $e17opt . ']', '\\x6aet_engine ' . $e17opt . ']' ] as $title ) {
				$r = YSHtmlGuard::check_document( $title, '', 'title' );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() ) {
					$miss[ $title ] = is_wp_error( $r ) ? $r->get_error_code() : $r;
				}
			}
			$meta = YSHtmlGuard::check_value( [ 'note' => '\\acf field=ysmcp03_x post_id=option]' ], null, 'meta' );
			if ( ! is_wp_error( $meta ) || YSShortcodeGuard::CODE !== $meta->get_error_code() ) {
				$miss['meta'] = is_wp_error( $meta ) ? $meta->get_error_code() : $meta;
			}
			return [] === $miss ? true : $e_json( $miss );
		}
	);
	$e_try(
		'[19] 低 4 動態標籤 after「<i></i>ngine component=option …]」「\\ngine component=option …]」→ ys_mcp_data_shortcode、頁面沒動；after「<i></i>engines 說明」照寫',
		static function () use ( $e17page, $e18has, $e_call, $e_lock, $e_raw, $e_json, $e17opt ) {
			if ( ! $e18has ) {
				return [ 'skip' => '站上沒有 Elementor 的 post-title 動態標籤' ];
			}
			[ $pid ] = $e17page( 'ysmcp03-140e 邊界過濾後', [ [ 'id' => 'e19w1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>ysmcp03</p>' ], 'elements' => [] ] ] );
			$set     = static fn( array $s ): array => $e_call( 'element-set-content', [ 'post_id' => $pid, 'element_id' => 'e19w1', 'dynamic' => [ 'editor' => [ 'tag' => 'post-title', 'settings' => $s ] ] ] + $e_lock( $pid ) );
			$bad     = [];
			foreach ( [ [ 'after' => '<i></i>ngine ' . $e17opt . ']' ], [ 'after' => '\\ngine ' . $e17opt . ']' ] ] as $s ) {
				$raw = $e_raw( $pid );
				$r   = $set( $s );
				if ( ! $r['error'] || YSShortcodeGuard::CODE !== $r['code'] || $raw !== $e_raw( $pid ) ) {
					$bad[] = [ $s, $r['code'], $raw === $e_raw( $pid ) ];
				}
			}
			$r = $set( [ 'after' => '<i></i>engines 說明' ] );
			if ( $r['error'] ) {
				$bad[] = [ 'engines', $r['code'], mb_substr( $r['text'], 0, 200 ) ];
			}
			return [] === $bad ? true : $e_json( $bad );
		}
	);
	// 範圍查核：JetEngine 的 Gutenberg 區塊（屬性直接決定讀什麼，MCP 不檢查區塊屬性）→ 新的拒收；舊的、屬性沒改的照收並警告。
	$e19blk   = '<!-- wp:jet-engine/dynamic-field {"dynamic_field_source":"meta","dynamic_field_post_meta_custom":"_billing_phone"} /-->';
	$e19old   = $e19blk . "\n\n<!-- wp:paragraph -->\n<p>ysmcp03 舊區塊文章</p>\n<!-- /wp:paragraph -->";
	$e19post  = $e_new_post( [ 'post_title' => 'ysmcp03-140e 舊 JetEngine 區塊', 'post_content' => $e19old ] );
	$e_try(
		'[19] JetEngine 區塊：post-update 加 jet-engine/dynamic-field、jet-engine/listing-grid → ys_mcp_data_shortcode、內容沒動（舊版寫得進去）；option 值裡的區塊也擋',
		static function () use ( $e_json, $e15legacy, $wpdb ) {
			clean_post_cache( $e15legacy );
			$before = (string) get_post_field( 'post_content', $e15legacy );
			$bad    = [];
			foreach (
				[
					'<!-- wp:jet-engine/dynamic-field {"dynamic_field_source":"object","object_context":"current_user","dynamic_field_post_object":"user_email"} /-->',
					'<!-- wp:jet-engine/listing-grid {"lisitng_id":"1"} /-->',
				] as $blk
			) {
				$r = YSPostTools::update_post( [ 'post_id' => $e15legacy, 'content' => $before . "\n\n" . $blk ] );
				clean_post_cache( $e15legacy );
				$now = (string) get_post_field( 'post_content', $e15legacy );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() || $now !== $before ) {
					$bad[] = [ $blk, is_wp_error( $r ) ? $r->get_error_code() : 'written', $now === $before ];
					$wpdb->update( $wpdb->posts, [ 'post_content' => $before ], [ 'ID' => $e15legacy ] ); // phpcs:ignore WordPress.DB -- 舊版寫進去了：還原。
					clean_post_cache( $e15legacy );
				}
			}
			$opt = YSHtmlGuard::check_value( [ 'content' => '<!-- wp:jet-engine/dynamic-image {"dynamic_image_source":"user_avatar"} /-->' ], null, 'value' );
			if ( ! is_wp_error( $opt ) || YSShortcodeGuard::CODE !== $opt->get_error_code() ) {
				$bad[] = [ 'option', is_wp_error( $opt ) ? $opt->get_error_code() : $opt ];
			}
			return [] === $bad ? true : $e_json( $bad );
		}
	);
	$e_try(
		'[19] JetEngine 區塊：本來就有的照收並警告（加別的段落）；改了它的屬性 → ys_mcp_data_shortcode、內容沒動',
		static function () use ( $e_json, $e19post, $e19old, $e19blk ) {
			$para = "<!-- wp:paragraph -->\n<p>ysmcp03 新段落</p>\n<!-- /wp:paragraph -->";
			$a    = YSPostTools::update_post( [ 'post_id' => $e19post, 'content' => $e19old . "\n\n" . $para ] );
			clean_post_cache( $e19post );
			$mid  = (string) get_post_field( 'post_content', $e19post );
			$b    = YSPostTools::update_post( [ 'post_id' => $e19post, 'content' => str_replace( '_billing_phone', '_billing_email', $mid ) ] );
			clean_post_cache( $e19post );
			$end  = (string) get_post_field( 'post_content', $e19post );
			$warn = is_array( $a ) ? implode( ' ', (array) ( $a['warnings'] ?? [] ) ) : '';
			return is_array( $a ) && false !== strpos( $warn, 'wp:jet-engine/dynamic-field' ) && false !== strpos( $mid, 'ysmcp03 新段落' ) && false !== strpos( $mid, $e19blk )
				&& is_wp_error( $b ) && YSShortcodeGuard::CODE === $b->get_error_code() && $end === $mid
				? true : $e_json( [ is_wp_error( $a ) ? $a->get_error_code() . '：' . $a->get_error_message() : $warn, is_wp_error( $b ) ? $b->get_error_code() : 'written', $end === $mid ] );
		}
	);

	/* ───── 20 第五次審查 F1：其他把 AI 給的字串寫進 meta／option／term／user 的路徑 ───── */
	$g_sc   = static fn( $r ): bool => is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code();
	$g_code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . mb_substr( $r->get_error_message(), 0, 160 ) : ( is_array( $r ) ? 'array' : (string) wp_json_encode( $r ) );
	$g_has  = static fn( $r ): bool => is_wp_error( $r ) && false !== strpos( $r->get_error_message() . wp_json_encode( $r->get_error_data(), JSON_UNESCAPED_UNICODE ), '有會讀資料的短代碼' );
	$g_new  = 'ysmcp03 [jet_engine component=option page=ysmcp03_140e_p field=ysmcp03_140e_f]';
	$g_acf  = 'ysmcp03 [acf field="ysmcp03_140e_x" post_id="option"]';
	$g_old  = 'ysmcp03 舊 [acf field="ysmcp03_140e_old" post_id="option"]';
	$g_rm   = class_exists( '\RankMath\Helper' );
	$g_pid  = 0;
	if ( $g_rm ) {
		$g_made = wp_insert_post(
			[
				'post_title'  => 'ysmcp03-140e RM 文章',
				'post_status' => 'draft',
				'post_type'   => 'post',
			],
			true
		);
		$g_pid  = is_wp_error( $g_made ) ? 0 : (int) $g_made;
		if ( $g_pid > 0 ) {
			$e_posts[] = $g_pid;
		}
	}
	$g_made = wp_insert_attachment(
		[
			'post_title'     => 'ysmcp03-140e 圖 20',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'guid'           => home_url( '/wp-content/uploads/ysmcp03-140e-20.png' ),
		],
		'ysmcp03-140e-20.png',
		0,
		true
	);
	$g_att  = is_wp_error( $g_made ) ? 0 : (int) $g_made;
	if ( $g_att > 0 ) {
		$e_posts[] = $g_att;
	}
	$e_try(
		'[20] F1 Rank Math 文章 SEO：title、description、breadcrumb_title、focus_keywords 有會讀資料的短代碼 → ys_mcp_data_shortcode、沒有寫入（舊版寫得進去）',
		static function () use ( $g_rm, $g_pid, $g_sc, $g_code, $g_new, $g_acf ) {
			if ( ! $g_rm || $g_pid <= 0 ) {
				return [ 'skip' => '沒有 Rank Math' ];
			}
			$meta = [
				'title'            => 'rank_math_title',
				'description'      => 'rank_math_description',
				'breadcrumb_title' => 'rank_math_breadcrumb_title',
				'focus_keywords'   => 'rank_math_focus_keyword',
			];
			$bad  = [];
			foreach ( [ 'title' => $g_new, 'description' => $g_acf, 'breadcrumb_title' => $g_new, 'focus_keywords' => [ $g_acf ] ] as $field => $value ) {
				$got = \YangSheep\MCP\Tools\RankMath\YSRankMathTools::seo_get( [ 'post_id' => $g_pid ] );
				$r   = \YangSheep\MCP\Tools\RankMath\YSRankMathTools::seo_update( [ 'post_id' => $g_pid, 'expected_hash' => is_array( $got ) ? (string) $got['hash'] : '', $field => $value ] );
				$left = metadata_exists( 'post', $g_pid, $meta[ $field ] );
				if ( ! $g_sc( $r ) || $left ) {
					$bad[] = [ $field, $g_code( $r ), $left ];
					delete_post_meta( $g_pid, $meta[ $field ] );
				}
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[20] F1 Rank Math 文章 SEO：本來就有短代碼的標題原樣送回 → 照收並警告「既有內容」，一起改的描述寫進去',
		static function () use ( $g_rm, $g_pid, $g_code, $g_old ) {
			if ( ! $g_rm || $g_pid <= 0 ) {
				return [ 'skip' => '沒有 Rank Math' ];
			}
			update_post_meta( $g_pid, 'rank_math_title', wp_slash( $g_old ) );
			try {
				$got  = \YangSheep\MCP\Tools\RankMath\YSRankMathTools::seo_get( [ 'post_id' => $g_pid ] );
				$r    = \YangSheep\MCP\Tools\RankMath\YSRankMathTools::seo_update(
					[
						'post_id'       => $g_pid,
						'expected_hash' => is_array( $got ) ? (string) $got['hash'] : '',
						'title'         => $g_old,
						'description'   => 'ysmcp03 描述 20',
					]
				);
				$warn = is_array( $r ) ? implode( ' ', (array) ( $r['warnings'] ?? [] ) ) : '';
				$desc = (string) get_post_meta( $g_pid, 'rank_math_description', true );
				return is_array( $r ) && false !== strpos( $warn, '既有內容' ) && 'ysmcp03 描述 20' === $desc ? true : $g_code( $r ) . ' ' . $warn . ' ' . $desc;
			} finally {
				delete_post_meta( $g_pid, 'rank_math_title' );
				delete_post_meta( $g_pid, 'rank_math_description' );
			}
		}
	);
	$e_try(
		'[20] F1 Rank Math 分類項目、作者、社群分享、全站設定：有會讀資料的短代碼 → ys_mcp_data_shortcode、沒有寫入（舊版寫得進去）；canonical 經 esc_url_raw 後沒有 [ ]',
		static function () use ( $g_rm, $g_pid, $g_sc, $g_code, $g_new, $g_acf, &$e_users ) {
			if ( ! $g_rm || $g_pid <= 0 ) {
				return [ 'skip' => '沒有 Rank Math' ];
			}
			$bad  = [];
			$term = wp_insert_term( 'ysmcp03-140e RM 分類', 'category' );
			$tid  = is_array( $term ) ? (int) $term['term_id'] : 0;
			try {
				$got = $tid > 0 ? \YangSheep\MCP\Tools\RankMath\YSRankMathTermTools::get( [ 'taxonomy' => 'category', 'term_id' => $tid ] ) : new \WP_Error( 'x', '建立分類失敗' );
				if ( is_wp_error( $got ) ) {
					$bad[] = [ 'term-get', $g_code( $got ) ];
				} else {
					$r = \YangSheep\MCP\Tools\RankMath\YSRankMathTermTools::update( [ 'taxonomy' => 'category', 'term_id' => $tid, 'expected_hash' => (string) $got['hash'], 'description' => $g_acf ] );
					if ( ! $g_sc( $r ) || metadata_exists( 'term', $tid, 'rank_math_description' ) ) {
						$bad[] = [ 'term', $g_code( $r ) ];
					}
				}
			} finally {
				if ( $tid > 0 ) {
					wp_delete_term( $tid, 'category' );
				}
			}
			$uid = wp_insert_user(
				[
					'user_login' => 'ysmcp03-140e-ra',
					'user_email' => 'ysmcp03-140e-ra@example.com',
					'user_pass'  => wp_generate_password( 24 ),
					'role'       => 'author',
				]
			);
			if ( is_wp_error( $uid ) ) {
				$bad[] = [ 'user', $g_code( $uid ) ];
			} else {
				$e_users[] = (int) $uid;
				$blocked   = \YangSheep\MCP\Tools\RankMath\YSRankMathAuthorTools::write_blocked();
				$got       = \YangSheep\MCP\Tools\RankMath\YSRankMathAuthorTools::get( [ 'user_id' => (int) $uid ] );
				if ( null === $blocked && is_array( $got ) ) {
					$r = \YangSheep\MCP\Tools\RankMath\YSRankMathAuthorTools::update( [ 'user_id' => (int) $uid, 'expected_hash' => (string) $got['hash'], 'title' => $g_new ] );
					if ( ! $g_sc( $r ) || metadata_exists( 'user', (int) $uid, 'rank_math_title' ) ) {
						$bad[] = [ 'author', $g_code( $r ) ];
					}
				} else {
					echo '      （作者：' . ( null !== $blocked ? $blocked->get_error_code() : $g_code( $got ) ) . '，略過這一段）' . "\n";
				}
			}
			$got = \YangSheep\MCP\Tools\RankMath\YSRankMathSocialTools::get( [ 'post_id' => $g_pid ] );
			$r   = \YangSheep\MCP\Tools\RankMath\YSRankMathSocialTools::update( [ 'post_id' => $g_pid, 'expected_hash' => is_array( $got ) ? (string) $got['hash'] : '', 'facebook_title' => $g_new ] );
			if ( ! $g_sc( $r ) || metadata_exists( 'post', $g_pid, 'rank_math_facebook_title' ) ) {
				$bad[] = [ 'social', $g_code( $r ) ];
				delete_post_meta( $g_pid, 'rank_math_facebook_title' );
			}
			$got = \YangSheep\MCP\Tools\RankMath\YSRankMathSettingsTools::get( [ 'group' => 'knowledge_graph' ] );
			$r   = \YangSheep\MCP\Tools\RankMath\YSRankMathSettingsTools::plan( [ 'group' => 'knowledge_graph', 'expected_hash' => is_array( $got ) ? (string) ( $got['hash'] ?? '' ) : '', 'settings' => [ 'website_name' => $g_new ] ] );
			if ( ! $g_sc( $r ) ) {
				$bad[] = [ 'settings', $g_code( $r ) ];
			}
			// canonical、選單網址、外部商品網址都過 esc_url_raw：[ ] 會變成 %5B %5D，拼不出短代碼（所以這些不另外檢查）。
			$r = \YangSheep\MCP\Tools\RankMath\YSRankMathTools::validate_canonical( home_url( '/ysmcp03-140e/[jet_engine' . "\u{00A0}" . 'component=option]/' ) );
			if ( ! is_string( $r ) || false !== strpos( $r, '[' ) || false !== strpos( $r, ']' ) ) {
				$bad[] = [ 'canonical', $g_code( $r ) ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[20] F1 posts-import：rank_math.title、featured_image.alt 有會讀資料的短代碼 → 驗證就擋（舊版照收）；一般文字、本來就有的替代文字照收',
		static function () use ( $g_rm, $g_att, $g_has, $g_code, $g_new, $g_acf, $g_old ) {
			if ( $g_att <= 0 ) {
				return '建立測試圖片失敗';
			}
			$base  = [
				'import_key' => 'ysmcp03-140e-g20',
				'title'      => 'ysmcp03-140e 匯入 20',
				'post_type'  => 'post',
			];
			$bad   = [];
			$cases = [ 'featured_image.alt' => [ 'featured_image' => [ 'attachment_id' => $g_att, 'alt' => $g_new ] ] ];
			if ( $g_rm ) {
				$cases['rank_math.title'] = [ 'rank_math' => [ 'title' => $g_acf ] ];
			}
			foreach ( $cases as $k => $extra ) {
				$r = \YangSheep\MCP\Tools\Core\YSPostImportTools::validate( [ 'rows' => [ $base + $extra ] ] );
				if ( ! $g_has( $r ) ) {
					$bad[] = [ $k, $g_code( $r ) ];
				}
			}
			$r = \YangSheep\MCP\Tools\Core\YSPostImportTools::validate( [ 'rows' => [ $base + [ 'featured_image' => [ 'attachment_id' => $g_att, 'alt' => 'ysmcp03 替代文字 [ 1 ]' ] ] ] ] );
			if ( true !== $r ) {
				$bad[] = [ 'plain', $g_code( $r ) ];
			}
			update_post_meta( $g_att, '_wp_attachment_image_alt', wp_slash( $g_old ) );
			try {
				$r = \YangSheep\MCP\Tools\Core\YSPostImportTools::validate( [ 'rows' => [ $base + [ 'featured_image' => [ 'attachment_id' => $g_att, 'alt' => $g_old ] ] ] ] );
				if ( true !== $r ) {
					$bad[] = [ 'legacy', $g_code( $r ) ];
				}
			} finally {
				delete_post_meta( $g_att, '_wp_attachment_image_alt' );
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[20] F1 products-import：sku、屬性名稱與選項、要新建的分類名稱、圖片替代文字、rank_math 有會讀資料的短代碼 → 那一列不合格（舊版照收）；一般值照收',
		static function () use ( $g_rm, $g_att, $g_new, $g_acf ) {
			if ( ! class_exists( 'WooCommerce' ) ) {
				return [ 'skip' => '沒有 WooCommerce' ];
			}
			$name  = 'ysmcp03-140e 商品 20';
			$cases = [
				'sku'          => [ 'sku' => 'ysmcp03-140e-g20 [jet_engine component=option page=p field=f]', 'name' => $name ],
				'屬性名稱'     => [ 'sku' => 'ysmcp03-140e-g20a', 'name' => $name, 'attributes' => [ [ 'name' => $g_acf, 'options' => [ 'S' ] ] ] ],
				'屬性選項'     => [ 'sku' => 'ysmcp03-140e-g20b', 'name' => $name, 'attributes' => [ [ 'name' => 'ysmcp03 尺寸', 'options' => [ 'S', $g_acf ] ] ] ],
				'新分類名稱'   => [ 'sku' => 'ysmcp03-140e-g20c', 'name' => $name, 'categories' => [ 'ysmcp03-140e-g20 > ' . $g_new ] ],
				'圖片替代文字' => [ 'sku' => 'ysmcp03-140e-g20d', 'name' => $name, 'images' => [ [ 'attachment_id' => $g_att, 'alt' => $g_new ] ] ],

			];
			if ( $g_rm ) {
				$cases['rank_math.title']          = [ 'sku' => 'ysmcp03-140e-g20f', 'name' => $name, 'rank_math' => [ 'title' => $g_acf ] ];
				$cases['rank_math.focus_keywords'] = [ 'sku' => 'ysmcp03-140e-g20g', 'name' => $name, 'rank_math' => [ 'focus_keywords' => [ $g_acf ] ] ];
			}
			$bad = [];
			foreach ( $cases as $label => $row ) {
				\YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools::forget();
				$r    = \YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools::preview_tool( [ 'rows' => [ $row ], 'create_missing_terms' => true ] );
				$pr   = is_array( $r ) ? (array) ( $r['rows'][0] ?? [] ) : [];
				$errs = implode( ' ', (array) ( $pr['errors'] ?? [] ) );
				if ( 'error' !== ( $pr['action'] ?? '' ) || false === strpos( $errs, '有會讀資料的短代碼' ) ) {
					$bad[] = [ $label, $pr['action'] ?? ( is_wp_error( $r ) ? $r->get_error_code() : '?' ), mb_substr( $errs, 0, 200 ) ];
				}
			}
			\YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools::forget();
			$ok = \YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools::preview_tool(
				[
					'rows' => [
						[
							'sku'        => 'ysmcp03-140e-g20ok',
							'name'       => $name . ' OK',
							'attributes' => [ [ 'name' => 'ysmcp03 尺寸', 'options' => [ 'S', 'M' ] ] ],
							'images'     => [ [ 'attachment_id' => $g_att, 'alt' => 'ysmcp03 替代文字 [ 1 ]' ] ],
						],
					],
				]
			);
			if ( 'create' !== ( $ok['rows'][0]['action'] ?? '' ) ) {
				$bad[] = [ 'plain', $ok['rows'][0]['action'] ?? '?', implode( ' ', (array) ( $ok['rows'][0]['errors'] ?? [] ) ) ];
			}
			\YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools::forget();
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[20] F1 退款原因、優惠券代碼、新使用者姓名、YS CART 改生日原因：有會讀資料的短代碼 → 驗證就擋 ys_mcp_data_shortcode（舊版照收）；一般文字照收',
		static function () use ( $g_sc, $g_code, $g_new, $g_acf ) {
			$bad = [];
			if ( function_exists( 'wc_get_orders' ) ) {
				$oids = wc_get_orders(
					[
						'limit'  => 1,
						'return' => 'ids',
					]
				); // 只讀：退款的驗證不寫任何東西。
				if ( is_array( $oids ) && isset( $oids[0] ) ) {
					$r = \YangSheep\MCP\Tools\WooCommerce\YSWooOrderTools::validate_refund( [ 'order_id' => (int) $oids[0], 'amount' => '1', 'reason' => $g_acf ] );
					if ( ! $g_sc( $r ) ) {
						$bad[] = [ 'refund', $g_code( $r ) ];
					}
					$r = \YangSheep\MCP\Tools\WooCommerce\YSWooOrderTools::validate_refund( [ 'order_id' => (int) $oids[0], 'amount' => '1', 'reason' => 'ysmcp03 退款原因 [ 1 ]' ] );
					if ( $g_sc( $r ) ) {
						$bad[] = [ 'refund-plain', $g_code( $r ) ];
					}
				}
				$r = \YangSheep\MCP\Tools\WooCommerce\YSWooCouponTools::validate_upsert( [ 'code' => 'ysmcp03-140e [jet_engine component=option page=p field=f]', 'discount_type' => 'percent', 'amount' => '10' ] );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ 'coupon', $g_code( $r ) ];
				}
				$r = \YangSheep\MCP\Tools\WooCommerce\YSWooCouponTools::validate_upsert( [ 'code' => 'ysmcp03-140e-g20', 'discount_type' => 'percent', 'amount' => '10' ] );
				if ( $g_sc( $r ) ) {
					$bad[] = [ 'coupon-plain', $g_code( $r ) ];
				}
			}
			$user = [
				'username' => 'ysmcp03-140e-u20',
				'email'    => 'ysmcp03-140e-u20@example.com',
			];
			foreach ( [ 'first_name' => $g_acf, 'display_name' => $g_new ] as $key => $value ) {
				$r = \YangSheep\MCP\Tools\Core\YSUserTools::validate_create( $user + [ $key => $value ] );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ 'user.' . $key, $g_code( $r ) ];
				}
			}
			$r = \YangSheep\MCP\Tools\Core\YSUserTools::validate_create( $user + [ 'display_name' => 'ysmcp03 小明 [ 1 ]' ] );
			if ( true !== $r ) {
				$bad[] = [ 'user-plain', $g_code( $r ) ];
			}
			$plan = new \ReflectionMethod( \YangSheep\MCP\Tools\YSCart\YSCartCustomerTools::class, 'plan_birthday' );
			$plan->setAccessible( true );
			$r = $plan->invoke( null, [ 'customer_id' => 999999999, 'birthday' => '2000-01-01', 'reason' => $g_acf ] );
			if ( ! $g_sc( $r ) ) {
				$bad[] = [ 'yscart-birthday', $g_code( $r ) ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[20] F1 選單名稱、Blocksy 其他字串鍵與網址鍵：有會讀資料的短代碼 → 擋下、沒有建立（舊版建得出來）；Blocksy 本來就有的照收並警告；選單網址經 esc_url_raw 後沒有 [',
		static function () use ( $g_sc, $g_code, $g_new ) {
			$bad  = [];
			$name = 'ysmcp03-140e [jet_engine component=option page=p field=f]';
			$r    = \YangSheep\MCP\Tools\Core\YSMenuTools::create_menu( [ 'name' => $name ] );
			if ( is_array( $r ) && (int) ( $r['menu_id'] ?? 0 ) > 0 ) {
				$menu = wp_get_nav_menu_object( (int) $r['menu_id'] );
				if ( $menu instanceof \WP_Term && 0 === strpos( $menu->name, 'ysmcp03-140e' ) ) {
					wp_delete_nav_menu( (int) $r['menu_id'] ); // 舊版建出來了：刪掉。
				}
			}
			if ( ! $g_sc( $r ) ) {
				$bad[] = [ 'menu-name', $g_code( $r ) ];
			}
			$r = \YangSheep\MCP\Tools\Core\YSMenuTools::clean_url( 'https://example.com/ysmcp03-140e/[jet_engine' . "\u{00A0}" . 'component=option]' );
			if ( ! is_string( $r ) || false !== strpos( $r, '[' ) ) {
				$bad[] = [ 'menu-url（esc_url_raw 應把 [ 換成 %5B）', $g_code( $r ) ];
			}
			$w   = \YangSheep\MCP\Tools\Blocksy\YSBlocksyWhitelist::class;
			$out = $w::check( 'blog_structure', $g_new, 'grid', null );
			if ( [] === $out['errors'] || 'unsafe' !== $out['errors'][0]['kind'] || false === strpos( $out['errors'][0]['message'], '短代碼' ) ) {
				$bad[] = [ 'blocksy-other', $out ];
			}
			$out = $w::check( 'blog_structure', [ 'button_link' => 'https://example.com/ysmcp03-140e/[jet_engine]' ], [], null );
			if ( [] === $out['errors'] || 'unsafe' !== $out['errors'][0]['kind'] ) {
				$bad[] = [ 'blocksy-url', $out ];
			}
			$out = $w::check( 'blog_structure', 'b ' . $g_new, 'a ' . $g_new, null );
			if ( [] !== $out['errors'] || false === strpos( implode( ' ', $out['warnings'] ), '既有內容' ) ) {
				$bad[] = [ 'blocksy-legacy', $out ];
			}
			$out = $w::check( 'blog_structure', 'grid', 'simple', null );
			if ( [] !== $out['errors'] ) {
				$bad[] = [ 'blocksy-plain', $out ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);

	/* ───── 21 第六次審查 B1：網址的帳號密碼段、主機藏短代碼（esc_url_raw 只把路徑之後的 [ ] 換成 %5B %5D） ───── */
	$h_nb   = "\u{00A0}";
	// 名稱後面接「=1」（do_shortcode 抓名稱停在 =；名稱後面直接接 NBSP 會被當成名稱的一部分而不執行），屬性之間用 NBSP（短代碼解析當空白）。
	$h_ui   = 'https://[jet_engine=1' . $h_nb . 'component=meta_field' . $h_nb . 'post_id=1' . $h_nb . 'field=ysmcp03_140e_x]@example.com/';
	$h_host = 'https://[jet_engine=1' . $h_nb . 'component=option' . $h_nb . 'page=ysmcp03_140e_p' . $h_nb . 'field=ysmcp03_140e_f]/';
	$h_bare = 'https://[ysmcp03-140e]@example.com/'; // 名稱不在清單裡：只靠「帳號密碼段有方括號」擋。
	$e_try(
		'[21] B1 YSShortcodeGuard::check_url：esc_url_raw 之後帳號密碼段、主機還留著 [ ]（含 NBSP）→ 拒收；路徑的 [ ] 清理成 %5B、IPv6 位址、一般網址照收；原樣送回的舊值照收並警告；還沒清理的值空白隔開主機也擋',
		static function () use ( $g_sc, $g_code, $h_ui, $h_host, $h_bare ) {
			if ( ! method_exists( YSShortcodeGuard::class, 'check_url' ) ) {
				return '沒有 YSShortcodeGuard::check_url';
			}
			$bad = [];
			foreach ( [ 'userinfo' => $h_ui, 'host' => $h_host, 'bare' => $h_bare, 'relative' => '//[ysmcp03]@example.com/x' ] as $label => $url ) {
				$clean = esc_url_raw( $url );
				if ( false === strpos( $clean, '[' ) ) {
					$bad[] = [ 'esc_url_raw 已經編碼（前提不成立）', $label, $clean ];
				}
				$r = YSShortcodeGuard::check_url( $clean, '', 'url' );
				if ( ! $g_sc( $r ) || false === strpos( $r->get_error_message(), '方括號' ) ) {
					$bad[] = [ $label, $g_code( $r ) ];
				}
			}
			foreach ( [ 'https://example.com/ysmcp03-140e/[jet_engine' . "\u{00A0}" . 'component=option]', 'http://[::1]:8080/ysmcp03-140e', 'https://u@[2001:db8::1]/ysmcp03', 'https://example.com/ysmcp03-140e/?a=[1]', 'mailto:ysmcp03@example.com', '#ysmcp03' ] as $url ) {
				$r = YSShortcodeGuard::check_url( esc_url_raw( $url ), '', 'url' );
				if ( [] !== $r ) {
					$bad[] = [ 'ok', $url, $g_code( $r ) ];
				}
			}
			$clean = esc_url_raw( $h_ui );
			$r     = YSShortcodeGuard::check_url( $clean, $clean, 'url' );
			if ( ! is_array( $r ) || false === strpos( implode( ' ', $r ), '既有' ) ) {
				$bad[] = [ 'legacy', $g_code( $r ) ];
			}
			$r = YSShortcodeGuard::check_url( esc_url_raw( $h_host ), $clean, 'url' );
			if ( ! $g_sc( $r ) ) {
				$bad[] = [ 'legacy+new', $g_code( $r ) ];
			}
			// 還沒清理、存檔時才 esc_url_raw 的值（例 YS CART 自己存）：主機中間有空白，清理後變 %20，方括號還在主機裡。
			$raw = 'https://example.com ysmcp03[x]';
			$r   = YSShortcodeGuard::check_value( $raw, null, 'url' );
			if ( false === strpos( esc_url_raw( $raw ), '[' ) || ! $g_sc( $r ) ) {
				$bad[] = [ 'raw-space', esc_url_raw( $raw ), $g_code( $r ) ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[21] B1 選單自訂網址：帳號密碼段、方括號主機藏短代碼（屬性用 NBSP 隔開）、帳號密碼段只有方括號 → menu-item-add、menu-item-update 擋下 ys_mcp_data_shortcode、沒有寫入（舊版寫得進去，存的網址還是 [ ]）；一般網址、IPv6 照收；本來就有的原樣送回照收並警告',
		static function () use ( $g_sc, $g_code, $h_ui, $h_host, $h_bare ) {
			$bad  = [];
			$menu = wp_create_nav_menu( 'ysmcp03-140e 選單 21' );
			if ( is_wp_error( $menu ) ) {
				return 'menu：' . $menu->get_error_message();
			}
			try {
				foreach ( [ 'userinfo' => $h_ui, 'host' => $h_host, 'bare' => $h_bare ] as $label => $url ) {
					$r = \YangSheep\MCP\Tools\Core\YSMenuTools::add_item( [ 'menu_id' => $menu, 'type' => 'custom', 'title' => 'ysmcp03 21 ' . $label, 'url' => $url ] );
					if ( ! $g_sc( $r ) ) {
						$bad[] = [ 'add.' . $label, $g_code( $r ), is_array( $r ) ? (string) ( $r['item']['url'] ?? '' ) : '' ];
					}
				}
				$ok  = \YangSheep\MCP\Tools\Core\YSMenuTools::add_item( [ 'menu_id' => $menu, 'type' => 'custom', 'title' => 'ysmcp03 21 ok', 'url' => 'https://example.com/ysmcp03-140e/' ] );
				$six = \YangSheep\MCP\Tools\Core\YSMenuTools::add_item( [ 'menu_id' => $menu, 'type' => 'custom', 'title' => 'ysmcp03 21 v6', 'url' => 'http://[::1]:8080/ysmcp03-140e' ] );
				$iid = is_array( $ok ) ? (int) ( $ok['item']['id'] ?? 0 ) : 0;
				if ( $iid <= 0 || ! is_array( $six ) ) {
					$bad[] = [ 'plain', $g_code( $ok ), $g_code( $six ) ];
				} else {
					$r = \YangSheep\MCP\Tools\Core\YSMenuTools::update_item( [ 'item_id' => $iid, 'url' => $h_ui ] );
					$now = (string) get_post_meta( $iid, '_menu_item_url', true );
					if ( ! $g_sc( $r ) || 'https://example.com/ysmcp03-140e/' !== $now ) {
						$bad[] = [ 'update', $g_code( $r ), $now ];
					}
					update_post_meta( $iid, '_menu_item_url', esc_url_raw( $h_ui ) ); // 模擬網站原本就有的網址。
					$r = \YangSheep\MCP\Tools\Core\YSMenuTools::update_item( [ 'item_id' => $iid, 'url' => $h_ui, 'title' => 'ysmcp03 21 改' ] );
					if ( ! is_array( $r ) || false === strpos( implode( ' ', (array) ( $r['warnings'] ?? [] ) ), '既有' ) ) {
						$bad[] = [ 'legacy', $g_code( $r ), is_array( $r ) ? $r['warnings'] ?? null : null ];
					}
					$r = \YangSheep\MCP\Tools\Core\YSMenuTools::update_item( [ 'item_id' => $iid, 'url' => $h_host ] );
					if ( ! $g_sc( $r ) ) {
						$bad[] = [ 'legacy→new', $g_code( $r ) ];
					}
				}
				$left = [];
				foreach ( (array) wp_get_nav_menu_items( $menu, [ 'post_status' => 'any' ] ) as $item ) {
					$left[] = (string) $item->url;
				}
				if ( 2 !== count( $left ) ) {
					$bad[] = [ 'items', $left ];
				}
			} finally {
				$obj = wp_get_nav_menu_object( $menu );
				if ( $obj instanceof \WP_Term && 'ysmcp03-140e 選單 21' === $obj->name ) {
					wp_delete_nav_menu( $menu );
				}
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[21] B1 products-import external_url：帳號密碼段、方括號主機藏短代碼、帳號密碼段只有方括號 → 那一列不合格（舊版照收，清理後還是 [ ]）；一般網址照收；商品本來就有的網址原樣送回照收並警告、換成別的拒收',
		static function () use ( $h_ui, $h_host, $h_bare ) {
			if ( ! class_exists( 'WooCommerce' ) ) {
				return [ 'skip' => '沒有 WooCommerce' ];
			}
			$t   = \YangSheep\MCP\Tools\WooCommerce\Import\YSWooImportTools::class;
			$bad = [];
			$row = static function ( array $r ) use ( $t ): array {
				$t::forget();
				$out = $t::preview_tool( [ 'rows' => [ $r ] ] );
				$t::forget();
				$pr = is_array( $out ) ? (array) ( $out['rows'][0] ?? [] ) : [];
				return [ (string) ( $pr['action'] ?? ( is_wp_error( $out ) ? $out->get_error_code() : '?' ) ), implode( ' ', (array) ( $pr['errors'] ?? [] ) ), implode( ' ', (array) ( $pr['warnings'] ?? [] ) ) ];
			};
			foreach ( [ 'userinfo' => $h_ui, 'host' => $h_host, 'bare' => $h_bare ] as $label => $url ) {
				[ $action, $errs ] = $row( [ 'sku' => 'ysmcp03-140e-h21' . $label, 'name' => 'ysmcp03-140e 商品 21', 'type' => 'external', 'external_url' => $url ] );
				if ( 'error' !== $action || false === strpos( $errs, 'external_url' ) || false === strpos( $errs, '沒有寫入' ) ) {
					$bad[] = [ $label, $action, mb_substr( $errs, 0, 200 ) ];
				}
			}
			[ $action, $errs ] = $row( [ 'sku' => 'ysmcp03-140e-h21ok', 'name' => 'ysmcp03-140e 商品 21', 'type' => 'external', 'external_url' => 'https://example.com/ysmcp03-140e/[1]' ] );
			if ( 'create' !== $action ) {
				$bad[] = [ 'plain', $action, $errs ];
			}
			$p = new \WC_Product_External();
			$p->set_name( 'ysmcp03-140e 商品 21 舊' );
			$p->set_sku( 'ysmcp03-140e-h21old' );
			$p->set_status( 'draft' );
			$p->set_product_url( esc_url_raw( $h_ui ) ); // 模擬網站原本就有的網址。
			$pid = (int) $p->save();
			try {
				[ $action, $errs, $warn ] = $row( [ 'sku' => 'ysmcp03-140e-h21old', 'external_url' => $h_ui, 'button_text' => 'ysmcp03 去買' ] );
				if ( 'update' !== $action || false === strpos( $warn, '既有' ) ) {
					$bad[] = [ 'legacy', $action, $errs, $warn ];
				}
				[ $action, $errs ] = $row( [ 'sku' => 'ysmcp03-140e-h21old', 'external_url' => $h_host ] );
				if ( 'error' !== $action || false === strpos( $errs, '沒有寫入' ) ) {
					$bad[] = [ 'legacy→new', $action, $errs ];
				}
			} finally {
				$post = get_post( $pid );
				if ( $post instanceof \WP_Post && 0 === strpos( $post->post_title, 'ysmcp03-140e' ) ) {
					wp_delete_post( $pid, true );
				}
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[21] B1 Elementor 按鈕連結：帳號密碼段藏短代碼、帳號密碼段只有方括號 → element-set-content 擋下 ys_mcp_data_shortcode、頁面沒動（後者舊版寫得進去）',
		static function () use ( $e_call, $e_lock, $e_raw, $e_json, $e_page, $h_ui, $h_bare ) {
			$before = $e_raw( $e_page );
			$out    = [];
			foreach ( [ 'userinfo' => $h_ui, 'bare' => $h_bare ] as $label => $url ) {
				$r = $e_call( 'element-set-content', [ 'post_id' => $e_page, 'element_id' => 'e140b1', 'settings' => [ 'link' => [ 'url' => $url ] ] ] + $e_lock( $e_page ) );
				if ( ! $r['error'] || YSShortcodeGuard::CODE !== $r['code'] ) {
					$out[] = [ $label, $r['code'], mb_substr( $r['text'], 0, 200 ) ];
				}
			}
			$same = $before === $e_raw( $e_page );
			return [] === $out && $same ? true : $e_json( [ 'written' => ! $same, $out ] );
		}
	);
	$e_try(
		'[21] S1 訂單改狀態附帶的備註有會讀資料的短代碼 → 驗證就擋 ys_mcp_data_shortcode（舊版照收）；一般備註照收',
		static function () use ( $g_sc, $g_code, $g_acf ) {
			if ( ! function_exists( 'wc_get_orders' ) ) {
				return [ 'skip' => '沒有 WooCommerce' ];
			}
			$oids = wc_get_orders(
				[
					'limit'  => 1,
					'return' => 'ids',
					'status' => [ 'wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-failed' ],
				]
			); // 只讀：改狀態的驗證不寫任何東西。
			if ( ! is_array( $oids ) || ! isset( $oids[0] ) ) {
				return [ 'skip' => '沒有訂單' ];
			}
			$order = wc_get_order( (int) $oids[0] );
			$cur   = $order ? $order->get_status() : '';
			$to    = 'on-hold' === $cur ? 'processing' : 'on-hold';
			$base  = [ 'order_id' => (int) $oids[0], 'expected_status' => $cur, 'new_status' => $to ];
			$a     = \YangSheep\MCP\Tools\WooCommerce\YSWooOrderTools::validate_status( $base + [ 'note' => $g_acf ] );
			$b     = \YangSheep\MCP\Tools\WooCommerce\YSWooOrderTools::validate_status( $base + [ 'note' => 'ysmcp03 改狀態 [ 1 ]' ] );
			return $g_sc( $a ) && true === $b ? true : (string) wp_json_encode( [ $cur, $to, $g_code( $a ), $g_code( $b ) ], JSON_UNESCAPED_UNICODE );
		}
	);

	/* ───── 22 第七次審查 X1、X2：存原值、輸出時才 esc_url 的網址；core/navigation-link 輸出前 rawurldecode ───── */
	$x_att = 'component=meta_field' . $h_nb . 'post_id=1' . $h_nb . 'field=ysmcp03_140e_x]@example.com/';
	$x_enc = 'component=meta_field%C2%A0post_id=1%C2%A0field=ysmcp03_140e_x';
	$x_bad = [
		'caret'     => 'https:^//[jet^_engine=1' . $h_nb . $x_att,
		'quote'     => 'htt"ps://[jet"_engine=1' . $h_nb . $x_att,
		'braces'    => 'https:{}//[jet{}_engine=1' . $h_nb . $x_att,
		'backtick'  => 'https:`//[jet`_engine=1' . $h_nb . $x_att,
		'semicolon' => 'https;//[jet^_engine=1' . $h_nb . $x_att,
		'%0a'       => 'https:%0a//[jet^_engine=1' . $h_nb . $x_att,
		'newline'   => "https:\n//[jet\n_engine=1" . $h_nb . $x_att,
		'no-scheme' => '[jet^_engine=1' . $h_nb . $x_att,
		'colon'     => '[jet^_engine=1' . $h_nb . 'component=meta_field' . $h_nb . 'post_id=1:2' . $h_nb . 'field=ysmcp03_140e_x]@example.com/',
		'slash'     => '/{}/[jet^_engine=1' . $h_nb . $x_att,
		'bare'      => 'https:^//[ysmcp03]@example.com/',
		'x2'        => 'https://%5Bjet_engine=1%C2%A0' . $x_enc . '%5D@example.com/?a=%2520',
		'x2-lower'  => 'https://%5bjet_engine=1%c2%a0' . $x_enc . '%5d@example.com/?a=%2520',
		'x2-bare'   => 'https://%5Bysmcp03%5D@example.com/',
		'x2-host'   => 'https://%5Bysmcp03%5D/',
	];
	$e_try(
		'[22] X1／X2 YSShortcodeGuard：esc_url 會刪的字元（^ " {} ` 換行、%0a、;//）拆開名稱與 scheme://、沒有 scheme、帳號密碼段的 %5B %5D（含小寫）→ 拒收；一般文字、程式碼註解、路徑與查詢字串的 %5B、IPv6 照收；原樣送回的舊值照收並警告',
		static function () use ( $g_sc, $g_code, $x_bad ) {
			$bad = [];
			foreach ( $x_bad as $label => $value ) {
				$r = YSShortcodeGuard::check_value( $value, null, 'url' );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ $label, $g_code( $r ) ];
				}
			}
			foreach (
				[
					'https://example.com/ysmcp03-140e/?q=%5B1%5D',
					'https://example.com/ysmcp03-140e/%5Bysmcp03%5D',
					'http://[::1]:8080/ysmcp03-140e',
					"// 說明 [1]\nvar a = [1];",
					"https://example.com\n[ysmcp03] 說明",
					'限時 "特價" {ysmcp03} [ysmcp03]',
					'<p>看 https://example.com/[ysmcp03] 的 "說明"</p>',
					'mailto:ysmcp03@example.com?subject=[ysmcp03]',
				] as $ok
			) {
				$r = YSShortcodeGuard::check_value( $ok, null, 'url' );
				if ( [] !== $r ) {
					$bad[] = [ 'ok', $ok, $g_code( $r ) ];
				}
			}
			$r = YSShortcodeGuard::check_value( $x_bad['caret'], $x_bad['caret'], 'url' );
			if ( ! is_array( $r ) || false === strpos( implode( ' ', $r ), '既有' ) ) {
				$bad[] = [ 'legacy', $g_code( $r ) ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[22] X1／X2 文章內容的 core/navigation-link、core/navigation-submenu、core/social-link 的 url 屬性（存原值，輸出時才 esc_url）→ post-create 驗證就擋 ys_mcp_data_shortcode（舊版照收）',
		static function () use ( $g_sc, $g_code, $x_bad ) {
			$blk   = static fn( string $name, array $attrs ): string => '<!-- wp:' . $name . ' ' . serialize_block_attributes( $attrs ) . ' /-->';
			$cases = [
				'navigation-link caret'  => '<!-- wp:navigation -->' . $blk( 'navigation-link', [ 'label' => 'ysmcp03', 'url' => $x_bad['caret'], 'kind' => 'custom' ] ) . '<!-- /wp:navigation -->',
				'navigation-link x2'     => '<!-- wp:navigation -->' . $blk( 'navigation-link', [ 'label' => 'ysmcp03', 'url' => $x_bad['x2'], 'kind' => 'custom' ] ) . '<!-- /wp:navigation -->',
				'navigation-submenu'     => '<!-- wp:navigation --><!-- wp:navigation-submenu ' . serialize_block_attributes( [ 'label' => 'ysmcp03', 'url' => $x_bad['braces'], 'kind' => 'custom' ] ) . ' --><!-- /wp:navigation-submenu --><!-- /wp:navigation -->',
				'social-link caret'      => '<!-- wp:social-links --><ul class="wp-block-social-links">' . $blk( 'social-link', [ 'url' => $x_bad['caret'], 'service' => 'facebook' ] ) . '</ul><!-- /wp:social-links -->',
				'social-link colon'      => '<!-- wp:social-links --><ul class="wp-block-social-links">' . $blk( 'social-link', [ 'url' => $x_bad['colon'], 'service' => 'facebook' ] ) . '</ul><!-- /wp:social-links -->',
				'navigation-link quote'  => '<!-- wp:navigation -->' . $blk( 'navigation-link', [ 'label' => 'ysmcp03', 'url' => $x_bad['quote'], 'kind' => 'custom' ] ) . '<!-- /wp:navigation -->',
			];
			$bad = [];
			foreach ( $cases as $label => $content ) {
				$r = \YangSheep\MCP\Tools\Core\YSPostTools::validate_create( [ 'post_type' => 'page', 'title' => 'ysmcp03-140e 22', 'content' => $content ] );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ $label, $g_code( $r ) ];
				}
			}
			$r = \YangSheep\MCP\Tools\Core\YSPostTools::validate_create( [ 'post_type' => 'page', 'title' => 'ysmcp03-140e 22', 'content' => '<!-- wp:navigation -->' . $blk( 'navigation-link', [ 'label' => 'ysmcp03', 'url' => 'https://example.com/ysmcp03-140e/?q=%5B1%5D', 'kind' => 'custom' ] ) . '<!-- /wp:navigation -->' ] );
			if ( true !== $r ) {
				$bad[] = [ 'plain', $g_code( $r ) ];
			}
			// 本來就在內容裡的（沒有變動）照收並警告；同一頁另外加一個新的才擋。
			$old = $cases['navigation-link x2'];
			$r   = YSShortcodeGuard::check_document( $old . '<!-- wp:paragraph --><p>ysmcp03</p><!-- /wp:paragraph -->', $old, 'content' );
			if ( ! is_array( $r ) || [] === $r ) {
				$bad[] = [ 'legacy', $g_code( $r ) ];
			}
			$r = YSShortcodeGuard::check_document( $old . $cases['navigation-link caret'], $old, 'content' );
			if ( ! $g_sc( $r ) ) {
				$bad[] = [ 'legacy+new', $g_code( $r ) ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[22] X1 Elementor element-insert 的連結控制項（按鈕 link、圖示清單 repeater 的 link；存原值，輸出時才 esc_url）→ ys_mcp_data_shortcode、頁面沒動（舊版寫得進去）',
		static function () use ( $e15ins, $e15w, $e_json, $x_bad ) {
			$out = [];
			foreach (
				[
					'button'    => $e15w( 'button', [ 'text' => 'ysmcp03 X1', 'link' => [ 'url' => $x_bad['caret'] ] ] ),
					'icon-list' => $e15w( 'icon-list', [ 'icon_list' => [ [ 'text' => 'ysmcp03 X1', 'link' => [ 'url' => $x_bad['braces'] ] ] ] ] ),
				] as $label => $element
			) {
				if ( ! YSElementorRules::widget_type( (string) $element['widgetType'] ) ) {
					continue;
				}
				[ $r, $same ] = $e15ins( $element );
				if ( ! $r['error'] || YSShortcodeGuard::CODE !== $r['code'] || ! $same ) {
					$out[] = [ $label, 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 200 ) ];
				}
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[22] X1 Blocksy 網址鍵：「/{}/[jet^_engine=1 …]@…」（Blocksy 照原字串存，esc_url 刪掉 { } ^ 之後變成 //[jet_engine=1 …]@…）→ unsafe（舊版照收）',
		static function () use ( $x_bad ) {
			$out = \YangSheep\MCP\Tools\Blocksy\YSBlocksyWhitelist::check( 'blog_structure', [ 'button_link' => $x_bad['slash'] ], [], null );
			return [] !== $out['errors'] && 'unsafe' === $out['errors'][0]['kind'] ? true : (string) wp_json_encode( $out, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[22] X1／X2 navigation-create 的 markup、navigation-link-add 的 url（%5B…%5D@，輸出前 rawurldecode）→ ys_mcp_data_shortcode、沒有寫入（舊版寫得進去）',
		static function () use ( $g_sc, $g_code, $x_bad ) {
			$bad = [];
			$nid = wp_insert_post(
				[
					'post_title'   => 'ysmcp03-140e 導覽 22',
					'post_type'    => 'wp_navigation',
					'post_status'  => 'publish',
					'post_content' => '',
				],
				true
			);
			if ( is_wp_error( $nid ) ) {
				return 'navigation：' . $nid->get_error_message();
			}
			try {
				$r = \YangSheep\MCP\Tools\Core\YSNavigationTools::create(
					[
						'title'  => 'ysmcp03-140e 導覽 22b',
						'markup' => '<!-- wp:navigation-link ' . serialize_block_attributes( [ 'label' => 'ysmcp03', 'url' => $x_bad['caret'], 'kind' => 'custom' ] ) . ' /-->',
					]
				);
				if ( is_array( $r ) && (int) ( $r['navigation_id'] ?? 0 ) > 0 ) {
					$made = get_post( (int) $r['navigation_id'] );
					if ( $made instanceof \WP_Post && 0 === strpos( $made->post_title, 'ysmcp03-140e' ) ) {
						wp_delete_post( $made->ID, true ); // 舊版建出來了：刪掉。
					}
				}
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ 'create', $g_code( $r ) ];
				}
				foreach ( [ 'x2', 'x2-lower' ] as $label ) {
					$r = \YangSheep\MCP\Tools\Core\YSNavigationTools::add_link(
						[
							'navigation_id' => (int) $nid,
							'expected_hash' => md5( \YangSheep\MCP\Tools\Core\YSContentWriter::stored_content( (int) $nid ) ),
							'label'         => 'ysmcp03',
							'url'           => $x_bad[ $label ],
						]
					);
					if ( ! $g_sc( $r ) ) {
						$bad[] = [ 'add_link ' . $label, $g_code( $r ) ];
					}
				}
				clean_post_cache( (int) $nid );
				$left = (string) get_post_field( 'post_content', (int) $nid );
				if ( '' !== trim( $left ) ) {
					$bad[] = [ 'written', mb_substr( $left, 0, 200 ) ];
				}
			} finally {
				$nav = get_post( (int) $nid );
				if ( $nav instanceof \WP_Post && 'ysmcp03-140e 導覽 22' === $nav->post_title ) {
					wp_delete_post( (int) $nid, true );
				}
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);

	/* ───── 23 短代碼過濾器補審 A～E ───── */
	$y_tail = 'component=meta_field' . $h_nb . 'post_id=1' . $h_nb . 'field=ysmcp03_140e_x]';
	$y_bad  = [
		// A：esc_url（display）先把 & 換成 &#038;、' 換成 &#039;，# 讓前段只到「http://x&」；前段在後面又出現，str_replace 之後對不回去，
		// 路徑的方括號整段都不編碼（^ 會被 esc_url 刪掉；名稱後面接 = 才會被 do_shortcode 認成名稱，屬性用 U+00A0 隔開）。
		// 存的值（db）前段是「http://x&y」只出現一次、方括號會編碼；輸出（display）前段是「http://x&」、出現兩次，不編碼。
		'A amp'      => 'http://x&y/[jet^_engine=1' . $h_nb . $y_tail . 'http://x&/',
		'A quote'    => "http://x'y/[jet^_engine=1" . $h_nb . $y_tail . "http://x'/",
		'A repeat'   => 'http://x/[jet^_engine=1' . $h_nb . $y_tail . 'http://x/',
		// C：JetEngine 先 html_entity_decode 再 esc_url_raw。
		'C hex'      => 'https://&#x5B;jet_engine=1&#xA0;component=meta_field&#xA0;post_id=1&#xA0;field=ysmcp03_140e_x&#x5D;@example.com/',
		'C named'    => 'https://&lsqb;jet_engine=1&nbsp;component=meta_field&nbsp;post_id=1&nbsp;field=ysmcp03_140e_x&rsqb;@example.com/',
		'C bare'     => 'https://&#x5B;ysmcp03&#x5D;@example.com/',
		// D：核心 [caption] 沒有 caption／width 時原樣回傳包住的內容。
		'D caption'  => '[jet[caption]_engine component=meta_field post_id=1 field=ysmcp03_140e_x][/caption]',
		'D caption2' => 'ysmcp03 [ac[caption]f field="ysmcp03_140e_x" post_id="option"][/caption]',
	];
	if ( shortcode_exists( 'elementor-template' ) ) {
		$y_bad['D empty'] = '[jet[elementor-template id="999999999"]_engine component=meta_field post_id=1 field=ysmcp03_140e_x]';
	}
	$y_ctx = static fn( string $attrs ): string => '<!-- wp:paragraph --><p data-wp-interactive="ysmcp03x" ' . $attrs . ' data-wp-text="context.v">ysmcp03</p><!-- /wp:paragraph -->';
	$e_try(
		'[23] A／C／D YSShortcodeGuard：esc_url 顯示用轉換後前段重複出現、JetEngine 解實體後的網址、[caption] 包住後半段名稱 → 拒收；照字面的 &#x5B;、一般的 [caption]、一般網址照收',
		static function () use ( $g_sc, $g_code, $y_bad ) {
			$bad = [];
			foreach ( $y_bad as $label => $value ) {
				$r = YSShortcodeGuard::check_value( $value, null, 'v' );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ $label, $g_code( $r ) ];
				}
			}
			foreach (
				[
					'ysmcp03 &#x5B;jet_engine component=option page=ysmcp03_140e_p field=ysmcp03_140e_f]',
					'<p>照字面 &#x5B;acf field="ysmcp03_140e_x"]</p>',
					'[caption id="ysmcp03" align="alignnone" width="300"]<img src="https://example.com/a.jpg" alt=""> ysmcp03 [/caption]',
					'https://example.com/ysmcp03-140e/?a=1&b=[2]',
					"https://example.com/ysmcp03-140e/it's",
				] as $ok
			) {
				$r = YSShortcodeGuard::check_value( $ok, null, 'v' );
				if ( [] !== $r ) {
					$bad[] = [ 'ok', $ok, $g_code( $r ) ];
				}
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[23] B HTML 屬性解開實體（十六進位、HTML5 具名、JSON \u005b）後的短代碼、新的 data-wp-context → 拒收（post-create 驗證也擋）；原本就有的 data-wp-context 照收並警告；文字裡照字面的 &#x5B; 照收',
		static function () use ( $g_sc, $g_code, $y_ctx ) {
			$bad   = [];
			$cases = [
				'hex'     => $y_ctx( 'data-wp-context=\'{"v":"&#x5B;jet_engine=1 component=meta_field post_id=1 field=ysmcp03_140e_x&#x5D;"}\'' ),
				'named'   => $y_ctx( 'data-wp-context=\'{"v":"&lsqb;acf field=ysmcp03_140e_x post_id=option&rsqb;"}\'' ),
				'json'    => $y_ctx( 'data-wp-context=\'{"v":"\\u005bjet_engine component=option page=ysmcp03_140e_p field=ysmcp03_140e_f\\u005d"}\'' ),
				'context' => $y_ctx( 'data-wp-context=\'{"v":"ysmcp03"}\'' ),
				'title'   => '<!-- wp:paragraph --><p title="&#x5B;jet_engine component=option page=ysmcp03_140e_p field=ysmcp03_140e_f&#x5D;">ysmcp03</p><!-- /wp:paragraph -->',
			];
			foreach ( $cases as $label => $html ) {
				$r = YSShortcodeGuard::check_document( $html, '', 'content' );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ $label, $g_code( $r ) ];
				}
			}
			$r = \YangSheep\MCP\Tools\Core\YSPostTools::validate_create( [ 'post_type' => 'page', 'title' => 'ysmcp03-140e 23', 'content' => $cases['hex'] ] );
			if ( ! $g_sc( $r ) ) {
				$bad[] = [ 'post-create', $g_code( $r ) ];
			}
			$old = $cases['context'];
			$r   = YSShortcodeGuard::check_document( $old . '<!-- wp:paragraph --><p>ysmcp03 加</p><!-- /wp:paragraph -->', $old, 'content' );
			if ( ! is_array( $r ) || [] === $r ) {
				$bad[] = [ 'legacy', $g_code( $r ) ];
			}
			$r = YSShortcodeGuard::check_document( '<!-- wp:paragraph --><p>照字面 &#x5B;jet_engine component=option] <a href="https://example.com/?a=1&amp;b=2">ysmcp03</a></p><!-- /wp:paragraph -->', '', 'content' );
			if ( [] !== $r ) {
				$bad[] = [ 'ok', $g_code( $r ) ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[23] C JetEngine 解實體再清理的網址：Maps Listing 標記圖片（媒體物件、條件標記裡的）、Dynamic Link 的 added_to_store_url 寫實體方括號 → 資料來源檢查擋 ys_mcp_data_shortcode；一般圖片網址、媒體物件型別照收',
		static function () use ( $y_bad ) {
			$bad  = [];
			$code = static function ( array $errors ): array {
				return array_values( array_unique( array_map( static fn( array $e ): string => (string) $e['code'], $errors ) ) );
			};
			$runs = [
				'marker_image'     => [ 'jet-engine-maps-listing', [ 'marker_image' => [ 'url' => $y_bad['C hex'], 'id' => '' ] ] ],
				'user_location'    => [ 'jet-engine-maps-listing', [ 'user_location_marker_image' => [ 'url' => $y_bad['C named'], 'id' => '' ] ] ],
				'multiple_markers' => [ 'jet-engine-maps-listing', [ 'multiple_markers' => [ [ 'marker_image' => [ 'url' => $y_bad['C bare'], 'id' => '' ] ] ] ] ],
				'added_to_store'   => [ 'jet-listing-dynamic-link', [ 'added_to_store_url' => $y_bad['C hex'] ] ],
			];
			foreach ( $runs as $label => [ $widget, $settings ] ) {
				$codes = $code( \YangSheep\MCP\Tools\Elementor\YSElementorDataSources::check( $widget, $settings, 'y23' ) );
				if ( ! in_array( YSShortcodeGuard::CODE, $codes, true ) ) {
					$bad[] = [ $label, $codes ];
				}
			}
			$codes = $code( \YangSheep\MCP\Tools\Elementor\YSElementorDataSources::check( 'jet-engine-maps-listing', [ 'marker_image' => [ 'url' => 'https://example.com/ysmcp03.png', 'id' => 0 ], 'multiple_markers' => [ [ 'marker_image' => [ 'url' => '', 'id' => '' ] ] ] ], 'y23' ) );
			if ( [] !== $codes ) {
				$bad[] = [ 'ok', $codes ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	// E：Elementor 頁（元素 A 原本就有一個會讀資料的短代碼）。這幾項要用 element-set-style、element-duplicate。
	$e_use( $e_all( 'auto' ) + [ 'ys-mcp/elementor-element-set-style' => 'auto', 'ys-mcp/elementor-element-duplicate' => 'auto' ] );
	$y_page = $e_new_post( [ 'post_title' => 'ysmcp03-140e 補審頁' ] );
	$y_old  = '<p>ysmcp03 舊 [acf field="ysmcp03_140e_old" post_id="option"]</p>';
	$y_kids = [
		[ 'id' => 'y23a', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => $y_old ], 'elements' => [] ],
		[ 'id' => 'y23b', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => [ 'editor' => '<p>ysmcp03</p>' ], 'elements' => [] ],
		[ 'id' => 'y23h', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [ 'title' => 'ysmcp03' ], 'elements' => [] ],
	];
	update_post_meta( $y_page, '_elementor_edit_mode', 'builder' );
	update_post_meta( $y_page, '_elementor_template_type', 'wp-page' );
	update_post_meta(
		$y_page,
		'_elementor_data',
		wp_slash(
			(string) wp_json_encode(
				'container' === $e_container
					? [ [ 'id' => 'y23c', 'elType' => 'container', 'settings' => [], 'elements' => $y_kids ] ]
					: [ [ 'id' => 'y23s', 'elType' => 'section', 'settings' => [], 'elements' => [ [ 'id' => 'y23c', 'elType' => 'column', 'settings' => [ '_column_size' => 100 ], 'elements' => $y_kids ] ] ] ]
			)
		)
	);
	clean_post_cache( $y_page );
	$e_try(
		'[23] E 短代碼指紋綁元素與設定路徑：頁面上元素 A 原本就有的 [acf …]，set-content 寫進元素 B → ys_mcp_data_shortcode、頁面沒動（舊版照收）；元素 A 自己改其他字、element-duplicate 複製元素 A（同頁一字不改）照收並警告',
		static function () use ( $e_call, $e_lock, $e_raw, $y_page, $y_old ) {
			$out    = [];
			$before = $e_raw( $y_page );
			$r      = $e_call( 'element-set-content', [ 'post_id' => $y_page, 'element_id' => 'y23b', 'settings' => [ 'editor' => $y_old ] ] + $e_lock( $y_page ) );
			if ( ! $r['error'] || YSShortcodeGuard::CODE !== $r['code'] || $before !== $e_raw( $y_page ) ) {
				$out[] = [ 'set-content B', $r['code'], 'written' => $before !== $e_raw( $y_page ), mb_substr( $r['text'], 0, 160 ) ];
			}
			$r = $e_call( 'element-set-content', [ 'post_id' => $y_page, 'element_id' => 'y23a', 'settings' => [ 'editor' => str_replace( '</p>', ' 改</p>', $y_old ) ] ] + $e_lock( $y_page ) );
			if ( $r['error'] || false === strpos( $r['text'], '既有內容含會讀資料的短代碼' ) ) {
				$out[] = [ 'set-content A', $r['code'], mb_substr( $r['text'], 0, 200 ) ];
			}
			$r = $e_call( 'element-duplicate', [ 'post_id' => $y_page, 'element_id' => 'y23a' ] + $e_lock( $y_page ) );
			if ( $r['error'] || false === strpos( $r['text'], '既有內容含會讀資料的短代碼' ) || 2 !== substr_count( $e_raw( $y_page ), 'ysmcp03_140e_old' ) ) {
				$out[] = [ 'duplicate A', $r['code'], mb_substr( $r['text'], 0, 200 ) ];
			}
			return [] === $out ? true : (string) wp_json_encode( $out, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[23] E element-set-style：管理員允許寫死顏色（filter）＋allow_literal 時，rgb([acf …]) 這種不是合法顏色的值 → 拒收、頁面沒動（舊版只看開頭、跳過守門）；合法 CSS 顏色照收；is_literal_color 單元',
		static function () use ( $e_call, $e_lock, $e_raw, $y_page ) {
			$out = [];
			foreach ( [ '#fff' => true, '#11223344' => true, 'rgb(1,2,3)' => true, 'rgba(0, 0, 0, .5)' => true, 'hsl(120deg 50% 50% / 0.3)' => true, 'rgb(10 20 30)' => true, 'rgb([acf field=k])' => false, 'rgb(1,2,3) [acf]' => false, 'hsl(var(--x))' => false, 'rgb(' => false ] as $value => $want ) {
				if ( YSElementorRules::is_literal_color( (string) $value ) !== $want ) {
					$out[] = [ 'is_literal_color', $value ];
				}
			}
			$allow = static fn(): bool => true;
			add_filter( 'ys_mcp_elementor_allow_literal', $allow );
			try {
				$before = $e_raw( $y_page );
				$r      = $e_call( 'element-set-style', [ 'post_id' => $y_page, 'element_id' => 'y23h', 'allow_literal' => true, 'colors' => [ 'title_color' => 'rgb([acf field=ysmcp03_140e_x post_id=option])' ] ] + $e_lock( $y_page ) );
				if ( ! $r['error'] || $before !== $e_raw( $y_page ) ) {
					$out[] = [ 'set-style', $r['code'], 'written' => $before !== $e_raw( $y_page ), mb_substr( $r['text'], 0, 160 ) ];
				}
				$r = $e_call( 'element-set-style', [ 'post_id' => $y_page, 'element_id' => 'y23h', 'allow_literal' => true, 'colors' => [ 'title_color' => 'rgb(10, 20, 30)' ] ] + $e_lock( $y_page ) );
				if ( $r['error'] ) {
					$out[] = [ 'set-style ok', $r['code'], mb_substr( $r['text'], 0, 160 ) ];
				}
			} finally {
				remove_filter( 'ys_mcp_elementor_allow_literal', $allow );
			}
			return [] === $out ? true : (string) wp_json_encode( $out, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[23] A／D Elementor：按鈕連結（http://x&y/[jet^_engine=1 …]http://x&/）、文字編輯器（[jet[caption]_engine …][/caption]）→ ys_mcp_data_shortcode、頁面沒動（舊版寫得進去）',
		static function () use ( $e15ins, $e15w, $e_json, $y_bad ) {
			$out = [];
			foreach (
				[
					'button A'      => $e15w( 'button', [ 'text' => 'ysmcp03 A', 'link' => [ 'url' => $y_bad['A amp'] ] ] ),
					'text-editor D' => $e15w( 'text-editor', [ 'editor' => '<p>' . $y_bad['D caption'] . '</p>' ] ),
				] as $label => $element
			) {
				[ $r, $same ] = $e15ins( $element );
				if ( ! $r['error'] || YSShortcodeGuard::CODE !== $r['code'] || ! $same ) {
					$out[] = [ $label, 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 200 ) ];
				}
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[23] 寫入點普查：優惠券代碼 &amp;#x5B;（set_code 再解一次變成 [）、revision-restore 修訂版 meta 有目前沒有的短代碼、block-pattern-insert 外掛 pattern 帶短代碼 → ys_mcp_data_shortcode；修訂版 meta 目前也有的照收；post-duplicate 複製的 meta 照收並警告',
		static function () use ( $g_sc, $g_code, $e_new_post ) {
			$bad = [];
			if ( function_exists( 'wc_format_coupon_code' ) ) {
				$r = \YangSheep\MCP\Tools\WooCommerce\YSWooCouponTools::validate_upsert( [ 'code' => 'ysmcp03-140e &amp;#x5B;jet_engine component=option page=p field=f]', 'discount_type' => 'percent', 'amount' => '10' ] );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ 'coupon', $g_code( $r ) ];
				}
				$r = \YangSheep\MCP\Tools\WooCommerce\YSWooCouponTools::validate_upsert( [ 'code' => 'ysmcp03-140e-g23 &amp;', 'discount_type' => 'percent', 'amount' => '10' ] );
				if ( $g_sc( $r ) ) {
					$bad[] = [ 'coupon-plain', $g_code( $r ) ];
				}
			}
			$sc  = '[acf field="ysmcp03_140e_x" post_id="option"]';
			$pid = $e_new_post( [ 'post_title' => 'ysmcp03-140e 修訂', 'post_type' => 'post', 'post_content' => '<!-- wp:paragraph --><p>ysmcp03 修訂</p><!-- /wp:paragraph -->' ] );
			$rev = wp_revisions_enabled( get_post( $pid ) ) ? wp_save_post_revision( $pid ) : 0;
			if ( is_int( $rev ) && $rev > 0 ) {
				add_metadata( 'post', $rev, 'ysmcp03_140e_rm', 'ysmcp03 ' . $sc );
				$r = \YangSheep\MCP\Tools\Core\YSPostLifecycleTools::validate_restore_revision( [ 'post_id' => $pid, 'revision_id' => $rev ] );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ 'revision meta', $g_code( $r ) ];
				}
				update_post_meta( $pid, 'ysmcp03_140e_rm', 'ysmcp03 ' . $sc );
				$r = \YangSheep\MCP\Tools\Core\YSPostLifecycleTools::validate_restore_revision( [ 'post_id' => $pid, 'revision_id' => $rev ] );
				if ( true !== $r ) {
					$bad[] = [ 'revision meta legacy', $g_code( $r ) ];
				}
			} else {
				$bad[] = '修訂版存不了（這個網站關了修訂版？）';
			}
			// post-duplicate：原文 meta 有的照收並警告（複本要記到清理清單）。
			update_post_meta( $pid, 'ysmcp03_140e_x', 'ysmcp03 ' . $sc );
			$r = \YangSheep\MCP\Tools\Core\YSPostLifecycleTools::duplicate( [ 'post_id' => $pid ] );
			if ( is_array( $r ) && (int) ( $r['post_id'] ?? 0 ) > 0 ) {
				$copy = get_post( (int) $r['post_id'] );
				if ( $copy instanceof \WP_Post && false !== strpos( $copy->post_title, 'ysmcp03-140e' ) ) {
					wp_delete_post( $copy->ID, true );
				}
			}
			$warn = is_array( $r ) ? implode( "\n", (array) ( $r['warnings'] ?? [] ) ) : '';
			if ( ! is_array( $r ) || false === strpos( $warn, 'meta：既有內容含會讀資料的短代碼' ) ) {
				$bad[] = [ 'post-duplicate', is_array( $r ) ? mb_substr( $warn, 0, 160 ) : $g_code( $r ) ];
			}
			// block-pattern-insert：外掛註冊的 pattern。
			$name = 'ysmcp03-140e/pattern';
			register_block_pattern( $name, [ 'title' => 'ysmcp03-140e', 'content' => '<!-- wp:paragraph --><p>ysmcp03 ' . $sc . '</p><!-- /wp:paragraph -->' ] );
			try {
				clean_post_cache( $pid );
				$before = (string) get_post_field( 'post_content', $pid );
				$r      = \YangSheep\MCP\Tools\Core\YSBlockTools::insert_pattern( [ 'post_id' => $pid, 'expected_hash' => md5( $before ), 'pattern' => $name ] );
				clean_post_cache( $pid );
				$after = (string) get_post_field( 'post_content', $pid );
				if ( ! $g_sc( $r ) || $before !== $after ) {
					$bad[] = [ 'pattern', $g_code( $r ), 'written' => $before !== $after ];
				}
			} finally {
				unregister_block_pattern( $name );
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[23] blocksy-restore：快照裡有、目前沒有的會讀資料的短代碼 → 驗證就擋 ys_mcp_data_shortcode（不寫入；舊版照收）',
		static function () use ( $g_sc, $g_code ) {
			if ( ! class_exists( '\YangSheep\MCP\Tools\Customizer\YSAppearanceState' ) || ! class_exists( '\YangSheep\MCP\Tools\Blocksy\YSBlocksyWriteTools' ) ) {
				return [ 'skip' => '沒有 Blocksy 工具' ];
			}
			$state = '\YangSheep\MCP\Tools\Customizer\YSAppearanceState';
			$name  = $state::theme_option();
			$id    = $state::snapshot( [ $name ], 'ysmcp03-140e', 'ysmcp03-140e 補審' );
			if ( is_wp_error( $id ) ) {
				return 'snapshot：' . $id->get_error_message();
			}
			$id = (int) $id;
			try {
				$row  = \YangSheep\MCP\Tools\Content\YSContentBackups::find( $id, 0, $state::MODEL );
				$data = json_decode( (string) ( $row['raw_value'] ?? '' ), true );
				$raw  = $state::raw( $name );
				$mods = null === $raw ? [] : maybe_unserialize( $raw );
				$mods = is_array( $mods ) ? $mods : [];
				$mods['ysmcp03_140e_k'] = 'ysmcp03 [jet_engine component=option page=ysmcp03_140e_p field=ysmcp03_140e_f]';
				$data['options'][ $name ] = [ 'exists' => true, 'b64' => base64_encode( serialize( $mods ) ) ]; // phpcs:ignore
				\YangSheep\MCP\Tools\Content\YSContentBackups::replace_raw( $id, (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES ) );
				$before = $state::raw( $name );
				$r      = \YangSheep\MCP\Tools\Blocksy\YSBlocksyWriteTools::validate_restore( [ 'backup_id' => $id, 'based_on_revision' => $state::revision_of( [ $name ] ), 'full' => true ] );
				$after  = $state::raw( $name );
				return $g_sc( $r ) && $before === $after ? true : (string) wp_json_encode( [ $g_code( $r ), 'changed' => $before !== $after ], JSON_UNESCAPED_UNICODE );
			} finally {
				\YangSheep\MCP\Tools\Content\YSContentBackups::discard( $id );
			}
		}
	);

	/* ───── 24 複審：D 過濾與拆包裝的組合（固定點）、存完讀回再檢查；C 相對網址、地圖叢集圖片；HTML 屬性標籤上限 ───── */
	$z_tail = 'component=meta_field post_id=1 field=ysmcp03_140e_x]';
	$z_bad  = [
		// 存檔的 kses 拿掉 <x></x> 之後才是 [jet[caption]_engine …][/caption]，[caption] 再原樣回傳包住的內容就是 [jet_engine …]。
		'D wk'      => '<p>[jet<x></x>[caption]_engine ' . $z_tail . '[/caption]</p>',
		// 包裝短代碼自己的名稱也用會被刪的標籤拆開：原文找不到 [caption]，kses 之後才找得到。
		'D kw'      => '<p>[jet[cap<x></x>tion]_engine ' . $z_tail . '[/cap<x></x>tion]</p>',
		'D kw acf'  => 'ysmcp03 [ac<x></x>[cap<b></b>tion]f field="ysmcp03_140e_x" post_id="option"][/caption]',
		// 反斜線＋包裝：拿掉反斜線之後才是 [caption]。
		'D uw'      => 'ysmcp03 [jet[cap\\tion]_engine ' . $z_tail . '[/cap\\tion]',
	];
	$e_try(
		'[24] D YSShortcodeGuard 固定點：kses 拿掉標籤後才露出的包裝短代碼、包裝短代碼名稱本身被標籤或反斜線拆開 → 拒收（舊版只對原文拆包裝）；一般的 [caption]、照字面的 &#x5B; 照收',
		static function () use ( $g_sc, $g_code, $z_bad ) {
			$bad = [];
			foreach ( $z_bad as $label => $value ) {
				$r = YSShortcodeGuard::check_value( $value, null, 'v' );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ $label, $g_code( $r ) ];
				}
			}
			foreach (
				[
					'<p>[caption]<b>ysmcp03</b>[/caption] [cap<x></x>tion]ysmcp03[/caption] [jet<x></x>x]</p>',
					'<p>照字面 &#x5B;jet<x></x>_engine component=option] \\ysmcp03 [caption]x[/caption]</p>',
				] as $ok
			) {
				$r = YSShortcodeGuard::check_value( $ok, null, 'v' );
				if ( [] !== $r ) {
					$bad[] = [ 'ok', $ok, $g_code( $r ) ];
				}
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[24] D 舊內容的短代碼不因新內容多了過濾後的樣子（加了反斜線、標籤、包裝短代碼）變成新的：照收並警告（舊版多出的樣子算新的、拒收）',
		static function () use ( $g_code ) {
			$old = '<!-- wp:paragraph --><p>ysmcp03 舊 [acf field="ysmcp03_140e_old" post_id="option"]</p><!-- /wp:paragraph -->';
			$new = $old . '<!-- wp:paragraph --><p>ysmcp03 加 \\d &amp; <b>粗</b> [caption]x[/caption]</p><!-- /wp:paragraph -->';
			$r   = YSShortcodeGuard::check_document( $new, $old, 'content' );
			return is_array( $r ) && [] !== $r && false !== strpos( implode( "\n", $r ), '既有內容含會讀資料的短代碼' ) ? true : $g_code( $r );
		}
	);
	$e_try(
		'[24] D 共用的存完讀回再檢查（YSShortcodeGuard::recheck_stored）：存下的值有寫入前與送出的都沒有的 → ys_mcp_data_shortcode；跟送出的一樣、複本數量不超過送出的照收',
		static function () use ( $g_sc, $g_code ) {
			$bad   = [];
			$sc    = '[acf field="ysmcp03_140e_x" post_id="option"]';
			$check = [ YSShortcodeGuard::class, 'recheck_stored' ];
			$r     = $check( [ 'a' => 'ysmcp03 ' . $sc ], [ 'a' => 'ysmcp03' ], [ 'a' => 'ysmcp03 [acfysmcp03cut field="ysmcp03_140e_x" post_id="option"]' ], 'v' );
			if ( ! $g_sc( $r ) ) {
				$bad[] = [ 'fresh', $g_code( $r ) ];
			}
			$r = $check( [ 'a' => 'ysmcp03 ' . $sc . $sc ], [ 'a' => 'ysmcp03 ' . $sc ], [ 'a' => 'ysmcp03 ' . $sc . $sc ], 'v' );
			if ( null !== $r ) {
				$bad[] = [ 'copies', $g_code( $r ) ];
			}
			$r = $check( [ 'a' => 'ysmcp03 ' . $sc . $sc . $sc ], [ 'a' => 'ysmcp03 ' . $sc ], [ 'a' => 'ysmcp03 ' . $sc . $sc ], 'v' );
			if ( ! $g_sc( $r ) ) {
				$bad[] = [ 'more copies', $g_code( $r ) ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	// 模擬綁定帳號沒有 unfiltered_html（Elementor 存檔跑 kses_post_deep、文章存檔跑 kses）；只在這幾項裡開著。
	$z_no_unf = static fn( $caps, $cap ) => 'unfiltered_html' === $cap ? [ 'do_not_allow' ] : $caps;
	// 模擬第三方外掛存檔時改資料：把 ysmcp03cut 拿掉（寫入前的檢查看不到這種轉換，只有讀回實際存的值才看得到）。
	$z_cut = static fn( $value ) => is_string( $value ) ? str_replace( 'ysmcp03cut', '', $value ) : $value;
	$e_try(
		'[24] D Elementor：綁定帳號沒有 unfiltered_html 時文字編輯器寫 [jet<x></x>[caption]_engine …][/caption]、[jet[cap<x></x>tion]_engine …] → ys_mcp_data_shortcode、頁面沒動（舊版存進去就是 [jet[caption]_engine …]）',
		static function () use ( $e15ins, $e15w, $e_json, $z_bad, $z_no_unf ) {
			$out = [];
			add_filter( 'map_meta_cap', $z_no_unf, 10, 2 );
			try {
				foreach ( [ 'D wk', 'D kw' ] as $label ) {
					[ $r, $same ] = $e15ins( $e15w( 'text-editor', [ 'editor' => $z_bad[ $label ] ] ) );
					if ( ! $r['error'] || YSShortcodeGuard::CODE !== $r['code'] || ! $same ) {
						$out[] = [ $label, 'written' => ! $same, $r['code'], mb_substr( $r['text'], 0, 200 ) ];
					}
				}
			} finally {
				remove_filter( 'map_meta_cap', $z_no_unf, 10 );
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[24] D Elementor 存完讀回：存檔時被其他外掛改成會讀資料的短代碼（sanitize_post_meta__elementor_data）→ 還原、ys_mcp_data_shortcode、頁面沒動；Elementor 順手寫進文章內容的純文字換回舊值、這次存檔產生的修訂版本刪掉（舊版寫進去）',
		static function () use ( $e15ins, $e15w, $e_json, $z_cut, $e14p, $wpdb ) {
			// Elementor 用 register_meta 註冊了這個 meta 時，WordPress 只跑「_for_文章類型」那個 filter。
			$hooks   = [ 'sanitize_post_meta__elementor_data', 'sanitize_post_meta__elementor_data_for_' . get_post_type( $e14p ) ];
			$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $e14p ) ); // phpcs:ignore WordPress.DB
			foreach ( $hooks as $hook ) {
				add_filter( $hook, $z_cut );
			}
			try {
				[ $r, $same ] = $e15ins( $e15w( 'text-editor', [ 'editor' => '<p>ysmcp03 [jetysmcp03cut_engine component=meta_field post_id=1 field=ysmcp03_140e_x]</p>' ] ) );
			} finally {
				foreach ( $hooks as $hook ) {
					remove_filter( $hook, $z_cut );
				}
			}
			$now  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $e14p ) ); // phpcs:ignore WordPress.DB
			$revs = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_data' WHERE p.post_parent = %d AND p.post_type = 'revision' AND ( p.post_content LIKE %s OR m.meta_value LIKE %s )",
					$e14p,
					'%[jet_engine component=meta_field%',
					'%[jet_engine component=meta_field%'
				)
			);
			return $r['error'] && YSShortcodeGuard::CODE === $r['code'] && $same && $now === $content && 0 === $revs ? true : $e_json( [ 'written' => ! $same, 'content_same' => $now === $content, 'bad_revisions' => $revs, $r['code'], mb_substr( $r['text'], 0, 200 ) ] );
		}
	);
	$e_try(
		'[24] D post-create／post-update 存完讀回：存檔時被改成會讀資料的短代碼（content_save_pre）→ 新建的整篇刪掉、修改的內容換回原值並刪掉那份修訂版本，ys_mcp_data_shortcode（舊版寫進去）',
		static function () use ( $e_json, &$e_posts, $wpdb, $e_new_post, $z_cut ) {
			$out   = [];
			$title = 'ysmcp03-140e 24 讀回';
			$body  = '<!-- wp:paragraph --><p>ysmcp03 [acfysmcp03cut field="ysmcp03_140e_x" post_id="option"]</p><!-- /wp:paragraph -->';
			$pid   = $e_new_post( [ 'post_title' => 'ysmcp03-140e 24 改', 'post_content' => '<!-- wp:paragraph --><p>ysmcp03 原文</p><!-- /wp:paragraph -->' ] );
			$keep  = (string) get_post_field( 'post_content', $pid );
			add_filter( 'content_save_pre', $z_cut, 99 );
			try {
				$c = \YangSheep\MCP\Tools\Core\YSPostTools::create_post( [ 'post_type' => 'page', 'title' => $title, 'content' => $body ] );
				$u = \YangSheep\MCP\Tools\Core\YSPostTools::update_post( [ 'post_id' => $pid, 'content' => $body ] );
			} finally {
				remove_filter( 'content_save_pre', $z_cut, 99 );
			}
			$made = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", $title ) ) ); // phpcs:ignore WordPress.DB
			foreach ( $made as $id ) {
				$e_posts[] = $id; // 舊版建立了也要清掉。
			}
			if ( ! is_wp_error( $c ) || YSShortcodeGuard::CODE !== $c->get_error_code() || [] !== $made ) {
				$out[] = [ 'create', is_wp_error( $c ) ? $c->get_error_code() : 'created', $made ];
			}
			clean_post_cache( $pid );
			$now  = (string) get_post_field( 'post_content', $pid );
			$revs = 0;
			foreach ( wp_get_post_revisions( $pid ) as $rev ) {
				if ( false !== strpos( (string) $rev->post_content, '[acf field=' ) ) {
					++$revs;
				}
			}
			if ( ! is_wp_error( $u ) || YSShortcodeGuard::CODE !== $u->get_error_code() || $now !== $keep || 0 !== $revs ) {
				$out[] = [ 'update', is_wp_error( $u ) ? $u->get_error_code() : 'written', 'same' => $now === $keep, 'revisions' => $revs ];
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[24] D JetEngine CCT 存完讀回：存檔時被改成會讀資料的短代碼（sanitize-field-value filter）→ 剛新增的那筆刪掉、ys_mcp_data_shortcode（舊版寫進去）',
		static function () use ( $e_json, $wpdb, $z_cut ) {
			$module = '\Jet_Engine\Modules\Custom_Content_Types\Module';
			if ( ! function_exists( 'jet_engine' ) || ! class_exists( $module ) || 'active' !== \YangSheep\MCP\Tools\JetEngine\YSJetEnv::cct_state() ) {
				return [ 'skip' => 'JetEngine 的 CCT 模組沒開' ];
			}
			$mgr = $module::instance()->manager;
			if ( ! class_exists( '\Jet_Engine\Modules\Custom_Content_Types\Factory' ) ) {
				// 網站上還沒有任何 CCT 時 JetEngine 不載入這幾個類別。
				require_once $module::instance()->module_path( 'single-item-factory.php' );
				require_once $module::instance()->module_path( 'factory.php' );
				require_once $module::instance()->module_path( 'type-pages.php' );
			}
			$slug = 'ysmcp03_140e_' . strtolower( wp_generate_password( 4, false, false ) );
			$tc   = new \Jet_Engine\Modules\Custom_Content_Types\Factory(
				[
					'slug'                => $slug,
					'name'                => 'ysmcp03-140e 類型',
					'capability'          => 'manage_options',
					'has_single'          => false,
					'rest_get_enabled'    => false,
					'rest_put_enabled'    => false,
					'rest_post_enabled'   => false,
					'rest_delete_enabled' => false,
				],
				[ [ 'title' => '標題', 'name' => 'title', 'object_type' => 'field', 'type' => 'text' ] ],
				0
			);
			$tc->db->create_table();
			$mgr->register_instance( $slug, $tc );
			$table = (string) $tc->db->table();
			$hook  = 'jet-engine/custom-content-types/update-item/sanitize-field-value';
			try {
				add_filter( $hook, $z_cut );
				try {
					$r = \YangSheep\MCP\Tools\JetEngine\YSJetCctTools::save( [ 'cct' => $slug, 'status' => 'draft', 'fields' => [ 'title' => 'ysmcp03-140e [acfysmcp03cut field="ysmcp03_140e_x" post_id="option"]' ] ] );
				} finally {
					remove_filter( $hook, $z_cut );
				}
				$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB
				return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && 0 === $rows ? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'saved', 'rows' => $rows ] );
			} finally {
				$tc->db->drop_table();
				$mgr->register_instance( $slug, null );
			}
		}
	);
	$e_try(
		'[24] C JetEngine 相對網址補「/」再清理：added_to_store_url、標記圖片寫「/[jet^_engine=1 …]@example.com/」（補完是 // 協定相對網址，帳號密碼段的方括號不編碼）、地圖叢集圖片寫實體方括號 → ys_mcp_data_shortcode；一般相對路徑、叢集一般圖片照收',
		static function () use ( $y_tail, $h_nb, $y_bad ) {
			$bad  = [];
			$rel  = '/[jet^_engine=1' . $h_nb . $y_tail . '@example.com/';
			$code = static function ( array $errors ): array {
				return array_values( array_unique( array_map( static fn( array $e ): string => (string) $e['code'], $errors ) ) );
			};
			$runs = [
				'added_to_store rel' => [ 'jet-listing-dynamic-link', [ 'added_to_store_url' => $rel ] ],
				'marker_image rel'   => [ 'jet-engine-maps-listing', [ 'marker_image' => [ 'url' => $rel, 'id' => '' ] ] ],
				'cluster_image'      => [ 'jet-engine-maps-listing', [ 'marker_cluster_images' => [ [ 'cluster_image' => [ 'url' => $y_bad['C hex'], 'id' => '' ], 'cluster_width' => '40' ] ] ] ],
				'cluster_image rel'  => [ 'jet-engine-maps-listing', [ 'marker_cluster_images' => [ [ 'cluster_image' => $rel ] ] ] ],
			];
			foreach ( $runs as $label => [ $widget, $settings ] ) {
				$codes = $code( \YangSheep\MCP\Tools\Elementor\YSElementorDataSources::check( $widget, $settings, 'y24' ) );
				if ( ! in_array( YSShortcodeGuard::CODE, $codes, true ) ) {
					$bad[] = [ $label, $codes ];
				}
			}
			$ok = [
				'marker_image'          => [ 'url' => '/wp-content/uploads/ysmcp03.png', 'id' => '' ],
				'marker_cluster_images' => [ [ 'cluster_image' => [ 'url' => 'https://example.com/ysmcp03.png', 'id' => '' ], 'cluster_width' => '40' ], [ 'cluster_image' => '/ysmcp03/?a[]=1' ] ],
			];
			$codes = $code( \YangSheep\MCP\Tools\Elementor\YSElementorDataSources::check( 'jet-engine-maps-listing', $ok, 'y24' ) );
			if ( [] !== $codes ) {
				$bad[] = [ 'ok', $codes ];
			}
			$codes = $code( \YangSheep\MCP\Tools\Elementor\YSElementorDataSources::check( 'jet-listing-dynamic-link', [ 'added_to_store_url' => 'ysmcp03/a?b=[1]' ], 'y24' ) );
			if ( [] !== $codes ) {
				$bad[] = [ 'ok link', $codes ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[24] HTML 屬性檢查的標籤上限：6,000 個標籤的內容改一段 → 照收（舊版超過 5,000 就整份拒收）',
		static function () use ( $g_code ) {
			$old = '<p>ysmcp03 &amp; ' . str_repeat( '<b>a</b>', 6000 ) . '</p>';
			$r   = YSShortcodeGuard::check_document( $old . '<p>加</p>', $old, 'content' );
			return [] === $r ? true : $g_code( $r );
		}
	);
	// ─── [25] 1.4.0 複審 D1 ───
	$v_tail  = ' component=meta_field post_id=1 field=ysmcp03_140e_x';
	$v_noise = '<p>ysmcp03 <b>粗</b> 50%41 \\d &amp; [caption]x[/caption] &#91;y&#93; ';
	// 包裝短代碼一層包一層（每跑一次短代碼只拆最裡面那層；固定點每一步拆三層）。
	$v_nest = static function ( int $k ): string {
		$s = '[caption][/caption]';
		for ( $i = 0; $i < $k; $i++ ) {
			$s = '[cap' . $s . 'tion][/caption]';
		}
		return $s;
	};
	$v_body = '<!-- wp:paragraph --><p>ysmcp03 [acfysmcp03cut field="ysmcp03_140e_x" post_id="option"]</p><!-- /wp:paragraph -->';
	$v_keep = '<!-- wp:paragraph --><p>ysmcp03 原文</p><!-- /wp:paragraph -->';
	$v_row  = static function ( int $id ) use ( $wpdb ): array {
		clean_post_cache( $id );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_title, post_content, post_excerpt, post_status, post_name, post_date, post_date_gmt, post_parent, menu_order FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$tpl = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_page_template'", $id ) ); // phpcs:ignore WordPress.DB
		return is_array( $row ) ? $row + [ 'template' => $tpl ] : [];
	};
	$e_try(
		'[25] D1 三步組合（wp_kses_post 拿掉標籤、stripcslashes 把 \\x26 換成 &、&#91; 換回括號）加上讓固定點第二輪就用完額度的雜訊（<b>、%41、反斜線、&amp;、[caption]、&#91;）→ 拒收（07c8359 額度被 k、t、x、u 的子樣子用完就放行）；四步、包裝裡再包一層也擋',
		static function () use ( $g_sc, $g_code, $v_tail, $v_noise ) {
			$bad = [];
			foreach (
				[
					'kce'        => $v_noise . '\\x26#91;jet<x></x>_engine' . $v_tail . '\\x26#93;</p>',
					'kce more'   => $v_noise . '<i>i</i> %5B \\n \\x26#91;jet<x></x>_engine' . $v_tail . '\\x26#93; [caption]y[/caption]</p>',
					'acf kce'    => $v_noise . '\\x26#91;ac<x></x>f field="ysmcp03_140e_x" post_id="option"\\x26#93;</p>',
					'4 steps'    => $v_noise . '\\x26#91;jet[cap<x></x>tion]_engine' . $v_tail . '\\x26#93;[/caption]</p>',
					'wrap twice' => $v_noise . '<i>i</i> %5B \\n [jet[cap[caption][/caption]tion]_engine' . $v_tail . '][/caption] [caption]y[/caption]</p>',
				] as $label => $value
			) {
				$r = YSShortcodeGuard::check_value( $value, null, 'v' );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ $label, $g_code( $r ) ];
				}
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[25] D1 輪數或額度用完、還沒展開的樣子保守檢查：包裝短代碼包 20、40 層（固定點展不完）→ 拒收，發現是「?」（07c8359 放行）；同樣層數的一般文字、功能多的一般內容照收',
		static function () use ( $g_sc, $g_code, $v_tail, $v_nest, $v_noise ) {
			$bad = [];
			foreach ( [ 20, 40 ] as $k ) {
				$value = '<p>ysmcp03 [jet' . $v_nest( $k ) . '_engine' . $v_tail . ']</p>';
				$r     = YSShortcodeGuard::check_value( $value, null, 'v' );
				$tags  = array_map( static fn( array $f ): string => $f['tag'] . '@' . strstr( $f['key'], '|', true ), YSShortcodeGuard::scan_value( $value ) );
				if ( ! $g_sc( $r ) || ! in_array( '?@v', $tags, true ) ) {
					$bad[] = [ 'nest ' . $k, $g_code( $r ), $tags ];
				}
			}
			foreach (
				[
					'<p>ysmcp03 [ab' . $v_nest( 20 ) . 'cd x] [caption]y[/caption]</p>',
					$v_noise . '<i>i</i> %5B \\n \\x26#91;z\\x26#93; [gallery ids="1"] [caption width="1" caption="a\\x26b"]q[/caption]</p>',
					'<!-- wp:paragraph --><p>ysmcp03 <b>粗</b> <em>斜</em> 50% 折扣 &amp; C:\\temp\\new \\d [caption]圖[/caption] <a href="https://example.com/?a=1&amp;b=2">連結</a> &lt;tag&gt; &#169;</p><!-- /wp:paragraph -->',
				] as $i => $ok
			) {
				$r = YSShortcodeGuard::check_value( $ok, null, 'v' );
				if ( [] !== $r ) {
					$bad[] = [ 'ok ' . $i, $g_code( $r ) ];
				}
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[25] D1 誤擋檢查：舊內容本來就有的 [acf …] 加上功能多的一般內容（雜訊會用完固定點的額度）→ 照收並警告',
		static function () use ( $g_code, $v_noise ) {
			$old = '<!-- wp:paragraph --><p>ysmcp03 舊 [acf field="ysmcp03_140e_old" post_id="option"]</p><!-- /wp:paragraph -->';
			$new = $old . '<!-- wp:paragraph --><p>' . $v_noise . '<i>i</i> %5B \\n \\x26#91;z\\x26#93; [caption]y[/caption]</p><!-- /wp:paragraph -->';
			$r   = YSShortcodeGuard::check_document( $new, $old, 'content' );
			return is_array( $r ) && [] !== $r && false !== strpos( implode( "\n", $r ), '既有內容含會讀資料的短代碼' ) ? true : $g_code( $r );
		}
	);
	$e_try(
		'[25] D1 第 7 項 Elementor 寫進文章內容的純文字：文字編輯器寫「[jet class="ysmcp03"_engine …]」（Elementor 存純文字時刪「 class="…"」接成 [jet_engine …]）→ ys_mcp_data_shortcode、元素資料與文章內容都換回、沒有留下這次的修訂版本（07c8359 存進文章內容）',
		static function () use ( $e15ins, $e15w, $e_json, $e14p, $wpdb, $v_tail ) {
			clean_post_cache( $e14p );
			$content      = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $e14p ) ); // phpcs:ignore WordPress.DB
			$mark         = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision'", $e14p ) ); // phpcs:ignore WordPress.DB
			[ $r, $same ] = $e15ins( $e15w( 'text-editor', [ 'editor' => '<p>ysmcp03 [jet class="ysmcp03"_engine' . $v_tail . ']</p>' ] ) );
			$now          = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $e14p ) ); // phpcs:ignore WordPress.DB
			$revs         = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND ID > %d AND post_content LIKE %s", $e14p, $mark, '%[jet_engine component%' ) ); // phpcs:ignore WordPress.DB
			return $r['error'] && YSShortcodeGuard::CODE === $r['code'] && $same && $now === $content && 0 === $revs ? true : $e_json( [ 'written' => ! $same, 'content_same' => $now === $content, 'content' => mb_substr( $now, 0, 160 ), 'bad_revisions' => $revs, $r['code'], mb_substr( $r['text'], 0, 200 ) ] );
		}
	);
	$e_try(
		'[25] D1 post-create 要公開的先存草稿：存檔時被改成會讀資料的短代碼 → 整篇刪掉、從頭到尾沒有變成公開（07c8359 先公開再刪）；一般內容照樣公開、只轉成公開一次',
		static function () use ( $e_json, &$e_posts, $wpdb, $z_cut, $v_body ) {
			$out   = [];
			$log   = [];
			$watch = static function ( $new, $old, $post ) use ( &$log ): void {
				if ( $post instanceof \WP_Post && 0 === strpos( (string) $post->post_title, 'ysmcp03-140e 25 公開' ) ) {
					$log[ $post->post_title ][] = (string) $new;
				}
			};
			add_action( 'transition_post_status', $watch, 10, 3 );
			try {
				add_filter( 'content_save_pre', $z_cut, 99 );
				try {
					$c = \YangSheep\MCP\Tools\Core\YSPostTools::create_post( [ 'post_type' => 'page', 'title' => 'ysmcp03-140e 25 公開 擋', 'content' => $v_body, 'status' => 'publish' ] );
				} finally {
					remove_filter( 'content_save_pre', $z_cut, 99 );
				}
				$ok = \YangSheep\MCP\Tools\Core\YSPostTools::create_post( [ 'post_type' => 'page', 'title' => 'ysmcp03-140e 25 公開 收', 'content' => '<!-- wp:paragraph --><p>ysmcp03 一般</p><!-- /wp:paragraph -->', 'status' => 'publish' ] );
			} finally {
				remove_action( 'transition_post_status', $watch, 10 );
			}
			$made = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title IN ( %s, %s ) AND post_type = 'page'", 'ysmcp03-140e 25 公開 擋', 'ysmcp03-140e 25 公開 收' ) ) ); // phpcs:ignore WordPress.DB
			foreach ( $made as $id ) {
				$e_posts[] = $id;
			}
			$blocked = $log['ysmcp03-140e 25 公開 擋'] ?? [];
			if ( ! is_wp_error( $c ) || YSShortcodeGuard::CODE !== $c->get_error_code() || in_array( 'publish', $blocked, true ) || 1 !== count( $made ) ) {
				$out[] = [ 'blocked', is_wp_error( $c ) ? $c->get_error_code() : 'created', 'statuses' => $blocked, 'made' => count( $made ) ];
			}
			$passed = $log['ysmcp03-140e 25 公開 收'] ?? [];
			$id     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s AND post_type = 'page'", 'ysmcp03-140e 25 公開 收' ) ); // phpcs:ignore WordPress.DB
			if ( is_wp_error( $ok ) || 'publish' !== get_post_status( $id ) || 1 !== count( array_keys( $passed, 'publish', true ) ) ) {
				$out[] = [ 'ok', is_wp_error( $ok ) ? $ok->get_error_code() : get_post_status( $id ), 'statuses' => $passed ];
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[25] D1 刪修訂版本只刪這次存檔產生的：post-update 存完讀回不過時，同一段時間別的作者存的修訂版本、自動儲存都留著，綁定帳號這次的修訂版本刪掉（07c8359 只看 ID 與內容，連別人的一起刪）',
		static function () use ( $e_json, $wpdb, $e_new_post, $z_cut, $v_body, $v_keep ) {
			$pid    = $e_new_post( [ 'post_title' => 'ysmcp03-140e 25 修訂', 'post_content' => $v_keep ] );
			$others = [];
			$hook   = static function ( $post_id ) use ( $pid, &$others, $wpdb ): void {
				if ( (int) $post_id !== $pid || [] !== $others ) {
					return;
				}
				$post = get_post( $pid );
				$a    = _wp_put_post_revision( $post );
				if ( is_int( $a ) && $a > 0 ) {
					$wpdb->update( $wpdb->posts, [ 'post_author' => 0 ], [ 'ID' => $a ] ); // phpcs:ignore WordPress.DB
					clean_post_cache( $a );
					$others['other'] = $a;
				}
				$b = _wp_put_post_revision( $post, true );
				if ( is_int( $b ) && $b > 0 ) {
					$others['autosave'] = $b;
				}
			};
			add_action( 'save_post', $hook, 99 );
			add_filter( 'content_save_pre', $z_cut, 99 );
			try {
				$u = \YangSheep\MCP\Tools\Core\YSPostTools::update_post( [ 'post_id' => $pid, 'content' => $v_body ] );
			} finally {
				remove_filter( 'content_save_pre', $z_cut, 99 );
				remove_action( 'save_post', $hook, 99 );
			}
			$kept = [];
			foreach ( $others as $k => $id ) {
				clean_post_cache( $id );
				$kept[ $k ] = get_post( $id ) instanceof \WP_Post;
			}
			$mine = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_author = %d AND post_name NOT LIKE %s AND post_content LIKE %s", $pid, get_current_user_id(), '%autosave%', '%[acf field=%' ) ); // phpcs:ignore WordPress.DB
			$now  = (string) get_post_field( 'post_content', $pid );
			return is_wp_error( $u ) && YSShortcodeGuard::CODE === $u->get_error_code() && 2 === count( $others ) && [ 'other' => true, 'autosave' => true ] === $kept && 0 === $mine && $v_keep === $now
				? true : $e_json( [ is_wp_error( $u ) ? $u->get_error_code() : 'written', 'kept' => $kept, 'mine' => $mine, 'same' => $v_keep === $now ] );
		}
	);
	$e_try(
		'[25] D1 post-update 存完讀回不過：狀態、網址代稱、日期、上層、排序、範本跟標題、內容一起換回寫入前（07c8359 只換回標題、內容、摘要）',
		static function () use ( $e_json, $e_new_post, $z_cut, $v_body, $v_keep, $v_row ) {
			$parent = $e_new_post( [ 'post_title' => 'ysmcp03-140e 25 上層' ] );
			$pid    = $e_new_post( [ 'post_title' => 'ysmcp03-140e 25 整列', 'post_name' => 'ysmcp03-140e-25-row', 'post_content' => $v_keep, 'menu_order' => 3 ] );
			update_post_meta( $pid, '_wp_page_template', 'ysmcp03-140e-25.php' );
			$before = $v_row( $pid );
			add_filter( 'content_save_pre', $z_cut, 99 );
			try {
				$u = \YangSheep\MCP\Tools\Core\YSPostTools::update_post(
					[
						'post_id'    => $pid,
						'content'    => $v_body,
						'title'      => 'ysmcp03-140e 25 整列 改',
						'status'     => 'pending',
						'slug'       => 'ysmcp03-140e-25-new',
						'parent'     => $parent,
						'menu_order' => 7,
						'date'       => '2026-01-02 03:04:05',
						'template'   => 'default',
					]
				);
			} finally {
				remove_filter( 'content_save_pre', $z_cut, 99 );
			}
			$after = $v_row( $pid );
			$diff  = [];
			foreach ( $before as $k => $v ) {
				if ( ( $after[ $k ] ?? null ) !== $v ) {
					$diff[ $k ] = [ $v, $after[ $k ] ?? null ];
				}
			}
			return is_wp_error( $u ) && YSShortcodeGuard::CODE === $u->get_error_code() && [] === $diff ? true : $e_json( [ is_wp_error( $u ) ? $u->get_error_code() : 'written', $diff ] );
		}
	);
	$e_try(
		'[25] D1 revision-restore、media-update 也接存完讀回：還原的修訂版、媒體說明存檔時被改成會讀資料的短代碼 → ys_mcp_data_shortcode、換回寫入前（07c8359 照存）',
		static function () use ( $e_json, &$e_posts, $wpdb, $e_new_post, $z_cut, $v_body, $v_keep ) {
			$out = [];
			$pid = $e_new_post( [ 'post_title' => 'ysmcp03-140e 25 還原', 'post_content' => $v_keep, 'post_status' => 'publish' ] );
			wp_update_post( [ 'ID' => $pid, 'post_content' => $v_body ] );
			wp_update_post( [ 'ID' => $pid, 'post_content' => $v_keep ] );
			$rev = 0;
			foreach ( wp_get_post_revisions( $pid ) as $one ) {
				if ( false !== strpos( (string) $one->post_content, 'ysmcp03cut' ) ) {
					$rev = (int) $one->ID;
					break;
				}
			}
			add_filter( 'content_save_pre', $z_cut, 99 );
			try {
				$r = \YangSheep\MCP\Tools\Core\YSPostLifecycleTools::restore_revision( [ 'post_id' => $pid, 'revision_id' => $rev ] );
			} finally {
				remove_filter( 'content_save_pre', $z_cut, 99 );
			}
			clean_post_cache( $pid );
			$now = (string) get_post_field( 'post_content', $pid );
			if ( $rev <= 0 || ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() || $v_keep !== $now ) {
				$out[] = [ 'revision', $rev, is_wp_error( $r ) ? $r->get_error_code() : 'restored', 'same' => $v_keep === $now ];
			}
			$att = wp_insert_attachment(
				[
					'post_title'     => 'ysmcp03-140e 25 媒體',
					'post_content'   => 'ysmcp03 原說明',
					'post_mime_type' => 'image/png',
					'post_status'    => 'inherit',
				]
			);
			if ( is_int( $att ) && $att > 0 ) {
				$e_posts[] = $att;
				add_filter( 'content_save_pre', $z_cut, 99 );
				try {
					$m = \YangSheep\MCP\Tools\Core\YSMediaWriteTools::update( [ 'media_id' => $att, 'description' => 'ysmcp03 [acfysmcp03cut field="ysmcp03_140e_x" post_id="option"]' ] );
				} finally {
					remove_filter( 'content_save_pre', $z_cut, 99 );
				}
				clean_post_cache( $att );
				$desc = (string) get_post_field( 'post_content', $att );
				if ( ! is_wp_error( $m ) || YSShortcodeGuard::CODE !== $m->get_error_code() || 'ysmcp03 原說明' !== $desc ) {
					$out[] = [ 'media', is_wp_error( $m ) ? $m->get_error_code() : 'updated', mb_substr( $desc, 0, 80 ) ];
				}
			} else {
				$out[] = [ 'media', 'attachment not created' ];
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[25] 還原結果放在錯誤訊息最前面：短代碼說明接近 500 字，回給 AI 時截斷也看得到「沒有換回」／「已換回」',
		static function () use ( $e_json ) {
			$out   = [];
			$long  = new \WP_Error( \YangSheep\MCP\Security\YSShortcodeGuard::CODE, str_repeat( '短代碼說明', 120 ), [ 'k' => 1 ] );
			$cases = [ '沒有換回：存完之後又被改過。', '已換回寫入前的描述（讀回核對過）。' ];
			foreach ( $cases as $outcome ) {
				$err = \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( $long, $outcome );
				$msg = \YangSheep\MCP\Security\YSErrorSanitizer::clean( $err->get_error_message() );
				if ( false === mb_strpos( $msg, rtrim( $outcome, '。' ) ) || $err->get_error_code() !== $long->get_error_code() || [ 'k' => 1 ] !== $err->get_error_data() ) {
					$out[] = [ $outcome, mb_substr( $msg, 0, 80 ) ];
				}
			}
			if ( \YangSheep\MCP\Security\YSShortcodeGuard::with_outcome( $long, '  ' ) !== $long ) {
				$out[] = 'empty outcome changed error';
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[25] D1 還原的條件寫入與 shutdown：存完之後又被別人改過 → 不換回、訊息照實寫「沒有換回」；寫入後、檢查完之前請求結束（arm 之後直接跑 shutdown）→ 照快照換回；正常跑完的工具不留 arm',
		static function () use ( $e_json, $e_new_post, $v_keep, $v_row ) {
			$out  = [];
			$pid  = $e_new_post( [ 'post_title' => 'ysmcp03-140e 25 條件', 'post_content' => $v_keep ] );
			$snap = \YangSheep\MCP\Tools\Core\YSPostRollback::snapshot( $pid );
			wp_update_post( [ 'ID' => $pid, 'post_content' => 'ysmcp03 這次存的' ] );
			$text = [ 'post_content' => 'ysmcp03 這次存的', 'post_title' => 'ysmcp03-140e 25 條件', 'post_excerpt' => '' ];
			wp_update_post( [ 'ID' => $pid, 'post_content' => 'ysmcp03 別人改的' ] );
			$msg = \YangSheep\MCP\Tools\Core\YSPostRollback::undo( $pid, $snap, $text );
			clean_post_cache( $pid );
			if ( 'ysmcp03 別人改的' !== get_post_field( 'post_content', $pid ) || false === strpos( $msg, '沒有換回' ) ) {
				$out[] = [ 'conditional', get_post_field( 'post_content', $pid ), $msg ];
			}
			$pid2  = $e_new_post( [ 'post_title' => 'ysmcp03-140e 25 中斷', 'post_content' => $v_keep, 'menu_order' => 2 ] );
			$keep  = $v_row( $pid2 );
			$snap2 = \YangSheep\MCP\Tools\Core\YSPostRollback::snapshot( $pid2 );
			\YangSheep\MCP\Tools\Core\YSPostRollback::arm( $pid2, $snap2, '測試' );
			wp_update_post( [ 'ID' => $pid2, 'post_content' => 'ysmcp03 寫到一半', 'menu_order' => 9 ] );
			\YangSheep\MCP\Tools\Core\YSPostRollback::on_shutdown();
			if ( $v_row( $pid2 ) !== $keep ) {
				$out[] = [ 'shutdown', $v_row( $pid2 ) ];
			}
			$armed = new \ReflectionProperty( \YangSheep\MCP\Tools\Core\YSPostRollback::class, 'armed' );
			$armed->setAccessible( true );
			if ( [] !== $armed->getValue() ) {
				$out[] = [ 'armed left', array_keys( $armed->getValue() ) ];
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[25] D1 JetEngine CCT 對應的單篇文章存完讀回：JetEngine 把欄位寫進單篇文章時被改成會讀資料的短代碼（content_save_pre）→ ys_mcp_data_shortcode、那筆與那篇都刪掉（07c8359 只看 CCT 那一筆，文章留著）',
		static function () use ( $e_json, &$e_posts, $wpdb, $z_cut ) {
			$module = '\Jet_Engine\Modules\Custom_Content_Types\Module';
			if ( ! function_exists( 'jet_engine' ) || ! class_exists( $module ) || 'active' !== \YangSheep\MCP\Tools\JetEngine\YSJetEnv::cct_state() ) {
				return [ 'skip' => 'JetEngine 的 CCT 模組沒開' ];
			}
			$mgr = $module::instance()->manager;
			if ( ! class_exists( '\Jet_Engine\Modules\Custom_Content_Types\Factory' ) ) {
				require_once $module::instance()->module_path( 'single-item-factory.php' );
				require_once $module::instance()->module_path( 'factory.php' );
				require_once $module::instance()->module_path( 'type-pages.php' );
			}
			$slug  = 'ysmcp03_140e_' . strtolower( wp_generate_password( 4, false, false ) );
			$title = 'ysmcp03-140e 25 CCT 單篇 ' . $slug;
			$tc    = new \Jet_Engine\Modules\Custom_Content_Types\Factory(
				[
					'slug'                      => $slug,
					'name'                      => 'ysmcp03-140e 類型',
					'capability'                => 'manage_options',
					'has_single'                => true,
					'related_post_type'         => 'page',
					'related_post_type_title'   => 'title',
					'related_post_type_content' => 'body',
					'rest_get_enabled'          => false,
					'rest_put_enabled'          => false,
					'rest_post_enabled'         => false,
					'rest_delete_enabled'       => false,
				],
				[
					[ 'title' => '標題', 'name' => 'title', 'object_type' => 'field', 'type' => 'text' ],
					[ 'title' => '內容', 'name' => 'body', 'object_type' => 'field', 'type' => 'textarea' ],
				],
				0
			);
			$tc->db->create_table();
			$mgr->register_instance( $slug, $tc );
			$table = (string) $tc->db->table();
			try {
				add_filter( 'content_save_pre', $z_cut, 99 );
				try {
					$r = \YangSheep\MCP\Tools\JetEngine\YSJetCctTools::save( [ 'cct' => $slug, 'status' => 'publish', 'fields' => [ 'title' => $title, 'body' => 'ysmcp03 [acfysmcp03cut field="ysmcp03_140e_x" post_id="option"]' ] ] );
				} finally {
					remove_filter( 'content_save_pre', $z_cut, 99 );
				}
				$rows  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB
				$pages = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", $title ) ) ); // phpcs:ignore WordPress.DB
				foreach ( $pages as $id ) {
					$e_posts[] = $id; // 舊版留下的也要清掉。
				}
				return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && 0 === $rows && [] === $pages ? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() . ' ' . mb_substr( $r->get_error_message(), 0, 200 ) : 'saved', 'rows' => $rows, 'pages' => count( $pages ) ] );
			} finally {
				$tc->db->drop_table();
				$mgr->register_instance( $slug, null );
			}
		}
	);	$e_try(
		'[25] D1 YS CART 描述存完讀回再檢查（YSCartWriteTools::recheck_saved，product-content-update、product-create／update、批次上架共用）：存下的描述有寫入前與送出的都沒有的會讀資料的短代碼 → ys_mcp_data_shortcode、換回寫入前（讀回核對）；跟送出的一樣照收（07c8359 沒有這一步，只警告讀回不符）',
		static function () use ( $e_json, $wpdb ) {
			$model = '\YangSheep\Ecommerce\Models\YSProduct';
			if ( ! class_exists( $model ) || ! class_exists( \YangSheep\MCP\Tools\YSCart\YSCartWriteTools::class ) ) {
				return [ 'skip' => '這個站沒有 YS CART' ];
			}
			if ( ! method_exists( \YangSheep\MCP\Tools\YSCart\YSCartWriteTools::class, 'recheck_saved' ) ) {
				return '沒有存完讀回再檢查（YSCartWriteTools::recheck_saved）';
			}
			$slug = 'ysmcp03-140e-25-' . strtolower( wp_generate_password( 4, false, false ) );
			$id   = (int) $model::create(
				[
					'title'             => 'ysmcp03-140e 25 商品',
					'slug'              => $slug,
					'type'              => 'simple',
					'status'            => 'draft',
					'price'             => '100',
					'stock_qty'         => -1,
					'description'       => '<p>ysmcp03 原描述</p>',
					'short_description' => 'ysmcp03 原短描述',
				]
			);
			if ( $id <= 0 ) {
				return 'YS CART 建不出測試商品';
			}
			try {
				$out  = [];
				$sent = '<p>ysmcp03 [acfysmcp03cut field="ysmcp03_140e_x" post_id="option"]</p>';
				// 模擬 YS CART 或其他外掛存檔時把送出的值改成會讀資料的短代碼（YS CART 用自己的 mysqli 連線寫，攔不到 SQL）。
				$model::update( $id, [ 'description' => str_replace( 'ysmcp03cut', '', $sent ) ] );
				$r   = \YangSheep\MCP\Tools\YSCart\YSCartWriteTools::recheck_saved( $id, [ 'description' => '<p>ysmcp03 原描述</p>' ], [ 'description' => $sent ], '商品 #' . $id );
				$now = $model::find( $id );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() || ! $now || '<p>ysmcp03 原描述</p>' !== (string) $now->description || false === strpos( $r->get_error_message(), '讀回核對過' ) ) {
					$out[] = [ 'restore', is_wp_error( $r ) ? mb_substr( $r->get_error_message(), 0, 240 ) : 'null', $now ? (string) $now->description : null ];
				}
				$model::update( $id, [ 'short_description' => 'ysmcp03 [acf field="ysmcp03_140e_x" post_id="option"]' ] );
				$r = \YangSheep\MCP\Tools\YSCart\YSCartWriteTools::recheck_saved( $id, [ 'short_description' => 'ysmcp03 原短描述' ], [ 'short_description' => 'ysmcp03 [acf field="ysmcp03_140e_x" post_id="option"]' ], '商品 #' . $id );
				if ( null !== $r ) {
					$out[] = [ 'same as sent', $r->get_error_code() ];
				}
				return [] === $out ? true : $e_json( $out );
			} finally {				$model::force_delete( $id );
				// 只刪這個測試商品的 YS CART 系統日誌（舊版成功時會寫一筆）。
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}ys_ec_logs WHERE channel = 'mcp' AND message LIKE %s", 'YS MCP 修改商品 #' . $id . ' 的%' ) ); // phpcs:ignore WordPress.DB
			}
		}
	);
	// ─── [26] 1.4.0 複審 D2 ───
	// 讓固定點用完額度的一般內容（包裝短代碼包 20 層，沒有會讀資料的短代碼）。
	$w_fill = '<p>ysmcp03 [ab' . $v_nest( 20 ) . 'cd x]</p>';
	// 保守檢查本身（私有，直接看數到的名稱）。
	$w_norm = static function ( string $text ): ?array {
		return ( new \ReflectionMethod( YSShortcodeGuard::class, 'normalized_counts' ) )->invoke( null, $text );
	};
	$w_susp = static function ( string $text, array $known ): bool {
		return (bool) ( new \ReflectionMethod( YSShortcodeGuard::class, 'suspicious' ) )->invoke( null, $text, $known );
	};
	$e_try(
		'[26] D2 B1 保守檢查兩邊同一把尺：舊內容的同名舊短代碼在標籤屬性、HTML 註解、包裝短代碼屬性裡，或名稱後面緊接會被拿掉的 %xx、控制字元、屬性裡被反斜線隔開，加上用完額度的雜訊與只在深層樣子拼得出的同名短代碼 → 拒收（59d7dc7 舊的被拿掉、讓出名額就放行）；同樣的舊內容只加一般內容照收',
		static function () use ( $g_sc, $g_code, $v_tail, $v_nest, $w_fill ) {
			$old_sc = '[jet_engine component=meta_field post_id=1 field=ysmcp03_140e_old]';
			$join   = '<p>ysmcp03 [jet' . $v_nest( 20 ) . '_engine' . $v_tail . ']</p>';
			$bad    = [];
			foreach (
				[
					'attr'    => '<p><span title="' . $old_sc . '">舊</span></p>',
					'comment' => '<p><!-- ' . $old_sc . ' -->舊</p>',
					'wrapped' => '<p>[caption caption="' . $old_sc . '"]舊[/caption]</p>',
					'pct'     => '<p>[jet_engine%41 component=meta_field post_id=1 field=ysmcp03_140e_old]舊</p>',
					'ctrl'    => "<p>[jet_engine\x01 component=meta_field post_id=1 field=ysmcp03_140e_old]舊</p>",
					'slash'   => '<p><span title="[jet\\_engine component=meta_field post_id=1 field=ysmcp03_140e_old]">舊</span></p>',
				] as $label => $old
			) {
				$r = YSShortcodeGuard::check_document( $old . $join, $old, 'content' );
				if ( ! $g_sc( $r ) ) {
					$bad[] = [ $label, $g_code( $r ) ];
				}
				$ok = YSShortcodeGuard::check_document( $old . $w_fill . '<p>ysmcp03 加</p>', $old, 'content' );
				if ( is_wp_error( $ok ) ) {
					$bad[] = [ $label . ' ok', $g_code( $ok ) ];
				}
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[26] D2 S1 保守檢查涵蓋每一步過濾（直接看數到的名稱）：%xx 整個刪掉、script／style 連內容刪掉、引號裡的 > 照 strip_tags、包夾整段拿掉、elementor-template、開頭就是名稱、包裝短代碼在標籤裡要先拆、只有一邊多一個方括號、屬性裡被控制字元或反斜線隔開、十進位實體；十六進位實體不算括號（S7）',
		static function () use ( $w_norm, $v_tail ) {
			$bad = [];
			foreach (
				[
					'pct delete' => [ '<p>[jet%5B_engine' . $v_tail . ']</p>', 'jet_engine' ],
					'script'     => [ '<p>[jet<script>x</script>_engine' . $v_tail . ']</p>', 'jet_engine' ],
					'style'      => [ '<p>[jet<style>x</style>_engine' . $v_tail . ']</p>', 'jet_engine' ],
					'quote gt'   => [ '<p>[jet<a title="x>y">_engine' . $v_tail . ']</p>', 'jet_engine' ],
					'drop pair'  => [ '<p>[jet[caption]x[/caption]_engine' . $v_tail . ']</p>', 'jet_engine' ],
					'template'   => [ '<p>[elementor-[caption]x[/caption]template id=1]</p>', 'elementor-template' ],
					'lead'       => [ 'jet<b></b>_engine' . $v_tail . ']', 'jet_engine' ],
					'wrap first' => [ '<p>[jet<[caption]>[/caption]_engine' . $v_tail . ']</p>', 'jet_engine' ],
					'one side'   => [ '<p>[[caption][/caption]jet_engine' . $v_tail . ']</p>', 'jet_engine' ],
					'ctrl attr'  => [ "<p><a title=\"[jet\x01_engine" . $v_tail . ']">x</a></p>', 'jet_engine' ],
					'slash attr' => [ '<p><a title="[jet\\_engine' . $v_tail . ']">x</a></p>', 'jet_engine' ],
					'decimal'    => [ '<p>&#91;jet_engine' . $v_tail . '&#93;</p>', 'jet_engine' ],
				] as $label => [ $text, $name ]
			) {
				$n = $w_norm( $text );
				if ( ! is_array( $n ) || ( $n[ $name ] ?? 0 ) < 1 ) {
					$bad[] = [ $label, $n ];
				}
			}
			$hex = $w_norm( '<p>ysmcp03 &#x5B;jet_engine' . $v_tail . '&#x5D; &#X5b;acf field="ysmcp03_140e_x"&#x5d;</p>' );
			if ( [] !== $hex ) {
				$bad[] = [ 'hex', $hex ];
			}
			return [] === $bad ? true : (string) wp_json_encode( $bad, JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[26] D2 S1 開頭的名稱各自算：已經展開的樣子只有別的名稱在開頭時，保守檢查拼出另一個名稱在開頭 → 可疑（59d7dc7 用一個布林整個跳過）',
		static function () use ( $w_susp, $v_tail ) {
			$hit = $w_susp( 'jet<b></b>_engine' . $v_tail . '] ysmcp03 開頭', [ 'acf' => 1 ] );
			$no  = $w_susp( 'acf<b></b> field="ysmcp03_140e_x"] ysmcp03 開頭', [ 'acf' => 1 ] );
			return true === $hit && false === $no ? true : (string) wp_json_encode( [ 'hit' => $hit, 'same name' => $no ] );
		}
	);
	$e_try(
		'[26] D2 S7 照規則用十六進位實體顯示短代碼的重內容（用完固定點的額度）：寫入、之後再改 → 照收（59d7dc7 保守檢查把十六進位實體當括號，誤擋）',
		static function () use ( $g_code, $v_tail, $w_fill ) {
			$show  = '<p>ysmcp03 寫法：&#x5B;jet_engine' . $v_tail . '&#x5D; 與 &#x5B;acf field="ysmcp03_140e_x" post_id="option"&#x5D;</p>';
			$first = YSShortcodeGuard::check_document( $w_fill . $show, '', 'content' );
			$next  = YSShortcodeGuard::check_document( $w_fill . $show . '<p>ysmcp03 加</p>', $w_fill . $show, 'content' );
			return ! is_wp_error( $first ) && ! is_wp_error( $next ) ? true : (string) wp_json_encode( [ $g_code( $first ), $g_code( $next ) ], JSON_UNESCAPED_UNICODE );
		}
	);
	$e_try(
		'[26] D2 S2 保守檢查任何一步正則出錯（PCRE 回溯上限壓到 1）→ 算可疑；上限還原後同樣的一般內容不可疑（59d7dc7 正則出錯時放行）',
		static function () use ( $w_susp, $w_fill ) {
			$text  = $w_fill . '<p>ysmcp03 S2 ' . wp_generate_password( 8, false, false ) . ' <b>x</b> [caption]y[/caption] <!-- c --></p>';
			$jit   = (string) ini_get( 'pcre.jit' );
			$limit = (string) ini_get( 'pcre.backtrack_limit' );
			ini_set( 'pcre.jit', '0' ); // phpcs:ignore WordPress.PHP.IniSet
			ini_set( 'pcre.backtrack_limit', '1' ); // phpcs:ignore WordPress.PHP.IniSet
			try {
				$probe = preg_match( '/<(?:[^<>"\']++|"[^"]*+")*+>/', str_repeat( '<b>x</b>', 50 ) );
				$hit   = $w_susp( $text, [] );
			} finally {
				ini_set( 'pcre.jit', $jit ); // phpcs:ignore WordPress.PHP.IniSet
				ini_set( 'pcre.backtrack_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet
			}
			if ( false !== $probe ) {
				return [ 'skip' => '這台的 PCRE 回溯上限壓不出錯誤' ];
			}
			$calm = $w_susp( $text . ' ', [] );
			return true === $hit && false === $calm ? true : (string) wp_json_encode( [ 'hit' => $hit, 'calm' => $calm ] );
		}
	);
	$e_try(
		'[26] D2 拆包裝照 WordPress 留下只有一邊多的方括號：「[[包裝][/包裝]名稱…]」→ 拒收（do_shortcode_tag 把多的 [ 留在輸出前面；59d7dc7 連它一起拆掉）',
		static function () use ( $g_sc, $g_code, $v_tail ) {
			$wp = do_shortcode( '[[caption][/caption]ysmcp03x]' );
			if ( '[ysmcp03x]' !== $wp ) {
				return 'WordPress 的結果不是預期的：' . $wp;
			}
			$r = YSShortcodeGuard::check_value( '<p>ysmcp03 [[caption][/caption]jet_engine' . $v_tail . ']</p>', null, 'v' );
			return $g_sc( $r ) ? true : $g_code( $r );
		}
	);
	$e_try(
		'[26] D2 S4 同一次寫入兩份資料各自不過（描述、頁籤）：合成的錯誤把兩個還原結果都放在最前面，原因接在後面，details 合在一起（單元模擬；YS CART 頁籤要 3.0.2，這台沒有）',
		static function () use ( $e_json ) {
			$a    = YSShortcodeGuard::with_outcome( new \WP_Error( YSShortcodeGuard::CODE, 'ysmcp03 描述原因', [ 'details' => [ [ 'n' => 1 ] ] ] ), '已換回寫入前的描述。' );
			$b    = YSShortcodeGuard::with_outcome( new \WP_Error( YSShortcodeGuard::CODE, 'ysmcp03 頁籤原因', [ 'details' => [ [ 'n' => 2 ] ] ] ), '已換回寫入前的頁籤。' );
			$c    = YSShortcodeGuard::combine( $a, $b );
			$msg  = $c->get_error_message();
			$at   = [ mb_strpos( $msg, '已換回寫入前的描述' ), mb_strpos( $msg, '已換回寫入前的頁籤' ), mb_strpos( $msg, 'ysmcp03 描述原因' ), mb_strpos( $msg, 'ysmcp03 頁籤原因' ) ];
			$data = $c->get_error_data();
			$ok   = YSShortcodeGuard::CODE === $c->get_error_code() && ! in_array( false, $at, true ) && $at[1] < $at[2] && [ [ 'n' => 1 ], [ 'n' => 2 ] ] === ( $data['details'] ?? null );
			return $ok ? true : $e_json( [ $msg, $data ] );
		}
	);
	$e_try(
		'[26] D2 S5 revision-restore 一起寫回的 meta：還原時 meta 存檔被改成會讀資料的短代碼 → ys_mcp_data_shortcode、meta 與文章列都換回寫入前、訊息寫明（59d7dc7 只換回文章列，meta 留著）',
		static function () use ( $e_json, $e_new_post ) {
			$key   = 'ysmcp03_140e_rm';
			$keys  = static fn( $list ) => array_values( array_unique( array_merge( (array) $list, [ 'ysmcp03_140e_rm' ] ) ) );
			$cut   = static fn( $value ) => is_string( $value ) ? str_replace( 'ysmcp03cut', '', $value ) : $value;
			$quiet = '<p>ysmcp03 丙</p>';
			add_filter( 'wp_post_revision_meta_keys', $keys );
			try {
				$pid = $e_new_post( [ 'post_title' => 'ysmcp03-140e 26 還原 meta', 'post_content' => '<p>ysmcp03 甲</p>', 'post_status' => 'publish' ] );
				update_post_meta( $pid, $key, 'ysmcp03 [acfysmcp03cut field="ysmcp03_140e_x" post_id="option"]' );
				wp_update_post( [ 'ID' => $pid, 'post_content' => '<p>ysmcp03 乙</p>' ] );
				update_post_meta( $pid, $key, 'ysmcp03 原 meta' );
				wp_update_post( [ 'ID' => $pid, 'post_content' => $quiet ] );
				$rev = 0;
				foreach ( wp_get_post_revisions( $pid ) as $one ) {
					if ( false !== strpos( (string) get_post_meta( $one->ID, $key, true ), 'ysmcp03cut' ) ) {
						$rev = (int) $one->ID;
						break;
					}
				}
				if ( $rev <= 0 ) {
					return '修訂版沒有帶 meta（這台的 WordPress 不支援 revisioned meta）';
				}
				add_filter( 'sanitize_post_meta_' . $key, $cut );
				try {
					$r = \YangSheep\MCP\Tools\Core\YSPostLifecycleTools::restore_revision( [ 'post_id' => $pid, 'revision_id' => $rev ] );
				} finally {
					remove_filter( 'sanitize_post_meta_' . $key, $cut );
				}
				wp_cache_delete( $pid, 'post_meta' );
				clean_post_cache( $pid );
				$meta    = get_post_meta( $pid, $key, false );
				$content = (string) get_post_field( 'post_content', $pid );
				$msg     = is_wp_error( $r ) ? $r->get_error_message() : '';
				return is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code() && [ 'ysmcp03 原 meta' ] === $meta && $quiet === $content && false !== strpos( $msg, '已換回寫入前的值' )
					? true : $e_json( [ is_wp_error( $r ) ? $r->get_error_code() : 'restored', 'meta' => $meta, 'content' => $content, mb_substr( $msg, 0, 240 ) ] );
			} finally {
				remove_filter( 'wp_post_revision_meta_keys', $keys );
			}
		}
	);
	$e_try(
		'[26] D2 S6 shutdown 還原的條件是這個請求寫進去的值：寫入後別人直接改了資料庫 → 不換回、留著別人的（59d7dc7 重讀目前的值當條件，蓋掉別人）；arm 之後沒經 wp_insert_post 寫（沒記到寫入）→ 文章列不動',
		static function () use ( $e_json, $e_new_post, $v_keep, $wpdb ) {
			$out  = [];
			$read = static function ( int $id ) use ( $wpdb ): string {
				return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB
			};
			$pid  = $e_new_post( [ 'post_title' => 'ysmcp03-140e 26 shutdown 別人', 'post_content' => $v_keep ] );
			\YangSheep\MCP\Tools\Core\YSPostRollback::arm( $pid, \YangSheep\MCP\Tools\Core\YSPostRollback::snapshot( $pid ), '測試' );
			wp_update_post( [ 'ID' => $pid, 'post_content' => 'ysmcp03 這個請求寫的' ] );
			$wpdb->update( $wpdb->posts, [ 'post_content' => 'ysmcp03 別人改的' ], [ 'ID' => $pid ] ); // phpcs:ignore WordPress.DB
			clean_post_cache( $pid );
			\YangSheep\MCP\Tools\Core\YSPostRollback::on_shutdown();
			if ( 'ysmcp03 別人改的' !== $read( $pid ) ) {
				$out[] = [ 'other writer', $read( $pid ) ];
			}
			$pid2 = $e_new_post( [ 'post_title' => 'ysmcp03-140e 26 shutdown 沒記到', 'post_content' => $v_keep ] );
			\YangSheep\MCP\Tools\Core\YSPostRollback::arm( $pid2, \YangSheep\MCP\Tools\Core\YSPostRollback::snapshot( $pid2 ), '測試' );
			$wpdb->update( $wpdb->posts, [ 'post_content' => 'ysmcp03 直接寫的' ], [ 'ID' => $pid2 ] ); // phpcs:ignore WordPress.DB
			clean_post_cache( $pid2 );
			\YangSheep\MCP\Tools\Core\YSPostRollback::on_shutdown();
			if ( 'ysmcp03 直接寫的' !== $read( $pid2 ) ) {
				$out[] = [ 'not captured', $read( $pid2 ) ];
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[26] D2 S6 Elementor 存檔後、檢查完之前請求結束，元素資料這時已被別人改過 → shutdown 不蓋回寫入前的（59d7dc7 無條件寫回）',
		static function () use ( $e_has_el, $e15ins, $e15w, $e_raw, $e14p, $wpdb, $e_json ) {
			if ( ! $e_has_el ) {
				return [ 'skip' => '沒有 Elementor' ];
			}
			$other = null;
			$hook  = static function ( $document ) use ( $e14p, $wpdb, &$other ): void {
				if ( null !== $other || ! is_object( $document ) || ! method_exists( $document, 'get_main_id' ) || (int) $document->get_main_id() !== $e14p ) {
					return;
				}
				$raw   = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_elementor_data'", $e14p ) ); // phpcs:ignore WordPress.DB
				$other = str_replace( 'ysmcp03 S6 alpha', 'ysmcp03 S6 bravo', $raw );
				$wpdb->update( $wpdb->postmeta, [ 'meta_value' => $other ], [ 'post_id' => $e14p, 'meta_key' => '_elementor_data' ] ); // phpcs:ignore WordPress.DB
				wp_cache_delete( $e14p, 'post_meta' );
				\YangSheep\MCP\Tools\Core\YSPostRollback::on_shutdown(); // 模擬存檔後、檢查完之前請求結束。
			};
			add_action( 'elementor/document/after_save', $hook, 10, 1 );
			try {
				[ $r ] = $e15ins( $e15w( 'text-editor', [ 'editor' => '<p>ysmcp03 S6 alpha</p>' ] ) );
			} finally {
				remove_action( 'elementor/document/after_save', $hook, 10 );
			}
			$now = $e_raw( $e14p );
			return null !== $other && false !== strpos( $other, 'ysmcp03 S6 bravo' ) && $now === $other
				? true : $e_json( [ 'hooked' => null !== $other, 'kept_other' => $now === $other, $r['code'] ?? '', mb_substr( (string) ( $r['text'] ?? '' ), 0, 200 ) ] );
		}
	);
	$e_try(
		'[26] D2 L3 Elementor 存檔時出錯（例外）而文章列已被這次存檔改過 → 元素資料與文章列都換回，訊息後面接上文章列的還原結果（59d7dc7 例外分支丟掉這段）',
		static function () use ( $e_has_el, $e15ins, $e15w, $e_raw, $e14p, $e_json ) {
			if ( ! $e_has_el ) {
				return [ 'skip' => '沒有 Elementor' ];
			}
			clean_post_cache( $e14p );
			$title = (string) get_post_field( 'post_title', $e14p );
			$raw   = $e_raw( $e14p );
			$hook  = static function ( $document ) use ( $e14p, $title ): void {
				if ( is_object( $document ) && method_exists( $document, 'get_main_id' ) && (int) $document->get_main_id() === $e14p ) {
					wp_update_post( [ 'ID' => $e14p, 'post_title' => $title . ' L3' ] );
					throw new \RuntimeException( 'ysmcp03 L3 模擬 Elementor 存檔出錯' );
				}
			};
			add_action( 'elementor/document/before_save', $hook, 10, 1 );
			try {
				[ $r ] = $e15ins( $e15w( 'text-editor', [ 'editor' => '<p>ysmcp03 L3</p>' ] ) );
			} finally {
				remove_action( 'elementor/document/before_save', $hook, 10 );
			}
			clean_post_cache( $e14p );
			$now = (string) get_post_field( 'post_title', $e14p );
			return 'elementor_save_failed' === $r['code'] && false !== strpos( $r['text'], '已換回寫入前的整篇' ) && $title === $now && $raw === $e_raw( $e14p )
				? true : $e_json( [ $r['code'], mb_substr( $r['text'], 0, 300 ), 'title' => $now, 'data_same' => $raw === $e_raw( $e14p ) ] );
		}
	);
	$e_try(
		'[26] D2 L2 換回整篇時 SQL 本身失敗 → 訊息寫「資料庫寫入失敗」，不寫成「又被改過」（59d7dc7 寫成又被改過）',
		static function () use ( $e_new_post, $v_keep, $wpdb ) {
			$pid  = $e_new_post( [ 'post_title' => 'ysmcp03-140e 26 SQL', 'post_content' => $v_keep ] );
			$snap = \YangSheep\MCP\Tools\Core\YSPostRollback::snapshot( $pid );
			wp_update_post( [ 'ID' => $pid, 'post_content' => 'ysmcp03 這次存的' ] );
			clean_post_cache( $pid );
			$text  = [ 'post_content' => 'ysmcp03 這次存的', 'post_title' => 'ysmcp03-140e 26 SQL', 'post_excerpt' => '' ];
			// 條件寫入那一句（1.4.0 複審 D3 起比對加 BINARY）。
			$break = static fn( $q ) => is_string( $q ) && 0 === strpos( ltrim( $q ), "UPDATE {$wpdb->posts} SET" ) && 1 === preg_match( '/WHERE ID = ' . $pid . ' AND (?:BINARY )?post_content/', $q ) ? 'SELECT 1 FROM ysmcp03_140e_no_such_table' : $q;
			add_filter( 'query', $break );
			$quiet = $wpdb->suppress_errors( true );
			try {
				$msg = \YangSheep\MCP\Tools\Core\YSPostRollback::undo( $pid, $snap, $text );
			} finally {
				remove_filter( 'query', $break );
				$wpdb->suppress_errors( $quiet );
			}
			return false !== strpos( $msg, '資料庫寫入失敗' ) && false === strpos( $msg, '又被改過' ) ? true : mb_substr( $msg, 0, 300 );
		}
	);
	$e_try(
		'[26] D2 L4 JetEngine CCT 改回原值前先讀：存完之後那筆又被改過 → 不蓋、訊息寫「沒有改回」；還是存完的值 → 改回寫入前（59d7dc7 直接覆寫）',
		static function () use ( $e_json, $wpdb ) {
			$module = '\Jet_Engine\Modules\Custom_Content_Types\Module';
			if ( ! function_exists( 'jet_engine' ) || ! class_exists( $module ) || 'active' !== \YangSheep\MCP\Tools\JetEngine\YSJetEnv::cct_state() ) {
				return [ 'skip' => 'JetEngine 的 CCT 模組沒開' ];
			}
			$mgr = $module::instance()->manager;
			if ( ! class_exists( '\Jet_Engine\Modules\Custom_Content_Types\Factory' ) ) {
				require_once $module::instance()->module_path( 'single-item-factory.php' );
				require_once $module::instance()->module_path( 'factory.php' );
				require_once $module::instance()->module_path( 'type-pages.php' );
			}
			$slug = 'ysmcp03_140e_' . strtolower( wp_generate_password( 4, false, false ) );
			$tc   = new \Jet_Engine\Modules\Custom_Content_Types\Factory(
				[
					'slug'                => $slug,
					'name'                => 'ysmcp03-140e 類型',
					'capability'          => 'manage_options',
					'rest_get_enabled'    => false,
					'rest_put_enabled'    => false,
					'rest_post_enabled'   => false,
					'rest_delete_enabled' => false,
				],
				[
					[ 'title' => '標題', 'name' => 'title', 'object_type' => 'field', 'type' => 'text' ],
				],
				0
			);
			$tc->db->create_table();
			$mgr->register_instance( $slug, $tc );
			$table = (string) $tc->db->table();
			try {
				$wpdb->insert( $table, [ 'cct_status' => 'publish', 'title' => 'ysmcp03 原' ] ); // phpcs:ignore WordPress.DB
				$id     = (int) $wpdb->insert_id;
				$env    = \YangSheep\MCP\Tools\JetEngine\YSJetEnv::class;
				$before = $env::cct_item( $tc, $id );
				$wpdb->update( $table, [ 'title' => 'ysmcp03 這次存的' ], [ '_ID' => $id ] ); // phpcs:ignore WordPress.DB
				$after = $env::cct_item( $tc, $id );
				$wpdb->update( $table, [ 'title' => 'ysmcp03 別人改的' ], [ '_ID' => $id ] ); // phpcs:ignore WordPress.DB
				$undo  = new \ReflectionMethod( \YangSheep\MCP\Tools\JetEngine\YSJetCctTools::class, 'undo' );
				$plan  = [ 'factory' => $tc, 'before' => $before, 'fields' => [ 'title' => [ 'title' => '標題', 'name' => 'title', 'object_type' => 'field', 'type' => 'text' ] ], 'slug' => $slug ];
				$title = static fn(): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT title FROM `{$table}` WHERE _ID = %d", $id ) ); // phpcs:ignore WordPress.DB
				$out   = [];
				$msg   = (string) $undo->invoke( null, $plan, $id, $after );
				if ( 'ysmcp03 別人改的' !== $title() || false === strpos( $msg, '沒有改回' ) ) {
					$out[] = [ 'changed after save', $title(), mb_substr( $msg, 0, 160 ) ];
				}
				$wpdb->update( $table, [ 'title' => 'ysmcp03 這次存的' ], [ '_ID' => $id ] ); // phpcs:ignore WordPress.DB
				$msg = (string) $undo->invoke( null, $plan, $id, $after );
				if ( 'ysmcp03 原' !== $title() ) {
					$out[] = [ 'restore', $title(), mb_substr( $msg, 0, 160 ) ];
				}
				return [] === $out ? true : $e_json( $out );
			} finally {
				$tc->db->drop_table();
				$mgr->register_instance( $slug, null );
			}
		}
	);
	$e_try(
		'[26] D2 L6 換回狀態、日期後重排排程：排程文章改日期被擋 → 換回後排程時間回到原本的；已發佈的改成排程被擋 → 換回後沒有排程（59d7dc7 排程留在被擋的那次）',
		static function () use ( $e_json, $e_new_post, $z_cut, $v_body, $v_keep ) {
			$out = [];
			$d1  = wp_date( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS );
			$d2  = wp_date( 'Y-m-d H:i:s', time() + 5 * DAY_IN_SECONDS );
			$pid = $e_new_post( [ 'post_title' => 'ysmcp03-140e 26 排程', 'post_content' => $v_keep, 'post_status' => 'future', 'post_date' => $d1 ] );
			$ids = [ $pid ];
			try {
				$t0 = wp_next_scheduled( 'publish_future_post', [ $pid ] );
				add_filter( 'content_save_pre', $z_cut, 99 );
				try {
					$u = YSPostTools::update_post( [ 'post_id' => $pid, 'content' => $v_body, 'date' => $d2 ] );
				} finally {
					remove_filter( 'content_save_pre', $z_cut, 99 );
				}
				clean_post_cache( $pid );
				$t1 = wp_next_scheduled( 'publish_future_post', [ $pid ] );
				if ( ! is_wp_error( $u ) || YSShortcodeGuard::CODE !== $u->get_error_code() || false === $t0 || $t1 !== $t0 || 'future' !== get_post_status( $pid ) ) {
					$out[] = [ 'future', is_wp_error( $u ) ? $u->get_error_code() : 'written', 't0' => $t0, 't1' => $t1, get_post_status( $pid ) ];
				}
				$pub   = $e_new_post( [ 'post_title' => 'ysmcp03-140e 26 已發佈', 'post_content' => $v_keep, 'post_status' => 'publish' ] );
				$ids[] = $pub;
				add_filter( 'content_save_pre', $z_cut, 99 );
				try {
					$v = YSPostTools::update_post( [ 'post_id' => $pub, 'content' => $v_body, 'status' => 'future', 'date' => $d2 ] );
				} finally {
					remove_filter( 'content_save_pre', $z_cut, 99 );
				}
				clean_post_cache( $pub );
				$t2 = wp_next_scheduled( 'publish_future_post', [ $pub ] );
				if ( ! is_wp_error( $v ) || YSShortcodeGuard::CODE !== $v->get_error_code() || false !== $t2 || 'publish' !== get_post_status( $pub ) ) {
					$out[] = [ 'publish', is_wp_error( $v ) ? $v->get_error_code() : 'written', 't2' => $t2, get_post_status( $pub ) ];
				}
			} finally {
				foreach ( $ids as $id ) {
					wp_clear_scheduled_hook( 'publish_future_post', [ $id ] );
				}
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[26] D2 L7 存完讀回再檢查分組比：標題本來就有的會讀資料的短代碼，這次標題改掉、存檔時在內容裡拼出同一個（從不會執行的欄位搬到會執行的；內容是純文字，同一個短代碼只算一次）→ 擋、標題與內容都換回（59d7dc7 不分位置，數量沒變就當成舊的照收）；標題、內容都本來就有的照收',
		static function () use ( $e_json, $e_new_post, $z_cut, $v_body, $v_keep ) {
			$out = [];
			$sc  = '[acf field="ysmcp03_140e_x" post_id="option"]';
			$pid = $e_new_post( [ 'post_title' => 'ysmcp03-140e 26 標題 ' . $sc, 'post_content' => $v_keep ] );
			add_filter( 'content_save_pre', $z_cut, 99 );
			try {
				$u = YSPostTools::update_post( [ 'post_id' => $pid, 'title' => 'ysmcp03-140e 26 標題 改', 'content' => 'ysmcp03 [acfysmcp03cut field="ysmcp03_140e_x" post_id="option"]' ] );
			} finally {
				remove_filter( 'content_save_pre', $z_cut, 99 );
			}
			clean_post_cache( $pid );
			$now = (string) get_post_field( 'post_content', $pid );
			if ( ! is_wp_error( $u ) || YSShortcodeGuard::CODE !== $u->get_error_code() || $v_keep !== $now || 'ysmcp03-140e 26 標題 ' . $sc !== get_post_field( 'post_title', $pid ) ) {
				$out[] = [ 'moved', is_wp_error( $u ) ? $u->get_error_code() : 'written', mb_substr( $now, 0, 120 ) ];
			}
			$pid2 = $e_new_post( [ 'post_title' => 'ysmcp03-140e 26 兩邊 ' . $sc, 'post_content' => '<p>ysmcp03 ' . $sc . '</p>' ] );
			$w    = YSPostTools::update_post( [ 'post_id' => $pid2, 'content' => '<p>ysmcp03 ' . $sc . ' 加</p>' ] );
			if ( is_wp_error( $w ) ) {
				$out[] = [ 'both', $w->get_error_code(), mb_substr( $w->get_error_message(), 0, 160 ) ];
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[26] D2 L8 post-create 的分類在改成公開之前就設好：轉成「發佈」時已經是要求的分類（59d7dc7 先發佈再設分類）',
		static function () use ( $e_json, &$e_posts, $wpdb ) {
			$term = wp_insert_term( 'ysmcp03-140e 26 分類 ' . wp_generate_password( 4, false, false ), 'category' );
			if ( is_wp_error( $term ) ) {
				return '建不出測試分類：' . $term->get_error_message();
			}
			$tid   = (int) $term['term_id'];
			$seen  = null;
			$watch = static function ( $new, $old, $post ) use ( &$seen ): void {
				if ( 'publish' === $new && 'publish' !== $old && $post instanceof \WP_Post && 0 === strpos( (string) $post->post_title, 'ysmcp03-140e 26 分類文' ) ) {
					$seen = array_map( 'intval', (array) wp_get_object_terms( $post->ID, 'category', [ 'fields' => 'ids' ] ) );
				}
			};
			add_action( 'transition_post_status', $watch, 10, 3 );
			try {
				$c = YSPostTools::create_post( [ 'post_type' => 'post', 'title' => 'ysmcp03-140e 26 分類文', 'content' => '<!-- wp:paragraph --><p>ysmcp03 一般</p><!-- /wp:paragraph -->', 'status' => 'publish', 'categories' => [ $tid ] ] );
			} finally {
				remove_action( 'transition_post_status', $watch, 10 );
				foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s", 'ysmcp03-140e 26 分類文' ) ) as $made ) { // phpcs:ignore WordPress.DB
					$e_posts[] = (int) $made;
				}
			}
			$ok = ! is_wp_error( $c ) && is_array( $seen ) && in_array( $tid, $seen, true );
			foreach ( $e_posts as $made ) {
				if ( 'ysmcp03-140e 26 分類文' === get_post_field( 'post_title', $made ) ) {
					wp_delete_post( $made, true );
				}
			}
			wp_delete_term( $tid, 'category' );
			$gone = null === get_term( $tid, 'category' );
			return $ok && $gone ? true : $e_json( [ is_wp_error( $c ) ? $c->get_error_code() : 'created', 'seen' => $seen, 'term gone' => $gone ] );
		}
	);

	// ─── [27] 1.4.0 複審 D3：實際執行偵測、時間與大小上限、靜態層補強、還原補齊 ───
	// 三種放行結構（抽象：B-1 雜訊加註解裡的名稱前綴加「實體被包裝切開」；B-2 第一輪留下名稱後面緊接引號的包裝開頭、第二輪才接出名稱；
	// B-3 名稱被兩種行為不同的包裝切成三段）。WordPress 第一次 do_shortcode 就把被拒名稱接起來（第二次才執行；測具只跑一次確認結構）。
	$x_junk = 'a\\b &#91;c %41d <b>e</b> [caption]f[/caption] g\\\\h &#93;';
	$x_b1p  = '&#9[caption]1;jet_engine' . $v_tail . ']';
	$x_b1   = $x_junk . ' <!-- [jet<zz>_enginex --> ' . $x_b1p . ' ysmcp03';
	$x_b2   = '<p>[[caption]caption"x [jet[caption]_engine' . $v_tail . '] ysmcp03</p>';
	$x_b3   = '<p>[jet[gallery ids="999999999"]x[/gallery]_eng[caption]ine[/caption]' . $v_tail . '] ysmcp03</p>';
	// 第三方包裝的輸出才接出被拒名稱（靜態模型不知道它做什麼：只有實際執行偵測看得到）：包住的內容反過來輸出。
	$x_rev  = static fn( string $inner ): string => '<p>[ysmcp03_140e_rev]' . strrev( ' ' . $inner ) . '[/ysmcp03_140e_rev] ysmcp03</p>';
	$x_revs = static function (): void {
		add_shortcode( 'ysmcp03_140e_rev', static fn( $a, $c = '' ) => strrev( (string) $c ) );
	};
	$x_min = static function (): int {
		$hook = $GLOBALS['wp_filter']['pre_do_shortcode_tag'] ?? null;
		return $hook instanceof \WP_Hook ? count( $hook->callbacks[ PHP_INT_MIN ] ?? [] ) + count( $hook->callbacks[ PHP_INT_MAX ] ?? [] ) : 0;
	};
	$e_try(
		'[27] D3 B-1、B-2、B-3 三種結構（WordPress 第一次 do_shortcode 就接出被拒名稱）走 YSHtmlGuard::check_document（文章內容寫入點）→ ys_mcp_data_shortcode（5cbd654 放行）',
		static function () use ( $x_b1, $x_b1p, $x_b2, $x_b3, $e_json ) {
			$out = [];
			foreach ( [ 'b1' => [ $x_b1, $x_b1p ], 'b2' => [ $x_b2, $x_b2 ], 'b3' => [ $x_b3, $x_b3 ] ] as $label => [ $text, $piece ] ) {
				$once = (string) @do_shortcode( $piece ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- 核心 caption 收到 null 內容會有 PHP 8 的 deprecated 提示。
				if ( false === strpos( $once, '[jet_engine component=meta_field' ) ) {
					$out[] = [ $label, 'WordPress 第一次 do_shortcode 沒接出名稱', mb_substr( $once, 0, 160 ) ];
					continue;
				}
				$r = YSHtmlGuard::check_document( $text, '', 'content' );
				if ( ! is_wp_error( $r ) || YSShortcodeGuard::CODE !== $r->get_error_code() ) {
					$out[] = [ $label, is_wp_error( $r ) ? $r->get_error_code() : 'accepted' ];
				}
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[27] D3 靜態層也補：B-1 保守檢查數被拿掉的註解時先拿掉標籤（跟樣子那邊同一把尺）；B-2 拆包裝每一輪照當下的文字重找名稱、每輪各算一個樣子；B-3 被拒名稱開頭、實體開頭緊接包裝 → scan_document 有發現（5cbd654 沒有）',
		static function () use ( $x_b1, $x_b2, $x_b3, $w_norm, $e_json ) {
			$out  = [];
			$norm = $w_norm( '<p>ysmcp03 <!-- [jet<zz>_enginex --></p>' );
			if ( ! is_array( $norm ) || ( $norm['jet_engine'] ?? 0 ) < 1 ) {
				$out[] = [ 'b1 norm', $norm ];
			}
			foreach ( [ 'b1' => $x_b1, 'b2' => $x_b2, 'b3' => $x_b3 ] as $label => $text ) {
				if ( [] === YSShortcodeGuard::scan_document( $text ) ) {
					$out[] = [ $label, 'scan_document 沒有發現' ];
				}
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[27] D3 實際執行偵測：第三方包裝的輸出才接出被拒短代碼（靜態檢查看不到）→ check_document、check_value、recheck_stored 都擋；舊內容一字不差帶著再加一段照收（5cbd654 放行）',
		static function () use ( $x_rev, $x_revs, $v_tail, $e_json ) {
			$x_revs();
			try {
				$text = $x_rev( '[jet_engine' . $v_tail . ']' );
				$once = (string) do_shortcode( $text );
				if ( false === strpos( $once, '[jet_engine component=meta_field' ) ) {
					return '包裝沒接出名稱：' . mb_substr( $once, 0, 160 );
				}
				$static = YSShortcodeGuard::scan_document( $text );
				$a      = YSShortcodeGuard::check_document( $text, '', 'content' );
				$b      = YSShortcodeGuard::check_value( [ 'k' => $text ], null, 'v' );
				$c      = YSShortcodeGuard::recheck_stored( [ 'k' => $text ], [ 'k' => '<p>ysmcp03 原</p>' ], [ 'k' => '<p>ysmcp03 送</p>' ], 'f' );
				$keep   = YSShortcodeGuard::check_document( $text . '<p>ysmcp03 加</p>', $text, 'content' );
				$sc     = static fn( $r ): bool => is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code();
				return [] === $static && $sc( $a ) && $sc( $b ) && $sc( $c ) && ! is_wp_error( $keep )
					? true : $e_json( [ 'static' => count( $static ), 'doc' => $sc( $a ), 'value' => $sc( $b ), 'recheck' => $sc( $c ), 'keep' => is_wp_error( $keep ) ? $keep->get_error_code() : 'ok' ] );
			} finally {
				remove_shortcode( 'ysmcp03_140e_rev' );
			}
		}
	);
	$e_try(
		'[27] D3 存完讀回再檢查：實際執行偵測只看會執行短代碼的那一組（內容）；不會執行的（標題、摘要）照舊只有靜態檢查（5cbd654 內容也沒有偵測）',
		static function () use ( $x_rev, $x_revs, $v_tail, $e_json ) {
			$x_revs();
			try {
				$bad = $x_rev( '[jet_engine' . $v_tail . ']' );
				$grp = YSShortcodeGuard::run_groups( [ 'post_title', 'post_excerpt' ] );
				$t   = YSShortcodeGuard::recheck_stored( [ 'post_title' => $bad, 'post_content' => '<p>ysmcp03</p>' ], [ 'post_title' => 'ysmcp03 原', 'post_content' => '<p>ysmcp03</p>' ], [ 'post_title' => 'ysmcp03 送', 'post_content' => '<p>ysmcp03</p>' ], 'f', $grp );
				$c   = YSShortcodeGuard::recheck_stored( [ 'post_title' => 'ysmcp03 原', 'post_content' => $bad ], [ 'post_title' => 'ysmcp03 原', 'post_content' => '<p>ysmcp03</p>' ], [ 'post_title' => 'ysmcp03 原', 'post_content' => '<p>ysmcp03 送</p>' ], 'f', $grp );
			} finally {
				remove_shortcode( 'ysmcp03_140e_rev' );
			}
			return null === $t && is_wp_error( $c ) && YSShortcodeGuard::CODE === $c->get_error_code() ? true : $e_json( [ 'title' => null === $t ? 'null' : $t->get_error_code(), 'content' => is_wp_error( $c ) ? $c->get_error_code() : 'null' ] );
		}
	);
	$e_try(
		'[27] D3 偵測期間是匿名訪客看存的那一篇（帳號 0、global $post＝目標，寫入前檢查是 null），直接輸出的收掉；結束後帳號、$post、output buffer、pre_do_shortcode_tag 都還原（5cbd654 沒有偵測）',
		static function () use ( $e_new_post, $e_admin, $x_min, $e_json ) {
			$seen = [];
			add_shortcode(
				'ysmcp03_140e_who',
				static function () use ( &$seen ) {
					$p      = $GLOBALS['post'] ?? null;
					$seen[] = [ get_current_user_id(), $p instanceof \WP_Post ? (int) $p->ID : null ];
					echo 'ysmcp03 echo'; // phpcs:ignore WordPress.Security.EscapeOutput
					return '';
				}
			);
			$pid   = $e_new_post( [ 'post_title' => 'ysmcp03-140e 27 目標', 'post_content' => '<p>ysmcp03</p>' ] );
			$other = $e_new_post( [ 'post_title' => 'ysmcp03-140e 27 原本的 post', 'post_content' => '<p>ysmcp03</p>' ] );
			$had   = array_key_exists( 'post', $GLOBALS );
			$prev  = $had ? $GLOBALS['post'] : null;
			$mark  = get_post( $other );
			$GLOBALS['post'] = $mark; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$hooks = $x_min();
			try {
				ob_start();
				$level = ob_get_level();
				$r     = YSShortcodeGuard::recheck_stored( [ 'c' => '<p>[ysmcp03_140e_who] ysmcp03 一</p>' ], [ 'c' => '<p>x</p>' ], [ 'c' => '<p>y</p>' ], 'f', null, get_post( $pid ) );
				$d     = YSShortcodeGuard::check_document( '<p>[ysmcp03_140e_who] ysmcp03 二</p>', '', 'content' );
				$after = ob_get_level();
				$buf   = (string) ob_get_clean();
				$state = [
					'user'   => get_current_user_id(),
					'obj'    => wp_get_current_user()->ID,
					'post'   => ( $GLOBALS['post'] ?? null ) === $mark,
					'ob'     => $after === $level,
					'buf'    => $buf,
					'hooks'  => $x_min() === $hooks,
					'seen'   => $seen,
					'result' => [ null === $r ? 'null' : 'error', is_wp_error( $d ) ? 'error' : 'ok' ],
				];
			} finally {
				remove_shortcode( 'ysmcp03_140e_who' );
				if ( $had ) {
					$GLOBALS['post'] = $prev; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				} else {
					unset( $GLOBALS['post'] );
				}
			}
			$ok = $e_admin === $state['user'] && $e_admin === $state['obj'] && $state['post'] && $state['ob'] && '' === $state['buf'] && $state['hooks']
				&& in_array( [ 0, $pid ], $seen, true ) && in_array( [ 0, null ], $seen, true ) && [ 'null', 'ok' ] === $state['result'];
			return $ok ? true : $e_json( $state );
		}
	);
	$e_try(
		'[27] D3 偵測攔到被拒的不執行：ys_mcp_data_shortcodes 加的名稱（站上有註冊、沒註冊的都算）被包裝接出 → 拒收、callback 沒跑；沒註冊的名稱偵測完拿掉（5cbd654 放行）',
		static function () use ( $x_rev, $x_revs, $e_json ) {
			$ran  = false;
			$deny = static fn( $list ) => (array) $list + [
				'ysmcp03_140e_deny'  => 'ysmcp03 測試拒絕',
				'ysmcp03_140e_ghost' => 'ysmcp03 測試沒註冊',
			];
			add_filter( 'ys_mcp_data_shortcodes', $deny );
			add_shortcode(
				'ysmcp03_140e_deny',
				static function () use ( &$ran ) {
					$ran = true;
					return 'ysmcp03 秘密';
				}
			);
			$x_revs();
			try {
				$a = YSShortcodeGuard::check_document( $x_rev( '[ysmcp03_140e_deny a=1]' ), '', 'content' );
				$b = YSShortcodeGuard::check_document( $x_rev( '[ysmcp03_140e_ghost a=1]' ), '', 'content' );
			} finally {
				remove_filter( 'ys_mcp_data_shortcodes', $deny );
				remove_shortcode( 'ysmcp03_140e_deny' );
				remove_shortcode( 'ysmcp03_140e_rev' );
			}
			$sc = static fn( $r ): bool => is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code();
			return $sc( $a ) && $sc( $b ) && false === $ran && ! shortcode_exists( 'ysmcp03_140e_ghost' )
				? true : $e_json( [ 'deny' => $sc( $a ), 'ghost' => $sc( $b ), 'ran' => $ran, 'ghost left' => shortcode_exists( 'ysmcp03_140e_ghost' ) ] );
		}
	);
	$e_try(
		'[27] D3 偵測時出錯當有發現：短代碼丟例外、do_shortcode_tag filter 丟例外 → 新的拒收、一字不差的舊內容照收；狀態照樣還原（5cbd654 放行）',
		static function () use ( $e_admin, $x_min, $e_json ) {
			add_shortcode(
				'ysmcp03_140e_boom',
				static function () {
					throw new \RuntimeException( 'ysmcp03 boom' );
				}
			);
			add_shortcode( 'ysmcp03_140e_ok', static fn() => 'ysmcp03 ok' );
			$throw = static function ( $output, $tag ) {
				if ( 'ysmcp03_140e_ok' === $tag ) {
					throw new \RuntimeException( 'ysmcp03 filter boom' );
				}
				return $output;
			};
			add_filter( 'do_shortcode_tag', $throw, 10, 2 );
			$hooks = $x_min();
			$level = ob_get_level();
			$stack = $GLOBALS['wp_current_filter'] ?? [];
			try {
				$t1 = '<p>[ysmcp03_140e_boom] ysmcp03</p>';
				$t2 = '<p>[ysmcp03_140e_ok] ysmcp03</p>';
				$a  = YSShortcodeGuard::check_document( $t1, '', 'content' );
				$b  = YSShortcodeGuard::check_document( $t2, '', 'content' );
				$a2 = YSShortcodeGuard::check_document( $t1, $t1, 'content' );
				$b2 = YSShortcodeGuard::check_document( $t2, $t2, 'content' );
			} finally {
				remove_filter( 'do_shortcode_tag', $throw, 10 );
				remove_shortcode( 'ysmcp03_140e_boom' );
				remove_shortcode( 'ysmcp03_140e_ok' );
			}
			$sc = static fn( $r ): bool => is_wp_error( $r ) && YSShortcodeGuard::CODE === $r->get_error_code();
			$same_stack = ( $GLOBALS['wp_current_filter'] ?? [] ) === $stack;
			return $sc( $a ) && $sc( $b ) && ! is_wp_error( $a2 ) && ! is_wp_error( $b2 ) && get_current_user_id() === $e_admin && ob_get_level() === $level && $x_min() === $hooks && $same_stack
				? true : $e_json( [ 'boom' => $sc( $a ), 'filter' => $sc( $b ), 'same1' => ! is_wp_error( $a2 ), 'same2' => ! is_wp_error( $b2 ), 'user' => get_current_user_id(), 'ob' => ob_get_level() === $level, 'current_filter' => $same_stack ] );
		}
	);
	$e_try(
		'[27] D3 時間上限（ys_mcp_shortcode_check_seconds 壓到極小）與大小上限（ys_mcp_shortcode_probe_bytes 壓到 16）：內容改了 → 寫入前拒收、讀回再檢查當有發現；一字不差的舊內容照收（5cbd654 沒有上限）',
		static function () use ( $e_json ) {
			$old  = '<p>ysmcp03 [caption]x[/caption]</p>';
			$new  = $old . '<p>ysmcp03 改</p>';
			$out  = [];
			$tiny = static fn() => 0.000001;
			add_filter( 'ys_mcp_shortcode_check_seconds', $tiny );
			try {
				$a  = YSShortcodeGuard::check_document( $new, $old, 'content' );
				$a2 = YSShortcodeGuard::check_document( $old, $old, 'content' );
				$a3 = YSShortcodeGuard::recheck_stored( [ 'c' => $new ], [ 'c' => $old ], [ 'c' => $old . '<p>ysmcp03 送</p>' ], 'f' );
			} finally {
				remove_filter( 'ys_mcp_shortcode_check_seconds', $tiny );
			}
			if ( ! is_wp_error( $a ) || false === strpos( $a->get_error_message(), '時間上限' ) || is_wp_error( $a2 ) || ! is_wp_error( $a3 ) ) {
				$out[] = [ 'time', is_wp_error( $a ) ? mb_substr( $a->get_error_message(), 0, 160 ) : 'accepted', is_wp_error( $a2 ) ? 'same rejected' : 'same ok', null === $a3 ? 'recheck null' : 'recheck error' ];
			}
			$small = static fn() => 16;
			add_filter( 'ys_mcp_shortcode_probe_bytes', $small );
			try {
				$b  = YSShortcodeGuard::check_document( $new, $old, 'content' );
				$b2 = YSShortcodeGuard::check_document( $old, $old, 'content' );
			} finally {
				remove_filter( 'ys_mcp_shortcode_probe_bytes', $small );
			}
			if ( ! is_wp_error( $b ) || false === strpos( $b->get_error_message(), '大小上限' ) || is_wp_error( $b2 ) ) {
				$out[] = [ 'bytes', is_wp_error( $b ) ? mb_substr( $b->get_error_message(), 0, 160 ) : 'accepted', is_wp_error( $b2 ) ? 'same rejected' : 'same ok' ];
			}
			return [] === $out ? true : $e_json( $out );
		}
	);
	$e_try(
		'[27] D3 審查員的最壞構造（約 400 KB，逼保守檢查跑很多趟與組合）：寫入前檢查在時間上限內結束（5 秒加 3 秒餘裕；5cbd654 約 20 秒）',
		static function () use ( $e_json ) {
			$nest = str_repeat( '<', 60 ) . 'a' . str_repeat( '>', 60 );
			$unit = $nest . ' <i title="x>y">t</i> <script>s</script> %5bq%41 a\\b &#91;c [caption]w[/caption] ';
			$text = str_repeat( $unit, 2000 );
			$t0   = microtime( true );
			$r    = YSShortcodeGuard::check_document( $text, '', 'content' );
			$dt   = microtime( true ) - $t0;
			echo '      （最壞構造 ' . strlen( $text ) . ' 位元組：' . sprintf( '%.2f', $dt ) . ' 秒，' . ( is_wp_error( $r ) ? '拒收' : '照收' ) . "）\n";
			return $dt < 8.0 ? true : $e_json( [ 'seconds' => round( $dt, 2 ), is_wp_error( $r ) ? mb_substr( $r->get_error_message(), 0, 160 ) : 'accepted' ] );
		}
	);
	$e_try(
		'[27] D3 誤擋對照照收：600 組一般內容（段落、gallery、caption、照提示寫的 &#x5B;、embed、audio）新寫與再改、加反斜線路徑與十進位實體、大量自閉合 gallery／audio／video、很多沒有結尾的 caption、含舊的會讀資料短代碼的重內容加一段、用完固定點額度的舊內容加一段',
		static function () use ( $w_fill, $e_json ) {
			$para = '<p>這是一段介紹文字，含 <a href="https://example.com/a%20b?x=1&amp;y=2">連結</a>、<strong>粗體</strong> 與&nbsp;空白。</p>' . "\n";
			$a    = '';
			for ( $i = 0; $i < 600; $i++ ) {
				$a .= $para . '[gallery ids="1,2,3" columns="3"]' . "\n";
				$a .= '[caption id="attachment_' . $i . '" align="aligncenter" width="300"]<img src="https://example.com/i' . $i . '.jpg" alt="" width="300" height="200" /> 圖說 ' . $i . '[/caption]' . "\n";
				$a .= '<p>照字面寫：&#x5B;jet_engine component="option"] 與 &#x5B;acf field="x"]</p>' . "\n";
				$a .= '[embed]https://www.youtube.com/watch?v=abc' . $i . '[/embed][audio src="https://example.com/a.mp3" /]' . "\n";
			}
			$base = '<p>價格：[jet_engine component="meta_field" field="ysmcp03_140e_price"]</p>' . "\n"
				. '<p>說明 C:\\path\\file、50%20off、&#91;註&#93;、照字面 &#x5B;acf field="x"]</p>' . "\n"
				. '[caption id="attachment_1" align="alignnone" width="300"]<img src="https://example.com/a.jpg" width="300" height="200" alt="" /> 圖說[/caption]' . "\n"
				. '[gallery ids="1,2,3"]<!-- 註解 --><script>var a = "[x]";</script>' . "\n";
			$old   = str_repeat( $base, 30 );
			$cases = [
				'A new'      => [ $a, '' ],
				'A edit'     => [ $a . '<p>ysmcp03 加</p>', $a ],
				'A2 slashes' => [ $a . str_repeat( '<p>路徑 C:\\dir\\file 與 &#91;註&#93;</p>', 100 ), '' ],
				'B self'     => [ str_repeat( '[gallery ids="1" /][audio src="a.mp3" /][video src="b.mp4" /]<br />', 20000 ), '' ],
				'C open'     => [ '[caption align="x" ' . str_repeat( '[caption id="a"] 文字 ', 30000 ), '' ],
				'legacy'     => [ $old . '<p>新增一段 <em>強調</em>，&#x5B;jet_engine …] 是照字面。</p>', $old ],
				'fill'       => [ $w_fill . '<p>ysmcp03 加一段</p>', $w_fill ],
			];
			$bad = [];
			foreach ( $cases as $label => [ $new, $was ] ) {
				$t0 = microtime( true );
				$r  = YSShortcodeGuard::check_document( $new, $was, 'content' );
				$dt = microtime( true ) - $t0;
				echo '      （' . $label . ' ' . strlen( $new ) . ' 位元組：' . sprintf( '%.2f', $dt ) . ' 秒）' . "\n";
				if ( is_wp_error( $r ) ) {
					$bad[] = [ $label, mb_substr( $r->get_error_message(), 0, 200 ) ];
				}
			}
			return [] === $bad ? true : $e_json( $bad );
		}
	);
	$e_try(
		'[27] D3 Elementor 文字編輯器：B-3 結構、第三方包裝接出的被拒短代碼 → ys_mcp_data_shortcode、頁面沒動（元素指紋加上實際執行偵測；5cbd654 寫進去）',
		static function () use ( $e_has_el, $e15ins, $e15w, $x_b3, $x_rev, $x_revs, $v_tail, $e_json ) {
			if ( ! $e_has_el ) {
				return [ 'skip' => '沒有 Elementor' ];
			}
			$x_revs();
			try {
				[ $a, $same_a ] = $e15ins( $e15w( 'text-editor', [ 'editor' => $x_b3 ] ) );
				[ $b, $same_b ] = $e15ins( $e15w( 'text-editor', [ 'editor' => $x_rev( '[jet_engine' . $v_tail . ']' ) ] ) );
			} finally {
				remove_shortcode( 'ysmcp03_140e_rev' );
			}
			return $a['error'] && YSShortcodeGuard::CODE === $a['code'] && $same_a && $b['error'] && YSShortcodeGuard::CODE === $b['code'] && $same_b
				? true : $e_json( [ 'b3' => [ $a['code'], $same_a ], 'rev' => [ $b['code'], $same_b, mb_substr( $b['text'], 0, 200 ) ] ] );
		}
	);
	$e_try(
		'[27] D3 媒體存檔走 wp_insert_attachment_data：arm 後寫入、檢查完之前請求結束 → shutdown 照快照換回（5cbd654 只掛 wp_insert_post_data，沒記到寫入、不換回）',
		static function () use ( &$e_posts, $wpdb, $e_json ) {
			$att = wp_insert_attachment(
				[
					'post_title'     => 'ysmcp03-140e 27 媒體',
					'post_content'   => 'ysmcp03 原說明',
					'post_mime_type' => 'image/png',
					'post_status'    => 'inherit',
				],
				false,
				0,
				true
			);
			if ( is_wp_error( $att ) || (int) $att <= 0 ) {
				return '建不出測試附件';
			}
			$e_posts[] = (int) $att;
			\YangSheep\MCP\Tools\Core\YSPostRollback::arm( (int) $att, \YangSheep\MCP\Tools\Core\YSPostRollback::snapshot( (int) $att ), '測試' );
			wp_update_post( [ 'ID' => (int) $att, 'post_content' => 'ysmcp03 這個請求寫的' ] );
			\YangSheep\MCP\Tools\Core\YSPostRollback::on_shutdown();
			$now = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", (int) $att ) ); // phpcs:ignore WordPress.DB
			return 'ysmcp03 原說明' === $now ? true : $e_json( [ 'content' => $now ] );
		}
	);
	$e_try(
		'[27] D3 換回 meta 時值是 NULL 的列照 NULL 寫回（5cbd654 變成空字串）',
		static function () use ( $e_new_post, $wpdb, $e_json ) {
			$pid = $e_new_post( [ 'post_title' => 'ysmcp03-140e 27 NULL', 'post_content' => '<p>ysmcp03</p>' ] );
			$key = 'ysmcp03_140e_null';
			$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $pid, 'meta_key' => $key, 'meta_value' => null ] ); // phpcs:ignore WordPress.DB
			$roll   = \YangSheep\MCP\Tools\Core\YSPostRollback::class;
			$before = $roll::meta_rows( $pid, [ $key ] );
			$wpdb->update( $wpdb->postmeta, [ 'meta_value' => 'ysmcp03 寫的' ], [ 'post_id' => $pid, 'meta_key' => $key ] ); // phpcs:ignore WordPress.DB
			$written = $roll::meta_rows( $pid, [ $key ] );
			$msg     = $roll::meta_restore_if( $pid, $before, $written );
			$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value IS NULL AS n, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $pid, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB
			return 1 === count( (array) $rows ) && '1' === (string) $rows[0]['n'] ? true : $e_json( [ 'rows' => $rows, 'before' => $before, mb_substr( $msg, 0, 160 ) ] );
		}
	);
	$e_try(
		'[27] D3 條件換回用 BINARY 比對：存完之後別人只改了大小寫 → 文章列（YSPostRollback::undo）與 Elementor 元素資料（restore_if）都不蓋（5cbd654 定序不分大小寫，蓋掉別人的）',
		static function () use ( $e_new_post, $wpdb, $e_json ) {
			$out  = [];
			$roll = \YangSheep\MCP\Tools\Core\YSPostRollback::class;
			$pid  = $e_new_post( [ 'post_title' => 'ysmcp03-140e 27 大小寫', 'post_content' => 'ysmcp03 原' ] );
			$snap = $roll::snapshot( $pid );
			wp_update_post( [ 'ID' => $pid, 'post_content' => 'ysmcp03 存的 Abc' ] );
			$wpdb->update( $wpdb->posts, [ 'post_content' => 'ysmcp03 存的 abc' ], [ 'ID' => $pid ] ); // phpcs:ignore WordPress.DB
			clean_post_cache( $pid );
			$msg = $roll::undo( $pid, $snap, [ 'post_content' => 'ysmcp03 存的 Abc', 'post_title' => 'ysmcp03-140e 27 大小寫', 'post_excerpt' => '' ] );
			$now = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $pid ) ); // phpcs:ignore WordPress.DB
			if ( 'ysmcp03 存的 abc' !== $now ) {
				$out[] = [ 'post', $now, mb_substr( $msg, 0, 160 ) ];
			}
			if ( class_exists( '\YangSheep\MCP\Tools\Elementor\YSElementorDocument' ) ) {
				$el = $e_new_post( [ 'post_title' => 'ysmcp03-140e 27 大小寫 el', 'post_content' => '' ] );
				$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $el, 'meta_key' => '_elementor_data', 'meta_value' => 'ysmcp03 存的 abc' ] ); // phpcs:ignore WordPress.DB
				wp_cache_delete( $el, 'post_meta' );
				$restore = new \ReflectionMethod( \YangSheep\MCP\Tools\Elementor\YSElementorDocument::class, 'restore_if' );
				$m2      = (string) $restore->invoke( null, $el, 'ysmcp03 原 data', 'ysmcp03 存的 Abc' );
				$meta    = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_elementor_data'", $el ) ); // phpcs:ignore WordPress.DB
				if ( 'ysmcp03 存的 abc' !== $meta ) {
					$out[] = [ 'elementor', $meta, mb_substr( $m2, 0, 160 ) ];
				}
			}
			return [] === $out ? true : $e_json( $out );
		}
	);

} catch ( \Throwable $e ) {
	$e_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	YSRequestContext::clear();
	wp_set_current_user( $e_admin );
	remove_filter( 'pre_http_request', $e_block_http, PHP_INT_MAX );
	if ( $e_agent > 0 ) {
		$e_ag = YSAgentRepository::find( $e_agent );
		if ( is_array( $e_ag ) && 'ysmcp03-140e-agent' === $e_ag['name'] ) {
			YSAgentRepository::revoke( $e_agent );
			YSAgentRepository::delete( $e_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $e_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $e_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	foreach ( array_reverse( $e_posts ) as $e_pid ) {
		$e_p = get_post( $e_pid );
		if ( $e_p instanceof \WP_Post && false !== strpos( $e_p->post_title, 'ysmcp03-140e' ) ) {
			if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
				try {
					\Elementor\Core\Files\CSS\Post::create( $e_pid )->delete();
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
			if ( 'attachment' === $e_p->post_type ) {
				wp_delete_attachment( $e_pid, true );
			} else {
				wp_delete_post( $e_pid, true );
			}
		}
	}
	if ( [] !== $e_users ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $e_users as $e_uid ) {
			$e_u = get_userdata( $e_uid );
			if ( $e_u && 0 === strpos( (string) $e_u->user_login, 'ysmcp03-140e' ) ) {
				wp_delete_user( $e_uid );
			}
		}
	}
	if ( $e_has_acf && function_exists( 'acf_remove_local_field_group' ) ) {
		acf_remove_local_field_group( 'group_ysmcp03_140e' );
		acf_remove_local_field_group( 'group_ysmcp03_140e_user' );
		acf_remove_local_field_group( 'group_ysmcp03_140e_more' );
	}
	if ( $e_has_jet && is_array( $e_jet_keep ) ) {
		jet_engine()->meta_boxes->meta_fields = $e_jet_keep[0];
		$e_ctx_prop->setValue( jet_engine()->meta_boxes, $e_jet_keep[1] );
	}
	if ( null !== $e_op_mgr && is_array( $e_op_keep ) ) {
		$e_op_mgr->registered_pages = $e_op_keep[0];
		$e_op_mgr->options_list     = $e_op_keep[1];
	}
	if ( null !== $e_sub_tag && $e_has_el ) {
		\Elementor\Plugin::$instance->dynamic_tags->unregister( 'ysmcp03-140e-sub' );
	}
	if ( null !== $e_acf_sub && $e_has_el ) {
		\Elementor\Plugin::$instance->dynamic_tags->unregister( 'ysmcp03-140e-acfsub' );
	}
	if ( $e_has_acf && function_exists( 'acf_remove_local_field_group' ) ) {
		acf_remove_local_field_group( 'group_ysmcp03_140e_role' );
	}
	if ( null !== $e_perf_prop && is_array( $e_perf_keep ) ) {
		$e_perf_prop->setValue( null, $e_perf_keep[0] );
	}
	remove_shortcode( 'ysmcp03_140e_sc' );
	unregister_taxonomy( 'ysmcp03_140e_tax' );
	unregister_post_type( 'ysmcp03_140e_hidden' );
	remove_filter( 'ys_mcp_elementor_allow_literal', '__return_true' );
	$e_opt_after   = (array) $wpdb->get_col( $e_opt_sql ); // phpcs:ignore WordPress.DB
	$e_left_posts  = (int) $wpdb->get_var( $e_left_sql ); // phpcs:ignore WordPress.DB
	$e_left_meta   = (int) $wpdb->get_var( $e_meta_sql ); // phpcs:ignore WordPress.DB
	$e_left_users  = (int) $wpdb->get_var( $e_user_sql ); // phpcs:ignore WordPress.DB
	$e_posts_end   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB
	$e_users_end   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ); // phpcs:ignore WordPress.DB
	$e_left_agent  = 0;
	foreach ( YSAgentRepository::all() as $e_row ) {
		if ( 0 === strpos( (string) $e_row['name'], 'ysmcp03-140e' ) ) {
			++$e_left_agent;
		}
	}
	$e_left_audit = $e_agent > 0
		? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $e_agent ) ) + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $e_agent ) ) // phpcs:ignore WordPress.DB
		: 0;
	$e_check(
		'清理：代理（含核准單與稽核）、頁面、listing 範本、附件、投稿者帳號、測試 meta 都刪乾淨；文章總數、使用者總數、wp_options 名稱跟測前一樣',
		0 === $e_left_agent && 0 === $e_left_audit && 0 === $e_left_posts && 0 === $e_left_meta && 0 === $e_left_users
			&& $e_posts_end === $e_posts_all && $e_users_end === $e_users_all && $e_opt_names === $e_opt_after,
		$e_json(
			[
				'agent'   => $e_left_agent,
				'audit'   => $e_left_audit,
				'posts'   => [ $e_left_posts, $e_posts_all, $e_posts_end ],
				'meta'    => $e_left_meta,
				'users'   => [ $e_left_users, $e_users_all, $e_users_end ],
				'options' => [ array_values( array_diff( $e_opt_after, $e_opt_names ) ), array_values( array_diff( $e_opt_names, $e_opt_after ) ) ],
			]
		)
	);
}

echo "\n合計：{$e_pass} 通過，{$e_fail} 失敗，{$e_skip} 略過\n";
exit( $e_fail > 0 ? 1 : 0 );
