<?php
/**
 * YS MCP 1.4.0 自我測試（P）：文章批次匯入 posts-import-preview／posts-import。
 *
 * 用法（DEV，管理員身分；有裝 Rank Math 時多跑 Rank Math 的測項，沒有就 SKIP）：
 * wp eval-file <外掛目錄>/tests/selftest-140p.php --user=<管理員>
 *
 * 涵蓋（編號＝測項分組）：
 * 1 註冊：兩支工具有註冊（風險、capability、驗證、預覽、核准條件回呼）、schema 擋 21 列與多的參數、指引 posts-import 列入且讀得到。
 * 2 驗證拒絕（每條一項；任何一列錯整批不寫）：缺比對值、id 找不到、新建沒標題、future 沒日期、日期格式、不安全 HTML、
 *   不開放／不公開／媒體類型、分類法（不存在、沒掛、標籤用路徑、找不到又不新建、空的路徑段）、主圖（兩個都給、都沒給、內網、
 *   scheme、埠、不是圖片、類型不支援）、作者（找不到、沒權限）、Rank Math（太長、外站 canonical、robots 矛盾、主要分類不在列裡、
 *   非階層式）、同批重複、import_key 被別篇用掉、expected_hash 不對、垃圾桶、欄位層不認得的欄位。
 * 3 新建：文章（分類路徑新建、標籤、主圖下載＋alt、內文圖片下載並換網址＋拿掉 srcset、重複網址只下載一次、404／內網／DNS rebinding 保留原網址、
 *   本站圖片不動、作者、日期、Rank Math 各欄、欄位層、匯入鍵、附件掛到文章）、自訂類型＋自訂分類法路徑、頁面（同批同一主圖只下載一次）、
 *   同批沿用剛建的標籤、分類計數延後到結束。
 * 4 重送與更新：同樣的列再送全部略過、不重複下載；on_existing=update 只改給的欄位（標籤清空、移除主圖、Rank Math 空字串不改）、存修訂版；
 *   match_by slug、id；跨批次用來源網址沿用圖片；expected_hash 對的通過、舊的擋。
 * 5 預覽工具：動作、要不要核准、逐列錯誤、hash；不寫入、不下載。
 * 6 核准條件與核准單預覽：草稿自動、發佈／私密／改到已上線的要核准、略過不算；預覽格式、在唯讀保護下沒有寫入。
 * 7 時間預算：下載變慢時停在中途（那一列還原、標未處理、next_index）、下載逾時壓在剩下的時間內；剩下的列重送完成。
 * 8 失敗還原：新建列失敗（刪文章、刪這一列下載的圖、刪新建的分類）、更新列失敗（標題、分類、主圖、Rank Math 放回原值）、
 *   其他列照常（partial）、全部失敗回錯誤。
 * 9 權限：作者（建草稿可、新建分類不可、設別人當作者不可、改別人的文章不可、真的執行時作者是自己）、編輯（可以）、訂閱者（不可）、
 *   拿掉 upload_files、Rank Math 進階權限時對應的列被擋。
 * 10 端到端（YSToolCaller）：草稿直接執行；發佈開核准單、沒有寫入、核准後同參數重送才執行；驗證失敗不開單；改已上線的文章要核准；
 *   預覽工具可呼叫；綁作者帳號的代理新建分類被拒。
 * 11 匯入鎖：另一條資料庫連線拿著鎖時回 ys_mcp_import_busy。
 * 12 單元：內文圖片找法、網址替換（&amp;、&#038;、區塊屬性 JSON 的跳脫寫法、srcset；只換整個值，文字與較長的網址不動）、網址靜態檢查。
 * 13 審查修正：時間預算夾到 PHP 執行時間上限減 15 秒；要發佈的列先存草稿（匯入鍵建立當下就寫入）、全部寫完才發佈；
 *   Rank Math 只給 primary_terms；import_key 與來源網址大小寫有分；import_key 範圍＝同類型、不含垃圾桶；
 *   拿鎖後重新規劃不一致就整批中止（重複建立、繞過核准）；核准單列出自訂欄位與 Rank Math 的舊值 → 新值。
 * 14 發版前審查：fields 清空有值的欄位、清單項目變少 → 破壞性（risk_when，沿用 fields-update 的判斷；改值、變多、新建、略過、
 *   Rank Math noindex 不升級；預覽 clears_fields、核准單標 danger；授權自動的草稿也開只限管理員的核准單）；
 *   核准單綁比對結果（核准「slug x 新建並發佈」後先建 slug x 草稿再重送 → 擋；核准後要更新的那篇被改 → 擋；沒變 → 照做；
 *   核准單沒記比對結果 → 擋）；中斷留下的半成品（建立當下帶標記、寫完才拿掉；帶標記的草稿當成不存在、執行時丟垃圾桶再重建，
 *   帶標記但已發佈的只拿掉標記；解除安裝會清；跑完站上沒有殘留標記）。
 * （9 另含：比對到不能編輯的文章一律回「找不到或沒有權限」、不透露 ID 與標題；沒有 list_users 時作者只收 ID。）
 *
 * 對外 HTTP 一律擋（pre_http_request）：只有測試用的公開位址（IP 字面值，不查 DNS）回假圖片，並模擬 cURL 的位址回報；不會真的連外網。
 * 執行期註冊的測試類型、分類法、meta 只在這個程序裡。自建資料一律 ysmcp03- 前綴，結束時讀回後刪除並確認沒有殘留。
 * 設定表 access_policy（[10] 讓作者帳號的代理通過政策）先存原始列，結束時照原樣放回並讀回。
 * 測試分類法的子項快取 option（ysmcp03_140p_tax_children）結束時刪掉；殘留檢查也掃 ysmcp03 開頭的 options。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Approvals\YSApprovalPreview;
use YangSheep\MCP\Approvals\YSApprovalRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSSettings;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Import\YSImportJobs;
use YangSheep\MCP\Import\YSImportUninstall;
use YangSheep\MCP\Policy\YSAccessPolicy;
use YangSheep\MCP\Security\YSReadOnlyGuard;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\Core\YSCorePack;
use YangSheep\MCP\Tools\Core\YSPostImportApproval;
use YangSheep\MCP\Tools\Core\YSPostImportMedia;
use YangSheep\MCP\Tools\Core\YSPostImportPartial;
use YangSheep\MCP\Tools\Core\YSPostImportPlan;
use YangSheep\MCP\Tools\Core\YSPostImportTools;
use YangSheep\MCP\Tools\Core\YSPostTools;
use YangSheep\MCP\Tools\YSAbilityPolicy;

$t_pass = 0;
$t_fail = 0;
$t_skip = 0;
$t_ok   = static function ( string $label, bool $ok, string $why = '' ) use ( &$t_pass, &$t_fail ): void {
	$ok ? ++$t_pass : ++$t_fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $why ? '' : ' — ' . $why ) . PHP_EOL;
};
$t_skipf = static function ( string $label, string $why ) use ( &$t_skip ): void {
	++$t_skip;
	echo 'SKIP ' . $label . ' — ' . $why . PHP_EOL;
};
$t_msg  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : mb_substr( (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 1500 );
$t_code = static fn( $r ): string => is_wp_error( $r ) ? (string) $r->get_error_code() : ( is_array( $r ) ? 'array' : ( true === $r ? 'true' : 'other' ) );
$t_has  = static fn( string $n ): bool => function_exists( 'wp_has_ability' ) && wp_has_ability( $n );

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
foreach ( [ YSPostImportTools::class, YSPostImportPlan::class, YSPostImportMedia::class ] as $t_class ) {
	if ( ! class_exists( $t_class ) ) {
		echo "FAIL 類別不存在：{$t_class}\n";
		exit( 1 );
	}
}

global $wpdb;
$t_admin   = get_current_user_id();
$t_tag     = 'ysmcp03-140p-' . strtolower( wp_generate_password( 6, false, false ) );
$t_rm      = defined( 'RANK_MATH_VERSION' );
$t_curl    = function_exists( 'curl_init' );
$t_host    = '93.184.215.14';
$t_u       = static fn( string $name ): string => 'https://' . $t_host . '/' . $t_tag . '-' . $name . '.png';
$t_key     = static fn( string $k ): string => $t_tag . '-' . $k;
$t_png     = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
$t_cpt     = 'ysmcp03_140p_cpt';
$t_hid     = 'ysmcp03_140p_hid';
$t_tax     = 'ysmcp03_140p_tax';
$t_meta    = 'ysmcp03_140p_note';
$t_list    = 'ysmcp03_140p_tags';
$t_users   = [];
$t_agents  = [];
$t_filters = [];
$t_add     = static function ( string $hook, callable $fn, int $prio = 10, int $args = 1 ) use ( &$t_filters ): void {
	add_filter( $hook, $fn, $prio, $args );
	$t_filters[] = [ $hook, $fn, $prio ];
};
$t_remove  = static function ( string $hook, callable $fn, int $prio = 10 ) use ( &$t_filters ): void {
	remove_filter( $hook, $fn, $prio );
	foreach ( $t_filters as $i => $f ) {
		if ( $f[0] === $hook && $f[1] === $fn ) {
			unset( $t_filters[ $i ] );
		}
	}
};
$t_deny    = static function ( array $caps ): callable {
	return static function ( $allcaps ) use ( $caps ) {
		foreach ( $caps as $c ) {
			$allcaps[ $c ] = false;
		}
		return $allcaps;
	};
};

// 假網路：只有測試位址回假圖片（模擬 cURL：觸發 http_api_curl、回報實際連線位址）；其他一律擋。
// 路徑含 -404 回 404、含 -rebind 回報連到 127.0.0.1、含 -txt 回文字檔。
$t_net  = [
	'log'      => [],
	'timeouts' => [],
	'blocked'  => [],
	'sleep'    => 0.0,
];
$t_http = static function ( $pre, $args, $url ) use ( &$t_net, $t_host, $t_png ) {
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	if ( $host !== $t_host ) {
		$t_net['blocked'][] = (string) $url;
		return new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外連線：' . $host );
	}
	$t_net['log'][]      = (string) $url;
	$t_net['timeouts'][] = (float) ( $args['timeout'] ?? 0 );
	if ( $t_net['sleep'] > 0 ) {
		usleep( (int) ( $t_net['sleep'] * 1000000 ) );
	}
	$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
	$code = false !== strpos( $path, '-404' ) ? 404 : 200;
	$ip   = false !== strpos( $path, '-rebind' ) ? '127.0.0.1' : $t_host;
	$body = false !== strpos( $path, '-txt' ) ? 'hello' : $t_png;
	if ( function_exists( 'curl_init' ) ) {
		$handle = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init
		do_action_ref_array( 'http_api_curl', [ &$handle, $args, $url ] );
		$headers = '';
		$info    = [ 'primary_ip' => $ip ];
		do_action_ref_array( 'requests-curl.after_request', [ &$headers, &$info ] );
	}
	if ( ! empty( $args['filename'] ) ) {
		file_put_contents( (string) $args['filename'], $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}
	return [
		'headers'  => [],
		'body'     => '',
		'response' => [
			'code'    => $code,
			'message' => 200 === $code ? 'OK' : 'Not Found',
		],
		'cookies'  => [],
		'filename' => $args['filename'] ?? null,
	];
};
$t_add( 'pre_http_request', $t_http, PHP_INT_MAX, 3 );
$t_hits = static function ( string $url ) use ( &$t_net ): int {
	return count( array_filter( $t_net['log'], static fn( $u ) => $u === $url ) );
};

// 執行期的測試類型、分類法、meta（只在這個程序）。
register_taxonomy(
	$t_tax,
	[ $t_cpt ],
	[
		'label'        => 'ysmcp03 tax',
		'public'       => true,
		'show_ui'      => true,
		'hierarchical' => true,
		'show_in_rest' => true,
	]
);
register_post_type(
	$t_cpt,
	[
		'label'        => 'ysmcp03 cpt',
		'public'       => true,
		'show_ui'      => true,
		'show_in_rest' => true,
		'supports'     => [ 'title', 'editor', 'excerpt' ],
		'taxonomies'   => [ $t_tax ],
	]
);
register_post_type(
	$t_hid,
	[
		'label'              => 'ysmcp03 hidden',
		'public'             => false,
		'publicly_queryable' => false,
		'show_ui'            => true,
		'supports'           => [ 'title', 'editor' ],
	]
);
register_post_meta(
	'post',
	$t_meta,
	[
		'show_in_rest'  => true,
		'single'        => true,
		'type'          => 'string',
		'auth_callback' => static fn() => current_user_can( 'edit_posts' ),
	]
);
// 非單一值的 meta（欄位層當成陣列：項目變少算破壞性）。
register_post_meta(
	'post',
	$t_list,
	[
		'show_in_rest'  => true,
		'single'        => false,
		'type'          => 'string',
		'auth_callback' => static fn() => current_user_can( 'edit_posts' ),
	]
);
YSPostTools::reset_type_cache();

// 測試帳號。
$t_mkuser = static function ( string $role ) use ( $t_tag, &$t_users ): int {
	$id = wp_insert_user(
		[
			'user_login' => $t_tag . '-' . $role,
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => $t_tag . '-' . $role . '@example.invalid',
			'role'       => $role,
		]
	);
	if ( is_wp_error( $id ) ) {
		throw new \RuntimeException( '建立測試帳號失敗：' . $id->get_error_message() );
	}
	$t_users[] = (int) $id;
	return (int) $id;
};

$t_imp   = static fn( array $in ) => YSPostImportTools::import( $in );
$t_val   = static function ( array $in ) {
	YSPostImportPlan::flush();
	return YSPostImportTools::validate( $in );
};
// 用匯入鍵找測試文章（任何類型、不含垃圾桶；逐字比對）。
$t_post  = static function ( string $k ) use ( $wpdb ): ?\WP_Post {
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_status NOT IN ('trash','auto-draft') AND p.post_type NOT IN ('revision','attachment') ORDER BY p.ID ASC", YSPostImportPlan::KEY_META, $k ) ); // phpcs:ignore WordPress.DB
	foreach ( $rows as $row ) {
		if ( $k === (string) $row->meta_value ) {
			$found = get_post( (int) $row->ID );
			return $found instanceof \WP_Post ? $found : null;
		}
	}
	return null;
};
$t_count = static function () use ( $wpdb, $t_tag ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s AND post_type NOT IN ('revision','attachment')", $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
};
$t_term  = static function ( string $tax, string $name, int $parent = -1 ): int {
	$args = [
		'taxonomy'   => $tax,
		'name'       => $name,
		'hide_empty' => false,
	];
	if ( $parent >= 0 ) {
		$args['parent'] = $parent;
	}
	$terms = get_terms( $args );
	return is_array( $terms ) && isset( $terms[0] ) ? (int) $terms[0]->term_id : 0;
};
$t_res   = static fn( $r, int $i ): array => is_array( $r ) && isset( $r['results'][ $i ] ) ? (array) $r['results'][ $i ] : [];
$t_bad   = static function ( array $rows, array $opts = [] ) use ( $t_val ): string {
	$r = $t_val( array_merge( [ 'rows' => $rows ], $opts ) );
	return is_wp_error( $r ) ? $r->get_error_message() : '';
};

// 存取政策：[10] 要讓作者帳號的代理通過政策（才測得到工具自己的權限檢查），先存原始列，結束時照原樣放回。
$t_settings   = YSTableMaker::table( 'settings' );
$t_policy_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t_settings} WHERE setting_key = %s", 'access_policy' ), ARRAY_A ); // phpcs:ignore WordPress.DB

try {
	$t_editor     = $t_mkuser( 'editor' );
	$t_author     = $t_mkuser( 'author' );
	$t_subscriber = $t_mkuser( 'subscriber' );

	/* ───── 1 註冊 ───── */
	$a_prev = $t_has( 'ys-mcp/posts-import-preview' ) ? wp_get_ability( 'ys-mcp/posts-import-preview' ) : null;
	$a_imp  = $t_has( 'ys-mcp/posts-import' ) ? wp_get_ability( 'ys-mcp/posts-import' ) : null;
	$t_ok(
		'[1] posts-import-preview（read、edit_posts）與 posts-import（write、edit_posts）已註冊',
		$a_prev && $a_imp && 'read' === $a_prev->get_meta_item( 'ys_risk' ) && 'write' === $a_imp->get_meta_item( 'ys_risk' )
			&& 'edit_posts' === $a_prev->get_meta_item( 'ys_capability' ) && 'edit_posts' === $a_imp->get_meta_item( 'ys_capability' ),
		$a_imp ? (string) $a_imp->get_meta_item( 'ys_risk' ) : '沒註冊'
	);
	$t_ok(
		'[1] posts-import 帶 ys_validate、ys_preview、ys_approval_when；不是一律核准',
		$a_imp && is_callable( $a_imp->get_meta_item( 'ys_validate' ) ) && is_callable( $a_imp->get_meta_item( 'ys_preview' ) ) && is_callable( $a_imp->get_meta_item( 'ys_approval_when' ) ) && ! $a_imp->get_meta_item( 'ys_always_approval' )
	);
	if ( $a_imp ) {
		$schema = $a_imp->get_input_schema();
		$one    = [ 'import_key' => 'a', 'title' => 'b' ];
		$v1     = rest_validate_value_from_schema( [ 'rows' => [ $one ], 'match_by' => 'slug', 'on_existing' => 'update', 'time_budget_seconds' => 10 ], $schema );
		$v2     = rest_validate_value_from_schema( [ 'rows' => array_fill( 0, 21, $one ) ], $schema );
		$v3     = rest_validate_value_from_schema( [ 'rows' => [ $one + [ 'nope' => 1 ] ] ], $schema );
		$v4     = rest_validate_value_from_schema( [ 'rows' => [ $one ], 'match_by' => 'title' ], $schema );
		$v5     = rest_validate_value_from_schema( [ 'rows' => [ $one + [ 'featured_image' => [ 'url' => 'https://a.example/x.png', 'extra' => 1 ] ] ] ], $schema );
		$v6     = rest_validate_value_from_schema( [ 'rows' => [ $one ], 'time_budget_seconds' => 41 ], $schema );
		$t_ok( '[1] schema：正常收；21 列、多的欄位、不認得的 match_by、主圖多的鍵、預算超過 40 都擋', true === $v1 && is_wp_error( $v2 ) && is_wp_error( $v3 ) && is_wp_error( $v4 ) && is_wp_error( $v5 ) && is_wp_error( $v6 ) );
		$vp = rest_validate_value_from_schema( [ 'rows' => [ $one ], 'time_budget_seconds' => 10 ], $a_prev->get_input_schema() );
		$t_ok( '[1] 預覽工具的 schema 沒有 time_budget_seconds', is_wp_error( $vp ) );
	}
	$pack = new YSCorePack();
	$t_ok( '[1] core 指引列出 posts-import、有標題、檔案存在', in_array( 'posts-import', $pack->guides(), true ) && isset( $pack->guide_meta()['posts-import'] ) && is_readable( YS_MCP_PLUGIN_DIR . 'guides/posts-import.md' ) );
	$t_guide = (string) file_get_contents( YS_MCP_PLUGIN_DIR . 'guides/posts-import.md' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$t_ok( '[1] 指引有 WP All Import 對照與時間預算說明', false !== strpos( $t_guide, 'WP All Import' ) && false !== strpos( $t_guide, 'next_index' ) && false !== strpos( $t_guide, 'rank_math_focus_keyword' ) );

	/* ───── 2 驗證拒絕 ───── */
	$base = [ 'import_key' => $t_key( 'v' ), 'title' => $t_tag . ' 驗證' ];
	$before_count = $t_count();
	$cases = [
		'缺 import_key'                       => [ [ [ 'title' => 'x' ] ], [], 'import_key' ],
		'match_by=slug 缺 slug'               => [ [ [ 'title' => 'x' ] ], [ 'match_by' => 'slug' ], 'slug' ],
		'match_by=id 找不到'                  => [ [ [ 'id' => 999999999, 'title' => 'x' ] ], [ 'match_by' => 'id' ], '找不到' ],
		'新建沒標題'                          => [ [ [ 'import_key' => $t_key( 'v' ), 'content' => '<p>x</p>' ] ], [], 'title' ],
		'future 沒日期'                       => [ [ $base + [ 'status' => 'future' ] ], [], 'date' ],
		'日期格式錯'                          => [ [ $base + [ 'date' => '2026/01/01' ] ], [], 'YYYY-MM-DD' ],
		'內文有 script'                       => [ [ $base + [ 'content' => '<p>x</p><script>alert(1)</script>' ] ], [], '' ],
		'不存在的類型'                        => [ [ $base + [ 'post_type' => 'ysmcp03_nope' ] ], [], '不存在或不開放' ],
		'不公開的類型'                        => [ [ $base + [ 'post_type' => $t_hid ] ], [], '不存在或不開放' ],
		'媒體類型'                            => [ [ $base + [ 'post_type' => 'attachment' ] ], [], 'attachment' ],
		'分類法不存在'                        => [ [ $base + [ 'taxonomies' => [ 'ysmcp03_nope' => [ 'a' ] ] ] ], [], '不存在' ],
		'分類法沒掛在這個類型'                => [ [ $base + [ 'taxonomies' => [ $t_tax => [ 'a' ] ] ] ], [], '沒有使用分類法' ],
		'標籤用路徑'                          => [ [ $base + [ 'taxonomies' => [ 'post_tag' => [ 'a > b' ] ] ] ], [ 'create_missing_terms' => true ], '不是階層式' ],
		'分類找不到又不新建'                  => [ [ $base + [ 'taxonomies' => [ 'category' => [ $t_tag . '-沒有這個' ] ] ] ], [], 'create_missing_terms' ],
		'路徑有空的一段'                      => [ [ $base + [ 'taxonomies' => [ 'category' => [ 'a >  > b' ] ] ] ], [ 'create_missing_terms' => true ], '空的一段' ],
		'分類 ID 不存在'                      => [ [ $base + [ 'taxonomies' => [ 'category' => [ 999999999 ] ] ] ], [], '不存在' ],
		'主圖 url 與 id 都給'                 => [ [ $base + [ 'featured_image' => [ 'url' => $t_u( 'x' ), 'attachment_id' => 1 ] ] ], [], '其中一個' ],
		'主圖都沒給'                          => [ [ $base + [ 'featured_image' => [ 'alt' => 'x' ] ] ], [], 'url' ],
		'主圖內網 10.0.0.1'                   => [ [ $base + [ 'featured_image' => [ 'url' => 'http://10.0.0.1/a.png' ] ] ], [], '公開網路' ],
		'主圖 localhost'                      => [ [ $base + [ 'featured_image' => [ 'url' => 'http://localhost/a.png' ] ] ], [], '公開網路' ],
		'主圖雲端 metadata'                   => [ [ $base + [ 'featured_image' => [ 'url' => 'http://169.254.169.254/latest' ] ] ], [], '公開網路' ],
		'主圖 ftp'                            => [ [ $base + [ 'featured_image' => [ 'url' => 'ftp://' . $t_host . '/a.png' ] ] ], [], 'http' ],
		'主圖 8080 埠'                        => [ [ $base + [ 'featured_image' => [ 'url' => 'https://' . $t_host . ':8080/a.png' ] ] ], [], '80、443' ],
		'主圖帶帳密'                          => [ [ $base + [ 'featured_image' => [ 'url' => 'https://u:p@' . $t_host . '/a.png' ] ] ], [], '帳號密碼' ],
		'主圖媒體不存在'                      => [ [ $base + [ 'featured_image' => [ 'attachment_id' => 999999999 ] ] ], [], '不是圖片' ],
		'類型不支援主圖'                      => [ [ $base + [ 'post_type' => $t_cpt, 'featured_image' => [ 'attachment_id' => 0 ] ] ], [], '精選圖片' ],
		'作者找不到'                          => [ [ $base + [ 'author' => $t_tag . '-nobody' ] ], [], '找不到作者' ],
		'作者沒有編輯權限（訂閱者）'          => [ [ $base + [ 'author' => $t_subscriber ] ], [], '不能當作者' ],
		'同批重複 import_key'                 => [ [ $base, $base ], [], '相同' ],
		'match_by=slug 同批新建列 import_key 重複' => [ [ [ 'slug' => $t_tag . '-dup-a', 'import_key' => $t_key( 'dupk' ), 'title' => 'x' ], [ 'slug' => $t_tag . '-dup-b', 'import_key' => $t_key( 'dupk' ), 'title' => 'y' ] ], [ 'match_by' => 'slug' ], 'import_key 相同' ],
		'欄位層不認得的欄位'                  => [ [ $base + [ 'fields' => [ 'ysmcp03_no_such_field' => 'x' ] ] ], [], 'ysmcp03_no_such_field' ],
	];
	if ( $t_rm ) {
		$cases += [
			'Rank Math 標題超過 120 字'      => [ [ $base + [ 'rank_math' => [ 'title' => str_repeat( '長', 121 ) ] ] ], [], '120' ],
			'Rank Math canonical 外站'       => [ [ $base + [ 'rank_math' => [ 'canonical_url' => 'https://another.example/x' ] ] ], [], 'canonical' ],
			'Rank Math robots 互相矛盾'      => [ [ $base + [ 'rank_math' => [ 'robots' => [ 'index', 'noindex' ] ] ] ], [], 'robots' ],
			'Rank Math 主要分類不在列裡'     => [ [ $base + [ 'rank_math' => [ 'primary_terms' => [ 'category' => 1 ] ] ] ], [], 'taxonomies' ],
			'Rank Math 主要分類用標籤'       => [ [ $base + [ 'rank_math' => [ 'primary_terms' => [ 'post_tag' => 1 ] ] ] ], [], '階層式' ],
			'Rank Math 社群圖片不是圖片'     => [ [ $base + [ 'rank_math' => [ 'facebook_image_id' => 999999999 ] ] ], [], 'facebook_image_id' ],
		];
	}
	foreach ( $cases as $label => [ $rows, $opts, $needle ] ) {
		$msg = $t_bad( $rows, $opts );
		$t_ok( '[2] 拒絕：' . $label, '' !== $msg && ( '' === $needle || false !== mb_strpos( $msg, $needle ) ) && false !== mb_strpos( $msg, '第 ' ), '' === $msg ? '沒有被擋' : $msg );
	}
	$mixed = $t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'mix-ok' ), 'title' => $t_tag . ' 好的一列' ], [ 'import_key' => $t_key( 'mix-bad' ), 'title' => $t_tag . ' 壞的', 'status' => 'future' ] ] ] );
	$t_ok( '[2] 一列錯整批不執行：好的那列也沒建立、錯誤碼 ys_mcp_import_invalid、details 逐列', 'ys_mcp_import_invalid' === $t_code( $mixed ) && null === $t_post( $t_key( 'mix-ok' ) ) && $before_count === $t_count() && ! empty( $mixed->get_error_data()['details'] ), $t_msg( $mixed ) );
	if ( ! $t_rm ) {
		$t_skipf( '[2] Rank Math 拒絕', '這個站沒有啟用 Rank Math' );
		$rmw = YSPostImportTools::preview_tool( [ 'rows' => [ $base + [ 'rank_math' => [ 'title' => 'x' ] ] ] ] );
		$t_ok( '[2] Rank Math 沒啟用：rank_math 只回警告', true === $rmw['valid'] && false !== strpos( implode( ' ', $rmw['rows'][0]['warnings'] ), 'rank_math_inactive' ) );
	}

	/* ───── 3 新建 ───── */
	$t_parent = $t_tag . '-父';
	$t_child  = $t_tag . '-子';
	$c1       = $t_u( 'c1' );
	$c2       = $t_u( 'c2' );
	$c404     = $t_u( 'c3-404' );
	$crb      = $t_u( 'c4-rebind' );
	$cint     = 'http://127.0.0.1/' . $t_tag . '-int.png';
	$cown     = home_url( '/wp-content/uploads/' . $t_tag . '-own.png' );
	$feat     = $t_u( 'feat' );
	$content1 = '<p>' . $t_tag . ' 內文</p>'
		. '<figure><img src="' . $c1 . '" alt="一" srcset="' . $t_u( 'c1-300w' ) . ' 300w" sizes="(max-width: 300px) 100vw"></figure>'
		. '<p><img src="' . $c2 . '" alt="二"></p>'
		. '<p><img src="' . $c1 . '" alt="一的重複"></p>'
		. '<p><img src="' . $c404 . '" alt="壞"></p>'
		. '<p><img src="' . $cint . '" alt="內網"></p>'
		. '<p><img src="' . $crb . '" alt="rebinding"></p>'
		. '<p><img src="' . $cown . '" alt="本站"></p>';
	$row1 = [
		'import_key'              => $t_key( 'k1' ),
		'title'                   => $t_tag . ' 第一篇',
		'slug'                    => $t_tag . '-slug-one',
		'content'                 => $content1,
		'download_content_images' => true,
		'excerpt'                 => $t_tag . ' 摘要',
		'status'                  => 'draft',
		'date'                    => '2026-01-02 03:04:05',
		'author'                  => get_userdata( $t_editor )->user_login,
		'taxonomies'              => [
			'category' => [ $t_parent . ' > ' . $t_child ],
			'post_tag' => [ $t_tag . '-標一', $t_tag . '-標二' ],
		],
		'featured_image'          => [ 'url' => $feat, 'alt' => $t_tag . ' 封面' ],
		'fields'                  => [ $t_meta => $t_tag . ' 欄位值' ],
	];
	if ( $t_rm ) {
		$row1['rank_math'] = [
			'title'          => $t_tag . ' SEO 標題',
			'description'    => $t_tag . ' SEO 描述',
			'focus_keyword'  => '關鍵字一, 關鍵字二',
			'primary_terms'  => [ 'category' => $t_parent . ' > ' . $t_child ],
			'canonical_url'  => home_url( '/' . $t_tag . '-canonical/' ),
			'facebook_title' => $t_tag . ' FB 標題',
			'robots'         => [],
		];
	}
	$rows3 = [
		$row1,
		[
			'post_type'  => $t_cpt,
			'import_key' => $t_key( 'k2' ),
			'title'      => $t_tag . ' 自訂類型',
			'content'    => '<p>cpt</p>',
			'taxonomies' => [ $t_tax => [ $t_tag . '-甲 > ' . $t_tag . '-乙' ] ],
		],
		[
			'post_type'      => 'page',
			'import_key'     => $t_key( 'k3' ),
			'title'          => $t_tag . ' 頁面',
			'featured_image' => [ 'url' => $feat ],
		],
		[
			'import_key' => $t_key( 'k4' ),
			'title'      => $t_tag . ' 第四篇',
			'taxonomies' => [ 'post_tag' => [ $t_tag . '-標一' ] ],
		],
	];
	$in3 = [ 'rows' => $rows3, 'create_missing_terms' => true ];
	if ( ! $t_curl ) {
		$t_skipf( '[3] 新建（含下載）', '這台 PHP 沒有 cURL，下載一律不放行' );
		throw new \RuntimeException( '沒有 cURL，後面的測項都要下載，停止。' );
	}
	$r3 = $t_imp( $in3 );
	$t_ok( '[3] 四列都建立（status ok、complete）', is_array( $r3 ) && 'ok' === $r3['status'] && true === $r3['complete'] && 4 === $r3['counts']['created'], $t_msg( $r3 ) );
	$p1 = $t_post( $t_key( 'k1' ) );
	$p2 = $t_post( $t_key( 'k2' ) );
	$p3 = $t_post( $t_key( 'k3' ) );
	$p4 = $t_post( $t_key( 'k4' ) );
	$t_ok( '[3] 匯入鍵對得到四篇、類型對', $p1 && $p2 && $p3 && $p4 && 'post' === $p1->post_type && $t_cpt === $p2->post_type && 'page' === $p3->post_type );
	if ( ! $p1 || ! $p2 || ! $p3 || ! $p4 ) {
		throw new \RuntimeException( '新建失敗，後面無法測：' . $t_msg( $r3 ) );
	}
	$t_ok( '[3] 標題、代稱、摘要、草稿、日期', $t_tag . ' 第一篇' === $p1->post_title && $t_tag . '-slug-one' === $p1->post_name && $t_tag . ' 摘要' === $p1->post_excerpt && 'draft' === $p1->post_status && '2026-01-02 03:04:05' === $p1->post_date );
	$t_ok( '[3] 作者是編輯帳號（登入帳號找得到）', $t_editor === (int) $p1->post_author );
	$pid = $t_term( 'category', $t_parent, 0 );
	$cid = $pid > 0 ? $t_term( 'category', $t_child, $pid ) : 0;
	$cats = wp_get_object_terms( $p1->ID, 'category', [ 'fields' => 'ids' ] );
	$t_ok( '[3] 分類路徑：父、子都新建、子在父底下、文章只掛子（沒有預設分類）', $pid > 0 && $cid > 0 && [ $cid ] === array_map( 'intval', (array) $cats ), wp_json_encode( $cats ) );
	$tg1  = $t_term( 'post_tag', $t_tag . '-標一' );
	$tg2  = $t_term( 'post_tag', $t_tag . '-標二' );
	$tags = array_map( 'intval', (array) wp_get_object_terms( $p1->ID, 'post_tag', [ 'fields' => 'ids' ] ) );
	sort( $tags );
	$exp = [ $tg1, $tg2 ];
	sort( $exp );
	$t_ok( '[3] 標籤新建兩個並掛上', $tg1 > 0 && $tg2 > 0 && $exp === $tags );
	$t_ok( '[3] 第四列沿用同一批剛建的標籤（沒有重複建立）', [ $tg1 ] === array_map( 'intval', (array) wp_get_object_terms( $p4->ID, 'post_tag', [ 'fields' => 'ids' ] ) ) && 1 === count( get_terms( [ 'taxonomy' => 'post_tag', 'name' => $t_tag . '-標一', 'hide_empty' => false ] ) ) );
	$ta  = $t_term( $t_tax, $t_tag . '-甲', 0 );
	$tb  = $ta > 0 ? $t_term( $t_tax, $t_tag . '-乙', $ta ) : 0;
	$t_ok( '[3] 自訂類型＋自訂分類法路徑', $tb > 0 && [ $tb ] === array_map( 'intval', (array) wp_get_object_terms( $p2->ID, $t_tax, [ 'fields' => 'ids' ] ) ) );
	$thumb = (int) get_post_thumbnail_id( $p1->ID );
	$t_ok( '[3] 主圖下載成媒體、alt、來源網址記在附件、附件掛到文章', $thumb > 0 && wp_attachment_is_image( $thumb ) && $t_tag . ' 封面' === get_post_meta( $thumb, '_wp_attachment_image_alt', true ) && $feat === get_post_meta( $thumb, YSPostImportMedia::SOURCE_META, true ) && $p1->ID === (int) get_post( $thumb )->post_parent );
	$t_ok( '[3] 同一批第三列同一張主圖：同一個媒體、只下載一次', $thumb === (int) get_post_thumbnail_id( $p3->ID ) && 1 === $t_hits( $feat ) );
	$a1 = YSPostImportMedia::find_by_source( $c1 );
	$a2 = YSPostImportMedia::find_by_source( $c2 );
	$l1 = $a1 > 0 ? (string) wp_get_attachment_url( $a1 ) : '#';
	$l2 = $a2 > 0 ? (string) wp_get_attachment_url( $a2 ) : '#';
	$body = $p1->post_content;
	$t_ok( '[3] 內文兩張外部圖下載、換成本站網址、原網址不留', $a1 > 0 && $a2 > 0 && false !== strpos( $body, $l1 ) && false !== strpos( $body, $l2 ) && false === strpos( $body, $c1 ) && false === strpos( $body, $c2 ), mb_substr( $body, 0, 600 ) );
	$t_ok( '[3] 內文重複的網址只下載一次、兩處都換掉', 1 === $t_hits( $c1 ) && 2 === substr_count( $body, $l1 ) );
	$t_ok( '[3] 換掉的圖拿掉 srcset、sizes', false === strpos( $body, 'srcset' ) && false === strpos( $body, 'sizes=' ) );
	$t_ok( '[3] 404、DNS rebinding、內網的圖保留原網址；內網沒有發出請求', false !== strpos( $body, $c404 ) && false !== strpos( $body, $crb ) && false !== strpos( $body, $cint ) && 0 === $t_hits( $cint ) && [] === array_filter( $t_net['blocked'], static fn( $u ) => false !== strpos( $u, '127.0.0.1' ) ) );
	$t_ok( '[3] 本站的圖不動、不下載', false !== strpos( $body, $cown ) && [] === array_filter( $t_net['blocked'], static fn( $u ) => false !== strpos( $u, $t_tag . '-own' ) ) );
	$w1 = implode( ' ', (array) ( $t_res( $r3, 0 )['warnings'] ?? [] ) );
	$t_ok( '[3] 結果有內文圖片統計與警告（失敗、被擋）', 2 === (int) ( $t_res( $r3, 0 )['content_images']['downloaded'] ?? -1 ) && 3 === (int) ( $t_res( $r3, 0 )['content_images']['failed'] ?? -1 ) && false !== strpos( $w1, 'content_image_failed' ) && false !== strpos( $w1, 'content_image_skipped' ), $w1 );
	$t_ok( '[3] 內文圖片附加到這篇', $a1 > 0 && $p1->ID === (int) get_post( $a1 )->post_parent );
	$t_ok( '[3] 欄位層寫入（已註冊 meta）', $t_tag . ' 欄位值' === get_post_meta( $p1->ID, $t_meta, true ) && in_array( $t_meta, (array) ( $t_res( $r3, 0 )['fields'] ?? [] ), true ) );
	$t_ok( '[3] 結果列有 post_id、link、hash', $p1->ID === (int) ( $t_res( $r3, 0 )['post_id'] ?? 0 ) && '' !== (string) ( $t_res( $r3, 0 )['link'] ?? '' ) && 32 === strlen( (string) ( $t_res( $r3, 0 )['hash'] ?? '' ) ) );
	$t_ok( '[3] 分類計數延後只在批次內：結束後已關掉', false === wp_defer_term_counting() );
	if ( $t_rm ) {
		$t_ok(
			'[3] Rank Math：標題、描述、焦點關鍵字（逗號字串轉清單）、主要分類（路徑→新建的子分類）、canonical、FB 標題',
			$t_tag . ' SEO 標題' === get_post_meta( $p1->ID, 'rank_math_title', true )
				&& $t_tag . ' SEO 描述' === get_post_meta( $p1->ID, 'rank_math_description', true )
				&& '關鍵字一,關鍵字二' === get_post_meta( $p1->ID, 'rank_math_focus_keyword', true )
				&& (string) $cid === (string) get_post_meta( $p1->ID, 'rank_math_primary_category', true )
				&& home_url( '/' . $t_tag . '-canonical/' ) === get_post_meta( $p1->ID, 'rank_math_canonical_url', true )
				&& $t_tag . ' FB 標題' === get_post_meta( $p1->ID, 'rank_math_facebook_title', true ),
			$t_msg( $t_res( $r3, 0 ) )
		);
		$t_ok( '[3] Rank Math：空陣列 robots 不寫', ! metadata_exists( 'post', $p1->ID, 'rank_math_robots' ) );
	} else {
		$t_skipf( '[3] Rank Math 寫入', '這個站沒有啟用 Rank Math' );
	}

	/* ───── 4 重送與更新 ───── */
	$hits_before = count( $t_net['log'] );
	$count_before = $t_count();
	YSPostImportPlan::flush();
	$r4a = $t_imp( $in3 );
	$t_ok( '[4] 同樣的列再送：全部略過、沒有新文章、沒有再下載', is_array( $r4a ) && 4 === $r4a['counts']['skipped'] && $count_before === $t_count() && $hits_before === count( $t_net['log'] ), $t_msg( $r4a ) );
	$rev_before = count( wp_get_post_revisions( $p1->ID ) );
	$up = [
		'import_key'     => $t_key( 'k1' ),
		'title'          => $t_tag . ' 改過的標題',
		'taxonomies'     => [ 'post_tag' => [] ],
		'featured_image' => [ 'attachment_id' => 0 ],
	];
	if ( $t_rm ) {
		$up['rank_math'] = [
			'description' => $t_tag . ' 新描述',
			'title'       => '',
		];
	}
	$r4b = $t_imp( [ 'rows' => [ $up ], 'on_existing' => 'update' ] );
	clean_post_cache( $p1->ID );
	$p1b = get_post( $p1->ID );
	$t_ok( '[4] update：標題改了、內文與摘要不動', is_array( $r4b ) && 1 === $r4b['counts']['updated'] && $t_tag . ' 改過的標題' === $p1b->post_title && $p1->post_content === $p1b->post_content && $p1->post_excerpt === $p1b->post_excerpt, $t_msg( $r4b ) );
	$t_ok( '[4] update：標籤 [] 清空、分類沒給不動、主圖 0 移除', [] === wp_get_object_terms( $p1->ID, 'post_tag', [ 'fields' => 'ids' ] ) && [ $cid ] === array_map( 'intval', (array) wp_get_object_terms( $p1->ID, 'category', [ 'fields' => 'ids' ] ) ) && 0 === (int) get_post_thumbnail_id( $p1->ID ) );
	$t_ok( '[4] update：改標題前存了修訂版', count( wp_get_post_revisions( $p1->ID ) ) > $rev_before );
	if ( $t_rm ) {
		$t_ok( '[4] update：Rank Math 描述改了、空字串標題不動', $t_tag . ' 新描述' === get_post_meta( $p1->ID, 'rank_math_description', true ) && $t_tag . ' SEO 標題' === get_post_meta( $p1->ID, 'rank_math_title', true ) );
	}
	$r4c = $t_imp( [ 'rows' => [ [ 'slug' => $t_tag . '-slug-one', 'excerpt' => $t_tag . ' 新摘要' ] ], 'match_by' => 'slug', 'on_existing' => 'update' ] );
	$t_ok( '[4] match_by=slug 找到同一篇並更新', is_array( $r4c ) && $p1->ID === (int) ( $t_res( $r4c, 0 )['post_id'] ?? 0 ) && $t_tag . ' 新摘要' === get_post( $p1->ID )->post_excerpt, $t_msg( $r4c ) );
	$r4d = $t_imp( [ 'rows' => [ [ 'id' => $p3->ID, 'title' => $t_tag . ' 頁面改' ] ], 'match_by' => 'id', 'on_existing' => 'update' ] );
	$t_ok( '[4] match_by=id、沒給 post_type 沿用頁面', is_array( $r4d ) && 'updated' === ( $t_res( $r4d, 0 )['status'] ?? '' ) && $t_tag . ' 頁面改' === get_post( $p3->ID )->post_title, $t_msg( $r4d ) );
	$r4e = $t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'k5' ), 'title' => $t_tag . ' 第五篇', 'featured_image' => [ 'url' => $feat ] ] ] ] );
	$p5  = $t_post( $t_key( 'k5' ) );
	$t_ok( '[4] 跨批次：同一張主圖用來源網址沿用、不再下載', $p5 && $thumb === (int) get_post_thumbnail_id( $p5->ID ) && 1 === $t_hits( $feat ) && true === ( $t_res( $r4e, 0 )['featured_image']['reused'] ?? null ), $t_msg( $r4e ) );
	$pv   = YSPostImportTools::preview_tool( [ 'rows' => [ [ 'import_key' => $t_key( 'k4' ), 'excerpt' => 'x' ] ], 'on_existing' => 'update' ] );
	$hash = (string) ( $pv['rows'][0]['hash'] ?? '' );
	YSPostImportPlan::flush();
	$r4f = $t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'k4' ), 'excerpt' => $t_tag . ' 帶 hash', 'expected_hash' => $hash ] ], 'on_existing' => 'update' ] );
	$t_ok( '[4] expected_hash 對：更新成功', '' !== $hash && is_array( $r4f ) && 1 === $r4f['counts']['updated'], $t_msg( $r4f ) );
	$stale = $t_bad( [ [ 'import_key' => $t_key( 'k4' ), 'excerpt' => 'y', 'expected_hash' => $hash ] ], [ 'on_existing' => 'update' ] );
	$t_ok( '[4] expected_hash 舊的：擋下（content_changed）', false !== strpos( $stale, 'content_changed' ), $stale );
	$taken = $t_bad( [ [ 'slug' => $t_tag . '-new-slug', 'import_key' => $t_key( 'k4' ), 'title' => 'x' ] ], [ 'match_by' => 'slug' ] );
	$t_ok( '[4] match_by=slug 新建時 import_key 已被別篇用掉：擋下', false !== strpos( $taken, '已經用在' ), $taken );

	/* ───── 5 預覽工具 ───── */
	$hits_before  = count( $t_net['log'] );
	$count_before = $t_count();
	$pv5 = YSPostImportTools::preview_tool(
		[
			'rows'        => [
				[ 'import_key' => $t_key( 'k4' ), 'title' => 'x' ],
				[ 'import_key' => $t_key( 'k6' ), 'title' => $t_tag . ' 預覽新建', 'status' => 'publish', 'featured_image' => [ 'url' => $t_u( 'pv' ) ] ],
			],
			'on_existing' => 'skip',
		]
	);
	$t_ok(
		'[5] 預覽：略過、新建、要核准、hash、不寫入、不下載',
		true === $pv5['valid'] && true === $pv5['needs_approval'] && 'skip' === $pv5['rows'][0]['action'] && 'create' === $pv5['rows'][1]['action'] && '' !== (string) ( $pv5['rows'][0]['hash'] ?? '' )
			&& null === $t_post( $t_key( 'k6' ) ) && $count_before === $t_count() && $hits_before === count( $t_net['log'] ),
		$t_msg( $pv5 )
	);
	$pv5b = YSPostImportTools::preview_tool( [ 'rows' => [ [ 'import_key' => $t_key( 'k7' ), 'status' => 'future', 'title' => 'x' ] ] ] );
	$t_ok( '[5] 預覽：有錯的列列在 errors、valid=false、needs_approval=false', false === $pv5b['valid'] && false === $pv5b['needs_approval'] && [] !== $pv5b['rows'][0]['errors'], $t_msg( $pv5b ) );
	$t_ok( '[5] 預覽：changes 有狀態前後與主圖', false !== strpos( implode( ' ', $pv5['rows'][1]['changes'] ), '狀態' ) && false !== strpos( implode( ' ', $pv5['rows'][1]['changes'] ), '主圖' ) );

	/* ───── 6 核准條件與核准單預覽 ───── */
	$aw = static function ( array $in ): bool {
		YSPostImportPlan::flush();
		return YSPostImportTools::approval_when( $in );
	};
	$t_ok( '[6] 全部草稿／待審：不用核准', false === $aw( [ 'rows' => [ [ 'import_key' => $t_key( 'a1' ), 'title' => 'x' ], [ 'import_key' => $t_key( 'a2' ), 'title' => 'x', 'status' => 'pending' ] ] ] ) );
	$t_ok( '[6] 有一列發佈：要核准', true === $aw( [ 'rows' => [ [ 'import_key' => $t_key( 'a1' ), 'title' => 'x' ], [ 'import_key' => $t_key( 'a2' ), 'title' => 'x', 'status' => 'publish' ] ] ] ) );
	$t_ok( '[6] 私密、排程：要核准', true === $aw( [ 'rows' => [ [ 'import_key' => $t_key( 'a1' ), 'title' => 'x', 'status' => 'private' ] ] ] ) && true === $aw( [ 'rows' => [ [ 'import_key' => $t_key( 'a1' ), 'title' => 'x', 'status' => 'future', 'date' => '2030-01-01 00:00:00' ] ] ] ) );
	$live = wp_insert_post(
		[
			'post_title'  => $t_tag . ' 已發佈',
			'post_status' => 'publish',
			'post_type'   => 'post',
			'meta_input'  => [ YSPostImportPlan::KEY_META => $t_key( 'live' ) ],
		]
	);
	$t_ok( '[6] 改到已發佈的文章（狀態不變）：要核准；略過不算', true === $aw( [ 'rows' => [ [ 'import_key' => $t_key( 'live' ), 'title' => 'y' ] ], 'on_existing' => 'update' ] ) && false === $aw( [ 'rows' => [ [ 'import_key' => $t_key( 'live' ), 'title' => 'y' ] ], 'on_existing' => 'skip' ] ) );
	YSPostImportPlan::flush();
	$guard = YSReadOnlyGuard::run( [ YSPostImportTools::class, 'approval_preview' ], [ 'rows' => [ [ 'import_key' => $t_key( 'live' ), 'title' => $t_tag . ' 新標題' ], [ 'import_key' => $t_key( 'a9' ), 'title' => 'x', 'status' => 'publish', 'taxonomies' => [ 'category' => [ $t_tag . '-預覽新類' ] ] ] ], 'on_existing' => 'update', 'create_missing_terms' => true ] );
	$ap    = $guard['result'];
	$t_ok(
		'[6] 核准單預覽：唯讀（沒有被擋的寫入）、每列一行、上線列標 warning、標題前後、新分類標（新建）',
		0 === (int) $guard['blocked'] && is_array( $ap ) && 2 === count( $ap['rows'] ) && 'warning' === $ap['rows'][0]['tone'] && 'warning' === $ap['rows'][1]['tone']
			&& false !== strpos( $ap['rows'][0]['label'], '第 1 列：更新' ) && false !== strpos( $ap['rows'][0]['value'], '→' ) && false !== strpos( $ap['rows'][1]['value'], '（新建）' ) && false !== strpos( (string) $ap['summary'], '2 列' ),
		$t_msg( $guard )
	);
	$t_ok( '[6] 預覽沒有建立分類', 0 === $t_term( 'category', $t_tag . '-預覽新類' ) );

	/* ───── 7 時間預算 ───── */
	$t_net['sleep']    = 1.1;
	$t_net['timeouts'] = [];
	$rows7 = [
		[ 'import_key' => $t_key( 't0' ), 'title' => $t_tag . ' 預算〇', 'featured_image' => [ 'url' => $t_u( 't0' ) ] ],
		[ 'import_key' => $t_key( 't1' ), 'title' => $t_tag . ' 預算一', 'content' => '<p><img src="' . $t_u( 't1a' ) . '"></p><p><img src="' . $t_u( 't1b' ) . '"></p>', 'download_content_images' => true ],
		[ 'import_key' => $t_key( 't2' ), 'title' => $t_tag . ' 預算二' ],
	];
	$r7 = $t_imp( [ 'rows' => $rows7, 'time_budget_seconds' => 2 ] );
	$t_net['sleep'] = 0.0;
	$t_ok(
		'[7] 預算用完：第一列建立、第二列中途停（未處理）、第三列未處理、next_index=1、partial',
		is_array( $r7 ) && 'partial' === $r7['status'] && false === $r7['complete'] && 1 === $r7['next_index'] && 1 === $r7['counts']['created'] && 2 === $r7['counts']['not_processed']
			&& 'not_processed' === ( $t_res( $r7, 1 )['status'] ?? '' ) && 'not_processed' === ( $t_res( $r7, 2 )['status'] ?? '' ),
		$t_msg( $r7 )
	);
	$t_ok( '[7] 中途停的那一列還原：沒有文章、已下載的第一張圖刪掉', null === $t_post( $t_key( 't1' ) ) && 1 === $t_hits( $t_u( 't1a' ) ) && 0 === YSPostImportMedia::find_by_source( $t_u( 't1a' ) ) && 0 === $t_hits( $t_u( 't1b' ) ) );
	$t_ok( '[7] 下載逾時壓在剩下的時間內（≤ 3 秒）', [] !== $t_net['timeouts'] && max( $t_net['timeouts'] ) <= 3.0, wp_json_encode( $t_net['timeouts'] ) );
	$t_ok( '[7] 訊息告訴 AI 從哪一列重送', false !== strpos( (string) $r7['message'], 'next_index' ) );
	$r7b = $t_imp( [ 'rows' => array_slice( $rows7, (int) $r7['next_index'] ) ] );
	$t_ok( '[7] 剩下的列重送：兩列都建立、內文兩張圖都換掉', is_array( $r7b ) && 'ok' === $r7b['status'] && 2 === $r7b['counts']['created'] && $t_post( $t_key( 't1' ) ) && false === strpos( (string) $t_post( $t_key( 't1' ) )->post_content, $t_u( 't1a' ) ), $t_msg( $r7b ) );
	$t_ok( '[7] 再送整批：全部略過（重送安全）', is_array( $again = $t_imp( [ 'rows' => $rows7 ] ) ) && 3 === $again['counts']['skipped'] );

	/* ───── 8 失敗還原 ───── */
	$r8a = $t_imp(
		[
			'rows'                 => [
				[ 'import_key' => $t_key( 'f-ok' ), 'title' => $t_tag . ' 失敗批的好列' ],
				[ 'import_key' => $t_key( 'f-bad' ), 'title' => $t_tag . ' 主圖壞', 'content' => '<p><img src="' . $t_u( 'f-c1' ) . '"></p>', 'download_content_images' => true, 'featured_image' => [ 'url' => $t_u( 'f-feat-404' ) ] ],
			],
			'create_missing_terms' => true,
		]
	);
	$t_ok( '[8] 主圖下載失敗：那一列失敗（錯誤碼與訊息）、好的那列照常、partial', is_array( $r8a ) && 'partial' === $r8a['status'] && 1 === $r8a['counts']['created'] && 'failed' === ( $t_res( $r8a, 1 )['status'] ?? '' ) && 'ys_mcp_fetch_failed' === ( $t_res( $r8a, 1 )['error']['code'] ?? '' ), $t_msg( $r8a ) );
	$t_ok( '[8] 失敗列還原：沒有文章、這一列先下載的內文圖刪掉', null === $t_post( $t_key( 'f-bad' ) ) && 1 === $t_hits( $t_u( 'f-c1' ) ) && 0 === YSPostImportMedia::find_by_source( $t_u( 'f-c1' ) ) );
	$r8b = $t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'f-all' ), 'title' => $t_tag . ' 全失敗', 'featured_image' => [ 'url' => $t_u( 'f-all-404' ) ] ] ] ] );
	$t_ok( '[8] 每一列都失敗：回錯誤 ys_mcp_import_failed、沒有留下文章', 'ys_mcp_import_failed' === $t_code( $r8b ) && null === $t_post( $t_key( 'f-all' ) ), $t_msg( $r8b ) );
	if ( $t_rm ) {
		// 讓 Rank Math 標題寫不進去（update_post_metadata 短路）→ Rank Math 讀回不一致 → 這一列失敗還原。
		$block_rm = static function ( $check, $object_id, $meta_key ) {
			return 'rank_math_title' === $meta_key ? true : $check;
		};
		$t_add( 'update_post_metadata', $block_rm, 10, 3 );
		$r8c = $t_imp(
			[
				'rows'                 => [
					[
						'import_key'     => $t_key( 'f-rm' ),
						'title'          => $t_tag . ' RM 失敗新建',
						'taxonomies'     => [ 'category' => [ $t_tag . '-失敗新類' ] ],
						'featured_image' => [ 'url' => $t_u( 'f-rm-feat' ) ],
						'rank_math'      => [ 'title' => 'x' ],
					],
					[ 'import_key' => $t_key( 'f-ok2' ), 'title' => $t_tag . ' 另一列' ],
				],
				'create_missing_terms' => true,
			]
		);
		$t_ok( '[8] 新建列在 Rank Math 失敗：文章刪掉、新建的分類刪掉、下載的主圖刪掉', is_array( $r8c ) && 'failed' === ( $t_res( $r8c, 0 )['status'] ?? '' ) && null === $t_post( $t_key( 'f-rm' ) ) && 0 === $t_term( 'category', $t_tag . '-失敗新類' ) && 0 === YSPostImportMedia::find_by_source( $t_u( 'f-rm-feat' ) ) && 1 === $r8c['counts']['created'], $t_msg( $r8c ) );
		clean_post_cache( $p1->ID );
		$keep = get_post( $p1->ID );
		$desc = get_post_meta( $p1->ID, 'rank_math_description', true );
		$r8d  = $t_imp(
			[
				'rows'                 => [
					[
						'import_key'     => $t_key( 'k1' ),
						'title'          => $t_tag . ' 不該留下',
						'taxonomies'     => [ 'category' => [ $t_tag . '-另一新類' ] ],
						'featured_image' => [ 'url' => $t_u( 'f-up-feat' ) ],
						'rank_math'      => [ 'title' => 'y', 'description' => $t_tag . ' 不該留下的描述' ],
					],
				],
				'on_existing'          => 'update',
				'create_missing_terms' => true,
			]
		);
		$t_remove( 'update_post_metadata', $block_rm, 10 );
		clean_post_cache( $p1->ID );
		$back = get_post( $p1->ID );
		$t_ok(
			'[8] 更新列失敗還原：標題、分類、主圖、Rank Math 描述放回原值；新分類與新主圖刪掉',
			'ys_mcp_import_failed' === $t_code( $r8d ) && $keep->post_title === $back->post_title && [ $cid ] === array_map( 'intval', (array) wp_get_object_terms( $p1->ID, 'category', [ 'fields' => 'ids' ] ) )
				&& 0 === (int) get_post_thumbnail_id( $p1->ID ) && $desc === get_post_meta( $p1->ID, 'rank_math_description', true ) && 0 === $t_term( 'category', $t_tag . '-另一新類' ) && 0 === YSPostImportMedia::find_by_source( $t_u( 'f-up-feat' ) ),
			$t_msg( $r8d ) . ' title=' . $back->post_title
		);
	} else {
		$t_skipf( '[8] Rank Math 失敗時的還原', '這個站沒有啟用 Rank Math' );
	}

	/* ───── 9 權限 ───── */
	YSPostImportPlan::flush();
	wp_set_current_user( $t_author );
	$t_ok( '[9] 作者：建草稿（既有分類 ID）可以', true === YSPostImportTools::can_import( [ 'rows' => [ [ 'import_key' => $t_key( 'au1' ), 'title' => $t_tag . ' 作者的', 'taxonomies' => [ 'category' => [ $cid ] ] ] ] ] ) );
	$x = YSPostImportTools::can_import( [ 'rows' => [ [ 'import_key' => $t_key( 'au2' ), 'title' => 'x', 'taxonomies' => [ 'category' => [ $t_tag . '-作者新類' ] ] ] ], 'create_missing_terms' => true ] );
	$t_ok( '[9] 作者：新建分類被擋（manage_categories）', 'ys_mcp_forbidden' === $t_code( $x ) && false !== strpos( $x->get_error_message(), 'manage_categories' ), $t_msg( $x ) );
	$x = YSPostImportTools::can_import( [ 'rows' => [ [ 'import_key' => $t_key( 'au3' ), 'title' => 'x', 'author' => $t_editor ] ] ] );
	$t_ok( '[9] 作者：把作者設成別人被擋（edit_others_posts）', 'ys_mcp_forbidden' === $t_code( $x ) && false !== strpos( $x->get_error_message(), 'edit_others_posts' ), $t_msg( $x ) );
	// 比對到別人的文章（作者不能編輯）：更新、略過都回統一訊息，不透露 ID、標題、狀態、hash、連結。
	$p1_now = get_post( $p1->ID );
	$no_leak = static function ( string $text ) use ( $p1_now ): bool {
		return false === strpos( $text, '#' . $p1_now->ID ) && false === strpos( $text, '"post_id":' . $p1_now->ID ) && false === strpos( $text, $p1_now->post_title ) && false === strpos( $text, (string) get_permalink( $p1_now ) );
	};
	foreach ( [ 'update', 'skip' ] as $mode ) {
		$x = $t_val( [ 'rows' => [ [ 'import_key' => $t_key( 'k1' ), 'title' => 'x' ] ], 'on_existing' => $mode ] );
		$t_ok( '[9] 作者：比對到別人的文章（' . $mode . '）→ 統一「找不到或沒有權限」、不透露 ID 與標題', 'ys_mcp_import_invalid' === $t_code( $x ) && false !== strpos( $x->get_error_message(), YSPostImportPlan::NO_ACCESS ) && $no_leak( $x->get_error_message() ), $t_msg( $x ) );
		YSPostImportPlan::flush();
		$pvx = YSPostImportTools::preview_tool( [ 'rows' => [ [ 'import_key' => $t_key( 'k1' ), 'title' => 'x' ] ], 'on_existing' => $mode ] );
		$rx  = (array) ( $pvx['rows'][0] ?? [] );
		$t_ok(
			'[9] 作者：預覽（' . $mode . '）不回 post_id、hash、link、狀態、原標題',
			false === $pvx['valid'] && 0 === (int) ( $rx['post_id'] ?? -1 ) && ! isset( $rx['hash'] ) && ! isset( $rx['link'] ) && '' === (string) ( $rx['status_before'] ?? 'x' ) && 'x' === (string) ( $rx['title'] ?? '' ) && $no_leak( (string) wp_json_encode( $pvx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ),
			$t_msg( $pvx )
		);
	}
	$by_id   = $t_bad( [ [ 'id' => $p1->ID, 'title' => 'x' ] ], [ 'match_by' => 'id', 'on_existing' => 'update' ] );
	$no_id   = $t_bad( [ [ 'id' => 999999999, 'title' => 'x' ] ], [ 'match_by' => 'id', 'on_existing' => 'update' ] );
	$t_ok( '[9] 作者：match_by=id 別人的文章與不存在的 ID 是同一句話', '' !== $by_id && str_replace( (string) $p1->ID, 'N', $by_id ) === str_replace( '999999999', 'N', $no_id ) && false === strpos( $by_id, $p1_now->post_title ), $by_id . ' / ' . $no_id );
	// 作者欄位：沒有 list_users 只收 ID；找不到、不能當作者是同一句話，不回顯示名稱。
	$ed_login = get_userdata( $t_editor )->user_login;
	$by_login = $t_bad( [ [ 'import_key' => $t_key( 'au4' ), 'title' => 'x', 'author' => $ed_login ] ] );
	$by_none  = $t_bad( [ [ 'import_key' => $t_key( 'au4' ), 'title' => 'x', 'author' => 999999999 ] ] );
	$by_sub   = $t_bad( [ [ 'import_key' => $t_key( 'au4' ), 'title' => 'x', 'author' => $t_subscriber ] ] );
	$t_ok(
		'[9] 作者：沒有 list_users 時登入帳號不收、不存在的 ID、不能當作者的帳號都是同一句話、不帶 ID 與顯示名稱',
		false !== strpos( $by_login, '找不到可以當作者的使用者' ) && false !== strpos( $by_none, '找不到可以當作者的使用者' ) && false !== strpos( $by_sub, '找不到可以當作者的使用者' )
			&& false === strpos( $by_sub, '#' . $t_subscriber ) && false === strpos( $by_login, '#' . $t_editor ),
		$by_login . ' / ' . $by_none . ' / ' . $by_sub
	);
	YSPostImportPlan::flush();
	$ra = $t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'au1' ), 'title' => $t_tag . ' 作者的', 'taxonomies' => [ 'category' => [ $cid ] ] ] ] ] );
	$pa = $t_post( $t_key( 'au1' ) );
	$t_ok( '[9] 作者真的執行：建立、作者是自己', is_array( $ra ) && $pa && $t_author === (int) $pa->post_author, $t_msg( $ra ) );
	wp_set_current_user( $t_editor );
	YSPostImportPlan::flush();
	$t_ok( '[9] 編輯：新建分類、作者設成作者帳號都可以', true === YSPostImportTools::can_import( [ 'rows' => [ [ 'import_key' => $t_key( 'ed1' ), 'title' => 'x', 'author' => $t_author, 'taxonomies' => [ 'category' => [ $t_tag . '-編輯新類' ] ] ] ], 'create_missing_terms' => true ] ) );
	YSPostImportPlan::flush();
	$pve = YSPostImportTools::preview_tool( [ 'rows' => [ [ 'import_key' => $t_key( 'ed2' ), 'title' => 'x', 'author' => $t_author ] ] ] );
	$t_ok( '[9] 編輯（沒有 list_users）：預覽的作者只寫 #ID、不帶顯示名稱', true === $pve['valid'] && false !== strpos( implode( ' ', $pve['rows'][0]['changes'] ), '#' . $t_author ) && false === strpos( implode( ' ', $pve['rows'][0]['changes'] ), get_userdata( $t_author )->display_name ), $t_msg( $pve ) );
	wp_set_current_user( $t_subscriber );
	YSPostImportPlan::flush();
	$t_ok( '[9] 訂閱者：edit_posts 擋下（匯入與預覽都是）', 'ys_mcp_forbidden' === $t_code( YSPostImportTools::can_import( [ 'rows' => [ [ 'import_key' => 'x', 'title' => 'x' ] ] ] ) ) && 'ys_mcp_forbidden' === $t_code( YSPostImportTools::can_preview( [] ) ) );
	wp_set_current_user( $t_admin );
	$no_upload = $t_deny( [ 'upload_files' ] );
	$t_add( 'user_has_cap', $no_upload, 99 );
	YSPostImportPlan::flush();
	$x = YSPostImportTools::can_import( [ 'rows' => [ [ 'import_key' => $t_key( 'nu' ), 'title' => 'x', 'featured_image' => [ 'url' => $t_u( 'nu' ) ] ] ] ] );
	$y = YSPostImportTools::can_import( [ 'rows' => [ [ 'import_key' => $t_key( 'nu2' ), 'title' => 'x', 'content' => '<p><img src="' . $t_u( 'nu2' ) . '"></p>', 'download_content_images' => true ] ] ] );
	$t_remove( 'user_has_cap', $no_upload, 99 );
	$t_ok( '[9] 沒有 upload_files：主圖網址、內文圖片下載都擋', 'ys_mcp_forbidden' === $t_code( $x ) && 'ys_mcp_forbidden' === $t_code( $y ) && false !== strpos( $x->get_error_message(), 'upload_files' ) );
	if ( $t_rm ) {
		$no_adv = $t_deny( [ 'rank_math_onpage_advanced' ] );
		$t_add( 'user_has_cap', $no_adv, 99 );
		YSPostImportPlan::flush();
		$x = YSPostImportTools::can_import( [ 'rows' => [ [ 'import_key' => $t_key( 'na' ), 'title' => 'x', 'rank_math' => [ 'robots' => [ 'noindex' ] ] ] ] ] );
		$y = YSPostImportTools::can_import( [ 'rows' => [ [ 'import_key' => $t_key( 'na2' ), 'title' => 'x', 'rank_math' => [ 'title' => 'x' ] ] ] ] );
		$t_remove( 'user_has_cap', $no_adv, 99 );
		$t_ok( '[9] 沒有 Rank Math 進階權限：robots 擋、標題不受影響', 'ys_mcp_forbidden' === $t_code( $x ) && false !== strpos( $x->get_error_message(), 'rank_math_onpage_advanced' ) && true === $y, $t_msg( $x ) . ' / ' . $t_msg( $y ) );
	}
	YSPostImportPlan::flush();

	/* ───── 10 端到端（YSToolCaller） ───── */
	if ( ! $a_imp || ! $a_prev ) {
		$t_skipf( '[10] 端到端', '工具沒註冊' );
	} else {
		$made = YSAgentRepository::create( [ 'name' => $t_tag . '-agent', 'user_id' => $t_admin ], $t_admin );
		if ( is_wp_error( $made ) ) {
			throw new \RuntimeException( '建立測試代理失敗：' . $made->get_error_message() );
		}
		$ag_a       = (int) $made[0];
		$t_agents[] = $ag_a;
		YSGrantRepository::replace( $ag_a, [ 'ys-mcp/posts-import' => 'auto', 'ys-mcp/posts-import-preview' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
		$t_call = static function ( string $ability, array $args ): array {
			YSPostImportPlan::flush();
			$res = YSToolCaller::call( 140, [ 'name' => YSAbilityPolicy::tool_name( $ability ), 'arguments' => $args ] );
			$r   = (array) ( $res['result'] ?? [] );
			return [
				'error'       => true === ( $r['isError'] ?? null ),
				'code'        => (string) ( $r['structuredContent']['code'] ?? '' ),
				'approval_id' => (int) ( $r['structuredContent']['approval_id'] ?? 0 ),
				'sc'          => (array) ( $r['structuredContent'] ?? [] ),
				'text'        => (string) ( $r['content'][0]['text'] ?? '' ),
			];
		};
		YSRequestContext::set( YSAgentRepository::find( $ag_a ), '127.0.0.1' );
		$e1 = $t_call( 'ys-mcp/posts-import', [ 'rows' => [ [ 'import_key' => $t_key( 'e1' ), 'title' => $t_tag . ' 端到端草稿' ] ] ] );
		$t_ok( '[10] 授權自動、全部草稿：直接執行', false === $e1['error'] && null !== $t_post( $t_key( 'e1' ) ), $e1['code'] . ' ' . $e1['text'] );
		$args2 = [ 'rows' => [ [ 'import_key' => $t_key( 'e2' ), 'title' => $t_tag . ' 端到端發佈', 'status' => 'publish' ] ] ];
		$e2    = $t_call( 'ys-mcp/posts-import', $args2 );
		$row2  = $e2['approval_id'] > 0 ? YSApprovalRepository::find( $e2['approval_id'] ) : null;
		$prev2 = null !== $row2 ? YSApprovalPreview::decode( (string) $row2['human_preview'] ) : null;
		$t_ok( '[10] 有發佈的列：開核准單、沒有寫入、核准單預覽有那一列', 'approval_required' === $e2['code'] && $e2['approval_id'] > 0 && null === $t_post( $t_key( 'e2' ) ) && is_array( $prev2 ) && false !== strpos( (string) wp_json_encode( $prev2, JSON_UNESCAPED_UNICODE ), '第 1 列：新建' ), $e2['code'] . ' ' . $e2['text'] );
		if ( $e2['approval_id'] > 0 ) {
			YSApprovalRepository::approve( $e2['approval_id'], $t_admin, 24 );
			$e3 = $t_call( 'ys-mcp/posts-import', $args2 + [ '_ys_approval_id' => $e2['approval_id'] ] );
			$p_e2 = $t_post( $t_key( 'e2' ) );
			$t_ok( '[10] 核准後同參數重送：執行、已發佈', false === $e3['error'] && $p_e2 && 'publish' === $p_e2->post_status, $e3['code'] . ' ' . $e3['text'] );
			$e5 = $t_call( 'ys-mcp/posts-import', [ 'rows' => [ [ 'import_key' => $t_key( 'e2' ), 'title' => $t_tag . ' 改已發佈' ] ], 'on_existing' => 'update' ] );
			$t_ok( '[10] 改已發佈的文章：開核准單、標題沒變', 'approval_required' === $e5['code'] && $e5['approval_id'] > 0 && $p_e2 && $t_tag . ' 端到端發佈' === get_post( $p_e2->ID )->post_title, $e5['code'] . ' ' . $e5['text'] );
		}
		$e4 = $t_call( 'ys-mcp/posts-import', [ 'rows' => [ [ 'title' => $t_tag . ' 沒有鍵', 'status' => 'publish' ] ] ] );
		$t_ok( '[10] 驗證失敗：直接回錯（ys_mcp_import_invalid）、不開核准單', true === $e4['error'] && 'ys_mcp_import_invalid' === $e4['code'] && 0 === $e4['approval_id'], $e4['code'] . ' ' . $e4['text'] );
		$e6 = $t_call( 'ys-mcp/posts-import-preview', [ 'rows' => [ [ 'import_key' => $t_key( 'e1' ), 'title' => 'x' ] ] ] );
		$t_ok( '[10] 預覽工具經 YSToolCaller 可呼叫', false === $e6['error'] && 'skip' === ( $e6['sc']['rows'][0]['action'] ?? '' ), $e6['code'] . ' ' . $e6['text'] );
		YSRequestContext::clear();
		YSAccessPolicy::add_user_scope( $t_author, [ 'presets' => [ 'all' ], 'tools' => [] ] );
		$made_b = YSAgentRepository::create( [ 'name' => $t_tag . '-agent-author', 'user_id' => $t_author ], $t_admin );
		if ( ! is_wp_error( $made_b ) ) {
			$ag_b       = (int) $made_b[0];
			$t_agents[] = $ag_b;
			YSGrantRepository::replace( $ag_b, [ 'ys-mcp/posts-import' => 'auto' ], YSGrantRepository::SET_BY_ADMIN );
			wp_set_current_user( $t_author );
			YSRequestContext::set( YSAgentRepository::find( $ag_b ), '127.0.0.1' );
			$e7 = $t_call( 'ys-mcp/posts-import', [ 'rows' => [ [ 'import_key' => $t_key( 'e7' ), 'title' => 'x', 'taxonomies' => [ 'category' => [ $t_tag . '-代理新類' ] ] ] ], 'create_missing_terms' => true ] );
			YSRequestContext::clear();
			wp_set_current_user( $t_admin );
			$t_ok( '[10] 綁作者帳號的代理：新建分類被拒（forbidden）、沒有建立', true === $e7['error'] && 'forbidden' === $e7['code'] && null === $t_post( $t_key( 'e7' ) ) && 0 === $t_term( 'category', $t_tag . '-代理新類' ), $e7['code'] . ' ' . $e7['text'] );
		} else {
			$t_skipf( '[10] 綁作者帳號的代理', $made_b->get_error_message() );
		}
	}

	/* ───── 11 匯入鎖 ───── */
	$lock = 'ys_mcp_pimport_' . substr( md5( DB_NAME . '|' . $wpdb->base_prefix ), 0, 6 ) . '_' . get_current_blog_id();
	$hp   = method_exists( $wpdb, 'parse_db_host' ) ? $wpdb->parse_db_host( DB_HOST ) : false;
	$link = null;
	if ( is_array( $hp ) && function_exists( 'mysqli_init' ) ) {
		try {
			$link = mysqli_init();
			$ok   = @mysqli_real_connect( $link, (string) ( $hp[0] ?: 'localhost' ), DB_USER, DB_PASSWORD, DB_NAME, $hp[1] ? (int) $hp[1] : null, $hp[2] ? (string) $hp[2] : null ); // phpcs:ignore
			if ( ! $ok ) {
				$link = null;
			}
		} catch ( \Throwable $e ) {
			$link = null;
		}
	}
	if ( null === $link ) {
		$t_skipf( '[11] 匯入鎖', '開不了第二條資料庫連線' );
	} else {
		$got = mysqli_query( $link, "SELECT GET_LOCK('" . mysqli_real_escape_string( $link, $lock ) . "', 0)" );
		$row = $got ? mysqli_fetch_row( $got ) : null;
		YSPostImportPlan::flush();
		$rl = '1' === (string) ( $row[0] ?? '' ) ? $t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'lock' ), 'title' => $t_tag . ' 鎖' ] ] ] ) : null;
		mysqli_query( $link, "SELECT RELEASE_LOCK('" . mysqli_real_escape_string( $link, $lock ) . "')" );
		mysqli_close( $link );
		$t_ok( '[11] 別的連線拿著鎖：ys_mcp_import_busy、沒有寫入', 'ys_mcp_import_busy' === $t_code( $rl ) && null === $t_post( $t_key( 'lock' ) ), $t_msg( $rl ) );
		YSPostImportPlan::flush();
		$rl2 = $t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'lock' ), 'title' => $t_tag . ' 鎖' ] ] ] );
		$t_ok( '[11] 鎖放掉後可以執行', is_array( $rl2 ) && 1 === $rl2['counts']['created'], $t_msg( $rl2 ) );
	}

	/* ───── 12 單元 ───── */
	$big = '';
	for ( $i = 0; $i < 12; $i++ ) {
		$big .= '<img src="https://' . $t_host . '/u' . $i . '.png">';
	}
	$ci = YSPostImportMedia::content_images( $big . '<img src="//' . $t_host . '/proto.png"><img src="/rel.png"><img src="' . home_url( '/x.png' ) . '">' );
	$t_ok( '[12] 內文圖片：每列最多 10 張、其餘列在 extra、相對網址與本站不算', 10 === count( $ci['urls'] ) && 3 === count( $ci['extra'] ) && ! in_array( '/rel.png', array_merge( $ci['urls'], $ci['extra'] ), true ) );
	$old = 'https://' . $t_host . '/a.png?x=1&y=2';
	$new = home_url( '/wp-content/uploads/a.png' );
	$hx  = '\\' . 'u' . '0026'; // 區塊屬性 JSON 裡 & 的 Unicode 跳脫寫法。
	$es  = static fn( string $s ): string => str_replace( '/', '\\/', $s );
	$src = '<!-- wp:cover {"url":"https://' . $t_host . '/a.png?x=1' . $hx . 'y=2"} --><div><img src="https://' . $t_host . '/a.png?x=1&amp;y=2" srcset="https://' . $t_host . '/a-300.png 300w"></div><!-- /wp:cover -->'
		. '<!-- wp:x {"u":"' . $es( 'https://' . $t_host . '/a.png?x=1' ) . $hx . 'y=2"} /-->'
		. '<!-- wp:y {"v":"' . $es( 'https://' . $t_host . '/a.png?x=1&y=2' ) . '"} /-->';
	$out = YSPostImportMedia::replace_urls( $src, [ $old => $new ] );
	$t_ok(
		'[12] 網址替換：&amp; 寫法、區塊 JSON（& 跳脫與否 × 斜線跳脫與否）都換、斜線跳脫的換成跳脫寫法、srcset 拿掉',
		false === strpos( $out, $t_host . '/a.png' ) && false === strpos( $out, $es( $t_host . '/a.png' ) ) && false === strpos( $out, 'srcset' ) && 4 === substr_count( $out, 'uploads' ) && 2 === substr_count( $out, $es( $new ) ),
		$out
	);
	// 只換「整個值」：內文文字、比它長的網址不動；&#038; 寫法、-- 的 Unicode 跳脫寫法、href、source srcset 都對得到。
	$h2   = 'https://' . $t_host . '/b--c.png?x=1';
	$old2 = $h2 . '&y=2';
	$new2 = home_url( '/wp-content/uploads/b.png' );
	$dd   = '\\' . 'u002d' . '\\' . 'u002d';
	$txt  = '<p>原圖 ' . $h2 . '&amp;y=2 寫在文字裡</p>';
	$long = '<p><a href="' . $h2 . '&amp;y=2&amp;z=3">較長的網址</a></p>';
	$src2 = $txt
		. '<p><a href="' . $h2 . '&#038;y=2"><img src="' . $h2 . '&#038;y=2" alt=""></a></p>'
		. $long
		. '<picture><source srcset="' . $h2 . '&amp;y=2 1x, https://' . $t_host . '/other.png 2x"><img src="https://' . $t_host . '/keep.png" alt=""></picture>'
		. '<!-- wp:image {"url":"https://' . $t_host . '/b' . $dd . 'c.png?x=1' . $hx . 'y=2","note":"' . $old2 . '&z=3"} /-->';
	$out2 = YSPostImportMedia::replace_urls( $src2, [ $old2 => $new2 ] );
	$t_ok(
		'[12] 網址替換只換整個值：文字裡的網址、較長的網址、區塊 JSON 裡較長的字串都不動；&#038; 的 href／src、source srcset、-- 跳脫的區塊 JSON 都換',
		false !== strpos( $out2, $txt ) && false !== strpos( $out2, $long ) && false !== strpos( $out2, '"note":"' . $old2 . '&z=3"' ) && false !== strpos( $out2, 'https://' . $t_host . '/other.png 2x' )
			&& false !== strpos( $out2, 'https://' . $t_host . '/keep.png' ) && 4 === substr_count( $out2, $new2 ) && false === strpos( $out2, '&#038;y=2' ) && false === strpos( $out2, 'b' . $dd . 'c.png' ),
		$out2
	);
	$t_ok(
		'[12] 網址靜態檢查',
		'' === YSPostImportMedia::static_url_error( $t_u( 'ok' ) ) && '' !== YSPostImportMedia::static_url_error( 'http://192.168.1.5/a.png' ) && '' !== YSPostImportMedia::static_url_error( 'http://[::1]/a.png' )
			&& '' !== YSPostImportMedia::static_url_error( 'http://intranet.local/a.png' ) && '' !== YSPostImportMedia::static_url_error( 'file:///etc/passwd' ) && '' !== YSPostImportMedia::static_url_error( 'a.png' )
			&& '' === YSPostImportMedia::static_url_error( home_url( '/x.png' ) )
	);
	$t_ok( '[12] 測具沒有放行任何外部連線（被擋的只有預期內的）', [] === array_filter( $t_net['blocked'], static fn( $u ) => false === strpos( (string) $u, $t_tag ) ), wp_json_encode( $t_net['blocked'] ) );

	/* ───── 13 審查修正 ───── */
	// 時間預算夾到 PHP 執行時間上限減 15 秒（暫改 max_execution_time，馬上放回）。
	$met = (string) ini_get( 'max_execution_time' );
	ini_set( 'max_execution_time', '20' ); // phpcs:ignore WordPress.PHP.IniSet
	$b40 = YSPostImportPlan::budget( 40 );
	$b3  = YSPostImportPlan::budget( 3 );
	ini_set( 'max_execution_time', '12' ); // phpcs:ignore WordPress.PHP.IniSet
	$b12 = YSPostImportPlan::budget( 20 );
	ini_set( 'max_execution_time', $met ); // phpcs:ignore WordPress.PHP.IniSet
	$b0 = YSPostImportPlan::budget( 40 );
	$t_ok( '[13] 時間預算：上限 20 秒壓到 5、要求 3 照 3、上限 12 秒最少 2、不限時照要求', 5 === $b40 && 3 === $b3 && 2 === $b12 && ( (int) $met > 0 || 40 === $b0 ) && $met === (string) ini_get( 'max_execution_time' ), "{$b40}/{$b3}/{$b12}/{$b0} met={$met}" );

	// 要發佈的列先存草稿、匯入鍵跟文章一起寫，全部寫完才改成最終狀態（記下每次狀態轉換當下的資料）。
	$t_seen  = [];
	$t_watch = static function ( $new, $old, $post ) use ( &$t_seen, $t_tag, $t_meta ) {
		if ( ! $post instanceof \WP_Post || 0 !== strpos( (string) $post->post_title, $t_tag . ' 上線' ) ) {
			return;
		}
		$t_seen[] = [
			'id'    => (int) $post->ID,
			'new'   => (string) $new,
			'title' => (string) $post->post_title,
			'key'   => (string) get_post_meta( $post->ID, YSPostImportPlan::KEY_META, true ),
			'thumb' => (int) get_post_thumbnail_id( $post->ID ),
			'cats'  => array_map( 'intval', (array) wp_get_object_terms( $post->ID, 'category', [ 'fields' => 'ids' ] ) ),
			'rm'    => (string) get_post_meta( $post->ID, 'rank_math_title', true ),
			'field' => (string) get_post_meta( $post->ID, $t_meta, true ),
			'part'  => (string) get_post_meta( $post->ID, YSPostImportPartial::META, true ),
		];
	};
	$t_add( 'transition_post_status', $t_watch, 10, 3 );
	$live_row = [
		'import_key'     => $t_key( 'on1' ),
		'title'          => $t_tag . ' 上線一',
		'status'         => 'publish',
		'taxonomies'     => [ 'category' => [ $cid ] ],
		'featured_image' => [ 'attachment_id' => $thumb ],
		'fields'         => [ $t_meta => $t_tag . ' 上線欄位' ],
	] + ( $t_rm ? [ 'rank_math' => [ 'title' => $t_tag . ' 上線 SEO' ] ] : [] );
	YSPostImportPlan::flush();
	$r13  = $t_imp( [ 'rows' => [ $live_row ] ] );
	$on1  = $t_post( $t_key( 'on1' ) );
	$mine = array_values( array_filter( $t_seen, static fn( $s ) => $on1 && $s['id'] === $on1->ID ) );
	$pub  = array_values( array_filter( $mine, static fn( $s ) => 'publish' === $s['new'] ) );
	$t_ok(
		'[13] 新建要發佈的列：先存草稿（建立當下 import_key 已經寫入）、最後一步才發佈',
		$on1 && 'publish' === $on1->post_status && isset( $mine[0] ) && 'draft' === $mine[0]['new'] && $t_key( 'on1' ) === $mine[0]['key'] && 1 === count( $pub ) && 'publish' === $mine[ count( $mine ) - 1 ]['new'],
		$t_msg( $r13 ) . ' ' . wp_json_encode( $mine, JSON_UNESCAPED_UNICODE )
	);
	$t_ok(
		'[13] 發佈當下分類、主圖、自訂欄位、Rank Math 都已寫好',
		isset( $pub[0] ) && [ $cid ] === $pub[0]['cats'] && $thumb === $pub[0]['thumb'] && $t_tag . ' 上線欄位' === $pub[0]['field'] && ( ! $t_rm || $t_tag . ' 上線 SEO' === $pub[0]['rm'] ),
		wp_json_encode( $pub, JSON_UNESCAPED_UNICODE )
	);
	YSPostImportPlan::flush();
	$t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'on2' ), 'title' => $t_tag . ' 上線二' ] ] ] );
	$on2    = $t_post( $t_key( 'on2' ) );
	$t_seen = [];
	YSPostImportPlan::flush();
	$r13b  = $t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'on2' ), 'title' => $t_tag . ' 上線二改', 'status' => 'publish' ] ], 'on_existing' => 'update' ] );
	$mine2 = array_values( array_filter( $t_seen, static fn( $s ) => $on2 && $s['id'] === $on2->ID ) );
	$pub2  = array_values( array_filter( $mine2, static fn( $s ) => 'publish' === $s['new'] ) );
	$t_ok(
		'[13] 更新草稿並發佈：先用原狀態寫標題、最後才發佈',
		$on2 && 1 === count( $pub2 ) && $t_tag . ' 上線二改' === $pub2[0]['title'] && isset( $mine2[0] ) && 'draft' === $mine2[0]['new'] && 'publish' === get_post_status( $on2->ID ),
		$t_msg( $r13b ) . ' ' . wp_json_encode( $mine2, JSON_UNESCAPED_UNICODE )
	);
	$t_remove( 'transition_post_status', $t_watch, 10 );

	// Rank Math：只給 primary_terms 也要寫。
	if ( $t_rm ) {
		YSPostImportPlan::flush();
		$r13c = $t_imp( [ 'rows' => [ [ 'import_key' => $t_key( 'pt' ), 'title' => $t_tag . ' 只給主要分類', 'taxonomies' => [ 'category' => [ $t_parent, $t_parent . ' > ' . $t_child ] ], 'rank_math' => [ 'primary_terms' => [ 'category' => $t_parent ] ] ] ] ] );
		$ppt  = $t_post( $t_key( 'pt' ) );
		$t_ok( '[13] Rank Math 只給 primary_terms 也會寫入', $ppt && (string) $pid === (string) get_post_meta( $ppt->ID, 'rank_math_primary_category', true ), $t_msg( $r13c ) );
	} else {
		$t_skipf( '[13] Rank Math 只給 primary_terms', '這個站沒有啟用 Rank Math' );
	}

	// import_key、來源網址大小寫有分；import_key 範圍＝同一個類型、不含垃圾桶。
	$ck = (int) wp_insert_post( [ 'post_title' => $t_tag . ' 大小寫', 'post_status' => 'draft', 'post_type' => 'post', 'meta_input' => [ YSPostImportPlan::KEY_META => $t_tag . '-CaseKey' ] ] );
	YSPostImportPlan::flush();
	$pc = YSPostImportTools::preview_tool( [ 'rows' => [ [ 'import_key' => $t_tag . '-casekey', 'title' => 'x' ], [ 'import_key' => $t_tag . '-CaseKey', 'title' => 'y' ] ] ] );
	$t_ok( '[13] import_key 大小寫有分：小寫的是新建、原樣的對到那篇', 'create' === ( $pc['rows'][0]['action'] ?? '' ) && 'skip' === ( $pc['rows'][1]['action'] ?? '' ) && $ck === (int) ( $pc['rows'][1]['post_id'] ?? 0 ), $t_msg( $pc ) );
	$t_ok( '[13] 圖片來源網址大小寫有分', $thumb === YSPostImportMedia::find_by_source( $feat ) && 0 === YSPostImportMedia::find_by_source( str_replace( '-feat', '-FEAT', $feat ) ) );
	$tr = (int) wp_insert_post( [ 'post_title' => $t_tag . ' 垃圾桶', 'post_status' => 'draft', 'post_type' => 'post', 'meta_input' => [ YSPostImportPlan::KEY_META => $t_key( 'trash' ) ] ] );
	wp_trash_post( $tr );
	$pg = (int) wp_insert_post( [ 'post_title' => $t_tag . ' 頁面鍵', 'post_status' => 'draft', 'post_type' => 'page', 'meta_input' => [ YSPostImportPlan::KEY_META => $t_key( 'pgkey' ) ] ] );
	YSPostImportPlan::flush();
	$ps = YSPostImportTools::preview_tool( [ 'rows' => [ [ 'import_key' => $t_key( 'trash' ), 'title' => 'x' ], [ 'import_key' => $t_key( 'pgkey' ), 'title' => 'y' ], [ 'import_key' => $t_key( 'pgkey' ), 'post_type' => 'page', 'title' => 'z' ] ] ] );
	$t_ok(
		'[13] import_key 範圍：垃圾桶裡的不算（新建）、別的類型不算（新建）、同類型對到（略過）',
		true === $ps['valid'] && 'create' === $ps['rows'][0]['action'] && 'create' === $ps['rows'][1]['action'] && 'skip' === $ps['rows'][2]['action'] && $pg === (int) $ps['rows'][2]['post_id'],
		$t_msg( $ps )
	);

	// 拿鎖後重新規劃：跟驗證、核准條件看到的不一樣就整批中止。
	$in_d = [ 'rows' => [ [ 'import_key' => $t_key( 'drift' ), 'title' => $t_tag . ' 鎖後新建' ] ] ];
	YSPostImportPlan::flush();
	$v_d = YSPostImportTools::validate( $in_d );
	wp_insert_post( [ 'post_title' => $t_tag . ' 搶先建立', 'post_status' => 'draft', 'post_type' => 'post', 'meta_input' => [ YSPostImportPlan::KEY_META => $t_key( 'drift' ) ] ] );
	$r_d = $t_imp( $in_d );
	$n_d = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", YSPostImportPlan::KEY_META, $t_key( 'drift' ) ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[13] 驗證之後、拿鎖之前同一個鍵被建了：整批中止（ys_mcp_import_changed）、沒有重複建立', true === $v_d && 'ys_mcp_import_changed' === $t_code( $r_d ) && 1 === $n_d, $t_msg( $r_d ) );
	$dr2   = (int) wp_insert_post( [ 'post_title' => $t_tag . ' 草稿變上線', 'post_status' => 'draft', 'post_type' => 'post', 'meta_input' => [ YSPostImportPlan::KEY_META => $t_key( 'drift2' ) ] ] );
	$in_d2 = [ 'rows' => [ [ 'import_key' => $t_key( 'drift2' ), 'excerpt' => $t_tag . ' 改摘要' ] ], 'on_existing' => 'update' ];
	YSPostImportPlan::flush();
	$aw_d2 = YSPostImportTools::approval_when( $in_d2 );
	wp_update_post( [ 'ID' => $dr2, 'post_status' => 'publish' ] );
	$r_d2 = $t_imp( $in_d2 );
	$t_ok( '[13] 判斷不用核准之後文章被發佈：整批中止、摘要沒改（不能繞過核准）', false === $aw_d2 && 'ys_mcp_import_changed' === $t_code( $r_d2 ) && $t_tag . ' 改摘要' !== get_post( $dr2 )->post_excerpt, $t_msg( $r_d2 ) );

	// 核准單：自訂欄位、Rank Math 列出舊值 → 新值。
	YSPostImportPlan::flush();
	$apv = YSPostImportTools::approval_preview( [ 'rows' => [ [ 'import_key' => $t_key( 'k1' ), 'fields' => [ $t_meta => $t_tag . ' 新欄位值' ] ] + ( $t_rm ? [ 'rank_math' => [ 'description' => $t_tag . ' 核准新描述' ] ] : [] ) ], 'on_existing' => 'update' ] );
	$apv_v = is_array( $apv ) ? (string) ( $apv['rows'][0]['value'] ?? '' ) : '';
	$t_ok(
		'[13] 核准單：自訂欄位、Rank Math 列出舊值 → 新值',
		false !== strpos( $apv_v, '「' . $t_tag . ' 欄位值」 → 「' . $t_tag . ' 新欄位值」' ) && ( ! $t_rm || false !== strpos( $apv_v, '「' . $t_tag . ' 新描述」 → 「' . $t_tag . ' 核准新描述」' ) ),
		$t_msg( $apv )
	);
	YSPostImportPlan::flush();

	/* ───── 14 發版前審查：fields 破壞性、核准綁比對結果、中斷留下的半成品 ───── */
	// F-C：fields 會清空有值的欄位、清單項目變少 → 破壞性（沿用 fields-update 的判斷）；Rank Math noindex 不升級。
	$t_ok( '[14] posts-import 宣告了 ys_risk_when', $a_imp && is_callable( $a_imp->get_meta_item( 'ys_risk_when', null ) ) );
	$fc = (int) wp_insert_post( [ 'post_title' => $t_tag . ' 欄位破壞', 'post_status' => 'draft', 'post_type' => 'post', 'meta_input' => [ YSPostImportPlan::KEY_META => $t_key( 'fc' ), $t_meta => $t_tag . ' 有值' ] ] );
	add_post_meta( $fc, $t_list, 'a' );
	add_post_meta( $fc, $t_list, 'b' );
	$rw   = static fn( array $fields ): array => [
		'rows'        => [ [ 'import_key' => $t_key( 'fc' ), 'fields' => $fields ] ],
		'on_existing' => 'update',
	];
	$risk = static function ( array $in ): ?string {
		YSPostImportPlan::flush();
		return YSPostImportTools::risk_when( $in );
	};
	$rk = [
		'clear'   => $risk( $rw( [ $t_meta => '' ] ) ),
		'null'    => $risk( $rw( [ $t_meta => null ] ) ),
		'shorter' => $risk( $rw( [ $t_list => [ 'a' ] ] ) ),
		'change'  => $risk( $rw( [ $t_meta => $t_tag . ' 改值', $t_list => [ 'b', 'a', 'c' ] ] ) ),
		'new'     => $risk( [ 'rows' => [ [ 'import_key' => $t_key( 'fcnew' ), 'title' => $t_tag . ' 新建空欄位', 'fields' => [ $t_meta => '', $t_list => [] ] ] ] ] ),
		'noindex' => $t_rm ? $risk( [ 'rows' => [ [ 'import_key' => $t_key( 'fc' ), 'rank_math' => [ 'robots' => [ 'noindex' ] ] ] ], 'on_existing' => 'update' ] ) : null,
		'skip'    => $risk( [ 'rows' => [ [ 'import_key' => $t_key( 'fc' ), 'fields' => [ $t_meta => '' ] ] ] ] ),
		'invalid' => $risk( [ 'rows' => [ [ 'import_key' => $t_key( 'fc' ), 'fields' => [ $t_meta => '' ], 'status' => 'nope' ] ], 'on_existing' => 'update' ] ),
	];
	$d  = YSAbilityPolicy::RISK_DESTRUCTIVE;
	$t_ok(
		'[14] risk_when：清空（空字串、null）、清單項目變少 → 破壞性；改值、換順序變多、新建、略過、輸入不合格、Rank Math noindex → 不升級',
		[ 'clear' => $d, 'null' => $d, 'shorter' => $d, 'change' => null, 'new' => null, 'noindex' => null, 'skip' => null, 'invalid' => null ] === $rk,
		(string) wp_json_encode( $rk )
	);
	YSPostImportPlan::flush();
	$fp = YSPostImportTools::preview_tool( $rw( [ $t_meta => '', $t_list => [ 'a' ] ] ) );
	YSPostImportPlan::flush();
	$fa = YSPostImportTools::approval_preview( $rw( [ $t_meta => '', $t_list => [ 'a' ] ] ) );
	$t_ok(
		'[14] 預覽工具列出 clears_fields、整批 destructive、要核准；核准單那一列標 danger、警告寫明只有網站管理員能核准',
		true === $fp['valid'] && true === $fp['destructive'] && true === $fp['needs_approval'] && [ $t_meta, $t_list ] === ( $fp['rows'][0]['clears_fields'] ?? null )
			&& is_array( $fa ) && 'danger' === ( $fa['rows'][0]['tone'] ?? '' ) && false !== strpos( (string) wp_json_encode( $fa['warnings'] ?? [], JSON_UNESCAPED_UNICODE ), '只有網站管理員能核准' ),
		$t_msg( $fp ) . ' / ' . $t_msg( $fa )
	);
	YSPostImportPlan::flush();
	$fd = $t_imp( $rw( [ $t_meta => $t_tag . ' 直接改', $t_list => [ 'a', 'b', 'c' ] ] ) );
	$t_ok( '[14] 不清空、不縮短的欄位修改照常寫入', 'ok' === ( $fd['status'] ?? '' ) && $t_tag . ' 直接改' === get_post_meta( $fc, $t_meta, true ) && [ 'a', 'b', 'c' ] === get_post_meta( $fc, $t_list ), $t_msg( $fd ) );

	if ( ! isset( $t_call, $ag_a ) ) {
		$t_skipf( '[14] 端到端（核准綁比對結果）', '[10] 沒有跑（工具沒註冊）' );
	} else {
		YSRequestContext::set( YSAgentRepository::find( $ag_a ), '127.0.0.1' );
		// 授權自動、草稿：清空欄位升成破壞性 → 一定要開核准單，而且只限網站管理員核准。
		$c1  = $t_call( 'ys-mcp/posts-import', $rw( [ $t_meta => '' ] ) );
		$ac1 = $c1['approval_id'] > 0 ? YSApprovalRepository::find( $c1['approval_id'] ) : null;
		$t_ok(
			'[14] 授權自動的草稿：fields 清空欄位 → 開核准單（只限網站管理員）、沒有寫入',
			'approval_required' === $c1['code'] && is_array( $ac1 ) && false !== strpos( (string) $ac1['human_preview'], '"ys_admin_only":true' ) && $t_tag . ' 直接改' === get_post_meta( $fc, $t_meta, true ),
			$c1['code'] . ' ' . $c1['text']
		);

		// F-D：核准「slug x 新建並發佈」→ 先建一篇 slug x 的草稿再重送 → 擋。
		$sx     = $t_tag . '-slugx';
		$args_x = [
			'rows'        => [ [ 'slug' => $sx, 'title' => $t_tag . ' 核准新建', 'content' => '核准時的內文', 'status' => 'publish' ] ],
			'match_by'    => 'slug',
			'on_existing' => 'update',
		];
		$x1 = $t_call( 'ys-mcp/posts-import', $args_x );
		$ax = $x1['approval_id'] > 0 ? YSApprovalRepository::find( $x1['approval_id'] ) : null;
		$sx_state = is_array( $ax ) ? YSApprovalPreview::tool_state( (string) $ax['human_preview'] ) : null;
		$t_ok( '[14] 核准單記下每列比對結果（新建＝c），核准單上不顯示', 'approval_required' === $x1['code'] && [ 'c' ] === ( $sx_state['fp'] ?? null ) && is_array( $ax ) && false === strpos( (string) wp_json_encode( YSApprovalPreview::decode( (string) $ax['human_preview'] ) ), '"fp"' ), $x1['code'] . ' ' . $x1['text'] );
		if ( $x1['approval_id'] > 0 ) {
			YSApprovalRepository::approve( $x1['approval_id'], $t_admin, 24 );
			$pre = (int) wp_insert_post( [ 'post_title' => $t_tag . ' 搶先草稿', 'post_name' => $sx, 'post_status' => 'draft', 'post_type' => 'post', 'post_content' => '搶先的內文' ] );
			$x2  = $t_call( 'ys-mcp/posts-import', $args_x + [ '_ys_approval_id' => $x1['approval_id'] ] );
			clean_post_cache( $pre );
			$t_ok(
				'[14] 核准「slug x 新建並發佈」後先建 slug x 草稿再重送：整批中止（ys_mcp_import_approval_changed）、草稿沒被改也沒發佈、提示重新預覽',
				true === $x2['error'] && YSPostImportApproval::CODE === $x2['code'] && 'draft' === get_post_status( $pre ) && '搶先的內文' === get_post( $pre )->post_content && false !== strpos( $x2['text'], '重新預覽' ) && false !== strpos( $x2['text'], '#' . $pre ),
				$x2['code'] . ' ' . $x2['text']
			);
		}

		// 更新已發佈的文章：核准後沒變 → 照做；核准後那篇被改 → 擋。
		$p_live = $t_post( $t_key( 'e2' ) );
		if ( $p_live instanceof \WP_Post ) {
			$args_u = [ 'rows' => [ [ 'import_key' => $t_key( 'e2' ), 'excerpt' => $t_tag . ' 核准後改摘要' ] ], 'on_existing' => 'update' ];
			$u1     = $t_call( 'ys-mcp/posts-import', $args_u );
			if ( $u1['approval_id'] > 0 ) {
				YSApprovalRepository::approve( $u1['approval_id'], $t_admin, 24 );
				$u2 = $t_call( 'ys-mcp/posts-import', $args_u + [ '_ys_approval_id' => $u1['approval_id'] ] );
				clean_post_cache( $p_live->ID );
				$t_ok( '[14] 核准更新已發佈的文章、之後沒變：照做', false === $u2['error'] && $t_tag . ' 核准後改摘要' === get_post( $p_live->ID )->post_excerpt, $u2['code'] . ' ' . $u2['text'] );
			} else {
				$t_ok( '[14] 核准更新已發佈的文章：開核准單', false, $u1['code'] . ' ' . $u1['text'] );
			}
			$args_v = [ 'rows' => [ [ 'import_key' => $t_key( 'e2' ), 'excerpt' => $t_tag . ' 第二次改摘要' ] ], 'on_existing' => 'update' ];
			$v1     = $t_call( 'ys-mcp/posts-import', $args_v );
			if ( $v1['approval_id'] > 0 ) {
				YSApprovalRepository::approve( $v1['approval_id'], $t_admin, 24 );
				// 同一秒內改標題（修改時間可能一樣，靠內容 hash 比出來）。
				wp_update_post( [ 'ID' => $p_live->ID, 'post_title' => $t_tag . ' 核准後被改標題' ] );
				$v2 = $t_call( 'ys-mcp/posts-import', $args_v + [ '_ys_approval_id' => $v1['approval_id'] ] );
				clean_post_cache( $p_live->ID );
				$t_ok( '[14] 核准之後要更新的那篇被改過：整批中止、摘要沒改', true === $v2['error'] && YSPostImportApproval::CODE === $v2['code'] && $t_tag . ' 核准後改摘要' === get_post( $p_live->ID )->post_excerpt, $v2['code'] . ' ' . $v2['text'] );
			} else {
				$t_ok( '[14] 第二次更新已發佈的文章：開核准單', false, $v1['code'] . ' ' . $v1['text'] );
			}
			// 核准單沒有記下比對結果（例：預覽產生失敗）→ 擋。
			$args_m = [ 'rows' => [ [ 'import_key' => $t_key( 'e2' ), 'excerpt' => $t_tag . ' 第三次改摘要' ] ], 'on_existing' => 'update' ];
			$m1     = $t_call( 'ys-mcp/posts-import', $args_m );
			if ( $m1['approval_id'] > 0 ) {
				$row_m = YSApprovalRepository::find( $m1['approval_id'] );
				$raw_m = json_decode( (string) ( $row_m['human_preview'] ?? '' ), true );
				unset( $raw_m[ YSApprovalPreview::STATE_KEY ] );
				$wpdb->update( YSTableMaker::table( 'approvals' ), [ 'human_preview' => (string) wp_json_encode( $raw_m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ], [ 'id' => $m1['approval_id'] ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB
				YSApprovalRepository::approve( $m1['approval_id'], $t_admin, 24 );
				$m2 = $t_call( 'ys-mcp/posts-import', $args_m + [ '_ys_approval_id' => $m1['approval_id'] ] );
				clean_post_cache( $p_live->ID );
				$t_ok( '[14] 核准單沒有記下比對結果：整批中止、摘要沒改', true === $m2['error'] && YSPostImportApproval::CODE === $m2['code'] && false !== strpos( $m2['text'], '沒有記下' ) && $t_tag . ' 第三次改摘要' !== get_post( $p_live->ID )->post_excerpt, $m2['code'] . ' ' . $m2['text'] );
			} else {
				$t_ok( '[14] 第三次更新已發佈的文章：開核准單', false, $m1['code'] . ' ' . $m1['text'] );
			}

			// 複審 F-D 小缺口：核准之後只改了欄位的值（修改時間、標題內文都沒動）→ 擋，欄位不被覆寫。
			$mod_of = static fn( int $id ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_modified_gmt FROM {$wpdb->posts} WHERE ID = %d", $id ) ); // phpcs:ignore WordPress.DB
			update_post_meta( $p_live->ID, $t_meta, $t_tag . ' 核准前欄位' );
			$args_g = [ 'rows' => [ [ 'import_key' => $t_key( 'e2' ), 'fields' => [ $t_meta => $t_tag . ' 核准後欄位' ] ] ], 'on_existing' => 'update' ];
			$g1     = $t_call( 'ys-mcp/posts-import', $args_g );
			if ( $g1['approval_id'] > 0 ) {
				$ag1     = YSApprovalRepository::find( $g1['approval_id'] );
				$g_state = is_array( $ag1 ) ? YSApprovalPreview::tool_state( (string) $ag1['human_preview'] ) : null;
				YSApprovalRepository::approve( $g1['approval_id'], $t_admin, 24 );
				$mod_g = $mod_of( $p_live->ID );
				update_post_meta( $p_live->ID, $t_meta, $t_tag . ' 別人改的欄位' );
				$g2 = $t_call( 'ys-mcp/posts-import', $args_g + [ '_ys_approval_id' => $g1['approval_id'] ] );
				clean_post_cache( $p_live->ID );
				$t_ok(
					'[14] 核准單記下每列的現值雜湊；核准之後只改了自訂欄位的值（修改時間沒動）：整批中止、欄位沒被覆寫、提示重新預覽',
					is_array( $g_state['x'][0] ?? null ) && '' !== (string) ( $g_state['x'][0]['s'] ?? '' ) && [] === ( $g_state['x'][0]['d'] ?? null )
						&& true === $g2['error'] && YSPostImportApproval::CODE === $g2['code'] && false !== strpos( $g2['text'], '自訂欄位在核准之後被改過' ) && false !== strpos( $g2['text'], '重新預覽' )
						&& $t_tag . ' 別人改的欄位' === get_post_meta( $p_live->ID, $t_meta, true ) && $mod_g === $mod_of( $p_live->ID ),
					$g2['code'] . ' ' . $g2['text'] . ' ' . wp_json_encode( $g_state['x'] ?? null )
				);
			} else {
				$t_ok( '[14] 核准更新欄位：開核准單', false, $g1['code'] . ' ' . $g1['text'] );
			}

			// 核准時不是破壞性（清單從空變一項），核准之後有人把清單加到兩項 → 現在會縮短：整批中止，清單不動。
			delete_post_meta( $p_live->ID, $t_list );
			$args_h = [ 'rows' => [ [ 'import_key' => $t_key( 'e2' ), 'fields' => [ $t_list => [ 'a' ] ] ] ], 'on_existing' => 'update' ];
			$h1     = $t_call( 'ys-mcp/posts-import', $args_h );
			$ah1    = $h1['approval_id'] > 0 ? YSApprovalRepository::find( $h1['approval_id'] ) : null;
			if ( is_array( $ah1 ) ) {
				YSApprovalRepository::approve( $h1['approval_id'], $t_admin, 24 );
				add_post_meta( $p_live->ID, $t_list, 'a' );
				add_post_meta( $p_live->ID, $t_list, 'b' );
				$h2 = $t_call( 'ys-mcp/posts-import', $args_h + [ '_ys_approval_id' => $h1['approval_id'] ] );
				clean_post_cache( $p_live->ID );
				$t_ok(
					'[14] 核准時不是破壞性、核准之後變成會縮短清單：整批中止（核准時不會清空，現在會清空或縮短）、清單沒被縮短',
					false === strpos( (string) $ah1['human_preview'], '"ys_admin_only":true' )
						&& true === $h2['error'] && YSPostImportApproval::CODE === $h2['code'] && false !== strpos( $h2['text'], '現在會清空或縮短 ' . $t_list ) && false !== strpos( $h2['text'], '重新預覽' )
						&& [ 'a', 'b' ] === get_post_meta( $p_live->ID, $t_list ),
					$h2['code'] . ' ' . $h2['text']
				);
			} else {
				$t_ok( '[14] 核准更新清單欄位：開核准單', false, $h1['code'] . ' ' . $h1['text'] );
			}
		} else {
			$t_skipf( '[14] 更新已發佈的文章（核准綁比對結果）', '[10] 的已發佈文章不在' );
		}
		YSRequestContext::clear();
	}
	$t_ok( '[14] 沒有經核准執行（直接呼叫）不比對核准單', 0 === YSPostImportApproval::approval_id() && true === YSPostImportApproval::check( YSPostImportPlan::build( $rw( [ $t_meta => 'x' ] ) ) ) );
	YSPostImportPlan::flush();

	// 中斷留下的半成品：新建時帶簽過的標記、發佈時還在、整列寫完才拿掉；這一批的工作紀錄也刪掉。
	$mark_on1 = isset( $mine[0] ) ? YSPostImportPartial::parse( (string) $mine[0]['part'] ) : null;
	$t_ok(
		'[14] 新建的列：建立當下就帶簽過的半成品標記、發佈當下還在、整列寫完才拿掉，這一批的工作紀錄也刪掉',
		isset( $pub[0] ) && null !== $mark_on1 && 'post' === $mark_on1['type'] && $mine[0]['part'] === $pub[0]['part'] && $on1 && '' === YSPostImportPartial::value_of( $on1->ID ) && null === YSImportJobs::get( $mark_on1['job'] ),
		(string) wp_json_encode( $mine, JSON_UNESCAPED_UNICODE )
	);
	$t_ok(
		'[14] 標記格式：沒簽章、簽章不對、改了任何一段都解不出來',
		null === YSPostImportPartial::parse( 'p:test:0' ) && null === YSPostImportPartial::parse( YSPostImportPartial::VERSION . '|imp_aaaaaaaaaaaa|0|post|' . str_repeat( 'a', 32 ) )
			&& null === YSPostImportPartial::parse( str_replace( '|post|', '|page|', YSPostImportPartial::make( 'imp_aaaaaaaaaaaa', 0, 'post' ) ) )
			&& null === YSPostImportPartial::parse( str_replace( '|0|', '|1|', YSPostImportPartial::make( 'imp_aaaaaaaaaaaa', 0, 'post' ) ) )
			&& [ 'job' => 'imp_aaaaaaaaaaaa', 'index' => 0, 'type' => 'post' ] === YSPostImportPartial::parse( YSPostImportPartial::make( 'imp_aaaaaaaaaaaa', 0, 'post' ) )
	);

	// 這一批的工作紀錄（只看 posts-import 建的）。
	$t_pjobs = static fn(): array => array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM ' . YSImportJobs::table() . " WHERE part = '' AND part_value LIKE %s", '%' . $wpdb->esc_like( '"source":"posts-import"' ) . '%' ) ) ); // phpcs:ignore WordPress.DB
	$jobs0   = $t_pjobs();
	// 模擬中斷：用類別自己的函式做出簽過的標記與認領（等於匯入寫到一半）。
	$sim  = static function ( string $title, string $status, string $type, string $key, int $index, string $job ) use ( $t_tag ): int {
		$meta = [ YSPostImportPartial::META => YSPostImportPartial::make( $job, $index, $type ) ];
		if ( '' !== $key ) {
			$meta[ YSPostImportPlan::KEY_META ] = $key;
		}
		$id = (int) wp_insert_post( [ 'post_title' => $t_tag . ' ' . $title, 'post_status' => $status, 'post_type' => $type, 'meta_input' => $meta ] );
		YSPostImportPartial::claim( $job, $index, $id );
		return $id;
	};
	$job  = YSPostImportPartial::start();
	$half  = $sim( '中斷半成品', 'draft', 'post', $t_key( 'half' ), 0, $job );
	$halfl = $sim( '中斷但已發佈', 'publish', 'post', $t_key( 'half2' ), 1, $job );
	// 偽造、核對不過的標記（複審 D）：沒簽章的舊格式、工作紀錄不在、中斷之後被改過、抄別篇的有效標記、全形變形的 meta key。
	$draft   = static fn( string $title, string $key, array $meta ): int => (int) wp_insert_post( [ 'post_title' => $t_tag . ' ' . $title, 'post_status' => 'draft', 'post_type' => 'post', 'meta_input' => [ YSPostImportPlan::KEY_META => $key ] + $meta ] );
	$f_raw   = $draft( '偽造標記', $t_key( 'f1' ), [ YSPostImportPartial::META => 'p:test:0' ] );
	$f_nojob = $draft( '工作不在', $t_key( 'f2' ), [ YSPostImportPartial::META => YSPostImportPartial::make( 'imp_' . str_repeat( 'z', 12 ), 0, 'post' ) ] );
	$job3    = YSPostImportPartial::start();
	$f_late  = $sim( '中斷之後被改過', 'draft', 'post', $t_key( 'f3' ), 0, $job3 );
	$later   = gmdate( 'Y-m-d H:i:s', time() + 600 );
	$wpdb->update( $wpdb->posts, [ 'post_modified_gmt' => $later, 'post_modified' => get_date_from_gmt( $later ) ], [ 'ID' => $f_late ], [ '%s', '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	clean_post_cache( $f_late );
	$f_copy  = $draft( '抄來的標記', $t_key( 'f5' ), [ YSPostImportPartial::META => YSPostImportPartial::value_of( $half ) ] );
	$variant = '_ｙs_mcp_post_import_partial';
	$f_var   = $draft( '全形變形鍵', $t_key( 'f4' ), [] );
	$wpdb->insert( $wpdb->postmeta, [ 'post_id' => $f_var, 'meta_key' => $variant, 'meta_value' => YSPostImportPartial::make( $job, 7, 'post' ) ], [ '%d', '%s', '%s' ] ); // phpcs:ignore WordPress.DB
	YSPostImportPartial::claim( $job, 7, $f_var ); // 連簽章、認領都對，變形的鍵也不算。
	wp_cache_delete( $f_var, 'post_meta' );
	$ci_same = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $f_var, YSPostImportPartial::META ) ); // phpcs:ignore WordPress.DB
	$f_page  = $sim( '別的類型半成品', 'draft', 'page', '', 2, $job );
	$why     = [
		'raw'   => YSPostImportPartial::verify( $f_raw ),
		'nojob' => YSPostImportPartial::verify( $f_nojob ),
		'late'  => YSPostImportPartial::verify( $f_late ),
		'copy'  => YSPostImportPartial::verify( $f_copy ),
		'var'   => YSPostImportPartial::verify( $f_var ),
		'half'  => YSPostImportPartial::verify( $half ),
	];
	$t_ok(
		'[14] 核對：只有簽章、認領、建立與修改時間都對的才算半成品；偽造、工作不在、中斷後被改過、抄來的、變形的鍵都不算',
		[ 'raw' => '標記格式或簽章不對', 'nojob' => '工作紀錄不在', 'late' => '中斷之後被改過', 'copy' => '工作沒有認領這一篇', 'var' => '標記格式或簽章不對', 'half' => '' ] === $why
			&& YSPostImportPartial::is_partial( $half ) && ! YSPostImportPartial::is_partial( $halfl ) && ! YSPostImportPartial::is_partial( $f_raw ) && ! YSPostImportPartial::is_partial( $f_var ) && ! YSPostImportPartial::is_partial( $f_copy ),
		(string) wp_json_encode( $why, JSON_UNESCAPED_UNICODE ) . ' 資料庫把全形鍵當成同一個鍵：' . $ci_same
	);
	$in_h = [
		'rows' => [
			[ 'import_key' => $t_key( 'half' ), 'title' => $t_tag . ' 中斷後重送' ],
			[ 'import_key' => $t_key( 'half2' ), 'title' => $t_tag . ' 中斷但已發佈' ],
			[ 'import_key' => $t_key( 'f1' ), 'title' => 'x' ],
			[ 'import_key' => $t_key( 'f2' ), 'title' => 'x' ],
			[ 'import_key' => $t_key( 'f3' ), 'title' => 'x' ],
			[ 'import_key' => $t_key( 'f4' ), 'title' => 'x' ],
			[ 'import_key' => $t_key( 'f5' ), 'title' => 'x' ],
		],
	];
	YSPostImportPlan::flush();
	$hp      = YSPostImportTools::preview_tool( $in_h );
	$hp_acts = array_map( static fn( $r ) => (string) ( $r['action'] ?? '' ) . '#' . (int) ( $r['post_id'] ?? 0 ), (array) ( $hp['rows'] ?? [] ) );
	$t_ok(
		'[14] 預覽：核對通過的草稿當成不存在（新建）；已發佈的、偽造或核對不過的標記照常對到原文章（略過，不會重複新建）',
		[ 'create#0', 'skip#' . $halfl, 'skip#' . $f_raw, 'skip#' . $f_nojob, 'skip#' . $f_late, 'skip#' . $f_var, 'skip#' . $f_copy ] === $hp_acts,
		$t_msg( $hp ) . ' ' . implode( ',', $hp_acts )
	);
	YSPostImportPlan::flush();
	$hr   = $t_imp( $in_h );
	$hnew = $t_post( $t_key( 'half' ) );
	foreach ( [ $half, $halfl, $f_raw, $f_nojob, $f_late, $f_var, $f_copy, $f_page ] as $one ) {
		clean_post_cache( $one );
	}
	$untouched = static fn( int $id, string $title ): bool => 'draft' === get_post_status( $id ) && $t_tag . ' ' . $title === get_post( $id )->post_title && '' === YSPostImportPartial::value_of( $id );
	$t_ok(
		'[14] 執行：核對通過的半成品移到垃圾桶（不是永久刪除）、重新建立一篇；已發佈的只拿掉標記',
		'ok' === ( $hr['status'] ?? '' ) && 'created' === ( $hr['results'][0]['status'] ?? '' ) && 'skipped' === ( $hr['results'][1]['status'] ?? '' )
			&& 'trash' === get_post_status( $half ) && '' === YSPostImportPartial::value_of( $half ) && [ $half ] === ( $hr['cleaned_partial'] ?? null ) && false !== strpos( (string) $hr['message'], '垃圾桶' )
			&& $hnew && $hnew->ID !== $half && '' === YSPostImportPartial::value_of( $hnew->ID )
			&& 'publish' === get_post_status( $halfl ) && '' === YSPostImportPartial::value_of( $halfl ),
		$t_msg( $hr )
	);
	$t_ok(
		'[14] 執行：偽造、工作不在、中斷後被改過、抄來的標記只拿掉標記，文章不動（不進垃圾桶、標題不變）；結果說明有幾篇只拿掉標記',
		$untouched( $f_raw, '偽造標記' ) && $untouched( $f_nojob, '工作不在' ) && $untouched( $f_late, '中斷之後被改過' ) && $untouched( $f_copy, '抄來的標記' )
			&& [ 'skipped', 'skipped', 'skipped', 'skipped', 'skipped' ] === array_column( array_slice( (array) ( $hr['results'] ?? [] ), 2 ), 'status' )
			&& false !== strpos( (string) $hr['message'], '5 篇帶著半成品標記' ), // 已發佈的 1 篇＋核對不過的 4 篇。
		$t_msg( $hr )
	);
	$var_left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND BINARY meta_key = %s", $f_var, $variant ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[14] 全形變形的 meta key：不認、不刪、文章不動', 'draft' === get_post_status( $f_var ) && 1 === $var_left, "var_left={$var_left} ci_same={$ci_same}" );
	$t_ok( '[14] 只清這次匯入的文章類型：別的類型（頁面）的半成品不動', 'draft' === get_post_status( $f_page ) && '' !== YSPostImportPartial::value_of( $f_page ) );
	$pg_clean = YSPostImportPartial::clean( [ 'page' ] );
	clean_post_cache( $f_page );
	$t_ok( '[14] 匯入頁面時才清頁面的半成品（移到垃圾桶）', [ $f_page ] === $pg_clean['trashed'] && 'trash' === get_post_status( $f_page ), (string) wp_json_encode( $pg_clean ) );
	if ( post_type_exists( 'product' ) ) {
		// 商品這類交易資料：就算標記、簽章、認領都對也不算（posts-import 不能寫的類型），只拿掉標記。
		$f_prod   = $sim( '商品草稿', 'draft', 'product', '', 3, $job );
		$why_prod = YSPostImportPartial::verify( $f_prod );
		$pr_clean = YSPostImportPartial::clean( [ 'product' ] );
		clean_post_cache( $f_prod );
		$t_ok( '[14] 商品草稿帶著有效標記也不會被移到垃圾桶（類型不對，只拿掉標記）', '文章類型不對' === $why_prod && [] === $pr_clean['trashed'] && [ $f_prod ] === $pr_clean['kept'] && 'draft' === get_post_status( $f_prod ) && '' === YSPostImportPartial::value_of( $f_prod ), $why_prod . ' ' . wp_json_encode( $pr_clean ) );
	} else {
		$t_skipf( '[14] 商品草稿帶著有效標記', '這個站沒有商品類型' );
	}
	// 變形鍵那篇的認領只能自己拿掉（清理認不出變形的鍵）；拿掉後工作紀錄沒有認領就刪。
	YSPostImportPartial::release( $job, 7 );
	YSPostImportPartial::finish( $job );
	$jobs_left = array_values( array_diff( $t_pjobs(), $jobs0 ) );
	$t_ok( '[14] 匯入與清理結束後，這次建的工作紀錄都刪掉了（沒有留下認領）', [] === $jobs_left && null === YSImportJobs::get( $job ) && null === YSImportJobs::get( $job3 ), (string) wp_json_encode( $jobs_left ) );
	foreach ( $jobs_left as $jl ) {
		YSImportJobs::delete( $jl );
	}
	$t_ok( '[14] 解除安裝會清文章匯入的半成品標記', in_array( YSPostImportPartial::META, YSImportUninstall::RUNTIME_META, true ) );
	$left_part = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE BINARY meta_key = %s", YSPostImportPartial::META ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[14] 跑完之後站上沒有留下半成品標記（失敗還原、時間用完的列也沒有）', 0 === $left_part, (string) $left_part );
	YSPostImportPlan::flush();
} catch ( \Throwable $e ) {
	$t_ok( '[例外] ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	/* ───── 清理 ───── */
	if ( class_exists( YSRequestContext::class ) ) {
		YSRequestContext::clear();
	}
	wp_set_current_user( $t_admin );
	foreach ( $t_filters as $f ) {
		remove_filter( $f[0], $f[1], $f[2] );
	}
	$like = $wpdb->esc_like( $t_tag ) . '%';
	// 文章（匯入鍵或標題帶 tag 的，任何類型與狀態；修訂版跟著刪）。
	$ids = array_map(
		'intval',
		array_merge(
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", YSPostImportPlan::KEY_META, $like ) ), // phpcs:ignore WordPress.DB
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s AND post_type NOT IN ('revision','attachment')", $like ) ) // phpcs:ignore WordPress.DB
		)
	);
	foreach ( array_unique( $ids ) as $id ) {
		wp_delete_post( $id, true );
	}
	// 附件（來源網址帶 tag 的）。
	$atts = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", YSPostImportMedia::SOURCE_META, '%' . $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	foreach ( $atts as $id ) {
		wp_delete_attachment( (int) $id, true );
	}
	// 分類項目（名稱帶 tag 的，子先刪）。
	foreach ( [ 'category', 'post_tag', $t_tax ] as $tax ) {
		$terms = get_terms(
			[
				'taxonomy'   => $tax,
				'hide_empty' => false,
				'name__like' => $t_tag,
			]
		);
		if ( is_array( $terms ) ) {
			usort( $terms, static fn( $a, $b ) => (int) $b->parent <=> (int) $a->parent );
			foreach ( $terms as $term ) {
				wp_delete_term( (int) $term->term_id, $tax );
			}
		}
	}
	// 階層式分類法的子項快取（WordPress 刪分類時會馬上重建這個 option，所以分類刪完再刪）。
	delete_option( $t_tax . '_children' );
	// 代理、核准單、稽核。
	foreach ( $t_agents as $ag ) {
		$row = YSAgentRepository::find( $ag );
		if ( is_array( $row ) && 0 === strpos( (string) $row['name'], $t_tag ) ) {
			YSAgentRepository::revoke( $ag );
			YSAgentRepository::delete( $ag );
		}
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $ag ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $ag ], [ '%d' ] ); // phpcs:ignore WordPress.DB
	}
	// 帳號。
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $t_users as $uid ) {
		$u = get_userdata( $uid );
		if ( $u && 0 === strpos( $u->user_login, $t_tag ) ) {
			wp_delete_user( $uid );
		}
	}
	// 存取政策：照原始列放回（刪帳號時外掛也會拿掉他的個人設定，這裡再整列放回）。
	if ( is_array( $t_policy_row ) ) {
		$wpdb->replace( $t_settings, $t_policy_row ); // phpcs:ignore WordPress.DB
	} else {
		$wpdb->delete( $t_settings, [ 'setting_key' => 'access_policy' ], [ '%s' ] ); // phpcs:ignore WordPress.DB
	}
	YSSettings::flush_cache();
	YSAccessPolicy::flush();
	$t_policy_back = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t_settings} WHERE setting_key = %s", 'access_policy' ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] 存取政策照原始列放回', $t_policy_back === $t_policy_row, wp_json_encode( [ $t_policy_row, $t_policy_back ] ) );
	// 讀回：沒有殘留。
	$left_posts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s OR post_name LIKE %s", $like, $wpdb->esc_like( $t_tag ) . '%' ) ) // phpcs:ignore WordPress.DB
		+ (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE ( meta_key = %s AND meta_value LIKE %s ) OR ( meta_key = %s AND meta_value LIKE %s )", YSPostImportPlan::KEY_META, $like, YSPostImportMedia::SOURCE_META, '%' . $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$left_terms = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE name LIKE %s OR slug LIKE %s", '%' . $wpdb->esc_like( $t_tag ) . '%', '%' . $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$left_users = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE %s", $like ) ); // phpcs:ignore WordPress.DB
	$left_agent = 0;
	foreach ( $t_agents as $ag ) {
		$left_agent += null === YSAgentRepository::find( $ag ) ? 0 : 1;
		$left_agent += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $ag ) ); // phpcs:ignore WordPress.DB
		$left_agent += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $ag ) ); // phpcs:ignore WordPress.DB
	}
	// options：ysmcp03 開頭的都算（含分類法子項快取 ysmcp03_140p_tax_children）。
	$left_opts = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ysmcp03' ) . '%' ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] options 沒有 ysmcp03 開頭的殘留', [] === $left_opts, wp_json_encode( $left_opts ) );
	$t_ok( '[清理] 測試文章、附件、分類、帳號、代理、核准單、稽核都刪掉，沒有殘留', 0 === $left_posts && 0 === $left_terms && 0 === $left_users && 0 === $left_agent, "posts={$left_posts} terms={$left_terms} users={$left_users} agents={$left_agent}" );
	echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
	if ( $t_fail > 0 ) {
		exit( 1 );
	}
}
