<?php
/**
 * YS MCP 1.3.0 自我測試（W3）：Rank Math 轉址、404 監控、即時索引（IndexNow）。
 *
 * 用法（DEV，要裝並啟用 Rank Math，Redirections 與 404 Monitor 模組開著）：
 * wp eval-file <外掛目錄>/tests/selftest-130c.php --user=<管理員>
 *
 * 涵蓋（編號＝測項分組）：
 * 0 資料表：表不存在時工具回 ys_mcp_rm_table_missing；用 Rank Math 自己的 Installer::create_tables 建表（建了就保留）。
 * 1 註冊：轉址五支、404 兩支有註冊（風險、權限、核准設定）；即時索引模組關著時 indexnow-submit 不註冊；模組開關決定工具包有沒有這些工具。
 * 2 新增與驗證：301／302／307／410／451、regex（\d 與 $1）、外部目標、停用、不分大小寫、多來源、contains；
 *   每條拒絕（來源、比對方式、regex 語法／@／效能／<>、類型、狀態、目標、迴圈、兩段迴圈、重複、首頁）與警告、核准條件。
 * 3 前台：wp_remote_get 打 DEV 自己（不跟隨轉址），每種轉址回對應狀態碼與 Location；停用的不轉。
 * 4 修改：hash 樂觀鎖、沒改欄位、改狀態、改 410 清掉目標、沿用來源（regex、contains）、整組換來源、讀回不一致會還原（新增與修改）。
 * 5 刪除：移到垃圾桶（前台變 404）、救回、永久刪除、已在垃圾桶要 permanent。
 * 6 404：前台打不存在的網址會被記、次數累計（簡易模式）、列表排序與搜尋、from_404_id 建轉址（紀錄保留、列表標出轉址、前台轉走）、刪除與核准、權限。
 * 7 即時索引：模組在這個程序裡暫時當作開著（pre_option filter，不寫資料庫）；網址驗證、金鑰沒設定、正常送出（攔截 HTTP 驗 payload，不真的送）、
 *   輸出不含金鑰與 keyLocation、失敗、權限；結束時 Rank Math 的送出紀錄 option 還原並讀回。
 * 8 端到端（YSToolCaller）：exact 新增直接執行；regex 新增、刪除、清空 404 一律開核准單、沒有執行。
 *
 * 對外 HTTP 一律擋（pre_http_request），只放行打本站。自建資料一律 ysmcp03- 前綴，結束時讀回後刪除。
 * 每項印 PASS／FAIL／SKIP；有 FAIL 以 1 結束。
 *
 * @package YangSheep\MCP
 */

defined( 'ABSPATH' ) || exit;

use YangSheep\MCP\Agents\YSAgentRepository;
use YangSheep\MCP\Agents\YSGrantRepository;
use YangSheep\MCP\Auth\YSRequestContext;
use YangSheep\MCP\Database\YSTableMaker;
use YangSheep\MCP\Server\YSToolCaller;
use YangSheep\MCP\Tools\RankMath\YSRankMath404Tools;
use YangSheep\MCP\Tools\RankMath\YSRankMathIndexNowTools;
use YangSheep\MCP\Tools\RankMath\YSRankMathPack;
use YangSheep\MCP\Tools\RankMath\YSRankMathRedirectTools;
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
$t_code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : ( is_array( $r ) ? 'array' : ( true === $r ? 'true' : (string) $r ) );
$t_msg  = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() . '：' . $r->get_error_message() : (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$t_has  = static fn( string $n ): bool => function_exists( 'wp_has_ability' ) ? wp_has_ability( $n ) : false;

if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) {
	echo "FAIL 要帶 --user=<管理員>\n";
	exit( 1 );
}
if ( ! defined( 'RANK_MATH_VERSION' ) || ! class_exists( '\RankMath\Redirections\DB' ) || ! class_exists( '\RankMath\Monitor\DB' ) ) {
	echo "FAIL 要先啟用 Rank Math\n";
	exit( 1 );
}
$t_modules_raw = get_option( 'rank_math_modules' );
if ( ! YSRankMathPack::module_active( 'redirections' ) || ! YSRankMathPack::module_active( '404-monitor' ) ) {
	echo "FAIL 這個測具要 Rank Math 的 Redirections 與 404 Monitor 模組開著（前台轉址與 404 紀錄要靠它們；測具不改模組清單）\n";
	exit( 1 );
}

global $wpdb;
$t_tag      = 'ysmcp03-130c-' . bin2hex( random_bytes( 3 ) ); // 只有 0-9a-f：下面拿「contains q」試範圍很廣的來源，標籤裡有 q 會先被當成轉址迴圈。
$t_r        = YSRankMathRedirectTools::class;
$t_ii_raw   = get_option( 'rank-math-options-instant-indexing' );
$t_log_raw  = get_option( 'rank_math_indexnow_log', '__ysmcp03_none__' );
$t_ii_boot  = YSRankMathPack::module_active( 'instant-indexing' );
$t_dest     = home_url( '/' . $t_tag . '-dest/' );
$t_p        = static fn( string $s ): string => '/' . $t_tag . '-' . $s;
$t_posts    = [];
$t_agent    = 0;
$t_filters  = [];
$t_add      = static function ( string $hook, callable $fn, int $prio = 10, int $args = 1 ) use ( &$t_filters ): void {
	add_filter( $hook, $fn, $prio, $args );
	$t_filters[] = [ $hook, $fn, $prio ];
};
$t_remove   = static function ( string $hook, callable $fn, int $prio = 10 ) use ( &$t_filters ): void {
	remove_filter( $hook, $fn, $prio );
	foreach ( $t_filters as $i => $f ) {
		if ( $f[0] === $hook && $f[1] === $fn ) {
			unset( $t_filters[ $i ] );
		}
	}
};
$t_deny     = static function ( array $caps ): callable {
	return static function ( $allcaps ) use ( $caps ) {
		foreach ( $caps as $c ) {
			$allcaps[ $c ] = false;
		}
		return $allcaps;
	};
};

// 對外 HTTP 一律擋：本站放行（前台測試）；IndexNow 記錄後回假回應；其他回錯誤。
$t_http_log  = [];
$t_http_code = 200;
$t_http      = static function ( $pre, $args, $url ) use ( &$t_http_log, &$t_http_code ) {
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	$mine = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	if ( '' !== $host && $host === $mine ) {
		return $pre;
	}
	if ( 'api.indexnow.org' === $host ) {
		$t_http_log[] = [
			'url'    => (string) $url,
			'method' => (string) ( $args['method'] ?? '' ),
			'body'   => (string) ( $args['body'] ?? '' ),
		];
		return [
			'headers'  => [],
			'body'     => '',
			'response' => [
				'code'    => $t_http_code,
				'message' => 200 === $t_http_code ? 'OK' : '',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}
	return new \WP_Error( 'ysmcp03_blocked', '測具擋掉對外連線：' . $host );
};
$t_add( 'pre_http_request', $t_http, PHP_INT_MAX, 3 );

// 前台抓取（不跟隨轉址；加亂數查詢字串避開快取，Location 比對時去掉查詢字串）。
$t_fetch = static function ( string $path ): array {
	$url = add_query_arg( 'ysmcp03', strtolower( wp_generate_password( 6, false, false ) ), home_url( $path ) );
	$res = wp_remote_get(
		$url,
		[
			'timeout'     => 20,
			'sslverify'   => false,
			'redirection' => 0,
		]
	);
	if ( is_wp_error( $res ) ) {
		return [
			'code'     => 0,
			'location' => '',
			'raw'      => $res->get_error_message(),
		];
	}
	$loc = (string) wp_remote_retrieve_header( $res, 'location' );
	return [
		'code'     => (int) wp_remote_retrieve_response_code( $res ),
		'location' => explode( '?', $loc, 2 )[0],
		'raw'      => $loc,
	];
};
$t_front = static fn( array $f ): string => $f['code'] . ' ' . $f['raw'];

$t_post    = (int) wp_insert_post(
	[
		'post_title'   => $t_tag . ' 目標',
		'post_name'    => $t_tag . '-target',
		'post_content' => '<p>ysmcp03 測試內容</p>',
		'post_status'  => 'publish',
		'post_type'    => 'post',
	]
);
$t_posts[] = $t_post;

$t_ids = [];
try {
	/* ───── 0 資料表 ───── */
	$t_tables  = [ 'rank_math_redirections', 'rank_math_redirections_cache', 'rank_math_404_logs' ];
	$t_missing = array_values( array_filter( $t_tables, static fn( string $t ): bool => ! \RankMath\Helpers\DB::check_table_exists( $t ) ) );
	if ( [] !== $t_missing ) {
		if ( in_array( 'rank_math_redirections', $t_missing, true ) ) {
			$t_ok( '[0] 轉址資料表不存在：list 回 ys_mcp_rm_table_missing', 'ys_mcp_rm_table_missing' === $t_code( YSRankMathRedirectTools::list_items( [] ) ) );
		}
		if ( in_array( 'rank_math_404_logs', $t_missing, true ) ) {
			$t_ok( '[0] 404 資料表不存在：404-list 回 ys_mcp_rm_table_missing', 'ys_mcp_rm_table_missing' === $t_code( YSRankMath404Tools::list_items( [] ) ) );
		}
		\RankMath\Installer::create_tables( [ 'redirections', '404-monitor' ] );
		$t_still = array_values( array_filter( $t_tables, static fn( string $t ): bool => ! \RankMath\Helpers\DB::check_table_exists( $t ) ) );
		$t_ok( '[0] 用 Rank Math 的 Installer::create_tables 建好表（' . implode( '、', $t_missing ) . '；測具建的、保留）', [] === $t_still, implode( ',', $t_still ) );
		if ( [] !== $t_still ) {
			throw new \RuntimeException( '資料表建不起來，後面無法測。' );
		}
	} else {
		$t_skipf( '[0] 表不存在的錯誤訊息', '三張表在 DEV 已經存在' );
	}
	$t_ok( '[0] 建表後 list 可用', is_array( YSRankMathRedirectTools::list_items( [] ) ) && is_array( YSRankMath404Tools::list_items( [] ) ) );

	/* ───── 1 註冊 ───── */
	$t_expect = [
		'redirects-list'   => [ 'read', 'rank_math_redirections', false ],
		'redirects-get'    => [ 'read', 'rank_math_redirections', false ],
		'redirects-create' => [ 'write', 'rank_math_redirections', false ],
		'redirects-update' => [ 'write', 'rank_math_redirections', false ],
		'redirects-delete' => [ 'destructive', 'rank_math_redirections', true ],
		'404-list'         => [ 'read', 'rank_math_404_monitor', false ],
		'404-delete'       => [ 'write', 'rank_math_404_monitor', false ],
	];
	$t_bad    = [];
	foreach ( $t_expect as $action => [ $risk, $cap, $always ] ) {
		$name = 'ys-mcp/rankmath-' . $action;
		if ( ! $t_has( $name ) ) {
			$t_bad[] = $name . ' 沒註冊';
			continue;
		}
		$a = wp_get_ability( $name );
		if ( $risk !== $a->get_meta_item( 'ys_risk' ) || $cap !== $a->get_meta_item( 'ys_capability' ) || $always !== (bool) $a->get_meta_item( 'ys_always_approval' ) ) {
			$t_bad[] = $name . '：' . $a->get_meta_item( 'ys_risk' ) . '／' . $a->get_meta_item( 'ys_capability' ) . '／' . var_export( $a->get_meta_item( 'ys_always_approval' ), true );
		}
	}
	$t_ok( '[1] 轉址五支、404 兩支已註冊；風險、權限、一律核准都對', [] === $t_bad, implode( '；', $t_bad ) );
	$a_create = $t_has( 'ys-mcp/rankmath-redirects-create' ) ? wp_get_ability( 'ys-mcp/rankmath-redirects-create' ) : null;
	$a_update = $t_has( 'ys-mcp/rankmath-redirects-update' ) ? wp_get_ability( 'ys-mcp/rankmath-redirects-update' ) : null;
	$a_404del = $t_has( 'ys-mcp/rankmath-404-delete' ) ? wp_get_ability( 'ys-mcp/rankmath-404-delete' ) : null;
	$t_ok(
		'[1] create／update／404-delete 帶 ys_approval_when、ys_validate、ys_preview',
		$a_create && $a_update && $a_404del
			&& is_callable( $a_create->get_meta_item( 'ys_approval_when' ) ) && is_callable( $a_create->get_meta_item( 'ys_validate' ) ) && is_callable( $a_create->get_meta_item( 'ys_preview' ) )
			&& is_callable( $a_update->get_meta_item( 'ys_approval_when' ) ) && is_callable( $a_404del->get_meta_item( 'ys_approval_when' ) )
	);
	if ( $a_create ) {
		$schema = $a_create->get_input_schema();
		$v1     = rest_validate_value_from_schema( [ 'sources' => [ [ 'pattern' => '/a', 'comparison' => 'regex' ], [ 'pattern' => '/b', 'ignore_case' => true ] ], 'url_to' => '/x/', 'header_code' => 307, 'status' => 'inactive' ], $schema );
		$v2     = rest_validate_value_from_schema( [ 'from_404_id' => 3, 'url_to' => '/x/' ], $schema );
		$v3     = rest_validate_value_from_schema( [ 'sources' => [ [ 'pattern' => '/a' ] ], 'header_code' => 308 ], $schema );
		$v4     = rest_validate_value_from_schema( [ 'sources' => [ [ 'pattern' => '/a', 'comparison' => 'wildcard' ] ] ], $schema );
		$t_ok( '[1] create schema：多來源、from_404_id 收；308、不認得的比對方式擋', true === $v1 && true === $v2 && is_wp_error( $v3 ) && is_wp_error( $v4 ) );
	}
	if ( ! $t_ii_boot ) {
		$t_ok( '[1] 即時索引模組關著：indexnow-submit 沒註冊', ! $t_has( 'ys-mcp/rankmath-indexnow-submit' ) );
	} else {
		$t_skipf( '[1] 即時索引模組關著時不註冊', 'DEV 的即時索引模組本來就開著' );
	}
	$t_mods  = is_array( $t_modules_raw ) ? $t_modules_raw : [];
	$t_on    = static fn() => array_values( array_unique( array_merge( $t_mods, [ 'instant-indexing' ] ) ) );
	$t_off   = static fn() => array_values( array_diff( $t_mods, [ 'redirections', '404-monitor', 'instant-indexing' ] ) );
	add_filter( 'pre_option_rank_math_modules', $t_on );
	$keys_on = array_keys( ( new YSRankMathPack() )->abilities() );
	remove_filter( 'pre_option_rank_math_modules', $t_on );
	add_filter( 'pre_option_rank_math_modules', $t_off );
	$keys_off = array_keys( ( new YSRankMathPack() )->abilities() );
	remove_filter( 'pre_option_rank_math_modules', $t_off );
	$w3 = [ 'redirects-list', 'redirects-get', 'redirects-create', 'redirects-update', 'redirects-delete', '404-list', '404-delete', 'indexnow-submit' ];
	$t_ok( '[1] 模組開著才有工具：三個都開 → W3 八支都在；三個都關 → 一支都沒有', [] === array_diff( $w3, $keys_on ) && [] === array_intersect( $w3, $keys_off ) && in_array( 'post-seo-get', $keys_off, true ) );
	$t_ok( '[1] 指引 rankmath-redirects 已列入、檔案存在', in_array( 'rankmath-redirects', ( new YSRankMathPack() )->guides(), true ) && is_readable( YS_MCP_PLUGIN_DIR . 'guides/rankmath-redirects.md' ) );

	/* ───── 2 新增與驗證 ───── */
	$v = static fn( array $in ): string => $t_code( YSRankMathRedirectTools::validate_create( $in ) );
	$rejects = [
		'sources 與 from_404_id 都沒給'           => [ [ 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_required' ],
		'sources 與 from_404_id 都給'             => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ], 'from_404_id' => 1, 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_required' ],
		'sources 空陣列'                           => [ [ 'sources' => [], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_required' ],
		'比對方式不認得'                           => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ), 'comparison' => 'wild' ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_invalid' ],
		'ignore_case 用在 contains'                => [ [ 'sources' => [ [ 'pattern' => $t_tag . '-r1', 'comparison' => 'contains', 'ignore_case' => true ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_invalid' ],
		'外站來源'                                 => [ [ 'sources' => [ [ 'pattern' => 'https://example.com/' . $t_tag ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_foreign' ],
		'# 錨點來源'                               => [ [ 'sources' => [ [ 'pattern' => '#' . $t_tag ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_invalid' ],
		'// 開頭來源'                              => [ [ 'sources' => [ [ 'pattern' => '//' . $t_tag ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_invalid' ],
		'來源有換行'                               => [ [ 'sources' => [ [ 'pattern' => $t_p( "a\nb" ) ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_invalid' ],
		'exact 來源是首頁'                         => [ [ 'sources' => [ [ 'pattern' => '/' ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_home_source' ],
		'exact 來源是本站首頁網址'                 => [ [ 'sources' => [ [ 'pattern' => home_url( '/' ) ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_home_source' ],
		'exact 來源有 HTML 標籤'                   => [ [ 'sources' => [ [ 'pattern' => $t_p( '<b>x</b>' ) ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_invalid' ],
		'contains 有 &'                            => [ [ 'sources' => [ [ 'pattern' => $t_tag . '-a&b', 'comparison' => 'contains' ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_invalid' ],
		'contains 只有斜線'                        => [ [ 'sources' => [ [ 'pattern' => '//', 'comparison' => 'contains' ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_redirect_source_invalid' ],
		'regex 語法錯'                             => [ [ 'sources' => [ [ 'pattern' => '^' . $t_tag . '-(', 'comparison' => 'regex' ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_regex_invalid' ],
		'regex 含 @'                               => [ [ 'sources' => [ [ 'pattern' => '^' . $t_tag . '@x', 'comparison' => 'regex' ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_regex_invalid' ],
		'regex 巢狀重複（回溯爆量）'               => [ [ 'sources' => [ [ 'pattern' => '^(a+)+$', 'comparison' => 'regex' ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_regex_invalid' ],
		'regex 具名群組（Rank Math 會當 HTML 去掉）' => [ [ 'sources' => [ [ 'pattern' => '^' . $t_tag . '-(?<n>\d+)$', 'comparison' => 'regex' ] ], 'url_to' => '/x/' ], 'ys_mcp_rm_regex_invalid' ],
		'類型 308'                                 => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ], 'url_to' => '/x/', 'header_code' => 308 ], 'ys_mcp_rm_redirect_code' ],
		'狀態 trashed'                             => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ], 'url_to' => '/x/', 'status' => 'trashed' ], 'ys_mcp_rm_redirect_status' ],
		'410 帶目標'                               => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ], 'url_to' => '/x/', 'header_code' => 410 ], 'ys_mcp_rm_redirect_no_target' ],
		'301 沒目標'                               => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ] ], 'ys_mcp_rm_redirect_target_required' ],
		'目標 ftp'                                 => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ], 'url_to' => 'ftp://example.com/x' ], 'ys_mcp_rm_redirect_target_invalid' ],
		'目標 javascript:'                         => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ], 'url_to' => 'javascript:alert(1)' ], 'ys_mcp_rm_redirect_target_invalid' ],
		'目標 // 開頭'                             => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ], 'url_to' => '//example.com/x' ], 'ys_mcp_rm_redirect_target_invalid' ],
		'目標帶帳號密碼'                           => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ], 'url_to' => 'https://u:p@example.com/x' ], 'ys_mcp_rm_redirect_target_invalid' ],
		'目標有空白'                               => [ [ 'sources' => [ [ 'pattern' => $t_p( 'r1' ) ] ], 'url_to' => '/a b/' ], 'ys_mcp_rm_redirect_target_invalid' ],
		'目標等於來源（迴圈）'                     => [ [ 'sources' => [ [ 'pattern' => $t_p( 'loop' ) ] ], 'url_to' => $t_p( 'loop' ) . '/' ], 'ys_mcp_rm_redirect_loop' ],
		'目標符合 regex 來源（迴圈）'              => [ [ 'sources' => [ [ 'pattern' => '^' . $t_tag . '-rl', 'comparison' => 'regex' ] ], 'url_to' => $t_p( 'rl-x' ) . '/' ], 'ys_mcp_rm_redirect_loop' ],
		'from_404_id 不存在'                       => [ [ 'from_404_id' => 999999999, 'url_to' => '/x/' ], 'ys_mcp_rm_404_not_found' ],
	];
	foreach ( $rejects as $label => [ $in, $code ] ) {
		$got = $v( $in );
		$t_ok( '[2] 拒絕：' . $label . '（' . $code . '）', $code === $got, $got );
	}

	// 正常新增。
	$t_mk = static function ( array $in ) use ( &$t_ids ) {
		$r = YSRankMathRedirectTools::create( $in );
		if ( is_array( $r ) && isset( $r['redirection']['id'] ) ) {
			$t_ids[] = (int) $r['redirection']['id'];
		}
		return $r;
	};
	$in301 = [ 'sources' => [ [ 'pattern' => $t_p( 'old301' ) ] ], 'url_to' => '/' . $t_tag . '-dest/' ];
	$t_ok( '[2] 一般 exact 301 不用核准', false === YSRankMathRedirectTools::approval_when_create( $in301 ) );
	$pv  = YSRankMathRedirectTools::preview_create( $in301 );
	$t_ok( '[2] 預覽：摘要、來源／目標／類型／狀態四列', isset( $pv['summary'], $pv['rows'] ) && 4 === count( $pv['rows'] ) && false !== strpos( $pv['summary'], $t_tag . '-old301' ) );
	$c301 = $t_mk( $in301 );
	$id301 = is_array( $c301 ) ? (int) $c301['redirection']['id'] : 0;
	$t_ok(
		'[2] 新增 301：來源存成 Rank Math 比對的樣子、目標補成完整網址、internal、active、hash',
		$id301 > 0 && $t_tag . '-old301' === $c301['redirection']['sources'][0]['pattern'] && 'exact' === $c301['redirection']['sources'][0]['comparison']
			&& $t_dest === $c301['redirection']['url_to'] && 'internal' === $c301['redirection']['target_type'] && 301 === $c301['redirection']['header_code']
			&& 'active' === $c301['redirection']['status'] && 32 === strlen( $c301['hash'] ),
		$t_msg( $c301 )
	);
	$g301 = YSRankMathRedirectTools::get( [ 'id' => $id301 ] );
	$t_ok( '[2] get 讀回同一個 hash、附前台網址', is_array( $g301 ) && $g301['hash'] === $c301['hash'] && home_url( '/' . $t_tag . '-old301' ) === $g301['sources'][0]['url'] );
	$t_ok( '[2] 重複來源拒絕（同路徑）', 'ys_mcp_rm_redirect_duplicate' === $v( [ 'sources' => [ [ 'pattern' => $t_p( 'old301' ) ] ], 'url_to' => '/x/' ] ) );
	$t_ok( '[2] 重複來源拒絕（完整網址、結尾斜線寫法）', 'ys_mcp_rm_redirect_duplicate' === $v( [ 'sources' => [ [ 'pattern' => home_url( '/' . $t_tag . '-old301/' ) ] ], 'url_to' => '/x/' ] ) );

	$c302 = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'c302' ) ] ], 'url_to' => '/' . $t_tag . '-dest/', 'header_code' => 302 ] );
	$c307 = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'c307' ) ] ], 'url_to' => '/' . $t_tag . '-dest/', 'header_code' => 307 ] );
	$g410 = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'g410' ) ] ], 'header_code' => 410 ] );
	$g451 = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'g451' ) ] ], 'header_code' => 451 ] );
	$t_ok( '[2] 302、307、410、451 都建得起來；410／451 沒有目標（target_type none）', is_array( $c302 ) && is_array( $c307 ) && is_array( $g410 ) && is_array( $g451 ) && '' === $g410['redirection']['url_to'] && 'none' === $g451['redirection']['target_type'] && 451 === $g451['redirection']['header_code'], $t_msg( $g410 ) );

	$rx_in = [ 'sources' => [ [ 'pattern' => '^' . $t_tag . '-rx-(\d+)$', 'comparison' => 'regex' ] ], 'url_to' => '/' . $t_tag . '-page-$1/' ];
	$t_ok( '[2] regex 來源要核准', true === YSRankMathRedirectTools::approval_when_create( $rx_in ) );
	$crx   = $t_mk( $rx_in );
	$idrx  = is_array( $crx ) ? (int) $crx['redirection']['id'] : 0;
	$rawrx = $idrx > 0 ? (string) $wpdb->get_var( $wpdb->prepare( 'SELECT sources FROM ' . $wpdb->prefix . 'rank_math_redirections WHERE id = %d', $idrx ) ) : ''; // phpcs:ignore WordPress.DB
	$t_ok(
		'[2] regex：輸出的 pattern 跟寫的一樣（\d 沒被吃掉），資料表存 addslashes 後的樣子（Rank Math 比對前會 stripslashes）',
		$idrx > 0 && '^' . $t_tag . '-rx-(\d+)$' === $crx['redirection']['sources'][0]['pattern'] && false !== strpos( $rawrx, '(\\\\d+)' ),
		$t_msg( $crx ) . ' raw=' . $rawrx
	);
	$t_ok( '[2] regex 警告每個請求都會跑', is_array( $crx ) && false !== strpos( implode( "\n", $crx['warnings'] ), 'regex' ) );

	$cext = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'ext' ) ] ], 'url_to' => 'https://example.com/ysmcp03-ext', 'header_code' => 302 ] );
	$t_ok( '[2] 外部目標：target_type external、有警告', is_array( $cext ) && 'external' === $cext['redirection']['target_type'] && false !== strpos( implode( "\n", $cext['warnings'] ), 'external_target' ), $t_msg( $cext ) );
	$cin = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'inact' ) ] ], 'url_to' => '/' . $t_tag . '-dest/', 'status' => 'inactive' ] );
	$t_ok( '[2] 停用狀態建立：status inactive、有警告', is_array( $cin ) && 'inactive' === $cin['redirection']['status'] && false !== strpos( implode( "\n", $cin['warnings'] ), 'inactive' ) );
	$ccase = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'CaseX' ), 'ignore_case' => true ] ], 'url_to' => '/' . $t_tag . '-dest/' ] );
	$t_ok( '[2] 不分大小寫：ignore_case true', is_array( $ccase ) && true === $ccase['redirection']['sources'][0]['ignore_case'] );
	$cmul = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'm1' ) ], [ 'pattern' => home_url( '/' . $t_tag . '-m2/' ) ], [ 'pattern' => $t_p( 'm1' ) . '/' ] ], 'url_to' => '/' . $t_tag . '-dest/' ] );
	$t_ok( '[2] 多來源：完整網址轉成路徑、重複的合併成一個', is_array( $cmul ) && 2 === count( $cmul['redirection']['sources'] ) && $t_tag . '-m2' === $cmul['redirection']['sources'][1]['pattern'], $t_msg( $cmul ) );
	$ccont = $t_mk( [ 'sources' => [ [ 'pattern' => $t_tag . '-cont', 'comparison' => 'contains' ] ], 'url_to' => '/' . $t_tag . '-dest/', 'header_code' => 302 ] );
	$t_ok( '[2] contains 建立', is_array( $ccont ) && 'contains' === $ccont['redirection']['sources'][0]['comparison'] );

	// 兩段迴圈與連鎖。
	$cl1 = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'l1' ) ] ], 'url_to' => '/' . $t_tag . '-l2/' ] );
	$t_ok( '[2] 兩段迴圈拒絕（l2 → l1，而 l1 已經轉到 l2）', is_array( $cl1 ) && 'ys_mcp_rm_redirect_loop' === $v( [ 'sources' => [ [ 'pattern' => $t_p( 'l2' ) ] ], 'url_to' => '/' . $t_tag . '-l1/' ] ) );
	$cch = $t_mk( [ 'sources' => [ [ 'pattern' => $t_p( 'ch' ) ] ], 'url_to' => '/' . $t_tag . '-l1/' ] );
	$t_ok( '[2] 連鎖轉址：建得起來、有 redirect_chain 警告', is_array( $cch ) && false !== strpos( implode( "\n", $cch['warnings'] ), 'redirect_chain' ), $t_msg( $cch ) );

	// 首頁與其他核准條件、警告。
	$home_t = [ 'sources' => [ [ 'pattern' => $t_p( 'hm' ) ] ], 'url_to' => '/' ];
	$pvh    = YSRankMathRedirectTools::preview_create( $home_t );
	$t_ok( '[2] 目標是首頁：要核准、預覽有 soft_404 警告', true === YSRankMathRedirectTools::approval_when_create( $home_t ) && false !== strpos( implode( "\n", $pvh['warnings'] ), 'soft_404' ) );
	$home_s = [ 'sources' => [ [ 'pattern' => '^$', 'comparison' => 'regex' ] ], 'url_to' => '/' . $t_tag . '-dest/' ];
	$pvs    = YSRankMathRedirectTools::preview_create( $home_s );
	$t_ok( '[2] regex 會比對到首頁：要核准、預覽有 home_source 警告', true === YSRankMathRedirectTools::approval_when_create( $home_s ) && false !== strpos( implode( "\n", $pvs['warnings'] ), 'home_source' ) );
	$home_q = [ 'sources' => [ [ 'pattern' => '/?' . $t_tag . '=1' ] ], 'url_to' => '/' . $t_tag . '-dest/' ];
	$t_ok( '[2] exact「?參數」（首頁帶參數）要核准', true === YSRankMathRedirectTools::approval_when_create( $home_q ) );
	// 1.3.0 審查後補：外站目標、範圍很廣的來源、首頁帶參數（非 exact）、首頁的別名寫法、拖慢網站的 regex。
	$t_ok( '[2] 外部目標要核准', true === YSRankMathRedirectTools::approval_when_create( [ 'sources' => [ [ 'pattern' => $t_p( 'ext2' ) ] ], 'url_to' => 'https://example.com/ysmcp03-ext2' ] ) );
	$t_ok( '[2] contains 只有 1 個字要核准', true === YSRankMathRedirectTools::approval_when_create( [ 'sources' => [ [ 'pattern' => 'q', 'comparison' => 'contains' ] ], 'url_to' => '/' . $t_tag . '-dest/' ] ) );
	$t_ok( '[2] start 只有 2 個字要核准', true === YSRankMathRedirectTools::approval_when_create( [ 'sources' => [ [ 'pattern' => '/ab', 'comparison' => 'start' ] ], 'url_to' => '/' . $t_tag . '-dest/' ] ) );
	$t_ok( '[2] end 只有 3 個字要核准', true === YSRankMathRedirectTools::approval_when_create( [ 'sources' => [ [ 'pattern' => 'tml', 'comparison' => 'end' ] ], 'url_to' => '/' . $t_tag . '-dest/' ] ) );
	$t_ok( '[2] contains 夠具體（本站內部目標）不用核准', false === YSRankMathRedirectTools::approval_when_create( [ 'sources' => [ [ 'pattern' => $t_tag . '-wide', 'comparison' => 'contains' ] ], 'url_to' => '/' . $t_tag . '-dest/' ] ) );
	$t_ok( '[2] start「?」（首頁帶任何參數）要核准', true === YSRankMathRedirectTools::approval_when_create( [ 'sources' => [ [ 'pattern' => '?', 'comparison' => 'start' ] ], 'url_to' => '/' . $t_tag . '-dest/' ] ) );
	$pvb = YSRankMathRedirectTools::preview_create( [ 'sources' => [ [ 'pattern' => 'q', 'comparison' => 'contains' ] ], 'url_to' => '/' . $t_tag . '-dest/' ] );
	$t_ok( '[2] 範圍很廣：預覽有 broad_source 警告', is_array( $pvb ) && false !== strpos( implode( "\n", $pvb['warnings'] ), 'broad_source' ) );
	$t_ok( '[2] 目標「/?」（空查詢字串＝首頁）要核准', true === YSRankMathRedirectTools::approval_when_create( [ 'sources' => [ [ 'pattern' => $t_p( 'hm2' ) ] ], 'url_to' => '/?' ] ) );
	$t_ok( '[2] 目標「/index.php」要核准', true === YSRankMathRedirectTools::approval_when_create( [ 'sources' => [ [ 'pattern' => $t_p( 'hm3' ) ] ], 'url_to' => '/index.php' ] ) );
	$t_ok( '[2] 目標首頁帶參數（/?p=1）不算首頁', false === YSRankMathRedirectTools::approval_when_create( [ 'sources' => [ [ 'pattern' => $t_p( 'hm4' ) ] ], 'url_to' => '/?p=1' ] ) );
	$t_ok( '[2] regex ^(\d+)+$（數字巢狀重複）拒絕', 'ys_mcp_rm_regex_invalid' === $v( [ 'sources' => [ [ 'pattern' => '^(\d+)+$', 'comparison' => 'regex' ] ], 'url_to' => '/x/' ] ), $v( [ 'sources' => [ [ 'pattern' => '^(\d+)+$', 'comparison' => 'regex' ] ], 'url_to' => '/x/' ] ) );	$live_path = (string) wp_parse_url( (string) get_permalink( $t_post ), PHP_URL_PATH );
	$live_q    = (string) wp_parse_url( (string) get_permalink( $t_post ), PHP_URL_QUERY );
	if ( '' !== trim( $live_path, '/' ) && '' === $live_q ) {
		$pvl = YSRankMathRedirectTools::preview_create( [ 'sources' => [ [ 'pattern' => $live_path ] ], 'url_to' => '/' . $t_tag . '-dest/' ] );
		$t_ok( '[2] 來源是已發布文章：source_is_live 警告', false !== strpos( implode( "\n", $pvl['warnings'] ), 'source_is_live' ), implode( ' / ', $pvl['warnings'] ) );
	} else {
		$t_skipf( '[2] source_is_live 警告', '固定網址不是文章路徑（' . get_permalink( $t_post ) . '）' );
	}
	$pvn = YSRankMathRedirectTools::preview_create( [ 'sources' => [ [ 'pattern' => $t_p( 'nr' ) ] ], 'url_to' => '/' . $t_tag . '-$1/' ] );
	$t_ok( '[2] 目標有 $1 但沒有 regex 來源：no_regex 警告', false !== strpos( implode( "\n", $pvn['warnings'] ), 'no_regex' ) );
	$t_ok( '[2] 預覽輸入錯誤時不丟例外、寫出原因', isset( $pvn['summary'] ) && false !== strpos( implode( "\n", YSRankMathRedirectTools::preview_create( [ 'sources' => [ [ 'pattern' => '/' ] ], 'url_to' => '/x/' ] )['warnings'] ), '首頁' ) );

	// 列表。
	$ls = YSRankMathRedirectTools::list_items( [ 'search' => $t_tag, 'per_page' => 100 ] );
	$t_ok( '[2] list：搜尋 tag 找得到剛建的（不含垃圾桶）、分頁欄位齊全', is_array( $ls ) && $ls['total'] >= 10 && isset( $ls['counts']['active'], $ls['total_pages'] ) && in_array( $id301, array_column( $ls['items'], 'id' ), true ), $t_msg( is_array( $ls ) ? $ls['total'] : $ls ) );
	$li = YSRankMathRedirectTools::list_items( [ 'search' => $t_tag, 'status' => 'inactive' ] );
	$t_ok( '[2] list：狀態篩選 inactive 只有停用的', is_array( $li ) && 1 === $li['total'] && 'inactive' === $li['items'][0]['status'] );
	$l1 = YSRankMathRedirectTools::list_items( [ 'search' => $t_tag, 'per_page' => 2, 'page' => 2, 'orderby' => 'id', 'order' => 'asc' ] );
	$t_ok( '[2] list：分頁與排序', is_array( $l1 ) && 2 === count( $l1['items'] ) && $l1['items'][0]['id'] < $l1['items'][1]['id'] && 2 === $l1['page'] );

	/* ───── 3 前台 ───── */
	$probe = $t_fetch( '/' );
	if ( 0 === $probe['code'] ) {
		$t_skipf( '[3] 前台', '打不到本站：' . $probe['raw'] );
		$t_front_ok = false;
	} else {
		$t_front_ok = true;
		$f = $t_fetch( $t_p( 'old301' ) );
		$t_ok( '[3] exact 301：狀態碼與 Location', 301 === $f['code'] && $t_dest === $f['location'], $t_front( $f ) );
		$t_ok( '[3] 轉址時把查詢字串帶到目標（Rank Math 的行為）', false !== strpos( $f['raw'], 'ysmcp03=' ) );
		$f = $t_fetch( $t_p( 'old301' ) . '/' );
		$t_ok( '[3] 來源結尾多斜線也轉', 301 === $f['code'] && $t_dest === $f['location'], $t_front( $f ) );
		$f = $t_fetch( $t_p( 'c302' ) );
		$t_ok( '[3] 302', 302 === $f['code'] && $t_dest === $f['location'], $t_front( $f ) );
		$f = $t_fetch( $t_p( 'c307' ) );
		$t_ok( '[3] 307', 307 === $f['code'] && $t_dest === $f['location'], $t_front( $f ) );
		$f = $t_fetch( $t_p( 'g410' ) );
		$t_ok( '[3] 410：沒有 Location', 410 === $f['code'] && '' === $f['raw'], $t_front( $f ) );
		$f = $t_fetch( $t_p( 'g451' ) );
		$t_ok( '[3] 451：沒有 Location', 451 === $f['code'] && '' === $f['raw'], $t_front( $f ) );
		$f = $t_fetch( $t_p( 'rx-42' ) );
		$t_ok( '[3] regex：\d 比對得到、$1 帶進目標', 301 === $f['code'] && home_url( '/' . $t_tag . '-page-42/' ) === $f['location'], $t_front( $f ) );
		$f = $t_fetch( $t_p( 'rx-ab' ) );
		$t_ok( '[3] regex：不符合的不轉', ! in_array( $f['code'], [ 301, 302, 307 ], true ), $t_front( $f ) );
		$f = $t_fetch( $t_p( 'ext' ) );
		$t_ok( '[3] 外部目標', 302 === $f['code'] && 'https://example.com/ysmcp03-ext' === $f['location'], $t_front( $f ) );
		$f = $t_fetch( $t_p( 'inact' ) );
		$t_ok( '[3] 停用的不轉（404）', 404 === $f['code'], $t_front( $f ) );
		$f = $t_fetch( $t_p( 'casex' ) );
		$t_ok( '[3] 不分大小寫：小寫網址也轉', 301 === $f['code'] && $t_dest === $f['location'], $t_front( $f ) );
		$f  = $t_fetch( $t_p( 'm1' ) );
		$f2 = $t_fetch( $t_p( 'm2' ) );
		$t_ok( '[3] 多來源：兩個都轉', 301 === $f['code'] && 301 === $f2['code'] && $t_dest === $f2['location'], $t_front( $f ) . ' / ' . $t_front( $f2 ) );
		$f = $t_fetch( '/zz-' . $t_tag . '-cont-zz' );
		$t_ok( '[3] contains', 302 === $f['code'] && $t_dest === $f['location'], $t_front( $f ) );
		$g = YSRankMathRedirectTools::get( [ 'id' => $id301 ] );
		$t_ok( '[3] 前台轉過之後 hits 增加、hash 不變（hash 不含次數）', is_array( $g ) && $g['hits'] >= 2 && '' !== $g['last_accessed'] && $g['hash'] === $c301['hash'], $t_msg( $g ) );
	}

	/* ───── 4 修改 ───── */
	$g    = YSRankMathRedirectTools::get( [ 'id' => $id301 ] );
	$h0   = is_array( $g ) ? $g['hash'] : '';
	$t_ok( '[4] hash 不對拒絕', 'ys_mcp_rm_content_changed' === $t_code( YSRankMathRedirectTools::update( [ 'id' => $id301, 'expected_hash' => 'x', 'status' => 'inactive' ] ) ) );
	$t_ok( '[4] 沒有要改的欄位', 'ys_mcp_rm_nothing' === $t_code( YSRankMathRedirectTools::update( [ 'id' => $id301, 'expected_hash' => $h0 ] ) ) );
	$t_ok( '[4] 找不到這筆', 'ys_mcp_rm_redirect_not_found' === $t_code( YSRankMathRedirectTools::validate_update( [ 'id' => 999999999, 'expected_hash' => $h0, 'status' => 'active' ] ) ) );
	$t_ok( '[4] 只改狀態不用核准', false === YSRankMathRedirectTools::approval_when_update( [ 'id' => $id301, 'expected_hash' => $h0, 'status' => 'inactive' ] ) );
	$t_ok( '[4] 改成 regex 來源要核准', true === YSRankMathRedirectTools::approval_when_update( [ 'id' => $id301, 'expected_hash' => $h0, 'sources' => [ [ 'pattern' => '^' . $t_tag . '-old', 'comparison' => 'regex' ] ] ] ) );
	$pu = YSRankMathRedirectTools::preview_update( [ 'id' => $id301, 'expected_hash' => $h0, 'status' => 'inactive' ] );
	$t_ok( '[4] 預覽只列有改的欄位「前 → 後」', 1 === count( $pu['rows'] ) && 'active → inactive' === $pu['rows'][0]['value'], $t_msg( $pu ) );
	$u1 = YSRankMathRedirectTools::update( [ 'id' => $id301, 'expected_hash' => $h0, 'status' => 'inactive' ] );
	$t_ok( '[4] 改狀態：before／after、新 hash', is_array( $u1 ) && [ 'status' => 'active' ] === $u1['before'] && [ 'status' => 'inactive' ] === $u1['after'] && $u1['hash'] !== $h0, $t_msg( $u1 ) );
	$t_ok( '[4] 舊 hash 再用一次被拒絕', 'ys_mcp_rm_content_changed' === $t_code( YSRankMathRedirectTools::update( [ 'id' => $id301, 'expected_hash' => $h0, 'status' => 'active' ] ) ) );
	if ( $t_front_ok ) {
		$f = $t_fetch( $t_p( 'old301' ) );
		$t_ok( '[4] 前台：改成停用後不轉', 404 === $f['code'], $t_front( $f ) );
	}
	$u2 = is_array( $u1 ) ? YSRankMathRedirectTools::update( [ 'id' => $id301, 'expected_hash' => $u1['hash'], 'header_code' => 410, 'status' => 'active' ] ) : null;
	$t_ok( '[4] 改成 410：目標清掉', is_array( $u2 ) && 410 === $u2['redirection']['header_code'] && '' === $u2['redirection']['url_to'] && 'none' === $u2['redirection']['target_type'], $t_msg( $u2 ) );
	if ( $t_front_ok ) {
		$f = $t_fetch( $t_p( 'old301' ) );
		$t_ok( '[4] 前台：410', 410 === $f['code'], $t_front( $f ) );
	}
	$t_ok( '[4] 從 410 改回 301 沒給目標拒絕', is_array( $u2 ) && 'ys_mcp_rm_redirect_target_required' === $t_code( YSRankMathRedirectTools::update( [ 'id' => $id301, 'expected_hash' => $u2['hash'], 'header_code' => 301 ] ) ) );
	$u3 = is_array( $u2 ) ? YSRankMathRedirectTools::update( [ 'id' => $id301, 'expected_hash' => $u2['hash'], 'header_code' => 301, 'url_to' => '/' . $t_tag . '-dest/', 'sources' => [ [ 'pattern' => $t_p( 'old301b' ) ] ] ] ) : null;
	$t_ok( '[4] 整組換來源＋改回 301', is_array( $u3 ) && 1 === count( $u3['redirection']['sources'] ) && $t_tag . '-old301b' === $u3['redirection']['sources'][0]['pattern'] && $t_dest === $u3['redirection']['url_to'], $t_msg( $u3 ) );
	if ( $t_front_ok ) {
		$f  = $t_fetch( $t_p( 'old301b' ) );
		$f2 = $t_fetch( $t_p( 'old301' ) );
		$t_ok( '[4] 前台：新來源轉、舊來源不轉', 301 === $f['code'] && $t_dest === $f['location'] && 404 === $f2['code'], $t_front( $f ) . ' / ' . $t_front( $f2 ) );
	}
	// 沿用來源（regex、contains）只改目標：存的來源原樣不變。
	$grx = YSRankMathRedirectTools::get( [ 'id' => $idrx ] );
	$urx = is_array( $grx ) ? YSRankMathRedirectTools::update( [ 'id' => $idrx, 'expected_hash' => $grx['hash'], 'url_to' => '/' . $t_tag . '-p-$1/' ] ) : null;
	$rawrx2 = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT sources FROM ' . $wpdb->prefix . 'rank_math_redirections WHERE id = %d', $idrx ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[4] 沿用 regex 來源只改目標：資料表的來源一字不差', is_array( $urx ) && $rawrx === $rawrx2 && home_url( '/' . $t_tag . '-p-$1/' ) === $urx['redirection']['url_to'], $t_msg( $urx ) );
	$idcont = is_array( $ccont ) ? (int) $ccont['redirection']['id'] : 0;
	$rawc   = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT sources FROM ' . $wpdb->prefix . 'rank_math_redirections WHERE id = %d', $idcont ) ); // phpcs:ignore WordPress.DB
	$gc     = YSRankMathRedirectTools::get( [ 'id' => $idcont ] );
	$uc     = is_array( $gc ) ? YSRankMathRedirectTools::update( [ 'id' => $idcont, 'expected_hash' => $gc['hash'], 'header_code' => 307 ] ) : null;
	$rawc2  = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT sources FROM ' . $wpdb->prefix . 'rank_math_redirections WHERE id = %d', $idcont ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[4] 沿用 contains 來源只改類型：資料表的來源一字不差', is_array( $uc ) && $rawc === $rawc2 && 307 === $uc['redirection']['header_code'], $t_msg( $uc ) );

	// 讀回不一致要還原：存完被別的程式改掉（測試用 hook 竄改 url_to）。
	$t_tamper = static function () use ( $wpdb, $t_tag ): void {
		$id = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . $wpdb->prefix . 'rank_math_redirections' ); // phpcs:ignore WordPress.DB
		$wpdb->update( $wpdb->prefix . 'rank_math_redirections', [ 'url_to' => home_url( '/' . $t_tag . '-tampered/' ) ], [ 'id' => $id ] ); // phpcs:ignore WordPress.DB
	};
	add_action( 'rank_math/redirection/saved', $t_tamper ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	$ct = YSRankMathRedirectTools::create( [ 'sources' => [ [ 'pattern' => $t_p( 'tamper' ) ] ], 'url_to' => '/' . $t_tag . '-dest/' ] );
	remove_action( 'rank_math/redirection/saved', $t_tamper ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	$left = \RankMath\Redirections\DB::get_redirections( [ 'search' => $t_tag . '-tamper', 'status' => 'any' ] );
	$t_ok( '[4] 新增後讀回不一致：回 ys_mcp_rm_readback_failed、剛建的那筆刪掉', 'ys_mcp_rm_readback_failed' === $t_code( $ct ) && 0 === (int) $left['count'], $t_msg( $ct ) );

	$gm  = YSRankMathRedirectTools::get( [ 'id' => (int) $cmul['redirection']['id'] ] );
	$rm0 = $wpdb->get_row( $wpdb->prepare( 'SELECT sources, url_to, header_code, status, updated FROM ' . $wpdb->prefix . 'rank_math_redirections WHERE id = %d', (int) $cmul['redirection']['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$t_tamper2 = static function () use ( $wpdb, $t_tag, $cmul ): void {
		$wpdb->update( $wpdb->prefix . 'rank_math_redirections', [ 'url_to' => home_url( '/' . $t_tag . '-tampered/' ) ], [ 'id' => (int) $cmul['redirection']['id'] ] ); // phpcs:ignore WordPress.DB
	};
	add_action( 'rank_math/redirection/saved', $t_tamper2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	$ut = is_array( $gm ) ? YSRankMathRedirectTools::update( [ 'id' => (int) $cmul['redirection']['id'], 'expected_hash' => $gm['hash'], 'url_to' => '/' . $t_tag . '-new/' ] ) : null;
	remove_action( 'rank_math/redirection/saved', $t_tamper2 ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	$rm1 = $wpdb->get_row( $wpdb->prepare( 'SELECT sources, url_to, header_code, status, updated FROM ' . $wpdb->prefix . 'rank_math_redirections WHERE id = %d', (int) $cmul['redirection']['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
	$gm2 = YSRankMathRedirectTools::get( [ 'id' => (int) $cmul['redirection']['id'] ] );
	$t_ok( '[4] 修改後讀回不一致：回 ys_mcp_rm_readback_failed、整列寫回原樣（含 updated，hash 跟改之前一樣）', 'ys_mcp_rm_readback_failed' === $t_code( $ut ) && $rm0 === $rm1 && is_array( $gm2 ) && $gm2['hash'] === $gm['hash'], $t_msg( $ut ) . ' ' . wp_json_encode( [ $rm0, $rm1 ] ) );

	/* ───── 5 刪除 ───── */
	$id302 = is_array( $c302 ) ? (int) $c302['redirection']['id'] : 0;
	$t_ok( '[5] ids 空的拒絕', 'ys_mcp_rm_redirect_ids' === $t_code( YSRankMathRedirectTools::validate_delete( [ 'ids' => [] ] ) ) );
	$t_ok( '[5] 不存在的 id 拒絕', 'ys_mcp_rm_redirect_not_found' === $t_code( YSRankMathRedirectTools::validate_delete( [ 'ids' => [ $id302, 999999999 ] ] ) ) );
	$pd = YSRankMathRedirectTools::preview_delete( [ 'ids' => [ $id302 ] ] );
	$t_ok( '[5] 預覽列出每筆的來源與目標', 1 === count( $pd['rows'] ) && false !== strpos( $pd['rows'][0]['value'], $t_tag . '-c302' ) && false !== strpos( $pd['rows'][0]['value'], $t_dest ) );
	$d1 = YSRankMathRedirectTools::delete( [ 'ids' => [ $id302 ] ] );
	$g2 = YSRankMathRedirectTools::get( [ 'id' => $id302 ] );
	$lt = YSRankMathRedirectTools::list_items( [ 'search' => $t_tag . '-c302' ] );
	$lx = YSRankMathRedirectTools::list_items( [ 'search' => $t_tag . '-c302', 'status' => 'trashed' ] );
	$t_ok( '[5] 預設移到垃圾桶：狀態 trashed、list any 看不到、status trashed 看得到', is_array( $d1 ) && false === $d1['permanent'] && is_array( $g2 ) && 'trashed' === $g2['status'] && 0 === $lt['total'] && 1 === $lx['total'], $t_msg( $d1 ) );
	if ( $t_front_ok ) {
		$f = $t_fetch( $t_p( 'c302' ) );
		$t_ok( '[5] 前台：垃圾桶裡的不轉', 404 === $f['code'], $t_front( $f ) );
	}
	$t_ok( '[5] 已在垃圾桶：不帶 permanent 拒絕', 'ys_mcp_rm_redirect_trashed' === $t_code( YSRankMathRedirectTools::validate_delete( [ 'ids' => [ $id302 ] ] ) ) );
	$ur = is_array( $g2 ) ? YSRankMathRedirectTools::update( [ 'id' => $id302, 'expected_hash' => $g2['hash'], 'status' => 'active' ] ) : null;
	$t_ok( '[5] 從垃圾桶救回（update status active）', is_array( $ur ) && 'active' === $ur['redirection']['status'] );
	$d2 = YSRankMathRedirectTools::delete( [ 'ids' => [ $id302 ], 'permanent' => true ] );
	$t_ok( '[5] 永久刪除：讀不到了', is_array( $d2 ) && true === $d2['permanent'] && 'ys_mcp_rm_redirect_not_found' === $t_code( YSRankMathRedirectTools::get( [ 'id' => $id302 ] ) ) );

	// 權限。
	$deny = $t_deny( [ 'rank_math_redirections' ] );
	add_filter( 'user_has_cap', $deny, PHP_INT_MAX );
	$t_ok( '[5] 沒有 rank_math_redirections：讀寫都拒絕', 'ys_mcp_forbidden' === $t_code( YSRankMathRedirectTools::can_read( [] ) ) && 'ys_mcp_forbidden' === $t_code( YSRankMathRedirectTools::can_write( [] ) ) );
	remove_filter( 'user_has_cap', $deny, PHP_INT_MAX );
	$t_ok( '[5] 有 rank_math_redirections：可讀寫', true === YSRankMathRedirectTools::can_read( [] ) && true === YSRankMathRedirectTools::can_write( [] ) );

	/* ───── 6 404 ───── */
	$nf_path = $t_p( 'missing-404' );
	if ( $t_front_ok ) {
		$f1 = $t_fetch( $nf_path );
		$f2 = $t_fetch( $nf_path );
		$f3 = $t_fetch( $t_p( 'missing-b' ) );
		$t_ok( '[6] 前台：不存在的網址回 404', 404 === $f1['code'] && 404 === $f2['code'] && 404 === $f3['code'], $t_front( $f1 ) );
		$mode = (string) \RankMath\Helper::get_settings( 'general.404_monitor_mode' );
		$l4   = YSRankMath404Tools::list_items( [ 'search' => $t_tag . '-missing' ] );
		$mine = is_array( $l4 ) ? array_values( array_filter( $l4['items'], static fn( array $r ): bool => $t_tag . '-missing-404' === $r['uri'] ) ) : [];
		if ( 'simple' === $mode ) {
			$t_ok( '[6] 404 有被記下：同網址一筆、次數 2（簡易模式）', 1 === count( $mine ) && 2 === $mine[0]['hits'] && 'simple' === $l4['mode'], $t_msg( $l4 ) );
			$t_ok( '[6] 預設依次數由多到少', is_array( $l4 ) && count( $l4['items'] ) >= 2 && $l4['items'][0]['hits'] >= $l4['items'][1]['hits'] && $t_tag . '-missing-404' === $l4['items'][0]['uri'] );
		} else {
			$t_ok( '[6] 404 有被記下：每次一筆（進階模式）', 2 === count( $mine ) && 'advanced' === $l4['mode'], $t_msg( $l4 ) );
		}
		$t_ok( '[6] 每筆有 url、accessed', isset( $mine[0]['url'], $mine[0]['accessed'] ) && home_url( '/' . $t_tag . '-missing-404' ) === $mine[0]['url'] );
		$t_ok( '[6] 還沒有轉址：redirection 是 null', array_key_exists( 'redirection', $mine[0] ?? [] ) && null === $mine[0]['redirection'] );
		$t_ok( '[6] search 含 / 拒絕', 'ys_mcp_rm_404_search' === $t_code( YSRankMath404Tools::list_items( [ 'search' => '/' . $t_tag ] ) ) );
		$la = YSRankMath404Tools::list_items( [ 'search' => $t_tag . '-missing', 'orderby' => 'uri', 'order' => 'asc', 'per_page' => 1 ] );
		$t_ok( '[6] 排序與分頁', is_array( $la ) && 1 === count( $la['items'] ) && $t_tag . '-missing-404' === $la['items'][0]['uri'] && $la['total_pages'] >= 2 );

		$log_id = (int) ( $mine[0]['id'] ?? 0 );
		$fromin = [ 'from_404_id' => $log_id, 'url_to' => '/' . $t_tag . '-dest/' ];
		$deny4  = $t_deny( [ 'rank_math_404_monitor' ] );
		add_filter( 'user_has_cap', $deny4, PHP_INT_MAX );
		$t_ok( '[6] 沒有 rank_math_404_monitor：404 讀刪拒絕、轉址用 from_404_id 拒絕、一般新增轉址照樣可以', 'ys_mcp_forbidden' === $t_code( YSRankMath404Tools::can_read( [] ) ) && 'ys_mcp_forbidden' === $t_code( YSRankMath404Tools::can_write( [] ) ) && 'ys_mcp_forbidden' === $t_code( YSRankMathRedirectTools::can_write( $fromin ) ) && true === YSRankMathRedirectTools::can_write( $in301 ) );
		remove_filter( 'user_has_cap', $deny4, PHP_INT_MAX );
		$t_ok( '[6] from_404_id 不用核准', false === YSRankMathRedirectTools::approval_when_create( $fromin ) );
		$cf = $t_mk( $fromin );
		$still = \RankMath\Monitor\DB::get_logs( [ 'ids' => [ $log_id ], 'orderby' => '', 'limit' => 1 ] );
		$t_ok( '[6] from_404_id 建轉址：來源是那筆的網址（exact）、紀錄保留並說明', is_array( $cf ) && $t_tag . '-missing-404' === $cf['redirection']['sources'][0]['pattern'] && true === $cf['from_404']['kept'] && 1 === count( $still['logs'] ), $t_msg( $cf ) );
		$t_ok( '[6] 同一筆 404 再建一次：重複來源拒絕', 'ys_mcp_rm_redirect_duplicate' === $v( $fromin ) );
		$l5 = YSRankMath404Tools::list_items( [ 'search' => $t_tag . '-missing-404' ] );
		$t_ok( '[6] 404 列表標出已經有的轉址', is_array( $l5 ) && is_array( $cf ) && (int) ( $l5['items'][0]['redirection']['id'] ?? 0 ) === (int) $cf['redirection']['id'], $t_msg( $l5 ) );
		$f = $t_fetch( $nf_path );
		$t_ok( '[6] 前台：那個網址現在 301 到目標', 301 === $f['code'] && $t_dest === $f['location'], $t_front( $f ) );

		// 刪除。
		$t_ok( '[6] 404-delete：ids 與 all 都給拒絕', 'ys_mcp_rm_404_target' === $t_code( YSRankMath404Tools::validate_delete( [ 'ids' => [ $log_id ], 'all' => true ] ) ) );
		$t_ok( '[6] 404-delete：都沒給拒絕', 'ys_mcp_rm_404_target' === $t_code( YSRankMath404Tools::validate_delete( [] ) ) );
		$t_ok( '[6] 404-delete：不存在的 id 拒絕', 'ys_mcp_rm_404_not_found' === $t_code( YSRankMath404Tools::validate_delete( [ 'ids' => [ 999999999 ] ] ) ) );
		$t_ok( '[6] 404-delete：all 要核准、ids 不用', true === YSRankMath404Tools::approval_when_delete( [ 'all' => true ] ) && false === YSRankMath404Tools::approval_when_delete( [ 'ids' => [ $log_id ] ] ) );
		$pa = YSRankMath404Tools::preview_delete( [ 'all' => true ] );
		$t_ok( '[6] 清空的預覽寫出筆數「N 筆 → 0 筆」', false !== strpos( $pa['rows'][0]['value'] ?? '', '→ 0 筆' ) && 'danger' === ( $pa['rows'][0]['tone'] ?? '' ) );
		$d4 = YSRankMath404Tools::delete( [ 'ids' => [ $log_id ] ] );
		$gone4 = \RankMath\Monitor\DB::get_logs( [ 'ids' => [ $log_id ], 'orderby' => '', 'limit' => 1 ] );
		$t_ok( '[6] 刪指定的紀錄：讀回不在了', is_array( $d4 ) && 0 === count( $gone4['logs'] ), $t_msg( $d4 ) );
		$total = (int) \RankMath\Monitor\DB::get_count();
		$ours  = \RankMath\Monitor\DB::get_logs( [ 'search' => $t_tag, 'limit' => 500 ] );
		if ( $total > 0 && (int) $ours['count'] === $total ) {
			$da = YSRankMath404Tools::delete( [ 'all' => true ] );
			$t_ok( '[6] 清空（表裡只有測具的紀錄才真的跑）：讀回 0 筆', is_array( $da ) && 0 === (int) \RankMath\Monitor\DB::get_count(), $t_msg( $da ) );
		} else {
			$t_skipf( '[6] 清空實際執行', '404 表裡有測具以外的紀錄（' . $total . ' 筆中測具 ' . (int) $ours['count'] . ' 筆），不清' );
		}
	} else {
		$t_skipf( '[6] 404 前台與紀錄', '前台打不到' );
	}

	/* ───── 7 即時索引 ───── */
	add_filter( 'pre_option_rank_math_modules', $t_on );
	$t_filters[] = [ 'pre_option_rank_math_modules', $t_on, 10 ];
	$defs = YSRankMathIndexNowTools::definitions();
	$t_ok( '[7] 模組開著：indexnow-submit 定義（write、rank_math_general、一律核准）', isset( $defs['indexnow-submit'] ) && 'write' === $defs['indexnow-submit']['risk'] && 'rank_math_general' === $defs['indexnow-submit']['capability'] && true === $defs['indexnow-submit']['always_approval'] );
	$api = \RankMath\Instant_Indexing\Api::get();
	$rp  = new \ReflectionProperty( \RankMath\Instant_Indexing\Api::class, 'api_key' );
	$u_a = home_url( '/' . $t_tag . '-a/' );
	$u_b = (string) get_permalink( $t_post );
	$vi  = static fn( array $in ): string => $t_code( YSRankMathIndexNowTools::validate_submit( $in ) );
	$t_ok( '[7] urls 空的拒絕', 'ys_mcp_rm_indexnow_urls' === $vi( [ 'urls' => [] ] ) );
	$t_ok( '[7] 超過 100 個拒絕', 'ys_mcp_rm_indexnow_urls' === $vi( [ 'urls' => array_fill( 0, 101, $u_a ) ] ) );
	$t_ok( '[7] 外站網址拒絕', 'ys_mcp_rm_indexnow_foreign' === $vi( [ 'urls' => [ $u_a, 'https://example.com/x' ] ] ) );
	$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	$t_ok( '[7] 不同連接埠、帶帳號密碼、相對路徑、子網域都拒絕', 'ys_mcp_rm_indexnow_foreign' === $vi( [ 'urls' => [ 'https://' . $host . ':8443/x' ] ] ) && 'ys_mcp_rm_indexnow_foreign' === $vi( [ 'urls' => [ 'https://u:p@' . $host . '/x' ] ] ) && 'ys_mcp_rm_indexnow_foreign' === $vi( [ 'urls' => [ '/' . $t_tag ] ] ) && 'ys_mcp_rm_indexnow_foreign' === $vi( [ 'urls' => [ 'https://sub.' . $host . '/x' ] ] ) );
	$t_nokey = static fn() => '';
	$rp->setValue( $api, '' );
	add_filter( 'rank_math/instant_indexing/indexnow_key', $t_nokey, PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	$t_ok( '[7] 金鑰沒設定：拒絕', 'ys_mcp_rm_indexnow_no_key' === $vi( [ 'urls' => [ $u_a ] ] ) );
	remove_filter( 'rank_math/instant_indexing/indexnow_key', $t_nokey, PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores
	$fake    = 'ysmcp03' . md5( $t_tag );
	$t_fake  = static fn() => $fake;
	$rp->setValue( $api, '' );
	$t_add( 'rank_math/instant_indexing/indexnow_key', $t_fake, PHP_INT_MAX );
	update_post_meta( $t_post, 'rank_math_robots', [ 'noindex' ] );
	$in_ok = [ 'urls' => [ $u_a, $u_a . '#frag', $u_b ] ];
	$pvi   = YSRankMathIndexNowTools::preview_submit( $in_ok );
	$t_ok( '[7] 預覽：去重後 2 個網址、noindex 的文章有警告', 2 === count( $pvi['rows'] ) && false !== strpos( implode( "\n", $pvi['warnings'] ), 'noindex' ), $t_msg( $pvi ) );
	$t_http_log  = [];
	$t_http_code = 200;
	$si          = YSRankMathIndexNowTools::submit( $in_ok );
	$req         = $t_http_log[0] ?? [];
	$payload     = json_decode( (string) ( $req['body'] ?? '' ), true );
	$t_ok(
		'[7] 送出：用 Rank Math 的 Api 打 api.indexnow.org（被攔截），payload 的 host、key、keyLocation、urlList 正確',
		1 === count( $t_http_log ) && 'https://api.indexnow.org/indexnow/' === $req['url'] && 'POST' === strtoupper( $req['method'] )
			&& is_array( $payload ) && $host === $payload['host'] && $fake === $payload['key'] && trailingslashit( home_url() ) . $fake . '.txt' === $payload['keyLocation'] && [ $u_a, $u_b ] === $payload['urlList'],
		wp_json_encode( $t_http_log )
	);
	$out = (string) wp_json_encode( $si );
	$t_ok( '[7] 回傳 success、200、submitted 2，輸出裡沒有金鑰也沒有 keyLocation', is_array( $si ) && true === $si['success'] && 200 === $si['response_code'] && 2 === $si['submitted'] && false === strpos( $out, $fake ) && false === strpos( $out, '.txt' ), $out );
	$log = get_option( 'rank_math_indexnow_log', [] );
	$t_ok( '[7] Rank Math 記了這次送出（手動）', is_array( $log ) && [] !== $log && 200 === (int) end( $log )['status'] && true === end( $log )['manual_submission'] );
	$t_http_code = 403;
	$sf          = YSRankMathIndexNowTools::submit( [ 'urls' => [ $u_a ] ] );
	$t_ok( '[7] IndexNow 回 403：ys_mcp_rm_indexnow_failed、訊息沒有金鑰', 'ys_mcp_rm_indexnow_failed' === $t_code( $sf ) && false === strpos( $t_msg( $sf ), $fake ) && false !== strpos( $t_msg( $sf ), '403' ), $t_msg( $sf ) );
	$t_http_code = 200;
	$t_ok( '[7] 預覽與錯誤都不含金鑰', false === strpos( (string) wp_json_encode( $pvi ), $fake ) );
	$denyg = $t_deny( [ 'rank_math_general' ] );
	add_filter( 'user_has_cap', $denyg, PHP_INT_MAX );
	$t_ok( '[7] 沒有 rank_math_general：拒絕', 'ys_mcp_forbidden' === $t_code( YSRankMathIndexNowTools::can_submit( [] ) ) );
	remove_filter( 'user_has_cap', $denyg, PHP_INT_MAX );
	$t_remove( 'rank_math/instant_indexing/indexnow_key', $t_fake, PHP_INT_MAX );
	$rp->setValue( $api, '' );
	$t_remove( 'pre_option_rank_math_modules', $t_on );
	$t_ok( '[7] 模組關回去：沒有 indexnow-submit 定義', $t_ii_boot || [] === YSRankMathIndexNowTools::definitions() );

	/* ───── 8 端到端 ───── */
	if ( ! $a_create || ! $t_has( 'ys-mcp/rankmath-redirects-delete' ) || ! $a_404del ) {
		$t_skipf( '[8] 端到端', '工具沒註冊' );
	} else {
		$made = YSAgentRepository::create( [ 'name' => 'ysmcp03-130c-agent', 'user_id' => get_current_user_id() ], get_current_user_id() );
		if ( is_wp_error( $made ) ) {
			throw new \RuntimeException( '建立測試代理失敗：' . $made->get_error_message() );
		}
		$t_agent = (int) $made[0];
		YSGrantRepository::replace(
			$t_agent,
			[
				'ys-mcp/rankmath-redirects-create' => 'auto',
				'ys-mcp/rankmath-redirects-delete' => 'auto',
				'ys-mcp/rankmath-404-delete'       => 'auto',
			],
			YSGrantRepository::SET_BY_ADMIN
		);
		YSRequestContext::set( YSAgentRepository::find( $t_agent ), '127.0.0.1' );
		$t_call = static function ( string $ability, array $args ): array {
			$res = YSToolCaller::call( 130, [ 'name' => YSAbilityPolicy::tool_name( $ability ), 'arguments' => $args ] );
			$r   = (array) ( $res['result'] ?? [] );
			return [
				'error'       => true === ( $r['isError'] ?? null ),
				'code'        => (string) ( $r['structuredContent']['code'] ?? '' ),
				'approval_id' => (int) ( $r['structuredContent']['approval_id'] ?? 0 ),
				'sc'          => (array) ( $r['structuredContent'] ?? [] ),
				'text'        => (string) ( $r['content'][0]['text'] ?? '' ),
			];
		};
		$e1 = $t_call( 'ys-mcp/rankmath-redirects-create', [ 'sources' => [ [ 'pattern' => $t_p( 'e2e' ) ] ], 'url_to' => '/' . $t_tag . '-dest/' ] );
		$ide = (int) ( $e1['sc']['redirection']['id'] ?? 0 );
		if ( $ide > 0 ) {
			$t_ids[] = $ide;
		}
		$t_ok( '[8] 授權自動：exact 新增直接執行', false === $e1['error'] && $ide > 0, $e1['code'] . ' ' . $e1['text'] );
		$e2  = $t_call( 'ys-mcp/rankmath-redirects-create', [ 'sources' => [ [ 'pattern' => '^' . $t_tag . '-e2erx-(\d+)$', 'comparison' => 'regex' ] ], 'url_to' => '/' . $t_tag . '-dest/' ] );
		$no2 = \RankMath\Redirections\DB::get_redirections( [ 'search' => $t_tag . '-e2erx', 'status' => 'any' ] );
		$t_ok( '[8] 授權自動：regex 新增還是開核准單、沒有建立', 'approval_required' === $e2['code'] && $e2['approval_id'] > 0 && 0 === (int) $no2['count'], $e2['code'] . ' ' . $e2['text'] );
		$e3 = $t_call( 'ys-mcp/rankmath-redirects-create', [ 'sources' => [ [ 'pattern' => $t_p( 'e2e' ) ] ], 'url_to' => '/' . $t_tag . '-dest/' ] );
		$t_ok( '[8] 驗證失敗（重複來源）直接回錯、不開核准單', true === $e3['error'] && 'ys_mcp_rm_redirect_duplicate' === $e3['code'], $e3['code'] . ' ' . $e3['text'] );
		$e4 = $t_call( 'ys-mcp/rankmath-redirects-delete', [ 'ids' => [ $ide ] ] );
		$ge = YSRankMathRedirectTools::get( [ 'id' => $ide ] );
		$t_ok( '[8] 刪除一律開核准單、沒有執行', 'approval_required' === $e4['code'] && $e4['approval_id'] > 0 && is_array( $ge ) && 'active' === $ge['status'], $e4['code'] . ' ' . $e4['text'] );
		$before = (int) \RankMath\Monitor\DB::get_count();
		$e5     = $t_call( 'ys-mcp/rankmath-404-delete', [ 'all' => true ] );
		$t_ok( '[8] 清空 404 開核准單、沒有執行', 'approval_required' === $e5['code'] && $e5['approval_id'] > 0 && $before === (int) \RankMath\Monitor\DB::get_count(), $e5['code'] . ' ' . $e5['text'] );
		YSRequestContext::clear();
	}
} catch ( \Throwable $e ) {
	$t_ok( '[例外] ' . get_class( $e ), false, $e->getMessage() . ' @' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	/* ───── 清理 ───── */
	if ( class_exists( YSRequestContext::class ) ) {
		YSRequestContext::clear();
	}
	foreach ( $t_filters as $f ) {
		remove_filter( $f[0], $f[1], $f[2] );
	}
	// 轉址：tag 的（含垃圾桶）。
	$gone_r = true;
	foreach ( [ 'any', 'trashed' ] as $st ) {
		$found = \RankMath\Redirections\DB::get_redirections( [ 'search' => $t_tag, 'status' => $st, 'limit' => 500 ] );
		$del   = [];
		foreach ( (array) $found['redirections'] as $row ) {
			if ( false !== strpos( (string) $row['sources'], $t_tag ) || false !== strpos( (string) $row['url_to'], $t_tag ) ) {
				$del[] = (int) $row['id'];
			}
		}
		if ( [] !== $del ) {
			\RankMath\Redirections\DB::delete( $del );
		}
	}
	foreach ( [ 'any', 'trashed' ] as $st ) {
		$left   = \RankMath\Redirections\DB::get_redirections( [ 'search' => $t_tag, 'status' => $st, 'limit' => 5 ] );
		$gone_r = $gone_r && 0 === (int) $left['count'];
	}
	$cache_left = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'rank_math_redirections_cache WHERE from_url LIKE %s', '%' . $wpdb->esc_like( $t_tag ) . '%' ) ); // phpcs:ignore WordPress.DB
	$t_ok( '[清理] 測具建的轉址（含垃圾桶）與轉址快取都刪掉', $gone_r && 0 === $cache_left, 'cache=' . $cache_left );
	// 404 紀錄。
	$logs = \RankMath\Monitor\DB::get_logs( [ 'search' => $t_tag, 'limit' => 500 ] );
	$del  = [];
	foreach ( (array) $logs['logs'] as $row ) {
		if ( false !== strpos( (string) $row['uri'], $t_tag ) ) {
			$del[] = (int) $row['id'];
		}
	}
	if ( [] !== $del ) {
		\RankMath\Monitor\DB::delete_log( $del );
	}
	$logs2 = \RankMath\Monitor\DB::get_logs( [ 'search' => $t_tag, 'limit' => 5 ] );
	$t_ok( '[清理] 測具打出來的 404 紀錄刪掉', 0 === (int) $logs2['count'] );
	// 文章。
	$gone_p = true;
	foreach ( $t_posts as $id ) {
		$p = get_post( $id );
		if ( $p && 0 === strpos( $p->post_title, 'ysmcp03-130c-' ) ) {
			wp_delete_post( $id, true );
		}
		$gone_p = $gone_p && null === get_post( $id );
	}
	$t_ok( '[清理] 測試文章刪掉', $gone_p );
	// 代理、核准單、稽核。
	if ( $t_agent > 0 ) {
		$ag = YSAgentRepository::find( $t_agent );
		if ( is_array( $ag ) && 'ysmcp03-130c-agent' === $ag['name'] ) {
			YSAgentRepository::revoke( $t_agent );
			YSAgentRepository::delete( $t_agent );
		}
		$wpdb->delete( YSTableMaker::table( 'approvals' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$wpdb->delete( YSTableMaker::table( 'audit' ), [ 'agent_id' => $t_agent ], [ '%d' ] ); // phpcs:ignore WordPress.DB
		$left_a = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'approvals' ) . ' WHERE agent_id = %d', $t_agent ) ) // phpcs:ignore WordPress.DB
			+ (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . YSTableMaker::table( 'audit' ) . ' WHERE agent_id = %d', $t_agent ) ); // phpcs:ignore WordPress.DB
		$t_ok( '[清理] 測試代理、核准單、稽核紀錄刪掉', null === YSAgentRepository::find( $t_agent ) && 0 === $left_a );
	}
	// option 還原與讀回。
	if ( '__ysmcp03_none__' === $t_log_raw ) {
		delete_option( 'rank_math_indexnow_log' );
	} else {
		update_option( 'rank_math_indexnow_log', $t_log_raw, false );
	}
	wp_cache_delete( 'rank_math_indexnow_log', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	$t_ok(
		'[清理] rank_math_modules、即時索引設定、IndexNow 送出紀錄都跟開始時一樣',
		$t_modules_raw === get_option( 'rank_math_modules' ) && $t_ii_raw === get_option( 'rank-math-options-instant-indexing' ) && $t_log_raw === get_option( 'rank_math_indexnow_log', '__ysmcp03_none__' )
	);
	echo "小計：PASS {$t_pass}／FAIL {$t_fail}／SKIP {$t_skip}\n";
	if ( $t_fail > 0 ) {
		exit( 1 );
	}
}
